<?php
/**
 * The statements of Receipts (a day's limit counted in the options table, a photo of a house, a receipt found by its
 * number or its link) and of Surveys (who was e-mailed, who is not asked again, what is remembered about an invoice).
 *
 * @package Zorderz\Tests
 */

final class StatementsReceiptsTest extends ZDZ_Database_Case {

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $ago );
	}

	private function photo( array $more = array() ): int {
		return $this->put( 'zdz_user_media', $more + array( 'user_id' => 5, 'media_type' => 'photo', 'filename' => 'a.jpg', 'file_url' => 'https://example.com/a.jpg', 'source_app' => 'zdz-camera', 'captured_at' => '2026-03-04 10:00:00', 'created_at' => '2026-03-04 10:00:00', 'updated_at' => '2026-03-04 10:00:00' ) );
	}

	private function receipt( string $title, array $meta, string $type = '' ): int {
		$id = wp_insert_post( array( 'post_type' => $type ?: ZRCPT_Receipt::POST_TYPE, 'post_status' => 'publish', 'post_title' => $title ) );
		foreach ( $meta as $k => $values ) {
			delete_post_meta( $id, $k ); // a new receipt is given a link of its own
			foreach ( (array) $values as $v ) {
				add_post_meta( $id, $k, $v );
			}
		}
		return $id;
	}

	/* ── Receipts ───────────────────────────────────────────────────────────────────────────────────────────── */

	/** A text raised as a number, only while it is under the limit. */
	public function test_a_days_limit(): void {
		add_option( 'zrcpt_pv_n_made_30_20200101', '7', '', false );
		$p = 'ZRCPT_Privacy_View';
		$this->assertSame( 2, $p::left_today( 30, 'made', 2 ) );
		$this->assertSame( array( true, true, false ), array( $p::count_today( 30, 'made', 2 ), $p::count_today( 30, 'made', 2 ), $p::count_today( 30, 'made', 2 ) ) );
		$this->assertSame( array( 0, 1 ), array( $p::left_today( 30, 'made', 2 ), $p::left_today( 30, 'made', 3 ) ) );
		$this->assertTrue( $p::count_today( 31, 'made', 1 ) );
		$this->assertSame( '0', $this->value( 'SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->options . " WHERE option_name = 'zrcpt_pv_n_made_30_20200101'" ), 'an older day is cleared' );
		for ( $n = 0; $n < 10; $n++ ) {
			$p::count_today( 32, 'sent', 100 );
		}
		$this->assertSame( 90, $p::left_today( 32, 'sent', 100 ), 'ten is more than nine, also as text' );
	}

	/** What Prep cut is found by the invoice's number, or by that of the estimate it was made from. */
	public function test_what_was_cut_for_an_invoice_is_found_by_its_estimate(): void {
		$at = array( 'synced_at' => self::utc() );
		$this->put( 'zana_ledger_estimates', $at + array( 'estimate_id' => 71, 'estimate_number' => '4002', 'customer_id' => 77, 'customer_name' => 'Casey Sample', 'est_date' => '2026-02-01' ) );
		foreach ( array( array( 81, '3999', 71 ), array( 82, '3998', 0 ), array( 83, '3997', 71 ), array( 84, '3997', 0 ) ) as $i ) {
			$this->put( 'zana_ledger_invoices', $at + array( 'invoice_id' => $i[0], 'invoice_number' => $i[1], 'estimate_id' => $i[2], 'customer_id' => 77, 'customer_name' => 'Casey Sample', 'inv_date' => '2026-03-01', 'amount' => 10, 'status' => 2 ) );
		}
		$keys = static function ( string $n ): array { return self::call( 'ZRCPT_Receipt', 'estimate_keys', $n ); };
		$this->assertSame( array( '4002', 'est:4002' ), $keys( '3999' ) );
		$this->assertSame( array( array(), array(), array(), array() ), array( $keys( '3998' ), $keys( '3997' ), $keys( '1' ), $keys( '' ) ), 'made from none; a number two invoices carry; not there' );
		update_option( ZPREP_Plan_Preview::OPTION, ZPREP_Plan_Preview::put( array(), 'Casey Sample', '77', array( 'pieces' => 2, 'area' => array( 'grey' => 9.0 ) ), '', '4002', 0, time() ) );
		$this->assertTrue( ZPREP_Plan_Preview::cut_for( 'Casey Sample', '77', '3999', 0, 0, $keys( '3999' ) )['sure'] );
	}

	public function test_the_photos_of_a_house(): void {
		$h    = 'ZRCPT_Houses';
		$one  = $this->photo( array( 'wp_attachment_id' => 501, 'gps_lat' => 40.0, 'gps_lng' => -100.0 ) );
		$job  = $this->photo( array( 'wp_attachment_id' => 502, 'meta_json' => '{"job_id":12}' ) );
		$this->photo( array( 'wp_attachment_id' => 503, 'meta_json' => '{"job_id":123}', 'captured_at' => '2026-03-05 00:00:00' ) );
		$this->photo( array( 'wp_attachment_id' => 504, 'gps_lat' => 41.0, 'gps_lng' => -100.0 ) );
		$ids  = function ( array $photos ) { return array_map( 'intval', array_column( $photos, 'media_id' ) ); };
		$this->assertSame( array( $job, $one ), $ids( $h::photos_on_day( '2026-03-04', 40.0001, -100.0 ) ) );
		$this->assertSame( array( $job ), $ids( $h::photos_on_day( '2026-03-04', null, null ) ) );
		$got = $h::photos_for_attachments( array( 501, 502, 999 ) );
		$this->assertSame( array( 501, 502 ), array_intersect( array( 501, 502 ), array_keys( $got ) ) );
		$this->assertSame( array( $job ), self::call( 'ZRCPT_Privacy_View', 'camera_photos', array( 12 ) ), '12 is also how 123 begins' );
		$this->assertCount( 2, self::call( 'ZRCPT_Privacy_View', 'media_rows', array( $one, $job, 0 ) ) );

		$house = array( 'key' => 'job:12', 'address' => str_repeat( "\u{00E9}", 300 ), 'label' => 'One' );
		$this->assertSame( 2, $h::record( array( $one, $job, 0 ), $house, 5, 'edit', array( $one => 'ok' ) ) );
		$this->assertSame( 1, $h::record( array( $one ), array( 'key' => 'job:13', 'label' => 'Two' ), 5, 'edit' ) );
		$kept = $h::decisions_for( array( $one, $job ) );
		$this->assertSame( array( 'job:13', 'job:12' ), array( $kept[ $one ]['house_key'], $kept[ $job ]['house_key'] ), 'the newest of each photo' );
		$this->assertSame( str_repeat( "\u{00E9}", 255 ), $kept[ $job ]['house_address'], 'a long address is cut between two letters' );
	}

	public function test_a_receipt_is_found(): void {
		$app = ( new ReflectionClass( 'ZRCPT_Receipt' ) )->newInstanceWithoutConstructor();
		$app->register_post_type(); // WordPress's test case forgets the types an app registered
		$one   = $this->receipt( '12 Example Street', array( '_fb_doc_number' => '1001', '_fb_doc_numbers' => array( '1001', '1002' ), '_share_token' => 'blue-river-stone' ) );
		$this->receipt( '24 Example Street', array( '_fb_doc_number' => '10010', '_share_token' => 'red-river-stone' ) );
		$test  = $this->receipt( 'A test', array( '_share_token' => 'green-river-stone' ), ZRCPT_Receipt::TEST_POST_TYPE );
		$found = $app->receipt_for_invoice( '1002' );
		$this->assertSame( $one, $found['post_id'] ?? 0 );
		$this->assertNull( $app->receipt_for_invoice( '1003' ) );
		$this->assertSame( $test, ZRCPT_Receipt::test_id_for_token( 'Green River Stone' ) );
		$this->assertSame( 0, ZRCPT_Receipt::test_id_for_token( 'blue-river-stone' ), 'a real one is no test' );
	}

	/** Another app asks whether there is a receipt for some work; the lookup lists a customer's receipts. */
	public function test_receipts_for_work_and_for_a_customer(): void {
		if ( ZDZ_DB_Watch::is_sqlite() ) {
			$this->means_fault( '/TRIM\(LEADING/' ); // SQLite does not know this spelling of Estimates' search by number: no estimate is found there, which is what this test has
		}
		$app = ( new ReflectionClass( 'ZRCPT_Receipt' ) )->newInstanceWithoutConstructor();
		$app->register_post_type();
		$one    = $this->receipt( '12 Example Street', array( '_fb_doc_number' => '1001', '_fb_doc_numbers' => array( '1001', 'INV-1002' ), '_fb_numbers_whole' => '1', '_fb_customer_id' => '501', '_address_short' => '12 Example Street', '_install_date' => 'March 4th, 2026', '_approved_at' => '2026-03-05 10:00:00', '_approved_by_user_id' => '5' ) );
		$draft  = $this->receipt( '12 Example Street', array( '_fb_doc_number' => '1001', '_fb_doc_numbers' => array( '1001' ), '_fb_numbers_whole' => '1', '_fb_customer_id' => '501' ) );
		$digits = $this->receipt( '30 Example Street', array( '_fb_doc_number' => '2001', '_fb_customer_id' => '502' ) ); // kept before numbers were kept whole
		$gone   = $this->receipt( '40 Example Street', array( '_fb_doc_number' => '3001', '_fb_numbers_whole' => '1', '_fb_customer_id' => '501' ) );
		wp_update_post( array( 'ID' => $gone, 'post_status' => 'trash' ) );
		$ask = function ( array $numbers ) { return ZRCPT_Receipt_For::answer( null, $numbers ); };
		$this->assertSame( array( 'id' => $one, 'approved' => true, 'signed' => true, 'day' => '2026-03-04', 'by' => 5 ), $ask( array( '1001' ) ), 'the approved one, not the newer draft' );
		$this->assertSame( $one, $ask( array( '9999', 'INV-1002' ) )['id'] ?? 0 );
		$this->assertSame( array( null, null, null ), array( $ask( array( '1002' ) ), $ask( array( 'INV-2001' ) ), $ask( array( '3001' ) ) ), 'other digits, digits only without a house, and one in the trash' );
		$this->assertSame( $digits, $ask( array( '2001' ) )['id'] ?? 0 );
		$ids = array_map( 'intval', array_column( $app->receipts_for_customers( array( '501', '0501' ) ), 'post_id' ) );
		sort( $ids );
		$this->assertSame( array( $one, $draft ), $ids );
		$this->assertSame( array(), $app->receipts_for_customers( array( '50' ) ) );
	}

	/** A photo of before the work is used like one of the work, except for the receipt that has it. */
	public function test_the_photos_that_are_used(): void {
		( new ReflectionClass( 'ZRCPT_Receipt' ) )->newInstanceWithoutConstructor()->register_post_type();
		$a = $this->receipt( 'One', array( '_fb_doc_numbers' => array( '1001' ), '_fb_numbers_whole' => '1' ) );
		$b = $this->receipt( 'Two', array( '_fb_doc_numbers' => array( '1002' ), '_fb_numbers_whole' => '1' ) );
		update_post_meta( $a, '_source_media_ids', array( 501 ) );
		update_post_meta( $a, ZRCPT_Receipt::BEFORE_META, array( 502 ) );
		update_post_meta( $b, ZRCPT_Receipt::BEFORE_META, array( 503 ) );
		$all = ZRCPT_Receipt::get_used_media_index();
		ksort( $all );
		$this->assertSame( array( 501 => true, 502 => true, 503 => true ), $all );
		$this->assertSame( array( 503 => true ), ZRCPT_Receipt::get_used_media_index( array( '1001' ) ) );
	}

	/* ── Surveys ────────────────────────────────────────────────────────────────────────────────────────────── */

	private function follow_up( array $more = array() ): int {
		return $this->put( ZSV_DB::LEADS_TABLE, $more + array( 'batch_id' => 1, 'first_name' => 'Alex', 'email' => 'alex@example.com', 'created_at' => self::utc( 86400 * 900 ), 'operator_status' => 'not_contacted' ) );
	}

	public function test_who_was_emailed(): void {
		$c      = 'ZSV_Send_Once';
		$recent = $this->follow_up( array( 'email_sent_at' => self::utc( 86400 ), 'email_send_log' => wp_json_encode( array( self::utc( 86400 ) ) ) ) );
		$old    = $this->follow_up( array( 'email_sent_at' => self::utc( 86400 * 3000 ), 'email' => 'old@example.com' ) );
		$logged = $this->follow_up( array( 'email_send_log' => '["2026-03-04 10:00:00"]', 'email' => 'log@example.com' ) );
		$zero   = $this->follow_up( array( 'email_sent_at' => '1970-01-01 00:00:01', 'email_send_log' => '["x"]', 'email' => 'zero@example.com' ) );
		$none   = $this->follow_up( array( 'email' => 'Jordan@example.com', 'operator_status' => ZSV_Admin::EARNED[0], 'review_left' => null, 'crm_status' => 'Open' ) );
		$won    = $this->follow_up( array( 'email' => 'sam@example.com', 'operator_status' => ZSV_Admin::EARNED[0], 'crm_status' => 'WON' ) );
		$ids    = function ( ?array $rows ) { $ids = array_map( 'intval', array_column( (array) $rows, 'id' ) ); sort( $ids ); return $ids; };
		$since  = self::utc( 86400 * 365 );
		$this->assertSame( array( $recent, $logged, $zero ), $ids( self::call( $c, 'emailed_rows', $since, array() ) ) );
		$this->assertSame( array( $recent, $logged, $zero, $none ), $ids( self::call( $c, 'emailed_rows', $since, array( $none => 'x' ) ) ), 'one only the list remembers' );
		$this->assertSame( array( $none ), $ids( self::call( 'ZSV_Admin', 'waiting_rows' ) ) );
		$c::unrecorded_add( $none, self::utc( 60 ) );
		$this->assertSame( array( $none ), array_map( 'intval', array_keys( $c::unrecorded() ) ) );
		$found = $c::emailed_elsewhere( 'JORDAN@example.com', $won );
		$this->assertSame( $none, $found['id'] );
		$this->assertNull( $c::emailed_elsewhere( 'nobody@example.com', $won ) );
		$listed = array_map( 'intval', array_column( ZSV_Admin::sent_rows(), 'id' ) );
		$this->assertContains( $none, $listed );
		$this->assertContains( $recent, $listed );
		$this->assertContains( $old, $listed );
	}

	public function test_who_is_not_asked_again(): void {
		$m = ( new ReflectionClass( 'ZSV_Survey_Manager' ) )->newInstanceWithoutConstructor();
		$this->follow_up( array( 'email' => 'old@example.com' ) );
		$this->follow_up( array( 'email' => 'no@example.com', 'operator_status' => 'excluded' ) );
		$this->follow_up( array( 'email' => 'new@example.com', 'created_at' => $this->value( 'SELECT NOW()' ) ) );
		$asked = function ( string $email ) use ( $m ) { return $m->recently_surveyed( array( 'email' => $email ) ); };
		$this->assertSame( array( false, true, true, false ), array( $asked( 'old@example.com' ), $asked( 'No@example.com' ), $asked( 'new@example.com' ), $asked( 'nobody@example.com' ) ) );
	}

	public function test_what_is_remembered_about_an_invoice(): void {
		ZSV_DB::remember_invoice( 1001, 'zero_value_document', 'one' );
		ZSV_DB::remember_invoice( 1001, 'eligible', "two \u{1F4C4}" );
		ZSV_DB::remember_invoice( 1002, 'excluded_company' );
		$this->assertSame( array( 1001 => 'eligible', 1002 => 'excluded_company' ), array_replace( array( 1001 => '', 1002 => '' ), ZSV_DB::known_dispositions( array( 1001, 1002, 1003, 0 ) ) ) );
		$this->assertSame( "two \u{1F4C4}", $this->value( 'SELECT batch_tag FROM ' . ZSV_DB::memory_table() . ' WHERE invoice_id = 1001' ) );
	}

	/** A follow-up whose words are longer than their columns is still opened: without a row a customer is asked with every batch. */
	public function test_a_follow_up_with_long_words(): void {
		$crm = new class() {
			public function create_lead( array $payload ): array {
				return array( 'id' => 77 );
			}
		};
		$m   = new ZSV_Survey_Manager( new stdClass(), $crm );
		$r   = $m->create_survey_lead( array( 'first_name' => str_repeat( "\u{00E9}", 400 ), 'last_name' => 'Reed', 'email' => 'Alex@Example.com', 'city' => str_repeat( 'c', 300 ), 'amount' => '1234.56', 'work_description' => str_repeat( "\u{1F6AA}", 20000 ) ), 3, null );
		$this->assertTrue( $r['ok'], (string) ( $r['reason'] ?? '' ) );
		$row = (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . ZSV_DB::leads_table() . ' WHERE id = ' . (int) $r['wp_lead_id'], ARRAY_A );
		$this->assertSame( array( str_repeat( "\u{00E9}", 255 ), 'alex@example.com', '77', '1234.56' ), array( $row['first_name'], $row['email'], $row['crm_lead_id'], $row['total_amount'] ) );
		$this->assertSame( 16000, mb_strlen( $row['work_description'] ) );
	}

	public function test_a_batch_that_is_over(): void {
		$row = $this->put( ZSV_DB::BATCHES_TABLE, array( 'batch_tag' => 'one', 'total_invoices' => 9, 'status' => 'running' ) );
		self::call( 'ZSV_Batch', 'finish', array( 'row' => $row, 'created' => 4, 'stats' => array( 'do_not_survey' => 2, 'lookup_failed' => 1, 'create_failed' => 1 ) ), 'stopped' );
		$b = (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . ZSV_DB::batches_table() . " WHERE id = {$row}", ARRAY_A );
		$this->assertSame( array( '2', '1', '5', '4', '1', 'stopped' ), array( $b['do_not_survey'], $b['lookup_failed'], $b['eligible'], $b['leads_created'], $b['errors'], $b['status'] ) );
	}
}
