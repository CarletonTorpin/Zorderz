<?php
/**
 * ZEST_Desk_Lead - the CRM lead of an estimate, made on the Document desk or in Estimates: one, never two.
 *
 * The desk's first email of an estimate, the hand-on once a billing system has given it its own number, and Estimates' first
 * save of one (ZEST_Estimate_Lead) only write down that there is something to do (a marker) and set the worker going. The
 * worker (WP-Cron) does the asking, a few estimates at a time, so nobody waits for the CRM.
 *
 * Who gets a lead: an estimate made on the desk. Never an invoice, an older document sent again under a linked number, a void
 * one, or one that may be in the billing system already. An estimate made from one that has a lead, or whose lead is on its
 * way, gets a note on that lead instead of a lead of its own.
 *
 * And an estimate made in Estimates: its marker's id is "e_" and its row's, and it starts where one of the desk's stands once
 * the billing system has it (s none, cu due, fb its own row), so every step from there on is the same. What its lead holds is
 * ZEST_Estimate_Lead's to say. There is one worker for both: two estimates of one new customer never make two contacts.
 *
 * Never two:
 *   - one marker per estimate, made by the database (INSERT IGNORE); every change replaces exactly the marker that was read;
 *   - one worker at a time (a lock row, taken over when it is stale), one step per estimate at a time (a named lock);
 *   - the contact is found or made first, and its id kept, before any lead is asked for;
 *   - a make that was not plainly answered leaves "unclear": the next try looks first, among that contact's leads, and only two
 *     look-ups that find nothing, a quarter of an hour apart, let a lead be asked for again. A look-up that could not tell
 *     makes nothing. A make whose request the host ended is read as unclear too;
 *   - Estimates' row takes a lead only while it has none. One that has another keeps it, and an administrator is told.
 *
 * Never stuck: a run sets the next one for the earliest marker still due; while it works, a safety tick waits just past its
 * lock; and twice a day a backstop runs whatever is due, so that one lost event never ends it. A step that stops on an error
 * counts as a try and goes to the end of the line. After LEAD_TRIES an administrator is told, with numbers only. One of the
 * desk's is then left until the billing system has it; one made in Estimates has no such second chance, so it is tried on, up
 * to ROW_TRIES (some three days), before it is left.
 *
 * The marker (option zest_desk_lead_<the estimate's id>, JSON, not autoloaded) holds states, numbers, ids and times, never a
 * name, an address or a phone:
 *
 *   s, o          none | queued | note_due | making | unclear | made | noted | failed | void; o: the state "no lead" returns to
 *   num           the desk's number (made in Estimates: the estimate's own)
 *   src           { lead, contact, num, row } of the estimate it was made from; lead '': it is on its way, and waited for
 *   kc, ke        the CRM contact its lead goes on; a hash of the email address it was found by
 *   lead, contact, with    its lead, that lead's contact, the number the lead was made with
 *   mg, at, tok   a make under way: its number, when, whose
 *   mk, mh, ms    the number of a make nobody answered (a lead may exist under it); all of those; when it began
 *   looks, lk, lg look-ups that found nothing; when the first did; one counted before it asked
 *   tries, ct, nt tries at the first email, tries once in the billing system, tries of the note
 *   cu, fb, cp    the billing system's part: due | done | failed; its { id, num, row, total }; the steps done
 *   next, gap     when it is due next; the rest before that
 *   why, rv, q, dn, hk   the last outcome, the revision, queued at, finished at, last looked for a missed hand-on
 *
 * Each kind is off until an administrator switches it on (ZEST_Crm_Lead_Settings). Filters zest_desk_leads and
 * zest_estimate_leads: false stops that kind at once.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-crm-lead.php';
require_once __DIR__ . '/class-zest-crm-lead-settings.php';
require_once __DIR__ . '/class-zest-crm-keep.php';
require_once __DIR__ . '/trait-zest-desk-lead-marks.php';

final class ZEST_Desk_Lead {

	use ZEST_Desk_Lead_Marks;

	const HOOK     = 'zest_desk_lead_tick';       // single events: the worker
	const BACKSTOP = 'zest_desk_lead_backstop';   // twice a day
	const FILTER   = 'zest_desk_leads';
	const LOCK     = 'zest_desk_lead_lock';       // "<unix time>:<this run's token>"
	const LOCK_S   = 300;
	const MARK     = 'zest_desk_lead_';           // + the estimate's id: its marker
	const KEPT     = 'zest_desk_led_';            // + the estimate's id: which lead it has, once its marker is gone

	/** How a marker's id begins: one of the desk's estimates (its id in the store), one made in Estimates (then its row's id). */
	const DOC = 'd_';
	const ROW = 'e_';

	const LEAD_PER_RUN    = 2;         // estimates a run
	const LEAD_RUN_S      = 25;        // none is started later than this in a run (or in the request that carries it)
	const LEAD_STALE_S    = 300;       // a make this old never got its answer
	const LEAD_LOOK_GAP_S = 900;       // between the two look-ups that must both find nothing
	const LEAD_TRIES      = 5;
	const ROW_TRIES       = 20;        // the same for one made in Estimates: some three days
	const NOTE_TRIES      = 2;
	const REST_FIRST_S    = 900;       // a rest after a try that failed: 15 minutes, doubling ...
	const REST_MAX_S      = 14400;     // ... to 4 hours
	const SOON_S          = 30;        // the first tick comes this soon ...
	const DUE_WITHIN_S    = 600;       // ... unless one is due within this
	const AGAIN_S         = 60;        // the next run: never sooner
	const KEEP_S          = 7776000;   // a finished marker is kept 90 days
	const PRUNE_MAX       = 50;        // markers taken away in a run
	const SCAN_MAX        = 2000;
	const CAS_TRIES       = 8;

	/** A lead made at the first email whose hand-on never came is looked at again: only once it, and the document, are this old. */
	const HANDOFF_AFTER_S = 3600;
	const HANDOFF_GAP_S   = 21600;     // each at most this often ...
	const HANDOFF_PER_RUN = 2;         // ... and this many a run, when there is room in it

	/** What a run counts. */
	const COUNTS = array( 'made', 'found', 'noted', 'unclear', 'none', 'error', 'busy', 'failed', 'rows', 'pruned', 'handed' );

	/**
	 * Tests: a clock in place of microtime( true ); the request's start on it; what keeps the cron events ( do, hook, at ); is a
	 * billing system connected; who is told ( code, number, words ).
	 */
	public static $clock         = null;
	public static $request_start = null;
	public static $cron          = null;
	public static $billing       = null;
	public static $told          = null;

	/** This run: when it began, when its request did, its lock's value, the time in another run's lock, the named locks held. */
	private static $t0         = 0.0;
	private static $req0       = 0.0;
	private static $lock_value = '';
	private static $busy_at    = 0;
	private static $held       = array();

	/* ------------------------------------------------------------------ wiring */

	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'tick' ) );
		add_action( self::BACKSTOP, array( __CLASS__, 'backstop' ) );
		add_action( 'init', array( __CLASS__, 'arm_backstop' ), 6 );
	}

	/** Does the business want a lead for each desk estimate, and is this its own site (a copy of it never asks the CRM)? */
	private static function wanted(): bool {
		return ZEST_Crm_Lead_Settings::desk() && ! ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() );
	}

	/** Is it on for the desk's estimates: wanted, and nothing stops it? */
	public static function on(): bool {
		return self::wanted() && (bool) apply_filters( self::FILTER, true );
	}

	/** The kinds of estimates that get leads now. None: the worker does nothing. */
	private static function kinds(): array {
		$rows = class_exists( 'ZEST_Estimate_Lead' ) && ZEST_Estimate_Lead::on();
		return array_merge( self::on() ? array( self::DOC ) : array(), $rows ? array( self::ROW ) : array() );
	}

	/** Is a billing system connected, one that gives the desk's estimates a number and Estimates a row of each? */
	private static function billing(): bool {
		return null !== self::$billing ? (bool) self::$billing : ZEST_Desk::billing_connected();
	}

	/** The backstop's event is there while leads are made, and gone while they are not. */
	public static function arm_backstop(): void {
		$there = self::cron( 'next', self::BACKSTOP ) > 0;
		if ( ( array() !== self::kinds() ) !== $there ) {
			$there ? self::cron( 'clear', self::BACKSTOP ) : self::cron( 'every', self::BACKSTOP, time() + 600 );
		}
	}

	public static function tick(): void {
		self::run();
	}

	/** Twice a day: something due runs now, something resting gets its tick, nothing waiting asks for nothing. */
	public static function backstop(): void {
		$all = self::kinds() ? self::scan() : null;
		if ( null === $all ) {
			return;
		}
		$now  = (int) self::now();
		$more = self::billing();
		$wait = false;
		foreach ( $all as $raw ) {
			$m = self::decode( $raw );
			if ( null !== $m && ( self::due( $m, $now ) || ( $more && self::handoff_due( $m, $now ) ) ) ) {
				self::run();
				return;
			}
			$wait = $wait || ( null !== $m && self::due( $m, PHP_INT_MAX ) );
		}
		if ( $wait ) {
			self::reschedule();
		}
	}

	/* ------------------------------------------------------------------ handed in */

	/**
	 * After a sure send of a desk document's email (never one that only may have gone). The first one of an estimate that is to
	 * have a lead writes its marker; every later one finds that and does nothing. Asks the CRM nothing. Never throws.
	 */
	public static function queue_first_email( array $row, array $body, int $uid ): void {
		try {
			$id  = (string) ( $row['id'] ?? '' );
			$num = (string) ( $row['number'] ?? '' );
			if ( ! self::on() || ! self::is_id( $id ) || ! self::first_email_ok( $row, $body ) || ! ZEST_Crm_Lead::ready() ) {
				return;
			}
			$have = self::read( self::MARK . $id );
			$have = null === $have ? self::kept( $id ) : $have;
			if ( null !== $have ) {
				if ( false === $have ) {
					self::log( $num . ': the database did not answer; no lead was queued.' );
				}
				return;
			}
			$src = self::source_lead( $body );
			if ( false === $src ) {
				self::log( $num . ': the estimate it was made from could not be read; no lead was queued.' );
				return;
			}
			$m = self::blank( $num, null !== $src ? 'note_due' : 'queued', 'queued', 'first_email' );
			if ( null !== $src ) {
				$m['src'] = $src;
			}
			$n = self::insert( self::MARK . $id, $m );
			if ( 1 === $n ) {
				self::log( $num . ( null !== $src ? ' will be noted on the lead of estimate #' . self::shown( $src['num'] ) : ' is to have a lead' ) . ' (its first email, by user ' . $uid . ').' );
				self::schedule_soon();
			} elseif ( null === $n ) {
				self::log( $num . ': its marker could not be written; no lead was queued.' );
			}
		} catch ( \Throwable $e ) {
			self::log( 'queueing at the first email stopped on ' . get_class( $e ) . '.' );
		}
	}

	/**
	 * A desk estimate is in the billing system and Estimates has its row: its lead learns that. An estimate with no marker (never
	 * emailed from the desk while leads were made) gets one now, unless its row has a lead already. Asks the CRM nothing.
	 * Never throws.
	 *
	 * @param string $total the billing system's own total ("250.00"), '' for the desk's
	 */
	public static function after_row( string $doc_id, string $num, string $billing_id, string $billing_num, int $row_id, array $body, string $total = '' ): void {
		try {
			if ( ! self::is_id( $doc_id ) || ! self::is_desk_estimate( $num ) || ! ZEST_Desk::fb_id_ok( $billing_id ) || self::linked( $num, $body ) ) {
				return;
			}
			$number = ltrim( trim( $billing_num ), '#' );
			$fb     = array(
				'id'    => $billing_id,
				'num'   => ZEST_Desk::fb_number_ok( $number ) ? $number : '',
				'row'   => max( 0, $row_id ),
				'total' => 1 === preg_match( '/^\d{1,13}(\.\d{1,2})?\z/', $total ) ? $total : '',
			);
			for ( $i = 0; $i < self::CAS_TRIES; $i++ ) {
				$raw = self::read( self::MARK . $doc_id );
				if ( false === $raw ) {
					self::log( $num . ' (billing id ' . $billing_id . '): the database did not answer; its lead was not handed on.' );
					return;
				}
				if ( null !== $raw ? self::hand_on( self::MARK . $doc_id, $raw, $fb ) : self::hand_on_new( $doc_id, $num, $fb, $body ) ) {
					return;
				}
			}
			self::log( $num . ': its marker kept changing; its lead was not handed on.' );
		} catch ( \Throwable $e ) {
			self::log( 'handing a lead on stopped on ' . get_class( $e ) . '.' );
		}
	}

	/**
	 * An estimate was made in Estimates, and gets a lead (ZEST_Estimate_Lead::queue() has asked whether it does): its marker,
	 * once. One whose row has a lead already is left alone. Asks the CRM nothing.
	 */
	public static function queue_row( int $row, string $num, string $billing_id ): void {
		$fb   = array( 'id' => $billing_id, 'num' => $num, 'row' => $row, 'total' => '' );
		$have = self::row_lead( $fb );
		if ( '' !== $have ) {
			if ( false === $have ) {
				self::log( $num . ' (row ' . $row . '): its row could not be read; no lead was queued.' );
			}
			return;
		}
		$n = self::insert( self::MARK . self::ROW . $row, array( 'cu' => 'due', 'fb' => $fb ) + self::blank( $num, 'none', 'none', 'made_in_estimates' ) );
		if ( 1 === $n ) {
			self::log( $num . ' (row ' . $row . ') is to have a lead: it was made in Estimates.' );
			self::schedule_soon();
		} elseif ( null === $n ) {
			self::log( $num . ' (row ' . $row . '): its marker could not be written; no lead was queued.' );
		}
	}

	/**
	 * An estimate made in Estimates has its number from the billing system now, and had one of the desk's: its lead, made
	 * already or still to be made, learns the new one. Asks the CRM nothing. Never throws.
	 */
	public static function row_numbered( int $row, string $billing_id, string $number ): void {
		try {
			$name = self::MARK . self::ROW . $row;
			for ( $i = 0; $i < self::CAS_TRIES; $i++ ) {
				$raw = self::read( $name );
				$m   = is_string( $raw ) ? self::decode( $raw ) : null;
				if ( null === $m || ! ZEST_Desk::fb_number_ok( $number ) || $number === (string) ( $m['fb']['num'] ?? '' ) ) {
					return;
				}
				if ( self::hand_on( $name, $raw, array( 'id' => $billing_id, 'num' => $number, 'row' => $row, 'total' => '' ) ) ) {
					return;
				}
			}
		} catch ( \Throwable $e ) {
			self::log( 'handing a number on stopped on ' . get_class( $e ) . '.' );
		}
	}

	/** after_row() for an estimate without a marker. True when that is settled; false: another request made one meanwhile. */
	private static function hand_on_new( string $id, string $num, array $fb, array $body ): bool {
		$had = self::kept( $id );
		if ( false === $had ) {
			self::log( $num . ' (billing id ' . $fb['id'] . '): the database did not answer; its lead was not handed on.' );
			return true;
		}
		if ( null === $had && ! self::wanted() ) {
			return true;
		}
		$m       = is_array( $had ) ? $had + self::blank( $num, 'made', 'none', 'catch_up' ) : self::blank( $num, 'none', 'none', 'catch_up' );
		$m['cu'] = 'due';
		$m['fb'] = $fb;
		if ( null === $had ) {
			$lead = self::row_lead( $fb );
			if ( false === $lead ) {
				self::log( $num . ' (billing id ' . $fb['id'] . '): its row could not be read; its lead was not handed on.' );
				return true;
			}
			if ( '' !== $lead ) {
				self::log( $num . ' (billing id ' . $fb['id'] . ') has lead ' . $lead . ' on its row already; nothing to make.' );
				return true;
			}
			$src = self::source_lead( $body );
			if ( false === $src ) {
				self::log( $num . ': the estimate it was made from could not be read; its lead was not handed on.' );
				return true;
			}
			if ( null !== $src ) {   // never emailed from here, so no "emailed" note; that lead (now, or once it is there) is this estimate's too
				$m = array( 's' => 'noted', 'src' => $src, 'lead' => $src['lead'], 'contact' => $src['contact'], 'with' => '' ) + $m;
			}
		}
		$n = self::insert( self::MARK . $id, $m );
		if ( 1 === $n ) {
			self::log( $num . ' is billing estimate ' . self::shown( '' !== $fb['num'] ? $fb['num'] : $fb['id'] ) . '; ' . ( 'none' === $m['s'] ? 'its lead is made now.' : ( '' !== $m['lead'] ? 'lead ' . $m['lead'] . ' learns it.' : 'it waits for the lead of the estimate it was made from.' ) ) );
			self::schedule_soon();
		} elseif ( null === $n ) {
			self::log( $num . ': its marker could not be written; its lead was not handed on.' );
		}
		return 0 !== $n;
	}

	/** after_row() for an estimate with a marker. True when that is settled; false: it changed meanwhile, read it again. */
	private static function hand_on( string $name, string $raw, array $fb ): bool {
		$m = self::decode( $raw );
		if ( null === $m ) {
			self::log( 'a marker cannot be read; its lead was not handed on (billing id ' . $fb['id'] . ').' );
			return true;
		}
		$cu = (string) ( $m['cu'] ?? '' );
		if ( '' !== $cu && (string) ( $m['fb']['id'] ?? '' ) === $fb['id'] ) {
			if ( 'due' === $cu ) {
				self::schedule_soon();
			}
			return true;   // handed on before: done, due, or given up
		}
		$m['cu'] = 'due';
		$m['fb'] = $fb;
		$m['ct'] = 0;
		unset( $m['cp'] );
		// A make under the desk's number that was not plainly answered: looked for once more before one is made under the new number.
		if ( ! in_array( $m['s'], array( 'made', 'noted', 'making', 'note_due' ), true ) && '' === (string) ( $m['mk'] ?? '' ) && ! empty( $m['mh'] ) ) {
			$m['mk']    = (string) end( $m['mh'] );
			$m['looks'] = 0;
			$m['lk']    = 0;
		}
		$m['next'] = min( (int) ( $m['next'] ?? 0 ), (int) self::now() );
		$m['rv']   = (int) ( $m['rv'] ?? 0 ) + 1;
		if ( 1 !== self::cas( $name, $raw, $m ) ) {
			return false;
		}
		self::log( (string) ( $m['num'] ?? '' ) . ' is billing estimate ' . self::shown( '' !== $fb['num'] ? $fb['num'] : $fb['id'] ) . '; its lead learns it.' );
		self::schedule_soon();
		return true;
	}

	/* ------------------------------------------------------------------ the worker */

	/**
	 * One run: the worker's lock, then the markers that are due, the longest waiting first, each under its estimate's named
	 * lock and read again there. Answers what it did, as counts.
	 */
	public static function run(): array {
		$out = array( 'ran' => false, 'why' => '', 'items' => 0 ) + array_fill_keys( self::COUNTS, 0 );
		if ( ! self::kinds() ) {
			$out['why'] = 'off';
			return $out;
		}
		if ( ! ZEST_Crm_Lead::ready() ) {
			$out['why'] = 'no_crm';
			return $out;
		}
		self::$t0   = self::now();
		$req        = null !== self::$request_start ? (float) self::$request_start : ( null === self::$clock && isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : self::$t0 );
		self::$req0 = min( self::$t0, $req );
		if ( ! self::lock() ) {
			$out['why'] = 'busy';
			self::after_busy();
			return $out;
		}
		$watch = self::watch();   // a run the host ends never sets the next one: this tick, just past its lock, takes over
		try {
			$out['ran'] = true;
			$all        = self::scan();
			if ( null === $all ) {
				$out['why'] = 'database';
				return $out;
			}
			$out = self::work( $all, $out );
			if ( $out['items'] < self::LEAD_PER_RUN && '' === $out['why'] ) {
				$out['handed'] = self::handoffs( $all );
			}
			$out['pruned'] = self::prune( $all );
			self::unwatch( $watch );   // before reschedule(), which must not take it for the next run's
			self::reschedule();
		} catch ( \Throwable $e ) {
			$out['why'] = 'error';
			self::log( 'the worker stopped on ' . get_class( $e ) . '.' );
		} finally {
			foreach ( array_keys( self::$held ) as $k ) {
				self::release( $k );
			}
			self::unlock();
			if ( $out['ran'] && $out['items'] > 0 ) {
				$did = array();
				foreach ( array_filter( array_intersect_key( $out, array_flip( self::COUNTS ) ) ) as $k => $n ) {
					$did[] = $k . ' ' . $n;
				}
				self::log( 'a run of ' . $out['items'] . ': ' . implode( ', ', $did ) . ( '' !== $out['why'] ? '; stopped: ' . $out['why'] : '' ) . '.' );
			}
		}
		return $out;
	}

	/** The markers that are due now, each one's step. */
	private static function work( array $all, array $out ): array {
		$now = (int) self::now();
		$due = array();
		foreach ( $all as $name => $raw ) {
			$m = self::decode( $raw );
			if ( null !== $m && self::due( $m, $now ) ) {
				$due[ $name ] = (int) ( $m['next'] ?? 0 );
			}
		}
		asort( $due );
		foreach ( array_keys( $due ) as $name ) {
			if ( $out['items'] >= self::LEAD_PER_RUN ) {
				break;
			}
			if ( self::now() - self::$req0 >= self::LEAD_RUN_S ) {
				$out['why'] = 'budget';
				break;
			}
			$id = substr( (string) $name, strlen( self::MARK ) );
			if ( ! self::hold( $id ) ) {
				$out['busy']++;
				continue;
			}
			try {
				$r = self::step( $id );
			} catch ( \Throwable $e ) {
				$r = self::stopped( (string) $name, (array) self::decode( $all[ $name ] ), $e );
			} finally {
				self::release( $id );
			}
			if ( 'skip' !== $r ) {
				$out['items']++;
				$out[ $r ]++;
			}
		}
		return $out;
	}

	/** Is this marker's next step due by $now? */
	private static function due( array $m, int $now ): bool {
		if ( (int) ( $m['next'] ?? 0 ) > $now ) {
			return false;
		}
		$cu = (string) ( $m['cu'] ?? '' );
		if ( 'due' === $cu ) {
			return 'void' !== $m['s'];
		}
		return '' === $cu && in_array( $m['s'], array( 'none', 'queued', 'note_due', 'making', 'unclear' ), true );
	}

	/** One estimate's step: its marker read again, then what its state asks. What happened (one of COUNTS), or 'skip'. */
	private static function step( string $id ): string {
		$name = self::MARK . $id;
		$raw  = self::read( $name );
		$m    = is_string( $raw ) ? self::decode( $raw ) : null;
		if ( null === $m || ! self::due( $m, (int) self::now() ) ) {
			return 'skip';
		}
		if ( in_array( $m['s'], array( 'note_due', 'noted' ), true ) && is_array( $m['src'] ?? null ) && '' === (string) ( $m['src']['lead'] ?? '' ) ) {
			$m = self::with_source( $name, $m );
			if ( ! is_array( $m ) ) {
				return $m;
			}
		}
		if ( 'note_due' === $m['s'] ) {
			return self::step_note( $name, $m );
		}
		if ( 'due' === ( $m['cu'] ?? '' ) && in_array( $m['s'], array( 'made', 'noted' ), true ) ) {
			return self::step_row( $name, $m );
		}
		$did = self::step_lead( $name, $id, $m );
		$m   = in_array( $did, array( 'made', 'found' ), true ) ? self::decode( (string) self::read( $name ) ) : null;
		if ( null !== $m && 'made' === $m['s'] && 'due' === ( $m['cu'] ?? '' ) && '' !== (string) ( $m['with'] ?? '' ) && (string) $m['with'] === (string) ( $m['fb']['num'] ?? '' ) ) {
			self::step_row( $name, $m );   // under its last number already: its row learns it at once, and the CRM is asked nothing for that
		}
		return $did;
	}

	/**
	 * Made from an estimate whose own lead was still on its way: once that is there it is this one's lead too. It is waited for
	 * until just after that one's next step, which counts no try; when none will come any more, this one gets its own. The
	 * marker as it is then, or what the step answers.
	 *
	 * @return array|string
	 */
	private static function with_source( string $name, array $m ) {
		$row = (int) ( $m['src']['row'] ?? 0 );
		$for = self::waits_for( $row );   // asked before the row is read: a lead is on the row before its marker says so
		if ( is_array( $for ) ) {
			self::patch( $name, static function ( array $x ) use ( $for ) {
				return array( 'next' => max( (int) self::now(), (int) ( $for['next'] ?? 0 ) ) + self::AGAIN_S, 'why' => 'source_waits' ) + $x;
			} );
			return 'busy';
		}
		$got = false === $for ? false : self::row_crm( $row );
		if ( false === $got ) {
			return self::later( $name, 'row_unread' );
		}
		$x = self::patch( $name, static function ( array $x ) use ( $got ) {
			if ( ! is_array( $x['src'] ?? null ) || '' !== (string) ( $x['src']['lead'] ?? '' ) || ! in_array( $x['s'], array( 'note_due', 'noted' ), true ) ) {
				return null;   // it changed meanwhile
			}
			unset( $x['gap'] );
			if ( '' === $got['lead'] ) {
				unset( $x['src'], $x['lead'], $x['contact'], $x['with'] );
				return array( 's' => (string) $x['o'], 'why' => 'source_has_none' ) + $x;
			}
			$x['src'] = $got + $x['src'];
			return ( 'noted' === $x['s'] ? $got : array() ) + $x;
		} );
		if ( is_array( $x ) ) {
			self::log( (string) ( $m['num'] ?? '' ) . ( '' !== $got['lead'] ? ': the estimate it was made from has lead ' . $got['lead'] . ' now, which is its own too.' : ': the estimate it was made from gets no lead, so it gets its own.' ) );
		}
		return is_array( $x ) ? $x : 'skip';
	}

	/** Made from an estimate that has a lead: a note there. */
	private static function step_note( string $name, array $m ): string {
		$src  = is_array( $m['src'] ?? null ) ? $m['src'] : array();
		$lead = (string) ( $src['lead'] ?? '' );
		$num  = (string) ( $m['num'] ?? '' );
		$from = (string) ( $src['num'] ?? '' );
		$ok   = ZEST_Crm_Lead::note( $lead, ZEST_Crm_Lead::STAMP . 'A new estimate, ' . $num . ', was made from ' . ( '' !== $from ? 'estimate #' . $from : 'an earlier estimate' ) . ' and emailed to the customer.' );
		$r    = self::patch( $name, static function ( array $x ) use ( $ok, $src ) {
			if ( 'note_due' !== $x['s'] ) {
				return null;
			}
			$x['nt'] = (int) ( $x['nt'] ?? 0 ) + ( $ok ? 0 : 1 );
			if ( ! $ok && $x['nt'] < self::NOTE_TRIES ) {
				return self::rest( $x, 'note_failed' );
			}
			$x['contact'] = (string) ( $src['contact'] ?? '' );
			$x['s']       = 'noted';
			$x['lead']    = (string) ( $src['lead'] ?? '' );
			$x['with']    = '';
			$x['why']     = $ok ? 'noted' : 'note_failed';
			$x['next']    = (int) self::now();
			$x['dn']      = $x['next'];
			unset( $x['gap'] );
			return $x;
		} );
		self::log( $num . ( $ok ? ' is noted on lead ' . $lead . ', the lead of the estimate it was made from.' : ': the note on lead ' . $lead . ' did not go; ' . ( is_array( $r ) && 'noted' === $r['s'] ? 'left at that.' : 'tried again later.' ) ) );
		return $ok ? 'noted' : 'error';
	}

	/* ------------------------------------------------------------------ once the billing system has it */

	/**
	 * An estimate with a lead that is in the billing system now: Estimates' row learns the lead, the lead's number field the new
	 * number, and a note says so. Each step is kept once done, so that a retry repeats none.
	 */
	private static function step_row( string $name, array $m ): string {
		$num  = (string) ( $m['num'] ?? '' );
		$fb   = is_array( $m['fb'] ?? null ) ? $m['fb'] : array();
		$new  = (string) ( $fb['num'] ?? '' );
		$lead = ZEST_Crm_Lead::id( $m['lead'] ?? '' );
		$done = is_array( $m['cp'] ?? null ) ? $m['cp'] : array();
		$keep = static function ( string $step ) use ( $name, &$done ): void {
			$done[ $step ] = 1;
			self::patch( $name, static function ( array $x ) use ( $done ) {
				if ( 'due' !== ( $x['cu'] ?? '' ) ) {
					return null;
				}
				$x['cp'] = $done;
				return $x;
			} );
		};
		if ( '' === $lead ) {
			return self::row_failed( $name, $num, 'no_lead_id' );
		}
		if ( empty( $done['r'] ) ) {
			$row = (int) ( $fb['row'] ?? 0 ) > 0 ? (int) $fb['row'] : self::row_id( (string) ( $fb['id'] ?? '' ) );
			if ( $row <= 0 ) {
				return self::row_failed( $name, $num, 'no_row' );
			}
			$set = ZEST_Crm_Lead::row( $row, $lead, (string) ( $m['contact'] ?? '' ) );
			if ( 'had_other' === $set ) {
				$words = self::is_row( $name )
					/* translators: %s: an estimate's number */
					? sprintf( __( 'Estimate #%s has another lead in the CRM already, so the one just made for it was left as it is. Look at both and close the one that is not needed.', 'zorderz' ), self::shown( $new ) )
					/* translators: 1: the estimate's number in the billing system, 2: its number on the desk */
					: sprintf( __( 'Estimate #%1$s has another lead in the CRM already, so the lead the Document desk made for %2$s was left as it is. Look at both and close the one that is not needed.', 'zorderz' ), self::shown( $new ), $num );
				self::tell( 'lead_two', $num, $words, $name );
				self::finish( $name, 'lead_two' );
				self::log( $num . ' (#' . self::shown( $new ) . '): its row has another lead; lead ' . $lead . ' was left as it is.' );
				return 'rows';
			}
			if ( ! in_array( $set, array( 'set', 'had_same' ), true ) ) {
				return self::row_failed( $name, $num, 'row_not_set' );
			}
			$keep( 'r' );
		}
		$under_desk_number = 'made' === $m['s'] && (string) ( $m['with'] ?? '' ) !== $new;
		if ( $under_desk_number && '' !== $new && empty( $done['f'] ) ) {
			if ( ! ZEST_Crm_Lead::number( $lead, $new ) ) {
				return self::row_failed( $name, $num, 'field_not_set' );
			}
			$keep( 'f' );
		}
		if ( ( $under_desk_number || 'noted' === $m['s'] ) && empty( $done['n'] ) ) {
			if ( ! ZEST_Crm_Lead::note( $lead, ZEST_Crm_Lead::STAMP . $num . ( '' !== $new ? ' is now estimate #' . $new . '.' : ' is in the billing system now.' ) ) ) {
				return self::row_failed( $name, $num, 'note_not_written' );
			}
			$keep( 'n' );
		}
		self::finish( $name, 'row_done' );
		self::log( $num . ' (#' . self::shown( $new ) . '): lead ' . $lead . ' is on its row.' );
		return 'rows';
	}

	/** The billing system's part of a marker is done, whatever came of it. */
	private static function finish( string $name, string $why ): void {
		self::patch( $name, static function ( array $x ) use ( $why ) {
			if ( 'due' !== ( $x['cu'] ?? '' ) ) {
				return null;
			}
			$x['cu']  = 'done';
			$x['why'] = $why;
			$x['dn']  = (int) self::now();
			unset( $x['gap'] );
			return $x;
		} );
	}

	/** A step of step_row() did not go: later, and after LEAD_TRIES left at that, with an administrator told. */
	private static function row_failed( string $name, string $num, string $why ): string {
		$x = self::patch( $name, static function ( array $x ) use ( $why ) {
			if ( 'due' !== ( $x['cu'] ?? '' ) ) {
				return null;
			}
			$x['ct'] = (int) ( $x['ct'] ?? 0 ) + 1;
			if ( $x['ct'] < self::LEAD_TRIES ) {
				return self::rest( $x, $why );
			}
			$x['cu']  = 'done';
			$x['why'] = $why . '_gave_up';
			$x['dn']  = (int) self::now();
			return $x;
		} );
		$over = is_array( $x ) && 'done' === ( $x['cu'] ?? '' );
		self::log( $num . ': its lead did not learn everything (' . $why . '); ' . ( $over ? 'given up after ' . self::LEAD_TRIES . ' tries.' : 'tried again later.' ) );
		if ( $over ) {
			$what = array(
				'no_lead_id'       => __( 'which lead it is was lost.', 'zorderz' ),
				'no_row'           => __( 'the estimate\'s own row was not found.', 'zorderz' ),
				'row_not_set'      => __( 'the estimate\'s own row did not take it.', 'zorderz' ),
				'field_not_set'    => __( 'its number field could not be set.', 'zorderz' ),
				'note_not_written' => __( 'its note could not be written.', 'zorderz' ),
			);
			$words = self::is_row( $name )
				/* translators: 1: an estimate's number, 2: what is missing, a sentence */
				? sprintf( __( 'The lead of estimate #%1$s is in the CRM, but Estimates does not know it: %2$s Follow-ups, changes and measurements of that estimate do not reach the lead.', 'zorderz' ), self::shown( $num ), $what[ $why ] ?? '' )
				/* translators: 1: the estimate's number on the desk, 2: its number in the billing system, 3: what is missing, a sentence */
				: sprintf( __( 'The lead of %1$s is in the CRM, but it does not know yet that the estimate is #%2$s now: %3$s Look at that lead.', 'zorderz' ), $num, self::shown( (string) ( $x['fb']['num'] ?? '' ) ), $what[ $why ] ?? '' );
			self::tell( 'lead_not_finished', $num, $words, $name );
		}
		return 'error';
	}

	/* ------------------------------------------------------------------ an estimate without a lead */

	/**
	 * No lead yet. When there may be one (a make nobody answered), it is looked for. Else one is made: under the desk's number at
	 * the first email, under the billing system's once that is known, and then only while the estimate's row has none.
	 */
	private static function step_lead( string $name, string $id, array $m ): string {
		$now = (int) self::now();
		$cud = 'due' === ( $m['cu'] ?? '' );
		$tk  = $cud ? 'ct' : 'tries';
		$num = (string) ( $m['num'] ?? '' );
		if ( 'making' === $m['s'] ) {
			$m = self::after_making( $name, $m, $tk, $now );
			if ( null === $m ) {
				return 'skip';
			}
		}
		if ( (int) ( $m[ $tk ] ?? 0 ) >= self::tries( $name ) ) {
			return self::give_up( $name, $m );
		}
		$doc = self::is_row( $name ) ? ZEST_Estimate_Lead::paper( self::row_of( $id ), $num ) : self::doc( $id );
		if ( in_array( $doc['state'], array( 'void', 'gone', 'not_desk', 'test', 'nobody' ), true ) ) {
			self::patch( $name, static function ( array $x ) use ( $doc ) {
				if ( self::has_one( $x ) ) {
					return null;
				}
				$x['s']   = 'void';
				$x['why'] = $doc['state'];
				$x['dn']  = (int) self::now();
				return $x;
			} );
			self::log( $num . ': no lead is made for it (' . $doc['state'] . ').' );
			return 'none';
		}
		if ( 'ok' !== $doc['state'] ) {
			return self::later( $name, 'store_' . $doc['state'] );   // the store's trouble, not the estimate's: no try is counted
		}
		if ( '' !== (string) ( $m['mk'] ?? '' ) ) {
			return self::step_look( $name, $m, (string) $m['mk'], $tk );
		}
		$fb  = is_array( $m['fb'] ?? null ) ? $m['fb'] : array();
		$use = $cud && '' !== (string) ( $fb['num'] ?? '' ) ? (string) $fb['num'] : $num;
		if ( $cud ) {
			$have = self::row_lead( $fb );
			if ( false === $have ) {
				return self::later( $name, 'row_unread' );
			}
			if ( '' !== $have ) {   // made in Estimates meanwhile
				self::finish( $name, 'row_has_lead' );
				self::log( $num . ' (#' . self::shown( $use ) . ') has lead ' . $have . ' on its row already; nothing was made.' );
				return 'none';
			}
		}
		$customer = $doc['customer'] ?? self::customer( $doc['body'] );
		$m        = self::with_contact( $name, $m, $customer, $tk );
		return is_array( $m ) ? self::ask_for_one( $name, $m, array( 'customer' => $customer ) + $doc, $use ) : (string) $m;
	}

	/** How many tries an estimate's lead gets. */
	private static function tries( string $name ): int {
		return self::is_row( $name ) ? self::ROW_TRIES : self::LEAD_TRIES;
	}

	/**
	 * A try was just counted ($x: the marker with it): after the last one it is given up, and true is answered. An estimate made
	 * in Estimates is tried on for days, so an administrator is told in between, once, after LEAD_TRIES.
	 */
	private static function was_last( string $name, array $x, string $tk ): bool {
		$n = (int) ( $x[ $tk ] ?? 0 );
		if ( $n >= self::tries( $name ) ) {
			self::give_up( $name, $x );
			return true;
		}
		if ( self::LEAD_TRIES === $n ) {
			$num = (string) ( $x['num'] ?? '' );
			/* translators: 1: an estimate's number, 2: how many times it was tried */
			self::tell( 'lead_waits', $num, sprintf( __( 'The CRM has not taken a lead for estimate #%1$s in %2$d tries. It is tried again for up to three days. Check the CRM connection on Zorderz → Credentials.', 'zorderz' ), self::shown( $num ), $n ), $name );
		}
		return false;
	}

	/** A marker left "making": null while its request may still be running; else it is unclear, and looked for first. */
	private static function after_making( string $name, array $m, string $tk, int $now ): ?array {
		$at = (int) ( $m['at'] ?? 0 );
		if ( $now - $at < self::LEAD_STALE_S ) {
			self::patch( $name, static function ( array $x ) use ( $at ) {
				if ( 'making' !== $x['s'] ) {
					return null;
				}
				$x['next'] = $at + self::LEAD_STALE_S;
				return $x;
			} );
			return null;
		}
		$tok = (string) ( $m['tok'] ?? '' );
		$m   = self::patch( $name, static function ( array $x ) use ( $tok, $tk ) {
			return 'making' === $x['s'] && (string) ( $x['tok'] ?? '' ) === $tok ? self::unclear( $x, (string) ( $x['mg'] ?? $x['num'] ?? '' ), $tk, 'stale' ) : null;
		} );
		if ( is_array( $m ) ) {
			self::log( (string) ( $m['num'] ?? '' ) . ': a lead was asked for and the answer never came; it is looked for before anything more.' );
		}
		return $m;
	}

	/**
	 * The contact its lead goes on, found or made and kept. A contact kept for an email address that was corrected since is found
	 * again by the new one: nothing is outstanding on the old contact here. The marker as it is then, or what the step answers.
	 *
	 * @return array|string
	 */
	private static function with_contact( string $name, array $m, array $customer, string $tk ) {
		$num = (string) ( $m['num'] ?? '' );
		$key = self::email_key( (string) $customer['email'] );
		if ( '' !== ZEST_Crm_Lead::id( $m['kc'] ?? '' ) && (string) ( $m['ke'] ?? '' ) === $key ) {
			return $m;
		}
		$contact = ZEST_Crm_Lead::contact( $customer );
		if ( '' === $contact ) {   // clearly no lead: a try, then a rest
			$x = self::patch( $name, static function ( array $x ) use ( $tk ) {
				if ( self::has_one( $x ) ) {
					return null;
				}
				$x[ $tk ] = (int) ( $x[ $tk ] ?? 0 ) + 1;
				return self::rest( $x, 'no_contact' );
			} );
			self::log( $num . ': no contact in the CRM, so no lead (try ' . (int) ( $x[ $tk ] ?? 0 ) . ').' );
			return is_array( $x ) && self::was_last( $name, $x, $tk ) ? 'failed' : 'none';
		}
		$x = self::patch( $name, static function ( array $x ) use ( $contact, $key ) {
			if ( self::has_one( $x ) || '' !== (string) ( $x['mk'] ?? '' ) ) {
				return null;   // it changed meanwhile: the next run takes it as it is then
			}
			$x['kc'] = $contact;
			$x['ke'] = $key;
			return $x;
		} );
		return is_array( $x ) ? $x : 'skip';
	}

	/** The lead itself, asked for once: the marker says so before the CRM is asked, and learns what came of it. $doc: the estimate, as doc() or ZEST_Estimate_Lead::paper() answered it. */
	private static function ask_for_one( string $name, array $m, array $doc, string $use ): string {
		$num  = (string) ( $m['num'] ?? '' );
		$cud  = 'due' === ( $m['cu'] ?? '' );
		$tk   = $cud ? 'ct' : 'tries';
		$tok  = bin2hex( random_bytes( 8 ) );
		$seen = (int) ( $m['rv'] ?? 0 );
		$c    = self::patch( $name, static function ( array $x ) use ( $seen, $tok, $use ) {
			if ( (int) ( $x['rv'] ?? 0 ) !== $seen ) {
				return null;
			}
			$now = (int) self::now();
			return array( 's' => 'making', 'mg' => $use, 'at' => $now, 'ms' => $now, 'tok' => $tok, 'why' => 'making' ) + $x;
		} );
		if ( ! is_array( $c ) || $tok !== ( $c['tok'] ?? '' ) ) {
			return 'skip';
		}
		$ask = array( 'contact' => (string) ( $m['kc'] ?? '' ), 'number' => $use, 'customer' => $doc['customer'] ) + ( self::is_row( $name ) ? $doc : self::words( $m, $doc, $use ) );
		$got = ( self::is_row( $name ) ? ZEST_Crm_Keep::take_over( $ask ) : null ) ?? ZEST_Crm_Lead::make( $ask );
		$x   = self::patch( $name, static function ( array $x ) use ( $tok, $got, $use, $tk ) {
			if ( 'making' !== $x['s'] || (string) ( $x['tok'] ?? '' ) !== $tok ) {
				return null;
			}
			if ( 'made' === $got['state'] ) {
				return self::with_lead( $x, $got['lead_id'], $use, 'made' );
			}
			if ( 'none' === $got['state'] ) {
				unset( $x['mg'], $x['at'], $x['tok'] );
				$x['s']  = (string) ( $x['o'] ?? 'queued' );
				$x[ $tk ] = (int) ( $x[ $tk ] ?? 0 ) + 1;
				return self::rest( $x, 'not_made' );
			}
			return self::unclear( $x, $use, $tk, 'unclear' );
		} );
		if ( ! is_array( $x ) ) {
			self::log( $num . ': its marker changed while the CRM answered (' . $got['state'] . '); a look-up settles it.' );
			return 'unclear';
		}
		if ( 'made' === $x['s'] ) {
			self::log( $num . ': lead ' . $got['lead_id'] . ' was made under ' . ( $use !== $num ? '#' . self::shown( $use ) : ( self::is_row( $name ) ? 'its number' : 'its desk number' ) ) . '.' );
			return 'made';
		}
		self::log( $num . ': ' . ( 'none' === $got['state'] ? 'no lead was made' : 'the CRM did not plainly answer; a look-up comes first' ) . ' (try ' . (int) $x[ $tk ] . ').' );
		self::was_last( $name, $x, $tk );
		return 'none' === $got['state'] ? 'none' : 'unclear';
	}

	/** What the lead of one of the desk's estimates holds besides its customer and its number: { items, value, salesperson, line }. */
	private static function words( array $m, array $doc, string $use ): array {
		$num   = (string) ( $m['num'] ?? '' );
		$cud   = 'due' === ( $m['cu'] ?? '' );
		$lines = self::lines( $doc['body'] );
		$total = $cud ? (float) ( $m['fb']['total'] ?? 0 ) : 0.0;
		$soon  = self::billing() ? ' Its number in the billing system comes later.' : '';
		return array(
			'items'       => self::items( $lines ),
			'value'       => $total > 0 ? $total : self::total( $lines ),
			'salesperson' => self::salesperson( $doc['row'], $doc['body'] ),
			'line'        => $use !== $num ? ZEST_Crm_Lead::BY_DESK . ' for ' . $num . ', now estimate #' . $use . '.)' : ZEST_Crm_Lead::BY_DESK . ' when ' . $num . ' was ' . ( $cud ? 'sent on.)' : 'first emailed.' . $soon . ')' ),
		);
	}

	/**
	 * There may be a lead under $mk: looked for among the leads of the contact the make was given. Found: it is the estimate's.
	 * It could not tell: nothing is made, later. None: counted, and only the second one, a quarter of an hour after the first,
	 * lets a lead be asked for again. The look-up is counted and moved back before the CRM is asked, so that one the host keeps
	 * ending goes to the end of the line, and gives up after its tries; an answer gives that try back.
	 */
	private static function step_look( string $name, array $m, string $mk, string $tk ): string {
		$num     = (string) ( $m['num'] ?? '' );
		$contact = ZEST_Crm_Lead::id( $m['kc'] ?? '' );
		$same    = static function ( array $x ) use ( $mk ): bool {
			return (string) ( $x['mk'] ?? '' ) === $mk && ! self::has_one( $x );
		};
		$pre     = self::patch( $name, static function ( array $x ) use ( $same, $tk ) {
			if ( ! $same( $x ) ) {
				return null;
			}
			$x[ $tk ]  = (int) ( $x[ $tk ] ?? 0 ) + 1;
			$x['lg']   = 1;
			$x['next'] = (int) self::now() + self::LEAD_LOOK_GAP_S;
			return $x;
		} );
		if ( ! is_array( $pre ) ) {
			return 'skip';
		}
		$f = ZEST_Crm_Lead::find( $contact, $mk, (int) ( $m['ms'] ?? 0 ) );
		$x = self::patch( $name, static function ( array $x ) use ( $same, $f, $contact, $mk, $tk ) {
			if ( ! $same( $x ) ) {
				return null;
			}
			unset( $x['lg'] );
			if ( 'error' === $f['state'] ) {
				return self::rest( $x, 'look_error' );
			}
			$x[ $tk ] = max( 0, (int) ( $x[ $tk ] ?? 0 ) - 1 );   // it answered
			if ( 'found' === $f['state'] ) {
				return self::with_lead( $x, $f['lead_id'], $mk, 'found' );
			}
			$now = (int) self::now();
			$lk  = (int) ( $x['lk'] ?? 0 );
			if ( (int) ( $x['looks'] ?? 0 ) < 1 || $lk <= 0 ) {
				return array( 'looks' => 1, 'lk' => $now, 'next' => $now + self::LEAD_LOOK_GAP_S, 'why' => 'look_none_1' ) + $x;
			}
			if ( $now - $lk < self::LEAD_LOOK_GAP_S ) {
				$x['next'] = $lk + self::LEAD_LOOK_GAP_S;
				return $x;
			}
			return array( 'looks' => 0, 'lk' => 0, 'mk' => '', 's' => (string) ( $x['o'] ?? 'queued' ), 'next' => $now, 'why' => 'look_none_2' ) + $x;
		} );
		if ( ! is_array( $x ) ) {
			return 'skip';
		}
		if ( 'found' === $f['state'] ) {
			self::log( $num . ': lead ' . $f['lead_id'] . ' was there already, from a try whose answer was lost.' );
			return 'found';
		}
		if ( 'none' === $f['state'] ) {
			self::log( $num . ': there is no lead yet (' . ( 'look_none_2' === $x['why'] ? 'looked for twice: it is asked for again' : 'looked for once more before one is asked for' ) . ').' );
			return 'none';
		}
		self::log( $num . ': the look-up could not tell; nothing was made (try ' . (int) $x[ $tk ] . ').' );
		self::was_last( $name, $x, $tk );
		return 'error';
	}

	/**
	 * A step that stopped on an error of its own: a try and a rest, as for any other failure, so that the other estimates have
	 * their turn and an administrator is told in the end. A lead that may have been asked for by then is looked for first.
	 */
	private static function stopped( string $name, array $m, \Throwable $e ): string {
		$num = (string) ( $m['num'] ?? '' );
		$cud = 'due' === ( $m['cu'] ?? '' );
		$tk  = $cud ? 'ct' : 'tries';
		self::log( $num . ': its step stopped on ' . get_class( $e ) . '.' );
		if ( $cud && in_array( $m['s'] ?? '', array( 'made', 'noted' ), true ) ) {
			return self::row_failed( $name, $num, 'stopped' );
		}
		$x = self::patch( $name, static function ( array $x ) use ( $tk ) {
			if ( 'making' === $x['s'] ) {
				$x['next'] = (int) ( $x['at'] ?? 0 ) + self::LEAD_STALE_S;
				return $x;
			}
			$x[ $tk ] = (int) ( $x[ $tk ] ?? 0 ) + 1;
			return self::rest( $x, 'stopped' );
		} );
		if ( is_array( $x ) && 'making' !== $x['s'] ) {
			self::was_last( $name, $x, $tk );
		}
		return 'error';
	}

	/** All its tries without a lead: left at that, and an administrator is told. The billing system's part, if it is to come, tries again. */
	private static function give_up( string $name, array $m ): string {
		$cud = 'due' === ( $m['cu'] ?? '' );
		$num = (string) ( $m['num'] ?? '' );
		$x   = self::patch( $name, static function ( array $x ) use ( $cud ) {
			if ( self::has_one( $x ) ) {
				return null;
			}
			$x['s']   = 'failed';
			$x['why'] = 'tries';
			$x['dn']  = (int) self::now();
			if ( $cud ) {
				$x['cu'] = 'failed';
			}
			unset( $x['gap'] );
			return $x;
		} );
		if ( ! is_array( $x ) ) {
			return 'skip';
		}
		/* translators: 1: an estimate's number, 2: how many times it was tried */
		$words = self::is_row( $name ) ? __( 'The CRM did not take a lead for estimate #%1$s in %2$d tries.', 'zorderz' ) : __( 'The CRM did not take a lead for %1$s in %2$d tries.', 'zorderz' );
		$words = sprintf( $words, self::shown( $num ), self::tries( $name ) );
		$words .= ' ' . ( ! $cud && self::billing()
			? __( 'It is tried again once the estimate is in the billing system.', 'zorderz' )
			: __( 'It has none: make it in the CRM, and check the CRM connection on Zorderz → Credentials.', 'zorderz' ) );
		self::tell( 'lead_not_made', $num, $words, $name );
		self::log( $num . ': no lead after ' . self::tries( $name ) . ' tries.' );
		return 'failed';
	}

	/* ------------------------------------------------------------------ a hand-on that never came */

	/** A lead made or noted at the first email that has not been told of a billing number, and was not looked at lately. */
	private static function handoff_due( array $m, int $now ): bool {
		return in_array( $m['s'], array( 'made', 'noted' ), true ) && '' === (string) ( $m['cu'] ?? '' )
			&& (int) ( $m['q'] ?? 0 ) + self::HANDOFF_AFTER_S <= $now && (int) ( $m['hk'] ?? 0 ) + self::HANDOFF_GAP_S <= $now;
	}

	/** A few of those, the longest unread first, while the run has room. How many were handed on. */
	private static function handoffs( array $all ): int {
		if ( ! self::billing() ) {
			return 0;   // nothing gives a second number
		}
		$now = (int) self::now();
		$due = array();
		foreach ( $all as $name => $raw ) {
			$m = self::decode( $raw );
			if ( null !== $m && self::handoff_due( $m, $now ) ) {
				$due[ $name ] = (int) ( $m['hk'] ?? 0 );
			}
		}
		asort( $due );
		$read   = 0;
		$handed = 0;
		foreach ( array_keys( $due ) as $name ) {
			if ( $read >= self::HANDOFF_PER_RUN || self::now() - self::$req0 >= self::LEAD_RUN_S ) {
				break;
			}
			$id = substr( (string) $name, strlen( self::MARK ) );
			if ( ! self::hold( $id ) ) {
				continue;
			}
			try {
				$read++;
				$handed += self::handoff( $name, $id ) ? 1 : 0;
			} finally {
				self::release( $id );
			}
		}
		return $handed;
	}

	/** One of those: its document read once. In the billing system, with its row there: handed on as it should have been. */
	private static function handoff( string $name, string $id ): bool {
		$m = self::patch( $name, static function ( array $x ) {
			$now = (int) self::now();
			return self::handoff_due( $x, $now ) ? array( 'hk' => $now ) + $x : null;
		} );
		if ( ! is_array( $m ) ) {
			return false;
		}
		$num = (string) ( $m['num'] ?? '' );
		$d   = self::doc( $id );
		if ( in_array( $d['state'], array( 'void', 'gone', 'not_desk' ), true ) ) {
			self::patch( $name, static function ( array $x ) use ( $d ) {
				return '' !== (string) ( $x['cu'] ?? '' ) ? null : array( 'cu' => 'done', 'why' => 'handoff_' . $d['state'], 'dn' => (int) self::now() ) + $x;
			} );
			self::log( $num . ' will not go to the billing system (' . $d['state'] . '); its lead has nothing more to learn.' );   // sentinel:allow the words "billing system (" in a sentence, no call
			return false;
		}
		$row = 'ok' === $d['state'] ? $d['row'] : array();
		$fid = (string) ( $row['fb_id'] ?? '' );
		$at  = strtotime( (string) ( $row['fb_at'] ?? '' ) );
		if ( 'done' !== (string) ( $row['fb_state'] ?? '' ) || ! ZEST_Desk::fb_id_ok( $fid ) || ( false !== $at && $at + self::HANDOFF_AFTER_S > (int) self::now() ) ) {
			return false;   // not there yet, or only just: it is handed on by whoever sent it
		}
		$rid = self::row_id( $fid );
		if ( $rid <= 0 ) {
			return false;
		}
		self::log( $num . ' is in the billing system (id ' . $fid . ') and its lead was never told; it is now.' );   // sentinel:allow the words "billing system (" in a sentence, no call
		self::after_row( $id, $num, $fid, (string) ( $row['fb_number'] ?? '' ), $rid, $d['body'] );
		$raw = self::read( $name );
		$x   = is_string( $raw ) ? self::decode( $raw ) : null;
		return is_array( $x ) && '' !== (string) ( $x['cu'] ?? '' );
	}

	/* ------------------------------------------------------------------ who gets one, and from what */

	/** At the first email: made on the desk, not linked, not void, not on its way to the billing system, with an email address. */
	private static function first_email_ok( array $row, array $body ): bool {
		$num = (string) ( $row['number'] ?? '' );
		return 'estimate' === ( $row['kind'] ?? '' ) && 'estimate' === ( $body['kind'] ?? 'estimate' ) && self::is_desk_estimate( $num ) && ! self::linked( $num, $body )
			&& 'void' !== (string) ( $row['status'] ?? '' ) && 'waiting' === (string) ( $row['fb_state'] ?? '' ) && array_key_exists( 'fb_checked', $row ) && 0 === (int) $row['fb_checked']
			&& '' !== self::customer( $body )['email'] && empty( $body['est']['row'] );   // (one that stands for an estimate of Estimates has that one's lead)
	}

	/** The desk's own number for an estimate, of a real day: a linked record's month never is one. */
	private static function is_desk_estimate( string $num ): bool {
		return ZEST_Docs_Gate::is_temp_number( $num ) && 'E' === substr( $num, 5, 1 ) && (int) substr( $num, 7, 2 ) >= 1 && (int) substr( $num, 7, 2 ) <= 12;
	}

	/** An older document of the billing system, sent again from the desk. */
	private static function linked( string $num, array $body ): bool {
		return array_key_exists( 'old_fb', $body ) || ( class_exists( 'ZEST_Desk_Old' ) && ( ZEST_Desk_Old::is_linked_number( $num ) || null !== ZEST_Desk_Old::old_of_body( $body ) ) );
	}

	/** The estimate in the store: { state: ok (row, body) | void | gone | not_desk | down | locked }. */
	private static function doc( string $id ): array {
		$g = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ), 5 );
		if ( empty( $g['ok'] ) ) {
			return array( 'state' => 'not_found' === (string) ( $g['error'] ?? '' ) ? 'gone' : 'down' );
		}
		$row = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : array();
		if ( 'void' === (string) ( $row['status'] ?? '' ) ) {
			return array( 'state' => 'void' );
		}
		$body = ZEST_Docs_Gate::unseal( (string) ( $g['result']['body'] ?? '' ) );
		if ( ! is_array( $body ) ) {
			return array( 'state' => 'locked' );   // the key's trouble, not the estimate's
		}
		$num = (string) ( $row['number'] ?? '' );
		return 'estimate' === ( $row['kind'] ?? '' ) && self::is_desk_estimate( $num ) && ! self::linked( $num, $body ) ? array( 'state' => 'ok', 'row' => $row, 'body' => $body ) : array( 'state' => 'not_desk' );
	}

	/** The customer as the CRM takes one. A name that was not told apart stands whole in the first one. */
	private static function customer( array $body ): array {
		$c = is_array( $body['customer'] ?? null ) ? $body['customer'] : array();
		$v = static function ( string ...$keys ) use ( $c ): string {
			foreach ( $keys as $k ) {
				$t = is_scalar( $c[ $k ] ?? null ) ? trim( (string) $c[ $k ] ) : '';
				if ( '' !== $t ) {
					return $t;
				}
			}
			return '';
		};
		$apart = '' !== $v( 'first', 'last' );
		return array(
			'first_name' => $apart ? $v( 'first' ) : $v( 'name', 'company' ),
			'last_name'  => $v( 'last' ),
			'email'      => $v( 'email' ),
			'phone'      => $v( 'phone', 'phone_home', 'phone_work' ),
			'street'     => trim( $v( 'street' ) . ' ' . $v( 'street2' ) ),
			'city'       => $v( 'city' ),
			'state'      => $v( 'state' ),
			'zip'        => $v( 'zip' ),
		);
	}

	/** Which email address a contact was found by, as the marker keeps it: a hash, never the address. */
	private static function email_key( string $email ): string {
		return substr( hash( 'sha256', 'zest_desk_lead|' . strtolower( trim( $email ) ) ), 0, 16 );
	}

	/** The estimate's lines with the closing line the customer's paper has. */
	private static function lines( array $body ): array {
		$lines = array_values( array_filter( (array) ( $body['lines'] ?? array() ), 'is_array' ) );
		return class_exists( 'ZEST_Desk_Paper' ) && method_exists( 'ZEST_Desk_Paper', 'tax_line' ) ? ZEST_Desk_Paper::tax_line( $lines ) : $lines;
	}

	private static function items( array $lines ): array {
		return array_map( static function ( array $l ): array {
			$q = (string) ( $l['qty'] ?? '1' );
			return array( 'description' => (string) ( $l['name'] ?? '' ), 'sub_description' => (string) ( $l['description'] ?? '' ), 'quantity' => is_numeric( $q ) ? $q + 0 : 1, 'unit_price' => round( (int) ( $l['rate_cents'] ?? 0 ) / 100, 2 ) );
		}, $lines );
	}

	/** The desk's own total, added up in whole cents, with its tax. */
	private static function total( array $lines ): float {
		$c = 0;
		foreach ( $lines as $l ) {
			$c += (int) ZEST_Docs_Gate::line_cents( (string) ( $l['qty'] ?? '1' ), (int) ( $l['rate_cents'] ?? 0 ) );
		}
		$c += class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( $lines ) : 0;
		return round( $c / 100, 2 );
	}

	/**
	 * The salesperson's name for the note, '' when nobody can be credited: an administrator's choice, else whom it is for, else
	 * its maker, by the rule its sender to the billing system goes by.
	 */
	private static function salesperson( array $row, array $body ): string {
		if ( is_callable( array( 'ZEST_Desk_Catchup', 'salesperson' ) ) ) {
			$s = ZEST_Desk_Catchup::salesperson( $body, $row );
			return is_array( $s ) ? (string) ( $s['name'] ?? '' ) : '';
		}
		$all = get_option( ZEST_Desk::FOR_OVERRIDE, array() );
		$uid = is_array( $all ) ? (int) ( $all[ (string) ( $row['id'] ?? '' ) ] ?? 0 ) : 0;
		if ( $uid <= 0 ) {
			$uid = isset( $body['for'] ) ? (int) ( is_array( $body['for'] ) ? ( $body['for']['uid'] ?? 0 ) : 0 ) : (int) ( $body['made_by']['id'] ?? 0 );
		}
		foreach ( $uid > 0 ? ZEST_Desk::people_for() : array() as $p ) {
			if ( (int) $p['uid'] === $uid ) {
				return (string) $p['name'];
			}
		}
		return '';
	}

	/**
	 * The lead of the estimate this one was made from, by that estimate's number or id: { lead, contact, num, row }, lead '' when
	 * it is still on its way; null when it was made from none, or that one gets no lead; false when the database did not answer.
	 *
	 * @return array|null|false
	 */
	private static function source_lead( array $body ) {
		$num = trim( (string) ( is_scalar( $body['from_fb'] ?? null ) ? $body['from_fb'] : '' ) );
		$old = is_array( $body['from_old'] ?? null ) && 'estimate' === ( $body['from_old']['kind'] ?? '' ) && ZEST_Desk::fb_id_ok( $body['from_old']['id'] ?? '' ) ? (string) $body['from_old']['id'] : '';
		// By its id where the desk kept one: a number can be given twice, an id is one document's.
		$row = '' === $num . $old || ! class_exists( 'ZEST_Desk_Old' ) ? null : ZEST_Desk_Old::row_with_lead( $old, $num );
		if ( ! is_array( $row ) ) {
			return $row;
		}
		$lead = ZEST_Crm_Lead::id( $row['crm_lead_id'] ?? '' );
		if ( '' === $lead && ! self::on_its_way( (int) ( $row['id'] ?? 0 ) ) ) {
			return null;
		}
		$its = trim( (string) ( $row['billing_doc_num'] ?? '' ) );
		return array( 'lead' => $lead, 'contact' => ZEST_Crm_Lead::id( $row['crm_contact_id'] ?? '' ), 'num' => ZEST_Desk::fb_number_ok( $its ) ? $its : $num, 'row' => (int) ( $row['id'] ?? 0 ) );
	}

	/** The lead the estimate's own row has ('' none), by the row's id or the billing system's; false when it cannot be read. */
	private static function row_lead( array $fb ) {
		global $wpdb;
		$row = (int) ( $fb['row'] ?? 0 );
		$row = $row > 0 ? $row : self::row_id( (string) ( $fb['id'] ?? '' ) );
		if ( $row <= 0 ) {
			return false;
		}
		$t                = ZEST_DB::estimates_table();
		$wpdb->last_error = '';
		$v                = $wpdb->get_var( $wpdb->prepare( "SELECT crm_lead_id FROM {$t} WHERE id = %d", $row ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table
		return '' !== (string) $wpdb->last_error ? false : ZEST_Crm_Lead::id( $v );
	}

	/** What this row of Estimates knows of the CRM: { lead, contact }, each '' when it has none; false when it cannot be read. */
	private static function row_crm( int $row ) {
		global $wpdb;
		$t                = ZEST_DB::estimates_table();
		$wpdb->last_error = '';
		$r                = $wpdb->get_row( $wpdb->prepare( "SELECT crm_lead_id, crm_contact_id FROM {$t} WHERE id = %d", $row ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table
		return '' !== (string) $wpdb->last_error ? false : array( 'lead' => ZEST_Crm_Lead::id( $r['crm_lead_id'] ?? '' ), 'contact' => ZEST_Crm_Lead::id( $r['crm_contact_id'] ?? '' ) );
	}

	/**
	 * Is a lead for this row of Estimates still to come: its own, or that of the desk's estimate it is the row of? Whoever has
	 * something to say on that lead then waits instead of taking the estimate for one without a lead. One that came since the
	 * asker read the row is still to come for them: they read the row again, and find it. A database that does not answer:
	 * yes, it cannot be ruled out.
	 */
	public static function on_its_way( int $row ): bool {
		if ( $row <= 0 || null !== self::waits_for( $row ) ) {
			return $row > 0;
		}
		$now = self::row_crm( $row );
		return false === $now || '' !== $now['lead'];
	}

	/**
	 * The marker of the lead this row of Estimates still waits for: its own, or that of the desk's estimate it is the row of.
	 * null when it waits for none; false when the database did not answer.
	 *
	 * @return array|null|false
	 */
	private static function waits_for( int $row ) {
		$kinds = $row > 0 && ZEST_Crm_Lead::ready() ? self::kinds() : array();
		$own   = in_array( self::ROW, $kinds, true ) ? self::read( self::MARK . self::ROW . $row ) : null;
		$all   = false !== $own && in_array( self::DOC, $kinds, true ) ? self::scan( self::DOC ) : array();
		if ( false === $own || null === $all ) {
			return false;
		}
		$m = null !== $own ? self::decode( $own ) : null;
		if ( null !== $m && self::due( $m, PHP_INT_MAX ) ) {
			return $m;
		}
		foreach ( $all as $raw ) {
			$m = self::decode( $raw );
			if ( null !== $m && 'due' === ( $m['cu'] ?? '' ) && (int) ( $m['fb']['row'] ?? 0 ) === $row && self::due( $m, PHP_INT_MAX ) ) {
				return $m;
			}
		}
		return null;
	}

	/** The Estimates row of an estimate of the billing system, 0 when there is none. */
	private static function row_id( string $billing_id ): int {
		$row = class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::newest_real_row( $billing_id ) : null;
		return $row ? (int) $row['id'] : 0;
	}

	/* ------------------------------------------------------------------ telling */

	/** An administrator is told: of one of the desk's on its panel while a billing system is connected, else in the site's activity log. */
	private static function tell( string $code, string $num, string $words, string $name ): void {
		if ( null !== self::$told ) {
			call_user_func( self::$told, $code, $num, $words );
			return;
		}
		try {
			$row = self::is_row( $name );
			if ( ! $row && self::billing() && is_callable( array( 'ZEST_Desk_Catchup', 'add_note' ) ) ) {
				ZEST_Desk_Catchup::add_note( $code, $num, $words );
			} elseif ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
				ZDZ_Admin_Dashboard::log_action( 0, ( $row ? 'estimate_' : 'desk_' ) . $code, ( $row ? __( 'Estimates', 'zorderz' ) : __( 'Document desk', 'zorderz' ) ) . ': ' . $words, $row ? 'estimate-creator' : ZEST_Desk::APP_ID, array( 'number' => $num, 'code' => $code ) );
			}
		} catch ( \Throwable $e ) {
			self::log( 'an administrator could not be told (' . get_class( $e ) . ').' );
		}
	}

	private static function log( string $words ): void {
		error_log( 'Zorderz Estimates (lead worker): ' . $words );
	}

	/** A number as a line shows it. */
	private static function shown( string $n ): string {
		$n = mb_substr( (string) preg_replace( '/[^\p{L}\p{N}№°_.:#\/ -]/u', '', $n ), 0, 64 );
		return '' !== $n ? $n : '?';
	}
}
