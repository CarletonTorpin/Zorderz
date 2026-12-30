<?php
/**
 * What is made outside this repository and counts on a name in it.
 *
 *   - A SETUP FILE is filled in on a page of somebody's own and may be read in a year later, by a newer Zorderz than the one
 *     it was made for (docs/INSTALL-FOR-AI.md, step 8D).
 *   - AN UPDATER on a running site finds a release's files by their names, and the theme and the apps by their folders.
 *
 * Neither changes when a name here does, and neither says anything: a price list stays empty, or a site hears of no update.
 *
 * WHEN THIS TEST FAILS after a change of yours, keep reading the old name beside the new one, and add a file in the new
 * shape here. Do not take the old one out.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-home-start.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-password-signin.php';

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}

final class SetupContractTest extends TestCase {

	/** A setup file as such a page writes it: format 1, with one row of each kind. */
	const FILE = '{
		"zorderz_data_bundle": { "format_version": 1, "generated_at": "2026-12-27T06:09:37.320Z", "source_url": "", "zorderz_version": "2.1.2", "made_with": "A setup page" },
		"options": {
			"zdz_business_profile": { "identity": { "trading_name": "Oak Street Handyman", "industry": "handyman services" }, "contact": { "phone": "555-0142", "email": "hello@example.com", "address": { "locality": "Springfield", "region": "IL", "country": "US" } }, "documents": { "payment_methods": [ "Check", "Cash" ] }, "brand": { "ramp": { "500": "#0365AE", "600": "#005493" } } },
			"zjob_solo_operator": 1,
			"zjob_rules": { "finish_photos": 0 },
			"zdz_home_choice": "alone",
			"zdz_home_apps": [ "estimate-creator", "jobs", "scheduler", "hours", "zdz-camera", "zdz-media", "zdz-notes" ],
			"zdz_home_day": "1",
			"zdz_second_way_in": "1"
		},
		"wp_settings": { "blogname": "Oak Street Handyman", "timezone_string": "America/Chicago", "permalink_structure": "/%postname%/" },
		"tables": {
			"zdz_pricing_schemes": [ { "id": "price-service-visit", "name": "Service visit", "method": "per_unit", "params": "{\"rate\":125}", "expression": "", "scope": "global", "cloned_from": "", "currency": "USD", "created_at": "2026-12-27 06:09:37", "updated_at": "2026-12-27 06:09:37" } ],
			"zdz_items": [ { "id": "service-visit", "type": "service", "subtype": "visits", "display_name": "Service visit", "aliases": "[\"service visit\"]", "negative_aliases": "[]", "attributes": "{}", "sellable": "standalone", "consumes": "[]", "pricing_scheme_id": "price-service-visit", "rules": "[]", "external_refs": "{}", "unit_noun_singular": "visit", "unit_noun_plural": "visits", "parent_item_id": "", "match_priority": 50, "countable": 1, "active": 1, "sort_order": 10, "created_at": "2026-12-27 06:09:37", "updated_at": "2026-12-27 06:09:37" } ]
		},
		"taxonomies": { "zdz_item_subtype": [ { "term_id": 0, "name": "Visits and labor", "slug": "visits", "description": "", "parent": 0, "meta": { "zdz_subtype_scope": [ "global" ], "zdz_subtype_type": [ "service" ], "zdz_subtype_priority": [ 50 ] } } ] }
	}';

	private static function read( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	private static function file(): array {
		return (array) json_decode( self::FILE, true, 512, JSON_THROW_ON_ERROR );
	}

	private static function ask( string $method, ...$with ) {
		$m = new ReflectionMethod( 'ZDZ_Data_Portability', $method );
		$m->setAccessible( true );
		return $m->invoke( null, ...$with );
	}

	/* ---------------------------------------------------------------- the setup file */

	public function test_it_is_known_as_a_setup_file_and_everything_in_it_goes_in(): void {
		$f = self::file();
		$this->assertTrue( self::ask( 'is_setup_file', $f, $f['zorderz_data_bundle'] ) );
		foreach ( array_keys( $f['options'] ) as $name ) {
			$this->assertTrue( ZDZ_Data_Portability::option_rule( $name )['go'], "the setting $name is left out: does its name sound like a key?" );
		}
		foreach ( array_keys( $f['tables'] ) as $table ) {
			$this->assertTrue( ZDZ_Data_Portability::is_importable_table( $table ), $table );
		}
		$this->assertSame( array(), array_diff( array_keys( $f['wp_settings'] ), self::ask( 'portable_wp_settings' ) ) );
		$this->assertTrue( self::ask( 'is_zorderz_object', 'zdz_item_subtype' ) );
	}

	public function test_every_column_of_its_prices_is_still_there(): void {
		$engine = self::read( 'zorderz/inc/class-zdz-item-engine.php' );
		foreach ( array( 'zdz_items' => '{$items}', 'zdz_pricing_schemes' => '{$schemes}' ) as $table => $as ) {
			$this->assertSame( 1, preg_match( '/CREATE TABLE IF NOT EXISTS `' . preg_quote( $as, '/' ) . '` \((.*?)\{\$charset\}/s', $engine, $m ), $table );
			foreach ( array_keys( self::file()['tables'][ $table ][0] ) as $column ) {
				$this->assertStringContainsString( "`$column` ", $m[1], "$table.$column" );
			}
		}
		foreach ( array( 'per_unit', "'zdz_item_subtype'", 'zdz_subtype_scope', 'zdz_subtype_type', 'zdz_subtype_priority' ) as $word ) {
			$this->assertStringContainsString( $word, $engine );
		}
	}

	public function test_each_setting_in_it_is_the_one_that_is_read(): void {
		$o = self::file()['options'];
		$this->assertArrayHasKey( ZDZ_Home_Start::CHOICE, $o );
		$this->assertArrayHasKey( ZDZ_Home_Start::APPS, $o );
		$this->assertArrayHasKey( ZDZ_Home_Start::DAY, $o );
		$this->assertArrayHasKey( ZDZ_Home_Start::SOLO, $o );
		$this->assertArrayHasKey( ZDZ_Password_Signin::OPTION, $o );
		$this->assertStringContainsString( "get_option( 'zjob_solo_operator'", self::read( 'zorderz-apps/apps/jobs/includes/class-zjob-jobs.php' ) );
		$rules = self::read( 'zorderz-apps/apps/jobs/includes/class-zjob-rules.php' );
		$this->assertMatchesRegularExpression( "/const OPTION\s*= 'zjob_rules';/", $rules );
		$this->assertMatchesRegularExpression( "/'finish_photos'\s*=> array\( \d+, 0,/", $rules, 'none is a number of photos too' );
		$profile = self::read( 'zorderz/inc/class-zdz-business-profile.php' );
		foreach ( array( 'identity', 'trading_name', 'industry', 'contact', 'phone', 'email', 'address', 'locality', 'region', 'country', 'documents', 'payment_methods', 'brand', 'ramp' ) as $key ) {
			$this->assertStringContainsString( "'$key'", $profile, $key );
		}
	}

	public function test_the_apps_it_puts_on_home_keep_their_ids(): void {
		$apps = '';
		foreach ( glob( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/*/{app.php,includes/*.php,inc/*.php}', GLOB_BRACE ) as $f ) {
			$apps .= (string) file_get_contents( $f );
		}
		$ids = self::file()['options']['zdz_home_apps'];
		$this->assertSame( $ids, ZDZ_Home_Start::clean( $ids ) );
		foreach ( $ids as $id ) {
			$this->assertStringContainsString( "'$id'", $apps );
		}
	}

	/** Such a file made before the question was there turns single-operator mode on and says nothing of home. */
	public function test_an_older_file_does_not_answer_the_question(): void {
		$src  = self::read( 'zorderz/inc/class-zdz-home-start.php' );
		$asks = substr( $src, (int) strpos( $src, 'public static function asks(' ), 900 );
		$this->assertStringNotContainsString( 'self::alone()', $asks );
		update_option( ZDZ_Home_Start::SOLO, 1 );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertFalse( ZDZ_Home_Start::alone(), 'a team signs work off again' );
		foreach ( array( ZDZ_Home_Start::SOLO, ZDZ_Home_Start::CHOICE ) as $o ) {
			unset( $GLOBALS['zdz_test_options'][ $o ] );
		}
	}

	/* ---------------------------------------------------------------- the first install, and the updates after it */

	public function test_an_updater_finds_the_files_and_what_they_belong_to(): void {
		$build = self::read( 'build.sh' );
		$this->assertStringContainsString( 'dist/zorderz-theme-${VER}.zip" zorderz ', $build );
		$this->assertStringContainsString( 'dist/zorderz-apps-${VER}.zip" zorderz-apps ', $build );
		$v = array();
		foreach ( array( 'zorderz/style.css', 'zorderz-apps/zorderz-apps.php' ) as $head ) {
			$this->assertMatchesRegularExpression( '#^[ *]*Update URI:\s*https://zorderz\.org/\s*$#m', self::read( $head ), $head );
			$this->assertSame( 1, preg_match( '/^[ *]*Version:\s*(\d+\.\d+\.\d+)\s*$/m', self::read( $head ), $m ), $head . ': three numbers, as in the tag v1.2.3' );
			$v[] = $m[1];
		}
		$this->assertSame( $v[0], $v[1], 'one number for both' );
	}

	/** A plugin of this name runs on sites already. Zorderz may bring its own updater one day; both must be able to stand there. */
	public function test_an_updater_of_its_own_would_step_aside(): void {
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $top ) {
			$all = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/' . $top, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $all as $f ) {
				if ( 'php' === $f->getExtension() && preg_match( '/^\s*(?:final\s+)?class\s+ZDZ_Updates\b/m', $src = (string) file_get_contents( $f->getPathname() ) ) ) {
					$this->assertStringContainsString( "class_exists( 'ZDZ_Updates'", $src, $f->getPathname() );
				}
			}
		}
		$this->addToAssertionCount( 1 );
	}

	public function test_the_apps_turn_on_with_the_theme_on_a_new_site(): void {
		$src = self::read( 'zorderz/inc/class-zdz-apps-autoinstall.php' );
		$this->assertSame( substr_count( $src, 'activate_plugin( self::PLUGIN_FILE )' ), preg_match_all( '/wp_clean_plugins_cache\( false \);[^\n]*\n\s*\$\w+ = activate_plugin\( self::PLUGIN_FILE \)/', $src ), 'WordPress may have listed the plugins before this one was copied in' );
	}

	/** SQLite is what a demo in the browser runs on. It has no TIMESTAMPDIFF(); the integration suite runs the statement itself. */
	public function test_the_schedule_asks_in_words_that_sqlite_knows(): void {
		$src = self::read( 'zorderz-apps/apps/scheduler/includes/class-zsch-appointments.php' );
		$ask = substr( $src, (int) strpos( $src, 'function window_where(' ), 900 );
		$this->assertStringContainsString( 'series_until_utc', $ask );
		$this->assertStringNotContainsString( 'TIMESTAMPDIFF', $ask );
		$this->assertSame( 2, preg_match_all( '/CAST\( UNIX_TIMESTAMP\( [^)]+ \) AS SIGNED \)/', $ask ), 'MySQL refuses a difference below zero of two bare ones' );
	}
}
