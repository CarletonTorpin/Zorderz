<?php
/**
 * ZML_Privacy_View — Media for an account in Privacy View (the platform's ZDZ_Privacy_View), to look only.
 *
 * Media stays closed to such an account until an administrator opens it (Zorderz → Settings, "Media in Privacy View":
 * option zml_privacy_view_mode, off by default). Opened, the account may read one thing, the list, and every photo in it
 * is the platform's placeholder. This class is the app's own part, where the data is:
 *
 *   the list      list_for_account() is the whole of what the account is given: the TEAM's photos as a person who uses the
 *                 app sees them, never a private one and never an administrator's "all"; it has none of its own and none
 *                 shared with it. Each photo is built from nothing, field by field: its number, kind, dates, a clip's
 *                 length, how many drawings and notes the WHOLE team may see on it, and its addresses at the photo
 *                 server. Its title, note, place, file name, keywords, who took it and who owns it are not sent at all,
 *                 and every may-do flag is false.
 *   its addresses the account's own (gated()): the photo's number is written with a leading zero, so a browser that kept a
 *                 team member's photo holds nothing under the address the account is given.
 *   two filters   Notes, and a day (or Today, or Week). Not a person, not "for me", not "private", not "here" (to search by
 *                 place is to ask where a photo was taken) and not a keyword (words a person typed). A request that
 *                 carries any of those is refused, never quietly widened. The place in the list is always the sealed one.
 *   its own lock  guard() ends every other request of this app's for the account before its handler runs. The platform's
 *                 gate refuses them first; this holds if that list is ever widened by mistake.
 *   one ask       the account may ask a person to show it one photo (the platform's asks). askable() says which: a picture
 *                 its own list shows it. Nothing here ever shows a photo.
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZML_Privacy_View {

	/** off | look: whether Media is open (to look only) to an account in Privacy View. */
	const MODE_OPTION = 'zml_privacy_view_mode';

	const APPS = array( 'zdz-media', 'zdz-media-all' );

	/** The only request of this app the account may make, with the only fields it may carry. */
	const READS = array(
		'zml_list' => array( 'scope', 'media_type', 'offset', 'limit', 'cursor', 'facets', 'notes', 'when' ),
	);

	/** Filters the account may not use: a request that carries one is refused. */
	const CLOSED = array( 'who', 'forme', 'priv', 'lat', 'lng', 'tag', 'batch' );

	/** Photos a page, and on the home card. */
	const PAGE        = 40;
	const PAGE_WIDGET = 12;

	/** The only "where it came from" words sent (the page tells these two apart); any other is sent as ''. */
	const SOURCES = array( 'zdz-camera', 'zdz-sketch-pad' );

	/** The kinds the account may ask to see: pictures the platform can draw again from their pixels, never a clip. */
	const ASKABLE = array( 'photo', 'sketch', 'image' );

	/** What the list reads its rows with (the app's own filtered list). Missing any of them, Media stays closed. */
	const NEEDS = array( 'zml_filtered_page', 'zml_filter_sig', 'zml_cursor_seal', 'zml_cursor_open', 'zml_browses_team' );

	private static $booted = false;

	/** Hooked as the app's file loads: the platform's gate asks before any app boots. */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_page_apps', array( __CLASS__, 'page_apps' ) );
		add_filter( 'zdz_privacy_view_net_actions', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_net_value_keys', array( __CLASS__, 'value_keys' ) );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'phrases' ) );
		add_filter( 'zdz_privacy_view_askable', array( __CLASS__, 'askable' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 );   // admin-ajax.php runs this before the request's handler
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'row' ) );
	}

	/* ─────────────────────────────────────────────── the switch and the lists */

	/** Is the signed-in account (or this one) in Privacy View? If that cannot be read, yes: closed. */
	public static function on( $uid = null ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;   // no Privacy View on this site: no such account exists
		}
		try {
			return (bool) ( null === $uid ? ZDZ_Privacy_View::is_on() : ZDZ_Privacy_View::is_on( (int) $uid ) );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** Can the list be made here? */
	public static function ready(): bool {
		foreach ( self::NEEDS as $fn ) {
			if ( ! function_exists( $fn ) ) {
				return false;
			}
		}
		return defined( 'ZML_FEED_TYPES' );
	}

	/** Has an administrator opened Media, to look only, to accounts in Privacy View? Anything unreadable is no. */
	public static function open(): bool {
		return 'look' === get_option( self::MODE_OPTION, 'off' ) && self::ready();
	}

	public static function allowed_apps( $apps ) {
		return self::with( $apps, self::APPS );
	}

	/** The account's one read; also what the platform's second reader checks. */
	public static function allowed_ajax( $actions ) {
		return self::with( $actions, array_keys( self::READS ) );
	}

	public static function ajax_keys( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		return self::open() ? self::READS + $rows : $rows;
	}

	/** The full-screen gallery: its page is sent with the app list, because the account's request for a page is refused. */
	public static function page_apps( $apps ) {
		return self::with( $apps, array( 'zdz-media-all' ) );
	}

	/** Fields of the list whose one word is the app's own ("photo", "zdz-camera", "team"). */
	public static function value_keys( $keys ) {
		return self::with( $keys, array( 'media_type', 'source_app', 'scope' ) );
	}

	/** Phrases the two screens write themselves, never a person's words. */
	const PHRASES = array( 'My Photos', 'Shared with me', 'See All', 'Media Library', 'Library scope', 'Filter by type' );

	public static function phrases( $phrases ) {
		return self::with( $phrases, self::PHRASES );
	}

	private static function with( $list, array $more ): array {
		$list = is_array( $list ) ? $list : array();
		return self::open() ? array_values( array_unique( array_merge( $list, $more ) ) ) : $list;
	}

	/* ──────────────────────────────────────────────────────────── the lock */

	/** The app's own lock: for the account, any request of this app but the one read (or any, while closed) ends here. */
	public static function guard(): void {
		$ajax = ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
		if ( ! $ajax ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( trim( wp_unslash( $_REQUEST['action'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read only to refuse the request, never to act on it; compared with this app's own prefix and one fixed name
		if ( 0 !== strpos( $action, 'zml' ) || ! self::on() ) {
			return;
		}
		if ( ! self::open() || ! isset( self::READS[ $action ] ) ) {
			self::refuse();
		}
	}

	/** The refusal the platform itself gives. */
	public static function refuse(): void {
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => __( 'Not available in Privacy View.', 'zorderz' ) ), 403 );
	}

	/** What the page is told about the account: never an administrator here, nothing to upload, and that it is in Privacy View. */
	public static function page_config( array $cfg ): array {
		return self::on() ? array_merge( $cfg, array( 'is_admin' => false, 'pv' => true, 'maxUploadBytes' => 0 ) ) : $cfg;
	}

	/* ──────────────────────────────────────────────────────────── the list */

	/** The account's list. The list's handler hands the whole request here once the nonce and the sign-in are checked. */
	public static function list_for_account(): void {
		if ( ! self::open() ) {
			self::refuse();
			return;
		}
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		foreach ( self::CLOSED as $k ) {
			if ( isset( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller has checked the nonce; only whether the field is there is read
				self::refuse();
				return;
			}
		}
		$viewer = (int) get_current_user_id();
		$asked  = '' !== self::field( 'scope' ) ? sanitize_key( self::field( 'scope' ) ) : 'team';
		$reply  = array(
			'items' => array(), 'facets' => null, 'filtered' => false, 'has_more' => false, 'offset' => 0, 'cursor' => '',
			'scope' => 'team', 'is_admin' => false, 'pv' => true, 'today' => (string) current_time( 'Y-m-d' ),
		);
		if ( $viewer <= 0 || ! class_exists( 'ZDZ_User_Media' ) ) {
			wp_send_json_success( $reply );
			return;
		}
		if ( in_array( $asked, array( 'mine', 'shared' ), true ) ) {
			$reply['scope'] = $asked;   // it has no photos of its own, and nothing is shared with it by name
			wp_send_json_success( $reply );
			return;
		}
		$scope          = zml_browses_team( $viewer ) ? 'team' : 'public';   // as a person who uses the app sees them, or the public list
		$reply['scope'] = $scope;
		$type           = sanitize_key( self::field( 'media_type' ) );
		$type           = in_array( $type, (array) ZML_FEED_TYPES, true ) ? $type : '';
		$limit          = (string) self::PAGE_WIDGET === self::field( 'limit' ) ? self::PAGE_WIDGET : self::PAGE;   // the home card's page or the full one; nothing else

		$f = array();
		if ( ! in_array( self::field( 'notes' ), array( '', '0' ), true ) ) {
			$f['notes'] = true;
		}
		$when = self::field( 'when' );
		if ( in_array( $when, array( 'today', 'week' ), true ) || preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $when ) ) {
			$f['when'] = $when;
		}
		$reply['filtered'] = (bool) $f;

		$sig    = zml_filter_sig( 'pv:' . $scope . ':' . $limit, $type, $f );
		$token  = self::field( 'cursor' );
		$first  = '' === $token;
		$offset = $first ? 0 : zml_cursor_open( $token, $viewer, $sig );
		if ( $offset < 0 ) {
			wp_send_json_success( $reply );   // not a place in this list: it ends, quietly
			return;
		}
		// Both of these are set here and never read from a request: Notes counts only drawings the whole team may see, and
		// only the kinds a feed shows are listed (the public list would otherwise walk an estimate's sheets).
		list( $rows, $read, $more ) = zml_filtered_page( $viewer, $scope, $type, $f + array( 'team_layers' => true, 'feed_only' => true ), $limit, $offset );
		$cursor = zml_cursor_seal( $offset + (int) $read, $viewer, $sig );
		$counts = self::team_counts_for( array_map( static function ( $r ) { return (int) ( $r['id'] ?? 0 ); }, (array) $rows ) );
		foreach ( (array) $rows as $r ) {
			$it = self::shape( (array) $r, $counts[ (int) ( $r['id'] ?? 0 ) ] ?? array( 0, 0 ), $scope );
			if ( null !== $it ) {
				$reply['items'][] = $it;
			}
		}
		$reply['cursor']   = (string) $cursor;
		$reply['has_more'] = '' !== $reply['cursor'] && (bool) $more;   // a place that cannot be sealed here: one page only
		if ( $first && '' !== self::field( 'facets' ) ) {
			$reply['facets'] = array( 'people' => array(), 'tags' => array() );   // no person and no keyword is offered
		}
		wp_send_json_success( $reply );
	}

	/**
	 * One photo, as the account is given it: a field that is not written here is not sent. Null for a row the scope does
	 * not show (never expected: the read already holds to the scope).
	 */
	public static function shape( array $m, array $counts, string $scope = 'team' ): ?array {
		$privacy = (string) ( $m['privacy'] ?? 'private' );
		$type    = (string) ( $m['media_type'] ?? 'photo' );
		if ( (int) ( $m['id'] ?? 0 ) <= 0 || ! self::seen_in( $scope, $privacy ) || ! in_array( $type, (array) ZML_FEED_TYPES, true ) ) {
			return null;
		}
		$clip   = function_exists( 'zml_extract_video_meta' ) ? zml_extract_video_meta( $m ) : array();
		$source = (string) ( $m['source_app'] ?? '' );
		$taken  = self::when( $m['captured_at'] ?? '' );
		return array(
			'id'                => (int) $m['id'],
			'title'             => '',
			'note'              => '',
			'media_type'        => $type,
			'source_app'        => in_array( $source, self::SOURCES, true ) ? $source : '',
			'thumbnail_url'     => self::gated( (string) ( $m['thumbnail_url'] ?? '' ) ),
			'thumbnail_2x_url'  => self::gated( (string) ( $m['thumbnail_2x_url'] ?? '' ) ),
			'file_url'          => self::gated( (string) ( $m['file_url'] ?? '' ) ),
			'privacy'           => $privacy,
			'created_at'        => self::when( $m['created_at'] ?? '' ),
			'captured_at'       => '' !== $taken ? $taken : null,
			'day'               => function_exists( 'zml_day_of' ) ? (string) zml_day_of( $m ) : '',
			'gps_lat'           => null,
			'gps_lng'           => null,
			'is_owner'          => false,
			'uploader_initials' => '',
			'owner_initials'    => '',
			'can_move'          => false,
			'owner_id'          => 0,
			'can_delete'        => false,
			'tags'              => array(),
			'can_tag'           => false,
			'can_share'         => false,
			'can_rotate'        => false,
			'marks_n'           => (int) ( $counts[0] ?? 0 ),
			'notes_n'           => (int) ( $counts[1] ?? 0 ),
			'can_mark'          => false,
			'is_video'          => 'video' === $type,
			'duration_ms'       => max( 0, (int) ( $clip['duration_ms'] ?? 0 ) ),
			'reel_id'           => '',   // a clip is never played for the account, so which reel it belongs to is not sent
			'seq'               => max( 0, (int) ( $clip['seq'] ?? 0 ) ),
			'pv'                => true,
		);
	}

	/** Does a list of this scope show a row with this visibility? */
	private static function seen_in( string $scope, string $privacy ): bool {
		return 'public' === $privacy || ( 'team' === $privacy && 'public' !== $scope );
	}

	/**
	 * The account's own address for a photo, made from the one everyone is handed, or '' when that is not an address of
	 * the photo server. Kept: where the site is, the photo's number, its token and which size. Not kept: when the row last
	 * changed ("v"), and any other key. The number has a leading zero, which the photo server reads as the same number
	 * and no team member's browser holds anything under.
	 */
	public static function gated( string $url ): string {
		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['query'] ) ) {
			return '';
		}
		$path = (string) ( $parts['path'] ?? '/' );
		if ( preg_match( '#wp-content|uploads|\.[a-z0-9]{2,5}\z|[^a-z0-9_/-]#i', $path ) ) {
			return '';   // a file's own address
		}
		$q = array();
		parse_str( (string) $parts['query'], $q );
		$id = isset( $q['zdz_media'] ) && is_string( $q['zdz_media'] ) && ctype_digit( $q['zdz_media'] ) ? (int) $q['zdz_media'] : 0;
		if ( $id <= 0 || ! isset( $q['t'] ) || ! is_string( $q['t'] ) || ! preg_match( '/\A[A-Za-z0-9_-]{8,128}\z/', $q['t'] )
			|| array_diff( array_keys( $q ), array( 'zdz_media', 't', 's', 'v' ) ) ) {
			return '';
		}
		$host = '';
		if ( ! empty( $parts['host'] ) ) {
			$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! preg_match( '/\A[A-Za-z0-9.-]+\z/', (string) $parts['host'] ) ) {
				return '';
			}
			$host = $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		}
		$size = in_array( $q['s'] ?? '', array( 'thumb', 'thumb2' ), true ) ? '&s=' . $q['s'] : '';
		return $host . $path . '?zdz_media=0' . $id . '&t=' . $q['t'] . $size;
	}

	/* ────────────────────────────────────────────── which photo may be asked for */

	/**
	 * zdz_privacy_view_askable: may this account ask a person to show it this photo? Only a picture its own list shows it:
	 * the team's (team or public) for an account that browses the team's photos, else a public one. Never a private one,
	 * never a clip. A yes another app gave stands; this only ever adds one.
	 */
	public static function askable( $ok, $row = array(), $account = 0 ): bool {
		if ( true === $ok ) {
			return true;
		}
		$account = (int) $account;
		if ( ! is_array( $row ) || $account <= 0 || (int) ( $row['id'] ?? 0 ) <= 0 || ! self::open() || ! self::on( $account ) ) {
			return false;
		}
		$type = (string) ( $row['media_type'] ?? '' );
		return in_array( $type, self::ASKABLE, true ) && in_array( $type, (array) ZML_FEED_TYPES, true )
			&& self::seen_in( zml_browses_team( $account ) ? 'team' : 'public', (string) ( $row['privacy'] ?? 'private' ) );
	}

	/* ──────────────────────────────────────────────────────────── small parts */

	/** One field of the request as text; a field sent as a list is no field. */
	private static function field( string $k ): string {
		$v = $_POST[ $k ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the caller has checked the nonce; every use compares the value with fixed words or one exact shape
		return is_scalar( $v ) ? trim( (string) wp_unslash( (string) $v ) ) : '';
	}

	/** A stored date and time as it is stored ("2027-03-09 15:30:00"), or ''. */
	public static function when( $v ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		return preg_match( '/\A\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?\z/', $v ) ? $v : '';
	}

	/** [ drawings, notes ] on a photo that the whole team may see: never one shown to chosen people or kept by its maker. */
	public static function team_counts( $raw ): array {
		if ( null === $raw || '' === $raw || ! class_exists( 'ZDZ_Media_Marks' ) || ! method_exists( 'ZDZ_Media_Marks', 'decode' ) ) {
			return array( 0, 0 );
		}
		try {
			$doc = ZDZ_Media_Marks::decode( $raw );
		} catch ( \Throwable $e ) {
			return array( 0, 0 );
		}
		$n     = 0;
		$notes = 0;
		foreach ( (array) ( $doc['layers'] ?? array() ) as $l ) {
			if ( ! is_array( $l ) || empty( $l['strokes'] ) || 'team' !== (string) ( $l['share'] ?? 'private' ) ) {
				continue;
			}
			$n++;
			foreach ( (array) $l['strokes'] as $s ) {
				if ( is_array( $s ) && isset( $s['n'] ) && is_string( $s['n'] ) && '' !== trim( $s['n'] ) ) {
					$notes++;
				}
			}
		}
		return array( $n, $notes );
	}

	/** team_counts() for a page of photos, in one read: [ id => [ drawings, notes ] ]. */
	public static function team_counts_for( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		if ( ! $ids || ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'marks_ready' ) || ! ZDZ_User_Media::marks_ready() ) {
			return $out;
		}
		$table = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, marks_json FROM {$table} WHERE id IN ({$in}) AND marks_json IS NOT NULL AND marks_json <> ''", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$table} is the prefix and the platform's own constant; {$in} is one %d for each id
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = self::team_counts( $r['marks_json'] );
		}
		return $out;
	}

	/* ──────────────────────────────────────────────────────────── the setting */

	public static function register_setting(): void {
		register_setting( 'zdz_core_settings_group', self::MODE_OPTION, array(
			'type'              => 'string',
			'default'           => 'off',
			'sanitize_callback' => static function ( $v ) { return 'look' === $v ? 'look' : 'off'; },
		) );
	}

	public static function row(): void {
		$look = 'look' === get_option( self::MODE_OPTION, 'off' );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Media in Privacy View', 'zorderz' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( self::MODE_OPTION ); ?>">
					<option value="off" <?php selected( ! $look ); ?>><?php esc_html_e( 'Off', 'zorderz' ); ?></option>
					<option value="look" <?php selected( $look ); ?>><?php esc_html_e( 'Look only', 'zorderz' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Whether an account in Privacy View may look at Media: the team\'s photos by the day, each as a placeholder, with no title, note, place, keyword or name. It can never add or change anything, and it sees a real photo only when a person it asks says yes to that one photo.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}
}
