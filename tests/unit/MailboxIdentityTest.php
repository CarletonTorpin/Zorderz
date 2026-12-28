<?php
/**
 * Mailbox Identity: what the administrator is told.
 *
 *   - an alias that is no email address is refused, by name, and nothing is saved;
 *   - a line of the shared mailboxes that is no address is said.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/messaging-test-doubles.php';
foreach ( array( 'zdz-mailbox-identity', 'zmi-store', 'zmi-import', 'zmi-admin' ) as $zdz_mi_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/mailbox-identity/includes/class-' . $zdz_mi_f . '.php';
}
unset( $zdz_mi_f );

final class MailboxIdentityTest extends TestCase {

	protected function setUp(): void {
		zdz_test_msg_reset();
	}

	protected function tearDown(): void {
		zdz_test_msg_teardown();
	}

	public function test_an_alias_that_is_no_address_is_refused_by_name(): void {
		$r = ZMI_Store::save_identity( 5, 'sam@example.com', array( 'sam.reed@example.com', 'broken@' ) );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertStringContainsString( '"broken@" is not an email address', $r->get_error_message() );
		$this->assertArrayNotHasKey( 5, (array) ( $GLOBALS['zdz_test_user_meta'] ?? array() ), 'nothing is saved' );
	}

	public function test_a_shared_mailbox_line_that_is_no_address_is_said(): void {
		$this->assertSame( 'Left out, because it is not an email address: not an address.', ZMI_Admin::about_shared( array( array( 'address' => 'not an address' ) ) ) );
	}
}
