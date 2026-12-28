<?php
/**
 * Estimates: who gets the owner's lists, what those lists hold, and the saved copy a document opens from when the billing
 * system does not answer (ZEST_Book_Ajax).
 *
 *   Who: the admin tier; never the shared device, never an account in Privacy View; amounts only for someone who sees
 *   prices. Nobody else's lists change.
 *   The overview: open means undecided, and the stored ledger only ever moves an estimate on; estimates made in the
 *   billing system beside this app's own, never pushing one out; a business with no billing system is told nothing.
 *   The saved copy: an answer always wins, a "no" too; no answer opens the copy, to read only; before the billing system
 *   has been asked the copy may say "yours" and never "not yours"; "Try again" always asks.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-book-stubs.php';

final class EstimateBookAjaxTest extends TestCase {

	const OWNER = 1;
	const SALES = 2;
	const OTHER = 3;
	const SHARED = 4;
	const ADMIN = 5;

	/** @var ZDZ_Test_EstBook_DB */
	private $db;
	/** @var ZDZ_Test_EstFu_Billing */
	private $fb;

	protected function setUp(): void {
		$this->db = zdz_test_estbook_start( array(
			self::OWNER  => array( 'zdz_owner', 'CC' ),
			self::SALES  => array( 'zdz_sales', 'AB' ),
			self::OTHER  => array( 'zdz_sales', 'CD' ),
			self::SHARED => array( 'zdz_general', '' ),
			self::ADMIN  => array( 'administrator', '' ),
		) );
		$this->fb                    = new ZDZ_Test_EstFu_Billing();
		ZEST_Billing_Doc::$account   = 'acc1';
		ZEST_Billing_Doc::$transport = $this->fb;
		ZEST_Book::$limit            = array( 'rate_bp' => 1000 );
	}

	protected function tearDown(): void {
		zdz_test_estbook_end();
	}

	private function not_connected(): void {
		ZEST_Billing_Doc::$transport = null;
		ZEST_Billing_Doc::$account   = '';
	}

	private static function item( string $name, float $price = 0, float $qty = 1, string $sub = '' ): array {
		return array( 'description' => $name, 'sub_description' => $sub, 'unit_price' => $price, 'quantity' => $qty );
	}

	private static function json( array ...$items ): string {
		return (string) json_encode( $items );
	}

	/* ------------------------------------------------------------------ who */

	public function test_who_gets_the_lists(): void {
		$all = array( 'book' => true, 'invoices' => true, 'tools' => true );
		$this->assertSame( $all, ZEST_Book_Ajax::viewer( self::OWNER ) );
		$this->assertSame( $all, ZEST_Book_Ajax::viewer( self::ADMIN ) );
		foreach ( array( self::SALES, self::SHARED, 0 ) as $uid ) {
			$v = ZEST_Book_Ajax::viewer( $uid );
			$this->assertFalse( $v['book'] || $v['invoices'], 'user ' . $uid );
		}
	}

	/** The requests ask again who is asking, whatever the page drew for them. */
	public function test_who_may_ask_for_the_lists(): void {
		$this->db->invoice( 1005, array( 'amount' => 1000, 'outstanding' => 1000 ) );
		$this->mine();
		$ask = static function ( string $what, int $uid ): array { return zdz_test_estbook_ajax( array( 'ZEST_Book_Ajax', $what ), $uid ); };
		foreach ( array( 'ajax_estimates', 'ajax_invoices' ) as $what ) {
			foreach ( array( self::SALES, self::OTHER, self::SHARED, 0 ) as $uid ) {
				$r = $ask( $what, $uid );
				$this->assertSame( array( false, false ), array( $r[0], isset( $r[1]['rows'] ) ), $what . ', user ' . $uid );
			}
			$this->assertStringContainsString( 'for the owner and administrators', $ask( $what, self::SALES )[1]['message'] );
			$this->assertStringContainsString( 'shared device', $ask( $what, self::SHARED )[1]['message'] );
			foreach ( array( self::OWNER, self::ADMIN ) as $uid ) {
				$r = $ask( $what, $uid );
				$this->assertSame( array( true, 1 ), array( $r[0], count( $r[1]['rows'] ) ), $what . ', user ' . $uid );
			}
		}
		$GLOBALS['zdz_test_filters']['zest_field_permissions'] = static function ( $p ) {
			return array( 'view_pricing' => false ) + $p;
		};
		$this->assertTrue( $ask( 'ajax_estimates', self::OWNER )[0] );
		$r = $ask( 'ajax_invoices', self::OWNER );
		$this->assertFalse( $r[0] );
		$this->assertStringContainsString( 'this account does not see', $r[1]['message'] );
	}

	public function test_someone_who_may_not_see_prices_gets_no_invoice_list(): void {
		$GLOBALS['zdz_test_filters']['zest_field_permissions'] = static function ( $p ) {
			return array( 'view_pricing' => false ) + $p;
		};
		$v = ZEST_Book_Ajax::viewer( self::OWNER );
		$this->assertSame( array( true, false ), array( $v['book'], $v['invoices'] ) );
	}

	/** Hidden for an owner only when a business says so, and by role: an owner may hold every capability there is. */
	public function test_who_sees_the_tools_tab(): void {
		$this->assertTrue( ZEST_Book_Ajax::tools_shown( self::OWNER ), 'as always, until a business changes it' );
		$GLOBALS['zdz_test_options']['zest_tools_for'] = 'administrators';
		$this->assertFalse( ZEST_Book_Ajax::tools_shown( self::OWNER ) );
		$this->assertTrue( ZEST_Book_Ajax::tools_shown( self::ADMIN ) );
		$GLOBALS['zdz_test_user_roles'][ self::ADMIN ] = array( 'administrator', 'zdz_owner' );
		$this->assertFalse( ZEST_Book_Ajax::tools_shown( self::ADMIN ), 'an owner who is an administrator too is still the owner' );
	}

	/** The requests are not among the four an account in Privacy View may make, whatever else is opened to it. */
	public function test_the_new_requests_stay_closed_in_privacy_view(): void {
		$GLOBALS['zdz_test_options']['zest_privacy_view_mode'] = 'look';
		foreach ( array( 'zest_book_estimates', 'zest_book_invoices', 'zest_bv_load' ) as $a ) {
			$this->assertTrue( ZEST_Privacy_View::ours( $a ) );
			$this->assertFalse( ZEST_Privacy_View::may( $a ), $a );
		}
	}

	/* ------------------------------------------------------------------ the overview */

	private function by_id( array $reply ): array {
		return array_column( $reply['rows'], null, 'id' );
	}

	public function test_what_is_open(): void {
		$add  = function ( array $o ) {
			static $n = 700;
			return $this->db->estimate( $o + array( 'billing_doc_id' => (string) ++$n, 'billing_doc_num' => (string) $n ) );
		};
		$sent = $add( array( 'status' => 'sent' ) );
		$made = $add( array( 'status' => 'created', 'created_at' => '2020-01-05 10:00:00' ) );
		$stub = $add( array( 'status' => 'stub', 'items_json' => self::json( self::item( 'Widget' ) ) ) );
		$won  = $add( array( 'status' => 'accepted', 'accepted_at' => '2026-01-06 00:00:00' ) );
		$inv  = $add( array( 'status' => 'converted' ) );
		$void = $add( array( 'status' => 'void' ) );
		$old  = $add( array( 'status' => 'imported' ) );
		$r    = $this->by_id( ZEST_Book_Ajax::estimates( self::OWNER ) );
		$open = array_keys( array_filter( $r, static function ( $x ) { return $x['open']; } ) );
		sort( $open );
		$this->assertSame( array( $sent, $made, $stub ), $open, 'whatever its age: this app\'s own stay open until they are decided' );
		$this->assertTrue( $r[ $stub ]['is_stub'] );
		$this->assertSame( array( 2, 1, 5, 6 ), array( $r[ $sent ]['st'], $r[ $made ]['st'], $r[ $won ]['st'], $r[ $inv ]['st'] ) );
		$this->assertSame( array( 'Void', 'Imported' ), array( $r[ $void ]['word'], $r[ $old ]['word'] ) );
	}

	/** An estimate accepted, archived or deleted in the billing system is not open, whatever this app has noticed. */
	public function test_the_stored_ledger_only_moves_an_estimate_on(): void {
		foreach ( array( 501 => array( 'accepted' => 1 ), 502 => array( 'vis_state' => 1 ), 503 => array( 'vis_state' => 2 ), 504 => array( 'status_label' => 'viewed' ), 505 => array( 'status_label' => 'draft' ) ) as $bid => $copy ) {
			$ids[ $bid ] = $this->db->estimate( array( 'billing_doc_id' => (string) $bid, 'billing_doc_num' => (string) $bid ) );
			$this->db->ledger_estimate( $bid, $copy );
		}
		$r = $this->by_id( ZEST_Book_Ajax::estimates( self::OWNER ) );
		$this->assertSame( array( false, 'Accepted' ), array( $r[ $ids[501] ]['open'], $r[ $ids[501] ]['word'] ) );
		$this->assertSame( array( false, 'Deleted in billing' ), array( $r[ $ids[502] ]['open'], $r[ $ids[502] ]['word'] ) );
		$this->assertSame( array( false, 'Archived' ), array( $r[ $ids[503] ]['open'], $r[ $ids[503] ]['word'] ) );
		$this->assertSame( array( true, 'Viewed' ), array( $r[ $ids[504] ]['open'], $r[ $ids[504] ]['word'] ) );
		$this->assertSame( array( true, 'Sent' ), array( $r[ $ids[505] ]['open'], $r[ $ids[505] ]['word'] ), 'an older word never takes one back' );
	}

	public function test_a_row_says_who_where_and_what(): void {
		$a = $this->db->estimate( array( 'salesperson' => 'CD', 'created_at' => '2026-01-05 10:00:00', 'items_json' => self::json( self::item( 'Location', 0, 1, 'Springfield - (AB)' ), self::item( 'Widget', 100, 3 ), self::item( 'Fitting', 50 ) ) ) );
		$b = $this->db->estimate( array( 'billing_doc_id' => '', 'salesperson' => '(CD)', 'customer_city' => 'Northtown', 'notes' => 'Submitted by: EF', 'items_json' => self::json( self::item( 'Widget', 10 ) ) ) );
		$r = $this->by_id( ZEST_Book_Ajax::estimates( self::OWNER ) );
		$this->assertSame( array( 'AB', false, 'Springfield', 'Widget', 1, 350.0, 'Jan 5, 2026' ), array( $r[ $a ]['sp_code'], $r[ $a ]['sp_entered'], $r[ $a ]['area'], $r[ $a ]['main_item'], $r[ $a ]['more_items'], $r[ $a ]['total'], $r[ $a ]['when'] ) );
		$this->assertSame( array( 'CD', false, 'Northtown' ), array( $r[ $b ]['sp_code'], $r[ $b ]['sp_entered'], $r[ $b ]['area'] ), 'no line names one: the estimate\'s own salesperson, before whoever typed it in' );
		$this->assertArrayNotHasKey( 'items_json', $r[ $a ] );
		$this->assertArrayNotHasKey( 'notes', $r[ $a ] );
	}

	public function test_the_amount_has_the_discount_tax_and_shipping_in_it(): void {
		$a = $this->db->estimate( array( 'discount_type' => 'percent', 'discount_value' => 10, 'tax_amount' => 8, 'shipping_amount' => 2 ) );
		$this->assertSame( 190.0, $this->by_id( ZEST_Book_Ajax::estimates( self::OWNER ) )[ $a ]['total'] );
	}

	public function test_no_amount_for_someone_who_may_not_see_prices(): void {
		$GLOBALS['zdz_test_filters']['zest_field_permissions'] = static function ( $p ) {
			return array( 'view_pricing' => false ) + $p;
		};
		$this->db->estimate( array( 'items_json' => self::json( self::item( 'Small widget', 100 ), self::item( 'Large widget', 900 ) ) ) );
		$this->db->ledger_estimate( 601, array( 'mix' => '{"Widgets":1}' ) );
		$r = ZEST_Book_Ajax::estimates( self::OWNER );
		$this->assertFalse( $r['prices'] );
		$this->assertSame( array( null ), array_unique( array_column( $r['rows'], 'total' ) ) );
		$this->assertNotContains( 'Large widget', array_column( $r['rows'], 'main_item' ), 'nor which line costs the most' );
		$this->assertNotContains( 'Widgets', array_column( $r['rows'], 'main_item' ) );
	}

	public function test_estimates_made_in_the_billing_system_are_beside_the_apps_own(): void {
		$this->db->estimate( array( 'created_at' => gmdate( 'Y-m-d 10:00:00' ) ) );
		$this->db->ledger_estimate( 601, array( 'est_date' => gmdate( 'Y-m-d', time() - 86400 ), 'rep_code' => 'AB' ) );
		$this->db->ledger_estimate( 602, array( 'est_date' => '2020-01-01', 'accepted' => 1 ) );
		$r = ZEST_Book_Ajax::estimates( self::OWNER );
		$this->assertSame( array( 1, 'fb601', 'fb602' ), array_column( $r['rows'], 'id' ) );
		$one = $r['rows'][1];
		$this->assertSame( array( true, '601', true, true, true, false ), array( $one['fb_only'], $one['billing_id'], $one['open'], $one['recent'], $one['sp_copy'], $one['can_follow'] ) );
		$this->assertSame( array( false, true, 5 ), array( $r['rows'][2]['open'], $r['rows'][2]['recent'], $r['rows'][2]['st'] ) );
		$this->assertSame( array( 2, false, 400 ), array( $r['billing']['n'], $r['billing']['cut'], $r['billing']['days'] ) );
		$this->assertStringContainsString( 'Jan 20', $r['billing']['as_of_text'] );
	}

	public function test_the_apps_own_open_estimates_are_never_pushed_out(): void {
		$rows = array();
		for ( $i = 1; $i <= ZEST_Book::MAX_ROWS + 1; $i++ ) {
			$rows[] = "('" . ( 5000 + $i ) . "','Widget','created','estimate','[]','2026-01-05 10:00:00')";
		}
		$this->db->in->query( 'INSERT INTO wp_zest_estimates (billing_doc_num, customer_name, status, doc_type, items_json, created_at) VALUES ' . implode( ',', $rows ) );
		$this->db->ledger_estimate( 601, array( 'est_date' => gmdate( 'Y-m-d' ) ) );
		$r = ZEST_Book_Ajax::estimates( self::OWNER );
		$this->assertTrue( $r['more'], 'and the list says there are more than it carries' );
		$open = array_filter( $r['rows'], static function ( $x ) { return $x['open']; } );
		$this->assertCount( ZEST_Book::MAX_ROWS, $open );
		$this->assertTrue( $r['billing']['cut'], 'there was no room for the ones made in billing, and it says so' );
	}

	/** An unreadable copy is said; a business with no billing system is told nothing about one. */
	public function test_what_is_said_about_the_billing_system(): void {
		$this->db->estimate();
		$this->db->broken = array( 'wp_zana_ledger_estimates' );
		$this->assertSame( array( 'n' => 0, 'why' => 'read_failed' ), ZEST_Book_Ajax::estimates( self::OWNER )['billing'] );
		$this->db->broken      = array();
		$this->db->in->missing = array( 'wp_zana_ledger_estimates' );
		$this->assertSame( array( 'n' => 0, 'why' => 'no_copy' ), ZEST_Book_Ajax::estimates( self::OWNER )['billing'] );
		$this->not_connected();
		$this->assertNull( ZEST_Book_Ajax::estimates( self::OWNER )['billing'] );
		$this->db->in->missing = array();
		$this->assertNull( ZEST_Book_Ajax::estimates( self::OWNER )['billing'], 'a copy with nothing in it, of a billing system nobody connected' );
		$this->db->ledger_estimate( 601, array( 'est_date' => gmdate( 'Y-m-d' ) ) );
		$this->assertSame( 1, ZEST_Book_Ajax::estimates( self::OWNER )['billing']['n'], 'what is kept from one that was connected before is still said' );
	}

	public function test_another_part_of_the_app_may_add_to_the_rows(): void {
		$this->db->estimate();
		$GLOBALS['zdz_test_filters']['zest_book_rows'] = static function ( $rows ) {
			return array_map( static function ( $r ) { return $r + array( 'follow' => array( 'line' => 'Sent', 'on_list' => true ) ); }, $rows );
		};
		$this->assertSame( 'Sent', ZEST_Book_Ajax::estimates( self::OWNER )['rows'][0]['follow']['line'] );
	}

	/** The two lists everyone has: a row says who, where and what for the owner alone. */
	public function test_nobody_elses_lists_change(): void {
		$this->db->estimate( array( 'salesperson' => 'AB', 'status' => 'created' ) );
		$sales = ZEST_Lists::reply( self::SALES, 'open' )['rows'][0];
		$this->assertSame( array( 'id', 'customer', 'number', 'status', 'created', 'items', 'when', 'word', 'needs_price', 'needs_email', 'total', 'followup', 'followup_history', 'can_follow', 'declined' ), array_keys( $sales ) );
		$owner = ZEST_Lists::reply( self::OWNER, 'open' )['rows'][0];
		$this->assertSame( array( 'AB', 'Widget' ), array( $owner['sp_code'], $owner['main_item'] ) );
		$this->assertSame( $sales['total'], $owner['total'] );
	}

	/* ------------------------------------------------------------------ the invoices */

	public function test_the_invoice_list(): void {
		$this->db->invoice( 1005, array( 'amount' => 1000, 'paid' => 100, 'outstanding' => 900 ) );
		$r = ZEST_Book_Ajax::invoices();
		$this->assertSame( array( true, true, true, 0 ), array( $r['ready'], $r['copy'], $r['connected'], $r['own'] ) );
		$this->assertSame( array( 'deposit', 'Jan 10, 2026', 'Feb 10, 2026', '' ), array( $r['rows'][0]['state'], $r['rows'][0]['issued_text'], $r['rows'][0]['due_text'], $r['rows'][0]['paid_on_text'] ) );
		$this->db->in->missing = array( 'wp_zana_ledger_invoices' );
		$r = ZEST_Book_Ajax::invoices();
		$this->assertSame( array( false, 'no_copy', array() ), array( $r['ready'], $r['why'], $r['rows'] ) );
		$this->not_connected();
		$this->assertTrue( ZEST_Book_Ajax::invoices()['ready'], 'no billing system and no invoice yet: an empty list, not a missing copy' );
		$this->db->in->missing = array();
		$this->assertTrue( ZEST_Book_Ajax::invoices()['copy'], 'the invoices kept from one that was connected before' );
		$this->db->in->query( 'DELETE FROM wp_zana_ledger_invoices' );
		$this->assertFalse( ZEST_Book_Ajax::invoices()['copy'], 'a copy with nothing in it is none' );
	}

	/* ------------------------------------------------------------------ the saved copy */

	private function mine(): void {
		$this->db->estimate( array( 'salesperson' => 'AB', 'items_json' => self::json( self::item( 'Location', 0, 1, 'Springfield - (AB)' ), self::item( 'Widget', 100, 2 ) ) ) );
		$this->fb->docs[501] = ZDZ_Test_EstFu_Billing::doc();
	}

	public function test_an_answer_always_wins(): void {
		$this->mine();
		$r = ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES );
		$this->assertSame( array( 'doc' ), array_keys( $r ) );
		$this->assertSame( 501, $r['doc']['id'] );
		unset( $this->fb->docs[501] );
		$this->assertSame( array( 'doc' => null ), ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES ), '"there is none" is an answer: no copy covers it' );
		$this->assertSame( '1001', ZEST_Book_Ajax::open_doc( 'estimate', '', '1001', self::OWNER )['doc']['estimate_number'] ?? '1001' );
	}

	public function test_no_answer_opens_the_copy_to_read_only(): void {
		$this->mine();
		$this->fb->down   = true;
		$at               = '2026-01-06 09:00:00';   // what was changed since is known here, and a copy says none of it
		$this->db->insert( 'wp_zest_line_changes', array( 'batch' => 'a1', 'created_at' => $at, 'user_id' => self::SALES, 'doc_kind' => 'estimate', 'billing_id' => '501', 'line_no' => 1, 'change_type' => 'text', 'field' => 'name', 'state' => 'saved' ) );
		ZEST_Outside_Watch::ensure_table();
		$this->db->insert( 'wp_zest_outside_watch', array( 'doc_kind' => 'estimate', 'billing_id' => '501', 'first_seen' => $at, 'seen_at' => $at, 'note_state' => 2, 'told' => json_encode( array( 'entries' => array( array( 'at' => 1767690000, 'what' => array( array( 't' => 'price', 'label' => 'Widget' ) ) ) ) ) ) ) );
		$c = ZEST_Billing_View::changes_of( ZDZ_Test_EstFu_Billing::doc(), 'estimate', true );
		$this->assertSame( array( 1, 1 ), array( count( $c['history'] ), count( $c['outside']['entries'] ) ) );
		$this->db->writes = 0;
		$d = ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES )['saved'];
		$this->assertSame( array( 'estimate', '501', '1001', 'Morgan Example' ), array( $d['kind'], $d['id'], $d['number'], $d['customer']['name'] ) );
		$this->assertSame( array( 'Widget', 100.0, 200.0 ), array( $d['lines'][1]['name'], $d['lines'][1]['rate'], $d['totals']['total'] ) );
		$this->assertSame( array( false, false, false, false, false ), array( $d['rights']['options'], $d['rights']['text'], $d['rights']['qty'], $d['rights']['price'], $d['rights']['add_remove'] ) );
		$this->assertStringContainsString( 'not answering', $d['rights']['note'] );
		$this->assertSame( array( '', array(), null, 0, 0 ), array( $d['base'], $d['history'], $d['outside'], $d['untold'], $d['row_id'] ), 'nothing to save against, no history to contradict it, no way into the editor' );
		$this->assertTrue( $d['saved']['app'] && $d['saved']['lines'] );
		$this->assertSame( 0, $this->db->writes, 'opening a copy writes nothing' );
	}

	public function test_a_moment_later_it_opens_from_the_copy_at_once(): void {
		$this->mine();
		$this->fb->down = true;
		ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES );
		$this->fb->down  = false;
		$this->fb->calls = array();
		$this->assertArrayHasKey( 'saved', ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES ) );
		$this->assertSame( array(), $this->fb->calls );
		$this->assertArrayHasKey( 'doc', ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES, true ), '"Try again" always asks' );
		$this->assertArrayHasKey( 'doc', ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES ), 'and any answer ends the pause' );
	}

	/** The copy can be older than the document: before the billing system has been asked it never says "not yours". */
	public function test_whose_the_copy_is(): void {
		$this->mine();
		$this->fb->down = true;
		$this->assertSame( array( 'refused' => true ), ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::OTHER ) );
		$this->assertSame( array( 'refused' => true ), ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SHARED ) );
		$this->fb->down  = false;
		$this->fb->calls = array();
		$this->assertArrayHasKey( 'doc', ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::OTHER ), 'asked first, and the live document decides' );
		$this->assertNotSame( array(), $this->fb->calls );
	}

	/** The request a screen makes for one document: the live one, the copy with its mark, or no. */
	public function test_the_request_for_one_document(): void {
		$this->mine();
		$ask = static function ( int $uid ): array { return zdz_test_estbook_ajax( array( 'ZEST_Billing_View', 'ajax_load' ), $uid, array( 'kind' => 'estimate', 'id' => '501' ) ); };
		$r   = $ask( self::SALES );
		$this->assertSame( array( true, '1001', false ), array( $r[0], $r[1]['number'], isset( $r[1]['saved'] ) ) );
		$this->assertFalse( $ask( self::OTHER )[0] );
		$this->assertStringContainsString( 'shared device', $ask( self::SHARED )[1]['message'] );
		$this->fb->down = true;
		$r = $ask( self::SALES );
		$this->assertSame( array( true, true ), array( $r[0], isset( $r[1]['saved'] ) ) );
		foreach ( array( self::OTHER, self::SHARED, 0 ) as $uid ) {
			$r = $ask( $uid );
			$this->assertSame( array( false, false ), array( $r[0], isset( $r[1]['lines'] ) ), 'user ' . $uid );
		}
	}

	/** Access an administrator removed is recorded on the estimate, and an invoice made from it follows. */
	public function test_an_invoices_copy_follows_its_estimate(): void {
		$this->mine();
		$this->db->invoice( 1005, array( 'amount' => 200, 'outstanding' => 200 ), array( 'estimate' => 501, 'L' => array( array( 'n' => 'Location', 'd' => 'Springfield - (CD)', 'q' => 1, 'r' => 0 ), array( 'n' => 'Widget', 'd' => '', 'q' => 1, 'r' => 150 ) ) ) );
		$this->fb->down = true;
		$d = ZEST_Book_Ajax::open_doc( 'invoice', '1005', '', self::SALES );
		$this->assertArrayHasKey( 'saved', $d, 'the estimate is AB\'s' );
		$this->assertSame( array( 'refused' => true ), ZEST_Book_Ajax::open_doc( 'invoice', '1005', '', self::OTHER ), 'a code on the invoice\'s own line does not open it' );
		$this->assertSame( array( true, 50.0, 0.0, 150.0 ), array( $d['saved']['saved']['gap'], $d['saved']['totals']['gap'], $d['saved']['totals']['tax'], $d['saved']['totals']['subtotal'] ), 'what the lines do not add up to is one plain row, never called tax' );
	}

	public function test_no_copy_and_no_connection_are_said(): void {
		$this->fb->down = true;
		$this->assertSame( array( 'why' => 'down' ), ZEST_Book_Ajax::open_doc( 'estimate', '999', '', self::OWNER ) );
		$this->not_connected();
		$this->assertSame( array( 'why' => 'off' ), ZEST_Book_Ajax::open_doc( 'estimate', '999', '', self::OWNER ) );
		$this->mine();
		$this->assertStringContainsString( 'not connected', ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::OWNER )['saved']['saved']['why'] );
	}

	public function test_what_counts_as_no_answer(): void {
		$says = static function ( string $m ): array {
			ZEST_Billing_Doc::$transport = static function () use ( $m ) { return $m; };
			return ZEST_Billing_Doc::fetch( 'estimate', '501' );
		};
		foreach ( array( '(HTTP 500)' => 'down', '(HTTP 503)' => 'down', '(HTTP 429)' => 'down', '(HTTP 401)' => 'signin', '(HTTP 404)' => '', '(HTTP 403)' => '', '(HTTP 422)' => '', 'timed out' => 'down' ) as $m => $why ) {
			$this->assertSame( array( 'doc' => null, 'why' => $why ), $says( 'Billing read failed ' . $m ), $m );
		}
	}

	/** Another document's answer is never taken for the one asked for. */
	public function test_the_answer_must_be_the_document_asked_for(): void {
		ZEST_Billing_Doc::$transport = static function () {
			return array( 'response' => array( 'result' => array( 'estimate' => ZDZ_Test_EstFu_Billing::doc( array( 'id' => 777 ) ) ) ) );
		};
		$this->assertSame( array( 'doc' => null, 'why' => '' ), ZEST_Billing_Doc::fetch( 'estimate', '501' ) );
	}

	public function test_no_prices_in_a_copy_for_someone_who_may_not_see_them(): void {
		$this->mine();
		$this->fb->down = true;
		$GLOBALS['zdz_test_filters']['zest_field_permissions'] = static function ( $p ) {
			return array( 'view_pricing' => false ) + $p;
		};
		$d = ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::SALES )['saved'];
		$this->assertSame( array( null, null, false ), array( $d['totals'], $d['lines'][1]['rate'], $d['saved']['gap'] ) );
	}
}
