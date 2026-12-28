<?php
/**
 * ZIB_Dotplot_Source: who read, or tried to read, somebody else's mailbox, as dots by day (Dot Plot). From the access log
 * alone (class-zib-gatekeeper.php writes it at every read): who, whose, when, and what kind of read. No email, no address, and
 * no search word is in the log.
 *
 * Each kind of read of another's mailbox is there twice, by the person who read and by the person whose mailbox it was,
 * and a person's own use of their mailbox once.
 *
 * FOR ADMINISTRATORS ONLY, as the access log on the Email settings page is. Offered while the Email app is set up.
 *
 * @package Zorderz\Inbox
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Dotplot_Source {

	public static function sources( $sources ) {
		$sources = is_array( $sources ) ? $sources : array();
		if ( ! class_exists( 'ZIB_Settings' ) || ! ZIB_Settings::feature_enabled() ) {
			return $sources;
		}
		$other = " AND path = 'admin_search'";
		$add   = static function ( string $key, string $label, string $where, string $by ) use ( &$sources ) {
			$sources[] = array(
				'key'      => $key,
				'label'    => $label,
				'entities' => array( 'party' ),
				'marks'    => array( 'admin' => true, 'table' => 'zib_access_log', 'stamp' => 'ts', 'clock' => 'utc', 'by' => array( 'party' => $by ), 'where' => $where ),
			);
		};
		$both = static function ( string $what, string $by, string $of, string $where ) use ( $add, $other ) {
			$add( 'mail.' . $what . '.by_reader', $by, $other . $where, 'actor_user_id' );
			$add( 'mail.' . $what . '.of_mailbox', $of, $other . $where, 'subject_owner_user_id' );
		};
		$both( 'viewed_other', __( 'Opened another’s email', 'zorderz' ), __( 'Had an email opened by another', 'zorderz' ), " AND decision = 'allow' AND SUBSTR(reason, 1, 5) = 'open:'" );
		$both( 'searched_other', __( 'Searched another’s mailbox', 'zorderz' ), __( 'Had their mailbox searched', 'zorderz' ), " AND decision = 'allow' AND reason = ''" );
		$both( 'denied_other', __( 'Was refused another’s mailbox', 'zorderz' ), __( 'Had a reader of their mailbox refused', 'zorderz' ), " AND decision = 'deny' AND SUBSTR(reason, 1, 5) <> 'gate:'" );
		$both( 'gate_changed', __( 'Changed who may read a mailbox', 'zorderz' ), __( 'Had the readers of their mailbox changed', 'zorderz' ), " AND decision = 'allow' AND SUBSTR(reason, 1, 5) = 'gate:'" );
		$add( 'mail.read_own', __( 'Used their own mailbox', 'zorderz' ), " AND decision = 'allow' AND path IN ('owner_chat','owner_search','owner_told','owner_followups','owner_aggregate')", 'actor_user_id' );
		return $sources;
	}
}
add_filter( 'zdz_report_sources', array( 'ZIB_Dotplot_Source', 'sources' ) );
