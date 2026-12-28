<?php
/**
 * Some hundred made-up invoices in every shape a billing system gives them, always the same ones for the same seed: sent,
 * part-paid, paid, paid automatically, drafts, deleted; with returns, options at quantity 0, fractions, lines that only
 * describe, sizes, words for numbers, headings, several items on a line, discounts and tips.
 *
 * @package Zorderz\Tests
 */

final class ZCC_Random_Invoices {

	/** Line templates: [ name, text, quantity, amount for one ]. '#' is a small number, '~' a word for one. */
	const LINES = array(
		array( 'Widget A', '', '#', 300 ), array( 'Widget A', 'white, left side', '#', 280 ), array( '(#) Widget A', '', 1, 900 ), array( 'Widget A', '(#) as agreed', 1, 850 ),
		array( 'Widget B', '', '#', 60 ), array( 'Widget B', '12 x 24', '#', 65 ), array( 'Widget B', '(12x24) (50%) ($600)', 1, 70 ), array( 'Gadget', '', '#', 120 ),
		array( 'Widget A', 'returned', -1, 300 ), array( 'Widget A', 'returned', 1, -300 ), array( 'Widget B', 'goodwill', 1, -10 ), array( 'Widget A', 'larger, not taken', 0, 0 ),
		array( '(4) Widget B', 'not taken', 0, 0 ), array( 'Widget A', 'oak', 1, 0 ), array( '(2) Widget A', 'replaced, no charge', 1, 0 ), array( 'Widget B', '', 2.5, 60 ), array( 'Widget A', '', 0.5, 300 ),
		array( 'Service visit', '', 1, 95 ), array( 'Discount', '', 1, -50 ), array( 'Tip', 'for the crew', 1, 20 ), array( 'Credit card fee', '', 1, 12 ), array( 'Widget A', 'tip for the crew', 1, 20 ),
		array( 'Location', 'Springfield NY 10001', 1, 0 ), array( 'Widget B', '', '', 60 ),
	);

	/** Lines whose number stands in the words. */
	const WORDS = array(
		array( '# x custom Widget As', '', 1, 900 ), array( 'Widget A', 'Total of # Widget As', 1, 900 ), array( '~ Widget Bs', 'for # rooms', 1, 200 ), array( 'Set of 3 Widget Bs', '', 1, 180 ),
		array( '# Widget As, 5/8 rods', '12 x 24', 1, 900 ), array( '# Widget As, # Widget Bs and a Gadget', '', 1, 1500 ), array( '# Widget As and # sprockets', '', 1, 700 ), array( '(17) Widget As', 'see below', 1, 0 ),
		array( 'Widget A', '# Widget As, installed May 5, 2-inch legs', '#', 300 ),
	);

	/**
	 * @param string $from  the first day an invoice may be dated (Y-m-d), over $days days
	 * @param bool   $words also lines whose number stands in the words
	 * @return array[] as the billing system gives them, with a code of a salesperson on most
	 */
	public static function make( int $n, int $seed, string $from = '2025-10-01', int $days = 240, bool $words = true ): array {
		mt_srand( $seed );
		$pool = $words ? array_merge( self::LINES, self::WORDS ) : self::LINES;
		$t0   = strtotime( $from . ' 12:00:00 UTC' );
		$said = array( 2 => 'two', 3 => 'Three', 4 => 'four', 5 => 'five' );
		$out  = array();
		for ( $id = 1; $id <= $n; $id++ ) {
			$issued = $t0 + 86400 * mt_rand( 0, $days - 1 );
			$lines  = array();
			for ( $k = mt_rand( 1, 5 ); $k > 0; $k-- ) {
				$l    = $pool[ mt_rand( 0, count( $pool ) - 1 ) ];
				$fill = static function ( $s ) use ( $said ) {
					$s = preg_replace_callback( '/#/', static function () { return (string) mt_rand( 2, 9 ); }, (string) $s );
					return preg_replace_callback( '/~/', static function () use ( $said ) { return $said[ mt_rand( 2, 5 ) ]; }, $s );
				};
				$q       = '#' === $l[2] ? mt_rand( 1, 6 ) : $l[2];
				$one     = 0 === $l[3] ? 0 : $l[3];
				$lines[] = array( $fill( $l[0] ), $fill( $l[1] ), $q, is_numeric( $q ) ? round( $one * ( 0 == $q ? 1 : $q ), 2 ) : $one );
			}
			$lines[0][0] .= array( ' (AL)', ' (JO)', ' (AL/JO)', '' )[ mt_rand( 0, 3 ) ];
			$kind = mt_rand( 0, 9 );
			$paid = gmdate( 'Y-m-d', $issued + 86400 * mt_rand( 0, 60 ) );
			$o    = array( 'lines' => array() );
			if ( $kind < 5 ) {
				$o += array( 'date_paid' => $paid );
			} elseif ( 5 === $kind ) {
				$o += array( 'date_paid' => $paid, 'v3_status' => 'auto-paid', 'status' => 5 );
			} elseif ( 6 === $kind ) {
				$o += array( 'date_paid' => mt_rand( 0, 1 ) ? $paid : '', 'v3_status' => 'partial', 'status' => 8, 'owed' => 50 );
			} elseif ( 7 === $kind ) {
				$o += array( 'v3_status' => mt_rand( 0, 1 ) ? 'sent' : 'overdue', 'status' => 2, 'owed' => 500 );
			} else {
				$o += array( array( 'v3_status' => 'draft', 'status' => 1, 'owed' => 500 ), array( 'v3_status' => 'created', 'status' => 1, 'owed' => 500 ), array( 'date_paid' => $paid, 'vis_state' => 1 ) )[ mt_rand( 0, 2 ) ];
			}
			$inv = ZCC_Test_Billing::invoice( $id, gmdate( 'Y-m-d', $issued ), $o );
			foreach ( $lines as $l ) {
				$inv['lines'][] = array( 'name' => $l[0], 'description' => $l[1], 'qty' => (string) $l[2], 'amount' => array( 'amount' => sprintf( '%.2f', $l[3] ), 'code' => 'USD' ), 'unit_cost' => array( 'amount' => sprintf( '%.2f', $l[3] / ( is_numeric( $l[2] ) && 0 != $l[2] ? abs( $l[2] ) : 1 ) ), 'code' => 'USD' ) );
			}
			$inv['amount']['amount'] = sprintf( '%.2f', array_sum( array_column( $lines, 3 ) ) );
			$out[] = $inv;
		}
		mt_srand();
		return $out;
	}
}
