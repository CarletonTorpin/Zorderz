<?php
/**
 * ZIC_Words: the business's own words to a customer who paid, in the receipt email and on the thank-you page.
 *
 * Each text is a setting (Invoices, Settings) and a key of an Identity Pack. An empty one is the neutral sentence the app
 * has. The amount and the invoice's number stand below the email's text by themselves, so no text can leave them out.
 *
 *   voice.yml
 *     invoices:
 *       receipt_subject: "Thank you from {business}"       # the receipt email's subject
 *       receipt_text: "Thank you, {customer}."             # what it says above the amount; may have several lines
 *       thanks_heading: "Thank you"                        # the thank-you page
 *       thanks_text: "{business} looks forward to seeing you again."
 *       thanks_url: "https://example.com/thank-you"        # a page of your own instead of it
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Words {

	/** Each text and its setting. */
	const TEXTS = array(
		'receipt_subject' => 'zic_receipt_subject',
		'receipt_text'    => 'zic_receipt_text',
		'thanks_heading'  => 'zic_thanks_heading',
		'thanks_text'     => 'zic_thanks_text',
	);

	/** Each text: the most letters it may have, may it have several lines, and the {names} it may use. */
	const RULES = array(
		'receipt_subject' => array( 150, false, array( 'business' ) ),
		'receipt_text'    => array( 2000, true, array( 'business', 'customer' ) ),
		'thanks_heading'  => array( 150, false, array( 'business' ) ),
		'thanks_text'     => array( 1000, true, array( 'business' ) ),
	);

	const URL = 'zic_return_url';

	/** The business's own text, with the names filled in; '' when it wrote none. */
	public static function text( string $key, string $customer = '' ): string {
		$own = (string) get_option( self::TEXTS[ $key ], '' );
		return strtr( $own, array( '{business}' => class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : (string) get_bloginfo( 'name' ), '{customer}' => $customer ) );
	}

	/** One text, checked: plain, not too long, only the names it may use. null, with the reason in $why, when it is not that. */
	public static function clean( string $key, $value, &$why = '' ): ?string {
		$why = '';
		list( $most, $lines, $names ) = self::RULES[ $key ];
		if ( null !== $value && ! is_scalar( $value ) ) {
			$why = __( 'A text.', 'zorderz' );
			return null;
		}
		$s = str_replace( array( "\r\n", "\r" ), "\n", strip_tags( (string) $value ) );
		$s = trim( (string) ( $lines ? preg_replace( '/[^\S\n]+/u', ' ', $s ) : preg_replace( '/\s+/u', ' ', $s ) ) );
		if ( mb_strlen( $s ) > $most ) {
			/* translators: %d: a number */
			$why = sprintf( __( 'At most %d characters.', 'zorderz' ), $most );
			return null;
		}
		preg_match_all( '/\{([A-Za-z_]+)\}/', $s, $m );
		$other = array_diff( $m[1], $names );
		if ( $other ) {
			/* translators: 1: a placeholder the text uses, 2: the placeholders it may use */
			$why = sprintf( __( 'It uses {%1$s}. It may use {%2$s}.', 'zorderz' ), reset( $other ), implode( '}, {', $names ) );
			return null;
		}
		return $s;
	}

	/* ─────────────────────────── the settings ─────────────────────────── */

	public static function register_settings(): void {
		foreach ( self::TEXTS as $key => $option ) {
			register_setting( 'zic_settings_group', $option, array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => static function ( $value ) use ( $key ) {
					return self::posted( $key, $value );
				},
			) );
		}
	}

	/** What the settings form sent for a text. One that cannot be taken leaves the text as it was, and the page says why. */
	public static function posted( string $key, $value ): string {
		$s = self::clean( $key, $value, $why );
		if ( null !== $s ) {
			return $s;
		}
		add_settings_error( self::TEXTS[ $key ], 'zic_words_' . $key, self::labels()[ $key ] . ': ' . $why . ' ' . __( 'It was left as it was.', 'zorderz' ) );
		return (string) get_option( self::TEXTS[ $key ], '' );
	}

	/** @return array<string,string> */
	private static function labels(): array {
		return array(
			'receipt_subject' => __( 'Receipt email: subject', 'zorderz' ),
			'receipt_text'    => __( 'Receipt email: what it says', 'zorderz' ),
			'thanks_heading'  => __( 'Thank-you page: heading', 'zorderz' ),
			'thanks_text'     => __( 'Thank-you page: what it says', 'zorderz' ),
		);
	}

	/** The rows of the settings screen for these texts. The words used while one is empty stand in its box, in grey. */
	public static function rows( array $keys ): void {
		$neutral = array(
			'receipt_subject' => __( 'Payment received, thank you', 'zorderz' ),
			'receipt_text'    => __( 'Thank you for your payment.', 'zorderz' ),
			'thanks_heading'  => __( 'Thank you for your payment', 'zorderz' ),
			/* translators: {business} is filled in by the page: leave it as it is */
			'thanks_text'     => __( '{business} has received it, and a receipt is on its way by email.', 'zorderz' ),
		);
		$help    = array(
			'receipt_subject' => __( 'Leave blank for the words in grey. {business} is your business\'s name.', 'zorderz' ),
			'receipt_text'    => __( 'It stands between "Hi" with the customer\'s name and the amount with the invoice\'s number. Leave blank for the words in grey. {business} is your business\'s name, {customer} the customer\'s.', 'zorderz' ),
			'thanks_heading'  => __( 'Of the thank-you page of this site. Leave blank for the words in grey. {business} is your business\'s name.', 'zorderz' ),
			'thanks_text'     => __( 'Leave blank for the words in grey. {business} is your business\'s name.', 'zorderz' ),
		);
		foreach ( $keys as $key ) {
			list( $most, $lines ) = self::RULES[ $key ];
			$option = self::TEXTS[ $key ];
			$now    = (string) get_option( self::TEXTS[ $key ], '' );
			echo '<tr><th><label for="' . esc_attr( $option ) . '">' . esc_html( self::labels()[ $key ] ) . '</label></th><td>';
			if ( $lines ) {
				echo '<textarea id="' . esc_attr( $option ) . '" name="' . esc_attr( $option ) . '" rows="4" class="large-text" maxlength="' . (int) $most . '" placeholder="' . esc_attr( $neutral[ $key ] ) . '">' . esc_textarea( $now ) . '</textarea>';
			} else {
				echo '<input type="text" id="' . esc_attr( $option ) . '" name="' . esc_attr( $option ) . '" class="large-text" maxlength="' . (int) $most . '" value="' . esc_attr( $now ) . '" placeholder="' . esc_attr( $neutral[ $key ] ) . '" />';
			}
			echo '<p class="description">' . esc_html( $help[ $key ] ) . '</p></td></tr>';
		}
	}

	/* ─────────────────────────── an Identity Pack ─────────────────────────── */

	/** On `zdz_identity_pack_consumers`. */
	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		$paths = array( 'invoices.receipt_subject', 'invoices.receipt_text', 'invoices.thanks_heading', 'invoices.thanks_text', 'invoices.thanks_url' );
		$consumers['invoices-words'] = ZDZ_Identity_Pack::option_consumer( __( 'Invoices', 'zorderz' ), 'voice', $paths, array( __CLASS__, 'plan' ) );
		return $consumers;
	}

	/** voice.yml invoices -> the four texts and the thank-you page's address, each checked as the settings form checks it. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		foreach ( self::TEXTS as $key => $option ) {
			if ( ! array_key_exists( "invoices.$key", $data ) ) {
				continue;
			}
			$s = self::clean( $key, $data[ "invoices.$key" ], $why );
			if ( null === $s ) {
				$plan['refused'][] = array( 'path' => "invoices.$key", 'why' => $why );
			} elseif ( $s !== (string) get_option( $option, '' ) ) {   // none set and '' are the same
				ZDZ_Identity_Pack::plan_option( $plan, "invoices.$key", $option, $s );
			}
		}
		if ( array_key_exists( 'invoices.thanks_url', $data ) ) {
			$url = is_scalar( $data['invoices.thanks_url'] ) ? trim( (string) $data['invoices.thanks_url'] ) : ( null === $data['invoices.thanks_url'] ? '' : 'x' );
			if ( '' !== $url && ( ! preg_match( '#\Ahttps?://[^\s/]+\S*\z#i', $url ) || esc_url_raw( $url ) !== $url ) ) {
				$plan['refused'][] = array( 'path' => 'invoices.thanks_url', 'why' => __( 'The whole address of a page, https://..., or "" for the thank-you page of this site.', 'zorderz' ) );
			} elseif ( $url !== (string) get_option( self::URL, '' ) ) {
				ZDZ_Identity_Pack::plan_option( $plan, 'invoices.thanks_url', self::URL, $url );
			}
		}
		return $plan;
	}
}
