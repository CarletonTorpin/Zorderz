<?php
/**
 * ZCC_Sales: what was sold in some days, invoice by invoice, for the whole business. The section "What was sold" and its CSV.
 *
 * It reports; nobody is paid by it, and it changes nothing. It has pieces and money, never a cost, a rate, or a commission.
 *
 * WHICH INVOICES: the paid and the partly paid ones, on the day they were paid, on their own date when the billing system
 * gives no such day. The same as a statement has, so that the two can be laid side by side. Read live every time.
 *
 * PIECES are ZCC_Classifier::invoice_units()'s, the one rule behind every count and the pay per piece. So a line that can be
 * read two ways, or names an item at no price without a number, counts none here either; those lines are listed to look at.
 *
 * MONEY is what the lines billed, before tax, and less a discount on the whole invoice. Each line's money is under one row: the
 * item it sells; the items it lists, shared by their pieces; a fee, a tip, a refund; or a line that nothing in the catalog
 * matches. So the rows of an invoice come to its sum, to the cent.
 *
 * KIND is the item's subtype in the catalog, one column each; BRAND its attribute `brand`. The totals can be read by either.
 *
 * WHOSE SALE is ZCC_Attribution's answer, as for the commission. A sale nobody is named for is marked and counted apart.
 *
 * WHO SEES IT: whoever may see other people's commission, and administrators (ZCC_Visibility::may_see_sales()). Everybody else
 * is refused, for their own sales too: it is the business's list, not a person's.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Sales {

	const STATUSES = [ 'paid', 'partial' ];

	/** The kind of rows that are no goods: fees, discounts, places, and lines the catalog does not know. */
	const OTHER = '-other';

	/** So many lines to look at are sent; the number of all of them is said. */
	const LOOK_MAX = 200;

	/**
	 * What was sold in these days.
	 *
	 * @return array build()'s answer
	 * @throws \RuntimeException When the invoices could not be read.
	 */
	public static function report( string $from, string $to ): array {
		$list = ZCC_FreshBooks::get_invoices( $from, $to, self::STATUSES );
		if ( ! $list && '' !== ZCC_FreshBooks::last_error() ) {
			throw new \RuntimeException( 'fetch_failed' );
		}
		return self::build( $list );
	}

	/**
	 * The report over some normalised invoices.
	 *
	 * @return array {
	 *   kinds:    list of { key, label }  the columns, the one that billed most first, OTHER last
	 *   invoices: list of { number, customer, postcode, date, date_is: 'paid'|'issued', status, who, nobody: bool, pieces, sum,
	 *                       kinds: { key: [ pieces, sum ] }, rows: list of { kind, label, brand, pieces, sum } }, the newest first
	 *   by_kind, by_brand: list of { label, pieces, sum, jobs, items: list of { label, pieces, sum, jobs } }
	 *   total:    { invoices, pieces, sum }
	 *   nobody:   { invoices, sum }  the sales nobody is named for
	 *   look:     { count, lines: list of { number, text, why } }
	 * }
	 */
	public static function build( array $invoices ): array {
		$out   = [ 'kinds' => [], 'invoices' => [], 'by_kind' => [], 'by_brand' => [], 'total' => [ 'invoices' => 0, 'pieces' => 0, 'sum' => 0 ], 'nobody' => [ 'invoices' => 0, 'sum' => 0 ], 'look' => [ 'count' => 0, 'lines' => [] ] ];
		$goods = [];   // row key => { kind, label, brand }
		$sums  = [];   // row key => [ pieces, cents, invoices ]
		$jobs  = [];   // "kind:..." and "brand:..." => invoices
		ZCC_Attribution::ready( $invoices );
		foreach ( $invoices as $inv ) {
			if ( ! is_array( $inv ) ) {
				continue;
			}
			$lines = array_values( array_filter( ZCC_Goods::lines( $inv, 'pieces', ZCC_FreshBooks::day_of( $inv, 'paid' ) ), 'is_array' ) );
			$cls   = array_values( ZCC_Classifier::classify_lines( $lines ) );
			$units = ZCC_Classifier::invoice_units( $lines, static function () use ( $cls ) { return $cls; } );
			$cells = self::cells( $lines, $cls, $units['units'], (float) ( $inv['discount_amount'] ?? 0 ) );
			$row   = self::head( $inv ) + [ 'pieces' => 0, 'sum' => 0, 'kinds' => [], 'rows' => [] ];
			$in    = [];
			foreach ( $cells as $key => list( $n, $cents ) ) {
				$g                     = $goods[ $key ] = $goods[ $key ] ?? self::goods( (string) $key );
				$row['rows'][]         = $g + [ 'pieces' => $n, 'cents' => $cents ];
				$was                   = $row['kinds'][ $g['kind'] ] ?? [ 0, 0 ];
				$row['kinds'][ $g['kind'] ] = [ $was[0] + $n, $was[1] + $cents ];
				$row['pieces']        += $n;
				$row['sum']           += $cents;
				$sums[ $key ]          = [ ( $sums[ $key ][0] ?? 0 ) + $n, ( $sums[ $key ][1] ?? 0 ) + $cents, ( $sums[ $key ][2] ?? 0 ) + 1 ];
				$in[ 'kind:' . $g['kind'] ] = true;
				if ( self::OTHER !== $g['kind'] ) {
					$in[ 'brand:' . $g['brand'] ] = true;
				}
			}
			foreach ( array_keys( $in ) as $k ) {
				$jobs[ $k ] = ( $jobs[ $k ] ?? 0 ) + 1;
			}
			$out['invoices'][]       = $row;
			$out['total']['invoices']++;
			$out['total']['pieces'] += $row['pieces'];
			$out['total']['sum']    += $row['sum'];
			if ( $row['nobody'] ) {
				$out['nobody']['invoices']++;
				$out['nobody']['sum'] += $row['sum'];
			}
			foreach ( self::to_look_at( $lines, $cls, $units ) as $look ) {
				$out['look']['count']++;
				if ( count( $out['look']['lines'] ) < self::LOOK_MAX ) {
					$out['look']['lines'][] = [ 'number' => $row['number'] ] + $look;
				}
			}
		}
		usort( $out['invoices'], static function ( $a, $b ) { return strcmp( $b['date'], $a['date'] ) ?: strnatcmp( $b['number'], $a['number'] ); } );
		$out['by_kind']  = self::totals( $goods, $sums, $jobs, 'kind' );
		$out['by_brand'] = self::totals( $goods, $sums, $jobs, 'brand' );
		$out['kinds']    = array_map( static function ( $k ) { return [ 'key' => $k['key'], 'label' => $k['label'] ]; }, $out['by_kind'] );
		$order           = array_flip( array_column( $out['kinds'], 'key' ) );
		foreach ( $out['invoices'] as $i => $row ) {
			usort( $row['rows'], static function ( $a, $b ) use ( $order ) { return $order[ $a['kind'] ] <=> $order[ $b['kind'] ] ?: $b['cents'] <=> $a['cents'] ?: strcmp( $a['label'], $b['label'] ); } );
			$row['rows']  = array_map( static function ( $r ) { return self::money( $r ); }, $row['rows'] );
			$row['kinds'] = array_map( static function ( $c ) { return [ ZCC_Classifier::units_number( $c[0] ), round( $c[1] / 100, 2 ) ]; }, $row['kinds'] );
			$out['invoices'][ $i ] = self::plain( $row );
		}
		$out['total']         = self::plain( $out['total'] );
		$out['nobody']['sum'] = round( $out['nobody']['sum'] / 100, 2 );
		return $out;
	}

	/** The pieces and the cents of an invoice by row key: "item:<id>", "money:<kind>", "place", "work", or "unknown". */
	private static function cells( array $lines, array $cls, array $units, float $discount ): array {
		$out = [];
		$add = static function ( string $key, $n, int $cents ) use ( &$out ): void {
			$out[ $key ] = [ ( $out[ $key ][0] ?? 0 ) + $n, ( $out[ $key ][1] ?? 0 ) + $cents ];
		};
		foreach ( $lines as $i => $line ) {
			$c     = $cls[ $i ] ?? [];
			$cents = (int) round( (float) ( $line['amount'] ?? 0 ) * 100 );
			if ( 0 === $cents ) {
				continue;
			}
			if ( '' !== (string) ( $c['ledger_kind'] ?? '' ) ) {
				$add( 'money:' . $c['ledger_kind'], 0, $cents );
			} elseif ( ! empty( $c['is_location'] ) ) {
				$add( 'place', 0, $cents );
			} elseif ( ! empty( $c['no_goods'] ) ) {
				$add( 'work', 0, $cents );
			} elseif ( '' === (string) ( $c['item_id'] ?? '' ) ) {
				$add( 'unknown', 0, $cents );
			} elseif ( ! empty( $c['parts'] ) && array_sum( $c['parts'] ) > 0 ) {
				$all  = array_sum( $c['parts'] );
				$left = $cents;
				$last = array_key_last( $c['parts'] );
				foreach ( $c['parts'] as $id => $n ) {
					$part  = $id === $last ? $left : (int) round( $cents * $n / $all );
					$left -= $part;
					$add( 'item:' . $id, 0, $part );
				}
			} else {
				$add( 'item:' . $c['item_id'], 0, $cents );
			}
		}
		foreach ( $units as $id => $n ) {
			$add( 'item:' . $id, $n, 0 );
		}
		if ( $discount > 0.004 ) {
			$add( 'money:discount', 0, -(int) round( $discount * 100 ) );
		}
		return array_filter( $out, static function ( $c ) { return $c[0] > 0 || 0 !== $c[1]; } );
	}

	/** What a row key stands for. */
	private static function goods( string $key ): array {
		if ( 0 === strpos( $key, 'item:' ) ) {
			$id    = substr( $key, 5 );
			$item  = zcc_item_get( $id );
			$brand = $item['attributes']['brand'] ?? '';
			return [ 'kind' => (string) ( $item['subtype'] ?? '' ), 'label' => (string) ( $item['display_name'] ?? $id ), 'brand' => is_scalar( $brand ) ? trim( (string) $brand ) : '' ];
		}
		$label = [ 'place' => __( 'A line that only says where the job is', 'zorderz' ), 'unknown' => __( 'Not in the catalog', 'zorderz' ), 'work' => __( 'Work on goods that are there already, and parts', 'zorderz' ) ][ $key ] ?? '';
		if ( '' === $label ) {
			$kind  = substr( $key, 6 );
			$label = (string) ( ZDZ_Compensation::ledger_kinds()[ $kind ]['label'] ?? $kind );
		}
		return [ 'kind' => self::OTHER, 'label' => $label, 'brand' => '' ];
	}

	/** Whose invoice it is, of whom, and when. */
	private static function head( array $inv ): array {
		$paid = substr( (string) ( $inv['date_paid'] ?? '' ), 0, 10 );
		$who  = ZCC_Attribution::resolve( $inv, 'sale' );
		$one  = in_array( $who['status'], [ 'one', 'shared' ], true );
		return [
			'number'   => (string) ( $inv['invoice_number'] ?? '' ),
			'customer' => (string) ( $inv['customer_name'] ?? '' ),
			'postcode' => (string) ( $inv['postcode'] ?? '' ),
			'date'     => '' !== $paid ? $paid : substr( (string) ( $inv['date_completed'] ?? '' ), 0, 10 ),
			'date_is'  => '' !== $paid ? 'paid' : 'issued',
			'status'   => ZCC_Calc_Engine::resolve_pay_status( $inv ),
			// A code that matches nobody is said, so that it can be put right.
			'who'      => $one ? implode( ', ', array_map( [ __CLASS__, 'person' ], $who['people'] ) ) : implode( ', ', (array) $who['unresolved_codes'] ),
			'nobody'   => ! $one,
		];
	}

	private static function person( int $uid ): string {
		$plan = ZDZ_Compensation::get_plan( $uid );
		return (string) $plan['display_name'] . ( '' !== (string) $plan['code'] ? ' (' . $plan['code'] . ')' : '' );
	}

	/** Lines that count no piece until a person looks: rows of { text, why }. A line that only says something is none. */
	private static function to_look_at( array $lines, array $cls, array $units ): array {
		$out = [];
		foreach ( $lines as $i => $line ) {
			$c      = $cls[ $i ] ?? [];
			$text   = trim( (string) ( $line['description'] ?? '' ) );
			$priced = abs( (float) ( $line['amount'] ?? 0 ) ) > ZCC_Classifier::NO_MONEY;
			if ( '' !== (string) ( $c['ledger_kind'] ?? '' ) || ! empty( $c['is_location'] ) || ( is_numeric( $line['qty'] ?? null ) && abs( (float) $line['qty'] ) < 0.0001 ) ) {
				continue;
			}
			$id  = (string) ( $c['item_id'] ?? '' );
			$why = '';
			if ( $priced && ! empty( $c['unclear'] ) ) {
				$why = __( 'How many it sells can be read two ways, or it may not sell them, so it counts no piece.', 'zorderz' );
			} elseif ( '' !== (string) ( $c['look'] ?? '' ) ) {
				$why = ZCC_Goods::look_text( $c['look'], (array) $c['look_at'] );
			} elseif ( ! empty( $c['no_goods'] ) ) {
				$why = '';
			} elseif ( $priced && '' === $id ) {
				$why = __( 'Nothing in the catalog matches it.', 'zorderz' );
			} elseif ( ! $priced && isset( $units['named_only'][ $id ] ) && empty( $c['said'] ) && ! ZCC_Reading::is_quiet( $text ) ) {
				$why = __( 'It names an item at no price and without a number, so it counts no piece.', 'zorderz' );
			}
			if ( '' !== $why ) {
				$out[] = [ 'text' => $text, 'why' => $why ];
			}
		}
		return $out;
	}

	/** The totals by kind or by brand, what billed most first; rows that are no goods stand last by kind, and not at all by brand. */
	private static function totals( array $goods, array $sums, array $jobs, string $by ): array {
		$out    = [];
		foreach ( $sums as $key => list( $n, $cents, $count ) ) {
			$g = $goods[ $key ];
			if ( 'brand' === $by && self::OTHER === $g['kind'] ) {
				continue;
			}
			$k         = $g[ $by ];
			$out[ $k ] = $out[ $k ] ?? [
				'key'    => (string) $k,
				'label'  => self::OTHER === $k ? __( 'Other', 'zorderz' ) : ( '' === $k ? ( 'kind' === $by ? __( 'No kind', 'zorderz' ) : __( 'No brand', 'zorderz' ) ) : ( 'kind' === $by ? ZCC_Classifier::kind_name( (string) $k ) : (string) $k ) ),
				'pieces' => 0,
				'cents'  => 0,
				'jobs'   => $jobs[ $by . ':' . $k ] ?? 0,
				'items'  => [],
			];
			$out[ $k ]['pieces'] += $n;
			$out[ $k ]['cents']  += $cents;
			$out[ $k ]['items'][] = [ 'label' => $g['label'], 'pieces' => $n, 'cents' => $cents, 'jobs' => $count ];
		}
		$most = static function ( $a, $b ) { return $b['cents'] <=> $a['cents'] ?: strcmp( $a['label'], $b['label'] ); };
		uasort( $out, static function ( $a, $b ) use ( $most ) { return ( self::OTHER === $a['key'] ) <=> ( self::OTHER === $b['key'] ) ?: $most( $a, $b ); } );
		return array_values( array_map( static function ( $g ) use ( $most ) {
			usort( $g['items'], $most );
			$g['items'] = array_map( [ __CLASS__, 'money' ], $g['items'] );
			return self::money( $g );
		}, $out ) );
	}

	/** Cents as money, pieces without the noise of decimals. */
	private static function money( array $r ): array {
		$r['pieces'] = ZCC_Classifier::units_number( $r['pieces'] );
		$r['sum']    = round( $r['cents'] / 100, 2 );
		unset( $r['cents'] );
		return $r;
	}

	private static function plain( array $r ): array {
		return self::money( [ 'cents' => $r['sum'] ] + $r );
	}

	/* ── the CSV ── */

	/** The report as a file: a row for each item of each invoice, the sum of all at the end. */
	public static function csv( array $report ): string {
		$labels = array_column( $report['kinds'], 'label', 'key' );
		$codes  = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::postcode_label() : __( 'Postcode', 'zorderz' );
		$out    = "\xEF\xBB\xBF" . ZDZ_Csv::line( [ __( 'Invoice', 'zorderz' ), __( 'Customer', 'zorderz' ), $codes, __( 'Date', 'zorderz' ), __( 'The date is', 'zorderz' ), __( 'Status', 'zorderz' ), __( 'Salesperson', 'zorderz' ), __( 'Item', 'zorderz' ), __( 'Kind', 'zorderz' ), __( 'Brand', 'zorderz' ), __( 'Pieces', 'zorderz' ), __( 'Billed', 'zorderz' ) ] );   // the mark first, by which a spreadsheet knows the accents
		$status = [ 'paid' => __( 'Paid', 'zorderz' ), 'partial' => __( 'Partly paid', 'zorderz' ) ];
		$sum    = static function ( $v ): string { return number_format( (float) $v, 2, '.', '' ); };
		foreach ( $report['invoices'] as $inv ) {
			foreach ( $inv['rows'] as $r ) {
				$out .= ZDZ_Csv::line( [
					$inv['number'],
					$inv['customer'],
					$inv['postcode'],
					$inv['date'],
					'paid' === $inv['date_is'] ? __( 'Paid', 'zorderz' ) : __( 'Issued', 'zorderz' ),
					$status[ $inv['status'] ] ?? $inv['status'],
					$inv['nobody'] ? trim( __( 'Nobody', 'zorderz' ) . ' ' . $inv['who'] ) : $inv['who'],
					$r['label'],
					$labels[ $r['kind'] ] ?? '',
					$r['brand'],
					(string) $r['pieces'],
					$sum( $r['sum'] ),
				] );
			}
		}
		return $out . ZDZ_Csv::line( [ __( 'Total', 'zorderz' ), '', '', '', '', '', '', '', '', '', (string) $report['total']['pieces'], $sum( $report['total']['sum'] ) ] );
	}
}
