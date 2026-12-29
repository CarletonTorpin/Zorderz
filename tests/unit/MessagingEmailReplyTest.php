<?php
/**
 * Messaging: replying to a message e-mail (ZIM_Email_Reply) - how a reply finds its conversation, and who may post.
 *
 *   - The routing token is signed (HMAC-SHA256 under the site's own secret) and checked in constant time: a token
 *     edited by one character, made under another secret, or of another shape is refused.
 *   - The token is found in a plus-tagged recipient address (its case kept) or in the in-body marker.
 *   - Only the person the e-mail went to may reply into the conversation: a forward is never posted as them.
 *   - The reply posted is the person's new words, in their own lines, as each mail program sends them: quoted history,
 *     signatures and the marker are taken out, and "On it!" or "From: 12 Main St" is not taken for a quoted email.
 *   - An automatic reply is no answer.
 *   - The reply address is built from the configured mailbox. There is none without one, none that no mail service would
 *     take, and none while nobody reads the mailbox. The token is short, and the longer one of older emails is still read.
 *
 * Made-up data (example.com addresses).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/messaging-test-doubles.php';

final class MessagingEmailReplyTest extends TestCase {

	protected function setUp(): void {
		zdz_test_msg_reset();
		$GLOBALS['zdz_test_options']['zim_email_reply_secret'] = str_repeat( 'a1', 32 );
	}

	protected function tearDown(): void {
		zdz_test_msg_teardown();
	}

	private static function graph( array $to, string $body, string $from = 'sam@example.com', string $type = 'text' ): array {
		return array(
			'toRecipients' => array_map( function ( $a ) { return array( 'emailAddress' => array( 'address' => $a ) ); }, $to ),
			'from'         => array( 'emailAddress' => array( 'address' => $from ) ),
			'body'         => array( 'contentType' => $type, 'content' => $body ),
		);
	}

	public function test_a_token_routes_to_exactly_what_it_was_minted_for(): void {
		$t = ZIM_Email_Reply::mint( 70, 42, 900 );
		$this->assertSame( array( 'conversation_id' => 70, 'recipient_user_id' => 42, 'message_id' => 900 ), ZIM_Email_Reply::verify( $t ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $t, 'safe in an address' );
	}

	public function test_an_edited_or_foreign_token_is_refused(): void {
		$t = ZIM_Email_Reply::mint( 70, 42, 900 );
		list( $p, $s ) = explode( '.', $t, 2 );
		$forged = rtrim( strtr( base64_encode( 'v1:70:43:900' ), '+/', '-_' ), '=' ) . '.' . $s;
		$this->assertFalse( ZIM_Email_Reply::verify( $forged ), 'another recipient under the same signature' );
		$this->assertFalse( ZIM_Email_Reply::verify( $p . '.' . substr( $s, 0, -1 ) . ( 'A' === substr( $s, -1 ) ? 'B' : 'A' ) ), 'one character changed' );
		$this->assertFalse( ZIM_Email_Reply::verify( $p ), 'no signature' );
		$this->assertFalse( ZIM_Email_Reply::verify( '' ) );
		$GLOBALS['zdz_test_options']['zim_email_reply_secret'] = str_repeat( 'b2', 32 );
		$this->assertFalse( ZIM_Email_Reply::verify( $t ), 'another site\'s secret' );
		$v2 = rtrim( strtr( base64_encode( 'v2:70:42:900' ), '+/', '-_' ), '=' );
		$sig = rtrim( strtr( base64_encode( hash_hmac( 'sha256', 'v2:70:42:900', str_repeat( 'b2', 32 ), true ) ), '+/', '-_' ), '=' );
		$this->assertFalse( ZIM_Email_Reply::verify( $v2 . '.' . $sig ), 'a well-signed token of another shape' );
	}

	public function test_the_token_is_found_in_the_address_or_the_body(): void {
		$t = ZIM_Email_Reply::mint( 70, 42, 900 );
		$m = self::graph( array( 'app+DM-' . $t . '@example.com' ), 'Thanks' );
		$this->assertSame( $t, ZIM_Email_Reply::extract_token_from_recipients( $m ), 'tag matched in any case, token case kept' );
		$this->assertTrue( ZIM_Email_Reply::message_is_dm_reply( $m ) );
		$b = self::graph( array( 'app@example.com' ), '<p>Thanks</p><span>' . ZIM_Email_Reply::body_marker( $t ) . '</span>', 'sam@example.com', 'html' );
		$this->assertSame( $t, ZIM_Email_Reply::extract_token_from_body( $b['body']['content'] ) );
		$this->assertTrue( ZIM_Email_Reply::message_is_dm_reply( $b ) );
		$this->assertFalse( ZIM_Email_Reply::message_is_dm_reply( self::graph( array( 'app@example.com' ), 'An invoice is attached.' ) ), 'ordinary mail is left for the vault' );
		$this->assertSame( '', ZIM_Email_Reply::extract_token_from_recipients( self::graph( array( 'app+dm-<script>@example.com' ), '' ) ) );
	}

	public function test_only_the_person_it_went_to_may_reply(): void {
		$this->assertTrue( ZIM_Email_Reply::sender_is_recipient( 'Sam@Example.com', 'sam@example.com' ) );
		$this->assertFalse( ZIM_Email_Reply::sender_is_recipient( 'quinn@example.com', 'sam@example.com' ), 'a forward' );
		$this->assertFalse( ZIM_Email_Reply::sender_is_recipient( '', 'sam@example.com' ) );
		$this->assertFalse( ZIM_Email_Reply::sender_is_recipient( 'sam@example.com', '' ) );
		$r = ZIM_Email_Reply::handle_graph_message( self::graph( array( 'app@example.com' ), 'no token here' ) );
		$this->assertFalse( $r['ok'] );
		$r = ZIM_Email_Reply::handle_graph_message( self::graph( array( 'app+dm-AAAA.BBBB@example.com' ), 'forged' ) );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 'token failed verification', $r['reason'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserted, 'nothing posted' );
	}

	public function test_the_reply_is_the_persons_new_words(): void {
		$t    = ZIM_Email_Reply::mint( 70, 42, 900 );
		$text = "Sounds good, see you at 9.\n\nOn Tue, Morgan wrote:\n> Can you come by?\n" . ZIM_Email_Reply::body_marker( $t );
		$this->assertSame( 'Sounds good, see you at 9.', ZIM_Email_Reply::extract_reply_text( $text, 'text' ) );
		$this->assertSame( 'Yes.', ZIM_Email_Reply::extract_reply_text( "Yes.\n--\nSam\n555-0100", 'text' ), 'signature taken off' );
		$html = '<div>On my way</div><blockquote>Earlier message</blockquote>';
		$this->assertSame( 'On my way', ZIM_Email_Reply::extract_reply_text( $html, 'html' ) );
	}

	/** What people wrote, and what their mail program made of it. */
	public static function answers(): array {
		$on = 'On Mon, Dec 28, 2026 at 9:15 AM Alex Example via Example Co &lt;<a href="mailto:office@example.com">office@example.com</a>&gt; wrote:';
		return array(
			'Gmail, two lines'             => array( 'html', "The parts are on the truck.\nBack at 5.", '<div dir="ltr">The parts are on the truck.<div>Back at 5.</div></div><br><div class="gmail_quote"><div dir="ltr" class="gmail_attr">' . $on . '<br></div><blockquote class="gmail_quote">You have a new message</blockquote></div>' ),
			'iPhone, two lines, signature' => array( 'html', "The parts are on the truck.\nBack at 5.", '<html><head><meta charset="utf-8"></head><body dir="auto">The parts are on the truck.<div>Back at 5.<br id="lineBreakAtBeginningOfSignature"><div dir="ltr">Sent from my iPhone</div><div dir="ltr"><br><blockquote type="cite">On Dec 28, 2026, at 9:15 AM, Example Co &lt;office@example.com&gt; wrote:<br><br></blockquote></div></div></body></html>' ),
			'Outlook, an empty line'       => array( 'html', "Hello Alex,\n\nYes.", "<div class=WordSection1><p class=MsoNormal>Hello Alex,<o:p></o:p></p><p class=MsoNormal><o:p>&nbsp;</o:p></p><p class=MsoNormal>Yes.<o:p></o:p></p><div style='border-top:solid'><p class=MsoNormal><b>From:</b> Example Co &lt;office@example.com&gt;<br><b>Sent:</b> Monday, December 28, 2026 9:15 AM<br><b>To:</b> Sam Example<br><b>Subject:</b> New message</p></div><p>You have a new message</p></div>" ),
			'a source broken into lines'   => array( 'html', 'One line that the source breaks.', "<p>One line\r\nthat the\tsource\nbreaks.</p>" ),
			'preformatted'                 => array( 'html', "a 1\nb 2", "<pre>a 1\nb 2</pre>" ),
			'text, the line cut in two'    => array( 'text', 'On it!', "On it!\n\nOn Mon, Dec 28, 2026 at 9:15 AM Alex Example via Example Co\n<office@example.com> wrote:\n\n> You have a new message" ),
			'text, cut right below'        => array( 'text', "On it!\nSee you at 9:15", "On it!\nSee you at 9:15\nOn Mon, Dec 28, 2026 at 9:15 AM Alex Example <\noffice@example.com> wrote:\n> You have a new message" ),
			'an address of a street'       => array( 'text', "From: 12 Main St\nTo: 14 Main St", "From: 12 Main St\nTo: 14 Main St" ),
			'the customer wrote'           => array( 'text', "On the invoice the customer wrote:\nleave it at the gate", "On the invoice the customer wrote:\nleave it at the gate" ),
			'the customer wrote, a day'    => array( 'text', "On 12/28 the customer wrote:\nleave it at the gate", "On 12/28 the customer wrote:\nleave it at the gate" ),
			'a customer\'s details'        => array( 'text', "Name: Casey Example\nEmail: casey@example.com\nPhone: 555-0100", "Name: Casey Example\nEmail: casey@example.com\nPhone: 555-0100\n-- \nSam" ),
			'plain Outlook'                => array( 'text', 'Yes.', "Yes.\n\nFrom: Example Co <office@example.com>\nSent: Monday, December 28, 2026 9:15 AM\nTo: Sam Example\nSubject: New message\n\nYou have a new message" ),
			'a street above plain Outlook' => array( 'text', "Two pieces.\nFrom: 12 Main St", "Two pieces.\nFrom: 12 Main St\nFrom: Example Co <office@example.com>\nSent: Monday, December 28, 2026 9:15 AM\nTo: Sam Example\nSubject: New message" ),
			'an old Outlook'               => array( 'text', 'Yes.', "Yes.\n-----Original Message-----\nYou have a new message" ),
			'Outlook for a phone'          => array( 'text', 'Yes.', "Yes.\n\nGet Outlook for iOS\n________________________________\nFrom: Example Co <office@example.com>\nSent: Monday, December 28, 2026 9:15 AM\nTo: Sam Example\nSubject: New message\n\nYou have a new message" ),
			'Gmail in German'              => array( 'html', 'Bin um 9 da.', '<div dir="ltr">Bin um 9 da.</div><br><div class="gmail_quote"><div class="gmail_attr">Am Mo., 28. Dez. 2026 um 09:15 Uhr schrieb Alex Example via Example Co &lt;office@example.com&gt;:<br></div><blockquote>You have a new message</blockquote></div>' ),
			'Outlook in German'            => array( 'text', 'Ja.', "Ja.\n\nVon: Example Co <office@example.com>\nGesendet: Dienstag, 29. Dezember 2026 09:15\nAn: Sam Example\nBetreff: New message" ),
			'Gmail in French'              => array( 'text', 'Oui.', "Oui.\n\nLe lun. 28 déc. 2026 à 09:15, Alex Example <office@example.com> a\nécrit :\n\n> You have a new message" ),
			'a language nobody listed'     => array( 'text', 'Ano.', "Ano.\n\npo 28. 12. 2026 v 9:15 odesílatel Example Co <office@example.com> napsal:\n> You have a new message" ),
			'Outlook in Czech'             => array( 'text', 'Ano.', "Ano.\n\nOd: Example Co <office@example.com>\nOdesláno: pondělí 28. prosince 2026 10:15\nKomu: Sam\nPředmět: New message\n\nYou have a new message" ),
			'Outlook in Finnish'           => array( 'text', 'Joo.', "Joo.\n\nLähettäjä: Example Co\nLähetetty: tiistai 29. joulukuuta 2026 10.15\nVastaanottaja: Sam\nAihe: New message\n\nYou have a new message" ),
			'Outlook in Russian'           => array( 'text', 'Да.', "Да.\n\nОт: Example Co <office@example.com>\nОтправлено: 28 декабря 2026 г. 10:15\nКому: Sam\nТема: New message\n\nYou have a new message" ),
			'Outlook in Turkish'           => array( 'text', 'Evet.', "Evet.\n\nKimden: Example Co <office@example.com>\nGönderildi: 28 Aralık 2026 Pazartesi 10:15\nKime: Sam\nKonu: New message\n\nYou have a new message" ),
			'Gmail in Japanese'            => array( 'text', 'はい。', "はい。\n\n2026年12月28日(月) 10:15 Example Co <office@example.com>:\n\n> You have a new message" ),
			'below the quoted lines'       => array( 'text', 'Yes, but at 10.', "On Mon, Dec 28, 2026 at 9:15 AM Example Co <office@example.com> wrote:\n> Can you be there at 9?\n\nYes, but at 10." ),
			'between the quoted lines'     => array( 'text', "See my answers below.\n\nYes, but at 10.\nNo, it is broken.", "See my answers below.\n\nOn Mon, Dec 28, 2026 at 9:15 AM Example Co <office@example.com> wrote:\n> Can you be there at 9?\nYes, but at 10.\n> And bring the ladder?\nNo, it is broken.\n-- \nSam Example" ),
			'between them, in Gmail'       => array( 'html', "Yes, but at 10.\n\nNo, it is broken.", '<div dir="ltr"><div class="gmail_attr">' . $on . '<br></div><blockquote class="gmail_quote">Can you be there at 9?<br></blockquote><div>Yes, but at 10.</div><blockquote class="gmail_quote"><div>And bring the ladder?</div><div>The long one.</div></blockquote><div>No, it is broken.</div></div>' ),
			'words under "Sent from"'      => array( 'text', "Yes.\nAnd bring the ladder.", "Yes.\nSent from my iPhone\nAnd bring the ladder.\n\n> Can you?" ),
			'"Sent from" in an answer'     => array( 'text', 'Sent from my truck: be there at 10, gate is open', 'Sent from my truck: be there at 10, gate is open' ),
			'a list below two dashes'      => array( 'text', "Two things:\n--\n1. ladder\n2. paint", "Two things:\n--\n1. ladder\n2. paint" ),
			'a rule in an answer'          => array( 'text', "Prices:\n__________\nlamp 20\nshelf 30", "Prices:\n__________\nlamp 20\nshelf 30" ),
			'a French order'               => array( 'text', "De: 20 lampes\nObjet: le bureau", "De: 20 lampes\nObjet: le bureau" ),
			'three lines of a road'        => array( 'text', "From: 12 Main St\nTo: 14 Main St\nDate: Friday", "From: 12 Main St\nTo: 14 Main St\nDate: Friday" ),
			'the day before the cut line'  => array( 'text', 'On 12/28 at 5', "On 12/28 at 5\nMon, Dec 28, 2026 at 9:15 AM Alex Example via Example Co\n<office@example.com> wrote:\n> Can you?" ),
			'nothing of their own'         => array( 'text', '', "> You have a new message\n\nSent from my iPhone" ),
			'a photo alone'                => array( 'html', '', '<div><img src="cid:1"></div>' ),
		);
	}

	/** @dataProvider answers */
	public function test_an_answer_reads_as_it_was_written( string $type, string $want, string $body ): void {
		$this->assertSame( $want, ZIM_Email_Reply::extract_reply_text( $body, $type ) );
	}

	/** The email that is answered is known, so what only looks like a quoted line stays, and what is left out is said. */
	public function test_an_answer_beside_the_email_it_answers(): void {
		$sent = "You have a new message from Alex Example on Example Co:\n\n--------------------\nCan you be there at 9, and bring the long ladder and the small box of paint?\n--------------------\n\nReply to this email and your response will be sent back to Alex Example as a direct message.\n\nOpen in app: https://app.example.com/?c=70\n";
		$head = "\n\nFrom: Example Co <office@example.com>\nSent: Monday, December 28, 2026 9:15 AM\nTo: Sam Example\nSubject: New message\n\n";
		$read = static function ( $body ) use ( $sent ) { return array_values( ZIM_Answer_Text::read( $body, 'text', $sent, 'Sam Example' ) ); };
		$on   = "On Mon, Dec 28, 2026 at 9:15 AM Example Co <office@example.com> wrote:\n";
		$this->assertSame( array( 'Yes.', false ), $read( 'Yes.' . $head . $sent ), 'Outlook marks nothing' );
		$this->assertSame( array( 'Yes.', false ), $read( 'Yes.' . $head . str_replace( 'https://app.example.com/?c=70', 'https://safe.example.net/?url=app', $sent ) ), 'a link that a mail service changed' );
		$this->assertSame( array( 'See below.', true ), $read( 'See below.' . $head . str_replace( "paint?\n", "paint?\nYes, but at 10.\n", $sent ) ), 'words among lines without a mark: not lost in silence' );
		$this->assertSame( array( '', true ), $read( $head . $sent . "\nYes, but at 10." ) );
		$this->assertSame( array( '> 36 inches is too wide' . "\nso take 30", false ), $read( "> 36 inches is too wide\nso take 30" ), 'no line of the email: no quote' );
		$this->assertSame( array( "On 12/28/2026 Casey <casey@example.com> wrote:\nleave it at the gate", false ), $read( "On 12/28/2026 Casey <casey@example.com> wrote:\nleave it at the gate" ), 'somebody else\'s words, passed on' );
		$this->assertSame( array( "Yes.", false ), $read( "Yes.\n\n" . $on . "> Can you be there at 9, and bring the long ladder and the small box of\npaint?" ), 'a long line cut in two, its second half without a mark' );
		$this->assertSame( array( "Yes.\n\npaint is there", false ), $read( "Yes.\n\n" . $on . "> Can you be there at 9, and bring the long ladder and the small box of\npaint?\npaint is there" ) );
		$this->assertSame( array( 'Ano.', false ), $read( "Ano.\n\nKdo: Example Co\nKdy: 28. 12.\nCo: New message\n\n" . $sent ), 'a head nobody listed' );
		$this->assertSame( array( "Yes.\n--\nCheers", false ), $read( "Yes.\n--\nCheers" ) );
		$this->assertSame( array( 'Yes.', false ), $read( "Yes.\n--\nSam" ), 'the person\'s name: a signature' );
	}

	public function test_a_sender_the_mail_service_found_false(): void {
		$say = static function ( ...$lines ) {
			return ZIM_Email_Reply::refuted( array( 'internetMessageHeaders' => array_map( static function ( $l ) { return array( 'name' => 'Authentication-Results', 'value' => $l ); }, $lines ) ) );
		};
		$this->assertSame( 'dmarc=fail', $say( 'spf=fail smtp.mailfrom=other.example; dkim=none; dmarc=fail action=none header.from=example.com' ) );
		$this->assertSame( 'dmarc=fail', $say( 'spf=pass smtp.mailfrom=other.example; dkim=pass header.d=other.example;dmarc=fail header.from=example.com' ), 'signed by somebody else' );
		$this->assertSame( 'spf=fail, dkim=none', $say( 'spf=fail (sender IP is 192.0.2.1) smtp.mailfrom=example.com; dkim=none (message not signed) header.d=none;dmarc=none' ) );
		$this->assertNotSame( '', $say( 'spf=softfail; dkim=fail (body hash did not verify); dmarc=none' ), 'both failed' );
		foreach ( array(
			'spf=pass smtp.mailfrom=example.com; dkim=pass header.d=example.com;dmarc=pass action=none',
			'spf=fail smtp.mailfrom=forwarder.example; dkim=pass header.d=example.com;dmarc=pass', // sent on by another mailbox
			'spf=softfail smtp.mailfrom=example.com; dkim=none (message not signed); dmarc=none', // a small business that has set up nothing
			'dkim=none (message not signed) header.d=none;dmarc=none action=none header.from=example.com', // inside one business
		) as $good ) {
			$this->assertSame( '', $say( $good ), $good );
		}
		$this->assertSame( '', $say( 'spf=pass; dkim=pass; dmarc=pass', 'dmarc=fail' ), 'the first line is of the last server' );
		$this->assertSame( 'dmarc=fail', $say( 'dmarc=fail', 'spf=pass; dkim=pass; dmarc=pass' ), 'and one that came with the letter counts for nothing' );
		$this->assertSame( '', ZIM_Email_Reply::refuted( array() ), 'no head: as before' );
	}

	public function test_the_token_fits_an_address(): void {
		$most = 4294967295;
		$t    = ZIM_Email_Reply::mint( $most, $most, $most );
		$this->assertSame( 45, strlen( $t ) );
		$this->assertSame( array( 'conversation_id' => $most, 'recipient_user_id' => $most, 'message_id' => $most ), ZIM_Email_Reply::verify( $t ) );
		$this->assertLessThanOrEqual( 64, strlen( 'fifteen.letters+dm-' . $t ) );
		$t = ZIM_Email_Reply::mint( 45, 24, 2345 );
		$this->assertLessThanOrEqual( 32, strlen( $t ), 'with the numbers of every day there is room for 28 characters of a mailbox\'s name' );
		$this->assertMatchesRegularExpression( '/^[a-z0-9-]+\.[a-z0-9]+$/', $t, 'small letters, and the one dot by which it is known for a token' );
		$this->assertNotFalse( ZIM_Email_Reply::verify( strtoupper( $t ) ), 'a mail system may write it as it likes' );
		$seen = array();
		foreach ( array( array( 1, 12, 3 ), array( 11, 2, 3 ), array( 1, 1, 23 ), array( 0, 0, 0 ) ) as $ids ) {
			$seen[] = ZIM_Email_Reply::mint( ...$ids );
		}
		$this->assertSame( $seen, array_unique( $seen ) );
	}

	public function test_an_email_of_an_older_version_can_still_be_answered(): void {
		$b64 = static function ( $s ) { return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); };
		$old = $b64( 'v1:70:42:900' ) . '.' . $b64( hash_hmac( 'sha256', 'v1:70:42:900', str_repeat( 'a1', 32 ), true ) );
		$this->assertSame( array( 'conversation_id' => 70, 'recipient_user_id' => 42, 'message_id' => 900 ), ZIM_Email_Reply::verify( $old ) );
		$this->assertSame( $old, ZIM_Email_Reply::extract_token_from_recipients( self::graph( array( 'app+dm-' . $old . '@example.com' ), '' ) ), 'its capitals count' );
	}

	public function test_a_damaged_token_is_an_answer_that_is_refused_not_a_document(): void {
		$t = ZIM_Email_Reply::mint( 70, 42, 900 );
		$m = self::graph( array( 'app+dm-' . substr( $t, 0, -3 ) . '@example.com' ), 'Private words' );
		$this->assertTrue( ZIM_Email_Reply::message_is_dm_reply( $m ) );
		$this->assertSame( 'token failed verification', ZIM_Email_Reply::handle_graph_message( $m )['reason'] );
		$other = ZIM_Email_Reply::mint( 70, 43, 900 );
		$this->assertFalse( ZIM_Email_Reply::verify( strstr( $other, '.', true ) . strstr( $t, '.' ) ), 'another recipient under the same signature' );
	}

	public function test_the_reply_address_needs_a_mailbox_that_is_read_and_a_name_that_fits(): void {
		$t = ZIM_Email_Reply::mint( 70, 42, 900 );
		ZIM_Email_Reply::$reads = true;
		$this->assertSame( '', ZIM_Email_Reply::reply_address_for_token( $t ), 'nothing to mint from' );
		$this->assertFalse( ZIM_Email_Reply::outbound_ready() );
		$this->assertSame( 'no_mailbox', ZIM_Email_Reply::state() );
		$GLOBALS['zdz_test_options']['zim_email_reply_config'] = array( 'mailbox_base' => 'app', 'mail_domain' => 'example.com' );
		$this->assertSame( 'app+dm-' . $t . '@example.com', ZIM_Email_Reply::reply_address_for_token( $t ) );
		$this->assertTrue( ZIM_Email_Reply::outbound_ready() );
		$this->assertSame( 'on', ZIM_Email_Reply::state() );

		ZIM_Email_Reply::$reads = false;
		$this->assertSame( '', ZIM_Email_Reply::reply_address_for_token( $t ), 'an answer would lie there unseen' );
		$this->assertSame( 'not_read', ZIM_Email_Reply::state() );

		ZIM_Email_Reply::$reads = true;
		$GLOBALS['zdz_test_options']['zim_email_reply_config']['mailbox_base'] = 'documents-for-the-office';
		$this->assertNotSame( '', ZIM_Email_Reply::reply_address_for_token( $t ), '24 characters' );
		$GLOBALS['zdz_test_options']['zim_email_reply_config']['mailbox_base'] = 'documents-for-the-whole-front-office';
		$this->assertSame( '', ZIM_Email_Reply::reply_address_for_token( $t ), 'no mail service takes 65 characters before the @' );
		$this->assertSame( 'too_long', ZIM_Email_Reply::state() );
		$GLOBALS['zdz_test_options']['zim_email_reply_config']['enabled'] = false;
		$this->assertSame( 'off', ZIM_Email_Reply::state() );
	}

	public function test_the_name_beside_the_address(): void {
		$this->assertSame( 'Example Alex via Example & Co', ZIM_Notifications::reply_name( 'Example, Alex', 'Example & Co' ) );
		$this->assertSame( 'Example Co', ZIM_Notifications::reply_name( '', 'Example Co' ) );
		$this->assertSame( 'Alex', ZIM_Notifications::reply_name( 'Alex', '' ) );
		$long = ZIM_Notifications::reply_name( str_repeat( 'ü', 80 ), str_repeat( 'Example ', 12 ) );
		$this->assertSame( 70, mb_strlen( $long ) );
		$this->assertStringContainsString( ' via Example', $long, 'the business is still named' );
	}

	public function test_what_a_machine_sent(): void {
		$m = self::graph( array( 'app@example.com' ), 'I am away.' );
		$this->assertFalse( ZIM_Email_Reply::is_automatic( $m + array( 'subject' => 'Re: [Example Co] New message from Alex' ) ) );
		$this->assertFalse( ZIM_Email_Reply::is_automatic( $m + array( 'subject' => 'Re: Automatic reply settings' ) ) );
		foreach ( array( 'Absence du bureau : x', 'Fuera de la oficina: x', 'Fuori sede: x', 'Abwesenheitsnotiz: x', 'Otomatik Yanıt: x', '自動応答: x', 'Out of office Re: x', 'Undeliverable: x', 'Delivery Status Notification (Failure)', 'Unzustellbar: x', 'Vacation: [Example Co] New message', 'Abwesend: Re: x', 'Afwezig: [Example Co] x', 'I am on vacation Re: x' ) as $s ) {
			$this->assertTrue( ZIM_Email_Reply::is_automatic( $m + array( 'subject' => $s ) ), $s );
		}
		foreach ( array( 'Vacation: the rules for 2027', 'Auto: insurance', 'Out of office stock list', 'Automatic response time of the pump', 'Absence list', 'Leave it at the gate' ) as $s ) {
			$this->assertFalse( ZIM_Email_Reply::is_automatic( $m + array( 'subject' => $s ) ), $s );
		}
		foreach ( array( 'Automatic reply: New message', 'Out of Office: New message', 'Auto-Reply: x', 'Automatische Antwort: x', 'Réponse automatique : x', 'Respuesta automática: x' ) as $s ) {
			$this->assertTrue( ZIM_Email_Reply::is_automatic( $m + array( 'subject' => $s ) ), $s );
		}
		foreach ( array( array( 'Auto-Submitted', 'auto-replied', true ), array( 'auto-submitted', 'No', false ), array( 'Precedence', 'bulk', true ), array( 'X-Autoreply', 'yes', true ), array( 'Subject', 'auto', false ) ) as $h ) {
			$this->assertSame( $h[2], ZIM_Email_Reply::is_automatic( $m + array( 'internetMessageHeaders' => array( array( 'name' => $h[0], 'value' => $h[1] ) ) ) ), $h[0] . ' ' . $h[1] );
		}
	}
}
