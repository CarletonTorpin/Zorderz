<?php
/**
 * How a business works its jobs, as settings (ZJOB_Rules, ZJOB_Project_Types' repair words, the visit's words):
 *
 *   - a business that sets nothing has the defaults, and each number stays inside its range;
 *   - days kept in the older option zjob_close_max_days count until the settings are saved;
 *   - the names used in the CRM are the business's, one line of plain text each;
 *   - the settings form and an Identity Pack write the same options, and a revert puts them back;
 *   - a list of repair words replaces the built-in one; without one the built-in one stands;
 *   - Jobs says the business's own word for the work and for who does it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}

if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = '' ) { return 1 === (int) $n ? $one : $many; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s, $breaks = false ) { return trim( strip_tags( (string) $s ) ); }
}

$zjob_rules_apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
require_once $zjob_rules_apps . 'jobs/includes/class-zjob-jobs.php';
require_once $zjob_rules_apps . 'jobs/includes/class-zjob-project-orders.php';
require_once $zjob_rules_apps . 'jobs/includes/class-zjob-my-next.php';
require_once $zjob_rules_apps . 'jobs/includes/class-zjob-project-people.php';
foreach ( array( 'parcels', 'sign-homes', 'ask-finished', 'pack', 'scope', 'job-stage' ) as $zjob_rules_file ) {
	require_once $zjob_rules_apps . 'jobs/includes/class-zjob-' . $zjob_rules_file . '.php';
}
require_once $zjob_rules_apps . 'scheduler/includes/class-zsch-visits.php';

final class JobsRulesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		ZJOB_Project_Types::flush_memo();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = array();
		ZJOB_Project_Types::flush_memo();
	}

	private static function set( string $option, $v ): void {
		$GLOBALS['zdz_test_options'][ $option ] = $v;
	}

	public function test_a_business_that_sets_nothing_has_the_defaults() {
		$this->assertSame( array( 60, 60, 7, 1, 100 ), array( ZJOB_Jobs::close_max_days(), ZJOB_Jobs::close_extend_default_days(), ZJOB_Jobs::close_soon_days(), ZJOB_Jobs::min_finish_photos(), ZJOB_Jobs::gps_accuracy_max_m() ) );
		$this->assertFalse( ZJOB_Rules::manual_form() );
		$this->assertSame( array( 'tag' => 'Internal Job', 'outcome' => '', 'stages' => array() ), ZJOB_Rules::crm() );
	}

	public function test_the_numbers_are_the_business_s_inside_their_ranges() {
		self::set( ZJOB_Rules::OPTION, array( 'close_days' => 14, 'extend_days' => '30', 'soon_days' => 2, 'finish_photos' => 3, 'gps_m' => 25, 'manual_form' => true ) );
		$this->assertSame( array( 14, 30, 2, 3, 25 ), array( ZJOB_Jobs::close_max_days(), ZJOB_Jobs::close_extend_default_days(), ZJOB_Jobs::close_soon_days(), ZJOB_Jobs::min_finish_photos(), ZJOB_Jobs::gps_accuracy_max_m() ) );
		$this->assertTrue( ZJOB_Rules::manual_form() );
		self::set( ZJOB_Rules::OPTION, array( 'finish_photos' => 21, 'gps_m' => '1e3', 'close_days' => -1 ) );
		$this->assertSame( array( 1, 100, 60 ), array( ZJOB_Jobs::min_finish_photos(), ZJOB_Jobs::gps_accuracy_max_m(), ZJOB_Jobs::close_max_days() ), 'what is not a number in range is not taken' );
		self::set( ZJOB_Rules::OPTION, array( 'finish_photos' => '0', 'board_days' => 400 ) );
		$this->assertSame( array( 0, 400, 60 ), array( ZJOB_Jobs::min_finish_photos(), ZJOB_Rules::get( 'board_days' ), ZJOB_Rules::get( 'upcoming_days' ) ), 'a business may finish work without a photo, and says how long sold work waits' );
	}

	public function test_days_kept_in_the_older_option_count_until_the_settings_are_saved() {
		self::set( 'zjob_close_max_days', 90 );
		$this->assertSame( 90, ZJOB_Jobs::close_max_days() );
		ZJOB_Rules::save( array( 'close_days' => '90', 'extend_days' => '60', 'soon_days' => '7', 'finish_photos' => '1', 'gps_m' => '100' ) );
		$this->assertArrayNotHasKey( 'zjob_close_max_days', $GLOBALS['zdz_test_options'] );
		$this->assertSame( 90, ZJOB_Jobs::close_max_days() );
		$this->assertSame( array( 'manual_form' => false, 'close_days' => 90 ), get_option( ZJOB_Rules::OPTION ), 'a default is not stored' );
	}

	public function test_the_names_in_the_crm() {
		$bad = array();
		$this->assertSame( array( 'tag' => '', 'outcome' => 'Not a sale', 'stages' => array( 'service' => 'To schedule' ) ),
			ZJOB_Rules::clean_crm( array( 'tag' => '', 'outcome' => ' Not a sale ', 'stages' => array( 'service' => 'To schedule', 'other' => '', 'x' => "two\nlines" ), 'owner' => 'x' ), $bad ) );
		$this->assertSame( array( 'stages.x', 'owner' ), array_keys( $bad ) );
		self::set( ZJOB_Rules::CRM_OPTION, array( 'tag' => '' ) );
		$this->assertSame( '', ZJOB_Rules::crm()['tag'], 'no tag is a choice too' );
	}

	public function test_the_settings_form_keeps_the_kinds_and_the_repair_words() {
		ZJOB_Rules::save( array( 'kinds' => "fences = Garden fences\r\nUpkeep & repairs\n\n = x", 'repair_kind' => 'upkeep_repairs', 'repair_words' => 'Mend, leak ,, mend' ) );
		$this->assertSame( array( 'fences' => 'Garden fences', 'upkeep_repairs' => 'Upkeep & repairs' ), ZJOB_Project_Types::types() );
		$this->assertSame( 'upkeep_repairs', ZJOB_Project_Types::repair_type() );
		$this->assertSame( array( 'mend', 'leak' ), ZJOB_Project_Types::repair_words() );
		$this->assertSame( "fences = Garden fences\nupkeep_repairs = Upkeep & repairs", ZJOB_Rules::lines_of( ZJOB_Project_Types::types() ), 'what the form shows reads back as the same list' );
	}

	public function test_the_words_that_make_a_line_a_repair() {
		foreach ( array( 'Repair the gate' => true, 'Fixing two panels' => true, 'Torn corner' => true, 'No repair needed' => false, 'New gate' => false, 'Leak under the sink' => false ) as $line => $want ) {
			$this->assertSame( $want, ZJOB_Project_Types::is_repair_text( $line ), $line );
		}
		self::set( ZJOB_Project_Types::WORDS_OPTION, array( 'leak', 'mend' ) );
		foreach ( array( 'Two leaks upstairs' => true, 'MEND the gate' => true, 'Torn corner' => false, 'Bleak House, new sign' => false, 'Amended drawing' => false ) as $line => $want ) {
			$this->assertSame( $want, ZJOB_Project_Types::is_repair_text( $line ), $line );
		}
		self::set( ZJOB_Project_Types::OPTION, array( 'upkeep' => 'Upkeep' ) );
		self::set( ZJOB_Project_Types::REPAIR_OPTION, 'upkeep' );
		$this->assertSame( array( 'upkeep' ), ZJOB_Project_Types::types_for_line( 'Visit', 'Leak under the sink' ) );
		$this->assertSame( array(), ZJOB_Project_Types::types_for_line( 'Visit', 'Never has a leak again' ), 'further on in a description it is sales copy' );
	}

	public function test_an_identity_pack_sets_them_and_a_revert_puts_them_back() {
		$files = array(
			'org'      => array( 'project_types' => array( array( 'slug' => 'fences', 'label' => 'Fences' ), array( 'slug' => 'upkeep', 'label' => 'Upkeep' ), array( 'label' => '' ) ), 'repair_type' => 'upkeep' ),
			'rules'    => array( 'jobs' => array( 'rules' => array( 'close_days' => 21, 'finish_photos' => 21 ), 'repair_words' => array( 'mend' ) ) ),
			'mappings' => array( 'jobs' => array( 'crm' => array( 'tag' => 'Inside work', 'stages' => array( 'service' => 'To schedule' ) ) ) ),
		);
		self::set( ZJOB_Rules::OPTION, array( 'soon_days' => 3 ) );
		$before = $GLOBALS['zdz_test_options'];
		$kept   = ZJOB_Pack::snapshot( $files );
		$this->assertSame( array( 'org.project_types.2', 'rules.jobs.rules.finish_photos' ), array_column( ZJOB_Pack::plan( $files )['refused'], 'path' ) );
		$this->assertNotEmpty( ZJOB_Pack::preview( $files ) );
		ZJOB_Pack::apply( $files );
		$this->assertSame( array( 21, 3, 1 ), array( ZJOB_Jobs::close_max_days(), ZJOB_Jobs::close_soon_days(), ZJOB_Jobs::min_finish_photos() ), 'what the pack leaves out stays' );
		$this->assertSame( array( 'fences' => 'Fences', 'upkeep' => 'Upkeep' ), ZJOB_Project_Types::types() );
		$this->assertSame( array( 'upkeep', array( 'mend' ), 'Inside work' ), array( ZJOB_Project_Types::repair_type(), ZJOB_Project_Types::repair_words(), ZJOB_Rules::crm()['tag'] ) );
		ZJOB_Pack::restore( $kept );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'] );
		$this->assertSame( array( 'org.repair_type' ), array_column( ZJOB_Pack::plan( array( 'org' => array( 'repair_type' => 'nothing' ) ) )['refused'], 'path' ) );
	}

	public function test_a_pack_says_how_purchase_orders_are_written() {
		self::set( ZJOB_Project_Orders::OPT_PO, array( 'approvers' => array( 4 ), 'prefix' => 'OLD' ) );
		$files = array( 'rules' => array( 'jobs' => array( 'purchase_orders' => array( 'prefix' => 'ex1', 'separator' => '', 'stock_word' => 'shelf', 'drop_zeros' => true, 'required' => array( 'Supplier-A' => false ) ) ) ) );
		$kept  = ZJOB_Pack::snapshot( $files );
		ZJOB_Pack::apply( $files );
		$s = ZJOB_Project_Orders::po_settings();
		$this->assertSame( array( 'EX1', '', 'SHELF', 'drop', array( 'supplier-a' => false ) ), array( $s['prefix'], $s['sep'], $s['stock_prefix'], $s['zeros'], $s['required'] ) );
		$this->assertSame( 'EX11001', ZJOB_Project_Orders::po_from( '001001', $s ) );
		$this->assertSame( array( 4 ), get_option( ZJOB_Project_Orders::OPT_PO )['approvers'], 'who approves is not in a pack, and stays' );
		ZJOB_Pack::restore( $kept );
		$this->assertSame( 'OLD', ZJOB_Project_Orders::po_settings()['prefix'] );
		$bad = array();
		$this->assertSame( array(), ZJOB_Project_Orders::clean_po( array( 'prefix' => 'A B', 'separator' => '/', 'stock_word' => '1', 'drop_zeros' => 'yes', 'required' => array( 'supplier-a' => 'no' ), 'format' => 'x' ), $bad ) );
		$this->assertSame( array( 'prefix', 'separator', 'stock_word', 'drop_zeros', 'required', 'format' ), array_keys( $bad ) );
	}

	public function test_a_pack_that_shows_more_people_the_supplier_invoices_says_so_first() {
		self::set( ZJOB_Project_Orders::OPT_PO, array() );
		$this->assertSame( 'desk', ZJOB_Project_Orders::po_settings()['bills'], 'without a word they are the desk\'s' );
		$files = array( 'rules' => array( 'jobs' => array( 'purchase_orders' => array( 'supplier_invoices_shown_to' => 'everyone' ) ) ) );
		$this->assertStringContainsString( 'everyone', implode( ' ', array_column( ZJOB_Pack::preview( $files ), 'to' ) ) );
		ZJOB_Pack::apply( $files );
		$this->assertSame( 'everyone', ZJOB_Project_Orders::po_settings()['bills'] );
	}

	public function test_jobs_says_the_business_s_own_words_for_the_work() {
		$this->assertSame( array( 'Schedule the install', 'Install' ), array( ZJOB_My_Next::labels()['schedule'], ZJOB_My_Next::labels()['install'] ) );
		$this->assertSame( array( 'Installer', 'Second installer' ), array( ZJOB_Project_People::labels()['installer'], ZJOB_Project_People::labels()['installer2'] ) );
		self::set( ZSCH_Visits::OPTION, array( 'kinds' => array( 'install' => array( 'label' => 'Fitting', 'person' => 'Fitter' ), 'visit' => array( 'person' => 'Nobody' ) ) ) );
		$this->assertSame( array( 'Schedule: Fitting', 'Fitting' ), array( ZJOB_My_Next::labels()['schedule'], ZJOB_My_Next::labels()['install'] ) );
		$this->assertSame( array( 'Fitter', 'Fitter (second)' ), array( ZJOB_Project_People::labels()['installer'], ZJOB_Project_People::labels()['installer2'] ) );
		$this->assertArrayNotHasKey( 'visit', ZSCH_Visits::stored()['kinds'], 'only the work has somebody who does it' );
	}

	public function test_the_outcome_a_jobs_lead_is_closed_with(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-nutshell.php';
		$list = array( array( 'id' => 3, 'description' => 'Too dear' ), array( 'id' => 4, 'description' => 'Cancelled' ), array( 'id' => 5, 'name' => 'Internal - done' ), array( 'id' => 6, 'description' => 'Not a sale' ), array( 'id' => 0, 'description' => 'Not a sale' ) );
		$this->assertSame( 6, ZJOB_Nutshell::pick_outcome( $list, ' not a sale' )['id'], 'the one the business names' );
		$this->assertSame( 5, ZJOB_Nutshell::pick_outcome( $list, '' )['id'], 'without a name, the one that says internal work is done' );
		$this->assertSame( 4, ZJOB_Nutshell::pick_outcome( array_slice( $list, 0, 2 ), '' )['id'], 'else a cancelled one' );
		$this->assertSame( 3, ZJOB_Nutshell::pick_outcome( array_slice( $list, 0, 1 ), 'Gone' )['id'], 'else the first' );
		$this->assertSame( array(), ZJOB_Nutshell::pick_outcome( array(), '' ) );
	}

	public function test_a_lead_s_stage_says_whose_move_it_is_only_as_the_business_wrote_it(): void {
		$this->assertSame( array( false, array(), array() ), array( ZJOB_Rules::follows_crm(), ZJOB_Rules::moves(), ZJOB_Rules::sources() ), 'nothing is followed by itself' );
		$bad  = array();
		$text = "Ready to cut = seller = Waiting for the seller\n Cut =  SHOP \nWon = everybody\n = worker\nDone = nobody = Finished";
		$kept = ZJOB_Rules::clean_moves( ZJOB_Rules::moves_from_lines( $text ), $bad );
		$this->assertSame( array( array( 'Ready to cut', 'seller', 'Waiting for the seller' ), array( 'Cut', 'shop', '' ), array( 'Done', 'nobody', 'Finished' ) ), array_map( 'array_values', $kept ) );
		$this->assertCount( 1, $bad, 'somebody it does not know has no move' );
		$this->assertSame( "Ready to cut = seller = Waiting for the seller\nCut = shop\nDone = nobody = Finished", ZJOB_Rules::lines_of_moves( $kept ) );
		self::set( ZJOB_Rules::CRM_OPTION, array( 'follow' => true, 'moves' => $kept, 'sources' => array( 'Fair', '', 'Fair', 'Neighbor', "two\nlines" ) ) );
		$this->assertSame( array( 'ready to cut', 'cut', 'done' ), array_keys( ZJOB_Rules::moves() ) );
		$this->assertSame( array( 'Fair', 'Neighbor' ), ZJOB_Rules::sources() );

		$job = array( 'status' => 'open', 'created_by' => 5, 'assigned_user_id' => 7, 'crm_stage' => 'ready  To Cut' );
		$this->assertSame( array( true, false ), array( ZJOB_Job_Stage::is_move_of( $job, 5 ), ZJOB_Job_Stage::is_move_of( $job, 7 ) ) );
		$this->assertSame( array( 'stage' => 'ready  To Cut', 'says' => 'Waiting for the seller' ), ZJOB_Job_Stage::said( $job ) );
		$this->assertTrue( ZJOB_Job_Stage::is_move_of( array( 'crm_stage' => 'Cut' ) + $job, 7 ), 'a job handed to a person is theirs in the shop\'s stage' );
		$this->assertFalse( ZJOB_Job_Stage::is_move_of( array( 'crm_stage' => 'Done' ) + $job, 5 ) );
		$this->assertNull( ZJOB_Job_Stage::is_move_of( array( 'crm_stage' => 'Something new' ) + $job, 7 ), 'a stage nobody wrote down decides nothing' );
		$this->assertSame( array( 'present', 'future', 'past' ), array( ZJOB_Jobs::bucket_for( $job, 5 ), ZJOB_Jobs::bucket_for( $job, 7 ), ZJOB_Jobs::bucket_for( array( 'worker_done_at' => '2026-11-03 18:00:00' ) + $job, 7 ) ) );
		self::set( ZJOB_Rules::CRM_OPTION, array( 'moves' => $kept ) );
		$this->assertSame( array( null, null ), array( ZJOB_Job_Stage::is_move_of( $job, 5 ), ZJOB_Job_Stage::said( $job ) ), 'not followed: not said' );
	}

	public function test_the_shop_prepares_the_kinds_the_business_named_or_all_of_them(): void {
		$jobs = array( array( 'id' => 1, 'component' => 'service' ), array( 'id' => 2, 'component' => 'Shelves' ) );
		$this->assertSame( array( 2 ), array_column( ZJOB_Job_Stage::prepared( $jobs, array( 'shelves' ) ), 'id' ) );
		$this->assertSame( array( 1, 2 ), array_column( ZJOB_Job_Stage::prepared( $jobs, array( 'doors' ) ), 'id' ) );
		$this->assertTrue( ZJOB_Job_Stage::is_ready( array( 'ready_at' => '2026-11-03 18:00:00', 'status' => 'open' ) ) );
		$this->assertFalse( ZJOB_Job_Stage::is_ready( array( 'ready_at' => '2026-11-03 18:00:00', 'status' => 'done' ) ) );
	}

	public function test_amounts_and_tests_start_as_they_were(): void {
		$this->assertSame( array( false, false ), array( ZJOB_Rules::job_amounts(), ZJOB_Rules::hide_tests() ) );
		$bad = array();
		$this->assertSame( array( 'job_amounts' => true, 'hide_tests' => false ), ZJOB_Rules::clean( array( 'job_amounts' => 1, 'hide_tests' => '0', 'manual_form' => 'yes' ), $bad ) );
		$this->assertSame( array( 'manual_form' ), array_keys( $bad ) );
	}
}
