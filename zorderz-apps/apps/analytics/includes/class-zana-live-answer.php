<?php
/**
 * ZANA_Live_Answer — an answer shown while it is being written.
 *
 * A chat turn runs in the background and the page asks about it every second or two (ZANA_Background). When the Ai router
 * can hand an answer over as it is written (ZDZ_Core_LLM::STREAM_ROLES), the lines finished so far are kept on the turn's
 * own row and the page draws them, with a line that says it is still being written. The finished answer, checked and
 * gated as always, then takes their place, and the row lets go of them. With a router that cannot, or a turn that runs in
 * the browser's own request, the answer arrives whole.
 *
 * WHAT SHOWS (preview()): finished lines, up to the first thing the server has to read, check or draw itself -- a request
 * for figures or records, an action, a draft, a card, a button, a data mark, a customer code that is still a code. Math
 * is plain text, access codes are cut, a link is words until it has been checked, and a library citation waits. Text the
 * outbound gate would refuse never shows: from there on the page keeps what it had.
 *
 * WHO: the person who asked, on their own turn. Never the shared device, and never an account in Privacy View, whose
 * whole reply is masked at once, not in pieces. A business can turn it off (option `zana_live_answers`, Zorderz → Chat;
 * filter of the same name).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zana-answer-check.php';

class ZANA_Live_Answer {

	const OPTION   = 'zana_live_answers';   // '1' (Core) or '0'
	const SHOW_MAX = 24000;                 // characters kept while an answer is being written

	/** From the first of these on, the text is the server's to read, check or draw before anyone sees it. */
	const STOP_RE = '/\[\/?[A-Z][A-Z0-9]*_[A-Z0-9_]*|<!--|<\/?(?i:div|button)\b|[\x{27E6}\x{27E7}]|(?i:ZDZ[\s_\-\x{2010}-\x{2015}]*DATA)/u';

	/** @var array|null the turn running in the background: { id, uid } */
	private static $job = null;
	/** @var string what the page has been given of it */
	private static $shown = '';
	/** @var bool a text the gate would refuse has been recorded for this turn */
	private static $told = false;

	/* ─────────────────────────── who ─────────────────────────── */

	public static function on( int $uid ): bool {
		$on = ! function_exists( 'get_option' ) || '0' !== (string) get_option( self::OPTION, '1' );
		if ( function_exists( 'apply_filters' ) ) {
			$on = (bool) apply_filters( self::OPTION, $on, $uid );
		}
		if ( ! $on || $uid <= 0 || ( class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid ) ) ) {
			return false;
		}
		return ! ( class_exists( 'ZANA_Pseudonym_Route' ) && ZANA_Pseudonym_Route::is_on( $uid ) )
			&& ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	/* ─────────────────────────── the turn ─────────────────────────── */

	/** The background runner starts a turn: from here to end() its answer may be shown as it is written. */
	public static function begin( int $job_id, int $uid ): void {
		self::$job   = $job_id > 0 && $uid > 0 ? array( 'id' => $job_id, 'uid' => $uid ) : null;
		self::$shown = '';
		self::$told  = false;
	}

	/** The turn is over: the row keeps the finished answer only. */
	public static function end(): void {
		global $wpdb;
		if ( null !== self::$job && '' !== self::$shown ) {
			$wpdb->update( ZANA_DB::jobs_table(), array( 'partial_text' => null ), array( 'id' => self::$job['id'] ), array( '%s' ), array( '%d' ) );
		}
		self::begin( 0, 0 );
	}

	/**
	 * What reads this turn's answer as it is written (ZANA_LLM_Client::$on_text), or null when it is to arrive whole.
	 *
	 * @param array $ctx privacy_view (bool), data (the turn's data context: the figures the gate knows)
	 */
	public static function reader( int $uid, array $ctx = array() ): ?callable {
		if ( null === self::$job || $uid !== self::$job['uid'] || ! empty( $ctx['privacy_view'] ) || ! self::on( $uid ) ) {
			return null;
		}
		return function ( string $text ) use ( $ctx ): ?bool {
			return self::take( $text, (array) ( $ctx['data'] ?? array() ) );
		};
	}

	/** One look at the answer so far. false: the turn was ended or removed, so the reading stops. */
	private static function take( string $text, array $data ): ?bool {
		if ( null === self::$job ) {
			return null;
		}
		$set  = array( 'updated_at' => current_time( 'mysql' ) );
		$show = self::preview( $text );
		$said = '' !== $show && class_exists( 'ZANA_Copy_Age' ) ? ZANA_Copy_Age::finish( $show, ZANA_Copy_Age::data_text( $data ) ) : $show;   // figures from an old copy: the line under the finished answer stands under this too
		if ( '' !== $show && $said !== self::$shown && self::may_show( $show, $data ) ) {
			$set['partial_text'] = $said;
		}
		global $wpdb;
		$n = $wpdb->update( ZANA_DB::jobs_table(), $set, array( 'id' => self::$job['id'], 'user_id' => self::$job['uid'], 'status' => 'running' ), array_fill( 0, count( $set ), '%s' ), array( '%d', '%d', '%s' ) );
		if ( false === $n ) {
			self::$job = null;   // the row cannot take it: the answer goes on, and arrives whole
			return null;
		}
		if ( $n > 0 ) {
			self::$shown = (string) ( $set['partial_text'] ?? self::$shown );
			return null;
		}
		$status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . ZANA_DB::jobs_table() . ' WHERE id = %d', self::$job['id'] ) );   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is this app's own; the id is prepared
		return 'running' === (string) $status || '' !== (string) ( $wpdb->last_error ?? '' ) ? null : false;
	}

	/** What the page may draw of a turn that is still running, from the turn's row (already the asker's own); '' for none. */
	public static function partial( array $row, int $uid ): string {
		return 'running' === (string) ( $row['status'] ?? '' ) && self::on( $uid ) ? (string) ( $row['partial_text'] ?? '' ) : '';
	}

	/* ─────────────────────────── the text ─────────────────────────── */

	/** The part of an unfinished answer that may be shown (see the top of this file); '' when there is none yet. Pure. */
	public static function preview( string $text ): string {
		$t = str_replace( "\r", '', $text );
		if ( 1 !== preg_match( '//u', $t ) ) {
			return '';
		}
		$t = (string) preg_replace( '/\s?\[VAULT-\d+\]/', '', $t );
		if ( preg_match( self::STOP_RE, $t, $m, PREG_OFFSET_CAPTURE ) ) {
			$t = substr( $t, 0, (int) $m[0][1] );
		}
		foreach ( array( array( '\\[', '\\]' ), array( '\\(', '\\)' ) ) as $pair ) {
			$at = strrpos( $t, $pair[0] );
			if ( false !== $at && false === strpos( $t, $pair[1], $at ) ) {
				$t = substr( $t, 0, $at );   // math that is still being written
			}
		}
		if ( 1 === substr_count( $t, '$$' ) % 2 ) {
			$t = substr( $t, 0, (int) strrpos( $t, '$$' ) );
		}
		$t = class_exists( 'ZANA_Plain_Math' ) ? ZANA_Plain_Math::apply( $t ) : $t;
		$t = (string) preg_replace( '/!?\[([^\]\n]{0,300})\]\([^)\n]*\)/u', '$1', $t );
		$t = (string) preg_replace( '~(?:https?://)?[\w.\-]+/vault/[^\s<>()\[\]"\']+~iu', '', $t );
		$t = class_exists( 'ZANA_Sealed' ) ? (string) ZANA_Sealed::cut( $t ) : $t;
		$t = class_exists( 'ZANA_Markers' ) ? ZANA_Markers::strip( $t ) : trim( $t );
		return mb_strlen( $t ) > self::SHOW_MAX ? mb_substr( $t, 0, self::SHOW_MAX ) : $t;
	}

	/**
	 * May this leave now? The outbound gate's own judgement (assess()), with the figures the turn has read so far; without
	 * the gate, nothing leaves early. The first text it would refuse goes through gate() once, so it is on record.
	 */
	private static function may_show( string $text, array $data ): bool {
		if ( ! class_exists( 'ZDZ_Answer_Authority' ) ) {
			return false;
		}
		$context = ZANA_Answer_Check::context( $text, $data );
		if ( ZDZ_Answer_Authority::REFUSE !== ZDZ_Answer_Authority::assess( $text, $context )['verdict'] ) {
			return true;
		}
		if ( ! self::$told ) {
			self::$told = true;
			ZDZ_Answer_Authority::gate( array( 'channel' => 'stream', 'text' => $text, 'context' => $context ) );
		}
		return false;
	}
}
