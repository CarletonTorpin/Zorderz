<?php
/**
 * ZEST_Rounded - a price that somebody asked for is another one now, because the business rounds its prices: said where it
 * happened, in a sentence with both prices, so that nobody has to guess.
 *
 *   said( was, now )       the sentences for lines before and after the rounding (ZEST_Chat_Lines::house_prices()); none for a
 *                          price it left alone
 *   made( res, uid, for )  what was read, on its way to the screen: ZEST_Screen_Lines::as_made(), with those sentences beside it
 *
 * They name prices, so they are only for somebody who sees prices.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Rounded {

	/** So many prices are named one by one; of more than that, how many. */
	const MOST = 4;

	/** @param array $was, $now the same lines under the same keys */
	public static function said( array $was, array $now ): array {
		$price = static function ( $l ): ?float { return is_array( $l ) && is_numeric( $l['unit_price'] ?? null ) ? (float) $l['unit_price'] : null; };
		$out   = array();
		foreach ( $now as $k => $l ) {
			$to   = $price( $l );
			$from = $price( $was[ $k ] ?? null );
			if ( null === $to || null === $from || abs( $to - $from ) < 0.005 ) {
				continue;
			}
			$name = array_filter( array( $l['description'] ?? '', $l['sub_description'] ?? '' ), static function ( $w ) { return is_scalar( $w ) && '' !== trim( (string) $w ); } );
			$name = trim( (string) preg_replace( '/\s+/u', ' ', (string) reset( $name ) ) );
			/* translators: 1: the prices are rounded to steps of this amount, 2: the price that was asked for, 3: what the line is, 4: its price now */
			$out[] = sprintf( self::how(), ZEST_Line_Edits::money( (float) ZDZ_Doc_Conventions::get( 'rounding.price.increment', 0 ) ), ZEST_Line_Edits::money( $from ), $name, ZEST_Line_Edits::money( $to ) );
		}
		$out = array_values( array_unique( $out ) );
		if ( count( $out ) > self::MOST ) {
			$more  = count( $out ) - self::MOST + 1;
			$out   = array_slice( $out, 0, self::MOST - 1 );
			/* translators: %s: how many prices */
			$out[] = sprintf( __( 'Your business rounds its prices, and that changed %s more here.', 'zorderz' ), $more );
		}
		return $out;
	}

	/** The sentence, by which way the business rounds. */
	private static function how(): string {
		switch ( (string) ZDZ_Doc_Conventions::get( 'rounding.price.mode', 'ceil' ) ) {
			case 'floor':
				/* translators: 1: an amount, 2: the price that was asked for, 3: what the line is, 4: its price now */
				return __( 'Your business rounds its prices down to the last %1$s, so %2$s for "%3$s" is %4$s.', 'zorderz' );
			case 'round':
				/* translators: 1: an amount, 2: the price that was asked for, 3: what the line is, 4: its price now */
				return __( 'Your business rounds its prices to the nearest %1$s, so %2$s for "%3$s" is %4$s.', 'zorderz' );
			default:
				/* translators: 1: an amount, 2: the price that was asked for, 3: what the line is, 4: its price now */
				return __( 'Your business rounds its prices up to the next %1$s, so %2$s for "%3$s" is %4$s.', 'zorderz' );
		}
	}

	/** $for: as for ZEST_Screen_Lines::as_made(). A reading that is opened again has its sentences already. */
	public static function made( array $res, int $uid, int $for = 0 ): array {
		$was = $res['estimate']['line_items'] ?? null;
		$res = ZEST_Screen_Lines::as_made( $res, $uid, $for );
		if ( ! is_array( $was ) || ! ZEST_Chat_Lines::rounds() || empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			return $res;
		}
		$said = self::said( $was, (array) $res['estimate']['line_items'] );
		return $said ? array( 'warnings' => array_values( array_unique( array_merge( (array) ( $res['warnings'] ?? array() ), $said ), SORT_REGULAR ) ) ) + $res : $res;
	}
}
