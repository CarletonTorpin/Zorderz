<?php
/**
 * ZRCPT_Receipt_For: "Is there a receipt for this work?", the one question Receipts answers for other apps.
 *
 *   apply_filters( 'zrcpt_receipt_for', null, string[] $numbers, int[] $job_ids )
 *
 * $numbers are the invoice and estimate numbers the asker knows of the work, $job_ids its jobs (either may be empty). The
 * answer is null, or the newest receipt that fits, an approved one before a draft:
 *
 *   id         the receipt
 *   approved   it is approved as it stands now
 *   signed     somebody approved it, or it went to the customer, at some time: also true for one that was made again since
 *              and waits for a new approval. The work it shows was done all the same.
 *   day        the day of the work, 'Y-m-d' ('' when the receipt does not say it in a way that can be read)
 *   by         who approved it last, else who made it (a user id; 0 when neither is on record)
 *
 * Nothing is changed by asking, and nothing of the customer is in the answer. A deleted receipt and a test receipt never
 * answer. A draft answers too, with approved and signed false: it proves nothing yet.
 *
 * WHOSE RECEIPT. A receipt is known by the invoices it was made from. An estimate has a number of its own, and the same
 * number can be another customer's invoice; so a receipt found by a number counts only when nothing speaks against it:
 *   1. the jobs asked about are at the receipt's house (another house: it is not theirs), else
 *   2. the estimates known by these numbers are of the receipt's customer (another customer: it is not theirs), else
 *   3. nothing is known, and the number stands.
 * An older receipt can hold only the digits of a number like INV-1001 (ZRCPT_Receipt::numbers_are_whole()): one found by
 * those counts only when 1 says that it is at the house.
 * A customer's other receipts are never offered in its place: somebody with two houses would be told of the wrong one.
 *
 * A value another callback already gave is left as it is.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Receipt_For {

	const FILTER   = 'zrcpt_receipt_for';
	const MOST     = 40; // numbers, and jobs, one question may hold
	const STATUSES = array( 'publish', 'private', 'draft' );

	public static function init(): void {
		add_filter( self::FILTER, array( __CLASS__, 'answer' ), 10, 3 );
	}

	/** The filter's own shape: see the top of this file. */
	public static function answer( $given, $numbers = array(), $job_ids = array() ) {
		if ( null !== $given ) {
			return $given;
		}
		$numbers = array_slice( ZRCPT_Guards::doc_numbers( is_array( $numbers ) ? $numbers : array() ), 0, self::MOST );
		$jobs    = array_slice( array_values( array_unique( array_filter( array_map( 'intval', is_array( $job_ids ) ? $job_ids : array() ) ) ) ), 0, self::MOST );
		$rows    = array_values( array_filter( array_map( array( 'ZRCPT_Houses', 'job_row' ), $jobs ) ) );
		$numbers = $numbers ? $numbers : self::numbers_of_jobs( $rows );
		$found   = $numbers ? self::made_for( $numbers ) : array();
		if ( ! $found ) {
			return null;
		}
		$houses    = array_values( array_filter( array_map( static function ( $r ) { return trim( (string) ( $r['customer_address'] ?? '' ) ); }, $rows ), 'strlen' ) );
		$customers = null; // asked only when the houses do not settle it
		$fits      = array();
		foreach ( $found as $id => $whole ) {
			$house = self::at_a_house_of( $id, $houses );
			if ( null === $house && $whole && null === $customers ) {
				$customers = self::customers_of( $numbers );
			}
			if ( null === $house ? $whole && self::customer_fits( $id, (array) $customers ) : $house ) {
				$fits[] = self::shape( $id );
			}
		}
		usort( $fits, static function ( $a, $b ) {
			return array( $b['approved'], $b['signed'], $b['id'] ) <=> array( $a['approved'], $a['signed'], $a['id'] );
		} );
		return $fits ? $fits[0] : null;
	}

	/**
	 * The receipts made from one of these invoices: one statement.
	 *
	 * @param string[] $numbers
	 * @return array<int,bool> receipt => found by the whole number (false: by the digits that are all it keeps)
	 */
	private static function made_for( array $numbers ): array {
		global $wpdb;
		$asked = array_values( array_unique( array_merge( $numbers, array_filter( array_map( static function ( $n ) { return (string) preg_replace( '/[^0-9]/', '', $n ); }, $numbers ), 'strlen' ) ) ) );
		$types = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );
		$marks = implode( ',', array_fill( 0, count( $asked ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $types and $marks are lists of %s, one for each value
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID AS id, n.meta_value AS number FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} n ON n.post_id = p.ID WHERE p.post_type = %s AND p.post_status IN ({$types}) AND n.meta_key IN ('_fb_doc_numbers', '_fb_doc_number') AND n.meta_value IN ({$marks}) ORDER BY p.ID DESC LIMIT 200",
			array_merge( array( ZRCPT_Receipt::POST_TYPE ), self::STATUSES, $asked )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$id    = (int) $r['id'];
			$whole = false;
			foreach ( $numbers as $n ) {
				$whole = $whole || ZRCPT_Guards::same_number( (string) $r['number'], $n );
			}
			if ( $whole || ! ZRCPT_Receipt::numbers_are_whole( $id ) ) {
				$out[ $id ] = $whole || ! empty( $out[ $id ] );
			}
		}
		return $out;
	}

	/** The invoices of these jobs' Projects, for a question that names no number. */
	private static function numbers_of_jobs( array $rows ): array {
		$out = array();
		foreach ( array_unique( array_filter( array_map( static function ( $r ) { return (string) ( $r['project_id'] ?? '' ); }, $rows ), 'strlen' ) ) as $project ) {
			if ( class_exists( 'ZJOB_Project_Refs' ) && method_exists( 'ZJOB_Project_Refs', 'all' ) ) {
				$out = array_merge( $out, (array) ZJOB_Project_Refs::all( $project, 'invoice' ) );
			}
		}
		return array_slice( ZRCPT_Guards::doc_numbers( $out ), 0, self::MOST );
	}

	/** Is the receipt's house one of these? true, false (another house for certain), or null: that cannot be told. */
	private static function at_a_house_of( int $id, array $houses ): ?bool {
		$own = trim( (string) get_post_meta( $id, '_address_full', true ) );
		$own = '' !== $own ? $own : trim( (string) get_post_meta( $id, '_address_short', true ) );
		$say = array_map( static function ( $h ) use ( $own ) { return ZRCPT_Houses::address_relation( $h, $own ); }, $houses );
		if ( in_array( 'same', $say, true ) ) {
			return true;
		}
		return $say && array( 'conflict' ) === array_values( array_unique( $say ) ) ? false : null;
	}

	/** The billing system's customers of the estimates known here by these numbers. */
	private static function customers_of( array $numbers ): array {
		$out = array();
		foreach ( class_exists( 'ZEST_Access' ) && method_exists( 'ZEST_Access', 'row_by_number' ) ? $numbers : array() as $n ) {
			$row   = ZEST_Access::row_by_number( $n );
			$out[] = trim( (string) ( $row['billing_cust_id'] ?? '' ) );
		}
		return array_values( array_unique( array_filter( $out, 'strlen' ) ) );
	}

	/** Is the receipt of one of these customers? Yes too when either side is not known. */
	private static function customer_fits( int $id, array $customers ): bool {
		$own = trim( (string) get_post_meta( $id, '_fb_customer_id', true ) );
		return '' === $own || ! $customers || in_array( $own, $customers, true );
	}

	/** One receipt, as the answer has it. */
	private static function shape( int $id ): array {
		$approved = '' !== (string) get_post_meta( $id, '_approved_at', true );
		$log      = get_post_meta( $id, '_approval_log', true );
		$log      = is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
		$sent     = '' !== (string) get_post_meta( $id, '_sent_at', true ) || '' !== (string) get_post_meta( $id, '_prev_sent_at', true );
		$by       = (int) get_post_meta( $id, '_approved_by_user_id', true );
		$by       = $by > 0 ? $by : (int) ( $log ? end( $log )['user_id'] ?? 0 : 0 );
		return array(
			'id'       => $id,
			'approved' => $approved,
			'signed'   => $approved || $log || $sent,
			'day'      => self::day( (string) get_post_meta( $id, '_install_date', true ) ),
			'by'       => $by > 0 ? $by : (int) get_post_meta( $id, '_created_by', true ),
		);
	}

	/** The day a receipt prints ("March 4th, 2026", "4th March 2026") as 'Y-m-d', or ''. PURE. */
	public static function day( string $printed ): string {
		$ts = preg_match( '/\d{4}/', $printed ) ? strtotime( $printed . ' 12:00:00 UTC' ) : false;
		return $ts ? gmdate( 'Y-m-d', $ts ) : '';
	}
}
