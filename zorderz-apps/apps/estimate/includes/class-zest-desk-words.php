<?php
/**
 * ZEST_Desk_Words - the sentences the Document desk's email, customer page, PDF and answers share, in one place.
 *
 * say( 'KEY' ) answers the translated sentence. %s and %d in it are filled in by the code that asks (a number, a phone, an
 * amount, a date). A sentence that names the company phone has a second form, KEY_NO, for a business without one: phone().
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Desk_Words {

	/** The sentence for this key, translated; '' for a key there is none of. */
	public static function say( string $key ): string {
		switch ( $key ) {

			/* ---- the invoice's email ---- */
			case 'EMAIL_BUTTON':
				return __( 'View your invoice', 'zorderz' );
			case 'EMAIL_LINK':
				return __( 'View your invoice:', 'zorderz' );
			case 'EMAIL_UNSURE':
				/* translators: %s: the company phone */
				return __( 'For your current balance, call us at %s.', 'zorderz' );
			case 'EMAIL_UNSURE_NO':
				return __( 'For your current balance, reply to this email.', 'zorderz' );

			/* ---- the customer's page and the PDF ---- */
			case 'PAID_LIST':
				return __( 'Payments received', 'zorderz' );
			case 'PAID_BEFORE':
				return __( 'Earlier payments', 'zorderz' );
			case 'PAID_OTHER':
				return __( 'Other payments', 'zorderz' );
			case 'BALANCE':
				/* translators: %s: an amount of money */
				return __( 'Balance due: %s', 'zorderz' );
			case 'PAID_FULL':
				return __( 'Paid in full. Thank you!', 'zorderz' );
			case 'UNSURE':
				/* translators: %s: the company phone */
				return __( 'For your current balance, call us at %s.', 'zorderz' );
			case 'UNSURE_NO':
				return __( 'For your current balance, reply to the email this came in.', 'zorderz' );
			case 'PAY_HEAD':
				return __( 'How to pay', 'zorderz' );
			case 'PAY_NOTE':
				/* translators: %s: the invoice's number */
				return __( 'Please put %s on your payment.', 'zorderz' );
			case 'DOWNLOAD':
				return __( 'Download PDF', 'zorderz' );
			case 'FILE':
				return self::file_pattern();
			case 'APPROVED_ON':
				/* translators: %s: a date */
				return __( 'Approved on %s', 'zorderz' );
			case 'NO_PDF':
				return __( 'A PDF can\'t be made of this one. Use your browser\'s Print to keep a copy.', 'zorderz' );
			case 'HELD':
				/* translators: %s: the company phone */
				return __( 'This invoice is being updated. Call us at %s.', 'zorderz' );
			case 'HELD_NO':
				return __( 'This invoice is being updated. Reply to the email it came in.', 'zorderz' );
			case 'CHANGED_ESTIMATE':
				return __( 'This estimate was changed since you opened it. Here is the latest version.', 'zorderz' );
			case 'CHANGED_INVOICE':
				return __( 'This invoice was changed since you opened it. Here is the latest version.', 'zorderz' );
			case 'CANNOT_SHOW_ESTIMATE':
				return __( 'This estimate cannot be shown right now.', 'zorderz' );
			case 'CANNOT_SHOW_INVOICE':
				return __( 'This invoice cannot be shown right now.', 'zorderz' );
			case 'PDF_LATER':
				return __( 'Your PDF could not be made just now.', 'zorderz' );
			case 'EXPIRED_TITLE':
				return __( 'This link has expired', 'zorderz' );
			case 'EXPIRED':
				/* translators: 1: a number of days, 2: the company phone */
				return __( 'This link has expired. Links work for %1$d days after the email they came in. Reply to that email or call us at %2$s, and we\'ll send you a new one.', 'zorderz' );
			case 'EXPIRED_NO':
				/* translators: %d: a number of days */
				return __( 'This link has expired. Links work for %d days after the email they came in. Reply to that email, and we\'ll send you a new one.', 'zorderz' );

			/* ---- the desk's own answers: the customer's link and the PDF ---- */
			case 'OFF_NOT_YOURS':
				return __( 'Only its maker or an administrator can turn off the customer\'s link.', 'zorderz' );
			case 'OFF_BUSY':
				return __( 'This is being emailed right now. Try again in a few minutes.', 'zorderz' );
			case 'OFF_CHANGED':
				return __( 'The customer\'s link changed since you opened this. Open it again to see the new one.', 'zorderz' );
			case 'PDF_AS_EMAIL':   // Email's own refusal follows it
				return __( 'No PDF was made, for the reason Email gives: ', 'zorderz' );
			case 'PDF_VOID':
				return __( 'This document was voided, so no PDF is made of it.', 'zorderz' );
			case 'PDF_LETTERS':
				/* translators: %s: a character or word */
				return __( 'A PDF can\'t be made of this one: our PDF can\'t print "%s". Use Print instead.', 'zorderz' );
			case 'PDF_LONG':
				return __( 'A PDF can\'t be made of this one: it is over 20 pages. Use Print instead.', 'zorderz' );
			case 'PDF_TALL':   // the names and addresses are too long for its first page
				return __( 'A PDF can\'t be made of this one. Use Print instead.', 'zorderz' );
			case 'PDF_FAILED':
				return __( 'The PDF could not be made just now. Try again; if it fails again, tell an administrator.', 'zorderz' );
			case 'PAY_TOO_LONG':
				/* translators: 1: the most characters of a label, 2: the most characters of its text, 3: the most rows */
				return __( 'That is too long. A label has at most %1$d characters, its text at most %2$d, and the list at most %3$d rows.', 'zorderz' );
			case 'PAY_LETTERS':
				/* translators: %s: a character or word */
				return __( 'Our PDF can\'t print "%s", so it was not saved. Type it another way.', 'zorderz' );

			/* ---- the desk's own answers: saving ---- */
			case 'FOR_REQUIRED':
				return __( 'Choose who this is for.', 'zorderz' );
			case 'FOR_SEEN_CHANGED':
				return __( 'Who this is for was changed by someone else. It has been read again.', 'zorderz' );
			case 'REF_INVALID':
				/* translators: 1: what the business calls a postal code ("ZIP"), 2: an example of a reference */
				return __( 'That reference looks like one of the desk\'s own numbers. Type the %1$s and the product, e.g. %2$s.', 'zorderz' );
			case 'DUE_NOT_INVOICE':
				return __( 'Only an invoice has a due date.', 'zorderz' );
			case 'DUE_INVALID':
				return __( 'The due date must be on or after the invoice date, and within a year.', 'zorderz' );
			case 'FIX_INVOICE':
				return __( 'The app does not change an invoice\'s words: its notes can be a record of what was paid. Change them by hand.', 'zorderz' );
			case 'TAX_PRICED':
				/* translators: 1: a line's number, 2: the line's words, 3: the app's own closing line */
				return __( 'Line %1$d, "%2$s", reads like the app\'s own "%3$s" line but has a price. The app adds that line itself at no charge. Rename the line or take its price off, then save again.', 'zorderz' );
			case 'TAX_PRICED_WORDS':
				/* translators: 1: the line's words, 2: the app's own closing line */
				return __( 'The line "%1$s" reads like the app\'s own "%2$s" line but has a price. The app adds that line itself at no charge. Rename the line or take its price off, then save again.', 'zorderz' );

			/* ---- the desk's own answers: sending ---- */
			case 'PLACEHOLDER_LEFT':
				/* translators: 1: a line's number, 2: the words to fill in */
				return __( 'Line %1$d still has "%2$s" from the price list to fill in, so it was not sent. Edit it and put in the real words, then send it again.', 'zorderz' );
			case 'PLACEHOLDER_UNREAD':
				/* translators: 1: a line's number, 2: the words in square brackets */
				return __( 'Line %1$d has "%2$s" in square brackets, and the price list can\'t be read just now to check whether that is a fill-in, so it was not sent. Put in the real words or take the brackets out, then send it again.', 'zorderz' );
			case 'CODES_UNREAD':
				return __( 'This could not be checked for gate and lockbox codes just now, so nothing was sent. Try again in a moment.', 'zorderz' );

			/* ---- the desk's own answers: a document that began in the billing system ---- */
			case 'OLD_NO_VOID':
				/* translators: %s: the billing system's name */
				return __( 'This document belongs to %s. It was only sent again from the desk, so it can\'t be voided here.', 'zorderz' );
			case 'OLD_NEED_EMAIL':
				return __( 'Type the customer\'s email address to send it to.', 'zorderz' );
			case 'OLD_BAD_EMAIL':
				return __( 'That email address does not look right. Check it and try again.', 'zorderz' );

			/* ---- the desk's own answers: the administrators' panel ---- */
			case 'NOT_WAITING':
				return __( 'It is not waiting to be sent, so its salesperson cannot be changed here.', 'zorderz' );
			case 'NOT_CHECKED':
				return __( 'It could not be checked just now, so nothing was changed. Try again.', 'zorderz' );
			case 'MAY_BE_SENT':
				/* translators: %s: the billing system's name */
				return __( 'It may already be in %s, so its salesperson cannot be changed here.', 'zorderz' );
		}
		return '';
	}

	/** A sentence that names the company phone, or its second form when there is none. */
	public static function phone( string $with, string $without, string $phone ): string {
		return '' !== $phone ? sprintf( $with, $phone ) : $without;
	}

	/** A PDF's file name: the business's own name in plain letters, then Invoice or Estimate (%s) and the number (%s). */
	private static function file_pattern(): string {
		$name = class_exists( 'ZEST_Desk' ) ? ZEST_Desk::business_name() : '';
		$name = function_exists( 'remove_accents' ) ? remove_accents( $name ) : $name;
		$name = substr( trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $name ), '-' ), 0, 60 );
		return ( '' !== $name ? rtrim( $name, '-' ) . '-' : '' ) . '%s-%s.pdf';
	}
}
