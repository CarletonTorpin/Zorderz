<?php
/**
 * Jobs of every sort Prep's engine meets, and the plan options they are run with: sizes noted and missing, round and
 * half-round pieces, two colours, a colour nobody stocks, areas waiting for a measurement and measured sections, work
 * the customer fits. For a test that a plan is what it was.
 *
 * @package Zorderz\Tests
 */

if ( ! function_exists( 'zprepmatch_odd_jobs' ) ) {
	/** @return array<string,array> a name => the job's measurements. */
	function zprepmatch_odd_jobs(): array {
		$p = static function ( string $kind, int $qty, $w, $h, array $more = array() ): array {
			return array_merge( array( 'kind' => $kind, 'qty' => $qty, 'width_in' => $w, 'height_in' => $h, 'shape' => 'rectangle', 'color' => 'grey' ), $more );
		};
		return array(
			'one size'          => array( $p( 'custom', 7, 12, 24 ) ),
			'three kinds'       => array( $p( 'side', 4, 12, 12 ), $p( 'top', 3, 35, 15 ), $p( 'shelf', 2, 10.5, 30.25 ) ),
			'no size'           => array( $p( 'top', 3, null, null ), $p( 'side', 2, '', '' ), $p( 'custom', 1, 0, 12 ) ),
			'one size, twice'   => array( $p( 'top', 2, 40, 20, array( 'side' => '1' ) ), $p( 'top', 3, 40, 20, array( 'side' => '2', 'notes' => 'north' ) ) ),
			'round pieces'      => array( $p( 'top', 2, 20, null, array( 'shape' => 'circle' ) ), $p( 'side', 3, 20, 20, array( 'shape' => 'half_circle' ) ) ),
			'two colours'       => array( $p( 'side', 5, 20, 10 ), $p( 'side', 5, 20, 10, array( 'color' => 'sand' ) ), $p( 'base', 1, 30, 50, array( 'color' => 'sand' ) ) ),
			'a colour not kept' => array( $p( 'side', 2, 20, 10, array( 'color' => 'blue' ) ) ),
			'wide and long'     => array( $p( 'custom', 1, 40, 45 ), $p( 'custom', 1, 40, 55 ), $p( 'custom', 1, 70, 70 ), $p( 'custom', 2, 30, 55 ) ),
			'an area'           => array( $p( 'base', 1, 600, 30 ), $p( 'side', 2, 12, 12 ) ),
			'measured sections' => array( $p( 'base', 2, 30, 70, array( 'measure' => 'section', 'run_key' => 'a' ) ), $p( 'base', 1, 30, 40, array( 'measure' => 'section', 'run_key' => 'a' ) ), $p( 'base', 1, 50, 90, array( 'measure' => 'section', 'run_key' => 'b' ) ) ),
			'customer fits it'  => array( $p( 'top', 2, 20, 10, array( 'customer_install' => true, 'source_line' => 'Table top, the customer fits it' ) ), $p( 'top', 2, 20, 10 ) ),
			'said to be standard' => array( $p( 'top', 2, 40, 20, array( 'size_source' => 'standard' ) ), $p( 'side', 1, 12, 12, array( 'as_typed' => true ) ) ),
			'more than a sheet' => array( $p( 'side', 90, 12, 12 ), $p( 'custom', 30, 7.5, 20 ) ),
		);
	}

	/** @return array<string,array> a name => plan options. */
	function zprepmatch_plan_options(): array {
		return array(
			'small'       => array(),
			'large'       => array( 'workspace' => 'large' ),
			'wide roll'   => array( 'force_roll' => 60 ),
			'narrow roll' => array( 'force_roll' => 40, 'workspace' => 'large' ),
			'a sheet'     => array( 'stock_sheet' => array( 'w' => 24, 'l' => 32 ) ),
		);
	}

	/** One hash of every odd job planned with every set of options. $plan( $measurements, $options ) returns a plan. */
	function zprepmatch_plans_hash( callable $plan ): string {
		$all = array();
		foreach ( zprepmatch_odd_jobs() as $name => $m ) {
			foreach ( zprepmatch_plan_options() as $how => $opt ) {
				$all[ $name . ' / ' . $how ] = $plan( $m, $opt );
			}
		}
		return hash( 'sha256', (string) json_encode( $all ) );
	}
}
