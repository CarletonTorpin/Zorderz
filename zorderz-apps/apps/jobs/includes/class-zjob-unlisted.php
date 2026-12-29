<?php
/**
 * ZJOB_Unlisted: the Projects that a kept table has no row for yet, read from themselves.
 *
 * The address index (ZJOB_Project_Locate) and the list's own rows (ZJOB_Part_Stage) are filled by hourly passes, some
 * hundred Projects at a time. Right after an update or an import neither has them all, and somebody who names a job then
 * must not be told that there is none. So a search asks here as well: whose the Projects without a row are, where, and
 * what their papers are numbered, in a few statements for all of them. Nothing is kept: the passes do that.
 *
 * It says nothing about who may open a Project, and nothing about tests: ask that of each.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Unlisted {

	/** The most Projects one look reads, the newest first, and the seconds it may take. */
	const LOOK   = 6000;
	const LOOK_S = 6.0;
	const PART   = 600;

	/** What is read of an estimate: never its lines, which would be megabytes. */
	const OF_ESTIMATE = 'id, customer_name, customer_org, customer_street, customer_city, customer_state, customer_zip, doc_number, billing_doc_num, billing_invoice_num, created_at';

	/** Injected in tests: LOOK. */
	public static $look = self::LOOK;

	/** @var array<string,array|null> table => in()'s answer, this request */
	private static $in = array();

	/** @var array<string,array> project id => its row, this request */
	private static $read = array();

	public static function flush_memo(): void {
		self::$in   = array();
		self::$read = array();
	}

	/**
	 * The Projects without a row in a table: { rows: [ project id => row ], all: is that every one of them? }, the newest
	 * first; null when they could not be read. A row: { project_id, customer_name, address, human_code, begun_at, numbers (of
	 * its estimates), invoices }.
	 *
	 * @param string $table a table of this app that is kept by project_id; a name in code, never from a request
	 */
	public static function in( string $table ): ?array {
		if ( ! array_key_exists( $table, self::$in ) ) {
			self::$in[ $table ] = self::look( $table );
		}
		return self::$in[ $table ];
	}

	/** This Project was changed or listed: what was read of it is old. */
	public static function forget( string $pid ): void {
		foreach ( self::$in as $table => $x ) {
			unset( self::$in[ $table ]['rows'][ $pid ] );
		}
		unset( self::$read[ $pid ] );
	}

	private static function look( string $table ): ?array {
		global $wpdb;
		$items = self::rows( 'SELECT wi.id, wi.human_code, wi.created_at FROM ' . Zdz_Flow_DB::work_items() . " wi LEFT JOIN {$table} p ON p.project_id = wi.id WHERE wi.work_type = %s AND p.project_id IS NULL ORDER BY wi.created_at DESC, wi.id DESC LIMIT %d", array( Zjob_Project::WORK_TYPE, self::$look + 1 ) );
		if ( null === $items ) {
			return null;
		}
		$all   = count( $items ) <= self::$look;
		$items = array_column( array_slice( $items, 0, self::$look ), null, 'id' );
		$until = microtime( true ) + self::LOOK_S;
		foreach ( array_chunk( array_diff_key( $items, self::$read ), self::PART, true ) as $part ) {
			if ( microtime( true ) > $until ) {
				$all = false;
				break;
			}
			$read = self::read( $part );
			if ( null === $read ) {
				return null;
			}
			self::$read += $read;
		}
		return array( 'rows' => array_replace( array_intersect_key( $items, self::$read ), array_intersect_key( self::$read, $items ) ), 'all' => $all );
	}

	/** Some Projects' rows, or null. As Zjob_Project::customer_facts() has it: a job says whose it is, else the estimate, else what was said when it was made. */
	private static function read( array $items ): ?array {
		$ids  = array_map( 'strval', array_keys( $items ) );
		$in   = self::marks( $ids );
		$refs = self::rows( 'SELECT work_item_id, `system`, external_id, external_version FROM ' . Zdz_Flow_DB::refs() . " WHERE ( ( `system` = 'job' AND entity = 'handoff' ) OR ( `system` = 'estimate' AND entity = 'document' ) OR `system` = 'invoice' ) AND work_item_id IN ({$in})", $ids );
		$est  = Zjob_Project::estimate_rows( $ids, self::OF_ESTIMATE );
		if ( null === $refs || ( null === $est && class_exists( 'ZEST_DB' ) ) ) {
			return null;
		}
		$by  = array( 'job' => array(), 'estimate' => array() );
		$out = array();
		foreach ( $items as $id => $r ) {
			$out[ (string) $id ] = array( 'project_id' => (string) $id, 'customer_name' => '', 'address' => '', 'human_code' => (string) $r['human_code'], 'begun_at' => (string) $r['created_at'], 'numbers' => array(), 'invoices' => array() );
		}
		foreach ( $refs as $r ) {
			if ( 'invoice' === $r['system'] ) { // by the number printed on it, where that is kept beside the billing system's id
				$out[ (string) $r['work_item_id'] ]['invoices'][] = '' !== (string) $r['external_version'] ? (string) $r['external_version'] : (string) $r['external_id'];
			} elseif ( (int) $r['external_id'] > 0 ) {
				$by[ $r['system'] ][ (int) $r['external_id'] ][] = (string) $r['work_item_id'];
			}
		}
		$where = array();
		foreach ( array( 'job' => 'id', 'estimate' => 'estimate_id' ) as $of => $col ) {
			if ( $by[ $of ] ) {
				$where[] = $col . ' IN (' . implode( ',', array_keys( $by[ $of ] ) ) . ')';
			}
		}
		$jobs = $where ? self::rows( 'SELECT id, estimate_id, customer_name, customer_address AS address, created_at FROM ' . ZJOB_DB::table() . ' WHERE ' . implode( ' OR ', $where ) . ' ORDER BY id ASC', array() ) : array();
		if ( null === $jobs ) {
			return null;
		}
		foreach ( $jobs as $j ) {
			foreach ( array_unique( array_merge( $by['job'][ (int) $j['id'] ] ?? array(), $by['estimate'][ (int) $j['estimate_id'] ] ?? array() ) ) as $id ) {
				self::fill( $out[ $id ], $j );
			}
		}
		foreach ( (array) $est as $id => $rows ) {
			foreach ( $rows as $i => $r ) {
				$out[ $id ]['numbers'][]  = (string) $r['doc_number'];
				$out[ $id ]['numbers'][]  = (string) $r['billing_doc_num'];
				$out[ $id ]['invoices'][] = (string) $r['billing_invoice_num'];
				if ( 0 === $i ) {
					$f = Zjob_Project::facts_of_estimate( $r );
					self::fill( $out[ $id ], array( 'customer_name' => $f['name'], 'address' => $f['address'], 'created_at' => $r['created_at'] ) );
				}
			}
		}
		$left = array_map( 'strval', array_keys( array_filter( $out, static function ( $r ) { return '' === $r['customer_name'] || '' === $r['address']; } ) ) );
		$said = $left ? self::rows( 'SELECT work_item_id, evidence FROM ' . Zdz_Flow_DB::transitions() . ' WHERE sequence = 1 AND work_item_id IN (' . self::marks( $left ) . ')', $left ) : array();
		if ( null === $said ) {
			return null;
		}
		foreach ( $said as $r ) {
			$f = Zjob_Project::facts_of_start( (string) $r['evidence'] );
			self::fill( $out[ (string) $r['work_item_id'] ], array( 'customer_name' => $f['name'], 'address' => $f['address'] ) );
		}
		return $out;
	}

	/** Put on a row what it does not say yet, and the earlier day. */
	private static function fill( array &$row, array $from ): void {
		foreach ( array( 'customer_name', 'address' ) as $k ) {
			$row[ $k ] = '' !== $row[ $k ] ? $row[ $k ] : trim( (string) ( $from[ $k ] ?? '' ) );
		}
		$at = (string) ( $from['created_at'] ?? '' );
		if ( strlen( $at ) >= 10 && 0 !== strpos( $at, '0000' ) ) {
			$row['begun_at'] = '' === $row['begun_at'] ? $at : min( $row['begun_at'], $at );
		}
	}

	private static function marks( array $ids ): string {
		return implode( ',', array_fill( 0, count( $ids ), '%s' ) );
	}

	/** Rows of a statement, null when it failed. */
	private static function rows( string $sql, array $args ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL of this class over the app's own tables; every value is a placeholder or a whole number.
		return is_array( $rows ) && '' === (string) ( $wpdb->last_error ?? '' ) ? $rows : null;
	}
}
