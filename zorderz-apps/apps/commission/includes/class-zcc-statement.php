<?php
/**
 * ZCC_Statement: somebody's commission for any days, and that commission as a person reads it.
 *
 * A MONTH AT A TIME. Commission is worked out, paid, and locked by the calendar month: tiers begin again on the first, and a
 * locked month stands as it was paid. So whatever days are asked for, whole months are worked out (ZCC_Calc_Engine), each
 * under its own name, and the invoices that count on a day inside the days asked for are shown. A quarter is the sum of its
 * three months, and a week shows for each invoice the same amount as its month does.
 *
 * AN INVOICE COUNTS ON the day it was paid; on its own date when the billing system gives no such day (a part-paid one,
 * often). One with neither date is in the first month asked for, on its last day.
 *
 * PAID IN PARTS. When the business pays the share of an invoice that was paid, and a month was locked with a share of one,
 * what is paid later is a line in a month that is still open (ZCC_Calc_Engine::home_month()). Such an invoice may be older
 * than anything the month's own read brings, so it is read for itself.
 *
 * WHO SEES WHAT is ZCC_Visibility's to say; shape() takes the answers and never a figure away from them:
 *   costs      the costs, what is left after them, how a cost was worked out, and the shares of a shared sale
 *   pay_admin  what is locked, base pay, and total pay
 *   both       what a person has to look at (it names costs, and the invoices of others)
 * A sale with something in question is in no figure. It is listed as waiting, each reader told what is theirs to know
 * (ZCC_Held::rows()).
 *
 * It reads the billing system and writes nothing but the drafts of the ledger (through the engine).
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-period.php';

class ZCC_Statement {

	/** Which invoices to show: the first is what pay goes by. 'sent' and 'all' add what is not paid yet, which earns nothing. */
	const SHOW = [ 'paid,partial', 'paid', 'partial', 'sent', 'all' ];

	/** Up to so many invoices paid in parts are read one by one; more are read with one list. */
	const READ_SINGLY = 3;

	/** Tests: the day it is ("YYYY-MM-DD"). */
	public static $today = null;

	/** The kind of invoices asked for, as one of SHOW; '' when it is none of them. */
	public static function which( $said ): string {
		$words = is_array( $said ) ? $said : explode( ',', is_scalar( $said ) ? (string) $said : '?' );
		$words = array_values( array_filter( array_map( static function ( $w ) { return is_scalar( $w ) ? strtolower( trim( (string) $w ) ) : '?'; }, $words ), 'strlen' ) );
		sort( $words );
		$key = $words ? implode( ',', $words ) : 'paid,partial';
		$key = 'paid,partial' === $key || 'partial,paid' === $key ? 'paid,partial' : $key;
		return in_array( $key, self::SHOW, true ) ? $key : '';
	}

	/**
	 * One person's commission for some days.
	 *
	 * @param string $show One of SHOW.
	 * @return array ZCC_Calc_Engine::calculate()'s answer for the days, with
	 *   review:  invoices of these days that nobody can be named for (ZCC_Attribution::partition())
	 *   waiting: invoices that earn nothing yet, rows of { invoice_id, invoice_number, customer_name, date, total, owed, why:
	 *            'unpaid' | 'part' }
	 *   held:    sales of these days with something in question (ZCC_Calc_Engine::calculate())
	 *   held_outside: how many are in question on other days of these months, for somebody who is paid by tiers
	 *   refused: sales of these days that somebody decided to pay this person nothing on
	 *   ids:     every sale of theirs in the months worked out, on whatever day
	 *   months:  the months worked out; whole_month: the days are inside one calendar month
	 *   unread:  true when invoices paid in parts, or paid long after they were made, could not be read just now, so that a
	 *            line may be missing
	 * @throws \RuntimeException When the invoices could not be read: a figure of nothing is never made of that.
	 */
	public static function work_out( int $party_id, string $from, string $to, string $show = 'paid,partial' ): array {
		$months = ZCC_Period::months_in( $from, $to );
		$now    = ZCC_Month_Lock::now_month();
		$today  = is_string( self::$today ) ? self::$today : (string) current_time( 'Y-m-d' );
		$last   = ZCC_Period::month_end( (string) end( $months ) );
		$first  = $months[0] . '-01';
		// To the end of the last month, because tiers run through all of it; but not into days that are still to come.
		$until  = max( $to, min( $last, $today ) );

		$list = ZCC_FreshBooks::get_invoices( $first, $until );
		if ( ! $list && '' !== ZCC_FreshBooks::last_error() ) {
			throw new \RuntimeException( 'fetch_failed' );
		}
		list( $late, $late_read ) = ZCC_FreshBooks::get_paid_late( $first, $until );   // paid off long after they were made
		$list                     = array_merge( $list, $late );

		$split = ZCC_Attribution::partition( $list, $party_id );
		$by    = array_fill_keys( $months, [] );
		$day   = [];
		foreach ( $split['matched'] as $inv ) {
			$d                        = ZCC_FreshBooks::day_of( $inv, 'paid' );
			$day[ self::key( $inv ) ] = $d;
			$m                        = substr( $d, 0, 7 );
			$by[ isset( $by[ $m ] ) ? $m : $months[0] ][] = $inv;
		}

		// What was paid since on an invoice of which a month locked a share.
		list( $more, $unread ) = self::carried( $party_id, (string) end( $months ), $split['matched'] );
		foreach ( $more as $inv ) {
			$m = $inv['home_month'];
			if ( isset( $by[ $m ] ) && ! in_array( self::key( $inv ), array_map( [ __CLASS__, 'key' ], $by[ $m ] ), true ) ) {
				$by[ $m ][]                = $inv;
				$day[ self::key( $inv ) ] = ZCC_FreshBooks::day_of( $inv, 'paid' );
			}
		}

		$out = [ 'invoices' => [], 'plan' => [], 'flags' => [], 'waiting' => [], 'held' => [], 'held_outside' => 0, 'refused' => [], 'ids' => [], 'ledger_stats' => [], 'period_key' => $months[0], 'months' => $months, 'whole_month' => 1 === count( $months ), 'unread' => $unread || 'failed' === $late_read ];
		foreach ( $by as $month => $some ) {
			if ( ! $some && $month > $now && 1 < count( $months ) ) {
				continue;   // a month still to come
			}
			$calc        = ZCC_Calc_Engine::calculate( $some, $party_id, $month );
			$out['plan'] = $calc['plan'];
			$out['ids']  = array_merge( $out['ids'], array_map( 'intval', array_column( $some, 'invoice_id' ) ) );
			$hidden      = [];
			$end         = min( ZCC_Period::month_end( $month ), max( $today, $from ) );
			foreach ( $calc['invoices'] as $row ) {
				// A row whose own day is not in its month (locked by the invoice's date and paid later, or without a day at all)
				// stands at the end of it, so that the parts of a month add up to it.
				$d = $day[ self::key( $row ) ] ?? '';
				$d = substr( $d, 0, 7 ) === $month ? $d : $end;
				if ( $d >= $from && $d <= $to && self::is_shown( (string) ( $row['payment_status'] ?? '' ), $show ) ) {
					$out['invoices'][] = $row + [ 'month' => $month ];
				} else {
					$hidden[ (string) ( $row['invoice_number'] ?? '' ) ] = true;
				}
			}
			foreach ( $calc['flags'] as $f ) {
				if ( ! isset( $hidden[ (string) ( $f['invoice'] ?? '' ) ] ) && ! in_array( $f, $out['flags'], true ) ) {
					$out['flags'][] = $f;
				}
			}
			foreach ( $calc['waiting'] as $w ) {
				$out['waiting'][] = $w['invoice_id'];
			}
			foreach ( [ 'held', 'refused' ] as $what ) {
				foreach ( $calc[ $what ] as $h ) {
					$d = substr( $h['date'], 0, 7 ) === $month ? $h['date'] : $end;
					if ( $d >= $from && $d <= $to && self::is_shown( $h['payment_status'], $show ) ) {
						$out[ $what ][] = $h + [ 'month' => $month ];
					} elseif ( 'held' === $what && null !== $h['by_tiers'] ) {
						$out['held_outside']++;
					}
				}
			}
			foreach ( $calc['ledger_stats'] as $k => $n ) {
				$out['ledger_stats'][ $k ] = ( $out['ledger_stats'][ $k ] ?? 0 ) + $n;
			}
		}
		$out['waiting'] = self::waiting( $party_id, $out['waiting'], $split['matched'], ZCC_FreshBooks::get_parts_past_due( $first, $until ), $from, $to, $show );
		$out['review']  = array_values( array_intersect_key( $split['review'], array_filter( self::review_days( $list, $split['review'] ), static function ( $d ) use ( $from, $to ) {
			return '' === $d || ( $d >= $from && $d <= $to );
		} ) ) );
		if ( $unread ) {
			$out['flags'][] = [ 'description' => __( 'Paid in parts', 'zorderz' ), 'reason' => __( 'Invoices of which an earlier month locked a part could not be read just now, so what was paid on them since may be missing here. Calculate again in a minute.', 'zorderz' ), 'severity' => 'warning' ];
		}
		if ( 'failed' === $late_read ) {
			$out['flags'][] = [ 'description' => __( 'Paid very late', 'zorderz' ), 'reason' => __( 'The payments of these days could not be read just now, so an invoice that was paid long after it was made may be missing here. Calculate again in a minute.', 'zorderz' ), 'severity' => 'warning' ];
		} elseif ( 'refused' === $late_read ) {
			/* translators: %d: a number of days */
			$out['flags'][] = [ 'description' => __( 'Paid very late', 'zorderz' ), 'reason' => sprintf( __( 'The billing system does not let this site read payments, so an invoice that was paid more than %d days after it was made may be missing here. Allow it to read payments there and connect it again, or read invoices from further back: Settings, Commission, Reading invoices.', 'zorderz' ), ZCC_Coverage::lookback_days() ), 'severity' => 'info' ];
		}
		$out['flags']   = array_merge( $out['flags'], 'read' === $late_read ? [] : self::late_payments( $party_id, $split['matched'], $months, $day ) );
		$out['summary'] = self::sums( $out );
		return $out;
	}

	private static function key( array $inv ): string {
		$id = (int) ( $inv['invoice_id'] ?? 0 );
		return $id ? '#' . $id : 'n' . (string) ( $inv['invoice_number'] ?? '' );
	}

	private static function is_shown( string $status, string $show ): bool {
		return in_array( $show, [ 'paid,partial', 'all' ], true ) || $status === $show;   // 'sent': what is not paid yet earns nothing, so no row
	}

	/**
	 * Invoices of which an earlier month locked a share, and of which more was paid since, each with `home_month`, the month
	 * that line belongs to. Read from the billing system unless they are among those read already.
	 *
	 * @return array{0:array,1:bool} the invoices; true when some could not be read
	 */
	private static function carried( int $party_id, string $last_month, array $read ): array {
		$next = gmdate( 'Y-m', gmmktime( 12, 0, 0, (int) substr( $last_month, 5, 2 ) + 1, 1, (int) substr( $last_month, 0, 4 ) ) );
		$open = ZCC_Calc_Engine::$no_ledger ? [] : ZCC_Ledger::open_shares( $party_id, $next );
		if ( ! $open ) {
			return [ [], false ];
		}
		$have = [];
		foreach ( $read as $inv ) {
			$have[ (int) ( $inv['invoice_id'] ?? 0 ) ] = $inv;
		}
		$ask    = array_diff_key( $open, $have );
		$days   = array_filter( array_map( static function ( $r ) { return substr( $r['date_completed'], 0, 10 ); }, $ask ), [ 'ZCC_Period', 'is_day' ] );
		$unread = false;
		$found  = [];
		if ( count( $ask ) > self::READ_SINGLY && count( $days ) === count( $ask ) ) {
			$list   = ZCC_FreshBooks::get_sold_invoices( min( $days ), max( $days ) );
			$unread = ! $list && '' !== ZCC_FreshBooks::last_error();
			foreach ( $list as $inv ) {
				if ( isset( $ask[ (int) ( $inv['invoice_id'] ?? 0 ) ] ) ) {
					$found[] = $inv;
				}
			}
		} else {
			foreach ( array_keys( $ask ) as $id ) {
				try {
					$raw = ZCC_FreshBooks::find_invoice_by_id( $id );
				} catch ( \Throwable $e ) {
					$raw    = null;
					$unread = true;
				}
				if ( $raw ) {
					$found[] = ZCC_FreshBooks::normalize_invoice( $raw );
				}
			}
		}
		$out = [];
		foreach ( array_merge( array_values( array_intersect_key( $have, $open ) ), ZCC_Attribution::partition( $found, $party_id )['matched'] ) as $inv ) {
			$was  = $open[ (int) $inv['invoice_id'] ];
			$upto = ZCC_Calc_Engine::is_payable_status( $inv ) ? ZCC_Calc_Engine::earned_share( $inv ) : 0.0;
			if ( null !== $upto && $upto > $was['share_to'] ) {
				$out[] = [ 'home_month' => ZCC_Calc_Engine::home_month( $inv, $party_id, $was['last'] ) ] + $inv;
			}
		}
		return [ $out, $unread ];
	}

	/**
	 * Invoices that earn nothing yet: part-paid ones where the business waits for the rest, or that are past their day ($due),
	 * and, when asked for, unpaid ones.
	 */
	private static function waiting( int $party_id, array $parts, array $matched, array $due, string $from, string $to, string $show ): array {
		$out = [];
		$row = static function ( array $inv, string $why ) use ( &$out ): void {
			$out[ self::key( $inv ) ] = [
				'invoice_id'     => (int) ( $inv['invoice_id'] ?? 0 ),
				'invoice_number' => (string) ( $inv['invoice_number'] ?? '' ),
				'customer_name'  => (string) ( $inv['customer_name'] ?? '' ),
				'date'           => (string) ( $inv['date_completed'] ?? '' ),
				'total'          => (float) ( $inv['total_amount'] ?? 0 ),
				'owed'           => (float) ( $inv['outstanding'] ?? 0 ),
				'why'            => $why,
			];
		};
		$in = static function ( array $inv ) use ( $from, $to ): bool {
			$day = ZCC_FreshBooks::day_of( $inv, 'paid' );
			return '' === $day || ( $day >= $from && $day <= $to );
		};
		foreach ( $matched as $inv ) {
			if ( in_array( (int) ( $inv['invoice_id'] ?? 0 ), $parts, true ) && $in( $inv ) ) {
				$row( $inv, 'part' );
			}
		}
		foreach ( 'paid' === $show ? [] : ZCC_Attribution::partition( array_filter( $due, $in ), $party_id )['matched'] as $inv ) {
			$row( $inv, 'part' );
		}
		if ( in_array( $show, [ 'sent', 'all' ], true ) ) {
			$sold = ZCC_FreshBooks::get_sold_invoices( $from, $to );
			if ( ! $sold && '' !== ZCC_FreshBooks::last_error() ) {
				throw new \RuntimeException( 'fetch_failed' );
			}
			foreach ( ZCC_Attribution::partition( $sold, $party_id )['matched'] as $inv ) {
				if ( ! ZCC_Calc_Engine::is_payable_status( $inv ) && ! isset( $out[ self::key( $inv ) ] ) ) {
					$row( $inv, 'unpaid' );
				}
			}
		}
		return array_values( $out );
	}

	/** The day each review item counts on, in the order of the items. */
	private static function review_days( array $list, array $review ): array {
		$days = [];
		foreach ( $list as $inv ) {
			$days[ (int) ( $inv['invoice_id'] ?? 0 ) ] = ZCC_FreshBooks::day_of( $inv, 'paid' );
		}
		return array_map( static function ( $r ) use ( $days ) { return $days[ (int) $r['invoice_id'] ] ?? ''; }, $review );
	}

	/**
	 * Where the payments cannot be read (ZCC_FreshBooks::get_paid_late()): several months read together look further back for
	 * the later ones than each of them does by itself. An invoice that only
	 * the longer look-back found is not in its own month when that is asked for, and not locked with it: a person is told. Not
	 * of one that a month locked, or locked a share of: the rest of that one is found by its number (carried()).
	 */
	private static function late_payments( int $party_id, array $matched, array $months, array $day ): array {
		$back = ZCC_Coverage::lookback_days() * 86400;
		$out  = [];
		foreach ( $matched as $inv ) {
			$m      = substr( $day[ self::key( $inv ) ] ?? '', 0, 7 );
			$issued = substr( (string) ( $inv['date_completed'] ?? '' ), 0, 10 );
			if ( $m > $months[0] && '' !== $issued && $issued < gmdate( 'Y-m-d', (int) strtotime( $m . '-01 00:00:00 UTC' ) - $back ) ) {
				$out[] = [ 'invoice' => (string) ( $inv['invoice_number'] ?? '' ), 'description' => __( 'Paid very late', 'zorderz' ), 'amount' => 0, 'reason' => sprintf( /* translators: 1: a month, 2: a number of days */ __( 'It was paid in %1$s, more than %2$d days after it was made. %1$s by itself does not find it, so it is not locked with that month. Read invoices from further back: Settings, Commission, Reading invoices.', 'zorderz' ), ZCC_Month_Lock::month_name( $m ), ZCC_Coverage::lookback_days() ), 'severity' => 'warning', 'id' => (int) ( $inv['invoice_id'] ?? 0 ) ];
			}
		}
		$rows = $out && ! ZCC_Calc_Engine::$no_ledger ? ZCC_Ledger::parts_for_invoices( $party_id, array_column( $out, 'id' ) ) : [];
		$out  = array_filter( $out, static function ( $f ) use ( $rows ) { return ! in_array( 'finalized', array_column( $rows[ $f['id'] ] ?? [], 'status' ), true ); } );
		return array_values( array_map( static function ( $f ) { return array_diff_key( $f, [ 'id' => 1 ] ); }, $out ) );
	}

	/** The engine's sums over what is shown, with what is locked and what is not; base pay only for days inside one month. */
	private static function sums( array $calc ): array {
		$sum = ZCC_Calc_Engine::build_summary( $calc['invoices'], $calc['plan'] );
		$got = [ 'locked' => [ 0, 0.0 ], 'open' => [ 0, 0.0 ] ];
		foreach ( $calc['invoices'] as $inv ) {
			$k           = 'finalized' === ( $inv['ledger_status'] ?? '' ) ? 'locked' : 'open';
			$got[ $k ][0]++;
			$got[ $k ][1] += (float) ( $inv['commission_amount'] ?? 0 );
		}
		foreach ( $got as $k => $v ) {
			$sum[ $k . '_count' ]      = $v[0];
			$sum[ $k . '_commission' ] = round( $v[1], 2 );
		}
		if ( ! $calc['whole_month'] ) {
			$sum['base_pay']  = null;   // it is paid by the month: none can be said for several
			$sum['total_pay'] = null;
		}
		return $sum;
	}

	/* ==================================================================
	 * FOR THE PAGE
	 * ================================================================== */

	/**
	 * The statement as the page draws it.
	 *
	 * @param array $calc work_out()'s answer.
	 * @param array $see  { costs: bool, pay_admin: bool, items: bool (the price book's own item codes), decide: bool (may settle
	 *                    a sale in question) }
	 */
	public static function shape( array $calc, int $party_id, array $see ): array {
		$costs = ! empty( $see['costs'] );
		$payer = ! empty( $see['pay_admin'] );
		$sum   = $calc['summary'];
		$plan  = $calc['plan'];
		$out   = [
			'costs'    => $costs,
			'rate'     => 'unconfigured' === $sum['commission_rate'] ? '' : $sum['commission_rate'],
			'earns_on' => ZDZ_Compensation::base_label( (string) ( $plan['base'] ?? 'net' ) ),
			'count'    => $sum['invoice_count'],
			'sums'     => [ 'billed' => $sum['gross_billed'], 'discount' => $sum['total_discounts'], 'card_fees' => $sum['total_cc_fees'], 'commission' => $sum['total_commission'] ],
			'invoices' => [],
			'waiting'  => array_map( static function ( $w ) {
				unset( $w['invoice_id'] );
				return $w;
			}, $calc['waiting'] ),
			'held'     => ZCC_Held::rows( $calc['held'] ?? [], $see ),
			'refused'  => $payer && $costs ? [] : ZCC_Held::refused_rows( $calc['refused'] ?? [] ),   // the others read it among the remarks, with who decided
		];
		if ( ! empty( $calc['held_outside'] ) ) {
			$out['outside'] = ZCC_Held::outside_text( (int) $calc['held_outside'] );
		}
		if ( $costs ) {
			$out['sums'] += [ 'costs' => $sum['total_cogs'], 'net' => $sum['net_commissionable'] ];
		}
		if ( $payer ) {
			$out['locked'] = [ 'count' => $sum['locked_count'], 'commission' => $sum['locked_commission'] ];
			$out['open']   = [ 'count' => $sum['open_count'], 'commission' => $sum['open_commission'] ];
			if ( null !== $sum['base_pay'] && $sum['base_pay'] > 0 ) {
				$out['base_pay']  = $sum['base_pay'];
				$out['total_pay'] = $sum['total_pay'];
			}
		}
		foreach ( $calc['invoices'] as $row ) {
			$out['invoices'][] = self::row( $row, $party_id, $see );
		}
		if ( $payer && $costs ) {
			$out['flags'] = array_map( static function ( $f ) {
				return [
					'invoice'  => (string) ( $f['invoice'] ?? '' ),
					'line'     => (string) ( $f['description'] ?? '' ),
					'amount'   => abs( (float) ( $f['amount'] ?? 0 ) ) > 0.005 ? round( (float) $f['amount'], 2 ) : null,
					'reason'   => (string) ( $f['reason'] ?? '' ),
					'severity' => 'info' === ( $f['severity'] ?? '' ) ? 'info' : 'warning',
				];
			}, $calc['flags'] );
		}
		return $out;
	}

	/** What to say of days without an invoice of this person: which kind was looked for, and "yet" only while the days run. */
	public static function nothing( string $name, string $show, string $to ): string {
		$runs = $to >= ( is_string( self::$today ) ? self::$today : (string) current_time( 'Y-m-d' ) );
		switch ( $show ) {
			case 'paid':
				/* translators: %s: a person */
				return sprintf( $runs ? __( 'No paid invoices for %s yet.', 'zorderz' ) : __( 'No paid invoices for %s.', 'zorderz' ), $name );
			case 'partial':
				/* translators: %s: a person */
				return sprintf( $runs ? __( 'No partly paid invoices for %s yet.', 'zorderz' ) : __( 'No partly paid invoices for %s.', 'zorderz' ), $name );
			case 'sent':
				/* translators: %s: a person */
				return sprintf( __( 'No invoices of %s wait to be paid.', 'zorderz' ), $name );
			case 'all':
				/* translators: %s: a person */
				return sprintf( $runs ? __( 'No invoices for %s yet.', 'zorderz' ) : __( 'No invoices for %s.', 'zorderz' ), $name );
		}
		/* translators: %s: a person */
		return sprintf( $runs ? __( 'No paid or partly paid invoices for %s yet.', 'zorderz' ) : __( 'No paid or partly paid invoices for %s.', 'zorderz' ), $name );
	}

	/** One invoice of the statement: worked out now, or out of the ledger. */
	public static function row( array $inv, int $party_id, array $see ): array {
		$costs  = ! empty( $see['costs'] );
		$paid   = substr( (string) ( $inv['date_paid'] ?? '' ), 0, 10 );
		$issued = substr( (string) ( $inv['date_completed'] ?? '' ), 0, 10 );
		$out    = [
			'number'     => (string) ( $inv['invoice_number'] ?? '' ),
			'customer'   => (string) ( $inv['customer_name'] ?? '' ),
			'place'      => (string) ( $inv['location'] ?? '' ),
			'status'     => (string) ( $inv['payment_status'] ?? '' ),
			'date'       => '' !== $paid ? $paid : $issued,
			'date_is'    => '' !== $paid ? 'paid' : 'issued',
			'billed'     => round( (float) ( $inv['gross_billed'] ?? 0 ), 2 ),
			'discount'   => round( (float) ( $inv['discount_amount'] ?? 0 ), 2 ),
			'card_fee'   => round( (float) ( $inv['cc_fee'] ?? 0 ), 2 ),
			'owed'       => isset( $inv['outstanding'] ) && (float) $inv['outstanding'] > 0.005 ? round( (float) $inv['outstanding'], 2 ) : null,
			'commission' => round( (float) ( $inv['commission_amount'] ?? 0 ), 2 ),
			'part'       => self::part_text( (float) ( $inv['share_from'] ?? 0 ), (float) ( $inv['share_to'] ?? 1 ) ),
			'lines'      => array_map( static function ( $l ) use ( $costs, $see ) { return self::line( (array) $l, $costs, ! empty( $see['items'] ) ); }, array_values( (array) ( $inv['lines'] ?? [] ) ) ),
		];
		if ( ! empty( $see['pay_admin'] ) ) {
			$out['locked'] = 'finalized' === ( $inv['ledger_status'] ?? '' );
		}
		if ( $costs ) {
			$out += [ 'costs' => round( (float) ( $inv['total_cogs'] ?? 0 ), 2 ), 'net' => round( (float) ( $inv['net_commissionable'] ?? 0 ), 2 ) ];
			if ( ! empty( $inv['full'] ) ) {
				$out['full'] = [ 'billed' => $inv['full']['gross_billed'], 'costs' => $inv['full']['total_cogs'], 'net' => $inv['full']['net_commissionable'], 'commission' => $inv['full']['commission_amount'] ];
			}
			if ( ! empty( $inv['is_shared'] ) && ! empty( $inv['split']['shares'] ) ) {
				$out['shared'] = [
					'codes'  => implode( ' / ', (array) ( $inv['salesperson_codes'] ?? [] ) ),
					'rate'   => null !== $inv['split']['pool_rate'] ? ZDZ_Compensation::plan_rates( [ 'configured' => true, 'structure' => 'flat_rate', 'rate_percent' => $inv['split']['pool_rate'] ] ) : '',
					'pool'   => null !== $inv['split']['pool_rate'] || 'own' !== ( $inv['split']['policy'] ?? '' ) ? $inv['split']['pool_amount'] : null,
					'shares' => array_map( static function ( $s ) use ( $party_id ) {
						return [ 'name' => $s['display_name'], 'code' => $s['code'], 'label' => $s['share_label'], 'amount' => $s['commission_amount'], 'own' => (int) $s['party_id'] === $party_id ];
					}, $inv['split']['shares'] ),
				];
			} elseif ( ! empty( $inv['shares_lost'] ) ) {
				$out['shares_lost'] = __( 'A shared sale. When this month was locked, who had which share was not kept yet. The figures above are those of the locked month.', 'zorderz' );
			}
		}
		if ( ! empty( $inv['product_minimum']['applied'] ) ) {
			$least = $inv['product_minimum'];
			/* translators: 1: a kind of product, 2: an amount, 3: an amount */
			$out['least'] = sprintf( __( 'Least amount for "%1$s": %2$s was worked out, %3$s is paid.', 'zorderz' ), ZCC_Classifier::kind_name( (string) $least['subtype'] ), ZDZ_Business_Profile::money( (float) $least['computed'], 2 ), ZDZ_Business_Profile::money( (float) $least['floored_to'], 2 ) );
		}
		return $out;
	}

	/** One line of an invoice, with its cost when that may be seen. $items: with the price book's own code of what was used. */
	public static function line( array $l, bool $costs, bool $items ): array {
		$counts = ! empty( $l['commissionable'] ) || ! empty( $l['counts'] );
		$out    = [ 'text' => (string) ( $l['description'] ?? '' ), 'amount' => round( (float) ( $l['amount'] ?? 0 ), 2 ), 'counts' => $counts ];
		if ( $costs && ! empty( $l['commissionable'] ) ) {
			$out['cost'] = round( (float) ( $l['cogs'] ?? 0 ), 2 );
		}
		if ( $costs ) {
			$out['how'] = isset( $l['how']['steps'] ) ? array_values( array_map( 'strval', (array) $l['how']['steps'] ) ) : self::old_how( (string) ( $l['cogs_source'] ?? '' ) );
			if ( $items && ! empty( $l['material']['sku'] ) ) {
				/* translators: %s: a code of the price book */
				$out['how'][] = sprintf( __( 'Price book: %s.', 'zorderz' ), (string) $l['material']['sku'] );
			}
		}
		return $out;
	}

	/** Lines locked before the steps were kept say in one sentence where their cost came from; an item is called by its name. */
	private static function old_how( string $source ): array {
		$text = (string) preg_replace_callback( '/^COGS: ([a-z0-9_]+)/', static function ( $m ) {
			$item = zcc_item_get( $m[1] );
			return is_array( $item ) ? (string) ( $item['display_name'] ?? $item['name'] ?? $m[1] ) : $m[1];
		}, $source );
		return '' !== $text ? [ $text ] : [];
	}

	/** "The first 30% of it", for a row that is a part of an invoice; '' for a whole one. */
	private static function part_text( float $from, float $to ): string {
		if ( $from <= 0 && $to >= 1 ) {
			return '';
		}
		$pct = static function ( float $n ): string {
			return ZDZ_Compensation::plan_rates( [ 'configured' => true, 'structure' => 'flat_rate', 'rate_percent' => round( $n * 100, 2 ) ] );
		};
		if ( $from <= 0 ) {
			/* translators: %s: a percentage */
			return sprintf( __( 'Paid so far: %s of it.', 'zorderz' ), $pct( $to ) );
		}
		/* translators: 1: a percentage, 2: a percentage */
		return sprintf( __( 'What was paid since: from %1$s to %2$s of it. The rest is locked in an earlier month.', 'zorderz' ), $pct( $from ), $pct( $to ) );
	}

	/**
	 * What Commission holds of one invoice for one person, for under the invoice sheet: null when it holds nothing.
	 */
	public static function strip( int $party_id, string $number, array $see ): ?array {
		$rows = [];
		foreach ( ZCC_Ledger::entries_by_number( $party_id, $number ) as $le ) {
			$row          = self::row( [ 'lines' => json_decode( (string) ( $le['detail_json'] ?? '[]' ), true ) ?: [], 'ledger_status' => $le['status'] ] + ZCC_Split::of_row( $le ) + $le, $party_id, $see );
			$row['month'] = ZCC_Month_Lock::month_name( (string) $le['period_key'] );
			$rows[]       = array_intersect_key( $row, array_flip( [ 'month', 'billed', 'costs', 'net', 'commission', 'part', 'locked', 'shared', 'shares_lost', 'lines' ] ) );
		}
		return $rows ? [ 'rows' => $rows, 'commission' => round( array_sum( array_column( $rows, 'commission' ) ), 2 ) ] : null;
	}
}
