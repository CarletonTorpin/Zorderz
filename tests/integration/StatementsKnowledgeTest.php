<?php
/**
 * Knowledge's search: a document is found by part of a word, a short word, a name with an apostrophe, its file's name, and,
 * when nothing else has it, by its own text; also one the Ai has not read. Only inside what the person may see.
 *
 * @package Zorderz\Tests
 */

final class StatementsKnowledgeTest extends ZDZ_Database_Case {

	private function add( string $title, array $more = array(), string $summary = '', string $text = '' ): int {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'zkv_documents', $more + array( 'uploaded_by' => 1, 'slug' => sanitize_title( $title ), 'title' => $title, 'original_name' => 'scan.pdf', 'mime_type' => 'text/plain', 'file_size' => 1, 'file_url' => '/x', 'status' => 'indexed', 'created_at' => '2026-11-0' . ( 1 + (int) $wpdb->insert_id % 8 ) . ' 09:00:00' ) );
		$id = (int) $wpdb->insert_id;
		if ( '' !== $summary ) {
			$wpdb->insert( $wpdb->prefix . 'zkv_index', array( 'document_id' => $id, 'is_current' => 1, 'summary_json' => '{}', 'synopsis' => $summary, 'key_entities' => '{}', 'key_facts' => '[]', 'search_text' => $title . ' ' . $summary ) );
		}
		if ( '' !== $text ) {
			$wpdb->insert( $wpdb->prefix . 'zkv_chunks', array( 'document_id' => $id, 'chunk_text' => $text, 'search_text' => $title . ' ' . $text ) );
		}
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private static function found( string $words, string $and = '' ): array {
		return array_map( 'intval', array_column( ZKV_Dashboard::find( $words, $and ), 'id' ) );
	}

	public function test_what_a_few_typed_words_find(): void {
		if ( ZDZ_DB_Watch::is_sqlite() ) {
			$this->means_fault( '/AGAINST\(/' );   // SQLite has no word index: the other ways of finding stand alone there
		}
		$guide  = $this->add( 'Cleaning guide', array(), 'Use warm water, never bleach.', 'Ask Blake O\'Brien about the 5% soap. The quiet pump runs at 48 dB.' );
		$unread = $this->add( 'Warranty terms', array( 'status' => 'failed', 'original_name' => 'terms-2026.txt', 'user_context' => 'for the north yard' ) );
		$hidden = $this->add( 'Warranty for the office', array( 'visibility' => 'admin_only' ) );

		$this->assertSame( array( $guide ), self::found( 'bleach' ) );
		$this->assertSame( array( $guide ), self::found( 'clean' ), 'part of a word' );
		$this->assertSame( array( $guide ), self::found( 'quiet pump' ), 'its own text' );
		$this->assertSame( array( $guide ), self::found( "O'Brien" ) );
		$this->assertSame( array( $guide ), self::found( '5%' ), 'a percent sign is a percent sign' );
		$this->assertSame( array(), self::found( '9%' ) );
		$this->assertSame( array( $unread ), self::found( 'terms-2026' ), 'one the Ai has not read' );
		$this->assertSame( array( $unread ), self::found( 'north yard' ) );
		$this->assertEqualsCanonicalizing( array( $unread, $hidden ), self::found( 'warranty' ) );
		$this->assertSame( array( $unread ), self::found( 'warranty', " AND d.visibility = 'all_employees'" ), 'only what the person may see' );
		$this->assertSame( array(), self::found( 'quiet pump', " AND d.visibility = 'admin_only'" ), '... in the text too' );
	}

	/** On a site with no Ai, or on a day it does not answer, a document's own words are still looked through; never a Private one's. */
	public function test_a_document_no_ai_read_is_found_by_its_own_text(): void {
		if ( ZDZ_DB_Watch::is_sqlite() ) {
			$this->means_fault( '/AGAINST\(/' );
		}
		$this->assertFalse( ZKV_Dashboard::ai_ready() );
		$file = trailingslashit( wp_upload_dir()['basedir'] ) . 'zkv-test-' . wp_generate_password( 8, false ) . '.txt';
		file_put_contents( $file, str_repeat( "The bronze kettle stands on shelf 7 in the Stra\u{DF}e store room. Ask Jordan O'Example first.\n", 4 ) );
		$open = $this->add( 'Store room sheet', array( 'status' => 'pending', 'file_url' => $file ) );
		$done = ZKV_Indexer::process_document( $open );
		$this->assertSame( array( false, 'The Ai is not set up yet.' ), array( $done['success'], substr( $done['error'], 0, 25 ) ) );
		foreach ( array( 'bronze kettle', "Stra\u{DF}e", "O'Example" ) as $words ) {
			$this->assertSame( array( $open ), self::found( $words ), $words );
		}
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'zkv_documents', array( 'is_private' => 1, 'file_url' => '' ), array( 'id' => $open ) );
		ZKV_Indexer::process_document( $open );
		$this->assertSame( array(), self::found( 'bronze kettle' ), 'made Private: its text is gone' );
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}

	/** Ask one of the app's requests as this person: [ success, data ]. */
	private function ask( int $uid, string $action, array $post = array() ): array {
		wp_set_current_user( $uid );
		$_POST    = wp_slash( $post ) + array( 'nonce' => wp_create_nonce( ZKV_NONCE ) );
		$_REQUEST = $_POST;
		$said     = null;
		$end      = static function () use ( &$said ) {
			return static function () use ( &$said ) {
				$said = $said ?? json_decode( (string) ob_get_contents(), true );   // a request that catches everything answers again: the first counts
				throw new WPDieException( 'sent' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $end, 99 );
		$level = ob_get_level();
		ob_start();
		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			while ( ob_get_level() > $level ) { ob_end_clean(); }
			remove_filter( 'wp_die_ajax_handler', $end, 99 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_POST    = array();
			$_REQUEST = array();
		}
		return array( (bool) $said['success'], $said['data'] ?? null );
	}

	/** The same content is there in a document that a person may not open: they hear that, and not what it is called. */
	public function test_a_title_is_told_only_to_whom_may_open_the_document(): void {
		global $wpdb;
		$casey = $this->person( 'Casey Example', 'zdz_sales' );
		$boss  = $this->person( 'Robin Example', 'administrator' );
		update_user_meta( $casey, 'zdz_allowed_apps', array( 'knowledge-vault' ) );
		update_user_meta( $casey, 'zdz_data_permissions', array( 'upload_to_knowledge_vault' => 'allow' ) );
		ZDZ_Data_Permissions::flush_cache();
		$text = 'What everybody earns, and from when. ' . wp_generate_password( 8, false );
		$was  = array();
		foreach ( array( 'admin_only', 'all_employees' ) as $for ) {
			$words = $text . $for;
			$wpdb->insert( $wpdb->prefix . 'zkv_documents', array( 'uploaded_by' => $boss, 'title' => 'Wages ' . $for, 'original_name' => 'wages.txt', 'mime_type' => 'text/plain', 'file_hash' => hash( 'sha256', $words ), 'status' => 'indexed', 'visibility' => $for ) );
			$id = (int) $wpdb->insert_id;
			$this->assertSame( array( 'admin_only' === $for ? '' : 'Wages ' . $for, 'Wages ' . $for ), array( ZKV_ACL::title_for( $casey, $id ), ZKV_ACL::title_for( $boss, $id ) ) );
			$post = array( 'zkv_upload_from_chat' => array( 'file_data' => base64_encode( $words ), 'filename' => 'mine.txt' ), 'zkv_paste_text' => array( 'title' => 'Mine', 'text' => $words ) );
			foreach ( $post as $action => $data ) {
				list( $ok, $said ) = $this->ask( $casey, $action, $data );
				$this->assertFalse( $ok );
				$this->assertSame( 'all_employees' === $for, false !== strpos( $said, 'Wages' ), $action . ': ' . $said );
			}
			$was[] = $id;
		}
		foreach ( $was as $id ) { $wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $id ) ); }
	}

	/** "Knowledge Vault Uploads" is asked on every road a document comes by, and the button stands only for whom it opens. */
	public function test_who_may_not_upload_adds_nothing_on_any_road(): void {
		global $wpdb;
		$no  = $this->person( 'Jordan Example', 'zdz_sales' );
		$yes = $this->person( 'Casey Example', 'zdz_sales' );
		foreach ( array( $no, $yes ) as $uid ) { update_user_meta( $uid, 'zdz_allowed_apps', array( 'knowledge-vault' ) ); }
		update_user_meta( $yes, 'zdz_data_permissions', array( 'upload_to_knowledge_vault' => 'allow' ) );
		ZDZ_Data_Permissions::flush_cache();
		$n     = function () use ( $wpdb ): int { return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents" ); };
		$was   = $n();
		$words = 'Your account may not add documents to Knowledge. An administrator can change that.';
		$file  = array( 'file_data' => base64_encode( 'Lamps are packed within one day. ' . wp_generate_password( 8, false ) ), 'filename' => 'packing.txt' );
		$paste = array( 'title' => 'Packing', 'text' => 'Lamps are packed within one day, and rugs within two. ' . wp_generate_password( 8, false ) );
		foreach ( array( 'zkv_upload_from_chat' => $file, 'zkv_paste_text' => $paste, 'zkv_upload_document' => array(), 'zkv_preanalyze' => array() ) as $action => $post ) {
			$this->assertSame( array( false, $words ), $this->ask( $no, $action, $post ), $action );
		}
		$this->assertSame( $was, $n(), 'nothing was kept' );
		$this->assertTrue( $this->ask( $yes, 'zkv_upload_from_chat', $file )[0], 'what an administrator allows stays allowed' );
		$this->assertTrue( $this->ask( $yes, 'zkv_paste_text', $paste )[0] );
		$this->assertSame( $was + 2, $n() );

		$app = apply_filters( 'zdz_register_apps', array() )['knowledge-vault'];
		$see = static function ( int $uid ) use ( $app ): array {
			wp_set_current_user( $uid );
			wp_scripts()->add_data( 'zkv-widget-js', 'data', '' );   // what an earlier page of this process left
			$html = (string) $app->render_dashboard_widget( $uid );
			$data = (string) wp_scripts()->get_data( 'zkv-widget-js', 'data' );
			return array( strpos( $html, 'id="zkv-upload-btn"' ) !== false, strpos( $data, '"mayUpload":"1"' ) !== false );
		};
		$this->assertSame( array( array( false, false ), array( true, true ) ), array( $see( $no ), $see( $yes ) ) );
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT file_url FROM {$wpdb->prefix}zkv_documents WHERE uploaded_by = %d", $yes ) ) as $f ) { if ( is_file( $f ) ) { unlink( $f ); } }
		wp_set_current_user( 0 );
	}
}
