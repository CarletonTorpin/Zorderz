<?php
/**
 * ZEST_Desk_Lead_Marks - what ZEST_Desk_Lead writes down, and how: the markers, the changes a marker can go through, the locks
 * and the cron events.
 *
 * Every marker is read and written in the database itself, never through WordPress's cache of options: two requests must not
 * both believe they made one. A change is made to exactly the value that was read, else it is read again.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Lead_Marks {

	private static function now(): float {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	/** The id of one of the desk's estimates. */
	private static function is_id( string $id ): bool {
		return 1 === preg_match( ZEST_Desk::ID_RE, $id );
	}

	/** The row of Estimates a marker's id stands for ("e_42": 42); 0 for one of the desk's. */
	private static function row_of( string $id ): int {
		return 1 === preg_match( '/^' . self::ROW . '([1-9]\d{0,17})\z/', $id, $m ) ? (int) $m[1] : 0;
	}

	/** Is this marker an estimate's that was made in Estimates? */
	private static function is_row( string $name ): bool {
		return self::row_of( substr( $name, strlen( self::MARK ) ) ) > 0;
	}

	/* ------------------------------------------------------------------ a marker's changes (pure) */

	/** A new marker. */
	private static function blank( string $num, string $state, string $back_to, string $why ): array {
		$now = (int) self::now();
		return array( 'v' => 1, 's' => $state, 'o' => $back_to, 'num' => $num, 'tries' => 0, 'ct' => 0, 'nt' => 0, 'looks' => 0, 'lk' => 0, 'mk' => '', 'mh' => array(), 'next' => $now, 'gap' => 0, 'why' => $why, 'rv' => 1, 'q' => $now );
	}

	/** Has it a lead, or one being asked for right now? */
	private static function has_one( array $x ): bool {
		return in_array( $x['s'], array( 'made', 'noted', 'making' ), true );
	}

	/** It has its lead. */
	private static function with_lead( array $x, string $lead, string $under, string $why ): array {
		$now = (int) self::now();
		unset( $x['gap'], $x['mg'], $x['at'], $x['tok'], $x['ms'] );
		return array( 's' => 'made', 'lead' => $lead, 'contact' => (string) ( $x['kc'] ?? '' ), 'with' => $under, 'mk' => '', 'looks' => 0, 'lk' => 0, 'why' => $why, 'next' => $now, 'dn' => $now ) + $x;
	}

	/** A lead was asked for under $number and nobody knows whether it was made: a try, and looked for in a quarter of an hour. */
	private static function unclear( array $x, string $number, string $tk, string $why ): array {
		unset( $x['mg'], $x['at'], $x['tok'], $x['gap'] );
		$all = is_array( $x['mh'] ?? null ) ? $x['mh'] : array();
		if ( ! in_array( $number, $all, true ) ) {
			$all[] = $number;
		}
		$x[ $tk ] = (int) ( $x[ $tk ] ?? 0 ) + 1;
		return array( 's' => 'unclear', 'mk' => $number, 'mh' => array_slice( $all, -4 ), 'looks' => 0, 'lk' => 0, 'next' => (int) self::now() + self::LEAD_LOOK_GAP_S, 'why' => $why ) + $x;
	}

	/** A rest: REST_FIRST_S, then twice as long each time, up to REST_MAX_S. */
	private static function rest( array $x, string $why ): array {
		$gap = (int) ( $x['gap'] ?? 0 );
		$gap = $gap > 0 ? min( self::REST_MAX_S, 2 * $gap ) : self::REST_FIRST_S;
		return array( 'gap' => $gap, 'next' => (int) self::now() + $gap, 'why' => $why ) + $x;
	}

	/* ------------------------------------------------------------------ the markers */

	private static function encode( array $m ): string {
		return (string) wp_json_encode( $m );
	}

	private static function decode( string $raw ): ?array {
		$m = json_decode( $raw, true );
		return is_array( $m ) && is_string( $m['s'] ?? null ) ? $m : null;
	}

	/** One row as it is: its value; null: there is none; false: the database did not answer. */
	private static function read( string $name ) {
		global $wpdb;
		$wpdb->last_error = '';
		$v                = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return '' !== (string) $wpdb->last_error ? false : ( null === $v ? null : (string) $v );
	}

	/** Every marker of the kinds that get leads now (or of $kind alone), each kind's oldest first: name => value; null: the database did not answer. */
	private static function scan( string $kind = '' ): ?array {
		global $wpdb;
		$out = array();
		foreach ( '' !== $kind ? array( $kind ) : self::kinds() as $k ) {
			$wpdb->last_error = '';
			$rows             = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like( self::MARK . $k ) . '%', self::SCAN_MAX ), ARRAY_A );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$id = substr( (string) $r['option_name'], strlen( self::MARK ) );
				if ( self::is_id( $id ) || self::row_of( $id ) > 0 ) {
					$out[ (string) $r['option_name'] ] = (string) $r['option_value'];
				}
			}
		}
		return $out;
	}

	/** A row made once: 1 this request made it; 0 it was there; null: the database refused. */
	private static function insert( string $name, array $m ): ?int {
		global $wpdb;
		$wpdb->last_error = '';
		$r                = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, self::encode( $m ) ) );
		return false === $r || '' !== (string) $wpdb->last_error ? null : ( 1 === (int) $r ? 1 : 0 );
	}

	/** Compare and set: 1 when the row still held $old and holds $m now. */
	private static function cas( string $name, string $old, array $m ): int {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", self::encode( $m ), $name, $old ) ) ? 1 : 0;
	}

	/**
	 * A change to a marker: $fn gets it as it is now and answers it changed, or null to leave it. When another request changed it
	 * meanwhile it is read again. The marker as written; null: nothing was changed (or there is none, or the database refused).
	 */
	private static function patch( string $name, callable $fn ): ?array {
		for ( $i = 0; $i < self::CAS_TRIES; $i++ ) {
			$raw = self::read( $name );
			$m   = is_string( $raw ) ? self::decode( $raw ) : null;
			$n   = null !== $m ? $fn( $m ) : null;
			if ( null === $n ) {
				return null;
			}
			$n['rv'] = (int) ( $m['rv'] ?? 0 ) + 1;
			if ( 1 === self::cas( $name, $raw, $n ) ) {
				return $n;
			}
		}
		self::log( 'a marker kept changing; this change waits for the next run.' );
		return null;
	}

	/** A rest that counts no try: the trouble was not the estimate's. What the step answers. */
	private static function later( string $name, string $why ): string {
		self::patch( $name, static function ( array $x ) use ( $why ) {
			return self::rest( $x, $why );
		} );
		return 'error';
	}

	/**
	 * Which lead an estimate has, once its marker is gone and no billing system ever gave it a row to keep that on:
	 * { s, num, lead, contact, with }; null: nothing is kept; false: the database did not answer.
	 *
	 * @return array|null|false
	 */
	private static function kept( string $id ) {
		$raw = self::read( self::KEPT . $id );
		return is_string( $raw ) ? self::decode( $raw ) : $raw;
	}

	/**
	 * Finished markers go after KEEP_S, PRUNE_MAX a run. A lead that nothing else knows of (no billing system, so no row of
	 * Estimates carries it) is kept in a row of its own first: a billing system connected later must not lead to a second one.
	 */
	private static function prune( array $all ): int {
		global $wpdb;
		$n    = 0;
		$cut  = (int) self::now() - self::KEEP_S;
		$only = ! self::billing();
		foreach ( $all as $name => $raw ) {
			if ( $n >= self::PRUNE_MAX ) {
				break;
			}
			$m  = self::decode( $raw );
			$cu = (string) ( $m['cu'] ?? '' );
			if ( null === $m || (int) ( $m['dn'] ?? 0 ) <= 0 || (int) $m['dn'] > $cut ) {
				continue;
			}
			$led  = in_array( $m['s'], array( 'made', 'noted' ), true );
			$over = 'void' === $m['s'] || ( $led && 'done' === $cu ) || 'failed' === $cu || ( $only && '' === $cu && ( $led || 'failed' === $m['s'] ) );
			if ( ! $over ) {
				continue;
			}
			if ( $led && '' === $cu ) {
				$keep = array_intersect_key( $m, array_flip( array( 's', 'num', 'lead', 'contact', 'with' ) ) );
				if ( null === self::insert( self::KEPT . substr( (string) $name, strlen( self::MARK ) ), $keep ) ) {
					continue;
				}
			}
			$n += 1 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $raw ) ) ? 1 : 0;
		}
		return $n;
	}

	/** How the leads of the desk's estimates (or of those made in Estimates) stand, for the settings screen: { there, waiting, missing: numbers }; null: the database did not answer. */
	public static function standing( string $kind = self::DOC ): ?array {
		$all = self::scan( $kind );
		if ( null === $all ) {
			return null;
		}
		$out = array( 'there' => 0, 'waiting' => 0, 'missing' => array() );
		foreach ( $all as $raw ) {
			$m = self::decode( $raw );
			if ( null === $m || 'void' === $m['s'] ) {
				continue;
			}
			if ( in_array( $m['s'], array( 'made', 'noted' ), true ) && '' !== (string) ( $m['lead'] ?? '' ) ) {
				$out['there']++;
			} elseif ( self::due( $m, PHP_INT_MAX ) ) {
				$out['waiting']++;
			} elseif ( 'failed' === $m['s'] ) {
				$out['missing'][] = (string) ( $m['num'] ?? '' );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the locks */

	/** One worker at a time: the lock row, taken over when it is older than LOCK_S and still holds what was read. */
	private static function lock(): bool {
		global $wpdb;
		$now = (int) self::now();
		$val = $now . ':' . bin2hex( random_bytes( 8 ) );
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $val ) ) ) {
			self::$lock_value = $val;
			return true;
		}
		$cur           = (string) self::read( self::LOCK );
		$at            = (int) strtok( $cur, ':' );
		self::$busy_at = max( 0, $at );
		if ( '' !== $cur && ( $at <= 0 || $now - $at > self::LOCK_S )
			&& 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $val, self::LOCK, $cur ) ) ) {
			self::$lock_value = $val;
			return true;
		}
		return false;
	}

	/** Only this run's own lock is taken away. */
	private static function unlock(): void {
		global $wpdb;
		if ( '' !== self::$lock_value ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, self::$lock_value ) );
			self::$lock_value = '';
		}
	}

	/** The database's named lock of one estimate; this site's own, on a server that several share. */
	private static function lock_name( string $id ): string {
		global $wpdb;
		return self::MARK . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $id );
	}

	/**
	 * One estimate's step is taken by one request at a time. Never waits: a taken one is left for the next run. A database that
	 * has no named locks answers nothing: the worker's own lock and the markers stand alone there.
	 */
	private static function hold( string $id ): bool {
		global $wpdb;
		if ( ! self::is_id( $id ) && self::row_of( $id ) <= 0 ) {
			return false;
		}
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $id ) ) );
		if ( 1 === (int) $got ) {
			self::$held[ $id ] = true;
		}
		return null === $got || 1 === (int) $got;
	}

	private static function release( string $id ): void {
		global $wpdb;
		if ( isset( self::$held[ $id ] ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $id ) ) );
			unset( self::$held[ $id ] );
		}
	}

	/* ------------------------------------------------------------------ the cron events */

	/** The cron events, in one place: next (its time, 0 for none), once, every (twice a day), drop, clear. */
	private static function cron( string $do, string $hook, int $at = 0 ): int {
		if ( null !== self::$cron ) {
			return (int) call_user_func( self::$cron, $do, $hook, $at );
		}
		switch ( $do ) {
			case 'next':
				return (int) wp_next_scheduled( $hook );
			case 'once':
				return true === wp_schedule_single_event( $at, $hook ) ? 1 : 0;
			case 'every':
				return true === wp_schedule_event( $at, 'twicedaily', $hook ) ? 1 : 0;
			case 'drop':
				return true === wp_unschedule_event( $at, $hook ) ? 1 : 0;
			default:
				return (int) wp_clear_scheduled_hook( $hook );
		}
	}

	/** Something new to do: a tick in SOON_S, unless one comes within DUE_WITHIN_S. */
	private static function schedule_soon(): void {
		self::schedule( (int) self::now() + self::SOON_S, self::DUE_WITHIN_S - self::SOON_S );
	}

	/** After a run: a tick for the earliest marker still due, never sooner than AGAIN_S. */
	private static function reschedule(): void {
		$first = null;
		foreach ( (array) self::scan() as $raw ) {
			$m = self::decode( (string) $raw );
			if ( null !== $m && self::due( $m, PHP_INT_MAX ) ) {
				$first = min( $first ?? PHP_INT_MAX, (int) ( $m['next'] ?? 0 ) );
			}
		}
		if ( null !== $first ) {
			self::schedule( max( (int) self::now() + self::AGAIN_S, $first ) );
		}
	}

	/** A tick at $at, unless one comes by then (or within $slack after). */
	private static function schedule( int $at, int $slack = 0 ): bool {
		$have = self::cron( 'next', self::HOOK );
		return ( $have <= 0 || $have > $at + $slack ) && 1 === self::cron( 'once', self::HOOK, $at );
	}

	/** This run's safety tick, just past its own lock: its time, or 0 when another comes before that anyway. */
	private static function watch(): int {
		$at = (int) self::now() + self::LOCK_S + self::AGAIN_S;
		return self::schedule( $at ) ? $at : 0;
	}

	private static function unwatch( int $at ): void {
		if ( $at > 0 ) {
			self::cron( 'drop', self::HOOK, $at );
		}
	}

	/** Another run is at work: when no tick is set at all, one just past that run's lock, in case the host ends it. */
	private static function after_busy(): void {
		if ( self::cron( 'next', self::HOOK ) <= 0 ) {
			$now = (int) self::now();
			self::cron( 'once', self::HOOK, max( $now + self::AGAIN_S, ( self::$busy_at > 0 ? self::$busy_at : $now ) + self::LOCK_S + self::AGAIN_S ) );
		}
	}
}
