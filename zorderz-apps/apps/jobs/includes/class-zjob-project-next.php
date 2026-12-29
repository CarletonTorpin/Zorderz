<?php
/**
 * ZJOB_Project_Next — an opened Project's next step: the one thing it waits for now, and whose move that is.
 *
 * Nothing is stored and nothing here does anything. The step is worked out on each read from what the Project holds, and
 * a button only opens the app that owns the step, which asks again who may do it.
 *
 * THE STEP is the first of these that is open, because each one holds up what comes after it:
 *
 *   finished work that waits to be signed off                       in Jobs
 *   a quote that has not gone to the customer                       in Estimates
 *   a quote the customer has not accepted                           said; the follow-up stands below it
 *   the invoice, where the business invoices before the work        for someone who may see money (step rules, invoice)
 *   materials not ordered yet                                       the orders on the same page
 *   the work: in Jobs when it has jobs, else its visit              booked, to be moved, or to be booked
 *   finished work not invoiced, or not paid                         for someone who may see money
 *
 * The rest is offered beside it, quietly (`more`). A cancelled Project has no step, nor has one that was closed out. One whose
 * customer cancelled the agreement says that what was paid has to be refunded, and by which day, and offers nothing to order or
 * book. Finished is what ZJOB_My_Next::is_installed() says: the jobs, somebody's mark, or a signed receipt.
 *
 * TWO VISITS. Before the sale, going there is a look at the job; after it, the work itself (Zjob_Schedule_Context). Each
 * is shown and moved as itself. A visit is never offered beside a live job: that one is booked in Jobs.
 *
 * THE FOLLOW-UP LINE and its three buttons are Estimates' own (ZJOB_Project_Follow), and stand here while the quote is
 * open. No amount is part of any of this. An account in Privacy View reads the words without who goes, and has no button.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-visits.php';
require_once __DIR__ . '/parts/class-zjob-part-stage.php';
require_once __DIR__ . '/parts/class-zjob-part-agreement.php';

class ZJOB_Project_Next {

	/**
	 * What an opened Project's `next` holds for this person: { main: step or null, more: steps, follow: … or null, estimate:
	 * the one 'estimate' opens, where a step does }, each step { key, label, hint, go, appt }. `go` is what a press opens: 'jobs', 'estimate', 'orders' (on the same page),
	 * 'book' (the Schedule's sheet) or '' (nothing: it is only said). `appt` is a visit this person may move, else 0.
	 * Null when there is nothing to say.
	 *
	 * @param array $project a Project this person has already been found to be able to open (Zjob_Project::get())
	 * @param array $jobs    every job of it
	 */
	public static function for_project( array $project, array $jobs, int $uid ): ?array {
		try {
			$out  = self::decide( self::facts( $project, $jobs, $uid ) );
			$line = in_array( $out['main']['key'] ?? '', array( 'send', 'accept' ), true ) && class_exists( 'ZJOB_Project_Follow' ) ? ZJOB_Project_Follow::of_project( (string) $project['id'], $uid ) : null;
			if ( ! $out['main'] && ! $out['more'] && ! $line ) {
				return null;
			}
			// The estimate a press on "Open Estimates" opens; only named where that button is there.
			$est = in_array( 'estimate', array_merge( array( $out['main']['go'] ?? '' ), array_column( $out['more'], 'go' ) ), true ) ? self::estimate_to_open( (string) $project['id'], $uid ) : 0;
			return $out + array( 'follow' => $line ) + ( $est > 0 ? array( 'estimate' => $est ) : array() );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a Project\'s next step could not be worked out (' . get_class( $e ) . ').' );
			return null; // the Project opens without it
		}
	}

	/**
	 * The step and what stands beside it, from the facts alone. PURE apart from the translations.
	 *
	 * @param array $f {
	 *   cancelled (or closed out), called_off (the customer cancelled the agreement), finished: bool; refund: what to do then; quote: '' | 'quoted' | 'accepted' | 'invoiced';
	 *   sent: bool or null (not known); jobs: { live, unscheduled: int, sign_off: bool }; orders: { n, ordered: int, needed: bool, held: string };
	 *   invoice_first: bool; invoiced: bool or null, due: bool (null: this person sees no money, or nobody knows);
	 *   install, visit: { line, passed: bool, move: appointment id or 0 } or null; suggested: string;
	 *   may: { jobs, estimate, orders, book: bool }; words: { install, visit, book_install, book_visit: string }
	 * }
	 * @return array{main:?array,more:array}
	 */
	public static function decide( array $f ): array {
		$may    = $f['may'];
		$live   = $f['jobs']['live'] > 0;
		$quoted = 'quoted' === $f['quote'] && ! $live && ! $f['finished'];
		$open   = ! $f['cancelled'] && ! $f['called_off'] && ! $f['finished'];
		$book   = $open && ! $live && $may['book'];
		$o      = $f['orders'];
		$main   = null;

		if ( $f['cancelled'] ) {
			$main = null;
		} elseif ( $f['jobs']['sign_off'] ) {
			$main = self::jobs( 'sign_off', __( 'Sign off the finished work', 'zorderz' ), $may );
		} elseif ( $f['called_off'] ) {
			$main = self::step( 'called_off', $f['refund'] ?? __( 'The customer cancelled the agreement', 'zorderz' ), __( 'the customer cancelled, so nothing to order or book', 'zorderz' ) );
		} elseif ( $quoted && false === $f['sent'] ) {
			$main = self::step( 'send', __( 'Send the estimate', 'zorderz' ), $may['estimate'] ? __( 'in Estimates', 'zorderz' ) : '', $may['estimate'] ? 'estimate' : '' );
		} elseif ( $quoted ) {
			$main = self::step( 'accept', __( 'Waiting for the customer to accept', 'zorderz' ) );
		} elseif ( $open && $f['invoice_first'] && false === $f['invoiced'] ) {
			$main = self::step( 'invoice', __( 'Send the invoice', 'zorderz' ), $o['n'] > $o['ordered'] || $o['needed'] ? __( 'before the materials are ordered', 'zorderz' ) : '' );
		} elseif ( $open && ( $o['n'] > $o['ordered'] || ( 0 === $o['n'] && $o['needed'] ) ) ) {
			$main = self::step(
				'orders',
				'' !== $o['held'] ? $o['held'] : __( 'Order the materials', 'zorderz' ),
				/* translators: 1: orders not placed, 2: all orders. */
				$o['n'] > 0 ? sprintf( __( '%1$d of %2$d orders not placed yet', 'zorderz' ), $o['n'] - $o['ordered'], $o['n'] ) : __( 'no material order yet', 'zorderz' ),
				$may['orders'] ? 'orders' : ''
			);
		} elseif ( $open && $live && ! empty( $f['book_live'] ) ) {
			// A Privacy View account's test: it holds no list of jobs, so its visit is booked from here.
			$main = $f['install'] ? self::visit( $f['install'], $f['words']['install'] ) : self::step( 'book', $f['words']['book_install'], __( 'pick who goes, the day and the times', 'zorderz' ), 'book' );
		} elseif ( $open && $live ) {
			$main = self::jobs( 'work', $f['jobs']['unscheduled'] > 0 ? __( 'Schedule the work', 'zorderz' ) : __( 'Finish the work', 'zorderz' ), $may );
		} elseif ( $open && $f['install'] ) {
			$main = self::visit( $f['install'], $f['words']['install'] );
		} elseif ( $open && in_array( $f['quote'], array( 'accepted', 'invoiced' ), true ) ) {
			$main = $may['book']
				? self::step( 'book', $f['words']['book_install'], '' !== $f['suggested'] ? $f['suggested'] : __( 'pick who goes, the day and the times', 'zorderz' ), 'book' )
				: self::step( 'book', __( 'Not on the calendar yet', 'zorderz' ), $f['suggested'] );
		} elseif ( $f['finished'] && false === $f['invoiced'] ) {
			$main = self::step( 'invoice', __( 'Send the invoice', 'zorderz' ), __( 'the work is finished', 'zorderz' ) );
		} elseif ( $f['finished'] && true === $f['invoiced'] && $f['due'] ) {
			$main = self::step( 'pay', __( 'Waiting for payment', 'zorderz' ) );
		}

		$key  = $main['key'] ?? '';
		$go   = $main['go'] ?? '';
		$more = array();
		if ( '' !== $f['quote'] && $may['estimate'] && 'estimate' !== $go ) {
			$more[] = self::step( 'estimate', __( 'Open Estimates', 'zorderz' ), '', 'estimate' );
		}
		if ( ( $live || $f['finished'] ) && $may['jobs'] && 'jobs' !== $go ) {
			$more[] = self::step( 'jobs', __( 'Open Jobs', 'zorderz' ), '', 'jobs' );
		}
		if ( $quoted && $open && $f['visit'] ) {
			$more[] = self::visit( $f['visit'], $f['words']['visit'] );
		} elseif ( $quoted && $book ) {
			$more[] = self::step( 'book', $f['words']['book_visit'], '', 'book' );
		} elseif ( $open && ! $quoted && ! $live && $f['install'] && 'visit' !== $key ) {
			$more[] = self::visit( $f['install'], $f['words']['install'] );
		} elseif ( $book && ! $f['install'] && 'book' !== $key ) {
			$more[] = self::step( 'book', $f['words']['book_install'], $f['suggested'], 'book' );
		}
		return array( 'main' => $main, 'more' => $more );
	}

	private static function step( string $key, string $label, string $hint = '', string $go = '', int $appt = 0 ): array {
		return compact( 'key', 'label', 'hint', 'go', 'appt' );
	}

	private static function jobs( string $key, string $label, array $may ): array {
		return self::step( $key, $label, __( 'in Jobs', 'zorderz' ), $may['jobs'] ? 'jobs' : '' );
	}

	/** A visit that is on the calendar, by the business's word for it. */
	private static function visit( array $v, string $word ): array {
		/* translators: %s: the business's word for the visit, such as "Install" */
		return self::step( 'visit', $v['passed'] ? sprintf( __( '%s: the day has passed', 'zorderz' ), $word ) : sprintf( __( '%s booked', 'zorderz' ), $word ), $v['line'], '', $v['move'] );
	}

	/* ── the facts ──────────────────────────────────────────────────────────────────────────────────────── */

	private static function facts( array $project, array $jobs, int $uid ): array {
		$pid   = (string) $project['id'];
		$state = (string) ( $project['state'] ?? '' );
		$pv    = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		$books = $pv && self::may_book_test( $uid, $pid );
		$live  = array_filter( $jobs, static function ( $j ) {
			return in_array( (string) ( $j['status'] ?? '' ), ZJOB_My_Next::LIVE, true );
		} );
		$rules  = ZJOB_My_Next::step_rules();
		$orders = class_exists( 'ZJOB_Project_Orders' ) ? ZJOB_Project_Orders::for_project( $pid ) : array();
		$gate   = class_exists( 'ZJOB_Order_Gate' ) ? ZJOB_Order_Gate::view( $project, $jobs ) : null;
		$money  = ! $pv && Zjob_Project_Visibility::decide_money( $uid, $project ) ? ZJOB_My_Next::money_for( $pid ) : null;
		$quote  = Zjob_Project::quote_state( $pid );
		$mark   = ZJOB_Project_Marks::row( $pid );
		$kept   = ( ZJOB_Part_Stage::rows( array( $pid ), false ) ?? array() )[ $pid ] ?? array();
		$f      = array(
			'cancelled'     => 'cancelled' === $state || '' !== $mark['closed_reason'],
			'called_off'    => ! empty( $gate['cancelled'] ),
			'refund'        => ZJOB_Part_Agreement::refund_words( (string) ( $gate['refund_by'] ?? '' ) ),
			'finished'      => ZJOB_My_Next::is_installed( $state, $jobs, $mark['installed_on'], ! empty( $kept['receipt_proof'] ) ),
			'quote'         => $quote,
			'sent'          => 'quoted' === $quote ? self::sent( $pid ) : true,
			'jobs'          => array(
				'live'        => count( $live ),
				'unscheduled' => count( array_filter( $live, static function ( $j ) {
					return (int) ( $j['scheduled_appt_id'] ?? 0 ) <= 0 && '' === (string) ( $j['scheduled_start_utc'] ?? '' );
				} ) ),
				'sign_off'    => in_array( 'pending_close', array_column( $live, 'status' ), true ),
			),
			'orders'        => array(
				'n'       => count( $orders ),
				'ordered' => count( array_filter( $orders, static function ( $o ) {
					return ZJOB_Project_Orders::ST_ORDERED === $o['status'];
				} ) ),
				'needed'  => ZJOB_My_Next::kinds_need_order( ZJOB_My_Next::kinds_for( $kept, $jobs ), $rules['order'] ),
				'held'    => $gate && empty( $gate['ok_to_order'] ) ? (string) $gate['short'] : '',
			),
			'invoice_first' => 'accepted' === $rules['invoice'],
			'invoiced'      => null === $money ? null : 'invoiced' === $quote || $money['invoiced'],
			'due'           => (float) ( $money['due'] ?? 0 ) > 0.004,
			'may'           => array(
				'jobs'     => ! $pv && self::has_app( $uid, ZJOB_APP_ID ),
				'estimate' => ! $pv && '' !== $quote && self::estimate_to_open( $pid, $uid ) > 0,
				'orders'   => ! $pv,
				'book'     => $pv ? $books : self::may_book( $uid, $project ),
			),
			'book_live'     => $books,
			'words'         => array( 'install' => ZJOB_Visits::work_word(), 'visit' => __( 'Visit', 'zorderz' ), 'book_install' => '', 'book_visit' => '' ),
			'suggested'     => '',
		);
		if ( class_exists( 'ZSCH_Visits' ) ) { // the business's own words for its two kinds of visit
			$f['words'] = array( 'install' => ZSCH_Visits::label( 'install' ), 'visit' => ZSCH_Visits::label( 'visit' ), 'book_install' => ZSCH_Visits::book_label( 'install' ), 'book_visit' => ZSCH_Visits::book_label( 'visit' ) );
		}
		$f['install'] = self::on_calendar( $pid, 'install', $uid, $pv, $books );
		$f['visit']   = self::on_calendar( $pid, 'visit', $uid, $pv, $books );
		if ( ! $pv && ! $f['install'] && ! $f['finished'] && 'quoted' !== $quote ) {
			$s = ZJOB_Visits::suggested( $pid, $uid );
			/* translators: 1: a day, 2: a document, such as "estimate 1001" */
			$f['suggested'] = $s && ! $s['passed'] ? sprintf( __( 'suggested %1$s, from %2$s', 'zorderz' ), ZJOB_Visits::day_words( $s['date'] ), $s['basis'] ) : '';
		}
		return $f;
	}

	/**
	 * May an account in Privacy View book and move a visit from this Project? Only a test Project of its own, its own or one an
	 * administrator marked for it, and only while an administrator lets it book in the Schedule.
	 */
	private static function may_book_test( int $uid, string $pid ): bool {
		return class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::is_for( $pid, $uid )
			&& is_callable( array( 'ZSCH_Privacy_View', 'may' ) ) && ZSCH_Privacy_View::may( 'zsch_pv_book' )
			&& ( 0 === ZJOB_Project_PV_Test::tested_own( $pid ) || ZJOB_Project_PV_Test::calendar_open( $uid, $pid ) );
	}

	/** Every fixed line decide() writes, for the platform's list of an app's own phrases (a Privacy View account). @return string[] */
	public static function phrases(): array {
		$out = array( __( 'Sign off the finished work', 'zorderz' ), ZJOB_Part_Agreement::refund_words( '' ), __( 'the customer cancelled, so nothing to order or book', 'zorderz' ), __( 'Send the estimate', 'zorderz' ),
			__( 'Waiting for the customer to accept', 'zorderz' ), __( 'Send the invoice', 'zorderz' ), __( 'before the materials are ordered', 'zorderz' ), __( 'Order the materials', 'zorderz' ),
			__( 'no material order yet', 'zorderz' ), __( 'Schedule the work', 'zorderz' ), __( 'Finish the work', 'zorderz' ), __( 'pick who goes, the day and the times', 'zorderz' ),
			__( 'Not on the calendar yet', 'zorderz' ), __( 'the work is finished', 'zorderz' ), __( 'Waiting for payment', 'zorderz' ), __( 'in Jobs', 'zorderz' ) );
		foreach ( class_exists( 'ZSCH_Visits' ) ? array( 'install', 'visit' ) : array() as $kind ) {
			$word = (string) ZSCH_Visits::label( $kind );
			/* translators: %s: the business's word for the visit, such as "Install" */
			array_push( $out, (string) ZSCH_Visits::book_label( $kind ), sprintf( __( '%s booked', 'zorderz' ), $word ) );
		}
		return $out;
	}

	/** A Project's visit of one kind as the page says it, or null. One the calendar could not be asked about is still said. */
	private static function on_calendar( string $pid, string $kind, int $uid, bool $pv, bool $books = false ): ?array {
		$id = ZJOB_Visits::live_id( $pid, $kind );
		if ( $id <= 0 ) {
			return null;
		}
		$row = ZJOB_Visits::of( $pid, $kind );
		$end = $row ? ( '' !== $row['end_utc'] ? $row['end_utc'] : $row['start_utc'] ) : '';
		$raw = ( ! $pv || $books ) && class_exists( 'ZSCH_Booking' ) && self::has_app( $uid, 'scheduler' ) ? ZSCH_Appointments::get_raw( $id ) : null;
		return array(
			'line'   => ! $row ? '' : ( $pv ? ZJOB_Visits::when_words( $row['start_utc'], $row['end_utc'] ) : ZJOB_Visits::line( $row ) ),
			'passed' => '' !== $end && $end < gmdate( 'Y-m-d H:i:s', ZJOB_Visits::now() ),
			'move'   => is_array( $raw ) && ZSCH_Booking::may_move( $uid, $raw ) ? $id : 0,
		);
	}

	/**
	 * Has the quote gone to the customer? True when any estimate of the Project has, false when none has, null when it is
	 * not known (it could not be read, or it was made elsewhere).
	 */
	private static function sent( string $pid ): ?bool {
		$rows = self::estimate_rows( $pid );
		if ( ! $rows ) {
			return null;
		}
		$ours = true;
		foreach ( $rows as $r ) {
			$signal = class_exists( 'ZEST_FreshBooks' ) && method_exists( 'ZEST_FreshBooks', 'follow_signal' ) ? ZEST_FreshBooks::follow_signal( (int) ( $r['billing_status'] ?? 0 ) ) : '';
			if ( '' !== (string) ( $r['sent_at'] ?? '' ) || 'sent' === (string) $r['status'] || ! in_array( $signal, array( '', 'draft' ), true ) ) {
				return true;
			}
			$ours = $ours && in_array( (string) $r['status'], array( 'created', 'stub', 'open', 'updated' ), true );
		}
		return $ours ? false : null;
	}

	/** The rows of the Project's estimates; empty when there are none or they could not be read. */
	private static function estimate_rows( string $pid ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', Zdz_Flow_Refs::ids( $pid, 'estimate', 'document' ) ) ) );
		if ( ! $ids || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
		$rows = $wpdb->get_results( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', $ids ) . ')', ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	private static function has_app( int $uid, string $app ): bool {
		return class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) && ZDZ_Plugin_API::user_can_access_app( $uid, $app );
	}

	/** The Project's estimate that Estimates would open to this person, the newest of them; 0 for none. */
	private static function estimate_to_open( string $pid, int $uid ): int {
		if ( ! self::has_app( $uid, 'estimate-creator' ) || ! class_exists( 'ZEST_Access' ) || ! method_exists( 'ZEST_Access', 'may_open' ) ) {
			return 0;
		}
		$best = 0;
		foreach ( self::estimate_rows( $pid ) as $r ) {
			if ( (int) $r['id'] > $best && ZEST_Access::may_open( $r, $uid ) ) {
				$best = (int) $r['id'];
			}
		}
		return $best;
	}

	/** May this person book for the Project: it is theirs to act on, and they hold a Schedule they may write in. */
	private static function may_book( int $uid, array $project ): bool {
		return self::has_app( $uid, 'scheduler' ) && class_exists( 'ZSCH_Booking' ) && function_exists( 'zsch_user_can_write' ) && zsch_user_can_write( $uid )
			&& Zjob_Project_Visibility::actor_may_use_project( $uid, $project );
	}
}
