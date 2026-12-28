<?php
/**
 * ZEST_Chat_Card: an estimate opened in the chat, and what its card can change.
 *
 *   estimate.card (a read verb the chat's page asks, not the Ai)   the paper, as this app shows it to the person, and beside it
 *                    each line with its quantity and price, what the person may change, and whether it can be sent now
 *   preview_change() and save()   the page's own changes, { base, changes: [{ type: qty|rate, line, to }] }, on the verb
 *                    `estimate.modify`: shown line by line, then saved on Confirm by the rules and through the road of the
 *                    app's own editor (ZEST_Line_Edits), with no Ai in it. An estimate that changed since the card was
 *                    drawn is not written.
 *                    A change asked for in words is worked out before the card is shown (ZEST_Dashboard::compute_update_preview()):
 *                    the card says each difference and both totals, and what was worked out is held whole, so that Confirm
 *                    writes that and nothing else.
 *   preview_make()   what `estimate.create` would make: the lines with their prices as they are saved, and the total
 *   preview_send()   what `estimate.send` would do, before Confirm: which copy goes, and to which address. Another address or
 *                    another copy by the time of the press is not sent (sends_the_same()). One goes out with one card: another that
 *                    was asked for in the same breath is named.
 *   preview_attach() which estimate gets which address
 *
 * A card names one estimate, and what runs is that one: a number and an id that are not of the same estimate have no card, nor has
 * one that was deleted or archived in the billing system, nor anything with a number that cannot be read (ZEST_Chat_Lines).
 *
 * The rules are the app's: whose estimate it is (ZEST_Access::may_open), the person's rights to prices and quantities, and
 * for sending the approved copy (ZEST_Approve::send_refusal). Never the shared device or an account in Privacy View.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-chat-lines.php';

class ZEST_Chat_Card {

	/** The registry's row for estimate.card. */
	public static function row(): array {
		return array(
			'verb'          => 'estimate.card',
			'provider'      => 'estimate-creator',
			'app'           => defined( 'ZEST_APP_ID' ) ? ZEST_APP_ID : 'estimate-creator',
			'tier'          => 'staff',
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'outside'       => false,
			'needs_app'     => true,
			'summary'       => 'One estimate as its card in the chat shows it. Args: {"estimate_number"}.',
			'callback'      => array( __CLASS__, 'card' ),
		);
	}

	private static function closed_to( int $uid ): bool {
		return $uid <= 0 || ZEST_Access::is_kiosk( $uid ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	/** [ row, document, 'billing' | 'local' ] of an estimate the person may open, or the refusal in words. */
	private static function opened( array $payload, int $uid ) {
		if ( self::closed_to( $uid ) ) {
			return __( 'Estimates cannot be opened from this account here.', 'zorderz' );
		}
		list( $row, $no ) = ZEST_ZANA_Bridge::own_row( (string) ( $payload['estimate_number'] ?? '' ), $uid );
		if ( ! $row ) {
			return $no;
		}
		list( $doc, $from ) = ZEST_Deposit_Check::doc_for( $row );
		return array( $row, $doc, $from );
	}

	/** The billing system holds it and could not be read just now: what this app keeps may be old, so nothing is changed on it. */
	private static function unread( array $row, string $from ): bool {
		return 'billing' !== $from && '' !== (string) ( $row['billing_doc_id'] ?? '' );
	}

	private static function rights( array $doc, int $uid ): array {
		return ZEST_Line_Edits::rights( $doc, 'estimate', ZEST_Access::field_permissions( $uid ), ZEST_Access::is_admin_tier( $uid ), ! ZEST_Billing_View::sees_prices( $uid ) );
	}

	/** @return array { ok, doc: the paper (ZEST_Doc_Reader::shape()), card } */
	public static function card( array $payload ): array {
		$uid = ZEST_ZANA_Bridge::acting_uid( $payload );
		$got = self::opened( $payload, $uid );
		if ( is_string( $got ) ) {
			return array( 'ok' => false, 'success' => false, 'message' => $got );
		}
		list( $row, $doc, $from ) = $got;
		$lines  = ZEST_Line_Edits::lines_from_doc( $doc );
		$prices = ZEST_Billing_View::sees_prices( $uid );
		$rights = self::rights( $doc, $uid );
		$unread = self::unread( $row, $from );
		$paper  = 'billing' === $from ? $doc : $doc + array(
			'organization' => (string) ( $row['customer_name'] ?? '' ),
			'street'       => (string) ( $row['customer_street'] ?? '' ),
			'city'         => (string) ( $row['customer_city'] ?? '' ),
			'province'     => (string) ( $row['customer_state'] ?? '' ),
			'code'         => (string) ( $row['customer_zip'] ?? '' ),
			'create_date'  => (string) ( ! empty( $row['doc_date'] ) ? $row['doc_date'] : ( $row['created_at'] ?? '' ) ),
			'po_number'    => (string) ( $row['reference'] ?? '' ),
			'amount'       => $unread ? null : ZEST_Doc_Renderer::row_total( $row ),
		);
		$show = array();
		foreach ( $lines as $l ) {
			$show[] = array( 'name' => self::cut( (string) $l['name'] ), 'qty' => $l['qty'], 'rate' => $prices ? $l['rate'] : null );
		}
		$sent  = '' !== (string) ( $row['sent_at'] ?? '' ) || ! empty( $row['accepted_at'] ) || in_array( (string) ( $row['status'] ?? '' ), array( 'sent', 'accepted', 'converted', 'declined', 'void' ), true );
		$email = ZEST_FreshBooks::clean_email( $row['customer_email'] ?? '' );
		$wait  = '';
		$gone  = 'billing' === $from ? ZEST_Billing_Doc::gone( $doc, (string) $row['billing_doc_num'] ) : '';
		if ( ! $sent ) {
			$no   = $unread || 'billing' !== $from ? null : ZEST_Approve::send_refusal( $row, $doc, $uid );
			$wait = $no ? (string) $no['message'] : ( '' === $email ? __( 'It has no email address, so it cannot be sent.', 'zorderz' ) : '' );
		}
		$out = array(
			'ok'      => true,
			'success' => true,
			'doc'     => ZEST_Doc_Reader::shape( $paper, 'estimate', $uid, $uid ),
			'card'    => array(
				'number' => (string) $row['billing_doc_num'],
				'status' => ZEST_Lists::word( $row ),
				'base'   => ZEST_Line_Edits::base_hash( $lines, (string) ( $doc['notes'] ?? '' ) ),
				'lines'  => $show,
				'can'    => array(
					'qty'  => ! $unread && ! empty( $rights['qty'] ),
					'rate' => ! $unread && ! empty( $rights['price'] ),
					'send' => ! $sent && 'billing' === $from && '' === $wait,
				),
				'email'  => $email,
				'note'   => $unread ? __( 'The billing system could not be read just now. This is the copy kept here.', 'zorderz' ) : ( 'billing' !== $from ? '' : ( '' !== $gone ? $gone : $wait ) ),
			),
		);
		$out['doc']['number'] = (string) $row['billing_doc_num'];
		return class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::deep( $out ) : $out;
	}

	private static function cut( string $s ): string {
		return class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $s ) : $s;
	}

	/** The page's changes, plain: quantities and prices of lines by their place, nothing else. */
	private static function clean( $changes ): array {
		$out = array();
		foreach ( array_slice( array_filter( (array) $changes, 'is_array' ), 0, ZEST_Line_Edits::MAX_CHANGES ) as $c ) {
			if ( in_array( $c['type'] ?? '', array( 'qty', 'rate' ), true ) && is_numeric( $c['line'] ?? null ) && is_scalar( $c['to'] ?? null ) ) {
				$out[] = array( 'type' => (string) $c['type'], 'line' => (int) $c['line'], 'to' => mb_substr( trim( (string) $c['to'] ), 0, 20 ) );
			}
		}
		return $out;
	}

	/** What the page's changes come to: [ row, doc, from, lines, applied ], or why not, in words. */
	private static function worked_out( array $payload, int $uid ) {
		$got = self::opened( $payload, $uid );
		if ( is_string( $got ) ) {
			return $got;
		}
		list( $row, $doc, $from ) = $got;
		if ( self::unread( $row, $from ) ) {
			return __( 'The billing system could not be read just now, so nothing was changed. Try again in a minute.', 'zorderz' );
		}
		$lines = ZEST_Line_Edits::lines_from_doc( $doc );
		if ( ! hash_equals( ZEST_Line_Edits::base_hash( $lines, (string) ( $doc['notes'] ?? '' ) ), (string) ( $payload['base'] ?? '' ) ) ) {
			return __( 'The estimate changed since you opened it, so nothing was changed. Open it again.', 'zorderz' );
		}
		$res = ZEST_Line_Edits::apply( $lines, self::clean( $payload['changes'] ?? array() ), self::rights( $doc, $uid ) );
		return empty( $res['ok'] ) ? (string) $res['error'] : array( $row, $doc, $from, $lines, $res );
	}

	/** So many changes in words are worked out for one answer of the chat: each of them asks the Ai. */
	const WORKED_OUT = 3;

	/**
	 * What Confirm would write on an estimate: each line that changes, and the total before and after.
	 *
	 * @param array $said { nth: which change of this kind in the answer it is }
	 */
	public static function preview_change( array $payload, array $said = array() ): array {
		if ( ! isset( $payload['changes'] ) ) {
			return (int) ( $said['nth'] ?? 1 ) > self::WORKED_OUT
				? array( 'ok' => false, 'message' => __( 'That is a lot at once. Confirm these changes first, then ask for the next one.', 'zorderz' ) )
				: self::preview_words( $payload );
		}
		$uid = ZEST_ZANA_Bridge::acting_uid( $payload );
		$got = self::worked_out( $payload, $uid );
		if ( is_string( $got ) ) {
			return array( 'ok' => false, 'message' => $got );
		}
		list( $row, $doc, , $lines, $res ) = $got;
		$prices = ZEST_Billing_View::sees_prices( $uid );
		$say    = ZEST_Line_Edits::summary( $res['log'], $prices );
		if ( $prices ) {
			/* translators: 1: an amount before, 2: an amount after */
			$say[] = sprintf( __( 'The lines come to %1$s now, and to %2$s after it.', 'zorderz' ), ZEST_Line_Edits::money( ZEST_Line_Edits::total( $lines ) ), ZEST_Line_Edits::money( ZEST_Line_Edits::total( $res['lines'] ) ) );
			$say   = array_merge( $say, class_exists( 'ZEST_Tax' ) ? self::with_tax( ZEST_Tax::names_on( (array) ( $doc['lines'] ?? array() ) ) ) : array() );
		}
		return array(
			'ok'    => true,
			'args'  => array( 'estimate_number' => (string) $row['billing_doc_num'], 'base' => (string) $payload['base'], 'changes' => self::clean( $payload['changes'] ), 'card' => bin2hex( random_bytes( 8 ) ) ),   // each card is a save of its own
			/* translators: 1: an estimate's number, 2: a customer's name */
			'what'  => sprintf( __( 'change estimate #%1$s for %2$s', 'zorderz' ), (string) $row['billing_doc_num'], (string) $row['customer_name'] ),
			'lines' => $say,
		);
	}

	/**
	 * The estimate an action is for: [ row, '' ], or [ null, what to ask ]. By its number; an id beside it has to be of the same
	 * estimate. Several numbers at once are asked about.
	 */
	private static function the_one( array $payload, int $uid ): array {
		$numbers = ZEST_Chat_Lines::numbers( $payload );
		if ( count( $numbers ) > 1 ) {
			/* translators: %s: numbers of estimates, "#1042, #1045" */
			return array( null, sprintf( __( 'That names more than one estimate (%s). Tell me which one first.', 'zorderz' ), '#' . implode( ', #', array_slice( $numbers, 0, 6 ) ) ) );
		}
		list( $row, $why ) = ZEST_ZANA_Bridge::own_row( $numbers[0] ?? '', $uid );
		if ( ! $row ) {
			return array( null, $why );
		}
		$id = $payload['estimate_id'] ?? ( $payload['estimateId'] ?? '' );
		$id = is_scalar( $id ) ? ltrim( (string) preg_replace( '/^\D{0,14}(?=\d+$)/', '', trim( (string) $id ) ), '0' ) : '?';
		if ( '' !== $id && ! in_array( $id, array( (string) $row['id'], (string) ( $row['billing_doc_id'] ?? '' ), ltrim( (string) $row['billing_doc_num'], '0' ) ), true ) ) {
			/* translators: %s: an estimate's number */
			return array( null, sprintf( __( 'Two estimates got mixed up there, so nothing was put up. Ask me again for #%s alone.', 'zorderz' ), (string) $row['billing_doc_num'] ) );
		}
		return array( $row, '' );
	}

	/** Why an estimate with these lines would not be saved for this person, before a card is shown for it; '' when it would. */
	public static function may_not_make( array $items, int $uid ): string {
		if ( ! class_exists( 'ZEST_Dashboard' ) || ! method_exists( 'ZEST_Dashboard', 'assess_zero_total' ) ) {
			return '';
		}
		$zero = ZEST_Dashboard::assess_zero_total( $items, $uid, array( 'is_operator' => user_can( $uid, 'zest_create_zero_estimates' ) && ! ZEST_Access::is_admin_tier( $uid ), 'path' => 'create', 'zero_ok' => true ) );
		return empty( $zero['allow'] ) ? (string) $zero['refuse_message'] : '';
	}

	/** A change asked for in words, worked out: each difference with its words, both totals, and the changed estimate itself, held for Confirm. */
	private static function preview_words( array $payload ): array {
		$no  = static function ( string $why ): array { return array( 'ok' => false, 'message' => $why ); };
		$uid = ZEST_ZANA_Bridge::acting_uid( $payload );
		if ( self::closed_to( $uid ) ) {
			return $no( __( 'Estimates cannot be opened from this account here.', 'zorderz' ) );
		}
		if ( ! class_exists( 'ZEST_Dashboard' ) ) {
			return $no( __( 'Estimates can\'t be changed from the chat just now.', 'zorderz' ) );
		}
		list( $row, $why ) = self::the_one( $payload, $uid );
		if ( ! $row ) {
			return $no( $why );
		}
		$ask = array(
			'estimate_number' => (string) $row['billing_doc_num'],
			'estimate_id'     => (int) $row['id'],
			'instruction'     => is_scalar( $payload['instruction'] ?? null ) ? (string) $payload['instruction'] : '',
			'image_urls'      => array(),   // a photo is read under New estimate, where its measurements are looked over
		);
		$pre = ZEST_Dashboard::compute_update_preview( $ask, $uid );
		if ( empty( $pre['ok'] ) ) {
			return $no( '' !== (string) ( $pre['error'] ?? '' ) ? (string) $pre['error'] : __( 'The change could not be worked out, and nothing was changed. Try again.', 'zorderz' ) );
		}
		if ( ! empty( $pre['needs_review'] ) || ! empty( $pre['warnings'] ) ) {
			return $no( trim( implode( ' ', array_filter( (array) ( $pre['warnings'] ?? array() ), 'is_string' ) ) . ' ' . __( 'That change needs a look first, so nothing was changed. Open the estimate in Estimates to make it.', 'zorderz' ) ) );
		}
		$doc  = (array) ( $pre['preview'] ?? array() );
		$held = wp_json_encode( $doc );
		if ( ! is_string( $held ) ) {
			return $no( __( 'The change could not be worked out, and nothing was changed. Try again.', 'zorderz' ) );
		}
		$row  = (array) ZEST_Access::row( (int) $pre['id'] );
		$say  = array();
		foreach ( ZEST_Line_Edits::changed( self::as_printed( (array) ( $pre['was']['lines'] ?? array() ) ), self::as_printed( (array) ( $doc['line_items'] ?? array() ) ) ) as $r ) {
			$one   = (string) ( ZEST_Line_Edits::summary( array( $r ) )[0] ?? '' );
			$say[] = 'text' === $r['type'] ? $one . ': ' . ( '' !== $r['after'] ? $r['after'] : __( 'nothing', 'zorderz' ) ) : $one . ( 'add' === $r['type'] && null !== $r['after_amount'] ? ', ' . ZEST_Line_Edits::money( $r['after_amount'] ) : '' );
		}
		$say = array_merge( $say, (array) ( $pre['also'] ?? array() ) );
		foreach ( array( 'reference' => __( 'Reference:', 'zorderz' ), 'notes' => __( 'Notes:', 'zorderz' ) ) as $k => $label ) {
			if ( array_key_exists( $k, $doc ) && trim( (string) $doc[ $k ] ) !== trim( (string) ( $row[ $k ] ?? '' ) ) ) {
				$say[] = $label . ' ' . trim( (string) $doc[ $k ] );
			}
		}
		if ( ! $say ) {
			return $no( trim( implode( ' ', (array) ( $pre['rounded'] ?? array() ) ) . ' ' . __( 'Nothing on the estimate would change by that. Say which line it is, and what it should be.', 'zorderz' ) ) );
		}
		$say = array_merge( $say, (array) ( $pre['rounded'] ?? array() ) );
		/* translators: 1: an amount before, 2: an amount after */
		array_unshift( $say, sprintf( __( 'The lines come to %1$s now, and to %2$s after it.', 'zorderz' ), ZEST_Line_Edits::money( $pre['was']['total'] ?? 0 ), ZEST_Line_Edits::money( $pre['total'] ?? 0 ) ), ...self::with_tax( (array) ( $pre['tax'] ?? array() ) ) );
		return array(
			'ok'    => true,
			'args'  => array( 'estimate_number' => (string) $pre['number'], 'estimate_id' => (int) $pre['id'], 'worked_out' => $held, 'confirm_hash' => (string) $pre['confirm_hash'] ),
			/* translators: 1: an estimate's number, 2: a customer's name */
			'what'  => sprintf( __( 'change estimate #%1$s for %2$s', 'zorderz' ), (string) $pre['number'], (string) ( $row['customer_name'] ?? '' ) ),
			'lines' => array_map( array( __CLASS__, 'cut' ), $say ),   // an access code in a line never stands in a chat
		);
	}

	/** Lines with the words the customer reads: a line's note is among them where the business prints notes. */
	private static function as_printed( array $lines ): array {
		return array_map( static function ( $l ) {
			return is_array( $l ) ? array( 'sub_description' => ZEST_Sizes::customer_text( $l ) ) + $l : $l;
		}, $lines );
	}

	/** What `estimate.create` would make: whose it is, its lines and prices as they are saved, and what they come to. */
	public static function preview_make( array $payload ): array {
		$got  = ZEST_ZANA_Bridge::create_from_chat( array( 'confirmed' => false ) + array_diff_key( $payload, array( 'worked_out' => 1 ) ) );
		$held = empty( $got['ok'] ) ? false : wp_json_encode( $got['make'] );
		if ( ! is_string( $held ) ) {
			return array( 'ok' => false, 'message' => (string) ( empty( $got['ok'] ) ? $got['message'] : __( 'The estimate could not be worked out, and nothing was made. Try again.', 'zorderz' ) ) );
		}
		$est    = (array) $got['make'];
		$prices = ZEST_Billing_View::sees_prices( ZEST_ZANA_Bridge::acting_uid( $payload ) );
		$c      = array_map( static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; }, (array) $est['customer'] );
		$name   = trim( (string) $est['customer_name'] );
		$say    = array_merge( $prices || ! array_filter( array_column( $est['line_items'], 'unit_price' ) ) ? (array) $got['flags'] : array(), array_filter( array(
			implode( ', ', array_filter( array( $c['org'] ?? '', $c['email'] ?? '', $c['phone'] ?? '', $c['street'] ?? '', $c['city'] ?? '', $c['state'] ?? '', $c['zip'] ?? '' ), 'strlen' ) ),
		), 'strlen' ) );
		$house  = self::of_the_house( (array) ( $got['preview']['line_items'] ?? array() ) );
		$lines  = array_merge( $est['line_items'], $house[0] );
		if ( $prices ) {
			/* translators: %s: an amount */
			$say[] = sprintf( __( 'The lines come to %s.', 'zorderz' ), ZEST_Line_Edits::money( ZEST_Dashboard::compute_doc_total( $lines ) ) );
			$say   = array_merge( $say, self::its_tax( $lines ) );
		}
		foreach ( $lines as $l ) {
			$sub   = ZEST_Sizes::customer_text( $l );
			$note  = trim( (string) ( $l['notes'] ?? '' ) );
			$words = implode( ', ', array_filter( array( trim( (string) $l['description'] ), trim( $sub ), trim( (string) ( $l['dimensions'] ?? '' ) ), false === mb_stripos( $sub, $note ) ? $note : '' ), 'strlen' ) );
			$n     = ZEST_Line_Edits::fmt( $l['quantity'] ?? 1 );
			/* translators: 1: how many, 2: what, 3: the price of one */
			$say[] = $prices ? sprintf( __( '%1$s × %2$s at %3$s', 'zorderz' ), $n, $words, ZEST_Line_Edits::money( is_numeric( $l['unit_price'] ?? null ) ? $l['unit_price'] : 0 ) ) : $n . ' × ' . $words;
		}
		if ( $house[1] ) {
			/* translators: %s: words that stand on every estimate of this business */
			$say[] = sprintf( __( 'Also on it, as always: %s.', 'zorderz' ), rtrim( implode( '; ', $house[1] ), '.' ) );
		}
		foreach ( array( 'reference' => __( 'Reference:', 'zorderz' ), 'notes' => __( 'Notes:', 'zorderz' ) ) as $k => $label ) {
			if ( '' !== trim( (string) $est[ $k ] ) ) {
				$say[] = $label . ' ' . trim( (string) $est[ $k ] );
			}
		}
		return array(
			'ok'    => true,
			'args'  => array( 'worked_out' => $held ),
			/* translators: %s: a customer's name */
			'what'  => '' !== $name ? sprintf( __( 'make an estimate for %s', 'zorderz' ), $name ) : __( 'make an estimate', 'zorderz' ),
			'lines' => array_map( array( __CLASS__, 'cut' ), array_values( $say ) ),
		);
	}

	/** The lines that the business puts on every estimate, beside those that were asked for: [ the ones with a price, the names of the others ]. */
	private static function of_the_house( array $paper ): array {
		$own  = array_filter( $paper, static function ( $l ) { return ! empty( $l['is_metadata'] ); } );
		$free = array_filter( $own, static function ( $l ) { return 0.0 === (float) ( $l['unit_price'] ?? 0 ); } );
		return array( array_values( array_diff_key( $own, $free ) ), array_values( array_filter( array_map( 'trim', array_map( 'strval', array_column( $free, 'description' ) ) ), 'strlen' ) ) );
	}

	/** The tax of a new estimate with these lines, in one sentence; none where the business lists no tax. */
	private static function its_tax( array $lines ): array {
		if ( ! class_exists( 'ZEST_Tax' ) || ! ZEST_Tax::on() ) {
			return array();
		}
		$got = ZEST_Tax::rows( ZEST_Tax::stamp( $lines ) );
		$say = array();
		foreach ( array_filter( $got['rows'], static function ( $r ) { return 0 !== $r['tax']; } ) as $r ) {
			$what  = ZEST_Tax::label( $r, ZEST_Line_Edits::money( $r['net'] / 100 ) );
			/* translators: 1: a tax and the amount it is on, "VAT 19% on 840.34", 2: the tax itself, an amount */
			$say[] = ! empty( $r['inside'] ) ? $what . ': ' . ZEST_Line_Edits::money( $r['tax'] / 100 ) . '.' : sprintf( __( '%1$s comes on top: %2$s.', 'zorderz' ), $what, ZEST_Line_Edits::money( $r['tax'] / 100 ) );
		}
		if ( 0 !== $got['added'] ) {
			/* translators: %s: an amount, with the tax */
			$say[] = sprintf( __( 'In all, %s.', 'zorderz' ), ZEST_Line_Edits::money( ZEST_Dashboard::compute_doc_total( $lines ) + $got['added'] / 100 ) );
		}
		return $say ? array( implode( ' ', $say ) ) : array();
	}

	/** The taxes on an estimate that stands, by name (ZEST_Tax::names_on()): do they come on top of the amounts on the card, or are they in them? */
	private static function with_tax( array $names ): array {
		return array_filter( array(
			/* translators: %s: names of taxes, "VAT 19%" */
			empty( $names[0] ) ? '' : sprintf( __( 'Tax comes on top of that: %s.', 'zorderz' ), implode( ', ', $names[0] ) ),
			/* translators: %s: names of taxes, "VAT 19%" */
			empty( $names[1] ) ? '' : sprintf( __( 'Tax is inside these prices: %s.', 'zorderz' ), implode( ', ', $names[1] ) ),
		), 'strlen' );
	}

	/** The person pressed Confirm on those changes. */
	public static function save( array $payload, int $uid ): array {
		$got = self::worked_out( $payload, $uid );
		if ( is_string( $got ) ) {
			return array( 'ok' => false, 'error' => $got );
		}
		list( $row, $doc, $from, , $res ) = $got;
		if ( 'billing' === $from ) {
			$changes = self::clean( $payload['changes'] );
			$card    = is_string( $payload['card'] ?? null ) ? $payload['card'] : '';
			$batch   = substr( hash( 'sha256', wp_json_encode( array( 'chat', $uid, $row['id'], $payload['base'], $changes, $card ) ) ), 0, 48 );   // the same card is the same save
			list( $ok, $out ) = ZEST_Billing_View::save( 'estimate', (string) $row['billing_doc_id'], (string) $payload['base'], $batch, '', $changes, $uid, array(), true );
			if ( ! $ok ) {
				return array( 'ok' => false, 'error' => empty( $out['moved'] ) ? (string) $out['message'] : __( 'The estimate changed since you opened it, so nothing was changed. Open it again.', 'zorderz' ) );
			}
			if ( ! empty( $out['already'] ) ) {   // this card was pressed before, and the estimate stands once more as it stood then
				/* translators: %s: estimate number */
				return array( 'ok' => false, 'error' => sprintf( __( 'This was done before, and estimate #%s was changed back since. Nothing was changed now. Make the change again if you want it.', 'zorderz' ), (string) $row['billing_doc_num'] ) );
			}
			$note = trim( (string) ( $out['verify_note'] ?? '' ) . ' ' . (string) ( $out['sizes'] ?? '' ) );
		} else {
			ZEST_Line_Edits::store_here( $row, $doc, $res, array(), $uid );
			$note = '';
		}
		/* translators: %s: estimate number */
		$said = sprintf( __( 'Estimate #%s is changed.', 'zorderz' ), (string) $row['billing_doc_num'] );
		if ( '' !== (string) ( $row['approved_fp'] ?? '' ) ) {
			$said .= ' ' . __( 'Approve it again before it is sent.', 'zorderz' );
		}
		return array( 'ok' => true, 'number' => (string) $row['billing_doc_num'], 'message' => trim( $said . ' ' . $note ) );
	}

	/** Why nothing is put up for an estimate that is not in the billing system any more; '' when it is, or when that cannot be asked just now. */
	private static function gone( array $row ): string {
		if ( ! class_exists( 'ZEST_Deposit_Check' ) || '' === (string) ( $row['billing_doc_id'] ?? '' ) ) {
			return '';
		}
		list( $doc, $from ) = ZEST_Deposit_Check::doc_for( $row );
		return 'billing' === $from ? ZEST_Billing_Doc::gone( $doc, (string) $row['billing_doc_num'] ) : '';
	}

	/** The other estimates of this person that they asked to have sent in the same breath, and that no other card of the answer sends. */
	private static function others_to_send( array $row, array $named, array $said, int $uid ): array {
		$mine = static function ( string $n ) use ( $uid ): string {
			return (string) ( ZEST_ZANA_Bridge::own_row( $n, $uid )[0]['billing_doc_num'] ?? '' );
		};
		$have = array( ZDZ_Doc_Number::key( (string) $row['billing_doc_num'] ) => true );
		foreach ( (array) ( $said['beside'] ?? array() ) as $args ) {
			$first = is_array( $args ) ? ZEST_Chat_Lines::numbers( $args )[0] ?? '' : '';
			$have[ ZDZ_Doc_Number::key( '' !== $first ? $mine( $first ) : '' ) ] = true;
		}
		$words = is_string( $said['message'] ?? null ) ? $said['message'] : '';
		if ( 1 === preg_match( '/\b(?:send|sent|email|mail)\b/i', $words ) && preg_match_all( '~(?:(?<not>\b(?:not|except|without|instead of|but|like|from|for|replaces?)\s+(?:the\s+)?(?:estimate\s+)?)|(?<![\p{L}\p{N}.,/_-]))#?' . ZDZ_Doc_Number::TYPED . '~iu', $words, $m, PREG_SET_ORDER ) ) {
			foreach ( array_slice( $m, 0, 12 ) as $x ) {
				$named[] = '' === $x['not'] ? (string) end( $x ) : '';
			}
		}
		$out = array();
		foreach ( $named as $n ) {
			$n = '' !== $n ? $mine( $n ) : '';
			$k = ZDZ_Doc_Number::key( $n );
			if ( '' !== $k && ! isset( $have[ $k ] ) ) {
				$have[ $k ] = true;
				$out[]      = $n;
			}
		}
		return array_slice( $out, 0, 5 );
	}

	/**
	 * What sending would do: to whom, and which estimate. ZEST_Approve::send() asks every check again on Confirm.
	 *
	 * @param array $said { message: the person's own words, beside: the arguments of the other sendings in the same answer }
	 */
	public static function preview_send( array $payload, array $said = array() ): array {
		$uid = ZEST_ZANA_Bridge::acting_uid( $payload );
		if ( self::closed_to( $uid ) ) {
			return array( 'ok' => false, 'message' => __( 'Estimates cannot be sent from this account here.', 'zorderz' ) );
		}
		$named            = ZEST_Chat_Lines::numbers( $payload );
		list( $row, $no ) = self::the_one( array( 'estimate_number' => $named[0] ?? '' ) + array_intersect_key( $payload, array( 'estimate_id' => 1, 'estimateId' => 1 ) ), $uid );
		$no               = $row ? self::gone( $row ) : $no;
		if ( '' !== $no ) {
			return array( 'ok' => false, 'message' => $no );
		}
		$email = ZEST_FreshBooks::clean_email( $row['customer_email'] ?? '' );
		if ( '' === $email ) {
			return array( 'ok' => false, 'message' => __( 'It has no email address, so it cannot be sent.', 'zorderz' ) );
		}
		return array(
			'ok'    => true,
			'args'  => array( 'estimate_number' => (string) $row['billing_doc_num'], 'to' => $email, 'copy' => (string) ( $row['approved_fp'] ?? '' ) ),
			/* translators: 1: an estimate's number, 2: a customer's name */
			'what'  => sprintf( __( 'email estimate #%1$s to %2$s', 'zorderz' ), (string) $row['billing_doc_num'], (string) ( $row['customer_name'] ?? '' ) ),
			/* translators: %s: an email address */
			'lines' => array_merge( array( sprintf( __( 'To: %s', 'zorderz' ), $email ) ), array_map( static function ( string $n ): string {
				/* translators: %s: another estimate's number */
				return sprintf( __( 'One estimate goes out at a time. After this one, ask me for #%s.', 'zorderz' ), $n );
			}, self::others_to_send( $row, array_slice( $named, 1 ), $said, $uid ) ) ),
		);
	}

	/** What `estimate.attach_email` would do: which estimate, whose, and the address as it would be written. */
	public static function preview_attach( array $payload ): array {
		$uid = ZEST_ZANA_Bridge::acting_uid( $payload );
		if ( self::closed_to( $uid ) ) {
			return array( 'ok' => false, 'message' => __( 'Estimates cannot be opened from this account here.', 'zorderz' ) );
		}
		$email            = ZEST_FreshBooks::clean_email( $payload['email'] ?? '' );
		list( $row, $no ) = self::the_one( $payload, $uid );
		$no               = $row ? self::gone( $row ) : $no;
		if ( '' !== $no || '' === $email ) {
			return array( 'ok' => false, 'message' => '' !== $no ? $no : __( 'Give a valid email to put on the estimate.', 'zorderz' ) );
		}
		return array(
			'ok'    => true,
			'args'  => array( 'estimate_number' => (string) $row['billing_doc_num'], 'email' => $email ),
			/* translators: 1: an estimate's number, 2: a customer's name */
			'what'  => sprintf( __( 'put an email address on estimate #%1$s for %2$s', 'zorderz' ), (string) $row['billing_doc_num'], (string) ( $row['customer_name'] ?? '' ) ),
			/* translators: %s: an email address */
			'lines' => array( sprintf( __( 'Email: %s', 'zorderz' ), $email ) ),
		);
	}

	/** Would a press send what its card said: the same approved copy to the same address? '' when it would, else why it is not sent. Asked for without a card (another caller of the verb), there is nothing to compare. */
	public static function sends_the_same( array $payload, array $row ): string {
		if ( ! isset( $payload['to'], $payload['copy'] ) ) {
			return '';
		}
		if ( (string) $payload['to'] !== ZEST_FreshBooks::clean_email( $row['customer_email'] ?? '' ) ) {
			return __( 'The email address on this estimate has changed since, so it was not sent. Ask again, and look at the address.', 'zorderz' );
		}
		return hash_equals( (string) ( $row['approved_fp'] ?? '' ), (string) $payload['copy'] ) ? '' : __( 'Another copy of this estimate has been approved since, so it was not sent. Look at it, then ask again.', 'zorderz' );
	}
}
