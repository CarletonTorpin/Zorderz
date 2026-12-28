<?php
/**
 * Knowledge asks the Ai about a document on the platform's own road:
 *
 *   - the site's Ai once it is set up, else the model gateway; on both the customers the site knows are coded in the
 *     text, gate codes are cut out, and the stored title, synopsis and facts name the customers again;
 *   - the answer stays JSON, whatever is in a name;
 *   - a page's picture goes only as a picture of a document, and never by an address on the web;
 *   - a file's name is read word by word, so a customer in it is seen;
 *   - a document longer than one question is read in parts, and its summary, facts, and tags speak of all of it; no part
 *     begins or ends in the middle of a name;
 *   - with nothing set up, or a used-up budget, it says so.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
if ( ! function_exists( 'size_format' ) ) {
	function size_format( $b, $d = 0 ) { return round( $b / 1024 ) . ' KB'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-dashboard.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-indexer.php';

final class KnowledgeAiTest extends Zdz_Road_Case {

	const TEXT = "Warranty letter for Alex Example, call (555) 555-0142, alex@example.com, 14 Example Street. Gate code 4821. Two lamps, 12 x 24.\nSigned by Jordan Sample.";

	protected function setUp(): void {
		parent::setUp();
		ZKV_Words::$coder = $this->coder;
		$GLOBALS['zdz_test_options']['zdz_model_slot_knowledge'] = self::GATEWAY;
	}

	protected function tearDown(): void {
		ZKV_Words::$coder = null;
		parent::tearDown();
	}

	/** The question the indexer builds for a document. */
	private static function question( string $text = self::TEXT, string $name = 'Alex-Example_warranty-letter.pdf' ): array {
		$m = new ReflectionMethod( 'ZKV_Indexer', 'build_prompt' );
		$m->setAccessible( true );
		return $m->invoke( null, array( 'original_name' => $name, 'mime_type' => 'application/pdf', 'file_size' => 2048, 'user_context' => 'From Alex Example' ), $text );
	}

	/** A reader's answer: it writes the first two codes it was given where a person's name goes. */
	private static function read( string $sent ): string {
		$doc = substr( $sent, (int) strpos( $sent, 'Content:' ) );
		preg_match_all( '/⟦[ce]:[a-z0-9_]+⟧/iu', $doc, $m );
		return '```json' . "\n" . json_encode( array( 'title' => 'Warranty for ' . $m[0][0], 'synopsis' => $m[0][0] . ' has a warranty, signed by ' . end( $m[0] ), 'key_entities' => array( 'people' => array( $m[0][0], end( $m[0] ) ) ), 'key_facts' => array( 'Phone ' . $m[0][1] ), 'tags' => array( 'lamps' ) ), JSON_UNESCAPED_UNICODE ) . "\n```";
	}

	public static function roads(): array {
		return array( 'router' => array( 'router' ), 'gateway' => array( 'gateway' ) );
	}

	/** @dataProvider roads */
	public function test_a_document_is_read_with_customers_coded_and_kept_with_their_names( string $road ): void {
		$sent = '';
		if ( 'router' === $road ) {
			$this->with_router();
			$this->provider( array( static function ( $n ) use ( &$sent ) { $sent = self::words_of( $n ); return ZDZ_LLM_Fake::answer( self::read( $sent ) ); } ) );
		} else {
			$this->gw->script = array( static function ( $b ) use ( &$sent ) { $sent = self::words_at_gateway( $b ); return Zdz_Road_Gateway::ok( self::read( $sent ) ); } );
		}
		$this->assertTrue( ZKV_Dashboard::ai_ready() );
		$j = ZKV_Dashboard::parse_llm_json( ZKV_Dashboard::poe_query( 'an-own-key', self::question() ) );
		foreach ( array( 'Alex', 'Example', 'Jordan', '0142', 'alex@', '14 Example', '4821' ) as $w ) {
			$this->assertStringNotContainsString( $w, $sent, $road );
		}
		foreach ( array( 'Two lamps, 12 x 24', 'warranty letter', '[gate code sealed]', '"synopsis"' ) as $w ) {
			$this->assertStringContainsString( $w, $sent, $road );
		}
		$this->assertSame( array( 'Warranty for Alex Example', 'Alex Example has a warranty, signed by Jordan Sample', array( 'Alex Example', 'Jordan Sample' ), 'Phone (555) 555-0142' ), array( $j['title'], $j['synopsis'], $j['key_entities']['people'], $j['key_facts'][0] ) );
		$row = $this->rows()[0];
		$this->assertSame( array( 'knowledge-vault', 'extract', 'ok' ), array( $row['caller'], $row['role'], $row['outcome'] ) );
		$this->assertGreaterThan( 3, $row['coded_count'] );
	}

	public function test_a_name_with_a_quote_does_not_break_the_answer(): void {
		$this->db->customers[907] = 'Jordan "Jo" Sample';
		$this->gw->script         = array( Zdz_Road_Gateway::ok( '{"title":"For ⟦c:907⟧"}' ) );
		$j                        = ZKV_Dashboard::parse_llm_json( ZKV_Dashboard::poe_query( '', 'Letter of Jordan Sample' ) );
		$this->assertSame( 'For Jordan "Jo" Sample', $j['title'] );
	}

	public function test_a_page_goes_as_a_picture_and_never_by_an_address(): void {
		$page = array( 'type' => 'image_url', 'image_url' => array( 'url' => 'data:image/jpeg;base64,' . base64_encode( 'page' ) ) );
		$this->with_router();
		$this->provider( array( ZDZ_LLM_Fake::answer( '{"title":"A page"}' ) ) );
		$this->assertSame( '{"title":"A page"}', ZKV_Dashboard::poe_query( '', array( $page, array( 'type' => 'text', 'text' => 'Read it' ) ) ) );
		$this->assertSame( array( 'type' => 'image', 'media_type' => 'image/jpeg', 'data' => base64_encode( 'page' ) ), $this->router->fake->requests[0]['messages'][0]['content'][0] );
		$this->assertSame( array( 'read_document', 1 ), array( $this->rows()[0]['role'], $this->rows()[0]['picture_sent'] ) );
		$page['image_url']['url'] = 'https://example.com/page.jpg';
		$this->assertStringStartsWith( 'Error: ', ZKV_Dashboard::poe_query( '', array( $page ) ) );
		$this->assertCount( 1, $this->router->fake->requests );
	}

	public function test_a_failure_is_said_in_plain_words(): void {
		$GLOBALS['zdz_test_options']['zdz_model_slot_knowledge'] = '';
		$this->assertFalse( ZKV_Dashboard::ai_ready() );
		$this->assertStringContainsString( 'Nothing answers yet', ZKV_Dashboard::ai_words() );
		$this->assertSame( 'Error: The Ai is not set up yet. An administrator sets it up under Zorderz → Credentials and Zorderz → Ai usage.', ZKV_Dashboard::poe_query( '', 'hello' ) );
		$this->with_router( 0 );
		$this->assertSame( 'Error: The Ai\'s budget for this month is used up.', ZKV_Dashboard::poe_query( '', 'hello' ) );
		$this->assertSame( array(), $this->gw->sent );
	}

	/** The first look, while the form is open: a photo is looked at; of a file nobody can read, nothing is described. */
	public function test_the_first_look_at_a_file(): void {
		$ask = new ReflectionMethod( 'ZKV_Dashboard', 'get_ai_suggestions' );
		$ask->setAccessible( true );
		$app = ( new ReflectionClass( 'ZKV_Dashboard' ) )->newInstanceWithoutConstructor();
		$say = Zdz_Road_Gateway::ok( '{"title":"A brass lamp","category_slug":"","description":"A lamp of brass on a table."}' );
		$this->gw->script = array( $say, $say );
		$this->assertSame( 'A lamp of brass on a table.', $ask->invoke( $app, 'IMG_1234.jpg', 'image/jpeg', '', base64_encode( 'photo' ) )['description'] );
		$this->assertSame( 'data:image/jpeg;base64,' . base64_encode( 'photo' ), array_values( array_filter( array_column( $this->gw->sent[0]['messages'][1]['content'], 'image_url' ) ) )[0]['url'] );
		$got = $ask->invoke( $app, 'IMG_1235.heic', 'image/heic', '', '' );
		$this->assertSame( array( 'A brass lamp', '' ), array( $got['title'], $got['description'] ) );
		$this->assertStringContainsString( 'Nothing could be read in it yet', self::words_at_gateway( $this->gw->sent[1] ) );
	}

	/** Reads this text as a document, with these answers for its parts; [ the answer, what was asked ]. */
	private function read_long( string $text, array $answers ): array {
		$this->gw->script = $answers;
		$m                = new ReflectionMethod( 'ZKV_Indexer', 'read_in_parts' );
		$m->setAccessible( true );
		$doc    = array( 'id' => 5, 'original_name' => 'catalog.txt', 'mime_type' => 'text/plain', 'file_size' => strlen( $text ), 'user_context' => '' );
		$answer = $m->invoke( null, 5, $doc, $text, '', self::GATEWAY );
		return array( $answer, array_map( static function ( $b ) { return self::words_at_gateway( $b ); }, $this->gw->sent ) );
	}

	private static function part( string $title, string $kind, array $facts, string $says = '' ): array {
		return Zdz_Road_Gateway::ok( (string) json_encode( array( 'title' => $title, 'document_type' => $kind, 'category_slug' => 'technical' === $kind ? 'price-lists' : 'general', 'synopsis' => $says ? $says : 'About ' . $title . '.', 'key_facts' => $facts, 'key_entities' => array( 'products' => array( $title ) ), 'tags' => array( 'catalog', $title ) ) ) );
	}

	public function test_a_long_document_is_read_in_parts_to_its_end(): void {
		$text = 'The first page: lamps. ' . str_repeat( 'A lamp and its shade in many colors. ', 2600 ) . 'The last page: rugs, 40 x 60.';
		list( $answer, $asked ) = $this->read_long( $text, array(
			self::part( 'Lamps', 'general', array( 'A lamp is 20', 'A shade is 5', 'A bulb is 2' ) ),
			self::part( 'Shades', 'technical', array( 'A shade is 5', 'A frame is 9' ) ),
			self::part( 'Rugs', 'report', array( 'A rug is 80' ) ),
		) );
		$this->assertCount( 3, $asked, '96,000 characters are three questions' );
		$this->assertStringContainsString( 'Part 1 of 3', $asked[0] );
		$this->assertStringContainsString( 'The first page: lamps', $asked[0] );
		$this->assertStringContainsString( 'The last page: rugs, 40 x 60.', $asked[2] );
		$j = json_decode( (string) $answer, true );
		$this->assertSame( array( 'Lamps', 'technical', 'price-lists', 'About Lamps. About Shades. About Rugs.' ), array( $j['title'], $j['document_type'], $j['category_slug'], $j['synopsis'] ) );
		$this->assertSame( array( 'A lamp is 20', 'A shade is 5', 'A rug is 80', 'A frame is 9', 'A bulb is 2' ), $j['key_facts'], 'from every part in turn, each once' );
		$this->assertSame( array( 'Lamps', 'Shades', 'Rugs' ), $j['key_entities']['products'] );
		$this->assertSame( array( 'catalog', 'Lamps', 'Shades', 'Rugs' ), $j['tags'] );
	}

	public function test_a_part_that_fails_is_left_out_and_a_document_no_part_of_which_is_read_says_why(): void {
		$text = str_repeat( 'A lamp and its shade in many colors. ', 2600 );
		list( $answer ) = $this->read_long( $text, array( self::part( 'Lamps', 'general', array( 'A lamp is 20' ) ), Zdz_Road_Gateway::ok( 'no JSON here' ), self::part( 'Rugs', 'general', array( 'A rug is 80' ) ) ) );
		$this->assertSame( array( 'A lamp is 20', 'A rug is 80' ), json_decode( (string) $answer, true )['key_facts'] );
		$this->gw->sent = array();
		unset( $GLOBALS['zdz_test_options']['zkv_parts_5'] );   // what was read before is not asked again; here nothing was
		list( $answer, $asked ) = $this->read_long( $text, array( Zdz_Road_Gateway::ok( 'no' ), Zdz_Road_Gateway::ok( 'no' ), self::part( 'Rugs', 'general', array() ) ) );
		$this->assertStringStartsWith( 'Error: ', (string) $answer );
		$this->assertCount( 2, $asked, 'the rest is not asked' );
	}

	public function test_one_question_takes_forty_thousand_characters(): void {
		$this->assertSame( 40000, ZKV_Indexer::summary_max_chars() );
		$GLOBALS['zdz_test_filters']['zkv_summary_max_chars'] = static function () { return 100; };
		$this->assertSame( 12000, ZKV_Indexer::summary_max_chars() );
	}

	/** Of a very long document 25 parts are read, spread over its whole length; and a part begins and ends between two names. */
	public function test_the_parts_of_a_very_long_document_reach_its_end(): void {
		$parts_of = new ReflectionMethod( 'ZKV_Indexer', 'parts_of' );
		$parts_of->setAccessible( true );
		$GLOBALS['zdz_test_filters']['zkv_summary_max_chars'] = static function () { return 12000; };
		$text = '';
		for ( $page = 1; $page <= 500; $page++ ) { $text .= "Page $page. " . str_repeat( "Ask Alex Example\nabout the lamp. ", 30 ); }
		$parts = array_map( static function ( $p ) { return ZKV_Words::ready( $p[0], false, $p[1], $p[2] ); }, $parts_of->invoke( null, $text ) );
		$this->assertCount( 25, $parts );
		$this->assertStringContainsString( 'Page 1. ', $parts[0] );
		$this->assertStringContainsString( 'Page 500. ', $parts[24] );
		preg_match( '/Page (\d+)\./', $parts[12], $m );
		$this->assertEqualsWithDelta( 250, (int) $m[1], 25, 'the middle one is of the middle' );
		foreach ( $parts as $i => $part ) {
			$this->assertDoesNotMatchRegularExpression( '/Alex|Example/', $this->coder->encode( $part ), 'no half name at the edge of part ' . $i );
		}
	}

	public function test_a_files_name_is_read_word_by_word(): void {
		foreach ( array(
			'Alex-Example_estimate.pdf'      => 'Alex Example estimate .pdf',
			'letter to Alex-Example.pdf'     => 'letter to Alex Example .pdf',
			'AlexExample.PDF'                => 'Alex Example .PDF',
			'alex.example.letter.pdf'        => 'alex example letter .pdf',
			'2026-01-15-parking-plan.pdf'     => '2026-01-15 parking plan .pdf',
			'Price list (Q1) 12x24.csv'      => 'Price list (Q1) 12x24 .csv',
			'Jordan+Sample%20scan.jpg'       => 'Jordan Sample scan .jpg',
			'notes'                          => 'notes',
			'LetterToAlexExample_2026.pdf'   => 'Letter To Alex Example 2026 .pdf',
			'2026_LetterToAlexExample.pdf'   => '2026 Letter To Alex Example .pdf',
			'Mail from alex@example.com.eml' => 'Mail from alex@example.com .eml',
			'Call_555-555-0142.m4a'          => 'Call 555-555-0142 .m4a',
			'McExample_iPhone.png'           => 'McExample iPhone .png',
			'OExample letter.pdf'            => "O'Example letter .pdf",
			'part RXQ18BB23a.pdf'          => 'part RXQ18BB23a .pdf',
		) as $in => $out ) {
			$this->assertSame( $out, ZKV_Indexer::name_for_ai( $in ) );
		}
		// a name right before the file's ending is seen for one too
		foreach ( array( 'letter to Alex-Example.pdf', 'JordanSample.pdf', 'Alex_Example.pdf', '2026_LetterToAlexExample.pdf', 'alex@example.com.pdf' ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/alex|jordan/i', $this->coder->encode( 'File: ' . ZKV_Indexer::name_for_ai( $file ) . ' (application/pdf, 2 KB)' ), $file );
		}
	}
}
