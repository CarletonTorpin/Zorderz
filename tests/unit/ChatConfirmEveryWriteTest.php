<?php
/**
 * For EVERY change the chat can make: a card before anything is written, one press that writes once, and words after it
 * that say what happened, whether it worked or not.
 *
 * The work is done by support/confirm-every-write.php in a process of its own (the shipped bridges and Confirm, with a
 * small stand-in for the writing part of each app). A change that a new app registers and this test does not know fails
 * test_every_file_that_registers_a_change_is_in_here(): add it to the script, with a world where it works and one where
 * it does not.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class ChatConfirmEveryWriteTest extends TestCase {

	/** Where the changes of the registry are registered. */
	const FILES = array(
		'zorderz-apps/apps/agreements/includes/class-zagr-verbs.php',
		'zorderz-apps/apps/analytics/includes/class-zana-referrals.php',
		'zorderz-apps/apps/doorhangers/includes/class-zdh-bridge.php',
		'zorderz-apps/apps/estimate/includes/class-zest-zana-bridge.php',
		'zorderz-apps/apps/inbox/includes/class-zib-chat-document.php',
		'zorderz-apps/apps/jobs/includes/class-zjob-chat-bridge.php',
		'zorderz-apps/apps/leads/app.php',
		'zorderz-apps/apps/scheduler/includes/class-zsch-zana-bridge.php',
		'zorderz-apps/apps/surveys/includes/class-zsv-chat-bridge.php',
		'zorderz/inc/class-zdz-contacts.php',
	);

	/** What the chat does not offer: said by the app to whoever asks for it all the same. */
	const NEVER = array( 'lead.create' );

	private static $seen = null;

	private static function world(): array {
		if ( null === self::$seen ) {
			$out        = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/support/confirm-every-write.php' ) . ' 2>&1' ); // sentinel:allow both arguments are escapeshellarg()'d paths of this repository
			$at         = strpos( $out, '{"writes"' );
			self::$seen = false === $at ? array( 'broken' => $out ) : (array) json_decode( substr( $out, $at ), true );
		}
		self::assertArrayHasKey( 'writes', self::$seen, substr( (string) ( self::$seen['broken'] ?? '' ), 0, 2000 ) );
		return self::$seen;
	}

	public function test_every_file_that_registers_a_change_is_in_here(): void {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		foreach ( array( 'zorderz/inc', 'zorderz-apps/apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$rel = substr( (string) $f, strlen( $root ) + 1 );
				if ( 'php' !== $f->getExtension() || false !== strpos( $rel, '/tests/' ) || 'zorderz/inc/class-zdz-capabilities.php' === $rel ) {
					continue;
				}
				$s = (string) file_get_contents( (string) $f );
				if ( preg_match( "/'side_effect'\\s*=>\\s*true/", $s ) || preg_match( "/'[a-z_]+\\.[a-z_]+'\\s*=>\\s*array\\(\\s*'\\w+',\\s*'(?:viewer|staff|admin)',\\s*true/", $s ) ) {
					$found[] = $rel;
				}
			}
		}
		sort( $found );
		$this->assertSame( self::FILES, $found, 'a change this test does not press Confirm for' );
	}

	public function test_a_card_comes_first_and_nothing_is_written_before_the_press(): void {
		$w = self::world();
		$this->assertGreaterThanOrEqual( 16, count( $w['writes'] ) );
		foreach ( $w['writes'] as $verb ) {
			foreach ( array( 'works', 'fails' ) as $how ) {
				$r = $w[ $how ][ $verb ];
				$this->assertNotNull( $r, $verb . ' is not asked for in the script' );
				$this->assertTrue( $r['held'], $verb . ': ' . $r['card'] );
				$this->assertSame( array(), $r['early'], $verb . ' wrote before the press' );
				$this->assertStringContainsString( 'Nothing has happened yet', $r['card'], $verb );
			}
		}
	}

	public function test_what_is_said_after_the_press_is_what_happened(): void {
		$w = self::world();
		foreach ( $w['writes'] as $verb ) {
			$ok = $w['works'][ $verb ];
			if ( in_array( $verb, self::NEVER, true ) ) {
				$this->assertSame( array(), $ok['happened'], $verb );
				$this->assertFalse( $ok['said']['success'], $verb );
			} else {
				$this->assertNotSame( array(), $ok['happened'], $verb . ' does nothing on Confirm: ' . json_encode( $ok['said'] ) );
				$this->assertTrue( $ok['said']['success'], $verb . ' was done and the chat says it was not: ' . $ok['said']['message'] );
			}
			$no = $w['fails'][ $verb ];
			$this->assertSame( array(), $no['happened'], $verb );
			$this->assertFalse( $no['said']['success'], $verb . ' was not done and the chat says it was: ' . $no['said']['message'] );
			foreach ( array( $ok, $no ) as $r ) {
				$this->assertMatchesRegularExpression( '/^\p{Lu}.*\s.*[.!?]$|^Logged\.$/su', $r['said']['message'], $verb . ': a sentence, never a code' );
				$this->assertNotSame( 'That did not go through.', $r['said']['message'], $verb . ' does not say why' );
				$this->assertNotSame( 'Done.', $r['said']['message'], $verb . ' does not say what was done' );
				$this->assertSame( array( 'success' => false, 'happened' => 0 ), $r['twice'], $verb . ': a second press does nothing, and says so' );
			}
		}
	}

	/** An app says yes in one of two words; a no, a question back, or a refusal beside it wins. */
	public function test_when_a_change_counts_as_done(): void {
		if ( ! defined( 'ZANA_APP_ID' ) ) {
			define( 'ZANA_APP_ID', 'sales-analytics' );
		}
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-actions.php';
		foreach ( array( array( 'success' => true ), array( 'ok' => true ), array( 'ok' => true, 'success' => true, 'needs_clarify' => false ) ) as $yes ) {
			$this->assertTrue( ZANA_Actions::went_through( $yes ), json_encode( $yes ) );
		}
		foreach ( array( null, array(), array( 'message' => 'Done' ), array( 'success' => true, 'ok' => false ), array( 'success' => false, 'ok' => true ), array( 'success' => true, 'denied' => true ),
			array( 'success' => true, 'needs_clarify' => true ), array( 'ok' => true, 'refused' => true ), array( 'success' => true, 'requires_confirm' => true ) ) as $no ) {
			$this->assertFalse( ZANA_Actions::went_through( $no ), json_encode( $no ) );
		}
	}

	public function test_the_model_knows_the_arguments_of_every_change_it_may_offer(): void {
		$w = self::world();
		foreach ( $w['writes'] as $verb ) {
			$this->assertTrue( ! $w['told'][ $verb ] || $w['args'][ $verb ], $verb . ': its arguments are said nowhere (its summary, or ZANA_Actions::HOW)' );
			$this->assertStringNotContainsString( strtok( $verb, '.' ) . ' ' . str_replace( '_', ' ', substr( strstr( $verb, '.' ), 1 ) ), $w['names'][ $verb ], $verb . ' has no words of its own' );
		}
	}

	public function test_something_missing_is_asked_for_before_a_card_is_shown(): void {
		foreach ( self::world()['asks'] as $what => $r ) {
			$this->assertFalse( $r['held'], $what . ': ' . $r['card'] );
			$this->assertSame( array(), $r['happened'], $what );
			$this->assertNotSame( '', trim( $r['card'] ), $what );
		}
		$asks = self::world()['asks'];
		$this->assertStringContainsString( 'Why should Alex Example be left out?', $asks['survey, no reason']['card'] );
		$this->assertStringContainsString( 'alex@example.com', $asks['survey, two']['card'] );
		$this->assertStringContainsString( 'no follow-up for Riley Example', $asks['survey, unknown']['card'] );
		$this->assertStringContainsString( 'only plan a door-hanger route when you ask', $asks['route, not asked for']['card'] );
		$this->assertStringContainsString( 'Who should walk it?', $asks['route, name made up']['card'] );
	}

	/** What stands on a card is all of what a press does: nothing that decides about it is left unsaid. */
	public function test_a_card_says_the_whole_of_what_would_happen(): void {
		$w = self::world();
		foreach ( array(
			'estimate.create' => array( 'for Alex Example', '1 × Garden lamp', '111.00' ),
			'estimate.modify' => array( '#1042 for Alex Example', 'quantity 1 to 2', '222.00' ),
			'estimate.send'   => array( '#1042 to Alex Example', 'To: alex@example.com' ),
			'estimate.stub'   => array( 'the lead of Sam Example', 'Jordan Example (JE)' ),
		) as $verb => $words ) {
			foreach ( $words as $word ) {
				$this->assertStringContainsString( $word, $w['works'][ $verb ]['card'], $verb );
			}
		}
		$this->assertStringContainsString( 'Last words.', $w['cards']['a long letter']['card'], 'a letter is shown whole' );
		$this->assertStringContainsString( 'CRM lead: #77', $w['cards']['the CRM numbers']['card'] );
		$this->assertStringContainsString( 'CRM contact: #78', $w['cards']['the CRM numbers']['card'] );
		$this->assertStringContainsString( 'For this job only.', $w['cards']['for one job']['card'] );
		$this->assertStringNotContainsString( 'For this job only.', $w['works']['survey.exclude']['card'] );
		$this->assertSame( array(), $w['somebody else']['happened'], 'a hand-off goes to whom the card named, or to nobody' );
		$this->assertStringContainsString( 'somebody else', $w['somebody else']['said']['message'] );
	}
}
