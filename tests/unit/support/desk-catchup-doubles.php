<?php
/**
 * Stand-ins for the Document desk's line to the billing system (ZEST_Desk_Catchup):
 *
 *   DeskLine        one place to set a site up, run the line and read what became of it
 *   DeskLineStore   the desk's store, operation by operation as the gateway answers them
 *   DeskLineGate    ZEST_Docs_Gate's four methods the line uses, over that store
 *   DeskLineBooks   the billing system, one request at a time (exchange() and account()): what ZEST_Desk_Billing_FreshBooks
 *                   speaks to. It keeps what is written, and a fault can come before it writes or after
 *   DeskLineDb      $wpdb: the options table, Estimates' rows, the line's own record, the customer list. Any SQL it does not
 *                   know fails the test
 *   DeskLinePeople, DeskLineOld, DeskLinePaper, DeskLineLead, DeskLineWatch   the desk's other parts
 *
 * The class under test is told their names (ZEST_Desk_Catchup::$parts), so no class of the app is replaced.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/privacy-stubs.php';

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $part = -1 ) { return parse_url( (string) $url, $part ); }
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $ts = null ) { return gmdate( $f, null === $ts ? time() : (int) $ts ); }
}
if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( $s, $f = 'Y-m-d H:i:s' ) { return gmdate( $f, strtotime( $s . ' UTC' ) ); }
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $k, $g = '' ) { return true; }
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['zdz_test_cron'][ $hook ][0]['at'] ?? false; }
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $at, $every, $hook, $args = array() ) { $GLOBALS['zdz_test_cron'][ $hook ][] = compact( 'at', 'every', 'args' ); return true; }
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['zdz_test_cron'][ $hook ][] = compact( 'at', 'args' ); return true; }
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) { unset( $GLOBALS['zdz_test_cron'][ $hook ] ); return 1; }
}

$desk_line_inc = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/estimate/includes/';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
foreach ( array( 'freshbooks', 'salesperson', 'contract-address', 'client-index', 'desk-catchup' ) as $desk_line_f ) {
	require_once $desk_line_inc . 'class-zest-' . $desk_line_f . '.php';
}
unset( $desk_line_inc, $desk_line_f );

/** The desk's store. */
final class DeskLineStore {
	public static $docs   = array();
	public static $pays   = array();
	public static $bodies = array();

	/** Its own clock (unix), and what its calls cost on the run's clock. */
	public static $at  = 1772600000;   // 2026-03-04 04:53:20 UTC
	public static $lag = 0.0;

	/** true: it does not answer; or callable( op, args ): an error code instead of the answer (null: the answer). */
	public static $down  = false;
	public static $fault = null;

	/** Ran just before an operation: callable( op, args ). */
	public static $before = null;

	/** Every call: [ op, args ]. */
	public static $calls = array();

	/** Documents the line shows without their text; and texts it shows that are not the ones a claim answers. */
	public static $no_body    = array();
	public static $shown_body = array();

	public static function reset(): void {
		foreach ( array( 'docs', 'pays', 'bodies', 'calls', 'no_body', 'shown_body' ) as $k ) {
			self::$$k = array();
		}
		self::$at    = 1772600000;
		self::$lag   = 0.0;
		self::$down  = false;
		self::$fault = null;
		self::$before = null;
	}

	public static function iso( int $plus = 0 ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', self::$at + $plus );
	}

	public static function calls( string $op ): array {
		return array_values( array_filter( self::$calls, static function ( $c ) use ( $op ) {
			return $op === $c[0];
		} ) );
	}

	private static function err( string $code ): array {
		return array( 'ok' => false, 'error' => $code, 'message' => '' );
	}

	private static function ok( $result ): array {
		return array( 'ok' => true, 'result' => $result );
	}

	public static function call( string $op, array $a ): array {
		self::$calls[] = array( $op, $a );
		DeskLine::$now += self::$lag;
		if ( self::$before ) {
			call_user_func( self::$before, $op, $a );
		}
		if ( self::$down ) {
			return self::err( 'unreachable' );
		}
		$code = self::$fault ? call_user_func( self::$fault, $op, $a ) : null;
		return null !== $code ? self::err( $code ) : self::answer( $op, $a );
	}

	/** One change of state, as the gateway makes it: from one of $from, with the claim's own number. */
	private static function turn( array $a, array $from, array $set ): array {
		$t = 'pay' === $a['kind'] ? 'pays' : 'docs';
		$r = self::$$t;
		$r = $r[ $a['id'] ] ?? null;
		if ( null === $r ) {
			return self::err( 'not_found' );
		}
		if ( ! in_array( $r['fb_state'], $from, true ) || ( isset( $a['tries'] ) && (int) $a['tries'] !== (int) $r['fb_tries'] ) ) {
			return self::err( 'bad_state' );
		}
		self::${$t}[ $a['id'] ] = array_merge( $r, $set, array( 'fb_at' => self::iso() ) );
		return self::ok( array( 'ok' => true ) );
	}

	private static function answer( string $op, array $a ): array {
		switch ( $op ) {
			case 'fb.stuck':
				$moved = 0;
				foreach ( array( 'docs', 'pays' ) as $t ) {
					foreach ( self::$$t as $id => $r ) {
						if ( 'sending' === $r['fb_state'] && self::$at - strtotime( $r['fb_at'] ) > (int) $a['older_than_s'] ) {
							$note = (string) $r['fb_note'];
							self::${$t}[ $id ]['fb_state']   = 'check';
							self::${$t}[ $id ]['fb_checked'] = 1;
							self::${$t}[ $id ]['fb_note']    = '' === $note ? 'interrupted' : ( 0 === strpos( $note, 'interrupted' ) ? $note : substr( 'interrupted; ' . $note, 0, 300 ) );
							$moved++;
						}
					}
				}
				return self::ok( array( 'moved' => $moved ) );
			case 'fb.queue':
				$docs = array_filter( self::$docs, static function ( $r ) {
					return 'waiting' === $r['fb_state'] && 'void' !== $r['status'];
				} );
				uasort( $docs, static function ( $x, $y ) {
					return strcmp( $x['created_at'], $y['created_at'] );
				} );
				$out     = array();
				$missing = array();
				foreach ( array_slice( $docs, 0, (int) $a['limit'], true ) as $id => $r ) {
					if ( in_array( $id, self::$no_body, true ) ) {
						$missing[] = $id;
					} else {
						$out[] = array( 'doc' => $r, 'body' => self::$shown_body[ $id ] ?? self::$bodies[ $id ] );
					}
				}
				$pays = array();
				foreach ( self::$pays as $p ) {
					$d = self::$docs[ $p['doc_id'] ] ?? null;
					if ( 'waiting' === $p['fb_state'] && 0 === (int) $p['void'] && $d && 'done' === $d['fb_state'] ) {
						$pays[] = $p + array( 'doc_fb_id' => $d['fb_id'], 'doc_number' => $d['number'] );
					}
				}
				usort( $pays, static function ( $x, $y ) {
					return strcmp( $x['created_at'], $y['created_at'] );
				} );
				return self::ok( array( 'docs' => $out, 'pays' => array_slice( $pays, 0, (int) $a['limit'] ), 'missing_body' => $missing ) );
			case 'fb.claim':
				$t = 'pay' === $a['kind'] ? 'pays' : 'docs';
				$r = self::$$t;
				$r = $r[ $a['id'] ] ?? null;
				if ( null === $r || 'waiting' !== $r['fb_state'] ) {
					return self::ok( array( 'claimed' => false ) );
				}
				self::${$t}[ $a['id'] ] = array_merge( $r, array( 'fb_state' => 'sending', 'fb_tries' => $r['fb_tries'] + 1, 'fb_at' => self::iso() ) );
				return self::ok( array( 'claimed' => true, 'tries' => $r['fb_tries'] + 1 ) + ( 'docs' === $t ? array( 'version' => (int) $r['version'], 'body' => self::$bodies[ $a['id'] ] ) : array() ) );
			case 'fb.done':
				$set = array( 'fb_state' => 'done', 'fb_id' => (string) $a['fb_id'], 'fb_note' => null );
				foreach ( array( 'fb_number', 'fb_client_id' ) as $k ) {
					if ( 'doc' === $a['kind'] && isset( $a[ $k ] ) ) {
						$set[ $k ] = (string) $a[ $k ];
					}
				}
				return self::turn( $a, isset( $a['tries'] ) ? array( 'sending', 'check' ) : array( 'check' ), $set );
			case 'fb.back':
				return self::turn( $a, array( 'sending' ), array( 'fb_state' => 'waiting', 'fb_note' => (string) $a['note'] ) );
			case 'fb.check':
				return self::turn( $a, array( 'sending' ), array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => (string) $a['note'] ) );
			case 'fb.retry':
				return self::turn( $a, array( 'check' ), array( 'fb_state' => 'waiting' ) );
			case 'fb.accept_queue':
				$q = array_values( array_filter( self::$docs, static function ( $r ) {
					return 'waiting' === ( $r['fb_accept'] ?? '' ) && 'done' === $r['fb_state'];
				} ) );
				usort( $q, static function ( $x, $y ) {
					return strcmp( (string) $x['approved_at'], (string) $y['approved_at'] );
				} );
				return self::ok( array( 'items' => array_map( static function ( $r ) {
					return array_intersect_key( $r, array_flip( array( 'id', 'number', 'fb_id', 'approved_at' ) ) );
				}, array_slice( $q, 0, (int) $a['limit'] ) ) ) );
			case 'fb.accepted':
				if ( 'waiting' !== ( self::$docs[ $a['id'] ]['fb_accept'] ?? '' ) ) {
					return self::err( 'bad_state' );
				}
				self::$docs[ $a['id'] ]['fb_accept'] = $a['result'];
				self::$docs[ $a['id'] ]['fb_note']   = $a['note'] ?? ( 'done' === $a['result'] ? null : self::$docs[ $a['id'] ]['fb_note'] );
				return self::ok( array( 'doc' => self::$docs[ $a['id'] ] ) );
			case 'doc.get':
				if ( ! isset( self::$docs[ $a['id'] ] ) ) {
					return self::err( 'not_found' );
				}
				return self::ok( array( 'doc' => self::$docs[ $a['id'] ], 'body' => self::$bodies[ $a['id'] ], 'pays' => array_reverse( array_values( array_filter( self::$pays, static function ( $p ) use ( $a ) {
					return $p['doc_id'] === $a['id'];
				} ) ) ) ) );
			case 'doc.list':
				return self::ok( array( 'docs' => array_reverse( array_values( self::$docs ) ), 'next' => null ) );
			case 'doc.find':
				foreach ( self::$docs as $r ) {
					if ( $r['number'] === $a['number'] ) {
						return self::ok( array( 'doc' => $r ) );
					}
				}
				return self::err( 'not_found' );
		}
		return self::err( 'unknown_op' );
	}
}

/** ZEST_Docs_Gate, over that store. A text sealed with another key does not open. */
final class DeskLineGate {
	public static $configured = true;

	public static function configured(): bool { return self::$configured; }

	public static function call( string $op, array $args = array(), int $timeout = 12 ): array {
		DeskLine::$waits['store'][] = $timeout;
		return DeskLineStore::call( $op, $args );
	}

	public static function seal( array $d ): string { return 's1:' . base64_encode( (string) json_encode( $d ) ); }

	public static function unseal( $b ) {
		$d = is_string( $b ) && 0 === strpos( $b, 's1:' ) ? json_decode( (string) base64_decode( substr( $b, 3 ), true ), true ) : null;
		return is_array( $d ) ? $d : null;
	}

	public static function line_cents( $qty, int $rate ): ?int { return is_numeric( $qty ) ? (int) round( (float) $qty * $rate ) : null; }
}

/** The billing system. */
final class DeskLineBooks {
	public static $clients   = array();
	public static $estimates = array();
	public static $invoices  = array();
	public static $payments  = array();
	public static $next      = 5000;

	/** Every request: { method, path, query, data, wait, api_version, at }. */
	public static $asked = array();

	/** callable( method, path, query, data ): null, or [ 'before' | 'after', answer ]: it did not write, or it did and its answer was lost. */
	public static $fault = null;

	/** Seconds a request takes; one longer than its wait times out and writes nothing. */
	public static $slow = 0.0;

	/** It searches but does not filter; how many pages its lists say they have. */
	public static $unfiltered = false;
	public static $pages      = 1;

	/** Fields every invoice reads with (its late reminders); and those a write leaves on a document. */
	public static $reads  = array();
	public static $writes = array();

	/** It takes the status word but the estimate never reads accepted. */
	public static $never_accepts = false;

	public static function reset(): void {
		foreach ( array( 'clients', 'estimates', 'invoices', 'payments', 'asked', 'reads', 'writes' ) as $k ) {
			self::$$k = array();
		}
		self::$next          = 5000;
		self::$fault         = null;
		self::$slow          = 0.0;
		self::$unfiltered    = false;
		self::$pages         = 1;
		self::$never_accepts = false;
	}

	public static function answered( int $code, $body ): array {
		return array( 'stage' => 'answered', 'code' => $code, 'body' => is_string( $body ) ? $body : (string) json_encode( $body ), 'reason' => '' );
	}

	/** Its own refusal: 422, errno, field. */
	public static function refusal( int $code = 422, int $errno = 1004, string $field = 'email', string $message = 'not valid' ): array {
		return self::answered( $code, array( 'response' => array( 'errors' => array( array( 'errno' => $errno, 'field' => $field, 'message' => $message ) ) ) ) );
	}

	public static function not_found(): array { return self::refusal( 404, 1012, 'id' ); }

	/** WordPress' own words for a request that failed. 6 and 7: never reached. 28: it ran out of time. */
	public static function curl( int $n ): array {
		return array( 'stage' => 'no_answer', 'code' => 0, 'body' => '', 'reason' => 'cURL error ' . $n . ': ' . ( 28 === $n ? 'Operation timed out' : 'Failed to connect' ) );
	}

	private static function result( array $r ): array { return self::answered( 200, array( 'response' => array( 'result' => $r ) ) ); }

	public function account(): string { return 'ACCT1'; }

	public function exchange( string $method, string $path, array $query = array(), ?array $data = null, int $timeout = 30, bool $api_version = true ): array {
		$path          = (string) preg_replace( '#^/accounting/account/ACCT1#', '', $path );
		self::$asked[] = array( 'method' => $method, 'path' => $path, 'query' => $query, 'data' => $data, 'wait' => $timeout, 'api_version' => $api_version, 'at' => DeskLine::$now );
		if ( self::$slow > $timeout ) {
			DeskLine::$now += $timeout;
			return self::curl( 28 );
		}
		DeskLine::$now += self::$slow;
		$f = self::$fault ? call_user_func( self::$fault, $method, $path, $query, $data ) : null;
		if ( is_array( $f ) && 'before' === $f[0] ) {
			return $f[1];
		}
		$r = self::answer( $method, $path, $query, $data );
		return is_array( $f ) ? $f[1] : $r;
	}

	/** Requests that wrote, or tried to; $what: part of the path. */
	public static function sent( string $what = '' ): array {
		return array_values( array_filter( self::$asked, static function ( $r ) use ( $what ) {
			return 'GET' !== $r['method'] && ( '' === $what || false !== strpos( $r['path'], $what ) );
		} ) );
	}

	/** Creates of this kind: users/clients, estimates, invoices, payments. */
	public static function created( string $what ): array {
		return array_values( array_filter( self::sent( $what ), static function ( $r ) {
			return 'POST' === $r['method'];
		} ) );
	}

	/** Changes to one kind of document that carry this field. */
	public static function changed( string $what, string $field ): array {
		return array_values( array_filter( self::sent( $what ), static function ( $r ) use ( $field ) {
			return 'PUT' === $r['method'] && array_key_exists( $field, (array) reset( $r['data'] ) );
		} ) );
	}

	private static function total( array $d ): float {
		if ( isset( $d['amount']['amount'] ) ) {
			return (float) $d['amount']['amount'];
		}
		$t = 0.0;
		foreach ( (array) ( $d['lines'] ?? array() ) as $l ) {
			$t += (float) $l['qty'] * (float) $l['unit_cost']['amount'] * ( 1 + ( (float) ( $l['taxAmount1'] ?? 0 ) + (float) ( $l['taxAmount2'] ?? 0 ) ) / 100 );
		}
		return round( $t, 2 );
	}

	/** A document as it reads now: its total and what it still owes. */
	private static function read( string $kind, array $d ): array {
		$owe = self::total( $d );
		$d['amount'] = array( 'amount' => number_format( $owe, 2, '.', '' ), 'code' => 'USD' );
		if ( 'invoice' === $kind ) {
			foreach ( self::$payments as $p ) {
				$owe -= (string) $p['invoiceid'] === (string) $d['id'] && 1 !== (int) $p['vis_state'] ? (float) $p['amount']['amount'] : 0;
			}
			$d['outstanding'] = array( 'amount' => number_format( max( 0, $owe ), 2, '.', '' ), 'code' => 'USD' );
			$d += self::$reads;
		}
		return $d;
	}

	private static function answer( string $method, string $path, array $q, ?array $data ): array {
		if ( '/users/clients' === $path ) {
			if ( 'POST' === $method ) {
				$id                   = self::$next++;
				self::$clients[ $id ] = array( 'id' => $id, 'vis_state' => 0 ) + $data['client'] + array( 'email' => '' );
				return self::result( array( 'client' => self::$clients[ $id ] ) );
			}
			$rows = isset( $q['search[email]'] ) ? array_filter( self::$clients, static function ( $c ) use ( $q ) {
				return 0 === strcasecmp( (string) $c['email'], $q['search[email]'] );
			} ) : array_slice( self::$clients, 0, 1 );
			return self::result( array( 'clients' => array_values( $rows ), 'page' => 1, 'pages' => 1 ) );
		}
		if ( 1 === preg_match( '#^/users/clients/(\d+)$#', $path, $m ) ) {
			return isset( self::$clients[ (int) $m[1] ] ) ? self::result( array( 'client' => self::$clients[ (int) $m[1] ] ) ) : self::not_found();
		}
		if ( '/payments/payments' === $path ) {
			if ( 'POST' === $method ) {
				$id                    = self::$next++;
				self::$payments[ $id ] = array( 'id' => $id, 'vis_state' => 0 ) + $data['payment'];
				return self::result( array( 'payment' => self::$payments[ $id ] ) );
			}
			$rows = array_filter( self::$payments, static function ( $p ) use ( $q ) {
				return self::$unfiltered || (string) $p['invoiceid'] === (string) $q['search[invoiceid]'];
			} );
			return self::result( array( 'payments' => array_values( $rows ), 'page' => 1, 'pages' => self::$pages ) );
		}
		if ( 1 !== preg_match( '#^/(estimate|invoice)s/\1s(?:/(\d+))?$#', $path, $m ) ) {
			return self::not_found();
		}
		$kind = $m[1];
		$all  = $kind . 's';
		$id   = (int) ( $m[2] ?? 0 );
		if ( 0 === $id && 'POST' === $method ) {
			$id   = self::$next++;
			$docs = self::$$all;
			self::${$all}[ $id ] = array( 'id' => $id, $kind . '_number' => (string) ( 9000 + count( $docs ) ), 'vis_state' => 0, 'status' => 1 ) + $data[ $kind ];
			return self::result( array( $kind => self::read( $kind, self::${$all}[ $id ] ) ) );
		}
		if ( 0 === $id ) {
			$rows = array_filter( self::$$all, static function ( $d ) use ( $q, $kind ) {
				return self::$unfiltered || ( ( ! isset( $q['search[po_number]'] ) || false !== stripos( (string) ( $d['po_number'] ?? '' ), $q['search[po_number]'] ) )
					&& ( ! isset( $q['search[invoice_number]'] ) || (string) $d[ $kind . '_number' ] === (string) $q['search[invoice_number]'] ) );
			} );
			return self::result( array( $all => array_map( static function ( $d ) use ( $kind ) {
				return self::read( $kind, $d );
			}, array_values( $rows ) ), 'page' => 1, 'pages' => self::$pages ) );
		}
		$docs = self::$$all;
		if ( ! isset( $docs[ $id ] ) ) {
			return self::not_found();
		}
		if ( 'PUT' === $method ) {
			$set = $data[ $kind ];
			if ( ! empty( $set['action_mark_as_sent'] ) ) {
				$set = array( 'status' => 2, 'marked_sent' => true );
			}
			if ( isset( $set['ui_status'] ) ) {
				$set = self::$never_accepts ? array() : array( 'ui_status' => 'accepted' );
			}
			self::${$all}[ $id ] = array_merge( $docs[ $id ], $set, self::$writes );
			$docs                = self::$$all;
		}
		return self::result( array( $kind => self::read( $kind, $docs[ $id ] ) ) );
	}
}

/** $wpdb: only the statements the line makes. */
final class DeskLineDb {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $insert_id  = 0;
	public $last_error = '';
	public $rows       = array();   // Estimates' rows, by id
	public $made       = array();   // the line's own record, by desk id
	public $people     = array();   // the customer list: id => email
	public $sql        = array();
	public $other      = array();   // rows of any other table, by table

	/** Tests: SQL that begins so fails (false, as a database error). */
	public $fail = '';

	const TEXT = "'((?:[^'\\\\]|\\\\.)*)'";

	public function prepare( $sql, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		$i    = 0;
		return preg_replace_callback( '/%[ds]/', static function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $sql );
	}

	private static function like( string $pattern ): string {
		return '/\A' . str_replace( '\?', self::TEXT, preg_quote( $pattern, '/' ) ) . '/';
	}

	private static function is( string $pattern, string $sql, &$m ): bool {
		if ( 1 !== preg_match( self::like( $pattern ), $sql, $m ) ) {
			return false;
		}
		$m = array_map( 'stripslashes', array_slice( $m, 1 ) );
		return true;
	}

	private function unknown( string $sql ): void { throw new RuntimeException( 'SQL the stand-in does not know: ' . $sql ); }

	private function fails( string $sql ): bool {
		$this->sql[]      = $sql;
		$no               = '' !== $this->fail && 0 === strpos( $sql, $this->fail );
		$this->last_error = $no ? 'the database went away' : '';
		return $no;
	}

	public function query( $sql ) {
		if ( $this->fails( $sql ) ) {
			return false;
		}
		$opt = &$GLOBALS['zdz_test_options'];
		if ( self::is( "INSERT IGNORE INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, 'no')", $sql, $m ) ) {
			if ( isset( $opt[ $m[0] ] ) ) {
				return 0;
			}
			$opt[ $m[0] ] = $m[1];
			return 1;
		}
		if ( self::is( 'UPDATE wp_options SET option_value = ? WHERE option_name = ? AND option_value = ?', $sql, $m ) ) {
			if ( ( $opt[ $m[1] ] ?? null ) !== $m[2] ) {
				return 0;
			}
			$opt[ $m[1] ] = $m[0];
			return 1;
		}
		if ( self::is( 'DELETE FROM wp_options WHERE option_name = ? AND option_value = ?', $sql, $m ) ) {
			if ( ( $opt[ $m[0] ] ?? null ) !== $m[1] ) {
				return 0;
			}
			unset( $opt[ $m[0] ] );
			return 1;
		}
		if ( self::is( 'INSERT INTO wp_zest_desk_made (desk_id, kind, number, state, bill_id, bill_number, client_id, noted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE', $sql, $m ) ) {
			$this->made[ $m[0] ] = array_combine( array( 'desk_id', 'kind', 'number', 'state', 'bill_id', 'bill_number', 'client_id', 'noted_at' ), array_slice( $m, 0, 8 ) );
			return 1;
		}
		if ( self::is( 'DELETE FROM wp_zest_desk_made WHERE desk_id = ?', $sql, $m ) ) {
			unset( $this->made[ $m[0] ] );
			return 1;
		}
		if ( self::is( "UPDATE wp_zest_estimates SET billing_invoice_id = ?, billing_invoice_num = ?, status = 'converted', invoice_checked_at = ? WHERE billing_doc_id = ? AND billing_invoice_id = ''", $sql, $m ) ) {
			$n = 0;
			foreach ( $this->rows as $id => $r ) {
				if ( $r['billing_doc_id'] === $m[3] && '' === (string) ( $r['billing_invoice_id'] ?? '' ) ) {
					$this->rows[ $id ] = array_merge( $r, array( 'billing_invoice_id' => $m[0], 'billing_invoice_num' => $m[1], 'status' => 'converted', 'invoice_checked_at' => $m[2] ) );
					$n++;
				}
			}
			return $n;
		}
		$this->unknown( $sql );
	}

	private function row_of( string $fid ): ?array {
		foreach ( $this->rows as $r ) {
			if ( $r['billing_doc_id'] === $fid ) {
				return $r;
			}
		}
		return null;
	}

	public function get_var( $sql ) {
		if ( $this->fails( $sql ) ) {
			return null;
		}
		if ( self::is( 'SELECT GET_LOCK(?, 2)', $sql, $m ) || self::is( 'SELECT RELEASE_LOCK(?)', $sql, $m ) ) {
			return '1';
		}
		if ( self::is( 'SELECT option_value FROM wp_options WHERE option_name = ?', $sql, $m ) ) {
			return $GLOBALS['zdz_test_options'][ $m[0] ] ?? null;
		}
		if ( self::is( 'SELECT id FROM wp_zest_estimates WHERE billing_doc_id = ?', $sql, $m ) ) {
			return $this->row_of( $m[0] )['id'] ?? null;
		}
		if ( 1 === preg_match( '/\ASELECT accepted_at FROM wp_zest_estimates WHERE id = (\d+)\z/', $sql, $m ) ) {
			return $this->rows[ (int) $m[1] ]['accepted_at'] ?? null;
		}
		if ( self::is( 'SELECT email FROM wp_zest_client_index WHERE client_id = ?', $sql, $m ) ) {
			return $this->people[ $m[0] ] ?? null;
		}
		$this->unknown( $sql );
	}

	public function get_row( $sql, $as = null ) {
		if ( $this->fails( $sql ) ) {
			return null;
		}
		if ( self::is( 'SELECT state, bill_id, bill_number, client_id FROM wp_zest_desk_made WHERE desk_id = ?', $sql, $m ) ) {
			return $this->made[ $m[0] ] ?? null;
		}
		if ( self::is( 'SELECT * FROM wp_zest_estimates WHERE billing_doc_id = ? ORDER BY ( accepted_at IS NULL ) ASC, id ASC LIMIT 1', $sql, $m ) ) {
			$rows = array_filter( $this->rows, static function ( $r ) use ( $m ) {
				return $r['billing_doc_id'] === $m[0];
			} );
			usort( $rows, static function ( $a, $b ) {
				return array( empty( $a['accepted_at'] ), $a['id'] ) <=> array( empty( $b['accepted_at'] ), $b['id'] );
			} );
			return $rows[0] ?? null;
		}
		if ( 1 === preg_match( '/\ASELECT \* FROM wp_zest_estimates WHERE id = (\d+)\z/', $sql, $m ) ) {
			return $this->rows[ (int) $m[1] ] ?? null;
		}
		foreach ( array( 'billing_cust_id', 'billing_doc_id' ) as $need ) {
			if ( self::is( "SELECT billing_doc_id, billing_cust_id, customer_email, customer_name FROM wp_zest_estimates WHERE billing_doc_num = ? AND {$need} <> '' ORDER BY id DESC LIMIT 1", $sql, $m ) ) {
				foreach ( array_reverse( $this->rows ) as $r ) {
					if ( $r['billing_doc_num'] === $m[0] && '' !== $r[ $need ] ) {
						return $r;
					}
				}
				return null;
			}
		}
		$this->unknown( $sql );
	}

	public function insert( $table, $row ) {
		if ( $this->fails( 'INSERT ' . $table ) ) {
			return false;
		}
		if ( $this->prefix . 'zest_estimates' !== $table ) {
			$this->other[ $table ][] = $row;   // the activity log
			return 1;
		}
		$this->insert_id                = count( $this->rows ) + 1;
		$this->rows[ $this->insert_id ] = array( 'id' => $this->insert_id ) + $row + array( 'accepted_at' => null, 'billing_invoice_id' => '' );
		return 1;
	}
}

/** The desk: who a document can be for, and the ways to pay. */
final class DeskLinePeople {
	public static $list  = null;    // null: everyone with a code; an array: exactly that; false: it throws
	public static $asked = 0;

	public static function people_for(): array {
		self::$asked++;
		if ( false === self::$list ) {
			throw new RuntimeException( 'the list could not be read' );
		}
		if ( null !== self::$list ) {
			return self::$list;
		}
		$out = array();
		foreach ( (array) $GLOBALS['zdz_test_users'] as $u ) {
			$out[] = array( 'uid' => $u->ID, 'name' => $GLOBALS['zdz_test_user_names'][ $u->ID ], 'initials' => $GLOBALS['zdz_test_user_meta'][ $u->ID ]['zdz_user_initials'], 'paren' => $GLOBALS['zdz_test_user_meta'][ $u->ID ]['zdz_user_parenthetical'] ?? '' );
		}
		return $out;
	}

	public static function pay_method( string $k ): ?array {
		return array(
			'card'  => array( 'billing' => 'Credit Card', 'number' => false ),
			'check' => array( 'billing' => 'Check', 'number' => true ),
			'cash'  => array( 'billing' => 'Cash', 'number' => false ),
		)[ $k ] ?? null;
	}
}

/** Older documents of the billing system's own. A record's text says so: old_fb { kind, id, number, client_id, paid_before_cents }. */
final class DeskLineOld {
	/** What the comparisons answer: is the billing system's copy, and Estimates' row, still what was approved? null: it cannot be told. */
	public static $there_same = true;
	public static $row_same   = true;
	public static $copy_accepted = false;

	/** The row id row_still() names. */
	public static $row_id = 0;

	/** What fb_still() was given. */
	public static $compared = array();

	/** Numbers a document's record can have besides its first. */
	public static $also = array();

	public static function reset(): void {
		self::$there_same    = true;
		self::$row_same      = true;
		self::$copy_accepted = false;
		self::$row_id        = 0;
		self::$compared      = array();
		self::$also          = array();
	}

	public static function linked_number( string $kind, string $id ): string { return 'DESK-' . ( 'estimate' === $kind ? 'E' : 'I' ) . '-0000-' . strtoupper( substr( strtr( md5( $kind . $id ), '01', 'xy' ), 0, 4 ) ); }
	public static function linked_numbers( string $kind, string $id ): array { return array_merge( array( self::linked_number( $kind, $id ) ), self::$also ); }
	public static function is_linked_number( string $n ): bool { return 1 === preg_match( '/\ADESK-[EI]-0000-/', $n ); }
	public static function old_of_body( array $b ): ?array { return isset( $b['old_fb']['id'] ) ? $b['old_fb'] : null; }
	public static function view_body( array $b ): array { return $b; }
	public static function seen_cents( array $b ): int { return 25000; }
	public static function approved_seen( string $id, array $b ): array { return array( 'v' ); }
	public static function fb_still( int $cents, array $seen, array $live, bool $linked ): ?bool { self::$compared[] = array( $cents, $seen, $live, $linked ); return self::$there_same; }
	public static function row_still( string $fid, int $cents, array $seen, bool $approved, ?int &$row_id = null ): ?bool { $row_id = self::$row_id; return self::$row_same; }
	public static function row_holds( array $row, int $cents, array $seen ): ?bool { return self::$row_same; }
	public static function fb_copy_accepted( string $fid ): bool { return self::$copy_accepted; }
}

/** The desk's paper: a closing line and a warranty line when a test asks for them. */
final class DeskLinePaper {
	public static $closing  = '';
	public static $warranty = '';
	public static $blocking = array();
	public static $schedule = false;

	public static function reset(): void {
		self::$closing  = '';
		self::$warranty = '';
		self::$blocking = array();
		self::$schedule = false;
	}
	public static function tax_line( array $l ): array {
		$last = end( $l );
		return '' === self::$closing || self::$closing === ( $last['name'] ?? '' ) ? $l : array_merge( $l, array( array( 'name' => self::$closing, 'description' => '', 'qty' => '1', 'rate_cents' => 0 ) ) );
	}
	public static function warranty( string $n, array $l ): string { return '' === self::$warranty || false !== strpos( $n, self::$warranty ) ? $n : $n . "\n" . self::$warranty; }
	public static function findings( string $k, string $n, array $b, int $job = 0 ): array { return array( 'blocking' => self::$blocking ); }
	public static function job_pretax( string $k, array $b ): int { return 25000; }
	public static function fb_doc( string $k, string $n, array $b ): array { return array( 'notes' => $b['notes'] ?? '' ); }
	public static function schedule_mode(): string { return self::$schedule ? 'on' : 'off'; }
	public static function schedule_wanted( array $d ): bool { return self::$schedule; }
}

/** Estimates' payment schedule: valid while the notes hold its block. */
final class DeskLineTerms {
	public static function valid_block( array $doc ): ?array { return false !== strpos( (string) $doc['notes'], 'PAYMENT SCHEDULE' ) ? array( 'ok' => true ) : null; }
}

/** The CRM lead worker: what it was told. */
final class DeskLineLead {
	public static $told = array();
	public static function after_row( ...$a ): void { self::$told[] = $a; }
}

/** The acceptance stamp, once per row; what it was asked. */
final class DeskLineWatch {
	public static $stamped = array();
	public static function stamp( array $row, string $via, int $by = 0 ): bool {
		global $wpdb;
		$id = (int) $row['id'];
		if ( ! empty( $wpdb->rows[ $id ]['accepted_at'] ) ) {
			return false;
		}
		$wpdb->rows[ $id ]['accepted_at'] = '2026-03-04 05:00:00';
		$wpdb->rows[ $id ]['status']      = 'converted' === $wpdb->rows[ $id ]['status'] ? 'converted' : 'accepted';
		self::$stamped[]                  = array( $id, $via, $by );
		return true;
	}
}

/** A code cutter that cannot tell just now, from its $from-th question on. */
final class DeskLineCutter {
	public static $asked = 0;
	public static $from  = 1;
	public static function cut( $s, $scope = null ): string {
		if ( ++self::$asked >= self::$from ) {
			throw new RuntimeException( 'it cannot tell: ' . $s );
		}
		return (string) $s;
	}
}

/** One site with the line on, everybody known, and nothing sent yet. */
final class DeskLine {
	/** The run's own clock. */
	public static $now = 1000.0;

	/** How long the store was told to wait, call by call. */
	public static $waits = array();

	private static $n = 0;

	public static function reset(): void {
		DeskLineStore::reset();
		DeskLineBooks::reset();
		DeskLineOld::reset();
		DeskLinePaper::reset();
		DeskLineGate::$configured = true;
		DeskLinePeople::$list     = null;
		DeskLinePeople::$asked    = 0;
		DeskLineLead::$told       = array();
		DeskLineWatch::$stamped   = array();
		self::$now   = 1000.0;
		self::$waits = array( 'store' => array() );
		$GLOBALS['wpdb']                   = new DeskLineDb();
		$GLOBALS['zdz_test_cron']          = array();
		$GLOBALS['zdz_test_filters']       = array();
		$GLOBALS['zdz_test_options']       = array( 'zest_desk_catchup' => 'on' );
		$GLOBALS['zdz_test_current_user']  = 0;
		$GLOBALS['zdz_test_user_roles']    = array( 7 => array( 'zdz_sales' ), 8 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_users']         = array( (object) array( 'ID' => 7, 'roles' => array( 'zdz_sales' ) ), (object) array( 'ID' => 8, 'roles' => array( 'zdz_sales' ) ) );
		$GLOBALS['zdz_test_user_names']    = array( 7 => 'Sam Blake', 8 => 'Riley Devin' );
		$GLOBALS['zdz_test_user_meta']     = array( 7 => array( 'zdz_user_initials' => 'SB' ), 8 => array( 'zdz_user_initials' => 'RD' ) );
		ZDZ_Business_Profile::flush();
		ZDZ_Doc_Conventions::flush();
		ZEST_Salesperson::flush();
		ZEST_Desk_Catchup::flush();
		ZEST_Desk_Catchup::$parts = array(
			'gate' => 'DeskLineGate', 'desk' => 'DeskLinePeople', 'old' => 'DeskLineOld', 'paper' => 'DeskLinePaper',
			'lead' => 'DeskLineLead', 'watch' => 'DeskLineWatch', 'terms' => 'DeskLineTerms', 'who' => 'ZEST_Salesperson',
		);
		ZEST_Desk_Catchup::$factory = static function () {
			return new ZEST_Desk_Billing_FreshBooks( new DeskLineBooks() );
		};
		ZEST_Desk_Catchup::$sign_in_probe = static function () {
			return array( 'state' => 'ok' );
		};
		ZEST_Desk_Catchup::$copy          = false;
		ZEST_Desk_Catchup::$request_start = null;
		ZEST_Desk_Catchup::$clock         = static function () {
			return self::$now;
		};
	}

	/** Puts the class back as the site has it, for the tests after these. */
	public static function restore( array $parts ): void {
		ZEST_Desk_Catchup::$parts         = $parts;
		ZEST_Desk_Catchup::$factory       = null;
		ZEST_Desk_Catchup::$sign_in_probe = null;
		ZEST_Desk_Catchup::$copy          = null;
		ZEST_Desk_Catchup::$clock         = null;
		ZEST_Desk_Catchup::flush();
		foreach ( array( 'zdz_test_filters', 'zdz_test_options', 'zdz_test_user_roles', 'zdz_test_users', 'zdz_test_user_names', 'zdz_test_user_meta', 'zdz_test_cron' ) as $k ) {
			$GLOBALS[ $k ] = array();
		}
		unset( $GLOBALS['wpdb'] );
		ZDZ_Doc_Conventions::flush();
		ZEST_Salesperson::flush();
	}

	/** This business writes a location line first and a line that says who made it on its documents. $updated: its site is from before 2.2. */
	public static function writes_codes( bool $updated = false ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::KEPT ] = $updated ? ZDZ_Doc_Conventions::PATTERNS_BEFORE : array();
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array(
			'leading'         => array( array( 'id' => 'location', 'description' => 'Location', 'price' => 0, 'quantity' => 1 ) ),
			'provenance_line' => array( 'enabled' => true ),
		) );
		ZDZ_Doc_Conventions::flush();
	}

	public static function run(): array { return ZEST_Desk_Catchup::run_once(); }

	/** Another run, $s seconds later (default: the next one on the schedule), with the store's own clock along. */
	public static function later( int $s = 300 ): array {
		self::$now         += $s;
		DeskLineStore::$at += $s;
		return self::run();
	}

	/** An administrator pressed Send again. */
	public static function again( string $id, string $kind = 'doc' ): void { DeskLineStore::call( 'fb.retry', array( 'kind' => $kind, 'id' => $id ) ); }

	/** A document on the line. $o: customer, lines, body (merged into its text), row (merged into its row). */
	public static function doc( string $number, array $o = array() ): string {
		if ( 1 !== preg_match( ZEST_Desk_Catchup::TEMP, $number ) ) {
			throw new InvalidArgumentException( $number . ' is no number of the desk\'s (they have no I, L, O, 0 or 1 at their end)' );
		}
		self::$n++;
		$id   = 'd_' . str_pad( (string) self::$n, 20, 'a', STR_PAD_LEFT );
		$kind = 'E' === substr( $number, 5, 1 ) ? 'estimate' : 'invoice';
		$body = array_merge( array(
			'v' => 1, 'kind' => $kind, 'number' => $number, 'issued' => '2026-03-04',
			'customer' => array_merge( array( 'name' => 'Alex Morgan', 'first' => 'Alex', 'last' => 'Morgan', 'company' => '', 'email' => 'alex.morgan@example.com', 'phone' => '555-0100', 'street' => '1 Example Way', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '12345' ), $o['customer'] ?? array() ),
			'lines' => $o['lines'] ?? array( array( 'name' => 'Widgets', 'description' => 'Two widgets, blue', 'qty' => '2', 'rate_cents' => 12500 ) ),
			'notes' => 'Ring the side bell', 'terms' => 'Due upon completion', 'reference' => 'REF-1002', 'made_by' => array( 'id' => 7, 'name' => 'Sam Blake' ), 'for' => array( 'uid' => 7 ),
		), $o['body'] ?? array() );
		DeskLineStore::$docs[ $id ]   = array_merge( array(
			'id' => $id, 'kind' => $kind, 'number' => $number, 'version' => 1, 'status' => 'draft', 'from_doc' => '', 'from_fb' => null, 'total_cents' => 25000, 'paid_cents' => 0, 'created_by' => 7,
			'created_at' => DeskLineStore::iso( self::$n ), 'emailed_at' => null, 'fb_state' => 'waiting', 'fb_id' => null, 'fb_number' => null, 'fb_client_id' => null, 'fb_note' => null, 'fb_at' => null, 'fb_tries' => 0, 'fb_checked' => 0,
			'approved_at' => null, 'fb_accept' => '',
		), $o['row'] ?? array() );
		DeskLineStore::$bodies[ $id ] = $o['sealed'] ?? DeskLineGate::seal( $body );
		return $id;
	}

	/** An invoice its customer was emailed. */
	public static function invoice( string $number = 'DESK-I-0304-AB2C', array $o = array() ): string {
		$o['row'] = array_merge( array( 'status' => 'emailed', 'emailed_at' => DeskLineStore::iso() ), $o['row'] ?? array() );
		return self::doc( $number, $o );
	}

	public static function pay( string $doc, int $cents, string $method = 'check', array $row = array(), string $check_no = '' ): string {
		self::$n++;
		$id = 'p_' . str_pad( (string) self::$n, 20, 'a', STR_PAD_LEFT );
		DeskLineStore::$pays[ $id ] = array_merge( array(
			'id' => $id, 'doc_id' => $doc, 'amount_cents' => $cents, 'paid_on' => '2026-03-04', 'method' => $method, 'sealed' => DeskLineGate::seal( array( 'check_no' => $check_no, 'note' => '', 'by_name' => 'Riley Devin' ) ),
			'created_by' => 8, 'created_at' => DeskLineStore::iso( self::$n ), 'void' => 0, 'fb_state' => 'waiting', 'fb_id' => null, 'fb_note' => null, 'fb_at' => null, 'fb_tries' => 0, 'fb_checked' => 0,
		), $row );
		return $id;
	}

	public static function row( string $id ): array { return DeskLineStore::$docs[ $id ] ?? DeskLineStore::$pays[ $id ]; }
	public static function state( string $id ): string { return (string) self::row( $id )['fb_state']; }
	public static function note( string $id ): string { return (string) self::row( $id )['fb_note']; }
	public static function code( string $id ): string { return (string) strstr( self::note( $id ) . ':', ':', true ); }
	public static function option( string $k ) { return $GLOBALS['zdz_test_options'][ $k ] ?? null; }

	/** The administrators' notes with this code. */
	public static function notes( string $code ): array {
		return array_values( array_filter( ZEST_Desk_Catchup::admin_notes(), static function ( $n ) use ( $code ) {
			return $code === $n['code'];
		} ) );
	}
}
