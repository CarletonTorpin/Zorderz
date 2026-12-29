<?php
/**
 * ZDZ_Team_Files — the team's files are not pages of the website.
 *
 * WordPress gives every media item a page and a place in its lists. For a business's job photos, customers' signature pages
 * and supplier papers that is a list of its customers. What a visitor who is not signed in is told is ZDZ_Visitor_Door's;
 * this class makes the files themselves private.
 *
 * The apps store a file as a private media item (zdz_team_file_post(), and ZDZ_User_Media::save() sees to it for any plugin
 * that keeps its photos there). Those stored before are made private once, in small steps: on WP-Cron, and at most once a
 * minute while an administrator uses wp-admin. A step walks the media rows, then the media items WordPress still shows, and
 * asks each app which of them are the team's (filter zdz_team_file_ids). A file an owner put on a published page, or uses
 * as the site's logo or icon, stays as it is. Nothing is moved, renamed or deleted, and what a person sees in the apps does
 * not change: the apps ask their own rules, never this status.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Team_Files {

	const HOOK    = 'zdz_team_files_step';
	const STATE   = 'zdz_team_files_state';   // { v, rows, items, set, kept, done }: how far the walk is; it stays on its own site (ZDZ_Company_Data)
	const PACE    = 'zdz_team_files_pace';    // one step a minute from wp-admin
	const VERSION = 1;                        // raise it to walk everything again
	const BATCH   = 100;
	const SECONDS = 4.0;

	public static function boot(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ), 30 );
		add_action( 'admin_init', array( __CLASS__, 'run_from_admin' ), 30 );
		add_action( 'zdz_company_data_imported', array( __CLASS__, 'again' ) );
	}

	/* ================================================================== the files stored before */

	/** How far the walk is. */
	public static function state(): array {
		$s = get_option( self::STATE, array() );
		$s = is_array( $s ) && self::VERSION === (int) ( $s['v'] ?? 0 ) ? $s : array();
		return array(
			'v'     => self::VERSION,
			'rows'  => (int) ( $s['rows'] ?? 0 ),    // the last media row looked at; -1 when all were
			'items' => (int) ( $s['items'] ?? 0 ),   // the last media item looked at
			'set'   => (int) ( $s['set'] ?? 0 ),     // made private
			'kept'  => (int) ( $s['kept'] ?? 0 ),    // the team's, left alone because a page or the site shows them
			'done'  => (int) ( $s['done'] ?? 0 ),    // when it finished
		);
	}

	public static function pending(): bool {
		return 0 === self::state()['done'];
	}

	/** Walk everything again (after the company's data was brought in from another site). */
	public static function again(): void {
		delete_option( self::STATE );
	}

	public static function schedule(): void {
		if ( self::pending() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/** A site whose WP-Cron does not run: an administrator's page load does a step, at most once a minute. */
	public static function run_from_admin(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) || ! self::pending() || get_transient( self::PACE ) ) {
			return;
		}
		set_transient( self::PACE, 1, 60 );
		self::run();
	}

	/** One step: batches for a few seconds, then the place is kept for the next step. Running it twice does no harm. */
	public static function run(): array {
		$s   = self::state();
		$end = microtime( true ) + self::SECONDS;
		while ( ! $s['done'] ) {
			$next = -1 === $s['rows'] ? self::batch_of_items( $s ) : self::batch_of_rows( $s );
			if ( null === $next ) {
				break;   // the database did not answer: the same place again, next time
			}
			$s = $next;
			update_option( self::STATE, $s, true );
			if ( microtime( true ) >= $end ) {
				break;
			}
		}
		if ( $s['done'] ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
		return $s;
	}

	/** The media rows: each row's own file, and the still a clip shows. */
	private static function batch_of_rows( array $s ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'zdz_user_media';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix and a fixed name
		$rows = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table
			? $wpdb->get_results( $wpdb->prepare( "SELECT id, wp_attachment_id, media_type, file_url, meta_json FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $s['rows'], self::BATCH ), ARRAY_A )
			: array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $rows ) {
			if ( '' !== (string) $wpdb->last_error ) {
				return null;
			}
			$s['rows'] = -1;
			return $s;
		}
		$ids = array();
		foreach ( $rows as $r ) {
			$s['rows'] = (int) $r['id'];
			$ids       = array_merge( $ids, self::items_of_row( $r ) );
		}
		return self::settle( $s, $ids );
	}

	/** @return int[] the media items behind one media row */
	private static function items_of_row( array $r ): array {
		$ids = array( (int) ( $r['wp_attachment_id'] ?? 0 ) );
		if ( $ids[0] <= 0 && '' !== (string) ( $r['file_url'] ?? '' ) ) {
			$ids[0] = (int) attachment_url_to_postid( (string) $r['file_url'] );
		}
		if ( false !== strpos( (string) ( $r['meta_json'] ?? '' ), 'poster_attachment_id' ) ) {
			$meta  = json_decode( (string) $r['meta_json'], true );
			$ids[] = is_array( $meta ) ? (int) ( $meta['poster_attachment_id'] ?? 0 ) : 0;
		}
		return $ids;
	}

	/** The media items WordPress still shows to everybody: the apps say which are the team's. */
	private static function batch_of_items( array $s ): ?array {
		global $wpdb;
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit' AND ID > %d ORDER BY ID ASC LIMIT %d",
			$s['items'], self::BATCH
		) ) );
		if ( ! $ids ) {
			if ( '' !== (string) $wpdb->last_error ) {
				return null;
			}
			$s['done'] = time();
			return $s;
		}
		$s['items'] = max( $ids );
		/**
		 * Which of these media items ($ids) are files the team stored in an app that keeps no media row for them?
		 * Add yours to $mine. (Files kept through ZDZ_User_Media are known already.)
		 */
		$mine = apply_filters( 'zdz_team_file_ids', array(), $ids );
		return self::settle( $s, array_intersect( array_map( 'intval', is_array( $mine ) ? $mine : array() ), $ids ) );
	}

	/** Make these private, but for the ones a page or the site itself shows. */
	private static function settle( array $s, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return $s;
		}
		$in    = implode( ',', $ids );   // whole numbers
		$ids   = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$in}) AND post_type = 'attachment' AND post_status = 'inherit'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is whole numbers cast above
		$shown = self::shown_on_the_site( $ids );
		foreach ( $ids as $id ) {
			if ( isset( $shown[ $id ] ) ) {
				$s['kept']++;
			} elseif ( self::set_private( $id ) ) {
				$s['set']++;
			}
		}
		return $s;
	}

	/** Only the status changes: no hooks that would make anything of an old photo, no new "modified" date. */
	private static function set_private( int $id ): bool {
		global $wpdb;
		$n = $wpdb->update( $wpdb->posts, array( 'post_status' => 'private' ), array( 'ID' => $id, 'post_type' => 'attachment', 'post_status' => 'inherit' ), array( '%s' ), array( '%d', '%s', '%s' ) );
		if ( $n ) {
			clean_post_cache( $id );
		}
		return (bool) $n;
	}

	/** Is this media item a file the team stored in an app (it has a media row, or an app answers for it)? */
	public static function is_team_file( int $id ): bool {
		global $wpdb;
		if ( $id <= 0 ) {
			return false;
		}
		$table = $wpdb->prefix . 'zdz_user_media';
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE wp_attachment_id = %d LIMIT 1", $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix and a fixed name
			return true;
		}
		$mine = apply_filters( 'zdz_team_file_ids', array(), array( $id ) );
		return is_array( $mine ) && in_array( $id, array_map( 'intval', $mine ), true );
	}

	/**
	 * ZDZ_User_Media::save() hands every file it is given to this, so a plugin that stored it as an ordinary media item
	 * leaves nothing in the open either. A file a page or the site itself shows stays as it is.
	 */
	public static function keep( int $id ): void {
		if ( $id > 0 && 'attachment' === get_post_type( $id ) && 'inherit' === (string) get_post_field( 'post_status', $id ) && ! self::shown_on_the_site( array( $id ) ) ) {
			self::set_private( $id );
		}
	}

	/* ================================================================== what an owner put on the site on purpose */

	/** @return array<int,true> the ones of $ids that a published page shows, or that are the site's own logo or icon */
	public static function shown_on_the_site( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out  = array();
		$site = array( (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_icon' ), (int) get_option( 'site_logo' ) );
		foreach ( $ids as $id ) {
			if ( in_array( $id, $site, true ) ) {
				$out[ $id ] = true;
			}
		}
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		if ( ! $types ) {
			return $out;
		}
		$in_types = "'" . implode( "','", array_map( 'esc_sql', $types ) ) . "'";
		$in_ids   = implode( ',', $ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $in_ids is whole numbers cast above; $in_types is the registered post types' names, escaped
		foreach ( (array) $wpdb->get_col( "SELECT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_thumbnail_id' AND m.meta_value IN ('" . implode( "','", $ids ) . "') AND p.post_status = 'publish' AND p.post_type IN ({$in_types})" ) as $id ) {
			$out[ (int) $id ] = true;
		}
		// A page shows a file by its address, at any size: the file's path in uploads, then perhaps a size, then the ending.
		$names = array();
		foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id IN ({$in_ids})", ARRAY_A ) as $r ) {
			$names[ (int) $r['post_id'] ] = (string) preg_replace( '/(?:-scaled|-rotated)?\.[A-Za-z0-9]+$/', '', (string) $r['meta_value'] );
		}
		$pages   = "FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in_types}) AND post_content LIKE %s";
		$files   = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID {$pages} LIMIT 1", '%uploads/%' ) );
		$gallery = array();   // a gallery names its files by number
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_content {$pages}", '%[gallery%' ) ) as $text ) {
			if ( preg_match_all( '/\[gallery\b[^\]]*\b(?:ids|include)\s*=\s*["\']?([0-9,\s]+)/i', (string) $text, $m ) ) {
				$gallery = array_merge( $gallery, array_map( 'intval', explode( ',', implode( ',', $m[1] ) ) ) );
			}
		}
		$own = self::own_text();
		foreach ( $ids as $id ) {
			$name = $names[ $id ] ?? '';
			if ( isset( $out[ $id ] ) || ( '' === $name && ! in_array( $id, $gallery, true ) ) ) {
				continue;
			}
			$texts = in_array( $id, $gallery, true ) || ! $files ? array() : (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_content {$pages}", '%' . $wpdb->esc_like( $name ) . '%' ) );
			if ( in_array( $id, $gallery, true ) || self::names_file( $own, $name ) || self::names_file( implode( "\n", $texts ), $name ) ) {
				$out[ $id ] = true;
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return $out;
	}

	/** Does this text hold the file's address, at any size? ('2026/03/lamp' is not '2026/03/lamp-2.jpg') */
	private static function names_file( string $text, string $name ): bool {
		return '' !== $name && '' !== $text && 1 === preg_match( '~' . preg_quote( $name, '~' ) . '(?:-\d+x\d+|-scaled|-rotated)?\.[A-Za-z0-9]{2,5}(?![A-Za-z0-9])~', $text );
	}

	/** Where the site names pictures outside its pages: the business's own logos and icons, the theme's settings, widgets. */
	public static function own_text(): string {
		$all = array(
			class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'brand', array() ) : array(),
			get_theme_mods(),
		);
		foreach ( array( 'widget_block', 'widget_media_image', 'widget_text', 'widget_custom_html' ) as $o ) {
			$all[] = get_option( $o, array() );
		}
		return str_replace( '\\/', '/', (string) wp_json_encode( $all, JSON_UNESCAPED_UNICODE ) );
	}
}

ZDZ_Team_Files::boot();
