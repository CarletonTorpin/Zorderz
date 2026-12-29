<?php
/**
 * Commission: whose sale an invoice is. The code on it, as every site starts; or, where the business says so, the salesperson
 * of the estimate it was made from when it carries none. And what counts as a code. Every amount was worked out by hand.
 *
 * Alex earns 10 percent. Jordan earns 5 percent up to 2,000 a month and 7 percent of what is above it. Widget B costs nothing.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-pay-rules.php';

final class CommissionWhoSoldTest extends TestCase {

	const ALEX = ZCC_Test_World::ALEX, JORDAN = ZCC_Test_World::JORDAN, SAM = ZCC_Test_World::SAM, STAFF = ZCC_Test_World::STAFF, ADMIN = ZCC_Test_World::ADMIN;

	/** @var ZCC_Test_Billing */
	private $b;

	/** @var array<int,int> invoice id => who made its estimate */
	private $made = array();

	/** @var int How often the estimates were asked. */
	private $asked = 0;

	protected function setUp(): void {
		$this->b = ZCC_Test_World::set_up();
		ZCC_Attribution::flush();
		ZCC_Attribution::$who_sold = function ( array $asks ): array {
			$this->asked++;
			$out = array();
			foreach ( array_intersect_key( $this->made, $asks ) as $id => $uid ) {
				$out[ $id ] = array( 'user_id' => $uid, 'name' => 'Somebody', 'code' => '', 'estimate' => 'E' . $id );
			}
			return $out;
		};
		$GLOBALS['zdz_test_filters']['zcc_attribution_people'] = array( 'ZCC_Attribution', 'estimate_people' );
	}

	protected function tearDown(): void {
		ZCC_Attribution::$who_sold = null;
		ZCC_Attribution::flush();
		ZCC_Test_World::tear_down();
	}

	private static function set( array $attribution ): void {
		ZDZ_Compensation::save_settings( array( 'attribution' => $attribution ) );
		self::again();
	}

	/** As the next request would find it. */
	private static function again(): void {
		ZDZ_Compensation::flush_code_cache();
		ZCC_FreshBooks::flush_memo();
		ZCC_Attribution::flush();
	}

	private function sale( int $id, string $words, float $amount, string $day = '2026-01-10' ): void {
		$this->b->put( ZCC_Test_Billing::invoice( $id, $day, array( 'date_paid' => $day, 'lines' => array( array( trim( "Widget B $words" ), '', 1, $amount ) ) ) ) );
	}

	/** What everybody is paid for January: user id => commission. */
	private static function january(): array {
		$out = array();
		foreach ( array( self::ALEX, self::JORDAN ) as $uid ) {
			$out[ $uid ] = ZCC_Test_World::commission( $uid, '2026-01-01', '2026-01-31' )['summary']['total_commission'];
		}
		return $out;
	}

	private static function waits(): array {
		$out = array_column( ZCC_Attribution::partition( ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' ), self::ALEX )['review'], 'reason', 'invoice_id' );
		ksort( $out );
		return $out;
	}

	/* ── the estimate behind an invoice ─────────────────────────────────── */

	public function test_as_every_site_starts_only_a_code_pays_and_the_estimates_are_not_even_asked(): void {
		$this->sale( 1, '', 1000 );
		$this->sale( 2, '(AL)', 400 );
		$this->sale( 3, '(JO)', 600 );
		$this->made = array( 1 => self::ALEX, 2 => self::JORDAN, 3 => self::JORDAN );
		$this->assertSame( array( self::ALEX => 40.0, self::JORDAN => 30.0 ), self::january() );
		$this->assertSame( array( 1 => 'no_attribution' ), self::waits() );
		$this->assertSame( 0, $this->asked );
	}

	public function test_an_invoice_without_a_code_is_the_sale_of_whoever_made_its_estimate(): void {
		self::set( array( 'source' => 'code_or_estimate' ) );
		$this->sale( 1, '', 1000 );           // Alex by its estimate: 10 percent, 100
		$this->sale( 2, '(AL)', 400 );        // Alex by both: 40
		$this->sale( 3, '', 2500 );           // Jordan by its estimate: 5 percent of 2,000 and 7 percent of 500, 135
		$this->sale( 4, '(AL)', 900 );        // Alex by the code; an estimate that names Jordan: waits
		$this->sale( 5, '', 700 );            // no estimate, no code: waits
		$this->sale( 6, '(AL/JO)', 1000, '2026-01-20' );    // shared by the code, and the estimate names one of them: the code wins
		$this->made = array( 1 => self::ALEX, 2 => self::ALEX, 3 => self::JORDAN, 4 => self::JORDAN, 6 => self::JORDAN );
		$this->assertSame( array( 4 => 'document_disagrees', 5 => 'no_attribution' ), self::waits() );
		$this->assertSame( 1, $this->asked, 'one question for the whole month' );

		// The shared sale: one rate of 10 percent, the highest of the two, and half of the 100 each: 50.
		$both = self::january();
		$this->assertSame( 190.0, $both[ self::ALEX ] );
		$rows = array_column( ZCC_Test_World::commission( self::JORDAN, '2026-01-01', '2026-01-31' )['invoices'], null, 'invoice_id' );
		$this->assertSame( array( 3, 6 ), array_keys( $rows ), 'nothing is anybody else\'s too' );
		$this->assertSame( 135.0, $rows[3]['commission_amount'] );

		// A person settles the one that waits, against the estimate or for it.
		ZCC_Attribution::$override_lookup = static function ( $id ) { return 4 === $id ? 'jo' : ''; };
		$this->assertSame( array( 5 => 'no_attribution' ), self::waits() );
		$this->assertSame( 190.0, self::january()[ self::ALEX ] );
	}

	public function test_short_words_in_brackets_do_not_stand_in_the_way_but_an_unknown_code_does(): void {
		self::set( array( 'source' => 'code_or_estimate', 'reserved_tokens' => array( 'led' ) ) );
		$this->sale( 1, '(new)', 1000 );
		$this->sale( 2, '(LED)', 1000 );
		$this->sale( 3, '(XY)', 1000 );
		$this->sale( 4, '(al)', 1000 );
		$this->made = array( 1 => self::ALEX, 2 => self::ALEX, 3 => self::ALEX, 4 => self::ALEX );
		$this->assertSame( array( 3 => 'unknown_code' ), self::waits() );
		$this->assertSame( 300.0, self::january()[ self::ALEX ] );
		self::set( array( 'source' => 'code' ) );
		$this->assertSame( array( 1 => 'unknown_code', 2 => 'no_attribution', 3 => 'unknown_code' ), self::waits(), 'with the code alone nothing of that is different from before' );
	}

	public function test_somebody_without_a_pay_plan_and_several_people_wait_for_a_person(): void {
		self::set( array( 'source' => 'code_or_estimate' ) );
		$this->sale( 1, '', 1000 );
		$this->sale( 2, '', 1000 );
		$this->made = array( 1 => self::STAFF, 2 => self::ALEX );
		$GLOBALS['zdz_test_filters']['zcc_attribution_people'] = static function ( $p, $inv, $role ) {
			$p = 2 === $inv['invoice_id'] ? array( array( 'user_id' => self::JORDAN, 'source' => 'territories' ) ) : $p;
			return ZCC_Attribution::estimate_people( $p, $inv, $role );
		};
		$this->assertSame( array( 1 => 'estimate_without_plan', 2 => 'several_people' ), self::waits() );
		$this->assertSame( array( self::ALEX => 0.0, self::JORDAN => 0.0 ), self::january() );
		$this->assertNotSame( ZCC_Attribution::reason_text( '?' ), ZCC_Attribution::reason_text( 'estimate_without_plan' ) );
		$this->assertNotSame( ZCC_Attribution::reason_text( '?' ), ZCC_Attribution::reason_text( 'locked_for_another' ) );
	}

	public function test_who_installed_is_never_read_from_the_estimate(): void {
		self::set( array( 'source' => 'code_or_estimate' ) );
		$this->made = array( 1 => self::ALEX );
		$this->assertSame( array(), ZCC_Attribution::estimate_people( array(), array( 'invoice_id' => 1 ), 'install' ) );
	}

	public function test_a_locked_month_stands_whatever_the_estimate_or_the_setting_say_later(): void {
		self::set( array( 'source' => 'code_or_estimate' ) );
		$this->sale( 1, '', 1000 );
		$this->made = array( 1 => self::ALEX );
		$this->assertSame( array( self::ALEX => 100.0, self::JORDAN => 0.0 ), self::january() );
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), self::ADMIN );

		$this->made = array( 1 => self::JORDAN );   // somebody corrects the estimate
		self::again();
		$this->assertSame( array( 1 => 'locked_for_another' ), self::waits() );
		$this->assertSame( array( self::ALEX => 100.0, self::JORDAN => 0.0 ), self::january(), 'never to two people' );

		self::set( array( 'source' => 'code' ) );
		$this->assertSame( array( self::ALEX => 100.0, self::JORDAN => 0.0 ), self::january() );
	}

	/** Somebody changes the code on an invoice after a month was locked with it. The locked one stands, and the new one waits: nobody pays it twice by itself. */
	public function test_a_code_changed_after_a_month_was_locked_waits(): void {
		$said = static function ( int $uid ): array { return array_column( array_merge( array(), ...array_column( ZCC_Test_World::commission( $uid, '2026-01-01', '2026-01-31' )['held'], 'questions' ) ), 'invoice', 'ask' ); };
		$this->sale( 1, '(AL)', 1000 );
		$this->sale( 2, '(AL/JO)', 1000 );
		ZCC_Ledger::memory( true );
		self::january();
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1, 2 ), self::ADMIN );
		$this->assertSame( array( array(), array() ), array( $said( self::ALEX ), $said( self::JORDAN ) ), 'a shared sale is locked by one and open for the other' );

		$this->sale( 1, '(JO)', 1000 );
		self::again();
		$this->assertSame( array( self::ALEX => 150.0, self::JORDAN => 50.0 ), self::january(), 'Alex: 100 and 50, locked; Jordan: 50 of the shared one' );
		$this->assertSame( array( array(), array( 'locked_for_other' => '1001' ) ), array( $said( self::ALEX ), $said( self::JORDAN ) ) );
	}

	public function test_estimates_that_cannot_be_read_name_nobody(): void {
		self::set( array( 'source' => 'code_or_estimate' ) );
		$this->sale( 1, '', 1000 );
		$this->sale( 2, '(AL)', 1000 );
		ZCC_Attribution::$who_sold = static function () { throw new RuntimeException( 'no table' ); };
		$this->assertSame( array( 1 => 'no_attribution' ), self::waits() );
		$this->assertSame( 100.0, self::january()[ self::ALEX ] );
	}

	/* ── what counts as a code ──────────────────────────────────────────── */

	/** Alex is Ö here, Jordan is O and has typed 7K, and Sam typed Ñ. */
	private function other_codes(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_party_code']        = 'ö';
		$GLOBALS['zdz_test_user_meta'][ self::JORDAN ]['zdz_party_code']      = 'JO';
		$GLOBALS['zdz_test_user_meta'][ self::JORDAN ]['zl_salesperson_code'] = '7K';
		$GLOBALS['zdz_test_user_meta'][ self::STAFF ]['zl_salesperson_code']  = 'Ñ';   // a person without a plan
		$GLOBALS['zdz_test_users'] = array_map( static function ( $id ) { return (object) array( 'ID' => $id ); }, array( self::ALEX, self::JORDAN, self::STAFF ) );
	}

	public function test_as_every_site_starts_a_code_is_two_to_four_letters_from_a_to_z(): void {
		$this->other_codes();
		self::again();
		$this->sale( 1, '(Ö)', 1000 );
		$this->sale( 2, '(7K)', 1000 );
		$this->assertSame( array( 1 => 'no_attribution', 2 => 'no_attribution' ), self::waits() );
		$this->assertSame( array( 'Ö' ), array_map( 'strval', array_keys( ZDZ_Compensation::unread_codes() ) ), 'the settings page says whose code is not read' );
	}

	public function test_with_the_setting_one_to_four_letters_or_digits_are_a_code_where_somebody_has_it(): void {
		$this->other_codes();
		self::set( array( 'codes' => 'any' ) );
		$this->sale( 1, '(Ö)', 1000 );          // Alex, 100
		$this->sale( 2, '(ö / 7K)', 1000 );     // shared
		$this->sale( 3, '(2)', 1000 );          // nobody's
		$this->sale( 4, '(Ñ)', 1000 );          // somebody's who has no plan
		$this->sale( 5, '(JO/7K)', 1000, '2026-02-10' );   // twice the same person: 5 percent of all of it, 50
		$this->assertSame( array( 3 => 'no_attribution', 4 => 'unknown_code' ), self::waits() );
		$this->assertSame( array(), ZDZ_Compensation::unread_codes() );
		$this->assertSame( 150.0, self::january()[ self::ALEX ] );
		$feb = ZCC_Test_World::commission( self::JORDAN, '2026-02-01', '2026-02-28' );
		$this->assertSame( 50.0, $feb['summary']['total_commission'], 'nobody shares a sale with themselves' );
		$this->assertFalse( $feb['invoices'][0]['is_shared'] );
	}

	public function test_one_letter_from_a_to_z_has_to_be_typed_on_a_profile(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_party_code'] = 'A';   // what somebody with one name has for initials
		self::set( array( 'codes' => 'any' ) );
		$this->sale( 1, 'type (A)', 1000 );
		$this->assertSame( array( 1 => 'no_attribution' ), self::waits() );
		$GLOBALS['zdz_test_users'] = array( (object) array( 'ID' => self::ALEX ) );
		self::again();
		$this->assertSame( array(), self::waits() );
	}

	public function test_the_words_in_brackets_read_as_they_always_were(): void {
		$was = static function ( string $text ): array {
			$codes = array();
			if ( preg_match_all( '/\(([A-Za-z]{2,4}(?:\s*(?:\/|&|and)\s*[A-Za-z]{2,4})*)\)/', $text, $m ) ) {
				foreach ( $m[1] as $group ) {
					foreach ( preg_split( '/\s*(?:\/|&|and)\s*/i', $group ) as $c ) {
						$c = strtoupper( trim( $c ) );
						if ( preg_match( '/^[A-Z]{2,4}$/', $c ) && ! in_array( $c, $codes, true ) ) {
							$codes[] = $c;
						}
					}
				}
			}
			return $codes;
		};
		$bits = array( '(', ')', '((', '))', '( ', ' )', 'AB', 'cd', 'Brandon', 'and', ' and ', '/', ' & ', '&', 'Ö', 'E', '7', "\n", ' ', 'WXYZ', 'ABCDE', '(AB)', '(AB/CD)', '(new)', '-' );
		mt_srand( 7 );
		for ( $i = 0; $i < 20000; $i++ ) {
			$text = '';
			for ( $n = mt_rand( 1, 9 ); $n > 0; $n-- ) {
				$text .= $bits[ mt_rand( 0, count( $bits ) - 1 ) ];
			}
			$this->assertSame( $was( $text ), ZCC_FreshBooks::harvest_codes( $text ), $text );
		}
	}

	/* ── the settings page, the pack, and who else asks ─────────────────── */

	public function test_the_choices_on_the_page_and_out_of_a_pack(): void {
		ZCC_Pay_Rules::take( array( 'sold' => 'code_or_estimate', 'codes' => 'any', 'no_codes' => 'pvc, led ,,PVC' ), array() );
		$a = ZDZ_Compensation::attribution();
		$this->assertSame( array( 'code_or_estimate', 'any', array( 'PVC', 'LED' ) ), array( $a['source'], $a['codes'], $a['reserved_tokens'] ) );
		ZCC_Pay_Rules::take( array( 'sold' => 'everybody' ), array() );
		$this->assertSame( 'code_or_estimate', ZDZ_Compensation::attribution()['source'], 'what is not on the list changes nothing' );

		$read = ZDZ_Compensation::pack_read( array( 'settings' => array( 'attribution' => array( 'source' => 'code', 'codes' => 'runes' ) ) ), array() );
		$this->assertSame( array( 'attribution' => array( 'source' => 'code' ) ), $read['settings'] );
		$this->assertStringContainsString( 'settings.attribution.codes', $read['skipped'][0] );
		ZDZ_Compensation::pack_apply( array( 'compensation' => array( 'settings' => array( 'attribution' => array( 'source' => 'code' ) ) ) ) );
		$a = ZDZ_Compensation::attribution();
		$this->assertSame( array( 'code', 'any', array( 'PVC', 'LED' ) ), array( $a['source'], $a['codes'], $a['reserved_tokens'] ), 'a pack leaves what it does not name' );
	}

	public function test_the_coverage_page_counts_what_the_estimates_settle(): void {
		$this->sale( 1, '', 1000 );
		$this->sale( 2, '', 500 );
		$this->sale( 3, '(AL)', 500 );
		$this->made = array( 1 => self::ALEX );
		$all        = ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' );
		$this->assertSame( array( 2, 0 ), array( ZCC_Coverage::snapshot( $all )['unattributed'], ZCC_Coverage::snapshot( $all )['by_estimate'] ) );
		self::set( array( 'source' => 'code_or_estimate' ) );
		$this->assertSame( array( 2, 1 ), array( ZCC_Coverage::snapshot( $all )['unattributed'], ZCC_Coverage::snapshot( $all )['by_estimate'] ) );
	}

	public function test_the_sales_figures_get_the_same_answer(): void {
		$doc        = array( 'id' => 1, 'invoiceid' => 1, 'invoice_number' => '1', 'lines' => array( array( 'name' => 'Widget B', 'amount' => array( 'amount' => '100.00' ), 'qty' => 1 ) ) );
		$this->made = array( 1 => self::JORDAN );
		$this->assertSame( '', ZCC_Attribution::given_code( 1, $doc ) );
		$this->assertSame( '', ZCC_Attribution::version() );
		self::set( array( 'source' => 'code_or_estimate' ) );
		$this->assertSame( 'JO', ZCC_Attribution::given_code( 1, $doc ) );
		$this->assertNotSame( '', ZCC_Attribution::version(), 'the stored figures are read again' );
		$doc['po_number'] = '(AL/JO)';
		$this->assertSame( 'AL/JO', ZCC_Attribution::given_code( 1, $doc ) );
		$doc['po_number'] = '(AL)';
		$this->assertSame( '', ZCC_Attribution::given_code( 1, $doc ), 'the two disagree: it waits' );
		ZCC_Attribution::$override_lookup = static function () { return 'AL'; };
		$this->assertSame( 'AL', ZCC_Attribution::given_code( 1, $doc ) );
	}

	public function test_the_chat_and_the_home_screen_file_a_sale_under_the_same_people(): void {
		$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/';
		foreach ( array( 'access', 'enrich', 'rules' ) as $f ) {
			require_once $dir . "class-zana-ledger-$f.php";
		}
		$rep = static function ( array $doc ): string {
			return ZANA_Ledger_Enrich::document( $doc + array( 'invoiceid' => 1, 'lines' => array() ), ZANA_Ledger_Rules::get(), array( 'override' => array( 'ZCC_Attribution', 'given_code' ) ) )['rep'];
		};
		$this->made = array( 1 => self::JORDAN );
		$this->assertSame( '', $rep( array() ) );
		$this->assertSame( '', $rep( array( 'po_number' => '(AL/JO)' ) ) );
		$this->other_codes();
		self::set( array( 'source' => 'code_or_estimate', 'codes' => 'any' ) );
		$this->assertSame( 'JO', $rep( array() ) );
		$this->assertSame( 'Ö/JO', $rep( array( 'po_number' => '(Ö/JO)' ) ) );
		$this->assertSame( array( 'Ö', 'JO', '7K' ), ZANA_Ledger_Access::clean_codes( array( 'ö/jo', '7k, ?' ) ) );
		self::set( array( 'source' => 'code', 'codes' => 'letters' ) );
		$this->assertSame( array( 'JO' ), ZANA_Ledger_Access::clean_codes( array( 'ö/jo', '7k, ?' ) ) );
	}
}
