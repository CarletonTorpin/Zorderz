<?php
/**
 * ZANA_Identity — the assistant's part of an Identity Pack: how it sounds, how the business's e-mails sound, and each
 * person's daily Ai allowance. Each is checked as the assistant reads it, shown in the pack's preview, written on apply and put back exactly on revert
 * (ZDZ_Identity_Pack::option_consumer()).
 *
 *   voice.yml
 *     assistant:
 *       name: Robin                      # what the assistant calls itself; none: "the assistant"
 *       lines:                           # short sentences about how to sound, never facts, prices or people
 *         - Plain words, short sentences.
 *     email:
 *       voice:                           # how the business's e-mails sound: a list of sentences, or one line of text,
 *                                        # 200 to 40,000 characters in all. The pack reader has no block text ("|").
 *                                        # Every app that drafts an e-mail reads it (writing.voice_for).
 *         - Greet the reader by first name.
 *         - Say what happens next, and when.
 *   rules.yml
 *     ai_spend:
 *       daily_per_person_usd: 3          # 0 = no daily stop; at most ZANA_Allowance::MAX_USD
 *     ledger:
 *       pay_methods:                     # what people here call a payment type of the billing system
 *         Quick transfer: Bank Transfer
 *     chat:
 *       pictures: false                  # true: people may add pictures and PDFs to a question; they are sent to the Ai
 *       second_look: off                 # complex or all: a quick model compares an answer with its data first
 *       customer_word: garden            # sent as a message on its own, it turns customer view on and off; "" for none
 *       customer_own: false              # true: whoever turns customer view on can say which customer looks on (ZANA_Customer_Own)
 *       shared_device: false             # true: the shared device may ask how many, what an item costs, and how things are done
 *       shared_device_model: same        # which model answers there: same (everybody's), quick, or quick_high
 *       shared_device_starters:          # its starter questions, a list
 *         - How many jobs did we do this month?
 *       share_with_admins: false         # true: people may let administrators read chats of theirs
 *       website_pages:                   # the pages of the website the chat may open; [] for none
 *         - { name: Services, url: "https://www.example.com/services", words: [our work], kind: page }   # page, tool, or company
 *
 * Not from a pack: the postal-code lookup service (option zana_zip_place_url). It is where customers' postcodes are
 * sent, which a person on this site chooses (the pack's preview says so).
 *
 * Registered on the Identity Pack's consumer registry (`zdz_identity_pack_consumers`).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Identity {

	const NAME_MAX  = 60;
	const LINE_MAX  = 400;
	const LINES_MAX = 40;

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		$label = __( 'Chat assistant', 'zorderz' );
		$consumers['assistant-voice']     = ZDZ_Identity_Pack::option_consumer( $label, 'voice', array( 'assistant' ), array( __CLASS__, 'plan_voice' ) );
		$consumers['email-voice']         = ZDZ_Identity_Pack::option_consumer( __( 'Email voice', 'zorderz' ), 'voice', array( 'email.voice' ), array( __CLASS__, 'plan_email_voice' ) );
		$consumers['assistant-allowance'] = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'ai_spend.daily_per_person_usd' ), array( __CLASS__, 'plan_allowance' ) );
		$consumers['pay-methods']         = ZDZ_Identity_Pack::option_consumer( __( 'Names of payment methods', 'zorderz' ), 'rules', array( 'ledger.pay_methods' ), array( __CLASS__, 'plan_pay_methods' ) );
		$consumers['chat-pictures']       = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.pictures' ), array( __CLASS__, 'plan_pictures' ) );
		$consumers['chat-second-look']    = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.second_look' ), array( __CLASS__, 'plan_second_look' ) );
		$consumers['chat-customer-word']  = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.customer_word' ), array( __CLASS__, 'plan_customer_word' ) );
		$consumers['chat-customer-own']   = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.customer_own' ), array( __CLASS__, 'plan_customer_own' ) );
		$consumers['chat-shared-device']  = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.shared_device' ), array( __CLASS__, 'plan_shared_device' ) );
		$consumers['chat-shared-model']   = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.shared_device_model' ), array( __CLASS__, 'plan_shared_model' ) );
		$consumers['chat-shared-starters'] = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.shared_device_starters' ), array( __CLASS__, 'plan_shared_starters' ) );
		$consumers['chat-share-admins']   = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.share_with_admins' ), array( __CLASS__, 'plan_share_with_admins' ) );
		$consumers['chat-website-pages']  = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'chat.website_pages' ), array( __CLASS__, 'plan_website_pages' ) );
		return $consumers;
	}

	/** rules.yml chat.website_pages → option zana_page_nav_map: a list of pages, each with a name and a web address. */
	public static function plan_website_pages( array $data ): array {
		$plan  = ZDZ_Identity_Pack::plan();
		$path  = 'chat.website_pages';
		$v     = $data[ $path ];
		$kinds = array( 'page' => 'primary_pages', 'tool' => 'tools', 'company' => 'company_utility' );
		$map   = array();
		foreach ( is_array( $v ) ? $v : array( null ) as $p ) {
			$g = is_array( $p ) ? ( $kinds[ $p['kind'] ?? 'page' ] ?? '' ) : '';
			if ( '' === $g || array_diff( array_keys( $p ), array( 'name', 'url', 'words', 'kind' ) ) || ! is_array( $p['words'] ?? array() ) ) {
				$g = '';
			} else {
				$map[ $g ][] = array( 'name' => $p['name'] ?? '', 'url' => $p['url'] ?? '', 'aliases' => $p['words'] ?? array() );
			}
			if ( '' === $g ) {
				$plan['refused'][] = array( 'path' => $path, 'why' => 'A list of pages: name, url (https://...), words (a list), and kind (page, tool, or company).' );
				return $plan;
			}
		}
		$clean = ZANA_Page_Nav::clean_map( $map );
		if ( array_sum( array_map( 'count', $clean ) ) !== count( $v ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( 'Each page needs a name and an address that begins with https:// or http://; at most %d pages.', ZANA_Page_Nav::PAGES_MAX ) );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Page_Nav::OPT, $clean ? (string) wp_json_encode( $clean ) : '' );
		return $plan;
	}

	/** rules.yml chat.customer_own → option zana_customer_own: true or false, nothing else. */
	public static function plan_customer_own( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'chat.customer_own';
		if ( ! is_bool( $data[ $path ] ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => 'true or false.' );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Customer_Own::OPTION, $data[ $path ] ? '1' : '0' );
		return $plan;
	}

	/** rules.yml chat.customer_word → option zana_customer_word: one word or a short phrase, or "" for none. */
	public static function plan_customer_word( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'chat.customer_word';
		$v    = $data[ $path ];
		$w    = is_string( $v ) ? ZANA_Customer_View::sanitize_word( $v ) : '';
		if ( ! is_string( $v ) || ( '' !== trim( $v ) && '' === $w ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( 'A word or a short phrase of %d to %d characters.', ZANA_Customer_View::WORD_MIN, ZANA_Customer_View::WORD_MAX ) );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Customer_View::WORD_OPT, $w );
		return $plan;
	}

	/** rules.yml chat.second_look → option zana_second_look: off, complex, or all. */
	public static function plan_second_look( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'chat.second_look';
		$v    = false === $data[ $path ] ? 'off' : $data[ $path ];
		if ( ! is_string( $v ) || ! in_array( $v, ZANA_Second_Look::MODES, true ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => 'off, complex, or all.' );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Second_Look::OPTION, $v );
		if ( 'off' !== $v ) {
			$plan['notes'][] = 'a second look at answers takes some seconds longer and counts toward each person\'s daily Ai allowance.';
		}
		return $plan;
	}

	/** rules.yml chat.pictures → option zana_send_pictures: true or false, nothing else. */
	public static function plan_pictures( array $data ): array {
		return self::plan_switch( $data, 'chat.pictures', ZANA_Attach::OPTION, 'pictures and PDFs people add to a question are then sent to the Ai as they are, with every name and number they show.' );
	}

	/** rules.yml chat.shared_device → option zana_shared_device_chat. */
	public static function plan_shared_device( array $data ): array {
		return self::plan_switch( $data, 'chat.shared_device', ZANA_Shared_Device::OPTION, 'the shared device then has a chat that answers with counts, prices from the price book, and how things are done; everybody who stands there can read it.' );
	}

	/** rules.yml chat.shared_device_model → option zana_shared_device_model: same, quick, or quick_high. */
	public static function plan_shared_model( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'chat.shared_device_model';
		if ( ! in_array( $data[ $path ], ZANA_Shared_Device::MODELS, true ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => 'same, quick, or quick_high.' );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Shared_Device::MODEL_OPT, $data[ $path ] );
		return $plan;
	}

	/** rules.yml chat.share_with_admins → option zana_share_with_admins. */
	public static function plan_share_with_admins( array $data ): array {
		return self::plan_switch( $data, 'chat.share_with_admins', ZANA_Chat_Sharing::OPTION, 'people may then let administrators read chats of theirs; nothing is shared until a person does it.' );
	}

	/** rules.yml chat.shared_device_starters → option zana_shared_device_starters: a list of questions, or [] for Core's. */
	public static function plan_shared_starters( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'chat.shared_device_starters';
		$raw  = $data[ $path ];
		$all  = is_array( $raw ) && $raw === array_filter( $raw, 'is_string' );
		$text = $all ? ZANA_Starters::sanitize( implode( "\n", $raw ) ) : '';
		if ( ! $all || ( array() !== $raw && count( explode( "\n", $text ) ) !== count( $raw ) ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( 'A list of questions, each on its own and none twice; at most %d.', ZANA_Starters::MAX ) );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Shared_Device::STARTERS_OPT, $text );
		return $plan;
	}

	/** A setting that is true or false and nothing else; $note is what to know of it when it is on. */
	private static function plan_switch( array $data, string $path, string $option, string $note ): array {
		$plan = ZDZ_Identity_Pack::plan();
		if ( ! is_bool( $data[ $path ] ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => 'true or false.' );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, $option, $data[ $path ] ? '1' : '0' );
		if ( $data[ $path ] ) {
			$plan['notes'][] = $note;
		}
		return $plan;
	}

	/** rules.yml ledger.pay_methods → option zana_pay_method_names: a word people here use => the billing system's payment type. */
	public static function plan_pay_methods( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'ledger.pay_methods';
		$raw  = $data[ $path ];
		$text = is_array( $raw ) && $raw === array_filter( $raw, 'is_string' ) ? ZANA_Pay_Methods::sanitize( $raw ) : '';
		if ( array() !== $raw && ( '' === $text || count( explode( "\n", $text ) ) !== count( (array) $raw ) ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => 'A word people use and the payment type it means, such as "Quick transfer: Bank Transfer"; at most 30.' );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Pay_Methods::OPTION, $text );
		return $plan;
	}

	/**
	 * What people here call the connected billing system and CRM, lower case: what the business calls them (the filters
	 * zdz_system_of_record_label and zdz_crm_label), whole and word by word, and the names of the platform's own connectors. A reader of a typed
	 * question takes these words as the service, never as a person or a place.
	 *
	 * @return string[]
	 */
	public static function service_words(): array {
		$w = array( 'freshbooks', 'nutshell' );
		if ( function_exists( 'apply_filters' ) ) {
			foreach ( array( 'zdz_system_of_record_label', 'zdz_crm_label' ) as $f ) {
				$label = strtolower( trim( (string) preg_replace( '/^the\s+/i', '', trim( (string) apply_filters( $f, '' ) ) ) ) );
				$w     = array_merge( $w, array( $label ), array_filter( explode( ' ', $label ), function ( $x ) { return strlen( $x ) > 3; } ) );
			}
		}
		return array_values( array_unique( array_filter( $w, 'strlen' ) ) );
	}

	/** service_words() and "crm" as pattern alternatives, for a pattern delimited with "/". */
	public static function service_alt(): string {
		return implode( '|', array_map( function ( $w ) { return preg_quote( $w, '/' ); }, array_merge( self::service_words(), array( 'crm' ) ) ) );
	}

	/**
	 * voice.yml assistant { name, lines } → option zana_voice, as ZANA_Prompt_Builder::voice() reads it. A line that is
	 * not text, or longer than LINE_MAX, is refused by its place; more than LINES_MAX lines, or a name longer than
	 * NAME_MAX, refuses the whole voice: a voice is applied whole or not at all.
	 */
	public static function plan_voice( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'assistant';
		$raw  = $data[ $path ];
		ZDZ_Identity_Pack::refuse_extra( $plan, $path, $raw, array( 'name', 'lines' ) );
		$raw   = is_array( $raw ) ? $raw : array();
		$name  = is_scalar( $raw['name'] ?? null ) ? trim( preg_replace( '/\s+/', ' ', (string) $raw['name'] ) ) : '';
		$lines = array();
		$bad   = false;
		if ( mb_strlen( $name ) > self::NAME_MAX || ( isset( $raw['name'] ) && ! is_scalar( $raw['name'] ) ) ) {
			$plan['refused'][] = array( 'path' => "$path.name", 'why' => sprintf( 'A name of at most %d characters.', self::NAME_MAX ) );
			$bad               = true;
		}
		$given = ZDZ_Identity_Pack::as_list( $raw['lines'] ?? array() );
		if ( count( $given ) > self::LINES_MAX ) {
			$plan['refused'][] = array( 'path' => "$path.lines", 'why' => sprintf( 'At most %d lines.', self::LINES_MAX ) );
			$bad               = true;
		}
		foreach ( $given as $i => $l ) {
			$t = is_string( $l ) ? trim( preg_replace( '/\s+/', ' ', $l ) ) : '';
			if ( '' === $t || mb_strlen( $t ) > self::LINE_MAX ) {
				$plan['refused'][] = array( 'path' => "$path.lines." . ( $i + 1 ), 'why' => sprintf( 'A sentence of text, at most %d characters.', self::LINE_MAX ) );
				$bad               = true;
				continue;
			}
			$lines[] = $t;
		}
		if ( $bad || ( '' === $name && ! $lines ) ) {
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Prompt_Builder::VOICE_OPT, array( 'name' => $name, 'lines' => $lines ) );
		$plan['notes'][] = 'the voice lines say how the assistant sounds; they are sent with every chat, so they must hold no facts, prices or people.';
		return $plan;
	}

	/**
	 * voice.yml email.voice → option zana_email_voice, as ZANA_Writing_Voice reads it: a text, or a list of sentences. One
	 * that is not text, or is shorter or longer than a voice may be, is refused whole.
	 */
	public static function plan_email_voice( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'email.voice';
		$raw  = $data[ $path ];
		$text = '';
		if ( is_string( $raw ) ) {
			$text = trim( (string) preg_replace( "/\r\n?/", "\n", $raw ) );
		} elseif ( is_array( $raw ) && $raw && count( $raw ) === count( array_filter( $raw, 'is_string' ) ) ) {
			$text = '- ' . implode( "\n- ", array_filter( array_map( 'trim', array_values( $raw ) ), 'strlen' ) );
		}
		$len = mb_strlen( $text );
		if ( $len < ZANA_Writing_Voice::VOICE_MIN || $len > ZANA_Writing_Voice::VOICE_MAX ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( 'A text, or a list of sentences, of %d to %d characters in all.', ZANA_Writing_Voice::VOICE_MIN, ZANA_Writing_Voice::VOICE_MAX ) );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Writing_Voice::OPTION, $text );
		$plan['notes'][] = 'the email voice says how emails sound; it goes to the Ai with every email draft, so it must hold no facts, prices or people.';
		return $plan;
	}

	/** rules.yml ai_spend.daily_per_person_usd → option zana_ai_allowance: dollars a person may spend a day, 0 to MAX_USD. */
	public static function plan_allowance( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'ai_spend.daily_per_person_usd';
		$v    = $data[ $path ];
		if ( ! is_numeric( $v ) || (float) $v < 0 || (float) $v > ZANA_Allowance::MAX_USD ) {
			/* translators: %s: the most allowed */
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( 'US dollars a person may spend a day, from 0 (no daily stop) to %s.', number_format( ZANA_Allowance::MAX_USD, 0 ) ) );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZANA_Allowance::OPTION, ZANA_Allowance::sanitize( $v ) );
		return $plan;
	}
}
