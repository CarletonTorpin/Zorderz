<?php
/**
 * What the shared device may be told of the business's work (ZANA_Shop_Counts), and the settings of the shared device and of
 * shared chats: which questions a rule answers, what stands in the counts and what never does, the starter questions, and the
 * Identity Pack's keys.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
foreach ( array( 'copy-first', 'starters', 'shop-counts', 'shared-device', 'chat-sharing' ) as $zdz_test_shop_f ) {
	require_once ZANA_DIR . 'includes/class-zana-' . $zdz_test_shop_f . '.php';
}
if ( ! class_exists( 'ZDZ_Identity_Pack' ) ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
}

final class ChatShopCountsTest extends TestCase {

	protected function setUp(): void {
		zdz_test_ldg_reset();
		ZANA_Ledger_Rules::$override = array(
			'brands'        => array( 'Northwind' => array( 'northwind' ) ),
			'source_groups' => array( array( 'key' => 'referral', 'label' => 'Referrals', 'words' => array( 'referral', 'referrals' ), 'crm' => array( 'referral' ), 'billing' => array( 'referral' ) ) ),
		);
		$inv = static function ( int $id, string $who, string $city, string $day, float $amount, array $more = array() ): array {
			return $more + array( 'id' => $id, 'invoice_number' => (string) ( 91000 + $id ), 'customer_id' => crc32( $who ) % 1000, 'customer_name' => $who, 'city' => $city, 'zip' => '10001', 'd' => $day, 'due_date' => null, 'paid_date' => null, 'amount' => $amount, 'paid' => 0.0, 'outstanding' => $amount, 'vis_state' => 0, 'status' => 2, 'lead_source' => '', 'rep_code' => 'QX', 'mix' => '{"Lamps":' . $amount . '}', 'brands' => '{"Northwind":' . $amount . '}' );
		};
		$rows = array(
			'invoices'  => array( $inv( 1, 'Alex Example', 'Riverton', '2026-06-02', 4321.0 ), $inv( 2, 'Jordan Sampleton', 'Riverton', '2026-06-03', 5432.0 ), $inv( 3, 'Alex Example', 'Midvale', '2026-05-04', 6543.0 ), $inv( 4, 'Casey Sample', 'Midvale', '2026-06-04', 7654.0, array( 'status' => 0 ) ) ),
			'estimates' => array( array( 'id' => 21, 'estimate_number' => '95021', 'customer_id' => 11, 'customer_name' => 'Alex Example', 'city' => 'Riverton', 'zip' => '', 'd' => '2026-06-01', 'amount' => 8765.0, 'accepted' => 1, 'invoiced' => 0, 'status_label' => 'accepted', 'vis_state' => 0, 'lead_source' => '', 'rep_code' => 'QX', 'mix' => '{}', 'brands' => '{}' ) ),
		);
		ZANA_Ledger_Figures::$rows      = static function ( $kind ) use ( $rows ) { return $rows[ $kind ] ?? array(); };
		ZANA_Ledger_Figures::$lead_rows = static function () {
			return array(
				array( 'id' => 1, 'created_at' => '2026-06-03 10:00:00', 'closed_at' => null, 'status' => 0, 'source' => 'Referral from Riley Example' ),
				array( 'id' => 2, 'created_at' => '2026-06-04 10:00:00', 'closed_at' => null, 'status' => 0, 'source' => 'Morgan told us' ),
			);
		};
		$this->ready( true );
	}

	protected function tearDown(): void {
		$this->ready( null );
		ZANA_Ledger_Rules::$override = null;
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'] );
	}

	private function ready( ?bool $is ): void {
		ZANA_Ledger_Answers::$ready = $is;
	}

	/* ─────────────────────────── which questions ─────────────────────────── */

	public function test_a_rule_answers_a_question_for_a_count(): void {
		foreach ( array( 'How many jobs did we do this month?', 'how many new customers this year', 'how many estimates this month', 'how many jobs by month this year' ) as $q ) {
			$f = ZANA_Shop_Counts::asked( $q );
			$this->assertIsArray( $f, $q );
			$this->assertSame( array( true, true, false ), array( $f['counts'], $f['no_percent'], $f['names'] ), $q );
		}
	}

	public function test_a_question_for_money_a_person_or_a_list_is_none_of_its(): void {
		foreach ( array(
			'What did we sell this month?', 'sales by month this year', 'average job size this year', 'How much is owed to us?', 'who owes us money', 'our biggest invoice this year', 'How many jobs did QX do this month?', 'my jobs this month',
			'jobs by salesperson this year', 'top customers this year', 'list the unpaid invoices', 'which customers bought twice', 'jobs by lead source this year', 'what is our conversion rate this year', 'commission this month',
		) as $q ) {
			$this->assertNull( ZANA_Shop_Counts::asked( $q ), $q );
		}
	}

	public function test_a_rule_answer_holds_no_money_no_share_and_no_name(): void {
		foreach ( array( 'How many jobs did we do this month?', 'how many jobs by town this month', 'how many jobs by month this year', 'how many new customers this year', 'how many estimates this month' ) as $q ) {
			$a = ZANA_Shop_Counts::route( $q );
			$this->assertNotNull( $a, $q );
			$this->clean( $a, $q );
			$this->assertStringNotContainsString( '%', $a, $q );
		}
		$this->ready( false );
		$this->assertNull( ZANA_Shop_Counts::route( 'How many jobs did we do this month?' ), 'no count from an old copy' );
	}

	private function clean( string $said, string $why ): void {
		$this->assertDoesNotMatchRegularExpression( '/[$€£]/u', $said, $why );
		foreach ( array( '4321', '4,321', '5432', '5,432', '6543', '6,543', '7654', '8765', '9753', '9,753', 'Alex', 'Jordan', 'Sampleton', 'Casey', 'Riley', 'Morgan', 'QX', '91001', '95021' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $said, $why );
		}
	}

	/* ─────────────────────────── the counts for the model ─────────────────────────── */

	public function test_the_counts_hold_how_many_and_nothing_else(): void {
		$b = ZANA_Shop_Counts::block( 'Is this month busier than last month?' );
		$this->clean( $b, 'the block' );
		$this->assertStringContainsString( '- Jobs: 2, for 2 customers', $b );
		$this->assertStringContainsString( 'Riverton 2', $b );
		$this->assertStringContainsString( 'Lamps 2', $b );
		$this->assertStringContainsString( '- Jobs: 1, for 1 customers', $b, 'the month before' );
		$this->assertStringContainsString( '- Estimates: 1 (1 accepted', $b );
		$this->assertStringContainsString( 'Referrals 1', $b );
		$this->assertStringContainsString( 'Other sources 1', $b, 'a source nobody named may be a person\'s name' );
		$this->assertStringNotContainsString( 'Casey', $b );
		$this->clean( ZANA_Shop_Counts::block( 'jobs of QX in Riverton this month' ), 'a person\'s code in the question changes nothing' );
	}

	public function test_a_place_with_one_customer_is_not_told_by_its_name(): void {
		$b = ZANA_Shop_Counts::block( 'How many jobs in Midvale last month?' );
		$this->assertStringContainsString( 'by town: 1 with one customer each', $b );
		$this->assertStringContainsString( 'Only Midvale: one customer, so nothing is given here', $b );
		$this->assertDoesNotMatchRegularExpression( '/Midvale \d|10001 1/', $b );
		$this->assertStringContainsString( 'Riverton 2', ZANA_Shop_Counts::block( 'jobs this month' ) );
		foreach ( array( 'How many jobs in Midvale last month?', 'How many jobs in Midvale this year?', 'how many estimates in Riverton this month' ) as $q ) {
			$a = (string) ZANA_Shop_Counts::route( $q );
			$this->assertStringContainsString( 'only one customer there', $a, $q );
			$this->assertStringNotContainsString( '1 job', $a );
		}
		$this->assertStringContainsString( '2', (string) ZANA_Shop_Counts::route( 'How many jobs in Riverton this month?' ) );
		$this->assertNull( ZANA_Shop_Counts::route( 'how many jobs by town this year' ), 'left to the counts above, which have Midvale without its name' );
		$this->assertNotNull( ZANA_Shop_Counts::route( 'how many jobs by town this month' ) );
	}

	public function test_what_cannot_be_counted_is_said_as_that(): void {
		$this->ready( false );
		$b = ZANA_Shop_Counts::block( 'Is this month busier than last month?' );
		$this->assertStringContainsString( 'cannot be read just now', $b );
		$this->assertStringNotContainsString( 'Jobs:', $b );
	}

	/* ─────────────────────────── settings ─────────────────────────── */

	public function test_every_starter_question_of_core_asks_for_a_count_or_know_how(): void {
		$all = ZANA_Shared_Device::default_starters();
		$this->assertGreaterThan( 8, count( $all ) );
		foreach ( $all as $q ) {
			$this->assertDoesNotMatchRegularExpression( '/\b(?:revenue|sales|money|cost|price|commission|who|email|address|phone)\b|\$|%/i', $q );
		}
		$GLOBALS['zdz_test_options'][ ZANA_Shared_Device::STARTERS_OPT ] = "How many chairs did we make?\n\nHow do we pack a lamp?";
		$this->assertSame( array( 'How many chairs did we make?', 'How do we pack a lamp?' ), ZANA_Shared_Device::starters() );
		$GLOBALS['zdz_test_filters']['zana_shared_device_starters'] = static function () { return array( ' One? ', 'One?', '', 7 ); };
		$this->assertSame( array( 'One?' ), ZANA_Shared_Device::starters() );
	}

	public function test_what_is_shown_has_no_amount_card_or_link(): void {
		$s = ZANA_Shared_Device::shown( "We made 12 chairs for $1,234.50.\n[ZANA_DM_DRAFT:casey]Hi[/ZANA_DM_DRAFT] See [the list](https://example.com/a) or https://example.com/b <b>now</b>." );
		$this->assertStringContainsString( 'We made 12 chairs', $s );
		$this->assertStringContainsString( 'comes from the price book', $s );
		$this->assertDoesNotMatchRegularExpression( '#1,234|DM_DRAFT|Hi|example\.com|<b>#', $s );
		$this->assertSame( 'Twelve chairs.', ZANA_Shared_Device::shown( 'Twelve chairs.' ) );
	}

	public function test_the_list_of_open_requests(): void {
		foreach ( array( array( 'POST', 'chat' ), array( 'post', '/CHAT/' ), array( 'GET', '/sessions' ), array( 'GET', 'session/12' ), array( 'GET', 'starters' ), array( 'POST', 'shared-device/clear' ) ) as list( $m, $p ) ) {
			$this->assertTrue( ZANA_Shared_Device::allows( $m, $p ), $m . ' ' . $p );
		}
		foreach ( array( array( 'GET', 'chat' ), array( 'POST', 'chat/enqueue' ), array( 'GET', 'turn/3' ), array( 'POST', 'sessions' ), array( 'DELETE', 'session/12' ), array( 'POST', 'session/12/share' ), array( 'GET', 'session/12/x' ), array( 'GET', "session/12\n" ), array( 'GET', 'shared' ), array( 'GET', 'memory' ), array( 'GET', 'files/1' ), array( 'POST', 'files' ), array( 'GET', '' ), array( '', 'chat' ) ) as list( $m, $p ) ) {
			$this->assertFalse( ZANA_Shared_Device::allows( $m, $p ), $m . ' ' . $p );
		}
	}

	public function test_an_identity_pack_sets_them(): void {
		foreach ( array( 'plan_shared_device' => array( 'chat.shared_device', ZANA_Shared_Device::OPTION ), 'plan_share_with_admins' => array( 'chat.share_with_admins', ZANA_Chat_Sharing::OPTION ) ) as $plan => list( $key, $option ) ) {
			$yes = ZANA_Identity::$plan( array( $key => true ) );
			$this->assertStringContainsString( $option, (string) json_encode( $yes ) );
			$this->assertCount( 1, $yes['notes'], $key );
			$this->assertSame( array(), ZANA_Identity::$plan( array( $key => false ) )['notes'] );
			foreach ( array( 'yes', 1, null, array() ) as $wrong ) {
				$this->assertCount( 1, ZANA_Identity::$plan( array( $key => $wrong ) )['refused'], $key );
			}
		}
		foreach ( ZANA_Shared_Device::MODELS as $m ) {
			$this->assertStringContainsString( '"' . $m . '"', (string) json_encode( ZANA_Identity::plan_shared_model( array( 'chat.shared_device_model' => $m ) ) ) );
			$this->assertArrayHasKey( $m, ZANA_Shared_Device::model_labels() );
		}
		foreach ( array( 'fast', true, null, array( 'quick' ) ) as $wrong ) {
			$this->assertCount( 1, ZANA_Identity::plan_shared_model( array( 'chat.shared_device_model' => $wrong ) )['refused'] );
			$this->assertSame( 'same', ZANA_Shared_Device::sanitize_model( $wrong ) );
		}
		$key = 'chat.shared_device_starters';
		$this->assertStringContainsString( 'How many chairs?', (string) json_encode( ZANA_Identity::plan_shared_starters( array( $key => array( 'How many chairs?' ) ) ) ) );
		$this->assertSame( array(), ZANA_Identity::plan_shared_starters( array( $key => array() ) )['refused'], 'an empty list is Core\'s own again' );
		foreach ( array( 'How many chairs?', array( 'One?', 'One?' ), array( 3 ), array( 'One?', '' ), null ) as $wrong ) {
			$this->assertCount( 1, ZANA_Identity::plan_shared_starters( array( $key => $wrong ) )['refused'], (string) json_encode( $wrong ) );
		}
	}
}
