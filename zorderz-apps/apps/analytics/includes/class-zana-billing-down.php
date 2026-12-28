<?php
/**
 * ZANA_Billing_Down — could the billing system be read just now? Asked before the chat answers from an old copy of it.
 *
 * The billing system is always asked first. When a read of it fails, that is remembered for a few minutes (MARK_S; for
 * MARK_LONG_S when the hourly read failed too), so that a person waits for it once and not on every question. The first
 * good answer from it, whoever asked, ends that. A sign-in it refused is never remembered past the turn: it answers at
 * once, so asking again costs nothing, and the first question after somebody connects it again is read live.
 *
 * A FAILED READ is no answer, a refused sign-in, an answer of "not now" (429, 5xx), or an answer that is not what was
 * asked for (no list in it: a maintenance page sent as if all were well). A refusal of the request itself (400, 403, 404: a
 * sign-in that was taken back, say) gave no figures either: it is one too, but like a refused sign-in it is asked again at
 * the next question.
 *
 * NOT CONNECTED AT ALL (gone()) is something else: there is nothing to wait for. A staging copy asks no provider and is
 * neither.
 *
 * The mark is the platform's breaker (Zdz_Service_Breaker) under a name of this app's own: it holds back the chat's reads
 * and nobody else's.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Billing_Down {

	const SERVICE = 'chat_billing';

	/** Seconds the chat does without asking again after a failed read, and when the hourly read failed too. */
	const MARK_S      = 180;
	const MARK_LONG_S = 900;

	/** Seconds the one small read of now() waits. */
	const LOOK_S = 8;

	/** What this turn met: '' nothing yet | 'auth' a refused sign-in | 'refused' a refused request | 'down' any other failed read. */
	private static $met = '';

	/** Did this turn hear that there is no connection? */
	private static $gone = false;

	/** Did this turn read the billing system? */
	private static $read = false;

	/** Another turn begins in this process: what it meets is still to come. */
	public static function new_turn(): void {
		self::$met  = '';
		self::$gone = false;
		self::$read = false;
	}

	/** Did a read fail a few minutes ago, with no good answer since? */
	public static function marked(): bool {
		return class_exists( 'Zdz_Service_Breaker' ) && Zdz_Service_Breaker::is_open( self::SERVICE );
	}

	/** Do without asking? After a failed read, by this turn or a few minutes ago. */
	public static function skip(): bool {
		return '' !== self::$met || self::marked();
	}

	/** Was it the sign-in that this turn was refused? */
	public static function refused_sign_in(): bool {
		return 'auth' === self::$met;
	}

	/** Is no billing system connected (any more)? Never on a staging copy, and not when a read has just failed: then there is one. */
	public static function gone(): bool {
		return ! ZANA_Ledger::staging() && ! self::skip() && ( self::$gone || ! ZANA_Ledger::fb_client() );
	}

	/** The billing system answered. */
	public static function ok(): void {
		self::$met  = '';
		self::$gone = false;
		self::$read = true;
		if ( self::marked() ) {
			Zdz_Service_Breaker::record_success( self::SERVICE );
		}
	}

	/**
	 * A read failed. Was that the billing system being down? Then it is remembered. $hourly: the hourly read failed too.
	 */
	public static function failed( \Throwable $e, bool $hourly = false ): bool {
		$why = self::why( $e );
		if ( 'gone' === $why ) {
			self::$gone = true;
			return false;
		}
		self::met( $why, $hourly );
		return true;
	}

	/** Remember a failed read that another app met for this turn (the counting app's), or one of this app's own. */
	public static function met( string $why = 'down', bool $hourly = false ): void {
		self::$met = in_array( $why, array( 'auth', 'refused' ), true ) ? $why : 'down';
		if ( 'down' === self::$met && class_exists( 'Zdz_Service_Breaker' ) ) {
			Zdz_Service_Breaker::pause( self::SERVICE, $hourly ? self::MARK_LONG_S : self::MARK_S, 'the chat could not read the billing system' );
		}
	}

	/** What a failed call says: 'down' | 'auth' | 'refused' | 'gone' (there is no connection). Pure. */
	public static function why( \Throwable $e ): string {
		$m = $e->getMessage();
		if ( false !== stripos( $m, 'not connected' ) ) {
			return 'gone';
		}
		if ( preg_match( '/\bHTTP (\d{3})\b/', $m, $c ) ) {
			$code = (int) $c[1];
			return 401 === $code ? 'auth' : ( $code >= 400 && $code < 500 && ! in_array( $code, array( 408, 425, 429 ), true ) ? 'refused' : 'down' );
		}
		return 'down';
	}

	/**
	 * Is the billing system down now? What this turn knows, else the mark, else one small read of it. For figures that are
	 * read from the copy whatever the day, before an old copy is used for them. $client: the ledger's.
	 */
	public static function now( bool $hourly = false ): bool {
		if ( self::skip() ) {
			return true;
		}
		if ( self::$read || ZANA_Ledger::staging() ) {
			return false;
		}
		$fb = ZANA_Ledger::fb_client();
		if ( ! $fb ) {
			return false;
		}
		try {
			$today = ZANA_Ledger_Periods::today();
			$res   = $fb->list_page( 'invoices', array( 'date_min' => $today, 'date_max' => $today ), 1, self::LOOK_S );
			if ( ! is_array( $res['items'] ?? null ) ) {
				throw new RuntimeException( 'no list' );
			}
			self::ok();
			return false;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the billing system could not be read (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only, for whoever looks into it
			return self::failed( $e, $hourly );
		}
	}
}
