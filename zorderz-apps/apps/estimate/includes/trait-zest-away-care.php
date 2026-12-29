<?php
/**
 * ZEST_Away_Care - who learns that something needs a person, and when.
 *
 * Nobody has to look after what waits: it is finished by itself. A person is needed when it cannot be: sending is off or has
 * stopped, the billing system wants signing in again, the desk's storage is silent, the billing system would not take
 * something. watch() looks at every run of the desk's line, look_after() once an hour at whether there are runs at all; the
 * desk's administrators get a notice, once a day while it lasts, and only what reached somebody counts as said. health()
 * says the same on the desk's Admin.
 *
 * No notice, note or line here holds a customer's name or address.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Away_Care {

	/** Tests: a clock in place of time(). */
	public static $clock = null;

	private static function time(): int {
		return null !== self::$clock ? (int) call_user_func( self::$clock ) : time();
	}

	private static function at( int $t ): string {
		return (string) wp_date( 'M j, g:i A', $t );
	}

	/* ------------------------------------------------------------------ telling */

	public static function alert_type( $router ): void {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::BELL, array(
				'label'            => __( 'Document desk: sending needs a person', 'zorderz' ),
				'description'      => __( 'Estimates, invoices or payments do not get to the billing system by themselves. Goes to the desk\'s administrators.', 'zorderz' ),
				'default_channels' => array( 'in_app', 'push' ),
				'source_plugin'    => 'estimate-creator',
				'category'         => 'system',
			) );
		}
	}

	/** A notice to the desk's administrators. Did it reach anybody? */
	private static function bell( string $title, string $message ): bool {
		if ( ! class_exists( 'ZDZ_Alert_Router' ) || ! function_exists( 'get_users' ) ) {
			return true;   // nothing here to ring with
		}
		$rang = false;
		$ids  = array_merge(
			(array) get_users( array( 'role__in' => array( 'administrator', 'zdz_owner', 'zdz_admin' ), 'fields' => 'ID', 'number' => 100 ) ),
			(array) get_users( array( 'capability' => 'manage_options', 'fields' => 'ID', 'number' => 100 ) )
		);
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( ! ZEST_Desk::may_use( $id ) || ! ZEST_Desk::is_admin( $id ) ) {
				continue;
			}
			try {
				$rang = (bool) ZDZ_Alert_Router::send( self::BELL, $id, $title, $message, array( 'plugin' => 'estimate-creator', 'sender_id' => 0, 'url' => '' ) ) || $rang;
			} catch ( \Throwable $e ) {
				self::log( 'a notice to an administrator failed (' . get_class( $e ) . ').' );
			}
		}
		return $rang;
	}

	/** One thing an administrator decides: a note on the desk's Admin, and a notice. $number: the estimate's, as people read it. */
	public static function tell( string $code, string $number, string $billing_id, string $title, string $message ): void {
		ZEST_Desk_Catchup::away_note( $code, $number, $billing_id, $message );
		self::bell( $title, $message );
	}

	/* ------------------------------------------------------------------ looking */

	private static function care(): array {
		$k = get_option( self::CARE, array() );
		return is_array( $k ) ? $k : array();
	}

	/** Say it, unless it was said within the last day. */
	private static function say( array &$k, string $what, string $title, string $message ): void {
		if ( self::time() - (int) ( $k['told'][ $what ] ?? 0 ) >= self::AGAIN_S && self::bell( $title, $message ) ) {
			$k['told'][ $what ] = self::time();
		}
	}

	/** { waiting, check, since } of the storage's counts. */
	private static function counts( array $stats ): array {
		$of = static function ( string $s ) use ( $stats ): int { return (int) ( $stats['docs'][ $s ] ?? 0 ) + (int) ( $stats['pays'][ $s ] ?? 0 ); };
		return array( 'waiting' => $of( 'waiting' ) + $of( 'sending' ), 'check' => $of( 'check' ), 'since' => (int) strtotime( (string) ( $stats['oldest_waiting_at'] ?? '' ) ) );
	}

	/** After a run of the line: what it says ($out as ZEST_Desk_Catchup::run_once() gives it) may need a person. */
	public static function watch( array $out ): void {
		if ( ! self::on() || ! self::connected() ) {
			return;
		}
		$k   = self::care();
		$was = $k;
		$now = self::time();
		$why = (string) ( $out['why'] ?? '' );
		$n   = (int) ( $out['check'] ?? 0 ) + (int) ( $out['stuck'] ?? 0 );
		if ( ! empty( $out['paused'] ) ) {
			self::bell( __( 'Sending to the billing system turned itself off', 'zorderz' ), __( 'The billing system refused what it was sent, three runs in a row. Estimates and payments wait here. Open the Document desk, then Admin.', 'zorderz' ) );
		} elseif ( $n > 0 ) {
			self::bell( __( 'The Document desk needs you', 'zorderz' ), sprintf(
				/* translators: %d: how many estimates, invoices and payments */
				_n( '%d estimate, invoice or payment did not get to the billing system by itself. Open the Document desk, then Admin: it says why, and what to press.', '%d estimates, invoices or payments did not get to the billing system by themselves. Open the Document desk, then Admin: it says why, and what to press.', $n, 'zorderz' ), $n
			) );
		}
		// Documents without a customer's email wait for one for ever: said when there are more of them than were last spoken of.
		$none = (int) ( $out['no_email'] ?? 0 );
		$said = (int) ( $k['mail']['n'] ?? 0 );
		if ( $none > $said && $now - (int) ( $k['mail']['at'] ?? 0 ) >= self::AGAIN_S ) {
			/* translators: %d: how many documents */
			if ( self::bell( __( 'Waiting for a customer\'s email', 'zorderz' ), sprintf( _n( '%d document has no customer email, so it cannot go to the billing system. Open the Document desk and add it.', '%d documents have no customer email, so they cannot go to the billing system. Open the Document desk and add it.', $none, 'zorderz' ), $none ) ) ) {
				$k['mail'] = array( 'n' => $none, 'at' => $now );
			}
		} elseif ( $none < $said && '' === $why ) {
			$k['mail']['n'] = $none;
		}
		$idle = 'budget' === $why && 0 === (int) ( $out['done'] ?? 0 ) + (int) ( $out['back'] ?? 0 ) + (int) ( $out['check'] ?? 0 );
		$held = $idle || 0 === strpos( $why, 'sign_in_' ) || in_array( $why, array( 'billing_down', 'no_billing', 'store_unreachable', 'not_configured', 'no_record', 'no_people', 'missing_body', 'unseal_failed', 'error' ), true );
		if ( ! $held ) {
			if ( ! in_array( $why, array( 'budget', 'busy' ), true ) ) {   // a run stopped by its time, or that found another at work, says nothing either way
				unset( $k['held'] );
				foreach ( array( 'store', 'signin', 'down', 'stopped' ) as $w ) {
					unset( $k['told'][ $w ] );
				}
			}
		} elseif ( empty( $k['held'] ) ) {
			$k['held'] = $now;
		} elseif ( $now - (int) $k['held'] >= self::STUCK_S ) {
			self::say_held( $k, $why );
		}
		if ( $k !== $was ) {
			update_option( self::CARE, $k, false );
		}
	}

	/** Sending has not got on for hours: why, in words. */
	private static function say_held( array &$k, string $why ): void {
		$at = self::at( (int) $k['held'] );
		if ( in_array( $why, array( 'store_unreachable', 'not_configured' ), true ) ) {
			/* translators: %s: a day and time */
			self::say( $k, 'store', __( 'The Document desk\'s storage does not answer', 'zorderz' ), sprintf( __( 'It has not since %s. What was made on the desk is in it. Look at its connection under Zorderz, Document desk.', 'zorderz' ), $at ) );
			return;
		}
		if ( null === self::waiting_since() ) {
			return;   // nothing waits, or it cannot be told now
		}
		if ( 0 === strpos( $why, 'sign_in_' ) ) {
			/* translators: %s: a day and time */
			self::say( $k, 'signin', __( 'The billing system must be connected again', 'zorderz' ), sprintf( __( 'Estimates or payments have waited since %s. Connect it again under Zorderz → Credentials, and they go in by themselves.', 'zorderz' ), $at ) );
		} elseif ( in_array( $why, array( 'billing_down', 'no_billing' ), true ) ) {
			/* translators: %s: a day and time */
			self::say( $k, 'down', __( 'Still waiting for the billing system', 'zorderz' ), sprintf( __( 'It has not answered since %s. Estimates or payments wait here, and go in by themselves when it does. Nothing is lost.', 'zorderz' ), $at ) );
		} else {
			/* translators: %s: a day and time */
			self::say( $k, 'stopped', __( 'Sending to the billing system has stopped', 'zorderz' ), sprintf( __( 'Estimates or payments have waited since %s. Nothing is lost. Open the Document desk, then Admin: its last run says why.', 'zorderz' ), $at ) );
		}
	}

	/** Since when something waits for the line: a unix time, null when nothing does or the storage does not say. */
	private static function waiting_since(): ?int {
		$s = ZEST_Docs_Gate::call( 'stats', array(), 6 );
		$n = ! empty( $s['ok'] ) && is_array( $s['result'] ) ? self::counts( $s['result'] ) : null;
		return null !== $n && $n['waiting'] > 0 ? $n['since'] : null;
	}

	/** Once an hour: does the line run at all, does something still wait for a person, is there an estimate the desk will not take? */
	public static function look_after(): void {
		$k   = self::care();
		$now = self::time();
		if ( $now - (int) ( $k['at'] ?? 0 ) < self::CARE_S || ! self::minds() || ! self::goes_on() ) {
			return;
		}
		$k['at'] = $now;
		$s       = ZEST_Docs_Gate::call( 'stats', array(), 6 );
		if ( ! empty( $s['ok'] ) && is_array( $s['result'] ) ) {
			$left = self::unfinished( self::STUCK_S );
			if ( $left > 0 ) {
				self::say( $k, 'unmade', __( 'An estimate the Document desk does not take', 'zorderz' ), self::left_words( $left ) );
			}
			if ( self::connected() ) {
				self::look_at_line( $k, self::counts( $s['result'] ), $now );
			}
		}
		update_option( self::CARE, $k, false );
	}

	/** $n: what waits for the line, by the storage's counts. */
	private static function look_at_line( array &$k, array $n, int $now ): void {
		$last = (int) strtotime( (string) ( ZEST_Desk_Catchup::last()['at'] ?? '' ) );
		if ( $n['waiting'] > 0 && $n['since'] > 0 && $now - $n['since'] > self::STUCK_S ) {
			/* translators: %d: how many estimates, invoices and payments */
			$words = sprintf( _n( '%d estimate, invoice or payment waits.', '%d estimates, invoices or payments wait.', $n['waiting'], 'zorderz' ), $n['waiting'] ) . ' ';
			if ( ! ZEST_Desk_Catchup::on() ) {
				self::say( $k, 'off', __( 'Sending to the billing system is off', 'zorderz' ), $words . __( 'Open the Document desk, then Admin, and turn sending on.', 'zorderz' ) );
			} elseif ( $now - $last > self::STUCK_S ) {
				self::say( $k, 'still', __( 'Sending to the billing system does not run', 'zorderz' ), $words . __( 'It has not run for hours. Nothing is lost. The site\'s background jobs (WP-Cron) may have stopped.', 'zorderz' ) );
			}
		}
		$k['check'] = $n['check'] > 0 ? ( (int) ( $k['check'] ?? 0 ) ?: $now ) : 0;
		if ( $k['check'] > 0 && $now - $k['check'] >= self::AGAIN_S ) {
			/* translators: %d: how many estimates, invoices and payments */
			self::say( $k, 'check', __( 'The Document desk still needs you', 'zorderz' ), sprintf( _n( '%d estimate, invoice or payment waits for a person to look. Open the Document desk, then Admin.', '%d estimates, invoices or payments wait for a person to look. Open the Document desk, then Admin.', $n['check'], 'zorderz' ), $n['check'] ) );
		}
	}

	/** Estimates the desk has not taken for hours, although its storage answers. */
	private static function left_words( int $n ): string {
		/* translators: %d: how many estimates */
		return sprintf( _n( '%d estimate has had no document on the desk for hours, so it cannot be sent and goes nowhere. A price, a quantity or a long text on it may be one the desk does not take: change it in Estimates, and it goes on by itself.', '%d estimates have had no document on the desk for hours, so they cannot be sent and go nowhere. A price, a quantity or a long text on them may be one the desk does not take: change them in Estimates, and they go on by themselves.', $n, 'zorderz' ), $n );
	}

	/* ------------------------------------------------------------------ on the desk's Admin */

	/** How it stands: what needs a person, or, when nothing does, that it works. Empty while it is off and nothing waits. $stats: the storage's answer, or null. */
	public static function health( ?array $stats ): array {
		$out  = array();
		$bad  = static function ( string $text ) use ( &$out ): void { $out[] = array( 'tone' => 'bad', 'text' => $text ); };
		$warn = static function ( string $text ) use ( &$out ): void { $out[] = array( 'tone' => 'warn', 'text' => $text ); };
		$good = static function ( string $text ) use ( &$out ): void { $out[] = array( 'tone' => 'ok', 'text' => $text ); };
		$own  = ! self::connected();
		if ( self::on() && ! ZEST_Docs_Gate::configured() ) {
			$bad( __( 'The desk has no storage set up on this site.', 'zorderz' ) );
			return $out;
		}
		if ( self::on() && null === $stats ) {
			$bad( __( 'The desk\'s storage does not answer just now.', 'zorderz' ) );
		}
		if ( self::on() && ! $own ) {
			$last  = ZEST_Desk_Catchup::last();
			$at    = (int) strtotime( (string) ( $last['at'] ?? '' ) );
			$why   = (string) ( $last['why'] ?? '' );
			$since = (int) get_option( self::SINCE, 0 );
			if ( ! ZEST_Desk_Catchup::on() ) {
				$bad( __( 'Sending is off: what is made here does not get to the billing system.', 'zorderz' ) );
			} elseif ( $at <= 0 || self::time() - $at > 1800 ) {
				/* translators: %s: a day and time */
				$bad( $at > 0 ? sprintf( __( 'Sending has not run since %s.', 'zorderz' ), self::at( $at ) ) : __( 'Sending has not run yet.', 'zorderz' ) );
			} elseif ( 0 === strpos( $why, 'sign_in_' ) ) {
				$bad( __( 'The billing system must be connected again: Zorderz → Credentials.', 'zorderz' ) );
			} elseif ( $since > 0 || 'billing_down' === $why ) {
				/* translators: %s: a day and time */
				$warn( sprintf( __( 'The billing system has not answered since %s. Everybody can go on working: what they make is kept here, and goes in by itself.', 'zorderz' ), self::at( $since > 0 ? $since : $at ) ) );
			} elseif ( 'no_progress' === $why && get_option( ZEST_Desk_Catchup::UNSURE ) ) {
				$good( __( 'The billing system answers. It did not say whether it took the last thing sent; that is looked for again by itself.', 'zorderz' ) );
			} elseif ( ! in_array( $why, array( '', 'budget', 'busy', 'no_progress', 'no_email' ), true ) ) {
				/* translators: %s: a day and time */
				$bad( sprintf( __( 'The last run (%s) stopped before its end: see Sending below.', 'zorderz' ), self::at( $at ) ) );
			}
			$none = (int) ( $last['no_email'] ?? 0 );
			if ( $none > 0 ) {
				/* translators: %d: how many documents */
				$bad( sprintf( _n( '%d document has no customer email, so the billing system cannot take it. Open the desk\'s list and add it.', '%d documents have no customer email, so the billing system cannot take them. Open the desk\'s list and add it.', $none, 'zorderz' ), $none ) );
			}
			$n = null !== $stats ? self::counts( $stats ) : array( 'check' => 0, 'waiting' => 0 );
			if ( $n['check'] > 0 ) {
				/* translators: %d: how many estimates, invoices and payments */
				$bad( sprintf( _n( '%d thing needs a person: see Check by hand below.', '%d things need a person: see Check by hand below.', $n['check'], 'zorderz' ), $n['check'] ) );
			}
			if ( $n['waiting'] > 0 && ! in_array( 'bad', array_column( $out, 'tone' ), true ) ) {
				/* translators: %d: how many estimates, invoices and payments */
				$good( sprintf( _n( '%d is on its way to the billing system.', '%d are on their way to the billing system.', $n['waiting'], 'zorderz' ), $n['waiting'] ) );
			}
		}
		$out_of_it = self::on() ? self::without_desk() : 0;
		if ( $out_of_it > 0 ) {
			/* translators: %d: how many people */
			$warn( sprintf( _n( '%d person with a salesperson\'s code uses Estimates and not this desk, so for them this is off. Give them the Document desk app to include them.', '%d people with a salesperson\'s code use Estimates and not this desk, so for them this is off. Give them the Document desk app to include them.', $out_of_it, 'zorderz' ), $out_of_it ) );
		}
		$long = null !== $stats ? self::unfinished( self::STUCK_S ) : 0;
		if ( $long > 0 ) {
			$bad( self::left_words( $long ) );
		}
		$left = self::unfinished() - $long;
		if ( $left > 0 ) {
			/* translators: %d: how many estimates */
			$warn( sprintf( _n( '%d estimate is saved and has no document here yet; it gets one by itself.', '%d estimates are saved and have no document here yet; they get one by themselves.', $left, 'zorderz' ), $left ) );
		}
		if ( self::on() && ! $out ) {
			$good( __( 'Everything is working.', 'zorderz' ) );
		}
		return $out;
	}

	/** How many salespeople work in Estimates and may not use the desk, which does this for them. */
	private static function without_desk(): int {
		if ( ! class_exists( 'ZDZ_Plugin_API' ) || ! method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) || ! function_exists( 'get_users' ) ) {
			return 0;
		}
		$n = 0;
		foreach ( (array) get_users( array( 'meta_key' => 'zdz_user_initials', 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'number' => 200 ) ) as $u ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the people with a code, on an administrator's page
			$u = (int) ( is_object( $u ) ? $u->ID : $u );
			if ( '' !== ZEST_Salesperson::initials_of( $u ) && ! ZEST_Access::is_kiosk( $u ) && ! ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on( $u ) ) && ! ZEST_Desk::may_use( $u ) && ZDZ_Plugin_API::user_can_access_app( $u, 'estimate-creator' ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** Estimates that are saved and that the desk has not taken yet; with $older, only those it has not for so many seconds. */
	private static function unfinished( int $older = 0 ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE state = 'saving' AND began_at <= %s", gmdate( 'Y-m-d H:i:s', self::time() - $older ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
	}
}
