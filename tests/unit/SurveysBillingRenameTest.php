<?php
/**
 * The token service keeps the Surveys app's copy of the billing sign-in in step.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class SurveysBillingRenameTest extends TestCase {

	public function test_token_service_keeps_the_family_in_step(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-token-service.php' );
		$this->assertStringContainsString( "'zdz_surveys_fb_'", $src );
	}
}
