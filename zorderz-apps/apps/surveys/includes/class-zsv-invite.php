<?php
/**
 * Zorderz Surveys — the review e-mail itself: its words with the business and the work written in, its link or its five
 * star links, and how it is laid out.
 *
 *   to the primary review page   subject, message, one button (button_review)
 *   to the own rating page       subject_rate and message_rate where the business has them, else the same ones; one
 *                                button (button_rate), or five star links when ZSV_Settings::rating_stars() is on, each
 *                                filling in what the page has a field for (ZSV_Settings::rating_fields()); one more
 *                                sentence (no_account) for a customer who has no account at the primary site
 *   either                       the sign-off, then last_line in small letters
 *
 * {work} is what was done, as a person would say it, never the invoice's own lines (work()): the catalog's names for them,
 * else a short phrase from the Ai, else the kind of work, else the plain words of the settings. It is only worked out when
 * the business's words ask for it. The Ai is shown the lines with nobody in them and without the ones about where or who, and
 * its phrase is used only when it names nobody.
 *
 * The words are plain text and are escaped here.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Invite {

	/** Seconds the Ai may take for one phrase, and the longest phrase kept (characters). */
	const AI_S       = 20;
	const PHRASE_MAX = 80;

	/** Tests: called in place of ZDZ_Core_LLM::ask(). */
	public static $ask = null;
	/** Tests: is the one called an outside service? */
	public static $outside = false;

	/* ── the work, as a person would say it ─────────────────────── */

	/** Do the business's words name the work at all? */
	public static function names_work(): bool {
		return false !== strpos( implode( ' ', ZSV_Settings::invite_words() ), '{work}' );
	}

	/** One part of an invoice's lines as it is compared: without "(2)" or "2 x" before it, and without what follows " - ". Pure. */
	private static function line_name( string $line ): string {
		$line = trim( (string) preg_replace( '/\A(?:\(\d+\)|\d+\s*x\b)\s*/i', '', trim( $line ) ) );
		return trim( explode( ' - ', $line, 2 )[0] );
	}

	/**
	 * What was done, as a short phrase for the middle of a sentence.
	 *
	 * @param string $lines The follow-up's work: the invoice's line names joined with "; ".
	 * @param string $kind  Its kind of work (ZSV_Settings::work_categories()).
	 * @param array  $who   Whose it is (first_name, last_name, organization), so that they are not in what the Ai is shown.
	 */
	public static function work( string $lines, string $kind = '', bool $may_ask = true, array $who = array() ): string {
		$plain = ZSV_Settings::generic_work_phrase();
		$parts = array_values( array_filter( array_map( array( __CLASS__, 'line_name' ), explode( ';', $lines ) ), 'strlen' ) );
		$out   = '' === trim( $lines ) || trim( $lines ) === $plain ? $plain : self::from_catalog( $parts );
		if ( '' === $out && $may_ask ) {
			$out = self::from_ai( $parts, $who );
		}
		if ( '' === $out ) {
			$out = self::from_kind( $kind );
		}
		/** Filter how the work of one follow-up is said in its e-mail. @param string $out @param string $lines @param string $kind */
		$out = trim( (string) apply_filters( 'zsv_work_phrase', '' !== $out ? $out : $plain, $lines, $kind ) );
		return '' !== $out ? $out : $plain;
	}

	/** The catalog's names of what the lines are, two at most ("your new Lamp and Shelf"); '' when it does not know every line. */
	private static function from_catalog( array $parts ): string {
		if ( ! $parts || ! class_exists( 'ZDZ_Item_Engine' ) || ! method_exists( 'ZDZ_Item_Engine', 'match' ) ) {
			return '';
		}
		$names = array();
		foreach ( array_slice( $parts, 0, 12 ) as $p ) {
			try {
				$hit = ZDZ_Item_Engine::match( $p );
			} catch ( \Throwable $e ) {
				return '';
			}
			$name = is_array( $hit ) ? trim( (string) ( $hit['display_name'] ?? '' ) ) : '';
			if ( '' === $name ) {
				return '';
			}
			$names[ strtolower( $name ) ] = $name;
		}
		$names = array_slice( array_values( $names ), 0, 2 );
		/* translators: 1 and 2: two things that were delivered, as the catalog names them */
		return 2 === count( $names ) ? sprintf( __( '%1$s and %2$s', 'zorderz' ), $names[0], $names[1] ) : (string) ( $names[0] ?? '' );
	}

	/** A phrase from the Ai, or '' when it is not set up, did not answer, or answered something that has no place in an e-mail. */
	private static function from_ai( array $parts, array $who ): string {
		if ( ! $parts || ( null === self::$ask && ! class_exists( 'ZDZ_Core_LLM' ) ) ) {
			return '';
		}
		$outside = null === self::$ask ? ZDZ_Core_LLM::passes_on( 'write' ) : self::$outside;
		if ( ! ( $outside ? ZDZ_Plain_Words::knows_people() : ZDZ_Plain_Words::ready() ) ) {
			return '';
		}
		// Whoever answers may keep what it is asked: then only words that are known to be harmless go. Else the lines go without
		// the ones about where or who, and the router codes the names in them.
		$shown = implode( "\n", array_filter( array_slice( $parts, 0, 12 ), static function ( $line ) { return ! ZDZ_Plain_Words::where_or_who( $line ); } ) );
		if ( $outside ) {
			$shown = ZDZ_Plain_Words::clean( $shown, $who );
		}
		if ( '' === ZDZ_Plain_Words::drop_marks( $shown ) ) {
			return '';
		}
		$request = array(
			'system'      => 'You turn the lines of one invoice into a short phrase that finishes the sentence "Thank you for choosing us for ...". '
				. 'Answer in the language of the lines. The phrase starts with "your recent" (or the same in that language), is at most eight words, and says only the kind of work. '
				. 'No names, places, addresses, quantities, prices, or codes, and nothing that is written [private]. If the lines do not say what was done, answer with an empty phrase.',
			'system_company' => true,
			'checked'     => true,
			'sums'        => true,
			'messages'    => array( array( 'role' => 'user', 'content' => "The lines:\n" . mb_strcut( $shown, 0, 800, 'UTF-8' ) ) ),
			'json_schema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'phrase' ), 'properties' => array( 'phrase' => array( 'type' => 'string' ) ) ),
			'max_output'  => 300,
		);
		$ctx = array( 'caller' => 'surveys', 'user_id' => get_current_user_id(), 'deadline' => time() + self::AI_S );
		try {
			$a = null !== self::$ask ? call_user_func( self::$ask, 'write', $request, $ctx ) : ZDZ_Core_LLM::ask( 'write', $request, $ctx );
		} catch ( \Throwable $e ) {
			$a = null;
		}
		$p = is_array( $a ) ? ( $a['json']['phrase'] ?? '' ) : '';
		$p = is_string( $p ) ? trim( (string) preg_replace( '/\s+/', ' ', $p ), " \t.\"" ) : '';
		// Digits, markup, a code mark, a name, the word that stood for one, or a long answer: not a phrase for a customer.
		$n = function_exists( 'mb_strlen' ) ? mb_strlen( $p, 'UTF-8' ) : strlen( $p );
		return '' === $p || $n > self::PHRASE_MAX || 1 === preg_match( '/[0-9<>{}@\x{27E6}\x{27E7}\[\]]|\b(?:private|redacted)\b/iu', $p ) || ! ZDZ_Plain_Words::names_nobody( $p, $who ) ? '' : $p;
	}

	/** "your recent repair", from the kind of work; '' for the last kind, which is for everything else. */
	private static function from_kind( string $kind ): string {
		$kinds = ZSV_Settings::work_categories();
		if ( '' === $kind || 0 === strcasecmp( $kind, (string) end( $kinds ) ) ) {
			return '';
		}
		/* translators: %s: a kind of work, in small letters ("repair") */
		return sprintf( __( 'your recent %s', 'zorderz' ), function_exists( 'mb_strtolower' ) ? mb_strtolower( $kind, 'UTF-8' ) : strtolower( $kind ) );
	}

	/* ── the words ──────────────────────────────────────────────── */

	/** The words of the e-mail (ZSV_Settings::invite_words()) with the business and the work written in: plain text, one line each. */
	public static function text( string $work ): array {
		$in = array(
			'{business}' => class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ),
			'{work}'     => '' !== trim( $work ) ? $work : ZSV_Settings::generic_work_phrase(),
		);
		return array_map( static function ( string $w ) use ( $in ): string {
			return trim( (string) preg_replace( '/\s+/', ' ', strtr( $w, $in ) ) );   // a line break has no place in a subject
		}, ZSV_Settings::invite_words() );
	}

	/* ── the links ──────────────────────────────────────────────── */

	/** "Riley E.": how a customer is named in a link that anybody they forward it to can read. Pure. */
	public static function short_name( string $name ): string {
		$p = preg_split( '/\s+/', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $p || count( $p ) < 2 ) {
			return $p ? $p[0] : '';
		}
		$last = end( $p );
		return $p[0] . ' ' . ( function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $last, 0, 1, 'UTF-8' ), 'UTF-8' ) : strtoupper( substr( $last, 0, 1 ) ) ) . '.';
	}

	/** The rating page's address with what it has fields for filled in. */
	public static function rating_url( string $page, int $stars, string $name, string $email, string $kind ): string {
		$say = array(
			'stars' => 'symbols' === ZSV_Settings::rating_stars_as() ? str_repeat( "\u{2B50}", max( 0, $stars ) ) : ( $stars > 0 ? (string) $stars : '' ),
			'name'  => self::short_name( $name ),
			'email' => $email,
			'kind'  => $kind,
		);
		$q = array();
		foreach ( ZSV_Settings::rating_fields() as $what => $field ) {
			if ( '' !== $say[ $what ] ) {
				$q[] = rawurlencode( $field ) . '=' . rawurlencode( $say[ $what ] );
			}
		}
		if ( ! $q ) {
			return $page;
		}
		$parts = explode( '#', $page, 2 );
		return $parts[0] . ( false === strpos( $parts[0], '?' ) ? '?' : '&' ) . implode( '&', $q ) . ( isset( $parts[1] ) ? '#' . $parts[1] : '' );
	}

	/** The five links, best first: [ label, address ]. */
	private static function star_links( array $lead, string $page ): array {
		$name  = trim( ( $lead['first_name'] ?? '' ) . ' ' . ( $lead['last_name'] ?? '' ) );
		$words = array(
			5 => __( '5 stars: excellent', 'zorderz' ),
			4 => __( '4 stars: very good', 'zorderz' ),
			3 => __( '3 stars: good', 'zorderz' ),
			2 => __( '2 stars: fair', 'zorderz' ),
			1 => __( '1 star: poor', 'zorderz' ),
		);
		$out = array();
		foreach ( $words as $n => $label ) {
			$out[] = array( str_repeat( "\u{2605}", $n ) . str_repeat( "\u{2606}", 5 - $n ) . ' ' . $label, self::rating_url( $page, $n, $name, (string) ( $lead['email'] ?? '' ), (string) ( $lead['pipeline'] ?? '' ) ) );
		}
		return $out;
	}

	/* ── the e-mail ─────────────────────────────────────────────── */

	/**
	 * One customer's e-mail.
	 *
	 * @param array  $lead email, first_name, last_name, operator_status, pipeline (the kind of work).
	 * @param array  $dest ZSV_Settings::resolve_review_destination().
	 * @param string $work What was done, as work() says it.
	 * @return array{subject:string,body:string}
	 */
	public static function build( array $lead, array $dest, string $work ): array {
		$w    = self::text( $work );
		$own  = 'custom' === $dest['channel'];
		$name = trim( ( $lead['first_name'] ?? '' ) . ' ' . ( $lead['last_name'] ?? '' ) );
		if ( $own ) {
			$w['subject'] = '' !== $w['subject_rate'] ? $w['subject_rate'] : $w['subject'];
			$w['message'] = '' !== $w['message_rate'] ? $w['message_rate'] : $w['message'];
		}
		$more  = $own && 'no_primary_account' === (string) ( $lead['operator_status'] ?? '' ) ? $w['no_account'] : '';
		$links = $own && ZSV_Settings::rating_stars()
			? self::star_links( $lead, $dest['url'] )
			: array( array( $own ? $w['button_rate'] : $w['button_review'], $own ? self::rating_url( $dest['url'], 0, $name, (string) ( $lead['email'] ?? '' ), (string) ( $lead['pipeline'] ?? '' ) ) : $dest['url'] ) );
		return array( 'subject' => $w['subject'], 'body' => self::html( $name, $w['message'], $more, $links, $w['signoff'], $w['last_line'] ) );
	}

	private static function html( string $name, string $message, string $more, array $links, string $signoff, string $last ): string {
		/* translators: %s: customer's name */
		$greeting = '' !== $name ? sprintf( __( 'Hi %s,', 'zorderz' ), $name ) : __( 'Hello,', 'zorderz' );
		// the buttons wear the business's brand (Business Profile → Brand, step 600), else Zorderz' own
		$btn = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.ramp.600', '#433FBD' ) : '#433FBD';
		$btn = preg_match( '/^#[0-9A-Fa-f]{6}$/', $btn ) ? $btn : '#433FBD';
		ob_start();
		?>
		<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#1a1a1a;">
			<p><?php echo esc_html( $greeting ); ?></p>
			<p><?php echo esc_html( $message ); ?></p>
			<?php if ( '' !== $more ) : ?>
			<p><?php echo esc_html( $more ); ?></p>
			<?php endif; ?>
			<?php foreach ( $links as $l ) : ?>
			<p><a href="<?php echo esc_url( $l[1] ); ?>" style="display:inline-block;padding:10px 18px;background:<?php echo esc_attr( $btn ); ?>;color:#fff;text-decoration:none;border-radius:6px;"><?php echo esc_html( $l[0] ); ?></a></p>
			<?php endforeach; ?>
			<?php if ( '' !== $signoff ) : ?>
			<p><?php echo esc_html( $signoff ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $last ) : ?>
			<p style="font-size:12px;color:#595959;"><?php echo esc_html( $last ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/* ── a test, to oneself ─────────────────────────────────────── */

	/**
	 * The two e-mails as a made-up customer would get them, for the person who asks: one to the primary page and one to
	 * the own rating page, as far as each has an address. Nothing is written down and no customer is involved.
	 *
	 * @return array[] [ channel => 'deep_link'|'custom', subject, body ]
	 */
	public static function samples( string $email ): array {
		$lead = array( 'email' => $email, 'first_name' => __( 'Sam', 'zorderz' ), 'last_name' => __( 'Example', 'zorderz' ), 'operator_status' => 'satisfied', 'pipeline' => (string) ( ZSV_Settings::work_categories()[0] ?? '' ) );
		$work = self::work( '', '', false );
		$out  = array();
		foreach ( array( 'deep_link' => ZSV_Settings::review_url_primary(), 'custom' => ZSV_Settings::review_url_custom() ) as $channel => $url ) {
			if ( '' !== $url ) {
				$out[] = array( 'channel' => $channel ) + self::build( $lead, array( 'url' => $url, 'channel' => $channel ), $work );
			}
		}
		return $out;
	}
}
