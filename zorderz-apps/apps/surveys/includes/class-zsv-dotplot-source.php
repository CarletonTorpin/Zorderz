<?php
/**
 * ZSV_Dotplot_Source: a survey email sent and a review left, as dots by day (Dot Plot), for the salesperson whose
 * customer it was.
 *
 * WHAT COUNTS is what survey.counts counts (ZSV_Counts): customers, not rows. One email address counts once a day, however
 * many rows it has; a row without an address counts by itself. A review counts on the day it was recorded, once it is marked
 * as left. The times are the business's own.
 *
 * WHOSE. A row keeps the salesperson's code, and the name that was shown for it. The code decides; the name does only where
 * a row has no code. A code or a name that belongs to nobody here, or to two people, is on nobody's row, and an
 * administrator is told how many there were.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Dotplot_Source {

	/** mark => [ the column that says when, what else must be so ] */
	const WHEN = array(
		'survey.emailed' => array( 'email_sent_at', '' ),
		'review.found'   => array( 'review_date', ' AND review_left = 1' ),
	);

	public static function sources( $sources ) {
		$sources = is_array( $sources ) ? $sources : array();
		foreach ( array( 'survey.emailed' => __( 'Survey sent', 'zorderz' ), 'review.found' => __( 'Review left', 'zorderz' ) ) as $key => $label ) {
			$sources[] = array( 'key' => $key, 'label' => $label, 'entities' => array( 'party' ), 'marks' => array( 'basis' => 'name', 'count' => array( __CLASS__, 'count' ) ) );
		}
		return $sources;
	}

	/** @return array|null null when the table could not be read */
	public static function count( array $q, array $mark ): ?array {
		global $wpdb;
		list( $at, $also ) = self::WHEN[ $mark['key'] ];
		$span = ZDP_Marks::spans( 'site', $q['from'], $q['to'] )[0];
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT salesperson_code AS code, salesperson_name AS name, DATE({$at}) AS d, COUNT(DISTINCT COALESCE(NULLIF(LOWER(TRIM(email)), ''), CONCAT('#', id))) AS n FROM " . ZSV_DB::leads_table() . " WHERE {$at} >= %s AND {$at} < %s{$also} GROUP BY code, name, d", // phpcs:ignore WordPress.DB.PreparedSQL -- $at and $also are WHEN's fixed texts; the table's name is $wpdb->prefix plus a fixed name
			$span['from'], $span['to']
		), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$codes = ZDP_Marks::who( 'code', false, $q )['row'];
		$names = ZDP_Marks::who( 'name', false, $q )['row'];
		$sum   = array();
		$left  = 0;
		foreach ( $rows as $r ) {
			$code = mb_strtolower( trim( (string) $r['code'] ), 'UTF-8' );
			$name = mb_strtolower( trim( (string) $r['name'] ), 'UTF-8' );
			$key  = '' !== $code ? ( $codes[ $code ] ?? null ) : ( $names[ $name ] ?? null );
			if ( null === $key ) {
				$left += 'all' === $q['tier'] && '' !== $code . $name ? (int) $r['n'] : 0;
				continue;
			}
			$to         = $key . '|' . substr( (string) $r['d'], 0, 10 );
			$sum[ $to ] = ( $sum[ $to ] ?? 0 ) + (int) $r['n'];
		}
		return array( 'rows' => ZDP_Marks::rows_of( $sum ), 'unmatched' => $left );
	}
}
add_filter( 'zdz_report_sources', array( 'ZSV_Dotplot_Source', 'sources' ) );
