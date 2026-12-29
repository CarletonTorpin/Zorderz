<?php
/**
 * Dot Plot on real tables. First each mark beside its own app's figure for the same days: an estimate written, a photo, a
 * job, an invoice, a survey, a lead, a commission, hours, and a read of a mailbox count the same on a plot as they do in the
 * app that keeps them. Then who sees whose rows, and the saved plots.
 *
 * @package Zorderz\Tests
 */

final class StatementsDotPlotTest extends ZDZ_Database_Case {

	/** Last month, whole: every app can be asked for it, and nothing that a test does "now" falls into it. */
	private $from;
	private $to;
	private $admin;
	private $alex;
	private $jordan;

	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'America/Chicago' );
		$first        = ( new DateTimeImmutable( current_time( 'Y-m' ) . '-01' ) )->modify( '-1 month' );
		$this->from   = $first->format( 'Y-m-d' );
		$this->to     = $first->modify( '+1 month -1 day' )->format( 'Y-m-d' );
		$this->admin  = $this->member( 'Casey Example', 'administrator' );
		$this->alex   = $this->member( 'Alex Example', 'zdz_sales', 'AE' );
		$this->jordan = $this->member( 'Jordan Example', 'zdz_sales', 'JE' );
		$this->forget();
	}

	public function tear_down() {
		$this->forget(); // whose code is whose lasts a request, and the next test has its own people
		parent::tear_down();
	}

	private function member( string $name, string $role, string $code = '' ): int {
		$uid = $this->person( $name, $role, $code );
		update_user_meta( $uid, 'zdz_allowed_apps', array( 'dotplot', 'jobs', 'hours', 'scheduler', 'zdz-media', 'estimate-creator', 'leads' ) );
		return $uid;
	}

	private function forget(): void {
		ZDP_Marks::flush();
		ZDP_Rows::flush();
		ZEST_Salesperson::flush();
		ZJOB_Scope::flush_memo();
		ZANA_Ledger_Access::flush();
		ZDZ_Data_Permissions::flush_cache();
	}

	/** The n-th of last month at this hour, by the business's clock. */
	private function here( int $day, string $at = '10:00:00' ): string {
		return substr( $this->from, 0, 8 ) . sprintf( '%02d ', $day ) . $at;
	}

	/** The same moment in UTC. */
	private function utc( int $day, string $at = '10:00:00' ): string {
		return ( new DateTimeImmutable( $this->here( $day, $at ), wp_timezone() ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private function drawn( $marks, int $viewer, array $more = array() ): array {
		$this->forget();
		$g = ZDP_Grid::draw( $more + array( 'rows' => 'party', 'marks' => (array) $marks, 'window' => array( 'from' => $this->from, 'to' => $this->to ) ), $viewer );
		$this->assertIsArray( $g, is_wp_error( $g ) ? $g->get_error_message() : '' );
		return json_decode( wp_json_encode( $g ), true ); // as the page reads it
	}

	/** [ row => how many ] of one mark, for the rows that have any. */
	private function counted( string $mark, int $viewer, array $more = array() ): array {
		$g = $this->drawn( $mark, $viewer, $more );
		$this->assertContains( $g['marks'][0]['state'], array( 'ok', 'none' ), $mark . ': ' . wp_json_encode( $g['notes'] ) );
		$out = array();
		foreach ( $g['cells'] as $row => $days ) {
			$out[ $row ] = array_sum( array_map( 'array_sum', $days ) );
		}
		return $out;
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'customer_name' => 'Sam Example', 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_by' => $this->alex, 'created_at' => $this->here( 5 ) ) );
	}
	private function job( array $more = array() ): int {
		return $this->put( 'zdz_jobs', $more + array( 'customer_name' => 'Sam Example', 'status' => 'open', 'created_by' => $this->alex, 'created_at' => $this->utc( 5 ), 'updated_at' => $this->utc( 5 ) ) );
	}

	/* ── the same count as the app ──────────────────────────────────────────────────────────────────────────── */

	public function test_estimates(): void {
		$this->estimate( array( 'created_at' => $this->here( 5, '23:30:00' ), 'sent_at' => $this->utc( 5, '23:40:00' ) ) );   // in UTC the 6th
		$this->estimate( array( 'created_at' => $this->here( 7 ), 'sent_at' => $this->utc( 8 ) ) );
		$this->estimate( array( 'created_by' => $this->jordan, 'accepted_at' => $this->utc( 9 ), 'accepted_by' => $this->jordan, 'status' => 'accepted' ) );
		$this->estimate( array( 'created_by' => $this->jordan, 'accepted_at' => $this->utc( 10 ), 'accepted_by' => 0, 'status' => 'accepted' ) );
		$this->estimate( array( 'created_by' => $this->jordan, 'created_at' => $this->here( 12 ), 'pv_test' => 77, 'sent_at' => $this->utc( 12 ), 'accepted_at' => $this->utc( 12 ), 'accepted_by' => $this->jordan ) );
		$this->estimate( array( 'created_at' => gmdate( 'Y-m-d H:i:s', strtotime( $this->from ) - 3 * 86400 ) ) );           // the month before

		$own = array();
		foreach ( array( $this->alex, $this->jordan ) as $uid ) {
			$own[ $uid ] = count( array_filter( ZEST_Lists::reply( $uid, 'history' )['rows'], function ( $r ) { return $r['created'] >= $this->from && substr( $r['created'], 0, 10 ) <= $this->to; } ) );
		}
		$this->assertSame( array( $this->alex => 2, $this->jordan => 2 ), $own );
		$this->assertEqualsCanonicalizing( $own, $this->counted( 'estimate.created', $this->admin ) );
		$this->assertSame( array( $this->alex => 2 ), $this->counted( 'estimate.sent', $this->admin ) );
		$this->assertSame( array( $this->jordan => 1, ZDP_Marks::NOBODY => 1 ), $this->counted( 'estimate.accepted', $this->admin ) );

		$g = $this->drawn( array( 'estimate.sent' ), $this->admin );
		$this->assertSame( array( substr( $this->from, 0, 8 ) . '05', substr( $this->from, 0, 8 ) . '08' ), array_map( static function ( $d ) use ( $g ) { return $g['days'][ $d ]; }, array_keys( $g['cells'][ $this->alex ] ) ), 'late in the evening is still that day' );
	}

	/** As Estimates itself records one: by a person, or by the billing system. */
	public function test_an_acceptance_recorded_now(): void {
		global $wpdb;
		$row = static function ( int $id ) use ( $wpdb ) { return $wpdb->get_row( 'SELECT * FROM ' . self::t( 'zest_estimates' ) . " WHERE id = {$id}", ARRAY_A ); };
		$this->assertTrue( ZEST_Accept_Watch::stamp( $row( $this->estimate() ), 'manual', $this->alex ) );
		$this->assertTrue( ZEST_Accept_Watch::stamp( $row( $this->estimate() ), 'sync', 0 ) );
		$g = $this->drawn( 'estimate.accepted', $this->admin, array( 'window' => array( 'last' => 7 ) ) );
		$this->assertSame( array( 6 => array( 1 ) ), $g['cells'][ $this->alex ], 'today is the last column' );
		$this->assertSame( array( 6 => array( 1 ) ), $g['cells'][ ZDP_Marks::NOBODY ] );
	}

	public function test_photos(): void {
		$put = function ( array $more ) {
			$this->put( 'zdz_user_media', $more + array( 'user_id' => $this->alex, 'media_type' => 'photo', 'filename' => 'a.jpg', 'file_url' => 'https://example.com/a.jpg', 'source_app' => 'zdz-camera', 'privacy' => 'private', 'created_at' => $this->here( 9 ), 'updated_at' => $this->here( 9 ) ) );
		};
		$put( array( 'captured_at' => $this->here( 8, '23:50:00' ) ) );
		$put( array( 'media_type' => 'estimate_photo' ) );
		$put( array( 'media_type' => 'image', 'captured_at' => '1970-01-01 00:00:00' ) );   // no real time: the day it was added
		$put( array( 'media_type' => 'video' ) );
		$put( array( 'media_type' => 'sketch' ) );
		$put( array( 'user_id' => $this->jordan ) );
		$n = 0;
		foreach ( array( array( 1, 14 ), array( 15, 28 ) ) as list( $a, $b ) ) {
			$n += ZML_My_Counts::from_capability( array( 'user_id' => $this->alex, 'from' => substr( $this->here( $a ), 0, 10 ), 'to' => substr( $this->here( $b ), 0, 10 ) ) )['week']['photos'];
		}
		$this->assertSame( 3, $n );
		$this->assertSame( array( $this->alex => 3, $this->jordan => 1 ), $this->counted( 'photo.captured', $this->admin ) );
	}

	public function test_jobs(): void {
		$a = $this->job( array( 'sp_code' => 'JE', 'scheduled_start_utc' => $this->utc( 12 ), 'scheduled_by' => $this->alex ) );
		$b = $this->job( array( 'assigned_user_id' => $this->jordan, 'status' => 'done', 'worker_done_at' => $this->utc( 13 ), 'closed_at' => $this->utc( 14 ), 'closed_by' => $this->alex ) );
		$c = $this->job( array( 'created_by' => $this->jordan, 'status' => 'done', 'closed_at' => $this->utc( 20 ) ) );   // it closed by itself
		$t = $this->job( array( 'customer_name' => 'Test Customer' ) );
		update_option( ZJOB_Jobs::CLEARED_OPT, array( $t ) );

		$list = array_column( ZJOB_Jobs::list_for( $this->admin ), 'id' );
		$this->assertEqualsCanonicalizing( array( $a, $b, $c ), array_map( 'intval', $list ) );
		$this->assertSame( count( $list ), array_sum( $this->counted( 'job.created', $this->admin ) ) );
		$this->assertSame( array( $this->alex => 2, $this->jordan => 1 ), $this->counted( 'job.created', $this->admin ) );
		$this->assertSame( array( $this->alex => 1 ), $this->counted( 'job.scheduled', $this->admin ) );
		$this->assertSame( array( $this->jordan => 1 ), $this->counted( 'job.worker_done', $this->admin ) );
		$this->assertSame( array( $this->alex => 1, ZDP_Marks::NOBODY => 1 ), $this->counted( 'job.closed', $this->admin ) );
		$this->assertSame( array( $this->jordan => 1 ), $this->counted( 'job.by_sp_code', $this->admin ) );

		$jobs = array( 'rows' => 'job', 'sort' => array( 'by' => 'name' ), 'group' => array( 'status' ) );
		$g    = $this->drawn( array( 'job.created', 'job.scheduled', 'job.worker_done', 'job.closed' ), $this->admin, $jobs );
		$this->assertSame( array( 'job', 3, 3 ), array( $g['spec']['family'], $g['shown'], $g['total'] ) );
		$this->assertSame( array( array( 'Open' ), array( 'Done' ) ), array_column( $g['bands'], 'path' ), 'in the order of the work' );
		$this->assertSame( array( 4 => array( 1 ), 12 => array( 2 => 1 ), 13 => array( 3 => 1 ) ), $g['cells'][ $b ] );

		// A person's own: made by them, theirs to do, or carrying their code. The Jobs list says the same.
		foreach ( array( $this->alex, $this->jordan ) as $uid ) {
			$mine = array_map( 'strval', array_column( ZJOB_Jobs::list_for( $uid ), 'id' ) );
			$this->assertEqualsCanonicalizing( $mine, array_map( 'strval', array_keys( $this->drawn( 'job.created', $uid, $jobs )['cells'] ) ) );
		}
	}

	public function test_who_is_active(): void {
		foreach ( array( $this->alex, $this->alex, $this->jordan ) as $uid ) {
			ZJOB_User_Log::log( $uid, 'opened', '', 'jobs' );
		}
		$own = array_column( ZJOB_User_Log::active_users( 7 ), 'actions', 'user_id' );
		$got = $this->counted( 'usage.active', $this->admin, array( 'window' => array( 'last' => 7 ) ) );
		foreach ( array( $this->alex => 2, $this->jordan => 1 ) as $uid => $n ) {
			$this->assertSame( array( $n, $n ), array( (int) $own[ $uid ], $got[ $uid ] ) );
		}
	}

	private function invoice( int $id, int $day, array $more = array() ): void {
		$this->put( 'zana_ledger_invoices', $more + array( 'invoice_id' => $id, 'invoice_number' => (string) $id, 'inv_date' => substr( $this->here( $day ), 0, 10 ), 'amount' => '100.00', 'outstanding' => '100.00', 'status' => 2, 'rep_code' => 'AE', 'synced_at' => $this->utc( 28 ) ) );
	}

	public function test_invoices(): void {
		update_option( ZANA_Ledger::STATE_OPTION, array( 'invoices' => array( 'rows' => 6 ) ) );
		$paid = array( 'outstanding' => '0.00', 'paid' => '100.00', 'status' => 4, 'paid_date' => substr( $this->here( 20 ), 0, 10 ) );
		$this->invoice( 1001, 3 );
		$this->invoice( 1002, 4, $paid );
		$this->invoice( 1003, 5, array( 'rep_code' => 'AE/JE' ) + $paid );
		$this->invoice( 1004, 6, array( 'rep_code' => '' ) + $paid );
		$this->invoice( 1005, 7, array( 'status' => 0 ) );                       // a draft
		$this->invoice( 1006, 8, array( 'vis_state' => 1 ) );                    // deleted
		$this->invoice( 1007, 9, array( 'amount' => '0.00', 'outstanding' => '0.00' ) );
		$this->invoice( 1008, 10, array( 'outstanding' => '40.00', 'paid' => '60.00', 'paid_date' => substr( $this->here( 20 ), 0, 10 ) ) );  // in part: not paid

		$raised = $this->counted( 'invoice.raised', $this->admin );
		$paids  = $this->counted( 'invoice.paid', $this->admin );
		foreach ( array( 'AE' => $this->alex, 'JE' => $this->jordan ) as $code => $uid ) {
			$f = array( 'reps' => array( $code ) );
			$p = array( $this->from, $this->to );
			$this->assertSame( ZANA_Ledger_Figures::sales( $f, $p )['jobs'], $raised[ $uid ] );
			$this->assertSame( ZANA_Ledger_Figures::paid( $f, $p )['n'], $paids[ $uid ] );
		}
		$this->assertSame( array( 4, 1, 1 ), array( $raised[ $this->alex ], $raised[ $this->jordan ], $raised[ ZDP_Marks::NOBODY ] ) );
		$this->assertSame( array( 2, 1, 1 ), array( $paids[ $this->alex ], $paids[ $this->jordan ], $paids[ ZDP_Marks::NOBODY ] ) );
		// On Alex's own plot, Jordan's invoice is not "nobody's".
		$this->invoice( 1009, 11, array( 'rep_code' => 'JE' ) );
		$this->assertSame( array( $this->alex => 4, ZDP_Marks::NOBODY => 1 ), $this->counted( 'invoice.raised', $this->alex ) );
	}

	public function test_without_a_copy_of_the_billing_there_is_no_mark_for_it(): void {
		delete_option( ZANA_Ledger::STATE_OPTION );
		$this->forget();
		$this->assertNull( ZDP_Marks::get( 'invoice.raised' ) );
		$this->assertNotNull( ZDP_Marks::get( 'estimate.sent' ) );
	}

	public function test_surveys(): void {
		$put = function ( array $more ) {
			return $this->put( substr( ZSV_DB::leads_table(), strlen( $GLOBALS['wpdb']->prefix ) ), $more + array( 'batch_id' => 1, 'first_name' => 'Sam', 'email' => 'sam@example.com', 'salesperson_code' => 'AE', 'salesperson_name' => 'Alex Example', 'created_at' => $this->here( 2 ) ) );
		};
		$put( array( 'email_sent_at' => $this->here( 6, '23:59:00' ) ) );
		$put( array( 'email_sent_at' => $this->here( 6 ), 'email' => 'SAM@example.com ' ) );                                   // the same customer, two rows
		$put( array( 'email_sent_at' => $this->here( 7 ), 'email' => 'quinn@example.com', 'salesperson_code' => '', 'salesperson_name' => 'jordan example' ) );
		$put( array( 'email_sent_at' => $this->here( 8 ), 'email' => 'robin@example.com', 'salesperson_code' => 'QQ', 'salesperson_name' => 'Alex Example' ) );  // the code decides
		$put( array( 'review_left' => 1, 'review_date' => $this->here( 9 ), 'email' => 'blake@example.com' ) );
		$put( array( 'review_left' => 0, 'review_date' => $this->here( 9 ), 'email' => 'devin@example.com' ) );

		$c = ZSV_Counts::month_counts( ZSV_Counts::month_window( substr( $this->from, 0, 7 ) ) )['counts'];
		$g = $this->drawn( 'survey.emailed', $this->admin );
		$this->assertSame( array( $this->alex => 1, $this->jordan => 1 ), $this->counted( 'survey.emailed', $this->admin ) );
		$this->assertMatchesRegularExpression( '/^1 “Survey sent” names nobody on the team/u', $g['notes'][0]['text'] );
		$this->assertSame( 3, $c['emails_sent'], 'the two drawn and the one that is not' );
		$this->assertSame( array( $this->alex => $c['reviews_left'] ), $this->counted( 'review.found', $this->admin ) );
	}

	public function test_leads(): void {
		$real = $this->put( 'zl_batches', array( 'batch_tag' => 'A', 'status' => 'complete', 'filed_at' => $this->utc( 3 ), 'created_at' => $this->utc( 3 ) ) );
		$test = $this->put( 'zl_batches', array( 'batch_tag' => 'B', 'status' => 'complete', 'is_test' => 1, 'created_at' => $this->utc( 3 ) ) );
		foreach ( array( array( $real, $this->alex ), array( $real, $this->alex ), array( $real, null ), array( $test, $this->alex ) ) as list( $batch, $uid ) ) {
			$this->put( 'zl_leads', array( 'batch_id' => $batch, 'first_name' => 'Sam', 'assigned_user_id' => $uid, 'assigned_at' => $this->utc( 3 ), 'created_at' => $this->utc( 3, '22:00:00' ) ) );
		}
		$own = ZL_Counts::from_capability( array( 'user_id' => $this->alex, 'tier' => 'staff' ) );
		$this->assertSame( array( $this->alex => $own['mine_now']['to_contact'] ), $this->counted( 'lead.created', $this->admin ) );
	}

	public function test_commission(): void {
		foreach ( array( 1001, 1002, 1003 ) as $inv ) {
			$this->put( 'zcc_commission_ledger', array( 'user_id' => $this->alex, 'invoice_id' => $inv, 'period_key' => '2026-01' ) );
		}
		$n = ZCC_Ledger::finalize_invoices( $this->alex, array( 1001, 1002 ), $this->admin );
		$this->assertSame( array( $this->alex => $n ), $this->counted( 'commission.finalized', $this->admin, array( 'window' => array( 'last' => 7 ) ) ) );
	}

	public function test_hours(): void {
		$put = function ( int $uid, int $day, string $a, ?string $b, int $min, array $more = array() ) {
			$this->put( 'zhr_entries', $more + array( 'user_id' => $uid, 'work_date' => substr( $this->here( $day ), 0, 10 ), 'start_at' => $this->here( $day, $a ), 'end_at' => $b ? $this->here( $day, $b ) : null, 'minutes' => $min, 'created_at' => $this->here( $day ) ) );
		};
		$put( $this->alex, 3, '08:00:00', '12:00:00', 240 );
		$put( $this->alex, 3, '12:30:00', '16:00:00', 210 );
		$put( $this->alex, 30 <= (int) substr( $this->to, 8 ) ? 28 : 27, '08:00:00', '09:30:00', 90 );
		$put( $this->alex, 6, '08:00:00', '10:00:00', 120, array( 'deleted_at' => $this->here( 7 ) ) );
		$put( $this->jordan, 4, '08:00:00', '10:00:00', 120 );
		$own = ZHR_REST::build( $this->alex, $this->from, $this->to, $this->admin, false )['totals']['worked'];
		$this->assertSame( 540, $own );
		$put( $this->alex, 5, '08:00:00', null, 0 );   // never finished: it counts as nothing until somebody says when
		$this->assertSame( array( $this->alex => $own, $this->jordan => 120 ), $this->counted( 'hours.worked', $this->admin ) );
		$this->assertSame( array( $this->jordan => 120 ), $this->counted( 'hours.worked', $this->jordan ), 'their own only' );
		$this->assertSame( 'minutes', $this->drawn( 'hours.worked', $this->admin )['marks'][0]['unit'] );
	}

	public function test_reads_of_somebody_elses_mailbox_are_for_administrators(): void {
		$this->forget();
		$this->assertNull( ZDP_Marks::get( 'mail.read_own' ), 'not before the Email app is set up' );
		$log = static function ( ...$a ) { self::call( 'ZIB_Gatekeeper', 'log', ...$a ); };
		$log( $this->admin, $this->alex, 'admin_search', 'allow', '', 'x', 3 );
		$log( $this->admin, $this->alex, 'admin_search', 'allow', 'open:12', '', 1 );
		$log( $this->admin, $this->alex, 'admin_search', 'deny', 'open not permitted', '', 0 );
		$log( $this->admin, $this->jordan, 'admin_search', 'allow', 'gate:on', '', 1 );
		$log( $this->admin, $this->jordan, 'admin_search', 'deny', 'gate:not permitted', '', 0 );
		$log( $this->alex, $this->alex, 'owner_search', 'allow', '', 'x', 3 );

		update_option( ZIB_Settings::OPT_FLAG, 'yes' );
		update_option( ZIB_Settings::OPT_SECRET, 'test-secret' );
		ZIB_Settings::update_config( array( 'tenant_id' => 'a', 'client_id' => 'b' ) );
		$last = array( 'window' => array( 'last' => 7 ) );
		$rows = ZIB_Gatekeeper::access_log_recent( $this->admin, true )['rows'];
		$sum  = 0;
		foreach ( array( 'viewed_other' => $this->alex, 'searched_other' => $this->alex, 'denied_other' => $this->alex, 'gate_changed' => $this->jordan ) as $what => $of ) {
			$this->assertSame( array( $this->admin => 1 ), $this->counted( "mail.{$what}.by_reader", $this->admin, $last ), $what );
			$this->assertSame( array( $of => 1 ), $this->counted( "mail.{$what}.of_mailbox", $this->admin, $last ), $what );
			$sum++;
		}
		$this->assertSame( $sum, count( $rows ) - 1, 'all but the change of the readers that was refused' );
		$this->assertSame( array( $this->alex => 1 ), $this->counted( 'mail.read_own', $this->admin, $last ) );
		$this->assertSame( 'withheld', $this->drawn( 'mail.read_own', $this->alex, $last )['marks'][0]['state'] );
	}

	/* ── who sees what ──────────────────────────────────────────────────────────────────────────────────────── */

	public function test_whose_rows(): void {
		$this->estimate();
		$this->estimate( array( 'created_by' => $this->jordan ) );
		$lead = $this->member( 'Riley Example', 'zdz_operator' );
		ZDZ_Hierarchy::set_crew( $lead, array( $this->alex ), $this->admin );
		$shared = $this->member( 'Shop Tablet', 'zdz_general' );

		$rows = function ( int $uid ) {
			$out = array();
			foreach ( $this->drawn( 'estimate.created', $uid, array( 'sort' => array( 'by' => 'name' ) ) )['bands'] as $b ) {
				$out = array_merge( $out, array_column( $b['rows'], 'key' ) );
			}
			return $out;
		};
		$all = $rows( $this->admin );
		$this->assertSame( array(), array_diff( array( (string) $this->alex, (string) $this->jordan, (string) $lead ), $all ) );
		$this->assertNotContains( (string) $shared, $all, 'a device is no person' );
		$this->assertSame( array( (string) $this->alex ), $rows( $this->alex ) );
		$this->assertSame( array( (string) $this->alex, (string) $lead ), $rows( $lead ) );
		$this->assertSame( array( $this->alex => 1 ), $this->counted( 'estimate.created', $lead ) );

		$no = ZDP_Grid::draw( array( 'rows' => 'party', 'marks' => array( 'estimate.created' ) ), $shared );
		$this->assertWPError( $no );
		$out = $this->member( 'Quinn Example', 'zdz_sales' );
		update_user_meta( $out, 'zdz_allowed_apps', array( 'jobs' ) );
		$this->assertWPError( ZDP_Grid::draw( array( 'rows' => 'party', 'marks' => array( 'estimate.created' ) ), $out ) );
	}

	public function test_money_is_not_read_for_somebody_who_may_not_see_it(): void {
		update_option( ZANA_Ledger::STATE_OPTION, array( 'invoices' => array( 'rows' => 1 ) ) );
		$this->invoice( 1001, 4, array( 'outstanding' => '0.00', 'paid_date' => substr( $this->here( 20 ), 0, 10 ) ) );
		$lead = $this->member( 'Riley Example', 'zdz_operator', 'RE' );
		ZDZ_Hierarchy::set_crew( $lead, array( $this->alex ), $this->admin );
		$read = 0;
		$was  = ZANA_Ledger_Figures::$rows;
		ZANA_Ledger_Figures::$rows = static function () use ( &$read ) { $read++; return array(); };
		try {
			$g = $this->drawn( array( 'invoice.raised', 'invoice.paid' ), $lead );
			$this->assertSame( array( 1, array( 'none', 'withheld' ) ), array( $read, array_column( $g['marks'], 'state' ) ), 'the one was read, the other never' );
			$this->assertSame( 'Not on this plot: Invoice paid.', $g['notes'][0]['text'] );
		} finally {
			ZANA_Ledger_Figures::$rows = $was;
		}
		$this->assertSame( array( $this->alex => 1 ), $this->counted( 'invoice.paid', $this->alex ), 'a salesperson sees their own' );
		$this->assertArrayNotHasKey( 'invoice.paid', ZDP_Ai::menu( $lead )['party']['marks'], 'nor is it named to them' );
	}

	/* ── saved plots ────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_saved_plots(): void {
		$spec = array( 'rows' => 'party', 'marks' => array( 'estimate.sent', 'estimate.created' ), 'window' => array( 'last' => 28 ) );
		$this->assertWPError( ZDP_Plots::save( $spec, $this->alex ), 'an administrator saves' );
		$a = ZDP_Plots::save( $spec, $this->admin );
		$b = ZDP_Plots::save( $spec + array( 'title' => 'Mine' ), $this->admin, 'private' );
		$this->assertSame( array( 1, 'Estimate written, Estimate sent, by day: people' ), array( (int) substr( $b['code'], -4 ) - (int) substr( $a['code'], -4 ), $a['title'] ) );
		$this->assertSame( array( 'estimate.created', 'estimate.sent' ), $a['spec']['marks'] );

		$this->assertNotNull( ZDP_Plots::get( $a['code'], $this->alex ) );
		$this->assertNull( ZDP_Plots::get( $b['code'], $this->alex ), 'as one that does not exist' );
		$this->assertSame( array( 2, 1 ), array( ZDP_Plots::count_for( $this->admin ), ZDP_Plots::count_for( $this->alex ) ) );
		$GLOBALS['wpdb']->query( 'UPDATE ' . ZDP_DB::table() . " SET last_opened_at = '2026-01-01 00:00:00'" );
		ZDP_Plots::opened( $a['id'] );
		$this->assertSame( array( $a['code'], $b['code'] ), array_column( ZDP_Plots::all_for( $this->admin, 4 ), 'code' ), 'the last opened first' );
		$this->assertIsArray( ZDP_Grid::draw( ZDP_Plots::get( $a['code'], $this->alex )['spec'], $this->alex, $a['code'] ) );

		$this->assertFalse( ZDP_Plots::archive( $a['code'], $this->alex ) );
		$this->assertTrue( ZDP_Plots::archive( $a['code'], $this->admin ) );
		$this->assertNull( ZDP_Plots::get( $a['code'], $this->admin ) );
		$this->assertSame( '1', $this->value( 'SELECT COUNT(*) FROM ' . ZDP_DB::table() . ' WHERE archived_at IS NOT NULL' ), 'the row stays' );
		$c = ZDP_Plots::save( $spec, $this->admin );
		$this->assertGreaterThan( $b['code'], $c['code'], 'a code is never given twice' );
	}

	public function test_one_plot_at_a_time(): void {
		$a = ZDP_Lock::take( 'x' );
		$this->assertNotSame( '', $a );
		$this->assertSame( '', ZDP_Lock::take( 'x' ) );
		$GLOBALS['wpdb']->query( 'UPDATE ' . $GLOBALS['wpdb']->options . " SET option_value = '" . time() . "|3e90' WHERE option_name LIKE 'zdp_lock_%'" );
		$this->assertSame( '', ZDP_Lock::take( 'x' ), 'whatever the random part looks like' );
		$GLOBALS['wpdb']->query( 'UPDATE ' . $GLOBALS['wpdb']->options . " SET option_value = '{$a}' WHERE option_name LIKE 'zdp_lock_%'" );
		$this->assertNotSame( '', ZDP_Lock::take( 'y' ) );
		ZDP_Lock::release( 'x', 'somebody else’s' );
		$this->assertSame( '', ZDP_Lock::take( 'x' ) );
		ZDP_Lock::release( 'x', $a );
		$this->assertNotSame( '', ZDP_Lock::take( 'x' ) );
		$GLOBALS['wpdb']->query( 'UPDATE ' . $GLOBALS['wpdb']->options . " SET option_value = '1000|old' WHERE option_name LIKE 'zdp_lock_%'" );
		$this->assertNotSame( '', ZDP_Lock::take( 'x' ), 'one left behind is taken over' );
	}
}
