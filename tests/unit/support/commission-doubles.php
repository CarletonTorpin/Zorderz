<?php
/**
 * Stand-ins for the Commission tests that start from the billing system's own invoices.
 *
 *   ZCC_Test_Billing   the billing system in memory: invoices listed the way it lists them, page by page, with its
 *                      ways of failing.
 *   ZCC_Test_World     a small business to count and pay: two items, a salesperson, a piece worker, an administrator.
 *
 * And the few WordPress functions these classes call that the shared bootstrap does not define, each defined only when
 * no other test file has defined it, on the suite's own globals.
 *
 * @package Zorderz\Tests
 */

defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $u, $part = -1 ) { return parse_url( (string) $u, $part ); }
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}
// The app's Item Engine helpers (app.php is not loaded here): the catalog in $GLOBALS['zcc_test_catalog'].
if ( ! function_exists( 'zcc_item_get' ) ) {
	function zcc_item_get( string $item_id ) { return $GLOBALS['zcc_test_catalog'][ $item_id ] ?? null; }
}
if ( ! function_exists( 'zcc_items' ) ) {
	function zcc_items(): array { return (array) ( $GLOBALS['zcc_test_catalog'] ?? array() ); }
}
if ( ! function_exists( 'zcc_item_match' ) ) {
	function zcc_item_match( string $text ) {
		foreach ( (array) ( $GLOBALS['zcc_test_catalog'] ?? array() ) as $it ) {
			foreach ( (array) ( $it['aliases'] ?? array() ) as $a ) {
				if ( false !== stripos( $text, $a ) ) {
					return $it;
				}
			}
		}
		return null;
	}
}
if ( ! function_exists( 'zcc_item_classify' ) ) {
	function zcc_item_classify( string $text ): string {
		$m = zcc_item_match( $text );
		return is_array( $m ) ? (string) $m['id'] : '';
	}
}
if ( ! function_exists( 'zcc_item_engine_version' ) ) {
	function zcc_item_engine_version(): int { return (int) ( $GLOBALS['zcc_test_catalog_version'] ?? 1 ); }
}

foreach ( array( 'hierarchy', 'capabilities', 'item-engine', 'business-profile', 'identity-pack', 'privacy-view', 'price-book', 'compensation', 'doc-conventions', 'sealed' ) as $zcc_part ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-' . $zcc_part . '.php';
}
foreach ( array( 'split', 'places', 'line-map', 'cost-book', 'classifier', 'freshbooks', 'ledger', 'audit', 'rep-overrides', 'visibility',
	'attribution', 'review', 'material-cost', 'cost-recheck', 'calc-engine', 'month-lock', 'installer-pay', 'invoice-view', 'ai', 'zana-bridge' ) as $zcc_part ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_part . '.php';
}

/** The billing system in memory. A list is newest issue date first, then the newest id, 100 a page. */
final class ZCC_Test_Billing {

	/** @var array<int,array> id => invoice, as the billing system returns one */
	public $docs = array();
	/** @var array[] every page asked for: [ from, to, vis_state, page ] */
	public $asked = array();
	/** @var string '' | 'down' (no answer) | 'errors' (an error envelope) | 'message' (an error with no envelope) | 'no_list' */
	public $fail = '';
	/** @var int[] the vis_states its main list returns */
	public $main_vis = array( 0 );
	/** @var array[] payments beside the one each invoice with a paid day has: { invoiceid, date, vis_state } */
	public $payments = array();
	/** @var string what a list of payments answers: '' | 'HTTP 503' | 'HTTP 403' | 'all' (whatever days are asked for) */
	public $payments_say = '';
	public $per_page = 100;

	/** One invoice. $o: lines [ [ name, description, qty, amount ], … ], date_paid, v3_status, status, vis_state, owed, notes, updated, … */
	public static function invoice( int $id, string $issued, array $o = array() ): array {
		$lines = array();
		$total = 0.0;
		foreach ( (array) ( $o['lines'] ?? array() ) as $l ) {
			$total  += (float) $l[3];
			$lines[] = array(
				'name'        => $l[0],
				'description' => $l[1],
				'qty'         => (string) $l[2],
				'amount'      => array( 'amount' => sprintf( '%.2f', $l[3] ), 'code' => 'USD' ),
				'unit_cost'   => array( 'amount' => sprintf( '%.2f', $l[3] / max( 1, $l[2] ) ), 'code' => 'USD' ),
			);
		}
		$owed = (float) ( $o['owed'] ?? 0 );
		unset( $o['lines'], $o['owed'] );
		return array_merge( array(
			'id'             => $id,
			'invoiceid'      => $id,
			'invoice_number' => (string) ( 1000 + $id ),
			'customerid'     => 1,
			'fname'          => 'Example',
			'lname'          => 'Customer',
			'create_date'    => $issued,
			'date_paid'      => '',
			'v3_status'      => 'paid',
			'status'         => 4,
			'vis_state'      => 0,
			'updated'        => $issued . ' 12:00:00',
			'amount'         => array( 'amount' => sprintf( '%.2f', $total ), 'code' => 'USD' ),
			'outstanding'    => array( 'amount' => sprintf( '%.2f', $owed ), 'code' => 'USD' ),
			'notes'          => '',
			'terms'          => '',
			'lines'          => $lines,
		), $o );
	}

	public function put( array ...$invoices ): void {
		foreach ( $invoices as $inv ) {
			$this->docs[ (int) $inv['id'] ] = $inv;
		}
	}

	private function page( string $from, string $to, int $vis, int $page ): array {
		$this->asked[] = array( $from, $to, $vis, $page );
		$hit = array_values( array_filter( $this->docs, function ( $d ) use ( $from, $to, $vis ) {
			$in = $vis ? $vis === (int) $d['vis_state'] : in_array( (int) $d['vis_state'], $this->main_vis, true );
			return $in && ( '' === $from || $d['create_date'] >= $from ) && ( '' === $to || $d['create_date'] <= $to );
		} ) );
		usort( $hit, static function ( $a, $b ) {
			return array( $b['create_date'], $b['id'] ) <=> array( $a['create_date'], $a['id'] );
		} );
		return array(
			'items' => array_slice( $hit, ( $page - 1 ) * $this->per_page, $this->per_page ),
			'pages' => max( 1, (int) ceil( count( $hit ) / $this->per_page ) ),
			'total' => count( $hit ),
		);
	}

	/** The app's live read (ZDZ_Core_FreshBooks::get_invoices()). */
	public function get_invoices( array $params ) {
		switch ( $this->fail ) {
			case 'down':
				$this->asked[] = array( 'down' );
				return null;
			case 'errors':
				return array( 'response' => array( 'errors' => array( array( 'message' => 'refused' ) ) ) );
			case 'message':
				return array( 'message' => 'Too many requests', 'detail' => array( 'code' => 429 ) );
			case 'no_list':
				return array( 'response' => array( 'result' => array( 'page' => 1 ) ) );
		}
		$p = $this->page( (string) ( $params['search[date_min]'] ?? '' ), (string) ( $params['search[date_max]'] ?? '' ), 0, (int) ( $params['page'] ?? 1 ) );
		return array( 'response' => array( 'result' => array( 'invoices' => $p['items'], 'pages' => $p['pages'], 'total' => $p['total'] ) ) );
	}

	public function account(): string { return 'acct1'; }

	/** One invoice by its id, whatever list it is in (ZDZ_Core_FreshBooks::read_strict()). */
	public function read_strict( string $path, array $query = array(), int $timeout = 30 ): array {
		$id            = (int) basename( $path );
		$this->asked[] = array( 'one', $id );
		if ( '' !== $this->fail ) {
			throw new RuntimeException( 'Billing read failed (HTTP 503)' );
		}
		return isset( $this->docs[ $id ] ) ? array( 'response' => array( 'result' => array( 'invoice' => $this->docs[ $id ] ) ) )
			: array( 'response' => array( 'errors' => array( array( 'errno' => 1012, 'message' => 'Invoice not found.' ) ) ) );
	}

	/** The app's read of one invoice (ZDZ_Core_FreshBooks::api_request()): the same answer as the strict one, or none at all. */
	public function api_request( string $method, string $path ) {
		return '' !== $this->fail ? null : $this->read_strict( (string) strtok( $path, '?' ) );
	}

	/** The history walk's read (ZDZ_Core_FreshBooks::list_page()). */
	public function list_page( string $resource, array $search, int $page = 1, int $timeout = 30 ): array {
		if ( '' !== $this->fail ) {
			throw new RuntimeException( 'Billing read failed (HTTP 503)' );
		}
		if ( 'payments' === $resource ) {
			return $this->payments_page( (string) ( $search['date_min'] ?? '' ), (string) ( $search['date_max'] ?? '' ), $page );
		}
		return $this->page( (string) ( $search['date_min'] ?? '' ), (string) ( $search['date_max'] ?? '' ), (int) ( $search['vis_state'] ?? 0 ), $page );
	}

	/** Payments by the day they were made. */
	private function payments_page( string $from, string $to, int $page ): array {
		$this->asked[] = array( 'payments', $from, $to, $page );
		if ( '' !== $this->payments_say && 'all' !== $this->payments_say ) {
			throw new RuntimeException( 'Billing read failed (' . $this->payments_say . ')' );
		}
		$all = $this->payments;
		foreach ( $this->docs as $d ) {
			if ( '' !== (string) $d['date_paid'] ) {
				$all[] = array( 'invoiceid' => $d['id'], 'date' => $d['date_paid'], 'vis_state' => 0 );
			}
		}
		$hit = array_values( array_filter( $all, function ( $p ) use ( $from, $to ) { return 'all' === $this->payments_say || ( $p['date'] >= $from && $p['date'] <= $to ); } ) );
		return array( 'items' => array_slice( $hit, ( $page - 1 ) * $this->per_page, $this->per_page ), 'pages' => max( 1, (int) ceil( count( $hit ) / $this->per_page ) ), 'total' => count( $hit ) );
	}
}

/** The business the tests count and pay. Made-up people, items, rates and amounts. */
final class ZCC_Test_World {

	const ALEX = 101, JORDAN = 102, SAM = 103, ADMIN = 201, STAFF = 202, SHARED = 204;

	/** @return ZCC_Test_Billing the billing system Commission is connected to */
	public static function set_up(): ZCC_Test_Billing {
		$GLOBALS['wpdb']                = new ZDZ_Test_Empty_DB();
		$GLOBALS['zdz_test_transients'] = array();
		$GLOBALS['zdz_test_filters']    = array();
		$GLOBALS['zdz_test_users']      = array();
		$GLOBALS['zdz_test_user_roles'] = array(
			self::ALEX => array( 'zdz_sales' ), self::JORDAN => array( 'zdz_sales' ), self::SAM => array( 'zdz_mfg' ),
			self::ADMIN => array( 'administrator' ), self::STAFF => array( 'zdz_sales' ), self::SHARED => array( 'zdz_general' ),
		);
		$GLOBALS['zdz_test_user_caps'] = array( self::ADMIN => array( 'manage_options' ) );
		$GLOBALS['zdz_test_user_meta'] = array(
			self::ALEX => array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 10, 'zdz_party_code' => 'AL' ),
			self::JORDAN => array( 'zdz_comp_structure' => 'tiered', 'zdz_comp_tiers' => array( array( 'ceiling' => 2000, 'rate' => 5 ), array( 'ceiling' => null, 'rate' => 7 ) ), 'zdz_party_code' => 'JO' ),
			self::SAM  => array( 'zdz_comp_structure' => 'piece_rate', 'zdz_comp_is_piece_worker' => '1', 'zdz_party_code' => 'SA' ),
		);
		$GLOBALS['zdz_test_options'] = array(
			// Nothing is a cost too: an item without one is in question (ZCC_Held).
			'zcc_cost_book'                => array( 'widget-a' => array( 'cost_type' => 'per_unit', 'cost' => 100 ), 'widget-b' => array( 'cost_type' => 'per_unit', 'cost' => 0 ), 'gadget' => array( 'cost_type' => 'per_unit', 'cost' => 0 ) ),
			'zdz_compensation_piece_rates' => array( 'widget-a' => array( 'rate' => 15, 'unit' => 'per_item' ), 'widget-b' => array( 'rate' => 5, 'unit' => 'per_item' ) ),
			'zdz_compensation_settings'    => array( 'piece_rate_eligibility' => array( 'mode' => 'company_wide' ) ),
		);
		$GLOBALS['zcc_test_catalog'] = array();
		foreach ( array( 'widget-a' => 'widget', 'widget-b' => 'widget', 'gadget' => 'gadget' ) as $id => $subtype ) {
			$GLOBALS['zcc_test_catalog'][ $id ] = array( 'id' => $id, 'display_name' => ucwords( str_replace( '-', ' ', $id ) ), 'subtype' => $subtype, 'aliases' => array( str_replace( '-', ' ', $id ) ), 'attributes' => array() );
		}
		$GLOBALS['zdz_test_filters']['zdz_compensation_all_plans'] = static function () {
			$out = array();
			foreach ( array_keys( $GLOBALS['zdz_test_user_meta'] ) as $uid ) {
				$p = ZDZ_Compensation::get_plan( (int) $uid );
				if ( $p['configured'] ) {
					$out[] = $p;
				}
			}
			return $out;
		};
		self::flush();
		ZCC_Ledger::memory( true );
		ZCC_Attribution::$override_lookup = static function () { return ''; };
		ZCC_Month_Lock::$compute          = null;
		ZCC_Month_Lock::$now_month        = '2026-03';
		ZCC_Statement::$today             = '2026-03-20';
		ZCC_Shared_Code::$today           = '2026-03-20';
		ZCC_Material_Cost::$force         = null;
		ZCC_Calc_Engine::$no_ledger       = false;
		ZCC_FreshBooks::$client           = new ZCC_Test_Billing();
		return ZCC_FreshBooks::$client;
	}

	/**
	 * January 2026 with every kind of invoice a month has. Paid in January: 1, 2 (in part), 3 (issued in December), 8 (no
	 * text status, nothing owed), 9 (shared, with a discount), 10 (no paid date: its issue date counts), 13 (a line no item
	 * matches: where costs are kept, that one is in question). Issued in January but not paid in it: 4 (sent), 7 (paid in February), 11 (viewed). Never counted: 5 (a
	 * draft), 6 (deleted), 14 (made, never sent). 12 is February's.
	 */
	public static function january( ZCC_Test_Billing $b ): void {
		$b->put(
			ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'date_paid' => '2026-01-10', 'lines' => array( array( 'Widget A (AL)', 'install', 1, 500 ) ) ) ),
			ZCC_Test_Billing::invoice( 2, '2026-01-06', array( 'date_paid' => '2026-01-12', 'v3_status' => 'partial', 'status' => 8, 'owed' => 100, 'lines' => array( array( 'Widget A (JO)', 'install', 2, 1800 ) ) ) ),
			ZCC_Test_Billing::invoice( 3, '2025-12-20', array( 'date_paid' => '2026-01-04', 'lines' => array( array( 'Widget B (JO)', '', 4, 1200 ) ) ) ),
			ZCC_Test_Billing::invoice( 4, '2026-01-08', array( 'v3_status' => 'sent', 'status' => 2, 'owed' => 900, 'lines' => array( array( 'Widget A (AL)', '', 3, 900 ) ) ) ),
			ZCC_Test_Billing::invoice( 5, '2026-01-09', array( 'v3_status' => 'draft', 'status' => 1, 'owed' => 700, 'lines' => array( array( 'Widget A (AL)', '', 5, 700 ) ) ) ),
			ZCC_Test_Billing::invoice( 6, '2026-01-11', array( 'date_paid' => '2026-01-11', 'vis_state' => 1, 'lines' => array( array( 'Widget A (AL)', '', 6, 600 ) ) ) ),
			ZCC_Test_Billing::invoice( 7, '2026-01-15', array( 'date_paid' => '2026-02-03', 'lines' => array( array( 'Gadget (AL)', '', 2, 400 ), array( 'Widget B', '', 1, 50 ) ) ) ),
			ZCC_Test_Billing::invoice( 8, '2026-01-20', array( 'date_paid' => '2026-01-20', 'v3_status' => '', 'lines' => array( array( '(4) Widget A', 'for the shop', 1, 800 ) ) ) ),
			ZCC_Test_Billing::invoice( 9, '2026-01-22', array( 'date_paid' => '2026-01-25', 'lines' => array( array( 'Widget A (AL/JO)', '', 1, 1100 ), array( 'Discount', '', 1, -50 ) ) ) ),
			ZCC_Test_Billing::invoice( 10, '2026-01-25', array( 'lines' => array( array( 'Widget B (AL)', '', 2, 200 ) ) ) ),
			ZCC_Test_Billing::invoice( 11, '2026-01-28', array( 'v3_status' => 'viewed', 'status' => 3, 'owed' => 300, 'lines' => array( array( 'Gadget (JO)', '', 1, 300 ) ) ) ),
			ZCC_Test_Billing::invoice( 12, '2026-02-02', array( 'date_paid' => '2026-02-02', 'lines' => array( array( 'Widget A (AL)', '', 1, 500 ) ) ) ),
			ZCC_Test_Billing::invoice( 13, '2026-01-30', array( 'date_paid' => '2026-01-31', 'lines' => array( array( 'Mystery part (AL)', '', 1, 80 ), array( 'Widget B', '', 1, 60 ) ) ) ),
			ZCC_Test_Billing::invoice( 14, '2026-01-30', array( 'v3_status' => 'created', 'status' => 1, 'owed' => 100, 'lines' => array( array( 'Widget B', '', 9, 100 ) ) ) )
		);
	}

	/** The business has every sale paid as it is worked out, whatever is in question on it (ZCC_Held). */
	public static function pay_as_worked_out(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['in_question'] = 'pay';
	}

	private static function flush(): void {
		ZDZ_Compensation::flush_code_cache();
		ZCC_Held::flush();
		ZCC_Classifier::flush();
		ZCC_Places::flush();
		ZCC_FreshBooks::flush_memo();
		ZDZ_Privacy_View::flush();
		ZDZ_Capabilities::flush();
	}

	public static function tear_down(): void {
		ZCC_Ledger::memory( false );
		ZCC_FreshBooks::$client           = null;
		ZCC_Attribution::$override_lookup = null;
		ZCC_Month_Lock::$now_month        = null;
		ZCC_Statement::$today             = null;
		ZCC_Shared_Code::$today           = null;
		self::flush();
		foreach ( array( 'options', 'filters', 'users', 'user_meta', 'user_roles', 'user_caps', 'current_user', 'transients' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
		unset( $GLOBALS['zcc_test_catalog'], $GLOBALS['wpdb'] );
	}

	/** A month's commission for a salesperson, as the commission screen works it out: the summary. */
	public static function commission( int $uid, string $from, string $to ): array {
		$split = ZCC_Attribution::partition( ZCC_FreshBooks::get_invoices( $from, $to ), $uid );
		return ZCC_Calc_Engine::calculate( $split['matched'], $uid, substr( $from, 0, 7 ) );
	}
}
