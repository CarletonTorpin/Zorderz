<?php
/**
 * ZJOB_Part_People — the People block of an opened Project, and telling the people on it about a note.
 *
 * Who is suggested for each step and why, who is confirmed, and who may say so are ZJOB_Project_People's; this puts its
 * answer in the reply of an opened Project, with the words the page needs. The page (part-people.js) draws it where the plain
 * list of names stood, which stays for whoever is not sent this part (an account in Privacy View).
 *
 * ON A NOTE. Notes has a tick, "Tell the people on it", on a note shared with the job. It asks here, and keeps nothing of it
 * but a line in the note's own history:
 *
 *   zdz_notes_can_tell ( false )                                        can people be told at all (is Messages here)?
 *   zdz_notes_tell_people ( null, int $uid, string $pid, string $text ) { people, told, lately }, or null when this person
 *                                                                       may not open the Project
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_People {

	public static function init(): void {
		ZJOB_Project_Parts::add( 'people', array( 'detail' => array( __CLASS__, 'detail' ) ) );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
		add_filter( 'zdz_notes_can_tell', array( __CLASS__, 'can_tell' ) );
		add_filter( 'zdz_notes_tell_people', array( __CLASS__, 'tell' ), 10, 4 );
	}

	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $visible );
		if ( ZJOB_Jobs::solo() ) {
			return null;   // one person does every step: there is nobody to suggest or to confirm
		}
		return ZJOB_Project_People::view( $project, $jobs, $uid );
	}

	public static function can_tell( $can = false ): bool {
		return true === $can || ZJOB_Notify::can_send();
	}

	public static function tell( $prev, $uid = 0, $pid = '', $text = '' ) {
		$o = null === $prev && class_exists( 'ZJOB_Notes_Anchor' ) ? ZJOB_Notes_Anchor::open_for( (int) $uid, (string) $pid ) : null;
		return $o ? ZJOB_Notify::tell_people( $o[0], (int) $uid, (string) $text ) : $prev;
	}

	public static function words( $w ) {
		$own = ZJOB_Jobs::solo() ? array( 'saidWords' => __( 'What you wrote or said', 'zorderz' ) ) : array();   // the salesperson is the one who reads it
		return ( is_array( $w ) ? $w : array() ) + $own + array(
			'people'         => __( 'People', 'zorderz' ),
			'someone'        => __( 'Someone', 'zorderz' ),
			'suggested'      => __( 'Suggested:', 'zorderz' ),
			'noneSuggested'  => __( 'Nobody suggested yet.', 'zorderz' ),
			'confirm'        => __( 'Confirm', 'zorderz' ),
			'confirmName'    => __( 'Confirm %s', 'zorderz' ),
			'confirmedBy'    => __( 'Confirmed by %1$s, %2$s', 'zorderz' ),
			'cannotNow'      => __( 'Can no longer do this. The step goes to the usual people until somebody else is confirmed.', 'zorderz' ),
			'someoneElse'    => __( 'Someone else', 'zorderz' ),
			'changeTo'       => __( 'Change to', 'zorderz' ),
			'handOrdering'   => __( 'Hand the ordering to', 'zorderz' ),
			'clearPerson'    => __( 'Clear', 'zorderz' ),
			'everyoneElse'   => __( 'Everyone else', 'zorderz' ),
			'rolesCan'       => __( 'Can (Team Roles)', 'zorderz' ),
			'rolesLearning'  => __( 'Learning (Team Roles)', 'zorderz' ),
			'rolesNone'      => __( 'Not marked in Team Roles', 'zorderz' ),
			'levelCan'       => __( 'Can', 'zorderz' ),
			'levelLearning'  => __( 'Learning', 'zorderz' ),
			'message'        => __( 'Message', 'zorderz' ),
			'messageName'    => __( 'Message %s in Messages', 'zorderz' ),
			'openingMsg'     => __( 'Opening Messages', 'zorderz' ),
			'terYes'         => __( 'Yes', 'zorderz' ),
			'terAnother'     => __( 'Another', 'zorderz' ),
			'terOthers'      => __( 'Territories: can do it too', 'zorderz' ),
			'terSuggests'    => __( 'Territories suggests:', 'zorderz' ),
			'terClosed'      => __( '%s cannot open this project yet, so Yes is not offered. Give them a job or a visit on it, or pick another.', 'zorderz' ),
			'topClosed'      => __( '%s cannot open this project yet. Give them a job or a visit on it first, or pick another.', 'zorderz' ),
			'alsoSuggested'  => __( 'Also suggested', 'zorderz' ),
			'noOther'        => __( 'Nobody else is suggested yet.', 'zorderz' ),
			'savingPerson'   => __( 'Saving', 'zorderz' ),
			'personSaved'    => __( 'Saved.', 'zorderz' ),
			'personCleared'  => __( 'Cleared.', 'zorderz' ),
			'didNotWork'     => __( 'That did not work. Try again.', 'zorderz' ),
		);
	}
}
