<?php
/**
 * The statements behind what the chat knows: the customers on the site's copy of the billing system, the CRM's leads and
 * notes about one, payments by method, and the survey figures for any days; and a person's own chats: the list a page at a
 * time, the search, a name, a pin, deleting, what was said earlier, a turn that is stopped, and files with a
 * question.
 *
 * @package Zorderz\Tests
 */

final class StatementsChatTest extends ZDZ_Database_Case {

	private function invoice( int $id, string $name, array $more = array() ): void {
		$this->put( 'zana_ledger_invoices', $more + array( 'invoice_id' => $id, 'invoice_number' => (string) ( 1000 + $id ), 'customer_id' => $id, 'customer_name' => $name, 'city' => 'Springfield', 'inv_date' => '2026-03-04', 'amount' => 100, 'status' => 4, 'rep_code' => 'AB', 'synced_at' => '2026-03-05 00:00:00' ) );
	}

	public function test_the_customers_on_file(): void {
		$this->invoice( 1, 'Alex Example' );
		$this->invoice( 2, 'Alex Example', array( 'customer_id' => 1, 'inv_date' => '2026-05-04' ) );
		$this->invoice( 3, 'Jordan Sampleton', array( 'vis_state' => 1 ) );
		$this->put( 'zana_ledger_estimates', array( 'estimate_id' => 9, 'estimate_number' => '9', 'customer_id' => 4, 'customer_name' => "Ren\u{00E9}e O'Example", 'est_date' => '2026-03-04', 'rep_code' => 'CD', 'synced_at' => '2026-03-05 00:00:00' ) );
		$ctx = array( 'user_id' => 1, 'tier' => 'admin', 'revenue' => true, 'others' => true, 'privacy_view' => false, 'codes' => array() ) + ZANA_Ledger_Access::normalize( array() );
		$m   = ZANA_Customer_Block::matches( 'alex example', $ctx );
		$this->assertSame( array( 'exact', 1, '2026-05-04' ), array( $m['tier'], count( $m['who'] ), $m['who'][0]['last'] ), 'one customer, whatever they bought' );
		$this->assertSame( 'none', ZANA_Customer_Block::matches( 'Jordan Sampleton', $ctx )['tier'], 'a deleted invoice names nobody' );
		$this->assertSame( 'exact', ZANA_Customer_Block::matches( 'Renee O’Example', $ctx )['tier'], 'an accent and a curly apostrophe are the same letters' );
	}

	public function test_the_crms_leads_and_notes(): void {
		$lead = array( 'status' => 0, 'source' => 'Referral', 'synced_at' => '2026-03-05 00:00:00' );
		$this->put( 'zana_ledger_leads', $lead + array( 'lead_id' => 1, 'name' => 'Alex Example', 'created_at' => '2026-03-01 00:00:00' ) );
		$this->put( 'zana_ledger_leads', $lead + array( 'lead_id' => 2, 'name' => 'Example, Alex (lamps)', 'created_at' => '2026-03-02 00:00:00' ) );
		$this->put( 'zana_ledger_leads', $lead + array( 'lead_id' => 3, 'name' => 'Casey Example', 'created_at' => '2026-03-03 00:00:00' ) );
		foreach ( array( 1, 2, 3 ) as $id ) {
			$this->put( 'zana_ledger_lead_notes', array( 'lead_id' => $id, 'note_key' => 'n' . $id, 'created_at' => '2026-03-0' . $id . ' 10:00:00', 'author' => 'Devin', 'body' => 'Note ' . $id, 'synced_at' => '2026-03-05 00:00:00' ) );
		}
		list( $leads, $notes ) = self::call( 'ZANA_Customer_Block', 'crm_rows', 'Alex Example' );
		$this->assertSame( array( '2', '1' ), array_map( 'strval', array_column( $leads, 'lead_id' ) ), 'the newest first, in whichever order the name is written' );
		$this->assertSame( array( 'Note 2', 'Note 1' ), array_column( $notes, 'body' ) );
		$this->assertSame( array( array(), array() ), self::call( 'ZANA_Customer_Block', 'crm_rows', 'Nobody Known' ) );
		$this->assertSame( array( array(), array() ), self::call( 'ZANA_Customer_Block', 'crm_rows', '100% _' ) );
	}

	public function test_payments_by_method(): void {
		foreach ( array( array( 1, '2026-03-01', 100, 'Check', 0 ), array( 2, '2026-03-31', 50, 'Visa', 0 ), array( 3, '2026-04-01', 7, 'Cash', 0 ), array( 4, '2026-03-02', 9, 'Credit', 0 ), array( 5, '2026-03-02', 99, 'Check', 1 ) ) as $p ) {
			$this->put( 'zana_ledger_payments', array( 'payment_id' => $p[0], 'invoice_id' => 1, 'pay_date' => $p[1], 'amount' => $p[2], 'pay_type' => $p[3], 'vis_state' => $p[4], 'synced_at' => '2026-03-05 00:00:00' ) );
		}
		$s = ZANA_Pay_Methods::sums( array( '2026-03-01', '2026-03-31', '' ) );
		$this->assertSame( array( 150.0, 2, array( 'check', 'visa' ), 9.0 ), array( $s['value'], $s['n'], array_keys( $s['types'] ), $s['credits']['value'] ) );
		$this->assertSame( 157.0, ZANA_Pay_Methods::sums( null )['value'] );
	}

	public function test_the_days_from_an_estimate_to_its_payment(): void {
		$this->put( 'zana_ledger_estimates', array( 'estimate_id' => 9, 'estimate_number' => '9', 'customer_id' => 1, 'customer_name' => 'Alex Example', 'est_date' => '2026-03-01', 'accepted_date' => '2026-03-03', 'status_label' => 'invoiced', 'synced_at' => '2026-03-05 00:00:00' ) );
		$this->put( 'zana_ledger_estimates', array( 'estimate_id' => 10, 'estimate_number' => '10', 'customer_id' => 1, 'customer_name' => 'Alex Example', 'est_date' => '2026-03-01', 'accepted_date' => '2026-03-02', 'status_label' => 'draft', 'synced_at' => '2026-03-05 00:00:00' ) );
		$this->invoice( 1, 'Alex Example', array( 'estimate_id' => 9, 'inv_date' => '2026-03-04', 'paid_date' => '2026-03-10', 'outstanding' => 0 ) );
		$this->invoice( 2, 'Alex Example', array( 'estimate_id' => 9, 'status' => 0 ) );
		$this->invoice( 3, 'Alex Example', array( 'inv_date' => '2026-03-04', 'paid_date' => '2026-03-05', 'outstanding' => 5 ) );
		$steps = ZANA_Stage_Times::steps();
		$this->assertSame( array( array( array( '2026-03-01', 2 ) ), array( array( '2026-03-03', 1 ) ), array( array( '2026-03-04', 6 ) ), array( array( '2026-03-03', 7 ) ), array( array( '2026-03-01', 9 ) ) ), array_values( $steps ), 'no draft, and no invoice with money still owed on it' );
		$store = new ZANA_Ledger_Store();
		$this->assertTrue( $store->update_derived( 'estimates', 9, array( 'accepted_date' => '2026-03-04' ) ) );
		$this->assertSame( '2026-03-04', $store->derived( 'estimates', array( 9 ) )[9]['accepted_date'] );
		$this->assertSame( '9', (string) $store->derived( 'invoices', array( 1 ) )[1]['estimate_id'] );
	}

	public function test_survey_figures_for_any_days(): void {
		$row = function ( string $mail, string $created, array $more = array() ): void {
			$this->put( ZSV_DB::LEADS_TABLE, $more + array( 'batch_id' => 1, 'first_name' => 'Alex', 'last_name' => 'Example', 'email' => $mail, 'created_at' => $created ) );
		};
		$row( 'a@example.com', '2026-03-04 00:00:00', array( 'operator_status' => 'satisfied' ) );
		$row( 'a@example.com', '2026-03-05 10:00:00', array( 'operator_status' => 'left_vm', 'review_left' => 1, 'review_source' => 'google', 'review_date' => '2026-03-09 23:59:59', 'review_snippet' => '<b>Great</b> lamps' ) );
		$row( 'a@example.com', '2026-03-06 10:00:00', array( 'operator_status' => 'left_vm', 'review_left' => 1, 'review_date' => '2026-03-08 10:00:00', 'review_snippet' => 'Older' ) );
		$row( 'b@example.com', '2026-03-10 00:00:00', array( 'review_left' => 1, 'review_date' => '2026-03-10 00:00:00' ) );
		$win = ZSV_Counts::days_window( '2026-03-04', '2026-03-09' );
		$c   = ZSV_Counts::month_counts( $win )['counts'];
		$this->assertSame( array( 1, 1, 0, 1, 2 ), array( $c['put_on_call_list'], $c['not_reached'], $c['reached'], $c['reviews_left'], $c['reviews_recorded'] ), 'the last day counts whole, the next not at all' );
		$r = self::call( 'ZSV_Counts', 'recent_reviews', $win, 5 );
		$this->assertCount( 1, $r, 'one for each customer' );
		$this->assertSame( array( 'date' => '2026-03-09', 'source' => 'Google', 'name' => 'Alex Example', 'text' => 'Great lamps' ), $r[0] );
	}

	/** A chat of this person's: its id. */
	private function chat( int $uid, string $title, string $day, array $said = array() ): int {
		$id = $this->put( 'zana_sessions', array( 'user_id' => $uid, 'title' => $title, 'created_at' => $day . ' 10:00:00', 'updated_at' => $day . ' 10:00:00' ) );
		foreach ( $said as $i => $body ) {
			$this->put( 'zana_messages', array( 'session_id' => $id, 'user_id' => $uid, 'role' => $i % 2 ? 'assistant' : 'user', 'body' => $body, 'created_at' => $day . sprintf( ' 10:%02d:00', $i ) ) );
		}
		return $id;
	}

	private function me(): int {
		$uid = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $uid );
		return $uid;
	}

	private static function titles( array $page ): array {
		return array_column( $page['sessions'], 'title' );
	}

	public function test_while_a_customer_looks_on_only_chats_since_then_are_there(): void {
		$me  = $this->me();
		$old = $this->chat( $me, 'Prices', '2026-03-01', array( 'What does the porch lamp cost?', 'It costs $40.' ) );
		$this->assertTrue( ZANA_Customer_View::set( $me, true ) );
		$this->assertSame( array(), self::titles( ZANA_Chat_List::page( $me ) ) );
		$this->assertSame( array(), self::titles( ZANA_Chat_List::page( $me, 'lamp' ) ) );
		$this->assertFalse( ZANA_Chat::owns_session( $me, $old ) );
		$this->assertSame( array(), ZANA_Chat::session_messages( $old, $me ) );
		$new = $this->chat( $me, 'Care', '2026-03-02', array( 'How do I clean it?', 'With a dry cloth.' ) );
		$this->assertSame( array( 'Care' ), self::titles( ZANA_Chat_List::page( $me ) ) );
		$this->assertTrue( ZANA_Chat::owns_session( $me, $new ) );
		$this->assertCount( 2, ZANA_Chat::session_messages( $new, $me ) );
		$job = array( 'user_id' => $me, 'status' => 'done', 'message' => 'x', 'created_at' => '2026-03-02 10:00:00', 'updated_at' => '2026-03-02 10:00:00' );
		$was = $this->put( 'zana_turn_jobs', $job + array( 'session_id' => 0, 'result_json' => wp_json_encode( array( 'ok' => true, 'session_id' => $old, 'answer' => '$40' ) ) ) );
		$is  = $this->put( 'zana_turn_jobs', $job + array( 'session_id' => $new, 'result_json' => wp_json_encode( array( 'ok' => true, 'session_id' => $new, 'answer' => 'A dry cloth.' ) ) ) );
		$run = $this->put( 'zana_turn_jobs', array( 'status' => 'running', 'partial_text' => 'It costs $40' ) + $job + array( 'session_id' => 0 ) );
		$this->assertSame( 'not_found', ZANA_Background::status( $me, $was )['status'], 'an answer from before' );
		$this->assertSame( 'done', ZANA_Background::status( $me, $is )['status'] );
		$this->assertArrayNotHasKey( 'partial', ZANA_Background::status( $me, $run ) );
		$this->assertTrue( ZANA_Customer_View::set( $me, true ), 'turned on again while it is on: the chats since then stay' );
		$this->assertTrue( ZANA_Chat::owns_session( $me, $new ) );
		$this->assertTrue( ZANA_Customer_View::set( $me, false ) );
		$this->assertCount( 2, self::titles( ZANA_Chat_List::page( $me ) ) );
		$this->assertTrue( ZANA_Chat::owns_session( $me, $old ) );
	}

	/** The routes of the chat that are closed while a customer looks on, through WordPress's own server. */
	public function test_the_chats_other_routes_are_closed_then(): void {
		$me = $this->me();
		$go = static function ( string $method, string $path, array $p = array() ): int {
			$r = new WP_REST_Request( $method, '/' . ZDZ_REST_NS . '/analytics/' . $path );
			$r->set_body_params( $p );
			return (int) rest_do_request( $r )->get_status();
		};
		$this->assertSame( 200, $go( 'GET', 'favorites' ) );
		$this->assertSame( 200, $go( 'POST', 'customer-view', array( 'on' => '1' ) ) );
		$this->assertTrue( ZANA_Customer_View::on( $me ) );
		$this->assertSame( 403, $go( 'GET', 'favorites' ) );
		$this->assertSame( 403, $go( 'POST', 'action/' . str_repeat( 'ab', 16 ) . '/confirm', array( 'session_id' => 1 ) ) );
		$this->assertSame( 200, $go( 'GET', 'sessions' ) );
		$this->assertSame( 200, $go( 'POST', 'customer-view', array( 'on' => '0' ) ) );
		$this->assertSame( 200, $go( 'GET', 'favorites' ) );
	}

	public function test_a_persons_own_chats(): void {
		$me    = $this->me();
		$other = self::factory()->user->create();
		$a     = $this->chat( $me, 'Prices', '2026-03-01', array( 'What does the porch lamp cost?', 'The porch lamp costs **$40**.' ) );
		$b     = $this->chat( $me, 'May', '2026-03-02', array( 'How did May go?', '100% fine.' ) );
		$c     = $this->chat( $me, 'Lamp ideas', '2026-03-03' );
		$x     = $this->chat( $other, 'Theirs', '2026-03-04', array( 'The porch lamp?' ) );
		$list  = ZANA_Chat_List::page( $me, '', 0, 2 );
		$this->assertSame( array( array( 'Lamp ideas', 'May' ), true ), array( self::titles( $list ), $list['more'] ) );
		$list = ZANA_Chat_List::page( $me, '', 2, 2 );
		$this->assertSame( array( array( 'Prices' ), false ), array( self::titles( $list ), $list['more'] ) );

		$found = ZANA_Chat_List::page( $me, 'porch  lamp' );
		$this->assertSame( array( 'Prices' ), self::titles( $found ) );
		$this->assertSame( 'What does the porch lamp cost?', $found['sessions'][0]['said'] );
		$this->assertSame( array( 'Lamp ideas', 'Prices' ), self::titles( ZANA_Chat_List::page( $me, 'LAMP' ) ), 'by its name too' );
		$this->assertSame( array( 'May' ), self::titles( ZANA_Chat_List::page( $me, '0%' ) ), 'the signs a search has a meaning for are words here' );

		$this->assertTrue( ZANA_Chat_List::pin( $me, $a, true ) );
		$this->assertTrue( ZANA_Chat_List::pin( $me, $a, true ), 'pinned again: still pinned' );
		$this->assertSame( array( 'Prices', 'Lamp ideas', 'May' ), self::titles( ZANA_Chat_List::page( $me ) ) );
		$this->assertSame( 'Price list', ZANA_Chat_List::rename( $me, $a, ' <b>Price</b>  list ' ) );
		$this->assertSame( array( '', null, array() ), array( ZANA_Chat_List::rename( $me, $x, 'Mine' ), ZANA_Chat_List::pin( $me, $x, true ), ZANA_Chat_List::delete( $me, array( $x ) ) ), 'another person\'s chat is not there' );

		$this->put( 'zana_turn_jobs', array( 'user_id' => $me, 'session_id' => $b, 'status' => 'running', 'message' => 'And June?', 'created_at' => '2026-03-02 10:00:00', 'updated_at' => '2026-03-02 10:00:00' ) );
		$this->assertSame( array( $b, $c ), ZANA_Chat_List::delete( $me, array( $b, $c, $x, 0, $b ) ) );
		$this->assertSame( array( 'Price list' ), self::titles( ZANA_Chat_List::page( $me ) ) );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zana_messages WHERE session_id = %d", $b ) ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zana_turn_jobs WHERE session_id = %d", $b ) ) );
		$this->assertSame( array( 'Theirs' ), self::titles( ZANA_Chat_List::page( $other ) ) );
	}

	public function test_what_was_said_in_an_earlier_chat(): void {
		$me   = $this->me();
		$a    = $this->chat( $me, 'Prices', '2026-03-01', array( 'What does the porch lamp cost?', 'The porch lamp is on the price list.' ) );
		$b    = $this->chat( $me, 'Paint', '2026-03-10', array( 'Which paint did Alex Example want?', 'White, for the fence and the porch.' ) );
		$here = $this->chat( $me, 'Now', '2026-03-11', array( 'What did we say about the porch lamp?' ) );
		$this->chat( self::factory()->user->create(), 'Theirs', '2026-03-10', array( 'The porch lamp?' ) );

		$got = ZANA_Chat_List::recall( $me, 'What did we say about the porch lamp?', $here );
		$this->assertStringContainsString( '- [Prices](#zana-session=' . $a . ') · Mar 1, 2026', $got );
		$this->assertStringContainsString( 'The assistant: The porch lamp is on the price list.', $got );
		$this->assertStringNotContainsString( 'Theirs', $got );
		$this->assertStringNotContainsString( '[Now]', $got, 'not the chat it is asked in' );
		$this->assertStringContainsString( '(#zana-session=' . $b . ')', ZANA_Chat_List::recall( $me, 'What did we say about the white fence?', $here ), 'every word somewhere in the chat' );
		$this->assertStringContainsString( 'nothing about "garden gate"', ZANA_Chat_List::recall( $me, 'What did we say about the garden gate?', $here ) );
		$this->assertSame( array( 'Paint' ), array_column( self::call( 'ZANA_Chat_List', 'find', $me, '', array( '2026-03-10', '2026-03-10', '' ), $here ), 'title' ), 'a day holds its last minute and no more' );
	}

	public function test_an_old_figure_from_long_before_in_a_chat(): void {
		$me   = $this->me();
		$line = ZANA_Copy_Age::line( 'Sun, Jun 14, 9:00 am UTC' );
		$said = array( 'How was May?', "$1,500.50.\n\n" . $line );
		for ( $i = 0; $i < 30; $i++ ) {
			$said[] = 0 === $i % 2 ? 'And lamps?' : 'Two.';
		}
		$old   = $this->chat( $me, 'May', '2026-03-01', $said );
		$new   = $this->chat( $me, 'June', '2026-03-02', array_merge( array( 'How was May?', '$1,500.50.' ), array_slice( $said, 2 ) ) );
		$brief = $this->chat( $me, 'Short', '2026-03-03', array_slice( $said, 0, 4 ) );
		$this->assertTrue( self::call( 'ZANA_Chat', 'older_line', $old, $me ), 'said before the messages a turn is read with' );
		$this->assertFalse( self::call( 'ZANA_Chat', 'older_line', $new, $me ) );
		$this->assertFalse( self::call( 'ZANA_Chat', 'older_line', $brief, $me ), 'those a turn is read with are looked at there' );
		$this->assertFalse( self::call( 'ZANA_Chat', 'older_line', $old, $me + 1 ), 'a chat of somebody else' );
	}

	public function test_a_turn_that_is_stopped(): void {
		$me = $this->me();
		$id = $this->put( 'zana_turn_jobs', array( 'user_id' => $me, 'session_id' => 0, 'status' => 'queued', 'message' => 'How did May go?', 'created_at' => '2026-03-02 10:00:00', 'updated_at' => '2026-03-02 10:00:00' ) );
		$this->assertNull( ZANA_Background::stop( $me + 1, $id ) );
		$r = ZANA_Background::stop( $me, $id );
		$this->assertTrue( $r['stopped'] );
		$this->assertSame( array( 'user', 'assistant' ), array_column( ZANA_Chat::session_messages( $r['session_id'], $me ), 'role' ) );
		$this->assertFalse( ZANA_Background::stop( $me, $id )['stopped'] );
		ZANA_Background::run_job( $id );
		$this->assertSame( 'stopped', ZANA_Background::status( $me, $id )['status'] );
	}

	public function test_the_sentences_about_a_person_are_added_and_go_together(): void {
		$add = function ( string $words ) {
			$req = new WP_REST_Request( 'POST', '/zorderz/v1/analytics/memory' );
			$req->set_param( 'text', $words );
			return ZANA_REST_More::memory_add( $req );
		};
		$other = $this->me();
		$this->assertNotWPError( $add( 'Prefers a table over a list' ) );
		$me = $this->me();
		wp_update_user( array( 'ID' => $me, 'display_name' => 'Alex Example', 'first_name' => 'Alex' ) );
		$one = $add( 'Likes short answers' );
		$this->assertNotWPError( $one );
		$this->assertSame( 'Alex likes short answers.', $one->get_data()['sentence']['text'] );
		$this->assertWPError( $add( ' ' ) );
		$this->assertWPError( $add( 'likes short answers' ), 'the same thing again is not kept twice' );
		$this->assertNotWPError( $add( 'Works mornings in the warehouse' ) );
		$this->assertSame( array( 2, 0 ), array( ZANA_User_Memory::delete_all( $me ), ZANA_User_Memory::delete_all( $me ) ) );
		$this->assertCount( 1, ZANA_User_Memory::sentences( $other ), 'another person keeps theirs' );
	}

	public function test_files_with_a_question(): void {
		global $wpdb;
		$other = $this->me();
		$add   = function ( int $uid, string $name, string $words = 'Lamp,40', string $kind = 'text' ): int {
			return ZANA_Attach::keep( $uid, array( 'name' => $name, 'kind' => $kind, 'mime' => 'text/plain', 'body' => $words ) );
		};
		$x  = $add( $other, 'theirs.csv' );
		$me = $this->me();
		$a  = $add( $me, 'prices.csv' );
		$b  = $add( $me, 'more.csv', 'Fence,90' );
		$q  = ZANA_Attach::mark( 'Which is dearer?', array( $a, $b, $x ), $me );
		$this->assertSame( array( $a => 'prices.csv', $b => 'more.csv' ), ZANA_Attach::named( $q ), 'one\'s own only' );

		$chat = $this->chat( $me, 'Prices', '2026-03-01' );
		$t    = ZANA_Attach::turn( $me, $chat, $q );
		$this->assertStringContainsString( 'Fence,90', $t['block'] );
		$this->assertStringContainsString( 'Lamp,40', ZANA_Attach::turn( $me, $chat, 'And the other one?' )['block'], 'a follow-up has them' );
		$this->assertFalse( ZANA_Attach::turn( $me, $chat + 1, 'And the other one?' )['on'] );
		$this->assertFalse( ZANA_Attach::turn( $other, $chat, 'And the other one?' )['on'] );

		$c = $add( $me, 'third.csv', 'Gate,7' );
		$t = ZANA_Attach::turn( $me, $chat, ZANA_Attach::mark( 'And this?', array( $c ), $me ) );
		$this->assertSame( array( 'third.csv' ), $t['names'], 'new files take the place of the older ones' );
		$this->assertSame( array( (string) $x, (string) $c ), $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}zana_files ORDER BY id" ) );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zana_files SET asked_at = %s WHERE id = %d", gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - ZANA_Attach::KEPT_S - 5 ), $c ) );
		$this->assertFalse( ZANA_Attach::turn( $me, $chat, 'Still there?' )['on'], 'its time is over' );
		ZANA_Attach::clear();
		$this->assertSame( array( (string) $x ), $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}zana_files ORDER BY id" ), 'and it is deleted; one that waits stays' );

		$d = $add( $me, 'fourth.csv' );
		ZANA_Attach::turn( $me, $chat, ZANA_Attach::mark( 'And this?', array( $d ), $me ) );
		ZANA_Chat_List::delete( $me, array( $chat ) );
		$this->assertSame( array( (string) $x ), $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}zana_files ORDER BY id" ), 'a deleted chat takes its files' );
		for ( $i = 0; $i < 3 * ZANA_Attach::MAX_FILES + 4; $i++ ) {
			$add( $me, "n{$i}.csv" );
		}
		$this->assertLessThanOrEqual( 3 * ZANA_Attach::MAX_FILES + 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zana_files WHERE user_id = %d", $me ) ) );
	}
}
