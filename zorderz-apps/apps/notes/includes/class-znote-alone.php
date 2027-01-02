<?php
/**
 * ZNOTE_Alone - Notes for somebody who runs everything alone.
 *
 * Nobody else could see a note, so nothing asks about that. A day said in the words is the day the note comes back on ("call Pat
 * on Tuesday"), and the sheet says so, with "No reminder" beside it. And because their home screen has the day at the top and no
 * card of this app, what comes up today stands there, as a line that opens the note.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Alone {

	const LONGEST = 90;   // characters of a note on the home screen

	public static function init(): void {
		add_filter( 'zdz_home_day', array( __CLASS__, 'say' ), 40, 3 );
	}

	public static function on(): bool {
		return class_exists( 'ZDZ_Home_Start' ) && ZDZ_Home_Start::alone();
	}

	/**
	 * The day a note speaks of as still to come, Y-m-d, or ''. What was done already is no reminder ("Fixed the gate on Friday").
	 * PURE but for how the business writes a date in figures.
	 */
	public static function day_in( string $body, string $today, int $hour = 12, string $order = '' ): string {
		if ( preg_match( '/\A\s*(?:i |we |he |she |they |\p{Lu}\p{L}+ )?(?:(?!need\b|feed\b|seed\b|weed\b|speed\b|proceed\b|shed\b|bed\b|red\b)\p{L}{2,}ed|was|were|did|met|saw|sold|told|paid|bought|got|went|came|took|made|gave|said|had|left|sent|spoke|built|found)\b/iu', $body ) ) {
			return '';
		}
		$r = ZNOTE_Remind::read( 'remind me to ' . $body, $today, $hour, $order, false );
		return $r && 'date' === $r['when'] && ! $r['bad_day'] && ! $r['unclear'] ? (string) $r['date'] : '';
	}

	/** A note was written: does it say its day? */
	public static function written( int $uid, int $id, string $body ): void {
		if ( ! self::on() || $id <= 0 ) {
			return;
		}
		$day = self::day_in( $body, ZNOTE_Today::today(), (int) ZNOTE_Notes::site_now( 'G' ) );
		if ( '' !== $day ) {
			ZNOTE_Notes::set_when( $uid, $id, 'date', $day, 'said' );
		}
	}

	/** What comes up today, on their home screen. */
	public static function say( $day, $uid = 0, $now = 0 ) {
		$day = is_array( $day ) ? $day : array();
		if ( ! self::on() ) {
			return $day;
		}
		$got = ZNOTE_Today::for_user( (int) $uid );
		foreach ( array_slice( (array) $got['items'], 0, 3 ) as $i => $n ) {
			$day['notes'][] = array(
				'text'  => self::line( (string) ( $n['body'] ?? '' ), (string) ( $n['due'] ?? '' ) ),
				'app'   => ZNOTE_APP_ID,
				'open'  => array( 'note' => (int) ( $n['id'] ?? 0 ) ),
				'order' => 5 + $i,
			);
		}
		return $day;
	}

	/** As it reads on the day it comes up: "call Pat tomorrow" was written the day before. */
	public static function line( string $body, string $due ): string {
		$body = (string) preg_replace_callback( '/\btomorrow\b/iu', static function ( $m ) { return 'T' === $m[0][0] ? 'Today' : 'today'; }, $body );
		/* translators: %s: a note's words */
		return 'yesterday' === $due ? sprintf( __( 'From yesterday: %s', 'zorderz' ), self::short( (string) preg_replace( '/\s*\btoday\b/iu', '', $body ) ) ) : self::short( $body );
	}

	/** In one line, cut behind a word. PURE. */
	public static function short( string $body ): string {
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $body ) );
		if ( mb_strlen( $t ) <= self::LONGEST ) {
			return $t;
		}
		$t = mb_substr( $t, 0, self::LONGEST );
		return rtrim( (string) preg_replace( '/\s\S*\z/u', '', $t ), ' ,.;:' ) . '…';
	}
}
