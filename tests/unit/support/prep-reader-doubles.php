<?php
/**
 * Stand-ins for the tests of what Prep's reader sends to the Ai.
 *
 * The coder is the real one (ZDZ_Private), asked the way the router asks it, over a made-up list of customers; what is
 * checked is the text that would leave the site. The checks do not use the reader's own answer about itself:
 *
 *   sent()      the note as a model would receive it, codes left in
 *   breach()    the whole text, coded once with every rule on, against what is sent: only one listed thing, or a count
 *               and listed things in lower case, may be open that the reference seals
 *   off_list()  a word, a long number or an "@" outside the codes that is not on the lists
 *   leaks()     private words outside the codes
 *
 * Every person, place and product here is made up.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/privacy-stubs.php';
require_once dirname( __DIR__ ) . '/llm-test-doubles.php';
require_once __DIR__ . '/prep-internal-doubles.php';

$zprepai_root = dirname( __DIR__, 3 );
require_once $zprepai_root . '/zorderz/inc/class-zdz-sealed.php';
require_once $zprepai_root . '/zorderz/inc/class-zdz-ask-context.php';
require_once $zprepai_root . '/zorderz/inc/class-zdz-private.php';
require_once $zprepai_root . '/zorderz/inc/class-zdz-core-poe.php';
foreach ( array( 'parser', 'reader-words', 'reader-codes', 'reader-line', 'reader-guard', 'reader-cover', 'ai', 'gateway', 'reader-pack', 'ai-admin' ) as $zprepai_file ) {
	require_once $zprepai_root . '/zorderz-apps/apps/prep/includes/class-zprep-' . $zprepai_file . '.php';
}
// the headings the two apps share, as Prep's own entry file defines them
preg_match_all( "/define\( '(ZPREP_CONTRACT_[A-Z0-9_]+)', '([^']+)' \)/", (string) file_get_contents( $zprepai_root . '/zorderz-apps/apps/prep/app.php' ), $zprepai_m, PREG_SET_ORDER );
foreach ( $zprepai_m as $zprepai_d ) {
	defined( $zprepai_d[1] ) || define( $zprepai_d[1], $zprepai_d[2] );
}
if ( ! function_exists( 'zprep_contract_deprecated_aliases' ) ) {
	function zprep_contract_deprecated_aliases(): array { return array( 'meas' => array(), 'cut' => array() ); }
}
unset( $zprepai_root, $zprepai_file, $zprepai_m, $zprepai_d );

if ( ! class_exists( 'ZPrepAi_Wpdb' ) ) {
	/** The router's in-memory ledger, plus the sales ledger's one lookup the coder makes: a customer's name by id. */
	class ZPrepAi_Wpdb extends Zdz_Test_Wpdb {
		/** @var array<int,string> */
		public $customers = array();
		public function esc_like( $s ) { return $s; }
		public function get_col( $q ) { return array(); }
		public function get_row( $q, $how = null ) { return null; }
		public function get_results( $q, $how = null ) { return array(); }
		public function suppress_errors( $on = true ) { return false; }
		public function get_var( $q ) {
			if ( preg_match( '/SELECT customer_name FROM \S+ WHERE customer_id = (\d+)/', (string) $q, $m ) ) {
				return $this->customers[ (int) $m[1] ] ?? null;
			}
			return parent::get_var( $q );
		}
	}
}

if ( ! class_exists( 'ZPrepAi_Gateway' ) ) {
	/** The gateway client with a test's answers: each a text, a code word for a failure, or a callable given the messages. */
	class ZPrepAi_Gateway {
		public $script = array();
		public $calls  = array();
		/** @var callable|null called with the seconds an answer took. */
		public $tick = null;
		public function ask( array $messages, array $knobs, string $model, float $seconds ): array {
			$this->calls[] = array( 'system' => $messages[0]['content'], 'user' => $messages[1]['content'], 'knobs' => $knobs, 'model' => $model, 'seconds' => $seconds );
			$r             = array_shift( $this->script );
			$r             = is_callable( $r ) ? $r( $messages[1]['content'] ) : $r;
			$r             = is_array( $r ) ? $r : array( 'text' => (string) $r );
			$r            += array( 'text' => null, 'kind' => 'ok', 'model' => $model, 'seconds' => 1.0, 'status' => 200 );
			if ( $this->tick ) {
				call_user_func( $this->tick, (float) $r['seconds'] );
			}
			return $r;
		}
	}
}

if ( ! class_exists( 'ZPrepAi_Case' ) ) {
	/** A shop that makes bookcases, benches, and headboards, and a coder that knows its made-up customers. */
	abstract class ZPrepAi_Case extends PHPUnit\Framework\TestCase {

		/** Customers whose names are ordinary names, and customers whose surnames are also things or colours. */
		const PLAIN  = array( 902 => 'Alex Example', 907 => 'Jordan Sample' );
		const THINGS = array( 901 => 'Robin Bench', 903 => 'Riley Wall', 904 => 'Casey Post', 905 => 'Devin White', 906 => 'Sam Black', 908 => 'Morgan Brown' );

		/** @var ZPrepAi_Wpdb */
		protected $db;
		/** @var object the real coder, for this suite's own purpose. */
		protected $coder;
		private $kept = array();

		const GLOBALS_USED = array( 'wpdb', 'zdz_test_options', 'zdz_test_user_roles', 'zdz_test_user_names', 'zdz_test_user_caps', 'zdz_test_user_meta', 'zdz_test_current_user', 'zdz_test_filters', 'zdz_test_transients' );

		protected function setUp(): void {
			foreach ( self::GLOBALS_USED as $g ) {
				$this->kept[ $g ] = array_key_exists( $g, $GLOBALS ) ? $GLOBALS[ $g ] : null;
			}
			foreach ( self::GLOBALS_USED as $g ) {
				$GLOBALS[ $g ] = array();
			}
			$this->db                         = new ZPrepAi_Wpdb();
			$GLOBALS['wpdb']                  = $this->db;
			$GLOBALS['zdz_test_current_user'] = 0;
			$GLOBALS['zdz_test_options']      = $this->business();
			$this->flush();
			$this->seed( self::PLAIN + self::THINGS );
		}

		protected function tearDown(): void {
			foreach ( $this->kept as $g => $was ) {
				if ( null === $was ) {
					unset( $GLOBALS[ $g ] );
				} else {
					$GLOBALS[ $g ] = $was;
				}
			}
			ZPREP_Reader_Codes::$source = null;
			ZPREP_AI::$router           = null;
			ZPREP_AI::$gateway          = null;
			ZPREP_AI::$clock            = null;
			ZPREP_AI::begin( '' );
			$this->flush();
		}

		private function flush(): void {
			ZDZ_Sealed::flush_lists();
			ZDZ_Private::flush_lists();
			ZDZ_Item_Engine::flush();
			ZDZ_Privacy_View::flush();
			ZPREP_Reader_Words::flush();
		}

		/** The options of a shop that has told Prep its own words. */
		protected function business(): array {
			return array(
				'zprep_settings'     => array( 'rolls' => array( array( 'width_in' => 40, 'color' => 'white', 'available' => true ), array( 'width_in' => 48, 'color' => 'black', 'available' => true ) ) ),
				'zprep_reader_words' => array(
					'pieces'   => array( 'bookcase', 'bookcases', 'bench', 'benches', 'headboard', 'headboards', 'corner-shelf', 'rod' ),
					'colors'   => array( 'teal' ),
					'brands'   => array( 'Examplebrand' ),
					'short_forms' => array( 'btn' ),
					'ordinary' => array( 'riverside' ),
				),
			);
		}

		/** The customers the coder knows: id => name. Their surnames and first names are found as the coder finds them. */
		protected function seed( array $customers, array $companies = array(), array $team = array() ): void {
			static $made = 0;
			$this->db->customers = $customers;
			$ledger = array();
			$other  = array();
			$sur    = array();
			$first  = array();
			foreach ( $customers as $id => $name ) {
				$k            = ZDZ_Private::norm( $name );
				$ledger[ $k ] = (int) $id;
				$w            = explode( ' ', $k );
				$sur[ end( $w ) ]  = true;
				$first[ $w[0] ]    = true;
			}
			foreach ( $companies as $name ) {
				$other[ ZDZ_Private::norm( $name ) ] = true;
			}
			$people = array();
			foreach ( $team as $name ) {
				$people[ ZDZ_Private::norm( $name ) ] = true;
			}
			// a purpose of its own each time: the coder's first call for a purpose settles its options
			$made++;
			$index = 'zprepai_names_' . $made;
			$coder = ZDZ_Private::for( 'zprepai-' . $made, array(
				'table_exists' => static function ( $t ) { return 'wp_zana_ledger_invoices' === $t; },
				'team'         => static function () use ( $team ) { return $team; },
				'index'        => $index,
			) );
			$sig = new ReflectionMethod( 'ZDZ_Private', 'ledger_signature' );
			$sig->setAccessible( true );
			set_transient( $index, array( 'ledger' => $ledger, 'other' => $other, 'surname' => $sur, 'team' => $people, 'first' => $first, 'sig' => $sig->invoke( $coder ) ) );
			$coder->new_request();
			$this->coder                = $coder;
			ZPREP_Reader_Codes::$source = static function () use ( $coder ) { return $coder; };
		}

		/** Give the shop a catalog, name => other names. Its words are read at once, while a table of its own stands in for the database. */
		protected function catalog( array $items ): void {
			$was             = $GLOBALS['wpdb'];
			$db              = new ZPrepIo_Sqlite_DB();
			$GLOBALS['wpdb'] = $db;
			$table           = 'wp_' . ZDZ_Item_Engine::ITEMS_TABLE;
			$columns         = array( 'type' => 'product', 'subtype' => '', 'negative_aliases' => '[]', 'attributes' => '{}', 'sellable' => 'standalone', 'consumes' => '{}', 'pricing_scheme_id' => '', 'rules' => '[]', 'external_refs' => '{}', 'unit_noun_singular' => '', 'unit_noun_plural' => '', 'parent_item_id' => '', 'match_priority' => 0, 'countable' => 1, 'active' => 1, 'sort_order' => 1 );
			$db->statement( "CREATE TABLE `{$table}` ( id TEXT, display_name TEXT, aliases TEXT, " . implode( ' TEXT, ', array_keys( $columns ) ) . ' TEXT )' );
			foreach ( $items as $name => $others ) {
				$db->insert( $table, array( 'id' => 'item-' . md5( $name ), 'display_name' => $name, 'aliases' => json_encode( $others ) ) + $columns );
			}
			ZDZ_Item_Engine::flush();
			ZPREP_Reader_Words::flush();
			ZPREP_Reader_Words::known( 'panel' );
			$GLOBALS['wpdb'] = $was;
		}

		/** @var ZPREP_Reader_Cover|null the last cover made. */
		protected $last;

		/** A note as it leaves Prep's own cover. */
		protected function cover( string $note ): string {
			$this->last = new ZPREP_Reader_Cover( ZPREP_Reader_Codes::coder() );
			return $this->last->cover( $note );
		}

		/** The lines the office is shown after the last cover, joined. */
		protected function shown(): string {
			return implode( "\n", array_column( $this->last->held(), 'line' ) );
		}

		/** The guard's parts for a text. */
		protected function parts( string $t, bool $cleared = false ): array {
			return ZPREP_Reader_Guard::parts( ZPREP_Reader_Codes::coder(), $t, $cleared )['parts'];
		}

		/** What a model would receive for $t: each part coded as the router codes it, codes left in. */
		protected function sent( string $t ): string {
			$out = '';
			foreach ( $this->parts( $t ) as $p ) {
				$out .= ZPREP_Reader_Codes::code( $this->coder, $p['text'], $p['company'] ? array( 'company' => true ) : array() );
			}
			return $out;
		}

		/** Codes written short, so two texts coded at different moments can be compared. */
		protected static function flat( string $t ): string {
			return ZPREP_Reader_Codes::norm( $t );
		}

		/** The words of a text outside its codes. */
		protected static function outside( string $t ): string {
			return (string) preg_replace( '/⟦[ce]:[A-Za-z0-9_\-]*⟧/u', ' ', $t );
		}

		/** @return string[] the private words that stand outside the codes. */
		protected static function leaks( string $t, array $private ): array {
			$hit = array();
			foreach ( $private as $p ) {
				if ( false !== strpos( self::outside( $t ), $p ) ) {
					$hit[] = $p;
				}
			}
			return $hit;
		}

		/** The privacy rule, checked without the guard's own code: '' when it holds, or what was opened that may not be. */
		protected function breach( string $text ): string {
			$parts = $this->parts( $text );
			foreach ( $parts as $p ) {
				if ( ! preg_match( '/[\p{L}\p{N}]/u', $p['text'] ) && count( $parts ) > 1 ) {
					return 'a blank part';
				}
			}
			$sent = $this->sent( $text );
			$ref  = ZPREP_Reader_Codes::code( $this->coder, ZPREP_Reader_Codes::utf8( $text ) );
			$own  = static function ( string $w, bool $more ): bool {
				$w = mb_strtolower( (string) preg_replace( "/['’]s$/u", '', trim( $w, '.,' ) ) );
				foreach ( explode( '-', $w ) as $q ) {
					if ( 'D' !== ZPREP_Reader_Words::known( $q ) && ! ( $more && ZPREP_Reader_Words::on( 'PHRASE', $q ) ) ) {
						return false;
					}
				}
				return '' !== $w;
			};
			$tok = '/\G(?:⟦([ce]):[A-Za-z0-9_\-]*⟧|\[[a-z]+ code sealed\])/u';
			$pos = 0;
			foreach ( preg_split( ZPREP_Reader_Codes::TOKEN_RE, $ref, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $p ) {
				if ( 0 === $i % 2 ) {
					if ( substr( $sent, $pos, strlen( $p ) ) !== $p ) {
						return 'words differ near: ' . substr( $sent, max( 0, $pos - 20 ), 70 );
					}
					$pos += strlen( $p );
					continue;
				}
				preg_match( $tok, $p, $pm );
				if ( preg_match( $tok, $sent, $sm, 0, $pos ) && ( $sm[1] ?? '[' ) === ( $pm[1] ?? '[' ) && ( ! empty( $pm[1] ) || $sm[0] === $p ) ) {
					$pos += strlen( $sm[0] );
					continue;
				}
				$plain = preg_match( '/^⟦e:([A-Za-z0-9_\-]*)⟧$/u', $p, $m ) ? $this->coder->open( $m[1] ) : null;
				if ( ! is_string( $plain ) || '' === $plain ) {
					return 'opened what cannot be opened: ' . substr( $sent, $pos, 40 );
				}
				if ( substr( $sent, $pos, strlen( $plain ) ) === $plain && ! preg_match( '/[\s\d@]/u', $plain ) && $own( $plain, false ) ) {
					$pos += strlen( $plain );
					continue;
				}
				if ( preg_match( '/^\d{3}\.(\d{4})$/', $plain, $q ) && 0 === ( (int) $q[1] % 625 ) && substr( $sent, $pos, strlen( $plain ) + 1 ) === $plain . '0' ) {
					$pos += strlen( $plain ) + 1;   // a measurement in sixteenths, written out
					continue;
				}
				$low = mb_strtolower( $plain );
				if ( substr( $sent, $pos, strlen( $low ) ) === $low && preg_match( '/^\d{1,4}\s+(\S.*)$/us', $plain, $w ) ) {
					$all = true;
					foreach ( preg_split( '/\s+/u', trim( $w[1] ) ) as $q ) {
						$all = $all && $own( $q, true );
					}
					if ( $all ) {
						$pos += strlen( $low );
						continue;
					}
				}
				return 'opened: ' . $plain;
			}
			return $pos === strlen( $sent ) ? '' : 'more was sent than the words';
		}

		/** What is wrong with a sent text by three rules that do not ask how it was decided: '' or the fault. */
		protected static function off_list( string $sent ): string {
			$o = (string) preg_replace( array( '/^=== ZDZ Measurements - .*$/m', '/\[private \d+\]|\[[a-z]+ code sealed\]/' ), ' ', self::outside( $sent ) );   // the apps' own headings apart
			if ( preg_match( '/(?<![.\d])\d{4,}/', $o, $m ) ) {
				return 'a long number: ' . $m[0];
			}
			if ( false !== strpos( $o, '@' ) ) {
				return 'an @';
			}
			preg_match_all( '/[\p{L}]+/u', $o, $m );
			foreach ( $m[0] as $w ) {
				$lw = mb_strtolower( $w, 'UTF-8' );
				if ( '' === ZPREP_Reader_Words::known( $w ) && ! ZPREP_Reader_Words::on( 'HELD', $lw ) && ! ZPREP_Reader_Words::capital_ok( $lw ) && ! in_array( $lw, array( 'th', 'st', 'nd', 'rd', 's', 'private', 'sealed', 'city', 'billing' ), true ) ) {   // the last two: the names of fields
					return 'a word off the lists: ' . $w;
				}
			}
			return '';
		}

		/** Is $covered, with the covers put back, the note $t: but for an entry code, which comes back as its marker and never as its digits? */
		protected function put_back( string $covered, string $t ): bool {
			$b = json_decode( '"' . $this->last->uncover( substr( (string) json_encode( $covered, JSON_UNESCAPED_UNICODE ), 1, -1 ) ) . '"' );
			if ( $b === $t ) {
				return true;
			}
			$parts = preg_split( '/\[[a-z]+ code sealed\]|•{2,}/u', (string) $b );
			return count( $parts ) > 1 && 1 === preg_match( '/^' . implode( '.+?', array_map( static function ( $q ) { return preg_quote( $q, '/' ); }, $parts ) ) . '$/su', $t );
		}

		/** @param string[] $lines every one of them leaves exactly as written. */
		protected function assertRead( array $lines, string $why = '' ): void {
			$bad = array();
			foreach ( $lines as $l ) {
				$c = $this->cover( $l . "\n" );
				if ( $c !== $l . "\n" ) {
					$bad[] = $l . '  =>  ' . trim( $c ) . '  (' . implode( '; ', array_map( static function ( $h ) { return ZPREP_Reader_Cover::reason_text( $h['why'] ); }, $this->last->held() ) ) . ')';
				}
			}
			$this->assertSame( array(), $bad, $why );
		}

		/** @param string[] $lines each is held back whole or has the words after its "|" covered: none of them leaves. */
		protected function assertKept( array $lines, string $why = '' ): void {
			$bad = array();
			foreach ( $lines as $l => $private ) {
				if ( is_int( $l ) ) {
					$l       = $private;
					$private = null;
				}
				$c = $this->cover( $l . "\n" );
				$s = $this->sent( $c );
				if ( null === $private ? 0 !== strpos( ltrim( $c ), '[private' ) : (bool) self::leaks( $s, (array) $private ) ) {
					$bad[] = $l . '  =>  ' . trim( self::flat( $s ) );
				}
			}
			$this->assertSame( array(), $bad, $why );
		}
	}
}
