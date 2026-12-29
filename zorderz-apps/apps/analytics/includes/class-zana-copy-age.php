<?php
/**
 * ZANA_Copy_Age — an answer whose figures come from an old copy says how old they are, and the SERVER says it.
 *
 * The site keeps its own copy of the billing system, read every hour. While the billing system cannot be read
 * (ZANA_Billing_Down), the chat answers from that copy (ZANA_Copy_First::stale_why() decides when it may), and this class
 * prints one line under the answer: the billing system could not be read, how far the copy reaches, and that anything
 * newer may be missing; or that it is not connected any more, when that is so. A model can forget such a line, reword it or copy an old one, so a line a model wrote is taken
 * out and the server's own is put there, after every check of the answer, wherever an answer is saved.
 *
 *   one turn     begin() … finish(), end(). used() notes the age of what the turn read in place of the billing system.
 *   the chat     a later answer that repeats one of those figures carries the line too, with the time of the answer it
 *                came from; a figure this turn read again, or worked out again from what it read, does not. Models read an
 *                earlier line as a short fact in brackets.
 *   pay          never from an old copy (ZANA_Staff_Pay): such a turn may use none, and in what its models read the
 *                figures of earlier answers that came from one are left out. The words, lists and dates stay.
 *                From the first such answer on, however long ago it was given, a question about pay itself reads no figure
 *                of any answer: a later one may have said it again in round numbers. A "yes" to the chat's own offer to work
 *                out somebody's pay is a question about pay (ZANA_Pay_Offer).
 *   drafts       a message or an email the model drafts leaves the chat without what stands under the answer. When it holds
 *                a figure from an old copy, a sentence with its age is put into the draft before it is held (in_drafts()):
 *                the person sees it on the card and may take it out.
 *   cut texts    a message that shortens an answer keeps the line (keep_line()); notes for a model keep its short form.
 *
 * The line is written in the business's own date and time format and in the language of the page. The wordings printed on
 * this site are kept (option `zana_copy_age_forms`, a short list), so that a line is known again after the language changes.
 *
 * On a day when the billing system answers, nothing here changes an answer by a character.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Copy_Age {

	/** The wordings of the line this site has printed (a language has its own). */
	const FORMS_OPT = 'zana_copy_age_forms';

	/** How the line's short form begins, which models read. */
	const TAG = '[Billing figures above: from the site\'s own copy, complete up to ';

	/** What stands under an earlier answer whose figures are left out of a question about pay. */
	const LEFT_OUT = '[The billing figures of this earlier answer are left out: the billing system could not be read then, so they came from an old copy, and pay, commission and what anyone is owed are never worked out from an old copy. If this question needs them, use the data of this turn; if they are not there either, say so in one sentence.]';

	/** ... and under a later one, which may have said such a figure again. */
	const LEFT_OUT_TOO = '[The billing figures of this earlier answer are left out as well: an answer before it had figures from an old copy, and this one may repeat them. Pay, commission and what anyone is owed are never worked out from an old copy. If this question needs a figure, use the data of this turn; if it is not there either, say so in one sentence.]';

	/** What the model is told when a question about pay meets an outage: %1$s what is wrong, %2$s until when it waits. */
	const PAY_WAITS = '=== PAY WAITS ===' . "\n" . 'The billing system %1$s, and this question is (or may be) about pay: commission, payroll, or what the people who do the work are owed. That is never worked out from an old copy. Say plainly, in a sentence, that it has to wait until the billing system %2$s. Give no figure for it, none from earlier in the chat, and no estimate. Do not offer to work it out another way.' . "\n" . '=== END PAY WAITS ===';

	/** A year as it is written: four plain digits, no money sign, mark or cents ("$2,026" is money). */
	const YEAR = '(?<![\d.,\p{Sc}])(?<!\p{Sc}\s)20[0-4]\d(?![\d%]|[.,\x{2019}\x{a0}]\d|\s?[KkMm]\b|\s?\p{Sc})';

	/**
	 * This turn, or null outside one: message, before (the person's earlier questions), last (the chat's last answer, when it
	 * stands right before the message), chat (chat_stale()), older (callable(): bool, did an answer before those the models
	 * read carry the line?), pay (ZANA_Staff_Pay::look(); null: not asked yet), times (unix: how far the copy reached for what it read), live (it read something else live).
	 */
	private static $turn = null;

	/* ─────────────────────────── one turn ─────────────────────────── */

	/**
	 * A turn of the chat begins. $history: the chat's earlier messages as they are kept: { role, content }; $older: asked only
	 * for a question about pay, whether an answer older than those carries the line (has_line()).
	 */
	public static function begin( string $message, array $history = array(), ?callable $older = null ): void {
		$before = array();
		foreach ( $history as $h ) {
			if ( is_array( $h ) && 'user' === ( $h['role'] ?? '' ) && is_string( $h['content'] ?? null ) ) {
				$before[] = $h['content'];
			}
		}
		ZANA_Copy_First::reset();   // a range or a count read for another turn of this process is that turn's, with its line
		if ( class_exists( 'ZANA_Count_Route', false ) ) {
			ZANA_Count_Route::reset();
		}
		$last       = end( $history );
		$last       = is_array( $last ) && 'assistant' === ( $last['role'] ?? '' ) && is_string( $last['content'] ?? null ) ? $last['content'] : '';
		self::$turn = array( 'message' => $message, 'before' => array_slice( $before, -10 ), 'last' => $last, 'chat' => self::chat_stale( $history ), 'older' => $older, 'pay' => null, 'waits' => null, 'times' => array(), 'live' => false );
	}

	/** Does an answer carry the line, or its short form? */
	public static function has_line( string $answer ): bool {
		return '' !== self::when_of( $answer ) || false !== strpos( $answer, self::TAG );
	}

	public static function end(): void {
		self::$turn = null;
	}

	/** Is this a turn whose answer the server will put the line under? Nothing else may use an old copy. */
	public static function in_turn(): bool {
		return null !== self::$turn;
	}

	/** What this turn is about, for an old copy: 'sales' (it may answer), 'pay', or '' (nobody can tell, so it waits). */
	private static function about(): string {
		if ( null === self::$turn ) {
			return '';
		}
		if ( null === self::$turn['pay'] ) {
			self::$turn['pay'] = ZANA_Staff_Pay::look( self::$turn['message'], self::$turn['before'], array() !== self::$turn['chat'] );
			if ( 'pay' !== self::$turn['pay']['about'] && '' !== self::$turn['last'] && ZANA_Pay_Offer::taken( self::$turn['message'], self::$turn['last'] ) ) {
				self::$turn['pay'] = array( 'about' => 'pay', 'points' => true );   // "yes" to "Want me to work out the commission on that?"
			}
		}
		return self::$turn['pay']['about'];
	}

	/** May figures of an old copy be in this turn's answer? */
	public static function may(): bool {
		return 'sales' === self::about();
	}

	/** Is this turn about pay itself? Such a turn has no figure of an old copy, whatever the day. */
	public static function is_pay(): bool {
		return 'pay' === self::about();
	}

	/** ... or does something in it point to pay, although nobody can tell: a number that may be a rate, a share, someone? */
	public static function may_be_pay(): bool {
		return '' !== self::about() ? self::is_pay() : ! empty( self::$turn['pay']['points'] );
	}

	/**
	 * Charts and the records tool read the same copy by another road. Must they stand aside in this turn? While the billing
	 * system cannot be read and the copy is old: yes, unless the question is plainly about sales and the copy is one that may
	 * stand in. On any other day they are what they always are.
	 *
	 * Asked twice in a turn, so that nobody waits for an answer the turn does not need: before the model is asked, with what
	 * is known already ($look false: a failed read of the last minutes; a question about pay looks for itself), and again
	 * when the model asks for a chart or a record ($look true: the billing system is looked at, once).
	 */
	public static function feeds_wait( bool $look = true ): bool {
		if ( null === self::$turn || ! self::copy_is_old() ) {
			return false;
		}
		$at = ZANA_Copy_First::reached( 'invoices' );
		if ( self::may() && $at > 0 && ZANA_Ledger_Periods::now() - $at <= ZANA_Copy_First::STALE_MAX_S ) {
			return false;   // they may be read, and fed() says how old they are
		}
		$down = $look || self::is_pay() ? ZANA_Billing_Down::now( ZANA_Copy_First::hourly_failed( 'invoices' ) ) : ZANA_Billing_Down::skip();
		return $down || ( ZANA_Billing_Down::gone() && self::may_be_pay() );   // not connected (the look itself may have heard it): nothing to wait for but for pay, and fed() says how old they are
	}

	/** A model's text that asks for charts or records which have to wait: without the requests, and with a sentence that says so. */
	public static function waits_answer( string $said = '' ): string {
		foreach ( array( 'ZANA_Charts_Tool', 'ZANA_Records' ) as $tool ) {
			if ( class_exists( $tool ) ) {
				$mark = preg_quote( constant( $tool . '::MARKER' ), '/' );
				$said = (string) preg_replace( array( '/\[' . $mark . '\].*?\[\/' . $mark . '\]\s*/si', '/\[\/?' . $mark . '\].*$/si' ), '', $said );
			}
		}
		$said = trim( $said );
		if ( ZANA_Billing_Down::gone() ) {
			/* translators: %s: the billing system */
			return ( '' !== $said ? $said . "\n\n" : '' ) . sprintf( __( 'I cannot give figures for that: %s is not connected to this site, and the site\'s own copy of it is not current.', 'zorderz' ), ZANA_Copy_First::billing_system() );
		}
		/* translators: %s: the billing system */
		return ( '' !== $said ? $said . "\n\n" : '' ) . sprintf( __( 'I cannot give figures for that just now: %s is not answering, and the site\'s own copy of it is not current. Please ask again when it can be read.', 'zorderz' ), ZANA_Copy_First::billing_system() );
	}

	/** When charts or records were read for this turn's answer: during an outage their figures are as old as the copy. */
	private static function fed(): void {
		$read = false;
		foreach ( array( 'ZANA_Charts_Tool', 'ZANA_Records' ) as $tool ) {
			$read = $read || ( class_exists( $tool, false ) && call_user_func( array( $tool, 'results' ) ) );
		}
		if ( $read && null !== self::$turn && self::copy_is_old() && ( ZANA_Billing_Down::now( ZANA_Copy_First::hourly_failed( 'invoices' ) ) || ZANA_Billing_Down::gone() ) ) {
			self::used( ZANA_Copy_First::reached( 'invoices' ), true );
		}
	}

	/** Has the site a copy of the invoices that has not caught up in time? (A site that keeps none has nothing old to say.) */
	private static function copy_is_old(): bool {
		return ZANA_Copy_First::enabled() && ZANA_Copy_First::kept( 'invoices' ) && ! ZANA_Copy_First::fresh( 'invoices' );
	}

	/** All the data a turn's model has read: the turn's own, and what Charts and the records tool gave it. */
	public static function data_text( array $data ): string {
		$t = (string) ( $data['text'] ?? '' );
		foreach ( array( 'ZANA_Charts_Tool', 'ZANA_Records' ) as $tool ) {
			$t .= class_exists( $tool, false ) && call_user_func( array( $tool, 'results' ) ) ? "\n\n" . (string) call_user_func( array( $tool, 'block' ) ) : '';
		}
		return trim( $t );
	}

	/**
	 * A question about pay, or one that nobody can place with a word of pay in it, while the billing system cannot be read and
	 * the copy is old: nothing that was fed by that copy may answer it. Asked cheapest first; on any other day it is the
	 * copy's age alone.
	 */
	public static function pay_waits(): bool {
		if ( null === self::$turn ) {
			return false;
		}
		if ( null === self::$turn['waits'] ) {
			self::$turn['waits'] = ZANA_Copy_First::enabled() && ! ZANA_Copy_First::fresh( 'invoices' ) && ! self::may()
				&& ( self::is_pay() || ZANA_Staff_Pay::says_pay( self::$turn['message'], self::may_be_pay() ) )
				&& ( ZANA_Billing_Down::now( ZANA_Copy_First::hourly_failed( 'invoices' ) ) || ZANA_Copy_First::gone() );
		}
		return self::$turn['waits'];
	}

	/** What the model is told then. */
	public static function pay_waits_text(): string {
		$gone = ZANA_Billing_Down::gone();
		return sprintf( self::PAY_WAITS, $gone ? 'is not connected to this site' : 'is not answering just now', $gone ? 'is connected again' : 'answers again' );
	}

	/**
	 * This turn read something from the copy in place of the billing system; $at (unix): how far the copy reaches. A copy that
	 * was never read to its end says no time (0): with $any that is noted too, and said.
	 */
	public static function used( int $at, bool $any = false ): void {
		if ( null !== self::$turn && ( $at > 0 || $any ) && ! in_array( $at, self::$turn['times'], true ) ) {
			self::$turn['times'][] = max( 0, $at );
		}
	}

	/** This turn read something from the billing system itself. */
	public static function read_live(): void {
		if ( null !== self::$turn ) {
			self::$turn['live'] = true;
		}
	}

	/** The chat's earlier messages as this turn's models read them. Without an earlier line: as they are. */
	public static function history( array $history ): array {
		if ( null === self::$turn || ( ! self::$turn['chat'] && ( null === self::$turn['older'] || ! self::may_be_pay() ) ) ) {
			return $history;
		}
		$pay = ! self::may();
		$all = self::may_be_pay() && null !== self::$turn['older'] && (bool) call_user_func( self::$turn['older'] );   // "about eight thousand", said since an old answer that the models no longer read
		if ( ! self::$turn['chat'] && ! $all ) {
			return $history;
		}
		foreach ( $history as $i => $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			if ( '' !== self::when_said( $m ) ) {
				$history[ $i ]['content'] = $pay ? self::for_pay( (string) $m['content'] ) : self::for_model( (string) $m['content'] );
				$all                      = $all || self::may_be_pay();
			} elseif ( $all && 'assistant' === ( $m['role'] ?? '' ) && is_string( $m['content'] ?? null ) ) {
				$left                     = self::without_figures( $m['content'] );
				$history[ $i ]['content'] = $left === $m['content'] ? $left : $left . "\n\n" . self::LEFT_OUT_TOO;
			}
		}
		return $history;
	}

	/** What stands beside old figures when one of the last questions was about pay: this turn read them, or an earlier answer has them. */
	const PAY_BESIDE      = 'An earlier question about pay still waits. Do not work it out from these figures. The numbers in it are left out.';
	const PAY_BESIDE_CHAT = 'An earlier question was about pay. Never work pay out from the figures of an earlier answer that came from the site\'s own copy. The numbers in that question are left out.';

	/**
	 * A sales question may be answered from an old copy although a question about pay stands before it. The rate of that one
	 * and the old figures must not meet unguarded: its numbers are taken out as the model reads them, with those of the
	 * answer to it, and a sentence says that it waits. Without an old figure, or in a turn about pay itself: as they are.
	 *
	 * Asked before the model is called, and again when it has asked for charts or records.
	 *
	 * @param array[] $messages what the model is about to read; the last one is this turn's question
	 * @param bool    $asked    charts or records are about to be read: they are fed by the same copy, so it is looked whether that is old
	 */
	public static function beside_pay( array $messages, bool $asked = false ): array {
		if ( null === self::$turn || ! self::may() ) {
			return $messages;
		}
		$before = array();
		$masked = $messages;
		$latest = 0;   // the last of the person's questions that was about pay, counted from the first
		$after  = false;
		$said   = '';   // the answer right before one of them
		$top    = 0;
		foreach ( array_slice( $messages, 0, -1 ) as $i => $m ) {
			$role = (string) ( $m['role'] ?? '' );
			if ( 'system' === $role || ! is_string( $m['content'] ?? null ) ) {
				$top = 'system' === $role && $top === $i ? $i + 1 : $top;   // where the instructions and the data end
				continue;
			}
			if ( 'user' === $role ) {
				$look     = ZANA_Staff_Pay::look( $m['content'], array_slice( $before, -10 ) );
				$after    = 'pay' === $look['about'] || $look['points'] || ( '' !== $said && ZANA_Pay_Offer::taken( $m['content'], $said ) );
				$before[] = $m['content'];
				$latest   = $after ? count( $before ) : $latest;
			}
			$said = 'assistant' === $role ? $m['content'] : '';
			if ( $after && ( 'user' === $role || '' === self::when_said( $m ) ) ) {
				$masked[ $i ]['content'] = self::without_rates( $m['content'] );
			}
		}
		if ( ! $latest ) {
			return $messages;
		}
		$read = self::$turn['times'] || ( $asked && self::copy_is_old() && ( ZANA_Billing_Down::now( ZANA_Copy_First::hourly_failed( 'invoices' ) ) || ZANA_Billing_Down::gone() ) );
		if ( ! $read && ! self::$turn['chat'] ) {
			return $messages;   // no old figure in it
		}
		$masked = array_values( array_filter( $masked, static function ( $m ) { return ! in_array( $m['content'] ?? '', array( self::PAY_BESIDE, self::PAY_BESIDE_CHAT ), true ); } ) );   // said before the charts were asked for
		$top    = min( $top, count( $masked ) - 1 );
		while ( $top > 0 && 'system' !== ( $masked[ $top - 1 ]['role'] ?? '' ) ) {
			$top--;
		}
		if ( $latest > count( $before ) - ZANA_Staff_Pay::LOOK_BACK ) {
			array_splice( $masked, $top, 0, array( array( 'role' => 'system', 'content' => $read ? self::PAY_BESIDE : self::PAY_BESIDE_CHAT ) ) );
		}
		return $masked;
	}

	/** A text without the numbers that may be a rate or a share of something: without_figures(), and a share said in words. */
	private static function without_rates( string $text ): string {
		$n = '\d+(?:[.,]\d+)?';
		$x = preg_replace( array(
			'/\b' . $n . '(?=\s?%|\s*(?:percent|per|each|apiece|an?\s+\p{L}+|por|cada)\b)/iu',   // "May 15 a lamp" is no day of May
			'/\b\d+\s*\/\s*\d+(?=\s+(?:of|on|to|de)\b)/iu',
			'/\b(?:first|second|last|other)\s+half\b(*SKIP)(*F)|\b(?:third|fourth|fifth)\s+(?:day|week|month|quarter)\b(*SKIP)(*F)|\b(?:half|halves|thirds?|fourths?|fifths?|sixths?|sevenths?|eighths?|ninths?|tenths?|twelfths?|twentieths?|double|triple|nickel|dime|a\s+quarter|quarters|mitad|tercios?|cuartos?|quintos?|d[e\x{e9}]cim[oa]s?|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|quince|veinte|treinta|cincuenta|cien)\b/iu',
		), '[left out]', $text );
		return self::without_figures( is_string( $x ) ? $x : '[left out]' );
	}

	/**
	 * An answer as it is saved: with the line under it when this turn's figures came from an old copy, or when it repeats
	 * one of the chat's that did. $data: the data this turn's model read (a model's answer); null for an answer worked out
	 * by rule, whose figures are this turn's own.
	 */
	public static function finish( string $answer, ?string $data = null ): string {
		$note = self::note( $answer, $data );
		return null === $data && '' === $note ? $answer : self::with_note( $answer, $note );
	}

	private static function note( string $answer, ?string $data ): string {
		if ( null === self::$turn ) {
			return '';
		}
		if ( null !== $data ) {
			self::fed();   // also while the answer is still being written
		}
		$t = self::$turn;
		if ( $t['times'] ) {
			$how = ZANA_Billing_Down::gone() ? 'gone' : ( $t['live'] ? 'some' : 'all' );
			return self::line( self::when( min( $t['times'] ) ), $how, ZANA_Billing_Down::refused_sign_in() );
		}
		return null === $data ? '' : self::line( self::repeated( $answer, $data ), 'chat' );
	}

	/** How far the copy reached whose figures, given earlier in the chat, this text says again; '' when it says none. */
	private static function repeated( string $text, string $data ): string {
		$chat = (array) ( self::$turn['chat'] ?? array() );
		if ( ! $chat || ! self::may() ) {
			return '';
		}
		$nothing = '' === trim( $data );
		$mine    = array();
		$sums    = array();
		if ( ! $nothing ) {
			// what this turn's own data holds is this turn's, not the chat's
			$forms = self::figure_forms( $data );
			$mine  = array_map( 'strval', array_keys( $forms ) );
			$sums  = array_map( 'strval', array_keys( $forms, 'exact', true ) );   // amounts, with their cents: no postal code or number of a document
			$rates = 1 === preg_match( '/\b(?:estimates?|quotes?|leads?)\b/i', $data );
			foreach ( $chat as $i => $c ) {
				$chat[ $i ]['figures'] = self::not_read_again( $c, $mine, $rates );
			}
		}
		return self::repeats_chat( $text, $chat, $nothing, $mine, $sums );
	}

	/* ─────────────────────────── a draft that leaves the chat ─────────────────────────── */

	/** The drafts a model writes that a person sends on: a message, a post, an email. */
	const DRAFTS = '/(\[(ZANA_DM_DRAFT|ZANA_POST_DRAFT|ZDZ_EMAIL_DRAFT)(?::[^\]\n]{0,200})?\])([\s\S]*?)(\[\/\2\])/';

	/**
	 * A model's text before its drafts are held: each draft with a figure from an old copy in it, this turn's or one the chat
	 * gave earlier, ends with a sentence that says how old it is. What Send sends, and what the card shows, is this text.
	 */
	public static function in_drafts( string $text, string $data ): string {
		if ( null === self::$turn || ! preg_match( self::DRAFTS, $text ) ) {
			return $text;
		}
		self::fed();
		$out = preg_replace_callback( self::DRAFTS, static function ( $m ) use ( $data ) {
			$was  = self::strip( (string) $m[3] );   // a line the model put in itself would name another time, or none
			$bare = preg_match( '//u', $was ) ? '' : (string) preg_replace( '/[^\x09\x0a\x0d\x20-\x7e]+/', ' ', $was );   // a letter cut in half: its plain letters are read, and the draft stays as it is
			$was  = '' !== $bare ? $was : (string) preg_replace( '/\s*' . str_replace( 'WHEN', '[^\n]{1,80}?', preg_quote( self::draft_line( 'WHEN' ), '/' ) ) . '/u', '', $was );   // so would the sentence of an earlier draft it writes again
			$body = rtrim( $was );
			$read = '' !== $bare ? $bare : $body;
			$at   = '';
			if ( self::$turn['times'] ) {
				$at = self::holds_figure( $read, $data ) ? self::when( min( self::$turn['times'] ) ) : '';
			} elseif ( self::$turn['chat'] ) {
				$at = self::repeated( $read, $data );
				$at = '' === $at && self::says_in_words( $read ) ? self::repeated( $text, $data ) : $at;   // "our best month", in an answer that says an old figure again
			}
			return $m[1] . ( '' === $at ? $was : $body . "\n\n" . self::draft_line( $at ) . ( "\n" === substr( (string) $m[3], -1 ) ? "\n" : '' ) ) . $m[4];
		}, $text );
		return is_string( $out ) ? $out : $text;
	}

	/** The sentence in a draft: the one who reads it has no chat before them. (Worded so that strip() never takes it for the line under an answer.) */
	public static function draft_line( string $when ): string {
		/* translators: 1: the billing system, 2: a day and a time */
		return sprintf( __( 'The figures from %1$s in this message go up to %2$s. Anything newer may be missing.', 'zorderz' ), ZANA_Copy_First::billing_system(), $when );
	}

	/** What stands between a number and what it counts, when it is no such thing: "2019 we sold ...". */
	const NO_NOUN = '(?!(?:we|our|the|total|and|or|was|were|had|for|on|in|by|from|to|of|with|is|are|there|all|when|if|but|so)\b)';

	/**
	 * Does a draft say a figure of this turn's data? Money, a percentage or cents: yes, a model may have worked it out. Any
	 * other number only when the data has it, or when it counts what the billing system holds ("3 jobs"): a phone number, an
	 * address, a time or "2 pm on Friday" is none. And so does one in words ("twelve jobs", "our best month", "twice as many as
	 * in May"), or how a bill stands ("still unpaid"): the sentence too many costs a reader nothing, the one that is missing
	 * makes an old figure a new one.
	 */
	private static function holds_figure( string $body, string $data ): bool {
		list( $num, $sign, $point ) = self::written();
		$left = (string) preg_replace( array(
			'/^\s*(?:to|cc|bcc|from)\s*:.*$/imu',
			'/[\w.+-]+@[\w-]+\.[\w.]+|https?:\/\/\S+/u',
			'/\b\d{1,5}\s+(?:\p{L}[\p{L}\'.]*\s+){1,4}(?:st|street|ave|avenue|rd|road|dr|drive|ln|lane|blvd|boulevard|ct|court|way|pl|place|ter|terrace|cir|circle|trail|pkwy|hwy)\b\.?/iu',
		), '', $body );
		if ( self::says_in_words( $left ) ) {
			return true;
		}
		if ( self::without_figures( $left ) === $left ) {
			return false;
		}
		return 1 === preg_match( '/' . $sign . '\s*\d|\d\s?' . $sign . '|\d\s*%|\bpercent\b|\b(?:hundred|thousand|million)\b|\d' . $point . '\d\d\b(?!' . $point . ')|\b' . $num . '\s+(?:jobs?|invoices?|estimates?|customers?|clients?|orders?|sales|trabajos?|facturas?|clientes?|ventas?)\b/iu', $left . ' ' . self::digits( $left ) )
			|| array() !== array_intersect( self::figures( $left ), self::figures( $data ) );
	}

	/** A figure in words, a comparison of periods, or how a bill stands. */
	private static function says_in_words( string $t ): bool {
		$goods = ZANA_Staff_Pay::goods();
		$noun  = '(?:' . $goods . '|jobs?|invoices?|estimates?|quotes?|customers?|clients?|orders?|leads?|sales|payments?|deposits?|trabajos?|facturas?|clientes?|ventas?)';
		$mon   = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?';
		$n     = '(?:one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|(?:thir|four|fif|six|seven|eigh|nine)teen|(?:twen|thir|for|fif|six|seven|eigh|nine)ty(?:[\s-](?:one|two|three|four|five|six|seven|eight|nine))?|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|doce|quince|veinte|treinta)';
		return 1 === preg_match( '/\b' . $n . '\s+(?:' . self::NO_NOUN . '\p{L}+\s+)?' . $noun . '\b|\b' . $mon . '\s+\d{1,2}\s+(?:' . self::NO_NOUN . '\p{L}+\s+)?' . $noun . '\b'
			. '|\b(?:hundreds?|thousands?|millions?|dozens?|twice|doubled?|tripled?|half\s+(?:of|as)|average|couple\s+of|handful\s+of|(?:no|zero)\s+(?:' . self::NO_NOUN . '\p{L}+\s+)?' . $noun . ')\b'
			. '|\b(?:best|worst|top|most|fewest|highest|lowest|biggest|largest|busiest|slowest)[\s-]+(?:sell\p{L}*|months?|weeks?|days?|years?|quarters?|cit(?:y|ies)|towns?|expensive|popular|' . $noun . ')\b'
			. '|\b(?:more|less|fewer|higher|lower|better|worse|up|down|ahead|behind)\s+(?:(?:than|on|from|over|of|vs\.?|versus|compared\s+(?:to|with))\s+)?(?:last|the\s+(?:last|year|month|same)|a\s+year|' . $mon . ')\b'
			. '|\b(?:unpaid|overdue|past\s+due|outstanding|owes?|owed|balance|pending|(?:is|are|was|were|been|got|still)\s+(?:paid|open|accepted|approved|declined|expired|invoiced|billed|refunded))\b/iu', $t );
	}

	/* ─────────────────────────── the line ─────────────────────────── */

	/** The line's wordings: this answer's own figures, some of them, or figures repeated from earlier in the chat. */
	private static function forms(): array {
		return array(
			/* translators: 1: the billing system, 2: a day and a time */
			'all'  => __( '%1$s could not be read when this was answered, so its figures here are from the site\'s own copy, complete up to %2$s. Anything entered, changed or paid there since then may be missing.', 'zorderz' ),
			/* translators: 1: the billing system, 2: a day and a time */
			'some' => __( '%1$s could not be read when this was answered, so some of its figures here are from the site\'s own copy, complete up to %2$s. Anything entered, changed or paid there since then may be missing.', 'zorderz' ),
			/* translators: 1: the billing system, 2: a day and a time */
			'gone' => __( '%1$s is not connected to this site, so its figures here are from the site\'s own copy, complete up to %2$s. Anything entered, changed or paid there since then is missing.', 'zorderz' ),
			/* translators: 1: the billing system, 2: a day and a time */
			'chat' => __( '%1$s could not be read when this chat looked them up, so its figures repeated here from earlier in the chat are from the site\'s own copy, complete up to %2$s. Anything entered, changed or paid there since then may be missing.', 'zorderz' ),
		);
	}

	/**
	 * The line the server puts under an answer; '' without a time.
	 *
	 * @param string $when how far the copy reaches: when()
	 * @param string $how  'all' | 'some' | 'chat' | 'gone' (the billing system is not connected any more)
	 * @param bool   $auth it was the sign-in that was refused, which only a person can mend: said, or nobody would hear of it
	 */
	public static function line( string $when, string $how = 'all', bool $auth = false ): string {
		if ( '' === trim( $when ) ) {
			return '';
		}
		$forms = self::forms();
		$form  = $forms[ $how ] ?? $forms['all'];
		self::remember( $form );
		return '_' . sprintf( $form, self::first_up( ZANA_Copy_First::billing_system() ), $when )
			/* translators: %s: the billing system */
			. ( $auth ? ' ' . sprintf( __( 'The site could not sign in to %s: if it is up, it needs to be connected again in Settings.', 'zorderz' ), ZANA_Copy_First::billing_system() ) : '' ) . '_';
	}

	/** "Tue, Dec 22, 4:05 am EST": a moment the way the business writes it, always with its day, because an answer is read again later. */
	public static function when( int $t ): string {
		if ( $t <= 0 ) {
			return __( 'a time the site did not keep', 'zorderz' );
		}
		$tz  = ZANA_Ledger_Periods::tz();
		$d   = ( new DateTimeImmutable( '@' . $t ) )->setTimezone( $tz );
		$bp  = class_exists( 'ZDZ_Business_Profile' );
		$say = static function ( string $format ) use ( $d, $t, $tz ): string {
			return isset( $GLOBALS['wp_locale'] ) && function_exists( 'wp_date' ) ? (string) wp_date( $format, $t, $tz ) : $d->format( $format );   // the names of days and months in the page's language
		};
		$zone = $d->format( 'T' );
		return $say( $bp ? ZDZ_Business_Profile::date_text( 'D, M j' ) : 'D, M j' ) . ', ' . $say( $bp ? ZDZ_Business_Profile::time_format() : 'g:i a' ) . ' ' . ( preg_match( '/^[+-]\d/', $zone ) ? 'UTC' . $zone : $zone );
	}

	/** What a block of figures read from an old copy opens with, for the model. */
	public static function model_line( int $t ): string {
		return self::first_up( ZANA_Copy_First::billing_system() ) . ( ZANA_Billing_Down::gone() ? ' is not connected to this site' : ' could not be read just now' ) . ', so this is from the site\'s own copy of it, complete up to ' . self::when( $t )
			. '. Anything entered, changed or paid there since then may be missing. The site prints a line saying so under your answer, and adds it to a message or an email you draft: do not write one yourself, and never call these figures live, current or up to date.';
	}

	private static function first_up( string $s ): string {
		return mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 );
	}

	private static function remember( string $form ): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		$known = array_values( array_filter( (array) get_option( self::FORMS_OPT, array() ), 'is_string' ) );
		if ( ! in_array( $form, $known, true ) ) {
			$known[] = $form;
			update_option( self::FORMS_OPT, array_slice( $known, -12 ), false );
		}
	}

	/** The patterns that find the line in a text: [ whole, with "when" in it ], and one that finds anything beginning like it. */
	private static function patterns(): array {
		static $made = array( '', array() );
		$forms = array_values( array_unique( array_merge( array_values( self::forms() ), array_filter( (array) ( function_exists( 'get_option' ) ? get_option( self::FORMS_OPT, array() ) : array() ), 'is_string' ) ) ) );
		$key   = implode( "\n", $forms );
		if ( $key === $made[0] ) {
			return $made[1];
		}
		$out = array( 'line' => array(), 'like' => array() );
		foreach ( $forms as $f ) {
			$re            = str_replace( array( '%1\$s', '%2\$s' ), array( '.{1,80}?', '(?<when>[^\n]{4,80}?)' ), preg_quote( $f, '/' ) );
			$out['line'][] = '/^[ \t>*_]*' . $re . '[^\n]*$/mu';
			$after         = strpos( $f, '%1$s' );
			$start         = false !== $after && $after < 40 ? mb_substr( substr( $f, $after + 4 ), 0, 32 ) : '';   // " could not be read when this ..."
			if ( mb_strlen( $start ) >= 24 && false === strpos( $start, '%' ) ) {
				$out['like'][] = '/^[^\n]{1,90}?' . preg_quote( $start, '/' ) . '[^\n]*$/mu';
			}
		}
		$made = array( $key, $out );
		return $out;
	}

	/** The text without the server's line, a model's copy of it, or its short form, wherever it stands. Text without one, or with nothing else, comes back as it was. */
	public static function strip( string $text ): string {
		$p = self::patterns();
		$t = $text;
		foreach ( array_merge( $p['line'], $p['like'], array( '/[ \t]*' . preg_quote( self::TAG, '/' ) . '[^\]\n]*\]/u' ) ) as $re ) {
			$x = preg_replace( $re, '', $t );
			$t = is_string( $x ) ? $x : $t;
		}
		if ( $t === $text ) {
			return $text;
		}
		$t = rtrim( (string) preg_replace( "/\n{3,}/", "\n\n", $t ) );
		return '' === trim( $t ) ? $text : $t;
	}

	/** [ the server's line as it stands in a text, how far it says the copy reached ]; two empty strings when it carries none. */
	private static function found( string $text ): array {
		foreach ( self::patterns()['line'] as $re ) {
			if ( preg_match_all( $re, $text, $m, PREG_SET_ORDER ) ) {
				$last = end( $m );
				return array( trim( $last[0] ), trim( $last['when'] ) );
			}
		}
		return array( '', '' );
	}

	/** How far the copy reached, as the line under this text says it ('' : it carries none). */
	public static function when_of( string $text ): string {
		return self::found( $text )[1];
	}

	/** ... of one of a chat's messages: the line under an answer, or its short form in notes made from other chats. */
	private static function when_said( array $m ): string {
		$t = is_string( $m['content'] ?? null ) ? $m['content'] : '';
		$w = 'assistant' === ( $m['role'] ?? '' ) ? self::when_of( $t ) : '';
		return '' === $w && preg_match( '/' . preg_quote( self::TAG, '/' ) . '([^\]\n]{4,80})\]/u', $t, $x ) ? $x[1] : $w;
	}

	/** A text with the server's line under it: once, and never a model's own. */
	public static function with_note( string $text, string $note ): string {
		$t = self::strip( $text );
		return '' === $note || '' === trim( $t ) ? $t : rtrim( $t ) . "\n\n" . $note;
	}

	/** The line's short form, for a model or for notes that are cut, from the line or from its short form ('' when the text carries neither). */
	public static function tag( string $text ): string {
		$w = self::when_said( array( 'role' => 'assistant', 'content' => $text ) );
		return '' === $w ? '' : self::TAG . $w . ']';
	}

	/** An earlier answer as a model reads it: the line becomes a fact in brackets, so that no model copies it. */
	public static function for_model( string $text ): string {
		return '' === self::when_of( $text ) ? $text : rtrim( self::strip( $text ) ) . "\n\n" . self::tag( $text );
	}

	/** A text shortened by $cut( text, characters ), the line whole at its end; the short form ($short) for a model's notes. */
	public static function keep_line( string $text, int $max, callable $cut, bool $short = false ): string {
		$line = $short ? self::tag( $text ) : self::found( $text )[0];
		if ( '' === $line ) {
			return (string) $cut( $text, $max );
		}
		return rtrim( (string) $cut( self::strip( $text ), max( 1, $max - mb_strlen( $line ) - 2 ) ) ) . ( $short ? ' ' : "\n\n" ) . $line;
	}

	/* ─────────────────────────── a question about pay ─────────────────────────── */

	/** An earlier answer for a question about pay: when it carries the line, its figures are taken out and LEFT_OUT stands under it. */
	public static function for_pay( string $text ): string {
		if ( '' === self::when_of( $text ) && false === strpos( $text, self::TAG ) ) {
			return $text;
		}
		return self::without_figures( self::strip( $text ) ) . "\n\n" . self::LEFT_OUT;
	}

	/** A text without its figures: years, dates, times and list numbers stay. */
	public static function without_figures( string $text ): string {
		list( $num, $sign ) = self::written();
		$goods = '(?:' . self::NO_NOUN . '\p{L}+\s+)?' . ZANA_Staff_Pay::goods();
		$mon  = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*';
		$keep = '(?:^|\n)[ \t>*_-]*\d{1,2}[.)](?=\s)|\b\d{4}-\d\d(?:-\d\d)?\b|\b\d{1,2}[\/.]\d{1,2}[\/.]\d{2,4}\b|\b(?:0?[1-9]|[12]\d|3[01])\/(?:0?[1-9]|[12]\d|3[01])\b'
			. '|\b' . $mon . '\.?\s+(?:3[01]|[12]?\d)(?:st|nd|rd|th)?\b(?![.,\x{2019}]?\d)(?!\s+(?:jobs?|invoices?|estimates?|customers?|sales|orders?|leads?|payments?|' . $goods . ')\b)|\b(?:3[01]|[12]?\d)(?:st|nd|rd|th)?\.?\s+' . $mon . '\b|\bQ[1-4]\b|#\s?\d+|\b\d{1,2}:\d\d\b(?:\s?[ap]\.?m\b)?|\b\d{1,2}\s?[ap]\.?m\b|' . self::YEAR . '(?!\s+(?:' . $goods . '\b|in\s+(?:all|total)\b))';
		$what = '(?:' . $sign . '\s?)?' . $num . '(?:\s?%|\s?[km]\b|\s(?:thousand|million|percent|mil|millones)\b)?(?:\s?' . $sign . ')?'
			. '|\b(?:one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|dozen|(?:thir|four|fif|six|seven|eigh|nine)teen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|thousand)\b';
		$x    = preg_replace_callback( '/(' . $keep . ')|(?:' . $what . ')/iu', static function ( $m ) {
			return isset( $m[1] ) && '' !== $m[1] ? $m[0] : '[left out]';
		}, $text );
		return is_string( $x ) ? $x : '[left out]';
	}

	/* ─────────────────────────── figures the chat repeats ─────────────────────────── */

	/** A number and the money sign as the business writes them, as patterns: [ number, sign, decimal mark, thousands mark ]. */
	private static function written(): array {
		$bp    = class_exists( 'ZDZ_Business_Profile' );
		$marks = $bp ? ZDZ_Business_Profile::money_marks() : array( 'sign' => '$', 'point' => '.', 'group' => ',' );
		$point = preg_quote( (string) $marks['point'], '/' );
		$group = array( "\u{00A0}" => '[\x{a0}\x{202f} ]', "\u{2019}" => "['\\x{2019}]" )[ (string) $marks['group'] ] ?? preg_quote( (string) $marks['group'], '/' );
		$sign  = '(?:' . preg_quote( trim( (string) $marks['sign'] ), '/' ) . '|\p{Sc})';
		return array( '\d+(?:' . $group . '\d{3})*(?:' . $point . '\d+)?', $sign, $point, $group );
	}

	/** The figures of a text as plain numbers ("$12,340.00" is "12340", "2.65 thousand" is "2650"): 10 and more, years left out. */
	public static function figures( string $text ): array {
		return array_map( 'strval', array_keys( self::figure_forms( $text ) ) );
	}

	/** ... each with how it was written: 'exact' (with cents), 'about' (in thousands or millions, or "about ..."), else 'plain'; the strictest when it stands there twice. */
	private static function figure_forms( string $text ): array {
		list( $num, $sign, $point, $group ) = self::written();
		$out  = array();
		$text = (string) preg_replace( '/' . self::YEAR . '/u', ' ', $text );
		$re   = '/(\b(?:about|around|roughly|approximately|nearly|almost|over|under|close\s+to|some)\s+|~\s?)?(?:' . $sign . '\s?)?(?<![\d.,])(' . $num . ')(?:\s?([KkMm])\b|\s(thousand|million|mil|millones)\b)?/iu';
		if ( ! preg_match_all( $re, $text, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		$strict = array( 'about' => 0, 'plain' => 1, 'exact' => 2 );
		foreach ( $m as $x ) {
			$n    = (string) preg_replace( array( '/' . $group . '(?=\d{3})/u', '/' . $point . '/u' ), array( '', '.' ), $x[2] );
			$u    = strtolower( (string) ( $x[3] ?? '' ) . (string) ( $x[4] ?? '' ) );
			$form = '' !== $u || '' !== (string) ( $x[1] ?? '' ) ? 'about' : ( preg_match( '/\.\d\d$/', $n ) ? 'exact' : 'plain' );
			if ( '' !== $u ) {
				$n = number_format( (float) $n * ( in_array( $u, array( 'k', 'thousand', 'mil' ), true ) ? 1000 : 1000000 ), 2, '.', '' );
			}
			$n = false === strpos( $n, '.' ) ? $n : rtrim( rtrim( $n, '0' ), '.' );
			if ( (float) $n >= 10 && ( ! isset( $out[ $n ] ) || $strict[ $form ] > $strict[ $out[ $n ] ] ) ) {
				$out[ $n ] = $form;
			}
		}
		return $out;
	}

	/**
	 * What the messages a model reads hold: one { when, figures, form, pct, rate, count } for each answer, oldest first; when = how
	 * far the copy reached for one that carries the line, '' for one that does not (its figures are as good as when it was
	 * given). array() when none carries the line.
	 */
	public static function chat_stale( array $history ): array {
		$rows = array_slice( array_values( $history ), -2 * ( class_exists( 'ZANA_Chat' ) ? ZANA_Chat::HISTORY_TURNS : 12 ) );
		$old  = array();
		foreach ( $rows as $i => $m ) {
			if ( is_array( $m ) && is_string( $m['content'] ?? null ) ) {
				$when = self::when_said( $m );
				if ( 'assistant' === ( $m['role'] ?? '' ) || '' !== $when ) {
					$old[ $i ] = $when;
				}
			}
		}
		if ( ! array_filter( $old, 'strlen' ) ) {
			return array();   // as on every ordinary day
		}
		$num = self::written()[0];
		$out = array();
		foreach ( $old as $i => $when ) {
			$body = self::strip( $rows[ $i ]['content'] );
			$form = array_slice( self::figure_forms( $body ), 0, 400, true );
			$pct  = array();
			$rate = array();   // the ones about estimates or leads
			if ( preg_match_all( '/([^.;,\n]{0,60})\b(' . $num . ')(?:\s?%|\spercent\b)([^.;|\n]{0,40})/u', $body, $p, PREG_SET_ORDER ) ) {
				foreach ( array_slice( $p, 0, 100 ) as $x ) {
					foreach ( self::figures( $x[2] ) as $f ) {
						$pct[] = $f;
						if ( preg_match( '/estimat|quot|clos|conver|accept|\bw[io]n\b|\blead/i', $x[1] . ' ' . $x[3] ) ) {
							$rate[] = $f;
						}
					}
				}
			}
			$out[] = array( 'when' => $when, 'figures' => array_map( 'strval', array_keys( $form ) ), 'form' => $form, 'pct' => $pct, 'rate' => $rate, 'count' => self::counted( $body ) );
		}
		return $out;
	}

	/**
	 * One earlier answer's figures (chat_stale()'s entry) without those this turn has read again: what its own data ($mine)
	 * holds; the same rounded, when it was given rounded ("about $2,700", "$2,650"; "$2,650.00" is only itself); and what is
	 * worked out from figures the data holds too (an average, a share, a difference, a sum). A percentage of estimates or
	 * leads only when this turn read those ($rates). What is left would be the chat's own, if the answer says it.
	 */
	public static function not_read_again( array $was, array $mine, bool $rates = false ): array {
		$have  = array();
		$whole = array();
		foreach ( array_slice( $mine, 0, 6000 ) as $x ) {
			$x                             = (float) $x;
			$have[ (string) $x ]           = true;
			$whole[ (string) round( $x ) ] = $x;
		}
		$most = array_map( 'floatval', array_slice( $mine, 0, 6000 ) );
		rsort( $most );
		$about = static function ( float $f ) use ( $most ) {
			$unit = 1;
			while ( $unit < 1000000 && $f >= 100 * $unit && 0.0 === fmod( $f, 10 * $unit ) ) {
				$unit *= 10;   // "12,300" was rounded to hundreds
			}
			// a figure of two digits is near many amounts: only the largest few, the totals, are taken for it
			foreach ( $f / $unit < 100 ? array_slice( $most, 0, 5 ) : $most as $x ) {
				if ( abs( $x - $f ) <= $unit / 2 ) {
					return $x;
				}
			}
			return null;
		};
		$form  = (array) ( $was['form'] ?? array() );
		$pct   = array_flip( array_map( 'strval', (array) ( $was['pct'] ?? array() ) ) );
		$rate  = array_flip( array_map( 'strval', (array) ( $was['rate'] ?? array() ) ) );
		$both  = array();
		$left  = array();
		$money = array();
		foreach ( (array) ( $was['figures'] ?? array() ) as $f ) {
			$f = (string) $f;
			$n = (float) $f;
			$k = (string) ( $form[ $f ] ?? 'plain' );
			$x = isset( $have[ (string) $n ] ) ? $n : ( 'plain' === $k && isset( $whole[ (string) $n ] ) ? $whole[ (string) $n ] : ( 'about' === $k ? $about( $n ) : null ) );
			if ( null !== $x ) {
				$both[] = $x;   // as it was read, not as it was rounded
			} else {
				$left[] = $f;
			}
			if ( ! isset( $pct[ $f ] ) ) {
				$money[ $f ] = null !== $x;
			}
		}
		if ( ! $both || ! $left ) {
			return $left;
		}
		rsort( $both );
		$both = array_slice( $both, 0, 40 );
		$new  = array();
		foreach ( $both as $i => $a ) {
			foreach ( $both as $j => $b ) {
				if ( $i < $j ) {
					foreach ( array( $a / $b, 100 * $b / $a, $a - $b, $a + $b, 100 * ( $a - $b ) / $b, 100 * ( $a - $b ) / $a ) as $v ) {
						foreach ( array( 0, 1, 2 ) as $p ) {
							$new[ (string) round( $v, $p ) ] = true;
						}
					}
				}
			}
		}
		$top = $both[0];
		krsort( $money, SORT_NUMERIC );
		$again = $money && reset( $money );   // its largest amount was read again: so was what its shares are of
		return array_values( array_filter( $left, static function ( $f ) use ( $new, $top, $pct, $rate, $again, $rates, $form ) {
			$x = (float) $f;
			if ( isset( $pct[ $f ] ) ) {
				return ! ( ( $again || isset( $new[ (string) $x ] ) ) && ( $rates || ! isset( $rate[ $f ] ) ) );
			}
			if ( isset( $new[ (string) $x ] ) ) {
				return false;
			}
			$n = $x > 0 ? round( $top / $x ) : 0;   // the largest over a count (each), or over months or days
			return ! ( $n >= 2 && ( 'exact' === ( $form[ $f ] ?? '' ) ? $n <= 366 && abs( $top / $n - $x ) < 0.006 : $n <= 12 && abs( $top / $n - $x ) < 0.51 ) );
		} ) );
	}

	/**
	 * Which of the chat's figures that came from an old copy does this answer repeat? How far that copy reached (the oldest,
	 * when there are several), or ''. A figure counts as the last answer that held it had it: read live since, it is live.
	 *   $nothing  the turn read nothing whatever, so the chat is all it had: any of those figures counts, and so does a figure
	 *             worked out from them (money, a percentage, a decimal) when the chat's last figures were such
	 *   otherwise only one that is hardly there by chance: 100 and more, or with cents ("17 leads" is not "17 jobs"); said
	 *             again in other words (said_again()), when nothing this turn read ($mine: its data's figures, $sums: the
	 *             amounts among them) explains it
	 */
	public static function repeats_chat( string $answer, array $chat, bool $nothing, array $mine = array(), array $sums = array() ): string {
		$answer = self::strip( $answer );
		$chat   = array_values( $chat );
		$first  = null;
		foreach ( self::figures( $answer ) as $f ) {
			if ( ! $nothing && (float) $f < 100 && false === strpos( $f, '.' ) ) {
				continue;
			}
			for ( $i = count( $chat ) - 1; $i >= 0; $i-- ) {
				if ( in_array( $f, array_map( 'strval', (array) ( $chat[ $i ]['figures'] ?? array() ) ), true ) ) {
					if ( '' !== (string) ( $chat[ $i ]['when'] ?? '' ) ) {
						$first = null === $first ? $i : min( $first, $i );
					}
					break;
				}
			}
		}
		for ( $i = 0; $i < count( $chat ) && ( null === $first || $i < $first ); $i++ ) {
			if ( '' !== (string) ( $chat[ $i ]['when'] ?? '' ) && self::said_again( $answer, $chat, $i, $mine, $sums ) ) {
				$first = $i;
			}
		}
		if ( null !== $first ) {
			return (string) $chat[ $first ]['when'];
		}
		list( , $sign, $point ) = self::written();
		if ( $nothing && preg_match( '/' . $sign . '\s*\d|\d\s?' . $sign . '|\d\s*%|\bpercent\b|\d' . $point . '\d/iu', $answer ) ) {
			for ( $i = count( $chat ) - 1; $i >= 0; $i-- ) {
				if ( ! empty( $chat[ $i ]['figures'] ) ) {
					return (string) ( $chat[ $i ]['when'] ?? '' );
				}
			}
		}
		return '';
	}

	/** Words after a number that say it counts something of its own, or a time ("30 days" is not one of the chat's figures). */
	const NO_COUNT = '/^(?:days?|weeks?|months?|years?|hours?|minutes?|seconds?|times?|percent|thousand|million|and|or|to|of|in|at|on|is|was|were|are|for|from|with|per|than|by|it|the|over|under|about|against|january|february|march|april|may|june|july|august|september|october|november|december)$/u';

	/**
	 * Does an answer say a figure of one earlier answer again, in other words: rounded ("about $7,800", "$7.8k", "$7,778"),
	 * counted ("38 jobs", "thirty-eight jobs"), or set against what this turn read ("$6,896 lower than May", "89% lower")?
	 *
	 * @param array[] $chat chat_stale()'s entries, their figures without what this turn has read again
	 * @param int     $i    the one asked about
	 */
	private static function said_again( string $answer, array $chat, int $i, array $mine, array $sums ): bool {
		$near = static function ( float $f, array $all, bool $about = false ): bool {
			$unit = 1;
			while ( $unit < 1000000 && $f >= ( $about ? 20 : 100 ) * $unit && 0.0 === fmod( $f, 10 * $unit ) ) {
				$unit *= 10;   // "7,800" was rounded to hundreds, "close to 8,000" to thousands
			}
			foreach ( $all as $x ) {
				if ( abs( (float) $x - $f ) <= ( $about ? min( $unit / 2, max( 0.5, 0.07 * $f ) ) : $unit / 2 ) ) {
					return true;
				}
			}
			return false;
		};
		$off    = static function ( float $f, array $all ): float {
			return $all ? min( array_map( static function ( $x ) use ( $f ) { return abs( (float) $x - $f ); }, $all ) ) : INF;
		};
		$answer = self::digits( $answer );
		$forms  = self::figure_forms( $answer );
		$old    = array_values( array_filter( array_map( 'floatval', (array) ( $chat[ $i ]['figures'] ?? array() ) ), static function ( $x ) { return $x >= 100; } ) );
		rsort( $old );
		$old    = array_slice( $old, 0, 10 );
		$mine   = array_map( 'floatval', $mine );
		$since  = array();   // what a later answer gave read live is live
		foreach ( array_slice( $chat, $i + 1 ) as $c ) {
			$since = '' === (string) ( $c['when'] ?? '' ) ? array_merge( $since, array_map( 'floatval', (array) ( $c['figures'] ?? array() ) ) ) : $since;
		}
		$known = array_merge( $mine, $since );
		$fresh = array_filter( array_keys( $forms ), static function ( $f ) use ( $near, $known, $forms ) {
			return ! ( 'exact' === $forms[ $f ] ? in_array( (float) $f, $known, true ) : $near( (float) $f, $known ) );
		} );   // this turn's data does not explain these
		foreach ( $fresh as $f ) {
			if ( 'exact' !== $forms[ $f ] && (float) $f >= 100 && $near( (float) $f, $old ) ) {
				return true;
			}
			if ( 'about' === $forms[ $f ] && (float) $f >= 100 && $near( (float) $f, $old, true ) && $off( (float) $f, $old ) < $off( (float) $f, $known ) ) {
				return true;   // "close to eight thousand": the old figure is nearer than any this turn has read
			}
		}
		$count = (array) ( $chat[ $i ]['count'] ?? array() );
		foreach ( self::counted( $answer ) as $pair => $n ) {
			if ( isset( $count[ $pair ] ) && ! in_array( (float) $n, $known, true ) ) {
				return true;
			}
		}
		// worked out: the earlier answer's largest figure against an amount of this turn. In doubt it is one: a line too many costs
		// a sentence, a line too few hides an old figure
		if ( $old ) {
			$against = static function ( float $a, float $b ): array {
				return array( 100 * abs( $a - $b ) / $a, 100 * abs( $a - $b ) / $b, 100 * $b / $a, 100 * $a / $b );
			};
			$own     = array_values( array_filter( array_map( 'floatval', array_diff( array_keys( $forms ), $fresh ) ), static function ( $x ) { return $x >= 100; } ) );   // current figures of the answer itself
			$made    = array();
			$rates   = array();
			$both    = array();
			foreach ( array_slice( array_unique( array_merge( $own, array_map( 'floatval', $sums ) ) ), 0, 200 ) as $b ) {
				if ( $b >= 10 && $b !== $old[0] ) {
					$made  = array_merge( $made, array( abs( $old[0] - $b ), $old[0] + $b ) );
					$rates = array_merge( $rates, $against( $old[0], $b ) );
				}
			}
			foreach ( $own as $j => $a ) {
				foreach ( array_slice( $own, $j + 1 ) as $b ) {
					$both = array_merge( $both, $against( $a, $b ) );
				}
			}
			foreach ( $fresh as $f ) {
				if ( (float) $f >= 100 && ( 'exact' === $forms[ $f ] ? array() !== array_filter( $made, static function ( $v ) use ( $f ) { return abs( $v - (float) $f ) < 0.006; } ) : $near( (float) $f, $made ) ) ) {
					return true;
				}
			}
			if ( preg_match_all( '/(\d+(?:\.\d+)?)\s?(?:%|percent\b)[^.;\n]{0,30}?\b(?:lower|higher|less|more|fewer|up|down|drop|fall|fell|rise|rose|growth|increase|decrease|than|against|versus|vs|menos|m[a\x{e1}]s)\b|\b(?:up|down|fell|rose|dropped|grew|by)\s(?:by\s|about\s)?(\d+(?:\.\d+)?)\s?(?:%|percent\b)/iu', $answer, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $x ) {
					$p  = (float) ( '' !== $x[1] ? $x[1] : $x[2] );
					$is = static function ( $v ) use ( $p ) { return abs( $v - $p ) <= ( floor( $p ) === $p ? 0.5 : 0.05 ); };
					if ( ! in_array( $p, $known, true ) && array_filter( $rates, $is ) && ! array_filter( $both, $is ) ) {
						return true;
					}
				}
			}
			// a share of it: "roughly a ninth of May", "11% of May"; set against the current figures of the answer itself, or of the data when it names none
			$parts = array();
			foreach ( $own ? $own : array_slice( array_map( 'floatval', $sums ), 0, 40 ) as $b ) {
				if ( $b >= 10 && $b < $old[0] ) {
					$parts[] = 100 * $b / $old[0];
				}
			}
			foreach ( self::shares( $answer ) as $s ) {
				$is = static function ( $v ) use ( $s ) { return $v > 0 && ( $s[1] ? abs( 100 / $v - 100 / $s[0] ) <= 0.5 : abs( $v - $s[0] ) <= 0.5 ); };
				if ( ! in_array( $s[0], $known, true ) && array_filter( $parts, $is ) && ! array_filter( $both, $is ) ) {
					return true;
				}
			}
			// so much a day, a week or a month of it
			if ( preg_match_all( '/(?<![\d.,])(' . self::written()[0] . ')\s+(?:an?|per|each|every|al?|por)\s+(day|week|month|d[i\x{ed}]a|semana|mes)\b/iu', $answer, $m, PREG_SET_ORDER ) ) {
				$days = array( 'd' => array( 28, 29, 30, 31, 365 ), 'w' => array( 4, 4.345, 5, 52 ), 'm' => array( 3, 6, 12 ) );
				foreach ( $m as $x ) {
					$f   = (float) ( self::figures( $x[1] )[0] ?? 0 );
					$by  = $days[ array( 'd' => 'd', 'w' => 'w', 's' => 'w', 'm' => 'm' )[ strtolower( $x[2][0] ) ] ];
					$per = static function ( array $all ) use ( $by ): array {
						$out = array();
						foreach ( $all as $a ) {
							foreach ( $by as $d ) {
								$out[] = $a / $d;
							}
						}
						return $out;
					};
					if ( $f >= 10 && ! $near( $f, $known ) && $near( $f, $per( array_slice( $old, 0, 3 ) ) ) && ! $near( $f, $per( $known ) ) ) {
						return true;
					}
				}
			}
			// an average of its own: its largest over one of its counts
			foreach ( $fresh as $f ) {
				foreach ( 'exact' === $forms[ $f ] ? $count : array() as $n ) {
					if ( $n > 1 && abs( $old[0] / $n - (float) $f ) < 0.006 ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/** The shares a text names, in percent, and whether in words: "a ninth of" => [ 11.1, true ], "11% of" => [ 11, false ]. */
	private static function shares( string $text ): array {
		$n   = array( 'half' => 2, 'third' => 3, 'quarter' => 4, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8, 'ninth' => 9, 'tenth' => 10, 'eleventh' => 11, 'twelfth' => 12, 'twentieth' => 20 );
		$out = array();
		if ( preg_match_all( '/(?<!first |second |last )\b(?:(?:an?|one)\s+)?(' . implode( '|', array_keys( $n ) ) . ')\s+(?:of|as\s+much\s+as)\s+(?!\d)|(?<![\d.,])(\d{1,2}(?:\.\d+)?)\s?(?:%|percent)\s+of\b/iu', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$out[] = '' !== $x[1] ? array( 100 / $n[ strtolower( $x[1] ) ], true ) : array( (float) $x[2], false );
			}
		}
		return array_filter( $out, static function ( $s ) { return $s[0] > 0; } );
	}

	/** What a text counts: "38 job" => 38, for "38 jobs"; ten and more. */
	private static function counted( string $text ): array {
		list( $num, , $point, $group ) = self::written();
		$out = array();
		if ( preg_match_all( '/(?<![\d.,])(' . $num . ')\s+(\p{L}{3,})/u', self::digits( mb_strtolower( $text ) ), $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$n = (float) preg_replace( array( '/' . $group . '(?=\d{3})/u', '/' . $point . '/u' ), array( '', '.' ), $x[1] );
				if ( $n >= 10 && ! preg_match( self::NO_COUNT, $x[2] ) ) {
					$out[ $n . ' ' . preg_replace( '/s$/u', '', $x[2] ) ] = $n;
				}
			}
		}
		return $out;
	}

	/** "Thirty-eight jobs" as "38 jobs": the numbers from ten to ninety-nine written in words; "eight thousand" as "about 8000". */
	private static function digits( string $text ): string {
		$ten  = array( 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90 );
		$teen = array( 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19 );
		$one  = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9 );
		$to99 = '(?:(' . implode( '|', array_keys( $ten ) ) . ')(?:[\s-](' . implode( '|', array_keys( $one ) ) . '))?|(' . implode( '|', array_keys( $teen + $one ) ) . '|an?))';
		$x    = preg_replace_callback( '/\b' . $to99 . '(\s+and\s+a\s+half)?\s+(hundred|thousand|million)\b/iu', static function ( $m ) use ( $ten, $teen, $one ) {
			$v = '' !== $m[1] ? $ten[ strtolower( $m[1] ) ] + ( '' === $m[2] ? 0 : $one[ strtolower( $m[2] ) ] ) : ( ( $teen + $one )[ strtolower( $m[3] ) ] ?? 1 );
			return 'about ' . (int) round( ( $v + ( '' === $m[4] ? 0 : 0.5 ) ) * array( 'hundred' => 100, 'thousand' => 1000, 'million' => 1000000 )[ strtolower( $m[5] ) ] );
		}, $text );
		$text = is_string( $x ) ? $x : $text;
		$x    = preg_replace_callback( '/\b(?:(' . implode( '|', array_keys( $ten ) ) . ')(?:[\s-](' . implode( '|', array_keys( $one ) ) . '))?|(' . implode( '|', array_keys( $teen ) ) . '))\b/iu', static function ( $m ) use ( $ten, $teen, $one ) {
			return (string) ( ! empty( $m[3] ) ? $teen[ strtolower( $m[3] ) ] : $ten[ strtolower( $m[1] ) ] + ( empty( $m[2] ) ? 0 : $one[ strtolower( $m[2] ) ] ) );
		}, $text );
		return is_string( $x ) ? $x : $text;
	}
}
