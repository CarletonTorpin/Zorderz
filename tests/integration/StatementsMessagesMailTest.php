<?php
/**
 * Messages by email, on a real WordPress and its own tables: the email about a direct message goes whatever its reply
 * address is worth, an answer comes back into the conversation as the person who was written to, one that cannot be taken
 * in tells them, nothing goes twice, and one person's trouble holds nobody else up. The channels people are in, and the
 * audit file.
 *
 * The mail service is a filter of this test: it takes, refuses, or breaks, as a test says.
 *
 * @package Zorderz\Tests
 */

final class StatementsMessagesMailTest extends ZDZ_Database_Case {

	/** @var array[] what the mail service took: { to, subject, message, headers } */
	private $took = array();
	/** @var array[] what it was asked to take */
	private $asked = array();
	/** @var callable|null ( array $email ): null takes it; words refuse it, for that reason; throwing breaks */
	private $service = null;
	/** @var bool Microsoft does not answer */
	private $down = false;
	/** @var string[] what somebody tried to change in the mailbox */
	private $changed = array();
	private $sam;
	private $alex;
	private $talk;

	public function set_up() {
		parent::set_up();
		$this->sam  = $this->person( 'Sam Example' );
		$this->alex = $this->person( 'Alex Example', 'zdz_admin' );
		foreach ( array( $this->sam, $this->alex ) as $uid ) {
			update_user_meta( $uid, 'zim_quiet_hours_', array( 'start' => '00:00', 'end' => '00:00' ) ); // never held back
		}
		update_option( 'zim_email_reply_secret', str_repeat( 'a1', 32 ) );
		update_option( 'zim_email_reply_config', array( 'mailbox_base' => 'documents', 'mail_domain' => 'example.com' ) );
		$this->reads( true );
		$this->talk    = ZIM_DMs::get_or_create_conversation( $this->sam, $this->alex );
		$this->service = null;
		$this->took    = array();
		$this->asked   = array();
		add_filter( 'pre_wp_mail', array( $this, 'mail' ), 5, 2 );
		$GLOBALS['wpdb']->query( 'DELETE FROM ' . self::t( 'zim_notification_queue' ) );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'mail' ), 5 );
		$this->reads( null );
		parent::tear_down();
	}

	/** Is the mailbox behind the reply address read? null: as the site itself knows it. */
	private function reads( ?bool $yes ): void {
		if ( property_exists( 'ZIM_Email_Reply', 'reads' ) ) {
			ZIM_Email_Reply::$reads = $yes;
		}
	}

	/** The mail service. */
	public function mail( $pre, $email ) {
		$this->asked[] = $email;
		$why           = null === $this->service ? null : call_user_func( $this->service, $email );
		if ( null === $why ) {
			$this->took[] = $email;
			return true;
		}
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $why ) );
		return false;
	}

	private static function header( array $email, string $name ): string {
		foreach ( (array) $email['headers'] as $h ) {
			if ( 0 === stripos( $h, $name . ':' ) ) {
				return trim( substr( $h, strlen( $name ) + 1 ) );
			}
		}
		return '';
	}

	private static function address( array $email ): string {
		return preg_match( '/<([^<>]+)>\s*$/', self::header( $email, 'Reply-To' ), $m ) ? $m[1] : '';
	}

	/** Alex writes to Sam; the number of the message. */
	private function writes( string $words ): int {
		$r = ZIM_Messages::post( $this->talk, $this->alex, $words );
		$this->assertIsArray( $r );
		return (int) $r['message_id'];
	}

	private function answer( string $to, string $words, array $more = array() ): array {
		static $n = 0;
		return ZIM_Email_Reply::handle_graph_message( $more + array(
			'id'           => 'M' . ++$n,
			'subject'      => 'Re: [Example Co] New message from Alex Example',
			'from'         => array( 'emailAddress' => array( 'address' => 'sam.example@example.com' ) ),
			'toRecipients' => array( array( 'emailAddress' => array( 'address' => $to ) ) ),
			'body'         => array( 'contentType' => 'text', 'content' => $words ),
		) );
	}

	private function last_words(): string {
		return (string) $this->value( 'SELECT body FROM ' . self::t( 'zim_messages' ) . ' WHERE conversation_id = %d ORDER BY id DESC LIMIT 1', $this->talk );
	}

	private function stamped(): bool {
		return '' !== (string) get_user_meta( $this->sam, ZIM_Notifications::META_LAST_EMAIL_PREFIX . $this->talk, true );
	}

	/** The next run finds every waiting notice due. */
	private function later(): void {
		$GLOBALS['wpdb']->query( 'UPDATE ' . self::t( 'zim_notification_queue' ) . " SET release_at = '2000-01-01 00:00:00' WHERE fired_at IS NULL" );
	}

	public function test_there_and_back(): void {
		$this->writes( 'Can you be there at 9?' );
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->took );
		$mail = $this->took[0];
		$this->assertSame( 'sam.example@example.com', $mail['to'] );
		$this->assertStringContainsString( 'Can you be there at 9?', $mail['message'] );
		$this->assertStringContainsString( 'Reply to this email', $mail['message'] );
		$at = self::address( $mail );
		$this->assertLessThanOrEqual( 64, strpos( $at, '@' ), $at );
		$this->assertSame( 0, strpos( $at, 'documents+dm-' ) );

		$r = $this->answer( strtolower( $at ), "Yes, C:\\plans is open.\n\nOn Mon, Dec 28, 2026 at 9:15 AM Example Co <office@example.com> wrote:\n> Can you be there at 9?" );
		$this->assertTrue( $r['ok'], $r['reason'] );
		$this->assertSame( 'Yes, C:\\plans is open.', $this->last_words() );
		$this->assertSame( (string) $this->sam, (string) $this->value( 'SELECT author_user_id FROM ' . self::t( 'zim_messages' ) . ' WHERE id = %d', $r['message_id'] ) );
	}

	public function test_a_mailbox_whose_name_leaves_no_room_costs_the_address_not_the_email(): void {
		update_option( 'zim_email_reply_config', array( 'mailbox_base' => str_repeat( 'documents.', 5 ) . 'in', 'mail_domain' => 'example.com' ) );
		$this->writes( 'Hello' );
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->took );
		$this->assertSame( '', self::header( $this->took[0], 'Reply-To' ) );
		$this->assertStringNotContainsString( 'Reply to this email', $this->took[0]['message'] );
	}

	public function test_nobody_reads_the_mailbox_so_no_answer_is_offered(): void {
		$this->reads( false );
		$this->writes( 'Hello' );
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->took );
		$this->assertSame( '', self::header( $this->took[0], 'Reply-To' ) );
		$this->assertStringNotContainsString( 'Reply to this email', $this->took[0]['message'] );
	}

	/** The code by which an answer finds its conversation stands only in an email whose answer could be taken in. */
	public function test_no_code_for_answers_where_none_are_taken(): void {
		$ends = function (): string {
			delete_user_meta( $this->sam, ZIM_Notifications::META_LAST_EMAIL_PREFIX . $this->talk );
			$this->took = array();
			$this->writes( 'Hello' );
			$this->later();
			ZIM_Notifications::dispatch_due();
			$this->assertCount( 1, $this->took );
			ZIM_Channels::mark_read( $this->talk, $this->sam, (int) $this->value( 'SELECT MAX(id) FROM ' . self::t( 'zim_messages' ) ) );
			return substr( trim( $this->took[0]['message'] ), -40 );
		};
		$this->assertStringEndsWith( ']]', $ends(), 'answers are taken: the code is there, should the address get lost' );
		update_option( 'zim_email_reply_config', array( 'mailbox_base' => 'documents', 'mail_domain' => 'example.com', 'enabled' => false ) );
		$this->assertStringNotContainsString( ']]', $ends(), 'answers by email are switched off' );
		update_option( 'zim_email_reply_config', array( 'mailbox_base' => '', 'mail_domain' => '' ) );
		$this->assertStringNotContainsString( ']]', $ends(), 'no mailbox at all' );
		update_option( 'zim_email_reply_config', array( 'mailbox_base' => 'documents', 'mail_domain' => 'example.com' ) );
		( new WP_User( $this->sam ) )->set_role( 'zdz_general' );
		$this->assertStringNotContainsString( ']]', $ends(), 'the shared device answers nothing' );
	}

	/** A channel's email: one message that mentions somebody is one, and an email is not tapped. */
	public function test_a_mention_is_not_counted_twice(): void {
		$robin = self::factory()->user->create( array( 'user_login' => 'robin', 'display_name' => 'Robin Example', 'user_email' => 'robin.example@example.com', 'role' => 'zdz_sales' ) );
		update_user_meta( $robin, 'zim_quiet_hours_', array( 'start' => '00:00', 'end' => '00:00' ) );
		$channel = ZIM_Channels::create( array( 'slug' => 'yard', 'name' => 'Yard' ) );
		foreach ( array( $robin, $this->alex ) as $uid ) { ZIM_Channels::add_member( $channel, $uid ); }
		$post = function ( string ...$words ) use ( $channel, $robin ): array {
			delete_user_meta( $robin, ZIM_Notifications::META_LAST_EMAIL_PREFIX . $channel );
			$GLOBALS['wpdb']->query( 'DELETE FROM ' . self::t( 'zim_notification_queue' ) );
			$this->took = array();
			foreach ( $words as $w ) { $last = ZIM_Messages::post( $channel, $this->alex, $w )['message_id']; }
			$this->later();
			ZIM_Notifications::dispatch_due();
			$this->assertSame( array( 'robin.example@example.com' ), array_column( $this->took, 'to' ) );
			ZIM_Channels::mark_read( $channel, $robin, $last );
			return array( $this->took[0]['subject'], explode( "\n\n", $this->took[0]['message'] )[1] );
		};
		list( $subject, $second ) = $post( '@robin the gate is open' );
		$this->assertStringEndsWith( 'Alex Example mentioned you in Yard', $subject );
		$this->assertStringStartsWith( 'Open: http', $second, 'no "Tap to open." in an email' );
		list( $subject, $second ) = $post( 'The gate is open', '@robin please close it' );
		$this->assertStringEndsWith( 'New activity in Yard', $subject );
		$this->assertSame( "1 mention \u{B7} 1 message", $second, 'two messages, one of them a mention' );
	}

	public function test_a_refused_reply_address_is_left_out_and_the_email_goes(): void {
		$this->service = static function ( $email ) {
			return '' !== self::header( $email, 'Reply-To' ) ? 'invalid_parameter: email is not valid in replyTo' : null;
		};
		$this->writes( 'Hello' );
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 2, $this->asked );
		$this->assertCount( 1, $this->took );
		$this->assertStringNotContainsString( 'Reply to this email', $this->took[0]['message'] );
		$this->assertTrue( $this->stamped(), 'the quiet minutes begin with the email that went' );
	}

	public function test_another_refusal_is_not_repeated_at_once_but_later(): void {
		$this->service = static function () { return 'Too many requests.'; };
		$this->writes( 'Hello' );
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->asked );
		$this->assertFalse( $this->stamped(), 'no email went, so no quiet minutes begin' );

		$wait = strtotime( $this->value( 'SELECT release_at FROM ' . self::t( 'zim_notification_queue' ) . ' WHERE user_id = %d AND fired_at IS NULL', $this->sam ) . ' UTC' ) - time();
		$this->assertTrue( $wait > 8 * 60 && $wait < 12 * 60, "in ten minutes, not in $wait seconds" );
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->asked, 'not in the next minute' );
		$this->later();
		$this->service = null;
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->took, 'a bad minute of the mail service is over' );
		$this->assertTrue( $this->stamped() );
		$this->later();
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->took, 'and it is done' );
	}

	public function test_a_service_that_never_takes_it_is_given_up(): void {
		$this->service = static function () { return 'No.'; };
		$this->writes( 'Hello' );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->later();
			ZIM_Notifications::dispatch_due();
		}
		$this->assertCount( 3, $this->asked );
	}

	public function test_a_mail_plugin_that_breaks_holds_nobody_else_up(): void {
		$robin = $this->person( 'Robin Example' );
		update_user_meta( $robin, 'zim_quiet_hours_', array( 'start' => '00:00', 'end' => '00:00' ) );
		$other         = ZIM_DMs::get_or_create_conversation( $this->alex, $robin );
		$this->service = static function ( $email ) {
			if ( 'sam.example@example.com' === $email['to'] ) {
				throw new TypeError( 'the mail plugin has a fault' );
			}
			return null;
		};
		$this->writes( 'Hello' );
		ZIM_Messages::post( $other, $this->alex, 'Hello Robin' );
		ZIM_Notifications::dispatch_due();
		$this->assertSame( array( 'robin.example@example.com' ), array_column( $this->took, 'to' ) );
		$this->assertFalse( $this->stamped() );
		$n = count( $this->asked );
		$this->later();
		ZIM_Notifications::dispatch_due();
		$this->assertCount( $n, $this->asked, 'whether that email went out is not known, so it is not sent again' );
	}

	public function test_two_runs_at_once_send_one_email(): void {
		$this->writes( 'Hello' );
		$second        = false;
		$this->service = function () use ( &$second ) {
			if ( ! $second ) {
				$second = true;
				ZIM_Notifications::dispatch_due(); // the next minute's run begins while this email is on its way
			}
			return null;
		};
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 1, $this->took );
	}

	/** The mailbox is set up, with Email-In on or off. */
	private function connected( bool $on ): void {
		ZKV_Mailbox::update_config( array( 'mailbox' => 'documents@example.com', 'tenant_id' => 't', 'client_id' => 'c', 'enabled' => $on ) );
		ZKV_Mailbox::set_secret( 's' );
		update_option( ZKV_Mailbox::OPT_TOKEN, array( 'access_token' => 'x', 'expires_at' => time() + 3000, 'fingerprint' => md5( 't|c|' . md5( 's' ) ) ) );
	}

	/** Microsoft, with these letters in the mailbox and an app that may only read. $this->down: it does not answer. */
	private function mailbox( array $box ): callable {
		return function ( $pre, $args, $url ) use ( $box ) {
			if ( false === strpos( $url, 'graph.microsoft.com' ) ) {
				return $pre;
			}
			$say = static function ( $code, $data ) { return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null ); };
			if ( $this->down ) {
				return $say( 503, array( 'error' => array( 'message' => 'Later.' ) ) );
			}
			if ( 'GET' !== $args['method'] ) {
				$this->changed[] = rawurldecode( $url );
				return $say( 403, array( 'error' => array( 'message' => 'Access is denied.' ) ) );
			}
			if ( preg_match( '#/messages/([^/?]+)(/attachments)?\?#', $url, $m ) && 'inbox' !== $m[1] && false === strpos( $url, '/mailFolders/' ) ) {
				$one = array_column( $box, null, 'id' )[ rawurldecode( $m[1] ) ];
				return $say( 200, isset( $m[2] ) ? array( 'value' => array() ) : $one );
			}
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			$from   = preg_match( '/receivedDateTime ge (\S+)/', $q['$filter'] ?? '', $m ) ? $m[1] : '';
			$fields = array_flip( explode( ',', $q['$select'] ?? '' ) );
			$found  = array_values( array_filter( $box, static function ( $l ) use ( $from ) { return $l['receivedDateTime'] >= $from; } ) );
			return $say( 200, array( 'value' => array_map( static function ( $l ) use ( $fields ) {
				return array_intersect_key( $l, $fields ); // only what was asked for
			}, array_slice( $found, 0, (int) ( $q['$top'] ?? 10 ) ) ) ) );
		};
	}

	/** Email-In is switched on: the Vault reads the mailbox and hands the answers over. */
	public function test_the_whole_way_through_the_vaults_reader(): void {
		$this->connected( true );
		$this->writes( 'Can you be there at 9?' );
		ZIM_Notifications::dispatch_due();
		$to   = array( array( 'emailAddress' => array( 'address' => self::address( $this->took[0] ) ) ) );
		$from = array( 'emailAddress' => array( 'address' => 'sam.example@example.com' ) );
		$body = static function ( $words ) { return array( 'contentType' => 'html', 'content' => $words ); };
		$box  = array(
			array( 'id' => 'AWAY', 'internetMessageId' => '<away@example.com>', 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 90 ), 'subject' => 'Re: New message', 'from' => $from, 'toRecipients' => $to, 'body' => $body( 'I am away until Monday.' ), 'internetMessageHeaders' => array( array( 'name' => 'Auto-Submitted', 'value' => 'auto-replied' ) ) ),
			array( 'id' => 'ANSWER', 'internetMessageId' => '<answer@example.com>', 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ), 'subject' => 'Re: New message', 'from' => $from, 'toRecipients' => $to, 'body' => $body( '<div dir="ltr">Yes.<div>At 9.</div></div>' ), 'internetMessageHeaders' => array( array( 'name' => 'Subject', 'value' => 'Re: New message' ) ) ),
		);
		$this->down    = false;
		$this->changed = array();
		$graph         = $this->mailbox( $box );
		add_filter( 'pre_http_request', $graph, 10, 3 );
		ZKV_Mailbox::poll( true );
		ZKV_Mailbox::poll( true );
		remove_filter( 'pre_http_request', $graph, 10 );
		$this->assertSame( "Yes.\nAt 9.", $this->last_words() );
		$this->assertSame( '2', (string) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zim_messages' ) . ' WHERE conversation_id = %d', $this->talk ), 'the question and one answer' );
	}

	/** Email-In is switched off: Messages looks into the mailbox itself, for answers alone, past whatever else waits there. */
	public function test_messages_own_reader_reads_past_letters_that_are_not_for_it(): void {
		if ( ! method_exists( 'ZKV_Mailbox', 'hold' ) ) {
			$this->markTestSkipped( 'This Knowledge Vault has no list for two readers.' );
		}
		$this->reads( null );
		delete_option( 'zim_email_reply_config' );
		$this->connected( false );
		$this->assertSame( 'not_read', ZIM_Email_Reply::state(), 'nobody has looked yet' );

		$box = array();
		for ( $i = 0; $i < 23; $i++ ) {
			$box[] = array( 'id' => "L$i", 'internetMessageId' => "<$i@example.org>", 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 9000 + 60 * $i ), 'subject' => 'A letter', 'from' => array( 'emailAddress' => array( 'address' => 'casey@example.org' ) ), 'toRecipients' => array(), 'body' => array( 'contentType' => 'text', 'content' => 'Hello' ) );
		}
		$box[] = array( 'id' => 'ANSWER', 'internetMessageId' => '<answer@example.com>', 'receivedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 600 ), 'subject' => 'Re: New message', 'from' => array( 'emailAddress' => array( 'address' => 'sam.example@example.com' ) ),
			'toRecipients' => array( array( 'emailAddress' => array( 'address' => 'documents+dm-' . ZIM_Email_Reply::mint( $this->talk, $this->sam, 1 ) . '@example.com' ) ) ), 'body' => array( 'contentType' => 'text', 'content' => 'Yes, at 9.' ) );
		$this->down    = false;
		$this->changed = array();
		$graph         = $this->mailbox( $box );
		add_filter( 'pre_http_request', $graph, 10, 3 );
		for ( $i = 0; $i < 4; $i++ ) {
			delete_option( ZIM_Email_Reply::SELF_POLL_TS_OPT ); // five minutes later
			ZIM_Email_Reply::self_poll();
		}
		$this->assertSame( 'Yes, at 9.', $this->last_words() );
		$this->assertSame( '1', (string) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zim_messages' ) . ' WHERE conversation_id = %d', $this->talk ), 'once' );
		$this->assertSame( array(), preg_grep( '#/messages/L#', $this->changed ), 'the other letters are left alone' );
		$this->assertSame( 'on', ZIM_Email_Reply::state() );

		$this->down = true;
		delete_option( ZIM_Email_Reply::SELF_POLL_TS_OPT );
		ZIM_Email_Reply::self_poll();
		$this->assertSame( 'on', ZIM_Email_Reply::state(), 'one look that failed' );
		$p       = get_option( ZIM_Email_Reply::SELF_PLACE_OPT );
		$p['at'] = time() - 2 * HOUR_IN_SECONDS;
		update_option( ZIM_Email_Reply::SELF_PLACE_OPT, $p );
		$this->assertSame( 'not_read', ZIM_Email_Reply::state(), 'and none that worked for an hour' );
		remove_filter( 'pre_http_request', $graph, 10 );
	}

	/** Email-In is switched on: the Vault is the reader, and says itself whether it reads. */
	public function test_the_vault_answers_for_its_own_reader(): void {
		$this->reads( null );
		$this->connected( true );
		update_option( ZIM_Email_Reply::SELF_PLACE_OPT, array( 'at' => time() ) );
		$this->assertFalse( ZIM_Email_Reply::mailbox_is_read(), 'it has not looked yet' );
		if ( method_exists( 'ZKV_Email_Ingest', 'is_reading' ) ) {
			update_option( ZKV_Mailbox::OPT_STATE, array( 'ok_at' => time(), 'last_result' => 'No new mail.' ) );
			$this->assertTrue( ZIM_Email_Reply::mailbox_is_read() );
		}
	}

	public function test_an_answer_that_cannot_be_taken_in_tells_the_person(): void {
		$this->writes( 'Can you be there at 9?' );
		ZIM_Notifications::dispatch_due();
		$at         = self::address( $this->took[0] );
		$before     = $this->last_words();
		$this->took = array();

		$r = $this->answer( $at, "> Can you be there at 9?\n\nSent from my iPhone" );
		$this->assertFalse( $r['ok'] );
		$this->assertCount( 1, $this->took, 'no words of their own' );
		$this->assertSame( 'sam.example@example.com', $this->took[0]['to'] );
		$this->assertStringContainsString( 'Alex Example', $this->took[0]['message'] );
		$this->assertStringContainsString( 'c=' . $this->talk, $this->took[0]['message'] );
		$this->assertStringNotContainsString( 'zim-dm:', $this->took[0]['message'], 'it is no message to answer' );

		$this->took = array();
		$r          = $this->answer( $at, 'Yes', array( 'from' => array( 'emailAddress' => array( 'address' => 'someone@example.org' ) ) ) );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( array( 'sam.example@example.com' ), array_column( $this->took, 'to' ), 'the person who was written to, never the other address' );
		$this->assertStringNotContainsString( 'someone@example.org', $this->took[0]['message'] );
		$this->assertSame( $before, $this->last_words() );

		$this->took = array();
		for ( $i = 0; $i < 9; $i++ ) {
			$this->answer( $at, '' );
		}
		$this->assertLessThanOrEqual( 5, count( $this->took ) + 2, 'a few times a day at most' );
	}

	public function test_an_automatic_reply_is_no_answer_and_gets_none(): void {
		$this->writes( 'Can you be there at 9?' );
		ZIM_Notifications::dispatch_due();
		$at         = self::address( $this->took[0] );
		$before     = $this->last_words();
		$this->took = array();
		foreach ( array(
			array( 'subject' => 'Automatic reply: [Example Co] New message from Alex Example' ),
			array( 'internetMessageHeaders' => array( array( 'name' => 'Auto-Submitted', 'value' => 'auto-replied' ) ) ),
			array( 'from' => array( 'emailAddress' => array( 'address' => 'MAILER-DAEMON@mail.example.org' ) ) ),
		) as $kind ) {
			$r = $this->answer( $at, 'I am away until Monday.', $kind );
			$this->assertFalse( $r['ok'], wp_json_encode( $kind ) );
		}
		$this->assertSame( $before, $this->last_words() );
		$this->assertSame( array(), $this->took );
		$this->assertTrue( $this->answer( $at, 'Yes', array( 'internetMessageHeaders' => array( array( 'name' => 'Auto-Submitted', 'value' => 'no' ) ) ) )['ok'] );
	}

	public function test_whoever_lost_the_app_answers_no_more(): void {
		$this->writes( 'Hello' );
		ZIM_Notifications::dispatch_due();
		$at         = self::address( $this->took[0] );
		$before     = $this->last_words();
		$this->took = array();
		( new WP_User( $this->sam ) )->set_role( 'subscriber' );
		$this->assertFalse( $this->answer( $at, 'Still here' )['ok'] );
		$this->assertSame( $before, $this->last_words() );
		$this->assertSame( array(), $this->took );
	}

	public function test_agreements_and_estimates_do_without_a_refused_reply_address_too(): void {
		$this->service = static function ( $email ) {
			return '' !== self::header( $email, 'Reply-To' ) ? 'The reply_to email does not contain a valid address.' : null;
		};
		$this->assertTrue( self::call( 'ZEST_Desk', 'from_site', $this->sam, 'morgan@example.org', 'Estimate', '<p>Hello</p>' ) );
		$this->assertCount( 2, $this->asked );
		$this->assertStringContainsString( '<sam.example@example.com>', self::header( $this->asked[0], 'Reply-To' ) );
		$this->assertCount( 1, $this->took );
		$this->service = static function () { return 'Too many requests.'; };
		$this->asked   = array();
		$this->assertFalse( self::call( 'ZEST_Desk', 'from_site', $this->sam, 'morgan@example.org', 'Estimate', '<p>Hello</p>' ) );
		$this->assertCount( 1, $this->asked, 'a customer\'s email is not repeated for another reason' );
	}

	/** Business Profile, Senders: each kind of email goes from its own sender, and everything else from the default one. */
	public function test_each_kind_of_email_goes_from_its_own_sender(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'mail' ), 5 );
		update_option( 'zdz_business_profile', array( 'senders' => array(
			'default'   => array( 'name' => 'Example Co', 'email' => 'office@example.com' ),
			'messaging' => array( 'name' => 'Example Team', 'email' => 'team@example.com' ),
			'alerts'    => array( 'name' => 'Example Notices', 'email' => 'notices@example.com' ),
		) ) );
		ZDZ_Business_Profile::flush();
		reset_phpmailer_instance();
		$this->writes( 'Hello' );
		ZIM_Notifications::dispatch_due();
		$last = static function () { return tests_retrieve_phpmailer_instance(); };
		$this->assertSame( array( 'team@example.com', 'Example Team' ), array( $last()->From, $last()->FromName ) );
		$router = new ReflectionMethod( 'ZDZ_Alert_Router', 'deliver_email' );
		$router->setAccessible( true );
		$this->assertTrue( $router->invoke( ( new ReflectionClass( 'ZDZ_Alert_Router' ) )->newInstanceWithoutConstructor(), $this->sam, 'x', 'A title', 'Words', array() ) );
		$this->assertSame( array( 'notices@example.com', 'Example Notices' ), array( $last()->From, $last()->FromName ) );
		wp_mail( 'casey@example.org', 'A notice of WordPress', 'Hello' );
		$this->assertSame( array( 'office@example.com', 'Example Co' ), array( $last()->From, $last()->FromName ) );
		wp_mail( 'casey@example.org', 'A form of another plugin', 'Hello', array( 'From: A form <form@example.org>' ) );
		$this->assertSame( array( 'office@example.com', 'Example Co' ), array( $last()->From, $last()->FromName ), 'the business sends it, as before' );
		reset_phpmailer_instance();
	}

	public function test_an_update_leaves_the_channels_as_the_administrator_made_them(): void {
		$channel = ZIM_Channels::get_by_slug( 'announcements' );
		$this->assertNotEmpty( $channel );
		ZIM_Channels::add_member( $channel->id, $this->alex, 'admin' );
		ZIM_Channels::add_member( $channel->id, $this->sam );
		ZIM_Channels::remove_member( $channel->id, $this->sam );
		$robin = $this->person( 'Robin Example' );
		$GLOBALS['wpdb']->delete( self::t( 'zim_members' ), array( 'conversation_id' => $channel->id, 'user_id' => $robin ) ); // came by a road that joins nobody

		ZIM_Channels::seed_defaults();

		$this->assertSame( 'admin', $this->value( 'SELECT role FROM ' . self::t( 'zim_members' ) . ' WHERE conversation_id = %d AND user_id = %d', $channel->id, $this->alex ) );
		$this->assertFalse( ZIM_Membership::is_member( $this->sam, $channel->id ), 'taken out by an administrator' );
		$this->assertTrue( ZIM_Membership::is_member( $robin, $channel->id ), 'whoever is missing joins' );

		ZIM_Channels::add_member( $channel->id, $this->sam );
		$this->assertTrue( ZIM_Membership::is_member( $this->sam, $channel->id ) );
		$GLOBALS['wpdb']->delete( self::t( 'zim_members' ), array( 'conversation_id' => $channel->id, 'user_id' => $this->sam ) );
		ZIM_Channels::seed_defaults();
		$this->assertTrue( ZIM_Membership::is_member( $this->sam, $channel->id ), 'put back by an administrator, so no longer left out' );
	}

	public function test_the_audit_file_has_the_rows(): void {
		wp_set_current_user( $this->alex );
		$id = ZIM_Channels::create( array( 'slug' => 'night-shift', 'name' => '#night-shift', 'created_by' => $this->alex ) );
		ZIM_Channels::add_member( $id, $this->sam );
		ZIM_Channels::remove_member( $id, $this->sam );
		$rows = array_values( array_filter( ZIM_Admin::audit_rows(), function ( $r ) { return $this->alex === $r[1]; } ) );
		$by   = array_column( $rows, null, 2 );
		$this->assertStringContainsString( 'night-shift', $by['zim_channel_created'][3] );
		$this->assertStringContainsString( "Removed user {$this->sam} ", $by['zim_channel_member_removed'][3] );
		$this->assertLessThan( 120, abs( time() - (int) strtotime( $by['zim_channel_created'][0] . ' UTC' ) ) );
	}
}
