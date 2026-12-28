<?php
/**
 * ZDZ_File_Door — a stored file opens only for whom it is, at /?zdz_file=2026/12/photo.jpg.
 *
 * WHY. The apps look who asks before they hand out a photo. The folder the photos lie in does not: a web server answers for
 * wp-content/uploads by itself, without WordPress, and gives a file to whoever has its address. A business may close that on
 * its own server with ONE rule (ZDZ_File_Rule shows it, and tries it), which sends every such address here. Without the rule
 * nobody ever comes here, and nothing is different for anybody.
 *
 *   a browser asks for /wp-content/uploads/2026/12/photo.jpg
 *     the server's rule ── 302, the same for everybody ──► /?zdz_file=2026/12/photo.jpg
 *     maybe_answer() ── verdict( person, file )
 *        yes ──► the file, "private", and "no-store" unless it is everybody's
 *        no  ──► not found: THE SAME ANSWER AS FOR A FILE THAT IS NOT THERE, and the same questions are asked for both
 *        nobody signed in, and the address was opened as a page ──► the sign-in page, and from there back to the file
 *
 * WHO MAY HAVE A FILE (verdict())
 *
 *   everybody         the business's logos and icons, what the theme's settings and the widgets show, what a published page
 *                     shows that visitors may open (ZDZ_Visitor_Door), and what the owner put on the list "Files that stay
 *                     open for everybody". A page opens only what its writer may have (may_publish()): whoever may publish
 *                     a post of his own opens no colleague's photo by naming it there
 *   the photo's own rule   a file with a row in the media table: whoever the photo server shows it to
 *                     (ZDZ_User_Media::may_see_photo()), and always the person of the row
 *   whoever uploaded it, and the people who use the app   a file no app keeps a row for
 *   nobody here       a file an app hands out itself only (filter zdz_file_door_closed: the chat's pictures, the documents
 *                     of Knowledge), a folder of its own inside uploads, and a kind of file WordPress would not store
 *   an account that is nobody's of the business has its own files and those of everybody; an account in Privacy View only
 *   those of everybody.
 *
 * WHAT MAKES A FILE SOMEBODY'S. Not its address: esc_url_raw() takes characters out of an address that a file's name may
 * hold, so a row can name another file than its own. What counts is WordPress' record of the file (records()) and the media
 * rows for that record. A row that names the file by its address alone never lets a person in. It can only keep people out.
 * Of two records of one file the later one speaks for it: WordPress gives a deleted file's name to the next upload. A later
 * record that no row knows does not speak alone: a plugin for translations gives one file a record for every language.
 *
 * Whatever hands out a stored file by its address asks verdict().
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_File_Door {

	/** The query key. The rule on the server writes it, so it never changes. */
	const KEY = 'zdz_file';

	/** Files the owner keeps open for everybody: paths inside uploads. */
	const OPEN = 'zdz_file_door_open';

	/** What opens in the browser. Every other kind is saved: a page or a script in it never runs as a page of this site. */
	const SHOWN = '#^(?:image/(?!svg)|audio/|video/|application/pdf$|text/plain$)#';

	/** What a server could run, whatever a plugin allows to be uploaded. */
	const PROGRAMS = '/^(?:php\d*|phtml|phar|phps|pht|cgi|pl|py|rb|sh|aspx?|jsp|htaccess|htpasswd|ini)$/';

	/** What WordPress adds to a file's name for the copies it makes: a size, "scaled", "rotated", an edit, a paper's first page. */
	const ADDED = '(?:-\d+x\d+|-scaled|-rotated|-e\d{10,14}|-pdf)';

	/** What stands on many pages and is written once: synced patterns, the site's own CSS and styles, a block theme's parts, the menus. */
	const PARTS = array( 'wp_block', 'custom_css', 'wp_global_styles', 'wp_template', 'wp_template_part', 'wp_navigation', 'nav_menu_item' );

	/** @var array<string,int[]> records(), once a request */
	private static $records = array();

	public static function boot(): void {
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_answer' ), 1 );       // the apps have loaded, and the gate of Privacy View has looked
		add_filter( 'wp_unique_filename', array( __CLASS__, 'own_name' ), 10, 4 );
	}

	/* ================================================================== the request */

	/** The file this request asks for: its path inside uploads; '' when it can be none; null when none is asked for. */
	public static function asked(): ?string {
		// The rule puts the address behind the key as the browser wrote it, so the rest of the line is the name: a "+" is a "+".
		$line = isset( $_SERVER['QUERY_STRING'] ) && is_string( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean() keeps a path inside uploads or nothing
		if ( 0 === strpos( $line, self::KEY . '=' ) ) {
			return self::clean( rawurldecode( substr( $line, strlen( self::KEY ) + 1 ) ) );
		}
		if ( ! isset( $_GET[ self::KEY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a file is read, nothing is changed
			return null;
		}
		$q = $_GET[ self::KEY ]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- as above
		return is_string( $q ) ? self::clean( (string) wp_unslash( $q ) ) : '';
	}

	/** A path inside uploads as it is written on the disk, or ''. Never one that leads out, and never a hidden file. */
	public static function clean( string $path ): string {
		if ( '' === $path || strlen( $path ) > 1024 || 1 !== preg_match( '//u', $path ) || preg_match( '/[\x00-\x1f\x7f\\\\]/', $path ) ) {
			return '';
		}
		$parts = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
		foreach ( $parts as $p ) {
			if ( '.' === $p[0] ) {
				return '';
			}
		}
		return implode( '/', $parts );
	}

	/** wp_loaded: answer the request for a file, and stop; or leave it to the sign-in page. */
	public static function maybe_answer(): void {
		$rel = is_admin() || wp_doing_ajax() || wp_doing_cron() ? null : self::asked();
		if ( null === $rel ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name the page caches of WordPress ask for
		}
		$uid  = (int) get_current_user_id();
		$says = self::verdict( $uid, $rel );
		$path = self::path( $rel );
		if ( $uid > 0 || '' !== $path ) {
			/**
			 * The server's rule sent somebody here: ZDZ_File_Rule looks whether it knows of the rule.
			 *
			 * @param bool $ours Somebody of the business? Anybody else could have typed the address.
			 */
			do_action( 'zdz_file_door_asked', $uid > 0 && self::uses_the_app( $uid ) );
		}
		if ( '' !== $says && '' !== $path ) {
			self::send( $path, $rel, $says );
		}
		if ( $uid <= 0 && 'GET' === $method && self::opened_as_a_page() ) {
			// A link in a note, opened by somebody who is not signed in: the front gate shows the sign-in page for the home
			// address this is, and signing in goes on to the file. Said of every address, whether there is a file or not.
			if ( class_exists( 'ZDZ_Login_Next' ) ) {
				ZDZ_Login_Next::remember( self::address( $rel ) );
			}
			nocache_headers();
			return;
		}
		self::not_found();
	}

	/** Is the address opened by itself, and not as a picture inside some page? */
	private static function opened_as_a_page(): bool {
		$dest = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? sanitize_key( $_SERVER['HTTP_SEC_FETCH_DEST'] ) : '';
		if ( '' !== $dest ) {
			return 'document' === $dest;
		}
		return isset( $_SERVER['HTTP_ACCEPT'] ) && is_string( $_SERVER['HTTP_ACCEPT'] ) && false !== stripos( wp_unslash( $_SERVER['HTTP_ACCEPT'] ), 'text/html' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only looked through for one word
	}

	/** One answer for "not there" and "not yours". */
	private static function not_found(): void {
		self::nothing_before();
		status_header( 404 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Cache-Control: private, no-store, max-age=0', true );
		header( 'X-Zdz-File: no', true );
		echo esc_html__( 'Not found.', 'zorderz' );
		exit;
	}

	private static function nothing_before(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
	}

	private static function send( string $path, string $rel, string $says ): void {
		$mime = self::kind( $rel );
		$all  = 'all' === $says;
		$tag  = '"' . dechex( (int) filemtime( $path ) ) . '-' . dechex( (int) filesize( $path ) ) . '"';
		self::nothing_before();
		status_header( 200 );
		header( 'X-Zdz-File: yes', true );
		header( 'X-Content-Type-Options: nosniff', true );
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		if ( $all ) {
			// The browser may keep it and asks again; a store in between never does: some of them know a page by its address
			// without the query, and would hand out a picture for the home page.
			header( 'Cache-Control: private, max-age=600, must-revalidate', true );
			header( 'ETag: ' . $tag, true );
			if ( isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) && $tag === str_replace( 'W/', '', trim( (string) wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared
				status_header( 304 );
				exit;
			}
		} else {
			header( 'Cache-Control: private, no-store, max-age=0', true );
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Referrer-Policy: no-referrer', true );
		}
		header( 'Content-Type: ' . $mime, true );
		$shown = 1 === preg_match( self::SHOWN, $mime );
		if ( ! $shown ) {
			header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox", true );
		}
		$name = basename( $rel );
		header( 'Content-Disposition: ' . ( $shown ? 'inline' : 'attachment' ) . '; filename="' . preg_replace( '/[^A-Za-z0-9._ -]/', '_', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ), true );
		if ( ! ZDZ_File_Stream::send( $path ) ) {
			self::not_found();
		}
		exit;
	}

	/* ================================================================== the decision */

	/**
	 * May this person have this file? 'all' when everybody may, 'own' when it is the person's, 'yes', or '' for no.
	 *
	 * It asks nothing of the disk, so it answers the same for a file that is not there.
	 *
	 * @param int    $uid 0 for somebody who is not signed in.
	 * @param string $rel The file's path inside uploads.
	 */
	public static function verdict( int $uid, string $rel ): string {
		$rel = self::clean( $rel );
		if ( '' === $rel || '' === self::kind( $rel ) ) {
			return '';
		}
		$records = self::records( $rel );
		return self::for_everybody( $rel, $records ) ? 'all' : self::of_a_person( $uid, $rel, $records );
	}

	/**
	 * What the file's own rule says of one person, whatever a page shows: 'own', 'yes', or ''.
	 *
	 * @param int[] $records records( $rel )
	 */
	private static function of_a_person( int $uid, string $rel, array $records ): string {
		if ( $uid <= 0 || ! self::in_the_library( $rel ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return '';
		}
		/**
		 * Is this a file an app hands out by itself only, to the people it is for? A plain true closes it here for everybody.
		 *
		 * @param bool   $closed  false.
		 * @param int[]  $records WordPress' records (attachments) that speak for the file; none when WordPress has none.
		 * @param string $rel     The file's path inside uploads.
		 */
		if ( true === apply_filters( 'zdz_file_door_closed', false, $records, $rel ) ) {
			return '';
		}
		$ours = self::uses_the_app( $uid );
		$rows = self::rows( $records, $rel );
		if ( $rows ) {
			if ( $uid === (int) $rows[0]['user_id'] ) {
				return 'own';
			}
			foreach ( $rows as $row ) {
				if ( ! $ours || ! ZDZ_User_Media::may_see_photo( $uid, $row ) ) {
					return '';
				}
			}
			return 'yes';
		}
		foreach ( $records as $id ) {
			if ( $uid !== (int) get_post_field( 'post_author', $id ) ) {
				// Somebody who writes the website's pages in wp-admin sees its ordinary pictures there; a file the apps stored
				// is private to WordPress, and is not one of them.
				return $ours || ( 'private' !== get_post_field( 'post_status', $id ) && user_can( $uid, 'upload_files' ) ) ? 'yes' : '';
			}
		}
		return $records ? 'own' : ( $ours ? 'yes' : '' );
	}

	/** Somebody of the business: a person who uses the app, or its shared device. Never a bare account. */
	private static function uses_the_app( int $uid ): bool {
		return ZDZ_User_Media::uses_app( $uid ) || ( class_exists( 'ZDZ_User_Roles' ) && ZDZ_User_Roles::is_shared_device( $uid ) );
	}

	/** Lies the file where WordPress files uploads: uploads/<year>/<month>/, or uploads itself on a site without months? */
	public static function in_the_library( string $rel ): bool {
		return 1 === preg_match( '#^(?:\d{4}/\d{2}/)?[^/]+$#', $rel );
	}

	/** What kind of file it is, by its ending; '' for a kind that is not handed out. */
	public static function kind( string $rel ): string {
		$ext = strtolower( (string) pathinfo( $rel, PATHINFO_EXTENSION ) );
		if ( '' === $ext || preg_match( self::PROGRAMS, $ext ) ) {
			return '';
		}
		$known = array( 'svg|svgz' => 'image/svg+xml', 'avif' => 'image/avif', 'heic' => 'image/heic', 'heif' => 'image/heif', 'json' => 'application/json' );
		return (string) ( wp_check_filetype( 'x.' . $ext, get_allowed_mime_types() + wp_get_mime_types() + $known )['type'] ?: '' );
	}

	/** The file on the disk, when it is a readable file really inside uploads; else ''. */
	public static function path( string $rel ): string {
		$dir  = (string) ( wp_get_upload_dir()['basedir'] ?? '' );
		$base = '' === $dir || '' === $rel ? false : realpath( $dir );
		$real = $base ? realpath( $base . '/' . $rel ) : false;
		return $real && 0 === strpos( $real, rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR ) && is_file( $real ) && is_readable( $real ) ? $real : '';
	}

	/** The file's own address on this site, from the root: '/wp-content/uploads/2026/12/photo.jpg'. */
	public static function address( string $rel ): string {
		return self::base_path() . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) );
	}

	/** Where uploads are on this site, as a path: '/wp-content/uploads'. '' when WordPress cannot say. */
	public static function base_path(): string {
		$p = trim( (string) wp_parse_url( (string) ( wp_get_upload_dir()['baseurl'] ?? '' ), PHP_URL_PATH ), '/' );
		return '' === $p ? '' : '/' . $p;
	}

	/**
	 * For ZDZ_Login_Next: a stored file's address, as signing in may lead back to it; '' for anything else. A file's name may
	 * hold letters with accents, an "@" or a space, which no page's address of the apps does. Only while the server sends
	 * those addresses here: otherwise nobody is asked to sign in for one.
	 */
	public static function next_path( string $path ): string {
		$base = class_exists( 'ZDZ_File_Rule' ) && ZDZ_File_Rule::is_on() ? self::base_path() : '';
		if ( '' === $base || 0 !== strpos( $path, $base . '/' ) ) {
			return '';
		}
		$rel = substr( $path, strlen( $base ) + 1 );
		return $rel === self::clean( $rel ) && self::in_the_library( $rel ) && '' !== self::kind( $rel ) && ! preg_match( '/[?#%<>"\'&]/', $rel ) ? self::address( $rel ) : '';
	}

	/* ================================================================== WordPress' records */

	/** A name without its ending and without what WordPress adds for its copies: 'IMG_1-300x200.jpg' is of 'IMG_1'. */
	public static function stem( string $name ): string {
		$name = (string) preg_replace( '/\.[A-Za-z0-9]{2,5}$/', '', (string) preg_replace( '/(\.[A-Za-z0-9]{2,5})\.(?:webp|avif)$/i', '$1', basename( $name ) ) );
		$bare = (string) preg_replace( '/' . self::ADDED . '+$/', '', $name );
		return '' === $bare ? $name : $bare;
	}

	/**
	 * WordPress' records of a file (attachments) that speak for it. One: the latest that names the file as its own, as one of
	 * its sizes, or as what it was before an edit; the earlier ones after it where no media row knows the latest. When none
	 * names it, but the file is named like a copy of some (a size WordPress has forgotten), all of those.
	 *
	 * @return int[]
	 */
	public static function records( string $rel ): array {
		if ( isset( self::$records[ $rel ] ) ) {
			return self::$records[ $rel ];
		}
		if ( ! self::in_the_library( $rel ) ) {
			return array();
		}
		global $wpdb;
		$dir  = false === strpos( $rel, '/' ) ? '' : dirname( $rel ) . '/';
		$name = basename( $rel );
		$stem = self::stem( $name );
		$near = array();
		$far  = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s", $wpdb->esc_like( $dir . $stem ) . '%' ), ARRAY_A ) as $r ) {
			$main = (string) $r['meta_value'];
			if ( $dir !== ( false === strpos( $main, '/' ) ? '' : dirname( $main ) . '/' ) ) {
				continue;
			}
			if ( $main === $rel || self::stem( $main ) === $stem ) {
				$near[] = (int) $r['post_id'];
			} elseif ( 0 === strcasecmp( self::stem( $main ), $stem ) ) {
				$far[] = (int) $r['post_id'];   // a server that does not tell capitals apart has one file for both names
			}
		}
		$near = array_values( array_filter( $near ?: $far, static function ( $id ) { return 'attachment' === get_post_type( $id ); } ) );
		$has  = array_values( array_filter( $near, static function ( $id ) use ( $name ) { return in_array( $name, self::names_of( $id ), true ); } ) );
		if ( $has ) {
			rsort( $has );
			$near = count( $has ) > 1 && ! self::has_a_row( $has[0] ) ? $has : array( $has[0] );
		} else {
			$ext  = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
			$same = array_values( array_filter( $near, static function ( $id ) use ( $ext ) { return strtolower( (string) pathinfo( (string) get_post_meta( $id, '_wp_attached_file', true ), PATHINFO_EXTENSION ) ) === $ext; } ) );
			$near = $same ?: $near;
		}
		self::$records[ $rel ] = $near;
		return $near;
	}

	private static function has_a_row( int $record ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $wpdb->prefix . ZDZ_User_Media::TABLE . ' WHERE wp_attachment_id = %d LIMIT 1', $record ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->prefix and a class constant
	}

	/** Every file name a record holds: its file, the one before WordPress made it smaller, its sizes, and those before an edit. */
	private static function names_of( int $id ): array {
		$out  = array( basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ) );
		$meta = get_post_meta( $id, '_wp_attachment_metadata', true );
		$sets = array( get_post_meta( $id, '_wp_attachment_backup_sizes', true ) );
		if ( is_array( $meta ) ) {
			$out[]  = basename( (string) ( $meta['original_image'] ?? '' ) );
			$sets[] = $meta['sizes'] ?? array();
		}
		foreach ( $sets as $set ) {
			foreach ( is_array( $set ) ? $set : array() as $one ) {
				$out[] = is_array( $one ) ? basename( (string) ( $one['file'] ?? '' ) ) : '';
			}
		}
		return array_values( array_filter( $out, 'strlen' ) );
	}

	/** Forget what was looked up (after a file was stored or deleted in the same request). */
	public static function forget(): void {
		self::$records = array();
	}

	/**
	 * The media table's rows that speak for a file, the oldest first: those for its records; else the clip whose still it is;
	 * else the oldest row that names it by its address: any row where WordPress has no record of the file, also one whose
	 * record is gone.
	 */
	private static function rows( array $records, string $rel ): array {
		global $wpdb;
		$t = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$q = "SELECT id, user_id, privacy, media_type, wp_attachment_id, file_url, thumbnail_url FROM {$t} WHERE ";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix and a class constant, $q a fixed statement, $in whole numbers
		if ( $records ) {
			$in   = implode( ',', array_map( 'intval', $records ) );
			$rows = (array) $wpdb->get_results( $q . "wp_attachment_id IN ({$in}) ORDER BY id ASC", ARRAY_A );
			if ( $rows ) {
				return $rows;
			}
			foreach ( $records as $id ) {
				$rows = (array) $wpdb->get_results( $wpdb->prepare( $q . 'meta_json LIKE %s OR meta_json LIKE %s ORDER BY id ASC', '%"poster_attachment_id":' . (int) $id . ',%', '%"poster_attachment_id":' . (int) $id . '}%' ), ARRAY_A );
				if ( $rows ) {
					return $rows;
				}
			}
		}
		$stem = '%' . $wpdb->esc_like( '/' . ( false === strpos( $rel, '/' ) ? '' : dirname( $rel ) . '/' ) . self::stem( $rel ) ) . '%';
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $q . ( $records ? 'wp_attachment_id = 0 AND ' : '' ) . '( file_url LIKE %s OR thumbnail_url LIKE %s ) ORDER BY id ASC', $stem, $stem ), ARRAY_A ) as $row ) {
			foreach ( array( 'file_url', 'thumbnail_url' ) as $k ) {
				$at = rawurldecode( (string) wp_parse_url( (string) $row[ $k ], PHP_URL_PATH ) );
				if ( dirname( $at ) === dirname( self::base_path() . '/' . $rel ) && self::stem( $at ) === self::stem( $rel ) ) {
					return array( $row );
				}
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array();
	}

	/* ================================================================== what is everybody's */

	/** @param int[] $records records( $rel ) */
	private static function for_everybody( string $rel, array $records ): bool {
		foreach ( self::kept_open() as $one ) {
			if ( $one === $rel || self::same_picture( $one, $rel, $records ) ) {
				return true;
			}
		}
		$site = array_filter( array( (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_icon' ), (int) get_option( 'site_logo' ), (int) get_option( 'woocommerce_placeholder_image' ) ) );
		if ( array_intersect( $records, $site ) ) {
			return true;
		}
		return ( class_exists( 'ZDZ_Team_Files' ) && self::shows( ZDZ_Team_Files::own_text(), $rel, $records ) ) || self::in_a_widget( $rel, $records ) || self::on_a_page( $rel, $records );
	}

	/** In a gallery, video, or audio widget: the first names its pictures by their numbers. (The others are in own_text().) */
	private static function in_a_widget( string $rel, array $records ): bool {
		$ids  = array();
		$urls = array();
		foreach ( array( 'widget_media_gallery', 'widget_media_video', 'widget_media_audio' ) as $o ) {
			foreach ( (array) get_option( $o, array() ) as $w ) {
				$ids    = array_merge( $ids, is_array( $w ) ? (array) ( $w['ids'] ?? array() ) : array(), array( is_array( $w ) ? ( $w['attachment_id'] ?? 0 ) : 0 ) );
				$urls[] = is_array( $w ) ? array_diff_key( $w, array( 'ids' => 1 ) ) : array();
			}
		}
		return array_intersect( $records, array_filter( array_map( 'intval', array_filter( $ids, 'is_scalar' ) ) ) ) || self::shows( (string) wp_json_encode( $urls ), $rel, $records );
	}

	/** @return string[] the owner's list */
	public static function kept_open(): array {
		$v = get_option( self::OPEN, array() );
		return array_values( array_filter( is_array( $v ) ? $v : array(), 'is_string' ) );
	}

	/** Are two paths copies of one picture: of the same record, or, without one, the same name but for what WordPress adds? */
	private static function same_picture( string $a, string $b, array $records_b ): bool {
		if ( $a === $b ) {
			return true;
		}
		if ( dirname( $a ) !== dirname( $b ) || self::stem( $a ) !== self::stem( $b ) ) {
			return false;
		}
		$records_a = self::records( $a );
		if ( $records_a || $records_b ) {
			return (bool) array_intersect( $records_a, $records_b );
		}
		return strtolower( (string) pathinfo( $a, PATHINFO_EXTENSION ) ) === strtolower( (string) pathinfo( $b, PATHINFO_EXTENSION ) );
	}

	/** Does this text hold the file's address on this site, at any size? */
	private static function shows( string $text, string $rel, array $records ): bool {
		foreach ( self::named_in( $text ) as $one ) {
			if ( self::same_picture( $one, $rel, $records ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] the files of this site's uploads that a text names by their addresses, as paths inside uploads */
	public static function named_in( string $text ): array {
		$base = self::base_path();
		$text = str_replace( '\\/', '/', $text );
		if ( '' === $base || false === strpos( $text, $base . '/' ) ) {
			return array();
		}
		// A quote mark inside an attribute ends an address too: style="background-image: url(&quot;…&quot;)".
		$text = (string) preg_replace( '/&(?:quot|apos|#0*3[49]|#x0*2[27]);/i', ' ', $text );
		// What a page builder keeps as JSON has its letters with accents as "\u00fc".
		$text = (string) preg_replace_callback( '/(?:\\\\u[0-9a-f]{4})+/i', static function ( array $c ): string { return (string) json_decode( '"' . $c[0] . '"' ); }, $text );
		if ( ! preg_match_all( '#((?:https?:)?//[^\s"\'<>()\\\\,;]*?)?' . preg_quote( $base, '#' ) . '/([^\s"\'<>()\\\\?\#,;]+)#i', $text, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$ours = self::hosts();
		$out  = array();
		foreach ( $m as $one ) {
			// The whole of what stands before: another site keeps its files under the same path, in a folder of its own too. A
			// service that makes pictures smaller has this site's name inside its address.
			$here = '' === $one[1] || array_intersect_key( $ours, array_flip( (array) preg_replace( '/:\d+$/', '', preg_split( '#[/=?&]+#', strtolower( $one[1] ) ) ) ) );
			$rel  = $here ? self::clean( rawurldecode( html_entity_decode( $one[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) : '';
			if ( '' !== $rel ) {
				$out[ $rel ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/** The names this site answers to, each with and without "www." */
	private static function hosts(): array {
		$out = array();
		foreach ( array( home_url( '/' ), site_url( '/' ), (string) ( wp_get_upload_dir()['baseurl'] ?? '' ) ) as $u ) {
			$h = (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
			if ( '' !== $h ) {
				$out[ $h ]          = true;
				$out[ 'www.' . $h ] = true;
			}
		}
		return $out;
	}

	/**
	 * Is the picture on a published page that whoever asks may open? In its text, in what a page builder keeps beside it, as
	 * its main picture, in a shop's or a gallery's list, or attached to it. A page behind a password shows its pictures to
	 * whoever has given the password.
	 *
	 * The same questions are asked for a file without a record, so the time says nothing about whether there is one.
	 */
	private static function on_a_page( string $rel, array $records ): bool {
		if ( ! class_exists( 'ZDZ_Visitor_Door' ) || ( ! ZDZ_Visitor_Door::open( 'pages' ) && ! has_filter( 'zdz_visitors_may_see' ) ) ) {
			return false;   // visitors see the sign-in page and nothing else
		}
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		if ( ! $types ) {
			return false;
		}
		global $wpdb;
		$types   = array_merge( $types, self::PARTS );
		$in      = "'" . implode( "','", array_map( 'esc_sql', $types ) ) . "'";
		$stem    = self::stem( $rel );
		$dir     = '%' . ( false === strpos( $rel, '/' ) ? '' : implode( '%', array_map( array( $wpdb, 'esc_like' ), explode( '/', dirname( $rel ) ) ) ) . '%' ) . '/';   // a "\/" between them, too
		$like    = array();
		foreach ( array( $stem, rawurlencode( $stem ), trim( (string) wp_json_encode( $stem ), '"' ) ) as $as_written ) {
			$like[] = $dir . $wpdb->esc_like( $as_written ) . '%';
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $in is the registered post types' names, escaped; $ids whole numbers
		$texts = array_merge(
			(array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content AS words FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID DESC LIMIT 300", $like ), ARRAY_A ),
			(array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, m.meta_value AS words FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_status = 'publish' AND p.post_type IN ({$in}) AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s ) ORDER BY p.ID DESC LIMIT 300", $like ), ARRAY_A )
		);
		foreach ( $texts as $r ) {
			if ( self::shows( (string) $r['words'], $rel, $records ) && self::may_open( (int) $r['ID'] ) && self::may_publish( (int) $r['ID'], $rel, $records ) ) {
				return true;
			}
		}
		$ids   = implode( ',', array_map( 'intval', $records ? $records : array( 0 ) ) );
		$pages = (array) $wpdb->get_col( "SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_thumbnail_id' AND m.meta_value IN ('" . str_replace( ',', "','", $ids ) . "') AND m.meta_value <> '0' AND p.post_status = 'publish' AND p.post_type IN ({$in})" );
		$pages = array_merge( $pages, (array) $wpdb->get_col( "SELECT a.post_parent FROM {$wpdb->posts} a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent WHERE a.ID IN ({$ids}) AND a.post_status = 'inherit' AND p.post_status = 'publish' AND p.post_type IN ({$in})" ) );
		foreach ( (array) $wpdb->get_results( "SELECT p.ID, m.meta_value AS words FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_product_image_gallery' AND m.meta_value <> '' AND p.post_status = 'publish' AND p.post_type IN ({$in})", ARRAY_A ) as $r ) {
			if ( array_intersect( $records, array_map( 'intval', explode( ',', (string) $r['words'] ) ) ) ) {
				$pages[] = $r['ID'];
			}
		}
		foreach ( (array) $wpdb->get_results( "SELECT ID, post_content AS words FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND ( post_content LIKE '%[gallery%' OR post_content LIKE '%[vc\\_%' )", ARRAY_A ) as $r ) {
			if ( preg_match_all( '/\[(?:gallery|vc_\w+)\b[^\]]*\b(?:ids|include|images?)\s*=\s*["\']?([0-9,\s]+)/i', (string) $r['words'], $m ) && array_intersect( $records, array_map( 'intval', explode( ',', implode( ',', $m[1] ) ) ) ) ) {
				$pages[] = $r['ID'];
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array_unique( array_map( 'intval', $pages ) ) as $id ) {
			if ( self::may_open( $id ) && self::may_publish( $id, $rel, $records ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * May this page give the file to everybody? Whoever may publish a post of his own can write any address into it, or take
	 * any picture by its number. So the page's writer has to be somebody who runs the website, or somebody who may have the
	 * file himself. A writer who may not publish (any more) had it published by somebody else: then what is private to one
	 * person stays closed, and nothing else.
	 */
	private static function may_publish( int $page, string $rel, array $records ): bool {
		$by   = (int) get_post_field( 'post_author', $page );
		$type = get_post_type_object( (string) get_post_type( $page ) );
		if ( $by <= 0 || user_can( $by, 'edit_others_posts' ) || '' !== self::of_a_person( $by, $rel, $records ) ) {
			return true;   // nobody's: made by a program on this server
		}
		if ( ! $records || ( $type && user_can( $by, $type->cap->publish_posts ) ) ) {
			return false;
		}
		$rows = self::rows( $records, $rel );
		foreach ( $rows as $row ) {
			if ( ! in_array( (string) $row['privacy'], array( 'team', 'public' ), true ) ) {
				return false;
			}
		}
		return $rows || 'private' !== get_post_field( 'post_status', $records[0] );
	}

	/** May a visitor open this page, or is it a part that is shown on pages visitors open? */
	private static function may_open( int $id ): bool {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || post_password_required( $post ) || ! ZDZ_Visitor_Door::open( 'pages', $post ) ) {
			return false;
		}
		return in_array( $post->post_type, self::PARTS, true ) || is_post_publicly_viewable( $post );
	}

	/* ================================================================== a name of its own */

	/**
	 * wp_unique_filename: while the rule is on, a new file gets eight letters of its own at the end of its name, whoever
	 * stores it: 'IMG_1234.jpg' becomes 'IMG_1234-kdxvprwz.jpg'. WordPress gives a deleted file's name to the next upload of
	 * it, and whatever wrote the old address down would then show another picture. A name is given once.
	 *
	 * As it was: a name an app makes itself (the apps' random ones), a zip (an install reads a plugin's or a theme's by its
	 * name), a file outside the month's folders, and a picture made from a stored file, which keeps that file's name so that it
	 * is known whose it is.
	 */
	public static function own_name( $filename, $ext = '', $dir = '', $callback = null ) {
		if ( ! is_string( $filename ) || is_callable( $callback ) || ! class_exists( 'ZDZ_File_Rule' ) || ! ZDZ_File_Rule::is_on() ) {
			return $filename;
		}
		$root = rtrim( str_replace( '\\', '/', (string) ( wp_get_upload_dir()['basedir'] ?? '' ) ), '/' );
		$dir  = rtrim( str_replace( '\\', '/', (string) $dir ), '/' );
		$in   = $dir === $root ? '' : ( '' !== $root && 0 === strpos( $dir, $root . '/' ) ? substr( $dir, strlen( $root ) + 1 ) : null );
		if ( null === $in || ! self::in_the_library( ( '' === $in ? '' : $in . '/' ) . 'x' ) ) {
			return $filename;
		}
		$end  = (string) pathinfo( $filename, PATHINFO_EXTENSION );
		$base = '' === $end ? $filename : substr( $filename, 0, -1 - strlen( $end ) );
		if ( 'zip' === strtolower( $end ) || preg_match( '/(?:^|[^0-9a-f])[0-9a-f]{32}(?:[^0-9a-f]|$)/', $base ) ) {
			return $filename;
		}
		if ( preg_match( '/' . self::ADDED . '$/', $base ) && self::made_from_a_stored_file( $dir, $base ) ) {
			return $filename;
		}
		do {
			$letters = '';
			for ( $i = 0; $i < 8; $i++ ) {
				$letters .= substr( 'bcdfghjkmnpqrstvwxz', random_int( 0, 18 ), 1 );   // no vowels: no words
			}
			$name = mb_strcut( $base, 0, 200, 'UTF-8' ) . '-' . $letters . ( '' === $end ? '' : '.' . $end );
		} while ( file_exists( $dir . '/' . $name ) );
		return $name;
	}

	/** Is there a stored file of which this name is a copy: 'paper-kdxvprwz-pdf' of 'paper-kdxvprwz.pdf'? */
	private static function made_from_a_stored_file( string $dir, string $base ): bool {
		$stem = self::stem( $base . '.jpg' );
		$hits = $stem === $base ? array() : glob( $dir . '/' . addcslashes( $stem, '\\*?[]{}' ) . '.*' );
		return (bool) $hits;
	}
}
