<?php
/**
 * Chats that people share with the administrators (ZANA_Chat_Sharing), on a real site: only what a person shared, only while
 * they share it, only an administrator, never an account in Privacy View or the shared device, and every reading written down.
 *
 * @package Zorderz\Tests
 */

final class StatementsChatSharingTest extends ZDZ_Database_Case {

	private $alex   = 0;
	private $admin  = 0;
	private $plain  = 0;
	private $shared = 0;

	public function set_up() {
		parent::set_up();
		update_option( ZANA_Chat_Sharing::OPTION, '1' );
		$this->alex  = $this->person( 'Alex Example' );
		$this->admin = $this->person( 'Jordan Sample', 'administrator' );
		$this->plain = $this->chat( $this->alex, 'Paint', array( 'Which paint do we use?', 'White.' ) );
		$this->shared = $this->chat( $this->alex, 'Fence sizes', array( 'How tall?', '**Six** feet.' ) );
	}

	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function chat( int $uid, string $title, array $said ): int {
		$id = $this->put( 'zana_sessions', array( 'user_id' => $uid, 'title' => $title, 'created_at' => '2026-03-01 10:00:00', 'updated_at' => '2026-03-01 10:00:00' ) );
		foreach ( $said as $i => $body ) {
			$this->put( 'zana_messages', array( 'session_id' => $id, 'user_id' => $uid, 'role' => $i % 2 ? 'assistant' : 'user', 'body' => $body, 'created_at' => '2026-03-01 10:0' . $i . ':00' ) );
		}
		return $id;
	}

	/** A request as this person: [ status, data ]. */
	private function as( int $uid, string $method, string $path, array $p = array() ): array {
		wp_set_current_user( $uid );
		$r = new WP_REST_Request( $method, '/' . ZDZ_REST_NS . '/analytics/' . $path );
		'GET' === $method ? $r->set_query_params( $p ) : $r->set_body_params( $p );
		$a = rest_do_request( $r );
		return array( (int) $a->get_status(), $a->get_data() );
	}

	private function lines( string $type ): int {
		return (int) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zdz_audit_log' ) . ' WHERE action_type = %s', $type );
	}

	private function reads(): int {
		return (int) $this->value( 'SELECT COUNT(*) FROM ' . ZANA_DB::reads_table() );
	}

	private function may_read( int $chat, int $reader = 0 ): bool {
		return 200 === $this->as( $reader ? $reader : $this->admin, 'GET', 'shared/chat/' . $chat )[0];
	}

	public function test_nothing_is_shared_until_the_person_does_it(): void {
		$this->assertSame( array( 'people' => array() ), $this->as( $this->admin, 'GET', 'shared' )[1] );
		$this->assertSame( 404, $this->as( $this->admin, 'GET', 'shared/' . $this->alex )[0] );
		$this->assertFalse( $this->may_read( $this->plain ) );
		$this->assertSame( array( 0, 1 ), array( $this->reads(), $this->lines( 'chat_shared_refused' ) ), 'refused, and once a minute in the log' );
	}

	public function test_one_chat_is_that_chat_and_no_other(): void {
		$this->assertSame( array( 200, array( 'shared' => true ) ), $this->as( $this->alex, 'POST', "session/{$this->shared}/share", array( 'shared' => '1' ) ) );
		$people = $this->as( $this->admin, 'GET', 'shared' )[1]['people'];
		$this->assertSame( array( array( $this->alex, 'Alex Example', 1 ) ), array_map( static function ( $p ) { return array( $p['id'], $p['name'], $p['chats'] ); }, $people ) );
		$list = $this->as( $this->admin, 'GET', 'shared/' . $this->alex )[1];
		$this->assertSame( array( 'Fence sizes' ), array_column( $list['chats'], 'title' ) );
		$this->assertStringNotContainsString( 'Six', (string) wp_json_encode( $list ), 'the list has names, not what was said' );
		$this->assertSame( array(), $this->as( $this->admin, 'GET', 'shared/' . $this->alex, array( 'search' => 'paint' ) )[1]['chats'], 'nor does a search find the other' );
		list( $status, $one ) = $this->as( $this->admin, 'GET', 'shared/chat/' . $this->shared );
		$this->assertSame( array( 200, 'Alex Example', array( 'How tall?', '**Six** feet.' ) ), array( $status, $one['name'], array_column( $one['messages'], 'body' ) ) );
		$this->assertFalse( $this->may_read( $this->plain ) );

		$row = $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . self::t( 'zdz_audit_log' ) . " WHERE action_type = 'chat_shared_read'", ARRAY_A );
		$this->assertSame( $this->admin, (int) $row['user_id'] );
		$this->assertStringContainsString( 'Alex Example', (string) wp_json_encode( $row ) );
		foreach ( array( 'Fence', 'Six', 'tall' ) as $said ) {
			$this->assertStringNotContainsString( $said, (string) wp_json_encode( $row ), 'the log says which chat, never what is in it' );
		}
		$mine = $this->as( $this->alex, 'GET', 'sharing' )[1];
		$this->assertSame( array( false, 1, 'Jordan Sample', 'Fence sizes' ), array( $mine['all'], $mine['one'], $mine['opened'][0]['who'], $mine['opened'][0]['title'] ) );
		$band = $this->as( $this->alex, 'GET', 'session/' . $this->shared )[1]['sharing'];
		$this->assertSame( array( true, false, 'Jordan Sample' ), array( $band['shared'], $band['all'], $band['opened'][0]['who'] ) );
		$this->assertArrayNotHasKey( 'sharing', $this->as( $this->alex, 'GET', 'session/' . $this->plain )[1] );

		$this->assertSame( array( 'shared' => false ), $this->as( $this->alex, 'POST', "session/{$this->shared}/share", array( 'shared' => '0' ) )[1] );
		$this->assertFalse( $this->may_read( $this->shared ), 'taken back at once' );
		$this->assertCount( 1, $this->as( $this->alex, 'GET', 'sharing' )[1]['opened'], 'who read it is still said' );
	}

	public function test_all_chats_are_the_earlier_ones_and_the_ones_to_come_until_it_is_stopped(): void {
		$this->as( $this->alex, 'POST', "session/{$this->shared}/share", array( 'shared' => '1' ) );
		$this->assertTrue( $this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) )[1]['all'] );
		$later = $this->chat( $this->alex, 'Later', array( 'Hello' ) );
		$this->assertTrue( $this->may_read( $this->plain ) );
		$this->assertTrue( $this->may_read( $later ) );
		$this->assertSame( array( 2, 2 ), array( $this->reads(), $this->lines( 'chat_shared_read' ) ), 'a line for each reading' );
		$this->assertSame( 3, $this->as( $this->admin, 'GET', 'shared' )[1]['people'][0]['chats'] );
		$this->assertFalse( $this->as( $this->alex, 'POST', 'sharing', array( 'all' => '0' ) )[1]['all'] );
		foreach ( array( $this->plain, $later, $this->shared ) as $id ) {
			$this->assertFalse( $this->may_read( $id ), 'everything is taken back, the one shared alone as well' );
		}
		$this->assertSame( array( 'people' => array() ), $this->as( $this->admin, 'GET', 'shared' )[1] );
		$this->assertSame( array( 2, 1 ), array( $this->lines( 'chat_share_on' ), $this->lines( 'chat_share_off' ) ) );
	}

	public function test_only_an_administrator_reads_and_only_the_owner_shares(): void {
		$casey = $this->person( 'Casey Example' );
		foreach ( array( $casey, $this->admin ) as $other ) {
			$this->assertSame( 404, $this->as( $other, 'POST', "session/{$this->shared}/share", array( 'shared' => '1' ) )[0], 'nobody shares another person\'s chat' );
		}
		$this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) );
		foreach ( array( 'shared', 'shared/' . $this->alex, 'shared/chat/' . $this->shared ) as $path ) {
			$this->assertSame( 403, $this->as( $casey, 'GET', $path )[0], $path );
		}
		$this->assertFalse( $this->may_read( $this->shared, $this->alex ) );
		$this->as( $this->admin, 'POST', 'sharing', array( 'all' => '1' ) );
		$hers = $this->chat( $this->admin, 'Own', array( 'x' ) );
		$this->assertFalse( $this->may_read( $hers ), 'one\'s own chats are read in the chat' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->as( 0, 'GET', 'shared' )[0] );
	}

	public function test_an_administrator_can_do_nothing_with_it_but_read(): void {
		$this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) );
		wp_set_current_user( $this->admin );
		$this->assertFalse( ZANA_Chat::owns_session( $this->admin, $this->shared ) );
		$this->assertSame( array(), $this->as( $this->admin, 'GET', 'session/' . $this->shared )[1]['messages'] );
		$this->assertNotSame( 200, $this->as( $this->admin, 'POST', "session/{$this->shared}/title", array( 'title' => 'Mine' ) )[0] );
		$this->assertSame( array(), $this->as( $this->admin, 'POST', 'sessions/delete', array( 'ids' => array( $this->shared ) ) )[1]['deleted'] );
		foreach ( array( 'POST', 'PUT', 'DELETE' ) as $m ) {
			$this->assertSame( 404, $this->as( $this->admin, $m, 'shared/chat/' . $this->shared )[0], 'there is no such request' );
		}
		$this->assertSame( 'Fence sizes', $this->value( 'SELECT title FROM ' . ZANA_DB::sessions_table() . ' WHERE id = %d', $this->shared ) );
	}

	public function test_never_an_account_in_privacy_view_on_either_side(): void {
		$this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) );
		$this->assertTrue( $this->may_read( $this->shared ) );
		$key = $this->privacy( $this->alex );
		$this->assertFalse( $this->may_read( $this->shared ), 'the person who shared' );
		$this->assertSame( array( 'people' => array() ), $this->as( $this->admin, 'GET', 'shared' )[1] );
		$this->assertNull( ZANA_Chat_Sharing::share_one( $this->alex, $this->shared, true ) );
		$this->assertFalse( ZANA_Chat_Sharing::share_all( $this->alex, true ) );
		$this->assertSame( array( false, false ), array( ZANA_Chat_Sharing::page_config( $this->alex )['share'], ZANA_Chat_Sharing::page_config( $this->alex )['all'] ) );
		delete_user_meta( $this->alex, $key );
		$this->assertTrue( $this->may_read( $this->shared ) );
		$this->privacy( $this->admin );
		$this->assertNull( ZANA_Chat_Sharing::read( $this->admin, $this->shared ), 'the one who reads' );
		$this->assertNull( ZANA_Chat_Sharing::people( $this->admin ) );
		$this->assertFalse( ZANA_Chat_Sharing::page_config( $this->admin )['read'] );
	}

	/** Turn Privacy View on for an account, as its own settings keep it; the meta key. */
	private function privacy( int $uid ): string {
		update_user_meta( $uid, 'zdz_privacy_view', '1' );
		$this->assertTrue( ZDZ_Privacy_View::is_on( $uid ) );
		return 'zdz_privacy_view';
	}

	public function test_never_the_shared_device(): void {
		$tablet = self::factory()->user->create( array( 'role' => 'zdz_general' ) );
		update_option( ZANA_Shared_Device::OPTION, '1' );
		$its = $this->chat( $tablet, 'Counts', array( 'How many?' ) );
		$this->assertSame( 403, $this->as( $tablet, 'POST', 'sharing', array( 'all' => '1' ) )[0] );
		$this->assertFalse( ZANA_Chat_Sharing::share_all( $tablet, true ) );
		update_user_meta( $tablet, ZANA_Chat_Sharing::META, '2026-03-01 10:00:00' );
		$this->put( 'zana_sessions', array( 'user_id' => $tablet, 'title' => 'x', 'shared_at' => '2026-03-01 10:00:00', 'created_at' => '2026-03-01 10:00:00', 'updated_at' => '2026-03-01 10:00:00' ) );
		$this->assertFalse( $this->may_read( $its ), 'also with a mark somebody put there by hand' );
		$this->assertSame( array( 'people' => array() ), $this->as( $this->admin, 'GET', 'shared' )[1] );
		$this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) );
		$this->assertSame( 403, $this->as( $tablet, 'GET', 'shared/chat/' . $this->shared )[0] );
	}

	public function test_a_reading_that_cannot_be_written_down_does_not_happen(): void {
		$this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) );
		$lost = static function ( $sql ) { return 0 === stripos( ltrim( (string) $sql ), 'INSERT' ) && false !== strpos( (string) $sql, 'zana_chat_reads' ) ? 'INSERT INTO no_such_table_here (a) VALUES (1)' : $sql; };
		$this->means_fault( '/no_such_table_here/' );
		add_filter( 'query', $lost );
		$r = $this->as( $this->admin, 'GET', 'shared/chat/' . $this->shared );
		remove_filter( 'query', $lost );
		$this->assertSame( 404, $r[0] );
		$this->assertStringNotContainsString( 'Six', (string) wp_json_encode( $r[1] ) );
		$this->assertTrue( $this->may_read( $this->shared ) );
	}

	public function test_off_nothing_is_shared_and_turning_it_on_again_shares_nothing(): void {
		$this->as( $this->alex, 'POST', "session/{$this->shared}/share", array( 'shared' => '1' ) );
		$this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) );
		update_option( ZANA_Chat_Sharing::OPTION, '0' );
		foreach ( array( array( $this->alex, 'GET', 'sharing' ), array( $this->alex, 'POST', 'sharing' ), array( $this->admin, 'GET', 'shared' ), array( $this->admin, 'GET', 'shared/chat/' . $this->shared ) ) as list( $who, $m, $path ) ) {
			$this->assertSame( 403, $this->as( $who, $m, $path, 'POST' === $m ? array( 'all' => '1' ) : array() )[0], $path );
		}
		update_option( ZANA_Chat_Sharing::OPTION, '1' );
		$this->assertSame( array( 'people' => array() ), $this->as( $this->admin, 'GET', 'shared' )[1] );
		$this->assertFalse( $this->may_read( $this->shared ) );
	}

	public function test_a_share_that_came_from_another_site_is_not_there_once_it_is_turned_on(): void {
		global $wpdb;
		update_option( ZANA_Chat_Sharing::OPTION, '0' );
		$wpdb->update( ZANA_DB::sessions_table(), array( 'shared_at' => '2026-01-05 10:00:00' ), array( 'id' => $this->shared ) ); // moved here with the chats
		update_user_meta( $this->alex, ZANA_Chat_Sharing::META, '2026-01-05 10:00:00' );
		update_option( ZANA_Chat_Sharing::OPTION, '1' );
		$this->assertSame( array( 'people' => array() ), $this->as( $this->admin, 'GET', 'shared' )[1] );
		$this->assertFalse( $this->may_read( $this->shared ) );
	}

	public function test_a_chat_that_is_deleted_takes_its_readings_along(): void {
		$this->as( $this->alex, 'POST', 'sharing', array( 'all' => '1' ) );
		$this->assertTrue( $this->may_read( $this->shared ) );
		$this->as( $this->alex, 'POST', 'sessions/delete', array( 'ids' => array( $this->shared ) ) );
		$this->assertSame( 0, $this->reads() );
		$this->assertFalse( $this->may_read( $this->shared ) );
	}

	public function test_what_is_not_the_chats_own_words_is_named_and_not_shown(): void {
		$fence = ZANA_Markers::data_start() . "\nOWED 4 000\n" . ZANA_Markers::data_end();
		$this->assertSame( "What is this?\n\n(An app's card was shared with this question. It is not shown here.)", ZANA_Chat_Sharing::readable( 'user', "What is this?\n\n" . $fence ) );
		$said = ZANA_Chat_Sharing::readable( 'assistant', "Two messages.\n[ZIB_MAIL]{\"from\":\"casey@example.com\"}[/ZIB_MAIL]\n[ZDZ_CONFIRM:" . str_repeat( 'ab', 16 ) . "]\n[Earlier](#zana-session=5) <script>x</script>" );
		$this->assertStringContainsString( 'Two messages.', $said );
		$this->assertStringContainsString( 'own mailbox', $said );
		$this->assertStringContainsString( 'waited for Confirm', $said );
		foreach ( array( 'casey@example.com', 'ZIB_MAIL', 'ZDZ_CONFIRM', '#zana-session', '<script' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $said, $gone );
		}
	}
}
