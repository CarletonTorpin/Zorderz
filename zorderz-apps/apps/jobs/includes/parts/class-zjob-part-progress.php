<?php
/**
 * ZJOB_Part_Progress — the progress bar of an opened Project: Quote, Accepted, Invoiced, Ordered, Scheduled, Installed, Paid, each
 * with its day where one is known.
 *
 * A STEP A PROJECT DOES NOT HAVE IS LEFT OUT, so that nobody waits for something that will never come:
 *   Invoiced, Paid   only for somebody who may see this Project's money, and only while the billing is known
 *   Ordered          only when the Project has a material order
 *   Scheduled        only where there is a calendar
 *   Cancelled        only when the customer cancelled the agreement; Accepted stays, as they did sign
 * Where the business invoices before the work (My next's step rules, invoice), or this invoice went out before it, Invoiced stands
 * after Accepted, else after the work.
 *
 * NOTHING IS GUESSED. Installed follows the jobs, somebody's mark, or a signed receipt once no job is open; a payment alone never
 * says so. The day beside Accepted is the day this app was told; when an invoice is older than that, it was accepted by then.
 * "Now" is the first step that is not done after the last one that is; there is none once the Project was cancelled or closed out.
 *
 * decide() is pure: the facts in, the steps out.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-part-stage.php';

class ZJOB_Part_Progress {

	public static function init(): void {
		ZJOB_Project_Parts::add( 'progress', array( 'detail' => array( __CLASS__, 'detail' ) ) );
	}

	private static function step( string $key, string $label, bool $done, string $note = '', bool $part = false ): array {
		return array( 'key' => $key, 'label' => $label, 'at' => $done ? 'done' : ( $part ? 'part' : 'next' ), 'note' => $note );
	}

	/**
	 * The steps, in order: [ { key, label, at: done | part | now | next, note } ].
	 *
	 * @param array $f {
	 *   quote: { sent: bool or null, note: string }, accepted: bool, accepted_on, signed_via, signed_on: string,
	 *   called_off: bool, cancelled_on: string, closed: bool,
	 *   money: null or { invoiced, paid: bool, invoices: int, due: string (in words) or '', invoiced_on, paid_on: string,
	 *          said: what happened to the newest invoice ("opened Fri Nov 27") or '' },
	 *   invoice_first: bool, orders: { n, ordered, checked: int, on: string },
	 *   calendar: bool, visit: null or { line: string, passed: bool }, suggested: string,
	 *   jobs: { live: how many are not cancelled, done, open, begun: int }, finished: bool, marked: string, receipt: null or { proof: bool, on: string }
	 * } every day as it is said, '' for none; accepted_on and money.invoiced_on also as days in *_ymd
	 */
	public static function decide( array $f ): array {
		$q      = $f['quote'];
		$m      = $f['money'];
		$proof  = $f['receipt'] && $f['receipt']['proof'] && 0 === $f['jobs']['open'];
		$signed = '' !== $f['signed_via'] || '' !== $f['signed_on'];
		/* translators: %s: a day */
		$sign   = 'paper' === $f['signed_via'] ? ( '' !== $f['signed_on'] ? sprintf( __( 'Signed on paper %s', 'zorderz' ), $f['signed_on'] ) : __( 'Signed on paper', 'zorderz' ) )
			/* translators: %s: a day */
			: ( $signed ? ( '' !== $f['signed_on'] ? sprintf( __( 'Signed %s', 'zorderz' ), $f['signed_on'] ) : __( 'Signed', 'zorderz' ) ) : '' );

		$out = array( self::step( 'quote', __( 'Quote', 'zorderz' ), false !== $q['sent'] || $f['accepted'], $f['accepted'] && false === $q['sent'] ? $sign : $q['note'] ) );

		$note = '';
		if ( $m && '' !== $m['invoiced_on_ymd'] && ( '' === $f['accepted_on_ymd'] || $m['invoiced_on_ymd'] < $f['accepted_on_ymd'] ) ) {
			/* translators: %s: a day */
			$note = sprintf( __( 'By %s (invoiced)', 'zorderz' ), $m['invoiced_on'] );
		} elseif ( '' !== $f['accepted_on'] && ! ( 'paper' === $f['signed_via'] ) ) {
			/* translators: %s: a day */
			$note = sprintf( __( 'Recorded %s', 'zorderz' ), $f['accepted_on'] );
		} elseif ( $signed ) {
			$note = $sign;
		}
		$out[] = self::step( 'accepted', __( 'Accepted', 'zorderz' ), $f['accepted'], $f['accepted'] ? $note : '' );
		if ( $f['called_off'] ) {
			$out[] = self::step( 'cancelled', __( 'Cancelled', 'zorderz' ), true, '' !== $f['cancelled_on'] ? $f['cancelled_on'] : __( 'By the customer', 'zorderz' ) );
		}

		$bill = array();
		if ( $m ) {
			/* translators: %d: how many */
			$many = $m['invoices'] > 1 ? sprintf( _n( '%d invoice', '%d invoices', $m['invoices'], 'zorderz' ), $m['invoices'] ) : '';
			$bill = array( self::step( 'invoiced', __( 'Invoiced', 'zorderz' ), $m['invoiced'], implode( ', ', array_filter( array( $m['invoiced_on'], $many, $m['said'] ?? '' ), 'strlen' ) ) ) );
		}
		$early = $f['invoice_first'] || ( $m && $m['invoiced'] && ! $f['finished'] ); // one that went out before the work stands where it happened
		$out   = $early ? array_merge( $out, $bill ) : $out;

		$o = $f['orders'];
		if ( $o['n'] > 0 ) {
			$all   = $o['ordered'] === $o['n'];
			/* translators: 1: orders placed, 2: all orders */
			$some  = $o['ordered'] > 0 ? sprintf( __( '%1$d of %2$d ordered', 'zorderz' ), $o['ordered'], $o['n'] ) : ( $o['checked'] > 0 ? __( 'Checked, not ordered', 'zorderz' ) : __( 'Being checked', 'zorderz' ) );
			$out[] = self::step( 'ordered', __( 'Ordered', 'zorderz' ), $all, $all ? $o['on'] : $some, $o['ordered'] > 0 );
		}
		if ( $f['calendar'] ) {
			$out[] = self::step( 'scheduled', __( 'Scheduled', 'zorderz' ), null !== $f['visit'] || $f['finished'], $f['visit'] ? $f['visit']['line'] : ( $f['finished'] ? '' : $f['suggested'] ), '' !== $f['suggested'] );
		}

		$j = $f['jobs'];
		if ( '' !== $f['marked'] ) {
			$note = $f['marked'];
		} elseif ( $proof ) {
			/* translators: %s: a day */
			$note = '' !== $f['receipt']['on'] ? sprintf( __( 'Receipt %s', 'zorderz' ), $f['receipt']['on'] ) : __( 'Receipt', 'zorderz' );
		} elseif ( $f['finished'] ) {
			$note = $f['finished_on'];
		} elseif ( $f['receipt'] ) {
			$note = $f['receipt']['proof'] ? __( 'Receipt; work still open', 'zorderz' ) : __( 'Receipt not signed yet', 'zorderz' );
		} elseif ( $j['done'] > 0 ) {
			/* translators: 1: jobs done, 2: all jobs */
			$note = sprintf( __( '%1$d of %2$d done', 'zorderz' ), $j['done'], $j['live'] );
		} else {
			/* translators: %s: a day and time */
			$note = $f['visit'] && $f['visit']['passed'] ? sprintf( __( 'Visit was %s', 'zorderz' ), $f['visit']['line'] ) : '';
		}
		$out[] = self::step( 'installed', ZJOB_Stage_Rules::finished_word(), $f['finished'], $note, $j['done'] > 0 || $j['begun'] > 0 || (bool) $f['receipt'] || ( $f['visit'] && $f['visit']['passed'] ) );
		$out   = $early ? $out : array_merge( $out, $bill );
		if ( $m ) {
			/* translators: %s: an amount of money */
			$out[] = self::step( 'paid', __( 'Paid', 'zorderz' ), $m['paid'], $m['paid'] ? $m['paid_on'] : ( '' !== $m['due'] ? sprintf( __( '%s still due', 'zorderz' ), $m['due'] ) : '' ) );
		}

		$last = -1;
		foreach ( $out as $i => $s ) {
			$last = 'done' === $s['at'] ? $i : $last;
		}
		if ( ! $f['called_off'] && ! $f['closed'] && isset( $out[ $last + 1 ] ) && 'next' === $out[ $last + 1 ]['at'] ) {
			$out[ $last + 1 ]['at'] = 'now';
		}
		return $out;
	}

	/* ── the facts ───────────────────────────────────────────────────────────────────────────────────────── */

	/** What the quote's step says: { sent: true | false (it is still ours) | null (not known), note }. */
	private static function quote_said( array $rows ): array {
		$sent = null;
		$at   = 0;
		$said = '';
		foreach ( $rows as $r ) {
			$at     = max( $at, ZJOB_Part_Stage::ts( $r['sent_at'] ?? '' ) );
			$signal = class_exists( 'ZEST_FreshBooks' ) && method_exists( 'ZEST_FreshBooks', 'follow_signal' ) ? ZEST_FreshBooks::follow_signal( (int) ( $r['billing_status'] ?? 0 ) ) : '';
			$said   = 'replied' === $signal || ( 'viewed' === $signal && 'replied' !== $said ) ? $signal : $said;
			if ( '' !== (string) ( $r['sent_at'] ?? '' ) || 'sent' === (string) ( $r['status'] ?? '' ) || ! in_array( $signal, array( '', 'draft' ), true ) ) {
				$sent = true;
			} elseif ( null === $sent && in_array( (string) ( $r['status'] ?? '' ), array( 'created', 'stub', 'open', 'updated' ), true ) ) {
				$sent = false;
			}
		}
		$day = ZJOB_Part_Stage::day_said( ZJOB_Part_Stage::day_of( $at ) );
		if ( 'replied' === $said ) {
			$note = __( 'The customer replied', 'zorderz' );
		} elseif ( 'viewed' === $said ) {
			$note = __( 'Opened by the customer', 'zorderz' );
		} elseif ( $sent ) {
			/* translators: %s: a day */
			$note = '' !== $day ? sprintf( __( 'Sent %s', 'zorderz' ), $day ) : __( 'Sent', 'zorderz' );
		} else {
			$note = false === $sent ? __( 'Not sent yet', 'zorderz' ) : '';
		}
		return array( 'sent' => $sent, 'note' => $note );
	}

	/** This Project's money for somebody who may see it, or null: they may not, or nothing is known. */
	private static function money( array $project, int $uid ): ?array {
		if ( ! Zjob_Project_Visibility::decide_money( $uid, $project ) ) {
			return null;
		}
		$pid = (string) $project['id'];
		$f   = Zjob_Project::billing_facts( array( $pid ) )[ $pid ] ?? null;
		if ( null === $f ) {
			$f = ZJOB_My_Next::money_for( $pid );
			if ( null === $f ) {
				return null;
			}
			$f['paid'] = $f['invoiced'] && null !== $f['due'] && $f['due'] <= 0.004;
		}
		$on  = ZJOB_Project_Marks::day( $f['invoiced_on'] ?? '' );
		$due = $f['due'] ?? null;
		return array(
			'invoiced'        => ! empty( $f['invoiced'] ),
			'invoices'        => (int) ( $f['invoices'] ?? 0 ),
			'said'            => class_exists( 'ZJOB_Part_Billing' ) && method_exists( 'ZJOB_Part_Billing', 'newest_said' ) ? ZJOB_Part_Billing::newest_said( $pid ) : '',
			'invoiced_on'     => ZJOB_Part_Stage::day_said( $on ),
			'invoiced_on_ymd' => $on,
			'paid'            => ! empty( $f['paid'] ),
			'paid_on'         => ZJOB_Part_Stage::day_said( ZJOB_Project_Marks::day( $f['paid_on'] ?? '' ) ),
			'due'             => ! empty( $f['invoiced'] ) && null !== $due && (float) $due > 0.004 ? ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money' ) ? (string) ZDZ_Business_Profile::money( (float) $due ) : number_format( (float) $due, 2 ) ) : '',
		);
	}

	/** Everything decide() reads, for one person. */
	private static function facts( array $project, array $jobs, int $uid ): array {
		$pid   = (string) $project['id'];
		$row   = ZJOB_Project_Marks::row( $pid );
		$kept  = ( ZJOB_Part_Stage::rows( array( $pid ), false ) ?? array() )[ $pid ] ?? array();
		$rows  = (array) ( ( Zjob_Project::estimate_rows( array( $pid ) ) ?? array() )[ $pid ] ?? array() );
		$count = static function ( array $of ) use ( $jobs ): int {
			return count( array_filter( $jobs, static function ( $j ) use ( $of ) {
				return in_array( (string) ( $j['status'] ?? '' ), $of, true );
			} ) );
		};
		$times    = array_filter( array_map( static function ( $r ) {
			return ZJOB_Part_Stage::ts( $r['accepted_at'] ?? '' );
		}, $rows ) );
		$accepted = $times ? ZJOB_Part_Stage::day_of( min( $times ) ) : '';
		$orders   = class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::ready() ? ZJOB_Project_Orders::for_project( $pid ) : array();
		$placed   = array_filter( $orders, static function ( $o ) {
			return ZJOB_Project_Orders::ST_ORDERED === $o['status'];
		} );
		$days     = array_map( static function ( $o ) {
			$on = ZJOB_Project_Marks::day( $o['ordered_on'] ?? '' );
			return '' !== $on ? $on : ZJOB_Part_Stage::day_of( ZJOB_Part_Stage::ts( $o['ordered_at'] ?? '' ) );
		}, $placed );
		$live     = $count( array( 'open', 'in_progress', 'pending_close', 'done' ) );
		$marked   = ZJOB_Part_Stage::day_said( $row['installed_on'] );
		$signed   = 'signed' === $row['agr_state'];
		$off      = 'cancelled' === $row['agr_state'];
		$env      = Zjob_Install_Date::for_project( $pid, $uid );
		$booked   = Zjob_Install_Date::is_scheduled( $env );
		$finished = ZJOB_My_Next::is_installed( (string) ( $project['state'] ?? '' ), $jobs, $row['installed_on'], ! empty( $kept['receipt_proof'] ) );
		$hint     = $booked || $finished || ! class_exists( 'ZJOB_Visits' ) ? null : ZJOB_Visits::suggested( $pid, $uid );
		return array(
			'quote'           => self::quote_said( $rows ),
			'accepted'        => $live > 0 || $signed || $off || in_array( Zjob_Project::quote_state( $pid ), array( 'accepted', 'invoiced' ), true ),
			'accepted_on'     => ZJOB_Part_Stage::day_said( $accepted ),
			'accepted_on_ymd' => $accepted,
			'signed_via'      => $signed || $off ? $row['agr_via'] : '',
			'signed_on'       => $signed ? ZJOB_Part_Stage::day_said( $row['agr_on'] ) : '',
			'called_off'      => $off,
			'cancelled_on'    => $off ? ZJOB_Part_Stage::day_said( $row['agr_on'] ) : '',
			'closed'          => '' !== $row['closed_reason'],
			'money'           => self::money( $project, $uid ),
			'invoice_first'   => 'accepted' === ZJOB_My_Next::step_rules()['invoice'],
			'orders'          => array(
				'n'       => count( $orders ),
				'ordered' => count( $placed ),
				'checked' => count( array_filter( $orders, static function ( $o ) {
					return ZJOB_Project_Orders::steps( $o )['checked'];
				} ) ),
				'on'      => $days ? ZJOB_Part_Stage::day_said( max( $days ) ) : '',
			),
			'calendar'        => $booked || ( class_exists( 'ZJOB_Visits' ) && ZJOB_Visits::there() ),
			'visit'           => $booked ? array(
				'line'   => ZJOB_Visits::day_time_words( (string) $env['date'], substr( (string) ( $env['time'] ?? '' ), 0, 5 ) ),
				'passed' => '' !== (string) $env['start_utc'] ? ZJOB_Part_Stage::ts( $env['start_utc'] ) < time() : (string) $env['date'] < (string) current_time( 'Y-m-d' ),
			) : null,
			/* translators: %s: a day */
			'suggested'       => $hint && ! $hint['passed'] ? sprintf( __( 'Suggested %s', 'zorderz' ), ZJOB_Part_Stage::day_said( $hint['date'] ) ) : '',
			'jobs'            => array( 'live' => $live, 'done' => $count( array( 'done' ) ), 'open' => $count( array( 'open', 'in_progress', 'pending_close' ) ), 'begun' => $count( array( 'in_progress', 'pending_close' ) ) ),
			'finished'        => $finished,
			'finished_on'     => ZJOB_Part_Stage::day_said( (string) ( $kept['finished_on'] ?? '' ) ),
			'marked'          => $marked,
			'receipt'         => (int) ( $kept['receipt_id'] ?? 0 ) > 0 ? array( 'proof' => ! empty( $kept['receipt_proof'] ), 'on' => ZJOB_Part_Stage::day_said( (string) $kept['receipt_on'] ) ) : null,
		);
	}

	/** What an opened Project gets: { steps, off: the line in their place when every part of it was cancelled, said: what each kind of step is for somebody who hears the page }. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $visible );
		$row = ZJOB_Project_Marks::row( (string) ( $project['id'] ?? '' ) );
		if ( 'cancelled' === (string) ( $project['state'] ?? '' ) && 'cancelled' !== $row['agr_state'] ) {
			return array( 'steps' => array(), 'off' => __( 'Called off: every part of this project was cancelled.', 'zorderz' ), 'said' => array(), 'title' => '' );
		}
		return array(
			'steps' => self::decide( self::facts( $project, $jobs, $uid ) ),
			'off'   => '',
			'title' => __( 'Where this project is', 'zorderz' ),
			'said'  => array( 'done' => __( 'done', 'zorderz' ), 'part' => __( 'partly done', 'zorderz' ), 'now' => __( 'next', 'zorderz' ), 'next' => __( 'not yet', 'zorderz' ) ),
		);
	}
}
