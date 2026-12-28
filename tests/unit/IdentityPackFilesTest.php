<?php
/**
 * The files of an Identity Pack as people really write them:
 *
 *   - the profile's values go through the check of the Business Profile's own form; one that fails is refused with its
 *     reason, and the rest is kept;
 *   - a hand-written profile may use the longer schema's names ("postcode"); what the profile does not know is reported
 *     and never written;
 *   - a postal code or a phone number that starts with a zero keeps it; an apostrophe or a quotation mark inside quotes
 *     does not end the text;
 *   - a file from an editor that marks it as UTF-8 is read; one in another encoding is said, not stored; lines the
 *     reader makes nothing of are named by their number, and the shipped example has none.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

final class IdentityPackFilesTest extends TestCase {

	public function test_pages_for_visitors_are_a_yes_or_a_no(): void {
		foreach ( array( 'true' => 'yes', 'false' => '', '"yes"' => 'yes', '"off"' => '' ) as $said => $kept ) {
			$n = self::profile( "domains:\n  marketing: www.example.com\n  public_pages: {$said}\nidentity:\n  display_name: Example Co" );
			$this->assertSame( array( $kept, array() ), array( $n['values']['web']['public_pages'], $n['refused'] ), "the longer schema: {$said}" );
			$n = self::profile( "web:\n  public_pages: {$said}" );
			$this->assertSame( $kept, $n['values']['web']['public_pages'], "the profile's own: {$said}" );
		}
		$n = self::profile( "web:\n  public_pages: perhaps" );
		$this->assertStringContainsString( 'yes or no', $n['refused']['web.public_pages'] );
		$this->assertArrayNotHasKey( 'web', $n['values'] );
		$this->assertSame( '', ZDZ_Business_Profile::defaults()['web']['public_pages'], 'nobody asked: no' );
	}

	private static function profile( string $yaml ): array {
		return ZDZ_Identity_Pack::normalize_profile( ZDZ_Identity_Pack::parse_yaml( $yaml ) );
	}

	public function test_a_value_the_form_would_refuse_is_refused_with_its_reason(): void {
		$n = self::profile( "locale:\n  timezone: Mars/Olympus\n  currency: money\n  date_format: zz\n  units: cubits\n  time_format: noon\n  number_format: \"1 2 3\"\ncontact:\n  email: office\n  phone: \"555-0100\"\nbrand:\n  color_tokens:\n    brand_ramp:\n      \"500\": red\n      \"600\": \"#115E59\"" );
		$this->assertSame( array( 'brand.ramp.500', 'contact.email', 'locale.currency', 'locale.date_format', 'locale.number_format', 'locale.time_format', 'locale.timezone', 'locale.units' ), ( static function ( $k ) { sort( $k ); return $k; } )( array_merge( array_keys( $n['refused'] ), in_array( 'contact.email', $n['unconsumed'], true ) ? array( 'contact.email' ) : array() ) ) );
		$this->assertStringContainsString( '"red" is not a color', $n['refused']['brand.ramp.500'] );
		$this->assertSame( array( 'ramp' => array( 600 => '#115E59' ) ), $n['values']['brand'] );
		$this->assertArrayNotHasKey( 'locale', $n['values'] );
		$n = self::profile( "contact:\n  email: office\nsenders:\n  alerts:\n    email: alerts@example.com\nlocale:\n  timezone: europe/berlin\nbrand:\n  logo:\n    wide:\n      dark: /wp-content/uploads/logo.png" );
		$this->assertSame( array( 'contact.email' ), array_keys( $n['refused'] ) );
		$this->assertSame( array( 'senders' => array( 'alerts' => array( 'email' => 'alerts@example.com' ) ), 'locale' => array( 'timezone' => 'Europe/Berlin' ), 'brand' => array( 'logo' => array( 'wide' => array( 'dark' => '/wp-content/uploads/logo.png' ) ) ) ), $n['values'] );
	}

	public function test_a_hand_written_profile_may_mix_the_two_schemas_and_nothing_unknown_is_written(): void {
		$n = self::profile( "identity:\n  trading_name: Example Lamps\n  motto: Bright\n  industry_descriptor: Lamp repairs\ncontact:\n  address:\n    street: 1 Example Way\n    postcode: \"0001\"\nphone: 5\nnotices:\n  usage_records: Our own notice" );
		$this->assertSame( 'profile', $n['schema'] );
		$this->assertSame( array( 'trading_name' => 'Example Lamps', 'industry' => 'Lamp repairs' ), $n['values']['identity'] );
		$this->assertSame( array( 'street' => '1 Example Way', 'postal' => '0001' ), $n['values']['contact']['address'] );
		$this->assertSame( 'Our own notice', $n['values']['notices']['usage_records'] );
		$this->assertSame( array( 'identity.motto', 'phone' ), $n['unconsumed'] );
		$this->assertArrayNotHasKey( 'phone', $n['values'] );
		$this->assertSame( array( 'identity', 'contact' ), ZDZ_Identity_Pack::normalize_profile( array( 'identity' => 'a word', 'contact' => 7 ) )['unconsumed'] );
	}

	public function test_zeros_quotes_and_apostrophes_survive(): void {
		$p = ZDZ_Identity_Pack::parse_yaml( "a: 02139\nb: 0\nc: 120\nd: -5\ne: 'Ana''s Lamps'   # hers\nf: \"The \\\"Old\\\" Mill\"\ng: \"^\\d{5}$\"\nh: \"C:\\dir\\\"\ni: 'it''s: fine'\nj: 99999999999999999999" );
		$this->assertSame( array( 'a' => '02139', 'b' => 0, 'c' => 120, 'd' => -5, 'e' => "Ana's Lamps", 'f' => 'The "Old" Mill', 'g' => '^\d{5}$', 'h' => 'C:\dir\\', 'i' => "it's: fine", 'j' => '99999999999999999999' ), $p );
	}

	public function test_an_inline_list_or_map_may_go_on_over_the_next_lines(): void {
		$p = ZDZ_Identity_Pack::parse_yaml( "one:\n  - { sku: EX-1, label: \"A, b\",\n      # a note\n      dims: { w: 10 } }   # done\n  - { sku: EX-2 }\nwords: [red,\n  green]\nlast: 1\nopen: [never\nafter: 2" );
		$this->assertSame( array( array( 'sku' => 'EX-1', 'label' => 'A, b', 'dims' => array( 'w' => 10 ) ), array( 'sku' => 'EX-2' ) ), $p['one'] );
		$this->assertSame( array( array( 'red', 'green' ), 1, '[never', 2 ), array( $p['words'], $p['last'], $p['open'], $p['after'] ) );
	}

	public function test_a_file_that_cannot_be_read_is_said(): void {
		$dir = sys_get_temp_dir() . '/zdz-pack-files-' . getmypid();
		mkdir( $dir );
		file_put_contents( $dir . '/profile.yml', "\xEF\xBB\xBFidentity:\n  trading_name: \"Caf\u{00E9}\"\n" );
		file_put_contents( $dir . '/org.yml', "roles:\n  - slug: zdz_sales\n    label: \"Ren\xE9\"\n" );
		file_put_contents( $dir . '/rules.json', '{"a": 1,}' );
		try {
			$this->assertSame( array( 'identity' => array( 'trading_name' => "Caf\u{00E9}" ) ), ZDZ_Identity_Pack::read_file( $dir, 'profile' ) );
			$this->assertNull( ZDZ_Identity_Pack::read_file( $dir, 'org' ), 'letters in another encoding could not be stored' );
			$m = new ReflectionMethod( 'ZDZ_Identity_Pack', 'file_troubles' );
			$m->setAccessible( true );
			$said = $m->invoke( null, $dir, array( 'profile.yml', 'org.yml', 'rules.json', 'notes.txt' ) );
			$this->assertCount( 2, $said );
			$this->assertStringContainsString( 'org.yml could not be read', $said[0] );
			$this->assertStringContainsString( 'rules.json could not be read', $said[1] );
		} finally {
			foreach ( array( 'profile.yml', 'org.yml', 'rules.json' ) as $f ) {
				unlink( $dir . '/' . $f );
			}
			rmdir( $dir );
		}
	}

	public function test_lines_that_say_nothing_are_named(): void {
		$t = ZDZ_Identity_Pack::yaml_troubles( "---\n# a pack\nidentity:\n\ttrading_name: Tabbed\n  tagline: \"Unclosed\n  legal_name: |\n    several\nlist:\n  - https://example.com/a\n  - \"Warranty: two years\"\n  - { a: 1 }\n  - [1,\n    2]\n  -\n    b: it's\nkey:value\nlast: [1, 2\n" );
		$this->assertSame( array( 'Line 4', 'Line 5', 'Line 6', 'Line 7', 'Line 17' ), array_map( static function ( $x ) { return preg_replace( '/^(Line \d+).*$/', '$1', $x ); }, $t ) );
		foreach ( glob( dirname( __DIR__, 2 ) . '/zorderz/identity-packs/*/*.yml' ) as $f ) {
			$this->assertSame( array(), ZDZ_Identity_Pack::yaml_troubles( (string) file_get_contents( $f ) ), basename( $f ) );
		}
		preg_match_all( '/^```yaml\n(.*?)^```$/ms', (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/identity-packs/README.md' ), $m );
		$this->assertGreaterThan( 10, count( $m[1] ) );
		foreach ( $m[1] as $sample ) {
			$this->assertSame( array(), ZDZ_Identity_Pack::yaml_troubles( $sample ), substr( $sample, 0, 60 ) );
		}
	}
}
