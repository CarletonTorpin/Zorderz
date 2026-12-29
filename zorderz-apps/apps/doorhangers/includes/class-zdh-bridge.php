<?php
/**
 * ZDH_Bridge -- what the rest of the platform may ask Doorhangers.
 *
 *   doorhangers.lookup  "did <address> get a hanger?"  a READ: delivered / likely / street_partial / planned / none,
 *                       with the date and how close the nearest route came. tier viewer, never the kiosk, no side
 *                       effect, needs the app. Registered on zdz_register_capabilities; the theme's ZDZ_Capabilities
 *                       decides who may use it and invoke() names the asker from the session.
 *
 *   apply_filters( 'zdz_doorhangers_lookup', null, $address_line )  the PHP seam for Jobs: the same answer, for a
 *                       caller already inside the site. The caller must have checked its own viewer first.
 *
 *   doorhangers.list    the routes to be done and in progress: streets, house counts, who, by when, which hours.
 *                       tier viewer, never the kiosk, no side effect. A READ the chat can quote.
 *   doorhangers.plan    plan a route for someone from street names: a WRITE (side_effect), tier staff, never the
 *                       kiosk. The registry's invoke() never runs it (writes wait for a press). Its `preview`
 *                       (plan_preview()) finds the houses, the person, the day, and the hours before anybody is asked
 *                       to confirm, and keeps the route under a token; its callback (plan_confirmed()) makes exactly
 *                       that route on the press. The Route Planner uses the same two steps through the filters
 *                       `zdh_plan_preview` and `zdh_plan_create`.
 *
 *   apply_filters( 'zdh_routes_list', null, $uid, 'mine'|'all' )   routes for Jobs' next steps and the chat (ZDH_Plan).
 *
 *   doorhangers.area_houses  the address map's houses and road segments of an area, for the Route Planner's walks and
 *                       survey; doorhangers.hung_streets the filter below as a verb. Both in ZDH_Area, with their
 *                       per-asker shapes; registered here.
 *
 *   apply_filters( 'zdh_hung_streets', null, $uid, $days )   the streets door hangers went on, or are planned for:
 *                       street, ZIP, town, the day, the status (done / in_progress / planned) and how many houses on
 *                       that street, and the lowest and highest house numbers the route covered there (when every part
 *                       of it has them) -- never a house. For a neighborhood ranker that leaves out where the team has
 *                       been lately, read through WordPress so nothing copies the table. Done drops within $days
 *                       (1-3650, default 365; a drop with no date counts by the day it was finished or saved); every
 *                       route still planned or in progress and due (or made) in the last 90 days, dated today
 *                       (someone is going), listed first so the 2,000-row cap never drops one. Any holder of the app
 *                       (the whole log is every holder's); null for anyone else and the kiosk.
 *
 * Nothing here returns a customer's name: a house is an address, and the answer is about the address.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_Bridge {

	const VERB      = 'doorhangers.lookup';
	const VERB_LIST = 'doorhangers.list';
	const VERB_PLAN = 'doorhangers.plan';
	const STALE_PLANNED_DAYS = 90;

	public static function init() {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
		add_filter( 'zdz_doorhangers_lookup', array( __CLASS__, 'lookup_filter' ), 10, 2 );
		add_filter( 'zdh_hung_streets', array( __CLASS__, 'hung_streets_filter' ), 10, 3 );
	}

	/** apply_filters( 'zdh_hung_streets', null, $uid, $days ) -> rows | null (see the header). */
	public static function hung_streets_filter( $null, $uid = 0, $days = 365 ) {
		return self::hung_streets( (int) $uid, (int) $days );
	}

	public static function hung_streets( int $uid, int $days = 365 ) {
		global $wpdb;
		if ( $uid <= 0 || ! zdh_user_can_use( $uid ) ) {
			return null;
		}
		$days  = max( 1, min( 3650, $days ?: 365 ) );
		$today = current_time( 'Y-m-d' );
		$since = gmdate( 'Y-m-d', strtotime( $today . ' -' . $days . ' days' ) );
		// a route still planned counts while it is live: due within the last STALE_PLANNED_DAYS, or (no due date)
		// made or started that recently. A plan nobody walked in a year isn't "someone is going".
		$live  = gmdate( 'Y-m-d', strtotime( $today . ' -' . self::STALE_PLANNED_DAYS . ' days' ) );
		// a done drop's day: its drop date, else the day it was finished, else the day it was saved
		$done_day = 'COALESCE(d.drop_date, DATE(d.finished_at), DATE(d.created_at))';
		$plan_day = 'COALESCE(d.due_by, DATE(d.started_at), DATE(d.created_at))';
		$sql   = 'SELECT st.street AS street, st.zip AS zip, st.city AS city, d.status AS status, ' . $done_day . ' AS hung_day,'
			. ' SUM(st.address_count) AS houses,'
			. ' CASE WHEN COUNT(st.low_number) = COUNT(*) THEN MIN(st.low_number) END AS low,'
			. ' CASE WHEN COUNT(st.high_number) = COUNT(*) THEN MAX(st.high_number) END AS high'
			. ' FROM ' . ZDH_DB::t_streets() . ' st INNER JOIN ' . ZDH_DB::t_drops() . ' d ON d.id = st.drop_id'
			. $wpdb->prepare( " WHERE ( ( d.status IN ('planned','in_progress') AND $plan_day >= %s ) OR ( d.status = 'done' AND $done_day >= %s ) )", $live, $since ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $plan_day and $done_day are fixed SQL expressions set above; both dates are placeholders
			// per drop: two drops on one street and day keep their own number ranges (100-120 and 500-520 are not 100-520)
			. ' GROUP BY d.id, st.street, st.zip, st.city, d.status, ' . $done_day
			. " ORDER BY CASE WHEN d.status = 'done' THEN 1 ELSE 0 END, hung_day DESC LIMIT 2000"; // the live routes first
		$out = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is built above from the ZDH_DB table helpers, fixed expressions and a prepare()d WHERE clause
			$status = (string) $r['status'];
			$day    = 'done' === $status ? (string) $r['hung_day'] : $today;
			if ( '' === trim( (string) $r['street'] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}/', $day ) ) {
				continue;
			}
			$low  = is_numeric( $r['low'] ?? null ) && (int) $r['low'] > 0 ? (int) $r['low'] : null;
			$high = is_numeric( $r['high'] ?? null ) && (int) $r['high'] > 0 ? (int) $r['high'] : null;
			$out[] = array(
				'street' => (string) $r['street'],
				'zip'    => substr( (string) $r['zip'], 0, 5 ),
				'city'   => (string) $r['city'],
				'date'   => substr( $day, 0, 10 ),
				'status' => $status,
				'houses' => (int) $r['houses'],
				'low'    => ( null !== $low && null !== $high ) ? min( $low, $high ) : null,
				'high'   => ( null !== $low && null !== $high ) ? max( $low, $high ) : null,
			);
		}
		return $out;
	}

	public static function descriptor(): array {
		return array(
			'verb'          => self::VERB,
			'provider'      => 'doorhangers',
			'app'           => 'doorhangers',
			'tier'          => 'viewer',
			'needs_app'     => true,
			'callback'      => array( __CLASS__, 'lookup_for_chat' ),
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'summary'       => 'Whether a street address got a door hanger, and when (an address, never a person).',
		);
	}

	public static function register( $caps ) {
		if ( ! is_array( $caps ) ) {
			$caps = array();
		}
		$d = self::descriptor();
		$caps[ $d['verb'] ] = $d;
		$caps[ self::VERB_LIST ] = array(
			'verb'          => self::VERB_LIST,
			'provider'      => 'doorhangers',
			'app'           => 'doorhangers',
			'tier'          => 'viewer',
			'needs_app'     => true,
			'callback'      => array( __CLASS__, 'list_for_chat' ),
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'summary'       => 'The door-hanger routes to be done and in progress: streets, house counts, who, by when, which hours.',
		);
		$caps[ self::VERB_PLAN ] = array(
			'verb'          => self::VERB_PLAN,
			'provider'      => 'doorhangers',
			'app'           => 'doorhangers',
			'tier'          => 'staff',
			'needs_app'     => true,
			'callback'      => array( __CLASS__, 'plan_confirmed' ),
			'preview'       => array( __CLASS__, 'plan_preview' ),
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => true,
			'summary'       => 'Plan a door-hanger route for someone from street names (the address map\'s houses on them); it waits for a press.',
		);
		if ( class_exists( 'ZDH_Area' ) ) { // doorhangers.area_houses, doorhangers.hung_streets
			foreach ( ZDH_Area::descriptors() as $verb => $d ) {
				$caps[ $verb ] = $d;
			}
		}
		return $caps;
	}

	/**
	 * The registry's callback. $payload['query'] is one address line. The asker is the session (the registry sets it;
	 * this check is the app's own floor): must hold the app, never the kiosk.
	 */
	public static function lookup_for_chat( array $payload ): array {
		$res = array( 'success' => false, 'verb' => self::VERB, 'message' => '' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || ! zdh_user_can_use( $uid ) ) {
			$res['message'] = zdh_is_kiosk( $uid ) ? 'Doorhangers is not available on the shared device.' : 'You do not hold the Doorhangers app.';
			return $res;
		}
		$q = trim( (string) ( $payload['query'] ?? $payload['address'] ?? '' ) );
		if ( '' === $q ) {
			$res['success'] = true;
			$res['message'] = 'Which address?';
			return $res;
		}
		$r = self::answer( $q );
		return array_merge( $res, array( 'success' => true ), $r );
	}

	/** doorhangers.list: the routes, for the asker (the session). $payload['scope'] 'mine' | 'all' (default all). */
	public static function list_for_chat( array $payload ): array {
		$res = array( 'success' => false, 'verb' => self::VERB_LIST, 'message' => '', 'routes' => array() );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || ! zdh_user_can_use( $uid ) ) {
			$res['message'] = zdh_is_kiosk( $uid ) ? 'Doorhangers is not available on the shared device.' : 'You do not hold the Doorhangers app.';
			return $res;
		}
		$scope = ( 'mine' === (string) ( $payload['scope'] ?? '' ) || ! zdh_user_is_admin( $uid ) ) ? 'mine' : 'all'; // everyone's routes: the admin tier only
		$res['success'] = true;
		$res['scope']   = $scope;
		$res['routes']  = (array) ZDH_Plan::list_routes( $uid, $scope );
		$res['message'] = $res['routes'] ? implode( "\n", array_map( array( __CLASS__, 'list_line' ), $res['routes'] ) ) : ( 'mine' === $scope ? 'Nothing is planned for you.' : 'No route is planned or in progress.' );
		return $res;
	}

	/** One route of the list, as the chat shows it: which, where, how many houses, who, by when, which hours. */
	private static function list_line( array $r ): string {
		$due  = '' !== (string) ( $r['due_by'] ?? '' ) ? strtotime( (string) $r['due_by'] ) : false;
		$n    = (int) ( $r['houses'] ?? 0 );
		$bits = array_filter( array(
			/* translators: %d: how many houses */
			sprintf( _n( '%d house', '%d houses', $n, 'zorderz' ), $n ),
			(string) ( $r['assigned_name'] ?? '' ),
			/* translators: %s: a day */
			$due ? sprintf( __( 'by %s', 'zorderz' ), date_i18n( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'D, M j' ) : 'D, M j', $due ) ) : '',
			(string) ( $r['hours_text'] ?? '' ),
			'in_progress' === (string) ( $r['status'] ?? '' ) ? __( 'being walked', 'zorderz' ) : '',
		), 'strlen' );
		$where = trim( (string) ( $r['streets'] ?? '' ) . ( '' !== (string) ( $r['city'] ?? '' ) ? ' (' . $r['city'] . ')' : '' ) );
		return '- #' . (int) ( $r['id'] ?? 0 ) . ' ' . ( '' !== $where ? $where : (string) ( $r['name'] ?? '' ) ) . ': ' . implode( ' · ', $bits );
	}

	/**
	 * doorhangers.plan on the press of Confirm: the route the preview kept under its token is made, by the person who
	 * asked for it. Without a press, or without a preview, nothing is planned.
	 */
	public static function plan_confirmed( array $payload ): array {
		$uid = (int) get_current_user_id();
		if ( empty( $payload['confirmed'] ) || $uid <= 0 || $uid !== (int) ( $payload['user_id'] ?? 0 ) ) {
			return array( 'success' => false, 'verb' => self::VERB_PLAN, 'message' => __( 'A route is planned only when a person presses the button in the chat.', 'zorderz' ), 'side_effect' => true );
		}
		$r = ZDH_Plan::create( (string) ( $payload['token'] ?? '' ), $uid );
		return array( 'verb' => self::VERB_PLAN ) + $r;
	}

	/**
	 * doorhangers.plan before the press. The model only proposes; what counts is worked out here: the houses are the
	 * address map's own on those streets (a street it does not know is named back, never made up), the person holds the
	 * app (planning for somebody else is an administrator's), the day and the hours are read. The person must have asked
	 * for a route in this message, and somebody other than themselves must be named in it: a name only the model wrote is
	 * not used. Writes nothing but the route under its token, for ten minutes.
	 *
	 * @param array $args streets[], city, zip, for, due_by, hours, houses, piece, notes; user_id
	 * @param array $ctx  message: the person's own words; nth: which route of this answer it is
	 * @return array the shape a write's `preview` answers in (ZANA_Actions)
	 */
	public static function plan_preview( array $args, array $ctx = array() ): array {
		$no     = static function ( string $say ): array { return array( 'ok' => false, 'message' => $say ); };
		$how_to = ' ' . __( 'Say the streets (and the town or the postal code), who walks it, by when, and in which hours, in one message, for example: "plan a route on Example Dr and Sample Ct for me by Friday, 9 to 11 or 3 to 6".', 'zorderz' );
		$uid    = (int) ( $args['user_id'] ?? 0 );
		if ( $uid <= 0 || ! zdh_user_can_use( $uid ) ) {
			return $no( __( 'Doorhangers is not on your account.', 'zorderz' ) );
		}
		if ( (int) ( $ctx['nth'] ?? 1 ) > 1 ) {
			return $no( __( 'I plan one route at a time. Ask for the next one once this one is made.', 'zorderz' ) );
		}
		$text = static function ( $v, int $max ): string { return is_scalar( $v ) ? mb_substr( trim( (string) $v ), 0, $max ) : ''; };
		$own  = mb_strtolower( (string) ( $ctx['message'] ?? '' ) );
		if ( ! preg_match( '/\b(plan|map|chart|make|create|set\s+up|build|assign|give|turn|formal(?:ize|ise)?|schedule|put)\b/u', $own ) ) {
			return $no( __( 'I only plan a door-hanger route when you ask me to.', 'zorderz' ) . $how_to );
		}
		$for = trim( $text( $args['for'] ?? '', 80 ), " \t\"'@" );
		if ( '' === $for || self::is_self( $for, $uid ) ) {
			$for = 'me';
		} elseif ( ! self::named_in( $for, $own ) ) {
			return $no( __( 'Who should walk it? Name the person in your message (or say "for me").', 'zorderz' ) );
		}
		$streets = array();
		foreach ( (array) ( $args['streets'] ?? array() ) as $s ) {
			$s = $text( $s, 80 );
			if ( '' !== $s ) {
				$streets[] = $s;
			}
		}
		if ( ! $streets ) {
			return $no( __( 'Which streets? Name one or more and I will plan the route from the houses the address map has on them.', 'zorderz' ) . $how_to );
		}
		$p = ZDH_Plan::preview( array(
			'streets' => array_slice( $streets, 0, 12 ),
			'city'    => $text( $args['city'] ?? '', 60 ),
			'zip'     => $text( $args['zip'] ?? '', 12 ),
			'for'     => $for,
			'due_by'  => $text( $args['due_by'] ?? '', 40 ),
			'hours'   => $text( $args['hours'] ?? '', 60 ),
			'houses'  => is_numeric( $args['houses'] ?? null ) ? (int) $args['houses'] : 0,
			'piece'   => $text( $args['piece'] ?? '', 60 ),
			'notes'   => $text( $args['notes'] ?? '', 500 ),
		), $uid );
		if ( empty( $p['ok'] ) ) {
			return $no( '' !== (string) ( $p['message'] ?? '' ) ? (string) $p['message'] : __( 'Doorhangers could not plan that route just now.', 'zorderz' ) );
		}
		$s   = (array) $p['summary'];
		$you = ! empty( $s['for']['is_you'] );
		$who = (string) ( $s['for']['name'] ?? '' );
		return array(
			'ok'    => true,
			'alone' => true,
			'args'  => array( 'token' => (string) $p['token'] ),
			'what'  => self::route_words( $s, $you, $who ),
			'lines' => self::route_lines( $s, $you, $who ),
		);
	}

	/** "plan a door-hanger route of 14 houses on Example Dr for you, by Fri, May 8" */
	private static function route_words( array $s, bool $you, string $who ): string {
		/* translators: 1: how many houses, 2: the streets */
		$out = sprintf( _n( 'plan a door-hanger route of %1$d house on %2$s', 'plan a door-hanger route of %1$d houses on %2$s', (int) $s['houses'], 'zorderz' ), (int) $s['houses'], implode( ', ', array_slice( (array) $s['streets'], 0, 3 ) ) );
		/* translators: %s: a person's name */
		$out .= $you ? ' ' . __( 'for you', 'zorderz' ) : ( '' !== $who ? ' ' . sprintf( __( 'for %s', 'zorderz' ), $who ) : '' );
		/* translators: %s: a day, e.g. Fri, May 8 */
		return $out . ( '' !== (string) $s['due_text'] ? sprintf( __( ', by %s', 'zorderz' ), (string) $s['due_text'] ) : '' );
	}

	/** The route, line by line, as the card lists it: what the map found, and what it had to decide. */
	private static function route_lines( array $s, bool $you, string $who ): array {
		$min  = (int) ( $s['est_min'] ?? 0 );
		$walk = '';
		if ( $min >= 60 ) {
			/* translators: %s: hours, e.g. 1.5 */
			$walk = sprintf( __( 'about %s hours of walking', 'zorderz' ), (string) round( $min / 60, 1 ) );
		} elseif ( $min > 0 ) {
			/* translators: %d: minutes */
			$walk = sprintf( _n( 'about %d minute of walking', 'about %d minutes of walking', $min, 'zorderz' ), $min );
		}
		$town  = trim( (string) $s['city'] . ' ' . (string) $s['zip'] );
		$lines = array(
			__( 'Route:', 'zorderz' ) . ' ' . (string) $s['name'],
			__( 'Streets:', 'zorderz' ) . ' ' . implode( ', ', (array) $s['streets'] ) . ( '' !== $town ? ' (' . $town . ')' : '' ),
			__( 'Houses:', 'zorderz' ) . ' ' . (int) $s['houses'] . ( '' !== $walk ? ', ' . $walk : '' ),
			__( 'For:', 'zorderz' ) . ' ' . ( $you ? __( 'you', 'zorderz' ) : $who ),
			__( 'By:', 'zorderz' ) . ' ' . ( '' !== (string) $s['due_text'] ? (string) $s['due_text'] : __( 'no date', 'zorderz' ) ),
			__( 'Hours:', 'zorderz' ) . ' ' . ( '' !== (string) $s['hours_text'] ? (string) $s['hours_text'] : __( 'any', 'zorderz' ) ),
		);
		if ( '' !== trim( (string) $s['piece'] ) ) {
			$lines[] = __( 'Piece:', 'zorderz' ) . ' ' . (string) $s['piece'];
		}
		if ( '' !== trim( (string) $s['notes'] ) ) {
			$lines[] = __( 'Notes:', 'zorderz' ) . ' ' . (string) $s['notes'];
		}
		if ( ! empty( $s['missing'] ) ) {
			/* translators: %s: street names */
			$lines[] = sprintf( __( 'Left out, because the address map has no houses there: %s', 'zorderz' ), implode( ', ', (array) $s['missing'] ) );
		}
		foreach ( (array) $s['lookup'] as $note ) {
			$lines[] = (string) $note;
		}
		return $lines;
	}

	/** Do these words mean the person asking? "me", or nothing but their own name or login (a last name two people share is not enough). */
	private static function is_self( string $words, int $uid ): bool {
		$w = mb_strtolower( $words );
		if ( in_array( $w, array( 'me', 'my', 'myself', 'i', 'self', 'you' ), true ) ) {
			return true;
		}
		$u = get_userdata( $uid );
		if ( ! $u ) {
			return false;
		}
		$mine = preg_split( '/\s+/u', mb_strtolower( implode( ' ', array( (string) ( $u->display_name ?? '' ), (string) ( $u->user_login ?? '' ), (string) ( $u->first_name ?? '' ), (string) ( $u->last_name ?? '' ) ) ) ), -1, PREG_SPLIT_NO_EMPTY );
		return array() === array_diff( (array) preg_split( '/\s+/u', $w, -1, PREG_SPLIT_NO_EMPTY ), (array) $mine );
	}

	/** Is a whole word of this name in what the person typed? */
	private static function named_in( string $name, string $own ): bool {
		foreach ( (array) preg_split( '/\s+/u', mb_strtolower( $name ) ) as $t ) {
			if ( mb_strlen( $t ) >= 2 && preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $t, '/' ) . '(?![\p{L}\p{N}])/u', $own ) ) {
				return true;
			}
		}
		return false;
	}

	/** The filter form: null in, the answer out. */
	public static function lookup_filter( $pre, $address ) {
		if ( null !== $pre ) {
			return $pre;
		}
		$address = trim( (string) $address );
		return '' === $address ? null : self::answer( $address );
	}

	/** One address → {status, sentence, date, drop_id, distance_m, corrected}. */
	public static function answer( string $address ): array {
		$one    = ZDH_DB::lookup( $address, true );
		$one    = is_array( $one ) ? $one : array();
		$status = (string) ( $one['status'] ?? 'none' );
		$match  = ( ! empty( $one['matches'] ) && is_array( $one['matches'] ) ) ? $one['matches'][0] : null;
		$date   = $match ? substr( (string) ( $match['drop_date'] ?? $match['delivered_at'] ?? '' ), 0, 10 ) : '';
		$dist   = null;
		if ( ! empty( $one['nearby']['houses'][0]['dist_m'] ) ) {
			$dist = (int) $one['nearby']['houses'][0]['dist_m'];
		}
		$typed  = substr( $address, 0, 120 );
		switch ( $status ) {
			case 'delivered':
				$s = $typed . ' got a door hanger' . ( $date ? ' on ' . $date : '' ) . '.';
				break;
			case 'likely':
				$s = $typed . ' is inside a street range that was covered' . ( $date ? ' on ' . $date : '' ) . ' (likely delivered).';
				break;
			case 'street_partial':
				$s = 'Part of that street was covered, but not that number.';
				break;
			case 'planned':
				$s = $typed . ' is on a planned route that has not been walked yet.';
				break;
			case 'invalid':
				$s = 'That does not read as a street address.';
				break;
			default:
				$s = 'No record of a door hanger at ' . $typed . '.' . ( null !== $dist ? ' The nearest route came within ' . $dist . ' m.' : '' );
		}
		return array(
			'status'     => $status,
			'sentence'   => $s,
			'date'       => $date,
			'drop_id'    => $match ? (int) ( $match['drop_id'] ?? 0 ) : 0,
			'distance_m' => $dist,
			'corrected'  => $one['corrected'] ?? null,
		);
	}
}

ZDH_Bridge::init();
