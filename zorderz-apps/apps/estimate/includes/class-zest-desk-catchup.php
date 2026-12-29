<?php
/**
 * ZEST_Desk_Catchup - the Document desk's line to the billing system.
 *
 * The desk's documents and payments live in the desk's own store (ZEST_Docs_Gate). While the line is on (option
 * zest_desk_catchup; off until an administrator turns it on), a job that runs every five minutes makes each waiting
 * document, and each payment, in the billing system (ZEST_Desk_Billing), oldest first. "Send this one" (send_one())
 * sends one by hand. Nothing here ever makes the billing system write to a customer.
 *
 * NEVER TWICE. For every document and every payment, in this order:
 *   1. It is claimed in the store. Each later change to it carries that claim's number, so a run that lost its claim
 *      changes nothing; what is sent is the text the claim answered, which is closed to edits from then on.
 *   2. This site writes down that it is about to send it (table zest_desk_made), and then what became of it.
 *   3. A document goes out with its temporary number in the reference field, a payment with its own id in the note.
 *   4. Made: recorded done. Plainly not made: back on the line. Anything else goes to "Check by hand", and only a person
 *      can send it again.
 *   5. A second try looks for that number, or that id, first. Found: recorded, not made again. Not clear: a person looks.
 * A store put back to an earlier copy forgets what was sent; this site's own note does not, so nothing it knows of is made
 * again without a person.
 *
 * ONE RUN (run_once()): the sign-in is checked, the billing system is asked whether it answers, and only then is anything
 * claimed. What an earlier run left to finish goes first (the Estimates rows, the links between an invoice and its
 * estimate, the references), then the line, then the invoices to mark as sent, then the approvals to pass on. Every
 * request ends inside the run's time; a write is only started with its full wait left. Two creates in a row refused the
 * same way stop the run, and three such runs in a row turn the line off.
 *
 * WHAT WAITS FOR A PERSON: a document without a salesperson, or without an email and a picked customer; one whose estimate
 * is not in the billing system yet; anything in "Check by hand" (each with a note that begins with its code).
 *
 * The parts: State (switch, sign-in, notes, "Dates to check"), Docs (one document, its customer, its estimate), Dates (a
 * document keeps its own date; the reference), Rows (Estimates' rows), Accept (approvals), Marks (marking invoices sent),
 * Pays (payments), Paper (what is written on a document). Log lines carry numbers, ids, codes and counts only.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interface-zest-desk-billing.php';
require_once __DIR__ . '/interface-zest-desk-billing-changes.php';
require_once __DIR__ . '/class-zest-desk-billing-freshbooks.php';
require_once __DIR__ . '/trait-zest-desk-catchup-state.php';
require_once __DIR__ . '/trait-zest-desk-catchup-docs.php';
require_once __DIR__ . '/trait-zest-desk-catchup-dates.php';
require_once __DIR__ . '/trait-zest-desk-catchup-rows.php';
require_once __DIR__ . '/trait-zest-desk-catchup-accept.php';
require_once __DIR__ . '/trait-zest-desk-catchup-marks.php';
require_once __DIR__ . '/trait-zest-desk-catchup-pays.php';
require_once __DIR__ . '/trait-zest-desk-catchup-paper.php';
require_once __DIR__ . '/trait-zest-desk-catchup-away.php';

final class ZEST_Desk_Catchup {

	use ZEST_Desk_Catchup_State;
	use ZEST_Desk_Catchup_Docs;
	use ZEST_Desk_Catchup_Dates;
	use ZEST_Desk_Catchup_Rows;
	use ZEST_Desk_Catchup_Accept;
	use ZEST_Desk_Catchup_Marks;
	use ZEST_Desk_Catchup_Pays;
	use ZEST_Desk_Catchup_Paper;
	use ZEST_Desk_Catchup_Away;

	/** The switch: 'on' or 'off' (nothing stored: off). */
	const OPTION   = 'zest_desk_catchup';
	const HOOK     = 'zest_desk_catchup_tick';
	const SCHEDULE = 'zest_desk_5min';
	const INTERVAL = 300;

	/** One run at a time: a row in the options table, "<unix time>:<this run's own token>". Older than LOCK_TTL: a dead run's. */
	const LOCK     = 'zest_desk_catchup_lock';
	const LOCK_TTL = 180;

	/** The last run's counts, for the administrator's panel. No personal data. */
	const LAST = 'zest_desk_catchup_last';

	/* The time rules, in seconds. */
	const RUN_S        = 45;   // a run ends inside this ...
	const REQUEST_S    = 50;   // ... and inside this from the start of the web request it runs in
	const MARGIN_S     = 3;    // every request ends this long before the run's end
	const REQ_S        = 10;   // the longest wait for one request to the billing system
	const STORE_S      = 5;    // the longest wait for one call to the store
	const CLAIM_MIN_S  = 25;   // nothing is claimed with less than this left
	const CREATE_MIN_S = 18;   // a write starts only with its full wait, a store call and the margin left
	const PING_S       = 8;

	/* How much one run takes on. */
	const BATCH          = 5;    // documents sent from one look at the line
	const QUEUE_LIMIT    = 20;   // documents seen in one look
	const LOOKS          = 20;   // store look-ups the lists of unfinished work may make, together
	const PENDING_WRITES = 2;    // billing writes those lists may make
	const NOSP_MOVES     = 20;   // documents without a salesperson moved to "Check by hand"
	const NOE_MAX        = 20;   // documents without an email counted

	/* When something gives up. */
	const STUCK_S      = 900;      // "sending" longer than this: its run died; to "Check by hand"
	const BACKS_LONG   = 12;       // the same, for a document that stands for an estimate of Estimates: nobody looks at the desk for it
	const BACKS_MAX    = 3;        // back on the line this many times for a COUNTED reason: to "Check by hand"
	const REF_TRIES    = 3;
	const ROW_TRIES    = 10;
	const DRAFT_TRIES  = 5;
	const MARK_TRIES   = 5;
	const SRC_DOWN_MAX = 3;        // times the store may fail to answer for an invoice's estimate before it counts
	const WAIT_FIRST_S = 900;      // an entry whose document is not done yet is looked at again after this, ...
	const WAIT_MAX_S   = 14400;    // ... doubling up to this, ...
	const WAIT_DROP_S  = 604800;   // ... and dropped with a note after seven days
	const LIST_CAP     = 200;      // entries a list of unfinished work keeps (the oldest go, each with a note)
	const DRAFTS_CAP   = 500;
	const DATES_CAP    = 200;

	/** The reasons whose "back" counts towards BACKS_MAX. "Not reached" and "out of time" never do. */
	const COUNTED = array( 'cannot_unlock', 'client_unknown', 'lookup_failed', 'source_not_ready' );

	/** Store errors that are the store's, not one document's: they stop a pass and never count. */
	const TRANSPORT = array( 'unreachable', 'timeout', 'bad_answer', 'server_error', 'unauthorized', 'not_configured' );

	/** Runs in a row stopped by creates the billing system refused the same way; STREAK_MAX of them turn the line off. */
	const STREAK     = 'zest_desk_write_streak';
	const STREAK_MAX = 3;

	/** The sign-in: running out within DUE seconds, last renewed more than AGE seconds ago: it is renewed first. */
	const SIGN_IN_DUE_S = 300;
	const SIGN_IN_AGE_S = 39600;

	/* Lists of work an earlier step left (options; desk document id => entry, unless said otherwise). */
	const MARK_SENT    = 'zest_desk_mark_sent';         // invoices to mark as sent
	const LEFT_DRAFTS  = 'zest_desk_left_drafts';       // billing invoice id => entry: still owing, looked at again
	const PAID_WATCH   = 'zest_desk_paid_watch';        // billing invoice id => entry: marked only once paid in full
	const REF_PENDING  = 'zest_desk_ref_pending';       // references still to set
	const ROW_PENDING  = 'zest_desk_row_pending';       // Estimates rows (and stamps) still to finish
	const LINK_PENDING = 'zest_desk_link_pending';      // invoices their estimate's row does not know yet
	const ACCEPT_LATER = 'zest_desk_accept_later';      // when an approval was last put off (it is tried last)
	const ACCEPT_MW    = 'zest_desk_accept_mw';         // the date before a status write that was not plainly answered
	const UNCOUNTED    = 'zest_desk_uncounted_backs';   // tries that sent nothing and never count
	const SRC_DOWN     = 'zest_desk_source_down';       // times the store did not answer for an invoice's estimate
	const UNSURE       = 'zest_desk_unsure';            // creates without a clear answer, looked for again: id => [ how often, not before ]
	const UNSURE_S     = 600;
	const UNSURE_MAX   = 6;

	/** What an administrator should know: codes, numbers, ids and sentences, the newest last. */
	const NOTES = 'zest_desk_admin_notes';

	/** "Dates to check", and how many went past DATES_CAP since they were last looked at. */
	const DATES_CHECK   = 'zest_desk_dates_check';
	const DATES_DROPPED = 'zest_desk_dates_dropped';

	/** 'on': an invoice that still owes is marked sent too, once its late reminders are plainly off (default off). */
	const OWING = 'zest_desk_owing_sent';

	/** Desk document id => user id: an administrator's choice of salesperson. */
	const OVERRIDE = 'zest_desk_for_override';

	/** The salesperson's notice when an approved estimate needs its agreement; and the once-only row behind it. */
	const AGR_ALERT = 'desk_agreement_due';
	const AGR_ONCE  = '_zest_desk_agr_';

	/** The notes the CRM lead worker may add (add_note()). */
	const LEAD_CODES = array( 'lead_not_made', 'lead_two', 'lead_not_finished' );

	/** The notes ZEST_Away may add (away_note()). */
	const AWAY_CODES = array( 'accept_left', 'customer_left', 'customer_refused', 'customer_late', 'total_differs' );

	/** Older draft invoices of the billing system's own that were emailed or paid on from the desk, to be marked sent. */
	const OLD_MARKS         = 'zest_desk_old_marks';
	const OLD_MARKS_MAX     = 500;
	const OLD_MARKS_LOCK    = '_zest_desk_old_marks_lock';
	const OLD_MARKS_PER_RUN = 10;

	/** The approval of an older estimate sent again from the desk, stamped within minutes ( billing id, try ). */
	const OLD_ACCEPT_HOOK    = 'zest_desk_old_accept';
	const OLD_ACCEPT_TRIES   = 5;
	const OLD_ACCEPT_RETRY_S = 300;
	const OLD_ACCEPT_LOCK_S  = 120;

	/** Reasons an invoice is marked sent only once it is paid in full, whatever the owing switch says. */
	const PAID_ONLY = array( 'not_emailed', 'unclear' );

	const DATE    = '/\A\d{4}-\d{2}-\d{2}\z/';
	const DOC_ID  = '/\Ad_[a-z0-9]{20}\z/';
	const TEMP    = '/\ADESK-(E|I)-\d{4}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}\z/';
	const BILL_ID = '[0-9A-Za-z_.:-]{1,64}';

	/** What a desk payment's note in the billing system carries, before the payment's id. Never translated: it is looked for. */
	const PAY_MARK = 'document desk ';

	/** The store keeps 300 characters of a note, and puts "interrupted; " in front of one when a run dies. */
	const NOTE_MAX = 280;

	/* ─────────────────────────── what one request keeps ─────────────────────────── */

	/** The desk's other parts, by what they are asked for (tests name their own; '' = that part is not there). */
	public static $parts = array(
		'gate'  => 'ZEST_Docs_Gate',
		'desk'  => 'ZEST_Desk',
		'old'   => 'ZEST_Desk_Old',
		'paper' => 'ZEST_Desk_Paper',
		'lead'  => 'ZEST_Desk_Lead',
		'watch' => 'ZEST_Accept_Watch',
		'terms' => 'ZEST_Terms_Note',
		'who'   => 'ZEST_Salesperson',
		'seal'  => 'ZEST_Sealed',
	);

	/** Tests: what answers as the billing system (callable), the sign-in (callable), "is this a copy" (bool). */
	public static $factory       = null;
	public static $sign_in_probe = null;
	public static $copy          = null;

	/** Tests: a clock in place of microtime( true ), and the web request's start on it. */
	public static $clock         = null;
	public static $request_start = null;

	private static $deadline   = 0.0;
	private static $lock_value = '';

	/** What went back on the line, or was passed over, in this run: never claimed twice in one run. */
	private static $backed = array();

	/** Entries of the lists already tried in this run ("ref:<id>", "row:<id>", ...). */
	private static $seen = array();

	/** An administrator pressed "Send this one": the switch is not asked. */
	private static $by_hand = false;

	/** Seconds the lists of unfinished work must leave for the claims after them. */
	private static $floor = 0.0;

	/** The document at hand stands for an estimate of Estimates (BACKS_LONG). */
	private static $patient = false;

	private static $looks    = 0;
	private static $writes   = 0;
	private static $no_email = 0;
	private static $no_sp    = 0;

	/** This run got an answer from the billing system; it read the line. */
	private static $reached = false;
	private static $queued  = false;

	/** The shape of the last create that was refused, and whether a second one alike stopped the run. */
	private static $refusal_sig = '';
	private static $write_stop  = false;

	/** The billing payments a person has already seen as this payment's possible twins. */
	private static $twins = array();

	/** The For list (uid => true), false when the desk has none to ask, null until asked; and whether it could not be read. */
	private static $people     = null;
	private static $people_bad = false;

	/** Every salesperson code in use: CODE => user ids. */
	private static $codes = null;

	/** The connected billing system, once looked for: an object, or false for none. */
	private static $billing = null;

	/* ─────────────────────────── wiring ─────────────────────────── */

	/** Before WordPress runs its own jobs in a request. */
	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- five minutes (INTERVAL): a document made on the desk reaches the billing system within minutes
		add_action( self::HOOK, array( __CLASS__, 'tick' ) );
		add_action( self::OLD_ACCEPT_HOOK, array( __CLASS__, 'old_accept' ), 10, 2 );
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
		self::sync_schedule();
	}

	public static function alert_type( $router ): void {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::AGR_ALERT, array(
				'label'            => __( 'Agreements due on desk estimates', 'zorderz' ),
				'description'      => __( 'A customer approved an estimate on the Document desk, and its agreement is to be made.', 'zorderz' ),
				'default_channels' => array( 'in_app', 'push' ),
				'source_plugin'    => 'estimate-creator',
				'category'         => 'sales',
			) );
		}
	}

	public static function register_schedule( $schedules ) {
		$schedules = is_array( $schedules ) ? $schedules : array();
		if ( ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array( 'interval' => self::INTERVAL, 'display' => __( 'Every 5 minutes (Document desk)', 'zorderz' ) );
		}
		return $schedules;
	}

	/** The desk's part under this name, when it is there and has $method; else ''. */
	private static function part( string $name, string $method = '' ): string {
		$c = (string) ( self::$parts[ $name ] ?? '' );
		return '' !== $c && class_exists( $c ) && ( '' === $method || method_exists( $c, $method ) ) ? $c : '';
	}

	/** Tests: a new request. */
	public static function flush(): void {
		self::$billing    = null;
		self::$people     = null;
		self::$people_bad = false;
		self::$codes      = null;
		self::$seen       = array();
		self::$backed     = array();
	}

	/* ─────────────────────────── the billing system ─────────────────────────── */

	/**
	 * The connected billing system, or null. Filter zest_desk_billing: an object of ZEST_Desk_Billing takes FreshBooks'
	 * place; false means none can take the desk's documents. It never throws.
	 */
	private static function billing(): ?ZEST_Desk_Billing {
		if ( null === self::$billing ) {
			try {
				$b = null !== self::$factory ? call_user_func( self::$factory ) : apply_filters( 'zest_desk_billing', null );
				if ( null === $b && null === self::$factory && ZEST_Desk_Billing_FreshBooks::connected() ) {
					$b = new ZEST_Desk_Billing_FreshBooks();
				}
			} catch ( \Throwable $e ) {
				$b = false;   // the desk's screens ask this too: they never break on it, and nothing is sent
				self::log( 'the billing system could not be set up (' . get_class( $e ) . '); taken as not connected.' );
			}
			self::$billing = $b instanceof ZEST_Desk_Billing ? $b : false;
		}
		return self::$billing instanceof ZEST_Desk_Billing ? self::$billing : null;
	}

	/** The connected billing system, for another part of the app that asks it something; null when none is. */
	public static function provider(): ?ZEST_Desk_Billing {
		return self::billing();
	}

	/** Is a billing system connected that can take the desk's documents? */
	public static function available(): bool {
		return null !== self::billing();
	}

	/** Its name as people know it, or ''. */
	public static function billing_label(): string {
		$b = self::billing();
		return null !== $b ? $b->name() : '';
	}

	/** A copy of the site never sends: the live site does, and the billing system is the same one for both. */
	private static function is_copy(): bool {
		if ( null !== self::$copy ) {
			return (bool) self::$copy;
		}
		return class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active();
	}

	/* ─────────────────────────── one run ─────────────────────────── */

	public static function tick(): void {
		self::run_once();
	}

	/**
	 * One run. Its counts are kept (last()). `why`: what kept it from running or stopped it, '' when it came to the end of
	 * the line by itself.
	 */
	public static function run_once(): array {
		$out = array(
			'ran' => false, 'why' => '', 'done' => 0, 'back' => 0, 'check' => 0, 'stuck' => 0, 'found' => 0, 'marked' => 0, 'left_draft' => 0,
			'accepted' => 0, 'accept_failed' => 0, 'accept_manual' => 0, 'accept_later' => 0, 'refs' => 0, 'rows' => 0, 'links' => 0,
			'no_salesperson' => 0, 'no_email' => 0, 'paused' => false,
		);
		if ( ! self::on() ) {
			$out['why'] = 'off';
			return $out;
		}
		$gate = self::part( 'gate' );
		if ( '' === $gate || ! $gate::configured() ) {
			$out['why'] = 'not_configured';
			return $out;
		}
		if ( self::is_copy() ) {
			$out['why'] = 'site_copy';
			return $out;
		}
		self::start_clock();
		if ( ! self::lock() ) {
			$out['why'] = 'busy';
			return $out;
		}
		try {
			$billing = self::billing();
			if ( null === $billing ) {
				$out['why'] = 'no_billing';
				return $out;
			}
			$sign_in = self::sign_in_gate();
			if ( '' !== $sign_in ) {
				$out['why'] = $sign_in;
				self::log( 'not run (' . $sign_in . '); nothing sent.' );
				return $out;
			}
			if ( ! self::record_ready() ) {
				$out['why'] = 'no_record';
				self::log( 'not run: what this site has sent could not be read; nothing sent.' );
				return $out;
			}
			$out['ran'] = true;
			if ( self::left() < self::CLAIM_MIN_S + self::PING_S ) {
				$out['why'] = 'budget';
				return $out;
			}
			$stuck = self::gate( 'fb.stuck', array( 'older_than_s' => self::STUCK_S ) );
			if ( empty( $stuck['ok'] ) ) {
				$out['why'] = 'store_unreachable';
				return $out;
			}
			$out['stuck'] = (int) ( $stuck['result']['moved'] ?? 0 );
			if ( $out['stuck'] > 0 && class_exists( 'ZEST_Away' ) ) {
				$out['stuck'] = max( 0, $out['stuck'] - self::take_up_again() );
			}

			// Does the billing system answer at all? Asked before anything is claimed, so that an outage moves nothing.
			$t = min( (float) self::PING_S, self::t_for( 1 ) );
			if ( $t < 2 || ! $billing->ping( (int) $t ) ) {
				$out['why'] = 'billing_down';
				if ( class_exists( 'ZEST_Away' ) && ZEST_Away::on() ) {
					ZEST_Away::silent();
				}
				return $out;
			}
			if ( class_exists( 'ZEST_Away' ) && ZEST_Away::on() ) {
				if ( ZEST_Away::was_silent() && ! self::documents_answer( $billing ) ) {   // half back: it answers, but not about documents
					$out['why'] = 'billing_down';
					ZEST_Away::silent();
					return $out;
				}
				ZEST_Away::heard();
			}
			self::$reached = true;

			self::$floor  = (float) self::CLAIM_MIN_S;
			$out['rows']  = self::row_pass();
			$out['links'] = self::link_pass();
			$out['refs']  = self::ref_pass( $billing );

			if ( class_exists( 'ZEST_Away' ) ) {
				ZEST_Away::tend( 10 );   // the estimates Estimates handed over, as they are now
			}
			self::the_line( $billing, $out );

			if ( self::$people_bad && in_array( $out['why'], array( '', 'no_progress' ), true ) ) {
				$out['why'] = 'no_people';
			}
			if ( 'no_email' !== $out['why'] && self::$queued ) {
				self::clear_note( 'no_email', self::line_label() );
			}
			if ( in_array( $out['why'], array( '', 'budget', 'no_progress', 'no_people', 'no_email' ), true ) ) {
				$m                  = self::mark_pending( $billing );
				$out['marked']     += $m['marked'];
				$out['left_draft'] += $m['left_draft'];
				$out['marked']     += self::drafts_pass( $billing );
				$m                  = self::old_marks_pass( $billing );
				$out['marked']     += $m['marked'];
				$out['left_draft'] += $m['left_draft'];
			}
			if ( in_array( $out['why'], array( '', 'budget', 'no_progress', 'missing_body', 'no_people', 'no_email' ), true ) ) {
				self::accept_pass( $billing, $out );
			}
			// What this run itself left to finish, with whatever time is left.
			if ( ! in_array( $out['why'], array( 'store_unreachable', 'off', 'error', 'no_people', 'unseal_failed', 'billing_down', 'billing_refusing' ), true ) && ! self::$people_bad && self::still_on() ) {
				self::$floor   = 0.0;
				$out['rows']  += self::row_pass();
				$out['links'] += self::link_pass();
				$out['refs']  += self::ref_pass( $billing );
			}
			$out['no_email'] = self::$no_email;
			self::after_run( $out );
		} catch ( \Throwable $e ) {
			$out['why'] = 'error';
			self::log( 'a run stopped on ' . get_class( $e ) . '.' );
		} finally {
			self::unlock();
			$out['at'] = self::iso();
			update_option( self::LAST, $out, false );
			if ( class_exists( 'ZEST_Away' ) ) {
				ZEST_Away::watch( $out );
			}
			if ( $out['ran'] ) {
				self::log( sprintf(
					'done %d, back %d, check %d, found %d, stuck %d, marked sent %d, left a draft %d, accepted %d, not accepted %d, references %d%s.',
					$out['done'], $out['back'], $out['check'], $out['found'], $out['stuck'], $out['marked'], $out['left_draft'], $out['accepted'], $out['accept_failed'], $out['refs'],
					'' !== $out['why'] ? ', stopped: ' . $out['why'] : ''
				) );
			}
		}
		return $out;
	}

	/** The line itself: looked at again until it is empty, nothing moves any more, or something stops the run. */
	private static function the_line( ZEST_Desk_Billing $billing, array &$out ): void {
		while ( '' === $out['why'] ) {
			if ( self::left() < self::CLAIM_MIN_S ) {
				$out['why'] = 'budget';
				return;
			}
			$q = self::gate( 'fb.queue', array( 'limit' => self::QUEUE_LIMIT ) );
			if ( empty( $q['ok'] ) ) {
				$out['why'] = 'store_unreachable';
				return;
			}
			self::$queued = true;
			$docs         = is_array( $q['result']['docs'] ?? null ) ? $q['result']['docs'] : array();
			$pays         = is_array( $q['result']['pays'] ?? null ) ? $q['result']['pays'] : array();
			$missing      = is_array( $q['result']['missing_body'] ?? null ) ? array_map( 'strval', $q['result']['missing_body'] ) : array();
			if ( $missing ) {
				self::log( count( $missing ) . ' document(s) skipped: the store is missing their text.' );
				$docs = array_values( array_filter( $docs, static function ( $it ) use ( $missing ) {
					return ! in_array( (string) ( $it['doc']['id'] ?? '' ), $missing, true );
				} ) );
			}
			$seen = count( $docs );
			list( $docs, $held ) = self::take( $docs );
			if ( self::$people_bad ) {
				$docs = array();   // nobody can be told to have no salesperson: no document moves in this run
			}
			if ( ! $docs && ! $pays && $seen >= self::QUEUE_LIMIT && ! self::$people_bad ) {
				$docs = self::behind( array_map( static function ( $it ) { return (string) ( $it['doc']['id'] ?? '' ); }, (array) $q['result']['docs'] ) );
			}
			if ( ! $docs && ! $pays ) {
				if ( $missing ) {
					$out['why'] = 'missing_body';
				} elseif ( $held > 0 && $held >= $seen && $seen >= self::QUEUE_LIMIT ) {
					$out['why'] = 'no_email';
					self::admin_note( 'no_email', self::line_label(), '', sprintf(
						/* translators: %d: a number of documents */
						__( 'The %d oldest documents waiting have no email and no customer picked, so the ones behind them cannot be reached. Add their emails, or pick their customers, on the desk.', 'zorderz' ), $seen
					) );
				}
				return;
			}
			$moved = 0;
			foreach ( array( 'doc' => $docs, 'pay' => $pays ) as $kind => $items ) {
				foreach ( $items as $item ) {
					if ( '' !== $out['why'] ) {
						break 2;
					}
					if ( ! self::still_on() ) {
						$out['why'] = 'off';
						break 2;
					}
					if ( self::left() < self::CLAIM_MIN_S ) {
						$out['why'] = 'budget';
						break 2;
					}
					$id = (string) ( 'doc' === $kind ? ( $item['doc']['id'] ?? '' ) : ( $item['id'] ?? '' ) );
					if ( isset( self::$backed[ $kind . ':' . $id ] ) || self::rests( $id ) || ( 'doc' === $kind && self::$people_bad ) ) {
						continue;
					}
					$r = 'doc' === $kind ? self::one_doc( $billing, (array) $item ) : self::one_pay( $billing, (array) $item );
					if ( 'skipped' !== $r['to'] ) {
						$moved++;
					}
					self::count( $out, $r );
					if ( '' !== $r['stop'] ) {
						$out['why'] = $r['stop'];
					}
				}
			}
			if ( 0 === $moved && '' === $out['why'] ) {
				$out['why'] = 'no_progress';
			}
		}
	}

	/**
	 * Which of the documents on the line are taken now: [ taken, held back ]. One without an email or a picked customer is
	 * left where it is, unclaimed; one without a salesperson goes to "Check by hand" and takes no place in the batch.
	 */
	private static function take( array $docs ): array {
		$take = array();
		$ok   = 0;
		$held = 0;
		foreach ( $docs as $it ) {
			$id = (string) ( $it['doc']['id'] ?? '' );
			if ( isset( self::$backed[ 'doc:' . $id ] ) || self::rests( $id ) || self::lags_behind( (array) $it ) || self::customer_first( (array) $it ) ) {
				continue;
			}
			if ( self::no_email_yet( (array) $it ) ) {
				$held++;
				if ( ! isset( self::$backed[ 'noemail:' . $id ] ) && self::$no_email < self::NOE_MAX ) {
					self::$no_email++;
					self::$backed[ 'noemail:' . $id ] = true;
				}
				continue;
			}
			if ( self::no_salesperson_yet( (array) $it ) ) {
				if ( self::$no_sp < self::NOSP_MOVES ) {
					self::$no_sp++;
					$take[] = $it;
				}
				continue;
			}
			if ( $ok < self::BATCH ) {
				$ok++;
				$take[] = $it;
			}
		}
		return array( $take, $held );
	}

	private static function start_clock(): void {
		self::$backed      = array();
		self::$seen        = array();
		self::$people      = null;
		self::$people_bad  = false;
		self::$codes       = null;
		self::$no_sp       = 0;
		self::$no_email    = 0;
		self::$looks       = 0;
		self::$writes      = 0;
		self::$floor       = (float) self::CLAIM_MIN_S;
		self::$refusal_sig = '';
		self::$write_stop  = false;
		self::$reached     = false;
		self::$queued      = false;
		if ( class_exists( 'ZEST_Away_Client' ) ) {
			ZEST_Away_Client::flush();
		}
		self::$deadline    = self::now() + self::RUN_S;
		$began             = null !== self::$request_start ? (float) self::$request_start
			: ( null === self::$clock && isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null );
		if ( null !== $began ) {
			self::$deadline = min( self::$deadline, $began + self::REQUEST_S );
		}
	}

	/** One document's or payment's result, added to the run's counts (with those that went along with it). */
	private static function count( array &$out, array $r ): void {
		if ( in_array( $r['to'], array( 'done', 'back', 'check' ), true ) ) {
			$out[ $r['to'] ]++;
		}
		foreach ( array( 'found' => 'found', 'marked' => 'marked', 'left_draft' => 'left_draft', 'no_sp' => 'no_salesperson' ) as $k => $to ) {
			$out[ $to ] += empty( $r[ $k ] ) ? 0 : 1;
		}
		foreach ( (array) ( $r['also'] ?? array() ) as $more ) {
			self::count( $out, $more );
		}
	}

	/* ─────────────────────────── send this one ─────────────────────────── */

	/**
	 * Send one waiting document now, by an administrator's hand: the same steps and the same guards as a run, the switch not
	 * asked. { ok, code, number, note, fb_number? }: note is ready to show.
	 */
	public static function send_one( string $doc_id ): array {
		$res = array( 'ok' => false, 'code' => '', 'number' => '', 'note' => '' );
		$say = static function ( string $code, string $note ) use ( &$res ): array {
			$res['code'] = $code;
			$res['note'] = $note;
			return $res;
		};
		if ( 1 !== preg_match( self::DOC_ID, $doc_id ) ) {
			return $say( 'not_found', __( 'That document was not found.', 'zorderz' ) );
		}
		$gate = self::part( 'gate' );
		if ( '' === $gate || ! $gate::configured() ) {
			return $say( 'not_configured', __( 'The Document desk is not set up on this site.', 'zorderz' ) );
		}
		if ( self::is_copy() ) {
			return $say( 'site_copy', __( 'This is a copy of the site, so nothing is sent from here.', 'zorderz' ) );
		}
		self::start_clock();
		if ( ! self::lock() ) {
			return $say( 'busy', __( 'Another send to the billing system is running right now. Try again in a minute.', 'zorderz' ) );
		}
		self::$by_hand = true;
		self::$floor   = 0.0;
		try {
			$billing = self::billing();
			if ( null === $billing ) {
				return $say( 'no_billing', __( 'No billing system is connected on this site; nothing was sent.', 'zorderz' ) );
			}
			$sign_in = self::sign_in_gate();
			if ( '' !== $sign_in ) {
				return $say( $sign_in, self::sign_in_words( $sign_in ) );
			}
			if ( ! self::record_ready() ) {
				return $say( 'no_record', ucfirst( self::words( 'NO_RECORD' ) ) );
			}
			if ( self::left() < self::CLAIM_MIN_S + self::PING_S ) {
				return $say( 'budget', self::words( 'NO_TIME' ) );
			}
			$t = min( (float) self::PING_S, self::t_for( 1 ) );
			if ( $t < 2 || ! $billing->ping( (int) $t ) ) {
				return $say( 'billing_down', __( 'The billing system is not answering; nothing was sent.', 'zorderz' ) );
			}
			$ans = self::send_target( $billing, $doc_id, $res, $say );
			if ( ! in_array( $ans['code'], array( 'billing_down', 'store_unreachable', 'budget', 'no_people' ), true ) && self::left() >= self::CREATE_MIN_S ) {
				self::row_pass();
				self::link_pass();
				self::ref_pass( $billing );
			}
			return $ans;
		} catch ( \Throwable $e ) {
			self::log( 'Send this one stopped on ' . get_class( $e ) . '.' );
			return $say( 'error', __( 'Something went wrong; nothing more was sent. Look at the document before trying again.', 'zorderz' ) );
		} finally {
			self::$by_hand = false;
			self::unlock();
		}
	}

	/** send_one()'s document: read, checked and sent, and what became of it in words. */
	private static function send_target( ZEST_Desk_Billing $billing, string $doc_id, array &$res, callable $say ): array {
		$g = self::gate( 'doc.get', array( 'id' => $doc_id ) );
		if ( empty( $g['ok'] ) || ! is_array( $g['result']['doc'] ?? null ) ) {
			return 'not_found' === (string) ( $g['error'] ?? '' )
				? $say( 'not_found', __( 'That document was not found.', 'zorderz' ) )
				: $say( 'store_unreachable', __( 'The desk\'s storage did not answer; nothing was sent.', 'zorderz' ) );
		}
		$row           = $g['result']['doc'];
		$item          = array( 'doc' => $row, 'body' => (string) ( $g['result']['body'] ?? '' ) );
		$state         = (string) ( $row['fb_state'] ?? '' );
		$void          = 'void' === (string) ( $row['status'] ?? '' );
		$res['number'] = (string) ( $row['number'] ?? '' );
		if ( $void ) {
			self::forget_counts( $doc_id );
		}
		if ( 'waiting' !== $state || $void ) {
			return $say( 'not_waiting', self::words( 'NOT_WAITING' ) );
		}
		if ( self::no_email_yet( $item ) ) {
			return $say( 'no_email', self::words( 'NO_EMAIL' ) );
		}
		if ( self::no_salesperson_yet( $item ) ) {
			return self::people_unreadable()
				? $say( 'no_people', __( 'The list of salespeople could not be read; nothing was sent. Try again in a minute.', 'zorderz' ) )
				: $say( 'no_salesperson', __( 'No salesperson: an administrator can choose one on its card in What will be sent.', 'zorderz' ) );
		}
		if ( self::left() < self::CLAIM_MIN_S ) {
			return $say( 'budget', self::words( 'NO_TIME' ) );
		}
		$r = self::one_doc( $billing, array( 'doc' => $row ) );
		if ( 'done' === $r['to'] ) {
			$no                    = (string) ( $r['fb_number'] ?? '' );
			$res['ok']             = true;
			$res['fb_number']      = $no;
			$pays                  = count( array_filter( (array) ( $r['also'] ?? array() ), static function ( $x ) {
				return 'done' === ( $x['to'] ?? '' );
			} ) );
			if ( ! empty( $r['found'] ) ) {
				/* translators: %s: a document number in the billing system */
				$said = '' !== $no ? sprintf( __( 'It was in the billing system already as #%s; recorded, not made twice.', 'zorderz' ), $no ) : __( 'It was in the billing system already; recorded, not made twice.', 'zorderz' );
			} else {
				/* translators: %s: a document number in the billing system */
				$said = '' !== $no ? sprintf( __( 'Sent to the billing system as #%s.', 'zorderz' ), $no ) : __( 'Sent to the billing system.', 'zorderz' );
			}
			if ( $pays > 0 ) {
				/* translators: %d: how many payments */
				$said .= ' ' . sprintf( _n( '%d payment recorded.', '%d payments recorded.', $pays, 'zorderz' ), $pays );
			}
			if ( ! empty( $r['marked'] ) ) {
				$said .= ' ' . __( 'Marked sent (no email).', 'zorderz' );
			}
			if ( '' !== (string) ( $r['stop'] ?? '' ) ) {
				$said .= ' ' . __( 'The rest waits for the next run.', 'zorderz' );
			}
			return $say( empty( $r['found'] ) ? 'done' : 'found', $said );
		}
		if ( in_array( $r['to'], array( 'back', 'check' ), true ) ) {
			$note = (string) ( $r['note'] ?? '' );
			$code = (string) preg_replace( '/[^a-z_]/', '', (string) strstr( $note . ':', ':', true ) );
			return $say( '' !== $code ? $code : $r['to'], $note );
		}
		$stop = (string) ( $r['stop'] ?? '' );
		return '' !== $stop
			/* translators: %s: a code such as store_unreachable */
			? $say( $stop, sprintf( __( 'It was not recorded as sent (%s). Look at the document before trying again.', 'zorderz' ), $stop ) )
			: $say( 'not_waiting', self::words( 'NOT_WAITING' ) );
	}

	/* ─────────────────────────── the store, and what a run may do ─────────────────────────── */

	private static function gate( string $op, array $args ): array {
		$gate = self::part( 'gate' );
		return '' !== $gate ? (array) $gate::call( $op, $args, self::STORE_S ) : array( 'ok' => false, 'error' => 'not_configured' );
	}

	/** A sealed text opened, or null. */
	private static function unseal( $blob ): ?array {
		$gate = self::part( 'gate' );
		$v    = '' !== $gate && is_string( $blob ) && '' !== $blob ? $gate::unseal( $blob ) : null;
		return is_array( $v ) ? $v : null;
	}

	/** Back on the line; or, for a COUNTED reason that came up BACKS_MAX times, to "Check by hand". */
	private static function back( string $kind, string $id, string $ref, int $tries, string $code, string $note, string $stop, ?int $counted = null ): array {
		$n = null === $counted ? $tries : $counted;
		if ( in_array( $code, self::COUNTED, true ) && $n >= ( self::$patient ? self::BACKS_LONG : self::BACKS_MAX ) ) {
			/* translators: %d: how many times it was tried */
			return self::move( 'check', $kind, $id, $ref, $tries, $code . ': ' . $note . ' ' . sprintf( __( '(%d tries)', 'zorderz' ), $n ), $stop );
		}
		return self::move( 'back', $kind, $id, $ref, $tries, $code . ': ' . $note, $stop );
	}

	/** One change of state in the store, with the claim's number. "bad_state": another claim has it now; it is left alone. */
	private static function move( string $where, string $kind, string $id, string $ref, int $tries, string $note, string $stop ): array {
		$op = 'back' === $where ? 'fb.back' : 'fb.check';
		if ( 'pay' === $kind ) {
			foreach ( array_unique( self::$twins ) as $twin ) {
				if ( 1 !== preg_match( '/\stwin=' . preg_quote( $twin, '/' ) . '(?:\s|\z)/', $note ) ) {
					$note .= ' twin=' . $twin;
				}
			}
		}
		$stored = self::note( $note );
		$r      = self::gate( $op, array( 'kind' => $kind, 'id' => $id, 'tries' => $tries, 'note' => $stored ) );
		if ( ! empty( $r['ok'] ) ) {
			if ( 'back' === $where ) {
				self::$backed[ $kind . ':' . $id ] = true;
			} elseif ( 'doc' === $kind ) {
				self::forget_counts( $id );
			}
			return array( 'to' => $where, 'stop' => $stop, 'note' => $stored );
		}
		if ( 'bad_state' === (string) ( $r['error'] ?? '' ) ) {
			self::log( $ref . ' is another claim\'s now; left alone.' );
			return array( 'to' => 'skipped', 'stop' => $stop );
		}
		self::log( 'the store did not take ' . $op . ' for ' . $ref . '.' );
		return array( 'to' => 'skipped', 'stop' => 'store_unreachable' );
	}

	/**
	 * A note as the store keeps it (it is readable there): no email address, no phone number, one line, cut on a whole
	 * letter. The marks at its end (which customer was found, which payments a person has seen) are kept whole.
	 */
	private static function note( string $n ): string {
		$tail = '';
		if ( 1 === preg_match( '/(?:\s+(?:client=' . self::BILL_ID . '@v\d{1,9}|twin=' . self::BILL_ID . '))+\s*\z/', $n, $m ) ) {
			$n     = substr( $n, 0, -strlen( $m[0] ) );
			$marks = (array) preg_split( '/\s+/', trim( $m[0] ) );
			while ( count( $marks ) > 1 && strlen( implode( ' ', $marks ) ) > 200 ) {
				array_splice( $marks, 0 === strpos( (string) $marks[0], 'client=' ) ? 1 : 0, 1 );   // the oldest twin goes first
			}
			$tail = ' ' . implode( ' ', $marks );
		}
		$n    = (string) preg_replace( '/[^\s@"\'<>()]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u', '[email]', $n );
		$n    = (string) preg_replace( '/\+\d[\d\s().-]{6,20}\d|(?<![=#\d])\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}\b|(?<![=#\w-])\(?0\d[\d\s().-]{6,16}\d\b/', '[number]', $n );   // the gateway's own pattern
		$n    = trim( (string) preg_replace( '/\s+/', ' ', $n ) );
		$room = self::NOTE_MAX - strlen( $tail );
		if ( strlen( $n ) > $room ) {
			$n = function_exists( 'mb_strcut' ) ? mb_strcut( $n, 0, $room, 'UTF-8' ) : substr( $n, 0, $room );
		}
		return $n . $tail;
	}

	/** The customer a try has found, kept at the end of its note for the next try, and good only for this version of the document. */
	private static function client_tail( string $client_id, int $version ): string {
		return '' !== self::bill_id( $client_id ) && $version > 0 ? ' client=' . $client_id . '@v' . $version : '';
	}

	private static function client_hint( string $note, int $version ): string {
		return $version > 0 && 1 === preg_match( '/(?:\A|\s)client=(' . self::BILL_ID . ')@v(\d{1,9})\b/', $note, $m ) && (int) $m[2] === $version ? self::bill_id( $m[1] ) : '';
	}

	/* ─────────────────────────── one run at a time ─────────────────────────── */

	private static function lock(): bool {
		self::$lock_value = self::take_named( self::LOCK, self::LOCK_TTL );
		return '' !== self::$lock_value;
	}

	private static function unlock(): void {
		if ( '' !== self::$lock_value ) {
			self::drop_named( self::LOCK, self::$lock_value );
			self::$lock_value = '';
		}
	}

	/**
	 * A named lock as one row of the options table: "<unix time>:<own token>". Taken by one INSERT, or by one UPDATE that
	 * names the old value exactly, when that is older than $ttl (its holder died); so two can never both have it. '' = held.
	 */
	private static function take_named( string $name, int $ttl ): string {
		global $wpdb;
		$val = time() . ':' . bin2hex( random_bytes( 8 ) );
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			return add_option( $name, $val, '', false ) ? $val : '';
		}
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $val ) ) ) {
			return $val;
		}
		$cur = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		$at  = (int) strtok( $cur, ':' );
		if ( '' !== $cur && ( $at <= 0 || time() - $at > $ttl )
			&& 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $val, $name, $cur ) ) ) {
			return $val;
		}
		return '';
	}

	/** Given back only by whoever holds it. */
	private static function drop_named( string $name, string $val ): void {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $val ) );
			wp_cache_delete( $name, 'options' );
		} elseif ( get_option( $name ) === $val ) {
			delete_option( $name );
		}
	}

	/**
	 * $f() while the named lock is held, after waiting up to $wait seconds for it. Still held by another request then: $or_skip
	 * answers null and does nothing; else $f() runs without it, which a log line says.
	 */
	public static function locked( string $name, callable $f, int $ttl = 30, float $wait = 3.0, bool $or_skip = false ) {
		$mine = self::take_named( $name, $ttl );
		$end  = microtime( true ) + $wait;
		while ( '' === $mine && microtime( true ) < $end ) {
			usleep( 50000 );
			$mine = self::take_named( $name, $ttl );
		}
		if ( '' === $mine ) {
			if ( $or_skip ) {
				return null;
			}
			self::log( $name . ' was held by another request; changed without it.' );
		}
		try {
			return $f();
		} finally {
			if ( '' !== $mine ) {
				self::drop_named( $name, $mine );
			}
		}
	}

	/** Forget what this request has cached of one option, so the next read is the stored one. */
	public static function fresh_option( string $name ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}
		if ( function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' ) ) {
			$none = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $none ) && isset( $none[ $name ] ) ) {
				unset( $none[ $name ] );
				wp_cache_set( 'notoptions', $none, 'options' );
			}
		}
	}

	/* ─────────────────────────── time ─────────────────────────── */

	private static function now(): float {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	private static function left(): float {
		return self::$deadline - self::now();
	}

	/** How long each of $requests requests may wait and still leave a store call and the margin. */
	private static function t_for( int $requests ): float {
		return min( (float) self::REQ_S, ( self::left() - self::STORE_S - self::MARGIN_S ) / max( 1, $requests ) );
	}

	private static function store_ok(): bool {
		return self::left() >= self::STORE_S + self::MARGIN_S;
	}

	/** A write starts only when its whole wait, and the store call that records it, still fit. */
	private static function write_ok(): bool {
		return self::left() >= self::CREATE_MIN_S && self::t_for( 1 ) >= (float) self::REQ_S;
	}

	private static function iso(): string {
		return gmdate( 'Y-m-d\TH:i:s\Z' );
	}

	/* ─────────────────────────── shapes ─────────────────────────── */

	/** An id in the billing system, as text; '' when it is none ("manual" marks a document a person entered there). */
	private static function bill_id( $v ): string {
		$s = is_scalar( $v ) ? (string) $v : '';
		return 1 === preg_match( '/\A' . self::BILL_ID . '\z/', $s ) && ! in_array( $s, array( '0', 'manual' ), true ) ? $s : '';
	}

	/** A document number in the billing system, as text; '' when it is none. */
	private static function bill_no( $v ): string {
		$s = is_scalar( $v ) ? trim( (string) $v ) : '';
		return ZDZ_Doc_Number::ok( $s ) ? $s : '';
	}

	/** A day as Y-m-d, or ''. */
	private static function ymd( $v ): string {
		$s = is_scalar( $v ) ? trim( (string) $v ) : '';
		return 1 === preg_match( self::DATE, $s ) && checkdate( (int) substr( $s, 5, 2 ), (int) substr( $s, 8, 2 ), (int) substr( $s, 0, 4 ) ) ? $s : '';
	}

	private static function log( string $words ): void {
		error_log( 'Zorderz Document desk: ' . $words );
	}
}
