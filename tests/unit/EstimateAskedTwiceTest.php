<?php
/**
 * Estimates: an owner confirms twice before an answer about someone's access, or a batch of re-assigned estimates, is
 * written. The first press explains what it does and decides nothing; the second one does it. Administrators answer
 * once, as before; an answer that no longer fits how the request stands is refused at once.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-book-stubs.php';
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $a = -1, $n = '_wpnonce', $r = true, $echo = true ) { $h = '<input type="hidden" name="_wpnonce" value="nonce">'; if ( $echo ) { echo $h; } return $h; }
}

final class EstimateAskedTwiceTest extends TestCase {

	const OWNER = 1;
	const SALES = 2;
	const ADMIN = 5;

	protected function setUp(): void {
		zdz_test_estbook_start( array( self::OWNER => array( 'zdz_owner', 'CC' ), self::SALES => array( 'zdz_sales', 'AB' ), self::ADMIN => array( 'administrator', '' ) ) );
		$GLOBALS['zdz_test_options'][ ZEST_Access_Requests::OPT ] = array(
			'abc123' => array( 'uid' => self::SALES, 'row' => 7, 'num' => '1001', 'initials' => array(), 'note' => '', 'at' => time(), 'status' => 'pending', 'asked' => array( self::OWNER ) ),
		);
	}

	protected function tearDown(): void {
		zdz_test_estbook_end();
	}

	private static function status(): string {
		return (string) ( ZEST_Access_Requests::get( 'abc123' )['status'] ?? '' );
	}

	public function test_an_owners_first_press_decides_nothing(): void {
		$r = ZEST_Access_Requests::answer( 'abc123', self::OWNER, 'approve', false );
		$this->assertSame( array( 'ask' => 'approve', 'message' => '', 'kind' => 'info' ), $r );
		$this->assertSame( 'pending', self::status() );
		$this->assertFalse( ZEST_Access_Requests::has_grant( self::SALES, 7 ) );
		$html = ZEST_Access_Requests::page_html( 'abc123', self::OWNER, '', 'info', 'approve' );
		$this->assertStringContainsString( 'Before you approve: what this does', $html );
		$this->assertMatchesRegularExpression( '/ 2 will be able to open estimate #1001 in Estimates/', $html );
		$this->assertStringContainsString( '<input type="hidden" name="sure" value="1">', $html );
		$this->assertStringContainsString( 'Not now', $html );
	}

	public function test_the_second_press_answers(): void {
		$this->assertSame( 'ok', ZEST_Access_Requests::answer( 'abc123', self::OWNER, 'approve', true )['kind'] );
		$this->assertSame( 'approved', self::status() );
		$this->assertTrue( ZEST_Access_Requests::has_grant( self::SALES, 7 ) );
		$this->assertSame( 'revoke', ZEST_Access_Requests::answer( 'abc123', self::OWNER, 'revoke', false )['ask'], 'taking access away asks twice too' );
		$this->assertSame( 'approved', self::status() );
	}

	public function test_an_administrator_answers_once(): void {
		$r = ZEST_Access_Requests::answer( 'abc123', self::ADMIN, 'approve', false );
		$this->assertSame( array( '', 'ok' ), array( $r['ask'], $r['kind'] ) );
		$this->assertSame( 'approved', self::status() );
	}

	/** Explaining an answer that can no longer be given would only end in a refusal. */
	public function test_an_answer_that_no_longer_fits_is_refused_at_once(): void {
		ZEST_Access_Requests::decide( 'abc123', self::ADMIN, 'decline' );
		$r = ZEST_Access_Requests::answer( 'abc123', self::OWNER, 'approve', false );
		$this->assertSame( array( '', 'error' ), array( $r['ask'], $r['kind'] ) );
		$this->assertStringNotContainsString( 'name="sure"', ZEST_Access_Requests::page_html( 'abc123', self::OWNER, '', 'info', 'approve' ) );
	}

	public function test_nobody_else_is_shown_the_explaining_step(): void {
		$r = ZEST_Access_Requests::answer( 'abc123', self::SALES, 'approve', false );
		$this->assertSame( array( '', 'error' ), array( $r['ask'], $r['kind'] ), 'only an administrator answers' );
		$this->assertStringNotContainsString( '<form', ZEST_Access_Requests::page_html( 'abc123', self::SALES, '', 'info', 'approve' ) );
	}

	public function test_a_business_may_decide_who_is_asked_twice(): void {
		$GLOBALS['zdz_test_filters']['zest_confirms_twice'] = static function ( $is, $uid ) {
			return self::ADMIN === $uid;
		};
		$this->assertFalse( ZEST_Access_Requests::asks_twice( self::OWNER ) );
		$this->assertTrue( ZEST_Access_Requests::asks_twice( self::ADMIN ) );
	}

	public function test_what_someone_typed_is_text_on_the_page(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Access_Requests::OPT ]['abc123']['note'] = '<img src=x>';
		$html = ZEST_Access_Requests::page_html( 'abc123', self::OWNER, '', 'info', 'approve' );
		$this->assertStringContainsString( '&lt;img src=x&gt;', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	/* ------------------------------------------------------------------ re-assigning estimates */

	public function test_re_assigning_asks_an_owner_twice(): void {
		$ask = ZEST_Reassign::confirm_first( self::OWNER, 'This writes.', false );
		$this->assertSame( array( true, 'owner_sure' ), array( $ask['needs_confirm'], $ask['confirm_with'] ) );
		$this->assertStringStartsWith( 'This writes. Nothing was changed.', $ask['message'] );
		$this->assertSame( array(), ZEST_Reassign::confirm_first( self::OWNER, 'x', true ) );
		$this->assertSame( array(), ZEST_Reassign::confirm_first( self::ADMIN, 'x', false ) );
	}

	/** Both requests that write ask before they look at the batch at all. */
	public function test_apply_and_undo_write_nothing_on_the_first_request(): void {
		ZEST_Billing_Doc::$transport = static function () { return null; };
		foreach ( array( 'ajax_apply', 'ajax_undo' ) as $f ) {
			$GLOBALS['wpdb']->writes = 0;
			$r = zdz_test_estbook_ajax( array( 'ZEST_Reassign', $f ), self::OWNER, array( 'batch' => '1', 'picks' => '["a"]' ) );
			$this->assertFalse( $r[0], $f );
			$this->assertTrue( $r[1]['needs_confirm'] ?? false, $f );
			$this->assertSame( 0, $GLOBALS['wpdb']->writes, $f );
		}
	}
}
