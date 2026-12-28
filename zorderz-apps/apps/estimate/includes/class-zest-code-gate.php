<?php
/**
 * ZEST_Code_Gate - nothing is saved, and nothing goes out, with the code of a private detail where its words belong.
 *
 * The Ai is sent a code in place of a customer's name, phone, email address or street. The router reads those back, whatever
 * brackets the Ai wrote around them (ZDZ_Private_Codes); this is the last look, at the save, for a code that got through all the
 * same: a page that was open since before, one the Ai spoilt, one somebody copied. It stands at the head of every road that saves
 * an estimate, before the billing system or this app's own table is asked for anything, and says which box to look at.
 *
 *   of_estimate( raw )            a new estimate, from the app or the chat, or one of several; a finished paper that is brought in
 *   of_change( doc, was )         a change by words, or lines put on an estimate that waited for them: what is new on it
 *   of_lines( lines, was, words ) the same for lines changed on the screen, with the reference and the notes
 *   of_customer( fields )         a customer who is corrected
 *
 * Each answers '' or the sentence that refuses. A line that already stood on the estimate does not hold back a change of another
 * one; what is typed or read now does.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Code_Gate {

	/** The words of a line that anybody reads: the customer, the team, the field staff. */
	const LINE = array( 'name', 'description', 'sub_description', 'notes', 'dimensions', 'measurements' );

	/** A customer's own fields, as the screen, the chat and the row name them. */
	const WHO = array( 'name', 'first_name', 'last_name', 'org', 'company', 'organization', 'email', 'phone', 'street', 'address', 'city', 'state', 'zip' );

	private static function on(): bool {
		return class_exists( 'ZDZ_Private_Codes' );
	}

	/** @param array $raw as ZEST_Dashboard::create_core() takes it, or a paper as ZEST_Doc_Renderer::import_estimate() does */
	public static function of_estimate( array $raw ): string {
		$no = self::of_customer( ( is_array( $raw['customer'] ?? null ) ? $raw['customer'] : array() ) + array_filter( $raw, static function ( $k ) {
			return is_string( $k ) && 0 === strpos( $k, 'customer_' );   // the chat's estimate, and an older page's, name them so
		}, ARRAY_FILTER_USE_KEY ) );
		return '' !== $no ? $no : self::of_lines( (array) ( $raw['line_items'] ?? ( $raw['items'] ?? array() ) ), array(), array( $raw['notes'] ?? '', $raw['reference'] ?? '', $raw['terms'] ?? '' ) );
	}

	/**
	 * @param array $doc the changed estimate, as ZEST_Dashboard::commit_update() takes it
	 * @param array $row this app's row, as it is
	 */
	public static function of_change( array $doc, array $row ): string {
		$was = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		return self::of_lines( (array) ( $doc['line_items'] ?? array() ), is_array( $was ) ? $was : array(), array( $doc['notes'] ?? '', $doc['reference'] ?? '' ), array( $row['notes'] ?? '', $row['reference'] ?? '' ) );
	}

	/**
	 * @param array[]  $lines the lines about to be saved
	 * @param array[]  $was   the lines as they stood
	 * @param string[] $words the notes and the reference about to be saved
	 * @param string[] $were  the same as they stood
	 */
	public static function of_lines( array $lines, array $was = array(), array $words = array(), array $were = array() ): string {
		if ( ! self::on() ) {
			return '';
		}
		$stood = array_flip( self::texts( $was, $were ) );
		foreach ( self::texts( $lines, $words ) as $s ) {
			if ( ! isset( $stood[ $s ] ) && ZDZ_Private_Codes::in_words( $s ) ) {
				return __( 'One of the lines, the reference, or the notes has a code in it (like [[c:123]]) where words belong. Put the words there, then try again. Nothing was saved.', 'zorderz' );
			}
		}
		return '';
	}

	/** Every text of these lines, and each line of text of these words (a line added to the notes is new, the rest is not). */
	private static function texts( array $lines, array $words ): array {
		$out = array();
		foreach ( $lines as $l ) {
			foreach ( is_array( $l ) ? self::LINE : array() as $k ) {
				if ( is_string( $l[ $k ] ?? null ) && '' !== $l[ $k ] ) {
					$out[] = $l[ $k ];
				}
			}
			foreach ( is_array( $l ) && is_array( $l['side'] ?? null ) ? $l['side'] : array() as $s ) {   // which side it is on, for the team (ZEST_Side_Notes)
				if ( is_string( $s ) && '' !== $s ) {
					$out[] = $s;
				}
			}
		}
		foreach ( $words as $w ) {
			foreach ( is_string( $w ) ? (array) preg_split( '/\r\n|\r|\n/', $w ) : array() as $one ) {
				if ( '' !== trim( (string) $one ) ) {
					$out[] = (string) $one;
				}
			}
		}
		return $out;
	}

	/** @param array $who [ field => text ] */
	public static function of_customer( array $who ): string {
		if ( ! self::on() ) {
			return '';
		}
		$fields = array();
		foreach ( $who as $k => $v ) {
			$name = is_string( $k ) ? (string) preg_replace( '/^customer_/', '', $k ) : '';
			if ( is_string( $v ) && in_array( $name, self::WHO, true ) ) {
				$fields[ $k ] = $v;
			}
		}
		return ZDZ_Private_Codes::in_customer( $fields )
			? __( 'The customer\'s name or address has a code in it (like [[c:123]]) where the words belong. Type the words in that box, then try again. Nothing was saved.', 'zorderz' )
			: '';
	}
}
