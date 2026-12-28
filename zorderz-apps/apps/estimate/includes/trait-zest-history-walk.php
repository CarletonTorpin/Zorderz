<?php
/**
 * ZEST_History_Walk - reading the billing system. For an estimate made in the billing system itself this site knows the number, the
 * customer, the day and the total, and no lines; so its lists of estimates are read once, with their lines, from the end of
 * next year back to the business's first one, a window of days at a time, and then its archived ones.
 *
 * It only reads. The connection cannot write and cannot renew the sign-in, and guarded() stands around every request: anything
 * but a GET of an address the source names is refused before it leaves the site. It asks little (three pages a run, 500 requests
 * a day), rests when it is told to, and never while the ledger's pass or the desk's catch-up is talking to the billing system.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_History_Walk {

	/** May this run ask the billing system at all? Looked at once a run: its rest, the sign-in, and nobody else reading or writing there now. */
	private static function may_ask(): bool {
		if ( null !== self::$ask ) {
			return self::$ask;
		}
		self::$ask = false;
		$w         = self::$st['walk'];
		$src       = self::source();
		if ( null === $src || $w['until'] > self::now() || ( 0 === $w['done'] && $w['stopped'] > 0 ) ) {
			return false;
		}
		if ( ! $src->signed_in() ) {
			self::$st['walk']['why'] = 'sign_in';
			return false;
		}
		self::$st['walk']['why'] = 'sign_in' === $w['why'] ? '' : $w['why'];
		// the ledger's pass and the desk's catch-up hold these while they talk to it
		foreach ( array( 'zana_ledger_lock' => 300, ZEST_Desk_Catchup::LOCK => ZEST_Desk_Catchup::LOCK_TTL ) as $name => $ttl ) {
			$held = (int) self::raw_option( $name );
			if ( '' !== (string) $GLOBALS['wpdb']->last_error || ( $held > 0 && $held >= time() - $ttl ) ) {
				return false;
			}
		}
		self::$ask = true;
		return true;
	}

	/**
	 * $f() with a guard on every HTTP request WordPress makes meanwhile: anything but a GET without a body, of an address the source
	 * names, is refused before it leaves, and no redirect is followed. Asked first and last, so that no other filter can answer
	 * for something refused.
	 */
	private static function guarded( callable $f ) {
		$src  = self::source();
		$only = static function ( $pre, $args = array(), $url = '' ) use ( $src ) {
			$get = is_array( $args ) && 'GET' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) && empty( $args['body'] );
			return $get && is_string( $url ) && null !== $src && $src->may_ask( $url ) ? $pre : new WP_Error( 'zest_history_refused', 'The history only reads.' );
		};
		$stay = static function ( $args ) {
			return is_array( $args ) ? array( 'redirection' => 0 ) + $args : $args;
		};
		add_filter( 'http_request_args', $stay, PHP_INT_MAX );
		add_filter( 'pre_http_request', $only, PHP_INT_MIN, 3 );
		add_filter( 'pre_http_request', $only, PHP_INT_MAX, 3 );
		try {
			return $f();
		} finally {
			remove_filter( 'http_request_args', $stay, PHP_INT_MAX );
			remove_filter( 'pre_http_request', $only, PHP_INT_MIN );
			remove_filter( 'pre_http_request', $only, PHP_INT_MAX );
		}
	}

	/** '' (also when it may not ask now), or why the run stops: off | read. */
	private static function walk(): string {
		if ( self::$st['walk']['done'] > 0 || ! self::may_ask() ) {
			return '';
		}
		$w   = &self::$st['walk'];
		$src = self::source();
		$day = gmdate( 'Y-m-d', self::now() );
		if ( $day !== $w['day'] ) {
			$w['day']   = $day;
			$w['today'] = 0;
		}
		if ( '' === $w['to'] ) {
			$w['floor'] = self::first_day();
			$w['top']   = ( (int) gmdate( 'Y', self::now() ) + 1 ) . '-12-31';
			$w['to']    = $w['top'];
		}
		for ( $i = 0; $i < self::WALK_ASKS && 0 === $w['done'] && 0 === $w['stopped']; $i++ ) {
			if ( self::left() < self::ASK_MIN_S || $w['today'] >= self::WALK_DAY || self::box() > self::WALK_REST_AT ) {
				return '';
			}
			if ( 'on' !== self::mode_now() ) {
				return 'off';
			}
			list( $from, $to ) = self::window( $w );
			$w['n']++;
			$w['today']++;
			self::save();   // counted before it is asked: a run cut short never asks more than the day's limit
			self::$did['asks']++;
			$list = (int) ( $src->lists()[ $w['list'] ] ?? 0 );
			$page = (int) $w['page'];
			$r    = self::guarded( static function () use ( $src, $from, $to, $page, $list ) {
				return $src->page( $from, $to, $page, $list, self::ASK_S );
			} );
			if ( null === $r ) {
				$code = $src->status();
				if ( $code >= 400 && $code < 500 && ! in_array( $code, array( 401, 403, 429 ), true ) && 0 === $w['odd'] ) {
					$w['odd'] = 1;   // the same request once more; then it rests a day
					self::save();
					continue;
				}
				if ( ( $w['fails'] > 2 || $w['cap'] > 0 ) && ! in_array( $code, array( 401, 403, 429 ), true ) && self::answers_others() ) {
					self::past_it( $w, $src );
				}
				self::rest( $code );
				self::save();
				return '';
			}
			$w['fails'] = 0;
			$w['cap']   = $w['cap'] > 5000 ? 0 : 2 * $w['cap'];   // it was read: the next may be larger again
			$w['odd']   = 0;
			$w['why']   = '';
			if ( null === self::offer( 'e', $r['items'], 'walk', null ) ) {
				return 'read';   // nothing moves on: the same page again
			}
			self::advance( $w, $src, (int) $r['pages'], count( $r['items'] ), (int) $r['total'] );
			if ( $w['done'] > 0 ) {
				// what the ledger knows and the walk did not bring is looked for now, not at the next daily check
				$g = &self::$st['round'];
				if ( $g['ended'] > 0 ) {
					$g['began'] = 1;
				} else {
					$g['did'] = array_values( array_diff( $g['did'], array( 'led' ) ) );
				}
				unset( $g );
				self::$st['checked'] = 0;   // the first copy is over when that look is
			}
			self::save();
		}
		return '';
	}

	/** Did the billing system answer the ledger's hourly pass a moment ago? Then a request that never gets an answer says something of what it asks for. */
	private static function answers_others(): bool {
		return self::now() - self::ledger_read() <= HOUR_IN_SECONDS + 600;
	}

	/**
	 * This window has had no answer again and again, and others have: a smaller one, down to the
	 * one day that cannot be read. That day is passed over, so that it does not hold up all that is older; the comparison asks for
	 * its estimates one at a time.
	 */
	private static function past_it( array &$w, ZEST_History_Source $src ): void {
		list( $from, $to ) = self::window( $w );
		$days = self::days( $from, $to );
		if ( 1 === (int) $w['page'] && $days > 1 ) {
			$w['cap'] = max( 1, (int) floor( $days / 4 ) );
			return;
		}
		$w['cap'] = 0;
		self::log( 'the estimates of ' . $to . ' could not be read as a list: they are asked for one at a time' );
		self::advance( $w, $src, (int) $w['page'], 0, 0 );
	}

	/**
	 * The first day read window by window: the first year this business's ledger is told to read (or had read back to), else the last
	 * ten years. What is older is asked for as one window. Filter zest_history_first_year ( int $year ).
	 */
	private static function first_day(): string {
		$this_year = (int) gmdate( 'Y', self::now() );
		$year      = 0;
		try {
			if ( class_exists( 'ZANA_Ledger_Rules' ) && is_callable( array( 'ZANA_Ledger_Rules', 'get' ) ) ) {
				$year = (int) ( ZANA_Ledger_Rules::get()['history_from_year'] ?? 0 );
			}
			if ( $year <= 0 && class_exists( 'ZANA_Ledger' ) && is_callable( array( 'ZANA_Ledger', 'coverage' ) ) ) {
				$year = (int) ( ZANA_Ledger::coverage()['estimates']['loaded_from'] ?? 0 );
			}
		} catch ( \Throwable $e ) {
			$year = 0;
		}
		$year = (int) apply_filters( 'zest_history_first_year', $year > 0 ? $year : $this_year - self::YEARS );
		return max( (int) substr( self::OLDEST, 0, 4 ) + 1, min( $this_year, $year ) ) . '-01-01';
	}

	/** The window of days being read: [ from, to ], both in it. */
	private static function window( array $w ): array {
		$floor = $w['to'] >= $w['floor'] ? $w['floor'] : self::OLDEST;
		$span  = $w['cap'] > 0 ? min( $w['cap'], $w['span'] ) : $w['span'];
		return array( max( $floor, self::day_add( $w['to'], 1 - max( 1, (int) $span ) ) ), (string) $w['to'] );
	}

	private static function days( string $from, string $to ): int {
		return (int) round( ( strtotime( $to . ' 00:00:00 UTC' ) - strtotime( $from . ' 00:00:00 UTC' ) ) / 86400 ) + 1;
	}

	/** On from one page: a window that did not fit on one is read again smaller; a day with more than a page is paged; else the window before it. */
	private static function advance( array &$w, ZEST_History_Source $src, int $pages, int $count, int $total ): void {
		list( $from, $to ) = self::window( $w );
		$days = self::days( $from, $to );
		$page = (int) $w['page'];
		if ( $pages > 1 && 1 === $page && $days > 1 ) {
			$there     = max( $total, $count + 1, ( $pages - 1 ) * $src->per_page() + 1 );
			$w['span'] = max( 1, min( $days - 1, (int) floor( $days * self::TARGET / $there ) ) );
			return;
		}
		if ( $pages > self::DAY_PAGES ) {
			$w['stopped'] = self::now();   // no day holds that many: it does not filter by day, and the walk would never end
			self::log( 'the walk stopped: one day claims ' . $pages . ' pages' );
			return;
		}
		if ( $page < $pages ) {
			$w['page'] = $page + 1;
			return;
		}
		$n         = ( $page - 1 ) * $src->per_page() + $count;
		$w['page'] = 1;
		$w['span'] = $n > 0 ? max( 1, min( self::SPAN_MAX, (int) floor( $days * self::TARGET / $n ) ) ) : self::SPAN_MAX;
		if ( $from <= self::OLDEST ) {
			if ( isset( $src->lists()[ $w['list'] + 1 ] ) ) {
				$w['list']++;
				$w['to']   = $w['top'];
				$w['span'] = self::SPAN_MAX;
			} else {
				$w['done'] = self::now();
				self::log( 'the walk is done: ' . $w['n'] . ' requests' );
			}
			return;
		}
		$w['to'] = self::day_add( $from, -1 );
		if ( $w['to'] < $w['floor'] && $from >= $w['floor'] ) {
			$w['span'] = self::days( self::OLDEST, $w['to'] );   // one window for anything older
		}
	}

	private static function day_add( string $ymd, int $days ): string {
		return gmdate( 'Y-m-d', strtotime( $ymd . ' 00:00:00 UTC' ) + $days * 86400 );
	}

	/** How long the billing system is left alone after a bad answer. */
	private static function rest( int $code ): void {
		$w = &self::$st['walk'];
		$n = min( 3, (int) $w['fails'] );
		if ( 429 === $code ) {
			$s = array( 900, 1800, 3600, 7200 )[ $n ];
		} elseif ( 401 === $code ) {
			$s = 900;   // whether it may be asked again is the sign-in's to say; nothing here ever renews it
		} elseif ( $code >= 400 && $code < 500 ) {
			$s        = DAY_IN_SECONDS;
			$w['odd'] = 0;
		} else {
			$s = array( 300, 900, 3600, 3600 )[ $n ];
		}
		$w['fails'] = $n + 1;
		$w['until'] = self::now() + $s - 20;
		$w['why']   = 'http_' . max( 0, $code );
		self::$ask  = false;
		self::log( 'the billing system answered ' . ( $code > 0 ? (string) $code : ( 0 === $code ? 'nothing' : 'something else' ) ) . ': not asked for ' . (int) ( $s / 60 ) . ' minutes' );
	}

	/**
	 * More estimates are marked than one day reads by their id (it was off for a while, or many changed at once): the lists bring a
	 * hundred in one request, so they are read again from the beginning. Once a day at most, only after the last walk has ended, and
	 * not while the last answer was a bad one: reads that get no answer use up no try, and the lists would be read whole for ever.
	 */
	private static function walk_if_many(): string {
		if ( '' !== self::$st['walk']['why'] || self::$st['walk']['done'] > self::now() - DAY_IN_SECONDS ) {
			return '';
		}
		$n = self::number( 'SELECT COUNT(*) AS n FROM ' . self::table() . " WHERE want = 1 AND kind = 'e'" );
		if ( null === $n ) {
			return 'read';
		}
		if ( $n > self::ID_DAY ) {
			self::walk_anew();
			self::$st['full'] = true;   // as for "Check everything again": what the panel says until it is done
			self::$st['redo'] = self::now();
			self::save();
		}
		return '';
	}
}
