<?php
/**
 * An invoice the billing system collected from a saved card is paid, whichever app reads it.
 *
 * The billing system writes "autopaid" in its answers (its number: 5) and "auto-paid" in its export. One rule
 * (ZDZ_Compensation::is_paid_word()) reads both, and Charts' feed, Prep, Receipts and Leads ask it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) { return isset( $GLOBALS['zdz_test_rpt_get'] ) ? call_user_func( $GLOBALS['zdz_test_rpt_get'], $url, $args ) : new WP_Error( 'off', 'no network in a test' ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
}
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-compensation.php';
foreach ( array( 'charts/includes/class-zch-feed', 'prep/includes/class-zprep-billing-chain', 'receipts/includes/class-zrcpt-finalize', 'leads/includes/class-zl-choices', 'leads/includes/class-zl-freshbooks', 'leads/includes/class-zl-admin', 'analytics/includes/class-zana-invoice-state', 'charts/includes/class-zch-ledger', 'jobs/includes/class-zjob-project-homes', 'estimate/includes/class-zest-billing-view' ) as $paid_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/' . $paid_part . '.php';
}

final class PaidIsPaidTest extends TestCase {

	/** @var array<int,array> the billing system's invoices */
	private $docs = array();
	/** @var array[] every page asked for: [ status, page ] */
	private $asked = array();
	/** @var bool does the billing system apply the status filter? */
	private $filters = true;

	protected function setUp(): void {
		$GLOBALS['zdz_test_transients'] = array();
		$GLOBALS['zdz_test_rpt_get']    = function ( $url ) {
			parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
			$status        = (int) $q['search']['status'];
			$this->asked[] = array( $status, (int) $q['page'] );
			$hit           = array_values( array_filter( $this->docs, function ( $d ) use ( $status ) { return ! $this->filters || $status === $d['status']; } ) );
			$n             = (int) $q['per_page'];
			$body          = array( 'response' => array( 'result' => array( 'invoices' => array_slice( $hit, ( (int) $q['page'] - 1 ) * $n, $n ), 'pages' => max( 1, (int) ceil( count( $hit ) / $n ) ), 'total' => count( $hit ) ) ) );
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_rpt_get'], $GLOBALS['zdz_test_transients'] );
	}

	private static function fb(): ZL_FreshBooks {
		$fb = new ZL_FreshBooks( 'id', 'secret', 'acct' );
		$p  = new ReflectionProperty( ZL_FreshBooks::class, 'access_token' );
		$p->setAccessible( true );
		$p->setValue( $fb, 'token' );
		return $fb;
	}

	private function put( int $id, int $status, float $owing = 0.0 ): void {
		$words        = array( 2 => 'sent', 4 => 'paid', 5 => 'autopaid' );
		$this->docs[] = array( 'id' => $id, 'invoiceid' => $id, 'status' => $status, 'v3_status' => $words[ $status ], 'outstanding' => array( 'amount' => sprintf( '%.2f', $owing ) ) );
	}

	/** Every page of the paged read, put together as the screen does. */
	private function all_pages( int $per_page ): array {
		$fb  = self::fb();
		$ids = array();
		for ( $page = 1, $pages = 1; $page <= $pages; $page++ ) {
			$r     = $fb->get_paid_invoices_page( 30, $page, $per_page );
			$pages = (int) $r['total_pages'];
			$ids   = array_merge( $ids, array_column( $r['invoices'], 'id' ) );
		}
		sort( $ids );
		return $ids;
	}

	public function test_the_two_words_are_paid_in_every_app(): void {
		foreach ( array( 'paid' => true, 'autopaid' => true, 'auto-paid' => true, ' AutoPaid ' => true, 'partial' => false, 'sent' => false, 'draft' => false, 'unpaid' => false, '' => false ) as $word => $paid ) {
			$word = (string) $word;
			$this->assertSame( $paid, ZDZ_Compensation::is_paid_word( $word ), "the rule: $word" );
			$this->assertSame( $paid, 'paid' === ZCH_Feed::status_word( array( 'v3_status' => $word, 'status' => 2 ) ), "Charts: $word" );
			$this->assertSame( $paid, ZPREP_Billing_Chain::is_paid_word( $word ), "Prep: $word" );
			$source = array( 'status' => $word, 'amount' => 500.0, 'outstanding' => $paid ? 0.0 : 500.0, 'paid' => $paid ? 500.0 : 0.0, 'number' => '1009' );
			$this->assertSame( $paid, ZRCPT_Finalize::resolve_payment( array( $source ) )['paid'], "Receipts: $word" );
		}
		$this->assertFalse( ZDZ_Compensation::is_paid_word( array( 'paid' ) ) );
	}

	public function test_the_state_an_answer_goes_by_knows_them_by_word_and_by_number(): void {
		$owes = array( 'amount' => 500, 'due_date' => '2026-06-01' );
		foreach ( array( array( 'status' => 4 ), array( 'status' => 5 ), array( 'status' => '5' ), array( 'payment_status' => 'paid' ), array( 'payment_status' => 'auto-paid' ), array( 'v3_status' => 'autopaid' ) ) as $says ) {
			$this->assertSame( 'paid', ZANA_Invoice_State::payment_state( $says + $owes, '2026-06-15' ), json_encode( $says ) );
			$this->assertTrue( ZANA_Invoice_State::matches( $says + $owes, 'paid', '2026-06-15' ) );
			$this->assertFalse( ZANA_Invoice_State::matches( $says + $owes, 'unpaid', '2026-06-15' ) );
		}
		$this->assertSame( 'overdue', ZANA_Invoice_State::payment_state( array( 'status' => 2 ) + $owes, '2026-06-15' ) );
	}

	/** What a screen writes beside such an invoice: the word is the same for both ways of paying. */
	public function test_a_screen_says_paid_for_them(): void {
		$word = new ReflectionMethod( 'ZEST_Billing_View', 'copy_word' );
		$word->setAccessible( true );
		foreach ( array( 'paid', 'autopaid', 'auto-paid' ) as $w ) {
			$this->assertSame( 'Paid', $word->invoke( null, $w ), "My documents: $w" );
			ZCH_Ledger::$rows = array( 'invoice' => array( '1009' => array( 'pay_status' => $w, 'amount' => 500 ) ) );
			$this->assertSame( 'paid', ZCH_Ledger::identity( 'invoice', '1009', true )['pay_status'], "Charts' card: $w" );
			$this->assertSame( 'paid', ZJOB_Project_Homes::kind_of( array( 'event' => 'invoice_' . $w ) ), "a Project's billing history: $w" );
		}
		ZCH_Ledger::$rows = null;
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-invoice-doc.php';
		$shape = new ReflectionMethod( 'ZANA_Invoice_Doc', 'shape' );
		$shape->setAccessible( true );
		foreach ( array( 'autopaid' => 'paid', 'auto-paid' => 'paid', 'partial' => 'partial' ) as $w => $said ) {
			$this->assertSame( $said, $shape->invoke( null, array( 'invoice_number' => '1009', 'v3_status' => $w, 'lines' => array() ), 'invoice', true )['status'], "the chat's document: $w" );
		}
		$this->assertSame( array( 'Part paid', 'Sent' ), array( $word->invoke( null, 'partial' ), $word->invoke( null, 'sent' ) ) );
	}

	public function test_the_connection_test_of_leads_counts_both(): void {
		$totals = array( 4 => 7, 5 => 2 );
		$rows   = array( 4 => 4, 5 => 5 ); // the status of the row that comes back
		$asked  = array();
		$ask    = static function ( string $path ) use ( &$totals, &$rows, &$asked ): array {
			parse_str( (string) parse_url( $path, PHP_URL_QUERY ), $q );
			$n       = (int) $q['search']['status'];
			$asked[] = $path;
			return null === $totals[ $n ] ? array( null, 'HTTP 502' ) : array( array( 'result' => array( 'total' => $totals[ $n ], 'invoices' => $totals[ $n ] ? array( array( 'status' => $rows[ $n ] ) ) : array() ) ), '' );
		};
		$count = static function () use ( $ask ): array { return ZL_Admin::count_paid( $ask, 'acct', '2026-01-01', '&include%5B%5D=lines' ); };
		$this->assertSame( array( 9, '' ), $count() );
		$this->assertCount( 2, $asked );
		$this->assertStringContainsString( '/accounting/account/acct/invoices/invoices?', $asked[0] );
		$this->assertStringContainsString( 'date_min%5D=2026-01-01', $asked[1] );
		$this->assertStringEndsWith( '&include%5B%5D=lines', $asked[1] );
		$totals = array( 4 => 0, 5 => 3 );
		$this->assertSame( array( 3, '' ), $count(), 'every customer pays by saved card' );
		$totals = array( 4 => 7, 5 => 7 );
		$rows   = array( 4 => 4, 5 => 4 );
		$this->assertSame( array( 7, '' ), $count(), 'a filter the billing system does not apply doubles nothing' );
		$totals = array( 4 => 7, 5 => null );
		$this->assertSame( array( 7, '' ), $count() );
		$totals = array( 4 => null, 5 => 2 );
		$this->assertSame( array( null, 'HTTP 502' ), $count() );
	}

	public function test_an_invoice_made_and_never_sent_reaches_the_hub_as_a_draft(): void {
		$this->assertSame( array( 'draft', 'draft', 'created', 'sent' ), array(
			ZCH_Feed::status_word( array( 'v3_status' => 'created', 'status' => 1 ) ),
			ZCH_Feed::status_word( array( 'v3_status' => 'draft', 'status' => 1 ) ),
			ZCH_Feed::status_word( array( 'v3_status' => 'created', 'status' => 2 ) ),
			ZCH_Feed::status_word( array( 'v3_status' => 'sent', 'status' => '1' ) ),
		) );
	}

	public function test_leads_finds_the_customers_who_pay_by_saved_card(): void {
		$this->put( 1, 4 );
		$this->put( 2, 5 );
		$this->put( 3, 2, 80.0 );
		$this->put( 4, 5, 20.0 );   // collected in part
		$this->assertSame( array( 1, 2 ), $this->all_pages( 100 ) );
	}

	public function test_both_lists_are_read_to_their_end_and_no_further(): void {
		foreach ( range( 1, 5 ) as $id ) { $this->put( $id, 4 ); }
		$this->put( 6, 5 );
		$this->assertSame( range( 1, 6 ), $this->all_pages( 2 ) );
		$this->assertSame( array( array( 4, 1 ), array( 5, 1 ), array( 4, 2 ), array( 4, 3 ) ), $this->asked, 'one page of saved-card invoices is asked for once' );

		$this->docs  = array();
		$this->asked = $GLOBALS['zdz_test_transients'] = array();
		$this->put( 1, 4 );
		foreach ( range( 2, 6 ) as $id ) { $this->put( $id, 5 ); }
		$this->assertSame( range( 1, 6 ), $this->all_pages( 2 ), 'the second list can be the longer one' );
	}

	public function test_saved_card_invoices_stand_in_front_of_a_page(): void {
		foreach ( range( 1, 3 ) as $id ) { $this->put( $id, 4 ); }
		$this->put( 9, 5 );
		$r = self::fb()->get_paid_invoices_page( 30, 1, 100 );
		$this->assertSame( array( 9, 1, 2, 3 ), array_column( $r['invoices'], 'id' ), 'a large search looks up its first customers only' );
	}

	/** Every way the question for them can fail: it is asked once, for ten seconds, and the search goes on. */
	public function test_a_search_goes_on_when_the_saved_card_question_is_not_answered(): void {
		$list    = $GLOBALS['zdz_test_rpt_get'];
		$answers = array(
			'silence'     => new WP_Error( 'http', 'cURL error 28: Operation timed out' ),
			'502'         => array( 'response' => array( 'code' => 502 ), 'body' => '<html></html>' ),
			'a web page'  => array( 'response' => array( 'code' => 200 ), 'body' => '<html>Back soon</html>' ),
			'a refusal'   => array( 'response' => array( 'code' => 403 ), 'body' => '{"response":{"errors":[{"errno":1003,"message":"Casey Morgan"}]}}' ),
		);
		foreach ( range( 1, 5 ) as $id ) { $this->put( $id, 4 ); }
		foreach ( $answers as $what => $answer ) {
			$asked = array();
			$GLOBALS['zdz_test_transients'] = array();
			$GLOBALS['zdz_test_rpt_get']    = function ( $url, $args = array() ) use ( $list, $answer, &$asked ) {
				parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
				if ( 5 === (int) $q['search']['status'] ) {
					$asked[] = (int) $args['timeout'];
					return $answer;
				}
				return $list( $url );
			};
			$from = microtime( true );
			$this->assertSame( range( 1, 5 ), $this->all_pages( 2 ), $what );
			$this->assertSame( array( 10 ), $asked, "$what: one try of ten seconds, on the first page only" );
			$this->assertLessThan( 2, microtime( true ) - $from, "$what: nobody waits for it" );
		}
	}

	public function test_a_failed_list_is_said_with_its_numbers_and_never_with_the_answer(): void {
		$GLOBALS['zdz_test_rpt_get'] = function () {
			return array( 'response' => array( 'code' => 422 ), 'body' => '{"response":{"errors":[{"errno":1012,"message":"Casey Morgan, 12 Oak Lane"}]}}' );
		};
		try {
			self::fb()->get_paid_invoices_page( 30, 1, 100 );
			$this->fail( 'the list itself has to be there' );
		} catch ( Exception $e ) {
			$this->assertSame( 'FreshBooks invoice fetch failed (HTTP 422, error 1012, 78 bytes)', $e->getMessage() );
		}
	}

	public function test_half_an_answer_is_not_a_list_without_invoices(): void {
		$GLOBALS['zdz_test_rpt_get'] = function () {
			return array( 'response' => array( 'code' => 200 ), 'body' => '{"response":{"result":{"page":2,"pages":7}}}' );
		};
		$ask  = new ReflectionMethod( 'ZL_FreshBooks', '_fetch_status_page_raw' );
		$diag = array();
		$ask->setAccessible( true );
		$this->expectExceptionMessage( 'but no list' );
		$ask->invokeArgs( self::fb(), array( 4, '2026-01-01', 2, 100, false, &$diag, 1, 10 ) );
	}

	public function test_a_filter_the_billing_system_does_not_apply_doubles_nothing(): void {
		$this->filters = false;
		$this->put( 1, 4 );
		$this->put( 2, 5 );
		$this->put( 3, 2, 80.0 );
		$this->assertSame( array( 1, 2 ), $this->all_pages( 100 ) );
	}
}
