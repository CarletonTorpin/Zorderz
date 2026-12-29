<?php
/**
 * Zorderz Prep: the job check at work (ZPREP_Match says what is right; this is where it is asked).
 *
 *   the queue        every card is checked. A manager sees each answer. While waiting jobs are kept from the shop, anyone else
 *                    is sent only the jobs that match or were released, and no word, count or mark about any other
 *   opening a job    somebody held to the check is stopped at a job that is with the office, before its notes go anywhere and
 *                    again when the rows are read. Where code settles a count, the rows are brought to it
 *   the presses      a manager releases a job as it stands or takes that back, marks a reader's notice read; an administrator
 *                    turns the hiding on or off
 *
 * NOT CHECKED IS NEVER THE SAME AS MATCHED: when anything here fails, somebody held to the check gets nothing, and a manager
 * is told the check did not run. For everyone else, and with the check switched off, Prep works as it does without it.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zprep-match.php';
require_once __DIR__ . '/class-zprep-match-store.php';
require_once __DIR__ . '/class-zprep-match-notices.php';

class ZPREP_Match_Desk {

	/** Card or estimate number => the lead a manager opened it under, so a card with no lead of its own can be checked. */
	const LEADS_OPT = 'zprep_match_leads';
	const LEADS_MAX = 400;

	const LOOK_S      = 4.0;  // all the lead lookups of one queue, together
	const CALL_S      = 4;    // one call to the CRM for this
	const LOOKBACK    = 180;  // days: a job made this week may stand on an estimate months old

	/** Injected in tests: the two billing lists, as callable(): [ approved rows, invoice rows, answered ]. Null rows: billing is not connected. */
	public static $lists = null;
	/** Injected in tests: what the reader says of the reading just made, as callable(): [ its summary, its record of it ] (on a site, ZPREP_AI's). */
	public static $reader = null;

	public static function init(): void {
		add_action( 'wp_ajax_zprep_match_release', array( __CLASS__, 'ajax_release' ) );
		add_action( 'wp_ajax_zprep_match_hide', array( __CLASS__, 'ajax_hide' ) );
		add_action( 'wp_ajax_zprep_ai_notice_read', array( __CLASS__, 'ajax_notice_read' ) );
	}

	/** What somebody who is not the office is told at a job that is with the office. No count, no reason. */
	public static function waiting_message(): string {
		return __( 'This job is with the office. It will be in your list when it is ready to cut.', 'zorderz' );
	}

	private static function office( ?int $uid = null ): bool {
		return ZPREP_Dashboard::is_manager( $uid ?? (int) get_current_user_id() );
	}

	/**
	 * Is this person held to the check? Never a manager, and never somebody working only the jobs a manager gave them by hand;
	 * anyone else, while waiting jobs are kept from the shop.
	 */
	public static function strict( ?int $uid = null ): bool {
		$uid = $uid ?? (int) get_current_user_id();
		return ZPREP_Match::hide_on() && ! self::office( $uid ) && 'assignee' !== ZPREP_Dashboard::queue_mode( $uid );
	}

	/** How far back the queue reads approved estimates: further while jobs are checked against them. */
	public static function lookback_days(): int {
		return ZPREP_Match::on() ? self::LOOKBACK : 60;
	}

	private static function log( string $what, \Throwable $e ): void {
		error_log( '[Zorderz Prep] ' . $what . ': ' . get_class( $e ) ); // no name, no note, no number
	}

	/* ================================================================
	 * THE QUEUE
	 * ================================================================ */

	/**
	 * Check a queue's cards, and leave out what this person is not to see.
	 *
	 * @param array      $out      the queue as built: { configured, stage, jobs, trace }.
	 * @param array|null $approved the approved estimates it read, or null when billing is not connected.
	 * @param array      $invoices the invoices it read.
	 * @param object     $crm      ZPREP_Crm.
	 * @return array the queue; a manager's also has 'match' (counts, or why the check did not run).
	 */
	public static function queue_step( array $out, ?array $approved, array $invoices, int $me, string $mode, $crm ): array {
		$office = 'manager' === $mode;
		if ( $office ) {
			foreach ( $out['jobs'] as $i => $job ) {
				$notice = is_array( $job ) ? ZPREP_Match_Notices::for_card( $job ) : null;
				if ( $notice ) {
					$out['jobs'][ $i ]['ai_notice'] = $notice;
				}
			}
		}
		if ( ! ZPREP_Match::on() ) {
			$out['jobs'] = self::without_sides( $out['jobs'] );
			return $out;
		}
		$hide   = ZPREP_Match::hide_on();
		$strict = $hide && ! $office && 'assignee' !== $mode;
		$known  = ZPREP_Kinds::known();
		if ( $hide && ! $office ) {
			$out['trace'] = array(); // it names jobs, and why they left the list
		}
		if ( ( null === $approved || ! $known ) && ! $hide ) {
			$out['jobs'] = self::without_sides( $out['jobs'] );
			return $office ? $out + array( 'match' => self::not_running( $known ? 'billing' : 'kinds', $me ) ) : $out;
		}
		try {
			ZPREP_Match::$reader = $me; // a question holds a price only for somebody who may see one
			$answered            = null !== $approved && $known && ZPREP_Billing::lists_answered();
			$ix                  = ZPREP_Match::index_lists( (array) $approved, null === $approved ? array() : $invoices );
			$now                 = time();
			list( $sides, $pending ) = self::look_up( $out['jobs'], $ix, ( $office || $strict ) ? $crm : null );
			list( $out['jobs'], $sides, $pending ) = self::with_typed( $out['jobs'], $ix, $sides, $pending );
			$first  = ZPREP_Match::check_cards( $out['jobs'], $ix, $answered, array(), $sides, $now, $pending );
			$stored = ZPREP_Match_Store::rows_for( array_column( $first, 'key' ) );
			$checks = $stored ? ZPREP_Match::check_cards( $out['jobs'], $ix, $answered, $stored, $sides, $now, $pending ) : $first;
			foreach ( $checks as $i => $c ) {
				$job = $out['jobs'][ $i ];
				ZPREP_Match_Store::keep( $c, $stored[ $c['key'] ] ?? null, ZPREP_Match::doc_for( $job, ZPREP_Match::side_of( $job, $sides ), $ix ), $now, $answered, $job );
			}
			ZPREP_Match_Store::prune( $now );
		} catch ( \Throwable $e ) {
			// The check never takes the queue down. What somebody held to it is sent then is no customer's job at all.
			self::log( 'the job check stopped', $e );
			if ( $strict ) {
				$out['jobs'] = array_values( array_filter( $out['jobs'], static function ( $j ) { return is_array( $j ) && ! empty( $j['billing_possible'] ); } ) );
			}
			$out['jobs'] = self::without_sides( $out['jobs'] );
			return $office ? $out + array( 'match' => self::not_running( 'failed', $me ) ) : $out;
		}

		$jobs = array();
		foreach ( $out['jobs'] as $i => $job ) {
			$c = $checks[ $i ] ?? null;
			if ( $c ) {
				$side = ZPREP_Match::side_of( $job, $sides );
				if ( $side && (int) $side['tally']['total'] > 0 ) {
					$job['cut_count'] = (int) $side['tally']['total']; // counted by the rule the job is checked by
					$job              = ZPREP_Match::follow_card( $job, $c, $side );
				}
				if ( $office ) {
					$job['match'] = self::view( $c );
				} elseif ( $strict && ! $c['ok'] ) {
					continue;
				}
			}
			$jobs[] = $job;
		}
		$out['jobs'] = self::without_sides( $jobs );
		if ( $office ) {
			$out['match'] = array( 'active' => true, 'answered' => $answered, 'hide' => $hide, 'may_hide' => user_can( $me, 'manage_options' ) ) + ZPREP_Match::summary( $checks );
			if ( ! $known || null === $approved ) {
				$out['match']['why'] = $known ? 'billing' : 'kinds';
			}
		}
		return $out;
	}

	/** Why the check is on and says nothing: 'billing' (not connected), 'kinds' (nothing to tell a piece by), 'failed'. */
	private static function not_running( string $why, int $me ): array {
		return array( 'active' => false, 'why' => $why, 'hide' => ZPREP_Match::hide_on(), 'may_hide' => user_can( $me, 'manage_options' ) );
	}

	/** The cards without the notes' side they carried here: it holds the first words of people's notes. */
	private static function without_sides( array $jobs ): array {
		foreach ( $jobs as &$j ) {
			if ( is_array( $j ) ) {
				unset( $j['match_c'] );
			}
		}
		unset( $j );
		return array_values( $jobs );
	}

	/** One check as a manager's card carries it. */
	private static function view( array $c ): array {
		$u = $c['released_by'] > 0 ? get_userdata( $c['released_by'] ) : null;
		return array(
			'key'         => $c['key'],
			'answer'      => $c['answer'],
			'ok'          => $c['ok'],
			'released'    => $c['released'],
			'released_by' => $u ? (string) $u->display_name : '',
			'released_on' => '' !== (string) $c['released_at'] ? ZPREP_Match::day( (int) strtotime( $c['released_at'] . ' UTC' ) ) : '',
			'diffs'       => array_values( $c['diffs'] ),
			'follows'     => array_values( $c['follows'] ),
			'notes'       => in_array( 'note', $c['codes'], true ) ? array_values( $c['snips'] ) : array(),
			'release_fp'  => $c['release_fp'],
			'can_release' => ZPREP_Match::can_release( $c ),
			'open_first'  => (bool) array_intersect( array( 'lead_none', 'no_key' ), $c['codes'] ), // opening the job in Prep ties its lead to the card
			'read_known'  => $c['read_known'],
		);
	}

	/**
	 * The measurements of cards that carry no lead (an invoice brought them into the queue): from the lead a manager last
	 * opened that card under, else the one whose measurements name its estimate. A few each time, the longest waiting first,
	 * within a few seconds; what was found is remembered for a while (counts and fingerprints, never a note's words).
	 *
	 * @param object|null $crm null: nobody here would use the answer, so nothing is looked up.
	 * @return array{0:array,1:array} card number => lead_side() (empty: none found), card number => true: not looked for yet.
	 */
	private static function look_up( array $jobs, array $ix, $crm ): array {
		$sides   = array();
		$pending = array();
		$todo    = array();
		$map     = self::leads();
		$looked  = get_transient( 'zprep_match_looked' ); // card number => when its lead was last looked for
		$looked  = is_array( $looked ) ? $looked : array();
		foreach ( $jobs as $job ) {
			$num = is_array( $job ) ? (string) ( $job['estimate_number'] ?? '' ) : '';
			if ( '' === $num || ! empty( $job['billing_possible'] ) || isset( $job['match_c'] ) || isset( $sides[ $num ] ) || isset( $todo[ $num ] ) ) {
				continue;
			}
			$est  = ZPREP_Match::doc_side( $job, $ix )['est_number'];
			$est  = '' === $est && 'invoice' !== (string) ( $job['billing_source'] ?? '' ) ? $num : $est;
			// A lead a manager opened this very card under is its lead. One remembered under the estimate number must still name it.
			$own  = (int) ( $map[ $num ] ?? 0 );
			$lead = $own > 0 ? $own : ( '' !== $est ? (int) ( $map[ $est ] ?? 0 ) : 0 );
			if ( '' === $est && $lead <= 0 ) {
				continue; // nothing to look a lead up by, until a manager opens the card
			}
			$memo = 'zprep_match_c_' . md5( $num . '|' . $est . '|' . $lead );
			$hit  = get_transient( $memo );
			if ( is_array( $hit ) && ! empty( $hit['wait'] ) ) {
				$pending[ $num ] = true;
			} elseif ( is_array( $hit ) && isset( $hit['side'] ) ) {
				$sides[ $num ] = (array) $hit['side'];
			} else {
				$todo[ $num ] = array( 'est' => $est, 'lead' => $lead, 'own' => $own > 0, 'memo' => $memo, 'at' => (float) ( $looked[ $num ] ?? 0 ) );
			}
		}
		if ( ! $todo ) {
			return array( $sides, $pending );
		}
		uasort( $todo, static function ( $a, $b ) { return $a['at'] <=> $b['at']; } );
		$had   = ZPREP_Match_Store::rows_for( array_filter( array_map( static function ( $t ) { return ZPREP_Match::job_key( $t['est'] ); }, $todo ), 'strlen' ) );
		$left  = ( $crm && $crm->is_ready() ) ? (int) apply_filters( 'zprep_match_lead_lookups', 3 ) : 0;
		$until = microtime( true ) + self::LOOK_S;
		foreach ( $todo as $num => $t ) {
			$num = (string) $num;
			if ( $left <= 0 || microtime( true ) > $until ) {
				$pending[ $num ] = true;
				continue;
			}
			--$left;
			$looked[ $num ] = microtime( true );
			$side           = self::side_for( $crm, $t, $until );
			$key            = ZPREP_Match::job_key( $t['est'] );
			if ( ! $side && '' !== (string) ( $had[ $key ]['lead_fp'] ?? '' ) ) {
				// It was found before: more likely the CRM not answering than the lead gone. Asked again in two minutes.
				set_transient( $t['memo'], array( 'wait' => true ), 2 * MINUTE_IN_SECONDS );
				$pending[ $num ] = true;
				continue;
			}
			set_transient( $t['memo'], array( 'side' => $side ), ( $side ? 10 : 5 ) * MINUTE_IN_SECONDS );
			$sides[ $num ] = $side;
		}
		set_transient( 'zprep_match_looked', array_slice( $looked, -200, null, true ), DAY_IN_SECONDS );
		return array( $sides, $pending );
	}

	/**
	 * The sizes somebody typed for a job stand in where no lead gives any: such a card is checked by them.
	 *
	 * @return array{0:array,1:array,2:array} the cards, the sides, the cards still to be looked for.
	 */
	private static function with_typed( array $jobs, array $ix, array $sides, array $pending ): array {
		$want = array();
		foreach ( $jobs as $i => $job ) {
			$num = is_array( $job ) ? (string) ( $job['estimate_number'] ?? '' ) : '';
			if ( ! is_array( $job ) || ! empty( $job['billing_possible'] ) || ! empty( $job['match_c']['has_block'] ) || ! empty( $sides[ $num ]['has_block'] ) ) {
				continue;
			}
			$invoice = 'invoice' === (string) ( $job['billing_source'] ?? '' );
			$est     = $invoice ? ZPREP_Match::doc_side( $job, $ix )['est_number'] : $num;
			foreach ( ZPREP_Marks::keys( (int) ( $job['lead_id'] ?? 0 ), $est, $invoice ? $num : '' ) as $key ) {
				$want[ $key ][] = $i;
			}
		}
		foreach ( $want ? ZPREP_Job_Sizes::of_keys( array_keys( $want ) ) : array() as $key => $row ) {
			$side          = ZPREP_Match::lead_side( array( ZPREP_Job_Sizes::note_of( $row ) ) );
			$side['snips'] = array();
			foreach ( $want[ $key ] as $i ) {
				$num = (string) ( $jobs[ $i ]['estimate_number'] ?? '' );
				if ( isset( $jobs[ $i ]['match_c'] ) || '' === $num ) {
					$jobs[ $i ]['match_c'] = $side;
				} else {
					$sides[ $num ] = $side;
				}
				unset( $pending[ $num ] );
			}
		}
		return array( $jobs, $sides, $pending );
	}

	/** One card's measurements from the CRM, without the first words of anybody's note; empty when no lead is surely its. */
	private static function side_for( $crm, array $t, float $until ): array {
		// Each call to the CRM for this is cut off after a few seconds: a queue is waiting on it.
		$quick = static function ( $args ) {
			if ( is_array( $args ) ) {
				$args['timeout'] = min( self::CALL_S, max( 1, (float) ( $args['timeout'] ?? self::CALL_S ) ) );
			}
			return $args;
		};
		add_filter( 'http_request_args', $quick, 99 );
		try {
			$lead = $t['lead'] > 0 ? $crm->get_lead_by_id( $t['lead'] ) : null;
			$side = is_array( $lead ) ? ZPREP_Match::lead_side( (array) ( $lead['notes'] ?? array() ) ) : array();
			if ( $side && ! $t['own'] && '' !== $side['est'] && $side['est'] !== $t['est'] ) {
				$side = array();
			}
			if ( ! $side && '' !== $t['est'] && microtime( true ) <= $until ) {
				$lead = $crm->find_lead_by_estimate_number( $t['est'], $until );
				$side = is_array( $lead ) ? ZPREP_Match::lead_side( (array) ( $lead['notes'] ?? array() ) ) : array();
			}
		} finally {
			remove_filter( 'http_request_args', $quick, 99 );
		}
		if ( $side ) {
			$side['snips'] = array();
		}
		return $side;
	}

	private static function leads(): array {
		$map = get_option( self::LEADS_OPT, array() );
		return is_array( $map ) ? $map : array();
	}

	/** The lead a manager last opened this card or estimate under, or 0. Whoever uses it checks that it is still the job's. */
	public static function lead_of( string $card, string $estimate ): int {
		$map = self::leads();
		return (int) ( $map[ $card ] ?? $map[ $estimate ] ?? 0 );
	}

	private static function remember_lead( array $numbers, int $lead_id ): void {
		$map   = self::leads();
		$moved = false;
		foreach ( $lead_id > 0 ? $numbers : array() as $n ) {
			if ( '' === $n || (int) ( $map[ $n ] ?? 0 ) === $lead_id ) {
				continue;
			}
			unset( $map[ $n ] );
			$map[ $n ] = $lead_id;
			$moved     = true;
		}
		if ( $moved ) {
			update_option( self::LEADS_OPT, array_slice( $map, -self::LEADS_MAX, null, true ), false );
		}
	}

	/* ================================================================
	 * OPENING A JOB (called from ZPREP_Dashboard::ajax_parse_measurements())
	 * ================================================================ */

	/** The notes a browser sent back, or null: somebody held to the check is read the lead's notes as the CRM has them now. */
	public static function browser_notes( $notes ): ?array {
		return is_array( $notes ) && ! self::strict() ? array_values( array_filter( $notes, 'is_string' ) ) : null;
	}

	/** One document number, or '' when it is not plainly one. */
	private static function number( string $n ): string {
		return ZDZ_Doc_Number::clean( $n );
	}

	/**
	 * Before a job's notes are read: stop somebody who is held to the check at a job that is with the office (so nothing about
	 * it is sent to the reader for them), and settle here, before the reading, what the bill asks of its rows.
	 *
	 * @param array $notes    the lead's notes.
	 * @param array $customer the card's facts as the browser sent them: its number is used to find the card, never as the job's.
	 * @return array what read() and reply() need.
	 */
	public static function open( array $notes, int $lead_id, array $customer ): array {
		$ref = is_scalar( $customer['estimate_number'] ?? '' ) ? substr( (string) ( $customer['estimate_number'] ?? '' ), 0, 200 ) : '';
		$ctx = array(
			'notes'   => $notes,
			'lead_id' => $lead_id,
			// Several jobs opened as one sheet are not one record: the picker says so, and sends their numbers with commas.
			'batch'   => ! empty( $_POST['batch'] ) || false !== strpos( $ref, ',' ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller (ajax_parse_measurements) has checked the nonce and app access.
			'card'    => self::number( $ref ),
			'origin'  => isset( $_POST['origin_card'] ) && is_scalar( $_POST['origin_card'] ) ? self::number( substr( sanitize_text_field( wp_unslash( (string) $_POST['origin_card'] ) ), 0, 64 ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
			'want'    => null,
			'said'    => '',
		);
		if ( $ctx['batch'] ) {
			$ctx['card'] = '';
		}
		if ( ZPREP_Match::on() ) {
			self::gate( $ctx, null );
			$ctx['want'] = self::settled( $ctx );
		}
		return $ctx;
	}

	/**
	 * The rows a reading gave, as they are to be cut: each under the kind the business lists it as, sized where its kind has a
	 * standard size, brought to the billed counts where code settles them, and with the size a blank is cut at. Somebody held
	 * to the check is stopped here when the rows do not come to what the job should be.
	 *
	 * @param array $ctx    open()'s answer; what code changed is noted in it for reply().
	 * @param array $parsed the reader's answer.
	 */
	public static function read( array &$ctx, array $parsed ): array {
		$given = is_array( $parsed['measurements'] ?? null );
		$rows  = self::own_marks_only( $given ? $parsed['measurements'] : array() );
		if ( ZPREP_Match::on() ) {
			list( $rows, $ctx['said'] ) = self::follow( $ctx['want'], $rows );
			self::gate( $ctx, $rows );
		}
		if ( $given ) {
			$parsed['measurements'] = ZPREP_Engine::with_cut_sizes( $rows );
		}
		return $parsed;
	}

	/** What the page is sent. The office is told what code did and why; nobody else is, and nothing raises the question. */
	public static function reply( array $ctx, array $reply ): array {
		$office = self::office();
		self::keep_notice( $ctx, $office );
		if ( ! ZPREP_Match::on() ) {
			return $reply;
		}
		if ( $office ) {
			$reply['bill_said'] = $ctx['said'];
			return $reply;
		}
		foreach ( (array) ( $reply['parsed']['measurements'] ?? array() ) as $i => $m ) {
			if ( is_array( $m ) ) {
				unset( $reply['parsed']['measurements'][ $i ]['adjustment'] );
			}
		}
		if ( self::strict() ) {
			$reply['applied_adjustments'] = false;
		}
		return $reply;
	}

	/** A reader's row never carries in a mark that only Prep's own code sets; its kind is the one its line names in the list. */
	private static function own_marks_only( array $rows ): array {
		$listed = ZPREP_Kinds::all();
		foreach ( $rows as &$m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			unset( $m['size_source'], $m['as_typed'], $m['as_cut'], $m['cut_w_in'], $m['cut_h_in'], $m['adjustment'], $m['added'] );
			$kind = $listed ? ZPREP_Kinds::of_text( (string) ( $m['source_line'] ?? '' ) ) : '';
			if ( isset( $listed[ $kind ] ) ) {
				$m['kind'] = $kind;
			}
			$round = in_array( (string) ( $m['shape'] ?? '' ), array( 'circle', 'half_circle' ), true );
			$size  = ( $listed && ! $round && self::blank( $m, 'width_in' ) && self::blank( $m, 'height_in' ) ) ? ZPREP_Kinds::blank_for( (string) ( $m['kind'] ?? '' ) ) : null;
			if ( $size ) {
				$m['width_in']    = $size['w'];
				$m['height_in']   = $size['h'];
				$m['size_source'] = 'standard';
			}
		}
		unset( $m );
		return $rows;
	}

	private static function blank( array $m, string $side ): bool {
		return ! is_numeric( $m[ $side ] ?? null ) || (float) $m[ $side ] <= 0;
	}

	/* ------------------------------------------------------------------ the counts */

	/** The two billing lists now: [ index, answered ]. */
	private static function lists(): array {
		if ( is_callable( self::$lists ) ) {
			list( $approved, $invoices, $answered ) = call_user_func( self::$lists );
			return array( ZPREP_Match::index_lists( (array) $approved, (array) $invoices ), $answered && null !== $approved );
		}
		$billing = new ZPREP_Billing();
		if ( ! $billing->is_ready() ) {
			return array( ZPREP_Match::index_lists( array(), array() ), false );
		}
		$ix = ZPREP_Match::index_lists( $billing->list_approved_queue_estimates( self::lookback_days() ), $billing->list_recent_queue_invoices() );
		return array( $ix, ZPREP_Billing::lists_answered() );
	}

	/**
	 * The row kept about the job being opened, and the key it is kept under. A card a manager tied to this lead, whose own
	 * number is not the one the lead's measurements name (an estimate made again under a new number), is kept under the
	 * card's: it is asked there too.
	 *
	 * @return array{0:string,1:?array,2:string} key, row, estimate number.
	 */
	private static function kept_for( array $ctx, string $est ): array {
		$key = ZPREP_Match::job_key( '' !== $est ? $est : ( ctype_digit( $ctx['card'] ) ? $ctx['card'] : '' ), $ctx['lead_id'], $ctx['card'] );
		$row = '' !== $key ? ( ZPREP_Match_Store::rows_for( array( $key ) )[ $key ] ?? null ) : null;
		if ( ! $row && ! $ctx['batch'] ) {
			$map = self::leads();
			foreach ( array( $ctx['origin'], $ctx['card'] ) as $n ) {
				if ( '' === $n || $n === $est || $ctx['lead_id'] <= 0 || (int) ( $map[ $n ] ?? 0 ) !== $ctx['lead_id'] ) {
					continue;
				}
				$k   = ZPREP_Match::job_key( $n );
				$hit = ZPREP_Match_Store::rows_for( array( $k ) );
				if ( isset( $hit[ $k ] ) ) {
					return array( $k, $hit[ $k ], $n );
				}
			}
		}
		return array( $key, $row, $est );
	}

	/** The billing side kept in a row, when it was read no longer ago than $age seconds (0: however long ago); else null. */
	private static function kept_doc( ?array $row, int $age ): ?array {
		$doc = $row ? json_decode( (string) $row['bill_json'], true ) : null;
		if ( ! is_array( $doc ) || empty( $doc['read'] ) || ( $age > 0 && time() - (int) strtotime( (string) $row['checked_at'] . ' UTC' ) > $age ) ) {
			return null;
		}
		return $doc;
	}

	/** The billing side read now, found the way the queue found it, else by the number the measurements name. */
	private static function doc_now( ?array $row, array $side, string $est, array $ix ): array {
		$was = $row ? json_decode( (string) $row['bill_json'], true ) : null;
		$ref = (array) ( $was['ref'] ?? array() );
		$ref = '' !== (string) ( $ref['estimate_number'] ?? '' ) ? $ref : array( 'estimate_number' => $est );
		return array_merge( ZPREP_Match::doc_for( $ref, $side, $ix ), array( 'ref' => $ref ) );
	}

	/**
	 * What the bill asks of this job's rows, or null when code settles nothing. Only for a job that is surely this one: its own
	 * measurements name the estimate, no person's note is on the lead, and what is kept under that number is not another
	 * lead's. For everyone, whatever the hiding switch says.
	 *
	 * @return array{plan:array,add:array,sheet:int,total:int,measured:array,paper:string,invoiced:bool}|null
	 */
	private static function settled( array $ctx ): ?array {
		if ( $ctx['batch'] || 'assignee' === ZPREP_Dashboard::queue_mode( (int) get_current_user_id() ) ) {
			return null;
		}
		try {
			$side = ZPREP_Match::lead_side( $ctx['notes'] );
			if ( ! $side['has_block'] || '' === $side['est'] || $side['people'] > 0 ) {
				return null;
			}
			list( , $row ) = self::kept_for( $ctx, $side['est'] );
			if ( $row && (int) $row['lead_id'] > 0 && $ctx['lead_id'] > 0 && (int) $row['lead_id'] !== $ctx['lead_id'] ) {
				return null;
			}
			$doc = self::kept_doc( $row, ZPREP_Match::PLAN_S );
			if ( ! $doc ) {
				list( $ix, $answered ) = self::lists();
				if ( ! $answered ) {
					return null;
				}
				$doc = self::doc_now( $row, $side, $side['est'], $ix );
			}
			if ( empty( $doc['read'] ) ) {
				return null;
			}
			$c = ZPREP_Match::compare( ZPREP_Match::doc_seen( $doc, $row, time() ), $side, true );
			// A count is brought to the bill's only where the whole check then comes out matched; what is billed with no size is
			// covered also on a job that waits.
			$plan = ZPREP_Match::MATCHED === $c['answer'] && 'bill' === $c['took'] ? $c['plan'] : array();
			if ( ( ! $plan && ! $c['add'] && $c['sheet'] <= 0 ) || $c['base'] < 0 ) {
				return null;
			}
			return array( 'plan' => $plan, 'add' => $c['add'], 'sheet' => $c['sheet'], 'total' => $c['base'], 'measured' => $side['tally']['types'], 'paper' => $c['paper'], 'invoiced' => ! empty( $doc['inv'] ) );
		} catch ( \Throwable $e ) {
			self::log( 'settling the billed counts stopped', $e );
			return null;
		}
	}

	/**
	 * Carry settled() into the rows a reading gave. Only when they are then the job the check knows: a reader that made an
	 * extra row, split one or already read a kind that would be added leaves them exactly as read, and nothing is said.
	 *
	 * @return array{0:array,1:string} the rows, and what code did, for the office.
	 */
	private static function follow( ?array $want, array $rows ): array {
		if ( ! $want ) {
			return array( $rows, '' );
		}
		$new = $rows;
		if ( $want['plan'] ) {
			list( $new, $n ) = ZPREP_Match::follow_rows( $rows, $want['plan'], $want['paper'], $want['measured'] );
			if ( $n <= 0 ) {
				return array( $rows, '' );
			}
		}
		if ( ZPREP_Match::rows_total( $new ) !== $want['total'] ) {
			return array( $rows, '' );
		}
		foreach ( $want['add'] ? $new : array() as $m ) {
			if ( is_array( $m ) && isset( $want['add'][ ZPREP_Match::row_kind( $m ) ] ) ) {
				return array( $rows, '' );
			}
		}
		$extra = ZPREP_Match::cover_rows( $want['add'], $want['sheet'], ZPREP_Match::main_color( $new ), $want['invoiced'], $want['paper'] );
		$said  = array();
		if ( $want['plan'] ) {
			/* translators: %s: "invoice #1001" or "estimate #1001". */
			$said[] = sprintf( __( 'Quantities as billed on %s.', 'zorderz' ), $want['paper'] );
		}
		foreach ( $extra as $x ) {
			$said[] = $x['adjustment'];
		}
		return array( array_merge( array_values( $new ), $extra ), implode( ' ', $said ) );
	}

	/* ------------------------------------------------------------------ the gate */

	/** End the request here when stopped() says so. */
	private static function gate( array $ctx, ?array $rows ): void {
		if ( self::stopped( $ctx, $rows ) ) {
			wp_send_json_error( array( 'message' => self::waiting_message(), 'with_office' => true ) );
		}
	}

	/**
	 * Is this person stopped at this job? Asked before its notes are read ($rows null), and again with the rows they gave.
	 *
	 * Somebody held to the check is stopped at a job that is not matched or released, and at anything that cannot be told to be
	 * one job with a known record. Nobody else is ever stopped: for them this only keeps what was read, so that the queue's
	 * next check can hold it to the bill.
	 */
	private static function stopped( array $ctx, ?array $rows ): bool {
		if ( 'assignee' === ZPREP_Dashboard::queue_mode( (int) get_current_user_id() ) ) {
			return false;
		}
		$strict = self::strict();
		try {
			if ( $ctx['batch'] ) {
				return $strict;
			}
			$side = ZPREP_Match::lead_side( $ctx['notes'] );
			// Held to the check: the job is the one its own measurements name. A number from the browser is never the job's.
			if ( $strict && ( '' === $side['est'] || $ctx['lead_id'] <= 0 ) ) {
				return true;
			}
			list( $key, $row, $est ) = self::kept_for( $ctx, $side['est'] );
			if ( '' === $key ) {
				return $strict;
			}
			if ( self::office() ) {
				self::remember_lead( array( $ctx['origin'], $ctx['card'], $est ), $ctx['lead_id'] );
			}
			$now      = time();
			$answered = true;
			$fresh    = false;
			// Held to the check: what the queue read a moment ago, else both lists now. Anyone else: whatever the queue last kept,
			// and no call (a check that stops nobody does not make them wait).
			$doc = self::kept_doc( $row, $strict ? ZPREP_Match::FRESH_S : 0 );
			if ( ! $doc ) {
				if ( ! $strict ) {
					return false;
				}
				list( $ix, $answered ) = self::lists();
				$answered              = $answered && ZPREP_Kinds::known();
				$fresh                 = $answered;
				$doc                   = self::doc_now( $row, $side, $est, $ix );
			}
			$c = ZPREP_Match::check_one( $doc, $side, $answered, $row, $key, $est, $ctx['lead_id'], $now );
			if ( $strict ) {
				ZPREP_Match_Store::keep( $c, $row, $doc, $now, $fresh );
				$row = $row ?? ( ZPREP_Match_Store::rows_for( array( $key ) )[ $key ] ?? null );
			}
			if ( null !== $rows ) {
				$total = ZPREP_Match::rows_total( $rows );
				if ( $strict && $c['kept'] ) {
					// The billing system does not answer and a recent answer stands: the rows are held to what it last said.
					$was  = $row ? json_decode( (string) $row['bill_json'], true ) : null;
					$bill = is_array( $was ) ? ( $was['inv'] ?? $was['est'] ?? null ) : null;
					if ( ! is_array( $bill ) || ! in_array( $total, array( (int) $bill['total'], (int) $side['tally']['total'] ), true ) ) {
						return true;
					}
				}
				if ( ! $c['kept'] && $row ) {
					ZPREP_Match_Store::keep_rows( $key, $c['fp'], $total );
					if ( $strict ) {
						$row = ZPREP_Match_Store::rows_for( array( $key ) )[ $key ] ?? null;
						$c   = ZPREP_Match::check_one( $doc, $side, $answered, $row, $key, $est, $ctx['lead_id'], $now );
						ZPREP_Match_Store::keep( $c, $row, $doc, $now, false );
					}
				}
			}
			return $strict && ! $c['ok'];
		} catch ( \Throwable $e ) {
			self::log( 'the job check stopped at a job', $e );
			return $strict;
		}
	}

	/** What the reader held back from the Ai is kept for the office, whoever opened the job. Taken away only by a manager's own reading. */
	private static function keep_notice( array $ctx, bool $office ): void {
		$reader = self::$reader;
		if ( null === $reader && class_exists( 'ZPREP_AI' ) && method_exists( 'ZPREP_AI', 'summary' ) && method_exists( 'ZPREP_AI', 'last' ) ) {
			$reader = static function (): array { return array( ZPREP_AI::summary(), ZPREP_AI::last() ); };
		}
		if ( $ctx['batch'] || ! empty( $ctx['typed'] ) || ! is_callable( $reader ) ) { // typed sizes were read by nobody
			return;
		}
		try {
			list( $said, $last ) = array_map( static function ( $v ) { return (array) $v; }, call_user_func( $reader ) );
			ZPREP_Match_Notices::put( $ctx['lead_id'], array( $ctx['card'], $ctx['origin'] ), $said, time(), $office && '' !== (string) ( $said['via'] ?? '' ) && ! empty( $last['coded'] ) );
		} catch ( \Throwable $e ) {
			self::log( 'a reader\'s notice was not kept', $e );
		}
	}

	/* ================================================================
	 * THE PRESSES
	 * ================================================================ */

	private static function posted( string $key, string $pattern, int $max ): string {
		$v = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- private reader, called only after ZPREP_Dashboard::manager_guard() checked the nonce.
		return substr( (string) preg_replace( $pattern, '', $v ), 0, $max );
	}

	/** A manager releases a job to the shop as it stands, or takes that back. */
	public static function ajax_release(): void {
		ZPREP_Dashboard::manager_guard();
		$key  = self::posted( 'key', '/[^A-Za-z0-9:\-]/', 80 );
		$fp   = self::posted( 'release_fp', '/[^a-f0-9]/', 40 );
		$undo = '1' === self::posted( 'undo', '/[^01]/', 1 );
		if ( ! ZPREP_Match::on() || '' === $key || ( ! $undo && 40 !== strlen( $fp ) ) ) {
			wp_send_json_error( array( 'message' => __( 'That did not work. Load the list again.', 'zorderz' ) ) );
		}
		$why = ZPREP_Match_Store::release( $key, $fp, (int) get_current_user_id(), time(), $undo );
		if ( 'moved' === $why ) {
			wp_send_json_error( array( 'message' => __( 'This job changed since the list was loaded. Look at it again before releasing it.', 'zorderz' ), 'reload' => true ) );
		}
		if ( '' !== $why ) {
			wp_send_json_error( array( 'message' => __( 'That did not work. Load the list again.', 'zorderz' ), 'reload' => true ) );
		}
		wp_send_json_success( array( 'released' => ! $undo ) );
	}

	/** An administrator keeps waiting jobs from the shop, or shows them again. */
	public static function ajax_hide(): void {
		ZPREP_Dashboard::manager_guard();
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Admin only.', 'zorderz' ) ), 403 );
		}
		if ( ! ZPREP_Match::on() ) {
			wp_send_json_error( array( 'message' => __( 'Switch the job check on first, in Prep settings.', 'zorderz' ) ) );
		}
		$on = '1' === self::posted( 'on', '/[^01]/', 1 );
		update_option( ZPREP_Match::OPT, array_merge( ZPREP_Match::settings(), array( 'hide' => $on ) ) );
		error_log( sprintf( '[Zorderz Prep] waiting jobs %s by user %d', $on ? 'kept from the shop' : 'shown to the shop', (int) get_current_user_id() ) );
		wp_send_json_success( array( 'hide' => ZPREP_Match::hide_on() ) );
	}

	/** A manager marks a job's reader notice read. It comes back when what is held back changes. */
	public static function ajax_notice_read(): void {
		ZPREP_Dashboard::manager_guard();
		$lead = (int) self::posted( 'lead_id', '/[^0-9]/', 18 );
		$est  = self::posted( 'est', '/[^A-Za-z0-9\-]/', 40 );
		$mark = self::posted( 'mark', '/[^a-f0-9]/', 40 );
		if ( 40 !== strlen( $mark ) || ! ZPREP_Match_Notices::read( $lead, array( $est ), $mark, (int) get_current_user_id(), time() ) ) {
			wp_send_json_error( array( 'message' => __( 'This job\'s notes were read again since the list was loaded. Look at it again.', 'zorderz' ), 'reload' => true ) );
		}
		wp_send_json_success( array( 'read' => true ) );
	}
}
