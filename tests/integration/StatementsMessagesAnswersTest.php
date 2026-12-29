<?php
/**
 * Answers by email, letter by letter, on a real WordPress and its own tables: a letter is posted once, whichever reader
 * brings it, how often, and wherever the server stops; no word is left out in silence; an answer to our own notice is no
 * document; and a letter whose sender is false is not posted.
 *
 * Microsoft is a stand-in with one mailbox in memory. It may let the app write (mark and move letters) or only read.
 *
 * @package Zorderz\Tests
 */

final class StatementsMessagesAnswersTest extends ZDZ_Database_Case {

	const BOX = 'https://graph.microsoft.com/v1.0/users/';

	/** @var array<string,array> the letters in the Inbox */
	private $inbox = array();
	/** @var array<string,string> letter => the folder it was moved to */
	private $moved = array();
	private $folders = array();
	private $may_write = false;
	/** @var callable|null ( method, path ), before Microsoft answers */
	private $before = null;
	/** @var array[] emails the site sent */
	private $mails = array();
	private $sam;
	private $alex;
	private $talk;

	public function set_up() {
		parent::set_up();
		$this->sam  = $this->person( 'Sam Example' );
		$this->alex = $this->person( 'Alex Example', 'zdz_admin' );
		foreach ( array( ZKV_Mailbox::OPT_STATE, ZKV_Mailbox::OPT_TOKEN, 'zim_email_reply_self_place', 'zim_email_reply_self_seen', 'zim_email_reply_last_self_poll', 'zim_email_reply_config' ) as $o ) {
			delete_option( $o );
		}
		delete_option( ZKV_Mailbox::OPT_HOLD );
		update_option( ZKV_Mailbox::OPT_LETTERS, array( 'documents@example.com' => array( 'start' => 1, 'began' => 1, 'l' => array() ) ), false );
		update_option( 'zim_email_reply_secret', str_repeat( 'a1', 32 ) );
		update_option( ZKV_Mailbox::OPT_SECRET, 's' );
		$this->email_in( true );
		$this->talk = ZIM_DMs::get_or_create_conversation( $this->sam, $this->alex );
		add_filter( 'pre_http_request', array( $this, 'microsoft' ), 10, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'mailed' ), 5, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'microsoft' ), 10 );
		remove_filter( 'pre_wp_mail', array( $this, 'mailed' ), 5 );
		parent::tear_down();
	}

	private function email_in( bool $on ): void {
		update_option( ZKV_Mailbox::OPT_CONFIG, array( 'mailbox' => 'documents@example.com', 'tenant_id' => 't', 'client_id' => 'c', 'enabled' => $on ) );
	}

	public function mailed( $pre, $email ) {
		$this->mails[] = $email;
		return true;
	}

	public function microsoft( $pre, $args, $url ) {
		$say = static function ( $code, $data ) { return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null ); };
		if ( false !== strpos( $url, 'login.microsoftonline.com' ) ) {
			return $say( 200, array( 'access_token' => 'x', 'expires_in' => 3600 ) );
		}
		if ( 0 !== strpos( $url, self::BOX ) ) {
			return $pre;
		}
		$path = '/' . explode( '/', substr( $url, strlen( self::BOX ) ), 2 )[1];
		if ( $this->before ) {
			call_user_func( $this->before, $args['method'], $path );
		}
		if ( 0 === strpos( $path, '/mailFolders/inbox/messages' ) ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			$from = preg_match( '/receivedDateTime ge (\S+)/', $q['$filter'], $m ) ? $m[1] : '';
			$open = false !== strpos( $q['$filter'], 'isRead eq false' );
			$rows = array_filter( $this->inbox, static function ( $l ) use ( $from, $open ) { return ( ! $open || ! $l['isRead'] ) && $l['receivedDateTime'] >= $from; } );
			return $say( 200, array( 'value' => array_slice( array_values( $rows ), 0, (int) $q['$top'] ) ) );
		}
		if ( 'GET' !== $args['method'] && ! $this->may_write ) {
			return $say( 403, array( 'error' => array( 'message' => 'Access is denied.' ) ) );
		}
		if ( 0 === strpos( $path, '/mailFolders' ) ) {
			$name = 'POST' === $args['method'] ? json_decode( $args['body'], true )['displayName'] : '';
			if ( '' === $name ) {
				return $say( 200, array( 'value' => array() ) );
			}
			$this->folders[ "F-$name" ] = $name;
			return $say( 200, array( 'id' => "F-$name" ) );
		}
		$id = rawurldecode( strtok( explode( '/', $path )[2], '?' ) );
		if ( 'GET' === $args['method'] && isset( $this->inbox[ $id ] ) && false === strpos( $path, '/attachments' ) ) {
			return $say( 200, $this->inbox[ $id ] );
		}
		if ( 'PATCH' === $args['method'] ) {
			$this->inbox[ $id ]['isRead'] = true;
		} elseif ( 'POST' === $args['method'] ) {
			$this->moved[ $id ] = $this->folders[ json_decode( $args['body'], true )['destinationId'] ];
			unset( $this->inbox[ $id ] );
		}
		return $say( 200, array( 'value' => array() ) );
	}

	/** Alex asks, and Sam's answer lies in the Inbox. */
	private function answered( int $n, string $words, array $more = array() ): array {
		$mid    = ZIM_Messages::post( $this->talk, $this->alex, "Question $n: can you be there at 9?" )['message_id'];
		$letter = $more + array(
			'id'                => "L$n",
			'internetMessageId' => "<$n@mail.example.com>",
			'isRead'            => false,
			'hasAttachments'    => false,
			'subject'           => 'Re: [Example Co] New message from Alex Example',
			'receivedDateTime'  => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3000 + 60 * $n ),
			'from'              => array( 'emailAddress' => array( 'address' => 'sam.example@example.com', 'name' => 'Sam Example' ) ),
			'toRecipients'      => array( array( 'emailAddress' => array( 'address' => 'documents+dm-' . ZIM_Email_Reply::mint( $this->talk, $this->sam, $mid ) . '@example.com' ) ) ),
			'body'              => array( 'contentType' => 'text', 'content' => $words ),
		);
		$this->inbox[ $letter['id'] ] = $letter;
		return $letter;
	}

	private function posted( string $words ): int {
		return (int) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zim_messages' ) . ' WHERE body = %s', $words );
	}

	private function look_by_itself(): void {
		delete_option( ZIM_Email_Reply::SELF_POLL_TS_OPT ); // five minutes later
		ZIM_Email_Reply::self_poll();
	}

	/** The Vault gives both readers one list and one lock. */
	private function needs_one_list(): void {
		if ( ! method_exists( 'ZKV_Mailbox', 'hold' ) ) {
			$this->markTestSkipped( 'This Knowledge Vault has no list for two readers.' );
		}
	}

	public function test_the_same_letter_is_posted_once(): void {
		$letter = $this->answered( 1, 'Yes, at nine.' );
		$first  = ZIM_Email_Reply::handle_graph_message( $letter );
		$again  = ZIM_Email_Reply::handle_graph_message( $letter );
		$this->assertTrue( $first['ok'] && $again['ok'] );
		$this->assertSame( $first['message_id'], $again['message_id'] );
		$this->assertSame( 1, $this->posted( 'Yes, at nine.' ) );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( array( 'internetMessageId' => '<other@mail.example.com>' ) + $letter )['ok'] );
		$this->assertSame( 2, $this->posted( 'Yes, at nine.' ), 'the same words in another letter are another answer' );
		ZIM_Messages::post( $this->talk, $this->sam, 'From the app' );
		ZIM_Messages::post( $this->talk, $this->sam, 'From the app' );
		$this->assertSame( 2, $this->posted( 'From the app' ), 'a message from the app came from no letter' );
		ZIM_Messages::soft_delete( $first['message_id'], $this->sam );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $letter )['ok'] );
		$this->assertSame( 2, $this->posted( 'Yes, at nine.' ), 'deleted, it does not come back' );
	}

	public function test_another_reader_posts_it_in_the_same_moment(): void {
		$letter = $this->answered( 1, 'Yes, at nine.' );
		$this->means_fault( '/letter_hash|idx_letter/' ); // the database refuses the second one
		$other = function ( $sql ) use ( &$other ) {
			if ( false !== strpos( $sql, 'INSERT INTO' ) && false !== strpos( $sql, 'letter_hash' ) ) {
				remove_filter( 'query', $other );
				$GLOBALS['wpdb']->query( $sql );
			}
			return $sql;
		};
		add_filter( 'query', $other );
		$r = ZIM_Email_Reply::handle_graph_message( $letter );
		remove_filter( 'query', $other );
		$this->assertTrue( $r['ok'], $r['reason'] );
		$this->assertSame( 'posted before', $r['reason'] );
		$this->assertSame( 1, $this->posted( 'Yes, at nine.' ) );
		$this->assertSame( array(), $this->mails, 'nobody is told that it did not arrive' );
	}

	public function test_the_server_stops_after_posting(): void {
		$this->may_write = true;
		$this->answered( 1, 'Yes, at nine.' );
		$this->before = static function ( $how ) {
			if ( 'PATCH' === $how ) {
				throw new Error( 'the server stops' );
			}
		};
		for ( $i = 0; $i < 4; $i++ ) {
			try {
				ZKV_Mailbox::poll();
			} catch ( \Throwable $e ) {
				$this->assertSame( 'the server stops', $e->getMessage() );
			}
			delete_option( ZKV_Mailbox::OPT_HOLD );
			$all = get_option( ZKV_Mailbox::OPT_LETTERS );
			foreach ( $all['documents@example.com']['l'] as &$e ) { if ( is_array( $e ) ) { $e['x'] = 0; } } // five minutes later
			unset( $e );
			update_option( ZKV_Mailbox::OPT_LETTERS, $all, false );
		}
		$this->assertSame( 1, $this->posted( 'Yes, at nine.' ) );
	}

	public function test_a_switch_between_the_two_readers(): void {
		$this->needs_one_list();
		$this->answered( 1, 'Yes, at nine.' );
		$this->answered( 2, 'And bring the ladder.' );
		ZKV_Mailbox::poll();
		$this->email_in( false );
		$this->look_by_itself();
		$this->answered( 3, 'The long one.' );
		$this->look_by_itself();
		$this->email_in( true );
		ZKV_Mailbox::poll();
		ZKV_Mailbox::poll();
		foreach ( array( 'Yes, at nine.', 'And bring the ladder.', 'The long one.' ) as $words ) {
			$this->assertSame( 1, $this->posted( $words ), $words );
		}
		$this->assertSame( array(), $this->mails );
	}

	public function test_messages_own_reader_stops_half_way(): void {
		$this->needs_one_list();
		$this->email_in( false );
		$this->may_write = true;
		foreach ( array( 1, 2, 3, 4 ) as $n ) {
			$this->answered( $n, "Answer $n" );
		}
		$k            = 0;
		$this->before = static function ( $how ) use ( &$k ) {
			if ( 'PATCH' === $how && 3 === ++$k ) {
				throw new Error( 'the server stops' );
			}
		};
		try {
			$this->look_by_itself();
			$this->fail( 'it did not stop' );
		} catch ( Error $e ) {
			$this->before = null;
		}
		$this->look_by_itself();
		foreach ( array( 1, 2, 3, 4 ) as $n ) {
			$this->assertSame( 1, $this->posted( "Answer $n" ), "answer $n" );
		}
	}

	public function test_an_answer_that_was_begun_and_never_posted_is_not_lost(): void {
		$letter = $this->answered( 1, 'Yes, at nine.' );
		$this->assertTrue( ZIM_Email_Reply::handle_unfinished( $letter )['ok'] );
		$this->assertTrue( ZIM_Email_Reply::handle_unfinished( $letter )['ok'], 'it is there' );
		$this->assertSame( 1, $this->posted( 'Yes, at nine.' ) );
		$letter = $this->answered( 2, 'A letter at which the server stops' );
		$stop   = static function () { throw new Error( 'the server stops' ); };
		add_filter( 'query', $stop );
		try {
			ZIM_Email_Reply::handle_unfinished( $letter );
		} catch ( Error $e ) {
			remove_filter( 'query', $stop );
		}
		set_transient( 'zim_letter_again_' . substr( hash( 'sha256', $letter['internetMessageId'] ), 0, 32 ), 1, 600 );
		$this->assertFalse( ZIM_Email_Reply::handle_unfinished( $letter )['ok'], 'not a third time' );
		$this->assertSame( array( 'sam.example@example.com' ), array_column( $this->mails, 'to' ), 'the person hears of it' );
	}

	public function test_no_word_is_left_out_in_silence(): void {
		$mid = ZIM_Messages::post( $this->talk, $this->alex, "Can you be there at 9?\nAnd bring the ladder?" )['message_id'];
		$was = ZIM_Notifications::as_emailed( $this->talk, $this->sam, $mid );
		$this->assertStringContainsString( 'And bring the ladder?', $was );
		$to = array( 'toRecipients' => array( array( 'emailAddress' => array( 'address' => 'documents+dm-' . ZIM_Email_Reply::mint( $this->talk, $this->sam, $mid ) . '@example.com' ) ) ) );

		$letter = $this->answered( 1, "See below.\n\nOn Mon, Dec 28, 2026 at 9:15 AM Example Co <office@example.com> wrote:\n" . preg_replace( '/^/m', '> ', "$was" ), $to );
		$letter['body']['content'] = str_replace( "9?\n", "9?\nYes, but at 10.\n", $letter['body']['content'] );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $letter )['ok'] );
		$this->assertSame( 1, $this->posted( "See below.\n\nYes, but at 10." ), 'between marked lines: all of it' );
		$this->assertSame( array(), $this->mails );

		$letter = $this->answered( 2, "See below, in the text.\n\nFrom: Example Co <office@example.com>\nSent: Monday, December 28, 2026 9:15 AM\nTo: Sam Example\nSubject: New message\n\n" . str_replace( "9?\n", "9?\nYes, but at 10.\n", $was ), $to );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $letter )['ok'] );
		$this->assertSame( 1, $this->posted( 'See below, in the text.' ) );
		$this->assertCount( 1, $this->mails, 'where no line is marked: the person is told' );
		$this->assertStringContainsString( 'Only the beginning', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'A part of your answer', $this->mails[0]['subject'] );

		$this->mails = array();
		$letter      = $this->answered( 3, 'Here is the photo.', array( 'hasAttachments' => true ) + $to );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $letter )['ok'] );
		$this->assertStringContainsString( 'but not the files', $this->mails[0]['message'] );
	}

	public function test_an_answer_to_our_notice_is_no_document(): void {
		$this->may_write = true;
		$this->answered( 1, '' );
		ZKV_Mailbox::poll();
		$this->assertCount( 1, $this->mails );
		$notice = $this->mails[0];
		$this->assertStringContainsString( 'Please do not answer this email', $notice['message'] );
		$words = 'I said I want to talk about my pay.';
		$plain = array( 'toRecipients' => array( array( 'emailAddress' => array( 'address' => 'documents@example.com' ) ) ) );
		$this->answered( 2, "$words\n\n> " . str_replace( "\n", "\n> ", $notice['message'] ), $plain + array( 'subject' => 'Something else' ) ); // known by its mark
		$this->answered( 3, $words, $plain + array( 'subject' => 'Re: ' . $notice['subject'] ) );                                              // and by its subject
		ZKV_Mailbox::poll();
		$this->assertSame( '0', (string) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zkv_documents' ) . " WHERE source_type = 'email'" ) );
		$this->assertSame( array( 'L1' => 'Messaging Failed', 'L2' => 'Messaging Failed', 'L3' => 'Messaging Failed' ), $this->moved );
		$this->assertCount( 1, $this->mails, 'and nobody gets another notice' );
		$said = array_filter( ZIM_Admin::audit_rows(), static function ( $r ) { return 'zim_email_not_posted' === $r[2]; } );
		$this->assertCount( 2, $said );
		$this->assertStringNotContainsString( 'pay', implode( ' ', array_column( $said, 3 ) ) );
	}

	public function test_a_message_that_holds_the_mark_does_not_swallow_the_answer(): void {
		$mid    = ZIM_Messages::post( $this->talk, $this->alex, 'What is [[zim-notice]] for?' )['message_id'];
		$letter = $this->answered( 1, "No idea.\n\n> What is [[zim-notice]] for?\n> [[zim-dm:" . ZIM_Email_Reply::mint( $this->talk, $this->sam, $mid ) . ']]', array( 'toRecipients' => array() ) );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $letter )['ok'] );
		$this->assertSame( 1, $this->posted( 'No idea.' ) );
	}

	public function test_a_false_sender_is_not_posted_and_administrators_hear_of_it(): void {
		$head = static function ( $says ) { return array( 'internetMessageHeaders' => array( array( 'name' => 'Authentication-Results', 'value' => $says ) ) ); };
		foreach ( array( 1, 2 ) as $n ) {
			$r = ZIM_Email_Reply::handle_graph_message( $this->answered( $n, 'Please change the bank account.', $head( 'spf=fail smtp.mailfrom=other.example; dkim=none; dmarc=fail action=none header.from=example.com' ) ) );
			$this->assertFalse( $r['ok'] );
			$this->assertStringContainsString( 'dmarc=fail', $r['reason'] );
		}
		$this->assertSame( 0, $this->posted( 'Please change the bank account.' ) );
		$alerts = ZDZ_Alert_Router::get_notifications( $this->alex, true, 50 );
		$alerts = array_filter( $alerts, static function ( $a ) { return ZIM_Email_Reply::ALERT === $a['alert_type']; } );
		$this->assertCount( 1, $alerts, 'once a day' );
		$this->assertStringContainsString( 'Sam Example', reset( $alerts )['message'] );
		$this->assertStringNotContainsString( 'bank', reset( $alerts )['message'] );
		$this->assertCount( 2, array_filter( ZIM_Admin::audit_rows(), static function ( $r ) { return 'zim_email_not_posted' === $r[2]; } ) );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $this->answered( 3, 'Yes.', $head( 'spf=pass smtp.mailfrom=example.com; dkim=pass header.d=example.com; dmarc=pass' ) ) )['ok'] );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $this->answered( 4, 'Yes, too.' ) )['ok'], 'no head at all: as before' );
	}

	/** Our own email about a message, passed on by a rule that forwards everything, is no answer. A person who answers it is not mistaken for one. */
	public function test_our_own_email_passed_on_is_no_answer(): void {
		$mid   = ZIM_Messages::post( $this->talk, $this->alex, 'Can you be there at 9?' )['message_id'];
		$mark  = ZIM_Email_Reply::body_marker( ZIM_Email_Reply::mint( $this->talk, $this->sam, $mid ) );
		$plain = array( 'toRecipients' => array( array( 'emailAddress' => array( 'address' => 'documents@example.com' ) ) ) );
		foreach ( array( 'Fwd: New message', 'WG: New message', 'FW: [Example Co] New message' ) as $n => $subject ) {
			$r = ZIM_Email_Reply::handle_graph_message( $this->answered( 10 + $n, "Alex Example wrote:\nCan you be there at 9?\n$mark", $plain + array( 'subject' => $subject ) ) );
			$this->assertSame( array( false, true ), array( $r['ok'], $r['quiet'] ), $subject );
		}
		$this->assertSame( array(), $this->mails, 'and nobody is told that an answer of theirs did not arrive' );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $this->answered( 20, "Yes.\n\n> Can you be there at 9?\n> $mark", $plain ) )['ok'] );
		$this->assertTrue( ZIM_Email_Reply::handle_graph_message( $this->answered( 21, 'I pass it on, and yes.', array( 'subject' => 'Fwd: New message' ) ) )['ok'], 'it was sent to the address for answers' );
	}

	/** An answer whose address or mark arrived damaged: the person who wrote it hears of it; a stranger, and a program, do not. */
	public function test_an_answer_that_arrives_damaged_is_said(): void {
		$to  = static function ( $token ) { return array( 'toRecipients' => array( array( 'emailAddress' => array( 'address' => "documents+dm-$token@example.com" ) ) ) ); };
		$bad = '21-2-3.aaaaaaaaaaaaaaaaaaaa';
		$this->assertFalse( ZIM_Email_Reply::handle_graph_message( $this->answered( 1, 'Yes.', $to( $bad ) ) )['ok'] );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'sam.example@example.com', $this->mails[0]['to'] );
		$this->assertStringContainsString( 'is damaged', $this->mails[0]['message'] );
		$this->assertFalse( ZIM_Email_Reply::handle_graph_message( $this->answered( 2, 'Yes.', $to( $bad ) + array( 'from' => array( 'emailAddress' => array( 'address' => 'casey@example.org' ) ) ) ) )['ok'] );
		$this->assertFalse( ZIM_Email_Reply::handle_graph_message( $this->answered( 3, 'Away.', $to( $bad ) + array( 'internetMessageHeaders' => array( array( 'name' => 'Auto-Submitted', 'value' => 'auto-replied' ) ) ) ) )['ok'] );
		$this->assertCount( 1, $this->mails );
	}

	/** Messages looks by itself for the first time: it goes on where the last look was, and posts no answer from long ago as if written today. */
	public function test_messages_own_reader_does_not_begin_in_the_past(): void {
		$this->needs_one_list();
		$this->email_in( false );
		$this->answered( 1, 'From the summer.', array( 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 90 * DAY_IN_SECONDS ) ) );
		$this->answered( 2, 'From this morning.', array( 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 5 * HOUR_IN_SECONDS ) ) );
		update_option( ZIM_Email_Reply::SELF_POLL_TS_OPT, time() - 5 * HOUR_IN_SECONDS );
		ZIM_Email_Reply::self_poll();
		$this->assertSame( array( 0, 1 ), array( $this->posted( 'From the summer.' ), $this->posted( 'From this morning.' ) ) );
	}

	/** Messages looks by itself, and a colleague has opened the answer in that mailbox first: it is posted all the same. */
	public function test_an_answer_that_somebody_opened_is_posted(): void {
		$this->needs_one_list();
		$this->email_in( false );
		$this->look_by_itself();
		$this->answered( 1, 'Yes, at nine.', array( 'isRead' => true ) );
		$this->look_by_itself();
		$this->look_by_itself();
		$this->assertSame( 1, $this->posted( 'Yes, at nine.' ) );
	}
}
