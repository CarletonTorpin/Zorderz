<?php
/**
 * The sentences of the office's box over the list of jobs (assets/js/match.js), for a site in another language.
 *
 * The scripts carry every one of these in English and look a sentence up by its English words, so an English site sends
 * nothing. Where a translation says one another way, send() puts it into window.zprepWords before the script runs.
 * tests/js/script-words.test.mjs keeps this list and the scripts equal.
 */

defined( 'ABSPATH' ) || exit;

final class ZPREP_Script_Words {

	/** Give the script its sentences, those that the site says another way. */
	public static function send( string $handle ): void {
		$own = array_filter( self::all(), static function ( $said, $english ) {
			return is_string( $said ) && '' !== $said && $said !== $english;
		}, ARRAY_FILTER_USE_BOTH );
		if ( $own ) {
			wp_add_inline_script( $handle, 'window.zprepWords = ' . wp_json_encode( $own, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	/** Every sentence: the English => the site's. */
	public static function all(): array {
		return array(
			// The check of each job against billing.
			'Not running: billing is not connected to Prep, so there is nothing to check a job against.' => __( 'Not running: billing is not connected to Prep, so there is nothing to check a job against.', 'zorderz' ),
			'Not running: Prep settings list no kinds of piece, so a job’s pieces cannot be told apart.' => __( 'Not running: Prep settings list no kinds of piece, so a job’s pieces cannot be told apart.', 'zorderz' ),
			'The check stopped while this list was loading, so no job was checked. Load the list again.' => __( 'The check stopped while this list was loading, so no job was checked. Load the list again.', 'zorderz' ),
			'Until it runs, customer jobs are kept from the shop.' => __( 'Until it runs, customer jobs are kept from the shop.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s to read' => __( '%s to read', 'zorderz' ),
			'No job is hidden.' => __( 'No job is hidden.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s job matches' => __( '%s job matches', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s jobs match' => __( '%s jobs match', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s released by the office' => __( '%s released by the office', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s waiting (%2$s not checked)' => __( '%1$s waiting (%2$s not checked)', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s waiting' => __( '%s waiting', 'zorderz' ),
			'Released by the office' => __( 'Released by the office', 'zorderz' ),
			'Not checked against billing' => __( 'Not checked against billing', 'zorderz' ),
			'Does not match billing' => __( 'Does not match billing', 'zorderz' ),
			'No' => __( 'No', 'zorderz' ),
			'Working…' => __( 'Working…', 'zorderz' ),
			'That did not work. Try again.' => __( 'That did not work. Try again.', 'zorderz' ),
			'That did not work. The list was loaded again.' => __( 'That did not work. The list was loaded again.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Install %s' => __( 'Install %s', 'zorderz' ),
			'Mark as read' => __( 'Mark as read', 'zorderz' ),
			'Have the rows been checked against those lines? This notice goes until the job’s notes change.' => __( 'Have the rows been checked against those lines? This notice goes until the job’s notes change.', 'zorderz' ),
			'Yes, it is read' => __( 'Yes, it is read', 'zorderz' ),
			'Note:' => __( 'Note:', 'zorderz' ),
			'Open this job once, here in Prep, so that its lead and its measurements are found. Then load the list again.' => __( 'Open this job once, here in Prep, so that its lead and its measurements are found. Then load the list again.', 'zorderz' ),
			'Prep has not read this job as it stands now. Open the job once before you release it, so that what Prep reads is checked too.' => __( 'Prep has not read this job as it stands now. Open the job once before you release it, so that what Prep reads is checked too.', 'zorderz' ),
			'Release to the shop' => __( 'Release to the shop', 'zorderz' ),
			'The shop will get this job as Prep reads it from the notes, with these differences as they stand. Release it?' => __( 'The shop will get this job as Prep reads it from the notes, with these differences as they stand. Release it?', 'zorderz' ),
			'Yes, release it' => __( 'Yes, release it', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Released by %1$s on %2$s.' => __( 'Released by %1$s on %2$s.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Released by %s.' => __( 'Released by %s.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Released on %s.' => __( 'Released on %s.', 'zorderz' ),
			'Released.' => __( 'Released.', 'zorderz' ),
			'If anything about it changes, it waits again.' => __( 'If anything about it changes, it waits again.', 'zorderz' ),
			'Take back' => __( 'Take back', 'zorderz' ),
			'This job will wait for the office again. Take the release back?' => __( 'This job will wait for the office again. Take the release back?', 'zorderz' ),
			'Yes, take it back' => __( 'Yes, take it back', 'zorderz' ),
			'A job that waits is hidden from the shop.' => __( 'A job that waits is hidden from the shop.', 'zorderz' ),
			'Hiding is off: the shop sees every job, matched or not.' => __( 'Hiding is off: the shop sees every job, matched or not.', 'zorderz' ),
			'The shop will see every job again, matched or not. Turn the hiding off?' => __( 'The shop will see every job again, matched or not. Turn the hiding off?', 'zorderz' ),
			'No job is waiting now. From now on a job that does not match stays out of the shop’s list until it matches or you release it. Turn the hiding on?' => __( 'No job is waiting now. From now on a job that does not match stays out of the shop’s list until it matches or you release it. Turn the hiding on?', 'zorderz' ),
			'One job will leave the shop’s list until it matches or you release it. Turn the hiding on?' => __( 'One job will leave the shop’s list until it matches or you release it. Turn the hiding on?', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s jobs will leave the shop’s list until they match or you release them. Turn the hiding on?' => __( '%s jobs will leave the shop’s list until they match or you release them. Turn the hiding on?', 'zorderz' ),
			'Show every job to the shop' => __( 'Show every job to the shop', 'zorderz' ),
			'Hide waiting jobs from the shop' => __( 'Hide waiting jobs from the shop', 'zorderz' ),
			'Yes, show every job' => __( 'Yes, show every job', 'zorderz' ),
			'Yes, hide them' => __( 'Yes, hide them', 'zorderz' ),
			'Checked against billing' => __( 'Checked against billing', 'zorderz' ),
			'For the office' => __( 'For the office', 'zorderz' ),
			'Billing did not answer just now. A recent answer stands for a while; a job without one is not checked.' => __( 'Billing did not answer just now. A recent answer stands for a while; a job without one is not checked.', 'zorderz' ),
			'Hide details' => __( 'Hide details', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Details (%s)' => __( 'Details (%s)', 'zorderz' ),
			'Details' => __( 'Details', 'zorderz' ),
		);
	}
}
