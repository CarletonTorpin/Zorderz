<?php
/**
 * ZPREP_Bring — what goes with a job beside the pieces that are cut: the ready-made pieces are counted by the plan, and the
 * business says what else to bring for them ("sealant"), here.
 *
 * Each line is a thing to bring and, optionally, the words that call for it. The lines whose words stand in the job's own
 * notes are said; when none does, the lines without words are (the usual). Core has none, and then nothing is said.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Bring {

	/** [ { text, words: string[] } ], set in Prep's settings or by an Identity Pack (catalog.yml prep.bring). */
	const OPT      = 'zprep_bring';
	const MAX_ROWS = 20;

	/** The lines as data. PURE. */
	public static function clean( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $r ) {
			$r    = is_array( $r ) ? $r : array( 'text' => $r );
			$text = is_scalar( $r['text'] ?? null ) ? trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $r['text'] ) ) ) : '';
			if ( '' === $text || count( $out ) >= self::MAX_ROWS ) {
				continue;
			}
			$words = array();
			foreach ( is_array( $r['words'] ?? null ) ? $r['words'] : array() as $w ) {
				$w = is_scalar( $w ) ? trim( strip_tags( (string) $w ) ) : '';
				if ( '' !== $w && count( $words ) < 20 ) {
					$words[] = mb_substr( $w, 0, 40 );
				}
			}
			$out[] = array( 'text' => mb_substr( $text, 0, 120 ), 'words' => $words );
		}
		return $out;
	}

	/** As lines of "what to bring | word, word", and back. PURE. */
	public static function to_text( array $rows ): string {
		return implode( "\n", array_map( static function ( $r ) { return $r['text'] . ( $r['words'] ? ' | ' . implode( ', ', $r['words'] ) : '' ); }, $rows ) );
	}
	public static function from_text( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$p     = explode( '|', (string) $line, 2 );
			$out[] = array( 'text' => trim( $p[0] ), 'words' => array_map( 'trim', explode( ',', $p[1] ?? '' ) ) );
		}
		return self::clean( $out );
	}

	public static function stored(): array {
		return self::clean( get_option( self::OPT, array() ) );
	}

	/** What to bring for a job with these notes. PURE. */
	public static function pick( array $rows, array $notes ): array {
		$text  = implode( "\n", array_filter( $notes, 'is_string' ) );
		$named = array_filter( $rows, static function ( $r ) use ( $text ) {
			foreach ( $r['words'] as $w ) {
				$w = implode( '[\s\-]?', array_map( static function ( $p ) { return preg_quote( $p, '/' ); }, (array) preg_split( '/[\s\-]+/u', $w ) ) );
				if ( preg_match( '/(?<![\p{L}\p{N}])' . $w . '(?![\p{L}\p{N}])/iu', $text ) ) {
					return true;
				}
			}
			return false;
		} );
		$rows  = $named ? $named : array_filter( $rows, static function ( $r ) { return ! $r['words']; } );
		return array_values( array_column( $rows, 'text' ) );
	}

	/** The same from the settings, for a job's notes. */
	public static function for_notes( array $notes ): array {
		return self::pick( self::stored(), $notes );
	}

	/** From the settings page: the lines as typed; an Identity Pack writes the stored shape itself. */
	public static function sanitize( $input ): array {
		return is_array( $input ) && isset( $input['text'] ) && is_string( $input['text'] ) ? self::from_text( $input['text'] ) : self::clean( $input );
	}

	/** Its row on the settings page. */
	public static function render_row(): void {
		?>
					<tr>
						<th><label for="zprep_bring"><?php esc_html_e( 'What goes with ready-made pieces', 'zorderz' ); ?></label></th>
						<td>
							<textarea id="zprep_bring" name="<?php echo esc_attr( self::OPT ); ?>[text]" rows="2" class="large-text code" placeholder="<?php esc_attr_e( 'sealant', 'zorderz' ); ?>"><?php echo esc_textarea( self::to_text( self::stored() ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line: what to bring | words in the notes that call for it. A line without words is what is usually brought, and is said when no other line fits. Shown on a plan with ready-made pieces.', 'zorderz' ); ?></p>
						</td>
					</tr>
		<?php
	}
}
