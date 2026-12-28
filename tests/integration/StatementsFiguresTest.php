<?php
/**
 * What the chat keeps and hands out besides its answers, on real tables: the estimates of a span as a file, beside the
 * figures the chat gives for the same days; the email about a person's own chats, for whom and how often; and
 * what advertising cost and who visited the website, read into the site's own tables and added up for the chat.
 *
 * @package Zorderz\Tests
 */

final class StatementsFiguresTest extends ZDZ_Database_Case {

	public function tear_down() {
		ZEST_Salesperson::flush(); // whose code is whose, and who may see what, last a request, and each test is one
		ZANA_Ledger_Access::flush();
		ZANA_Copy_First::$coverage = null;
		$this->digest_over();
		$this->feeds_over();
		parent::tear_down();
	}

	private function written( string $from, string $to ): array {
		$fh = fopen( 'php://temp', 'w+' );
		$n  = ZANA_Estimates_File::write( $fh, $from, $to );
		rewind( $fh );
		$head = fgetcsv( $fh, 0, ',', '"', '' );
		$rows = array();
		while ( false !== ( $r = fgetcsv( $fh, 0, ',', '"', '' ) ) ) {
			$rows[] = array_combine( $head, $r );
		}
		$this->assertCount( $n, $rows );
		return $rows;
	}

	private function estimate( int $id, string $day, array $more = array() ): void {
		$this->put( 'zana_ledger_estimates', $more + array( 'estimate_id' => $id, 'estimate_number' => (string) $id, 'customer_name' => 'Alex Example', 'city' => 'Riverton', 'est_date' => $day, 'amount' => '100.00', 'status_label' => 'sent', 'synced_at' => '2026-03-04 09:00:00' ) );
	}

	public function test_the_estimates_file_holds_what_the_chat_counts(): void {
		$this->estimate( 41, '2026-02-28' );
		$this->estimate( 42, '2026-03-01', array( 'accepted' => 1, 'status_label' => 'accepted', 'amount' => '250.50', 'rep_code' => 'AE' ) );
		$this->estimate( 43, '2026-03-01', array( 'vis_state' => 2, 'invoiced' => 1 ) );
		$this->estimate( 44, '2026-03-15', array( 'vis_state' => 1 ) );
		$this->estimate( 45, '2026-03-31', array( 'customer_name' => '=HYPERLINK("https://example.com")', 'fb_updated' => '2026-04-01 08:00:00' ) );
		$this->estimate( 46, '2026-03-31', array( 'status_label' => 'draft' ) );
		$this->estimate( 47, '2026-04-01' );
		$rows = $this->written( '2026-03-01', '2026-03-31' );
		$this->assertSame( array( '42', '43', '45', '46' ), array_column( $rows, 'estimate_id' ), 'by date and number, both ends in, a deleted one out' );
		$fig = ZANA_Ledger_Figures::estimates( array(), array( '2026-03-01', '2026-03-31' ) );
		$own = array_filter( $rows, function ( $r ) { return 'draft' !== $r['status']; } );
		$this->assertSame( array( $fig['n'], $fig['value'], $fig['accepted'], $fig['invoiced'], $fig['drafts'] ), array( count( $own ), (float) array_sum( array_column( $own, 'amount' ) ), (int) array_sum( array_column( $own, 'accepted' ) ), (int) array_sum( array_column( $own, 'invoiced' ) ), count( $rows ) - count( $own ) ) );
		$this->assertSame( array( '1', '0' ), array( $rows[1]['archived'], $rows[0]['archived'] ) );
		$this->assertSame( "'=HYPERLINK(\"https://example.com\")", $rows[2]['customer'], 'a name is never a formula' );
		$this->assertSame( array( '250.50', '2026-03-01', 'AE', '2026-04-01 08:00:00' ), array( $rows[0]['amount'], $rows[0]['estimate_date'], $rows[0]['salesperson_code'], $rows[2]['changed_utc'] ) );
		$this->assertSame( array(), $this->written( '2025-01-01', '2025-12-31' ) );
	}

	/** The day an estimate was accepted, and the first invoice made from it: the earliest one that counts, paid only when nothing is owed. */
	public function test_the_estimates_file_has_the_days_of_each_step(): void {
		$this->estimate( 51, '2026-03-02', array( 'accepted' => 1, 'accepted_date' => '2026-03-05' ) );
		$this->estimate( 52, '2026-03-03' );
		$this->estimate( 53, '2026-03-04', array( 'accepted' => 1 ) );
		$inv = function ( int $id, int $of, $day, array $more = array() ) {
			$this->put( 'zana_ledger_invoices', $more + array( 'invoice_id' => $id, 'invoice_number' => (string) ( 900 + $id ), 'estimate_id' => $of, 'inv_date' => $day, 'paid_date' => '2026-04-02', 'amount' => '50.00', 'outstanding' => '0.00', 'status' => 4, 'synced_at' => '2026-04-05 00:00:00' ) );
		};
		$inv( 3, 51, null );
		$inv( 4, 51, '2026-03-20' );
		$inv( 5, 51, '2026-03-10' );
		$inv( 6, 51, '2026-03-06', array( 'vis_state' => 1 ) );
		$inv( 7, 51, '2026-03-07', array( 'status' => 0 ) );
		$inv( 8, 53, '2026-03-09', array( 'outstanding' => '20.00' ) );
		$rows = $this->written( '2026-03-01', '2026-03-31' );
		$got  = array_map( static function ( $r ) { return array( $r['accepted_date'], $r['invoices'], $r['first_invoice_number'], $r['first_invoice_date'], $r['first_invoice_paid_date'] ); }, $rows );
		$this->assertSame( array( array( '2026-03-05', '3', '905', '2026-03-10', '2026-04-02' ), array( '', '0', '', '', '' ), array( '', '1', '908', '2026-03-09', '' ) ), $got );
	}

	/** More than a page of rows, many of them on one day: every one once. */
	public function test_the_estimates_file_is_read_in_pages(): void {
		global $wpdb;
		$t = self::t( 'zana_ledger_estimates' );
		for ( $i = 0; $i < 25; $i++ ) {
			$v = array();
			for ( $k = 1; $k <= 100; $k++ ) {
				$id  = $i * 100 + $k;
				$v[] = "({$id}, '{$id}', '2026-05-" . ( $id <= 1500 ? '07' : '08' ) . "', 1, '2026-05-09 00:00:00')";
			}
			$wpdb->query( "INSERT INTO {$t} (estimate_id, estimate_number, est_date, amount, synced_at) VALUES " . implode( ',', $v ) );
		}
		$rows = $this->written( '2026-05-01', '2026-05-31' );
		$this->assertSame( range( 1, 2500 ), array_map( 'intval', array_column( $rows, 'estimate_id' ) ) );
	}

	/* ── The email about one's own chats ────────────────────────────────────────────────────────────────────── */

	/** Emails that went out in a test: [ to, subject, html ]. */
	private $went = array();

	/** A chat with one question and its answer at this time (the site's clock). */
	private function chat( int $uid, string $when, string $q, string $a = 'The table is ready.' ): int {
		$id = $this->put( 'zana_sessions', array( 'user_id' => $uid, 'title' => $q, 'created_at' => $when, 'updated_at' => $when ) );
		foreach ( array( 'user' => $q, 'assistant' => $a ) as $role => $body ) {
			$this->put( 'zana_messages', array( 'session_id' => $id, 'user_id' => $uid, 'role' => $role, 'body' => $body, 'created_at' => $when ) );
		}
		return $id;
	}

	private function digest_at( string $when ): int {
		ZANA_Digest::$now    = ( new DateTimeImmutable( $when, wp_timezone() ) )->getTimestamp();
		ZANA_Digest::$mailer = function ( $to, $subject, $html ) { $this->went[] = array( $to, $subject, $html ); return true; };
		return ZANA_Digest::run();
	}

	private function digest_over(): void {
		ZANA_Digest::$now    = null;
		ZANA_Digest::$mailer = null;
		ZANA_Digest::$model  = null;
	}

	public function test_only_who_asked_for_it_is_written_to_and_once_a_day(): void {
		update_option( 'timezone_string', 'America/Chicago' );
		$casey = $this->person( 'Casey Example', 'administrator' );
		$robin = $this->person( 'Robin Example', 'administrator' );
		$alex  = $this->person( 'Alex Example', 'zdz_sales' );
		foreach ( array( $casey, $robin, $alex ) as $uid ) {
			$this->chat( $uid, '2026-06-05 10:00:00', "Sales of {$uid}?" );
		}
		ZANA_Digest::$model = function () { return ''; }; // it cannot be asked
		$this->assertSame( 0, $this->digest_at( '2026-06-05 18:10' ), 'nobody chose it' );
		update_user_meta( $casey, ZANA_Digest::CHOICE, 'daily' );
		update_user_meta( $alex, ZANA_Digest::CHOICE, 'daily' );
		$this->assertSame( 0, $this->digest_at( '2026-06-05 17:10' ), 'not yet' );
		$this->assertSame( 1, $this->digest_at( '2026-06-05 18:10' ), 'only an administrator is written to' );
		$this->assertSame( 'casey.example@example.com', $this->went[0][0] );
		$this->assertStringContainsString( "Sales of {$casey}?", $this->went[0][2] );
		$this->assertStringNotContainsString( "Sales of {$robin}?", $this->went[0][2], 'each one\'s own chats' );
		$this->assertSame( 0, $this->digest_at( '2026-06-05 19:10' ), 'once a day' );
		$this->assertSame( 0, $this->digest_at( '2026-06-06 18:10' ), 'a day without a question' );
		$this->assertSame( '2026-06-06', get_user_meta( $casey, ZANA_Digest::SENT, true ) );
	}

	public function test_an_email_that_failed_is_tried_again(): void {
		$casey = $this->person( 'Casey Example', 'administrator' );
		$this->chat( $casey, '2026-06-05 10:00:00', 'Sales?' );
		update_user_meta( $casey, ZANA_Digest::CHOICE, 'daily' );
		ZANA_Digest::$model  = function () { return ''; };
		ZANA_Digest::$now    = ( new DateTimeImmutable( '2026-06-05 18:10', wp_timezone() ) )->getTimestamp();
		ZANA_Digest::$mailer = function () { return false; };
		$this->assertSame( 0, ZANA_Digest::run() );
		$this->assertSame( 1, $this->digest_at( '2026-06-05 19:10' ) );
	}

	public function test_a_week_holds_seven_days_and_the_ai_only_sorts(): void {
		$casey = $this->person( 'Casey Example', 'administrator' );
		$old   = $this->chat( $casey, '2026-05-29 10:00:00', 'Before the week?' );
		$one   = $this->chat( $casey, '2026-06-01 10:00:00', 'Sales by town?', 'Riverton 48,200' );
		$hi    = $this->chat( $casey, '2026-06-02 10:00:00', 'hi', 'Hello.' );
		$two   = $this->chat( $casey, '2026-06-03 10:00:00', 'Who is late?', 'Two.' );
		$three = $this->chat( $casey, '2026-06-04 10:00:00', 'Lamps this year?' );
		$this->put( 'zana_messages', array( 'session_id' => $old, 'user_id' => $casey, 'role' => 'user', 'body' => 'An old chat, opened again?', 'created_at' => '2026-06-05 09:00:00' ) );
		$this->put( 'zana_messages', array( 'session_id' => $old, 'user_id' => $casey, 'role' => 'assistant', 'body' => 'Yes.', 'created_at' => '2026-06-05 09:00:00' ) );
		$GLOBALS['wpdb']->update( self::t( 'zana_sessions' ), array( 'updated_at' => '2026-06-05 09:00:00' ), array( 'id' => $old ) );
		update_user_meta( $casey, ZANA_Digest::CHOICE, 'fri' );
		$read               = '';
		ZANA_Digest::$model = function ( $system, $user ) use ( &$read, $one, $hi, $two ) {
			$read = $user;
			return 'Here: ' . wp_json_encode( array(
				array( 'id' => $one, 'title' => 'Sales by town', 'useful' => true, 'line' => 'Riverton made 48,200.', 'follow' => false ),
				array( 'id' => $hi, 'useful' => false ),
				array( 'id' => $two, 'title' => 'Late customers', 'useful' => true, 'line' => 'You asked who is late; the names are ready.', 'follow' => true ),
				array( 'id' => 999999, 'title' => 'Not a chat', 'useful' => true, 'line' => 'x', 'follow' => false ),
			) );
		};
		$this->assertSame( 0, $this->digest_at( '2026-06-04 14:10' ), 'a Thursday' );
		$this->assertSame( 1, $this->digest_at( '2026-06-05 14:10' ) );
		$list = ZANA_Digest::entries( $casey, 'fri' );
		$this->assertSame( array( $old, $three, $two, $one ), array_column( $list, 'id' ), 'the newest first; the greeting out; one the Ai passed over stays; no chat that is not' );
		$this->assertSame( array( 'An old chat, opened again?', 'Lamps this year?', 'You asked who is late; the names are ready.', 'Sales by town?' ), array_column( $list, 'line' ), 'a line with a figure of the answer is the person\'s own question' );
		$this->assertSame( array( false, false, true, false ), array_column( $list, 'follow' ) );
		$this->assertStringNotContainsString( 'Before the week?', wp_json_encode( array_column( json_decode( substr( $read, strpos( $read, '[' ) ), true ), 'qa' ) ), 'what was asked before the week is not read' );
		ZANA_Digest::$model = function ( $system, $user ) use ( $old, $one, $hi, $two, $three ) {
			return wp_json_encode( array_map( function ( $id ) { return array( 'id' => $id, 'useful' => false ); }, array( $old, $one, $hi, $two, $three ) ) );
		};
		$this->assertSame( 'empty', ZANA_Digest::send( $casey, 'fri' ), 'nothing worth a line: no email' );
	}

	public function test_an_account_in_privacy_view_gets_no_email(): void {
		$casey = $this->person( 'Casey Example', 'administrator' );
		$this->chat( $casey, '2026-06-05 10:00:00', 'Sales?' );
		update_user_meta( $casey, ZANA_Digest::CHOICE, 'daily' );
		$this->assertFalse( ZANA_Digest::refused( $casey ) );
		update_user_meta( $casey, ZDZ_Privacy_View::META, '1' );
		$this->assertTrue( ZANA_Digest::refused( $casey ) );
		$this->assertSame( 0, $this->digest_at( '2026-06-05 18:10' ) );
		$this->assertSame( array(), $this->went );
	}

	/* ── Advertising and website traffic ────────────────────────────────────────────────────────────────────── */

	/** What the outside service answers, by day: [ day => [ campaign id => [ name, micros, clicks ] ] ]. */
	private $ad_days = array();
	private $web_days = array();
	private $down = false;

	/** Both sources connected with stand-in keys, and a scripted service that answers for the days it is asked for. */
	private function connected( string $now ): void {
		foreach ( array( 'zana_ads_client_id' => 'example-id', 'zana_ads_client_secret' => 'example-secret', 'zana_ads_developer_token' => 'example-token' ) as $row => $v ) {
			update_option( $row, ZDZ_Core_Crypto::encode( $v, ZDZ_Core_Crypto::FIXED ) );
		}
		update_option( 'zana_ads_account', '100-200-3000' );
		update_option( 'zana_web_property', '10002000' );
		foreach ( array( 'zana_ads_token', 'zana_web_token' ) as $row ) {
			update_option( $row, array( 'refresh' => ZDZ_Core_Crypto::encode( '1//example-refresh', ZDZ_Core_Crypto::FIXED ), 'at' => 1, 'by' => 1 ) );
		}
		( new ReflectionProperty( 'ZDZ_Staging_Guard', 'status' ) )->setValue( null, array( 'active' => false, 'reason' => 'live' ) );
		ZANA_Feed_Link::$now       = ( new DateTimeImmutable( $now, wp_timezone() ) )->getTimestamp();
		ZANA_Feed_Link::$transport = function ( $method, $url, $args ) {
			if ( ZANA_Feed_Link::TOKEN_URL === $url ) {
				return array( 200, wp_json_encode( array( 'access_token' => 'ya29.example', 'expires_in' => 3600 ) ) );
			}
			if ( $this->down ) {
				return array( 500, '' );
			}
			$ask = json_decode( $args['body'], true );
			if ( isset( $ask['query'] ) ) {
				preg_match( "/BETWEEN '([\\d-]+)' AND '([\\d-]+)'/", $ask['query'], $m );
				$res = array();
				foreach ( $this->ad_days as $day => $list ) {
					foreach ( $day >= $m[1] && $day <= $m[2] ? $list : array() as $id => $c ) {
						$res[] = array( 'segments' => array( 'date' => $day ), 'campaign' => array( 'id' => (string) $id, 'name' => $c[0] ), 'customer' => array( 'currencyCode' => 'USD' ), 'metrics' => array( 'costMicros' => (string) $c[1], 'clicks' => (string) $c[2], 'impressions' => '1000', 'conversions' => 1 ) );
					}
				}
				return array( 200, wp_json_encode( array( array( 'results' => $res ) ) ) );
			}
			$by   = $ask['dimensions'][1]['name'] ?? '';
			$rows = array();
			foreach ( $this->web_days as $day => $channels ) {
				if ( $day < $ask['dateRanges'][0]['startDate'] || $day > $ask['dateRanges'][0]['endDate'] ) {
					continue;
				}
				$d = array( 'value' => str_replace( '-', '', $day ) );
				$v = function ( ...$n ) { return array_map( function ( $x ) { return array( 'value' => (string) $x ); }, $n ); };
				if ( '' === $by ) {
					$n      = array_sum( $channels );
					$rows[] = array( 'dimensionValues' => array( $d ), 'metricValues' => $v( $n, $n / 2, $n, 1, 3 * $n, 60, 2 ) );
				}
				foreach ( 'sessionDefaultChannelGroup' === $by ? $channels : ( 'pagePath' === $by ? array( "/caf\u{00E9}" => 5, '/cafe' => 4, '/Cafe' => 3 ) : array() ) as $name => $n ) {
					$rows[] = array( 'dimensionValues' => array( $d, array( 'value' => $name ) ), 'metricValues' => $v( $n, $n / 2, $n, 0 ) );
				}
			}
			return array( 200, wp_json_encode( array( 'rows' => $rows ) ) );
		};
	}

	private function feeds_over(): void {
		ZANA_Feed_Link::$now       = null;
		ZANA_Feed_Link::$transport = null;
		( new ReflectionProperty( 'ZDZ_Staging_Guard', 'status' ) )->setValue( null, null );
	}

	public function test_advertising_is_read_once_a_night_and_a_changed_day_takes_the_old_ones_place(): void {
		$this->ad_days = array(
			'2026-05-10' => array( 11 => array( 'Lamps', 10000000, 4 ), 12 => array( 'Rugs', 5500000, 1 ) ),
			'2026-05-27' => array( 11 => array( 'Lamps', 2000000, 1 ) ),
			'2026-04-10' => array( 12 => array( 'Rugs', 7000000, 2 ) ),
		);
		$this->connected( '2026-05-28 04:20' );
		ZANA_Feeds::step(); // the last days of advertising
		$this->assertSame( array( '2026-04-27', '2026-05-27', '2026-05-28', 'USD' ), array_values( array_intersect_key( ZANA_Feeds::state( 'ads' ), array_flip( array( 'from', 'through', 'read_day', 'currency' ) ) ) ) );
		$may = ZANA_Feeds::ads( '2026-05-01', '2026-05-31' );
		$this->assertSame( array( 17.5, 6, 3.0 ), array( $may['spent'], $may['clicks'], $may['conversions'] ) );
		$this->assertSame( array( 'Lamps', 'Rugs' ), array_column( $may['campaigns'], 'name' ) );
		$this->assertSame( 0.0, ZANA_Feeds::ads( '2026-04-01', '2026-04-30' )['spent'], 'April is not read yet' );
		ZANA_Feeds::step(); // the past: April
		$this->assertSame( '2026-04-01', ZANA_Feeds::state( 'ads' )['from'] );
		$this->assertSame( 7.0, ZANA_Feeds::ads( '2026-04-01', '2026-04-30' )['spent'] );
		$this->ad_days['2026-05-10'][11] = array( 'Lamps and shades', 12000000, 4 );
		unset( $this->ad_days['2026-05-10'][12] );
		$this->connected( '2026-05-29 04:20' );
		ZANA_Feeds::step();
		$may = ZANA_Feeds::ads( '2026-05-01', '2026-05-31' );
		$this->assertSame( array( 14.0, array( 'Lamps' ) ), array( $may['spent'], array_column( $may['campaigns'], 'name' ) ), 'the day is there once, with its new figures; a campaign goes by its last name' );
		$this->down = true;
		$this->connected( '2026-05-30 04:20' );
		for ( $i = 0; $i < 6; $i++ ) {
			ZANA_Feeds::step();
		}
		$this->assertSame( 14.0, ZANA_Feeds::ads( '2026-05-01', '2026-05-31' )['spent'], 'a read that fails takes nothing away' );
		$this->assertSame( array( 'day' => '2026-05-30', 'n' => ZANA_Feeds::TRIES ), ZANA_Feeds::state( 'ads' )['tries'], 'and is not tried without end' );
		$this->assertSame( '2026-05-28', ZANA_Feeds::state( 'ads' )['through'] );
		$this->down = false;
		update_option( 'zana_ads_account', '9998887777' );
		$this->assertNull( ZANA_Feeds::covered( 'ads', '2026-05-01', '2026-05-31' ), 'another account: the figures of the one before are not its own' );
		$this->ad_days = array();
		$this->assertSame( '', ZANA_Feeds::read_recent( 'ads' ) );
		$this->assertSame( '0', (string) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zana_ad_days' ) ) );
	}

	public function test_website_traffic_adds_up_and_names_differ_by_every_letter(): void {
		$this->web_days = array( '2026-05-26' => array( 'Direct' => 10, 'Organic Search' => 30 ), '2026-05-27' => array( 'Direct' => 20 ) );
		$this->connected( '2026-05-28 04:20' );
		$this->assertSame( '', ZANA_Feeds::read_recent( 'web' ) );
		$w = ZANA_Feeds::web( '2026-05-01', '2026-05-31' );
		$this->assertSame( array( 60, 30, 180, 3600, 4.0 ), array( $w['all']['sessions'], $w['all']['engaged'], $w['all']['views'], $w['all']['seconds'], $w['all']['conversions'] ) );
		$this->assertSame( array( 'Direct' => 30, 'Organic Search' => 30 ), array_column( $w['channel'], 'sessions', 'name' ) );
		$this->assertSame( array( "/caf\u{00E9}" => 10, '/cafe' => 8, '/Cafe' => 6 ), array_column( $w['page'], 'views', 'name' ) );
		$this->assertSame( array( 20 ), array_column( ZANA_Feeds::web( '2026-05-27', '2026-05-27' )['channel'], 'sessions' ) );
	}

	public function test_the_chat_gets_them_for_the_people_who_see_the_companys_figures(): void {
		$casey = $this->person( 'Casey Example', 'administrator' );
		$alex  = $this->person( 'Alex Example', 'zdz_sales', 'AE' );
		$ask   = function ( int $uid, string $q ) {
			ZANA_Ledger_Access::flush();
			ZDZ_Data_Permissions::flush_cache();
			return ZANA_Feed_Block::data_context( array( 'text' => 'before', 'verified_figures' => array( '$1.00' ) ), $q, $uid, array() );
		};
		$this->assertSame( 'before', $ask( $casey, 'What did the ads cost in May 2026?' )['text'], 'never connected: nothing is said' );
		$this->ad_days  = array( '2026-05-10' => array( 11 => array( 'Lamps', 100000000, 40 ) ) );
		$this->web_days = array( '2026-05-26' => array( 'Paid Search' => 10 ) );
		$this->connected( '2026-06-10 04:20' );
		ZANA_Feeds::read_recent( 'ads' );
		ZANA_Feeds::read_recent( 'web' );
		$this->assertSame( 'before', $ask( $alex, 'What did the ads cost in May 2026?' )['text'], 'somebody who does not see the company\'s figures' );
		$this->assertSame( 'before', $ask( $casey, 'How were sales in May 2026?' )['text'] );
		$got = $ask( $casey, 'What did the ads cost from 15 May to 9 June 2026?' );
		$this->assertStringStartsWith( "before\n\n=== ADVERTISING", $got['text'] );
		$got = $ask( $casey, 'What did the ads cost in May 2026, and the website traffic?' );
		$this->assertStringContainsString( 'spent $100.00, 40 clicks', $got['text'] );
		$this->assertStringContainsString( 'A click cost $2.50', $got['text'] );
		$this->assertStringContainsString( 'cover only 2026-05-10 to 2026-05-31', $got['text'], 'what was not read is said' );
		$this->assertStringContainsString( 'Paid Search: 10 visits', $got['text'] );
		$this->assertSame( array(), array_diff( array( '$1.00', '$100.00', '$2.50' ), $got['verified_figures'] ) );
		$this->assertStringNotContainsString( 'was invoiced', $got['text'], 'no list of lead sources: no comparison' );
		$this->assertStringContainsString( 'No figures for these days', $ask( $casey, 'What did the ads cost in 2024?' )['text'] );
	}

	public function test_what_was_spent_beside_what_was_invoiced(): void {
		$casey = $this->person( 'Casey Example', 'administrator' );
		$put   = function ( int $id, string $day, string $source, string $amount, array $more = array() ) {
			$this->put( 'zana_ledger_invoices', $more + array( 'invoice_id' => $id, 'invoice_number' => (string) $id, 'customer_id' => $id, 'inv_date' => $day, 'amount' => $amount, 'paid' => $amount, 'outstanding' => 0, 'status' => 4, 'lead_source' => $source, 'synced_at' => '2026-06-10 09:00:00' ) );
		};
		$put( 1, '2026-06-02', 'Paid search', '300.00' );
		$put( 2, '2026-06-03', 'paid search', '100.00' );
		$put( 3, '2026-06-03', 'Referral', '900.00' );
		$put( 4, '2026-06-04', 'Paid search', '500.00', array( 'vis_state' => 1 ) );
		$now = ( new DateTimeImmutable( '2026-06-10 04:20', wp_timezone() ) )->getTimestamp();
		ZANA_Copy_First::$coverage = function () { $at = gmdate( 'Y-m-d H:i:s' ); return array( 'invoices' => array( 'rows' => 4, 'complete' => true, 'loaded_from' => 2020, 'caught_up_at' => $at, 'last_ok' => $at ) ); };
		update_option( 'zana_ad_sources', array( 'Paid Search' ) );
		update_option( 'zana_channel_sources', array( 'Direct' => 'Referral' ) );
		$this->ad_days  = array( '2026-06-02' => array( 11 => array( 'Lamps', 100000000, 40 ) ) );
		$this->web_days = array( '2026-06-02' => array( 'Direct' => 10 ) );
		$this->connected( '2026-06-10 04:20' );
		ZANA_Feeds::read_recent( 'ads' );
		ZANA_Feeds::read_recent( 'web' );
		ZANA_Ledger_Access::flush();
		$ctx = ZANA_Ledger_Access::context( $casey );
		$p   = array( '2026-06-01', '2026-06-08', 'the first week' );
		$by  = self::call( 'ZANA_Feed_Block', 'by_source', $p, $ctx );
		$own = ZANA_Ledger_Figures::sales( array( 'group' => 'source' ), $p )['groups'];
		$this->assertSame( array( $own['Paid search']['value'] + $own['paid search']['value'], $own['Referral']['value'] ), array( $by['paid search']['value'], $by['referral']['value'] ), 'the ledger\'s own figures by lead source, however it was typed' );
		$ads = ZANA_Feed_Block::ads_text( $p, $by );
		$this->assertStringContainsString( '(Paid Search): 2, $400.00. For each $1.00 spent, $4.00 was invoiced.', $ads );
		$this->assertStringContainsString( 'Direct (10 visits), lead source "Referral": 1 invoices, $900.00', ZANA_Feed_Block::web_text( $p, $by ) );
	}
}
