<?php
/**
 * ZEST_PV_Test - test estimates of an account in Privacy View.
 *
 * An administrator may let the account make estimates of its own that are tests (Zorderz -> Settings, "Test estimates in
 * Privacy View": option zest_privacy_view_tests, off by default; it counts only while Estimates is open to the account at
 * all). The account dictates one as a salesperson would, sees what was read, makes it, has it emailed and removes it:
 *
 *   zest_pv_parse  {text, client_key}  the app's own reader, in the background: words only, no photo, no $0 stub
 *   zest_pv_status {job_id}            its own reading: where it stands, and what was read (shown())
 *   zest_pv_create {job_id}            the estimate, from its own reading alone: nothing a page could post goes into it
 *   zest_pv_send   {estimate_id}       emailed by this site to the account's administrator
 *   zest_pv_remove {estimate_id}       marked removed and hidden from everyone; never an accepted one
 *
 * and its administrator, from the estimate's own sheet:
 *
 *   zest_pv_accept {estimate_id}       says yes, as the customer would
 *   zest_pv_remove {estimate_id}       an accepted one too
 *
 * WHAT A TEST ESTIMATE NEVER REACHES
 *   a customer      the server decides who it is for: the business's test mark (ZDZ_Privacy_View::test_mark()) with words
 *                   the account dictated, a phone number kept for fiction, and the street only as it was dictated.
 *   a mailbox       but the administrator's own, read when the estimate is made and again when it is sent. The message
 *                   leaves with that one address or not at all.
 *   another system  it lives on this site alone, also where a billing system or a CRM is connected. Both adapters refuse
 *                   whatever is asked in such an account's request (ZEST_Privacy_View::writes_nothing_outside()).
 *   anybody's list  no list, count, total, follow-up or look-up holds one (ZEST_PV_Marks). The account and its
 *                   administrator have a list of their own (rows()).
 *   another app     no event is fired when one is made, sent or accepted: an event reaches every listener, and one that does
 *                   not know the mark would tell people. The Jobs app takes one up only through its own part for test
 *                   Projects (ZJOB_Project_PV_Test), where it has one; until then no Project is made of it.
 * Nobody changes one: a new one is made instead.
 *
 * WHAT COMES BACK is a list of fields written here. A refusal is a fixed sentence. Of a reading the account is shown the
 * test customer's name, the street as its pseudonym, and for each line the quantity, the product by the business's own
 * name for it, the size in numbers and whether it has a price: no amount, and nothing else that was dictated or that the Ai
 * wrote, only how many lines of words were left out. Words that hold one of Privacy View's codes are refused, so what the
 * account was shown never turns into an estimate's words.
 *
 * A reading is used up once its estimate exists. A day's readings, estimates and emails are counted (CAPS).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_PV_Test {

	/** off | on: may the account make test estimates? */
	const OPTION = 'zest_privacy_view_tests';

	/** The account's own requests, each with the only fields it may carry. */
	const FIELDS = array(
		'zest_pv_parse'  => array( 'text', 'client_key' ),
		'zest_pv_status' => array( 'job_id' ),
		'zest_pv_create' => array( 'job_id' ),
		'zest_pv_send'   => array( 'estimate_id' ),
		'zest_pv_remove' => array( 'estimate_id' ),
	);

	/** What one account may do in a day (UTC): each reading is one the business pays for, each email is somebody's. */
	const CAPS = array( 'parse' => 15, 'create' => 5, 'send' => 5 );

	/** The longest dictation, in characters. */
	const MAX_TEXT = 6000;

	/** Kept for fiction: calling it reaches nobody. */
	const PHONE = '555-0100';

	/** How a test estimate's number starts: never a number of the billing system's or of this app's own. */
	const NUMBER = 'TEST-';

	/** In place of a line whose words name nothing the business sells. */
	const OTHER = '[other item]';

	/** Seconds a reading may wait for its worker before the next question about it does the work, and may then take. */
	const WAIT_S = 10;
	const WORK_S = 240;

	/** Words for a kind of street or a direction: the Ai may write one out or shorten it, so none has to have been dictated. */
	const STREET_WORDS = array( 'street', 'ave', 'avenue', 'road', 'drive', 'lane', 'court', 'way', 'blvd', 'boulevard', 'place', 'cir', 'circle', 'ter', 'terrace', 'pkwy',
		'parkway', 'hwy', 'highway', 'trl', 'trail', 'loop', 'row', 'point', 'cove', 'square', 'apt', 'unit', 'ste', 'suite', 'north', 'south', 'east', 'west' );

	/** @var array<string,bool> the products named in this request's reply */
	private static $labels = array();

	public static function boot(): void {
		add_action( 'wp_ajax_zest_pv_parse', array( __CLASS__, 'ajax_parse' ) );
		add_action( 'wp_ajax_zest_pv_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_zest_pv_create', array( __CLASS__, 'ajax_create' ) );
		add_action( 'wp_ajax_zest_pv_send', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_zest_pv_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_zest_pv_accept', array( __CLASS__, 'ajax_accept' ) );
	}

	/** May the account make test estimates now? Both switches: Estimates open to it, and this one. Anything unreadable is no. */
	public static function on(): bool {
		return ZEST_Privacy_View::open() && 'on' === get_option( self::OPTION, 'off' );
	}

	/** Does this request carry a field $action has not (by name, in the address or the body), or a file? */
	public static function odd_field( string $action ): bool {
		if ( ! isset( self::FIELDS[ $action ] ) ) {
			return false;
		}
		$ok = array_merge( array( 'action', 'nonce' ), self::FIELDS[ $action ] );
		foreach ( array( $_GET, $_POST ) as $from ) { // phpcs:ignore WordPress.Security.NonceVerification -- the names of the fields only, to refuse the request
			if ( array_diff( array_map( 'strval', array_keys( (array) $from ) ), $ok ) ) {
				return true;
			}
		}
		return ! empty( $_FILES ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- whether there is one, to refuse the request; nothing of it is read
	}

	/* ================================================================== the words */

	/** Every sentence a refusal can be. Nothing dictated, read or answered by another system is ever in one. */
	private static function sentences(): array {
		return array(
			'account'     => __( 'Only for a Privacy View account.', 'zorderz' ),
			'refused'     => __( 'Not available in Privacy View.', 'zorderz' ),
			'no_admin'    => __( 'No administrator is chosen for this account.', 'zorderz' ),
			'only_admin'  => __( 'Only the administrator of the account that made it can do that.', 'zorderz' ),
			'updating'    => __( 'Estimates is still being updated on this site. Try again in a few minutes.', 'zorderz' ),
			'day_full'    => __( 'Today\'s test estimates are used up.', 'zorderz' ),
			'uncounted'   => __( 'That could not be counted just now, so nothing was done. Try again in a minute.', 'zorderz' ),
			'empty'       => __( 'Write the test estimate first, then try again.', 'zorderz' ),
			'long'        => __( 'That is more than a test estimate can hold. Write less, then try again.', 'zorderz' ),
			'code'        => __( 'Write it out without Privacy View codes: a test estimate cannot hold a code.', 'zorderz' ),
			'gone'        => __( 'Those notes are not here any more. Send them again.', 'zorderz' ),
			'still'       => __( 'Those notes are still being worked through. Try again in a moment.', 'zorderz' ),
			'not_read'    => __( 'Those notes could not be worked through just now. Try again.', 'zorderz' ),
			'address'     => __( 'Write out the whole address, with its number, then try again.', 'zorderz' ),
			'priced'      => __( 'A test estimate needs at least one priced line.', 'zorderz' ),
			'all_priced'  => __( 'Every line of a test estimate needs a price.', 'zorderz' ),
			'making'      => __( 'The test estimate is being made right now. Try again in a moment.', 'zorderz' ),
			'made'        => __( 'Those notes were already made into a test estimate.', 'zorderz' ),
			'not_made'    => __( 'The test estimate could not be made just now. Try again.', 'zorderz' ),
			'not_here'    => __( 'That test estimate is not here.', 'zorderz' ),
			'mail'        => __( 'This test estimate\'s email is not your administrator\'s now, so it was not sent.', 'zorderz' ),
			'just_sent'   => __( 'The test estimate was just sent. Try again in a minute.', 'zorderz' ),
			'sending'     => __( 'The test estimate is being sent right now. Try again in a moment.', 'zorderz' ),
			'not_again'   => __( 'An accepted test estimate is not sent again.', 'zorderz' ),
			'deposit'     => __( 'The test estimate asks a deposit over the limit, so it was not sent.', 'zorderz' ),
			'options'     => __( 'The test estimate still offers two options of one line, so it was not sent.', 'zorderz' ),
			'not_sent'    => __( 'The test estimate could not be emailed just now. Try again in a minute.', 'zorderz' ),
			'stays'       => __( 'An accepted test estimate stays. Your administrator can remove it.', 'zorderz' ),
			'not_removed' => __( 'The test estimate could not be removed just now. Try again.', 'zorderz' ),
			'not_done'    => __( 'That could not be recorded just now. Try again.', 'zorderz' ),
			'fixed'       => __( 'A test estimate cannot be changed. Make a new one.', 'zorderz' ),
			'follow'      => __( 'A test estimate is not followed up.', 'zorderz' ),
			'chat'        => __( 'A test estimate is sent and removed in Estimates, not from the chat.', 'zorderz' ),
		);
	}

	/** One of those sentences, by its key; anything unknown is the platform's own refusal. */
	public static function words( string $key ): string {
		$all = self::sentences();
		return $all[ $key ] ?? $all['refused'];
	}

	/** Where a test estimate stands, in a word or two. */
	private static function state( array $row ): string {
		return ! empty( $row['accepted_at'] ) ? __( 'Accepted', 'zorderz' ) : ( ! empty( $row['sent_at'] ) ? __( 'Sent', 'zorderz' ) : __( 'Not sent', 'zorderz' ) );
	}

	/**
	 * What the platform may keep exactly as this app wrote it (zdz_privacy_view_app_phrases): the sentences above that are
	 * short and plain enough for it, and the business's own names for the products in this reply.
	 */
	public static function phrases(): array {
		return array_values( array_filter( array_merge( array_values( self::sentences() ), array_map( 'strval', array_keys( self::$labels ) ) ), static function ( $s ) {
			return strlen( $s ) <= 60 && 1 === preg_match( '/\A\p{L}+ [\p{L} ,.\'&\/()\-]*\z/u', $s );
		} ) );
	}

	/* ================================================================== requests */

	/** The account itself: a signed-in session with this app's nonce, in Privacy View, with both switches on. */
	private static function gate(): int {
		$uid = ZEST_Access::guard();
		if ( ! ZEST_Privacy_View::on() ) {
			self::answer( self::no( 'account', 403 ) );
		}
		if ( ! self::on() || ZEST_Access::is_kiosk( $uid ) || ! ZEST_Privacy_View::may_look( $uid ) || self::odd_field( self::action() ) ) {
			self::answer( self::no( 'refused', 403 ) );
		}
		return $uid;
	}

	/** The administrator of the account that made them, as themselves. */
	private static function admin_gate(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );   // and never an account in Privacy View
		if ( $uid !== ZEST_Privacy_View::admin_id() ) {
			self::answer( self::no( 'only_admin', 403 ) );
		}
		return $uid;
	}

	private static function action(): string {
		return isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only to look up the fields this request may carry
	}

	/** A field of this request as text; null when it is anything else. */
	private static function field( string $key ): ?string {
		$v = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in gate() / admin_gate() (ZEST_Access::guard()); each caller checks and cleans it
		return is_string( $v ) ? $v : null;
	}

	/** An id in this request: digits only, never a number, a name or another system's id; else 0. */
	private static function id( string $key ): int {
		$v = (string) self::field( $key );
		return preg_match( '/\A[1-9]\d{0,17}\z/', $v ) ? (int) $v : 0;
	}

	private static function no( string $key, int $http = 400 ): array {
		return array( 'ok' => false, 'message' => self::words( $key ), 'http' => $http );
	}

	/**
	 * Send an answer and end the request. A refusal is 403 (not theirs to ask), 429 (the day is used up), else 400: never
	 * a server error, whose own words the screen would show in place of these.
	 */
	private static function answer( array $r ): void {
		$ok   = ! empty( $r['ok'] );
		$http = (int) ( $r['http'] ?? 400 );
		unset( $r['ok'], $r['http'] );
		if ( $ok ) {
			wp_send_json_success( $r );
		}
		wp_send_json_error( array( 'code' => 'zest_pv_test', 'message' => (string) $r['message'] ), in_array( $http, array( 403, 429 ), true ) ? $http : 400 );
	}

	public static function ajax_parse(): void {
		$uid  = self::gate();
		$text = self::field( 'text' );
		$key  = self::field( 'client_key' );
		self::answer( null === $text || null === $key ? self::no( 'refused' ) : self::parse( $uid, $text, $key ) );
	}

	public static function ajax_status(): void {
		$uid = self::gate();
		self::answer( self::status( $uid, self::id( 'job_id' ) ) );
	}

	public static function ajax_create(): void {
		$uid = self::gate();
		self::answer( self::create( $uid, self::id( 'job_id' ) ) );
	}

	public static function ajax_send(): void {
		$uid = self::gate();
		self::answer( self::send( $uid, self::id( 'estimate_id' ) ) );
	}

	/** The account its own; or the administrator of the account any of them. */
	public static function ajax_remove(): void {
		$uid = ZEST_Privacy_View::on() ? self::gate() : self::admin_gate();
		self::answer( self::remove( $uid, self::id( 'estimate_id' ) ) );
	}

	public static function ajax_accept(): void {
		$uid = self::admin_gate();
		self::answer( self::accept( $uid, self::id( 'estimate_id' ) ) );
	}

	/* ================================================================== the reading */

	/**
	 * Read a dictation. The same press sent again (its client key, kept a quarter of an hour) is answered with the reading
	 * it already started, and is not counted twice.
	 */
	public static function parse( int $uid, string $text, string $key ): array {
		$text = trim( sanitize_textarea_field( $text ) );
		if ( '' === $text ) {
			return self::no( 'empty' );
		}
		if ( self::len( $text ) > self::MAX_TEXT ) {
			return self::no( 'long' );
		}
		if ( self::has_code( $text ) ) {
			return self::no( 'code' );   // before anything is kept, read or paid for
		}
		$press = preg_match( '/\A[A-Za-z0-9]{12,40}\z/', $key ) ? 'zest_pv_ck_' . $uid . '_' . $key : '';
		$was   = '' !== $press ? (int) get_transient( $press ) : 0;
		if ( $was > 0 && self::job( $was, $uid ) ) {
			return array( 'ok' => true, 'job_id' => (string) $was, 'status' => 'queued' );
		}
		$n = self::count( $uid, 'parse' );
		if ( true !== $n ) {
			return self::not_counted( $n );
		}
		$job = ZEST_Background::enqueue_as_nobody( $uid, $text, array( 'is_operator_mode' => false, 'is_new_estimate' => true, '_pv_test' => $uid, '_pv_at' => time() ) );
		if ( $job <= 0 ) {
			self::uncount( $uid, 'parse' );
			return self::no( 'not_read' );
		}
		if ( '' !== $press ) {
			set_transient( $press, $job, 15 * MINUTE_IN_SECONDS );
		}
		return array( 'ok' => true, 'job_id' => (string) $job, 'status' => 'queued' );
	}

	/**
	 * Where the account's own reading stands: queued, running, done (with what was read) or failed (with why). A site that
	 * cannot call itself has no worker, and a worker may come back with nothing: then this question does the work itself,
	 * once.
	 */
	public static function status( int $uid, int $job_id ): array {
		$job  = self::job( $job_id, $uid );
		$st   = $job ? (string) $job['status'] : 'gone';
		$late = 'queued' === $st && time() - (int) ( $job['ctx']['_pv_at'] ?? 0 ) > self::WAIT_S;
		if ( ( $late || 'error' === $st ) && empty( $job['ctx']['_pv_here'] ) ) {
			$here = (string) wp_json_encode( array( '_pv_here' => 1 ) + $job['ctx'] );
			if ( self::set_job( $job_id, $uid, array( 'status' => 'queued', 'context_json' => $here ), $st ) ) {
				ZEST_Router_Client::whole( static function () use ( $job_id ) {
					ZEST_Background::run_job( $job_id );
				} );
			}
			$job = self::job( $job_id, $uid );
			$st  = $job ? (string) $job['status'] : 'gone';
		}
		if ( 'running' === $st && time() - (int) ( ZEST_Progress::get( $job_id )['updated_at'] ?? 0 ) > self::WORK_S ) {
			$st = 'error';   // its worker is gone; one press is one reading, so it is not started again
			self::set_job( $job_id, $uid, array( 'status' => 'error' ), 'running' );
		}
		if ( in_array( $st, array( 'queued', 'running' ), true ) ) {
			return array( 'ok' => true, 'status' => $st );
		}
		if ( 'done' === $st ) {
			$r = self::reading( $job );
			return array( 'ok' => true, 'status' => 'done', 'review' => self::shown( self::name( $r['name'], $r['said'] ), (string) ( $r['customer']['street'] ?? '' ), $r['items'], array( $r['notes'], $r['rejected'] ) ) );
		}
		return array( 'ok' => true, 'status' => 'failed', 'message' => self::words( array( 'used' => 'made', 'gone' => 'gone' )[ $st ] ?? 'not_read' ) );
	}

	/** One of the account's own test readings with its context, or null: one answer for "not there" and "not its own". */
	private static function job( int $id, int $uid ): ?array {
		global $wpdb;
		$row = $id > 0 && $uid > 0
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::jobs_table() . ' WHERE id = %d AND user_id = %d', $id, $uid ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::jobs_table())
			: null;
		$ctx = is_array( $row ) ? json_decode( (string) $row['context_json'], true ) : null;
		return is_array( $ctx ) && (int) ( $ctx['_pv_test'] ?? 0 ) === $uid ? array( 'ctx' => $ctx ) + $row : null;
	}

	/** Change one of the account's readings, if it still stands at $from. */
	private static function set_job( int $id, int $uid, array $data, string $from ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->update( ZEST_DB::jobs_table(), $data + array( 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $id, 'user_id' => $uid, 'status' => $from ) );
	}

	/** What a finished reading holds: { name, customer, items, rejected, notes, said }; said: the dictation as it was read. */
	private static function reading( array $job ): array {
		$res  = json_decode( (string) $job['result_json'], true );
		$est  = is_array( $res ) && is_array( $res['estimate'] ?? null ) ? $res['estimate'] : array();
		$c    = is_array( $est['customer'] ?? null ) ? $est['customer'] : array();
		$c    = array_map( static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; }, $c );
		$name = trim( ( $c['first_name'] ?? '' ) . ' ' . ( $c['last_name'] ?? '' ) );
		$name = '' !== ( $c['name'] ?? '' ) ? $c['name'] : ( '' !== $name ? $name : ( is_scalar( $est['customer_name'] ?? '' ) ? (string) ( $est['customer_name'] ?? '' ) : '' ) );
		$r    = array(
			'name'     => $name,
			'customer' => $c,
			'items'    => self::items( is_array( $est['line_items'] ?? null ) ? $est['line_items'] : array() ),
			'rejected' => self::items( is_array( $res['rejected'] ?? null ) ? $res['rejected'] : array() ),
			'notes'    => is_scalar( $est['notes'] ?? '' ) ? (string) ( $est['notes'] ?? '' ) : '',
			'said'     => (string) $job['input_text'],
		);
		return class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::deep( $r ) : $r;   // a gate code is cut, and kept nowhere: there is no gate
	}

	/* ================================================================== the estimate */

	/** Make the estimate a reading gives, once: a second press while it is being made, or after, makes nothing. */
	public static function create( int $uid, int $job_id ): array {
		if ( true !== ZEST_Privacy_View::marks_state() ) {
			return self::no( 'updating' );   // the marks that keep it to the two are not there yet, or cannot be asked about
		}
		if ( $job_id <= 0 ) {
			return self::no( 'gone' );
		}
		return self::locked( 'zest_pv_job_' . $job_id, 'making', static function () use ( $uid, $job_id ) {
			return self::make( $uid, $job_id );
		} );
	}

	private static function make( int $uid, int $job_id ): array {
		$job = self::job( $job_id, $uid );
		$why = $job ? array( 'done' => '', 'used' => 'made', 'queued' => 'still', 'running' => 'still' )[ $job['status'] ] ?? 'not_read' : 'gone';
		if ( '' !== $why ) {
			return self::no( $why );
		}
		global $wpdb;
		$t = ZEST_DB::estimates_table();
		// The number is the reading's own, so one reading can never be two estimates, whatever became of an answer.
		$number = self::NUMBER . gmdate( 'ymd', (int) ( $job['ctx']['_pv_at'] ?? 0 ) ) . '-' . $job_id;
		if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE billing_doc_num = %s AND pv_test > 0 LIMIT 1", $number ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
			self::use_up( $job_id, $uid );
			return self::no( 'made' );
		}
		$r = self::reading( $job );
		$c = self::customer( $r['customer'], $r['name'], $r['said'], self::admin_email() );
		if ( is_string( $c ) ) {
			return self::no( $c );
		}
		if ( self::has_code( $r ) ) {
			return self::no( 'code' );
		}
		$items = $r['items'];
		$notes = self::clean_notes( $r['notes'] );
		if ( ZEST_FreshBooks::is_configured() ) {   // the lines and the notes as the billing system would have been sent them
			$notes = class_exists( 'ZEST_Warranty_Note' ) ? ZEST_Warranty_Note::add( $notes, $items ) : $notes;
			$items = class_exists( 'ZDZ_Doc_Conventions' ) ? (array) ( ZDZ_Doc_Conventions::apply_on_output( array( 'line_items' => $items ) )['line_items'] ?? $items ) : $items;
		}
		$zero = ZEST_Dashboard::assess_zero_total( $items, $uid, array( 'is_operator' => false, 'path' => 'create' ) );   // the rule every estimate is made by
		if ( 'priced' !== $zero['kind'] ) {
			return self::no( 'mixed' === $zero['kind'] ? 'all_priced' : 'priced' );
		}
		$n = self::count( $uid, 'create' );
		if ( true !== $n ) {
			return self::not_counted( $n );
		}
		$code = self::own_code( $uid );
		$data = array(
			'customer_name'   => $c['name'],
			'customer_phone'  => self::PHONE,
			'customer_street' => $c['street'],
			'customer_city'   => $c['city'],
			'customer_state'  => $c['state'],
			'customer_zip'    => $c['zip'],
			'salesperson'     => $code,
			'item_count'      => count( $items ),
			'rejected_count'  => count( $r['rejected'] ),
			'items_json'      => (string) wp_json_encode( $items ),
			'rejected_json'   => (string) wp_json_encode( $r['rejected'] ),
			'notes'           => self::signed( $notes, $code ),
			'input_text'      => self::plain( $r['said'], self::MAX_TEXT ),
			'reference'       => '' !== $c['zip'] && class_exists( 'ZDZ_Doc_Conventions' ) ? self::cut( ZDZ_Doc_Conventions::format_reference( array( 'postal' => $c['zip'] ) ), 100 ) : '',
			'status'          => 'created',
			'created_by'      => $uid,
			'created_at'      => current_time( 'mysql' ),   // the site's time, as every estimate's
			'customer_email'  => $c['email'],
			'billing_doc_num' => $number,
			'pv_test'         => $uid,
		);
		$data = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::row( $data ) : $data;
		$id   = false !== $wpdb->insert( $t, $data ) ? (int) $wpdb->insert_id : 0;
		if ( $id <= 0 ) {
			self::uncount( $uid, 'create' );
			error_log( 'Zorderz Estimates: a test estimate of user ' . $uid . ' was not kept.' );
			return self::no( 'not_made' );
		}
		self::use_up( $job_id, $uid );
		self::log( $uid, 'estimate_test_made', $number );
		self::tell_jobs( $id );
		$row = ZEST_Access::row( $id );
		$row = $row ? $row : array( 'id' => $id ) + $data;
		return array( 'ok' => true, 'estimate_id' => $id, 'number' => ZEST_Privacy_View::number( $number ), 'review' => self::review_row( $row ) );
	}

	/** The reading has become an estimate: its words go, and it makes no second one. */
	private static function use_up( int $job_id, int $uid ): void {
		self::set_job( $job_id, $uid, array( 'status' => 'used', 'input_text' => '', 'result_json' => '' ), 'done' );
	}

	/** Jobs takes up a test estimate only through its own part for test Projects; where it has none, nothing is made of it. */
	private static function tell_jobs( int $id ): void {
		if ( ! class_exists( 'ZJOB_Project_PV_Test' ) || ! is_callable( array( 'Zjob_Project', 'ensure_for_estimate' ) ) ) {
			return;
		}
		try {
			Zjob_Project::ensure_for_estimate( $id );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: no test Project was made for estimate id ' . $id . ' (' . get_class( $e ) . ').' );
		}
	}

	/** The account's own test estimate, not removed; or null: one answer for "not there", "not its own" and "removed". */
	private static function own( int $id, int $uid ): ?array {
		$row = ZEST_Access::row( $id );
		return $row && $uid > 0 && ZEST_Privacy_View::row_test( $row ) === $uid && ! ZEST_Privacy_View::row_removed( $row ) ? $row : null;
	}

	/**
	 * Email the account's own test estimate to its administrator, with the checks every send makes on the paper itself (a
	 * deposit over the limit, two options of one line) and the payment schedule Approve would write. Nothing is signed for the
	 * business and no agreement is made. Counted only when it went.
	 */
	public static function send( int $uid, int $id ): array {
		return self::locked( 'zest_pv_send_' . $id, 'sending', static function () use ( $uid, $id ) {
			$row = self::own( $id, $uid );
			$to  = self::admin_email();
			$why = ! $row ? 'not_here' : ( ! empty( $row['accepted_at'] ) ? 'not_again' : ( '' === $to ? 'no_admin' : '' ) );
			if ( '' === $why && ZEST_FreshBooks::clean_email( $row['customer_email'] ?? '' ) !== $to ) {
				$why = 'mail';
			}
			if ( '' === $why && get_transient( 'zest_pv_sent_' . $id ) ) {
				$why = 'just_sent';
			}
			if ( '' !== $why ) {
				return self::no( $why );
			}
			list( $doc )  = ZEST_Deposit_Check::doc_for( $row, false );
			$row['notes'] = self::with_schedule( (string) $row['notes'], $doc );
			$doc['notes'] = $row['notes'];
			if ( ZEST_Price_Book_Lines::has_options( (array) $doc['lines'] ) ) {
				return self::no( 'options' );
			}
			if ( ZEST_Deposit_Check::refusal( $row, $doc, 'sent', $uid ) ) {
				return self::no( 'deposit' );
			}
			$n = self::count( $uid, 'send' );
			if ( true !== $n ) {
				return self::not_counted( $n );
			}
			if ( ! self::mail( $to, $row ) ) {
				self::uncount( $uid, 'send' );
				return self::no( 'not_sent' );
			}
			set_transient( 'zest_pv_sent_' . $id, 1, MINUTE_IN_SECONDS );
			global $wpdb;
			$t   = ZEST_DB::estimates_table();
			$now = current_time( 'mysql', true );
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$t} SET status = 'sent', sent_at = %s, approved_at = %s, approved_by = %d, approved_fp = %s, notes = %s, updated_at = %s WHERE id = %d AND pv_test = %d AND accepted_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
				$now, $now, $uid, ZEST_Approve::approval_fp( $doc ), $row['notes'], $now, $id, $uid
			) );
			self::log( $uid, 'estimate_test_sent', (string) $row['billing_doc_num'] );
			return array( 'ok' => true, 'sent' => true, 'to' => 'admin' );
		} );
	}

	/** The notes with the payment schedule the business's rules put on such an estimate. */
	private static function with_schedule( string $notes, array $doc ): string {
		if ( 'off' === ZEST_Terms_Note::mode() || ZEST_Terms_Note::lookalike( $notes ) ) {
			return $notes;
		}
		$plan = ZEST_Payment_Plan::build( $doc );
		if ( ! $plan['in_scope'] || ! $plan['ok'] ) {
			return ZEST_Terms_Note::take_out( $notes );
		}
		$plan['tax_included'] = ZEST_Terms_Note::tax_included( $doc );
		return ZEST_Terms_Note::put( $notes, ZEST_Terms_Note::render( $plan, ZEST_Terms_Note::phone_line() ) );
	}

	/**
	 * The estimate's paper, emailed by this site to one address. Whatever another part of the site adds to a message on
	 * its way (a copy, a second address), this one leaves with that one address.
	 */
	private static function mail( string $to, array $row ): bool {
		$html = ZEST_Doc_Renderer::render_html( ZEST_Doc_Renderer::from_estimate_row( $row ) );
		$html = (string) preg_replace( '#<button class="printbtn".*?</button>#s', '', $html );
		$lead = '<p style="margin:0;padding:12px 16px;border:2px solid;font-family:Helvetica,Arial,sans-serif">'
			. esc_html__( 'This is a test estimate. The Privacy View account you administer made it, and it was sent to you alone.', 'zorderz' )
			. ' <a href="' . esc_url( home_url( '/?zest_doc=' . (int) $row['id'] ) ) . '">' . esc_html__( 'Open the paper', 'zorderz' ) . '</a></p>';
		$html = (string) preg_replace( '#<body>#', '<body>' . $lead, $html, 1 );
		$from = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sender( 'documents' ) : array( 'name' => '', 'email' => '' );
		$head = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( is_email( $from['email'] ) ) {
			$head[] = 'From: ' . trim( (string) preg_replace( '/[\r\n<>"]+/', ' ', (string) $from['name'] ) ) . ' <' . $from['email'] . '>';
		}
		/* translators: 1: the estimate's number, 2: the business's name */
		$subject = sprintf( __( 'Test estimate %1$s from %2$s', 'zorderz' ), (string) $row['billing_doc_num'], class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ) );
		$args    = static function ( $a ) use ( $to ) {
			$a            = (array) $a;
			$a['to']      = $to;
			$h            = $a['headers'] ?? array();
			$a['headers'] = array_values( array_filter( is_array( $h ) ? $h : preg_split( '/\r\n|\r|\n/', (string) $h ), static function ( $l ) {
				return ! is_string( $l ) || ! preg_match( '/^\s*(?:to|b?cc)\s*:/i', $l );
			} ) );
			return $a;
		};
		$lone    = static function ( $m ) use ( $to ) {
			if ( is_object( $m ) && is_callable( array( $m, 'getAllRecipientAddresses' ) ) && $m->getAllRecipientAddresses() ) {
				$m->clearAllRecipients();
				$m->addAddress( $to );
			}
		};
		// Just before the platform's own last word on a copy of the site, which may still leave nobody to send to.
		add_filter( 'wp_mail', $args, PHP_INT_MAX - 1 );
		add_action( 'phpmailer_init', $lone, PHP_INT_MAX - 1 );
		try {
			return (bool) wp_mail( $to, $subject, $html, $head );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: a test estimate was not emailed (' . get_class( $e ) . ').' );
			return false;
		} finally {
			remove_filter( 'wp_mail', $args, PHP_INT_MAX - 1 );
			remove_action( 'phpmailer_init', $lone, PHP_INT_MAX - 1 );
		}
	}

	/** The administrator says yes to a test estimate, as its customer would. */
	public static function accept( int $uid, int $id ): array {
		$row = self::admins( $id, $uid );
		if ( ! $row ) {
			return self::no( 'not_here' );
		}
		if ( empty( $row['accepted_at'] ) && ! ZEST_Accept_Watch::stamp( $row, 'manual', $uid ) ) {
			return self::no( 'not_done' );
		}
		return array( 'ok' => true, 'accepted' => true );
	}

	/**
	 * An acceptance of a test estimate, whichever path saw it: recorded once on its row, and nothing more. No event is
	 * fired for it, now or later, and nobody's count moves (see the header). The Jobs app looks at the row itself.
	 */
	public static function stamp( array $row, string $via, int $by ): bool {
		global $wpdb;
		$t  = ZEST_DB::estimates_table();
		$ok = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = 'accepted', accepted_at = %s, accepted_by = %d, accepted_source = %s WHERE id = %d AND pv_test > 0 AND pv_removed_at IS NULL AND accepted_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
			current_time( 'mysql', true ), max( 0, $by ), substr( $via, 0, 20 ), (int) ( $row['id'] ?? 0 )
		) );
		if ( 1 !== (int) $ok ) {
			return false;
		}
		self::log( $by, 'estimate_test_accepted', (string) ( $row['billing_doc_num'] ?? '' ) );
		return true;
	}

	/**
	 * Remove a test estimate: the account its own while nobody accepted it, its administrator any. The row is marked and
	 * kept, so its id is never given to another estimate; from then on it is on no list and opens for nobody.
	 */
	public static function remove( int $uid, int $id ): array {
		$pv  = ZEST_Privacy_View::on( $uid );
		$row = $pv ? self::own( $id, $uid ) : self::admins( $id, $uid );
		if ( ! $row ) {
			return self::no( 'not_here' );
		}
		if ( $pv && ! empty( $row['accepted_at'] ) ) {
			return self::no( 'stays' );
		}
		global $wpdb;
		$t  = ZEST_DB::estimates_table();
		$ok = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET pv_removed_at = %s WHERE id = %d AND pv_test > 0 AND pv_removed_at IS NULL" . ( $pv ? ' AND accepted_at IS NULL' : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()); the rest one of two fixed texts
			current_time( 'mysql', true ), $id
		) );
		if ( 1 !== (int) $ok ) {
			return self::no( 'not_removed' );
		}
		ZEST_Privacy_View::cols_changed();   // what this request read of the row is not so any more
		self::log( $uid, 'estimate_test_removed', (string) $row['billing_doc_num'] );
		return array( 'ok' => true, 'removed' => true );
	}

	/* ================================================================== the two's own list */

	/** A test estimate that is not removed, for the administrator of the accounts that make them; else null. */
	private static function admins( int $id, int $uid ): ?array {
		$row = $uid > 0 && $uid === ZEST_Privacy_View::admin_id() ? ZEST_Access::row( $id ) : null;
		return $row && ZEST_Privacy_View::row_test( $row ) > 0 && ZEST_Privacy_View::sees_row( $row, $uid ) ? $row : null;
	}

	/**
	 * The test estimates, newest first, for the two who may see them: an account in Privacy View its own (from the same list
	 * of fields as every row it is sent), the administrator every one. Anybody else: none, and nothing is asked.
	 */
	public static function rows( int $viewer ): array {
		$pv    = ZEST_Privacy_View::on( $viewer );
		$admin = ! $pv && $viewer > 0 && $viewer === ZEST_Privacy_View::admin_id();
		if ( ( ! $pv && ! $admin ) || ! ZEST_Privacy_View::has_col() ) {
			return array();
		}
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE pv_test > 0 AND pv_removed_at IS NULL AND ( pv_test = %d OR 1 = %d ) ORDER BY id DESC LIMIT 100", $viewer, $admin ? 1 : 0 ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! ZEST_Privacy_View::sees_row( $row, $viewer ) ) {
				continue;
			}
			$one = $pv ? ZEST_Privacy_View::list_row( $row, null, false ) : ZEST_Lists::public_row( $row );
			$out[] = array( 'test' => true, 'state' => self::state( $row ), 'sent' => ! empty( $row['sent_at'] ), 'accepted' => ! empty( $row['accepted_at'] ) ) + $one;
		}
		return $out;
	}

	/** What the estimate's own sheet says of a test one, for somebody who may see it. */
	public static function about( array $row, int $viewer ): array {
		$admin = $viewer > 0 && $viewer === ZEST_Privacy_View::admin_id();
		return array(
			'id'         => (int) $row['id'],
			'number'     => (string) $row['billing_doc_num'],
			'customer'   => (string) $row['customer_name'],
			'state'      => self::state( $row ),
			'paper'      => home_url( '/?zest_doc=' . (int) $row['id'] ),
			'may_accept' => $admin && empty( $row['accepted_at'] ),
			'may_remove' => $admin,
		);
	}

	/* ================================================================== who it is for */

	/** The words a made-up customer's name starts with. */
	public static function mark(): string {
		$m = '';
		if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'test_mark' ) ) {
			$m = trim( (string) ZDZ_Privacy_View::test_mark() );
		} elseif ( class_exists( 'ZEST_Terms_Note' ) ) {
			$m = trim( ZEST_Terms_Note::test_mark() );
		}
		return '' !== $m ? $m : 'Test Customer';
	}

	/** The administrator's own address, read now; '' when nobody is chosen or it is not an address. */
	private static function admin_email(): string {
		$id = ZEST_Privacy_View::admin_id();
		$u  = $id > 0 ? get_userdata( $id ) : false;
		return $u ? ZEST_FreshBooks::clean_email( $u->user_email ?? '' ) : '';
	}

	/**
	 * The test customer's name: the mark, and of the name that was read only the words the account dictated itself, in any
	 * case (the Ai road turns a name it knows back into the person's own, so a word nobody dictated is somebody's). A word
	 * is letters, an apostrophe or a hyphen: never a number, a web address or an email. At most six.
	 */
	public static function name( string $read, string $said ): string {
		$mark = self::mark();
		$rest = (string) preg_replace( '/^\s*' . implode( '\s+', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, (array) preg_split( '/\s+/', $mark ) ) ) . '(?!\p{L})[\s:\-–—]*/iu', '', $read );
		$said = self::tokens( $said );
		$keep = array();
		foreach ( (array) preg_split( '/\s+/u', $rest, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$w = trim( $w, " \t.,;:!?\"'()[]{}<>" );
			if ( preg_match( '/^\p{L}[\p{L}\'’\-]{0,29}$/u', $w ) && ! array_diff_key( self::tokens( $w ), $said ) ) {
				$keep[] = $w;
			}
		}
		return self::cut( $mark . ' ' . ( $keep ? implode( ' ', array_slice( $keep, 0, 6 ) ) : _x( 'estimate', 'a made-up customer whose name nobody dictated', 'zorderz' ) ), 200 );
	}

	/**
	 * Is this street the one that was dictated: its numbers, and each word of its name of three letters or more, but for a
	 * word for the kind of street? No street at all is nothing to check.
	 */
	public static function street_ok( string $street, string $said ): bool {
		if ( self::has_code( $street ) ) {
			return false;
		}
		$said = self::tokens( $said );
		foreach ( array_keys( self::tokens( $street ) ) as $w ) {
			$w = (string) $w;
			if ( ! isset( $said[ $w ] ) && ( preg_match( '/\p{N}/u', $w ) || ( self::len( $w ) >= 3 && ! in_array( $w, self::STREET_WORDS, true ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Who a test estimate is for, from the reading alone: { name, email, street, city, state, zip } as the row's columns
	 * hold them, or the key of the sentence that says why it cannot be made.
	 *
	 * @return array|string
	 */
	private static function customer( array $c, string $name, string $said, string $mail ) {
		if ( '' === $mail ) {
			return 'no_admin';
		}
		if ( self::has_code( $c ) || self::has_code( $name ) ) {
			return 'code';
		}
		if ( ! self::street_ok( (string) ( $c['street'] ?? '' ), $said ) ) {
			return 'address';
		}
		$place = static function ( string $k, int $max ) use ( $c ): string {
			return trim( (string) preg_replace( '/\s{2,}/u', ' ', (string) preg_replace( "/[^\\p{L} .'’\\-]/u", ' ', self::plain( $c[ $k ] ?? '', $max ) ) ) );
		};
		$zip = strtoupper( trim( (string) ( $c['zip'] ?? '' ) ) );
		return array(
			'name'   => self::name( $name, $said ),
			'email'  => $mail,
			'street' => self::plain( $c['street'] ?? '', 200 ),
			'city'   => $place( 'city', 100 ),
			'state'  => $place( 'state', 50 ),
			'zip'    => preg_match( '/\A(?=.*\d)[A-Z0-9](?:[A-Z0-9 \-]{0,8}[A-Z0-9])?\z/', $zip ) ? $zip : '',
		);
	}

	/** The account's own short code where nobody else holds it, else '': never a code that names somebody else. */
	private static function own_code( int $uid ): string {
		$code = ZEST_Salesperson::initials_of( $uid );
		return '' !== $code && ZEST_Salesperson::person_for_code( $code ) === $uid ? $code : '';
	}

	/* ================================================================== the texts */

	/** Is one of Privacy View's codes in here: a pseudonym's middle dot, a coded detail, or a stand-in for one? In doubt, yes. */
	public static function has_code( $v ): bool {
		if ( is_array( $v ) ) {
			foreach ( $v as $x ) {
				if ( self::has_code( $x ) ) {
					return true;
				}
			}
			return false;
		}
		return is_scalar( $v ) && 0 !== preg_match( '/\x{00B7}|\x{27E6}|\x{27E7}|\[(?:name|private|street|number)\]/iu', (string) $v );
	}

	/** The words of a text in small letters: runs of letters and digits ("Alex's" holds "alex" and "s"). */
	private static function tokens( string $s ): array {
		$out = array();
		foreach ( (array) preg_split( '/[^\p{L}\p{N}]+/u', function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$out[ (string) $w ] = true;
		}
		return $out;
	}

	private static function len( string $s ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	private static function cut( string $s, int $max ): string {
		return trim( function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max ) );
	}

	/**
	 * A free text as plain words, line by line: no web address, no email address, no phone number and no run of seven
	 * digits. A test estimate is no way to reach anyone, and nothing in it is to be followed or called.
	 */
	public static function plain( $s, int $max ): string {
		$out = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', is_scalar( $s ) ? (string) $s : '' ) as $l ) {
			$l = (string) preg_replace( array(
				'#\b[a-z][a-z0-9+.\-]*://\S*#iu',
				'#\bwww\.\S*#iu',
				'/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)*/u',
				'/\b[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?)*\.\p{L}{2,24}\b\S*/u',
				'/\+\d[\d\s().\-]{6,}\d/',
				'/(?<!\d)(?:1[\s.\-]*)?\(?\d{3}\)?[\s.\-]*\d{3}[\s.\-]*\d{4}(?!\d)/',
				'/(?<![\d.])\d{3}[.\-]\d{4}(?!\d)/',
				'/\d{7,}/',
			), ' ', (string) $l );
			$out[] = trim( (string) preg_replace( '/[ \t]{2,}/', ' ', $l ) );
		}
		return self::cut( trim( implode( "\n", $out ) ), $max );
	}

	/**
	 * The lines of a reading as they are kept: these fields only, their words plain, their numbers numbers. A salesperson's
	 * code on a location line is taken out (it would name a real one).
	 */
	public static function items( array $items ): array {
		$num = static function ( $v, float $max ): float {
			$v = is_numeric( $v ) && is_finite( (float) $v ) ? (float) $v : 0.0;
			return max( -$max, min( $max, $v ) );
		};
		$out = array();
		foreach ( array_slice( array_values( $items ), 0, 2000 ) as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$li = array( 'description' => self::plain( $it['description'] ?? ( $it['name'] ?? ( $it['text'] ?? '' ) ), 200 ), 'sub_description' => self::plain( $it['sub_description'] ?? '', 500 ) );
			if ( preg_match( '/^\s*(?:property\s+)?location\b/i', $li['description'] ) ) {
				foreach ( $li as $k => $v ) {
					$li[ $k ] = self::no_codes( $v );
				}
			}
			$qty               = $num( $it['quantity'] ?? ( $it['qty'] ?? 1 ), 100000 );
			$li['quantity']    = floor( $qty ) === $qty ? (int) $qty : $qty;
			$li['unit_price']  = round( $num( $it['unit_price'] ?? ( $it['rate'] ?? 0 ), 1e13 ), 2 );
			foreach ( array( 'notes' => 500, 'dimensions' => 60, 'measurements' => 2000 ) as $k => $max ) {
				$v = $it[ $k ] ?? '';
				$v = is_array( $v ) ? implode( "\n", array_filter( $v, 'is_scalar' ) ) : $v;
				if ( '' !== self::plain( $v, $max ) ) {
					$li[ $k ] = self::plain( $v, $max );
				}
			}
			foreach ( array( 'kind', 'item_id' ) as $k ) {
				if ( is_string( $it[ $k ] ?? null ) && preg_match( '/\A[A-Za-z0-9_.:\-]{1,100}\z/', $it[ $k ] ) ) {
					$li[ $k ] = $it[ $k ];
				}
			}
			foreach ( array( 'is_metadata', 'is_discount' ) as $k ) {
				if ( ! empty( $it[ $k ] ) ) {
					$li[ $k ] = true;
				}
			}
			if ( is_array( $it['pb'] ?? null ) && is_scalar( $it['pb']['sku'] ?? null ) && preg_match( '/\A[A-Za-z0-9_.:\-]{1,100}\z/', (string) $it['pb']['sku'] ) ) {
				$li['pb'] = array( 'sku' => (string) $it['pb']['sku'] );
			}
			$team = self::plain( ZEST_Side_Notes::text( $it ), 200 );
			if ( '' !== $team ) {
				$li['side'] = array( 'text' => $team );
			}
			if ( '' !== $li['description'] || '' !== $li['sub_description'] || $li['unit_price'] > 0 ) {
				$out[] = $li;
			}
		}
		return $out;
	}

	/** Salespeople's codes in brackets, "(AB)" or "(AB & CD)", taken out of a text. */
	private static function no_codes( string $s ): string {
		return trim( (string) preg_replace( '/[ \t]*-?[ \t]*\([ \t]*[A-Za-z]{2,4}(?:[ \t]*(?:&|\/|,|\+|and)[ \t]*[A-Za-z]{2,4})*[ \t]*\)/u', '', $s ), " \t-" );
	}

	/** The notes that were read, without a line that says who submitted the estimate: that one is this class's to write. */
	private static function clean_notes( string $notes ): string {
		$keep = array_filter( (array) preg_split( '/\r\n|\r|\n/', $notes ), static function ( $l ) {
			return ! preg_match( '/^\s*submitted\s+by\s*:/i', $l ) && ! ( class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_provenance_line( $l ) );
		} );
		return self::plain( self::no_codes( implode( "\n", $keep ) ), 4000 );
	}

	/** The notes as the estimate carries them: first what it is, last whose it is (nobody's, when the account has no code of its own). */
	private static function signed( string $notes, string $code ): string {
		$notes = trim( __( 'TEST estimate made by a Privacy View account; not a customer.', 'zorderz' ) . "\n" . $notes );
		$line  = class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::provenance_line( $code ) : '';
		return '' !== $code && '' !== $line ? ZDZ_Doc_Conventions::merge_provenance( $notes, $line ) : $notes;
	}

	/* ================================================================== what the account is shown */

	/** What a test estimate holds, from its row. */
	public static function review_row( array $row ): array {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		return self::shown( (string) ( $row['customer_name'] ?? '' ), (string) ( $row['customer_street'] ?? '' ), is_array( $items ) ? $items : array(), array( (string) ( $row['notes'] ?? '' ) ) );
	}

	/**
	 * { name, street, lines: [ { qty, product, size, priced } ], words_left_out }. $texts: the notes and what was left off,
	 * each line or item of which counts as one left out.
	 */
	private static function shown( string $name, string $street, array $items, array $texts ): array {
		$lines = array();
		$left  = 0;
		foreach ( $items as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$product = self::product( $it );
			$left   += self::OTHER === $product && '' !== trim( (string) ( $it['description'] ?? '' ) ) ? 1 : 0;
			$left   += self::lines_in( $it['sub_description'] ?? '' ) + self::lines_in( $it['notes'] ?? '' ) + ( '' === ZEST_Side_Notes::text( $it ) ? 0 : 1 );
			$q       = $it['quantity'] ?? 1;
			$size    = self::size( $it['dimensions'] ?? '' );
			$lines[] = array(
				'qty'     => is_numeric( $q ) && $q >= 1 && $q <= 999 && floor( (float) $q ) === (float) $q ? (int) $q : null,
				'product' => $product,
				'size'    => '' !== $size ? $size : self::size( $it['sub_description'] ?? '' ),
				'priced'  => (float) ( $it['unit_price'] ?? 0 ) > 0,
			);
		}
		foreach ( $texts as $t ) {
			$left += self::lines_in( $t );
		}
		return array( 'name' => $name, 'street' => ZEST_Privacy_View::street( $street ), 'lines' => $lines, 'words_left_out' => $left );
	}

	private static function lines_in( $t ): int {
		return is_array( $t ) ? count( $t ) : count( array_filter( array_map( 'trim', (array) preg_split( '/\r\n|\r|\n/', is_scalar( $t ) ? (string) $t : '' ) ), 'strlen' ) );
	}

	/**
	 * What a line sells, by the business's own name for it: the price book's, else the catalog's, else one of the business's
	 * own fixed lines (a location, a closing line). Never the line's own words.
	 */
	public static function product( array $it ): string {
		$name = '';
		$said = trim( (string) ( is_scalar( $it['description'] ?? '' ) ? $it['description'] ?? '' : '' ) );
		try {
			if ( class_exists( 'ZEST_Price_Book_Lines' ) && ZEST_Price_Book_Lines::book() ) {
				$sku  = is_array( $it['pb'] ?? null ) ? (string) ( $it['pb']['sku'] ?? '' ) : '';
				$book = '' !== $sku ? ZDZ_Price_Book::item( $sku ) : null;
				$name = is_array( $book ) ? (string) ( $book['label'] ?? '' ) : '';
			}
			if ( '' === $name ) {
				$own  = ZEST_Catalog::get( is_string( $it['item_id'] ?? null ) ? $it['item_id'] : '' );
				$own  = $own ? $own : ZEST_Catalog::match( $said );
				$name = is_array( $own ) ? (string) ( $own['display_name'] ?? ( $own['name'] ?? '' ) ) : '';
			}
			foreach ( '' === $name && '' !== $said && class_exists( 'ZDZ_Doc_Conventions' ) ? array_merge( (array) ZDZ_Doc_Conventions::get( 'estimate.leading', array() ), (array) ZDZ_Doc_Conventions::get( 'estimate.trailing', array() ) ) : array() as $spec ) {
				$fixed = is_array( $spec ) ? trim( (string) ( $spec['description'] ?? ( $spec['text'] ?? '' ) ) ) : '';
				$name  = 0 === strcasecmp( $fixed, $said ) ? $fixed : $name;
			}
		} catch ( \Throwable $e ) {
			$name = '';
		}
		$name = trim( $name );
		if ( '' === $name || strlen( $name ) > 120 || self::has_code( $name ) ) {
			return self::OTHER;
		}
		self::$labels[ $name ] = true;
		return $name;
	}

	/**
	 * A size as numbers alone: "12 x 24", "12 1/2 x 24", "10.5 x 20"; '' for anything else. The Ai writes it, so what is not
	 * a size (more than four digits, an odd fraction) is left out rather than passed on.
	 */
	public static function size( $s ): string {
		$side = '((?:\d{1,4}[ \t]+)?\d{1,2}\/\d{1,2}|\d{1,4}(?:\.\d{1,3})?)';   // a fraction first, or "20 1/4" would read 20
		if ( ! is_scalar( $s ) || ! preg_match( '/(?<![\d.\/])' . $side . '\s*(?:"|”|\'\'|in\b|inch(?:es)?|cm|mm)?\s*(?:x|×|by|\*)\s*' . $side . '(?![\d.\/])/iu', (string) $s, $m ) ) {
			return '';
		}
		$one = static function ( string $v ): string {
			if ( is_numeric( $v ) ) {
				return (float) $v > 0 ? (string) (float) $v : '';
			}
			if ( ! preg_match( '/^(?:(\d+)\s+)?(\d+)\/(\d+)$/', $v, $q ) || ! in_array( (int) $q[3], array( 2, 4, 8, 16, 32, 64 ), true ) || (int) $q[2] < 1 || (int) $q[2] >= (int) $q[3] ) {
				return '';
			}
			return ( '' !== $q[1] ? (int) $q[1] . ' ' : '' ) . (int) $q[2] . '/' . (int) $q[3];
		};
		$a = $one( $m[1] );
		$b = $one( $m[2] );
		return '' !== $a && '' !== $b ? $a . ' x ' . $b : '';
	}

	/* ================================================================== the day's count, and one at a time */

	/**
	 * Count one more $what of the account's today (UTC): true, false when the day is used up, null when it could not be
	 * counted (then nothing is done). Today's row is made once and raised only while it is under the cap, both in one
	 * statement each, so of two requests at once exactly one takes the last one. A new day's first row clears the older ones.
	 */
	private static function count( int $uid, string $what ): ?bool {
		global $wpdb;
		$t    = $wpdb->options;
		$name = self::count_name( $uid, $what );
		$made = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t} ( option_name, option_value, autoload ) VALUES ( %s, '0', 'no' )", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is WordPress's own options table
		if ( false === $made ) {
			return null;
		}
		if ( 1 === (int) $made ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $wpdb->esc_like( 'zest_pv_n_' ) . '%', '%' . $wpdb->esc_like( '_' . gmdate( 'Ymd' ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
		}
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET option_value = CAST( option_value AS UNSIGNED ) + 1 WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) < %d", $name, self::CAPS[ $what ] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
		return false === $done ? null : 1 === (int) $done;
	}

	/** What was counted did not happen: give it back. */
	private static function uncount( int $uid, string $what ): void {
		global $wpdb;
		$t = $wpdb->options;
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET option_value = CAST( option_value AS UNSIGNED ) - 1 WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) > 0", self::count_name( $uid, $what ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is WordPress's own options table
	}

	private static function count_name( int $uid, string $what ): string {
		return 'zest_pv_n_' . $what . '_' . $uid . '_' . gmdate( 'Ymd' );
	}

	private static function not_counted( ?bool $n ): array {
		return null === $n ? self::no( 'uncounted' ) : self::no( 'day_full', 429 );
	}

	/**
	 * Run $work holding a named lock; while somebody else holds it, the sentence $busy. A database that has no named locks
	 * (it answers neither 1 nor 0, as SQLite does) keeps the lock as a row of the options table.
	 */
	private static function locked( string $name, string $busy, callable $work ): array {
		global $wpdb;
		$got = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		if ( '0' === $got || ( '1' !== $got && ! self::row_lock( $name ) ) ) {
			return self::no( $busy );
		}
		try {
			return (array) $work();
		} finally {
			$wpdb->query( $wpdb->prepare( '1' === $got ? 'SELECT RELEASE_LOCK(%s)' : "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- one of two fixed statements; the table is WordPress's own options table
		}
	}

	/** The lock as a row: option_name is unique, so one request makes it. One older than two minutes was left by a request that died. */
	private static function row_lock( string $name ): bool {
		global $wpdb;
		$t = $wpdb->options;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) < %d", $name, time() - 2 * MINUTE_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is WordPress's own options table
		return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, (string) time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
	}

	/** One line in the platform's activity log: that it was a test, and its number. */
	private static function log( int $uid, string $what, string $number ): void {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			try {
				/* translators: %s: the test estimate's number */
				ZDZ_Admin_Dashboard::log_action( $uid, $what, sprintf( __( 'Test estimate %s of a Privacy View account.', 'zorderz' ), $number ), 'estimate-creator' );
			} catch ( \Throwable $e ) {
				return;
			}
		}
	}
}
