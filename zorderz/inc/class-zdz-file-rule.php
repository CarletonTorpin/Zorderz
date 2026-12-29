<?php
/**
 * ZDZ_File_Rule — the one rule on the business's own server that sends the address of a stored file to ZDZ_File_Door, and
 * "Who opens a stored file" on Zorderz → Settings, which shows it, tries it, and says what has to be so before it goes on.
 *
 * THE RULE IS THE OWNER'S. Off as Zorderz ships, and Zorderz writes nothing on a server by itself. The page gives the exact
 * lines for Apache and LiteSpeed (.htaccess in the uploads folder), for nginx, and for a host with a panel of its own. On
 * Apache and LiteSpeed one press writes them between two marks, and another takes them out: only after the same lines have
 * worked in a folder made for the trial, and the file is put back as it was when a stored file is not sent here afterwards.
 *
 * A REDIRECT (302), NEVER AN INTERNAL REWRITE. With an internal rewrite a private photo would be the answer to an address
 * that ends in .jpg, and a cache in front of the site (a CDN, the host's own) keeps what such an address answers: the first
 * person who may see a photo would put it into a store that hands it to everybody. With a redirect the address says only
 * "ask there", the same to everybody, and the photo comes from /?zdz_file=…, which says "private". And never a permanent one
 * (301): browsers keep those for good, and the rule could not be taken off again.
 *
 * THE LINES. The address goes behind the key as the browser wrote it (THE_REQUEST, $request_uri), so nothing in a file's name
 * can become a second key or a second header. An address written another way than the folder's own path is "not found":
 * it never falls through to the file.
 *
 * IS IT ON? look() asks for files made for the purpose, as a stranger, and reads what comes back. The answer is kept
 * (is_on()): Receipts hands out all of its photos by its own link while the rule is on, and new files get names of their own.
 * Somebody who sets the rule in his host's panel and never comes back to the page is noticed by the first address the rule
 * sends here (asked()).
 *
 * WHEN THE THEME GOES. Nobody else answers /?zdz_file=…, so with the lines still on the server every stored picture of the
 * website would be missing. Lines that were written by a press are taken out when another theme is switched on
 * (theme_goes()); a rule in nginx or in a host's panel only its owner can take out, and the page and the guide say so.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_File_Rule {

	/** { on: bool, what: one of look()'s words, at: when, open: endings still handed out }. It belongs to this server. */
	const STATE = 'zdz_file_door';

	const HOOK    = 'zdz_file_door_look';   // one look, a moment after the rule sent somebody here for the first time
	const PACE    = 'zdz_file_door_pace';   // at most one such look an hour
	const BUSY    = 'zdz_file_door_busy';   // one press at a time: when the one that runs began
	const SECTION = 'zdz-stored-files';
	const BEGIN   = '# BEGIN Zorderz stored files';
	const END     = '# END Zorderz stored files';

	const ACTIONS = array( 'zdz_files_check' => 'check', 'zdz_files_write' => 'write', 'zdz_files_remove' => 'remove', 'zdz_files_open' => 'save_open' );

	/** The endings a look asks for: a server may give its pictures out by one road and its papers by another. */
	const ENDINGS = array( 'jpg', 'pdf', 'mp4' );

	/** @var callable|null in place of wp_remote_get() (tests): ( url, args ) => what wp_remote_get() answers */
	public static $ask = null;

	public static function boot(): void {
		add_action( 'zdz_file_door_asked', array( __CLASS__, 'asked' ) );
		add_action( self::HOOK, array( __CLASS__, 'look_because_asked' ) );
		add_action( 'switch_theme', array( __CLASS__, 'theme_goes' ), 10, 2 );
		add_action( 'zdz_core_settings_after', array( __CLASS__, 'render' ), 25 );
		foreach ( array_keys( self::ACTIONS ) as $action ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, 'handle' ) );
		}
	}

	/* ================================================================== is it on? */

	public static function state(): array {
		$s = get_option( self::STATE, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'on'   => ! empty( $s['on'] ),
			'what' => is_string( $s['what'] ?? null ) ? $s['what'] : '',
			'at'   => (int) ( $s['at'] ?? 0 ),
			'open' => array_values( array_filter( (array) ( $s['open'] ?? array() ), 'is_string' ) ),
		);
	}

	/** Does the server send stored files' addresses to the door, as far as this site knows? */
	public static function is_on(): bool {
		return self::state()['on'];
	}

	private static function keep( array $look ): array {
		update_option( self::STATE, $look, true );
		return $look;
	}

	/**
	 * The door was asked for a file, so there may be a rule somewhere. When this site does not know of one, it looks, once an
	 * hour at most.
	 *
	 * @param bool $ours Was it somebody of the business? Then they have an hour of their own.
	 */
	public static function asked( $ours = false ): void {
		$pace = self::PACE . ( $ours ? '_ours' : '' );
		if ( ! self::is_on() && ! get_transient( $pace ) ) {
			set_transient( $pace, 1, HOUR_IN_SECONDS );
			if ( ! wp_next_scheduled( self::HOOK, array( (bool) $ours ) ) ) {
				wp_schedule_single_event( time(), self::HOOK, array( (bool) $ours ) );
			}
		}
	}

	/**
	 * That look. Where the server cannot open its own address, having been sent here is what there is to go by, but only when
	 * it was somebody of the business: a stranger can type the door's address, and would switch a rule on that is not there.
	 */
	public static function look_because_asked( $ours = false ): void {
		$s = self::look();
		if ( $ours && 'unknown' === $s['what'] ) {
			self::keep( array( 'on' => true ) + $s );
		}
	}

	/* ================================================================== does it apply here? */

	/** Why the rule can do nothing on this site, in words; '' when it can. */
	public static function why_not(): string {
		$up   = wp_get_upload_dir();
		$url  = (string) ( $up['baseurl'] ?? '' );
		$bare = static function ( string $u ): string { return (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) ); };
		if ( is_multisite() && get_site_option( 'ms_files_rewriting' ) ) {
			return __( 'This network of sites hands out its files through WordPress itself (the way of older networks), so there is no folder a rule could close.', 'zorderz' );
		}
		if ( '' === ZDZ_File_Door::base_path() || $bare( $url ) !== $bare( home_url( '/' ) ) ) {
			return __( 'This site\'s files have an address on another server than the site. The rule would not be asked there: who may open them is decided on that server.', 'zorderz' );
		}
		$last = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'posts_per_page' => 1, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids', 'no_found_rows' => true ) );
		$at   = $last ? (string) wp_get_attachment_url( (int) $last[0] ) : '';
		if ( '' !== $at && $bare( $at ) !== $bare( home_url( '/' ) ) ) {
			/* translators: %s: the name of another server */
			return sprintf( __( 'A plugin gives this site\'s files an address on another server (%s). They are open there to whoever has the address, and no rule here changes that.', 'zorderz' ), (string) wp_parse_url( $at, PHP_URL_HOST ) );
		}
		return '';
	}

	/** Do files lie in uploads itself, beside the folders of the months? */
	private static function flat(): bool {
		if ( ! get_option( 'uploads_use_yearmonth_folders' ) ) {
			return true;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value <> '' AND meta_value NOT LIKE %s AND post_id <> %d LIMIT 1", '%/%', (int) get_option( 'woocommerce_placeholder_image' ) ) );
	}

	/** The files inside uploads the rule is about, as a pattern without a group. What other plugins keep beside them is not touched. */
	private static function files(): string {
		return self::flat() ? '(?:[0-9][0-9][0-9][0-9]/[0-9][0-9]/)?[^/]+' : '[0-9][0-9][0-9][0-9]/[0-9][0-9]/[^/]+';
	}

	/** Folders inside uploads that an app has closed with an .htaccess of its own, which nginx does not read. */
	private static function closed_folders(): array {
		$out = array();
		$dir = (string) ( wp_get_upload_dir()['basedir'] ?? '' );
		foreach ( (array) glob( $dir . '/*/.htaccess' ) as $f ) {
			$name = basename( dirname( (string) $f ) );
			if ( preg_match( '/^[A-Za-z0-9._\-]+$/', $name ) && preg_match( '/^\s*(?:Require all denied|Deny from all)/mi', (string) file_get_contents( $f ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file on this server
				$out[] = $name;
			}
		}
		return $out;
	}

	/* ================================================================== the lines */

	/** Where the rule sends an address, without the file. The whole address: a server behind another one writes "http" by itself. */
	private static function to(): string {
		return home_url( '/' ) . '?' . ZDZ_File_Door::KEY . '=';
	}

	/** A path as a pattern, for the three kinds of servers. */
	private static function quote( string $path ): string {
		return str_replace( '\\-', '-', preg_quote( $path ) );
	}

	/** .htaccess inside $folder of uploads ('' for uploads itself), for the files $files says. */
	public static function apache( string $folder = '', string $files = '' ): string {
		$files = '' === $files ? self::files() : $files;
		$path  = self::quote( ZDZ_File_Door::base_path() . ( '' === $folder ? '' : '/' . $folder ) );
		return implode( "\n", array(
			self::BEGIN,
			'# A stored file opens only for whom it is. Taken out on Zorderz, Settings, "Who opens a stored file".',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteOptions Inherit',
			'RewriteCond %{THE_REQUEST} "^[A-Z]+ ' . $path . '/+([^ ?]+)" [NC]',
			'RewriteRule ^' . $files . '$ ' . self::to() . ( '' === $folder ? '' : $folder . '/' ) . '%1 [R=302,L,NE]',
			'RewriteRule ^' . $files . '$ - [R=404,L]',
			'</IfModule>',
			self::END,
		) ) . "\n";
	}

	public static function nginx(): string {
		$base = ZDZ_File_Door::base_path();
		$path = self::quote( $base );
		$out  = array(
			'# Zorderz: a stored file opens only for whom it is.',
			'# Inside the server block of this site, above every other "location".',
			'location ~* ^' . $path . '/' . self::files() . '$ {',
			'    if ($request_uri ~* "^' . $path . '/+([^?]+)") {',
			'        return 302 ' . self::to() . '$1;',
			'    }',
			'    return 404;',
			'}',
		);
		$closed = self::closed_folders();
		if ( $closed ) {
			$out[] = '# Folders the apps keep closed. nginx does not read the .htaccess in them.';
			$out[] = 'location ~* ^' . $path . '/(?:' . implode( '|', array_map( array( __CLASS__, 'quote' ), $closed ) ) . ')/ {';
			$out[] = '    return 404;';
			$out[] = '}';
		}
		return implode( "\n", $out ) . "\n";
	}

	/** What goes into the fields of a host's own panel: the name of the field => what to write. */
	public static function panel(): array {
		return array(
			__( 'Source, or "from"', 'zorderz' )         => '^' . self::quote( ZDZ_File_Door::base_path() ) . '/(' . self::files() . ')$',
			__( 'Destination, or "to"', 'zorderz' )      => self::to() . '$1',
			__( 'Type', 'zorderz' )                      => __( 'Temporary redirect (302)', 'zorderz' ),
			__( 'The address\'s own query', 'zorderz' )  => __( 'Discard', 'zorderz' ),
		);
	}

	/* ================================================================== the look */

	/** One request as somebody who is not signed in, without following where it leads: [ status, address it leads to, body, the door's mark ]; null when the server cannot reach itself. */
	private static function stranger( string $url ): ?array {
		$args = array( 'timeout' => 8, 'redirection' => 0, 'cookies' => array(), 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'headers' => array( 'Accept' => 'image/*', 'Cache-Control' => 'no-cache' ) );
		$r    = null !== self::$ask ? call_user_func( self::$ask, $url, $args ) : wp_remote_get( $url, $args );
		if ( is_wp_error( $r ) || ! is_array( $r ) ) {
			return null;
		}
		return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ), (string) wp_remote_retrieve_body( $r ), (string) wp_remote_retrieve_header( $r, 'x-zdz-file' ) );
	}

	/**
	 * What a stranger gets for one file that was made for the purpose:
	 *   on         sent to the door by a temporary redirect, and the door says no
	 *   off        the file itself
	 *   refused    the server says no by itself: then nobody gets the file, staff neither
	 *   permanent  sent to the door for good (301, 308)
	 *   inside     the door answered at the file's own address (an internal rewrite)
	 *   elsewhere  sent to another address
	 *   unknown    the server cannot reach its own address, or answered with an error
	 */
	private static function one( string $rel, string $bytes ): string {
		$url = set_url_scheme( rtrim( (string) wp_get_upload_dir()['baseurl'], '/' ) . '/' . $rel, (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) );
		$a   = self::stranger( $url );
		for ( $i = 0; $i < 2 && null !== $a && $a[0] >= 300 && $a[0] < 400 && wp_parse_url( $a[1], PHP_URL_PATH ) === wp_parse_url( $url, PHP_URL_PATH ); $i++ ) {
			$a = self::stranger( $a[1] );   // the same address with "https" or "www.": the site's own way of spelling itself
		}
		if ( null === $a || $a[0] >= 500 || $a[0] < 200 ) {
			return 'unknown';
		}
		if ( '' !== $a[3] ) {
			return 'inside';
		}
		if ( $a[0] < 300 ) {
			return $bytes === $a[2] ? 'off' : 'elsewhere';
		}
		if ( $a[0] >= 400 ) {
			return 'refused';
		}
		$q = (string) wp_parse_url( $a[1], PHP_URL_QUERY );
		if ( 0 !== strpos( $q, ZDZ_File_Door::KEY . '=' ) || rawurldecode( substr( $q, strlen( ZDZ_File_Door::KEY ) + 1 ) ) !== $rel
			|| strtolower( (string) wp_parse_url( $a[1], PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) {
			return 'elsewhere';
		}
		if ( in_array( $a[0], array( 301, 308 ), true ) ) {
			return 'permanent';
		}
		$b = self::stranger( $a[1] );
		if ( null === $b || $b[0] >= 500 ) {
			return 'unknown';
		}
		return 404 === $b[0] && 'no' === $b[3] ? 'on' : 'elsewhere';
	}

	/** Look at one file of each ending, made and deleted here, and keep the answer. @return array state() */
	public static function look(): array {
		$at = wp_upload_dir();
		if ( '' !== self::why_not() || ! empty( $at['error'] ) ) {
			return self::keep( array( 'on' => false, 'what' => 'not_here', 'at' => time(), 'open' => array() ) );
		}
		$found = array();
		foreach ( self::ENDINGS as $ending ) {
			$found[ $ending ] = self::try_in( (string) $at['path'], trim( (string) $at['subdir'], '/' ), $ending );
		}
		$kinds = array_unique( array_values( $found ) );
		$what  = 1 === count( $kinds ) ? $kinds[0] : ( in_array( 'off', $kinds, true ) ? 'part' : current( array_diff( $kinds, array( 'on' ) ) ) );
		// On, too, where a rule is written wrong or the host refuses by itself: what a customer opens must not depend on it.
		$on = 'unknown' === $what ? self::is_on() : array() !== array_diff( $kinds, array( 'off', 'unknown' ) );
		return self::keep( array( 'on' => $on, 'what' => $what, 'at' => time(), 'open' => array_keys( $found, 'off', true ) ) );
	}

	private static function try_in( string $dir, string $folder, string $ending ): string {
		$name  = 'zorderz-check-' . bin2hex( random_bytes( 8 ) ) . '.' . $ending;
		$bytes = 'Zorderz: a file made to see who can open it. ' . bin2hex( random_bytes( 8 ) );
		if ( strlen( $bytes ) !== @file_put_contents( $dir . '/' . $name, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a file of a few bytes that is deleted two lines below; without the right to write the answer is "unknown"
			return 'unknown';
		}
		$says = self::one( ( '' === $folder ? '' : $folder . '/' ) . $name, $bytes );
		wp_delete_file( $dir . '/' . $name );
		return $says;
	}

	/** state()'s word as a sentence, and whether it is good news. @return array{0:string,1:bool} */
	public static function in_words( array $s ): array {
		$w = array(
			'on'        => array( __( 'The rule is on. A stranger who asks for a stored file gets nothing; the people of the business see what they may see.', 'zorderz' ), true ),
			'off'       => array( __( 'The rule is off. A stored file opens for whoever has its address, as on every WordPress site.', 'zorderz' ), true ),
			/* translators: %s: endings of files, such as "jpg, pdf" */
			'part'      => array( sprintf( __( 'The rule holds for some files only. These still open for a stranger: %s. A server in front of this one may be handing them out by itself: put the rule there too.', 'zorderz' ), implode( ', ', $s['open'] ) ), false ),
			'refused'   => array( __( 'The server refuses stored files by itself, so nobody gets them at their own address, the people of the business neither. The rule has to send the address on instead.', 'zorderz' ), false ),
			'permanent' => array( __( 'The rule is a permanent redirect. Browsers keep those for good, and it could not be taken off again. Make it a temporary one (302).', 'zorderz' ), false ),
			'inside'    => array( __( 'The rule is an internal rewrite. A cache in front of the site could keep one person\'s photo and hand it to everybody. Make it a temporary redirect (302).', 'zorderz' ), false ),
			'elsewhere' => array( __( 'The address of a stored file leads somewhere else. The rule was made for another address of this site, or is written another way than below. Until it is put right, people miss pictures.', 'zorderz' ), false ),
			'unknown'   => array( __( 'This could not be tried: the server cannot open its own address, or answered with an error. Look yourself: open a stored photo\'s address in a private window of your browser. With the rule on, the sign-in page comes.', 'zorderz' ), false ),
			'not_here'  => array( self::why_not(), false ),
		);
		return $w[ $s['what'] ] ?? array( '', true );
	}

	/* ================================================================== what has to be so before it goes on */

	/**
	 * What would be missed with the rule on: rows of { label, ok, said }. An app whose pages are opened by somebody without an
	 * account adds its own on the filter zdz_file_door_ready.
	 */
	public static function ready(): array {
		$rows = array();
		if ( class_exists( 'ZDZ_Visitor_Door' ) && ZDZ_Visitor_Door::open( 'pages' ) ) {
			$rows[] = self::pages_ready();
		}
		$rows = apply_filters( 'zdz_file_door_ready', $rows );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			if ( is_array( $r ) && is_string( $r['label'] ?? null ) && is_string( $r['said'] ?? null ) ) {
				$out[] = array( 'label' => $r['label'], 'ok' => true === ( $r['ok'] ?? null ), 'said' => $r['said'] );
			}
		}
		return $out;
	}

	/** The pictures on the business's published pages, read as a visitor gets the pages: each has to be one the door gives to everybody. */
	private static function pages_ready(): array {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$pages = get_posts( array( 'post_type' => $types, 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 100, 'orderby' => array( 'type' => 'ASC', 'modified' => 'DESC' ), 'no_found_rows' => true ) );
		$seen  = 0;
		$tried = 0;
		$dir   = (string) ( wp_get_upload_dir()['basedir'] ?? '' );
		$miss  = array();
		$until = microtime( true ) + 40;
		foreach ( $pages as $p ) {
			if ( microtime( true ) > $until ) {
				break;   // the answer says how many were looked at
			}
			if ( in_array( $p->post_name, ZDZ_Visitor_Door::OWN, true ) ) {
				continue;
			}
			$tried++;
			$a = self::stranger( (string) get_permalink( $p ) );
			if ( null === $a || 200 !== $a[0] ) {
				continue;
			}
			$seen++;
			foreach ( ZDZ_File_Door::named_in( $a[2] ) as $rel ) {
				if ( ZDZ_File_Door::in_the_library( $rel ) && is_file( $dir . '/' . $rel ) && ( '' === ZDZ_File_Door::path( $rel ) || 'all' !== ZDZ_File_Door::verdict( 0, $rel ) ) ) {
					$miss[ $rel ] = true;
				}
			}
		}
		$label = __( 'Pictures on your published pages', 'zorderz' );
		if ( $miss ) {
			/* translators: %s: paths of files */
			return array( 'label' => $label, 'ok' => false, 'said' => sprintf( __( 'Visitors would miss these, because it is not clear which page they are on, or because whoever wrote the page may not see them himself. Put them on the list of files that stay open for everybody: %s', 'zorderz' ), implode( ', ', array_slice( array_keys( $miss ), 0, 30 ) ) ) );
		}
		if ( $tried > 0 && 0 === $seen ) {
			return array( 'label' => $label, 'ok' => false, 'said' => __( 'None of your published pages could be opened from here, so nobody knows whether a picture would be missed. Another plugin may be keeping visitors out, or the server cannot open its own address.', 'zorderz' ) );
		}
		/* translators: %s: a number of pages */
		return array( 'label' => $label, 'ok' => true, 'said' => sprintf( _n( '%s page was looked at. Its pictures go on for visitors.', '%s pages were looked at. Their pictures go on for visitors.', $seen, 'zorderz' ), number_format_i18n( $seen ) ) );
	}

	/* ================================================================== writing it, on Apache and LiteSpeed */

	private static function file(): string {
		return rtrim( (string) ( wp_get_upload_dir()['basedir'] ?? '' ), '/\\' ) . '/.htaccess';
	}

	/** May this person have the server's file changed here? */
	private static function may_write(): bool {
		return current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() ) && ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS );
	}

	/** Does the server read .htaccess, by its own name? */
	private static function reads_htaccess(): bool {
		$s = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		return 1 === preg_match( '/apache|litespeed/i', $s );
	}

	/** Is Zorderz' own block in the uploads folder's .htaccess? */
	public static function written(): bool {
		$f = self::file();
		return is_readable( $f ) && false !== strpos( (string) file_get_contents( $f ), self::BEGIN ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file on this server
	}

	/** The lines are there, and send people to another address than this site's: a copy of the site, or a new address. */
	private static function leads_elsewhere(): bool {
		return self::written() && false === strpos( (string) file_get_contents( self::file() ), ' ' . self::to() . '%1 ' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file on this server
	}

	/** The file's text without Zorderz' block; everything else as it was. */
	public static function without( string $text ): string {
		$rest = preg_replace( '/^' . preg_quote( self::BEGIN, '/' ) . '\R.*?^' . preg_quote( self::END, '/' ) . '[ \t]*(?:\R|\z)/ms', '', $text );
		return is_string( $rest ) ? $rest : $text;
	}

	/**
	 * Write the whole file or nothing of it. The new text goes into a file beside it, which then takes its place in one step:
	 * the server reads this file for every picture, and a full disk or a press that dies must not leave it half written. A
	 * file that is a link belongs to more than this site, and one nobody may write is somebody's decision: neither is touched.
	 */
	private static function put( string $file, string $text ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- the owner's press on a file of this server; WP_Filesystem cannot replace a file in one step. Without the right to write the page says so
		if ( is_link( $file ) || ( file_exists( $file ) && ! is_writable( $file ) ) ) {
			return false;
		}
		$new  = $file . '-zorderz-' . bin2hex( random_bytes( 6 ) );
		$mode = file_exists( $file ) ? fileperms( $file ) & 0777 : ( fileperms( dirname( $file ) ) & 0666 ) | 0444;
		$ok   = strlen( $text ) === @file_put_contents( $new, $text );
		@chmod( $new, $mode );   // a disk without such rights refuses it, and has none to keep
		$ok = $ok && @rename( $new, $file );
		if ( ! $ok && file_exists( $new ) ) {
			@unlink( $new );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
		return $ok;
	}

	/** One press at a time. One that died holds the next one up for five minutes. */
	private static function busy( bool $take ): bool {
		if ( ! $take ) {
			return delete_option( self::BUSY );
		}
		if ( add_option( self::BUSY, time(), '', false ) ) {
			return true;
		}
		if ( (int) get_option( self::BUSY ) > time() - 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		delete_option( self::BUSY );
		return add_option( self::BUSY, time(), '', false );
	}

	private static function not_now(): array {
		return array( __( 'Another press is at work on this. Look again in a minute.', 'zorderz' ), false );
	}

	/** Another theme is switched on, and nobody will answer at the door: the lines a press wrote go with this one. */
	public static function theme_goes( $name = '', $theme = null ): void {
		if ( ( is_object( $theme ) && method_exists( $theme, 'get_template' ) && basename( dirname( __DIR__ ) ) === $theme->get_template() ) || ! self::written() ) {
			return;   // a child theme of this one goes on answering
		}
		$file = self::file();
		$rest = self::without( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file on this server
		if ( '' === trim( $rest ) && ! is_link( $file ) ) {
			wp_delete_file( $file );
		} elseif ( ! self::put( $file, $rest ) ) {
			return;
		}
		self::keep( array( 'on' => false, 'what' => 'off', 'at' => time(), 'open' => array() ) );
		self::log( 'off, because another theme was switched on' );
	}

	/** Do the lines work on this server? Tried in a folder of its own, where nothing else lies. */
	private static function works_here(): string {
		$folder = 'zorderz-check-' . bin2hex( random_bytes( 6 ) );
		$dir    = dirname( self::file() ) . '/' . $folder;
		if ( ! wp_mkdir_p( $dir ) ) {
			return 'unknown';
		}
		$says = self::put( $dir . '/.htaccess', self::apache( $folder, '[^/]+' ) ) ? self::try_in( $dir, $folder, 'jpg' ) : 'unknown';
		wp_delete_file( $dir . '/.htaccess' );
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the empty folder made above
		return $says;
	}

	/** @return array{0:string,1:bool} */
	public static function write( array $post ): array {
		if ( ! self::may_write() || ! self::reads_htaccess() || '' !== self::why_not() ) {
			return array( __( 'This cannot be written here. Use the lines below.', 'zorderz' ), false );
		}
		foreach ( self::ready() as $row ) {
			if ( ! $row['ok'] ) {
				return array( $row['label'] . ': ' . $row['said'] . ' ' . __( 'Nothing was changed.', 'zorderz' ), false );
			}
		}
		if ( ! self::busy( true ) ) {
			return self::not_now();
		}
		try {
			return self::write_now();
		} finally {
			self::busy( false );
		}
	}

	/** @return array{0:string,1:bool} */
	private static function write_now(): array {
		$tried = self::works_here();
		if ( 'on' !== $tried ) {
			return array( 'unknown' === $tried
				? __( 'The rule was tried in a folder made for it, and what a stranger gets there could not be seen: the server cannot open its own address, or answered with an error. Nothing was changed.', 'zorderz' )
				: __( 'The rule was tried in a folder made for it, and this server does not follow it there. Nothing was changed. Another server may stand in front of this one: ask your host to put the rule there.', 'zorderz' ), false );
		}
		$file = self::file();
		$had  = is_file( $file );
		$was  = $had ? file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file on this server
		if ( ! is_string( $was ) || ! self::put( $file, self::apache() . self::without( $was ) ) ) {
			return array( __( 'The .htaccess file in the uploads folder could not be written. Use the lines below.', 'zorderz' ), false );
		}
		$back  = static function () use ( $had, $file, $was ): void { $had ? self::put( $file, $was ) : wp_delete_file( $file ); };
		$known = false;
		register_shutdown_function( static function () use ( &$known, $back ): void {
			if ( ! $known ) {
				$back();   // the press was ended before anybody saw whether the server can live with the lines
			}
		} );
		$s     = self::look();
		$known = true;
		if ( 'on' !== $s['what'] ) {
			$back();
			$again = self::look();
			return array( self::in_words( $s )[0] . ' ' . ( 'on' === $again['what'] ? '' : __( 'So it was taken out again, and everything is as it was.', 'zorderz' ) ), false );
		}
		self::log( 'on' );
		return array( self::in_words( $s )[0], true );
	}

	/** @return array{0:string,1:bool} */
	public static function remove( array $post ): array {
		if ( ! self::busy( true ) ) {
			return self::not_now();
		}
		try {
			return self::remove_now();
		} finally {
			self::busy( false );
		}
	}

	/** @return array{0:string,1:bool} */
	private static function remove_now(): array {
		$file = self::file();
		$was  = self::may_write() && self::written() ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file on this server
		if ( ! is_string( $was ) ) {
			return array( __( 'There are no lines of Zorderz to take out.', 'zorderz' ), false );
		}
		$rest = self::without( $was );
		if ( $rest === $was ) {
			return array( __( 'One of the two marks is gone, so it cannot be seen where the lines of Zorderz end. Take them out of the .htaccess file in the uploads folder by hand.', 'zorderz' ), false );
		}
		if ( '' === trim( $rest ) && ! is_link( $file ) ) {
			wp_delete_file( $file );
		} elseif ( ! self::put( $file, $rest ) ) {
			return array( __( 'The .htaccess file in the uploads folder could not be written. Take the lines between the two marks out by hand.', 'zorderz' ), false );
		}
		self::log( 'off' );
		return self::in_words( self::look() );
	}

	/** @return array{0:string,1:bool} */
	public static function check( array $post ): array {
		$s   = self::look();
		$out = self::in_words( $s );
		foreach ( self::ready() as $row ) {
			$out[0] .= "\n" . $row['label'] . ': ' . $row['said'];
			$out[1]  = $out[1] && $row['ok'];
		}
		return $out;
	}

	/** @return array{0:string,1:bool} */
	public static function save_open( array $post ): array {
		$list = array();
		$bad  = array();
		foreach ( preg_split( '/\R/', is_string( $post['open'] ?? null ) ? $post['open'] : '' ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$named = ZDZ_File_Door::named_in( $line );
			$rel   = $named ? $named[0] : ZDZ_File_Door::clean( rawurldecode( ltrim( $line, '/' ) ) );
			if ( '' !== ZDZ_File_Door::path( $rel ) ) {
				$list[] = $rel;
			} else {
				$bad[] = $line;
			}
		}
		if ( $bad ) {
			/* translators: %s: what was typed */
			return array( sprintf( __( 'No stored file of this site: %s. Nothing was changed.', 'zorderz' ), implode( ', ', array_slice( $bad, 0, 5 ) ) ), false );
		}
		update_option( ZDZ_File_Door::OPEN, array_slice( array_values( array_unique( $list ) ), 0, 500 ), false );
		return array( __( 'Saved.', 'zorderz' ), true );
	}

	private static function log( string $what ): void {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( get_current_user_id(), 'file_rule_changed', 'The rule for stored files: ' . $what, 'zorderz' );
		}
	}

	/* ================================================================== the page */

	/** Every form of this section comes here: an administrator, the form's own mark, then its one step. */
	public static function handle(): void {
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only names which form it is; its nonce is checked next
		if ( ! current_user_can( 'manage_options' ) || ! isset( self::ACTIONS[ $action ] ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( $action );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- it asks for some pages of the site; a host can refuse the call
		}
		set_transient( 'zdz_files_said_' . get_current_user_id(), call_user_func( array( __CLASS__, self::ACTIONS[ $action ] ), wp_unslash( $_POST ) ), 2 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=zdz-core-settings' ) . '#' . self::SECTION );
		exit;
	}

	private static function form( string $action, string $button, string $inside = '', bool $first = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:' . ( '' === $inside ? 'inline-block;margin:0 8px 8px 0' : 'block' ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		echo $inside; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the one field of the list, escaped where it is made
		echo '<button class="button' . ( $first ? ' button-primary' : '' ) . '">' . esc_html( $button ) . '</button></form>';
	}

	private static function lines( string $title, string $text ): void {
		echo '<details style="max-width:900px;margin:0 0 10px"><summary style="cursor:pointer;padding:6px 0"><strong>' . esc_html( $title ) . '</strong></summary>'
			. '<pre style="overflow:auto;padding:10px;border:1px solid #c3c4c7;margin:6px 0"><code style="background:none;padding:0">' . esc_html( $text ) . '</code></pre></details>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$said = get_transient( 'zdz_files_said_' . get_current_user_id() );
		delete_transient( 'zdz_files_said_' . get_current_user_id() );
		$s   = self::state();
		$why = self::why_not();
		echo '<h2 id="' . esc_attr( self::SECTION ) . '" style="margin-top:34px">' . esc_html__( 'Who opens a stored file', 'zorderz' ) . '</h2>';
		if ( is_array( $said ) && isset( $said[0], $said[1] ) ) {
			echo '<div class="notice inline ' . ( $said[1] ? 'notice-success' : 'notice-error' ) . '" role="status"><p>' . nl2br( esc_html( (string) $said[0] ) ) . '</p></div>';
		}
		echo '<p style="max-width:900px">' . esc_html__( 'The apps look who asks before they show a photo, a signed page, or a recording. The web server does not: it gives a stored file to whoever has its exact address. One rule on your server closes that. It sends the address to Zorderz, which gives the file only to the people who may see it.', 'zorderz' ) . '</p>';
		if ( '' !== $why ) {
			echo '<p style="max-width:900px"><strong>' . esc_html__( 'The rule does not apply to this site.', 'zorderz' ) . '</strong> ' . esc_html( $why ) . '</p>';
			return;
		}
		$words = self::in_words( $s );
		echo '<p style="max-width:900px"><strong>' . esc_html( '' !== $words[0] ? $words[0] : __( 'The rule is off as Zorderz comes. Whether it is on here has not been looked at yet.', 'zorderz' ) ) . '</strong>'
			. ( $s['at'] ? ' <span class="description">' . esc_html( sprintf( /* translators: %s: a date and a time */ __( 'Looked at on %s.', 'zorderz' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $s['at'] ) ) ) . '</span>' : '' ) . '</p>';
		if ( self::leads_elsewhere() ) {
			echo '<div class="notice inline notice-error"><p>' . esc_html__( 'The lines in the uploads folder send people to another address than this site\'s: this is a copy of a site, or its address was changed. Take the rule out here and write it again.', 'zorderz' ) . '</p></div>';
		}
		self::form( 'zdz_files_check', __( 'Check the rule', 'zorderz' ), '', true );
		if ( self::reads_htaccess() && self::may_write() ) {
			self::written() ? self::form( 'zdz_files_remove', __( 'Take the rule out', 'zorderz' ) ) : self::form( 'zdz_files_write', __( 'Write the rule on this server', 'zorderz' ) );
		}
		echo '<p class="description" style="max-width:900px">' . esc_html__( 'The check asks for files made for the purpose, as a stranger would, deletes them, and looks through your receipts and published pages for a picture somebody would miss.', 'zorderz' ) . '</p>';
		echo '<ul style="max-width:900px;list-style:disc;margin-left:20px">'
			. '<li>' . esc_html__( 'Before it goes on: press "Check the rule". Every line of the answer has to be good.', 'zorderz' ) . '</li>'
			. '<li>' . esc_html__( 'With it on, these go on for everybody: your logos and icons, the pictures on published pages that visitors may open, receipts with their photos, and every other link you send to a customer.', 'zorderz' ) . '</li>'
			. '<li>' . esc_html__( 'A picture you use elsewhere, in a newsletter or on another website, is missing there unless it stands on the list below.', 'zorderz' ) . '</li>'
			. '<li>' . esc_html__( 'An old link to a photo in a note opens after signing in. New files get eight letters of their own at the end of their names.', 'zorderz' ) . '</li>'
			. '<li>' . esc_html__( 'After it is on, empty the cache of your host and of a CDN in front of the site: they may still hold files that were asked for before. A plugin that keeps copies of pictures in a folder of its own, for a smaller format, keeps them open there.', 'zorderz' ) . '</li>'
			. '<li>' . esc_html__( 'To undo it, take the rule out. Nothing is moved or renamed.', 'zorderz' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Before you switch to another theme, or remove Zorderz, take the rule out. Without Zorderz nobody answers there, and every stored picture of your website is missing.', 'zorderz' ) . '</strong> ' . esc_html__( 'Lines that were written from this page go by themselves when another theme is switched on. A rule in nginx or in your host\'s panel stays until you take it out.', 'zorderz' ) . '</li></ul>';
		self::lines( __( 'Apache and LiteSpeed: the file .htaccess in the uploads folder, at its top', 'zorderz' ), self::apache() );
		self::lines( __( 'nginx: inside the server block of this site', 'zorderz' ), self::nginx() );
		$panel = '';
		foreach ( self::panel() as $field => $value ) {
			$panel .= $field . ":\n    " . $value . "\n";
		}
		self::lines( __( 'A host with a panel of its own, for redirects or web rules', 'zorderz' ), $panel );
		echo '<p class="description" style="max-width:900px">' . esc_html__( 'Always a temporary redirect (302). Never an "internal rewrite": a cache in front of the site could keep one person\'s photo and hand it to everybody. Never a permanent one (301): browsers would keep it after you take the rule out.', 'zorderz' ) . '</p>';
		self::form( 'zdz_files_open', __( 'Save the list', 'zorderz' ), '<p style="max-width:900px;margin-bottom:6px"><label for="zdz-files-open"><strong>' . esc_html__( 'Files that stay open for everybody', 'zorderz' ) . '</strong></label><br><span class="description">' . esc_html__( 'One address a line. Every size of the picture stays open with it.', 'zorderz' ) . '</span><br><textarea id="zdz-files-open" name="open" rows="4" class="large-text code" autocomplete="off">' . esc_textarea( implode( "\n", ZDZ_File_Door::kept_open() ) ) . '</textarea></p>' );
	}
}
