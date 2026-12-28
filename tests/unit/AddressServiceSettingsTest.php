<?php
/**
 * Zorderz → Settings, "Addresses on the map": who finds the point of a street address, and the list of places a photo is
 * named from.
 *
 *   - Nothing is asked until an administrator chose a service; the choice reaches ZDZ_Geocoder, with the key only for a
 *     service of one's own; a staging copy asks nobody, except when a person tries one address.
 *   - An address for the own service has to be https, say where the street address goes, and not lead into a private net.
 *   - Another service means that what the one before could not find is asked again.
 *   - A list of places: each shape GeoNames offers, one's own, with what is no place left out; too many, or none, changes
 *     nothing; a photo named from an earlier list is looked up again.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/notify-media-stubs.php';
foreach ( array( 'core-crypto', 'geocoder', 'geocoder-settings', 'place-names', 'media-geocoder', 'media-exif-rest' ) as $zdz_adr ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $zdz_adr . '.php';
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}

final class AddressServiceSettingsTest extends TestCase {

	protected function setUp(): void {
		zdz_notify_test_reset();
		ZDZ_Geocoder::flush();
		$GLOBALS['wpdb'] = new class() {   // the audit log and the places table: written to, nothing in them
			public $prefix = 'wp_';
			public $last_error = '';
			public $insert_id = 1;
			public $sql = array();
			public function prepare( $q, ...$a ) { return $q; }
			public function query( $q ) { $this->sql[] = $q; return 0; }
			public function get_var( $q ) { return null; }
			public function get_row( $q, $o = null ) { return null; }
			public function get_results( $q, $o = null ) { return array(); }
			public function insert( ...$a ) { return 1; }
			public function update( ...$a ) { return 1; }
		};
	}

	protected function tearDown(): void {
		zdz_notify_test_reset();
		ZDZ_Geocoder::flush();
		unset( $GLOBALS['wpdb'] );
	}

	private function private_static( string $class, string $method, array $args = array() ) {
		$m = new ReflectionMethod( $class, $method );
		$m->setAccessible( true );
		return $m->invokeArgs( null, $args );
	}

	private function endpoint(): string {
		return $this->private_static( 'ZDZ_Geocoder_Settings', 'looks_up' ) ? $this->private_static( 'ZDZ_Geocoder_Settings', 'endpoint' ) : '';
	}

	public function test_nobody_is_asked_until_somebody_chose(): void {
		$this->assertSame( 'off', ZDZ_Geocoder_Settings::choice()['service'] );
		$this->assertSame( '', $this->endpoint() );
		$this->assertFalse( ZDZ_Geocoder_Settings::save( array() )[1], 'a form with nothing chosen changes nothing' );
		$this->assertArrayNotHasKey( ZDZ_Geocoder_Settings::OPT, $GLOBALS['zdz_test_options'] ?? array() );

		$this->assertTrue( ZDZ_Geocoder_Settings::save( array( 'service' => 'census', 'address' => '' ) )[1] );
		$this->assertStringStartsWith( 'https://geocoding.geo.census.gov/', $this->endpoint() );
		$this->assertSame( 'us-census', $this->private_static( 'ZDZ_Geocoder_Settings', 'label' ) );
		$GLOBALS['zdz_test_options'][ ZDZ_Geocoder::SCHEMA_OPTION ] = ZDZ_Geocoder::SCHEMA_VERSION;
		ZDZ_Geocoder_Settings::save( array( 'service' => 'census', 'address' => '' ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->sql, 'the same choice again forgets nothing' );
		ZDZ_Geocoder_Settings::save( array( 'service' => 'off' ) );
		$this->assertSame( '', $this->endpoint() );
		$this->assertStringStartsWith( 'DELETE FROM `wp_zdz_places` WHERE status IN', $GLOBALS['wpdb']->sql[0], 'another one may know what this one did not' );
	}

	public function test_a_service_of_ones_own(): void {
		$own = 'https://geo.example.com/search?q={query}&key={secret}';
		$this->assertTrue( ZDZ_Geocoder_Settings::save( array( 'service' => 'own', 'address' => " $own " ) )[1] );
		$this->assertSame( $own, $this->endpoint() );
		$this->assertSame( 'geo.example.com', $this->private_static( 'ZDZ_Geocoder_Settings', 'label' ) );
		$this->assertSame( 'as it was', ZDZ_Geocoder_Settings::secret( 'as it was', 'secret://another' ), 'no other key is answered for' );
		$this->assertArrayHasKey( 'geocoder', ZDZ_Geocoder_Settings::credentials_service( array() ) );
		ZDZ_Geocoder_Settings::save( array( 'service' => 'census', 'address' => 'half an addr' ) );
		$this->assertSame( array( 'service' => 'census', 'address' => $own ), ZDZ_Geocoder_Settings::choice(), 'an address that is not used and does not read right is not kept' );
		$GLOBALS['zdz_test_options'][ ZDZ_Geocoder_Settings::OPT ] = array( 'service' => 'own', 'address' => 'http://geo.example.com/?q={query}' );
		$this->assertSame( 'off', ZDZ_Geocoder_Settings::choice()['service'], 'a stored one that is not allowed is not asked' );
	}

	/** @dataProvider addresses */
	public function test_which_addresses_can_be_ones_own( string $url, bool $ok ): void {
		$this->assertSame( $ok, '' === ZDZ_Geocoder_Settings::address_error( $url, false ), $url );
		if ( ! $ok ) {
			$this->assertFalse( ZDZ_Geocoder_Settings::save( array( 'service' => 'own', 'address' => $url ) )[1] );
			$this->assertArrayNotHasKey( ZDZ_Geocoder_Settings::OPT, $GLOBALS['zdz_test_options'] ?? array(), 'and nothing is changed' );
		}
	}

	public static function addresses(): array {
		return array(
			'a search'             => array( 'https://geo.example.com/search?q={query}&format=json', true ),
			'in the path, a port'  => array( 'https://geo.example.com:8443/v1/{query}.json?k={secret}', true ),
			'empty'                => array( '', false ),
			'not over https'       => array( 'http://geo.example.com/?q={query}', false ),
			'nowhere to put it'    => array( 'https://geo.example.com/search', false ),
			'the host from it'     => array( 'https://{query}.example.com/?q={query}', false ),
			'a name in the host'   => array( 'https://me:pw@geo.example.com/?q={query}', false ),
			'another placeholder'  => array( 'https://geo.example.com/?q={query}&k={key}', false ),
			'a space'              => array( 'https://geo.example.com/?q={query}&x=a b', false ),
			'a script'             => array( 'javascript:alert({query})', false ),
		);
	}

	public function test_a_private_net_is_refused_when_it_is_typed(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-outbound.php';
		$this->assertNotSame( '', ZDZ_Geocoder_Settings::address_error( 'https://192.168.1.5/?q={query}' ) );
		$this->assertNotSame( '', ZDZ_Geocoder_Settings::address_error( 'https://localhost/?q={query}' ) );
	}

	public function test_trying_one_address_needs_a_service(): void {
		$this->assertFalse( ZDZ_Geocoder_Settings::try_one( array( 'try' => '12 Example Way, Springfield' ) )[1] );
		$this->assertFalse( ZDZ_Geocoder_Settings::try_one( array( 'try' => '  ' ) )[1] );
	}

	/* ── place names ──────────────────────────────────────────────────────── */

	/** @dataProvider lines */
	public function test_each_shape_of_list( string $raw, string $kept ): void {
		$this->assertSame( $kept, ZDZ_Place_Names::line( $raw ) );
	}

	public static function lines(): array {
		$dump = static function ( string $class, string $region ): string {
			return implode( "\t", array( '1001', 'Sampletown', 'Sampletown', 'Sample Town,Sampleton', '40.5', '-90.25', $class, 'PPL', 'US', '', $region, '', '', '', '1200', '', '180', 'America/Chicago', '2026-01-01' ) );
		};
		return array(
			'a place file'             => array( $dump( 'P', 'EX' ) . "\n", "Sampletown\t40.5\t-90.25\tPPL\tEX\tUS\t\t" ),
			'a region that is a number' => array( $dump( 'P', '07' ), "Sampletown\t40.5\t-90.25\tPPL\t\tUS\t\t" ),
			'a river'                  => array( $dump( 'H', 'EX' ), '' ),
			'a postal code file'       => array( "ES\t00001\tSampletown\tExample\tEX\t\t\t\t\t40.5\t-3.25\t4", "Sampletown\t40.5\t-3.25\tPPL\tEX\tES\t00001\t" ),
			'one\'s own, with tabs'    => array( "Uptown\t40.6\t-90.3\tPPLX\tEX\tUS\t00002\tSampletown", "Uptown\t40.6\t-90.3\tPPLX\tEX\tUS\t00002\tSampletown" ),
			'one\'s own, with commas'  => array( '"Old Town, North",40.6,-90.3', "Old Town, North\t40.6\t-90.3\t\t\t\t\t" ),
			'a heading'                => array( 'name,latitude,longitude', '' ),
			'a remark'                 => array( '# my places', '' ),
			'no such latitude'         => array( 'Nowhere,140.6,-90.3', '' ),
			'null island'              => array( 'Nowhere,0,0', '' ),
			'empty'                    => array( "\r\n", '' ),
		);
	}

	public function test_a_photo_named_from_an_earlier_list_is_looked_up_again(): void {
		$older = static function ( array $meta, string $list ): bool { return ZDZ_Media_Exif_REST::from_older_list( $meta, $list ); };
		$found = array( 'label' => 'Sampletown', 'provider' => 'offline-local' );
		$this->assertFalse( $older( array( 'geo_place' => $found ), '' ), 'the sample, as before' );
		$this->assertTrue( $older( array( 'geo_place' => $found ), 'abc' ) );
		$this->assertTrue( $older( array( 'geo_place' => array() ), 'abc' ), 'not found in the sample: the new list may know it' );
		$this->assertFalse( $older( array( 'geo_place' => array(), 'geo_list' => 'abc' ), 'abc' ), 'and once is enough' );
		$this->assertFalse( $older( array( 'geo_place' => array( 'label' => 'x', 'provider' => 'self-hosted-osm' ) ), 'abc' ), 'a resolver of the business\'s own knows better' );
	}

	public function test_the_kept_list_is_only_ever_a_file_of_its_own(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Place_Names::OPT ] = array( 'file' => '../../wp-config.php' );
		$this->assertNull( ZDZ_Place_Names::kept() );
		$this->assertSame( '/the/sample.tsv', ZDZ_Place_Names::path( '/the/sample.tsv' ) );
		$this->assertSame( '', ZDZ_Place_Names::mark() );
	}
}
