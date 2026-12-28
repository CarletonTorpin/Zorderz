<?php
/**
 * Scheduler — what a business calls its visits, how long they take and which times are offered.
 *
 *   - With nothing stored: Install and Estimate visit, two hours, every half hour from two hours before the usual
 *     hours to two hours after them, the business's working days, 400 days ahead.
 *   - Every setting is checked on its own: a wrong one is refused with its reason and the rest still apply.
 *   - The business's usual hours come from the platform when somebody set them there, else 8 to 5 on weekdays.
 *   - Installers are who Team Roles says can install, once anything is marked there; until then, the site role.
 *   - An Identity Pack writes the same settings, previews first and puts back what it replaced.
 *   - Days and times are written the business's way, never with a long dash.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';

final class SchedulerVisitSettingsTest extends ZSchBk_Case {

	private function set( array $visits ): void {
		$GLOBALS['zdz_test_options'][ ZSCH_Visits::OPTION ] = $visits;
		ZSCH_Visits::flush();
	}

	private function profile( array $locale ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => $locale );
		ZDZ_Business_Profile::flush();
	}

	/* ── the defaults ──────────────────────────────────────────────────────── */

	public function test_a_business_that_set_nothing_gets_the_defaults(): void {
		$this->assertSame( array(), ZSCH_Visits::stored() );
		$this->assertSame( array( 'Install', 'Estimate visit' ), array( ZSCH_Visits::label( 'install' ), ZSCH_Visits::label( 'visit' ) ) );
		$this->assertSame( array( 'Book install', 'Book a visit' ), array( ZSCH_Visits::book_label( 'install' ), ZSCH_Visits::book_label( 'visit' ) ) );
		$this->assertSame( '', ZSCH_Visits::label( 'meeting' ) );
		$this->assertSame( array( 'first' => 360, 'last' => 1140, 'step' => 30, 'usual' => 480 ), ZSCH_Visits::times() );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), ZSCH_Visits::days() );
		$this->assertSame( 400, ZSCH_Visits::ahead_days() );
		$this->assertSame( 120, ZSCH_Visits::minutes( 'visit' ) );
	}

	public function test_how_long_a_visit_takes(): void {
		$this->assertSame( 180, ZSCH_Visits::minutes( 'install', 180 ), 'what the Project asked for' );
		$this->assertSame( 95, ZSCH_Visits::install_minutes( 95 ), 'nothing set: what Projects had is left alone' );
		$this->set( array( 'kinds' => array( 'install' => array( 'minutes' => 240 ), 'visit' => array( 'minutes' => 45 ) ) ) );
		$this->assertSame( 240, ZSCH_Visits::install_minutes( 95 ), 'the business\'s own reaches the Project\'s answer' );
		$this->assertSame( 180, ZSCH_Visits::minutes( 'install', 180 ), 'where another app may refine it' );
		$this->assertSame( 240, ZSCH_Visits::minutes( 'install' ) );
		$this->assertSame( 45, ZSCH_Visits::minutes( 'visit', 180 ), 'a visit before the sale is the business\'s own length' );
	}

	/* ── the usual hours ───────────────────────────────────────────────────── */

	public function test_the_times_follow_the_businesss_usual_hours(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_For_You::OPT_HOURS ] = array( 'days' => array( 2, 3, 4, 5, 6 ), 'start' => '10:00', 'end' => '18:00' );
		$this->assertSame( array( 'first' => 480, 'last' => 1200, 'step' => 30, 'usual' => 600 ), ZSCH_Visits::times() );
		$this->assertSame( array( 2, 3, 4, 5, 6 ), ZSCH_Visits::days() );
		$this->assertSame( array( 'days' => array( 2, 3, 4, 5, 6 ), 'start' => '10:00', 'end' => '18:00' ), Zsch_Suggest::business_hours() );
	}

	public function test_the_times_stay_inside_the_day_and_on_the_step(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_For_You::OPT_HOURS ] = array( 'days' => array( 1 ), 'start' => '01:15', 'end' => '23:30' );
		$t = ZSCH_Visits::times();
		$this->assertSame( array( 0, 1410 ), array( $t['first'], $t['last'] ) );
		$this->assertSame( 60, $t['usual'], 'the usual start, on the half hour before it' );

		$this->set( array( 'times' => array( 'first' => '07:10', 'last' => '16:50', 'step_minutes' => 60 ) ) );
		$this->assertSame( array( 'first' => 420, 'last' => 1020, 'step' => 60, 'usual' => 420 ), ZSCH_Visits::times(), 'widened to whole hours' );
	}

	public function test_the_hours_a_person_can_paint_take_in_the_usual_hours(): void {
		$hours = static function ( string $start, string $end ): array {
			$GLOBALS['zdz_test_options'][ ZDZ_For_You::OPT_HOURS ] = array( 'days' => array( 1 ), 'start' => $start, 'end' => $end );
			ZSCH_Visits::flush();
			return array_values( ZSCH_Visits::paint_hours() );
		};
		$this->assertSame( array( 8, 20 ), $hours( '09:00', '17:00' ) );
		$this->assertSame( array( 6, 20 ), $hours( '06:30', '15:00' ) );
		$this->assertSame( array( 8, 23 ), $hours( '12:00', '22:15' ) );
		$this->assertSame( array( 0, 24 ), $hours( '18:00', '02:00' ), 'past midnight: the whole day' );
	}

	public function test_a_typed_day_is_read_the_way_the_business_writes_one(): void {
		$read = new ReflectionMethod( 'ZSCH_REST', 'parse_phrase' );
		$read->setAccessible( true );
		$year = gmdate( 'Y' );
		$day  = static function ( string $said ) use ( $read ): string { return substr( (string) ( $read->invoke( null, $said, 'UTC' )[0]['start_local'] ?? '' ), 5 ); };
		$this->assertSame( '12-20', $day( 'busy 12/20/' . $year ) );
		$this->assertSame( '12-20', $day( 'busy 12/20' ) );
		$this->profile( array( 'date_format' => 'j/n/Y' ) );
		$this->assertSame( '12-20', $day( 'busy 20/12' ) );
		$this->assertSame( '12-20', $day( 'busy 20.12' ) );
		$this->assertSame( '12-20', $day( 'busy ' . $year . '-12-20' ) );
	}

	/* ── each setting on its own ───────────────────────────────────────────── */

	public function test_a_wrong_setting_is_refused_with_its_reason_and_the_rest_apply(): void {
		$why   = array();
		$clean = ZSCH_Visits::clean( array(
			'kinds'           => array(
				'install' => array( 'label' => 'Fitting', 'book' => 'Book · a fitting', 'minutes' => 5 ),
				'visit'   => array( 'label' => str_repeat( 'x', 41 ), 'minutes' => '60' ),
				'party'   => array( 'label' => 'Party' ),
			),
			'times'           => array( 'first' => '16:00', 'last' => '08:00', 'step_minutes' => 20 ),
			'days'            => 'Mon, tue, Funday',
			'ahead_days'      => 3,
			'installer_roles' => 'tech, wizard',
		), $why );
		$this->assertSame( array( 'kinds' => array( 'install' => array( 'label' => 'Fitting' ), 'visit' => array( 'minutes' => 60 ) ) ), $clean );
		$this->assertSame( array( 'kinds.install.book', 'kinds.install.minutes', 'kinds.visit.label', 'kinds.party', 'times.step_minutes', 'times', 'days', 'ahead_days', 'installer_roles' ), array_keys( $why ) );

		$good = array( 'times' => array( 'step_minutes' => 15, 'first' => '09:00', 'last' => '15:00' ), 'days' => array( 1, 3, 6 ), 'ahead_days' => 60, 'installer_roles' => array( 'zdz_tech', 'zdz_mfg' ) );
		$this->assertSame( $good, ZSCH_Visits::clean( array( 'times' => array( 'first' => '9:00', 'last' => '15:00', 'step_minutes' => '15' ), 'days' => 'wednesday, mon, 6', 'ahead_days' => '60', 'installer_roles' => 'tech, zdz_mfg' ), $why ) );
		$this->assertSame( array(), $why );
	}

	public function test_a_stored_part_that_is_not_valid_is_not_there(): void {
		$this->set( array( 'kinds' => 'x', 'days' => array( 9 ), 'ahead_days' => array(), 'times' => 5 ) );
		$this->assertSame( array(), ZSCH_Visits::stored() );
		$this->assertSame( 'Install', ZSCH_Visits::label( 'install' ) );
	}

	public function test_the_businesss_words_are_on_the_calendar_and_the_sheet(): void {
		$this->set( array( 'kinds' => array( 'install' => array( 'label' => 'Fitting', 'book' => 'Book a fitting' ) ) ) );
		$id = $this->book( self::SAM )['appointment']['id'];
		$this->assertSame( 'Fitting · 12 Sample Street, Springfield', $this->raw( $id )['title'] );
		$this->assertSame( 'install', $this->raw( $id )['visit_kind'], 'the kind is stored by its key, whatever it is called' );
		$this->assertSame( array( 'label' => 'Fitting', 'book' => 'Book a fitting' ), ZSCH_Visits::page_data()['kinds']['install'] );
	}

	/* ── who installs ──────────────────────────────────────────────────────── */

	public function test_installers_come_from_team_roles_once_it_is_used(): void {
		$this->assertTrue( ZSCH_Visits::installs( self::SAM ), 'a field tech' );
		$this->assertFalse( ZSCH_Visits::installs( self::JORDAN ) );

		$GLOBALS['zdz_test_filters']['zdz_team_roles_in_use'] = static function () { return true; };
		$GLOBALS['zdz_test_filters']['zdz_abilities']         = static function () {
			return array(
				array( 'key' => 'sample.panel', 'roles' => array( array( 'role' => 'make', 'key' => 'sample.panel.make' ), array( 'role' => 'install', 'key' => 'sample.panel.install' ) ) ),
				array( 'key' => 'task.driving', 'job_role' => '' ),
			);
		};
		$asked = array();
		$GLOBALS['zdz_test_filters']['zdz_people_who_can'] = static function ( $v, $key ) use ( &$asked ) {
			$asked[] = $key;
			return array( array( 'user_id' => ZSchBk_Case::JORDAN ) );
		};
		ZSCH_Visits::flush();
		$this->assertTrue( ZSCH_Visits::installs( self::JORDAN ), 'marked as able to install' );
		$this->assertFalse( ZSCH_Visits::installs( self::SAM ), 'once anything is marked, the marks decide' );
		$this->assertSame( array( 'sample.panel.install' ), $asked, 'the Install column, asked once' );

		$GLOBALS['zdz_test_filters']['zdz_abilities'] = static function () {
			return array(
				array( 'key' => 'sample.panel', 'roles' => array( array( 'role' => 'install', 'key' => 'sample.panel.install' ) ) ),
				array( 'key' => 'task.field', 'job_role' => 'installer' ),
			);
		};
		$asked = array();
		ZSCH_Visits::flush();
		ZSCH_Visits::installs( self::SAM );
		$this->assertSame( array( 'task.field' ), $asked, 'a task that stands for the installer\'s step is asked first' );
	}

	public function test_nothing_marked_yet_means_the_site_role_decides(): void {
		$GLOBALS['zdz_test_filters']['zdz_team_roles_in_use'] = static function () { return true; };
		$GLOBALS['zdz_test_filters']['zdz_abilities']         = static function () { return array( array( 'key' => 'sample.panel', 'roles' => array() ) ); };
		ZSCH_Visits::flush();
		$this->assertTrue( ZSCH_Visits::installs( self::SAM ) );
		$this->set( array( 'installer_roles' => array( 'zdz_sales' ) ) );
		$this->assertTrue( ZSCH_Visits::installs( self::JORDAN ), 'or the roles the business named' );
		$this->assertFalse( ZSCH_Visits::installs( self::SAM ) );
	}

	/* ── words for days and times ──────────────────────────────────────────── */

	/** @dataProvider ranges */
	public function test_a_range_reads_the_way_people_say_it( string $start, string $end, string $twelve, string $twentyfour ): void {
		$this->assertSame( $twelve, ZSCH_Visits::range_label( $start, $end ) );
		$this->profile( array( 'time_format' => 'H:i' ) );
		$this->assertSame( $twentyfour, ZSCH_Visits::range_label( $start, $end ) );
	}
	public static function ranges(): array {
		return array(
			array( '14:00', '16:00', '2 to 4 PM', '14:00 to 16:00' ),
			array( '09:30', '11:00', '9:30 to 11 AM', '09:30 to 11:00' ),
			array( '11:00', '13:00', '11 AM to 1 PM', '11:00 to 13:00' ),
			array( '12:00', '12:30', '12 to 12:30 PM', '12:00 to 12:30' ),
			array( '00:00', '00:30', '12 to 12:30 AM', '00:00 to 00:30' ),
			array( '22:00', '24:00', '10 PM to midnight', '22:00 to midnight' ),
			array( '00:00', '24:00', 'all day', 'all day' ),
			array( '', '', 'all day', 'all day' ),
		);
	}

	public function test_a_day_is_written_the_businesss_way(): void {
		$this->assertSame( 'Fri Nov 27', ZSCH_Visits::day_label( '2026-11-27' ) );
		$this->assertSame( '', ZSCH_Visits::day_label( 'soon' ) );
		$this->profile( array( 'date_format' => 'd/m/Y' ) );
		$this->assertSame( 'Fri 27 Nov', ZSCH_Visits::day_label( '2026-11-27' ) );
	}

	/* ── the Identity Pack ─────────────────────────────────────────────────── */

	public function test_a_pack_writes_the_same_settings_and_puts_back_what_it_replaced(): void {
		$c     = ZSCH_Visits::pack_consumer( array( 'other' => 1 ) );
		$this->assertSame( array( 'other', 'scheduler-visits' ), array_keys( $c ) );
		$c     = $c['scheduler-visits'];
		$files = array( 'flows' => array( 'visits' => array(
			'kinds'  => array( 'install' => array( 'label' => 'Fitting' ) ),
			'times'  => array( 'first' => '07:00', 'last' => '18:00' ),
			'colour' => 'blue',
			'days'   => 'Someday',
		) ) );
		$before = $GLOBALS['zdz_test_options'];
		$rows   = $c['preview']( $files );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'], 'a preview writes nothing' );
		$this->assertNotEmpty( $rows );

		$kept = $c['snapshot']( $files );
		$said = implode( "\n", $c['apply']( $files ) );
		$this->assertSame( array( 'kinds' => array( 'install' => array( 'label' => 'Fitting' ) ), 'times' => array( 'first' => '07:00', 'last' => '18:00' ) ), get_option( ZSCH_Visits::OPTION ) );
		$this->assertStringContainsString( 'visits.colour', $said, 'a setting that is not one is named' );
		$this->assertStringContainsString( 'visits.days', $said, 'and so is one that is wrong' );
		$this->assertSame( 'Fitting', ZSCH_Visits::label( 'install' ) );

		$c['restore']( $kept );
		$this->assertArrayNotHasKey( ZSCH_Visits::OPTION, $GLOBALS['zdz_test_options'], 'it was not there before, so it is gone' );
		$this->assertSame( array(), $c['apply']( array( 'flows' => array( 'other' => 1 ) ) ), 'a pack that says nothing of visits writes nothing' );
	}

	public function test_a_refused_box_is_named_as_the_page_names_it(): void {
		$name = new ReflectionMethod( 'ZSCH_Visits', 'box_name' );
		$name->setAccessible( true );
		ZSCH_Visits::clean( array( 'kinds' => array( 'install' => array( 'minutes' => '5' ), 'visit' => array( 'label' => 'a · b' ) ), 'times' => array( 'first' => 'early' ), 'days' => 'Someday', 'ahead_days' => '2' ), $why );
		$this->assertSame(
			array( 'The visit that does the work, Minutes', 'The visit before the sale, On the calendar', 'Times offered', 'Days offered', 'How far ahead' ),
			array_map( static function ( $path ) use ( $name ) { return $name->invoke( null, $path ); }, array_keys( $why ) )
		);
	}

	public function test_a_mistyped_time_zone_is_not_one(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/scheduler/includes/class-zsch-admin.php';
		$this->assertSame( array( '', 'Europe/Berlin', null ), array_map( array( 'ZSCH_Admin', 'zone_typed' ), array( ' ', 'europe/berlin', 'Berlin' ) ) );
	}
}
