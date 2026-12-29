<?php
/**
 * ZPREP_Grades — a material that is kept in more than one grade: a second choice beside the colour.
 *
 * A roll has one name, its colour, and everything that must not mix goes by it: the sheets, the leftovers, the feet and
 * the cost. So a grade is no second name for a roll. It says which rolls are the same colour in another make: with grey
 * rolls and "grey heavy" rolls, the grade "heavy" says that its grey is "grey heavy". The page then asks for a colour and
 * for a grade, and the two together are one roll.
 *
 * WHERE A PIECE'S GRADE COMES FROM, in this order:
 *   picked   on the page, for the whole job; it is remembered for that job
 *   row      the row's roll is one of a grade, or its line of the notes holds one of the grade's words
 *   (none)   the usual grade: the roll that goes by the colour alone
 *
 * The words of a grade are only what the business lists. A grade is never guessed from what a piece is for, and never read
 * from its own name: cutting in another grade than was sold is a wrong job. A grade with no roll of the colour asked for
 * is said, and nothing is planned.
 *
 * With no grade set, or none of its rolls in stock, no page shows a grade and no row is touched.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Grades {

	/** Asked for by name: the grade that is nobody's special one. */
	const USUAL = 'usual';
	const MAX   = 12;

	/* ------------------------------------------------------------------ as data */

	/** The grades as data: a list of { grade, words[], colors{ colour: the roll's own colour name } }. PURE. */
	public static function clean( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $g ) {
			$name = is_array( $g ) ? ZPREP_Colors::one_line( $g['grade'] ?? '' ) : '';
			$of   = array();
			foreach ( is_array( $g ) && is_array( $g['colors'] ?? null ) ? $g['colors'] : array() as $color => $roll ) {
				$color = ZPREP_Colors::one_line( $color );
				$roll  = ZPREP_Colors::one_line( $roll );
				if ( '' !== $color && ! is_numeric( $color ) && '' !== $roll && $roll !== $color && count( $of ) < ZPREP_Colors::MAX_WORDS ) {
					$of[ $color ] = $roll;
				}
			}
			if ( '' !== $name && self::USUAL !== $name && ! is_numeric( $name ) && $of && count( $out ) < self::MAX ) {
				$out[ $name ] = array( 'grade' => $name, 'words' => ZPREP_Colors::words( $g['words'] ?? array() ), 'colors' => $of );
			}
		}
		return array_values( $out );
	}

	/** The same as lines of "grade | words, words | colour = roll, colour = roll", and back. PURE. */
	public static function to_text( array $grades ): string {
		$out = array();
		foreach ( $grades as $g ) {
			$of = array();
			foreach ( $g['colors'] as $color => $roll ) {
				$of[] = $color . ' = ' . $roll;
			}
			$out[] = $g['grade'] . ' | ' . implode( ', ', $g['words'] ) . ' | ' . implode( ', ', $of );
		}
		return implode( "\n", $out );
	}
	public static function from_text( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$parts = explode( '|', (string) $line, 3 );
			$of    = array();
			foreach ( explode( ',', $parts[2] ?? '' ) as $pair ) {
				$pair = explode( '=', $pair, 2 );
				if ( 2 === count( $pair ) ) {
					$of[ trim( $pair[0] ) ] = trim( $pair[1] );
				}
			}
			$out[] = array( 'grade' => $parts[0], 'words' => $parts[1] ?? '', 'colors' => $of );
		}
		return self::clean( $out );
	}

	/* ------------------------------------------------------------------ what this shop has */

	/** The grades there is a roll of now: grade => { words, colors }, with the colours in stock only. */
	public static function all(): array {
		$out   = array();
		$stock = ZPREP_Settings::rolls() ? ZPREP_Settings::roll_colors() : array();
		foreach ( ZPREP_Colors::stored()['grades'] as $g ) {
			$of = array_intersect( $g['colors'], $stock );
			if ( $of ) {
				$out[ $g['grade'] ] = array( 'words' => $g['words'], 'colors' => $of );
			}
		}
		return $out;
	}

	/** A grade as it was picked, when it can still be asked for, else ''. */
	public static function known( string $grade ): string {
		$all = self::all();
		return $all && ( self::USUAL === $grade || isset( $all[ $grade ] ) ) ? $grade : '';
	}

	/** What a roll's colour name stands for: { color, grade }. A roll of no grade is its own colour, in the usual grade. */
	public static function split( string $roll ): array {
		$roll = strtolower( trim( $roll ) );
		foreach ( self::all() as $grade => $g ) {
			$color = array_search( $roll, $g['colors'], true );
			if ( false !== $color ) {
				return array( 'color' => (string) $color, 'grade' => (string) $grade );
			}
		}
		return array( 'color' => $roll, 'grade' => '' );
	}

	/** The roll's colour name for a colour in a grade ('' or USUAL: the usual one), or '' when there is none in stock. */
	public static function roll_of( string $color, string $grade ): string {
		$color = strtolower( trim( $color ) );
		if ( '' === $grade || self::USUAL === $grade ) {
			return ZPREP_Settings::rolls() && in_array( $color, ZPREP_Settings::roll_colors(), true ) ? $color : '';
		}
		return (string) ( self::all()[ $grade ]['colors'][ $color ] ?? '' );
	}

	/** The colours a job can be cut in, without a grade's rolls beside them: what the choice of a colour offers. */
	public static function plain_colors(): array {
		$out = array();
		foreach ( ZPREP_Settings::rolls() ? ZPREP_Settings::roll_colors() : array() as $roll ) {
			$out[] = self::split( (string) $roll )['color'];
		}
		return array_values( array_unique( $out ) );
	}

	/* ------------------------------------------------------------------ the rows of a job */

	/** The grade a row's own words name, or ''. Words of two grades name none. */
	private static function said( array $row, array $grades ): string {
		$text = '';
		foreach ( array( 'source_line', 'notes', 'label', 'description' ) as $k ) {
			$text .= is_scalar( $row[ $k ] ?? null ) ? ' ' . $row[ $k ] : '';
		}
		$found = array();
		foreach ( $grades as $grade => $g ) {
			$is = ZPREP_Colors::any_of( $g['words'] );
			if ( '' !== $is && preg_match( '/(?<![\p{L}\p{N}])(?:' . $is . ')(?![\p{L}\p{N}])/iu', $text ) ) {
				$found[] = (string) $grade;
			}
		}
		return 1 === count( $found ) ? $found[0] : '';
	}

	/** The rows as read, each with the roll its words ask for, so that whoever cuts sees it before the plan is made. */
	public static function mark( array $rows ): array {
		$grades = self::all();
		foreach ( $grades ? $rows : array() as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$is   = self::split( self::color_of( $row ) );
			$roll = '' === $is['grade'] ? self::roll_of( $is['color'], self::said( $row, $grades ) ) : '';
			if ( '' !== $roll ) {
				$rows[ $i ]['color'] = $roll;
			}
		}
		return $rows;
	}

	/** A row's colour, else the first one in stock: what the plan would take for it. */
	private static function color_of( array $row ): string {
		$c = strtolower( trim( is_scalar( $row['color'] ?? null ) ? (string) $row['color'] : '' ) );
		return in_array( $c, ZPREP_Settings::roll_colors(), true ) ? $c : ZPREP_Settings::default_color();
	}

	/**
	 * The rows with the roll each is cut from: { rows, missing }. missing: why the job cannot be planned so, or ''.
	 *
	 * @param string $color one colour for the whole job, or '': each row its own.
	 * @param string $grade one grade for the whole job, USUAL for the usual one, or '': each row its own.
	 * @param bool   $words do a row's words count? Not for a shop's own order: its roll was chosen for it.
	 */
	public static function cut_in( array $rows, string $color, string $grade, bool $words = true ): array {
		$color  = strtolower( trim( $color ) );
		$grade  = strtolower( trim( $grade ) );
		$grades = self::all();
		if ( '' !== $grade && self::USUAL !== $grade && ! isset( $grades[ $grade ] ) ) {
			return array( 'rows' => $rows, 'missing' => self::no_roll_of( $color, $grade ) );
		}
		$whole = self::split( $color ); // a roll picked by its own name brings its grade
		if ( '' === $grade && '' !== $whole['grade'] ) {
			$grade = $whole['grade'];
		}
		if ( '' !== $color && '' === $grade && ! ZPREP_Colors::in_stock( $whole['color'] ) ) {
			return array( 'rows' => $rows, 'missing' => ZPREP_Colors::no_roll_of( $color ) );
		}
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) || ( '' === $color && ! $grades ) ) {
				continue;
			}
			$is    = self::split( self::color_of( $row ) );
			$mine  = '' !== $color ? $whole['color'] : $is['color'];
			$makes = '' !== $grade ? $grade : ( '' !== $is['grade'] ? $is['grade'] : ( $words ? self::said( $row, $grades ) : '' ) );
			$roll  = self::roll_of( $mine, $makes );
			if ( '' === $roll ) {
				return array( 'rows' => $rows, 'missing' => self::no_roll_of( $mine, $makes ) );
			}
			$rows[ $i ]['color'] = $roll;
		}
		return array( 'rows' => $rows, 'missing' => '' );
	}

	/** Why a job cannot be cut so. */
	public static function no_roll_of( string $color, string $grade ): string {
		if ( '' === $grade || self::USUAL === $grade ) {
			return ZPREP_Colors::no_roll_of( $color );
		}
		if ( '' === $color ) {
			/* translators: %s: a grade of a material. */
			return sprintf( __( 'There is no roll of the grade "%s" in stock. Pick another grade, or an administrator adds the roll in Prep\'s settings.', 'zorderz' ), $grade );
		}
		/* translators: 1: a colour, 2: a grade of a material. */
		return sprintf( __( 'There is no roll of the color "%1$s" in the grade "%2$s" in stock. Pick another color or grade, or an administrator adds the roll in Prep\'s settings.', 'zorderz' ), $color, $grade );
	}

	/* ------------------------------------------------------------------ the page */

	/** What the usual grade is called here. */
	public static function usual_label(): string {
		$own = ZPREP_Colors::stored()['usual_grade'];
		return '' !== $own ? $own : __( 'the usual one', 'zorderz' );
	}

	/** For the page: { usual, list[], of{ a roll's colour name: { color, grade } } }, or null where there is nothing to choose. */
	public static function for_page(): ?array {
		$of = array();
		foreach ( self::all() as $grade => $g ) {
			foreach ( $g['colors'] as $color => $roll ) {
				$of[ $roll ] = array( 'color' => (string) $color, 'grade' => (string) $grade );
			}
		}
		return $of ? array( 'usual' => self::usual_label(), 'list' => array_map( 'strval', array_keys( self::all() ) ), 'of' => $of ) : null;
	}
}
