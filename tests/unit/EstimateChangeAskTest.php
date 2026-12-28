<?php
/**
 * Estimates, a change in words: what the Ai is asked has the names its instructions use, also after the words that are held back
 * from an outside service were covered; and an answer that is no use says what to do now.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';
require_once __DIR__ . '/support/people-on-the-books.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/llm/class-zdz-llm-cover.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/llm/class-zdz-llm-stand-ins.php';

/**
 * In processes of their own: the classes loaded here are ones other tests look for.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EstimateChangeAskTest extends TestCase {

	/** @var array[] what was asked */
	public static $asked = array();
	/** @var array[] what the Ai answers, in turn */
	public static $says = array();

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/interface-zest-ai-provider.php';
		foreach ( array( 'catalog', 'engine', 'dashboard', 'doc-renderer' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		self::$asked                 = array();
		self::$says                  = array();
		zdz_test_people( array( 'Casey Thornberry' ), array( 'Alex Example' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		zdz_test_people_forget();
	}

	private static function engine( bool $on = true ): ZEST_Estimate_Engine {
		$ai     = new class() implements ZEST_AI_Provider {
			public $on = true;
			public function is_configured(): bool { return $this->on; }
			public function complete( array $messages, array $opts = array() ): array {
				EstimateChangeAskTest::$asked[] = $messages;
				$a                              = array_shift( EstimateChangeAskTest::$says );
				return array( 'ok' => null !== $a, 'text' => (string) $a, 'error' => null === $a ? 'down' : '' );
			}
			public function parse_json( string $text ): ?array { $j = json_decode( $text, true ); return is_array( $j ) ? $j : null; }
		};
		$ai->on = $on;
		return new ZEST_Estimate_Engine( $ai );
	}

	private const LAMP = array( 'description' => 'Lamp', 'sub_description' => 'oak', 'quantity' => 2, 'unit_price' => 45 );

	public function test_the_ai_gets_the_names_its_instructions_use(): void {
		self::$says = array( 'Kitchen 24 x 36', '[]', '{"line_items":[{"description":"Lamp","sub_description":"oak","quantity":3,"unit_price":45}]}' );
		self::engine()->apply_modification( array( self::LAMP ), 'make it 3', array( 'user_id' => 0 ), array( 'https://example.com/note.jpg' ) );
		$ask = end( self::$asked );
		$in  = json_decode( $ask[1]['content'], true );
		$this->assertCount( 3, $in );
		$sent = json_decode( (string) ( new ZDZ_LLM_Stand_Ins() )->hide( $ask[1]['content'] ), true );
		$this->assertSame( array_keys( $in ), array_keys( $sent ), 'no name of a field is covered on the way' );
		foreach ( array_keys( $in ) as $name ) {
			$this->assertStringContainsString( '"' . $name . '"', $ask[0]['content'] );
		}
		$this->assertSame( 'Kitchen 24 x 36', end( $in ) );
	}

	/** @dataProvider answers */
	public function test_an_answer_that_is_no_use_says_what_to_do( ?string $answer ): void {
		self::$says = null === $answer ? array() : array( $answer );
		$out        = self::engine()->apply_modification( array( self::LAMP ), 'make it 3', array( 'user_id' => 0 ) );
		$this->assertFalse( $out['ok'] );
		$this->assertSame( 'The Ai gave no answer that can be used, so nothing was changed. Try again, say it another way, or use "Edit lines".', $out['error'] );
	}

	public static function answers(): array {
		return array( 'none at all' => array( null ), 'words' => array( 'Sure! Three lamps.' ), 'no lines' => array( '{"note":"done"}' ) );
	}

	public function test_without_an_ai(): void {
		$out = self::engine( false )->apply_modification( array( self::LAMP ), 'make it 3', array( 'user_id' => 0 ) );
		$this->assertSame( 'No Ai is connected, so a change in words cannot be read. Use "Edit lines".', $out['error'] );
	}
}
