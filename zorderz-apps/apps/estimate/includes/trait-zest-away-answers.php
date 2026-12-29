<?php
/**
 * ZEST_Away_Answers - the switch and its practice, and the question "does the billing system answer?".
 *
 * An answer is one of the billing system's own: a plain "no" is one too. Silence is no connection, a time limit reached, an
 * error of its server, "too many requests", a page in place of an answer, and a sign-in that is refused. The question is the
 * smallest read there is, with a short wait. After one silence nothing waits again for a minute: every screen goes on at
 * once, and the next save after that minute asks again.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Away_Answers {

	/** Tests: gives the ZEST_Desk_Billing to ask (null: none is connected). */
	public static $books = null;

	/** This request's answer, once asked. */
	private static $answered = null;

	/* ------------------------------------------------------------------ the switch */

	public static function on(): bool {
		return 'on' === get_option( self::MODE, 'off' );
	}

	/**
	 * Turn it on or off: '' when that is done, else why not. On needs the desk, and, where a billing system is connected, the
	 * desk's line to it: without the line nothing that was taken over would ever get there. Off strands nothing: what waits
	 * is still followed, and still goes.
	 */
	public static function set( bool $on ): string {
		if ( $on && class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() ) {
			return __( 'This is a copy of your site. The live one does this work.', 'zorderz' );
		}
		if ( $on && ! self::ready() ) {
			return __( 'Set up the Document desk first: its storage must answer.', 'zorderz' );
		}
		if ( $on && self::connected() && ! ZEST_Desk_Catchup::on() ) {
			return __( 'Turn on sending to the billing system first. Otherwise nothing made here would get there.', 'zorderz' );
		}
		update_option( self::MODE, $on ? 'on' : 'off', true );
		self::flush();
		if ( self::in_state( self::UNDONE, 1 ) ) {
			self::soon();   // Off strands nothing, not even a save whose request is ending this moment
		}
		self::sync_schedule();
		return '';
	}

	/** Can the desk take anything over: is it on, with its storage set up, on the business's own site? */
	private static function ready(): bool {
		return class_exists( 'ZEST_Desk' ) && ZEST_Desk::on() && ZEST_Docs_Gate::configured() && ! ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() );
	}

	/** The same for what was taken over already: it goes on while the desk is switched off for the team, as everything that waits there does. */
	private static function goes_on(): bool {
		return class_exists( 'ZEST_Desk' ) && ( ZEST_Desk::on() || ( ZEST_Desk::links_live() && ZEST_Desk::ready() ) ) && ! ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() );
	}

	/** Is there anything to look after: is it on, or is something unfinished from when it was? */
	private static function minds(): bool {
		return self::on() || (bool) get_option( self::OPEN );
	}

	/** Is a billing system connected that takes the desk's documents? */
	public static function connected(): bool {
		return class_exists( 'ZEST_Desk' ) && ZEST_Desk::billing_connected();
	}

	/**
	 * Everything the desk's Admin shows of it: { on, practice (until when, '' for none), lines: [ { tone: ok | warn | bad, text } ] }.
	 * $stats: what the desk's storage just answered to stats, or null.
	 */
	public static function admin( int $uid, ?array $stats ): array {
		$until = self::practises( $uid );
		return array(
			'on'       => self::on(),
			'practice' => $until > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $until ) : '',
			'lines'    => self::health( $stats ),
		);
	}

	/** rules.yml estimates.away: on or off. It takes effect once the desk is set up. As ZEST_Rights::from_pack() answers. */
	public static function from_pack( string $key, $value ): array {
		$value = is_bool( $value ) ? ( $value ? 'on' : 'off' ) : $value;   // YAML reads a bare on and off as true and false
		$ok    = in_array( $value, array( 'on', 'off' ), true );
		return array(
			'writes'     => $ok ? array( self::MODE => $value ) : array(),
			'refused'    => $ok ? array() : array( array( 'path' => 'estimates.' . $key, 'why' => __( 'on or off', 'zorderz' ) ) ),
			'unconsumed' => array(),
		);
	}

	/* ------------------------------------------------------------------ practice */

	private static function practice_key( int $uid ): string {
		return 'zest_away_practice_' . $uid;
	}

	/** Half an hour in which the billing system seems not to answer, for this administrator and for test customers only. */
	public static function practise( int $uid, bool $start ): void {
		if ( $uid <= 0 || ! ZEST_Desk::is_admin( $uid ) ) {
			return;
		}
		if ( $start ) {
			set_transient( self::practice_key( $uid ), time() + self::PRACTICE_S, self::PRACTICE_S );
		} else {
			delete_transient( self::practice_key( $uid ) );
		}
		self::$answered = null;
	}

	/** Until when (unix time) this person practises, 0 when they do not. */
	public static function practises( int $uid ): int {
		$until = $uid > 0 ? (int) get_transient( self::practice_key( $uid ) ) : 0;
		return $until > time() && ZEST_Desk::is_admin( $uid ) ? $until : 0;
	}

	/** Is this one of the business's test customers? */
	private static function is_test( string $name, string $org = '' ): bool {
		return class_exists( 'ZEST_Terms_Note' ) && ZEST_Terms_Note::is_test( $name, $org );
	}

	/* ------------------------------------------------------------------ does this apply? */

	/**
	 * May the desk take over for this person and this customer? The switch and the right to use the desk (0: a job of the
	 * site's own); or this administrator's practice and a test customer. With a billing system connected the desk's line to it
	 * must be on, or what is taken over would stay here.
	 */
	public static function active( int $uid, string $name = '', string $org = '' ): bool {
		$practice = ! self::on() && self::practises( $uid ) > 0 && self::is_test( $name, $org );
		if ( ( ! self::on() && ! $practice ) || ! self::ready() || ( $uid > 0 && ! ZEST_Desk::may_use( $uid ) ) ) {
			return false;
		}
		return $practice || ! self::connected() || ZEST_Desk_Catchup::on();
	}

	/** The billing system's side to put a question to, or null. */
	public static function side(): ?ZEST_Desk_Billing {
		return null !== self::$books ? call_user_func( self::$books ) : ( class_exists( 'ZEST_Desk_Catchup' ) ? ZEST_Desk_Catchup::provider() : null );
	}

	/**
	 * Does the billing system answer? Asked once in a request, and not at all for a minute after a silence; never for somebody
	 * who practises, for whom it does not.
	 */
	public static function answers( int $uid = 0 ): bool {
		if ( ! self::on() && self::practises( $uid ) > 0 ) {
			return false;
		}
		if ( false !== get_transient( self::DOWN ) ) {
			return false;
		}
		if ( null === self::$answered ) {
			$side = self::side();
			$ok   = false;
			if ( null !== $side ) {
				try {
					$ok = 'reconnect' !== (string) ( $side->sign_in()['state'] ?? '' ) && $side->ping( self::PING_S );   // a sign-in only a person can heal is no answer
				} catch ( \Throwable $e ) {
					$ok = false;
				}
			}
			self::$answered = $ok;
			$ok ? self::heard() : self::silent();
		}
		return self::$answered;
	}

	/** The billing system did not answer: nothing asks it again for a minute. */
	public static function silent(): void {
		self::$answered = false;
		set_transient( self::DOWN, time(), self::DOWN_S );
		if ( ! get_option( self::SINCE ) ) {
			update_option( self::SINCE, time(), false );
			self::log( 'the billing system does not answer; new work is kept on the desk.' );
		}
	}

	/** It answers again. */
	public static function heard(): void {
		self::$answered = true;
		if ( get_option( self::SINCE ) ) {
			delete_option( self::SINCE );
			delete_transient( self::DOWN );
			self::log( 'the billing system answers again.' );
		}
	}

	/** Has it not answered for a while, as far as is known? */
	public static function was_silent(): bool {
		return (bool) get_option( self::SINCE );
	}

	/** Is it known already that it does not answer (asks nothing)? For what a screen would else wait for. */
	public static function is_silent( int $uid = 0 ): bool {
		return ( self::on() && false !== get_transient( self::DOWN ) ) || ( ! self::on() && self::practises( $uid ) > 0 );
	}

	/** Seconds any request may take while this is on. */
	public static function wait(): int {
		return self::ASK_S;
	}
}
