<?php
/**
 * ZJOB_Lead_Source — where a job's customer came from.
 *
 * WHERE IT IS KEPT. On the customer's own lead in the CRM, where every report can count it; the job keeps a copy, so that no
 * page waits for the CRM. A business without a CRM, and a job without a lead, keeps it on the job alone, from the business's
 * own list (ZJOB_Rules::sources()). Nothing here measures what an advertisement brought: it says what somebody wrote down.
 *
 * BY ITSELF. The copy of the billing system often knows it already, for the job's estimate. Else the lead is asked once, when
 * somebody opens the job: the page is there first, and the answer comes after it. "None" is an answer and is kept; a CRM that
 * does not answer is asked again an hour later.
 *
 * WHO. Whoever may work on the job (ZJOB_Job_Sheet::gate()).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Lead_Source {

	const WAIT = 3600; // a CRM that did not answer is left alone this long

	public static function init(): void {
		add_action( 'wp_ajax_zjob_job_source', array( __CLASS__, 'ajax_ask' ) );
		add_action( 'wp_ajax_zjob_job_sources', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_zjob_job_source_set', array( __CLASS__, 'ajax_set' ) );
		// No _nopriv variants.
	}

	/** What the billing system's copy on this site says of the job's estimate, or ''. */
	private static function from_copy( ?array $estimate ): string {
		$id = $estimate ? (string) ( $estimate['billing_doc_id'] ?? '' ) : '';
		return '' !== $id && class_exists( 'ZJOB_Billing_Copy' ) ? ZJOB_Billing_Copy::source_of( $id ) : '';
	}

	private static function lead_of( array $job ): int {
		return max( 0, (int) ( $job['parent_lead_id'] ?? 0 ) ); // the customer's; the job's own lead is work inside the business
	}

	/** Can it be written on the customer's lead? */
	private static function to_crm( array $job ): bool {
		return self::lead_of( $job ) > 0 && class_exists( 'ZJOB_CRM' ) && ZJOB_CRM::available();
	}

	/**
	 * What the opened job says without asking anybody: { source, more, ask, can }. `ask`: the lead was never asked and may be
	 * now (zjob_job_source); `can`: this job's source can be chosen.
	 */
	public static function known( array $job, ?array $estimate ): array {
		$crm    = self::to_crm( $job );
		$source = trim( (string) ( $job['lead_source'] ?? '' ) );
		$more   = trim( (string) ( $job['lead_source_more'] ?? '' ) );
		if ( '' === $source ) {
			$source = self::from_copy( $estimate );
			$more   = '';
		}
		return array(
			'source' => $source,
			'more'   => $more,
			'ask'    => '' === $source && $crm && empty( $job['lead_source_at'] ) && ! get_transient( 'zjob_source_wait_' . self::lead_of( $job ) ),
			'can'    => $crm || (bool) ZJOB_Rules::sources(),
		);
	}

	private static function keep( int $job, string $source, string $more ): void {
		global $wpdb;
		$cut = static function ( string $s, int $n ): string {
			return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n, 'UTF-8' ) : substr( $s, 0, $n );
		};
		$wpdb->update( ZJOB_DB::table(), array( 'lead_source' => $cut( $source, 80 ), 'lead_source_more' => $cut( $more, 191 ), 'lead_source_at' => current_time( 'mysql', true ) ), array( 'id' => $job ), array( '%s', '%s', '%s' ), array( '%d' ) );
	}

	/** Ask the customer's lead, once. @return array{source:string,more:string} */
	public static function ask( array $job ): array {
		$none = array( 'source' => '', 'more' => '' );
		$lead = self::lead_of( $job );
		$wait = 'zjob_source_wait_' . $lead;
		if ( '' !== trim( (string) ( $job['lead_source'] ?? '' ) ) ) {
			return array( 'source' => (string) $job['lead_source'], 'more' => (string) ( $job['lead_source_more'] ?? '' ) );
		}
		if ( ! empty( $job['lead_source_at'] ) || ! self::to_crm( $job ) || get_transient( $wait ) || ( class_exists( 'Zdz_Service_Breaker' ) && Zdz_Service_Breaker::is_open( ZJOB_Job_Stage::SERVICE ) ) ) {
			return $none;
		}
		$r = ZJOB_CRM::provider()->lead_source( $lead );
		if ( empty( $r['ok'] ) && 'not_found' !== ( $r['error'] ?? '' ) ) {
			set_transient( $wait, 1, self::WAIT );
			return $none;
		}
		self::keep( (int) $job['id'], (string) ( $r['source'] ?? '' ), (string) ( $r['more'] ?? '' ) );
		if ( '' !== (string) ( $r['source'] ?? '' ) ) {
			/* translators: %s: where a customer came from */
			ZJOB_Handoff::record_event( (int) $job['id'], 'job_lead_source', 0, sprintf( __( 'Came from: %s.', 'zorderz' ), (string) $r['source'] ), array( 'source' => (string) $r['source'], 'lead_id' => $lead ) );
		}
		return array( 'source' => (string) ( $r['source'] ?? '' ), 'more' => (string) ( $r['more'] ?? '' ) );
	}

	/** The names to choose from, and where the choice is written: { names, crm }. */
	public static function names( array $job ): array {
		$names = self::to_crm( $job ) ? array_values( ZJOB_CRM::provider()->lead_sources() ) : array();
		return $names ? array( 'names' => $names, 'crm' => true ) : array( 'names' => ZJOB_Rules::sources(), 'crm' => false );
	}

	/** Write down where a customer came from. @return array{ok:bool,error:string,source:string,said:string} */
	public static function set( array $job, string $name, int $uid ): array {
		$no   = static function ( string $why ): array { return array( 'ok' => false, 'error' => $why, 'source' => '', 'said' => '' ); };
		$name = trim( $name );
		$from = self::names( $job );
		if ( ! in_array( $name, $from['names'], true ) ) {
			return $no( $from['names'] ? 'unknown_source' : 'no_sources' );
		}
		if ( $from['crm'] ) {
			$r = ZJOB_CRM::provider()->set_lead_source( self::lead_of( $job ), $name );
			if ( empty( $r['ok'] ) ) {
				return $no( (string) ( $r['error'] ?? 'write_failed' ) );
			}
		}
		self::keep( (int) $job['id'], $name, '' );
		/* translators: %s: where a customer came from */
		ZJOB_Handoff::record_event( (int) $job['id'], 'job_lead_source', $uid, sprintf( __( 'Wrote down where the customer came from: %s.', 'zorderz' ), $name ), array( 'source' => $name, 'crm' => $from['crm'] ) );
		return array( 'ok' => true, 'error' => '', 'source' => $name, 'said' => $from['crm'] ? __( 'Saved, and written on the customer\'s lead in the CRM.', 'zorderz' ) : __( 'Saved.', 'zorderz' ) );
	}

	/* ── requests ───────────────────────────────────────────────────────────────────────────────────────── */

	/** POST zjob_job_source { nonce, id } -> { source, more }. */
	public static function ajax_ask(): void {
		list( , $job ) = ZJOB_Job_Sheet::gate();
		wp_send_json_success( self::ask( $job ) );
	}

	/** POST zjob_job_sources { nonce, id } -> { names, crm }. */
	public static function ajax_list(): void {
		list( , $job ) = ZJOB_Job_Sheet::gate();
		wp_send_json_success( self::names( $job ) );
	}

	/** POST zjob_job_source_set { nonce, id, source } -> { source, message }. */
	public static function ajax_set(): void {
		list( $uid, $job ) = ZJOB_Job_Sheet::gate();
		$r = self::set( $job, isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : '', $uid ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in ZJOB_Job_Sheet::gate() above.
		if ( ! $r['ok'] ) {
			$said = array(
				'unknown_source' => __( 'That name is not in the list any more. Open the list again.', 'zorderz' ),
				'no_sources'     => __( 'There is no list to choose from. An administrator can write one in Settings → Zorderz Jobs.', 'zorderz' ),
				'not_applied'    => __( 'The CRM took the answer and did not keep it, so nothing was saved.', 'zorderz' ),
			);
			wp_send_json_error( array( 'message' => $said[ $r['error'] ] ?? __( 'The CRM did not answer, so nothing was saved. Try again later.', 'zorderz' ) ), 409 );
		}
		wp_send_json_success( array( 'source' => $r['source'], 'message' => $r['said'] ) );
	}
}
