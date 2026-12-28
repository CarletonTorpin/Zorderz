<?php
/**
 * ZEST_Crm_Lead - one estimate's lead in the CRM, asked for so that it is never made twice.
 *
 * A request whose answer is lost may still have been carried out. So every request here keeps how it ended
 * (ZDZ_Core_Nutshell::rpc_outcome()), and every step says which of three things is true: it was done, it clearly was not,
 * or nobody can tell.
 *
 *   contact()  the contact the lead goes on: the one the CRM knows by the customer's email address (a customer without one: by
 *              the name and the phone number, or the street), else a new one
 *   make()     a new lead on that contact, then its note
 *   find()     is there a lead for this number already (a make whose answer was lost)? Read from that contact's own leads
 *   people(), leads_of(), leads_about(), open_for(), read()   whose leads there are, for whoever has to find or choose one
 *   note()     a note on a lead
 *   number()   the lead's field for the estimate's number, where the business has named one
 *   move()     a lead to another stage, never back
 *   row()      Estimates' own row learns its lead, only while it has none
 *
 * The CRM's own names (the number field, the stage a new lead starts in, a pipeline per item) come from the CRM mappings
 * (filter zdz_crm_mappings, which ZEST_Crm_Lead_Settings answers). What is not named is not sent: the CRM's default stands.
 *
 * A lead's note opens with the measurement block's heading, which the prep app reads. Headings, labels, stamps and the
 * lines a later look-up reads are never translated. Gate codes are cut from every word that goes, a new contact's address and
 * phone included. Logs hold numbers, ids and statuses, never a customer's details.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Crm_Lead {

	const REQ_S     = 10;                  // one request's longest wait, in seconds
	const LEADS_MAX = 50;                  // how many leads of a contact a look-up reads
	const NAMES_MAX = 10;                  // how many contacts of one name are looked at
	const PEOPLE_MAX = 3;                  // of how many contacts open_for() reads the leads
	const TITLE_MAX = 100;                 // characters; the CRM refuses a longer title
	const STAGES    = 'zest_crm_stages';   // transient: the CRM's pipelines and their stages, kept an hour

	/** A lead that carries no number is this estimate's when it, and no other, was made this near the make's beginning. */
	const BEFORE_S = 600;
	const AFTER_S  = 900;

	/** The CRM's numbers for a lead's state: from here on it is closed (won, lost, cancelled). */
	const CLOSED = 10;

	/** The desk's own words in a lead's note, looked for again by find(). */
	const BY_DESK = '(Lead made by the Document desk';

	/** How a line this app logs on a lead begins: the prep app knows an app's line by it. */
	const STAMP = '[Zorderz Document desk] ';

	/** Tests: called in place of the half second between two tries of a note. */
	public static $pause = null;

	/* ------------------------------------------------------------------ asking */

	private static function crm() {
		$c = class_exists( 'ZEST_Nutshell' ) ? ZEST_Nutshell::client() : null;
		return is_object( $c ) && method_exists( $c, 'rpc_outcome' ) ? $c : null;
	}

	/** Is a CRM connected that says how each request ended? */
	public static function ready(): bool {
		return null !== self::crm();
	}

	private static function ask( string $method, array $params ): array {
		$none = array( 'ok' => false, 'result' => null, 'code' => 0, 'error' => '' );
		$crm  = self::crm();
		if ( null === $crm ) {
			return $none;
		}
		try {
			return (array) $crm->rpc_outcome( $method, $params, self::REQ_S ) + $none;
		} catch ( \Throwable $e ) {
			self::log( $method . ' stopped on ' . get_class( $e ) . '.' );
			return $none;   // it may have been carried out all the same
		}
	}

	/**
	 * Did the CRM itself say no, so that nothing was done? Only by its own words, on an answer that is no server error, no
	 * timeout and no "too many requests": each of those can come after the thing was done.
	 */
	private static function refused( array $r ): bool {
		return ! $r['ok'] && '' !== $r['error'] && $r['code'] >= 200 && $r['code'] < 500 && ! in_array( $r['code'], array( 401, 408, 429 ), true );
	}

	/** An id of the CRM's as text, '' when there is none. */
	public static function id( $v ): string {
		$v = is_int( $v ) || is_string( $v ) ? trim( (string) $v ) : '';
		return ctype_digit( $v ) && '' !== ltrim( $v, '0' ) ? $v : '';
	}

	private static function id_in( array $r ): string {
		return $r['ok'] && is_array( $r['result'] ) ? self::id( $r['result']['id'] ?? '' ) : '';
	}

	private static function log( string $words ): void {
		error_log( 'Zorderz Estimates (CRM lead): ' . $words );
	}

	/** A document number as it may stand in a log line. */
	private static function shown( string $number ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9\-]/', '', $number ), 0, 40 );
	}

	/** The CRM's own name or id for one of ours, '' when nobody named it. */
	private static function mapped( string $kind, string $id ): string {
		$map = (array) apply_filters( 'zdz_crm_mappings', array() );
		$v   = $map[ $kind ][ $id ]['external_id'] ?? '';
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/** The lead's custom field for the estimate's number, '' when the business has named none. */
	public static function number_field(): string {
		return self::mapped( 'custom_fields', 'billing_document_number' );
	}

	/* ------------------------------------------------------------------ the contact */

	/**
	 * The contact a lead goes on. The caller keeps its id before any lead is made, so that a lead whose answer was lost is
	 * looked for on that contact, never by an email address that may have been corrected since. '' when none was found or
	 * made: then no lead can be made either.
	 *
	 * @param array $customer { first_name, last_name, email, phone, street, city, state, zip }
	 */
	public static function contact( array $customer ): string {
		$email = trim( (string) ( $customer['email'] ?? '' ) );
		if ( '' !== $email ) {
			$r = self::ask( 'searchByEmail', array( 'emailAddressString' => $email ) );
			if ( ! $r['ok'] && '' === $r['error'] ) {
				self::log( 'the CRM did not say whether it knows this customer (status ' . $r['code'] . '); no contact was made.' );
				return '';   // one made now could be the customer's second
			}
			$id = self::first_contact( is_array( $r['result'] ) && is_array( $r['result']['contacts'] ?? null ) ? $r['result']['contacts'] : array() );
			if ( '' !== $id ) {
				return $id;
			}
		} else {
			$id = self::contact_by_name( $customer );
			if ( '' !== $id ) {
				return (string) $id;   // null, the CRM did not say: none is made
			}
		}
		$phone   = self::phone( (string) ( $customer['phone'] ?? '' ) );
		$r       = self::ask( 'newContact', array( 'contact' => self::contact_fields( $customer, $phone ) ) );
		$refused = '' !== $phone && ! $r['ok'] && false !== stripos( $r['error'], 'phone' );
		if ( $refused ) {
			$r = self::ask( 'newContact', array( 'contact' => self::contact_fields( $customer, '' ) ) );
		}
		$id = self::id_in( $r );
		if ( '' === $id ) {
			self::log( 'no contact was found or made (status ' . $r['code'] . ').' );
			return '';
		}
		if ( $refused ) {   // the number is kept where somebody can type it in
			self::ask( 'newNote', array( 'entity' => array( 'entityType' => 'Contacts', 'id' => (int) $id ), 'note' => self::clean( 'Phone (the CRM did not take it): ' . trim( (string) $customer['phone'] ) ) ) );
		}
		return $id;
	}

	/**
	 * A customer without an email address: the contact the CRM has under this very name with this phone number or, without a
	 * number, at this street. That also finds one that was made by a request whose answer was lost.
	 *
	 * @return string|null its id; '' there is none; null: the CRM did not say
	 */
	private static function contact_by_name( array $customer ): ?string {
		$name   = trim( self::clean( trim( (string) ( $customer['first_name'] ?? '' ) ) . ' ' . trim( (string) ( $customer['last_name'] ?? '' ) ) ) );
		$phone  = self::last_digits( self::phone( (string) ( $customer['phone'] ?? '' ) ) );
		$street = self::lower( self::clean( (string) ( $customer['street'] ?? '' ) ) );
		if ( '' === $name || '' === $phone . $street ) {
			return '';
		}
		$r = self::ask( 'searchContacts', array( 'string' => $name, 'limit' => self::NAMES_MAX ) );
		if ( ! $r['ok'] ) {
			self::log( 'the CRM did not say whether it knows this customer (status ' . $r['code'] . '); no contact was made.' );
			return null;
		}
		foreach ( array_slice( array_values( (array) $r['result'] ), 0, self::NAMES_MAX ) as $c ) {
			$id = is_array( $c ) ? self::id( $c['id'] ?? '' ) : '';
			if ( '' === $id || self::lower( self::name_of( $c['name'] ?? '' ) ) !== self::lower( $name ) ) {
				continue;
			}
			$g = self::ask( 'getContact', array( 'contactId' => (int) $id ) );
			if ( ! $g['ok'] || ! is_array( $g['result'] ) ) {
				self::log( 'contact ' . $id . ' could not be read (status ' . $g['code'] . '), and it may be this customer; no contact was made.' );
				return null;
			}
			$same = '' !== $phone
				? in_array( $phone, array_map( array( __CLASS__, 'last_digits' ), self::values( $g['result']['phone'] ?? array(), array( 'number', 'numberFormatted', 'E164' ) ) ), true )
				: in_array( $street, array_map( array( __CLASS__, 'lower' ), self::values( $g['result']['address'] ?? array(), array( 'address_1' ) ) ), true );
			if ( $same ) {
				return $id;
			}
		}
		return '';
	}

	/** A contact's phones or addresses as texts, however the CRM shapes them: texts, or records with one of these keys. */
	private static function values( $list, array $keys ): array {
		$out = array();
		foreach ( (array) $list as $v ) {
			$out = array_merge( $out, is_array( $v ) ? array_values( array_intersect_key( $v, array_flip( $keys ) ) ) : array( $v ) );
		}
		return array_map( 'strval', array_filter( $out, 'is_scalar' ) );
	}

	/** A contact's name as the CRM gives it: text, or { givenName, familyName, displayName }. */
	private static function name_of( $v ): string {
		$v = is_array( $v ) ? ( $v['displayName'] ?? trim( (string) ( $v['givenName'] ?? '' ) . ' ' . (string) ( $v['familyName'] ?? '' ) ) ) : $v;
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** One phone number, however it is written, by its last ten digits; '' for what is too short to be one. */
	private static function last_digits( string $number ): string {
		$d = substr( (string) preg_replace( '/\D/', '', $number ), -10 );
		return strlen( $d ) >= 7 ? $d : '';
	}

	/** Words compared: small letters, single spaces. */
	private static function lower( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/** The first of these contacts that has an id. */
	private static function first_contact( array $found ): string {
		foreach ( $found as $c ) {
			$id = is_array( $c ) ? self::id( $c['id'] ?? '' ) : '';
			if ( '' !== $id ) {
				return $id;
			}
		}
		return '';
	}

	/** What a new contact holds. Gate codes are cut: an address line is where one is written. Not from the email address, which only looks like one. */
	private static function contact_fields( array $c, string $phone ): array {
		$v = static function ( string $k ) use ( $c ): string {
			return trim( self::clean( (string) ( $c[ $k ] ?? '' ) ) );
		};
		$out   = array( 'name' => array( 'givenName' => $v( 'first_name' ), 'familyName' => $v( 'last_name' ) ) );
		$email = trim( (string) ( $c['email'] ?? '' ) );
		if ( '' !== $email ) {
			$out['email'] = array( array( 'address' => $email ) );
		}
		if ( '' !== $phone ) {
			$out['phone'] = array( array( 'number' => $phone ) );
		}
		if ( '' !== $v( 'street' ) . $v( 'city' ) ) {
			$out['address'] = array( array( 'address_1' => $v( 'street' ), 'city' => $v( 'city' ), 'state' => $v( 'state' ), 'postalCode' => $v( 'zip' ) ) );
		}
		return $out;
	}

	/** A phone number as the CRM takes one: its digits, a leading + kept; a North American one without its 1. A gate code beside it is no part of it. */
	private static function phone( string $raw ): string {
		$raw = trim( self::clean( $raw ) );
		$d   = (string) preg_replace( '/\D/', '', $raw );
		if ( '' === $d ) {
			return '';
		}
		$here = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::country() : 'US';
		if ( 11 === strlen( $d ) && '1' === $d[0] && in_array( $here, array( 'US', 'CA', 'PR' ), true ) ) {
			return substr( $d, 1 );
		}
		return ( '+' === $raw[0] ? '+' : '' ) . $d;
	}

	/* ------------------------------------------------------------------ the lead */

	/**
	 * A new lead, then its note. Asked for once. It is asked for again, without the number, only when the CRM plainly refused
	 * the number field's value (a desk number is letters and digits; a field may take digits only).
	 *
	 * @param array $lead { contact (id), number, customer (as contact() takes one), items [ { description, sub_description,
	 *                    quantity, unit_price, and where there are any: size (what was measured), note, team (what the
	 *                    customer never sees) } ], value (float), salesperson (name), line (where the lead comes from),
	 *                    photos (addresses that check who asks); text: the note itself, in place of the one made from these }
	 * @return array{state:string, lead_id:string} made (with its id, and noted: did the note go) | none (clearly nothing was made) | unclear (there may be one)
	 */
	public static function make( array $lead ): array {
		$contact = self::id( $lead['contact'] ?? '' );
		$number  = trim( (string) ( $lead['number'] ?? '' ) );
		$items   = array_values( array_filter( (array) ( $lead['items'] ?? array() ), 'is_array' ) );
		if ( '' === $contact || ! self::ready() ) {
			return array( 'state' => 'none', 'lead_id' => '' );
		}
		$value = max( 0.0, round( (float) ( $lead['value'] ?? 0 ), 2 ) );
		$new   = array( 'description' => self::title( (array) ( $lead['customer'] ?? array() ), $items ), 'contacts' => array( array( 'id' => (int) $contact ) ) );
		if ( $value > 0 ) {
			$new['value'] = self::amount( $value );
		}
		$new  += self::where( $items );
		$field = self::number_field();
		$with  = '' !== $field && '' !== $number ? $new + array( 'customFields' => array( $field => $number ) ) : $new;
		$r     = self::ask( 'newLead', array( 'lead' => $with ) );
		if ( ! $r['ok'] && isset( $with['customFields'] ) && ! ctype_digit( $number ) && self::refused( $r ) && self::names_field( $r['error'] ) ) {
			self::log( 'the CRM refused ' . self::shown( $number ) . ' in the lead\'s number field; the lead is asked for once more without it.' );
			$r = self::ask( 'newLead', array( 'lead' => $new ) );
		}
		$id = self::id_in( $r );
		if ( '' === $id ) {
			self::log( 'the lead for ' . self::shown( $number ) . ' was not plainly made (status ' . $r['code'] . '); there may be one.' );
			return array( 'state' => 'unclear', 'lead_id' => '' );
		}
		$own   = trim( (string) ( $lead['text'] ?? '' ) );
		$note  = '' !== $own ? $own : self::note_text( array( 'value' => $value, 'items' => $items ) + $lead );
		$noted = self::note( $id, $note );
		if ( ! $noted ) {
			null !== self::$pause ? call_user_func( self::$pause ) : usleep( 500000 );
			$noted = self::note( $id, $note );
			if ( ! $noted ) {
				self::log( 'lead ' . $id . ' was made for ' . self::shown( $number ) . ' without its note.' );
			}
		}
		return array( 'state' => 'made', 'lead_id' => $id, 'noted' => $noted );
	}

	/** Do the CRM's words name the number field? */
	private static function names_field( string $words ): bool {
		foreach ( class_exists( 'ZEST_Added_Measurements' ) ? ZEST_Added_Measurements::estimate_fields() : array( self::number_field() ) as $f ) {
			$parts = array_map( static function ( $p ) {
				return preg_quote( $p, '/' );
			}, (array) preg_split( '/\s+/u', trim( (string) $f ), -1, PREG_SPLIT_NO_EMPTY ) );
			if ( $parts && 1 === preg_match( '/' . implode( '\s*', $parts ) . '/iu', $words ) ) {
				return true;
			}
		}
		return false;
	}

	/** What an item is called in a title, and its item id in the catalog: [ id, words ]. */
	private static function called( array $item ): array {
		$name = self::one_line( (string) ( $item['description'] ?? '' ) );
		$hit  = class_exists( 'ZEST_Catalog' ) ? ZEST_Catalog::match( trim( $name . ' ' . self::one_line( (string) ( $item['sub_description'] ?? '' ) ) ) ) : null;
		$own  = is_array( $hit ) ? trim( (string) ( $hit['display_name'] ?? '' ) ) : '';
		return array( is_array( $hit ) ? (string) ( $hit['id'] ?? '' ) : '', '' !== $own ? $own : self::cut( $name, 40 ) );
	}

	/** The billed items by what they are called, the dearest first: words => { id, qty (whole ones, for the title), value }. Half a piece is half its price. */
	private static function kinds( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( self::is_metadata( $item ) || '' === trim( (string) ( $item['description'] ?? '' ) ) ) {
				continue;
			}
			list( $id, $words ) = self::called( $item );
			$qty                = is_numeric( $item['quantity'] ?? null ) ? (float) $item['quantity'] : 1.0;
			$out[ $words ]      = $out[ $words ] ?? array( 'id' => $id, 'qty' => 0, 'value' => 0.0 );
			$out[ $words ]['qty']   += max( 1, (int) $qty );
			$out[ $words ]['value'] += round( (float) ( $item['unit_price'] ?? 0 ) * $qty, 2 );
		}
		uasort( $out, static function ( $a, $b ) {
			return $b['value'] <=> $a['value'];
		} );
		return $out;
	}

	/** "Lamp & 2 Widget for Alex Example in Springfield": the two dearest things, whose and where. */
	public static function title( array $customer, array $items ): string {
		$what = array();
		foreach ( array_slice( self::kinds( $items ), 0, 2, true ) as $words => $k ) {
			$what[] = ( $k['qty'] > 1 ? $k['qty'] . ' ' : '' ) . $words;
		}
		$what = $what ? implode( ' & ', $what ) : __( 'Estimate', 'zorderz' );
		$name = self::one_line( trim( (string) ( $customer['first_name'] ?? '' ) ) . ' ' . trim( (string) ( $customer['last_name'] ?? '' ) ) );
		$city = self::one_line( (string) ( $customer['city'] ?? '' ) );
		if ( '' !== $name && '' !== $city ) {
			/* translators: a lead's title. 1: what is wanted, 2: the customer, 3: the town */
			$t = sprintf( __( '%1$s for %2$s in %3$s', 'zorderz' ), $what, $name, $city );
		} elseif ( '' !== $name ) {
			/* translators: a lead's title. 1: what is wanted, 2: the customer */
			$t = sprintf( __( '%1$s for %2$s', 'zorderz' ), $what, $name );
		} elseif ( '' !== $city ) {
			/* translators: a lead's title. 1: what is wanted, 2: the town */
			$t = sprintf( __( '%1$s in %2$s', 'zorderz' ), $what, $city );
		} else {
			$t = $what;
		}
		return self::cut( self::clean( $t ), self::TITLE_MAX );
	}

	/**
	 * Where a new lead starts: { stagesetId, milestone }, only what the business has named and the CRM knows. The pipeline is
	 * the dearest item's; the stage is looked for in that pipeline, else (no pipeline named) in all of them.
	 */
	private static function where( array $items ): array {
		$stage = self::mapped( 'milestones', 'new_estimate' );
		$pipe  = '';
		foreach ( self::kinds( $items ) as $k ) {
			$pipe = '' !== $k['id'] ? self::mapped( 'pipelines', $k['id'] ) : '';
			break;
		}
		if ( '' === $stage . $pipe ) {
			return array();
		}
		$out  = array();
		$all  = self::pipelines();
		$mine = '' !== $pipe ? self::pick( $all, $pipe ) : null;
		if ( '' !== $pipe && null === $mine ) {
			self::log( 'the CRM knows no pipeline of the name this site has for an item; its own default is used.' );
		}
		if ( null !== $mine ) {
			$out['stagesetId'] = (int) $mine['id'];
			$all               = array( $mine );
		}
		foreach ( '' !== $stage ? $all : array() as $p ) {
			$s = self::pick( $p['stages'], $stage, true );
			if ( null !== $s ) {
				$out['milestone'] = array( 'id' => (int) $s['id'] );
				break;
			}
		}
		return $out;
	}

	/** The one of these with that id or name (any case); with $whole false, else the first whose name holds it. */
	private static function pick( array $rows, string $asked, bool $whole = false ): ?array {
		foreach ( $rows as $r ) {
			if ( $r['id'] === $asked || 0 === strcasecmp( $r['name'], $asked ) ) {
				return $r;
			}
		}
		foreach ( $whole ? array() : $rows as $r ) {
			if ( false !== stripos( $r['name'], $asked ) ) {
				return $r;
			}
		}
		return null;
	}

	/** The pipeline a lead (as the CRM gives one) stands in: { id, name }, '' for what is not known. */
	public static function pipeline_of( array $lead ): array {
		$on = $lead['stageset'] ?? ( $lead['stagesetId'] ?? ( is_array( $lead['milestone'] ?? null ) ? ( $lead['milestone']['stagesetId'] ?? '' ) : '' ) );
		$id = self::id( (string) preg_replace( '/-stagesets\z/', '', is_array( $on ) ? (string) ( $on['id'] ?? '' ) : ( is_scalar( $on ) ? (string) $on : '' ) ) );
		if ( is_array( $on ) && '' !== trim( (string) ( $on['name'] ?? '' ) ) ) {
			return array( 'id' => $id, 'name' => trim( (string) $on['name'] ) );
		}
		foreach ( '' !== $id ? self::pipelines() : array() as $p ) {
			if ( $p['id'] === $id ) {
				return array( 'id' => $id, 'name' => $p['name'] );
			}
		}
		return array( 'id' => $id, 'name' => '' );
	}

	/** The CRM's pipelines: [ { id, name, stages: [ { id, name } ] } ], kept an hour; none when it did not answer. */
	private static function pipelines(): array {
		$kept = get_transient( self::STAGES );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		$r   = self::ask( 'findStagesets', array() );
		$row = static function ( $x ): array {
			return array( 'id' => is_array( $x ) ? self::id( $x['id'] ?? '' ) : '', 'name' => is_array( $x ) ? trim( (string) ( $x['name'] ?? '' ) ) : '' );
		};
		$out = array();
		foreach ( $r['ok'] && is_array( $r['result'] ) ? $r['result'] : array() as $p ) {
			$one = $row( $p );
			if ( '' === $one['id'] ) {
				continue;
			}
			$stages        = is_array( $p['milestones'] ?? null ) ? $p['milestones'] : (array) ( $p['stages'] ?? array() );
			$one['stages'] = array_values( array_filter( array_map( $row, $stages ), static function ( $s ) {
				return '' !== $s['id'];
			} ) );
			$out[]         = $one;
		}
		if ( $out ) {
			set_transient( self::STAGES, $out, HOUR_IN_SECONDS );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ is there one already */

	/**
	 * Is there a lead for $number already (a make whose answer was lost)? Read from the leads of the contact the make was
	 * given, each lead whole. It is this estimate's when its number field is $number, or a note names it: the line
	 * "Estimate #: <number>", or the desk's own line. A lead that was made but never got its note, its field empty, is told by
	 * its time: the only one of that contact, naming no estimate at all, made around $since.
	 *
	 * @param int $since when the make began (0: not known, then never by time)
	 * @return array{state:string, lead_id:string} found | none (clearly nothing) | error (it could not tell: make nothing)
	 */
	public static function find( string $contact_id, string $number, int $since = 0 ): array {
		$cannot  = array( 'state' => 'error', 'lead_id' => '' );
		$contact = self::id( $contact_id );
		$number  = trim( $number );
		if ( '' === $contact || '' === $number || ! class_exists( 'ZEST_Added_Measurements' ) ) {
			return $cannot;
		}
		$r = self::ask( 'findLeads', array(
			'query'          => array( 'contactId' => (int) $contact ),
			'orderBy'        => 'createdTime',
			'orderDirection' => 'DESC',
			'limit'          => self::LEADS_MAX,
			'stubResponses'  => false,
		) );
		if ( ! $r['ok'] || ! is_array( $r['result'] ) ) {
			self::log( 'the look-up for ' . self::shown( $number ) . ' could not read the leads of contact ' . $contact . ' (status ' . $r['code'] . ').' );
			return $cannot;
		}
		$fields = ZEST_Added_Measurements::estimate_fields();
		$n      = preg_quote( $number, '/' ) . '(?![.\/_-]?[0-9A-Za-z])';   // the number ends there: 1001 is neither 10012 nor 1001-2 nor 1001/26
		$line   = '/Estimate #:[ \t]*' . $n . '/';
		$own    = '/' . preg_quote( self::BY_DESK, '/' ) . '[^\n]*?(?<![0-9A-Za-z-])' . $n . '/';
		$bare   = array();
		foreach ( array_slice( array_values( $r['result'] ), 0, self::LEADS_MAX ) as $stub ) {
			$id = is_array( $stub ) ? self::id( $stub['id'] ?? '' ) : '';
			if ( '' === $id ) {
				continue;
			}
			$g    = self::ask( 'getLead', array( 'leadId' => (int) $id ) );
			$lead = $g['ok'] && is_array( $g['result'] ) ? $g['result'] : null;
			if ( null === $lead ) {
				self::log( 'the look-up for ' . self::shown( $number ) . ' could not read lead ' . $id . '; nothing is made on it.' );
				return $cannot;   // it may be the one
			}
			$field = ltrim( ZEST_Added_Measurements::lead_estimate_field( $lead, $fields ), '#' );
			if ( $field === $number ) {
				return array( 'state' => 'found', 'lead_id' => $id );
			}
			$named = false;
			foreach ( ZEST_Added_Measurements::lead_note_bodies( $lead ) as $body ) {
				if ( 1 === preg_match( $line, $body ) || 1 === preg_match( $own, $body ) ) {
					return array( 'state' => 'found', 'lead_id' => $id );
				}
				$named = $named || 1 === preg_match( '/Estimate #:[ \t]*\S|' . preg_quote( self::BY_DESK, '/' ) . '/', $body );
			}
			$made = self::made_at( $lead );
			if ( $since > 0 && '' === $field && ! $named && $made > 0 && $made >= $since - self::BEFORE_S && $made <= $since + self::AFTER_S ) {
				$bare[] = $id;
			}
		}
		if ( count( $bare ) > 1 ) {
			self::log( 'the look-up for ' . self::shown( $number ) . ' found ' . count( $bare ) . ' leads without a number made at that time; it cannot tell which.' );
			return $cannot;
		}
		if ( $bare ) {
			self::log( 'the look-up for ' . self::shown( $number ) . ' found lead ' . $bare[0] . ' by the time it was made.' );
			return array( 'state' => 'found', 'lead_id' => $bare[0] );
		}
		return array( 'state' => 'none', 'lead_id' => '' );
	}

	/* ------------------------------------------------------------------ whose leads there are */

	/** One lead, whole; false when the CRM has none of that id; null when it did not say. @return array|false|null */
	public static function read( string $lead_id ) {
		$id = self::id( $lead_id );
		$g  = '' !== $id ? self::ask( 'getLead', array( 'leadId' => (int) $id ) ) : array( 'ok' => true, 'result' => null );
		if ( $g['ok'] ) {
			return is_array( $g['result'] ) && $g['result'] ? $g['result'] : false;
		}
		return self::refused( $g ) ? false : null;
	}

	/**
	 * The contacts that are this customer beyond doubt: the one with their email address, and those with exactly their name:
	 * id => { how: email | name, name }. null: the CRM did not say.
	 */
	public static function people( string $email, string $name ): ?array {
		$out   = array();
		$email = trim( $email );
		$name  = trim( self::clean( $name ) );
		if ( '' !== $email ) {
			$r = self::ask( 'searchByEmail', array( 'emailAddressString' => $email ) );
			if ( ! $r['ok'] && ! self::refused( $r ) ) {
				return null;
			}
			foreach ( is_array( $r['result'] ) && is_array( $r['result']['contacts'] ?? null ) ? $r['result']['contacts'] : array() as $c ) {
				$id = is_array( $c ) ? self::id( $c['id'] ?? '' ) : '';
				if ( '' !== $id ) {
					$out[ $id ] = array( 'how' => 'email', 'name' => self::one_line( self::name_of( $c['name'] ?? '' ) ) );
					break;
				}
			}
		}
		if ( '' !== $name ) {
			$r = self::ask( 'searchContacts', array( 'string' => $name, 'limit' => self::NAMES_MAX ) );
			if ( ! $r['ok'] && ! self::refused( $r ) ) {
				return null;
			}
			foreach ( array_slice( array_values( (array) $r['result'] ), 0, self::NAMES_MAX ) as $c ) {
				$id = is_array( $c ) ? self::id( $c['id'] ?? '' ) : '';
				if ( '' !== $id && ! isset( $out[ $id ] ) && self::lower( self::name_of( $c['name'] ?? '' ) ) === self::lower( $name ) ) {
					$out[ $id ] = array( 'how' => 'name', 'name' => self::one_line( self::name_of( $c['name'] ?? '' ) ) );
				}
			}
		}
		return $out;
	}

	/** A contact's leads, the newest first: id => what the CRM calls it. null: the CRM did not say. */
	public static function leads_of( string $contact_id, int $most = 10 ): ?array {
		$id = self::id( $contact_id );
		return '' === $id ? array() : self::called_leads( self::ask( 'findLeads', array( 'query' => array( 'contactId' => (int) $id ), 'orderBy' => 'createdTime', 'orderDirection' => 'DESC', 'limit' => $most, 'stubResponses' => false ) ), $most );
	}

	/**
	 * What is still open in the CRM for this customer, the newest first: id => { words, made (a unix time, 0: not said), how: email |
	 * name (whom it was found by, as people() says) }. For whoever is about to add a lead. null: the CRM did not say.
	 */
	public static function open_for( string $email, string $name ): ?array {
		$people = self::people( $email, $name );
		if ( null === $people ) {
			return null;
		}
		$out = array();
		foreach ( array_slice( $people, 0, self::PEOPLE_MAX, true ) as $contact => $who ) {
			$r = self::ask( 'findLeads', array( 'query' => array( 'contactId' => (int) $contact ), 'orderBy' => 'createdTime', 'orderDirection' => 'DESC', 'limit' => self::NAMES_MAX, 'stubResponses' => false ) );
			if ( ! $r['ok'] && ! self::refused( $r ) ) {
				return null;
			}
			foreach ( is_array( $r['result'] ) ? $r['result'] : array() as $l ) {
				$id = is_array( $l ) ? self::id( $l['id'] ?? '' ) : '';
				if ( '' !== $id && self::is_open( $l ) ) {
					$out[ $id ] = $out[ $id ] ?? array( 'words' => self::lead_words( $l ), 'made' => self::made_at( $l ), 'how' => $who['how'] );
				}
			}
		}
		uasort( $out, static function ( $a, $b ) {
			return $b['made'] <=> $a['made'];
		} );
		return $out;
	}

	/** The leads the CRM's own search finds for these words, the same way. It looks everywhere, so what it finds is only a lead to read. */
	public static function leads_about( string $words, int $most = 10 ): ?array {
		return '' === trim( $words ) ? array() : self::called_leads( self::ask( 'searchLeads', array( 'string' => trim( $words ), 'limit' => $most ) ), $most );
	}

	private static function called_leads( array $r, int $most ): ?array {
		if ( ! $r['ok'] && ! self::refused( $r ) ) {
			return null;
		}
		$out = array();
		foreach ( is_array( $r['result'] ) ? $r['result'] : array() as $l ) {
			$id = is_array( $l ) ? self::id( $l['id'] ?? '' ) : '';
			if ( '' !== $id && count( $out ) < $most ) {
				$out[ $id ] = self::lead_words( $l );
			}
		}
		return $out;
	}

	/** What a lead is called: its description, else its name. */
	public static function lead_words( array $lead ): string {
		foreach ( array( 'description', 'name' ) as $k ) {
			$t = is_scalar( $lead[ $k ] ?? null ) ? self::cut( self::one_line( wp_strip_all_tags( (string) $lead[ $k ] ) ), self::TITLE_MAX ) : '';
			if ( '' !== $t ) {
				return $t;
			}
		}
		return '';
	}

	/**
	 * A contact as an estimate's customer: { name, first_name, last_name, email, phone, street, city, state, zip }. Empty when the
	 * CRM has none of that id, null when it did not say.
	 */
	public static function customer( string $contact_id ): ?array {
		$id = self::id( $contact_id );
		$g  = '' !== $id ? self::ask( 'getContact', array( 'contactId' => (int) $id ) ) : array( 'ok' => true, 'result' => null );
		if ( ! $g['ok'] ) {
			return self::refused( $g ) ? array() : null;
		}
		$c = is_array( $g['result'] ) ? $g['result'] : array();
		if ( ! $c ) {
			return array();
		}
		$first = static function ( $list, array $keys ): string {   // the CRM repeats the main one under its own key; that one first
			$list = is_array( $list ) ? $list : array( $list );
			$list = isset( $list['--primary'] ) ? array( $list['--primary'] ) + $list : $list;
			foreach ( $list as $v ) {
				foreach ( is_array( $v ) ? $keys : array( 0 ) as $k ) {
					$t = is_array( $v ) ? ( $v[ $k ] ?? '' ) : $v;
					$t = is_scalar( $t ) ? self::one_line( ltrim( trim( (string) $t ), "'" ) ) : '';   // "'555-0100": a number kept as text in a spreadsheet
					if ( '' !== $t ) {
						return $t;
					}
				}
			}
			return '';
		};
		$text  = static function ( $v ): string {
			return is_scalar( $v ) ? self::one_line( (string) $v ) : '';
		};
		$n     = is_array( $c['name'] ?? null ) ? $c['name'] : array();
		$name  = self::one_line( self::name_of( $c['name'] ?? '' ) );
		$given = array( $text( $n['givenName'] ?? '' ), $text( $n['familyName'] ?? '' ) );
		$given = '' !== $given[0] . $given[1] ? $given : explode( ' ', $name, 2 ) + array( '', '' );
		$at    = self::whole_address( $c['address'] ?? ( $c['addresses'] ?? array() ) );
		$part  = static function ( string $k ) use ( $at, $text ): string {
			return $text( $at[ $k ] ?? '' );
		};
		return array(
			'name'       => $name,
			'first_name' => $given[0],
			'last_name'  => $given[1],
			'email'      => $first( $c['email'] ?? ( $c['emails'] ?? array() ), array( 'address', 'value' ) ),
			'phone'      => $first( $c['phone'] ?? ( $c['phones'] ?? array() ), array( 'numberFormatted', 'number', 'E164' ) ),
			'street'     => trim( $part( 'address_1' ) . ' ' . $part( 'address_2' ) ),
			'city'       => $part( 'city' ),
			'state'      => $part( 'state' ),
			'zip'        => '' !== $part( 'postalCode' ) ? $part( 'postalCode' ) : $part( 'postal_code' ),
		);
	}

	/** The most complete of a contact's addresses: the first of several can be an empty shell. The main one, where two are alike. */
	private static function whole_address( $list ): array {
		$list = is_array( $list ) ? ( isset( $list['address_1'] ) || isset( $list['city'] ) ? array( $list ) : $list ) : array( $list );
		$best = array();
		$most = -1;
		foreach ( $list as $k => $a ) {
			$a    = is_array( $a ) ? $a : array( 'address_1' => $a );
			$has  = static function ( string $key, string $like ) use ( $a ): bool {
				return is_scalar( $a[ $key ] ?? null ) && 1 === preg_match( $like, (string) $a[ $key ] );
			};
			$full = ( $has( 'postalCode', '/\S/' ) || $has( 'postal_code', '/\S/' ) ? 8 : 0 ) + ( $has( 'city', '/\S/' ) ? 4 : 0 ) + ( $has( 'address_1', '/\p{L}/u' ) ? 2 : 0 ) + ( '--primary' === (string) $k ? 1 : 0 );
			if ( $full > $most ) {
				$most = $full;
				$best = $a;
			}
		}
		return $best;
	}

	/** Is it still open? A lead whose state the CRM does not give counts as open. */
	public static function is_open( array $lead ): bool {
		return ! is_numeric( $lead['status'] ?? null ) || (int) $lead['status'] < self::CLOSED;
	}

	/** Some of a lead's fields set anew, in one request with its revision: ok | same (they are so already) | refused | unclear. */
	public static function set( array $lead, array $fields ): string {
		$id  = self::id( $lead['id'] ?? '' );
		$rev = is_scalar( $lead['rev'] ?? null ) ? (string) $lead['rev'] : '';
		if ( '' === $id || '' === $rev ) {
			return 'refused';
		}
		foreach ( $fields as $k => $v ) {
			$now = $lead[ $k ] ?? null;
			if ( 'value' === $k ) {
				$same = is_array( $now ) && is_numeric( $now['amount'] ?? null ) && abs( (float) $now['amount'] - (float) $v['amount'] ) < 0.005;
			} elseif ( 'customFields' === $k ) {
				$same = ltrim( class_exists( 'ZEST_Added_Measurements' ) ? ZEST_Added_Measurements::lead_estimate_field( $lead, array_keys( $v ) ) : '', '#' ) === (string) reset( $v );
			} else {
				$same = is_scalar( $now ) && (string) $now === (string) $v;
			}
			if ( $same ) {
				unset( $fields[ $k ] );
			}
		}
		if ( ! $fields ) {
			return 'same';
		}
		$r = self::ask( 'editLead', array( 'leadId' => (int) $id, 'rev' => $rev, 'lead' => $fields ) );
		if ( ! $r['ok'] ) {
			self::log( 'lead ' . $id . ' was not plainly changed (status ' . $r['code'] . ').' );
		}
		return $r['ok'] ? 'ok' : ( self::refused( $r ) ? 'refused' : 'unclear' );
	}

	/** An amount as the CRM takes one. */
	public static function amount( float $value ): array {
		return array( 'amount' => round( $value, 2 ), 'currency' => class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD' );
	}

	/** When the CRM says a lead was made, as a unix time; 0 when it does not say. */
	public static function made_at( array $lead ): int {
		$t = $lead['createdTime'] ?? '';
		return is_numeric( $t ) ? (int) $t : ( is_string( $t ) && '' !== $t ? (int) strtotime( $t ) : 0 );
	}

	/* ------------------------------------------------------------------ what a lead is told */

	/** A note on a lead; true once the CRM took it. */
	public static function note( string $lead_id, string $text ): bool {
		$id   = self::id( $lead_id );
		$text = trim( self::clean( $text ) );
		if ( '' === $id || '' === $text ) {
			return false;
		}
		$r = self::ask( 'newNote', array( 'entity' => array( 'entityType' => 'Leads', 'id' => (int) $id ), 'note' => $text ) );
		if ( ! $r['ok'] ) {
			self::log( 'the note on lead ' . $id . ' did not go (status ' . $r['code'] . ').' );
		}
		return $r['ok'];
	}

	/** The estimate's number in the lead's own field; true once taken, or when the business has named no such field. */
	public static function number( string $lead_id, string $number ): bool {
		$field = self::number_field();
		$id    = self::id( $lead_id );
		if ( '' === $field ) {
			return true;
		}
		if ( '' === $id || '' === trim( $number ) ) {
			return false;
		}
		$g   = self::ask( 'getLead', array( 'leadId' => (int) $id ) );   // the CRM takes a change only with the lead's revision
		$rev = $g['ok'] && is_array( $g['result'] ) && is_scalar( $g['result']['rev'] ?? null ) ? (string) $g['result']['rev'] : '';
		$r   = '' !== $rev ? self::ask( 'editLead', array( 'leadId' => (int) $id, 'rev' => $rev, 'lead' => array( 'customFields' => array( $field => trim( $number ) ) ) ) ) : $g;
		$ok  = '' !== $rev && $r['ok'];
		if ( ! $ok ) {
			self::log( 'the number field of lead ' . $id . ' was not set (status ' . $r['code'] . ').' );
		}
		return $ok;
	}

	/**
	 * A lead moved to a stage, by the name (or id) it has in the CRM, looked for in the lead's own pipeline first: moved |
	 * there (it stands on it already) | past (it is further on in that pipeline, or closed: left as it is) | no_stage (the CRM
	 * knows none of that name) | error (not plainly done: look again).
	 *
	 * @return array{did:string, stage:string} stage: its name in the CRM
	 */
	public static function move( string $lead_id, string $stage ): array {
		$say = static function ( string $did, ?array $to = null ): array {
			return array( 'did' => $did, 'stage' => (string) ( $to['name'] ?? '' ) );
		};
		$id = self::id( $lead_id );
		$g  = '' !== $id && '' !== trim( $stage ) ? self::ask( 'getLead', array( 'leadId' => (int) $id ) ) : array( 'ok' => false );
		if ( ! $g['ok'] || ! is_array( $g['result'] ) || ! is_scalar( $g['result']['rev'] ?? null ) ) {
			return $say( 'error' );
		}
		$lead = $g['result'];
		$on   = is_array( $lead['milestone'] ?? null ) ? self::id( $lead['milestone']['id'] ?? '' ) : '';
		$all  = self::pipelines();
		if ( ! $all ) {
			return $say( 'error' );   // the CRM did not say what stages there are
		}
		$own  = self::id( $lead['stagesetId'] ?? ( is_array( $lead['milestone'] ?? null ) ? ( $lead['milestone']['stagesetId'] ?? '' ) : '' ) );
		$mine = null;
		foreach ( $all as $p ) {
			if ( ( '' !== $own && $p['id'] === $own ) || ( '' === $own && '' !== $on && in_array( $on, array_column( $p['stages'], 'id' ), true ) ) ) {
				$mine = $p;
				break;
			}
		}
		$to = null !== $mine ? self::pick( $mine['stages'], $stage, true ) : null;
		if ( null !== $to ) {
			$at = array_search( $on, array_column( $mine['stages'], 'id' ), true );
			if ( false !== $at && $at > array_search( $to['id'], array_column( $mine['stages'], 'id' ), true ) ) {
				return $say( 'past', $to );
			}
		}
		foreach ( null === $to ? $all : array() as $p ) {
			$to = $to ?? self::pick( $p['stages'], $stage, true );
		}
		if ( null === $to ) {
			return $say( 'no_stage' );
		}
		if ( $to['id'] === $on ) {
			return $say( 'there', $to );
		}
		if ( is_numeric( $lead['status'] ?? null ) && (int) $lead['status'] >= self::CLOSED ) {
			return $say( 'past', $to );
		}
		$r = self::ask( 'editLead', array( 'leadId' => (int) $id, 'rev' => (string) $lead['rev'], 'lead' => array( 'milestone' => array( 'id' => (int) $to['id'] ) ) ) );
		if ( ! $r['ok'] ) {
			self::log( 'lead ' . $id . ' was not plainly moved (status ' . $r['code'] . ').' );
		}
		return $say( $r['ok'] ? 'moved' : 'error', $to );
	}

	/** Does one of the lead's notes hold this line? null: the CRM did not say. */
	public static function has_line( string $lead_id, string $line ): ?bool {
		$id = self::id( $lead_id );
		$g  = '' !== $id ? self::ask( 'getLead', array( 'leadId' => (int) $id ) ) : array( 'ok' => false );
		if ( ! $g['ok'] || ! is_array( $g['result'] ) || ! class_exists( 'ZEST_Added_Measurements' ) ) {
			return null;
		}
		foreach ( ZEST_Added_Measurements::lead_note_bodies( $g['result'] ) as $body ) {
			if ( in_array( trim( $line ), array_map( 'trim', explode( "\n", (string) $body ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Estimates' own row learns its lead, only while it has none: set | had_same (that lead already) | had_other (another
	 * lead: left as it is) | error.
	 */
	public static function row( int $row_id, string $lead_id, string $contact_id ): string {
		global $wpdb;
		$lead = self::id( $lead_id );
		if ( $row_id <= 0 || '' === $lead ) {
			return 'error';
		}
		$t = ZEST_DB::estimates_table();
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET crm_lead_id = %s, crm_contact_id = %s WHERE id = %d AND ( crm_lead_id IS NULL OR crm_lead_id = '' )", $lead, self::id( $contact_id ), $row_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table
		if ( false === $n ) {
			self::log( 'estimate row ' . $row_id . ' did not take lead ' . $lead . ' (the database refused).' );
			return 'error';
		}
		if ( 1 === (int) $n ) {
			return 'set';
		}
		$have = trim( (string) $wpdb->get_var( $wpdb->prepare( "SELECT crm_lead_id FROM {$t} WHERE id = %d", $row_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table
		return '' === $have ? 'error' : ( $have === $lead ? 'had_same' : 'had_other' );
	}

	/* ------------------------------------------------------------------ words */

	/** Is this line about the job rather than a thing it bills: the location, the closing line? */
	private static function is_metadata( array $item ): bool {
		return (float) ( $item['unit_price'] ?? 0 ) <= 0 && class_exists( 'ZEST_Added_Measurements' ) && ZEST_Added_Measurements::is_metadata_line( $item );
	}

	/**
	 * A new lead's note: the measurement block's heading, whose it is, the estimate's number, then every line. One row per
	 * item, "N. <words> [<what was measured>] x <quantity>" with the multiplication sign, which the prep app counts: nothing
	 * else in the note has that sign, and a row holds no price. The price, the line's own note and the words for the team stand
	 * on lines of their own under it, indented.
	 */
	public static function note_text( array $lead ): string {
		$c   = (array) ( $lead['customer'] ?? array() );
		$v   = static function ( string $k ) use ( $c ): string {
			return self::one_line( (string) ( $c[ $k ] ?? '' ) );
		};
		$a   = defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER' ) : 'ZDZ Measurements';
		$b   = defined( 'ZPREP_CONTRACT_MEAS_MARKER2' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER2' ) : 'FULL MEASUREMENTS';
		$out = array( '=== ' . $a . ' - ' . $b . ' ===' );
		if ( '' !== trim( (string) ( $lead['line'] ?? '' ) ) ) {
			$out[] = self::one_line( (string) $lead['line'] );
		}
		$city = 0 !== strcasecmp( $v( 'city' ), $v( 'street' ) ) ? $v( 'city' ) : '';   // a street typed as the town too is said once
		$rows = array(
			'Customer:'       => trim( $v( 'first_name' ) . ' ' . $v( 'last_name' ) ),
			'Address:'        => '' !== $v( 'street' ) ? implode( ', ', array_filter( array( $v( 'street' ), $city, trim( $v( 'state' ) . ' ' . $v( 'zip' ) ) ), 'strlen' ) ) : '',
			'Phone:'          => $v( 'phone' ),
			'Email:'          => $v( 'email' ),
			'Estimate #:'     => self::one_line( (string) ( $lead['number'] ?? '' ) ),
			'Salesperson:'    => self::one_line( (string) ( $lead['salesperson'] ?? '' ) ),
			'Estimate total:' => (float) ( $lead['value'] ?? 0 ) > 0 ? self::money( (float) $lead['value'] ) : '',
			'Note written:'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		foreach ( $rows as $label => $words ) {
			if ( '' !== $words ) {
				$out[] = $label . ' ' . $words;
			}
		}
		$out[] = '';
		$out[] = '-- LINE ITEMS (with measurements) --';
		$n     = 0;
		foreach ( (array) ( $lead['items'] ?? array() ) as $item ) {
			$name = is_array( $item ) ? self::row_words( (string) ( $item['description'] ?? '' ) ) : '';
			$more = is_array( $item ) ? self::row_words( (string) ( $item['sub_description'] ?? '' ) ) : '';
			if ( '' === $name . $more ) {
				continue;
			}
			$words = trim( $name . ( '' !== $name && '' !== $more ? ' - ' : '' ) . $more );
			if ( self::is_metadata( $item ) ) {
				$out[] = '* ' . $words;
				continue;
			}
			$qty   = $item['quantity'] ?? 1;
			$price = (float) ( $item['unit_price'] ?? 0 );
			$size  = self::row_words( (string) ( $item['size'] ?? '' ) );
			$out[] = ( ++$n ) . '. ' . $words . ( '' !== $size ? ' [' . $size . ']' : '' ) . " \u{00D7} " . ( is_numeric( $qty ) ? $qty + 0 : 1 );
			if ( abs( $price ) >= 0.005 ) {
				$out[] = '   Price: ' . self::money( $price ) . ' each';
			}
			foreach ( array( 'note' => '   Note: ', 'team' => '   Team: ' ) as $k => $label ) {
				$more = self::row_words( (string) ( $item[ $k ] ?? '' ) );
				if ( '' !== $more ) {
					$out[] = $label . $more;
				}
			}
		}
		return implode( "\n", array_merge( $out, ZEST_Added_Measurements::photo_lines( (array) ( $lead['photos'] ?? array() ) ) ) );
	}

	/**
	 * A line's words as a row holds them: no size bracket of its own making, no count sign, no money. Gate codes are cut here,
	 * before the count stands behind the words: with it, a code at their end would read as a size.
	 */
	private static function row_words( string $text ): string {
		return self::one_line( strtr( ZEST_Added_Measurements::strip_money( self::clean( $text ) ), array( '[' => '(', ']' => ')' ) ) );
	}

	private static function one_line( string $text ): string {
		return ZEST_Added_Measurements::one_line( $text );
	}

	private static function money( float $amount ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( $amount ) : '$' . number_format( $amount, 2 );
	}

	private static function cut( string $text, int $max ): string {
		return function_exists( 'mb_substr' ) ? ( mb_strlen( $text, 'UTF-8' ) > $max ? rtrim( mb_substr( $text, 0, $max - 3, 'UTF-8' ) ) . '...' : $text ) : ( strlen( $text ) > $max ? substr( $text, 0, $max - 3 ) . '...' : $text );
	}

	/** Words leaving for the CRM: gate codes cut, and what travels badly taken out. */
	private static function clean( string $text ): string {
		$text = class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::cut( $text ) : $text;
		return class_exists( 'ZDZ_Answer_Authority' ) && method_exists( 'ZDZ_Answer_Authority', 'sanitize_outbound' ) ? (string) ZDZ_Answer_Authority::sanitize_outbound( $text ) : $text;
	}
}
