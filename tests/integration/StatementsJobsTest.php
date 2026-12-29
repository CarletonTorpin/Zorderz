<?php
/**
 * Jobs' statements: Projects (text ids) and the documents that name them, where they are, the lots a map layer gave, the
 * photos of a job or a Project, the board's sold work and what is near a point.
 *
 * @package Zorderz\Tests
 */

final class StatementsJobsTest extends ZDZ_Database_Case {

	/** Two addresses the geocoder has an answer for, some 300 m apart. */
	const HERE  = '12 Example Street, Springfield';
	const THERE = '24 Example Street, Springfield';
	const LAT   = 40.0001;
	const LNG   = -100.0001;

	public function set_up() {
		parent::set_up();
		require_once ZJOB_DIR . 'includes/class-zjob-parcels-admin.php'; // loaded on the admin's screens only
		self::forget();
		foreach ( array( self::HERE => 0.0, self::THERE => 0.0027 ) as $address => $north ) {
			self::found( $address, self::LAT + $north, self::LNG );
		}
	}

	public function tear_down() {
		ZJOB_Parcels::$fetch    = null;
		ZJOB_Photo_Places::$now = null;
		self::forget();
		parent::tear_down();
	}

	private static function forget(): void {
		foreach ( array( 'ZJOB_Project_Locate', 'ZJOB_Photo_Places', 'ZJOB_Photo_Relevance', 'ZJOB_Parcels', 'ZJOB_Media', 'ZJOB_Part_Teams', 'ZJOB_Project_People' ) as $class ) {
			$class::flush_memo();
		}
	}

	/** The geocoder keeps what it found for an address. */
	private static function found( string $address, float $lat, float $lng ): void {
		self::call( 'ZDZ_Geocoder', 'cache_set', self::call( 'ZDZ_Geocoder', 'normalize_string', $address ), array( 'lat' => $lat, 'lng' => $lng, 'precision' => 'rooftop', 'matched' => $address, 'provider' => 'a-map' ), $address );
	}

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $ago );
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => self::utc( 86400 * 20 ), 'customer_name' => 'Alex Reed', 'customer_street' => '12 Example Street', 'customer_city' => 'Springfield' ) );
	}

	private function job( array $more = array() ): int {
		return $this->put( 'zdz_jobs', $more + array( 'customer_name' => 'Alex Reed', 'customer_address' => self::HERE, 'status' => 'open', 'created_at' => self::utc( 86400 * 10 ), 'updated_at' => self::utc( 86400 * 10 ) ) );
	}

	private function photo( int $uid, array $more = array() ): int {
		return $this->put( 'zdz_user_media', $more + array( 'user_id' => $uid, 'media_type' => 'photo', 'filename' => 'a.jpg', 'file_url' => 'https://example.com/a.jpg', 'source_app' => 'zdz-camera', 'privacy' => 'private', 'created_at' => self::utc( 86400 * 15 ), 'updated_at' => self::utc( 86400 * 15 ), 'captured_at' => self::utc( 86400 * 15 ) ) );
	}

	/* ── Projects ───────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_an_estimate_has_one_project(): void {
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		$a   = $this->estimate();
		$b   = $this->estimate();
		$pid = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $a, 'created_by' => 5 ) );
		$this->assertMatchesRegularExpression( '/\A[0-9A-Z]{26}\z/', $pid );
		$this->assertSame( $pid, Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $a ) ), 'the same one again' );
		$this->assertSame( $pid, Zjob_Project::find_by_origin( 'estimate', (string) $a ) );
		$left = Zjob_Project::unminted_estimate_ids( 500 );
		$this->assertContains( $b, $left );
		$this->assertNotContains( $a, $left, 'a number compared with the text of a reference' );
		$job   = $this->job( array( 'estimate_id' => $a, 'assigned_user_id' => 7, 'created_by' => 5 ) );
		$other = $this->job();
		$this->assertSame( array( $job => $pid, $other => '' ), Zjob_Project::of_jobs( array( $job, $other ) ) );
		$facts = Zjob_Project::brief( array( $pid, '01J8ZQ4T7M0000000000000001' ) );
		$this->assertNull( $facts['01J8ZQ4T7M0000000000000001'] );
		$this->assertSame( 5, $facts[ $pid ]['created_by'] );
		$this->assertContains( 7, $facts[ $pid ]['participants'] );
		$this->assertSame( array( (string) $job ), array_map( 'strval', array_column( $facts[ $pid ]['jobs'], 'id' ) ) );
		$this->assertSame( array( $pid => array( $a ) ), ZJOB_Project_Follow::estimates_of( array( $pid ) ) );
	}

	/** The board's sold work: accepted, with no day, no job and no receipt. */
	public function test_sold_work_without_a_day(): void {
		$sold = function ( array $more ) {
			$e = $this->estimate( $more );
			return array( $e, Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e ) ) );
		};
		list( , $late )   = $sold( array( 'status' => 'accepted', 'accepted_at' => self::utc( 86400 * 2 ) ) );
		list( , $early )  = $sold( array( 'converted_invoice_id' => 1001, 'accepted_at' => self::utc( 86400 * 9 ) ) );
		list( $has_job, ) = $sold( array( 'status' => 'accepted', 'accepted_at' => self::utc( 86400 ) ) );
		list( $gone, $back ) = $sold( array( 'status' => 'accepted', 'accepted_at' => self::utc( 86400 ) ) );
		$sold( array( 'status' => 'sent' ) );
		$sold( array( 'status' => 'accepted', 'accepted_at' => self::utc( 86400 * 4000 ) ) );
		$this->job( array( 'estimate_id' => $has_job ) );
		$this->job( array( 'estimate_id' => $gone, 'status' => 'cancelled' ) );
		$this->assertSame( array( $early, $late, $back ), array_keys( self::call( 'ZJOB_Board', 'sold' ) ), 'oldest first; a cancelled job is none' );
	}

	/** A team's Projects: started, written, made or held by its people, or carrying its initials; never anybody else's. */
	public function test_the_projects_of_a_team(): void {
		$this->assertSame( array(), ZJOB_Part_Teams::ids_in( array( array( 'key' => 'x', 'label' => 'X', 'people' => array(), 'codes' => array(), 'can' => '' ) ) ), 'nobody, nothing' );
		$ann  = $this->person( 'Alex Park' );
		$bob  = $this->person( 'Robin Park' );
		$make = function ( array $row, int $by = 0 ): string {
			$e = $this->estimate( $row );
			return Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e, 'created_by' => $by ) );
		};
		$wrote = $make( array( 'created_by' => $ann ), $ann );
		$e     = $this->estimate();
		$holds = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e ) );
		$this->job( array( 'estimate_id' => $e, 'assigned_user_id' => $bob ) );
		$stands = $make( array( 'reference' => 'Porch (QZ)' ) );
		$near   = $make( array( 'reference' => 'Porch (QZX) and QZ' ) );
		$team   = static function ( array $more ) { return $more + array( 'key' => 'crew', 'label' => 'Crew', 'people' => array(), 'codes' => array(), 'can' => '' ); };
		$sorted = static function ( array $ids ) { sort( $ids ); return $ids; };
		$this->assertSame( $sorted( array( $wrote, $holds ) ), $sorted( ZJOB_Part_Teams::ids_in( array( $team( array( 'people' => array( $ann, $bob ) ) ) ) ) ) );
		ZJOB_Part_Teams::flush_memo();
		$this->assertSame( array( $stands ), ZJOB_Part_Teams::ids_in( array( $team( array( 'codes' => array( 'QZ' ) ) ) ) ), 'its initials, whole and in brackets' );
		$both = $team( array( 'key' => 'both', 'people' => array( $ann ), 'codes' => array( 'QZ' ) ) );
		$this->assertSame( array( $wrote ), ZJOB_Part_Teams::ids_in( array( $both ), array( $wrote, $holds, $near ) ), 'only among the ones that were named' );
		$this->assertSame( array(), ZJOB_Part_Teams::ids_in( array( $both ), array() ) );
	}

	/* ── Where they are ─────────────────────────────────────────────────────────────────────────────────────── */

	public function test_where_projects_are(): void {
		global $wpdb;
		$l    = 'ZJOB_Project_Locate';
		$make = function ( string $address, string $name ) {
			$e   = $this->estimate();
			$pid = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e ) );
			$this->job( array( 'estimate_id' => $e, 'customer_address' => $address, 'customer_name' => $name ) );
			return $pid;
		};
		$here  = $make( self::HERE, 'Alex Reed' );
		$there = $make( self::THERE, "Jordan O'Sample 100%" );
		$none  = $make( '1001 Nowhere Lane, Springfield', 'Sam Hill' );
		$due   = ZJOB_Project_Locate::due( 50 );
		sort( $due );
		$all = array( $here, $there, $none );
		sort( $all );
		$this->assertSame( $all, $due, 'none has a row yet' );
		foreach ( $all as $pid ) {
			$this->assertNotNull( ZJOB_Project_Locate::refresh( $pid ) );
			$this->assertNotNull( ZJOB_Project_Locate::refresh( $pid ), 'a second time changes the row it has' );
		}
		$this->assertSame( array(), ZJOB_Project_Locate::due( 50 ) );
		$wpdb->update( ZJOB_Project_Locate::table(), array( 'seen_at' => self::utc( 86400 * 3 ) ), array( 'project_id' => $there ) );
		$this->assertSame( array( $there ), ZJOB_Project_Locate::due( 50 ), 'the longest unread' );

		$rows = ZJOB_Project_Locate::rows( $all );
		$this->assertCount( 3, $rows );
		$this->assertSame( array( self::HERE, 12, 'Alex Reed' ), array( $rows[ $here ]['address'], $rows[ $here ]['house_num'], $rows[ $here ]['name'] ) );
		$this->assertEqualsWithDelta( self::LAT, $rows[ $here ]['lat'], 0.0000001 );
		$this->assertNull( $rows[ $none ]['lat'] );
		$this->assertSame( array( $here ), array_column( ZJOB_Project_Locate::near( self::LAT, self::LNG, 100 ), 'project_id' ) );
		$this->assertSame( array( $there, $here ), array_column( ZJOB_Project_Locate::near( self::LAT + 0.0026, self::LNG, 1000 ), 'project_id' ), 'the nearest first' );
		$this->assertCount( 2, ZJOB_Project_Locate::in_box( 39.9, 40.1, -100.1, -99.9 ) );
		$this->assertSame( array( $there ), array_column( ZJOB_Project_Locate::by_number( 24 ), 'project_id' ) );
		$this->assertSame( array( $there ), ZJOB_Project_Locate::search( "o'sample 100%" ), 'letters of either size, and a % that is one' );
		foreach ( array( "O\u{2019}Sample", "O`Sample", "O\u{2018}sample 100" ) as $typed ) {
			$this->assertSame( array( $there ), ZJOB_Project_Locate::search( $typed ), "a phone writes the apostrophe another way: {$typed}" );
		}
		$this->assertSame( array(), ZJOB_Project_Locate::search( 'OxSample' ), 'only an apostrophe stands for one' );
		$this->assertSame( array(), ZJOB_Project_Locate::search( '1_0%' ) );
		$this->assertCount( 3, ZJOB_Project_Locate::search( 'springfield' ) );

		$this->assertSame( array( $none ), array_column( ZJOB_Project_Locate::to_ask( 5 ), 'project_id' ) );
		$wpdb->update( ZJOB_Project_Locate::table(), array( 'asked_at' => self::utc( 60 ) ), array( 'project_id' => $none ) );
		$this->assertSame( array(), ZJOB_Project_Locate::to_ask( 5 ), 'asked a minute ago' );
		$key = self::call( 'ZDZ_Geocoder', 'normalize_string', '1001 Nowhere Lane, Springfield' );
		self::call( 'ZDZ_Geocoder', 'record_failure', $key, '1001 Nowhere Lane, Springfield' );
		self::call( 'ZDZ_Geocoder', 'record_failure', $key, '1001 Nowhere Lane, Springfield' );
		$this->assertSame( '2', $this->value( 'SELECT attempts FROM ' . ZDZ_Geocoder::table() . ' WHERE addr_hash = %s', ZDZ_Geocoder::hash( '1001 Nowhere Lane, Springfield' ) ) );
		$this->assertFalse( ZJOB_Project_Locate::askable( '1001 Nowhere Lane, Springfield' ), 'the geocoder waits after a miss' );
		self::found( '1001 Nowhere Lane, Springfield', 40.5, -100.5 );
		$this->assertSame( 1, ZJOB_Project_Locate::fill_from_cache() );
		$this->assertSame( array( 40.5, -100.5 ), array_values( array_intersect_key( ZJOB_Project_Locate::rows( array( $none ) )[ $none ], array( 'lat' => 1, 'lng' => 1 ) ) ) );
		$wpdb->delete( Zdz_Flow_DB::work_items(), array( 'id' => $none ) );
		$this->assertNull( ZJOB_Project_Locate::refresh( $none ) );
		$this->assertSame( array(), ZJOB_Project_Locate::rows( array( $none ) ), 'a Project that is gone takes its row along' );
	}

	/* ── Lots ───────────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_lots_are_kept_and_dropped(): void {
		global $wpdb;
		$lot   = function ( string $no, int $house, float $south, string $street = 'EXAMPLE' ): array {
			$w = self::LNG - 0.0002;
			$e = self::LNG + 0.0002;
			$n = $south + 0.0003;
			return array( 'attributes' => array( 'LOT_ID' => $no, 'HOUSE' => $house, 'ROAD' => $street, 'KIND' => 'ST', 'POST' => '10001' ), 'geometry' => array( 'rings' => array( array( array( $w, $south ), array( $e, $south ), array( $e, $n ), array( $w, $n ), array( $w, $south ) ) ) ) );
		};
		$layer = array( $lot( 'A-1', 12, 39.9999 ), $lot( 'A-2', 16, 40.0004, str_repeat( "\u{00E9}", 90 ) ) );
		$asked = 0;
		ZJOB_Parcels::$fetch = function () use ( &$layer, &$asked ) {
			$asked++;
			return null === $layer ? null : (string) wp_json_encode( array( 'features' => $layer ) );
		};
		update_option( ZJOB_Parcels::OPTION, array( 'label' => 'A layer', 'url' => 'https://maps.example.com/lots/0/query', 'fields' => array( 'lot' => 'LOT_ID', 'number' => 'HOUSE', 'street' => 'ROAD', 'suffix' => 'KIND', 'postcode' => 'POST' ), 'bbox' => array( 39.9, 40.1, -100.1, -99.9 ) ) );
		ZJOB_Parcels::flush_memo();
		$this->assertTrue( ZJOB_Parcels::available() );
		$this->assertNull( ZJOB_Parcels::ensure( self::LAT, self::LNG, 60, false ), 'a page asks nobody' );
		$this->assertTrue( ZJOB_Parcels::ensure( self::LAT, self::LNG, 60, true ) );
		$near = ZJOB_Parcels::lots_near( self::LAT, self::LNG, 60 );
		ksort( $near );
		$this->assertSame( array( 'A1', 'A2' ), array_map( 'strval', array_keys( $near ) ) );
		$this->assertSame( array( 12, 'example', 'st' ), array( $near['A1']['num'], $near['A1']['street'], $near['A1']['suffix'] ) );
		$this->assertSame( str_repeat( "\u{00E9}", 64 ), $near['A2']['street'], 'a long name is cut between two letters' );
		$this->assertSame( array( 'A1' ), array_map( 'strval', ZJOB_Parcels::locate( self::LAT, self::LNG, 3.0, $near )['in'] ) );
		$before = $asked;
		$this->assertTrue( ZJOB_Parcels::ensure( self::LAT, self::LNG, 60, true ) );
		$this->assertSame( $before, $asked, 'what was read is kept' );
		$kept = self::call( 'ZJOB_Parcels_Admin', 'kept' );
		$this->assertSame( 2, (int) $kept[0] );
		$this->assertGreaterThan( 0, (int) $kept[1] );

		$old = function () use ( $wpdb ) { $wpdb->query( 'UPDATE ' . ZJOB_Parcels::cells_table() . " SET fetched_at = '" . self::utc( 86400 * 200 ) . "', tried_at = '" . self::utc( 86400 * 200 ) . "'" ); ZJOB_Parcels::flush_memo(); };
		$old();
		$layer = array( $lot( 'A-2', 18, 40.0004 ) );
		$this->assertTrue( ZJOB_Parcels::ensure( self::LAT, self::LNG, 60, true ) );
		$near = ZJOB_Parcels::lots_near( self::LAT, self::LNG, 60 );
		$this->assertSame( array( 'A2' ), array_map( 'strval', array_keys( $near ) ), 'one the layer no longer has is dropped' );
		$this->assertSame( 18, $near['A2']['num'] );
		$old();
		$layer = array();
		$this->assertTrue( ZJOB_Parcels::ensure( self::LAT, self::LNG, 60, true ), 'the old reading counts' );
		$this->assertCount( 1, ZJOB_Parcels::lots_near( self::LAT, self::LNG, 60 ), '"none", where lots are kept, is not believed' );
		$wpdb->query( 'UPDATE ' . ZJOB_Parcels::table() . " SET fetched_at = '2020-01-01 00:00:00'" );
		$wpdb->query( 'UPDATE ' . ZJOB_Parcels::cells_table() . " SET tried_at = '2020-01-01 00:00:00'" );
		ZJOB_Parcels::trim();
		$this->assertSame( array( 0, 0 ), array_map( 'intval', array_values( self::call( 'ZJOB_Parcels_Admin', 'kept' ) ) ) );
		ZJOB_Parcels::flush_memo();
		$this->assertTrue( ZJOB_Parcels::ensure( self::LAT, self::LNG, 60, true ), 'nothing is there' );
		$this->assertTrue( ZJOB_Parcels::empty_once( self::LAT, self::LNG, 60 ), 'said once: to be asked again' );
		$wpdb->query( 'UPDATE ' . ZJOB_Parcels::cells_table() . " SET fetched_at = '" . self::utc( 86400 * 3 ) . "', tried_at = '" . self::utc( 86400 * 3 ) . "'" );
		ZJOB_Parcels::flush_memo();
		$this->assertTrue( ZJOB_Parcels::ensure( self::LAT, self::LNG, 60, true ) );
		$this->assertFalse( ZJOB_Parcels::empty_once( self::LAT, self::LNG, 60 ), 'said twice: it is' );
		delete_option( ZJOB_Parcels::OPTION );
	}

	/* ── Photos ─────────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_photos_of_a_job(): void {
		$uid = $this->person( 'Riley Park' );
		$job = $this->job( array( 'assigned_user_id' => $uid ) );
		$a   = $this->photo( $uid );
		$b   = $this->photo( $uid );
		$c   = $this->photo( $uid, array( 'meta_json' => wp_json_encode( array( 'job_id' => $job ) ) ) );
		$this->assertTrue( ZJOB_Media::attach( $job, $a, array( 'method' => 'geo', 'confidence' => 'suggested', 'distance_m' => 12.4 ) )['ok'] );
		$this->assertTrue( ZJOB_Media::attach( $job, $b, array( 'actor_id' => $uid ) )['ok'] );
		$this->assertSame( array( 'confirmed' => 1, 'suggested' => 1 ), ZJOB_Media::counts_for( array( $job ) )[ $job ] );
		$this->assertTrue( ZJOB_Media::attach( $job, $a, array( 'actor_id' => $uid ) )['upgraded'] );
		$this->assertFalse( ZJOB_Media::attach( $job, $a, array( 'actor_id' => $uid ) )['upgraded'], 'nothing more to say' );
		$this->assertTrue( ZJOB_Media::detach( $job, $a, $uid )['ok'] );
		$this->assertSame( 'previously_detached', ZJOB_Media::attach( $job, $a, array( 'method' => 'geo', 'confidence' => 'suggested' ) )['error'] );
		$this->assertSame( array( 'confirmed' => 1, 'suggested' => 0 ), ZJOB_Media::counts_for( array( $job ) )[ $job ] );
		delete_option( ZJOB_Media::OPT_MARK );
		for ( $n = 0; $n < 10 && ZJOB_Media::backfill() > 0; $n++ ) { // jobs, then photos
			continue;
		}
		$this->assertLessThan( 10, $n, 'the pass comes to an end' );
		$this->assertSame( array( 'confirmed' => 2, 'suggested' => 0 ), ZJOB_Media::counts_for( array( $job ) )[ $job ], 'one taken for the job' );
		$shown = array_map( 'intval', array_column( ZJOB_Media::for_job( $job, false, $uid ), 'media_id' ) );
		sort( $shown );
		$this->assertSame( array( $b, $c ), $shown );
	}

	/** The hourly pass: a photo near one Project goes there, one that is on a job already is left with it. */
	public function test_photos_are_placed(): void {
		$uid = $this->person( 'Riley Park' );
		$e   = $this->estimate();
		$pid = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e ) );
		$job = $this->job( array( 'estimate_id' => $e, 'assigned_user_id' => $uid, 'created_at' => self::utc( 86400 * 18 ) ) );
		ZJOB_Project_Locate::refresh( $pid );
		$at   = array( 'gps_lat' => self::LAT, 'gps_lng' => self::LNG );
		$near = $this->photo( $uid, $at + array( 'meta_json' => wp_json_encode( array( 'gps_accuracy' => 5 ) ) ) );
		$on   = $this->photo( $uid, $at );
		$this->photo( $uid ); // without a place
		$far  = $this->photo( $uid, array( 'gps_lat' => 10.0, 'gps_lng' => 10.0 ) );
		$this->photo( $uid, array( 'created_at' => self::utc( 60 ), 'captured_at' => self::utc( 60 ) ) + $at ); // too young
		ZJOB_Media::attach( $job, $on, array( 'actor_id' => $uid, 'quiet' => true ) );
		delete_option( ZJOB_Photo_Places::OPT_MARK );
		$this->assertSame( 3, ZJOB_Photo_Places::sweep() );
		$this->assertSame( array( $near => $pid ), ZJOB_Photo_Places::placed( array( $near, $on, $far ) ) );
		$this->assertSame( 0, ZJOB_Photo_Places::sweep(), 'decided once' );
		$how = 'SELECT how FROM ' . ZJOB_Photo_Places::table() . ' WHERE media_id = %d';
		$this->assertSame( array( 'linked', 'none' ), array( $this->value( $how, $on ), $this->value( $how, $far ) ) );
		$GLOBALS['wpdb']->query( 'UPDATE ' . ZJOB_Photo_Places::table() . " SET decided_at = '2020-01-01 00:00:00'" );
		$this->assertSame( 1, ZJOB_Photo_Places::sweep(), 'one with no place is looked at again' );
		$this->assertSame( '2', $this->value( 'SELECT tries FROM ' . ZJOB_Photo_Places::table() . ' WHERE media_id = %d', $far ) );

		$this->assertTrue( self::call( 'ZJOB_Project_Media', 'put', $pid, $far, 'own', $uid ) );
		$this->assertSame( (string) $uid, (string) self::call( 'ZJOB_Project_Media', 'row_of', $pid, $far )['added_by'] );
		$this->assertNull( self::call( 'ZJOB_Project_Media', 'row_of', $pid, $near ) );
		$links = ZJOB_Photo_Relevance::links( array( $near, $on, $far ) );
		$this->assertContains( $pid, $links[ $far ]['projects'] );
		$this->assertContains( $pid, $links[ $on ]['projects'], 'by its job, and the job\'s estimate' );
	}

	public function test_a_photos_link_is_made_once(): void {
		$id  = $this->photo( 5 );
		$tok = ZJOB_Project_Photos::stored_token( $id );
		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{32}\z/', $tok );
		$this->assertSame( $tok, ZJOB_Project_Photos::stored_token( $id ) );
	}

	/** Photos beside a Project, by its place and by its customer's name, as somebody else sees them. */
	public function test_photos_beside_a_project(): void {
		$uid  = $this->person( 'Riley Park', 'administrator' );
		$e    = $this->estimate();
		$pid  = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e ) );
		$this->job( array( 'estimate_id' => $e, 'created_by' => $uid ) );
		ZJOB_Project_Locate::refresh( $pid );
		$near = $this->photo( $uid, array( 'gps_lat' => self::LAT, 'gps_lng' => self::LNG ) );
		$this->photo( $uid, array( 'gps_lat' => self::LAT + 0.1, 'gps_lng' => self::LNG ) );
		$name = $this->photo( $uid, array( 'title' => 'Alex Reed, back room' ) );
		wp_set_current_user( $uid );
		$project = Zjob_Project::get( $pid );
		$this->assertSame( array( $near ), array_map( 'intval', array_column( self::call( 'ZJOB_Project_Photos', 'rows_near', self::LAT, self::LNG, 60.0, ZJOB_Project_Photos::privacy_sql( $uid, true, $project ) ), 'id' ) ) );
		foreach ( array( 'near_project', 'documents_near_project', 'named_project' ) as $ask ) {
			$got = ZJOB_Project_Photos::$ask( $project, $uid );
			$this->assertIsArray( $got );
			$this->assertArrayNotHasKey( 'unchecked', array_filter( $got, 'is_bool' ), $ask );
		}
		$this->assertStringContainsString( 'back room', (string) wp_json_encode( ZJOB_Project_Photos::named_project( $project, $uid ) ), "photo {$name}" );

		// Whose name is on a photo, and whose job a few letters name.
		$e2  = $this->estimate( array( 'customer_name' => 'Robin Wu', 'customer_street' => '24 Example Street' ) );
		$two = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e2 ) );
		$this->job( array( 'estimate_id' => $e2, 'created_by' => $uid, 'customer_name' => 'Robin Wu', 'customer_address' => self::THERE ) );
		ZJOB_Project_Locate::refresh( $two );
		$this->assertSame( array( $name ), ZJOB_Project_Photos::named_after_others( array( $near, $name ), array( 'customer_name' => 'Robin Wu' ) ) );
		$this->assertSame( array(), ZJOB_Project_Photos::named_after_others( array( $near, $name ), array( 'customer_name' => 'Alex Reed' ) ) );
		$found = ZJOB_Notes_Anchor::find_projects( null, $uid, 'Wu' );
		$this->assertSame( array( array( $two, true ) ), array_map( static function ( $c ) { return array( $c['id'], $c['sure'] ); }, (array) $found ), 'two letters are a name' );
		$this->assertSame( array(), ZJOB_Notes_Anchor::find_projects( null, $uid, 'le' ), 'a part of two letters is none' );
		wp_set_current_user( 0 );
	}

	/** Right after an update no Project has its row in the address index nor in the list: a search reads them from themselves. */
	public function test_a_job_is_found_before_the_hourly_pass(): void {
		$uid = $this->person( 'Sam Example', 'administrator' );
		wp_set_current_user( $uid );
		$make = function ( array $more ): array {
			$e = $this->estimate( $more );
			return array( $e, Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e, 'created_by' => 5 ) ) );
		};
		list( , $a )  = $make( array( 'customer_name' => 'Alex Reed', 'doc_number' => '1042', 'billing_invoice_num' => 'INV-7001' ) );
		list( $e, $b ) = $make( array( 'customer_name' => 'Robin Wu', 'doc_number' => '2026/0014' ) );
		$this->job( array( 'estimate_id' => $e, 'customer_name' => "Jordan O'Sample 100%", 'customer_address' => self::THERE ) );
		$c    = Zjob_Project::ensure( array( 'origin_system' => 'shop', 'origin_id' => 'x-1', 'created_by' => 5, 'customer' => array( 'name' => 'Riley Hill', 'address' => '7 Example Street, Springfield' ) ) );
		$find = static function ( string $words, string $how = '' ) use ( $uid ) {
			ZJOB_Project_Locate::flush_memo();
			$got = ZJOB_Notes_Anchor::find_projects( null, $uid, $words, $how );
			return null === $got ? null : array_column( $got, 'id' );
		};
		$this->assertSame( '0', $this->value( 'SELECT COUNT(*) FROM ' . ZJOB_Project_Locate::table() . ' WHERE project_id IN (%s, %s, %s)', $a, $b, $c ), 'no row yet' );
		foreach ( array( 'reed' => $a, "o'sample 100%" => $b, 'Riley Hill' => $c ) as $words => $pid ) {
			$this->assertSame( array( $pid ), $find( $words ), $words );
		}
		$this->assertSame( array( $a ), $find( 'reed wants the paint in white', 'said' ) );
		$this->assertSame( array( $a ), $find( '1042', 'estimate' ) );
		$this->assertSame( array( $a ), $find( '7001', 'invoice' ) );
		$this->assertSame( array( $b ), $find( '2026/0014', 'number' ) );
		$this->assertSame( array(), $find( 'Nobody' ), 'looked for, and there is none' );
		$this->assertTrue( ZJOB_Project_Photos::surname_is_unique( 'hill', $c, 'Hill' ) );
		$make( array( 'customer_name' => 'Morgan Hill', 'doc_number' => '1050' ) );
		ZJOB_Project_Locate::flush_memo();
		$this->assertFalse( ZJOB_Project_Photos::surname_is_unique( 'hill', $c, 'Hill' ), 'another customer of that name, not listed yet' );
		ZJOB_Unlisted::$look = 1;
		$this->assertNull( $find( 'Nobody' ), 'not all were looked at' );
		$this->assertFalse( ZJOB_Project_Photos::surname_is_unique( 'reed', $a, 'Reed' ), 'so nobody knows whether it is the only one' );
		ZJOB_Unlisted::$look = ZJOB_Unlisted::LOOK;
		ZJOB_Project_Locate::refresh( $a );
		$this->assertSame( array( $a ), $find( 'reed' ), 'once it has its row it is there once' );
		wp_set_current_user( 0 );
	}

	/** "Job 1042", "estimate 2026/0014", "#7001": a Project by its own number, or by that of its paper. */
	public function test_a_job_by_its_number(): void {
		$uid = $this->person( 'Sam Example', 'administrator' );
		wp_set_current_user( $uid );
		$make = function ( array $more ): string {
			$e = $this->estimate( $more );
			return Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e, 'created_by' => 5 ) );
		};
		$a = $make( array( 'doc_number' => '1042', 'billing_invoice_num' => 'INV-7001' ) );
		$b = $make( array( 'doc_number' => '2026/0014', 'customer_name' => 'Robin Wu', 'customer_street' => '1042 Example Street' ) );
		$c = $make( array( 'doc_number' => '11042', 'billing_invoice_num' => '1042', 'customer_name' => 'Robin Reed', 'customer_street' => '9 Example Street' ) );
		ZJOB_Part_Stage::refresh( array( $a, $b, $c ) );
		$find = static function ( string $n, string $of ) use ( $uid ) {
			$got = ZJOB_Notes_Anchor::find_projects( null, $uid, $n, $of );
			if ( null === $got ) {
				return null;
			}
			$ids = array_column( $got, 'id' );
			sort( $ids );
			return array( $ids, array_filter( array_column( $got, 'sure' ) ) ? 'sure' : '' );
		};
		$both = array( $a, $c );
		sort( $both );
		$this->assertSame( array( array( $a ), 'sure' ), $find( '1042', 'estimate' ), 'not the house number of another, nor a part of a longer one' );
		$this->assertSame( array( array( $c ), 'sure' ), $find( '1042', 'invoice' ) );
		$this->assertSame( array( $both, '' ), $find( '1042', 'number' ), 'an estimate and an invoice of two customers: the person says' );
		$this->assertSame( array( array( $a ), 'sure' ), $find( '7001', 'number' ) );
		foreach ( array( '2026/0014' => 'sure', '#2026/0014' => 'sure', '0014' => '', '14' => '' ) as $n => $sure ) {   // "14" alone may be anything: offered
			$this->assertSame( array( array( $b ), $sure ), $find( (string) $n, 'estimate' ), (string) $n );
		}
		$code = (string) Zjob_Project::brief( array( $b ) )[ $b ]['human_code'];
		$this->assertSame( array( array( $b ), 'sure' ), $find( $code, 'number' ), $code );
		$this->assertContains( $b, $find( (string) preg_replace( '/^.*\D/', '', $code ), 'number' )[0], 'the last part of its code' );
		$this->assertSame( array( array(), '' ), $find( '9999', 'number' ) );
		add_filter( 'zjob_activity_sees_billing', '__return_false' );
		ZJOB_Part_Stage::flush_memo();
		$this->assertNull( $find( '7001', 'invoice' ), 'not looked for: whoever does not see billing is not told whose invoice that is' );
		$this->assertSame( array( array(), '' ), $find( '7001', 'number' ) );
		$this->assertSame( array( array( $a ), 'sure' ), $find( '1042', 'number' ) );
		remove_filter( 'zjob_activity_sees_billing', '__return_false' );
		ZJOB_Part_Stage::flush_memo();
		wp_set_current_user( 0 );
	}

	/** A home that is in the list under two names. */
	public function test_a_photo_of_the_same_home_is_nobody_elses(): void {
		$uid  = $this->person( 'Sam Example', 'administrator' );
		$make = function ( string $name, string $street ): string {
			$e   = $this->estimate( array( 'customer_name' => $name, 'customer_street' => $street ) );
			$pid = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e ) );
			$this->job( array( 'estimate_id' => $e, 'customer_name' => $name, 'customer_address' => $street . ', Springfield' ) );
			ZJOB_Project_Locate::refresh( $pid );
			return $pid;
		};
		$two  = $make( 'Robin & Alex Reed', '12 Example Street' );
		$one  = $make( 'Riley Reed', '12 Example Street' );
		$far  = $make( 'Li Na', '24 Example Street' );
		$hers = $this->photo( $uid, array( 'meta_json' => wp_json_encode( array( 'tags' => array( 'Riley Reed' ) ) ) ) );
		$li   = $this->photo( $uid, array( 'description' => 'for li na, back room' ) );
		$this->assertSame( array( $li ), ZJOB_Project_Photos::named_after_others( array( $hers, $li ), Zjob_Project::get( $two ) ), 'her own estimate at that address' );
		$this->assertSame( array( $hers ), ZJOB_Project_Photos::named_after_others( array( $hers, $li ), Zjob_Project::get( $far ) ) );
		$this->assertSame( array( $li => true ), self::call( 'ZRCPT_Houses', 'named_after_others', array( $hers, $li ), array( 'project_ids' => array( $two ), 'lat' => self::LAT, 'lng' => self::LNG ) ), 'and Receipts asks the same' );
		$this->assertNotSame( $one, $two );
	}

	/* ── Work near a point ──────────────────────────────────────────────────────────────────────────────────── */

	public function test_jobs_of_a_day_near_a_point(): void {
		$day  = gmdate( 'Y-m-d', time() - 86400 * 3 );
		$here = $this->job( array( 'scheduled_start_utc' => $day . ' 12:00:00', 'scheduled_tz' => 'UTC' ) );
		$this->job( array( 'scheduled_start_utc' => $day . ' 12:00:00', 'scheduled_tz' => 'UTC', 'status' => 'cancelled' ) );
		$this->job( array( 'scheduled_start_utc' => $day . ' 12:00:00', 'scheduled_tz' => 'UTC', 'customer_address' => 'not placed' ) );
		$done = $this->job( array( 'worker_done_at' => $day . ' 12:00:00', 'customer_address' => self::THERE ) );
		$this->job( array( 'scheduled_start_utc' => gmdate( 'Y-m-d', time() - 86400 * 9 ) . ' 12:00:00', 'scheduled_tz' => 'UTC' ) );
		$ids = function ( ?array $rows ) { $ids = array_map( 'intval', array_column( (array) $rows, 'id' ) ); sort( $ids ); return $ids; };
		$pts = array( array( self::LAT, self::LNG ) );
		$this->assertSame( array( $here ), $ids( ZJOB_Installs::rows_on( $day, $pts, 100 ) ) );
		$this->assertSame( array( $here, $done ), $ids( ZJOB_Installs::rows_on( $day, $pts, 1000 ) ) );
		$box = array( self::LAT - 0.001, self::LAT + 0.001, self::LNG - 0.001, self::LNG + 0.001 );
		$this->assertCount( 2, self::call( 'ZJOB_Installs', 'jobs_in', $box ), 'by the number of the house; a cancelled job is none' );
		$mine  = $this->photo( 5, array( 'gps_lat' => self::LAT, 'gps_lng' => self::LNG ) );
		$other = $this->photo( 6, array( 'gps_lat' => self::LAT, 'gps_lng' => self::LNG ) );
		$this->assertCount( 1, (array) ZJOB_Installs::own_photo_points( 5, array( $mine, $other ), self::utc( 86400 * 16 ), self::utc( 86400 * 14 ) ) );
		$this->assertCount( 0, (array) ZJOB_Installs::own_photo_points( 5, array( $mine ), self::utc( 86400 * 2 ), self::utc() ) );
	}

	/** A photo's estimate number is read from its reference, which may hold hyphens of its own. */
	public function test_photos_of_estimates_get_their_place(): void {
		$this->needs_server( 'SUBSTRING_INDEX()' );
		$b    = 'Zjob_Geo_Backfill';
		$make = function ( string $ref, array $more = array() ) { return $this->photo( 5, $more + array( 'source_app' => 'estimate-creator', 'source_ref' => $ref ) ); };
		$one  = $make( 'est-1001-1' );
		$two  = $make( 'est-1001-2' );
		$make( 'est-A-7-10' );
		$has  = $make( 'est-1001-3', array( 'gps_lat' => 1.5, 'gps_lng' => 1.5 ) );
		$this->assertSame( 2, $b::pending() );
		$this->assertSame( array( '1001', 'A-7' ), array_map( 'strval', self::call( $b, 'pending_numbers', 10 ) ) );
		$this->assertSame( 2, self::call( $b, 'stamp', '1001', self::LAT, self::LNG ) );
		$this->assertSame( 1, $b::pending() );
		$lat = 'SELECT gps_lat FROM ' . self::t( 'zdz_user_media' ) . ' WHERE id = %d';
		$this->assertEqualsWithDelta( self::LAT, (float) $this->value( $lat, $one ), 0.000001 );
		$this->assertEqualsWithDelta( self::LAT, (float) $this->value( $lat, $two ), 0.000001 );
		$this->assertEqualsWithDelta( 1.5, (float) $this->value( $lat, $has ), 0.000001, 'a place that was recorded stays' );
	}
}
