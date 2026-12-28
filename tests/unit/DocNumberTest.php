<?php
/**
 * What the number of an invoice or an estimate can look like: one rule (ZDZ_Doc_Number) for every app, and none of them
 * with a narrower one of its own. Its second half is in hub/tests/test_doc_number.py: the hub takes the same numbers.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-phrases.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-actions.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-projects.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-notes.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-added-measurements.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/messaging/includes/class-zim-preview-cards.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-doc-route.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-feed.php';

final class DocNumberTest extends TestCase {

	/** The same lists as in hub/tests/test_doc_number.py. */
	const YES = array( '1042', '0001042', 'INV-7', '2026/0014', '2026.0014', 'A_12', 'RE 2026 0014', 'Nº 12', '№ 7/ž', '請求-3', '2026:14', 'K#3', 'A', '0', '-12' );
	const NO  = array( '', ' ', '-', '/', ' 12', '12 ', '#', "12\n", '12<b>', '12"', "12'", '12&3', '12,13', '12\\3', '12;13', '(12)', '12%', 'see the paper file', 'asked for 12 on Monday', 'RE  7', '000 123' );

	public function test_what_is_a_number(): void {
		foreach ( self::YES as $n ) {
			$this->assertTrue( ZDZ_Doc_Number::ok( $n ), $n );
		}
		foreach ( self::NO as $n ) {
			$this->assertFalse( ZDZ_Doc_Number::ok( $n ), json_encode( $n ) );
		}
		$this->assertTrue( ZDZ_Doc_Number::ok( str_repeat( 'ž', 40 ) ) );
		$this->assertFalse( ZDZ_Doc_Number::ok( str_repeat( '1', 41 ) ) );
		$this->assertFalse( ZDZ_Doc_Number::ok( null ) );
		$this->assertFalse( ZDZ_Doc_Number::ok( array( '12' ) ) );
		$this->assertFalse( ZDZ_Doc_Number::ok( "12\xff" ), 'broken text is no number' );
	}

	public function test_the_same_document_and_another_one(): void {
		$this->assertSame( array( '1042', 'Nº 12', '', '', '' ), array_map( array( 'ZDZ_Doc_Number', 'bare' ), array( ' #1042 ', 'Nº 12', '#', '<b>', 'the blue one' ) ) );
		$this->assertSame( '', ZDZ_Doc_Number::bare( 'abc' ), 'a word that somebody typed' );
		$this->assertTrue( ZDZ_Doc_Number::same( '0001042', '1042' ) );
		$this->assertTrue( ZDZ_Doc_Number::same( 'inv-7', 'INV-7' ) );
		$this->assertTrue( ZDZ_Doc_Number::same( 'Ž-1', 'ž-1' ) );
		$this->assertFalse( ZDZ_Doc_Number::same( '2026/14', '2026-14' ) );
		$this->assertFalse( ZDZ_Doc_Number::same( '', '' ) );
		$this->assertSame( '0', ZDZ_Doc_Number::key( '000' ) );
		$this->assertSame( '1042b', ZDZ_Doc_Number::clean( '1042"b' ) );
		$this->assertSame( '', ZDZ_Doc_Number::clean( str_repeat( '9', 41 ) ), 'never cut to another number' );
	}

	/** Every number that the Estimates app's own template can write is a number here too. */
	public function test_our_own_invoice_numbers_are_among_them(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-invoice-numbers.php';
		foreach ( array( '{YYYY}-{NNNN}', '{YY}{MM}/{NN}', 'INV_{NNNNN}', 'RE {YYYY}.{N}', 'K#{NNN}' ) as $t ) {
			$this->assertNotNull( ZEST_Invoice_Numbers::clean( $t ), $t );
			$this->assertTrue( ZDZ_Doc_Number::ok( ZEST_Invoice_Numbers::write( strtr( $t, array( '{YYYY}' => '2026', '{YY}' => '26', '{MM}' => '09' ) ), 14 ) ), $t );
		}
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function typed(): array {
		return array(
			'plain'                 => array( 'open estimate 1042', '1042' ),
			'with a sign'           => array( 'print #1042 please', '1042' ),
			'a year and a number'   => array( 'open estimate 2026-0042', '2026-0042' ),   // "2026" alone is another document
			'a slash'               => array( 'send invoice 2026/0042 now', '2026/0042' ),
			'the year last'         => array( 'open invoice 14/2026', '14/2026' ),
			'letters in front'      => array( 'open invoice inv-1042', 'inv-1042' ),
			'at the end of a line'  => array( 'open invoice 2026/0042.', '2026/0042' ),
			'a day'                 => array( 'schedule the job 10/12/2026', '' ),
			'a day the other way'   => array( 'schedule the job 2026-10-12', '' ),
			'a time'                => array( 'move the job 10:30', '' ),
			'a small number'        => array( 'open job 12', '' ),
			'a fraction'            => array( 'job 1/2', '' ),
			'a letter behind'       => array( 'send estimate 1042-b', '1042-b' ),
			'a word behind'         => array( 'send estimate 1042-please', '' ),
			'a day, year first'     => array( 'schedule the job 2026/10/12', '' ),
			'a phone number'        => array( 'call number 555-0142', '' ),
			'a long phone number'   => array( 'call number 555-555-0142', '' ),
			'a price'               => array( 'quote 1250.50 for the door', '' ),
			'a year with a dot'     => array( 'open invoice 2026.14', '2026.14' ),
		);
	}

	/** @dataProvider typed */
	public function test_a_number_in_a_typed_sentence( string $said, string $number ): void {
		$this->assertSame( $number, ZDZ_Ask_Actions::number_in( strtolower( $said ) ) );
	}

	public function test_a_question_about_one_document(): void {
		foreach ( array(
			'show me invoice 1042'            => array( 'invoice', '1042' ),
			'show me invoice 2026/0014'       => array( 'invoice', '2026/0014' ),
			'what is on estimate INV_2026.14' => array( 'estimate', 'INV_2026.14' ),
			'is invoice #14/2026 paid?'       => array( 'invoice', '14/2026' ),
			'show me invoice 1042.'           => array( 'invoice', '1042' ),
			'show me invoice 1042-A'          => array( 'invoice', '1042-A' ),
			'show me invoice 7'               => null,
			'show me invoice 10/12/2026'      => null,
			'show me invoice 2026-10-12'      => null,
		) as $q => $want ) {
			$this->assertSame( $want, ZANA_Doc_Route::asked( $q ), $q );
		}
	}

	public function test_a_job_goes_by_its_estimates_number(): void {
		foreach ( array( '1042' => '1042', 'est:1042' => '1042', 'est:2026/0014' => '2026/0014', 'RE 2026.14' => 'RE 2026.14', 'lead:12' => '', 'inv:12' => '', 'project:p-1' => '', 'est:' => '' ) as $key => $number ) {
			$this->assertSame( $number, preg_match( ZPREP_Projects::BY_NUMBER, (string) $key, $m ) ? $m[1] : '', (string) $key );
		}
	}

	/** A note on a customer's lead says which estimate its measurements are of; the readers take the whole number. */
	public function test_a_note_names_one_estimate(): void {
		foreach ( array( 'Estimate #: 1001' => '1001', 'Estimate #: 2026/0014' => '2026/0014', "Estimate #: INV_7\nTeam: A" => 'INV_7', 'Estimate #: 1001 (Casey)' => '1001', 'Estimate #: 1001.' => '1001', 'Estimate #: none' => '', 'Estimate 1001' => '' ) as $note => $n ) {
			$this->assertSame( $n, ZPREP_Notes::estimate_number( $note ), $note );
		}
		$this->assertSame( '2026/0014', ZPREP_Notes::block_number( 'Measured for estimate 2026/0014, two doors' ) );
		foreach ( array( array( 'Estimate #1042 sent', '1042', true ), array( 'estimate 0001042', '1042', true ), array( 'Estimate #1042', '10', false ), array( 'Estimate #10/2026', '10', false ), array( 'Estimate #10/2026 sent', '10/2026', true ), array( 'Estimate #10/2026', '10/20', false ), array( 'Estimate #1042.', '1042', true ), array( 'Estimate #1042A', '1042', false ) ) as $t ) {
			$this->assertSame( $t[2], ZEST_Added_Measurements::text_names_estimate( $t[0], $t[1] ), "$t[0] | $t[1]" );
		}
	}

	/** In a message only "#1234" opens a document; the beginning of another number never does. */
	public function test_a_message_never_names_half_a_number(): void {
		foreach ( array( 'see #1234' => array( 1234 ), '#1234, #1235.' => array( 1234, 1235 ), '#1234/26' => array(), '#2026/0014 and #1234' => array( 1234 ), '#2026-0014' => array(), 'is it #1234? yes' => array( 1234 ), '#1234-A' => array(), '#1234 - A' => array( 1234 ) ) as $body => $refs ) {
			$this->assertSame( $refs, ZIM_Preview_Cards::extract_refs( $body ), $body );
		}
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/messaging/assets/js/widget.js' );
		$this->assertSame( 2, substr_count( $js, '#(\\d{3,8})(?!\\d|[./_-][0-9A-Za-z]|:\\d)/g' ), 'the page and the server read the same' );
	}

	/** A hub before 2.2.0 refuses a whole part for one number that it does not know. */
	public function test_an_older_hub_gets_only_what_it_can_read(): void {
		$hub = static function ( ?string $version ) {
			return new class( $version ) {
				public $calls = 0;
				private $v;
				public function __construct( $v ) { $this->v = $v; }
				public function call( ...$x ) {
					$this->calls++;
					return null === $this->v ? array( 'ok' => false ) : array( 'ok' => true, 'data' => array( 'hub_version' => $this->v ) );
				}
			};
		};
		$all = array( 1042, 'INV-7', '2026/0014' );
		$this->assertSame( array( '1042', 'INV-7', '2026/0014' ), ZCH_Feed::hub_takes( $hub( '2.2.0' ), $all ) );
		$this->assertSame( array( '1042', 'INV-7' ), ZCH_Feed::hub_takes( $hub( '2.1.2' ), $all ) );
		$this->assertSame( array( '1042', 'INV-7' ), ZCH_Feed::hub_takes( $hub( null ), $all ) );
		ZCH_Feed::hub_takes( $hub( '2.1.2' ), $all, $said );
		$this->assertTrue( $said );
		ZCH_Feed::hub_takes( $hub( null ), $all, $said );
		$this->assertFalse( $said, 'it did not answer: nobody knows yet' );
		$plain = $hub( '2.1.2' );
		$this->assertSame( array( '1042' ), ZCH_Feed::hub_takes( $plain, array( '1042' ) ) );
		$this->assertSame( 0, $plain->calls, 'plain numbers need no question' );
	}

	/** Nobody writes a narrower rule beside it again. */
	public function test_no_app_has_a_rule_of_its_own(): void {
		$own = array(
			'/\[A-Za-z0-9-\]\{1,\d+\}/',                                              // "it is a number when it is this"
			'/preg_replace\([^;]*\[\^[^\]]*\][^;]*(?:doc_num|_number|\$num\b|estimate_num)/',   // "a number is what is left of it"
			'/(?:Estimate|Invoice)[^\'"]{0,24}\(\\\\?d\+\)/i',                          // "the digits behind the word"
		);
		$known = array(
			'class-zch-feed.php'            => 'what a Charts hub before 2.2.0 reads',
			'class-zagr-storage.php'        => 'the name of a file',
			'class-zagr-pdf-paper.php'      => 'a line of the log',
			'class-zest-crm-keep.php'       => 'a line of the log',
			'class-zest-returning-client.php' => 'a line of the log',
			'class-zest-measurements-add.php' => 'the name of a file',
			'class-zest-dashboard.php'      => 'the name of a file',
			'class-zdz-core-review-bridge.php' => 'the name of a header',
			'class-zrp-plan.php'            => 'the unit of an address',
			'class-zch-config.php'          => 'the names in a setting',
			'class-zest-billing-doc.php'    => 'the id in an address',
		);
		$bad = array();
		foreach ( array( 'zorderz', 'zorderz-apps', 'hub/zorderz_hub' ) as $dir ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/' . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( ! preg_match( '/\.(?:php|js|py)$/', (string) $f ) || preg_match( '#/(?:vendor|bundled|tests)/|\.min\.js$#', (string) $f ) || isset( $known[ $f->getFilename() ] ) ) {
					continue;
				}
				foreach ( file( (string) $f ) as $i => $line ) {
					foreach ( $own as $re ) {
						if ( ! preg_match( '/^\s*(?:\*|\/\/)/', $line ) && preg_match( $re, $line ) ) {
							$bad[] = $f . ':' . ( $i + 1 ) . ' ' . substr( trim( $line ), 0, 160 );
						}
					}
				}
			}
		}
		$this->assertSame( array(), $bad, 'ZDZ_Doc_Number says what a number is (docnumber.py in the hub)' );
	}
}
