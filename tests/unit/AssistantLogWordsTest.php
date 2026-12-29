<?php
/**
 * What the Assistant writes into the server's log about a failure (ZANA_Log_Words): its kind, its number, and its general words;
 * never a name, a question, an address, or another system's whole answer.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-log-words.php';

final class AssistantLogWordsTest extends TestCase {

	public function test_what_is_general_in_a_failures_words(): void {
		foreach ( array(
			'Billing read failed (HTTP 503)'                                                    => 'RuntimeException HTTP 503: Billing read failed',
			'Billing read failed: the answer held no list.'                                     => 'RuntimeException: Billing read failed: the answer held no list.',
			'CRM RPC error calling findLeads: Contact &quot;Morgan Example&quot; was not found' => 'RuntimeException: CRM RPC error calling findLeads: was not found',
			'Morgan Example is not valid for morgan@example.com, call 555-555-0101'             => 'RuntimeException: is not valid for call',
			"Duplicate entry 'morgan@example.com' for key 'email'"                              => 'RuntimeException: Duplicate entry for key',
			'<html><body>Morgan Example</body></html>'                                          => 'RuntimeException',
			''                                                                                  => 'RuntimeException',
			'errno: 1012. "Example Homes" was not found'                                        => 'RuntimeException errno 1012: errno: was not found',
		) as $m => $want ) {
			$this->assertSame( $want, ZANA_Log_Words::why( new RuntimeException( $m ) ), $m );
		}
		$this->assertSame( 'Data too long for column at row', ZANA_Log_Words::why( "Data too long for column 'customer_name' at row 1" ), 'a database\'s own words' );
		$this->assertSame( 'no reason given', ZANA_Log_Words::why( '' ) );
		$this->assertSame( '', ZANA_Log_Words::plain( "Morgan \xff" ), 'half a letter is no text' );
		foreach ( array( "Incorrect string value: 'Morgan Exam", 'It said "Morgan Example' ) as $cut ) {
			$this->assertStringNotContainsString( 'Morgan', ZANA_Log_Words::why( $cut ), 'a quote that never closes hides the rest' );
		}
	}

	public function test_two_texts_can_be_told_apart_without_either(): void {
		$a = ZANA_Log_Words::ref( 'Morgan Example' );
		$this->assertMatchesRegularExpression( '/^len=14 #[0-9a-f]{6}$/', $a );
		$this->assertSame( $a, ZANA_Log_Words::ref( 'Morgan Example' ) );
		$this->assertNotSame( $a, ZANA_Log_Words::ref( 'Morgan Examples' ) );
		$this->assertSame( 'len=0', ZANA_Log_Words::ref( '' ) );
	}

	/** Every log line of the app: none holds a failure's own message, a person's words, or a database's. */
	public function test_no_log_line_of_the_app_repeats_what_somebody_wrote(): void {
		$seen = 0;
		foreach ( glob( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/*.php' ) as $file ) {
			foreach ( explode( "\n", (string) file_get_contents( $file ) ) as $n => $line ) {
				if ( false === strpos( $line, 'error_log(' ) || 0 === strpos( ltrim( $line ), '*' ) ) {
					continue;
				}
				++$seen;
				$said = (string) preg_replace( '/ZANA_Log_Words::(?:why|plain|ref)\([^()]*(?:\([^()]*\))?[^()]*\)|\/\/ phpcs.*$/', '', $line );
				$this->assertDoesNotMatchRegularExpression( '/getMessage\(|get_error_message\(|last_error|\$(?:message|question|q|text|name|customer\w*|email|answer|title|body|words)\b/', $said, basename( $file ) . ':' . ( $n + 1 ) );
			}
		}
		$this->assertGreaterThan( 50, $seen );
	}
}
