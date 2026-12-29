<?php
/**
 * The mailbox documents are forwarded to, read with a permission that may only read: a letter that was handled stays where it
 * is. This site knows by itself which letters are new, each is filed once, and other apps are told whether the mailbox is
 * really being read. Messages reads the same mailbox at times: a letter is acted on once, whoever reads it, and also when the
 * server stops half way. What a program wrote is neither filed nor answered, a letter whose files do not come waits for them,
 * and a person whose letter is not filed is told why, once. Nothing old is filed without an administrator's word.
 *
 * @package Zorderz\Tests
 */

final class StatementsKnowledgeMailTest extends ZDZ_Database_Case {

	const BOX = 'https://graph.microsoft.com/v1.0/users/documents%40example.com';

	/** @var array[] the Inbox: id => letter, as Microsoft Graph gives one, plus isRead */
	private $inbox = array();
	/** @var string[] what was moved, id => folder's name */
	private $moved = array();
	private $folders = array();
	/** @var string what the app may do: 'read', 'write', 'mark' (moving fails), or 'busy' (it may, and the service does not answer to a change) */
	private $may = 'read';
	private $asked = array();
	/** @var array[] the emails that would have gone out */
	private $mails = array();
	/** @var array[] id of a letter => { name => content } */
	private $files = array();
	/** @var int how many rows Microsoft gives at once; 1000: as many as it was asked for, and no word of more */
	private $page = 1000;
	/** @var array[] id of a letter => { file's name => how Microsoft describes it, where that differs } */
	private $looks = array();
	private $dead = false;
	/** @var callable|null ( how, path ): a code to answer with instead, or null */
	private $hook = null;
	private $user;

	public function set_up() {
		parent::set_up();
		$this->user = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'alex@example.com' ) );
		update_option( ZKV_Mailbox::OPT_CONFIG, array( 'mailbox' => 'documents@example.com', 'tenant_id' => 't', 'client_id' => 'c', 'enabled' => true ) );
		update_option( ZKV_Mailbox::OPT_SECRET, 's' );
		foreach ( array( ZKV_Mailbox::OPT_STATE, ZKV_Mailbox::OPT_TOKEN, ZKV_Mailbox::OPT_LETTERS, ZKV_Mailbox::OPT_HOLD, ZKV_Mailbox::OPT_OLDER, ZKV_Mailbox::OPT_ANSWER, 'zim_email_reply_self_seen' ) as $o ) { delete_option( $o ); }
		// The list began long ago, so the letters here may carry any day (begins() takes that away).
		update_option( ZKV_Mailbox::OPT_LETTERS, array( 'documents@example.com' => array( 'start' => 1, 'began' => 1, 'l' => array() ) ), false );
		add_filter( 'pre_http_request', array( $this, 'graph' ), 10, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'mailed' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'graph' ) );
		remove_filter( 'pre_wp_mail', array( $this, 'mailed' ) );
		foreach ( (array) glob( ZKV_VAULT_DIR . '/*.{txt,csv}', GLOB_BRACE ) as $f ) { if ( strtotime( 'today' ) <= filemtime( $f ) ) { unlink( $f ); } }
		parent::tear_down();
	}

	public function mailed( $pre, $mail ) { if ( ! $this->dead ) { $this->mails[] = $mail; } return true; }

	/** A site whose reader has never looked. */
	private static function begins(): void {
		delete_option( ZKV_Mailbox::OPT_LETTERS );
		delete_option( ZKV_Mailbox::OPT_STATE );
	}

	/** So much later: what waits is due, and has waited as long. */
	private static function later( int $seconds ): void {
		$all = get_option( ZKV_Mailbox::OPT_LETTERS );
		foreach ( $all as $box => $mine ) {
			foreach ( $mine['l'] as $k => $e ) {
				if ( is_array( $e ) ) { $all[ $box ]['l'][ $k ] = array( 'x' => $e['x'] - $seconds, 's' => $e['s'] - $seconds ) + $e; }
			}
			foreach ( array( 'had', 'blind', 'away' ) as $k ) {
				if ( ! empty( $mine[ $k ] ) ) { $all[ $box ][ $k ] -= $seconds; }
			}
		}
		update_option( ZKV_Mailbox::OPT_LETTERS, $all, false );
	}

	/** Microsoft's side of it. */
	public function graph( $pre, $args, $url ) {
		$say = static function ( $code, $body ) { return array( 'headers' => array(), 'body' => (string) wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null ); };
		if ( false !== strpos( $url, 'login.microsoftonline.com' ) ) { return $say( 200, array( 'access_token' => 'tok', 'expires_in' => 3600 ) ); }
		if ( 0 !== strpos( $url, self::BOX ) ) { return $pre; }
		$path = substr( $url, strlen( self::BOX ) );
		$how  = $args['method'];
		if ( $this->dead ) { throw new Error( 'the server stops' ); }
		$this->asked[] = $how . ' ' . strtok( $path, '?' );
		$code          = $this->hook ? call_user_func( $this->hook, $how, $path ) : null;
		if ( null !== $code ) { return $say( $code, array( 'error' => array( 'message' => 'Not now' ) ) ); }
		if ( 'mark' === $this->may && 'GET' !== $how && 'PATCH' !== $how ) { return $say( 500, array() ); }
		if ( 'GET' !== $how && ! in_array( $this->may, array( 'write', 'mark' ), true ) ) {
			return 'busy' === $this->may ? $say( 503, array( 'error' => array( 'message' => 'Busy' ) ) ) : $say( 403, array( 'error' => array( 'code' => 'ErrorAccessDenied', 'message' => 'Access is denied. Check credentials and try again.' ) ) );
		}
		if ( 0 === strpos( $path, '/mailFolders/inbox/messages' ) ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			$this->assertSame( 1, preg_match( '/^receivedDateTime ge (\S+)(?: and receivedDateTime lt (\S+))?( and isRead eq false)?$/', $q['$filter'], $m ), $q['$filter'] );
			$this->assertStringStartsWith( 'receivedDateTime', $q['$orderby'], 'what it is ordered by comes first in the filter' );
			$rows = array_filter( $this->inbox, static function ( $l ) use ( $m ) { return ( empty( $m[3] ) || ! $l['isRead'] ) && strcmp( $l['receivedDateTime'], $m[1] ) >= 0 && ( empty( $m[2] ) || strcmp( $l['receivedDateTime'], $m[2] ) < 0 ); } );
			$desc = 'receivedDateTime desc' === $q['$orderby'] ? -1 : 1;
			uasort( $rows, static function ( $a, $b ) use ( $desc ) { return $desc * strcmp( $a['receivedDateTime'], $b['receivedDateTime'] ); } );
			$only = array_flip( explode( ',', $q['$select'] ) );
			$page = (int) ( $q['$skip'] ?? 0 );
			$size = min( $this->page, (int) $q['$top'] );
			$more = count( $rows ) > $page + $size && $this->page < 1000 ? array( '@odata.nextLink' => self::BOX . '/mailFolders/inbox/messages?' . http_build_query( array( '$skip' => $page + $size ) + $q ) ) : array();
			return $say( 200, $more + array( 'value' => array_map( static function ( $l ) use ( $only ) { return array_intersect_key( $l, $only ); }, array_slice( array_values( $rows ), $page, $size ) ) ) );
		}
		if ( 0 === strpos( $path, '/mailFolders' ) ) {
			$name = 'POST' === $how ? json_decode( $args['body'], true )['displayName'] : '';
			if ( '' !== $name ) { $this->folders[ 'F-' . $name ] = $name; }
			return $say( 200, '' !== $name ? array( 'id' => 'F-' . $name ) : array( 'value' => array() ) );
		}
		$at = explode( '/', strtok( $path, '?' ) );
		$id = rawurldecode( $at[2] );
		if ( 'PATCH' === $how ) { $this->inbox[ $id ]['isRead'] = true; return $say( 200, array() ); }
		if ( 'POST' === $how ) { $this->moved[ $id ] = $this->folders[ json_decode( $args['body'], true )['destinationId'] ]; unset( $this->inbox[ $id ] ); return $say( 201, array() ); }
		if ( ! isset( $at[3] ) ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			return isset( $this->inbox[ $id ] ) ? $say( 200, array_intersect_key( $this->inbox[ $id ], array_flip( explode( ',', $q['$select'] ) ) ) ) : $say( 404, array() );
		}
		$has = $this->files[ $id ] ?? array();
		if ( isset( $at[4] ) ) { return array( 'body' => array_values( $has )[ (int) $at[4] ] ) + $say( 200, array() ); }
		$looks = $this->looks[ $id ] ?? array();
		return $say( 200, array( 'value' => array_map( static function ( $n, $name ) use ( $has, $looks ) { return ( $looks[ $name ] ?? array() ) + array( '@odata.type' => '#microsoft.graph.fileAttachment', 'id' => (string) $n, 'name' => $name, 'contentType' => 'text/csv', 'size' => strlen( $has[ $name ] ), 'isInline' => false ); }, array_keys( array_keys( $has ) ), array_keys( $has ) ) ) );
	}

	/** Somebody's program answers by itself. */
	private static function by_a_program(): array {
		return array( 'subject' => 'Away until Monday', 'internetMessageHeaders' => array( array( 'name' => 'Auto-Submitted', 'value' => 'auto-replied' ) ), 'body' => array( 'contentType' => 'text', 'content' => 'I am away until Monday. Call 555-0142.' ) );
	}

	/** Alex answers a direct message of Sam by email. */
	private function answer( int $n, string $words ): void {
		$sam  = get_user_by( 'email', 'sam@example.com' );
		$sam  = $sam ? $sam->ID : self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'sam@example.com' ) );
		$talk = ZIM_DMs::get_or_create_conversation( $this->user, $sam );
		$mid  = ZIM_Messages::post( $talk, $sam, 'Question ' . $n )['message_id'];
		$to   = 'documents+dm-' . ZIM_Email_Reply::mint( $talk, $this->user, $mid ) . '@example.com';
		$this->letter( $n, array( 'subject' => 'Re: New message', 'toRecipients' => array( array( 'emailAddress' => array( 'address' => $to ) ) ), 'body' => array( 'contentType' => 'text', 'content' => $words ) ) );
	}

	private static function posted( string $words ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zim_messages WHERE body = %s", $words ) );
	}

	/** The server is stopped when it writes something for the $n-th time: nothing of what comes behind it is done. */
	private function stops_at( string $what, int $n = 1 ): void {
		$k    = 0;
		$stop = function ( $sql ) use ( $what, $n, &$k ) {
			$this->dead = $this->dead || ( preg_match( $what, $sql ) && ++$k === $n );
			if ( $this->dead ) { throw new Error( 'the server stops' ); }   // and so does whatever would come behind it
			return $sql;
		};
		add_filter( 'query', $stop );
		try {
			ZKV_Mailbox::poll();
		} catch ( Error $e ) {
			$this->assertSame( 'the server stops', $e->getMessage() );
		}
		remove_filter( 'query', $stop );
		$this->assertTrue( $this->dead, $what );
		$this->dead = false;
		delete_option( ZKV_Mailbox::OPT_HOLD );   // five minutes later
		self::later( 300 );
	}

	private function letter( int $n, array $more = array() ): void {
		$this->inbox[ 'L' . $n ] = $more + array(
			'id' => 'L' . $n, 'subject' => 'Paper ' . $n, 'internetMessageId' => '<' . $n . '@example.com>', 'isRead' => false, 'hasAttachments' => false,
			'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', 1796000000 + 60 * $n ),
			'from' => array( 'emailAddress' => array( 'address' => 'alex@example.com', 'name' => 'Alex Example' ) ),
			'body' => array( 'contentType' => 'text', 'content' => 'The words of paper ' . $n . ', which is about lamps.' ),
		);
	}

	private static function filed(): array {
		global $wpdb;
		return $wpdb->get_col( "SELECT title FROM {$wpdb->prefix}zkv_documents WHERE source_type = 'email' ORDER BY id" );
	}

	private static function papers( int $from, int $to ): array {
		return array_map( static function ( $n ) { return 'Paper ' . $n; }, range( $from, $to ) );
	}

	/** Ten at a look, each once, and on to the end, with a permission that cannot mark or move one. */
	public function test_a_mailbox_that_may_only_be_read_is_read_on_to_its_end(): void {
		foreach ( range( 1, 23 ) as $n ) { $this->letter( $n ); }
		$first = ZKV_Mailbox::poll();
		$this->assertSame( array( true, 10 ), array( $first['ran'], $first['stored'] ) );
		$this->assertSame( self::papers( 1, 10 ), self::filed() );
		ZKV_Mailbox::poll();
		$third = ZKV_Mailbox::poll();
		$this->assertSame( 3, $third['stored'] );
		$this->assertSame( self::papers( 1, 23 ), self::filed(), 'every letter, each once' );
		$this->letter( 24 );
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( 0, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( self::papers( 1, 24 ), self::filed() );
		$this->assertCount( 24, array_filter( $this->inbox, static function ( $l ) { return ! $l['isRead']; } ), 'they are still unread, where they are' );
	}

	/** It is said, on the settings page, that letters stay where they are, and why. */
	public function test_letters_that_cannot_be_put_away_are_said(): void {
		$this->letter( 1 );
		$this->letter( 2, array( 'from' => array( 'emailAddress' => array( 'address' => 'nobody@example.org', 'name' => '' ) ) ) );
		ZKV_Mailbox::poll();
		$says = ZKV_Mailbox::status();
		$this->assertSame( array( '1 filed, 1 refused.', false, array() ), array( $says['last_result'], $says['tidies'], $says['troubles'] ), 'a stranger is no trouble' );
		ZKV_Mailbox::poll();
		$this->assertSame( 'No new mail.', ZKV_Mailbox::status()['last_result'] );
		$this->assertCount( 1, preg_grep( '/^PATCH/', $this->asked ), 'after a no it is asked again a day later' );
		update_option( ZKV_Mailbox::OPT_STATE, array( 'refused' => time() - DAY_IN_SECONDS - 5 ) + get_option( ZKV_Mailbox::OPT_STATE ), false );
		$this->may = 'write';
		ZKV_Mailbox::poll();
		$this->assertSame( array( array(), true ), array( $this->inbox, ZKV_Mailbox::status()['tidies'] ), 'now it may: they are put away' );
	}

	/** Many letters of the same second: none is passed over, and none stops it. */
	public function test_letters_of_the_same_second_are_all_read(): void {
		$this->page = 8;   // and the list comes in pages
		foreach ( range( 1, 25 ) as $n ) { $this->letter( $n, array( 'receivedDateTime' => '2026-12-01T09:00:00Z' ) ); }
		$this->letter( 26, array( 'receivedDateTime' => '2026-12-01T09:00:01Z' ) );
		foreach ( range( 1, 4 ) as $look ) { ZKV_Mailbox::poll(); }
		$this->assertEqualsCanonicalizing( self::papers( 1, 26 ), self::filed() );
	}

	/** Where letters may be marked and moved, they are; and one that somebody takes out of Junk weeks later is seen. */
	public function test_letters_that_can_be_put_away_are_and_an_old_one_moved_back_is_seen(): void {
		$this->may = 'write';
		foreach ( range( 1, 12 ) as $n ) { $this->letter( $n ); }
		ZKV_Mailbox::poll();
		$this->assertSame( 10, count( $this->moved ) );
		$this->assertSame( array( 'Vault Processed' ), array_values( array_unique( $this->moved ) ) );
		$this->assertSame( '10 filed. More at the next look.', ZKV_Mailbox::status()['last_result'] );
		ZKV_Mailbox::poll();
		$this->letter( 99, array( 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', 1796000000 - 20 * DAY_IN_SECONDS ) ) ); // an older one, put into the Inbox by somebody
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( array(), $this->inbox );
	}

	/** A service that does not answer to a change once: the letter is put away the next time, and filed once. */
	public function test_a_bad_minute_is_made_good_at_the_next_look(): void {
		$this->may = 'busy';
		$this->letter( 1 );
		ZKV_Mailbox::poll();
		$this->assertCount( 1, $this->inbox );
		$this->may = 'write';
		$this->assertSame( 0, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( array( array(), array( 'L1' => 'Vault Processed' ), array( 'Paper 1' ) ), array( $this->inbox, $this->moved, self::filed() ) );
		// ... each in the folder it belongs in
		$this->may = 'busy';
		$this->letter( 40, array( 'from' => array( 'emailAddress' => array( 'address' => 'nobody@example.org' ) ) ) );
		$this->letter( 41 );
		foreach ( range( 1, 3 ) as $n ) { ZKV_Mailbox::letter_begin( $this->inbox['L41'], 'document' ); }
		ZKV_Mailbox::poll();
		$this->may = 'write';
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'L40' => 'Vault Rejected', 'L41' => 'Vault Failed' ), array_slice( $this->moved, 1 ) );
		// ... and one that never answers to a change does not stand still either
		$this->may = 'busy';
		foreach ( range( 2, 15 ) as $n ) { $this->letter( $n ); }
		foreach ( range( 1, 4 ) as $look ) { ZKV_Mailbox::poll(); }
		$this->assertSame( self::papers( 1, 15 ), self::filed() );
	}

	/** A letter over which the server stops each time is given up, said, and the ones behind it are read. */
	public function test_a_letter_that_stops_the_server_does_not_stop_the_mailbox(): void {
		$this->letter( 1 );
		$this->letter( 2 );
		$one = $this->inbox['L1'];
		foreach ( range( 1, 3 ) as $n ) { $this->assertTrue( ZKV_Mailbox::letter_begin( $one, 'document' ) ); }
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( 1, 1 ), array( $got['failed'], $got['stored'] ) );
		$this->assertStringContainsString( 'stopped over it 3 times', implode( ' ', $got['errors'] ) );
		$this->assertStringContainsString( 'stopped over it 3 times', ZKV_Mailbox::status()['troubles'][0][3] );
		$this->assertSame( array( 'Paper 2' ), self::filed() );
		$this->assertCount( 1, $this->mails, 'and its sender knows' );
		$this->assertStringContainsString( 'Paper 1', $this->mails[0]['message'] );
		ZKV_Mailbox::poll();
		$this->assertCount( 1, $this->mails, 'once' );
	}

	/** A letter that failed and was put away is tried again when somebody puts it back. */
	public function test_a_letter_that_failed_and_is_put_back_is_tried_again(): void {
		$this->may = 'write';
		$this->letter( 1 );
		foreach ( range( 1, 3 ) as $n ) { ZKV_Mailbox::letter_begin( $this->inbox['L1'], 'document' ); }
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'L1' => 'Vault Failed' ), $this->moved );
		$this->letter( 1 );
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( array( 'L1' => 'Vault Processed' ), $this->moved );
	}

	/** A letter that somebody moves out of Junk keeps its older time. A permission to read alone finds it all the same, once, and no other one again. */
	public function test_an_older_letter_that_comes_later_is_found(): void {
		foreach ( range( 5, 8 ) as $n ) { $this->letter( $n ); }
		ZKV_Mailbox::poll();
		$this->letter( 3 );
		$this->letter( 66, array( 'subject' => 'Late one', 'receivedDateTime' => $this->inbox['L6']['receivedDateTime'] ) );
		$this->letter( 1, array( 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', 1796000000 - 40 * DAY_IN_SECONDS ) ) );
		$this->assertSame( 2, ZKV_Mailbox::poll()['stored'], 'not one from more than a month before' );
		$this->assertSame( 0, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( array( 'Paper 5', 'Paper 6', 'Paper 7', 'Paper 8', 'Paper 3', 'Late one' ), self::filed() );
		$this->letter( 9 );
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'], 'and it goes on where it was' );
	}

	/** The server stops behind any step of a letter with a file: the letter and its file are filed once, and nobody is told "already filed". */
	public function test_a_letter_with_a_file_is_filed_once_wherever_the_server_stops(): void {
		global $wpdb;
		$this->may = 'write';
		foreach ( array( array( '/INSERT INTO .*zkv_documents/', 1 ), array( '/INSERT INTO .*zkv_documents/', 2 ), array( '/UPDATE .*zkv_documents.* SET `slug`/', 1 ), array( '/UPDATE .*zkv_documents.* SET `slug`/', 2 ), array( '/INSERT INTO .*zkv_access_log/', 1 ), array( '/^UPDATE .*zkv_mail_letters/s', 2 ), array( '/^UPDATE .*zkv_mail_letters/s', 3 ), array( '/^UPDATE .*zkv_mail_letters/s', 4 ), array( '/^UPDATE .*zkv_mail_letters/s', 5 ) ) as $i => $stop ) {
			$n = 10 + $i;
			$this->letter( $n, array( 'hasAttachments' => true ) );
			$this->files[ 'L' . $n ] = array( 'prices-' . $n . '.csv' => "lamp;2$n\nshelf;3$n\n", 'more-' . $n . '.csv' => "rug;4$n\n" );
			$this->mails             = array();
			$this->stops_at( ...$stop );
			ZKV_Mailbox::poll();
			$this->assertEqualsCanonicalizing( array( 'Prices ' . $n, 'More ' . $n, 'Paper ' . $n ), $wpdb->get_col( $wpdb->prepare( "SELECT title FROM {$wpdb->prefix}zkv_documents WHERE title LIKE %s", '% ' . $n ) ), wp_json_encode( $stop ) );
			$this->assertSame( array(), $this->mails, wp_json_encode( $stop ) );
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}zkv_documents WHERE title = %s", 'Paper ' . $n ) );
			$this->assertSame( array( 'prices-' . $n . '.csv', 'more-' . $n . '.csv' ), get_option( ZKV_Email_Ingest::NOTIFY_OPT )[ $id ]['attachments'], 'the email about it names both' );
			$this->assertNotFalse( wp_next_scheduled( 'zkv_process_pending_doc', array( $id ) ) );
		}
		$this->assertSame( array(), $this->inbox );
		// the same letter sent twice in a minute is one document, and that is said
		foreach ( array( 30, 31 ) as $n ) { $this->letter( $n, array( 'subject' => 'Twice', 'receivedDateTime' => '2026-12-01T09:00:0' . ( $n - 30 ) . 'Z', 'body' => array( 'contentType' => 'text', 'content' => 'The same words.' ) ) ); }
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( 1, 1, 1 ), array( $got['stored'], $got['duplicates'], count( $this->mails ) ) );
	}

	/** The server stops while an answer is posted, or behind it, as often as it likes: the answer is there once at most, and one that may be missing is said. */
	public function test_an_answer_is_posted_once_wherever_the_server_stops(): void {
		$this->may = 'write';
		$this->answer( 1, 'Yes, at nine.' );
		$this->hook = static function ( $how ) { if ( 'PATCH' === $how ) { throw new Error( 'the server stops' ); } };
		foreach ( range( 1, 5 ) as $n ) {
			try { ZKV_Mailbox::poll(); } catch ( Error $e ) { $this->assertSame( 'the server stops', $e->getMessage() ); }
			delete_option( ZKV_Mailbox::OPT_HOLD );
			self::later( 300 );
		}
		$this->hook = null;
		ZKV_Mailbox::poll();
		$this->assertSame( array( 1, array() ), array( self::posted( 'Yes, at nine.' ), $this->inbox ) );
		// between the posting and the note that it is done
		$this->answer( 2, 'And bring the ladder.' );
		$this->stops_at( '/^UPDATE .*zkv_mail_letters/s', 3 );
		$this->assertSame( array( 1, 'begun' ), array( self::posted( 'And bring the ladder.' ), ZKV_Mailbox::letter_state( $this->inbox['L2'] ) ) );
		$got = ZKV_Mailbox::poll();
		$this->assertSame( 1, self::posted( 'And bring the ladder.' ) );
		$this->assertSame( 1, $got['messaging'] + $got['messaging_failed'], 'it is counted, and not passed over in silence' );
		$this->assertSame( array(), $this->inbox );
	}

	/** Messages reads the mailbox while this reader is off. What one of them handled, the other one knows. */
	public function test_two_readers_share_one_list(): void {
		$this->answer( 1, 'Yes, at nine.' );
		$this->answer( 2, 'And bring the ladder.' );
		ZKV_Mailbox::poll();
		foreach ( array( 1, 2 ) as $n ) {
			$this->assertSame( 'done', ZKV_Mailbox::letter_state( $this->inbox[ 'L' . $n ] ) );
			$this->assertFalse( ZKV_Mailbox::letter_begin( $this->inbox[ 'L' . $n ], 'answer' ) );
		}
		$this->answer( 3, 'I will.' );   // the other reader takes this one
		$this->assertTrue( ZKV_Mailbox::letter_begin( $this->inbox['L3'], 'answer' ) );
		$this->assertFalse( ZKV_Mailbox::letter_begin( $this->inbox['L3'], 'answer' ), 'begun, and not to be begun again' );
		ZKV_Mailbox::letter_done( $this->inbox['L3'] );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 1, 1, 0 ), array( self::posted( 'Yes, at nine.' ), self::posted( 'And bring the ladder.' ), self::posted( 'I will.' ) ) );
	}

	/** Before there was one list each reader had its own: both are taken over. */
	public function test_what_each_reader_remembered_is_taken_over(): void {
		self::begins();
		update_option( ZKV_Mailbox::OPT_STATE, array( 'seen_ids' => array( '<1@example.com>' ), 'last_poll' => current_time( 'mysql' ) ), false );
		update_option( 'zim_email_reply_self_seen', array( '<2@example.com>' ), false );
		foreach ( range( 1, 3 ) as $n ) { $this->letter( $n, array( 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 900 + 60 * $n ) ) ); }
		$this->assertSame( array( 'done', 'done', '' ), array_map( function ( $n ) { return ZKV_Mailbox::letter_state( $this->inbox[ 'L' . $n ] ); }, range( 1, 3 ) ) );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'Paper 3' ), self::filed() );
		$this->assertArrayNotHasKey( 'seen_ids', get_option( ZKV_Mailbox::OPT_STATE ) );
	}

	/** One reader at a time; one that says nothing for some minutes was stopped, and one that lost its place stops. */
	public function test_one_reader_at_a_time(): void {
		$this->letter( 1 );
		$a = ZKV_Mailbox::hold( 'messages' );
		$this->assertStringStartsWith( 'messages-', $a );
		$this->assertSame( '', ZKV_Mailbox::hold( 'vault' ) );
		$this->assertFalse( ZKV_Mailbox::poll()['ran'] );
		$this->assertTrue( ZKV_Mailbox::keep( $a ) );
		update_option( ZKV_Mailbox::OPT_HOLD, $a . '|' . ( time() - 1 ), false );
		$b = ZKV_Mailbox::hold( 'vault' );
		$this->assertNotSame( '', $b );
		$this->assertFalse( ZKV_Mailbox::keep( $a ) );
		ZKV_Mailbox::let_go( $a );
		$this->assertTrue( ZKV_Mailbox::keep( $b ), 'the one that lost it cannot give it away' );
		update_option( ZKV_Mailbox::OPT_HOLD, $b . '|' . ( time() + 5000 ), false );
		$this->assertNotSame( '', ZKV_Mailbox::hold( 'vault' ), 'the clock was put back' );
		delete_option( ZKV_Mailbox::OPT_HOLD );
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertNull( get_option( ZKV_Mailbox::OPT_HOLD, null ), 'and it is given back' );
	}

	/** A look that takes too long: the next one goes on beside it, and nothing is done twice. */
	public function test_two_looks_at_once(): void {
		$this->may = 'write';
		$this->answer( 1, 'Yes, at nine.' );
		$this->letter( 2, array( 'hasAttachments' => true ) );
		$this->files['L2'] = array( 'prices.csv' => "lamp;20\nshelf;30\n" );
		$this->letter( 3 );
		$once       = false;
		$this->hook = function ( $how ) use ( &$once ) {
			if ( 'PATCH' === $how && ! $once ) {
				$once = true;
				update_option( ZKV_Mailbox::OPT_HOLD, 'vault-gone|' . ( time() - 1 ), false );
				ZKV_Mailbox::poll();
			}
			return null;
		};
		ZKV_Mailbox::poll();
		$this->assertSame( array( 1, array( 'Prices', 'Paper 2', 'Paper 3' ) ), array( self::posted( 'Yes, at nine.' ), self::filed() ) );
	}

	/** An out-of-office message is no document, is told nobody, and starts nothing. */
	public function test_what_a_program_wrote_is_not_filed_and_not_answered(): void {
		$this->may = 'write';
		$this->letter( 1, self::by_a_program() );
		$this->letter( 2, array( 'subject' => 'Undelivered', 'from' => array( 'emailAddress' => array( 'address' => 'postmaster@example.com' ) ) ) );
		$this->letter( 3, array( 'subject' => '[private][transcript] Away' ) + self::by_a_program() );
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( 0, 3, array(), array() ), array( $got['stored'], $got['rejected'], self::filed(), $this->mails ) );
		$this->assertSame( array( 'Vault Rejected' ), array_values( array_unique( $this->moved ) ) );
		$this->letter( 4, array( 'subject' => 'Fwd: Automatic reply: Lamps' ) );   // a person passes one on
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
	}

	/** Emails whose answers come into the mailbox that is read by itself say that a program wrote them; no other email does. */
	public function test_the_sites_own_emails_say_so(): void {
		global $wpdb;
		$this->letter( 1 );
		ZKV_Mailbox::poll();
		$doc = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}zkv_documents ORDER BY id DESC LIMIT 1", ARRAY_A );
		ZKV_Email_Ingest::after_indexed( (int) $doc['id'], $doc );
		wp_mail( 'jordan@example.com', 'Your estimate', 'Here it is.', array( 'Reply-To: Alex Example <alex@example.com>' ) );
		wp_mail( 'jordan@example.com', 'New message', 'Answer this.', "From: Example <no-reply@example.com>\r\nReply-To: Example <documents+dm-abc@example.com>" );
		wp_mail( 'jordan@example.com', 'Own line', 'Hello.', array( 'Auto-Submitted: auto-notified' ) );
		$has = array_map( static function ( $m ) { return preg_match_all( '/^(?:Auto-Submitted: auto-generated|X-Auto-Response-Suppress: OOF, AutoReply)$/m', implode( "\n", (array) $m['headers'] ) ); }, $this->mails );
		$this->assertSame( array( 2, 0, 2, 0 ), $has, 'our answer about a document, and one that asks for an answer into the mailbox' );
		$this->assertContains( 'Reply-To: Example <documents+dm-abc@example.com>', $this->mails[2]['headers'] );
		$from = static function () { return 'documents@example.com'; };   // the site sends from the mailbox itself
		add_filter( 'wp_mail_from', $from, 99 );
		wp_mail( 'jordan@example.com', 'Filed', 'It is filed.' );
		remove_filter( 'wp_mail_from', $from, 99 );
		$this->assertContains( 'Auto-Submitted: auto-generated', $this->mails[4]['headers'] );
	}

	/** A mail service that takes only lines with X-: the email goes all the same, and the next ones without a refusal. */
	public function test_a_mail_service_that_refuses_the_line_costs_no_email(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'mailed' ), 10 );
		$went   = array();
		$strict = static function ( $pre, $m ) use ( &$went ) {
			if ( preg_grep( '/^Auto-Submitted/', (array) $m['headers'] ) ) {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', "The internet message header name 'Auto-Submitted' should start with 'x-' or 'X-'." ) );
				return false;
			}
			$went[] = array( $m['subject'], $m['headers'] );
			return true;
		};
		add_filter( 'pre_wp_mail', $strict, 10, 2 );
		$from = static function () { return 'documents@example.com'; };
		add_filter( 'wp_mail_from', $from, 99 );
		wp_mail( 'jordan@example.com', 'One', 'Hello.' );
		$this->assertTrue( wp_mail( 'jordan@example.com', 'Two', 'Hello.' ) );
		remove_filter( 'wp_mail_from', $from, 99 );
		remove_filter( 'pre_wp_mail', $strict, 10 );
		$this->assertSame( array( array( 'One', array( 'X-Auto-Response-Suppress: OOF, AutoReply' ) ), array( 'Two', array( 'X-Auto-Response-Suppress: OOF, AutoReply' ) ) ), $went );
		delete_transient( ZDZ_Mail_Address::NO_LINE );
	}

	/** Microsoft does not say for a while which files a letter has, or does not give one: the letter waits, and nothing says "filed". */
	public function test_a_letter_waits_for_its_files(): void {
		foreach ( array( 'write', 'read' ) as $i => $may ) {
			$this->may   = $may;
			$this->mails = array();
			$n           = 20 + 10 * $i;
			$this->letter( $n, array( 'hasAttachments' => true ) );
			$this->files[ 'L' . $n ] = array( 'prices.csv' => "lamp;2$n\n", 'more.csv' => "rug;4$n\n" );
			$this->letter( $n + 1 );
			$had        = self::filed();
			$this->hook = static function ( $how, $path ) use ( $n ) { return preg_match( "#/L$n/attachments\?#", $path ) ? 503 : null; };
			$got        = ZKV_Mailbox::poll();
			$this->assertSame( array( 1, 1, 0, 0 ), array( $got['stored'], $got['later'], $got['failed'], count( $this->mails ) ), $may );
			$this->assertStringContainsString( '1 email waits', ZKV_Mailbox::status()['last_result'] );
			$this->hook = static function ( $how, $path ) { return preg_match( '#/attachments/1/#', $path ) ? 503 : null; };
			$this->assertSame( 0, ZKV_Mailbox::poll()['later'], 'not in the same minute' );
			self::later( 300 );
			$this->assertSame( 1, ZKV_Mailbox::poll()['later'], $may );
			$this->hook  = null;
			$this->asked = array();
			self::later( 300 );
			$this->assertSame( 1, ZKV_Mailbox::poll()['stored'], $may );
			$this->assertEqualsCanonicalizing( array( 'Paper ' . ( $n + 1 ), 'Prices', 'More', 'Paper ' . $n ), array_slice( self::filed(), count( $had ) ), $may . ': all of it, once' );
			$this->assertSame( array(), $this->mails );
			$this->assertSame( array( 'GET /messages/L' . $n . '/attachments/1/$value' ), array_values( preg_grep( '#/attachments/#', $this->asked ) ), 'the file that came before is not fetched again' );
		}
	}

	/** They never come: after a day the person is told, and nothing says "filed" about what is not there. */
	public function test_files_that_never_come_are_said(): void {
		global $wpdb;
		$this->may = 'write';
		$this->letter( 1, array( 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'prices.csv' => "lamp;20\n" );
		$this->letter( 2, array( 'hasAttachments' => true ) );
		$this->files['L2'] = array( 'rugs.csv' => "rug;20\n", 'photo.gif' => 'x' );
		$this->hook = static function ( $how, $path ) { return preg_match( '#/L1/attachments\?|/L2/attachments/0/#', $path ) ? 503 : null; };
		for ( $n = 0; $n < 60 && $this->inbox; $n++ ) { ZKV_Mailbox::poll(); self::later( 3601 ); }
		$this->assertSame( 25, $n, 'once an hour, for a day' );
		$this->assertSame( array( 'L1' => 'Vault Failed', 'L2' => 'Vault Processed' ), $this->moved );
		$this->assertSame( array( 'Paper 2' ), self::filed() );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'Paper 1', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'not filed', $this->mails[0]['subject'] );
		$doc = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}zkv_documents ORDER BY id DESC LIMIT 1", ARRAY_A );
		ZKV_Email_Ingest::after_indexed( (int) $doc['id'], $doc );
		$this->assertStringContainsString( 'NOT filed: rugs.csv (Microsoft did not give it); photo.gif (file type .gif not allowed)', $this->mails[1]['message'] );
	}

	/** A letter that is refused: its sender is told why, once, and nobody else is. */
	public function test_a_refused_letter_is_told_once(): void {
		$this->letter( 1, array( 'subject' => '[private][transcript] Talk with the bank' ) );
		$this->letter( 2, array( 'subject' => 'photo', 'hasAttachments' => true, 'body' => array( 'contentType' => 'text', 'content' => '' ) ) );
		$this->files['L2'] = array( 'photo.gif' => 'x' );
		$this->letter( 3, array( 'subject' => 'Nothing', 'body' => array( 'contentType' => 'text', 'content' => ' ' ) ) );
		$this->letter( 4, array( 'subject' => '[private][transcript]', 'from' => array( 'emailAddress' => array( 'address' => 'nobody@example.org' ) ) ) );
		foreach ( range( 1, 3 ) as $look ) { ZKV_Mailbox::poll(); }
		$this->assertSame( array( 'alex@example.com' ), array_values( array_unique( array_column( $this->mails, 'to' ) ) ) );
		$this->assertCount( 3, $this->mails );
		$this->assertStringContainsString( 'Talk with the bank', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Send it again with one of the two', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'photo.gif', $this->mails[1]['message'] );
	}

	/** Whoever may not upload files nothing by email either, and is told why; whoever an administrator lets, does. */
	public function test_an_email_asks_the_permission_an_upload_asks(): void {
		$from = static function ( string $who ): array { return array( 'from' => array( 'emailAddress' => array( 'address' => $who, 'name' => 'x' ) ) ); };
		$jordan = self::factory()->user->create( array( 'role' => 'zdz_sales', 'user_email' => 'jordan@example.com' ) );   // no, as the role ships
		$casey  = self::factory()->user->create( array( 'role' => 'zdz_sales', 'user_email' => 'casey@example.com' ) );
		$riley  = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'riley@example.com' ) );
		update_user_meta( $casey, 'zdz_data_permissions', array( 'upload_to_knowledge_vault' => 'allow' ) );
		update_user_meta( $riley, 'zdz_data_permissions', array( 'upload_to_knowledge_vault' => 'deny' ) );
		ZDZ_Data_Permissions::flush_cache();
		$this->letter( 1, $from( 'jordan@example.com' ) + array( 'subject' => 'Price list', 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'prices.csv' => 'Lamp, 12' );
		$this->letter( 2, $from( 'casey@example.com' ) );
		$this->letter( 3, $from( 'riley@example.com' ) );
		$this->letter( 4, $from( 'nobody@example.org' ) );
		$this->letter( 5, $from( 'jordan@example.com' ) + self::by_a_program() );
		foreach ( range( 1, 3 ) as $look ) { ZKV_Mailbox::poll(); }
		$this->assertSame( array( (string) $casey ), $GLOBALS['wpdb']->get_col( "SELECT uploaded_by FROM {$GLOBALS['wpdb']->prefix}zkv_documents WHERE source_type LIKE 'email%'" ) );
		$this->assertSame( array( 'jordan@example.com', 'riley@example.com' ), array_column( $this->mails, 'to' ), 'told once; not the stranger, and not a program' );
		$this->assertStringContainsString( 'Your email "Price list" was not filed in the Knowledge Vault.', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Your account may not add documents to Knowledge. An administrator can change that.', $this->mails[0]['message'] );
	}

	/** The list of letters is bounded, and one that it may have forgotten is not looked for behind the place. */
	public function test_the_list_is_bounded(): void {
		$l = array( 'floor' => 0, 'l' => array() );
		foreach ( range( 1, ZKV_Mailbox::MAX_LETTERS ) as $n ) { $l['l'][ substr( md5( 'x' . $n ), 0, 16 ) ] = 'd' . ( 1796000000 + 60 * $n ); }
		update_option( ZKV_Mailbox::OPT_LETTERS, array( 'documents@example.com' => $l + array( 'start' => 1, 'began' => 1 ) ), false );
		foreach ( array( 2000, 2001 ) as $n ) { $this->letter( $n ); }
		ZKV_Mailbox::poll();
		$kept = get_option( ZKV_Mailbox::OPT_LETTERS )['documents@example.com'];
		$this->assertSame( array( ZKV_Mailbox::MAX_LETTERS, 1796000000 + 120 ), array( count( $kept['l'] ), $kept['floor'] ) );
		$this->letter( 1 );    // it may have been handled long ago
		$this->letter( 3 );    // this one was not
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( self::papers( 3, 3 ), array_slice( self::filed(), 2 ) );
	}

	/** Another mailbox is read from its own beginning. */
	public function test_another_mailbox_has_a_place_of_its_own(): void {
		$this->letter( 50 );
		ZKV_Mailbox::poll();
		ZKV_Mailbox::update_config( array( 'mailbox' => 'papers@example.com' ) );
		$this->assertFalse( ZKV_Email_Ingest::is_reading(), 'it has not been looked at yet' );
		$this->assertSame( array(), ZKV_Mailbox::get_state()['folders'] );
		$this->hook = static function () { return 404; };   // a wrong address, saved for an hour
		$this->assertFalse( ZKV_Mailbox::poll()['ran'] );
		$this->hook = null;
		$this->assertArrayNotHasKey( 'papers@example.com', get_option( ZKV_Mailbox::OPT_LETTERS ), 'no list of it is kept' );
		ZKV_Mailbox::update_config( array( 'mailbox' => 'documents@example.com' ) );
		$this->letter( 51 );
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'], 'its list is still there' );
		$this->assertSame( array( 'Paper 50', 'Paper 51' ), self::filed() );
	}

	/** A right address: its list is kept from the first look on that it answers, also when there is nothing in it. */
	public function test_the_list_of_another_mailbox_begins_when_it_answers(): void {
		self::begins();
		ZKV_Mailbox::poll();
		$all = get_option( ZKV_Mailbox::OPT_LETTERS );
		ZKV_Mailbox::update_config( array( 'mailbox' => 'papers@example.com' ) );
		add_filter( 'pre_http_request', $empty = static function ( $pre, $args, $url ) {
			return false !== strpos( $url, 'papers%40example.com' ) ? array( 'headers' => array(), 'body' => '{"value":[]}', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null ) : $pre;
		}, 5, 3 );
		$this->assertTrue( ZKV_Mailbox::poll()['ran'] );
		remove_filter( 'pre_http_request', $empty, 5 );
		$now = get_option( ZKV_Mailbox::OPT_LETTERS );
		$this->assertSame( $all['documents@example.com']['start'], $now['documents@example.com']['start'] );
		$this->assertEqualsWithDelta( time() - HOUR_IN_SECONDS, $now['papers@example.com']['start'], 5 );
	}

	/** Why a letter could not be taken in stands on the settings page, without anybody's address. */
	public function test_no_address_stands_on_the_settings_page(): void {
		$this->letter( 1, array( 'subject' => 'Rent of 12 Harbour Lane' ) );
		$this->hook = static function ( $how, $path ) { if ( preg_match( '#/attachments#', $path ) ) { throw new RuntimeException( 'No mailbox <kay@example.org> here' ); } return null; };
		$this->assertSame( 1, ZKV_Mailbox::poll()['failed'] );
		$t = ZKV_Mailbox::status()['troubles'];
		$this->assertSame( array( 1, 0, strtotime( $this->inbox['L1']['receivedDateTime'] ), 'No mailbox <(an address)> here' ), array( count( $t ), $t[0][1], $t[0][2], $t[0][3] ) );
		$this->assertStringContainsString( 'Something went wrong on the server', $this->mails[0]['message'], 'its sender knows' );
	}

	/** What another app is told: is a letter that is sent now read? */
	public function test_other_apps_are_told_whether_it_is_really_read(): void {
		$this->assertFalse( ZKV_Email_Ingest::is_reading(), 'never looked' );
		ZKV_Mailbox::poll();
		$this->assertTrue( ZKV_Email_Ingest::is_reading(), 'an empty mailbox, read a moment ago' );
		$this->letter( 1 );
		ZKV_Mailbox::poll();
		$this->assertTrue( ZKV_Email_Ingest::is_reading(), 'with a permission to read alone' );
		$state = ZKV_Mailbox::get_state();
		update_option( ZKV_Mailbox::OPT_STATE, array( 'ok_at' => time() - 3601 ) + $state, false );
		$this->assertFalse( ZKV_Email_Ingest::is_reading(), 'over an hour ago' );
		update_option( ZKV_Mailbox::OPT_STATE, array( 'last_result' => 'ERROR: invalid client' ) + $state, false );
		$this->assertFalse( ZKV_Email_Ingest::is_reading(), 'the last look failed' );
		update_option( ZKV_Mailbox::OPT_STATE, $state, false );
		ZKV_Mailbox::update_config( array( 'enabled' => false ) );
		$this->assertFalse( ZKV_Email_Ingest::is_reading(), 'switched off' );
	}

	/** Another reader of the same mailbox (Messages, while this one is off) keeps a place of its own. */
	public function test_a_reader_with_its_own_place(): void {
		foreach ( range( 1, 14 ) as $n ) { $this->letter( $n ); }
		$place = array();
		$seen  = array();
		foreach ( range( 1, 3 ) as $look ) {
			$list = ZKV_Mailbox::list_after( $place );
			$this->assertTrue( $list['ok'] );
			foreach ( $list['messages'] as $m ) {
				$seen[] = $m['subject'];
				$place  = ZKV_Mailbox::pass( $place, $m );
			}
		}
		$this->assertSame( self::papers( 1, 14 ), $seen );
		$this->assertSame( self::papers( 1, 10 ), array_column( ZKV_Mailbox::list_unread()['messages'], 'subject' ) );
	}

	private static function when( int $ago ): array { return array( 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - $ago ) ); }

	private static function row_of( string $title ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE title = %s ORDER BY id DESC LIMIT 1", $title ), ARRAY_A );
	}

	/** The indexer has read a document, or could not. */
	private static function was_read( string $title, string $note = '', string $error = '' ): void {
		global $wpdb;
		$doc = self::row_of( $title );
		$wpdb->update( $wpdb->prefix . 'zkv_documents', array( 'status' => '' !== $error ? 'failed' : 'indexed', 'processing_error' => $note ?: ( $error ?: null ) ), array( 'id' => $doc['id'] ) );
		if ( '' !== $error ) { ZKV_Email_Ingest::after_failed( (int) $doc['id'], $doc, $error ); } else { ZKV_Email_Ingest::after_indexed( (int) $doc['id'], $doc ); }
	}

	/** Somebody opens a letter in that mailbox before this site looks: it is filed all the same. What was opened before the list began was their own business. */
	public function test_a_letter_that_somebody_opened_is_filed(): void {
		self::begins();
		$this->letter( 1, array( 'isRead' => true, 'subject' => 'Opened before' ) + self::when( 600 ) );
		$this->letter( 2, self::when( 500 ) );
		ZKV_Mailbox::poll();
		$this->letter( 3, array( 'isRead' => true, 'subject' => 'Opened after' ) + self::when( -5 ) );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'Paper 2', 'Opened after' ), self::filed() );
		// switched off for two days: what somebody opened in that time stays theirs, the rest is filed; also when the first look after it fails
		$all = get_option( ZKV_Mailbox::OPT_LETTERS );
		foreach ( array( 'start', 'began' ) as $k ) { $all['documents@example.com'][ $k ] -= 4 * DAY_IN_SECONDS; }
		update_option( ZKV_Mailbox::OPT_LETTERS, $all, false );
		ZKV_Mailbox::update_config( array( 'enabled' => false ) );
		self::later( 2 * DAY_IN_SECONDS );
		$this->letter( 4, array( 'isRead' => true ) + self::when( DAY_IN_SECONDS ) );
		$this->letter( 5, self::when( DAY_IN_SECONDS - 60 ) );
		ZKV_Mailbox::poll( true );   // somebody presses "Check Mailbox Now" while it is off
		$this->assertSame( array( 'Paper 2', 'Opened after', 'Paper 5' ), self::filed() );
		self::later( 2 * DAY_IN_SECONDS );
		$this->letter( 6, array( 'isRead' => true ) + self::when( DAY_IN_SECONDS - 120 ) );
		ZKV_Mailbox::update_config( array( 'enabled' => true ) );
		$this->hook = static function () { return 503; };
		ZKV_Mailbox::poll();
		$this->hook = null;
		$this->letter( 7, array( 'isRead' => true ) + self::when( -8 ) );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'Paper 2', 'Opened after', 'Paper 5', 'Paper 7' ), self::filed() );
	}

	/** The background jobs stand still for days, or somebody types another address for ten minutes: that is not "off", and what was opened meanwhile is filed. */
	public function test_a_reader_that_stands_still_is_not_switched_off(): void {
		self::begins();
		ZKV_Mailbox::poll();
		$all = get_option( ZKV_Mailbox::OPT_LETTERS );
		foreach ( array( 'start', 'began' ) as $k ) { $all['documents@example.com'][ $k ] -= 9 * DAY_IN_SECONDS; }
		update_option( ZKV_Mailbox::OPT_LETTERS, $all, false );
		update_option( ZKV_Mailbox::OPT_STATE, array( 'last_poll' => gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ) ) + get_option( ZKV_Mailbox::OPT_STATE ), false );
		$this->letter( 1, array( 'isRead' => true ) + self::when( 2 * DAY_IN_SECONDS ) );
		ZKV_Mailbox::poll();
		ZKV_Mailbox::update_config( array( 'mailbox' => 'docments@example.com' ) );
		$this->hook = static function () { return 404; };
		ZKV_Mailbox::poll();
		$this->hook = null;
		$this->letter( 2, array( 'isRead' => true ) + self::when( 5 ) );
		ZKV_Mailbox::update_config( array( 'mailbox' => 'documents@example.com' ) );
		$this->assertSame( '', ZKV_Mailbox::status()['last_result'], 'nothing is said about it before it is looked at' );
		ZKV_Mailbox::poll();
		$this->assertSame( self::papers( 1, 2 ), self::filed() );
	}

	/** Email-In is switched on, and Microsoft lets this site in four hours later: what came in since is filed, not asked about. */
	public function test_the_list_begins_when_the_reader_is_switched_on(): void {
		self::begins();
		ZKV_Mailbox::update_config( array( 'enabled' => false ) );
		ZKV_Mailbox::update_config( array( 'enabled' => true ) );
		update_option( ZKV_Mailbox::OPT_STATE, array( 'on_at' => time() - 4 * HOUR_IN_SECONDS ) + get_option( ZKV_Mailbox::OPT_STATE ), false );
		$this->letter( 1, self::when( 3 * HOUR_IN_SECONDS ) );
		$this->letter( 2, self::when( 6 * HOUR_IN_SECONDS ) );
		ZKV_Mailbox::poll();
		$this->assertSame( array( array( 'Paper 1' ), 1 ), array( self::filed(), ZKV_Mailbox::older()['n'] ) );
	}

	/** The mark of an answer to a message, written as codes or with a tag in the middle, and damaged: still no document. */
	public function test_an_answer_is_known_by_a_mark_that_was_rewritten(): void {
		foreach ( array( 'Yes.&#91;&#91;zim-dm:21-2-3.dam', 'Yes.<br>[[zim<span>-dm:</span>21-2-3.dam', 'Yes. [[zim-dm:21' ) as $n => $words ) {
			$this->assertTrue( ZKV_Email_Ingest::is_answer( array( 'body' => array( 'contentType' => 'html', 'content' => $words ) ) ), $words );
		}
		$this->assertFalse( ZKV_Email_Ingest::is_answer( array( 'subject' => 'zim-dm', 'body' => array( 'contentType' => 'html', 'content' => 'The [zim-dm] thing' ) ) ) );
	}

	/** What lay in the mailbox before the list began is counted and asked about; nothing of it is filed without a word, and an old answer never. */
	public function test_nothing_old_is_filed_without_a_word(): void {
		self::begins();
		foreach ( range( 1, 14 ) as $n ) { $this->letter( $n, self::when( 40 * DAY_IN_SECONDS - 60 * $n ) ); }
		$this->letter( 15, array( 'from' => array( 'emailAddress' => array( 'address' => 'nobody@example.org' ) ) ) + self::when( 9 * DAY_IN_SECONDS ) );
		$this->letter( 16, array( 'isRead' => true ) + self::when( 9 * DAY_IN_SECONDS ) );
		$this->answer( 17, 'From the summer.' );
		$this->inbox['L17']['receivedDateTime'] = self::when( 9 * DAY_IN_SECONDS )['receivedDateTime'];
		$this->letter( 18, self::when( 60 ) );
		$this->page = 6;   // Microsoft may hand out any list in pages
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'], 'the new one' );
		$old = ZKV_Mailbox::older();
		$this->assertSame( array( 14, false, 1, false ), array( $old['n'], $old['more'], $old['answers'], $old['filing'] ) );
		$this->assertSame( array( strtotime( $this->inbox['L1']['receivedDateTime'] ), strtotime( $this->inbox['L14']['receivedDateTime'] ) ), array( $old['first'], $old['last'] ) );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'Paper 18' ), self::filed(), 'it waits for a word' );

		ZKV_Mailbox::answer_older( true );
		$this->letter( 19, self::when( 30 ) );
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( 10, 'Paper 19' ), array( $got['stored'], self::filed()[1] ), 'ten at a look, the new one first' );
		$this->assertSame( array( 5, true ), array( ZKV_Mailbox::older()['n'], ZKV_Mailbox::older()['filing'] ) );
		$this->hook = static function ( $how, $path ) { if ( preg_match( '#^/messages/L11\?#', $path ) ) { ZKV_Mailbox::answer_older( false ); } return null; };
		$this->assertSame( 2, ZKV_Mailbox::poll()['stored'], 'somebody says "leave the rest" while they are being filed' );
		$this->hook = null;
		$this->assertSame( 0, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( 0, ZKV_Mailbox::older()['n'] );
		ZKV_Mailbox::answer_older( true );
		ZKV_Mailbox::poll();
		ZKV_Mailbox::poll();
		$this->assertCount( 16, self::filed() );
		$this->assertSame( array( 0, 0 ), array( self::posted( 'From the summer.' ), ZKV_Mailbox::older()['n'] ) );
		$this->assertSame( array(), $this->mails, 'nobody is told about any of the others' );
	}

	/**
	 * "File them" is a word about those that were counted. They are handled once, also when a thousand newer letters have pushed
	 * them out of the list; and one that turns up later is asked about.
	 */
	public function test_the_older_ones_are_handled_once_and_the_word_ends_with_them(): void {
		global $wpdb;
		self::begins();
		foreach ( range( 1, 3 ) as $n ) { $this->letter( $n, self::when( 40 * DAY_IN_SECONDS - 60 * $n ) ); }
		$this->letter( 4, array( 'subject' => '[private][transcript] Talk' ) + self::when( 39 * DAY_IN_SECONDS ) );   // refused
		$this->letter( 5, array( 'subject' => 'Read long ago', 'isRead' => true ) + self::when( 38 * DAY_IN_SECONDS ) );
		ZKV_Mailbox::poll();
		ZKV_Mailbox::answer_older( true );
		ZKV_Mailbox::poll();
		$this->assertSame( array( self::papers( 1, 3 ), 1, 0, false ), array( self::filed(), count( $this->mails ), ZKV_Mailbox::older()['n'], ZKV_Mailbox::older()['filing'] ), 'the word is used up' );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}zkv_documents WHERE title = 'Paper 1'" ); // phpcs:ignore WordPress.DB -- somebody deletes one
		$all = get_option( ZKV_Mailbox::OPT_LETTERS );
		foreach ( range( 1, ZKV_Mailbox::MAX_LETTERS ) as $i ) { $all['documents@example.com']['l'][ substr( md5( "new$i" ), 0, 16 ) ] = 'd' . ( time() - 2000 + $i ); }
		update_option( ZKV_Mailbox::OPT_LETTERS, $all, false );
		$next = function (): void {   // a day later it is counted again
			update_option( ZKV_Mailbox::OPT_OLDER, array( 'counted' => time() - 2 * DAY_IN_SECONDS ) + get_option( ZKV_Mailbox::OPT_OLDER ), false );
			ZKV_Mailbox::poll();
			ZKV_Mailbox::poll();
		};
		$this->letter( 20 , self::when( -5 ) );
		$next();
		$this->assertSame( array( array( 'Paper 2', 'Paper 3', 'Paper 20' ), 1, 0 ), array( self::filed(), count( $this->mails ), ZKV_Mailbox::older()['n'] ), 'not again' );
		$this->inbox['L5']['isRead'] = false;
		$next();
		$this->assertSame( array( 3, 1, false ), array( count( self::filed() ), ZKV_Mailbox::older()['n'], ZKV_Mailbox::older()['filing'] ), 'this one waits for a word of its own' );
		ZKV_Mailbox::answer_older( true );
		ZKV_Mailbox::poll();
		$this->assertContains( 'Read long ago', self::filed() );
	}

	/** Off for an hour, or another address: and then Microsoft lets nobody in for more than a day. What was opened meanwhile is filed all the same. */
	public function test_a_long_failure_after_a_switch_loses_nothing(): void {
		foreach ( array( 'documents@example.com', 'old@example.com' ) as $n => $box ) {
			self::begins();
			$this->inbox = array();
			ZKV_Mailbox::update_config( array( 'mailbox' => $box, 'enabled' => true ) );
			ZKV_Mailbox::poll();
			ZKV_Mailbox::update_config( array( 'enabled' => false ) );
			self::later( HOUR_IN_SECONDS );
			ZKV_Mailbox::update_config( array( 'mailbox' => 'documents@example.com', 'enabled' => true ) );
			update_option( ZKV_Mailbox::OPT_STATE, array( 'on_at' => time() - 30 * HOUR_IN_SECONDS ) + get_option( ZKV_Mailbox::OPT_STATE ), false );
			$all = get_option( ZKV_Mailbox::OPT_LETTERS );
			foreach ( array( 'start', 'began', 'away' ) as $k ) { if ( ! empty( $all['documents@example.com'][ $k ] ) ) { $all['documents@example.com'][ $k ] -= 30 * HOUR_IN_SECONDS; } }
			update_option( ZKV_Mailbox::OPT_LETTERS, $all, false );
			$this->hook = static function () { return 503; };
			ZKV_Mailbox::poll();
			ZKV_Mailbox::poll();
			$this->hook = null;
			$this->letter( 10 * $n + 1, array( 'isRead' => true ) + self::when( 20 * HOUR_IN_SECONDS ) );
			$this->letter( 10 * $n + 2, self::when( 19 * HOUR_IN_SECONDS ) );
			$had = self::filed();
			ZKV_Mailbox::poll();
			$this->assertSame( self::papers( 10 * $n + 1, 10 * $n + 2 ), array_values( array_diff( self::filed(), $had ) ), $box );
		}
	}

	/** Microsoft gives lists for a day, and not one letter, in a mailbox where hardly any comes: that stays said until it gives one again. */
	public function test_a_quiet_mailbox_without_letters_is_not_well_after_a_day(): void {
		$this->letter( 1 );
		$this->hook = static function ( $how, $path ) { return preg_match( '#^/messages/#', $path ) ? 403 : null; };
		foreach ( range( 1, 12 ) as $n ) { ZKV_Mailbox::poll(); self::later( 5 * HOUR_IN_SECONDS ); }
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'done', false, false ), array( ZKV_Mailbox::letter_state( array( 'internetMessageId' => '<1@example.com>' ) ), ZKV_Mailbox::is_reading(), ZIM_Email_Reply::mailbox_is_read() ) );
		$this->assertStringStartsWith( 'ERROR: Microsoft gives the list of the emails, but not the emails.', ZKV_Mailbox::status()['last_result'] );
		$this->hook = null;
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'No new mail.', true ), array( ZKV_Mailbox::status()['last_result'], ZKV_Mailbox::is_reading() ), 'it looks at one it knows' );
	}

	/** An answer that could not be placed goes into its own folder also when the mailbox takes the change only at the next look. */
	public function test_an_unplaced_answer_goes_into_its_folder_later_too(): void {
		$this->may = 'busy';
		$this->letter( 1, array( 'subject' => 'Re: New message', 'body' => array( 'contentType' => 'text', 'content' => "Yes.\n[[zim-dm:21-2-3.aaaaaaaaaaaaaaaaaaaa]]" ) ) );
		ZKV_Mailbox::poll();
		$this->may = 'write';
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'L1' => ZIM_Email_Reply::FOLDER_FAILED ), $this->moved );
	}

	/** Two files of one name and one size: when one of them comes later, and they are listed the other way round, both are there. */
	public function test_two_files_of_one_name_in_any_order(): void {
		$this->letter( 1, array( 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'one' => 'first', 'two' => 'other' );
		$is                = static function ( string $id ): array { return array( 'name' => 'scan.txt', 'id' => $id ); };
		$this->looks['L1'] = array( 'one' => $is( '0' ), 'two' => $is( '1' ) );
		$this->hook        = static function ( $how, $path ) { return preg_match( '#/attachments/1/#', $path ) ? 503 : null; };
		ZKV_Mailbox::poll();
		$turn       = function ( $answer, $args, $url ) {
			if ( ! is_array( $answer ) || false === strpos( $url, '/L1/attachments?' ) ) { return $answer; }
			$list = json_decode( $answer['body'], true );
			return array( 'body' => (string) wp_json_encode( array( 'value' => array_reverse( $list['value'] ) ) ) ) + $answer;
		};
		$this->hook = null;
		add_filter( 'pre_http_request', $turn, 20, 3 );
		self::later( 300 );
		ZKV_Mailbox::poll();
		remove_filter( 'pre_http_request', $turn, 20 );
		$has = array_map( 'file_get_contents', array_filter( (array) glob( ZKV_VAULT_DIR . '/*.txt' ), static function ( $f ) { return filemtime( $f ) >= time() - 60; } ) );
		$this->assertEqualsCanonicalizing( array( 'first', 'other' ), array_values( array_intersect( $has, array( 'first', 'other' ) ) ) );
	}

	/** The recording of a talk from both who were in it: the second is told that it is there, and closed to them, not that they have it. */
	public function test_somebody_elses_private_transcript_is_not_called_known(): void {
		self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'sam@example.com' ) );
		$this->letter( 1, array( 'subject' => '[transcript] Talk', 'hasAttachments' => true, 'from' => array( 'emailAddress' => array( 'address' => 'sam@example.com', 'name' => 'Sam' ) ) ) );
		$this->letter( 2, array( 'subject' => '[transcript] Our talk', 'hasAttachments' => true ) );
		$this->files['L1'] = $this->files['L2'] = array( 'talk.txt' => 'Alex: hello Sam' );
		ZKV_Mailbox::poll();
		$notes = implode( ' ', array_merge( ...array_values( array_column( array_filter( get_option( ZKV_Email_Ingest::NOTIFY_OPT ), static function ( $q ) { return 'alex@example.com' === $q['to'] && isset( $q['notes'] ); } ), 'notes' ) ) ) );
		$this->assertStringContainsString( 'Not filed: talk.txt. It is in the Vault already, but not open to everybody.', $notes );
		$this->assertStringNotContainsString( 'so not filed again', $notes );
	}

	/** Email-In read the mailbox for months. Switched off, Messages goes on where it stopped, and not where it stopped itself before that. */
	public function test_messages_goes_on_where_email_in_stopped(): void {
		foreach ( range( 1, 25 ) as $n ) { $this->letter( $n, self::when( 9 * DAY_IN_SECONDS - 3600 * $n ) ); }
		update_option( 'zim_email_reply_self_place', array( 'place' => array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 * DAY_IN_SECONDS ), 'ids' => array() ), 'at' => time() - 50 * DAY_IN_SECONDS ), false );
		foreach ( range( 1, 3 ) as $n ) { ZKV_Mailbox::poll(); }
		$this->assertSame( strtotime( $this->inbox['L25']['receivedDateTime'] ), ZKV_Mailbox::handled_to() );
		ZKV_Mailbox::update_config( array( 'enabled' => false ) );
		$this->answer( 30, 'At nine.' );
		$this->inbox['L30']['receivedDateTime'] = self::when( 60 )['receivedDateTime'];
		delete_option( 'zim_email_reply_last_self_poll' );
		ZIM_Email_Reply::self_poll();
		$this->assertSame( 1, self::posted( 'At nine.' ), 'at the first look' );
		$l = get_option( ZKV_Mailbox::OPT_LETTERS );
		$l['documents@example.com']['l']['waits'] = array( 'id' => 'L3', 't' => 500, 'x' => 0, 's' => 0 );
		update_option( ZKV_Mailbox::OPT_LETTERS, $l, false );
		$this->assertSame( 499, ZKV_Mailbox::handled_to(), 'one that waits is not handled' );
		delete_option( ZKV_Mailbox::OPT_LETTERS );
		$this->assertSame( 0, ZKV_Mailbox::handled_to() );
	}

	/** An old answer that only its words give away is left where it is, and that is said on the settings page. */
	public function test_an_old_answer_known_by_its_words_is_left(): void {
		self::begins();
		$this->letter( 1, array( 'body' => array( 'contentType' => 'text', 'content' => "Yes.\n[[zim-dm:21-2-3.aaaaaaaaaaaaaaaaaaaa]]" ) ) + self::when( 9 * DAY_IN_SECONDS ) );
		ZKV_Mailbox::poll();
		$this->assertSame( 1, ZKV_Mailbox::older()['n'] );
		ZKV_Mailbox::answer_older( true );
		$this->assertSame( 1, ZKV_Mailbox::poll()['left'] );
		$this->assertSame( array( array(), 0, array() ), array( self::filed(), ZKV_Mailbox::older()['n'], $this->mails ) );
		$this->assertStringContainsString( 'as if written today', ZKV_Mailbox::status()['troubles'][0][3] );
	}

	/** A dozen letters that Microsoft does not give: the new ones behind them are filed, and theirs is not the last word before a day is over. */
	public function test_letters_that_wait_hold_up_nobody(): void {
		foreach ( range( 1, 12 ) as $n ) { $this->letter( $n, array( 'hasAttachments' => true ) ); }
		$this->hook = static function ( $how, $path ) { return preg_match( '#/L(?:[1-9]|1[0-2])/attachments\?#', $path ) ? 503 : null; };
		ZKV_Mailbox::poll();
		foreach ( range( 21, 25 ) as $n ) { $this->letter( $n ); }
		ZKV_Mailbox::poll();
		$this->assertSame( self::papers( 21, 25 ), self::filed() );
		// ... and when it does not give letters at all
		self::later( 300 );
		$this->hook = static function ( $how, $path ) { return preg_match( '#^/messages/#', $path ) ? 503 : null; };
		$this->letter( 26 );
		$this->letter( 27 );
		$this->letter( 28 );
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( false, 2 ), array( $got['ran'], $got['lost'] ), 'two are enough to know' );
		$this->assertStringStartsWith( 'ERROR: ', ZKV_Mailbox::status()['last_result'] );
		foreach ( range( 1, 3 ) as $n ) { self::later( 9 * HOUR_IN_SECONDS ); ZKV_Mailbox::poll(); }
		$this->assertSame( array(), ZKV_Mailbox::status()['troubles'], 'a day, but asked for four times: a day without Microsoft is none' );
		$this->hook = null;
		foreach ( range( 1, 3 ) as $n ) { self::later( HOUR_IN_SECONDS ); ZKV_Mailbox::poll(); }
		$this->assertEqualsCanonicalizing( array_merge( self::papers( 1, 12 ), self::papers( 21, 28 ) ), self::filed() );
		$this->assertSame( array(), $this->mails );
	}

	/** Microsoft gives the list for hours, and not one letter: that is said each time, and Messages promises no answer. One bad letter among good ones is not that. */
	public function test_a_list_without_letters_is_no_reading(): void {
		$this->letter( 1 );
		$this->hook = static function ( $how, $path ) { return preg_match( '#^/messages/L1\?#', $path ) ? 403 : null; };
		foreach ( range( 1, 6 ) as $n ) {
			ZKV_Mailbox::poll();
			$this->assertStringStartsWith( 'ERROR: Microsoft gives the list of the emails, but not the emails.', ZKV_Mailbox::status()['last_result'], "look $n" );
			$this->assertSame( array( false, false ), array( ZKV_Mailbox::is_reading(), ZIM_Email_Reply::mailbox_is_read() ) );
			self::later( 300 );
		}
		$this->letter( 2 );
		ZKV_Mailbox::poll();
		$this->assertTrue( ZKV_Mailbox::is_reading(), 'the next one comes' );
		self::later( 300 );
		ZKV_Mailbox::poll();
		$this->assertTrue( ZKV_Mailbox::is_reading(), 'so the first one is a trouble of its own' );
		$this->assertSame( 'No new mail. 1 email waits and is tried again.', ZKV_Mailbox::status()['last_result'] );
	}

	/** Letters that stand in the list, and answer "not found": they hold up nobody, and after a day it is said. One that was really taken away is forgotten. */
	public function test_letters_that_are_listed_and_not_found(): void {
		foreach ( range( 1, 11 ) as $n ) { $this->letter( $n ); }
		$this->hook = static function ( $how, $path ) { return preg_match( '#^/messages/L([1-9]|10)\?#', $path ) ? 404 : null; };
		ZKV_Mailbox::poll();
		ZKV_Mailbox::poll();
		foreach ( range( 1, 8 ) as $n ) { self::later( 300 ); ZKV_Mailbox::poll(); }
		$this->assertSame( array( 'Paper 11' ), self::filed() );
		unset( $this->inbox['L1'] );
		self::later( HOUR_IN_SECONDS );
		foreach ( range( 1, 10 ) as $n ) { ZKV_Mailbox::poll(); }
		$this->assertSame( '', ZKV_Mailbox::letter_state( array( 'internetMessageId' => '<1@example.com>' ) ), 'it is gone' );
		foreach ( range( 1, 30 ) as $n ) { self::later( 9 * HOUR_IN_SECONDS ); ZKV_Mailbox::poll(); }
		$this->assertCount( 5, ZKV_Mailbox::status()['troubles'] );
		$this->assertStringContainsString( 'Given up after a day. Microsoft did not give the letter', ZKV_Mailbox::status()['troubles'][0][3] );
		$this->assertSame( 'No new mail.', ZKV_Mailbox::status()['last_result'] );
	}

	/** A letter over which the server stopped is moved out of the Inbox and back: what it made knows it, and nothing is there twice. */
	public function test_a_letter_that_was_begun_moves_away_and_comes_back(): void {
		global $wpdb;
		$this->letter( 1, array( 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'prices.csv' => "lamp;20\n" );
		$this->stops_at( '/INSERT INTO .*zkv_access_log/' );
		$had = $this->inbox['L1'];
		unset( $this->inbox['L1'] );
		ZKV_Mailbox::poll();
		$this->inbox['L9'] = array( 'id' => 'L9' ) + $had;
		$this->files['L9'] = $this->files['L1'];
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( array( 'Prices', 'Paper 1' ), self::filed() );
		$this->assertSame( array(), $this->mails, 'and nobody hears "already filed"' );
	}

	/** After three stops Microsoft does not give even the letter's head just then: its sender is told a little later. */
	public function test_giving_up_waits_for_the_name_of_the_sender(): void {
		$this->letter( 1 );
		foreach ( range( 1, 3 ) as $n ) { ZKV_Mailbox::letter_begin( $this->inbox['L1'], 'document' ); }
		$this->hook = static function ( $how, $path ) { return preg_match( '#^/messages/L1\?#', $path ) ? 503 : null; };
		ZKV_Mailbox::poll();
		$this->hook = null;
		self::later( 300 );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 1, array() ), array( count( $this->mails ), self::filed() ) );
		$this->assertStringContainsString( 'The server stopped each time', $this->mails[0]['message'] );
	}

	/** An older letter that somebody takes out of Junk after the others were counted is asked about too, a day later at most. */
	public function test_an_older_letter_that_comes_after_the_count(): void {
		self::begins();
		ZKV_Mailbox::poll();
		$this->letter( 1, self::when( 5 * HOUR_IN_SECONDS ) );
		ZKV_Mailbox::poll();
		update_option( ZKV_Mailbox::OPT_OLDER, array( 'counted' => time() - DAY_IN_SECONDS - 5 ) + get_option( ZKV_Mailbox::OPT_OLDER ), false );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 1, array() ), array( ZKV_Mailbox::older()['n'], self::filed() ) );
	}

	/** A letter that waits is asked for at the next looks, then once an hour. */
	public function test_how_often_a_letter_is_asked_for(): void {
		$this->letter( 1 );
		$this->hook = static function ( $how, $path ) { return preg_match( '#^/messages/#', $path ) ? 503 : null; };
		$asked      = array();
		foreach ( array( 0, 300, 300, 300, 3000, 300, 3400 ) as $wait ) {
			self::later( $wait );
			$this->asked = array();
			ZKV_Mailbox::poll();
			$asked[] = count( preg_grep( '#^GET /messages/#', $this->asked ) );
		}
		$this->assertSame( array( 1, 1, 1, 0, 0, 1, 0 ), $asked );
	}

	/** Other jobs of the same request had taken the time: that is no look, and Messages must know. */
	public function test_a_look_without_time_says_so(): void {
		$short = static function () { return 5; };
		add_filter( 'zkv_mail_look_seconds', $short );
		$this->letter( 1 );
		$this->hook = static function () { sleep( 1 ); return null; };
		$got        = ZKV_Mailbox::poll();
		$this->assertSame( array( false, 0 ), array( $got['ran'], $got['stored'] ) );
		$this->assertStringContainsString( 'mail waits', ZKV_Mailbox::status()['last_result'] );
		$this->assertFalse( ZKV_Email_Ingest::is_reading() );
		remove_filter( 'zkv_mail_look_seconds', $short );
		$this->hook = null;
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
	}

	/** A letter that failed, was marked as read, and could not be moved: it is not taken for a new one, and its sender is told once. */
	public function test_a_failed_letter_that_stays_is_not_begun_anew(): void {
		$this->may = 'mark';
		$this->letter( 1, self::when( -5 ) );
		foreach ( range( 1, 3 ) as $n ) { ZKV_Mailbox::letter_begin( $this->inbox['L1'], 'document' ); }
		foreach ( range( 1, 4 ) as $n ) { ZKV_Mailbox::poll(); self::later( 3601 ); }
		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( array( true ), array() ), array( array_column( $this->inbox, 'isRead' ), self::filed() ) );
	}

	/** What comes with a letter: which of it is a file, what kind it is, and that its sender hears of the rest. */
	public function test_what_comes_with_a_letter(): void {
		$this->letter( 1 );   // Microsoft says that it has no files: it does not count what stands inside the text
		$this->files['L1'] = array( 'photo.jpg' => str_repeat( 'x', 60000 ), 'logo.png' => 'small', 'offer.pdf' => '%PDF-1', 'page.txt' => '<script>1</script>', 'mail.eml' => 'm', 'where.url' => 'l', 'fun.gif' => 'g', 'README' => 'r', 'ATT0001.txt' => 'behind the photo' );
		$this->looks['L1'] = array(
			'photo.jpg'   => array( 'isInline' => true, 'contentType' => 'image/jpeg' ),
			'logo.png'    => array( 'isInline' => true, 'contentType' => 'image/png' ),
			'offer.pdf'   => array( 'isInline' => true, 'contentType' => 'application/octet-stream' ),
			'page.txt'    => array( 'contentType' => 'text/html' ),
			'mail.eml'    => array( '@odata.type' => '#microsoft.graph.itemAttachment', 'name' => 'An older offer' ),
			'where.url'   => array( '@odata.type' => '#microsoft.graph.referenceAttachment' ),
			'ATT0001.txt' => array( 'isInline' => true ),
		);
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( array( 'Offer', 'Page', 'Photo', 'Paper 1' ), self::filed(), 'the photo inside the text behind the others; no logo of a signature' );
		$this->assertSame( array( 'application/pdf', 'text/plain', 'image/jpeg' ), array( self::row_of( 'Offer' )['mime_type'], self::row_of( 'Page' )['mime_type'], self::row_of( 'Photo' )['mime_type'] ), 'its ending says what it is, not the program that sent it' );
		self::was_read( 'Paper 1' );
		$says = $this->mails[0]['message'];
		$this->assertStringContainsString( 'Attachments also filed: offer.pdf, page.txt, photo.jpg', $says );
		$this->assertStringContainsString( 'NOT filed: An older offer (an email inside the email: forward it by itself); where.url (a link, not a file); fun.gif (file type .gif not allowed); README (its name has no ending', $says );
		$this->assertStringNotContainsString( 'logo', $says );
	}

	/** More than ten files, and more words than are taken: the rest is said to the sender, and on the settings page. */
	public function test_what_is_too_much_is_said(): void {
		$this->letter( 1, array( 'hasAttachments' => true, 'body' => array( 'contentType' => 'text', 'content' => str_repeat( 'word ', 70000 ) ) ) );
		$this->files['L1'] = array( 'fun.gif' => 'g' );
		foreach ( range( 1, 12 ) as $n ) { $this->files['L1'][ "list$n.csv" ] = "a;$n\n"; }
		ZKV_Mailbox::poll();
		$this->assertCount( 11, self::filed(), 'ten that are wanted, and the letter' );
		self::was_read( 'Paper 1' );
		$this->assertStringContainsString( 'Only the first 300,000 characters', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'list11.csv (an email may bring 10 files); list12.csv', $this->mails[0]['message'] );
		$why = ZKV_Mailbox::status()['troubles'][0][3];
		$this->assertStringContainsString( 'Only the first 10 of its 12 files', $why );
		$this->assertStringNotContainsString( 'list1', $why );
	}

	/** The same email again, hours later, is one document; with another file it is another one; one the Ai could not read is read once more. */
	public function test_the_same_email_again(): void {
		global $wpdb;
		foreach ( array( 1, 2, 3 ) as $n ) {
			$this->letter( $n, array( 'subject' => 'Prices', 'hasAttachments' => true, 'body' => array( 'contentType' => 'text', 'content' => 'Our prices.' ), 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', 1796000000 + 7200 * $n ) ) );
			$this->files[ "L$n" ] = array( 'prices.csv' => 3 === $n ? "lamp;30\n" : "lamp;20\n" );
		}
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( 2, 1, 1 ), array( $got['stored'], $got['duplicates'], count( $this->mails ) ) );
		$this->assertStringContainsString( 'already filed', $this->mails[0]['subject'] );

		$wpdb->query( "UPDATE {$wpdb->prefix}zkv_documents SET status = 'failed', processing_error = 'The Ai did not answer.'" );
		$this->mails = array();
		$this->letter( 4, array( 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', 1796090000 ) ) + $this->inbox['L1'] );
		$this->inbox['L4']['id'] = 'L4';
		$this->inbox['L4']['internetMessageId'] = '<4@example.com>';
		$this->files['L4'] = $this->files['L1'];
		$this->assertSame( 1, ZKV_Mailbox::poll()['duplicates'] );
		$this->assertSame( array(), $this->mails, 'the usual answer follows when it is read' );
		$this->assertSame( array( '2' ), $wpdb->get_col( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE status = 'pending'" ), 'the letter and its file' );
	}

	/** A file that is in the Vault already: nothing is hidden by that, and nobody reads the title of what they may not see. */
	public function test_a_file_that_is_there_already(): void {
		global $wpdb;
		$old = static function ( string $title, string $what, string $for, string $status = 'indexed' ) use ( $wpdb ) {
			$wpdb->insert( $wpdb->prefix . 'zkv_documents', array( 'uploaded_by' => 1, 'title' => $title, 'original_name' => 'x.csv', 'mime_type' => 'text/csv', 'file_hash' => hash( 'sha256', $what ), 'status' => $status, 'visibility' => $for ) );
		};
		$old( 'Open one', 'open', 'all_employees' );
		$old( 'What the owner earns', 'closed', 'admin_only', 'failed' );
		$this->letter( 1, array( 'subject' => '[admin] For us', 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'a.csv' => 'open' );
		$this->letter( 2, array( 'hasAttachments' => true ) );
		$this->files['L2'] = array( 'b.csv' => 'closed' );
		ZKV_Mailbox::poll();
		self::was_read( 'For us' );
		self::was_read( 'Paper 2' );
		$this->assertStringContainsString( 'Not for administrators only: a.csv', $this->mails[0]['message'] );
		$text = file_get_contents( self::row_of( 'Paper 2' )['file_url'] );
		$this->assertStringContainsString( 'b.csv: already in the vault', $text );
		$this->assertStringNotContainsString( 'owner earns', $text . $this->mails[1]['message'] );
		$this->assertStringContainsString( 'Not filed: b.csv. It is in the Vault already, but not open to everybody.', $this->mails[1]['message'] );
		$this->assertSame( 'failed', self::row_of( 'What the owner earns' )['status'], 'and it is not read for the team because of that' );
	}

	/** A file that was not read, or not all of it: its sender hears of it once, with what helps. */
	public function test_a_file_that_was_not_read_is_said_once(): void {
		$this->letter( 1, array( 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'old.xls' => 'x', 'photo.heic' => 'y', 'list.csv' => "a;1\n" );
		$this->letter( 2, array( 'hasAttachments' => true ) );
		$this->files['L2'] = array( 'scan.heic' => 'z' );
		ZKV_Mailbox::poll();
		self::was_read( 'List' );
		$this->assertSame( array(), $this->mails, 'a file that was read is named in the answer about its email' );
		self::was_read( 'Old', ZKV_Indexer::NOT_OPENED . ' It is filed by its name.' );
		self::was_read( 'Photo', ZKV_Indexer::NOT_OPENED );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( '"Paper 1" came with "old.xls"', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Save it as .docx, .xlsx, or PDF', $this->mails[0]['message'] );
		self::was_read( 'Scan', ZKV_Indexer::NOT_OPENED );
		$this->assertStringContainsString( 'a photo as a JPEG', $this->mails[1]['message'] );
		self::was_read( 'Paper 2', '', 'The Ai did not answer.' );
		$this->assertStringContainsString( 'Its files are saved too (scan.heic)', $this->mails[2]['message'] );
		$this->assertStringContainsString( 'The Ai did not answer.', $this->mails[2]['message'] );
		$this->letter( 3, array( 'hasAttachments' => true ) );
		$this->files['L3'] = array( 'plan.heic' => 'p' );
		ZKV_Mailbox::poll();
		self::was_read( 'Paper 3', '', 'The Ai did not answer.' );
		self::was_read( 'Plan', '', 'The Ai did not answer.' );
		$this->assertCount( 4, $this->mails, 'of the file nobody is told once more' );
		// read, and not opened, while its email still waits for another file
		$this->letter( 4, array( 'hasAttachments' => true ) );
		$this->files['L4'] = array( 'older.xls' => 'q', 'later.csv' => "a;4\n" );
		$this->hook = static function ( $how, $path ) { return preg_match( '#/L4/attachments/1/#', $path ) ? 503 : null; };
		ZKV_Mailbox::poll();
		self::was_read( 'Older', ZKV_Indexer::NOT_OPENED );
		$this->assertStringContainsString( '"Paper 4" came with "older.xls"', $this->mails[4]['message'] ?? '' );
		$this->hook = null;
		self::later( 300 );
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		self::was_read( 'Paper 4' );
		self::was_read( 'Later' );
		$this->assertCount( 6, $this->mails );
		$this->assertSame( array( (int) self::row_of( 'Paper 1' )['id'] ), array_keys( get_option( ZKV_Email_Ingest::NOTIFY_OPT ) ), 'only the one that was not read yet waits' );
	}

	/** A Private email: its sender gets the usual answer, without the sentence that the assistant has it; and two files of one name are two. */
	public function test_a_private_email_is_answered(): void {
		if ( ! defined( 'ZKV_PRIVATE_KEK' ) ) { define( 'ZKV_PRIVATE_KEK', str_repeat( 'a1', 32 ) ); }   // the test site has no keys of its own
		if ( ! ZKV_Private::available() || null === ZKV_Private::key( true ) ) { $this->markTestSkipped( 'This server cannot encrypt.' ); }
		global $wpdb;
		$this->letter( 1, array( 'subject' => '[private] Lease', 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'one' => 'first page', 'two' => 'second page' );
		$this->looks['L1'] = array( 'one' => array( 'name' => 'page.txt' ), 'two' => array( 'name' => 'page.txt' ) );
		$this->stops_at( '/INSERT INTO .*zkv_documents/', 2 );   // the server stops at the second file, and again behind it
		$this->stops_at( '/^UPDATE .*zkv_mail_letters/s', 3 );
		ZKV_Mailbox::poll();
		$this->assertSame( array( 'Page', 'Page', 'Lease' ), self::filed() );
		$doc = self::row_of( 'Lease' );
		$this->assertSame( array( '1', 'indexed' ), array( $doc['is_private'], $doc['status'] ) );
		$this->assertSame( array(), $this->mails );
		ZKV_Indexer::job( (int) $doc['id'] );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'The assistant does not see it', $this->mails[0]['message'] );
		$this->assertStringNotContainsString( 'available to the assistant', $this->mails[0]['message'] );
		$this->assertSame( ZKV_Email_Ingest::TAG_LABEL, $wpdb->get_var( $wpdb->prepare( "SELECT tags FROM {$wpdb->prefix}zkv_index WHERE document_id = %d", $doc['id'] ) ) );
		ZKV_Indexer::job( (int) $doc['id'] );
		$this->assertCount( 1, $this->mails, 'once' );
		// the server stops behind the document, its sender is told, and only then does another look finish the letter
		$this->letter( 2, array( 'subject' => '[private] Deed' ) );
		$this->stops_at( '/INSERT INTO .*zkv_access_log/' );
		$deed = (int) self::row_of( 'Deed' )['id'];
		if ( ! array_key_exists( $deed, get_option( ZKV_Email_Ingest::NOTIFY_OPT ) ) ) { self::call( 'ZKV_Email_Ingest', 'queue_notify', array( $deed => array( 'to' => 'alex@example.com' ) ) ); }
		ZKV_Indexer::job( $deed );
		$this->assertCount( 2, $this->mails );
		ZKV_Mailbox::poll();
		ZKV_Indexer::job( $deed );
		$this->assertCount( 2, $this->mails, 'told once' );
	}

	/** Two Private emails with one subject in one minute, and Microsoft or the server stumbles over the second: nothing of either is lost. */
	public function test_two_private_emails_are_two(): void {
		if ( ! defined( 'ZKV_PRIVATE_KEK' ) ) { define( 'ZKV_PRIVATE_KEK', str_repeat( 'a1', 32 ) ); }
		if ( ! ZKV_Private::available() || null === ZKV_Private::key( true ) ) { $this->markTestSkipped( 'This server cannot encrypt.' ); }
		global $wpdb;
		foreach ( array( 1, 2, 3 ) as $n ) {
			$this->letter( $n, array( 'subject' => '[private] Scan', 'hasAttachments' => true, 'receivedDateTime' => "2026-12-01T09:00:0{$n}Z", 'body' => array( 'contentType' => 'text', 'content' => "Page $n of the lease." ) ) );
			$this->files[ "L$n" ] = array( 'scan.txt' => "contents of page $n" );
		}
		$this->hook = static function ( $how, $path ) { return preg_match( '#/L2/attachments\?#', $path ) ? 503 : null; };
		$this->stops_at( '/INSERT INTO .*zkv_documents/', 4 );
		$this->hook = null;
		self::later( 300 );
		ZKV_Mailbox::poll();
		$words = array();
		foreach ( $wpdb->get_col( "SELECT file_url FROM {$wpdb->prefix}zkv_documents WHERE is_private = 1" ) as $f ) { $words[] = ZKV_Private::decrypt_to_string( $f ); }
		$this->assertCount( 6, $words );
		foreach ( array( 1, 2, 3 ) as $n ) {
			$this->assertCount( 1, preg_grep( "/Page $n of the lease/", $words ) );
			$this->assertCount( 1, preg_grep( "/contents of page $n/", $words ) );
		}
	}

	/** The subject of a private transcript stands nowhere where the team can read it, also not beside a picture that came with it. */
	public function test_the_subject_of_a_transcript_stays_private(): void {
		global $wpdb;
		$this->letter( 1, array( 'subject' => '[transcript] Letting Jordan go', 'hasAttachments' => true ) );
		$this->files['L1'] = array( 'photo.jpg' => str_repeat( 'x', 60000 ), 'talk.txt' => 'Alex: hello' );
		ZKV_Mailbox::poll();
		$open = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE visibility = 'all_employees'", ARRAY_A );
		$this->assertSame( array( 'photo.jpg' ), array_column( $open, 'original_name' ) );
		$this->assertStringNotContainsString( 'Jordan', (string) wp_json_encode( $open ) );
		self::was_read( 'Letting Jordan go' );
		$this->assertStringContainsString( 'Not Private: photo.jpg', $this->mails[0]['message'] );
	}

	/** Our own answers come back, because somebody's mailbox forwards everything: refused, not answered, and no trouble. A new file in one is meant. */
	public function test_our_own_answers_are_not_answered(): void {
		$this->letter( 1 );
		ZKV_Mailbox::poll();
		self::was_read( 'Paper 1' );
		$mine = $this->mails[0]['subject'];
		$this->assertStringContainsString( 'Paper 1', $mine );
		foreach ( array( 'FW: ' . $mine, 'RV: [EXTERNAL] Knowledge Vault: already filed', 'Re: Knowledge Vault: not filed', 'WG: Your answer to a message was not delivered' ) as $n => $subject ) {
			$this->letter( 2 + $n, array( 'subject' => $subject ) );
		}
		$this->letter( 7, array( 'subject' => 'Re: Knowledge Vault: not filed', 'hasAttachments' => true ) );
		$this->files['L7'] = array( 'prices.csv' => "lamp;20\n" );
		$this->letter( 8, array( 'subject' => 'Knowledge Vault, the manual' ) );
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( 4, 2, 1 ), array( $got['rejected'], $got['stored'], count( $this->mails ) ) );
		$this->assertSame( array(), ZKV_Mailbox::status()['troubles'] );
		// a person answers one with a file of a kind that is not taken: that person hears of it; a rule that passes it on does not
		$this->letter( 9, array( 'subject' => 'Re: Knowledge Vault: not filed', 'hasAttachments' => true ) );
		$this->letter( 10, array( 'subject' => 'FW: Knowledge Vault: not filed', 'hasAttachments' => true ) );
		$this->files['L9'] = $this->files['L10'] = array( 'prices.pages' => 'x' );
		ZKV_Mailbox::poll();
		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( 'prices.pages (file type .pages not allowed)', $this->mails[1]['message'] );
	}

	/** Somebody who has left, whose account may not use the site, or whose address only looks like a colleague's: a stranger. */
	public function test_who_may_file(): void {
		$left = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'casey@example.com' ) );
		update_user_meta( $left, 'zdz_inactive', 1 );
		self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'riley@example.com' ) );
		$from = static function ( string $who ): array { return array( 'from' => array( 'emailAddress' => array( 'address' => $who ) ) ); };
		foreach ( array( 'casey@example.com', 'riley@example.com', "alex@\u{00e9}xample.com", 'alex@example.com' ) as $n => $who ) { $this->letter( $n, $from( $who ) ); }
		$this->assertFalse( ZKV_Email_Ingest::may_file( "alex@e\u{00f6}xample.com" ), 'though cleaning makes it a colleague\'s' );
		$got = ZKV_Mailbox::poll();
		$this->assertSame( array( 1, 3, array() ), array( $got['stored'], $got['rejected'], $this->mails ) );
	}

	/** A subject longer than the column is no reason to lose the letter. */
	public function test_a_very_long_subject(): void {
		$this->letter( 1, array( 'subject' => str_repeat( 'Lamp ü ', 120 ) ) );
		$this->assertSame( 1, ZKV_Mailbox::poll()['stored'] );
		$this->assertSame( 500, mb_strlen( self::filed()[0], 'UTF-8' ) );
	}
}
