<?php
/**
 * Route Planner: gate codes that the business's own invoices hold, reviewed on the Codes tab and then brought in.
 *
 * Run against the platform's real vault and Charts' real door, with a hub that seals its pages to this site:
 *
 *   - a check changes nothing and fills a review by street; a street can be left out, and stays out;
 *   - bringing in needs a finished check of the same preparation; each new code goes into the vault, once;
 *   - no code is in any answer, option, transient or row of this app, at any step;
 *   - administrators only, one page at a time, one administrator at a time;
 *   - what could not be read or filed is said, and nothing is lost by asking again.
 *
 * Invented streets, codes and keys.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';   // the site's own keys, for the vault
require_once __DIR__ . '/support/route-planner-hang.php';
require_once __DIR__ . '/support/charts-doors-doubles.php';

final class RoutePlannerInvoiceCodesTest extends TestCase {

	const OWNER  = ZDZ_Test_Rph::OWNER;
	const MADE   = '2026-12-17T10:00:00';
	const PAGES  = array(
		array(
			array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'street' => 'Sample Gate Ct', 'date' => '2025-06-10', 'text' => 'Gate code 258046, call first' ),
			array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'street' => 'Sample Gate Ct', 'date' => '2024-02-02', 'text' => 'Alarm code 775519, disarm before entering' ),
		),
		array(
			array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'street' => 'Sample Gate Ct', 'date' => '2023-03-02', 'text' => 'Community gate: #258046' ),
			array( 'street_key' => 'quiet way', 'zip' => '12345', 'street' => 'Quiet Way', 'date' => '2025-01-05', 'text' => 'gate code 137928' ),
		),
	);
	const SECRETS = array( '258046', '775519', '137928', 'call first', 'disarm' );   // long enough never to stand in a fingerprint or a time by chance

	private $hub;
	private $site_pk;
	private $made  = self::MADE;
	private $pages = self::PAGES;

	protected function setUp(): void {
		list( $sk, $this->site_pk ) = ZCH_Envelope::keygen();
		list( , $hub_pk )           = ZCH_Envelope::keygen();
		$this->hub                  = new ZDZ_Test_Doors_Hub( array( $this, 'answer' ) );
		$this->hub->env             = new ZCH_Envelope( ZCH_WEB_PARTY, $sk, array( ZCH_HUB_PARTY => array( $hub_pk ) ) );
		$this->made                 = self::MADE;
		$this->pages                = self::PAGES;
		zdz_test_doors_start( $this->hub );
		ZDZ_Test_Rph::open();
		$GLOBALS['zdz_test_user_roles'][30] = array( 'administrator' );   // a second administrator
		ZDZ_Test_Rpl::filter( 'zdz_charts_gate_codes', array( 'ZCH_Gates', 'codes_filter' ) );
		ZDZ_Test_Rpl::be( self::OWNER );
	}
	protected function tearDown(): void {
		zdz_test_doors_stop();
		ZDZ_Test_Rph::close();
	}

	/** The hub: what is prepared, and one page of passages sealed to this site. */
	public function answer( string $op, array $body ): array {
		$head = array( 'made' => $this->made, 'expires' => '2026-12-31', 'pages' => count( $this->pages ), 'counts' => array( 'passages' => 4, 'streets' => 2 ) );
		if ( ! array_key_exists( 'page', $body ) ) {
			return array( 'ok' => true, 'data' => $head );
		}
		$box = ZCH_Envelope::b64e( sodium_crypto_box_seal( json_encode( array( 'v' => 1, 'items' => $this->pages[ $body['page'] ] ?? array() ) ), ZCH_Envelope::b64d( $this->site_pk ) ) );
		return array( 'ok' => true, 'data' => $head + array( 'page' => $body['page'], 'box' => $box ) );
	}

	private function step( string $mode, $page ) { return ZDZ_Test_Rph::post( array( 'ZRP_Invoice_Codes', 'rest_page' ), array( 'mode' => $mode, 'page' => $page ) ); }
	private function status(): array { return ZDZ_Test_Rph::post( array( 'ZRP_Invoice_Codes', 'rest_status' ) ); }
	private function leave( string $street, bool $out = true ) { return ZDZ_Test_Rph::post( array( 'ZRP_Invoice_Codes', 'rest_leave' ), array( 'street' => $street, 'out' => $out ) ); }
	/** Every page of a run, as the page asks for them; the last answer. */
	private function run_all( string $mode ) {
		$r = array( 'next' => 0, 'done' => false );
		while ( ! is_wp_error( $r ) && ! $r['done'] ) {
			$r = $this->step( $mode, $r['next'] );
		}
		return $r;
	}
	private function vault(): array { return $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zdz_sealed ORDER BY id', ARRAY_A ); }
	private function filed(): array { return $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zrp_codes ORDER BY id', ARRAY_A ); }
	private function code_of( $e ): string { return is_wp_error( $e ) ? $e->get_error_code() : ''; }

	/* ── check, review, bring in ──────────────────────────────────────────────────── */

	public function test_a_check_changes_nothing_and_lists_the_streets(): void {
		$s = $this->status();
		$this->assertSame( array( true, true, 2, array( 'passages' => 4, 'streets' => 2 ), null, array(), true ), array( $s['available'], $s['ready'], $s['pages'], $s['prepared'], $s['checked'], $s['queue'], $s['vault'] ) );
		$first = $this->step( 'check', 0 );
		$this->assertSame( array( false, 1, 2, array() ), array( $first['done'], $first['next'], $first['pages'], $first['queue'] ) );
		$r = $this->step( 'check', 1 );
		$this->assertTrue( $r['done'] );
		$this->assertSame( array( 3, 2 ), array( $r['counts']['codes'], $r['counts']['streets'] ), 'the same code written twice is one code' );
		$this->assertSame( array( 'gate' => 2, 'lockbox' => 0, 'alarm' => 1, 'door' => 0, 'keypad' => 0 ), $r['counts']['by_kind'] );
		$this->assertSame( array( array( 'Quiet Way', '12345', 1, false ), array( 'Sample Gate Ct', '12345', 2, false ) ), array_map( function ( $q ) { return array( $q['street'], $q['zip'], $q['codes'], $q['out'] ); }, $r['queue'] ) );
		$this->assertSame( array( array(), array() ), array( $this->vault(), $this->filed() ), 'nothing sealed, nothing filed' );
	}

	public function test_bringing_in_needs_a_check_of_the_same_preparation(): void {
		$this->assertSame( 'check_first', $this->code_of( $this->step( 'bring', 0 ) ) );
		$this->run_all( 'check' );
		$this->made = '2026-12-20T10:00:00';
		$this->assertSame( 'check_first', $this->code_of( $this->step( 'bring', 0 ) ), 'prepared again since' );
		$this->assertSame( array(), $this->status()['queue'], 'the review was of the older one' );
	}

	public function test_each_new_code_goes_into_the_vault_once(): void {
		$this->run_all( 'check' );
		$r = $this->run_all( 'bring' );
		$this->assertSame( array( true, 3, 0, 0 ), array( $r['done'], $r['counts']['codes'], $r['counts']['failed'], $r['counts']['lost'] ) );
		$this->assertCount( 3, $this->vault() );
		$rows = $this->filed();
		$this->assertSame( array( 'invoice', 'invoice', 'invoice' ), array_column( $rows, 'source' ) );
		$this->assertSame( array( '2025-06-10 12:00:00', '2024-02-02 12:00:00', '2025-01-05 12:00:00' ), array_column( $rows, 'created_at' ), 'its age counts from the invoice' );
		$this->assertSame( array_column( $this->vault(), 'id' ), array_column( $rows, 'vault_id' ) );
		$this->assertSame( array(), $this->status()['queue'], 'the review is done' );
		// again, from a fresh check: nothing twice
		$this->run_all( 'check' );
		$again = $this->run_all( 'bring' );
		$this->assertSame( array( 0, 3 ), array( $again['counts']['codes'], $again['counts']['known'] ) );
		$this->assertCount( 3, $this->vault() );
	}

	public function test_a_street_left_out_stays_out(): void {
		$this->run_all( 'check' );
		$q = $this->leave( 'sample gate ct|12345' );
		$this->assertSame( array( false, true ), array_column( $q['queue'], 'out' ) );
		$this->assertSame( 1, $this->run_all( 'bring' )['counts']['codes'] );
		$this->assertSame( array( 'quiet way' ), array_column( $this->filed(), 'street_key' ) );
		$this->assertCount( 1, $this->vault(), 'a code left out is never sealed either' );
		$this->assertSame( array( array( 'Sample Gate Ct', true ) ), array_map( function ( $x ) { return array( $x['street'], $x['out'] ); }, $this->status()['queue'] ) );
		$this->run_all( 'check' );
		$this->assertTrue( $this->status()['queue'][0]['out'], 'the next check remembers it' );
		$this->leave( 'sample gate ct|12345', false );
		$this->assertSame( 2, $this->run_all( 'bring' )['counts']['codes'], 'put back, it comes in' );
	}

	public function test_a_deleted_code_does_not_come_back(): void {
		$this->run_all( 'check' );
		$this->run_all( 'bring' );
		foreach ( $this->filed() as $row ) {
			ZDZ_Test_Rph::post( array( 'ZRP_REST', 'code_delete' ), array( 'id' => (int) $row['id'] ) );
		}
		$this->run_all( 'check' );
		$this->assertSame( array( 0, 3 ), array( $this->run_all( 'bring' )['counts']['codes'], count( $this->vault() ) ) );
	}

	/* ── a code is never shown ────────────────────────────────────────────────────── */

	public function test_no_code_is_in_any_answer_option_or_row(): void {
		$all = array( $this->status(), $this->step( 'check', 0 ), $GLOBALS['zdz_test_transients'], $this->step( 'check', 1 ), $this->leave( 'quiet way|12345' ), $this->status(), $GLOBALS['zdz_test_options'], $this->leave( 'quiet way|12345', false ),
			$this->step( 'bring', 0 ), $GLOBALS['zdz_test_transients'], $this->step( 'bring', 1 ), $this->status(), $GLOBALS['zdz_test_options'], ZDZ_Test_Rph::post( array( 'ZRP_REST', 'codes_list' ) ), $GLOBALS['wpdb']->log );
		$text = json_encode( $all ) . $GLOBALS['wpdb']->dump( 'zrp_codes' ) . $GLOBALS['wpdb']->dump( 'options' ) . $GLOBALS['wpdb']->dump( 'zdz_sealed' );
		foreach ( self::SECRETS as $s ) {
			$this->assertStringNotContainsString( $s, $text );
		}
		$this->assertStringNotContainsString( '"digits"', json_encode( $this->status() ), 'nor how long one is, in the review' );
		$gates = ZRP_Gates::from_capability( array( 'user_id' => self::OWNER, 'streets' => array( array( 'street_key' => 'quiet way', 'zip' => '12345' ) ) ) );
		$this->assertSame( array( true, '2025-01' ), array( $gates['streets'][0]['on_file'], $gates['streets'][0]['from'] ), 'on file, and since when: no more' );
		$opened = ZDZ_Sealed::open( (int) $this->filed()[2]['vault_id'], self::OWNER );
		$this->assertStringContainsString( '137928', json_encode( $opened ), 'the vault opens it for an administrator' );
	}

	/* ── who, and one at a time ───────────────────────────────────────────────────── */

	public function test_administrators_only(): void {
		foreach ( array( ZDZ_Test_Rph::ANN, ZDZ_Test_Rph::DEVICE, ZDZ_Test_Rph::PV, 0 ) as $uid ) {
			ZDZ_Test_Rpl::be( $uid );
			$this->assertFalse( ZRP_Invoice_Codes::may(), 'user ' . $uid );
		}
		ZDZ_Test_Rpl::be( self::OWNER );
		$this->assertTrue( ZRP_Invoice_Codes::may() );
		$this->assertSame( array( 1, 0 ), array( ZRP_Hang::boot_answer( array(), self::OWNER )['invoice_codes'], ZRP_Hang::boot_answer( array(), ZDZ_Test_Rph::ANN )['invoice_codes'] ) );
	}

	public function test_one_page_at_a_time_and_in_order(): void {
		$this->assertSame( 'out_of_order', $this->code_of( $this->step( 'check', 1 ) ) );
		foreach ( array( array( 'peek', 0 ), array( 'check', -1 ), array( 'check', '1x' ), array( 'check', null ) ) as list( $mode, $page ) ) {
			$this->assertSame( 'bad_request', $this->code_of( $this->step( $mode, $page ) ) );
		}
		$this->step( 'check', 0 );
		$GLOBALS['wpdb']->elsewhere( "INSERT INTO wp_options VALUES ('" . ZRP_Invoice_Codes::LOCK . "', '" . time() . ".1', 'no')" );
		$this->assertSame( 'busy', $this->code_of( $this->step( 'check', 1 ) ), 'another request holds the lock' );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_options SET option_value = '" . ( time() - 200 ) . ".1'" );
		$this->assertTrue( $this->step( 'check', 1 )['done'], 'a lock left by a request that died is taken over' );
		$this->assertSame( '[]', $GLOBALS['wpdb']->dump( 'options' ), 'and let go of' );
	}

	public function test_two_administrators_do_not_run_at_once(): void {
		$this->run_all( 'check' );
		$this->step( 'bring', 0 );
		ZDZ_Test_Rpl::be( 30 );
		$this->assertSame( 'busy', $this->code_of( $this->step( 'check', 0 ) ) );
		$this->assertSame( 'out_of_order', $this->code_of( $this->step( 'bring', 1 ) ), 'nor carry on with somebody else\'s run' );
		$this->assertSame( 'busy', $this->code_of( $this->leave( 'quiet way|12345' ) ), 'the run began with the review as it was' );
		$GLOBALS['zdz_test_transients'][ ZRP_Invoice_Codes::RUN ]['at'] -= ZRP_Invoice_Codes::STALE_S + 1;
		$this->assertSame( '', $this->code_of( $this->leave( 'quiet way|12345' ) ), 'a run nobody moved for ten minutes holds nothing up' );
		$this->assertSame( '', $this->code_of( $this->step( 'check', 0 ) ) );
	}

	/* ── what Charts' door sends is looked at here too ────────────────────────────── */

	/** The door answered by the test: its own first answer, and $page( arguments ) for a page. */
	private function door( callable $page, int $pages = 2 ): void {
		ZDZ_Test_Rpl::filter( 'zdz_charts_gate_codes', function ( $r, $uid, $args ) use ( $page, $pages ) {
			return ( 'status' === $args['action'] ? array() : $page( $args ) ) + array( 'success' => true, 'made' => self::MADE, 'ready' => true, 'pages' => $pages );
		} );
	}
	private static function found( int $n, string $street = 'quiet way', array $more = array() ): array {
		return $more + array( 'fp' => str_repeat( dechex( $n ), 24 ), 'vault_id' => 900 + $n, 'kind' => 'gate', 'street_key' => $street, 'zip' => '12345', 'street' => ucwords( $street ), 'date' => '2025-03-01', 'digits' => 4 );
	}

	public function test_a_code_sent_twice_or_left_out_is_not_filed_again(): void {
		$this->door( function ( $args ) {   // it sends everything on every page, whatever it was told is known
			return array( 'codes' => array( self::found( 1 ), self::found( 2, 'sample gate ct' ), self::found( 3, 'quiet way', array( 'fp' => 'not one' ) ), 'no row' ) );
		} );
		$this->assertSame( 2, $this->run_all( 'check' )['counts']['codes'] );
		$this->leave( 'sample gate ct|12345' );
		$this->assertSame( 1, $this->run_all( 'bring' )['counts']['codes'] );
		$this->assertSame( array( array( 'quiet way', '901' ) ), array_map( function ( $r ) { return array( $r['street_key'], $r['vault_id'] ); }, $this->filed() ) );
	}

	public function test_a_code_that_should_not_have_been_sent_is_kept_nowhere(): void {
		$this->door( function () { return array( 'codes' => array( self::found( 1, 'quiet way', array( 'code' => '775519', 'passage' => 'Alarm code 775519, call first' ) ) ) ); } );
		$seen = array( $this->step( 'check', 0 ), $GLOBALS['zdz_test_transients'], $this->step( 'check', 1 ), $GLOBALS['zdz_test_options'], $this->status(), $this->step( 'bring', 0 ), $GLOBALS['zdz_test_transients'], $this->step( 'bring', 1 ), $GLOBALS['zdz_test_options'] );
		$this->assertCount( 1, $this->filed() );
		foreach ( self::SECRETS as $s ) {
			$this->assertStringNotContainsString( $s, json_encode( $seen ) . $GLOBALS['wpdb']->dump( 'zrp_codes' ) );
		}
	}

	public function test_a_page_of_another_preparation_ends_the_run(): void {
		$this->door( function () { return array( 'codes' => array( self::found( 1 ) ) ); } );
		$this->run_all( 'check' );
		$this->door( function () { return array( 'made' => '2026-12-21T10:00:00', 'codes' => array( self::found( 1 ) ) ); } );
		$this->assertSame( 'changed', $this->code_of( $this->step( 'bring', 0 ) ) );
		$this->assertSame( array( array(), false ), array( $this->filed(), get_transient( ZRP_Invoice_Codes::RUN ) ) );
	}

	public function test_no_page_is_passed_over(): void {
		$this->door( function ( $args ) { return array( 'codes' => array( self::found( 1 + $args['page'] ) ) ); }, 3 );
		$this->step( 'check', 0 );
		$this->assertSame( 'out_of_order', $this->code_of( $this->step( 'check', 2 ) ) );
		$this->assertSame( 2, $this->step( 'check', 1 )['next'], 'the run goes on where it was' );
		$this->assertSame( 'out_of_order', $this->code_of( $this->step( 'check', 1 ) ) );
		$this->assertSame( 3, $this->step( 'check', 2 )['counts']['codes'] );
	}

	public function test_a_lock_that_was_taken_over_is_not_let_go(): void {
		$other = time() . '.9';
		$this->door( function () use ( $other ) {
			$GLOBALS['wpdb']->elsewhere( "UPDATE wp_options SET option_value = '{$other}'" );   // this request ran long, and another one took the lock
			return array( 'codes' => array() );
		} );
		$this->step( 'check', 0 );
		$this->assertStringContainsString( $other, $GLOBALS['wpdb']->dump( 'options' ) );
	}

	public function test_only_a_whole_row_is_filed(): void {
		foreach ( array( 'no fingerprint' => array( 'fp' => '' ), 'a fingerprint of another shape' => array( 'fp' => str_repeat( 'Z', 24 ) ), 'no ZIP code' => array( 'zip' => '1234' ), 'no street' => array( 'street_key' => '' ), 'no place in the vault' => array( 'vault_id' => 0 ) ) as $what => $odd ) {
			$this->assertSame( 0, ZRP_Codes::add_sealed( $odd + self::found( 1 ) ), $what );
		}
		$this->assertSame( array(), $this->filed() );
		ZRP_Codes::add_sealed( self::found( 1, 'quiet way', array( 'date' => '2099-01-01', 'kind' => 'something new' ) ) );
		$row = $this->filed()[0];
		$this->assertLessThanOrEqual( gmdate( 'Y-m-d H:i:s' ), $row['created_at'], 'an invoice dated in the future makes no code look new for ever' );
		$this->assertSame( 'door', $row['kind'], 'a kind that is not known here is a house\'s own, which no walker opens' );
	}

	/**
	 * Whether the table has the column is read once a request: hence a process of its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_older_table_brings_nothing_in(): void {
		$GLOBALS['wpdb']->elsewhere( 'ALTER TABLE wp_zrp_codes RENAME COLUMN fp TO fp_later' );
		$this->run_all( 'check' );
		$this->assertSame( 'not_ready', $this->code_of( $this->step( 'bring', 0 ) ) );
		$this->assertSame( array( array(), array() ), array( $this->vault(), $this->filed() ), 'nothing sealed that could not be filed' );
	}

	/* ── when something fails ─────────────────────────────────────────────────────── */

	public function test_prepared_again_while_it_runs(): void {
		$this->step( 'check', 0 );
		$this->made = '2026-12-21T10:00:00';
		$r = $this->step( 'check', 1 );
		$this->assertTrue( is_wp_error( $r ) );
		$this->assertSame( array(), $this->status()['queue'], 'half a check is no review' );
	}

	public function test_codes_on_file_that_cannot_be_read_bring_in_nothing(): void {
		$this->run_all( 'check' );
		$GLOBALS['wpdb']->fail = '/SELECT fp FROM wp_zrp_codes/';
		$this->assertSame( 'read_failed', $this->code_of( $this->step( 'bring', 0 ) ), 'it could not tell what is already filed' );
		$GLOBALS['wpdb']->fail = '';
		$this->assertSame( array( array(), 3 ), array( $this->vault(), $this->run_all( 'bring' )['counts']['codes'] ) );
	}

	public function test_a_code_that_could_not_be_filed_is_counted_and_asked_for_again(): void {
		$this->run_all( 'check' );
		$GLOBALS['wpdb']->fail = '/^INSERT INTO `wp_zrp_codes`/';
		$r = $this->run_all( 'bring' );
		$this->assertSame( array( 0, 3 ), array( $r['counts']['codes'], $r['counts']['failed'] ) );
		$this->assertCount( 2, $this->status()['queue'], 'the review stays, to bring them in again' );
		$GLOBALS['wpdb']->fail = '';
		$this->assertSame( 3, $this->run_all( 'bring' )['counts']['codes'] );
	}

	public function test_a_code_is_filed_at_the_second_try(): void {
		$this->run_all( 'check' );
		$tries = 0;
		$GLOBALS['wpdb']->race = function ( $sql, $db ) use ( &$tries ) {
			if ( 0 === strpos( $sql, 'INSERT INTO `wp_zrp_codes`' ) && strpos( $sql, "'quiet way'" ) ) {   // the one that no later page holds again
				$db->fail = 1 === ++$tries ? '/^INSERT INTO `wp_zrp_codes`/' : '';
			}
		};
		$r = $this->run_all( 'bring' );
		$GLOBALS['wpdb']->race = null;
		$this->assertSame( array( 3, 0, 2 ), array( $r['counts']['codes'], $r['counts']['failed'], $tries ), 'a code that is in the vault already is not lost for one failed insert' );
	}

	public function test_a_business_that_does_not_use_it_sees_no_card(): void {
		$this->hub->answer = zdz_test_doors_error( 'gates_off' );
		$this->assertSame( array( 'available' => false ), $this->status() );
		$this->hub->answer = zdz_test_doors_error( 'hub_unavailable' );
		$s = $this->status();
		$this->assertSame( array( true, true ), array( $s['available'], $s['failed'] ), 'a hub that is asleep is said to be asleep, never "nothing prepared"' );
		ZCH_Hub_Client::$instead = false;   // no hub is connected to this site
		$this->assertSame( array( array( 'available' => false ), 0, 'no_charts' ), array( $this->status(), ZRP_Hang::boot_answer( array(), self::OWNER )['invoice_codes'], $this->code_of( $this->step( 'check', 0 ) ) ) );
		ZCH_Hub_Client::$instead = $this->hub;
		unset( $GLOBALS['zdz_test_filters']['zdz_charts_gate_codes'] );
		$this->assertSame( array( 'available' => false ), $this->status() );
	}
}
