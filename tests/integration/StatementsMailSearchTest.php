<?php
/**
 * The list and the search boxes of Email and Messages: what the word index cannot find (a short word, a part of a word, a name with an
 * apostrophe, a script it does not cut into words) is found in the text itself, and only in one's own mail or conversation.
 *
 * @package Zorderz\Tests
 */

final class StatementsMailSearchTest extends ZDZ_Database_Case {

	public function set_up() {
		parent::set_up();
		update_option( ZIB_Settings::OPT_FLAG, 'yes' );
		update_option( ZIB_Settings::OPT_CONFIG, array( 'tenant_id' => 'x', 'client_id' => 'x' ) );
		ZIB_Settings::set_secret( 'x' );
		if ( ZDZ_DB_Watch::is_sqlite() ) {
			$this->means_fault( '/AGAINST/' );   // SQLite has no word index: the text itself is all there is
		}
	}

	private function mail( int $owner, string $subject, string $words ): void {
		$norm = array(
			'ms_message_id' => 'ID' . md5( $owner . $subject ), 'ms_internet_message_id' => '', 'ms_conversation_id' => '', 'direction' => 'in', 'from_addr' => 'alex@example.com', 'from_name' => 'Alex Reed',
			'received_at' => '2026-02-03 10:00:00', 'sent_at' => '2026-02-03 10:00:00', 'subject' => $subject, 'snippet' => $words, 'parties_text' => '', 'has_attachments' => 0, 'importance' => 'normal', 'parties' => array(),
		);
		self::call( 'ZIB_Ingest', 'store_message', (object) array( 'id' => $owner, 'owner_user_id' => $owner ), $norm, 'external', array( 'content' => $words, 'format' => 'text' ), 'inbox' );
	}

	public function test_email(): void {
		$me    = $this->person( 'Alex Reed' );
		$other = $this->person( 'Sam Lane' );
		$this->mail( $me, 'Order 88', "Ask Blake O'Brien for the QX parts" );
		$this->mail( $me, '見積もりのお願い', '来週の水曜日に届けてください' );
		$this->mail( $other, '見積もりの返事', 'QX' );
		$found = static function ( string $q ) use ( $me ): array { return array_column( ZIB_Gatekeeper::owner_search( $me, $q )['results'], 'subject' ); };
		$this->assertSame( array( 'Order 88' ), $found( 'QX' ), 'a short word' );
		$this->assertSame( array( 'Order 88' ), $found( "O'Brien" ) );
		$this->assertSame( array( '見積もりのお願い' ), $found( '見積もり' ), 'a script without spaces' );
		$this->assertSame( array( '見積もりのお願い' ), $found( '水曜日' ) );
		$this->assertSame( array(), $found( '木曜日' ) );
	}

	/** A deleted or archived message leaves the list at once; one the mail service did not move stays. */
	public function test_a_deleted_message_is_not_back_after_a_reload(): void {
		$me = $this->person( 'Alex Reed' );
		$this->mail( $me, 'to delete', 'a' );
		$this->mail( $me, 'to keep', 'b' );
		$account = (int) ZIB_Connections::upsert_account( $me, array( 'external_id' => 'o', 'tenant_id' => 'x', 'email' => 'alex@example.com' ), 'Mail.ReadWrite', array( 'access_token' => 'x', 'refresh_token' => 'x', 'expires_in' => 3600 ) );
		global $wpdb;
		$wpdb->update( self::t( 'zib_messages' ), array( 'account_id' => $account ), array( 'owner_user_id' => $me ) );
		$list = static function () use ( $me ): array { return array_column( ZIB_Gatekeeper::owner_search( $me, '' )['results'], 'id', 'subject' ); };
		$ids  = $list();
		$code = 201;
		ZIB_Graph::$transport = static function () use ( &$code ) { return array( 'headers' => array(), 'response' => array( 'code' => $code ), 'body' => '{"id":"moved"}' ); };
		try {
			$this->assertSame( array( 'ok' => true ), ZIB_Gatekeeper::owner_move( $me, (int) $ids['to delete'], 'deleteditems' ) );
			$code = 403;
			$this->assertFalse( ZIB_Gatekeeper::owner_move( $me, (int) $ids['to keep'], 'deleteditems' )['ok'] );
		} finally {
			ZIB_Graph::$transport = null;
		}
		$this->assertSame( array( 'to keep' ), array_keys( $list() ) );
	}

	public function test_messages(): void {
		$me    = $this->person( 'Alex Reed' );
		$other = $this->person( 'Sam Lane' );
		$room  = ZIM_Channels::create( array( 'slug' => 'yard', 'name' => 'Yard', 'created_by' => $me ) );
		$aside = ZIM_Channels::create( array( 'slug' => 'aside', 'name' => 'Aside', 'created_by' => $other ) );
		foreach ( array( array( $room, $me, "O'Brien & Sons want the QX parts" ), array( $room, $me, '来週の水曜日に届けてください' ), array( $aside, $other, 'QX too' ) ) as list( $where, $who, $words ) ) {
			$this->assertGreaterThan( 0, ZIM_Messages::post( $where, $who, wp_slash( $words ) ) );
		}
		$found = static function ( string $q, int $where, int $who ): int { return count( ZIM_Search::search( $where, $q, $who ) ); };
		$this->assertSame( 1, $found( 'QX', $room, $me ), 'a short word' );
		$this->assertSame( 1, $found( "O'Brien & S", $room, $me ), 'as it was typed, though it is stored as HTML' );
		$this->assertSame( 1, $found( 'the', $room, $me ), 'a word the index leaves out' );
		$this->assertSame( 1, $found( '水曜日', $room, $me ), 'a script without spaces' );
		$this->assertSame( 0, $found( '木曜日', $room, $me ) );
		$this->assertSame( 0, $found( 'QX', $aside, $me ), 'not a member there' );
	}
}
