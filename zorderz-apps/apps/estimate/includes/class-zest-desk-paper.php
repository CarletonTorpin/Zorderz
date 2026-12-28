<?php
/**
 * ZEST_Desk_Paper - the paper Estimates writes, for the Document desk's own estimates and invoices.
 *
 * One shared core for everything that writes or checks a desk document (the save, the email, the customer's page, the
 * PDF, the hand-over to a billing system), so no two of them can write or refuse a different paper. Every rule is one
 * Estimates already has, called here on the desk's own line shape { name, description, qty, rate_cents }:
 *
 *   the closing line   the $0 lines the business ends its estimates with (document conventions `estimate.trailing`, which
 *                      `document-conventions.yml estimate.closing_line` writes): last, once, a $0 variant replaced. A
 *                      line that reads like one but carries a price is a person's own: never dropped, never changed
 *                      (priced_tax_line(); the desk's save refuses it with words). No closing line set: nothing is added
 *                      and nothing is refused.
 *   the warranty line  ZEST_Warranty_Note::add(). The email prints it without its web address (email_notes()): an email
 *                      from the desk carries one link, the customer's own page.
 *   the deposit        ZEST_Deposit_Rule on the document in billing shape (fb_doc()), against the limit of the job's place
 *                      (ZEST_Deposit_Limit): findings(), refusal(), message_findings() for the words typed above it.
 *   the schedule       ZEST_Terms_Note's payment schedule in the notes and its Terms, only when three switches want it: the
 *                      desk's (SCHEDULE, off by default), Estimates' (zest_payment_notes_mode) and the agreements app's.
 *                      The desk's switch can only narrow the other two.
 *   fill-ins           a price list's "[Color]" left in a line (placeholder()).
 *
 * Reads settings; never writes, asks nobody over the network, keeps no customer's words and logs nothing.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Desk_Paper {

	/** The desk's own switch for the payment schedule: off (default) | test (test customers only) | on. */
	const SCHEDULE = 'zest_desk_schedule';

	/* ================================================================ the closing line */

	/** The $0 lines this business ends a document with: [ { text, sub, qty, always, variants[] } ], in order. */
	private static function closing(): array {
		$specs = class_exists( 'ZDZ_Doc_Conventions' ) ? (array) ZDZ_Doc_Conventions::get( 'estimate.trailing', array() ) : array();
		$out   = array();
		foreach ( $specs as $s ) {
			$text = is_array( $s ) && is_scalar( $s['text'] ?? null ) ? trim( (string) $s['text'] ) : '';
			if ( '' === $text || 0.0 !== (float) ( $s['price'] ?? 0 ) ) {
				continue;   // a closing line with a price would change what a person typed: the desk adds $0 lines only
			}
			$out[] = array(
				'text'     => $text,
				'sub'      => is_scalar( $s['sub_description'] ?? null ) ? (string) $s['sub_description'] : '',
				'qty'      => (string) max( 1, (int) ( $s['quantity'] ?? 1 ) ),
				'always'   => 'has_priced_line' !== (string) ( $s['only_if'] ?? 'always' ),
				'variants' => array_values( array_filter( array_map( 'strval', (array) ( $s['normalize_variants'] ?? array() ) ), 'strlen' ) ),
			);
		}
		return $out;
	}

	/** Does this name read as that closing line, or as one of its variants (the document conventions' own test)? */
	private static function reads_as( string $name, array $spec ): bool {
		$n = trim( $name );
		if ( '' === $n ) {
			return false;
		}
		if ( 0 === strcasecmp( $n, $spec['text'] ) ) {
			return true;
		}
		foreach ( $spec['variants'] as $rx ) {
			if ( 1 === @preg_match( '/' . str_replace( '/', '\/', $rx ) . '/i', $n ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern a business wrote wrongly matches nothing instead of warning on a customer's page
				return true;
			}
		}
		return false;
	}

	/** The first closing line's words, or '' when this business prints none. */
	public static function tax_line_name(): string {
		return (string) ( self::closing()[0]['text'] ?? '' );
	}

	/** Is this line a closing line, by its name (whatever its price)? */
	public static function is_tax_line( array $l ): bool {
		$name = is_scalar( $l['name'] ?? null ) ? (string) $l['name'] : '';
		foreach ( self::closing() as $spec ) {
			if ( self::reads_as( $name, $spec ) ) {
				return true;
			}
		}
		return false;
	}

	/** The index of the first line that reads like a closing line but carries a price, else -1: a person's own line. */
	public static function priced_tax_line( array $lines ): int {
		$i = 0;
		foreach ( $lines as $l ) {
			if ( is_array( $l ) && 0 !== (int) ( $l['rate_cents'] ?? 0 ) && self::is_tax_line( $l ) ) {
				return $i;
			}
			$i++;
		}
		return -1;
	}

	/**
	 * The lines with the closing line last, once, as Estimates writes it: its $0 variants are replaced, a line that asks
	 * for a priced line beside it is left out of a $0-only document. The total never changes: when a priced line reads like
	 * the closing one, the lines come back exactly as they were.
	 */
	public static function tax_line( array $lines ): array {
		$closing = self::closing();
		if ( ! $closing || self::priced_tax_line( $lines ) >= 0 ) {
			return $lines;
		}
		$priced = false;
		foreach ( $lines as $l ) {
			$priced = $priced || ( is_array( $l ) && (int) ( $l['rate_cents'] ?? 0 ) > 0 );
		}
		foreach ( $closing as $spec ) {
			if ( ! $priced && ! $spec['always'] ) {
				continue;
			}
			$kept = array();
			foreach ( $lines as $l ) {
				if ( ! is_array( $l ) || ! self::reads_as( is_scalar( $l['name'] ?? null ) ? (string) $l['name'] : '', $spec ) ) {
					$kept[] = $l;
				}
			}
			$kept[] = array( 'name' => $spec['text'], 'description' => $spec['sub'], 'qty' => $spec['qty'], 'rate_cents' => 0 );
			$lines  = $kept;
		}
		return $lines;
	}

	/* ================================================================ the warranty line */

	/** The notes with each product family's warranty line (ZEST_Warranty_Note), once. */
	public static function warranty( string $notes, array $lines ): string {
		if ( ! class_exists( 'ZEST_Warranty_Note' ) ) {
			return $notes;
		}
		$ls = array();
		foreach ( $lines as $l ) {
			if ( is_array( $l ) ) {
				$ls[] = array( 'name' => (string) ( $l['name'] ?? '' ), 'description' => (string) ( $l['description'] ?? '' ) );
			}
		}
		return ZEST_Warranty_Note::add( $notes, $ls );
	}

	/**
	 * How each family's warranty line is found in some notes, one pattern a family, the longest address first (one family's
	 * page may be the start of another's). The line STARTS with the app's words (spaces and case aside), then a join (" - ",
	 * an en or em dash, ": " or spaces; no-break spaces counted), then the address, with or without its scheme, "www." or a
	 * closing "/", and not going on to another page. Groups: 1 the words before, 2 the app's words after it, 3 what a person
	 * typed on. Bytes, not /u: notes that are not valid UTF-8 are read too.
	 */
	private static function warranty_patterns(): array {
		if ( ! class_exists( 'ZEST_Warranty_Note' ) || ! class_exists( 'ZEST_Price_Book_Lines' ) ) {
			return array();
		}
		$ws  = '(?:[ \t]|\xC2\xA0)';
		$sp  = '(?:\s|\xC2\xA0)';
		$out = array();
		foreach ( ZEST_Price_Book_Lines::families() as $f ) { // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- ZEST_Price_Book_Lines::families() is a method of this app, not the removed fam extension
			$line = ZEST_Warranty_Note::line_for( $f );
			$url  = ZEST_Warranty_Note::url_for( $f );
			$at   = '' !== $url ? strpos( $line, $url ) : false;
			if ( false === $at ) {
				continue;
			}
			$lead = (string) preg_replace( '/(?:\s|\xC2\xA0|:|-|\xE2\x80\x93|\xE2\x80\x94)+$/', '', substr( $line, 0, $at ) );
			$tail = rtrim( substr( $line, $at + strlen( $url ) ) );
			$page = (string) preg_replace( '#^https://(?:www\.)?#i', '', rtrim( $url, '/' ) );
			$join = '' === $lead ? $ws . '*' : '(?:' . $ws . '*:' . $ws . '*|' . $ws . '+(?:(?:-|\xE2\x80\x93|\xE2\x80\x94)' . $ws . '*)?)';
			// a line that opens with the address is the app's own only with the app's words after it
			$after = '' === $tail ? '()' : '(' . preg_quote( $tail, '/' ) . ')' . ( '' === $lead ? '' : '?' );
			$out[ $page . ' ' . $f ] = '/^(' . $sp . '*' . preg_quote( $lead, '/' ) . ')' . $join . '(?:[a-z][a-z0-9+.\-]*:\/\/)?(?:[a-z0-9\-]+\.)*' . preg_quote( $page, '/' )
				. '(?!\/?[\-_%]+[a-z0-9]|\/[a-z0-9])\/?' . $after . '[.,;:!?]*(.*)$/is';
		}
		uksort( $out, static function ( $a, $b ) {
			return strlen( (string) strtok( $b, ' ' ) ) <=> strlen( (string) strtok( $a, ' ' ) );
		} );
		return array_values( $out );
	}

	/**
	 * The notes as the desk's E-MAIL prints them: the app's own warranty line without its web address (the desk's copy, the
	 * customer's page, the PDF and the billing system keep it whole). What a person typed on after that line's address goes
	 * on the next line, as typed. An address a person typed among their own words is theirs, and prints as it is.
	 */
	public static function email_notes( string $notes ): string {
		$patterns = '' === $notes ? array() : self::warranty_patterns();
		if ( ! $patterns ) {
			return $notes;
		}
		$end  = static function ( string $t ): string {
			return (string) preg_replace( '/(?:\s|\xC2\xA0)+$/', '', $t );
		};
		$rows = array();
		foreach ( explode( "\n", $notes ) as $row ) {
			foreach ( $patterns as $p ) {
				if ( 1 !== preg_match( $p, $row, $m ) ) {
					continue;
				}
				$app  = $end( (string) preg_replace( '/[ \t]*[(\[][^)\]]*$/', '', $m[1] ) );   // "(see <address>)" goes with its bracket
				$more = $end( ltrim( $m[2], " \t)].,;:!?" ) );
				$app .= '' === $more ? '' : ( '' === trim( $app ) ? '' : ' ' ) . $more;
				$own  = (string) preg_replace( '/^(?:\s|\xC2\xA0)+/', '', $m[3] );
				$row  = '' === $end( $own ) ? $app : ( '' === trim( $app ) ? $own : $app . "\n" . $own );
				break;
			}
			$rows[] = $row;
		}
		return implode( "\n", $rows );
	}

	/* ================================================================ the billing shape */

	/** Whole minor units as the billing shape writes them: 95000 -> "950.00". */
	private static function money( int $cents ): string {
		if ( class_exists( 'ZEST_Docs_Gate' ) ) {
			return ZEST_Docs_Gate::money( $cents );
		}
		$c = abs( $cents );
		return ( $cents < 0 ? '-' : '' ) . intdiv( $c, 100 ) . '.' . str_pad( (string) ( $c % 100 ), 2, '0', STR_PAD_LEFT );
	}

	private static function currency(): string {
		$c = class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) ) : 'USD';
		return 1 === preg_match( '/^[A-Z]{3}\z/', $c ) ? $c : 'USD';
	}

	/** A full name as Estimates splits it: the first word, and the rest. */
	private static function split_name( string $name ): array {
		$parts = '' === trim( $name ) ? array() : (array) preg_split( '/\s+/u', trim( $name ) );
		$cut   = static function ( $v, int $n ): string {
			return function_exists( 'mb_substr' ) ? (string) mb_substr( (string) $v, 0, $n ) : substr( (string) $v, 0, $n );
		};
		return array( $cut( $parts[0] ?? '', 100 ), $cut( implode( ' ', array_slice( $parts, 1 ) ), 200 ) );
	}

	/**
	 * A desk document as a billing document, for the deposit rule and the payment schedule: its number, notes, terms,
	 * lines, names, and the state of each address on it (province; s_province when it ships elsewhere). No total: a schedule
	 * is worked out from the lines. A document that began in the billing system is read as the desk draws it.
	 */
	public static function fb_doc( string $kind, string $number, array $body, string $estimateid = '' ): array {
		if ( class_exists( 'ZEST_Desk_Old' ) && is_callable( array( 'ZEST_Desk_Old', 'view_body' ) ) ) {
			$body = (array) ZEST_Desk_Old::view_body( $body );
		}
		$text  = static function ( $v ): string {
			return is_scalar( $v ) ? (string) $v : '';
		};
		$c     = is_array( $body['customer'] ?? null ) ? $body['customer'] : array();
		$first = $text( $c['first'] ?? null );
		$last  = $text( $c['last'] ?? null );
		if ( '' === trim( $first ) && '' === trim( $last ) ) {
			list( $first, $last ) = self::split_name( $text( $c['name'] ?? null ) );
		}
		$code  = self::currency();
		$lines = array();
		foreach ( (array) ( $body['lines'] ?? array() ) as $l ) {
			if ( is_array( $l ) ) {
				$lines[] = array(
					'name'        => $text( $l['name'] ?? null ),
					'description' => $text( $l['description'] ?? null ),
					'qty'         => $text( $l['qty'] ?? '1' ),
					'unit_cost'   => array( 'amount' => self::money( (int) ( $l['rate_cents'] ?? 0 ) ), 'code' => $code ),
				) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::wire( $l ) + array_diff_key( ZEST_Tax::marks( $l ), array( 'tax' => 1 ) ) : array() );
			}
		}
		$doc = array(
			( 'invoice' === $kind ? 'invoice_number' : 'estimate_number' ) => $number,
			'notes'        => $text( $body['notes'] ?? null ),
			'terms'        => $text( $body['terms'] ?? null ),
			'lines'        => $lines,
			'fname'        => $first,
			'lname'        => $last,
			'organization' => $text( $c['company'] ?? null ),
			'province'     => $text( $c['state'] ?? null ),
		);
		if ( '' !== trim( $text( $c['ship_street'] ?? null ) ) ) {
			$doc['s_province'] = $text( $c['ship_state'] ?? null );
		}
		if ( '' !== $estimateid ) {
			$doc['estimateid'] = $estimateid;
		}
		if ( class_exists( 'ZEST_Tax' ) && array_filter( (array) ( $body['lines'] ?? array() ), array( 'ZEST_Tax', 'marks' ) ) ) {
			$doc['tax_marked'] = true;   // its tax is this app's own, with a list of taxes today or without
		}
		return $doc;
	}

	/* ================================================================ the deposit */

	/**
	 * From here on, read against the limit of the job on this document: the state it is done in (the shipping address when
	 * there is one, else the customer's), and the customer's own too when it is another, the stricter of the two. A job
	 * whose state cannot be read gets the strictest limit that could apply (ZEST_Deposit_Limit::for_region( '' )).
	 */
	private static function use_limit( array $doc ): void {
		$state = static function ( $v ): string {
			$s = strtoupper( trim( is_scalar( $v ) ? (string) $v : '' ) );
			return 1 === preg_match( '/^[A-Z]{2}\z/', $s ) ? $s : '';
		};
		$own    = $state( $doc['province'] ?? '' );
		$states = array( array_key_exists( 's_province', $doc ) ? $state( $doc['s_province'] ) : $own );
		if ( '' !== $own && $own !== $states[0] ) {
			$states[] = $own;
		}
		if ( 1 === count( $states ) ) {
			ZEST_Deposit_Limit::set( ZEST_Deposit_Limit::for_region( $states[0] ) );
			return;
		}
		ZEST_Deposit_Limit::set( ZEST_Deposit_Limit::fold( array_merge( ZEST_Deposit_Limit::law_rules( $states[0] ), ZEST_Deposit_Limit::law_rules( $states[1] ) ), ZEST_Deposit_Limit::house() ) );
	}

	/**
	 * The document as the deposit rule measures it. An invoice made from an estimate whose price is known ($job_pretax) is
	 * measured on that price: the rule asks only whether the invoice HAS an estimate, so one with no billing id stands for it.
	 */
	private static function measured( string $kind, string $number, array $body, int $job_pretax, string $estimateid ): array {
		$doc = self::fb_doc( $kind, $number, $body, $estimateid );
		if ( 'invoice' === $kind && $job_pretax > 0 && ! ( ctype_digit( $estimateid ) && '' !== ltrim( $estimateid, '0' ) ) ) {
			$doc['estimateid'] = '1';
		}
		return $doc;
	}

	/** "$630", or '' when the job's price, or any limit, is not known. */
	private static function limit_words( int $base ): string {
		return $base > 0 && ZEST_Deposit_Limit::active() ? ZEST_Deposit_Rule::money( ZEST_Deposit_Rule::cap_cents( $base ) ) : '';
	}

	/** Gate and lockbox codes cut from the words a finding quotes. */
	private static function cut_words( array $found ): array {
		foreach ( $found as $i => $f ) {
			if ( is_array( $f ) && is_string( $f['words'] ?? null ) ) {
				$found[ $i ]['words'] = self::cut( $f['words'] );
			}
		}
		return $found;
	}

	private static function cut( string $s ): string {
		return class_exists( 'ZEST_Sealed' ) && method_exists( 'ZEST_Sealed', 'cut' ) ? (string) ZEST_Sealed::cut( $s ) : $s;
	}

	/**
	 * Every deposit the document asks over the limit: { findings: all of them (where, words, why, sure, fixable), blocking:
	 * the sure ones, limit: '$630' or '' }. $job_pretax: for an invoice, the pre-tax price of the estimate it was made from
	 * (0 = not known: only what is over at any price); $estimateid: that estimate's id in the billing system, if any. The
	 * app's own payment schedule, exactly as it should read, is not an ask.
	 */
	public static function findings( string $kind, string $number, array $body, int $job_pretax = 0, string $estimateid = '' ): array {
		if ( ! class_exists( 'ZEST_Deposit_Rule' ) ) {
			return array( 'findings' => array(), 'blocking' => array(), 'limit' => '' );
		}
		$doc = self::measured( 'invoice' === $kind ? 'invoice' : 'estimate', $number, $body, $job_pretax, $estimateid );
		self::use_limit( $doc );
		$found = self::cut_words( ZEST_Deposit_Rule::doc_findings( $doc, $job_pretax ) );
		return array(
			'findings' => $found,
			'blocking' => ZEST_Deposit_Rule::blocking( $found ),
			'limit'    => self::limit_words( ZEST_Deposit_Rule::base( $doc, $job_pretax ) ),
		);
	}

	/**
	 * The words typed above the document in its email, read by the same rule on the same price: findings (where "Message",
	 * never fixable), blocking, limit. No words: nothing.
	 */
	public static function message_findings( string $message, string $kind, string $number, array $body, int $job_pretax = 0, string $estimateid = '' ): array {
		if ( '' === trim( $message ) || ! class_exists( 'ZEST_Deposit_Rule' ) ) {
			return array( 'findings' => array(), 'blocking' => array(), 'limit' => '' );
		}
		$doc = self::measured( 'invoice' === $kind ? 'invoice' : 'estimate', $number, $body, $job_pretax, $estimateid );
		self::use_limit( $doc );
		$base  = ZEST_Deposit_Rule::base( $doc, $job_pretax );
		$found = array();
		foreach ( ZEST_Deposit_Rule::find( $message, $base ) as $f ) {
			$found[] = array( 'where' => __( 'Message', 'zorderz' ), 'words' => (string) ( $f['clause'] ?? '' ), 'why' => (string) ( $f['why'] ?? '' ), 'sure' => ! empty( $f['sure'] ), 'fixable' => false );
		}
		$found = self::cut_words( $found );
		return array( 'findings' => $found, 'blocking' => ZEST_Deposit_Rule::blocking( $found ), 'limit' => self::limit_words( $base ) );
	}

	/** An estimate's pre-tax price as the deposit rule measures it: the job of an invoice made from it. 0 for anything else. */
	public static function job_pretax( string $kind, array $body ): int {
		if ( 'estimate' !== $kind || ! class_exists( 'ZEST_Deposit_Rule' ) ) {
			return 0;
		}
		return max( 0, (int) ZEST_Deposit_Rule::base( self::fb_doc( 'estimate', '', $body ) ) );
	}

	/**
	 * Why a document that surely asks over the limit was not sent: the deposit rule's own words, and what this person can do
	 * about it here. $as:
	 *   ''          a desk document they may edit (Fix where it can be fixed, else by hand); 'hand' by hand either way
	 *   'old'       a document that began in the billing system: its words are not the desk's to change
	 *   'message'   the ask is in the email's own message
	 *   'approved' | 'locked' | 'others'   a desk document this person cannot change here (state_end()); $maker its maker
	 */
	public static function refusal( array $blocking, string $kind, string $number, string $as = '', string $maker = '' ): string {
		$fixable = (bool) array_filter( $blocking, static function ( $f ) {
			return is_array( $f ) && ! empty( $f['fixable'] );
		} );
		if ( 'old' === $as ) {
			$end = __( 'It can\'t be sent again as it is, and its wording can\'t be changed on the desk. Change it in Estimates.', 'zorderz' );
		} elseif ( 'message' === $as ) {
			$end = __( 'Change the deposit wording in your message, then send it again.', 'zorderz' );
		} else {
			$end = self::state_end( $as, $maker );
			if ( '' === $end ) {
				$end = $fixable && 'hand' !== $as
					? __( 'Edit it and press "Fix the deposit wording", then send it again.', 'zorderz' )
					: __( 'Edit it and change the deposit wording, then send it again.', 'zorderz' );
			}
		}
		return self::cut( ZEST_Deposit_Rule::refusal_text( $blocking, 'invoice' === $kind ? 'invoice' : 'estimate', $number, 'sent', $end ) );
	}

	/**
	 * What can be done with a document this person cannot change on the desk, '' for any other: 'approved' (its customer
	 * approved it), 'locked' (the billing system has it, or may), 'others' (someone else made it; $maker their name).
	 */
	public static function state_end( string $as, string $maker = '' ): string {
		if ( 'others' === $as ) {
			$maker = trim( (string) preg_replace( '/\s+/u', ' ', $maker ) );
			if ( '' === $maker ) {
				return __( 'Ask an administrator or the office to change it, then send it again.', 'zorderz' );
			}
			/* translators: %s: the name of the person who made the document */
			return sprintf( __( 'Ask %s, who made it, or an administrator or the office, to change it, then send it again.', 'zorderz' ), $maker );
		}
		if ( ! in_array( $as, array( 'approved', 'locked' ), true ) ) {
			return '';
		}
		$said    = 'approved' === $as
			? __( 'The customer approved it, so it can\'t be changed here, and it can\'t be emailed as it is.', 'zorderz' )
			: __( 'It can no longer be changed here, so it can\'t be emailed as it is.', 'zorderz' );
		$billing = class_exists( 'ZEST_Desk' ) && is_callable( array( 'ZEST_Desk', 'billing_connected' ) ) && ZEST_Desk::billing_connected();
		return $said . ' ' . ( $billing
			? __( 'Once the billing system has it, its wording can be changed in Estimates.', 'zorderz' )
			: __( 'Make a new one with the wording changed.', 'zorderz' ) );
	}

	/**
	 * A refusal's first sentence (every one ends "... so it was not sent."), with $end in place of what it told the person to
	 * do; as it was when it has no such sentence, or no $end.
	 */
	public static function with_end( string $t, string $end ): string {
		foreach ( '' === $end ? array() : array( __( 'so it was not sent.', 'zorderz' ), 'so it was not sent.' ) as $mark ) {
			$at = '' !== $mark ? strpos( $t, $mark ) : false;
			if ( false !== $at ) {
				return self::cut( substr( $t, 0, $at + strlen( $mark ) ) . ' ' . $end );
			}
		}
		return $t;
	}

	/* ================================================================ a price list's fill-ins */

	/** The "[Color]" words in a text: square brackets, a letter first, at most 40 characters. */
	private static function bracketed( string $t ): array {
		if ( false === strpos( $t, '[' ) ) {
			return array();
		}
		if ( false === preg_match_all( '/\[\p{L}[^\[\]\r\n]{0,39}\]/u', $t, $m ) ) {
			preg_match_all( '/\[[A-Za-z][^\[\]\r\n]{0,39}\]/', $t, $m );   // not valid UTF-8: read as bytes
		}
		return (array) ( $m[0] ?? array() );
	}

	/** A fill-in compared as words: lower case, runs of spaces as one. */
	public static function fill_in_key( string $w ): string {
		$w = (string) preg_replace( '/\s+/', ' ', trim( $w ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $w, 'UTF-8' ) : strtolower( $w );
	}

	/** The fill-ins these texts hold (a price list's own names and descriptions), as a set: fill_in_key() => true. */
	public static function fill_ins( array $texts ): array {
		$out = array();
		foreach ( $texts as $t ) {
			foreach ( is_string( $t ) ? self::bracketed( $t ) : array() as $w ) {
				$out[ self::fill_in_key( $w ) ] = true;
			}
		}
		return $out;
	}

	/**
	 * The first line whose name or description still holds a fill-in: [ index, the words ], else null. $tokens: the
	 * fill-ins the price list holds (fill_ins()), and then only those count: a bracket a person typed is their own words.
	 * null: the price list could not be read, so any bracketed word counts.
	 */
	public static function placeholder( array $lines, ?array $tokens = null ): ?array {
		foreach ( array_values( $lines ) as $i => $l ) {
			foreach ( is_array( $l ) ? array( 'name', 'description' ) : array() as $k ) {
				foreach ( self::bracketed( is_scalar( $l[ $k ] ?? null ) ? (string) $l[ $k ] : '' ) as $w ) {
					if ( null === $tokens || isset( $tokens[ self::fill_in_key( $w ) ] ) ) {
						return array( $i, $w );
					}
				}
			}
		}
		return null;
	}

	/* ================================================================ the payment schedule */

	/** The desk's switch: off | test | on; anything else reads off. */
	public static function schedule_mode(): string {
		$m = function_exists( 'get_option' ) ? get_option( self::SCHEDULE, 'off' ) : 'off';
		$m = is_scalar( $m ) ? strtolower( trim( (string) $m ) ) : 'off';
		return in_array( $m, array( 'test', 'on' ), true ) ? $m : 'off';
	}

	/** Would the agreements app make an agreement for this customer (its mode on, or test and a test customer)? Without it: no. */
	public static function agreements_allow( bool $is_test ): bool {
		if ( ! class_exists( 'ZAGR_Settings' ) || ! is_callable( array( 'ZAGR_Settings', 'mode' ) ) ) {
			return false;
		}
		try {
			$m = strtolower( trim( (string) ZAGR_Settings::mode() ) );
		} catch ( \Throwable $e ) {
			return false;
		}
		return 'on' === $m || ( 'test' === $m && $is_test );
	}

	/**
	 * Does this desk estimate carry the payment schedule? Only when the desk's, Estimates' and the agreements app's switches all
	 * say so; the agreements app is not asked about payments of the business's own that speak of no agreement.
	 */
	public static function schedule_wanted( array $fbdoc ): bool {
		$mode = self::schedule_mode();
		if ( 'off' === $mode || ! class_exists( 'ZEST_Terms_Note' ) || ! class_exists( 'ZEST_Payment_Plan' ) ) {
			return false;
		}
		$test = ZEST_Terms_Note::is_test_doc( $fbdoc );
		if ( 'test' === $mode && ! $test ) {
			return false;
		}
		return ZEST_Terms_Note::wanted( $fbdoc ) && ( self::agreements_allow( $test ) || ! ZEST_Payment_Plan::needs_agreement() );
	}

	/** The estimate's schedule, worked out against its own job's limit. */
	private static function plan( array $fbdoc ): array {
		self::use_limit( $fbdoc );
		$plan                 = ZEST_Payment_Plan::build( $fbdoc );
		$plan['tax_included'] = ZEST_Terms_Note::tax_included( $fbdoc );
		return $plan;
	}

	private static function default_terms(): string {
		$plain = __( 'Due upon completion', 'zorderz' );
		$t     = function_exists( 'get_option' ) ? get_option( 'zest_default_terms', $plain ) : $plain;
		$t     = is_scalar( $t ) ? trim( (string) $t ) : '';
		return '' === $t || ZEST_Terms_Note::TERMS === $t ? $plain : $t;
	}

	/**
	 * [ notes, terms ] with the schedule this estimate should carry (called only when schedule_wanted()): the app's own block
	 * in its place, its last line the business's phone; out of scope, or a schedule that cannot be worked out: the block
	 * taken out. The Terms follow the notes. A schedule typed by hand is a person's words, and stays.
	 */
	public static function schedule_notes( string $notes, string $terms, array $fbdoc ): array {
		if ( ! class_exists( 'ZEST_Terms_Note' ) || ! class_exists( 'ZEST_Payment_Plan' ) ) {
			return array( $notes, $terms );
		}
		$plan  = self::plan( $fbdoc );
		$notes = $plan['in_scope'] && $plan['ok']
			? ZEST_Terms_Note::put( $notes, ZEST_Terms_Note::render( $plan, ZEST_Terms_Note::phone_line() ) )
			: ZEST_Terms_Note::take_out( $notes );
		if ( ZEST_Terms_Note::has_block( $notes ) ) {
			$terms = ZEST_Terms_Note::TERMS;
		} elseif ( ZEST_Terms_Note::TERMS === trim( $terms ) ) {
			$terms = self::default_terms();
		}
		return array( $notes, $terms );
	}

	/**
	 * Why the desk does not send this estimate for its schedule (called only when schedule_wanted()): null, or [ code, words ]
	 * with the code schedule_extra (it carries one it no longer needs), schedule_hand_edited (one typed by hand),
	 * schedule_bad (it cannot be worked out) or schedule_stale (missing or out of date).
	 */
	public static function schedule_refusal( array $fbdoc ): ?array {
		if ( ! class_exists( 'ZEST_Terms_Note' ) || ! class_exists( 'ZEST_Payment_Plan' ) ) {
			return null;
		}
		$n     = trim( (string) ( $fbdoc['estimate_number'] ?? '' ) );
		/* translators: %s: an estimate's number */
		$what  = '' !== $n ? sprintf( __( 'Estimate #%s', 'zorderz' ), $n ) : __( 'This estimate', 'zorderz' );
		$notes = (string) ( $fbdoc['notes'] ?? '' );
		$plan  = self::plan( $fbdoc );
		$ours  = ZEST_Terms_Note::TERMS === trim( (string) ( $fbdoc['terms'] ?? '' ) );
		if ( ! $plan['in_scope'] ) {
			if ( ! $ours && ! ZEST_Terms_Note::has_block( $notes ) ) {
				return null;
			}
			/* translators: %s: "Estimate #1001" or "This estimate" */
			return array( 'schedule_extra', self::cut( sprintf( __( '%s carries a payment schedule it no longer needs, so it was not sent. Save it again: saving takes the schedule out.', 'zorderz' ), $what ) ) );
		}
		if ( ZEST_Terms_Note::lookalike( $notes ) ) {
			/* translators: %s: "Estimate #1001" or "This estimate" */
			return array( 'schedule_hand_edited', self::cut( sprintf( __( '%s holds a payment schedule typed by hand in its notes, so it was not sent. Take that schedule out of the notes and save it again: the app writes its own.', 'zorderz' ), $what ) ) );
		}
		if ( ! $plan['ok'] ) {
			/* translators: 1: "Estimate #1001" or "This estimate", 2: why, in a few words */
			return array( 'schedule_bad', self::cut( sprintf( __( '%1$s has a payment schedule that can\'t be worked out (%2$s), so it was not sent. Correct the estimate, then save it again.', 'zorderz' ), $what, implode( '; ', (array) $plan['why'] ) ) ) );
		}
		$want = ZEST_Terms_Note::render( $plan, ZEST_Terms_Note::phone_line() );
		if ( ! $ours || 1 !== count( ZEST_Terms_Note::spans( $notes ) ) || ! ZEST_Terms_Note::same( ZEST_Terms_Note::block_text( $notes ), $want ) ) {
			/* translators: %s: "Estimate #1001" or "This estimate" */
			return array( 'schedule_stale', self::cut( sprintf( __( '%s has a payment schedule (in its notes and Terms) that is missing or out of date, so it was not sent. Save it again: saving brings the schedule up to date.', 'zorderz' ), $what ) ) );
		}
		return null;
	}
}
