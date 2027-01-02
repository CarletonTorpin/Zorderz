<?php
/**
 * The sentences of Estimates' scripts that can speak another language: a document's own changes (assets/js/doc-changes.js),
 * measurements added later (measurements.js), the owner's lists (book.js), New estimate (new.js, with easy.js, reading.js,
 * change.js, and many.js), and the paper sale form (sale-form.js).
 *
 * The scripts carry every one of these in English and look a sentence up by its English words, so an English site sends
 * nothing. Where a translation says one another way, send() puts it into window.zestWords before the script runs.
 * tests/js/script-words.test.mjs keeps this list and the scripts equal.
 */

defined( 'ABSPATH' ) || exit;

final class ZEST_Script_Words {

	/** Give the script its sentences, those that the site says another way. */
	public static function send( string $handle ): void {
		$own = array_filter( self::all(), static function ( $said, $english ) {
			return is_string( $said ) && '' !== $said && $said !== $english;
		}, ARRAY_FILTER_USE_BOTH );
		if ( $own ) {
			wp_add_inline_script( $handle, 'window.zestWords = ' . wp_json_encode( $own, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	/** Every sentence: the English => the site's. */
	public static function all(): array {
		return array(
			// Add measurements.
			'Looking for its lead in the CRM…' => __( 'Looking for its lead in the CRM…', 'zorderz' ),
			'Its lead in the CRM' => __( 'Its lead in the CRM', 'zorderz' ),
			'Make its lead now' => __( 'Make its lead now', 'zorderz' ),
			'Type or say the measurements' => __( 'Type or say the measurements', 'zorderz' ),
			'Photos of a note' => __( 'Photos of a note', 'zorderz' ),
			'1 photo chosen' => __( '1 photo chosen', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s photos chosen' => __( '%s photos chosen', 'zorderz' ),
			'See it first' => __( 'See it first', 'zorderz' ),
			'Type the measurements, or choose a photo of them.' => __( 'Type the measurements, or choose a photo of them.', 'zorderz' ),
			'Reading…' => __( 'Reading…', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Sending photo %1$s of %2$s…' => __( 'Sending photo %1$s of %2$s…', 'zorderz' ),
			'The photo could not be read.' => __( 'The photo could not be read.', 'zorderz' ),
			'Reading the photos…' => __( 'Reading the photos…', 'zorderz' ),
			'This goes on the lead' => __( 'This goes on the lead', 'zorderz' ),
			'Add to the lead' => __( 'Add to the lead', 'zorderz' ),
			'Choose the lead above first.' => __( 'Choose the lead above first.', 'zorderz' ),
			'The words changed. Look at it again, then add it.' => __( 'The words changed. Look at it again, then add it.', 'zorderz' ),
			// A document's changes, and the sizes a raised count asks for.
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Line %1$s (%2$s): %3$s to %4$s.' => __( 'Line %1$s (%2$s): %3$s to %4$s.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Line %1$s: %2$s to %3$s.' => __( 'Line %1$s: %2$s to %3$s.', 'zorderz' ),
			'What size is the extra one?' => __( 'What size is the extra one?', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'What sizes are the %s extra ones?' => __( 'What sizes are the %s extra ones?', 'zorderz' ),
			'Width' => __( 'Width', 'zorderz' ),
			'Height' => __( 'Height', 'zorderz' ),
			'same' => __( 'same', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s in inches, all %2$s extra pieces, line %3$s' => __( '%1$s in inches, all %2$s extra pieces, line %3$s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s in inches, extra piece %2$s, line %3$s' => __( '%1$s in inches, extra piece %2$s, line %3$s', 'zorderz' ),
			'in' => __( 'in', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'More than %s at once: raise it in smaller steps to give sizes.' => __( 'More than %s at once: raise it in smaller steps to give sizes.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'One size for all %s, in inches. Different sizes? Raise the count in smaller steps.' => __( 'One size for all %s, in inches. Different sizes? Raise the count in smaller steps.', 'zorderz' ),
			'An empty row is the same size as the one above.' => __( 'An empty row is the same size as the one above.', 'zorderz' ),
			'Inches. For a round piece, its diameter in both.' => __( 'Inches. For a round piece, its diameter in both.', 'zorderz' ),
			'Not measured yet' => __( 'Not measured yet', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Line %1$s: give the size in inches, from %2$s to %3$s, or tick "Not measured yet".' => __( 'Line %1$s: give the size in inches, from %2$s to %3$s, or tick "Not measured yet".', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s has one price for everything in it. When what is in it changes, that price is worked out again with the save.' => __( '%s has one price for everything in it. When what is in it changes, that price is worked out again with the save.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Line %1$s (%2$s): its price is worked out again: %3$s to %4$s.' => __( 'Line %1$s (%2$s): its price is worked out again: %3$s to %4$s.', 'zorderz' ),
			'Changes made in the app' => __( 'Changes made in the app', 'zorderz' ),
			'Changes' => __( 'Changes', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Why: %s' => __( 'Why: %s', 'zorderz' ),
			'Changes made in the billing system itself' => __( 'Changes made in the billing system itself', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Noticed %s' => __( 'Noticed %s', 'zorderz' ),
			'The CRM does not have one change made to this invoice.' => __( 'The CRM does not have one change made to this invoice.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'The CRM does not have %s changes made to this invoice.' => __( 'The CRM does not have %s changes made to this invoice.', 'zorderz' ),
			'The CRM does not have one change made to this estimate.' => __( 'The CRM does not have one change made to this estimate.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'The CRM does not have %s changes made to this estimate.' => __( 'The CRM does not have %s changes made to this estimate.', 'zorderz' ),
			'Tell the CRM again' => __( 'Tell the CRM again', 'zorderz' ),
			'Telling the CRM…' => __( 'Telling the CRM…', 'zorderz' ),
			'That did not work. Try again in a minute.' => __( 'That did not work. Try again in a minute.', 'zorderz' ),
			// The owner's lists of estimates and invoices.
			'This list needs a newer Zorderz theme. Reload the app.' => __( 'This list needs a newer Zorderz theme. Reload the app.', 'zorderz' ),
			'Entered by' => __( 'Entered by', 'zorderz' ),
			'entered' => __( 'entered', 'zorderz' ),
			'Salesperson or territory:' => __( 'Salesperson or territory:', 'zorderz' ),
			'per billing' => __( 'per billing', 'zorderz' ),
			'Salesperson' => __( 'Salesperson', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'+%s more' => __( '+%s more', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'matching “%s”' => __( 'matching “%s”', 'zorderz' ),
			'Open' => __( 'Open', 'zorderz' ),
			'Follow up' => __( 'Follow up', 'zorderz' ),
			'Accepted' => __( 'Accepted', 'zorderz' ),
			'Needs pricing' => __( 'Needs pricing', 'zorderz' ),
			'Declined' => __( 'Declined', 'zorderz' ),
			'Said yes' => __( 'Said yes', 'zorderz' ),
			'Said no' => __( 'Said no', 'zorderz' ),
			'Off the lists' => __( 'Off the lists', 'zorderz' ),
			'Name or number' => __( 'Name or number', 'zorderz' ),
			'Resting' => __( 'Resting', 'zorderz' ),
			'All recent' => __( 'All recent', 'zorderz' ),
			'No price' => __( 'No price', 'zorderz' ),
			'Estimate' => __( 'Estimate', 'zorderz' ),
			'no number yet' => __( 'no number yet', 'zorderz' ),
			'made in billing' => __( 'made in billing', 'zorderz' ),
			'an earlier version' => __( 'an earlier version', 'zorderz' ),
			'Not in billing' => __( 'Not in billing', 'zorderz' ),
			'Each estimate is counted once. Left out:' => __( 'Each estimate is counted once. Left out:', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s accepted or invoiced' => __( '%s accepted or invoiced', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s deleted or archived in the billing system' => __( '%s deleted or archived in the billing system', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s the billing system has not taken' => __( '%s the billing system has not taken', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimate is not in the billing system' => __( '%s estimate is not in the billing system', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimates are not in the billing system' => __( '%s estimates are not in the billing system', 'zorderz' ),
			'Not taken by the billing system when made, so in no figure here. Open one and approve it to try again.' => __( 'Not taken by the billing system when made, so in no figure here. Open one and approve it to try again.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimate' => __( '%s estimate', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimates' => __( '%s estimates', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s viewed by the customer' => __( '%s viewed by the customer', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s not sent yet' => __( '%s not sent yet', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s resting, not counted here' => __( '%s resting, not counted here', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s open estimate' => __( '%s open estimate', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s open estimates' => __( '%s open estimates', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimate needs a price' => __( '%s estimate needs a price', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimates need a price' => __( '%s estimates need a price', 'zorderz' ),
			'Press one to price it.' => __( 'Press one to price it.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s accepted estimate' => __( '%s accepted estimate', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s accepted estimates' => __( '%s accepted estimates', 'zorderz' ),
			'not invoiced yet' => __( 'not invoiced yet', 'zorderz' ),
			'Among the most recent estimates.' => __( 'Among the most recent estimates.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'The %s most recent' => __( 'The %s most recent', 'zorderz' ),
			'any status, everyone\'s' => __( 'any status, everyone\'s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'under %s' => __( 'under %s', 'zorderz' ),
			'Counted from the newest open estimates. Older ones are not listed.' => __( 'Counted from the newest open estimates. Older ones are not listed.', 'zorderz' ),
			'Estimates made in the billing system itself are not in this list: this site\'s copy of them could not be read just now.' => __( 'Estimates made in the billing system itself are not in this list: this site\'s copy of them could not be read just now.', 'zorderz' ),
			'Estimates made in the billing system itself are not in this list yet: this site keeps no copy of them. The Chat app keeps one once it has read the billing system\'s history (Zorderz → Settings, Stored-data ledger).' => __( 'Estimates made in the billing system itself are not in this list yet: this site keeps no copy of them. The Chat app keeps one once it has read the billing system\'s history (Zorderz → Settings, Stored-data ledger).', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s estimate here was made in the billing system, not in this app (those of the last %2$s months).' => __( '%1$s estimate here was made in the billing system, not in this app (those of the last %2$s months).', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s estimates here were made in the billing system, not in this app (those of the last %2$s months).' => __( '%1$s estimates here were made in the billing system, not in this app (those of the last %2$s months).', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimate here was made in the billing system, not in this app.' => __( '%s estimate here was made in the billing system, not in this app.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimates here were made in the billing system, not in this app.' => __( '%s estimates here were made in the billing system, not in this app.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Estimates made there come from this site\'s copy, last updated %s.' => __( 'Estimates made there come from this site\'s copy, last updated %s.', 'zorderz' ),
			'Estimates made there come from this site\'s copy.' => __( 'Estimates made there come from this site\'s copy.', 'zorderz' ),
			'Estimates made in the billing system come from this site\'s copy, last updated %s.' => __( 'Estimates made in the billing system come from this site\'s copy, last updated %s.', 'zorderz' ),
			'Estimates made in the billing system come from this site\'s copy.' => __( 'Estimates made in the billing system come from this site\'s copy.', 'zorderz' ),
			'There are more open ones there than fit here: these are the newest.' => __( 'There are more open ones there than fit here: these are the newest.', 'zorderz' ),
			'Owed' => __( 'Owed', 'zorderz' ),
			'Nothing paid' => __( 'Nothing paid', 'zorderz' ),
			'Deposit paid' => __( 'Deposit paid', 'zorderz' ),
			'Part paid' => __( 'Part paid', 'zorderz' ),
			'Overdue' => __( 'Overdue', 'zorderz' ),
			'Paid' => __( 'Paid', 'zorderz' ),
			'Drafts' => __( 'Drafts', 'zorderz' ),
			'All' => __( 'All', 'zorderz' ),
			'Not sent yet' => __( 'Not sent yet', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Paid in full on %s' => __( 'Paid in full on %s', 'zorderz' ),
			'Paid in full' => __( 'Paid in full', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Nothing owed on %s' => __( 'Nothing owed on %s', 'zorderz' ),
			'Nothing owed' => __( 'Nothing owed', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Deposit paid %1$s (%2$s)' => __( 'Deposit paid %1$s (%2$s)', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Paid %1$s (%2$s)' => __( 'Paid %1$s (%2$s)', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s owed' => __( '%s owed', 'zorderz' ),
			'Nothing paid yet' => __( 'Nothing paid yet', 'zorderz' ),
			'Viewed' => __( 'Viewed', 'zorderz' ),
			'Sent' => __( 'Sent', 'zorderz' ),
			'Draft' => __( 'Draft', 'zorderz' ),
			'Invoice' => __( 'Invoice', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Was due %s' => __( 'Was due %s', 'zorderz' ),
			'Document desk' => __( 'Document desk', 'zorderz' ),
			'The Document desk\'s invoices could not be read just now, so they are not in this list or its totals. Press Refresh.' => __( 'The Document desk\'s invoices could not be read just now, so they are not in this list or its totals. Press Refresh.', 'zorderz' ),
			'Invoices made at the Document desk are not in this list or its totals: the desk is off, or this account does not use it.' => __( 'Invoices made at the Document desk are not in this list or its totals: the desk is off, or this account does not use it.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s invoice here was made at the Document desk and is not in this site\'s copy of the billing system yet.' => __( '%s invoice here was made at the Document desk and is not in this site\'s copy of the billing system yet.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s invoices here were made at the Document desk and are not in this site\'s copy of the billing system yet.' => __( '%s invoices here were made at the Document desk and are not in this site\'s copy of the billing system yet.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s invoice here was made at the Document desk.' => __( '%s invoice here was made at the Document desk.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s invoices here were made at the Document desk.' => __( '%s invoices here were made at the Document desk.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s invoice of the Document desk could not be checked just now and is left out.' => __( '%s invoice of the Document desk could not be checked just now and is left out.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s invoices of the Document desk could not be checked just now and are left out.' => __( '%s invoices of the Document desk could not be checked just now and are left out.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s with a deposit paid' => __( '%s with a deposit paid', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s part paid' => __( '%s part paid', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s overdue (%2$s)' => __( '%1$s overdue (%2$s)', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'At least %1$s invoice owes %2$s' => __( 'At least %1$s invoice owes %2$s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'At least %1$s invoices owe %2$s' => __( 'At least %1$s invoices owe %2$s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s invoice owes %2$s' => __( '%1$s invoice owes %2$s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s invoices owe %2$s' => __( '%1$s invoices owe %2$s', 'zorderz' ),
			'Refresh did not get through just now: this is the list from before.' => __( 'Refresh did not get through just now: this is the list from before.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'From this site\'s copy of the billing system, last updated %s.' => __( 'From this site\'s copy of the billing system, last updated %s.', 'zorderz' ),
			'From this site\'s copy of the billing system.' => __( 'From this site\'s copy of the billing system.', 'zorderz' ),
			'Only the invoices made in this app: this site keeps no copy of the billing system\'s yet.' => __( 'Only the invoices made in this app: this site keeps no copy of the billing system\'s yet.', 'zorderz' ),
			'Invoices from the last 13 months, and older ones that still owe money.' => __( 'Invoices from the last 13 months, and older ones that still owe money.', 'zorderz' ),
			'There are more than fit here: the oldest are not listed.' => __( 'There are more than fit here: the oldest are not listed.', 'zorderz' ),
			'There are more than fit here: the oldest paid ones are not listed.' => __( 'There are more than fit here: the oldest paid ones are not listed.', 'zorderz' ),
			'The salesperson, place and item come from the Charts app\'s copy, which is not on this site.' => __( 'The salesperson, place and item come from the Charts app\'s copy, which is not on this site.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Nothing matches “%1$s” under %2$s.' => __( 'Nothing matches “%1$s” under %2$s.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Nothing under %s.' => __( 'Nothing under %s.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Show %1$s more (%2$s left)' => __( 'Show %1$s more (%2$s left)', 'zorderz' ),
			'Loading…' => __( 'Loading…', 'zorderz' ),
			'The list could not be loaded.' => __( 'The list could not be loaded.', 'zorderz' ),
			'The connection dropped.' => __( 'The connection dropped.', 'zorderz' ),
			'Try again' => __( 'Try again', 'zorderz' ),
			'Refresh' => __( 'Refresh', 'zorderz' ),
			'Show' => __( 'Show', 'zorderz' ),
			'Find a name, number, salesperson or place' => __( 'Find a name, number, salesperson or place', 'zorderz' ),
			'No open estimates.' => __( 'No open estimates.', 'zorderz' ),
			'New estimate' => __( 'New estimate', 'zorderz' ),
			'No invoices yet. Once a job is done, "Make the invoice" puts it here.' => __( 'No invoices yet. Once a job is done, "Make the invoice" puts it here.', 'zorderz' ),
			'No invoices yet.' => __( 'No invoices yet.', 'zorderz' ),
			'The invoice list could not be read just now. Press Refresh. An invoice can still be opened by its number under Documents.' => __( 'The invoice list could not be read just now. Press Refresh. An invoice can still be opened by its number under Documents.', 'zorderz' ),
			'This site keeps no copy of the billing system\'s invoices yet. The Chat app keeps one once it has read the billing system\'s history (Zorderz → Settings, Stored-data ledger). An invoice can be opened by its number under Documents.' => __( 'This site keeps no copy of the billing system\'s invoices yet. The Chat app keeps one once it has read the billing system\'s history (Zorderz → Settings, Stored-data ledger). An invoice can be opened by its number under Documents.', 'zorderz' ),
			// New estimate.
			/* translators: the words %s stands for are put in by the page */
			'For %s' => __( 'For %s', 'zorderz' ),
			/* translators: %s: a customer's name and street */
			'For %s. What will you do, and what does it cost?' => __( 'For %s. What will you do, and what does it cost?', 'zorderz' ),
			/* translators: %s: a customer's name and street */
			'The invoice for %s. What did you do, and what does it cost?' => __( 'The invoice for %s. What did you do, and what does it cost?', 'zorderz' ),
			'Somebody else' => __( 'Somebody else', 'zorderz' ),
			'Change' => __( 'Change', 'zorderz' ),
			'Read the change' => __( 'Read the change', 'zorderz' ),
			'One that only your billing system has is changed under Documents. Read here, this becomes a new estimate with that number as its reference.' => __( 'One that only your billing system has is changed under Documents. Read here, this becomes a new estimate with that number as its reference.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Estimate #%s' => __( 'Estimate #%s', 'zorderz' ),
			'no price yet' => __( 'no price yet', 'zorderz' ),
			'Prices are hidden from you. Change its lines on the estimate itself.' => __( 'Prices are hidden from you. Change its lines on the estimate itself.', 'zorderz' ),
			'What you give here becomes its lines.' => __( 'What you give here becomes its lines.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'What to do with estimate #%s' => __( 'What to do with estimate #%s', 'zorderz' ),
			'Change it as I say here' => __( 'Change it as I say here', 'zorderz' ),
			'Put new lines in place of the ones it has' => __( 'Put new lines in place of the ones it has', 'zorderz' ),
			'Type what the estimate is for.' => __( 'Type what the estimate is for.', 'zorderz' ),
			'Type or say what the estimate is for, or choose a photo of a note.' => __( 'Type or say what the estimate is for, or choose a photo of a note.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Looking for estimate #%s…' => __( 'Looking for estimate #%s…', 'zorderz' ),
			'Take the number out to make a new estimate.' => __( 'Take the number out to make a new estimate.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'This looks like %s estimates. Read them one by one?' => __( 'This looks like %s estimates. Read them one by one?', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Yes, %s estimates' => __( 'Yes, %s estimates', 'zorderz' ),
			'No, it is one' => __( 'No, it is one', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Is this for estimate #%1$s (%2$s)?' => __( 'Is this for estimate #%1$s (%2$s)?', 'zorderz' ),
			'Yes' => __( 'Yes', 'zorderz' ),
			'No, a new one' => __( 'No, a new one', 'zorderz' ),
			'Sending…' => __( 'Sending…', 'zorderz' ),
			'There is no connection. Your words are still here: try again when there is one.' => __( 'There is no connection. Your words are still here: try again when there is one.', 'zorderz' ),
			'It could not be read. Try again.' => __( 'It could not be read. Try again.', 'zorderz' ),
			'Reading what you gave…' => __( 'Reading what you gave…', 'zorderz' ),
			'Look it over' => __( 'Look it over', 'zorderz' ),
			'Put it aside' => __( 'Put it aside', 'zorderz' ),
			'This one could not be kept on the site. Leave it anyway?' => __( 'This one could not be kept on the site. Leave it anyway?', 'zorderz' ),
			'Yes, leave it' => __( 'Yes, leave it', 'zorderz' ),
			'Your last changes could not be kept on the site just now. Try again in a moment.' => __( 'Your last changes could not be kept on the site just now. Try again in a moment.', 'zorderz' ),
			'Customer' => __( 'Customer', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Your customer already: %s' => __( 'Your customer already: %s', 'zorderz' ),
			'Not them' => __( 'Not them', 'zorderz' ),
			'Name' => __( 'Name', 'zorderz' ),
			'Email' => __( 'Email', 'zorderz' ),
			'Phone' => __( 'Phone', 'zorderz' ),
			'Address' => __( 'Address', 'zorderz' ),
			'City' => __( 'City', 'zorderz' ),
			'State' => __( 'State', 'zorderz' ),
			'ZIP' => __( 'ZIP', 'zorderz' ),
			'On file' => __( 'On file', 'zorderz' ),
			'What is on file is kept for their salesperson. The estimate still goes to them.' => __( 'What is on file is kept for their salesperson. The estimate still goes to them.', 'zorderz' ),
			'Is this one of your customers?' => __( 'Is this one of your customers?', 'zorderz' ),
			'No, somebody new' => __( 'No, somebody new', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Is this for estimate #%1$s (%2$s)? It has no price yet.' => __( 'Is this for estimate #%1$s (%2$s)? It has no price yet.', 'zorderz' ),
			'Is this for one of this customer\'s estimates without a price?' => __( 'Is this for one of this customer\'s estimates without a price?', 'zorderz' ),
			'Yes, put it there' => __( 'Yes, put it there', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'These lines go in place of the ones on estimate #%s.' => __( 'These lines go in place of the ones on estimate #%s.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'It comes to %s now.' => __( 'It comes to %s now.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'These lines go on estimate #%s.' => __( 'These lines go on estimate #%s.', 'zorderz' ),
			'Make a new one instead' => __( 'Make a new one instead', 'zorderz' ),
			'CRM only:' => __( 'CRM only:', 'zorderz' ),
			'Team only:' => __( 'Team only:', 'zorderz' ),
			'1 line' => __( '1 line', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s lines' => __( '%s lines', 'zorderz' ),
			'Done' => __( 'Done', 'zorderz' ),
			'Change the lines' => __( 'Change the lines', 'zorderz' ),
			'There are no lines on it yet.' => __( 'There are no lines on it yet.', 'zorderz' ),
			'Add a line' => __( 'Add a line', 'zorderz' ),
			'Reword' => __( 'Reword', 'zorderz' ),
			'Quantity' => __( 'Quantity', 'zorderz' ),
			'Price' => __( 'Price', 'zorderz' ),
			'Size' => __( 'Size', 'zorderz' ),
			'Remove' => __( 'Remove', 'zorderz' ),
			'The new wording' => __( 'The new wording', 'zorderz' ),
			'The new quantity' => __( 'The new quantity', 'zorderz' ),
			'The new price' => __( 'The new price', 'zorderz' ),
			'Its size, for the team' => __( 'Its size, for the team', 'zorderz' ),
			'What is the line?' => __( 'What is the line?', 'zorderz' ),
			'Description' => __( 'Description', 'zorderz' ),
			'Price, or nothing for the one in your catalog' => __( 'Price, or nothing for the one in your catalog', 'zorderz' ),
			'Price of one' => __( 'Price of one', 'zorderz' ),
			'Cancel' => __( 'Cancel', 'zorderz' ),
			'Add it' => __( 'Add it', 'zorderz' ),
			'Use it' => __( 'Use it', 'zorderz' ),
			'The price does not look right.' => __( 'The price does not look right.', 'zorderz' ),
			'The quantity does not look right.' => __( 'The quantity does not look right.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Total %s' => __( 'Total %s', 'zorderz' ),
			'There was no answer just now, so prices and taxes were not worked out again. They are when you save.' => __( 'There was no answer just now, so prices and taxes were not worked out again. They are when you save.', 'zorderz' ),
			'Your business rounds its prices. Look at the total, then press again.' => __( 'Your business rounds its prices. Look at the total, then press again.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Also on it, as always: %s.' => __( 'Also on it, as always: %s.', 'zorderz' ),
			'Your business puts this on every estimate.' => __( 'Your business puts this on every estimate.', 'zorderz' ),
			'For another price, add a line of your own with this name.' => __( 'For another price, add a line of your own with this name.', 'zorderz' ),
			'The total is another one now. Look at it, then press again.' => __( 'The total is another one now. Look at it, then press again.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'To add one, put it on here and type its price. Or type the price after it, like "fix the stairs %s".' => __( 'To add one, put it on here and type its price. Or type the price after it, like "fix the stairs %s".', 'zorderz' ),
			'Type the price' => __( 'Type the price', 'zorderz' ),
			'Save without that line' => __( 'Save without that line', 'zorderz' ),
			'Save without those lines' => __( 'Save without those lines', 'zorderz' ),
			'It had no price.' => __( 'It had no price.', 'zorderz' ),
			/* translators: 1: a customer's name, 2: an estimate's number, 3: their phone number and address */
			'%1$s, from estimate #%2$s: %3$s' => __( '%1$s, from estimate #%2$s: %3$s', 'zorderz' ),
			'Use this' => __( 'Use this', 'zorderz' ),
			'Not on this estimate' => __( 'Not on this estimate', 'zorderz' ),
			'Put it on' => __( 'Put it on', 'zorderz' ),
			'Read it again' => __( 'Read it again', 'zorderz' ),
			'A word that helps, or nothing' => __( 'A word that helps, or nothing', 'zorderz' ),
			'A word that helps the reader' => __( 'A word that helps the reader', 'zorderz' ),
			'Reference' => __( 'Reference', 'zorderz' ),
			'Notes' => __( 'Notes', 'zorderz' ),
			'Reference and notes' => __( 'Reference and notes', 'zorderz' ),
			'Notes the customer reads' => __( 'Notes the customer reads', 'zorderz' ),
			'Whose estimate it is' => __( 'Whose estimate it is', 'zorderz' ),
			'Mine' => __( 'Mine', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Put it on #%s' => __( 'Put it on #%s', 'zorderz' ),
			'Send to billing' => __( 'Send to billing', 'zorderz' ),
			'Save the estimate' => __( 'Save the estimate', 'zorderz' ),
			'Nothing is sent to the customer before you approve it and send it.' => __( 'Nothing is sent to the customer before you approve it and send it.', 'zorderz' ),
			'No connection. Trying again…' => __( 'No connection. Trying again…', 'zorderz' ),
			'No answer came, so it may have been made. Look at Open before you press again.' => __( 'No answer came, so it may have been made. Look at Open before you press again.', 'zorderz' ),
			'It was not saved.' => __( 'It was not saved.', 'zorderz' ),
			'Finish the line you are changing first.' => __( 'Finish the line you are changing first.', 'zorderz' ),
			'Saving…' => __( 'Saving…', 'zorderz' ),
			'Save without prices' => __( 'Save without prices', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'The lines are on estimate #%s.' => __( 'The lines are on estimate #%s.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Estimate #%s is made.' => __( 'Estimate #%s is made.', 'zorderz' ),
			'Open it' => __( 'Open it', 'zorderz' ),
			'Check it, approve it, then send it.' => __( 'Check it, approve it, then send it.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s waiting' => __( '%s waiting', 'zorderz' ),
			'1 photo' => __( '1 photo', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s photos' => __( '%s photos', 'zorderz' ),
			'It could not be opened just now. Try again.' => __( 'It could not be opened just now. Try again.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'for #%s' => __( 'for #%s', 'zorderz' ),
			'Being read' => __( 'Being read', 'zorderz' ),
			'It could not be read' => __( 'It could not be read', 'zorderz' ),
			'Being saved' => __( 'Being saved', 'zorderz' ),
			'A change, ready to look at' => __( 'A change, ready to look at', 'zorderz' ),
			'Ready to look at' => __( 'Ready to look at', 'zorderz' ),
			'You can leave: it waits here for you.' => __( 'You can leave: it waits here for you.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'You made estimate #%s for them since.' => __( 'You made estimate #%s for them since.', 'zorderz' ),
			'Dismiss' => __( 'Dismiss', 'zorderz' ),
			'Put it away? No estimate was made from it.' => __( 'Put it away? No estimate was made from it.', 'zorderz' ),
			'Yes, put it away' => __( 'Yes, put it away', 'zorderz' ),
			// New estimate, for whoever works alone.
			'It is the customer' => __( 'It is the customer', 'zorderz' ),
			'Save and send it' => __( 'Save and send it', 'zorderz' ),
			'Make the invoice' => __( 'Make the invoice', 'zorderz' ),
			'Save for later' => __( 'Save for later', 'zorderz' ),
			'You see it once more before it goes.' => __( 'You see it once more before it goes.', 'zorderz' ),
			'You see the invoice before it goes.' => __( 'You see the invoice before it goes.', 'zorderz' ),
			'Say what it is for first.' => __( 'Say what it is for first.', 'zorderz' ),
			'Type what it costs first.' => __( 'Type what it costs first.', 'zorderz' ),
			'Type how many first.' => __( 'Type how many first.', 'zorderz' ),
			'Check it, then send it.' => __( 'Check it, then send it.', 'zorderz' ),
			'What you do most' => __( 'What you do most', 'zorderz' ),
			'What is it for?' => __( 'What is it for?', 'zorderz' ),
			'Fix the fence' => __( 'Fix the fence', 'zorderz' ),
			'What does one cost?' => __( 'What does one cost?', 'zorderz' ),
			'What does one hour cost?' => __( 'What does one hour cost?', 'zorderz' ),
			'What does one day cost?' => __( 'What does one day cost?', 'zorderz' ),
			'What does it cost?' => __( 'What does it cost?', 'zorderz' ),
			/* translators: %s: hours, square feet */
			'How many %s?' => __( 'How many %s?', 'zorderz' ),
			'Just one' => __( 'Just one', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s is the customer' => __( '%s is the customer', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Filled in from estimate #%s.' => __( 'Filled in from estimate #%s.', 'zorderz' ),
			'Filled in from an earlier visit.' => __( 'Filled in from an earlier visit.', 'zorderz' ),
			'Undo' => __( 'Undo', 'zorderz' ),
			'Somebody you wrote to before?' => __( 'Somebody you wrote to before?', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'You typed a tax of %1$s. What you charge is on it: %2$s.' => __( 'You typed a tax of %1$s. What you charge is on it: %2$s.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s (%2$s) is not on it yet.' => __( '%1$s (%2$s) is not on it yet.', 'zorderz' ),
			'Put it on my estimates' => __( 'Put it on my estimates', 'zorderz' ),
			'You wrote "plus tax". How much is it, in percent?' => __( 'You wrote "plus tax". How much is it, in percent?', 'zorderz' ),
			'How much is the tax, in percent?' => __( 'How much is the tax, in percent?', 'zorderz' ),
			'Type a number like 8 or 8.25.' => __( 'Type a number like 8 or 8.25.', 'zorderz' ),
			'That did not save. Try again.' => __( 'That did not save. Try again.', 'zorderz' ),
			/* translators: %s: an amount of money, the number at the end of what was typed ("new bulb 8") */
			'It is %s' => __( 'It is %s', 'zorderz' ),
			'It is included' => __( 'It is included', 'zorderz' ),
			'Included' => __( 'Included', 'zorderz' ),
			'1 more is waiting' => __( '1 more is waiting', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s more are waiting' => __( '%s more are waiting', 'zorderz' ),
			// Photos on their way, and a reading that takes a while.
			'The photo could not be sent. Check the connection and try again.' => __( 'The photo could not be sent. Check the connection and try again.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Photo %s' => __( 'Photo %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Leave photo %s out' => __( 'Leave photo %s out', 'zorderz' ),
			'The photo could not be sent. Try again.' => __( 'The photo could not be sent. Try again.', 'zorderz' ),
			'Working out the prices…' => __( 'Working out the prices…', 'zorderz' ),
			'Waiting for the reader…' => __( 'Waiting for the reader…', 'zorderz' ),
			'There is no connection. What you gave is kept: it waits here when you are back.' => __( 'There is no connection. What you gave is kept: it waits here when you are back.', 'zorderz' ),
			'That reading is not here any more.' => __( 'That reading is not here any more.', 'zorderz' ),
			// A change said in words.
			'What changes on it?' => __( 'What changes on it?', 'zorderz' ),
			'Such as: make the lamps four, and take the delivery off' => __( 'Such as: make the lamps four, and take the delivery off', 'zorderz' ),
			'See the change first' => __( 'See the change first', 'zorderz' ),
			'Say what changes, or choose a photo of a note.' => __( 'Say what changes, or choose a photo of a note.', 'zorderz' ),
			'You have changes to the lines that are not saved. Save them first.' => __( 'You have changes to the lines that are not saved. Save them first.', 'zorderz' ),
			'This changes nothing on the lines' => __( 'This changes nothing on the lines', 'zorderz' ),
			'This is what changes' => __( 'This is what changes', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'It still comes to %s' => __( 'It still comes to %s', 'zorderz' ),
			'All the lines as they will be' => __( 'All the lines as they will be', 'zorderz' ),
			'Make this change' => __( 'Make this change', 'zorderz' ),
			'Say it another way' => __( 'Say it another way', 'zorderz' ),
			'Leave it as it is' => __( 'Leave it as it is', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Estimate #%s is changed.' => __( 'Estimate #%s is changed.', 'zorderz' ),
			'Nothing was changed.' => __( 'Nothing was changed.', 'zorderz' ),
			// Several estimates in one text.
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Sending estimate %1$s of %2$s…' => __( 'Sending estimate %1$s of %2$s…', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Estimate #%s was not read' => __( 'Estimate #%s was not read', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'At most %1$s are read at a time. The other %2$s are still in the box: press again for them.' => __( 'At most %1$s are read at a time. The other %2$s are still in the box: press again for them.', 'zorderz' ),
			'One part was not read' => __( 'One part was not read', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s estimates together' => __( '%s estimates together', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s of %2$s read' => __( '%1$s of %2$s read', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'New, with #%s as its reference' => __( 'New, with #%s as its reference', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Make all %s' => __( 'Make all %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Make these %s estimates now?' => __( 'Make these %s estimates now?', 'zorderz' ),
			'One you have not looked at.' => __( 'One you have not looked at.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s you have not looked at.' => __( '%s you have not looked at.', 'zorderz' ),
			'Nothing is sent to a customer.' => __( 'Nothing is sent to a customer.', 'zorderz' ),
			'Your photos go with them: afterwards you tap which one belongs to which.' => __( 'Your photos go with them: afterwards you tap which one belongs to which.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Photos for this estimate: %1$s of %2$s selected' => __( 'Photos for this estimate: %1$s of %2$s selected', 'zorderz' ),
			'Tap a photo to put it on this estimate, or to take it off. It is for your team: the customer does not see it.' => __( 'Tap a photo to put it on this estimate, or to take it off. It is for your team: the customer does not see it.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Photo %s, on another estimate' => __( 'Photo %s, on another estimate', 'zorderz' ),
			'Read its photos too' => __( 'Read its photos too', 'zorderz' ),
			'Read this one again, its words together with its photos? What was changed on it since it was read is replaced.' => __( 'Read this one again, its words together with its photos? What was changed on it since it was read is replaced.', 'zorderz' ),
			'Yes, read it again' => __( 'Yes, read it again', 'zorderz' ),
			'One photo is on none of them. Without an estimate it stays in your Media.' => __( 'One photo is on none of them. Without an estimate it stays in your Media.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s photos are on none of them. Without an estimate they stay in your Media.' => __( '%s photos are on none of them. Without an estimate they stay in your Media.', 'zorderz' ),
			'Yes, make them' => __( 'Yes, make them', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s of %2$s are made. They are on Open.' => __( '%1$s of %2$s are made. They are on Open.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Making estimate %1$s of %2$s…' => __( 'Making estimate %1$s of %2$s…', 'zorderz' ),
			'Open it to put that right.' => __( 'Open it to put that right.', 'zorderz' ),
			// New estimate.
			'email on file' => __( 'email on file', 'zorderz' ),
			'phone on file' => __( 'phone on file', 'zorderz' ),
			'Email, phone, and address' => __( 'Email, phone, and address', 'zorderz' ),
			// New estimate.
			'One customer has a name like this. See who' => __( 'One customer has a name like this. See who', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'%s customers have a name like this. See who' => __( '%s customers have a name like this. See who', 'zorderz' ),
			// The paper sale form.
			'Sale form' => __( 'Sale form', 'zorderz' ),
			'Filling in your form…' => __( 'Filling in your form…', 'zorderz' ),
			'Your form is filled in. Read it before anybody signs.' => __( 'Your form is filled in. Read it before anybody signs.', 'zorderz' ),
			'Print' => __( 'Print', 'zorderz' ),
			'Open it to print' => __( 'Open it to print', 'zorderz' ),
			'Save PDF' => __( 'Save PDF', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'These boxes were left for the pen, because the words do not fit or the box is not on the form: %s.' => __( 'These boxes were left for the pen, because the words do not fit or the box is not on the form: %s.', 'zorderz' ),
			'Your form could not be filled in on this device. This is the plain sheet.' => __( 'Your form could not be filled in on this device. This is the plain sheet.', 'zorderz' ),
			'Signing day' => __( 'Signing day', 'zorderz' ),
			'Last day to cancel' => __( 'Last day to cancel', 'zorderz' ),
			'Country' => __( 'Country', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Line %s' => __( 'Line %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'quantity %s' => __( 'quantity %s', 'zorderz' ),
			'Contract price' => __( 'Contract price', 'zorderz' ),
			'Down payment' => __( 'Down payment', 'zorderz' ),
			'Final payment' => __( 'Final payment', 'zorderz' ),
			'Note' => __( 'Note', 'zorderz' ),
			'Print the sheet' => __( 'Print the sheet', 'zorderz' ),
			'This browser did not open the sheet. Allow windows of this site, then press again.' => __( 'This browser did not open the sheet. Allow windows of this site, then press again.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Sale form: contract price %s' => __( 'Sale form: contract price %s', 'zorderz' ),
			'The estimate has a line for money already paid or a deposit, so the contract price and the payments are left for you to write.' => __( 'The estimate has a line for money already paid or a deposit, so the contract price and the payments are left for you to write.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Fill in %s' => __( 'Fill in %s', 'zorderz' ),
			'Leave it for the pen' => __( 'Leave it for the pen', 'zorderz' ),
			'No down payment is set for this business, so it is left for you to write.' => __( 'No down payment is set for this business, so it is left for you to write.', 'zorderz' ),
			'Is any buyer 65 or older?' => __( 'Is any buyer 65 or older?', 'zorderz' ),
			'No' => __( 'No', 'zorderz' ),
			'Fill in the form' => __( 'Fill in the form', 'zorderz' ),
			'Close' => __( 'Close', 'zorderz' ),
			// New estimate.
			'It has no prices yet: put them on before it goes to the customer.' => __( 'It has no prices yet: put them on before it goes to the customer.', 'zorderz' ),
		);
	}
}
