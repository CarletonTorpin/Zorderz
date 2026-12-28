<?php
/**
 * How far back a newly connected mailbox is read (ZIB_Settings::history_months()): twelve months until the business gives its own
 * number on the settings page or in an Identity Pack; a filter keeps the last word; never less than one month or more than 120. And
 * the same for the days a link from Knowledge lasts, as a pack writes it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-settings.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-ext-links.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-pack.php';

final class InboxHistoryMonthsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	public function test_twelve_months_until_the_business_gives_its_own(): void {
		$this->assertSame( 12, ZIB_Settings::history_months() );
		foreach ( array( '24' => 24, 1 => 1, 0 => 12, 121 => 12, 'x' => 12, '-3' => 12 ) as $stored => $months ) {
			$GLOBALS['zdz_test_options'][ ZIB_Settings::OPT_MONTHS ] = $stored;
			$this->assertSame( $months, ZIB_Settings::history_months(), (string) $stored );
		}
		$GLOBALS['zdz_test_filters']['zib_history_months'] = static function () { return 500; };
		$this->assertSame( 120, ZIB_Settings::history_months(), 'a filter has the last word, inside the limits' );
	}

	public function test_a_pack_gives_the_two_numbers(): void {
		$p = ZIB_Settings::pack_plan( array( 'email.history_months' => 24 ) );
		$this->assertSame( array( ZIB_Settings::OPT_MONTHS, 24 ), array( $p['writes'][0]['option'], $p['writes'][0]['value'] ) );
		$this->assertSame( array( 'email.history_months' ), array_column( ZIB_Settings::pack_plan( array( 'email.history_months' => 'a year' ) )['refused'], 'path' ) );
		$p = ZKV_Pack::plan( array( 'documents' => array( 'link_days' => 21 ) ) );
		$this->assertSame( array( ZKV_Ext_Links::OPTION, 21, array() ), array( $p['writes'][0]['option'], $p['writes'][0]['value'], $p['refused'] ) );
		$this->assertSame( array( 'documents.link_days' ), array_column( ZKV_Pack::plan( array( 'documents' => array( 'link_days' => 0 ) ) )['refused'], 'path' ) );
	}
}
