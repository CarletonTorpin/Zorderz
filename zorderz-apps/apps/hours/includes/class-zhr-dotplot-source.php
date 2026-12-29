<?php
/**
 * ZHR_Dotplot_Source: hours worked, as dots by day (Dot Plot). What a dot counts is minutes: a day's total as Hours itself
 * adds it up (ZHR_Time::day_totals()), by the day the shift belongs to; a shift without a finish counts as nothing until
 * it has one.
 *
 * WHO SEES WHOSE is Hours' own rule (zhr_access()): the admin tier everybody's, anybody their own, and a crew lead their
 * crew's only where the business lets crew leads read them. Where it does not, a crew lead's plot of people goes without
 * this mark, rather than show empty days that were worked.
 *
 * @package Zorderz\Hours
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZHR_Dotplot_Source {

	/** So many days are read at a time: ZHR_DB::entries() gives 20,000 rows at most. */
	const STEP = 28;

	public static function sources( $sources ) {
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = array(
			'key'      => 'hours.worked',
			'label'    => __( 'Hours worked', 'zorderz' ),
			'entities' => array( 'party' ),
			'marks'    => array( 'unit' => 'minutes', 'count' => array( __CLASS__, 'count' ), 'may' => array( __CLASS__, 'may' ) ),
		);
		return $sources;
	}

	/** @param array $ctx ZDP_Access::of() */
	public static function may( array $ctx ): bool {
		$viewer = (int) $ctx['viewer'];
		foreach ( $ctx['people'] ? $ctx['people'] : array( $viewer ) as $uid ) {
			if ( ! zhr_access( $viewer, (int) $uid )['allow'] ) {
				return false;
			}
		}
		return true;
	}

	public static function count( array $q, array $mark ): array {
		$settings = zhr_get_settings();
		$now      = time();
		$may      = array();
		foreach ( $q['keys'] as $key ) {
			$may[ $key ] = (int) $key > 0 && zhr_access( (int) $q['viewer'], (int) $key )['allow'];
		}
		$out = array();
		for ( $from = $q['from']; $from <= $q['to']; $from = ZHR_Time::add_days( $from, self::STEP ) ) {
			$to   = min( $q['to'], ZHR_Time::add_days( $from, self::STEP - 1 ) );
			$days = array();
			foreach ( ZHR_DB::entries( 'own' === $q['tier'] ? (int) $q['viewer'] : 0, $from, $to ) as $e ) {
				if ( ! empty( $may[ (string) $e['user_id'] ] ) && $e['work_date'] >= $from && $e['work_date'] <= $to ) {
					$days[ $e['user_id'] . '|' . $e['work_date'] ][] = $e;
				}
			}
			foreach ( $days as $at => $entries ) {
				list( $uid, $day ) = explode( '|', $at );
				$out[]             = array( $uid, $day, (int) ZHR_Time::day_totals( $settings, $day, $entries, $now )['worked'] );
			}
		}
		return array( 'rows' => $out );
	}
}
add_filter( 'zdz_report_sources', array( 'ZHR_Dotplot_Source', 'sources' ) );
