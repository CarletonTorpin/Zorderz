<?php
/**
 * FreshBooks REST client for the invoicing module (pay-link injection).
 *
 * This app keeps its own FreshBooks connection (credentials and token) and does
 * not read the theme's shared FreshBooks account: refreshing one never locks the
 * other out (ZIC_FreshBooks_OAuth).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 3 ) . '/invoice-lines.php';

class ZIC_FreshBooks {

	const API_BASE = 'https://api.freshbooks.com';

	public static function account_id() {
		return (string) get_option( 'zic_freshbooks_account_id', '' );
	}

	public static function token() {
		if ( class_exists( 'ZIC_FreshBooks_OAuth' ) ) {
			return ZIC_FreshBooks_OAuth::live_token();
		}
		return get_option( 'zic_freshbooks_token', '' );
	}

	public static function is_ready() {
		return self::account_id() && self::token();
	}

	/** Words that do not tell one name from another: a firm's, and with them a person's. */
	const FIRM    = array( 'the', 'llc', 'inc', 'co', 'corp', 'ltd', 'limited', 'plc', 'gmbh', 'pty' );
	const NO_NAME = array( 'the', 'llc', 'inc', 'co', 'corp', 'ltd', 'limited', 'plc', 'gmbh', 'pty', 'and', 'mr', 'mrs', 'ms', 'dr' );

	public static function no_number(): string {
		return __( 'That is not an invoice number. Type it as it is printed on the invoice, such as 1001.', 'zorderz' );
	}

	/** An invoice's number as somebody typed it (" #1001"), in capital letters; '' when it is none. */
	public static function number( $typed ): string {
		$n = strtoupper( ltrim( trim( is_scalar( $typed ) ? (string) $typed : '' ), '# ' ) );
		return 1 === preg_match( '/\A[A-Z0-9][A-Z0-9 ._\/-]{0,39}\z/', $n ) && 1 === preg_match( '/[1-9]/', $n ) ? $n : '';
	}

	/** The same without the zeros before it: "0001001" and "1001" are one number. */
	public static function bare( $typed ): string {
		return ltrim( self::number( $typed ), '0' );
	}

	/**
	 * The invoice a person means by the number printed on it (FreshBooks may keep "1001" as "0001001"). Deleted invoices
	 * are passed over, archived ones refused.
	 *
	 * @return array|WP_Error the invoice as FreshBooks has it, with its lines; the error's words are for the page. Codes:
	 *   fb_number, fb_off (not connected), fb_down (no answer), fb_many, fb_archived, fb_none
	 */
	public static function find_invoice( $typed ) {
		$number = self::number( $typed );
		if ( '' === $number ) {
			return new WP_Error( 'fb_number', self::no_number() );
		}
		if ( ! self::is_ready() ) {
			return new WP_Error( 'fb_off', __( 'FreshBooks is not connected here (Invoices, Settings), so the invoice could not be looked up.', 'zorderz' ) );
		}
		$tries = array( $number );
		if ( ctype_digit( $number ) ) {
			$tries[] = ltrim( $number, '0' );
			$tries[] = str_pad( ltrim( $number, '0' ), 7, '0', STR_PAD_LEFT );
		}
		$archived = false;
		foreach ( array_unique( $tries ) as $try ) {
			$r    = self::request( 'GET', self::path() . '?search[invoice_number]=' . rawurlencode( $try ) . '&include[]=lines&per_page=25' );
			$list = is_wp_error( $r ) ? null : ( $r['response']['result']['invoices'] ?? null );
			if ( ! is_array( $list ) ) {
				return self::down( $r, 'look', __( 'so the invoice could not be looked up', 'zorderz' ) );
			}
			$hits = array_values( array_filter( $list, static function ( $d ) use ( $number ) {
				return is_array( $d ) && 1 !== (int) ( $d['vis_state'] ?? 0 ) && ltrim( strtoupper( trim( (string) ( $d['invoice_number'] ?? '' ) ) ), '0' ) === ltrim( $number, '0' );
			} ) );
			$live = array_values( array_filter( $hits, static function ( $d ) {
				return 0 === (int) ( $d['vis_state'] ?? 0 );
			} ) );
			if ( count( $live ) > 1 ) {
				/* translators: %s: an invoice's number */
				return new WP_Error( 'fb_many', sprintf( __( 'FreshBooks has more than one invoice with the number %s.', 'zorderz' ), $number ) );
			}
			if ( $live ) {
				return $live[0];
			}
			$archived = $archived || $hits;
		}
		return $archived
			/* translators: %s: an invoice's number */
			? new WP_Error( 'fb_archived', sprintf( __( 'Invoice %s is archived in FreshBooks. Take it out of the archive there first.', 'zorderz' ), ltrim( $number, '0' ) ) )
			/* translators: %s: an invoice's number */
			: new WP_Error( 'fb_none', sprintf( __( 'FreshBooks has no invoice with the number %s.', 'zorderz' ), $number ) );
	}

	/** Its id in FreshBooks, 0 when it does not say. */
	public static function id_of( array $doc ): int {
		return (int) ( $doc['id'] ?? $doc['invoiceid'] ?? 0 );
	}

	/** Its number as people say it, without zeros before it. */
	public static function number_of( array $doc ): string {
		return ltrim( (string) ( $doc['invoice_number'] ?? '' ), '0' );
	}

	/**
	 * A pay link is one customer's, so it goes only on that customer's own invoice. The name typed has to be the invoice's:
	 * two words of it at least, in any order, or the whole of it when it is one word. Or the email is the customer's in
	 * FreshBooks. A name that fits is enough also when the email differs: people have two.
	 *
	 * @return true|WP_Error codes: fb_other (another customer), or down()'s
	 */
	public static function same_customer( array $doc, $name, $email ) {
		$theirs = array_values( array_filter( array( trim( ( $doc['fname'] ?? '' ) . ' ' . ( $doc['lname'] ?? '' ) ), trim( (string) ( $doc['organization'] ?? '' ) ) ), 'strlen' ) );
		foreach ( $theirs as $t ) {
			if ( self::same_name( $t, (string) $name ) ) {
				return true;
			}
		}
		$email = strtolower( trim( (string) $email ) );
		$cid   = (int) ( $doc['customerid'] ?? 0 );
		if ( '' !== $email && $cid > 0 ) {
			$r = self::request( 'GET', '/accounting/account/' . rawurlencode( self::account_id() ) . '/users/clients/' . $cid );
			if ( is_wp_error( $r ) ) {
				return self::down( $r, 'customer', __( 'so the invoice\'s customer could not be checked', 'zorderz' ) );
			}
			if ( strtolower( trim( (string) ( $r['response']['result']['client']['email'] ?? '' ) ) ) === $email ) {
				return true;
			}
		}
		return new WP_Error( 'fb_other', sprintf(
			/* translators: 1: an invoice's number, 2: whose invoice it is, 3: the name that was typed */
			__( 'Invoice %1$s in FreshBooks is for %2$s, not for %3$s. Check the number, or the client\'s name and email.', 'zorderz' ),
			self::number_of( $doc ),
			$theirs ? $theirs[0] : __( 'a customer without a name', 'zorderz' ),
			trim( (string) $name )
		) );
	}

	/** Are these two names one person's or one firm's? "Example, Morgan" and "Mr. Morgan Example" are; "Mrs. Example" and "Dr. Example" are not known to be. */
	public static function same_name( string $a, string $b ): bool {
		$x = self::name_words( $a, self::NO_NAME );
		$y = self::name_words( $b, self::NO_NAME );
		if ( ! $x || ! $y ) {
			return false;
		}
		return self::name_words( $a, self::FIRM ) === self::name_words( $b, self::FIRM )
			|| count( array_intersect( $x, $y ) ) >= max( 2, min( count( $x ), count( $y ) ) );
	}

	/** A name as its words, sorted, without those of $drop. */
	private static function name_words( string $name, array $drop ): array {
		$s = str_replace( array( "'", "\u{2019}" ), '', mb_strtolower( function_exists( 'remove_accents' ) ? remove_accents( $name ) : $name ) );
		$w = array_values( array_unique( array_diff( preg_split( '/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY ) ?: array(), $drop ) ) );
		sort( $w );
		return $w;
	}

	/**
	 * Put the pay link on an invoice as one more line, or in the place of an earlier pay link's. FreshBooks takes the lines
	 * of a write as the whole list, so every other line goes back as it was (ZDZ_Invoice_Lines), and what was saved is
	 * compared with what was there: each line, how many, the total, and the date.
	 *
	 * @return array|WP_Error what the invoice is: number, lines (how many, without ours), total, currency, paid (FreshBooks
	 *   has it as paid), moved (the link took an earlier one's place), already (it was there). Error codes: fb_off, fb_down,
	 *   fb_no (nothing was changed), fb_late (nothing is changed yet), fb_unsure and fb_changed (a person has to look)
	 */
	public static function append_pay_link( $fb_invoice_id, $pay_url ) {
		$id = (int) $fb_invoice_id;
		if ( ! self::is_ready() || $id <= 0 ) {
			return new WP_Error( 'fb_off', __( 'FreshBooks is not connected here (Invoices, Settings).', 'zorderz' ) );
		}
		$r   = null;
		$was = self::read( $id, $r );
		if ( ! $was ) {
			return self::down( $r, 'read', __( 'so nothing on the invoice was changed', 'zorderz' ) );
		}
		$ours   = array( __CLASS__, 'is_pay_line' );
		$theirs = ZDZ_Invoice_Lines::theirs( $was, $ours );
		$mine   = count( $was['lines'] ) - count( $theirs );
		$total  = (float) ZDZ_Invoice_Lines::total( $was );
		$is     = array(
			'number'   => self::number_of( $was ),
			'lines'    => count( $theirs ),
			'total'    => $total,
			'currency' => self::currency( $was ),
			'paid'     => $total > 0 && isset( $was['outstanding']['amount'] ) && (float) $was['outstanding']['amount'] <= 0.0,
			'moved'    => $mine > 0,
			'already'  => false,
		);
		if ( 1 === $mine && self::has_link( $was, $pay_url ) ) {
			return array( 'already' => true, 'moved' => false ) + $is;
		}
		if ( ZDZ_Invoice_Lines::tied( $theirs ) ) {
			return new WP_Error( 'fb_no', __( 'One of its lines belongs to a project, to hours, or to a retainer. This app cannot write such a line back whole, so nothing on the invoice was changed.', 'zorderz' ) );
		}
		$pay   = array(
			'type'        => 0,
			'name'        => __( 'Pay online', 'zorderz' ),
			'description' => self::pay_words()[0] . ' ' . $pay_url,
			'qty'         => '0',
			'unit_cost'   => array( 'amount' => '0.00', 'code' => $is['currency'] ),
		);
		$lines = array();
		foreach ( $was['lines'] as $l ) {
			if ( ! self::is_pay_line( $l ) ) {
				$lines[] = ZDZ_Invoice_Lines::to_send( $l );
				continue;
			}
			if ( $pay ) {   // where the earlier link stood; a second one of ours goes
				$lines[] = isset( $l['lineid'] ) ? array( 'lineid' => $l['lineid'] ) + $pay : $pay;
			}
			$pay = null;
		}
		if ( $pay ) {
			$lines[] = $pay;
		}
		$fields = array( 'lines' => $lines );
		if ( '' !== ZDZ_Invoice_Lines::date( $was ) ) {
			$fields['create_date'] = ZDZ_Invoice_Lines::date( $was );   // a write without it can move an invoice's date to today
		}
		$r   = self::request( 'PUT', self::path( $id ), array( 'invoice' => $fields ) );
		$now = is_wp_error( $r ) ? null : ( $r['response']['result']['invoice'] ?? null );
		if ( ! self::is_whole( $now ) || ! $now['lines'] ) {
			$now = self::read( $id );   // no answer, or one without its lines: look
		}
		if ( ! $now ) {
			/* translators: 1: an invoice's number, 2: "2 lines and a total of $1,000.00" */
			return self::noted( 'fb_unsure', sprintf( __( 'FreshBooks stopped answering while the link was being added. Open invoice %1$s in FreshBooks and check it: it had %2$s.', 'zorderz' ), $is['number'], self::told( $is ) ) );
		}
		$other = ZDZ_Invoice_Lines::changed( $was, $now, $ours );
		if ( $other ) {
			/* translators: 1: an invoice's number, 2: what is not as it was */
			return self::noted( 'fb_changed', sprintf( __( 'Open invoice %1$s in FreshBooks and check it now: %2$s.', 'zorderz' ), $is['number'], self::changed_words( $other, $is['currency'] ) ) );
		}
		if ( self::has_link( $now, $pay_url ) ) {
			return $is;
		}
		$http = is_wp_error( $r ) ? self::status_of( $r ) : 200;
		if ( 0 === $http || $http >= 500 ) {
			/* translators: %s: an invoice's number */
			return self::noted( 'fb_late', sprintf( __( 'FreshBooks did not answer in time. The line is not on the invoice now, and nothing else on it was changed, but FreshBooks may still add it: look at invoice %s there in a few minutes.', 'zorderz' ), $is['number'] ) );
		}
		return self::noted( 'fb_no', __( 'FreshBooks did not take the line, so nothing on the invoice was changed.', 'zorderz' ) );
	}

	/** "2 lines and a total of $1,000.00" */
	public static function told( array $is ): string {
		return sprintf(
			/* translators: 1: how many lines, 2: an amount of money */
			_n( '%1$d line and a total of %2$s', '%1$d lines and a total of %2$s', (int) $is['lines'], 'zorderz' ),
			(int) $is['lines'],
			ZIC_Money::text( (int) round( 100 * (float) $is['total'] ), $is['currency'] )
		);
	}

	private static function changed_words( array $other, string $currency ): string {
		$out = array();
		if ( isset( $other['lines'] ) ) {
			$out[] = sprintf(
				/* translators: 1 and 2: "2 lines and a total of $1,000.00", before and after */
				__( 'it had %1$s, and after the link was added FreshBooks says %2$s', 'zorderz' ),
				self::told( array( 'lines' => $other['lines'][0], 'total' => $other['total'][0], 'currency' => $currency ) ),
				self::told( array( 'lines' => $other['lines'][1], 'total' => $other['total'][1], 'currency' => $currency ) )
			);
		}
		if ( isset( $other['line'] ) ) {
			/* translators: %s: the name of an invoice's line */
			$out[] = sprintf( __( 'the line "%s" is not as it was', 'zorderz' ), $other['line'] );
		}
		if ( isset( $other['date'] ) ) {
			/* translators: 1: a date, 2: another date */
			$out[] = sprintf( __( 'its date was %1$s and is now %2$s', 'zorderz' ), $other['date'][0], '' !== $other['date'][1] ? $other['date'][1] : __( 'missing', 'zorderz' ) );
		}
		return implode( '; ', $out );
	}

	/** What stands before the address on a pay line: the one written now, then those of a site in English and of earlier versions. */
	private static function pay_words(): array {
		return array( __( 'Pay this invoice online:', 'zorderz' ), 'Pay this invoice online:', 'Click Here to Pay:' );
	}

	/** The words of a pay line, for apps that count or check an invoice's lines: such a line only says something. */
	public static function quiet_words( $words ): array {
		$own = array_merge( array( __( 'Pay online', 'zorderz' ) ), self::pay_words() );
		return array_merge( (array) $words, array_unique( array_map( static function ( $w ) { return rtrim( $w, ':' ); }, $own ) ) );
	}

	/** Did this app write this line? Then it costs nothing and holds nothing but those words and a pay page's address of this site. A link somebody typed into a line of their own is theirs. */
	public static function is_pay_line( $l ): bool {
		if ( ! is_array( $l ) || 0.0 !== (float) ( $l['unit_cost']['amount'] ?? 0 ) ) {
			return false;
		}
		$words = implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '~' ); }, array_unique( self::pay_words() ) ) );
		return 1 === preg_match( '~\A\s*(?:' . $words . ')\s*https?' . preg_quote( (string) preg_replace( '~\Ahttps?~i', '', home_url( '/pay/' ) ), '~' ) . '[A-Za-z0-9]+/?\s*\z~u', (string) ( $l['description'] ?? '' ) );
	}

	private static function has_link( array $doc, $pay_url ): bool {
		foreach ( $doc['lines'] as $l ) {
			if ( self::is_pay_line( $l ) && false !== strpos( (string) $l['description'], (string) $pay_url ) ) {
				return true;
			}
		}
		return false;
	}

	/** An invoice with its lines and a total. */
	private static function is_whole( $doc ): bool {
		return ZDZ_Invoice_Lines::whole( $doc ) && null !== ZDZ_Invoice_Lines::total( $doc );
	}

	/** One invoice with its lines, or null: no answer, deleted, another invoice, or not a whole one. $r is what came back. */
	private static function read( int $id, &$r = null ): ?array {
		$r   = self::request( 'GET', self::path( $id ) . '?include[]=lines' );
		$doc = is_wp_error( $r ) ? null : ( $r['response']['result']['invoice'] ?? null );
		return self::is_whole( $doc ) && 1 !== (int) ( $doc['vis_state'] ?? 0 ) && in_array( self::id_of( $doc ), array( 0, $id ), true ) ? $doc : null;
	}

	private static function path( int $id = 0 ): string {
		return '/accounting/account/' . rawurlencode( self::account_id() ) . '/invoices/invoices' . ( $id ? '/' . $id : '' );
	}

	/** The currency an invoice is in: its own, never another; the business's when it says none. */
	private static function currency( array $doc ): string {
		$c = ZDZ_Invoice_Lines::currency( $doc );
		if ( '' === $c && class_exists( 'ZDZ_Business_Profile' ) ) {
			$c = ZIC_Money::code( ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) );
		}
		return '' !== $c ? $c : 'USD';
	}

	private static function status_of( $r ): int {
		return is_wp_error( $r ) ? (int) ( ( (array) $r->get_error_data() )['http'] ?? 0 ) : 200;
	}

	/** FreshBooks gave nothing to work with: what the page says, and a code for the log (never FreshBooks' words, which can name a customer). */
	private static function down( $r, string $doing, string $so ): WP_Error {
		$http = self::status_of( $r );
		error_log( sprintf( 'Zorderz Invoices: FreshBooks, %s: %s.', $doing, $http ? 'HTTP ' . $http : 'no answer' ) );
		return in_array( $http, array( 401, 403 ), true )
			/* translators: %s: what could not be done, "so the invoice could not be looked up" */
			? new WP_Error( 'fb_off', sprintf( __( 'FreshBooks did not accept this site\'s sign-in, %s. Connect it again under Invoices, Settings.', 'zorderz' ), $so ) )
			/* translators: %s: what could not be done, "so the invoice could not be looked up" */
			: new WP_Error( 'fb_down', sprintf( __( 'FreshBooks did not answer, %s. Try again in a few minutes.', 'zorderz' ), $so ) );
	}

	private static function noted( string $code, string $words ): WP_Error {
		error_log( 'Zorderz Invoices: the pay link and the FreshBooks invoice: ' . $code . '.' );
		return new WP_Error( $code, $words );
	}

	public static function request( $method, $path, $body = null, $retry = true ) {
		$args = array(
			'method'  => $method,
			'timeout' => 25,
			'headers' => array(
				'Authorization' => 'Bearer ' . self::token(),
				'Api-Version'   => 'alpha',
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$resp = wp_remote_request( self::API_BASE . $path, $args );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = wp_remote_retrieve_response_code( $resp );
		if ( 401 === $code && $retry && class_exists( 'ZIC_FreshBooks_OAuth' ) ) {
			if ( ZIC_FreshBooks_OAuth::handle_unauthorized() ) {
				return self::request( $method, $path, $body, false );
			}
		}
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'fb_http', 'HTTP ' . $code . ' :: ' . substr( wp_remote_retrieve_body( $resp ), 0, 500 ), array( 'http' => (int) $code ) );
		}
		$json = json_decode( wp_remote_retrieve_body( $resp ), true );
		return is_array( $json ) ? $json : array();
	}
}
