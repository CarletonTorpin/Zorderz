<?php
/**
 * Stand-ins for the tests of an app's questions to the Ai (ZDZ_LLM_Road, ZDZ_LLM_Meter, ZDZ_LLM_Cover).
 *
 * The coder, the router, the ledger and the gateway client are the real ones. Only the two providers are scripted: the
 * router's (ZDZ_LLM_Fake) and the gateway's HTTP answers. habit() is a model that writes the codes it was given back
 * the way models do: repeated, dropped, translated, broken over a line.
 *
 * Every person, place and product here is made up.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/privacy-stubs.php';
require_once dirname( __DIR__ ) . '/llm-test-doubles.php';

$zdz_road_root = dirname( __DIR__, 3 );
require_once $zdz_road_root . '/zorderz/inc/class-zdz-sealed.php';
require_once $zdz_road_root . '/zorderz/inc/class-zdz-ask-context.php';
require_once $zdz_road_root . '/zorderz/inc/class-zdz-private.php';
unset( $zdz_road_root );

if ( ! class_exists( 'Zdz_Road_Wpdb' ) ) {
	/** The router's in-memory ledger, plus the one lookup the coder makes: a customer's name by id. */
	class Zdz_Road_Wpdb extends Zdz_Test_Wpdb {
		/** @var array<int,string> */
		public $customers = array();
		public function esc_like( $s ) { return $s; }
		public function get_col( $q ) { return array(); }
		public function suppress_errors( $on = true ) { return false; }
		public function get_var( $q ) {
			if ( preg_match( '/SELECT customer_name FROM \S+ WHERE customer_id = (\d+)/', (string) $q, $m ) ) {
				return $this->customers[ (int) $m[1] ] ?? null;
			}
			return parent::get_var( $q );
		}
	}
}

if ( ! class_exists( 'Zdz_Road_Gateway' ) ) {
	/** The real gateway client with its HTTP answers scripted: [ status, body ], a WP_Error, or fn( request body ) giving one. */
	class Zdz_Road_Gateway extends ZDZ_Core_Poe {
		public $script = array();
		public $sent   = array();
		public $waits  = array();
		protected function post( array $body, int $budget_s = 0 ): array {
			$this->sent[]  = $body;
			$this->waits[] = $budget_s;
			$next          = array_shift( $this->script );
			if ( is_callable( $next ) ) {
				$next = $next( $body );
			}
			if ( $next instanceof WP_Error ) {
				return array( 0, '', $next );
			}
			return is_array( $next ) ? array( (int) $next[0], (string) $next[1], null ) : array( 500, '', null );
		}
		/** A good answer. */
		public static function ok( string $text, array $usage = array(), string $finish = 'stop' ): array {
			$b = array( 'choices' => array( array( 'message' => array( 'content' => $text ), 'finish_reason' => $finish ) ) );
			return array( 200, (string) json_encode( $usage ? $b + array( 'usage' => $usage ) : $b, JSON_UNESCAPED_UNICODE ) );
		}
	}
}

if ( ! class_exists( 'Zdz_Road_Case' ) ) {
	/** A site whose coder knows two customers, with a router and a gateway a test sets up. */
	abstract class Zdz_Road_Case extends PHPUnit\Framework\TestCase {

		const PRIMARY   = 'example-large-1';
		const GATEWAY   = 'example-gateway-1';
		const CUSTOMERS = array( 902 => 'Alex Example', 907 => 'Jordan Sample' );
		const KEPT      = array( 'wpdb', 'zdz_test_options', 'zdz_test_user_roles', 'zdz_test_user_names', 'zdz_test_user_caps', 'zdz_test_user_meta', 'zdz_test_current_user', 'zdz_test_filters', 'zdz_test_transients' );

		/** @var Zdz_Road_Wpdb */
		protected $db;
		/** @var ZDZ_Private */
		protected $coder;
		/** @var Zdz_Test_Router */
		protected $router;
		/** @var Zdz_Road_Gateway */
		protected $gw;
		private $was = array();

		protected function setUp(): void {
			foreach ( self::KEPT as $g ) {
				$this->was[ $g ] = $GLOBALS[ $g ] ?? null;
				$GLOBALS[ $g ]   = array();
			}
			$this->db                         = new Zdz_Road_Wpdb();
			$GLOBALS['wpdb']                  = $this->db;
			$GLOBALS['zdz_test_current_user'] = 0;
			$GLOBALS['zdz_test_options']      = array( 'zdz_llm_ledger_db' => ZDZ_LLM_Ledger::DB_VERSION );
			ZDZ_Private::flush_lists();
			ZDZ_Sealed::flush_lists();
			ZDZ_LLM_Ledger::forget();
			$this->coder              = $this->a_coder( self::CUSTOMERS );
			$this->router             = new Zdz_Test_Router();
			$this->router->clock      = microtime( true );
			$this->router->test_coder = $this->coder;
			$r                        = $this->router;
			$this->gw                 = new Zdz_Road_Gateway( 'example-key', self::GATEWAY );
			$gw                       = $this->gw;
			ZDZ_LLM_Road::$coder      = $this->coder;
			ZDZ_LLM_Road::$router     = static function ( $role, $req, $ctx ) use ( $r ) { return $r->handle( $role, $req, $ctx ); };
			ZDZ_LLM_Road::$gateway    = static function () use ( $gw ) { return $gw; };
			$this->provider( array() );
		}

		protected function tearDown(): void {
			ZDZ_LLM_Road::$coder   = null;
			ZDZ_LLM_Road::$router  = null;
			ZDZ_LLM_Road::$gateway = null;
			foreach ( $this->was as $g => $v ) {
				if ( null === $v ) {
					unset( $GLOBALS[ $g ] );
				} else {
					$GLOBALS[ $g ] = $v;
				}
			}
			ZDZ_Private::flush_lists();
			ZDZ_Sealed::flush_lists();
			ZDZ_LLM_Ledger::forget();
		}

		/** The real coder, told which customers the site has. */
		private function a_coder( array $customers ): ZDZ_Private {
			static $made = 0;
			$this->db->customers = $customers;
			$idx                 = array( 'ledger' => array(), 'other' => array(), 'surname' => array(), 'team' => array(), 'first' => array() );
			foreach ( $customers as $id => $name ) {
				$k                             = ZDZ_Private::norm( $name );
				$w                             = explode( ' ', $k );
				$idx['ledger'][ $k ]           = (int) $id;
				$idx['surname'][ end( $w ) ]   = true;
				$idx['first'][ $w[0] ]         = true;
			}
			$made++;
			$at    = 'zdz_road_names_' . $made;
			$coder = ZDZ_Private::for( 'road-' . $made, array(
				'table_exists' => static function ( $t ) { return 'wp_zana_ledger_invoices' === $t; },
				'team'         => static function () { return array(); },
				'index'        => $at,
			) );
			$sig = new ReflectionMethod( 'ZDZ_Private', 'ledger_signature' );
			$sig->setAccessible( true );
			$GLOBALS['zdz_test_transients'][ $at ] = $idx + array( 'sig' => $sig->invoke( $coder ) );
			$coder->new_request();
			return $coder;
		}

		/** Set the router up: a model, its key and workspace, its prices, a budget. */
		protected function with_router( float $budget = 10 ): void {
			$GLOBALS['zdz_test_options'] = array(
				'zdz_model_slot_llm_primary'      => self::PRIMARY,
				'zdz_llm_model_prices'            => array( self::PRIMARY => array( 3, 3.75, 6, 0.3, 15 ) ),
				'zdz_llm_budgets'                 => array( 'app' => $budget, 'all' => $budget ),
				'zdz_core_anthropic_api_key'      => 'example-key',
				'zdz_core_anthropic_workspace_id' => 'example-workspace',
			) + $GLOBALS['zdz_test_options'];
		}

		/** Script the router's provider. */
		protected function provider( array $answers ): ZDZ_LLM_Fake {
			$r = $this->router;
			return $this->router->fake = new ZDZ_LLM_Fake( $answers, array(), static function ( $s ) use ( $r ) { $r->clock += $s; } );
		}

		/** Every word the router's provider was sent. */
		protected static function words_of( array $neutral ): string {
			$out = is_array( $neutral['system'] ?? '' ) ? implode( '', array_column( $neutral['system'], 'text' ) ) : (string) ( $neutral['system'] ?? '' );
			foreach ( $neutral['messages'] as $m ) {
				$out .= "\n" . implode( '', array_map( static function ( $p ) { return (string) ( $p['text'] ?? '' ); }, (array) $m['content'] ) );
			}
			return $out;
		}

		/** Every word the gateway was sent. */
		protected static function words_at_gateway( array $body ): string {
			$out = '';
			foreach ( $body['messages'] as $m ) {
				$out .= "\n" . ( is_string( $m['content'] ) ? $m['content'] : implode( '', array_column( $m['content'], 'text' ) ) );
			}
			return $out;
		}

		protected function rows(): array {
			return $this->db->rows( 'zdz_llm_ledger' );
		}

		/** A model with a habit: how it writes a code it was given. */
		public static function habit( string $how, string $code ): string {
			switch ( $how ) {
				case 'repeats':
					return $code . ' ' . $code;
				case 'drops':
					return '';
				case 'translates':
					return str_replace( 'private', 'privado', $code );
				case 'splits':
					return preg_match( '/^\[private (\d+)\]$/', $code, $m ) ? "[private\n" . $m[1] . ']' : mb_substr( $code, 0, 6, 'UTF-8' ) . "\n" . mb_substr( $code, 6, null, 'UTF-8' );
				case 'shouts':
					return mb_strtoupper( $code, 'UTF-8' );
				case 'other brackets':
					return strtr( $code, array( '⟦' => '[[', '⟧' => ']]' ) );
			}
			return $code;
		}
	}
}
