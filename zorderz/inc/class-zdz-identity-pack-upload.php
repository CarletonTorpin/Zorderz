<?php
/**
 * ZDZ_Identity_Pack_Upload: an Identity Pack from a person's computer, for a business that cannot reach the server's
 * files. It takes one .zip or the single files, writes them into wp-content/zorderz-identity/, and stops there: nothing is
 * applied. The page then shows the same preview, asks for the same word, and keeps the same way back as for a pack that
 * was put on the server by hand.
 *
 * A pack may hold prices, costs, and pay rules, so an uploaded one lies in a folder whose name ends in random letters, with
 * a rule for the web server to refuse it, and the page offers to remove its files once it is applied.
 *
 *   take( $files ): [ slug, messages ]   $files as PHP gives an upload field "pack[]"
 *   read( $files ): [ name => content, ... ] and what was left out, without writing anything
 *   remove( $slug ): bool                only a pack that came this way
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Identity_Pack_Upload {

	const MAX_FILE  = 2 * 1024 * 1024;   // one file, unpacked
	const MAX_ALL   = 10 * 1024 * 1024;  // all of them, unpacked
	const MAX_FILES = 60;                // entries looked at

	/** In the folder of a pack that came this way: only such a pack can be removed on the page. */
	const MARK = '.from-the-page';

	/** Where uploaded packs lie. */
	public static function root(): string {
		return WP_CONTENT_DIR . '/zorderz-identity';
	}

	/**
	 * @param array    $files The upload field.
	 * @param callable $came  callable( string $path ): bool, did PHP receive this file with the form?
	 * @return array{0:string,1:string[]} The new pack's slug ('' when nothing was kept) and what to tell the person.
	 */
	public static function take( array $files, $came = 'is_uploaded_file' ): array {
		list( $kept, $said, $name ) = self::read( $files, $came );
		if ( ! $kept ) {
			return array( '', $said ? $said : array( __( 'Choose the pack first: one .zip file, or its .yml or .json files.', 'zorderz' ) ) );
		}
		$there = self::same_as( $kept );
		if ( '' !== $there ) {
			array_unshift( $said, __( 'This pack is on the site already, with the same files. Nothing was added. Look at the changes below.', 'zorderz' ) );
			return array( $there, $said );
		}
		$slug = substr( sanitize_key( str_replace( array( ' ', '.' ), '-', '' !== $name ? $name : self::name_in( $kept ) ) ), 0, 40 );
		$slug = ( '' === $slug ? 'pack' : $slug ) . '-' . strtolower( wp_generate_password( 12, false ) );
		$dir  = self::root() . '/' . $slug;
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			return array( '', array( __( 'The files could not be saved: this server does not let the site write into wp-content. Ask your host, or put the pack on the server by hand.', 'zorderz' ) ) );
		}
		self::fence( self::root() );
		$ok = false !== file_put_contents( $dir . '/' . self::MARK, gmdate( 'Y-m-d H:i:s' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a folder this class just made
		foreach ( $kept as $file => $content ) {
			$ok = $ok && strlen( $content ) === file_put_contents( $dir . '/' . $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- as above; $file is one of the fixed names read() lets through
		}
		if ( ! $ok ) {
			self::remove( $slug );
			return array( '', array( __( 'The files could not be saved: the disk may be full. Nothing was kept.', 'zorderz' ) ) );
		}
		/* translators: %s: the names of the files */
		array_unshift( $said, sprintf( __( 'The pack is on the site: %s. Nothing is applied yet. Look at the changes below first.', 'zorderz' ), implode( ', ', array_keys( $kept ) ) ) );
		return array( $slug, $said );
	}

	/**
	 * The pack's files out of an upload, by name. Folders inside a .zip do not matter; a file with a name no pack has is
	 * left out and named, and so is one that is too large or not text.
	 *
	 * @return array{0:array<string,string>,1:string[],2:string} files, what to tell the person, a name for the pack
	 */
	public static function read( array $files, $came = 'is_uploaded_file' ): array {
		$kept = array();
		$said = array();
		$name = '';
		$all  = 0;
		$add  = static function ( string $path, callable $content, int $size ) use ( &$kept, &$said, &$all ) {
			$file = strtolower( basename( str_replace( '\\', '/', $path ) ) );
			if ( '' === $file || '.' === $file[0] || false !== strpos( str_replace( '\\', '/', $path ), '__MACOSX/' ) ) {
				return; // what a computer adds by itself
			}
			$stem = pathinfo( $file, PATHINFO_FILENAME );
			if ( ! preg_match( '/^[a-z\-]+\.(?:ya?ml|json)$/', $file ) || ! ( 'pack' === $stem || in_array( $stem, ZDZ_Identity_Pack::KNOWN, true ) ) ) {
				/* translators: %s: a file's name */
				$said[] = sprintf( __( '%s was left out: a pack has no file of that name.', 'zorderz' ), $file );
				return;
			}
			if ( isset( $kept[ $file ] ) ) {
				/* translators: %s: a file's name */
				$said[] = sprintf( __( '%s is there twice. The first one was taken.', 'zorderz' ), $file );
				return;
			}
			if ( $size > self::MAX_FILE || $all + $size > self::MAX_ALL ) {
				/* translators: %s: a file's name */
				$said[] = sprintf( __( '%s was left out: it is too large.', 'zorderz' ), $file );
				return;
			}
			$raw = (string) $content();
			if ( strlen( $raw ) > self::MAX_FILE || '' === trim( $raw ) || false !== strpos( $raw, "\0" ) ) {
				/* translators: %s: a file's name */
				$said[] = sprintf( __( '%s was left out: it is empty or not text.', 'zorderz' ), $file );
				return;
			}
			$all          += strlen( $raw );
			$kept[ $file ] = $raw;
		};

		foreach ( array_values( (array) ( $files['name'] ?? array() ) ) as $i => $n ) {
			$n    = (string) $n;
			$tmp  = (string) ( array_values( (array) ( $files['tmp_name'] ?? array() ) )[ $i ] ?? '' );
			$err  = (int) ( array_values( (array) ( $files['error'] ?? array() ) )[ $i ] ?? UPLOAD_ERR_NO_FILE );
			$size = (int) ( array_values( (array) ( $files['size'] ?? array() ) )[ $i ] ?? 0 );
			if ( UPLOAD_ERR_NO_FILE === $err || $i >= self::MAX_FILES ) {
				continue;
			}
			if ( UPLOAD_ERR_OK !== $err || ! $came( $tmp ) ) {
				/* translators: %s: a file's name */
				$said[] = sprintf( __( '%s did not arrive whole. It may be larger than this server takes.', 'zorderz' ), sanitize_file_name( $n ) );
				continue;
			}
			if ( ! preg_match( '/\.zip$/i', $n ) ) {
				$add( $n, static function () use ( $tmp ) { return file_get_contents( $tmp ); }, $size );
				continue;
			}
			$name = '' === $name ? preg_replace( '/\.zip$/i', '', $n ) : $name;
			if ( ! class_exists( 'ZipArchive' ) ) {
				$said[] = __( 'This server cannot open .zip files. Choose the pack\'s files one by one instead: you can select several at once.', 'zorderz' );
				continue;
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $tmp ) ) {
				/* translators: %s: a file's name */
				$said[] = sprintf( __( '%s could not be opened.', 'zorderz' ), sanitize_file_name( $n ) );
				continue;
			}
			for ( $z = 0; $z < min( $zip->numFiles, self::MAX_FILES ); $z++ ) {
				$st = $zip->statIndex( $z );
				if ( ! is_array( $st ) || '/' === substr( (string) $st['name'], -1 ) ) {
					continue;
				}
				// never more than the limit is unpacked, whatever size the archive claims
				$add( (string) $st['name'], static function () use ( $zip, $z ) { return $zip->getFromIndex( $z, self::MAX_FILE + 1 ); }, (int) $st['size'] );
			}
			$zip->close();
		}
		return array( $kept, array_values( array_unique( $said ) ), (string) $name );
	}

	/** The name a pack gives itself ("slug:" in pack.yml), for single files, which have no name together. '' when none. */
	private static function name_in( array $kept ): string {
		foreach ( array( 'pack.yml', 'pack.yaml' ) as $file ) {
			if ( preg_match( '/^slug:\s*["\']?([A-Za-z0-9_\-]+)/m', $kept[ $file ] ?? '', $m ) ) {
				return $m[1];
			}
		}
		$meta = json_decode( $kept['pack.json'] ?? '', true );
		return is_array( $meta ) && is_string( $meta['slug'] ?? null ) ? $meta['slug'] : '';
	}

	/** An uploaded pack that holds exactly these files (somebody pressed twice, or loaded the page again): its slug, or ''. */
	private static function same_as( array $kept ): string {
		foreach ( (array) glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$slug = basename( (string) $dir );
			if ( ! self::came_from_page( $slug ) || count( (array) glob( $dir . '/*.*' ) ) !== count( $kept ) ) {
				continue;
			}
			foreach ( $kept as $file => $content ) {
				if ( ! is_file( $dir . '/' . $file ) || md5_file( $dir . '/' . $file ) !== md5( $content ) ) {
					continue 2;
				}
			}
			return $slug;
		}
		return '';
	}

	/** When an uploaded pack was added (a timestamp); 0 for a pack that came another way. */
	public static function added_at( string $slug ): int {
		return self::came_from_page( $slug ) ? (int) strtotime( trim( (string) file_get_contents( self::root() . '/' . $slug . '/' . self::MARK ) ) . ' UTC' ) : 0;
	}

	/** Did this pack come from the page (and may the page take it away again)? */
	public static function came_from_page( string $slug ): bool {
		return '' !== $slug && sanitize_key( $slug ) === $slug && is_file( self::root() . '/' . $slug . '/' . self::MARK );
	}

	/** Take an uploaded pack's files away. What was applied stays, and so does the way back. */
	public static function remove( string $slug ): bool {
		if ( ! self::came_from_page( $slug ) ) {
			return false;
		}
		$dir = self::root() . '/' . $slug;
		foreach ( array_merge( (array) glob( $dir . '/*.*' ), array( $dir . '/' . self::MARK ) ) as $f ) {
			if ( is_file( $f ) ) {
				wp_delete_file( $f );
			}
		}
		return ! is_dir( $dir ) || rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty folder this class made
	}

	/** Files a web server is asked not to hand out, and an empty page for one that lists folders. */
	private static function fence( string $root ): void {
		if ( ! file_exists( $root . '/.htaccess' ) ) {
			file_put_contents( $root . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- fixed name, fixed words
		}
		if ( ! file_exists( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Nothing to see here.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- as above
		}
	}
}
