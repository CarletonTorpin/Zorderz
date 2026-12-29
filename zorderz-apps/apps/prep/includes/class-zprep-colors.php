<?php
/**
 * ZPREP_Colors — the colour a job is cut in, and where it comes from.
 *
 *   picked   a person chose it on the page. It holds for the whole job, and is remembered for it
 *   paper    the job's newest invoice, else its estimate, says one colour for the whole job ("white material for all")
 *   kept     it was picked for this job before, and the paper says nothing
 *   (none)   each row keeps the colour its note gives it, else the first colour in stock (ZPREP_Engine)
 *
 * HOW PAPER IS READ. A colour counts only where it stands right before a word for the material: "white cloth" says it, "white
 * gate" and "the White house" do not. What the material is called is the business's own (Prep settings, or an Identity
 * Pack: catalog.yml prep.materials), and so are other names of a colour; Core knows the names of the colours of the rolls,
 * and "material". A document that names two colours, or one for a part of the job ("white cloth on the porch"), decides
 * nothing, and neither does one that names none: that is never read as the usual colour.
 *
 * A colour there is no roll of is never cut in: asked for by a person it is refused, and named on the paper it is said.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Colors {

	/** { material: string[], colors: { colour: string[] }, usual_grade, grades }: the words of the business's paperwork, and its grades (ZPREP_Grades). */
	const OPT       = 'zprep_material_words';
	const MAX_WORDS = 40;

	const PICKED = 'picked';
	const PAPER  = 'paper';
	const KEPT   = 'kept';

	/* ------------------------------------------------------------------ the words */

	public static function one_line( $raw ): string {
		$v = is_scalar( $raw ) ? trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/u', ' ', strip_tags( (string) $raw ) ) ) : '';
		$v = function_exists( 'mb_strtolower' ) ? mb_strtolower( $v, 'UTF-8' ) : strtolower( $v );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, 60 ) : substr( $v, 0, 60 );
	}

	/** Words from a list, or from one line with commas. */
	public static function words( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : explode( ',', is_scalar( $raw ) ? (string) $raw : '' ) as $w ) {
			$w = self::one_line( $w );
			if ( '' !== $w && count( $out ) < self::MAX_WORDS ) {
				$out[ $w ] = $w;
			}
		}
		return array_values( $out );
	}

	/** The words as data. Colours come as a map colour => words, or as a list of { color, words }. PURE. */
	public static function clean( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array( 'material' => self::words( $raw['material'] ?? array() ), 'colors' => array(), 'usual_grade' => self::one_line( $raw['usual_grade'] ?? '' ), 'grades' => ZPREP_Grades::clean( $raw['grades'] ?? array() ) );
		foreach ( is_array( $raw['colors'] ?? null ) ? $raw['colors'] : array() as $k => $v ) {
			$is_row = is_array( $v ) && isset( $v['color'] );
			$color  = self::one_line( $is_row ? $v['color'] : $k );
			$words  = self::words( $is_row ? ( $v['words'] ?? array() ) : $v );
			if ( '' !== $color && ! is_numeric( $color ) && $words && count( $out['colors'] ) < self::MAX_WORDS ) {
				$out['colors'][ $color ] = $words;
			}
		}
		return $out;
	}

	/** Those colours as lines of "colour | words, words", and back. PURE. */
	public static function to_text( array $colors ): string {
		$out = array();
		foreach ( $colors as $color => $words ) {
			$out[] = $color . ' | ' . implode( ', ', $words );
		}
		return implode( "\n", $out );
	}
	public static function from_text( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$parts = explode( '|', (string) $line, 2 );
			if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) ) {
				$out[ trim( $parts[0] ) ] = $parts[1];
			}
		}
		return $out;
	}

	/** What the business has set, cleaned. */
	public static function stored(): array {
		return self::clean( get_option( self::OPT, array() ) );
	}

	/** Every colour this site knows by a word: the colours of the rolls by their own name, and what the business has added. */
	private static function names(): array {
		$out = array();
		foreach ( ZPREP_Settings::rolls() ? ZPREP_Settings::roll_colors() : array() as $c ) {
			$out[ (string) $c ] = array( self::one_line( $c ) );
		}
		foreach ( self::stored()['colors'] as $c => $words ) {
			$out[ (string) $c ] = array_values( array_unique( array_merge( $out[ (string) $c ] ?? array( (string) $c ), $words ) ) );
		}
		return $out;
	}

	private static function material(): array {
		$own = self::stored()['material'];
		/**
		 * What the material is called on this business's paperwork. A colour counts only right before one of these.
		 *
		 * @param string[] $words lower case.
		 */
		return self::words( (array) apply_filters( 'zprep_material_nouns', $own ? $own : array( 'material' ) ) );
	}

	/** One of these words, as a part of a pattern: a hyphen, a space or nothing between two words is the same. Longest first. */
	public static function any_of( array $words ): string {
		usort( $words, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
		$alts = array();
		foreach ( $words as $w ) {
			$parts = array_filter( (array) preg_split( '/[\s\-]+/u', $w ), 'strlen' );
			if ( $parts ) {
				$alts[] = implode( '[\s\-]*', array_map( static function ( $p ) { return preg_quote( $p, '/' ); }, $parts ) );
			}
		}
		return implode( '|', $alts );
	}

	/** Every word this business has for a colour or for the material. */
	public static function all_words(): array {
		return array_merge( self::material(), array_map( 'strval', array_keys( self::names() ) ), ...array_values( self::names() ) );
	}

	/** The colours a line names, wherever they stand on it, in the order of the alphabet. */
	public static function named_in( string $text ): array {
		$out = array();
		foreach ( self::names() as $color => $words ) {
			$is = self::any_of( $words );
			if ( '' !== $is && 1 === preg_match( '/(?<![\p{L}\p{N}])(?:' . $is . ')(?![\p{L}\p{N}])/iu', $text ) ) {
				$out[] = (string) $color;
			}
		}
		sort( $out );
		return $out;
	}

	/* ------------------------------------------------------------------ reading the paper */

	/**
	 * What the lines of one document say: { color, all }. color: the one colour they name, or ''. all: is it for the whole
	 * job? Yes for "white cloth for all" and for a bare "white cloth"; no where a part of the job follows ("white cloth on the
	 * porch"). Only the lines are read: the notes and the address of a document are other people's words.
	 *
	 * @param string $text the lines' names and descriptions.
	 */
	public static function in_text( string $text ): array {
		$none = array( 'color' => '', 'all' => false );
		$mat  = self::any_of( self::material() );
		if ( '' === trim( $text ) || '' === $mat ) {
			return $none;
		}
		$found = array();
		$all   = true;
		$said  = false;
		foreach ( self::names() as $color => $words ) {
			$is = self::any_of( $words );
			if ( '' === $is || ! preg_match_all( '/(?<![\p{L}\p{N}])(?:' . $is . ')[\s\-]+(?:' . $mat . ')s?(?![\p{L}\p{N}])([ \t]+\p{L}+)?([ \t]+\p{L}+)?/iu', $text, $m ) ) {
				continue;
			}
			$found[ $color ] = true;
			foreach ( $m[1] as $i => $next ) {
				$one  = self::one_line( $next );
				$two  = self::one_line( $m[2][ $i ] ?? '' );
				$whole = in_array( $one, self::whole_words(), true ) || ( 'for' === $one && in_array( $two, self::whole_words(), true ) );
				$said  = $said || $whole;
				$all   = $all && ( $whole || ! in_array( $one, self::part_words(), true ) );
			}
		}
		if ( 1 !== count( $found ) ) {
			return $none;
		}
		return array( 'color' => (string) array_key_first( $found ), 'all' => $said || $all );
	}

	/** Words after the material that say the whole job, and words that begin a part of it. For another language: the filters. */
	private static function whole_words(): array {
		return (array) apply_filters( 'zprep_whole_job_words', array( 'all', 'everything', 'throughout' ) );
	}
	private static function part_words(): array {
		return (array) apply_filters( 'zprep_part_of_job_words', array( 'on', 'at', 'in', 'for', 'over', 'under', 'around', 'of' ) );
	}

	/** The same for a billing document's lines ({ name, description }). */
	public static function in_lines( array $lines ): array {
		$text = array();
		foreach ( $lines as $l ) {
			if ( is_array( $l ) ) {
				$text[] = trim( (string) ( $l['name'] ?? '' ) . ' ' . (string) ( $l['description'] ?? '' ) );
			}
		}
		return self::in_text( implode( "\n", $text ) );
	}

	/** Is there a roll of this colour, in any grade? With no roll listed there is none to ask for. */
	public static function in_stock( string $color ): bool {
		$color = strtolower( trim( $color ) );
		return '' !== $color && ZPREP_Settings::rolls() && ( in_array( $color, ZPREP_Settings::roll_colors(), true ) || in_array( $color, ZPREP_Grades::plain_colors(), true ) );
	}

	/* ------------------------------------------------------------------ what a job is cut in */

	/**
	 * The colour of a job nobody has picked one for on the page, and why: { color, from, doc, missing }. color '' : each row
	 * keeps its own. missing: the paper names a colour there is no roll of, which a person should know.
	 *
	 * @param array|null $paper { color, doc } the newest document says, or null.
	 * @param string     $kept  the colour picked for this job before, or ''.
	 */
	public static function settle( ?array $paper, string $kept ): array {
		$color = (string) ( $paper['color'] ?? '' );
		$out   = array( 'color' => '', 'from' => '', 'doc' => '', 'missing' => '' );
		if ( '' !== $color && self::in_stock( $color ) ) {
			return array( 'color' => $color, 'from' => self::PAPER, 'doc' => (string) ( $paper['doc'] ?? '' ) ) + $out;
		}
		if ( '' !== $color ) {
			$out['missing'] = $color;
			$out['doc']     = (string) ( $paper['doc'] ?? '' );
		}
		if ( self::in_stock( $kept ) ) {
			$out['color'] = strtolower( trim( $kept ) );
			$out['from']  = self::KEPT;
		}
		return $out;
	}

	/** Why a colour cannot be cut in. */
	public static function no_roll_of( string $color ): string {
		/* translators: %s: a colour. */
		return sprintf( __( 'There is no roll of the color "%s" in stock. Pick another color, or an administrator adds the roll in Prep\'s settings.', 'zorderz' ), $color );
	}

	/* ------------------------------------------------------------------ the settings page */

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	public static function register_settings(): void {
		register_setting( 'zprep_settings_group', self::OPT, array( 'type' => 'array', 'sanitize_callback' => array( __CLASS__, 'sanitize' ), 'default' => array() ) );
	}

	/** From the page: { material: "words, words", colors_text: lines, usual_grade, grades_text: lines }; an Identity Pack writes the stored shape itself. */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		if ( isset( $input['colors_text'] ) ) {
			$input['colors'] = self::from_text( (string) $input['colors_text'] );
			ZPREP_Admin::say_unread( (string) $input['colors_text'], static function ( string $line ): bool { return (bool) self::clean( array( 'colors' => self::from_text( $line ) ) )['colors']; }, __( 'Other names of a color', 'zorderz' ), 'grey | graphite, storm grey' );
		}
		if ( isset( $input['grades_text'] ) ) {
			$input['grades'] = ZPREP_Grades::from_text( (string) $input['grades_text'] );
			ZPREP_Admin::say_unread( (string) $input['grades_text'], static function ( string $line ): bool { return (bool) ZPREP_Grades::from_text( $line ); }, __( 'Grades of the material', 'zorderz' ), 'heavy | heavy duty | grey = grey heavy' );
		}
		return self::clean( $input );
	}

	/** Rows inside the settings page's own form, under the rolls. */
	public static function render_rows(): void {
		$set = self::stored();
		?>
					<tr>
						<th><label for="zprep_material_nouns"><?php esc_html_e( 'What your paperwork calls the material', 'zorderz' ); ?></label></th>
						<td>
							<input type="text" id="zprep_material_nouns" name="<?php echo esc_attr( self::OPT ); ?>[material]" value="<?php echo esc_attr( implode( ', ', $set['material'] ) ); ?>" class="large-text" placeholder="material" />
							<p class="description"><?php esc_html_e( 'With commas between them. When an invoice or an estimate says a roll\'s color right before one of these words ("grey material"), the job is cut in that color, and the page says where it comes from.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="zprep_color_words"><?php esc_html_e( 'Other names of a color', 'zorderz' ); ?></label></th>
						<td>
							<textarea id="zprep_color_words" name="<?php echo esc_attr( self::OPT ); ?>[colors_text]" rows="2" class="large-text code" placeholder="grey | graphite, storm grey"><?php echo esc_textarea( self::to_text( $set['colors'] ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line: color | other names. The colors of your rolls are known by their own name without this.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="zprep_grades"><?php esc_html_e( 'Grades of the material', 'zorderz' ); ?></label></th>
						<td>
							<textarea id="zprep_grades" name="<?php echo esc_attr( self::OPT ); ?>[grades_text]" rows="2" class="large-text code" placeholder="heavy | heavy duty, type 2 | grey = grey heavy, white = white heavy"><?php echo esc_textarea( ZPREP_Grades::to_text( $set['grades'] ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Only for a material you keep in more than one grade. Give each roll of the other grade a color name of its own in the list above ("grey heavy"), then write one line for the grade: its name | the words in the notes that ask for it | color = the name of its roll. Prep then asks for a color and a grade, never mixes two grades on one sheet or in the leftovers, and prints the grade on the cut sheet. A grade is only cut when it is picked or one of its words stands in the notes.', 'zorderz' ); ?></p>
							<p><label><?php esc_html_e( 'What you call the usual grade:', 'zorderz' ); ?> <input type="text" name="<?php echo esc_attr( self::OPT ); ?>[usual_grade]" value="<?php echo esc_attr( $set['usual_grade'] ); ?>" class="regular-text" placeholder="standard" /></label></p>
						</td>
					</tr>
		<?php
	}
}
