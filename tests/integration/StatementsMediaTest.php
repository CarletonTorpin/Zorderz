<?php
/**
 * Media's statements: the queue of photos to be read and what a reading led to, the lists with their filters, a photo
 * moved to somebody else, and drawings two people save at once.
 *
 * @package Zorderz\Tests
 */

final class StatementsMediaTest extends ZDZ_Database_Case {

	/** The reader's table is made on an administrator's screen: before the tests, not in one's transaction. */
	public static function wpSetUpBeforeClass(): void {
		ZML_See::ensure_table();
	}

	public function set_up() {
		parent::set_up();
		add_filter( 'zdz_see_act', '__return_null' ); // an app that keeps the logs is here
		update_option( ZML_See::USES_OPTION, array( 'sign' => 'on', 'product' => 'watch' ) );
	}

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $ago );
	}

	private function photo( int $uid, array $more = array() ): int {
		return $this->put( 'zdz_user_media', $more + array( 'user_id' => $uid, 'media_type' => 'photo', 'filename' => 'a.jpg', 'file_url' => 'https://example.com/a.jpg', 'source_app' => 'zdz-camera', 'privacy' => 'private', 'created_at' => self::utc( 60 ), 'updated_at' => self::utc( 60 ) ) );
	}

	/** A reading, as the pass writes one. */
	private function reading( int $att, array $more = array() ): int {
		return $this->put( ZML_See::TABLE, $more + array( 'media_id' => $att, 'user_id' => 5, 'source' => 'camera', 'queued_at' => ZML_See::stamp( time() - 3600 ), 'read_at' => ZML_See::stamp( time() - 3500 ), 'state' => 'read', 'label' => 'our_sign' ) );
	}

	private function reading_row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZML_See::table() . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/* ── The photo reader ───────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_photo_is_queued_once_and_acted_on_once(): void {
		$uid = $this->person( 'Riley Park' );
		$this->assertTrue( ZML_See::queue( 501, $uid, 'camera', 0, null, true ) );
		$this->assertFalse( ZML_See::queue( 501, $uid, 'camera', 0, null, true ), 'one row a photo' );
		$this->assertSame( array( 'queued' => 1 ), array_filter( ZML_See::states() ) );
		$id = $this->reading( 502 );
		$this->photo( 5, array( 'wp_attachment_id' => 502 ) );
		$this->assertSame( 'none', ZML_See::act( $id, 502, 'sign', array() ) );
		$this->assertSame( '', ZML_See::act( $id, 502, 'sign', array() ), 'claimed once' );
		$this->assertSame( array( 'none', 'no_answer' ), array( $this->reading_row( $id )['acted'], $this->reading_row( $id )['acted_why'] ) );
		$this->assertSame( 1, ZML_See::acted_counts( 7 )['none'] );
		ZML_See::drop_waiting();
		$this->assertSame( array( 'read' => 1, 'dropped' => 1 ), array_intersect_key( ZML_See::states(), array( 'read' => 1, 'dropped' => 1 ) ) );
		ZML_See::forget_photo( 501 );
		$this->assertSame( 1, ZML_See::row_count() );
	}

	/** Those near the end of their week first, then the newest; what was not claimed yet is acted on from its reading. */
	public function test_which_photos_are_next(): void {
		$old   = array( 'state' => 'queued', 'label' => '', 'read_at' => null, 'on_uses' => 'sign' );
		$a     = $this->reading( 601, $old );
		$b     = $this->reading( 602, $old );
		$tired = $this->reading( 603, array( 'tries' => ZML_See::TRIES ) + $old );
		$young = $this->reading( 604, array( 'queued_at' => ZML_See::stamp() ) + $old );
		$when  = function ( int $days ) { return ( new DateTime( (string) current_time( 'mysql' ) ) )->modify( "-{$days} hours" )->format( 'Y-m-d H:i:s' ); };
		$this->photo( 5, array( 'wp_attachment_id' => 601, 'created_at' => $when( 156 ) ) ); // six and a half days
		$this->photo( 5, array( 'wp_attachment_id' => 602, 'created_at' => $when( 24 ) ) );
		$this->assertSame( array( $a ), array_map( 'intval', array_column( self::call( 'ZML_See', 'near_limit', 5 ), 'id' ) ) );
		$this->assertSame( array( $a, $b ), array_map( 'intval', array_column( self::call( 'ZML_See', 'next_photos' ), 'id' ) ), "not {$tired} and not {$young}" );
		$kept = $this->reading( 605, array( 'on_uses' => 'sign' ) );
		$this->reading( 606, array( 'on_uses' => 'sign', 'verdict' => 'wrong' ) );
		$this->reading( 607, array( 'on_uses' => '' ) );
		$did = array();
		$this->assertSame( 0, ZML_See::act_read( $did ) );
		$this->assertSame( array( 1, 'none' ), array( $did['acted'], $this->reading_row( $kept )['acted'] ) );
	}

	/** Pressed twice in one second, a mark is made both times: a server counts no changed row the second time. */
	public function test_right_and_wrong(): void {
		$ids = array( $this->reading( 701 ), $this->reading( 702 ), $this->reading( 703 ) );
		foreach ( $ids as $id ) {
			$this->assertTrue( ZML_See::mark( $id, 'wrong' ) );
			$this->assertTrue( ZML_See::mark( $id, 'wrong' ) );
		}
		$this->assertFalse( ZML_See::mark( $this->reading( 704, array( 'state' => 'queued' ) ), 'wrong' ) );
		$this->assertFalse( ZML_See::mark( 999999, 'wrong' ) );
		$c = ZML_See::counts( 7 );
		$this->assertSame( array( 3, 0, 3 ), array( $c['labels']['our_sign'], $c['right'], $c['wrong'] ) );
		$this->assertSame( array( 'sign' ), ZML_See::brake(), 'three wrong in a week' );
		$this->assertSame( array_reverse( $ids ), array_map( 'intval', array_column( ZML_See::latest(), 'id' ) ) );
	}

	public function test_a_log_taken_back(): void {
		$one = $this->photo( 5, array( 'wp_attachment_id' => 801 ) );
		$two = $this->photo( 5, array( 'wp_attachment_id' => 802 ) );
		$a   = $this->reading( 801, array( 'acted' => 'moved' ) );
		$b   = $this->reading( 802, array( 'acted' => 'asked' ) );
		ZML_See::taken_back( $one, 'start' );
		$this->assertSame( 'picked_up', $this->reading_row( $a )['acted'], 'the other half stands' );
		ZML_See::taken_back( $one, 'end' );
		$this->assertSame( 'taken_back', $this->reading_row( $a )['acted'] );
		ZML_See::answered( $two, 'logged', 'person' );
		$this->assertSame( array( 'logged', 'person' ), array( $this->reading_row( $b )['acted'], $this->reading_row( $b )['acted_why'] ) );
		ZML_See::taken_back( $two );
		$this->assertSame( 'taken_back', $this->reading_row( $b )['acted'] );
	}

	/** A person's own photos of the last week, handed on when they ask. */
	public function test_the_catch_up(): void {
		$uid = $this->person( 'Riley Park' );
		$now = (string) current_time( 'mysql' );
		$at  = array( 'gps_lat' => 40.0, 'gps_lng' => -100.0, 'created_at' => $now );
		foreach ( array( 901, 902, 903 ) as $att ) {
			$this->photo( $uid, array( 'wp_attachment_id' => $att ) + $at );
		}
		$this->photo( $uid, array( 'wp_attachment_id' => 904, 'created_at' => $now ) ); // without a place
		$this->photo( $uid + 1, array( 'wp_attachment_id' => 905 ) + $at );
		$read = $this->reading( 902, array( 'user_id' => $uid ) );
		$this->reading( 903, array( 'user_id' => $uid, 'label' => '' ) );
		$r = ZML_See::catch_up( $uid );
		$this->assertSame( array( 1, 1, 1, 3 ), array( $r['queued'], $r['again'], $r['done'], $r['looked'] ) );
		$this->assertSame( 'sign', $this->reading_row( $read )['on_uses'] );
		$this->assertSame( 'wait', ZML_See::catch_up( $uid ) );
	}

	/** Readings made before the product look: found by how their answer begins, whose _ is a letter and not a wildcard. */
	public function test_what_may_be_asked_again(): void {
		$old = function ( int $att, string $why ) { return $this->reading( $att, array( 'label' => 'other', 'product' => '{"form":null,"why":"' . $why . '"}', 'verdict' => 'right', 'verdict_at' => ZML_See::stamp() ) ); };
		$a   = $old( 951, 'hub_old' );
		$old( 952, 'hubXold' );
		$old( 953, 'skipped' );
		$this->assertSame( 1, ZML_Product_Look::askable() );
		$this->assertCount( 2, ZML_Product_Look::rows(), 'one the look skipped is not listed' );
		$this->assertSame( array( 2, 0 ), array( ZML_Product_Look::counts()['asked'], ZML_Product_Look::counts()['drafted'] ) );
		if ( ZML_Product_Look::can_ask() ) { // where the look is set up
			$this->assertSame( 1, ZML_Product_Look::ask() );
			$this->assertSame( array( 'queued', '', null, null ), array( $this->reading_row( $a )['state'], $this->reading_row( $a )['verdict'], $this->reading_row( $a )['verdict_at'], $this->reading_row( $a )['product'] ) );
		}
	}

	/* ── Lists ──────────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_lists_and_their_filters(): void {
		$uid   = $this->person( 'Riley Park' );
		$other = $this->person( 'Jordan Lee' );
		update_user_meta( $uid, ZDZ_Person_Color::META_INITIALS, 'RP' );
		update_user_meta( $other, ZDZ_Person_Color::META_INITIALS, 'JL' );
		ZDZ_Person_Color::flush(); // the badges of the people there now
		$plain = $this->photo( $uid, array( 'created_at' => '2026-03-04 10:00:00', 'captured_at' => '2026-03-02 09:00:00', 'privacy' => 'team', 'gps_lat' => 40.0, 'gps_lng' => -100.0 ) );
		$late  = $this->photo( $uid, array( 'created_at' => '2026-03-03 10:00:00', 'captured_at' => '2026-03-09 10:00:00', 'privacy' => 'team', 'meta_json' => wp_json_encode( array( 'tags' => array( "Back_door 100% \u{1F6AA}", 'x' ) ) ) ) );
		$batch = $this->photo( $other, array( 'created_at' => '2026-03-01 10:00:00', 'privacy' => 'public', 'source_ref' => 'bulk:batch_abc_123:1' ) );
		$near  = $this->photo( $other, array( 'created_at' => '2026-02-01 10:00:00', 'privacy' => 'private', 'source_ref' => 'bulk:batch_abcX123:1' ) );
		$ids   = function ( ?array $page ) { return array_map( 'intval', array_column( (array) $page[0], 'id' ) ); };
		$this->assertSame( array( $late, $plain, $batch, $near ), $ids( zml_plain_page( $uid, 'all', '', 10, 0 ) ), 'by the day taken, unless that is after the day added' );
		list( $rows, $read, $more ) = zml_plain_page( $uid, 'team', 'photo', 2, 1 );
		$this->assertSame( array( array( $plain, $batch ), 2, false ), array( array_map( 'intval', array_column( $rows, 'id' ) ), $read, $more ) );
		$by = function ( array $f, string $scope = 'all' ) use ( $uid, $ids ) { return $ids( zml_filtered_page( $uid, $scope, '', $f, 10, 0 ) ); };
		$this->assertSame( array( $plain ), $by( array( 'when' => '2026-03-02' ) ) );
		$this->assertSame( array( $late ), $by( array( 'tag' => "Back_door 100% \u{1F6AA}" ) ) );
		$this->assertSame( array(), $by( array( 'tag' => 'BackXdoor' ) ) );
		$this->assertSame( array( $batch ), $by( array( 'batch' => 'batch_abc_123' ) ), 'the _ is a letter' );
		$this->assertSame( array( $plain ), $by( array( 'lat' => 40.0001, 'lng' => -100.0 ) ) );
		$this->assertSame( array( $near ), $by( array( 'priv' => true ) ) );
		$this->assertSame( array( $batch, $near ), $by( array( 'who' => 'JL' ) ) );
		$facets = zml_facets( $uid, 'all' );
		$this->assertSame( array( 'RP', 'JL' ), $facets['people'], 'who added last comes first' );
		$this->assertContains( "Back_door 100% \u{1F6AA}", $facets['tags'] );
	}

	/* ── A photo moved, a drawing saved ─────────────────────────────────────────────────────────────────────── */

	/** The details a move was made from must still be there, letter for letter: "a" is not "A". */
	public function test_a_photo_is_moved_to_somebody(): void {
		$boss = $this->person( 'Alex Reed', 'administrator' );
		$from = $this->person( 'Riley Park' );
		$to   = $this->person( 'Jordan Lee', 'administrator' );
		$id   = $this->photo( $from, array( 'meta_json' => '{"tags":["porch \ud83d\udeaa"]}' ) );
		$none = $this->photo( $from );
		foreach ( array( $id, $none ) as $m ) {
			$r = ZDZ_User_Media::reassign_owner( $m, $to, $boss, 'their job' );
			$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
			$this->assertSame( array( $to, $from, true ), array( (int) $r['user_id'], (int) $r['uploaded_by'], $r['moved'] ) );
		}
		$this->assertStringContainsString( 'porch', (string) $this->value( 'SELECT meta_json FROM ' . self::t( 'zdz_user_media' ) . ' WHERE id = %d', $id ) );
		$t = self::t( 'zdz_user_media' );
		$this->assertSame( '0', $this->value( "SELECT COUNT(*) FROM {$t} WHERE id = %d AND BINARY filename = %s", $id, 'A.JPG' ) );
		$this->assertSame( '1', $this->value( "SELECT COUNT(*) FROM {$t} WHERE id = %d AND filename = %s", $id, 'A.JPG' ), 'without BINARY either size is the same' );
	}

	public function test_two_people_draw_on_one_photo(): void {
		$a    = $this->person( 'Alex Reed', 'administrator' );
		$b    = $this->person( 'Jordan Lee', 'administrator' );
		$id   = $this->photo( $a, array( 'privacy' => 'team' ) );
		$line = function ( string $sid ) { return array( array( 'id' => $sid, 'c' => ZDZ_Media_Marks::PENS[0], 's' => 2, 'p' => array( 10, 10, 20, 20 ) ) ); };
		foreach ( array( array( $a, 'aaaaaa' ), array( $b, 'bbbbbb' ) ) as $who ) {
			$r = ZDZ_User_Media::save_layer( $id, $who[0], $line( $who[1] ), 0, '', 'team' );
			$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		}
		$json = (string) $this->value( 'SELECT marks_json FROM ' . self::t( 'zdz_user_media' ) . ' WHERE id = %d', $id );
		$this->assertStringContainsString( 'aaaaaa', $json );
		$this->assertStringContainsString( 'bbbbbb', $json, 'the second is put on top of the first' );
		$this->assertIsArray( ZDZ_User_Media::share_layer( $id, $a, 'private', array() ) );
		$n = ZDZ_User_Media::marks_for_ids( array( $id ), $b );
		$this->assertSame( 1, (int) array_values( (array) $n[ $id ] )[0], 'the one kept private is not counted for somebody else' );
	}

	/* ── 3D: rows found by their reference, options by their name ───────────────────────────────────────────── */

	public function test_the_3d_index(): void {
		add_option( 'zml_3d_test_one', array( 'k' => 1 ), '', false );
		add_option( 'zml_3dXtest_two', array( 'k' => 2 ), '', false );
		add_option( 'zml_3d_test_three', array( 'k' => "\u{1F6AA}" ), '', false );
		$rows = self::call( 'ZML_3D', 'rows', 'zml_3d_test_', 10 );
		$this->assertSame( array( 'zml_3d_test_one', 'zml_3d_test_three' ), array_column( $rows, 'name' ), 'the _ is a letter' );
		$this->assertSame( array( 'k' => "\u{1F6AA}" ), $rows[1]['value'] );
		$this->assertCount( 1, self::call( 'ZML_3D', 'rows', 'zml_3d_test_', 10, $rows[0]['id'] ) );
		$this->assertSame( array( 'k' => 1 ), self::call( 'ZML_3D', 'row_value', 'zml_3d_test_one' ) );
		$this->assertNull( self::call( 'ZML_3D', 'row_value', 'zml_3d_test_none' ) );
	}

	/* ── Names from a list ────────────────────────────────────────────────────────────────────────────────── */

	/** A look with two kinds, and photos under these paths: their attachment ids. */
	private function named_photos( array $paths ): array {
		update_option( ZML_Photo_Look_Pack::OPTION, array( 'label' => 'Planters', 'tag' => 'planter', 'kinds' => array( array( 'key' => 'porch' ), array( 'key' => 'top_rail' ) ) ) );
		$ids = array();
		foreach ( $paths as $p ) {
			$id = self::factory()->attachment->create( array( 'post_date' => '2026-03-05 10:00:00' ) );
			update_post_meta( $id, '_wp_attached_file', $p );
			$this->photo( 5, array( 'wp_attachment_id' => $id, 'meta_json' => '{}' ) );
			$ids[] = $id;
		}
		return $ids;
	}

	public function test_names_from_a_list_go_on_the_photos_and_off_again(): void {
		global $wpdb;
		list( $a, $b, $c, $d ) = $this->named_photos( array( '2026/03/a.jpg', '2026/03/b-scaled.jpg', '2026/03/c.jpg', '2026/03/d.jpg' ) );
		$read = $this->reading( $b, array( 'label' => 'other', 'product' => '{"form":{"main_kind":"top_rail","kinds_seen":[],"count":1},"why":"read","ver":"look1+768+aa"}' ) );
		$mine = $this->reading( $c, array( 'label' => 'other', 'product' => '{"form":null,"why":"busy","ver":""}', 'product_label' => '{"main_kind":"top_rail","count":1,"answers":[],"kinds_also":[],"how":"changed","tags":[]}' ) );
		ZML_Photo_Names::take( "photo,kind\n2026/03/a.jpg,porch\n2026/03/b.jpg,porch\n2026/03/c.jpg,porch\n2026/03/none.jpg,porch\n", '2026-06-30' );
		$this->assertSame( array( $a, $b ), array_column( ZML_Photo_Names::to_name(), 'att' ) );
		$tags = static function ( int $att ) use ( $wpdb ) { return json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_json FROM {$wpdb->prefix}zdz_user_media WHERE wp_attachment_id = %d", $att ) ), true )['tags'] ?? array(); };
		$put  = ZML_Photo_Names::put( 5 );
		$this->assertSame( array( 'put', 2, 0, false ), array_values( $put ) );
		$this->assertSame( array( array( 'planter', 'planter-porch' ), array( 'planter', 'planter-porch' ), array() ), array( $tags( $a ), $tags( $b ), $tags( $c ) ) );
		$this->assertSame( array( $c, $b, $a ), array_map( 'intval', array_column( ZML_Product_Look::rows(), 'media_id' ) ) );
		$this->assertSame( array( $b, $a ), array_map( 'intval', array_column( ZML_Product_Look::rows( 1, 'porch' ), 'media_id' ) ) );
		$this->assertSame( array( 'porch' => 2, 'top_rail' => 1 ), array_intersect_key( ZML_Product_Look::counts()['kinds'], array( 'porch' => 1, 'top_rail' => 1 ) ) );
		$uid = $this->person( 'Riley Park' );
		$this->assertTrue( ZML_See::queue( $a, $uid, 'camera', 0, null, true ), 'the reader takes over a row that only held a name' );
		$this->assertFalse( ZML_See::queue( $b, $uid, 'camera', 0, null, true ) );
		$this->assertSame( array( 'off', 2, 0, false ), array_values( ZML_Photo_Names::off( 5 ) ) );
		$this->assertSame( array( array(), array() ), array( $tags( $a ), $tags( $b ) ) );
		$this->assertNull( $this->reading_row( $read )['product_label'] );
		$this->assertStringContainsString( '"how":"changed"', $this->reading_row( $mine )['product_label'] );
	}

	public function test_a_corrected_list_replaces_what_a_list_put_on(): void {
		global $wpdb;
		list( $a, $b, $c, $d ) = $this->named_photos( array( '2026/03/a.jpg', '2026/03/b.jpg', '2026/03/c.jpg', '2026/03/d.jpg' ) );
		$tags = static function ( int $att ) use ( $wpdb ) { return json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_json FROM {$wpdb->prefix}zdz_user_media WHERE wp_attachment_id = %d", $att ) ), true )['tags'] ?? array(); };
		$row  = static function ( int $att ) use ( $wpdb ) { return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZML_See::table() . ' WHERE media_id = %d', $att ), ARRAY_A ); };
		ZML_Photo_Names::take( "photo,kind,size\n2026/03/a.jpg,porch,12x36\n2026/03/b.jpg,porch,\n2026/03/c.jpg,porch,\n2026/03/d.jpg,porch,\n", '2026-06-30' );
		$this->assertSame( 4, ZML_Photo_Names::put( 5 )['named'] );
		$this->assertSame( array( 'planter', 'planter-porch', 'planter-12x36' ), $tags( $a ) );
		$this->assertSame( 'look_saved', ZML_Product_Look::press( (int) $row( $c )['id'], 'save', array( 'main_kind' => 'porch', 'count' => '1', 'size' => '12 1/2 x 36' ), 5 ) );
		$first = array( $row( $c ), $row( $d ) );
		ZML_Photo_Names::take( "photo,kind,size\n2026/03/a.jpg,top_rail,15x30\n2026/03/b.jpg,off,\n2026/03/c.jpg,top_rail,\n2026/03/d.jpg,porch,\n", '2026-06-30' );
		$this->assertSame( array( 'new' => 0, 'fix' => 2, 'what' => array( 'the kind' => 1, 'the size' => 1, 'names taken off' => 1 ) ), ZML_Photo_Names::waiting() );
		$this->assertSame( array( 'put', 2, 0, false ), array_values( ZML_Photo_Names::put( 5 ) ) );
		$this->assertSame( array( array( 'planter', 'planter-top-rail', 'planter-15x30' ), array(), array( 'planter', 'planter-porch', 'planter-12-5x36' ), array( 'planter', 'planter-porch' ) ), array_map( $tags, array( $a, $b, $c, $d ) ) );
		$this->assertNull( $row( $b ) );
		$this->assertSame( $first, array( $row( $c ), $row( $d ) ), "a person's word and a name that is right already" );
		$this->assertSame( 0, ZML_Photo_Names::put( 5 )['named'] );
		ZML_Photo_Names::take( "photo,kind\n2026/03/a.jpg,porch\n", '2026-06-30' );
		$this->assertSame( array( 'the kind' => 1 ), ZML_Photo_Names::waiting()['what'], 'a list that has no word on sizes' );
		ZML_Photo_Names::put( 5 );
		$this->assertStringContainsString( '"size":"15x30in"', $row( $a )['product_label'] );
		$wpdb->update( ZML_See::table(), array( 'product_label' => (string) preg_replace( '/"tags":\[[^\]]*\]/', '"tags":null', $row( $a )['product_label'] ) ), array( 'id' => $row( $a )['id'] ) );
		delete_option( ZML_Photo_Names::OPTION );
		$this->assertSame( array( $a ), array_column( ZML_Photo_Names::to_name(), 'att' ), 'cut short, and the list is gone' );
		$this->assertSame( 1, ZML_Photo_Names::put( 5 )['named'] );
		$this->assertSame( array( 'off', 2, 0, false ), array_values( ZML_Photo_Names::off( 5 ) ) );
		$this->assertSame( array( array(), array(), array( 'planter', 'planter-porch', 'planter-12-5x36' ), array() ), array_map( $tags, array( $a, $b, $c, $d ) ) );
	}

	public function test_older_drafts_are_asked_about_again(): void {
		$this->named_photos( array() );
		$draft = static function ( string $ver ) { return '{"form":{"main_kind":"porch","kinds_seen":[],"count":1},"why":"read","ver":"' . $ver . '"}'; };
		$old   = $this->reading( 701, array( 'label' => 'other', 'product' => $draft( 'look1+768+aa' ), 'read_at' => ZML_See::stamp( time() - 9000 ) ) );
		$this->assertSame( 0, ZML_Product_Look::askable() );
		$new = $this->reading( 702, array( 'label' => 'other', 'product' => $draft( 'look1+768+bb+ex4+u2+s10x20' ), 'read_at' => ZML_See::stamp( time() - 5000 ) ) );
		$this->reading( 703, array( 'label' => 'other', 'product' => $draft( 'look1+768+bb+ex4' ), 'read_at' => ZML_See::stamp( time() - 4000 ) ) );
		$this->assertSame( ZML_See::stamp( time() - 5000 ), ZML_Product_Look::better_since() );
		$this->assertSame( 1, ZML_Product_Look::askable() );
		$this->assertSame( 1, ZML_Product_Look::ask() );
		$this->assertSame( array( 'queued', 'read' ), array( $this->reading_row( $old )['state'], $this->reading_row( $new )['state'] ) );
	}

	/** "Shared with me": each photo once, by its newest share that still holds, the newest first; on every database. */
	public function test_what_was_shared_with_somebody(): void {
		ZDZ_Media_Share::ensure_table();
		$me    = $this->person( 'Riley Park' );
		$alex  = $this->person( 'Alex Moore' );
		$sam   = $this->person( 'Sam Lee' );
		$share = function ( int $photo, int $by, int $ago, array $more = array() ) use ( $me ) {
			return $this->put( ZDZ_Media_Share::TABLE, $more + array( 'share_group' => 'g' . $ago, 'media_id' => $photo, 'shared_by' => $by, 'recipient_id' => $me, 'created_at' => gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - $ago ) ) );
		};
		$a = $this->photo( $alex );
		$b = $this->photo( $sam, array( 'media_type' => 'sketch' ) );
		$c = $this->photo( $sam );
		$share( $a, $alex, 500 );
		$share( $a, $sam, 100 );
		$share( $a, $alex, 50, array( 'revoked_at' => current_time( 'mysql' ) ) );
		$share( $a, $alex, 40, array( 'expires_at' => '2020-01-01 00:00:00' ) );
		$share( $b, $sam, 300 );
		$share( $b, $alex, 300, array( 'share_group' => 'later' ) );
		$share( $c, $sam, 10, array( 'recipient_id' => $alex ) );
		$got = static function ( array $f = array() ) use ( $me ) {
			return array_map( static function ( $r ) { return array( (int) $r['id'], $r['shared_by'], $r['share_group'] ); }, ZDZ_User_Media::get_shared_with_me( $me, $f ) );
		};
		$this->assertSame( array( array( $a, $sam, 'g100' ), array( $b, $alex, 'later' ) ), $got() );
		$this->assertSame( array( array( $b, $alex, 'later' ) ), $got( array( 'limit' => 1, 'offset' => 1 ) ) );
		$this->assertSame( array( array( $b, $alex, 'later' ) ), $got( array( 'media_type' => 'sketch' ) ) );
	}
}
