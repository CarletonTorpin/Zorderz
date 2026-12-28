<?php
/**
 * Doorhangers' settings: when schools and places of worship are busy, and everything an Identity Pack can set.
 *
 *   - A rule is one line of plain text, the same on the settings page and in a pack; what cannot be read is named and
 *     left out, never guessed.
 *   - What the business did not state is not stored, so the planner's own starting point stays in force.
 *   - A pack's value outside its range is refused, never moved into it, and a map service that does not read as a whole
 *     changes nothing.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/doorhangers-doubles.php';

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}

final class DoorhangersSettingsTest extends ZDhW_Case {

	/* ── One rule at a time ────────────────────────────────────────────────────── */

	public function test_times_days_and_windows(): void {
		$this->assertSame( array( 450, 0, 1440, 90 ), array( ZDH_Walk_Rules::minutes( '07:30' ), ZDH_Walk_Rules::minutes( '0:00' ), ZDH_Walk_Rules::minutes( '24:00' ), ZDH_Walk_Rules::minutes( 90 ) ) );
		foreach ( array( '7:60', '24:01', '7.30', '7am', -1, 1441, null, '' ) as $bad ) {
			$this->assertNull( ZDH_Walk_Rules::minutes( $bad ), json_encode( $bad ) );
		}
		$this->assertSame( array( 450, 540 ), ZDH_Walk_Rules::window( '07:30 - 09:00' ) );
		$this->assertSame( array( 450, 540 ), ZDH_Walk_Rules::window( '07:30 to 09:00' ) );
		$this->assertNull( ZDH_Walk_Rules::window( '09:00-07:30' ), 'the second time is the later one' );
		$this->assertNull( ZDH_Walk_Rules::window( '09:00' ) );
		$this->assertSame( array( 1, 0, 6 ), array( ZDH_Walk_Rules::weekday( 'Monday' ), ZDH_Walk_Rules::weekday( 'sun' ), ZDH_Walk_Rules::weekday( '6' ) ) );
		$this->assertSame( array( null, null, null ), array( ZDH_Walk_Rules::weekday( 'Mo' ), ZDH_Walk_Rules::weekday( 7 ), ZDH_Walk_Rules::weekday( 'someday' ) ) );
	}

	public function test_a_day_off_reads_in_every_way_it_may_be_written(): void {
		$ok = array(
			'07-01 to 08-20'           => array( 'from' => '07-01', 'to' => '08-20' ),
			'12-20 to 01-04'           => array( 'from' => '12-20', 'to' => '01-04' ),
			'2026-03-30 to 2026-04-03' => array( 'from' => '2026-03-30', 'to' => '2026-04-03' ),
			'05-08'                    => array( 'date' => '05-08' ),
			'05-08 observed'           => array( 'date' => '05-08', 'observed' => 1 ),
			'2026-10-13'               => array( 'date' => '2026-10-13' ),
			'02-29'                    => array( 'date' => '02-29' ),
			'3rd  Mon 01'              => array( 'month' => 1, 'nth' => 3, 'weekday' => 1 ),
			'last Mon 05'              => array( 'month' => 5, 'nth' => -1, 'weekday' => 1 ),
			'4th Thu 11 -1 +1'         => array( 'month' => 11, 'nth' => 4, 'weekday' => 4, 'before' => 1, 'after' => 1 ),
		);
		foreach ( $ok as $text => $rule ) {
			$this->assertSame( $rule, ZDH_Walk_Rules::day_off( $text ), $text );
			$this->assertSame( $rule, ZDH_Walk_Rules::day_off( $rule ), 'and as named values: ' . $text );
		}
		foreach ( array( '02-30', '13-01', '2026-02-29', '07-01 to 2026-08-20', '2026-08-20 to 2026-07-01', '6th Mon 01', '3rd Mon 13', 'Christmas', '7/1', '', null, 5 ) as $bad ) {
			$this->assertNull( ZDH_Walk_Rules::day_off( $bad ), json_encode( $bad ) );
		}
	}

	/* ── The settings page ─────────────────────────────────────────────────────── */

	public function test_the_pages_boxes_read_and_write_the_same_lines(): void {
		$boxes = array(
			'weekdays_text' => 'Mon, Tue; Wed  Thu Fri',
			'closed_text'   => "07-01 to 08-20\r\n05-08 observed\n\n3rd Mon 01\n4th Thu 11 -1 +1",
			'hours_text'    => "elementary 07:30-08:45, 14:00-15:30\nhigh none",
			'worship_text'  => "Sun 08:00-13:00\nSat 09:00-12:00",
		);
		$rules = ZDH_Walk_Rules::sanitize_input( $boxes );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), $rules['weekdays'] );
		$this->assertCount( 4, $rules['closed'] );
		$this->assertSame( array( 'E' => array( array( 450, 525 ), array( 840, 930 ) ), 'H' => array() ), $rules['hours'], 'a level not named keeps the starting hours; "none" is never busy' );
		$this->assertSame( array( 'weekday' => 0, 'from' => 480, 'to' => 780 ), $rules['worship'][0] );
		$again = ZDH_Walk_Rules::sanitize_input( array( 'weekdays_text' => ZDH_Walk_Rules::text( 'weekdays', $rules ), 'closed_text' => ZDH_Walk_Rules::text( 'closed', $rules ), 'hours_text' => ZDH_Walk_Rules::text( 'hours', $rules ), 'worship_text' => ZDH_Walk_Rules::text( 'worship', $rules ) ) );
		$this->assertSame( $rules, $again, 'saving the page unchanged changes nothing' );
		$this->assertSame( $rules, ZDH_Walk_Rules::sanitize_input( $rules ), 'nor does writing the stored shape' );
	}

	public function test_an_empty_box_says_nothing_and_none_says_none(): void {
		$this->assertSame( array(), ZDH_Walk_Rules::sanitize_input( array( 'weekdays_text' => '', 'closed_text' => "\n", 'hours_text' => '', 'worship_text' => '' ) ) );
		$this->assertSame( array( 'closed' => array(), 'worship' => array() ), ZDH_Walk_Rules::sanitize_input( array( 'closed_text' => 'none', 'worship_text' => 'None' ) ) );
		$this->assertSame( array( '', 'none' ), array( ZDH_Walk_Rules::text( 'closed', array() ), ZDH_Walk_Rules::text( 'closed', array( 'closed' => array() ) ) ) );
	}

	public function test_what_cannot_be_read_is_named_and_left_out(): void {
		$out = ZDH_Walk_Rules::clean( array( 'closed' => array( '07-01 to 08-20', 'summer', '3rd Mon 01' ), 'hours' => array( 'elementary' => array( '07:30-09:00', '9 to 5' ), 'nursery' => array( '07:30-09:00' ) ), 'weekdays' => array( 'Funday' ) ), $refused );
		$this->assertCount( 2, $out['closed'] );
		$this->assertSame( array( 'E' => array( array( 450, 540 ) ) ), $out['hours'] );
		$this->assertArrayNotHasKey( 'weekdays', $out, 'nothing readable: not stated, so the starting days stay' );
		$this->assertSame( array( 'weekdays.1', 'closed.2', 'hours.elementary.2', 'hours.nursery' ), array_column( $refused, 'path' ) );
	}

	public function test_the_planner_is_told_only_what_was_stated(): void {
		$this->assertSame( '', ZDH_Walk_Rules::inline_script(), 'nothing stated: nothing printed' );
		$GLOBALS['zdz_test_options'][ ZDH_Walk_Rules::OPTION ] = array( 'hours' => array( 'high' => array( '08:00-09:00' ) ), 'closed' => array( '</script><b>' ) );
		$this->assertSame( 'window.ZDH_WALK_RULES={"hours":{"H":[[480,540]]}};', ZDH_Walk_Rules::inline_script() );
		$GLOBALS['zdz_test_filters']['zdh_walk_rules'] = function () { return array( 'worship' => array() ); };
		$this->assertSame( 'window.ZDH_WALK_RULES={"worship":[]};', ZDH_Walk_Rules::inline_script(), 'a site may answer in code' );
	}

	public function test_the_hours_go_only_to_a_page_that_plans_walks(): void {
		$GLOBALS['zdz_test_options'][ ZDH_Walk_Rules::OPTION ] = array( 'worship' => array() );
		$GLOBALS['zdz_test_scripts'] = array( 'zdh-pace' );
		$GLOBALS['zdz_test_inline']  = array();
		zdh_print_walk_rules();
		$this->assertSame( array(), $GLOBALS['zdz_test_inline'], 'the planner is not on this page' );
		$GLOBALS['zdz_test_scripts'][] = 'zdh-walks';
		zdh_print_walk_rules();
		$this->assertSame( array( array( 'zdh-walks', 'window.ZDH_WALK_RULES={"worship":[]};', 'before' ) ), $GLOBALS['zdz_test_inline'] );
		$GLOBALS['zdz_test_options'][ ZDH_Walk_Rules::OPTION ] = array();
		$GLOBALS['zdz_test_inline'] = array();
		zdh_print_walk_rules();
		$this->assertSame( array(), $GLOBALS['zdz_test_inline'], 'nothing stated, nothing printed' );
	}

	/* ── An Identity Pack ──────────────────────────────────────────────────────── */

	private static function pack(): array {
		return array(
			'territories' => array( 'canvassing' => array(
				'default_area'   => array( 'city' => 'Sampletown', 'state' => 'EX' ),
				'map_center'     => '40.0, -100.0',
				'places'         => array( 'North Example', ' North Example ', 'Sampletown' ),
				'address_source' => ZDhW_Map::SOURCE,
				'hazard_layers'  => array( array( 'url' => 'https://gis.example.com/hazard/query', 'fields' => array( 'LEVEL' ), 'label' => 'Hazard' ) ),
				'hazard_names'   => array( 'zone' => 'Flood zone' ),
			) ),
			'rules'       => array( 'canvassing' => array(
				'walk_size'       => 50,
				'route_style'     => 'loop',
				'nav_voice'       => true,
				'map_key'         => array( ' Green line = walked ', '', 'X = skipped' ),
				'pace'            => array( 'drive_mph' => 5, 'walk_mph' => 4 ),
				'school_weekdays' => array( 'Mon', 'Tue', 'Wed', 'Thu', 'Fri' ),
				'school_days_off' => array( '07-01 to 08-20', '3rd Mon 01' ),
				'school_hours'    => array( 'elementary' => array( '07:30-08:45', '14:00-15:30' ) ),
				'worship_hours'   => array( 'Sun 08:00-13:00' ),
			) ),
			'catalog'     => array( 'canvassing' => array( 'service' => 'Example service', 'hanger_types' => array( 'Standard', 'Long' ) ) ),
		);
	}
	private static function consumers(): array {
		return ZDH_Pack::register( array() );
	}

	public function test_a_pack_fills_the_settings_is_shown_first_and_put_back_exactly(): void {
		$GLOBALS['zdz_test_options'] = array( 'zdh_settings' => array( 'walk_size' => 80, 'service' => 'Something else' ) );
		$before = $GLOBALS['zdz_test_options'];
		$pack   = self::pack();
		$kept   = array();
		foreach ( self::consumers() as $id => $c ) {
			$rows = call_user_func( $c['preview'], $pack );
			$this->assertNotEmpty( $rows, $id );
			foreach ( $rows as $r ) {
				$this->assertNotSame( 'refused', $r['kind'] ?? '', json_encode( $r ) );
			}
			$this->assertSame( $before, $GLOBALS['zdz_test_options'], 'a preview changes nothing' );
		}
		foreach ( self::consumers() as $id => $c ) {
			$kept[ $id ] = call_user_func( $c['snapshot'], $pack );
			call_user_func( $c['apply'], $pack );
		}
		$s = zdh_get_settings();
		$this->assertSame( array( 'Sampletown', 'EX', '40,-100', 50, 1, 'Example service', "Standard\nLong" ), array( $s['default_city'], $s['default_state'], $s['map_center'], $s['walk_size'], $s['nav_voice'], $s['service'], $s['hanger_types'] ) );
		$this->assertSame( "Green line = walked\nX = skipped", $s['paper_key'], 'what the marks on its maps mean, for the reader' );
		$this->assertSame( array( 5.0, 4.0 ), array( zdh_pace_limits()['driveMph'], zdh_pace_limits()['walkMph'] ) );
		$this->assertSame( array( 'North Example', 'Sampletown' ), $GLOBALS['zdz_test_options']['zdh_places'] );
		$this->assertSame( 'private', ZDH_Geo::source()['road_kinds']['P1'] );
		$this->assertSame( array( 'zone' => 'Flood zone', 'event' => 'event' ), ZDH_Geo::hazard_names() );
		$this->assertSame( array( 'E' => array( array( 450, 525 ), array( 840, 930 ) ) ), ZDH_Walk_Rules::get()['hours'] );
		foreach ( array_reverse( self::consumers(), true ) as $id => $c ) {
			call_user_func( $c['restore'], $kept[ $id ] );
		}
		$this->assertEquals( $before, $GLOBALS['zdz_test_options'], 'put back exactly' );
	}

	public function test_a_value_out_of_range_is_refused_and_never_moved_into_it(): void {
		$plan = ZDH_Pack::plan_rules( array( 'canvassing.walk_size' => 4000, 'canvassing.auto_radius_m' => 'wide', 'canvassing.walk_rate' => 45, 'canvassing.route_style' => 'zigzag', 'canvassing.pace.drive_mph' => 5, 'canvassing.pace.walk_mph' => 7 ) );
		$this->assertEqualsCanonicalizing( array( 'canvassing.walk_size', 'canvassing.auto_radius_m', 'canvassing.route_style', 'canvassing.pace.walk_mph' ), array_column( $plan['refused'], 'path' ), 'walking is never faster than driving' );
		$this->assertEqualsCanonicalizing( array( 'canvassing.walk_rate', 'canvassing.pace.drive_mph' ), array_column( $plan['changes'], 'path' ) );
		$plan = ZDH_Pack::plan_offer( array( 'canvassing.hanger_types' => array( '', array( 'x' ) ) ) );
		$this->assertSame( array( 'canvassing.hanger_types' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array(), $plan['writes'] );
	}

	public function test_a_rule_that_does_not_read_is_named_by_its_own_place_in_the_pack(): void {
		$plan = ZDH_Pack::plan_rules( array( 'canvassing.school_days_off' => array( '07-01 to 08-20', 'summer' ), 'canvassing.school_hours' => array( 'high' => array( '9-10' ) ) ) );
		$this->assertSame( array( 'canvassing.school_days_off.2', 'canvassing.school_hours.high.1' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array( 'canvassing.school_days_off' ), array_column( $plan['changes'], 'path' ) );
	}

	public function test_a_map_service_that_does_not_read_as_a_whole_changes_nothing(): void {
		$src = ZDhW_Map::SOURCE;
		foreach ( array(
			'base'             => array( 'base' => 'http://gis.example.com/x/' ),
			'layers.roads'     => array( 'layers' => array( 'roads' => 'A B' ) + $src['layers'] ),
			'fields.addresses' => array( 'fields' => array( 'addresses' => array( 'name' => "x' OR 1=1" ) ) ),
			'road_kinds.7'     => array( 'road_kinds' => array( 7 => 'footpath' ) ),
			'bbox'             => array( 'bbox' => array( 5, 5, 1, 1 ) ),
		) as $bad => $change ) {
			$plan = ZDH_Pack::plan_area( array( 'canvassing.address_source' => $change + $src ) );
			$this->assertSame( array(), $plan['writes'], $bad );
			$this->assertStringContainsString( $bad, $plan['refused'][0]['why'] );
		}
		$plan = ZDH_Pack::plan_area( array( 'canvassing.address_source' => 'https://gis.example.com/', 'canvassing.map_center' => 'here', 'canvassing.default_area' => array( 'zone' => 'x' ), 'canvassing.hazard_layers' => array( array( 'url' => 'http://x', 'fields' => array( 'a' ) ) ) ) );
		$this->assertCount( 4, $plan['refused'] );
		$this->assertSame( array(), $plan['writes'] );
		$plan = ZDH_Pack::plan_area( array( 'canvassing.hazard_names' => array( 'zone' => '', 'event' => 'flood', 'other' => 'x' ) ) );
		$this->assertSame( array( 'canvassing.hazard_names.zone', 'canvassing.hazard_names.other' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array( 'canvassing.hazard_names' ), array_column( $plan['changes'], 'path' ) );
	}

	/** The export's columns, from what the mirror says of a place; a walk kept with other names has them empty. */
	public function test_what_a_place_is_like_stands_in_the_export(): void {
		$row = ZDH_DB::flatten_enrichment( array( 'hazard_zone' => 'High', 'past_events' => 2, 'hazard_year' => 2010, 'miles_to_coast' => 1.5 ) );
		$this->assertSame( array( 'High', 2, 2010, 1.5 ), array( $row['hazard_zone'], $row['past_events'], $row['hazard_year'], $row['miles_to_coast'] ) );
		$row = ZDH_DB::flatten_enrichment( array( 'another_name' => 'High' ) );
		$this->assertSame( array( '', '', '' ), array( $row['hazard_zone'], $row['past_events'], $row['hazard_year'] ) );
	}
}
