<?php
/**
 * The address of the postal-code service that the referral panel may ask (ZANA_Referrals::sanitize_place_url()): what is kept,
 * and what is not.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-referrals.php';

final class ChatPlaceLookupTest extends TestCase {

	/** @dataProvider addresses */
	public function test_only_an_address_that_can_be_asked_is_kept( $typed, bool $kept ): void {
		$this->assertSame( $kept ? trim( (string) $typed ) : '', ZANA_Referrals::sanitize_place_url( $typed ) );
	}

	public function addresses(): array {
		return array(
			array( 'https://zip.example.com/{zip}', true ),
			array( '  https://zip.example.com/v1/us/{zip}.json?x=1 ', true ),
			array( 'https://zip.example.com/?q={zip}', true ),
			array( 'http://zip.example.com/{zip}', false ),
			array( 'https://zip.example.com/', false ),
			array( 'https://{zip}.example.com/', false ),
			array( 'https://zip.example.com/{zip}/{street}', false ),
			array( 'https://zip.example.com/{zip}" onload="x', false ),
			array( 'javascript:alert({zip})', false ),
			array( array( 'https://zip.example.com/{zip}' ), false ),
			array( '', false ),
		);
	}
}
