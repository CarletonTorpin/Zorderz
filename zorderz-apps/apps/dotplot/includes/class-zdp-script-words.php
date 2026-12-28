<?php
/**
 * The sentences of Dot Plot's script (assets/js/widget.js), for a site in another language. The script carries each in
 * English and looks it up by its English words, so an English site sends nothing. tests/js/script-words.test.mjs keeps
 * this list and the script equal.
 *
 * @package Zorderz\DotPlot
 */

defined( 'ABSPATH' ) || exit;

final class ZDP_Script_Words {

	/** Those the site says another way: the English => the site's. */
	public static function own(): array {
		return array_filter( self::all(), static function ( $said, $english ) {
			return '' !== $said && $said !== $english;
		}, ARRAY_FILTER_USE_BOTH );
	}

	/** Every sentence: the English => the site's. */
	public static function all(): array {
		return array(
			'The server had a problem. Try again in a moment.' => __( 'The server had a problem. Try again in a moment.', 'zorderz' ),
			'No connection. Check your signal and try again.' => __( 'No connection. Check your signal and try again.', 'zorderz' ),
			'Loading…' => __( 'Loading…', 'zorderz' ),
			'All plots' => __( 'All plots', 'zorderz' ),
			'Try again' => __( 'Try again', 'zorderz' ),
			'No saved plots yet. Make one, look at it, and keep it if it shows something.' => __( 'No saved plots yet. Make one, look at it, and keep it if it shows something.', 'zorderz' ),
			'Nobody has saved a plot for the team yet. You can still make one to look at.' => __( 'Nobody has saved a plot for the team yet. You can still make one to look at.', 'zorderz' ),
			'New plot' => __( 'New plot', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'All %s plots' => __( 'All %s plots', 'zorderz' ),
			'There is nothing to plot yet. What a dot can mean comes from the apps: estimates, jobs, photos, hours. Switch one on and use it.' => __( 'There is nothing to plot yet. What a dot can mean comes from the apps: estimates, jobs, photos, hours. Switch one on and use it.', 'zorderz' ),
			'Dots, one a day' => __( 'Dots, one a day', 'zorderz' ),
			'The wait between the steps' => __( 'The wait between the steps', 'zorderz' ),
			'Darker for more' => __( 'Darker for more', 'zorderz' ),
			'A row is' => __( 'A row is', 'zorderz' ),
			'A dot means' => __( 'A dot means', 'zorderz' ),
			'Group the rows by' => __( 'Group the rows by', 'zorderz' ),
			'Nothing' => __( 'Nothing', 'zorderz' ),
			'And then by' => __( 'And then by', 'zorderz' ),
			'Sort the rows by' => __( 'Sort the rows by', 'zorderz' ),
			'Days' => __( 'Days', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'The last %s days' => __( 'The last %s days', 'zorderz' ),
			'From one date to another' => __( 'From one date to another', 'zorderz' ),
			'From' => __( 'From', 'zorderz' ),
			'To' => __( 'To', 'zorderz' ),
			'Draw it as' => __( 'Draw it as', 'zorderz' ),
			'Call it' => __( 'Call it', 'zorderz' ),
			'It names itself if you leave this empty' => __( 'It names itself if you leave this empty', 'zorderz' ),
			'Draw it' => __( 'Draw it', 'zorderz' ),
			'Save it for the team' => __( 'Save it for the team', 'zorderz' ),
			'Four steps are the most one plot can show.' => __( 'Four steps are the most one plot can show.', 'zorderz' ),
			'Three things are the most one plot can show, or four when they are steps of one thing.' => __( 'Three things are the most one plot can show, or four when they are steps of one thing.', 'zorderz' ),
			'Saved. Everybody who has Dot Plot can open it.' => __( 'Saved. Everybody who has Dot Plot can open it.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'It is asked again in %s minutes.' => __( 'It is asked again in %s minutes.', 'zorderz' ),
			'Ask it again now' => __( 'Ask it again now', 'zorderz' ),
			'Say what you want to see, or fill in the form' => __( 'Say what you want to see, or fill in the form', 'zorderz' ),
			'Each person’s estimates by day, grouped by role' => __( 'Each person’s estimates by day, grouped by role', 'zorderz' ),
			'Draw that' => __( 'Draw that', 'zorderz' ),
			'Speak' => __( 'Speak', 'zorderz' ),
			'Dot plot' => __( 'Dot plot', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s h %2$s min' => __( '%1$s h %2$s min', 'zorderz' ),
			'Nothing happened in these days.' => __( 'Nothing happened in these days.', 'zorderz' ),
			'Press a dot to read what it is.' => __( 'Press a dot to read what it is.', 'zorderz' ),
			'Change it' => __( 'Change it', 'zorderz' ),
			'Put it away' => __( 'Put it away', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s of %2$s rows, %3$s days' => __( '%1$s of %2$s rows, %3$s days', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s: %2$s on %3$s, and nothing after it for %4$s days' => __( '%1$s: %2$s on %3$s, and nothing after it for %4$s days', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s: %2$s days from “%3$s” to “%4$s”' => __( '%1$s: %2$s days from “%3$s” to “%4$s”', 'zorderz' ),
			'not shown' => __( 'not shown', 'zorderz' ),
			'waiting' => __( 'waiting', 'zorderz' ),
			'still waiting' => __( 'still waiting', 'zorderz' ),
			'the first in these days' => __( 'the first in these days', 'zorderz' ),
			'Put away.' => __( 'Put away.', 'zorderz' ),
			'Put this plot away?' => __( 'Put this plot away?', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'“%s” leaves everybody’s list. Nothing it shows is changed.' => __( '“%s” leaves everybody’s list. Nothing it shows is changed.', 'zorderz' ),
			'Keep it' => __( 'Keep it', 'zorderz' ),
		);
	}
}
