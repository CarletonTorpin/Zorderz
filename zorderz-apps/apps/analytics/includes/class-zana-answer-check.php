<?php
/**
 * ZANA_Answer_Check -- what an answer of the chat was written from, for the outbound gate.
 *
 * The gate (ZDZ_Answer_Authority) lets a figure pass when it stands in what the answer was written from, or follows from
 * it. Only the chat knows what that was, so it is collected here while a turn runs: the turn's data and documents, the
 * records and charts read on the way, the business's facts and price book, what the person typed, and the turns before.
 * context() is what every gate call of the chat hands over: the finished answer (ZANA_Chat), the lines shown while it is
 * being written (ZANA_Live_Answer), a reply to one email (ZANA_Mail_Reply_Route), and a research report.
 *
 * WHAT IS NOT CHECKED: what an app answered inside the text and the server's own cards (they are the apps' words); the
 * figures of a letter, a web answer, or an estimate being made, on a turn that read no records of the business (they are
 * the person's, the page's, or the price book's). WHAT IS ONLY MARKED: any other figure on such a turn. An answer is
 * withheld for its figures only on a turn that did read the records.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Answer_Check {

	/** @var array this turn: { message, before: string[], read: string[], plain: float[], known: string[], records, writing, web, asked: string[] } */
	private static $turn = null;

	/**
	 * A turn starts.
	 *
	 * @param string $message what the person typed, as the model reads it
	 * @param array  $history the earlier turns: { role, content }
	 * @param array  $kind    { uid, writing: the person asked for a letter, web: the web was asked }
	 */
	public static function begin( string $message, array $history = array(), array $kind = array() ): void {
		$before = array();
		$last   = '';
		foreach ( array_reverse( $history ) as $h ) {   // the newest first: they are the most telling
			$c = is_array( $h ) && is_string( $h['content'] ?? null ) ? $h['content'] : '';
			if ( '' !== $c ) {
				$before[] = 'user' !== ( $h['role'] ?? '' ) && class_exists( 'ZDZ_Answer_Authority' ) ? ZDZ_Answer_Authority::without_noted( $c ) : $c;
				$last     = '' === $last && 'user' === ( $h['role'] ?? '' ) ? $c : $last;
			}
		}
		$yes = (bool) preg_match( '/^\W*(?:yes|yep|yeah|ok|okay|sure|please do|do it|go ahead|go for it|confirm(?:ed)?|sounds good|perfect)\b.{0,40}$/isu', trim( $message ) );
		if ( class_exists( 'ZANA_Actions' ) ) {
			ZANA_Actions::reset();
		}
		if ( class_exists( 'ZANA_Second_Look' ) ) {
			ZANA_Second_Look::reset();
		}
		self::$turn = array(
			'message' => $message,
			'before'  => $before,
			'read'    => array(),
			'plain'   => array(),
			'known'   => self::on_file( (int) ( $kind['uid'] ?? 0 ) ),
			'file'    => false,
			'records' => false,
			'writing' => ! empty( $kind['writing'] ),
			'web'     => ! empty( $kind['web'] ),
			'asked'   => class_exists( 'ZDZ_Answer_Authority' ) ? ZDZ_Answer_Authority::asked_outcomes( $yes && '' !== $last ? $last : $message ) : array(),
		);
	}

	/** Something the model is about to read, or has read; $records: it came from the business's own records. */
	public static function read( string $text, bool $records = true ): void {
		if ( null !== self::$turn && '' !== trim( $text ) ) {
			self::$turn['read'][]  = $text;
			self::$turn['records'] = self::$turn['records'] || $records;
		}
	}

	/**
	 * The words of the files the person added. A figure out of them is the file's, not the records'; and one that is worked out
	 * from them, in a sentence that shows it, is shown with a note (ZDZ_Figure_Check::about()). Any other figure is looked up as
	 * without a file.
	 *
	 * @param float[] $numbers The numbers in them: a table writes its amounts without a sign (ZANA_Attach::figures()).
	 */
	public static function file( string $words, array $numbers ): void {
		if ( null !== self::$turn && '' !== trim( $words ) ) {
			self::read( $words, false );
			self::$turn['file']  = true;
			self::$turn['plain'] = array_merge( self::$turn['plain'], $numbers );
		}
	}

	/** The turn is over: nothing of it is evidence for anything after it. */
	public static function end(): void {
		self::$turn = null;
		if ( class_exists( 'ZANA_Actions' ) ) {
			ZANA_Actions::reset();
		}
	}

	/** The business's facts and its price book, as this person's instructions hold them. */
	private static function on_file( int $uid ): array {
		$out = array();
		try {
			if ( class_exists( 'ZANA_Company_Facts' ) ) {
				$out[] = (string) ZANA_Company_Facts::block( class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::tier_of( $uid ) : 'viewer' );
			}
			if ( class_exists( 'ZANA_Prompt_Builder' ) ) {
				$out[] = (string) ZANA_Prompt_Builder::price_book_block( $uid );
			}
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Answer_Check: the facts or the price book could not be read (' . get_class( $e ) . ').' );
		}
		return array_values( array_filter( $out, 'strlen' ) );
	}

	/**
	 * The gate's context for a text of this turn.
	 *
	 * @param string $text the answer as it is about to be shown
	 * @param array  $data the turn's data (filter `zdz_analytics_data_context`): text, verified_figures,
	 *                     allowed_fallback_claims, sor_outcomes, records (true: the text holds the business's own records)
	 */
	public static function context( string $text, array $data = array() ): array {
		$turn     = self::$turn ?? array( 'message' => '', 'before' => array(), 'read' => array(), 'plain' => array(), 'known' => array(), 'file' => false, 'records' => false, 'writing' => false, 'web' => false, 'asked' => array() );
		$verified = (array) ( $data['verified_figures'] ?? array() );
		foreach ( array( 'ZANA_Charts_Tool', 'ZANA_Records' ) as $tool ) {
			if ( class_exists( $tool ) ) {
				$verified = array_merge( $verified, (array) call_user_func( array( $tool, 'verified_figures' ) ) );
			}
		}
		$records = $turn['records'] || ! empty( $data['records'] ) || $verified;
		$said    = class_exists( 'ZANA_Actions' ) ? ZANA_Actions::said() : array();
		$making  = class_exists( 'ZANA_Actions' ) && array_filter( ZANA_Actions::asked_for(), static function ( $v ) { return 0 === strpos( $v, 'estimate.' ); } );
		return array(
			'verified_figures'        => array_values( array_unique( $verified, SORT_REGULAR ) ),
			'allowed_fallback_claims' => (array) ( $data['allowed_fallback_claims'] ?? array() ),
			'sor_outcomes'            => (array) ( $data['sor_outcomes'] ?? array() ),
			'side_effect'             => false,
			'evidence'                => array_merge( array( (string) ( $data['text'] ?? '' ) ), $turn['read'], $said, array( $turn['message'] ), $turn['known'], $turn['before'] ),
			'plain_figures'           => $turn['plain'],
			'own_words'               => $turn['message'],
			'records'                 => (bool) $records,
			'beside_file'             => $turn['file'],
			'figures'                 => $making || ( ! $records && ( $turn['writing'] || $turn['web'] ) ) ? 'skip' : 'look',
			'server_text'             => $said,
			'drafts'                  => self::drafts( $text ),
			'claims'                  => 'own',
			'asked'                   => $turn['asked'],
			'totals'                  => true,
			'pending'                 => (bool) preg_match( '/' . ZANA_Markers::CONFIRM_RE . '/', $text ),
		);
	}

	/** The drafts in a text, whole: an email's, and a message's to somebody on the team or to a channel. The person sends them in their own name. */
	public static function drafts( string $text ): array {
		return preg_match_all( '/\[(ZDZ_EMAIL_DRAFT|ZANA_DM_DRAFT|ZANA_POST_DRAFT)(?::[^\]\n]*)?\][\s\S]*?\[\/\1\]/', $text, $m ) ? $m[0] : array();
	}
}
