<?php
/**
 * Surveys: the settings of a batch, the lead, the tasks and the rating page (ZSV_Options): what the page takes, what an
 * Identity Pack takes, and that the two agree.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/surveys-test-doubles.php';
zsv220_load( array( 'db', 'settings', 'budget', 'note-reader', 'send-once', 'survey-manager', 'options', 'pack' ) );
if ( ! class_exists( 'ZDZ_Identity_Pack' ) ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
}

final class SurveysOptionsTest extends TestCase {

	protected function setUp(): void { $GLOBALS['zdz_test_options'] = array(); }
	protected function tearDown(): void { unset( $GLOBALS['zdz_test_options'] ); }

	private static function writes( array $plan ): array { return array_column( $plan['writes'], 'value', 'option' ); }

	public function test_what_a_form_gives_is_stored_clean(): void {
		$cases = array(
			array( 'zsv_spread', null, '0' ), array( 'zsv_spread', '1', '1' ), array( 'zsv_rating_stars', null, '0' ),
			array( 'zsv_large_job', '750', 750 ), array( 'zsv_large_job', '99.5', 99.5 ), array( 'zsv_large_job', '-1', null ), array( 'zsv_large_job', 'much', null ),
			array( 'zsv_company_screen', 'ai', 'ai' ), array( 'zsv_company_screen', 'maybe', null ),
			array( 'zsv_prefer_word', "  North \t town ", 'North town' ), array( 'zsv_prefer_word', '<b>x</b>', null ), array( 'zsv_prefer_word', str_repeat( 'x', 101 ), null ),
			array( 'zsv_company_words', "LLC\r\n\r\n llc \nproperty  management", array( 'llc', 'property management' ) ), array( 'zsv_company_words', "fine\n<i>", null ),
			array( 'zsv_pipelines', "Repair: After the job\nRest\n", array( 'Repair' => 'After the job', '' => 'Rest' ) ),
			array( 'zsv_rating_fields', "stars: rating\nname:", array( 'stars' => 'rating' ) ), array( 'zsv_rating_fields', 'phone: tel', null ), array( 'zsv_rating_fields', 'name: your name', null ),
			array( 'zsv_task_fallback_user_id', '7', 7 ), array( 'zsv_nothing', 'x', null ),
		);
		foreach ( $cases as list( $option, $in, $out ) ) {
			$this->assertSame( $out, ZSV_Options::clean( $option, $in ), $option . ' ' . json_encode( $in ) );
		}
	}

	public function test_a_kind_of_work_is_known_by_its_name_or_by_words_of_its_own(): void {
		$m    = ( new ReflectionClass( 'ZSV_Survey_Manager' ) )->newInstanceWithoutConstructor();
		$kind = static function ( string $work ) use ( $m ): string { return $m->classify_work_category( $work ); };
		$this->assertSame( array( 'Repair', 'Service', 'Other', 'Other' ), array( $kind( 'Lamp REPAIR' ), $kind( 'Annual service' ), $kind( 'Two shelves' ), $kind( '' ) ), 'with nothing set' );
		$GLOBALS['zdz_test_options']['zsv_work_categories'] = array( 'Lamp repair: lamp + repair, new cord', 'Lamp', 'Everything else' );
		$this->assertSame( array( 'Lamp repair', 'Lamp', 'Everything else' ), ZSV_Settings::work_categories() );
		$this->assertSame( array( 'Lamp repair', 'Lamp repair', 'Lamp', 'Everything else' ), array( $kind( 'Repair of a lamp' ), $kind( 'New cord' ), $kind( 'Lamp' ), $kind( 'Repair of a shelf' ) ) );
	}

	public function test_a_value_that_cannot_be_used_leaves_the_one_that_is_there(): void {
		$GLOBALS['zdz_test_options'] = array( 'zsv_prefer_word' => 'Northtown', 'zsv_sync_window_days' => 30 );
		$this->assertSame( 'Northtown', ZSV_Options::saver( 'zsv_prefer_word' )( '<b>' ) );
		$this->assertSame( 'Springfield', ZSV_Options::saver( 'zsv_prefer_word' )( 'Springfield' ) );
		$this->assertSame( 60, ZSV_Options::saver( 'zsv_sync_window_days' )( ' ' ), 'an emptied box is the default, not "all of them"' );
		$this->assertSame( 0, ZSV_Options::saver( 'zsv_sync_window_days' )( '0' ) );
	}

	public function test_a_pack_sets_them_and_is_checked_the_same_way(): void {
		$plan = ZSV_Options::plan( array(
			'surveys.choice'          => array( 'spread' => false, 'large_job' => 500, 'companies' => 'rules', 'company_words' => 'llc, gmbh', 'about' => 'repairs in private homes', 'colour' => 'red' ),
			'surveys.work_categories' => array( 'Repair', 'Other' ),
			'surveys.lead'            => array( 'title' => '{kind} for {customer}', 'pipelines' => array( 'Repair' => 'After the job' ), 'tag' => array( 'x' ) ),
			'surveys.tasks'           => array( 'from_call_notes' => 'yes' ),
			'surveys.sync_days'       => 90,
			'surveys.rating_page'     => array( 'stars' => true, 'fields' => array( 'stars' => 'rating' ), 'stars_as' => 'symbols' ),
		) );
		$this->assertSame(
			array(
				'zsv_work_categories' => array( 'Repair', 'Other' ), 'zsv_spread' => '0', 'zsv_large_job' => 500, 'zsv_company_screen' => 'rules', 'zsv_company_words' => array( 'llc', 'gmbh' ),
				'zsv_company_about'   => 'repairs in private homes', 'zsv_lead_title' => '{kind} for {customer}', 'zsv_pipelines' => array( 'Repair' => 'After the job' ), 'zsv_sync_window_days' => 90,
				'zsv_rating_stars'    => '1', 'zsv_rating_fields' => array( 'stars' => 'rating' ), 'zsv_rating_stars_as' => 'symbols',
			),
			array_replace( array_flip( array( 'zsv_work_categories', 'zsv_spread', 'zsv_large_job', 'zsv_company_screen', 'zsv_company_words', 'zsv_company_about', 'zsv_lead_title', 'zsv_pipelines', 'zsv_sync_window_days', 'zsv_rating_stars', 'zsv_rating_fields', 'zsv_rating_stars_as' ) ), self::writes( $plan ) )
		);
		$this->assertEqualsCanonicalizing( array( 'surveys.choice.colour', 'surveys.lead.tag', 'surveys.tasks.from_call_notes' ), array_column( $plan['refused'], 'path' ) );
	}

	public function test_what_holds_already_is_not_written_again_and_can_be_taken_back(): void {
		$GLOBALS['zdz_test_options'] = array( 'zsv_large_job' => '500', 'zsv_spread' => '1' );
		$this->assertSame( array(), ZSV_Options::plan( array( 'surveys.choice' => array( 'large_job' => 500, 'spread' => true ) ) )['writes'] );
		$c     = ZSV_Pack::register( array() )['surveys-settings'];
		$files = array( 'rules' => array( 'surveys' => array( 'choice' => array( 'large_job' => 900, 'first' => 'Northtown' ) ) ) );
		$kept  = $c['snapshot']( $files );
		$c['apply']( $files );
		$this->assertSame( array( 900, 'Northtown' ), array( $GLOBALS['zdz_test_options']['zsv_large_job'], $GLOBALS['zdz_test_options']['zsv_prefer_word'] ) );
		$c['restore']( $kept );
		$this->assertSame( array( 'zsv_large_job' => '500', 'zsv_spread' => '1' ), $GLOBALS['zdz_test_options'] );
	}

	public function test_no_place_of_a_pack_is_read_by_two(): void {
		$seen = array();
		foreach ( ZSV_Pack::register( array() ) as $id => $c ) {
			foreach ( $c['paths'] as $file => $paths ) {
				foreach ( $paths as $p ) {
					$this->assertArrayNotHasKey( "$file $p", $seen, "$id reads what another reads" );
					$seen[ "$file $p" ] = 1;
				}
			}
		}
		$this->assertArrayHasKey( 'rules surveys.choice', $seen );
	}
}
