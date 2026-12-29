<?php
/**
 * The words on the Document desk's screens, for a site in another language.
 *
 * The screens (assets/js/desk.js) carry every one of these in English, so an English site sends nothing. Where the
 * site has a translation, ZEST_Desk::page_data() puts all() into window.zestDesk.words and the screens say these
 * instead. The keys and the English are the script's own (tests/js/desk-words.test.mjs keeps the two lists equal).
 *
 * Words in braces are filled in by the screens and stay as they are in a translation: {billing} is the connected
 * billing system's name ({Billing} where a sentence starts with it), {postcode} and {region} the business's own words for
 * them, and {phone} is shown as it stands (a person types it).
 */

defined( 'ABSPATH' ) || exit;

final class ZEST_Desk_Screen_Words {

	/** The words in the site's language, or an empty array when the site has none of its own for them. */
	public static function all(): array {
		return self::translated() ? self::table() : array();
	}

	/** Does this site say these words its own way: a translation of the text domain is loaded, or something changes its texts? */
	private static function translated(): bool {
		__( 'Document desk', 'zorderz' );   // WordPress loads a text domain when it is first asked for
		return ( function_exists( 'is_textdomain_loaded' ) && is_textdomain_loaded( 'zorderz' ) )
			|| ( function_exists( 'has_filter' ) && ( has_filter( 'gettext' ) || has_filter( 'gettext_zorderz' ) ) );
	}

	/** Every word by its key. */
	public static function table(): array {
		return array(
			// Shared.
			'billing' => __( 'the billing system', 'zorderz' ),
			'title' => __( 'Document desk', 'zorderz' ),
			'opening_desk' => __( 'Opening the desk…', 'zorderz' ),
			'opening' => __( 'Opening…', 'zorderz' ),
			'loading' => __( 'Loading…', 'zorderz' ),
			'not_set_up' => __( 'The desk is not set up yet. An administrator needs to finish its set-up before anyone can use it.', 'zorderz' ),
			'try_again' => __( 'Try again', 'zorderz' ),
			'back' => __( '‹ Back', 'zorderz' ),
			'back_to_list' => __( '‹ Back to the list', 'zorderz' ),
			'cancel' => __( 'Cancel', 'zorderz' ),
			'close' => __( 'Close', 'zorderz' ),
			'edit' => __( 'Edit', 'zorderz' ),
			'discard' => __( 'Discard', 'zorderz' ),
			'failed' => __( 'That did not work. Try again.', 'zorderz' ),
			'bad_answer' => __( 'The server sent something unexpected. Try again.', 'zorderz' ),
			'signed_out' => __( 'You are signed out or not allowed to do that. Reload the app and try again.', 'zorderz' ),
			'server_down' => __( 'The server had a problem.', 'zorderz' ),
			'too_slow' => __( 'The server took too long to answer.', 'zorderz' ),
			'no_line' => __( 'No connection, or the line dropped.', 'zorderz' ),
			/* translators: 1: a day, 2: a time */
			'day_at' => __( '%1$s at %2$s', 'zorderz' ),
			'no_name' => __( '(no name)', 'zorderz' ),
			/* translators: 1: a part of the form, 2: how many of its boxes are filled in */
			'with_count' => __( '%1$s (%2$s)', 'zorderz' ),
			/* translators: %s: its number */
			'estimate_n' => __( 'Estimate %s', 'zorderz' ),
			/* translators: %s: its number */
			'invoice_n' => __( 'Invoice %s', 'zorderz' ),

			// The list.
			'about' => __( 'Estimates and invoices made here go to the customer from the app.', 'zorderz' ),
			'about_billing' => __( 'Estimates and invoices made here go to the customer from the app, and on to {billing}.', 'zorderz' ),
			'tabs' => __( 'What to show', 'zorderz' ),
			'tab_estimate' => __( 'Estimates', 'zorderz' ),
			'tab_invoice' => __( 'Invoices', 'zorderz' ),
			'tab_earlier' => __( 'Earlier', 'zorderz' ),
			'mine_only' => __( 'Mine only', 'zorderz' ),
			'new_estimate' => __( 'New estimate', 'zorderz' ),
			'new_invoice' => __( 'New invoice', 'zorderz' ),
			'admin' => __( 'Admin', 'zorderz' ),
			'none_estimate' => __( 'No estimates here yet.', 'zorderz' ),
			'none_invoice' => __( 'No invoices here yet.', 'zorderz' ),
			'looking_further' => __( 'Looking further…', 'zorderz' ),
			'none_further' => __( 'Nothing of yours among the newest documents yet. Load more looks further back.', 'zorderz' ),
			'unchecked_one' => __( 'One document could not be checked just now and is not shown. Try again in a minute.', 'zorderz' ),
			/* translators: %s: how many */
			'unchecked_many' => __( '%s documents could not be checked just now and are not shown. Try again in a minute.', 'zorderz' ),
			'load_more' => __( 'Load more', 'zorderz' ),
			/* translators: %s: who made it */
			'row_by' => __( 'by %s', 'zorderz' ),
			/* translators: %s: a date */
			'row_due' => __( 'Due %s', 'zorderz' ),
			/* translators: 1: the amount paid, 2: the amount still due */
			'row_paid' => __( 'paid %1$s, due %2$s', 'zorderz' ),
			/* translators: %s: an amount of money */
			'row_owed' => __( '%s owed', 'zorderz' ),
			/* translators: %s: a person */
			'row_for' => __( 'For %s', 'zorderz' ),

			// The state of a document.
			'chip_void' => __( 'Void', 'zorderz' ),
			'chip_paid' => __( 'Paid', 'zorderz' ),
			'chip_part' => __( 'Part paid', 'zorderz' ),
			'chip_emailed' => __( 'Emailed', 'zorderz' ),
			'chip_draft' => __( 'Draft', 'zorderz' ),
			'chip_approved' => __( 'Approved', 'zorderz' ),
			'chip_changed' => __( 'Approved as sent; it has changed: check by hand', 'zorderz' ),
			'chip_viewed' => __( 'Viewed', 'zorderz' ),
			/* translators: %s: its number there */
			'chip_in_as' => __( 'In {billing} as #%s', 'zorderz' ),
			'chip_in' => __( 'In {billing}', 'zorderz' ),
			'chip_check' => __( 'Check by hand', 'zorderz' ),
			'chip_waiting' => __( 'Waiting for {billing}', 'zorderz' ),

			// The editor.
			/* translators: %s: its number */
			'edit_estimate' => __( 'Edit estimate %s', 'zorderz' ),
			/* translators: %s: its number */
			'edit_invoice' => __( 'Edit invoice %s', 'zorderz' ),
			/* translators: %s: its number */
			'from_estimate' => __( 'From estimate %s', 'zorderz' ),
			'leave_ask' => __( 'Leave without saving? What you typed stays on this device until you save it or press Discard.', 'zorderz' ),
			'leave_yes' => __( 'Leave', 'zorderz' ),
			'leave_no' => __( 'Keep editing', 'zorderz' ),
			'restored' => __( 'Restored what you had typed.', 'zorderz' ),
			'restored_stale' => __( 'Restored what you had typed. This document has been changed since; check it before saving.', 'zorderz' ),
			/* translators: %s: a document's number */
			'restored_maybe' => __( 'Restored what you had typed. This may already be saved as %s; look in the list first.', 'zorderz' ),
			/* translators: %s: a document's number */
			'restored_saved' => __( 'Restored what you had typed. It was already saved as %s.', 'zorderz' ),
			/* translators: %s: a person and their initials */
			'restored_for' => __( 'Who this is for was changed since your draft: now %s.', 'zorderz' ),
			'restored_nobody' => __( 'Who this is for was changed since your draft: now no salesperson.', 'zorderz' ),
			'start_from' => __( 'Start from estimate number', 'zorderz' ),
			'start_hint' => __( 'Fills in the customer and the lines from an estimate already in the app.', 'zorderz' ),
			'start_eg' => __( 'e.g. 1001', 'zorderz' ),
			'start_go' => __( 'Fill in', 'zorderz' ),
			'start_need' => __( 'Type the estimate number first.', 'zorderz' ),
			/* translators: %s: its number */
			'start_ask' => __( 'Replace what is typed with estimate #%s?', 'zorderz' ),
			'start_ask_this' => __( 'Replace what is typed with that estimate?', 'zorderz' ),
			'start_yes' => __( 'Replace', 'zorderz' ),
			/* translators: %s: its number */
			'start_done' => __( 'Filled in from estimate #%s. Check it before saving.', 'zorderz' ),
			'start_done_this' => __( 'Filled in from that estimate. Check it before saving.', 'zorderz' ),

			// The editor: the customer.
			'customer' => __( 'Customer', 'zorderz' ),
			'first' => __( 'First name', 'zorderz' ),
			'last' => __( 'Last name', 'zorderz' ),
			'company' => __( 'Company', 'zorderz' ),
			'email' => __( 'Email', 'zorderz' ),
			'email_hint_estimate' => __( 'Needed to email the estimate.', 'zorderz' ),
			'email_hint_invoice' => __( 'Needed to email the invoice.', 'zorderz' ),
			'phone' => __( 'Phone', 'zorderz' ),
			'more_phones' => __( 'More phones', 'zorderz' ),
			'phone_home' => __( 'Home phone', 'zorderz' ),
			'phone_work' => __( 'Work phone', 'zorderz' ),
			'fax' => __( 'Fax', 'zorderz' ),
			'tax_no' => __( 'Tax number', 'zorderz' ),
			'tax_no_hint' => __( 'The customer\'s own, when their paper has to carry it.', 'zorderz' ),
			'street' => __( 'Address line 1', 'zorderz' ),
			'street2' => __( 'Address line 2', 'zorderz' ),
			'street2_eg' => __( 'Apartment, unit or suite', 'zorderz' ),
			'city' => __( 'City', 'zorderz' ),
			'region' => __( '{region}', 'zorderz' ),
			'postcode' => __( '{postcode}', 'zorderz' ),
			'country' => __( 'Country', 'zorderz' ),
			'more' => __( 'More', 'zorderz' ),
			'ship_on' => __( 'Ship to a different address', 'zorderz' ),
			'ship_to' => __( 'Shipping address', 'zorderz' ),
			'ship_gone' => __( 'The shipping address will be removed when you save.', 'zorderz' ),
			'note' => __( 'Customer note', 'zorderz' ),
			'note_hint' => __( 'For the team only. Not on the estimate or invoice.', 'zorderz' ),
			'find' => __( 'Find in our books', 'zorderz' ),
			'find_type' => __( 'Type a name, company, email or phone first.', 'zorderz' ),
			'find_wait' => __( 'Our books are not ready yet. Try again in a minute.', 'zorderz' ),
			'find_access' => __( 'Finding customers in our books needs Estimates access.', 'zorderz' ),
			'find_none' => __( 'No customer in our books matches what is typed.', 'zorderz' ),
			'find_failed' => __( 'Our books could not be searched just now. Try again.', 'zorderz' ),
			'found' => __( 'Customers already in our books', 'zorderz' ),
			'found_one' => __( '1 customer already in our books', 'zorderz' ),
			/* translators: %s: how many */
			'found_many' => __( '%s customers already in our books', 'zorderz' ),
			'picked' => __( 'Matched to a customer already in our books', 'zorderz' ),
			'picked_differs' => __( 'This email differs from the customer picked in our books; it will still go on them.', 'zorderz' ),
			'unpick' => __( 'Not this one', 'zorderz' ),
			'pick_dropped' => __( 'The match to a customer in our books was not kept.', 'zorderz' ),

			// The editor: who it is for.
			'for_who' => __( 'For', 'zorderz' ),
			'for_hint' => __( 'Whose sale this is. Their initials go on it.', 'zorderz' ),
			'for_nobody' => __( 'No one has initials set up yet. An administrator adds them to each person in User Management.', 'zorderz' ),
			'for_choose' => __( 'Choose…', 'zorderz' ),
			/* translators: %s: a person */
			'for_as_made' => __( 'As made (by %s)', 'zorderz' ),
			'for_as_made_someone' => __( 'As made (by its maker)', 'zorderz' ),
			'for_need' => __( 'Choose who this is for.', 'zorderz' ),
			'for_choice_gone' => __( 'The person an administrator chose is no longer on the list. Choose who this is for.', 'zorderz' ),
			/* translators: %s: a person */
			'for_gone' => __( '%s is no longer on the list.', 'zorderz' ),
			'for_gone_someone' => __( 'The person chosen is no longer on the list.', 'zorderz' ),
			/* translators: %s: a person */
			'for_maker_off' => __( 'Made by %s, who is not on the list.', 'zorderz' ),
			'for_override' => __( 'Chosen by an administrator.', 'zorderz' ),
			'for_unread' => __( 'Who this is for was changed by someone else, and it could not be read again. Reload the page.', 'zorderz' ),

			// The editor: lines.
			'lines' => __( 'Lines', 'zorderz' ),
			'item' => __( 'Item', 'zorderz' ),
			'item_eg' => __( 'Item or service', 'zorderz' ),
			'description' => __( 'Description', 'zorderz' ),
			/* translators: %s: the words of the price list that still have to be filled in */
			'describe' => __( 'Describe: %s', 'zorderz' ),
			'qty' => __( 'Qty', 'zorderz' ),
			'price_each' => __( 'Price each', 'zorderz' ),
			'amount' => __( 'Amount', 'zorderz' ),
			'remove_line' => __( 'Remove line', 'zorderz' ),
			'add_line' => __( '+ Add a line', 'zorderz' ),
			/* translators: %s: an amount of money */
			'total_estimate' => __( 'Estimate total %s', 'zorderz' ),
			/* translators: %s: an amount of money */
			'total_invoice' => __( 'Total %s', 'zorderz' ),
			/* translators: %s: the total so far, in words */
			'total_short' => __( '%s (a line needs a quantity and a price)', 'zorderz' ),
			/* translators: %s: an amount of money */
			'tax_before' => __( '%s, before the tax', 'zorderz' ),
			/* translators: %s: an amount of money */
			'tax_wait' => __( '%s, before the tax. Working out the tax…', 'zorderz' ),
			/* translators: %s: an amount of money */
			'tax_later' => __( '%s, before the tax. It could not be worked out just now; Save adds it.', 'zorderz' ),
			/* translators: %s: the price book's version */
			'prices_both' => __( 'Prices from the catalog and the price book %s. You can type over any of them.', 'zorderz' ),
			'prices_catalog' => __( 'Prices from the catalog. You can type over any of them.', 'zorderz' ),
			/* translators: %s: its version */
			'prices_book' => __( 'Prices from the price book %s. You can type over any of them.', 'zorderz' ),
			/* translators: 1: a person's initials, 2: that person */
			'code_named' => __( '(%1$s) is the salesperson code of %2$s. The For box decides who this is for; take the brackets out unless you mean them.', 'zorderz' ),
			/* translators: %s: a person's initials */
			'code_someone' => __( '(%s) is a salesperson code. The For box decides who this is for; take the brackets out unless you mean them.', 'zorderz' ),

			// The editor: notes, terms, reference, due date.
			'notes_terms' => __( 'Notes and terms', 'zorderz' ),
			'notes' => __( 'Notes', 'zorderz' ),
			'notes_hint' => __( 'The customer sees these.', 'zorderz' ),
			'terms' => __( 'Terms', 'zorderz' ),
			'due' => __( 'Due date', 'zorderz' ),
			'due_hint' => __( 'Leave it empty for no date of its own: the terms say when it is due.', 'zorderz' ),
			/* translators: %s: a date */
			'due_terms' => __( 'Due by %s', 'zorderz' ),
			'usual_terms' => __( 'Due upon completion', 'zorderz' ),
			'reference' => __( 'Reference', 'zorderz' ),
			'reference_hint' => __( 'Filled in from the {postcode} and the product until you type in it.', 'zorderz' ),

			// The editor: what holds up a save.
			'need_name' => __( 'Type the customer\'s first or last name, or the company.', 'zorderz' ),
			'bad_email' => __( 'That email address does not look right. Check it and try again.', 'zorderz' ),
			'due_half' => __( 'Type a full, real due date, or leave it empty.', 'zorderz' ),
			'due_bad' => __( 'The due date must be on or after the invoice date, and within a year.', 'zorderz' ),
			'need_line' => __( 'Add at least one line.', 'zorderz' ),
			/* translators: %s: how many */
			'max_lines' => __( 'A document can have at most %s lines.', 'zorderz' ),
			/* translators: %s: the line's place in the list */
			'need_item' => __( 'Line %s needs an item name.', 'zorderz' ),
			/* translators: %s: the line's place in the list */
			'bad_qty' => __( 'Line %s: the quantity does not look right. Use digits and a point, like 2 or 1.5.', 'zorderz' ),
			/* translators: 1: the line's place in the list, 2: a quantity as the business writes one, "1,5" */
			'bad_qty_like' => __( 'Line %1$s: the quantity does not look right. Type it like %2$s.', 'zorderz' ),
			/* translators: %s: the line's place in the list */
			'need_price' => __( 'Line %s needs a price, like 125 or 1250.50.', 'zorderz' ),
			/* translators: 1: the line's place in the list, 2: an amount as the business writes one, "1.234,50" */
			'need_price_like' => __( 'Line %1$s needs a price. Type it like %2$s.', 'zorderz' ),
			/* translators: 1: the line's place in the list, 2: an amount of money */
			'high_price' => __( 'Line %1$s: a price over %2$s does not look right.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'high_total' => __( 'The total is over %s. Check the lines.', 'zorderz' ),

			// The editor: saving.
			'save_estimate' => __( 'Save estimate', 'zorderz' ),
			'save_invoice' => __( 'Save invoice', 'zorderz' ),
			'save_changes' => __( 'Save changes', 'zorderz' ),
			'saving' => __( 'Saving…', 'zorderz' ),
			/* translators: %s: a document's number */
			'saved' => __( 'Saved %s', 'zorderz' ),
			/* translators: %s: a document's number */
			'saved_as' => __( 'Saved as %s', 'zorderz' ),
			/* translators: %s: a document's number */
			'saved_already' => __( 'It was already saved as %s', 'zorderz' ),
			/* translators: %s: a document's number */
			'saved_found' => __( 'It was saved as %s', 'zorderz' ),
			'save_locked' => __( 'This one has already gone to {billing}, so it cannot be changed here.', 'zorderz' ),
			'save_changed' => __( 'Someone else changed this; open it again to see their version. What you typed stays on this device.', 'zorderz' ),
			'save_changed_maybe' => __( 'It may already have saved; open it again. What you typed stays on this device.', 'zorderz' ),
			/* translators: 1: why the answer never came, 2: a document's number */
			'save_looking' => __( '%1$s It may have saved. Looking for %2$s…', 'zorderz' ),
			/* translators: %s: a document's number */
			'save_not_found' => __( 'Not found yet as %s. It may still be on its way: look in the list in a moment. If it is not there, press "Save it as a new document".', 'zorderz' ),
			/* translators: 1: why the answer never came, 2: a document's number */
			'save_unlooked' => __( '%1$s It may have saved as %2$s, so it is not saved again from here. Look in the list first; what you typed stays on this device.', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'save_maybe' => __( '%s It may have saved. Open it again to check; what you typed stays on this device.', 'zorderz' ),
			'save_reference' => __( 'Check the reference.', 'zorderz' ),
			'schedule_rewritten' => __( 'The app writes the payment schedule block itself; your changes to it were not kept.', 'zorderz' ),
			/* translators: %s: a document's number */
			'maybe_looking' => __( 'This may already be saved as %s. Looking for it…', 'zorderz' ),
			/* translators: %s: a document's number */
			'maybe_found' => __( 'This was already saved as %s. Open it to see or change it, or press Discard to start a new one.', 'zorderz' ),
			/* translators: %s: a document's number */
			'maybe_unlooked' => __( 'This may already be saved as %s; look in the list first.', 'zorderz' ),
			/* translators: %s: a document's number */
			'open_n' => __( 'Open %s', 'zorderz' ),
			'open_again' => __( 'Open it again', 'zorderz' ),
			'look_in_list' => __( 'Look in the list', 'zorderz' ),
			'save_as_new' => __( 'Save it as a new document', 'zorderz' ),

			// The deposit limit.
			'dep_over_estimate' => __( 'This estimate asks for a deposit over the limit.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'dep_over_estimate_limit' => __( 'This estimate asks for a deposit over the limit, which is %s for this price.', 'zorderz' ),
			'dep_over_invoice' => __( 'This invoice asks for a deposit over the limit.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'dep_over_invoice_limit' => __( 'This invoice asks for a deposit over the limit, which is %s for this price.', 'zorderz' ),
			'dep_maybe' => __( 'Check this: it may ask for a deposit over the limit. It does not hold anything up.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'dep_maybe_limit' => __( 'Check this: it may ask for a deposit over the limit, which is %s for this price. It does not hold anything up.', 'zorderz' ),
			'dep_hold' => __( 'It can\'t be emailed until this is changed.', 'zorderz' ),
			'dep_fixed' => __( 'It can no longer be changed here, so it can\'t be emailed as it is. Make a new one with the right wording.', 'zorderz' ),
			'dep_fixed_billing' => __( 'It can no longer be changed here, so it can\'t be emailed as it is. Once it is in {billing}, its wording can be changed in Estimates.', 'zorderz' ),
			'dep_sending' => __( 'It is on its way to {billing} just now, so it can\'t be changed or emailed as it is. Look again in a few minutes.', 'zorderz' ),
			/* translators: %s: a person */
			'dep_ask_maker' => __( 'Ask %s, who made it, or an administrator or the office, to change it.', 'zorderz' ),
			'dep_ask_office' => __( 'Ask an administrator or the office to change it.', 'zorderz' ),
			/* translators: 1: the document's own words, 2: why they are over the limit */
			'dep_found' => __( '"%1$s" (%2$s)', 'zorderz' ),
			'dep_unsure' => __( ' It may ask for a deposit: check it.', 'zorderz' ),
			'dep_by_hand' => __( ' Change it by hand.', 'zorderz' ),
			'dep_fix' => __( 'Fix the deposit wording', 'zorderz' ),
			'dep_changed' => __( 'The deposit wording was changed to stay within the limit.', 'zorderz' ),
			/* translators: %s: the words taken out, each in quotes */
			'dep_taken_out' => __( 'Taken out: %s', 'zorderz' ),
			/* translators: %s: the new words */
			'dep_reads' => __( 'It now reads: "%s"', 'zorderz' ),
			'dep_message' => __( 'Check the message you sent: it may ask for a deposit over the limit.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'dep_message_limit' => __( 'Check the message you sent: it may ask for a deposit over the limit, which is %s for this price.', 'zorderz' ),

			// One document.
			/* translators: %s: its number */
			'number_estimate' => __( 'Estimate number %s', 'zorderz' ),
			/* translators: %s: its number */
			'number_invoice' => __( 'Invoice number %s', 'zorderz' ),
			/* translators: %s: its number */
			'temp_estimate' => __( 'Temporary estimate number %s', 'zorderz' ),
			/* translators: %s: its number */
			'temp_invoice' => __( 'Temporary invoice number %s', 'zorderz' ),
			'temp_why' => __( '{Billing} will give it a number of its own. The document is the same either way.', 'zorderz' ),
			/* translators: %s: its number */
			'linked_estimate' => __( 'Estimate #%s of {billing}. An approval here is passed on to {billing}.', 'zorderz' ),
			/* translators: %s: its number */
			'linked_invoice' => __( 'Invoice #%s of {billing}. Payments recorded here are passed on to {billing}.', 'zorderz' ),
			/* translators: 1: its number there, 2: its first number */
			'in_was' => __( 'In {billing} as #%1$s (was %2$s).', 'zorderz' ),
			/* translators: %s: a day and time */
			'emailed_once' => __( 'Emailed %s.', 'zorderz' ),
			/* translators: 1: a day and time, 2: how many times */
			'emailed_times' => __( 'Emailed %1$s (%2$s times).', 'zorderz' ),
			/* translators: %s: a person and their initials */
			'for_line' => __( 'For: %s', 'zorderz' ),
			/* translators: %s: a person and their initials */
			'for_line_override' => __( 'For: %s, chosen by an administrator', 'zorderz' ),
			'for_line_nobody' => __( 'For: no salesperson yet', 'zorderz' ),
			/* translators: %s: its number */
			'made_from' => __( 'Made from estimate %s.', 'zorderz' ),
			/* translators: %s: its number */
			'started_from' => __( 'Started from estimate #%s of {billing}.', 'zorderz' ),
			/* translators: %s: an address */
			'ships_to' => __( 'Ships to: %s', 'zorderz' ),
			'email_customer' => __( 'Email to customer', 'zorderz' ),
			'record_payment' => __( 'Record payment', 'zorderz' ),
			'make_invoice' => __( 'Make invoice from this', 'zorderz' ),
			/* translators: %s: an invoice's number */
			'second_ask' => __( '{Billing} already has invoice #%s for this estimate. Make a second one?', 'zorderz' ),
			'second_ask_any' => __( '{Billing} already has an invoice for this estimate. Make a second one?', 'zorderz' ),
			/* translators: 1: an invoice's number, 2: an amount */
			'second_ask_desk' => __( 'This estimate already has invoice %1$s on the desk, for %2$s. Make a second one?', 'zorderz' ),
			/* translators: 1: an invoice's number, 2: an amount */
			'second_ask_here' => __( 'This estimate already has invoice #%1$s on this site, for %2$s. Make a second one?', 'zorderz' ),
			'second_yes' => __( 'Make a second invoice', 'zorderz' ),
			'void_it' => __( 'Void', 'zorderz' ),
			/* translators: %s: a document's number */
			'void_ask' => __( 'Void %s? It cannot be undone here.', 'zorderz' ),
			/* translators: %s: a document's number */
			'void_ask_billing' => __( 'Void %s? It will not be sent to {billing}, and it cannot be undone here.', 'zorderz' ),
			'void_yes' => __( 'Void it', 'zorderz' ),
			/* translators: %s: a document's number */
			'voided' => __( 'Voided %s', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'void_maybe' => __( '%s It may have been voided. Reopening it to check…', 'zorderz' ),
			'pdf' => __( 'Download PDF', 'zorderz' ),
			'pdf_busy' => __( 'Making the PDF…', 'zorderz' ),

			// The customer and their link.
			/* translators: %s: a day and time */
			'approved_at' => __( 'Approved %s', 'zorderz' ),
			'accept_waiting' => __( '{Billing} will show it as accepted once it catches up.', 'zorderz' ),
			'accept_done' => __( 'Marked accepted in {billing} too.', 'zorderz' ),
			'accept_failed' => __( 'Not marked accepted in {billing}. It stays approved here.', 'zorderz' ),
			'opened_once' => __( 'Opened once', 'zorderz' ),
			/* translators: %s: a day and time */
			'opened_once_at' => __( 'Opened once, %s', 'zorderz' ),
			/* translators: %s: how many */
			'opened_times' => __( 'Opened %s times', 'zorderz' ),
			/* translators: 1: how many, 2: a day and time */
			'opened_times_at' => __( 'Opened %1$s times, last %2$s', 'zorderz' ),
			'viewed_once' => __( 'Viewed once', 'zorderz' ),
			/* translators: %s: a day and time */
			'viewed_once_at' => __( 'Viewed once, %s', 'zorderz' ),
			/* translators: %s: how many */
			'viewed_times' => __( 'Viewed %s times', 'zorderz' ),
			/* translators: 1: how many, 2: a day and time */
			'viewed_times_at' => __( 'Viewed %1$s times, last %2$s', 'zorderz' ),
			'engaged_once' => __( 'Scrolled through it once', 'zorderz' ),
			/* translators: %s: a day and time */
			'engaged_once_at' => __( 'Scrolled through it once, %s', 'zorderz' ),
			/* translators: %s: how many */
			'engaged_times' => __( 'Scrolled through it %s times', 'zorderz' ),
			/* translators: 1: how many, 2: a day and time */
			'engaged_times_at' => __( 'Scrolled through it %1$s times, last %2$s', 'zorderz' ),
			'not_opened' => __( 'Not opened yet', 'zorderz' ),
			/* translators: 1: a date, 2: how many */
			'link_works' => __( 'The customer\'s link works until %1$s (%2$s days after the last email).', 'zorderz' ),
			/* translators: 1: a date, 2: how many */
			'link_over' => __( 'The customer\'s link stopped working %1$s (%2$s days after the last email).', 'zorderz' ),
			/* translators: 1: a date, 2: how many */
			'link_over_next' => __( 'The customer\'s link stopped working %1$s (%2$s days after the last email). The next email makes a new one.', 'zorderz' ),
			'link_none' => __( 'The customer has no working link.', 'zorderz' ),
			'link_none_next' => __( 'The customer has no working link. The next email makes one.', 'zorderz' ),
			'link_off' => __( 'Turn off the customer\'s link', 'zorderz' ),
			'link_off_ask' => __( 'Turn off the customer\'s link? It stops working at once.', 'zorderz' ),
			'link_off_ask_next' => __( 'Turn off the customer\'s link? It stops working at once. The next email makes a new one.', 'zorderz' ),
			'link_off_yes' => __( 'Turn it off', 'zorderz' ),
			'link_off_done' => __( 'The customer\'s link is off.', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'maybe_reopening' => __( '%s Reopening it to check…', 'zorderz' ),
			/* translators: %s: an amount of money */
			'balance_due' => __( 'The customer\'s page and PDF show the balance {billing} has: %s due.', 'zorderz' ),
			'balance_paid' => __( 'The customer\'s page and PDF show the balance {billing} has: paid in full.', 'zorderz' ),
			'balance_unsure' => __( 'The customer\'s page and PDF ask them to call about the balance: the site\'s copy of {billing} does not match what the desk has yet.', 'zorderz' ),
			'balance_unread' => __( 'The customer\'s page and PDF ask them to call about the balance: the site can\'t check this invoice against {billing}.', 'zorderz' ),

			// Emailing.
			/* translators: %s: its number */
			'mail_estimate' => __( 'Email estimate %s', 'zorderz' ),
			/* translators: %s: its number */
			'mail_invoice' => __( 'Email invoice %s', 'zorderz' ),
			'mail_no_address' => __( 'Add the customer\'s email with Edit first, then send it.', 'zorderz' ),
			'mail_no_address_fixed' => __( 'There is no customer email on this document, so it can\'t be sent from here.', 'zorderz' ),
			'mail_to' => __( 'To', 'zorderz' ),
			'mail_to_estimate' => __( 'The customer on this estimate. To send it elsewhere, change the customer\'s email with Edit first.', 'zorderz' ),
			'mail_to_invoice' => __( 'The customer on this invoice. To send it elsewhere, change the customer\'s email with Edit first.', 'zorderz' ),
			'mail_to_fixed' => __( 'The customer on this document.', 'zorderz' ),
			'mail_message' => __( 'Message (optional)', 'zorderz' ),
			'mail_message_estimate' => __( 'Added above the estimate in the email.', 'zorderz' ),
			'mail_message_invoice' => __( 'Added above the invoice in the email.', 'zorderz' ),
			'mail_next' => __( 'Send…', 'zorderz' ),
			/* translators: %s: an email address */
			'mail_ask' => __( 'Send to %s?', 'zorderz' ),
			'mail_yes' => __( 'Send now', 'zorderz' ),
			'mailed_mailbox' => __( 'Sent from your mailbox', 'zorderz' ),
			'mailed_site' => __( 'Sent from the company\'s address; replies go to you', 'zorderz' ),
			/* translators: %s: an email address */
			'mailed' => __( 'Sent to %s', 'zorderz' ),
			'mailed_no_link_estimate' => __( 'Sent without the View and approve button: the link could not be made. Tell an administrator.', 'zorderz' ),
			'mailed_no_link_invoice' => __( 'Sent without the View your invoice button: the link could not be made. Tell an administrator.', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'mail_maybe' => __( '%s It may have gone anyway, so it is not sent again from here. Reopening it to check…', 'zorderz' ),

			// Payments.
			'payments' => __( 'Payments', 'zorderz' ),
			'pay_void' => __( 'void', 'zorderz' ),
			'pay_in' => __( 'In {billing}', 'zorderz' ),
			/* translators: %s: an amount of money */
			'pay_void_ask' => __( 'Void this payment of %s?', 'zorderz' ),
			'pay_void_yes' => __( 'Void payment', 'zorderz' ),
			'pay_voided' => __( 'Payment voided', 'zorderz' ),
			/* translators: %s: the invoice's number */
			'pay_on' => __( 'Record a payment on %s', 'zorderz' ),
			'pay_hint' => __( 'For a payment you have already taken. Never type card numbers here.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'pay_is_due' => __( '%s is due.', 'zorderz' ),
			'pay_date' => __( 'Date paid', 'zorderz' ),
			'pay_how' => __( 'How it was paid', 'zorderz' ),
			/* translators: %s: a way to pay, such as Check */
			'pay_number' => __( '%s number', 'zorderz' ),
			'pay_note' => __( 'Note (optional)', 'zorderz' ),
			'pay_need_amount' => __( 'Type the amount paid, like 250 or 1250.00.', 'zorderz' ),
			/* translators: %s: an amount as the business writes one, "1.234,50" */
			'pay_need_amount_like' => __( 'Type the amount paid. Type it like %s.', 'zorderz' ),
			/* translators: %s: an amount of money */
			'pay_over' => __( 'That is more than the %s still due.', 'zorderz' ),
			'pay_need_date' => __( 'Pick the date it was paid.', 'zorderz' ),
			'pay_bad_date' => __( 'The date paid must be within the last year, and not after today.', 'zorderz' ),
			/* translators: %s: the name of the box */
			'pay_need_number' => __( 'Fill in "%s".', 'zorderz' ),
			'pay_busy' => __( 'Recording…', 'zorderz' ),
			/* translators: %s: an amount of money */
			'pay_done' => __( 'Payment of %s recorded', 'zorderz' ),
			'pay_landed' => __( 'A payment pressed earlier on this invoice has just been recorded. Reopening the invoice so you can check it before recording another…', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'pay_maybe' => __( '%s It may have been recorded. Reopening the invoice to check…', 'zorderz' ),

			// Earlier: documents that began in the billing system.
			'old_kinds' => __( 'Earlier estimates or invoices', 'zorderz' ),
			'old_about_estimate' => __( 'Estimates from {billing}, as this site last saved them. Open one to send it again from the desk.', 'zorderz' ),
			'old_about_invoice' => __( 'Invoices from {billing}, as this site last saved them. Open one to send it again from the desk, or to take a payment.', 'zorderz' ),
			'old_search' => __( 'Find in this list', 'zorderz' ),
			'old_search_eg' => __( 'Name, number, code, place', 'zorderz' ),
			'old_find' => __( 'Find in all', 'zorderz' ),
			'old_show' => __( 'Show', 'zorderz' ),
			'old_f_open' => __( 'Open', 'zorderz' ),
			'old_f_unsent' => __( 'Not sent', 'zorderz' ),
			'old_f_accepted' => __( 'Accepted', 'zorderz' ),
			'old_f_resent' => __( 'Sent again here', 'zorderz' ),
			'old_f_all' => __( 'All', 'zorderz' ),
			'old_f_owed' => __( 'Owed', 'zorderz' ),
			'old_f_unpaid' => __( 'Nothing paid', 'zorderz' ),
			'old_f_overdue' => __( 'Overdue', 'zorderz' ),
			'old_f_paid' => __( 'Paid', 'zorderz' ),
			'old_f_drafts' => __( 'Drafts', 'zorderz' ),
			/* translators: %s: the words looked for */
			'old_found_one' => __( '1 found for "%s", any date.', 'zorderz' ),
			/* translators: 1: how many, 2: the words looked for */
			'old_found_many' => __( '%1$s found for "%2$s", any date.', 'zorderz' ),
			/* translators: 1: how many, 2: the words looked for */
			'old_found_capped' => __( '%1$s found for "%2$s", any date (only the newest matches could be checked; type more of it to narrow it).', 'zorderz' ),
			/* translators: 1: how many, 2: the words looked for */
			'old_found_more' => __( '%1$s found for "%2$s", any date (the newest %1$s; type more of it to narrow it).', 'zorderz' ),
			'old_none_found' => __( 'None found.', 'zorderz' ),
			'old_shown_one' => __( '1 shown', 'zorderz' ),
			/* translators: %s: how many */
			'old_shown_many' => __( '%s shown', 'zorderz' ),
			/* translators: 1: how many are shown, 2: how many there are */
			'old_shown_of' => __( '%1$s of %2$s shown', 'zorderz' ),
			'old_none' => __( 'None here.', 'zorderz' ),
			'old_none_find' => __( 'None here. Find in all looks through every date.', 'zorderz' ),
			'old_first_200' => __( 'The first 200 are shown. Type in the box above to find the others.', 'zorderz' ),
			'old_find_short' => __( 'Type at least two letters or digits to find.', 'zorderz' ),
			'old_finding' => __( 'Finding…', 'zorderz' ),
			'old_not_allowed' => __( 'Earlier documents are not shown for this account.', 'zorderz' ),
			/* translators: %s: a day and time */
			'old_as_of' => __( 'Status in {billing} as of %s.', 'zorderz' ),
			'old_as_of_copy' => __( 'Status in {billing} as of the site\'s last copy.', 'zorderz' ),
			'old_capped' => __( 'Not all could be checked at once: Find in all, with a name or number, looks further.', 'zorderz' ),
			'old_newest' => __( 'Only the newest are listed: Find in all looks through every date.', 'zorderz' ),
			'old_desk_unread' => __( 'The desk\'s own records could not be read just now, so what was sent again is not shown.', 'zorderz' ),
			'old_no_lines' => __( 'Made in {billing}: no lines here', 'zorderz' ),
			'old_made_there' => __( 'Made in {billing}', 'zorderz' ),
			/* translators: 1: the amount paid, 2: the amount still owed */
			'old_paid_owes' => __( 'paid %1$s, owes %2$s', 'zorderz' ),
			/* translators: %s: a day and time */
			'old_resent_at' => __( 'sent again %s', 'zorderz' ),
			'old_s_draft' => __( 'Draft', 'zorderz' ),
			'old_s_sent' => __( 'Sent', 'zorderz' ),
			'old_s_viewed' => __( 'Viewed', 'zorderz' ),
			'old_s_replied' => __( 'Replied', 'zorderz' ),
			'old_s_accepted' => __( 'Accepted', 'zorderz' ),
			'old_s_invoiced' => __( 'Invoiced', 'zorderz' ),
			'old_s_archived' => __( 'Archived', 'zorderz' ),
			'old_s_declined' => __( 'Declined in Estimates', 'zorderz' ),
			'old_s_deposit' => __( 'Deposit paid', 'zorderz' ),
			'old_s_opened' => __( 'Opened', 'zorderz' ),
			'old_approved_too' => __( 'Approved; shown accepted in Estimates', 'zorderz' ),
			/* translators: %s: an amount of money */
			'old_paid_here' => __( 'Paid here %s', 'zorderz' ),
			'old_accept_waiting' => __( 'Approval waiting for {billing}', 'zorderz' ),
			'old_accept_done' => __( 'Approval in {billing} too', 'zorderz' ),
			'old_accept_failed' => __( 'Approval: check by hand', 'zorderz' ),
			'old_mark_marked' => __( 'Marked sent in {billing}', 'zorderz' ),
			'old_mark_draft' => __( 'Stays a draft in {billing}', 'zorderz' ),
			'old_changed' => __( 'Changed in {billing} since it came onto the desk', 'zorderz' ),
			'old_marked_here' => __( 'Marked accepted in Estimates', 'zorderz' ),
			/* translators: %s: its number */
			'old_copy_estimate' => __( 'Estimate #%s of {billing}. This is the site\'s saved copy, to read.', 'zorderz' ),
			/* translators: 1: its number, 2: a day and time */
			'old_copy_estimate_at' => __( 'Estimate #%1$s of {billing}. This is the site\'s saved copy, as of %2$s, to read.', 'zorderz' ),
			/* translators: %s: its number */
			'old_sealed' => __( 'Estimate #%s, made in {billing}. This is its sealed copy, to read.', 'zorderz' ),
			/* translators: 1: its number, 2: a day and time */
			'old_sealed_at' => __( 'Estimate #%1$s, made in {billing}. This is its sealed copy, as of %2$s, to read.', 'zorderz' ),
			/* translators: %s: its number */
			'old_copy_invoice' => __( 'Invoice #%s of {billing}. This is the site\'s saved copy, to read.', 'zorderz' ),
			/* translators: 1: its number, 2: a day and time */
			'old_copy_invoice_at' => __( 'Invoice #%1$s of {billing}. This is the site\'s saved copy, as of %2$s, to read.', 'zorderz' ),
			/* translators: %s: a day and time */
			'old_changed_at' => __( 'It last changed %s.', 'zorderz' ),
			/* translators: 1: the total, 2: the amount paid, 3: the amount still owed */
			'old_money' => __( 'Total %1$s · paid %2$s · owed %3$s', 'zorderz' ),
			/* translators: 1: the total, 2: the amount paid, 3: the amount still owed, 4: a day and time */
			'old_money_at' => __( 'Total %1$s · paid %2$s · owed %3$s (as of %4$s)', 'zorderz' ),
			/* translators: %s: a day and time */
			'old_sent' => __( 'Sent again from the desk %s.', 'zorderz' ),
			/* translators: 1: a day and time, 2: an email address */
			'old_sent_to' => __( 'Sent again from the desk %1$s, to %2$s.', 'zorderz' ),
			/* translators: 1: a day and time, 2: how many */
			'old_sent_times' => __( 'Sent again from the desk %1$s (%2$s times).', 'zorderz' ),
			/* translators: 1: a day and time, 2: how many, 3: an email address */
			'old_sent_times_to' => __( 'Sent again from the desk %1$s (%2$s times), last to %3$s.', 'zorderz' ),
			'old_pays_one' => __( 'A payment recorded here waits for {billing}.', 'zorderz' ),
			/* translators: %s: how many */
			'old_pays_many' => __( '%s payments recorded here wait for {billing}.', 'zorderz' ),
			'old_open_desk' => __( 'Open the desk\'s copy', 'zorderz' ),
			'old_resend' => __( 'Send again from the desk', 'zorderz' ),
			'old_pay' => __( 'Take a payment', 'zorderz' ),
			'old_new' => __( 'Make a new estimate from it', 'zorderz' ),
			'old_help' => __( 'Send again sends this same document, under its own number, from your mailbox. Make a new estimate starts a different estimate, with a number of its own.', 'zorderz' ),
			/* translators: %s: its number */
			'resend_estimate' => __( 'Send estimate %s again', 'zorderz' ),
			/* translators: %s: its number */
			'resend_invoice' => __( 'Send invoice %s again', 'zorderz' ),
			'resend_need_email' => __( 'Type the customer\'s email address.', 'zorderz' ),
			'resend_from_file' => __( 'The address on file is filled in. You can type another.', 'zorderz' ),
			'resend_from_last' => __( 'The address it was last sent to is filled in. You can type another.', 'zorderz' ),
			'resend_from_desk' => __( 'The address it came onto the desk with is filled in. You can type another.', 'zorderz' ),
			/* translators: 1: its number, 2: an email address */
			'resend_ask_estimate' => __( 'Send estimate %1$s to %2$s?', 'zorderz' ),
			/* translators: 1: its number, 2: an email address */
			'resend_ask_invoice' => __( 'Send invoice %1$s to %2$s?', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'resend_not_sent' => __( '%s Nothing was emailed. Press Send now again.', 'zorderz' ),
			'old_pay_opening' => __( 'Opening it on the desk…', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'old_pay_not' => __( '%s Nothing was recorded. Try again.', 'zorderz' ),

			// Admin: sending to the billing system.
			'admin_title' => __( 'Document desk: admin', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'admin_maybe' => __( '%s It may have worked. Reading the panel again…', 'zorderz' ),
			'sync' => __( 'Sending to {billing}', 'zorderz' ),
			'sync_on' => __( 'On: every 5 minutes, waiting documents and payments are sent to {billing}.', 'zorderz' ),
			'sync_off' => __( 'Off: nothing is sent by itself. Send this one still works.', 'zorderz' ),
			'turn_on' => __( 'Turn on', 'zorderz' ),
			'turn_off' => __( 'Turn off', 'zorderz' ),
			'sync_ask' => __( 'Turn it on? Every 5 minutes the app sends the waiting estimates, invoices and payments to {billing}, oldest first. {Billing} does not email the customers. Anything that might not have gone through is put on the Check by hand list, never sent twice.', 'zorderz' ),
			'run_now' => __( 'Run now', 'zorderz' ),
			'running' => __( 'Running…', 'zorderz' ),
			/* translators: %s: what the run did, in words */
			'ran' => __( 'Ran: %s', 'zorderz' ),
			'ran_nothing' => __( 'Ran: nothing to send.', 'zorderz' ),
			/* translators: %s: what the run did, in words */
			'last_run' => __( 'Last run: %s', 'zorderz' ),
			/* translators: 1: a day and time, 2: what the run did, in words */
			'last_run_at' => __( 'Last run %1$s: %2$s', 'zorderz' ),
			'last_run_nothing' => __( 'nothing to send.', 'zorderz' ),
			'streak_one' => __( '{Billing} refused what was sent in the last run; at 3 in a row this turns itself off.', 'zorderz' ),
			/* translators: %s: how many */
			'streak_many' => __( '{Billing} refused what was sent in the last %s runs in a row; at 3 in a row this turns itself off.', 'zorderz' ),
			'streak_one_off' => __( '{Billing} refused what was sent in the last run.', 'zorderz' ),
			/* translators: %s: how many */
			'streak_many_off' => __( '{Billing} refused what was sent in the last %s runs in a row.', 'zorderz' ),
			'signin_ok' => __( 'Signed in to {billing}.', 'zorderz' ),
			/* translators: %s: a day and time */
			'signin_ok_until' => __( 'Signed in to {billing} until %s.', 'zorderz' ),
			'signin_due' => __( 'The sign-in to {billing} needs renewing. It renews by itself once {billing} answers; nothing is sent until then.', 'zorderz' ),
			'signin_reconnect' => __( 'The sign-in to {billing} has ended. An administrator connects it again under Zorderz → Credentials; nothing is sent until then.', 'zorderz' ),
			'signin_missing' => __( 'This site has no working sign-in to {billing}. Nothing is sent until there is one.', 'zorderz' ),
			'owing' => __( 'Invoices still owing: mark them sent in {billing}, with its reminders off', 'zorderz' ),
			'owing_on' => __( 'On: once its payments are in, an invoice with money still owing is marked sent, only if it was emailed from the desk and only when its late reminders are off.', 'zorderz' ),
			'owing_off' => __( 'Off: an invoice with money still owing stays a draft in {billing}.', 'zorderz' ),
			'owing_ask' => __( 'Mark invoices that still owe money as sent in {billing}? Only once their payments are in, and only when {billing} has late reminders off for that invoice, so nobody is emailed.', 'zorderz' ),

			'away' => __( 'When {billing} does not answer', 'zorderz' ),
			'away_on' => __( 'On: while {billing} does not answer, Estimates works on with this desk. New estimates, changes and emails go out as always, and get to {billing} by themselves later.', 'zorderz' ),
			'away_off' => __( 'Off: while {billing} does not answer, a new estimate stays in Estimates until somebody approves it again, and one that is in {billing} cannot be changed or sent.', 'zorderz' ),
			'away_ask' => __( 'Turn it on? While {billing} does not answer, Estimates keeps new work on this desk, emails it from here, and sends it to {billing} later, each one once.', 'zorderz' ),
			'away_own' => __( 'Estimates and this desk', 'zorderz' ),
			'away_own_on' => __( 'On: what is made in Estimates can be emailed from there, and its customer opens and approves it on its own page.', 'zorderz' ),
			'away_own_off' => __( 'Off: what is made in Estimates can be printed, not emailed.', 'zorderz' ),
			'away_own_ask' => __( 'Turn it on? An estimate made in Estimates then gets a number of this desk, can be emailed, and its customer approves it on its own page.', 'zorderz' ),
			'away_try' => __( 'Practice for 30 minutes', 'zorderz' ),
			'away_try_hint' => __( 'Practice shows how it goes: for you alone, and for test customers only, {billing} then does not answer.', 'zorderz' ),
			/* translators: %s: a time */
			'away_trying' => __( 'Practice until %s: for you, {billing} does not answer about test customers. Make an estimate for one in Estimates.', 'zorderz' ),
			'away_try_end' => __( 'End practice', 'zorderz' ),
			'in_estimates' => __( 'This estimate is kept in Estimates: it is changed, approved and sent there.', 'zorderz' ),

			// Admin: the payment schedule.
			'schedule' => __( 'Payment schedule and agreement', 'zorderz' ),
			'sched_off' => __( 'Off', 'zorderz' ),
			'sched_test' => __( 'Test customers only', 'zorderz' ),
			'sched_on' => __( 'On', 'zorderz' ),
			/* translators: 1 and 2: off, test customers only, or on */
			'sched_why' => __( 'In Estimates, the payment schedule is: %1$s. Agreements: %2$s. A desk estimate gets the schedule only when all three allow it.', 'zorderz' ),
			'sched_a_off' => __( 'off', 'zorderz' ),
			'sched_a_test' => __( 'test customers only', 'zorderz' ),
			'sched_a_on' => __( 'on', 'zorderz' ),
			'sched_a_absent' => __( 'not installed', 'zorderz' ),
			'sched_ask_all' => __( 'Turn on the payment schedule for every customer? Desk estimates then carry Estimates\' payment schedule and can\'t be emailed without it.', 'zorderz' ),
			'sched_ask_test' => __( 'Turn on the payment schedule for test customers only? Desk estimates for them then carry Estimates\' payment schedule and can\'t be emailed without it.', 'zorderz' ),
			'sched_ask_part' => __( 'Turn on the payment schedule? While Estimates or Agreements is set to test customers only, only those get it. Their desk estimates then carry Estimates\' payment schedule and can\'t be emailed without it.', 'zorderz' ),
			'sched_ask_stop_est' => __( 'Turn on the payment schedule? It is switched off in Estimates, so no desk estimate gets it until that changes.', 'zorderz' ),
			'sched_ask_stop_agr' => __( 'Turn on the payment schedule? Agreements is off or not installed, so no desk estimate gets it until that changes.', 'zorderz' ),
			'sched_ask_stop_both' => __( 'Turn on the payment schedule? It is switched off in Estimates, and Agreements is off or not installed, so no desk estimate gets it until both change.', 'zorderz' ),

			// Admin: how to pay.
			'howpay' => __( 'How to pay (on the customer\'s invoice page)', 'zorderz' ),
			'howpay_hint' => __( 'Each way to pay is a name and what the customer does. {phone} in the words becomes the company phone. A way with nothing beside its name is left out.', 'zorderz' ),
			'howpay_label' => __( 'Name', 'zorderz' ),
			'howpay_label_eg' => __( 'e.g. Check', 'zorderz' ),
			'howpay_text' => __( 'What to do', 'zorderz' ),
			'howpay_text_eg' => __( 'e.g. payable and mailed to our office', 'zorderz' ),
			/* translators: %s: its place in the list */
			'howpay_row' => __( 'Way to pay %s', 'zorderz' ),
			'howpay_add' => __( '+ Add a way to pay', 'zorderz' ),
			'howpay_remove' => __( 'Remove', 'zorderz' ),
			'howpay_save' => __( 'Save how to pay', 'zorderz' ),
			'howpay_saved' => __( 'Saved.', 'zorderz' ),
			'howpay_need' => __( 'Give every way to pay a name.', 'zorderz' ),
			'howpay_none' => __( 'None yet: the customer\'s page then has no "How to pay" part.', 'zorderz' ),

			// Admin: counts.
			'counts' => __( 'Counts', 'zorderz' ),
			'counts_unread' => __( 'Counts could not be read just now.', 'zorderz' ),
			'count_docs' => __( 'Documents', 'zorderz' ),
			'count_pays' => __( 'Payments', 'zorderz' ),
			/* translators: %s: how many */
			'count_waiting' => __( 'Waiting %s', 'zorderz' ),
			/* translators: %s: how many */
			'count_sending' => __( 'Sending %s', 'zorderz' ),
			/* translators: %s: how many */
			'count_done' => __( 'In {billing} %s', 'zorderz' ),
			/* translators: %s: how many */
			'count_check' => __( 'Check by hand %s', 'zorderz' ),
			/* translators: %s: how many */
			'count_kept' => __( 'Kept %s', 'zorderz' ),
			/* translators: %s: how many */
			'count_void' => __( 'Void %s', 'zorderz' ),
			'count_oldest' => __( 'Oldest waiting', 'zorderz' ),
			'count_approved' => __( 'Approved by customers', 'zorderz' ),
			'count_accept_waiting' => __( 'Waiting to be marked in {billing}', 'zorderz' ),
			'count_accept_failed' => __( 'Could not be marked in {billing}', 'zorderz' ),

			// Admin: check by hand.
			'check' => __( 'Check by hand', 'zorderz' ),
			'check_none' => __( 'Nothing to check.', 'zorderz' ),
			/* translators: %s: a document's number */
			'check_pay' => __( 'Payment on %s', 'zorderz' ),
			/* translators: 1: an amount of money, 2: a document's number */
			'check_pay_of' => __( 'Payment of %1$s on %2$s', 'zorderz' ),
			'check_nobody' => __( 'No salesperson yet', 'zorderz' ),
			'check_unread' => __( 'Not read just now. Press "Read the list again" to see who it is for.', 'zorderz' ),
			'check_reread' => __( 'Read the list again', 'zorderz' ),
			'check_again' => __( 'Send again', 'zorderz' ),
			'check_back' => __( 'Back in the line', 'zorderz' ),
			'check_hand' => __( 'Entered by hand', 'zorderz' ),
			'check_hand_as' => __( 'Entered in {billing} by hand as #', 'zorderz' ),
			'check_hand_pay' => __( 'Entered in {billing} by hand (its number, if any)', 'zorderz' ),
			'check_hand_eg' => __( 'Its number there', 'zorderz' ),
			'check_hand_eg_pay' => __( 'optional', 'zorderz' ),
			'check_hand_bad' => __( 'Use the number as {billing} shows it: letters, digits and simple signs only.', 'zorderz' ),
			'check_hand_need' => __( 'Type the number {billing} gave it.', 'zorderz' ),
			'check_hand_done' => __( 'Marked as in {billing}', 'zorderz' ),

			// Admin: who a document is for.
			'who' => __( 'Choose who it is for', 'zorderz' ),
			'who_use' => __( 'Use this', 'zorderz' ),
			/* translators: %s: a document's number */
			'who_use_for' => __( 'Use this for %s', 'zorderz' ),
			'who_use_someone' => __( 'Use this for this document', 'zorderz' ),
			/* translators: %s: a person and their initials */
			'who_suggested' => __( '%s (suggested: the salesperson for this {postcode})', 'zorderz' ),
			'who_clear' => __( 'Clear my choice', 'zorderz' ),
			'who_need' => __( 'Choose someone first.', 'zorderz' ),
			/* translators: %s: a document's number */
			'who_done' => __( 'Salesperson chosen for %s', 'zorderz' ),
			/* translators: %s: a document's number */
			'who_cleared' => __( 'Choice cleared for %s', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'who_maybe' => __( '%s It may have been saved. Reading it again…', 'zorderz' ),
			'who_later' => __( 'Chosen. The list is read again when the send finishes.', 'zorderz' ),

			// Admin: notes, approvals, dates.
			'sync_notes' => __( 'Notes from the last runs', 'zorderz' ),
			'accepts' => __( 'Approved, not marked in {billing}', 'zorderz' ),
			'dates' => __( 'Dates to check', 'zorderz' ),
			'dates_about' => __( 'The app could not tell whether {billing} or a person changed these dates, so it left each one as it is. It never changes a date a person may have set.', 'zorderz' ),
			/* translators: 1: a document, 2: a date */
			'dates_line' => __( '%1$s: its date is %2$s.', 'zorderz' ),
			/* translators: 1: a document, 2 and 3: dates */
			'dates_line_was' => __( '%1$s: its date is %2$s; before the app wrote to it, it was %3$s.', 'zorderz' ),
			/* translators: %s: a document */
			'dates_line_unread' => __( '%s: its date could not be read.', 'zorderz' ),
			/* translators: 1: a document, 2: a date */
			'dates_line_unread_was' => __( '%1$s: its date could not be read; before the app wrote to it, it was %2$s.', 'zorderz' ),
			/* translators: %s: a document */
			'dates_mark' => __( '%s: {billing} may show it marked sent; the app could not tell, and sends nothing more for it.', 'zorderz' ),
			/* translators: 1: a document, 2: a date */
			'dates_mark_now' => __( '%1$s: {billing} may show it marked sent; the app could not tell, and sends nothing more for it. Its date is %2$s.', 'zorderz' ),
			/* translators: %s: its number there */
			'dates_estimate' => __( 'Estimate %s of {billing}', 'zorderz' ),
			/* translators: %s: its number there */
			'dates_invoice' => __( 'Invoice %s of {billing}', 'zorderz' ),
			/* translators: %s: how many */
			'dates_all' => __( 'Show all (%s)', 'zorderz' ),
			'dates_dropped_one' => __( 'One older one was dropped to keep the list short; it is in the activity log.', 'zorderz' ),
			/* translators: %s: how many */
			'dates_dropped_many' => __( '%s older ones were dropped to keep the list short; each is in the activity log.', 'zorderz' ),
			'dates_checked' => __( 'Checked', 'zorderz' ),
			'dates_gone_one' => __( '1 date taken off the list', 'zorderz' ),
			/* translators: %s: how many */
			'dates_gone_many' => __( '%s dates taken off the list', 'zorderz' ),
			'dates_gone_none' => __( 'Nothing came off: the list changed. Look again.', 'zorderz' ),
			'dates_dropped_cleared' => __( 'The dropped count is cleared', 'zorderz' ),

			// Admin: what will be sent.
			'plan' => __( 'What will be sent', 'zorderz' ),
			'plan_about' => __( 'The next ones in line for {billing}, oldest first, as they will go.', 'zorderz' ),
			'plan_reread' => __( 'Read again', 'zorderz' ),
			'plan_none' => __( 'Nothing is waiting to be sent.', 'zorderz' ),
			'plan_one' => __( '1 waiting to be sent.', 'zorderz' ),
			/* translators: %s: how many */
			'plan_many' => __( '%s waiting to be sent.', 'zorderz' ),
			'plan_more' => __( 'More are waiting after these.', 'zorderz' ),
			'plan_linked' => __( 'Already in {billing}: only its payments and approval go.', 'zorderz' ),
			'plan_for' => __( 'For', 'zorderz' ),
			/* translators: 1: a person and their initials, 2: who chose them, in words */
			'plan_for_how' => __( '%1$s, %2$s', 'zorderz' ),
			'plan_for_nobody' => __( 'Not chosen', 'zorderz' ),
			'plan_how_override' => __( 'chosen by an administrator', 'zorderz' ),
			'plan_how_for' => __( 'chosen on the desk', 'zorderz' ),
			'plan_how_maker' => __( 'the person who made it', 'zorderz' ),
			'plan_location' => __( 'Location line', 'zorderz' ),
			'plan_location_own' => __( 'The document\'s own first line', 'zorderz' ),
			'plan_notes_end' => __( 'Notes end with', 'zorderz' ),
			'plan_po' => __( 'PO number', 'zorderz' ),
			/* translators: 1: the PO number it is made with, 2: the one it gets after */
			'plan_po_then' => __( '%1$s, then %2$s', 'zorderz' ),
			/* translators: %s: a document's number */
			'plan_po_only' => __( '%s (no reference)', 'zorderz' ),
			'plan_customer' => __( 'Customer', 'zorderz' ),
			'plan_c_picked' => __( 'The one picked on the desk', 'zorderz' ),
			'plan_c_estimate' => __( 'The same as its estimate\'s', 'zorderz' ),
			'plan_c_email' => __( 'Found by email, or added as new', 'zorderz' ),
			'plan_c_none' => __( 'None yet', 'zorderz' ),
			/* translators: 1: a customer or an estimate, in words, 2: its number there */
			'plan_with_id' => __( '%1$s (#%2$s)', 'zorderz' ),
			'plan_new_customer' => __( 'If there is no customer with this email yet, one is made with:', 'zorderz' ),
			/* translators: 1: a field's name, 2: what it holds */
			'plan_field' => __( '%1$s: %2$s', 'zorderz' ),
			'plan_ship_street' => __( 'Ship to', 'zorderz' ),
			'plan_ship_street2' => __( 'Ship to, line 2', 'zorderz' ),
			'plan_ship_city' => __( 'Ship to, city', 'zorderz' ),
			'plan_ship_region' => __( 'Ship to, {region}', 'zorderz' ),
			'plan_ship_postcode' => __( 'Ship to, {postcode}', 'zorderz' ),
			'plan_ship_country' => __( 'Ship to, country', 'zorderz' ),
			'plan_due' => __( 'Due', 'zorderz' ),
			'plan_due_same' => __( 'On its date', 'zorderz' ),
			'plan_due_one' => __( '1 day after its date', 'zorderz' ),
			/* translators: %s: how many */
			'plan_due_many' => __( '%s days after its date', 'zorderz' ),
			'plan_estimate' => __( 'Estimate', 'zorderz' ),
			'plan_l_desk' => __( 'Linked to its estimate', 'zorderz' ),
			'plan_l_billing' => __( 'Linked to the estimate of {billing} it was started from', 'zorderz' ),
			'plan_l_none' => __( 'Not linked to an estimate', 'zorderz' ),
			'plan_l_waits' => __( 'Waits for its estimate to go first', 'zorderz' ),
			'send_one' => __( 'Send this one', 'zorderz' ),
			/* translators: %s: a document's number */
			'send_one_of' => __( 'Send this one: %s', 'zorderz' ),
			'send_one_this' => __( 'Send this one: this document', 'zorderz' ),
			/* translators: %s: a document's number */
			'send_ask' => __( 'Send %s to {billing} now?', 'zorderz' ),
			'send_ask_this' => __( 'Send this one to {billing} now?', 'zorderz' ),
			'send_yes' => __( 'Send now', 'zorderz' ),
			'send_done' => __( 'Sent to {billing}.', 'zorderz' ),
			/* translators: %s: its number there */
			'send_done_as' => __( 'Sent. In {billing} as #%s.', 'zorderz' ),
			'send_not' => __( 'It was not sent.', 'zorderz' ),
			/* translators: %s: the reason, in a word or two */
			'send_not_why' => __( 'It was not sent (%s).', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'send_maybe' => __( '%s It may have gone, so it is not sent again from here.', 'zorderz' ),
			/* translators: %s: why the answer never came */
			'send_maybe_reading' => __( '%s It may have gone, so it is not sent again from here. Reading the list again…', 'zorderz' ),
			'send_no_person' => __( 'Choose a salesperson first.', 'zorderz' ),
			'send_after_estimate' => __( 'It goes after its estimate.', 'zorderz' ),
			'send_estimate_unread' => __( 'Its estimate cannot be read.', 'zorderz' ),
			'send_store_quiet' => __( 'The desk\'s storage did not answer. Read again.', 'zorderz' ),
			'send_mixed' => __( 'Its lines name more than one salesperson.', 'zorderz' ),
			'send_shared' => __( 'Two people share these initials.', 'zorderz' ),
			/* translators: 1: a document's number, 2: a sentence about it */
			'said_of' => __( '%1$s: %2$s', 'zorderz' ),

			// Admin: what a document's problem is (the card, and Send this one).
			'problem_no_salesperson' => __( 'No salesperson: choose one here.', 'zorderz' ),
			'problem_no_email_no_client' => __( 'No email and no customer picked: add the customer\'s email on the desk, or pick the customer.', 'zorderz' ),
			'problem_estimate_not_sent_yet' => __( 'Its estimate has not gone to {billing} yet: this invoice goes after it.', 'zorderz' ),
			'problem_not_a_desk_document' => __( 'Not a document of the desk.', 'zorderz' ),
			'problem_cannot_unlock' => __( 'This site cannot open this document.', 'zorderz' ),
			'problem_estimate_unreadable' => __( 'Its estimate cannot be read in the desk\'s storage. Enter it by hand.', 'zorderz' ),
			'problem_salesperson_mixed' => __( 'The document names more than one salesperson and could not be corrected. Edit it so its lines name one, or enter it by hand.', 'zorderz' ),
			'problem_plan_failed' => __( 'This document could not be read for the preview.', 'zorderz' ),
			'problem_picked_email_differs' => __( 'The email here differs from the picked customer\'s email in our books. It will go on the picked customer.', 'zorderz' ),
			'problem_linked_mismatch' => __( 'It stands for a document already in {billing}, but not plainly which one. Nothing is sent for it. An administrator has to look at it there.', 'zorderz' ),
			'problem_deposit_over' => __( 'Asks for a deposit over the limit. It goes to {billing} as written: change the wording on the desk first.', 'zorderz' ),
			'problem_deposit_over_fixed' => __( 'Asks for a deposit over the limit. It can no longer be changed on the desk, so it goes to {billing} as written. Nobody is emailed.', 'zorderz' ),
			/* translators: %s: the initials */
			'problem_initials_shared' => __( 'Two people have the initials %s. Give one of them different initials, then Send again.', 'zorderz' ),
			'problem_initials_shared_some' => __( 'Two people have the same initials. Give one of them different initials, then Send again.', 'zorderz' ),

			// Admin: why Send this one did not send.
			'send_busy' => __( 'Another send is running. Try again in a minute.', 'zorderz' ),
			'send_not_waiting' => __( 'It is not waiting to be sent, so nothing was sent.', 'zorderz' ),
			'send_billing_down' => __( '{Billing} is not answering; nothing was sent.', 'zorderz' ),
			'send_not_found' => __( 'That document was not found.', 'zorderz' ),
			'send_no_people' => __( 'The list of salespeople could not be read, so nothing was sent. Try again in a few minutes.', 'zorderz' ),
			'send_store_unreachable' => __( 'The desk\'s storage did not answer, so nothing was sent. Try again.', 'zorderz' ),
			'send_budget' => __( 'There was not enough time left, so nothing was sent. Try again.', 'zorderz' ),
			'send_missing_body' => __( 'Its details are missing in the desk\'s storage, so it was not sent.', 'zorderz' ),
			'send_sign_in_due' => __( 'The sign-in to {billing} needs renewing first, so nothing was sent. It renews by itself once {billing} answers.', 'zorderz' ),
			'send_sign_in_reconnect' => __( '{Billing} needs to be connected again first, so nothing was sent.', 'zorderz' ),
			'send_sign_in_missing' => __( 'This site has no working sign-in to {billing}, so nothing was sent.', 'zorderz' ),
			'send_no_email' => __( 'No email and no customer picked: add the customer\'s email on the desk, or pick the customer. Nothing was sent.', 'zorderz' ),
			'send_billing_refusing' => __( '{Billing} refused it the same way as the one before it, so nothing was made. It waits in the line.', 'zorderz' ),
			'send_no_billing' => __( 'No billing system is connected, so nothing was sent.', 'zorderz' ),
			'send_site_copy' => __( 'This is a copy of the site, so nothing is sent from it.', 'zorderz' ),

			// Admin: a run, in words.
			/* translators: %s: how many */
			'run_done' => __( '%s sent', 'zorderz' ),
			/* translators: %s: how many */
			'run_found' => __( '%s already in {billing}', 'zorderz' ),
			/* translators: %s: how many */
			'run_back' => __( '%s back in the line', 'zorderz' ),
			/* translators: %s: how many */
			'run_check' => __( '%s to check by hand', 'zorderz' ),
			/* translators: %s: how many */
			'run_stuck' => __( '%s moved to Check by hand', 'zorderz' ),
			/* translators: %s: how many */
			'run_marked' => __( '%s marked sent', 'zorderz' ),
			/* translators: %s: how many */
			'run_left_draft' => __( '%s left as drafts', 'zorderz' ),
			/* translators: %s: how many */
			'run_accepted' => __( '%s marked accepted', 'zorderz' ),
			/* translators: %s: how many */
			'run_accept_failed' => __( '%s not marked accepted', 'zorderz' ),
			/* translators: %s: how many */
			'run_refs' => __( '%s references set', 'zorderz' ),
			/* translators: %s: how many */
			'run_no_salesperson' => __( '%s with no salesperson', 'zorderz' ),
			/* translators: %s: how many */
			'run_no_email' => __( '%s waiting for an email', 'zorderz' ),
			'run_off' => __( 'Sending is off.', 'zorderz' ),
			'run_not_configured' => __( 'The desk is not set up on this site.', 'zorderz' ),
			'run_site_copy' => __( 'This is a copy of the site, so nothing is sent from it.', 'zorderz' ),
			'run_busy' => __( 'Another run was going, so this one did nothing.', 'zorderz' ),
			'run_no_billing' => __( 'No billing system is connected on this site, so nothing was sent.', 'zorderz' ),
			'run_budget' => __( 'It ran out of time; the rest waits for the next run.', 'zorderz' ),
			'run_store_unreachable' => __( 'The desk\'s storage did not answer; the rest waits for the next run.', 'zorderz' ),
			'run_billing_down' => __( '{Billing} is not answering; the rest waits for the next run.', 'zorderz' ),
			'run_billing_refusing' => __( '{Billing} refused two in a row the same way; the rest waits for the next run.', 'zorderz' ),
			'run_no_people' => __( 'The list of salespeople could not be read, so estimates and invoices waited; payments went on.', 'zorderz' ),
			'run_unseal_failed' => __( 'The next one in line could not be opened with this site\'s key; the run stopped there.', 'zorderz' ),
			'run_missing_body' => __( 'The next ones in line could not be opened; the run stopped there.', 'zorderz' ),
			'run_no_record' => __( 'This site could not keep its own record of what it sends, so it sent nothing more.', 'zorderz' ),
			'run_no_progress' => __( 'Nothing more could be sent this time; the run stopped.', 'zorderz' ),
			'run_no_email_why' => __( 'The oldest documents waiting have no email, so the ones behind them wait. Add their emails on the desk.', 'zorderz' ),
			'run_error' => __( 'Something went wrong; the run stopped.', 'zorderz' ),
			'run_sign_in_due' => __( 'The sign-in to {billing} needs renewing first, so nothing was sent. It renews by itself once {billing} answers.', 'zorderz' ),
			'run_sign_in_reconnect' => __( '{Billing} needs to be connected again first, so nothing was sent.', 'zorderz' ),
			'run_sign_in_missing' => __( 'This site has no working sign-in to {billing}, so nothing was sent.', 'zorderz' ),
			'run_paused' => __( 'It turned itself off after three runs in a row stopped because {billing} refused what was sent. Look at Check by hand, then turn it on again.', 'zorderz' ),

			// Admin: notes that come as a code.
			'note_no_salesperson' => __( 'No salesperson: choose one here, then press Send again.', 'zorderz' ),
			'note_estimate_in_check' => __( 'Its estimate is on this list too: fix that one first, then press Send again on both.', 'zorderz' ),
			'note_salesperson_mixed' => __( 'The document names more than one salesperson and could not be corrected. Enter it by hand.', 'zorderz' ),
			'note_no_email_client' => __( 'No email to find the customer by. Enter it by hand, then press Entered by hand.', 'zorderz' ),
			'note_invoice_gone' => __( '{Billing} no longer has the invoice this payment is for. If the payment still stands, record it by hand, then press Entered by hand.', 'zorderz' ),
			'note_tried_before' => __( 'It was tried before and the desk\'s storage no longer says how that ended, so it may already be in {billing}. Look there, then press Send again.', 'zorderz' ),
			'note_interrupted' => __( 'It was interrupted while it was being sent, so it may already be in {billing}.', 'zorderz' ),
			'note_body_missing' => __( 'Its details are missing in the desk\'s storage, so it was not sent. Enter it by hand.', 'zorderz' ),
			'note_extra_fields_refused' => __( '{Billing} refused the new customer\'s extra details (company, phones, shipping, note); it was made with the usual ones.', 'zorderz' ),
			'note_date_moved' => __( '{Billing} moved this document\'s date and it was not put back.', 'zorderz' ),
			'note_date_put_back' => __( '{Billing} moved documents\' dates when the app wrote to them; the app put each back.', 'zorderz' ),
			'note_not_emailed' => __( 'This invoice still owes money and was never emailed, so it stays a draft; nobody is emailed.', 'zorderz' ),
			'note_no_email' => __( 'The oldest documents waiting have no email: add their emails on the desk so the rest can go.', 'zorderz' ),
			'note_lead_not_made' => __( 'The CRM did not take the lead after several tries.', 'zorderz' ),
			'note_lead_two' => __( 'The estimate already has a lead, so the desk\'s own lead was left as it is.', 'zorderz' ),
			'note_lead_not_finished' => __( 'The lead in the CRM was made, but not everything was written on it.', 'zorderz' ),
			'note_agreement_due' => __( 'It was approved on the desk. Its agreement is due: open it in Estimates and press Approve, then Send.', 'zorderz' ),
		);
	}
}
