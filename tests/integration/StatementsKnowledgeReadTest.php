<?php
/**
 * How a document of the Knowledge app is read, and what is kept when that goes wrong: what is known stays until the new
 * finding is saved, what a person changed meanwhile is theirs, a long document is read in steps and one that was cut off is
 * begun again, and what nobody could read is said and not described.
 *
 * The site's model gateway is a stand-in that writes down what it is asked and gives the answers a test has for it.
 *
 * @package Zorderz\Tests
 */

final class StatementsKnowledgeReadTest extends ZDZ_Database_Case {

	/** @var array[] what was asked: [ the words, how many pictures ] */
	public $asked = array();
	/** @var array the answers, in order: a list (the finding), a string, a callable giving one, or a WP_Error */
	public $answers = array();
	private $files = array();
	private $mails = array();

	public function set_up() {
		parent::set_up();
		update_option( 'zkv_ai_model', 'example-model' );
		$test                   = $this;
		ZDZ_LLM_Road::$gateway  = static function () use ( $test ) {
			return new class( $test ) {
				private $test;
				public function __construct( $test ) { $this->test = $test; }
				public function request( $sent, $temperature, $extra, $model ) {
					$c                   = $sent[1]['content'];
					$this->test->asked[] = array( is_string( $c ) ? $c : implode( "\n", array_column( $c, 'text' ) ), is_string( $c ) ? 0 : count( array_filter( array_column( $c, 'image_url' ) ) ) );
					$a                   = $this->test->answers ? array_shift( $this->test->answers ) : new WP_Error( 'zdz_http', 'no answer left' );
					$a                   = is_callable( $a ) ? $a() : $a;
					return is_wp_error( $a ) ? $a : array( 'text' => is_array( $a ) ? (string) wp_json_encode( $a ) : (string) $a, 'model' => $model, 'data' => array() );
				}
			};
		};
		add_filter( 'pre_wp_mail', array( $this, 'mailed' ), 10, 2 );
	}

	public function tear_down() {
		ZDZ_LLM_Road::$gateway = null;
		remove_filter( 'pre_wp_mail', array( $this, 'mailed' ) );
		remove_all_filters( 'zkv_step_seconds' );
		foreach ( $this->files as $f ) { if ( is_file( $f ) ) { unlink( $f ); } }
		ZKV_ACL::reset_cache();
		parent::tear_down();
	}

	public function mailed( $pre, $m ) { $this->mails[] = $m; return true; }

	private static function finding( string $title, array $more = array() ): array {
		return $more + array( 'title' => $title, 'category_slug' => 'general', 'synopsis' => 'What ' . $title . ' says.', 'document_type' => 'report', 'key_entities' => array( 'products' => array( 'lamp' ) ), 'key_facts' => array( 'A fact of ' . $title ), 'tags' => array( 'lamps' ) );
	}

	/** A document with a file of its own. */
	private function document( string $title, string $words, array $more = array(), string $end = 'txt' ): int {
		if ( function_exists( 'zkv_create_secure_vault_dir' ) ) { zkv_create_secure_vault_dir(); }
		$file          = ZKV_VAULT_DIR . '/' . ZKV_File_Names::random_name( 'x.' . $end );
		$this->files[] = $file;
		file_put_contents( $file, $words );
		return $this->put( 'zkv_documents', $more + array( 'uploaded_by' => 1, 'slug' => sanitize_title( $title ), 'title' => $title, 'original_name' => sanitize_title( $title ) . '.' . $end, 'mime_type' => 'text/plain', 'file_size' => strlen( $words ), 'file_url' => $file, 'status' => 'pending', 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ) );
	}

	private function doc( int $id ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $id ), ARRAY_A );
	}

	/** Its findings, the newest first. */
	private function found( int $id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_index WHERE document_id = %d ORDER BY id DESC", $id ), ARRAY_A );
	}

	private static function minutes_ago( int $n ): string {
		return gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - 60 * $n );
	}

	const WORDS = "The spring list of lamps and shades, with what each of them costs and how long it takes to come.\n";

	public function test_a_second_reading_that_fails_keeps_what_is_known(): void {
		$id            = $this->document( 'Spring list', self::WORDS );
		$this->answers = array( self::finding( 'Spring lamps' ), new WP_Error( 'zdz_http', '', array( 'status' => 500 ) ) );
		$this->assertTrue( ZKV_Indexer::process_document( $id )['success'] );
		$again = ZKV_Indexer::reindex( $id );
		$this->assertFalse( $again['success'] );
		$doc = $this->doc( $id );
		$this->assertSame( array( 'indexed', 'Spring lamps', $again['error'] ), array( $doc['status'], $doc['title'], $doc['processing_error'] ), 'it keeps its place, with a word about this reading' );
		$this->assertStringNotContainsString( 'Error:', $again['error'] );
		$this->assertSame( array( 'What Spring lamps says.' ), array_column( $this->found( $id ), 'synopsis' ) );
		// ... and a good one takes its place
		$this->answers = array( self::finding( 'Spring lamps two' ) );
		$this->assertTrue( ZKV_Indexer::reindex( $id )['success'] );
		$this->assertSame( array( array( 'What Spring lamps two says.', '1' ) ), array_map( static function ( $r ) { return array( $r['synopsis'], (string) $r['is_current'] ); }, $this->found( $id ) ) );
		$this->assertNull( $this->doc( $id )['processing_error'] );
	}

	/** More tags, facts, and names than their columns hold, and an answer that is shaped oddly. */
	public function test_an_answer_too_long_or_oddly_shaped_is_kept_all_the_same(): void {
		$id            = $this->document( 'Long list', self::WORDS );
		$tags          = array_map( static function ( $n ) { return 'a rather long tag about lamps number ' . $n; }, range( 1, 40 ) );
		$this->answers = array( self::finding( str_repeat( 'Very long title ', 40 ), array( 'tags' => $tags, 'key_facts' => array_merge( array( array( 'a' => 'list where a fact belongs' ) ), array_fill( 0, 40, str_repeat( 'fact ', 900 ) ) ), 'document_type' => array( 'report' ), 'key_entities' => array( 'people' => 'nobody', 'products' => array( 'lamp', array( 1 ) ) ) ) ) );
		$this->assertTrue( ZKV_Indexer::process_document( $id )['success'] );
		$row = $this->found( $id )[0];
		$this->assertLessThanOrEqual( 500, mb_strlen( $row['tags'] ) );
		$this->assertStringEndsWith( 'about lamps number 9', substr( $row['tags'], 0, (int) strpos( $row['tags'], ', a rather long tag about lamps number 10' ) ), 'cut between two of them' );
		$this->assertSame( array( 'lamp' ), json_decode( $row['key_entities'], true )['products'] );
		$this->assertIsArray( json_decode( $row['key_facts'], true ) );
		$this->assertSame( array( 'indexed', 'general' ), array( $this->doc( $id )['status'], $row['document_type'] ) );
		$this->assertLessThanOrEqual( 200, mb_strlen( $this->doc( $id )['title'] ), 'as long as a person may type one' );
	}

	public function test_a_finding_that_cannot_be_saved_leaves_the_old_one(): void {
		$id            = $this->document( 'Autumn list', self::WORDS );
		$this->answers = array( self::finding( 'Autumn lamps' ), self::finding( 'Autumn rugs' ) );
		ZKV_Indexer::process_document( $id );
		$this->means_fault( '/zkv_index_none/' );
		$break = static function ( $sql ) { return preg_replace( '/^INSERT INTO `(\w+zkv_index)`/', 'INSERT INTO `$1_none`', $sql ); };
		add_filter( 'query', $break );
		$got = ZKV_Indexer::reindex( $id );
		remove_filter( 'query', $break );
		$this->assertFalse( $got['success'] );
		$this->assertStringContainsString( 'could not be saved', $got['error'] );
		$this->assertSame( array( 'What Autumn lamps says.' ), array_column( $this->found( $id ), 'synopsis' ) );
		$this->assertSame( array( 'indexed', 'Autumn lamps' ), array( $this->doc( $id )['status'], $this->doc( $id )['title'] ) );
	}

	/** A title, a category, and notes that somebody saved while it was being read. */
	public function test_what_a_person_changed_meanwhile_is_theirs(): void {
		global $wpdb;
		$cat           = (int) $this->put( 'zkv_categories', array( 'slug' => 'my-own', 'label' => 'My own' ) );
		$id            = $this->document( 'Winter list', self::WORDS );
		$this->answers = array( function () use ( $wpdb, $id, $cat ) {
			$wpdb->update( $wpdb->prefix . 'zkv_documents', array( 'title' => 'As I call it', 'title_locked' => 1, 'category_id' => $cat, 'category_locked' => 1, 'user_context' => 'for the north shop' ), array( 'id' => $id ) );
			return self::finding( 'Winter lamps' );
		} );
		ZKV_Indexer::process_document( $id );
		$doc = $this->doc( $id );
		$this->assertSame( array( 'As I call it', (string) $cat, 'winter-list' ), array( $doc['title'], (string) $doc['category_id'], $doc['slug'] ) );
		$this->assertStringContainsString( 'for the north shop', $this->found( $id )[0]['search_text'] );
		$this->assertStringContainsString( 'As I call it', $this->found( $id )[0]['search_text'] );
	}

	/** Deleted while it was being read: nothing of it comes back. */
	public function test_of_a_document_deleted_meanwhile_nothing_is_kept(): void {
		global $wpdb;
		$id            = $this->document( 'Gone', self::WORDS );
		$this->answers = array( static function () use ( $wpdb, $id ) {
			$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $id ) );
			return self::finding( 'Gone' );
		} );
		$this->assertFalse( ZKV_Indexer::process_document( $id )['success'] );
		$this->assertSame( array( array(), 0 ), array( $this->found( $id ), (int) $this->value( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d", $id ) ) );
	}

	/** A file whose words nobody can take out, and an Ai that writes what such a file usually says. */
	/** A long one that is deleted between two of its parts, or during one: nothing more of it is asked, and nothing of it stays. */
	public function test_a_long_document_deleted_meanwhile_is_not_asked_about_again(): void {
		global $wpdb;
		$sent = str_repeat( 'The lamp of the north shop costs twenty and comes within a week. ', 3000 );
		foreach ( array( 1, 3 ) as $at ) {
			$id            = $this->document( 'Gone at ' . $at, $sent );
			$this->asked   = array();
			$this->answers = array_fill( 0, 9, self::finding( 'A part' ) );
			$this->answers[ $at - 1 ] = function () use ( $wpdb, $id ) {
				$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $id ) );
				delete_option( 'zkv_parts_' . $id );
				return self::finding( 'A part' );
			};
			$got = ZKV_Indexer::process_document( $id );
			$this->assertSame( array( false, $at ), array( $got['success'], count( $this->asked ) ) );
			$this->assertSame( array( false, array(), '0' ), array( get_option( 'zkv_parts_' . $id ), $this->found( $id ), (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d", $id ) ) ) );
		}
		// ... and one that nobody could read, deleted meanwhile, is not kept for the search either
		$id            = $this->document( 'Gone and refused', self::WORDS );
		$this->answers = array( function () use ( $wpdb, $id ) {
			$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $id ) );
			return new WP_Error( 'zdz_http', '', array( 'status' => 500 ) );
		} );
		$this->assertFalse( ZKV_Indexer::process_document( $id )['success'] );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d", $id ) ) );
	}

	/** Its words for the search are there at every moment: the old ones go when the new ones are in, and stay when these cannot be saved. */
	public function test_the_old_words_stay_until_the_new_ones_are_in(): void {
		global $wpdb;
		$has = function ( int $id ) use ( $wpdb ): array { return $wpdb->get_col( $wpdb->prepare( "SELECT chunk_text FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d ORDER BY chunk_index", $id ) ); };
		$id  = $this->document( 'Words', self::WORDS );
		$doc = $this->doc( $id );
		ZKV_Indexer::store_content_chunks( $id, '', $doc );
		file_put_contents( $doc['file_url'], str_repeat( 'A new list of rugs, with what each of them costs. ', 100 ) );
		$least = null;
		$watch = function ( $sql ) use ( &$least, $has, $id ) {
			static $in = false;
			if ( ! $in && preg_match( '/zkv_chunks/', $sql ) ) { $in = true; $n = count( $has( $id ) ); $least = null === $least ? $n : min( $least, $n ); $in = false; }
			return $sql;
		};
		add_filter( 'query', $watch );
		$this->assertGreaterThan( 2, ZKV_Indexer::store_content_chunks( $id, '', $doc ) );
		remove_filter( 'query', $watch );
		$this->assertSame( 1, $least, 'never without words' );
		$now = $has( $id );
		$this->assertStringNotContainsString( 'spring', implode( ' ', $now ) );
		// refused by the database half way: the ones it had stay
		file_put_contents( $doc['file_url'], str_repeat( 'A third list, of chairs, with what each of them costs. ', 100 ) );
		$this->means_fault( '/zkv_chunks_none/' );
		$k     = 0;
		$break = static function ( $sql ) use ( &$k ) { return 0 === strpos( $sql, 'INSERT INTO' ) && strpos( $sql, 'zkv_chunks' ) && 2 === ++$k ? preg_replace( '/zkv_chunks/', 'zkv_chunks_none', $sql, 1 ) : $sql; };
		add_filter( 'query', $break );
		ZKV_Indexer::store_content_chunks( $id, '', $doc );
		remove_filter( 'query', $break );
		$this->assertSame( $now, $has( $id ) );
	}

	/** Of a very long one the Ai reads some parts, spread over all of it. The document says so. */
	public function test_a_very_long_document_says_how_much_of_it_was_read(): void {
		$words = '';
		for ( $i = 0; strlen( $words ) < 1300000; $i++ ) { $words .= 'Paper ' . $i . ' of the lamp shop says what this lamp costs and when it comes, and who asked for it. '; }
		$id            = $this->document( 'A shelf of papers', $words );
		$this->answers = array_fill( 0, 30, self::finding( 'A part' ) );
		$this->assertTrue( ZKV_Indexer::process_document( $id )['success'] );
		$this->assertCount( 25, $this->asked );
		$doc = $this->doc( $id );
		$this->assertSame( 'indexed', $doc['status'] );
		$this->assertMatchesRegularExpression( '/\b25 of its 3\d parts/', (string) $doc['processing_error'] );
		$this->assertFalse( get_option( 'zkv_parts_' . $id ) );
	}

	/** Noise in a file that is called a text costs no reading and is not kept as words; the words beside noise are. */
	public function test_a_file_of_noise_is_no_text(): void {
		global $wpdb;
		mt_srand( 4 );
		$noise = '';
		for ( $i = 0; $i < 200000; $i++ ) { $noise .= chr( mt_rand( 0, 255 ) ); }
		$id            = $this->document( 'Noise', $noise );
		$this->answers = array_fill( 0, 9, self::finding( 'Something' ) );
		ZKV_Indexer::process_document( $id );
		$this->assertCount( 1, $this->asked, 'by its name alone' );
		$this->assertStringContainsString( 'Nothing in the file could be opened', (string) $this->doc( $id )['processing_error'] );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d", $id ) ) );
		$id            = $this->document( 'Half noise', str_repeat( self::WORDS, 5 ) . substr( $noise, 0, 3000 ) );
		$this->asked   = array();
		ZKV_Indexer::process_document( $id );
		$this->assertStringContainsString( 'The spring list of lamps', $this->asked[0][0] );
		$this->assertLessThan( 60, strlen( $this->asked[0][0] ) - strlen( mb_convert_encoding( preg_replace( '/[^\x20-\x7E\n]/', '', $this->asked[0][0] ), 'UTF-8' ) ) - 40, 'and none of the noise' );
	}

	/** The clock of the server is put back, or on: a reading that was cut off can be ordered, and one that goes on is not begun beside it. */
	public function test_a_clock_that_was_moved(): void {
		global $wpdb;
		$id = $this->document( 'Clock back', self::WORDS, array( 'status' => 'processing', 'updated_at' => self::minutes_ago( -58 ) ) );
		$this->assertFalse( ZKV_Indexer::in_hand( $id ), 'nobody reads in the future' );
		$this->assertSame( 1, ZKV_Indexer::sweep(), 'and the sweep sees it' );
		wp_clear_scheduled_hook( 'zkv_process_pending_doc', array( $id ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $id ) );
		// put on by an hour while a part is asked: the sweep takes the reading for one that was cut off
		$id            = $this->document( 'Clock on', str_repeat( 'The lamp of the north shop costs twenty and comes within a week. ', 1800 ) );
		$this->answers = array_fill( 0, 9, self::finding( 'A part' ) );
		$this->answers[0] = function () use ( $wpdb, $id ) {
			$wpdb->update( $wpdb->prefix . 'zkv_documents', array( 'updated_at' => self::minutes_ago( 60 ) ), array( 'id' => $id ) );
			$this->assertSame( 1, ZKV_Indexer::sweep() );
			$this->assertGreaterThan( time() + 100, wp_next_scheduled( 'zkv_process_pending_doc', array( $id ) ), 'not before a question that is out can be answered' );
			return self::finding( 'A part' );
		};
		$this->answers[1] = function () use ( $id ) {
			$before = count( $this->asked );
			ZKV_Indexer::job( $id );   // the one that the sweep ordered
			$this->assertCount( $before, $this->asked, 'the reading that goes on has it in hand' );
			return self::finding( 'A part' );
		};
		$this->assertTrue( ZKV_Indexer::process_document( $id )['success'] );
		$this->assertCount( 3, $this->asked );
		$this->assertSame( 'indexed', $this->doc( $id )['status'] );
	}

	public function test_what_could_not_be_read_is_not_described(): void {
		$made_up       = self::finding( 'Lamp warranty', array( 'synopsis' => 'A warranty of five years.', 'key_facts' => array( 'It lasts five years' ), 'key_entities' => array( 'people' => array( 'Alex Example' ) ), 'tags' => array( 'five years' ) ) );
		$id            = $this->document( 'Lamp-warranty', '{\rtf1 words}', array( 'mime_type' => 'application/rtf', 'user_context' => 'the signed one' ), 'rtf' );
		$this->answers = array( $made_up );
		ZKV_Indexer::process_document( $id );
		$row = $this->found( $id )[0];
		$this->assertSame( array( '[]', '{}', '' ), array( $row['key_facts'], $row['key_entities'], $row['tags'] ) );
		$this->assertStringContainsString( 'could be opened here', $row['synopsis'] );
		$this->assertStringNotContainsString( 'five years', $row['search_text'] . $row['summary_json'] );
		$this->assertStringContainsString( 'the signed one', $row['search_text'] );
		$this->assertSame( array( 'indexed', 'Lamp warranty', 0 ), array( $this->doc( $id )['status'], $this->doc( $id )['title'], (int) $this->value( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}zkv_chunks WHERE document_id = %d", $id ) ) );
		$this->assertStringContainsString( 'filed by its name', $this->doc( $id )['processing_error'] );
	}

	/** A photo is looked at; one of a kind nobody can open here is filed by its name, and says so. */
	public function test_a_photo_is_looked_at(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) { $this->markTestSkipped( 'no GD here' ); }
		$gd = imagecreatetruecolor( 40, 20 );
		ob_start();
		imagepng( $gd );
		$png           = (string) ob_get_clean();
		$id            = $this->document( 'IMG_1234', $png, array( 'mime_type' => 'image/png' ), 'png' );
		$this->answers = array( self::finding( 'A brass lamp' ), self::finding( 'A brass lamp', array( 'key_facts' => array( 'It is brass' ) ) ) );
		ZKV_Indexer::process_document( $id );
		$this->assertSame( 1, $this->asked[0][1], 'the picture went along' );
		$this->assertSame( array( 'A brass lamp', 'What A brass lamp says.', null ), array( $this->doc( $id )['title'], $this->found( $id )[0]['synopsis'], $this->doc( $id )['processing_error'] ) );
		$this->assertSame( '', ZKV_Indexer::quick_extract( $this->files[0], 'image/png' ), 'its name is not its words, at the first look either' );
		$odd = $this->document( 'IMG_1235', 'ftypheic, not a picture', array( 'mime_type' => 'image/heic' ), 'heic' );
		ZKV_Indexer::process_document( $odd );
		$this->assertSame( array( 0, '[]' ), array( $this->asked[1][1], $this->found( $odd )[0]['key_facts'] ) );
		$this->assertStringContainsString( 'filed by its name', $this->doc( $odd )['processing_error'] );
	}

	/** Its file is gone: no reason to forget what stood in it. */
	public function test_a_document_whose_file_is_gone_keeps_what_was_read(): void {
		$id            = $this->document( 'Old list', self::WORDS );
		$this->answers = array( self::finding( 'Old lamps' ) );
		ZKV_Indexer::process_document( $id );
		unlink( $this->files[0] );
		$got = ZKV_Indexer::reindex( $id );
		$this->assertStringContainsString( 'Nothing could be taken out of its file', $got['error'] );
		$this->assertSame( array( 1, 'indexed', 'What Old lamps says.' ), array( count( $this->asked ), $this->doc( $id )['status'], $this->found( $id )[0]['synopsis'] ) );
		$this->assertGreaterThan( 0, (int) $this->value( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}zkv_chunks WHERE document_id = %d", $id ), 'and its own words' );
	}

	private static function long_text(): string {
		return 'The first page: lamps. ' . str_repeat( 'A lamp and its shade in many colors. ', 2600 ) . 'The last page: rugs.';   // three parts
	}

	/** One request reads so many parts, the next one the others, and none is asked twice. */
	public function test_a_long_document_is_read_in_steps(): void {
		add_filter( 'zkv_step_seconds', '__return_zero' );   // one part a request
		$id            = $this->document( 'Catalog', self::long_text() );
		$this->answers = array( self::finding( 'Lamps' ), self::finding( 'Shades' ), self::finding( 'Rugs' ) );
		$got           = ZKV_Indexer::process_document( $id );
		$this->assertSame( array( true, '1 of its 3 parts are read' ), array( $got['success'], $got['goes_on'] ) );
		$this->assertSame( array( 'pending', array() ), array( $this->doc( $id )['status'], $this->found( $id ) ) );
		$this->assertNotFalse( wp_next_scheduled( 'zkv_process_pending_doc', array( $id ) ), 'the next step is ordered' );
		ZKV_Indexer::job( $id );
		ZKV_Indexer::job( $id );
		$this->assertCount( 3, $this->asked, 'each part once' );
		$this->assertStringContainsString( 'The last page: rugs', $this->asked[2][0] );
		$this->assertSame( array( 'A fact of Lamps', 'A fact of Shades', 'A fact of Rugs' ), json_decode( $this->found( $id )[0]['key_facts'], true ) );
		$this->assertSame( array( 'indexed', null ), array( $this->doc( $id )['status'], $this->doc( $id )['processing_error'] ) );
		$this->assertFalse( get_option( 'zkv_parts_' . $id ), 'what was kept between the steps is gone' );
		ZKV_Indexer::job( $id );
		$this->assertCount( 3, $this->asked, 'a job left over for a document that is read does nothing' );
	}

	/** A part that is refused is left out, that is said, and the next reading asks for that one alone. */
	public function test_a_part_that_is_missing_is_said_and_asked_for_again_alone(): void {
		$id            = $this->document( 'Catalog', self::long_text() );
		$no            = new WP_Error( 'zdz_http', '', array( 'status' => 500 ) );
		$this->answers = array( self::finding( 'Lamps' ), $no, self::finding( 'Rugs' ) );
		$this->assertTrue( ZKV_Indexer::process_document( $id )['success'] );
		$this->assertStringStartsWith( 'Only 2 of its 3 parts could be read. ', $this->doc( $id )['processing_error'] );
		$this->asked   = array();
		$this->answers = array( self::finding( 'Shades' ) );
		$this->assertTrue( ZKV_Indexer::reindex( $id )['success'] );
		$this->assertCount( 1, $this->asked );
		$this->assertStringContainsString( 'Part 2 of 3', $this->asked[0][0] );
		$this->assertSame( array( 'A fact of Lamps', 'A fact of Shades', 'A fact of Rugs' ), json_decode( $this->found( $id )[0]['key_facts'], true ) );
		$this->assertNull( $this->doc( $id )['processing_error'] );
	}

	/** The server cut a reading off: it is begun again within the hour, three times at most, and then says why it is not read. */
	public function test_a_reading_that_was_cut_off_is_begun_again(): void {
		global $wpdb;
		$old   = array( 'status' => 'processing', 'updated_at' => self::minutes_ago( 20 ) );
		$cut   = $this->document( 'Cut off', self::WORDS, $old );
		$new   = $this->document( 'Being read', self::WORDS, array( 'status' => 'processing' ) );
		$lost  = $this->document( 'Nobody came', self::WORDS, array( 'updated_at' => self::minutes_ago( 70 ) ) );
		$wait  = $this->document( 'Ordered', self::WORDS, array( 'updated_at' => self::minutes_ago( 70 ) ) );
		wp_schedule_single_event( time() + 500, 'zkv_process_pending_doc', array( $wait ) );
		$this->assertSame( 2, ZKV_Indexer::sweep() );
		$ordered = array_map( static function ( $id ) { return false !== wp_next_scheduled( 'zkv_process_pending_doc', array( $id ) ); }, array( $cut, $new, $lost ) );
		$this->assertSame( array( true, false, true ), $ordered );
		$this->assertSame( array( 'pending', '1', 'processing', '0' ), array( $this->doc( $cut )['status'], (string) $this->doc( $cut )['retry_count'], $this->doc( $new )['status'], (string) $this->doc( $new )['retry_count'] ) );
		foreach ( array( 2, 3 ) as $n ) {
			wp_unschedule_event( (int) wp_next_scheduled( 'zkv_process_pending_doc', array( $cut ) ), 'zkv_process_pending_doc', array( $cut ) );
			$wpdb->update( $wpdb->prefix . 'zkv_documents', $old, array( 'id' => $cut ) );
			ZKV_Indexer::sweep();
			$this->assertSame( array( 'pending', (string) $n ), array( $this->doc( $cut )['status'], (string) $this->doc( $cut )['retry_count'] ) );
		}
		$wpdb->update( $wpdb->prefix . 'zkv_documents', $old, array( 'id' => $cut ) );
		ZKV_Indexer::sweep();
		$this->assertSame( 'failed', $this->doc( $cut )['status'] );
		$this->assertStringContainsString( 'cut off 4 times', $this->doc( $cut )['processing_error'] );
	}

	/** Two at once: the second does not ask the same questions beside the first. */
	public function test_one_reading_at_a_time(): void {
		$id = $this->document( 'Being read', self::WORDS, array( 'status' => 'processing' ) );
		$this->assertTrue( ZKV_Indexer::in_hand( $id ) );
		$this->assertStringContainsString( 'being read right now', ZKV_Indexer::reindex( $id )['error'] );
		ZKV_Indexer::job( $id );
		$this->assertSame( array(), $this->asked );
	}

	/** Whoever filed one that was not read may have it read again; nobody else but an administrator; and not a Private one. */
	public function test_who_may_have_it_read_again(): void {
		$sam  = $this->person( 'Sam Example' );
		$ida  = $this->person( 'Riley Example' );
		$id   = $this->document( 'Not read', self::WORDS, array( 'uploaded_by' => $sam, 'status' => 'failed' ) );
		$may  = new ReflectionMethod( 'ZKV_Dashboard', 'may_retry' );
		$may->setAccessible( true );
		$app  = ( new ReflectionClass( 'ZKV_Dashboard' ) )->newInstanceWithoutConstructor();
		$asks = function ( int $uid, int $doc ) use ( $may, $app ) { wp_set_current_user( $uid ); return $may->invoke( $app, $doc ); };
		$this->assertSame( array( true, false ), array( $asks( $sam, $id ), $asks( $ida, $id ) ) );
		$this->assertFalse( $asks( $sam, $this->document( 'Read', self::WORDS, array( 'uploaded_by' => $sam, 'status' => 'indexed' ) ) ) );
		$this->assertFalse( $asks( $sam, $this->document( 'Private', self::WORDS, array( 'uploaded_by' => $sam, 'status' => 'failed', 'is_private' => 1 ) ) ) );
	}

	/** A private transcript that could not be read stands in the list of whoever filed it, and in nobody else's. */
	public function test_a_private_transcript_that_was_not_read_is_its_filers(): void {
		$sam = $this->person( 'Sam Example' );
		$id  = $this->document( 'Our talk', "Sam: Good morning to you.\nRiley: Good morning.\n", array( 'uploaded_by' => $sam, 'visibility' => 'transcript_private', 'transcript_status' => 'detected' ) );
		ZKV_Indexer::process_document( $id );   // the gateway has no answer
		$sees = function ( int $uid ) use ( $id ) {
			ZKV_ACL::reset_cache();
			return (int) $this->value( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}zkv_documents d WHERE d.id = %d" . ZKV_ACL::sql_where_view( $uid ), $id );
		};
		$this->assertSame( 'failed', $this->doc( $id )['status'] );
		$this->assertSame( array( 1, 0 ), array( $sees( $sam ), $sees( $this->person( 'Riley Example', 'zdz_admin' ) ) ) );
	}

	/** One that came Private and whose upload died before it was encrypted: the hourly job finishes it. */
	public function test_a_private_document_whose_upload_died_is_finished(): void {
		if ( ! defined( 'ZKV_PRIVATE_KEK' ) ) { define( 'ZKV_PRIVATE_KEK', str_repeat( '3c', 32 ) ); }   // a test key, never a real one
		if ( ! ZKV_Private::available() ) { $this->markTestSkipped( 'no libsodium here' ); }
		$id = $this->document( 'Salaries', self::WORDS, array( 'is_private' => 1, 'updated_at' => self::minutes_ago( 30 ) ) );
		$this->assertSame( 1, ZKV_Private::sweep()['finished'] );
		$doc           = $this->doc( $id );
		$this->files[] = $doc['file_url'];
		$this->assertSame( array( 'indexed', true, false ), array( $doc['status'], ZKV_Private::is_encrypted_file( $doc['file_url'] ), is_file( $this->files[0] ) ) );
		$this->assertSame( array(), $this->asked );
	}

	/** What the chat gets: a price list with its rows and prices, a document's number and never its address, and a list that was read again at once. */
	public function test_the_chat_gets_prices_in_their_rows_and_no_address(): void {
		if ( ZDZ_DB_Watch::is_sqlite() ) { $this->means_fault( '/AGAINST\(/' ); }
		$list          = "Prices\nShed door: 140\nSide gate 360\nTable Top 330\nTennis Court 310\nSingle 620 680 1040\n";
		$id            = $this->document( 'Price list for Alex Example', str_repeat( $list, 3 ), array( 'is_pricing_authority' => 1, 'slug' => 'price-list-for-alex-example' ) );
		$this->answers = array( self::finding( 'Prices' ), self::finding( 'Prices' ) );
		ZKV_Indexer::process_document( $id );
		ZKV_Bridge::invalidate_cache();
		$this->assertStringContainsString( " door: | 140 |\nSide gate | 360 |\nTable Top 330 |\nTennis Court 310 |\nSingle 620 | 680 | 1040", $this->asked[0][0], 'the Ai that files it gets them so too' );
		$says = ZKV_ZANA_Bridge::get_context( 'What is the price of a shed door?', 8, 1 );
		$this->assertStringContainsString( "Shed door: | 140 |\nSide gate | 360 |\nTable Top 330 |\nTennis Court 310 |\nSingle 620 | 680 | 1040", $says );
		$this->assertStringContainsString( '[VAULT-' . $id . ']', $says );
		$this->assertStringNotContainsString( '/vault/', $says . ZKV_Bridge::get_pricing_context()['block'] . ZKV_ZANA_Bridge::get_inventory( 1 ) );
		file_put_contents( $this->files[0], str_repeat( str_replace( '140', '215', $list ), 3 ) );
		ZKV_Indexer::reindex( $id );   // in the same second, too
		$says = ZKV_ZANA_Bridge::get_context( 'What is the price of a shed door?', 8, 1 );
		$this->assertStringContainsString( 'Shed door: | 215', $says );
		$this->assertStringNotContainsString( '140', $says );
	}
}
