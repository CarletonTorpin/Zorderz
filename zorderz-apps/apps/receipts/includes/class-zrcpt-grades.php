<?php
/**
 * ZRCPT_Grades -- a material that comes in more than one grade or colour: which of them was fitted, and what the receipt
 * says about it.
 *
 * A material card (ZRCPT_Receipt_Builder::card()) may name its grades and its colours, each with the rows of the
 * specifications that depend on it. One decision then goes to every place that has to agree: the rows of the card, the
 * second card when more than one grade was used, and the sentence about the colour. A card without grades and colours is
 * as it always was, and nothing of this is on any screen.
 *
 * WHERE THE ANSWER COMES FROM
 *   grade    picked by a person (one, or one and another); else what the shop cut for this job (Prep), what the invoice says,
 *            and what the notes of the work say, each of which may name two; else the shop's record of this customer; else the
 *            one grade that older notes of the customer name; else the usual one
 *   colour   picked by a person; else the one colour the shop cut; else the lines and the notes, where a colour that is
 *            not the usual one counts before the usual one; else the usual one
 *
 * WHOSE WORDS THEY ARE. "Light" can be said of another material on the same invoice, or of a lamp. So a line that names this
 * material and no other counts first; one that names none of them counts when the first kind says nothing, and the reviewer
 * is told; one that names another material on this receipt never counts (about()). Notes are read the same way, sentence by
 * sentence (sentences()). A word that is said not to be used is not what was fitted ("not the", "instead of", "remove the
 * old", "was not used": NOT_USED, NOT_AFTER; these words are English). What the shop cut is surely this job's by its number;
 * found by the customer alone it can be another job's: then everything said of this job counts before it, and the reviewer is
 * told.
 *
 * WHERE THEY DO NOT AGREE ON THE GRADE, the receipt prints each grade that the shop, the invoice, or the notes of the work name,
 * side by side, and calls none of them the main one: it says that the records name them, not that they were used. The rows of
 * the card itself that depend on the grade are left out. An older note of the customer (a quote, a first call) is no record
 * of the work: it is told, and not printed beside the others. Whoever makes or reviews the receipt is told, and told which
 * source says what as far as their account may open it (may_see()): an administrator all of it.
 *
 * WHAT IS NEVER DONE
 *   - Nothing is guessed. The usual grade or colour is stated only where the business named one (usual_grade, usual_colour).
 *     Without an answer the receipt leaves out every row that depends on it, and the reviewer is told. So it is with two
 *     colours that do not agree.
 *   - Nothing but the business's own words is printed. A grade's name in Prep is only matched.
 *   - A number alone is no word for a grade: it can be a size or a quantity.
 *
 * Every decision is a plain function of its input.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZRCPT_Grades {

	/** The keys a card may have for this. A card without them has none of the keys. */
	const KEYS = array( 'grades', 'usual_grade', 'colours', 'usual_colour' );

	/** What was picked for a receipt, kept with it: making it again starts from the same choice. */
	const META = '_zrcpt_materials';

	/** What a reviewer has to look at, kept with the receipt: whoever opens it later is told as well (checks()). */
	const LOOK_META = '_zrcpt_materials_look';

	const MAX_GRADES  = 6;
	const MAX_COLOURS = 12;
	const MAX_ID      = 40;

	/** Before a word, with a few words between: what follows was not used, or was taken away. */
	const NOT_USED = '(?:(?:not|no|never|without|instead of|rather than|\p{L}+n[\'\x{2019}]t|declined|(?:chang|switch|upgrad|mov)\p{L}* from|swap\p{L}*)(?: (?!(?:and|but|so|then) )[\p{L}\'\x{2019}]+){0,3}'
		. '|(?:old|existing|previous|former|remov\p{L}*|replac(?:e|es|ed|ing)|(?:tak(?:e|es|ing)|took) (?:off|out|down))(?: (?!(?:and|but|with|by|new|install\p{L}*|use\p{L}*) )[\p{L}\'\x{2019}]+){0,2}) ';

	/** After a word, with at most two words between: it was not used, or was taken away. */
	const NOT_AFTER = 's?(?: \p{L}+){0,2}?:? (?:(?:was|were|is|are|got|has been|have been) )?(?:(?:not|never|no longer) (?:be |being )?(?:used|installed|fitted|needed|wanted|chosen|cut|taken|put)|(?:was|were|is|are)n[\'\x{2019}]t (?:used|installed|fitted|needed|wanted|chosen|cut|taken|put)|removed|taken (?:off|out|down|away)|declined|rejected|cancell?ed|returned|out of stock|replaced(?= (?:by|with) | ?(?:[.,;!]|\z)))(?!\p{L})';

	/* ================================================================== the business's words */

	/**
	 * The grades and colours of a card, checked: only the keys that are set. Null, with the reason, when they cannot be read.
	 *
	 *   grades         [ { id, title, match, specifications, details } ]
	 *                    id              its name, as Prep has it when Prep knows it
	 *                    title           what the receipt calls it (else its id)
	 *                    match           its words in an invoice line or a note
	 *                    specifications  the rows of the card that depend on it
	 *                    details         rows printed only on the second card, when more than one grade was used
	 *   usual_grade    the id of the one that is meant when nobody says another
	 *   colours        [ { id, title, match, specifications } ], usual_colour: the same for colours
	 */
	public static function read( array $raw, &$why = '' ): ?array {
		$why = '';
		$out = array();
		foreach ( array( 'grades' => array( 'usual_grade', self::MAX_GRADES ), 'colours' => array( 'usual_colour', self::MAX_COLOURS ) ) as $list => $of ) {
			$rows = $raw[ $list ] ?? array();
			if ( ! is_array( $rows ) || count( $rows ) > $of[1] ) {
				/* translators: 1: "grades" or "colours", 2: a number */
				$why = sprintf( __( '%1$s is a list of at most %2$d.', 'zorderz' ), $list, $of[1] );
				return null;
			}
			$kept = array();
			foreach ( $rows as $row ) {
				$one = self::one( $row, 'grades' === $list, $why );
				if ( null === $one ) {
					return null;
				}
				if ( isset( $kept[ $one['id'] ] ) ) {
					/* translators: %s: the name of a grade or a colour */
					$why = sprintf( __( '"%s" is there twice.', 'zorderz' ), $one['id'] );
					return null;
				}
				$kept[ $one['id'] ] = $one;
			}
			$usual = self::id( $raw[ $of[0] ] ?? '' );
			if ( '' !== $usual && ! isset( $kept[ $usual ] ) ) {
				/* translators: 1: "usual_grade" or "usual_colour", 2: a name that is not in the list */
				$why = sprintf( __( '%1$s: "%2$s" is not in the list.', 'zorderz' ), $of[0], $usual );
				return null;
			}
			if ( $kept ) {
				$out[ $list ] = array_values( $kept );
			}
			if ( '' !== $usual ) {
				$out[ $of[0] ] = $usual;
			}
		}
		return $out;
	}

	private static function one( $raw, bool $grade, &$why ): ?array {
		$id = self::id( is_array( $raw ) ? ( $raw['id'] ?? '' ) : '' );
		if ( '' === $id ) {
			$why = __( 'A grade or a color needs an id with a letter in it, at most 40 characters.', 'zorderz' );
			return null;
		}
		$known = array_merge( array( 'id', 'title', 'match', 'specifications' ), $grade ? array( 'details' ) : array() );
		$other = array_diff( array_map( 'strval', array_keys( $raw ) ), $known );
		if ( $other ) {
			/* translators: 1: a grade or a colour, 2: a key somebody wrote */
			$why = sprintf( __( '"%1$s" has no "%2$s".', 'zorderz' ), $id, reset( $other ) );
			return null;
		}
		$match = ZRCPT_Receipt_Builder::words( $raw['match'] ?? array(), $why );
		if ( null === $match ) {
			return null;
		}
		foreach ( $match as $word ) {
			if ( ! preg_match( '/\p{L}/u', $word ) ) {
				/* translators: %s: a number somebody listed as a word */
				$why = sprintf( __( '"%s" is a number alone. It can be a size or a quantity: write it with a word.', 'zorderz' ), $word );
				return null;
			}
		}
		$title = ZRCPT_Receipt_Builder::line( $raw['title'] ?? '', 80 );
		$out   = array(
			'id'             => $id,
			'title'          => '' !== $title ? $title : ZRCPT_Receipt_Builder::first_upper( $id ),
			'match'          => $match,
			'specifications' => ZRCPT_Receipt_Builder::rows( $raw['specifications'] ?? array() ),
		);
		return $grade ? $out + array( 'details' => ZRCPT_Receipt_Builder::rows( $raw['details'] ?? array() ) ) : $out;
	}

	/** A name as it is compared: lower case, one line, with a letter in it, or ''. */
	private static function id( $v ): string {
		$v = is_scalar( $v ) ? ZRCPT_Receipt_Builder::lower( ZRCPT_Receipt_Builder::line( $v, 200 ) ) : '';
		return ZRCPT_Receipt_Builder::length( $v ) <= self::MAX_ID && preg_match( '/\p{L}/u', $v ) ? $v : '';
	}

	/* ================================================================== what somebody picked */

	/** The name of a card in a request: from its title, so a card keeps it when others are added. */
	public static function key( array $card ): string {
		return 'm' . substr( md5( ZRCPT_Receipt_Builder::lower( (string) ( $card['title'] ?? '' ) ) ), 0, 12 );
	}

	/** The cards somebody can choose for, for a script: [ { key, title, grades: [ { id, title } ], colours: the same } ]. */
	public static function choices( array $cards ): array {
		$short = static function ( array $rows ): array {
			return array_map( static function ( $r ) { return array( 'id' => $r['id'], 'title' => $r['title'] ); }, $rows );
		};
		$out = array();
		foreach ( $cards as $c ) {
			if ( ! empty( $c['grades'] ) || ! empty( $c['colours'] ) ) {
				$out[] = array( 'key' => self::key( $c ), 'title' => (string) $c['title'], 'grades' => $short( $c['grades'] ?? array() ), 'colours' => $short( $c['colours'] ?? array() ) );
			}
		}
		return $out;
	}

	/**
	 * What was picked, by the cards as they are now: key => { grade, also, colour }, each '' for Auto. Null when a choice is
	 * no longer there: a receipt must not quietly say something else than what was picked.
	 */
	public static function picks( $raw, array $cards ): ?array {
		$out = array();
		foreach ( self::choices( $cards ) as $c ) {
			$mine = is_array( $raw ) && is_array( $raw[ $c['key'] ] ?? null ) ? $raw[ $c['key'] ] : array();
			$pick = array();
			foreach ( array( 'grade' => 'grades', 'also' => 'grades', 'colour' => 'colours' ) as $what => $list ) {
				$v = is_scalar( $mine[ $what ] ?? '' ) ? trim( (string) ( $mine[ $what ] ?? '' ) ) : '';
				if ( '' !== $v && ! in_array( $v, array_column( $c[ $list ], 'id' ), true ) ) {
					return null;
				}
				$pick[ $what ] = $v;
			}
			if ( '' === $pick['grade'] || $pick['grade'] === $pick['also'] ) {
				$pick['grade'] = $pick['also'];
				$pick['also']  = '';
			}
			if ( array_filter( $pick, 'strlen' ) ) {
				$out[ $c['key'] ] = $pick;
			}
		}
		return $out;
	}

	/** The names in a kept choice (picks()) that are no longer among the cards' grades and colours, or whose card is gone. @return string[] */
	public static function gone( $kept, array $cards ): array {
		$there = array();
		foreach ( self::choices( $cards ) as $c ) {
			$there[ $c['key'] ] = array( 'grade' => array_column( $c['grades'], 'id' ), 'colour' => array_column( $c['colours'], 'id' ) );
		}
		$out = array();
		foreach ( is_array( $kept ) ? $kept : array() as $key => $pick ) {
			foreach ( array( 'grade' => 'grade', 'also' => 'grade', 'colour' => 'colour' ) as $what => $list ) {
				$v = is_array( $pick ) && is_scalar( $pick[ $what ] ?? '' ) ? (string) ( $pick[ $what ] ?? '' ) : '';
				if ( '' !== $v && ! in_array( $v, $there[ $key ][ $list ] ?? array(), true ) ) {
					$out[ $v ] = $v;
				}
			}
		}
		return array_map( 'strval', array_values( $out ) );
	}

	/* ================================================================== the decision */

	/**
	 * Which of the invoice's lines speak of this material: { own: those that name it and no other card's, loose: those that name
	 * none, or this one beside another, named: can a line name it at all, others: the other cards }.
	 *
	 * @param string[] $lines  the lines that are work, one text each
	 * @param array[]  $others the other cards on this receipt
	 */
	public static function about( array $card, array $others, array $lines ): array {
		$names = static function ( array $c, string $line ): bool {
			return ZRCPT_Receipt_Builder::has_word( $line, array_merge( $c['match'], array( ZRCPT_Receipt_Builder::lower( (string) $c['title'] ) ) ) );
		};
		$out   = array( 'own' => '', 'loose' => '', 'named' => (bool) $card['match'], 'others' => array_values( $others ) );
		foreach ( $lines as $line ) {
			$mine  = $names( $card, $line );
			$their = (bool) array_filter( $others, static function ( $o ) use ( $names, $line ) { return $names( $o, $line ); } );
			if ( $mine || ! $their ) {
				$out[ $mine && ! $their ? 'own' : 'loose' ] .= $line . "\n";
			}
		}
		return $out;
	}

	/** Notes as sentences, so that what one says of one material is not taken for another; one that names two is cut at "and", "but", and commas. @return string[] */
	private static function sentences( string $notes, array $card, array $others ): array {
		$out = array();
		foreach ( (array) preg_split( '/(?<=[.;!?])\s+|\R/u', $notes, -1, PREG_SPLIT_NO_EMPTY ) as $s ) {
			$n = 0;
			foreach ( $others ? array_merge( array( $card ), $others ) : array() as $c ) {
				$n += ZRCPT_Receipt_Builder::has_word( $s, array_merge( $c['match'], array( ZRCPT_Receipt_Builder::lower( (string) $c['title'] ) ) ) ) ? 1 : 0;
			}
			$out = array_merge( $out, $n > 1 ? (array) preg_split( '/,\s*|\s+(?:and|but)\s+/iu', $s, -1, PREG_SPLIT_NO_EMPTY ) : array( $s ) );
		}
		return $out;
	}

	/**
	 * Which grades and which colour a card is about on this receipt.
	 *
	 * @param array        $card  a checked card
	 * @param array        $pick  picks() of this card: { grade, also, colour }
	 * @param array        $cut   what the shop cut, by Prep's names: { grade: string[], color: string[] }, the most of it first, ''
	 *                            as a grade is Prep's usual one; sure: found by this job's number; doubt: this customer has
	 *                            records, and none can be told to be this job's (ZPREP_Plan_Preview::cut_for())
	 * @param string|array $lines the invoice's lines: about(), or the text of lines that speak of nothing else
	 * @param string       $notes the notes of the work, a line each
	 * @param string       $older the customer's other notes
	 * @return array { grades: ids, the main one first; grade_from; colour: an id or ''; colour_from; look: what the reviewer is
	 *               told, code => names; said: which source names which grades, when they do not agree }. from: picked, cut,
	 *               lines, notes, differ (the sources do not agree: each grade they name, none the main one), said (lines or
	 *               notes, for a colour), usual, or '' when nothing says it.
	 */
	public static function decide( array $card, array $pick, array $cut, $lines, string $notes, string $older = '' ): array {
		$lines = is_array( $lines ) ? $lines : array( 'own' => $lines, 'loose' => '', 'named' => true, 'others' => array() );
		$cut  += array( 'grade' => array(), 'color' => array(), 'sure' => true, 'doubt' => false );
		$g     = self::grades_of( $card, $pick, $cut, $lines, $notes, $older );
		$c     = self::colour_of( $card, $pick, $cut, $lines, trim( $notes . "\n" . $older ) );
		return array( 'look' => array_merge_recursive( $g['look'], $c['look'] ) ) + $g + $c + array( 'said' => array() );
	}

	private static function grades_of( array $card, array $pick, array $cut, array $lines, string $notes, string $older ): array {
		$list = $card['grades'] ?? array();
		$is   = static function ( array $grades, string $from, array $look = array(), array $said = array() ) use ( $list ): array {
			return array( 'grades' => array_values( $grades ), 'grade_from' => $from, 'look' => self::titles( $look, $list ), 'said' => self::titles( $said, $list ) );
		};
		if ( ! $list ) {
			return $is( array(), '' );
		}
		if ( '' !== (string) ( $pick['grade'] ?? '' ) ) {
			return $is( array_filter( array( $pick['grade'], (string) ( $pick['also'] ?? '' ) ), 'strlen' ), 'picked' );
		}
		$usual = (string) ( $card['usual_grade'] ?? '' );
		$read  = static function ( string $text ) use ( $card, $lines, $list ): array {
			return self::in_lines( array( 'named' => false ) + self::about( $card, $lines['others'], self::sentences( $text, $card, $lines['others'] ) ), $list, 'grades' );
		};
		$shop  = self::from_shop( (array) $cut['grade'], $list, 'grades', $lines['others'], $usual );
		$line  = self::in_lines( $lines, $list, 'grades' );
		$note  = $read( $notes );
		$old   = $read( $older );
		$mine  = $cut['sure'] ? $shop['ids'] : array(); // surely what was cut for this job
		$look  = array( 'other_line' => $line['loose'] ? array_diff( $line['ids'], $mine ) : array(), 'shop_unknown' => $shop['unknown'] );
		if ( $mine && $line['loose'] ) {
			$line['ids'] = array(); // the line does not name this material, and what was cut for this job is known
		}
		$said = array_filter( array( 'cut' => $mine, 'lines' => $line['ids'], 'notes' => $note['ids'] ) );
		$all  = array_values( array_unique( array_merge( array(), ...array_values( $said ) ) ) );
		if ( $all ) {
			$from  = (string) key( $said );
			$first = reset( $said ); // what the shop cut is all of it; else the invoice; notes alone that name two do not say that both were used
			$look += array( 'shop_other' => array_diff( $shop['ids'], $all ), 'older_other' => array_diff( $old['ids'], $all ) );
			if ( array_diff( $all, $first ) || ( 'notes' === $from && count( $all ) > 1 ) ) {
				return $is( $all, 'differ', array( 'differ' => $all ) + $look, array( 'shop' => $mine, 'lines' => $line['ids'], 'notes' => $note['ids'] ) );
			}
			return $is( $all, $from, $look + array( 'only_notes' => 'notes' === $from ? $all : array() ) );
		}
		if ( $shop['ids'] ) {
			return $is( $shop['ids'], 'cut', $look + array( 'by_customer' => $shop['ids'], 'older_other' => array_diff( $old['ids'], $shop['ids'] ) ) );
		}
		if ( 1 === count( $old['ids'] ) ) {
			return $is( $old['ids'], 'notes', $look + array( 'only_older' => $old['ids'] ) );
		}
		$unclear = $shop['unclear'] || $line['unclear'] || $note['unclear'] || $old['unclear'] || $old['ids'] || $cut['doubt'];
		return $is( $unclear || '' === $usual ? array() : array( $usual ), $unclear || '' === $usual ? '' : 'usual', $look + array( 'older_other' => $old['ids'] ) );
	}

	private static function colour_of( array $card, array $pick, array $cut, array $lines, string $notes ): array {
		$list = $card['colours'] ?? array();
		$is   = static function ( string $colour, string $from, array $look = array() ) use ( $list ): array {
			return array( 'colour' => $colour, 'colour_from' => '' !== $colour ? $from : '', 'look' => self::titles( $look, $list ) );
		};
		if ( ! $list ) {
			return $is( '', '' );
		}
		if ( '' !== (string) ( $pick['colour'] ?? '' ) ) {
			return $is( (string) $pick['colour'], 'picked' );
		}
		$usual = (string) ( $card['usual_colour'] ?? '' );
		$shop  = self::from_shop( (array) $cut['color'], $list, 'colours', $lines['others'], '' );
		$one   = 1 === count( $shop['ids'] ) ? $shop['ids'][0] : '';
		if ( '' !== $one && $cut['sure'] ) {
			return $is( $one, 'cut' );
		}
		$line  = self::in_lines( $lines, $list, 'colours' );
		$note  = self::in_lines( array( 'named' => false ) + self::about( $card, $lines['others'], self::sentences( $notes, $card, $lines['others'] ) ), $list, 'colours' );
		$said  = array_values( array_unique( array_merge( $line['ids'], $note['ids'] ) ) );
		$other = array_values( array_diff( $said, array( $usual ) ) );
		$word  = $other[0] ?? $said[0] ?? '';
		if ( count( $other ) > 1 || ( '' !== $word && $cut['sure'] && $shop['ids'] && ! in_array( $word, $shop['ids'], true ) ) ) {
			return $is( '', '' ); // two are named, or the shop cut others: nothing says which
		}
		if ( '' !== $word ) {
			return $is( $word, 'said', array(
				'shop_other' => array_diff( $shop['ids'], array( $word ) ),
				'only_notes' => in_array( $word, $line['ids'], true ) ? array() : array( $word ),
				'other_line' => $line['loose'] && in_array( $word, $line['ids'], true ) ? array( $word ) : array(),
			) );
		}
		if ( '' !== $one ) {
			return $is( $one, 'cut', array( 'by_customer' => array( $one ) ) );
		}
		// cut in a colour the card does not know, or in two: not the usual one either
		return $is( $shop['ids'] || $shop['unclear'] || $line['unclear'] || $note['unclear'] || $cut['doubt'] ? '' : $usual, 'usual' );
	}

	/**
	 * Prep's names as ids of this card's grades or colours: { ids, unclear, unknown }. unclear, and no ids: one of them is not on
	 * the card (unknown), or another material on this receipt goes by the same name, and Prep does not say which of the two it cut.
	 */
	private static function from_shop( array $cut, array $list, string $what, array $others, string $usual ): array {
		$out = array();
		foreach ( $cut as $name ) {
			$id = '' === trim( (string) $name ) ? $usual : self::id( $name );
			if ( ! in_array( $id, array_column( $list, 'id' ), true ) ) {
				return array( 'ids' => array(), 'unclear' => true, 'unknown' => array( trim( (string) $name ) ) );
			}
			$out[ $id ] = $id;
		}
		foreach ( $out ? $others : array() as $o ) {
			if ( array_intersect( $out, array_column( $o[ $what ] ?? array(), 'id' ) ) ) {
				return array( 'ids' => array(), 'unclear' => true, 'unknown' => array() );
			}
		}
		return array( 'ids' => array_values( $out ), 'unclear' => false, 'unknown' => array() );
	}

	/**
	 * What the invoice says of this material: { ids, loose: from lines that do not name it, unclear }. unclear: a word that another
	 * material on this receipt answers to as well, or one that says what was not used.
	 */
	private static function in_lines( array $lines, array $list, string $what ): array {
		$own = self::said( $lines['own'], $list );
		if ( $own['ids'] ) {
			return array( 'ids' => $own['ids'], 'loose' => false, 'unclear' => false );
		}
		$far  = self::said( $lines['loose'], $list );
		$both = false;
		foreach ( $far['ids'] ? $lines['others'] : array() as $o ) {
			$both = $both || self::said( $lines['loose'], $o[ $what ] ?? array() )['ids'];
		}
		return array( 'ids' => $both ? array() : $far['ids'], 'loose' => (bool) $lines['named'], 'unclear' => $both || $own['not'] || $far['not'] );
	}

	/** The ids whose words are in the text, in the order they stand there, and those that it only says were not used: { ids, not }. */
	private static function said( string $text, array $list ): array {
		$at  = array();
		$not = array();
		foreach ( $list as $one ) {
			foreach ( $one['match'] as $word ) {
				foreach ( ZRCPT_Receipt_Builder::words_at( $text, $word ) as $p ) {
					$before = (string) preg_replace( '/[ \t]+/u', ' ', substr( $text, 0, $p ) );
					$after  = (string) preg_replace( '/[ \t]+/u', ' ', substr( $text, $p + strlen( $word ) ) );
					if ( preg_match( '/(?<![\p{L}\p{N}])' . self::NOT_USED . '\z/iu', $before ) || preg_match( '/\A' . self::NOT_AFTER . '/iu', $after ) ) {
						$not[ $one['id'] ] = $one['id'];
					} elseif ( $p < ( $at[ $one['id'] ] ?? PHP_INT_MAX ) ) {
						$at[ $one['id'] ] = $p;
					}
				}
			}
		}
		asort( $at );
		return array( 'ids' => array_map( 'strval', array_keys( $at ) ), 'not' => array_values( array_diff( $not, array_map( 'strval', array_keys( $at ) ) ) ) );
	}

	/** What the reviewer is told, with the names instead of the ids: code => names; without the codes that have none. */
	private static function titles( array $look, array $list ): array {
		return array_filter( array_map( static function ( $ids ) use ( $list ) {
			return array_map( static function ( $id ) use ( $list ) { return self::by_id( $list, (string) $id )['title'] ?? (string) $id; }, array_values( array_unique( $ids ) ) );
		}, $look ) );
	}

	/* ================================================================== what the receipt says */

	/**
	 * The card as this receipt prints it. The rows of the main grade and of the colour stand in place of those of the same
	 * label, or after them. Where nothing says which it was, or the sources do not agree, every row that depends on it is
	 * left out: the second card has those of each grade that is named.
	 */
	public static function apply( array $card, array $is ): array {
		$rows   = $card['specifications'];
		$differ = 'differ' === $is['grade_from'];
		foreach ( array( array( $card['grades'] ?? array(), $differ ? '' : $is['grades'][0] ?? '' ), array( $card['colours'] ?? array(), $is['colour'] ) ) as $n => $of ) {
			$one  = self::by_id( $of[0], (string) $of[1] );
			$rows = $one ? self::over( $rows, $one['specifications'] ) : self::without( $rows, $of[0], $differ && 0 === $n );
		}
		$card['specifications'] = $rows;
		$card['blocks']         = count( $is['grades'] ) > 1 ? self::blocks( $card, $is ) : array();
		foreach ( self::KEYS as $k ) {
			unset( $card[ $k ] );
		}
		return $card;
	}

	/**
	 * The second card: { heading, note, list: [ { role, title, rows } ] }, each grade that was used, the main one first, with its
	 * own rows; or each grade that the records name, where they do not agree.
	 */
	private static function blocks( array $card, array $is ): array {
		$differ = 'differ' === $is['grade_from'];
		$colour = self::by_id( $card['colours'] ?? array(), $is['colour'] );
		$out    = array();
		foreach ( $is['grades'] as $n => $id ) {
			$g     = self::by_id( $card['grades'], $id );
			$out[] = array(
				'role'  => ZRCPT_Receipt_Builder::say( $differ ? 'grade_named' : ( 0 === $n ? 'grade_main' : 'grade_also' ) ),
				'title' => $g['title'] . ( $colour ? ' · ' . $colour['title'] : '' ),
				'rows'  => self::over( self::over( $g['specifications'], $g['details'] ), $colour['specifications'] ?? array() ),
			);
		}
		$say = array( 'material' => $card['title'], 'grade' => self::by_id( $card['grades'], $is['grades'][0] )['title'], 'grades' => ZRCPT_Receipt_Builder::join( self::titles( array( $is['grades'] ), $card['grades'] )[0] ) );
		return array( 'heading' => ZRCPT_Receipt_Builder::say( $differ ? 'grades_named_heading' : 'grades_heading', $say ), 'note' => ZRCPT_Receipt_Builder::say( $differ ? 'grades_named_note' : 'grades_note', $say ), 'list' => $out );
	}

	/** One of a card's grades or colours by its id, or null. */
	private static function by_id( array $list, string $id ): ?array {
		foreach ( $list as $one ) {
			if ( $one['id'] === $id ) {
				return $one;
			}
		}
		return null;
	}

	private static function same_label( array $a, array $b ): bool {
		return ZRCPT_Receipt_Builder::lower( $a['label'] ) === ZRCPT_Receipt_Builder::lower( $b['label'] );
	}

	/** Rows with others over them: the same label takes the new value where it stands, a new label goes to the end. */
	private static function over( array $rows, array $new ): array {
		foreach ( $new as $n ) {
			$at = null;
			foreach ( $rows as $i => $r ) {
				if ( null === $at && self::same_label( $r, $n ) ) {
					$at = $i;
				}
			}
			$rows[ $at ?? count( $rows ) ] = $n;
		}
		return array_values( $rows );
	}

	/** Rows without those that depend on a choice nobody made; $all: without those that only the second card has, too. */
	private static function without( array $rows, array $list, bool $all = false ): array {
		$labels = array_merge( array(), ...array_column( $list, 'specifications' ), ...( $all ? array_column( $list, 'details' ) : array() ) );
		return array_values( array_filter( $rows, static function ( $r ) use ( $labels ) {
			foreach ( $labels as $l ) {
				if ( self::same_label( $r, $l ) ) {
					return false;
				}
			}
			return true;
		} ) );
	}

	/**
	 * One card's decision in words: { title, colour, text: "Heavy, Grey" } and, when somebody has to look at it, look: what
	 * checks() makes sentences of, for whoever asks.
	 */
	public static function told( array $card, array $is ): array {
		$names  = array_map( static function ( $id ) use ( $card ) { return self::by_id( $card['grades'], $id )['title']; }, $is['grades'] );
		$colour = (string) ( self::by_id( $card['colours'] ?? array(), $is['colour'] )['title'] ?? '' );
		$look   = array_filter( array(
			'look'      => $is['look'] ?? array(),
			'said'      => $is['said'] ?? array(),
			'no_grade'  => ! empty( $card['grades'] ) && ! $names,
			'no_colour' => ! empty( $card['colours'] ) && '' === $colour,
		) );
		return array( 'title' => $card['title'], 'colour' => $colour, 'text' => implode( ', ', array_filter( array( ZRCPT_Receipt_Builder::join( $names ), $colour ), 'strlen' ) ), 'look' => $look );
	}

	/**
	 * Which of the sources this account may be told of: { shop, notes, older }. An administrator and an owner: all. Anybody else:
	 * what the shop cut when they may open Prep, the notes of the work, which the form shows them anyway, and the customer's
	 * other notes when they may open Leads. The shared device and an account in Privacy View are told of none, and so is an
	 * administrator who looks at the app as somebody else. The invoice is in front of whoever makes a receipt.
	 */
	public static function may_see( int $uid ): array {
		$as = class_exists( 'ZDZ_View_As' ) && method_exists( 'ZDZ_View_As', 'is_emulating' ) && ZDZ_View_As::is_emulating();
		if ( $uid <= 0 || $as || ZRCPT_Privacy_View::on( $uid ) || ZRCPT_Houses::is_shared_device( $uid ) ) {
			return array( 'shop' => false, 'notes' => false, 'older' => false );
		}
		$all = user_can( $uid, 'manage_options' ); // an owner's role has it too
		$app = static function ( string $id ) use ( $uid, $all ): bool {
			return $all || ( is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) && ZDZ_Plugin_API::user_can_access_app( $uid, $id ) );
		};
		return array( 'shop' => $app( defined( 'ZPREP_APP_ID' ) ? ZPREP_APP_ID : 'prep' ), 'notes' => true, 'older' => $app( defined( 'ZL_APP_ID' ) ? ZL_APP_ID : 'lead-generator' ) );
	}

	/**
	 * What somebody has to look at, of one material, in sentences.
	 *
	 * @param array $told told(), or what was kept of it: { title, look }
	 * @param array $may  may_see() of who reads it; without it no source is named that is not the invoice
	 * @return string[]
	 */
	public static function checks( array $told, array $may = array() ): array {
		$title = (string) ( $told['title'] ?? '' );
		$of    = is_array( $told['look'] ?? null ) ? $told['look'] : array();
		$look  = is_array( $of['look'] ?? null ) ? $of['look'] : array();
		$may  += array( 'shop' => false, 'notes' => false, 'older' => false );
		$names = static function ( $of ): string { return ZRCPT_Receipt_Builder::join( array_map( 'strval', array_filter( (array) $of, 'is_scalar' ) ) ); };
		$out   = array();
		if ( ! empty( $look['differ'] ) ) {
			$say = array(
				/* translators: 1: a material, 2: its grades, for example "Heavy and Light" */
				sprintf( __( '%1$s: the records of this job do not name the same grade. The receipt prints each of them: %2$s.', 'zorderz' ), $title, $names( $look['differ'] ) ),
			);
			$by = array(
				/* translators: %s: a grade, or "Heavy and Light" */
				'shop'  => __( 'The shop cut %s.', 'zorderz' ),
				/* translators: %s: a grade, or "Heavy and Light" */
				'lines' => __( 'The invoice says %s.', 'zorderz' ),
				/* translators: %s: a grade, or "Heavy and Light" */
				'notes' => __( 'The notes of the work say %s.', 'zorderz' ),
			);
			$hid = false;
			foreach ( array_intersect_key( $by, is_array( $of['said'] ?? null ) ? $of['said'] : array() ) as $source => $words ) {
				if ( 'lines' === $source || $may[ $source ] ) {
					$say[] = sprintf( $words, $names( $of['said'][ $source ] ) );
				} else {
					$hid = true;
				}
			}
			$say[] = $hid ? __( 'An administrator sees which record says what.', 'zorderz' ) : '';
			$say[] = __( 'If only one was used, pick it and make the receipt again.', 'zorderz' );
			$out[] = implode( ' ', array_filter( $say, 'strlen' ) );
		}
		/* translators: 1: a material, 2: a grade or a color, for example "Heavy" */
		$closed = __( '%1$s: a record that is not open to you says %2$s. Ask an administrator to look at it.', 'zorderz' );
		/* translators: %s: a material */
		$other = __( '%s: a record that is not open to you names something else. Ask an administrator to look at it.', 'zorderz' );
		$words = array( // code => what may be seen for it, the sentence, and the one for who may not see it
			/* translators: 1: a material, 2: a grade or a color, for example "Heavy" */
			'by_customer'  => array( 'shop', __( '%1$s: the shop\'s record of this customer says %2$s. It was not found by this job\'s number: look whether it is this job\'s.', 'zorderz' ), $closed ),
			/* translators: 1: a material, 2: a grade or a color, for example "Heavy" */
			'shop_other'   => array( 'shop', __( '%1$s: the shop\'s record of this customer says %2$s. It was not found by this job\'s number, so it is not on the receipt.', 'zorderz' ), $other ),
			/* translators: 1: a material, 2: a grade that the shop used and the receipt's list does not have */
			'shop_unknown' => array( 'shop', __( '%1$s: the shop\'s record says %2$s, which is not in the list of this material, so it is not on the receipt.', 'zorderz' ), $other ),
			/* translators: 1: a material, 2: a grade or a color, for example "Heavy" */
			'other_line'   => array( '', __( '%1$s: the invoice says %2$s in a place that does not name this material. Look whether it speaks of it.', 'zorderz' ), '' ),
			/* translators: 1: a material, 2: a grade or a color, for example "Heavy" */
			'only_notes'   => array( 'notes', __( '%1$s: only the notes say %2$s. Look whether that is what was used.', 'zorderz' ), $closed ),
			/* translators: 1: a material, 2: a grade or a color, for example "Heavy" */
			'only_older'   => array( 'older', __( '%1$s: only an older note of this customer says %2$s. Look whether that is what was used.', 'zorderz' ), $closed ),
			/* translators: 1: a material, 2: a grade or a color, for example "Heavy" */
			'older_other'  => array( 'older', __( '%1$s: an older note of this customer says %2$s as well. It is no record of the work, so it is not on the receipt.', 'zorderz' ), $other ),
		);
		foreach ( array_intersect_key( $look, $words ) as $code => $which ) {
			list( $source, $text, $hidden ) = $words[ $code ];
			$out[] = sprintf( '' === $source || $may[ $source ] ? $text : $hidden, $title, $names( $which ) );
		}
		if ( ! empty( $of['no_grade'] ) ) {
			/* translators: %s: a material */
			$out[] = sprintf( __( '%s: it is not clear which grade was used, so the receipt does not state one. Pick it and make the receipt again.', 'zorderz' ), $title );
		}
		if ( ! empty( $of['no_colour'] ) ) {
			/* translators: %s: a material */
			$out[] = sprintf( __( '%s: it is not clear which color was used, so the receipt does not state one. Pick it and make the receipt again.', 'zorderz' ), $title );
		}
		return array_values( array_unique( $out ) );
	}

	/** What is kept with a receipt for whoever opens it later: the materials somebody has to look at. */
	public static function to_keep( array $materials ): array {
		return array_values( array_filter( array_map( static function ( $m ) {
			return empty( $m['look'] ) ? array() : array( 'title' => $m['title'], 'look' => $m['look'] );
		}, $materials ) ) );
	}

	/* ================================================================== the picker */

	/**
	 * The choice of grade and colour on the form, one group a card; '' when no card has any. Everything starts at Auto.
	 *
	 * @param array $css { group, label, select }: class names of the page it stands on
	 */
	public static function picker( array $cards, array $css ): string {
		$html = '';
		foreach ( self::choices( $cards ) as $c ) {
			$html .= '<fieldset class="' . esc_attr( $css['group'] ) . '" data-zrcpt-material="' . esc_attr( $c['key'] ) . '"><legend class="' . esc_attr( $css['label'] ) . '">' . esc_html( $c['title'] ) . '</legend><div class="zrcpt-material-row">';
			if ( $c['grades'] ) {
				$html .= self::select( $c, 'grade', __( 'Grade', 'zorderz' ), __( 'Auto: read from the job', 'zorderz' ), $c['grades'], $css );
				$html .= count( $c['grades'] ) > 1 ? self::select( $c, 'also', __( 'Another grade on the same job', 'zorderz' ), __( 'None', 'zorderz' ), $c['grades'], $css ) : '';
			}
			$html .= $c['colours'] ? self::select( $c, 'colour', __( 'Color', 'zorderz' ), __( 'Auto: read from the job', 'zorderz' ), $c['colours'], $css ) : '';
			$html .= '</div></fieldset>';
		}
		return $html;
	}

	private static function select( array $c, string $what, string $label, string $auto, array $list, array $css ): string {
		$html = '<label class="zrcpt-material-' . $what . '"><span>' . esc_html( $label ) . '</span><select class="' . esc_attr( $css['select'] ) . '" data-pick="' . $what . '" name="' . esc_attr( 'material[' . $c['key'] . '][' . $what . ']' ) . '"><option value="">' . esc_html( $auto ) . '</option>';
		foreach ( $list as $one ) {
			$html .= '<option value="' . esc_attr( $one['id'] ) . '">' . esc_html( $one['title'] ) . '</option>';
		}
		return $html . '</select></label>';
	}
}
