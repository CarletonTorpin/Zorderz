<?php
/**
 * ZML_Dotplot_Source: a photo taken, as a dot by day (Dot Plot), for the person whose photo it is.
 *
 * It counts what media.my_counts counts as photos (ZML_My_Counts): every photo a person added from any app, on the day it
 * was taken, or the day it was added when it has no usable taken time (zml_day_sql()). Never a video, a sketch, or a
 * document.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/zml-day.php';

class ZML_Dotplot_Source {

	public static function sources( $sources ) {
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = array(
			'key'      => 'photo.captured',
			'label'    => __( 'Photo taken', 'zorderz' ),
			'entities' => array( 'party' ),
			'marks'    => array(
				'table' => 'zdz_user_media',
				'stamp' => zml_day_sql(),
				'clock' => 'site',
				'by'    => array( 'party' => 'user_id' ),
				'where' => " AND ( media_type IN ('photo','image') OR SUBSTR(media_type, -6) = '_photo' )",
			),
		);
		return $sources;
	}
}
add_filter( 'zdz_report_sources', array( 'ZML_Dotplot_Source', 'sources' ) );
