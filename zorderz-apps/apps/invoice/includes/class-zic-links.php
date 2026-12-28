<?php
/**
 * ZIC_Links: making a pay link, and what an invoice of the billing system has to do with it.
 *
 * A pay link is one of this app's invoices: an amount, a customer, and the address of its page (/pay/<token>). It can be
 * for an invoice in FreshBooks, and then:
 *
 *   - the invoice is found by the number printed on it, and has to be the same customer's, before anything is made;
 *   - ONE UNPAID PAY LINK FOR AN INVOICE. Two open links are two payments waiting to happen. When it has pay links already,
 *     nothing is made until the person ticks a box that names them: an unpaid one is closed then, and its payment cancelled
 *     at the card service. One that was paid stays, and the person says that there is more to pay (FreshBooks is not told
 *     that a pay link was paid, so the invoice can look unpaid there);
 *   - the box holds what it named, "7,9;5": the unpaid links 7 and 9, and 5, which is paid. A link that is not as it was
 *     shown, or was not shown, stops it: what was not on the screen was not agreed to;
 *   - when FreshBooks does not answer, the person can go on without it. The link keeps which invoice it is for all the
 *     same: FreshBooks' id where that number was found before (NUMBERS), else the number that was typed, "#1001".
 *
 * WHICH LINKS ARE AN INVOICE'S. FreshBooks' id is one invoice's. A number somebody typed can be a wrong one, so a link
 * that has only that counts when it is for the same client. The others are neither closed nor asked about; the page
 * names them.
 *
 * Two requests for one invoice go one after the other (ZIC_DB::hold()), and closing the earlier links and making the new
 * one is one step in the database, so there is never neither.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Links {

	/** FreshBooks' ids of the numbers found there: number => id, the last NUMBERS_MOST of them. */
	const NUMBERS      = 'zic_billing_numbers';
	const NUMBERS_MOST = 1000;

	/* ─────────────────────────── making one ─────────────────────────── */

	/**
	 * A new pay link, and its line on the FreshBooks invoice when a number was typed.
	 *
	 * @param array $data client_name, client_email, description, amount_cents (hundredths), currency;
	 *   freshbooks_invoice_number: as typed, '' for a link of its own;
	 *   replace:     what a ticked box stood for;
	 *   alone:       FreshBooks does not answer, and the person makes the link without it;
	 *   same_client: the name and the email are those the box was shown for.
	 * @return array|WP_Error id, token, pay_url;
	 *   billing: null (it was not asked), ZIC_FreshBooks::append_pay_link()'s answer, or its WP_Error;
	 *   for:     the invoice the link is kept for, or '';
	 *   closed:  links it closed;
	 *   still:   links the box named that are open all the same ('unsure' in one: it could not be looked up);
	 *   left:    sentences about other links that may be for the same thing;
	 *   unknown: earlier links may not be known here.
	 *   The error 'open' has the box as its data: [ box => its words, box_value => '7,9;5', box_on => is it ticked ].
	 */
	public static function create( array $data ) {
		$number = trim( (string) ( $data['freshbooks_invoice_number'] ?? '' ) );
		$box    = self::box_read( $data['replace'] ?? '', $data );
		if ( null === $box ) {
			return self::not_read();
		}
		if ( '' === $number || ! empty( $data['alone'] ) ) {
			return self::without_billing( $data, $number, $box );
		}
		$doc = ZIC_FreshBooks::find_invoice( $number );
		$ok  = is_wp_error( $doc ) ? $doc : ZIC_FreshBooks::same_customer( $doc, $data['client_name'] ?? '', $data['client_email'] ?? '' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$id = ZIC_FreshBooks::id_of( $doc );
		if ( $id <= 0 ) {
			return new WP_Error( 'fb_down', __( 'FreshBooks did not say which invoice this is. Try again in a few minutes.', 'zorderz' ) );
		}
		self::known_id( $number, $id );
		return self::for_invoice( $data, (string) $id, $number, $box, $doc );
	}

	/**
	 * No number was typed, or FreshBooks does not answer and the link is made without it. Where the number was taken out, a
	 * ticked box still means what it says: the link is for the invoice of the link it names, unless the form was used again
	 * for another client.
	 */
	private static function without_billing( array $data, string $number, array $box ) {
		$typed = ZIC_FreshBooks::bare( $number );
		if ( '' !== $number && '' === $typed ) {
			return new WP_Error( 'fb_number', ZIC_FreshBooks::no_number() );
		}
		if ( '' !== $typed ) {
			$for = self::known_id( $typed );
			$for = '' !== $for ? $for : '#' . $typed;   // so that a long number is never taken for an id
		} else {
			$for = implode( '', array_slice( array_filter( array_map( 'strval', array_column( $box['links'], 'freshbooks_invoice_id' ) ), 'strlen' ), 0, 1 ) );
		}
		if ( '' !== $for ) {
			return self::for_invoice( $data, $for, $typed, $box );
		}
		$res = self::make( $data, '', array() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$res['still'] = self::unpaid( $box['others'] );
		$res['left']  = self::twin_told( $res['id'], $data );
		return $res;
	}

	/** The question about the pay links this invoice has, or the new link in their place. $doc: the invoice, when FreshBooks answers. */
	private static function for_invoice( array $data, string $for, string $typed, array $box, ?array $doc = null ) {
		if ( ! ZIC_DB::hold( 'for-' . $for, 30 ) ) {
			return new WP_Error( 'busy', __( 'Another pay link is being made for this invoice at this moment. Look at the Invoices page before you try again.', 'zorderz' ) );
		}
		try {
			$all = ZIC_DB::links_of( $for, $doc ? (string) ( $doc['invoice_number'] ?? '' ) : ( '' === $typed ? $for : $typed ) );   // as the request before this one left them
			if ( null === $all ) {
				return self::not_read();
			}
			$links = self::whose( self::of_invoice( $all, $for, $data, $doc ), $data );
			self::keep_under( $links, $for );
			$open = self::unpaid( $links );
			$paid = self::holding( $links );
			if ( array_diff( array_column( $open, 'id' ), $box['close'] ) || array_diff( array_column( $paid, 'id' ), $box['known'] ) ) {   // not as the box said, or there was no box
				$bare = ZIC_FreshBooks::bare( $typed );
				/* translators: %s: an invoice's number */
				return new WP_Error( 'open', self::told_before( '' === $bare ? __( 'This invoice', 'zorderz' ) : sprintf( __( 'Invoice %s', 'zorderz' ), $bare ), $open, $paid ), self::box( $open, $paid ) );
			}
			$res = self::make( $data, $for, $open, (bool) $doc );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$here  = array_column( $links, 'id' );
			$named = array_diff( array_column( array_merge( $box['links'], $box['others'] ), 'id' ), $here );   // in the box, but not this invoice's: the number or the client was changed after
			$also  = self::unpaid( (array) self::rows( $named ) );
			$known = array_merge( $here, array_column( $also, 'id' ) );
			$res['still']   = array_merge( $res['still'], $also );
			$res['left']    = array_merge(
				self::left_told( array_filter( $all, static function ( $l ) use ( $known ) { return ! in_array( $l['id'], $known, true ); } ) ),
				self::twin_told( $res['id'], $data, true )
			);
			$res['unknown'] = ! $doc && ( '' !== $typed ? '' === self::known_id( $typed ) : ! self::is_id( $for ) );
			return $res;
		} finally {
			ZIC_DB::let_go( 'for-' . $for );
		}
	}

	/** The new link, in place of $instead. */
	private static function make( array $data, string $for, array $instead, bool $to_billing = true ) {
		global $wpdb;
		foreach ( $instead as $old ) {   // at the card service first: a page left open cannot pay it either
			$r = ZIC_Payment_Engine::retire( $old, (string) ( $old['payment_intent_id'] ?? '' ) );
			if ( is_wp_error( $r ) ) {
				return self::not_closed( $r, $old );
			}
		}
		$token = wp_generate_password( 32, false, false );
		$wpdb->query( 'START TRANSACTION' );
		foreach ( $instead as $old ) {
			if ( self::mark_replaced( $old, $for ) ) {
				continue;
			}
			$wpdb->query( 'ROLLBACK' );
			return self::not_closed( new WP_Error( 'moved', 'opened or paid at this moment' ), $old );
		}
		$saved = $wpdb->insert( $wpdb->prefix . 'zic_invoices', array(
			'token'                 => $token,
			'client_name'           => sanitize_text_field( $data['client_name'] ?? '' ),
			'client_email'          => sanitize_email( $data['client_email'] ?? '' ),
			'description'           => wp_kses_post( $data['description'] ?? '' ),
			'amount_cents'          => (int) ( $data['amount_cents'] ?? 0 ),
			'currency'              => strtolower( (string) ( $data['currency'] ?? 'usd' ) ),
			'freshbooks_invoice_id' => '' !== $for ? $for : null,
			'status'                => 'pending',
			'created_at'            => gmdate( 'Y-m-d H:i:s' ),
		) );
		$id   = $saved ? (int) $wpdb->insert_id : 0;
		$lost = static function () use ( $instead ) {
			return new WP_Error( 'db', $instead
				? __( 'The pay link could not be saved, so nothing was made, and the earlier one still works. Try again.', 'zorderz' )
				: __( 'The pay link could not be saved, so nothing was made. Try again.', 'zorderz' ) );
		};
		if ( ! $id || false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $lost();
		}
		if ( ! ZIC_DB::invoice( $id ) && '' === (string) $wpdb->last_error ) {
			return $lost();   // the connection was lost before the end of it, and both halves are undone
		}
		$closed = $still = $paid = array();
		foreach ( $instead as $old ) {   // as they stand now: a lost connection can have undone the first half alone, and a payment can have come in just now
			$now    = ZIC_DB::invoice( $old['id'] );
			$status = $now ? (string) $now['status'] : '';
			if ( 'pending' === $status && self::mark_replaced( $old, $for ) ) {   // not when somebody opened it since: there is a payment then that nobody cancelled
				$status = ZIC_DB::REPLACED;
			}
			if ( in_array( $status, ZIC_Payment_Engine::SETTLED, true ) ) {
				$paid[] = self::link_told( $old );
			} elseif ( ZIC_DB::REPLACED === $status ) {
				$closed[] = $old;
			} else {
				$still[] = $old + array( 'unsure' => ! $now );
			}
		}
		if ( $paid ) {
			self::mark_replaced( array( 'id' => $id ), $for );
			return new WP_Error( 'settled', implode( ' ', array_filter( array(
				/* translators: %s: a pay link, "#7 on the Invoices page, $250.00, made Dec 26, 2026" */
				sprintf( __( 'The earlier pay link (%s) has been paid just now, so the new one was closed again.', 'zorderz' ), implode( '; ', $paid ) ),
				/* translators: %s: one or more pay links */
				$closed ? sprintf( __( 'So was the other earlier one (%s).', 'zorderz' ), implode( '; ', array_map( array( __CLASS__, 'link_told' ), $closed ) ) ) : '',
				__( 'If there is more to pay, press Create Invoice again.', 'zorderz' ),
			) ) ) );
		}
		$pay_url = home_url( '/pay/' . $token );
		return array(
			'id'      => $id,
			'token'   => $token,
			'pay_url' => $pay_url,
			'billing' => '' !== $for && $to_billing ? ZIC_FreshBooks::append_pay_link( $for, $pay_url ) : null,
			'for'     => $for,
			'closed'  => $closed,
			'still'   => $still,
			'left'    => array(),
			'unknown' => false,
		);
	}

	/* ─────────────────────────── which links are an invoice's ─────────────────────────── */

	/** FreshBooks' id of an invoice's number, as it was when that number was last found there; '' when it never was. $id: it was found now. */
	private static function known_id( string $number, int $id = 0 ): string {
		$n   = ZIC_FreshBooks::bare( $number );
		$all = get_option( self::NUMBERS, array() );
		$all = is_array( $all ) ? $all : array();
		if ( '' === $n ) {
			return '';
		}
		if ( $id > 0 && (int) ( $all[ $n ] ?? 0 ) !== $id ) {
			unset( $all[ $n ] );
			$all[ $n ] = $id;
			update_option( self::NUMBERS, array_slice( $all, -self::NUMBERS_MOST, null, true ), false );
		}
		return isset( $all[ $n ] ) ? (string) (int) $all[ $n ] : '';
	}

	/** How people call the invoice a link is for: "1001", "id 7654321" when only that is known, '' when it is for none. */
	public static function invoice_name( $for ): string {
		$for = trim( (string) $for );
		if ( ! preg_match( '/[1-9]/', $for ) ) {
			return '';
		}
		$all = get_option( self::NUMBERS, array() );
		$n   = is_array( $all ) ? array_search( (int) $for, array_map( 'intval', $all ), true ) : false;
		if ( false !== $n && ctype_digit( $for ) ) {
			return (string) $n;
		}
		/* translators: %s: the id of an invoice in the billing system */
		return self::is_id( $for ) ? sprintf( __( 'id %s', 'zorderz' ), $for ) : ltrim( $for, '#' );
	}

	/** Is this FreshBooks' own id of an invoice, not a number as people say it? */
	private static function is_id( string $for ): bool {
		return 1 === preg_match( '/\A[1-9]\d{5,}\z/', $for );
	}

	/** Of the links found under an invoice's id and number, those that are its own (see the top of this file). */
	private static function of_invoice( array $links, string $for, array $who, ?array $doc = null ): array {
		$is_id = self::is_id( $for );
		return array_values( array_filter( $links, static function ( $l ) use ( $for, $who, $doc, $is_id ) {
			return ( $is_id && $for === (string) $l['freshbooks_invoice_id'] )
				|| self::same_client( $l, $who )
				|| ( $doc && true === ZIC_FreshBooks::same_customer( $doc, self::client( $l ), $l['client_email'] ) );
		} ) );
	}

	/** Links that had only the number are kept under $for from here on. */
	private static function keep_under( array $links, string $for ): void {
		global $wpdb;
		foreach ( $links as $l ) {
			if ( $for !== (string) $l['freshbooks_invoice_id'] ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zic_invoices SET freshbooks_invoice_id = %s WHERE id = %d", $for, (int) $l['id'] ) );
			}
		}
	}

	/** The other pay links of this link's invoice, or null when they could not be read. */
	private static function others( array $inv ): ?array {
		$for = trim( (string) ( $inv['freshbooks_invoice_id'] ?? '' ) );
		if ( ! preg_match( '/[1-9]/', $for ) ) {
			return array();
		}
		$links = ZIC_DB::links_of( $for, $for );
		return null === $links ? null : array_values( array_filter( self::whose( self::of_invoice( $links, $for, $inv ), $inv ), static function ( $l ) use ( $inv ) {
			return (int) $l['id'] !== (int) $inv['id'];
		} ) );
	}

	/** The client's name on a link. One made by an earlier version can have a backslash before a quote mark. */
	public static function client( array $inv ): string {
		return (string) preg_replace( '/\\\\([\'"\\\\])/', '$1', (string) ( $inv['client_name'] ?? '' ) );
	}

	/** Is a link for this client? The same email, or the same name in any order. */
	private static function same_client( array $link, array $who ): bool {
		$mail = static function ( $x ) { return strtolower( trim( (string) ( $x['client_email'] ?? '' ) ) ); };
		return ( '' !== $mail( $link ) && $mail( $link ) === $mail( $who ) ) || ZIC_FreshBooks::same_name( self::client( $link ), self::client( $who ) );
	}

	/** Links made for another client than $who say whose they are, wherever they are told. */
	private static function whose( array $links, array $who ): array {
		return array_map( static function ( $l ) use ( $who ) {
			return $l + array( 'whose' => self::same_client( $l, $who ) ? '' : self::client( $l ) );
		}, $links );
	}

	/** Of these links, those nobody has paid. */
	private static function unpaid( array $links ): array {
		return array_values( array_filter( $links, static function ( $l ) { return 'pending' === $l['status']; } ) );
	}

	/** Of these links, those that hold a client's money: paid, and not all of it given back. */
	private static function holding( array $links ): array {
		$pays = ZIC_DB::payments_for( array_column( $links, 'id' ) );
		return array_values( array_filter( $links, static function ( $l ) use ( $pays ) {
			return in_array( ZIC_Payment_Engine::standing( $l, $pays[ (int) $l['id'] ] ?? array() )['status'], array( 'paid', 'check' ), true );
		} ) );
	}

	/** These links as they stand now; null when one could not be read. */
	private static function rows( array $ids ): ?array {
		global $wpdb;
		$out = array();
		foreach ( $ids as $id ) {
			$row = ZIC_DB::invoice( $id );
			if ( ! $row && '' !== (string) $wpdb->last_error ) {
				return null;
			}
			if ( $row ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/** An unpaid link becomes a replaced one, unless it was opened (another payment) or paid since $inv was read. */
	public static function mark_replaced( array $inv, string $for ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zic_invoices SET status = %s, freshbooks_invoice_id = %s WHERE id = %d AND status = 'pending' AND COALESCE(payment_intent_id, '') = %s",
			ZIC_DB::REPLACED,
			$for,
			(int) $inv['id'],
			(string) ( $inv['payment_intent_id'] ?? '' )
		) );
	}

	/* ─────────────────────────── the box that names earlier links ─────────────────────────── */

	/**
	 * What a ticked box stood for. It was said of the client the form was drawn for; of another one, typed since, it says
	 * something only where the link is that one's own.
	 *
	 * @return array|null close, known (ids), links (their rows, as they stand now), others (rows it named that do not
	 *   count); null when they could not be read
	 */
	private static function box_read( $value, array $data ): ?array {
		list( $close, $known ) = self::box_ids( (string) $value );
		$rows = self::rows( array_merge( $close, $known ) );
		if ( null === $rows ) {
			return null;
		}
		$mine = $others = array();
		foreach ( $rows as $l ) {
			if ( ! empty( $data['same_client'] ) || self::same_client( $l, $data ) ) {
				$mine[] = $l;
			} else {
				$others[] = $l;
			}
		}
		$of = array_map( 'intval', array_column( $mine, 'id' ) );
		return array( 'close' => array_intersect( $close, $of ), 'known' => array_intersect( $known, $of ), 'links' => $mine, 'others' => $others );
	}

	private static function box_ids( string $value ): array {
		return array_map( static function ( $s ) {
			return array_values( array_filter( array_map( 'intval', explode( ',', $s ) ) ) );
		}, array_slice( explode( ';', $value . ';' ), 0, 2 ) );
	}

	/** The box for these links, for the form; [] when there are none. */
	private static function box( array $open, array $paid, bool $on = false ): array {
		if ( ! $open && ! $paid ) {
			return array();
		}
		$words = __( 'There is more to pay on this invoice, so make another pay link', 'zorderz' );
		if ( $open ) {
			/* translators: %s: one or more pay links, "#7 on the Invoices page, $250.00, made Dec 26, 2026" */
			$words = sprintf( _n( 'Close the earlier pay link (%s) and use this one in its place', 'Close the earlier pay links (%s) and use this one in their place', count( $open ), 'zorderz' ), implode( '; ', array_map( array( __CLASS__, 'link_told' ), $open ) ) );
			$words = $paid ? __( 'There is more to pay on this invoice.', 'zorderz' ) . ' ' . $words : $words;
		}
		return array( 'box' => $words, 'box_value' => implode( ',', array_column( $open, 'id' ) ) . ';' . implode( ',', array_column( $paid, 'id' ) ), 'box_on' => $on );
	}

	/** The same box again, for a form that comes back for another reason: ticked, as it was sent, unless one of its links has changed, or it was ticked for another client. */
	public static function box_again( $value, array $data ): array {
		$box = self::box_read( $value, $data );
		list( $close, $known ) = self::box_ids( (string) $value );
		$open = self::unpaid( self::whose( (array) self::rows( $close ), $data ) );
		$paid = self::holding( self::whose( (array) self::rows( $known ), $data ) );
		return self::box( $open, $paid, $box && ! $box['others'] && count( $open ) === count( $close ) && count( $paid ) === count( $known ) );
	}

	/* ─────────────────────────── what the pages say about links ─────────────────────────── */

	/** "#7 on the Invoices page, $250.00, made Dec 26, 2026", and ", for Morgan Example" where that is another client than the new link's. */
	public static function link_told( array $inv ): string {
		return sprintf(
			/* translators: 1: the number of a pay link, 2: an amount of money, 3: a date */
			__( '#%1$d on the Invoices page, %2$s, made %3$s', 'zorderz' ),
			(int) $inv['id'],
			ZIC_Money::text( $inv['amount_cents'], $inv['currency'] ),
			ZIC_DB::when( $inv['created_at'] )
		) . self::for_whom( $inv );
	}

	/** "#7 on the Invoices page, $250.00, paid Dec 26, 2026": what came in, and what went back of it. */
	private static function paid_told( array $inv ): string {
		$is  = ZIC_Payment_Engine::standing( $inv, ZIC_DB::payments_for( array( $inv['id'] ) )[ (int) $inv['id'] ] ?? array() );
		$got = $is['by'] ? $is['by'] : array( 'created_at' => ! empty( $inv['paid_at'] ) ? $inv['paid_at'] : $inv['created_at'] ) + $inv;
		$out = sprintf(
			/* translators: 1: the number of a pay link, 2: an amount of money, 3: a date */
			__( '#%1$d on the Invoices page, %2$s, paid %3$s', 'zorderz' ),
			(int) $inv['id'],
			ZIC_Money::text( $got['amount_cents'], $got['currency'] ),
			ZIC_DB::when( $got['created_at'] )
		);
		if ( $is['back'] > 0 ) {
			/* translators: %s: an amount of money */
			$out .= ', ' . sprintf( __( '%s of it given back', 'zorderz' ), ZIC_Money::text( $is['back'], $got['currency'] ) );
		}
		return $out . self::for_whom( $inv );
	}

	private static function for_whom( array $inv ): string {
		/* translators: %s: a client's name */
		return '' === (string) ( $inv['whose'] ?? '' ) ? '' : ', ' . sprintf( __( 'for %s', 'zorderz' ), $inv['whose'] );
	}

	/** What the page says about the pay links an invoice has already. $invoice: "Invoice 1001". */
	private static function told_before( string $invoice, array $open, array $paid ): string {
		$links = implode( '; ', array_map( array( __CLASS__, 'link_told' ), $open ) );
		$were  = implode( '; ', array_map( array( __CLASS__, 'paid_told' ), $paid ) );
		$out   = array();
		if ( $open ) {
			/* translators: 1: "Invoice 1001", 2: one or more pay links, 3: how many */
			$out[] = sprintf( _n( '%1$s already has a pay link that is not paid: %2$s.', '%1$s already has %3$d pay links that are not paid: %2$s.', count( $open ), 'zorderz' ), $invoice, $links, count( $open ) );
		}
		if ( $paid ) {
			$out[] = $open
				/* translators: %s: one or more paid pay links */
				? sprintf( __( 'It was also paid by pay link before: %s.', 'zorderz' ), $were )
				/* translators: 1: "Invoice 1001", 2: one or more paid pay links */
				: sprintf( __( '%1$s was paid by pay link before: %2$s.', 'zorderz' ), $invoice, $were );
			$out[] = __( 'FreshBooks is not told of such a payment, so the invoice can look unpaid there.', 'zorderz' );
		}
		$out[] = $open
			? _n( 'To use a new one in its place, tick the box above the button and press Create Invoice again. The earlier link then stops working.', 'To use a new one in their place, tick the box above the button and press Create Invoice again. The earlier links then stop working.', count( $open ), 'zorderz' )
			: __( 'If there is more to pay on it, tick the box above the button and press Create Invoice again.', 'zorderz' );
		return implode( ' ', $out );
	}

	/** What the page says of links that have the number of this invoice and seem to be another client's: they are left as they are. */
	private static function left_told( array $links ): array {
		$out = array();
		foreach ( self::whose( array_values( $links ), array() ) as $l ) {
			if ( self::holding( array( $l ) ) ) {
				/* translators: %s: a paid pay link */
				$out[] = sprintf( __( 'Another pay link has the same invoice number: %s. It seems to be another client\'s, so it was not asked about. If it was for this invoice, this one was paid already.', 'zorderz' ), self::paid_told( $l ) );
			} elseif ( self::unpaid( array( $l ) ) ) {
				/* translators: %s: a pay link */
				$out[] = sprintf( __( 'Another pay link has the same invoice number: %s, not paid. It seems to be another client\'s, so it was left open. If it is for this invoice, both can be paid. Look at the Invoices page.', 'zorderz' ), self::link_told( $l ) );
			}
		}
		return $out;
	}

	/**
	 * ...and of the open ones the same client got for the same amount since yesterday, where one of the two has no invoice:
	 * the page may have been gone back to and sent once more, or the number forgotten, then or now. $only_without: this one
	 * has an invoice, so only those that have none.
	 */
	private static function twin_told( int $id, array $data, bool $only_without = false ): array {
		global $wpdb;
		$email = (string) ( $data['client_email'] ?? '' );
		if ( '' === $email ) {
			return array();
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zic_invoices WHERE id < %d AND client_email = %s AND amount_cents = %d AND currency = %s AND status = 'pending' AND created_at > %s ORDER BY id",
			$id,
			$email,
			(int) ( $data['amount_cents'] ?? 0 ),
			strtolower( (string) ( $data['currency'] ?? 'usd' ) ),
			gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
		), ARRAY_A );
		$rows = array_filter( $rows, static function ( $l ) use ( $only_without ) { return ! $only_without || '' === trim( (string) $l['freshbooks_invoice_id'] ); } );
		if ( ! $rows ) {
			return array();
		}
		$told = implode( '; ', array_map( array( __CLASS__, 'link_told' ), $rows ) );
		return array( sprintf(
			/* translators: 1: one or more pay links, 2: how many */
			_n( 'This client has another open pay link for the same amount: %1$s. If both are for the same thing, send only one of them: both can be paid.', 'This client has %2$d other open pay links for the same amount: %1$s. If they are for the same thing, send only one of them: each of them can be paid.', count( $rows ), 'zorderz' ),
			$told,
			count( $rows )
		) );
	}

	private static function not_read(): WP_Error {
		return new WP_Error( 'db', __( 'The pay links this invoice has already could not be looked up, so nothing was made. Try again.', 'zorderz' ) );
	}

	/** Why an earlier link could not be closed, for the page. Nothing was made then, and nothing closed. */
	private static function not_closed( WP_Error $r, array $inv ): WP_Error {
		$is    = self::link_told( $inv );
		$words = array(
			/* translators: %s: a pay link */
			'settled'   => sprintf( __( 'The earlier pay link for this invoice (%s) has been paid just now, so no new link was made.', 'zorderz' ), $is ),
			/* translators: %s: a pay link */
			'under_way' => sprintf( __( 'The earlier pay link for this invoice (%s) has a payment on its way, so it cannot be closed and no new link was made. Look again later.', 'zorderz' ), $is ),
			/* translators: %s: a pay link */
			'moved'     => sprintf( __( 'The earlier pay link for this invoice (%s) was opened or paid at this moment, so no new link was made. Look at the Invoices page before you try again.', 'zorderz' ), $is ),
		);
		/* translators: %s: a pay link */
		return new WP_Error( $r->get_error_code(), $words[ $r->get_error_code() ] ?? sprintf( __( 'The earlier pay link for this invoice (%s) could not be closed: the card service did not answer. No new link was made. Try again in a few minutes.', 'zorderz' ), $is ) );
	}

	/* ─────────────────────────── when a payment comes in ─────────────────────────── */

	/**
	 * A link that had been replaced was paid all the same, from a page left open. The link that took its place is closed, so
	 * that nobody pays both.
	 *
	 * @return string what the office is told
	 */
	public static function close_newer( array $inv ): string {
		$out = array( __( 'It was paid on a pay link that a newer one had replaced.', 'zorderz' ) );
		for ( $look = 1; $look <= 3; $look++ ) {   // again when one of them was opened or replaced at this moment
			$links = self::others( $inv );
			if ( null === $links ) {
				$out[] = __( 'Whether that newer one is still open could not be looked up. Look at the Invoices page.', 'zorderz' );
			}
			$moved = $other = array();
			foreach ( self::unpaid( (array) $links ) as $l ) {
				$r = ZIC_Payment_Engine::retire( $l, (string) ( $l['payment_intent_id'] ?? '' ) );
				if ( is_wp_error( $r ) && 'settled' === $r->get_error_code() ) {
					continue;   // paid_before() tells that
				}
				if ( true === $r && self::mark_replaced( $l, (string) $inv['freshbooks_invoice_id'] ) ) {
					/* translators: %s: a pay link */
					$out[] = sprintf( __( 'The newer pay link (%s) is closed now, so that it is not paid as well.', 'zorderz' ), self::link_told( $l ) );
				} elseif ( is_wp_error( $r ) && 'under_way' === $r->get_error_code() ) {
					/* translators: %s: a pay link */
					$other[] = sprintf( __( 'The newer pay link (%s) has a payment on its way too: the client may be paying twice.', 'zorderz' ), self::link_told( $l ) );
				} else {
					/* translators: %s: a pay link */
					$words = sprintf( __( 'The newer pay link (%s) could not be closed and can still be paid.', 'zorderz' ), self::link_told( $l ) );
					if ( true === $r ) {
						$moved[] = $words;
					} else {
						$other[] = $words;
					}
				}
			}
			if ( ! $moved || 3 === $look ) {
				break;
			}
		}
		return implode( ' ', array_merge( $out, $moved, $other ) );
	}

	/** ...or the same invoice was paid on another of its links already: meant (a deposit, then the rest), or paid twice. '' when not. */
	public static function paid_before( array $inv ): string {
		$links = self::others( $inv );
		if ( null === $links ) {
			return __( 'Whether the same FreshBooks invoice was paid by another pay link before could not be looked up. Look at the Invoices page.', 'zorderz' );
		}
		$paid = self::holding( $links );
		/* translators: %s: one or more paid pay links */
		return $paid ? sprintf( __( 'The same FreshBooks invoice was paid by pay link before: %s. If both were meant, a deposit and then the rest, there is nothing to do. If not, the client has paid twice, and one has to go back.', 'zorderz' ), implode( '; ', array_map( array( __CLASS__, 'paid_told' ), $paid ) ) ) : '';
	}
}
