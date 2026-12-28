<?php
/**
 * A photo of something written by hand, read for Prep: who reads it, what is sent, and what of the answer is believed.
 *
 *   - the site's Ai reads first, as the kind of call that takes pictures; a hub of the business's own reads when that
 *     gives nothing; the model gateway is never asked, whatever is set up;
 *   - time is kept back for the hub only where one is connected;
 *   - what a person typed goes to the site's Ai coded; the hub is sent pictures drawn again, with nothing else in them;
 *   - every number is checked: against what a size or a count can be, and against what the reader says it read. What does not
 *     agree is a question for a person, never a guess, and never left out in silence;
 *   - no words of the hub's reach the order, and the log holds code words and numbers only;
 *   - a reading that failed names each reader's real reason.
 *
 * The router and the coder are the real ones, over a scripted provider.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-reader-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-photo-shrink.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-photo-reader.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-sections.php';

final class PrepPhotoReaderTest extends ZPrepAi_Case {

	/** @var Zdz_Test_Router */
	private $r;
	/** @var ZDZ_LLM_Fake */
	private $provider;
	/** @var ZPrepAi_Gateway */
	private $gw;
	/** @var array what the hub was asked: [ user id, request ] each. */
	private $hub = array();
	private $log;
	private $log_was;

	protected function business(): array {
		return array_merge( parent::business(), array(
			'zdz_model_slot_llm_primary'      => 'example-large-1',
			'zdz_model_slot_llm_quick'        => 'example-small-1',
			'zdz_model_slot_llm_fallback'     => 'example-large-0',
			'zdz_llm_model_prices'            => array( 'example-large-1' => array( 3, 3.75, 6, 0.3, 15 ), 'example-small-1' => array( 1, 1.25, 2, 0.1, 5 ), 'example-large-0' => array( 6, 7.5, 12, 0.6, 30 ) ),
			'zdz_llm_budgets'                 => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'               => ZDZ_LLM_Ledger::DB_VERSION,
			'zdz_core_anthropic_api_key'      => 'example-key',
			'zdz_core_anthropic_workspace_id' => 'example-workspace',
		) );
	}

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['zdz_test_options']['zprep_settings']['ai_model'] = 'example-gateway-1';
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 2 => array( 'zdz_tech' ) );
		$GLOBALS['zdz_test_user_caps']    = array( 1 => array( 'manage_options' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->r             = new Zdz_Test_Router();
		$this->r->test_coder = $this->coder;
		$r                   = $this->r;
		ZDZ_LLM_Ledger::$now = static function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZPREP_AI::$router  = static function ( $role, $req, $ctx ) use ( $r ) { return $r->handle( $role, $req, $ctx ); };
		ZPREP_AI::$clock   = static function () use ( $r ) { return $r->clock; };
		$this->gw          = new ZPrepAi_Gateway();
		$gw                = $this->gw;
		ZPREP_AI::$gateway = static function () use ( $gw ) { return $gw; };
		$this->provider( array() );
		$this->log     = (string) tempnam( sys_get_temp_dir(), 'zprepph' );
		$this->log_was = array( ini_get( 'log_errors' ), ini_get( 'error_log' ) );
		ini_set( 'log_errors', '1' );
		ini_set( 'error_log', $this->log );
	}

	protected function tearDown(): void {
		ini_set( 'log_errors', (string) $this->log_was[0] );
		ini_set( 'error_log', (string) $this->log_was[1] );
		@unlink( $this->log );
		$this->assertSame( array(), $this->gw->calls, 'a picture never goes to the model gateway' );
		ZPREP_Photo_Reader::$hub = null;
		ZDZ_LLM_Ledger::$now     = null;
		ZDZ_LLM_Ledger::forget();
		parent::tearDown();
	}

	/* ── what a test sets up ────────────────────────────────────────────── */

	private function provider( array $answers ): void {
		$r              = $this->r;
		$this->provider = new ZDZ_LLM_Fake( $answers, array(), static function ( $s ) use ( $r ) { $r->clock += $s; } );
		$r->fake        = $this->provider;
	}

	/** The hub answers with $answer (or what it returns), after $seconds. */
	private function hub( $answer, float $seconds = 6.0 ): void {
		$this->hub               = array();
		ZPREP_Photo_Reader::$hub = function ( int $uid, array $req ) use ( $answer, $seconds ) {
			$this->hub[]      = array( $uid, $req );
			$this->r->clock += $seconds;
			return is_callable( $answer ) ? $answer( $req ) : $answer;
		};
	}

	private static function answer( array $j, float $seconds = 5 ): callable {
		return static function () use ( $j, $seconds ) { return ZDZ_LLM_Fake::answer( 'Here it is: ' . json_encode( $j, JSON_UNESCAPED_UNICODE ), array(), $seconds ); };
	}

	private static function error( string $kind, float $secs = 0.2 ): WP_Error {
		return new WP_Error( 'zdz_llm_x', 'the service said: Alex Example', array( 'status' => 0, 'kind' => $kind, 'secs' => $secs ) );
	}

	/** Nobody can be reached, however often it is asked. */
	private static function busy(): array {
		return array_fill( 0, 6, self::error( 'overloaded' ) );
	}

	/** A photo as the page sends one: red in the corner where the page begins. */
	private static function photo( int $w = 40, int $h = 30, int $turn = 0, string $type = 'jpeg' ): string {
		$im = imagecreatetruecolor( $w, $h );
		imagefilledrectangle( $im, 0, 0, $w, $h, (int) imagecolorallocate( $im, 255, 255, 255 ) );
		imagefilledrectangle( $im, 0, 0, intdiv( $w, 4 ), intdiv( $h, 4 ), (int) imagecolorallocate( $im, 255, 0, 0 ) );
		ob_start();
		'png' === $type ? imagepng( $im ) : imagejpeg( $im, null, 90 );
		$b = (string) ob_get_clean();
		if ( $turn > 0 ) { // the camera's own note of how it was held
			$note = "Exif\x00\x00MM\x00\x2a\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01" . pack( 'n', $turn ) . "\x00\x00\x00\x00\x00\x00";
			$b    = "\xff\xd8\xff\xe1" . pack( 'n', strlen( $note ) + 2 ) . $note . substr( $b, 2 );
		}
		return 'data:image/' . $type . ';base64,' . base64_encode( $b );
	}

	private function read_order( ?array $photos = null, float $seconds = 52 ): ?array {
		return ZPREP_Photo_Reader::order( $photos ?? array( self::photo() ), $this->r->clock + $seconds );
	}

	private function read_run( array $about = array(), float $seconds = 52 ): ?array {
		return ZPREP_Photo_Reader::run( array( self::photo() ), $about, $this->r->clock + $seconds );
	}

	private function logged(): string {
		return (string) file_get_contents( $this->log );
	}

	const PAGE = array(
		'label_seen' => 'Example job, 1450 Example Avenue', 'names_a_customer' => true,
		'rows'       => array(
			array( 'area' => 'lamp', 'area_text' => 'Lamps', 'qty' => 12, 'width' => 12, 'height' => 24, 'cut_mark' => true, 'read_as' => '(12) 12" x 24" with a tick', 'uncertain' => false ),
			array( 'area' => 'other', 'area_text' => 'by the door', 'qty' => 2, 'width' => 10.5, 'height' => 20, 'cut_mark' => false, 'read_as' => '2 of 10 1/2 x 20', 'uncertain' => false ),
		),
		'notes'         => array( array( 'text' => '1 tall shelf for the back', 'asks_for_a_piece' => true, 'qty' => 1, 'width' => null, 'height' => null ), array( 'text' => 'needed Friday', 'asks_for_a_piece' => false ) ),
		'transcription' => 'Lamps (12) 12 x 24',
	);

	/* ── the site's Ai ──────────────────────────────────────────────────── */

	public function test_the_sites_ai_reads_a_page_as_a_document(): void {
		$this->provider( array( self::answer( self::PAGE ) ) );
		$asked  = array();
		$router = ZPREP_AI::$router;
		ZPREP_AI::$router = static function ( $role, $req, $ctx ) use ( &$asked, $router ) { $asked[] = array( $role, $req, $ctx ); return $router( $role, $req, $ctx ); };
		$photo = self::photo();
		$out   = $this->read_order( array( $photo, self::photo( 30, 30, 0, 'png' ) ) );
		$this->assertIsArray( $out );
		$this->assertSame( array( 'read_document', 'prep', true ), array( $asked[0][0], $asked[0][2]['caller'], $asked[0][1]['system_company'] ) );
		$parts = $this->provider->requests[0]['messages'][0]['content'];
		$this->assertSame( array( 'text', 'image', 'image' ), array_column( $parts, 'type' ) );
		$this->assertSame( array( 'image/jpeg', 'image/png' ), array_column( array_slice( $parts, 1 ), 'media_type' ) );
		$this->assertSame( substr( $photo, strpos( $photo, ',' ) + 1 ), $parts[1]['data'], 'the picture as the page sent it' );
		$this->assertStringContainsString( 'Copy every number exactly as written', $asked[0][1]['system'] );
		$this->assertSame( array( 'ai', 'ok', '' ), array( ZPREP_Photo_Reader::last()['via'], ZPREP_Photo_Reader::last()['ai'], ZPREP_Photo_Reader::last()['hub'] ) );
		$this->assertSame( array( 12, 2, 1 ), array_column( $out['rows'], 'qty' ) );
		$page = ZPREP_Photo_Reader::for_page();
		$this->assertSame( array( 'ai', '' ), array( $page['via'], $page['said'] ) );
		$this->assertStringContainsString( 'A picture cannot be coded', $page['label'], 'the office is told, with Debug on' );
		$GLOBALS['zdz_test_current_user'] = 2;
		$this->assertArrayNotHasKey( 'label', ZPREP_Photo_Reader::for_page() );
		foreach ( array( 'Example job', '1450', 'tall', 'Friday' ) as $word ) {
			$this->assertStringNotContainsString( $word, $this->logged(), 'no word of the page in the log' );
		}
		$this->assertStringContainsString( 'Prep [photo] order: photos=2 ai=ok hub=- via=ai model=example-large-1', $this->logged() );
	}

	/** Without a hub, the Ai has nearly all the time; with one connected, the hub's share is kept back. */
	public function test_time_is_kept_only_for_a_hub_that_is_there(): void {
		$given  = array();
		$router = ZPREP_AI::$router;
		$r      = $this->r;
		ZPREP_AI::$router = static function ( $role, $req, $ctx ) use ( &$given, $router, $r ) { $given[] = $ctx['deadline'] - $r->clock; return $router( $role, $req, $ctx ); };
		$this->provider( array( self::answer( self::PAGE ), self::answer( self::PAGE ), self::answer( self::PAGE ), self::answer( self::PAGE ) ) );
		$this->read_order();
		$this->hub( null );
		$this->read_order();
		$GLOBALS['zdz_test_filters']['zprep_photo_hub_seconds'] = static function () { return 1; };
		$this->read_order();
		$GLOBALS['zdz_test_filters']['zprep_photo_hub_seconds'] = static function () { return 900; };
		$this->read_order( null, 60 );
		$this->assertEqualsWithDelta( array( 50.0, 24.0, 52.0 - ZPREP_AI::RESERVE_S, 20.0 ), $given, 0.01, 'none; the usual share; never less than a reader needs; never more than 40 s' );
		$this->assertSame( array(), $this->hub, 'read already: the hub is not asked' );
	}

	/* ── the hub ────────────────────────────────────────────────────────── */

	const FROM_HUB = array(
		'kind' => 'order', 'names_a_customer' => true, 'label_seen' => 'Alex Example',
		'rows'  => array(
			array( 'area' => 'lamp', 'area_text' => 'Alex Example', 'qty' => 12, 'width' => 12, 'height' => 24, 'cut_mark' => true, 'uncertain' => false, 'read_as' => 'call 555-0177 about 12' ),
			array( 'area' => 'Alex', 'qty' => 2, 'width' => 10.5, 'height' => null, 'cut_mark' => 'yes', 'uncertain' => true, 'read_as' => '' ),
			'nonsense',
		),
		'notes' => array( array( 'text' => 'shelf for Alex Example', 'asks_for_a_piece' => true, 'qty' => 1, 'width' => 11, 'height' => 111 ), array( 'text' => 'Alex says hurry', 'asks_for_a_piece' => false ) ),
		'transcription' => 'Alex Example, 555-0177',
	);

	public function test_the_hub_reads_when_the_ai_gives_nothing_and_none_of_its_words_are_kept(): void {
		$this->provider( self::busy() );
		$this->hub( self::FROM_HUB );
		$out = $this->read_order( array( self::photo( 2400, 1200 ) ) );
		$this->assertCount( 1, $this->hub );
		list( $uid, $req ) = $this->hub[0];
		$this->assertSame( array( 1, 'order', 1 ), array( $uid, $req['kind'], count( $req['images'] ) ) );
		$this->assertSame( array_keys( ZPREP_Photo_Order::areas() ), $req['areas'] );
		$this->assertGreaterThan( 20, $req['seconds'] );
		$size = getimagesizefromstring( ZPREP_Photo_Shrink::bytes( $req['images'][0] ) );
		$this->assertSame( array( 1600, 800, 'image/jpeg' ), array( $size[0], $size[1], $size['mime'] ), 'drawn again, small enough' );

		$this->assertSame( array( 12, 2, 1 ), array_column( $out['rows'], 'qty' ) );
		$this->assertSame( array( '(12) 12 x 24 with a tick', '(2) 10.5 x ?', '' ), array_column( $out['rows'], 'read_as' ), 'said from the numbers' );
		$this->assertSame( array( '', 'size', 'check' ), array_column( $out['rows'], 'needs' ), 'what came from a note in words is always looked at' );
		$this->assertSame( array( true, false, false ), array_column( $out['rows'], 'cut_before' ), 'a tick is true, not a word' );
		$this->assertTrue( $out['names_a_customer'] );
		$this->assertStringNotContainsString( 'Alex', (string) json_encode( $out ) );
		$this->assertStringNotContainsString( '0177', (string) json_encode( $out ) );
		$this->assertSame( array( 'hub', 'Read by the hub.' ), array( ZPREP_Photo_Reader::for_page()['via'], ZPREP_Photo_Reader::for_page()['said'] ) );
		$this->assertStringContainsString( 'ai=busy hub=ok via=hub', $this->logged() );
	}

	public function test_what_the_hub_is_not_asked(): void {
		$this->provider( array_merge( self::busy(), self::busy(), self::busy(), self::busy() ) );
		$this->hub( self::FROM_HUB );
		$why = function ( $photos, float $seconds = 52 ): string {
			$this->assertNull( $this->read_order( $photos, $seconds ) );
			return ZPREP_Photo_Reader::last()['hub'];
		};
		$this->assertSame( 'many', $why( array_fill( 0, 4, self::photo() ) ) );
		$this->assertSame( 'picture', $why( array( 'data:image/heic;base64,' . base64_encode( 'not a picture GD opens' ) ) ), 'nor one it could not draw again' );
		$this->assertSame( 'picture', ZPREP_Photo_Reader::last()['ai'], 'and the Ai does not take one of those either' );
		$this->assertSame( 'time', $why( null, 8.5 ) );
		$this->assertSame( array(), $this->hub );
	}

	/** Every reason is a sentence of its own, with what to do next; none quotes a service. */
	public function test_a_photo_nobody_could_read_says_why(): void {
		$said = array();
		foreach ( array( 'setup', 'asleep', 'old', 'busy', 'too_big', 'time', 'whatever' ) as $why ) {
			$this->provider( self::busy() );
			$this->hub( array( 'sent' => false, 'why' => $why ) );
			$this->assertNull( $this->read_order() );
			$said[ $why ] = ZPREP_Photo_Reader::failure_message( 'Type the order in instead.' );
			$this->assertMatchesRegularExpression( '/\AThe photo could not be read\. The site’s Ai is busy right now\. The hub [a-z][^.]+\. Type the order in instead\.\z/u', $said[ $why ] );
		}
		$this->assertCount( 7, array_unique( $said ) );
		foreach ( array( null, array( 'kind' => 'run', 'panels' => array() ), 'text', array() ) as $odd ) {
			$this->provider( self::busy() );
			$this->hub( $odd );
			$this->assertNull( $this->read_order() );
			$this->assertSame( 'model', ZPREP_Photo_Reader::last()['hub'], 'an answer that is not one' );
		}
		$this->hub( static function () { throw new RuntimeException( 'the hub said Alex Example' ); } );
		$this->provider( self::busy() );
		$this->assertNull( $this->read_order() );
		$this->assertStringNotContainsString( 'Alex', $this->logged() . ZPREP_Photo_Reader::failure_message( '' ) );

		// The site's Ai alone: what an administrator can do is said too.
		ZPREP_Photo_Reader::$hub = null;
		$this->provider( array( self::error( 'auth' ) ) );
		$this->assertNull( $this->read_order() );
		$this->assertSame( 'The photo could not be read. The site’s Ai refused the site’s key. An administrator can check Zorderz → Credentials. Type it.', ZPREP_Photo_Reader::failure_message( 'Type it.' ) );
	}

	/** With nothing set up nothing is asked; the gateway, set up or not, does not count. */
	public function test_who_can_read_here(): void {
		$this->assertTrue( ZPREP_Photo_Reader::ready() );
		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array();
		$this->assertTrue( ZPREP_AI::ready(), 'the gateway could read a note' );
		$this->assertFalse( ZPREP_Photo_Reader::ready(), 'and may not read a photo' );
		$this->assertNull( $this->read_order() );
		$this->assertSame( array( 'setup', 'none' ), array( ZPREP_Photo_Reader::last()['ai'], ZPREP_Photo_Reader::last()['hub'] ) );
		$this->assertSame( 'The photo could not be read. The site’s Ai is not set up. An administrator can check Zorderz → Ai usage. Type it.', ZPREP_Photo_Reader::failure_message( 'Type it.' ) );
		$this->hub( self::FROM_HUB );
		$this->assertTrue( ZPREP_Photo_Reader::ready() );
		$this->assertCount( 3, $this->read_order()['rows'], 'the hub alone' );
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'road' => 'gateway' );
		ZPREP_Photo_Reader::$hub = null;
		$this->assertNull( $this->read_order() );
		$this->assertStringContainsString( 'switched off for Prep', ZPREP_Photo_Reader::failure_message( '' ) );
		$this->assertSame( array(), $this->provider->requests );
	}

	/* ── what a page says ───────────────────────────────────────────────── */

	/** A shop with three kinds of its own, one name inside another's. */
	private function kinds(): array {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array(
			array( 'key' => 'side', 'label' => 'Side panel', 'words' => array( 'side panel', 'flank' ) ),
			array( 'key' => 'lamp', 'label' => 'Lamp', 'words' => array( 'lamp' ) ),
			array( 'key' => 'big_lamp', 'label' => 'Large lamp', 'words' => array( 'large lamp' ) ),
		);
		ZPREP_Kinds::flush();
		return ZPREP_Photo_Order::areas();
	}

	/** The headings a page may be written under are the business's own words for its kinds; with none set there are none. */
	public function test_headings_are_the_businesss_own(): void {
		$this->assertSame( array(), ZPREP_Photo_Order::areas() );
		$this->assertStringNotContainsString( '(', explode( "\n", ZPREP_Photo_Order::system_prompt( array() ) )[1], 'no heading is made up' );
		$this->assertStringContainsString( '"area": "other"', ZPREP_Photo_Order::system_prompt( array() ) );
		$areas = $this->kinds();
		$this->assertSame( array( 'side panel' => 'side', 'lamp' => 'lamp', 'large lamp' => 'big_lamp', 'flank' => 'side' ), $areas );
		$this->assertStringContainsString( '"area": "side panel|lamp|large lamp|flank|other"', ZPREP_Photo_Order::system_prompt( array_keys( $areas ) ) );
		$GLOBALS['zdz_test_filters']['zprep_photo_areas'] = static function ( $a ) { return $a + array( 'BY  the door' => 'side', 'x' => 'no_such_kind', 'a|b' => 'side', str_repeat( 'y', 41 ) => 'side', 'other' => 'side' ); };
		$this->assertSame( array( 'side panel', 'lamp', 'large lamp', 'flank', 'by the door' ), array_keys( ZPREP_Photo_Order::areas() ), 'a business may add its own; what is no heading or names no kind is dropped' );
	}

	public function test_the_kind_a_heading_means(): void {
		$areas = $this->kinds();
		foreach ( array(
			array( 'lamp', '', 'lamp' ),
			array( 'Large  Lamp', '', 'big_lamp' ),
			array( 'other', 'LARGE LAMPS, back wall', 'big_lamp' ),
			array( '', 'Side-panels', 'side' ),
			array( 'other', 'clamps', 'custom' ),
			array( 'other', 'by the door', 'custom' ),
			array( 'garage', '', 'custom' ),
		) as $c ) {
			$this->assertSame( $c[2], ZPREP_Photo_Order::kind_for( $c[0], $c[1], $areas ), json_encode( $c ) );
		}
	}

	private static function line( array $over ): array {
		return $over + array( 'area' => 'lamp', 'qty' => 3, 'width' => 12, 'height' => 24, 'cut_mark' => false, 'read_as' => '3 of 12 x 24', 'uncertain' => false );
	}

	/** Every line becomes a row; what could not be read is asked for, by its row, in a sentence that says what to do. */
	public function test_a_row_that_cannot_be_believed_asks_a_question(): void {
		$areas = $this->kinds();
		$out   = ZPREP_Photo_Order::parse_answer( array( 'rows' => array(
			self::line( array( 'cut_mark' => true ) ),
			self::line( array( 'qty' => null ) ),
			self::line( array( 'width' => 0, 'read_as' => '3 of ? x 24' ) ),
			self::line( array( 'uncertain' => true, 'area' => 'other', 'area_text' => 'large lamp' ) ),
			self::line( array( 'width' => '12"', 'height' => 500 ) ),
			self::line( array( 'qty' => -2, 'read_as' => '-2 of 12 x 24' ) ),
			self::line( array( 'width' => 24, 'height' => 12 ) ),
			self::line( array( 'qty' => 13, 'read_as' => '(12) 12 x 24' ) ),
			self::line( array( 'read_as' => '' ) ),
			self::line( array( 'width' => '10 1/2', 'height' => '20½', 'read_as' => '3) 10½ × 20 1/2 in' ) ),
			self::line( array( 'cut_mark' => 'false' ) ),
			'not a row',
		), 'notes' => array( array( 'text' => 'call before 9', 'asks_for_a_piece' => false ) ) ), $areas );
		$this->assertCount( 11, $out['rows'] );
		$this->assertSame( array( '', 'qty', 'size', 'check', 'size', 'qty', 'check', 'check', 'check', '', '' ), array_column( $out['rows'], 'needs' ) );
		$this->assertSame( 8, $out['questions'] );
		$this->assertSame( array( 'call before 9' ), $out['info'], 'a note that asks for no piece is no row' );
		$this->assertTrue( $out['rows'][0]['cut_before'] );
		$this->assertFalse( $out['rows'][10]['cut_before'], 'the word "false" is no tick' );
		$this->assertSame( array( '', 12.0, 24.0 ), array( $out['rows'][1]['qty'], $out['rows'][1]['width'], $out['rows'][1]['height'] ) );
		$this->assertSame( array( '', 12.0, '' ), array( $out['rows'][2]['width'], $out['rows'][4]['width'], $out['rows'][4]['height'] ), 'no size is ever 0, and a side longer than any sheet is a misread' );
		$this->assertSame( array( 10.5, 20.5 ), array( $out['rows'][9]['width'], $out['rows'][9]['height'] ) );
		$this->assertSame( 'big_lamp', $out['rows'][3]['kind'] );
		$q = array_column( $out['rows'], 'question' );
		$this->assertSame( 'Row 2 (Lamp): the count could not be read. Type it from the page.', $q[1] );
		$this->assertSame( 'Row 3 (Lamp): the size could not be read. Type the width and height in inches from the page.', $q[2] );
		$this->assertSame( 'Row 4 (Large lamp): the reader was not sure. Check it against the photo, then tick Checked.', $q[3] );
		$this->assertSame( 'Row 7 (Lamp): the row and what was read do not agree. Check it against the photo, then tick Checked.', $q[6] );
		$this->assertSame( $q[8], str_replace( 'Row 4 (Large lamp)', 'Row 9 (Lamp)', $q[3] ), 'nor sure, when it does not say what it read' );
		foreach ( array_filter( $q ) as $one ) {
			$this->assertMatchesRegularExpression( '/\b(?:Type|tick)\b.*\.\z/', $one );
			$this->assertLessThanOrEqual( 140, strlen( $one ) );
		}
	}

	/** A note in words that asks for a piece is a row; its size is never made up. */
	public function test_a_note_that_asks_for_a_piece(): void {
		$out = ZPREP_Photo_Order::parse_answer( array( 'notes' => array(
			array( 'text' => '1 tall shelf for the back wall', 'asks_for_a_piece' => true, 'qty' => 1, 'width' => null, 'height' => null ),
			array( 'text' => 'and one more, 12 x 24', 'asks_for_a_piece' => true, 'qty' => null, 'width' => 12, 'height' => 24 ),
			array( 'text' => '  ', 'asks_for_a_piece' => true ),
		) ), array() );
		$this->assertSame( array( 'custom', 1, '', '', false ), array( $out['rows'][0]['kind'], $out['rows'][0]['qty'], $out['rows'][0]['width'], $out['rows'][0]['height'], $out['rows'][0]['cut_before'] ) );
		$this->assertSame( array( '1 tall shelf for the back wall', '' ), array( $out['rows'][0]['notes'], $out['rows'][0]['read_as'] ), 'its words are in its notes, not said twice' );
		$this->assertMatchesRegularExpression( '/\ANo size is written for "1 tall shelf for the back wall"\. Type its width and height in inches so it can be cut\. Longer than [\d.]+ in\.\? Split it into two rows\.\z/', $out['rows'][0]['question'] );
		$this->assertSame( array( 1, 12.0, 'check', 'Row 2 (Custom) comes from a note in words. Check it against the photo, then tick Checked.' ), array( $out['rows'][1]['qty'], $out['rows'][1]['width'], $out['rows'][1]['needs'], $out['rows'][1]['question'] ), 'no code can hold a size against words' );
		$this->assertCount( 2, $out['rows'] );
	}

	/** A long or hostile answer cannot fill the form without end, and its words stay words. */
	public function test_an_answer_is_held_to_what_a_page_can_be(): void {
		$out = ZPREP_Photo_Order::parse_answer( array(
			'label_seen'    => str_repeat( 'é', 300 ) . "\x00\n",
			'rows'          => array_fill( 0, 200, self::line( array( 'read_as' => str_repeat( '3 of 12 x 24 ', 30 ) ) ) ),
			'notes'         => array_fill( 0, 50, array( 'text' => 'one more', 'asks_for_a_piece' => true, 'width' => 12, 'height' => 24 ) ),
			'transcription' => str_repeat( 'x', 9000 ),
		), array() );
		$this->assertCount( ZPREP_Photo_Order::MAX_ROWS, $out['rows'] );
		$this->assertSame( array( 120, 4000, 120 ), array( mb_strlen( $out['label_seen'] ), strlen( $out['transcription'] ), strlen( $out['rows'][0]['read_as'] ) ) );
		$this->assertSame( array(), ZPREP_Photo_Order::parse_answer( array( 'rows' => 'none', 'notes' => 5, 'label_seen' => array( 'x' ) ), array() )['rows'] );
		$this->assertSame( array( 'a' => 1 ), ZPREP_Photo_Order::json_in( "Here:\n```json\n{\"a\":1}\n```" ) );
		foreach ( array( 'no json here', '[1,2', '}{', '"text"' ) as $odd ) {
			$this->assertNull( ZPREP_Photo_Order::json_in( $odd ) );
		}
	}

	/* ── a run's sheet ──────────────────────────────────────────────────── */

	const SHEET = array(
		'transcription' => "12 tall\n24, 24, 20 1/2 x2\n6' at the end",
		'panels'        => array(
			array( 'h' => 12, 'w' => 24, 'qty' => 2, 'label' => 'by the post' ),
			array( 'h' => 12, 'w' => 20.5, 'qty' => 2 ),
			array( 'h' => 12, 'w' => 72, 'qty' => 1 ),
			array( 'h' => 12, 'w' => null, 'qty' => 1, 'uncertain' => true ),
		),
	);

	public function test_a_runs_sheet_and_what_was_typed_with_it(): void {
		$this->provider( array( self::answer( self::SHEET ) ) );
		$out = $this->read_run( array( 'run_height_in' => 12, 'run_length_in' => 111, 'hint' => 'Alex Example says the 24 is by the gate, code 4821#' ) );
		$this->assertSame( array( 24.0, 20.5, 72.0, '' ), array_column( $out['panels'], 'w' ), 'in the page\'s order, the one that could not be read too' );
		$this->assertSame( array( 'by the post', '', '', '' ), array_column( $out['panels'], 'label' ) );
		$this->assertSame( array( false, false, true, true ), array_column( $out['panels'], 'check' ), 'a length worked out from feet, and one that is missing, are a person\'s to look at' );
		$this->assertSame( 2, $out['questions'] );
		$texts = implode( '', array_column( $this->provider->requests[0]['messages'][0]['content'], 'text' ) );
		$this->assertStringContainsString( 'about 12 inches high', $texts );
		$this->assertStringContainsString( 'about 111 inches long', $texts );
		$this->assertSame( array(), self::leaks( $texts, array( 'Alex', '4821' ) ), 'what was typed goes coded' );
		$this->assertStringContainsString( 'image', implode( ' ', array_column( $this->provider->requests[0]['messages'][0]['content'], 'type' ) ) );
	}

	public function test_a_run_read_by_the_hub(): void {
		$this->provider( self::busy() );
		$this->hub( array( 'kind' => 'run', 'transcription' => 'Alex Example 12 x 24', 'panels' => array( array( 'h' => 12, 'w' => 24, 'qty' => 3, 'label' => 'Alex' ), array( 'h' => 12, 'w' => 'tall', 'qty' => 1 ), array( 'h' => null, 'w' => null, 'qty' => 1, 'uncertain' => true ), array( 'h' => 12, 'w' => 40, 'qty' => 1, 'uncertain' => true ), 7 ) ) );
		$out = $this->read_run( array( 'run_height_in' => 12, 'hint' => 'Alex Example\'s side gate' ) );
		$req = $this->hub[0][1];
		$this->assertSame( array( 'run', 12.0, 0.0, 'Alex Example\'s side gate' ), array( $req['kind'], $req['context']['run_height_in'], $req['context']['run_length_in'], $req['context']['hint'] ), 'the business\'s own computer gets the words as typed' );
		$this->assertArrayNotHasKey( 'areas', $req );
		$this->assertSame( '12 x 24 x3; 12 x ?; ? x ?; 12 x 40', $out['transcription'] );
		$this->assertSame( array( 'h' => 12.0, 'w' => 24.0, 'qty' => 3, 'label' => '', 'check' => false ), $out['panels'][0] );
		$this->assertSame( array( 'h' => 12.0, 'w' => '', 'qty' => 1, 'label' => '', 'check' => true ), $out['panels'][1], 'a panel with a number missing keeps its place' );
		$this->assertSame( array( array( '', true ), array( 40.0, true ) ), array( array( $out['panels'][2]['w'], $out['panels'][2]['check'] ), array( $out['panels'][3]['w'], $out['panels'][3]['check'] ) ), 'what the hub was not sure of is asked here too' );
		$this->assertCount( 4, $out['panels'] );
	}

	/** A person's words that cannot be coded are not sent; the hub, which needs no coding, still reads. */
	public function test_no_coder_no_words(): void {
		$broken = new class() {
			public function encode( $t, $i = null, $k = false, $s = null, array $o = array() ) { return $t; }
			public function open( $c ) { return null; }
			public function decode( $t, $s ) { return $t; }
			public function index() { throw new RuntimeException( 'the list of names broke' ); }
		};
		ZPREP_Reader_Codes::$source = static function () use ( $broken ) { return $broken; };
		$this->hub( array( 'kind' => 'run', 'panels' => array( array( 'h' => 12, 'w' => 24, 'qty' => 1 ) ) ) );
		$this->assertCount( 1, $this->read_run( array( 'hint' => 'Alex Example says so' ) )['panels'] );
		$this->assertSame( array( 'coder', 'ok' ), array( ZPREP_Photo_Reader::last()['ai'], ZPREP_Photo_Reader::last()['hub'] ) );
		$this->assertSame( array(), $this->provider->requests );
	}

	public function test_what_a_sheets_numbers_may_be(): void {
		$one = static function ( array $p, string $page = '12 x 24' ): array { return ZPREP_Photo_Reader::finish_run( array( 'transcription' => $page, 'panels' => array( $p ) ) ); };
		$this->assertSame( array( 'h' => 12.0, 'w' => 24.0, 'qty' => 1, 'label' => '', 'check' => false ), $one( array( 'h' => '12"', 'w' => '24 in.' ) )['panels'][0] );
		$this->assertTrue( $one( array( 'h' => 12, 'w' => 24 ), '' )['panels'][0]['check'], 'the reader wrote nothing down: there is nothing to hold it against' );
		$this->assertTrue( $one( array( 'h' => 12, 'w' => 42 ) )['panels'][0]['check'], 'two digits changed places' );
		$this->assertTrue( $one( array( 'h' => 12, 'w' => 24, 'qty' => 3 ) )['panels'][0]['check'], 'a count that is not on the page' );
		$this->assertFalse( $one( array( 'h' => 12, 'w' => 24, 'qty' => 3 ), '12 x 24 (3)' )['panels'][0]['check'] );
		foreach ( array( 0, -4, 1201, '24 or 25', true, array( 24 ), '1/2/3' ) as $bad ) {
			$p = $one( array( 'h' => 12, 'w' => $bad ) )['panels'][0];
			$this->assertSame( array( '', true ), array( $p['w'], $p['check'] ), json_encode( $bad ) . ' is no length: an empty box, and a question' );
		}
		$this->assertSame( array( 1, true ), array( $one( array( 'h' => 12, 'w' => 24, 'qty' => 2.5 ) )['panels'][0]['qty'], $one( array( 'h' => 12, 'w' => 24, 'qty' => 2.5 ) )['panels'][0]['check'] ) );
		$this->assertSame( array(), $one( array( 'label' => 'total' ) )['panels'], 'no measurement at all' );
		$this->assertSame( array(), ZPREP_Photo_Reader::finish_run( array( 'panels' => 'none' ) )['panels'] );
		$many = ZPREP_Photo_Reader::finish_run( array( 'transcription' => '12 24', 'panels' => array_fill( 0, 200, array( 'h' => 12, 'w' => 24, 'label' => str_repeat( 'é', 90 ) . "\n\x07" ) ) ) );
		$this->assertSame( array( ZPREP_Sections::MAX_PANELS, 64 ), array( count( $many['panels'] ), mb_strlen( $many['panels'][0]['label'] ) ) );
	}

	/* ── the photos themselves ──────────────────────────────────────────── */

	public function test_which_photos_a_request_carries(): void {
		$ok = self::photo();
		$this->assertSame( array( $ok, $ok ), ZPREP_Photo_Reader::pictures( json_encode( array( 'https://example.com/a.jpg', $ok, 7, 'data:text/html;base64,AAAA', $ok, $ok ) ), 2 ) );
		$this->assertSame( array( $ok ), ZPREP_Photo_Reader::pictures( array( $ok ), 3 ) );
		$this->assertSame( array(), ZPREP_Photo_Reader::pictures( json_encode( array( 'data:image/jpeg;base64,' . str_repeat( 'A', ZPREP_Photo_Order::MAX_BYTES ) ) ), 3 ), 'larger than Prep takes' );
		foreach ( array( '', 'nonsense', null, '{"a":1}', 5 ) as $odd ) {
			$this->assertSame( array(), ZPREP_Photo_Reader::pictures( $odd, 3 ) );
		}
	}

	/** Drawn again, a photo is upright whichever way the camera was held, and nothing the camera wrote is left in it. */
	public function test_a_photo_is_drawn_again_upright(): void {
		$corner = static function ( string $url ): array {
			$b  = ZPREP_Photo_Shrink::bytes( $url );
			$im = imagecreatefromstring( $b );
			$w  = imagesx( $im );
			$h  = imagesy( $im );
			$at = '';
			foreach ( array( 'top left' => array( 2, 2 ), 'top right' => array( $w - 3, 2 ), 'bottom left' => array( 2, $h - 3 ), 'bottom right' => array( $w - 3, $h - 3 ) ) as $name => $xy ) {
				$c = imagecolorsforindex( $im, imagecolorat( $im, $xy[0], $xy[1] ) );
				if ( $c['red'] > 180 && $c['green'] < 100 ) {
					$at .= $name;
				}
			}
			return array( $w, $h, $at, false !== strpos( $b, 'Exif' ) );
		};
		$is = array( 1 => 'top left', 2 => 'top right', 3 => 'bottom right', 4 => 'bottom left', 5 => 'top left', 6 => 'top right', 7 => 'bottom right', 8 => 'bottom left' );
		foreach ( $is as $turn => $where ) {
			$photo = self::photo( 80, 60, $turn );
			$this->assertSame( $turn, ZPREP_Photo_Shrink::orientation( ZPREP_Photo_Shrink::bytes( $photo ) ) );
			$this->assertSame( array( $turn > 4 ? 60 : 80, $turn > 4 ? 80 : 60, $where, false ), $corner( ZPREP_Photo_Shrink::shrink( $photo ) ), 'held as ' . $turn );
		}
		$this->assertSame( array( 1600, 1200 ), array_slice( $corner( ZPREP_Photo_Shrink::shrink( self::photo( 2400, 1800 ) ) ), 0, 2 ) );
		$this->assertSame( array( 30, 40 ), array_slice( $corner( ZPREP_Photo_Shrink::shrink( self::photo( 30, 40, 0, 'png' ) ) ), 0, 2 ), 'a small one is not made larger' );
	}

	public function test_a_picture_that_cannot_be_opened_is_not_sent_anywhere(): void {
		foreach ( array( '', 'data:image/jpeg,plain', 'data:text/plain;base64,QUJD', 'https://example.com/a.jpg', 'data:image/jpeg;base64,!!!', 'data:image/jpeg;base64,' . base64_encode( 'no picture' ) ) as $odd ) {
			$this->assertNull( ZPREP_Photo_Shrink::shrink( $odd ), $odd );
		}
		$huge = "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . pack( 'NN', 8000, 6001 ) . "\x08\x02\x00\x00\x00" . pack( 'N', 0 );
		$this->assertSame( 8000, getimagesizefromstring( $huge )[0] );
		$this->assertNull( ZPREP_Photo_Shrink::shrink( 'data:image/png;base64,' . base64_encode( $huge ) ), 'a small file that says it is enormous is not opened' );
		$this->assertFalse( ZPREP_Photo_Shrink::opens( 8000, 6001 ), 'past the most pixels one may have' );
		$this->assertFalse( ZPREP_Photo_Shrink::opens( 0, 10 ) );
		$this->assertFalse( ZPREP_Photo_Shrink::opens( 4000, 3000, 50 * 1048576 ), 'nor one that would not fit in the memory there is' );
		$this->assertTrue( ZPREP_Photo_Shrink::opens( 4000, 3000, 200 * 1048576 ) );
	}
}
