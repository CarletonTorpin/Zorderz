/*
 * Zorderz Estimates - the Document desk's screens: estimates, invoices and payments the team makes, sends and tracks on
 * the business's own document store, with or without a billing system connected.
 *
 * Drawn inside <div id="zest-desk" data-nonce data-ajax> (ZEST_Desk::render()). The server decides who may do what, the
 * numbers and totals that count, and what goes to the billing system. This file shows them, adds up as a person types by
 * the server's own rules, and asks before anything leaves (an email, a payment, a void).
 *
 *   the list       Estimates, Invoices, and Earlier: documents that began in the billing system, from the site's own copy
 *   the editor     the customer (with a look-up in the business's books), who it is for, lines with a price search, notes,
 *                  terms, reference, due date
 *   a document     its paper, Email, Record payment, Make invoice, Download PDF, the customer's link, Void
 *   Admin          sending to the billing system, ways to pay, counts, and what waits for a person (its part about the sealed
 *                  history of the billing system is desk-history.js)
 *
 * Rules kept here:
 *   - Text nodes only. Nothing from the server or from a person is ever read as HTML.
 *   - One press, one request. A button that writes is closed while its request runs, and while a document's request runs
 *     none of its other actions can start.
 *   - An answer that never came may have done its work. That action's button stays closed and the desk looks (it reads the
 *     document again, or finds the new one by its own number); it never offers the same press again blind.
 *   - A new document carries one number made here, and a payment one id made here, sent with every press: a press repeated
 *     after a lost answer is the same document or payment, never a second one.
 *   - Amounts and quantities are typed in the business's own number format and sent exactly as typed. The live total is
 *     worked out in whole cents with integers, by the server's rules, and what the server would refuse is refused here first.
 *   - What is typed in the editor is kept in this tab's session storage until it is saved, and offered back.
 *   - Nothing about a billing system is shown while none is connected.
 *
 * The words on these screens are WORDS below. A site in another language sends its own through window.zestDesk.words
 * (ZEST_Desk_Screen_Words, the same keys; a test keeps the two lists equal).
 */
(function () {
	'use strict';

	/**
	 * Every word on the desk's screens. %s, %1$s ... are filled in by the code. {billing} is the connected billing system's
	 * name ({Billing} where a sentence starts with it); {postcode} and {region} are the business's words for them.
	 */
	var WORDS = {
		/* ---- shared ---- */
		billing: 'the billing system',
		title: 'Document desk',
		opening_desk: 'Opening the desk…',
		opening: 'Opening…',
		loading: 'Loading…',
		not_set_up: 'The desk is not set up yet. An administrator needs to finish its set-up before anyone can use it.',
		try_again: 'Try again',
		back: '‹ Back',
		back_to_list: '‹ Back to the list',
		cancel: 'Cancel',
		close: 'Close',
		edit: 'Edit',
		discard: 'Discard',
		failed: 'That did not work. Try again.',
		bad_answer: 'The server sent something unexpected. Try again.',
		signed_out: 'You are signed out or not allowed to do that. Reload the app and try again.',
		server_down: 'The server had a problem.',
		too_slow: 'The server took too long to answer.',
		no_line: 'No connection, or the line dropped.',
		day_at: '%1$s at %2$s',
		no_name: '(no name)',
		with_count: '%1$s (%2$s)',
		estimate_n: 'Estimate %s',
		invoice_n: 'Invoice %s',

		/* ---- the list ---- */
		about: 'Estimates and invoices made here go to the customer from the app.',
		about_billing: 'Estimates and invoices made here go to the customer from the app, and on to {billing}.',
		tabs: 'What to show',
		tab_estimate: 'Estimates',
		tab_invoice: 'Invoices',
		tab_earlier: 'Earlier',
		mine_only: 'Mine only',
		new_estimate: 'New estimate',
		new_invoice: 'New invoice',
		admin: 'Admin',
		none_estimate: 'No estimates here yet.',
		none_invoice: 'No invoices here yet.',
		looking_further: 'Looking further…',
		none_further: 'Nothing of yours among the newest documents yet. Load more looks further back.',
		unchecked_one: 'One document could not be checked just now and is not shown. Try again in a minute.',
		unchecked_many: '%s documents could not be checked just now and are not shown. Try again in a minute.',
		load_more: 'Load more',
		row_by: 'by %s',
		row_due: 'Due %s',
		row_paid: 'paid %1$s, due %2$s',
		row_owed: '%s owed',
		row_for: 'For %s',

		/* ---- the state of a document ---- */
		chip_void: 'Void',
		chip_paid: 'Paid',
		chip_part: 'Part paid',
		chip_emailed: 'Emailed',
		chip_draft: 'Draft',
		chip_approved: 'Approved',
		chip_changed: 'Approved as sent; it has changed: check by hand',
		chip_viewed: 'Viewed',
		chip_in_as: 'In {billing} as #%s',
		chip_in: 'In {billing}',
		chip_check: 'Check by hand',
		chip_waiting: 'Waiting for {billing}',

		/* ---- the editor ---- */
		edit_estimate: 'Edit estimate %s',
		edit_invoice: 'Edit invoice %s',
		from_estimate: 'From estimate %s',
		leave_ask: 'Leave without saving? What you typed stays on this device until you save it or press Discard.',
		leave_yes: 'Leave',
		leave_no: 'Keep editing',
		restored: 'Restored what you had typed.',
		restored_stale: 'Restored what you had typed. This document has been changed since; check it before saving.',
		restored_maybe: 'Restored what you had typed. This may already be saved as %s; look in the list first.',
		restored_saved: 'Restored what you had typed. It was already saved as %s.',
		restored_for: 'Who this is for was changed since your draft: now %s.',
		restored_nobody: 'Who this is for was changed since your draft: now no salesperson.',
		start_from: 'Start from estimate number',
		start_hint: 'Fills in the customer and the lines from an estimate already in the app.',
		start_eg: 'e.g. 1001',
		start_go: 'Fill in',
		start_need: 'Type the estimate number first.',
		start_ask: 'Replace what is typed with estimate #%s?',
		start_ask_this: 'Replace what is typed with that estimate?',
		start_yes: 'Replace',
		start_done: 'Filled in from estimate #%s. Check it before saving.',
		start_done_this: 'Filled in from that estimate. Check it before saving.',

		/* ---- the editor: the customer ---- */
		customer: 'Customer',
		first: 'First name',
		last: 'Last name',
		company: 'Company',
		email: 'Email',
		email_hint_estimate: 'Needed to email the estimate.',
		email_hint_invoice: 'Needed to email the invoice.',
		phone: 'Phone',
		more_phones: 'More phones',
		phone_home: 'Home phone',
		phone_work: 'Work phone',
		fax: 'Fax',
		tax_no: 'Tax number',
		tax_no_hint: 'The customer\'s own, when their paper has to carry it.',
		street: 'Address line 1',
		street2: 'Address line 2',
		street2_eg: 'Apartment, unit or suite',
		city: 'City',
		region: '{region}',
		postcode: '{postcode}',
		country: 'Country',
		more: 'More',
		ship_on: 'Ship to a different address',
		ship_to: 'Shipping address',
		ship_gone: 'The shipping address will be removed when you save.',
		note: 'Customer note',
		note_hint: 'For the team only. Not on the estimate or invoice.',
		find: 'Find in our books',
		find_type: 'Type a name, company, email or phone first.',
		find_wait: 'Our books are not ready yet. Try again in a minute.',
		find_access: 'Finding customers in our books needs Estimates access.',
		find_none: 'No customer in our books matches what is typed.',
		find_failed: 'Our books could not be searched just now. Try again.',
		found: 'Customers already in our books',
		found_one: '1 customer already in our books',
		found_many: '%s customers already in our books',
		picked: 'Matched to a customer already in our books',
		picked_differs: 'This email differs from the customer picked in our books; it will still go on them.',
		unpick: 'Not this one',
		pick_dropped: 'The match to a customer in our books was not kept.',

		/* ---- the editor: who it is for ---- */
		for_who: 'For',
		for_hint: 'Whose sale this is. Their initials go on it.',
		for_nobody: 'No one has initials set up yet. An administrator adds them to each person in User Management.',
		for_choose: 'Choose…',
		for_as_made: 'As made (by %s)',
		for_as_made_someone: 'As made (by its maker)',
		for_need: 'Choose who this is for.',
		for_choice_gone: 'The person an administrator chose is no longer on the list. Choose who this is for.',
		for_gone: '%s is no longer on the list.',
		for_gone_someone: 'The person chosen is no longer on the list.',
		for_maker_off: 'Made by %s, who is not on the list.',
		for_override: 'Chosen by an administrator.',
		for_unread: 'Who this is for was changed by someone else, and it could not be read again. Reload the page.',

		/* ---- the editor: lines ---- */
		lines: 'Lines',
		item: 'Item',
		item_eg: 'Item or service',
		description: 'Description',
		describe: 'Describe: %s',
		qty: 'Qty',
		price_each: 'Price each',
		amount: 'Amount',
		remove_line: 'Remove line',
		add_line: '+ Add a line',
		total_estimate: 'Estimate total %s',
		total_invoice: 'Total %s',
		total_short: '%s (a line needs a quantity and a price)',
		tax_before: '%s, before the tax',
		tax_wait: '%s, before the tax. Working out the tax…',
		tax_later: '%s, before the tax. It could not be worked out just now; Save adds it.',
		prices_both: 'Prices from the catalog and the price book %s. You can type over any of them.',
		prices_catalog: 'Prices from the catalog. You can type over any of them.',
		prices_book: 'Prices from the price book %s. You can type over any of them.',
		code_named: '(%1$s) is the salesperson code of %2$s. The For box decides who this is for; take the brackets out unless you mean them.',
		code_someone: '(%s) is a salesperson code. The For box decides who this is for; take the brackets out unless you mean them.',

		/* ---- the editor: notes, terms, reference, due date ---- */
		notes_terms: 'Notes and terms',
		notes: 'Notes',
		notes_hint: 'The customer sees these.',
		terms: 'Terms',
		due: 'Due date',
		due_hint: 'Leave it empty for no date of its own: the terms say when it is due.',
		due_terms: 'Due by %s',
		usual_terms: 'Due upon completion',
		reference: 'Reference',
		reference_hint: 'Filled in from the {postcode} and the product until you type in it.',

		/* ---- the editor: what holds up a save ---- */
		need_name: 'Type the customer\'s first or last name, or the company.',
		bad_email: 'That email address does not look right. Check it and try again.',
		due_half: 'Type a full, real due date, or leave it empty.',
		due_bad: 'The due date must be on or after the invoice date, and within a year.',
		need_line: 'Add at least one line.',
		max_lines: 'A document can have at most %s lines.',
		need_item: 'Line %s needs an item name.',
		bad_qty: 'Line %s: the quantity does not look right. Use digits and a point, like 2 or 1.5.',
		bad_qty_like: 'Line %1$s: the quantity does not look right. Type it like %2$s.',
		need_price: 'Line %s needs a price, like 125 or 1250.50.',
		need_price_like: 'Line %1$s needs a price. Type it like %2$s.',
		high_price: 'Line %1$s: a price over %2$s does not look right.',
		high_total: 'The total is over %s. Check the lines.',

		/* ---- the editor: saving ---- */
		save_estimate: 'Save estimate',
		save_invoice: 'Save invoice',
		save_changes: 'Save changes',
		saving: 'Saving…',
		saved: 'Saved %s',
		saved_as: 'Saved as %s',
		saved_already: 'It was already saved as %s',
		saved_found: 'It was saved as %s',
		save_locked: 'This one has already gone to {billing}, so it cannot be changed here.',
		save_changed: 'Someone else changed this; open it again to see their version. What you typed stays on this device.',
		save_changed_maybe: 'It may already have saved; open it again. What you typed stays on this device.',
		save_looking: '%1$s It may have saved. Looking for %2$s…',
		save_not_found: 'Not found yet as %s. It may still be on its way: look in the list in a moment. If it is not there, press "Save it as a new document".',
		save_unlooked: '%1$s It may have saved as %2$s, so it is not saved again from here. Look in the list first; what you typed stays on this device.',
		save_maybe: '%s It may have saved. Open it again to check; what you typed stays on this device.',
		save_reference: 'Check the reference.',
		schedule_rewritten: 'The app writes the payment schedule block itself; your changes to it were not kept.',
		maybe_looking: 'This may already be saved as %s. Looking for it…',
		maybe_found: 'This was already saved as %s. Open it to see or change it, or press Discard to start a new one.',
		maybe_unlooked: 'This may already be saved as %s; look in the list first.',
		open_n: 'Open %s',
		open_again: 'Open it again',
		look_in_list: 'Look in the list',
		save_as_new: 'Save it as a new document',

		/* ---- the deposit limit ---- */
		dep_over_estimate: 'This estimate asks for a deposit over the limit.',
		dep_over_estimate_limit: 'This estimate asks for a deposit over the limit, which is %s for this price.',
		dep_over_invoice: 'This invoice asks for a deposit over the limit.',
		dep_over_invoice_limit: 'This invoice asks for a deposit over the limit, which is %s for this price.',
		dep_maybe: 'Check this: it may ask for a deposit over the limit. It does not hold anything up.',
		dep_maybe_limit: 'Check this: it may ask for a deposit over the limit, which is %s for this price. It does not hold anything up.',
		dep_hold: 'It can\'t be emailed until this is changed.',
		dep_fixed: 'It can no longer be changed here, so it can\'t be emailed as it is. Make a new one with the right wording.',
		dep_fixed_billing: 'It can no longer be changed here, so it can\'t be emailed as it is. Once it is in {billing}, its wording can be changed in Estimates.',
		dep_sending: 'It is on its way to {billing} just now, so it can\'t be changed or emailed as it is. Look again in a few minutes.',
		dep_ask_maker: 'Ask %s, who made it, or an administrator or the office, to change it.',
		dep_ask_office: 'Ask an administrator or the office to change it.',
		dep_found: '"%1$s" (%2$s)',
		dep_unsure: ' It may ask for a deposit: check it.',
		dep_by_hand: ' Change it by hand.',
		dep_fix: 'Fix the deposit wording',
		dep_changed: 'The deposit wording was changed to stay within the limit.',
		dep_taken_out: 'Taken out: %s',
		dep_reads: 'It now reads: "%s"',
		dep_message: 'Check the message you sent: it may ask for a deposit over the limit.',
		dep_message_limit: 'Check the message you sent: it may ask for a deposit over the limit, which is %s for this price.',

		/* ---- one document ---- */
		number_estimate: 'Estimate number %s',
		number_invoice: 'Invoice number %s',
		temp_estimate: 'Temporary estimate number %s',
		temp_invoice: 'Temporary invoice number %s',
		temp_why: '{Billing} will give it a number of its own. The document is the same either way.',
		linked_estimate: 'Estimate #%s of {billing}. An approval here is passed on to {billing}.',
		linked_invoice: 'Invoice #%s of {billing}. Payments recorded here are passed on to {billing}.',
		in_was: 'In {billing} as #%1$s (was %2$s).',
		emailed_once: 'Emailed %s.',
		emailed_times: 'Emailed %1$s (%2$s times).',
		for_line: 'For: %s',
		for_line_override: 'For: %s, chosen by an administrator',
		for_line_nobody: 'For: no salesperson yet',
		made_from: 'Made from estimate %s.',
		started_from: 'Started from estimate #%s of {billing}.',
		ships_to: 'Ships to: %s',
		email_customer: 'Email to customer',
		record_payment: 'Record payment',
		make_invoice: 'Make invoice from this',
		second_ask: '{Billing} already has invoice #%s for this estimate. Make a second one?',
		second_ask_any: '{Billing} already has an invoice for this estimate. Make a second one?',
		second_ask_desk: 'This estimate already has invoice %1$s on the desk, for %2$s. Make a second one?',
		second_ask_here: 'This estimate already has invoice #%1$s on this site, for %2$s. Make a second one?',
		second_yes: 'Make a second invoice',
		void_it: 'Void',
		void_ask: 'Void %s? It cannot be undone here.',
		void_ask_billing: 'Void %s? It will not be sent to {billing}, and it cannot be undone here.',
		void_yes: 'Void it',
		voided: 'Voided %s',
		void_maybe: '%s It may have been voided. Reopening it to check…',
		pdf: 'Download PDF',
		pdf_busy: 'Making the PDF…',

		/* ---- the customer and their link ---- */
		approved_at: 'Approved %s',
		accept_waiting: '{Billing} will show it as accepted once it catches up.',
		accept_done: 'Marked accepted in {billing} too.',
		accept_failed: 'Not marked accepted in {billing}. It stays approved here.',
		opened_once: 'Opened once',
		opened_once_at: 'Opened once, %s',
		opened_times: 'Opened %s times',
		opened_times_at: 'Opened %1$s times, last %2$s',
		viewed_once: 'Viewed once',
		viewed_once_at: 'Viewed once, %s',
		viewed_times: 'Viewed %s times',
		viewed_times_at: 'Viewed %1$s times, last %2$s',
		engaged_once: 'Scrolled through it once',
		engaged_once_at: 'Scrolled through it once, %s',
		engaged_times: 'Scrolled through it %s times',
		engaged_times_at: 'Scrolled through it %1$s times, last %2$s',
		not_opened: 'Not opened yet',
		link_works: 'The customer\'s link works until %1$s (%2$s days after the last email).',
		link_over: 'The customer\'s link stopped working %1$s (%2$s days after the last email).',
		link_over_next: 'The customer\'s link stopped working %1$s (%2$s days after the last email). The next email makes a new one.',
		link_none: 'The customer has no working link.',
		link_none_next: 'The customer has no working link. The next email makes one.',
		link_off: 'Turn off the customer\'s link',
		link_off_ask: 'Turn off the customer\'s link? It stops working at once.',
		link_off_ask_next: 'Turn off the customer\'s link? It stops working at once. The next email makes a new one.',
		link_off_yes: 'Turn it off',
		link_off_done: 'The customer\'s link is off.',
		maybe_reopening: '%s Reopening it to check…',
		balance_due: 'The customer\'s page and PDF show the balance {billing} has: %s due.',
		balance_paid: 'The customer\'s page and PDF show the balance {billing} has: paid in full.',
		balance_unsure: 'The customer\'s page and PDF ask them to call about the balance: the site\'s copy of {billing} does not match what the desk has yet.',
		balance_unread: 'The customer\'s page and PDF ask them to call about the balance: the site can\'t check this invoice against {billing}.',

		/* ---- emailing ---- */
		mail_estimate: 'Email estimate %s',
		mail_invoice: 'Email invoice %s',
		mail_no_address: 'Add the customer\'s email with Edit first, then send it.',
		mail_no_address_fixed: 'There is no customer email on this document, so it can\'t be sent from here.',
		mail_to: 'To',
		mail_to_estimate: 'The customer on this estimate. To send it elsewhere, change the customer\'s email with Edit first.',
		mail_to_invoice: 'The customer on this invoice. To send it elsewhere, change the customer\'s email with Edit first.',
		mail_to_fixed: 'The customer on this document.',
		mail_message: 'Message (optional)',
		mail_message_estimate: 'Added above the estimate in the email.',
		mail_message_invoice: 'Added above the invoice in the email.',
		mail_next: 'Send…',
		mail_ask: 'Send to %s?',
		mail_yes: 'Send now',
		mailed_mailbox: 'Sent from your mailbox',
		mailed_site: 'Sent from the company\'s address; replies go to you',
		mailed: 'Sent to %s',
		mailed_no_link_estimate: 'Sent without the View and approve button: the link could not be made. Tell an administrator.',
		mailed_no_link_invoice: 'Sent without the View your invoice button: the link could not be made. Tell an administrator.',
		mail_maybe: '%s It may have gone anyway, so it is not sent again from here. Reopening it to check…',

		/* ---- payments ---- */
		payments: 'Payments',
		pay_void: 'void',
		pay_in: 'In {billing}',
		pay_void_ask: 'Void this payment of %s?',
		pay_void_yes: 'Void payment',
		pay_voided: 'Payment voided',
		pay_on: 'Record a payment on %s',
		pay_hint: 'For a payment you have already taken. Never type card numbers here.',
		pay_is_due: '%s is due.',
		pay_date: 'Date paid',
		pay_how: 'How it was paid',
		pay_number: '%s number',
		pay_note: 'Note (optional)',
		pay_need_amount: 'Type the amount paid, like 250 or 1250.00.',
		pay_need_amount_like: 'Type the amount paid. Type it like %s.',
		pay_over: 'That is more than the %s still due.',
		pay_need_date: 'Pick the date it was paid.',
		pay_bad_date: 'The date paid must be within the last year, and not after today.',
		pay_need_number: 'Fill in "%s".',
		pay_busy: 'Recording…',
		pay_done: 'Payment of %s recorded',
		pay_landed: 'A payment pressed earlier on this invoice has just been recorded. Reopening the invoice so you can check it before recording another…',
		pay_maybe: '%s It may have been recorded. Reopening the invoice to check…',

		/* ---- Earlier: documents that began in the billing system ---- */
		old_kinds: 'Earlier estimates or invoices',
		old_about_estimate: 'Estimates from {billing}, as this site last saved them. Open one to send it again from the desk.',
		old_about_invoice: 'Invoices from {billing}, as this site last saved them. Open one to send it again from the desk, or to take a payment.',
		old_search: 'Find in this list',
		old_search_eg: 'Name, number, code, place',
		old_find: 'Find in all',
		old_show: 'Show',
		old_f_open: 'Open',
		old_f_unsent: 'Not sent',
		old_f_accepted: 'Accepted',
		old_f_resent: 'Sent again here',
		old_f_all: 'All',
		old_f_owed: 'Owed',
		old_f_unpaid: 'Nothing paid',
		old_f_overdue: 'Overdue',
		old_f_paid: 'Paid',
		old_f_drafts: 'Drafts',
		old_found_one: '1 found for "%s", any date.',
		old_found_many: '%1$s found for "%2$s", any date.',
		old_found_capped: '%1$s found for "%2$s", any date (only the newest matches could be checked; type more of it to narrow it).',
		old_found_more: '%1$s found for "%2$s", any date (the newest %1$s; type more of it to narrow it).',
		old_none_found: 'None found.',
		old_shown_one: '1 shown',
		old_shown_many: '%s shown',
		old_shown_of: '%1$s of %2$s shown',
		old_none: 'None here.',
		old_none_find: 'None here. Find in all looks through every date.',
		old_first_200: 'The first 200 are shown. Type in the box above to find the others.',
		old_find_short: 'Type at least two letters or digits to find.',
		old_finding: 'Finding…',
		old_not_allowed: 'Earlier documents are not shown for this account.',
		old_as_of: 'Status in {billing} as of %s.',
		old_as_of_copy: 'Status in {billing} as of the site\'s last copy.',
		old_capped: 'Not all could be checked at once: Find in all, with a name or number, looks further.',
		old_newest: 'Only the newest are listed: Find in all looks through every date.',
		old_desk_unread: 'The desk\'s own records could not be read just now, so what was sent again is not shown.',
		old_no_lines: 'Made in {billing}: no lines here',
		old_made_there: 'Made in {billing}',
		old_paid_owes: 'paid %1$s, owes %2$s',
		old_resent_at: 'sent again %s',
		old_s_draft: 'Draft',
		old_s_sent: 'Sent',
		old_s_viewed: 'Viewed',
		old_s_replied: 'Replied',
		old_s_accepted: 'Accepted',
		old_s_invoiced: 'Invoiced',
		old_s_archived: 'Archived',
		old_s_declined: 'Declined in Estimates',
		old_s_deposit: 'Deposit paid',
		old_s_opened: 'Opened',
		old_approved_too: 'Approved; shown accepted in Estimates',
		old_paid_here: 'Paid here %s',
		old_accept_waiting: 'Approval waiting for {billing}',
		old_accept_done: 'Approval in {billing} too',
		old_accept_failed: 'Approval: check by hand',
		old_mark_marked: 'Marked sent in {billing}',
		old_mark_draft: 'Stays a draft in {billing}',
		old_changed: 'Changed in {billing} since it came onto the desk',
		old_marked_here: 'Marked accepted in Estimates',
		old_copy_estimate: 'Estimate #%s of {billing}. This is the site\'s saved copy, to read.',
		old_copy_estimate_at: 'Estimate #%1$s of {billing}. This is the site\'s saved copy, as of %2$s, to read.',
		old_sealed: 'Estimate #%s, made in {billing}. This is its sealed copy, to read.',
		old_sealed_at: 'Estimate #%1$s, made in {billing}. This is its sealed copy, as of %2$s, to read.',
		old_copy_invoice: 'Invoice #%s of {billing}. This is the site\'s saved copy, to read.',
		old_copy_invoice_at: 'Invoice #%1$s of {billing}. This is the site\'s saved copy, as of %2$s, to read.',
		old_changed_at: 'It last changed %s.',
		old_money: 'Total %1$s · paid %2$s · owed %3$s',
		old_money_at: 'Total %1$s · paid %2$s · owed %3$s (as of %4$s)',
		old_sent: 'Sent again from the desk %s.',
		old_sent_to: 'Sent again from the desk %1$s, to %2$s.',
		old_sent_times: 'Sent again from the desk %1$s (%2$s times).',
		old_sent_times_to: 'Sent again from the desk %1$s (%2$s times), last to %3$s.',
		old_pays_one: 'A payment recorded here waits for {billing}.',
		old_pays_many: '%s payments recorded here wait for {billing}.',
		old_open_desk: 'Open the desk\'s copy',
		old_resend: 'Send again from the desk',
		old_pay: 'Take a payment',
		old_new: 'Make a new estimate from it',
		old_help: 'Send again sends this same document, under its own number, from your mailbox. Make a new estimate starts a different estimate, with a number of its own.',
		resend_estimate: 'Send estimate %s again',
		resend_invoice: 'Send invoice %s again',
		resend_need_email: 'Type the customer\'s email address.',
		resend_from_file: 'The address on file is filled in. You can type another.',
		resend_from_last: 'The address it was last sent to is filled in. You can type another.',
		resend_from_desk: 'The address it came onto the desk with is filled in. You can type another.',
		resend_ask_estimate: 'Send estimate %1$s to %2$s?',
		resend_ask_invoice: 'Send invoice %1$s to %2$s?',
		resend_not_sent: '%s Nothing was emailed. Press Send now again.',
		old_pay_opening: 'Opening it on the desk…',
		old_pay_not: '%s Nothing was recorded. Try again.',

		/* ---- Admin: sending to the billing system ---- */
		admin_title: 'Document desk: admin',
		admin_maybe: '%s It may have worked. Reading the panel again…',
		sync: 'Sending to {billing}',
		sync_on: 'On: every 5 minutes, waiting documents and payments are sent to {billing}.',
		sync_off: 'Off: nothing is sent by itself. Send this one still works.',
		turn_on: 'Turn on',
		turn_off: 'Turn off',
		sync_ask: 'Turn it on? Every 5 minutes the app sends the waiting estimates, invoices and payments to {billing}, oldest first. {Billing} does not email the customers. Anything that might not have gone through is put on the Check by hand list, never sent twice.',
		run_now: 'Run now',
		running: 'Running…',
		ran: 'Ran: %s',
		ran_nothing: 'Ran: nothing to send.',
		last_run: 'Last run: %s',
		last_run_at: 'Last run %1$s: %2$s',
		last_run_nothing: 'nothing to send.',
		streak_one: '{Billing} refused what was sent in the last run; at 3 in a row this turns itself off.',
		streak_many: '{Billing} refused what was sent in the last %s runs in a row; at 3 in a row this turns itself off.',
		streak_one_off: '{Billing} refused what was sent in the last run.',
		streak_many_off: '{Billing} refused what was sent in the last %s runs in a row.',
		signin_ok: 'Signed in to {billing}.',
		signin_ok_until: 'Signed in to {billing} until %s.',
		signin_due: 'The sign-in to {billing} needs renewing. It renews by itself once {billing} answers; nothing is sent until then.',
		signin_reconnect: 'The sign-in to {billing} has ended. An administrator connects it again under Zorderz → Credentials; nothing is sent until then.',
		signin_missing: 'This site has no working sign-in to {billing}. Nothing is sent until there is one.',
		owing: 'Invoices still owing: mark them sent in {billing}, with its reminders off',
		owing_on: 'On: once its payments are in, an invoice with money still owing is marked sent, only if it was emailed from the desk and only when its late reminders are off.',
		owing_off: 'Off: an invoice with money still owing stays a draft in {billing}.',
		owing_ask: 'Mark invoices that still owe money as sent in {billing}? Only once their payments are in, and only when {billing} has late reminders off for that invoice, so nobody is emailed.',

		away: 'When {billing} does not answer',
		away_on: 'On: while {billing} does not answer, Estimates works on with this desk. New estimates, changes and emails go out as always, and get to {billing} by themselves later.',
		away_off: 'Off: while {billing} does not answer, a new estimate stays in Estimates until somebody approves it again, and one that is in {billing} cannot be changed or sent.',
		away_ask: 'Turn it on? While {billing} does not answer, Estimates keeps new work on this desk, emails it from here, and sends it to {billing} later, each one once.',
		away_own: 'Estimates and this desk',
		away_own_on: 'On: what is made in Estimates can be emailed from there, and its customer opens and approves it on its own page.',
		away_own_off: 'Off: what is made in Estimates can be printed, not emailed.',
		away_own_ask: 'Turn it on? An estimate made in Estimates then gets a number of this desk, can be emailed, and its customer approves it on its own page.',
		away_try: 'Practice for 30 minutes',
		away_try_hint: 'Practice shows how it goes: for you alone, and for test customers only, {billing} then does not answer.',
		away_trying: 'Practice until %s: for you, {billing} does not answer about test customers. Make an estimate for one in Estimates.',
		away_try_end: 'End practice',
		in_estimates: 'This estimate is kept in Estimates: it is changed, approved and sent there.',

		/* ---- Admin: the payment schedule ---- */
		schedule: 'Payment schedule and agreement',
		sched_off: 'Off',
		sched_test: 'Test customers only',
		sched_on: 'On',
		sched_why: 'In Estimates, the payment schedule is: %1$s. Agreements: %2$s. A desk estimate gets the schedule only when all three allow it.',
		sched_a_off: 'off',
		sched_a_test: 'test customers only',
		sched_a_on: 'on',
		sched_a_absent: 'not installed',
		sched_ask_all: 'Turn on the payment schedule for every customer? Desk estimates then carry Estimates\' payment schedule and can\'t be emailed without it.',
		sched_ask_test: 'Turn on the payment schedule for test customers only? Desk estimates for them then carry Estimates\' payment schedule and can\'t be emailed without it.',
		sched_ask_part: 'Turn on the payment schedule? While Estimates or Agreements is set to test customers only, only those get it. Their desk estimates then carry Estimates\' payment schedule and can\'t be emailed without it.',
		sched_ask_stop_est: 'Turn on the payment schedule? It is switched off in Estimates, so no desk estimate gets it until that changes.',
		sched_ask_stop_agr: 'Turn on the payment schedule? Agreements is off or not installed, so no desk estimate gets it until that changes.',
		sched_ask_stop_both: 'Turn on the payment schedule? It is switched off in Estimates, and Agreements is off or not installed, so no desk estimate gets it until both change.',

		/* ---- Admin: how to pay ---- */
		howpay: 'How to pay (on the customer\'s invoice page)',
		howpay_hint: 'Each way to pay is a name and what the customer does. {phone} in the words becomes the company phone. A way with nothing beside its name is left out.',
		howpay_label: 'Name',
		howpay_label_eg: 'e.g. Check',
		howpay_text: 'What to do',
		howpay_text_eg: 'e.g. payable and mailed to our office',
		howpay_row: 'Way to pay %s',
		howpay_add: '+ Add a way to pay',
		howpay_remove: 'Remove',
		howpay_save: 'Save how to pay',
		howpay_saved: 'Saved.',
		howpay_need: 'Give every way to pay a name.',
		howpay_none: 'None yet: the customer\'s page then has no "How to pay" part.',

		/* ---- Admin: counts ---- */
		counts: 'Counts',
		counts_unread: 'Counts could not be read just now.',
		count_docs: 'Documents',
		count_pays: 'Payments',
		count_waiting: 'Waiting %s',
		count_sending: 'Sending %s',
		count_done: 'In {billing} %s',
		count_check: 'Check by hand %s',
		count_kept: 'Kept %s',
		count_void: 'Void %s',
		count_oldest: 'Oldest waiting',
		count_approved: 'Approved by customers',
		count_accept_waiting: 'Waiting to be marked in {billing}',
		count_accept_failed: 'Could not be marked in {billing}',

		/* ---- Admin: check by hand ---- */
		check: 'Check by hand',
		check_none: 'Nothing to check.',
		check_pay: 'Payment on %s',
		check_pay_of: 'Payment of %1$s on %2$s',
		check_nobody: 'No salesperson yet',
		check_unread: 'Not read just now. Press "Read the list again" to see who it is for.',
		check_reread: 'Read the list again',
		check_again: 'Send again',
		check_back: 'Back in the line',
		check_hand: 'Entered by hand',
		check_hand_as: 'Entered in {billing} by hand as #',
		check_hand_pay: 'Entered in {billing} by hand (its number, if any)',
		check_hand_eg: 'Its number there',
		check_hand_eg_pay: 'optional',
		check_hand_bad: 'Use the number as {billing} shows it: letters, digits and simple signs only.',
		check_hand_need: 'Type the number {billing} gave it.',
		check_hand_done: 'Marked as in {billing}',

		/* ---- Admin: who a document is for ---- */
		who: 'Choose who it is for',
		who_use: 'Use this',
		who_use_for: 'Use this for %s',
		who_use_someone: 'Use this for this document',
		who_suggested: '%s (suggested: the salesperson for this {postcode})',
		who_clear: 'Clear my choice',
		who_need: 'Choose someone first.',
		who_done: 'Salesperson chosen for %s',
		who_cleared: 'Choice cleared for %s',
		who_maybe: '%s It may have been saved. Reading it again…',
		who_later: 'Chosen. The list is read again when the send finishes.',

		/* ---- Admin: notes, approvals, dates ---- */
		sync_notes: 'Notes from the last runs',
		accepts: 'Approved, not marked in {billing}',
		dates: 'Dates to check',
		dates_about: 'The app could not tell whether {billing} or a person changed these dates, so it left each one as it is. It never changes a date a person may have set.',
		dates_line: '%1$s: its date is %2$s.',
		dates_line_was: '%1$s: its date is %2$s; before the app wrote to it, it was %3$s.',
		dates_line_unread: '%s: its date could not be read.',
		dates_line_unread_was: '%1$s: its date could not be read; before the app wrote to it, it was %2$s.',
		dates_mark: '%s: {billing} may show it marked sent; the app could not tell, and sends nothing more for it.',
		dates_mark_now: '%1$s: {billing} may show it marked sent; the app could not tell, and sends nothing more for it. Its date is %2$s.',
		dates_estimate: 'Estimate %s of {billing}',
		dates_invoice: 'Invoice %s of {billing}',
		dates_all: 'Show all (%s)',
		dates_dropped_one: 'One older one was dropped to keep the list short; it is in the activity log.',
		dates_dropped_many: '%s older ones were dropped to keep the list short; each is in the activity log.',
		dates_checked: 'Checked',
		dates_gone_one: '1 date taken off the list',
		dates_gone_many: '%s dates taken off the list',
		dates_gone_none: 'Nothing came off: the list changed. Look again.',
		dates_dropped_cleared: 'The dropped count is cleared',

		/* ---- Admin: what will be sent ---- */
		plan: 'What will be sent',
		plan_about: 'The next ones in line for {billing}, oldest first, as they will go.',
		plan_reread: 'Read again',
		plan_none: 'Nothing is waiting to be sent.',
		plan_one: '1 waiting to be sent.',
		plan_many: '%s waiting to be sent.',
		plan_more: 'More are waiting after these.',
		plan_linked: 'Already in {billing}: only its payments and approval go.',
		plan_for: 'For',
		plan_for_how: '%1$s, %2$s',
		plan_for_nobody: 'Not chosen',
		plan_how_override: 'chosen by an administrator',
		plan_how_for: 'chosen on the desk',
		plan_how_maker: 'the person who made it',
		plan_location: 'Location line',
		plan_location_own: 'The document\'s own first line',
		plan_notes_end: 'Notes end with',
		plan_po: 'PO number',
		plan_po_then: '%1$s, then %2$s',
		plan_po_only: '%s (no reference)',
		plan_customer: 'Customer',
		plan_c_picked: 'The one picked on the desk',
		plan_c_estimate: 'The same as its estimate\'s',
		plan_c_email: 'Found by email, or added as new',
		plan_c_none: 'None yet',
		plan_with_id: '%1$s (#%2$s)',
		plan_new_customer: 'If there is no customer with this email yet, one is made with:',
		plan_field: '%1$s: %2$s',
		plan_ship_street: 'Ship to',
		plan_ship_street2: 'Ship to, line 2',
		plan_ship_city: 'Ship to, city',
		plan_ship_region: 'Ship to, {region}',
		plan_ship_postcode: 'Ship to, {postcode}',
		plan_ship_country: 'Ship to, country',
		plan_due: 'Due',
		plan_due_same: 'On its date',
		plan_due_one: '1 day after its date',
		plan_due_many: '%s days after its date',
		plan_estimate: 'Estimate',
		plan_l_desk: 'Linked to its estimate',
		plan_l_billing: 'Linked to the estimate of {billing} it was started from',
		plan_l_none: 'Not linked to an estimate',
		plan_l_waits: 'Waits for its estimate to go first',
		send_one: 'Send this one',
		send_one_of: 'Send this one: %s',
		send_one_this: 'Send this one: this document',
		send_ask: 'Send %s to {billing} now?',
		send_ask_this: 'Send this one to {billing} now?',
		send_yes: 'Send now',
		send_done: 'Sent to {billing}.',
		send_done_as: 'Sent. In {billing} as #%s.',
		send_not: 'It was not sent.',
		send_not_why: 'It was not sent (%s).',
		send_maybe: '%s It may have gone, so it is not sent again from here.',
		send_maybe_reading: '%s It may have gone, so it is not sent again from here. Reading the list again…',
		send_no_person: 'Choose a salesperson first.',
		send_after_estimate: 'It goes after its estimate.',
		send_estimate_unread: 'Its estimate cannot be read.',
		send_store_quiet: 'The desk\'s storage did not answer. Read again.',
		send_mixed: 'Its lines name more than one salesperson.',
		send_shared: 'Two people share these initials.',
		said_of: '%1$s: %2$s',

		/* ---- Admin: what a document's problem is (the card, and Send this one) ---- */
		problem_no_salesperson: 'No salesperson: choose one here.',
		problem_no_email_no_client: 'No email and no customer picked: add the customer\'s email on the desk, or pick the customer.',
		problem_estimate_not_sent_yet: 'Its estimate has not gone to {billing} yet: this invoice goes after it.',
		problem_not_a_desk_document: 'Not a document of the desk.',
		problem_cannot_unlock: 'This site cannot open this document.',
		problem_estimate_unreadable: 'Its estimate cannot be read in the desk\'s storage. Enter it by hand.',
		problem_salesperson_mixed: 'The document names more than one salesperson and could not be corrected. Edit it so its lines name one, or enter it by hand.',
		problem_plan_failed: 'This document could not be read for the preview.',
		problem_picked_email_differs: 'The email here differs from the picked customer\'s email in our books. It will go on the picked customer.',
		problem_linked_mismatch: 'It stands for a document already in {billing}, but not plainly which one. Nothing is sent for it. An administrator has to look at it there.',
		problem_deposit_over: 'Asks for a deposit over the limit. It goes to {billing} as written: change the wording on the desk first.',
		problem_deposit_over_fixed: 'Asks for a deposit over the limit. It can no longer be changed on the desk, so it goes to {billing} as written. Nobody is emailed.',
		problem_initials_shared: 'Two people have the initials %s. Give one of them different initials, then Send again.',
		problem_initials_shared_some: 'Two people have the same initials. Give one of them different initials, then Send again.',

		/* ---- Admin: why Send this one did not send ---- */
		send_busy: 'Another send is running. Try again in a minute.',
		send_not_waiting: 'It is not waiting to be sent, so nothing was sent.',
		send_billing_down: '{Billing} is not answering; nothing was sent.',
		send_not_found: 'That document was not found.',
		send_no_people: 'The list of salespeople could not be read, so nothing was sent. Try again in a few minutes.',
		send_store_unreachable: 'The desk\'s storage did not answer, so nothing was sent. Try again.',
		send_budget: 'There was not enough time left, so nothing was sent. Try again.',
		send_missing_body: 'Its details are missing in the desk\'s storage, so it was not sent.',
		send_sign_in_due: 'The sign-in to {billing} needs renewing first, so nothing was sent. It renews by itself once {billing} answers.',
		send_sign_in_reconnect: '{Billing} needs to be connected again first, so nothing was sent.',
		send_sign_in_missing: 'This site has no working sign-in to {billing}, so nothing was sent.',
		send_no_email: 'No email and no customer picked: add the customer\'s email on the desk, or pick the customer. Nothing was sent.',
		send_billing_refusing: '{Billing} refused it the same way as the one before it, so nothing was made. It waits in the line.',
		send_no_billing: 'No billing system is connected, so nothing was sent.',
		send_site_copy: 'This is a copy of the site, so nothing is sent from it.',

		/* ---- Admin: a run, in words ---- */
		run_done: '%s sent',
		run_found: '%s already in {billing}',
		run_back: '%s back in the line',
		run_check: '%s to check by hand',
		run_stuck: '%s moved to Check by hand',
		run_marked: '%s marked sent',
		run_left_draft: '%s left as drafts',
		run_accepted: '%s marked accepted',
		run_accept_failed: '%s not marked accepted',
		run_refs: '%s references set',
		run_no_salesperson: '%s with no salesperson',
		run_no_email: '%s waiting for an email',
		run_off: 'Sending is off.',
		run_not_configured: 'The desk is not set up on this site.',
		run_site_copy: 'This is a copy of the site, so nothing is sent from it.',
		run_busy: 'Another run was going, so this one did nothing.',
		run_no_billing: 'No billing system is connected on this site, so nothing was sent.',
		run_budget: 'It ran out of time; the rest waits for the next run.',
		run_store_unreachable: 'The desk\'s storage did not answer; the rest waits for the next run.',
		run_billing_down: '{Billing} is not answering; the rest waits for the next run.',
		run_billing_refusing: '{Billing} refused two in a row the same way; the rest waits for the next run.',
		run_no_people: 'The list of salespeople could not be read, so estimates and invoices waited; payments went on.',
		run_unseal_failed: 'The next one in line could not be opened with this site\'s key; the run stopped there.',
		run_missing_body: 'The next ones in line could not be opened; the run stopped there.',
		run_no_record: 'This site could not keep its own record of what it sends, so it sent nothing more.',
		run_no_progress: 'Nothing more could be sent this time; the run stopped.',
		run_no_email_why: 'The oldest documents waiting have no email, so the ones behind them wait. Add their emails on the desk.',
		run_error: 'Something went wrong; the run stopped.',
		run_sign_in_due: 'The sign-in to {billing} needs renewing first, so nothing was sent. It renews by itself once {billing} answers.',
		run_sign_in_reconnect: '{Billing} needs to be connected again first, so nothing was sent.',
		run_sign_in_missing: 'This site has no working sign-in to {billing}, so nothing was sent.',
		run_paused: 'It turned itself off after three runs in a row stopped because {billing} refused what was sent. Look at Check by hand, then turn it on again.',

		/* ---- Admin: notes that come as a code ---- */
		note_no_salesperson: 'No salesperson: choose one here, then press Send again.',
		note_estimate_in_check: 'Its estimate is on this list too: fix that one first, then press Send again on both.',
		note_salesperson_mixed: 'The document names more than one salesperson and could not be corrected. Enter it by hand.',
		note_no_email_client: 'No email to find the customer by. Enter it by hand, then press Entered by hand.',
		note_invoice_gone: '{Billing} no longer has the invoice this payment is for. If the payment still stands, record it by hand, then press Entered by hand.',
		note_tried_before: 'It was tried before and the desk\'s storage no longer says how that ended, so it may already be in {billing}. Look there, then press Send again.',
		note_interrupted: 'It was interrupted while it was being sent, so it may already be in {billing}.',
		note_body_missing: 'Its details are missing in the desk\'s storage, so it was not sent. Enter it by hand.',
		note_extra_fields_refused: '{Billing} refused the new customer\'s extra details (company, phones, shipping, note); it was made with the usual ones.',
		note_date_moved: '{Billing} moved this document\'s date and it was not put back.',
		note_date_put_back: '{Billing} moved documents\' dates when the app wrote to them; the app put each back.',
		note_not_emailed: 'This invoice still owes money and was never emailed, so it stays a draft; nobody is emailed.',
		note_no_email: 'The oldest documents waiting have no email: add their emails on the desk so the rest can go.',
		note_lead_not_made: 'The CRM did not take the lead after several tries.',
		note_lead_two: 'The estimate already has a lead, so the desk\'s own lead was left as it is.',
		note_lead_not_finished: 'The lead in the CRM was made, but not everything was written on it.',
		note_agreement_due: 'It was approved on the desk. Its agreement is due: open it in Estimates and press Approve, then Send.'
	};

	/** This page's words: the site's own language where the server sent it, else the ones above. */
	var W = Object.assign({}, WORDS);
	(function (own) {
		if (!own || typeof own !== 'object') { return; }
		Object.keys(WORDS).forEach(function (k) { if (typeof own[k] === 'string' && own[k] !== '') { W[k] = own[k]; } });
	}((window.zestDesk || {}).words));

	/** zest_desk_boot's answer: who this is, the people, the billing system, the ways to pay. */
	var BOOT = {};

	/** The connected billing system: is there one, and what the screens call it. Without one the desk never speaks of it. */
	function billing() {
		var b = BOOT.billing && typeof BOOT.billing === 'object' ? BOOT.billing : {};
		return { on: b.connected === true, name: String(b.name == null ? '' : b.name).trim() || W.billing };
	}
	/** A sentence of WORDS with its blanks filled in. What is filled in is never read again for blanks. */
	function say(key) {
		var args = arguments, n = 0, t = W[key];
		if (typeof t !== 'string') { return String(key); }
		return t.replace(/\{(billing|Billing|postcode|region)\}|%(?:(\d+)\$)?s/g, function (m, token, at) {
			if (token === 'billing') { return billing().name; }
			if (token === 'Billing') { var b = billing().name; return b.charAt(0).toUpperCase() + b.slice(1); }
			if (token === 'postcode' || token === 'region') { return addressWord(token); }
			var v = args[at ? parseInt(at, 10) : ++n];
			return v == null ? '' : String(v);
		});
	}
	/** Is there a sentence under this key? */
	function hasWords(key) { return Object.prototype.hasOwnProperty.call(W, key); }
	/** The sentence for an estimate or for an invoice: key_estimate, key_invoice. */
	function sayFor(key, kind) {
		var a = Array.prototype.slice.call(arguments, 2);
		return say.apply(null, [key + '_' + (kind === 'invoice' ? 'invoice' : 'estimate')].concat(a));
	}
	/** A code there are no words for: shown as it is, its underscores as spaces. */
	function bare(code) { return String(code == null ? '' : code).replace(/_/g, ' '); }
	/** A number of the billing system, without a "#" of its own (the sentence writes one). */
	function numberOf(v) { return String(v == null ? '' : v).replace(/^\s*#/, '').trim(); }

	function kit() { return (window.ZDZ && window.ZDZ.ui) ? window.ZDZ.ui : null; }
	/** The business's own settings on the page: its language, currency sign, units and address words. */
	function pageData() { return window.zdzData && typeof window.zdzData === 'object' ? window.zdzData : {}; }
	function l10n() { var x = pageData().l10n; return x && typeof x === 'object' ? x : {}; }
	function addressWord(which) {
		var K = kit();
		if (which === 'postcode') { return K && K.postcodeLabel ? K.postcodeLabel() : 'ZIP'; }
		return K && K.regionLabel ? K.regionLabel() : 'State';
	}
	function locale() { var K = kit(); return K && K.locale ? K.locale() : 'en-US'; }
	function sign() { var K = kit(); return K && K.sign ? K.sign() : '$'; }

	/* ================================================================== the rules (no page needed) */

	/** The server's limits: lines; the highest price of one line and the highest total, in cents (its answer has them in the business's currency). */
	function maxLines() { return whole((BOOT.limits || {}).lines) || 60; }
	function maxRate() { return whole((BOOT.limits || {}).rate) || 10000000; }
	function maxTotal() { return whole((BOOT.limits || {}).total) || 100000000; }
	/** Letters of a document's own number: no 0, O, 1, I or L, so it is read aloud cleanly. And of a payment's id. */
	var NUMBER_LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
	var ID_LETTERS = 'abcdefghijklmnopqrstuvwxyz234567';
	/** A number never reads like an access code: the site cuts such words from everything it sends. */
	var CODE_WORDS = /GATE|CODE|LOCK|KEY|PIN/;
	/** An id and a document number in the billing system: opaque text, as the server takes them. */
	var ID_OK = /^[0-9A-Za-z_.:-]{1,64}$/;
	var NUMBER_OK = /^(?=.*[\p{L}\p{N}])(?!0+ )(?:(?=[^ ]+$)|(?=.*\p{N})(?=[^ ]+(?: [^ ]+){1,2}$))[\p{L}\p{N}№°. \/_:#-]{1,40}$/u;   // class-zdz-doc-number.php
	/** Refusals that may hide work that was done: the store did not answer, or its answer could not be read. */
	var MAYBE_CODES = ['unreachable', 'bad_answer', 'server_error', 'unsure'];

	/** A number of text or a figure as a whole number of at least 0. */
	function whole(v) { var n = parseInt(v, 10); return n > 0 ? n : 0; }
	function text(v) { return v == null || typeof v === 'object' ? '' : String(v); }
	/** One line as a person reads it: single spaces, none at the ends. */
	function flat(v) { return text(v).replace(/\s+/g, ' ').trim(); }

	/* ------------------------------------------------------------------ money: the server's own rules */

	/*
	 * Two kinds of text. What the server sends ("1234.50", a quantity "1.5") always has a point: toCents() and qtyOk() read
	 * it. What a person types follows the business's own number format: typedCents() and typedQty() read it, and what the
	 * page itself puts into a box is written for them by centsTyped() and asTyped().
	 */

	/** PHP's trim(): ASCII spaces only. */
	function phpTrim(v) { return String(v == null ? '' : v).replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, ''); }
	/** Every space PHP's \s knows with /u. */
	var SPACES = /[\t\n\x0B\f\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]+/g;
	/**
	 * An amount written with a decimal point, in cents (ZEST_Docs_Gate::cents()): "$1,234.50" is 123450; commas only as
	 * thousands separators ("12,50" is refused, never read as 1,250); ".5" is 50; at most 9 digits before the point and 2
	 * after. null: not an amount.
	 */
	function toCents(v) {
		var s = String(v == null ? '' : v).split('$').join('');
		var mark = sign();
		if (mark) { s = s.split(mark).join(''); }
		s = s.replace(SPACES, '');
		if (/^-?\d{1,3}(,\d{3})+(\.\d{0,2})?$/.test(s)) { s = s.replace(/,/g, ''); }
		if (/^-?\.\d{1,2}$/.test(s)) { s = s.replace('.', '0.'); }
		if (!/^-?\d{1,13}(\.\d{0,2})?$/.test(s)) { return null; }
		var parts = (s.replace('-', '') + '.').split('.');
		var c = parseInt(parts[0], 10) * 100 + parseInt((parts[1] + '00').slice(0, 2), 10);
		return s.charAt(0) === '-' ? -c : c;
	}
	/** The smallest sum of the business's currency in cents: 1, or 100 where the currency has none (yen, won). */
	function unit() { var K = kit(); return K && K.minorDigits && K.minorDigits() === 0 ? 100 : 1; }
	/** An amount as a person typed it, in cents (ZEST_Docs_Gate::typed_cents()): "1.234,50" where the business writes that. null: not one, two readings, or cents the currency does not have. */
	function typedCents(v) {
		var K = kit(), plain = K && K.readNumber ? K.readNumber(v, 2, true) : v, c = plain === null ? null : toCents(plain);
		return c === null || c % unit() !== 0 ? null : c;
	}
	/** A quantity as a person typed it, with a point (ZEST_Docs_Gate::typed_qty()): "1,5" is "1.5" where the business writes a comma. null: not one. */
	function typedQty(v) {
		var K = kit(), plain = K && K.readNumber ? K.readNumber(phpTrim(v), 4, false) : phpTrim(v);
		return plain !== null && qtyOk(plain) ? plain : null;
	}
	/** A number of the server's as this business types it: "1234.50" is "1234,50" with a decimal comma. */
	function asTyped(v) { var K = kit(); return K && K.typedNumber ? K.typedNumber(text(v)) : text(v); }
	/** Lines of a stored document as the editor's boxes take them. (A draft's are what the person typed: they stay as they are.) */
	function linesAsTyped(lines) {
		return (Array.isArray(lines) ? lines : []).map(function (l) { l = l && typeof l === 'object' ? l : {}; return Object.assign({}, l, { qty: asTyped(l.qty), rate: asTyped(unit() === 1 ? l.rate : text(l.rate).replace(/\.0+$/, '')) }); });
	}
	/** Does the business write numbers as the screens' own sentences do ("1,234.56")? Any other is shown an example of its own. */
	function plainMarks(quantity) { var x = l10n(); return (quantity || unit() === 1) && x.decimal !== ',' && (typeof x.thousands !== 'string' || x.thousands === ','); }
	/** That example: "1.234,50"; of a quantity "1,5". */
	function likeThis(amount) { var K = kit(); return K && K.numberExample ? K.numberExample(amount) : (amount ? '1,234.50' : '1.5'); }
	/** A quantity: up to 6 digits, up to 4 decimals. */
	function qtyOk(q) { return /^\d{1,6}(\.\d{1,4})?$/.test(String(q)); }
	/**
	 * A line's amount in cents (ZEST_Docs_Gate::line_cents()): quantity x 10,000 as an integer, x the price, + 5,000, / 10,000
	 * rounded down. In parts, so no step passes 2^53 up to the highest total a document may have. A currency without cents is
	 * rounded to its whole unit. null: not a quantity.
	 */
	function lineCents(qty, rateCents) {
		var q = phpTrim(qty);
		if (!qtyOk(q) || rateCents == null || rateCents < 0 || rateCents !== Math.floor(rateCents)) { return null; }
		var parts = (q + '.').split('.');
		var u = unit(), n = parseInt((parts[1] + '0000').slice(0, 4), 10);
		var full = parseInt(parts[0], 10) * rateCents + n * Math.floor(rateCents / 10000), part = n * (rateCents % 10000);
		return u * (Math.floor(full / u) + Math.floor(((full % u) * 10000 + part + 5000 * u) / (10000 * u)));
	}
	/** Cents as the business writes money. */
	function money(cents) {
		var K = kit();
		if (K && K.money) { return K.money(cents / 100); }
		return (cents < 0 ? '-' : '') + sign() + (Math.abs(cents) / 100).toLocaleString(locale(), { minimumFractionDigits: unit() === 1 ? 2 : 0, maximumFractionDigits: unit() === 1 ? 2 : 0 });
	}
	/** The server's money ("1234.50") as the business writes it; '' when it is not money. */
	function showMoney(s) { var c = toCents(s); return c == null ? '' : money(c); }
	/** Cents as this business types a price: "850.00", "850,00"; "850" where the currency has no cents. */
	function centsTyped(c) { var p = c % 100; if (unit() !== 1 && p === 0) { return String(c / 100); } return asTyped(Math.floor(c / 100) + '.' + (p < 10 ? '0' : '') + p); }

	/* ------------------------------------------------------------------ dates and times, in the business's own style */

	/**
	 * The store's time as a Date, or null for anything that is not an ISO time (a browser makes a date out of almost any
	 * words). No zone means UTC, as the store writes.
	 */
	function isoDate(iso) {
		iso = text(iso);
		if (!/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d\d:?\d\d)?$/.test(iso)) { return null; }
		var d = new Date(iso.replace(' ', 'T') + (/Z$|[+-]\d\d:?\d\d$/.test(iso) ? '' : 'Z'));
		return isNaN(d.getTime()) ? null : d;
	}
	function clock(d) {
		var o = { hour: 'numeric', minute: '2-digit' };
		if (typeof l10n().hour12 === 'boolean') { o.hour12 = l10n().hour12; }
		return d.toLocaleTimeString(locale(), o);
	}
	/** Kept on one line on a phone. */
	function together(s) { return s.replace(/\s+/g, '\u00A0'); }
	/** "Dec 17 at 2:05 PM" in this device's time, with the year when it is not this year; '' when it is not a time. */
	function whenAt(iso) {
		var d = isoDate(iso);
		if (!d) { return ''; }
		var day = { month: 'short', day: 'numeric' };
		if (d.getFullYear() !== new Date().getFullYear()) { day.year = 'numeric'; }
		return say('day_at', together(d.toLocaleDateString(locale(), day)), together(clock(d)));
	}
	/** "Mar 21, 2027": always with its year. */
	function dayOf(iso) {
		var d = isoDate(iso);
		return d ? together(d.toLocaleDateString(locale(), { month: 'short', day: 'numeric', year: 'numeric' })) : '';
	}
	/** 'YYYY-MM-DD' as a count of days (no clock, no zone), or NaN when it is not a real day. */
	function dayNo(v) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text(v));
		if (!m) { return NaN; }
		var y = +m[1], mo = +m[2], d = +m[3], t = Date.UTC(y, mo - 1, d), x = new Date(t);
		return x.getUTCFullYear() === y && x.getUTCMonth() === mo - 1 && x.getUTCDate() === d ? Math.round(t / 864e5) : NaN;
	}
	/** A count of days back as 'YYYY-MM-DD'. */
	function ymdOf(n) { return new Date(n * 864e5).toISOString().slice(0, 10); }
	/** 'YYYY-MM-DD' written out ("December 31, 2026"); '' when it is not a real day. */
	function longDate(v) {
		var n = dayNo(v);
		return isNaN(n) ? '' : new Date(n * 864e5).toLocaleDateString(locale(), { timeZone: 'UTC', year: 'numeric', month: 'long', day: 'numeric' });
	}
	/** 'YYYY-MM-DD' in figures, the business's way; anything else as given. */
	function shortDate(v) { var K = kit(); return K && K.ymd ? K.ymd(v) : text(v); }
	/** A year before a day, as the server works it out (29 February goes to 1 March). */
	function yearBefore(today) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text(today));
		if (!m) { return ''; }
		var y = parseInt(m[1], 10) - 1;
		return m[2] === '02' && m[3] === '29' ? y + '-03-01' : y + '-' + m[2] + '-' + m[3];
	}
	/** A due date as the server takes it: on or after the invoice's date, and within 365 days of it. */
	function dueOk(due, issued) {
		var n = dayNo(due), i = dayNo(issued);
		if (isNaN(n)) { return false; }
		return isNaN(i) || (n >= i && n - i <= 365);
	}
	/** An invoice's due date (due_date: '' or a day); never the money owed. */
	function dueDateOf(d) { return d && !isNaN(dayNo(d.due_date)) ? String(d.due_date) : ''; }

	/* ------------------------------------------------------------------ text, as the server cleans it */

	/** Every control and format character but the joiners letters and emoji need, and a flag's tag characters. */
	var UNSEEN = (function () {
		try { return new RegExp('(?![\\u200C\\u200D\\u{E0020}-\\u{E007F}])[\\p{Cc}\\p{Cf}]', 'gu'); }
		catch (e) { return /[\x00-\x08\x0E-\x1F\x7F-\x9F\xAD\u061C\u180E\u200B\u200E\u200F\u202A-\u202E\u2060-\u2064\u2066-\u206F\uFEFF\uFFF9-\uFFFB]/g; }
	}());
	/** Tag characters stay only inside a flag (a black flag, tags, the end tag). */
	var FLAG_TAGS = (function () {
		try { return new RegExp('(\\u{1F3F4}[\\u{E0020}-\\u{E007E}]+\\u{E007F})|[\\u{E0020}-\\u{E007F}]+', 'gu'); } catch (e) { return null; }
	}());
	/** The first n characters (whole ones, not halves of a pair). */
	function cutTo(s, n) { var a = Array.from(s); return a.length > n ? a.slice(0, n).join('') : s; }
	/** ZEST_Desk::plain(), cut: what the server keeps of a one-line field. */
	function srvLine(v, max) {
		var s = String(v == null ? '' : v).replace(/[\t\n\x0B\f\r\x85\u2028\u2029]+/g, ' ').replace(UNSEEN, '');
		if (FLAG_TAGS) { s = s.replace(FLAG_TAGS, function (m, flag) { return flag || ''; }); }
		return cutTo(phpTrim(s.replace(SPACES, ' ')), max);
	}
	/** What it keeps of a field of several lines. */
	function srvText(v, max) { return cutTo(phpTrim(String(v == null ? '' : v).replace(/\r\n|\r/g, '\n').replace(/[\x00-\x08\x0B-\x1F\x7F]+/g, ' ')), max); }
	/** The email, the phones, the fax and the postal codes take no joiner characters. */
	function noJoiners(v) { return String(v == null ? '' : v).replace(/[\u200C\u200D]/g, ''); }

	/* ------------------------------------------------------------------ the customer */

	/** The customer's fields in the order they are kept, each with its longest value (ZEST_Desk::CUSTOMER_FIELDS). */
	var CUSTOMER = [['first', 100], ['last', 200], ['company', 200], ['email', 200], ['phone', 50], ['phone_home', 50], ['phone_work', 50], ['fax', 50],
		['street', 200], ['street2', 200], ['city', 100], ['state', 50], ['zip', 20], ['country', 60],
		['ship_street', 200], ['ship_street2', 200], ['ship_city', 100], ['ship_state', 50], ['ship_zip', 20], ['ship_country', 60], ['tax_no', 60], ['note', 1000]];
	var FIELDS = CUSTOMER.map(function (x) { return x[0]; });
	var SHIP_FIELDS = FIELDS.filter(function (k) { return k.indexOf('ship_') === 0; });
	/** What a customer picked in the business's books fills in. */
	var PICKED_FIELDS = ['first', 'last', 'company', 'email', 'phone', 'phone_home', 'phone_work', 'street', 'street2', 'city', 'state', 'zip'];

	/** A customer with every field, whatever came. */
	function customerIn(c) {
		var out = {};
		c = c && typeof c === 'object' ? c : {};
		FIELDS.forEach(function (k) { out[k] = text(c[k]); });
		return out;
	}
	/** The name a customer goes by, as the server makes it: first and last, or the company when both are empty. */
	function customerName(c) {
		var n = phpTrim(srvLine(c.first, 100) + ' ' + srvLine(c.last, 200));
		return n !== '' ? n : srvLine(c.company, 200);
	}
	function emailShaped(a) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(a); }
	/** An address the server takes exactly as typed (it refuses one it would have to change). */
	var EMAIL_AS_TYPED = /^[A-Za-z0-9!#$%&'*+\/=?^_`{|}~.-]+@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/;
	function emailAsTyped(a) { return a.length >= 6 && a.length <= 254 && EMAIL_AS_TYPED.test(a); }

	/* ------------------------------------------------------------------ the reference */

	/** The postal code as a reference starts with it: five digits (a longer US code is cut to them), or a code all of digits. */
	function referencePostal(zip) {
		var m = /^[\t\n\x0B\f\r ]*(\d{5})(?:\D|$)/.exec(zip) || /^[\t\n\x0B\f\r ]*(\d{3,10})[\t\n\x0B\f\r ]*$/.exec(zip);
		return m ? m[1] : '';
	}
	/**
	 * The reference the server would write (ZEST_Desk::suggest_reference()): the postal code, and the code of the first
	 * product a line names. `ref` is zest_desk_boot's: write, how the two are put together ("{postal}-{category}"; empty:
	 * this business writes none), sep, its separator, words, [ [ word, code ], ... ] in the order they are looked for, and
	 * coded: no reference unless a line names one of them. A line that says where or when names no product.
	 */
	function suggestReference(customer, lines, ref) {
		ref = ref && typeof ref === 'object' ? ref : {};
		var postal = referencePostal(srvLine(noJoiners((customer || {}).zip), 20)), code = '';
		var words = (Array.isArray(ref.words) ? ref.words : []).filter(function (w) { return Array.isArray(w) && text(w[0]) !== '' && text(w[1]) !== ''; });
		if (!postal || !text(ref.write)) { return ''; }
		(Array.isArray(lines) ? lines : []).some(function (l) {
			l = l && typeof l === 'object' ? l : {};
			var s = (srvLine(l.name, 200) + ' ' + srvText(l.description, 2000)).toLowerCase();
			return !/\b(location|appt)/.test(s) && words.some(function (w) { if (s.indexOf(text(w[0])) !== -1) { code = text(w[1]); } return code !== ''; });
		});
		return ref.coded === true && code === '' ? '' : fillReference(text(ref.write), text(ref.sep), postal, code);
	}
	/** As ZDZ_Doc_Conventions::format_reference() fills it in: no separator or space at either end, and none twice in a row. */
	function fillReference(write, sep, postal, category) {
		var out = write.split('{postal}').join(postal).split('{category}').join(category).split('{source}').join(''), ends = sep + ' ', from = 0, to = out.length;
		while (from < to && ends.indexOf(out.charAt(from)) !== -1) { from++; }
		while (to > from && ends.indexOf(out.charAt(to - 1)) !== -1) { to--; }
		out = out.slice(from, to);
		if (sep) { out = out.replace(new RegExp(sep.replace(/[.*+?^${}()|[\]\\\/-]/g, '\\$&') + '+', 'g'), function () { return sep; }); }
		return phpTrim(out);
	}

	/* ------------------------------------------------------------------ salesperson codes in a line */

	/** A "(AB)" group, or "(AB/CD)", as the paperwork's readers find one; its members split as they split them. */
	var CODE_GROUP = /\([\t\n\x0B\f\r ]*([A-Za-z]{2,4}(?:[\t\n\x0B\f\r ]*(?:\/|&|,|\band\b)[\t\n\x0B\f\r ]*[A-Za-z]{2,4})*)[\t\n\x0B\f\r ]*\)/g;
	var CODE_SPLIT = /[\t\n\x0B\f\r ]*(?:\/|&|,|\band\b)[\t\n\x0B\f\r ]*/i;
	/** The codes in this text that are somebody's ({ AB: true } in known), in the order they come, once each. */
	function codesIn(v, known) {
		var out = [];
		String(v == null ? '' : v).replace(CODE_GROUP, function (m, group) {
			group.toUpperCase().split(CODE_SPLIT).forEach(function (c) {
				if (c !== '' && c !== 'AND' && known[c] === true && out.indexOf(c) === -1) { out.push(c); }
			});
			return m;
		});
		return out;
	}
	/** Everybody's codes, as zest_desk_boot answered them: { AB: true }. */
	function knownCodes(boot) {
		var out = {};
		(boot && Array.isArray(boot.codes) ? boot.codes : []).forEach(function (c) { var x = text(c).trim().toUpperCase(); if (/^[A-Z]{2,4}$/.test(x)) { out[x] = true; } });
		return out;
	}
	/** Whose code it is: the one person of the For list who has it, else ''. */
	function whoseCode(boot, code) {
		var hits = (boot && Array.isArray(boot.people) ? boot.people : []).filter(function (p) { return p && typeof p === 'object' && text(p.initials).trim().toUpperCase() === code; });
		return hits.length === 1 ? text(hits[0].name).trim() : '';
	}

	/* ------------------------------------------------------------------ who a document is for */

	/** A person as "Name (AB)". */
	function personName(p) {
		p = p && typeof p === 'object' ? p : {};
		var n = text(p.name), x = text(p.initials);
		return n + (x ? (n ? ' ' : '') + '(' + x + ')' : '');
	}
	/** The salesperson the server says a document has ({ uid, name, initials, how: override | for | maker }), or null. */
	function salespersonOf(d) {
		var p = d && typeof d === 'object' ? d.salesperson : null;
		return p && typeof p === 'object' && p.uid != null && String(p.uid) !== '' ? p : null;
	}

	/* ------------------------------------------------------------------ lines */

	/**
	 * More lines than a document takes? The closing line the server adds itself (at no charge) is not one of them, so one
	 * free line may stand above the limit. `list`: each line's price as typed.
	 */
	function tooManyLines(prices) {
		var free = prices.some(function (p) { return !typedCents(phpTrim(p)); });
		return prices.length > maxLines() + (free ? 1 : 0);
	}
	/**
	 * The lines as Save sends them. `typed`: [ { name, description, qty, rate } ] as they stand in the editor, none of them
	 * empty. Answers { lines, total, problem }: the first problem in words, said of the line by its place, or ''.
	 */
	function readLines(typed) {
		var out = { lines: [], total: 0, problem: '' };
		typed.forEach(function (t, i) {
			if (out.problem) { return; }
			var n = i + 1, name = text(t.name).trim(), rate = phpTrim(t.rate), qty = phpTrim(t.qty) || '1', q = typedQty(qty), c = typedCents(rate);
			if (!name) { out.problem = say('need_item', n); return; }
			if (q == null) { out.problem = plainMarks(true) ? say('bad_qty', n) : say('bad_qty_like', n, likeThis(false)); return; }
			if (c == null || c < 0) { out.problem = plainMarks() ? say('need_price', n) : say('need_price_like', n, likeThis(true)); return; }
			if (c > maxRate()) { out.problem = say('high_price', n, money(maxRate())); return; }
			out.total += lineCents(q, c);
			out.lines.push({ name: name, description: text(t.description).trim(), qty: qty, rate: rate });   // sent as typed: the server reads them by the same rules
		});
		if (out.problem) { return out; }
		if (!out.lines.length) { out.problem = say('need_line'); }
		else if (tooManyLines(out.lines.map(function (l) { return l.rate; }))) { out.problem = say('max_lines', maxLines()); }
		else if (out.total > maxTotal()) { out.problem = say('high_total', money(maxTotal())); }
		return out;
	}

	/* ------------------------------------------------------------------ the price search */

	var PRICE_SHOWN = 8, PRICE_MIN = 2, PRICE_MAX = 3000;
	/** Words from a price list that still have to be filled in: "[Color]". */
	var FILL_IN = /\[[A-Za-z][^\[\]\r\n]{0,39}\]/;
	/** Lower case, accents off, quotes and the multiplication sign as they are typed on a keyboard. */
	function fold(s) {
		s = String(s == null ? '' : s);
		try { s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, ''); } catch (e) { /* accents stay */ }
		return s.toLowerCase().replace(/[\u2018\u2019\u2032]/g, '\'').replace(/[\u201c\u201d\u2033]/g, '"').replace(/\u00d7/g, 'x').replace(/\s+/g, ' ').trim();
	}
	/** zest_desk_prices' answer as the editor searches it; an answer that is not one is a list of nothing. */
	function priceModel(r) {
		r = r && typeof r === 'object' ? r : {};
		var items = [];
		(Array.isArray(r.items) ? r.items : []).slice(0, PRICE_MAX).forEach(function (it) {
			if (!it || typeof it !== 'object' || text(it.item).trim() === '') { return; }
			var pc = it.price_cents;
			var x = { item: text(it.item).trim(), desc: text(it.desc).trim(), hint: text(it.hint).trim(), group: text(it.group).trim(),
				price: typeof pc === 'number' && pc === Math.floor(pc) && pc > 0 && pc <= maxRate() ? pc : null };
			x.start = fold(x.item);
			x.hay = [x.item, x.desc, text(it.words), text(it.sku), x.group].map(fold).join(' \u0001 ');
			items.push(x);
		});
		var version = function (o) { return o && typeof o === 'object' ? text(o.version).trim() : ''; };
		return { items: items, guide: version(r.guide), book: version(r.book) };
	}
	/** Does this word start a word there? */
	function startsWord(hay, w) {
		for (var at = hay.indexOf(w); at !== -1; at = hay.indexOf(w, at + 1)) {
			if (at === 0 || !/[a-z0-9]/.test(hay.charAt(at - 1))) { return true; }
		}
		return false;
	}
	/**
	 * What matches: every word typed is in the item, its description, the list's own words for it or its group, in any
	 * order. First the items that start with what is typed, then those where every word starts a word, then the rest; within
	 * each, the list's own order. At most 8.
	 */
	function priceFind(model, q) {
		var f = fold(q);
		if (!model || !model.items.length || Array.from(f).length < PRICE_MIN) { return []; }
		var ws = f.split(' '), tiers = [[], [], []];
		model.items.forEach(function (it) {
			if (!ws.every(function (w) { return it.hay.indexOf(w) !== -1; })) { return; }
			tiers[it.start.indexOf(f) === 0 ? 0 : (ws.every(function (w) { return startsWord(it.hay, w); }) ? 1 : 2)].push(it);
		});
		return tiers[0].concat(tiers[1], tiers[2]).slice(0, PRICE_SHOWN);
	}
	/** Which lists the prices come from, in words. (The catalog's own version is a counter, which says nothing to a person.) */
	function priceSource(model) {
		if (model.guide) { return model.book ? say('prices_both', model.book) : say('prices_catalog'); }
		return model.book ? say('prices_book', model.book) : '';
	}

	/* ------------------------------------------------------------------ the deposit limit */

	/** The server's { findings: [ { where, words, why, sure, fixable } ], blocking, limit }, or null: nothing to say. */
	function depFindings(dep) { return dep && typeof dep === 'object' && Array.isArray(dep.findings) ? dep.findings.filter(function (f) { return f && typeof f === 'object'; }) : []; }
	/** A sure ask holds the email; a possible one only warns. */
	function depSure(f) { return !!f && f.sure !== false; }
	function depBlocking(dep) {
		if (!dep || typeof dep !== 'object') { return 0; }
		var n = parseInt(dep.blocking, 10);
		return n >= 0 ? n : depFindings(dep).filter(depSure).length;
	}
	/** A sentence about the limit, with its amount when the server gave one. */
	function limitWords(key, limit) { limit = text(limit).trim(); return limit ? say(key + '_limit', limit) : say(key); }

	/* ------------------------------------------------------------------ the state of a document */

	/** One level of what the customer did with their link ({ first, last, count }): how many times. */
	function seen(view, level) { var x = view && typeof view === 'object' ? view[level] : null; return x && typeof x === 'object' ? whole(x.count) : 0; }
	function wasViewed(d) { return seen(d.customer_view, 'viewed') > 0 || seen(d.customer_view, 'engaged') > 0; }   // scrolled means it was seen
	/** Edit only where the server allows it, and never once the customer approved. */
	function canEdit(d) { return !!d.editable && !d.approved_at; }

	/**
	 * A document's state in chips, [ [ words, tone ] ]: paid, emailed, and (in a list) approved or viewed; then where it
	 * stands with the billing system. What has reached it, or needs a person, is said even when none is connected now;
	 * "Waiting for" only while one is.
	 */
	function stateChips(d, inList) {
		var out = [], total = toCents(d.total), paid = toCents(d.paid) || 0;
		if (d.status === 'void') { return [[say('chip_void'), 'void']]; }
		if (d.kind === 'invoice' && total != null && total > 0) {
			if (paid >= total) { out.push([say('chip_paid'), 'ok']); }
			else if (paid > 0) { out.push([say('chip_part'), 'warn']); }
		}
		out.push(d.status === 'emailed' || d.emailed_at ? [say('chip_emailed'), 'info'] : [say('chip_draft'), 'neutral']);
		if (inList) {
			if (d.kind === 'estimate' && d.approved_at) { out.push(d.approved_changed === true ? [say('chip_changed'), 'warn'] : [say('chip_approved'), 'ok']); }
			else if (wasViewed(d)) { out.push([say('chip_viewed'), 'neutral']); }
		}
		if (d.fb_state === 'done') { out.push([numberOf(d.fb_number) ? say('chip_in_as', numberOf(d.fb_number)) : say('chip_in'), 'ok']); }
		else if (d.fb_state === 'check') { out.push([say('chip_check'), 'error']); }
		else if (billing().on && (d.fb_state === 'waiting' || d.fb_state === 'sending')) { out.push([say('chip_waiting'), 'warn']); }
		return out;
	}
	/** A payment's own state there, or null. */
	function payChip(p) {
		if (!p || p['void']) { return null; }
		if (p.fb_state === 'done') { return [say('pay_in'), 'ok']; }
		if (p.fb_state === 'check') { return [say('chip_check'), 'error']; }
		return billing().on && (p.fb_state === 'waiting' || p.fb_state === 'sending') ? [say('chip_waiting'), 'warn'] : null;
	}

	/** The ways a payment can be recorded, as the business has them: [ { key, label, number } ]. */
	function payMethods() {
		var list = Array.isArray(BOOT.pay_methods) ? BOOT.pay_methods : [];
		return list.filter(function (m) { return m && typeof m === 'object' && text(m.key) !== ''; }).map(function (m) { return { key: String(m.key), label: text(m.label) || bare(m.key), number: !!m.number }; });
	}
	/** A way to pay in words; one taken off the list since still says what it was. */
	function methodWords(key) {
		var hit = payMethods().filter(function (m) { return m.key === String(key); })[0];
		if (hit) { return hit.label; }
		var w = bare(key);
		return w.charAt(0).toUpperCase() + w.slice(1);
	}

	/** Where the customer's link stands (customer_view: state, since, until, next), in words; '' when there is nothing sure to say. */
	function linkWords(d, held) {
		var v = d.customer_view && typeof d.customer_view === 'object' ? d.customer_view : {};
		if (d.status === 'void' || typeof v.state !== 'string') { return ''; }
		var until = isoDate(v.until), made = isoDate(v.since), went = isoDate(d.emailed_at);
		// "the last email" is said only of one that went with this link: a link made by a send that then failed says nothing
		var sent = !!(until && made && went && went.getTime() >= made.getTime());
		var days = sent ? Math.round((until.getTime() - went.getTime()) / 864e5) : 0;
		if (v.state === 'on') { return sent ? say('link_works', dayOf(v.until), days) : ''; }
		var more = v.next === true && !held;   // never a promise the next email would not keep
		if (v.state === 'expired') { return sent ? say(more ? 'link_over_next' : 'link_over', dayOf(v.until), days) : ''; }
		return d.emailed_at ? say(more ? 'link_none_next' : 'link_none') : '';
	}
	/** What an invoice's customer is told of the balance when it is not the desk's own figure, while their link shows it. */
	function balanceWords(d) {
		var b = d.kind === 'invoice' && d.status !== 'void' && d.customer_balance && typeof d.customer_balance === 'object' ? d.customer_balance : null;
		if (!b || b.same === true || !d.customer_view || d.customer_view.state !== 'on') { return ''; }
		if (b.state === 'unsure') { return say(b.why === 'cannot' ? 'balance_unread' : 'balance_unsure'); }
		var c = toCents(b.due);
		return b.state !== 'fb' || c == null ? '' : (c > 0 ? say('balance_due', money(c)) : say('balance_paid'));
	}

	/* ------------------------------------------------------------------ Earlier: documents that began in the billing system */

	var OLD_FILTERS = {
		estimate: [['open', 'old_f_open'], ['draft', 'old_f_unsent'], ['accepted', 'old_f_accepted'], ['resent', 'old_f_resent'], ['all', 'old_f_all']],
		invoice: [['owed', 'old_f_owed'], ['unpaid', 'old_f_unpaid'], ['overdue', 'old_f_overdue'], ['paid', 'old_f_paid'], ['draft', 'old_f_drafts'], ['resent', 'old_f_resent'], ['all', 'old_f_all']]
	};
	var OLD_INVOICE_STATES = { draft: 'old_s_draft', unpaid: 'old_f_unpaid', deposit: 'old_s_deposit', part: 'chip_part', paid: 'old_f_paid' };
	/** Was it sent again from the desk? */
	function sentAgain(dk) { return !!dk && (whole(dk.emailed_count) > 0 || !!dk.emailed_at); }
	/** Does a row pass the filter chosen? (Only what the server sent is ever filtered or counted.) */
	function oldPasses(r, f) {
		if (f === 'all') { return true; }
		if (f === 'resent') { return sentAgain(r.desk); }
		if (r.kind === 'invoice') {
			if (f === 'owed') { return (toCents(r.owed) || 0) > 0 && r.state !== 'draft'; }
			return f === 'overdue' ? !!r.overdue : r.state === f;
		}
		if (f === 'open') { return !!r.open; }
		if (f === 'accepted') { return r.status === 'accepted' || r.status === 'invoiced' || !!r.accepted_here; }   // an acceptance made only here is listed too
		return r.status === f;
	}
	/** What a search in the list looks in: the number, the customer, the code, the place, the main thing sold. */
	function oldHay(r) { return [r.number, r.customer, r.sp, r.area, r.item].map(text).join(' ').toLowerCase(); }
	/**
	 * Its status in the billing system, as of the site's copy: that system's own word. An approval made here never shows as
	 * its "Accepted" before it is accepted there. An old draft the app marked sent there is not called a draft beside that.
	 */
	function oldStatusChips(r, dk) {
		if (r.kind === 'invoice') {
			var c = r.state === 'draft' && dk && dk.fb_mark === 'marked' ? [] : [[OLD_INVOICE_STATES[r.state] ? say(OLD_INVOICE_STATES[r.state]) : bare(r.state), r.state === 'paid' ? 'ok' : (r.state === 'draft' ? 'neutral' : 'warn')]];
			if (r.overdue) { c.push([say('old_f_overdue'), 'error']); }
			return c;
		}
		var st = text(r.status);
		if (!st) { return []; }   // a status that is not known here has no chip
		if (st === 'accepted' && dk && dk.approved_at && dk.fb_accept !== 'done') {
			if (!r.fb_word) { return []; }
			st = text(r.fb_word);
		}
		return [[hasWords('old_s_' + st) ? say('old_s_' + st) : bare(st), st === 'accepted' || st === 'invoiced' ? 'ok' : (st === 'draft' || st === 'archived' || st === 'declined' ? 'neutral' : 'info')]];
	}
	/** Accepted with Estimates' own "Mark accepted", which the billing system's copy does not show: why it is under Accepted. */
	function oldMarkedChips(r, dk) { return r && r.marked_here === true && !(dk && dk.approved_at) ? [[say('old_marked_here'), 'ok']] : []; }
	/**
	 * What the desk did with it: sent again, opened, viewed, approved, paid here, what still waits. An approval whose
	 * document changed since stands alone: neither "Approved" nor what waits is said beside it.
	 */
	function oldDeskChips(dk) {
		var out = [];
		if (!dk || typeof dk !== 'object') { return out; }
		if (dk.fb_state === 'check') { out.push([say('chip_check'), 'error']); }
		var held = !!(dk.approved_at && (dk.approved_changed || (dk.fb_accept === 'waiting' && dk.changed === true)));
		if (held) { out.push([say('chip_changed'), 'warn']); }
		else if (dk.approved_at) { out.push([say(dk.est_accepted ? 'old_approved_too' : 'chip_approved'), 'ok']); }
		else if (whole(dk.viewed) > 0) { out.push([say('chip_viewed'), 'neutral']); }
		else if (whole(dk.opened) > 0) { out.push([say('old_s_opened'), 'neutral']); }
		if (sentAgain(dk)) { out.push([say('old_f_resent'), 'info']); }
		var paid = toCents(dk.paid);
		if (paid != null && paid > 0) { out.push([say('old_paid_here', money(paid)), 'ok']); }
		if (!held && hasWords('old_accept_' + dk.fb_accept)) { out.push([say('old_accept_' + dk.fb_accept), dk.fb_accept === 'failed' ? 'error' : (dk.fb_accept === 'done' ? 'ok' : 'warn')]); }
		if (hasWords('old_mark_' + dk.fb_mark)) { out.push([say('old_mark_' + dk.fb_mark), dk.fb_mark === 'marked' ? 'ok' : 'neutral']); }
		if (dk.changed === true && !held) { out.push([say('old_changed'), 'warn']); }
		return out;
	}

	/* ------------------------------------------------------------------ the administrators' panel, in words */

	/** The code a note starts with ("no_salesperson: ...", "interrupted; ...", "unknown"), or ''. */
	function noteCode(t) { var m = /^([a-z][a-z_]{0,39})(?=[:;]|$)/.exec(text(t).trim()); return m ? m[1] : ''; }
	/** A note without its codes and the store's own markers (client=, twin=), a sentence again. */
	function cleanNote(t) {
		t = text(t).trim();
		while (/^[a-z][a-z_]{0,39}[:;]\s*/.test(t)) { t = t.replace(/^[a-z][a-z_]{0,39}[:;]\s*/, ''); }
		t = t.replace(/\s*\b(?:client|twin)=[^\s;,)]*/g, '').replace(/\s{2,}/g, ' ').trim();
		return t.charAt(0).toUpperCase() + t.slice(1);
	}
	/** Two people hold the same code (x: the code, or '' when it is not known). */
	function sharedWords(x) { return x ? say('problem_initials_shared', x) : say('problem_initials_shared_some'); }
	/** A Check by hand note in words. */
	function checkWords(note) {
		var n = text(note).trim(), c = noteCode(n);
		if (c === 'initials_shared') { var m = /\(?\b([A-Z]{2,4})\b\)?/.exec(n.slice(c.length)); return sharedWords(m ? m[1] : ''); }   // the note names them
		if (c === 'estimate_unreadable') { return say('problem_estimate_unreadable'); }
		if (n === c || n === 'body missing') { var k = 'note_' + n.replace(/ /g, '_'); return hasWords(k) ? say(k) : bare(n); }
		if (['no_salesperson', 'estimate_in_check', 'salesperson_mixed', 'no_email_client', 'invoice_gone', 'tried_before'].indexOf(c) !== -1) { return say('note_' + c); }
		return cleanNote(n) || bare(c);
	}
	/** A note of the runs': its own message, else words for its code. */
	function runNoteWords(n) { return cleanNote(n.message) || (hasWords('note_' + n.code) ? say('note_' + n.code) : bare(n.code)); }
	/** What is wrong with a waiting document, one of the plan's codes in words. */
	function problemWords(code, plan) {
		var sp = plan ? salespersonOf(plan) : null;
		if (code === 'initials_shared') { return sharedWords(sp ? text(sp.initials) : ''); }
		if (code === 'deposit_over' && plan && plan.changeable === false) { return say('problem_deposit_over_fixed'); }
		return hasWords('problem_' + code) ? say('problem_' + code) : bare(code);
	}
	/** Why Send this one did not send: a code's own words first, else its note. */
	function sendWords(r) {
		var c = text(r.code);
		if (c === 'source_not_ready') { c = 'estimate_not_sent_yet'; }
		if (SEND_WHY.indexOf(c) !== -1) { return say('send_' + c); }
		if (hasWords('problem_' + c)) { return problemWords(c, null); }
		return cleanNote(r.note);
	}
	var SEND_WHY = ['busy', 'not_waiting', 'billing_down', 'not_found', 'no_people', 'store_unreachable', 'budget', 'missing_body', 'sign_in_due', 'sign_in_reconnect',
		'sign_in_missing', 'no_email', 'billing_refusing', 'no_billing', 'site_copy'];
	/** A run's counts that say something, in this order. */
	var RUN_COUNTS = ['done', 'found', 'back', 'check', 'stuck', 'marked', 'left_draft', 'accepted', 'accept_failed', 'refs', 'no_salesperson', 'no_email'];
	var RUN_WHY = ['off', 'not_configured', 'site_copy', 'busy', 'no_billing', 'budget', 'store_unreachable', 'billing_down', 'billing_refusing', 'no_people', 'unseal_failed',
		'missing_body', 'no_record', 'no_progress', 'error', 'sign_in_due', 'sign_in_reconnect', 'sign_in_missing'];
	/** A run in words: "2 sent, 1 back in the line." and why it stopped; '' when it did and said nothing. */
	function runWords(o) {
		o = o && typeof o === 'object' ? o : {};
		var parts = RUN_COUNTS.filter(function (c) { return whole(o[c]) > 0; }).map(function (c) { return say('run_' + c, whole(o[c])); });
		var why = text(o.why);
		why = why === 'no_email' ? say('run_no_email_why') : (RUN_WHY.indexOf(why) !== -1 ? say('run_' + why) : bare(why));
		return [parts.length ? parts.join(', ') + '.' : '', why, o.paused === true ? say('run_paused') : ''].filter(Boolean).join(' ');
	}
	/** The billing system's sign-in, as this site has it ({ state: ok | due | reconnect | missing, until }), in one line. */
	function signInWords(si) {
		si = si && typeof si === 'object' ? si : {};
		var until = whenAt(si.until);
		if (si.state === 'ok') { return until ? say('signin_ok_until', until) : say('signin_ok'); }
		return say(si.state === 'due' ? 'signin_due' : (si.state === 'reconnect' ? 'signin_reconnect' : 'signin_missing'));
	}
	/**
	 * The question before the payment schedule is turned on: whom it truly reaches. e: Estimates' own switch (off, test, on),
	 * a: Agreements' (off, test, on, absent); the schedule needs all three.
	 */
	function scheduleAsk(mode, e, a) {
		var noE = e === 'off', noA = a === 'off' || a === 'absent';
		if (noE || noA) { return say(noE && noA ? 'sched_ask_stop_both' : (noE ? 'sched_ask_stop_est' : 'sched_ask_stop_agr')); }
		if (mode !== 'on') { return say('sched_ask_test'); }
		return say(e === 'on' && a === 'on' ? 'sched_ask_all' : 'sched_ask_part');
	}
	/** A date the app left alone, in words. */
	function dateWords(it) {
		var inv = it.kind === 'invoice', id = numberOf(it.fb_id);
		var name = text(it.number) || (id ? say(inv ? 'dates_invoice' : 'dates_estimate', id) : say(inv ? 'invoice_n' : 'estimate_n', '').trim());
		var now = isNaN(dayNo(it.now)) ? '' : shortDate(it.now), was = isNaN(dayNo(it.knew)) ? '' : shortDate(it.knew);
		if (it.why === 'mark_unclear') { return now ? say('dates_mark_now', name, now) : say('dates_mark', name); }
		if (!now) { return was ? say('dates_line_unread_was', name, was) : say('dates_line_unread', name); }
		return was ? say('dates_line_was', name, now, was) : say('dates_line', name, now);
	}
	/** The ways to pay as they are kept: no empty rows; a way with a name and nothing beside it is left out. */
	function payLines(rows) {
		return rows.map(function (r) { return { label: flat(r.label).replace(/:+$/, ''), text: text(r.text).replace(/\r\n|\r/g, '\n').replace(/[ \t]+\n/g, '\n').trim() }; })
			.filter(function (r) { return r.text !== ''; });
	}

	/* ================================================================== the page's own tools (text nodes only) */

	var uid = 0;   // ids of labels, lists and folds on this page
	function el(tag, cls, words) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (words != null) { n.textContent = String(words); }
		return n;
	}
	function add(parent) {
		for (var i = 1; i < arguments.length; i++) { if (arguments[i]) { parent.appendChild(arguments[i]); } }
		return parent;
	}
	function clear(n) { while (n.firstChild) { n.removeChild(n.firstChild); } return n; }
	function drop(n) { if (n && n.parentNode) { n.parentNode.removeChild(n); } }
	function onPage(n) { return !!n && document.body.contains(n); }
	function focus(n) { if (n && n.focus) { n.focus(); } }
	function btn(label, kind, onClick, cls) {
		var b = el('button', 'zdz-btn zdz-btn--' + (kind || 'secondary') + ' zest-dk-btn' + (cls ? ' ' + cls : ''), label);
		b.type = 'button';
		if (onClick) { b.addEventListener('click', onClick); }
		return b;
	}
	function btnRow() { return add.apply(null, [el('div', 'zdz-btn-row')].concat(Array.prototype.slice.call(arguments))); }
	/** A place for one line about what is happening; it is read out when it changes. */
	function statusLine(cls) { var s = el('div', 'zest-dk-status' + (cls ? ' ' + cls : '')); s.setAttribute('role', 'status'); s.__zestCls = cls || ''; return s; }
	function status(host, words, tone) {
		host.textContent = words || '';
		host.className = 'zest-dk-status' + (host.__zestCls ? ' ' + host.__zestCls : '') + (tone ? ' is-' + tone : '');
	}
	function alertLine(words, cls) { var p = el('p', 'zest-dk-error' + (cls ? ' ' + cls : ''), words); p.setAttribute('role', 'alert'); return p; }
	function chipRow(list) { var r = el('div', 'zest-dk-chips'); list.forEach(function (c) { r.appendChild(el('span', 'zest-dk-chip is-' + c[1], c[0])); }); return r; }
	/** A field with its label. `control` may be a row that holds the box; `box` is then the one the label names. */
	function field(label, control, hint, box) {
		var id = 'zest-dk-f' + (++uid);
		(box || control).id = id;
		var w = el('div', 'zest-dk-field'), l = el('label', 'zest-dk-label', label);
		l.setAttribute('for', id);
		return add(w, l, control, hint ? el('div', 'zest-dk-hint', hint) : null);
	}
	function input(type, value, attrs) {
		var i = el(type === 'textarea' ? 'textarea' : 'input', 'zest-dk-input');
		if (type !== 'textarea') { i.type = type || 'text'; }
		i.value = value == null ? '' : String(value);
		Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
		return i;
	}
	/** A row of buttons of which one is on: [ [ value, label ] ]; `role` radio or none (then aria-pressed). */
	function segment(cls, label, choices, on, radio, pick) {
		var seg = el('div', 'zest-dk-seg' + (cls ? ' ' + cls : ''));
		seg.setAttribute('role', radio ? 'radiogroup' : 'group');
		if (label) { seg.setAttribute('aria-label', label); }
		var mark = function (value) {
			Array.prototype.forEach.call(seg.children, function (b) {
				var is = b.getAttribute('data-value') === value;
				b.className = 'zest-dk-segbtn' + (is ? ' is-on' : '');
				b.setAttribute(radio ? 'aria-checked' : 'aria-pressed', is ? 'true' : 'false');
			});
		};
		choices.forEach(function (c) {
			var b = el('button', 'zest-dk-segbtn', c[1]);
			b.type = 'button';
			b.setAttribute('data-value', c[0]);
			if (radio) { b.setAttribute('role', 'radio'); }
			b.addEventListener('click', function () { pick(c[0], b); });
			seg.appendChild(b);
		});
		mark(on);
		seg.__zestMark = mark;
		return seg;
	}
	/** A part of the form that opens and closes; closed, it says how many of its boxes hold something. */
	function foldAway(label, body, cls, count) {
		var b = btn(label, 'quiet', function () { set(b.getAttribute('aria-expanded') !== 'true'); }, 'zest-dk-fold ' + cls);
		body.id = 'zest-dk-fold' + (++uid);
		b.setAttribute('aria-controls', body.id);
		function refresh() {
			var n = b.getAttribute('aria-expanded') === 'true' ? 0 : count(), t = n > 0 ? say('with_count', label, n) : label;
			if (b.textContent !== t) { b.textContent = t; }
		}
		function set(open) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); body.hidden = !open; refresh(); }
		set(false);
		return { btn: b, set: set, refresh: refresh };
	}
	/** The kit's loader in a box of its own. */
	function waiting(words) {
		var w = el('div', 'zest-dk-wait'), K = kit();
		if (K && K.loading) { K.loading(w, words); } else { w.textContent = words; }
		return w;
	}
	/** A message at the edge of the screen; one with more to read stays longer, twelve seconds at most. */
	function toast(words, kind) {
		var K = kit(), least = kind === 'error' ? 8000 : 4000, time = Math.max(least, Math.min(12000, String(words).length * 60));
		if (K && K.toast) { K.toast(words, kind ? { kind: kind, duration: time } : (time > least ? { duration: time } : {})); }
	}

	/** n letters drawn evenly from an alphabet. */
	function draw(letters, n) {
		var out = '', top = 256 - (256 % letters.length);
		while (out.length < n) {
			var buf = window.crypto.getRandomValues(new Uint8Array(n * 2));
			for (var i = 0; i < buf.length && out.length < n; i++) { if (buf[i] < top) { out += letters.charAt(buf[i] % letters.length); } }
		}
		return out;
	}

	/** Runs a press: the button is busy, a second press is ignored, and a locked button never runs. */
	function press(b, work) {
		if (b.__zestBusy || b.__zestLocked) { return Promise.resolve(); }
		var K = kit();
		b.__zestBusy = true;
		b.disabled = true;
		var after = function () { b.__zestBusy = false; if (b.isConnected) { b.disabled = !!b.__zestLocked; } };
		return ((K && K.busy) ? K.busy(b, work) : Promise.resolve().then(work)).then(function (v) { after(); return v; }, function (e) { after(); throw e; });
	}
	function lock(b) { if (b) { b.__zestLocked = true; b.disabled = true; } }
	function unlock(b) { if (b) { b.__zestLocked = false; if (!b.__zestBusy) { b.disabled = false; } } }

	/**
	 * A yes or no asked in the page. work( status line, the yes button ) answers a promise. It may resolve to 'keep' (the box
	 * stays) or 'hold' (it may have worked and the document is being read again: its buttons stay closed until then).
	 * opts.onBusy( bool ) hears when the work starts and ends, opts.onCancel runs after Cancel.
	 */
	function ask(host, question, yes, kind, work, opts) {
		opts = opts || {};
		var box = el('div', 'zest-dk-confirm'), st = statusLine();
		box.setAttribute('role', 'alertdialog');
		box.setAttribute('aria-label', question);
		var busy = function (on) { if (opts.onBusy) { opts.onBusy(on); } };
		var no = btn(say('cancel'), 'secondary', function () { drop(box); if (opts.onCancel) { opts.onCancel(); } });
		var go = btn(yes, kind || 'primary', function () {
			press(go, function () {
				status(st, '');
				no.disabled = true;
				busy(true);
				return Promise.resolve().then(function () { return work(st, go); }).then(function (then) {
					if (then !== 'hold') { busy(false); }
					if (!go.__zestLocked) { no.disabled = false; }
					if (then !== 'keep' && then !== 'hold') { drop(box); }
				}, function (e) {
					busy(false);
					no.disabled = false;
					status(st, e && e.message ? e.message : String(e), 'error');
				});
			});
		});
		add(clear(host), add(box, el('p', '', question), btnRow(go, no), st));
		focus(go);
		return box;
	}

	/* ------------------------------------------------------------------ what is typed, kept in this tab */

	var DRAFTS = 'zestDeskDraft:', DRAFT_MAX_MS = 24 * 3600 * 1000;
	function draftGet(key) { try { var s = window.sessionStorage.getItem(DRAFTS + key); return s ? JSON.parse(s) : null; } catch (e) { return null; } }
	function draftSet(key, v) { try { window.sessionStorage.setItem(DRAFTS + key, JSON.stringify(v)); } catch (e) { /* no storage: typing still works */ } }
	function draftDrop(key) { try { window.sessionStorage.removeItem(DRAFTS + key); } catch (e) { /* nothing kept */ } }
	/** At the start: drafts in this tab that are not this person's, or are older than a day, go. */
	function draftSweep(mine) {
		try {
			var store = window.sessionStorage, old = [];
			for (var i = 0; i < store.length; i++) {
				var k = store.key(i), v = null;
				if (!k || k.indexOf(DRAFTS) !== 0) { continue; }
				try { v = JSON.parse(store.getItem(k)); } catch (e) { v = null; }
				if (k.indexOf(DRAFTS + mine + ':') !== 0 || !v || typeof v.at !== 'number' || Date.now() - v.at > DRAFT_MAX_MS || v.at > Date.now() + 60000) { old.push(k); }
			}
			old.forEach(function (k) { store.removeItem(k); });
		} catch (e) { /* no storage: nothing kept */ }
	}

	/* ================================================================== the desk */

	function Desk(root) {
		this.root = root;
		this.nonce = root.getAttribute('data-nonce') || (window.zestDesk || {}).nonce || '';
		this.ajax = root.getAttribute('data-ajax') || (window.zestDesk || {}).ajaxurl || '/wp-admin/admin-ajax.php';
		this.kind = 'estimate';   // the tab: estimate, invoice or earlier
		this.mine = false;
		this.dirty = false;       // typed and not saved
		this.leaving = null;
		this.inflight = 0;        // requests of the document on screen that are running
		this.here = false;        // the keyboard's place was in the desk when the screen before went
		this.payIds = {};         // one payment id per invoice until a payment is known to be recorded
		this.host = null;         // another screen that holds this desk on one document (mount())
	}

	/**
	 * One request. Resolves with the server's `data`; rejects with { message, code, kind, maybe, ... }: maybe says it may
	 * have done its work all the same.
	 */
	Desk.prototype.post = function (action, args, timeout) {
		var body = new URLSearchParams(), K = kit();
		body.append('action', action);
		body.append('nonce', this.nonce);
		Object.keys(args || {}).forEach(function (k) {
			var v = args[k];
			if (v != null) { body.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v)); }
		});
		var opts = { method: 'POST', body: body, wp: true, ajaxAuth: true, timeout: timeout || 30000, retry: 0 };
		return (K && K.request ? K.request(this.ajax, opts) : plainRequest(this.ajax, body, opts.timeout)).then(function (data) {
			if (!data || typeof data !== 'object') { throw { kind: 'response', message: say('bad_answer') }; }
			return data;
		}).catch(function (e) { throw refusal(e); });
	};
	/** The same request without the kit. The clock runs until the whole answer is in. */
	function plainRequest(url, body, timeout) {
		var ctl = typeof AbortController !== 'undefined' ? new AbortController() : null;
		var timer = setTimeout(function () { if (ctl) { ctl.abort(); } }, timeout);
		return fetch(url, { method: 'POST', body: body, credentials: 'same-origin', signal: ctl ? ctl.signal : undefined })
			.then(function (r) { return r.text().then(function (t) { return { status: r.status, text: t.trim() }; }); })
			.then(function (r) {
				var j = null;
				clearTimeout(timer);
				try { j = JSON.parse(r.text); } catch (e) { j = null; }
				if (r.text === '-1' || r.text === '0' || r.status === 401 || r.status === 403) { throw { kind: 'auth', message: (j && j.data && j.data.message) || say('signed_out') }; }
				if (r.status >= 500) { throw { kind: 'server', message: say('server_down') }; }
				if (!j || typeof j !== 'object' || !('success' in j)) { throw { kind: 'response', message: say('bad_answer') }; }
				if (!j.success) { throw { kind: 'app', body: j, message: '' }; }
				return j.data;
			}, function (e) {
				clearTimeout(timer);
				throw e && e.name === 'AbortError' ? { kind: 'timeout', message: say('too_slow') } : { kind: 'offline', message: say('no_line') };
			});
	}
	/** Why a request failed, with what the server said beside it. */
	function refusal(e) {
		var out = { message: (e && e.message) || '', code: '', kind: (e && e.kind) || '' }, b = e && e.body;
		try { if (typeof b === 'string') { b = JSON.parse(b); } } catch (x) { b = null; }
		var d = b ? b.data : null;
		if (typeof d === 'string') { out.message = d; }
		else if (d && typeof d === 'object') {
			out.message = d.message || out.message;
			out.code = text(d.code);
			out.number = text(d.number);   // with 'unsure': the number the server really tried
			if (typeof d.link === 'boolean') { out.link = d.link; }
			if (Array.isArray(d.people)) { out.people = d.people; }
			if (Array.isArray(d.findings)) { out.findings = d.findings; }
			if (d.fb_invoice && typeof d.fb_invoice === 'object') { out.fb_invoice = d.fb_invoice; }   // with 'invoiced': which invoice a yes confirms
			out.limit = text(d.limit);
			out.part = text(d.part);
		}
		out.maybe = ['timeout', 'offline', 'server', 'response'].indexOf(out.kind) !== -1 || MAYBE_CODES.indexOf(out.code) !== -1;
		out.message = out.message || say('failed');
		return out;
	}

	/* ------------------------------------------------------------------ the start, and moving about */

	Desk.prototype.start = function () {
		var self = this;
		add(clear(self.root), waiting(say('opening_desk')));
		self.post('zest_desk_boot', {}).then(function (b) {
			BOOT = b || {};
			draftSweep(String(self.me().id || 0));
			if (!BOOT.configured) { add(clear(self.root), el('p', 'zest-dk-notset', say('not_set_up'))); return; }
			if (self.host) {
				var first = self.host.first;
				if (first.old) { self.showOld(first.old.kind === 'invoice' ? 'invoice' : 'estimate', text(first.old.id)); } else { self.showDoc(text(first.doc)); }
				return;
			}
			var ask = window.ZESTDeskOpen;   // another screen opened the desk on one document (Estimates' list of invoices): once
			window.ZESTDeskOpen = null;
			if (ask && /^d_[a-z0-9_]{1,40}$/i.test(text(ask.id))) { self.kind = ask.kind === 'invoice' ? 'invoice' : 'estimate'; self.showDoc(ask.id); return; }
			self.showList();
		}, function (e) {
			add(clear(self.root), self.host ? btn(say('back'), 'quiet', function () { self.showList(); }, 'zest-dk-back') : null, alertLine(e.message), btn(say('try_again'), 'secondary', function () { self.start(); }));
		});
	};
	/** Out of the document, as its Back does: what is typed and not saved is asked about first. Nothing while a request runs. */
	Desk.prototype.leave = function () {
		var back = this.root.querySelector('.zest-dk-back');
		if (this.inflight > 0) { return; }
		if (back) { back.click(); } else { this.showList(); }
	};
	Desk.prototype.me = function () { return BOOT.me && typeof BOOT.me === 'object' ? BOOT.me : {}; };
	Desk.prototype.draftKey = function (k) { return String(this.me().id || 0) + ':' + k; };
	/** Today on the site ('YYYY-MM-DD'), and as a document's number writes it (MMDD). */
	Desk.prototype.today = function () { return text(BOOT.today); };
	Desk.prototype.monthDay = function () { var m = /^\d{4}-(\d{2})-(\d{2})$/.exec(this.today()); return m ? m[1] + m[2] : ''; };
	/** A new document's own number, in the server's form: DESK-E or DESK-I, month and day, four letters. */
	Desk.prototype.newNumber = function (kind) {
		var now = new Date(), day = this.monthDay() || ('0' + (now.getMonth() + 1)).slice(-2) + ('0' + now.getDate()).slice(-2), n;
		do { n = 'DESK-' + (kind === 'invoice' ? 'I' : 'E') + '-' + day + '-' + draw(NUMBER_LETTERS, 4); } while (CODE_WORDS.test(n));
		return n;
	};
	/** A new screen: nothing typed, nothing running. */
	Desk.prototype.fresh = function () {
		this.dirty = false;
		this.leaving = null;
		this.inflight = 0;
		this.here = this.here || this.root.contains(document.activeElement);
		return clear(this.root);
	};
	/**
	 * Puts the keyboard's place on this part of the new screen when it went with the one before. Nothing moves on the page, and
	 * nothing is taken from somebody who is elsewhere on it: a page that has only just loaded keeps its own place.
	 */
	Desk.prototype.place = function (n) {
		if (this.here && n && document.activeElement === document.body) { n.focus({ preventScroll: true }); }
		this.here = false;
	};
	/** Leaves the editor; with something typed and not saved, asks first. */
	Desk.prototype.go = function (fn) {
		var self = this;
		if (!self.dirty) { fn(); return; }
		if (self.leaving) { return; }
		var bar = el('div', 'zest-dk-confirm');
		bar.setAttribute('role', 'alertdialog');
		var leave = btn(say('leave_yes'), 'danger', function () { self.dirty = false; self.leaving = null; fn(); });
		add(bar, el('p', '', say('leave_ask')), btnRow(leave, btn(say('leave_no'), 'secondary', function () { self.leaving = null; drop(bar); })));
		self.leaving = bar;
		self.root.insertBefore(bar, self.root.firstChild);
		if (bar.scrollIntoView) { bar.scrollIntoView({ block: 'nearest' }); }
		focus(leave);
	};
	/** The bar at the top of a screen: Back, and its title (which can be given the keyboard's place). */
	function topBar(title, back) {
		var h = el('h2', 'zest-dk-title', title);
		h.setAttribute('tabindex', '-1');
		return { bar: add(el('div', 'zest-dk-topbar'), btn(say('back'), 'quiet', back, 'zest-dk-back'), h), title: h };
	}
	/** Reads something and draws it, with Back and Try again when it cannot be read. */
	Desk.prototype.open = function (action, args, drawIt, back, again) {
		var self = this;
		add(self.fresh(), waiting(say('opening')));
		return self.post(action, args).then(drawIt, function (e) {
			var go = btn(say('try_again'), 'secondary', again);
			add(clear(self.root), btn(say(self.host ? 'back' : 'back_to_list'), 'quiet', back, 'zest-dk-back'), alertLine(e.message), go);
			self.place(go);
		});
	};

	/* ------------------------------------------------------------------ the list */

	/** Looks the list takes by itself while it finds nothing to show and the store has more. */
	var LIST_LOOKS = 4;

	Desk.prototype.showList = function () {
		var self = this;
		if (self.host) { self.dirty = false; self.host.close(); return; }   // the list is the other screen's own
		self.fresh();
		var title = el('h2', 'zest-dk-title zest-dk-name', say('title'));
		title.setAttribute('tabindex', '-1');
		add(self.root, add(el('div', 'zest-dk-head'), title, el('p', 'zest-dk-sub', say(billing().on ? 'about_billing' : 'about'))));
		self.place(title);

		var kinds = ['estimate', 'invoice'].concat(BOOT.earlier ? ['earlier'] : []);
		if (kinds.indexOf(self.kind) === -1) { self.kind = 'estimate'; }
		var tabs = el('div', 'zest-dk-tabs');
		tabs.setAttribute('role', 'tablist');
		tabs.setAttribute('aria-label', say('tabs'));
		kinds.forEach(function (k) {
			var on = self.kind === k, b = el('button', 'zest-dk-tab' + (on ? ' is-on' : ''), say('tab_' + k));
			b.type = 'button';
			b.setAttribute('role', 'tab');
			b.setAttribute('aria-selected', on ? 'true' : 'false');
			b.addEventListener('click', function () { if (self.kind !== k) { self.kind = k; self.showList(); focus(self.root.querySelector('.zest-dk-tab.is-on')); } });
			tabs.appendChild(b);
		});
		self.root.appendChild(tabs);
		if (self.kind === 'earlier') { self.showEarlier(); return; }

		var bar = el('div', 'zest-dk-bar');
		if (self.me().sees_all) {   // someone who sees only their own needs no such box
			var mine = el('input');
			mine.type = 'checkbox';
			mine.checked = self.mine;
			mine.addEventListener('change', function () { self.mine = mine.checked; self.showList(); focus(self.root.querySelector('.zest-dk-check input')); });
			add(bar, add(el('label', 'zest-dk-check'), mine, el('span', '', say('mine_only'))));
		}
		add(bar, btn(sayFor('new', self.kind), 'primary', function () { self.edit(self.kind, null, null); }, 'zest-dk-new'),
			self.me().admin ? btn(say('admin'), 'secondary', function () { self.showAdmin(); }, 'zest-dk-admin-open') : null);
		var list = el('div', 'zest-dk-list'), more = el('div', 'zest-dk-more');
		list.setAttribute('aria-live', 'polite');
		add(self.root, bar, list, more);
		self.loadList(list, more, '', 0);
	};
	/** One page of the list. `looks`: pages gone through already with nothing to show. */
	Desk.prototype.loadList = function (list, more, before, looks) {
		var self = this, kind = self.kind, w = waiting(say(looks ? 'looking_further' : 'loading'));
		drop(list.querySelector('.zest-dk-list-further'));
		list.appendChild(w);
		clear(more);
		return self.post('zest_desk_list', { kind: kind, mine: self.mine && self.me().sees_all ? 1 : 0, before: before || '' }).then(function (data) {
			drop(w);
			if (kind !== self.kind || !list.isConnected) { return; }
			var docs = Array.isArray(data.docs) ? data.docs : [], unchecked = whole(data.unchecked);
			// someone who sees only their own: pages are read to find what is theirs, a few of them by itself
			if (!docs.length && !unchecked && data.next && looks < LIST_LOOKS) { return self.loadList(list, more, data.next, looks + 1); }
			docs.forEach(function (d) { list.appendChild(self.row(d)); });
			if (unchecked) {
				var u = el('p', 'zest-dk-error zest-dk-list-unchecked', unchecked === 1 ? say('unchecked_one') : say('unchecked_many', unchecked));
				u.setAttribute('role', 'status');
				list.appendChild(u);
			}
			// said of what the list holds, never of one look: nothing at all, or nothing yet with more to read
			if (!list.querySelector('.zest-dk-row, .zest-dk-list-unchecked')) {
				list.appendChild(data.next ? el('p', 'zest-dk-meta zest-dk-list-further', say('none_further')) : el('p', 'zest-dk-empty', sayFor('none', kind)));
			}
			if (data.next) {
				var b = btn(say('load_more'), 'secondary', function () { press(b, function () { return self.loadList(list, more, data.next, 0); }); }, 'zest-dk-loadmore');
				more.appendChild(b);
			}
		}, function (e) {
			drop(w);
			var p = alertLine(e.message, 'zest-dk-list-error');
			list.appendChild(p);
			more.appendChild(btn(say('try_again'), 'secondary', function () { drop(p); self.loadList(list, more, before, looks); }, 'zest-dk-retrylist'));   // the same page; the rows already here stay
		});
	};
	Desk.prototype.row = function (d) {
		var self = this, r = el('button', 'zest-dk-row'), sp = salespersonOf(d);
		r.type = 'button';
		r.setAttribute('data-id', text(d.id));
		var tag = null;
		if (sp && sp.initials) { tag = el('span', 'zest-dk-row-for', sp.initials); if (sp.name) { tag.title = say('row_for', sp.name); } }
		var due = d.kind === 'invoice' ? longDate(dueDateOf(d)) : '';
		var meta = [whenAt(d.created_at), d.by ? say('row_by', d.by) : '', due ? say('row_due', due) : '',
			d.kind === 'invoice' && toCents(d.paid) ? say('row_paid', showMoney(d.paid), showMoney(d.due)) : ''].filter(Boolean).join(' · ');
		add(r, add(el('div', 'zest-dk-row-top'), el('span', 'zest-dk-row-num', text(d.number)), tag, el('span', 'zest-dk-row-total', d.total_owed ? say('row_owed', showMoney(d.total)) : showMoney(d.total))),
			el('div', 'zest-dk-row-who', text(d.customer) || say('no_name')), chipRow(stateChips(d, true)), el('div', 'zest-dk-row-meta', meta));
		r.addEventListener('click', function () { self.showDoc(d.id); });
		return r;
	};
	/** Finds a new document by this page's own number among this person's own: a few pages at most. */
	Desk.prototype.findMine = function (kind, number) {
		var self = this, pages = 0;
		return (function page(before) {
			return self.post('zest_desk_list', { kind: kind, mine: 1, before: before }).then(function (data) {
				var hit = (Array.isArray(data.docs) ? data.docs : []).filter(function (d) { return d && d.number === number; })[0];
				return hit || (data.next && ++pages < 4 ? page(data.next) : null);
			});
		}(''));
	};

	/* ================================================================== the editor */

	/**
	 * Opens the editor. kind; doc: a document that may be edited (zest_desk_get's), or null; seed: what a new one starts
	 * from ({ customer, lines, notes, terms, reference, salesperson, from_id, from_number } for an invoice made from an
	 * estimate; { prefill_id, prefill_number } for a new estimate made from an earlier one).
	 *
	 * The parts share `ed`: what is edited, the boxes, and the few functions one part needs of another (touched, suggest,
	 * recalc, fill, ...), each set by the part that owns it and called only once everything is drawn.
	 */
	Desk.prototype.edit = function (kind, doc, seed) {
		var self = this, isInv = kind === 'invoice';
		self.fresh();
		var key = self.draftKey(doc ? 'doc-' + doc.id : (seed && seed.from_id ? 'new-invoice-from-' + seed.from_id : 'new-' + kind));
		var draft = draftGet(key), src = draft || doc || seed || {};
		var kept = function (k) { return text((draft && draft[k]) || (seed && seed[k])); };
		var ed = {
			desk: self, kind: kind, isInv: isInv, doc: doc || null, seed: seed || null, key: key, draft: draft, src: src,
			from_id: kept('from_id'), from_number: kept('from_number'),
			from_fb: text((draft && draft.from_fb) || (doc && doc.from_fb) || ''),
			from_old: doc ? '' : text(draft && draft.from_old),
			second: doc ? '' : text(seed && seed.second),   // the invoice there is already, once a second one was confirmed (never kept in the draft)
			// one number per new document, kept with the draft and sent with every press; a draft whose number was never pressed gets a new one
			number: doc ? '' : ((draft && draft.pressed && draft.number) || self.newNumber(kind)),
			pressed: !!(draft && draft.pressed),
			maybeSaved: doc || !draft ? '' : text(draft.maybe_saved || (draft.pressed ? draft.number : '')),   // it may be saved under this number already
			maybe: false,     // an answer to Save was lost
			settled: false,   // it is known to be saved: nothing more is kept
			rows: []
		};

		var top = topBar(doc ? sayFor('edit', kind, text(doc.number)) : sayFor('new', kind), function () { self.go(function () { if (doc || (self.host && ed.from_id)) { self.showDoc(doc ? doc.id : ed.from_id); } else { self.showList(); } }); });
		ed.restored = el('div', 'zest-dk-restored');
		ed.depHost = el('div', 'zest-dk-dephost');
		ed.form = el('div', 'zest-dk-form');
		ed.foot = el('div', 'zest-dk-foot');
		ed.say = statusLine();
		add(self.root, top.bar, doc && doc.number ? numberNote(doc) : null,
			ed.from_id && ed.from_number ? el('p', 'zest-dk-from', say('from_estimate', ed.from_number)) : null, ed.restored, ed.depHost, ed.form);

		if (!doc) { editStartFrom(ed); }
		editCustomer(ed);
		editFor(ed);
		editLines(ed);
		editRest(ed);
		editKeeping(ed);
		ed.setLines(draft ? src.lines : linesAsTyped(src.lines));
		ed.form.addEventListener('input', function (e) {
			if (ed.startBox && ed.startBox.contains(e.target)) { return; }   // a number typed to start from is not a document yet
			if (e.target !== ed.ref) { ed.suggest(); }
			ed.touched();
		});
		ed.suggest();
		if (draft) { editRestored(ed); }
		if (!isInv) { editDeposit(ed); } else { drawDeposit(ed, storedDeposit(ed), null); }
		editSave(ed);
		add(self.root, add(ed.foot, ed.save, ed.say));
		if (ed.maybeSaved) { editLookFor(ed); }
		if (!doc && !seed && !draft) { focus(ed.box.first); } else { self.place(top.title); }
		if (seed && seed.prefill_id && ed.startNow) { setTimeout(ed.startNow, 0); }   // over a kept draft it asks first
	};

	/* ------------------------------------------------------------------ the editor: start from an estimate in the app */

	function editStartFrom(ed) {
		var self = ed.desk, id = text(ed.seed && ed.seed.prefill_id), idNumber = numberOf(ed.seed && ed.seed.prefill_number);
		var num = input('text', idNumber, { autocomplete: 'off', placeholder: say('start_eg'), maxlength: '40' });
		var st = statusLine(), host = el('div', 'zest-dk-prefill-ask');
		var go = btn(say('start_go'), 'secondary', function () {
			var n = numberOf(num.value);
			if (!n && !id) { status(st, say('start_need'), 'error'); return; }
			var byId = id && n === idNumber;   // an earlier estimate is asked for by its id while the number shown is still its own
			var work = function () {
				return self.post('zest_desk_prefill', byId ? { fb_id: id } : { fb_number: n }).then(function (p) {
					ed.fill(p);
					ed.from_fb = text(p.from_fb) || (byId ? '' : n);
					ed.from_old = text(p.from_old);
					var from = numberOf(p.from_fb) || n;
					status(st, from ? say('start_done', from) : say('start_done_this'), 'ok');
					ed.touched();
				});
			};
			if (ed.hasTyped()) { ask(host, n ? say('start_ask', n) : say('start_ask_this'), say('start_yes'), 'primary', work); return; }
			press(go, function () { status(st, ''); return work().catch(function (e) { status(st, e.message, 'error'); }); });
		}, 'zest-dk-prefill-go');
		ed.startNow = function () { if (go.isConnected) { go.click(); } };
		ed.startBox = add(el('div', 'zest-dk-prefill'), field(say('start_from'), add(el('div', 'zest-dk-inline'), num, go), say('start_hint'), num), host, st);
		ed.form.appendChild(ed.startBox);
	}

	/* ------------------------------------------------------------------ the editor: the customer */

	/** The country the business is in, as a hint in an empty Country box. */
	function homeCountry() {
		try { return l10n().country && window.Intl && Intl.DisplayNames ? new Intl.DisplayNames([locale()], { type: 'region' }).of(String(l10n().country)) || '' : ''; } catch (e) { return ''; }
	}

	/**
	 * Every field a document keeps about the customer. The extra phones and the rest are folded away until wanted; a part
	 * that holds something opens by itself, and a closed one says how many of its boxes are filled. "Find in our books" asks
	 * the site's own list of the business's clients, only when pressed; a customer picked there stays, whatever is typed
	 * after it, until "Not this one" or another pick.
	 */
	function editCustomer(ed) {
		var self = ed.desk, doc = ed.doc, draft = ed.draft, had = customerIn(ed.src.customer), box = {};
		var numeric = /^(US|)$/.test(text(l10n().country)) ? { inputmode: 'numeric' } : {}, home = homeCountry();
		var extra = { street2: { placeholder: say('street2_eg') }, ship_street2: { placeholder: say('street2_eg') }, zip: numeric, ship_zip: numeric,
			country: home ? { placeholder: home } : {}, ship_country: home ? { placeholder: home } : {}, note: { rows: '3' } };
		CUSTOMER.forEach(function (x) {
			var k = x[0], type = k === 'note' ? 'textarea' : (k === 'email' ? 'email' : (/phone|fax/.test(k) ? 'tel' : 'text'));
			box[k] = input(type, had[k], Object.assign({ autocomplete: 'off', maxlength: String(x[1]), 'data-k': k }, extra[k] || {}));
		});
		ed.box = box;
		var val = function (k) { return box[k].value.trim(); };
		var filled = function (keys) { return keys.filter(function (k) { return val(k) !== ''; }).length; };

		/* the pick, and the look-up in the books */
		var hadPick = doc && ID_OK.test(text(doc.fb_client)) ? text(doc.fb_client) : '';
		var pick = { id: draft && draft.fb_client !== undefined ? (ID_OK.test(text(draft.fb_client)) ? text(draft.fb_client) : '') : hadPick };
		pick.email = draft && pick.id ? text(draft.pick_email) : '';   // the picked customer's own email, to say when the one typed differs
		var seq = 0, until = 0;   // the latest look-up; and until when none is asked (the books are not ready, or too many were)
		var matches = el('div', 'zest-dk-matches');
		matches.id = 'zest-dk-matches' + (++uid);
		matches.setAttribute('role', 'group');
		matches.setAttribute('aria-label', say('found'));
		matches.hidden = true;
		var counted = el('div', 'zest-dk-sr zest-dk-match-count');
		counted.setAttribute('aria-live', 'polite');
		var findSay = statusLine('zest-dk-find-status');
		var find = btn(say('find'), 'secondary', lookUp, 'zest-dk-find');
		find.setAttribute('aria-controls', matches.id);
		find.setAttribute('aria-expanded', 'false');
		var differs = el('span', 'zest-dk-pick-differs', '');
		var unpickBtn = btn(say('unpick'), 'quiet', function () { unpick(); ed.touched(); focus(find.isConnected ? find : box.first); }, 'zest-dk-unpick');
		var picked = add(el('div', 'zest-dk-picked'), el('span', '', say('picked')), unpickBtn, differs);
		picked.setAttribute('role', 'status');
		function showPick() {
			var same = function (v) { return text(v).replace(/\s+/g, '').toLowerCase(); };
			var other = pick.id && same(pick.email) !== '' && val('email') !== '' && same(pick.email) !== same(val('email'));
			picked.hidden = !pick.id;
			var words = other ? say('picked_differs') : '';
			if (differs.textContent !== words) { differs.textContent = words; }   // it is read out only when it changes
		}
		function unpick() { pick.id = ''; pick.email = ''; showPick(); }
		function closeMatches() { clear(matches); matches.hidden = true; find.setAttribute('aria-expanded', 'false'); counted.textContent = ''; }
		/** Asks with what is typed in the name, company, email and phone: two characters or more in one of them. */
		function lookUp() {
			if (find.__zestBusy) { return; }
			var q = {}, enough = false, mine = ++seq;
			['first', 'last', 'company', 'email', 'phone'].forEach(function (k) {
				q[k] = srvLine(k === 'email' || k === 'phone' ? noJoiners(box[k].value) : box[k].value, CUSTOMER[FIELDS.indexOf(k)][1]);
				if (Array.from(q[k]).length >= 2) { enough = true; }
			});
			closeMatches();
			if (!enough) { status(findSay, say('find_type'), 'error'); return; }
			if (Date.now() < until) { status(findSay, say('find_wait'), 'error'); return; }
			status(findSay, '');
			press(find, function () {
				return self.post('zest_desk_clients', q, 15000).then(function (r) {
					var wait = r.ready !== true || !!r.limited;
					if (r.allowed === false) { wait = false; }
					if (wait) { until = Date.now() + 60000; }
					if (mine !== seq || !matches.isConnected) { return; }   // the customer was changed meanwhile
					if (r.allowed === false) { status(findSay, say('find_access'), 'error'); return; }
					if (wait) { status(findSay, say('find_wait'), 'error'); return; }
					drawMatches(Array.isArray(r.clients) ? r.clients : []);
					status(findSay, matches.firstChild ? '' : say('find_none'));
				}, function (e) {
					if (mine === seq && matches.isConnected) { status(findSay, e.kind === 'auth' ? e.message : say('find_failed'), 'error'); }
				});
			}).then(function () {
				var at = document.activeElement;   // the press closed the button, so the keyboard's place fell off it
				if (mine === seq && find.isConnected && (!at || at === document.body || at === find)) { focus(matches.firstChild || find); }
			});
		}
		function drawMatches(list) {
			clear(matches);
			list.slice(0, 6).forEach(function (c) {
				if (!c || typeof c !== 'object' || !ID_OK.test(text(c.id))) { return; }
				var name = flat(c.name) || customerName(customerIn(c)), company = flat(c.company);
				var b = el('button', 'zest-dk-match', [name, company !== name ? company : '', flat(c.email), flat(c.city)].filter(Boolean).join(' · ') || say('no_name'));
				b.type = 'button';
				b.addEventListener('click', function () { choose(c); });
				matches.appendChild(b);
			});
			var n = matches.children.length;
			matches.hidden = !n;
			find.setAttribute('aria-expanded', n ? 'true' : 'false');
			counted.textContent = n ? (n === 1 ? say('found_one') : say('found_many', n)) : '';
		}
		/** A pick fills every field the books have for that customer; one they keep back leaves what was typed. */
		function choose(c) {
			var v = function (k) { return text(c[k]).trim(); }, noPhone = val('phone') === '';
			PICKED_FIELDS.forEach(function (k) {
				var x = v(k) || (k === 'phone' && noPhone ? v('phone_home') || v('phone_work') : '');
				if (x !== '') { box[k].value = x; }
			});
			if (v('company') !== '' && v('first') === '' && v('last') === '') {   // a company with no person: a piece of its name typed to find it goes; a contact's name stays
				['first', 'last'].forEach(function (k) { var t = flat(box[k].value).toLowerCase(); if (t !== '' && flat(v('company')).toLowerCase().indexOf(t) !== -1) { box[k].value = ''; } });
			}
			pick.id = text(c.id);
			pick.email = c.withheld ? '' : v('email');
			seq++;
			closeMatches();
			status(findSay, '');
			showPick();
			openFilled(null);
			ed.suggest();
			ed.touched();
			focus(unpickBtn);
		}
		matches.addEventListener('keydown', function (e) { if (e.key === 'Escape') { seq++; closeMatches(); focus(find); } });
		box.email.addEventListener('input', showPick);

		/* the parts that are folded away */
		var two = function (a, b) { return add(el('div', 'zest-dk-grid2'), a, b); };
		var three = function (a, b, c) { return add(el('div', 'zest-dk-grid3'), a, b, c); };
		var PHONES = ['phone_home', 'phone_work', 'fax'];
		var phonesBody = add(el('div', 'zest-dk-foldbody zest-dk-phones'), field(say('phone_home'), box.phone_home), field(say('phone_work'), box.phone_work), field(say('fax'), box.fax));
		var phones = foldAway(say('more_phones'), phonesBody, 'zest-dk-fold-phones', function () { return filled(PHONES); });
		var shipOn = el('input', 'zest-dk-shipon');
		shipOn.type = 'checkbox';
		var shipBox = add(el('div', 'zest-dk-shipbox'), two(field(say('street'), box.ship_street), field(say('street2'), box.ship_street2)),
			three(field(say('city'), box.ship_city), field(say('region'), box.ship_state), field(say('postcode'), box.ship_zip)), field(say('country'), box.ship_country));
		shipBox.id = 'zest-dk-ship' + (++uid);
		shipBox.setAttribute('role', 'group');
		shipBox.setAttribute('aria-label', say('ship_to'));
		shipOn.setAttribute('aria-controls', shipBox.id);
		// unticking loses nothing typed (ticked again, it is all back); a stored address says that Save will take it off
		var storedShip = !!doc && filledIn(customerIn(doc.customer), SHIP_FIELDS) > 0;
		var shipGone = el('div', 'zest-dk-hint zest-dk-ship-gone');
		var moreBody = add(el('div', 'zest-dk-foldbody zest-dk-custmore'), field(say('country'), box.country), field(say('tax_no'), box.tax_no, say('tax_no_hint')),
			add(el('label', 'zest-dk-checkline'), shipOn, el('span', '', say('ship_on'))), shipGone, shipBox, field(say('note'), box.note, say('note_hint')));
		var more = foldAway(say('more'), moreBody, 'zest-dk-fold-more', function () { return filled(['country', 'tax_no', 'note']) + (shipOn.checked ? filled(SHIP_FIELDS) : (storedShip ? 1 : 0)); });
		function showShip() { shipBox.hidden = !shipOn.checked; shipGone.textContent = storedShip && !shipOn.checked ? say('ship_gone') : ''; }
		shipOn.addEventListener('change', function () { showShip(); more.refresh(); ed.touched(); });
		/** Opens each folded part that holds something (none closes by itself). ship: tick the shipping box, or null to leave it. */
		function openFilled(ship) {
			if (ship !== null) { shipOn.checked = ship; }
			if (filled(PHONES)) { phones.set(true); }
			if (filled(['country', 'tax_no', 'note']) || shipOn.checked || storedShip) { more.set(true); }
			showShip();
			phones.refresh();
			more.refresh();
		}

		var set = el('fieldset', 'zest-dk-set zest-dk-custset');
		add(set, el('legend', '', say('customer')), two(field(say('first'), box.first), field(say('last'), box.last)), field(say('company'), box.company),
			add(el('div', 'zest-dk-findrow'), find, findSay, matches, counted, picked),
			field(say('email'), box.email, sayFor('email_hint', ed.kind)), field(say('phone'), box.phone), phones.btn, phonesBody,
			two(field(say('street'), box.street), field(say('street2'), box.street2)), three(field(say('city'), box.city), field(say('region'), box.state), field(say('postcode'), box.zip)),
			more.btn, moreBody);
		set.addEventListener('input', function () { phones.refresh(); more.refresh(); });
		ed.form.appendChild(set);
		openFilled(draft && typeof draft.ship_on === 'boolean' ? draft.ship_on : filled(SHIP_FIELDS) > 0);
		showPick();

		/* what the other parts need of this one */
		/** The customer as Save sends it (trimmed; no shipping address unless its box is ticked), or as typed for the draft. */
		ed.customer = function (forSave) {
			var out = {};
			FIELDS.forEach(function (k) {
				var v = forSave && SHIP_FIELDS.indexOf(k) !== -1 && !shipOn.checked ? '' : box[k].value;
				out[k] = forSave ? (k === 'note' ? phpTrim(v) : v.trim()) : v;
			});
			if (forSave) { out.name = customerName(out); }
			return out;
		};
		ed.pick = pick;
		ed.hadPick = hadPick;
		ed.unpick = unpick;
		ed.shipOn = function () { return shipOn.checked; };
		ed.setCustomer = function (c) {
			c = customerIn(c);
			FIELDS.forEach(function (k) { box[k].value = c[k]; });
			openFilled(filled(SHIP_FIELDS) > 0);
			unpick();   // another customer: no pick, and no look-up of the one before
			seq++;
			closeMatches();
			status(findSay, '');
		};
	}
	function filledIn(c, keys) { return keys.filter(function (k) { return text(c[k]).trim() !== ''; }).length; }

	/* ------------------------------------------------------------------ the editor: who it is for */

	/**
	 * For: the salesperson, from the server's list. A new document starts on the person saving, or on the salesperson of the
	 * estimate it is made from. An edit starts on the document's own; one with no For of its own shows its maker ("As made")
	 * and sends nothing unless changed. `seen`, whom the editor started from ('0': nobody), goes with every choice: the
	 * server refuses it when somebody else has changed who the document is for since.
	 */
	function editFor(ed) {
		var self = ed.desk, doc = ed.doc, draft = ed.draft, sel = el('select', 'zest-dk-input zest-dk-forsel');
		var people = Array.isArray(BOOT.people) ? BOOT.people : [], now, asMade, own;
		var from = function (d) {
			now = salespersonOf(d);
			asMade = !!(now && now.how === 'maker');
			own = now && !asMade ? String(now.uid) : '';
			ed.seenFor = now ? String(now.uid) : '0';
		};
		from(doc);
		var seedPerson = !doc && ed.seed ? salespersonOf(ed.seed) : null;
		ed.baseFor = doc ? ed.seenFor : (seedPerson ? String(seedPerson.uid) : '0');   // what a kept draft started from
		var onList = function (id) { return people.some(function (p) { return p && String(p.uid) === id; }); };
		/** Where a new document starts: its estimate's salesperson while they are on the list (else a person chooses), or the saver. */
		var first = ed.seed && 'salesperson' in ed.seed ? (seedPerson && onList(String(seedPerson.uid)) ? String(seedPerson.uid) : '') : (whole(BOOT.me_for) ? String(BOOT.me_for) : '');

		/** Draws the choices; keep: the one to stay on when it is still there. */
		var fill = function (list, keep) {
			var have = {}, option = function (v, words) { var o = el('option', '', words); o.value = v; sel.appendChild(o); have[v] = true; };
			people = Array.isArray(list) ? list : [];
			clear(sel);
			option('', asMade ? (now.name ? say('for_as_made', now.name) : say('for_as_made_someone')) : say('for_choose'));
			people.forEach(function (p) { if (p && typeof p === 'object' && p.uid != null && String(p.uid) !== '' && !have[String(p.uid)]) { option(String(p.uid), personName(p)); } });
			if (own && !have[own]) { option(own, personName(now)); }   // the document's own salesperson, though this list lacks them
			sel.value = have[keep] ? keep : (own || '');
			ask();
		};
		var note = el('div', 'zest-dk-hint zest-dk-for-note'), gone = el('div', 'zest-dk-hint zest-dk-for-gone'), box = el('div', 'zest-dk-set zest-dk-forbox');
		/** Where nobody in the business has initials there is nobody to choose: whoever makes a document counts, and none is asked. */
		var ask = function () { box.hidden = !people.length && !note.textContent && !gone.textContent; };
		/** Under the box: an administrator chose them; or why there is nobody although the document names someone. */
		var hints = function (d) {
			var f = d && d['for'] && typeof d['for'] === 'object' ? d['for'] : null, m = d && !f && d.for_implied && typeof d.for_implied === 'object' ? d.for_implied : null, words = '';
			if (d && !now) {
				if ((f && f.on_list !== false) || (m && m.on_list !== false && m.initials)) { words = say('for_choice_gone'); }
				else if (f) { words = f.name || f.initials ? say('for_gone', f.name || f.initials) : say('for_gone_someone'); }
				else if (m && m.name) { words = say('for_maker_off', m.name); }
			}
			gone.textContent = words;
			note.textContent = now && now.how === 'override' ? say('for_override') : '';
			ask();
		};
		// a draft's choice counts only when who the document is for has not changed since the draft was kept
		var kept = null;
		if (draft && draft.for_uid != null) {
			if (draft.for_base === undefined || String(draft.for_base) === ed.baseFor) { kept = String(draft.for_uid); }
			else { ed.forMoved = say.apply(null, now || seedPerson ? ['restored_for', personName(now || seedPerson)] : ['restored_nobody']); }
		}
		fill(people, kept != null ? kept : (doc ? own : first));
		hints(doc);
		var forField = field(say('for_who'), sel, say(people.length ? 'for_hint' : 'for_nobody')), about = forField.querySelector('.zest-dk-hint');
		ed.form.appendChild(add(box, add(forField, note, gone)));

		// read again as the editor opens: someone may have been given initials, or lost them, since the page loaded
		self.post('zest_desk_boot', {}).then(function (b) {
			if (!sel.isConnected || !Array.isArray(b.people)) { return; }
			BOOT = b;
			fill(b.people, sel.value);
			about.textContent = say(b.people.length ? 'for_hint' : 'for_nobody');
			ed.rows.forEach(ed.codeWarning);
		}, function () { /* the list already here stands */ });

		ed.forBox = sel;
		/** A choice is needed: nobody is chosen, though there is somebody to choose. (With an empty list the server decides.) */
		ed.forMissing = function () { return sel.value === '' && !asMade && people.length > 0; };
		/** What Save sends: the choice, on a new document always, on an edit only when it was changed here. */
		ed.forArgs = function () { return sel.value !== '' && (!doc || sel.value !== own) ? { for_uid: sel.value, for_seen: ed.seenFor } : {}; };
		ed.setFor = function (id) { sel.value = id && onList(id) ? id : ''; };
		ed.forAgain = function (list) { fill(list, sel.value); };
		ed.forBack = function () { fill(people, doc ? own : first); };
		/** The document read again after somebody else changed who it is for. */
		ed.forRead = function (d) { from(d); ed.baseFor = ed.seenFor; fill(people, own); hints(d); };
	}

	/* ------------------------------------------------------------------ the editor: lines */

	function editLines(ed) {
		var self = ed.desk, rows = ed.rows, prices = null, host = el('div', 'zest-dk-lines');
		var totalLine = el('div', 'zest-dk-total'), source = el('p', 'zest-dk-hint zest-dk-pricesrc');
		totalLine.setAttribute('aria-live', 'polite');
		source.hidden = true;

		var empty = function (r) { return r.name.value.trim() === '' && r.desc.value.trim() === '' && r.rate.value.trim() === ''; };
		var typed = function (r) { return { name: r.name.value, description: r.desc.value, qty: r.qty.value, rate: r.rate.value }; };
		/** The live total, by the server's rules. */
		function recalc() {
			var sum = 0, short = false;
			rows.forEach(function (r) {
				var c = typedCents(r.rate.value), a = c == null || c < 0 || c > maxRate() ? null : lineCents(typedQty(phpTrim(r.qty.value) || '1'), c);
				r.amount.textContent = a == null ? '·' : money(a);
				if (a == null) { short = short || !empty(r); } else { sum += a; }
			});
			var words = sayFor('total', ed.kind, money(sum));
			if (BOOT.tax) { withTax(sum, short); return; }
			totalLine.textContent = short ? say('total_short', words) : words;
		}
		/**
		 * The total of a business that charges a tax: the server says what the lines come to (which tax a line carries is in the
		 * catalog, and how it is rounded is its rule), a moment after the last change. Until it has, and when it cannot, the words
		 * say that the tax is still to come: never a total that leaves it out in silence.
		 */
		var asked = '', timer = 0, known = {};
		function withTax(sum, short) {
			clearTimeout(timer);
			asked = '';
			if (short || !sum) { totalLine.textContent = short ? say('total_short', say('tax_before', money(sum))) : sayFor('total', ed.kind, money(sum)); return; }
			var lines = JSON.stringify(rows.filter(function (r) { return !empty(r); }).map(typed)), mine = lines;
			if (known[lines]) { taxShown(known[lines]); return; }
			asked = mine;
			totalLine.textContent = say('tax_wait', money(sum));
			timer = setTimeout(function () {
				self.post('zest_desk_tax', { lines: lines }).then(function (r) {
					if (!r || typeof r.total !== 'string') { throw new Error('no total'); }
					known = {};
					known[lines] = r;
					if (asked === mine) { taxShown(r); }
				}).catch(function () { if (asked === mine) { totalLine.textContent = say('tax_later', money(sum)); } });
			}, 500);
		}
		function taxShown(r) {
			clear(totalLine);
			(Array.isArray(r.taxes) ? r.taxes : []).forEach(function (x) { totalLine.appendChild(el('div', 'zest-dk-total-tax', text(x.label) + ': ' + showMoney(x.amount))); });
			totalLine.appendChild(el('div', '', sayFor('total', ed.kind, showMoney(r.total))));
		}
		function line(L) {
			L = L && typeof L === 'object' ? L : {};
			var n = ++uid, r = {
				box: el('div', 'zest-dk-line'),
				name: input('text', L.name, { autocomplete: 'off', placeholder: say('item_eg'), maxlength: '200' }),
				desc: input('textarea', L.description, { rows: '2', maxlength: '2000' }),
				qty: input('text', text(L.qty) || '1', { inputmode: 'decimal', autocomplete: 'off', maxlength: '11' }),
				rate: input('text', L.rate, { inputmode: 'decimal', autocomplete: 'off', placeholder: centsTyped(0), maxlength: '16' }),
				amount: el('div', 'zest-dk-amount', '·'),
				list: el('ul', 'zest-dk-sugg'), found: [], at: -1, picked: null,
				codes: el('div', 'zest-dk-codewarn'), codesKey: '',
				descHint: el('div', 'zest-dk-hint zest-dk-deschint'),      // words of the price list that still have to be filled in
				priceHint: el('div', 'zest-dk-hint zest-dk-pricehint')     // a price that is a range, or by the unit
			};
			r.list.id = 'zest-dk-sugg' + n;
			r.list.setAttribute('role', 'listbox');
			r.list.hidden = true;
			r.codes.setAttribute('role', 'status');
			r.descHint.id = 'zest-dk-dh' + n;
			r.priceHint.id = 'zest-dk-ph' + n;
			var itemField = add(field(say('item'), r.name), r.list), label = itemField.querySelector('label');
			label.id = r.name.id + '-l';
			r.list.setAttribute('aria-labelledby', label.id);
			var amount = add(el('div', 'zest-dk-field'), el('div', 'zest-dk-label', say('amount')), r.amount);
			add(r.box, itemField, add(field(say('description'), r.desc), r.descHint), r.codes,
				add(el('div', 'zest-dk-nums'), field(say('qty'), r.qty), field(say('price_each'), r.rate), amount, r.priceHint),
				btn(say('remove_line'), 'quiet', function () { removeLine(r); }, 'zest-dk-rm'));
			[r.name, r.desc, r.qty, r.rate].forEach(function (x) { x.addEventListener('input', recalc); });
			[r.name, r.desc].forEach(function (x) { x.addEventListener('input', function () { codeWarning(r); }); });
			searchOn(r);
			rows.push(r);
			host.appendChild(r.box);
			codeWarning(r);
			return r;
		}
		function removeLine(r) {
			if (rows.length > 1) { rows.splice(rows.indexOf(r), 1); drop(r.box); }
			else {   // the last line is emptied, never taken away
				r.name.value = r.desc.value = r.rate.value = '';
				r.qty.value = '1';
				hints(r, '', '');
				closeList(r);
				codeWarning(r);
			}
			recalc();
			ed.suggest();
			ed.touched();
		}
		/** "(AB)" in a line, when it is somebody's code: said under the line (it never holds up Save). */
		function codeWarning(r) {
			var known = knownCodes(BOOT), found = codesIn(r.name.value, known);
			codesIn(r.desc.value, known).forEach(function (c) { if (found.indexOf(c) === -1) { found.push(c); } });
			if (r.codesKey === found.join(',')) { return; }   // it is read out only when it changes
			r.codesKey = found.join(',');
			clear(r.codes);
			found.forEach(function (c) { var who = whoseCode(BOOT, c); r.codes.appendChild(el('p', 'zest-dk-codewarn-line', who ? say('code_named', c, who) : say('code_someone', c))); });
		}
		/** The hints a pick leaves: words to fill in under Description, a range or a unit under the price. '' takes one away. */
		function hints(r, describe, price) {
			[[r.descHint, r.desc, describe ? say('describe', describe) : ''], [r.priceHint, r.rate, price]].forEach(function (h) {
				h[0].textContent = h[2];
				if (h[2]) { h[1].setAttribute('aria-describedby', h[0].id); } else { h[1].removeAttribute('aria-describedby'); }
			});
			if (describe) { r.desc.setAttribute('placeholder', describe); } else { r.desc.removeAttribute('placeholder'); }
		}

		/* the price search: the list came once with the page, so nothing is asked while typing */
		function searchOn(r) {
			r.name.addEventListener('input', function () {
				if (r.picked === null || r.name.value !== r.picked) { r.picked = null; hints(r, '', ''); }   // no longer the item picked
				openList(r);
			});
			r.name.addEventListener('keydown', function (e) {
				var open = r.found.length > 0, down = e.key === 'ArrowDown', n;
				if (down || e.key === 'ArrowUp') {
					if (!open) { openList(r); }
					n = r.found.length;
					if (!n) { return; }
					e.preventDefault();
					mark(r, r.at < 0 ? (down ? 0 : n - 1) : (r.at + (down ? 1 : -1) + n) % n);
				} else if (e.key === 'Enter') { if (open && r.at >= 0) { e.preventDefault(); take(r, r.found[r.at]); } }
				else if (e.key === 'Escape') { if (open) { e.preventDefault(); e.stopPropagation(); closeList(r); } }
				else if (e.key === 'Tab') { closeList(r); }
			});
			r.name.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== r.name) { closeList(r); } }, 150); });
			r.list.addEventListener('mousedown', function (e) { e.preventDefault(); });   // a press on the list keeps the cursor in Item
			combobox(r);
		}
		/** What a screen reader is told of the box, once there is a list to search. */
		function combobox(r) {
			if (r.combobox || !prices || !prices.items.length) { return; }
			r.combobox = true;
			r.name.setAttribute('role', 'combobox');
			r.name.setAttribute('aria-autocomplete', 'list');
			r.name.setAttribute('aria-controls', r.list.id);
			r.name.setAttribute('aria-expanded', 'false');
		}
		function closeList(r) {
			r.found = [];
			r.at = -1;
			clear(r.list).hidden = true;
			if (r.combobox) { r.name.setAttribute('aria-expanded', 'false'); }
			r.name.removeAttribute('aria-activedescendant');
		}
		function openList(r) {
			closeList(r);
			r.found = priceFind(prices, r.name.value);
			if (!r.found.length) { return; }
			r.found.forEach(function (it, i) {
				var o = el('li', 'zest-dk-sugg-opt'), about = [it.price != null ? money(it.price) : '', it.hint, it.group].filter(Boolean).join(' · ');
				o.id = r.list.id + '-' + i;
				o.setAttribute('role', 'option');
				o.setAttribute('aria-selected', 'false');
				add(o, el('span', 'zest-dk-sugg-item', it.item), about ? el('span', 'zest-dk-sugg-meta', about) : null, it.desc && it.desc !== it.item ? el('span', 'zest-dk-sugg-desc', it.desc) : null);
				o.addEventListener('click', function () { take(r, it); });
				r.list.appendChild(o);
			});
			r.list.hidden = false;
			combobox(r);
			r.name.setAttribute('aria-expanded', 'true');
		}
		function mark(r, i) {
			r.at = i;
			Array.prototype.forEach.call(r.list.children, function (o, k) {
				o.setAttribute('aria-selected', k === i ? 'true' : 'false');
				o.className = 'zest-dk-sugg-opt' + (k === i ? ' is-active' : '');
				if (k === i) { r.name.setAttribute('aria-activedescendant', o.id); if (o.scrollIntoView) { o.scrollIntoView({ block: 'nearest' }); } }
			});
		}
		/** A pick fills Item, Description and Price each. A price that is a range is left empty with its hint, words to fill in too. */
		function take(r, it) {
			var blanks = FILL_IN.test(it.desc);
			r.name.value = it.item;
			r.picked = r.name.value;
			r.desc.value = blanks ? '' : it.desc;
			r.rate.value = it.price != null ? centsTyped(it.price) : '';
			hints(r, blanks ? it.desc : '', it.price != null ? '' : it.hint);
			closeList(r);
			if (document.activeElement !== r.name) { focus(r.name); }
			codeWarning(r);
			recalc();
			ed.suggest();
			ed.touched();
		}

		var addBtn = btn(say('add_line'), 'secondary', function () {
			if (tooManyLines(rows.map(function (r) { return r.rate.value; }).concat(['1']))) { status(ed.say, say('max_lines', maxLines()), 'error'); return; }
			focus(line({}).name);
			recalc();
			ed.touched();
		}, 'zest-dk-addline');
		ed.form.appendChild(add(el('fieldset', 'zest-dk-set'), el('legend', '', say('lines')), source, host, addBtn, totalLine));
		self.prices().then(function (m) {
			prices = m;
			source.textContent = m.items.length ? priceSource(m) : '';
			source.hidden = source.textContent === '';
			rows.forEach(combobox);
		});

		ed.setLines = function (list) {
			rows.slice().forEach(function (r) { drop(r.box); });
			rows.length = 0;
			(Array.isArray(list) && list.length ? list : [{}]).forEach(line);
			recalc();
		};
		/** The lines as they stand. */
		ed.typedLines = function () { return rows.map(typed); };
		/**
		 * The lines as Save sends them (readLines()). Lines with nothing in them go first, from the screen too: "Line 3" is then
		 * the third line for the person, the page and the server alike.
		 */
		ed.readLines = function () {
			var full = rows.filter(function (r) { return !empty(r); });
			if (full.length) { rows.slice().forEach(function (r) { if (empty(r)) { rows.splice(rows.indexOf(r), 1); drop(r.box); } }); }
			return readLines(full.map(typed));
		};
		/** Words put into the lines by the deposit fix: [ { i, name, description } ], i a line of `sent`. */
		ed.putWords = function (list, sent) {
			(Array.isArray(list) ? list : []).forEach(function (x) {
				var r = x && typeof x === 'object' ? sent[parseInt(x.i, 10)] : null;
				if (!r || !r.box.isConnected) { return; }   // taken away since
				if (typeof x.name === 'string') { r.name.value = x.name; }
				if (typeof x.description === 'string') { r.desc.value = x.description; }
				hints(r, '', '');
				codeWarning(r);
			});
			recalc();
		};
		ed.codeWarning = codeWarning;
	}
	/** The price list, asked for once per page; an answer that fails is a list of nothing. */
	Desk.prototype.prices = function () {
		if (!this.pricesRead) { this.pricesRead = this.post('zest_desk_prices', {}).then(priceModel, function () { return priceModel(null); }); }
		return this.pricesRead;
	};

	/* ------------------------------------------------------------------ the editor: notes, terms, reference, due date */

	function editRest(ed) {
		var doc = ed.doc, draft = ed.draft, src = ed.src, usual = text(BOOT.terms_default);
		var notes = input('textarea', src.notes, { rows: '3', maxlength: '5000' });
		// the notes as the page itself last put them in the box, sent with Save: a payment schedule block that is still that one was typed by nobody
		ed.notesSet = draft && typeof draft.notes_set === 'string' ? draft.notes_set : text((doc || ed.seed || {}).notes);
		var terms = input('textarea', text(src.terms) || usual, { rows: '2', maxlength: '2000' });
		var ref = input('text', src.reference, { autocomplete: 'off', maxlength: '100' });
		ref.className += ' zest-dk-ref';

		/* the reference follows the suggestion until the person types in it; then the page never changes it */
		var rule = BOOT.reference && typeof BOOT.reference === 'object' ? BOOT.reference : {};
		var follows = function (value, d) { var v = phpTrim(text(value)); return v === '' || v === suggestReference(d.customer, d.lines, rule); };
		var auto = draft && typeof draft.ref_auto === 'boolean' ? draft.ref_auto : follows(src.reference, src);
		var refError = el('div', 'zest-dk-status zest-dk-ref-error');
		ed.refSay = function (words) {
			refError.textContent = words || '';
			refError.className = 'zest-dk-status zest-dk-ref-error' + (words ? ' is-error' : '');
			if (words) { refError.setAttribute('role', 'alert'); } else { refError.removeAttribute('role'); }
		};
		ref.addEventListener('input', function () { auto = false; ed.refSay(''); });
		ed.suggest = function () {
			if (!auto || !rule.write) { return; }
			var s = suggestReference({ zip: ed.box.zip.value }, ed.typedLines(), rule);
			if (ref.value !== s) { ref.value = s; }
		};

		/* an invoice's due date: none, or from the invoice's own date to a year after it */
		var due = null, issued = doc ? text(doc.issued) : ed.desk.today(), was = '';
		if (ed.isInv) {
			was = draft && typeof draft.due === 'string' ? draft.due : (doc ? dueDateOf(doc) : '');
			was = isNaN(dayNo(was)) ? '' : was;
			// a new invoice starts with the day the business's own number of days gives, when it said one
			var first = !doc && !(draft && typeof draft.due === 'string') && typeof BOOT.due_days === 'number' && !isNaN(dayNo(issued)) ? ymdOf(dayNo(issued) + BOOT.due_days) : was;
			due = input('date', first, { autocomplete: 'off', 'data-k': 'due' });
			due.className += ' zest-dk-due';
			if (!isNaN(dayNo(issued))) { due.min = issued; due.max = ymdOf(dayNo(issued) + 365); }
		}
		var halfTyped = function () { return !!(due && due.validity && due.validity.badInput); };
		/**
		 * Terms never say another date than the due date: empty or usual terms become "Due by <date>", and follow it; the date
		 * taken away, the usual terms come back. Terms somebody typed are never touched. (The server does the same.)
		 */
		var ours = ['', srvText(usual, 2000), 'Due upon completion', say('usual_terms')];
		var dueWords = function (v) { var l = longDate(v); return l ? say('due_terms', l) : ''; };
		var dueToTerms = function () {
			if (!due || halfTyped()) { return; }
			var t = srvText(terms.value, 2000), before = dueWords(was), next = dueWords(due.value);
			if (next) { if (ours.indexOf(t) !== -1 || (before && t === before)) { terms.value = next; } }
			else if (before && t === before) { terms.value = usual; }
			was = due.value;
		};
		if (due) { ['input', 'change'].forEach(function (e) { due.addEventListener(e, dueToTerms); }); dueToTerms(); }

		ed.form.appendChild(add(el('fieldset', 'zest-dk-set'), el('legend', '', say('notes_terms')), field(say('notes'), notes, say('notes_hint')),
			due ? field(say('due'), due, say('due_hint')) : null, field(say('terms'), terms),
			add(field(say('reference'), ref, rule.write ? say('reference_hint') : ''), refError)));
		ed.notes = notes;
		ed.terms = terms;
		ed.ref = ref;
		ed.due = due;
		ed.refAuto = function () { return auto; };
		/** What is wrong with the due date, in words, or ''. */
		ed.dueProblem = function () { return halfTyped() ? say('due_half') : (due && due.value.trim() && !dueOk(due.value.trim(), issued) ? say('due_bad') : ''); };

		/** The whole form filled from an estimate already in the app (zest_desk_prefill). */
		ed.fill = function (p) {
			p = p && typeof p === 'object' ? p : {};
			ed.setCustomer(p.customer);
			ed.setLines(linesAsTyped(p.lines));
			notes.value = ed.notesSet = text(p.notes);
			if (p.terms) { terms.value = p.terms; }
			ref.value = text(p.reference);
			auto = follows(ref.value, p);   // a reference that estimate carries is kept as it is
			ed.suggest();
			ed.setFor(whole(p.for_uid) ? String(p.for_uid) : '');   // that estimate's own salesperson; when the server cannot tell, a person chooses
			dueToTerms();
		};
		/** Is there anything here that filling in would lose? */
		ed.hasTyped = function () {
			return FIELDS.some(function (k) { return k !== 'state' && ed.box[k].value.trim() !== ''; })
				|| ed.typedLines().some(function (l) { return (l.name + l.description + l.rate).trim() !== ''; })
				|| notes.value.trim() !== '' || (!auto && ref.value.trim() !== '');
		};
	}

	/* ------------------------------------------------------------------ the editor: what is typed is kept */

	function editKeeping(ed) {
		var self = ed.desk, timer = null;
		var stop = function () { if (timer) { clearTimeout(timer); timer = null; } };
		var snapshot = function () {
			return {
				v: 1, at: Date.now(), base_version: ed.doc ? ed.doc.version : null, number: ed.number, pressed: ed.pressed, maybe_saved: ed.maybeSaved,
				from_id: ed.from_id, from_number: ed.from_number, from_fb: ed.from_fb, from_old: ed.from_old,
				customer: ed.customer(false), ship_on: ed.shipOn(), fb_client: ed.pick.id, pick_email: ed.pick.email,
				lines: ed.typedLines(), notes: ed.notes.value, notes_set: ed.notesSet, terms: ed.terms.value,
				reference: ed.ref.value, ref_auto: ed.refAuto(), due: ed.due ? ed.due.value : undefined, for_uid: ed.forBox.value, for_base: ed.baseFor
			};
		};
		ed.keep = function () { stop(); draftSet(ed.key, snapshot()); };
		/** The draft goes, and any keep still waiting: typing while a save runs cannot write it back. */
		ed.forget = function () { stop(); draftDrop(ed.key); };
		ed.touched = function () {
			if (ed.settled) { return; }
			self.dirty = true;
			stop();
			timer = setTimeout(ed.keep, 250);
		};
	}
	/** The banner over an editor that started from what was typed before. */
	function editRestored(ed) {
		var stale = !!ed.doc && ed.draft.base_version !== ed.doc.version, words = el('span', '', [ed.maybeSaved ? say('restored_maybe', ed.maybeSaved) : say(stale ? 'restored_stale' : 'restored'), ed.forMoved].filter(Boolean).join(' '));
		ed.desk.dirty = true;
		ed.restored.className = 'zest-dk-restored is-on';
		ed.restored.setAttribute('role', 'status');
		ed.restoredSay = function (t) { words.textContent = t; };
		add(ed.restored, words, btn(say('discard'), 'quiet', function () { ed.forget(); ed.desk.dirty = false; ed.desk.edit(ed.kind, ed.doc, ed.seed); }, 'zest-dk-discard'));
	}

	/* ------------------------------------------------------------------ the deposit limit, on the document and in the editor */

	/** Each finding: where it is, its words, why, and what to do with it. */
	function depositList(findings) {
		var ul = el('ul', 'zest-dk-dep-list');
		findings.forEach(function (f) {
			var li = add(el('li'), el('strong', '', text(f.where) + ': '), document.createTextNode(say('dep_found', text(f.words), text(f.why))));
			if (!depSure(f)) { li.appendChild(el('span', 'zest-dk-dep-hand', say('dep_unsure'))); }
			else if (!f.fixable) { li.appendChild(el('span', 'zest-dk-dep-hand', say('dep_by_hand'))); }
			ul.appendChild(li);
		});
		return ul;
	}
	/** The panel, or null when there is nothing to say. A sure ask holds the email (`hold`: in what words); a possible one only warns. */
	function depositPanel(dep, kind, hold) {
		var found = depFindings(dep), sure = depBlocking(dep) > 0;
		if (!found.length && !sure) { return null; }
		var box = el('section', 'zest-dk-dep ' + (sure ? 'is-over' : 'is-check'));
		var head = el('p', 'zest-dk-dep-head', limitWords(sure ? 'dep_over_' + (kind === 'invoice' ? 'invoice' : 'estimate') : 'dep_maybe', dep.limit));
		head.id = 'zest-dk-dep' + (++uid);
		box.setAttribute('aria-labelledby', head.id);
		return add(box, head, sure ? el('p', 'zest-dk-dep-hold', hold || say('dep_hold')) : null, found.length ? depositList(found) : null);
	}
	/** The findings the server gave with the document's last read, while they are of this very version. */
	function storedDeposit(ed) { var k = ed.desk.depOf; return k && ed.doc && k.id === ed.doc.id && String(k.version) === String(ed.doc.version) ? k.dep : null; }
	/** Draws the editor's panel; changed: what a fix took out and wrote; fix: its button is offered. */
	function drawDeposit(ed, dep, changed, fix) {
		clear(ed.depHost);
		if (changed) {
			var out = (Array.isArray(changed.removed) ? changed.removed : []).map(text).filter(Boolean).map(function (t) { return '"' + t + '"'; }).join(', ');
			var done = add(el('section', 'zest-dk-dep is-changed'), el('p', 'zest-dk-dep-head', say('dep_changed')),
				out ? el('p', '', say('dep_taken_out', out)) : null, changed.wrote ? el('p', '', say('dep_reads', changed.wrote)) : null);
			done.setAttribute('role', 'status');
			ed.depHost.appendChild(done);
		}
		var panel = depositPanel(dep, ed.kind, '');
		if (!panel) { return; }
		if (fix && depFindings(dep).some(function (f) { return depSure(f) && f.fixable; })) {
			var st = statusLine('zest-dk-dep-status'), b = btn(say('dep_fix'), 'primary', function () { fix(b, st); }, 'zest-dk-depfix');
			add(panel, btnRow(b), st);
		}
		ed.depHost.appendChild(panel);
	}
	/**
	 * "Fix the deposit wording": the server works out Estimates' own fix on what is in the editor now (it writes nothing); the
	 * page puts it into the boxes and says what was taken out and written. Nothing is kept until Save.
	 */
	function editDeposit(ed) {
		var self = ed.desk;
		var fix = function (b, st) {
			var g = ed.readLines(), sent = ed.rows.slice();
			if (g.problem) { status(st, g.problem, 'error'); return; }
			status(st, '');
			press(b, function () {
				return self.post('zest_desk_dep_fix', { kind: ed.kind, lines: g.lines, notes: ed.notes.value, terms: ed.terms.value, customer: ed.customer(true) }).then(function (r) {
					if (!ed.depHost.isConnected) { return; }
					var after = r.after && typeof r.after === 'object' ? r.after : null;
					if (r.changed !== true) {
						if (after) { drawDeposit(ed, after, null, fix); }
						if (!r.message) { return; }
						var line = ed.depHost.querySelector('.zest-dk-dep-status') || ed.depHost.appendChild(statusLine('zest-dk-dep-status'));
						status(line, r.message, 'error');
						return;
					}
					if (typeof r.notes === 'string') { ed.notes.value = ed.notesSet = r.notes; }
					if (typeof r.terms === 'string') { ed.terms.value = r.terms; }
					ed.putWords(r.lines, sent);
					ed.suggest();
					ed.touched();
					drawDeposit(ed, after, { removed: r.removed, wrote: text(r.wrote) }, fix);
					var head = ed.depHost.querySelector('.zest-dk-dep-head');
					head.setAttribute('tabindex', '-1');
					focus(head);
				}, function (e) { if (st.isConnected) { status(st, e.message, 'error'); } });
			});
		};
		drawDeposit(ed, storedDeposit(ed), null, fix);
	}

	/* ------------------------------------------------------------------ the editor: saving */

	function editSave(ed) {
		var self = ed.desk, doc = ed.doc, kind = ed.kind;
		ed.save = btn(doc ? say('save_changes') : sayFor('save', kind), 'primary', function () {
			if (ed.save.__zestLocked || ed.save.__zestBusy) { return; }
			var customer = ed.customer(true), dueProblem = ed.dueProblem(), g = null, problem = '', at = null;
			if (!customer.name) { problem = say('need_name'); at = ed.box.first; }
			else if (customer.email && !emailShaped(customer.email)) { problem = say('bad_email'); at = ed.box.email; }
			else if (dueProblem) { problem = dueProblem; at = ed.due; }
			else if (ed.forMissing()) { problem = say('for_need'); at = ed.forBox; }
			else { g = ed.readLines(); problem = g.problem; }
			if (problem) { status(ed.say, problem, 'error'); focus(at); return; }

			var args = Object.assign({ kind: kind, customer: customer, lines: g.lines, notes: ed.notes.value, terms: ed.terms.value, reference: ed.ref.value.trim() }, ed.forArgs());
			if (doc) { args.id = doc.id; args.base_version = doc.version; }
			else {
				if (!ed.pressed && self.monthDay() && ed.number.substr(7, 4) !== self.monthDay()) { ed.number = self.newNumber(kind); }   // never a number of another day
				args.number = ed.number;
				args.from_old = ed.from_old && !ed.from_id ? ed.from_old : '';   // always sent: empty says "made from nothing older"
				ed.pressed = true;
			}
			if (ed.from_id) { args.from_id = ed.from_id; }
			if (ed.from_fb) { args.from_fb = ed.from_fb; }
			if (ed.second) { args.second_invoice = ed.second; }
			if (ed.notesSet) { args.notes_set = ed.notesSet; }
			if (ed.due) { args.due = ed.due.value.trim(); }
			if (ed.pick.id) { args.fb_client = ed.pick.id; } else if (doc && ed.hadPick) { args.fb_client = ''; }   // the pick it came with was taken off
			ed.keep();
			press(ed.save, function () {
				status(ed.say, say('saving'));
				return self.post('zest_desk_save', args, 45000).then(function (r) { saved(r, args); }, function (e) { return notSaved(e, args); });
			});
		}, 'zest-dk-save');

		function saved(r, args) {
			ed.forget();
			self.dirty = false;
			toast(say(r.again ? 'saved_already' : (doc ? 'saved' : 'saved_as'), text(r.number)), 'success');
			if (args.fb_client && r.fb_client === '') { ed.unpick(); toast(say('pick_dropped'), 'error'); }   // null is "not known", never "dropped"
			if (r.schedule_rewritten === true) { toast(say('schedule_rewritten'), 'error'); }
			self.showDoc(r.id || (doc && doc.id), { focusTitle: true, deposit: r.deposit });
		}

		function notSaved(e, args) {
			if (e.code === 'locked') { status(ed.say, e.message || say('save_locked'), 'error'); return; }
			if (e.code === 'for_changed' && doc) { return forChanged(e); }
			if (e.code === 'changed') { status(ed.say, say(ed.maybe ? 'save_changed_maybe' : 'save_changed'), 'error'); offerReopen(); return; }
			if (e.maybe) { return doc ? maybeEdited(e) : maybeSaved(e); }
			if (!doc) {
				// a clear refusal stored nothing under the number, so it is no longer pressed: here, and in the draft that still
				// holds that very number (the person may have left and pressed another)
				ed.pressed = false;
				if (e.code === 'number_taken') { ed.number = self.newNumber(kind); }
				var kept = draftGet(ed.key);
				if (kept && kept.number === args.number) { kept.pressed = false; kept.number = ed.number; draftSet(ed.key, kept); }
			}
			if (e.code === 'invoiced' && e.fb_invoice && !doc) { askSecond(e.fb_invoice); return; }
			status(ed.say, e.message, 'error');
			if (e.code === 'for_invalid' && e.people) { BOOT.people = e.people; ed.forAgain(e.people); ed.touched(); }   // the list as it is now
			if (e.code === 'for_not_yours') { ed.forBack(); ed.touched(); }   // not theirs to hand on: back to whom it is for, so the rest can be saved
			if (/^for_/.test(e.code)) { focus(ed.forBox); return; }
			if (e.code === 'reference_invalid') { ed.refSay(e.message); focus(ed.ref); status(ed.say, say('save_reference'), 'error'); }
		}
		/** The billing system has an invoice of that estimate already: a second one only on this person's yes, which names that very invoice. */
		function askSecond(has) {
			status(ed.say, '');
			if (!ed.askHost) { ed.askHost = el('div'); ed.foot.appendChild(ed.askHost); }
			ask(ed.askHost, secondWords(has), say('second_yes'), 'primary', function () {
				ed.second = text(has.key);
				setTimeout(function () { ed.save.click(); }, 0);   // once this press has ended
			});
		}
		/** Someone changed who it is for since this editor opened: that is read again, the rest stays, and the person chooses. */
		function forChanged(e) {
			status(ed.say, e.message, 'error');
			focus(ed.forBox);
			return self.post('zest_desk_get', { id: doc.id }).then(function (data) {
				if (data.doc && ed.forBox.isConnected) { ed.forRead(data.doc); ed.touched(); }
			}, function () { if (ed.forBox.isConnected) { status(ed.say, say('for_unread'), 'error'); } });
		}
		/** An edit that may have landed: Save closes; the document opened again shows it. */
		function maybeEdited(e) {
			lock(ed.save);
			ed.maybe = true;
			self.dirty = false;
			status(ed.say, say('save_maybe', e.message), 'error');
			offerReopen();
		}
		function offerReopen() {
			if (doc && !ed.foot.querySelector('.zest-dk-reopen')) { ed.foot.appendChild(btn(say('open_again'), 'secondary', function () { self.dirty = false; self.showDoc(doc.id); }, 'zest-dk-reopen')); }
		}
		/** A new document that may be saved: looked for under the number the server tried. Save stays closed until the person has looked. */
		function maybeSaved(e) {
			var n = e.number || ed.number;
			lock(ed.save);
			ed.maybe = true;
			ed.maybeSaved = n;
			ed.keep();
			status(ed.say, say('save_looking', e.message, n), 'error');
			return self.findMine(kind, n).then(function (found) {
				if (found) {
					ed.forget();
					self.dirty = false;
					toast(say('saved_found', n), 'success');
					self.showDoc(found.id, { focusTitle: true });
					return;
				}
				self.dirty = false;
				status(ed.say, say('save_not_found', n), 'error');
				ed.offerNew();
			}, function () {
				self.dirty = false;
				status(ed.say, say('save_unlooked', e.message, n), 'error');
				ed.offerNew();
			});
		}
		/** Save stays closed; the list, or on purpose a new document with a number of its own. */
		ed.offerNew = function () {
			lock(ed.save);
			if (ed.foot.querySelector('.zest-dk-saveanew')) { return; }
			var list = btn(say('look_in_list'), 'secondary', function () { self.showList(); }, 'zest-dk-tolist');
			var anew = btn(say('save_as_new'), 'secondary', function () {
				ed.number = self.newNumber(kind);
				ed.pressed = false;
				ed.maybeSaved = '';
				ed.maybe = false;
				drop(list);
				drop(anew);
				unlock(ed.save);
				ed.save.click();
			}, 'zest-dk-saveanew');
			add(ed.foot, list, anew);
		};
	}
	/** A draft whose number was pressed (the tab was closed while it saved): Save stays closed while the page looks for it. */
	function editLookFor(ed) {
		var self = ed.desk, n = ed.maybeSaved, still = function () { return ed.foot.isConnected && ed.maybeSaved === n; };
		lock(ed.save);
		status(ed.say, say('maybe_looking', n), 'error');
		self.findMine(ed.kind, n).then(function (found) {
			if (!still()) { return; }
			if (!found) { ed.offerNew(); status(ed.say, say('save_not_found', n), 'error'); return; }
			ed.settled = true;
			ed.forget();
			self.dirty = false;
			status(ed.say, say('maybe_found', n), 'ok');
			if (ed.restoredSay) { ed.restoredSay(say('restored_saved', n)); }
			ed.foot.appendChild(btn(say('open_n', n), 'secondary', function () { self.showDoc(found.id, { focusTitle: true }); }, 'zest-dk-opensaved'));
		}, function () {
			if (still()) { ed.offerNew(); status(ed.say, say('maybe_unlooked', n), 'error'); }
		});
	}

	/* ================================================================== one document */

	/** The box with a document's number: its own for good, or temporary until the billing system gives it one. */
	function numberNote(d) {
		var temp = d.temporary === true, box = el('div', 'zest-dk-temp' + (temp ? '' : ' is-own'));
		return add(box, el('div', 'zest-dk-temp-num', sayFor(temp ? 'temp' : 'number', d.kind, text(d.number))), temp ? el('div', 'zest-dk-temp-why', say('temp_why')) : null);
	}

	/** Opens a document (read again from the store). opts: focusTitle after a save, deposit: that save's own findings. */
	Desk.prototype.showDoc = function (id, opts) {
		var self = this;
		return self.open('zest_desk_get', { id: id }, function (data) { self.drawDoc(data, Object.assign({}, opts || {}, { read: true })); },
			function () { self.showList(); }, function () { self.showDoc(id, opts); });
	};
	/** While a request of the document on screen runs, none of its actions can start; they show as unavailable. */
	Desk.prototype.docBusy = function (on) {
		this.inflight = Math.max(0, this.inflight + (on ? 1 : -1));
		var busy = this.inflight > 0;
		Array.prototype.forEach.call(this.root.querySelectorAll('.zest-dk-acts .zdz-btn, .zest-dk-payvoid'), function (b) {
			if (busy) { b.setAttribute('aria-disabled', 'true'); } else { b.removeAttribute('aria-disabled'); }
		});
	};
	/** An action of the document on screen: nothing happens while another one's request runs. */
	Desk.prototype.docBtn = function (label, kind, fn, cls) {
		var self = this;
		return btn(label, kind, function () { if (self.inflight === 0) { fn(); } }, cls);
	};
	/** What an action does with an answer that never came: its button stays closed, and the document is read again. */
	Desk.prototype.readAgain = function (go, st, words, again, after) {
		lock(go);
		status(st, words, 'error');
		setTimeout(function () { if (onPage(go)) { again(); } }, after || 2000);   // unless they have moved on
		return 'hold';
	};

	Desk.prototype.drawDoc = function (data, opts) {
		var self = this, d = data && data.doc && typeof data.doc === 'object' ? data.doc : {};
		opts = opts || {};
		var isInv = d.kind === 'invoice', isVoid = d.status === 'void', totals = d.totals || {}, due = toCents(totals.due), number = text(d.number);
		self.inflight = 0;
		if (self.host) { self.host.seen(d); }
		clear(self.root);
		var top = topBar(titled(d.kind, number), function () {
			if (d.linked) { self.kind = 'earlier'; self.oldKind = d.kind; } else { self.kind = isInv ? 'invoice' : 'estimate'; }
			self.showList();
		});
		self.root.appendChild(top.bar);

		/* what it is, and where it stands */
		if (d.linked) { self.root.appendChild(el('p', 'zest-dk-fb zest-dk-linked', sayFor('linked', d.kind, numberOf(number)))); }
		else if (d.fb_state === 'done' && numberOf(d.fb_number)) { self.root.appendChild(el('p', 'zest-dk-fb', say('in_was', numberOf(d.fb_number), number))); }
		else { self.root.appendChild(numberNote(d)); }
		self.root.appendChild(chipRow(stateChips({ kind: d.kind, status: d.status, total: totals.total, paid: totals.paid, emailed_at: d.emailed_at,
			fb_state: d.linked && d.fb_state === 'done' ? '' : d.fb_state, fb_number: d.fb_number }, false)));
		var about = function (words, cls) { if (words) { self.root.appendChild(el('p', 'zest-dk-meta' + (cls ? ' ' + cls : ''), words)); } };
		about(isInv && dueDateOf(d) ? say('row_due', longDate(dueDateOf(d))) : '', 'zest-dk-duedate');
		about(d.emailed_at ? (whole(d.emailed_count) > 1 ? say('emailed_times', whenAt(d.emailed_at), whole(d.emailed_count)) : say('emailed_once', whenAt(d.emailed_at))) : '');
		if (!d.linked) {   // a document of the billing system names no salesperson here: none is ever sent for it
			var sp = salespersonOf(d);
			about(sp ? say(sp.how === 'override' ? 'for_line_override' : 'for_line', personName(sp)) : say('for_line_nobody'), 'zest-dk-for');
		}

		/*
		 * The deposit limit, as the server reads this document; a save's own answer when this read has none; and after a payment
		 * or a void (whose answers carry none) the ones read before, for the words did not change. Kept for the editor's fix.
		 */
		var dep = data && 'deposit' in data ? data.deposit : opts.deposit;
		if (dep === undefined && !opts.read && self.depOf && self.depOf.id === d.id) { dep = self.depOf.dep; }
		self.depOf = d.id ? { id: d.id, version: d.version, dep: dep && typeof dep === 'object' ? dep : null } : null;
		// a sure ask on a document this person can't change is surely refused: no Email and no PDF to press, and the panel says why
		var held = !isVoid && !d.linked && !canEdit(d) && depBlocking(dep) > 0;
		var customer = self.customerPart(d, held);
		if (customer) { self.root.appendChild(customer); }
		about(d.from_number ? say('made_from', d.from_number) : (numberOf(d.from_fb) ? say('started_from', numberOf(d.from_fb)) : ''));
		if (!isVoid && !d.linked) { add(self.root, depositPanel(dep, d.kind, canEdit(d) ? '' : self.holdWords(d))); }

		/* what can be done with it */
		var acts = el('div', 'zdz-btn-row zest-dk-acts'), panel = el('div', 'zest-dk-panel'), pdfHost = el('div', 'zest-dk-pdfhost');
		if (!isVoid) {
			add(acts, held || d.est_row ? null : self.docBtn(say('email_customer'), 'primary', function () { self.emailPanel(panel, d); }, 'zest-dk-email'));
			if (isInv && d.linked && d.pay_no) { self.root.appendChild(el('p', 'zest-dk-meta zest-dk-old-no zest-dk-pay-no', d.pay_no)); }   // a payment would be refused now: why, and no button
			else if (isInv && due > 0) { acts.appendChild(self.docBtn(say('record_payment'), 'secondary', function () { self.payPanel(panel, d); }, 'zest-dk-pay')); }
			if (!isInv) {
				acts.appendChild(self.docBtn(say('make_invoice'), 'secondary', function () { self.makeInvoice(panel, d); }, 'zest-dk-toinv'));
			}
			if (!held) {
				var pdf = self.docBtn(say('pdf'), 'secondary', function () { self.getPdf(pdfHost, d, pdf); }, 'zest-dk-pdf');
				acts.appendChild(pdf);
			}
			if (canEdit(d)) { acts.appendChild(self.docBtn(say('edit'), 'secondary', function () { self.edit(d.kind, d, null); }, 'zest-dk-edit')); }
			if (d.est_row) { add(self.root, el('p', 'zest-dk-hint', say('in_estimates'))); }
			if (d.can_void) { acts.appendChild(self.docBtn(say('void_it'), 'quiet', function () { self.voidDoc(panel, d); }, 'zest-dk-void')); }
		}
		add(self.root, acts, pdfHost, panel, self.paper(data, titled(d.kind, number)));
		self.payments(d);
		if (!opts.read) { self.here = true; }   // drawn from an action's answer: its button is gone
		if (opts.focusTitle) { focus(top.title); } else { self.place(top.title); }
	};
	/** An invoice with this estimate's customer and lines, in the editor; a second one of the same estimate is asked about first. */
	Desk.prototype.makeInvoice = function (panel, d) {
		var self = this, has = d.fb_invoice && typeof d.fb_invoice === 'object' ? d.fb_invoice : null;
		var make = function () {
			self.edit('invoice', null, { customer: d.customer, lines: d.lines, notes: d.notes, terms: d.terms, reference: d.reference,
				from_id: d.id, from_number: d.number, salesperson: salespersonOf(d), second: has ? text(has.key) : '' });
		};
		if (has) { ask(panel, secondWords(has), say('second_yes'), 'primary', make); } else { make(); }
	};
	/** "Estimate <number>" or "Invoice <number>". */
	function titled(kind, number) { return say(kind === 'invoice' ? 'invoice_n' : 'estimate_n', number); }
	/** The question before a second invoice of one estimate. has: { number (may be ''), key }. */
	function secondWords(has) { var n = numberOf(has.number); if (has.ours || has.here) { return say(has.here ? 'second_ask_here' : 'second_ask_desk', text(has.number), text(has.total)); } return n ? say('second_ask', n) : say('second_ask_any'); }

	/** Why a document with a sure deposit ask can't be emailed by this person, and what can still be done. */
	Desk.prototype.holdWords = function (d) {
		if (d.changeable === false) {   // nobody can change it here any more
			if (d.fb_state === 'sending' && !d.approved_at) { return say('dep_sending'); }   // it comes back to the desk when that fails
			return say(billing().on ? 'dep_fixed_billing' : 'dep_fixed');
		}
		var maker = flat(typeof d.ask_maker === 'string' ? d.ask_maker : d.by);
		return say('dep_hold') + ' ' + (maker ? say('dep_ask_maker', maker) : say('dep_ask_office'));
	};

	Desk.prototype.voidDoc = function (panel, d) {
		var self = this, n = text(d.number);
		ask(panel, say(billing().on ? 'void_ask_billing' : 'void_ask', n), say('void_yes'), 'danger', function (st, go) {
			return self.post('zest_desk_void', { id: d.id }).then(function (r) { toast(say('voided', n), 'success'); self.drawDoc(r); }, function (e) {
				if (e.maybe) { return self.readAgain(go, st, say('void_maybe', e.message), function () { self.showDoc(d.id); }); }
				throw e;
			});
		}, { onBusy: function (on) { self.docBusy(on); } });
	};

	/* ------------------------------------------------------------------ the paper */

	/** The document as its customer gets it, drawn by the kit; plainly when the kit is not there. */
	Desk.prototype.paper = function (data, label) {
		var host = el('div', 'zest-dk-paper'), K = kit(), p = data && data.paper && typeof data.paper === 'object' ? data.paper : null;
		if (!p) { return host; }
		var ship = (Array.isArray(p.ship_to) ? p.ship_to : []).map(flat).filter(Boolean).join(', ');
		if (ship) { host.appendChild(el('p', 'zest-dk-meta zest-dk-ships', say('ships_to', ship))); }   // the kit's paper has no place for it
		try { host.appendChild(K && K.paper ? K.paper(p, { print: true, label: label }) : plainPaper(p, label)); } catch (e) { host.appendChild(plainPaper(p, label)); }
		return host;
	};
	/** The same paper with nothing but text: the customer, the lines, the totals, the notes and the terms. */
	function plainPaper(p, label) {
		var page = el('div', 'zest-dk-plain'), T = p.totals || {}, rows = el('tbody');
		page.setAttribute('role', 'document');
		page.setAttribute('aria-label', label);
		page.appendChild(el('div', 'zest-dk-plain-title', label + (p.issued ? ' · ' + shortDate(p.issued) : '')));
		(Array.isArray(p.billed_to) ? p.billed_to : []).forEach(function (x) { page.appendChild(el('div', '', x)); });
		(Array.isArray(p.lines) ? p.lines : []).forEach(function (l) {
			rows.appendChild(add(el('tr'), add(el('td'), el('div', 'zest-dk-plain-item', text(l.name)), l.description ? el('div', 'zest-dk-plain-text', l.description) : null),
				el('td', 'num', asTyped(l.qty)), el('td', 'num', showMoney(l.rate)), el('td', 'num', showMoney(l.amount))));
		});
		page.appendChild(add(el('table', 'zest-dk-plain-lines'), rows));
		(Array.isArray(T.taxes) ? T.taxes : []).forEach(function (x) { page.appendChild(el('div', 'zest-dk-plain-text', text(x.label) + ': ' + showMoney(x.amount))); });
		page.appendChild(el('div', 'zest-dk-plain-total', p.kind === 'invoice' ? say('old_money', showMoney(T.total), showMoney(T.paid || '0'), showMoney(T.due)) : say('total_estimate', showMoney(T.total))));
		[p.notes, p.terms].forEach(function (x) { if (x) { page.appendChild(el('div', 'zest-dk-plain-text', x)); } });
		return page;
	}

	/* ------------------------------------------------------------------ the customer, their link, and the PDF */

	/**
	 * What the customer did with the document's link: "Approved <when>", or how often it was opened, viewed and scrolled
	 * through, or "Not opened yet" once an email went with that link. Then what became of an approval in the billing system,
	 * the balance they are told when it is not the desk's, and until when their link works, with a way to turn it off. null:
	 * nothing to say (no link; a void document nobody approved).
	 */
	Desk.prototype.customerPart = function (d, held) {
		var self = this, isVoid = d.status === 'void', approved = d.kind === 'estimate' && !!d.approved_at;
		var v = d.customer_view && typeof d.customer_view === 'object' ? d.customer_view : {}, box = el('section', 'zest-dk-cust'), head = el('h3', '', say('customer'));
		head.id = 'zest-dk-cust' + (++uid);
		box.setAttribute('aria-labelledby', head.id);
		box.appendChild(head);
		var said = 0, line = function (words, cls) { if (words) { said++; box.appendChild(el('p', cls || 'zest-dk-cust-line', words)); } };
		if (approved) {
			var at = whenAt(d.approved_at);
			said++;
			if (d.approved_changed === true) {   // changed since: nothing marks it accepted, a person looks at it
				box.appendChild(chipRow([[say('chip_changed'), 'warn']]));
				line(at ? say('approved_at', at) : '');
			} else {
				box.appendChild(chipRow([[at ? say('approved_at', at) : say('chip_approved'), 'ok']]));
				if (!isVoid && ['waiting', 'done', 'failed'].indexOf(d.fb_accept) !== -1 && (billing().on || d.fb_accept === 'done')) { line(say('accept_' + d.fb_accept), 'zest-dk-cust-note'); }
			}
		} else if (!isVoid) {
			['opened', 'viewed', 'engaged'].forEach(function (level) {
				var n = seen(v, level), last = n ? whenAt(v[level].last || v[level].first) : '';
				if (n) { line(say(level + (n === 1 ? '_once' : '_times') + (last ? '_at' : ''), n === 1 ? last : n, last)); }
			});
			// only of an email sent with this link: one made by a send that then failed, beside an older email, says nothing
			var made = isoDate(v.since), went = isoDate(d.emailed_at);
			if (!said && v.link && made && went && went.getTime() >= made.getTime()) { line(say('not_opened')); }
		}
		if (!isVoid) {
			line(balanceWords(d), 'zest-dk-cust-note zest-dk-cust-bal');
			line(linkWords(d, held), 'zest-dk-cust-note zest-dk-cust-link');
			if (v.state === 'on' && v.can_off === true) { said++; self.linkOff(box, d, v.next === true && !held); }
		}
		return said ? box : null;
	};
	/** "Turn off the customer's link", asked in the page. `next`: the next email will make a new one. */
	Desk.prototype.linkOff = function (box, d, next) {
		var self = this, host = el('div', 'zest-dk-linkask');
		var b = self.docBtn(say('link_off'), 'secondary', function () {
			ask(host, say(next ? 'link_off_ask_next' : 'link_off_ask'), say('link_off_yes'), 'danger', function (st, go) {
				// the link this page shows (its since): one made meanwhile by another email is never the one turned off
				return self.post('zest_desk_link_off', { id: d.id, since: d.customer_view.since }).then(function (r) {
					toast(say('link_off_done'), 'success');
					self.drawDoc(r);
					var h = self.root.querySelector('.zest-dk-cust h3') || self.root.querySelector('h2');
					h.setAttribute('tabindex', '-1');
					focus(h);
				}, function (e) {
					if (e.maybe) { return self.readAgain(go, st, say('maybe_reopening', e.message), function () { self.showDoc(d.id); }); }
					throw e;
				});
			}, { onBusy: function (on) { self.docBusy(on); }, onCancel: function () { focus(b); } });
		}, 'zest-dk-linkoff');
		add(box, add(el('div', 'zdz-btn-row zest-dk-acts zest-dk-linkrow'), b), host);
	};
	/** Download PDF: the customer's copy as the document stands now. It records nothing, so it may be pressed again. */
	Desk.prototype.getPdf = function (host, d, b) {
		var self = this, st = statusLine();
		add(clear(host), st);
		status(st, say('pdf_busy'));
		self.docBusy(true);
		return press(b, function () { return self.post('zest_desk_pdf', { id: d.id }, 60000); }).then(function (r) {
			if (!r) { return; }   // it was running already
			saveFile(r.filename, r.pdf);
			status(st, '');
		}).catch(function (e) {
			status(st, (e && e.message) || say('failed'), 'error');
			st.setAttribute('role', 'alert');
		}).then(function () {
			self.docBusy(false);
			if (onPage(b) && document.activeElement === document.body) { b.focus({ preventScroll: true }); }   // the closed button dropped the keyboard's place
		});
	};
	/** A file made here from the answer (base64) and handed to the browser; nothing is opened, kept or sent. */
	function saveFile(name, b64) {
		var raw = window.atob(text(b64)), bytes = new Uint8Array(raw.length);
		for (var i = 0; i < raw.length; i++) { bytes[i] = raw.charCodeAt(i); }
		var url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' })), a = el('a');
		a.href = url;
		a.download = text(name) || 'document.pdf';
		a.hidden = true;
		document.body.appendChild(a);
		a.click();
		drop(a);
		setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
	}

	/* ------------------------------------------------------------------ emailing it */

	/** What an email's answer says: which address it went from, a link that could not be made, a possible ask in the message. */
	function mailed(r, kind, to) {
		toast(r.via === 'mailbox' ? say('mailed_mailbox') : (r.via === 'site' ? say('mailed_site') : say('mailed', to)), 'success');
		if (r.link === false) { toast(sayFor('mailed_no_link', kind), 'error'); }
		if (r.message_deposit && depFindings(r.message_deposit).length) { toast(limitWords('dep_message', r.message_deposit.limit), 'error'); }
	}
	/** The words of a send whose answer never came; "unsure" carries its own. */
	function mailMaybe(e) { return e.code === 'unsure' ? say('maybe_reopening', e.message) : say('mail_maybe', e.message); }

	/** Email to customer: to the document's own address only, asked once more with the address in it: one press, one email. */
	Desk.prototype.emailPanel = function (host, d) {
		var self = this, addr = text(d.customer && d.customer.email).trim(), n = text(d.number), can = canEdit(d);
		if (d.linked) { self.resendPanel(host, { kind: d.kind, number: d.number, email: addr, from: 'desk', id: d.id }); return; }
		var box = add(el('div', 'zest-dk-sheet'), el('h3', '', sayFor('mail', d.kind, n)));
		var toEditor = function () { self.edit(d.kind, d, null); };
		add(clear(host), box);
		if (!addr) {
			var close = btn(say('close'), 'secondary', function () { clear(host); }), fill = can ? btn(say('edit'), 'primary', toEditor) : null;
			add(box, alertLine(say(can ? 'mail_no_address' : 'mail_no_address_fixed'), 'zest-dk-noemail'), btnRow(fill, close));
			focus(fill || close);
			return;
		}
		var msg = input('textarea', '', { rows: '3', maxlength: '2000' }), asked = el('div', 'zest-dk-ask'), refused = el('div', 'zest-dk-refhost'), sent = false;
		var cancel = btn(say('cancel'), 'secondary', function () { if (self.inflight === 0) { clear(host); } }, 'zest-dk-email-cancel');
		var next = btn(say('mail_next'), 'primary', function () {
			if (sent || next.__zestLocked || self.inflight > 0) { return; }
			ask(asked, say('mail_ask', addr), say('mail_yes'), 'primary', function (st, go) {
				lock(next);
				cancel.disabled = true;
				msg.readOnly = true;
				return self.post('zest_desk_email', { id: d.id, to: addr, message: msg.value }, 60000).then(function (r) {
					sent = true;
					mailed(r, d.kind, addr);
					self.showDoc(d.id);
				}, function (e) {
					if (e.maybe) {   // never the same press again blind
						sent = true;
						if (e.link === false) { toast(sayFor('mailed_no_link', d.kind), 'error'); }
						return self.readAgain(go, st, mailMaybe(e), function () { self.showDoc(d.id); }, 2500);
					}
					cancel.disabled = false;
					msg.readOnly = false;
					if (e.code === 'deposit_over' && e.part === 'message') { refuse(e, true); unlock(next); focus(msg); return; }
					if (e.code === 'deposit_over' || e.code === 'placeholder' || /^schedule_/.test(e.code)) { refuse(e, false); return; }   // Send stays closed: the document has to change first
					unlock(next);
					throw e;
				});
			}, { onBusy: function (on) { self.docBusy(on); }, onCancel: function () { focus(next); } });
		}, 'zest-dk-send');
		/** A refusal before anything was sent, in place: the server's words, what it found, and Edit (not for the message's own words). */
		function refuse(e, inMessage) {
			var found = e.code === 'deposit_over' ? depFindings(e) : [];
			var edit = !inMessage && can ? btn(say('edit'), 'primary', toEditor, 'zest-dk-refused-edit') : null;
			var r = add(el('div', 'zest-dk-refused'), el('p', 'zest-dk-refused-msg', e.message), found.length ? depositList(found) : null, edit ? btnRow(edit) : null);
			r.setAttribute('role', 'alert');
			add(clear(refused), r);
			if (found.length && !inMessage) { self.depOf = { id: d.id, version: d.version, dep: { findings: found, blocking: found.filter(depSure).length, limit: e.limit } }; }   // the editor's fix reads them
			if (!inMessage) { setTimeout(function () { focus((edit || cancel).isConnected ? edit || cancel : null); }, 0); }
		}
		add(box, field(say('mail_to'), input('email', addr, { readonly: 'readonly' }), can ? sayFor('mail_to', d.kind) : say('mail_to_fixed')),
			field(say('mail_message'), msg, sayFor('mail_message', d.kind)), btnRow(next, cancel), asked, refused);
		focus(msg);
	};

	/* ------------------------------------------------------------------ payments */

	/** The payments recorded on an invoice, each with where it stands, and Void where the server allows it. */
	Desk.prototype.payments = function (d) {
		var self = this, pays = Array.isArray(d.pays) ? d.pays : [];
		if (pays.some(function (p) { return p && p.id === self.payIds[d.id]; })) { delete self.payIds[d.id]; }   // recorded after all: the next payment is a new one
		if (d.kind !== 'invoice' || !pays.length) { return; }
		var box = add(el('div', 'zest-dk-pays'), el('h3', '', say('payments')));
		pays.forEach(function (p) {
			var words = [showMoney(p.amount), methodWords(p.method) + (p.check_no ? ' #' + p.check_no : ''), shortDate(p.paid_on), text(p.by), p['void'] ? say('pay_void') : ''].filter(Boolean).join(' · ');
			var chip = payChip(p), host = el('div', 'zest-dk-payask');
			var row = add(el('div', 'zest-dk-payrow' + (p['void'] ? ' is-void' : '')), el('div', 'zest-dk-paytext', words), chip ? el('span', 'zest-dk-chip is-' + chip[1], chip[0]) : null);
			if (!p['void'] && p.can_void) {
				row.appendChild(self.docBtn(say('void_it'), 'quiet', function () {
					ask(host, say('pay_void_ask', showMoney(p.amount)), say('pay_void_yes'), 'danger', function (st, go) {
						return self.post('zest_desk_pay_void', { pay_id: p.id, id: d.id }).then(function (r) { toast(say('pay_voided'), 'success'); self.drawDoc(r); }, function (e) {
							if (e.maybe) { return self.readAgain(go, st, say('void_maybe', e.message), function () { self.showDoc(d.id); }); }
							throw e;
						});
					}, { onBusy: function (on) { self.docBusy(on); } });
				}, 'zest-dk-payvoid'));
			}
			box.appendChild(add(row, host));
		});
		self.root.appendChild(box);
	};
	/**
	 * Record payment. ONE payment id per invoice until a payment is known to be recorded: a press repeated after an answer
	 * that never came, or a new form for the same invoice, is the same payment to the store.
	 */
	Desk.prototype.payPanel = function (host, d) {
		var self = this;
		if (self.inflight > 0) { return; }
		var due = toCents((d.totals || {}).due) || 0, today = self.today(), methods = payMethods(), method = methods[0] || null;
		var payId = self.payIds[d.id] || (self.payIds[d.id] = 'p_' + draw(ID_LETTERS, 20));
		var amount = input('text', centsTyped(due), { inputmode: 'decimal', autocomplete: 'off', maxlength: '16' });
		var date = input('date', today, today ? { max: today, min: yearBefore(today) } : {});
		var number = input('text', '', { autocomplete: 'off', maxlength: '30' }), note = input('text', '', { autocomplete: 'off', maxlength: '500' });
		var numberField = field('', number), numberLabel = numberField.querySelector('label'), st = statusLine();
		var showNumber = function () { numberField.hidden = !(method && method.number); numberLabel.textContent = method ? say('pay_number', method.label) : ''; };
		var ways = segment('zest-dk-methods', say('pay_how'), methods.map(function (m) { return [m.key, m.label]; }), method ? method.key : '', true, function (key) {
			if (self.inflight > 0) { return; }
			method = methods.filter(function (m) { return m.key === key; })[0];
			ways.__zestMark(key);
			showNumber();
		});
		showNumber();
		var cancel = btn(say('cancel'), 'secondary', function () { if (self.inflight === 0) { clear(host); } }, 'zest-dk-pay-cancel');
		var go = btn(say('record_payment'), 'primary', function () {
			if (go.__zestLocked || go.__zestBusy) { return; }
			var typed = amount.value.trim(), c = typedCents(typed), day = date.value, problem = '', at = null;
			if (c == null || c <= 0) { problem = plainMarks() ? say('pay_need_amount') : say('pay_need_amount_like', likeThis(true)); at = amount; }
			else if (c > due) { problem = say('pay_over', money(due)); at = amount; }
			else if (isNaN(dayNo(day))) { problem = say('pay_need_date'); at = date; }
			else if (today && (day > today || day < yearBefore(today))) { problem = say('pay_bad_date'); at = date; }
			else if (method && method.number && !number.value.trim()) { problem = say('pay_need_number', numberLabel.textContent); at = number; }
			if (problem) { status(st, problem, 'error'); focus(at); return; }
			self.docBusy(true);
			cancel.disabled = true;
			var reopen = function (words) { return self.readAgain(go, st, words, function () { self.showDoc(d.id); }, 2500); };
			press(go, function () {
				status(st, say('pay_busy'));
				return self.post('zest_desk_pay', { id: d.id, pay_id_new: payId, amount: typed, paid_on: day, method: method ? method.key : '',
					check_no: method && method.number ? number.value.trim() : '', note: note.value.trim() }, 45000).then(function (r) {
					lock(go);
					delete self.payIds[d.id];
					self.docBusy(false);
					toast(say('pay_done', money(c)), 'success');
					self.drawDoc(r);
				}, function (e) {
					if (e.code === 'id_taken') { delete self.payIds[d.id]; reopen(say('pay_landed')); return; }   // an earlier press landed after all; the next one is new
					if (e.maybe) { reopen(say('pay_maybe', e.message)); return; }   // the invoice's other buttons stay closed until it is read again
					self.docBusy(false);
					cancel.disabled = false;
					status(st, e.message, 'error');
				});
			});
		}, 'zest-dk-paygo');
		add(clear(host), add(el('div', 'zest-dk-sheet'), el('h3', '', say('pay_on', text(d.number))), el('p', 'zest-dk-hint', say('pay_hint')),
			field(say('amount'), amount, say('pay_is_due', money(due))), field(say('pay_date'), date),
			add(el('div', 'zest-dk-field'), el('div', 'zest-dk-label', say('pay_how')), ways), numberField, field(say('pay_note'), note), btnRow(go, cancel), st));
		focus(amount);
	};

	/* ================================================================== Earlier: documents that began in the billing system */

	/**
	 * The earlier estimates or invoices this person may open (the server applies Estimates' own rule; nothing else reaches the
	 * page), each with its status in the billing system as of the site's copy and what the desk did with it. The filters and
	 * the box above search this list; "Find in all" asks the server, by number or customer name, any date.
	 */
	Desk.prototype.showEarlier = function () {
		var self = this, kind = self.oldKind = self.oldKind === 'invoice' ? 'invoice' : 'estimate';
		self.oldFilter = self.oldFilter || {};
		self.oldWords = self.oldWords || {};   // each kind keeps its own filter and its own words
		var rows = [], found = null, waitingFor = '', filter = self.oldFilter[kind] || OLD_FILTERS[kind][0][0];
		var here = function () { return list.isConnected && self.kind === 'earlier' && self.oldKind === kind; };

		var kinds = segment('zest-dk-old-kind', say('old_kinds'), [['estimate', say('tab_estimate')], ['invoice', say('tab_invoice')]], kind, true, function (k) { if (k !== kind) { self.oldKind = k; self.showList(); focus(self.root.querySelector('.zest-dk-old-kind .is-on')); } });
		var q = input('search', self.oldWords[kind] || '', { autocomplete: 'off', maxlength: '60', placeholder: say('old_search_eg'), 'aria-label': say('old_search') });
		var findBtn = btn(say('old_find'), 'secondary', find, 'zest-dk-old-find');
		var filters = segment('zest-dk-old-filters', say('old_show'), OLD_FILTERS[kind].map(function (f) { return [f[0], say(f[1])]; }), filter, true, function (f) {
			filter = self.oldFilter[kind] = f;
			filters.__zestMark(f);
			drawRows();
		});
		var asOf = el('p', 'zest-dk-meta zest-dk-old-asof'), count = el('p', 'zest-dk-meta zest-dk-old-count'), list = el('div', 'zest-dk-list zest-dk-old-list');
		list.setAttribute('aria-live', 'polite');
		add(self.root, add(el('div', 'zest-dk-old'), kinds, el('p', 'zest-dk-sub', sayFor('old_about', kind)), add(el('div', 'zest-dk-inline zest-dk-old-q'), q, findBtn), filters, asOf, count, list));

		function drawRows() {
			clear(list);
			self.oldWords[kind] = q.value;
			if (found && q.value.trim() !== found.term) { found = null; }
			filters.hidden = !!found;
			var show = found ? found.rows : rows, n = show.length, needle = q.value.trim().toLowerCase();
			if (found) {
				count.textContent = say(found.capped ? 'old_found_capped' : (found.more ? 'old_found_more' : (n === 1 ? 'old_found_one' : 'old_found_many')), !found.capped && !found.more && n === 1 ? found.q : n, found.q);
				if (!n) { list.appendChild(el('p', 'zest-dk-empty', say('old_none_found'))); }
			} else {
				show = rows.filter(function (r) { return oldPasses(r, filter) && (!needle || oldHay(r).indexOf(needle) !== -1); });
				n = show.length;
				// how many of how many: a filter is never read as "all"
				count.textContent = n === rows.length ? (n === 1 ? say('old_shown_one') : say('old_shown_many', n)) : say('old_shown_of', n, rows.length);
				if (!n) { list.appendChild(el('p', 'zest-dk-empty', say(needle ? 'old_none_find' : 'old_none'))); }
			}
			show.slice(0, 200).forEach(function (r) { list.appendChild(self.oldRow(r)); });
			if (!found && n > 200) { list.appendChild(el('p', 'zest-dk-meta', say('old_first_200'))); }
		}
		q.addEventListener('input', drawRows);
		q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); find(); } });
		function find() {
			var term = q.value.trim();
			if (term.length < 2) { count.textContent = say('old_find_short'); return; }
			count.textContent = say('old_finding');
			if (findBtn.__zestBusy) { waitingFor = term; return; }   // one is out: the newest words go when its answer lands
			waitingFor = '';
			press(findBtn, function () {
				return self.post('zest_desk_old_list', { kind: kind, q: term }, 60000).then(function (data) {
					if (!here()) { return; }
					if (q.value.trim() !== term) { drawRows(); return; }   // typed on meanwhile: this answer is for other words
					if (!data.allowed) { count.textContent = text(data.message) || say('old_not_allowed'); return; }
					found = { term: term, q: text(data.q) || term, rows: Array.isArray(data.rows) ? data.rows : [], more: !!data.more, capped: !!data.capped };
					drawRows();
				}, function (e) {
					if (!here()) { return; }
					if (q.value.trim() !== term) { drawRows(); } else { count.textContent = e.message; }
				});
			}).then(function () {
				var next = waitingFor;
				waitingFor = '';
				if (next && next !== term && here() && q.value.trim() === next) { find(); }
			});
		}

		list.appendChild(waiting(say('loading')));
		self.post('zest_desk_old_list', { kind: kind }, 60000).then(function (data) {
			if (!here()) { return; }
			if (!data.allowed) { add(clear(list), el('p', 'zest-dk-empty', text(data.message) || say('old_not_allowed'))); return; }
			rows = Array.isArray(data.rows) ? data.rows : [];
			var at = whenAt(data.as_of);
			asOf.textContent = [at ? say('old_as_of', at) : say('old_as_of_copy'), data.capped ? say('old_capped') : (data.more ? say('old_newest') : ''), data.desk_known === false ? say('old_desk_unread') : ''].filter(Boolean).join(' ');
			drawRows();
		}, function (e) {
			if (here()) { add(clear(list), alertLine(e.message, 'zest-dk-list-error'), btn(say('try_again'), 'secondary', function () { self.showList(); }, 'zest-dk-retrylist')); }
		});
	};
	Desk.prototype.oldRow = function (r) {
		var self = this, isInv = r.kind === 'invoice', closed = !!r.fb_only && r.in_copy !== true;   // one the site has only a summary of: nothing to open (the sealed history may have it whole)
		var b = el(closed ? 'div' : 'button', 'zest-dk-row zest-dk-old-row' + (closed ? ' is-static' : ''));
		b.setAttribute('data-id', text(r.fb_id));
		var chips = oldStatusChips(r, r.desk).concat(oldMarkedChips(r, r.desk), oldDeskChips(r.desk), r.fb_only ? [[say(closed ? 'old_no_lines' : 'old_made_there'), 'neutral']] : []);
		var meta = [shortDate(r.issued), r.area, r.item, isInv && toCents(r.paid) > 0 ? say('old_paid_owes', showMoney(r.paid), showMoney(r.owed)) : '',
			r.desk && r.desk.emailed_at ? say('old_resent_at', whenAt(r.desk.emailed_at)) : ''].map(text).filter(Boolean).join(' · ');
		add(b, add(el('div', 'zest-dk-row-top'), el('span', 'zest-dk-row-num', titled(r.kind, text(r.number))), r.sp ? el('span', 'zest-dk-row-for', r.sp) : null, el('span', 'zest-dk-row-total', showMoney(r.total))),
			el('div', 'zest-dk-row-who', text(r.customer) || say('no_name')), chipRow(chips), el('div', 'zest-dk-row-meta', meta));
		if (!closed) { b.type = 'button'; b.addEventListener('click', function () { self.showOld(r.kind, r.fb_id); }); }
		return b;
	};
	Desk.prototype.showOld = function (kind, id) {
		var self = this;
		return self.open('zest_desk_old_get', { kind: kind, fb_id: id }, function (data) { self.drawOld(data); },
			function () { self.kind = 'earlier'; self.showList(); }, function () { self.showOld(kind, id); });
	};
	/** One earlier document: the site's saved copy, to read; what the desk did with it; and what may be done from here. */
	Desk.prototype.drawOld = function (data) {
		var self = this, o = data.old && typeof data.old === 'object' ? data.old : {}, dk = data.desk && typeof data.desk === 'object' ? data.desk : null;
		var isInv = o.kind === 'invoice', n = numberOf(o.number), at = whenAt(o.as_of), changed = isInv ? whenAt(o.changed_at) : '';
		self.fresh();
		if (self.host) { self.host.seen(o); }
		var top = topBar(titled(o.kind, n), function () { self.kind = 'earlier'; self.oldKind = o.kind; self.showList(); });
		var state = { kind: o.kind, status: o.status, state: o.status, overdue: o.overdue, fb_word: o.fb_word };
		add(self.root, top.bar,
			el('p', 'zest-dk-fb zest-dk-old-note', [o.source === 'history' ? say(at ? 'old_sealed_at' : 'old_sealed', n, at) : say('old_copy_' + (isInv ? 'invoice' : 'estimate') + (at ? '_at' : ''), n, at), changed && changed !== at ? say('old_changed_at', changed) : ''].filter(Boolean).join(' ')),
			chipRow(oldStatusChips(state, dk).concat(oldMarkedChips(o, dk), oldDeskChips(dk))),
			isInv ? el('p', 'zest-dk-meta', say(at ? 'old_money_at' : 'old_money', showMoney(o.total), showMoney(o.paid), showMoney(o.owed), at)) : null);
		if (dk) {
			var times = whole(dk.emailed_count), wait = whole(dk.pays_waiting), to = text(dk.sent_to);
			if (dk.emailed_at) {
				self.root.appendChild(el('p', 'zest-dk-meta', times > 1 ? say(to ? 'old_sent_times_to' : 'old_sent_times', whenAt(dk.emailed_at), times, to) : say(to ? 'old_sent_to' : 'old_sent', whenAt(dk.emailed_at), to)));
			}
			if (wait) { self.root.appendChild(el('p', 'zest-dk-meta', wait === 1 ? say('old_pays_one') : say('old_pays_many', wait))); }
			if (dk.id) { self.root.appendChild(btnRow(btn(say('old_open_desk'), 'quiet', function () { self.showDoc(dk.id); }, 'zest-dk-old-desk'))); }
		}
		var acts = el('div', 'zdz-btn-row zest-dk-acts'), panel = el('div', 'zest-dk-panel'), why = el('div', 'zest-dk-old-why');
		if (o.can_resend) {
			acts.appendChild(self.docBtn(say('old_resend'), 'primary', function () {
				var last = !o.email && dk ? text(dk.sent_to) : '';   // the address on file; with none, the one it last went to, and said so
				self.resendPanel(panel, { kind: o.kind, number: n, email: text(o.email) || last, from: o.email ? 'file' : (last ? 'last' : ''), fb_id: o.fb_id });
			}, 'zest-dk-old-resend'));
		} else if (o.resend_no) { why.appendChild(el('p', 'zest-dk-meta zest-dk-old-no', o.resend_no)); }
		if (o.can_pay) { acts.appendChild(self.docBtn(say('old_pay'), 'secondary', function () { self.oldPay(panel, o); }, 'zest-dk-old-pay')); }
		else if (isInv && o.pay_no && o.pay_no !== o.resend_no) { why.appendChild(el('p', 'zest-dk-meta zest-dk-old-no', o.pay_no)); }
		if (o.can_paper === undefined ? o.can_resend : o.can_paper) {   // what the desk makes of a document it makes of its own record of it; an accepted estimate too
			if (!isInv) { acts.appendChild(self.docBtn(say('make_invoice'), 'secondary', function () { self.oldRecord(panel, o, function (d) { self.makeInvoice(panel, d); }); }, 'zest-dk-old-toinv')); }
			var pdf = self.docBtn(say('pdf'), 'secondary', function () { self.oldRecord(panel, o, function (d) { self.getPdf(panel, d, pdf); }); }, 'zest-dk-old-pdf');
			acts.appendChild(pdf);
		}
		if (o.can_new && !self.host) { acts.appendChild(self.docBtn(say('old_new'), 'secondary', function () { self.edit('estimate', null, { prefill_id: o.fb_id, prefill_number: n }); }, 'zest-dk-old-new')); }
		add(self.root, acts, why, o.can_resend && o.can_new && !self.host ? el('p', 'zest-dk-hint zest-dk-old-help', say('old_help')) : null, panel, self.paper(data, titled(o.kind, n)));
		focus(top.title);
	};
	/**
	 * Send it again: the address (the one on file is filled in; it can be typed over), a message, then the yes with the
	 * address in it. The desk's own record of the document first (one per document, made before anything is emailed), then the
	 * desk's email. o: { kind, number, email, from, fb_id }, or with `id` for a record the desk already has.
	 */
	Desk.prototype.resendPanel = function (host, o) {
		var self = this;
		if (self.inflight > 0) { return; }
		var n = numberOf(o.number), sent = false, asked = el('div', 'zest-dk-ask'), st = statusLine();
		var to = input('email', o.email, { autocomplete: 'off', maxlength: '200' }), msg = input('textarea', '', { rows: '3', maxlength: '2000' });
		var reopen = function () { if (o.fb_id) { self.showOld(o.kind, o.fb_id); } else { self.showDoc(o.id); } };
		var hold = function (on) { cancel.disabled = to.readOnly = msg.readOnly = on; if (on) { lock(next); } else { unlock(next); } };
		var cancel = btn(say('cancel'), 'secondary', function () { if (self.inflight === 0) { clear(host); } }, 'zest-dk-email-cancel');
		var next = btn(say('mail_next'), 'primary', function () {
			if (sent || next.__zestLocked || self.inflight > 0) { return; }
			var addr = to.value.trim();
			status(st, '');
			if (!addr || !emailAsTyped(addr)) { status(st, say(addr ? 'bad_email' : 'resend_need_email'), 'error'); focus(to); return; }
			ask(asked, sayFor('resend_ask', o.kind, n, addr), say('mail_yes'), 'primary', function (line, go) {
				hold(true);
				// nothing is emailed by this step, and the record is made only once: pressing again is safe
				var record = o.fb_id ? self.post('zest_desk_old_link', { kind: o.kind, fb_id: o.fb_id, 'for': 'send', to: addr }, 60000).then(null, function (e) {
					hold(false);
					throw e.maybe ? { message: say('resend_not_sent', e.message), settled: true } : { message: e.message, settled: true };
				}) : Promise.resolve({ id: o.id });
				return record.then(function (l) { return self.post('zest_desk_email', { id: l.id, to: addr, message: msg.value }, 60000); }).then(function (r) {
					sent = true;
					mailed(r, o.kind, addr);
					reopen();
				}, function (e) {
					if (e.maybe && !e.settled) { sent = true; return self.readAgain(go, line, mailMaybe(e), reopen, 2500); }
					if (!e.settled) { hold(false); }
					throw e;
				});
			}, { onBusy: function (on) { self.docBusy(on); }, onCancel: function () { focus(next); } });
		}, 'zest-dk-send');
		var from = o.email && ['file', 'last', 'desk'].indexOf(o.from) !== -1 ? say('resend_from_' + o.from) : say('resend_need_email');
		add(clear(host), add(el('div', 'zest-dk-sheet'), el('h3', '', sayFor('resend', o.kind, n)), field(say('mail_to'), to, from),
			field(say('mail_message'), msg, sayFor('mail_message', o.kind)), btnRow(next, cancel), asked, st));
		focus(o.email ? msg : to);
	};
	/** The desk's own record of an earlier document, made when there is none yet (nothing is emailed by it), then go( its document, the line to say something on ). what: pay, or paper for an invoice or a PDF made from it. */
	Desk.prototype.oldRecord = function (host, o, go, what) {
		var self = this, st = statusLine();
		if (self.inflight > 0) { return; }
		add(clear(host), st);
		self.docBusy(true);
		status(st, say('old_pay_opening'));
		self.post('zest_desk_old_link', { kind: o.kind, fb_id: o.fb_id, 'for': what || 'paper' }, 60000).then(function (r) {
			var d = r.doc && typeof r.doc === 'object' ? r.doc : {};
			self.docBusy(false);
			d.id = d.id || r.id;
			status(st, '');
			go(d, st);
		}, function (e) {
			self.docBusy(false);
			status(st, e.maybe ? say('old_pay_not', e.message) : e.message, 'error');
		});
	};
	/** A payment on an earlier invoice: the desk's record of it first, then the desk's own payment form. */
	Desk.prototype.oldPay = function (host, o) {
		var self = this;
		self.oldRecord(host, o, function (d, st) {
			if (d.pay_no) { status(st, d.pay_no, 'error'); return; }
			self.payPanel(host, d);
		}, 'pay');
	};

	/* ================================================================== Admin */

	/**
	 * The administrators' panel. While a billing system is connected: sending to it (the switch, a run, its sign-in, invoices
	 * still owing), what needs a person, and what will be sent. Always: the payment schedule, how to pay, the counts.
	 */
	Desk.prototype.showAdmin = function () {
		var self = this, body = el('div', 'zest-dk-admin');
		self.lastSend = null;
		self.payTyped = null;
		var top = topBar(say('admin_title'), function () { self.showList(); });
		add(self.fresh(), top.bar, add(body, waiting(say('loading'))));
		self.place(top.title);
		// the For list is read again as the panel opens: the choosers on the cards are drawn from it
		var fresh = self.post('zest_desk_boot', {}).then(function (b) { if (Array.isArray(b.people)) { BOOT = b; } }, function () { /* the list already here stands */ });
		Promise.all([self.post('zest_desk_admin', {}), fresh]).then(function (got) { if (body.isConnected) { self.drawAdmin(body, got[0]); } }, function (e) {
			if (body.isConnected) { add(clear(body), alertLine(e.message), btn(say('try_again'), 'secondary', function () { self.showAdmin(); })); }
		});
	};
	/** The panel on screen read again: everything but the cards of what will be sent, which stay as they are. */
	Desk.prototype.rereadAdmin = function () {
		var self = this, body = self.root.querySelector('.zest-dk-admin');
		if (!body) { return Promise.resolve(); }   // they have moved on
		return self.post('zest_desk_admin', {}).then(function (a) { if (body.isConnected) { self.drawAdmin(body, a); } },
			function (e) { if (body.isConnected) { toast(e.message, 'error'); } });
	};
	/**
	 * One press of the panel; its answer is the panel, drawn again. When it may have worked, the panel is read again instead
	 * of pressed again. o: words( answer ) for the toast, and its tone, timeout, cards (what will be sent changes too), after,
	 * refused( e ): true when the caller has dealt with a refusal itself.
	 */
	Desk.prototype.adminPress = function (b, st, action, args, o) {
		var self = this, body = self.root.querySelector('.zest-dk-admin');
		o = o || {};
		return press(b, function () {
			return self.post(action, args, o.timeout).then(function (r) {
				var words = o.words ? o.words(r) : '';
				if (words) { toast(words, o.tone ? o.tone(r) : 'success'); }
				if (!body.isConnected) { return; }
				if ('configured' in r || 'pay' in r || 'stats' in r) { self.drawAdmin(body, r); } else { self.rereadAdmin(); }   // an answer that is not the panel never draws an empty one
				if (o.after) { o.after(); }
				if (o.cards) { self.reloadPlans(); }
			}, function (e) {
				if (o.refused && o.refused(e)) { return; }   // the caller has something better to do with it
				if (e.maybe) {
					lock(b);
					status(st, say('admin_maybe', e.message), 'error');
					setTimeout(function () { if (body.isConnected) { self.rereadAdmin(); if (o.cards) { self.reloadPlans(); } } }, 2000);
					return;
				}
				if (o.moved && (e.code === 'bad_state' || e.code === 'not_found')) { toast(e.message, 'error'); self.rereadAdmin(); return; }   // somebody else, or a run, has moved it since
				status(st, e.message, 'error');
				if (o.after) { o.after(); }
			});
		});
	};
	/** A section of the panel with its heading. */
	function section(title, cls) { return add(el('section', 'zest-dk-set' + (cls ? ' ' + cls : '')), el('h3', '', title)); }
	/** A list in the panel's answer that holds objects only. */
	function listOf(v) { return (Array.isArray(v) ? v : []).filter(function (x) { return x && typeof x === 'object'; }); }

	Desk.prototype.drawAdmin = function (body, a) {
		var self = this, on = billing().on, cards = body.querySelector('.zest-dk-preview'), pay = self.payState();
		var hist = self.historyPart && a.history && typeof a.history === 'object' ? a.history : null, typed = hist ? self.historyTyped(body) : null;
		var last = a.last && typeof a.last === 'object' ? a.last : {};
		drop(cards);
		body.style.minHeight = body.offsetHeight + 'px';   // the page keeps its height while the panel is drawn again, so it never jumps
		window.requestAnimationFrame(function () { body.style.minHeight = ''; });
		clear(body);
		if (on) { body.appendChild(self.adminSync(a, last)); }
		if (a.away && typeof a.away === 'object') { body.appendChild(self.adminAway(a.away)); }
		add(body, a.schedule ? self.adminSchedule(a.schedule) : null, Array.isArray(a.pay) ? self.adminHowToPay(a.pay, pay) : null);
		if (pay && self.payTyped) { self.payTyped.toCursor(pay.cursor); }
		body.appendChild(adminCounts(a));
		if (hist) { self.historyPart(body, hist, typed); }
		if (!on) { return; }
		add(body, self.adminCheck(listOf(a.check)), adminNotes(listOf(last.notes)), self.adminAccepts(listOf(a.accepts)));
		if (!cards) { cards = self.adminPlans(); }
		add(body, cards, self.adminDates(listOf(last.dates_check), whole(last.dates_check_dropped)));
	};

	/* ------------------------------------------------------------------ Admin: sending to the billing system */

	/** A switch asked in the page before it is turned on; off needs no question. */
	Desk.prototype.adminSwitch = function (box, on, question, args, cls, cards) {
		var self = this, host = el('div'), st = statusLine();
		var b = btn(say(on ? 'turn_off' : 'turn_on'), on ? 'secondary' : 'primary', function () {
			if (on) { self.adminPress(b, st, 'zest_desk_admin_set', args('off')); return; }
			ask(host, question, say('turn_on'), 'primary', function () {
				return self.post('zest_desk_admin_set', args('on')).then(function (r) { var body = self.root.querySelector('.zest-dk-admin'); if (body) { self.drawAdmin(body, r); if (cards) { self.reloadPlans(); } } });
			});
		}, cls);
		return { button: b, host: host, status: st, into: function (row) { add(box, row || btnRow(b), host, st); } };
	};
	Desk.prototype.adminSync = function (a, last) {
		var self = this, on = !!a.catchup_on, box = section(say('sync'));
		var line = function (words, cls) { box.appendChild(el('p', cls, words)); };
		line(say(on ? 'sync_on' : 'sync_off'), 'zest-dk-switch-state is-' + (on ? 'on' : 'off'));
		if (a.sign_in && typeof a.sign_in === 'object') { line(signInWords(a.sign_in), 'zest-dk-signin is-' + (['ok', 'due', 'reconnect'].indexOf(a.sign_in.state) !== -1 ? a.sign_in.state : 'missing')); }
		var streak = whole(a.write_streak);
		if (streak) { line(say((streak === 1 ? 'streak_one' : 'streak_many') + (on ? '' : '_off'), streak), 'zest-dk-streak'); }
		if (last.at) { var did = runWords(last) || say('last_run_nothing'), at = whenAt(last.at); line(at ? say('last_run_at', at, did) : say('last_run', did), 'zest-dk-lastrun'); }
		var notRun = function (r) { return !!r.ran && r.ran.ran === false; };   // it did not even start: only why is said
		var sw = self.adminSwitch(box, on, say('sync_ask'), function (v) { return { catchup: v }; }, 'zest-dk-flip', true);
		var run = btn(say('run_now'), 'secondary', function () {
			status(sw.status, say('running'));
			self.adminPress(run, sw.status, 'zest_desk_admin_run', {}, { timeout: 90000, cards: true,
				words: function (r) { var w = runWords(r.ran); return w ? (notRun(r) ? w : say('ran', w)) : say('ran_nothing'); }, tone: function (r) { return notRun(r) ? '' : 'success'; } });
		}, 'zest-dk-run');
		sw.into(btnRow(sw.button, run));

		// an invoice with money still owing is marked sent there only with this on, and only when its reminders are off
		var owing = a.owing_sent === true || a.owing_sent === 'on', o = add(el('div', 'zest-dk-owing'), el('p', 'zest-dk-switch-name', say('owing')),
			el('p', 'zest-dk-switch-state is-' + (owing ? 'on' : 'off'), say(owing ? 'owing_on' : 'owing_off')));
		self.adminSwitch(o, owing, say('owing_ask'), function (v) { return { owing_sent: v }; }, 'zest-dk-owing-flip', false).into();
		return add(box, o);
	};

	/**
	 * Estimates goes on while the billing system does not answer, or without one: the switch, what stands or went wrong (the
	 * server's own sentences), and practice, which shows an administrator how it goes.
	 */
	Desk.prototype.adminAway = function (w) {
		var self = this, on = w.on === true, own = !billing().on, box = section(say(own ? 'away_own' : 'away'), 'zest-dk-away');
		add(box, el('p', 'zest-dk-switch-state is-' + (on ? 'on' : 'off'), own ? say(on ? 'away_own_on' : 'away_own_off') : say(on ? 'away_on' : 'away_off')));
		listOf(w.lines).forEach(function (l) { box.appendChild(el('p', 'zest-dk-away-line is-' + (l.tone === 'bad' || l.tone === 'warn' ? l.tone : 'ok'), l.text)); });
		var sw = self.adminSwitch(box, on, say(own ? 'away_own_ask' : 'away_ask'), function (v) { return { away: v }; }, 'zest-dk-away-flip', false), until = whenAt(w.practice), go;
		if (on || own) { sw.into(); return box; }
		go = btn(say(until ? 'away_try_end' : 'away_try'), 'secondary', function () { self.adminPress(go, sw.status, 'zest_desk_admin_set', { away_practice: until ? 'stop' : 'start' }); }, 'zest-dk-away-try');
		box.appendChild(el('p', 'zest-dk-hint', until ? say('away_trying', until) : say('away_try_hint')));
		sw.into(btnRow(sw.button, go));
		return box;
	};

	/* ------------------------------------------------------------------ Admin: the payment schedule, how to pay, counts */

	/** off | test | on. Turning it on, or on for more people, is asked in the page; narrowing it or turning it off is not. */
	Desk.prototype.adminSchedule = function (s) {
		var self = this, mode = s.mode === 'test' || s.mode === 'on' ? s.mode : 'off', box = section(say('schedule'), 'zest-dk-sched'), host = el('div'), st = statusLine();
		var seg = segment('zest-dk-sched-seg', say('schedule'), ['off', 'test', 'on'].map(function (m) { return [m, say('sched_' + m)]; }), mode, false, function (m, b) {
			if (m === mode || b.__zestBusy) { return; }
			status(st, '');
			if (m === 'off' || (m === 'test' && mode === 'on')) { self.adminPress(b, st, 'zest_desk_admin_set', { schedule: m }); return; }
			ask(host, scheduleAsk(m, s.estimates_mode, s.agreements_mode), say('turn_on'), 'primary', function () {
				return self.post('zest_desk_admin_set', { schedule: m }).then(function (r) { var body = self.root.querySelector('.zest-dk-admin'); if (body) { self.drawAdmin(body, r); } });
			});
		});
		var state = function (v) { return hasWords('sched_a_' + v) ? say('sched_a_' + v) : bare(v); };
		return add(box, seg, el('p', 'zest-dk-meta zest-dk-sched-why', say('sched_why', state(s.estimates_mode), state(s.agreements_mode))), host, st);
	};

	/**
	 * How a customer pays, as their invoice's page and PDF say it: a list of ways, each a name and what to do. The panel is
	 * drawn again whenever an answer comes, and a person may be typing here right then: `kept` holds what was typed and not
	 * saved, which stays in its boxes, and where the cursor was, so no key lands anywhere else. A list nobody changed shows
	 * the server's.
	 */
	var PAY_ROWS = 6;
	Desk.prototype.adminHowToPay = function (pay, kept) {
		var self = this, had = JSON.stringify(payLines(listOf(pay))), box = section(say('howpay'), 'zest-dk-howpay'), list = el('div', 'zest-dk-howpay-list'), st = statusLine(), rows = [];
		var none = el('p', 'zest-dk-meta', say('howpay_none'));
		var refresh = function () {
			none.hidden = rows.length > 0;
			more.hidden = rows.length >= PAY_ROWS;
			rows.forEach(function (r, i) { r.box.setAttribute('aria-label', say('howpay_row', i + 1)); });
		};
		var row = function (r) {
			var x = { box: el('div', 'zest-dk-howpay-row'), label: input('text', r.label, { maxlength: '40', autocomplete: 'off', placeholder: say('howpay_label_eg') }),
				text: input('textarea', r.text, { rows: '2', maxlength: '300', autocomplete: 'off', placeholder: say('howpay_text_eg') }) };
			x.box.setAttribute('role', 'group');
			add(x.box, field(say('howpay_label'), x.label), field(say('howpay_text'), x.text), btn(say('howpay_remove'), 'quiet', function () { rows.splice(rows.indexOf(x), 1); drop(x.box); refresh(); focus(more.hidden ? save : more); }, 'zest-dk-howpay-rm'));
			rows.push(x);
			list.appendChild(x.box);
			return x;
		};
		var more = btn(say('howpay_add'), 'secondary', function () { focus(row({}).label); refresh(); }, 'zest-dk-howpay-add');
		var save = btn(say('howpay_save'), 'primary', function () {
			var typed = rows.map(function (r) { return { label: r.label.value, text: r.text.value }; }), lines = payLines(typed);
			var unnamed = rows.filter(function (r) { return r.text.value.trim() !== '' && r.label.value.replace(/[:\s]+/g, '') === ''; })[0];
			if (unnamed) { status(st, say('howpay_need'), 'error'); focus(unnamed.label); return; }
			status(st, '');
			self.adminPress(save, st, 'zest_desk_admin_set', { pay_lines: lines }, {
				words: function () {
					var s = self.payTyped;   // what was typed after the press is a new change, and is kept; the rest is saved now
					if (s && JSON.stringify(s.rows()) === JSON.stringify(typed)) { s.saved = true; }
					return say('howpay_saved');
				},
				after: function () {   // the keyboard's place is this part, never the top of the page, and never a button a key could press
					var h = self.root.querySelector('.zest-dk-howpay h3');
					if (h && document.activeElement === document.body) { h.setAttribute('tabindex', '-1'); focus(h); }
				}
			});
		}, 'zest-dk-howpay-save');
		(kept && kept.rows ? kept.rows : listOf(pay)).forEach(row);
		refresh();
		add(box, el('p', 'zest-dk-hint', say('howpay_hint')), none, list, btnRow(more, save), st);
		self.payTyped = {
			saved: false,
			rows: function () { return rows.map(function (r) { return { label: r.label.value, text: r.text.value }; }); },
			changed: function () { return JSON.stringify(payLines(this.rows())) !== had || rows.some(function (r) { return r.text.value.trim() === '' && r.label.value.trim() !== ''; }); },
			/** The box the cursor is in: [ row, which, its selection ], or null. */
			cursor: function () {
				var at = null;
				rows.forEach(function (r, i) { ['label', 'text'].forEach(function (k) { if (document.activeElement === r[k]) { at = [i, k, r[k].selectionStart, r[k].selectionEnd, r[k].scrollTop]; } }); });
				return at;
			},
			toCursor: function (c) {
				var at = c && rows[c[0]] ? rows[c[0]][c[1]] : null;
				if (at) { at.focus({ preventScroll: true }); at.setSelectionRange(c[2], c[3]); at.scrollTop = c[4]; }
			}
		};
		return box;
	};
	/** What is typed under How to pay and not saved, and where the cursor is, before the panel is drawn again. */
	Desk.prototype.payState = function () {
		var s = this.payTyped;
		return s ? { rows: !s.saved && s.changed() ? s.rows() : null, cursor: s.cursor() } : null;
	};

	/** What the store holds. Without a billing system only what is kept, what is void, and the approvals. */
	function adminCounts(a) {
		var box = section(say('counts')), s = a.stats && typeof a.stats === 'object' ? a.stats : null, acc = a.accept_counts && typeof a.accept_counts === 'object' ? a.accept_counts : {};
		var row = function (label, words) { box.appendChild(add(el('div', 'zest-dk-statrow'), el('span', 'zest-dk-statlabel', label), el('span', '', words))); };
		if (!s) { return add(box, el('p', 'zest-dk-empty', say('counts_unread'))); }
		[['docs', 'count_docs'], ['pays', 'count_pays']].forEach(function (p) {
			var c = s[p[0]] && typeof s[p[0]] === 'object' ? s[p[0]] : {}, live = ['waiting', 'sending', 'done', 'check'];
			row(say(p[1]), (billing().on ? live.map(function (k) { return say('count_' + k, whole(c[k])); })
				: [say('count_kept', live.reduce(function (n, k) { return n + whole(c[k]); }, 0))]).concat([say('count_void', whole(c['void']))]).join(' · '));
		});
		if (billing().on && whenAt(s.oldest_waiting_at)) { row(say('count_oldest'), whenAt(s.oldest_waiting_at)); }
		[['approved', 'count_approved']].concat(billing().on ? [['waiting', 'count_accept_waiting'], ['failed', 'count_accept_failed']] : []).forEach(function (c) {
			if (acc[c[0]] != null) { row(say(c[1]), String(whole(acc[c[0]]))); }
		});
		return box;
	}

	/* ------------------------------------------------------------------ Admin: check by hand */

	/** What the app would not send again by itself: why, who it is for, Send again, or the number it was entered under by hand. */
	Desk.prototype.adminCheck = function (items) {
		var self = this, box = section(say('check')), unread = false;
		if (!items.length) { return add(box, el('p', 'zest-dk-empty', say('check_none'))); }
		items.forEach(function (c) {
			var isPay = c.kind === 'pay', number = text(c.number), id = text(c.id), st = statusLine(), row = el('div', 'zest-dk-checkrow'), at = whenAt(c.fb_at);
			row.setAttribute('data-id', id);
			row.setAttribute('tabindex', '-1');   // the keyboard's place comes back here after a choice
			add(row, el('div', 'zest-dk-row-num', isPay ? (toCents(c.amount) ? say('check_pay_of', showMoney(c.amount), number) : say('check_pay', number)) : number),
				el('div', 'zest-dk-row-meta', [checkWords(c.note), at].filter(Boolean).join(' · ')));
			if (!isPay) {
				var sp = salespersonOf(c), known = c.salesperson_known !== false;
				unread = unread || !known;
				row.appendChild(el('div', 'zest-dk-check-for', !known ? say('check_unread') : (sp ? say(sp.how === 'override' ? 'for_line_override' : 'for_line', personName(sp)) : say('check_nobody'))));
				if (known && c.can_set_for === true) {   // only where the server says it may still change
					var line = statusLine('zest-dk-check-status');
					add(row, self.whoFor({ id: id, number: number, person: sp, suggest: c.salesperson_suggest, say: function (w, tone) { status(line, w, tone); }, after: function () {
						return self.rereadAdmin().then(function () { focus(rowById(self.root, '.zest-dk-checkrow', id)); });
					} }), line);
				}
			}
			var again = btn(say('check_again'), 'secondary', function () {
				self.adminPress(again, st, 'zest_desk_admin_retry', { kind: c.kind, id: id }, { cards: true, words: function () { return say('check_back'); } });
			}, 'zest-dk-retry');
			// a document needs the number it was given there; a payment needs none
			var box2 = input('text', '', { autocomplete: 'off', maxlength: '40', placeholder: say(isPay ? 'check_hand_eg_pay' : 'check_hand_eg') });
			var mark = btn(say('check_hand'), 'secondary', function () {
				var n = numberOf(box2.value);
				if (n ? !NUMBER_OK.test(n) : !isPay) { status(st, say(n ? 'check_hand_bad' : 'check_hand_need'), 'error'); focus(box2); return; }
				self.adminPress(mark, st, 'zest_desk_admin_done', Object.assign({ kind: c.kind, id: id }, n ? { fb_number: n } : {}), { cards: true, words: function () { return say('check_hand_done'); } });
			}, 'zest-dk-handdone');
			box.appendChild(add(row, btnRow(again), field(say(isPay ? 'check_hand_pay' : 'check_hand_as'), add(el('div', 'zest-dk-inline'), box2, mark), '', box2), st));
		});
		if (unread) {
			var read = btn(say('check_reread'), 'secondary', function () { press(read, function () { return self.rereadAdmin(); }); }, 'zest-dk-check-reread');
			box.appendChild(btnRow(read));
		}
		return box;
	};
	function rowById(root, cls, id) { return Array.prototype.filter.call(root.querySelectorAll(cls), function (x) { return x.getAttribute('data-id') === id; })[0] || null; }

	/**
	 * An administrator chooses who a document is for. o: id, number, person (its salesperson now, or null), suggest (the
	 * salesperson for that postal code: offered first, used only on "Use this"), say( words, tone ), after() reads again.
	 */
	Desk.prototype.whoFor = function (o) {
		var self = this, team = listOf(BOOT.people);
		if (!team.length) { return null; }
		var cur = o.person ? String(o.person.uid) : '', hint = !o.person && o.suggest && typeof o.suggest === 'object' && o.suggest.uid != null ? String(o.suggest.uid) : '';
		var sel = el('select', 'zest-dk-input zest-dk-plan-forsel'), number = text(o.number);
		var build = function (list, keep) {
			var have = {}, option = function (v, words) { var x = el('option', '', words); x.value = v; sel.appendChild(x); have[v] = true; };
			clear(sel);
			if (!cur) { option('', say('for_choose')); }
			listOf(list).forEach(function (p) { var v = text(p.uid); if (v && !have[v]) { option(v, v === hint ? say('who_suggested', personName(p)) : personName(p)); } });
			if (cur && !have[cur]) { option(cur, personName(o.person)); }   // its own salesperson, though this list lacks them
			if (o.person && o.person.how === 'override') { option('0', say('who_clear')); }
			sel.value = have[keep] ? keep : cur;
		};
		build(team, cur || hint);
		var use = btn(say('who_use'), 'secondary', function () {
			var v = sel.value;
			if (v === '') { o.say(say('who_need'), 'error'); return; }
			press(use, function () {
				o.say('');
				return self.post('zest_desk_admin_set_for', { id: o.id, uid: v }).then(function () {
					toast(say(v === '0' ? 'who_cleared' : 'who_done', number || o.id), 'success');
					return o.after();
				}, function (e) {
					if (e.people) { BOOT.people = e.people; build(e.people, sel.value); }   // the list as it is now
					if (e.maybe) {
						lock(use);
						o.say(say('who_maybe', e.message), 'error');
						setTimeout(function () { if (onPage(use)) { o.after(); } }, 2000);
						return;
					}
					o.say(e.message, 'error');
				});
			});
		}, 'zest-dk-plan-use');
		use.setAttribute('aria-label', number ? say('who_use_for', number) : say('who_use_someone'));
		var f = field(say('who'), add(el('div', 'zest-dk-inline is-wrap'), sel, use), '', sel);
		f.__zestUse = use;
		return f;
	};

	/* ------------------------------------------------------------------ Admin: notes, approvals, dates */

	/** What the runs want an administrator to know, newest first. */
	function adminNotes(notes) {
		if (!notes.length) { return null; }
		var box = section(say('sync_notes'), 'zest-dk-cnotes');
		notes.slice().reverse().forEach(function (n) {
			var words = runNoteWords(n), at = whenAt(n.at);
			box.appendChild(el('p', 'zest-dk-cnote', [n.number ? say('said_of', n.number, words) : words, at].filter(Boolean).join(' · ')));
		});
		return box;
	}
	/** Estimates the customer approved that could not be marked accepted there. The approval stands here; Try again puts it back in the line. */
	Desk.prototype.adminAccepts = function (items) {
		var self = this;
		if (!items.length) { return null; }
		var box = section(say('accepts'), 'zest-dk-accepts');
		items.forEach(function (it) {
			var row = add(el('div', 'zest-dk-acceptrow'), el('p', 'zest-dk-acceptline', text(it.message) || text(it.number))), st = statusLine();
			row.setAttribute('data-id', text(it.id));
			if (it.manual !== true) {   // entered there by hand: the app has nothing there to mark
				var b = btn(say('try_again'), 'secondary', function () { self.adminPress(b, st, 'zest_desk_admin_accept_retry', { id: it.id }, { moved: true, words: function () { return say('check_back'); } }); }, 'zest-dk-acceptretry');
				add(row, btnRow(b), st);
			}
			box.appendChild(row);
		});
		return box;
	};
	/**
	 * Dates the app left alone because it could not tell who changed them: the newest 10, the rest behind "Show all".
	 * "Checked" takes off only the lines on screen, each by its key and time, so one listed since stays.
	 */
	Desk.prototype.adminDates = function (items, dropped) {
		var self = this;
		if (!items.length && !dropped) { return null; }
		var box = section(say('dates'), 'zest-dk-datecheck'), newest = items.slice().reverse(), more = null, st = statusLine();
		var line = function (it) { var at = whenAt(it.at); return el('p', 'zest-dk-datecheck-line', dateWords(it) + (at ? ' · ' + at : '')); };
		box.appendChild(el('p', 'zest-dk-meta', say('dates_about')));
		newest.slice(0, 10).forEach(function (it) { box.appendChild(line(it)); });
		if (newest.length > 10) {
			more = add(el('details', 'zest-dk-datecheck-more'), el('summary', 'zest-dk-datecheck-all', say('dates_all', newest.length)));
			newest.slice(10).forEach(function (it) { more.appendChild(line(it)); });
			box.appendChild(more);
		}
		if (dropped) { box.appendChild(el('p', 'zest-dk-meta zest-dk-datecheck-dropped', dropped === 1 ? say('dates_dropped_one') : say('dates_dropped_many', dropped))); }
		var done = btn(say('dates_checked'), 'secondary', function () {
			var seenNow = (more && !more.open ? newest.slice(0, 10) : newest).map(function (it) { return [text(it.key), text(it.at)]; }).filter(function (x) { return x[0] && x[1]; });
			self.adminPress(done, st, 'zest_desk_admin_set', { dates_checked: '1', dates_seen: seenNow, dates_dropped_seen: dropped }, { words: function (r) {
				var n = whole(r.dates_gone);
				if (n) { return n === 1 ? say('dates_gone_one') : say('dates_gone_many', n); }
				return say(!seenNow.length && dropped ? 'dates_dropped_cleared' : 'dates_gone_none');
			} });
		}, 'zest-dk-datecheck-done');
		return add(box, btnRow(done), st);
	};

	/* ------------------------------------------------------------------ Admin: what will be sent, document by document */

	/** The section with its list, read now, on "Read again", and after what changes it. */
	Desk.prototype.adminPlans = function () {
		var self = this, plans = el('div', 'zest-dk-plans');
		plans.__zestSum = el('p', 'zest-dk-preview-sum');     // one short line is read out, not the cards
		plans.__zestSum.setAttribute('aria-live', 'polite');
		plans.__zestLast = el('p', 'zest-dk-preview-last');   // the last send's answer, when its card has left the list
		var read = btn(say('plan_reread'), 'secondary', function () { press(read, function () { return self.loadPlans(plans); }); }, 'zest-dk-preview-reload');
		setTimeout(function () { self.loadPlans(plans); }, 0);   // once it is on the page
		return add(section(say('plan'), 'zest-dk-preview'), el('p', 'zest-dk-hint', say('plan_about')), btnRow(read), plans.__zestSum, plans.__zestLast, plans);
	};
	Desk.prototype.reloadPlans = function () { var p = this.root.querySelector('.zest-dk-plans'); return p ? this.loadPlans(p) : Promise.resolve(); };
	/**
	 * Reads the waiting documents and draws a card for each; only the latest read is drawn. While a "Send this one" runs the
	 * list on screen is not read again (its answer has a card to land on): the latest such read waits for it.
	 */
	Desk.prototype.loadPlans = function (host) {
		var self = this, mine;
		if (!host.isConnected) { return Promise.resolve(); }
		if (host.__zestDrawn && self.sending > 0) { self.later = function () { self.loadPlans(host); }; return Promise.resolve(); }
		mine = self.plansSeq = (self.plansSeq || 0) + 1;
		add(clear(host), waiting(say('loading')));
		return self.post('zest_desk_admin_preview', {}, 60000).then(function (r) {
			if (mine !== self.plansSeq || !host.isConnected) { return; }
			var items = listOf(r.items), last = self.lastSend, onCard = false;
			host.__zestDrawn = true;
			clear(host);
			items.forEach(function (it) {
				var card = self.planCard(it, host);
				host.appendChild(card);
				if (last && text(it.id) === last.id) { card.__zestSay(last.words, last.tone); onCard = true; }
			});
			host.__zestSum.textContent = items.length > 1 ? say('plan_many', items.length) : say(items.length ? 'plan_one' : 'plan_none');
			host.__zestLast.textContent = last && !onCard ? (last.number ? say('said_of', last.number, last.words) : last.words) : '';
			host.__zestLast.className = 'zest-dk-preview-last' + (last && !onCard ? ' is-' + last.tone : '');
			if (r.more) { host.appendChild(el('p', 'zest-dk-hint zest-dk-preview-more', say('plan_more'))); }
			self.lastSend = null;   // shown once, on the first read after the send
		}, function (e) {
			if (mine !== self.plansSeq || !host.isConnected) { return; }
			host.__zestSum.textContent = '';
			add(clear(host), alertLine(e.message));
		});
	};
	/** A send ended; `then` (or the read that waited) runs when none is left. */
	Desk.prototype.sendEnded = function (then) {
		this.sending = Math.max(0, (this.sending || 0) - 1);
		if (then) { this.later = then; }
		if (this.sending === 0 && this.later) { var fn = this.later; this.later = null; fn(); }
	};

	/** What a new customer there is made with: the plan's fields, in the desk's words and order. */
	var NEW_CUSTOMER = [['fname', 'first'], ['lname', 'last'], ['organization', 'company'], ['email', 'email'], ['mob_phone', 'phone'], ['home_phone', 'phone_home'], ['bus_phone', 'phone_work'], ['fax', 'fax'],
		['p_street', 'street'], ['p_street2', 'street2'], ['p_city', 'city'], ['p_province', 'region'], ['p_code', 'postcode'], ['p_country', 'country'], ['s_street', 'plan_ship_street'], ['s_street2', 'plan_ship_street2'],
		['s_city', 'plan_ship_city'], ['s_province', 'plan_ship_region'], ['s_code', 'plan_ship_postcode'], ['s_country', 'plan_ship_country'], ['note', 'note']];
	var PLAN_CUSTOMER = { picked: 'plan_c_picked', from_estimate: 'plan_c_estimate', by_email: 'plan_c_email', none: 'plan_c_none' };
	var PLAN_LINK = { desk_estimate: 'plan_l_desk', billing_estimate: 'plan_l_billing', none: 'plan_l_none', waits: 'plan_l_waits' };

	/** One waiting document exactly as it will go: who it is for, what its paper says there, the customer, the lines, the payments, its problems. */
	Desk.prototype.planCard = function (it, host) {
		var self = this, isInv = it.kind === 'invoice', number = text(it.number), id = text(it.id), sp = salespersonOf(it), own = !!(it.old || it.linked_note);   // own: the billing system's own document, nothing is made for it
		var lines = listOf(it.lines), problems = (Array.isArray(it.problems) ? it.problems : []).map(text), has = function (p) { return problems.indexOf(p) !== -1; };
		var c = el('section', 'zest-dk-plan'), line = statusLine('zest-dk-plan-status');
		var said = c.__zestSay = function (words, tone) { status(line, words, tone); };
		var row = function (label, words) { if (words) { c.appendChild(add(el('div', 'zest-dk-plan-row'), el('span', 'zest-dk-plan-label', label), el('span', 'zest-dk-plan-value', words))); } };
		var list = function (title, cls, items) { if (items.length) { var ul = el('ul', cls); items.forEach(function (x) { ul.appendChild(el('li', '', x)); }); add(c, title ? el('h4', '', title) : null, ul); } };
		c.setAttribute('data-id', id);
		c.setAttribute('tabindex', '-1');
		c.appendChild(add(el('div', 'zest-dk-plan-head'), el('span', 'zest-dk-plan-title', titled(it.kind, number)), el('span', 'zest-dk-plan-total', it.total_cents == null ? '' : money(whole(it.total_cents)))));

		if (own) { c.appendChild(el('p', 'zest-dk-plan-linked', text(it.linked_note) || say('plan_linked'))); }
		else { row(say('plan_for'), sp ? (hasWords('plan_how_' + sp.how) ? say('plan_for_how', personName(sp), say('plan_how_' + sp.how)) : personName(sp)) : say('plan_for_nobody')); }
		var who = own || it.can_set_for !== true ? null : self.whoFor({ id: id, number: number, person: sp, suggest: it.salesperson_suggest, say: said, after: function () {
			if (self.sending > 0) { said(say('who_later'), 'ok'); }   // another card's send runs: the list is read once it has ended
			return self.loadPlans(host).then(function () { focus(rowById(host, '.zest-dk-plan', id)); });
		} });
		add(c, who);

		var ll = it.location_line, first = lines[0] && /^location$/i.test(text(lines[0].name).trim());
		row(say('plan_location'), ll && typeof ll === 'object' ? [ll.name, ll.description].map(flat).filter(Boolean).join(': ') : (flat(ll) || (first ? say('plan_location_own') : '')));
		row(say('plan_notes_end'), (Array.isArray(it.notes_tail) ? it.notes_tail.map(text).join('\n') : text(it.notes_tail)).trim());
		var po = text(it.po_create), poEnd = text(it.po_final);
		row(say('plan_po'), poEnd ? (po && po !== poEnd ? say('plan_po_then', po, poEnd) : poEnd) : (po ? say('plan_po_only', po) : ''));
		if (!own) {
			var cl = it.client && typeof it.client === 'object' ? it.client : {}, words = say(PLAN_CUSTOMER[cl.how] || 'plan_c_none');
			row(say('plan_customer'), (cl.how === 'picked' || cl.how === 'from_estimate') && text(cl.id) ? say('plan_with_id', words, cl.id) : words);
			var made = it.customer_new && typeof it.customer_new === 'object' ? it.customer_new : {}, fields = NEW_CUSTOMER.filter(function (x) { return text(made[x[0]]).trim() !== ''; });
			if (fields.length) { c.appendChild(el('p', 'zest-dk-plan-newhead', say('plan_new_customer'))); }
			list('', 'zest-dk-plan-new', fields.map(function (x) { return say('plan_field', say(x[1]), made[x[0]]); }));
		}
		if (isInv) {
			var days = it.due_offset_days == null || it.due_offset_days === '' ? NaN : Number(it.due_offset_days);
			if (days >= 0) { row(say('plan_due'), days === 0 ? say('plan_due_same') : (days === 1 ? say('plan_due_one') : say('plan_due_many', days))); }
			if (!own) {
				var lk = it.estimate_link && typeof it.estimate_link === 'object' ? it.estimate_link : {}, link = PLAN_LINK[lk.how] || 'plan_l_none';
				row(say('plan_estimate'), text(lk.fb_id) && (link === 'plan_l_desk' || link === 'plan_l_billing') ? say('plan_with_id', say(link), lk.fb_id) : say(link));
			}
		}
		list(say('lines'), 'zest-dk-plan-lines', lines.map(function (l) {
			var rate = parseInt(l.rate_cents, 10), qty = text(l.qty) || '1', amount = isNaN(rate) ? null : lineCents(qty, rate);
			return [text(l.name), asTyped(qty) + ' × ' + (isNaN(rate) ? '?' : money(rate)) + (amount == null ? '' : ' = ' + money(amount))].join(' · ');
		}));
		list(say('payments'), 'zest-dk-plan-pays', listOf(it.payments).map(function (p) { return [money(whole(p.amount_cents)), methodWords(p.type), shortDate(p.date)].filter(Boolean).join(' · '); }));
		list('', 'zest-dk-plan-problems', problems.map(function (p) { return problemWords(p, it); }));

		/* Send this one, asked in the page; its answer is said on the card and in a message */
		var asked = el('div', 'zest-dk-sendask'), name = function (words) { return number ? say('said_of', number, words) : words; };
		var send = btn(say('send_one'), 'secondary', function () {
			if (send.__zestLocked || send.__zestBusy) { return; }
			said('');
			ask(asked, number ? say('send_ask', number) : say('send_ask_this'), say('send_yes'), 'primary', function (st, go) {
				var use = who && who.__zestUse, reread = function () { self.reloadPlans(); };
				lock(send);
				lock(use);   // nor the salesperson changed under it
				self.sending = (self.sending || 0) + 1;
				return self.post('zest_desk_admin_send_one', { id: it.id }, 120000).then(function (r) {
					var ok = r.ok === true, n = text(r.number) || number, tone = ok ? 'ok' : 'error';
					var w = sendWords(r) || (ok ? (numberOf(r.fb_number) ? say('send_done_as', numberOf(r.fb_number)) : say('send_done')) : (r.code ? say('send_not_why', bare(r.code)) : say('send_not')));
					self.lastSend = { id: id, number: n, words: w, tone: tone };
					said(w, tone);
					toast(n ? say('said_of', n, w) : w, ok ? 'success' : 'error');
					if (!ok) { unlock(send); }
					unlock(use);
					self.sendEnded(reread);
				}, function (e) {
					self.lastSend = { id: id, number: number, words: e.maybe ? say('send_maybe', e.message) : e.message, tone: 'error' };
					if (e.maybe) {   // it may have gone: never pressed again blind, the list is read again instead
						lock(go);
						status(st, say('send_maybe_reading', e.message), 'error');
						toast(name(say('send_maybe', e.message)), 'error');
						self.sendEnded(null);
						setTimeout(function () { if (onPage(go)) { self.loadPlans(host); } }, 2000);
						return 'hold';
					}
					unlock(send);
					unlock(use);
					toast(name(e.message), 'error');
					self.sendEnded(reread);
					throw e;
				});
			}, { onCancel: function () { focus(send); } });
		}, 'zest-dk-sendone');
		send.setAttribute('aria-label', number ? say('send_one_of', number) : say('send_one_this'));

		// closed, with the reason in words, while it cannot go
		var why = [has('no_salesperson') ? 'send_no_person' : '',
			has('estimate_not_sent_yet') ? 'send_after_estimate' : (has('estimate_unreadable') ? 'send_estimate_unread' : (it.estimate_link && it.estimate_link.how === 'waits' ? 'send_store_quiet' : '')),
			has('salesperson_mixed') ? 'send_mixed' : '', has('initials_shared') ? 'send_shared' : ''].filter(Boolean).map(function (k) { return say(k); }).join(' ');
		var whyLine = why ? el('p', 'zest-dk-plan-why', why) : null;
		if (whyLine) { lock(send); whyLine.id = 'zest-dk-why' + (++uid); send.setAttribute('aria-describedby', whyLine.id); }
		return add(c, btnRow(send), whyLine, asked, line);
	};

	/* ================================================================== the start */

	function init() {
		var root = document.getElementById('zest-desk');
		if (!root || root.__zestDesk) { return; }
		root.__zestDesk = new Desk(root);
		root.__zestDesk.start();
	}
	var held = null;   // the desk that another screen holds
	/**
	 * The desk on one document, inside another screen (desk-layer.js). first: { doc: its id } or { old: { kind, id } } for one of
	 * the billing system's; close(): somebody went back out of it; seen( document ): one was drawn.
	 */
	function mount(root, first, close, seen) {
		var d = root.__zestDesk = held = new Desk(root);
		d.host = { first: first || {}, close: function () { held = null; close(); }, seen: seen || function () {} };
		d.start();
		return d;
	}
	// leaving the page itself with something typed and not saved: the browser's own question (Back in the desk asks in place)
	window.addEventListener('beforeunload', function (e) {
		var root = document.getElementById('zest-desk');
		if ((root && root.__zestDesk && root.__zestDesk.dirty) || (held && held.dirty)) { e.preventDefault(); e.returnValue = ''; }
	});

	/** For the page: init; for another screen: mount. Desk and ui: for a part of the screens in a file of its own (desk-history.js). The rest is the rules above, without the screens, for whoever checks them. */
	window.ZESTDesk = {
		init: init, mount: mount, words: WORDS, say: say, boot: function (b) { BOOT = b || {}; }, Desk: Desk,
		ui: { el: el, add: add, clear: clear, btn: btn, btnRow: btnRow, statusLine: statusLine, status: status, field: field, input: input, segment: segment, section: section, listOf: listOf,
			ask: ask, press: press, lock: lock, focus: focus, text: text, showMoney: showMoney, shortDate: shortDate, titled: titled },
		rules: { toCents: toCents, typedCents: typedCents, typedQty: typedQty, linesAsTyped: linesAsTyped, lineCents: lineCents, qtyOk: qtyOk, centsTyped: centsTyped, whenAt: whenAt, dayNo: dayNo, longDate: longDate, yearBefore: yearBefore, dueOk: dueOk,
			srvLine: srvLine, customerName: customerName, emailAsTyped: emailAsTyped, suggestReference: suggestReference, codesIn: codesIn, whoseCode: whoseCode, knownCodes: knownCodes,
			tooManyLines: tooManyLines, readLines: readLines, priceModel: priceModel, priceFind: priceFind, depBlocking: depBlocking, limitWords: limitWords, stateChips: stateChips, payChip: payChip,
			methodWords: methodWords, linkWords: linkWords, balanceWords: balanceWords, oldPasses: oldPasses, oldHay: oldHay, oldStatusChips: oldStatusChips, oldDeskChips: oldDeskChips,
			oldMarkedChips: oldMarkedChips, cleanNote: cleanNote, noteCode: noteCode, checkWords: checkWords, runNoteWords: runNoteWords, problemWords: problemWords, sendWords: sendWords,
			runWords: runWords, signInWords: signInWords, scheduleAsk: scheduleAsk, dateWords: dateWords, payLines: payLines }
	};
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
	document.addEventListener('zdz_widgets_rendered', init);
}());
