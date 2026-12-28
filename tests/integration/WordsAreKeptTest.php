<?php
/**
 * What a person types is there again as it was typed. WordPress takes one layer of backslashes off whatever it stores with
 * an account or a post, and JSON is full of them: a line break came back as the letter n, and one quote mark lost the rest.
 * And what a service said when it refused stands on an administrator's own check, never on a person's card.
 *
 * @package Zorderz\Tests
 */

final class WordsAreKeptTest extends ZDZ_Database_Case {

	private const TYPED = "Round 36\" doors up.\nSay \"please\", never 'asap'.\nC:\\Prices\\new, the café's, 木";

	private static function ask( string $path, array $body ): WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/zorderz/v1/' . $path );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
		return rest_do_request( $req );
	}

	public function test_a_persons_own_words_to_the_ai(): void {
		$uid  = $this->person( 'pat' );
		$body = array();
		foreach ( ZDZ_Core_Settings::get_field_preferences_schema() as $key => $f ) {
			$body[ $key ] = 'string' === $f['type'] ? self::TYPED : array( self::TYPED, 'NC = "no charge"' );
		}
		wp_set_current_user( $uid );
		$res = self::ask( 'user-profile/field-preferences', $body );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( $body, array_intersect_key( ZDZ_Core_Settings::get_field_preferences( $uid ), $body ) );
		$this->assertStringContainsString( "Say \"please\", never 'asap'.", ZDZ_Core_Settings::get_field_preferences_prompt_block( $uid ) );
	}

	public function test_a_report_of_a_fault_keeps_what_the_browser_noted(): void {
		$uid = $this->person( 'pat' );
		wp_set_current_user( $uid );
		$noted = array( 'currentView' => 'app', 'currentApp' => 'zdz-jobs', 'recentErrors' => array( array( 'message' => "Unexpected token '<', \"<!DOCTYPE \"... is not valid JSON", 'at' => "a.js:1\nb.js:2" ) ) );
		$res   = self::ask( 'report-bug', array( 'description' => self::TYPED, 'category' => 'bug', 'debug_data' => $noted ) );
		$this->assertLessThan( 300, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$post = get_posts( array( 'post_type' => 'zdz_bug_report', 'author' => $uid, 'numberposts' => 1 ) )[0];
		$this->assertSame( $noted, json_decode( (string) get_post_meta( $post->ID, '_zdz_bug_debug_data', true ), true ) );
		$this->assertSame( self::TYPED, $post->post_content );
	}

	/** "<36" is a size, not a tag, on every road that takes the tags out once more; and "&" is no "&amp;". */
	public function test_a_size_and_a_name_with_an_ampersand(): void {
		$uid   = $this->person( 'pat' );
		$typed = 'gap <3 in at the left door, needs <36 in and >20 in, "Sample & Sons"';
		$kept  = 'gap < 3 in at the left door, needs < 36 in and >20 in, "Sample & Sons"';
		wp_set_current_user( $uid );
		self::ask( 'report-bug', array( 'description' => $typed, 'category' => 'bug', 'debug_data' => array() ) );
		$post = ( new ZDZ_Bug_Tracker() )->rest_list_bugs( new WP_REST_Request() )->get_data()['data']['items'][0];
		$this->assertSame( $kept, $post['description'] );
		$this->assertStringContainsString( 'at the left door', $post['title'] );
		$this->assertSame( $kept, ZANA_Chat::as_kept( sanitize_textarea_field( $typed ) ) );
		$this->assertSame( $kept, ZHR_Time::clean_note( $typed ) );
		$this->assertSame( $kept, sanitize_textarea_field( $kept ), 'saved a second time' );
		$this->assertSame( 'a bold word', sanitize_text_field( 'a <b>bold</b> word' ) );

		$_POST = wp_slash( array( 'text' => "Customer: Sample & Sons\n1 rail $45 each", 'nonce' => wp_create_nonce( ZEST_NONCE ) ) );
		$read  = null;
		add_filter( 'zest_parse_input', static function ( $t ) use ( &$read ) { $read = $read ?? $t; return ''; } );
		$_REQUEST = $_POST;
		update_user_meta( $uid, 'zdz_allowed_apps', array( 'estimate-creator' ) );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', static function () { return static function () { throw new RuntimeException( 'done' ); }; } );
		ob_start();
		try { ZEST_Dashboard::ajax_parse(); } catch ( RuntimeException $e ) { unset( $e ); }
		ob_end_clean();
		$_POST = $_REQUEST = array();
		$this->assertSame( "Customer: Sample & Sons\n1 rail $45 each", $read );
	}

	public function test_what_the_crm_said_is_for_the_administrators_check(): void {
		add_filter( 'zdh_nutshell_email', static function () { return 'pat@example.com'; } );
		add_filter( 'zdh_nutshell_key', static function () { return 'test-only'; } );
		$answer = null;
		add_filter( 'pre_http_request', static function () use ( &$answer ) { return $answer; } );
		$say = static function ( $a ) use ( &$answer ) {
			$answer = $a;
			$e      = ZDH_Nutshell::get( 'contacts' );
			return array( $e->get_error_code(), $e->get_error_message(), ZDH_Nutshell::why( $e ) );
		};
		$log = (string) tempnam( sys_get_temp_dir(), 'zdh' );
		$was = ini_set( 'error_log', $log );
		$no  = $say( array( 'headers' => array(), 'cookies' => array(), 'body' => '{"message":"filter[owners] of Alex Example is not known"}', 'response' => array( 'code' => 400, 'message' => '' ) ) );
		$off = $say( new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after 20001 milliseconds' ) );
		ini_set( 'error_log', (string) $was );
		$said = (string) file_get_contents( $log );
		unlink( $log );

		$this->assertSame( array( 'nutshell_http_400', 'The CRM could not answer that (400). Please try again in a minute. If it says so again, tell an administrator.' ), array_slice( $no, 0, 2 ) );
		$this->assertStringContainsString( 'Alex Example is not known', $no[2] );
		$this->assertSame( array( 'nutshell_network', 'The CRM did not answer. Please try again in a minute.' ), array_slice( $off, 0, 2 ) );
		$this->assertStringContainsString( 'cURL error 28', $off[2] );
		$this->assertStringNotContainsString( 'Alex', $said );
		$this->assertStringContainsString( 'HTTP 400', $said );
	}

	/** Whatever else is stored as JSON with an account or a post goes through wp_slash(), or holds nothing that has a backslash. */
	public function test_every_other_place(): void {
		$plain = array( 'zhr_meal_waiver' );   // dates only
		$bad   = array();
		foreach ( array( get_template_directory(), ZDZ_APPS_DIR ) as $root ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( 'php' !== $f->getExtension() || preg_match( '#/(?:vendor|bundled|tests)/#', (string) $f ) ) {
					continue;
				}
				preg_match_all( '/(?:update|add)_(?:user|post|comment|term)_meta\((?:(?!wp_slash)[^;])*json_encode\([^;]*;/', (string) file_get_contents( (string) $f ), $m );
				foreach ( $m[0] as $at ) {
					if ( ! preg_match( '/' . implode( '|', $plain ) . '/', $at ) ) {
						$bad[] = basename( (string) $f ) . ': ' . $at;
					}
				}
			}
		}
		$this->assertSame( array(), $bad );
	}
}
