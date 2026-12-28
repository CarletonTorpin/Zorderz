<?php
/**
 * ZANA_Company_Facts — the business's own facts the chat may state, kept on one admin screen.
 *
 * A fact is { id (a slug), category, label, value, tier_limit, sort_order }. The chat's instructions get the facts the
 * asker's level may see (filter_by_tier() BEFORE the block is built: a fact above someone's level is never even
 * named in their instructions), cached per level and version: every save, delete or reorder bumps the version, so a
 * stale block is never served. The business types its facts on Zorderz → Chat, or imports a CSV there (ZANA_Facts_File).
 *
 *   categories   business | people | products | conventions | do_not
 *   tier_limit   all | operator+ | admin; one that is none of these is never saved, and a stored one that is not is the
 *                admin level's alone
 *
 * Admin REST (manage_options): GET / POST {ns}/analytics/facts, DELETE {ns}/analytics/facts/<id>, POST
 * {ns}/analytics/facts/order, GET {ns}/analytics/facts/csv, POST {ns}/analytics/facts/csv. Every change is written to
 * the admin action log when the theme has one.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Company_Facts {

	const CACHE_PREFIX   = 'zana_facts_block_';
	const CACHE_TTL      = 900;
	const VERSION_OPTION = 'zana_facts_version';
	const CATEGORIES     = array( 'business', 'people', 'products', 'conventions', 'do_not' );
	const TIER_LIMITS    = array( 'all', 'operator+', 'admin' );
	const VALUE_MAX      = 4000;   // characters of one fact
	const IMPORT_MAX     = 500;    // rows one import reads; a longer file is said to be one

	/** Tests hand in the facts (array of rows). */
	public static $rows = null;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zana_company_facts';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id VARCHAR(64) NOT NULL,
			category VARCHAR(20) NOT NULL DEFAULT 'business',
			label VARCHAR(200) NOT NULL DEFAULT '',
			value TEXT NOT NULL,
			tier_limit VARCHAR(16) NOT NULL DEFAULT 'all',
			sort_order INT(11) NOT NULL DEFAULT 100,
			updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_by BIGINT(20) UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY category (category)
		) " . $wpdb->get_charset_collate() . ';' );
	}

	/** Every fact, in display order. */
	public static function get_all(): array {
		if ( is_array( self::$rows ) ) {
			return self::$rows;
		}
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id, category, label, value, tier_limit, sort_order, updated_at, updated_by FROM ' . self::table() . " ORDER BY FIELD(category, 'business','people','products','conventions','do_not'), sort_order ASC, id ASC", ARRAY_A );   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	public static function get( string $id ): ?array {
		foreach ( self::get_all() as $f ) {
			if ( (string) $f['id'] === $id ) {
				return $f;
			}
		}
		return null;
	}

	/** A fact cleaned: slug id, known category and level, plain label, text value. Pure. */
	public static function sanitize( array $f ): array {
		return array(
			'id'         => substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $f['id'] ?? '' ) ) ), 0, 64 ),
			'category'   => in_array( $f['category'] ?? '', self::CATEGORIES, true ) ? (string) $f['category'] : 'business',
			'label'      => mb_substr( trim( wp_strip_all_tags( (string) ( $f['label'] ?? '' ) ) ), 0, 200 ),
			'value'      => mb_substr( trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', wp_strip_all_tags( (string) ( $f['value'] ?? '' ) ) ) ), 0, self::VALUE_MAX ),
			'tier_limit' => self::normalize_tier_limit( (string) ( $f['tier_limit'] ?? 'all' ) ),
			'sort_order' => (int) ( $f['sort_order'] ?? 100 ),
		);
	}

	private static function normalize_tier_limit( string $t ): string {
		return in_array( $t, self::TIER_LIMITS, true ) ? $t : 'all';
	}

	/** '' when the category and the level are ones there are (an empty one takes Core's), else why not. Pure. */
	private static function known( array $f ): string {
		$c = trim( (string) ( $f['category'] ?? '' ) );
		$t = trim( (string) ( $f['tier_limit'] ?? '' ) );
		if ( '' !== $c && ! in_array( $c, self::CATEGORIES, true ) ) {
			/* translators: %s: the categories there are */
			return sprintf( __( 'The category must be one of: %s.', 'zorderz' ), implode( ', ', self::CATEGORIES ) );
		}
		if ( '' !== $t && ! in_array( $t, self::TIER_LIMITS, true ) ) {
			/* translators: %s: the levels there are */
			return sprintf( __( 'Who sees it must be one of: %s.', 'zorderz' ), implode( ', ', self::TIER_LIMITS ) );
		}
		return '';
	}

	/** '' when the fact may be saved, else why not. Pure. */
	public static function validate( array $f ): string {
		if ( '' === $f['id'] ) {
			return __( 'A fact needs an id (letters, digits, - and _).', 'zorderz' );
		}
		if ( '' === $f['label'] || '' === $f['value'] ) {
			return __( 'A fact needs a label and a value.', 'zorderz' );
		}
		return '';
	}

	/** Create or update one fact. { success, fact? , error? } */
	public static function save( array $fact ): array {
		global $wpdb;
		$err = self::known( $fact );
		$f   = self::sanitize( $fact );
		$err = '' !== $err ? $err : self::validate( $f );
		if ( '' !== $err ) {
			return array( 'success' => false, 'error' => $err );
		}
		$before = self::get( $f['id'] );
		$data   = $f + array( 'updated_at' => current_time( 'mysql' ), 'updated_by' => (int) get_current_user_id() );
		$fmt    = array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d' );
		if ( $before ) {
			$wpdb->update( self::table(), $data, array( 'id' => $f['id'] ), $fmt, array( '%s' ) );
		} else {
			$wpdb->insert( self::table(), $data, $fmt );
		}
		self::log( $before ? 'fact_updated' : 'fact_created', $f['id'] );
		self::bump_version();
		return array( 'success' => true, 'fact' => self::get( $f['id'] ) );
	}

	public static function delete( string $id ): bool {
		global $wpdb;
		if ( ! self::get( $id ) ) {
			return false;
		}
		$ok = (bool) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%s' ) );
		if ( $ok ) {
			self::log( 'fact_deleted', $id );
			self::bump_version();
		}
		return $ok;
	}

	/** Reorder by ids in the wanted order (steps of 10, so a later fact can slot between). */
	public static function reorder( array $ids ): int {
		global $wpdb;
		$n     = 0;
		$order = 10;
		foreach ( $ids as $id ) {
			$id = (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $id ) );
			if ( '' !== $id && $wpdb->update( self::table(), array( 'sort_order' => $order ), array( 'id' => $id ), array( '%d' ), array( '%s' ) ) ) {
				$n++;
			}
			$order += 10;
		}
		if ( $n ) {
			self::log( 'facts_reordered', (string) $n );
			self::bump_version();
		}
		return $n;
	}

	public static function bump_version(): void {
		update_option( self::VERSION_OPTION, (int) get_option( self::VERSION_OPTION, 0 ) + 1, false );
	}

	/** The facts the asker's level may see. tier: admin | operator | staff | viewer (the registry's ladder). Pure. */
	public static function filter_by_tier( array $facts, string $tier ): array {
		$rank = array( 'viewer' => 0, 'staff' => 1, 'operator' => 2, 'admin' => 3 );
		$have = $rank[ $tier ] ?? 0;
		return array_values( array_filter( $facts, function ( $f ) use ( $have ) {
			return $have >= ( array( 'all' => 0, 'operator+' => 2, 'admin' => 3 )[ (string) ( $f['tier_limit'] ?? 'all' ) ] ?? 3 );   // a level nobody knows is the highest
		} ) );
	}

	/** The instructions block for a level ('' when there are no facts it may see), of these categories only when some are named. Cached per level and version. */
	public static function block( string $tier, array $only = array() ): string {
		$key = self::CACHE_PREFIX . $tier . ( $only ? '_' . implode( '_', $only ) : '' ) . '_v' . (int) get_option( self::VERSION_OPTION, 0 );
		if ( ! is_array( self::$rows ) && function_exists( 'get_transient' ) ) {
			$hit = get_transient( $key );
			if ( is_string( $hit ) ) {
				return $hit;
			}
		}
		$facts = self::filter_by_tier( self::get_all(), $tier );
		$facts = $only ? array_values( array_filter( $facts, function ( $f ) use ( $only ) { return in_array( $f['category'] ?? '', $only, true ); } ) ) : $facts;
		$out   = '';
		if ( $facts ) {
			$names = array( 'business' => 'The business', 'people' => 'People', 'products' => 'Products and services', 'conventions' => 'How things are done', 'do_not' => 'Never do' );
			$cat   = '';
			$out   = "THE BUSINESS'S OWN FACTS (written by the business; state them as given, and never contradict them):\n";
			foreach ( $facts as $f ) {
				if ( $f['category'] !== $cat ) {
					$cat  = (string) $f['category'];
					$out .= '── ' . ( $names[ $cat ] ?? $cat ) . " ──\n";
				}
				$out .= '• ' . $f['label'] . ': ' . preg_replace( '/\s*\n\s*/', ' ', (string) $f['value'] ) . "\n";
			}
		}
		if ( ! is_array( self::$rows ) && function_exists( 'set_transient' ) ) {
			set_transient( $key, $out, self::CACHE_TTL );
		}
		return $out;
	}

	/** CSV of every fact (a formula-looking cell is quoted as text). */
	public static function export_csv(): string {
		$out = "id,category,label,value,tier_limit,sort_order\n";
		foreach ( self::get_all() as $f ) {
			$out .= ZDZ_Csv::line( array( $f['id'], $f['category'], $f['label'], $f['value'], $f['tier_limit'], $f['sort_order'] ), "\n" );
		}
		return $out;
	}

	/**
	 * Import a CSV: a header with the export's columns, in any order (sort_order may be left out), then one fact a row;
	 * adds, or replaces by id. Read as CSV is written, so a quoted value may hold line breaks, commas and quotes. Every
	 * row that is not taken is named with its number, its id and why; none is guessed at, and none is widened to more
	 * people than it says.
	 *
	 * @return array{saved:int,errors:string[]}
	 */
	public static function import_csv( string $csv ): array {
		$csv = 0 === strpos( $csv, "\xEF\xBB\xBF" ) ? substr( $csv, 3 ) : $csv;   // a spreadsheet's byte-order mark
		if ( '' === trim( $csv ) ) {
			return array( 'saved' => 0, 'errors' => array( __( 'The file is empty.', 'zorderz' ) ) );
		}
		if ( false === strpos( $csv, "\n" ) ) {
			$csv = str_replace( "\r", "\n", $csv );   // some spreadsheets end a line with a carriage return alone
		}
		$fh = fopen( 'php://temp', 'r+' );   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- memory, not a file: fgetcsv() needs a stream
		fwrite( $fh, $csv );                 // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the same stream
		rewind( $fh );
		$head = array_map( function ( $c ) { return strtolower( trim( (string) $c ) ); }, (array) fgetcsv( $fh, 0, ',', '"', '' ) );
		foreach ( array( 'id', 'category', 'label', 'value', 'tier_limit' ) as $need ) {
			if ( 1 !== count( array_keys( $head, $need, true ) ) ) {
				fclose( $fh );   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the same stream
				/* translators: %s: a column's name */
				return array( 'saved' => 0, 'errors' => array( sprintf( __( 'The first line must name each column once: id, category, label, value, tier_limit, sort_order. Look at: %s.', 'zorderz' ), $need ) ) );
			}
		}
		$saved = 0;
		$errs  = array();
		$no    = 1;
		$read  = 0;
		while ( false !== ( $row = fgetcsv( $fh, 0, ',', '"', '' ) ) ) {
			$no++;
			if ( array( null ) === $row || '' === trim( implode( '', $row ) ) ) {
				continue;
			}
			if ( ++$read > self::IMPORT_MAX ) {
				/* translators: 1: rows read, 2: a row number */
				$errs[] = sprintf( __( 'Only the first %1$d rows were read. Import the rest, from row %2$d on, as another file.', 'zorderz' ), self::IMPORT_MAX, $no );
				break;
			}
			$row  = array_map( function ( $x ) { return ZDZ_Csv::read( (string) $x ); }, $row );
			$fact = count( $row ) === count( $head ) ? array_combine( $head, $row ) : array();
			$why  = self::row_refusal( $row, $head, $fact );
			if ( '' === $why ) {
				$r   = self::save( array_map( 'trim', $fact ) );
				$why = empty( $r['success'] ) ? (string) $r['error'] : '';
			}
			if ( '' === $why ) {
				$saved++;
				continue;
			}
			$id = mb_substr( trim( (string) ( $fact['id'] ?? $row[0] ) ), 0, 64 );
			if ( '' === $id ) {
				/* translators: 1: row number, 2: why it was not imported */
				$errs[] = sprintf( __( 'Row %1$d: %2$s', 'zorderz' ), $no, $why );
			} else {
				/* translators: 1: row number, 2: the fact's id, 3: why it was not imported */
				$errs[] = sprintf( __( 'Row %1$d (%2$s): %3$s', 'zorderz' ), $no, $id, $why );
			}
		}
		fclose( $fh );   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the same stream
		return array( 'saved' => $saved, 'errors' => $errs );
	}

	/** Why a row of an import is not one fact, '' when it may be. Pure. */
	private static function row_refusal( array $row, array $head, array $fact ): string {
		if ( ! $fact ) {
			/* translators: 1: columns found, 2: columns expected */
			return sprintf( __( 'it has %1$d columns, and the first line has %2$d. A value with a comma or a line break needs quotes around it.', 'zorderz' ), count( $row ), count( $head ) );
		}
		if ( '' === trim( $fact['category'] ) || '' === trim( $fact['tier_limit'] ) ) {
			return __( 'it needs a category and who sees it.', 'zorderz' );
		}
		if ( mb_strlen( trim( $fact['value'] ) ) > self::VALUE_MAX ) {
			/* translators: %d: characters */
			return sprintf( __( 'its value is longer than %d characters.', 'zorderz' ), self::VALUE_MAX );
		}
		return '';
	}

	private static function log( string $what, string $id ): void {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( (int) get_current_user_id(), $what, $id, ZANA_APP_ID );
		}
	}
}
