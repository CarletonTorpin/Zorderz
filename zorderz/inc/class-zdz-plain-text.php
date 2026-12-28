<?php
/**
 * ZDZ_Plain_Text: a "<" that somebody typed stays a "<".
 *
 * WordPress cleans typed text with sanitize_text_field() and sanitize_textarea_field(). When the text holds a "<" that
 * begins no tag ("gap < 3 in"), they write everything after it as HTML: the quotes, the ampersands and the
 * apostrophes in the rest of the note are stored, and later read, as "&quot;", "&amp;" and "&#039;". And where a ">" follows
 * ("<36 in and >20 in") they take all that stands between for a tag. This listens to both and gives the words back as they
 * were typed. Tags are still taken out, as WordPress takes them out: one begins with a letter, "/", "!", or "?".
 *
 * A "<" is given back with a space behind it ("<3" is kept as "< 3"). No browser reads that as the start of a tag, whatever the
 * cleaning has brought to stand there; and strip_tags(), which much text goes through once more on its way (the chat's
 * question, a title, a line of an email), takes "<3 in at the left door" for a tag that never ends and drops all of it. At the
 * very end of the text it stays WordPress's "&lt;", since nobody can tell what will be written behind it.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Plain_Text {

	/** Stands for a "<" that begins no tag while WordPress cleans the rest. */
	const KEEP = "\u{F0F1}";

	/**
	 * Stands for the "%" of "50%deposit" and "25%each", which WordPress takes for a code of an address ("%de") and cuts out. Behind a
	 * number, and before two letters: what such a code stands for is no letter and no sign of a tag (they are all below "%80").
	 */
	const SHARE = "\u{F0F2}";

	public static function init(): void {
		add_filter( 'sanitize_text_field', array( __CLASS__, 'line' ), 5, 2 );
		add_filter( 'sanitize_textarea_field', array( __CLASS__, 'lines' ), 5, 2 );
	}

	public static function line( $clean, $typed ) {
		return self::back( $clean, $typed, 'sanitize_text_field' );
	}

	public static function lines( $clean, $typed ) {
		return self::back( $clean, $typed, 'sanitize_textarea_field' );
	}

	/** @param mixed $clean what WordPress made of it. @param mixed $typed as it came in. */
	private static function back( $clean, $typed, string $cleaner ) {
		if ( ! is_string( $clean ) || ! is_string( $typed ) || ( false === strpos( $typed, '<' ) && false === strpos( $typed, '%' ) ) ) {
			return $clean;
		}
		$marked = self::mark( (string) $typed );
		if ( null === $marked ) {
			return $clean;
		}
		$again = $cleaner( $marked ); // nothing left in it that reads as an open tag, so this does not come here twice
		$back  = preg_replace_callback(
			'/' . self::KEEP . '(?=(.)?)/su',
			static function ( $m ) {
				$next = $m[1] ?? '';
				return '' === $next ? '&lt;' : ( ' ' === $next ? '<' : '< ' );
			},
			(string) $again
		);
		return is_string( $back ) ? str_replace( self::SHARE, '%', $back ) : $clean;
	}

	/**
	 * The text with every "<" that begins no tag, and every "%" that begins no code, marked, or null when there is none to give
	 * back. PURE.
	 *
	 * None begins where something else stands behind it than a letter, "/", "!", or "?" (nor a "%", behind which a code may
	 * stand that the cleaning takes away), nor where no ">" comes before the next "<": WordPress's own test of a tag that never
	 * closes.
	 */
	public static function mark( string $s ): ?string {
		if ( false !== strpos( $s, self::KEEP ) || false !== strpos( $s, self::SHARE ) ) {
			return null;
		}
		$n   = 0;
		$k   = 0;
		$out = preg_replace( '/<(?![a-z\/!?%])|<(?![^<>]*>)/iu', self::KEEP, $s, -1, $n );
		$out = is_string( $out ) ? preg_replace( '/(?<=\d)%(?=[a-f]{2})/iu', self::SHARE, $out, -1, $k ) : null;
		return is_string( $out ) && $n + $k > 0 ? $out : null;
	}
}

ZDZ_Plain_Text::init();
