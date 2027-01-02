<?php
/**
 * ZEST_Deposit_Check - the deposit limit in the app: shown, enforced, fixable, and listed.
 *
 *   nothing silent   no write changes a customer's words on its own: every change is previewed and confirmed.
 *   the open view    zest_dep_check {id}: what the estimate asks over the limit (sure asks, and possible ones as a
 *                    warning), the limit in words, and whether this person may fix it (the estimate is theirs).
 *   Approve, Send    refused while the estimate surely asks over the limit (refusal()); the chat's send too. A possible
 *                    ask never holds anything up.
 *   Fix              zest_dep_fix {id, step: preview}: what ZEST_Deposit_Rule::fix_doc would change in the notes, the
 *                    terms and the $0 lines (where, before, after), bound to the copy it read by a token; {step: apply,
 *                    token}: the same copy read again, the token checked, then written (billing system and this app's
 *                    row), read back and checked. Gate codes are cut first. A priced line, the billing system's own
 *                    deposit request and any invoice are changed by hand.
 *   the list         zest_dep_scan {kind, page} (admin tier, never the shared device), a page at a time: `own`, this app's
 *                    open estimates and the ones accepted in the last SCAN_DAYS that have no invoice yet, each read here
 *                    from its stored copy, and test estimates not among them; then, where a billing system is connected,
 *                    `estimate` and `invoice`: what it holds from the last SCAN_DAYS that this app has no estimate for,
 *                    estimates as above and invoices with money owing, read there now. Each says where it stands (stage),
 *                    for what can be done about it depends on that.
 *
 * The limit is the job's: ZEST_Deposit_Limit::for_region() for the state on the estimate (unknown: the strictest that
 * could apply). With no limit in force nothing is found and nothing is refused.
 *
 * No customer words are logged. No model reads any of it.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Deposit_Check {

	const PAGE = 50;

	/** How far back, how many pages of the billing system's documents, and how many extra estimates a page of invoices may read. */
	const SCAN_DAYS  = 365;
	const SCAN_PAGES = 60;
	const SCAN_READS = 3;

	public static function init(): void {
		add_action( 'wp_ajax_zest_dep_check', array( __CLASS__, 'ajax_check' ) );
		add_action( 'wp_ajax_zest_dep_fix', array( __CLASS__, 'ajax_fix' ) );
		add_action( 'wp_ajax_zest_dep_scan', array( __CLASS__, 'ajax_scan' ) );
	}

	/* ================================================================ the document */

	/** The job's state (two letters) from the row, or ''. Whoever works alone has their jobs where their business is, unless the row says otherwise. */
	public static function region( array $row ): string {
		$s = strtoupper( trim( (string) ( $row['customer_state'] ?? '' ) ) );
		if ( preg_match( '/^[A-Z]{2}$/', $s ) ) {
			return $s;
		}
		$at = '';
		if ( class_exists( 'ZAGR_Pack' ) && method_exists( 'ZAGR_Pack', 'region_of' ) && class_exists( 'ZEST_Terms_Note' ) ) {
			try {
				$at = (string) ZAGR_Pack::region_of( ZEST_Terms_Note::buyer( $row ) );
			} catch ( \Throwable $e ) {
				$at = '';
			}
		}
		return '' !== $at || ! ZEST_Sheet::alone() ? $at : self::own_region();
	}

	/** The state of the business's own address: its two letters, 'XX' for one that no pack has rules for, or '' while there is none. */
	private static function own_region(): string {
		$r = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'contact.address.region', '' ) ) : '';
		if ( preg_match( '/^[A-Za-z]{2}$/', $r ) ) {
			return strtoupper( $r );
		}
		if ( '' === $r ) {
			return null !== ZEST_Deposit_Limit::house() ? 'XX' : '';   // a limit of their own holds wherever they are
		}
		try {
			foreach ( class_exists( 'ZAGR_Pack' ) ? (array) ZAGR_Pack::ids() : array() as $id ) {
				$p = ZAGR_Pack::load( (string) $id );
				if ( '' !== (string) ( $p['meta']['region'] ?? '' ) && 0 === stripos( (string) ( $p['meta']['label'] ?? '' ), $r . ':' ) ) {   // "California: home solicitation ..."
					return (string) $p['meta']['region'];
				}
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return 'XX';
	}

	/** Somebody who works alone, and nobody knows where: a limit some place has is something to know, and holds nothing up. */
	private static function somewhere( array $row ): bool {
		return ZEST_Sheet::alone() && '' === self::region( $row );
	}

	/** Read against this row's limit from here on. */
	public static function use_limit( array $row ): void {
		ZEST_Deposit_Limit::set( ZEST_Deposit_Limit::for_region( self::region( $row ) ) );
	}

	/**
	 * The estimate in billing shape: the billing system's copy when it has one and it can be read ($from 'billing'),
	 * else this app's stored copy ($from 'local', no saved total: the plan predicts it).
	 *
	 * @return array [ doc, from ]
	 */
	public static function doc_for( array $row, bool $read_billing = true ): array {
		$bid = (string) ( $row['billing_doc_id'] ?? '' );
		if ( $read_billing && '' !== $bid && class_exists( 'ZEST_Billing_Doc' ) && ZEST_Billing_Doc::available() ) {
			$doc = ZEST_Billing_Doc::read( 'estimate', $bid );
			if ( is_array( $doc ) ) {
				return array( $doc, 'billing' );
			}
		}
		$row = $read_billing && class_exists( 'ZEST_Own_Lines' ) ? ZEST_Own_Lines::as_on_paper( $row ) : $row;
		$doc = ZEST_Salesperson::doc_from_row( $row );
		$doc['estimate_number'] = (string) ( $row['billing_doc_num'] ?? '' );
		$doc['customer_name']   = (string) ( $row['customer_name'] ?? '' );
		return array( $doc + self::beside_the_lines( $row ), 'local' );
	}

	/**
	 * What an estimate kept here has beside its lines, so that its payments come to what its own paper says: a discount on the
	 * whole of it (discount_value, a percent, or discount_total, money), and the tax and the shipping it came with from another
	 * program (own_tax, own_shipping). [] for one that is only its lines and the tax marked on them.
	 */
	private static function beside_the_lines( array $row ): array {
		$n     = static function ( string $k ) use ( $row ): float { return is_numeric( $row[ $k ] ?? null ) ? (float) $row[ $k ] : 0.0; };
		$type  = (string) ( $row['discount_type'] ?? 'none' );
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$ours  = class_exists( 'ZEST_Tax' ) && is_array( $items ) && ZEST_Tax::stamped( $items );   // its tax is on its lines
		return array_filter( array(
			'discount_value' => 'percent' === $type ? $n( 'discount_value' ) : 0.0,
			'discount_total' => 'amount' === $type ? -$n( 'discount_value' ) : 0.0,
			'own_tax'        => $ours ? 0.0 : $n( 'tax_amount' ),
			'own_shipping'   => $n( 'shipping_amount' ),
		) );
	}

	/** The findings for this estimate's document (the app's own schedule block, exactly right, is not read). */
	public static function findings( array $row, array $doc ): array {
		self::use_limit( $row );
		$doc = class_exists( 'ZEST_Terms_Note' ) ? ZEST_Terms_Note::unread( $doc, (int) ( $row['id'] ?? 0 ) ) : $doc;
		return ZEST_Deposit_Rule::doc_findings( $doc );
	}

	private static function cut( string $s ): string {
		return class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $s ) : $s;
	}

	/** Is the person in a view that hides customer words and prices (Privacy View)? */
	private static function plain_view( int $uid ): bool {
		return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'is_on' ) && ZDZ_Privacy_View::is_on( $uid );
	}

	/**
	 * Approve / Send / the sale form refuse an estimate that surely asks over the limit: { code, message } or null. In a
	 * view that hides customer words, the message carries no words and no figure.
	 */
	public static function refusal( array $row, array $doc, string $doing, int $uid = 0 ): ?array {
		$found = ZEST_Deposit_Rule::blocking( self::findings( $row, $doc ) );
		if ( ! $found || self::somewhere( $row ) ) {
			return null;
		}
		$one = self::plain_view( $uid ) ? null : self::one( $row, $doc );
		if ( $one ) {
			/* translators: 1: a sentence that says the limit, 2: the words on a button, "Make it $100" */
			return array( 'code' => 'deposit_over', 'message' => sprintf( __( '%1$s Press "%2$s" first.', 'zorderz' ), $one['says'], $one['button'] ) );
		}
		$num = (string) ( $row['billing_doc_num'] ?? '' );
		$msg = self::plain_view( $uid ) ? ZEST_Deposit_Rule::refusal_plain( 'estimate', $num, $doing ) : ZEST_Deposit_Rule::refusal_text( $found, 'estimate', $num, $doing );
		return array( 'code' => 'deposit_over', 'message' => self::cut( $msg ) );
	}

	/**
	 * For somebody who works alone: the app's own sentence asks for more than the price allows by now. { says, button, much, notes }: one sentence,
	 * one press, and the notes as they are after it; or null.
	 */
	private static function one( array $row, array $doc ): ?array {
		$had = (string) ( $doc['notes'] ?? '' );
		$is  = ZEST_Sheet::alone() && '' === (string) ( $row['billing_doc_id'] ?? '' ) ? ZEST_Deposit_Limit::asked( $had ) : 0.0;
		$pre = $is > 0 ? max( 0, ZEST_Deposit_Rule::base( $doc ) ) : 0;
		$new = $pre > 0 ? ZEST_Deposit_Limit::typed( array( 'amount' => $is ), $pre, self::region( $row ) ) : array( 'cut' => '' );
		if ( '' === $new['cut'] ) {
			return null;
		}
		$much = ZEST_Deposit_Limit::money( ZEST_Deposit_Limit::cap_cents( $pre ) );
		return array(
			'says'   => ZEST_Deposit_Limit::at_most( self::region( $row ) ),
			/* translators: %s: an amount of money */
			'button' => sprintf( __( 'Make it %s', 'zorderz' ), $much ),
			'much'   => $much,
			'notes'  => trim( ZEST_Deposit_Limit::without( $had ) . "\n" . $new['sentence'] ),
		);
	}

	/** The open view's payload: findings (cut), the limit in words, and whether this person may fix it; one: one() of whoever works alone. */
	public static function payload( array $row, array $doc, int $uid ): array {
		$found   = self::findings( $row, $doc );
		$plain   = self::plain_view( $uid );
		$fixable = (bool) array_filter( $found, static function ( $f ) { return ! empty( $f['fixable'] ); } );
		if ( $found && self::somewhere( $row ) ) {
			$open = '' === (string) ( $row['sent_at'] ?? '' ) && empty( $row['accepted_at'] );   // once it is out, there is nothing left to say
			/* translators: %s: a limit, "$1,000 or 10% of the price, whichever is less" */
			$hint = sprintf( __( 'Some states limit a deposit, for example to %s. If yours does, change it. Else send it as it is.', 'zorderz' ), ZEST_Deposit_Limit::describe() );
			return array( 'limit' => '', 'findings' => array(), 'sure' => 0, 'possible' => 0, 'may_fix' => false, 'hint' => $open ? $hint : '' );
		}
		return array(
			'limit'    => ZEST_Deposit_Limit::active() ? ZEST_Deposit_Limit::describe() : '',
			'findings' => $plain ? array() : array_map( static function ( $f ) {
				return array( 'where' => (string) $f['where'], 'words' => self::cut( (string) $f['words'] ), 'why' => (string) $f['why'], 'sure' => ! empty( $f['sure'] ), 'fixable' => ! empty( $f['fixable'] ) );
			}, $found ),
			'sure'     => count( ZEST_Deposit_Rule::blocking( $found ) ),
			'possible' => count( $found ) - count( ZEST_Deposit_Rule::blocking( $found ) ),
			'may_fix'  => $fixable && ! $plain,
		) + ( $found && ! $plain ? array_filter( array( 'one' => array_intersect_key( (array) self::one( $row, $doc ), array( 'says' => 1, 'button' => 1 ) ) ) ) : array() );
	}

	/* ================================================================ ajax */

	public static function ajax_check(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', false );
		list( $doc )       = self::doc_for( $row );
		wp_send_json_success( self::payload( $row, $doc, $uid ) );
	}

	/** The fix of this copy: [ notes, terms, lines, removed, wrote ] and a token binding it to the copy read. */
	private static function fix_of( array $row, array $doc ): array {
		self::use_limit( $row );
		$lines = array();
		foreach ( (array) ( $doc['lines'] ?? array() ) as $l ) {
			$p = ZEST_Payment_Plan::line( $l );
			if ( null !== $p ) {
				$lines[] = array( 'name' => $p[0], 'description' => $p[1], 'qty' => $p[2], 'rate' => $p[2] > 0 ? round( $p[3] / 100 / $p[2], 2 ) : 0 );
			}
		}
		$fix   = ZEST_Deposit_Rule::fix_doc( $doc, $lines );
		$token = hash( 'sha256', (string) wp_json_encode( array( (int) $row['id'], (string) ( $doc['notes'] ?? '' ), (string) ( $doc['terms'] ?? '' ), $lines ) ) );
		return array( $fix, $token, $lines );
	}

	/** zest_dep_fix { id, step: one }: the press of one(). */
	private static function fix_one( array $row, array $doc, int $uid ): void {
		$one = self::one( $row, $doc );
		if ( ! $one ) {
			wp_send_json_error( array( 'code' => 'changed', 'message' => __( 'The estimate changed meanwhile. Look at it once more.', 'zorderz' ) ), 409 );
		}
		self::store_local( $row, $one['notes'], (string) ( $row['terms'] ?? '' ), array(), array() );
		ZEST_Changes::keep( $row, array( ZEST_Changes::words( 'notes', trim( (string) ( $doc['notes'] ?? '' ) ), $one['notes'] ) ), $uid, __( 'The deposit was put right.', 'zorderz' ) );
		/* translators: %s: an amount of money */
		wp_send_json_success( array( 'fixed' => true, 'message' => sprintf( __( 'The deposit is %s now.', 'zorderz' ), $one['much'] ) ) );
	}

	public static function ajax_fix(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		if ( self::plain_view( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'The deposit wording can\'t be fixed in this view. Ask the salesperson or an admin.', 'zorderz' ) ), 403 );
		}
		list( $doc, $from ) = self::doc_for( $row );
		if ( 'one' === ( isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
			self::fix_one( $row, $doc, $uid );
		}
		list( $fix, $token, $lines ) = self::fix_of( $row, $doc );
		list( $notes, $terms, $new_lines, $removed, $wrote ) = $fix;
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : 'preview'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( ! $removed ) {
			wp_send_json_error( array( 'message' => __( 'There is nothing the app can fix here: change it by hand.', 'zorderz' ) ) );
		}
		if ( 'apply' !== $step ) {
			wp_send_json_success( array(
				'token'   => $token,
				'removed' => array_map( array( __CLASS__, 'cut' ), array_map( 'strval', $removed ) ),
				'wrote'   => self::cut( (string) $wrote ),
				'notes'   => self::cut( (string) $notes ),
				'terms'   => self::cut( (string) $terms ),
			) );
		}
		$sent = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( ! hash_equals( $token, $sent ) ) {
			wp_send_json_error( array( 'code' => 'changed', 'message' => __( 'The estimate changed since this preview, so nothing was written. Look at the fix again.', 'zorderz' ) ) );
		}
		$was = $doc;
		// the $0 lines' new words go back on the billing system's own lines, every other field kept
		if ( 'billing' === $from ) {
			$wire = (array) ( $doc['lines'] ?? array() );
			foreach ( $new_lines as $i => $l ) {
				if ( isset( $wire[ $i ] ) && is_array( $wire[ $i ] ) ) {
					$wire[ $i ]['name']        = (string) $l['name'];
					$wire[ $i ]['description'] = (string) $l['description'];
				}
			}
			$res = ZEST_Billing_Doc::put( 'estimate', (string) $row['billing_doc_id'], array( 'notes' => (string) $notes, 'terms' => (string) $terms, 'lines' => ZEST_Billing_Doc::writable_lines( $wire ) ), (string) ( $doc['create_date'] ?? '' ) );
			if ( empty( $res['ok'] ) ) {
				wp_send_json_error( array( 'message' => $res['error'] ) );
			}
			$doc = is_array( $res['doc'] ) && ! empty( $res['doc']['lines'] ) ? $res['doc'] : ( ZEST_Billing_Doc::read( 'estimate', (string) $row['billing_doc_id'] ) ?: $doc );
		}
		self::store_local( $row, (string) $notes, (string) $terms, $new_lines, $lines );
		$as   = static function ( array $all ): array { return array_map( static function ( $l ) { return array( 'unit_cost' => $l['rate'] ) + $l; }, $all ); };
		$told = ZEST_Line_Edits::changed( $as( $lines ), $as( $new_lines ) );
		foreach ( array( 'notes' => $notes, 'terms' => $terms ) as $k => $now ) {
			$had = trim( (string) ( $was[ $k ] ?? '' ) );
			if ( $had !== trim( (string) $now ) ) {
				$told[] = ZEST_Changes::words( $k, $had, trim( (string) $now ) );
			}
		}
		ZEST_Changes::keep( $row, $told, $uid, __( 'The deposit wording was put right.', 'zorderz' ) );
		$row  = ZEST_Access::row( (int) $row['id'] ) ?: $row;
		$left = ZEST_Deposit_Rule::blocking( self::findings( $row, 'billing' === $from ? $doc : self::doc_for( $row, false )[0] ) );
		wp_send_json_success( array(
			'fixed'   => true,
			'message' => $left
				? __( 'The wording is fixed. Still over the limit:', 'zorderz' ) . ' ' . implode( '; ', array_map( static function ( $f ) { return $f['where'] . ' (' . $f['why'] . ')'; }, $left ) ) . '. ' . __( 'That has to be changed by hand.', 'zorderz' )
				: __( 'The deposit wording is fixed. Check it, then approve it again.', 'zorderz' ),
		) );
	}

	/**
	 * This app's copy follows a fix: notes, terms, and the $0 lines' words. $was: the same lines before it. Only one whose words
	 * changed is written, on the same line of the copy (ZEST_Same_Lines): the house's own lines may stand between them there.
	 */
	private static function store_local( array $row, string $notes, string $terms, array $lines, array $was ): void {
		global $wpdb;
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$items = is_array( $items ) ? array_values( $items ) : array();
		$items = array_values( array_filter( $items, 'is_array' ) );
		foreach ( ZEST_Same_Lines::pairs( $was, $items ) as $i => $k ) {
			$l = $lines[ $i ] ?? $was[ $i ];
			if ( array( (string) $l['name'], (string) $l['description'] ) === array( (string) $was[ $i ]['name'], (string) $was[ $i ]['description'] ) ) {
				continue;
			}
			$words = class_exists( 'ZEST_Sizes' ) ? ZEST_Sizes::without_sets( (string) $l['description'] ) : (string) $l['description'];
			$ours  = array_key_exists( 'sub_description', $items[ $k ] ) || ! isset( $items[ $k ]['name'] );
			$items[ $k ][ $ours ? 'description' : 'name' ]            = (string) $l['name'];
			$items[ $k ][ $ours ? 'sub_description' : 'description' ] = $words;
		}
		$data = array( 'notes' => $notes, 'terms' => $terms, 'items_json' => wp_json_encode( $items ), 'updated_at' => current_time( 'mysql', true ), 'seal_hold' => (string) ( $row['seal_hold'] ?? '' ) );
		$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, (int) get_current_user_id() ), $data );
		$wpdb->update( ZEST_DB::estimates_table(), $data, array( 'id' => (int) $row['id'] ) );
	}

	/** The list (admin tier): one page of `own`, `estimate` or `invoice`. { rows, page, more, next: the kind that comes after this one, or '' }. */
	public static function ajax_scan(): void {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Only the admin tier can list the estimates that ask too much up front.', 'zorderz' ) ), 403 );
		}
		$page = isset( $_POST['page'] ) ? max( 0, (int) $_POST['page'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::guard() above
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'own'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::guard() above
		$live = class_exists( 'ZEST_Billing_Doc' ) && ZEST_Billing_Doc::available();
		if ( in_array( $kind, array( 'estimate', 'invoice' ), true ) ) {
			$got = $live ? self::scan_billing( $kind, $page ) : null;
			if ( null === $got ) {
				wp_send_json_error( array( 'message' => __( 'The billing system could not be read just now. Try again in a minute.', 'zorderz' ) ) );
			}
			wp_send_json_success( $got + array( 'page' => $page, 'next' => 'estimate' === $kind ? 'invoice' : '' ) );
		}
		wp_send_json_success( self::scan_own( $page ) + array( 'page' => $page, 'next' => $live ? 'estimate' : '' ) );
	}

	/** Where an estimate of this app stands: accepted, sent (the customer has it), or draft. */
	private static function stage( array $row ): string {
		$st   = (string) ( $row['status'] ?? '' );
		$seen = ZEST_FreshBooks::follow_signal( (int) ( $row['billing_status'] ?? 0 ) );
		if ( 'accepted' === $st || ! empty( $row['accepted_at'] ) || in_array( $seen, array( 'customer_accepted', 'invoiced' ), true ) ) {
			return 'accepted';
		}
		return 'sent' === $st || ! empty( $row['sent_at'] ) || in_array( $seen, array( 'sent', 'viewed', 'replied' ), true ) ? 'sent' : 'draft';
	}

	/** One document as the list shows it. $stage: invoice, accepted, sent, draft, or other. */
	private static function scan_row( string $kind, array $found, string $number, string $customer, string $stage ): array {
		$sure = ZEST_Deposit_Rule::blocking( $found );
		return array(
			'kind'     => $kind,
			'stage'    => $stage,
			'number'   => $number,
			'customer' => $customer,
			'sure'     => count( $sure ),
			'possible' => count( $found ) - count( $sure ),
			'first'    => self::cut( (string) ( $found[0]['where'] . ': ' . $found[0]['words'] ) ),
			'fixable'  => (bool) array_filter( $found, static function ( $f ) { return ! empty( $f['fixable'] ); } ),
		);
	}

	private static function scan_own( int $page ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . ZEST_DB::estimates_table() . " WHERE doc_type = 'estimate' AND ( status NOT IN ('declined','void','accepted','converted') OR ( status = 'accepted' AND COALESCE( accepted_at, created_at ) >= %s ) )" . ZEST_Access::real_sql() . ' ORDER BY id DESC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()); real_sql() one of two fixed texts
			gmdate( 'Y-m-d H:i:s', (int) strtotime( current_time( 'mysql' ) . ' UTC' ) - self::SCAN_DAYS * 86400 ), self::PAGE, $page * self::PAGE
		), ARRAY_A );
		$out = array();
		foreach ( $rows as $row ) {
			list( $doc ) = self::doc_for( $row, false );
			$found       = self::findings( $row, $doc );
			if ( $found ) {
				$out[] = array( 'id' => (int) $row['id'] ) + self::scan_row( 'own', $found, (string) $row['billing_doc_num'], (string) $row['customer_name'], self::stage( $row ) );
			}
		}
		return array( 'rows' => $out, 'more' => count( $rows ) === self::PAGE );
	}

	/** One page of the billing system's own documents, or null when it does not answer. Its filters are not relied on: the day, the state and what is owed are read off each. */
	private static function scan_billing( string $kind, int $page ): ?array {
		$since = gmdate( 'Y-m-d', time() - self::SCAN_DAYS * 86400 );
		$got   = ZEST_Billing_Doc::list_page( $kind, array( 'date_min' => $since ), $page + 1, false, 25 );
		if ( null === $got ) {
			return null;
		}
		$t0    = microtime( true );
		$reads = 0;
		$out   = array();
		foreach ( $got['items'] as $doc ) {
			$id = (string) preg_replace( '/\D/', '', (string) ( $doc['id'] ?? ( $doc[ $kind . 'id' ] ?? '' ) ) );
			if ( '' === $id || 0 !== (int) ( $doc['vis_state'] ?? 0 ) || substr( (string) ( $doc['create_date'] ?? '' ), 0, 10 ) < $since ) {
				continue;
			}
			$row = ZEST_Billing_View::local_row( $doc, $kind );   // an invoice: the estimate it was made from
			$job = 0;
			$at  = 'invoice';
			if ( 'estimate' === $kind ) {
				$is = $row ? '' : ZEST_FreshBooks::status_signal( $doc );
				if ( $row || 'invoiced' === $is || ZEST_Billing_Doc::is_invoiced( $doc ) || 'declined' === strtolower( (string) ( $doc['ui_status'] ?? '' ) ) ) {
					continue;   // read with this app's own, or its invoice is what counts now, or turned down
				}
				$at = array( 'customer_accepted' => 'accepted', 'sent' => 'sent', 'viewed' => 'sent', 'replied' => 'sent', 'draft' => 'draft' )[ $is ] ?? 'other';
			} else {
				$owed = is_array( $doc['outstanding'] ?? null ) ? ( $doc['outstanding']['amount'] ?? 0 ) : ( $doc['outstanding'] ?? 0 );
				if ( ! is_numeric( $owed ) || (float) $owed <= 0.004 ) {
					continue;
				}
				$est = (string) ( $doc['estimateid'] ?? '' );
				if ( ZEST_Deposit_Rule::needs_estimate( $doc ) ) {   // its deposit is measured against the whole job
					$whole = $row ? self::doc_for( $row, false )[0] : null;
					if ( null === $whole && $reads < self::SCAN_READS && microtime( true ) - $t0 < 40 ) {
						$reads++;
						$whole = ZEST_Billing_Doc::read( 'estimate', $est );
					}
					$job = is_array( $whole ) ? ZEST_Deposit_Rule::base( $whole ) : 0;
				}
			}
			$state = $row ? (string) ( $row['customer_state'] ?? '' ) : (string) ( $doc['province'] ?? '' );
			self::use_limit( array( 'customer_state' => $state ) );
			$found = ZEST_Deposit_Rule::doc_findings( class_exists( 'ZEST_Terms_Note' ) ? ZEST_Terms_Note::unread( $doc, 0 ) : $doc, $job );
			if ( $found ) {
				$name  = trim( (string) ( $doc['fname'] ?? '' ) . ' ' . (string) ( $doc['lname'] ?? '' ) );
				$out[] = array( 'id' => $id ) + self::scan_row( $kind, $found, (string) ( $doc[ $kind . '_number' ] ?? '' ), '' !== $name ? $name : (string) ( $doc['organization'] ?? '' ), $at );
			}
		}
		return array( 'rows' => $out, 'more' => $page + 1 < min( self::SCAN_PAGES, $got['pages'] ), 'pages' => min( self::SCAN_PAGES, $got['pages'] ) );
	}
}
