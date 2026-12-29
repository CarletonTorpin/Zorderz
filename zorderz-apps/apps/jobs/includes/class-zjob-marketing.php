<?php
/**
 * ZJOB_Marketing — the Marketing side of Projects: door-hanger walks, trailers and yard signs, and whatever else an app
 * logs as marketing, in one place beside the customers.
 *
 * The work itself stays in the app that keeps it. This class asks every app one question,
 *
 *     apply_filters( 'zdz_marketing_items', array(), int $viewer, array( 'days' => 1..400, 'mine' => bool ) )
 *
 * rebuilds every item it is given field by field (item()), leaves out what does not fit, and puts each in its section and
 * its order for the page (assets/js/marketing.js). It writes nothing, keeps nothing and asks nothing outside the site. It
 * knows no other app's tables: what an item is, and who may see it, is that app's answer. Each app is asked on its own,
 * so one that fails costs only its own items, and the page says that part of the list is missing.
 *
 * WHO SEES WHAT
 *   the admin tier                 what the apps give it, everybody's; Mine asks them for its own only
 *   anybody else who holds Projects  their own. The apps answer so already; here every item not marked `mine` is dropped
 *                                  again, so no app can widen the list by mistake
 *   the shared device, an account in Privacy View, somebody without Projects: nothing
 *   an account in Privacy View may have a list of its own, made of its own test logs: only `zdz_marketing_items_pv` is
 *   asked for it, never the team's. Until an app answers that filter the side stays closed to it.
 *
 * NEVER IN AN ANSWER: a house, a customer, a person's name, a walk's trace, a photo's own address. The apps leave them
 * out; item() passes on only the fields it names, so one that is added to an app later is not passed on by itself.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Marketing {

	const DAYS     = 60;     // Done, before it is Older: what the answering apps call lately
	const DAYS_OLD = 400;    // Show older: as far back as an app answers
	const DAYS_NOW = 1;      // the home card asks only what is out, and every app gives that whatever the days
	const MAX_IN   = 1000;   // items read of the answers
	const MAX_OUT  = 600;    // items kept, after they are put in order
	const SECTIONS = array( 'now', 'coming', 'done', 'older' );

	/** The app whose test logs the account in Privacy View may be shown. */
	const ACCOUNT_APP = 'route-planner';

	/** Injected in tests: a timestamp whose gmdate() is the business's local time. */
	public static $now = null;

	public static function init(): void {
		add_action( 'wp_ajax_zjob_marketing', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
	}

	/* ── who ─────────────────────────────────────────────────────────────────────────────────────────── */

	private static function kiosk( int $uid ): bool {
		return class_exists( 'ZJOB_My_Next' ) ? ! ZJOB_My_Next::is_person( $uid ) : ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) );
	}

	/** Is this account in Privacy View? A check that fails counts as yes. */
	public static function privacy_view( int $uid ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Privacy_View::is_on( $uid );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	private static function has_projects( int $uid ): bool {
		return ! class_exists( 'ZDZ_Plugin_API' ) || ! method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) || (bool) ZDZ_Plugin_API::user_can_access_app( $uid, 'projects' );
	}

	/** Does this person see everybody's: the admin tier, by the platform's own rule, as the answering apps decide it. */
	public static function everyone( int $uid ): bool {
		if ( $uid <= 0 || self::kiosk( $uid ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'tier_of' ) ) {
			return 'admin' === ZDZ_Capabilities::tier_of( $uid );
		}
		return function_exists( 'user_can' ) && user_can( $uid, 'manage_options' );
	}

	private static function answered( string $hook ): bool {
		return function_exists( 'has_filter' ) && (bool) has_filter( $hook );
	}

	/** May this person see the Marketing side? A person, not in Privacy View, who holds Projects, where an app has some. */
	public static function may_see( int $uid ): bool {
		return $uid > 0 && ! self::kiosk( $uid ) && ! self::privacy_view( $uid ) && self::has_projects( $uid ) && self::answered( 'zdz_marketing_items' );
	}

	/** May this account in Privacy View see a Marketing side of its own test logs? Only while an app answers it for them. */
	public static function may_see_account( int $uid ): bool {
		return $uid > 0 && ! self::kiosk( $uid ) && self::privacy_view( $uid ) && ( ! class_exists( 'ZJOB_Privacy_View' ) || ZJOB_Privacy_View::open() ) && self::has_projects( $uid ) && self::answered( 'zdz_marketing_items_pv' );
	}

	/** Is the switch between Customers and Marketing drawn for this person? */
	public static function switch_on( int $uid ): bool {
		return self::may_see( $uid ) || self::may_see_account( $uid );
	}

	/* ── the request ─────────────────────────────────────────────────────────────────────────────────── */

	/** POST zjob_marketing { nonce, older, mine, now }. */
	public static function ajax(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id(); // never one from the request
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Not signed in.', 'zorderz' ) ), 401 );
		}
		if ( self::kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Not available on a shared device.', 'zorderz' ) ), 403 );
		}
		if ( ! self::has_projects( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This app is not available on your account.', 'zorderz' ) ), 403 );
		}
		$on    = static function ( string $k ): bool {
			return isset( $_POST[ $k ] ) && '1' === $_POST[ $k ]; // phpcs:ignore WordPress.Security.NonceVerification -- checked above.
		};
		$older = $on( 'older' );
		if ( self::privacy_view( $uid ) ) {
			if ( ! self::may_see_account( $uid ) ) {
				wp_send_json_error( array( 'message' => __( 'Marketing is not open to this account.', 'zorderz' ) ), 403 );
			}
			wp_send_json_success( self::for_account( $uid, $older ) );
		}
		$now = $on( 'now' );
		wp_send_json_success( self::for_viewer( $uid, $older && ! $now, $on( 'mine' ), $now ) );
	}

	/** What every answer holds before its items. */
	private static function reply( bool $older ): array {
		return array( 'items' => array(), 'everyone' => false, 'mine' => false, 'older' => $older, 'days' => self::DAYS, 'today' => self::local( 'Y-m-d' ), 'week_start' => self::week_start(), 'partial' => false, 'sources' => 0 );
	}

	/**
	 * One person's Marketing list.
	 *
	 * @param bool $older also what was finished more than DAYS ago
	 * @param bool $mine  only their own (it narrows an administrator's list; everybody else's is already their own)
	 * @param bool $now   only what is out now, for the home card
	 * @return array{items:array,everyone:bool,mine:bool,older:bool,days:int,today:string,week_start:string,partial:bool,sources:int}
	 */
	public static function for_viewer( int $uid, bool $older = false, bool $mine = false, bool $now = false ): array {
		$everyone = self::everyone( $uid );
		$mine     = $mine && $everyone;
		$out      = array( 'everyone' => $everyone, 'mine' => $mine ) + self::reply( $older );
		if ( ! self::may_see( $uid ) ) {
			return $out;
		}
		$days  = $now ? self::DAYS_NOW : ( $older ? self::DAYS_OLD : self::DAYS );
		$items = array();
		$apps  = array();
		foreach ( array_slice( self::ask( $uid, array( 'days' => $days, 'mine' => $mine ), $out['partial'] ), 0, self::MAX_IN ) as $it ) {
			$x = self::item( $it );
			if ( null === $x || isset( $items[ $x['key'] ] ) || ( ( ! $everyone || $mine ) && ! $x['mine'] )
				|| ( ! $older && 'older' === $x['section'] ) || ( $now && 'now' !== $x['section'] ) ) {
				continue;
			}
			$items[ $x['key'] ] = $x;
			$apps[ $x['app'] ]  = true;
		}
		// In order first, then cut: what a long answer loses is the oldest of Done, never what is out now.
		$out['items']   = array_slice( self::order( array_values( $items ) ), 0, self::MAX_OUT );
		$out['sources'] = count( $apps );
		return $out;
	}

	/**
	 * The list of an account in Privacy View: its own test logs, from `zdz_marketing_items_pv` alone, so no item of the
	 * team is even read for it. Kept only when it is ACCOUNT_APP's and opens that app or nothing.
	 */
	public static function for_account( int $uid, bool $older = false ): array {
		$out = array( 'test' => true ) + self::reply( $older );
		if ( ! self::may_see_account( $uid ) ) {
			return $out;
		}
		try {
			$raw = apply_filters( 'zdz_marketing_items_pv', array(), $uid, array( 'days' => $older ? self::DAYS_OLD : self::DAYS, 'mine' => true ) );
		} catch ( \Throwable $e ) {
			$raw = null;
		}
		if ( ! is_array( $raw ) ) {
			$out['partial'] = true;
			return $out;
		}
		$items = array();
		foreach ( array_slice( array_values( $raw ), 0, self::MAX_IN ) as $it ) {
			$x = self::item( $it );
			if ( null === $x || isset( $items[ $x['key'] ] ) || self::ACCOUNT_APP !== $x['app'] || ( $x['open'] && self::ACCOUNT_APP !== $x['open']['app'] ) || ( ! $older && 'older' === $x['section'] ) ) {
				continue;
			}
			$items[ $x['key'] ] = array( 'mine' => true ) + $x;
		}
		$out['items']   = array_slice( self::order( array_values( $items ) ), 0, self::MAX_OUT );
		$out['sources'] = $items ? 1 : 0;
		return $out;
	}

	/**
	 * Every app's items. WordPress keeps the filter's callbacks by priority; each is called by itself with an EMPTY list
	 * and its answer is added to the others', so one that throws, or answers something that is no list, costs only its own
	 * items ($partial says so), and none can take away another's. Where the filter is kept in some other way it is asked
	 * as one.
	 */
	private static function ask( int $uid, array $opts, bool &$partial ): array {
		$hook = 'zdz_marketing_items';
		$kept = $GLOBALS['wp_filter'][ $hook ]->callbacks ?? null;
		$asks = array();
		if ( is_array( $kept ) ) {
			ksort( $kept );
			foreach ( $kept as $at_priority ) {
				foreach ( (array) $at_priority as $cb ) {
					if ( is_array( $cb ) && is_callable( $cb['function'] ?? null ) ) {
						$n      = max( 1, min( 3, (int) ( $cb['accepted_args'] ?? 1 ) ) );
						$asks[] = static function () use ( $cb, $n, $uid, $opts ) {
							return call_user_func_array( $cb['function'], array_slice( array( array(), $uid, $opts ), 0, $n ) );
						};
					}
				}
			}
		} else {
			$asks[] = static function () use ( $hook, $uid, $opts ) {
				return apply_filters( $hook, array(), $uid, $opts );
			};
		}
		$items = array();
		foreach ( $asks as $ask ) {
			try {
				$r = $ask();
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Jobs: an app\'s marketing items could not be read (' . get_class( $e ) . ').' );
				$r = null;
			}
			if ( is_array( $r ) ) {
				$items = array_merge( $items, array_values( $r ) );
			} else {
				$partial = true;
			}
		}
		return $items;
	}

	/* ── one item, rebuilt ───────────────────────────────────────────────────────────────────────────── */

	/** Plain text of at most $max characters; '' for anything that is not. PURE. */
	private static function text( $v, int $max ): string {
		if ( ! is_string( $v ) && ! is_int( $v ) && ! is_float( $v ) ) {
			return '';
		}
		$s = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $v ) ); // '' when it is not UTF-8
		return mb_strlen( $s, 'UTF-8' ) > $max ? rtrim( mb_substr( $s, 0, $max - 1, 'UTF-8' ) ) . "\xE2\x80\xA6" : $s;
	}

	/** A day, or a day and a minute, on the business's calendar: 'Y-m-d' or 'Y-m-dTH:i'; else ''. PURE. */
	private static function when( $v ): string {
		if ( ! is_string( $v ) || ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})(?:[T ]([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?)?\z/', trim( $v ), $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return "{$m[1]}-{$m[2]}-{$m[3]}" . ( isset( $m[4] ) ? "T{$m[4]}:{$m[5]}" : '' );
	}

	private static function word( $v ): string {
		return is_string( $v ) && preg_match( '/\A[a-z_]{1,20}\z/', $v ) ? $v : '';
	}

	private static function app_id( $v ): string {
		return is_string( $v ) && preg_match( '/\A[a-z0-9-]{1,40}\z/', $v ) ? $v : '';
	}

	/** Launch options as an app takes them: at most 6, each a whole number or a short word; null when any is not. PURE. */
	public static function options( $opts ): ?array {
		if ( ! is_array( $opts ) || count( $opts ) > 6 ) {
			return null;
		}
		foreach ( $opts as $k => $v ) {
			if ( ! is_string( $k ) || ! preg_match( '/\A[a-z_]{1,20}\z/', $k )
				|| ! ( ( is_int( $v ) && $v >= 0 && $v <= 999999999999 ) || ( is_string( $v ) && preg_match( '/\A[A-Za-z0-9_:-]{0,64}\z/', $v ) ) ) ) {
				return null;
			}
		}
		return $opts;
	}

	/** { app, options } a press may open, or null. PURE. */
	private static function opens( $v ): ?array {
		$app  = is_array( $v ) ? self::app_id( $v['app'] ?? null ) : '';
		$opts = '' !== $app ? self::options( $v['options'] ?? array() ) : null;
		return null === $opts ? null : array( 'app' => $app, 'options' => $opts );
	}

	/** At most 12 named counts, each a whole number or null (not known); null for none. PURE. */
	private static function counts( $v ): ?array {
		$out = array();
		foreach ( is_array( $v ) ? array_slice( $v, 0, 12, true ) : array() as $k => $n ) {
			if ( is_string( $k ) && preg_match( '/\A[a-z_]{1,12}\z/', $k ) ) {
				$out[ $k ] = is_int( $n ) || ( is_string( $n ) && ctype_digit( $n ) ) ? max( 0, min( 100000, (int) $n ) ) : null;
			}
		}
		return $out ? $out : null;
	}

	/** [ lat, lng ] on the earth, and not the point where both are 0; else null. PURE. */
	private static function pin( $v ): ?array {
		$p = is_array( $v ) ? array_values( $v ) : array();
		if ( 2 !== count( $p ) || ! is_numeric( $p[0] ) || ! is_numeric( $p[1] ) || abs( (float) $p[0] ) > 90 || abs( (float) $p[1] ) > 180 || ( 0.0 === (float) $p[0] && 0.0 === (float) $p[1] ) ) {
			return null;
		}
		return array( round( (float) $p[0], 6 ), round( (float) $p[1], 6 ) );
	}

	/**
	 * One item as an app sent it, rebuilt with only the fields the page draws, each checked; null when it cannot be drawn:
	 * it needs a key ('word:number'), a kind (a short word: hangers, trailer, signs, or another app's own) and the app
	 * that keeps it. Anything else that does not fit is left empty. PURE apart from the photo's address.
	 */
	public static function item( $it ): ?array {
		if ( ! is_array( $it ) || ! is_string( $it['key'] ?? null ) || ! preg_match( '/\A[a-z0-9_-]{1,24}:\d{1,12}\z/', $it['key'] ) ) {
			return null;
		}
		$kind = self::word( $it['kind'] ?? null );
		$open = self::opens( $it['open'] ?? null );
		$app  = self::app_id( $it['app'] ?? null );
		$app  = '' === $app && $open ? $open['app'] : $app;
		if ( '' === $kind || '' === $app ) {
			return null;
		}
		$do    = $open && is_array( $it['next'] ?? null ) ? self::word( $it['next']['do'] ?? null ) : '';
		$label = '' !== $do ? self::text( $it['next']['label'] ?? '', 60 ) : '';
		$out   = array(
			'key'          => $it['key'],
			'kind'         => $kind,
			'app'          => $app,
			'title'        => self::text( $it['title'] ?? '', 80 ),
			'where'        => self::text( $it['where'] ?? '', 150 ),
			'streets'      => self::text( $it['streets'] ?? '', 255 ),
			'city'         => self::text( $it['city'] ?? '', 60 ),
			'who'          => is_string( $it['who'] ?? null ) && preg_match( '/\A[\p{L}\p{N}]{1,6}\z/u', $it['who'] ) ? $it['who'] : '', // initials, never a name
			'mine'         => true === ( $it['mine'] ?? null ),
			'placed'       => self::text( $it['placed'] ?? '', 40 ),
			'placed_at'    => self::when( $it['placed_at'] ?? '' ),
			'due'          => self::text( $it['due'] ?? '', 40 ),
			'due_at'       => self::when( $it['due_at'] ?? '' ),
			'back'         => self::text( $it['back'] ?? '', 40 ),
			'back_at'      => self::when( $it['back_at'] ?? '' ),
			'left'         => self::text( $it['left'] ?? '', 40 ),
			'out_for'      => self::text( $it['out_for'] ?? '', 40 ),
			'promoting'    => self::text( $it['promoting'] ?? '', 120 ),
			'status'       => self::word( $it['status'] ?? null ),
			'section'      => in_array( $it['section'] ?? '', self::SECTIONS, true ) ? $it['section'] : 'now',
			'overdue'      => true === ( $it['overdue'] ?? null ),
			'incomplete'   => true === ( $it['incomplete'] ?? null ),
			'missing_what' => self::text( $it['missing_what'] ?? '', 160 ),
			'line'         => self::text( $it['line'] ?? '', 120 ),
			'photos'       => is_int( $it['photos'] ?? null ) ? max( 0, min( 999, $it['photos'] ) ) : 0,
			'count'        => self::counts( $it['count'] ?? null ),
			'pin'          => self::pin( $it['pin'] ?? null ),
			'open'         => $open,
			'next'         => '' !== $label ? array( 'do' => $do, 'label' => $label ) : null,
		);
		$thumb = class_exists( 'ZJOB_My_Next' ) ? ZJOB_My_Next::thumb_url( $it['thumb'] ?? null ) : '';
		return '' !== $thumb ? $out + array( 'thumb' => $thumb ) : $out;
	}

	/* ── the order ───────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Now: overdue, then what waits for its photo, then due today, then the rest, each by when it is due (else the day it
	 * is planned for). Coming up: the soonest first. Done and Older: the newest first. Then by key, so that it never
	 * wobbles. PURE.
	 */
	public static function order( array $items ): array {
		$sec  = array_flip( self::SECTIONS );
		$rank = static function ( array $x ): int {
			return $x['overdue'] ? 0 : ( $x['incomplete'] ? 1 : ( 'due' === $x['status'] ? 2 : 3 ) );
		};
		$day  = static function ( string ...$days ): string {
			foreach ( $days as $d ) {
				if ( '' !== $d ) {
					return $d;
				}
			}
			return '9999'; // no day: after every day
		};
		usort( $items, static function ( $a, $b ) use ( $sec, $rank, $day ) {
			$c = $sec[ $a['section'] ] <=> $sec[ $b['section'] ];
			if ( 0 === $c && 'now' === $a['section'] ) {
				$c = array( $rank( $a ), $day( $a['due_at'], $a['placed_at'] ) ) <=> array( $rank( $b ), $day( $b['due_at'], $b['placed_at'] ) );
			} elseif ( 0 === $c && 'coming' === $a['section'] ) {
				$c = strcmp( $day( $a['placed_at'] ), $day( $b['placed_at'] ) );
			} elseif ( 0 === $c ) {
				$c = strcmp( $b['back_at'], $a['back_at'] );
			}
			return 0 !== $c ? $c : strcmp( $a['key'], $b['key'] );
		} );
		return $items;
	}

	/* ── the business's calendar ─────────────────────────────────────────────────────────────────────── */

	/** The business's clock as a timestamp whose gmdate() is its local time. */
	private static function clock(): int {
		return null !== self::$now ? (int) self::$now : (int) current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp -- the site's own local clock is what is wanted.
	}

	private static function local( string $format ): string {
		return gmdate( $format, self::clock() );
	}

	/** The first day of this week, on the day the site's settings start one. */
	public static function week_start(): string {
		$first = (int) get_option( 'start_of_week', 1 );
		$first = $first >= 0 && $first <= 6 ? $first : 1;
		return gmdate( 'Y-m-d', self::clock() - ( ( (int) self::local( 'w' ) - $first + 7 ) % 7 ) * 86400 );
	}

	/* ── the page's words ────────────────────────────────────────────────────────────────────────────── */

	/** Is there a Marketing side for this person, and what the page needs to draw it (window.zjobMarketing). */
	public static function page( int $uid ): array {
		return array( 'on' => self::switch_on( $uid ), 'me' => $uid, 'words' => self::words() );
	}

	/** Everything marketing.js and marketing-card.js say. `%s` is filled on the page. */
	public static function words(): array {
		$days = self::DAYS;
		return array(
			'marketing' => __( 'Marketing', 'zorderz' ),
			'about'     => __( 'Door hangers, trailers and yard signs, from their own apps. The work is done there.', 'zorderz' ),
			'loading'   => __( 'Loading marketing', 'zorderz' ),
			'unread'    => __( 'The marketing list could not be read just now.', 'zorderz' ),
			'part'      => __( 'Part of the list could not be read just now.', 'zorderz' ),
			'again'     => __( 'Try again', 'zorderz' ),
			'noConn'    => __( 'No connection. Try again.', 'zorderz' ),
			/* translators: %s: a number of days */
			'none'      => sprintf( __( 'Nothing in the last %s days.', 'zorderz' ), $days ),
			'noneEver'  => __( 'Nothing logged yet.', 'zorderz' ),
			'noneHow'   => __( 'Door-hanger walks, trailers and yard signs show here once they are logged in their apps.', 'zorderz' ),
			'noneHere'  => __( 'Nothing here for this choice.', 'zorderz' ),
			/* translators: %s: a number of days */
			'older'     => sprintf( __( 'Show older (over %s days)', 'zorderz' ), $days ),

			'now'       => __( 'Now', 'zorderz' ),
			'nowNote'   => __( 'Out now, being walked, due today, and what still needs its photo. Overdue first.', 'zorderz' ),
			'coming'    => __( 'Coming up', 'zorderz' ),
			'comingNote' => __( 'Planned for a later day.', 'zorderz' ),
			'done'      => __( 'Done', 'zorderz' ),
			/* translators: %s: a number of days */
			'doneNote'  => sprintf( __( 'Finished or picked up in the last %s days.', 'zorderz' ), $days ),
			'olderHead' => __( 'Older', 'zorderz' ),
			/* translators: %s: a number of days */
			'olderNote' => sprintf( __( 'Finished more than %s days ago.', 'zorderz' ), $days ),

			'hangers'   => __( 'Door hangers', 'zorderz' ),
			'trailers'  => __( 'Trailers', 'zorderz' ),
			'trailer'   => __( 'Trailer', 'zorderz' ),
			'signs'     => __( 'Yard signs', 'zorderz' ),
			'all'       => __( 'All', 'zorderz' ),
			'mine'      => __( 'Mine', 'zorderz' ),
			'person'    => __( 'Person', 'zorderz' ),
			'everyone'  => __( 'Everyone', 'zorderz' ),
			'which'     => __( 'Which marketing', 'zorderz' ),
			'whose'     => __( 'Whose', 'zorderz' ),

			'overdue'   => __( 'Overdue', 'zorderz' ),
			'incomplete' => __( 'Incomplete', 'zorderz' ),
			'dueToday'  => __( 'Due today', 'zorderz' ),
			'walking'   => __( 'Walking now', 'zorderz' ),
			'out'       => __( 'Out', 'zorderz' ),
			'planned'   => __( 'Planned', 'zorderz' ),
			'isBack'    => __( 'Back', 'zorderz' ),
			'calledOff' => __( 'Called off', 'zorderz' ),

			/* translators: %s: a day, or a day and a time */
			'parked'    => __( 'parked %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'dueBack'   => __( 'due back %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'wasBack'   => __( 'back %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'placed'    => __( 'placed %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'pickUp'    => __( 'pick up %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'pickedUp'  => __( 'picked up %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'scheduled' => __( 'scheduled %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'dueBy'     => __( 'due by %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'finished'  => __( 'finished %s', 'zorderz' ),
			/* translators: %s: a day, or a day and a time */
			'due'       => __( 'due %s', 'zorderz' ),
			/* translators: %s: a length of time, such as "2 d" */
			'outFor'    => __( 'out %s', 'zorderz' ),
			'noPlace'   => __( 'No place yet', 'zorderz' ),

			'thisWeek'  => __( 'This week', 'zorderz' ),
			'yourWeek'  => __( 'Your week', 'zorderz' ),
			/* translators: %s: a person's initials */
			'theirWeek' => __( '%s this week', 'zorderz' ),
			/* translators: %s: how many door-hanger walks: 1 */
			'walk'      => __( '%s walk', 'zorderz' ),
			/* translators: %s: how many door-hanger walks */
			'walks'     => __( '%s walks', 'zorderz' ),
			/* translators: %s: how many door hangers were hung */
			'hung'      => __( '%s hung', 'zorderz' ),
			/* translators: %s: how many trailers */
			'trailersOut' => __( '%s trailers out', 'zorderz' ),
			/* translators: %s: how many yard signs: 1 */
			'signOut'   => __( '%s sign out', 'zorderz' ),
			/* translators: %s: how many yard signs */
			'signsOut'  => __( '%s signs out', 'zorderz' ),
			/* translators: %s: how many logs still wait for a photo */
			'toFinish'  => __( '%s to finish', 'zorderz' ),
			'quiet'     => __( 'nothing out or finished yet', 'zorderz' ),

			'where'     => __( 'Where', 'zorderz' ),
			'streets'   => __( 'Streets', 'zorderz' ),
			'city'      => __( 'City', 'zorderz' ),
			'when'      => __( 'When', 'zorderz' ),
			'count'     => __( 'Count', 'zorderz' ),
			/* translators: 1: door hangers hung, 2: houses on the route */
			'hungOf'    => __( '%1$s of %2$s houses', 'zorderz' ),
			/* translators: 1: yard signs in all, 2: how many are out, 3: how many are back */
			'signsOf'   => __( '%1$s: %2$s out, %3$s back', 'zorderz' ),
			/* translators: %s: how many yard signs are missing */
			'missing'   => __( '%s missing', 'zorderz' ),
			'promoting' => __( 'Promoting', 'zorderz' ),
			'who'       => __( 'Who', 'zorderz' ),
			'photos'    => __( 'Photos', 'zorderz' ),
			'maps'      => __( 'Open in Maps', 'zorderz' ),
			/* translators: %s: an app, such as "the Route Planner" */
			'openIn'    => __( 'Open in %s', 'zorderz' ),
			/* translators: %s: an app, such as "the Route Planner" */
			'kept'      => __( 'Projects only shows this. It is kept, and changed, in %s.', 'zorderz' ),
			'cannot'    => __( 'This could not be opened from here. Open it from the home screen.', 'zorderz' ),
			'planner'   => __( 'the Route Planner', 'zorderz' ),
			'doors'     => __( 'Doorhangers', 'zorderz' ),
			'itsApp'    => __( 'its app', 'zorderz' ),

			'outNow'    => __( 'Out now', 'zorderz' ),
			'outAll'    => __( 'Out now, everyone\'s', 'zorderz' ),
			'nothingOut' => __( 'Nothing out now', 'zorderz' ),
			/* translators: %s: how many door-hanger walks: 1 */
			'walkOn'    => __( '%s walk under way', 'zorderz' ),
			/* translators: %s: how many door-hanger walks */
			'walksOn'   => __( '%s walks under way', 'zorderz' ),
			/* translators: %s: how many are overdue */
			'late'      => __( '%s late', 'zorderz' ),
		);
	}
}
