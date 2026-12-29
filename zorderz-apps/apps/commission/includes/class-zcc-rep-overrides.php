<?php
/**
 * ZCC_Rep_Overrides — historical back-assignment of a rep to un-coded invoices.
 *
 * The shared source of truth for manual attribution. The Commission app writes
 * (admin action / REST); analytics reads it (via get_code(), guarded by
 * class_exists) so its answers reflect a real assignment, not an inference.
 *
 * It counts where the invoice names nobody, and it settles what is in question about
 * whose sale an invoice is. Over a code on the invoice it counts only while the invoice
 * has the very codes it had when an administrator gave the sale away (`over_codes`):
 * they read them and decided. When the codes are others later, the sale waits.
 * A sale is given to a PERSON (`user_id`), who keeps it when their code changes; a row
 * from before persons were kept goes by its code. Whoever it is given to MUST have a
 * configured plan. LOCAL ONLY; fully reversible.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Rep_Overrides {

	/** In-request map: invoice_id(int) => { code, user_id (0: only the code is known), over }. */
	private static $cache = null;

	/** So long is what is kept of the codes on an invoice. */
	const OVER = 80;

	/** The codes on an invoice as they are kept with a sale that was given away in spite of them; '' for none. */
	public static function over( array $codes ): string {
		$codes = array_values( array_unique( array_filter( array_map( [ 'ZDZ_Compensation', 'code_key' ], $codes ), 'strlen' ) ) );
		sort( $codes, SORT_STRING );
		return mb_substr( implode( '/', $codes ), 0, self::OVER );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zcc_rep_overrides';
	}

	public static function table_ready(): bool {
		static $ready = null;
		if ( $ready !== null ) {
			return $ready;
		}
		global $wpdb;
		$t     = self::table();
		$ready = ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t );
		return $ready;
	}

	public static function get_code( $invoice_id ): string {
		$id = (int) $invoice_id;
		if ( $id <= 0 ) {
			return '';
		}
		return self::all()[ $id ] ?? '';
	}

	/** What an administrator said of one invoice: { code, user_id, over }, or null. */
	public static function given( int $invoice_id ): ?array {
		return self::read()[ $invoice_id ] ?? null;
	}

	/** @return array<int,string> */
	public static function all(): array {
		return array_map( static function ( $g ) { return $g['code']; }, self::read() );
	}

	/** @return array<int,array{code:string,user_id:int,over:string}> */
	private static function read(): array {
		if ( self::$cache !== null ) {
			return self::$cache;
		}
		self::$cache = [];
		if ( ! self::table_ready() ) {
			return self::$cache;
		}
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is $wpdb->prefix plus a fixed name; every column, so that a table from before persons were kept answers too
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$code = ZDZ_Compensation::code_key( $r['rep_code'] ?? '' );
				if ( $code !== '' ) {
					self::$cache[ (int) $r['invoice_id'] ] = [ 'code' => $code, 'user_id' => (int) ( $r['user_id'] ?? 0 ), 'over' => (string) ( $r['over_codes'] ?? '' ) ];
				}
			}
		}
		return self::$cache;
	}

	/** The newest assignments, for the list an administrator takes one back from: [ invoice_id, rep_code, user_id, note ]. */
	public static function rows( int $limit = 100 ): array {
		if ( ! self::table_ready() ) {
			return [];
		}
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is $wpdb->prefix plus a fixed name
	}

	/**
	 * Assign (or re-assign) a rep to one invoice. Validates the code against a
	 * configured compensation plan so an override can never introduce an unpayable
	 * rep. Per-invoice + explicit (no bulk auto-apply).
	 *
	 * @param string   $rep_code A salesperson code, or "#" and somebody's user id: two people can have one code.
	 * @param string[] $codes    The codes on the invoice that whoever gives it away has read.
	 * @return array { ok:bool, error?:string, user_id?:int }
	 */
	public static function assign( $invoice_id, string $rep_code, int $by_user = 0, string $note = '', array $codes = [] ): array {
		$id   = (int) $invoice_id;
		$plan = preg_match( '/^#([1-9]\d{0,17})$/D', trim( $rep_code ), $m ) ? ZDZ_Compensation::get_plan( (int) $m[1] ) : null;
		$code = ZDZ_Compensation::code_key( $plan ? ( $plan['code'] ?? '' ) : $rep_code );

		if ( $id <= 0 ) {
			return [ 'ok' => false, 'error' => 'Invalid invoice id.' ];
		}
		if ( ! preg_match( '/^[\p{L}\p{N}]{1,8}$/u', $code ) ) {
			return [ 'ok' => false, 'error' => __( 'A salesperson code is one to eight letters or digits.', 'zorderz' ) ];
		}
		if ( ! $plan && isset( ZDZ_Compensation::shared_codes()[ $code ] ) ) {
			/* translators: %s: a salesperson code */
			return [ 'ok' => false, 'error' => sprintf( __( 'Two people have the code %s. Choose the person on the list.', 'zorderz' ), $code ) ];
		}
		$plan = $plan ?? ZDZ_Compensation::plan_by_code( $code );
		if ( empty( $plan['configured'] ) ) {
			/* translators: %s: a salesperson code */
			return [ 'ok' => false, 'error' => sprintf( __( 'Nobody with a pay plan has the code %s.', 'zorderz' ), $code ) ];
		}
		if ( ! self::table_ready() ) {
			return [ 'ok' => false, 'error' => 'Override table not installed. Run the DB upgrade.' ];
		}

		global $wpdb;
		$t        = self::table();
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE invoice_id = %d", $id ) );
		if ( $existing ) {
			$wpdb->update( $t, [ 'rep_code' => $code, 'user_id' => (int) $plan['party_id'], 'over_codes' => self::over( $codes ), 'note' => mb_substr( $note, 0, 255 ), 'assigned_by' => $by_user ?: null ], [ 'invoice_id' => $id ], [ '%s', '%d', '%s', '%s', '%d' ], [ '%d' ] );
		} else {
			$wpdb->insert( $t, [ 'invoice_id' => $id, 'rep_code' => $code, 'user_id' => (int) $plan['party_id'], 'over_codes' => self::over( $codes ), 'note' => mb_substr( $note, 0, 255 ), 'assigned_by' => $by_user ?: null ], [ '%d', '%s', '%d', '%s', '%s', '%d' ] );
		}
		self::$cache = null;
		if ( class_exists( 'ZCC_Audit' ) ) {
			// The note is free text (it may name a customer): the log says only whether there is one.
			ZCC_Audit::log( 'rep_override_assign', [ 'invoice_id' => $id, 'rep_code' => $code, 'by' => $by_user, 'has_note' => '' !== trim( $note ) ] );
		}
		return [ 'ok' => true, 'user_id' => (int) $plan['party_id'] ];
	}

	/** After an update from a version that kept only codes: a code that is one person's now stands for that person from here on. */
	public static function name_people(): void {
		if ( ! self::table_ready() || ! class_exists( 'ZDZ_Compensation' ) ) {
			return;
		}
		global $wpdb;
		foreach ( self::read() as $id => $g ) {
			$plan = $g['user_id'] > 0 || isset( ZDZ_Compensation::shared_codes()[ $g['code'] ] ) ? null : ZDZ_Compensation::plan_by_code( $g['code'] );
			if ( $plan ) {
				$wpdb->update( self::table(), [ 'user_id' => (int) $plan['party_id'] ], [ 'invoice_id' => $id ], [ '%d' ], [ '%d' ] );
			}
		}
		self::$cache = null;
	}

	public static function remove( $invoice_id ): array {
		$id = (int) $invoice_id;
		if ( $id <= 0 ) {
			return [ 'ok' => false, 'error' => 'Invalid invoice id.' ];
		}
		if ( ! self::table_ready() ) {
			return [ 'ok' => false, 'error' => 'Override table not installed.' ];
		}
		global $wpdb;
		$wpdb->delete( self::table(), [ 'invoice_id' => $id ], [ '%d' ] );
		self::$cache = null;
		return [ 'ok' => true ];
	}
}
