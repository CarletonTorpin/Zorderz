<?php
/**
 * ZPREP_Projects — what Prep asks the Jobs app about a job, and what it tells the others.
 *
 *   find()       Projects somebody may open, by a name, a street, a code or an estimate's number: for a job neither the CRM nor billing has
 *   may_open()   may this person open this Project? Jobs says; without an answer, no
 *   of_job()     the Project a lead or an estimate number belongs to, or ''
 *   refs()       what is known about a job, for zprep_cut_finished: its lead, estimate numbers, Projects and jobs
 *
 * A job that only Jobs has goes by "project:<id>" in Prep's records. A Project's id is text, never a number.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Projects {

	const PREFIX = 'project:';

	/** A job's key that is an estimate's number, with or without "est:" in front; group 1 is the number. */
	const BY_NUMBER = '/\A(?:est:)?(?!(?:est|inv|lead|remake|project):)(' . ZDZ_Doc_Number::PART . ')\z/u';

	/** A Project's id, or '' when this is not one. PURE. */
	public static function clean_id( $id ): string {
		$id = is_string( $id ) ? trim( $id ) : '';
		return preg_match( '/\A[A-Za-z0-9_-]{1,56}\z/', $id ) ? $id : '';
	}

	/** The Project a job key names, or ''. PURE. */
	public static function id_of( string $job_key ): string {
		return 0 === strpos( trim( $job_key ), self::PREFIX ) ? self::clean_id( substr( trim( $job_key ), strlen( self::PREFIX ) ) ) : '';
	}

	/** May $uid open this Project? Jobs' own rule; no when Jobs cannot say. */
	public static function may_open( int $uid, string $pid ): bool {
		return null !== self::open( $uid, $pid );
	}

	/** The Project, for somebody who may open it, else null. */
	private static function open( int $uid, string $pid ): ?array {
		$pid = self::clean_id( $pid );
		if ( '' === $pid || $uid <= 0 || ! class_exists( 'ZJOB_Notes_Anchor' ) || ! method_exists( 'ZJOB_Notes_Anchor', 'open_for' ) ) {
			return null;
		}
		try {
			$o = ZJOB_Notes_Anchor::open_for( $uid, $pid );
			return is_array( $o ) && is_array( $o[0] ?? null ) && $pid === (string) ( $o[0]['id'] ?? '' ) ? $o[0] : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** Whose test a Project is (an account in Privacy View), as Jobs has it marked; 0: an ordinary one, or Jobs cannot say. */
	public static function test_of( string $pid ): int {
		try {
			return class_exists( 'Zjob_Project_PV_Test' ) && method_exists( 'Zjob_Project_PV_Test', 'of' ) ? max( 0, (int) Zjob_Project_PV_Test::of( $pid ) ) : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Projects these words name, for $uid, as jobs Prep can open: [ { job_key, number, customer, address, code } ]. A Project made
	 * from an estimate goes by that estimate's number, as everywhere else in Prep; any other by its own id.
	 */
	public static function find( string $words, int $uid ): array {
		$words = trim( $words );
		$ids   = array();
		$by_no = preg_match( '/\d/', $words ) ? self::of_job( 0, $words ) : ''; // Jobs itself searches by names, streets and codes
		try {
			if ( class_exists( 'ZJOB_Part_Stage' ) && method_exists( 'ZJOB_Part_Stage', 'search' ) ) {
				$ids = array_column( (array) ZJOB_Part_Stage::search( $words, $uid, 10 ), 'id' );
			} elseif ( class_exists( 'ZJOB_Notes_Anchor' ) && method_exists( 'ZJOB_Notes_Anchor', 'find_projects' ) ) {
				$ids = array_column( (array) ZJOB_Notes_Anchor::find_projects( null, $uid, $words ), 'id' );
			}
		} catch ( \Throwable $e ) {
			$ids = array();
		}
		$out = array();
		foreach ( array_unique( array_merge( '' !== $by_no ? array( $by_no ) : array(), array_map( 'strval', $ids ) ) ) as $pid ) {
			$p = self::open( $uid, (string) $pid );
			if ( ! $p ) {
				continue;
			}
			$number = self::estimate_number( (string) $p['id'] );
			$key    = '' !== $number ? 'est:' . $number : self::PREFIX . $p['id'];
			if ( isset( $out[ $key ] ) ) {
				continue; // two Projects of one estimate are one job here
			}
			$out[ $key ] = array(
				'job_key'  => $key,
				'number'   => $number,
				'customer' => trim( (string) ( $p['customer_name'] ?? '' ) ) ?: trim( (string) ( $p['customer_business'] ?? '' ) ),
				'address'  => trim( (string) ( $p['customer_address'] ?? '' ) ),
				'code'     => (string) ( $p['human_code'] ?? '' ),
			);
		}
		return array_values( $out );
	}

	/** The number of the estimate a Project was made from, or ''. */
	private static function estimate_number( string $pid ): string {
		if ( ! class_exists( 'Zjob_Project_Refs' ) || ! method_exists( 'Zjob_Project_Refs', 'get' ) ) {
			return '';
		}
		$id = (int) Zjob_Project_Refs::get( $pid, 'estimate' );
		$t  = self::estimates();
		if ( $id <= 0 || '' === $t ) {
			return '';
		}
		global $wpdb;
		$n = (string) $wpdb->get_var( $wpdb->prepare( "SELECT doc_number FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the Estimates app's own table name; the id is a placeholder.
		return ZDZ_Doc_Number::clean( $n );
	}

	/** The Estimates app's table, or '' without that app. */
	private static function estimates(): string {
		return class_exists( 'ZEST_DB' ) && is_callable( array( 'ZEST_DB', 'estimates_table' ) ) ? (string) ZEST_DB::estimates_table() : '';
	}

	/** The Project of a job in Prep: by its key, its estimate number, or its lead. '' when none is known. */
	public static function of_job( int $lead_id, string $source_job ): string {
		$pid = self::id_of( $source_job );
		if ( '' !== $pid ) {
			return $pid;
		}
		if ( ! class_exists( 'Zjob_Project' ) || ! method_exists( 'Zjob_Project', 'find_by_origin' ) ) {
			return '';
		}
		try {
			$number = preg_match( self::BY_NUMBER, trim( $source_job ), $m ) ? $m[1] : '';
			$t      = self::estimates();
			if ( '' !== $number && '' !== $t ) {
				global $wpdb;
				$id  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE doc_number = %s ORDER BY ( doc_type = 'estimate' ) DESC, id ASC LIMIT 1", $number ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the Estimates app's own table name; the number is a placeholder.
				$pid = $id > 0 ? (string) Zjob_Project::find_by_origin( 'estimate', (string) $id ) : '';
			}
			if ( '' === $pid && $lead_id > 0 ) {
				$pid = (string) Zjob_Project::find_by_origin( 'lead', (string) $lead_id );
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return self::clean_id( $pid );
	}

	/**
	 * What is known about a job, for the apps that are told its cut list is done.
	 *
	 * @return array{job_key:string,lead_id:int,estimate_numbers:string[],invoice_numbers:string[],project_ids:string[],job_ids:int[]}
	 */
	public static function refs( int $lead_id, string $source_job, string $card_ref = '' ): array {
		$out = array( 'job_key' => '', 'lead_id' => max( 0, $lead_id ), 'estimate_numbers' => array(), 'invoice_numbers' => array(), 'project_ids' => array(), 'job_ids' => array() );
		foreach ( array_merge( explode( ',', $source_job ), array( $card_ref ) ) as $key ) { // several jobs on one sheet come as one, with commas
			if ( preg_match( self::BY_NUMBER, trim( $key ), $m ) ) {
				$out['estimate_numbers'][] = $m[1];
			} elseif ( 0 === strpos( trim( $key ), 'inv:' ) ) {
				$out['invoice_numbers'][] = substr( trim( $key ), 4 );
			}
		}
		$out['estimate_numbers'] = array_values( array_unique( $out['estimate_numbers'] ) );
		$out['invoice_numbers']  = array_values( array_unique( $out['invoice_numbers'] ) );
		$out['job_key']          = class_exists( 'ZPREP_Cut_State' ) ? ZPREP_Cut_State::resolve_job_key( $lead_id, $source_job ) : '';
		$pid                     = self::of_job( $lead_id, $source_job );
		if ( '' !== $pid ) {
			$out['project_ids'][] = $pid;
			try {
				foreach ( class_exists( 'Zjob_Project' ) && method_exists( 'Zjob_Project', 'jobs_for' ) ? (array) Zjob_Project::jobs_for( $pid ) : array() as $j ) {
					$id = (int) ( is_array( $j ) ? ( $j['id'] ?? 0 ) : 0 );
					if ( $id > 0 && 'cancelled' !== (string) ( $j['status'] ?? '' ) ) {
						$out['job_ids'][] = $id;
					}
				}
			} catch ( \Throwable $e ) {
				$out['job_ids'] = array();
			}
		}
		return $out;
	}
}
