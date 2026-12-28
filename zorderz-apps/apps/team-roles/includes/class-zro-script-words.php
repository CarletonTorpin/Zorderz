<?php
/**
 * The sentences of the vehicles' part of Team Roles (assets/vehicles.js), for a site in another language.
 *
 * The scripts carry every one of these in English and look a sentence up by its English words, so an English site sends
 * nothing. Where a translation says one another way, send() puts it into window.zroWords before the script runs.
 * tests/js/script-words.test.mjs keeps this list and the scripts equal.
 */

defined( 'ABSPATH' ) || exit;

final class ZRO_Script_Words {

	/** Give the script its sentences, those that the site says another way. */
	public static function send( string $handle ): void {
		$own = array_filter( self::all(), static function ( $said, $english ) {
			return is_string( $said ) && '' !== $said && $said !== $english;
		}, ARRAY_FILTER_USE_BOTH );
		if ( $own ) {
			wp_add_inline_script( $handle, 'window.zroWords = ' . wp_json_encode( $own, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	/** Every sentence: the English => the site's. */
	public static function all(): array {
		return array(
			// Vehicles and trailers.
			'Can' => __( 'Can', 'zorderz' ),
			'Can’t' => __( 'Can’t', 'zorderz' ),
			'By the rule' => __( 'By the rule', 'zorderz' ),
			'Truck' => __( 'Truck', 'zorderz' ),
			'Van' => __( 'Van', 'zorderz' ),
			'Car' => __( 'Car', 'zorderz' ),
			'Trailer' => __( 'Trailer', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Owners and administrators may take any. One assigned to someone is theirs alone. Otherwise a mark here decides, and with no mark, “%s” does.' => __( 'Owners and administrators may take any. One assigned to someone is theirs alone. Otherwise a mark here decides, and with no mark, “%s” does.', 'zorderz' ),
			'Owners and administrators may take any. One assigned to someone is theirs alone. Otherwise a mark here decides. With no mark, nobody else may take it.' => __( 'Owners and administrators may take any. One assigned to someone is theirs alone. Otherwise a mark here decides. With no mark, nobody else may take it.', 'zorderz' ),
			'Vehicles and trailers' => __( 'Vehicles and trailers', 'zorderz' ),
			'May take it' => __( 'May take it', 'zorderz' ),
			'May not' => __( 'May not', 'zorderz' ),
			'May take it.' => __( 'May take it.', 'zorderz' ),
			'May not take it.' => __( 'May not take it.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s (off the list)' => __( '%s (off the list)', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s (off)' => __( '%s (off)', 'zorderz' ),
			'Kind' => __( 'Kind', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Name (“%s” always comes first)' => __( 'Name (“%s” always comes first)', 'zorderz' ),
			'For example: big trailer' => __( 'For example: big trailer', 'zorderz' ),
			'Name' => __( 'Name', 'zorderz' ),
			'For example: White truck' => __( 'For example: White truck', 'zorderz' ),
			'Name painted on it' => __( 'Name painted on it', 'zorderz' ),
			'Leave empty for none' => __( 'Leave empty for none', 'zorderz' ),
			'Length with the tongue, in meters' => __( 'Length with the tongue, in meters', 'zorderz' ),
			'Length with the tongue, in feet' => __( 'Length with the tongue, in feet', 'zorderz' ),
			'Not known' => __( 'Not known', 'zorderz' ),
			'Assigned to' => __( 'Assigned to', 'zorderz' ),
			'Nobody (anyone allowed may take it)' => __( 'Nobody (anyone allowed may take it)', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s (not on the team now)' => __( '%s (not on the team now)', 'zorderz' ),
			'Someone' => __( 'Someone', 'zorderz' ),
			'In use (off: the Route Planner does not offer it)' => __( 'In use (off: the Route Planner does not offer it)', 'zorderz' ),
			'On the list (off: nobody may take it)' => __( 'On the list (off: nobody may take it)', 'zorderz' ),
			'Only people marked Can for it' => __( 'Only people marked Can for it', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Anyone marked Can for “%s”' => __( 'Anyone marked Can for “%s”', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Add the ability “%s” and use it' => __( 'Add the ability “%s” and use it', 'zorderz' ),
			'Assigned to someone: only they and the administrators may take it, even while they are learning; marks on their page do not apply to it. Not assigned: a mark on a person’s page decides. Names can change any time; marks and history stay.' => __( 'Assigned to someone: only they and the administrators may take it, even while they are learning; marks on their page do not apply to it. Not assigned: a mark on a person’s page decides. Names can change any time; marks and history stay.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'assigned to %s' => __( 'assigned to %s', 'zorderz' ),
			'not assigned' => __( 'not assigned', 'zorderz' ),
			'Edit' => __( 'Edit', 'zorderz' ),
			'None yet. Add the first one below.' => __( 'None yet. Add the first one below.', 'zorderz' ),
			'Who may take one that is not assigned, with no mark of their own' => __( 'Who may take one that is not assigned, with no mark of their own', 'zorderz' ),
			'Add a vehicle or trailer' => __( 'Add a vehicle or trailer', 'zorderz' ),
			'Add' => __( 'Add', 'zorderz' ),
			'assigned to you' => __( 'assigned to you', 'zorderz' ),
			'assigned to someone' => __( 'assigned to someone', 'zorderz' ),
			'Privacy View: the company’s list is to look at, and whoever has a vehicle is “someone”. Below are your own test vehicles. Nobody on the team sees them, and the Route Planner offers you the trailers among them for test records.' => __( 'Privacy View: the company’s list is to look at, and whoever has a vehicle is “someone”. Below are your own test vehicles. Nobody on the team sees them, and the Route Planner offers you the trailers among them for test records.', 'zorderz' ),
			'The company has no vehicles on the list.' => __( 'The company has no vehicles on the list.', 'zorderz' ),
			'Your test vehicles' => __( 'Your test vehicles', 'zorderz' ),
			'Remove' => __( 'Remove', 'zorderz' ),
			'None yet.' => __( 'None yet.', 'zorderz' ),
			'Add a test vehicle' => __( 'Add a test vehicle', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'You have %s test vehicles, the most there can be. Remove one to add another.' => __( 'You have %s test vehicles, the most there can be. Remove one to add another.', 'zorderz' ),
			'Done' => __( 'Done', 'zorderz' ),
			'Saved.' => __( 'Saved.', 'zorderz' ),
			'Give it a name.' => __( 'Give it a name.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Key: %s (never changes).' => __( 'Key: %s (never changes).', 'zorderz' ),
			'Save' => __( 'Save', 'zorderz' ),
			'Back' => __( 'Back', 'zorderz' ),
		);
	}
}
