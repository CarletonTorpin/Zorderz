<?php
/**
 * The two emails about the Charts hub reach somebody who may never have heard of a hub. Each says why it came, what waits and
 * what does not, whether there is anything to do (nothing, after a test), and how to get no more of them. One goes out for an
 * outage, never two in a day, and none at all where nobody wants them.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ZCH_OPTION' ) ) {
	define( 'ZCH_OPTION', 'zch_settings' );
}
if ( ! defined( 'ZCH_SLUG' ) ) {
	define( 'ZCH_SLUG', 'zorderz-charts' );
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) { return gmdate( (string) $format, null === $timestamp ? time() : (int) $timestamp ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) { return 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
foreach ( array( 'config', 'store', 'notice' ) as $zdz_test_hn_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-' . $zdz_test_hn_f . '.php';
}

final class ChartsHubNoticeTest extends TestCase {

	const MIN  = 60;
	const HOUR = 3600;
	const DAY  = 86400;

	/** @var array[] the emails that went out: [ to, subject, body ] */
	private $mail = array();
	/** @var array */
	private $kept = array();
	/** @var int Tuesday, 3 November 2026, 10:00 */
	private $t0;

	protected function setUp(): void {
		$this->kept = array( $GLOBALS['zdz_test_options'] ?? array(), $GLOBALS['zdz_test_home'] ?? null );
		$this->t0   = gmmktime( 10, 0, 0, 11, 3, 2026 );

		$GLOBALS['zdz_test_options'] = array(
			'admin_email'          => 'owner@example.com',
			'zdz_business_profile' => array( 'identity' => array( 'trading_name' => 'Marlow &amp; Finch' ) ),
			'zch_last_ok'          => $this->t0 - self::DAY,
		);
		$GLOBALS['zdz_test_home']    = 'https://app.example.com';
		ZCH_Store::$settings         = array( 'business_hours' => array( 9, 17 ), 'business_days' => array( 1, 2, 3, 4, 5 ) );
		$this->hub_at( 'https://hub.example.com/v1/rpc' );
		ZCH_Notice::$mailer = function ( $to, $subject, $body ) {
			$this->mail[] = array( $to, $subject, $body );
			return true;
		};
		self::fresh_profile();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = $this->kept[0];
		if ( null === $this->kept[1] ) {
			unset( $GLOBALS['zdz_test_home'] );
		} else {
			$GLOBALS['zdz_test_home'] = $this->kept[1];
		}
		ZCH_Store::$settings = null;
		ZCH_Config::$stored  = null;
		ZCH_Notice::$mailer  = null;
		self::fresh_profile();
	}

	private static function fresh_profile(): void {
		if ( method_exists( 'ZDZ_Business_Profile', 'flush' ) ) {
			ZDZ_Business_Profile::flush();
		}
	}

	private function hub_at( string $url ): void {
		ZCH_Config::$stored = array( 'url' => $url, 'label' => 'the office Mac' );
	}

	/** The five-minute check, from one moment to another; $up: does the hub answer? */
	private function run_checks( int $from, int $to, bool $up = false, string $attention = '' ): void {
		for ( $t = $from; $t <= $to; $t += 5 * self::MIN ) {
			ZCH_Notice::heard( $up ? array( 'ok' => true, 'data' => array( 'attention' => $attention ) ) : array( 'ok' => false ), $t );
		}
	}

	/* ── how often ─────────────────────────────────────────────────── */

	public function test_an_outage_is_one_email_after_half_an_hour(): void {
		$this->run_checks( $this->t0, $this->t0 + 30 * self::MIN );
		$this->assertSame( array(), $this->mail );
		$this->run_checks( $this->t0 + 35 * self::MIN, $this->t0 + 10 * self::DAY );
		$this->assertCount( 1, $this->mail, 'ten days away are one email' );
	}

	public function test_a_hub_that_comes_and_goes_writes_once_a_day_at_most(): void {
		for ( $h = 0; $h < 6; $h++ ) {
			$this->run_checks( $this->t0 + $h * self::HOUR, $this->t0 + $h * self::HOUR + 50 * self::MIN );
			$this->run_checks( $this->t0 + $h * self::HOUR + 55 * self::MIN, $this->t0 + $h * self::HOUR + 55 * self::MIN, true );
		}
		$this->assertCount( 1, $this->mail );
		$this->run_checks( $this->t0 + 2 * self::DAY, $this->t0 + 2 * self::DAY + self::HOUR );
		$this->assertCount( 2, $this->mail, 'a new outage two days later is news' );
	}

	public function test_an_outage_that_falls_in_the_pause_is_told_when_the_pause_is_over(): void {
		$this->run_checks( $this->t0, $this->t0 + self::HOUR );
		$this->run_checks( $this->t0 + 2 * self::HOUR, $this->t0 + 2 * self::HOUR, true );
		$this->run_checks( $this->t0 + 3 * self::HOUR, $this->t0 + self::DAY );
		$this->assertCount( 1, $this->mail );
		$this->run_checks( $this->t0 + self::DAY, $this->t0 + self::DAY + self::HOUR );
		$this->assertCount( 2, $this->mail );
	}

	public function test_no_email_at_night_or_on_a_weekend(): void {
		$friday = gmmktime( 17, 0, 0, 11, 6, 2026 );
		$this->run_checks( $friday, $friday + 63 * self::HOUR );              // to Monday, 8:00
		$this->assertSame( array(), $this->mail );
		$this->run_checks( $friday + 64 * self::HOUR, $friday + 64 * self::HOUR );
		$this->assertCount( 1, $this->mail );
	}

	public function test_nobody_is_written_to_when_the_emails_are_off(): void {
		ZCH_Store::$settings['alerts'] = false;
		$this->run_checks( $this->t0, $this->t0 + 2 * self::HOUR );
		$this->run_checks( $this->t0 + 3 * self::HOUR, $this->t0 + 3 * self::HOUR, true, 'The hub has no data loaded.' );
		$this->assertSame( array(), $this->mail );
	}

	public function test_a_hub_that_never_answered_has_a_day_before_anybody_hears_of_it(): void {
		unset( $GLOBALS['zdz_test_options']['zch_last_ok'] );
		$this->run_checks( $this->t0, $this->t0 + self::DAY );
		$this->assertSame( array(), $this->mail, 'the settings page said so when the address was saved' );
		$this->run_checks( $this->t0 + self::DAY, $this->t0 + self::DAY + self::HOUR );
		$this->assertCount( 1, $this->mail );
		$this->assertStringContainsString( 'has not answered yet', $this->mail[0][2] );
		$this->assertStringContainsString( 'setup may not be finished', $this->mail[0][2] );
	}

	public function test_another_address_starts_anew_and_no_hub_ends_the_outage(): void {
		$this->run_checks( $this->t0, $this->t0 + 25 * self::MIN );
		$this->hub_at( 'https://other.example.com/v1/rpc' );
		$this->run_checks( $this->t0 + 30 * self::MIN, $this->t0 + 5 * self::HOUR );
		$this->assertSame( array(), $this->mail, 'the new one has not answered yet, so it has its day' );
		ZCH_Notice::no_hub();
		$this->assertArrayNotHasKey( 'zch_down_since', $GLOBALS['zdz_test_options'] );
	}

	public function test_an_update_does_not_write_a_second_time_about_the_same_outage(): void {
		$GLOBALS['zdz_test_options']['zch_down_since'] = $this->t0 - 3 * self::DAY;
		$GLOBALS['zdz_test_options']['zch_alerted']    = 1;                   // as 2.2.1 marked it
		$this->run_checks( $this->t0, $this->t0 + 3 * self::DAY );
		$this->assertSame( array(), $this->mail );
	}

	public function test_a_trial_address_is_worth_one_email_in_all(): void {
		$this->hub_at( 'https://four-made-up-words.trycloudflare.com/v1/rpc' );
		$this->run_checks( $this->t0, $this->t0 + self::HOUR );
		$this->run_checks( $this->t0 + 3 * self::DAY, $this->t0 + 3 * self::DAY, true );
		$this->run_checks( $this->t0 + 6 * self::DAY, $this->t0 + 8 * self::DAY );
		$this->assertCount( 1, $this->mail );
		$body = $this->mail[0][2];
		$this->assertStringContainsString( 'after a test this is what to expect', $body );
		$this->assertStringContainsString( 'gets a new address each time', $body );
		$this->assertStringContainsString( 'only this once', $body );
		$this->hub_at( 'https://trycloudflare.com.example.net/v1/rpc' );
		$this->assertFalse( ZCH_Notice::trial_address() );
	}

	/* ── what it says ──────────────────────────────────────────────── */

	public function test_the_email_says_why_it_came_and_whether_there_is_anything_to_do(): void {
		$this->run_checks( $this->t0, $this->t0 + self::HOUR );
		list( $to, $subject, $body ) = $this->mail[0];
		$this->assertSame( 'owner@example.com', $to );
		$this->assertSame( '[Marlow & Finch] Charts has no answer from its hub', $subject );
		foreach ( array(
			'Marlow & Finch (app.example.com)',                               // which website writes
			'a small program on the office Mac',                              // what a hub is
			'has not answered since Tue, Nov 3, 10:00 am ',                   // since when, with the time zone
			'The rest of the website works as usual, and nothing is lost',    // what is not broken
			"It was only a test, or you no longer use Charts:\n  No,",         // may this be ignored?
			'empty "Hub address", and press "Save hub connection"',           // how to end it
			"You use Charts:\n  Yes, when it suits you.\n  1. See that the office Mac is on",
			"You switched the hub off yourself for a while:\n  No.",
			'https://',
			'admin.php?page=zorderz-charts-settings',
			'HUB-FOR-AI.md',
			"writes to the website's administration address",                 // why this person
			'untick "Send an email when the hub needs a look"',
		) as $words ) {
			$this->assertStringContainsString( $words, $body );
		}
		$this->assertStringNotContainsString( 'hub.example.com', $body, 'the address of the hub stays on the website' );
		$this->assertStringNotContainsString( 'trycloudflare', $body );
	}

	public function test_a_machine_without_a_name_is_one_of_your_own_computers(): void {
		ZCH_Config::$stored = array( 'url' => 'https://hub.example.com/v1/rpc' );
		$body               = ZCH_Notice::away_mail( $this->t0 )[1];
		$this->assertStringContainsString( 'a small program on one of your own computers.', $body );
		$this->assertStringContainsString( '1. See that the hub computer is on', $body );
	}

	public function test_the_buttons_and_fields_it_names_are_on_the_settings_page(): void {
		$page = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-admin.php' );
		$this->assertStringContainsString( "esc_html_e( 'Hub address', 'zorderz' )", $page );
		$this->assertStringContainsString( "submit_button( __( 'Save hub connection', 'zorderz' ) )", $page );
		$this->assertStringContainsString( 'ZCH_Notice::switch_words()', $page );
		$this->assertStringContainsString( 'name="alerts"', $page );
		$guide = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/HUB-FOR-AI.md' );
		$this->assertStringContainsString( "\n## When something goes wrong\n", $guide, 'the link ends at this heading' );
	}

	public function test_an_own_alert_address_gets_it_and_is_told_so(): void {
		ZCH_Store::$settings['alert_email'] = 'it@example.com';
		$this->run_checks( $this->t0, $this->t0 + self::HOUR );
		$this->assertSame( 'it@example.com', $this->mail[0][0] );
		$this->assertStringContainsString( 'the alert email in Charts settings', $this->mail[0][2] );
	}

	/* ── the self-check ────────────────────────────────────────────── */

	public function test_the_same_finding_comes_once_a_week_whatever_its_numbers_say(): void {
		for ( $d = 0; $d < 7; $d++ ) {
			$text = "The website's invoice feed hasn't arrived for " . ( 4 + $d ) . ' business days. (self-check 2026-11-0' . ( 3 + $d ) . ' 02:00)';
			$this->run_checks( $this->t0 + $d * self::DAY, $this->t0 + $d * self::DAY + self::HOUR, true, $text );
			$this->run_checks( $this->t0 + $d * self::DAY + 2 * self::HOUR, $this->t0 + $d * self::DAY + 2 * self::HOUR, true );
		}
		$this->assertCount( 1, $this->mail, 'up to 2.2.1 it was one a day' );
		$this->run_checks( $this->t0 + 7 * self::DAY, $this->t0 + 7 * self::DAY, true, $text );
		$this->assertCount( 2, $this->mail );
		$this->run_checks( $this->t0 + 7 * self::DAY, $this->t0 + 7 * self::DAY, true, 'The hub has no data loaded.' );
		$this->assertCount( 3, $this->mail, 'another finding is news' );
	}

	public function test_the_self_check_email_says_that_charts_works_and_what_to_do(): void {
		$GLOBALS['zdz_test_options']['zch_selfcheck_alerted'] = 'abc|2026-11-02';   // as 2.2.1 kept it
		$this->run_checks( $this->t0, $this->t0, true, 'The accepted numbers file <b>wasn\'t</b> found. (self-check 2026-11-03 02:00)' );
		list( , $subject, $body ) = $this->mail[0];
		$this->assertSame( '[Marlow & Finch] The Charts hub asks for a look', $subject );
		foreach ( array( "The accepted numbers file wasn't found.", 'The hub is running', 'nothing is lost', 'It was only a test', "You use Charts:\n  Yes", 'WHY DID YOU GET THIS?', 'after a week' ) as $words ) {
			$this->assertStringContainsString( $words, $body );
		}
	}
}
