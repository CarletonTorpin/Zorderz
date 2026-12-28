<?php
/**
 * ZNOTE_Mkt - the marketing a note was written at: a yard sign, a trailer or a door-hanger walk.
 *
 * A note written beside a sign in front of a customer's house is about both, so the marketing is kept beside the job and
 * never instead of it:
 *
 *   - A note saved with a fix the platform trusts (a known accuracy of good_acc() metres or better) asks the marketing
 *     apps what is out right there, right now. The nearest sign or trailer within its own distance is taken; else a walk
 *     whose area holds the point, and only for the walk's own person (an area is a whole neighbourhood). No question is
 *     asked; the reason is kept and shown ("written 12 m from it"), and the writer can take it off.
 *   - A note written from an item's own card carries that item, when the writer may see it.
 *   - "Everyone" on such a note is whoever may open its job and whoever may see the item. The app that owns the item is
 *     asked on every read; nothing about who may see it is kept here.
 *
 * The seam. With no app answering, no note is ever tagged and nothing changes:
 *
 *   apply_filters( 'zdz_marketing_here', array(), array( 'lat' => , 'lng' => ), string $now_in_site_time )
 *       -> list of { key, kind, m, area }: what is out here now; its key, its kind and how far, nothing else
 *   apply_filters( 'zdz_marketing_where', null, int $viewer, string $key )
 *       -> { key, kind, label, mine, … } for an item the viewer may see; null otherwise
 *   apply_filters( 'zdz_marketing_items', array(), int $viewer, array( 'days' => , 'mine' => true ) )
 *       -> list of { key, mine, … }: this person's own items, for the Today list
 *
 * An item's key is its kind and a whole number: 'signs:13', 'trailer:12', 'hangers:7'. The shared device and a Privacy
 * View account keep no place, are never tagged and read nothing through a tag.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Mkt {

	const KEY_RE  = '/\A([a-z][a-z0-9_-]{0,23}):([1-9]\d{0,11})\z/';
	const KEY_MAX = 40;   // the column
	const WHYS    = array( 'here', 'opened' );

	/** Used only while the platform's own figure cannot be read. */
	const GOOD_ACC = 75.0;

	/** @var array<string,?array> this request's answers, by viewer and key */
	private static $memo = array();

	public static function flush_memo(): void {
		self::$memo = array();
	}

	/** The key, if it is one; else ''. */
	public static function valid_key( $k ): string {
		return is_string( $k ) && strlen( $k ) <= self::KEY_MAX && preg_match( self::KEY_RE, $k ) ? $k : '';
	}

	public static function kind_of( string $key ): string {
		return preg_match( self::KEY_RE, $key, $m ) ? $m[1] : '';
	}

	/** How exact a fix must be to say what is beside it, in metres. A site may ask for a better one, never a vaguer. */
	public static function good_acc(): float {
		$platform = class_exists( 'ZDZ_Geocoder' ) && defined( 'ZDZ_Geocoder::USABLE_ACCURACY_M' ) ? (float) constant( 'ZDZ_Geocoder::USABLE_ACCURACY_M' ) : self::GOOD_ACC;
		$asked    = apply_filters( 'znote_usable_accuracy_m', $platform );
		return is_numeric( $asked ) && (float) $asked > 0 ? min( $platform, (float) $asked ) : $platform;
	}

	/** What each kind is called: [ kind => [ in a sentence, on its own ] ]. */
	private static function kinds(): array {
		$words = array(
			'signs'   => array( __( 'yard signs', 'zorderz' ), __( 'A yard sign out here', 'zorderz' ) ),
			'trailer' => array( __( 'trailer', 'zorderz' ), __( 'A trailer out here', 'zorderz' ) ),
			'hangers' => array( __( 'door-hanger walk', 'zorderz' ), __( 'A door-hanger walk here', 'zorderz' ) ),
		);
		$more = apply_filters( 'znote_marketing_words', $words );
		return is_array( $more ) ? $more : $words;
	}

	/** "yard signs", "trailer", "door-hanger walk"; "marketing" for a kind Notes does not know. */
	public static function word( string $kind ): string {
		$w = self::kinds()[ $kind ] ?? null;
		return is_array( $w ) && is_string( $w[0] ?? null ) && '' !== $w[0] ? $w[0] : __( 'marketing', 'zorderz' );
	}

	/** The same without the item's name, for someone who may not see the item. */
	private static function unnamed( string $kind ): string {
		$w = self::kinds()[ $kind ] ?? null;
		return is_array( $w ) && is_string( $w[1] ?? null ) && '' !== $w[1] ? $w[1] : __( 'Marketing out here', 'zorderz' );
	}

	/** The shared device and a Privacy View account never read through marketing, whatever an app answers. */
	private static function closed_for( int $uid ): bool {
		return ZNOTE_Notes::is_kiosk( $uid ) || ZNOTE_Notes::privacy_view( $uid );
	}

	/**
	 * The owning app's answer about this item for this viewer; null when they may not see it, when no app answers, when
	 * the answer is about another item, or when asking fails.
	 */
	public static function where( int $uid, string $key ): ?array {
		$key = self::valid_key( $key );
		if ( $uid <= 0 || '' === $key || self::closed_for( $uid ) ) {
			return null;
		}
		$k = $uid . '|' . $key;
		if ( ! array_key_exists( $k, self::$memo ) ) {
			try {
				$w = apply_filters( 'zdz_marketing_where', null, $uid, $key );
			} catch ( \Throwable $e ) {
				$w = null;
			}
			self::$memo[ $k ] = ( is_array( $w ) && $key === ( $w['key'] ?? null ) ) ? $w : null;
		}
		return self::$memo[ $k ];
	}

	public static function may_see( int $uid, string $key ): bool {
		return null !== self::where( $uid, $key );
	}

	/**
	 * What is out here now, for a note this person saves at this point: [ key, m ] or null. A sign or a trailer wins over
	 * a walk's area (a sign ten metres away is more particular than a neighbourhood), the nearest among them, equal ones
	 * by key. A walk's area counts only for the walk's own person.
	 */
	public static function here( ?array $point, int $uid = 0 ): ?array {
		$acc = $point['acc'] ?? null;
		if ( null === $point || null === $acc || (float) $acc > self::good_acc() || (float) $acc < 0 || $uid <= 0 || self::closed_for( $uid ) ) {
			return null;
		}
		try {
			$found = apply_filters( 'zdz_marketing_here', array(), array( 'lat' => (float) $point['lat'], 'lng' => (float) $point['lng'] ), ZNOTE_Notes::site_now( 'Y-m-d H:i:s' ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		$best = null;
		foreach ( is_array( $found ) ? $found : array() as $f ) {
			$key = is_array( $f ) ? self::valid_key( $f['key'] ?? '' ) : '';
			if ( '' === $key || ! isset( $f['m'] ) || ! is_numeric( $f['m'] ) || (float) $f['m'] < 0 || (float) $f['m'] > 10000 ) {
				continue;
			}
			$c = array( 'key' => $key, 'area' => true === ( $f['area'] ?? null ), 'm' => (float) $f['m'] );
			if ( $c['area'] && true !== ( self::where( $uid, $key )['mine'] ?? null ) ) {
				continue;
			}
			if ( null === $best || array( $c['area'], $c['m'], $c['key'] ) < array( $best['area'], $best['m'], $best['key'] ) ) {
				$best = $c;
			}
		}
		return null === $best ? null : array( 'key' => $best['key'], 'm' => $best['area'] ? null : (int) round( $best['m'] ) );
	}

	/** A short distance written in the business's units: "12 m", "39 ft". */
	public static function distance_words( int $m ): string {
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'units' ) && 'us' === ZDZ_Business_Profile::units() ) {
			/* translators: %d: a distance in feet */
			return sprintf( __( '%d ft', 'zorderz' ), (int) round( $m * 3.28084 ) );
		}
		/* translators: %d: a distance in metres */
		return sprintf( __( '%d m', 'zorderz' ), $m );
	}

	/**
	 * The tag as this viewer is sent it, or null for none. The item's own name goes only to someone who may see the item;
	 * anyone else who reads the note is told only what kind of thing it was.
	 */
	public static function view( array $r, int $uid ): ?array {
		$key = self::valid_key( (string) ( $r['mkt_ref'] ?? '' ) );
		if ( '' === $key ) {
			return null;
		}
		$kind = self::kind_of( $key );
		$w    = self::where( $uid, $key );
		$m    = isset( $r['mkt_m'] ) && is_numeric( $r['mkt_m'] ) ? (int) $r['mkt_m'] : null;
		return array(
			'key'   => $w ? $key : '',
			'kind'  => $kind,
			'word'  => self::word( $kind ),
			'label' => $w ? (string) ( $w['label'] ?? '' ) : self::unnamed( $kind ),
			'seen'  => (bool) $w,
			'why'   => in_array( (string) ( $r['mkt_why'] ?? '' ), self::WHYS, true ) ? (string) $r['mkt_why'] : 'here',
			'm'     => $m,
			'away'  => null === $m ? '' : self::distance_words( $m ),
		);
	}

	/** The keys of the marketing that is this person's own (placed, assigned or walked), for the Today list. */
	public static function mine_keys( int $uid ): array {
		if ( $uid <= 0 || self::closed_for( $uid ) || ! has_filter( 'zdz_marketing_items' ) ) {
			return array();
		}
		try {
			$items = apply_filters( 'zdz_marketing_items', array(), $uid, array( 'days' => 60, 'mine' => true ) );
		} catch ( \Throwable $e ) {
			return array();
		}
		$out = array();
		foreach ( is_array( $items ) ? $items : array() as $it ) {
			$k = is_array( $it ) && ! empty( $it['mine'] ) ? self::valid_key( $it['key'] ?? '' ) : '';
			if ( '' !== $k ) {
				$out[ $k ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, 600 );
	}
}
