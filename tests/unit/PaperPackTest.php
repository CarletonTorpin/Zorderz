<?php
/**
 * An Identity Pack and the Business Profile's form give a business its paper: the registration numbers, the paper size, the
 * invoice numbers, the days an invoice is due in, where the usual terms stand, and the words. What cannot be read is refused
 * with the reason, changes nothing, and is reported by one reader only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile-admin.php';
foreach ( array( 'doc-renderer', 'pack', 'paper-settings' ) as $zdz_paperpack_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_paperpack_f . '.php';
}
unset( $zdz_paperpack_f );

final class PaperPackTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
	}

	protected function tearDown(): void {
		zdz_test_deskpg_forget();
		$_POST = array();
		foreach ( array( 'options', 'transients', 'filters' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
	}

	private static function written( array $plan ): array {
		$out = array();
		foreach ( $plan['writes'] as $w ) {
			$out[ $w['option'] . ( null !== $w['key'] ? '.' . $w['key'] : '' ) ] = $w['value'];
		}
		return $out;
	}

	public function test_a_packs_paper_keys(): void {
		$w = self::written( ZEST_Paper_Settings::plan( array(
			'estimate.invoice_number'   => array( 'template' => '{YYYY}-{NNNN}', 'start' => 1 ),
			'estimate.invoice_due_days' => 14,
			'estimate.usual_terms_on'   => 'desk',
			'estimate.words'            => array( 'lang' => 'de', 'invoice' => 'Rechnung' ),
		) ) );
		$this->assertSame( array( 'template' => '{YYYY}-{NNNN}', 'start' => 1 ), $w[ ZEST_Invoice_Numbers::OPTION ] );
		$this->assertSame( '14', $w[ ZEST_Doc_Renderer::DUE_DAYS_OPT ] );
		$this->assertSame( 'desk', $w[ ZEST_Doc_Renderer::TERMS_FOR_OPT ] );
		$this->assertSame( array( 'lang' => 'de', 'invoice' => 'Rechnung' ), $w[ ZEST_Paper_Words::OPTION ] );
		$bad = ZEST_Paper_Settings::plan( array(
			'estimate.invoice_number' => array( 'template' => '{YYYY}', 'begin' => 1 ), 'estimate.invoice_due_days' => 'soon', 'estimate.usual_terms_on' => 'paper', 'estimate.words' => array( 'factura' => 'x' ),
		) );
		$this->assertSame( array( array(), 4 ), array( $bad['writes'], count( $bad['refused'] ) ) );
	}

	public function test_the_other_reader_of_that_file_leaves_them_alone(): void {
		$p = ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( 'words' => array( 'invoice' => 'Rechnung' ), 'invoice_due_days' => 14, 'invoice_number' => '{N}', 'usual_terms_on' => 'all', 'unheard_of' => 1 ) ) ) );
		$this->assertSame( array( 'estimate.unheard_of' ), $p['unconsumed'] );
		$this->assertSame( array( array(), array(), array() ), array( $p['writes'], $p['doc'], $p['refused'] ) );
	}

	public function test_a_packs_registration_numbers(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'identity' => array( 'trading_name' => 'Example Co' ) );
		$rows = array( array( 'label' => 'VAT no.', 'number' => 'GB000000000', 'on_paper' => true ) );
		$w    = self::written( ZDZ_Business_Profile_Paper::plan( array( 'identity.registrations' => $rows ) ) );
		$this->assertSame( array( 'trading_name' => 'Example Co', 'registrations' => $rows ), $w[ ZDZ_Business_Profile::OPTION . '.identity' ], 'the rest of the group is kept' );
		$fuller = array( array( 'kind' => 'licence', 'label' => 'Licence #111', 'number' => '111', 'show_on_card' => true ), array( 'label' => 'VAT no.', 'number' => 'GB000000000', 'on_paper' => 'true' ) );
		$w      = self::written( ZDZ_Business_Profile_Paper::plan( array( 'compliance.registrations' => $fuller ) ) );
		$this->assertSame( $rows, $w[ ZDZ_Business_Profile::OPTION . '.identity' ]['registrations'], 'only what the pack marks for paper' );
		$none = ZDZ_Business_Profile_Paper::plan( array( 'compliance.registrations' => array( $fuller[0] ) ) );
		$this->assertSame( array( array(), array() ), array( $none['writes'], $none['refused'] ), 'a pack that marks none changes nothing' );
		$this->assertCount( 1, ZDZ_Business_Profile_Paper::plan( array( 'identity.registrations' => array( array( 'label' => 'x' ) ) ) )['refused'] );
	}

	public function test_a_profile_file_may_say_the_paper_size(): void {
		$n = ZDZ_Identity_Pack::normalize_profile( array( 'locale' => array( 'paper_size' => 'a4' ), 'identity' => array( 'registrations' => array( array( 'label' => 'VAT no.', 'number' => '1', 'on_paper' => true ) ) ) ) );
		$this->assertSame( 'a4', $n['values']['locale']['paper_size'] );
		$this->assertSame( array( array(), array() ), array( $n['refused'], $n['unconsumed'] ) );
		$this->assertArrayHasKey( 'locale.paper_size', ZDZ_Identity_Pack::normalize_profile( array( 'locale' => array( 'paper_size' => 'a5' ) ) )['refused'] );
	}

	/* ── the forms ────────────────────────────────────────────────────── */

	private static function save( array $boxes ): void {
		$_POST['zdz_bp'] = $boxes;
		$m = new ReflectionMethod( 'ZDZ_Business_Profile_Admin', 'save_profile' );
		$m->setAccessible( true );
		$m->invoke( null );
	}

	public function test_the_business_profile_keeps_the_rows_of_its_table(): void {
		self::save( array( 'identity__registrations' => array( array( 'label' => 'VAT no.', 'number' => ' GB000000000 ', 'on_paper' => '1' ), array( 'label' => '', 'number' => '' ), array( 'label' => 'Licence', 'number' => '111' ) ) ) );
		$this->assertSame( array( array( 'label' => 'VAT no.', 'number' => 'GB000000000', 'on_paper' => true ), array( 'label' => 'Licence', 'number' => '111', 'on_paper' => false ) ), ZDZ_Business_Profile::get( 'identity.registrations' ) );
		self::save( array( 'identity__registrations' => array( array( 'label' => 'VAT no.', 'number' => '' ) ) ) );
		$this->assertCount( 2, ZDZ_Business_Profile::get( 'identity.registrations' ), 'a row without its number changes nothing' );
		self::save( array( 'identity__registrations' => array( array( 'label' => '', 'number' => '' ) ) ) );
		$this->assertSame( array(), ZDZ_Business_Profile_Paper::registrations() );
	}

	public function test_the_settings_page_keeps_what_was_there_when_a_box_cannot_be_read(): void {
		$GLOBALS['zdz_test_options'] = array(
			ZEST_Invoice_Numbers::OPTION => array( 'template' => '{N}', 'start' => 5 ), ZEST_Doc_Renderer::DUE_DAYS_OPT => '14', ZEST_Paper_Words::OPTION => array( 'invoice' => 'Factura' ),
		);
		$this->assertSame( array( 'template' => '{N}', 'start' => 5 ), ZEST_Paper_Settings::clean_number( array( 'template' => '{YYYY}', 'start' => '' ) ) );
		$this->assertSame( array(), ZEST_Paper_Settings::clean_number( array( 'template' => ' ', 'start' => '' ) ), 'both empty: plain numbers again' );
		$this->assertSame( array( 'template' => '', 'start' => 5000 ), ZEST_Paper_Settings::clean_number( array( 'template' => '', 'start' => '5000' ) ) );
		$this->assertSame( array( '14', '0', '' ), array( ZEST_Paper_Settings::clean_days( '900' ), ZEST_Paper_Settings::clean_days( ' 0 ' ), ZEST_Paper_Settings::clean_days( '' ) ) );
		$this->assertSame( array( 'invoice' => 'Factura' ), ZEST_Paper_Settings::clean_words( array( 'lang' => '??' ) ) );
		$this->assertSame( array( 'total' => 'Suma' ), ZEST_Paper_Settings::clean_words( array( 'total' => 'Suma', 'invoice' => '' ) ) );
	}
}
