<?php
/**
 * Every folder of a mailbox in the index: finding the folders, reading them one by one, a message that moves, the second
 * look, "slow down", moving a message from the app, and the way back to Inbox and Sent; on the database, with a mail
 * service in memory (support/mailbox-service.php) whose folders have German names, so that nothing rests on English ones.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/mailbox-service.php';

final class StatementsMailFoldersTest extends ZDZ_Database_Case {

	protected $in_transaction = false; // the columns of the ids are changed

	/** @var ZDZ_Test_Mailbox_Service */
	private $box;
	private $alex    = 0;
	private $jordan  = 0;
	private $account = 0;

	public function set_up() {
		parent::set_up();
		foreach ( array( 'zib_enabled' => 'yes', 'zib_ingest_enabled' => 'yes', 'zib_enrich_enabled' => 'no', 'zib_write_enabled' => 'yes', 'zib_ms_secret' => 'example', 'zib_config' => array( 'tenant_id' => 't', 'client_id' => 'c' ) ) as $k => $v ) {
			update_option( $k, $v );
		}
		$this->alex    = $this->person( 'Alex Reed' );
		$this->jordan  = $this->person( 'Jordan Hale' );
		$this->account = $this->mailbox( $this->alex, 'alex@example.com' );
		$this->box     = new ZDZ_Test_Mailbox_Service();
		$this->box->folder( 'KU', 'Kunden' );
		$this->box->folder( 'KU2', 'Springfield', 'KU' );
		add_filter( 'pre_http_request', array( $this->box, 'answer' ), 10, 3 );
	}

	public function tear_down() {
		global $wpdb;
		remove_filter( 'pre_http_request', array( $this->box, 'answer' ), 10 );
		foreach ( array( 'zib_messages', 'zib_participants', 'zib_seen', 'zib_folders', 'zib_accounts', 'zib_access_log' ) as $t ) {
			$wpdb->query( 'DELETE FROM ' . self::t( $t ) );
		}
		foreach ( array( 'zib_messages', 'zib_seen' ) as $t ) {
			$wpdb->query( 'ALTER TABLE ' . self::t( $t ) . ' MODIFY ms_message_id varchar(255) NOT NULL' );
		}
		$this->next_request();
		foreach ( array( 'zib_enabled', 'zib_ingest_enabled', 'zib_enrich_enabled', 'zib_write_enabled', 'zib_ms_secret', 'zib_config', 'zib_allfolder_sync', 'zib_folders_left_out' ) as $k ) {
			delete_option( $k );
		}
		foreach ( array( 'zib_ingest_running', 'zib_priming_running', 'zib_folders_plain_list' ) as $k ) {
			delete_transient( $k );
		}
		wp_clear_scheduled_hook( 'zib_prime_sync' );
		wp_delete_user( $this->alex );
		wp_delete_user( $this->jordan );
		parent::tear_down();
	}

	private function mailbox( int $uid, string $address, string $mode = 'all' ): int {
		$id = $this->put( 'zib_accounts', array( 'owner_user_id' => $uid, 'upn' => $address, 'email_label' => $address, 'status' => 'ok', 'index_mode' => $mode, 'scopes' => 'Mail.Read Mail.ReadWrite', 'window_start' => gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS ), 'backfill_status' => 'pending' ) );
		$this->assertTrue( ZIB_Vault::store_tokens( $id, 'token', 'refresh', 3600 ) );
		return $id;
	}

	private function on(): void {
		$this->assertSame( array( 'ok' => true, 'accounts' => 1, 'error' => '' ), ZIB_Ingest::rebuild( true ) );
		$this->next_request();
	}

	/** WordPress remembers for the length of a request how long a column is; the tick runs in another request. */
	private function next_request(): void {
		$known = new ReflectionProperty( 'wpdb', 'col_meta' );
		$known->setAccessible( true );
		$known->setValue( $GLOBALS['wpdb'], array() );
	}

	/** One turn of the clock. */
	private function tick( int $times = 1 ): void {
		while ( $times-- > 0 ) {
			ZIB_Ingest::cron_all();
		}
	}

	/** subject => folder name, of everything in the index. */
	private function index(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( 'SELECT subject, folder_name FROM ' . self::t( 'zib_messages' ) . ' ORDER BY subject' ) as $r ) {
			$out[ $r->subject ] = $r->folder_name;
		}
		return $out;
	}

	private function row( string $subject ): object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'zib_messages' ) . ' WHERE subject = %s', $subject ) );
	}

	public function test_off_nothing_changes(): void {
		$in = $this->box->put( 'IN', 'one' );
		$this->box->put( 'KU', 'filed' );
		$this->tick();
		$this->assertFalse( ZIB_Folders::on() );
		$this->assertSame( array( 'one' => '' ), $this->index() );
		$this->assertSame( 0, $this->box->count( '/childFolders' ) + $this->box->count( '/mailFolders?' ) + $this->box->count( '/$batch' ), 'nobody asks for the folders' );
		$this->assertSame( array(), array_filter( $this->box->asked, static function ( $l ) { return ! preg_match( '#/mailFolders/(inbox|sentitems)/|/me/messages/#', $l ); } ) );
		$this->assertNotSame( $in, $this->row( 'one' )->ms_message_id, 'the ids are the ordinary ones' );
		$this->assertSame( array( 'ok' => true, 'folders' => array() ), ZIB_Gatekeeper::owner_folders( $this->alex ) );

		// Archived elsewhere: it leaves the index with the next look, and so it does when it is archived in the app.
		$this->box->move( $in, 'AR' );
		$this->tick();
		$this->assertSame( array(), $this->index() );
		$this->box->put( 'IN', 'two' );
		$this->tick();
		$this->assertSame( array( 'ok' => true ), ZIB_Gatekeeper::owner_move( $this->alex, (int) $this->row( 'two' )->id, 'archive' ) );
		$this->assertSame( array(), $this->index() );
	}

	public function test_every_folder_is_found_and_read(): void {
		foreach ( array( 'IN' => 'new', 'SE' => 'sent', 'AR' => 'old', 'JU' => 'spam', 'DE' => 'deleted', 'KU2' => 'filed', 'OU' => 'waiting to go' ) as $f => $s ) {
			$this->box->put( $f, $s, 'SE' === $f ? array( 'from' => 'alex@example.com', 'to' => 'kim@example.com' ) : array() );
		}
		$this->box->put( 'KU', 'filed answer', array( 'from' => 'Alex@Example.com', 'to' => 'kim@example.com' ) );
		$this->box->put( 'DR', 'draft', array( 'from' => 'alex@example.com', 'to' => 'kim@example.com' ) );
		$this->tick();
		$this->assertSame( array( 'new' => '', 'sent' => '' ), $this->index() );

		$this->on();
		$this->assertSame( array(), $this->index(), 'it begins afresh' );
		$this->tick();
		$this->assertSame( array( 'deleted' => 'Gelöschte Elemente', 'draft' => 'Entwürfe', 'filed' => 'Springfield', 'filed answer' => 'Kunden', 'new' => 'Posteingang', 'old' => 'Archiv', 'sent' => 'Gesendete Elemente', 'spam' => 'Junk-E-Mail' ), $this->index() );
		$dir = array();
		foreach ( array( 'new', 'sent', 'filed', 'filed answer', 'draft' ) as $s ) {
			$dir[ $s ] = array( $this->row( $s )->folder, $this->row( $s )->direction );
		}
		$this->assertSame( array( 'new' => array( 'inbox', 'in' ), 'sent' => array( 'sent', 'out' ), 'filed' => array( 'other', 'in' ), 'filed answer' => array( 'other', 'out' ), 'draft' => array( 'other', 'draft' ) ), $dir );
		$this->assertSame( 'done', $this->value( 'SELECT backfill_status FROM ' . self::t( 'zib_accounts' ) . ' WHERE id = %d', $this->account ) );

		$list = ZIB_Gatekeeper::owner_folders( $this->alex )['folders'];
		$this->assertSame( array( 'Posteingang', 'Gesendete Elemente', 'Entwürfe', 'Archiv', 'Junk-E-Mail', 'Gelöschte Elemente', 'Kunden', 'Kunden / Springfield' ), array_column( $list, 'name' ) );
		$this->assertSame( array( 1, 1, 1, 1, 1, 1, 1, 1 ), array_column( $list, 'count' ) );
		$this->assertSame( array( 'filed' ), array_column( ZIB_Gatekeeper::owner_browse( $this->alex, $list[7]['hash'] )['results'], 'subject' ) );
		$this->assertSame( array(), ZIB_Gatekeeper::owner_browse( $this->jordan, $list[7]['hash'] )['results'], 'somebody else finds nothing by the same hash' );
		$found = array_column( ZIB_Gatekeeper::owner_search( $this->alex, '' )['results'], 'folder_name', 'subject' );
		$this->assertSame( array( 'Archiv', 'Kunden / Springfield' ), array( $found['old'], $found['filed'] ), 'the search looks through all of them, and says where' );

		// The fixed names were asked for once; the list is not read again before six hours are over.
		$this->tick( 3 );
		$this->assertSame( array( 1, 1 ), array( $this->box->count( '/$batch' ), $this->box->count( '/childFolders' ) ) );
	}

	public function test_a_moved_message_is_the_same_message(): void {
		$id = $this->box->put( 'IN', 'plan' );
		$this->on();
		$this->tick();
		$was = $this->row( 'plan' );
		foreach ( array( 'KU2' => 'Springfield', 'AR' => 'Archiv', 'IN' => 'Posteingang' ) as $to => $name ) {
			$this->box->move( $id, $to );
			$this->tick();
			$this->assertSame( array( 'plan' => $name ), $this->index() );
		}
		$this->box->touch( $id, array( 'read' => true ) );
		$this->tick();
		$this->assertSame( '1', (string) $this->row( 'plan' )->is_read );
		$this->assertSame( '1', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_seen' ) ) );
		$this->assertSame( $id, $this->row( 'plan' )->ms_message_id, 'the whole id, longer than the old column' );
		$this->box->delete( $id );
		$this->tick();
		$this->assertSame( array(), $this->index() );
		$this->assertSame( '0', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_seen' ) ) );
		$this->assertGreaterThan( 0, (int) $was->id );
	}

	/** Whatever folder tells of a move first, the message is in the index once, in its new folder. */
	public function test_a_move_is_told_by_two_folders_in_any_order(): void {
		global $wpdb;
		$this->on();
		$this->tick();
		foreach ( array( array( 'KU', 'KU2' ), array( 'KU2', 'KU' ) ) as $i => $way ) {
			$id = $this->box->put( $way[0], 'plan ' . $i );
			$this->tick();
			$row = (int) $this->row( 'plan ' . $i )->id;
			$this->box->move( $id, $way[1] );
			$this->tick();
			$names[ $i ] = $this->index()[ 'plan ' . $i ];
			$same[]      = (int) $this->row( 'plan ' . $i )->id === $row;
		}
		$this->assertSame( array( 'Springfield', 'Kunden' ), $names );
		$this->assertContains( true, $same, 'where the new folder speaks first, the row stays, and no body is asked for again' );
	}

	public function test_a_draft_that_is_sent_is_read_again_and_a_draft_was_never_sent(): void {
		$id = $this->box->put( 'DR', 'offer', array( 'from' => 'alex@example.com', 'to' => 'kim@example.com', 'body' => 'half a sentence' ) );
		$this->on();
		$this->tick();
		$this->assertSame( array(), ZIB_Gatekeeper::owner_told( $this->alex, '' )['results'] );
		$this->assertSame( array(), ZIB_Gatekeeper::owner_chat( $this->alex, '' )['results'] );
		$this->assertSame( array( 'Kim Example' ), array_column( ZIB_Gatekeeper::owner_browse( $this->alex )['results'], 'to' ) );
		$this->box->touch( $id, array( 'body' => 'the whole offer' ) );
		$this->box->move( $id, 'SE' );
		$this->tick( 2 );
		$this->assertSame( array( 'the whole offer' ), array_column( ZIB_Gatekeeper::owner_told( $this->alex, '' )['results'], 'composed' ) );
	}

	/** The same email in Sent and as a copy in a folder: one answer. */
	public function test_the_chat_names_an_email_once(): void {
		$mail = array( 'from' => 'alex@example.com', 'to' => 'kim@example.com', 'mid' => '<same@example.com>', 'body' => 'See you' );
		$this->box->put( 'SE', 'visit', $mail );
		$this->box->put( 'KU', 'visit', array( 'id' => 'COPY' ) + $mail );
		$this->on();
		$this->tick();
		$this->assertSame( '2', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_messages' ) ) );
		$told = ZIB_Gatekeeper::owner_told( $this->alex, 'Kim' )['results'];
		$this->assertCount( 1, $told );
		$this->assertSame( 0, $told[0]['has_attachments'] );
	}

	public function test_a_large_mailbox_is_read_in_steps_with_its_place_kept(): void {
		$this->box->page = 5;
		for ( $i = 0; $i < 52; $i++ ) {
			$this->box->put( 'IN', sprintf( 'm%02d', $i ), array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 - $i * 86400 ) ) );
		}
		$this->on();
		$seen = array();
		for ( $t = 0; $t < 4; $t++ ) {
			$this->tick();
			$seen[] = count( $this->index() );
		}
		$this->assertSame( array( 20, 40, 52, 52 ), $seen, 'four pages a turn' );
		$this->assertSame( 52, $this->box->count( 'GET /me/messages/' ), 'each body once' );
		$this->assertSame( 11, $this->box->count( '/mailFolders/IN/messages?' ), 'each page once' );
	}

	public function test_slow_down_is_heard_at_once_and_nothing_is_lost(): void {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->box->put( 'IN', 'm' . $i, array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 - $i * 60 ) ) );
		}
		$this->box->put( 'KU', 'filed' );
		$this->on();
		$this->box->trouble[] = array( 'match' => 'LASTING-m3', 'code' => 429, 'retry' => 120, 'times' => 1 );
		$this->tick();
		$this->assertSame( array( 'm0', 'm1', 'm2' ), array_keys( $this->index() ) );
		$asked = count( $this->box->asked );
		$this->assertStringContainsString( 'LASTING-m3', end( $this->box->asked ), 'the refusal was the last thing asked for' );
		$this->tick( 2 );
		$this->assertCount( $asked, $this->box->asked, 'left alone while it asked to be' );
		$this->time_passes( 'wait_until', 121 );
		$this->tick();
		$this->assertSame( array( 'filed', 'm0', 'm1', 'm2', 'm3', 'm4', 'm5' ), array_keys( $this->index() ) );
	}

	/** Inbox and Sent alone, as a site starts: an email whose words are refused once, old or new, is asked for again. */
	public function test_two_folders_a_refused_email_comes_with_the_next_look(): void {
		$id = array();   // subject => the ordinary id, which goes by the folder
		foreach ( array( 'old1', 'old2', 'old3' ) as $i => $s ) {
			$id[ $s ] = md5( $this->box->put( 'IN', $s, array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 - $i * 60 ) ) ) . 'IN' );
		}
		$this->box->trouble[] = array( 'match' => $id['old2'], 'code' => 500, 'times' => 1 );
		$this->tick();
		$this->tick();
		$this->assertSame( array( 'old1', 'old2', 'old3' ), array_keys( $this->index() ), 'from the time before' );

		foreach ( array( 'new1', 'new2', 'new3' ) as $s ) {
			$id[ $s ] = md5( $this->box->put( 'IN', $s ) . 'IN' );
		}
		$this->box->trouble[] = array( 'match' => $id['new2'], 'code' => 429, 'retry' => 120, 'times' => 1 );
		$this->tick();
		$asked = count( $this->box->asked );
		$this->tick();
		$this->assertCount( $asked, $this->box->asked, 'left alone while it asked to be' );
		$this->time_passes( 'wait_until', 121 );
		$this->tick();
		$this->assertSame( array( 'new1', 'new2', 'new3', 'old1', 'old2', 'old3' ), array_keys( $this->index() ), 'and a new one' );

		// One that can never be read is asked for twice, and holds nobody up.
		$id['broken'] = md5( $this->box->put( 'IN', 'broken' ) . 'IN' );
		$this->box->put( 'IN', 'later' );
		$this->box->trouble[] = array( 'match' => $id['broken'], 'code' => 500, 'times' => 99 );
		$this->tick( 3 );
		$this->assertArrayHasKey( 'later', $this->index() );
		$this->assertArrayNotHasKey( 'broken', $this->index() );
	}

	/** A 429 that names no time, a list of folders that breaks off, and one message the service can never give. */
	public function test_trouble_of_other_kinds(): void {
		$this->box->put( 'IN', 'good' );
		$this->box->put( 'IN', 'broken', array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) ) );
		$this->on();
		$this->box->trouble = array( array( 'match' => '/childFolders', 'code' => 429, 'times' => 1 ), array( 'match' => 'LASTING-broken', 'code' => 500, 'times' => 99 ) );
		$this->tick();
		$this->assertStringContainsString( '/childFolders', end( $this->box->asked ) );
		$this->time_passes( 'wait_until', 61 );
		$this->tick();
		$this->assertSame( array(), $this->index(), 'the page is stopped once' );
		$this->tick();
		$this->assertSame( array( 'good' ), array_keys( $this->index() ), 'and read past the broken one the second time' );
		$this->assertNotContains( 'Kunden / Springfield', array_column( ZIB_Gatekeeper::owner_folders( $this->alex )['folders'], 'name' ) );
		$this->time_passes( 'folders_at', 31 * 60 + 6 * 3600 - 30 * 60 );
		$this->tick();
		$this->assertContains( 'Kunden / Springfield', array_column( ZIB_Gatekeeper::owner_folders( $this->alex )['folders'], 'name' ), 'the rest of the list half an hour later' );
	}

	public function test_the_second_look_finds_what_was_missed(): void {
		global $wpdb;
		$this->on();
		$this->tick();
		$this->box->put( 'KU', 'missed' );
		// The folder's place jumps over it, as if nobody had told of it.
		$this->tick();
		$row = $this->row( 'missed' );
		self::call( 'ZIB_Ingest', 'drop', $this->account, (int) $row->id, $row->ms_message_id );
		$this->tick();
		$this->assertSame( array(), $this->index() );
		$looks = $this->box->count( '/mailFolders/KU/messages?' );
		$this->time_passes( 'second_look_at', 12 * 3600 + 1, 'zib_folders' );
		$this->tick( 2 );
		$this->assertSame( array( 'missed' => 'Kunden' ), $this->index() );
		$this->assertSame( $looks + 1, $this->box->count( '/mailFolders/KU/messages?' ), 'one look, then not again for half a day' );
	}

	public function test_a_place_that_died_starts_again(): void {
		$this->box->put( 'KU', 'filed' );
		$this->on();
		$this->tick();
		$this->box->put( 'KU', 'in between' );
		$this->box->trouble[] = array( 'match' => '/mailFolders/KU/messages/delta?$deltatoken=', 'code' => 410, 'times' => 1 );
		$this->tick( 2 );
		$this->assertSame( array( 'filed', 'in between' ), array_keys( $this->index() ) );
	}

	/** Some mailboxes answer "from now on" with a long list first; it is walked in bursts of its own, without a body. */
	public function test_a_long_start_is_walked_in_bursts(): void {
		$this->box->long_start = 100;
		$this->on();
		$this->tick();
		$this->assertNotFalse( wp_next_scheduled( 'zib_prime_sync' ) );
		ZIB_Ingest::prime_all();
		ZIB_Ingest::prime_all();
		$this->assertSame( '0', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_folders' ) . " WHERE is_tracked = 1 AND delta_cursor NOT LIKE '%%deltatoken=%%'" ) );
		$this->box->put( 'KU', 'after' );
		$this->tick();
		$this->assertSame( array( 'after' => 'Kunden' ), $this->index() );
	}

	public function test_a_folder_that_is_gone_or_left_out_takes_its_mail_along(): void {
		$this->box->put( 'KU', 'filed' );
		$this->box->put( 'KU2', 'deeper' );
		$this->box->put( 'IN', 'new' );
		$this->on();
		$this->tick();
		$this->assertCount( 3, $this->index() );
		update_option( 'zib_folders_left_out', array( 'kunden', 'Posteingang' ) );
		$this->time_passes( 'folders_at', 7 * 3600 );
		$this->tick();
		$this->assertSame( array( 'new' ), array_keys( $this->index() ), 'with what is inside it; Inbox cannot be left out' );
		delete_option( 'zib_folders_left_out' );
		$this->time_passes( 'folders_at', 7 * 3600 );
		$this->tick();
		$this->assertCount( 3, $this->index(), 'back again, read anew' );
		unset( $this->box->folders['KU2'], $this->box->mail[ array_search( 'deeper', array_column( $this->box->mail, 'subject' ), true ) ] );
		$this->tick();
		$this->assertSame( array( 'filed', 'new' ), array_keys( $this->index() ) );
		$asked = $this->box->count( '/mailFolders/KU2/' );
		$this->tick();
		$this->assertSame( $asked, $this->box->count( '/mailFolders/KU2/' ), 'and is not asked for again' );
	}

	public function test_a_message_is_moved_to_any_own_folder_and_to_no_other(): void {
		$id = $this->box->put( 'IN', 'plan' );
		$this->on();
		$this->tick();
		$row  = (int) $this->row( 'plan' )->id;
		$hash = md5( 'KU2' );
		$n    = count( $this->box->asked );
		$this->put( 'zib_folders', array( 'account_id' => 999, 'ms_folder_id' => 'OTHER', 'folder_hash' => md5( 'OTHER' ), 'display_name' => 'Somebody else\'s' ) );
		foreach ( array( md5( 'OTHER' ), md5( 'OU' ), md5( 'nowhere' ), 'KU2', 'outbox', '' ) as $bad ) {
			$this->assertSame( array( 'ok' => false, 'reason' => 'bad-dest' ), ZIB_Gatekeeper::owner_move( $this->alex, $row, $bad ), $bad );
		}
		$this->assertSame( array( 'ok' => false, 'reason' => 'not-found' ), ZIB_Gatekeeper::owner_move( $this->jordan, $row, $hash ) );
		$this->assertCount( $n, $this->box->asked, 'the mail service heard of none of it' );

		$this->assertSame( array( 'ok' => true ), ZIB_Gatekeeper::owner_move( $this->alex, $row, $hash ) );
		$this->assertSame( array( 'plan' => 'Springfield' ), $this->index(), 'at once' );
		$this->assertSame( 'KU2', $this->box->mail[ $id ]['folder'] );
		$this->assertSame( array( 'ok' => true ), ZIB_Gatekeeper::owner_move( $this->alex, $row, 'archive' ) );
		$this->assertSame( array( 'plan' => 'Archiv' ), $this->index(), 'archived, and still findable' );
		$bodies = $this->box->count( 'GET /me/messages/' );
		$this->tick();
		$this->assertSame( array( $row, $bodies ), array( (int) $this->row( 'plan' )->id, $this->box->count( 'GET /me/messages/' ) ), 'what the folders tell of it later changes nothing' );
		$this->assertSame( array( 'ok' => true ), ZIB_Gatekeeper::owner_mark_read( $this->alex, $row, true ) );
	}

	public function test_the_mode_and_a_disconnect_take_the_folders_along(): void {
		$this->on();
		$this->tick();
		ZIB_Connections::set_index_mode( $this->alex, $this->account, 'none' );
		$this->assertSame( '0', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_folders' ) ) );
	}

	public function test_what_its_owner_left_out_stays_out_in_every_folder(): void {
		global $wpdb;
		$wpdb->update( self::t( 'zib_accounts' ), array( 'index_mode' => 'internal' ), array( 'id' => $this->account ) );
		$id = $this->box->put( 'IN', 'from outside', array( 'from' => 'kim@elsewhere.example' ) );
		$this->on();
		$this->tick();
		$this->box->move( $id, 'KU' );
		$this->tick();
		$this->assertSame( array( array(), 0 ), array( $this->index(), $this->box->count( 'GET /me/messages/' ) ), 'and its body is never asked for' );
	}

	/** Somebody else's mailbox: the same gate and the same log as ever, whatever folder an email is in. */
	public function test_another_persons_mailbox_keeps_its_gate_and_its_log(): void {
		global $wpdb;
		$this->box->put( 'KU', 'filed' );
		$this->box->put( 'DR', 'unsent', array( 'from' => 'alex@example.com' ) );
		$this->on();
		$this->tick();
		$casey = $this->person( 'Casey Moore', 'administrator' );
		$log   = static function () use ( $wpdb ) { return (array) $wpdb->get_row( 'SELECT actor_user_id, subject_owner_user_id, path, decision, result_count FROM ' . self::t( 'zib_access_log' ) . ' ORDER BY id DESC LIMIT 1', ARRAY_N ); };
		$this->assertFalse( ZIB_Gatekeeper::admin_search( $casey, $this->alex, '' )['ok'] );
		$this->assertEquals( array( $casey, $this->alex, 'admin_search', 'deny', 0 ), $log() );
		ZIB_Gatekeeper::admin_set_read( $casey, $this->alex, true );
		$this->assertSame( array( 'filed' => 'received', 'unsent' => 'draft' ), array_column( ZIB_Gatekeeper::admin_search( $casey, $this->alex, '' )['results'], 'direction', 'subject' ) );
		$this->assertEquals( array( $casey, $this->alex, 'admin_search', 'allow', 2 ), $log() );
		$this->assertFalse( ZIB_Gatekeeper::admin_search( $this->jordan, $this->alex, '' )['ok'], 'and still nobody without the right' );
		$this->assertSame( array(), ZIB_Gatekeeper::owner_folders( $casey )['folders'], 'the list of folders is for its owner' );
		wp_delete_user( $casey );
	}

	public function test_the_route_and_the_settings_page(): void {
		$this->box->folder( 'XS', '<script>x</script>' );
		$this->on();
		$this->tick();
		$ask = static function () { $r = rest_do_request( new WP_REST_Request( 'GET', '/' . ZDZ_REST_NS . '/inbox/folders' ) ); return array( $r->get_status(), count( (array) ( $r->get_data()['folders'] ?? array() ) ) ); };
		wp_set_current_user( 0 );
		$this->assertSame( 401, $ask()[0] );
		$desk = $this->person( 'Front Desk', 'zdz_general' );
		wp_set_current_user( $desk );
		$this->assertSame( 403, $ask()[0], 'the shared device has no mailbox' );
		wp_delete_user( $desk );
		wp_set_current_user( $this->alex );
		get_user_by( 'id', $this->alex )->add_cap( 'zdz_access_app' );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->alex );
		$this->assertSame( array( 200, 9 ), $ask(), 'all but Outbox' );

		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ZIB_PLUGIN_DIR . 'includes/class-zib-admin.php';
		$page = static function () { ob_start(); ZIB_Admin::render_folders( ZIB_Connections::roster() ); return (string) ob_get_clean(); };
		$this->assertSame( '', $page(), 'not for Alex' );
		$casey = $this->person( 'Casey Moore', 'administrator' );
		wp_set_current_user( $casey );
		ZIB_Folders::set_left_out( array( 'Private </textarea>' ) );
		$html = $page();
		$this->assertStringContainsString( 'Alex Reed: 9 folders to read, 1 left out', $html );
		$this->assertStringContainsString( 'Kunden / Springfield', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertSame( 1, substr_count( $html, '</textarea>' ) );
		$this->assertSame( '1', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_accounts' ) . ' WHERE folders_at IS NULL' ), 'a new list of names is heeded at the next turn' );
		wp_set_current_user( 0 );
		wp_delete_user( $casey );
	}

	public function test_back_to_inbox_and_sent(): void {
		$this->box->put( 'IN', 'new' );
		$this->box->put( 'KU', 'filed' );
		$this->on();
		$this->tick();
		set_transient( 'zib_ingest_running', 1, 60 );
		$this->assertSame( 'busy', ZIB_Ingest::rebuild( false )['error'] );
		delete_transient( 'zib_ingest_running' );
		$this->assertTrue( ZIB_Ingest::rebuild( false )['ok'] );
		$this->tick();
		$this->assertSame( array( array( 'new' => '' ), false ), array( $this->index(), ZIB_Folders::on() ) );
		// An update of the site leaves the wide column as it is.
		require_once ZIB_PLUGIN_DIR . 'db/migrate-1.1.0.php';
		ZIB_Migrate_1_1_0::run();
		$this->assertTrue( ZIB_Migrate_1_1_0::is_wide( self::t( 'zib_messages' ) ) );
	}

	/** A time of the mailbox (or of its folders) lies this many seconds further back. */
	private function time_passes( string $column, int $seconds, string $table = 'zib_accounts' ): void {
		global $wpdb;
		foreach ( $wpdb->get_results( 'SELECT id, ' . $column . ' AS at FROM ' . self::t( $table ) . ' WHERE ' . $column . ' IS NOT NULL' ) as $r ) {
			$wpdb->update( self::t( $table ), array( $column => gmdate( 'Y-m-d H:i:s', strtotime( $r->at . ' UTC' ) - $seconds ) ), array( 'id' => $r->id ) );
		}
	}
}
