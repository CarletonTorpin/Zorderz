<?php
/**
 * Stand-ins for the tests of an estimate's lead, made on the desk or in Estimates: a CRM in memory that keeps how each
 * request ended (ZDZ_Test_DeskOld_Crm), the cron events (ZDZ_Test_DeskOld_Cron), and what every such test starts from.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/desk-old-stubs.php';

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( (string) $s ) ), '-' ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? ' checked="checked"' : ''; if ( $echo ) { echo $r; } return $r; }
}

$zdz_desklead_inc = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/estimate/includes/class-zest-';
foreach ( array( 'catalog', 'nutshell', 'doc-renderer', 'added-measurements', 'crm-lead-settings', 'crm-lead', 'desk-lead', 'estimate-lead', 'accept-crm' ) as $zdz_desklead_f ) {
	require_once $zdz_desklead_inc . $zdz_desklead_f . '.php';
}
unset( $zdz_desklead_inc, $zdz_desklead_f );

if ( ! class_exists( 'ZDZ_Test_DeskOld_Crm' ) ) {
	/**
	 * The CRM: contacts, leads and their notes. `lose` names methods whose next answer is lost after they were carried out;
	 * `dead` methods that are never carried out nor answered; `say` what is answered instead ( method => list of [ status, words ] ).
	 */
	final class ZDZ_Test_DeskOld_Crm {
		public $contacts  = array();
		public $leads     = array();
		public $pipelines = array();
		public $calls     = array();
		public $lose      = array();
		public $dead      = array();
		public $say       = array();
		/** @var callable|null runs before each request is carried out: ( method ) */
		public $on        = null;
		public $time      = 1767607200;
		private $next     = 500;

		public function is_configured(): bool {
			return true;
		}

		public function rpc_outcome( string $method, array $params = array(), int $timeout = 30 ): array {
			$this->calls[] = array( $method, $params, $timeout );
			if ( null !== $this->on ) {
				call_user_func( $this->on, $method );
			}
			$no            = array( 'ok' => false, 'result' => null, 'code' => 0, 'error' => '' );
			if ( in_array( $method, $this->dead, true ) || in_array( '*', $this->dead, true ) ) {
				return $no;
			}
			if ( ! empty( $this->say[ $method ] ) ) {
				list( $code, $words ) = array_shift( $this->say[ $method ] );
				return array( 'code' => $code, 'error' => $words ) + $no;
			}
			$r = $this->run( $method, $params );
			$k = array_search( $method, $this->lose, true );
			if ( false !== $k ) {
				unset( $this->lose[ $k ] );
				return $no;
			}
			return array( 'ok' => null !== $r, 'result' => $r, 'code' => 200, 'error' => null === $r ? 'not found' : '' );
		}

		private function run( string $method, array $p ) {
			switch ( $method ) {
				case 'searchByEmail':
					return array( 'contacts' => array_values( array_filter( $this->contacts, static function ( $c ) use ( $p ) {
						return ( $c['email'][0]['address'] ?? '' ) === $p['emailAddressString'];
					} ) ) );
				case 'searchContacts':
					$out = array();
					foreach ( $this->contacts as $id => $c ) {
						if ( false !== stripos( self::called( $c ), $p['string'] ) && count( $out ) < $p['limit'] ) {
							$out[] = array( 'stub' => true, 'id' => $id, 'name' => self::called( $c ) );
						}
					}
					return $out;
				case 'getContact':
					return $this->contacts[ $p['contactId'] ] ?? null;
				case 'newContact':
					return $this->contacts[ ++$this->next ] = array( 'id' => $this->next, 'notes' => array() ) + $p['contact'];
				case 'findStagesets':
					return $this->pipelines;
				case 'newLead':
					return is_array( $p['lead'] ?? null ) ? $this->lead( $p['lead'] ) : null;   // only in its envelope
				case 'newNote':
					$to = 'Leads' === $p['entity']['entityType'] ? 'leads' : 'contacts';
					if ( ! isset( $this->{$to}[ $p['entity']['id'] ] ) ) {
						return null;
					}
					$this->{$to}[ $p['entity']['id'] ]['notes'][] = array( 'body' => $p['note'] );
					return array( 'id' => ++$this->next );
				case 'findLeads':
					$out = array();
					foreach ( array_reverse( $this->leads, true ) as $id => $l ) {
						if ( ( $l['contacts'][0]['id'] ?? 0 ) === $p['query']['contactId'] ) {
							$out[] = array( 'id' => $id ) + ( empty( $p['stubResponses'] ) ? $l : array() );
						}
					}
					return $out;
				case 'getLead':
					return $this->leads[ $p['leadId'] ] ?? null;
				case 'editLead':
					$l = $this->leads[ $p['leadId'] ] ?? null;
					if ( null === $l || $l['rev'] !== $p['rev'] ) {
						return null;
					}
					$this->leads[ $p['leadId'] ] = array( 'rev' => (string) ( (int) $l['rev'] + 1 ), 'customFields' => ( $p['lead']['customFields'] ?? array() ) + $l['customFields'] ) + array_intersect_key( $p['lead'], array( 'milestone' => 1 ) ) + $l;
					return array( 'id' => $p['leadId'] );
			}
			return null;
		}

		/** A contact's name. */
		private static function called( array $c ): string {
			return trim( ( $c['name']['givenName'] ?? '' ) . ' ' . ( $c['name']['familyName'] ?? '' ) );
		}

		/** What Estimates' other notes ask of the CRM client: a lead read whole, and a note on one. */
		public function read_lead( int $id ): ?array {
			$r = $this->rpc_outcome( 'getLead', array( 'leadId' => $id ) );
			return $r['ok'] ? $r['result'] : null;
		}

		public function add_note( array $note ) {
			return $this->rpc_outcome( 'newNote', $note )['result'];
		}

		/** A lead as the CRM keeps one. */
		public function lead( array $fields ): array {
			$id = ++$this->next;
			return $this->leads[ $id ] = array( 'id' => $id ) + $fields + array( 'customFields' => array(), 'notes' => array(), 'rev' => '1', 'createdTime' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $this->time ) );
		}

		public function asked( string $method ): int {
			return count( array_keys( array_column( $this->calls, 0 ), $method, true ) );
		}

		/** What the n-th request of a method sent. */
		public function sent( string $method, int $n = 0 ): array {
			return array_values( array_filter( $this->calls, static function ( $c ) use ( $method ) {
				return $method === $c[0];
			} ) )[ $n ][1] ?? array();
		}

		/** The words of every note on a lead. */
		public function notes( int $lead ): array {
			return array_column( $this->leads[ $lead ]['notes'], 'body' );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskOld_Cron' ) ) {
	/** The cron events: hook => times. */
	final class ZDZ_Test_DeskOld_Cron {
		public $events = array();

		public function __invoke( string $do, string $hook, int $at ): int {
			$have = $this->events[ $hook ] ?? array();
			switch ( $do ) {
				case 'next':
					return $have ? min( $have ) : 0;
				case 'once':
				case 'every':
					$this->events[ $hook ][] = $at;
					return 1;
				case 'drop':
					$this->events[ $hook ] = array_values( array_diff( $have, array( $at ) ) );
					return 1;
			}
			unset( $this->events[ $hook ] );
			return count( $have );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskOld_LeadCase' ) ) {
	/** What the tests of an estimate's lead start from: the desk's leads wanted, a CRM in memory, a clock that stands still. */
	abstract class ZDZ_Test_DeskOld_LeadCase extends ZDZ_Test_DeskOld_Case {

		/** @var ZDZ_Test_DeskOld_Crm */
		protected $crm;
		/** @var ZDZ_Test_DeskOld_Cron */
		protected $cron;
		protected $time = 1767607200;   // 2026-01-05 10:00 UTC
		/** @var array[] [ code, number, words ] an administrator was told */
		protected $told = array();
		private $made   = 0;

		protected function setUp(): void {
			parent::setUp();
			ZDZ_Item_Engine::flush();
			$this->crm                       = new ZDZ_Test_DeskOld_Crm();
			$this->cron                      = new ZDZ_Test_DeskOld_Cron();
			ZEST_Nutshell::$test_client      = $this->crm;
			ZEST_Crm_Lead::$pause            = static function () {};
			ZEST_Desk_Lead::$cron            = $this->cron;
			ZEST_Desk_Lead::$billing         = true;
			ZEST_Desk_Lead::$clock           = function () {
				return (float) $this->time;
			};
			ZEST_Desk_Lead::$request_start   = null;
			ZEST_Desk_Lead::$told            = function ( $code, $num, $words ) {
				$this->told[] = array( $code, $num, $words );
			};
			$this->wants( true );
		}

		/** The business's catalog: item id => its name; the first item also answers to $aliases. */
		protected function catalog( array $items, array $aliases = array() ): void {
			$class = new ReflectionClass( 'ZDZ_Item_Engine' );
			$made  = $class->getMethod( 'hydrate' );
			$made->setAccessible( true );
			$all = array();
			foreach ( $items as $id => $name ) {
				$all[ $id ] = $made->invoke( null, array(
					'id' => $id, 'type' => 'product', 'subtype' => '', 'display_name' => $name, 'aliases' => json_encode( $all ? array() : $aliases ), 'negative_aliases' => '[]', 'attributes' => '{}', 'sellable' => 'standalone',
					'consumes' => '{}', 'pricing_scheme_id' => '', 'rules' => '[]', 'external_refs' => '{}', 'unit_noun_singular' => '', 'unit_noun_plural' => '', 'parent_item_id' => '', 'match_priority' => 50,
					'countable' => 1, 'active' => 1, 'sort_order' => 0,
				) );
			}
			foreach ( array( 'items_cache' => $all, 'alias_index' => null ) as $k => $v ) {
				$p = $class->getProperty( $k );
				$p->setAccessible( true );
				$p->setValue( null, $v );
			}
		}

		protected function tearDown(): void {
			ZDZ_Item_Engine::flush();
			if ( class_exists( 'ZEST_Desk_Lead' ) ) {
				ZEST_Nutshell::$test_client = null;
				ZEST_Crm_Lead::$pause       = null;
				foreach ( array( 'cron', 'billing', 'clock', 'request_start', 'told' ) as $s ) {
					ZEST_Desk_Lead::${$s} = null;
				}
				ZEST_Estimate_Lead::$privacy = 'ZEST_Privacy_View';
				ZEST_Billing_Doc::$account   = null;
				ZEST_Billing_Doc::$transport = null;
			}
			parent::tearDown();
		}

		/** Estimates' table as it is where nothing gave it the mark of a test estimate. */
		protected function without_test_mark(): void {
			if ( in_array( 'pv_test', $this->db->columns( 'wp_zest_estimates' ), true ) ) {
				$this->db->query( 'ALTER TABLE wp_zest_estimates DROP COLUMN pv_test' );
			}
		}

		/** What an administrator chose. The CRM mappings answer it, as they do on a site. */
		protected function wants( bool $desk, array $names = array() ): void {
			$GLOBALS['zdz_test_options']['zest_crm_lead']     = array( 'desk' => $desk ? 1 : 0 ) + $names;
			$GLOBALS['zdz_test_filters']['zdz_crm_mappings'] = array( 'ZEST_Crm_Lead_Settings', 'mappings' );
		}

		protected function passes( int $seconds ): void {
			$this->time      += $seconds;
			$this->crm->time = $this->time;
		}

		/** An estimate made on the desk, as the store holds it: [ row, body ]. */
		protected function desk_estimate( array $body = array(), array $row = array() ): array {
			$k      = chr( ord( 'A' ) + $this->made++ );
			$number = 'DESK-E-0105-' . $k . 'BCD';
			$body  += array(
				'v'        => 1, 'kind' => 'estimate', 'number' => $number, 'issued' => '2026-01-05',
				'customer' => array( 'name' => 'Morgan Example', 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com', 'phone' => '(555) 555-0101', 'street' => '1 First Street', 'city' => 'Springfield', 'state' => 'ST', 'zip' => '00001' ),
				'lines'    => array(
					array( 'name' => 'Location', 'description' => 'Springfield - (AA)', 'qty' => '1', 'rate_cents' => 0 ),
					array( 'name' => 'Widget', 'description' => 'Blue, 12x24', 'qty' => '2', 'rate_cents' => 11100 ),
				),
				'notes'    => '', 'terms' => '', 'made_by' => array( 'id' => self::ALEX, 'name' => 'Person 81' ), 'for' => array( 'uid' => self::ALEX ),
			);
			$id                       = 'd_' . str_repeat( strtolower( $k ), 20 );
			$this->store->docs[ $id ] = $row + array(
				'id' => $id, 'kind' => 'estimate', 'number' => $number, 'version' => 1, 'status' => 'draft', 'total_cents' => 22200, 'paid_cents' => 0, 'label' => ZEST_Docs_Gate::seal( array( 'name' => 'Morgan Example' ) ),
				'body' => ZEST_Docs_Gate::seal( $body ), 'created_by' => self::ALEX, 'created_at' => '2026-01-05T10:00:00Z', 'fb_state' => 'waiting', 'fb_id' => '', 'fb_number' => '', 'fb_client_id' => '', 'fb_note' => '',
				'fb_at' => '', 'fb_tries' => 0, 'fb_checked' => 0, 'emailed_at' => '', 'emailed_count' => 0, 'approved_at' => '', 'fb_accept' => '',
			);
			return array( array_diff_key( $this->store->docs[ $id ], array( 'body' => 1 ) ), $body );
		}

		/** One that was just emailed for the first time: its id. */
		protected function emailed( array $body = array(), array $row = array() ): string {
			list( $r, $b ) = $this->desk_estimate( $body, $row );
			ZEST_Desk_Lead::queue_first_email( $r, $b, self::ALEX );
			return $r['id'];
		}

		/** The billing system has it now: its row is there, and it is handed on. The row's id. */
		protected function billed( string $id, string $billing_id = '901', string $number = '1042', array $row = array() ): int {
			$rid                      = $this->estimate( $row + array( 'billing_doc_id' => $billing_id, 'billing_doc_num' => $number, 'salesperson' => 'AA' ) );
			$this->store->docs[ $id ] = array( 'fb_state' => 'done', 'fb_id' => $billing_id, 'fb_number' => $number, 'fb_at' => gmdate( 'Y-m-d\TH:i:s\Z', $this->time ) ) + $this->store->docs[ $id ];
			$this->hand_on( $id, $rid );
			return $rid;
		}

		protected function hand_on( string $id, int $rid, string $total = '' ): void {
			$d = $this->store->docs[ $id ];
			ZEST_Desk_Lead::after_row( $id, $d['number'], $d['fb_id'], $d['fb_number'], $rid, (array) ZEST_Docs_Gate::unseal( $d['body'] ), $total );
		}

		/** Its marker, or null. */
		protected function mark( string $id ): ?array {
			$v = $this->db->option( ZEST_Desk_Lead::MARK . $id );
			return null === $v ? null : json_decode( $v, true );
		}

		/** The worker, at each of these moments (seconds after the one before); the last run's counts. */
		protected function work( int ...$after ): array {
			$out = array();
			foreach ( $after ? $after : array( 0 ) as $s ) {
				$this->passes( $s );
				$out = ZEST_Desk_Lead::run();
			}
			return $out;
		}

		/** The lead ids on the CRM. */
		protected function leads(): array {
			return array_keys( $this->crm->leads );
		}
	}
}
