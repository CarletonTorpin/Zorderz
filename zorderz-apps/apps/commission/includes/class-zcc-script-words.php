<?php
/**
 * The sentences of the Commission page (assets/js/widget.js and assets/js/sales.js), for a site in another language.
 *
 * The scripts carry every one of these in English and look a sentence up by its English words, so an English site sends
 * nothing. Where a translation says one another way, send() puts it into window.zccWords before they run.
 * tests/js/script-words.test.mjs keeps this list and the scripts equal.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZCC_Script_Words {

	/** Give the scripts their sentences, those that the site says another way. */
	public static function send( string $handle ): void {
		$own = array_filter( self::all(), static function ( $said, $english ) {
			return is_string( $said ) && '' !== $said && $said !== $english;
		}, ARRAY_FILTER_USE_BOTH );
		if ( $own ) {
			wp_add_inline_script( $handle, 'window.zccWords = ' . wp_json_encode( $own, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	/** Every sentence: the English => the site's. */
	public static function all(): array {
		return array(
			'That could not be loaded just now. Try again in a minute.' => __( 'That could not be loaded just now. Try again in a minute.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Opening invoice %s…' => __( 'Opening invoice %s…', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Open invoice %s here' => __( 'Open invoice %s here', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Invoice %s' => __( 'Invoice %s', 'zorderz' ),
			'Close' => __( 'Close', 'zorderz' ),
			'In Commission' => __( 'In Commission', 'zorderz' ),
			'Locked' => __( 'Locked', 'zorderz' ),
			'Not locked yet' => __( 'Not locked yet', 'zorderz' ),
			'Billed' => __( 'Billed', 'zorderz' ),
			'Costs' => __( 'Costs', 'zorderz' ),
			'Left after costs' => __( 'Left after costs', 'zorderz' ),
			'Commission' => __( 'Commission', 'zorderz' ),
			'Does not count' => __( 'Does not count', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Cost %s' => __( 'Cost %s', 'zorderz' ),
			'How' => __( 'How', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Lines (%s)' => __( 'Lines (%s)', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Shared sale (%1$s): %2$s at %3$s, divided' => __( 'Shared sale (%1$s): %2$s at %3$s, divided', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Shared sale (%1$s): %2$s, divided' => __( 'Shared sale (%1$s): %2$s, divided', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Shared sale (%s): each at their own rate' => __( 'Shared sale (%s): each at their own rate', 'zorderz' ),
			'by their tiers' => __( 'by their tiers', 'zorderz' ),
			'Paid' => __( 'Paid', 'zorderz' ),
			'Partly paid' => __( 'Partly paid', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Paid on %s' => __( 'Paid on %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Dated %s' => __( 'Dated %s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'The whole invoice: %1$s billed, %2$s of costs, %3$s of commission.' => __( 'The whole invoice: %1$s billed, %2$s of costs, %3$s of commission.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'The whole invoice: %1$s billed, %2$s of costs.' => __( 'The whole invoice: %1$s billed, %2$s of costs.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Card fee, left out: %s' => __( 'Card fee, left out: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Discount, taken off: %s' => __( 'Discount, taken off: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Still owed by the customer: %s.' => __( 'Still owed by the customer: %s.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Still owed by the customer: %s. The commission is on the whole invoice.' => __( 'Still owed by the customer: %s. The commission is on the whole invoice.', 'zorderz' ),
			'Invoices' => __( 'Invoices', 'zorderz' ),
			'Discounts, taken off' => __( 'Discounts, taken off', 'zorderz' ),
			'Card fees, left out' => __( 'Card fees, left out', 'zorderz' ),
			'Rate' => __( 'Rate', 'zorderz' ),
			'Earns on' => __( 'Earns on', 'zorderz' ),
			'Base pay' => __( 'Base pay', 'zorderz' ),
			'Total pay' => __( 'Total pay', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s, invoices: %2$s' => __( '%1$s, invoices: %2$s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Partly paid: %1$s of %2$s still owed. It counts once it is paid in full.' => __( 'Partly paid: %1$s of %2$s still owed. It counts once it is paid in full.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Not paid yet: %s. It counts once it is paid.' => __( 'Not paid yet: %s. It counts once it is paid.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s is locked. %2$s locked it on %3$s, at %4$s. These numbers no longer change.' => __( '%1$s is locked. %2$s locked it on %3$s, at %4$s. These numbers no longer change.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s is locked, since %2$s, at %3$s. These numbers no longer change.' => __( '%1$s is locked, since %2$s, at %3$s. These numbers no longer change.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Invoices paid since then and not locked yet: %s. Lock again after you pay them.' => __( 'Invoices paid since then and not locked yet: %s. Lock again after you pay them.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'To lock %s, choose the paid and partly paid invoices.' => __( 'To lock %s, choose the paid and partly paid invoices.', 'zorderz' ),
			'Once you have paid this commission, lock the month. Later changes to these invoices cannot change these numbers then.' => __( 'Once you have paid this commission, lock the month. Later changes to these invoices cannot change these numbers then.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'In question, and not in this figure: %s' => __( 'In question, and not in this figure: %s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'As it was worked out: %1$s of commission on %2$s billed.' => __( 'As it was worked out: %1$s of commission on %2$s billed.', 'zorderz' ),
			'Pay it as it was worked out' => __( 'Pay it as it was worked out', 'zorderz' ),
			'Pay nothing on it' => __( 'Pay nothing on it', 'zorderz' ),
			'Undo' => __( 'Undo', 'zorderz' ),
			'Taken back.' => __( 'Taken back.', 'zorderz' ),
			'Lines called "%s" cost us nothing' => __( 'Lines called "%s" cost us nothing', 'zorderz' ),
			'Show the new figure' => __( 'Show the new figure', 'zorderz' ),
			'Looked at, and nothing is paid on them here: %s' => __( 'Looked at, and nothing is paid on them here: %s', 'zorderz' ),
			'Yes, lock it' => __( 'Yes, lock it', 'zorderz' ),
			'Nothing was locked.' => __( 'Nothing was locked.', 'zorderz' ),
			'Cancel' => __( 'Cancel', 'zorderz' ),
			'Months so far' => __( 'Months so far', 'zorderz' ),
			'Loading…' => __( 'Loading…', 'zorderz' ),
			'Nothing was worked out for this person yet.' => __( 'Nothing was worked out for this person yet.', 'zorderz' ),
			'Not locked' => __( 'Not locked', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s locked, invoices: %2$s; not locked: %3$s' => __( '%1$s locked, invoices: %2$s; not locked: %3$s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s locked, invoices: %2$s' => __( '%1$s locked, invoices: %2$s', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'%1$s to %2$s' => __( '%1$s to %2$s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'In nobody’s figure: %s' => __( 'In nobody’s figure: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'To look at: %s' => __( 'To look at: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Waiting to be paid: %s' => __( 'Waiting to be paid: %s', 'zorderz' ),
			'Show prices' => __( 'Show prices', 'zorderz' ),
			'Kind' => __( 'Kind', 'zorderz' ),
			'Pieces' => __( 'Pieces', 'zorderz' ),
			'Pay' => __( 'Pay', 'zorderz' ),
			'Estimate' => __( 'Estimate', 'zorderz' ),
			'not set' => __( 'not set', 'zorderz' ),
			'Total' => __( 'Total', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'No rate is set for: %s. This sum is not whole until there is one.' => __( 'No rate is set for: %s. This sum is not whole until there is one.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Not counted yet, for a person to look at: %s' => __( 'Not counted yet, for a person to look at: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Jobs: %s' => __( 'Jobs: %s', 'zorderz' ),
			'No job of these days counts a piece.' => __( 'No job of these days counts a piece.', 'zorderz' ),
			'nothing' => __( 'nothing', 'zorderz' ),
			'The second count could not be made this time. The sheet stands as it is.' => __( 'The second count could not be made this time. The sheet stands as it is.', 'zorderz' ),
			'Counted again with care (to compare; the sum above does not go by it)' => __( 'Counted again with care (to compare; the sum above does not go by it)', 'zorderz' ),
			'Counted above' => __( 'Counted above', 'zorderz' ),
			'With care' => __( 'With care', 'zorderz' ),
			'Difference' => __( 'Difference', 'zorderz' ),
			'At today’s rates' => __( 'At today’s rates', 'zorderz' ),
			'The same invoices, read once more by their prices and the facts of each item. The sum above stays on its own count until a month is named under Settings, Commission, Goods on invoices.' => __( 'The same invoices, read once more by their prices and the facts of each item. The sum above stays on its own count until a month is named under Settings, Commission, Goods on invoices.', 'zorderz' ),
			'There are many jobs here. Choose a shorter time to see each one that was counted differently.' => __( 'There are many jobs here. Choose a shorter time to see each one that was counted differently.', 'zorderz' ),
			'The two counts agree on every job.' => __( 'The two counts agree on every job.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Jobs counted differently: %s' => __( 'Jobs counted differently: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Counted above: %s' => __( 'Counted above: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'With care: %s' => __( 'With care: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'In money: %s' => __( 'In money: %s', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Lines to read by eye: %s' => __( 'Lines to read by eye: %s', 'zorderz' ),
			'The answer below is not for these choices. Calculate again.' => __( 'The answer below is not for these choices. Calculate again.', 'zorderz' ),
			'Counting pieces…' => __( 'Counting pieces…', 'zorderz' ),
			'Reading the invoices…' => __( 'Reading the invoices…', 'zorderz' ),
			'Choose both days first.' => __( 'Choose both days first.', 'zorderz' ),
			'Choose a person first.' => __( 'Choose a person first.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Nobody: the code %s is not known' => __( 'Nobody: the code %s is not known', 'zorderz' ),
			'Nobody' => __( 'Nobody', 'zorderz' ),
			'Item' => __( 'Item', 'zorderz' ),
			'Invoice by invoice' => __( 'Invoice by invoice', 'zorderz' ),
			'Invoice' => __( 'Invoice', 'zorderz' ),
			'Date' => __( 'Date', 'zorderz' ),
			'Customer' => __( 'Customer', 'zorderz' ),
			'Sold by' => __( 'Sold by', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'What is on invoice %s' => __( 'What is on invoice %s', 'zorderz' ),
			'Dated' => __( 'Dated', 'zorderz' ),
			'Show every invoice' => __( 'Show every invoice', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'These are the first %s.' => __( 'These are the first %s.', 'zorderz' ),
			/* translators: the words %s stands for are put in by the page */
			'Lines that count no piece: %s' => __( 'Lines that count no piece: %s', 'zorderz' ),
			'No invoice was paid on these days.' => __( 'No invoice was paid on these days.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Billed before tax. Invoices: %1$s, pieces: %2$s.' => __( 'Billed before tax. Invoices: %1$s, pieces: %2$s.', 'zorderz' ),
			/* translators: what %1$s, %2$s and so on stand for is put in by the page */
			'Nobody is named as the salesperson of %1$s of them, %2$s in all.' => __( 'Nobody is named as the salesperson of %1$s of them, %2$s in all.', 'zorderz' ),
			'Show only these' => __( 'Show only these', 'zorderz' ),
			'How to read it' => __( 'How to read it', 'zorderz' ),
			'By kind' => __( 'By kind', 'zorderz' ),
			'By brand' => __( 'By brand', 'zorderz' ),
			'Pieces or money' => __( 'Pieces or money', 'zorderz' ),
			'Money' => __( 'Money', 'zorderz' ),
			'Save as CSV' => __( 'Save as CSV', 'zorderz' ),
		);
	}
}
