<?php
/**
 * ZEST_Desk_Estimates - the Document desk's part for an estimate that Estimates itself has: a document of the desk that
 * stands for an Estimates row while the billing system does not answer, or for good where there is none (ZEST_Away).
 *
 *   make_for_row()    its document, under the number the row carries; the same press again is the same document
 *   update_for_row()  the document as the row is now, while it can still be changed
 *   email_for_row()   the desk's own email to the customer, with everything Email refuses
 *   row_document()    one document as the store has it
 *
 * The row is what people work on; the document follows it. body.est = { row, sent, un, print, into } says so: which row it
 * stands for, whether the billing system may have it already, that it is nobody's yet, what of the row it holds
 * (ZEST_Away::print_of()), and the estimate of the billing system it changes.
 *
 * Nothing here ends a request: a refusal is an answer, { ok, code, message }.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** What the desk said to code that asked it from inside another request, in place of ending that request. */
final class ZEST_Desk_Said extends \Exception {
	/** @var bool */
	public $ok;
	/** @var array */
	public $data;

	public function __construct( bool $ok, array $data ) {
		parent::__construct( '' );
		$this->ok   = $ok;
		$this->data = $data;
	}
}

/** The desk's request, while Estimates asks it something: its nonce was checked by Estimates, its answer comes back as ZEST_Desk_Said. */
final class ZEST_Desk_Inside {
	public function nonce( string $action ): bool {
		return true;
	}

	public function reply( bool $ok, array $data, int $status = 200 ): void {
		throw new ZEST_Desk_Said( $ok, $data ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught in ask_inside(), never printed
	}
}

trait ZEST_Desk_Estimates {

	/** What a request made from inside Estimates sends, in place of the posted fields. null: an ordinary request. */
	private static $given = null;

	/** Run one of the desk's own answers for the signed-in person, from inside another request: { ok, code, message, data }. */
	private static function ask_inside( callable $do, array $fields ): array {
		$was_request   = self::$request;
		$was_given     = self::$given;
		self::$request = new ZEST_Desk_Inside();
		self::$given   = $fields;
		try {
			$do();
			$said = new ZEST_Desk_Said( false, array( 'message' => __( 'Something went wrong. Try again.', 'zorderz' ) ) );
		} catch ( ZEST_Desk_Said $e ) {
			$said = $e;
		} finally {
			self::$request = $was_request;
			self::$given   = $was_given;
		}
		return array( 'ok' => $said->ok, 'code' => (string) ( $said->data['code'] ?? '' ), 'message' => (string) ( $said->data['message'] ?? '' ), 'data' => $said->data );
	}

	private static function row_refusal( string $code, string $message ): array {
		return array( 'ok' => false, 'code' => $code, 'message' => $message, 'id' => '', 'version' => 0 );
	}

	/**
	 * The body of a document that stands for a row. $in: { number, issued, customer, lines [ { name, description, quantity,
	 * unit_price, tax? } ], notes, terms, reference, for (user id, 0 for its maker), client (its customer in the billing
	 * system), est }. Empty when a price or a quantity of a line cannot be read.
	 */
	private static function row_body( int $uid, array $in, array $was = array() ): array {
		$lines = array();
		foreach ( (array) ( $in['lines'] ?? array() ) as $l ) {
			$n    = is_numeric( $l['quantity'] ?? null ) ? (float) $l['quantity'] : null;
			$rate = ZEST_Docs_Gate::cents( (string) ( $l['unit_price'] ?? '0' ) );
			$qty  = rtrim( rtrim( number_format( abs( (float) $n ), 4, '.', '' ), '0' ), '.' );
			if ( null === $n || null === $rate || null === ZEST_Docs_Gate::line_cents( $qty, $rate ) ) {
				return array();
			}
			$lines[] = array( 'name' => (string) ( $l['name'] ?? '' ), 'description' => (string) ( $l['description'] ?? '' ), 'qty' => $qty, 'rate_cents' => $n < 0 ? -$rate : $rate )
				+ ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::marks( $l ) : array() );
		}
		$customer = array();
		foreach ( self::CUSTOMER_FIELDS as $k => $max ) {
			$customer[ $k ] = self::mb_cut( trim( (string) ( $in['customer'][ $k ] ?? ( $was['customer'][ $k ] ?? '' ) ) ), $max );
		}
		if ( '' === $customer['first'] . $customer['last'] ) {
			list( $customer['first'], $customer['last'] ) = self::split_name( $customer['name'] );
		}
		$customer['name'] = '' !== $customer['name'] ? $customer['name'] : ( '' !== $customer['company'] ? $customer['company'] : __( 'Customer', 'zorderz' ) );
		$for  = (int) ( $in['for'] ?? 0 );
		$body = array_merge( $was, array(
			'v'           => 1,
			'kind'        => 'estimate',
			'number'      => (string) $in['number'],
			'issued'      => null !== self::real_date( (string) ( $in['issued'] ?? '' ) ) ? (string) $in['issued'] : self::day(),
			'customer'    => $customer,
			'lines'       => $lines,
			'notes'       => (string) ( $in['notes'] ?? '' ),
			'terms'       => (string) ( $in['terms'] ?? '' ),
			'reference'   => (string) ( $in['reference'] ?? '' ),
			'from_fb'     => '',
			'from_number' => '',
			'made_by'     => is_array( $was['made_by'] ?? null ) ? $was['made_by'] : array( 'id' => $uid, 'name' => self::name_of( $uid ) ),
			'from_old'    => self::origin_seal( '', false ),
			'est'         => (array) $in['est'],
		) );
		unset( $body['for'], $body['fb_client'] );
		if ( $for > 0 || ! empty( $in['est']['un'] ) ) {
			$body['for'] = array( 'uid' => $for );   // 0: nobody's yet, which is not its maker's
		}
		if ( self::fb_id_ok( $in['client'] ?? '' ) ) {
			$body['fb_client'] = (string) $in['client'];
		}
		return $body;
	}

	/** What the store keeps beside the body: its total and the sealed label the lists read. */
	private static function row_columns( array $body ): array {
		return array(
			'total_cents' => self::doc_total( $body['lines'] ),
			'label'       => self::label_of( $body['customer'], (int) ( $body['for']['uid'] ?? 0 ), '', '' ),
			'body'        => ZEST_Docs_Gate::seal( $body ),
		);
	}

	/**
	 * A document of the desk for this row: { ok, code, message, id, version }. Asked again under the same number it answers
	 * the document that is there, brought up to date. code 'unreachable': the store gave no sure answer (nothing more is
	 * tried here; asking again is safe); 'number_taken': another document has the number.
	 */
	public static function make_for_row( int $uid, array $in ): array {
		if ( ! ZEST_Docs_Gate::configured() || ! ZEST_Docs_Gate::is_temp_number( $in['number'] ?? '' ) ) {
			return self::row_refusal( 'not_configured', '' );
		}
		$body = self::row_body( $uid, $in );
		if ( ! $body ) {
			return self::row_refusal( 'unreadable', __( 'A price or a quantity on it could not be read.', 'zorderz' ) );
		}
		$cols = self::row_columns( $body );
		if ( $cols['total_cents'] < 0 ) {
			return self::row_refusal( 'below_zero', __( 'The total is below zero. Check the discount.', 'zorderz' ) );
		}
		$args = array( 'kind' => 'estimate', 'number' => $body['number'], 'created_by' => $uid ) + $cols;
		$from = microtime( true );
		$r    = ZEST_Docs_Gate::call( 'doc.create', $args, 8 );
		if ( ZEST_Docs_Gate::maybe_saved( $r ) && microtime( true ) - $from < 3 ) {   // a store that hangs is not waited for twice: ZEST_Away::tend() asks again
			$r = ZEST_Docs_Gate::call( 'doc.create', $args, 8 );   // the same number: never a second one
		}
		if ( ! empty( $r['ok'] ) && 1 !== preg_match( self::ID_RE, (string) ( $r['result']['id'] ?? '' ) ) ) {
			return self::row_refusal( 'unreachable', '' );   // it does not say which document that is: asked again under the same number, it is found
		}
		if ( ! empty( $r['ok'] ) ) {
			self::log( $body['number'] . ' stands for estimate row ' . (int) $in['est']['row'] . '.' );
			return array( 'ok' => true, 'code' => '', 'message' => '', 'id' => (string) ( $r['result']['id'] ?? '' ), 'version' => 1 );
		}
		if ( 'number_taken' !== (string) ( $r['error'] ?? '' ) ) {
			return ZEST_Docs_Gate::maybe_saved( $r ) ? self::row_refusal( 'unreachable', '' ) : self::row_refusal( (string) ( $r['error'] ?? 'refused' ), (string) ( $r['message'] ?? '' ) );
		}
		list( $doc, $answered ) = self::find_number( $body['number'] );
		$there = $answered && null !== $doc ? self::row_document( (string) $doc['id'] ) : array( 'ok' => $answered, 'body' => null );
		if ( empty( $there['ok'] ) ) {
			return self::row_refusal( 'unreachable', '' );
		}
		if ( ! is_array( $there['body'] ) || (int) ( $there['body']['est']['row'] ?? 0 ) !== (int) $in['est']['row'] ) {
			return self::row_refusal( 'number_taken', '' );
		}
		if ( (string) ( $there['body']['est']['print'] ?? '' ) === (string) ( $in['est']['print'] ?? '' ) ) {
			return array( 'ok' => true, 'code' => '', 'message' => '', 'id' => (string) $doc['id'], 'version' => (int) ( $there['doc']['version'] ?? 1 ) );
		}
		return self::update_for_row( $uid, (string) $doc['id'], $in );
	}

	/** One document as the store has it: { ok, code, doc, body }. ok false: it could not be read (code 'not_found': there is none). */
	public static function row_document( string $id ): array {
		$none = array( 'ok' => false, 'code' => 'not_found', 'doc' => array(), 'body' => null );
		if ( ! preg_match( self::ID_RE, $id ) ) {
			return $none;
		}
		$g = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) );
		if ( empty( $g['ok'] ) || ! is_array( $g['result']['doc'] ?? null ) ) {
			return array( 'code' => (string) ( $g['error'] ?? 'unreachable' ) ) + $none;
		}
		return array( 'ok' => true, 'code' => '', 'doc' => $g['result']['doc'], 'body' => ZEST_Docs_Gate::unseal( (string) ( $g['result']['body'] ?? '' ) ) );
	}

	/**
	 * The document as the row is now: { ok, code, message, id, version }. code: approved (its customer approved it as it is),
	 * locked (it is on its way to the billing system, or an administrator looks at it), void, not_found, unreachable.
	 */
	public static function update_for_row( int $uid, string $id, array $in ): array {
		for ( $try = 0; $try < 3; $try++ ) {
			$now = self::row_document( $id );
			if ( ! $now['ok'] || ! is_array( $now['body'] ) ) {
				return self::row_refusal( $now['ok'] ? 'unreadable' : ( 'not_found' === $now['code'] ? 'not_found' : 'unreachable' ), '' );
			}
			if ( 'void' === (string) ( $now['doc']['status'] ?? '' ) ) {
				return self::row_refusal( 'void', '' );
			}
			if ( (string) ( $now['body']['est']['print'] ?? '-' ) === (string) ( $in['est']['print'] ?? '' ) ) {
				return array( 'ok' => true, 'code' => '', 'message' => '', 'id' => $id, 'version' => (int) ( $now['doc']['version'] ?? 1 ) );   // a change before this one, whose answer was lost
			}
			if ( self::approved( $now['doc'] ) || ! self::waits_here( $now['doc'] ) ) {
				return self::row_refusal( self::approved( $now['doc'] ) ? 'approved' : 'locked', '' );
			}
			$body = self::row_body( (int) ( $now['doc']['created_by'] ?? $uid ), array( 'issued' => (string) ( $now['body']['issued'] ?? '' ) ) + $in, $now['body'] );
			if ( ! $body ) {
				return self::row_refusal( 'unreadable', __( 'A price or a quantity on it could not be read.', 'zorderz' ) );
			}
			$body['edited_by'] = array( 'id' => $uid, 'name' => self::name_of( $uid ) );
			$cols              = self::row_columns( $body );
			if ( $cols['total_cents'] < 0 ) {
				return self::row_refusal( 'below_zero', __( 'The total is below zero. Check the discount.', 'zorderz' ) );
			}
			if ( ! self::old_link_off( $now['doc'], $now['body'], (string) ( $body['customer']['email'] ?? '' ), $uid ) ) {
				return self::row_refusal( 'unreachable', '' );
			}
			$base = (int) ( $now['doc']['version'] ?? 1 );
			$r    = ZEST_Docs_Gate::call( 'doc.update', array( 'id' => $id, 'base_version' => $base, 'updated_by' => $uid ) + $cols );
			if ( ! empty( $r['ok'] ) ) {
				return array( 'ok' => true, 'code' => '', 'message' => '', 'id' => $id, 'version' => (int) ( $r['result']['version'] ?? $base + 1 ) );
			}
			if ( 'changed' !== (string) ( $r['error'] ?? '' ) && ! ZEST_Docs_Gate::maybe_saved( $r ) ) {
				return self::row_refusal( (string) ( $r['error'] ?? 'refused' ), '' );
			}
		}
		return self::row_refusal( 'unreachable', '' );
	}

	/**
	 * The document emailed to its customer by the signed-in person, exactly as Email on the desk does it: its refusals, one
	 * press one email, their mailbox or the site's sender, the customer's own page. { ok, code, message, data }.
	 */
	public static function email_for_row( string $id, string $to, string $message = '' ): array {
		return self::ask_inside( array( __CLASS__, 'ajax_email' ), array( 'id' => $id, 'to' => $to, 'message' => $message ) );
	}

	/** The number people read on a document: its own; for a change of an estimate the billing system has, that estimate's. */
	private static function number_shown( array $row, array $body ): string {
		$num = self::of_estimates( $body ) ? (string) ( $body['est']['into']['num'] ?? '' ) : '';
		return '' !== $num ? $num : (string) ( $row['number'] ?? '' );
	}

	/** Does this document stand for an estimate of Estimates? It is changed there, and nowhere else. */
	private static function of_estimates( array $body ): bool {
		return is_array( $body['est'] ?? null ) && (int) ( $body['est']['row'] ?? 0 ) > 0;
	}
}
