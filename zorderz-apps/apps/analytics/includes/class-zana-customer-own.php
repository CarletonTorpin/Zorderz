<?php
/**
 * ZANA_Customer_Own: the one customer who looks on, in customer view.
 *
 * Customer view (ZANA_Customer_View) shows no amount at all. Often the screen is turned round because of an estimate: "what was
 * the second lamp on it?", "what does one more cost?". With this setting on (Zorderz → Chat; off as it ships) a person says
 * who will look on when they turn the view on, and the chat may then speak of that customer's own estimates and invoices, and of
 * the business's list prices.
 *
 * EVERYTHING ABOUT THE CUSTOMER IS READ BEFORE THE VIEW BEGINS (take()), by the person's own rights: the documents of this one
 * customer id that they may open (ZANA_Invoice_Doc), drafts left out. While the customer looks on nothing is looked up: no name
 * asked about then can bring up somebody else. It is kept for as long as the view can last, and thrown away when it ends.
 *
 * Kept are the documents' own words and amounts, as they stand on paper. Not kept, so never shown: notes, the CRM, a
 * salesperson, a cost, an access code. An amount in an answer stays when it stands in those documents, or follows from one
 * document (the price of one piece, the sum of its lines, the total without a discount), or is a list price; every other one is
 * taken out as before (ZANA_Customer_View::without_amounts()).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Customer_Own {

	const OPTION = 'zana_customer_own';    // '1': a customer can be named when the view is turned on
	const KEPT   = 'zana_customer_own_';   // transient + user id: { name, text, cents }

	/** The newest documents that are read, lines of each, and seconds after which no further one is. */
	const DOCS    = 12;
	const LINES   = 40;
	const SECONDS = 20;

	/** Customers offered for a typed name. */
	const OFFERED = 8;

	/** A line of the business's own facts that is not a price for customers. */
	const NOT_A_PRICE = '/\b(?:costs?|suppliers?|wholesale|dealers?|msrp|margins?|mark-?ups?|revenue|sales|billed|commissions?|averages?|avg)\b/iu';

	/** Injected in tests: callable( customer id ) => rows of the copy: { kind, id, number, name, date }. */
	public static $rows = null;

	public static function enabled(): bool {
		return '1' === (string) get_option( self::OPTION, '0' );
	}

	/** May this person name a customer: is the setting on, and may they open documents at all? */
	public static function may( int $uid ): bool {
		if ( $uid <= 0 || ! self::enabled() ) {
			return false;
		}
		$ctx = ZANA_Ledger_Access::context( $uid );
		return ! $ctx['privacy_view'] && ( ZANA_Ledger_Access::may( $ctx, 'doc_all' ) || ZANA_Ledger_Access::may( $ctx, 'doc_own' ) );
	}

	/* ─────────────────────────── before the view ─────────────────────────── */

	/** The customers a typed name could mean, as far as this person may be told: { id, name, city }. */
	public static function find( int $uid, string $typed ): array {
		$typed = trim( (string) preg_replace( '/\s+/u', ' ', $typed ) );
		if ( mb_strlen( $typed ) < 2 || mb_strlen( $typed ) > 120 || ! self::may( $uid ) ) {
			return array();
		}
		$out = array();
		foreach ( ZANA_Customer_Block::matches( $typed, ZANA_Ledger_Access::context( $uid ) )['who'] as $x ) {
			if ( (int) $x['id'] > 0 ) {
				$out[] = array( 'id' => (int) $x['id'], 'name' => (string) $x['name'], 'city' => (string) $x['city'] );
			}
		}
		return array_slice( $out, 0, self::OFFERED );
	}

	/**
	 * Read and keep what may be shown of one customer. The name and the id must be one that find() gives this person.
	 *
	 * @return bool false: nothing was kept (not theirs to see, or nothing could be read)
	 */
	public static function take( int $uid, int $id, string $name ): bool {
		self::forget( $uid );
		$one = array_values( array_filter( self::find( $uid, $name ), static function ( $x ) use ( $id ) { return $id > 0 && $x['id'] === $id; } ) );
		if ( ! $one ) {
			return false;
		}
		$text  = array();
		$cents = array();
		$t0    = microtime( true );
		$sums  = array();   // kind|number => its total, for somebody who sees an estimate's total but not each line's price
		foreach ( (array) ( ZANA_Customer_Block::ask( 'estimate.lookup', array( 'customer' => $one[0]['name'] ) )['documents'] ?? array() ) as $x ) {
			if ( is_array( $x ) && null !== ( $x['total'] ?? null ) ) {
				$sums[ ( $x['kind'] ?? '' ) . '|' . ( $x['number'] ?? '' ) ] = (float) $x['total'];
			}
		}
		foreach ( self::documents( $id ) as $row ) {
			if ( microtime( true ) - $t0 > self::SECONDS ) {
				break;
			}
			$doc = self::open( $uid, $row );
			if ( $doc ) {
				$doc['totals'] = $doc['totals'] ?? ( isset( $sums[ $row['kind'] . '|' . $row['number'] ] ) ? array( 'total' => $sums[ $row['kind'] . '|' . $row['number'] ] ) : null );
				$text  = array_merge( $text, self::said( $doc ) );
				$cents = array_merge( $cents, self::amounts( $doc ) );
			}
		}
		if ( ! $text ) {
			return false;
		}
		set_transient( self::KEPT . $uid, array( 'name' => $one[0]['name'], 'text' => implode( "\n", $text ), 'cents' => array_values( array_unique( $cents ) ) ), ZANA_Customer_View::HOURS * 3600 );
		return is_array( get_transient( self::KEPT . $uid ) );
	}

	/** The customer's newest documents in the site's copy of the billing system, drafts and deleted ones left out. */
	private static function documents( int $customer ): array {
		if ( is_callable( self::$rows ) ) {
			$rows = (array) call_user_func( self::$rows, $customer );
		} else {
			global $wpdb;
			$rows = array();
			foreach ( array( 'estimate' => array( 'estimates', 'estimate_id', 'estimate_number', 'est_date', "status_label <> 'draft'" ), 'invoice' => array( 'invoices', 'invoice_id', 'invoice_number', 'inv_date', 'status <> 0' ) ) as $kind => $c ) {
				$got = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the app's own table
					"SELECT {$c[1]} AS id, {$c[2]} AS number, customer_name AS name, {$c[3]} AS d FROM " . ZANA_Ledger_Store::table( $c[0] ) . " WHERE customer_id = %d AND vis_state <> 1 AND {$c[4]} ORDER BY {$c[3]} DESC, {$c[1]} DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table and column names; the values are bound
					$customer, self::DOCS
				), ARRAY_A );
				foreach ( is_array( $got ) ? $got : array() as $r ) {
					$rows[] = array( 'kind' => $kind, 'id' => (int) $r['id'], 'number' => (string) $r['number'], 'name' => (string) $r['name'], 'date' => (string) $r['d'] );
				}
			}
		}
		usort( $rows, static function ( $a, $b ) { return strcmp( (string) $b['date'], (string) $a['date'] ); } );
		return array_slice( $rows, 0, self::DOCS );
	}

	/** One of these documents as the customer got it, when it is surely this very one and this person may open it; else null. */
	private static function open( int $uid, array $row ): ?array {
		$one = ZANA_Invoice_Doc::ledger_rep( $row['kind'], $row['number'] );   // a number that two documents carry says nothing
		if ( ! $one || (int) $one['id'] !== (int) $row['id'] ) {
			return null;
		}
		$r   = is_callable( ZANA_Customer_Block::$doc ) ? call_user_func( ZANA_Customer_Block::$doc, $uid, $row['kind'], $row['number'] ) : ZANA_Invoice_Doc::open( $uid, $row['kind'], $row['number'] );
		$doc = empty( $r['ok'] ) ? null : (array) $r['doc'];
		if ( ! $doc || ! empty( $doc['draft'] ) || ZANA_Customer_Block::norm( $doc['billed_to'][0] ?? '' ) !== ZANA_Customer_Block::norm( $row['name'] ) ) {
			return null;   // not sent yet, or it is made out to somebody else than the copy says
		}
		return $doc;
	}

	private static function money( $v ): string {
		return ZDZ_Business_Profile::money( (float) $v, 2 );
	}

	/** A document as the model reads it: its own words, with no name. */
	private static function said( array $doc ): array {
		$t   = $doc['totals'] ?? null;
		$sum = array();
		foreach ( is_array( $t ) ? array( 'subtotal' => 'subtotal', 'discount' => 'discount', 'tax' => 'tax', 'total' => 'total', 'paid' => 'paid', 'due' => 'still owed' ) : array() as $k => $word ) {
			if ( null !== ( $t[ $k ] ?? null ) && ( 'total' === $k || abs( (float) $t[ $k ] ) > 0.004 ) ) {
				$sum[] = $word . ' ' . self::money( $t[ $k ] );
			}
		}
		$out = array( '- ' . ( 'invoice' === $doc['kind'] ? 'Invoice' : 'Estimate' ) . ' #' . $doc['number'] . ', ' . $doc['issued'] . ( '' !== (string) ( $doc['status'] ?? '' ) ? ', ' . $doc['status'] : '' ) . ( $sum ? ': ' . implode( ', ', $sum ) : '' ) );
		foreach ( array_slice( (array) $doc['lines'], 0, self::LINES ) as $l ) {
			$what = trim( trim( (string) $l['name'] ) . ( '' !== trim( (string) $l['description'] ) ? ': ' . mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', (string) $l['description'] ) ), 0, 300 ) : '' ), ': ' );
			if ( '' !== $what ) {
				$out[] = '    ' . $what . ( null !== $l['qty'] ? ' (quantity ' . $l['qty'] . ( null !== $l['amount'] ? ', ' . self::money( $l['amount'] ) : '' ) . ')' : '' );
			}
		}
		return $out;
	}

	/** The amounts of a document in cents: its own, and what follows from it alone. */
	private static function amounts( array $doc ): array {
		$out = array();
		$add = static function ( $v ) use ( &$out ) {
			if ( null !== $v && is_numeric( $v ) ) {
				$out[] = (int) round( abs( (float) $v ) * 100 );
			}
		};
		$sum = 0.0;
		$off = 0.0;
		foreach ( (array) $doc['lines'] as $l ) {
			$add( $l['rate'] ?? null );
			$add( $l['amount'] ?? null );
			if ( null === ( $l['amount'] ?? null ) ) {
				continue;
			}
			$sum += (float) $l['amount'];
			$off += min( 0.0, (float) $l['amount'] );
			if ( (float) ( $l['qty'] ?? 0 ) > 0 ) {
				$add( (float) $l['amount'] / (float) $l['qty'] );
			}
		}
		$t = is_array( $doc['totals'] ?? null ) ? $doc['totals'] : array();
		array_map( $add, array_values( $t ) );
		if ( isset( $t['subtotal'] ) ) {
			$add( $sum );
			$add( $sum - $off );                                  // before the discounts that stand as lines
			$add( (float) ( $t['total'] ?? 0 ) - $off + (float) ( $t['discount'] ?? 0 ) );
		}
		return $out;
	}

	/* ─────────────────────────── while it is on ─────────────────────────── */

	/** What was kept for this person's view, or null. */
	public static function kept( int $uid ): ?array {
		$k = $uid > 0 && self::enabled() && ZANA_Customer_View::on( $uid ) ? get_transient( self::KEPT . $uid ) : null;
		return is_array( $k ) && isset( $k['name'], $k['text'], $k['cents'] ) ? $k : null;
	}

	public static function forget( int $uid ): void {
		delete_transient( self::KEPT . $uid );
	}

	/** The published price book for the instructions, as everywhere in the chat; '' for somebody who may not see prices. */
	private static function book( int $uid ): string {
		return class_exists( 'ZANA_Prompt_Builder' ) && ZANA_Prompt_Builder::may_see_prices( $uid ) ? ZANA_Prompt_Builder::price_book_block( $uid ) : '';
	}

	/** Every amount in cents that an answer may hold for this view: the customer's own, and the list prices. */
	public static function allowed( int $uid, array $kept ): array {
		$cents  = array_map( 'intval', (array) $kept['cents'] );
		$prices = self::book( $uid );
		if ( '' !== $prices ) {
			$prices .= "\n" . ( class_exists( 'ZANA_Company_Facts' ) ? ZANA_Company_Facts::block( 'viewer', array( 'products' ) ) : '' );
		}
		foreach ( explode( "\n", $prices ) as $line ) {
			if ( ! preg_match( self::NOT_A_PRICE, $line ) ) {
				foreach ( ZDZ_Figure_Check::money_in( $line ) as $m ) {
					$cents[] = (int) round( $m['value'] * 100 );
				}
			}
		}
		return array_values( array_unique( $cents ) );
	}

	/** The part of the instructions that says what may be spoken of, in place of "never an amount" and "no record was read". */
	public static function rules( int $uid, array $kept ): string {
		$book = self::book( $uid );
		return "THE CUSTOMER WHO LOOKS ON: the estimates and invoices under THEIR OWN PAPERS were read before the screen was shown. They are this customer's own.\n"
			. "- You may speak of those papers and state the amounts that stand in them" . ( '' !== $book ? ', and the list prices below' : '' ) . ". Never any other amount, and never work out a new total: say that they will get a quote for exactly what they need.\n"
			. "- Anything that is not in those papers was not looked up. Say so, and never that it does not exist. Never speak of any other customer, whoever asks.\n"
			. "- Do not write the customer's name.\n"
			. ( '' !== $book ? "\n" . $book . "\n" : '' )
			. "\n=== THEIR OWN PAPERS, newest first ===\n" . $kept['text'] . "\n=== END OF THEIR OWN PAPERS ===";
	}

	/* ─────────────────────────── the doors ─────────────────────────── */

	/** POST …/analytics/customer-view/find { name }. Closed while a customer looks on, like every door but a few (ZANA_Customer_View::OPEN). */
	public static function rest_find( WP_REST_Request $request ) {
		$uid = (int) get_current_user_id();
		if ( ! self::may( $uid ) ) {
			return new WP_Error( 'zana_customer_view', __( 'Not allowed.', 'zorderz' ), array( 'status' => 403 ) );
		}
		$name = $request->get_param( 'name' );
		try {
			$who = self::find( $uid, is_string( $name ) ? sanitize_text_field( $name ) : '' );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: customers could not be looked up (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			return new WP_Error( 'zana_customer_view', __( 'The names could not be read just now. Try again.', 'zorderz' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'customers' => $who ) );
	}
}
