<?php
/**
 * ZEST_Reach_Sold - the words of an email to a customer after they said yes: a draft the person reads, changes and sends.
 *
 * Send an email on an open estimate is written by the Ai for that estimate (ZEST_Reach_Words). Once the work is sold the
 * messages are short and always the same few, so they are kept as they are sent: one for each KIND, with places for what is
 * known (PLACES). Nothing is sent from here, and nothing is asked of the Ai.
 *
 *   visit      ask which day suits them
 *   order      their materials are ordered or in
 *   question   a question about the work; the person writes it
 *
 * A business writes its own (option zest_reach_sold; Settings, Zorderz, "Messages after the yes"; voice.yml
 * `estimates.after_yes`): a label, a subject and a body for any of them. What it leaves out is said in Core's words. An
 * empty line in a place with nothing to put there is closed up; a pair of brackets left empty goes with it.
 *
 * Every function here that says "Pure" reads nothing and writes nothing.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Reach_Sold {

	const OPTION      = 'zest_reach_sold';
	const KINDS       = array( 'visit', 'order', 'question' );
	const PLACES      = array( 'first_name', 'number', 'sender', 'business' );
	const LABEL_MAX   = 60;
	const SUBJECT_MAX = 160;
	const BODY_MAX    = 3000;

	/** Core's words: { label, subject, body } for each kind. */
	public static function core(): array {
		$bye = "\n\n" . __( 'Thank you,', 'zorderz' ) . "\n{sender}\n{business}";
		return array(
			'visit'    => array(
				'label'   => __( 'Ask for a day', 'zorderz' ),
				'subject' => __( 'A day for your job (estimate #{number})', 'zorderz' ),
				'body'    => __( "Hi {first_name},\n\nThank you for accepting our estimate (#{number}).\n\nWhich days in the next few weeks suit you? Send me two or three, and I will confirm one of them.", 'zorderz' ) . $bye,
			),
			'order'    => array(
				'label'   => __( 'Their order is in', 'zorderz' ),
				'subject' => __( 'Your order is in (estimate #{number})', 'zorderz' ),
				'body'    => __( "Hi {first_name},\n\nThe order for your job is in (estimate #{number}).\n\nTell me which days suit you, and I will let you know when we are coming.", 'zorderz' ) . $bye,
			),
			'question' => array(
				'label'   => __( 'Ask a question', 'zorderz' ),
				'subject' => __( 'A question about your job (estimate #{number})', 'zorderz' ),
				'body'    => __( "Hi {first_name},\n\nI have a question about your job (estimate #{number}):\n\n", 'zorderz' ) . $bye,
			),
		);
	}

	/**
	 * Pure. The business's own words as they are stored: { kind: { label?, subject?, body? } }, or null when any of it is not
	 * right: a kind nobody knows, a place nobody can fill, or something too long.
	 */
	public static function clean( $v ): ?array {
		if ( ! is_array( $v ) || array_diff( array_keys( $v ), self::KINDS ) ) {
			return null;
		}
		$out = array();
		foreach ( $v as $kind => $w ) {
			if ( ! is_array( $w ) || array_diff( array_keys( $w ), array( 'label', 'subject', 'body' ) ) ) {
				return null;
			}
			foreach ( array( 'label' => self::LABEL_MAX, 'subject' => self::SUBJECT_MAX, 'body' => self::BODY_MAX ) as $k => $max ) {
				$s = is_scalar( $w[ $k ] ?? '' ) ? trim( str_replace( array( "\r\n", "\r" ), "\n", (string) ( $w[ $k ] ?? '' ) ) ) : null;
				if ( null === $s || mb_strlen( $s ) > $max || preg_match( 'body' === $k ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $s ) ) {
					return null;
				}
				if ( preg_match_all( '/\{([a-z_]+)\}/i', $s, $m ) && array_diff( $m[1], self::PLACES ) ) {
					return null;
				}
				if ( '' !== $s ) {
					$out[ $kind ][ $k ] = $s;
				}
			}
		}
		return $out;
	}

	/** The words in force: every kind, the business's own over Core's. */
	public static function words(): array {
		$own = self::clean( get_option( self::OPTION, array() ) );
		$out = self::core();
		foreach ( $own ? $own : array() as $kind => $w ) {
			$out[ $kind ] = $w + $out[ $kind ];
		}
		return $out;
	}

	/** Pure. A text with its places filled; what stood around an empty one is closed up. */
	public static function fill( string $s, array $facts ): string {
		$first = trim( (string) ( $facts['first_name'] ?? '' ) );
		$s     = '' === $first ? (string) preg_replace( '/[ \t]+\{first_name\}/', '', $s ) : $s; // "Hi," to somebody whose name is not known
		foreach ( self::PLACES as $p ) {
			$v = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $facts[ $p ] ?? '' ) ) );
			if ( '' === $v ) {
				$s = (string) preg_replace( '/^[ \t]*\{' . $p . '\}[ \t]*(?:\n|\z)/m', '', $s ); // a line that holds only this one
			}
			$s = str_replace( '{' . $p . '}', $v, $s );
		}
		foreach ( array(
			'/[ \t]*\([^()\n]*#[ \t]*\)/u' => '',     // "(estimate #)": there is no number
			'/[ \t]*\([ \t]*\)/u'          => '',
			'/#(?=[\s.,;:]|$)/u'           => '',
			'/[ \t]+$/mu'                  => '',
			'/[ \t]{2,}/u'                 => ' ',
			'/[ \t]+([,.;:])/u'            => '$1',
			'/\n{3,}(?=\S)/u'              => "\n\n",
		) as $find => $put ) {
			$s = (string) preg_replace( $find, $put, $s );
		}
		return trim( $s );
	}

	/**
	 * One draft: { subject, body }, or null for a kind there is none of.
	 *
	 * @param array $facts { first_name, number, sender } as this site holds them; the business's name is its own
	 */
	public static function draft( string $kind, array $facts ): ?array {
		$w = self::words()[ $kind ] ?? null;
		if ( ! $w ) {
			return null;
		}
		$facts['number']   = ltrim( trim( (string) ( $facts['number'] ?? '' ) ), '#' );
		$facts['business'] = ZEST_Reach_Words::house()['sign_off'];
		return array( 'subject' => self::fill( $w['subject'], $facts ), 'body' => self::fill( $w['body'], $facts ) );
	}

	/* ================================================================ Settings */

	/** What the settings page sent: kept when it is right, else left as it was, and said. Empty boxes go back to Core's words. */
	public static function sanitize( $v ) {
		$v    = is_array( $v ) ? $v : array();
		$core = self::core();
		foreach ( $v as $kind => $w ) {
			foreach ( is_array( $w ) ? $w : array() as $k => $s ) {
				$s = is_string( $s ) ? trim( str_replace( array( "\r\n", "\r" ), "\n", $s ) ) : $s;
				if ( '' === $s || trim( (string) ( $core[ $kind ][ $k ] ?? '' ) ) === $s ) {
					unset( $v[ $kind ][ $k ] ); // Core's own words are not kept, so they follow the site's language
				}
			}
		}
		$clean = self::clean( $v );
		if ( null === $clean ) {
			if ( function_exists( 'add_settings_error' ) ) {
				/* translators: %s: the places a message may hold */
				add_settings_error( 'zdz_core_settings_group', 'zest_reach_sold', sprintf( __( 'The messages after the yes were not saved. A message may hold only these places: %s. A name is at most 60 characters, a subject 160, and a message 3,000.', 'zorderz' ), '{' . implode( '}, {', self::PLACES ) . '}' ) );
			}
			return get_option( self::OPTION, array() );
		}
		return $clean;
	}

	/** The row on the settings page. */
	public static function row(): void {
		$w = self::words();
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Messages after the yes', 'zorderz' ); ?></th>
			<td>
				<p class="description"><?php esc_html_e( 'Once a customer has said yes, "Email the customer" on the Project opens one of these as a draft in the person\'s own mailbox. They read it, change it and send it themselves. An emptied box goes back to the usual words.', 'zorderz' ); ?></p>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: the places a message may hold */ __( 'Places that are filled in: %s.', 'zorderz' ), '{' . implode( '}, {', self::PLACES ) . '}' ) ); ?></p>
				<?php foreach ( self::KINDS as $kind ) : ?>
				<?php $f = self::OPTION . '[' . $kind . ']'; ?>
				<fieldset style="margin:10px 0">
					<p><label><?php esc_html_e( 'Its name on the button', 'zorderz' ); ?><br><input type="text" class="regular-text" name="<?php echo esc_attr( $f ); ?>[label]" maxlength="<?php echo (int) self::LABEL_MAX; ?>" value="<?php echo esc_attr( $w[ $kind ]['label'] ); ?>"></label></p>
					<p><label><?php esc_html_e( 'Subject', 'zorderz' ); ?><br><input type="text" class="large-text" name="<?php echo esc_attr( $f ); ?>[subject]" maxlength="<?php echo (int) self::SUBJECT_MAX; ?>" value="<?php echo esc_attr( $w[ $kind ]['subject'] ); ?>"></label></p>
					<p><label><?php esc_html_e( 'Message', 'zorderz' ); ?><br><textarea class="large-text" rows="8" name="<?php echo esc_attr( $f ); ?>[body]" maxlength="<?php echo (int) self::BODY_MAX; ?>"><?php echo esc_textarea( $w[ $kind ]['body'] ); ?></textarea></label></p>
				</fieldset>
				<?php endforeach; ?>
			</td>
		</tr>
		<?php
	}
}
