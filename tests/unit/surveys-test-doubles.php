<?php
/**
 * Stand-ins shared by the Surveys tests: the survey tables in memory with MySQL named locks, a mail hand-off
 * that records what left, a CRM that keeps its notes, and the two read verbs the site's own copies answer
 * through. (The billing system and its clock are in support/surveys-billing-world.php.)
 *
 * Made-up data; nothing is sent anywhere and nothing sleeps.
 *
 * @package Zorderz\Tests
 */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( ...$a ) { return true; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $v ) {
		if ( is_string( $v ) ) {
			$u = @unserialize( $v, array( 'allowed_classes' => false ) );   // sentinel:allow the test stand-in for WordPress's maybe_unserialize(); no objects
			if ( false !== $u || 'b:0;' === $v ) {
				return $u;
			}
		}
		return $v;
	}
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $ts = null ) { return gmdate( $f, null === $ts ? time() : (int) $ts ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return (string) $s; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() { return sprintf( '%08x-0000-4000-8000-000000000000', random_int( 0, 0x7fffffff ) ); }
}
if ( ! function_exists( 'zsv_usage' ) ) {
	function zsv_usage( string $key, $ref = 0, array $opts = array() ): void { $GLOBALS['zsv210_usage'][] = array( $key, (int) $ref ); }
}

/** The app's classes, in the order the app loads them (those that exist). */
function zsv220_load( array $names ): void {
	$inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/surveys/includes/';
	foreach ( $names as $n ) {
		require_once $inc . 'class-zsv-' . $n . '.php';
	}
}

/**
 * The survey tables in memory. A lock belongs to a worker ($proc): one held by another worker is not
 * granted (no waiting is modelled). Each query the app makes on these tables is answered by what it
 * asks for; an unknown one is kept in $unknown so a test can say there was none.
 */
if ( ! class_exists( 'ZSV220_DB' ) ) {
	class ZSV220_DB {
		public $prefix      = 'wp_';
		public $options     = 'wp_options';
		public $last_error  = '';
		public $insert_id   = 0;
		public $rows        = array();   // follow-ups: id => row
		public $batches     = array();   // id => row
		public $memory      = array();   // invoice id => disposition
		public $memory_writes = array(); // [ invoice id, disposition ], in order
		public $locks       = array();
		public $proc        = 'A';
		public $no_answer   = array();   // lock-name prefixes the database does not answer
		public $lock_asks   = array();
		public $broken      = array();   // parts of a query that fail: the read answers nothing and an error
		public $meanwhile   = null;      // runs once, right after the first whole-row read
		public $fail_writes = 0;
		public $insert_fails = 0;         // so many new follow-ups the table does not take
		public $unknown     = array();

		public function prepare( $q, ...$a ) {
			if ( 1 === count( $a ) && is_array( $a[0] ) ) {
				$a = $a[0];
			}
			return array( 'q' => $q, 'a' => array_values( $a ) );
		}

		private static function parts( $p ): array {
			return is_array( $p ) ? array( (string) $p['q'], (array) $p['a'] ) : array( (string) $p, array() );
		}

		private function is_broken( string $q ): bool {
			$this->last_error = '';
			foreach ( $this->broken as $part ) {
				if ( false !== strpos( $q, $part ) ) {
					$this->last_error = 'the table could not be read';
					return true;
				}
			}
			return false;
		}

		public function get_var( $p ) {
			list( $q, $a ) = self::parts( $p );
			if ( false !== strpos( $q, 'GET_LOCK(' ) ) {
				$name              = (string) $a[0];
				$this->lock_asks[] = $name;
				foreach ( $this->no_answer as $prefix ) {
					if ( 0 === strpos( $name, $prefix ) ) {
						return null;
					}
				}
				$owner = $this->locks[ $name ] ?? null;
				if ( null !== $owner && $owner !== $this->proc ) {
					return '0';
				}
				$this->locks[ $name ] = $this->proc;
				return '1';
			}
			if ( false !== strpos( $q, 'RELEASE_LOCK(' ) ) {
				return (string) $this->release( (string) $a[0] );
			}
			if ( $this->is_broken( $q ) ) {
				return null;
			}
			if ( false !== strpos( $q, 'SELECT option_value FROM' ) ) {
				$n = (string) $a[0];
				return array_key_exists( $n, (array) ( $GLOBALS['zdz_test_options'] ?? array() ) ) ? serialize( $GLOBALS['zdz_test_options'][ $n ] ) : null;
			}
			if ( false !== strpos( $q, 'SELECT crm_status FROM' ) ) {
				return $this->rows[ (int) $a[0] ]['crm_status'] ?? null;
			}
			$this->unknown[] = $q;
			return null;
		}

		private function release( string $name ): int {
			if ( ( $this->locks[ $name ] ?? null ) === $this->proc ) {
				unset( $this->locks[ $name ] );
				return 1;
			}
			return 0;
		}

		public function get_row( $p, $out = null ) {
			list( $q, $a ) = self::parts( $p );
			if ( $this->is_broken( $q ) ) {
				return null;
			}
			$id = (int) ( $a[0] ?? 0 );
			if ( false !== strpos( $q, 'SELECT email_sent_at, email_send_log' ) ) {
				return isset( $this->rows[ $id ] ) ? array( 'email_sent_at' => $this->rows[ $id ]['email_sent_at'], 'email_send_log' => $this->rows[ $id ]['email_send_log'] ) : null;
			}
			$row = $this->rows[ $id ] ?? null;
			if ( $this->meanwhile ) {
				$f               = $this->meanwhile;
				$this->meanwhile = null;
				$f();
			}
			return $row;
		}

		public function get_results( $p, $out = null ) {
			list( $q, $a ) = self::parts( $p );
			if ( $this->is_broken( $q ) ) {
				return array();
			}
			$rows = array_values( $this->rows );
			if ( false !== strpos( $q, 'SELECT permanent, created_at FROM wp_zdz_survey_exclusions' ) ) {
				return array();   // the list of people left out is tested on a real database (SurveysPeopleTest)
			}
			if ( false !== strpos( $q, 'FROM wp_zdz_survey_leads WHERE email IN (' ) ) {
				return array_values( array_filter( $rows, static function ( $r ) use ( $a ) { return in_array( strtolower( (string) $r['email'] ), $a, true ); } ) );
			}
			if ( false !== strpos( $q, 'SELECT invoice_id, disposition FROM' ) ) {
				$hit = array();
				foreach ( $a as $id ) {
					if ( isset( $this->memory[ (int) $id ] ) ) {
						$hit[] = array( 'invoice_id' => (string) $id, 'disposition' => $this->memory[ (int) $id ] );
					}
				}
				return $hit;
			}
			if ( false !== strpos( $q, 'WHERE email_sent_at >= %s' ) ) {   // e-mailed inside the window, by row time, send log or number
				$since = (string) array_shift( $a );
				$ids   = array_map( 'intval', $a );
				return array_values( array_filter( $rows, static function ( $r ) use ( $since, $ids ) {
					$at = (string) ( $r['email_sent_at'] ?? '' );
					return $at >= $since || ( $at < '1970-01-02' && '' !== (string) ( $r['email_send_log'] ?? '' ) ) || in_array( (int) $r['id'], $ids, true );
				} ) );
			}
			if ( false !== strpos( $q, 'WHERE operator_status IN (%s, %s)' ) ) {
				$hit = array_filter( $rows, static function ( $r ) use ( $a ) {
					return in_array( $r['operator_status'], array( $a[0], $a[1] ), true ) && null === $r['email_sent_at'] && empty( $r['review_left'] )
						&& ! in_array( strtolower( (string) $r['crm_status'] ), array( 'won', 'lost', 'cancelled', 'canceled', 'deleted' ), true );
				} );
				return array_slice( array_values( $hit ), 0, (int) $a[2] );
			}
			if ( false !== strpos( $q, 'WHERE id IN (' ) ) {
				$ids = array_map( 'intval', $a );
				return array_values( array_filter( $rows, static function ( $r ) use ( $ids ) { return in_array( (int) $r['id'], $ids, true ); } ) );
			}
			if ( false !== strpos( $q, 'WHERE email_sent_at IS NOT NULL ORDER BY email_sent_at DESC' ) ) {
				$hit = array_filter( $rows, static function ( $r ) { return null !== $r['email_sent_at']; } );
				usort( $hit, static function ( $x, $y ) { return strcmp( (string) $y['email_sent_at'], (string) $x['email_sent_at'] ); } );
				return array_slice( $hit, 0, (int) $a[0] );
			}
			if ( false !== strpos( $q, 'ORDER BY created_at DESC LIMIT 30' ) ) {
				return array_slice( $rows, 0, 30 );
			}
			$this->unknown[] = $q;
			return array();
		}

		public function query( $p ) {
			list( $q, $a ) = self::parts( $p );
			if ( false !== strpos( $q, 'RELEASE_LOCK(' ) ) {
				return $this->release( (string) $a[0] );
			}
			if ( false !== strpos( $q, 'INSERT INTO wp_zdz_survey_invoice_memory' ) ) {
				$this->memory[ (int) $a[0] ] = (string) $a[1];
				$this->memory_writes[]       = array( (int) $a[0], (string) $a[1] );
				return 1;
			}
			if ( false !== strpos( $q, 'DELETE FROM wp_zdz_survey_invoice_memory WHERE disposition =' ) ) {
				$n            = count( $this->memory );
				$this->memory = array_diff( $this->memory, array( (string) ( $a[0] ?? '' ) ) );
				return $n - count( $this->memory );
			}
			$this->unknown[] = $q;
			return 1;
		}

		public function insert( $table, $data, $fmt = null ) {
			$to = 'wp_zdz_survey_batches' === $table ? 'batches' : 'rows';
			if ( 'rows' === $to && $this->insert_fails > 0 ) {
				$this->insert_fails--;
				$this->insert_id = 0;
				return false;
			}
			$this->insert_id = $this->$to ? max( array_keys( $this->$to ) ) + 1 : 1;
			$blank           = 'rows' === $to
				? array( 'email_sent_at' => null, 'email_send_log' => null, 'crm_status' => null, 'review_left' => 0, 'operator_notes' => null, 'created_at' => gmdate( 'Y-m-d H:i:s' ) )
				: array();
			$this->{$to}[ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data + $blank;
			return 1;
		}

		public function update( $table, $data, $where, $f = null, $wf = null ) {
			$id = (int) ( $where['id'] ?? 0 );
			$to = 'wp_zdz_survey_batches' === $table ? 'batches' : 'rows';
			if ( isset( $data['email_sent_at'] ) && $this->fail_writes > 0 ) {
				$this->fail_writes--;
				return false;
			}
			if ( ! isset( $this->$to[ $id ] ) ) {
				return 0;
			}
			$this->{$to}[ $id ] = array_merge( $this->{$to}[ $id ], $data );
			return 1;
		}
	}
}

/** A CRM that opens the leads it is asked for, closes what it is asked to close and keeps the notes it is given. */
if ( ! class_exists( 'ZSV220_CRM' ) ) {
	class ZSV220_CRM {
		public $notes   = array();   // crm lead id => [ body, … ]
		public $closed  = array();
		public $created = array();   // the leads opened, in order
		public $users   = 0;         // how often the people were looked up
		public $users_answer = array( array( 'id' => 71 ) );   // null: the CRM does not answer
		public $create  = null;      // callable( payload ) in place of opening one
		public $contacts = array();  // address => contact id => its tags, as the CRM gives them
		public $made    = array();   // the contacts made, in order
		public $asked   = array();   // the contact questions, in order: 'search <address>', 'contact <id>'
		public $on_ask  = null;      // callable( question ) in place of the answer; what it gives back is the answer unless it is 'world'
		public function resolve_won_outcome() { return array( 'id' => 5, 'name' => 'Won' ); }
		public function close_lead_by_outcome( $lead_id, $outcome_id, $note = '' ) {
			$this->closed[ (int) $lead_id ] = true;
			return array( 'closed' => true, 'verified' => true, 'status' => 1 );
		}
		public function add_note( $a ) {
			$this->notes[ (int) $a['entity']['id'] ][] = (string) $a['note']['body'];
			return array( 'id' => 1 );
		}
		public function get_activities( $q ) { return array(); }
		public function get_lead( $id, $rev = '0' ) { return array( 'status' => empty( $this->closed[ (int) $id ] ) ? 0 : 1 ); }
		public function rpc_call( $method, $params = array() ) {
			if ( 'findUsers' === $method ) {
				$this->users++;
				return $this->users_answer;
			}
			if ( 'newContact' === $method ) {
				$this->made[] = $params['contact'];
				return array( 'id' => 700 + count( $this->made ) );
			}
			if ( 'searchContacts' === $method || 'findStagesets' === $method ) {
				return array();
			}
			$q             = 'searchByEmail' === $method ? 'search ' . strtolower( $params['emailAddressString'] ) : 'contact ' . $params['contactId'];
			$this->asked[] = $q;
			$a             = $this->on_ask ? call_user_func( $this->on_ask, $q ) : 'world';
			if ( 'world' !== $a ) {
				return $a;
			}
			$found = $this->contacts[ substr( $q, 7 ) ] ?? array();
			if ( 'searchByEmail' === $method ) {
				return array( 'contacts' => array_map( static function ( $id ) { return array( 'stub' => true, 'id' => $id, 'entityType' => 'Contacts' ); }, array_keys( $found ) ), 'accounts' => array() );
			}
			$tags = array_replace( array(), ...array_values( $this->contacts ) )[ $params['contactId'] ] ?? array();
			return array( 'id' => $params['contactId'], 'entityType' => 'Contacts', 'tags' => $tags );
		}
		public function create_lead( $payload ) {
			if ( $this->create ) {
				return call_user_func( $this->create, $payload );
			}
			$this->created[] = $payload['lead'];
			return array( 'id' => 9000 + count( $this->created ) );
		}
	}
}

/**
 * The two read verbs of the apps that keep the site's own copies, as those apps answer them: the paid invoices
 * (`invoices.paid_recent`) and the customers (`clients.contacts`). Their rows go on the platform's registry.
 */
if ( ! class_exists( 'ZSV220_Owners' ) ) {
	class ZSV220_Owners {
		public static $why       = '';        // why the invoice copy does not answer ('' = it does; 'stale' = with stale_ok it does)
		public static $caught_up = null;      // when it last caught up (unix)
		public static $longest   = 366;       // the most days it can be asked for
		public static $invoices  = array();   // id => invoice, as the billing system has them (paid ones)
		public static $contacts  = '';        // why the customer copy does not answer
		public static $swept     = null;      // its last whole pass (unix)
		public static $clients   = array();   // id => row
		public static $asked     = array();   // [ verb, args ] in order
		public static $gone      = array();   // verbs nobody publishes
		public static $throws    = false;

		public static function reset(): void {
			self::$why       = 'off';
			self::$caught_up = null;
			self::$longest   = 366;
			self::$invoices  = array();
			self::$contacts  = 'not ready';
			self::$swept     = null;
			self::$clients   = array();
			self::$asked     = array();
			self::$gone      = array();
			self::$throws    = false;
		}

		public static function register( $caps ) {
			$row  = array( 'app' => 'surveys', 'needs_app' => true, 'tier' => 'staff', 'kiosk' => false, 'side_effect' => false );
			$caps = (array) $caps;
			$caps['invoices.paid_recent'] = $row + array( 'callback' => array( __CLASS__, 'paid' ) );
			$caps['clients.contacts']     = $row + array( 'callback' => array( __CLASS__, 'contacts' ) );
			return array_diff_key( $caps, array_flip( self::$gone ) );
		}

		/** The questions asked of one verb. */
		public static function asked( string $verb ): array {
			return array_values( array_map( static function ( $a ) { return $a[1]; }, array_filter( self::$asked, static function ( $a ) use ( $verb ) { return $verb === $a[0]; } ) ) );
		}

		public static function paid( $args ): array {
			self::$asked[] = array( 'invoices.paid_recent', array_intersect_key( $args, array( 'days' => 1, 'stale_ok' => 1 ) ) );
			if ( self::$throws ) {
				throw new RuntimeException( 'the copy could not be read' );
			}
			$days = (int) ( $args['days'] ?? 90 );
			if ( $days > self::$longest ) {
				return array( 'success' => false, 'reason' => 'too long', 'error' => 'x' );
			}
			if ( '' !== self::$why && ! ( 'stale' === self::$why && ! empty( $args['stale_ok'] ) ) ) {
				return array( 'success' => false, 'reason' => self::$why, 'error' => 'x' );
			}
			$from = gmdate( 'Y-m-d', time() - $days * 86400 );
			$keep = array_flip( array( 'id', 'invoiceid', 'invoice_number', 'customerid', 'create_date', 'status', 'v3_status', 'amount', 'outstanding', 'notes', 'terms', 'lines' ) );
			$out  = array();
			foreach ( self::$invoices as $i ) {
				if ( $i['create_date'] >= $from && 'paid' === $i['v3_status'] ) {
					$out[] = array_intersect_key( $i, $keep );
				}
			}
			usort( $out, static function ( $a, $b ) { return array( $b['create_date'], $b['invoiceid'] ) <=> array( $a['create_date'], $a['invoiceid'] ); } );
			return array( 'success' => true, 'verb' => 'invoices.paid_recent', 'from' => 'copy', 'days' => $days, 'count' => count( $out ), 'caught_up_at' => self::$caught_up, 'stale' => 'stale' === self::$why, 'invoices' => $out );
		}

		public static function contacts( $args ): array {
			self::$asked[] = array( 'clients.contacts', array( 'ids' => array_values( (array) ( $args['ids'] ?? array() ) ) ) );
			if ( in_array( self::$contacts, array( 'tier', 'privacy', 'kiosk', 'signed_out' ), true ) ) {
				return array( 'success' => false, 'denied' => true, 'reason' => self::$contacts );
			}
			if ( '' !== self::$contacts ) {
				return array( 'success' => false, 'reason' => self::$contacts, 'error' => 'x' );
			}
			$ids = (array) ( $args['ids'] ?? array() );
			if ( count( $ids ) > 500 ) {
				return array( 'success' => false, 'reason' => 'too many', 'error' => 'x' );
			}
			$has = array_intersect_key( self::$clients, array_flip( $ids ) );
			return array( 'success' => true, 'verb' => 'clients.contacts', 'from' => 'client copy', 'as_of' => time(), 'last_full' => self::$swept, 'count' => count( $has ), 'clients' => $has, 'missing' => array_values( array_diff( $ids, array_keys( $has ) ) ) );
		}

		/** A customer as the copy gives them. */
		public static function client( int $id, array $more = array() ): array {
			return $more + array(
				'fname' => 'Sam', 'lname' => 'Example', 'organization' => '', 'email' => "customer$id@example.com", 'mob_phone' => '555-0101', 'home_phone' => '', 'bus_phone' => '',
				'p_street' => '1 Main St', 'p_street2' => '', 'p_city' => 'Springfield', 'p_province' => '', 'p_code' => '', 'vis_state' => 0, 'street2_phone' => '',
			);
		}
	}
}
