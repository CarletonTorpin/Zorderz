<?php
/**
 * ZCC_Invoice_Copy_Bridge: the invoice copy, read by another app.
 *
 * Another app never reads Commission's table itself: a later change to it would quietly break that app. It asks here for
 * whole copies by their ids, and for the invoices that may belong to an estimate or to a salesperson's code.
 *
 * PHP ONLY, ON PURPOSE. A whole copy holds a customer's name, address and lines, and who may see one is the asking app's
 * rule, which needs the copy to decide. So this is no capability: no verb, hook, route or output, nothing logged, nothing
 * the chat or a Privacy View account can reach. It takes no user. The code that calls it has already decided who it is
 * reading for and applies its own rule to every row before anything leaves.
 *
 *   copies( ids )                             invoice id => the billing system's object as stored (codes sealed) with _vis
 *                                               (vis_state) and _stored (when, unix). One that is there but cannot be
 *                                               decoded is array( '_bad' => true ), never "no copy"; one the copy does not
 *                                               hold is left out.
 *   estimate_candidates( estimate_ids, since ) the invoices, issued on or after $since or still owed, that may come from
 *                                               one of these estimates
 *   code_candidates( code, since = '' )       the invoices whose lines or notes may name this salesperson code; $since ''
 *                                               is every date
 *   reset()                                   forget what this request learned about the tables
 *
 * The two searches answer a FLAT list of ids (strings) that may hold more than was asked for, never less: the caller
 * confirms each one by reading it. null is a read that failed (or a $since that is no day), never "none". array() is
 * nothing to give: nothing asked, nothing found, the copy switched off, or not on this site. Whether the copy is trusted is
 * not asked: what it holds is true as of _stored, and ZCC_Invoice_Copy says how current it is.
 *
 * A caller finds it by the contract it was written for:
 *   class_exists( 'ZCC_Invoice_Copy_Bridge' ) && in_array( 1, (array) ZCC_Invoice_Copy_Bridge::VERSIONS, true )
 * Version 1 is the three reads above and what they mean. Another meaning is another version, with methods of its own,
 * listed beside 1; 1 keeps answering as it does today.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZCC_Invoice_Copy_Bridge {

	const VERSION  = 1;
	/** Every contract version this class answers. */
	const VERSIONS = array( 1 );

	/** Copies read whole in one statement: one can be large. */
	const CHUNK = 50;
	/** How many characters after the provenance label a code is looked for. */
	const LABEL_WINDOW = 24;
	/** The key an invoice names its estimate by, as the stored JSON writes it. */
	const ESTIMATE_KEY = '"estimateid":';

	/** What this request learned: table => is it here. Never a failure. */
	private static $tables = array();

	public static function reset(): void {
		self::$tables = array();
	}

	/* ─────────────────────────── the three reads ─────────────────────────── */

	public static function copies( array $ids ): ?array {
		$ids = self::ids( $ids );
		$t   = self::copy_table();
		if ( ! $ids || ! $t ) {
			return null === $t && $ids ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $part ) {
			$rows = self::rows( "SELECT invoice_id, vis_state, doc_json, stored_at FROM {$t} WHERE invoice_id IN ( " . implode( ', ', $part ) . ' )' );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$inv = json_decode( (string) $r['doc_json'], true );
				$out[ (string) $r['invoice_id'] ] = is_array( $inv )
					? array( '_vis' => (int) $r['vis_state'], '_stored' => (int) $r['stored_at'] ) + $inv
					: array( '_bad' => true );
			}
		}
		return $out;
	}

	/**
	 * The estimate id is read as text, after the first and the second time its key appears, and never with the database's own
	 * JSON functions: one copy they cannot parse would fail the whole list. A key inside a text is escaped, so it cannot
	 * match. A copy that holds the key more than twice is read whole and counts only when its own key names one.
	 */
	public static function estimate_candidates( array $estimate_ids, string $since ): ?array {
		global $wpdb;
		$want = array_fill_keys( self::ids( $estimate_ids ), true );
		if ( ! $want ) {
			return array();
		}
		if ( ! self::is_day( $since ) ) {
			return null;
		}
		$t   = self::copy_table();
		$win = self::window( $since );
		if ( null === $t || null === $win ) {
			return null;
		}
		if ( ! $t || ! $win ) {
			return array();
		}
		$key  = self::ESTIMATE_KEY;
		$n    = strlen( $key );
		$cols = $wpdb->prepare(
			"invoice_id, SUBSTRING( doc_json, LOCATE( %s, doc_json ) + %d, 24 ) AS first_id, SUBSTRING( doc_json, LOCATE( %s, doc_json, LOCATE( %s, doc_json ) + %d ) + %d, 24 ) AS second_id, ( LENGTH( doc_json ) - LENGTH( REPLACE( doc_json, %s, '' ) ) ) / %d AS key_count",
			$key, $n, $key, $key, $n, $n, $key, $n
		);
		$rows = self::rows( "SELECT {$cols} FROM {$t} WHERE vis_state <> 1 AND " . $wpdb->prepare( 'LOCATE( %s, doc_json ) > 0', $key ) . " AND {$win}" );
		if ( null === $rows ) {
			return null;
		}
		$hit  = array();
		$many = array();
		foreach ( $rows as $r ) {
			if ( (int) $r['key_count'] > 2 ) {
				$many[] = (string) $r['invoice_id'];
				continue;
			}
			foreach ( array( $r['first_id'], (int) $r['key_count'] > 1 ? $r['second_id'] : '' ) as $s ) {
				if ( preg_match( '/^\s*"?([1-9]\d{0,17})(?!\d)/', (string) $s, $m ) && isset( $want[ $m[1] ] ) ) {
					$hit[] = (string) $r['invoice_id'];
					break;
				}
			}
		}
		$whole = self::copies( $many );
		if ( null === $whole ) {
			return null;
		}
		foreach ( $whole as $id => $inv ) {
			$own = $inv['estimateid'] ?? '';
			if ( is_scalar( $own ) && isset( $want[ (string) $own ] ) ) {
				$hit[] = (string) $id;
			}
		}
		return $hit;
	}

	public static function code_candidates( string $code, string $since = '' ): ?array {
		if ( ! preg_match( '/^[A-Z]{2,4}$/D', $code ) ) {
			return array();   // not a code anything is ever signed with
		}
		if ( '' !== $since && ! self::is_day( $since ) ) {
			return null;
		}
		$t   = self::copy_table();
		$win = '' === $since ? '1 = 1' : self::window( $since );
		if ( null === $t || null === $win ) {
			return null;
		}
		if ( ! $t ) {
			return array();
		}
		// Without the ledger there is no window to narrow by: every date is searched, which only makes the list longer.
		$rows = self::rows( "SELECT invoice_id FROM {$t} WHERE vis_state <> 1 AND " . self::names_code( $code ) . ' AND ' . ( $win ? $win : '1 = 1' ) );
		return null === $rows ? null : array_map( 'strval', array_column( $rows, 'invoice_id' ) );
	}

	/* ─────────────────────────── for a reader that keeps every invoice in step elsewhere ─────────────────────────── */

	/** Where the copy stands: yes | loading (its first read through the history has not finished) | absent (switched off, another business's, or not here) | failed (that could not be asked). */
	public static function copy_state(): string {
		$t = self::copy_table();
		if ( ! $t ) {
			return null === $t ? 'failed' : 'absent';
		}
		return (int) ( ZCC_Invoice_Copy::walk()['done_at'] ?? 0 ) > 0 ? 'yes' : 'loading';
	}

	/** Until when the copy has everything that was changed (unix); 0 when that is not known. */
	public static function kept_until(): int {
		return (int) ZCC_Invoice_Copy::caught_up_at();
	}

	/** How many invoices it holds, without the deleted ones; null when that could not be read. */
	public static function count_live(): ?int {
		$t = self::copy_table();
		$r = $t ? self::rows( "SELECT COUNT(*) AS n FROM {$t} WHERE vis_state <> 1" ) : null;
		return null === $r ? null : (int) ( $r[0]['n'] ?? 0 );
	}

	/**
	 * What tells one version of a stored invoice from another, without its text, for the invoices after this id, in their order:
	 * [ { id, hash, vis, stamp (the billing system's), stored (unix), size (bytes) } ]; null when it could not be read.
	 */
	public static function marks_after( int $after, int $limit ): ?array {
		return self::marks_where( 'invoice_id > ' . max( 0, $after ) . ' ORDER BY invoice_id LIMIT ' . max( 1, $limit ) );
	}

	/** The same for these invoices: id => its marks. */
	public static function marks( array $ids ): ?array {
		$out = array();
		foreach ( array_chunk( self::ids( $ids ), self::CHUNK ) as $part ) {
			$r = self::marks_where( 'invoice_id IN ( ' . implode( ', ', $part ) . ' )' );
			if ( null === $r ) {
				return null;
			}
			$out += array_column( $r, null, 'id' );
		}
		return $out;
	}

	private static function marks_where( string $where ): ?array {
		$t = self::copy_table();
		$r = $t ? self::rows( "SELECT invoice_id, doc_hash, vis_state, fb_updated, stored_at, LENGTH( doc_json ) AS size FROM {$t} WHERE {$where}" ) : ( null === $t ? null : array() );
		return null === $r ? null : array_map( static function ( $x ) {
			return array( 'id' => (string) $x['invoice_id'], 'hash' => (string) $x['doc_hash'], 'vis' => (int) $x['vis_state'], 'stamp' => (string) $x['fb_updated'], 'stored' => (int) $x['stored_at'], 'size' => (int) $x['size'] );
		}, $r );
	}

	/* ─────────────────────────── how a code is written ─────────────────────────── */

	/**
	 * SQL that is true for a copy that may name the code the way the business writes one (Document conventions): in capitals
	 * before a closing mark, a separator or a space; in any letters beside one of the group's own marks; or shortly after the
	 * label of the line that says who made it ("Prepared by:"). LIKE only, so it runs on every database WordPress does and no long text can stop it.
	 */
	private static function names_code( string $code ): string {
		global $wpdb;
		$like = static function ( string $before, string $after ) use ( $wpdb, $code ): string {
			return '%' . $wpdb->esc_like( $before . $code . $after ) . '%';
		};
		$open  = self::written( self::convention( 'initials.open', '(' ) );
		$close = self::written( self::convention( 'initials.close', ')' ) );
		$marks = array( ' ', '\\' );   // a space, or the start of any other blank or a "/" as JSON may write it
		foreach ( (array) ( class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::get( 'initials.parse.accept_separators', array() ) : array() ) as $s ) {
			$s = self::written( trim( is_scalar( $s ) ? (string) $s : '' ) );
			if ( '' !== $s && ! preg_match( '/[a-z0-9]/i', $s[0] ) ) {
				$marks[] = $s[0];
			}
		}
		$marks = array_values( array_unique( array_merge( $marks, array( '/', '&', ',' ) ) ) );
		$any   = array();
		foreach ( array_merge( $marks, array( $close ) ) as $after ) {
			$any[] = $wpdb->prepare( 'CAST( doc_json AS BINARY ) LIKE %s', $like( '', $after ) );
			$any[] = $wpdb->prepare( 'doc_json LIKE %s', $like( $open, $after ) );
		}
		foreach ( $marks as $before ) {
			$any[] = $wpdb->prepare( 'doc_json LIKE %s', $like( $before, $close ) );
		}
		$sql = '( doc_json LIKE ' . $wpdb->prepare( '%s', $like( '', '' ) ) . ' AND ( ' . implode( ' OR ', $any );

		foreach ( self::labels() as $label ) {
			$n    = strlen( $label );
			$with = '%' . $wpdb->esc_like( $label ) . '%';
			// beside the first label, or, when there is another, anywhere after the first
			$sql .= ' OR ( doc_json LIKE ' . $wpdb->prepare( '%s', $with ) . ' AND ('
				. $wpdb->prepare( ' SUBSTRING( doc_json, LOCATE( %s, doc_json ) + %d, %d ) LIKE %s', $label, $n, self::LABEL_WINDOW, $like( '', '' ) )
				. $wpdb->prepare( ' OR ( LOCATE( %s, doc_json, LOCATE( %s, doc_json ) + %d ) > 0 AND doc_json LIKE %s ) ) )', $label, $label, $n, $with . $wpdb->esc_like( $code ) . '%' );
		}
		return $sql . ' ) )';
	}

	/** How the line that says who made a document may begin here, as the stored JSON writes it. */
	private static function labels(): array {
		$now = trim( (string) strstr( self::convention( 'estimate.provenance_line.template', '' ), '{', true ) );
		$all = class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'provenance_labels' ) ? ZDZ_Doc_Conventions::provenance_labels() : array( $now );
		return array_values( array_filter( array_map( array( __CLASS__, 'written' ), $all ), 'strlen' ) );
	}

	private static function convention( string $path, string $default ): string {
		$v = class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::get( $path, $default ) : $default;
		return is_string( $v ) && '' !== trim( $v ) ? $v : $default;
	}

	/** A text as the stored JSON writes it: plain ASCII, quotes and backslashes escaped, slashes not. */
	private static function written( string $s ): string {
		return substr( (string) json_encode( $s, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ), 1, -1 );
	}

	/* ─────────────────────────── the tables ─────────────────────────── */

	/** The copy's table; '' when the copy is switched off, another business's, or not on this site; null when that could not be asked. */
	private static function copy_table(): ?string {
		return ! class_exists( 'ZCC_Invoice_Copy' ) || ZCC_Invoice_Copy::off() || ZCC_Invoice_Copy::other_account() ? '' : self::here( ZCC_Invoice_Copy::table() );
	}

	/** SQL for "issued on or after $since, or still owed", by the Assistant's ledger; '' without it; null when that could not be asked. */
	private static function window( string $since ): ?string {
		global $wpdb;
		$t = is_object( $wpdb ) ? self::here( $wpdb->prefix . 'zana_ledger_invoices' ) : '';
		return ! $t ? $t : $wpdb->prepare( "invoice_id IN ( SELECT invoice_id FROM {$t} WHERE vis_state = 0 AND ( inv_date >= %s OR outstanding > 0.004 ) )", $since ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name
	}

	/** The table's name when it is here, '' when it is not, null when the database did not say (asked again next time). */
	private static function here( string $table ): ?string {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return '';
		}
		if ( ! isset( self::$tables[ $table ] ) ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( '' !== (string) $wpdb->last_error ) {
				return null;
			}
			self::$tables[ $table ] = $table === (string) $found;
		}
		return self::$tables[ $table ] ? $table : '';
	}

	/** Rows, or null when the read failed. */
	private static function rows( string $sql ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller prepares its values
		return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : null;
	}

	/** The billing ids among these, each once, as text. */
	private static function ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( ( is_int( $id ) || is_string( $id ) ) && preg_match( '/^[1-9]\d{0,17}$/D', (string) $id ) ) {
				$out[ (string) $id ] = (string) $id;
			}
		}
		return array_values( $out );
	}

	private static function is_day( string $d ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}
}
