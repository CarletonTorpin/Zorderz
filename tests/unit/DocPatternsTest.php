<?php
/**
 * How the place, the seller, and the reference are written on a document: plainly on a new site, and on one from before
 * 2.2 as its papers always had them. Both read the papers of either.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-db.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-salesperson.php';

final class DocPatternsTest extends TestCase {

	/** The options before a test, put back after it. */
	private $was;

	protected function setUp(): void {
		$this->was = $GLOBALS['zdz_test_options'] ?? null;
		$this->site();
	}

	protected function tearDown(): void {
		if ( null === $this->was ) {
			unset( $GLOBALS['zdz_test_options'] );
		} else {
			$GLOBALS['zdz_test_options'] = $this->was;
		}
		ZDZ_Doc_Conventions::flush();
	}

	/** A site with these options and nothing else, after its first page. */
	private function site( array $options = array(), bool $page = true ): void {
		$GLOBALS['zdz_test_options'] = $options;
		ZDZ_Doc_Conventions::flush();
		if ( $page ) {
			ZDZ_Doc_Conventions::keep();
		}
	}

	/** Its conventions, with the seller's line switched on. */
	private static function signs( array $own = array() ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ] = array_replace_recursive( array( 'estimate' => array( 'provenance_line' => array( 'enabled' => true ) ) ), $own );
		ZDZ_Doc_Conventions::flush();
	}

	/** What a document says here: the place, the place with a note, the seller, a reference without a code, with one, and with a source. */
	private static function paper(): array {
		return array(
			ZDZ_Doc_Conventions::build_location_line( 'Springfield', array( 'AB' ) ),
			ZDZ_Doc_Conventions::build_location_line( 'Springfield', array( 'AB', 'CD' ), 'back gate' ),
			ZDZ_Doc_Conventions::build_location_line( 'Springfield' ),
			ZDZ_Doc_Conventions::provenance_line( 'AB' ),
			ZDZ_Doc_Conventions::format_reference( array( 'postal' => '10001' ) ),
			ZDZ_Doc_Conventions::format_reference( array( 'postal' => '10001', 'category' => 'LA' ) ),
			ZDZ_Doc_Conventions::format_reference( array( 'postal' => '10001', 'category' => 'LA', 'source' => 'FA' ) ),
		);
	}

	const PLAIN  = array( 'Springfield (AB)', 'Springfield (AB & CD) back gate', 'Springfield', 'Prepared by: AB', '', '10001-LA', '10001-LA-FA' );
	const BEFORE = array( 'Springfield - (AB)', 'Springfield - (AB & CD) back gate', 'Springfield', 'Submitted by: AB', '10001', '10001-LA', '10001-LA-FA' );

	public function test_a_new_site_starts_plain(): void {
		$this->assertSame( array(), get_option( ZDZ_Doc_Conventions::KEPT ) );
		$this->assertSame( '', ZDZ_Doc_Conventions::provenance_line( 'AB' ), 'no line says who made it until the business wants one' );
		self::signs();
		$this->assertSame( self::PLAIN, self::paper() );
		$this->site( array( 'zdz_apps_version' => '2.2.0', 'zest_db_version' => ZEST_DB::DB_VERSION ) );
		$this->assertSame( array(), get_option( ZDZ_Doc_Conventions::KEPT ), 'the apps were there first' );
	}

	/** @dataProvider earlier_sites */
	public function test_a_site_from_before_goes_on_as_it_was( array $options ): void {
		$this->site( $options );
		$this->assertSame( ZDZ_Doc_Conventions::PATTERNS_BEFORE, get_option( ZDZ_Doc_Conventions::KEPT ), 'its patterns are in a setting of its own' );
		self::signs();
		$this->assertSame( self::BEFORE, self::paper() );
		$GLOBALS['zdz_test_options']['zdz_apps_version'] = '2.2.0';
		$GLOBALS['zdz_test_options']['zest_db_version']  = ZEST_DB::DB_VERSION;
		ZDZ_Doc_Conventions::keep();
		$this->assertSame( self::BEFORE, self::paper(), 'and so they stay' );
	}

	public static function earlier_sites(): array {
		return array(
			'the last version before it'       => array( array( 'zdz_apps_version' => '2.1.2', 'zest_db_version' => '1.28.0' ) ),
			'the first version'                => array( array( 'zdz_apps_version' => '1.1.0' ) ),
			'one that says it by its tables'   => array( array( 'zest_db_version' => '1.28.0' ) ),
			'one whose apps were updated first' => array( array( 'zdz_apps_version' => '2.2.0', ZDZ_Doc_Conventions::KEPT => ZDZ_Doc_Conventions::BEFORE ) ),
		);
	}

	/** Estimates' own update leaves the word; before the theme's next page it counts already. */
	public function test_the_apps_updated_ahead_of_the_theme(): void {
		$this->site( array(), false );
		ZEST_DB::keep_patterns( '' );
		ZEST_DB::keep_patterns( ZEST_DB::DB_VERSION );
		$this->assertNull( get_option( ZDZ_Doc_Conventions::KEPT, null ), 'a new site, and one that has this version already' );
		ZEST_DB::keep_patterns( '1.28.0' );
		$this->assertSame( ZDZ_Doc_Conventions::BEFORE, get_option( ZDZ_Doc_Conventions::KEPT ) );
		self::signs();
		$this->assertSame( self::BEFORE, self::paper() );
		ZDZ_Doc_Conventions::keep();
		ZEST_DB::keep_patterns( '1.28.0' );
		$this->assertSame( ZDZ_Doc_Conventions::PATTERNS_BEFORE, get_option( ZDZ_Doc_Conventions::KEPT ) );
	}

	/** @dataProvider both */
	public function test_a_businesss_own_patterns_stand_over_either( array $options ): void {
		$this->site( $options );
		self::signs( array( 'estimate' => array( 'location_line' => array( 'format' => '{initials} / {locality}' ), 'provenance_line' => array( 'template' => 'Sold by: {initials}' ) ), 'reference_code' => array( 'write_template' => '{category}.{postal}' ) ) );
		$this->assertSame( array( 'AB / Springfield', 'Sold by: AB', 'LA.10001' ), array( self::paper()[0], self::paper()[3], self::paper()[5] ) );
		self::signs( array( 'reference_code' => array( 'write_template' => '' ) ) );
		$this->assertSame( array( '', '' ), array( self::paper()[4], self::paper()[5] ), 'one that writes none' );
	}

	public static function both(): array {
		return array( 'a new site' => array( array() ), 'an updated one' => array( array( 'zdz_apps_version' => '2.1.2' ) ) );
	}

	public function test_reading_knows_the_papers_of_either(): void {
		$read = static function (): array {
			$out = array();
			foreach ( array( 'Springfield - (AB & CD) back gate', 'Springfield (AB & CD) back gate' ) as $line ) {
				$out[] = ZDZ_Doc_Conventions::parse_location_line( $line );
			}
			return $out;
		};
		$is    = static function ( string $line ): array {
			return array( ZDZ_Doc_Conventions::is_provenance_line( $line ), ZEST_Salesperson::provenance_codes( "Ring twice.\n" . $line ) );
		};
		$place = array( 'locality' => 'Springfield', 'party_codes' => array( 'AB', 'CD' ), 'note' => 'back gate' );
		$this->assertSame( array( $place, $place ), $read() );
		$this->assertSame( array( array( true, array( 'AB' ) ), array( true, array( 'AB' ) ) ), array( $is( 'Prepared by: AB' ), $is( 'submitted by: AB (office)' ) ) );
		$this->assertSame( array( false, array() ), $is( 'Checked by: AB' ) );
		$this->assertSame( "Hello\nSubmitted by: AB", ZDZ_Doc_Conventions::merge_provenance( "Hello\nSubmitted by: AB", 'Prepared by: CD' ), 'a paper names one person' );

		$this->site( array( 'zdz_apps_version' => '2.1.2' ) );
		$this->assertSame( array( $place, $place ), $read() );
		$this->assertSame( array( array( false, array() ), array( true, array( 'AB' ) ) ), array( $is( 'Prepared by: AB' ), $is( 'Submitted by: AB' ) ), 'an updated site takes no other line for one than it did' );
		self::signs( array( 'estimate' => array( 'provenance_line' => array( 'template' => 'Sold by: {initials}' ) ) ) );
		$this->assertSame( array( true, false ), array( $is( 'Sold by: AB' )[0], $is( 'Submitted by: AB' )[0] ) );
	}

	/** Whose sale it is stands on the paper: the code in its brackets is what Commission pays by. */
	public function test_commission_finds_the_seller_on_either_paper(): void {
		foreach ( array( array(), array( 'zdz_apps_version' => '2.1.2' ) ) as $options ) {
			$this->site( $options );
			$this->assertSame( array( 'AB', 'CD' ), ZCC_FreshBooks::harvest_codes( ZDZ_Doc_Conventions::build_location_line( 'Springfield', array( 'AB', 'CD' ), 'back gate' ) ) );
		}
	}

	public function test_moving_a_site(): void {
		$rule = new ReflectionMethod( 'ZDZ_Data_Portability', 'option_rule' );
		$rule->setAccessible( true );
		$this->assertTrue( $rule->invoke( null, ZDZ_Doc_Conventions::KEPT )['go'], 'what a site keeps goes along' );
		self::signs();
		foreach ( array( array( 'from_version' => '2.2.0' ), array( 'from_version' => '' ), array(), array( 'from_version' => '2.1.2', 'setup' => true ) ) as $result ) {
			ZDZ_Doc_Conventions::after_import( $result );
			$this->assertSame( self::PLAIN, self::paper(), json_encode( $result ) );
		}
		ZDZ_Doc_Conventions::after_import( array( 'from_version' => '2.1.2', 'setup' => false ) );
		$this->assertSame( self::BEFORE, self::paper(), 'a file of an earlier version could not say it' );
	}
}
