<?php
/**
 * A photo's DAY: the one rule every list, chip, section and count in Media uses.
 *
 * The day a photo was taken (captured_at), unless that time cannot be real: none at all, not a calendar date (a zero
 * date, a month or day of 00), before 2 January 2000 (a camera whose clock was never set starts on the 1st), or after
 * the moment the photo was added (a clock that runs ahead, a phone left on another time zone). Then: the day it was
 * added. The rule is written once in SQL for the order of the lists, the Today / Week / Day filters and the home tile's
 * counts (zml_day_sql), and once in PHP for the day each item carries to the page (zml_day_of), so the sections, the
 * filters and the tile always agree. The page keeps a third copy for a reply with no day in it (itemWhen in media.js).
 *
 * Loaded by inc/zml-filters.php and inc/class-zml-my-counts.php (require_once), so each works alone.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A taken time before this is not one. itemWhen() in media.js holds the same moment: the two change together. */
const ZML_TAKEN_FLOOR = '2000-01-02 00:00:00';

/**
 * The time a photo is filed by, as an SQL expression over the bare columns captured_at and created_at (a query that
 * joins another table with those names must alias them away). A constant expression: nothing from a request is in it.
 */
function zml_day_sql(): string {
	// The LIKE holds a taken time to a whole 'Y-m-d H:i:s', as the PHP does. A DATETIME column always reads that way.
	return "(CASE WHEN captured_at >= '" . ZML_TAKEN_FLOOR . "' AND captured_at <= created_at"
		. " AND captured_at LIKE '____-__-__ __:__:__'"
		. " AND SUBSTR(captured_at, 6, 2) <> '00' AND SUBSTR(captured_at, 9, 2) <> '00' THEN captured_at ELSE created_at END)";
}

/** The time the rule chooses for one row ('Y-m-d H:i:s'; '' when the row has no usable time at all). */
function zml_when_of( array $row ): string {
	$created = (string) ( $row['created_at'] ?? '' );
	$taken   = (string) ( $row['captured_at'] ?? '' );
	$real    = 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2}) \d{2}:\d{2}:\d{2}$/', $taken, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	return ( $real && $taken >= ZML_TAKEN_FLOOR && $taken <= $created ) ? $taken : $created;
}

/** The same rule for one row, as 'Y-m-d' ('' when the row has no usable time at all). */
function zml_day_of( array $row ): string {
	$at = zml_when_of( $row );
	return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $at ) ? substr( $at, 0, 10 ) : '';
}
