<?php
/**
 * Surveys: the review e-mail in the business's own words, and what an Identity Pack may set for the
 * e-mails and the batches.
 *
 *   - with nothing set, the e-mail is Core's, word for word;
 *   - a business words the subject, the message and the two buttons itself, one at a time, on the
 *     settings screen, in a pack (voice.yml, surveys.invite) or on a filter; {business} and {work}
 *     are filled in; everything is plain text and the subject stays on one line;
 *   - a pack sets how long one e-mail holds an address (never under 180 days), whether a batch reads
 *     the site's own copies first, and how old a copy may be.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/surveys-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once __DIR__ . '/support/people-on-the-books.php';
zsv220_load( array( 'db', 'settings', 'budget', 'owed', 'note-reader', 'send-once', 'survey-manager', 'admin', 'pack' ) );

/** A manager whose mail goes nowhere: what would have left is kept. */
if ( ! class_exists( 'ZSV220_Words_Mailer' ) ) {
	class ZSV220_Words_Mailer extends ZSV_Survey_Manager {
		public $out = array();
		public function __construct() {}
		protected function deliver( string $to, string $subject, string $body, array $headers ): bool {
			$this->out = array( 'to' => $to, 'subject' => $subject, 'body' => $body );
			return true;
		}
	}
}

final class SurveysInviteWordsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array(
			'blogname'                    => 'Example Co',
			'admin_email'                 => 'office@example.com',
			'zsv_review_url_primary'      => 'https://reviews.example.com/deep',
			'zsv_review_url_custom'       => 'https://reviews.example.com/page',
			'zsv_review_deeplink_domains' => array( 'mail.example.com' ),
		);
		unset( $GLOBALS['zdz_test_filters']['zsv_invite_words'] );
		$GLOBALS['wpdb'] = new ZSV220_DB();   // nobody is left out of surveys
		$this->forget_profile();
		zdz_test_people( array( 'Casey Thornberry', 'Robin Glass' ), array( 'Alex Example' ) );
	}

	protected function tearDown(): void {
		ZSV_Invite::$ask     = null;
		ZSV_Invite::$outside = false;
		zdz_test_people_forget();
		unset( $GLOBALS['wpdb'] );
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters']['zsv_invite_words'], $GLOBALS['zdz_test_filters']['zdz_identity_pack_consumers'], $GLOBALS['zdz_test_filters']['zsv_copies_first'] );
		$this->forget_profile();
	}

	private function forget_profile(): void {
		if ( method_exists( 'ZDZ_Business_Profile', 'flush' ) ) {
			ZDZ_Business_Profile::flush();
		}
	}

	private function sent( array $lead = array() ): array {
		$m = new ZSV220_Words_Mailer();
		$r = $m->send_invite( $lead + array( 'id' => 1, 'email' => 'sam@example.com', 'first_name' => 'Sam', 'last_name' => 'Example', 'operator_status' => 'satisfied', 'work_description' => 'New gate; Two hinges' ) );
		$this->assertTrue( $r['sent'], $r['reason'] );
		$plain = trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $m->out['body'] ), ENT_QUOTES ) ) );
		return array( 'subject' => $m->out['subject'], 'text' => $plain, 'html' => $m->out['body'] );
	}

	/* ── the e-mail ─────────────────────────────────────────────── */

	public function test_with_nothing_set_the_email_is_cores_word_for_word(): void {
		$got = $this->sent();
		$this->assertSame( 'Example Co: how did we do?', $got['subject'] );
		$this->assertSame( 'Hi Sam Example, Thanks for choosing Example Co. Would you take a moment to tell us how it went? Rate your experience', $got['text'] );
		$this->assertStringContainsString( 'href="https://reviews.example.com/page"', $got['html'] );
		$got = $this->sent( array( 'email' => 'sam@mail.example.com', 'first_name' => '', 'last_name' => '' ) );
		$this->assertSame( 'Hello, Thanks for choosing Example Co. Would you take a moment to tell us how it went? Leave a review', $got['text'], 'the other button for the other page' );
	}

	public function test_a_business_words_it_itself_one_part_at_a_time(): void {
		$GLOBALS['zdz_test_options']['zsv_invite_words'] = array( 'subject' => 'A word about {work}?', 'button_rate' => 'Tell us' );
		$got = $this->sent();
		$this->assertSame( 'A word about your recent service?', $got['subject'], 'never the invoice\'s own lines' );
		$this->assertStringEndsWith( 'tell us how it went? Tell us', $got['text'], 'what it did not word stays Core\'s' );
		$GLOBALS['zdz_test_options']['zsv_invite_words']['message'] = '{business} thanks you for {work}. {other} stays.';
		$this->assertStringContainsString( 'Example Co thanks you for your recent service. {other} stays.', $this->sent( array( 'work_description' => '' ) )['text'], 'no work on the invoice: the plain phrase' );
		$GLOBALS['zdz_test_options']['zsv_invite_words']['signoff'] = 'Thank you, Casey at {business}';
		$this->assertStringEndsWith( 'Tell us Thank you, Casey at Example Co', $this->sent()['text'], 'a sign-off, when the business has one' );
	}

	public function test_a_filter_has_the_last_word_and_is_checked_too(): void {
		$GLOBALS['zdz_test_options']['zsv_invite_words'] = array( 'subject' => 'Stored' );
		$GLOBALS['zdz_test_filters']['zsv_invite_words'] = static function ( $w ) { return array( 'subject' => $w['subject'] . ' and filtered', 'message' => '<b>no</b>', 'x' => 'y' ); };
		$words = ZSV_Settings::invite_words();
		$this->assertSame( 'Stored and filtered', $words['subject'] );
		$this->assertSame( ZSV_Settings::invite_defaults()['message'], $words['message'] );
		$this->assertSame( array( 'subject', 'message', 'button_review', 'button_rate', 'signoff', 'subject_rate', 'message_rate', 'no_account', 'last_line' ), array_keys( $words ) );
		$GLOBALS['zdz_test_filters']['zsv_invite_words'] = static function () { return 'nothing'; };
		$this->assertSame( 'Stored', ZSV_Settings::invite_words()['subject'] );
	}

	public function test_words_and_what_fills_them_are_plain_text(): void {
		foreach ( array( '<b>x</b>', "two\nlines", str_repeat( 'x', 151 ), array( 'x' ), null ) as $bad ) {
			$this->assertNull( ZSV_Settings::invite_word( 'subject', $bad ) );
		}
		$this->assertNull( ZSV_Settings::invite_word( 'footer', 'x' ), 'there is no such part' );
		$this->assertSame( str_repeat( 'é', 150 ), ZSV_Settings::invite_word( 'subject', ' ' . str_repeat( 'é', 150 ) . ' ' ), 'letters are counted, not bytes' );
		$GLOBALS['zdz_test_options']['zsv_invite_words'] = array( 'subject' => 'About {work}', 'message' => 'For {work}' );
		$got = $this->sent( array( 'work_phrase' => "A <i>gate</i>\r\nBcc: other@example.com" ) );
		$this->assertSame( 'About A <i>gate</i> Bcc: other@example.com', $got['subject'], 'one line, whatever an invoice says' );
		$this->assertStringContainsString( 'For A &lt;i&gt;gate&lt;/i&gt; Bcc: other@example.com', $got['html'], 'and text in the message' );
	}

	public function test_the_settings_screen_keeps_only_what_can_be_used(): void {
		$this->assertSame( array( 'subject' => 'Hello {business}' ), ZSV_Admin::sanitize_invite_words( array( 'subject' => ' Hello {business} ', 'message' => '', 'button_rate' => '<a>x</a>', 'other' => 'x' ) ) );
		$this->assertSame( array(), ZSV_Admin::sanitize_invite_words( 'x' ) );
	}

	/* ── the business's own rating page ─────────────────────────── */

	public function test_the_own_rating_page_may_have_a_text_of_its_own(): void {
		$GLOBALS['zdz_test_options']['zsv_invite_words'] = array( 'subject' => 'Main', 'message' => 'Main words.', 'subject_rate' => 'Own', 'message_rate' => 'Own words.', 'no_account' => 'No account is needed.', 'last_line' => 'Reply and we send no more.' );
		$own  = $this->sent();
		$main = $this->sent( array( 'email' => 'sam@mail.example.com' ) );
		$none = $this->sent( array( 'operator_status' => 'no_primary_account' ) );
		$this->assertSame( array( 'Own', 'Main', 'Own' ), array( $own['subject'], $main['subject'], $none['subject'] ) );
		$this->assertStringContainsString( 'Own words. Rate your experience Reply and we send no more.', $own['text'] );
		$this->assertStringContainsString( 'Main words. Leave a review Reply and we send no more.', $main['text'] );
		$this->assertStringContainsString( 'Own words. No account is needed. Rate', $none['text'], 'only for a customer who has no account at the main one' );
		$this->assertStringContainsString( 'font-size:12px', $own['html'] );
		$GLOBALS['zdz_test_options']['zsv_invite_words'] = array( 'subject' => 'Main' );
		$this->assertSame( 'Main', $this->sent()['subject'], 'not worded: the one text' );
	}

	public function test_five_stars_each_open_the_page_with_their_number(): void {
		$GLOBALS['zdz_test_options'] = array( 'zsv_rating_stars' => '1', 'zsv_rating_fields' => array( 'stars' => 'rating', 'name' => 'your-name', 'kind' => 'service' ), 'zsv_review_url_custom' => 'https://reviews.example.com/page?x=1#form' ) + $GLOBALS['zdz_test_options'];
		$html = $this->sent( array( 'last_name' => 'O\'Example', 'pipeline' => 'Repair & Co' ) )['html'];
		preg_match_all( '/href="([^"]+)"/', $html, $m );
		$this->assertCount( 5, $m[1] );
		$this->assertSame( 'https://reviews.example.com/page?x=1&rating=5&name=Sam%20O.&service=Repair%20%26%20Co#form', str_replace( array( '&#038;', '&amp;' ), '&', str_replace( 'your-name', 'name', $m[1][0] ) ) );
		$this->assertStringContainsString( 'rating=1&', str_replace( array( '&#038;', '&amp;' ), '&', $m[1][4] ) );
		$this->assertStringNotContainsString( 'sam@example.com', $html, 'the address goes in a link only where the page has a field for it' );
		$this->assertSame( 1, substr_count( $this->sent( array( 'email' => 'sam@mail.example.com' ) )['html'], 'href=' ), 'the main review page has one button' );
		$GLOBALS['zdz_test_options']['zsv_rating_stars_as'] = 'symbols';
		$this->assertStringContainsString( rawurlencode( "\u{2B50}\u{2B50}" ), ZSV_Invite::rating_url( 'https://reviews.example.com', 2, '', '', '' ) );
		$GLOBALS['zdz_test_options']['zsv_rating_fields'] = array( 'phone' => 'x', 'stars' => 'a b' );
		$this->assertSame( 'https://reviews.example.com', ZSV_Invite::rating_url( 'https://reviews.example.com', 2, '', '', '' ), 'a field name that is none is not used' );
	}

	/* ── the work in plain words ────────────────────────────────── */

	public function test_the_work_is_said_the_way_a_person_would(): void {
		$GLOBALS['zdz_test_options']['zsv_work_categories'] = array( 'Repair', 'Other' );
		$this->assertSame( 'your recent service', ZSV_Invite::work( '', 'Repair' ), 'nothing on the invoice' );
		$this->assertSame( 'your recent repair', ZSV_Invite::work( '(2) Latch', 'Repair', false ) );
		$this->assertSame( 'your recent service', ZSV_Invite::work( '(2) Latch', 'Other', false ), 'the last kind says nothing' );
		$asked = array();
		ZSV_Invite::$ask = static function ( $role, $request ) use ( &$asked ) { $asked[] = $request; return array( 'json' => array( 'phrase' => 'your recent cabinet repair.' ) ); };
		$this->assertSame( 'your recent cabinet repair', ZSV_Invite::work( '(2) Latch - brass, 12 inch; Hinge', 'Repair' ) );
		$this->assertStringEndsWith( "Latch\nHinge", $asked[0]['messages'][0]['content'], 'names of the lines, no numbers and no details' );
		$this->assertTrue( $asked[0]['checked'] && $asked[0]['system_company'], 'what is asked was read here first' );
		foreach ( array( 'your recent job at 12 Main St', '<b>x</b>', str_repeat( 'long ', 30 ), '', array( 'x' ) ) as $bad ) {
			ZSV_Invite::$ask = static function () use ( $bad ) { return array( 'json' => array( 'phrase' => $bad ) ); };
			$this->assertSame( 'your recent repair', ZSV_Invite::work( 'Latch', 'Repair' ), 'an answer that has no place in an email' );
		}
		ZSV_Invite::$ask = static function () { throw new RuntimeException( 'down' ); };
		$this->assertSame( 'your recent repair', ZSV_Invite::work( 'Latch', 'Repair' ) );
	}

	public function test_the_lines_the_ai_is_shown_say_nothing_of_anybody(): void {
		$GLOBALS['zdz_test_options']['zsv_work_categories'] = array( 'Repair', 'Other' );
		$seen = array();
		$say  = static function ( $phrase ) use ( &$seen ) {
			ZSV_Invite::$ask = static function ( $role, $request ) use ( &$seen, $phrase ) { $seen[] = substr( $request['messages'][0]['content'], 11 ); return array( 'json' => array( 'phrase' => $phrase ) ); };
		};
		$who = array( 'first_name' => 'Jordan', 'last_name' => 'Lamp', 'organization' => '' );
		$say( 'your recent repair for Lamp' );
		ZSV_Invite::$outside = true;
		$this->assertSame( 'your recent repair', ZSV_Invite::work( 'Rewire lamp; Tenant: Blake; Zephyrline shade for Mr. Glass', 'Repair', true, $who ), 'the phrase says their name' );
		$this->assertSame( array( "Rewire [private]\n[private] shade for Mr. [private]" ), $seen );
		$say( 'your recent lamp repair' );
		$this->assertSame( 'your recent lamp repair', ZSV_Invite::work( 'Rewire lamp; Tenant: Blake', 'Repair', true, array( 'first_name' => 'Casey', 'last_name' => 'Thornberry' ) ) );
		$this->assertSame( 'Rewire lamp', $seen[1] );
		$seen = array();
		$this->assertSame( 'your recent repair', ZSV_Invite::work( 'Pellworth; Tenant: Blake', 'Repair', true, $who ), 'nothing is left to ask about' );
		$this->assertSame( array(), $seen );
		foreach ( array( 'your recent repair for Thornberry', 'your recent [private] repair', 'your recent private repair', 'your recent repair at the Glass residence', 'your recent repair for Jordan', "your recent \u{27E6}c:7\u{27E7} repair" ) as $bad ) {
			$say( $bad );
			$this->assertSame( 'your recent repair', ZSV_Invite::work( 'Rewire shade', 'Repair', true, $who ), $bad );
		}
	}

	public function test_nobody_is_asked_when_the_site_cannot_look(): void {
		$n = 0;
		ZSV_Invite::$ask = static function () use ( &$n ) { $n++; return array( 'json' => array( 'phrase' => 'your recent lamp repair' ) ); };
		zdz_test_people( null );
		$this->assertSame( 'your recent service', ZSV_Invite::work( 'Rewire lamp' ) );
		zdz_test_people( array() );
		ZSV_Invite::$outside = true;
		$this->assertSame( 'your recent service', ZSV_Invite::work( 'Rewire lamp' ), 'an outside service, while the site knows nobody by name' );
		$this->assertSame( 0, $n );
		ZSV_Invite::$outside = false;
		$this->assertSame( 'your recent lamp repair', ZSV_Invite::work( 'Rewire lamp' ), 'the site\'s own Ai keeps nothing' );
	}

	/* ── a test, to oneself ─────────────────────────────────────── */

	public function test_a_test_email_shows_each_page_and_touches_nobody(): void {
		$sent = array();
		$m    = new class( $sent ) extends ZSV_Survey_Manager {
			public $out = array();
			public function __construct( $x ) {}
			protected function deliver( string $to, string $subject, string $body, array $headers ): bool { $this->out[] = array( $to, $subject, $body ); return true; }
		};
		$this->assertSame( array( 'sent' => 2, 'failed' => 0, 'to' => 'alex@example.com' ), $m->send_test( 'alex@example.com' ) );
		$this->assertSame( array( 'alex@example.com', 'alex@example.com' ), array_column( $m->out, 0 ) );
		$this->assertSame( '[Test] Example Co: how did we do?', $m->out[0][1] );
		$this->assertStringContainsString( 'https://reviews.example.com/deep', $m->out[0][2] );
		$this->assertStringContainsString( 'https://reviews.example.com/page', $m->out[1][2] );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		$this->assertSame( 0, $m->send_test( 'nobody' )['sent'] );
	}

	/* ── the pack ───────────────────────────────────────────────── */

	private static function writes( array $plan ): array {
		$out = array();
		foreach ( $plan['writes'] as $w ) {
			$out[ $w['option'] . ( null === $w['key'] ? '' : '.' . $w['key'] ) ] = $w['value'];
		}
		return $out;
	}

	public function test_the_pack_keys_are_registered(): void {
		$c = ZSV_Pack::register( array() );
		$this->assertSame( array( 'voice' => array( 'surveys.invite' ) ), $c['surveys-invite']['paths'] );
		$this->assertSame( array( 'rules' => array( 'surveys.once_per_address_days', 'surveys.copies' ) ), $c['surveys-batches']['paths'] );
		$this->assertArrayHasKey( 'surveys-call-notes', $c );
		$this->assertArrayHasKey( 'surveys-reviews', $c );
	}

	public function test_a_pack_words_the_email(): void {
		$plan = ZSV_Pack::plan_invite( array( 'surveys.invite' => array( 'subject' => 'How was {work}?', 'button_review' => 'Write a review', 'message' => "two\nlines", 'button_rate' => '', 'footer' => 'x' ) ) );
		$this->assertSame( array( 'zsv_invite_words.subject' => 'How was {work}?', 'zsv_invite_words.button_review' => 'Write a review' ), self::writes( $plan ) );
		$this->assertEqualsCanonicalizing( array( 'surveys.invite.footer', 'surveys.invite.message', 'surveys.invite.button_rate' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array( 'surveys.invite' ), array_column( ZSV_Pack::plan_invite( array( 'surveys.invite' => 'x' ) )['refused'], 'path' ) );
		$GLOBALS['zdz_test_options']['zsv_invite_words'] = array( 'subject' => 'How was {work}?' );
		$this->assertSame( array(), ZSV_Pack::plan_invite( array( 'surveys.invite' => array( 'subject' => 'How was {work}?' ) ) )['writes'], 'the same words again change nothing' );
	}

	public function test_a_pack_applied_and_taken_back_leaves_the_words_as_they_were(): void {
		$GLOBALS['zdz_test_options']['zsv_invite_words'] = array( 'message' => 'Ours.' );
		$c     = ZSV_Pack::register( array() )['surveys-invite'];
		$files = array( 'voice' => array( 'surveys' => array( 'invite' => array( 'subject' => 'Theirs?', 'message' => 'Theirs.' ) ) ) );
		$kept  = $c['snapshot']( $files );
		$c['apply']( $files );
		$this->assertSame( array( 'message' => 'Theirs.', 'subject' => 'Theirs?' ), $GLOBALS['zdz_test_options']['zsv_invite_words'] );
		$c['restore']( $kept );
		$this->assertSame( array( 'message' => 'Ours.' ), $GLOBALS['zdz_test_options']['zsv_invite_words'] );
	}

	public function test_a_pack_sets_how_long_an_address_is_held_never_under_the_floor(): void {
		$this->assertSame( array( 'zsv_once_per_address_days' => 540 ), self::writes( ZSV_Pack::plan_batches( array( 'surveys.once_per_address_days' => '540' ) ) ) );
		$this->assertSame( array( 'zsv_once_per_address_days' => 180 ), self::writes( ZSV_Pack::plan_batches( array( 'surveys.once_per_address_days' => 180 ) ) ) );
		foreach ( array( 179, 0, 3651, 'a year', 200.5, null, true ) as $bad ) {
			$plan = ZSV_Pack::plan_batches( array( 'surveys.once_per_address_days' => $bad ) );
			$this->assertSame( array(), $plan['writes'] );
			$this->assertSame( array( 'surveys.once_per_address_days' ), array_column( $plan['refused'], 'path' ) );
		}
		$this->assertSame( array(), ZSV_Pack::plan_batches( array( 'surveys.once_per_address_days' => 365 ) )['writes'], 'the default needs no writing' );
	}

	public function test_a_pack_sets_where_a_batch_reads(): void {
		$plan = ZSV_Pack::plan_batches( array( 'surveys.copies' => array( 'first' => false, 'max_age_days' => 7 ) ) );
		$this->assertSame( array( 'zsv_copies_first' => '0', 'zsv_copy_max_age_days' => 7 ), self::writes( $plan ) );
		$GLOBALS['zdz_test_options'] += array( 'zsv_copies_first' => '0', 'zsv_copy_max_age_days' => '7' );
		$this->assertSame( array(), ZSV_Pack::plan_batches( array( 'surveys.copies' => array( 'first' => false, 'max_age_days' => 7 ) ) )['writes'] );
		$this->assertSame( array( 'zsv_copies_first' => '1' ), self::writes( ZSV_Pack::plan_batches( array( 'surveys.copies' => array( 'first' => true ) ) ) ) );
		$plan = ZSV_Pack::plan_batches( array( 'surveys.copies' => array( 'first' => 'always', 'max_age_days' => 31, 'other' => 1 ) ) );
		$this->assertSame( array(), $plan['writes'] );
		$this->assertEqualsCanonicalizing( array( 'surveys.copies.other', 'surveys.copies.first', 'surveys.copies.max_age_days' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array( 'surveys.copies' ), array_column( ZSV_Pack::plan_batches( array( 'surveys.copies' => true ) )['refused'], 'path' ) );
	}
}
