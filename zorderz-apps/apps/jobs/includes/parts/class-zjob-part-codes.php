<?php
/**
 * ZJOB_Part_Codes — the gate, lockbox and alarm codes of an opened Project: its own (written in a note on it), those of
 * its jobs this person sees, and those of its estimates.
 *
 * What the screen gets is each code's number, kind and day, and whether this person may open it now; never a code. The
 * platform's vault decides who may (ZDZ_Sealed), and opens it, and keeps the list of who did.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Codes {

	public static function init(): void {
		ZJOB_Project_Parts::add( 'codes', array( 'detail' => array( __CLASS__, 'detail' ) ) );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
	}

	/** { groups } with at least one code this person may open now; null for none. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		if ( ! class_exists( 'ZJOB_Sealed' ) ) {
			return null;
		}
		$pid    = (string) ( $project['id'] ?? '' );
		$groups = array();
		foreach ( ZJOB_Sealed::of_project( $pid, $visible, class_exists( 'ZJOB_Project_Refs' ) ? ZJOB_Project_Refs::all( $pid, 'estimate' ) : array(), $uid ) as $g ) {
			$g['sealed'] = array_values( array_filter( $g['sealed'], static function ( $c ) {
				return ! empty( $c['may_open'] );
			} ) );
			if ( $g['sealed'] ) {
				$groups[] = $g;
			}
		}
		return $groups ? array( 'groups' => $groups ) : null;
	}

	public static function words( $words ): array {
		return array(
			'codes'     => __( 'Gate and lockbox codes', 'zorderz' ),
			'codesHere' => __( 'This project', 'zorderz' ),
		) + (array) $words;
	}
}
