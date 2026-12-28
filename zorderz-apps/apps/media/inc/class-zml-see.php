<?php
/**
 * ZML_See: the photo reader. It looks at a small copy of each new photo and says what the photo shows.
 *
 * ONE SWITCH PER USE (Zorderz -> Photo reader, administrators):
 *   sign      one of the business's yard signs, standing in the ground
 *   trailer   one of the business's trailers (offered once the business's trailers are listed: ZML_See::trailers())
 *   paper     estimate notes: handwritten paperwork, or a printed form filled in by hand
 *   product   the business's own product (ZML_Product_Look; offered once its kinds are listed)
 * and three settings:
 *   Off         the default. Nothing is queued, read, scheduled or shown.
 *   Watch only  readings are taken and kept; administrators see each one, with Right and Wrong. Nothing is offered,
 *               logged or changed for anyone.
 *   On          signs and trailers only: as Watch only, and a photo read as one of ours is handed, once, to the app that
 *               keeps that kind of log.
 *
 * WHAT IS QUEUED, only while a use is not Off: every photo taken in Camera (heard on zdz_photo_provenance, after the
 * photo check, before the camera saves its Media row) and every photo added in Media. One row a photo; `media_id` is its
 * WordPress attachment id, the one number both roads know then. NEVER queued: the shared device, Demo Mode, a Privacy
 * View account, nobody signed in, a camera photo taken for another app (that photo has its purpose already), and any other
 * app's own uploads. A photo deleted from WordPress takes its reading with it.
 *
 * THE PASS (WP-Cron, every 5 minutes, only while photos wait): at most 3 photos and 25 seconds a run. Each photo is
 * redrawn: upright, at most 1024 px on its long side, a fresh JPEG with every metadata segment taken out (no place, no
 * camera details). The copy goes to
 *     apply_filters( 'zdz_see_read', null, array( 'image_b64', 'mime', 'words', 'kinds' ) )
 *   null             nobody can answer now: the try is given back and the pass stops
 *   not an array     this photo could not be read: a try is spent, and the third makes the row 'failed'
 *   an array         held to the closed form (FORM). Off the form: the row fails and nothing of the answer is kept
 * A try is written BEFORE the copy is made, so a photo that kills the run cannot hold the queue for ever.
 *
 * WHAT IS KEPT (its own table, 13 months): the closed form, which of the business's names were read on the photo, the
 * label, the reader's version, the times, Right or Wrong, and short codes for what the reading led to. NEVER the picture
 * a second time, free text from the reader, or a place. The page shows kinds and counts, never a person.
 *
 * ON. The reading's photo is offered to the app that keeps such a log:
 *     apply_filters( 'zdz_see_act', null, array( 'use', 'media', 'user_id', 'which_trailer', 'words', 'vehicles',
 *                                               'trailer_words' ) )  ->  array( 'did' => one of ACTED, 'why' => code )
 *   - once: the reading is claimed ('asking') before the app is asked, so no run asks twice;
 *   - only for a use that was On when the photo was TAKEN and only when the camera said so then (on_at()). A photo added
 *     in Media, where nothing says what is done with it, is acted on only when its own taker asks (catch_up());
 *   - never a reading an administrator marked Wrong;
 *   - 'busy' gives the reading back for the next pass, which acts from the reading already kept;
 *   - the person can take it back (zdz_see_taken_back), and an app that asked its taker a question says later what the
 *     answer led to (zdz_see_answered).
 *   On is offered only while an app answers zdz_see_act, and Camera, when it is active, shows the reader's line; else a
 *   use set On reads as Watch only. THE BRAKE: three readings of a use marked Wrong in 7 days put it back to Watch only.
 *
 * The table is made by an administrator only (saving the settings with a use on, or opening the page), never inside a
 * person's upload or camera save.
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-zml-photo-look-pack.php';
require_once __DIR__ . '/class-zml-product-look.php';

class ZML_See {

	const DB_VER          = '1';
	const DB_OPTION       = 'zml_see_db';
	const USES_OPTION     = 'zml_see_uses';
	const WORDS_OPTION    = 'zml_see_words';
	const LINE_OPTION     = 'zml_see_on_line';    // what the camera says while a use is On, in the business's own words
	const ON_SINCE_OPTION = 'zml_see_on_since';   // when each use last went On (UTC)
	const BRAKE_OPTION    = 'zml_see_brake';      // the uses the brake put back, and when (UTC)
	const TABLE           = 'zml_see';
	const HOOK            = 'zml_see_pass';
	const FORGET_HOOK     = 'zml_see_forget';     // daily, while the table holds rows: the 13-month delete
	const SCHEDULE        = 'zml_see_5min';
	const EVERY_S         = 300;
	const PER_RUN         = 3;            // photos a run, at most
	const RUN_S           = 25;           // seconds a run, at most
	const TRIES           = 3;            // the third failed try makes a row 'failed'
	const SETTLE_S        = 60;           // a camera photo is queued before its Media row is saved: read it a minute on
	const KEEP_MONTHS     = 13;
	const LONG_SIDE       = 1024;         // the copy: its long side, at most
	const JPEG_Q          = 82;
	const COPY_MAX        = 2097152;      // a copy larger than 2 MB is not sent
	const BRAKE_N         = 3;            // readings marked Wrong ...
	const BRAKE_DAYS      = 7;            // ... in this many days
	const CATCH_DAYS      = 7;            // the catch-up: the asker's photos of the last 7 days,
	const CATCH_MAX       = 60;           // at most this many a press,
	const CATCH_WAIT_S    = 60;           // one press a minute a person,
	const CATCH_SCAN      = 500;          // and at most this many of their photos looked at
	const PAGE_N          = 50;
	const LINE_MAX        = 200;
	const WORDS_MAX       = 20;
	const WORD_LEN        = 40;
	const TAG_LEN         = 64;           // the reader's version, the model's name
	const MS_MAX          = 600000;
	const CAP             = 'manage_options';
	const SLUG            = 'zml-photo-reader';

	const USES      = array( 'sign', 'trailer', 'paper', 'product' );
	const ON_USES   = array( 'sign', 'trailer' );   // the uses that may be On
	const USE_LABEL = array( 'sign' => 'our_sign', 'trailer' => 'our_trailer', 'paper' => 'estimate_notes' );
	const STATES    = array( 'queued', 'waiting', 'read', 'failed', 'dropped' );   // and 'named': no reading, only a name from a list (ZML_Photo_Names)
	const LABELS    = array( 'our_sign', 'our_trailer', 'estimate_notes', 'other', 'not_sure' );

	/**
	 * What a reading led to. An app may answer any of these but 'asking' (this class's own claim), 'taken_back' (the
	 * person said it was not one) and 'proved' (which comes only from a person's answer, zdz_see_answered).
	 */
	const ACTED = array( 'logged', 'joined', 'placed', 'dropped_off', 'picked_up', 'moved', 'nothing', 'none', 'error', 'taken_back', 'asking', 'asked', 'proved' );

	/** The reader's closed form. `which_trailer` is held to the business's own list, in check(). */
	const FORM = array(
		'what'      => array( 'yard_sign', 'trailer', 'paperwork', 'none_of_these', 'not_sure' ),
		'standing'  => array( 'in_the_ground', 'not_in_the_ground', 'not_a_sign', 'not_sure' ),
		'paper_is'  => array( 'handwritten_notes', 'printed_form_filled_by_hand', 'printed_form', 'receipt_or_invoice', 'not_paperwork', 'other' ),
		'has_sizes' => array( 'yes', 'no' ),
	);

	/** Tests set the clock here (unix). */
	public static $now = null;

	public static function init(): void {
		add_filter( 'zdz_photo_provenance', array( __CLASS__, 'heard' ), 20, 3 );   // after the photo check
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'pass' ) );
		add_action( self::FORGET_HOOK, array( __CLASS__, 'daily' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'forget_photo' ) );
		add_action( 'zdz_see_taken_back', array( __CLASS__, 'taken_back' ), 10, 2 );
		add_action( 'zdz_see_answered', array( __CLASS__, 'answered' ), 10, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 43 );
		add_filter( 'zdz_identity_pack_consumers', array( 'ZML_Photo_Look_Pack', 'register' ) );
		add_filter( 'zdz_export_non_portable_option_patterns', array( __CLASS__, 'export_non_portable' ) );
	}

	/** This install's state, not the business's settings: that its table is made, when a use went On, what was put back. */
	public static function export_non_portable( $patterns ): array {
		return array_merge( is_array( $patterns ) ? $patterns : array(), array( '/^zml_see_(db|on_since|brake)$/' ) );
	}

	/** The bundle is switched off: neither event is left behind. */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::FORGET_HOOK );
	}

	public static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	public static function stamp( int $t = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', $t ? $t : self::now() );
	}

	/* ── Words on screen ──────────────────────────────────────────────────────────────────────────── */

	public static function use_words(): array {
		return array(
			'sign'    => __( 'Our yard signs', 'zorderz' ),
			'trailer' => __( 'Our trailers', 'zorderz' ),
			'paper'   => __( 'Estimate notes (handwritten paperwork)', 'zorderz' ),
			/* translators: %s: what the business's product look is called, e.g. "Lamps". */
			'product' => sprintf( __( '%s (a draft of the kind and count, for a person to confirm)', 'zorderz' ), ZML_Product_Look::name() ),
		);
	}

	public static function label_words(): array {
		return array(
			'our_sign'       => __( 'Our yard sign, in the ground', 'zorderz' ),
			'our_trailer'    => __( 'Our trailer', 'zorderz' ),
			'estimate_notes' => __( 'Estimate notes', 'zorderz' ),
			'other'          => __( 'Something else', 'zorderz' ),
			'not_sure'       => __( 'Not sure', 'zorderz' ),
		);
	}

	public static function offer_words(): array {
		return array(
			'sign'    => __( 'Log the yard sign', 'zorderz' ),
			'trailer' => __( 'Log the trailer', 'zorderz' ),
			'paper'   => __( 'Start an estimate', 'zorderz' ),
		);
	}

	public static function acted_words(): array {
		return array(
			'logged'      => __( 'Logged a yard sign', 'zorderz' ),
			'joined'      => __( 'Added a sign to a drop', 'zorderz' ),
			'placed'      => __( 'Placed a booked sign', 'zorderz' ),
			'dropped_off' => __( 'Dropped off a booked trailer', 'zorderz' ),
			'picked_up'   => __( 'Picked up a trailer', 'zorderz' ),
			'moved'       => __( 'Picked up and dropped off a trailer', 'zorderz' ),
			'nothing'     => __( 'Nothing (its rules said no)', 'zorderz' ),
			'none'        => __( 'Nothing (no app answered)', 'zorderz' ),
			'error'       => __( 'Nothing (an error)', 'zorderz' ),
			'taken_back'  => __( 'Taken back by the person', 'zorderz' ),
			'asking'      => __( 'Not finished (the run stopped while the app was asked: look at that log)', 'zorderz' ),
			'asked'       => __( 'Asked its taker (no answer yet)', 'zorderz' ),
			'proved'      => __( "Gave its taker's own sign its photo (their yes)", 'zorderz' ),
		);
	}

	/** Who reads the copy, as the camera's line and the page say it. A site whose reader is another service says so here. */
	public static function reader_words(): string {
		$w = self::sanitize_line( apply_filters( 'zml_see_reader_words', '' ) );
		return '' !== $w ? $w : __( "the business's own computer", 'zorderz' );
	}

	/** The camera's line while every use is Off or Watch only. */
	public static function watch_line(): string {
		/* translators: %s: who reads the photo, e.g. "the business's own computer". */
		return sprintf( __( 'Photos you take here may be read by %s to learn what they show. Nothing is done with them yet.', 'zorderz' ), self::reader_words() );
	}

	/** The camera's line while a use is On, until an administrator writes their own. */
	public static function on_line(): string {
		/* translators: %s: who reads the photo, e.g. "the business's own computer". */
		return sprintf( __( 'Photos you take here are read by %s. A photo of our yard sign or trailer is logged for you to confirm.', 'zorderz' ), self::reader_words() );
	}

	/* ── Settings ─────────────────────────────────────────────────────────────────────────────────── */

	/** Each use's setting: 'off', 'watch' or 'on'. Anything else stored reads 'off'. */
	public static function uses(): array {
		$raw = self::raw_uses();
		$ok  = '' === self::on_ok();
		$out = array();
		foreach ( self::USES as $u ) {
			$v = is_string( $raw[ $u ] ?? null ) ? $raw[ $u ] : '';
			if ( 'on' === $v && in_array( $u, self::ON_USES, true ) ) {
				$v = $ok ? 'on' : 'watch';   // set On, and what it needs is not here
			} elseif ( 'watch' !== $v ) {
				$v = 'off';
			}
			$out[ $u ] = ( 'off' !== $v && self::offered( $u ) ) ? $v : 'off';
		}
		return $out;
	}

	/** The option as stored. */
	public static function raw_uses(): array {
		$raw = get_option( self::USES_OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Can this use be switched on here at all? Trailers need the business's own list (nothing else says which trailer is
	 * ours); the product look needs its kinds, and a reader that knows them.
	 */
	public static function offered( string $use ): bool {
		if ( 'trailer' === $use ) {
			return array() !== self::trailers();
		}
		if ( 'product' === $use ) {
			return ZML_Product_Look::ok();
		}
		return in_array( $use, self::USES, true );
	}

	/**
	 * May a use be On here? '' when it may; else what is missing: 'app' (no app keeps the logs: nothing would be done) or
	 * 'camera' (Camera is active and does not show the reader's line: people would not be told).
	 */
	public static function on_ok(): string {
		if ( ! has_filter( 'zdz_see_act' ) ) {
			return 'app';
		}
		return defined( 'ZCAM_VERSION' ) && ! ( defined( 'ZCAM_SEE_LINE' ) && constant( 'ZCAM_SEE_LINE' ) ) ? 'camera' : '';
	}

	/** Is any use on Watch only or On? The camera asks this for its one line. */
	public static function reader_on(): bool {
		return array() !== self::kinds();
	}

	/** Is any use On (the reader acts, not only watches)? */
	public static function acting(): bool {
		return in_array( 'on', self::uses(), true );
	}

	/** The uses the reader is asked about (not Off). */
	public static function kinds(): array {
		return array_keys( array_filter( self::uses(), static function ( $v ) { return 'off' !== $v; } ) );
	}

	/** The uses On right now, as kept on a row ('sign,trailer'). */
	public static function on_now(): string {
		return implode( ',', array_keys( array_filter( self::uses(), static function ( $v ) { return 'on' === $v; } ) ) );
	}

	/**
	 * The uses a photo may be acted on for, by what the person was told when it was TAKEN, not when it reached the site: a
	 * phone sends photos taken offline later. $taken: the photo's own time (unix, 0 when not known). $shown: what the
	 * camera's line said at the shutter: 'on', 'watch', 'none' (no line), or null when the camera did not say. 'watch' and
	 * 'none' promised nothing, so nothing is done; neither is anything for a use switched On after the photo was taken.
	 */
	public static function on_at( int $taken, ?string $shown ): string {
		if ( 'watch' === $shown || 'none' === $shown ) {
			return '';
		}
		$since = self::on_since();
		$keep  = array();
		foreach ( self::uses() as $u => $v ) {
			if ( 'on' !== $v ) {
				continue;
			}
			$s = isset( $since[ $u ] ) ? strtotime( $since[ $u ] . ' UTC' ) : false;
			if ( $taken > 0 && false !== $s && $taken < $s ) {
				continue;
			}
			$keep[] = $u;
		}
		return implode( ',', $keep );
	}

	/** When each use last went On: use => 'Y-m-d H:i:s' (UTC). */
	private static function on_since(): array {
		$out = array();
		$raw = get_option( self::ON_SINCE_OPTION, array() );
		foreach ( is_array( $raw ) ? $raw : array() as $u => $t ) {
			if ( is_string( $t ) && preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $t ) ) {
				$out[ $u ] = $t;
			}
		}
		return $out;
	}

	/** A site-local time (a photo's captured_at) as unix time; 0 when it cannot be read. */
	public static function local_ts( $local ): int {
		if ( ! is_string( $local ) || ! preg_match( '/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?\z/', trim( $local ) ) ) {
			return 0;
		}
		try {
			return ( new \DateTime( trim( $local ), wp_timezone() ) )->getTimestamp();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** The camera's one line: '' when the reader is off. */
	public static function sentence(): string {
		if ( ! self::reader_on() ) {
			return '';
		}
		if ( ! self::acting() ) {
			return self::watch_line();
		}
		$l = self::sanitize_line( get_option( self::LINE_OPTION, '' ) );
		return '' !== $l ? $l : self::on_line();
	}

	/** One line of plain words. */
	public static function sanitize_line( $raw ): string {
		return is_string( $raw ) ? self::cut( trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( $raw ) ) ), self::LINE_MAX ) : '';
	}

	private static function cut( string $s, int $max ): string {
		return trim( function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max ) );
	}

	/**
	 * The business's trailers the reader can tell apart: key => { key, label, vehicles, words, look, picture }, from the
	 * Identity Pack (ZML_Photo_Look_Pack). None listed: a trailer in a photo is never called ours. A site may add its own on
	 * `zml_see_trailers`; whatever it answers is held to the same shape.
	 */
	public static function trailers(): array {
		$list = apply_filters( 'zml_see_trailers', ZML_Photo_Look_Pack::stored()['trailers'] );
		$out  = array();
		foreach ( ZML_Photo_Look_Pack::clean_trailers( is_array( $list ) ? array_values( $list ) : array() ) as $t ) {
			$out[ $t['key'] ] = $t;
		}
		return $out;
	}

	/**
	 * The names the reader looks for on a photo: what makes a sign or a trailer ours. The business's own (default_words())
	 * until an administrator saves a list.
	 */
	public static function words(): array {
		$w = get_option( self::WORDS_OPTION, null );
		return self::sanitize_words( is_array( $w ) ? $w : self::default_words() );
	}

	/** Its names now and its former ones (Business Profile), its trailers', and the other names its Identity Pack gives. */
	public static function default_words(): array {
		$out    = array();
		$former = array();
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			foreach ( array( 'identity.trading_name', 'identity.short_name', 'identity.legal_name' ) as $path ) {
				$out[] = (string) ZDZ_Business_Profile::get( $path, '' );
			}
			$former = array_values( array_filter( (array) ZDZ_Business_Profile::get( 'identity.former_names', array() ), 'is_string' ) );
		}
		foreach ( self::trailers() as $t ) {
			$out = array_merge( $out, $t['words'] );
		}
		return array_merge( $out, ZML_Photo_Look_Pack::stored()['words'], $former );   // former names last: the list has an end
	}

	/** One a line (or an array): trimmed, no tags or control characters, at most 40 characters, at most 20, each once. */
	public static function sanitize_words( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : (array) preg_split( '/\r\n|\r|\n/', is_scalar( $raw ) ? (string) $raw : '' ) as $l ) {
			if ( ! is_string( $l ) ) {
				continue;
			}
			$l = self::cut( trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/u', ' ', strip_tags( $l ) ) ), self::WORD_LEN );   // a reader refuses a word with a control character in it
			if ( '' !== $l && ! isset( $out[ self::fold( $l ) ] ) && count( $out ) < self::WORDS_MAX ) {
				$out[ self::fold( $l ) ] = $l;
			}
		}
		return array_values( $out );
	}

	private static function fold( string $s ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** A name as the reader finds it on a photo: by its letters and digits alone. */
	private static function bare( string $s ): string {
		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', self::fold( $s ) );
	}

	/**
	 * The names that say a photo's trailer is this one, spelled as the pack has them and as the list of names does; a
	 * trailer with no names of its own is named by any of the business's.
	 */
	public static function trailer_words( array $trailer, ?array $words = null ): array {
		$words = null === $words ? self::words() : $words;
		$own   = array_values( array_filter( (array) ( $trailer['words'] ?? array() ), 'is_string' ) );
		if ( ! $own ) {
			return array_values( $words );
		}
		$bare = array_filter( array_map( array( __CLASS__, 'bare' ), $own ), 'strlen' );
		foreach ( $words as $w ) {
			if ( in_array( self::bare( (string) $w ), $bare, true ) && ! in_array( $w, $own, true ) ) {
				$own[] = $w;
			}
		}
		return $own;
	}

	/**
	 * The trailers whose own names are not among the names the reader looks for: label => names. A photo of such a trailer
	 * logs nothing, because the app that keeps the log is told only of names the reader found. A name is found by its
	 * letters and digits, and only whole: a longer line is found only when the trailer shows all of it, so it does not
	 * stand in for the shorter one here.
	 */
	public static function trailer_words_missing( ?array $words = null ): array {
		$have = array_map( array( __CLASS__, 'bare' ), null === $words ? self::words() : $words );
		$out  = array();
		foreach ( self::trailers() as $t ) {
			if ( $t['words'] && ! array_intersect( array_map( array( __CLASS__, 'bare' ), $t['words'] ), $have ) ) {
				$out[ $t['label'] ] = $t['words'];
			}
		}
		return $out;
	}

	/** Uses as an administrator may save them. */
	public static function sanitize_uses( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( self::USES as $u ) {
			$v         = is_string( $raw[ $u ] ?? null ) ? $raw[ $u ] : '';
			$good      = 'watch' === $v || ( 'on' === $v && in_array( $u, self::ON_USES, true ) );
			$out[ $u ] = $good && self::offered( $u ) ? $v : 'off';
		}
		return $out;
	}

	/** Save the switches, the names and the camera's line. Everything Off drops the photos still waiting. */
	public static function save_settings( $uses, $words, $line = null ): void {
		$before = self::raw_uses();
		$clean  = self::sanitize_uses( $uses );
		$since  = self::on_since();
		foreach ( $clean as $u => $v ) {
			if ( 'on' === $v && 'on' !== ( $before[ $u ] ?? '' ) ) {
				$since[ $u ] = self::stamp();   // a Wrong marked before this, on Watch only, never brakes it
			}
		}
		update_option( self::ON_SINCE_OPTION, $since, false );
		update_option( self::USES_OPTION, $clean, true );
		update_option( self::WORDS_OPTION, self::sanitize_words( $words ), false );
		if ( null !== $line ) {
			update_option( self::LINE_OPTION, self::sanitize_line( $line ), false );   // '' is the default line
		}
		update_option( self::BRAKE_OPTION, array(), false );
		if ( self::reader_on() ) {
			self::ensure_table();
			return;
		}
		if ( self::table_ready() ) {
			self::drop_waiting();
		}
		self::stop_cron();
	}

	/* ── The table ────────────────────────────────────────────────────────────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function schema_sql(): string {
		global $wpdb;
		$t = self::table();
		return "CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  media_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source varchar(10) NOT NULL DEFAULT '',
  queued_at datetime NOT NULL,
  tries tinyint(3) unsigned NOT NULL DEFAULT 0,
  state varchar(10) NOT NULL DEFAULT 'queued',
  on_uses varchar(20) NOT NULL DEFAULT '',
  read_at datetime NULL,
  reader_ver varchar(64) NOT NULL DEFAULT '',
  model varchar(64) NOT NULL DEFAULT '',
  ms int(10) unsigned NOT NULL DEFAULT 0,
  form text NULL,
  words text NULL,
  label varchar(20) NOT NULL DEFAULT '',
  verdict varchar(8) NOT NULL DEFAULT '',
  verdict_at datetime NULL,
  acted varchar(12) NOT NULL DEFAULT '',
  acted_why varchar(24) NOT NULL DEFAULT '',
  acted_at datetime NULL,
  product text NULL,
  product_label text NULL,
  product_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY media_id (media_id),
  KEY state (state)
) {$wpdb->get_charset_collate()};";
	}

	/** Is the table there, at this version? One option read. */
	public static function table_ready(): bool {
		return self::DB_VER === (string) get_option( self::DB_OPTION, '' );
	}

	/** Made for an administrator only: never inside a person's upload or camera save. */
	public static function ensure_table(): bool {
		if ( self::table_ready() ) {
			return true;
		}
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) && is_file( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return false;
		}
		dbDelta( self::schema_sql() );
		$t = self::table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) {
			return false;   // not stamped: tried again on the next need
		}
		update_option( self::DB_OPTION, self::DB_VER, false );
		return true;
	}

	/* ── The queue ────────────────────────────────────────────────────────────────────────────────── */

	/** Never the shared device, Demo Mode, a Privacy View account, or nobody. */
	public static function excluded( int $uid ): bool {
		if ( $uid <= 0 || zml_is_kiosk( $uid ) ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active() ) {
			return true;
		}
		if ( class_exists( 'ZML_Privacy_View' ) && method_exists( 'ZML_Privacy_View', 'on' ) && ZML_Privacy_View::on( $uid ) ) {
			return true;
		}
		return class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid );
	}

	/**
	 * On zdz_photo_provenance, after the photo check: a photo taken in Camera, heard before the camera saves it. Always
	 * returns the verdict untouched, and nothing here can fail the camera's save.
	 */
	public static function heard( $verdict, $file = null, $ctx = array() ) {
		try {
			if ( ! self::reader_on() || ! is_numeric( $file ) || ! is_array( $ctx ) ) {
				return $verdict;
			}
			if ( 'camera' !== ( $ctx['source'] ?? '' ) || 'zdz-camera' !== ( $ctx['app'] ?? '' ) || ! empty( $ctx['for'] ) ) {
				return $verdict;   // another app's photo, or one taken for another app: it has its purpose
			}
			if ( is_string( $ctx['mime'] ?? null ) && '' !== $ctx['mime'] && 0 !== strpos( $ctx['mime'], 'image/' ) ) {
				return $verdict;   // a clip is not read
			}
			if ( is_array( $verdict ) && class_exists( 'ZML_Provenance' ) && method_exists( 'ZML_Provenance', 'refuse_upload' ) && ZML_Provenance::refuse_upload( $verdict ) ) {
				return $verdict;   // the camera deletes a photo the check refuses
			}
			$shown = in_array( $ctx['see_shown'] ?? null, array( 'on', 'watch', 'none' ), true ) ? (string) $ctx['see_shown'] : null;
			self::queue( (int) $file, (int) ( $ctx['user_id'] ?? 0 ), 'camera', self::local_ts( $ctx['captured_at'] ?? '' ), $shown );
		} catch ( \Throwable $e ) {
			error_log( 'ZML photo reader: a photo was not queued (' . get_class( $e ) . ')' );
		}
		return $verdict;
	}

	/**
	 * A photo added in Media, after its row is saved. No line is shown where a photo is added, so nothing was promised: it
	 * is read, and acted on only when its taker asks (catch_up()). Never fails the upload.
	 */
	public static function queue_upload( int $att_id, int $uid, string $captured_at = '' ): bool {
		try {
			return self::reader_on() && self::queue( $att_id, $uid, 'upload', self::local_ts( $captured_at ), 'none' );
		} catch ( \Throwable $e ) {
			error_log( 'ZML photo reader: a photo was not queued (' . get_class( $e ) . ')' );
			return false;
		}
	}

	/**
	 * One row a photo. $taken, $shown: on_at(). $asked: its own taker asked for it (the catch-up), so every use On now
	 * counts. @return bool whether a row was written
	 */
	public static function queue( int $att_id, int $uid, string $source, int $taken = 0, ?string $shown = null, bool $asked = false ): bool {
		if ( $att_id <= 0 || ! in_array( $source, array( 'camera', 'upload' ), true ) || ! self::table_ready() || ! self::reader_on() || self::excluded( $uid ) ) {
			return false;
		}
		global $wpdb;
		$t = self::table();
		$n = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$t} ( media_id, user_id, source, queued_at, tries, state, on_uses ) VALUES ( %d, %d, %s, %s, 0, 'queued', %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
			$att_id, $uid, $source, self::stamp(), $asked ? self::on_now() : self::on_at( $taken, $shown )
		) );
		if ( ! $n ) {   // a row that only holds a name (ZML_Photo_Names), never read: it becomes this photo's own, and keeps the name
			$n = $wpdb->query( $wpdb->prepare(
				"UPDATE {$t} SET user_id = %d, source = %s, queued_at = %s, tries = 0, state = 'queued', on_uses = %s WHERE media_id = %d AND state = 'named'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
				$uid, $source, self::stamp(), $asked ? self::on_now() : self::on_at( $taken, $shown ), $att_id
			) );
		}
		if ( $n ) {
			self::ensure_cron();
			self::ensure_daily();
		}
		return (bool) $n;
	}

	/**
	 * The person's own photos of the last week, handed to the reader because they asked: taken in Camera (not for another
	 * app) or added in Media, with a place, and theirs (never one moved to them from someone else). Only while a use is
	 * On, only for the person who asks, at most 60 a press and one press a minute. A photo read as something else, marked
	 * Wrong or acted on already is left as it is; one read on Watch only as one of ours is acted on by the next pass from
	 * that reading.
	 *
	 * @return array{queued:int,again:int,done:int,looked:int,ahead:int}|string the counts, or why not: 'off' (no use is
	 *         On), 'excluded', 'table' (not made yet), 'wait' (pressed in the last minute)
	 */
	public static function catch_up( int $uid ) {
		if ( ! self::acting() ) {
			return 'off';
		}
		if ( self::excluded( $uid ) ) {
			return 'excluded';
		}
		if ( ! self::table_ready() || ! class_exists( 'ZDZ_User_Media' ) ) {
			return 'table';
		}
		$key = 'zml_see_cu_' . $uid;
		if ( get_transient( $key ) ) {
			return 'wait';
		}
		set_transient( $key, 1, self::CATCH_WAIT_S );

		global $wpdb;
		$m     = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$t     = self::table();
		$ahead = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE state IN ( 'queued', 'waiting' )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; no value enters the query
		// The app that keeps the log refuses a photo over 7 days old by its own time, so that time leaves room for the wait.
		$wait = ( (int) ceil( ( $ahead + self::CATCH_MAX ) / self::PER_RUN ) * self::EVERY_S ) + 3600;
		$from = self::site_time( '-' . self::CATCH_DAYS . ' days' );
		$own  = self::site_time( '-' . max( 0, self::CATCH_DAYS * 86400 - $wait ) . ' seconds' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT wp_attachment_id, source_app, meta_json FROM {$m} WHERE user_id = %d AND media_type = 'photo' AND wp_attachment_id > 0 AND source_app IN ( 'zdz-camera', 'zdz-media' ) AND gps_lat IS NOT NULL AND created_at >= %s AND COALESCE( captured_at, created_at ) >= %s ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$m} is $wpdb->prefix plus the class constant ZDZ_User_Media::TABLE
			$uid, $from, $own, self::CATCH_SCAN
		), ARRAY_A );

		$out  = array( 'queued' => 0, 'again' => 0, 'done' => 0, 'looked' => 0, 'ahead' => $ahead );
		$cand = array();
		foreach ( (array) $rows as $r ) {
			$out['looked']++;
			$meta = json_decode( (string) ( $r['meta_json'] ?? '' ), true );
			$meta = is_array( $meta ) ? $meta : array();
			if ( 'zdz-camera' === (string) $r['source_app'] && ! empty( $meta['for'] ) ) {
				continue;   // taken for another app: that app has it
			}
			if ( ! empty( $meta['uploaded_by'] ) && (int) $meta['uploaded_by'] !== $uid ) {
				continue;   // taken by someone else and moved to this person: not theirs to ask for
			}
			$cand[ (int) $r['wp_attachment_id'] ] = 'zdz-camera' === (string) $r['source_app'] ? 'camera' : 'upload';
		}
		if ( ! $cand ) {
			return $out;
		}
		$have = array();
		foreach ( array_chunk( array_keys( $cand ), 200 ) as $chunk ) {
			$found = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, media_id, user_id, state, acted, label, verdict FROM {$t} WHERE media_id IN ( " . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; the joined part is only %d placeholders, one per id
				$chunk
			), ARRAY_A );
			foreach ( (array) $found as $x ) {
				$have[ (int) $x['media_id'] ] = $x;
			}
		}
		$on     = self::on_now();
		$labels = array_values( array_intersect_key( self::USE_LABEL, array_flip( explode( ',', $on ) ) ) );   // the readings that act for a use On now
		foreach ( $cand as $att => $src ) {
			$x = $have[ $att ] ?? null;
			$x = null !== $x && 'named' === (string) $x['state'] ? null : $x;   // only named, never read
			if ( null !== $x && ! self::may_ask_again( $x, $uid, $labels ) ) {
				$out['done']++;
				continue;
			}
			if ( $out['queued'] + $out['again'] >= self::CATCH_MAX ) {
				break;
			}
			if ( null === $x ) {
				$out['queued'] += self::queue( $att, $uid, $src, 0, null, true ) ? 1 : 0;
				continue;
			}
			// A reading is never taken twice: one that was read is only handed on. One never read is read for the uses On now.
			$set = 'read' === (string) $x['state'] ? "on_uses = %s WHERE id = %d AND user_id = %d AND acted = '' AND state = 'read' AND verdict <> 'wrong'" : "state = 'queued', tries = 0, on_uses = %s WHERE id = %d AND user_id = %d AND acted = ''";
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET {$set}", $on, (int) $x['id'], $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; {$set} is one of the two fixed strings on the line above, each with these three placeholders
			$out['again']++;
		}
		if ( $out['queued'] + $out['again'] > 0 ) {
			self::ensure_cron();
			self::ensure_daily();
		}
		return $out;
	}

	/** May the catch-up hand this row on for its own taker? $labels: the labels that act for a use On now. PURE. */
	public static function may_ask_again( array $row, int $uid, array $labels ): bool {
		if ( (int) $row['user_id'] !== $uid || '' !== (string) $row['acted'] ) {
			return false;
		}
		$state = (string) $row['state'];
		return in_array( $state, array( 'queued', 'waiting', 'dropped' ), true )
			|| ( 'read' === $state && 'wrong' !== (string) $row['verdict'] && in_array( (string) $row['label'], $labels, true ) );
	}

	/** The site's own time, moved by $by ('-7 days'), as Media's rows are stamped. */
	private static function site_time( string $by ): string {
		return ( new \DateTime( (string) current_time( 'mysql' ) ) )->modify( $by )->format( 'Y-m-d H:i:s' );
	}

	/** Every photo still waiting to be read is dropped. */
	public static function drop_waiting(): void {
		global $wpdb;
		$t = self::table();
		$wpdb->query( "UPDATE {$t} SET state = 'dropped' WHERE state IN ( 'queued', 'waiting' )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; no value enters the query
	}

	/** Rows older than 13 months go. */
	public static function forget_old(): void {
		global $wpdb;
		$t   = self::table();
		$cut = self::stamp( (int) strtotime( '-' . self::KEEP_MONTHS . ' months', self::now() ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE queued_at < %s", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
	}

	public static function row_count(): int {
		if ( ! self::table_ready() ) {
			return 0;
		}
		global $wpdb;
		$t = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; no value enters the query
	}

	/** The daily delete: whatever the switches say, and gone by itself once the table is empty. */
	public static function daily(): void {
		if ( self::table_ready() ) {
			self::forget_old();
		}
		if ( 0 === self::row_count() ) {
			wp_clear_scheduled_hook( self::FORGET_HOOK );
		}
	}

	/** WordPress deleted a photo: its reading goes with it. */
	public static function forget_photo( $att_id ): void {
		if ( ! is_numeric( $att_id ) || (int) $att_id <= 0 || ! self::table_ready() ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( self::table(), array( 'media_id' => (int) $att_id ), array( '%d' ) );
	}

	/* ── The cron ─────────────────────────────────────────────────────────────────────────────────── */

	public static function schedules( $s ) {
		$s = is_array( $s ) ? $s : array();
		if ( ! isset( $s[ self::SCHEDULE ] ) ) {
			$s[ self::SCHEDULE ] = array( 'interval' => self::EVERY_S, 'display' => 'Every 5 minutes (Zorderz photo reader)' );
		}
		return $s;
	}

	public static function ensure_cron(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( self::now() + self::EVERY_S, self::SCHEDULE, self::HOOK );
		}
	}

	public static function ensure_daily(): void {
		if ( ! wp_next_scheduled( self::FORGET_HOOK ) && self::row_count() > 0 ) {
			wp_schedule_event( self::now() + 86400, 'daily', self::FORGET_HOOK );
		}
	}

	private static function stop_cron(): void {
		if ( wp_next_scheduled( self::HOOK ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/* ── The pass ─────────────────────────────────────────────────────────────────────────────────── */

	/** @return array what the run did, for its tests: read, waiting, failed, missed, dropped, acted. */
	public static function pass(): array {
		$did = array( 'read' => 0, 'waiting' => 0, 'failed' => 0, 'missed' => 0, 'dropped' => 0, 'acted' => 0 );
		if ( ! self::table_ready() ) {
			self::stop_cron();
			return $did;
		}
		self::forget_old();
		if ( ! self::reader_on() ) {
			self::stop_cron();
			return $did;
		}
		global $wpdb;
		$t = self::table();
		// A row whose last try was spent and never finished (the run died in the copy) has failed: it is not tried again.
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET state = 'failed' WHERE state IN ( 'queued', 'waiting' ) AND tries >= %d", self::TRIES ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE

		// One budget for the run. The readings handed on have half of it at most, and at least one new photo is read.
		$t0   = microtime( true );
		$late = self::act_read( $did, $t0, self::RUN_S / 2 );
		$rows = self::next_photos();
		if ( ! $rows ) {
			$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE state IN ( 'queued', 'waiting' )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; no value enters the query
			if ( ! $left && ! $late ) {
				self::stop_cron();
			}
			return $did;
		}
		$words = self::words();
		$kinds = self::kinds();
		foreach ( $rows as $i => $r ) {
			if ( $i > 0 && microtime( true ) - $t0 > self::RUN_S ) {
				break;
			}
			$done = self::read_one( $r, $words, $kinds, $did );
			$did[ $done ]++;
			if ( 'waiting' === $done ) {
				break;   // nobody answers this run
			}
		}
		return $did;
	}

	/** The photos to read this run: those near their 7 days that can still act, then the newest. */
	private static function next_photos(): array {
		global $wpdb;
		$t    = self::table();
		$rows = self::near_limit( self::PER_RUN );
		$have = array_flip( array_map( 'intval', array_column( $rows, 'id' ) ) );
		$next = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, media_id, user_id, tries, on_uses FROM {$t} WHERE state IN ( 'queued', 'waiting' ) AND tries < %d AND queued_at <= %s ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
			self::TRIES, self::stamp( self::now() - self::SETTLE_S ), self::PER_RUN * 2
		), ARRAY_A );
		foreach ( (array) $next as $r ) {
			if ( count( $rows ) < self::PER_RUN && ! isset( $have[ (int) $r['id'] ] ) ) {
				$rows[] = $r;
			}
		}
		return $rows;
	}

	/**
	 * A photo that can still act and was taken between 6 and 7 days ago goes ahead of newer ones, oldest first: the app
	 * that keeps the log takes none over 7 days old. Its time is Media's own. A lookup that fails leaves newest first.
	 */
	private static function near_limit( int $n ): array {
		if ( ! class_exists( 'ZDZ_User_Media' ) ) {
			return array();
		}
		global $wpdb;
		$t    = self::table();
		$m    = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$time = "( SELECT MIN( COALESCE( m.captured_at, m.created_at ) ) FROM {$m} m WHERE m.wp_attachment_id = r.media_id )";
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT r.id, r.media_id, r.user_id, r.tries, r.on_uses FROM {$t} r WHERE r.state IN ( 'queued', 'waiting' ) AND r.tries < %d AND r.queued_at <= %s AND r.on_uses <> '' AND {$time} BETWEEN %s AND %s ORDER BY {$time} ASC, r.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} and {$m} are $wpdb->prefix plus class constants; {$time} is the fixed subquery above
			self::TRIES, self::stamp( self::now() - self::SETTLE_S ), self::site_time( '-7 days' ), self::site_time( '-6 days' ), $n
		), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/** Read one queued photo. @return string what became of it: a key of pass()'s counts */
	private static function read_one( array $r, array $words, array $kinds, array &$did ): string {
		$id = (int) $r['id'];
		if ( ! has_filter( 'zdz_see_read' ) ) {
			self::set( $id, array( 'state' => 'waiting' ) );   // nobody to ask: no copy is made
			return 'waiting';
		}
		$path = self::file_of( (int) $r['media_id'] );
		if ( '' === $path ) {
			self::set( $id, array( 'state' => 'dropped' ) );   // the photo is gone, or never became a Media photo
			return 'dropped';
		}
		$before = (int) $r['tries'];
		$tries  = min( self::TRIES, $before + 1 );
		self::set( $id, array( 'tries' => $tries ) );
		$copy = self::copy( $path );
		$ans  = is_string( $copy ) ? apply_filters( 'zdz_see_read', null, array(
			'image_b64' => base64_encode( $copy ),
			'mime'      => 'image/jpeg',
			'words'     => $words,
			'kinds'     => $kinds,
		) ) : false;
		unset( $copy );
		if ( null === $ans ) {
			self::set( $id, array( 'state' => 'waiting', 'tries' => $before ) );   // the try is given back
			return 'waiting';
		}
		if ( ! is_array( $ans ) ) {
			self::set( $id, array( 'state' => $tries >= self::TRIES ? 'failed' : 'queued' ) );
			return 'missed';
		}
		$clean = self::check( $ans, $words );
		if ( null === $clean ) {
			self::set( $id, array( 'state' => 'failed', 'form' => null, 'words' => null, 'label' => '', 'reader_ver' => '', 'model' => '', 'ms' => 0 ) );
			return 'failed';
		}
		$label = self::label( $clean['form'], $clean['words'] );
		$cols  = array(
			'state'      => 'read',
			'read_at'    => self::stamp(),
			'form'       => wp_json_encode( $clean['form'] ),
			'words'      => wp_json_encode( $clean['words'] ),
			'label'      => $label,
			'reader_ver' => $clean['reader_ver'],
			'model'      => $clean['model'],
			'ms'         => $clean['ms'],
		);
		if ( null !== $clean['product'] ) {
			$cols['product'] = wp_json_encode( $clean['product'] );
		}
		self::set( $id, $cols );

		$use = self::would_act( $label );
		if ( '' !== $use && in_array( $use, explode( ',', (string) $r['on_uses'] ), true ) ) {
			self::act( $id, (int) $r['media_id'], $use, $clean['form'], $clean['words'] );
			$did['acted']++;
		} elseif ( '' !== (string) $r['on_uses'] ) {
			// Read and not acted on: never acted on later by itself. Only its own taker's catch-up hands it on again.
			self::set( $id, array( 'on_uses' => '' ) );
		}
		return 'read';
	}

	/**
	 * Readings already kept that may act now: handed on by their taker's catch-up, or given back by a busy app. They are
	 * acted on from the reading, with no second look at the photo. @return int how many are left after this run
	 */
	public static function act_read( array &$did, ?float $t0 = null, float $budget = self::RUN_S ): int {
		global $wpdb;
		$t     = self::table();
		$where = array();
		foreach ( self::uses() as $use => $v ) {
			if ( 'on' === $v ) {
				$where[] = $wpdb->prepare( '( label = %s AND on_uses LIKE %s )', self::USE_LABEL[ $use ], '%' . $wpdb->esc_like( $use ) . '%' );
			}
		}
		if ( ! $where ) {
			return 0;
		}
		$cond = "state = 'read' AND acted = '' AND verdict <> 'wrong' AND ( " . implode( ' OR ', $where ) . ' )';
		$some = (int) self::PER_RUN;
		$rows = $wpdb->get_results( "SELECT id, media_id, label, form, words, on_uses FROM {$t} WHERE {$cond} ORDER BY id DESC LIMIT {$some}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; {$cond} is fixed text and the parts prepared above; {$some} is a class constant, cast to int
		foreach ( (array) $rows as $r ) {
			if ( null !== $t0 && microtime( true ) - $t0 > $budget ) {
				break;
			}
			$use = self::would_act( (string) $r['label'] );
			if ( '' === $use || ! in_array( $use, explode( ',', (string) $r['on_uses'] ), true ) ) {
				continue;
			}
			$form  = json_decode( (string) $r['form'], true );
			$words = json_decode( (string) $r['words'], true );
			self::act( (int) $r['id'], (int) $r['media_id'], $use, is_array( $form ) ? $form : array(), is_array( $words ) ? $words : array() );
			$did['acted'] = ( $did['acted'] ?? 0 ) + 1;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$cond}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
	}

	private static function set( int $id, array $cols ): void {
		global $wpdb;
		$wpdb->update( self::table(), $cols, array( 'id' => $id ) );
	}

	/** The photo's original file; '' when it is no longer a Media photo or has no file. */
	public static function file_of( int $att_id ): string {
		if ( self::media_row( $att_id ) <= 0 ) {
			return '';
		}
		$path = function_exists( 'wp_get_original_image_path' ) ? (string) wp_get_original_image_path( $att_id ) : '';
		if ( '' === $path || ! is_file( $path ) ) {
			$path = (string) get_attached_file( $att_id );
		}
		return ( '' !== $path && is_file( $path ) ) ? $path : '';
	}

	/**
	 * The copy the reader is sent: redrawn upright, long side at most 1024 px, a fresh JPEG, and then every metadata
	 * segment is taken out of its bytes, whatever the image editor kept. @return string|WP_Error the JPEG's bytes
	 */
	public static function copy( string $path ) {
		$ed = wp_get_image_editor( $path );
		if ( is_wp_error( $ed ) ) {
			return $ed;
		}
		if ( method_exists( $ed, 'maybe_exif_rotate' ) ) {
			$ed->maybe_exif_rotate();
		}
		$size = $ed->get_size();
		if ( max( (int) ( $size['width'] ?? 0 ), (int) ( $size['height'] ?? 0 ) ) > self::LONG_SIDE ) {
			$r = $ed->resize( self::LONG_SIDE, self::LONG_SIDE, false );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		$ed->set_quality( self::JPEG_Q );
		$tmp = rtrim( get_temp_dir(), '/' ) . '/zml-see-' . bin2hex( random_bytes( 8 ) ) . '.jpg';
		$out = $ed->save( $tmp, 'image/jpeg' );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		$file  = is_array( $out ) && ! empty( $out['path'] ) ? (string) $out['path'] : $tmp;
		$bytes = is_file( $file ) ? (string) file_get_contents( $file ) : '';
		foreach ( array_unique( array( $file, $tmp ) ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
		$bytes = self::strip_jpeg_meta( $bytes );
		if ( '' === $bytes || strlen( $bytes ) > self::COPY_MAX ) {
			return new WP_Error( 'zml_see_copy', 'The copy could not be made.' );
		}
		return $bytes;
	}

	/**
	 * A JPEG with nothing but its picture: every APP1 to APP13 and APP15 segment (EXIF, GPS, XMP, ICC, IPTC, maker notes)
	 * and every comment is taken out; APP0 (JFIF), APP14 (how a CMYK JPEG's colours are read), the tables and the image
	 * data stay, every scan of a progressive JPEG too. Nothing after the end-of-image marker is kept. '' when the bytes
	 * are not a whole JPEG. PURE.
	 */
	public static function strip_jpeg_meta( string $b ): string {
		$n = strlen( $b );
		if ( $n < 4 || "\xFF\xD8" !== substr( $b, 0, 2 ) ) {
			return '';
		}
		$out = "\xFF\xD8";
		$i   = 2;
		while ( $i + 2 <= $n ) {
			if ( "\xFF" !== $b[ $i ] ) {
				return '';
			}
			$m = ord( $b[ $i + 1 ] );
			if ( 0xFF === $m ) {                                   // a fill byte
				$i++;
				continue;
			}
			if ( 0xD9 === $m ) {                                   // the end of the image: nothing after it is kept
				return $out . "\xFF\xD9";
			}
			if ( 0x01 === $m || ( $m >= 0xD0 && $m <= 0xD7 ) ) {   // a marker that stands alone
				$out .= substr( $b, $i, 2 );
				$i   += 2;
				continue;
			}
			if ( $i + 4 > $n ) {
				return '';
			}
			$len = ( ord( $b[ $i + 2 ] ) << 8 ) | ord( $b[ $i + 3 ] );
			if ( $len < 2 || $i + 2 + $len > $n ) {
				return '';
			}
			if ( ! ( ( $m >= 0xE1 && $m <= 0xEF && 0xEE !== $m ) || 0xFE === $m ) ) {
				$out .= substr( $b, $i, 2 + $len );
			}
			$i += 2 + $len;
			if ( 0xDA === $m ) {                                   // a scan: its data runs to the next real marker
				$j = $i;
				while ( true ) {
					$p = strpos( $b, "\xFF", $j );
					if ( false === $p || $p + 1 >= $n ) {
						return '';                                 // no end of image: not a whole JPEG
					}
					$nx = ord( $b[ $p + 1 ] );
					if ( 0x00 === $nx || ( $nx >= 0xD0 && $nx <= 0xD7 ) || 0xFF === $nx ) {
						$j = $p + ( 0xFF === $nx ? 1 : 2 );        // a stuffed byte, a restart marker, a fill byte
						continue;
					}
					break;
				}
				$out .= substr( $b, $i, $p - $i );
				$i    = $p;
			}
		}
		return '';
	}

	/* ── What a reading says ──────────────────────────────────────────────────────────────────────── */

	/**
	 * The reader's answer held to the closed form. The form may be flat or under 'form'. A trailer that is not on the
	 * business's list reads as not_sure. Keys that are not on the form are dropped, never stored.
	 *
	 * @return array|null { form, words, reader_ver, model, ms, product } (product: null when the look was not asked), or null when
	 *                    anything is off the form: nothing of it is kept
	 */
	public static function check( array $ans, ?array $brand = null ): ?array {
		$src  = isset( $ans['form'] ) && is_array( $ans['form'] ) ? $ans['form'] : $ans;
		$form = array();
		foreach ( self::FORM as $k => $allowed ) {
			if ( ! is_string( $src[ $k ] ?? null ) || ! in_array( $src[ $k ], $allowed, true ) ) {
				return null;
			}
			$form[ $k ] = $src[ $k ];
		}
		$which = $src['which_trailer'] ?? 'not_sure';
		if ( ! is_string( $which ) ) {
			return null;
		}
		$form['which_trailer'] = 'neither' === $which || isset( self::trailers()[ $which ] ) ? $which : 'not_sure';

		$found = $ans['words_found'] ?? array();
		$ms    = $ans['ms'] ?? 0;
		if ( ! is_array( $found ) || ! ( is_int( $ms ) || ( is_string( $ms ) && ctype_digit( $ms ) ) || ( is_float( $ms ) && $ms >= 0 ) ) ) {
			return null;
		}
		return array(
			'form'       => $form,
			'words'      => self::match_words( $found, null === $brand ? self::words() : $brand ),
			'reader_ver' => self::tag( $ans['reader_ver'] ?? '' ),
			'model'      => self::tag( $ans['model'] ?? '' ),
			'ms'         => max( 0, min( self::MS_MAX, (int) $ms ) ),
			'product'    => ZML_Product_Look::from_answer( $ans ),   // never fails the reading
		);
	}

	/** Only names of the list, matched whole and in any case, spelled as the list has them. PURE. */
	public static function match_words( array $found, array $brand ): array {
		$by = array();
		foreach ( $brand as $w ) {
			$by[ self::fold( (string) $w ) ] = (string) $w;
		}
		$out = array();
		foreach ( $found as $f ) {
			$k = is_string( $f ) ? self::fold( $f ) : '';
			if ( '' !== $k && isset( $by[ $k ] ) && ! in_array( $by[ $k ], $out, true ) ) {
				$out[] = $by[ $k ];
			}
		}
		return $out;
	}

	/** A version or a model's name: letters, digits and . _ : / @ + - only, 64 at most. Never free text. */
	public static function tag( $v ): string {
		return is_string( $v ) || is_int( $v ) || is_float( $v ) ? substr( (string) preg_replace( '/[^A-Za-z0-9._:\/@+\-]/', '', (string) $v ), 0, self::TAG_LEN ) : '';
	}

	/**
	 * What the photo is, in one word.
	 *   our_sign        a yard sign, in the ground, with one of our names read on it
	 *   our_trailer     a trailer with one of our names read on it, that is one of the business's own
	 *   estimate_notes  handwritten paperwork, or a printed form filled in by hand
	 *   not_sure        the reader was not sure what it is
	 *   other           everything else
	 */
	public static function label( array $form, array $words_found, ?array $trailers = null ): string {
		$what  = (string) ( $form['what'] ?? '' );
		$named = array() !== array_filter( $words_found, static function ( $w ) { return is_string( $w ) && '' !== trim( $w ); } );
		if ( 'not_sure' === $what ) {
			return 'not_sure';
		}
		if ( 'yard_sign' === $what && 'in_the_ground' === ( $form['standing'] ?? '' ) && $named ) {
			return 'our_sign';
		}
		if ( 'trailer' === $what && $named ) {
			$trailers = null === $trailers ? self::trailers() : $trailers;
			return isset( $trailers[ (string) ( $form['which_trailer'] ?? '' ) ] ) ? 'our_trailer' : 'other';
		}
		if ( 'paperwork' === $what && in_array( $form['paper_is'] ?? '', array( 'handwritten_notes', 'printed_form_filled_by_hand' ), true ) ) {
			return 'estimate_notes';
		}
		return 'other';
	}

	/** The use whose label this is, when it is not Off: what a reading would offer. '' when none. */
	public static function would_offer( string $label, ?array $uses = null ): string {
		$uses = null === $uses ? self::uses() : $uses;
		$use  = array_search( $label, self::USE_LABEL, true );
		return is_string( $use ) && 'off' !== ( $uses[ $use ] ?? 'off' ) ? $use : '';
	}

	/** The use that acts on this label: its use is On. '' when none. */
	public static function would_act( string $label, ?array $uses = null ): string {
		$uses = null === $uses ? self::uses() : $uses;
		$use  = array_search( $label, self::USE_LABEL, true );
		return is_string( $use ) && 'on' === ( $uses[ $use ] ?? 'off' ) && in_array( $use, self::ON_USES, true ) ? $use : '';
	}

	/* ── What a reading leads to ──────────────────────────────────────────────────────────────────── */

	/**
	 * Hand one read photo to the app that keeps its kind of log, once. The reading is claimed first ('asking', and only
	 * while nothing was done and nobody marked it Wrong), so a second run never asks again and a run that dies here says so.
	 * What comes back is kept as short codes only. @return string what it led to; 'busy' when the reading was given back; ''
	 */
	public static function act( int $id, int $att_id, string $use, array $form, array $words = array() ): string {
		global $wpdb;
		$t = self::table();
		if ( ! $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET acted = 'asking', acted_at = %s WHERE id = %d AND acted = '' AND verdict <> 'wrong'", self::stamp(), $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
			return '';
		}
		$did = 'none';
		$why = 'no_app';
		try {
			$uid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
			$mid = self::media_row( $att_id, $uid );
			if ( $mid <= 0 ) {
				$why = 'no_media_row';
			} elseif ( has_filter( 'zdz_see_act' ) ) {
				$which = (string) ( $form['which_trailer'] ?? '' );
				$mine  = self::trailers()[ $which ] ?? null;
				$ans   = apply_filters( 'zdz_see_act', null, array(
					'use'           => $use,
					'media'         => $mid,
					'user_id'       => $uid,
					'which_trailer' => $which,
					'words'         => array_values( array_filter( $words, 'is_string' ) ),
					'vehicles'      => is_array( $mine ) ? $mine['vehicles'] : array(),
					'trailer_words' => is_array( $mine ) ? self::trailer_words( $mine ) : array(),
				) );
				$said = is_array( $ans ) && is_string( $ans['did'] ?? null ) ? $ans['did'] : '';
				if ( in_array( $said, array_diff( self::ACTED, array( 'asking', 'taken_back', 'proved' ) ), true ) ) {
					$did = $said;
					$why = self::code( $ans['why'] ?? '' );
				} else {
					$why = 'no_answer';
				}
			}
		} catch ( \Throwable $e ) {
			$did = 'error';
			$why = self::code( get_class( $e ) );
		}
		if ( 'nothing' === $did && 'busy' === $why ) {
			// the app is busy with this person's other photo: asked again by a later pass, from the reading kept
			self::set( $id, array( 'acted' => '', 'acted_why' => '', 'acted_at' => null ) );
			return 'busy';
		}
		self::set( $id, array( 'acted' => $did, 'acted_why' => $why, 'acted_at' => self::stamp() ) );
		return $did;
	}

	/** A short code: lower-case letters, digits and _ only, 24 at most. */
	private static function code( $v ): string {
		return is_string( $v ) ? substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $v ) ), 0, 24 ) : '';
	}

	/** The Media row of an attachment; 0 when there is none. With $uid: 0 too when it is someone else's. */
	public static function media_row( int $att_id, ?int $uid = null ): int {
		if ( $att_id <= 0 || ! class_exists( 'ZDZ_User_Media' ) ) {
			return 0;
		}
		global $wpdb;
		$m   = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id FROM {$m} WHERE wp_attachment_id = %d ORDER BY id DESC LIMIT 1", $att_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$m} is $wpdb->prefix plus the class constant ZDZ_User_Media::TABLE
		return is_array( $row ) && ( null === $uid || ( $uid > 0 && (int) $row['user_id'] === $uid ) ) ? (int) $row['id'] : 0;
	}

	/** The attachment of a Media row; 0 when there is none, or there is no table to look in. */
	private static function attachment_of( $media_id ): int {
		if ( ! is_numeric( $media_id ) || (int) $media_id <= 0 || ! self::table_ready() || ! class_exists( 'ZDZ_User_Media' ) ) {
			return 0;
		}
		global $wpdb;
		$m = $wpdb->prefix . ZDZ_User_Media::TABLE;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT wp_attachment_id FROM {$m} WHERE id = %d", (int) $media_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$m} is $wpdb->prefix plus the class constant ZDZ_User_Media::TABLE
	}

	/**
	 * On zdz_see_taken_back: the person said the log made from this photo is not one, or undid it. $half 'start' (the
	 * drop-off) or 'end' (the pick-up) of a photo that did both takes back that half; the other half stands.
	 */
	public static function taken_back( $media_id, $half = '' ): void {
		$att = self::attachment_of( $media_id );
		if ( $att <= 0 ) {
			return;
		}
		global $wpdb;
		$t   = self::table();
		$now = self::stamp();
		if ( 'start' === $half || 'end' === $half ) {
			$gone  = 'start' === $half ? 'dropped_off' : 'picked_up';
			$stays = 'start' === $half ? 'picked_up' : 'dropped_off';
			$n     = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET acted = 'taken_back', acted_at = %s WHERE media_id = %d AND acted = %s", $now, $att, $gone ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
			if ( ! $n ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET acted = %s, acted_at = %s WHERE media_id = %d AND acted = 'moved'", $stays, $now, $att ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
			}
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET acted = 'taken_back', acted_at = %s WHERE media_id = %d AND acted IN ( 'logged', 'joined', 'placed', 'dropped_off', 'picked_up', 'moved', 'proved' )", $now, $att ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
	}

	/**
	 * On zdz_see_answered: the photo's taker answered the question an app kept for it, or it went unanswered. What that led
	 * to replaces 'asked'; a reading that was not 'asked' is left alone.
	 */
	public static function answered( $media_id, $did = '', $why = '' ): void {
		if ( ! is_string( $did ) || ! in_array( $did, array_diff( self::ACTED, array( 'asking', 'asked', 'taken_back' ) ), true ) ) {
			return;
		}
		$att = self::attachment_of( $media_id );
		if ( $att <= 0 ) {
			return;
		}
		global $wpdb;
		$t = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET acted = %s, acted_why = %s, acted_at = %s WHERE media_id = %d AND acted = 'asked'", $did, self::code( $why ), self::stamp(), $att ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
	}

	/* ── Is this right? ───────────────────────────────────────────────────────────────────────────── */

	/** An administrator's Right, Wrong, or neither, on one reading. */
	public static function mark( int $id, string $verdict ): bool {
		if ( $id <= 0 || ! in_array( $verdict, array( '', 'right', 'wrong' ), true ) || ! self::table_ready() ) {
			return false;
		}
		global $wpdb;
		$t = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET verdict = %s, verdict_at = %s WHERE id = %d AND state = 'read'", $verdict, self::stamp(), $id ) );
		// MySQL counts the rows it changed: the same press twice in one second changes none, and is marked all the same
		return $n || ( 0 === $n && $verdict === $wpdb->get_var( $wpdb->prepare( "SELECT verdict FROM {$t} WHERE id = %d AND state = 'read'", $id ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Three readings of a use marked Wrong in 7 days, since it went On, put it back to Watch only. @return string[] */
	public static function brake(): array {
		if ( ! self::table_ready() ) {
			return array();
		}
		global $wpdb;
		$t     = self::table();
		$raw   = self::raw_uses();
		$from  = self::stamp( self::now() - self::BRAKE_DAYS * 86400 );
		$since = self::on_since();
		$hit   = array();
		foreach ( self::ON_USES as $use ) {
			if ( 'on' !== ( $raw[ $use ] ?? '' ) ) {
				continue;
			}
			$n = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$t} WHERE verdict = 'wrong' AND label = %s AND verdict_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
				self::USE_LABEL[ $use ], max( $from, $since[ $use ] ?? '' )
			) );
			if ( $n >= self::BRAKE_N ) {
				$raw[ $use ] = 'watch';
				$hit[]       = $use;
			}
		}
		if ( $hit ) {
			update_option( self::USES_OPTION, $raw, true );
			$notes = get_option( self::BRAKE_OPTION, array() );
			$notes = is_array( $notes ) ? $notes : array();
			update_option( self::BRAKE_OPTION, array_merge( $notes, array_fill_keys( $hit, self::stamp() ) ), false );
		}
		return $hit;
	}

	/* ── What the page reads ──────────────────────────────────────────────────────────────────────── */

	/** The last $days days: readings by label, and how many were marked Right and Wrong. */
	public static function counts( int $days ): array {
		global $wpdb;
		$t    = self::table();
		$from = self::stamp( self::now() - $days * 86400 );
		$out  = array( 'labels' => array_fill_keys( self::LABELS, 0 ), 'right' => 0, 'wrong' => 0 );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT label, COUNT(*) AS n FROM {$t} WHERE state = 'read' AND read_at >= %s GROUP BY label", $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
		foreach ( (array) $rows as $r ) {
			if ( isset( $out['labels'][ $r['label'] ] ) ) {
				$out['labels'][ $r['label'] ] = (int) $r['n'];
			}
		}
		// How many of the two it did not place show one of the business's own kinds, by their name or by the draft.
		$out['kinds'] = array( 'other' => 0, 'not_sure' => 0 );
		if ( ZML_Product_Look::look()['kinds'] ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT label, product, product_label FROM {$t} WHERE state = 'read' AND read_at >= %s AND label IN ( 'other', 'not_sure' ) AND ( product IS NOT NULL OR product_label IS NOT NULL )", $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
			foreach ( (array) $rows as $r ) {
				$out['kinds'][ $r['label'] ] += '' !== ZML_Product_Look::seen( (string) $r['label'], $r['product'], $r['product_label'] ) ? 1 : 0;
			}
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT verdict, COUNT(*) AS n FROM {$t} WHERE verdict IN ( 'right', 'wrong' ) AND verdict_at >= %s GROUP BY verdict", $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
		foreach ( (array) $rows as $r ) {
			$out[ $r['verdict'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** What the readings of the last $days days led to, by kind. */
	public static function acted_counts( int $days ): array {
		global $wpdb;
		$t    = self::table();
		$out  = array_fill_keys( self::ACTED, 0 );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT acted, COUNT(*) AS n FROM {$t} WHERE acted <> '' AND acted_at >= %s GROUP BY acted", self::stamp( self::now() - $days * 86400 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
		foreach ( (array) $rows as $r ) {
			if ( isset( $out[ $r['acted'] ] ) ) {
				$out[ $r['acted'] ] = (int) $r['n'];
			}
		}
		return $out;
	}

	/** How many rows are in each state. */
	public static function states(): array {
		global $wpdb;
		$t    = self::table();
		$out  = array_fill_keys( self::STATES, 0 );
		$rows = $wpdb->get_results( "SELECT state, COUNT(*) AS n FROM {$t} GROUP BY state", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE; no value enters the query
		foreach ( (array) $rows as $r ) {
			if ( isset( $out[ $r['state'] ] ) ) {
				$out[ $r['state'] ] = (int) $r['n'];
			}
		}
		return $out;
	}

	/** The latest readings, newest first. Whose photo it is is not read. */
	public static function latest( int $page = 1 ): array {
		global $wpdb;
		$t = self::table();
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id, media_id, source, read_at, label, verdict, acted, product, product_label FROM {$t} WHERE state = 'read' ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
			self::PAGE_N, ( max( 1, $page ) - 1 ) * self::PAGE_N
		), ARRAY_A );
	}

	/**
	 * Thumbnails by the theme's own gated photo address, which shows an administrator any photo: no second way to fetch a
	 * picture. @return array attachment id => address
	 */
	public static function thumbs( array $att_ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $att_ids ) ) );
		if ( ! $ids || ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'secure_url' ) ) {
			return array();
		}
		global $wpdb;
		$m    = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$m} WHERE wp_attachment_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$m} is $wpdb->prefix plus the class constant ZDZ_User_Media::TABLE; the joined part is only %d placeholders, one per id
			$ids
		), ARRAY_A );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['wp_attachment_id'] ] = (string) ZDZ_User_Media::secure_url( $r, 'thumb' );
		}
		return $out;
	}

	/* ── The page: Zorderz -> Photo reader ────────────────────────────────────────────────────────── */

	public static function admin_menu(): void {
		$parent = menu_page_url( 'zdz-core-settings', false ) ? 'zdz-core-settings' : 'options-general.php';
		add_submenu_page( $parent, __( 'Photo reader', 'zorderz' ), __( 'Photo reader', 'zorderz' ), self::CAP, self::SLUG, array( __CLASS__, 'admin_page' ) );
	}

	public static function page_url(): string {
		$u = function_exists( 'menu_page_url' ) ? (string) menu_page_url( self::SLUG, false ) : '';
		return '' !== $u ? $u : admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * An administrator's press: the settings, or Right / Wrong on one reading, or one of the product look's. Each checks the
	 * capability and its own nonce here, on the server, every time; an array where a word goes is refused, never cast.
	 *
	 * @return string the notice to show, '' when nothing was asked
	 */
	public static function handle_post( array $p, array $files = array() ): string {
		if ( isset( $p['zml_look'] ) || isset( $p['zml_look_ask'] ) || isset( $p['zml_names'] ) ) {
			return ZML_Product_Look::handle_post( $p, $files );
		}
		if ( ! isset( $p['zml_see_save'] ) && ! isset( $p['zml_see_mark'] ) ) {
			return '';
		}
		if ( ! current_user_can( self::CAP ) ) {
			return 'refused';
		}
		$nonce = is_string( $p['_zml_see'] ?? null ) ? $p['_zml_see'] : '';
		if ( isset( $p['zml_see_save'] ) ) {
			$uses  = $p['uses'] ?? array();
			$words = $p['words'] ?? '';
			$line  = $p['on_line'] ?? null;
			if ( '' === $nonce || ! is_array( $uses ) || ! is_string( $words ) || ( null !== $line && ! is_string( $line ) ) || ! wp_verify_nonce( $nonce, 'zml_see_save' ) ) {
				return 'refused';
			}
			self::save_settings( wp_unslash( $uses ), wp_unslash( $words ), null === $line ? null : wp_unslash( $line ) );
			return 'saved';
		}
		$v   = $p['mark'] ?? null;
		$row = $p['row'] ?? null;
		if ( '' === $nonce || ! is_string( $v ) || ! ( is_string( $row ) || is_int( $row ) ) || ! wp_verify_nonce( $nonce, 'zml_see_mark' ) || ! self::mark( (int) $row, $v ) ) {
			return 'refused';
		}
		self::brake();
		return 'marked';
	}

	public static function admin_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$ready  = self::ensure_table();
		$notice = self::handle_post( $_POST, $_FILES ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() checks the capability and each form's own nonce before it reads anything else, and answers '' when nothing was asked
		if ( $ready ) {
			self::forget_old();
			self::brake();
			self::ensure_daily();
		}
		$page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;   // page numbers, cast to int: they change nothing
		$look = isset( $_GET['look_page'] ) ? max( 1, (int) $_GET['look_page'] ) : 1;
		$show = isset( $_GET['look_show'] ) && is_string( $_GET['look_show'] ) ? sanitize_key( $_GET['look_show'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which part of a list is shown: checked against the business's kinds (ZML_Product_Look::shows()), and it changes nothing
		echo self::render( $notice, $page, $ready, $look, $show ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() builds the page from fixed markup and escapes every value it puts in
	}

	private static function notice( string $kind, string $text ): string {
		return '<div class="notice notice-' . esc_attr( $kind ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** The page's HTML. No person is named and no user id is printed. */
	public static function render( string $notice = '', int $page = 1, bool $ready = true, int $look_page = 1, string $look_show = '' ): string {
		$uses = self::uses();
		$wait = ZML_Photo_Names::waiting( $ready );
		$st   = $ready ? self::states() : array_fill_keys( self::STATES, 0 );
		$h    = '<div class="wrap zml-see"><h1>' . esc_html__( 'Photo reader', 'zorderz' ) . '</h1>';
		/* translators: %s: who reads the photo, e.g. "the business's own computer". */
		$h .= '<p>' . esc_html( sprintf( __( 'The photo reader looks at a small copy of each new photo (taken in Camera or added in Media) and says what it shows: one of our yard signs, one of our trailers, estimate notes, or something else. The copy is redrawn first, with no place and no camera details, and is read by %s.', 'zorderz' ), self::reader_words() ) ) . '</p>';
		$h .= '<p>' . esc_html__( 'On Watch only the readings are kept here for administrators, and nothing is offered, logged or changed for anyone. On (yard signs and trailers): a photo of one of our yard signs in the ground is logged as a sign, from that photo, for the person who took it to confirm; a photo of our trailer at a spot that person booked drops it off, and one taken away from where they parked it picks that parking up. The app that keeps the log decides by its own rules, as for a log made by hand.', 'zorderz' ) . '</p>';
		$said = array(
			'saved'   => array( 'success', __( 'Saved.', 'zorderz' ) ),
			'marked'  => array( 'success', __( 'Marked.', 'zorderz' ) ),
			'refused' => array( 'error', __( 'That did not go through. Reload the page and try again.', 'zorderz' ) ),
		);
		$h .= isset( $said[ $notice ] ) ? self::notice( $said[ $notice ][0], $said[ $notice ][1] ) : ZML_Product_Look::notice_html( $notice );
		$brakes = get_option( self::BRAKE_OPTION, array() );
		$names  = self::use_words();
		foreach ( is_array( $brakes ) ? $brakes : array() as $use => $when ) {
			if ( isset( $names[ $use ] ) && is_string( $when ) ) {
				/* translators: 1: a use of the reader, 2: how many readings, 3: how many days, 4: a date and time. */
				$h .= self::notice( 'warning', sprintf( __( '%1$s went back to Watch only by itself: %2$d readings were marked Wrong in %3$d days (%4$s UTC).', 'zorderz' ), $names[ $use ], self::BRAKE_N, self::BRAKE_DAYS, $when ) );
			}
		}
		if ( ! $ready ) {
			$h .= self::notice( 'error', __( 'The photo reader could not make its table in the database, so nothing is read. Open this page again, or ask whoever runs the server.', 'zorderz' ) );
		}
		$h .= ZML_Photo_Names::waiting_html( $wait );
		if ( $st['waiting'] > 0 ) {
			$h .= self::notice( 'info', __( 'Photos are waiting: nothing is answering for the reader now. It is part of the Charts hub, so look at Charts first.', 'zorderz' ) );
		}
		$h .= self::settings_html( $uses, $names );
		$h .= self::counts_html( $ready, $st );
		$h .= self::latest_html( $page, $ready, $uses );
		$h .= ZML_Product_Look::render( $look_page, $ready, $look_show, $wait );
		/* translators: %d: a number of months. */
		return $h . '<p class="description">' . esc_html( sprintf( __( 'Kept %d months. Kinds and counts only: no person is named here.', 'zorderz' ), self::KEEP_MONTHS ) ) . '</p></div>';
	}

	/** The switches, the names and the camera's line. */
	private static function settings_html( array $uses, array $names ): string {
		$why = self::on_ok();
		$h   = '';
		if ( 'app' === $why ) {
			$h .= self::notice( 'info', __( 'On (log it) needs an app that keeps such a log, such as the Route Planner with yard signs and trailers. Until there is one, a use set On reads as Watch only.', 'zorderz' ) );
		} elseif ( 'camera' === $why ) {
			$h .= self::notice( 'info', __( 'On (log it) needs a Camera that says what is done with a photo. Until the Zorderz apps are updated, a use set On reads as Watch only.', 'zorderz' ) );
		}
		$h .= '<h2>' . esc_html__( 'What it watches for', 'zorderz' ) . '</h2><form method="post">' . wp_nonce_field( 'zml_see_save', '_zml_see', true, false );
		$h .= '<table class="form-table" role="presentation"><tbody>';
		$not = array(
			'trailer' => __( 'Off: none of the business\'s trailers are listed, so a trailer in a photo is never called ours. They are listed in the Identity Pack (catalog.yml, photo_look, trailers).', 'zorderz' ),
			'product' => ZML_Product_Look::why_not(),
		);
		foreach ( self::USES as $u ) {
			$h .= '<tr><th scope="row"><label for="zml-see-' . esc_attr( $u ) . '">' . esc_html( $names[ $u ] ) . '</label></th><td>';
			if ( ! self::offered( $u ) ) {
				$h .= '<p class="description">' . esc_html( $not[ $u ] ?? '' ) . '</p></td></tr>';
				continue;
			}
			$h      .= '<select id="zml-see-' . esc_attr( $u ) . '" name="uses[' . esc_attr( $u ) . ']">';
			$choices = array( 'off' => __( 'Off', 'zorderz' ), 'watch' => __( 'Watch only', 'zorderz' ) );
			if ( '' === $why && in_array( $u, self::ON_USES, true ) ) {
				$choices['on'] = __( 'On: log it', 'zorderz' );
			}
			foreach ( $choices as $v => $w ) {
				$h .= '<option value="' . esc_attr( $v ) . '"' . ( $v === $uses[ $u ] ? ' selected' : '' ) . '>' . esc_html( $w ) . '</option>';
			}
			$h .= '</select></td></tr>';
		}
		$h .= '<tr><th scope="row"><label for="zml-see-words">' . esc_html__( 'Our names, as they read on a sign or a trailer', 'zorderz' ) . '</label></th><td><textarea id="zml-see-words" name="words" rows="5" cols="40">' . esc_textarea( implode( "\n", self::words() ) ) . '</textarea>';
		/* translators: 1: how many names, 2: how many characters. */
		$h .= '<p class="description">' . esc_html( sprintf( __( 'One a line, up to %1$d names of up to %2$d characters. A sign or a trailer is ours only when one of these is read on it. Until you save a list, it is the names in the Business Profile and the Identity Pack (catalog.yml, photo_look).', 'zorderz' ), self::WORDS_MAX, self::WORD_LEN ) ) . '</p>';
		foreach ( 'on' === $uses['trailer'] ? self::trailer_words_missing() : array() as $label => $own ) {
			/* translators: 1: a trailer's name, 2: one or more names, quoted. */
			$h .= '<p class="description"><strong>' . esc_html( sprintf( __( 'Photos of "%1$s" log nothing until a line here is just its name: %2$s. A longer line is found only when the trailer shows all of it.', 'zorderz' ), $label, '"' . implode( '" ' . __( 'or', 'zorderz' ) . ' "', $own ) . '"' ) ) . '</strong></p>';
		}
		$h .= '</td></tr>';
		$h .= '<tr><th scope="row"><label for="zml-see-line">' . esc_html__( 'What the camera says while a use is On', 'zorderz' ) . '</label></th><td><textarea id="zml-see-line" name="on_line" rows="3" cols="60" maxlength="' . (int) self::LINE_MAX . '">' . esc_textarea( self::sanitize_line( get_option( self::LINE_OPTION, '' ) ) ) . '</textarea>';
		/* translators: 1: how many characters, 2 and 3: sentences the camera shows. */
		$h .= '<p class="description">' . esc_html( sprintf( __( 'One line, up to %1$d characters. Left empty, it says: "%2$s" While every use is Off or Watch only, it says: "%3$s"', 'zorderz' ), self::LINE_MAX, self::on_line(), self::watch_line() ) ) . '</p></td></tr>';
		return $h . '</tbody></table><p><button class="button button-primary" name="zml_see_save" value="1">' . esc_html__( 'Save', 'zorderz' ) . '</button></p></form>';
	}

	/** Two tables of counts: what the reader saw, and what the readings led to. */
	private static function counts_html( bool $ready, array $st ): string {
		$c7    = $ready ? self::counts( 7 ) : array();
		$c30   = $ready ? self::counts( 30 ) : array();
		$table = static function ( string $title, string $first, array $rows ): string {
			$h = '<h2>' . esc_html( $title ) . '</h2><table class="widefat striped" style="max-width:640px"><thead><tr><th>' . esc_html( $first ) . '</th><th>' . esc_html__( '7 days', 'zorderz' ) . '</th><th>' . esc_html__( '30 days', 'zorderz' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				$h .= '<tr><td>' . esc_html( $r[0] ) . '</td><td>' . (int) $r[1] . '</td><td>' . (int) $r[2] . '</td></tr>';
			}
			return $h . '</tbody></table>';
		};
		$rows = array();
		foreach ( self::label_words() as $k => $w ) {
			if ( 'other' === $k && array_sum( $c30['kinds'] ?? array() ) > 0 ) {
				/* translators: %s: what the business calls its product look, e.g. "Planters". */
				$rows[] = array( sprintf( __( '%s (which kind: see below)', 'zorderz' ), ZML_Product_Look::name() ), array_sum( $c7['kinds'] ), array_sum( $c30['kinds'] ) );
			}
			$rows[] = array( $w, ( $c7['labels'][ $k ] ?? 0 ) - ( $c7['kinds'][ $k ] ?? 0 ), ( $c30['labels'][ $k ] ?? 0 ) - ( $c30['kinds'][ $k ] ?? 0 ) );
		}
		$rows[] = array( __( 'Marked Right', 'zorderz' ), $c7['right'] ?? 0, $c30['right'] ?? 0 );
		$rows[] = array( __( 'Marked Wrong', 'zorderz' ), $c7['wrong'] ?? 0, $c30['wrong'] ?? 0 );
		$h      = $table( __( 'Readings', 'zorderz' ), __( 'What the reader saw', 'zorderz' ), $rows );

		$a7   = $ready ? self::acted_counts( 7 ) : array();
		$a30  = $ready ? self::acted_counts( 30 ) : array();
		$rows = array();
		foreach ( self::acted_words() as $k => $w ) {
			if ( ( $a30[ $k ] ?? 0 ) > 0 ) {
				$rows[] = array( $w, $a7[ $k ] ?? 0, $a30[ $k ] );
			}
		}
		if ( $rows ) {
			$h .= $table( __( 'What they led to', 'zorderz' ), __( 'Done', 'zorderz' ), $rows );
		}
		/* translators: 1: photos waiting, 2: how many tries, 3: photos not read, 4: photos dropped. */
		return $h . '<p>' . esc_html( sprintf( __( 'Waiting to be read: %1$d. Not read after %2$d tries: %3$d. Dropped: %4$d.', 'zorderz' ), $st['queued'] + $st['waiting'], self::TRIES, $st['failed'], $st['dropped'] ) ) . '</p>';
	}

	/** The latest readings, each with Right and Wrong. */
	private static function latest_html( int $page, bool $ready, array $uses ): string {
		$rows   = $ready ? self::latest( $page ) : array();
		$thumbs = self::thumbs( array_column( $rows, 'media_id' ) );
		$labels = self::label_words();
		$acted  = self::acted_words();
		$offers = self::offer_words();
		$h      = '<h2>' . esc_html__( 'Latest readings: is this right?', 'zorderz' ) . '</h2><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Photo', 'zorderz' ), __( 'What the reader saw', 'zorderz' ), __( 'Would offer, or did', 'zorderz' ), __( 'When (UTC)', 'zorderz' ), __( 'Right or wrong?', 'zorderz' ) ) as $w ) {
			$h .= '<th>' . esc_html( $w ) . '</th>';
		}
		$h .= '</tr></thead><tbody>';
		if ( ! $rows ) {
			$h .= '<tr><td colspan="5">' . esc_html__( 'No readings yet.', 'zorderz' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$offer = self::would_offer( (string) $r['label'], $uses );
			$done  = (string) $r['acted'];
			$say   = '' !== $done ? ( $acted[ $done ] ?? '' ) : ( $offers[ $offer ] ?? '' );
			$seen  = ZML_Product_Look::seen( (string) $r['label'], $r['product'], $r['product_label'] );   // one of the business's kinds, by its name
			$h    .= '<tr><td>' . self::thumb_html( $thumbs[ (int) $r['media_id'] ] ?? '', 80, 60 ) . '</td><td>' . esc_html( '' !== $seen ? $seen : ( $labels[ $r['label'] ] ?? $labels['other'] ) ) . '</td><td>' . esc_html( '' !== $say ? $say : '-' ) . '</td><td>' . esc_html( (string) $r['read_at'] ) . '</td><td><form method="post" style="display:inline">';
			$h    .= '<input type="hidden" name="_zml_see" value="' . esc_attr( wp_create_nonce( 'zml_see_mark' ) ) . '"><input type="hidden" name="row" value="' . (int) $r['id'] . '"><input type="hidden" name="zml_see_mark" value="1">';
			foreach ( array( 'right' => __( 'Right', 'zorderz' ), 'wrong' => __( 'Wrong', 'zorderz' ) ) as $v => $w ) {
				$is = $v === (string) $r['verdict'];
				$h .= '<button class="button' . ( $is ? ' button-primary' : '' ) . '" name="mark" value="' . esc_attr( $v ) . '" aria-pressed="' . ( $is ? 'true' : 'false' ) . '">' . esc_html( $w ) . '</button> ';
			}
			$h .= '</form></td></tr>';
		}
		return $h . '</tbody></table>' . self::pager( 'paged', $page, count( $rows ) >= self::PAGE_N );
	}

	public static function thumb_html( string $url, int $w, int $h ): string {
		return '' !== $url ? '<img src="' . esc_url( $url ) . '" alt="" width="' . $w . '" height="' . $h . '" style="object-fit:cover" loading="lazy">' : esc_html__( '(no longer in Media)', 'zorderz' );
	}

	/** Newer and Older. $url: the page they are of, when it is not this one as it opens. */
	public static function pager( string $arg, int $page, bool $more, string $at = '', string $url = '' ): string {
		$h   = '';
		$url = '' !== $url ? $url : self::page_url();
		if ( $page > 1 ) {
			$h .= '<a class="button" href="' . esc_url( add_query_arg( $arg, $page - 1, $url ) . $at ) . '">' . esc_html__( 'Newer', 'zorderz' ) . '</a> ';
		}
		if ( $more ) {
			$h .= '<a class="button" href="' . esc_url( add_query_arg( $arg, $page + 1, $url ) . $at ) . '">' . esc_html__( 'Older', 'zorderz' ) . '</a>';
		}
		return '' !== $h ? '<p>' . $h . '</p>' : '';
	}
}
