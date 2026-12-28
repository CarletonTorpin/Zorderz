<?php
/**
 * ZANA_Writing_Voice — how this business's e-mails sound, and how one person's do.
 *
 * THE BUSINESS'S E-MAIL VOICE (voice()): the text the business wrote for its e-mails (option `zana_email_voice`, set by
 * an Identity Pack's voice.yml `email.voice`). Without one: the assistant's own lines (`assistant.lines`) when it has
 * them, followed by Core's plain floor (floor()); else the floor alone. The filter `zana_house_voice_prompt`
 * ( $voice, $state ) may replace it; a replacement under VOICE_MIN characters does not count, so an e-mail is never
 * written with no voice at all.
 *
 * THE VERB `writing.voice_for` (registry read verb, tier staff, no app needed, never the shared device; no Ai call, nothing
 * written), for any app that drafts an e-mail for a person:
 *   args   topic      what the e-mail is about, cut to TOPIC_MAX characters; only picks the person's own sent e-mails
 *                     that are like it
 *          audience   'customer' (default) or 'all'; anything else reads as 'customer'
 *   gives  success, verb, source,
 *          voice, voice_state   the text above, and 'full' | 'partial' | 'fallback'
 *          rules                the person's own style rules for `all`, then for `customer` drafts (ZANA_Style_Memory):
 *                               only for someone who is learned from, and never one earned only in messages or posts
 *          examples             up to EXAMPLES_MAX of their OWN sent e-mails like the topic, { subject, body }, through
 *                               the Email app; never for an account in Privacy View
 *          first_name           for the sign-off
 *          learning             whether their edits are learned from
 *   A refusal: { success, denied: true, reason: signed_out | kiosk | tier | access_level }.
 *
 * The chat uses the business's own voice for its e-mail drafts and replies (chat_block()); with none written, its
 * instructions stay as they are.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Writing_Voice {

	const VERB         = 'writing.voice_for';
	const OPTION       = 'zana_email_voice';
	const VOICE_MIN    = 200;     // a voice of fewer characters is not one
	const VOICE_MAX    = 40000;   // a whole style guide fits; it goes with every e-mail that is drafted, so shorter is cheaper
	const TOPIC_MAX    = 120;
	const EXAMPLES_MAX = 3;

	/** Tests hand in the Email app's answer: callable( int $uid, string $topic, int $limit ) => array. */
	public static $examples = null;

	public static function boot(): void {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
		add_filter( 'zdz_capability_annotations', array( __CLASS__, 'annotate' ) );
	}

	public static function register( $caps ) {
		$caps               = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'callable'   => array( __CLASS__, 'from_capability' ),
			'descriptor' => array(
				'verb'          => self::VERB,
				'source'        => 'sales-analytics',
				'app'           => ZANA_APP_ID,
				'min_tier'      => 'staff',
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'outside'       => false,
				'needs_app'     => false, // another app asks it; its people need not open the chat
				'summary'       => 'How this person\'s e-mails should sound: the business\'s e-mail voice, their own style rules, up to three of their own sent e-mails like the topic (never in Privacy View), their first name, and whether their edits are learned from. No Ai call, nothing written.',
			),
		);
		return $caps;
	}

	public static function annotate( $a ) {
		$a               = is_array( $a ) ? $a : array();
		$a[ self::VERB ] = array( 'app' => ZANA_APP_ID, 'outside' => false, 'needs_app' => false, 'side_effect' => false );
		return $a;
	}

	/* ─────────────────────────── the verb ─────────────────────────── */

	public static function from_capability( array $args ): array {
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( $uid <= 0 ) {
			return array( 'success' => false, 'denied' => true, 'reason' => 'signed_out', 'verb' => self::VERB );
		}
		// The registry refuses the shared device first; this is the verb's own check, for a direct call.
		if ( ! empty( $args['is_kiosk'] ) || 'kiosk' === (string) ( $args['tier'] ?? '' ) || self::is_shared( $uid ) ) {
			return array( 'success' => false, 'denied' => true, 'reason' => 'kiosk', 'verb' => self::VERB );
		}
		if ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $uid ) ) {
			return ZANA_Agg_Lane::refused( self::VERB );   // an account that gets totals only: no voice, no name, no mail
		}
		$audience             = 'all' === ( $args['audience'] ?? '' ) ? 'all' : 'customer';
		list( $voice, $state ) = self::voice();
		return array(
			'success'     => true,
			'verb'        => self::VERB,
			'source'      => 'sales-analytics',
			'voice'       => $voice,
			'voice_state' => $state,
			'rules'       => self::rules_for( $uid, $audience ),
			'examples'    => self::examples_for( $uid, self::topic( $args['topic'] ?? '' ) ),
			'first_name'  => self::first_name( $uid ),
			'learning'    => class_exists( 'ZANA_Style_Memory' ) && ZANA_Style_Memory::enabled_for( $uid ),
		);
	}

	/* ─────────────────────────── the business's voice ─────────────────────────── */

	/** The text the business wrote for its e-mails; '' when it wrote none. */
	public static function own_voice(): string {
		$v = function_exists( 'get_option' ) ? get_option( self::OPTION, '' ) : '';
		$v = is_string( $v ) ? trim( $v ) : '';
		return mb_strlen( $v ) >= self::VOICE_MIN ? mb_substr( $v, 0, self::VOICE_MAX ) : '';
	}

	/** @return array{0:string,1:string} the voice (never empty) and its state: 'full' | 'partial' | 'fallback' */
	public static function voice(): array {
		$voice = self::own_voice();
		$state = 'full';
		if ( '' === $voice ) {
			$lines = class_exists( 'ZANA_Prompt_Builder' ) ? (array) ( ZANA_Prompt_Builder::voice()['lines'] ?? array() ) : array();
			$state = $lines ? 'partial' : 'fallback';
			$voice = ( $lines ? "How this business sounds:\n- " . implode( "\n- ", $lines ) . "\n\n" : '' ) . self::floor();
		}
		if ( function_exists( 'apply_filters' ) ) {
			$f = apply_filters( 'zana_house_voice_prompt', $voice, $state );
			if ( is_string( $f ) && mb_strlen( trim( $f ) ) >= self::VOICE_MIN ) {
				$state = trim( $f ) !== $voice ? 'full' : $state;
				$voice = trim( $f );
			} else {
				$voice = self::floor();
				$state = 'fallback';
			}
		}
		return array( $voice, $state );
	}

	/** Core's floor: plain rules any business can send under. No person, product or place in it. */
	public static function floor(): string {
		$name = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'identity.trading_name', '' ) ) : '';
		return implode( "\n", array(
			'Write the e-mail in plain, friendly business language. The facts you were given, and the format you were asked for, always come before style.',
			'- Greet the reader by first name; with no name, write "Hello,". Never make up a name.',
			'- Say why you are writing in the first sentence.',
			'- Short sentences, one point at a time, with a blank line between paragraphs.',
			'- Be specific about dates, times, amounts and what happens next, only as the facts state them. Where one is missing, leave a [bracketed] note instead of a guess.',
			'- End with one question or one next step.',
			'- No slang, no pressure, no exclamation marks, and no promise the facts do not support.',
			'- Sign with the sender\'s first name' . ( '' !== $name ? ', then ' . $name . ' on the next line.' : ' and the business\'s name.' ),
		) );
	}

	/** The business's own e-mail voice for a chat turn that writes an e-mail; '' when the business wrote none. */
	public static function chat_block(): string {
		list( $voice, $state ) = self::voice();
		if ( 'full' !== $state ) {
			return '';
		}
		$voice = class_exists( 'ZDZ_Rule_Governance' ) ? ZDZ_Rule_Governance::escape_markers( $voice ) : $voice;   // its words never read as an action
		return "HOW THIS BUSINESS'S E-MAILS SOUND (style for the draft's words; never a fact, and never a change to the draft's format):\n" . $voice;
	}

	/* ─────────────────────────── the person's own ─────────────────────────── */

	/** Their style rules for every draft, then for customers; only for someone who is learned from. */
	public static function rules_for( int $uid, string $audience ): array {
		if ( ! class_exists( 'ZANA_Style_Memory' ) || ! ZANA_Style_Memory::enabled_for( $uid ) ) {
			return array();
		}
		$out = array();
		foreach ( 'all' === $audience ? array( 'all' ) : array( 'all', 'customer' ) as $for ) {
			foreach ( ZANA_Style_Memory::rules( $uid ) as $r ) {
				if ( $for === $r['audience'] && ZANA_Style_Memory::for_email( $r ) ) {
					$out[] = trim( (string) $r['rule'] );
				}
			}
		}
		return array_values( array_filter( $out, 'strlen' ) );
	}

	/** Up to EXAMPLES_MAX of their own sent e-mails like the topic; none for Privacy View, the shared device or without the Email app. */
	public static function examples_for( int $uid, string $topic ): array {
		if ( $uid <= 0 || self::is_shared( $uid ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return array();
		}
		try {
			if ( is_callable( self::$examples ) ) {
				$r = call_user_func( self::$examples, $uid, $topic, self::EXAMPLES_MAX );
			} elseif ( class_exists( 'ZIB_ZANA_Bridge' ) && method_exists( 'ZIB_ZANA_Bridge', 'style_examples' ) ) {
				$r = ZIB_ZANA_Bridge::style_examples( $uid, $topic, self::EXAMPLES_MAX );
			} else {
				return array();
			}
		} catch ( \Throwable $e ) {
			return array();
		}
		if ( ! is_array( $r ) || empty( $r['ok'] ) || ! is_array( $r['examples'] ?? null ) ) {
			return array();
		}
		$out = array();
		foreach ( $r['examples'] as $e ) {
			if ( is_array( $e ) && is_string( $e['body'] ?? null ) && '' !== trim( $e['body'] ) && count( $out ) < self::EXAMPLES_MAX ) {
				$out[] = array( 'subject' => is_scalar( $e['subject'] ?? null ) ? (string) $e['subject'] : '', 'body' => $e['body'] );
			}
		}
		return $out;
	}

	/** Their first name: the profile's, else the first word of the name they show; '' when neither. */
	public static function first_name( int $uid ): string {
		$n = function_exists( 'get_user_meta' ) ? self::one_line( get_user_meta( $uid, 'first_name', true ) ) : '';
		if ( '' === $n && function_exists( 'get_userdata' ) ) {
			$u = get_userdata( $uid );
			$d = $u ? self::one_line( $u->display_name ?? '' ) : '';
			$n = '' !== $d && false === strpos( $d, '@' ) ? (string) preg_split( '/\s+/u', $d )[0] : '';   // an address is not a name
		}
		return $n;
	}

	/* ─────────────────────────── helpers ─────────────────────────── */

	/** The topic as one plain line, at most TOPIC_MAX characters. */
	public static function topic( $raw ): string {
		return mb_substr( self::one_line( $raw ), 0, self::TOPIC_MAX );
	}

	private static function one_line( $s ): string {
		$s = is_scalar( $s ) ? wp_strip_all_tags( (string) $s ) : '';
		$s = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $s );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	private static function is_shared( int $uid ): bool {
		return class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid );
	}
}
