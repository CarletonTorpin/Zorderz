<?php
/**
 * ZEST_Desk_Old_Copies - ZEST_Desk_Old's reading of the copies this site keeps: Estimates' rows, the assistant's ledger,
 * Commission's invoice copy, the charts' feed (through ZEST_Book), and the two lists of the desk's Earlier tab.
 *
 * Another app's table is only ever read, each table and column checked first. A table that is not here is "no copy"; a
 * read that failed is never that: it answers null (or 'failed'), and whoever asked says it could not be read just now.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Old_Copies {

	/** What SHOW TABLES and SHOW COLUMNS answered in this request ("t:name", "c:table:column" => bool). */
	private static $tables = array();

	/* ================================================================== the tables */

	private static function db() {
		global $wpdb;
		return is_object( $wpdb ) ? $wpdb : null;
	}

	private static function failed(): bool {
		$db = self::db();
		return null === $db || ( isset( $db->last_error ) && '' !== (string) $db->last_error );
	}

	/** 'yes', 'no' (not here), or 'failed' (the check itself was not answered: asked again next time). */
	private static function table_state( string $table ): string {
		return self::state( 't:' . $table, 'SHOW TABLES LIKE %s', $table );
	}

	private static function col_state( string $table, string $column ): string {
		return self::state( 'c:' . $table . ':' . $column, "SHOW COLUMNS FROM {$table} LIKE %s", $column );
	}

	private static function state( string $key, string $sql, string $name ): string {
		if ( ! isset( self::$tables[ $key ] ) ) {
			$db = self::db();
			if ( null === $db ) {
				return 'no';
			}
			$got = $db->get_var( $db->prepare( $sql, $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is one of the two SHOW statements above; the table in it is $wpdb->prefix plus a fixed name
			if ( self::failed() ) {
				return 'failed';
			}
			self::$tables[ $key ] = $name === (string) $got;
		}
		return self::$tables[ $key ] ? 'yes' : 'no';
	}

	/** 'yes' when the table and every one of these columns are there. */
	private static function cols_state( string $table, array $columns ): string {
		$out = self::table_state( $table );
		foreach ( 'yes' === $out ? $columns : array() as $c ) {
			$s = self::col_state( $table, $c );
			if ( 'failed' === $s ) {
				return 'failed';
			}
			$out = 'no' === $s ? 'no' : $out;
		}
		return $out;
	}

	private static function est_table(): string {
		return ZEST_DB::estimates_table();
	}

	/**
	 * SQL for "a real row of a billing estimate": never an invoice's row, a voided one, or a test record. Only Estimates'
	 * Privacy View part makes test records, and it says whether the table can tell them; when it could not find out it says
	 * yes, and the statement fails rather than show one. $billed false: also one that no billing system has.
	 */
	private static function real( bool $billed = true ): string {
		$tests = is_callable( array( self::$privacy, 'has_col' ) ) && call_user_func( array( self::$privacy, 'has_col' ) );
		return ( $billed ? "billing_doc_id <> '' AND " : '' ) . "doc_type <> 'invoice' AND status <> 'void'" . ( $tests ? ' AND ( pv_test IS NULL OR pv_test = 0 )' : '' );
	}

	/** Does this site hold a copy of any document a billing system made? What could not be read says yes: nothing is hidden for it. */
	private static function has_copies(): bool {
		$db = self::db();
		if ( null === $db ) {
			return false;
		}
		$from = array( self::est_table() => self::real(), $db->prefix . 'zana_ledger_estimates' => '1 = 1', $db->prefix . 'zana_ledger_invoices' => '1 = 1' );
		foreach ( $from as $table => $where ) {
			$is = self::table_state( $table );
			$v  = 'yes' === $is ? $db->get_var( "SELECT 1 FROM {$table} WHERE {$where} LIMIT 1" ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this site's own tables and the fixed clauses of real()
			if ( null !== $v || 'failed' === $is || ( 'yes' === $is && self::failed() ) ) {
				return true;
			}
		}
		return false;
	}

	/** Rows of a statement about Estimates' own table, or null when it could not be read. */
	private static function read( string $sql ): ?array {
		$rows = self::db()->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller hands over a prepared statement
		return is_array( $rows ) && ! self::failed() ? $rows : null;
	}

	/** "%s,%s,%s" for so many values. */
	private static function places( array $values ): string {
		return implode( ',', array_fill( 0, count( $values ), '%s' ) );
	}

	/* ================================================================== Estimates' own rows */

	/** Every real row of one billing estimate, newest first; [] none; null: could not be read. */
	private static function rows_of( string $id ): ?array {
		$db   = self::db();
		$real = self::real();
		return null === $db ? null : self::read( $db->prepare( 'SELECT * FROM ' . self::est_table() . " WHERE billing_doc_id = %s AND {$real} ORDER BY id DESC LIMIT 50", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table and the fixed clauses of real()
	}

	/** rows_of() for many: id => its rows, newest first (an id with none is left out); null: could not be read. */
	private static function rows_of_many( array $ids ): ?array {
		$db   = self::db();
		$ids  = self::ids( 'estimate', $ids );
		$real = self::real();
		if ( null === $db ) {
			return null;
		}
		$out = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $part ) {
			$rows = self::read( $db->prepare( 'SELECT * FROM ' . self::est_table() . ' WHERE billing_doc_id IN ( ' . self::places( $part ) . " ) AND {$real} ORDER BY id DESC", $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table, one %s per id and the fixed clauses of real()
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['billing_doc_id'] ][] = $r;
			}
		}
		return $out;
	}

	/** The newest real row of each: id => row; null: could not be read. */
	private static function newest_rows( array $ids ): ?array {
		$many = self::rows_of_many( $ids );
		return null === $many ? null : array_map( static function ( $rows ) {
			return $rows[0];
		}, $many );
	}

	/** The newest real row of one billing estimate (what Open shows and a re-send stamps), or null (none, or not read). */
	public static function newest_real_row( string $id ): ?array {
		$rows = class_exists( 'ZEST_Desk' ) && self::id_ok( 'estimate', $id ) ? self::rows_of( $id ) : null;
		return $rows ? $rows[0] : null;
	}

	/**
	 * What Estimates knows of the CRM lead of one estimate, by its id or (no id) its number, which this site alone may have
	 * given: its newest real row, one that has a lead before one that has none.
	 *
	 * @return array|null|false { id, crm_lead_id, crm_contact_id, billing_doc_num }; null: no such row; false: could not be read
	 */
	public static function row_with_lead( string $id, string $number = '' ) {
		$db   = self::db();
		$by   = '' !== $id ? array( 'billing_doc_id', $id ) : array( 'billing_doc_num', $number );
		$real = self::real( '' !== $id );
		if ( null === $db || '' === $by[1] ) {
			return '' === $by[1] ? null : false;
		}
		$rows = self::read( $db->prepare( 'SELECT id, crm_lead_id, crm_contact_id, billing_doc_num FROM ' . self::est_table() . " WHERE {$by[0]} = %s AND {$real} ORDER BY CASE WHEN crm_lead_id IS NULL OR crm_lead_id IN ( '', '0' ) THEN 1 ELSE 0 END, id DESC LIMIT 1", $by[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table, one of two fixed column names and the fixed clauses of real()
		return null === $rows ? false : ( $rows[0] ?? null );
	}

	/**
	 * The desk sent this billing estimate again at $utc (UTC, 'Y-m-d H:i:s', as Estimates' own Send writes it): its newest
	 * real row is stamped sent then, and, when it was not sent yet, reads "sent" as after Estimates' own Send. In one
	 * conditional update, and only when no row of that estimate has a newer send: a newer one is never written over.
	 *
	 * @return array{0:int,1:bool} [ the row's id (0: none, or not read), whether it was written ]
	 */
	public static function stamp_desk_send( string $id, string $utc ): array {
		$row = self::newest_real_row( $id );
		$db  = self::db();
		if ( null === $row || null === $db || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $utc ) ) {
			return array( 0, false );
		}
		$rid    = (int) $row['id'];
		$t      = self::est_table();
		$newest = (string) $db->get_var( $db->prepare( "SELECT MAX(sent_at) FROM {$t} WHERE billing_doc_id = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is the app's own table
		if ( self::failed() || ( '' !== $newest && $newest >= $utc ) ) {
			return array( $rid, false );
		}
		$n = $db->query( $db->prepare(
			"UPDATE {$t} SET sent_at = %s, status = CASE WHEN status IN ('created','stub','open','updated','imported') THEN 'sent' ELSE status END WHERE id = %d AND ( sent_at IS NULL OR sent_at < %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is the app's own table
			$utc, $rid, $utc
		) );
		return array( $rid, ! self::failed() && (int) $n > 0 );
	}

	/** Which of these billing estimates Estimates has accepted (any row of it): their ids; null: could not be read. */
	public static function accepted_here( array $ids ): ?array {
		$db  = self::db();
		$ids = self::ids( 'estimate', $ids );
		$out = array();
		foreach ( null === $db ? array() : array_chunk( $ids, self::CHUNK ) as $part ) {
			$rows = self::read( $db->prepare( 'SELECT DISTINCT billing_doc_id FROM ' . self::est_table() . ' WHERE billing_doc_id IN ( ' . self::places( $part ) . " ) AND ( accepted_at IS NOT NULL OR status = 'accepted' )", $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table and one %s per id
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[] = (string) $r['billing_doc_id'];
			}
		}
		sort( $out );
		return $out;
	}

	/* ================================================================== what the ledger and the follow-ups say of an estimate */

	/**
	 * id => the assistant's ledger row (status_label, accepted, invoiced, vis_state, amount, customer_id, synced_at); null when that
	 * ledger is not here; false when it is and could not be read (a re-send is then refused, never let through unchecked).
	 * It keeps whole-number ids only.
	 *
	 * @return array|null|false
	 */
	private static function ledger_estimates( array $ids ) {
		$db = self::db();
		if ( null === $db ) {
			return null;
		}
		$t  = $db->prefix . 'zana_ledger_estimates';
		$st = self::cols_state( $t, array( 'status_label', 'accepted', 'invoiced', 'vis_state', 'amount', 'customer_id', 'synced_at' ) );
		if ( 'yes' !== $st ) {
			return 'failed' === $st ? false : null;
		}
		$out = array();
		foreach ( array_chunk( self::ids( 'invoice', $ids ), self::CHUNK ) as $part ) {   // digits only, as an invoice's id
			$rows = self::read( "SELECT estimate_id, status_label, accepted, invoiced, vis_state, amount, customer_id, synced_at FROM {$t} WHERE estimate_id IN ( " . implode( ',', $part ) . ' )' );
			if ( null === $rows ) {
				return false;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['estimate_id'] ] = $r;
			}
		}
		return $out;
	}

	/** When the ledger last read the billing system's 'estimates' or 'invoices' well (ISO UTC), or ''. */
	private static function ledger_as_of( string $which ): string {
		if ( ! class_exists( 'ZANA_Ledger' ) || ! is_callable( array( 'ZANA_Ledger', 'coverage' ) ) ) {
			return '';
		}
		try {
			return self::utc( ZANA_Ledger::coverage()[ $which ]['last_ok'] ?? '' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Of these billing estimates, the ones Estimates files as declined (its newest live follow-up is answered "declined"):
	 * id => true; [] when follow-ups are not here; null when they are and could not be read.
	 */
	private static function declined_ids( array $ids ): ?array {
		$db  = self::db();
		$ids = self::ids( 'estimate', $ids );
		if ( ! $ids || null === $db || ! class_exists( 'ZEST_Followup' ) ) {
			return array();
		}
		$t  = ZEST_Followup::table();
		$st = self::cols_state( $t, array( 'declined', 'state', 'billing_doc_id' ) );
		if ( 'yes' !== $st ) {
			return 'failed' === $st ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $part ) {
			$rows = self::read( $db->prepare( "SELECT billing_doc_id, state, declined FROM {$t} WHERE id IN ( SELECT MAX(id) FROM {$t} WHERE billing_doc_id IN ( " . self::places( $part ) . ' ) AND state NOT IN ( ' . ZEST_Followup::GONE . ' ) GROUP BY billing_doc_id )', $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table, one %s per id and a constant list of quoted words
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				if ( 'done' === (string) $r['state'] && ! empty( $r['declined'] ) ) {
					$out[ (string) $r['billing_doc_id'] ] = true;
				}
			}
		}
		return $out;
	}

	/* ================================================================== an estimate's status */

	/** The billing system's own status of a row, as Estimates keeps it (1-6), or 0 when it is not known. */
	private static function kept_status( array $row ): int {
		if ( ! class_exists( 'ZEST_FreshBooks' ) || ! method_exists( 'ZEST_FreshBooks', 'follow_signal' ) ) {
			return 0;
		}
		$words = array( 'draft' => 1, 'sent' => 2, 'viewed' => 3, 'replied' => 4, 'customer_accepted' => 5, 'invoiced' => 6 );
		return $words[ ZEST_FreshBooks::follow_signal( (int) ( $row['billing_status'] ?? 0 ) ) ] ?? 0;
	}

	/** Was this row accepted by a person recording it in Estimates (never the billing system's word, nor the desk's page)? */
	private static function acc_manual( array $row ): bool {
		return ( '' !== (string) ( $row['accepted_at'] ?? '' ) || 'accepted' === (string) ( $row['status'] ?? '' ) )
			&& ( 'manual' === (string) ( $row['accepted_source'] ?? '' ) || (int) ( $row['accepted_by'] ?? 0 ) > 0 );
	}

	/**
	 * Where an estimate stands, as this site last knew it: the more advanced of its row's own marks and the ledger's (which
	 * also sees what was done in the billing system itself).
	 *
	 * @return array [ 1-6 (WORDS), the ledger's visibility (0 active, 1 deleted, 2 archived, -1 not in it; the billing system's own later word before it), the billing
	 *   system's total (there_said()) or null, the billing system's OWN 1-6 ]. An acceptance recorded only here (the customer's
	 *   approval on their own page, or a person's in Estimates) is not the billing system's word: shown_status().
	 */
	private static function est_status( array $row, ?array $led ): array {
		$s   = (string) ( $row['status'] ?? '' );
		$own = max( self::kept_status( $row ), 'sent' === $s || '' !== (string) ( $row['sent_at'] ?? '' ) ? 2 : 1 );
		$st  = $own;
		if ( 'accepted' === $s || '' !== (string) ( $row['accepted_at'] ?? '' ) ) {
			$st = max( $st, 5 );
			if ( ! self::acc_manual( $row ) && ! in_array( (string) ( $row['accepted_source'] ?? '' ), ZEST_Accept_Watch::BY_CUSTOMER, true ) ) {
				$own = max( $own, 5 );
			}
		}
		if ( 'converted' === $s || (int) ( $row['converted_invoice_id'] ?? 0 ) > 0 || '' !== (string) ( $row['billing_invoice_id'] ?? '' ) ) {
			$st  = 6;
			$own = 6;
		}
		list( $there, , $gone ) = self::there_said( $row, $led );
		if ( ! is_array( $led ) ) {
			return array( $st, $gone ? $gone : -1, $there, $own );
		}
		$l = ! empty( $led['invoiced'] ) ? 6 : ( ! empty( $led['accepted'] ) ? 5 : (int) array_search( strtolower( trim( (string) $led['status_label'] ) ), self::WORDS, true ) );
		return array( max( $st, $l ), $gone ?? (int) $led['vis_state'], $there, max( $own, $l ) );
	}

	/**
	 * What the billing system says of this row's estimate, by the later of the two places this site has it from: [ its total in
	 * minor units (null: nobody knows, or the row's own price stands), who says so ('ledger', 'itself', ''), deleted or archived
	 * (as ZEST_Last_Word has it; null: the ledger's word, or none) ]. The ledger does not hear every change this app makes there
	 * (the billing system does not always count one as a change); what it answered at each save and each look does
	 * (ZEST_Last_Word), and it hears of a price changed there before the ledger's next read does.
	 */
	private static function there_said( array $row, ?array $led ): array {
		$l = is_array( $led ) && is_numeric( $led['amount'] ?? null ) ? self::minor( $led['amount'] ) : null;
		$h = class_exists( 'ZEST_Last_Word' ) ? ZEST_Last_Word::of_row( $row ) : null;
		if ( null === $h || ( is_array( $led ) && substr( (string) ( $led['synced_at'] ?? '' ), 0, 19 ) > $h[1] ) ) {
			return array( $l, null === $l ? '' : 'ledger', null );
		}
		return array( null === $h[0] ? null : self::minor( $h[0] ), 'itself', $h[2] );
	}

	/** An estimate's word: declined, or archived, before it was accepted; else where it stands. */
	private static function est_word( int $st, int $vis, bool $declined ): string {
		if ( $st < 5 && $declined ) {
			return 'declined';
		}
		return 2 === $vis && $st < 5 ? 'archived' : self::WORDS[ $st ];
	}

	/**
	 * The status word the screens show under "as of the site's copy", for a list row or an opened document ($r: status,
	 * fb_word) and the desk's record of it: an estimate accepted only here keeps the billing system's own word (sent,
	 * viewed, ...) until the desk has marked it accepted there, so "Accepted" never sits beside "waiting for the billing
	 * system". It is accepted all the same: it leaves the open ones, and is not sent again.
	 */
	public static function shown_status( array $r, ?array $desk ): string {
		$st   = (string) ( $r['status'] ?? '' );
		$own  = (string) ( $r['fb_word'] ?? $st );
		$told = is_array( $desk ) && '' !== (string) ( $desk['approved_at'] ?? '' ) && 'done' === (string) ( $desk['fb_accept'] ?? '' );
		return 'accepted' === $st && '' !== $own && $own !== $st && ! $told ? $own : $st;
	}

	/**
	 * Was this estimate marked accepted by a person in Estimates alone: the billing system's own word does not say it, and
	 * there is no approval on the desk's page? Then the screens say so beside its status.
	 */
	public static function marked_here( array $r, ?array $desk ): bool {
		return ! empty( $r['acc_manual'] ) && 'accepted' === (string) ( $r['status'] ?? '' ) && 'accepted' !== self::shown_status( $r, $desk )
			&& ! ( is_array( $desk ) && '' !== (string) ( $desk['approved_at'] ?? '' ) );
	}

	/** Does the billing system show this estimate accepted (or invoiced), as the site's copies know it? false: no, or not read. */
	public static function fb_copy_accepted( string $id ): bool {
		$n = self::est_now( array( $id ) );
		return is_array( $n ) && (int) ( $n[ $id ]['fst'] ?? 0 ) >= 5;
	}

	/* ================================================================== an estimate as a document */

	/**
	 * A row's lines as the desk words them and their sum in minor units. $whole: names and descriptions not cut to what
	 * the desk keeps, for the fingerprint only.
	 */
	private static function row_doc_lines( array $row, bool $whole = false ): array {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$lines = array();
		$sum   = 0;
		foreach ( ZEST_Desk::row_lines( is_array( $items ) ? $items : array(), $whole ) as $l ) {
			$rate    = (int) ZEST_Docs_Gate::cents( (string) $l['rate'] );
			$amount  = (int) ZEST_Docs_Gate::line_cents( (string) $l['qty'], $rate );
			$sum    += $amount;
			$lines[] = array( 'name' => (string) $l['name'], 'description' => (string) $l['description'], 'qty' => (string) $l['qty'], 'rate_cents' => $rate, 'amount_cents' => $amount ) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::marks( $l ) : array() );
		}
		return array( $lines, $sum );
	}

	/** What a row adds to its lines' sum: less its discount, plus tax and shipping, in minor units (0 for most). */
	private static function row_adjust( array $row, int $sum ): int {
		$v    = is_numeric( $row['discount_value'] ?? null ) ? (float) $row['discount_value'] : 0.0;
		$type = (string) ( $row['discount_type'] ?? 'none' );
		$less = 'percent' === $type ? ZEST_Exact::round( $sum, (int) round( $v * 100 ), 10000, ZEST_Deposit_Limit::no_cents() ? 100 : 1 ) : ( 'amount' === $type ? self::minor( $v ) : 0 );
		return self::minor( $row['tax_amount'] ?? 0 ) + self::minor( $row['shipping_amount'] ?? 0 ) - $less;
	}

	/** One row (the newest of its billing estimate) as an older document: doc()'s shape. */
	private static function est_doc( array $row, ?array $led, bool $declined, bool $unchecked ): array {
		list( $st, $vis, $led_total, $own ) = self::est_status( $row, $led );
		list( $lines, $sum )                = self::row_doc_lines( $row );
		$declined = $declined || 'declined' === (string) ( $row['status'] ?? '' );
		$adjust   = self::row_adjust( $row, $sum );
		$name     = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $row['customer_name'] ?? '' ) ) );
		$at       = strpos( $name, ' ' );
		$cust     = self::customer( array(
			'first'   => false === $at ? $name : substr( $name, 0, $at ),
			'last'    => false === $at ? '' : substr( $name, $at + 1 ),
			'company' => (string) ( $row['customer_org'] ?? '' ),
			'email'   => (string) ( $row['customer_email'] ?? '' ),
			'phone'   => (string) ( $row['customer_phone'] ?? '' ),
			'street'  => (string) ( $row['customer_street'] ?? '' ),
			'city'    => (string) ( $row['customer_city'] ?? '' ),
			'state'   => (string) ( $row['customer_state'] ?? '' ),
			'zip'     => (string) ( $row['customer_zip'] ?? '' ),
		) );
		$id     = (string) $row['billing_doc_id'];
		$client = '';
		foreach ( array( $row['billing_cust_id'] ?? '', $led['customer_id'] ?? '' ) as $c ) {
			$client = '' === $client && ZEST_Desk::fb_id_ok( $c ) ? (string) $c : $client;
		}
		return array(
			'kind'              => 'estimate',
			'fb_id'             => $id,
			'number'            => self::number( (string) ( $row['billing_doc_num'] ?? '' ), $id ),
			'client_id'         => $client,
			'customer'          => $cust,
			'email'             => '' !== $cust['email'] ? $cust['email'] : self::index_email( $client ),
			'lines'             => $lines,
			'notes'             => ZEST_Desk::cut_text( (string) ( $row['notes'] ?? '' ) ),
			'terms'             => ZEST_Desk::cut_text( (string) ( $row['terms'] ?? '' ) ),
			'reference'         => ZEST_Desk::cut_text( (string) ( $row['reference'] ?? '' ) ),
			'issued'            => self::date( $row['created_at'] ?? '' ),
			'due'               => '',
			'subtotal_cents'    => $sum,
			'amount_cents'      => $sum + $adjust,
			'adjust_cents'      => $adjust,
			'paid_cents'        => 0,
			'outstanding_cents' => 0,
			'status'            => self::est_word( $st, $vis, $declined ),
			// an acceptance that came after a decline speaks for the billing system's word too
			'fb_word'           => self::est_word( $own, $vis, $declined && $st < 5 ),
			'acc_manual'        => self::acc_manual( $row ),
			'open'              => $st <= 4 && $vis <= 0 && ! $declined,
			'declined'          => $st <= 4 && $declined,
			'unchecked'         => $unchecked,
			'sent_here'         => '' !== (string) ( $row['sent_at'] ?? '' ),
			'vis_state'         => max( 0, $vis ),
			'zero'              => $sum <= 0,
			'adjusted'          => 0 !== $adjust - ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( $lines ) : 0 ),   // a tax of the app's own stands on the lines, and the desk shows it
			'stale'             => null !== $led_total && abs( $led_total - $sum - $adjust ) > 1,   // one minor unit of rounding allowed
			'stale_by'          => self::there_said( $row, $led )[1],   // whose word that is: ZEST_Away has the lines that go with the billing system's own
			'lines_ok'          => (bool) $lines,
			'fb_only'           => false,
			'as_of'             => '',
			'source'            => 'estimates_row',
			'estimate_id'       => '',
			'sp'                => '',
			'row'               => $row,
		);
	}

	/* ================================================================== the list of estimates */

	/**
	 * The older estimates this person may open, newest first: the newest real row of each billing estimate, with its status
	 * as of the copy; for those who see all, also the ones made in the billing system itself (a summary, never sent again).
	 * $q, a search: the number or the customer's name, among every estimate this person may open.
	 *
	 * @return array{ok:bool, why:string, rows:array, more:bool, capped:bool, as_of:string} rows: kind, fb_id, number,
	 *   customer, total, issued, sp, area, item, status, fb_word, acc_manual, open, fb_only, and in_copy on one of those made in
	 *   the billing system itself that the sealed history has whole (it opens); capped: more may be theirs than one request
	 *   could check (a search narrows it)
	 */
	public static function estimates( int $uid, string $q = '' ): array {
		$out    = array( 'ok' => false, 'why' => 'read_failed', 'rows' => array(), 'more' => false, 'capped' => false, 'as_of' => '' );
		$max    = '' !== $q ? self::FIND_MAX : self::MAX_ROWS;
		$capped = false;
		$ids    = self::estimate_candidates( $uid, $q );
		$kept   = null === $ids ? null : self::confirmed_estimates( $uid, $ids, $max, $capped );
		if ( null === $kept ) {
			return $out;
		}
		$out['capped'] = $capped;
		$out['more']   = count( $kept ) > $max || $capped;
		$out['rows']   = array_slice( $kept, 0, $max );
		if ( self::admin_tier( $uid ) ) {
			$out = self::with_billing_only( $out, $q, $max );
		}
		$out['as_of'] = self::ledger_as_of( 'estimates' );
		$out['ok']    = true;
		$out['why']   = '';
		return $out;
	}

	/** The billing ids to check, newest row first: every estimate that may be this person's (all, for those who see all). */
	private static function estimate_candidates( int $uid, string $q ): ?array {
		$db   = self::db();
		$real = self::real();
		if ( null === $db || ! class_exists( 'ZEST_Desk' ) ) {
			return null;
		}
		$t     = self::est_table();
		$scope = '';
		$args  = array();
		if ( ! self::admin_tier( $uid ) ) {
			list( $mine, $args ) = self::est_scope( $uid );
			$scope               = " AND billing_doc_id IN ( SELECT billing_doc_id FROM {$t} WHERE {$real} AND ( {$mine} ) )";
		}
		$find = '';
		if ( '' !== $q ) {
			$like = ZEST_DB::like_typed( $q );
			$find = ' WHERE ( e.billing_doc_num LIKE %s OR e.customer_name LIKE %s OR e.customer_org LIKE %s )';
			array_push( $args, $like, $like, $like );
		}
		$sql  = "SELECT e.billing_doc_id FROM {$t} e JOIN ( SELECT MAX(id) AS mid FROM {$t} WHERE {$real}{$scope} GROUP BY billing_doc_id ) m ON m.mid = e.id{$find} ORDER BY e.id DESC";
		$rows = self::read( $args ? $db->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table, the fixed clauses of real() and est_scope(), every value a placeholder
		return null === $rows ? null : self::ids( 'estimate', array_column( $rows, 'billing_doc_id' ) );
	}

	/**
	 * The SQL that picks the rows that may make an estimate this person's (outside those who see all): rows they made, rows
	 * granted to them, and, when a code names exactly them, rows whose salesperson, location line or provenance line may
	 * hold it. A superset: est_rule() decides each.
	 *
	 * @return array [ sql, args ]
	 */
	private static function est_scope( int $uid ): array {
		$sql     = 'created_by = %d';
		$args    = array( $uid );
		$granted = class_exists( 'ZEST_Access_Requests' ) ? array_map( 'intval', ZEST_Access_Requests::granted_rows( $uid ) ) : array();
		if ( $granted ) {
			$sql .= ' OR id IN ( ' . implode( ',', $granted ) . ' )';
		}
		$code = self::own_code( $uid );
		if ( '' === $code ) {
			return array( $sql, $args );
		}
		$re   = self::code_re( $code );
		$sql .= ' OR salesperson REGEXP %s OR ( items_json LIKE %s AND items_json REGEXP %s )';
		array_push( $args, $re, '%location%', $re );
		foreach ( self::provenance_labels() as $label ) {
			$sql .= ' OR ( notes LIKE %s AND notes REGEXP %s )';
			array_push( $args, '%' . self::db()->esc_like( $label ) . '%', $re );
		}
		return array( $sql, $args );
	}

	/**
	 * The pattern that finds a salesperson code as a line is read (ZDZ_Doc_Conventions::parse_initials()): its letters in
	 * any case, with at most a few marks between them ("(A.B.)"), and no other letter beside it (a stored line writes a
	 * line break as a backslash and a letter). ASCII only.
	 */
	private static function code_re( string $code ): string {
		return '(^|[^A-Za-z]|\\\\[nrtbf])' . implode( '[^A-Za-z]{0,3}', str_split( $code ) ) . '([^A-Za-z]|$)';
	}

	/** The words a provenance line starts with here ("Prepared by:"); none without the document conventions. */
	private static function provenance_labels(): array {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return array();
		}
		if ( method_exists( 'ZDZ_Doc_Conventions', 'provenance_labels' ) ) {
			return ZDZ_Doc_Conventions::provenance_labels();
		}
		return array_values( array_filter( array( trim( (string) strstr( (string) ZDZ_Doc_Conventions::get( 'estimate.provenance_line.template', '' ), '{', true ) ) ), 'strlen' ) );
	}

	/** The list rows of these estimates, each confirmed by the rule Open uses, until there is one more than $max; null: a read failed. */
	private static function confirmed_estimates( int $uid, array $ids, int $max, bool &$capped ): ?array {
		$all     = self::admin_tier( $uid );
		$kept    = array();
		$checked = 0;
		foreach ( array_chunk( $ids, self::CHUNK ) as $part ) {
			if ( $checked >= self::EST_SCAN_MAX ) {
				$capped = true;
				break;
			}
			$checked += count( $part );
			$many     = self::rows_of_many( $part );
			if ( null === $many ) {
				return null;
			}
			$mine = array();
			foreach ( $part as $id ) {
				if ( isset( $many[ $id ] ) && ( $all || self::est_rule( $uid, $many[ $id ] ) ) ) {
					self::$seen[ 'estimate:' . $id . ':' . $uid ] = true;
					$mine[] = $many[ $id ][0];
				}
			}
			$kept = array_merge( $kept, self::est_rows( $mine ) );
			if ( count( $kept ) > $max ) {
				break;
			}
		}
		return $kept;
	}

	/** Rows (each the newest of its estimate) as list rows, in their order; ones deleted in the billing system left out. */
	private static function est_rows( array $rows ): array {
		$ids  = array_column( $rows, 'billing_doc_id' );
		$led  = $rows ? self::ledger_estimates( $ids ) : array();
		$dec  = $rows ? self::declined_ids( $ids ) : array();
		$book = class_exists( self::$book ) ? self::$book : '';
		$out  = array();
		foreach ( $rows as $r ) {
			$id                       = (string) $r['billing_doc_id'];
			$l                        = is_array( $led ) ? ( $led[ $id ] ?? null ) : null;
			list( $st, $vis, , $own ) = self::est_status( $r, $l );
			$declined                 = ( is_array( $dec ) && isset( $dec[ $id ] ) ) || 'declined' === (string) ( $r['status'] ?? '' );
			if ( 1 === $vis ) {
				continue;
			}
			$sum = 0;
			foreach ( self::row_items_lines( $r ) as $line ) {
				$sum += (int) round( (float) $line['qty'] * $line['rate_cents'] );
			}
			$facts = '' !== $book ? $book::facts( $book::lines_from_items( (string) ( $r['items_json'] ?? '' ) ), (string) ( $r['notes'] ?? '' ) ) : array();
			$who   = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) ( $r['customer_name'] ?? '' ) ) );
			$out[] = array(
				'kind'       => 'estimate',
				'fb_id'      => $id,
				'number'     => self::number( (string) ( $r['billing_doc_num'] ?? '' ), $id ),
				'customer'   => ZEST_Desk::cut_text( '' !== $who ? $who : (string) ( $r['customer_org'] ?? '' ) ),
				'total'      => ZEST_Docs_Gate::money( $sum + self::row_adjust( $r, $sum ) ),
				'issued'     => self::date( $r['created_at'] ?? '' ),
				'sp'         => (string) ( $facts['sp'] ?? '' ),
				'area'       => (string) ( $facts['area'] ?? '' ),
				'item'       => (string) ( $facts['item'] ?? '' ),
				'status'     => self::est_word( $st, $vis, $declined ),
				'fb_word'    => self::est_word( $own, $vis, $declined && $st < 5 ),
				'acc_manual' => self::acc_manual( $r ),
				'open'       => $st <= 4 && $vis <= 0 && ! $declined,
				'fb_only'    => false,
			);
		}
		return $out;
	}

	/** The estimates made in the billing system itself, added after Estimates' own (for those who see all). */
	private static function with_billing_only( array $out, string $q, int $max ): array {
		$book = self::$book;
		$open = self::history_opens();   // then a search looks among all of them, not only the newest
		$b    = class_exists( $book ) && method_exists( $book, 'fb_estimates' ) ? $book::fb_estimates( false, self::BILLING_ONLY_MAX, null, $open ? $q : '' ) : array();
		if ( $open && ! empty( $b['more'] ) ) {
			$out['more'] = true;
		}
		foreach ( ! empty( $b['ok'] ) ? (array) $b['rows'] : array() as $f ) {
			if ( '' !== $q && false === stripos( (string) $f['fb_estimate_num'] . ' ' . (string) $f['customer_name'], $q ) ) {
				continue;
			}
			if ( '' !== $q && count( $out['rows'] ) >= $max ) {
				$out['more'] = true;
				break;
			}
			$st            = (int) ( $f['fb_status'] ?? 0 );
			$out['rows'][] = array(
				'kind'       => 'estimate',
				'fb_id'      => (string) $f['fb_estimate_id'],
				'number'     => (string) $f['fb_estimate_num'],
				'customer'   => (string) $f['customer_name'],
				'total'      => ZEST_Docs_Gate::money( self::minor( $f['total'] ?? 0 ) ),
				'issued'     => (string) $f['est_date'],
				'sp'         => (string) $f['sp_code'],
				'area'       => (string) $f['area'],
				'item'       => (string) $f['main_item'],
				'status'     => self::WORDS[ $st ] ?? '',
				'fb_word'    => self::WORDS[ $st ] ?? '',
				'acc_manual' => false,
				'open'       => $st > 0 && $st <= 4,
				'fb_only'    => true,
			);
		}
		$out['rows'] = self::with_history( $out['rows'] );
		return $out;
	}

	/* ================================================================== invoices: what the copies hold */

	/** Does Commission answer the invoice copy's reads, in a version this class was written for? */
	private static function bridge(): bool {
		return class_exists( self::$bridge ) && defined( self::$bridge . '::VERSIONS' )
			&& in_array( 1, (array) constant( self::$bridge . '::VERSIONS' ), true );
	}

	/** One of the bridge's reads; null (a failed read) when it answers null or throws. */
	private static function bridged( callable $read ): ?array {
		try {
			$r = $read();
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: the invoice copy could not be read (' . get_class( $e ) . ').' );
			return null;
		}
		return is_array( $r ) ? $r : null;
	}

	/** The ledger's row of each invoice, id => row; [] when it is not here; null when it is and could not be read. */
	private static function ledger_invoices( array $ids ): ?array {
		$db = self::db();
		$t  = null === $db ? '' : $db->prefix . 'zana_ledger_invoices';
		$st = null === $db ? 'no' : self::cols_state( $t, array( 'customer_id', 'rep_code', 'rep_inferred', 'paid', 'outstanding', 'synced_at' ) );
		if ( 'yes' !== $st ) {
			return 'failed' === $st ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $part ) {
			$rows = self::read( "SELECT invoice_id, customer_id, rep_code, rep_inferred, paid, outstanding, synced_at FROM {$t} WHERE invoice_id IN ( " . implode( ',', $part ) . ' )' );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['invoice_id'] ] = $r;
			}
		}
		return $out;
	}

	/** Invoice id => the billing estimate whose row in Estimates names it as its invoice; null: could not be read. */
	private static function estimates_of_invoices( array $ids ): ?array {
		$db = self::db();
		$t  = self::est_table();
		$st = null === $db ? 'no' : self::col_state( $t, 'billing_invoice_id' );
		if ( 'yes' !== $st ) {
			return 'failed' === $st ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $part ) {
			$rows = self::read( $db->prepare( "SELECT billing_invoice_id, billing_doc_id FROM {$t} WHERE billing_doc_id <> '' AND billing_invoice_id IN ( " . self::places( $part ) . ' ) ORDER BY id ASC', $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table and one %s per id
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['billing_invoice_id'] ] = (string) $r['billing_doc_id'];   // the newest row wins
			}
		}
		return $out;
	}

	/** The salesperson codes a billing document names: on its location line and in its provenance line. */
	private static function codes_of( array $doc ): array {
		if ( ! class_exists( 'ZEST_Salesperson' ) ) {
			return array();
		}
		$lines = array_values( array_filter( (array) ( $doc['lines'] ?? array() ), 'is_array' ) );
		return array_values( array_unique( array_map( 'strtoupper', array_merge( ZEST_Salesperson::location_codes( $lines ), ZEST_Salesperson::provenance_codes( (string) ( $doc['notes'] ?? '' ) ) ) ) ) );
	}

	/**
	 * What decides whose each invoice is, and the invoice itself: id => { est_id (the estimate it was made from, or ''),
	 * codes (the ones it names, and the ledger's when it was read off the document), doc, copy (Commission's, or null),
	 * ledger, ledger_failed, copy_failed }. One the site has no copy of is left out. null when a read failed: whose an
	 * invoice is is never decided from a second-best copy because the best one did not answer.
	 */
	private static function invoice_facts( array $ids, bool $whole = true ): ?array {
		$ids = self::ids( 'invoice', $ids );
		$out = array();
		foreach ( array_chunk( $ids, self::FACTS_CHUNK ) as $part ) {
			$copies = self::bridge() ? self::bridged( static function () use ( $part ) {
				return self::$bridge::copies( $part );
			} ) : array();
			$ests   = null === $copies ? null : self::estimates_of_invoices( $part );
			if ( null === $ests ) {
				return null;
			}
			$leds = self::ledger_invoices( $part );
			foreach ( $part as $id ) {
				$f = self::one_invoice( $id, is_array( $copies[ $id ] ?? null ) ? $copies[ $id ] : null, $ests[ $id ] ?? '', is_array( $leds ) ? ( $leds[ $id ] ?? array() ) : null );
				if ( null !== $f ) {
					$out[ $id ] = $whole ? $f : array_intersect_key( $f, array( 'est_id' => 1, 'codes' => 1 ) );
				}
			}
		}
		return $out;
	}

	/** One entry of invoice_facts(), or null when the site has no copy of it. $led null: the ledger could not be read. */
	private static function one_invoice( string $id, ?array $copy, string $est, ?array $led ): ?array {
		$bad  = null !== $copy && ! empty( $copy['_bad'] );   // a copy that is there and cannot be read
		$copy = $bad ? null : $copy;
		$doc  = $copy;
		$book = self::$book;
		if ( null === $doc && class_exists( $book ) && method_exists( $book, 'saved_doc' ) ) {
			$doc = $book::saved_doc( 'invoice', $id, '' );
		}
		if ( ! is_array( $doc ) ) {
			return null;
		}
		$named = is_scalar( $doc['estimateid'] ?? null ) ? (string) $doc['estimateid'] : '';
		$codes = self::codes_of( $doc );
		$rep   = strtoupper( trim( (string) ( $led['rep_code'] ?? '' ) ) );
		if ( '' !== $rep && empty( $led['rep_inferred'] ) ) {
			$codes[] = $rep;
		}
		return array(
			'est_id'        => '0' !== $named && self::id_ok( 'estimate', $named ) ? $named : $est,
			'codes'         => array_values( array_unique( $codes ) ),
			'doc'           => $doc,
			'copy'          => $copy,
			'ledger'        => (array) $led,
			'ledger_failed' => null === $led,
			'copy_failed'   => $bad,
		);
	}

	/** The estimates these invoices were made from. */
	private static function origins( array $facts ): array {
		return array_values( array_filter( array_column( $facts, 'est_id' ), 'strlen' ) );
	}

	/* ================================================================== an invoice as a document */

	/** One invoice as an older document: doc()'s shape. */
	private static function inv_doc( string $id, array $f ): array {
		$doc                 = (array) $f['doc'];
		$copy                = $f['copy'];
		$led                 = $f['ledger'];
		list( $lines, $sum ) = self::inv_lines( $doc );
		$total  = self::minor( $doc['amount'] ?? 0 );
		$paid   = self::minor( $doc['paid'] ?? 0 );
		$owed   = self::minor( $doc['outstanding'] ?? 0 );
		$client = (string) ( $doc['customerid'] ?? ( $led['customer_id'] ?? '' ) );
		$client = ZEST_Desk::fb_id_ok( $client ) ? $client : '';
		$draft  = 'draft' === strtolower( (string) ( $doc['v3_status'] ?? '' ) ) || 1 === (int) ( $doc['status'] ?? -1 );
		$book   = self::$book;
		$state  = class_exists( $book ) && method_exists( $book, 'invoice_state' ) ? (string) $book::invoice_state( $total / 100, $paid / 100, $owed / 100, $draft ? 0 : 2 )
			: ( $draft ? 'draft' : ( $total > 0 && $owed <= 0 ? 'paid' : ( $paid > 0 ? 'part' : 'unpaid' ) ) );
		$due    = self::date( $doc['due_date'] ?? '' );
		$stored = null !== $copy ? (int) ( $copy['_stored'] ?? 0 ) : 0;
		// The list shows the ledger's figures; Open, a re-send and a payment read Commission's copy. When the two say
		// different amounts paid or owed (one minor unit of rounding allowed), neither is trusted for money.
		$stale = null !== $copy && is_numeric( $led['outstanding'] ?? null ) && is_numeric( $led['paid'] ?? null )
			&& ( abs( self::minor( $led['outstanding'] ) - $owed ) > 1 || abs( self::minor( $led['paid'] ) - $paid ) > 1 );
		return array(
			'kind'              => 'invoice',
			'fb_id'             => $id,
			'number'            => self::number( (string) ( $doc['invoice_number'] ?? '' ), $id ),
			'client_id'         => $client,
			'customer'          => self::inv_customer( $doc ),
			'email'             => self::index_email( $client ),
			'lines'             => $lines,
			'notes'             => ZEST_Desk::cut_text( (string) ( $doc['notes'] ?? '' ) ),
			'terms'             => ZEST_Desk::cut_text( (string) ( $doc['terms'] ?? '' ) ),
			'reference'         => ZEST_Desk::cut_text( (string) ( $doc['po_number'] ?? '' ) ),
			'issued'            => self::date( $doc['create_date'] ?? '' ),
			'due'               => $due,
			'subtotal_cents'    => $sum,
			'amount_cents'      => $total,
			'discount_cents'    => abs( self::minor( $doc['discount_total'] ?? 0 ) ),
			'adjust_cents'      => $total - $sum,   // its tax, less its discount, as the billing system worked them out
			'paid_cents'        => $paid,
			'outstanding_cents' => max( 0, $owed ),
			'status'            => $state,
			'fb_word'           => $state,
			'acc_manual'        => false,
			'overdue'           => 'draft' !== $state && $owed > 0 && '' !== $due && $due < self::today(),
			'open'              => $owed > 0,
			'declined'          => false,
			'sent_here'         => false,
			'vis_state'         => null !== $copy ? (int) ( $copy['_vis'] ?? 0 ) : (int) ( $doc['vis_state'] ?? 0 ),
			'zero'              => $total <= 0,
			'adjusted'          => false,
			'stale'             => $stale,
			'unchecked'         => ( null !== $copy && $f['ledger_failed'] ) || $f['copy_failed'],
			'lines_ok'          => (bool) $lines,
			'fb_only'           => false,
			'as_of'             => self::invoice_as_of( null !== $copy, $led, $stored, (string) ( $doc['_saved']['at'] ?? '' ) ),
			'changed_at'        => $stored > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $stored ) : '',
			'source'            => null !== $copy ? 'invoice_copy' : 'ledger_feed',
			'estimate_id'       => (string) $f['est_id'],
			'sp'                => (string) ( $f['codes'][0] ?? '' ),
			'row'               => null,
		);
	}

	/** An invoice's lines, codes cut, each with the billing system's own amount, and their sum. */
	private static function inv_lines( array $doc ): array {
		$lines = array();
		$sum   = 0;
		foreach ( (array) ( $doc['lines'] ?? array() ) as $l ) {
			$name = is_array( $l ) ? ZEST_Desk::cut_text( trim( (string) ( $l['name'] ?? '' ) ) ) : '';
			$desc = is_array( $l ) ? ZEST_Desk::cut_text( trim( (string) ( $l['description'] ?? '' ) ) ) : '';
			$qty     = is_array( $l ) && is_numeric( $l['qty'] ?? null ) ? self::print_qty( $l['qty'] ) : '1';
			$rate    = is_array( $l ) ? self::minor( $l['unit_cost'] ?? 0 ) : 0;
			$amount  = is_array( $l ) && isset( $l['amount'] ) ? self::minor( $l['amount'] ) : (int) round( (float) $qty * $rate );
			if ( '' === $name && '' === $desc && 0 === $amount ) {
				continue;   // one with a price alone is a line: without it the others do not come to the total
			}
			$sum    += $amount;
			$lines[] = array( 'name' => '' !== $name ? $name : self::clip( $desc, 60 ), 'description' => '' !== $name ? $desc : '', 'qty' => $qty, 'rate_cents' => $rate, 'amount_cents' => $amount );
		}
		return array( $lines, $sum );
	}

	/** An invoice's customer. A second address line that is only a phone number is the phone, never printed as an address. */
	private static function inv_customer( array $doc ): array {
		$line2 = trim( (string) ( $doc['street2'] ?? '' ) );
		$phone = 1 === preg_match( '/^\+?[\d\s().-]{7,20}\z/', $line2 ) ? $line2 : '';
		return self::customer( array(
			'first'   => (string) ( $doc['fname'] ?? '' ),
			'last'    => (string) ( $doc['lname'] ?? '' ),
			'company' => (string) ( $doc['organization'] ?? '' ),
			'phone'   => $phone,
			'street'  => (string) ( $doc['street'] ?? '' ),
			'street2' => '' === $phone ? $line2 : '',
			'city'    => (string) ( $doc['city'] ?? '' ),
			'state'   => (string) ( $doc['province'] ?? '' ),
			'zip'     => (string) ( $doc['code'] ?? '' ),
			'country' => self::abroad( (string) ( $doc['country'] ?? '' ) ),
		) );
	}

	/** A country worth printing: '' for the business's own (and for none). */
	private static function abroad( string $country ): string {
		$c = trim( (string) preg_replace( '/\s+/u', ' ', $country ) );
		if ( '' === $c || ! class_exists( 'ZDZ_Business_Profile' ) ) {
			return $c;
		}
		$key = strtoupper( $c );
		return ( ZDZ_Business_Profile::COUNTRY_NAMES[ $key ] ?? $key ) === ZDZ_Business_Profile::country() ? '' : $c;
	}

	/**
	 * How current an invoice's copy is: when it was last caught up with the billing system, not when it last changed (an
	 * unchanged invoice keeps its stored time). Commission's copy is caught up when the ledger is; else the ledger's own
	 * last good read, its row's, the copy's stored time.
	 */
	private static function invoice_as_of( bool $from_copy, array $led, int $stored, string $saved ): string {
		$c = $from_copy ? self::caught_up_at() : 0;
		foreach ( array( $c > 0 ? $c : '', self::ledger_as_of( 'invoices' ), (string) ( $led['synced_at'] ?? '' ), $stored > 0 ? $stored : '', $saved ) as $at ) {
			$at = '' === $at ? '' : ( is_string( $at ) && 'Z' === substr( $at, -1 ) ? $at : self::utc( $at ) );
			if ( '' !== $at ) {
				return $at;
			}
		}
		return '';
	}

	/** When the last whole read that feeds Commission's copy began (unix), or 0 when it is not known. */
	private static function caught_up_at(): int {
		if ( ! class_exists( self::$copy ) || ! is_callable( array( self::$copy, 'caught_up_at' ) ) ) {
			return 0;
		}
		try {
			return (int) self::$copy::caught_up_at();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** The invoice as the site's copies have it (doc()'s shape), for a check already made or its own customer's page; null: no copy, or not read. */
	public static function inv_copy( string $id ): ?array {
		if ( ! class_exists( 'ZEST_Desk' ) || ! self::id_ok( 'invoice', $id ) ) {
			return null;
		}
		$facts = self::invoice_facts( array( $id ) );
		if ( null === $facts ) {
			self::$read_failed = true;
		}
		return is_array( $facts ) && isset( $facts[ $id ] ) ? self::inv_doc( $id, $facts[ $id ] ) : null;
	}

	/**
	 * What the billing system says is paid and owed on an invoice, as the site's copy has it: { total, paid, owed (minor
	 * units), read_at (unix: everything it had by then is in it), whole (Commission's own copy), fresh: the copy was read within
	 * the last day }. null when it can't be relied on: no copy, a read that failed ($unread then true), deleted there, or the site's two copies disagree.
	 */
	public static function fb_balance( string $id, bool &$unread = false ): ?array {
		$was               = self::$read_failed;   // an earlier look's failure stays known to whoever asks for it
		self::$read_failed = false;
		$d                 = self::inv_copy( $id );
		$unread            = null === $d ? self::$read_failed : ! empty( $d['unchecked'] );
		self::$read_failed = $was || self::$read_failed;
		if ( null === $d || $unread || ! empty( $d['stale'] ) || 1 === (int) $d['vis_state'] ) {
			return null;
		}
		$whole = 'invoice_copy' === $d['source'];
		$read  = $whole ? self::caught_up_at() : 0;
		$read  = $read > 0 ? $read : (int) strtotime( (string) $d['changed_at'] );   // 0: not known, so nothing newer can be ruled out
		return array( 'total' => (int) $d['amount_cents'], 'paid' => (int) $d['paid_cents'], 'owed' => (int) $d['outstanding_cents'], 'read_at' => max( 0, $read ), 'whole' => $whole, 'fresh' => self::fresh( (string) ( $d['as_of'] ?? '' ) ) );
	}

	/** What each invoice owes now, read as Open reads it: id => { owed }. One with no trusted copy is left out; null: a read failed. */
	public static function inv_now( array $ids ): ?array {
		$facts = class_exists( 'ZEST_Desk' ) ? self::invoice_facts( $ids ) : null;
		if ( null === $facts ) {
			return null;
		}
		$out = array();
		foreach ( $facts as $id => $f ) {
			$d = self::inv_doc( (string) $id, $f );
			if ( empty( $d['unchecked'] ) ) {
				$out[ (string) $id ] = array( 'owed' => (int) $d['outstanding_cents'] );
			}
		}
		return $out;
	}

	/* ================================================================== the list of invoices */

	/**
	 * The older invoices this person may open: those issued in ZEST_Book's window and any older one still owed. $q, a
	 * search: the number or the customer's name, of any date, by the same rule.
	 *
	 * @return array{ok:bool, why:string, rows:array, more:bool, capped:bool, as_of:string} rows: kind, fb_id, number,
	 *   customer, total, paid, owed, issued, due, sp, area, item, state, overdue, seen; why: no_copy | read_failed
	 */
	public static function invoices( int $uid, string $q = '' ): array {
		$out  = array( 'ok' => false, 'why' => 'no_copy', 'rows' => array(), 'more' => false, 'capped' => false, 'as_of' => '' );
		$book = self::$book;
		if ( null === self::db() || ! class_exists( 'ZEST_Desk' ) || ! class_exists( $book ) || ! method_exists( $book, 'invoices' ) ) {
			return $out;
		}
		$pick = self::invoice_pick( $uid, $q );
		if ( ! is_array( $pick ) ) {
			$out['why'] = $pick;
			return $out;
		}
		list( $ids, $more, $capped ) = $pick;
		$b = $ids ? $book::invoices( null, $ids ) : array( 'ok' => true, 'rows' => array(), 'as_of' => self::ledger_as_of( 'invoices' ) );
		if ( empty( $b['ok'] ) ) {
			$out['why'] = 'no_copy' === ( $b['why'] ?? '' ) ? 'no_copy' : 'read_failed';
			return $out;
		}
		foreach ( (array) $b['rows'] as $r ) {
			$id = (string) $r['id'];
			self::$seen[ 'invoice:' . $id . ':' . $uid ] = true;   // confirmed by the rule in invoice_pick()
			$out['rows'][] = array(
				'kind'     => 'invoice',
				'fb_id'    => $id,
				'number'   => (string) $r['number'],
				'customer' => (string) $r['customer'],
				'total'    => ZEST_Docs_Gate::money( self::minor( $r['total'] ) ),
				'paid'     => ZEST_Docs_Gate::money( self::minor( $r['paid'] ) ),
				'owed'     => ZEST_Docs_Gate::money( self::minor( $r['owed'] ) ),
				'issued'   => (string) $r['issued'],
				'due'      => (string) $r['due'],
				'sp'       => (string) $r['sp'],
				'area'     => (string) $r['area'],
				'item'     => (string) $r['item'],
				'state'    => (string) $r['state'],
				'overdue'  => ! empty( $r['overdue'] ),
				'seen'     => ! empty( $r['seen'] ),
			);
		}
		$out['more']   = $more;
		$out['capped'] = $capped;
		$out['as_of']  = (string) ( $b['as_of'] ?? '' );
		$out['ok']     = true;
		$out['why']    = '';
		return $out;
	}

	/**
	 * The invoice ids to list or to answer a search with, owing first, then the newest: [ ids, more, capped ], or the word
	 * for why not. For anyone who does not see all: the ones that may be theirs, each confirmed as Open confirms it.
	 *
	 * @return array|string
	 */
	private static function invoice_pick( int $uid, string $q ) {
		$db = self::db();
		$t  = $db->prefix . 'zana_ledger_invoices';
		$st = self::table_state( $t );
		if ( 'yes' !== $st ) {
			return 'failed' === $st ? 'read_failed' : 'no_copy';
		}
		$all   = self::admin_tier( $uid );
		$max   = '' !== $q ? self::FIND_MAX : self::MAX_ROWS;
		$where = 'vis_state = 0 AND ( inv_date >= %s OR outstanding > 0.004 )';
		$args  = array( self::window_since() );
		if ( '' !== $q ) {
			$like  = ZEST_DB::like_typed( $q );
			$where = 'vis_state = 0 AND ( invoice_number LIKE %s OR customer_name LIKE %s )';
			$args  = array( $like, $like );
		}
		$sql = "SELECT invoice_id FROM {$t} WHERE {$where}";
		$end = ' ORDER BY ( outstanding > 0.004 ) DESC, inv_date DESC, invoice_id DESC LIMIT %d';
		if ( $all || '' !== $q ) {
			$rows = self::read( $db->prepare( $sql . $end, array_merge( $args, array( ( $all ? $max : self::SCAN_MAX ) + 1 ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the ledger's fixed table name and clauses, every value a placeholder
		} else {
			$cand = self::invoice_candidates( $uid );
			$rows = $cand ? self::read( $db->prepare( $sql . ' AND invoice_id IN ( ' . implode( ',', $cand ) . ' )' . $end, array_merge( $args, array( self::SCAN_MAX + 1 ) ) ) ) : $cand; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above; the ids are whole numbers (ids())
		}
		if ( null === $rows ) {
			return 'read_failed';
		}
		$ids = array_column( $rows, 'invoice_id' );
		if ( $all ) {
			return array( array_slice( $ids, 0, $max ), count( $ids ) > $max, false );
		}
		$capped = count( $ids ) > self::SCAN_MAX;   // more than one request checks: the screen says so, a search narrows it
		$mine   = self::confirmed_invoices( $uid, array_slice( $ids, 0, self::SCAN_MAX ), $max );
		if ( null === $mine ) {
			return 'read_failed';
		}
		$more = count( $mine ) > $max;
		return array( array_slice( $mine, 0, $max ), $more || $capped, $capped && ! $more );
	}

	/** Of these invoices, the ones this person may open, by Open's own rule, until there is one more than $max; null: a read failed. */
	private static function confirmed_invoices( int $uid, array $ids, int $max ): ?array {
		$ok = array();
		foreach ( array_chunk( $ids, self::FACTS_CHUNK ) as $part ) {
			$facts = self::invoice_facts( $part, false );
			$rows  = null === $facts ? null : self::rows_of_many( self::origins( $facts ) );
			if ( null === $facts || null === $rows ) {
				return null;
			}
			foreach ( $part as $id ) {
				$f = $facts[ $id ] ?? null;
				if ( null !== $f && self::inv_rule( $uid, $rows[ $f['est_id'] ] ?? array(), $f['codes'] ) ) {
					$ok[] = (string) $id;
				}
			}
			if ( count( $ok ) > $max ) {
				break;
			}
		}
		return $ok;
	}

	/**
	 * Every invoice that may be this person's, picked in SQL (a superset; each is confirmed after): the ones made from an
	 * estimate that may be theirs, and, when they may make estimates and a code names exactly them, the ones whose ledger
	 * code, lines or notes may hold it. Ids; null when a read failed.
	 */
	private static function invoice_candidates( int $uid ): ?array {
		$db     = self::db();
		$t      = self::est_table();
		$feed   = $db->prefix . 'zch_feed';
		$ledger = $db->prefix . 'zana_ledger_invoices';
		$real   = self::real();
		$has    = self::cols_state( $feed, array( 'estimate_id', 'row_json', 'vis_state' ) );
		$links  = self::col_state( $t, 'billing_invoice_id' );
		$codes  = self::cols_state( $ledger, array( 'rep_code', 'rep_inferred' ) );
		if ( in_array( 'failed', array( $has, $links, $codes ), true ) ) {
			return null;
		}
		$ids  = array();
		$keep = static function ( ?array $rows, string $col ) use ( &$ids ): bool {
			foreach ( (array) $rows as $r ) {
				$ids[] = is_array( $r ) ? ( $r[ $col ] ?? '' ) : $r;
			}
			return null !== $rows;
		};
		// a. through the estimates that may be theirs
		list( $mine, $args ) = self::est_scope( $uid );
		$cols = 'billing_doc_id' . ( 'yes' === $links ? ', billing_invoice_id' : '' );
		$rows = self::read( $db->prepare( "SELECT DISTINCT {$cols} FROM {$t} WHERE {$real} AND ( {$mine} )", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table, fixed column names and the fixed clauses of real() and est_scope()
		if ( ! $keep( $rows, 'billing_invoice_id' ) ) {
			return null;
		}
		$ests = self::ids( 'estimate', array_column( $rows, 'billing_doc_id' ) );
		foreach ( 'yes' === $has ? array_chunk( $ests, self::CHUNK ) : array() as $part ) {
			if ( ! $keep( self::read( $db->prepare( "SELECT invoice_id FROM {$feed} WHERE vis_state <> 1 AND estimate_id IN ( " . self::places( $part ) . ' )', $part ) ), 'invoice_id' ) ) { // phpcs:ignore WordPress.DB.PreparedSQL -- the feed's fixed table name and one %s per id
				return null;
			}
		}
		$since = self::window_since();
		if ( $ests && self::bridge() && ! $keep( self::bridged( static function () use ( $ests, $since ) {
			return self::$bridge::estimate_candidates( $ests, $since );
		} ), '' ) ) {
			return null;
		}
		// b. through their own code on the invoice
		$code = self::may_make( $uid ) ? self::own_code( $uid ) : '';
		if ( '' !== $code ) {
			if ( 'yes' === $codes && ! $keep( self::read( $db->prepare( "SELECT invoice_id FROM {$ledger} WHERE vis_state = 0 AND rep_inferred = 0 AND rep_code = %s", $code ) ), 'invoice_id' ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the ledger's fixed table name
				return null;
			}
			if ( 'yes' === $has && ! $keep( self::read( $db->prepare( "SELECT invoice_id FROM {$feed} WHERE vis_state <> 1 AND row_json LIKE %s AND row_json REGEXP %s", '%location%', self::code_re( $code ) ) ), 'invoice_id' ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the feed's fixed table name
				return null;
			}
			if ( self::bridge() && ! $keep( self::bridged( static function () use ( $code, $since ) {
				return self::$bridge::code_candidates( $code, $since );
			} ), '' ) ) {
				return null;
			}
		}
		return self::ids( 'invoice', $ids );
	}

	/** Today in the business's own time zone (Y-m-d). */
	private static function today(): string {
		return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	}

	/** The first day of the invoice list's window: ZEST_Book's own number of days. */
	private static function window_since(): string {
		$days = defined( self::$book . '::WINDOW_DAYS' ) ? (int) constant( self::$book . '::WINDOW_DAYS' ) : 400;
		return gmdate( 'Y-m-d', (int) strtotime( self::today() . ' 12:00:00 UTC' ) - $days * 86400 );
	}

	/* ================================================================== customers and numbers */

	/** The email the site's copy of the billing system's clients has for this customer, or ''. */
	private static function index_email( string $client ): string {
		$db = self::db();
		if ( null === $db || ! class_exists( 'ZEST_Client_Index' ) || 1 !== preg_match( '/^[1-9]\d{0,17}\z/', $client ) || 'yes' !== self::table_state( ZEST_Client_Index::table() ) ) {
			return '';
		}
		$e = sanitize_email( (string) $db->get_var( $db->prepare( 'SELECT email FROM ' . ZEST_Client_Index::table() . ' WHERE client_id = %s', $client ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		return ! self::failed() && is_email( $e ) ? $e : '';
	}

	/** The desk's customer fields from what a copy has, each cut of codes; `name`: first and last, else the company. */
	private static function customer( array $c ): array {
		$out = array();
		foreach ( ZEST_Desk::CUSTOMER_FIELDS as $k => $max ) {
			$v         = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) ( $c[ $k ] ?? '' ) ) );
			$v         = self::clip( $v, (int) $max );
			$out[ $k ] = in_array( $k, array( 'email', 'phone', 'zip', 'state' ), true ) ? $v : ZEST_Desk::cut_text( $v );
		}
		$out['name'] = trim( $out['first'] . ' ' . $out['last'] );
		$out['name'] = '' !== $out['name'] ? $out['name'] : $out['company'];
		$email        = '' !== $out['email'] ? sanitize_email( $out['email'] ) : '';
		$out['email'] = is_email( $email ) ? $email : '';
		return $out;
	}

	/** A document number as shown: as the copy has it, without anything a number never holds; else its id. */
	private static function number( string $n, string $id ): string {
		$n = trim( (string) preg_replace( '/[^\p{L}\p{N}№°_.:#\/ -]/u', '', $n ) );
		return '' !== $n ? mb_substr( $n, 0, 40 ) : $id;
	}
}
