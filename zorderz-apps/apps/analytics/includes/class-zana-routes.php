<?php
/**
 * ZANA_Routes — what the chat answers by rule, what it adds to the model's instructions, and what it does to every
 * answer before anyone reads it.
 *
 * before_model(): a narrow question one app answers is answered by that app, and the model is never asked:
 *   first: "desk lamp price for 3"         ZANA_Price_Route (the published price book, the price and the math)
 *          "how many … did we sell in …"   ZANA_Count_Route (the counting verb, the period kept, what it counts by said)
 *   0. "reply to #1"                       ZANA_Mail_Reply_Route: the one exception, where a model does read one email
 *                                           (the person's own, picked by them, handed over by the inbox app) to draft
 *                                           its answer; decided first, by rule
 *   1. "show me the <page> page"           ZANA_Page_Nav (the business's page list)
 *   2. "how many hours did I work…"        ZANA_Hours_Route (hours.lookup)
 *   3. "plan 3 routes near … for …"        ZANA_Plan_Routes (opens the Route Planner)
 *   4. "who can … ?"                       ZANA_App_Reads (roles.who_can)
 *      "where does the job on … stand?"     ZANA_Project_Route (jobs.project_lookup)
 *   5. "what sizes of <item> have we measured?"  ZANA_Measurements (the measurement notes the ledger keeps)
 *   6. sales, estimates, money owed, leads   ZANA_Copy_First (the site's own copy of the billing system and the CRM), when
 *                                           one of the ledger's readers takes the whole question
 *      "what did we say last week about …?" ZANA_Chat_List (the person's own earlier chats, with links that open them)
 *      "what is on invoice 1001?"           ZANA_Doc_Route (one document by its number), then what the apps answer in the
 *                                           ask bar ("my open estimates")
 *      "what do we have on file for …?"     ZANA_Customer_Block, only to ask "Did you mean …?" or "Which one?"; what is on
 *                                           file is the model's to tell, from the records it hands over
 *   7. a question about the person's mail   ZANA_Mail_Route (the inbox app); when the inbox cannot answer, the person
 *                                           is told so — a mail question is never answered by a model.
 *
 * extras(): the turn's additional instructions — "About you", the business's facts, the website pages, Charts, direct
 * messages, email drafting (with the outreach rest period and the person's own past emails as a style guide), the
 * person's "don't use my mail", the web rule.
 *
 * after_model(): chart blocks run and drawn, model-written buttons removed, library links made real, a draft naming an
 * admin-only zone taken out, an email-draft card only on a turn that asked for one, direct-message drafts held for
 * Send, access codes cut. finish() (after the outbound
 * gate): the server's chart buttons and the web note.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Routes {

	/**
	 * A rule answer for this turn, or null (the model answers). { answer, kind, plan, instant? }. plan is the mail decision,
	 * which extras() reads (an email to write, a declined mailbox); instant: the page says the answer was worked out from
	 * the business's records with no Ai step (a price or a count that was given, never a refusal).
	 */
	public static function before_model( int $uid, string $message, array $history, array $ctx = array() ): array {
		$shared = ! empty( $ctx['shared_device'] );
		if ( class_exists( 'ZANA_App_Reads' ) ) {
			ZANA_App_Reads::reset();
		}
		if ( class_exists( 'ZANA_Charts_Tool' ) ) {
			ZANA_Charts_Tool::reset();
		}
		if ( class_exists( 'ZANA_Count_Route' ) ) {
			ZANA_Count_Route::reset();
		}
		$out = array( 'answer' => null, 'kind' => '', 'plan' => array() );
		if ( $shared || $uid <= 0 ) {
			return $out;
		}
		if ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $uid ) ) {
			return array( 'answer' => ZANA_Agg_Lane::REFUSAL, 'kind' => 'access_level', 'plan' => array() );   // totals only: no app, mail or stored data answers it
		}
		$fence = ZANA_Markers::data_start();
		if ( '' !== $fence && false !== strpos( $message, $fence ) ) {
			return $out;   // a widget block shared into the chat is the model's to read
		}

		if ( ! empty( $ctx['files'] ) ) {
			return array( 'plan' => self::beside_a_file( $uid, $message, $history, $ctx ) ) + $out;
		}

		// A short price question is answered from the price book: ahead of every other route, and never by a model.
		if ( class_exists( 'ZANA_Price_Route' ) ) {
			$a = ZANA_Price_Route::route( $uid, $message, $history );
			if ( null !== $a ) {
				return array( 'answer' => $a, 'kind' => 'price', 'plan' => array(), 'instant' => ZANA_Price_Route::is_answer( $a ) );
			}
		}
		// How many pieces were sold is counted by the counting verb; a question that asks more gets the count as data.
		if ( class_exists( 'ZANA_Count_Route' ) ) {
			$a = ZANA_Count_Route::route( $uid, $message, $history );
			if ( null !== $a ) {
				return array( 'answer' => $a, 'kind' => 'piece_count', 'plan' => array(), 'instant' => ZANA_Count_Route::is_answer( $a ) );
			}
		}

		// "reply to #1": one email of the person's own, answered as a draft. Ahead of every other route (the mailbox
		// route would only list it again); a line of its own when the reply cannot start.
		if ( class_exists( 'ZANA_Mail_Reply_Route' ) ) {
			$mr = ZANA_Mail_Reply_Route::route( $uid, $message, $history, $ctx );
			if ( null !== $mr ) {
				return $mr;
			}
		}

		$a = ZANA_Page_Nav::route( $message );
		if ( null !== $a ) {
			return array( 'answer' => $a, 'kind' => 'page', 'plan' => array() );
		}
		$a = ZANA_Hours_Route::route( $uid, $message, $history );
		if ( null !== $a ) {
			return array( 'answer' => $a, 'kind' => 'hours', 'plan' => array() );
		}
		$a = ZANA_Plan_Routes::route( $uid, $message );
		if ( null !== $a ) {
			return array( 'answer' => $a, 'kind' => 'plan_routes', 'plan' => array() );
		}
		$ar = ZANA_App_Reads::route( $uid, $message, $history );
		if ( is_array( $ar ) ) {
			return array( 'answer' => (string) $ar['markdown'], 'kind' => 'app_read', 'plan' => array() );
		}
		if ( class_exists( 'ZANA_Project_Route' ) ) {
			$a = ZANA_Project_Route::route( $uid, $message );
			if ( null !== $a ) {
				return array( 'answer' => $a, 'kind' => 'project', 'plan' => array() );
			}
		}
		if ( class_exists( 'ZANA_Measurements' ) ) {
			$a = ZANA_Measurements::route( $uid, $message );
			if ( null !== $a ) {
				return array( 'answer' => $a, 'kind' => 'measurements', 'plan' => array() );
			}
		}
		$cf = class_exists( 'ZANA_Copy_First' ) ? ZANA_Copy_First::route( $uid, $message ) : null;
		if ( null !== $cf ) {
			return array( 'answer' => $cf['answer'], 'kind' => $cf['kind'], 'plan' => array() );
		}
		if ( class_exists( 'ZANA_Chat_List' ) && empty( $ctx['privacy_view'] ) ) {
			$a = ZANA_Chat_List::recall( $uid, $message, (int) ( $ctx['session_id'] ?? 0 ) );
			if ( null !== $a ) {
				return array( 'answer' => $a, 'kind' => 'earlier_chats', 'plan' => array() );
			}
		}
		if ( class_exists( 'ZANA_Doc_Route' ) ) {
			$a = ZANA_Doc_Route::route( $uid, $message ) ?? ZANA_Doc_Route::quick( $uid, $message );
			if ( null !== $a ) {
				return array( 'answer' => $a, 'kind' => 'document', 'plan' => array() );
			}
		}
		if ( class_exists( 'ZANA_Customer_Block' ) ) {
			$a = ZANA_Customer_Block::route( $uid, $message, $history );
			if ( null !== $a ) {
				return array( 'answer' => $a, 'kind' => 'which_customer', 'plan' => array() );
			}
		}

		$plan = ZANA_Mail_Route::plan( $uid, $message, $history, $ctx );
		if ( '' !== (string) ( $plan['mail'] ?? '' ) ) {
			$a = ZANA_Mail_Route::answer( $plan, $uid, $message );
			return array(
				'answer' => null !== $a ? $a : ZANA_Mail_Route::unread(),
				'kind'   => 'mail_' . $plan['mail'],
				'plan'   => $plan,
				'failed' => null === $a,
			);
		}
		$out['plan'] = $plan;
		return $out;
	}

	/** A question about a file is the model's: only whether it asks for an email, or for no look at the mailbox, is read here. */
	private static function beside_a_file( int $uid, string $message, array $history, array $ctx ): array {
		return array_intersect_key( ZANA_Mail_Route::plan( $uid, $message, $history, $ctx ), array( 'email_task' => 1, 'declined' => 1 ) );
	}

	/** The turn's additional instructions (each a separate block; empty ones are left out). */
	public static function extras( int $uid, string $message, array $history, array $plan, array $flags = array() ): array {
		$out = array();
		$add = function ( $s ) use ( &$out ) {
			if ( is_string( $s ) && '' !== trim( $s ) ) {
				$out[] = trim( $s );
			}
		};
		$add( ZANA_User_Memory::prompt_block( $uid ) );
		$add( class_exists( 'ZANA_Style_Memory' ) ? ZANA_Style_Memory::prompt_block( $uid ) : '' );   // how this person writes, by audience
		$tier = class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::tier_of( $uid ) : 'viewer';
		$add( ZANA_Company_Facts::block( $tier ) );
		$add( ZANA_Page_Nav::prompt_block() );
		if ( ! empty( $flags['charts_vocab'] ) ) {
			$add( ZANA_Charts_Tool::prompt_block( (array) $flags['charts_vocab'] ) );
		}
		if ( empty( $flags['privacy_view'] ) ) {
			$add( ZANA_DM_Card::prompt_block( $uid ) );
		}
		if ( ! empty( $plan['declined'] ) ) {
			$add( 'The person asked you NOT to use their mailbox for this question: answer from everything else, and do not offer to search their email.' );
		}
		if ( ! empty( $plan['email_task'] ) && empty( $flags['privacy_view'] ) ) {
			$add( ZANA_Compose::draft_rules() );
			$add( class_exists( 'ZANA_Writing_Voice' ) ? ZANA_Writing_Voice::chat_block() : '' );   // how the business's e-mails sound, when it wrote that
			$add( self::cooldown_block( $message, $history ) );
			$add( self::style_block( $uid, $message, $history ) );
		}
		if ( ! empty( $flags['web'] ) ) {
			$add( ZANA_Web_Note::prompt_rule() );
		}
		return $out;
	}

	/** The outreach rest period for the addresses the person typed in this conversation ('' when it is off). */
	public static function cooldown_block( string $message, array $history ): string {
		if ( ZANA_Email_Cooldown::days() <= 0 ) {
			return '';
		}
		$res = array();
		foreach ( ZANA_Email_Turn::typed_addresses( $history, $message ) as $addr ) {
			$res[ $addr ] = ZANA_Email_Cooldown::check( '', $addr );
		}
		return ZANA_Email_Cooldown::prompt_block( $res );
	}

	/** Up to three of the person's own sent emails like this one, for their voice only (fenced as data). */
	public static function style_block( int $uid, string $message, array $history ): string {
		if ( ! class_exists( 'ZIB_ZANA_Bridge' ) || ! method_exists( 'ZIB_ZANA_Bridge', 'style_examples' ) ) {
			return '';
		}
		$topic = ZANA_Email_Turn::style_topic( $message, $history );
		try {
			$r = ZIB_ZANA_Bridge::style_examples( $uid, $topic, 3 );
		} catch ( \Throwable $e ) {
			return '';
		}
		if ( empty( $r['ok'] ) || empty( $r['examples'] ) ) {
			return '';
		}
		$t = "HOW THIS PERSON WRITES EMAILS (their own sent emails" . ( empty( $r['related'] ) ? ', recent ones' : ', ones like this' ) . "): copy their length, greeting, tone and sign-off; never copy facts, names or addresses from them.\n";
		foreach ( (array) $r['examples'] as $i => $e ) {
			$t .= '--- example ' . ( $i + 1 ) . " ---\nSubject: " . (string) ( $e['subject'] ?? '' ) . "\n" . (string) ( $e['body'] ?? '' ) . "\n";
		}
		return ZANA_Markers::fence( $t );
	}

	/** Every answer, before it is saved or shown. */
	public static function after_model( string $text, int $uid, int $session_id, array $flags = array() ): string {
		$text = ZANA_Charts_Tool::strip_chip_markup( $text );
		$text = ZANA_Plan_Routes::strip_chip_markup( $text );
		$text = (string) preg_replace( '/<!--\s*ZANA_OPEN_PAGE:[\s\S]*?-->/', '', $text );   // only the page route writes a page directive
		if ( false !== stripos( $text, '[' . ZANA_Charts_Tool::MARKER . ']' ) ) {
			$text = ZANA_Charts_Tool::handle_markers( $text, $uid, (array) ( $flags['charts_vocab'] ?? array() ), ! empty( $flags['charts_vocab'] ) );
		}
		$vl = ZANA_Vault_Links::apply( $text, $uid );
		$text = (string) $vl['text'];
		$text = ZANA_Charts_Tool::guard_admin_only_zones( $text );
		$text = self::email_drafts_only_when_asked( $text, ! empty( $flags['email_task'] ) && empty( $flags['privacy_view'] ) );
		if ( ! empty( $flags['privacy_view'] ) ) {
			$text = (string) preg_replace( '/\[(ZANA_DM_DRAFT|ZANA_POST_DRAFT):[^\]]*\]([\s\S]*?)\[\/\1\]/', '$2', $text );   // no button that writes
		} else {
			if ( class_exists( 'ZANA_Copy_Age' ) ) {
				$text = ZANA_Copy_Age::in_drafts( $text, (string) ( $flags['data_text'] ?? '' ) );   // figures from an old copy leave the chat with their age
			}
			$text = ZANA_DM_Card::hold( $text, $uid, $session_id );
		}
		return (string) ZANA_Sealed::cut( $text );
	}

	/**
	 * An email-draft card only on a turn that asked for an email (or a change to the last draft), never in Privacy View:
	 * otherwise the block's words stay as plain text and no card is drawn.
	 */
	public static function email_drafts_only_when_asked( string $text, bool $allowed ): string {
		if ( $allowed ) {
			return $text;
		}
		return (string) preg_replace( '/\[\/?ZDZ_EMAIL_DRAFT(?::[^\]\n]{0,80})?\]\n?/', '', $text );
	}

	/** After the outbound gate: the server's own chart buttons and the web note. */
	public static function finish( string $text, array $flags = array() ): string {
		return rtrim( $text ) . ZANA_Charts_Tool::chips_html() . ZANA_Web_Note::disclosure( ! empty( $flags['web'] ) );
	}
}
