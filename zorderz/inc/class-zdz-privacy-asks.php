<?php
/**
 * ZDZ_Privacy_Asks -- an account in Privacy View asks to see one photo; one administrator allows it for an hour, or denies it.
 *
 * Every photo reaches such an account as a grey placeholder. Where it needs to see one, it asks:
 *
 *  1. THE ASK. Under a placeholder the account presses "Ask to see" and types why, in one line (zdz_pv_ask: media_id and
 *     reason, nothing else). Only an account in Privacy View asks, and only for a picture (a photo, a sketch, an image:
 *     never a clip or a document) that is not private and that the app which showed it says is in the account's own list
 *     (the filter zdz_privacy_view_askable; nothing answers it, nothing is askable). Limits: one open ask a photo, five
 *     waiting at once, twenty a day, a reason of 200 characters, and a photo that was denied or taken back not again for a
 *     day. An ask nobody answers lapses after a day.
 *  2. ONE NOTICE, to the one administrator the account may message (Zorderz -> Privacy View; checked again on every use).
 *     Its words are fixed: no photo title, file name or customer word, because a notice shows on a lock screen. It opens
 *     /?zdz_pv_ask=<id>, where a sheet shows that administrator the photo as they see it, when it was taken and by whom,
 *     and the reason, with Allow for 1 hour and Deny. Only they decide: the administrator the notice went to, while they
 *     are still the one chosen. An account in Privacy View never can (administrator or not), nor the shared device, and a
 *     second decision changes nothing. That page cannot be framed by another site.
 *  3. WHAT AN APPROVAL OPENS: that one picture, for that one account, until the hour ends or someone presses Take back, and
 *     only at the approval's own address: the photo's full-size address with zdz_pva=<the ask's number>. The photo server
 *     sends it redrawn from its pixels (ZDZ_Privacy_View::clean_image(): no location, camera details or file name). The
 *     photo's plain addresses, its tiles among them, keep sending the placeholder, so no page holds the picture under an
 *     address it will ask for again after the hour. Nothing else about the photo changes.
 *  4. THE RECORD. Zorderz -> Privacy View lists every ask: the photo, the reason, who decided, when, until when, and Take
 *     back, which ends an approval at once. What was shown may live on in the account's chat, and the sheet says so.
 *
 * The record is one small table (db/migrate-privacy-asks.php); without it nothing can be asked, recorded or opened.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Privacy_Asks {

	const TABLE          = 'zdz_privacy_asks';
	const SCHEMA_OPTION  = 'zdz_privacy_asks_schema';
	const SCHEMA_VERSION = 1;
	const ALERT          = 'privacy_view_ask';
	const KIND           = 'photo';
	/** The pictures that can be asked for: never a clip (it cannot be redrawn from pixels) or a document. */
	const TYPES       = array( 'photo', 'sketch', 'image' );
	const ALLOW_FOR   = 3600;     // "Allow for 1 hour"
	const LAPSE       = 86400;    // an ask nobody answers lapses after a day
	const AGAIN_AFTER = 86400;    // a denied photo, or one taken back, cannot be asked for again for a day
	const DAY         = 86400;
	const MAX_WAITING = 5;
	const MAX_DAY     = 20;
	const MAX_REASON  = 200;
	const LIST_N      = 50;
	const LOCK_STALE  = 30;       // seconds after which a lock kept as a row was left by a request that died
	/** The address a notice opens: /?zdz_pv_ask=<id>. */
	const PARAM       = 'zdz_pv_ask';
	/** The key that makes a photo's address an approval's own: ?zdz_media=0<id>&t=<key>&zdz_pva=<ask number>. */
	const ADDR        = 'zdz_pva';

	/** Tests set the clock (seconds, UTC). */
	public static $now = null;
	private static $held = '';   // how this request holds the account's lock: 'named', 'row', or not at all

	public static function boot() {
		add_action( 'wp_ajax_zdz_pv_ask', array( __CLASS__, 'ajax_ask' ) );
		add_action( 'wp_ajax_zdz_pv_ask_state', array( __CLASS__, 'ajax_state' ) );
		add_filter( 'zdz_privacy_view_real_photo', array( __CLASS__, 'real_photo' ), 20, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 30 );
		add_action( 'template_redirect', array( __CLASS__, 'no_framing' ), 0 );
		add_filter( 'zdz_export_skip_table_suffixes', array( __CLASS__, 'stays_here' ) );
		// the administrator who answers changes: what still waits goes to the new one
		add_action( 'update_option_' . ZDZ_Privacy_View::DM_OPTION, array( __CLASS__, 'decider_changed' ), 10, 2 );
		add_action( 'add_option_' . ZDZ_Privacy_View::DM_OPTION, array( __CLASS__, 'decider_added' ), 10, 2 );
	}

	/** The record belongs to this site: it never travels in a Company Data file, and an approval cannot be imported. */
	public static function stays_here( $suffixes ) {
		$suffixes   = is_array( $suffixes ) ? $suffixes : array();
		$suffixes[] = substr( self::TABLE, 3 );   // "_privacy_asks"
		return $suffixes;
	}

	/** What a notice, and the sheet it opens, are titled. */
	public static function title() {
		return __( 'An account in Privacy View asks to see a photo', 'zorderz' );
	}

	public static function warning() {
		return __( 'Once shown, the photo may stay in that account\'s chat. Nothing here can take that back.', 'zorderz' );
	}

	/** add_option_<name> passes the name, then the value. */
	public static function decider_added( $option, $value ) {
		self::decider_changed( 0, $value );
	}

	/**
	 * The administrator chosen on the Privacy View page changed: every ask still waiting is sent to the new one, with a
	 * notice each, so none is stranded with someone who can no longer answer it. Nobody chosen: they wait, and lapse.
	 */
	public static function decider_changed( $old, $new ) {
		global $wpdb;
		$to = (int) $new;
		if ( (int) $old === $to || $to <= 0 || ! self::ready() || ! ZDZ_Privacy_View::dm_partner_ok( $to ) ) {
			return 0;
		}
		$cut  = self::at( self::now() - self::LAPSE );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, account_id FROM ' . self::table() . " WHERE state = 'asked' AND asked_at > %s AND notify_to <> %d ORDER BY id", $cut, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		$n    = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$moved = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET notify_to = %d WHERE id = %d AND state = 'asked' AND notify_to <> %d", $to, (int) $r['id'], $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
			if ( 1 === (int) $moved ) {
				self::notify( $to, (int) $r['id'], (int) $r['account_id'] );
				$n++;
			}
		}
		return $n;
	}

	/** The page an ask opens is never shown inside another site's frame. */
	public static function no_framing() {
		if ( isset( $_GET[ self::PARAM ] ) && function_exists( 'headers_sent' ) && ! headers_sent() ) {
			header( 'X-Frame-Options: SAMEORIGIN', true );
			header( "Content-Security-Policy: frame-ancestors 'self'", false );
		}
	}

	/* ================================================================== time and table */

	public static function now() {
		return null !== self::$now ? (int) self::$now : time();
	}

	/** A time as stored: UTC, "Y-m-d H:i:s". */
	public static function at( $t ) {
		return gmdate( 'Y-m-d H:i:s', (int) $t );
	}

	/** A stored UTC time as seconds; 0 for none. */
	public static function ts( $dt ) {
		$dt = is_string( $dt ) ? trim( $dt ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $dt ) || 0 === strpos( $dt, '0000' ) ) {
			return 0;
		}
		$t = strtotime( $dt . ' UTC' );
		return false === $t ? 0 : (int) $t;
	}

	/** A time of the media library as seconds: it keeps the site's own time, not UTC. */
	private static function site_ts( string $dt ): int {
		return self::ts( function_exists( 'get_gmt_from_date' ) && self::ts( $dt ) ? (string) get_gmt_from_date( $dt ) : $dt );
	}

	/** Is the table there? Nothing is asked, recorded or opened without it. */
	public static function ready() {
		return function_exists( 'get_option' ) && (int) get_option( self::SCHEMA_OPTION, 0 ) >= self::SCHEMA_VERSION;
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/* ================================================================== who */

	/** The signed-in account, if it is one in Privacy View; else 0. */
	public static function account() {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return $uid > 0 && ZDZ_Privacy_View::is_on( $uid ) ? $uid : 0;
	}

	/** An administrator who may look at the asks and take an approval back: never an account in Privacy View, never the shared device. */
	public static function admin_ok( $uid ) {
		return ZDZ_Privacy_View::dm_partner_ok( $uid );
	}

	/** The one who decides: the administrator chosen on the Privacy View page (dm_partner(), which checks them again). */
	public static function decider() {
		return (int) ZDZ_Privacy_View::dm_partner();
	}

	public static function may_decide( $uid ) {
		$uid = (int) $uid;
		return $uid > 0 && $uid === self::decider() && self::admin_ok( $uid );
	}

	/** May this administrator decide THIS ask? The one it was sent to, while they are still the one chosen. */
	public static function may_decide_ask( $uid, array $a ) {
		return self::may_decide( $uid ) && (int) $uid === (int) ( $a['notify_to'] ?? 0 );
	}

	/* ================================================================== the photo */

	/** The photo's row (the theme's own media table), or null. */
	public static function photo( $media_id ) {
		global $wpdb;
		$media_id = (int) $media_id;
		if ( $media_id <= 0 || ! class_exists( 'ZDZ_User_Media' ) || ! isset( $wpdb ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, user_id, privacy, media_type, wp_attachment_id, file_url, thumbnail_url, share_token, created_at, updated_at, captured_at FROM ' . $wpdb->prefix . ZDZ_User_Media::TABLE . ' WHERE id = %d', $media_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		return is_array( $row ) ? $row : null;
	}

	/**
	 * May this account ask for this photo? A picture (not a clip, not a document), never private, and one the app that
	 * showed it says is in the account's list (zdz_privacy_view_askable). Only a true answer counts: no app, no yes.
	 */
	public static function askable( $row, $account ) {
		$account = (int) $account;
		if ( ! is_array( $row ) || $account <= 0 || (int) ( $row['id'] ?? 0 ) <= 0
			|| ! in_array( (string) ( $row['privacy'] ?? 'private' ), array( 'team', 'public' ), true )
			|| ! in_array( (string) ( $row['media_type'] ?? '' ), self::TYPES, true ) ) {
			return false;
		}
		return true === apply_filters( 'zdz_privacy_view_askable', false, $row, $account );
	}

	/* ================================================================== the record */

	public static function get( $ask_id ) {
		global $wpdb;
		$ask_id = (int) $ask_id;
		if ( $ask_id <= 0 || ! self::ready() ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $ask_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		return is_array( $r ) ? $r : null;
	}

	/** This account's newest ask for this photo, or null. */
	private static function latest( $account, $media_id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE account_id = %d AND media_id = %d AND kind = %s ORDER BY id DESC LIMIT 1', (int) $account, (int) $media_id, self::KIND ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		return is_array( $r ) ? $r : null;
	}

	/** What an ask says now: asked | lapsed | allowed | expired | denied | taken_back. */
	public static function state_of( array $a, $now = null ) {
		$now = null === $now ? self::now() : (int) $now;
		$st  = (string) ( $a['state'] ?? '' );
		if ( 'asked' === $st ) {
			return self::ts( $a['asked_at'] ?? '' ) + self::LAPSE > $now ? 'asked' : 'lapsed';
		}
		if ( 'allowed' === $st ) {
			return self::ts( $a['until_at'] ?? '' ) > $now ? 'allowed' : 'expired';
		}
		return in_array( $st, array( 'denied', 'taken_back' ), true ) ? $st : 'unknown';
	}

	/** Is this ask a live approval of this account for this photo? The question the photo server's answer rests on. */
	public static function live_ask( $ask_id, $account, $media_id ) {
		global $wpdb;
		$ask_id   = (int) $ask_id;
		$account  = (int) $account;
		$media_id = (int) $media_id;
		if ( $ask_id <= 0 || $account <= 0 || $media_id <= 0 || ! self::ready() || ! isset( $wpdb ) ) {
			return false;
		}
		$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE id = %d AND account_id = %d AND media_id = %d AND kind = %s AND state = 'allowed' AND until_at > %s", $ask_id, $account, $media_id, self::KIND, self::at( self::now() ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		return (int) $n > 0;
	}

	/** The approval a photo's address names: zdz_pva=<ask number>, only on the full-size address (no s=); else 0. */
	public static function asked_approval() {
		if ( isset( $_GET['s'] ) ) {
			return 0;   // a smaller size is never the approval's address
		}
		$a = $_GET[ self::ADDR ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- held to digits on the next line
		return is_string( $a ) && preg_match( '/^[1-9]\d{0,11}$/', $a ) ? (int) $a : 0;
	}

	/**
	 * Why this account may not ask for this photo now ('' = it may). Read the same way by the button (state_for()) and by
	 * the ask itself, under the account's lock.
	 */
	public static function blocked( $account, $media_id ) {
		global $wpdb;
		$account  = (int) $account;
		$media_id = (int) $media_id;
		if ( self::decider() <= 0 ) {
			return 'nobody';   // an ask would wait for no one
		}
		$now  = self::now();
		$t    = self::table();
		$open = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$t} WHERE account_id = %d AND media_id = %d AND kind = %s AND ( ( state = 'asked' AND asked_at > %s ) OR ( state = 'allowed' AND until_at > %s ) OR ( state = 'denied' AND decided_at > %s ) OR ( state = 'taken_back' AND taken_back_at > %s ) ) ORDER BY id DESC LIMIT 1", $account, $media_id, self::KIND, self::at( $now - self::LAPSE ), self::at( $now ), self::at( $now - self::AGAIN_AFTER ), self::at( $now - self::AGAIN_AFTER ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table is $wpdb->prefix plus a class constant
		if ( 'asked' === $open ) {
			return 'already_asked';
		}
		if ( 'allowed' === $open ) {
			return 'already_allowed';
		}
		if ( 'denied' === $open || 'taken_back' === $open ) {
			return 'not_again_yet';
		}
		$waiting = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE account_id = %d AND state = 'asked' AND asked_at > %s", $account, self::at( $now - self::LAPSE ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table is $wpdb->prefix plus a class constant
		if ( $waiting >= self::MAX_WAITING ) {
			return 'limit_waiting';
		}
		$day = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE account_id = %d AND asked_at > %s", $account, self::at( $now - self::DAY ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table is $wpdb->prefix plus a class constant
		return $day >= self::MAX_DAY ? 'limit_day' : '';
	}

	/** The reason as one line of plain text, at most 200 characters; null when there is none or it is too long. */
	public static function clean_reason( $s ) {
		if ( ! is_string( $s ) || ! preg_match( '//u', $s ) ) {
			return null;
		}
		// one line: no line breaks, no control or format characters (marks that turn the text around, characters that hide
		// text), no blank "letters"
		$s = (string) preg_replace( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}\x{034F}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]+/u', ' ', $s );
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		return '' === $s || mb_strlen( $s, 'UTF-8' ) > self::MAX_REASON || ! preg_match( '/[\p{L}\p{N}]/u', $s ) ? null : $s;
	}

	private static function no( $why, array $more = array() ) {
		return array_merge( array( 'ok' => false, 'why' => (string) $why ), $more );
	}

	/**
	 * One ask at a time per account: the limits are read and the row written under one lock. MySQL's named lock: 1 is ours,
	 * 0 is another request's (never taken from it), and it ends with the connection, so a request that dies leaves nothing
	 * behind. Any other answer means that this database has no such lock (SQLite, for one): then it is one options row per
	 * account, as the passkey and the sign-in codes do it.
	 */
	private static function lock( $account ) {
		global $wpdb;
		$got = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', self::lock_name( $account ) ) );
		self::$held = '1' === $got ? 'named' : ( '0' !== $got && self::row_lock( $account ) ? 'row' : '' );
		return '' !== self::$held;
	}

	private static function unlock( $account ) {
		global $wpdb;
		if ( 'named' === self::$held ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name( $account ) ) );
		} elseif ( 'row' === self::$held ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::lock_row( $account ) ) );
		}
		self::$held = '';
	}

	/**
	 * The lock as a row: option_name is unique, so of two requests only one can make it. Tried every tenth of a second for
	 * a second. A row older than LOCK_STALE seconds was left by a request that died: it is removed, and only if it is still
	 * that same row.
	 */
	private static function row_lock( $account ) {
		global $wpdb;
		if ( empty( $wpdb->options ) ) {
			return false;
		}
		$row = self::lock_row( $account );
		for ( $try = 0; $try <= 10; $try++ ) {
			if ( $try > 0 ) {
				usleep( 100000 );
			}
			$now = self::now();
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $row, (string) $now ) ) ) {
				return true;
			}
			$since = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $row ) );
			if ( null !== $since && $now - (int) $since > self::LOCK_STALE ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $row, (string) $since ) );
			}
		}
		return false;
	}

	private static function lock_row( $account ) {
		return 'zdz_pv_ask_lock_' . (int) $account;
	}

	/** The lock's name holds the table's own prefix: two sites on one database server never wait for each other. */
	private static function lock_name( $account ) {
		return substr( 'zdz_pv_ask_' . md5( self::table() ), 0, 40 ) . '_' . (int) $account;
	}

	/**
	 * The account asks to see one photo. Returns array( ok => false, why ) or array( ok => true, id ). Records the ask and
	 * sends the one notice. Never opens anything: only a decision does.
	 */
	public static function ask( $account, $media_id, $reason ) {
		global $wpdb;
		$account  = (int) $account;
		$media_id = (int) $media_id;
		if ( $account <= 0 || ! ZDZ_Privacy_View::is_on( $account ) ) {
			return self::no( 'not_account' );
		}
		if ( ! self::ready() ) {
			return self::no( 'not_ready' );
		}
		$why = self::clean_reason( $reason );
		if ( null === $why ) {
			return self::no( 'reason' );
		}
		if ( ! self::askable( self::photo( $media_id ), $account ) ) {
			return self::no( 'not_askable' );
		}
		$to = self::decider();
		if ( $to <= 0 ) {
			return self::no( 'nobody' );
		}
		if ( ! self::lock( $account ) ) {
			return self::no( 'busy' );
		}
		try {
			$stop = self::blocked( $account, $media_id );
			if ( '' !== $stop ) {
				return self::no( $stop );
			}
			$ok = $wpdb->insert( self::table(), array(
				'kind'       => self::KIND,
				'account_id' => $account,
				'media_id'   => $media_id,
				'reason'     => $why,
				'state'      => 'asked',
				'asked_at'   => self::at( self::now() ),
				'notify_to'  => $to,
			), array( '%s', '%d', '%d', '%s', '%s', '%s', '%d' ) );
			$id = (int) $wpdb->insert_id;
		} finally {
			self::unlock( $account );
		}
		if ( ! $ok || $id <= 0 ) {
			return self::no( 'not_saved' );
		}
		self::notify( $to, $id, $account );
		return array( 'ok' => true, 'id' => $id );
	}

	/** The one notice: fixed words only, and the address of the sheet. */
	private static function notify( $to, $ask_id, $account ) {
		if ( ! class_exists( 'ZDZ_Alert_Router' ) || ! method_exists( 'ZDZ_Alert_Router', 'send' ) ) {
			error_log( 'Zorderz Privacy View: an ask to see a photo was recorded, with no notice (the alert router is not here).' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one fixed line for the site's log
			return;
		}
		ZDZ_Alert_Router::send( self::ALERT, (int) $to, self::title(), __( 'Open it to see the photo, then allow it for an hour or deny it.', 'zorderz' ), array(
			'plugin'    => 'zorderz',
			'source_id' => (int) $ask_id,
			'sender_id' => (int) $account,
			'url'       => self::link( $ask_id ),
			'push_body' => __( 'Tap to see it and decide.', 'zorderz' ),
		) );
	}

	public static function link( $ask_id ) {
		return '/?' . self::PARAM . '=' . (int) $ask_id;
	}

	public static function alert_type( $router ) {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::ALERT, array(
				'label'            => self::title(),
				'description'      => __( 'Only the administrator chosen on Zorderz → Privacy View gets it, and decides.', 'zorderz' ),
				'default_channels' => array( 'in_app', 'push' ),
				'source_plugin'    => 'zorderz',
				'category'         => 'system',
			) );
		}
	}

	/**
	 * Allow (for an hour) or Deny. Only the chosen administrator; only an ask still waiting (a second decision changes
	 * nothing: the UPDATE holds state = 'asked'); Allow only while the photo is still one the account could ask for.
	 */
	public static function decide( $ask_id, $uid, $decision ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( ! self::may_decide( $uid ) ) {
			return self::no( 'not_decider' );
		}
		if ( ! in_array( $decision, array( 'allow', 'deny' ), true ) ) {
			return self::no( 'bad' );
		}
		$a = self::get( $ask_id );
		if ( ! $a || self::KIND !== (string) $a['kind'] ) {
			return self::no( 'missing' );
		}
		if ( ! self::may_decide_ask( $uid, $a ) ) {
			return self::no( 'not_decider' );   // the notice went to someone else (the choice was changed since)
		}
		$now = self::now();
		if ( 'allow' === $decision ) {
			if ( ! self::askable( self::photo( (int) $a['media_id'] ), (int) $a['account_id'] ) ) {
				return self::no( 'not_askable', array( 'status' => self::state_of( $a, $now ) ) );
			}
			$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET state = 'allowed', decided_by = %d, decided_at = %s, until_at = %s WHERE id = %d AND state = 'asked' AND asked_at > %s", $uid, self::at( $now ), self::at( $now + self::ALLOW_FOR ), (int) $a['id'], self::at( $now - self::LAPSE ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		} else {
			$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET state = 'denied', decided_by = %d, decided_at = %s WHERE id = %d AND state = 'asked' AND asked_at > %s", $uid, self::at( $now ), (int) $a['id'], self::at( $now - self::LAPSE ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		}
		if ( 1 !== (int) $n ) {
			$again = self::get( $ask_id );
			return self::no( 'decided', array( 'status' => $again ? self::state_of( $again ) : 'unknown' ) );
		}
		return array( 'ok' => true, 'status' => 'allow' === $decision ? 'allowed' : 'denied' );
	}

	/** Take back: any administrator may end a live approval at once (ending one is only ever safer). */
	public static function take_back( $ask_id, $uid ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( ! self::admin_ok( $uid ) ) {
			return self::no( 'not_admin' );
		}
		if ( ! self::ready() ) {
			return self::no( 'not_ready' );
		}
		$now = self::now();
		$n   = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET state = 'taken_back', taken_back_by = %d, taken_back_at = %s WHERE id = %d AND state = 'allowed' AND until_at > %s", $uid, self::at( $now ), (int) $ask_id, self::at( $now ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a class constant
		return 1 === (int) $n ? array( 'ok' => true, 'status' => 'taken_back' ) : self::no( 'not_live' );
	}

	/* ================================================================== the photo server's question */

	/**
	 * zdz_privacy_view_real_photo: yes only at the approval's own address (zdz_pva=<ask>, full size), for a live approval of
	 * THIS account and THIS photo, while the photo is still one it could ask for (one made private since keeps the
	 * placeholder). Any other answer is left as it was: another app's yes stays, and this never turns a yes into a no.
	 */
	public static function real_photo( $show, $row = array() ) {
		if ( true === $show ) {
			return true;
		}
		$account = self::account();
		$id      = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
		$ask     = self::asked_approval();
		if ( $account <= 0 || $id <= 0 || $ask <= 0 || ! self::live_ask( $ask, $account, $id ) ) {
			return $show;
		}
		return self::askable( self::photo( $id ), $account ) ? true : $show;
	}

	/* ================================================================== the account's two requests */

	/** Every reply to the account says: never store. */
	private static function no_store() {
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		if ( function_exists( 'headers_sent' ) && ! headers_sent() ) {
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		}
	}

	/** Who sends one of the two: the account, with a nonce that holds; else the request ends here. */
	private static function sender() {
		self::no_store();
		$account = self::account();
		if ( $account <= 0 ) {
			wp_send_json_error( array( 'status' => 'refused', 'why' => 'not_account' ), 403 );
		}
		$n = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( '' === $n || false === wp_verify_nonce( $n, 'wp_rest' ) ) {
			wp_send_json_error( array( 'status' => 'refused', 'why' => 'nonce' ), 403 );
		}
		return $account;
	}

	private static function media_field() {
		$v = isset( $_POST['media_id'] ) && is_string( $_POST['media_id'] ) ? sanitize_text_field( wp_unslash( $_POST['media_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sender() checked it first
		return preg_match( '/^\d{1,12}$/', $v ) ? (int) $v : 0;
	}

	/** POST zdz_pv_ask { media_id, reason, nonce }: the account asks. */
	public static function ajax_ask() {
		$account = self::sender();
		$id      = self::media_field();
		$reason  = isset( $_POST['reason'] ) && is_string( $_POST['reason'] ) ? wp_unslash( $_POST['reason'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sender() checked the nonce; clean_reason() makes it one line of plain text, or refuses it
		$r       = self::ask( $account, $id, $reason );
		if ( empty( $r['ok'] ) ) {
			$why = (string) $r['why'];
			wp_send_json_error( array( 'status' => 'refused', 'why' => $why, 'media_id' => $id ), 0 === strpos( $why, 'limit_' ) ? 429 : 400 );
		}
		wp_send_json_success( array( 'status' => 'asked', 'media_id' => $id ) );
	}

	/** POST zdz_pv_ask_state { media_id, nonce }: what the account's own ask for this photo says now. */
	public static function ajax_state() {
		$account = self::sender();
		wp_send_json_success( self::state_for( $account, self::media_field() ) );
	}

	/**
	 * The state the button shows: status (none | asked | lapsed | allowed | expired | denied | taken_back), until_ts and
	 * ask_id (the approval's own address) while allowed, and whether it may ask now (can_ask, and why not). A photo it may
	 * not ask for reads exactly like one that is not there.
	 */
	public static function state_for( $account, $media_id ) {
		$out = array( 'media_id' => (int) $media_id, 'status' => 'none', 'until_ts' => 0, 'can_ask' => false, 'why' => 'not_askable' );
		if ( ! self::ready() ) {
			$out['why'] = 'not_ready';
			return $out;
		}
		if ( ! self::askable( self::photo( (int) $media_id ), (int) $account ) ) {
			return $out;
		}
		$a = self::latest( $account, $media_id );
		if ( $a ) {
			$out['status'] = self::state_of( $a );
			if ( 'allowed' === $out['status'] ) {
				$out['until_ts'] = self::ts( $a['until_at'] ?? '' );
				$out['ask_id']   = (int) $a['id'];   // no other state carries it
			}
		}
		$why            = self::blocked( $account, $media_id );
		$out['can_ask'] = '' === $why;
		$out['why']     = $why;
		return $out;
	}

	/* ================================================================== the administrator's side */

	public static function routes() {
		$ns = defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1';
		$id = array( 'id' => array( 'validate_callback' => function ( $v ) { return is_numeric( $v ) && (int) $v > 0; } ) );
		register_rest_route( $ns, '/privacy-view/asks/(?P<id>\d+)', array(
			'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_one' ), 'permission_callback' => array( __CLASS__, 'rest_admin' ), 'args' => $id,
		) );
		register_rest_route( $ns, '/privacy-view/asks/(?P<id>\d+)/decide', array(
			'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_decide' ), 'permission_callback' => array( __CLASS__, 'rest_decider' ), 'args' => $id,
		) );
		register_rest_route( $ns, '/privacy-view/asks/(?P<id>\d+)/take-back', array(
			'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_take_back' ), 'permission_callback' => array( __CLASS__, 'rest_admin' ), 'args' => $id,
		) );
	}

	public static function rest_admin() {
		return self::admin_ok( (int) get_current_user_id() );
	}

	public static function rest_decider() {
		return self::may_decide( (int) get_current_user_id() );
	}

	private static function rest_no( $why, $status = 400, $extra = array() ) {
		$words = array(
			'not_decider' => __( 'Only the administrator chosen on Zorderz → Privacy View decides.', 'zorderz' ),
			'not_admin'   => __( 'Only an administrator can do that.', 'zorderz' ),
			'missing'     => __( 'That ask was not found.', 'zorderz' ),
			'not_askable' => __( 'That photo cannot be shown to the account now (it is private, or no longer in its list).', 'zorderz' ),
			'decided'     => __( 'This ask was already answered, or it lapsed.', 'zorderz' ),
			'not_live'    => __( 'That approval has already ended.', 'zorderz' ),
			'not_ready'   => __( 'Asks are not set up on this site yet.', 'zorderz' ),
			'bad'         => __( 'Allow or Deny?', 'zorderz' ),
		);
		return new WP_Error( 'zdz_pv_ask_' . $why, $words[ $why ] ?? __( 'That did not work. Try again.', 'zorderz' ), array_merge( array( 'status' => $status ), $extra ) );
	}

	/** GET /privacy-view/asks/{id}: one ask, as an administrator sees it (the photo as THEY see it). */
	public static function rest_one( $request ) {
		$out = self::view( (int) $request['id'], (int) get_current_user_id() );
		return null === $out ? self::rest_no( 'missing', 404 ) : rest_ensure_response( $out );
	}

	/** POST /privacy-view/asks/{id}/decide { decision: allow | deny }. */
	public static function rest_decide( $request ) {
		$p = $request->get_json_params();
		$p = is_array( $p ) ? $p : (array) $request->get_params();
		$r = self::decide( (int) $request['id'], (int) get_current_user_id(), isset( $p['decision'] ) && is_string( $p['decision'] ) ? $p['decision'] : '' );
		if ( empty( $r['ok'] ) ) {
			return self::rest_no( $r['why'], 'not_decider' === $r['why'] ? 403 : ( 'missing' === $r['why'] ? 404 : 409 ), isset( $r['status'] ) ? array( 'state' => $r['status'] ) : array() );
		}
		return rest_ensure_response( self::view( (int) $request['id'], (int) get_current_user_id() ) );
	}

	/** POST /privacy-view/asks/{id}/take-back. */
	public static function rest_take_back( $request ) {
		$r = self::take_back( (int) $request['id'], (int) get_current_user_id() );
		if ( empty( $r['ok'] ) ) {
			return self::rest_no( $r['why'], 'not_admin' === $r['why'] ? 403 : 409 );
		}
		return rest_ensure_response( self::view( (int) $request['id'], (int) get_current_user_id() ) );
	}

	private static function person( $uid ) {
		$u = (int) $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( (int) $uid ) : null;
		return $u && isset( $u->display_name ) ? (string) $u->display_name : '';
	}

	/** One ask for an administrator: never sent to the account (these routes are not on its list). */
	public static function view( $ask_id, $viewer ) {
		$a = self::get( $ask_id );
		if ( ! $a || ! self::admin_ok( $viewer ) ) {
			return null;
		}
		$status = self::state_of( $a );
		$row    = self::photo( (int) $a['media_id'] );
		$photo  = null;
		if ( $row ) {
			$taken = self::site_ts( (string) ( $row['captured_at'] ?? '' ) );
			$photo = array(
				'id'       => (int) $row['id'],
				'url'      => ZDZ_User_Media::secure_url( $row, 'full' ),
				'thumb'    => ZDZ_User_Media::secure_url( $row, 'thumb' ),
				'type'     => (string) ( $row['media_type'] ?? '' ),
				'private'  => 'private' === (string) ( $row['privacy'] ?? '' ),
				'taken_ts' => $taken ? $taken : self::site_ts( (string) ( $row['created_at'] ?? '' ) ),
				'taken_by' => self::person( (int) ( $row['user_id'] ?? 0 ) ),
			);
		}
		return array(
			'id'            => (int) $a['id'],
			'status'        => $status,
			'reason'        => (string) $a['reason'],
			'account'       => self::person( (int) $a['account_id'] ),
			'asked_ts'      => self::ts( (string) $a['asked_at'] ),
			'decided_ts'    => self::ts( (string) ( $a['decided_at'] ?? '' ) ),
			'decided_by'    => self::person( (int) ( $a['decided_by'] ?? 0 ) ),
			'until_ts'      => self::ts( (string) ( $a['until_at'] ?? '' ) ),
			'taken_back_ts' => self::ts( (string) ( $a['taken_back_at'] ?? '' ) ),
			'taken_back_by' => self::person( (int) ( $a['taken_back_by'] ?? 0 ) ),
			'photo'         => $photo,
			'can_decide'    => 'asked' === $status && self::may_decide_ask( $viewer, $a ) && self::askable( $row, (int) $a['account_id'] ),
			'can_take_back' => 'allowed' === $status,
			'decider'       => self::person( self::decider() ),
			'notified'      => self::person( (int) ( $a['notify_to'] ?? 0 ) ),   // the one it waits for
			'warning'       => self::warning(),
		);
	}

	/** The newest asks, and every live approval however old its ask (each keeps its Take back). */
	public static function recent( $n = self::LIST_N ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$t    = self::table();
		$live = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE state = 'allowed' AND until_at > %s ORDER BY id DESC LIMIT 200", self::at( self::now() ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table is $wpdb->prefix plus a class constant
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY id DESC LIMIT %d", max( 1, min( 200, (int) $n ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table is $wpdb->prefix plus a class constant
		$out  = array();
		foreach ( array_merge( is_array( $live ) ? $live : array(), is_array( $rows ) ? $rows : array() ) as $r ) {
			$out[ (int) $r['id'] ] = $r;
		}
		krsort( $out );
		return array_values( $out );
	}

	/** The words each state is shown in. */
	public static function status_words( $status, $until = 0 ) {
		switch ( $status ) {
			case 'asked':
				return __( 'Waiting for an answer', 'zorderz' );
			case 'lapsed':
				return __( 'No answer (lapsed after a day)', 'zorderz' );
			case 'allowed':
				/* translators: %s: a time of day */
				return sprintf( __( 'Allowed until %s', 'zorderz' ), self::when( $until, 'g:i a' ) );
			case 'expired':
				return __( 'Allowed; the hour is over', 'zorderz' );
			case 'denied':
				return __( 'Denied', 'zorderz' );
			case 'taken_back':
				return __( 'Taken back', 'zorderz' );
		}
		return __( 'Unknown', 'zorderz' );
	}

	/** A time the way the business writes one. */
	private static function when( $ts, $format = 'M j, Y, g:i a' ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return '';
		}
		$format = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? ZDZ_Business_Profile::date_text( $format ) : $format;
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $ts ) : gmdate( $format, $ts ) . ' UTC';
	}

	/** A button on the page was pressed. Returns the sentence to show. */
	private static function pressed( $uid ) {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['zdz_pv_ask_act'], $_POST['zdz_pv_ask_id'] ) || ! function_exists( 'check_admin_referer' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with the literal 'POST'
			return '';
		}
		check_admin_referer( 'zdz_pv_ask_act' );
		$act = is_string( $_POST['zdz_pv_ask_act'] ) ? sanitize_key( wp_unslash( $_POST['zdz_pv_ask_act'] ) ) : '';
		$id  = is_scalar( $_POST['zdz_pv_ask_id'] ) ? absint( $_POST['zdz_pv_ask_id'] ) : 0;
		if ( 'take_back' === $act ) {
			$r = self::take_back( $id, $uid );
		} else {
			$r = in_array( $act, array( 'allow', 'deny' ), true ) ? self::decide( $id, $uid, $act ) : self::no( 'bad' );
		}
		if ( empty( $r['ok'] ) ) {
			return self::rest_no( (string) $r['why'] )->get_error_message();
		}
		$now = self::get( $id );
		return self::status_words( (string) $r['status'], self::ts( (string) ( $now['until_at'] ?? '' ) ) ) . '.';
	}

	/** Zorderz -> Privacy View: the record of asks, with Allow and Deny for the chosen administrator, and Take back. */
	public static function render_admin() {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( ! self::admin_ok( $uid ) ) {
			return;
		}
		$said = self::pressed( $uid );
		echo '<h2 id="zdz-pv-asks">' . esc_html__( 'Asks to see a photo', 'zorderz' ) . '</h2>';
		echo '<p>' . esc_html__( 'An account in Privacy View sees every photo as a grey placeholder. It can ask to see one, with a reason; the administrator chosen above gets one notice, sees the photo, and allows it for an hour or denies it. An allowed photo is redrawn from its pixels: no location, camera details or file name.', 'zorderz' ) . ' ' . esc_html( self::warning() ) . '</p>';
		if ( '' !== $said ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $said ) . '</p></div>';
		}
		if ( self::decider() <= 0 ) {
			echo '<p><strong>' . esc_html__( 'Nobody is chosen above, so nobody can be asked.', 'zorderz' ) . '</strong></p>';
		}
		if ( ! self::ready() ) {
			echo '<p>' . esc_html__( 'Not set up yet: the theme makes its table on the next page load.', 'zorderz' ) . '</p>';
			return;
		}
		$rows = self::recent();
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No asks yet.', 'zorderz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Asked', 'zorderz' ) . '</th><th>' . esc_html__( 'Photo', 'zorderz' ) . '</th><th>' . esc_html__( 'Reason', 'zorderz' ) . '</th><th>'
			. esc_html__( 'Status', 'zorderz' ) . '</th><th>' . esc_html__( 'Decided', 'zorderz' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $a ) {
			self::render_row( $a, $uid );
		}
		echo '</tbody></table>';
	}

	private static function render_row( array $a, $uid ) {
		$status = self::state_of( $a );
		$row    = self::photo( (int) $a['media_id'] );
		$thumb  = $row ? ZDZ_User_Media::secure_url( $row, 'thumb' ) : '';
		$dec    = (int) ( $a['decided_by'] ?? 0 ) > 0 ? self::person( (int) $a['decided_by'] ) . ', ' . self::when( self::ts( (string) ( $a['decided_at'] ?? '' ) ) ) : '';
		if ( (int) ( $a['taken_back_by'] ?? 0 ) > 0 ) {
			/* translators: 1: a person, 2: a date and time */
			$dec .= ( '' !== $dec ? '; ' : '' ) . sprintf( __( 'taken back by %1$s, %2$s', 'zorderz' ), self::person( (int) $a['taken_back_by'] ), self::when( self::ts( (string) ( $a['taken_back_at'] ?? '' ) ) ) );
		}
		echo '<tr id="' . esc_attr( 'zdz-pv-ask-' . (int) $a['id'] ) . '"><td>' . esc_html( self::when( self::ts( (string) $a['asked_at'] ) ) ) . '<br>' . esc_html( self::person( (int) $a['account_id'] ) ) . '</td>';
		echo '<td>' . ( '' !== $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="" width="96" style="max-height:96px;object-fit:cover"><br>' : '' );
		/* translators: %d: a photo's number */
		echo esc_html( sprintf( __( 'Photo %d', 'zorderz' ), (int) $a['media_id'] ) ) . '</td>';
		echo '<td>' . esc_html( (string) $a['reason'] ) . '</td><td>' . esc_html( self::status_words( $status, self::ts( (string) ( $a['until_at'] ?? '' ) ) ) ) . '</td><td>' . esc_html( $dec ) . '</td><td>';
		if ( 'asked' === $status && self::may_decide_ask( $uid, $a ) ) {
			self::button( (int) $a['id'], 'allow', __( 'Allow for 1 hour', 'zorderz' ), true );
			self::button( (int) $a['id'], 'deny', __( 'Deny', 'zorderz' ), false );
		} elseif ( 'allowed' === $status ) {
			self::button( (int) $a['id'], 'take_back', __( 'Take back', 'zorderz' ), false );
		}
		echo '</td></tr>';
	}

	private static function button( $id, $act, $label, $primary ) {
		echo '<form method="post" style="display:inline-block;margin:0 4px 4px 0">';
		wp_nonce_field( 'zdz_pv_ask_act' );
		echo '<input type="hidden" name="zdz_pv_ask_id" value="' . (int) $id . '"><input type="hidden" name="zdz_pv_ask_act" value="' . esc_attr( $act ) . '">'
			. '<button class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/* ================================================================== the page's two small scripts */

	/** The words the account's bar is written in (assets/js/zdz-pv-ask.js): fixed text, by what they say. */
	public static function ask_words() {
		return array(
			'ask'         => __( 'Ask to see', 'zorderz' ),
			'lead'        => __( 'Photo hidden in Privacy View.', 'zorderz' ),
			'why'         => __( 'Why do you need to see it? One line.', 'zorderz' ),
			'send'        => __( 'Send', 'zorderz' ),
			'cancel'      => __( 'Cancel', 'zorderz' ),
			'asked'       => __( 'Asked. Waiting.', 'zorderz' ),
			/* translators: %s: a time of day */
			'allowed'     => __( 'Allowed until %s', 'zorderz' ),
			'denied'      => __( 'Not allowed.', 'zorderz' ),
			'lapsed'      => __( 'No answer within a day.', 'zorderz' ),
			'expired'     => __( 'The hour is over.', 'zorderz' ),
			'taken_back'  => __( 'Taken back.', 'zorderz' ),
			'again'       => __( 'You can ask again.', 'zorderz' ),
			'checking'    => __( 'Checking…', 'zorderz' ),
			'error'       => __( 'Could not reach the site. Try again.', 'zorderz' ),
			'refused'     => array(
				'nobody'          => __( 'Nobody is chosen to answer asks yet.', 'zorderz' ),
				'already_asked'   => __( 'Asked. Waiting.', 'zorderz' ),
				'already_allowed' => __( 'Allowed.', 'zorderz' ),
				'not_again_yet'   => __( 'You can ask for this photo again tomorrow.', 'zorderz' ),
				'limit_waiting'   => __( 'Five asks are waiting already. Wait for an answer.', 'zorderz' ),
				'limit_day'       => __( 'Twenty asks today is the most. Ask again tomorrow.', 'zorderz' ),
				'reason'          => __( 'Say why in one line of 200 characters or fewer.', 'zorderz' ),
				'not_askable'     => __( 'This one cannot be asked for.', 'zorderz' ),
				'not_ready'       => __( 'Asking is not set up on this site yet.', 'zorderz' ),
				'busy'            => __( 'Busy. Try again.', 'zorderz' ),
				'nonce'           => __( 'This page is old. Reload it.', 'zorderz' ),
				'not_account'     => __( 'Only an account in Privacy View asks.', 'zorderz' ),
				'not_saved'       => __( 'The ask was not saved. Try again.', 'zorderz' ),
			),
		);
	}

	/** The words of the sheet a notice opens (assets/js/zdz-pv-decide.js). */
	public static function decide_words() {
		return array(
			'title'     => self::title(),
			'asked'     => __( 'Waiting for your answer.', 'zorderz' ),
			/* translators: %s: a person */
			'waits_for' => __( 'Waiting for %s to answer.', 'zorderz' ),
			'lapsed'    => __( 'No answer within a day: this ask has lapsed.', 'zorderz' ),
			/* translators: %s: a time of day */
			'allowed'   => __( 'Allowed until %s.', 'zorderz' ),
			'expired'   => __( 'Allowed; the hour is over.', 'zorderz' ),
			'denied'    => __( 'Denied.', 'zorderz' ),
			'taken_back' => __( 'Taken back.', 'zorderz' ),
			'picture'   => __( 'The photo the account asks to see', 'zorderz' ),
			'gone'      => __( 'This photo is no longer here.', 'zorderz' ),
			'taken'     => __( 'Taken', 'zorderz' ),
			/* translators: %s: a person */
			'by'        => __( 'by %s', 'zorderz' ),
			'now'       => __( 'Now', 'zorderz' ),
			'private'   => __( 'Private (it cannot be allowed)', 'zorderz' ),
			'asked_by'  => __( 'Asked by', 'zorderz' ),
			'why'       => __( 'Why', 'zorderz' ),
			'allow'     => __( 'Allow for 1 hour', 'zorderz' ),
			'deny'      => __( 'Deny', 'zorderz' ),
			'take_back' => __( 'Take back', 'zorderz' ),
			'close'     => __( 'Close', 'zorderz' ),
			'done'      => __( 'Done.', 'zorderz' ),
			'failed'    => __( 'That ask could not be opened.', 'zorderz' ),
			'warning'   => self::warning(),
		);
	}

	/**
	 * The account's page gets the ask (assets/js/zdz-pv-ask.js: ZDZPvAsk.mount(), which an app places under a placeholder);
	 * an administrator gets the sheet (assets/js/zdz-pv-decide.js) only on the page a notice opens. Nobody else gets
	 * either. Both stand on the kit of parts, and are added only where the kit is.
	 */
	public static function enqueue() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! function_exists( 'wp_script_is' ) || ! wp_script_is( 'zdz-kit-js', 'registered' ) ) {
			return;
		}
		$uid = (int) get_current_user_id();
		if ( ZDZ_Privacy_View::is_on( $uid ) ) {
			self::script( 'zdz-pv-ask', 'zdzPvAskText', self::ask_words() );
		} elseif ( isset( $_GET[ self::PARAM ] ) && self::admin_ok( $uid ) ) {
			self::script( 'zdz-pv-decide', 'zdzPvDecideText', self::decide_words() );
		}
	}

	private static function script( $name, $var, array $words ) {
		$dir  = get_template_directory();
		$uri  = get_template_directory_uri();
		$ver  = function ( $rel ) use ( $dir ) {
			$m = is_readable( $dir . $rel ) ? filemtime( $dir . $rel ) : 0;
			return ( defined( 'ZDZ_THEME_VER_FLOOR' ) ? ZDZ_THEME_VER_FLOOR : '2.2.0' ) . ( $m ? '.' . $m : '' );
		};
		$deps = wp_style_is( 'zdz-kit-css', 'registered' ) ? array( 'zdz-kit-css' ) : array();
		wp_enqueue_style( 'zdz-pv-ask-css', $uri . '/assets/css/pv-ask.css', $deps, $ver( '/assets/css/pv-ask.css' ) );
		wp_enqueue_script( $name . '-js', $uri . '/assets/js/' . $name . '.js', array( 'zdz-kit-js' ), $ver( '/assets/js/' . $name . '.js' ), true );
		wp_localize_script( $name . '-js', $var, $words );
	}
}
