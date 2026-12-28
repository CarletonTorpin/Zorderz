<?php
/**
 * ZEST_History_FreshBooks - FreshBooks as the source of the sealed history (ZEST_History_Source): its documents' fields, its
 * lists, and the only addresses that are ever asked.
 *
 * It reads through the platform's connection as a reader (ZDZ_Core_FreshBooks::reader()): nothing but a GET leaves, and a
 * refused sign-in stays refused. Renewing it is the token service's alone: a refresh token is good for one use, and a
 * safety copy must never be the reason that every other app is signed out.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_History_FreshBooks implements ZEST_History_Source {

	/** One page of its estimates, one estimate, or one invoice; never a list of invoices, nor anything else. */
	const ONLY = '#^https://api\.freshbooks\.com/accounting/account/[^/?\#]+/(?:estimates/estimates(?:/\d{1,18})?|invoices/invoices/\d{1,18})(?:\?[^\#]*)?\z#';

	/** Its whole numbers for where an estimate and an invoice stand, for an answer that carries no word. */
	const ESTIMATE_STATUS = array( 1 => 'draft', 2 => 'sent', 3 => 'viewed', 4 => 'replied', 5 => 'accepted', 6 => 'invoiced' );
	const INVOICE_STATUS  = array( 0 => 'disputed', 1 => 'draft', 2 => 'sent', 3 => 'viewed', 4 => 'paid', 5 => 'autopaid', 6 => 'retry', 7 => 'failed', 8 => 'partial' );

	private $http;
	private $status    = 0;
	private $not_found = false;

	/** @param object|null $http Tests: a stand-in with exchange(), account() and document(). */
	public function __construct( $http = null ) {
		$this->http = is_object( $http ) ? $http : null;
	}

	/** Is FreshBooks connected here? */
	public static function connected(): bool {
		return class_exists( 'ZDZ_Core_FreshBooks' ) && method_exists( 'ZDZ_Core_FreshBooks', 'reader' ) && class_exists( 'ZEST_Desk_Billing_FreshBooks' ) && ZEST_Desk_Billing_FreshBooks::connected();
	}

	private function http() {
		if ( null === $this->http ) {
			$this->http = ( new ZDZ_Core_FreshBooks() )->reader();
		}
		return $this->http;
	}

	/* ─────────────────────────── what a document says ─────────────────────────── */

	public function id_of( string $kind, array $doc ): string {
		return self::id( $doc[ $kind . 'id' ] ?? ( $doc['id'] ?? '' ) );
	}

	public function stamp_of( array $doc ): string {
		return ZEST_History_Body::stamp( $doc['updated'] ?? '' );
	}

	public function deleted( array $doc ): bool {
		return is_numeric( $doc['vis_state'] ?? null ) && 1 === (int) $doc['vis_state'];
	}

	public function client_of( array $doc ): string {
		return self::id( $doc['customerid'] ?? '' );
	}

	public function read( string $kind, array $doc, ?array $sent = null ): array {
		$inv   = 'invoice' === $kind;
		$id    = $this->id_of( $kind, $doc );
		$stamp = $this->stamp_of( $doc );
		$num   = self::text( $doc[ $kind . '_number' ] ?? '' );
		if ( '' === $id ) {
			return ZEST_History_Body::no( 'no_id' );
		}
		if ( ZEST_Docs_Gate::is_temp_number( trim( $num ) ) ) {
			return ZEST_History_Body::no( 'temp_number', $id );   // the desk's own number: that document is in the desk's store
		}
		if ( '' === $stamp ) {
			return ZEST_History_Body::no( 'partial', $id );
		}
		$total = self::cents( $doc['amount'] ?? 0 );
		$raw   = $doc['lines'] ?? null;
		$grade = ZEST_History_Body::WHOLE;
		if ( ! is_array( $raw ) || ( array() === $raw && 0 !== $total ) ) {
			if ( ! is_array( $sent ) || array() === $sent ) {
				return ZEST_History_Body::no( 'partial', $id );
			}
			$raw   = $sent;
			$grade = ZEST_History_Body::SENT;
		}
		$lines = array();
		$sum   = 0;
		foreach ( array_filter( $raw, 'is_array' ) as $l ) {
			$line = self::line( $l );
			if ( null !== $line ) {
				$sum    += $line['amount_cents'];
				$lines[] = $line;
			}
		}
		// A second address line that is only a phone number is the phone, as everywhere these documents are shown.
		$line2 = trim( self::text( $doc['street2'] ?? '' ) );
		$phone = 1 === preg_match( '/^\+?[\d\s().-]{7,20}\z/', $line2 ) ? $line2 : '';
		$notes = self::text( $doc['notes'] ?? '' );
		$vis   = is_numeric( $doc['vis_state'] ?? null ) ? (int) $doc['vis_state'] : 0;
		return ZEST_History_Body::made( $kind, $id, $grade, $stamp, array(
			'number'            => $num,
			'client_id'         => $this->client_of( $doc ),
			'estimate_id'       => $inv ? self::id( $doc['estimateid'] ?? '' ) : '',
			'customer'          => ZEST_History_Body::customer( array(
				'first'   => $doc['fname'] ?? '',
				'last'    => $doc['lname'] ?? '',
				'company' => $doc['organization'] ?? '',
				'email'   => $doc['email'] ?? '',
				'phone'   => $phone,
				'street'  => $doc['street'] ?? '',
				'street2' => '' === $phone ? $line2 : '',
				'city'    => $doc['city'] ?? '',
				'state'   => $doc['province'] ?? '',
				'zip'     => $doc['code'] ?? '',
				'country' => $doc['country'] ?? '',
			) ),
			'lines'             => $lines,
			'notes'             => $notes,
			'terms'             => self::text( $doc['terms'] ?? '' ),
			'reference'         => self::text( $doc['po_number'] ?? '' ),
			'issued'            => ZEST_History_Body::day( $doc['create_date'] ?? '' ),
			'due'               => ZEST_History_Body::day( $doc['due_date'] ?? '' ),
			'paid_on'           => $inv ? ZEST_History_Body::day( $doc['date_paid'] ?? '' ) : '',
			'subtotal_cents'    => $sum,
			'amount_cents'      => $total,
			'discount_cents'    => abs( self::cents( $doc['discount_total'] ?? 0 ) ),
			'adjust_cents'      => $total - $sum,   // its tax, less its discount, as FreshBooks worked them out
			'paid_cents'        => self::cents( $doc['paid'] ?? 0 ),
			'outstanding_cents' => max( 0, self::cents( $doc['outstanding'] ?? 0 ) ),
			'status'            => self::word( $inv, $doc ),
			'vis_state'         => in_array( $vis, array( 1, 2 ), true ) ? $vis : 0,
			'currency'          => strtoupper( substr( (string) preg_replace( '/[^A-Za-z]/', '', self::text( $doc['currency_code'] ?? '' ) ), 0, 3 ) ),
			'codes'             => ZEST_History_Body::codes( $lines, $notes ),
		) );
	}

	/** One of its lines; null for one that says nothing (one without words that carries money is kept). */
	private static function line( array $l ): ?array {
		$name = self::text( $l['name'] ?? '' );
		$desc = self::text( $l['description'] ?? '' );
		$qty  = $l['qty'] ?? ( $l['quantity'] ?? null );
		$qty  = is_numeric( $qty ) ? (string) ( $qty + 0 ) : '1';
		$rate = self::cents( $l['unit_cost'] ?? 0 );
		$sum  = isset( $l['amount'] ) ? self::cents( $l['amount'] ) : (int) round( (float) $qty * $rate );
		if ( '' === trim( $name ) && '' === trim( $desc ) && 0 === $sum && 0 === $rate ) {
			return null;
		}
		$out = array( 'name' => $name, 'description' => $desc, 'qty' => $qty, 'rate_cents' => $rate, 'amount_cents' => $sum );
		$tax = array();
		foreach ( array( 1, 2 ) as $k ) {
			$n = trim( self::text( $l[ 'taxName' . $k ] ?? '' ) );
			$p = $l[ 'taxAmount' . $k ] ?? null;
			if ( '' !== $n && is_numeric( $p ) && 0.0 !== (float) $p ) {
				$tax[] = array( $n, (string) ( $p + 0 ) );
			}
		}
		return $tax ? $out + array( 'taxes' => $tax ) : $out;
	}

	/** Its own word for where a document stands, in lower case. */
	private static function word( bool $inv, array $doc ): string {
		foreach ( $inv ? array( 'v3_status', 'display_status' ) : array( 'ui_status', 'display_status', 'status' ) as $k ) {
			$w = is_string( $doc[ $k ] ?? null ) ? strtolower( trim( self::text( $doc[ $k ] ) ) ) : '';
			if ( '' !== $w && ! is_numeric( $w ) ) {
				return 'converted' === $w ? 'invoiced' : substr( $w, 0, 30 );
			}
		}
		$n = $doc['status'] ?? null;
		return is_numeric( $n ) ? (string) ( ( $inv ? self::INVOICE_STATUS : self::ESTIMATE_STATUS )[ (int) $n ] ?? '' ) : '';
	}

	private static function id( $v ): string {
		$s = is_int( $v ) || is_string( $v ) ? (string) $v : '';
		return 1 === preg_match( '/^[1-9]\d{0,17}\z/', $s ) ? $s : '';
	}

	/** Its money ({ amount, code } or a number) in whole hundredths. */
	private static function cents( $v ): int {
		$v = is_array( $v ) ? ( $v['amount'] ?? 0 ) : $v;
		return is_numeric( $v ) && abs( (float) $v ) < 1.0e13 ? (int) round( (float) $v * 100 ) : 0;
	}

	private static function text( $v ): string {
		return ZEST_History_Body::text( $v );
	}

	/* ─────────────────────────── reading it ─────────────────────────── */

	public function signed_in(): bool {
		return 'ok' === ( ZEST_Desk_Catchup::sign_in()['state'] ?? '' );
	}

	/** The ordinary list, then the archived one: the ordinary one leaves those out. */
	public function lists(): array {
		return array( 0, 2 );
	}

	public function per_page(): int {
		return 100;
	}

	public function page( string $from, string $to, int $page, int $list, int $seconds ): ?array {
		$this->status    = 0;
		$this->not_found = false;
		foreach ( array( $from, $to ) as $day ) {
			if ( '' === ZEST_History_Body::day( $day ) ) {
				return null;   // never a list without an end
			}
		}
		$ask = array( 'include[]' => 'lines', 'per_page' => $this->per_page(), 'page' => max( 1, $page ), 'search[date_min]' => $from, 'search[date_max]' => $to ) + ( $list > 0 ? array( 'search[vis_state]' => $list ) : array() );
		$r   = $this->http()->exchange( 'GET', '/accounting/account/' . rawurlencode( $this->http()->account() ) . '/estimates/estimates', $ask, null, $seconds );
		$ok  = 'answered' === $r['stage'] && 200 === (int) $r['code'];
		$res = $ok ? json_decode( (string) $r['body'], true ) : null;
		$res = is_array( $res ) ? ( $res['response']['result'] ?? null ) : null;
		if ( ! is_array( $res ) || ! is_array( $res['estimates'] ?? null ) ) {
			$this->status = $ok ? -1 : (int) $r['code'];
			return null;
		}
		return array( 'items' => array_values( array_filter( $res['estimates'], 'is_array' ) ), 'pages' => max( 1, (int) ( $res['pages'] ?? 1 ) ), 'total' => max( 0, (int) ( $res['total'] ?? 0 ) ) );
	}

	public function one( string $kind, string $id, int $seconds ): ?array {
		$r               = $this->http()->document( $kind, $id, $seconds );
		$this->not_found = 'none' === $r['state'];
		$this->status    = 'found' === $r['state'] ? 200 : ( 200 === $r['code'] ? -1 : (int) $r['code'] );
		return 'found' === $r['state'] ? $r['doc'] : null;
	}

	public function status(): int {
		return $this->status;
	}

	public function not_found(): bool {
		return $this->not_found;
	}

	public function may_ask( string $url ): bool {
		return 1 === preg_match( self::ONLY, $url );
	}

	/* ─────────────────────────── hearing of changes ─────────────────────────── */

	public function change( $url, $args, $response, int $max ): ?array {
		return ZDZ_Core_FreshBooks::change_of( $url, $args, $response, $max );
	}
}
