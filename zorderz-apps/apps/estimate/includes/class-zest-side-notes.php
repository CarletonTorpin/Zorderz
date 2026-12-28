<?php
/**
 * ZEST_Side_Notes - which side something is on: for the team, never for the customer.
 *
 * Some work depends on a side: the water comes in at the left of a sink, the plug of an oven is at its right, a van gets its
 * lettering on the driver's side. Whoever visits writes it down, the team needs it, and the customer never does. A business
 * that has such a thing names it here; the side is then kept on the line for the team ($li['side'], shown in the review as
 * "Team only" and written in the CRM note under the line), and the words that said it are taken out of the text the customer
 * reads.
 *
 * The business's list (option zest_side_notes, rules.yml `estimates.side_notes`; empty: nothing is asked of the Ai and no
 * line is read), one entry a thing with a side:
 *
 *   name       how the team reads it: "Water connection"
 *   words      the words that name the part whose side is said: [ connection, inlet ]
 *   on         what the part is on, as people say it before the part: [ sink, kitchen sink ] (may be left out)
 *   seen_from  the two places left and right are said from, the usual one first: [ front, back ]. Any two words the
 *              team uses: [ stage, audience ] for a theater
 *   opposite   a second part that goes on the other side (may be left out):
 *                name    "Drain"
 *                words   the words that name it, where the notes give its side themselves
 *                items   words of the lines that have it; without any it is never worked out
 *
 *   line( $li, $cfg )   reads what the Ai answered ($li['sides']) and the words in the line's text, and keeps
 *                       side { text, notes: [ { id, side (from the usual place), said, view, opposite, from, conflict } ] }
 *   text( $li )         the words kept for the team; '' for none
 *
 * Pure: no service is called. "left", "right" and the small words between are English, as the rest of the parser's are.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Side_Notes {

	const OPT = 'zest_side_notes';

	const MOST = 5;

	/** The business's list, checked; none until it has one. */
	public static function config(): array {
		$out = (array) self::clean( function_exists( 'get_option' ) ? get_option( self::OPT, array() ) : array() );
		return function_exists( 'apply_filters' ) ? (array) apply_filters( 'zest_side_notes', $out ) : $out;
	}

	/** A list as it is kept, or null when something in it cannot be read. */
	public static function clean( $v ): ?array {
		if ( ! is_array( $v ) || count( $v ) > self::MOST ) {
			return null;
		}
		$out = array();
		foreach ( array_values( $v ) as $i => $row ) {
			$name  = is_array( $row ) ? self::label( $row['name'] ?? '' ) : '';
			$words = is_array( $row ) ? self::words( $row['words'] ?? array() ) : null;
			$on    = is_array( $row ) ? self::words( $row['on'] ?? array() ) : null;
			$from  = is_array( $row ) ? self::words( $row['seen_from'] ?? array( 'front', 'back' ), false ) : null;
			$opp   = is_array( $row ) ? ( $row['opposite'] ?? array() ) : null;
			if ( '' === $name || ! $words || null === $on || null === $from || 2 !== count( $from ) || ! is_array( $opp ) ) {
				return null;
			}
			if ( $opp ) {
				$opp = array( 'name' => self::label( $opp['name'] ?? '' ), 'words' => self::words( $opp['words'] ?? array() ), 'items' => self::words( $opp['items'] ?? array() ) );
				if ( '' === $opp['name'] || null === $opp['words'] || null === $opp['items'] ) {
					return null;
				}
			}
			$out[] = array( 'id' => 's' . ( $i + 1 ), 'name' => $name, 'words' => $words, 'on' => $on, 'seen_from' => $from, 'opposite' => $opp );
		}
		return $out;
	}

	private static function label( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return '' !== $v && strlen( $v ) <= 60 && ! preg_match( '/[<>\r\n]/', $v ) ? $v : '';
	}

	/** Words or short phrases, lower case, the longest first unless their order means something; null when one is no word. */
	private static function words( $v, bool $longest_first = true ): ?array {
		$out = array();
		foreach ( is_array( $v ) ? $v : array( $v ) as $w ) {
			$w = is_scalar( $w ) ? mb_strtolower( trim( (string) $w ) ) : '';
			if ( ! preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} \-]{0,39}$/u', $w ) ) {
				return null;
			}
			$out[ $w ] = strlen( $w );
		}
		if ( $longest_first ) {
			arsort( $out );
		}
		return array_map( 'strval', array_slice( array_keys( $out ), 0, 40 ) );
	}

	private static function any_of( array $words ): string {
		return '(?:' . implode( '|', array_map( static function ( $w ) { return str_replace( ' ', '\s+', preg_quote( $w, '/' ) ); }, $words ) ) . ')';
	}

	/** The words that say this part's side. $bare: "right-hand" alone says it too (the business has only one such part). */
	private static function part_re( array $note, bool $bare ): string {
		$part = self::any_of( $note['words'] );
		$on   = $note['on'] ? '(?:the\s+)?(?:(?:existing|old|current|\p{L}{2,20}[\'\x{2019}]s)\s+)?' . self::any_of( $note['on'] ) . '\'?s?\s+' : '(?:the\s+)?(?:(?:existing|old|current)\s+)';
		$one  = array_filter( $note['on'], static function ( $w ) { return false === strpos( $w, ' ' ); } );   // "right-hand kitchen sink" still sells a kitchen sink
		$end  = self::any_of( array_merge( $note['words'], $one ) );
		$mid  = $one ? '(?:' . self::any_of( $one ) . '\s+)?' : '';
		$hand = '(left|right)\s*-?\s*hand(?:ed)?' . ( $bare ? '(?:\s+' . $mid . $end . ')?' : '\s+' . $mid . $end );
		return '/[\s,;(-]*\b(?:' . $on . ')?(?:' . $part . '\s+(?:is\s+)?(?:on\s+the\s+)?(left|right)(?:\s*-?\s*hand)?(?:\s+side)?|' . $hand
			. '|(left|right)\s+(?:side\s+)?' . $part . ')\b(?:\s*\((?:as\s+)?(?:seen\s+)?from\s+(?:the\s+)?(' . self::any_of( $note['seen_from'] ) . ')\))?[\s.,;)]*/iu';
	}

	private static function opposite_re( array $words ): string {
		$w = self::any_of( $words );
		return '/[\s,;(-]*\b(?:' . $w . '\s+(?:is\s+)?(?:on\s+the\s+)?(left|right)(?:\s+side)?|(left|right)\s+(?:side\s+)?' . $w . ')\b[\s.,;)]*/iu';
	}

	private static function other( string $side ): string {
		return 'left' === $side ? 'right' : ( 'right' === $side ? 'left' : '' );
	}

	private static function side( $v ): string {
		$v = is_scalar( $v ) ? strtolower( trim( (string) $v ) ) : '';
		return in_array( $v, array( 'left', 'right' ), true ) ? $v : '';
	}

	/** Does the line name one of these? */
	private static function names( array $li, array $words ): bool {
		return $words && 1 === preg_match( '/(?<![\p{L}\p{N}])' . self::any_of( $words ) . '/iu', (string) ( $li['description'] ?? '' ) . ' ' . (string) ( $li['sub_description'] ?? '' ) );
	}

	/** One line: its sides kept for the team, the words that said them taken off the customer's text. */
	public static function line( array $li, ?array $cfg = null ): array {
		$cfg   = null === $cfg ? self::config() : $cfg;
		$asked = array();
		foreach ( is_array( $li['sides'] ?? null ) ? $li['sides'] : array() as $s ) {
			if ( is_array( $s ) && is_scalar( $s['of'] ?? null ) ) {
				$asked[ (string) $s['of'] ] = $s;
			}
		}
		unset( $li['sides'] );
		$desc = (string) ( $li['description'] ?? '' );
		$meta = ! empty( $li['is_discount'] ) || preg_match( '/\b(?:location|discount|credit)\b/i', $desc )
			|| ( class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'is_metadata_line' ) && ZDZ_Doc_Conventions::is_metadata_line( $desc, $li['unit_price'] ?? 0 ) );
		if ( ! $cfg || $meta ) {
			return $li;
		}
		$kept = array();
		$said = array();
		foreach ( $cfg as $note ) {
			$row = self::one( $li, $note, $asked[ $note['id'] ] ?? array(), 1 === count( $cfg ) );
			if ( $row ) {
				$said[] = $row['text'];
				unset( $row['text'] );
				$kept[] = $row;
			}
		}
		if ( $kept ) {   // nothing said: nothing new (what an earlier pass kept stays)
			$li['side'] = array( 'text' => implode( '. ', $said ), 'notes' => $kept );
		}
		return $li;
	}

	/** One part's side on one line, whose texts lose the words that said it; null when nothing says one. */
	private static function one( array &$li, array $note, array $asked, bool $bare ): ?array {
		list( $ref, $alt ) = $note['seen_from'];
		$side = self::side( $asked['side'] ?? '' );
		$view = is_scalar( $asked['seen_from'] ?? null ) && mb_strtolower( trim( (string) $asked['seen_from'] ) ) === $alt ? $alt : $ref;
		$opp  = $note['opposite'] ? self::side( $asked['opposite_side'] ?? '' ) : '';
		$part = self::part_re( $note, $bare );
		$back = $note['opposite'] && $note['opposite']['words'] ? self::opposite_re( $note['opposite']['words'] ) : '';
		foreach ( array( 'sub_description', 'notes', 'description' ) as $f ) {
			$was = $t = (string) ( $li[ $f ] ?? '' );
			if ( preg_match( $part, $t, $m ) ) {
				if ( '' === $side ) {
					$side = self::side( ( $m[1] ?? '' ) ?: ( ( $m[2] ?? '' ) ?: ( $m[3] ?? '' ) ) );
					$view = mb_strtolower( (string) preg_replace( '/\s+/', ' ', $m[4] ?? '' ) ) === $alt ? $alt : $view;
				}
				$t = (string) preg_replace( $part, ' ', $t );
			}
			if ( '' !== $back && preg_match( $back, $t, $m ) ) {
				$opp = '' !== $opp ? $opp : self::side( ( $m[1] ?? '' ) ?: ( $m[2] ?? '' ) );
				$t   = (string) preg_replace( $back, ' ', $t );
			}
			if ( $t !== $was ) {
				$t        = trim( (string) preg_replace( '/[ \t]{2,}/', ' ', $t ), " \t-,;" );
				$li[ $f ] = (string) preg_replace( '/\s+([,.;)])/', '$1', $t );
			}
		}
		if ( '' === $side && '' === $opp ) {
			return null;
		}
		$at      = '' !== $side && $view !== $ref ? self::other( $side ) : $side;   // from the usual place
		$has     = $note['opposite'] && self::names( $li, $note['opposite']['items'] );
		$worked  = $has ? self::other( $at ) : '';
		$there   = '' !== $opp ? $opp : $worked;
		$clash   = '' !== $opp && '' !== $worked && $opp !== $worked;
		$parts   = array();
		if ( '' !== $side ) {
			$parts[] = $view !== $ref
				/* translators: 1: a part, 2: left|right as said, 3: the place it was seen from, 4: left|right from the usual place, 5: the usual place */
				? sprintf( __( '%1$s: %2$s as seen from %3$s (%4$s from %5$s)', 'zorderz' ), $note['name'], $side, $view, $at, $ref )
				/* translators: 1: a part, 2: left|right, 3: the place it was seen from */
				: sprintf( __( '%1$s: %2$s (as seen from %3$s)', 'zorderz' ), $note['name'], $side, $ref );
		}
		if ( $has && '' !== $there ) {
			$parts[] = sprintf( '%1$s: %2$s ', $note['opposite']['name'], $there ) . ( '' !== $opp ? __( '(as the notes say)', 'zorderz' ) : __( '(on the other side)', 'zorderz' ) );
		}
		$text = implode( ' - ', $parts );
		if ( $clash ) {
			/* translators: 1: a part, 2: the side the notes give, 3: the other part, 4: its side, 5: the side that implies */
			$text .= '. ' . sprintf( __( 'CHECK: the notes put "%1$s" on the %2$s, but "%3$s" on the %4$s means %5$s.', 'zorderz' ), $note['opposite']['name'], $opp, $note['name'], $at, $worked );
		}
		return array(
			'id'       => $note['id'],
			'side'     => $at,
			'said'     => $side,
			'view'     => $view,
			'opposite' => $has ? $there : '',
			'from'     => '' !== $opp ? 'notes' : ( '' !== $worked ? 'worked out' : '' ),
			'conflict' => $clash,
			'text'     => $text,
		);
	}

	/** Every line of a parse. */
	public static function apply( array $items, ?array $cfg = null ): array {
		$cfg = null === $cfg ? self::config() : $cfg;
		foreach ( $items as $k => $li ) {
			if ( is_array( $li ) ) {
				$items[ $k ] = self::line( $li, $cfg );
			}
		}
		return $items;
	}

	/** What a stored line keeps for the team. */
	public static function text( $li ): string {
		$t = is_array( $li ) && is_array( $li['side'] ?? null ) ? ( $li['side']['text'] ?? '' ) : '';
		return is_scalar( $t ) ? trim( (string) $t ) : '';
	}

	/** The Ai's instruction, only when the business has such a thing ('' otherwise). */
	public static function prompt_block( ?array $cfg = null ): string {
		$cfg = null === $cfg ? self::config() : $cfg;
		if ( ! $cfg ) {
			return '';
		}
		$p = array( "## Sides (team only)\nWhen the notes say on which side one of these is, add it to that line's \"sides\": [ { \"of\": \"<id>\", \"side\": \"left\" or \"right\" } ]. NEVER write any of it in description, sub_description or notes: those reach the customer." );
		foreach ( $cfg as $note ) {
			list( $ref, $alt ) = $note['seen_from'];
			$row = '- "' . $note['id'] . '": ' . $note['name'] . ' (said as: ' . implode( ', ', $note['words'] ) . ( $note['on'] ? '; on: ' . implode( ', ', $note['on'] ) : '' ) . '). Left and right are as seen from ' . $ref
				. ', unless the notes say the person looked from ' . $alt . '; then also "seen_from": "' . $alt . '".';
			if ( $note['opposite'] ) {
				$row .= ' If the notes give the side of ' . $note['opposite']['name'] . ' as well, put it in "opposite_side".';
			}
			$p[] = $row;
		}
		return implode( "\n", $p );
	}
}
