<?php
/**
 * ZPREP_Job_Desk — a customer's job on the page: how a card without a CRM lead opens, the sizes typed for a job, the colour
 * it is cut in, and what is done with it here (printed, finished, kept in the list).
 *
 * A CARD THAT CAME FROM BILLING names an estimate or an invoice. The two are numbered apart, so the number alone says
 * nothing: open_card() goes by the document itself. Its lead is one that is surely this job's (the finished cut was sent to
 * it from this card, or its measurements name the estimate); leads that only carry the customer's name are offered, never
 * opened by themselves; and without a lead the job opens from billing, with the sizes typed or photographed here
 * (ZPREP_Job_Sizes).
 *
 * WHO. Every request here passes ZPREP_Dashboard::guard() and the job's own rule (enforce_job_scope()), and none takes the
 * shared device. None of them is on the list of an account in Privacy View, so for it each is refused before it runs.
 *
 * FINISHED. When a customer's cut list is done, the other apps are told once:
 *
 *     do_action( 'zprep_cut_finished', array $refs, int $user_id )
 *
 * with $refs as ZPREP_Projects::refs() makes them: { job_key, lead_id, estimate_numbers, invoice_numbers, project_ids,
 * job_ids }. Never for a test, and never for the shop's own orders and remakes.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Job_Desk {

	/** @var callable|null billing's two lists in place of ZPREP_Billing's (the suites): [ approved, invoices ], or null. */
	public static $lists = null;

	public static function init(): void {
		add_action( 'wp_ajax_zprep_job_sizes_save', array( __CLASS__, 'ajax_save_sizes' ) );
		add_action( 'wp_ajax_zprep_job_photo_read', array( __CLASS__, 'ajax_read_photo' ) );
		add_action( 'wp_ajax_zprep_mark_printed', array( __CLASS__, 'ajax_mark_printed' ) );
		add_action( 'wp_ajax_zprep_keep_in_queue', array( __CLASS__, 'ajax_keep' ) );
		add_action( 'wp_ajax_zprep_remake_customer', array( __CLASS__, 'ajax_remake_customer' ) );
		add_action( 'zprep_cut_state_changed', array( __CLASS__, 'cut_changed' ), 10, 3 );
	}

	/* ================================================================
	 * WHAT THE PAGE SENDS
	 * ================================================================ */

	/** Prep's own guard, and never the shared device, whatever apps it was given: what is done here is written down under a name. */
	private static function guard(): void {
		ZPREP_Dashboard::guard();
		if ( ZPREP_Assignments::is_shared_device( (int) get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'zorderz' ) ), 403 );
		}
	}

	private static function text( string $key, int $most = 191 ): string {
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ), 0, $most ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only in requests whose handler has passed ZPREP_Dashboard::guard().
	}

	/** One document's number, or ''. PURE. */
	private static function number( string $n ): string {
		$n = trim( $n );
		return preg_match( '/\A[^\x00-\x1F<>"\'\\\\]{1,64}\z/u', $n ) ? $n : '';
	}

	/** The card a request is about: { number, invoice, key }; key '' when none was sent. */
	public static function posted_card(): array {
		$n   = self::number( self::text( 'card_ref', 64 ) );
		$inv = '1' === self::text( 'card_invoice', 1 );
		return array( 'number' => $n, 'invoice' => $inv, 'key' => '' === $n ? '' : ( $inv ? 'inv:' : 'est:' ) . $n );
	}

	/** The job a request is about, refused here when it is not this person's: [ lead id, source job ]. */
	private static function posted_job(): array {
		$lead = max( 0, (int) self::text( 'lead_id', 20 ) );
		$src  = self::text( 'source_job', 64 );
		ZPREP_Dashboard::enforce_job_scope( $lead, $src );
		return array( $lead, $src );
	}

	/* ================================================================
	 * A CARD OR A NUMBER, WITHOUT A LEAD
	 * ================================================================ */

	/** Billing's two lists as the queue reads them, each kept a minute; null without a billing connection. */
	private static function lists(): ?array {
		if ( null !== self::$lists ) {
			return call_user_func( self::$lists );
		}
		$b = new ZPREP_Billing();
		return $b->is_ready() ? array( $b->list_approved_queue_estimates( ZPREP_Match_Desk::lookback_days() ), $b->list_recent_queue_invoices() ) : null;
	}

	/**
	 * The billing document of a card: { name, customer_id, estimate (the number of the estimate behind it, or ''), estimate_id,
	 * invoice }, or null when the lists do not hold it. PURE.
	 */
	public static function document( array $card, array $approved, array $invoices ): ?array {
		$numbers = array();
		foreach ( $approved as $e ) {
			if ( ! $card['invoice'] && $card['number'] === (string) ( $e['estimate_number'] ?? '' ) ) {
				return array( 'name' => (string) ( $e['customer_name'] ?? '' ), 'customer_id' => (string) ( $e['customer_id'] ?? '' ), 'estimate' => $card['number'], 'estimate_id' => (string) ( $e['estimate_id'] ?? '' ), 'invoice' => '' );
			}
			$numbers[ (string) ( $e['estimate_id'] ?? '' ) ] = (string) ( $e['estimate_number'] ?? '' );
		}
		foreach ( $card['invoice'] ? $invoices : array() as $v ) {
			if ( $card['number'] === (string) ( $v['invoice_number'] ?? '' ) ) {
				$id = (string) ( $v['estimateid'] ?? '' );
				return array( 'name' => (string) ( $v['customer_name'] ?? '' ), 'customer_id' => (string) ( $v['customer_id'] ?? '' ), 'estimate' => '' !== $id ? (string) ( $numbers[ $id ] ?? '' ) : '', 'estimate_id' => $id, 'invoice' => $card['number'] );
			}
		}
		return null;
	}

	/** The key a job from billing goes by: its estimate's number, else its invoice's. PURE. */
	private static function key_of( array $doc ): string {
		return '' !== $doc['estimate'] ? $doc['estimate'] : 'inv:' . $doc['invoice'];
	}

	/** A document as one of the matches a look-up answers with. PURE. */
	private static function as_match( array $doc ): array {
		return array(
			'type'           => '' !== $doc['invoice'] ? 'invoice' : 'estimate',
			'id'             => $doc['estimate_id'],
			'number'         => $doc['estimate'],
			'invoice_number' => $doc['invoice'],
			'customer_id'    => $doc['customer_id'],
			'customer_name'  => $doc['name'],
			'job_key'        => self::key_of( $doc ),
		);
	}

	/** Matches as the page is sent them: each with its install date, by its estimate number (a billing record names no CRM lead). */
	public static function matches( array $found, int $viewer ): array {
		$out = array();
		foreach ( $found as $m ) {
			if ( is_array( $m ) ) {
				$m['install_fallback'] = ZPREP_Install_Date::for_reference( 0, (string) ( $m['number'] ?? '' ), $viewer );
				$out[]                 = $m + array( 'job_key' => (string) ( $m['number'] ?? '' ) );
			}
		}
		return $out;
	}

	/** Recent invoices of this number, for a search that is one: those of an estimate already found are left out. */
	public static function invoices_numbered( ZPREP_Billing $b, string $query, int $viewer, array $found ): array {
		$n = ZDZ_Doc_Number::bare( $query );
		if ( '' === $n || ( ctype_digit( $n ) && ( strlen( $n ) < 3 || strlen( $n ) > 9 ) ) ) {
			return array();
		}
		$doc = self::document( array( 'number' => $n, 'invoice' => true ), $b->list_approved_queue_estimates( ZPREP_Match_Desk::lookback_days() ), $b->list_recent_queue_invoices() );
		if ( ! $doc || ( '' !== $doc['estimate_id'] && in_array( $doc['estimate_id'], array_map( 'strval', array_column( $found, 'id' ) ), true ) ) ) {
			return array();
		}
		$left_out = 0;
		return ZPREP_Test_Jobs::estimates( array( self::as_match( $doc ) ), $viewer, $left_out );
	}

	/** Projects of the Jobs app these words name, as matches: for a job neither the CRM nor billing has. */
	public static function projects( string $query, int $viewer ): array {
		$out = array();
		foreach ( ZPREP_Projects::find( $query, $viewer ) as $p ) {
			$out[] = array(
				'type'            => 'project',
				'number'          => $p['number'],
				'customer_name'   => $p['customer'],
				'customer_detail' => array( 'name' => $p['customer'], 'address' => $p['address'] ),
				'code'            => $p['code'],
				'job_key'         => '' !== $p['number'] ? $p['number'] : $p['job_key'],
			);
		}
		return self::matches( $out, $viewer );
	}

	/**
	 * The job behind a card of the list that has no lead of its own: what ajax_lookup() answers with, or null.
	 *
	 * @param bool $mine_only this person works only the jobs given to them: nothing is offered to pick from.
	 */
	public static function open_card( array $card, ZPREP_Crm $crm, int $viewer, bool $mine_only ): ?array {
		$lists = self::lists();
		$doc   = $lists ? self::document( $card, $lists[0], $lists[1] ) : null;
		if ( ! $doc ) {
			return null;
		}
		$left_out = 0;
		if ( ! ZPREP_Test_Jobs::keep( array( $doc ), static function ( array $d ): array { return array( 0, $d['estimate_id'], '' ); }, $viewer, false, $left_out ) ) {
			return null;
		}
		$leads = array();
		$sure  = false;
		if ( $crm->is_ready() ) {
			$lead = self::own_lead( $crm, $card, $doc );
			$sure = null !== $lead;
			if ( $lead ) {
				$leads = array( $lead );
			} elseif ( ! $mine_only && '' !== $doc['name'] ) {
				$leads = array_values( array_filter( $crm->find_all_leads_for_query( $doc['name'] ), static function ( $l ) use ( $doc ) { return self::may_be_its_lead( $l, $doc ); } ) );
			}
			$leads = ZPREP_Test_Jobs::leads( $leads, $viewer, $left_out );
		}
		$from = array( 'bill_name' => $doc['name'], 'card' => $card );
		if ( $leads && $sure ) {
			return ZPREP_Dashboard::leads_found( $crm, $leads, $doc['name'], $viewer ) + $from;
		}
		$client = '' !== $doc['customer_id'] && null === self::$lists ? ( new ZPREP_Billing() )->get_client( $doc['customer_id'] ) : null;
		$match  = self::as_match( $doc ) + ( $client ? array( 'customer_detail' => $client ) : array() );
		$match  = self::matches( array( $match ), $viewer );
		if ( $leads ) { // the customer's name alone does not make one of these the job: a person picks, or goes on without one
			return ZPREP_Dashboard::leads_found( $crm, $leads, $doc['name'], $viewer, false ) + $from + array( 'or' => $match[0] );
		}
		return array( 'source' => 'billing', 'query' => $doc['name'], 'matches' => $match ) + $from;
	}

	/** The lead that is surely this document's job, or null. */
	private static function own_lead( ZPREP_Crm $crm, array $card, array $doc ): ?array {
		$sent = ZPREP_Marks::of( ZPREP_Marks::SENT, ZPREP_Marks::keys( 0, $doc['estimate'], $doc['invoice'] ) );
		$ids  = array_merge( array_column( $sent, 'lead_id' ), array( ZPREP_Match_Desk::lead_of( $card['number'], $doc['estimate'] ) ) );
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			$lead = $crm->get_lead_by_id( $id );
			if ( is_array( $lead ) && self::may_be_its_lead( $lead, $doc ) ) {
				return $lead;
			}
		}
		return '' !== $doc['estimate'] ? $crm->find_lead_by_estimate_number( $doc['estimate'] ) : null;
	}

	/** Is a lead that a search for this customer's number found really theirs? Its measurements name the number, or its name is the customer's. */
	public static function lead_fits( array $lead, array $customer ): bool {
		$t    = static function ( string $k ) use ( $customer ): string { return is_scalar( $customer[ $k ] ?? '' ) ? trim( (string) ( $customer[ $k ] ?? '' ) ) : ''; };
		$name = $t( 'name' );
		return ( '' === $t( 'estimate_number' ) && '' === $name ) || self::may_be_its_lead( $lead, array( 'name' => $name, 'estimate' => $t( 'estimate_number' ) ) );
	}

	/** Can this lead be this document's job? The same customer's, and its measurements name no other estimate. */
	private static function may_be_its_lead( array $lead, array $doc ): bool {
		$block = ZPREP_Notes::pick_block( (array) ( $lead['notes'] ?? array() ) );
		$named = ZPREP_Notes::reads_as_block( $block ) ? ZPREP_Notes::block_number( $block ) : '';
		if ( '' !== $named && '' !== $doc['estimate'] ) {
			return $named === $doc['estimate'];
		}
		return ZPREP_Dashboard::same_customer( $doc['name'], '', (string) ( $lead['meta']['customer'] ?? '' ), '' );
	}

	/* ================================================================
	 * THE COLOUR
	 * ================================================================ */

	/**
	 * The colour this job is cut in when nobody picks one now: ZPREP_Colors::settle() on what its newest invoice or estimate
	 * says and on what was picked for it before. From the lists already kept; without billing, from the second alone.
	 */
	public static function color_for( int $lead, string $source_job, array $customer, array $card ): array {
		$paper = null;
		$names = array_filter( explode( ',', $source_job ), 'strlen' );
		try {
			$lists = 1 === count( $names ) && class_exists( 'ZPREP_Colors' ) && ZPREP_Settings::rolls() ? self::lists() : null; // several jobs on one sheet have no one paper
			if ( $lists ) {
				$inv  = 0 === strpos( $source_job, 'inv:' );
				$job  = array( 'estimate_number' => $inv ? substr( $source_job, 4 ) : $source_job );
				if ( $inv ) {
					$doc  = self::document( array( 'number' => $job['estimate_number'], 'invoice' => true ), $lists[0], $lists[1] );
					$job += array( 'billing_source' => 'invoice', 'billing_estimateid' => $doc['estimate_id'] ?? '' );
				}
				$paper = ZPREP_Billing_Chain::apply( array( $job ), $lists[0], $lists[1] )['jobs'][0]['paper_color'] ?? null;
			}
		} catch ( \Throwable $e ) {
			error_log( '[Zorderz Prep] the colour on the paper was not read: ' . get_class( $e ) );
		}
		$name = is_scalar( $customer['name'] ?? '' ) ? (string) ( $customer['name'] ?? '' ) : '';
		$cid  = is_scalar( $customer['customer_id'] ?? '' ) ? (string) ( $customer['customer_id'] ?? '' ) : '';
		$before = ZPREP_Plan_Preview::picked_for( $name, $cid, $card['number'], $source_job, $lead );
		return ZPREP_Colors::settle( is_array( $paper ) ? $paper : null, $before['color'] ) + array( 'grade' => ZPREP_Grades::known( $before['grade'] ) );
	}

	/* ================================================================
	 * TYPED SIZES
	 * ================================================================ */

	/** May this person type the sizes of this job? Whoever works it, unless jobs wait for the office's check: its notes decide then. */
	public static function may_type( int $lead, string $source_job ): bool {
		$key = ZPREP_Cut_State::default_job_key( $lead, $source_job );
		return '' !== $key && 0 !== strpos( $key, 'remake:' ) && false === strpos( $key, ',' ) && ! ZPREP_Match_Desk::strict();
	}

	/** What opening a job answers when its sizes were typed here: its rows, ready to plan, and who gave them. No Ai reads them. */
	public static function typed_reply( array $typed, int $lead, string $source_job, array $customer ): array {
		$note  = ZPREP_Job_Sizes::note_of( $typed );
		$check = array( 'typed' => true ) + ZPREP_Match_Desk::open( array( $note ), $lead, $customer );
		$rows  = ZPREP_Match_Desk::read( $check, array( 'measurements' => ZPREP_Job_Sizes::measurements( $typed['rows'], ZPREP_Settings::default_color() ) ) );
		if ( isset( $rows['measurements'] ) && is_array( $rows['measurements'] ) ) {
			$rows['measurements'] = ZPREP_Grades::mark( $rows['measurements'] );
		}
		return ZPREP_Match_Desk::reply( $check, array(
			'lead_id'             => $lead,
			'raw_note'            => $note,
			'parse_input'         => $note,
			'applied_adjustments' => false,
			'note_count'          => 0,
			'parsed'              => $rows,
			'ai'                  => null,
			'typed'               => ZPREP_Job_Sizes::for_page( $typed ),
			'can_type'            => self::may_type( $lead, $source_job ),
			'bring'               => ZPREP_Bring::for_notes( array( $note ) ),
			'cut_color'           => self::color_for( $lead, $source_job, $customer, self::posted_card() ),
		) );
	}

	/** Save the sizes somebody typed, or read from a photo and compared. */
	public static function ajax_save_sizes(): void {
		self::guard();
		list( $lead, $src ) = self::posted_job();
		$uid = (int) get_current_user_id();
		if ( ! self::may_type( $lead, $src ) ) {
			wp_send_json_error( array( 'message' => __( 'The sizes of this job cannot be typed here.', 'zorderz' ) ), 403 );
		}
		$photo = 'photo' === self::text( 'source', 10 );
		if ( $photo && '1' !== self::text( 'photo_checked', 1 ) ) { // numbers read from a photo are cut from only once a person has compared them
			wp_send_json_error( array( 'message' => __( 'These sizes were read from a photo. Check each one against the photo, tick that you did, then save.', 'zorderz' ) ) );
		}
		$raw = json_decode( isset( $_POST['rows'] ) ? (string) wp_unslash( $_POST['rows'] ) : '', true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in ZPREP_Dashboard::guard() above; each row is validated and cast in ZPREP_Remakes::normalize_pieces().
		$is  = ZPREP_Job_Sizes::check( $raw, ZPREP_Settings::roll_colors(), static function ( string $kind ): bool {
			return is_array( ZPREP_Settings::default_dimensions_for( $kind ) );
		} );
		if ( '' !== $is['error'] ) {
			wp_send_json_error( array( 'message' => $is['error'] ) );
		}
		$test = ZPREP_Test_Jobs::of_job( $lead, $src ) > 0;
		$res  = ZPREP_Job_Sizes::save( array( 'lead_id' => $lead, 'source_job' => ZPREP_Test_Jobs::book( $lead, $src ), 'customer' => self::text( 'customer_name' ) ), $is['rows'], self::text( 'version', 64 ), $photo, $uid, ! $test );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['message'], 'typed' => ZPREP_Job_Sizes::for_page( $res['row'] ), 'stale' => true ) );
		}
		if ( ! $test ) {
			zprep_usage( 'sizes_saved', $lead );
		}
		wp_send_json_success( array( 'typed' => ZPREP_Job_Sizes::for_page( $res['row'] ), 'noted' => $res['noted'] ) );
	}

	/** A photo of the sheet a customer's sizes are written on -> rows, for whoever works the job to compare. Nothing is saved. */
	public static function ajax_read_photo(): void {
		self::guard();
		if ( ZPREP_Photo_Order::excluded( (int) get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account cannot read a photo here.', 'zorderz' ) ), 403 );
		}
		list( $lead, $src ) = self::posted_job();
		if ( ! self::may_type( $lead, $src ) ) {
			wp_send_json_error( array( 'message' => __( 'The sizes of this job cannot be typed here.', 'zorderz' ) ), 403 );
		}
		ZPREP_Photo_Desk::read_order( __( 'Type the sizes instead.', 'zorderz' ) );
	}

	/* ================================================================
	 * PRINTED, KEPT, FINISHED
	 * ================================================================ */

	/** Remember that a job's cut sheets were printed: a paid job whose sheets are printed leaves the list later (ZPREP_Queue). */
	public static function ajax_mark_printed(): void {
		self::guard();
		list( $lead, $src ) = self::posted_job();
		$card = self::posted_card();
		$uid  = (int) get_current_user_id();
		if ( 0 === strpos( $src, 'remake:' ) ) {
			wp_send_json_success( array( 'recorded' => 0 ) ); // the shop's own job says itself when it is cut
		}
		// A test's print is recorded under its lead alone, never under a number that a real card has, and it is counted nowhere.
		$test = ZPREP_Test_Jobs::of_job( $lead, $src ) > 0;
		if ( $test ) {
			$keys = ZPREP_Marks::keys( $lead, '' );
		} else {
			$keys = array();
			foreach ( explode( ',', $src ) as $one ) { // several jobs on one sheet: each of them was printed
				$keys = array_merge( $keys, ZPREP_Marks::keys( 0, trim( $one ) ) );
			}
			if ( '' !== $card['key'] && 'assignee' !== ZPREP_Dashboard::queue_mode( $uid ) ) {
				$keys[] = $card['key'];
			}
			$keys = $keys ? array_values( array_unique( $keys ) ) : ZPREP_Marks::keys( $lead, '' );
		}
		foreach ( $keys as $key ) {
			ZPREP_Marks::set( ZPREP_Marks::PRINTED, $key, $uid, $lead, $src );
		}
		if ( $keys && ! $test ) {
			zprep_usage( 'cut_sheets_printed', $lead );
		}
		wp_send_json_success( array( 'recorded' => count( $keys ) ) );
	}

	/** Put a paid job that left the list back in it. Not for somebody who works only the jobs given to them. */
	public static function ajax_keep(): void {
		self::guard();
		$uid = (int) get_current_user_id();
		if ( 'assignee' === ZPREP_Dashboard::queue_mode( $uid ) || ZPREP_Match_Desk::strict( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'You can only work the jobs assigned to you.', 'zorderz' ) ), 403 );
		}
		$key = ZPREP_Marks::clean_key( self::text( 'key', 80 ) );
		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'No job was named.', 'zorderz' ) ) );
		}
		ZPREP_Marks::set( ZPREP_Marks::KEPT, $key, $uid );
		wp_send_json_success( array( 'kept' => $key ) );
	}

	/**
	 * A customer's cut list is done: note which card it came from, so that this card leaves the list too, and tell the other
	 * apps, once.
	 */
	public static function finished( int $lead, string $source_job, array $card, int $uid ): void {
		$key = ZPREP_Cut_State::resolve_job_key( $lead, $source_job );
		if ( '' === $key || 0 === strpos( $key, 'remake:' ) || ZPREP_Test_Jobs::of_job( $lead, $source_job ) > 0 ) {
			return;
		}
		if ( '' !== $card['key'] && ZPREP_Dashboard::job_scope_allows( $uid, 0, $card['key'] ) ) { // nobody takes a card out of the list that is not theirs to work
			ZPREP_Marks::set( ZPREP_Marks::SENT, $card['key'], $uid, $lead, $source_job );
		}
		$first = false;
		foreach ( explode( ',', $source_job ) as $one ) {
			$one   = trim( $one );
			$first = ZPREP_Marks::set( ZPREP_Marks::FINISHED, ZPREP_Cut_State::default_job_key( $lead, $one ), $uid, $lead, $one ) || $first;
		}
		if ( class_exists( 'ZPREP_Queue_Counts' ) ) {
			ZPREP_Queue_Counts::request_refresh( $uid );
		}
		if ( ! $first ) {
			return;
		}
		try {
			/**
			 * A customer's cut list is done. Fired once for a job; again only when its cut was taken back and it is finished anew.
			 *
			 * @param array $refs    { job_key, lead_id: int, estimate_numbers: string[], invoice_numbers: string[], project_ids: string[], job_ids: int[] }:
			 *                       what is known about the job. Any of them may be empty.
			 * @param int   $user_id who said it is done.
			 */
			do_action( 'zprep_cut_finished', ZPREP_Projects::refs( $lead, $source_job, $card['key'] ), $uid );
		} catch ( \Throwable $e ) {
			error_log( '[Zorderz Prep] an app that listens to zprep_cut_finished failed: ' . get_class( $e ) ); // the cut is done either way
		}
	}

	/** A cut that was taken back is not finished, and its sheets are printed again. */
	public static function cut_changed( $lead, $state, $job_key ): void {
		if ( ! is_array( $state ) || 0 === strpos( (string) $job_key, 'remake:' ) || ZPREP_Cut_State::STATE_COMPLETE === (string) ( $state['bench']['state'] ?? '' ) ) {
			return;
		}
		ZPREP_Marks::forget( array( ZPREP_Marks::FINISHED, ZPREP_Marks::PRINTED ), array_filter( array( (string) $job_key, (int) $lead > 0 ? 'lead:' . (int) $lead : '' ), 'strlen' ) );
	}

	/* ================================================================
	 * A REMAKE'S CUSTOMER
	 * ================================================================ */

	/** Who estimate N is for, so that the form of a remake need not be typed. A manager's; the exact number only. */
	public static function ajax_remake_customer(): void {
		ZPREP_Dashboard::manager_guard();
		$n = ZDZ_Doc_Number::bare( self::text( 'number', 40 ) );
		if ( '' === $n ) {
			wp_send_json_error( array( 'message' => __( 'Type the estimate\'s number.', 'zorderz' ) ) );
		}
		$uid  = (int) get_current_user_id();
		$name = '';
		$out  = 0;
		$b    = new ZPREP_Billing();
		if ( $b->is_ready() ) {
			foreach ( ZPREP_Test_Jobs::estimates( (array) ( $b->search( $n )['matches'] ?? array() ), $uid, $out ) as $m ) {
				$name = ZDZ_Doc_Number::same( $n, $m['number'] ?? '' ) ? trim( (string) ( $m['customer_name'] ?? '' ) ) : $name;
			}
		}
		$crm = new ZPREP_Crm();
		if ( '' === $name && 0 === $out && $crm->is_ready() ) {
			$lead = $crm->find_lead_by_estimate_number( $n );
			$lead = $lead ? ZPREP_Test_Jobs::leads( array( $lead ), $uid, $out ) : array();
			$name = $lead ? trim( (string) ( $lead[0]['meta']['customer'] ?? '' ) ) : '';
		}
		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'No estimate with that number was found. Type the customer.', 'zorderz' ) ) );
		}
		wp_send_json_success( array( 'number' => $n, 'customer' => $name ) );
	}
}
