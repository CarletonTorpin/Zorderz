<?php
/**
 * ZCC_Self_Test: do counts and rates still meet?
 *
 * Pay per piece joins two lists, what was counted and what each item pays. If an
 * item stood in the first and not in the second and were paid as 0, somebody's pay
 * would be short and nobody would know. This replays a small made-up count (no
 * database, no billing system) and checks:
 *
 *   1. With both set, the pay is right and not zero.
 *   2. A counted item with NO rate is said: the line is `unresolved`, `resolved` is
 *      false, and `missing_rates` names it. The other items are still paid.
 *   3. A rate for something nobody counted pays 0 and changes nothing else.
 *   4. The counts carry the shape other apps read (item_keyed_v2).
 *
 * Run by the Piece rates tab, by ZCC_Self_Test::run(), and by
 * GET {ZDZ_REST_NS}/commission/self-test (administrators only).
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Self_Test {

	/**
	 * Run the four checks.
	 *
	 * @return array { passed:bool, results:array<int,array{name:string,ok:bool,detail:string}> }
	 */
	public static function run(): array {
		// The ledger below is synthetic and misses a rate on purpose: its dispositions stay in the
		// result (test 2 checks them) and out of the error log, where they would read as real pay.
		if ( class_exists( 'ZCC_Audit' ) && method_exists( 'ZCC_Audit', 'muted' ) ) {
			return ZCC_Audit::muted( static function () {
				return self::checks();
			} );
		}
		return self::checks();
	}

	/**
	 * The checks themselves.
	 *
	 * @return array { passed:bool, results:array }
	 */
	private static function checks(): array {
		$results = [];

		// Made-up items and rates: neither the catalog nor the business's rates are read.
		$rates_full = [
			'kind-a' => [ 'rate' => 10.00, 'unit' => 'per_item' ],
			'kind-b' => [ 'rate' => 5.00,  'unit' => 'per_item' ],
		];

		// ── Test 1: both configured ⇒ non-zero, exact pay ──
		$pay = ZCC_Installer_Pay::compute_pay( [ 'kind-a' => 3, 'kind-b' => 2 ], $rates_full );
		$expected = round( 3 * 10.00 + 2 * 5.00, 2 ); // 40.00
		$ok1 = ( abs( $pay['total_pay'] - $expected ) < 0.005 )
			&& $pay['total_pay'] > 0
			&& ! empty( $pay['resolved'] )
			&& empty( $pay['missing_rates'] );
		$results[] = [
			'name'   => 'counts and rates: the right pay, not zero',
			'ok'     => $ok1,
			'detail' => sprintf( 'total_pay=%.2f (expected %.2f), resolved=%s, missing=%d', $pay['total_pay'], $expected, ! empty( $pay['resolved'] ) ? 'true' : 'false', count( $pay['missing_rates'] ) ),
		];

		// ── Test 2: a counted kind with NO rate ⇒ LOUD, never silent $0 ──
		$rates_partial = [ 'kind-a' => [ 'rate' => 10.00, 'unit' => 'per_item' ] ]; // kind-b rate missing
		$pay2 = ZCC_Installer_Pay::compute_pay( [ 'kind-a' => 3, 'kind-b' => 2 ], $rates_partial );
		$kind_a_line = $pay2['lines']['kind-a'] ?? [];
		$kind_b_line = $pay2['lines']['kind-b'] ?? [];
		$ok2 = in_array( 'kind-b', $pay2['missing_rates'], true )          // named
			&& empty( $pay2['resolved'] )                                  // run flagged not-trustworthy
			&& ! empty( $pay2['dispositions'] )                            // disposition raised
			&& ! empty( $kind_b_line['unresolved'] )                       // the line is unresolved
			&& array_key_exists( 'pay', $kind_b_line )                     // the line exists…
			&& $kind_b_line['pay'] === null                                // …with pay NULL, NOT a silent $0
			&& abs( ( $kind_a_line['pay'] ?? 0 ) - 30.00 ) < 0.005;        // the rated kind still pays
		$results[] = [
			'name'   => 'a missing rate is said, never paid as zero',
			'ok'     => $ok2,
			'detail' => sprintf( 'missing=%s, resolved=%s, dispositions=%d, kind-b.pay=%s, kind-a.pay=%.2f',
				implode( ',', $pay2['missing_rates'] ), ! empty( $pay2['resolved'] ) ? 'true' : 'false',
				count( $pay2['dispositions'] ), var_export( $kind_b_line['pay'] ?? null, true ), $kind_a_line['pay'] ?? 0 ),
		];

		// ── Test 3: a rate with no count ⇒ harmless (0 for it, run stays resolved) ──
		$pay3 = ZCC_Installer_Pay::compute_pay( [ 'kind-a' => 1 ], $rates_full );
		$kb3  = $pay3['lines']['kind-b'] ?? [];
		$ok3  = ! empty( $pay3['resolved'] )
			&& empty( $pay3['missing_rates'] )
			&& abs( ( $kb3['pay'] ?? -1 ) - 0.00 ) < 0.005
			&& abs( $pay3['total_pay'] - 10.00 ) < 0.005;
		$results[] = [
			'name'   => 'a rate for something not counted pays nothing and changes nothing',
			'ok'     => $ok3,
			'detail' => sprintf( 'total_pay=%.2f, resolved=%s, missing=%d', $pay3['total_pay'], ! empty( $pay3['resolved'] ) ? 'true' : 'false', count( $pay3['missing_rates'] ) ),
		];

		// ── Test 4: the item_keyed_v2 envelope carries the shape discriminator ──
		$env = ZCC_Installer_Pay::to_item_keyed_v2( [ 'kind-a' => 3 ] );
		$ok4 = ( ( $env['shape'] ?? '' ) === 'item_keyed_v2' )
			&& is_array( $env['counts'] ?? null )
			&& ( (int) ( $env['counts']['kind-a'] ?? 0 ) === 3 );
		$results[] = [
			'name'   => 'the counts have the shape other apps read',
			'ok'     => $ok4,
			'detail' => 'shape=' . ( $env['shape'] ?? '(none)' ),
		];

		$passed = true;
		foreach ( $results as $r ) {
			$passed = $passed && $r['ok'];
		}
		if ( ! $passed ) {
			error_log( 'ZCC_Self_Test: counts and rates do not meet: ' . wp_json_encode( $results ) );
		}
		return [ 'passed' => $passed, 'results' => $results ];
	}
}
