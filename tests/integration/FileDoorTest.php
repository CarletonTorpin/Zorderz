<?php
/**
 * Who may have a stored file: zorderz/inc/class-zdz-file-door.php, and what a receipt's link hands out
 * (ZRCPT_Own_Files), asked of a real WordPress with people, media rows, records, and pages.
 *
 * verdict() asks nothing of the disk, so the files here are names only, but where a test says otherwise.
 *
 * @package Zorderz\Tests
 */

final class FileDoorTest extends ZDZ_Database_Case {

	/** @var array<string,int> */
	private $who = array();

	public function set_up() {
		parent::set_up();
		foreach ( array( 'alex' => 'zdz_sales', 'blake' => 'zdz_sales', 'owner' => 'administrator', 'bare' => 'subscriber', 'device' => 'zdz_general', 'writer' => 'author' ) as $k => $role ) {
			$this->who[ $k ] = self::factory()->user->create( array( 'role' => $role, 'user_login' => $k . 'door' ) );
		}
		ZDZ_User_Media::install();
		ZDZ_File_Door::forget();
		$this->pages( false );
		delete_option( ZDZ_File_Rule::STATE );
		delete_option( ZDZ_File_Door::OPEN );
	}

	public function tear_down() {
		remove_all_filters( 'zdz_visitors_may_see' );
		ZDZ_File_Rule::$ask = null;
		foreach ( array( '.htaccess', '.htaccess.shared' ) as $f ) {   // a test that failed half way leaves nothing for the next one
			$f = wp_get_upload_dir()['basedir'] . '/' . $f;
			if ( is_link( $f ) || is_file( $f ) ) {
				unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a test's own file
			}
		}
		ZDZ_Business_Profile::flush();
		ZDZ_File_Door::forget();
		unset( $_SERVER['QUERY_STRING'], $_GET['zdz_file'] );
		parent::tear_down();
	}

	private function pages( bool $on, string $logo = '' ): void {
		update_option( ZDZ_Business_Profile::OPTION, array( 'web' => array( 'public_pages' => $on ? 'yes' : '' ), 'brand' => array( 'logo' => array( 'wide' => array( 'light' => $logo ) ) ) ) );
		ZDZ_Business_Profile::flush();
	}

	/** WordPress' record of a file, with the sizes it made. */
	private function record( string $rel, string $who, string $status = 'private', array $more = array() ): int {
		$id = (int) self::factory()->attachment->create_object( $rel, (int) ( $more['parent'] ?? 0 ), array( 'post_mime_type' => 'image/jpeg', 'post_status' => $status, 'post_author' => $this->who[ $who ], 'post_date_gmt' => $more['made'] ?? '2026-12-01 10:00:00', 'post_date' => $more['made'] ?? '2026-12-01 10:00:00' ) );
		$stem = preg_replace( '/\.[a-z]+$/i', '', basename( $rel ) );
		wp_update_attachment_metadata( $id, ( $more['meta'] ?? array() ) + array( 'width' => 900, 'height' => 700, 'file' => $rel, 'sizes' => array( 'medium' => array( 'file' => "{$stem}-300x233.jpg", 'width' => 300, 'height' => 233 ) ) ) );
		ZDZ_File_Door::forget();
		return $id;
	}

	private function row( int $record, string $who, string $privacy, string $url = '', array $meta = array() ): int {
		$m = ZDZ_User_Media::save( array( 'user_id' => $this->who[ $who ], 'file_url' => '' !== $url ? $url : wp_get_attachment_url( $record ), 'privacy' => $privacy, 'wp_attachment_id' => $record, 'meta' => $meta ) );
		return (int) $m['id'];
	}

	/** Who of everybody gets the file: 'alex blake owner'. */
	private function gets( string $rel ): string {
		$out = array();
		foreach ( $this->who + array( 'visitor' => 0 ) as $k => $id ) {
			ZDZ_File_Door::forget();
			if ( '' !== ZDZ_File_Door::verdict( $id, $rel ) ) {
				$out[] = $k;
			}
		}
		sort( $out );
		return implode( ' ', $out );
	}

	const STAFF = 'alex blake device owner';
	const ALL   = 'alex bare blake device owner visitor writer';

	public function test_a_file_with_a_row_goes_by_the_photos_own_rule() {
		$private = $this->record( '2026/12/IMG_1.jpg', 'blake' );
		$row     = $this->row( $private, 'blake', 'private' );
		$this->row( $this->record( '2026/12/IMG_2.jpg', 'blake' ), 'blake', 'team' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_1.jpg' ) );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_1-300x233.jpg' ), 'its sizes go with it' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_1-1024x768.jpg' ), 'and a size WordPress has forgotten' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_1.jpg.webp' ), 'and the smaller copy a plugin keeps beside it' );
		$this->assertSame( self::STAFF, $this->gets( '2026/12/IMG_2.jpg' ), 'a team photo: everybody of the business, and never a bare account' );
		ZDZ_Media_Share::ensure_table();
		$GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->prefix . ZDZ_Media_Share::TABLE, array( 'share_group' => 'g', 'media_id' => $row, 'owner_id' => $this->who['blake'], 'shared_by' => $this->who['blake'], 'recipient_id' => $this->who['alex'], 'created_at' => current_time( 'mysql' ) ) );
		$this->assertSame( 'alex blake owner', $this->gets( '2026/12/IMG_1.jpg' ), 'shared with somebody' );
	}

	public function test_a_file_no_app_keeps_a_row_for() {
		$this->record( '2026/12/screen.jpg', 'alex' );
		$this->record( '2026/12/draft.jpg', 'owner', 'inherit' );
		$this->record( '2026/12/own.jpg', 'bare' );
		$this->assertSame( self::STAFF, $this->gets( '2026/12/screen.jpg' ) );
		$this->assertSame( 'alex blake device owner writer', $this->gets( '2026/12/draft.jpg' ), 'an ordinary picture of the library: whoever writes the pages, too' );
		$this->assertSame( 'alex bare blake device owner', $this->gets( '2026/12/own.jpg' ), 'a bare account has its own' );
		$this->assertSame( self::STAFF, $this->gets( '2026/12/nobody-knows-it.jpg' ), 'nothing knows it: the people who use the app' );
		$this->assertSame( $this->gets( '2026/12/nobody-knows-it.jpg' ), $this->gets( '2026/12/not-there-at-all.jpg' ), 'the disk is not asked' );
	}

	public function test_a_row_that_names_a_file_by_its_address_lets_nobody_in() {
		$this->row( $this->record( '2026/12/IMG_3.jpg', 'blake' ), 'blake', 'private' );
		$base = wp_get_upload_dir()['baseurl'];
		$this->row( 0, 'alex', 'team', $base . '/2026/12/IMG_3.jpg' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_3.jpg' ) );
		// Without a record it is all there is: the oldest row speaks, and a later one takes nothing away.
		$this->row( 0, 'blake', 'private', $base . '/2026/12/transcript-1.txt' );
		$this->row( 0, 'alex', 'private', $base . '/2026/12/transcript-1.txt' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/transcript-1.txt' ) );
		$this->assertSame( self::STAFF, $this->gets( '2026/12/transcript-11.txt' ), 'a name that only begins like it is another file' );
	}

	public function test_two_records_of_one_name() {
		$first  = $this->record( '2026/12/image.jpg', 'alex' );
		$this->row( $first, 'alex', 'team' );
		$second = $this->record( '2026/12/image.jpg', 'blake' );
		$this->row( $second, 'blake', 'private' );
		$this->assertSame( array( $second ), ZDZ_File_Door::records( '2026/12/image.jpg' ), 'the later one speaks for what lies there' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/image.jpg' ) );
	}

	public function test_twin_names_are_two_files() {
		$this->row( $this->record( '2026/12/IMG_4.jpg', 'alex' ), 'alex', 'team' );
		$this->row( $this->record( '2026/12/IMG_4.jpeg', 'blake' ), 'blake', 'private' );
		$this->row( $this->record( '2026/12/IMG_44.jpg', 'blake' ), 'blake', 'private' );
		$this->row( $this->record( '2026/11/IMG_4.jpg', 'blake' ), 'blake', 'private' );
		$this->assertSame( self::STAFF, $this->gets( '2026/12/IMG_4.jpg' ) );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_4.jpeg' ) );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_44.jpg' ) );
		$this->assertSame( 'blake owner', $this->gets( '2026/11/IMG_4.jpg' ) );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_4-999x999.jpeg' ), 'a copy goes with its own ending' );
	}

	public function test_a_turned_photo_and_the_one_before_it() {
		$id = $this->record( '2026/12/IMG_5-e1700000000000.jpg', 'blake' );
		update_post_meta( $id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => 'IMG_5.jpg' ) ) );
		$this->row( $id, 'blake', 'private' );
		$big = $this->record( '2026/12/IMG_6-scaled.jpg', 'blake', 'private', array( 'meta' => array( 'original_image' => 'IMG_6.jpg' ) ) );
		$this->row( $big, 'blake', 'private' );
		foreach ( array( 'IMG_5.jpg', 'IMG_5-e1700000000000.jpg', 'IMG_6.jpg', 'IMG_6-scaled.jpg' ) as $f ) {
			$this->assertSame( 'blake owner', $this->gets( "2026/12/$f" ), $f );
		}
	}

	public function test_the_still_of_a_clip_goes_by_its_clip() {
		$still = $this->record( '2026/12/still.jpg', 'alex' );
		$clip  = $this->record( '2026/12/clip.mp4', 'blake' );
		$this->row( $clip, 'blake', 'private', '', array( 'poster_attachment_id' => $still ) );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/still.jpg' ) );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/still-300x233.jpg' ) );
	}

	public function test_what_a_published_page_shows_goes_on_for_visitors() {
		$base = wp_get_upload_dir()['baseurl'];
		$page = static function ( array $a ) { return self::factory()->post->create( $a + array( 'post_type' => 'page', 'post_status' => 'publish' ) ); };
		foreach ( array( 'text', 'meta', 'main', 'gallery', 'child', 'block', 'draft', 'locked', 'elsewhere', 'team' ) as $n ) {
			$ids[ $n ] = $this->record( "2026/12/$n.jpg", 'owner', 'inherit' );
		}
		$page( array( 'post_content' => '<img src="' . $base . '/2026/12/text-300x233.jpg">' ) );
		add_post_meta( $page( array() ), '_builder_data', wp_slash( wp_json_encode( array( 'image' => $base . '/2026/12/meta.jpg' ) ) ) );
		add_post_meta( $page( array() ), '_thumbnail_id', $ids['main'] );
		$page( array( 'post_content' => '[gallery ids="7,' . $ids['gallery'] . '"]' ) );
		wp_update_post( array( 'ID' => $ids['child'], 'post_parent' => $page( array() ) ) );
		$page( array( 'post_type' => 'wp_block', 'post_content' => '<img src="/wp-content/uploads/2026/12/block.jpg">' ) );
		$page( array( 'post_status' => 'draft', 'post_content' => $base . '/2026/12/draft.jpg' ) );
		$page( array( 'post_password' => 'opensesame', 'post_content' => $base . '/2026/12/locked.jpg' ) );
		$page( array( 'post_content' => 'https://www.elsewhere.example/wp-content/uploads/2026/12/elsewhere.jpg' ) );
		$page( array( 'post_content' => $base . '/2026/12/textile.jpg' ) );
		$this->assertStringNotContainsString( 'visitor', $this->gets( '2026/12/text.jpg' ), 'visitors see the sign-in page and no page: no picture either' );
		$this->pages( true );
		foreach ( array( 'text', 'meta', 'main', 'gallery', 'child', 'block' ) as $n ) {
			$this->assertSame( self::ALL, $this->gets( "2026/12/$n.jpg" ), $n );
		}
		$this->assertSame( self::ALL, $this->gets( '2026/12/text-768x500.jpg' ), 'any size: the browser picks one' );
		foreach ( array( 'draft', 'locked', 'elsewhere', 'team', 'tex' ) as $n ) {
			$this->assertStringNotContainsString( 'visitor', $this->gets( "2026/12/$n.jpg" ), $n );
		}
	}

	/** Published pages that show a picture, one for each way of naming it. @return int[] */
	private function published( int $record, string $url, int $by, array $more = array() ): array {
		$page = static function ( array $a ) use ( $by, $more ) { return self::factory()->post->create( $more + $a + array( 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => $by ) ); };
		$ids  = array( 'words' => $page( array( 'post_content' => '<!-- ' . $url . ' -->' ) ), 'number' => $page( array( 'post_content' => '[gallery ids="' . $record . '"]' ) ), 'main' => $page( array( 'post_content' => 'x' ) ), 'field' => $page( array( 'post_content' => 'x' ) ), 'pattern' => $page( array( 'post_type' => 'wp_block', 'post_content' => $url ) ) );
		add_post_meta( $ids['main'], '_thumbnail_id', $record );
		add_post_meta( $ids['field'], 'picture', $url );
		return $ids;
	}

	public function test_a_page_opens_only_what_its_writer_may_have() {
		$this->pages( true );
		$base    = wp_get_upload_dir()['baseurl'];
		$private = $this->record( '2026/12/IMG_P.jpg', 'blake' );
		$team    = $this->record( '2026/12/IMG_T.jpg', 'blake' );
		$plain   = $this->record( '2026/12/lamp.jpg', 'owner', 'inherit' );
		$this->row( $private, 'blake', 'private' );
		$this->row( $team, 'blake', 'team' );
		$only = function ( string $rel, int $record, string $by ) use ( $base ): array {
			$out = array();
			foreach ( $this->published( $record, $base . '/' . $rel, $this->who[ $by ] ) as $how => $id ) {
				wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
				$ids[ $how ] = $id;
			}
			foreach ( $ids as $how => $id ) {
				wp_publish_post( $id );
				$out[ $how ] = false !== strpos( $this->gets( $rel ), 'visitor' );
				wp_delete_post( $id, true );
			}
			return $out;
		};
		$all  = array_fill_keys( array( 'words', 'number', 'main', 'field', 'pattern' ), true );
		$none = array_fill_keys( array_keys( $all ), false );
		$this->assertTrue( user_can( $this->who['writer'], 'publish_posts' ) );
		$this->assertSame( $none, $only( '2026/12/IMG_P.jpg', $private, 'writer' ), 'whoever may publish a post opens no colleague\'s photo by naming it' );
		$this->assertSame( $none, $only( '2026/12/IMG_T.jpg', $team, 'writer' ), 'nor the team\'s, when he is nobody of the team' );
		$this->assertSame( $all, $only( '2026/12/lamp.jpg', $plain, 'writer' ), 'an ordinary picture of the library goes on' );
		$this->assertSame( $all, $only( '2026/12/IMG_P.jpg', $private, 'owner' ), 'whoever runs the website decides' );
		$this->assertSame( $all, $only( '2026/12/IMG_P.jpg', $private, 'blake' ), 'and so does the person whose photo it is' );
		$this->assertSame( $all, $only( '2026/12/IMG_T.jpg', $team, 'bare' ), 'a page that somebody else published for its writer: the team\'s photo' );
		$this->assertSame( $none, $only( '2026/12/IMG_P.jpg', $private, 'bare' ), 'and not one that is private to a person' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_P.jpg' ) );
	}

	public function test_what_the_site_shows_outside_its_pages_goes_on() {
		$base = wp_get_upload_dir()['baseurl'];
		$see  = function ( string $n ): bool { return false !== strpos( $this->gets( "2026/12/$n.jpg" ), 'visitor' ); };
		foreach ( array( 'css', 'menu', 'part', 'widget', 'film', 'builder', "K\u{fc}che", 'service', 'style', 'else' ) as $n ) {
			$ids[ $n ] = $this->record( "2026/12/$n.jpg", 'owner', 'inherit' );
			$this->assertFalse( $see( $n ), $n );
		}
		$this->pages( true );
		$page = function ( array $a ) { return self::factory()->post->create( $a + array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $this->who['owner'] ) ); };
		$page( array( 'post_type' => 'custom_css', 'post_content' => 'body{background:url(' . $base . '/2026/12/css.jpg)}' ) );
		add_post_meta( $page( array( 'post_type' => 'nav_menu_item' ) ), '_menu_item_url', $base . '/2026/12/menu.jpg' );
		$page( array( 'post_type' => 'wp_template_part', 'post_content' => '<img src="' . $base . '/2026/12/part.jpg">' ) );
		update_option( 'widget_media_gallery', array( 2 => array( 'ids' => array( $ids['widget'] ) ), '_multiwidget' => 1 ) );
		update_option( 'widget_media_video', array( 2 => array( 'url' => $base . '/2026/12/film.jpg' ) ) );
		$page( array( 'post_content' => '[vc_single_image image="' . $ids['builder'] . '" size="large"]' ) );
		add_post_meta( $page( array() ), '_builder_data', wp_slash( (string) wp_json_encode( array( 'url' => $base . "/2026/12/K\u{fc}che-300x233.jpg" ) ) ) );
		add_post_meta( $page( array() ), '_styled', '<div style="background-image: url(&quot;' . $base . '/2026/12/style.jpg&quot;)">' );
		$here = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$page( array( 'post_content' => 'https://i0.example.net/' . $here . ZDZ_File_Door::base_path() . '/2026/12/service.jpg?resize=300 https://else.example/blog' . ZDZ_File_Door::base_path() . '/2026/12/else.jpg' ) );
		foreach ( array( 'css', 'menu', 'part', 'widget', 'film', 'builder', "K\u{fc}che", 'service', 'style' ) as $n ) {
			$this->assertTrue( $see( $n ), $n );
		}
		$this->assertFalse( $see( 'else' ), 'another site\'s picture under the same path is not this one' );
	}

	public function test_a_second_record_that_a_plugin_made_opens_nothing_and_closes_nothing() {
		$rel   = '2026/12/IMG_9.jpg';
		$first = $this->record( $rel, 'blake' );
		$this->row( $first, 'blake', 'private' );
		$copy = $this->record( $rel, 'owner', 'inherit' );   // one for every language, of the very same file
		$this->assertSame( array( $copy, $first ), ZDZ_File_Door::records( $rel ) );
		$this->assertSame( 'blake owner', $this->gets( $rel ), 'the photo\'s own rule holds' );
		$this->pages( true );
		add_post_meta( self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $this->who['owner'] ) ), '_thumbnail_id', $first );
		$this->assertSame( self::ALL, $this->gets( $rel ), 'the main picture of a page, by the first record' );
		$id = $this->receipt( '' );
		update_post_meta( $id, ZRCPT_Own_Files::FILES, array( $rel => array( $first, '2026-12-01 10:00:00' ) ) );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, $rel ), 'and a receipt made before the plugin came keeps its photo' );
	}

	public function test_a_row_whose_record_is_gone_still_keeps_people_out() {
		$id = $this->record( '2026/12/IMG_10.jpg', 'blake' );
		$this->row( $id, 'blake', 'private' );
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->posts, array( 'ID' => $id ) );
		clean_post_cache( $id );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_10.jpg' ) );
	}

	public function test_a_receipt_is_no_page_of_the_website() {
		$this->pages( true );
		$this->row( $this->record( '2026/12/IMG_7.jpg', 'blake' ), 'blake', 'private' );
		$url = wp_get_upload_dir()['baseurl'] . '/2026/12/IMG_7.jpg';
		$id  = self::factory()->post->create( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'post_status' => 'publish', 'post_content' => $url ) );
		update_post_meta( $id, '_receipt_html', '<img src="' . $url . '">' );
		$this->assertSame( 'blake owner', $this->gets( '2026/12/IMG_7.jpg' ) );
	}

	public function test_logos_and_the_owners_list_are_everybodys() {
		$base = wp_get_upload_dir()['baseurl'];
		$this->pages( false, $base . '/brand/logo.png' );
		$this->assertSame( self::ALL, $this->gets( 'brand/logo.png' ), 'also in a folder of its own' );
		$this->assertSame( '', $this->gets( 'brand/other.png' ), 'where nothing else opens' );
		$icon = $this->record( '2026/12/icon.png', 'owner', 'inherit' );
		update_option( 'site_icon', $icon );
		$this->assertSame( self::ALL, $this->gets( '2026/12/icon.png' ) );
		$this->record( '2026/12/news.jpg', 'owner', 'inherit' );
		update_option( ZDZ_File_Door::OPEN, array( '2026/12/news.jpg' ) );
		$this->assertSame( self::ALL, $this->gets( '2026/12/news-300x233.jpg' ) );
	}

	public function test_what_an_app_hands_out_itself_opens_for_nobody_here() {
		$chat = $this->record( '2026/12/' . str_repeat( 'ab', 16 ) . '.jpg', 'alex' );
		update_post_meta( $chat, '_zim_chat_attachment', '1' );
		$this->assertSame( '', $this->gets( '2026/12/' . str_repeat( 'ab', 16 ) . '.jpg' ) );
		$doc = $this->record( '2026/12/prices.pdf', 'owner' );
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'zkv_documents', array( 'uploaded_by' => $this->who['owner'], 'title' => 'Prices', 'slug' => 'prices-door', 'attachment_id' => $doc, 'file_url' => '/srv/wp-content/uploads/2026/12/prices.pdf', 'original_name' => 'prices.pdf', 'mime_type' => 'application/pdf' ) );
		$this->assertSame( '', $this->gets( '2026/12/prices.pdf' ) );
		foreach ( array( 'zkv-vault/a.pdf', 'zorderz-forms/a.pdf', '2026/12/run.php', '2026/12/run.phtml', '2026/12/.htaccess', '../wp-config.php', '2026/12/../../../wp-config.php', '2026/12/a.unknownkind', '' ) as $f ) {
			$this->assertSame( '', $this->gets( $f ), $f );
		}
	}

	public function test_an_account_in_privacy_view_has_what_visitors_have() {
		$this->row( $this->record( '2026/12/IMG_8.jpg', 'alex' ), 'alex', 'team' );
		$this->assertStringContainsString( 'alex', $this->gets( '2026/12/IMG_8.jpg' ) );
		update_user_meta( $this->who['alex'], ZDZ_Privacy_View::META, '1' );
		$this->assertTrue( ZDZ_Privacy_View::is_on( $this->who['alex'] ) );
		$this->assertStringNotContainsString( 'alex', $this->gets( '2026/12/IMG_8.jpg' ) );
		$this->assertTrue( ZDZ_Privacy_View::front_allowed( '/', array( 'zdz_file' ), '/' ) );
		$this->assertFalse( ZDZ_Privacy_View::front_allowed( '/', array( 'zdz_file', 'x' ), '/' ) );
	}

	/* ================================================================== a receipt's own files */

	private function receipt( string $html, string $saved = '2026-12-10 10:00:00' ): int {
		$id = self::factory()->post->create( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'post_status' => 'publish' ) );
		update_post_meta( $id, '_receipt_html', wp_slash( $html ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_modified_gmt' => $saved, 'post_modified' => $saved ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		return $id;
	}

	public function test_a_receipt_gives_the_files_that_were_put_on_it() {
		$base = wp_get_upload_dir()['baseurl'];
		$mine = $this->record( '2026/12/IMG_A.jpg', 'alex' );
		$this->row( $this->record( '2026/12/IMG_B.jpg', 'blake' ), 'blake', 'private' );
		$this->record( '2026/12/paper.pdf', 'alex' );
		$id = $this->receipt( '<h1>' . $base . '/2026/12/IMG_B.jpg</h1><img src="' . $base . '/2026/12/IMG_A.jpg">' );
		wp_set_current_user( $this->who['alex'] );
		ZRCPT_Own_Files::put( $id, array( $base . '/2026/12/IMG_A.jpg' ), $base . '/2026/12/IMG_B.jpg' );
		wp_set_current_user( 0 );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_A.jpg' ) );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_A-300x233.jpg' ), 'and its sizes' );
		$this->assertFalse( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_B.jpg' ), 'a colleague\'s private photo, typed as the invoice\'s link or into the words' );
		wp_set_current_user( $this->who['blake'] );
		ZRCPT_Own_Files::put( $id, array( $base . '/2026/12/IMG_A.jpg' ), $base . '/2026/12/paper.pdf' );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, '2026/12/paper.pdf' ), 'an invoice that is a file of this site, by somebody who may open it' );
		// Deleted, and its name given to a colleague's upload.
		wp_delete_attachment( $mine, true );
		$this->record( '2026/12/IMG_A.jpg', 'blake', 'private', array( 'made' => '2026-12-20 10:00:00' ) );
		$this->assertFalse( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_A.jpg' ) );
	}

	public function test_nobody_puts_a_photo_on_a_receipt_that_he_may_not_see() {
		$base = wp_get_upload_dir()['baseurl'];
		$this->row( $this->record( '2026/12/IMG_F.jpg', 'blake' ), 'blake', 'private' );
		$this->row( $this->record( '2026/12/IMG_G.jpg', 'blake' ), 'blake', 'team' );
		$two = array( $base . '/2026/12/IMG_F.jpg', $base . '/2026/12/IMG_G.jpg' );
		$had = $this->receipt( '' );
		update_post_meta( $had, ZRCPT_Own_Files::FILES, array( '2026/12/IMG_F.jpg' => array( ZDZ_File_Door::records( '2026/12/IMG_F.jpg' )[0], '' ) ) );
		wp_set_current_user( $this->who['alex'] );
		$this->assertSame( 0, ZRCPT_Own_Files::not_theirs( $two, array() ), 'without the rule: as it was' );
		update_option( ZDZ_File_Rule::STATE, array( 'on' => true ) );
		$this->assertSame( 1, ZRCPT_Own_Files::not_theirs( $two, array() ), 'a colleague\'s private photo, by its number' );
		$this->assertSame( 0, ZRCPT_Own_Files::not_theirs( $two, array( $had ) ), 'it is on this job\'s receipt already: whoever makes it again keeps it' );
		foreach ( array( 'blake', 'owner' ) as $who ) {
			wp_set_current_user( $this->who[ $who ] );
			$this->assertSame( 0, ZRCPT_Own_Files::not_theirs( $two, array() ), $who );
		}
	}

	public function test_on_a_site_the_business_moved_to_a_photo_is_known_by_the_second_it_was_made() {
		$this->record( '2026/12/IMG_C.jpg', 'alex', 'private', array( 'made' => '2026-12-05 08:09:10' ) );
		$id = $this->receipt( '' );
		update_post_meta( $id, ZRCPT_Own_Files::FILES, array( '2026/12/IMG_C.jpg' => array( 999999, '2026-12-05 08:09:10' ) ) );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_C.jpg' ) );
		update_post_meta( $id, ZRCPT_Own_Files::FILES, array( '2026/12/IMG_C.jpg' => array( 999999, '2026-12-05 08:09:11' ) ) );
		$this->assertFalse( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_C.jpg' ) );
	}

	public function test_a_receipt_from_before_there_was_a_list() {
		$base = wp_get_upload_dir()['baseurl'];
		$this->record( '2026/12/IMG_D.jpg', 'alex' );
		$this->record( '2026/12/IMG_E.jpg', 'blake', 'private', array( 'made' => '2026-12-11 10:00:00' ) );
		$random = '2026/12/zdz-' . str_repeat( '0f', 16 ) . '.jpg';
		$this->record( $random, 'alex', 'private', array( 'made' => '2026-12-12 10:00:00' ) );
		$id = $this->receipt( '<p>see ' . $base . '/2026/12/typed.jpg</p><img src="' . $base . '/2026/12/IMG_D.jpg"><img src="' . $base . '/2026/12/IMG_E.jpg"><img src="https://old-cdn.example/wp-content/uploads/' . $random . '">' );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_D.jpg' ) );
		$this->assertFalse( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_E.jpg' ), 'its record was made after the receipt: another file' );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, $random ), 'a random name never comes twice' );
		// "Quick Edit" does not move the day.
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Another title' ) );
		$this->assertSame( '2026-12-10 10:00:00', get_post_meta( $id, ZRCPT_Own_Files::MADE, true ) );
		$this->assertFalse( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_E.jpg' ) );
		update_option( ZDZ_File_Rule::STATE, array( 'on' => true ) );
		$this->assertTrue( ZRCPT_Own_Files::may_give( $id, '2026/12/IMG_D.jpg' ) );
		$this->assertFalse( ZRCPT_Own_Files::may_give( $id, '2026/12/typed.jpg' ), 'with the rule on, an address in the words is none of its pictures' );
	}

	public function test_with_the_rule_on_every_picture_of_a_receipt_goes_by_its_link() {
		$up = wp_upload_dir();
		wp_mkdir_p( $up['path'] );
		$rel = trim( $up['subdir'], '/' ) . '/IMG_door_test.jpg';
		file_put_contents( $up['basedir'] . '/' . $rel, 'JPEG' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a test's own file
		$id  = $this->receipt( '<div class="gallery"><img src="' . $up['baseurl'] . '/' . $rel . '"></div>' );
		$own = ZRCPT_Receipt::receipt_share_url( $id );
		$R   = ZRCPT_Receipt::get_instance();
		$raw = get_post_meta( $id, '_receipt_html', true );
		$this->assertSame( $raw, $R->receipt_page_photos( $id, $raw ), 'off: nothing is different' );
		$rows = ZRCPT_Own_Files::ready( array() );
		$this->assertTrue( $rows[0]['ok'], $rows[0]['said'] );
		update_option( 'zrcpt_options', array( 'photo_route' => 'off' ) );
		update_option( ZDZ_File_Rule::STATE, array( 'on' => true ) );
		$page = $R->receipt_page_photos( $id, $raw );
		$this->assertMatchesRegularExpression( '#<img src="' . preg_quote( $own, '#' ) . '\?photo=[0-9a-f]{16}-page">#', $page, 'on: by its own link, whatever the setting says' );
		// A receipt that names a CDN the business has no more.
		$cdn = $this->receipt( '<img src="https://old-cdn.example/wp-content/uploads/' . $rel . '">' );
		$all = ZRCPT_Own_Files::check_all();
		$this->assertSame( array( $cdn ), $all['miss'] );
		$this->assertSame( array( 'old-cdn.example' ), $all['hosts'] );
		update_option( 'zrcpt_options', array( 'cdn_base_url' => 'https://old-cdn.example' ) );
		update_option( 'zrcpt_options', array( 'cdn_base_url' => '' ) );
		$this->assertSame( array(), ZRCPT_Own_Files::check_all()['miss'], 'a CDN that was in the settings is remembered' );
		wp_delete_file( $up['basedir'] . '/' . $rel );
		$this->assertSame( 2, count( ZRCPT_Own_Files::check_all()['gone'] ) );
	}

	/* ================================================================== names of their own */

	public function test_a_new_file_gets_letters_of_its_own_while_the_rule_is_on() {
		$dir = wp_upload_dir()['path'];
		wp_mkdir_p( $dir );
		$this->assertSame( 'IMG_1234.jpg', wp_unique_filename( $dir, 'IMG_1234.jpg' ), 'off: as WordPress does it' );
		update_option( ZDZ_File_Rule::STATE, array( 'on' => true ) );
		$a = wp_unique_filename( $dir, 'IMG_1234.jpg' );
		$b = wp_unique_filename( $dir, 'IMG_1234.jpg' );
		$this->assertMatchesRegularExpression( '/^IMG_1234-[bcdfghjkmnpqrstvwxz]{8}\.jpg$/', $a );
		$this->assertNotSame( $a, $b );
		$this->assertSame( 'plugin.zip', wp_unique_filename( $dir, 'plugin.zip' ), 'an install reads its zip by its name' );
		$this->assertSame( str_repeat( 'ab', 16 ) . '.jpg', wp_unique_filename( $dir, str_repeat( 'ab', 16 ) . '.jpg' ), 'a random name is one of its own' );
		$this->assertSame( 'a.pdf', wp_unique_filename( WP_CONTENT_DIR . '/uploads/zkv-vault', 'a.pdf' ), 'a folder of an app' );
		$this->assertSame( 'mine.jpg', wp_unique_filename( $dir, 'x.jpg', static function () { return 'mine.jpg'; } ), 'an app names it itself' );
		file_put_contents( $dir . '/paper-kdxvprwz.pdf', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a test's own file
		$this->assertSame( 'paper-kdxvprwz-pdf.jpg', wp_unique_filename( $dir, 'paper-kdxvprwz-pdf.jpg' ), 'the first page of a paper keeps the paper\'s name' );
		$this->assertMatchesRegularExpression( '/^other-pdf-[a-z]{8}\.jpg$/', wp_unique_filename( $dir, 'other-pdf.jpg' ), 'a file that is only named like one does not' );
		wp_delete_file( $dir . '/paper-kdxvprwz.pdf' );
	}

	/* ================================================================== back to the file after signing in */

	public function test_signing_in_leads_back_to_the_file_and_nowhere_else() {
		$this->assertSame( '', ZDZ_Login_Next::clean( '/wp-content/uploads/2026/12/a.jpg' ), 'without the rule: as it was' );
		update_option( ZDZ_File_Rule::STATE, array( 'on' => true ) );
		$this->assertSame( '/wp-content/uploads/2026/12/a.jpg', ZDZ_Login_Next::clean( '/wp-content/uploads/2026/12/a.jpg' ) );
		$k = '/wp-content/uploads/2026/12/K%C3%BCche%40x.jpg';
		$this->assertSame( $k, ZDZ_Login_Next::clean( $k ) );
		foreach ( array( '/wp-content/uploads/2026/12/../../../x.jpg', '/wp-content/uploads/zkv-vault/a.pdf', '/wp-content/uploads/2026/12/a.php', '//evil.example/wp-content/uploads/2026/12/a.jpg', 'https://evil.example/wp-content/uploads/2026/12/a.jpg', '/wp-content/uploads/2026/12/a.jpg?x=1', '/wp-content/uploads/2026/12/a%0d%0ab.jpg', '/wp-content/plugins/a.jpg' ) as $bad ) {
			$this->assertSame( '', ZDZ_Login_Next::clean( $bad ), $bad );
		}
	}

	/* ================================================================== the rule, looked at */

	/** What the server answers for a file: a function of ( address, file inside uploads ). */
	private function server( callable $says ): string {
		wp_mkdir_p( wp_upload_dir()['path'] );
		ZDZ_File_Rule::$ask = static function ( $url ) use ( $says ) {
			$answer = static function ( int $code, array $head = array(), string $body = '' ) { return array( 'response' => array( 'code' => $code ), 'headers' => $head, 'body' => $body ); };
			if ( false !== strpos( $url, '?zdz_file=' ) ) {
				return $answer( 404, array( 'x-zdz-file' => 'no' ), 'Not found.' );
			}
			$rel = substr( (string) wp_parse_url( $url, PHP_URL_PATH ), strlen( ZDZ_File_Door::base_path() ) + 1 );
			return $says( $rel, $answer, $url );
		};
		return ZDZ_File_Rule::look()['what'];
	}

	public function test_the_look_tells_the_kinds_of_rules_apart() {
		$to   = home_url( '/' ) . '?zdz_file=';
		$file = static function ( string $rel ) { return (string) file_get_contents( wp_get_upload_dir()['basedir'] . '/' . $rel ); }; // phpcs:ignore WordPress.WP.AlternativeFunctions -- a test's own file
		$this->assertSame( 'off', $this->server( static function ( $rel, $a ) use ( $file ) { return $a( 200, array(), $file( $rel ) ); } ) );
		$this->assertFalse( ZDZ_File_Rule::is_on() );
		$this->assertSame( 'unknown', $this->server( static function () { return new WP_Error( 'http', 'no' ); } ) );
		$this->assertFalse( ZDZ_File_Rule::is_on() );
		$this->assertSame( 'on', $this->server( static function ( $rel, $a ) use ( $to ) { return $a( 302, array( 'location' => $to . $rel ) ); } ) );
		$this->assertTrue( ZDZ_File_Rule::is_on() );
		$this->assertSame( 'unknown', $this->server( static function () { return new WP_Error( 'http', 'no' ); } ) );
		$this->assertTrue( ZDZ_File_Rule::is_on(), 'what was known stays known' );
		$this->assertSame( 'permanent', $this->server( static function ( $rel, $a ) use ( $to ) { return $a( 301, array( 'location' => $to . $rel ) ); } ) );
		$this->assertSame( 'refused', $this->server( static function ( $rel, $a ) { return $a( 403 ); } ) );
		$this->assertSame( 'inside', $this->server( static function ( $rel, $a ) { return $a( 404, array( 'x-zdz-file' => 'no' ) ); } ) );
		$this->assertSame( 'elsewhere', $this->server( static function ( $rel, $a ) { return $a( 302, array( 'location' => 'https://www.elsewhere.example/?zdz_file=' . $rel ) ); } ) );
		$this->assertSame( 'part', $this->server( static function ( $rel, $a ) use ( $to, $file ) { return '.jpg' === substr( $rel, -4 ) ? $a( 200, array(), $file( $rel ) ) : $a( 302, array( 'location' => $to . $rel ) ); } ) );
		$this->assertSame( array( 'jpg' ), ZDZ_File_Rule::state()['open'] );
		$this->assertSame( 'off', $this->server( static function ( $rel, $a, $url ) use ( $file ) { return false === strpos( $url, 'https:' ) ? $a( 301, array( 'location' => str_replace( 'http:', 'https:', $url ) ) ) : $a( 200, array(), $file( $rel ) ); } ), 'the site\'s own way to https is no rule' );
		$this->assertFalse( ZDZ_File_Rule::is_on() );
		$this->assertSame( array(), glob( wp_upload_dir()['path'] . '/zorderz-check-*' ), 'nothing is left behind' );
	}

	public function test_a_rule_nobody_told_of_is_noticed() {
		ZDZ_File_Rule::$ask = static function () { return new WP_Error( 'http', 'no' ); };
		delete_transient( ZDZ_File_Rule::PACE );
		wp_clear_scheduled_hook( ZDZ_File_Rule::HOOK );
		delete_transient( ZDZ_File_Rule::PACE . '_ours' );
		do_action( 'zdz_file_door_asked', false );
		$this->assertNotFalse( wp_next_scheduled( ZDZ_File_Rule::HOOK, array( false ) ) );
		do_action( ZDZ_File_Rule::HOOK, false );
		$this->assertFalse( ZDZ_File_Rule::is_on(), 'the server cannot look at itself, and a stranger can type the address' );
		do_action( 'zdz_file_door_asked', true );
		$this->assertNotFalse( wp_next_scheduled( ZDZ_File_Rule::HOOK, array( true ) ), 'whatever a stranger asked before' );
		do_action( ZDZ_File_Rule::HOOK, true );
		$this->assertTrue( ZDZ_File_Rule::is_on(), 'somebody of the business was sent here' );
	}

	/** An Apache that follows the lines in the uploads folder, as far as these tests go. */
	private function an_apache( ?callable $first = null ): string {
		wp_mkdir_p( wp_upload_dir()['path'] );
		$base = wp_get_upload_dir()['basedir'];
		$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';
		wp_set_current_user( $this->who['owner'] );
		if ( is_multisite() ) {
			grant_super_admin( $this->who['owner'] );
		}
		ZDZ_File_Rule::$ask = static function ( $url ) use ( $base, $first ) {
			$answer = static function ( int $code, array $head = array(), string $body = '' ) { return array( 'response' => array( 'code' => $code ), 'headers' => $head, 'body' => $body ); };
			if ( false !== strpos( $url, '?zdz_file=' ) ) {
				return $answer( 404, array( 'x-zdz-file' => 'no' ) );
			}
			$rel  = substr( (string) wp_parse_url( $url, PHP_URL_PATH ), strlen( ZDZ_File_Door::base_path() ) + 1 );
			$here = is_file( $base . '/' . dirname( $rel ) . '/.htaccess' ) ? $base . '/' . dirname( $rel ) . '/.htaccess' : $base . '/.htaccess';
			$text = is_file( $here ) ? (string) file_get_contents( $here ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- a test's own file
			$said = $first ? $first( $text, $here, $answer ) : null;
			return $said ?? ( false !== strpos( $text, ZDZ_File_Rule::BEGIN ) ? $answer( 302, array( 'location' => home_url( '/' ) . '?zdz_file=' . $rel ) ) : $answer( 200, array(), (string) file_get_contents( $base . '/' . $rel ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a test's own file
		};
		return $base . '/.htaccess';
	}

	public function test_the_press_writes_the_whole_file_or_nothing() {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- a test's own files
		$file  = $this->an_apache();
		$rests = array( "# mine\r\nOptions -Indexes", "# BEGIN x\nHeader set X y\n# END x\n\n" );
		foreach ( $rests as $was ) {
			file_put_contents( $file, $was );
			chmod( $file, 0640 );
			$said = ZDZ_File_Rule::write( array() );
			$this->assertTrue( $said[1], $said[0] );
			$this->assertSame( ZDZ_File_Rule::apache() . $was, file_get_contents( $file ) );
			$this->assertSame( 0640, fileperms( $file ) & 0777, 'its rights stay' );
			$this->assertTrue( ZDZ_File_Rule::remove( array() )[1] );
			$this->assertSame( $was, file_get_contents( $file ), 'byte for byte' );
		}
		unlink( $file );
		$this->assertTrue( ZDZ_File_Rule::write( array() )[1] );
		$this->assertSame( 0444, fileperms( $file ) & 0444, 'the server can read a new one' );
		ZDZ_File_Rule::write( array() );
		$this->assertSame( ZDZ_File_Rule::apache(), file_get_contents( $file ), 'a second press writes them once' );
		ZDZ_File_Rule::remove( array() );
		$this->assertFileDoesNotExist( $file );
		// A link belongs to more than this site.
		$other = $file . '.shared';
		file_put_contents( $other, "# shared\n" );
		symlink( $other, $file );
		$this->assertFalse( ZDZ_File_Rule::write( array() )[1] );
		$this->assertSame( array( true, "# shared\n" ), array( is_link( $file ), file_get_contents( $other ) ) );
		unlink( $file );
		unlink( $other );
		// One of the marks is gone: nothing is guessed.
		$was = str_replace( ZDZ_File_Rule::END, '', ZDZ_File_Rule::apache() ) . "# mine\n";
		file_put_contents( $file, $was );
		$this->assertFalse( ZDZ_File_Rule::remove( array() )[1] );
		$this->assertSame( $was, file_get_contents( $file ) );
		unlink( $file );
		// Two at once.
		add_option( ZDZ_File_Rule::BUSY, time(), '', false );
		$this->assertStringContainsString( 'Another press', ZDZ_File_Rule::write( array() )[0] );
		$this->assertFileDoesNotExist( $file );
		update_option( ZDZ_File_Rule::BUSY, time() - HOUR_IN_SECONDS );
		$this->assertTrue( ZDZ_File_Rule::write( array() )[1], 'one that died does not hold it up for good' );
		$this->assertFalse( get_option( ZDZ_File_Rule::BUSY ) );
		ZDZ_File_Rule::remove( array() );
		// The lines in the uploads folder break the server: as it was.
		file_put_contents( $file, "# mine\n" );
		$this->an_apache( static function ( $text, $here, $answer ) use ( $file ) { return $here === $file && false !== strpos( $text, ZDZ_File_Rule::BEGIN ) ? $answer( 500 ) : null; } );
		$this->assertFalse( ZDZ_File_Rule::write( array() )[1] );
		$this->assertSame( "# mine\n", file_get_contents( $file ) );
		$this->assertSame( array(), array_merge( glob( $file . '-*' ), glob( dirname( $file ) . '/zorderz-check-*' ), glob( wp_upload_dir()['path'] . '/zorderz-check-*' ) ), 'nothing is left behind' );
		unlink( $file );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	public function test_the_lines_go_when_another_theme_is_switched_on() {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- a test's own files
		$file = $this->an_apache();
		file_put_contents( $file, "# mine\n" );
		$theme = static function ( string $template ) { return new class( $template ) { private $t; public function __construct( $t ) { $this->t = $t; } public function get_template() { return $this->t; } }; };
		$this->assertTrue( ZDZ_File_Rule::write( array() )[1] );
		do_action( 'switch_theme', 'A child', $theme( basename( dirname( ( new ReflectionClass( 'ZDZ_File_Rule' ) )->getFileName(), 2 ) ) ), null );
		$this->assertTrue( ZDZ_File_Rule::written() && ZDZ_File_Rule::is_on(), 'a child theme of this one goes on answering' );
		do_action( 'switch_theme', 'Another', $theme( 'another' ), null );
		$this->assertSame( array( "# mine\n", false, 'off' ), array( file_get_contents( $file ), ZDZ_File_Rule::is_on(), ZDZ_File_Rule::state()['what'] ), 'nobody would answer at the door' );
		unlink( $file );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	public function test_a_check_that_could_open_no_page_does_not_say_that_all_is_well() {
		$this->pages( true );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Lamps' ) );
		$row  = static function (): array { return array_values( array_filter( ZDZ_File_Rule::ready(), static function ( $r ) { return 'Pictures on your published pages' === $r['label'] || false !== strpos( $r['label'], 'published' ); } ) )[0]; };
		ZDZ_File_Rule::$ask = static function () { return new WP_Error( 'http', 'no' ); };
		$this->assertFalse( $row()['ok'] );
		ZDZ_File_Rule::$ask = static function () { return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '<p>Lamps</p>' ); };
		$this->assertTrue( $row()['ok'] );
		wp_delete_post( $page, true );
	}

	public function test_where_the_rule_does_not_apply_the_page_says_so() {
		$this->assertSame( '', ZDZ_File_Rule::why_not() );
		$else = static function ( $u ) { $u['baseurl'] = 'https://files.example.net/uploads'; return $u; };
		add_filter( 'upload_dir', $else );
		wp_get_upload_dir();
		$this->assertStringContainsString( 'another server', ZDZ_File_Rule::why_not() );
		$this->assertSame( 'not_here', ZDZ_File_Rule::look()['what'] );
		remove_filter( 'upload_dir', $else );
		$this->record( '2026/12/off.jpg', 'owner' );
		add_filter( 'wp_get_attachment_url', $f = static function () { return 'https://bucket.example.net/off.jpg'; } );
		$this->assertStringContainsString( 'bucket.example.net', ZDZ_File_Rule::why_not(), 'a plugin that keeps the files elsewhere' );
		remove_filter( 'wp_get_attachment_url', $f );
	}
}
