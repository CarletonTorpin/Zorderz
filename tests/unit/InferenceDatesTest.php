<?php
/**
 * The day of a job, read out of the words of an estimate or an invoice (Zdz_Inference_Dates).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-inference-dates.php';

final class InferenceDatesTest extends TestCase {

	private static function ref(): int { return (int) strtotime( '2026-12-10 00:00:00 UTC' ); }

	private static function read( string $text, string $order = 'n', array $s = array() ): array {
		return Zdz_Inference_Dates::parse( $text, $s + array( 'order' => $order, 'region' => 'NT' ), self::ref() );
	}

	protected function setUp(): void { unset( $GLOBALS['zdz_test_options'][ Zdz_Inference_Dates::OPTION ] ); }
	protected function tearDown(): void { unset( $GLOBALS['zdz_test_options'][ Zdz_Inference_Dates::OPTION ] ); }

	/** @dataProvider days */
	public function test_a_day_after_the_word( string $line, string $order, string $date, string $time = '', string $who = '' ): void {
		$r = self::read( $line, $order );
		$this->assertSame( array( $date, $time, $who ), array( $r['date'], $r['time'], $r['assignee'] ), $line );
	}

	public static function days(): array {
		return array(
			array( 'Northtown - (AB) Sched. Wed 1/6/27 10 am', 'n', '2027-01-06', '10:00', 'AB' ),
			array( 'Springfield / QB DM Scheduled 1-7-27', 'n', '2027-01-07', '', 'DM' ),
			array( 'Scheduled 8 AM 1/12', 'n', '2027-01-12', '08:00' ),
			array( 'Scheduled 8-10 am Tue Jan 5', 'n', '2027-01-05', '08:00' ),
			array( 'Install Tue 6 January 10-2 pm', 'n', '2027-01-06', '10:00' ),
			array( 'Install 12/28', 'n', '2026-12-28' ),
			array( 'Appointment 2027-01-06, 14h30', 'n', '2027-01-06', '14:30' ),
			array( 'Sched Jan 5th, 2027 9a.m.', 'n', '2027-01-05', '09:00' ),
			array( 'Install May 12', 'n', '2027-05-12' ),
			array( 'Sched 14/1', 'j', '2027-01-14' ),
			array( 'Sched 14.01. 9:30', 'j', '2027-01-14', '09:30' ),
			array( 'Install 14.1.2027 14:30', 'j', '2027-01-14', '14:30' ),
			array( 'Sched 27/01/05', 'Y', '2027-01-05' ),
			array( 'Sched 14/1/2027', 'Y', '2027-01-14' ),
			array( "Install 1/8\nScheduled 1/9", 'n', '2027-01-09' ),
			array( "Rev 2: installation moved 1/8\nInstall 1/9", 'n', '2027-01-09' ),
			array( 'Sample City NT Scheduled 1/6', 'n', '2027-01-06', '', '' ), // the region's own letters are nobody's
			array( 'LLC TBD Scheduled 1/6', 'n', '2027-01-06', '', '' ),
		);
	}

	/** @dataProvider none */
	public function test_what_is_no_day( string $line, string $order = 'n' ): void {
		$this->assertSame( '', self::read( $line, $order )['date'], $line );
	}

	public static function none(): array {
		return array_map( static function ( $l ) { return (array) $l; }, array(
			'not yet scheduled', 'Lamp 12x24, 1/6', 'Install 1/2 in cork', 'Install 3/4 plywood', 'Install 8-10 units', 'Sched 555-0142', 'Install decorative 12 panels', 'Install may 12 units',
			'Scheduled 2/30', 'Scheduled 1/5/62', 'Payment schedule: 50% 1/5/27', 'Installation Receipt - 1/5', 'Tax and installation 1/5', array( 'Sched 14/1', 'n' ), array( 'Sched 1/14', 'j' ), array( 'Sched 4/1/2027', 'Y' ),
			'1/6 is the day, scheduled', // only what stands after the word
		) );
	}

	public function test_a_day_without_a_year_goes_by_the_paper(): void {
		$at = static function ( string $paper, string $line ): string { return Zdz_Inference_Dates::parse( $line, array( 'order' => 'n', 'region' => '' ), (int) strtotime( $paper . ' UTC' ) )['date']; };
		$this->assertSame( '2027-01-12', $at( '2026-12-10', 'Sched 1/12' ), 'a December paper means next January' );
		$this->assertSame( '2026-12-28', $at( '2027-01-03', 'Sched 12/28' ), 'and one of January the week before' );
		$this->assertSame( '2026-11-20', $at( '2026-12-10', 'Sched 11/20' ) );
		$none = array( 'order' => 'n', 'region' => '', 'now' => (int) strtotime( '2026-07-01 UTC' ) );
		$this->assertSame( '2026-02-01', Zdz_Inference_Dates::parse( 'Sched 2/1', $none )['date'], 'paper without a day of its own goes by today' );
		$this->assertSame( '2027-01-01', Zdz_Inference_Dates::parse( 'Sched 1/1', $none )['date'] );
	}

	public function test_the_words_are_the_business_s(): void {
		$own = array( 'words' => array( 'Termin' ), 'skip' => array( 'Zahlung' ) );
		$this->assertSame( '2027-01-14', self::read( 'Termin 14.1.2027', 'j', $own )['date'] );
		$this->assertSame( '', self::read( 'Scheduled 14.1.2027', 'j', $own )['date'] );
		$this->assertSame( '', self::read( 'Termin für die Zahlung - 14.1.2027', 'j', $own )['date'] );
	}

	public function test_which_line_counts(): void {
		$doc = array( 'notes' => "Thank you\nScheduled 1/9/27", 'lines' => array( array( 'name' => 'Location', 'description' => "Northtown\nScheduled 1/6/27" ), array( 'name' => 'Lamp', 'description' => 'Location shelf' ) ) );
		$this->assertSame( "Thank you\nScheduled 1/9/27\nLocation Northtown\nScheduled 1/6/27\nLamp Location shelf", Zdz_Inference_Dates::text_of( $doc ) );
		$this->assertSame( "Location Northtown\nScheduled 1/6/27\nLamp Location shelf", Zdz_Inference_Dates::text_of( $doc, 'location' ) );
	}

	public function test_a_document_becomes_a_hint_without_a_word_of_its_text(): void {
		$doc = array( 'estimate_number' => '0001001', 'create_date' => '2026-12-10', 'notes' => '', 'lines' => array( array( 'name' => 'Casey Sampleton, 12 Sample St (AB)', 'description' => 'Scheduled 1/6 10 am' ) ) );
		$h   = Zdz_Inference_Dates::parse_doc( $doc, array( 'source' => 'estimate', 'tz_default' => 'UTC' ) );
		$this->assertSame( array( 'date' => '2027-01-06', 'time' => '10:00', 'tz' => 'UTC', 'assignee' => 'AB', 'confidence' => 'high', 'basis' => 'Est #0001001' ), $h );
		$doc = array( 'invoice_number' => '111', 'create_date' => '2026-12-10', 'lines' => array( array( 'name' => 'Install', 'description' => 'Tue Jan 5' ) ) );
		$h   = Zdz_Inference_Dates::parse_doc( $doc, array( 'source' => 'own_invoice' ) );
		$this->assertSame( array( '2027-01-05', 'medium', 'Inv #111' ), array( $h['date'], $h['confidence'], $h['basis'] ) );
		$h = Zdz_Inference_Dates::parse_doc( array( 'notes' => 'Not yet scheduled' ), array( 'source' => 'estimate' ) );
		$this->assertArrayNotHasKey( 'date', $h );
		$this->assertArrayHasKey( 'diag', $h, 'a word for the day and no day is worth one line in the log' );
		$this->assertSame( array(), Zdz_Inference_Dates::parse_doc( array( 'notes' => 'Thank you' ) ) );
	}

	public function test_it_is_off_until_the_business_says_so(): void {
		$this->assertSame( array(), Zdz_Inference_Dates::register( array() ) );
		$GLOBALS['zdz_test_options'][ Zdz_Inference_Dates::OPTION ] = array( 'on' => true );
		$this->assertArrayHasKey( 'install_date', Zdz_Inference_Dates::register( array() ) );
		$this->assertSame( 'mine', Zdz_Inference_Dates::register( array( 'install_date' => 'mine' ) )['install_date'], 'a parser of the business\'s own stays' );
	}

	public function test_the_setting_is_checked_part_by_part(): void {
		$bad = array();
		$got = Zdz_Inference_Dates::clean( array( 'on' => '1', 'words' => 'fitted , visit,, visit', 'skip' => array( '<b>' ), 'line' => 'Location', 'days' => 5, 'colour' => 1 ), $bad );
		$this->assertSame( array( 'on' => true, 'words' => array( 'fitted', 'visit' ), 'line' => 'Location' ), $got );
		$this->assertSame( array( 'skip', 'days', 'colour' ), array_keys( $bad ) );
		$GLOBALS['zdz_test_options'][ Zdz_Inference_Dates::OPTION ] = array( 'words' => array(), 'days' => 90 );
		$s = Zdz_Inference_Dates::settings();
		$this->assertSame( array( Zdz_Inference_Dates::LISTS['words'], 90, false, '' ), array( $s['words'], $s['days'], $s['on'], $s['line'] ) );
	}

	public function test_a_pack_sets_it(): void {
		$c = Zdz_Inference_Dates::pack_consumer( array() )['schedule-paperwork'];
		$this->assertSame( array( 'rules' => array( 'schedule_paperwork' ) ), $c['paths'] );
		$GLOBALS['zdz_test_options'][ Zdz_Inference_Dates::OPTION ] = array( 'line' => 'Location' );
		$files = array( 'rules' => array( 'schedule_paperwork' => array( 'on' => true, 'words' => array( 'Termin' ), 'days' => 5 ) ) );
		$rows  = ( $c['preview'] )( $files );
		$this->assertContains( 'schedule_paperwork.days', array_column( array_filter( $rows, static function ( $r ) { return 'refused' === ( $r['kind'] ?? '' ); } ), 'path' ) );
		$this->assertContains( 'schedule_paperwork.on', array_column( $rows, 'path' ) );
		$plan = Zdz_Inference_Dates::pack_plan( array( 'schedule_paperwork' => 'yes' ) );
		$this->assertSame( array( array(), 1 ), array( $plan['writes'], count( $plan['refused'] ) ) );
	}
}
