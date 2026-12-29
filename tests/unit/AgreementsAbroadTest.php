<?php
/**
 * Agreements for a business outside the United States, and in a language of its own:
 *
 *   - where nobody chose a legal pack, the country decides: the United States' own there (and where no country is set), none
 *     anywhere else, and the screen says why; a choice once made stays;
 *   - the agreement's PDF is drawn on the business's own paper;
 *   - the page's sentences can be the business's, with every {token} kept, and the page says which language it is in.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
foreach ( array( 'pdf', 'pdf-render', 'pdf-paper', 'page', 'identity' ) as $zdz_abroad_f ) {
	require_once ZAGR_DIR . 'includes/class-zagr-' . $zdz_abroad_f . '.php';
}
unset( $zdz_abroad_f );

final class AgreementsAbroadTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
		$GLOBALS['zdz_test_filters'] = array();
		ZAGR_Strings::forget();
	}

	protected function tearDown(): void {
		zdz_test_deskpg_forget();
		foreach ( array( 'options', 'transients', 'filters' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
		ZAGR_Strings::forget();
	}

	private static function profile( array $p ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = $p;
		ZDZ_Business_Profile::flush();
	}

	private static function in( string $country, array $more = array() ): void {
		self::profile( $more + array( 'identity' => array( 'trading_name' => 'Example Co' ), 'contact' => array( 'address' => array( 'country' => $country ) ) ) );
	}

	/* ── the law of whose country ─────────────────────────────────────── */

	public function test_the_country_decides_until_somebody_chooses(): void {
		foreach ( array( 'US' => 'us-federal', '' => 'us-federal', 'United States' => 'us-federal', 'PR' => 'us-federal', 'Germany' => '', 'KE' => '', 'CA' => '' ) as $country => $pack ) {
			self::in( (string) $country );
			$this->assertSame( $pack, ZAGR_Pack::selected(), (string) $country );
			$this->assertFalse( ZDZ_Business_Profile::agreement_pack_chosen() );
		}
	}

	public function test_a_choice_once_made_stays(): void {
		self::in( 'DE', array( 'legal' => array( 'agreement_pack' => 'us-federal' ) ) );
		$this->assertSame( 'us-federal', ZAGR_Pack::selected() );
		$this->assertSame( '', ZAGR_Pack::why_none() );
		$this->assertStringContainsString( 'Your business is in DE', ZAGR_Pack::other_country(), 'kept, and said' );
		self::in( 'US', array( 'legal' => array( 'agreement_pack' => 'none' ) ) );
		$this->assertSame( '', ZAGR_Pack::selected() );
		$this->assertSame( array( '', '' ), array( ZAGR_Pack::why_none(), ZAGR_Pack::other_country() ), 'somebody chose none: nothing to explain' );
		self::in( 'US' );
		$this->assertSame( array( '', '' ), array( ZAGR_Pack::why_none(), ZAGR_Pack::other_country() ) );
	}

	public function test_a_line_says_why_there_is_none(): void {
		self::in( 'Germany' );
		$this->assertStringContainsString( 'Your business is in Germany', ZAGR_Pack::why_none() );
		$pack = array_values( array_filter( ZAGR_Settings::checklist( 'on' ), static function ( $r ) { return 'pack' === $r['id']; } ) )[0];
		$this->assertFalse( $pack['ok'] );
		$this->assertStringContainsString( 'for your country', $pack['label'] );
		$this->assertSame( array(), ZAGR_Pack::stack_for( 'CA' ), 'no state\'s law either' );
		self::in( 'US' );
		$pack = array_values( array_filter( ZAGR_Settings::checklist( 'on' ), static function ( $r ) { return 'pack' === $r['id']; } ) )[0];
		$this->assertTrue( $pack['ok'] );
		$this->assertSame( 'a legal pack that loads (Business Profile, Legal pack)', $pack['label'] );
	}

	/* ── the paper ────────────────────────────────────────────────────── */

	public function test_the_paper_size_is_asked_once(): void {
		foreach ( array( 'US' => 'letter', 'CA' => 'letter', '' => 'letter', 'DE' => 'a4', 'KE' => 'a4' ) as $country => $size ) {
			self::in( (string) $country );
			$this->assertSame( $size, ZDZ_Business_Profile_Paper::size(), (string) $country );
			$this->assertSame( 'letter' === $size, ZEST_Desk_Pdf::on_letter() );
		}
		self::in( 'DE', array( 'locale' => array( 'paper_size' => 'letter' ) ) );
		$this->assertSame( 'letter', ZDZ_Business_Profile_Paper::size(), 'the business\'s own choice wins' );
		self::in( 'US', array( 'locale' => array( 'paper_size' => 'A4' ) ) );
		$this->assertSame( 'a4', ZDZ_Business_Profile_Paper::size() );
		$this->assertNotSame( '', ZDZ_Business_Profile::refusal( 'locale.paper_size', 'A5' ) );
		$this->assertStringContainsString( 'A4', ZDZ_Business_Profile_Paper::choices( array() )['locale.paper_size']['a4'] );
	}

	private static function drawn( string $layout ): string {
		$html = '<h2>Example terms</h2>' . str_repeat( '<p>' . str_repeat( 'Plain words of an agreement. ', 12 ) . '</p>', 30 );
		return ZAGR_PDF_Render::agreement( array( 'layout' => $layout, 'sections' => array( 'header' => '<h1>Agreement</h1>', 'terms' => $html, 'sign-agreement' => '<h2>Sign</h2>' ) ), array( 'title' => 'Agreement 1001', 'footer' => 'Example Co' ) );
	}

	public function test_an_agreement_is_drawn_on_the_businesss_paper(): void {
		foreach ( array( 'paper', 'classic' ) as $layout ) {
			foreach ( array( 'US' => array( 612, 792 ), 'DE' => array( 595, 842 ) ) as $country => $box ) {
				self::in( $country );
				$pdf = self::drawn( $layout );
				preg_match_all( '#/MediaBox \[0 0 (\d+) (\d+)\]#', $pdf, $m );
				$this->assertSame( array( (string) $box[0] ), array_values( array_unique( $m[1] ) ), "$layout $country" );
				$this->assertSame( array( (string) $box[1] ), array_values( array_unique( $m[2] ) ), "$layout $country" );
				$this->assertGreaterThan( 1, count( $m[1] ) );
				preg_match_all( '/ Tf(?: 3 Tr)? [\d. ]*?(?:rg )?(-?[\d.]+) (-?[\d.]+) Td/', $pdf, $at, PREG_SET_ORDER );
				$this->assertNotEmpty( $at );
				foreach ( $at as $p ) {
					$this->assertGreaterThanOrEqual( 0, (float) $p[1] );
					$this->assertLessThan( $box[0], (float) $p[1] );
					$this->assertGreaterThan( 0, (float) $p[2] );
					$this->assertLessThan( $box[1], (float) $p[2] );
				}
			}
		}
	}

	/* ── the words ────────────────────────────────────────────────────── */

	public function test_a_sentence_of_ones_own_keeps_its_tokens(): void {
		$ok = ZAGR_Strings::check( array( 'lang' => 'es', 'h1' => 'Su contrato', 'help_line' => 'Preguntas: {phone}', 'title' => '', 'test_banner' => ZAGR_Strings::defaults()['test_banner'] ) );
		$this->assertSame( array( array( 'lang' => 'es', 'h1' => 'Su contrato', 'help_line' => 'Preguntas: {phone}' ), '' ), array( $ok['words'], $ok['why'] ) );
		foreach ( array( array( 'help_line' => 'Preguntas' ), array( 'h1' => 'Su contrato {phone}' ), array( 'nonsense' => 'x' ), array( 'lang' => 'Spanish!' ), array( 'h1' => str_repeat( 'x', 601 ) ) ) as $bad ) {
			$got = ZAGR_Strings::check( $bad );
			$this->assertNotSame( '', $got['why'], (string) key( $bad ) );
			$this->assertSame( array(), $got['words'] );
		}
		$GLOBALS['zdz_test_options'][ ZAGR_Strings::OPTION ] = $ok['words'];
		ZAGR_Strings::forget();
		$this->assertSame( 'Preguntas: 555-0100', ZAGR_Strings::t( 'help_line', array( 'phone' => '555-0100' ) ) );
		$this->assertSame( 'Su contrato', ZAGR_Strings::t( 'h1' ) );
		$GLOBALS['zdz_test_filters']['zagr_strings'] = static function () { return array( 'h1' => 'From code' ); };
		ZAGR_Strings::forget();
		$this->assertSame( 'From code', ZAGR_Strings::t( 'h1' ), 'a site\'s own code has the last word, as before' );
	}

	public function test_the_page_and_the_agreement_each_say_their_language(): void {
		$vm = array( 'sections' => array(), 'vars' => array( 'phone' => '555-0100' ), 'message' => '', 'kind' => 'change', 'change_html' => '<p>Text</p>', 'language' => 'en', 'locked' => 'x', 'code_ok' => false, 'kept_name' => '', 'token' => '' );
		$frame = ZAGR_Page::frame( '' );
		$this->assertStringContainsString( '<html lang="en">', $frame );
		$mark = new ReflectionMethod( 'ZAGR_Page', 'text_lang' );
		$mark->setAccessible( true );
		$this->assertSame( '', $mark->invoke( null, $vm ) );
		$GLOBALS['zdz_test_options'][ ZAGR_Strings::OPTION ] = array( 'lang' => 'es', 'h1' => 'Su contrato' );
		$this->assertStringContainsString( '<html lang="es">', ZAGR_Page::frame( '' ) );
		$this->assertSame( ' lang="en"', $mark->invoke( null, $vm ), 'the agreement itself is in its template\'s language' );
		$this->assertSame( '', $mark->invoke( null, array( 'language' => 'es-MX' ) + $vm ) );
		$this->assertSame( '', $mark->invoke( null, array( 'language' => '"><b>' ) + $vm ) );
	}
}
