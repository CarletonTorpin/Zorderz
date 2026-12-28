<?php
/**
 * Zorderz Surveys — a batch: the paid invoices of the last weeks, each customer looked up and screened, a follow-up
 * opened for those it keeps, up to the batch size.
 *
 * It is worked through in STEPS, one request each. A step begins no further customer after STEP_S seconds, and opens no
 * CRM lead after CREATE_BY_S, so it ends well inside the time a host gives a request; the page asks for the next step
 * until the batch is done. Between steps the batch is kept on the site: its invoices, how far it got, what became of
 * them. So a closed page, a lost signal, or a billing system that stops answering halfway costs nothing that was done:
 * the next press of Run batch, on any screen, goes on where it stopped. One that nobody goes on with for KEEP_S is
 * dropped, and the press after that starts a new one.
 *
 *   - One batch at a time, under a MySQL named lock that nobody waits for.
 *   - Every invoice gets one outcome (a disposition), and the numbers add up to the invoices read. An invoice that led
 *     to a follow-up, or whose customer has no e-mail in the billing system, is settled for good (SETTLED) and is not
 *     looked at again; everything else is looked at afresh by the next batch.
 *   - A customer who could not be looked up is left out of this batch only (`lookup_failed`), never taken for one
 *     without an e-mail. When nobody can be looked up any more the batch stops, goes back to the first of them, and
 *     says so (ZSV_Sources::stop_sentence()).
 *   - The site's own follow-ups are read first (ZSV_Survey_Manager::screen()), so somebody who is on one of the last year
 *     gets no second one while the CRM does not answer either, and the CRM is not asked about them.
 *   - A customer whose CRM contact has the business's do-not-survey tag, or was surveyed there within the year, gets no
 *     follow-up, and neither does one the CRM could not say about (ZSV_Lead::read()): the next batch asks again.
 *   - One customer gets one follow-up in a batch, however many invoices they have and whichever source gave their
 *     address, and it is about their newest job (newest_first()); the once-a-year rules (recently_surveyed(), ZSV_Send_Once) hold across batches.
 *   - What is kept between steps is its place (numbers and ids), its invoices and the customers it chose, the last two
 *     encrypted with the site's own key: they name people, and a line can have a door code written in it. All of it is
 *     gone when the batch is done.
 *
 * A batch with a page behind it is LOOKED OVER before anything is made. It goes through these phases, each in as many
 * requests as it needs:
 *
 *   choose   the customers added by hand (ZSV_Picks) first, then invoice by invoice (in the order ZSV_Choice gives when
 *            there are more than fit) until the batch is full
 *   screen   the Ai is asked which of the open ones are companies (ZSV_Screening), where the settings say so; for each
 *            one that is, the choosing goes on
 *   look     the customers are on the page with a tick each; nothing has been made. The batch waits here
 *   create   the ticked ones get their CRM lead and their follow-up
 *
 * One that a program runs (run()) opens each follow-up as it comes to it, and leaves those added by hand waiting.
 *
 * Where the invoices and the customers come from is ZSV_Sources' part; the screening and the CRM lead are
 * ZSV_Survey_Manager's.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Batch {

	/** The batch being worked on, and its invoices (their own option, written once). Not autoloaded, never exported. */
	const STATE_OPTION = 'zsv_batch_run';
	const ITEMS_OPTION = 'zsv_batch_run_items';

	/** The customers it chose, while somebody looks them over: { list, companies }. Encrypted, and gone when it is done. */
	const CHOSEN_OPTION = 'zsv_batch_run_chosen';

	/** Times the Ai is asked again when it did not answer, and how often the choosing goes on after it. */
	const AI_TRIES  = 2;
	const AI_ROUNDS = 4;

	/** Seconds into a request after which no further customer is begun, and after which no CRM lead is opened. */
	const STEP_S      = 8;
	const CREATE_BY_S = 25;

	/** Where a batch stands before anything is done; what a batch that was begun by an older version does not have. */
	const FRESH = array( 'phase' => 'choose', 'over' => false, 'taken' => 0, 'opened' => 0, 'asked' => 0, 'tries' => 0, 'rounds' => 0, 'order' => array(), 'seen' => array(), 'emails' => array() );

	/** How long an unfinished batch waits to be gone on with, counted from its last step. */
	const KEEP_S = 3600;

	/** run(): no further step is begun after this many seconds; and the steps that may pass without an invoice done. */
	const RUN_S  = 40;
	const STALLS = 2;

	/** Remembered outcomes that hold for good: the invoice is not looked at again. */
	const SETTLED = array( 'created', 'no_email' );

	/** Customers asked for in one question to the customer copy, ahead of the step that needs them. */
	const AHEAD = 100;

	/** The parts of an invoice that are kept with the batch, and how much of each text (bytes). */
	const FIELDS   = array( 'id', 'invoiceid', 'invoice_number', 'customerid', 'create_date', 'amount', 'outstanding', 'fname', 'lname', 'organization', 'email', 'city', 'notes', 'terms' );
	const LINE     = array( 'name', 'description', 'qty', 'amount' );
	const TEXT_MAX = 500;

	/** @var ZSV_Survey_Manager */
	private $manager;

	/** @var object|null The platform's billing client. */
	private $client;

	/** @var ZSV_Billing A step's own reader: its budget is one request's. */
	private $billing;

	/** @var ZSV_Copies */
	private $copies;

	/** @var float When this step began. */
	private $t0 = 0.0;

	/** @var array[] The customers chosen: { n, inv, jobs, contact, warn, ask, unscreened, picked, new }. */
	private $list = array();

	/** @var string[] Names of the companies left out, for the person who looks the batch over. */
	private $companies = array();

	public function __construct( ZSV_Survey_Manager $manager, $billing_client = null ) {
		$this->manager = $manager;
		$this->client  = $billing_client;
	}

	public static function init(): void {
		add_action( ZSV_Auto_Closer::CRON_HOOK, array( __CLASS__, 'tidy' ), 20 );   // with the daily sweep
	}

	/* ── a step ─────────────────────────────────────────────────── */

	/**
	 * Start a batch, or go on with the one that is waiting, for one request's worth.
	 *
	 * @param string $id    The batch the page is working through; '' = a press of Run batch.
	 * @param int    $limit Follow-ups a new batch opens at most (0 = the configured batch size).
	 * @param array  $ask   { look: a new batch is looked over before anything is made; word: whose customers go first;
	 *                      keep: the numbers of the customers that were ticked; cancel: nothing is to be made }.
	 * @return array answer(), with `error` (a sentence) and `code` when it could not start or had to stop.
	 */
	public function step( string $id = '', int $limit = 0, array $ask = array() ): array {
		$this->t0      = ZSV_Billing::now();
		$this->billing = new ZSV_Billing( $this->client );
		$this->copies  = new ZSV_Copies();
		if ( ! $this->manager->has_crm() ) {
			ZSV_DB::disposition( 'source_unavailable', array( 'stage' => 'batch_create', 'system' => 'crm' ) );
			return self::refused( 'crm_unavailable', __( 'The CRM is not connected, so no follow-ups can be opened. An administrator connects it under Zorderz → Credentials.', 'zorderz' ) );
		}
		$lock = ZSV_Send_Once::take( self::lock_name() );
		if ( 1 !== $lock ) {
			return 0 === $lock
				? self::refused( 'busy', __( 'A batch is being worked on right now, on another screen. Try again in a minute.', 'zorderz' ) )
				: self::refused( 'lock_unavailable', __( 'The site could not make sure that only one batch runs at a time, so nothing was done. Try again in a minute.', 'zorderz' ) );
		}
		try {
			return $this->locked_step( $id, $limit, $ask );
		} finally {
			ZSV_Send_Once::let_go( self::lock_name() );
		}
	}

	private function locked_step( string $id, int $limit, array $ask ): array {
		$s = self::state();
		if ( '' !== $id && ( ! $s || $id !== $s['id'] ) ) {
			return self::refused( 'gone', __( 'This batch was finished, or started over, on another screen.', 'zorderz' ) );
		}
		if ( $s && '' === $id && time() - (int) $s['touched'] > self::KEEP_S ) {
			self::drop( $s );
			$s = null;
		}
		if ( $s && ! empty( $ask['cancel'] ) && '' !== $id ) {
			return self::cancel( $s );
		}
		$new     = ! $s;
		$resumed = $s && '' === $id;
		try {
			$items = array();
			if ( $new ) {
				list( $s, $items ) = $this->start( $limit, $ask );
			} else {
				$items = self::kept_items();
				$kept  = self::opened( self::CHOSEN_OPTION );
				$this->list      = array_values( (array) ( $kept['list'] ?? array() ) );
				$this->companies = (array) ( $kept['companies'] ?? array() );
				if ( count( $items ) !== (int) $s['total'] || ( $s['look'] && count( $this->list ) < (int) $s['taken'] ) ) {
					self::drop( $s );   // its invoices are not there any more, or cannot be read: nothing to go on with
					return self::refused( 'gone', __( 'The batch that was waiting could not be read, so it was dropped. Press Run batch to start a new one.', 'zorderz' ) );
				}
			}
		} catch ( ZSV_Billing_Trouble $e ) {
			ZSV_DB::disposition( 'source_unavailable', array( 'stage' => 'batch_fetch', 'system' => 'billing', 'why' => $this->billing->failure ) );
			return self::refused( 'billing_unavailable', $e->getMessage() );
		}
		// A request in which the billing system did not give the list ends with that: it asks about nobody any more, and
		// the next one looks at it afresh.
		$stopped = $new && '' !== $s['why'] ? '' : $this->go_on( $s, $items, $new, $ask );
		if ( '' !== $stopped ) {
			self::save( $s );
			error_log( sprintf( 'Zorderz Surveys: batch %s stopped at %d of %d; it goes on from there.', $s['tag'], $s['at'], $s['total'] ) );
			/* translators: 1: why the batch stopped, 2: invoices looked at, 3: invoices in the batch, 4: follow-ups opened so far */
			return self::answer( $s, $resumed ) + array( 'code' => 'stopped', 'error' => sprintf( __( '%1$s Looked at %2$d of %3$d invoices, follow-ups opened: %4$d. Run batch goes on from there.', 'zorderz' ), $stopped, $s['at'], $s['total'], $s['created'] ) );
		}
		if ( $s['over'] ) {
			self::finish( $s, 'completed' );
		} else {
			self::save( $s );
		}
		return self::answer( $s, $resumed ) + $this->to_look_over( $s );
	}

	/** This request's part of the phase the batch is in. */
	private function go_on( array &$s, array $items, bool $new, array $ask ): string {
		if ( ! $s['look'] ) {
			$stopped   = $this->work( $s, $items, $new );
			$s['over'] = '' === $stopped && $s['at'] >= $s['total'];
			return $stopped;
		}
		if ( 'look' === $s['phase'] ) {
			if ( ! is_array( $ask['keep'] ?? null ) ) {
				return '';   // nobody has said yet who gets one
			}
			$this->keep_ticked( $s, array_map( 'intval', $ask['keep'] ) );
		}
		if ( 'create' === $s['phase'] ) {
			$this->open_ticked( $s );
			return '';
		}
		if ( 'screen' === $s['phase'] ) {
			$this->screen_companies( $s );
		} else {
			$stopped = $this->work( $s, $items, $new );
			if ( '' !== $stopped || ( $s['at'] < $s['total'] && ! self::is_full( $s ) ) || $this->picks_to_ask() ) {
				return $stopped;
			}
			$s['phase'] = array_filter( array_column( $this->list, 'ask' ) ) ? 'screen' : 'look';   // the Ai has a request to itself
		}
		if ( 'look' === $s['phase'] ) {
			$this->pass_over_the_rest( $s );
			$s['over'] = ! $this->list;
		}
		return '';
	}

	private static function is_full( array $s ): bool {
		return ( $s['look'] ? $s['taken'] : $s['created'] ) >= $s['limit'];
	}

	/** The batch is full: what is left of the list is for the next one. */
	private function pass_over_the_rest( array &$s ): void {
		$left = $s['total'] - $s['at'];
		if ( $left > 0 ) {
			self::count( $s, 'capacity_cap', $left );
			ZSV_DB::disposition( 'capacity_cap', array( 'batch_tag' => $s['tag'], 'cap' => $s['limit'], 'count' => $left ) );
			$s['at'] = $s['total'];
		}
	}

	/**
	 * What the billing system is asked for: how many days, its list request, and whether the site changed that itself.
	 *
	 * @return array{0:int,1:array,2:bool}
	 */
	public static function list_request(): array {
		$days    = max( 1, ZSV_Settings::fetch_lookback_days() );
		$default = array(
			'search[date_min]' => gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ),
			'include[]'        => 'lines',
			'per_page'         => 100,
		);
		/**
		 * Filter the billing system's list request (which invoices count as settled is a mapping, not code). A site that
		 * changes it is asking the billing system for something of its own, so the site's own invoice copy answers it only
		 * when the billing system does not.
		 *
		 * @param array $params Provider query params.
		 */
		$params = (array) apply_filters( 'zdz_survey_billing_fetch_params', $default );
		return array( $days, $params, $params !== $default );
	}

	/**
	 * A new batch: its invoices read, those that need no customer settled at once, the rest kept to be worked through.
	 *
	 * @return array{0:array,1:array[]} The batch and its invoices.
	 * @throws ZSV_Billing_Trouble When the invoices could not be read. Nothing was changed.
	 */
	private function start( int $limit, array $ask ): array {
		list( $days, $params, $own ) = self::list_request();
		$sources = new ZSV_Sources( $this->billing, $this->copies );
		$raw     = $sources->invoices( $days, $params, $own );
		$sources->prefetch( array() );   // is the customer copy there at all?

		$tag = wp_date( 'Y-m-d' ) . ' #' . substr( (string) wp_generate_uuid4(), 0, 8 );
		$s   = array(
			'id'         => bin2hex( random_bytes( 8 ) ),
			'tag'        => $tag,
			'row'        => 0,
			'touched'    => time(),
			'limit'      => $limit > 0 ? $limit : ZSV_Settings::batch_size(),
			'fetched'    => count( $raw ),
			'at'         => 0,
			'total'      => 0,
			'created'    => 0,
			'stats'      => array(),
			'customers'  => array(),
			'contacts'   => $sources->contacts(),
			'lookup_why' => $sources->lookup_why(),
			'back'       => false,
			'hiccups'    => 0,
			'asks'       => 0,
			'retry'      => null,
			'look'       => ! empty( $ask['look'] ),
			'word'       => trim( (string) ( $ask['word'] ?? ZSV_Settings::prefer_word() ) ),
		) + $sources->list + self::FRESH;
		if ( $s['look'] ) {
			$this->take_picks( $s );
		}
		$by_hand = array();
		foreach ( $this->list as $c ) {
			$by_hand = array_merge( $by_hand, array_map( 'intval', array_column( $c['jobs'], 'id' ) ) );
		}

		$known = ZSV_DB::known_dispositions( array_map( array( __CLASS__, 'invoice_id' ), $raw ) );
		$items = array();
		foreach ( $raw as $inv ) {
			$id   = self::invoice_id( $inv );
			if ( in_array( $id, $by_hand, true ) ) {
				continue;   // it is in already
			}
			$had  = $known[ $id ] ?? '';
			$code = in_array( $had, self::SETTLED, true ) || ( 'company' === $had && 'off' !== ZSV_Settings::company_screen() ) ? 'previously_seen' : self::not_paid( $inv );
			if ( '' === $code ) {
				$items[] = self::trimmed( $inv );
				continue;
			}
			self::count( $s, $code );
			if ( 'previously_seen' !== $code ) {   // what is remembered about it stays as it is
				ZSV_DB::disposition( $code, array( 'invoice_id' => $id, 'batch_tag' => $tag ) );
			}
		}
		$items      = self::newest_first( $items );
		$s['total'] = count( $items );
		if ( $s['total'] > $s['limit'] - $s['taken'] && ZSV_Choice::is_on( $s['word'] ) ) {   // more than fit: which first?
			$sources->prefetch( array_map( array( __CLASS__, 'customer_id' ), $items ) );   // the site's own copy knows whose they are and where; the billing system is not asked for it
			foreach ( $items as $k => $inv ) {
				$items[ $k ]['_t'] = ZSV_Choice::traits( $this->manager->normalize_invoice( $inv, $this->copies->answering() ? $this->copies->customer( self::customer_id( $inv ) ) : null ), $s['word'] );
			}
			$items      = self::by_their_newest( $items );
			$s['order'] = array_keys( $items );
		}

		global $wpdb;
		$wpdb->insert( ZSV_DB::batches_table(), array( 'batch_tag' => $tag, 'total_invoices' => $s['fetched'], 'status' => 'running', 'created_at' => current_time( 'mysql' ) ), array( '%s', '%d', '%s', '%s' ) );
		$s['row'] = (int) $wpdb->insert_id;
		self::keep_items( $items );
		$this->keep_chosen();
		self::save( $s );
		return array( $s, $items );
	}

	/**
	 * The invoices in their order, but for a customer with more than one: the places theirs have in the list go to them from
	 * the newest to the oldest. The first one a batch comes to is the one the customer is asked about. Pure.
	 */
	public static function newest_first( array $items ): array {
		$of = array();
		foreach ( array_values( $items ) as $k => $inv ) {
			if ( self::customer_id( $inv ) > 0 ) {
				$of[ self::customer_id( $inv ) ][] = $k;
			}
		}
		$items = array_values( $items );
		$day   = static function ( array $inv ): string { return is_scalar( $inv['create_date'] ?? null ) ? substr( (string) $inv['create_date'], 0, 10 ) : ''; };
		foreach ( $of as $places ) {
			if ( count( $places ) > 1 ) {
				$theirs = array_map( static function ( $k ) use ( $items ) { return $items[ $k ]; }, $places );
				usort( $theirs, static function ( $a, $b ) use ( $day ) { return $day( $b ) <=> $day( $a ); } );   // of one day: as they came
				foreach ( $places as $i => $k ) {
					$items[ $k ] = $theirs[ $i ];
				}
			}
		}
		return $items;
	}

	/**
	 * What a batch chooses by, when it does not go by the list: a customer is worth what the best of their jobs is worth, and
	 * the newest of them stands for it. The others come up only when nobody else is left. Pure.
	 *
	 * @param array[] $items The invoices, newest_first(), each with its `_t` (ZSV_Choice::traits()).
	 */
	public static function by_their_newest( array $items ): array {
		$first = array();
		foreach ( $items as $k => $inv ) {
			$id = self::customer_id( $inv );
			if ( $id < 1 ) {
				continue;
			}
			if ( ! isset( $first[ $id ] ) ) {
				$first[ $id ] = $k;
				continue;
			}
			$items[ $first[ $id ] ]['_t']['p'] = max( (int) $items[ $first[ $id ] ]['_t']['p'], (int) $inv['_t']['p'] );
			$items[ $k ]['_t']                 = array( 'p' => ZSV_Choice::LAST );
		}
		return $items;
	}

	/** The customers somebody added by hand are in before anybody else, and count toward the size of the batch. */
	private function take_picks( array &$s ): void {
		$picks = $this->manager->picks();
		foreach ( ZSV_Picks::all() as $p ) {
			$inv          = $picks->together( $p );
			$warn         = $picks->warning( $inv );
			$sure         = '' !== $warn && $warn === (string) ( $p['said'] ?? '' );   // it was said when they were added, and somebody said yes
			$this->list[] = array( 'n' => (int) $inv['invoice_id'], 'inv' => $inv, 'jobs' => $p['jobs'], 'contact' => null, 'warn' => $warn, 'sure' => $sure, 'ask' => false, 'unscreened' => false, 'picked' => true, 'new' => true );
			$this->took( $s, $inv );
		}
	}

	/** A customer is in: no other invoice of theirs, nor another customer with their address, comes in too. */
	private function took( array &$s, array $inv, array $item = array() ): void {
		$s['taken'] = $s['look'] ? $s['taken'] + 1 : 0;
		if ( (int) ( $inv['client_id'] ?? 0 ) > 0 ) {
			$s['customers'][ (int) $inv['client_id'] ] = 1;
		}
		$s['emails'][ md5( ZSV_Send_Once::address_key( (string) ( $inv['email'] ?? '' ) ) ) ] = 1;
		ZSV_Choice::took( $s['seen'], $item['_t'] ?? array() );
		ZSV_Choice::took( $s['seen'], ZSV_Choice::traits( $inv, '' ) );   // the town of their own record may be another one
	}

	/** Has the CRM still to be asked about somebody who was added by hand? */
	private function picks_to_ask(): bool {
		return (bool) array_filter( array_column( $this->list, 'new' ) );
	}

	/** Ask it, for as long as this step has time. What it says is shown to the person who looks the batch over; nobody is dropped. */
	private function ask_about_picks( array &$s ): void {
		foreach ( $this->list as $k => $c ) {
			if ( empty( $c['new'] ) ) {
				continue;
			}
			if ( $this->elapsed() > self::STEP_S ) {
				break;
			}
			$said = $this->manager->crm_says( (string) $c['inv']['email'] );
			$warn = array(
				'do_not_survey'     => __( 'The CRM says: not to be surveyed', 'zorderz' ),
				'recently_surveyed' => __( 'The CRM has a survey of theirs from the last year', 'zorderz' ),
			);
			$this->list[ $k ]['new']     = false;
			$this->list[ $k ]['contact'] = $said ? $said['contact'] : null;
			$more = ! $said ? __( 'The CRM could not say whether they asked not to be surveyed', 'zorderz' ) : ( $warn[ $said['out'] ] ?? $said['warn'] );
			$this->list[ $k ]['warn']    = implode( '. ', array_filter( array( $c['warn'], $more ), 'strlen' ) );
			$this->list[ $k ]['sure']    = ! empty( $c['sure'] ) && ( '' === $more || 'recently_surveyed' === ( $said['out'] ?? '' ) );   // the CRM says the same, or nothing
			$s['asked']++;
		}
		$this->keep_chosen();
	}

	/**
	 * Work through the invoices until the step's time is up, the batch is full or there are none left.
	 *
	 * @param bool $new The batch was started in this request (its list may have taken the step's time).
	 * @return string '' or, when nobody can be looked up any more, the sentence that says why.
	 */
	private function work( array &$s, array $items, bool $new ): string {
		if ( $this->picks_to_ask() ) {
			$this->ask_about_picks( $s );
		}
		$sources = new ZSV_Sources( $this->billing, $this->copies, 'copy_stale' === $s['source'] && ! $s['back'] );
		$this->billing->carry( (int) $s['hiccups'] );
		$done    = 0;
		$stopped = '';
		if ( $s['order'] ) {
			$sources->prefetch( array_map( static function ( $i ) use ( $items ) { return self::customer_id( $items[ $i ] ); }, array_slice( $s['order'], $s['at'] ) ) );
		}
		while ( $s['at'] < $s['total'] ) {
			if ( self::is_full( $s ) ) {
				if ( ! $s['look'] ) {   // one that is looked over may need more of them, for the companies among those chosen
					$this->pass_over_the_rest( $s );
				}
				break;
			}
			if ( ( $new || $done > 0 ) && $this->elapsed() > self::STEP_S ) {
				break;
			}
			if ( $s['order'] ) {
				$to    = ZSV_Choice::next( $s['order'], $s['at'], $items, $s['seen'] );
				$first = array_splice( $s['order'], $to, 1 );
				array_splice( $s['order'], $s['at'], 0, $first );
			} elseif ( 0 === $done % self::AHEAD ) {
				$sources->prefetch( array_map( array( __CLASS__, 'customer_id' ), array_slice( $items, $s['at'], self::AHEAD ) ) );
			}
			$code = $this->one( $s, $items, $sources );
			if ( 'wait' === $code ) {
				break;
			}
			if ( 'lookup_failed' === $code ) {
				if ( null === $s['retry'] ) {
					$s['retry'] = array( 'at' => $s['at'], 'stats' => $s['stats'] );
				}
				$stopped = $sources->stop_sentence();
				if ( '' !== $stopped ) {
					$s['at']    = $s['retry']['at'];      // the ones just missed are looked at first when it goes on
					$s['stats'] = $s['retry']['stats'];
					$s['retry'] = null;
					break;
				}
			}
			$s['at']++;
			$done++;
			if ( 'chosen' === $code ) {
				$s['retry'] = null;
				$this->keep_chosen();
				self::save( $s );
				continue;
			}
			self::count( $s, $code );
			if ( 'created' === $code ) {
				$s['retry'] = null;
				self::save( $s );   // a follow-up that was opened is never forgotten, whatever ends this request
			}
		}
		$s['hiccups']  = $this->billing->hiccups();
		$s['contacts'] = $sources->contacts();
		$s['back']     = $s['back'] || ( 'copy_stale' === $s['source'] && 'down' === $s['why'] && $sources->billing_answered() );
		if ( '' !== $sources->lookup_why() ) {
			$s['lookup_why'] = $sources->lookup_why();
		}
		return $stopped;
	}

	/**
	 * The next invoice: what became of it (a disposition), 'chosen' when its customer is one to look over, or 'wait' when
	 * the rest is for the next step.
	 */
	private function one( array &$s, array &$items, ZSV_Sources $sources ): string {
		$here = $s['order'][ $s['at'] ] ?? $s['at'];
		$raw  = $items[ $here ];
		$cid = self::customer_id( $raw );
		if ( $cid > 0 && isset( $s['customers'][ $cid ] ) ) {
			return $this->outcome( $s, $raw, 'duplicate_customer' );
		}
		$client  = is_array( $raw['_customer'] ?? null ) ? $raw['_customer'] : null;   // found by the step before
		$cleared = ! empty( $raw['_cleared'] );                                         // and the CRM was asked about them
		$said    = (array) ( $raw['_said'] ?? array() ) + array( 'contact' => null, 'warn' => '' );
		$status  = '';
		unset( $raw['_customer'], $raw['_cleared'], $raw['_said'], $raw['_t'] );
		if ( $this->manager->is_excluded_company( $this->manager->normalize_invoice( $raw ) ) ) {
			return $this->outcome( $s, $raw, 'excluded_company' );   // by what the invoice says already: nobody need be looked up
		}
		if ( ! $client && ! ZSV_Copies::plain_email( trim( (string) ( $raw['email'] ?? '' ) ) ) ) {
			list( $client, $status ) = $sources->customer( $cid );
			if ( ZSV_Sources::FAILED !== $status ) {
				$s['retry'] = null;
			}
		}
		$inv = $this->manager->normalize_invoice( $raw, $client );
		/**
		 * Filter/enrich an invoice, with its customer looked up, before it is screened (a salesperson code from a line,
		 * an e-mail address the site keeps somewhere else).
		 *
		 * @param array $inv Normalized invoice.
		 * @param array $raw The provider's invoice, trimmed to the parts a batch keeps.
		 */
		$inv = (array) apply_filters( 'zdz_survey_enrich_invoice', $inv, $raw );
		if ( ZSV_Sources::FAILED === $status && ! is_email( (string) ( $inv['email'] ?? '' ) ) ) {
			return $this->outcome( $s, $raw, 'lookup_failed' );
		}
		$code = $this->manager->screen( $inv );
		if ( '' === $code && $s['look'] && isset( $s['emails'][ md5( ZSV_Send_Once::address_key( (string) $inv['email'] ) ) ] ) ) {
			$code = 'duplicate_customer';
		}
		$how  = ZSV_Settings::company_screen();
		$kind = '' === $code && 'off' !== $how ? ZSV_Screening::by_rules( $inv ) : ZSV_Screening::PERSON;
		if ( ZSV_Screening::COMPANY === $kind ) {
			$this->companies[] = self::name_of( $inv );
			$code              = 'company';
		}
		if ( '' !== $code ) {
			return $this->outcome( $s, $raw, $code, 'create_failed' === $code ? array( 'reason' => 'rows_unreadable' ) : array() );
		}
		if ( ! $cleared && $this->elapsed() <= self::CREATE_BY_S ) {
			$said = $this->manager->crm_says( (string) $inv['email'] );
			if ( ! $said ) {   // it could not say, so nobody is surveyed on a guess; the next batch asks again
				return $this->outcome( $s, $raw, 'create_failed', array( 'reason' => 'opt_out_unknown' ) );
			}
			if ( '' !== $said['out'] ) {
				return $this->outcome( $s, $raw, $said['out'] );
			}
			$cleared = true;
		}
		$open = '' === $kind && 'ai' === $how;   // only the Ai could tell whether this is a company
		if ( $s['look'] && $cleared ) {
			$this->list[] = array( 'n' => self::invoice_id( $raw ), 'inv' => $inv, 'jobs' => array( ZSV_Picks::job( $inv, $raw ) ), 'contact' => $said['contact'], 'warn' => (string) $said['warn'], 'ask' => $open, 'unscreened' => false, 'picked' => false, 'new' => false );
			$this->took( $s, $inv, $items[ $here ] );
			return 'chosen';
		}
		if ( ! $s['look'] ) {
			$this->find_assignee( $s );
		}
		if ( $s['look'] || $this->elapsed() > self::CREATE_BY_S ) {
			// Looking them up took this step's time: the next one need not repeat what was answered.
			if ( $client ) {
				$items[ $here ]['_customer'] = ZSV_Survey_Manager::customer_parts( $client );
			}
			if ( $cleared ) {
				$items[ $here ]['_cleared'] = 1;
				$items[ $here ]['_said']    = array( 'contact' => $said['contact'], 'warn' => $said['warn'] );
			}
			self::keep_items( $items );
			return 'wait';
		}
		$res = $this->manager->create_survey_lead( $inv, (int) $s['row'], $s['assignee'] ?? null, array( 'contact' => $said['contact'], 'unscreened' => $open ) );
		if ( empty( $res['ok'] ) ) {
			return $this->outcome( $s, $raw, 'create_failed', array( 'reason' => (string) ( $res['reason'] ?? '' ) ) );
		}
		$s['created']++;
		$this->took( $s, $inv, $items[ $here ] );
		return $this->outcome( $s, $raw, 'created', array( 'lead_id' => (int) $res['wp_lead_id'] ) );
	}

	/** Who the leads are for is asked once per batch, twice when the CRM did not say. */
	private function find_assignee( array &$s ): void {
		$known = array_key_exists( 'assignee', $s );
		if ( $known || $this->elapsed() > self::CREATE_BY_S ) {
			return;
		}
		$assignee = $this->manager->operator_assignee( $known );
		$s['asks']++;
		if ( $known || $s['asks'] > 1 ) {
			$s['assignee'] = $assignee;
		}
	}

	private static function name_of( array $inv ): string {
		$n = trim( ( $inv['first_name'] ?? '' ) . ' ' . ( $inv['last_name'] ?? '' ) );
		return '' !== $n ? $n : trim( (string) ( $inv['organization'] ?? '' ) );
	}

	/* ── companies ──────────────────────────────────────────────── */

	/** Ask the Ai about the customers the rules could not tell. A company goes; when it cannot say, they stay and are marked. */
	private function screen_companies( array &$s ): void {
		$open = array_slice( array_filter( $this->list, static function ( $c ) { return ! empty( $c['ask'] ); } ), 0, ZSV_Screening::MOST, true );
		$said = $s['rounds'] < self::AI_ROUNDS ? ZSV_Screening::ask( array_map( static function ( $c ) { return $c['inv']; }, $open ) ) : null;
		if ( null === $said && $s['rounds'] < self::AI_ROUNDS && ++$s['tries'] < self::AI_TRIES ) {
			return;   // once more, in a request of its own
		}
		$s['tries'] = 0;
		$s['rounds']++;
		$gone = 0;
		foreach ( $open as $k => $c ) {
			if ( null !== $said && ! empty( $said[ $k ] ) ) {
				$this->companies[] = self::name_of( $c['inv'] );
				self::count( $s, 'company' );
				ZSV_DB::disposition( 'company', array( 'invoice_id' => $c['n'], 'batch_tag' => $s['tag'] ) );
				unset( $this->list[ $k ] );
				$s['taken']--;
				$gone++;
				continue;
			}
			$this->list[ $k ]['ask']        = false;
			$this->list[ $k ]['unscreened'] = null === $said;
		}
		$this->list = array_values( $this->list );
		$this->keep_chosen();
		if ( array_filter( array_column( $this->list, 'ask' ) ) ) {
			return;   // more than one question holds
		}
		$s['phase'] = $gone > 0 && $s['at'] < $s['total'] ? 'choose' : 'look';
	}

	/* ── looked over ────────────────────────────────────────────── */

	/** The customers a person is shown, while the batch waits for their word. */
	private function to_look_over( array $s ): array {
		if ( ! $s['look'] || 'look' !== $s['phase'] || $s['over'] ) {
			return array( 'waiting' => false );
		}
		return array(
			'waiting'    => true,
			'companies'  => array_values( array_slice( array_unique( $this->companies ), 0, 40 ) ),
			'candidates' => array_map( function ( $c ) {
				$who = $this->manager->resolve_salesperson( (string) ( $c['inv']['salesperson_code'] ?? '' ) );
				return array(
					'n'           => (int) $c['n'],
					'name'        => self::name_of( $c['inv'] ),
					'city'        => (string) $c['inv']['city'],
					'email'       => (string) $c['inv']['email'],
					'phone'       => (string) $c['inv']['phone'],
					'service'     => (string) $c['inv']['category'],
					'amount'      => ZSV_List::money( $c['inv']['amount'] ),
					'salesperson' => '' !== $who['name'] ? $who['name'] : $who['code'],
					'jobs'        => count( $c['jobs'] ),
					'work'        => implode( '; ', array_slice( explode( '; ', (string) $c['inv']['work_description'] ), 0, 4 ) ),
					'picked'      => ! empty( $c['picked'] ),
					'unscreened'  => ! empty( $c['unscreened'] ),
					'warn'        => (string) $c['warn'],
					'sure'        => ! empty( $c['sure'] ),
				);
			}, $this->list ),
		);
	}

	/** Somebody said who gets a follow-up. The others are remembered nowhere: the next batch may take them. */
	private function keep_ticked( array &$s, array $keep ): void {
		$no = array();
		foreach ( $this->list as $k => $c ) {
			if ( in_array( (int) $c['n'], $keep, true ) ) {
				continue;
			}
			self::count( $s, 'not_chosen' );
			ZSV_DB::disposition( 'not_chosen', array( 'invoice_id' => (int) $c['n'], 'batch_tag' => $s['tag'] ) );
			$no = ! empty( $c['picked'] ) ? array_merge( $no, array_map( 'intval', array_column( $c['jobs'], 'id' ) ) ) : $no;
			unset( $this->list[ $k ] );
		}
		$this->list = array_values( $this->list );
		$s['taken'] = count( $this->list );
		$s['phase'] = 'create';
		$this->keep_chosen();
		self::save( $s );
		ZSV_Picks::done_with( $no );   // somebody added them, and somebody said no
	}

	/** Open the follow-ups of the ticked customers, for as long as this step has time. */
	private function open_ticked( array &$s ): void {
		$done = 0;
		while ( $s['opened'] < count( $this->list ) && ( 0 === $done || $this->elapsed() <= self::STEP_S ) ) {
			$this->find_assignee( $s );
			if ( $this->elapsed() > self::CREATE_BY_S ) {
				break;
			}
			$code = $this->open_one( $s, $this->list[ $s['opened'] ] );
			self::count( $s, $code );
			$s['opened']++;
			$done++;
			self::save( $s );   // a follow-up that was opened is never forgotten, whatever ends this request
		}
		$s['over'] = $s['opened'] >= count( $this->list );
	}

	/** One ticked customer: what became of them. The rules are asked again: they may have changed while the batch waited. */
	private function open_one( array &$s, array $c ): string {
		global $wpdb;
		$say = static function ( string $code, array $more = array() ) use ( $s, $c ): string {
			foreach ( $c['jobs'] as $j ) {
				ZSV_DB::disposition( $code, array( 'invoice_id' => (int) $j['id'], 'batch_tag' => $s['tag'] ) + $more );
			}
			return $code;
		};
		$t   = ZSV_DB::leads_table();
		$had = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE batch_id = %d AND email = %s", (int) $s['row'], strtolower( (string) $c['inv']['email'] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
		if ( null === $had ) {
			return $say( 'create_failed', array( 'reason' => 'rows_unreadable' ) );
		}
		if ( (int) $had < 1 ) {   // otherwise a request that was cut off opened it already
			$no = $c['picked'] ? ( '' === $c['warn'] && '' !== $this->manager->picks()->warning( $c['inv'] ) ? 'do_not_survey' : '' ) : $this->manager->screen( $c['inv'] );
			if ( '' !== $no ) {
				return $say( $no, 'create_failed' === $no ? array( 'reason' => 'rows_unreadable' ) : array() );
			}
			$res = $this->manager->create_survey_lead( $c['inv'], (int) $s['row'], $s['assignee'] ?? null, array( 'jobs' => $c['jobs'], 'contact' => $c['contact'], 'picked' => $c['picked'], 'unscreened' => $c['unscreened'] ) );
			if ( empty( $res['ok'] ) ) {
				return $say( 'create_failed', array( 'reason' => (string) ( $res['reason'] ?? '' ) ) );
			}
		}
		$s['created']++;
		if ( $c['picked'] ) {
			ZSV_Picks::done_with( array_map( 'intval', array_column( $c['jobs'], 'id' ) ) );
		}
		return $say( 'created' );
	}

	/** Nothing (more) is to be made. A batch that made nothing leaves no line behind; those added by hand stay on their list. */
	private static function cancel( array $s ): array {
		self::finish( $s, 'stopped' );
		if ( (int) $s['created'] < 1 && (int) $s['row'] > 0 ) {
			global $wpdb;
			$b = ZSV_DB::batches_table();
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$b} WHERE id = %d", (int) $s['row'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $b is $wpdb->prefix plus a fixed table name; the id is a placeholder.
		}
		return array( 'cancelled' => true, 'done' => true ) + self::answer( $s );
	}

	private function outcome( array $s, array $raw, string $code, array $more = array() ): string {
		ZSV_DB::disposition( $code, array( 'invoice_id' => self::invoice_id( $raw ), 'batch_tag' => $s['tag'] ) + $more );
		return $code;
	}

	/**
	 * Every step of a batch in one call, for a caller with no page behind it: done, stopped, or RUN_S used up.
	 *
	 * @return array{fetched:int,created:int,dispositions:array<string,int>,done:bool,error?:string,message?:string}
	 */
	public function run( int $limit = 0 ): array {
		$from   = ZSV_Billing::now();
		$stalls = 0;
		$a      = $this->step( '', $limit );
		while ( empty( $a['error'] ) && ! $a['done'] && empty( $a['waiting'] ) && $stalls < self::STALLS && ZSV_Billing::now() - $from < self::RUN_S ) {
			$at     = $a['processed'];
			$a      = $this->step( $a['batch'], $limit );
			$stalls = (int) ( $a['processed'] ?? 0 ) > $at ? 0 : $stalls + 1;
		}
		if ( ! empty( $a['waiting'] ) ) {
			$a = self::refused( 'waiting', __( 'A batch is waiting in Surveys for somebody to look over its customers.', 'zorderz' ) ) + $a;
		}
		$out = array( 'fetched' => (int) ( $a['fetched'] ?? 0 ), 'created' => (int) ( $a['created'] ?? 0 ), 'dispositions' => (array) ( $a['stats'] ?? array() ), 'done' => ! empty( $a['done'] ) );
		unset( $out['dispositions']['created'] );
		return empty( $a['error'] ) ? $out : $out + array( 'error' => (string) $a['code'], 'message' => (string) $a['error'] );
	}

	/* ── what a page is told ────────────────────────────────────── */

	/**
	 * Where a batch stands. `as_of` is a day and a time in the site's own words; `source`, `why` and `days` are
	 * ZSV_Sources::$list; `back` says the billing system answered again while the batch ran on an older copy.
	 */
	private static function answer( array $s, bool $resumed = false ): array {
		return array(
			'batch'         => $s['id'],
			'done'          => (bool) $s['over'],
			'phase'         => $s['look'] ? (string) $s['phase'] : 'create',
			'moved'         => (int) $s['at'] + (int) $s['asked'] + (int) $s['tries'] + self::AI_TRIES * (int) $s['rounds'] + (int) $s['opened'],
			'chosen'        => (int) $s['taken'],
			'opened'        => (int) $s['opened'],
			'resumed'       => $resumed,
			'processed'     => (int) $s['at'],
			'total'         => (int) $s['total'],
			'fetched'       => (int) $s['fetched'],
			'created'       => (int) $s['created'],
			'stats'         => $s['stats'],
			'lookup_failed' => (int) ( $s['stats']['lookup_failed'] ?? 0 ),
			'source'        => (string) $s['source'],
			'as_of'         => $s['as_of'] ? ZSV_Settings::short_stamp( (int) $s['as_of'] ) : '',
			'why'           => (string) $s['why'],
			'days'          => (int) $s['days'],
			'contacts'      => (string) $s['contacts'],
			'lookup_why'    => (string) $s['lookup_why'],
			'back'          => (bool) $s['back'],
		);
	}

	private static function refused( string $code, string $sentence ): array {
		return array( 'done' => false, 'code' => $code, 'error' => $sentence );
	}

	/* ── one invoice's parts ────────────────────────────────────── */

	public static function invoice_id( array $inv ): int {
		return (int) ( $inv['invoiceid'] ?? $inv['id'] ?? 0 );
	}

	public static function customer_id( array $inv ): int {
		return (int) ( $inv['customerid'] ?? 0 );
	}

	/** An amount as the billing system writes it: a number, or { amount, code }. */
	public static function money( $v ): float {
		return is_array( $v ) ? (float) ( $v['amount'] ?? 0 ) : ( is_numeric( $v ) ? (float) $v : 0.0 );
	}

	/** An invoice nobody is surveyed about, whoever the customer is: something is still owed, or nothing was charged. */
	public static function not_paid( array $inv ): string {
		if ( self::money( $inv['outstanding'] ?? 0 ) > 0.01 ) {
			return 'source_disagreement';
		}
		return self::money( $inv['amount'] ?? 0 ) < 0.01 ? 'zero_value_document' : '';
	}

	/** The invoice with only the parts a batch reads (FIELDS, LINE), long texts cut. */
	public static function trimmed( array $inv ): array {
		$keep = static function ( array $from, array $keys ): array {
			$out = array();
			foreach ( $keys as $k ) {
				if ( isset( $from[ $k ] ) ) {
					$v         = $from[ $k ];
					$out[ $k ] = is_string( $v ) && strlen( $v ) > self::TEXT_MAX ? ( function_exists( 'mb_strcut' ) ? mb_strcut( $v, 0, self::TEXT_MAX, 'UTF-8' ) : substr( $v, 0, self::TEXT_MAX ) ) : $v;
				}
			}
			return $out;
		};
		$out          = $keep( $inv, self::FIELDS );
		$out['lines'] = array();
		foreach ( is_array( $inv['lines'] ?? null ) ? $inv['lines'] : array() as $line ) {
			if ( is_array( $line ) ) {
				$out['lines'][] = $keep( $line, self::LINE );
			}
		}
		return $out;
	}

	private static function count( array &$s, string $code, int $n = 1 ): void {
		$s['stats'][ $code ] = (int) ( $s['stats'][ $code ] ?? 0 ) + $n;
	}

	private function elapsed(): float {
		return ZSV_Billing::now() - $this->t0;
	}

	/* ── where it is kept ───────────────────────────────────────── */

	/** The batch that is waiting or being worked on, read straight from the options table (another worker wrote it), or null. */
	private static function state(): ?array {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::STATE_OPTION ) );
		$s   = null === $raw ? null : maybe_unserialize( $raw );
		if ( ! is_array( $s ) || empty( $s['id'] ) || ! isset( $s['at'], $s['total'], $s['touched'] ) ) {
			return null;
		}
		foreach ( array( self::STATE_OPTION, self::ITEMS_OPTION, self::CHOSEN_OPTION ) as $o ) {
			wp_cache_delete( $o, 'options' );
		}
		return $s + self::FRESH + array( 'look' => false, 'word' => '' );
	}

	private static function save( array &$s ): void {
		$s['touched'] = time();
		update_option( self::STATE_OPTION, $s, false );
	}

	private static function closed_up( string $option, array $v ): void {
		$text = (string) wp_json_encode( $v );
		update_option( $option, class_exists( 'ZDZ_Core_Crypto' ) ? ZDZ_Core_Crypto::encode( $text, ZDZ_Core_Crypto::PAIR ) : $text, false );
	}

	private static function opened( string $option ): array {
		$text = (string) get_option( $option, '' );
		$v    = json_decode( class_exists( 'ZDZ_Core_Crypto' ) ? ZDZ_Core_Crypto::plain( $text ) : $text, true );
		return is_array( $v ) ? $v : array();
	}

	private static function keep_items( array $items ): void {
		self::closed_up( self::ITEMS_OPTION, $items );
	}

	/** The batch's invoices, or none when they are not there or cannot be read (the site's keys changed since). */
	private static function kept_items(): array {
		return self::opened( self::ITEMS_OPTION );
	}

	private function keep_chosen(): void {
		if ( $this->list || $this->companies ) {
			self::closed_up( self::CHOSEN_OPTION, array( 'list' => $this->list, 'companies' => array_slice( array_unique( $this->companies ), 0, 40 ) ) );
		} else {
			delete_option( self::CHOSEN_OPTION );
		}
	}

	/** The batch is over: its numbers go on its row, and what was kept for it is thrown away. */
	private static function finish( array $s, string $status ): void {
		global $wpdb;
		$n = static function ( string $code ) use ( $s ): int { return (int) ( $s['stats'][ $code ] ?? 0 ); };
		if ( $s['row'] > 0 ) {
			$wpdb->update(
				ZSV_DB::batches_table(),
				array(
					'zero_amount'        => $n( 'zero_value_document' ),
					'no_email'           => $n( 'no_email' ),
					'duplicate_emails'   => $n( 'duplicate_customer' ),
					'excluded_companies' => $n( 'excluded_company' ),
					'already_surveyed'   => $n( 'recently_surveyed' ),
					'do_not_survey'      => $n( 'do_not_survey' ),
					'previously_seen'    => $n( 'previously_seen' ),
					'lookup_failed'      => $n( 'lookup_failed' ),
					'ai_flagged'         => $n( 'company' ),
					'not_chosen'         => $n( 'not_chosen' ),
					'eligible'           => (int) $s['created'] + $n( 'create_failed' ) + $n( 'not_chosen' ),
					'leads_created'      => (int) $s['created'],
					'errors'             => $n( 'create_failed' ),
					'status'             => $status,
				),
				array( 'id' => (int) $s['row'] ),
				array( '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s' ),
				array( '%d' )
			);
		}
		delete_option( self::STATE_OPTION );
		delete_option( self::ITEMS_OPTION );
		delete_option( self::CHOSEN_OPTION );
	}

	/** Nobody went on with it: what it did is on its row, the rest is for the next batch. */
	private static function drop( array $s ): void {
		error_log( sprintf( 'Zorderz Surveys: batch %s was left at %d of %d and is dropped; the next batch looks at the rest.', (string) ( $s['tag'] ?? '' ), $s['at'], $s['total'] ) );
		self::finish( $s, 'stopped' );
	}

	/** Once a day: a batch nobody went on with is dropped, so its invoices are not kept. */
	public static function tidy(): void {
		if ( 1 !== ZSV_Send_Once::take( self::lock_name() ) ) {
			return;   // it is being worked on
		}
		try {
			$s = self::state();
			if ( $s && time() - (int) $s['touched'] > self::KEEP_S ) {
				self::drop( $s );
			}
		} finally {
			ZSV_Send_Once::let_go( self::lock_name() );
		}
	}

	/** Per install, inside MySQL's 64 characters. */
	private static function lock_name(): string {
		global $wpdb;
		return 'zsv_batch_' . substr( md5( $wpdb->prefix . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) ), 0, 12 );
	}
}
