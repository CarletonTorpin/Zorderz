<?php
/**
 * ZEST_Screen_Lines - a new estimate's lines while a person still works on them on the screen, before anything is saved.
 *
 *   zest_lines_again { estimate, job, for }   the lines were changed: the same estimate as it would be saved now. A line without a
 *                                        price asked for one (null) gets the catalog's or the price book's, the price of a whole
 *                                        job follows a changed count, the prices are rounded where the business rounds them,
 *                                        and the taxes are worked out. `for`: the estimate they go on. With a reading's number the
 *                                        lines are kept with it (ZEST_Readings::keep())
 *   zest_left_out { item, word }         something that was left out, read once more with a word from the person: the lines it
 *                                        gives, or why there are none
 *
 * Where the business puts lines with a price on each of its estimates (Document Conventions, estimate.leading and .trailing), the
 * answer has them beside the lines, as `house`: { description, sub_description, unit_price, quantity, first? } each. The screen
 * shows them and counts them, and they are put on when it is saved. Without such lines there is no `house`.
 *
 * Nothing is stored but the reading, and nothing is sent outside but the words the Ai reads.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Screen_Lines {

	const MOST = 2000;   // lines that are worked out at once: more are a mistake

	public static function init(): void {
		add_action( 'wp_ajax_zest_lines_again', array( __CLASS__, 'ajax_again' ) );
		add_action( 'wp_ajax_zest_left_out', array( __CLASS__, 'ajax_left_out' ) );
	}

	/**
	 * What was read, on its way to a screen or a card, with its prices as they will be made where the business rounds prices.
	 * $for: this person's estimate that the lines go on (a line that stands there keeps its price), 0 for a new one.
	 */
	public static function as_made( array $res, int $uid, int $for = 0 ): array {
		$house = ! isset( $res['estimate']['price_hold'] ) && ( isset( $res['house'] ) || self::house_prices() );   // (with its prices taken off, it keeps what was worked out with them)
		if ( ! is_array( $res['estimate']['line_items'] ?? null ) || ! ( $house || ZEST_Chat_Lines::rounds() ) ) {
			return $res;
		}
		$on = self::standing( $for, $uid );
		if ( ZEST_Chat_Lines::rounds() ) {
			$res['estimate']['line_items'] = ZEST_Chat_Lines::as_made( $res['estimate']['line_items'], $on['first'] ? array() : $on['was'] );
		}
		return $house ? self::with_own( $res, $on ) : $res;
	}

	/** Does the business put a line with a price on its estimates? */
	public static function house_prices(): bool {
		return class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::has_priced_lines();
	}

	/**
	 * $res with the priced lines that the business puts on when these are saved, as `house`; without it where there are none.
	 * $on: standing(). In place of priced ones none is put on.
	 */
	private static function with_own( array $res, array $on ): array {
		unset( $res['house'] );
		$lines = array_values( array_filter( (array) $res['estimate']['line_items'], 'is_array' ) );
		$all   = null !== $on['row'] ? ZEST_Put_Lines::with_house( $on['row'], $lines, $on['was'], $on['first'] ) : ZDZ_Doc_Conventions::house_lines( $lines );
		$own   = array();
		$top   = true;
		foreach ( $all as $l ) {
			$put = ! empty( $l['is_metadata'] ) && ! in_array( $l, $lines, true );
			$top = $top && $put;
			if ( $put && 0.0 !== (float) $l['unit_price'] ) {
				$own[] = array_diff_key( $l, array( 'is_metadata' => 1 ) ) + ( $top && $lines ? array( 'first' => true ) : array() );
			}
		}
		return $own ? $res + array( 'house' => $own ) : $res;
	}

	/** The lines of such an answer and the business's own, in the order they are saved in. */
	public static function beside( array $lines, array $house ): array {
		$first = array_filter( $house, static function ( $l ) { return ! empty( $l['first'] ); } );
		return array_merge( array_values( $first ), array_values( $lines ), array_values( array_diff_key( $house, $first ) ) );
	}

	/** What these lines go on: { row, was: the lines that stand there, first: does it wait for its first prices? }. A new one, and one that is somebody else's: no row. */
	private static function standing( int $row_id, int $uid ): array {
		$row = $row_id > 0 ? ZEST_Access::row( $row_id, $uid ) : null;
		$row = is_array( $row ) && ZEST_Access::may_open( $row, $uid ) ? $row : null;
		$was = null !== $row ? ZEST_Put_Lines::standing( $row ) : array();
		return array( 'row' => $row, 'was' => $was, 'first' => null === $row || ZEST_Put_Lines::waits( $row, $was ) );
	}

	/**
	 * The estimate with its lines as they would be saved: { ok, estimate, house?, warnings, tax?, error }. The caller sends it through
	 * the filter zest_parse_result, which works out the taxes and takes the prices off for somebody who sees none. $for: as
	 * for as_made().
	 */
	public static function again( array $estimate, int $uid, int $for = 0 ): array {
		$raw = class_exists( 'ZEST_Rights' ) ? ZEST_Rights::with_prices( $estimate, $uid ) : $estimate;
		if ( null === $raw ) {
			return array( 'ok' => false, 'error' => __( 'The prices of this estimate are not kept any more. Read it again.', 'zorderz' ) );
		}
		$sees  = ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] );
		$stub  = user_can( $uid, 'zest_create_zero_estimates' ) && ! ZEST_Access::is_admin_tier( $uid );   // typed in for somebody else: nothing is priced
		$items = array_values( array_filter( (array) ( $raw['line_items'] ?? array() ), 'is_array' ) );
		if ( count( $items ) > self::MOST ) {
			/* translators: 1: how many lines there may be, 2: how many there are */
			return array( 'ok' => false, 'error' => sprintf( __( 'Prices and taxes are worked out for %1$s lines at most, and these are %2$s. They are all still on this screen. Make two estimates of them.', 'zorderz' ), ZDZ_Business_Profile::number( self::MOST ), ZDZ_Business_Profile::number( count( $items ) ) ) );
		}
		$say   = array();
		foreach ( $items as $k => $li ) {
			$asks = array_key_exists( 'unit_price', $li ) && null === $li['unit_price'];
			unset( $items[ $k ]['ask_price'] );
			if ( $asks || ( ! $sees && (float) ( $li['unit_price'] ?? 0 ) <= 0 ) ) {
				$items[ $k ]['unit_price'] = 0;
				if ( ! $stub ) {
					$one         = self::priced( $items[ $k ] );
					$items[ $k ] = $one['line'];
					$say         = array_merge( $say, $asks ? $one['say'] : array() );
				}
			}
		}
		$items = array_values( ZEST_Price_Book_Lines::still_right( ZEST_Sizes::settle( $items ) ) );
		$house = self::house_prices();
		$on    = $house || ZEST_Chat_Lines::rounds() ? self::standing( $for, $uid ) : array();
		if ( ZEST_Chat_Lines::rounds() ) {
			$typed = $items;
			$items = ZEST_Chat_Lines::as_made( $items, $on['first'] ? array() : $on['was'] );
			foreach ( $sees ? $items : array() as $k => $li ) {
				if ( is_numeric( $li['unit_price'] ?? null ) && abs( (float) $li['unit_price'] - (float) $typed[ $k ]['unit_price'] ) >= 0.005 ) {
					/* translators: 1: what a line is, 2: its price */
					$say[] = sprintf( __( '%1$s: %2$s now. Your business rounds its prices.', 'zorderz' ), trim( (string) ( $li['description'] ?? '' ) ), ZEST_Line_Edits::money( (float) $li['unit_price'] ) );
				}
			}
		}
		$raw['line_items'] = $items;
		$res = array( 'ok' => true, 'estimate' => $raw, 'warnings' => array_values( array_unique( array_merge( $say, ZEST_Sizes::outside( $items ) ) ) ), 'error' => '' );
		return $house ? self::with_own( $res, $on ) : $res;
	}

	/** One line with the price the catalog or the price book has for it, 0 when they have none: { line, say }. */
	private static function priced( array $li ): array {
		$name = is_scalar( $li['description'] ?? null ) ? (string) $li['description'] : '';
		if ( '' === trim( $name ) || ZEST_Price_Book_Lines::skip_line( $li ) ) {
			return array( 'line' => $li, 'say' => array() );
		}
		$price = ZEST_Catalog::price_for_text( $name, array( 'qty' => 1 ), $li );
		if ( null !== $price && $price > 0 ) {
			$li['unit_price'] = $price;
		}
		$book = '' !== ZEST_Price_Book_Lines::family_of( $li ) ? ZEST_Price_Book_Lines::price_families( array( $li ) ) : null; // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- a method of the price book's class, not the removed fam extension
		if ( $book && 1 === count( $book['items'] ) ) {
			return array( 'line' => $book['items'][0], 'say' => $book['flags'] );
		}
		return array( 'line' => $li, 'say' => array() );
	}

	private static function person(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		return $uid;
	}

	private static function json( string $k ): ?array {
		$v = isset( $_POST[ $k ] ) ? json_decode( (string) wp_unslash( $_POST[ $k ] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON whose known fields are read one by one; person() checked the nonce first
		return is_array( $v ) ? $v : null;
	}

	public static function ajax_again(): void {
		$uid = self::person();
		$est = self::json( 'estimate' );
		if ( null === $est ) {
			wp_send_json_error( array( 'message' => __( 'The lines did not arrive. They are still on this screen.', 'zorderz' ) ) );
		}
		$res = self::again( $est, $uid, isset( $_POST['for'] ) ? absint( wp_unslash( $_POST['for'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- person() checked the nonce first
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		if ( class_exists( 'ZEST_Sealed' ) ) {
			ZEST_Sealed::adopt( (string) ( is_scalar( $est['seal_hold'] ?? '' ) ? ( $est['seal_hold'] ?? '' ) : '' ) );
		}
		$res = (array) apply_filters( 'zest_parse_result', $res );
		$job = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- person() checked the nonce first
		if ( $job > 0 ) {
			ZEST_Readings::keep( $job, $uid, (array) $res['estimate'] );
		}
		wp_send_json_success( array(
			'line_items' => (array) $res['estimate']['line_items'],
			'price_hold' => (string) ( $res['estimate']['price_hold'] ?? '' ),
			'seal_hold'  => (string) ( $res['estimate']['seal_hold'] ?? '' ),
			'warnings'   => (array) $res['warnings'],
			'tax'        => $res['tax'] ?? null,
		) + ( isset( $res['house'] ) ? array( 'house' => $res['house'] ) : array() ) );
	}

	/** The words of something that was left out, on one line. */
	public static function words_of( array $item ): string {
		$s   = static function ( $v ): string { return is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) ) : ''; };
		$out = $s( $item['text'] ?? '' );
		if ( '' === $out ) {
			$q   = $item['quantity'] ?? '';
			$out = implode( ', ', array_filter( array( trim( ( is_numeric( $q ) && 1.0 !== (float) $q ? $s( $q ) . ' x ' : '' ) . $s( $item['description'] ?? '' ) ), $s( $item['sub_description'] ?? '' ), is_array( $item['dimensions'] ?? null ) ? implode( ' x ', array_map( $s, $item['dimensions'] ) ) : $s( $item['dimensions'] ?? '' ) ), 'strlen' ) );
		}
		return mb_substr( $out, 0, 1000, 'UTF-8' );
	}

	public static function ajax_left_out(): void {
		$uid  = self::person();
		$item = self::json( 'item' );
		$said = isset( $_POST['word'] ) ? mb_substr( trim( sanitize_text_field( wp_unslash( $_POST['word'] ) ) ), 0, 300, 'UTF-8' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- person() checked the nonce first
		$text = $item ? self::words_of( $item ) : '';
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'There is nothing to read again.', 'zorderz' ) ) );
		}
		$res = ZEST_Background::engine()->parse( $text . ( '' !== $said ? "\n" . $said : '' ), array( 'person_says' => true ) + ZEST_Background::new_ctx( $uid ) );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) $res['error'] ) );
		}
		$why = '';
		foreach ( (array) $res['rejected'] as $r ) {
			$why = '' !== $why ? $why : trim( (string) ( $r['reject_reason'] ?? ( $r['reason'] ?? '' ) ) );
		}
		$res   = (array) apply_filters( 'zest_parse_result', self::as_made( $res, $uid ) );
		$lines = array_values( array_filter( (array) ( $res['estimate']['line_items'] ?? array() ), static function ( $li ) {
			return is_array( $li ) && ! ( class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_metadata_line( (string) ( $li['description'] ?? '' ), (float) ( $li['unit_price'] ?? 0 ) ) );
		} ) );
		wp_send_json_success( array(
			'lines'    => $lines,
			'why'      => $lines ? '' : ( '' !== $why ? $why : __( 'It is still not clear what this is.', 'zorderz' ) ),
			'warnings' => $lines ? (array) $res['warnings'] : array(),
		) );
	}
}
