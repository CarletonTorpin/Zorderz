<?php
/**
 * ZEST_FreshBooks — billing helpers over the theme's shared ZDZ_Core_FreshBooks client.
 *
 * The module does NOT hold FreshBooks credentials, refresh tokens or an OAuth app — the
 * theme's Connections layer (ZDZ_Core_FreshBooks + ZDZ_Token_Service) owns all of that,
 * single-flight-refreshed, one encrypted store. This class adds only estimate-shaped
 * helpers: resolving a provider status integer to a platform SIGNAL (never treating the
 * integer as state), cleaning an email to a valid address or '', making an estimate there
 * and writing a change to one. A status is read as this provider documents it, the same for every account;
 * a site that reads one differently says so on a filter.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-sizes.php';   // what of a line the customer reads
require_once __DIR__ . '/class-zest-chat-lines.php';   // which of its lines stand already
require_once __DIR__ . '/class-zest-line-taxes.php';
require_once __DIR__ . '/class-zest-whole-lines.php';

class ZEST_FreshBooks {

	/**
	 * A site's own reading of the provider's estimate statuses: integer => { label, signal }, from the
	 * filter `zdz_billing_estimate_status`. Empty for nearly everybody: the numbers mean the same on every
	 * account (OWN_STATUS), and a site names one here only to read it differently. Everything goes by the
	 * SIGNAL: the numbers are no scale (4 is a reply, not more than "viewed"), so nothing compares them.
	 *
	 * @return array<int,array{label:string,signal:string}>
	 */
	public static function status_map(): array {
		/**
		 * @param array $map integer => { label, signal }
		 */
		return (array) apply_filters( 'zdz_billing_estimate_status', array() );
	}

	/** What this provider's numbers for an estimate mean, the same for every account on it. */
	const OWN_STATUS = array( 1 => 'draft', 2 => 'sent', 3 => 'viewed', 4 => 'replied', 5 => 'customer_accepted', 6 => 'invoiced' );

	/** The words the provider sends beside the number, and what they mean. */
	const OWN_WORDS = array( 'draft' => 'draft', 'created' => 'draft', 'sent' => 'sent', 'viewed' => 'viewed', 'replied' => 'replied', 'accepted' => 'customer_accepted', 'invoiced' => 'invoiced', 'converted' => 'invoiced' );

	/**
	 * What an estimate (or its status number) says: draft, sent, viewed, replied, customer_accepted, invoiced, or '' when
	 * it says nothing this app knows (logged). The site's own map first, then the provider's word, then its number.
	 */
	public static function status_signal( $estimate ): string {
		$int  = self::status_int( $estimate );
		$said = (string) ( self::status_map()[ $int ]['signal'] ?? '' );
		if ( '' !== $said ) {
			return $said;
		}
		foreach ( is_array( $estimate ) ? array( 'display_status', 'reply_status', 'ui_status' ) : array() as $k ) {
			$word = isset( $estimate[ $k ] ) && is_string( $estimate[ $k ] ) ? strtolower( trim( $estimate[ $k ] ) ) : '';
			// An acceptance is told by the word alone, whichever of the three carries it; the rest go by the number when there is one.
			if ( isset( self::OWN_WORDS[ $word ] ) && ( $int <= 0 || in_array( self::OWN_WORDS[ $word ], array( 'customer_accepted', 'invoiced' ), true ) ) ) {
				return self::OWN_WORDS[ $word ];
			}
		}
		if ( isset( self::OWN_STATUS[ $int ] ) ) {
			return self::OWN_STATUS[ $int ];
		}
		if ( $int > 0 ) {
			error_log( sprintf( 'Zorderz Estimates: billing estimate status %d is not known, and is ignored (a site can name it on the filter zdz_billing_estimate_status).', $int ) );
		}
		return '';
	}

	/** Has the customer said yes, as far as the billing system knows? An estimate that became an invoice counts too. */
	public static function reads_accepted( $estimate ): bool {
		return in_array( self::status_signal( $estimate ), array( 'customer_accepted', 'invoiced' ), true );
	}

	/**
	 * Where an estimate stands with its customer, for the follow-up line: status_signal() of a stored number, without a
	 * log line for one nobody knows.
	 */
	public static function follow_signal( int $status ): string {
		$said = (string) ( self::status_map()[ $status ]['signal'] ?? '' );
		return '' !== $said ? $said : ( self::OWN_STATUS[ $status ] ?? '' );
	}

	/** Extract the provider status integer from a provider estimate array. */
	public static function status_int( $estimate ): int {
		if ( is_numeric( $estimate ) ) {
			return (int) $estimate;
		}
		if ( is_array( $estimate ) ) {
			foreach ( array( 'status', 'estimate_status', 'v3_status' ) as $k ) {
				if ( isset( $estimate[ $k ] ) && is_numeric( $estimate[ $k ] ) ) {
					return (int) $estimate[ $k ];
				}
			}
		}
		return 0;
	}

	/** The shared billing client, or null when Connections is not configured. */
	public static function client() {
		if ( ! class_exists( 'ZDZ_Core_FreshBooks' ) ) {
			return null;
		}
		$c = new ZDZ_Core_FreshBooks();
		return $c->is_configured() ? $c : null;
	}

	public static function is_configured(): bool {
		return null !== self::client();
	}

	/** Is this a request of an account in Privacy View? Then nothing is written to the billing system, whoever asks for it. */
	private static function held(): bool {
		return class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside();
	}

	/**
	 * Normalise an email to a valid address or ''. Collapses the placeholder the parser
	 * sometimes emits for a missing email ("unknown") so it can never reach the provider
	 * and 422. Deterministic backstop — the send path also refuses on a blank email.
	 *
	 * A dictated or pasted address arrives with its sentence's punctuation ("... my email is
	 * alex@example.com." keeps the full stop), so opening brackets and quotes are dropped from
	 * the front, closing punctuation, brackets and quotes from the end, and a mailto: prefix,
	 * before the address is checked. The front set is narrow on purpose: "!", "?" and "{" are
	 * legal at the start of an address, so they are never removed. Anything longer than an
	 * address can be is refused without being scanned.
	 */
	public static function clean_email( $email ): string {
		$email = is_scalar( $email ) ? trim( (string) $email ) : '';
		if ( strlen( $email ) > 320 ) {
			return '';
		}
		$front = '/^[\s(\[<"\'\x{201C}\x{2018}\x{FEFF}]+/u';
		$back  = '/[\s.,;:!?)\]}>"\'\x{201D}\x{2019}\x{FEFF}]+$/u';
		$email = (string) preg_replace( $back, '', (string) preg_replace( $front, '', $email ) );
		$email = (string) preg_replace( '/^mailto:/i', '', $email );
		$email = strtolower( (string) preg_replace( $back, '', (string) preg_replace( $front, '', $email ) ) );
		if ( '' === $email || in_array( $email, array( 'unknown', 'n/a', 'none', 'na', 'no email', 'noemail' ), true ) ) {
			return '';
		}
		return is_email( $email ) ? $email : '';
	}

	/* ─────────────────────────── a new estimate ─────────────────────────── */

	/** @var callable|null tests: gives the ZEST_Desk_Billing a new estimate is made with */
	public static $books = null;

	/** What makes customers and documents in the billing system, and says what became of each request (ZEST_Desk_Billing). */
	private static function books(): ?ZEST_Desk_Billing {
		if ( null !== self::$books ) {
			return call_user_func( self::$books );
		}
		return class_exists( 'ZEST_Desk_Billing_FreshBooks' ) && ZEST_Desk_Billing_FreshBooks::connected() ? new ZEST_Desk_Billing_FreshBooks() : null;
	}

	/**
	 * Make this estimate in the billing system, as a draft: its customer there (the one named, else the one with this
	 * email address, else a new one), today's date, its lines and its notes, the house style applied on the way
	 * (ZDZ_Doc_Conventions).
	 *
	 * $ctx['mark'] is the number the estimate has in this app. It stands in the document's reference field until the document
	 * is known to be made, so that one whose answer was lost can be found again ($ctx['again']: look for it first); then
	 * own_reference() puts the estimate's own there.
	 *
	 * code, when it was not made: off (not connected) | held (Privacy View) | tax_inside (its prices have the tax inside) | no_customer (nobody to make it for) | no_answer
	 * (nothing was made) | refused (the same, and it will be refused again) | unclear (it may have been made).
	 *
	 * @param array $estimate { customer:array, line_items:array[], notes:string, reference:string }
	 * @param array $ctx      { initials, parenthetical, user_id, mark, again, wait: the seconds each request may take (the usual ones without it) }
	 * @return array{ ok:bool, id:string, number:string, client_id:string, date:string, total?:?float, code:string, error:string } total: what it comes to there
	 */
	public static function create_estimate( array $estimate, array $ctx = array() ): array {
		$out = array( 'ok' => false, 'id' => '', 'number' => '', 'client_id' => '', 'date' => '', 'code' => '', 'error' => '' );
		$not = static function ( string $code, string $note = '' ) use ( &$out ): array {
			$out['code']  = $code;
			$out['error'] = self::why_not_made( $code, $note );
			return $out;
		};
		if ( ! self::is_configured() ) {
			return $not( 'off' );
		}
		if ( self::held() ) {
			return $not( 'held' );
		}
		if ( class_exists( 'ZEST_Tax' ) && ( '' !== ZEST_Tax::blocked() || ZEST_Tax::has_inside( (array) ( $estimate['line_items'] ?? array() ) ) ) ) {
			return $not( 'tax_inside' );
		}

		list( $estimate, $lines ) = self::paper( $estimate, $ctx );
		$mark = trim( (string) ( $ctx['mark'] ?? '' ) );
		$mark = '' !== $mark ? $mark : 'EST-' . strtoupper( substr( hash( 'sha256', uniqid( '', true ) ), 0, 10 ) );
		try {
			$books = self::books();
			if ( null === $books ) {
				return $not( 'off' );
			}
			$ask  = static function ( $books ) use ( $estimate, $lines, $mark, $ctx ): array {
				return self::make_there( $books, $estimate, $lines, $mark, $ctx );
			};
			$wait = (int) ( $ctx['wait'] ?? 0 );
			$bill = $wait > 0 ? $books->with_timeout( $wait, $ask ) : $ask( $books );
			if ( isset( $bill['no'] ) ) {
				return $not( $bill['no'], (string) $bill['note'] );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: a new estimate did not reach the billing system (' . get_class( $e ) . ').' );   // sentinel:allow the words "billing system (" in a log line, no call
			return $not( 'unclear', $mark );
		}
		return array_merge( $out, array( 'ok' => true, 'id' => (string) $bill['id'], 'number' => '' !== (string) $bill['number'] ? (string) $bill['number'] : (string) $bill['id'], 'client_id' => (string) $bill['client_id'], 'date' => (string) $bill['date'], 'total' => is_numeric( $bill['total'] ?? null ) ? (float) $bill['total'] : null ) );
	}

	/** The requests of create_estimate(): the document that is there now, or { no: why there is none (its code), note }. */
	private static function make_there( ZEST_Desk_Billing $books, array $estimate, array $lines, string $mark, array $ctx ): array {
		$no = static function ( string $code, string $note = '' ): array {
			return array( 'no' => $code, 'note' => $note );
		};
		if ( ! empty( $ctx['again'] ) ) {
			$look = $books->find_by_po( 'estimate', $mark );
			if ( 'found' === $look['state'] ) {
				$bill = $look['doc'];
				$sum  = array_sum( array_map( static function ( $l ) { return round( (float) $l['quantity'] * (float) $l['unit_price'], 2 ); }, $lines ) ) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( $lines ) / 100 : 0 );
				if ( ! is_numeric( $bill['total'] ) || abs( (float) $bill['total'] - $sum ) > 0.05 ) {
					return $no( 'unclear', $mark );   // it carries this number, and it is not this estimate as it is here: a person looks
				}
				return $bill;
			}
			if ( 'none' !== $look['state'] ) {
				return $no( 'unknown' === $look['state'] ? 'unclear' : 'no_answer', $mark );
			}
		}
		$who = self::customer_there( $books, $estimate, (int) ( $ctx['user_id'] ?? 0 ) );
		if ( '' === $who['id'] ) {
			return $no( $who['code'], $who['note'] );
		}
		if ( ! empty( $who['known'] ) && class_exists( 'ZEST_Returning_Client' ) ) {
			ZEST_Returning_Client::bring( $who['id'], self::client_fields( $estimate, (array) ( $estimate['customer'] ?? array() ) ), $ctx );   // first, so that its paper carries them
		}
		$bill = $books->create_document( 'estimate', array(
			'client_id' => $who['id'],
			'lines'     => $lines,
			'notes'     => self::notes_of( $estimate ),
			'terms'     => (string) ( $estimate['terms'] ?? '' ),
			'po'        => $mark,
			'date'      => self::today(),
		) );
		if ( null === $bill ) {
			$o = $books->last_outcome();
			if ( ZEST_Desk_Billing::OUTCOME_REFUSED === $o ) {
				return $no( 'refused', $books->last_refusal_note() );
			}
			return $no( ZEST_Desk_Billing::OUTCOME_NOT_SENT === $o ? 'no_answer' : 'unclear', $mark );
		}
		$bill['client_id'] = $who['id'];
		$bill['date']      = '' !== (string) $bill['date'] ? $bill['date'] : self::today();
		return $bill;
	}

	/**
	 * Once this app has noted a new estimate's id, the app's own number leaves its reference field, for the estimate's
	 * reference ('' for none). When this does not go through, the number stays there, which does no harm.
	 *
	 * @param array $made What create_estimate() answered.
	 */
	public static function own_reference( array $made, string $reference ): void {
		if ( ! empty( $made['ok'] ) && class_exists( 'ZEST_Billing_Doc' ) ) {
			ZEST_Billing_Doc::put( 'estimate', (string) $made['id'], array( 'po_number' => trim( $reference ) ), (string) ( $made['date'] ?? '' ) );
		}
	}

	/** Why a new estimate is not in the billing system, for the person who made it. $note: codes it answered with, or the number it carries. */
	private static function why_not_made( string $code, string $note ): string {
		switch ( $code ) {
			case 'off':
				return 'Billing is not configured. Connect the billing provider in Zorderz settings.';
			case 'tax_inside':
				return __( 'Its prices have the tax inside, and the billing system adds the tax itself.', 'zorderz' );
			case 'held':
				return __( 'Not available in Privacy View.', 'zorderz' );
			case 'no_customer':
				return __( 'It has no customer: add a name or an email address.', 'zorderz' );
			case 'refused':
				/* translators: %s: codes the billing system answered with */
				return '' !== $note ? sprintf( __( 'The billing system refused it (%s).', 'zorderz' ), $note ) : __( 'The billing system refused it.', 'zorderz' );
			case 'unclear':
				/* translators: %s: the number the estimate has in this app */
				return sprintf( __( 'The billing system did not answer clearly, so it may be there already: look for %s in its reference field.', 'zorderz' ), $note );
		}
		return __( 'The billing system did not answer.', 'zorderz' );
	}

	/**
	 * This estimate's customer in the billing system: { id, code, note, known: were they there before }; id '' when there is
	 * none, and nothing was made for the estimate then. A new one is made only when the billing system plainly does not have this email address; it counts
	 * for $uid's personal best (zdz_client_created).
	 */
	private static function customer_there( ZEST_Desk_Billing $books, array $estimate, int $uid ): array {
		$no   = static function ( string $code, string $note = '' ): array {
			return array( 'id' => '', 'code' => $code, 'note' => $note );
		};
		$yes  = static function ( string $id ): array {
			return array( 'id' => $id, 'code' => '', 'note' => '', 'known' => true );
		};
		$c    = is_array( $estimate['customer'] ?? null ) ? $estimate['customer'] : array();
		$pick = (string) preg_replace( '/\D/', '', (string) ( $estimate['billing_cust_id'] ?? ( $c['client_id'] ?? '' ) ) );
		if ( '' !== $pick ) {
			$st = $books->client_state( $pick );
			if ( 'none' !== $st['state'] ) {
				return 'found' === $st['state'] ? $yes( $pick ) : $no( 'no_answer' );
			}
		}
		$fields = self::client_fields( $estimate, $c );
		if ( '' !== $fields['email'] ) {
			$f = $books->find_client( $fields['email'] );
			if ( 'none' !== $f['state'] ) {
				return 'found' === $f['state'] ? $yes( (string) $f['id'] ) : $no( 'no_answer' );
			}
		}
		if ( '' === $fields['email'] . $fields['fname'] . $fields['lname'] . $fields['organization'] ) {
			return $no( 'no_customer' );
		}
		$id = $books->create_client( $fields );
		if ( '' !== $id ) {
			try {
				do_action( 'zdz_client_created', $uid, array( 'client_id' => $id, 'source' => 'estimate-creator' ) );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Estimates: a listener of zdz_client_created failed (' . get_class( $e ) . ').' );   // never the estimate's fault
			}
			return array( 'known' => false ) + $yes( $id );
		}
		return ZEST_Desk_Billing::OUTCOME_REFUSED === $books->last_outcome() ? $no( 'refused', $books->last_refusal_note() ) : $no( 'no_answer' );
	}

	/** An estimate's customer in the billing system's fields, as ZEST_Desk_Billing::create_client() takes them. */
	public static function client_fields( array $estimate, array $c ): array {
		$s = static function ( ...$from ): string {
			foreach ( $from as $v ) {
				if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
					return trim( (string) $v );
				}
			}
			return '';
		};
		$first = $s( $c['first_name'] ?? '' );
		$last  = $s( $c['last_name'] ?? '' );
		$org   = $s( $c['org'] ?? '', $c['company'] ?? '', $c['organization'] ?? '' );
		if ( '' === $first . $last ) {
			$words = (array) preg_split( '/\s+/u', $s( $c['name'] ?? '', $estimate['customer_name'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
			$first = (string) array_shift( $words );
			$last  = implode( ' ', $words );
		}
		$city  = $s( $c['city'] ?? '', $estimate['customer_city'] ?? '' );
		$phone = $s( $c['phone'] ?? '', $estimate['customer_phone'] ?? '' );
		$line2 = class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::get( 'estimate.client_phone_second_line', false );   // where some businesses keep the phone for their field staff
		return array(
			'fname'        => $first,
			'lname'        => $last,
			'organization' => $org,
			'email'        => self::clean_email( $s( $estimate['customer_email'] ?? '', $c['email'] ?? '' ) ),
			'mob_phone'    => $phone,
			'p_street'     => $s( $c['street'] ?? '', $c['address'] ?? '', $estimate['customer_street'] ?? '' ),
			'p_street2'    => $line2 && strlen( (string) preg_replace( '/\D/', '', $phone ) ) >= 7 ? $phone : '',
			'p_city'       => in_array( strtolower( $city ), array( 'unknown', '-' ), true ) ? '' : $city,
			'p_province'   => $s( $c['state'] ?? '', $estimate['customer_state'] ?? '' ),
			'p_code'       => $s( $c['zip'] ?? '', $estimate['customer_zip'] ?? '' ),
		);
	}

	private static function today(): string {
		$d = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : '';
		return preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $d ) ? $d : gmdate( 'Y-m-d' );
	}

	/** The app's lines as { name, description, quantity, unit_price }, with the tax they carry (ZEST_Tax); a line's note is in its description where the business prints notes. */
	private static function desk_lines( array $items ): array {
		$out = array();
		foreach ( $items as $li ) {
			if ( ! is_array( $li ) ) {
				continue;
			}
			$q     = $li['quantity'] ?? 1;
			$p     = $li['unit_price'] ?? 0;
			$out[] = array(
				'name'        => (string) ( $li['description'] ?? '' ),
				'description' => ZEST_Sizes::customer_text( $li ),
				'quantity'    => (string) ( is_numeric( $q ) ? 0 + $q : 1 ),
				'unit_price'  => number_format( is_numeric( $p ) ? (float) $p : 0.0, ! empty( $li['price_stands'] ) && is_numeric( $p ) && abs( round( (float) $p, 2 ) - (float) $p ) > 0.00001 ? 4 : 2, '.', '' ),   // (a price below a cent stands as it is)
			) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::marks( $li ) : array() );
		}
		return $out;
	}

	/**
	 * An estimate as it goes to the billing system: [ the estimate, its lines as ZEST_Desk_Billing::create_document() takes them ].
	 *
	 * @param array $estimate The estimate as the app has it.
	 * @param array $ctx      { initials, parenthetical, user_id, lines_stand: the business's own lines are among its lines }
	 */
	private static function paper( array $estimate, array $ctx ): array {
		/**
		 * A new estimate on its way to the billing system (gate codes sealed and cut, ZEST_Sealed).
		 *
		 * @param array $estimate The estimate as the app has it.
		 * @param array $ctx      { initials, parenthetical, user_id }
		 */
		$estimate = (array) apply_filters( 'zest_billing_outgoing_estimate', $estimate, $ctx );

		// No size where sizes are the team's, whoever wrote the lines; then the house style, on output only.
		$estimate['line_items'] = ZEST_Sizes::paper( (array) ( $estimate['line_items'] ?? array() ) );
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			$estimate = ZDZ_Doc_Conventions::apply_on_output( $estimate, $ctx );
		}
		return array( $estimate, self::desk_lines( (array) ( $estimate['line_items'] ?? array() ) ) );
	}

	/** What a new estimate would say in the billing system, for a copy of it kept elsewhere: { lines, notes, terms }. Asks nothing. */
	public static function as_sent( array $estimate, array $ctx = array() ): array {
		list( $estimate, $lines ) = self::paper( $estimate, $ctx );
		return array( 'lines' => $lines, 'notes' => self::notes_of( $estimate ), 'terms' => (string) ( $estimate['terms'] ?? '' ) );
	}

	/** Everything the customer reads in the notes: the estimate's own, then what the house style adds (who submitted it). */
	private static function notes_of( array $estimate ): string {
		$notes = rtrim( (string) ( $estimate['notes'] ?? '' ) );
		$house = trim( (string) ( $estimate['customer_notes'] ?? '' ) );
		if ( '' === $house || false !== strpos( $notes, $house ) ) {
			return $notes;
		}
		return class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_provenance_line( $house )
			? ZDZ_Doc_Conventions::merge_provenance( $notes, $house )
			: ( '' === $notes ? $house : $notes . "\n" . $house );
	}

	/* ─────────────────────────── a change to one ─────────────────────────── */

	/**
	 * Write an estimate's changed lines to the billing system, where the office may have worked on it as well. The document
	 * is read first, and only what this app changed is written:
	 *
	 *   lines   the new list, each line with the taxes it has there (ZEST_Line_Taxes): the app shows none, so it takes none
	 *           off; a line without a name keeps its words where they stand (ZEST_Whole_Lines);
	 *   notes   only lines of text the app added; what stands in the notes there stays;
	 *   date, reference, discount, terms   untouched.
	 *
	 * $ctx['base'] (base_of() of the document the change was worked out on): when the document has changed since, nothing is
	 * written. tax: what the person who made the change should be told of the taxes (ZEST_Line_Taxes::said()): 'check',
	 * 'unsure', 'gone', or 'none' when the document has no tax there and a new line would carry one here. Where the business
	 * has said what it charges, a new line gets its tax (ZEST_Tax). lines: what was written. found: the document, where the change
	 * was in it already (ZEST_Lost_Answer), perhaps beside somebody else's.
	 *
	 * One at a time per document, as "Edit lines" saves it (ZEST_Billing_View::save()): what is written over is what was just read.
	 *
	 * @param string $billing_doc_id provider estimate id.
	 * @param array  $estimate       { customer, line_items(model shape), notes, reference }
	 * @param array  $ctx            { initials, parenthetical, user_id, base, was_notes, locked (the caller holds the document's lock) }
	 * @return array{ ok:bool, id:string, number:string, tax:string, error:string }
	 */
	public static function update_estimate( string $billing_doc_id, array $estimate, array $ctx = array() ): array {
		global $wpdb;
		$lock = 'zest_bv_estimate_' . $billing_doc_id;
		$held = empty( $ctx['locked'] ) && '' !== trim( $billing_doc_id ) && self::is_configured() ? $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) : null;
		if ( null !== $held && '0' === (string) $held ) {
			return array( 'ok' => false, 'id' => $billing_doc_id, 'number' => '', 'tax' => '', 'error' => __( 'Someone is saving this document right now. Try again in a moment.', 'zorderz' ) );
		}
		try {
			return self::update_alone( $billing_doc_id, $estimate, $ctx );
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/** update_estimate(), while nobody else saves this document. */
	private static function update_alone( string $billing_doc_id, array $estimate, array $ctx ): array {
		$out = array( 'ok' => false, 'id' => (string) $billing_doc_id, 'number' => '', 'tax' => '', 'error' => '' );
		if ( ! self::is_configured() ) {
			$out['error'] = self::why_not_made( 'off', '' );
			return $out;
		}
		if ( self::held() ) {
			$out['error'] = self::why_not_made( 'held', '' );
			return $out;
		}
		if ( '' === trim( (string) $billing_doc_id ) ) {
			$out['error'] = 'No billing document id to update.';
			return $out;
		}
		$doc = ZEST_Billing_Doc::read( 'estimate', $billing_doc_id );
		if ( ! is_array( $doc ) || ! is_array( $doc['lines'] ?? null ) ) {
			$out['error'] = __( 'The billing system could not be read just now, so nothing was changed. Try again in a minute.', 'zorderz' );
			return $out;
		}
		if ( 0 !== (int) ( $doc['vis_state'] ?? 0 ) ) {
			$out['error'] = __( 'That document is archived or deleted in the billing system, so it cannot be changed here.', 'zorderz' );
			return $out;
		}
		$wish = ZEST_Lost_Answer::wish( $estimate['line_items'] ?? array(), $estimate['notes'] ?? '', $ctx['base'] ?? '' );
		if ( null !== ZEST_Lost_Answer::is_this( 'estimate', $billing_doc_id, $doc, $wish ) ) {   // pressed again after its answer was lost: it is made
			$batch = ZEST_Lost_Answer::batch( 'estimate', $billing_doc_id );
			ZEST_Lost_Answer::forget( 'estimate', $billing_doc_id );
			return array( 'ok' => true, 'number' => (string) ( $doc['estimate_number'] ?? '' ), 'lines' => $doc['lines'], 'found' => $doc, 'batch' => $batch ) + $out;
		}
		if ( '' !== (string) ( $ctx['base'] ?? '' ) && ! hash_equals( self::base_of( $doc ), (string) $ctx['base'] ) ) {
			$out['error'] = __( 'This estimate changed in the billing system since the change was worked out, so nothing was written. Ask for the change again.', 'zorderz' );
			return $out;
		}

		// No size where sizes are the team's; then the house style, on output only. It rounds what is new or changed: a line
		// that stands there keeps its price to the cent.
		$there                  = ZEST_Line_Edits::own_shape( $doc['lines'] );
		$estimate['line_items'] = ZEST_Chat_Lines::stands( ZEST_Sizes::paper( (array) ( $estimate['line_items'] ?? array() ) ), $there, ZEST_Sizes::paper( $there ) );
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			$estimate = ZDZ_Doc_Conventions::apply_on_output( $estimate, array( 'lines_stand' => true ) + $ctx );   // (its lines have the business's own, as the change was shown: ZEST_Dashboard::with_house())
		}
		$lines = ZEST_Whole_Lines::in_place( self::to_wire_lines( (array) ( $estimate['line_items'] ?? array() ), $doc ), $doc['lines'] );
		if ( ZEST_Whole_Lines::names_gone( $lines, $doc['lines'] ) ) {
			$out['error'] = ZEST_Whole_Lines::names_gone_words();
			return $out;
		}
		list( $lines, $how, $new, $came ) = self::carry_taxes( $lines, $doc['lines'] );
		if ( class_exists( 'ZEST_Tax' ) && ZEST_Tax::on() && ! ZEST_Tax::inside() ) {
			list( $lines, $look ) = ZEST_Tax::wire_new( $lines, $doc['lines'], $came );   // a reworded line has the tax it had there
			$other                = ZEST_Tax::other( $lines, array_diff( $new, $came ) );
			$how                  = $look || ( $other && ! ZEST_Line_Taxes::any( $doc['lines'] ) ) ? 'none' : ( 'unsure' === $how || $other ? $how : '' );
		}
		$out['tax'] = ZEST_Line_Taxes::after( $how, $doc['lines'], $lines );
		$fields = array( 'lines' => $lines );
		$notes  = self::notes_added( (string) ( $estimate['notes'] ?? '' ), (string) ( $ctx['was_notes'] ?? ( $estimate['notes'] ?? '' ) ), (string) ( $doc['notes'] ?? '' ) );
		if ( null !== $notes ) {
			$fields['notes'] = $notes;
		}
		// Every word is cut of gate codes on its way (zest_billing_outgoing), and the document keeps its date.
		$put = ZEST_Billing_Doc::put( 'estimate', $billing_doc_id, $fields, (string) ( $doc['create_date'] ?? '' ) );
		if ( empty( $put['ok'] ) ) {
			if ( ! empty( $put['unsure'] ) ) {
				ZEST_Lost_Answer::note( 'estimate', $billing_doc_id, $wish, $put['sent'], $doc, (string) ( $ctx['batch'] ?? '' ) );
				$out += array( 'unsure' => true, 'was' => $doc['lines'] );
			}
			$out['error'] = (string) $put['error'];
			return $out;
		}
		ZEST_Lost_Answer::forget( 'estimate', $billing_doc_id );
		$out['ok']     = true;
		$out['lines']  = $lines;
		$out['was']    = $doc['lines'];
		$out['number'] = (string) ( $put['doc']['estimate_number'] ?? ( $doc['estimate_number'] ?? '' ) );
		ZEST_Line_Taxes::tell( 'estimate', $out['number'], $out['tax'], $lines, $new );
		return $out;
	}

	/** What a document held when a change to it was worked out: its lines with their taxes, and its notes. */
	public static function base_of( array $doc ): string {
		$tax = array();
		foreach ( (array) ( $doc['lines'] ?? array() ) as $l ) {
			$tax[] = is_array( $l ) ? array_intersect_key( $l, array_flip( array( 'taxName1', 'taxAmount1', 'taxName2', 'taxAmount2' ) ) ) : array();
		}
		return substr( hash( 'sha256', ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) ( $doc['notes'] ?? '' ) ) . '|' . wp_json_encode( $tax ) ), 0, 24 );
	}

	/** The app's lines as the billing system takes them, in the document's own currency. */
	private static function to_wire_lines( array $items, array $doc ): array {
		$code  = '';
		$first = is_array( $doc['lines'][0] ?? null ) ? $doc['lines'][0] : array();
		foreach ( array( $doc['currency_code'] ?? '', $first['unit_cost']['code'] ?? '' ) as $c ) {
			$code = '' === $code && is_string( $c ) && 1 === preg_match( '/\A[A-Za-z]{3}\z/', $c ) ? $c : $code;
		}
		return array_map( static function ( $l ) use ( $code ) {
			return array(
				'type'        => 0,
				'name'        => $l['name'],
				'description' => $l['description'],
				'qty'         => $l['quantity'],
				'unit_cost'   => array( 'amount' => $l['unit_price'] ) + ( '' !== $code ? array( 'code' => $code ) : array() ),
			);
		}, self::desk_lines( $items ) );
	}

	/** The fields of a line the app never shows, so a change of its never loses them. */
	const LINE_KEEP = array( 'type', 'taxName1', 'taxAmount1', 'taxNumber1', 'taxName2', 'taxAmount2', 'taxNumber2', 'compounded_tax', 'expenseid' );

	/** Lines about to be written over $there, each with the taxes its line has in the document: ZEST_Line_Taxes::carry(). */
	public static function carry_taxes( array $lines, array $there ): array {
		return ZEST_Line_Taxes::carry( $lines, $there );
	}

	/** The lines of a change as update_estimate() would write them over $there, each with its taxes. Asks nothing. */
	public static function as_changed( array $items, array $there ): array {
		$got = self::carry_taxes( ZEST_Whole_Lines::in_place( self::to_wire_lines( ZEST_Sizes::paper( $items ), array( 'lines' => $there ) ), $there ), $there );
		return class_exists( 'ZEST_Tax' ) ? ZEST_Tax::wire_new( $got[0], $there, $got[3] ?? $got[2] )[0] : $got[0];
	}

	/** The document's notes with the lines of text this app added ($now against $was) on top; null when it added none. Pure. */
	public static function notes_added( string $now, string $was, string $there ): ?string {
		$split = static function ( string $s ): array {
			return array_map( 'trim', (array) preg_split( '/\r\n|\r|\n/', $s ) );
		};
		$known = array_merge( $split( $was ), $split( $there ) );
		$added = array_values( array_filter( $split( $now ), static function ( $l ) use ( $known ) { return '' !== $l && ! in_array( $l, $known, true ); } ) );
		return $added ? rtrim( implode( "\n", $added ) . "\n" . $there ) : null;
	}
}
