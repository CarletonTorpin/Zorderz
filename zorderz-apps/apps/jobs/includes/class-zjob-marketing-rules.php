<?php
/**
 * ZJOB_Marketing_Rules — who gets the small Marketing card on the home screen, and its buttons.
 *
 * Kept apart from the card itself (ZJOB_Marketing_Card implements the theme's interface and loads only once the theme
 * has), so that the app grant can run from the start of every request.
 *
 * THE BUTTONS come from the apps that own the steps: `zdz_marketing_actions( array(), int $uid )` answers
 * { app, key, label, options } for what this person may log. Each is checked field by field, as an item's `open` is on
 * the Marketing side. While Doorhangers offers none itself, someone who holds it gets a button that opens it.
 *
 * WHOSE CARD: somebody with at least one button, or somebody who sees everybody's marketing (their card may have only
 * the "Out now" line). Never the shared device, never an account in Privacy View. A person it is for holds the card's
 * app through `zdz_extra_allowed_apps`, which only ever adds.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Marketing_Rules {

	const APP_ID   = 'marketing';
	const MAX_ACTS = 6;

	/** @var array<int,?array> person => the card's buttons, or null for no card, this request */
	private static $cards = array();

	/** @var array<int,bool> person => is the card theirs (the quick answer), this request */
	private static $theirs = array();

	/** @var bool a card is being worked out: the platform, asked about other apps meanwhile, asks grant() again */
	private static $busy = false;

	public static function init(): void {
		add_filter( 'zdz_extra_allowed_apps', array( __CLASS__, 'grant' ), 10, 2 );
	}

	public static function flush_memo(): void {
		self::$cards  = array();
		self::$theirs = array();
	}

	private static function doorhangers(): string {
		return defined( 'ZDH_APP_ID' ) ? (string) ZDH_APP_ID : '';
	}

	private static function holds( int $uid, string $app ): bool {
		return '' !== $app && class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) && ZDZ_Plugin_API::user_can_access_app( $uid, $app );
	}

	/** One button, checked: { app, key, label, options }; null when any part of it is not right. PURE. */
	public static function action( $a ): ?array {
		$get   = static function ( string $k, string $rule ) use ( $a ): string {
			return is_array( $a ) && is_string( $a[ $k ] ?? null ) && preg_match( $rule, $a[ $k ] ) ? $a[ $k ] : '';
		};
		$app   = $get( 'app', '/\A[a-z0-9_-]{1,40}\z/' );
		$key   = $get( 'key', '/\A[a-z0-9_-]{1,24}\z/' );
		$label = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $get( 'label', '/\A.{1,200}\z/su' ) ) ) );
		$opts  = '' !== $app ? ZJOB_Marketing::options( $a['options'] ?? array() ) : null;
		return '' === $key || '' === $label || mb_strlen( $label ) > 40 || null === $opts ? null : array( 'app' => $app, 'key' => $key, 'label' => $label, 'options' => $opts );
	}

	/** What the apps offer this person, checked, each once, at most MAX_ACTS. */
	private static function buttons( int $uid ): array {
		$out = array();
		foreach ( (array) apply_filters( 'zdz_marketing_actions', array(), $uid ) as $a ) {
			$a = self::action( $a );
			if ( $a && count( $out ) < self::MAX_ACTS ) {
				$out += array( $a['app'] . '|' . $a['key'] => $a );
			}
		}
		return array_values( $out );
	}

	private static function open_to( int $uid ): bool {
		return $uid > 0 && ZJOB_My_Next::is_person( $uid ) && ! ZJOB_Marketing::privacy_view( $uid );
	}

	private static function sees_all( int $uid ): bool {
		return ZJOB_Marketing::everyone( $uid ) && ZJOB_Marketing::may_see( $uid );
	}

	/** Run something that may ask the platform about other apps, which asks grant() again: the inner asks pass by. */
	private static function quietly( callable $do, $default ) {
		$was        = self::$busy;
		self::$busy = true;
		try {
			return $do();
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: the Marketing card could not be worked out (' . get_class( $e ) . ').' );
			return $default; // kept: no card, and not worked out again on every ask
		} finally {
			self::$busy = $was;
		}
	}

	/** The card's buttons for this person; an empty list is a card with only the "Out now" line; null: no card. */
	public static function card_for( int $uid ): ?array {
		if ( ! array_key_exists( $uid, self::$cards ) ) {
			self::$cards[ $uid ] = self::quietly( static function () use ( $uid ) {
				if ( ! self::open_to( $uid ) ) {
					return null;
				}
				$acts = self::buttons( $uid );
				$dh   = self::doorhangers();
				if ( ! in_array( $dh, array_column( $acts, 'app' ), true ) && count( $acts ) < self::MAX_ACTS && self::holds( $uid, $dh ) ) {
					$acts[] = array( 'app' => $dh, 'key' => 'hangers', 'label' => __( 'Door hangers', 'zorderz' ), 'options' => array() );
				}
				return $acts || self::sees_all( $uid ) ? $acts : null;
			}, null );
		}
		return self::$cards[ $uid ];
	}

	/**
	 * Is the card this person's? The same answer as card_for(), stopping at the first yes: grant() is asked early in every
	 * request, most of which never draw the card.
	 */
	public static function is_theirs( int $uid ): bool {
		if ( array_key_exists( $uid, self::$cards ) ) {
			return null !== self::$cards[ $uid ];
		}
		if ( ! isset( self::$theirs[ $uid ] ) ) {
			self::$theirs[ $uid ] = self::quietly( static function () use ( $uid ) {
				return self::open_to( $uid ) && ( self::holds( $uid, self::doorhangers() ) || self::buttons( $uid ) || self::sees_all( $uid ) );
			}, false );
		}
		return self::$theirs[ $uid ];
	}

	/** zdz_extra_allowed_apps: the card's app, for whoever the card is for. It only adds. */
	public static function grant( $apps, $uid = 0 ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( ! self::$busy && (int) $uid > 0 && ! in_array( self::APP_ID, $apps, true ) && self::is_theirs( (int) $uid ) ) {
			$apps[] = self::APP_ID;
		}
		return $apps;
	}
}
