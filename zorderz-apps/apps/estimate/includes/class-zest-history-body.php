<?php
/**
 * ZEST_History_Body - one estimate or invoice of the billing system in the history's one shape, whatever door it came
 * through, and that shape locked for the store.
 *
 *   the billing system's own object ──► ZEST_History_Source::read() ─┐
 *   (Commission's copy, the walk, a read by its id, the ledger's     │
 *    hourly page, the answer to a change made here)                  ├─► one body ──► wire(): codes cut, checked, sized
 *   Estimates' own row ─────────────── from_row() ───────────────────┤                ──► { readable columns, sealed label, sealed body }
 *   the ledger's row ───────────────── from_ledger() ────────────────┘
 *
 * Pure: it asks nothing of the network, writes nothing and logs nothing. What the store can read of a document is exactly the
 * item's columns: which kind, ids, days, status, amounts, the codes of the business's own salespeople, and bookkeeping. Names,
 * addresses, phones, emails, lines, notes and the document's number are inside label and body, sealed here with the site's own
 * key (ZEST_Docs_Gate::seal()). Gate and lockbox codes are cut before anything is locked, as in everything this app sends.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_History_Body {

	/** The version of the shape. */
	const V = 1;

	/** Past any of these a document is kept as a summary that says so (over: 1); it is never cut quietly. */
	const MAX_LINES  = 500;
	const MAX_STRING = 20000;    // characters
	const MAX_JSON   = 190000;   // bytes, before it is locked (a third more after)
	const MAX_LABEL  = 4096;     // the store's limit for a sealed label
	/** A document larger than this is made a summary before codes are looked for in it: that reader needs minutes for a megabyte of digits. */
	const BIG_JSON   = 262144;

	/** How good a version is (the store's rule for which one wins is made of these). */
	const WHOLE   = 30;   // the billing system's own document, whole
	const SENT    = 25;   // the answer to a change came without lines: the document with the lines as they were sent
	const ROW     = 10;   // Estimates' own row
	const SUMMARY = 0;    // the ledger's summary: number, customer, day, total; no lines

	/** The words the store's status column takes; any other is "other" there (the body has it as it is). */
	const STATUS = array( 'draft', 'created', 'sent', 'viewed', 'replied', 'accepted', 'declined', 'invoiced', 'paid', 'partial', 'autopaid', 'retry', 'failed', 'disputed', 'outstanding', 'overdue' );

	/* ================================================================== making one */

	/** Not a document: why, in a code. */
	public static function no( string $why, string $id = '' ): array {
		return array( 'ok' => false, 'why' => $why, 'id' => $id );
	}

	/** One body: every field, always, in this order. $f: what is known of it. */
	public static function made( string $kind, string $id, int $grade, string $stamp, array $f ): array {
		$body = array(
			'v'                 => self::V,
			'kind'              => $kind,
			'fb_id'             => $id,
			'number'            => trim( (string) ( $f['number'] ?? '' ) ),
			'client_id'         => (string) ( $f['client_id'] ?? '' ),
			'estimate_id'       => (string) ( $f['estimate_id'] ?? '' ),
			'customer'          => (array) ( $f['customer'] ?? self::customer( array() ) ),
			'lines'             => array_values( (array) ( $f['lines'] ?? array() ) ),
			'notes'             => (string) ( $f['notes'] ?? '' ),
			'terms'             => (string) ( $f['terms'] ?? '' ),
			'reference'         => (string) ( $f['reference'] ?? '' ),
			'issued'            => (string) ( $f['issued'] ?? '' ),
			'due'               => (string) ( $f['due'] ?? '' ),
			'paid_on'           => (string) ( $f['paid_on'] ?? '' ),
			'subtotal_cents'    => (int) ( $f['subtotal_cents'] ?? 0 ),
			'amount_cents'      => (int) ( $f['amount_cents'] ?? 0 ),
			'discount_cents'    => (int) ( $f['discount_cents'] ?? 0 ),
			'adjust_cents'      => (int) ( $f['adjust_cents'] ?? 0 ),
			'paid_cents'        => (int) ( $f['paid_cents'] ?? 0 ),
			'outstanding_cents' => (int) ( $f['outstanding_cents'] ?? 0 ),
			'status'            => (string) ( $f['status'] ?? '' ),
			'vis_state'         => (int) ( $f['vis_state'] ?? 0 ),
			'currency'          => (string) ( $f['currency'] ?? '' ),
			'codes'             => array_values( (array) ( $f['codes'] ?? array() ) ),
			'source'            => '',
			'grade'             => $grade,
			'fb_updated'        => $stamp,
			'sealed_at'         => '',
			'lines_kept'        => $grade >= self::SENT || ! empty( $f['lines'] ) ? 1 : 0,
			'over'              => 0,
		);
		return array( 'ok' => true, 'id' => $id, 'stamp' => $stamp, 'grade' => $grade, 'body' => $body );
	}

	/**
	 * Estimates' own row (the newest real one of its billing estimate), read as the Earlier tab reads it, its lines whole. $led:
	 * the ledger's row of it, or null.
	 */
	public static function from_row( array $row, ?array $led ): array {
		$id = trim( (string) ( $row['billing_doc_id'] ?? '' ) );
		if ( ! ZEST_Desk::fb_id_ok( $id ) ) {
			return self::no( 'no_id' );
		}
		$num = self::text( $row['billing_doc_num'] ?? '' );
		if ( ZEST_Docs_Gate::is_temp_number( trim( $num ) ) ) {
			return self::no( 'temp_number', $id );
		}
		list( $d, $st, $lines, $sum, $adjust ) = ZEST_Desk_Old::history_parts( $row, $led );
		$there                                 = $st[2];   // the billing system's total by its latest word, or null
		if ( null === $there && ! $lines ) {
			return self::no( 'no_total', $id );   // no lines, and nobody here knows what it came to
		}
		// The billing system's own total, as this site last heard it, says whether the row is still the document. More than one
		// minor unit apart (or no line that can be read): it was changed there since. Then the row's own words and sum are
		// not kept as the document's; the ledger's facts are, as a summary, until the document itself is read.
		$past          = null !== $there && abs( $there - $sum - $adjust ) > 1;
		$cust          = $d['customer'];
		$cust['email'] = '' !== (string) $cust['email'] ? $cust['email'] : (string) $d['email'];
		$notes         = $past ? '' : self::text( $row['notes'] ?? '' );
		$day           = is_array( $led ) ? self::day( $led['est_date'] ?? '' ) : '';
		return self::made( 'estimate', $id, self::ROW, '', array(
			'number'         => $num,
			'client_id'      => (string) $d['client_id'],
			'customer'       => self::customer( $cust ),
			'lines'          => $past ? array() : $lines,
			'notes'          => $notes,
			'terms'          => $past ? '' : self::text( $row['terms'] ?? '' ),
			'reference'      => self::text( $row['reference'] ?? '' ),
			'issued'         => $past && '' !== $day ? $day : self::day( $row['created_at'] ?? '' ),
			'subtotal_cents' => $past ? 0 : $sum,
			'amount_cents'   => $past ? $there : $sum + $adjust,
			'adjust_cents'   => $past ? 0 : $adjust,
			'status'         => (string) ( ZEST_Desk_Old::WORDS[ (int) $st[3] ] ?? '' ),   // the billing system's own word, as this site knows it
			'vis_state'      => max( 0, (int) $st[1] ),
			'currency'       => self::currency(),
			'codes'          => self::codes( $lines, self::text( $row['notes'] ?? '' ) ),
		) );
	}

	/** The ledger's row of an estimate: a summary. */
	public static function from_ledger( array $r ): array {
		$id = (string) ( $r['estimate_id'] ?? '' );
		if ( ! ZEST_Desk::fb_id_ok( $id ) ) {
			return self::no( 'no_id' );
		}
		$num = self::text( $r['estimate_number'] ?? '' );
		if ( ZEST_Docs_Gate::is_temp_number( trim( $num ) ) ) {
			return self::no( 'temp_number', $id );
		}
		$cust         = self::customer( array( 'city' => $r['city'] ?? '' ) );
		$cust['name'] = self::flat( self::text( $r['customer_name'] ?? '' ) );   // the ledger does not say whether it is a person or a company
		$word         = strtolower( trim( self::text( $r['status_label'] ?? '' ) ) );
		$word         = ! empty( $r['invoiced'] ) ? 'invoiced' : ( ! empty( $r['accepted'] ) ? 'accepted' : $word );
		$client       = (string) ( $r['customer_id'] ?? '' );
		$vis          = (int) ( $r['vis_state'] ?? 0 );
		return self::made( 'estimate', $id, self::SUMMARY, self::stamp( $r['fb_updated'] ?? '' ), array(
			'number'       => $num,
			'client_id'    => ZEST_Desk::fb_id_ok( $client ) ? $client : '',
			'customer'     => $cust,
			'issued'       => self::day( $r['est_date'] ?? '' ),
			'amount_cents' => is_numeric( $r['amount'] ?? null ) ? (int) round( (float) $r['amount'] * 100 ) : 0,
			'status'       => substr( $word, 0, 30 ),
			'vis_state'    => in_array( $vis, array( 1, 2 ), true ) ? $vis : 0,
		) );
	}

	/* ================================================================== the item for the store */

	/**
	 * A body as the store takes it. $contact: what the client list has of its customer ({ email, phone, phone_home, phone_work }),
	 * taken only where the document has none. $people: the codes that are a salesperson's here (code => true); no other goes into a
	 * readable column, because what looks like a code in a document may be a name. $at: when, ISO UTC.
	 *
	 * Refused, with nothing locked: 'reader' (gate codes cannot be found now), 'code_left' (one is still found after the cut),
	 * 'key' (nothing to lock with), 'text' (it cannot be written down).
	 *
	 * @return array { ok, why } or { ok, item, print (the mark of what the document says), codes, over }
	 */
	public static function wire( array $b, string $source, array $contact, array $people, string $kid, string $at ): array {
		if ( ! class_exists( 'ZEST_Sealed' ) || ! ZEST_Sealed::on() ) {
			return self::no( 'reader' );
		}
		$hash_key  = ZEST_Docs_Gate::derived_key( 'history-hash' );
		$print_key = ZEST_Docs_Gate::derived_key( 'history-print' );
		if ( '' === $hash_key || '' === $print_key || '' === $kid ) {
			return self::no( 'key' );
		}
		$b['source'] = $source;
		$b           = ZEST_Sealed::deep( self::not_huge( $b ) );   // every string, before anything is shortened: half a code would stay
		$print       = self::print_of( $b, $print_key );            // before the client list's details come in
		$b           = self::sized( self::with_contact( $b, ZEST_Sealed::deep( $contact ) ) );
		if ( ZEST_Sealed::any_code( $b ) ) {
			return self::no( 'code_left' );
		}
		$label = array( 'name' => $b['customer']['name'], 'company' => $b['customer']['company'], 'city' => $b['customer']['city'], 'number' => $b['number'] );
		$codes = array();
		foreach ( $b['codes'] as $c ) {
			if ( isset( $people[ $c ] ) && 1 === preg_match( '/^[A-Z0-9]{1,8}\z/', $c ) && count( $codes ) < 3 ) {
				$codes[] = $c;
			}
		}
		$word = (string) preg_replace( '/[^a-z]/', '', strtolower( $b['status'] ) );
		$item = array(
			'kind'              => $b['kind'],
			'fb_id'             => $b['fb_id'],
			'fb_client_id'      => $b['client_id'],
			'estimate_fb_id'    => $b['estimate_id'],
			'number_key'        => self::number_key( $b['number'] ),
			'issued'            => '' !== $b['issued'] ? $b['issued'] : null,
			'due'               => '' !== $b['due'] ? $b['due'] : null,
			'paid_on'           => '' !== $b['paid_on'] ? $b['paid_on'] : null,
			'status'            => '' === $word ? '' : ( in_array( $word, self::STATUS, true ) ? $word : 'other' ),
			'vis_state'         => $b['vis_state'],
			'total_cents'       => $b['amount_cents'],
			'paid_cents'        => $b['paid_cents'],
			'outstanding_cents' => $b['outstanding_cents'],
			'codes'             => implode( ',', $codes ),
			'has_lines'         => $b['lines_kept'],
			'source'            => $source,
			'grade'             => $b['grade'],
			'fb_updated'        => $b['fb_updated'],
			'kid'               => $kid,
		);
		$plain = wp_json_encode( array( $item, $label, $b ) );   // all of it, but when it was locked
		if ( ! is_string( $plain ) ) {
			return self::no( 'text' );
		}
		$item['body_hash'] = hash_hmac( 'sha256', $plain, $hash_key );
		$b['sealed_at']    = $at;
		$item['label']     = self::seal_label( $label );
		$item['body']      = ZEST_Docs_Gate::seal( $b );
		if ( '' === $item['label'] || '' === $item['body'] ) {
			return self::no( 'key' );
		}
		return array( 'ok' => true, 'item' => $item, 'print' => $print, 'codes' => $item['codes'], 'over' => (int) $b['over'] );
	}

	/**
	 * What the document itself says, as one mark: without the contact details, the bookkeeping and the billing system's stamp, so
	 * one document read through two doors compares equal. Keyed, and kept on this site only.
	 */
	private static function print_of( array $b, string $key ): string {
		foreach ( array( 'source', 'grade', 'fb_updated', 'sealed_at', 'lines_kept', 'over' ) as $k ) {
			unset( $b[ $k ] );
		}
		unset( $b['customer']['email'] );
		return hash_hmac( 'sha1', (string) wp_json_encode( $b ), $key );
	}

	/** The client list's email and phones, only where the document has none of its own; an email that is not one is left out. */
	private static function with_contact( array $b, array $c ): array {
		$mail = $b['customer']['email'];
		if ( '' !== $mail && ! is_email( $mail ) ) {
			$b['customer']['email'] = '';
		}
		foreach ( array( 'email', 'phone', 'phone_home', 'phone_work' ) as $k ) {
			$v = self::flat( self::text( $c[ $k ] ?? '' ) );
			if ( '' === $b['customer'][ $k ] && ( 'email' !== $k || is_email( $v ) ) ) {
				$b['customer'][ $k ] = $v;
			}
		}
		return $b;
	}

	/** A document that is a summary in any case leaves its long parts out whole, before codes are looked for. */
	private static function not_huge( array $b ): array {
		if ( strlen( (string) wp_json_encode( $b ) ) <= self::BIG_JSON ) {
			return $b;
		}
		$b = self::summary( $b );
		foreach ( array( 'reference', 'number' ) as $k ) {
			$b[ $k ] = strlen( $b[ $k ] ) > self::MAX_STRING ? '' : $b[ $k ];
		}
		foreach ( $b['customer'] as $k => $v ) {
			$b['customer'][ $k ] = strlen( $v ) > self::MAX_STRING ? '' : $v;
		}
		return $b;
	}

	private static function summary( array $b ): array {
		return array_merge( $b, array( 'lines' => array(), 'notes' => '', 'terms' => '', 'lines_kept' => 0, 'over' => 1 ) );
	}

	/** Too many lines, too long a text, or too much in all: a summary that says so. */
	private static function sized( array $b ): array {
		if ( count( $b['lines'] ) <= self::MAX_LINES && ! self::too_long( $b ) && strlen( (string) wp_json_encode( $b ) ) <= self::MAX_JSON ) {
			return $b;
		}
		$b              = self::summary( $b );
		$b['reference'] = self::clip( $b['reference'], 200 );
		$b['number']    = self::clip( $b['number'], 200 );
		foreach ( $b['customer'] as $k => $v ) {
			$b['customer'][ $k ] = self::clip( $v, 200 );
		}
		return $b;
	}

	private static function too_long( array $v ): bool {
		foreach ( $v as $x ) {
			// bytes first: a string of so many bytes cannot have more characters
			if ( is_array( $x ) ? self::too_long( $x ) : ( is_string( $x ) && strlen( $x ) > self::MAX_STRING && self::len( $x ) > self::MAX_STRING ) ) {
				return true;
			}
		}
		return false;
	}

	/** The label sealed; its longest words are shortened until the store's limit holds (the body has them whole). */
	private static function seal_label( array $l ): string {
		foreach ( array( 200, 80, 40, 20 ) as $n ) {
			$s = ZEST_Docs_Gate::seal( array_map( static function ( $v ) use ( $n ) {
				return self::clip( $v, $n );
			}, $l ) );
			if ( strlen( $s ) <= self::MAX_LABEL ) {
				return $s;
			}
		}
		return '';
	}

	/* ================================================================== a body, back */

	/** Is this a body of this shape, of this very document? */
	public static function is_body( $b, string $kind, string $id ): bool {
		return is_array( $b ) && self::V === (int) ( $b['v'] ?? 0 ) && $kind === ( $b['kind'] ?? '' ) && $id === ( $b['fb_id'] ?? '' ) && is_array( $b['customer'] ?? null ) && is_array( $b['lines'] ?? null );
	}

	/**
	 * A body as an older document (ZEST_Desk_Old::doc()'s shape), for the desk's own paper. By itself it is never one that may be
	 * sent again: whether it is open, out of date or declined is not in it, so it says so (unchecked, stale, not open) until
	 * ZEST_Desk_Old has asked the site's copies.
	 */
	public static function as_doc( array $b ): array {
		$c = array_merge( array_fill_keys( array_keys( ZEST_Desk::CUSTOMER_FIELDS ), '' ), array_map( 'strval', $b['customer'] ) );
		$d = array(
			'number'      => '' !== (string) $b['number'] ? (string) $b['number'] : (string) $b['fb_id'],
			'customer'    => $c,
			'email'       => (string) $c['email'],
			'fb_word'     => (string) $b['status'],
			'lines_ok'    => 1 === (int) $b['lines_kept'],
			'as_of'       => (string) $b['sealed_at'],
			'source'      => 'history',
			'open'        => false,
			'unchecked'   => true,
			'stale'       => true,
			'declined'    => false,
			'acc_manual'  => false,
			'sent_here'   => false,
			'zero'        => (int) $b['amount_cents'] <= 0,
			'adjusted'    => 0 !== (int) $b['adjust_cents'],
			'fb_only'     => false,
			'sp'          => (string) ( $b['codes'][0] ?? '' ),
			'row'         => null,
		);
		return $d + array_diff_key( $b, array_flip( array( 'v', 'sealed_at', 'lines_kept', 'over' ) ) );
	}

	/* ================================================================== small readers */

	/**
	 * A number as it is looked up: the same mark whether it was typed "#0016", "0016" or "16", in capitals or not. '' for none. Keyed, so
	 * the store can find a number and never read one: a number is free text, and people write names and phones into it.
	 */
	public static function number_key( string $number ): string {
		$n   = (string) preg_replace( '/^[\s#]+|\s+/u', '', self::text( $number ) );
		$n   = (string) preg_replace( '/(?<!\d)0+(?=\d)/', '', function_exists( 'mb_strtolower' ) ? mb_strtolower( $n, 'UTF-8' ) : strtolower( $n ) );
		$key = '' === $n ? '' : ZEST_Docs_Gate::derived_key( 'history-number' );
		return '' === $key ? '' : substr( hash_hmac( 'sha256', $n, $key ), 0, 32 );
	}

	/** A stamp as "Y-m-d H:i:s", of a real day; '' when it is not one. */
	public static function stamp( $v ): string {
		if ( ! is_string( $v ) || 1 !== preg_match( '/^([1-9]\d{3})-(\d{2})-(\d{2})[ T]((?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)/', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4];
	}

	/** A day as "Y-m-d", a real one; '' when it is not one. */
	public static function day( $v ): string {
		if ( ! is_string( $v ) || 1 !== preg_match( '/^([1-9]\d{3})-(\d{2})-(\d{2})(?!\d)/', trim( $v ), $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $m[1] . '-' . $m[2] . '-' . $m[3];
	}

	/** Text as it is; only bytes that are not UTF-8 are replaced (nothing else could be written down). */
	public static function text( $v ): string {
		$s = is_scalar( $v ) && ! is_bool( $v ) ? (string) $v : '';
		return 1 === preg_match( '//u', $s ) ? $s : ( function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]/', '?', $s ) );
	}

	/** One line: control characters and line breaks are a space. */
	private static function flat( string $s ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $s ) );
	}

	/** The customer's fields the history keeps; `name` is first and last, else the company. */
	public static function customer( array $c ): array {
		$out = array( 'name' => '' );
		foreach ( array( 'first', 'last', 'company', 'email', 'phone', 'phone_home', 'phone_work', 'street', 'street2', 'city', 'state', 'zip', 'country' ) as $k ) {
			$out[ $k ] = self::flat( self::text( $c[ $k ] ?? '' ) );
		}
		$out['name'] = trim( $out['first'] . ' ' . $out['last'] );
		$out['name'] = '' !== $out['name'] ? $out['name'] : $out['company'];
		return $out;
	}

	/** The salesperson codes a document names, as Estimates reads them: on its location line and its provenance line. */
	public static function codes( array $lines, string $notes ): array {
		if ( ! class_exists( 'ZEST_Salesperson' ) ) {
			return array();
		}
		$all = array_merge( ZEST_Salesperson::location_codes( $lines ), ZEST_Salesperson::provenance_codes( $notes ) );
		return array_values( array_unique( array_map( static function ( $c ) {
			return strtoupper( (string) $c );
		}, $all ) ) );
	}

	/** The business's own currency: what Estimates' rows are in. */
	public static function currency(): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) ) : 'USD';
	}

	private static function len( string $s ): int {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	private static function clip( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? (string) mb_substr( $s, 0, $n, 'UTF-8' ) : substr( $s, 0, $n );
	}
}
