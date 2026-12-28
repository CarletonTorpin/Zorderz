<?php
/**
 * ZRCPT_Photo_Route -- a receipt's photos through the receipt's own link.
 *
 * WHY. A receipt's page shows photos the team stored, and a photo's file address opens the file for whoever has it, for
 * as long as the file is there: also once the receipt has expired or been taken back. (The Camera's earlier files are
 * named by the moment they were taken, photo-<13-digit millisecond time>.jpg, which can even be guessed; a site can
 * refuse those addresses at its host, and then every page that shows such a photo by its address is broken.)
 *
 * WHAT. As a receipt page is sent, each address in it of a routed file becomes /receipt/<token>/?photo=<id>. That
 * request is answered only after the page's own checks (the link resolves, the receipt may be shown) and the file is
 * read from disk, so it works whatever the host refuses. The stored receipt never changes, so an approval stays bound
 * to it. Only an address that stands on its own is touched, never one inside another address, so a receipt's link is
 * never written into another site's address.
 *
 * THE ID is the first 16 hex characters of an HMAC of the file's path inside uploads, keyed to the receipt with the
 * site's salt (ZRCPT_Receipt::photo_key()). It cannot be worked out from a file name: only the receipt's own page, or
 * Review & Approve, hands it out. A photo is answered only when the receipt's own stored page shows it, so a link never
 * reaches a file its page does not already show.
 *
 * And of those only a file that was put on the receipt, while it is still the same file (ZRCPT_Own_Files::may_give()).
 *
 * WHICH FILES. The names the apps store a team's files under (zdz_team_file_name(): zdz-<32 hexadecimal characters>),
 * the Camera's earlier names, and the sizes WordPress makes of both (PATTERN). An administrator can choose every
 * photo of this site's uploads, or none, in the Receipts settings; the filter zrcpt_photo_route_pattern has the last
 * word. While the business's server sends stored files' addresses to the sign-in (ZDZ_File_Rule), every picture and paper of
 * the receipt goes by its link, whatever was chosen; a large photo then has the page's own lighter copy, "?photo=<id>-page".
 *
 * Only helpers live here. ZRCPT_Receipt wires them: receipt_template(), receipt_photo_answer(), review_photo_view().
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Photo_Route {

	/** The query key: /receipt/<token>/?photo=<id>. */
	const QUERY = 'photo';

	/** The team's stored files and their sizes, by their path inside uploads. A host rule should refuse no more than this. */
	const PATTERN = '#^[0-9]{4}/[0-9]{2}/(?:photo-[0-9]{13}|zdz-[0-9a-f]{32})[^/]*\.(?:jpe?g|png|webp|heic)$#i';

	/** Every picture in uploads. */
	const PATTERN_ALL = '#\.(?:jpe?g|png|webp|gif|avif|heic|heif)$#i';

	/** Every picture and every paper in uploads: what goes by the receipt's link while the server closes their own addresses. */
	const PATTERN_STORED = '#\.(?:jpe?g|png|webp|gif|avif|heic|heif|pdf)$#i';

	/** Behind the id: the page's own, lighter copy of the photo. The viewer asks without it. */
	const LIGHT = '-page';

	/** What an administrator may choose (option zrcpt_options, photo_route). */
	const MODES = array( 'camera', 'all', 'off' );

	public static function mode(): string {
		$o = get_option( 'zrcpt_options', array() );
		$m = is_array( $o ) ? (string) ( $o['photo_route'] ?? 'camera' ) : 'camera';
		return in_array( $m, self::MODES, true ) ? $m : 'camera';
	}

	/** The routed-name pattern: the filter's, when it is a working regular expression; else the chosen one. */
	public static function pattern(): string {
		$own = ZRCPT_Own_Files::door_on() ? self::PATTERN_STORED : ( 'all' === self::mode() ? self::PATTERN_ALL : self::PATTERN );
		$p   = apply_filters( 'zrcpt_photo_route_pattern', $own );
		if ( ! is_string( $p ) || '' === $p || false === @preg_match( $p, '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken expression is what is being asked about; it falls back to our own
			return $own;
		}
		return $p;
	}

	/**
	 * Where uploads live and what counts as one of this site's files; null when that cannot be told, or when routing is
	 * off.
	 *   base_path  the uploads folder's path in addresses ('/wp-content/uploads')
	 *   dir        the same folder on disk
	 *   hosts      host => array( path to strip, path to add ). This site's hosts (its home, site and uploads addresses,
	 *              each with and without www., and any from the filter zrcpt_photo_route_hosts, such as the hosting's own
	 *              name for the site) strip and add nothing. The image CDN's host strips its own path, when it has one,
	 *              and adds this site's, which is how the generator made its addresses. No other host is taken for this
	 *              site: on another one, the same path is another file.
	 *   pattern    the routed-name pattern
	 *
	 * $always asks whatever the setting says: a test receipt's photos (ZRCPT_Privacy_View) are routed on every site.
	 */
	public static function env( ?string $cdn_base = null, bool $always = false ): ?array {
		if ( ! $always && 'off' === self::mode() && ! ZRCPT_Own_Files::door_on() ) {
			return null;
		}
		$up   = wp_upload_dir();
		$url  = (string) ( $up['baseurl'] ?? '' );
		$dir  = rtrim( (string) ( $up['basedir'] ?? '' ), '/' );
		$path = '/' . trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '/' === $path || '' === $dir ) {
			return null;
		}
		$home  = (string) home_url( '/' );
		$own   = array( (string) wp_parse_url( $home, PHP_URL_HOST ), (string) wp_parse_url( $url, PHP_URL_HOST ), (string) wp_parse_url( (string) site_url( '/' ), PHP_URL_HOST ) );
		$extra = apply_filters( 'zrcpt_photo_route_hosts', array() );
		$own   = array_merge( $own, array_filter( is_array( $extra ) ? $extra : array(), 'is_string' ) );
		$hosts = array();
		foreach ( $own as $h ) {
			$h = strtolower( trim( $h ) );
			if ( '' === $h || ! preg_match( '/^[a-z0-9.\-]+$/', $h ) ) {
				continue;
			}
			$bare                    = 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
			$hosts[ $bare ]          = array( '', '' );
			$hosts[ 'www.' . $bare ] = array( '', '' );
		}
		$cdns = null === $cdn_base ? array_merge( array( ZRCPT_Receipt::cdn_base_url() ), ZRCPT_Own_Files::cdns_before() ) : array( $cdn_base );
		foreach ( array_filter( array_map( 'trim', $cdns ), 'strlen' ) as $cdn ) {
			$ch = strtolower( (string) wp_parse_url( $cdn, PHP_URL_HOST ) );
			if ( '' !== $ch && ! isset( $hosts[ $ch ] ) ) {
				$hosts[ $ch ] = array( rtrim( (string) wp_parse_url( $cdn, PHP_URL_PATH ), '/' ), rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' ) );
			}
		}
		return array( 'base_path' => $path, 'dir' => $dir, 'hosts' => $hosts, 'pattern' => self::pattern() );
	}

	/**
	 * Finds address-like text that ends in a file under uploads: with a scheme, without one (//host) or from the root,
	 * written with plain slashes or a script's escaped ones (\/), with any query or fragment.
	 *
	 * A candidate starts right after a delimiter (whitespace, a quote, '(', ',', '<', '>', '[', a backtick, or the ';'
	 * that ends an entity quote such as &quot;) and ends right before one (or a backslash, an entity, or the end).
	 * rewrite() and files() then keep only one that stands_alone(). The query and the fragment stop before an entity
	 * quote, so url(&quot;...&quot;) keeps its closing quote.
	 */
	private static function finder( string $base_path ): string {
		$sl   = '(?:\\\\?/)';
		$segs = array();
		foreach ( explode( '/', trim( $base_path, '/' ) ) as $s ) {
			if ( '' !== $s ) {
				$segs[] = preg_quote( $s, '#' );
			}
		}
		$seg   = '[A-Za-z0-9._\~%+\-]+';
		$ent   = '&(?:quot|apos|\#0*3[49]|\#x0*2[27]);';
		$start = '(?<![^\s"\'(,<>\[`;])';
		$tail  = '(?:\?(?:(?!' . $ent . ')[^\s"\'<>()\\\\\#])*)?(?:\#(?:(?!' . $ent . ')[^\s"\'<>()\\\\])*)?';
		$end   = '(?=[\s"\'<>(),\]`\\\\]|&\#?[A-Za-z0-9]+;|$)';
		return '#' . $start
			. '(?:(?:https?:)?' . $sl . $sl . '[A-Za-z0-9.\-]+(?::[0-9]{1,5})?(?:' . $sl . $seg . ')*?)?'
			. $sl . implode( $sl, $segs ) . $sl . $seg . '(?:' . $sl . $seg . ')*'
			. $tail . $end . '#i';
	}

	/**
	 * Does the candidate at $at stand on its own? The text back to the nearest whitespace, '"', '<' or '>' (entities
	 * decoded, escaped slashes undone) must hold no '://', '?' or '#': otherwise the candidate sits inside another
	 * address (a proxy's ?url=, a share link's ?u=, a list in a query, a fragment) and is left alone. A srcset's "1x,"
	 * and CSS's url( pass. A photo missed here only stays as it was.
	 */
	private static function stands_alone( string $html, int $at ): bool {
		$i = $at;
		for ( $n = 0; $i > 0 && $n < 4096; $n++ ) {
			if ( false !== strpos( " \t\n\r\f\"<>", $html[ $i - 1 ] ) ) {
				break;
			}
			$i--;
		}
		if ( $i > 0 && $at - $i >= 4096 ) {
			return false;
		}
		$seg = html_entity_decode( str_replace( '\\/', '/', substr( $html, $i, $at - $i ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return false === strpos( $seg, '://' ) && false === strpos( $seg, '?' ) && false === strpos( $seg, '#' );
	}

	/** The receipt's own address for one photo address ($base?photo=<id>), or '' when it is not routed. */
	public static function route_for( string $url, string $base, ?array $env ): string {
		$hit = $env && '' !== $base ? self::routed( $url, $env ) : null;
		return null === $hit ? '' : self::address( $base, $hit[0] );
	}

	private static function address( string $base, string $id ): string { // $id as routed() made it, with LIGHT where the page takes the lighter copy
		return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . self::QUERY . '=' . $id;
	}

	/**
	 * One address -> the file's path inside uploads ('2026/03/photo-1700000000000.jpg'), or '' when it is not one of this
	 * site's uploads files. Entities and escaped slashes are undone; the query and the fragment are dropped; a %-encoded
	 * name is decoded; '.', '..', an empty piece, a NUL or a backslash refuse it.
	 */
	public static function rel_path( string $url, array $hosts, string $base_path ): string {
		$u = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$u = str_replace( '\\/', '/', $u );
		$u = (string) preg_replace( '/[?#].*$/s', '', $u );
		if ( preg_match( '#^(?:https?:)?//([^/]+)(/.*)$#is', $u, $m ) ) {
			$host = strtolower( (string) preg_replace( '/:[0-9]+$/', '', $m[1] ) );
			if ( ! isset( $hosts[ $host ] ) ) {
				return '';
			}
			$path                = $m[2];
			list( $strip, $add ) = $hosts[ $host ];
			if ( '' !== $strip ) {
				if ( 0 !== strpos( $path, $strip . '/' ) ) {
					return '';
				}
				$path = substr( $path, strlen( $strip ) );
			}
			$path = $add . $path;
		} elseif ( '' !== $u && '/' === $u[0] && ( ! isset( $u[1] ) || '/' !== $u[1] ) ) {
			$path = $u;
		} else {
			return '';
		}
		$pre = rtrim( $base_path, '/' ) . '/';
		if ( 0 !== strpos( $path, $pre ) ) {
			return '';
		}
		$rel = rawurldecode( substr( $path, strlen( $pre ) ) );
		if ( '' === $rel || false !== strpos( $rel, "\0" ) || false !== strpos( $rel, '\\' ) ) {
			return '';
		}
		foreach ( explode( '/', $rel ) as $s ) {
			if ( '' === $s || '.' === $s || '..' === $s ) {
				return '';
			}
		}
		return $rel;
	}

	/** The id of a file inside uploads under one receipt's key (what ?photo= carries). '' without a key. */
	public static function id_for( string $rel, string $key ): string {
		return '' === $key ? '' : substr( hash_hmac( 'sha256', $rel, $key ), 0, 16 );
	}

	/** The file on disk for a path inside uploads, only when it is a readable file really inside uploads. */
	public static function disk_path( string $rel, string $dir ): string {
		if ( '' === $rel || '' === $dir ) {
			return '';
		}
		$root = realpath( $dir );
		$real = realpath( $dir . '/' . $rel );
		if ( false === $root || false === $real || 0 !== strpos( $real, rtrim( $root, '/' ) . '/' ) ) {
			return '';
		}
		return is_file( $real ) && is_readable( $real ) ? $real : '';
	}

	/** A routed file's id and place on disk for one address, or null. */
	private static function routed( string $lit, array $env ): ?array {
		$rel = self::rel_path( $lit, $env['hosts'], $env['base_path'] );
		if ( '' === $rel || ! preg_match( $env['pattern'], $rel ) ) {
			return null;
		}
		$id  = self::id_for( $rel, (string) ( $env['key'] ?? '' ) );
		$abs = '' === $id ? '' : self::disk_path( $rel, $env['dir'] );
		if ( '' === $abs || ( isset( $env['may'] ) && ! call_user_func( $env['may'], $rel ) ) ) {
			return null;
		}
		return array( $id . ( empty( $env['light'] ) || 'pdf' === strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) ) ? '' : self::LIGHT ), $abs, $rel );
	}

	/**
	 * The page with each routed address replaced by $base?photo=<id>. Returns array( html, map ): map is each new address
	 * => the address it replaced, as an attribute gives it back, so Review & Approve can still name a photo by its stored
	 * address when it removes or reorders it. A script's escaped spelling (\/) stays escaped. A file that is not on disk
	 * is left as it was.
	 */
	public static function rewrite( string $html, string $base, ?array $env ): array {
		if ( '' === $html || '' === $base || ! $env ) {
			return array( $html, array() );
		}
		$map = array();
		$out = preg_replace_callback( self::finder( $env['base_path'] ), static function ( $m ) use ( $html, $base, $env, &$map ) {
			$lit = $m[0][0];
			$hit = self::stands_alone( $html, (int) $m[0][1] ) ? self::routed( $lit, $env ) : null;
			if ( null === $hit ) {
				return $lit;
			}
			$to         = self::address( $base, $hit[0] );
			$map[ $to ] = html_entity_decode( str_replace( '\\/', '/', $lit ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return false !== strpos( $lit, '\\/' ) ? str_replace( '/', '\\/', $to ) : $to;
		}, $html, -1, $count, PREG_OFFSET_CAPTURE );
		return array( is_string( $out ) ? $out : $html, $map );
	}

	/** The routed files a receipt's stored page shows: id => the file on disk (or, with $rel, its path inside uploads). */
	public static function files( string $html, ?array $env, bool $rel = false ): array {
		$out = array();
		if ( '' === $html || ! $env || ! preg_match_all( self::finder( $env['base_path'] ), $html, $mm, PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $mm[0] as $one ) {
			$hit = self::stands_alone( $html, (int) $one[1] ) ? self::routed( (string) $one[0], $env ) : null;
			if ( null !== $hit ) {
				$out[ substr( $hit[0], 0, 16 ) ] = $hit[ $rel ? 2 : 1 ];
			}
		}
		return $out;
	}

	/** A picture's Content-Type from its name. */
	public static function type_of( string $abs ): string {
		$map = array(
			'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
			'gif' => 'image/gif', 'heic' => 'image/heic', 'heif' => 'image/heif', 'avif' => 'image/avif', 'pdf' => 'application/pdf',
		);
		return $map[ strtolower( (string) pathinfo( $abs, PATHINFO_EXTENSION ) ) ] ?? 'application/octet-stream';
	}

	/**
	 * Send one file as the answer and exit: its type and length, kept a day (or $keep seconds) by the browser only
	 * (private), never sniffed, never indexed, under a plain name (the stored name is not shown). HEAD gets the headers only.
	 */
	public static function send( string $abs, bool $head = false, int $keep = 86400 ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			foreach ( array( 'Expires', 'Pragma', 'Last-Modified', 'Set-Cookie' ) as $h ) {
				header_remove( $h );
			}
		}
		$ext = strtolower( (string) pathinfo( $abs, PATHINFO_EXTENSION ) );
		status_header( 200 );
		header( 'Content-Type: ' . self::type_of( $abs ), true );
		header( 'Content-Length: ' . (string) filesize( $abs ), true );
		header( 'Cache-Control: private, max-age=' . $keep, true );
		header( 'X-Content-Type-Options: nosniff', true );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Referrer-Policy: no-referrer', true );
		header( 'Content-Disposition: inline; filename="photo.' . ( preg_match( '/^[a-z0-9]{1,5}$/', $ext ) ? $ext : 'jpg' ) . '"', true );
		if ( ! $head ) {
			readfile( $abs );
		}
		exit;
	}
}
