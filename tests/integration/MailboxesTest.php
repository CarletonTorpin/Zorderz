<?php
/**
 * Whose mailbox is whose, with WordPress' own people and the platform's own sign-in.
 *
 *   - The company's Microsoft 365 connection opens every mailbox there is, so a person's is one an administrator confirmed
 *     on the Schedule's settings page, or none. Nothing else confirms one, and an address that is somebody else's, or a
 *     shared mailbox, does not count.
 *   - A site whose sync was on before mailboxes were confirmed goes on with the addresses it used, and says so once.
 *   - Whatever is done with mailboxes, a profile opened, an address made somebody's primary mailbox, a list imported,
 *     Microsoft asked, or a mailbox confirmed, everybody signs in with exactly what they signed in with before.
 *
 * @package Zorderz\Tests
 */

final class MailboxesTest extends ZDZ_Database_Case {

	private $alex;
	private $sam;
	private $riley;

	public function set_up() {
		parent::set_up();
		$this->alex  = $this->colleague( 'administrator', 'Alex Example', 'alex@example.com' );
		$this->sam   = $this->colleague( 'zdz_tech', 'Sam Example', 'sam@example.com' );
		$this->riley = $this->colleague( 'zdz_tech', 'Riley Example', 'riley.home@example.net' );
		update_user_meta( $this->riley, 'zdz_login_aliases', array( 'riley@example.com', 'riley.spare@example.org' ) );
		wp_set_current_user( $this->alex );
		update_option( 'zsch_graph_config', array( 'tenant_id' => 't-1', 'client_id' => 'c-1', 'sync_enabled' => true ) );
		update_option( 'zsch_graph_secret', 'not-a-secret' );
		ZDZ_Mailbox_Identity::flush_index();
	}

	public function tear_down() {
		$_POST = array();
		ZDZ_Mailbox_Identity::flush_index();
		parent::tear_down();
	}

	private function colleague( string $role, string $name, string $email ): int {
		$id = self::factory()->user->create( array( 'role' => $role, 'display_name' => $name, 'user_email' => $email ) );
		get_userdata( $id )->add_cap( 'zdz_access_app' );
		return $id;
	}

	/** Who each address signs in, asked of the platform's own sign-in. */
	private function doors(): array {
		$out = array();
		foreach ( array( 'alex@example.com', 'sam@example.com', 'sam.second@example.com', 'riley@example.com', 'riley.home@example.net', 'riley.spare@example.org', 'help@example.com', 'new@example.com' ) as $a ) {
			$u         = ZDZ_Magic_Link_Bridge::resolve_login_user( $a );
			$out[ $a ] = $u instanceof WP_User ? $u->display_name : '';
		}
		return $out;
	}

	private function profile_page( int $uid ): string {
		ob_start();
		ZMI_Admin::render_profile( get_userdata( $uid ) );
		return (string) ob_get_clean();
	}

	private function profile_saved( int $uid, string $primary, string $others ): void {
		$_POST = array( 'zmi_upn' => $primary, 'zmi_aliases' => $others, 'zmi_profile_nonce' => wp_create_nonce( 'zmi_save_profile_' . $uid ) );
		ZMI_Admin::save_profile( $uid );
		$_POST = array();
	}

	/** The Mailboxes form of the settings page, sent as it stands with these fields typed over: [ person => address ]. */
	private function confirmed( array $typed ): array {
		$GLOBALS['wp_settings_errors'] = array();
		$fields = array();
		foreach ( array( $this->alex, $this->sam, $this->riley ) as $uid ) {
			$fields[ $uid ] = ZSCH_Graph::mailbox_for_user( $uid );
		}
		$_POST    = wp_slash( array( 'zsch_mailboxes_save' => '1', 'zsch_mailbox' => array_replace( $fields, $typed ) ) );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'zsch_mailboxes' ) );
		ZSCH_Mailboxes::maybe_save();
		$_POST = $_REQUEST = array();
		return array_map( static function ( $e ) { return html_entity_decode( $e['message'], ENT_QUOTES ); }, get_settings_errors( 'zsch' ) );
	}

	private function settings_page(): string {
		ob_start();
		( new ZSCH_Admin() )->render();
		return (string) ob_get_clean();
	}

	/* ── signing in ────────────────────────────────────────────────────────── */

	public function test_nothing_that_is_done_with_mailboxes_changes_who_signs_in_with_what(): void {
		$doors = $this->doors();
		$this->assertSame( array( 'alex@example.com' => 'Alex Example', 'sam@example.com' => 'Sam Example', 'sam.second@example.com' => '', 'riley@example.com' => 'Riley Example', 'riley.home@example.net' => 'Riley Example', 'riley.spare@example.org' => 'Riley Example', 'help@example.com' => '', 'new@example.com' => '' ), $doors );
		update_user_meta( $this->riley, 'zsch_mailbox', 'riley@example.com' );   // her calendar has been in that mailbox for years
		$this->profile_page( $this->riley );
		$this->assertSame( $doors, $this->doors(), 'a profile that is only opened' );
		$this->profile_saved( $this->riley, 'riley@example.com', 'riley.spare@example.org' );
		$this->assertSame( $doors, $this->doors(), 'a backup address made the primary mailbox still signs in' );
		$this->profile_saved( $this->riley, 'riley@example.com', '' );
		$this->assertSame( $doors, $this->doors(), 'and so do the ones taken off the list of other addresses' );
		$this->profile_saved( $this->sam, 'sam@example.com', 'sam.second@example.com' );
		$this->assertSame( $doors, $this->doors(), 'an address that reaches a mailbox is no way in until somebody makes it one' );
		ZMI_Import::apply( "Sam Example | sam@example.com | new@example.com\nRiley Example | riley@example.com |" );
		$this->assertSame( $doors, $this->doors(), 'a list that was imported' );
		$this->assertSame( array(), array_filter( $this->confirmed( array( $this->riley => 'riley@example.com', $this->sam => 'sam@example.com' ) ), static function ( $m ) { return false !== strpos( $m, 'left as before' ); } ) );
		$this->confirmed( array( $this->riley => '' ) );
		$this->assertSame( $doors, $this->doors(), 'a mailbox confirmed, and taken back' );
		$this->assertSame( array( 'riley@example.com', 'riley.spare@example.org' ), get_user_meta( $this->riley, 'zdz_login_aliases', true ), 'not a letter of them' );
	}

	public function test_an_address_typed_into_the_sign_in_box_of_the_same_page_is_kept(): void {
		// One form, two parts: the platform saves the backup addresses, this app the mailbox. Each its own.
		update_user_meta( $this->riley, 'zdz_login_aliases', array( 'riley@example.com', 'riley.spare@example.org', 'new@example.com' ) );
		$this->profile_saved( $this->riley, 'riley@example.com', 'riley.spare@example.org' );
		$this->assertSame( 'Riley Example', $this->doors()['new@example.com'] );
	}

	public function test_the_addresses_are_still_known_as_the_persons_own(): void {
		$this->profile_saved( $this->sam, 'sam@example.com', 'sam.second@example.com' );
		$this->profile_saved( $this->riley, 'riley@example.com', '' );
		$this->assertSame( $this->sam, ZDZ_Mailbox_Identity::user_for_address( 'sam.second@example.com' ) );
		$this->assertSame( $this->riley, ZDZ_Mailbox_Identity::user_for_address( 'riley.spare@example.org' ), 'a backup sign-in address is one of theirs' );
		$this->profile_saved( $this->riley, '', '' );
		$this->assertSame( 'riley.home@example.net', ZDZ_Mailbox_Identity::mailbox_for_user( $this->riley ), 'left blank: the account\'s email, as the page says' );
	}

	/* ── a mailbox is confirmed, or it is none ─────────────────────────────── */

	/** Microsoft answers while $do runs; whose mailboxes were asked for, once each. */
	private function opened( callable $do ): array {
		$asked = array();
		$ask   = static function ( $pre, $args, $url ) use ( &$asked ) {
			$asked[] = $url;
			$json    = false !== strpos( $url, 'oauth2' ) ? array( 'access_token' => 'tok', 'expires_in' => 3600 ) : array( 'id' => 'ev-1', 'value' => array() );
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $json ), 'headers' => array(), 'cookies' => array() );
		};
		add_filter( 'pre_http_request', $ask, 10, 3 );
		$do();
		remove_filter( 'pre_http_request', $ask, 10 );
		$out = array();
		foreach ( $asked as $url ) {
			$out[] = preg_match( '~/users/([^/]+)/~', $url, $m ) ? strtolower( rawurldecode( $m[1] ) ) : ( false !== strpos( $url, 'oauth2' ) ? 'the key' : $url );
		}
		return array_values( array_unique( $out ) );
	}

	/** Everybody's profile has been opened and saved, and nobody has confirmed a mailbox. */
	private function nobody_confirmed(): void {
		update_option( 'zsch_mailboxes_kept', array() );
		$this->profile_page( $this->sam );   // writes the account's own address down
		$this->profile_saved( $this->riley, 'riley@example.com', '' );
	}

	private function made( int $owner ): array {
		return ZSCH_Appointments::create( $owner, array( 'title' => 'Supplier call', 'start_local' => '2027-03-10 09:00:00', 'end_local' => '2027-03-10 10:00:00' ) );
	}

	public function test_only_a_confirmed_mailbox_is_written_to(): void {
		$this->nobody_confirmed();
		$this->assertSame( array(), $this->opened( function () {
			$res = $this->made( $this->riley );
			$this->assertTrue( $res['success'] );
			$this->assertTrue( $res['graph']['skipped'] );
		} ), 'nothing is asked of Microsoft' );
		$this->confirmed( array( $this->riley => 'Riley@example.com' ) );
		$this->assertSame( array( 'the key', 'riley@example.com' ), $this->opened( function () { $this->made( $this->riley ); $this->made( $this->sam ); } ) );
	}

	public function test_only_a_confirmed_mailbox_is_read(): void {
		$this->nobody_confirmed();
		$this->assertSame( array(), $this->opened( array( 'ZSCH_Graph', 'cron_sync_all' ) ) );
		$this->confirmed( array( $this->riley => 'Riley@example.com' ) );
		$this->assertSame( array( 'the key', 'riley@example.com' ), $this->opened( array( 'ZSCH_Graph', 'cron_sync_all' ) ) );
		wp_set_current_user( $this->sam );
		$said = ZSCH_REST::sync_now( new WP_REST_Request() )->get_data();
		$this->assertFalse( $said['success'] );
		$this->assertStringContainsString( 'not confirmed yet', $said['error'] );
	}

	public function test_somebody_elses_address_is_refused_with_what_to_do(): void {
		update_option( 'zmi_service_mailboxes', array( array( 'address' => 'help@example.com' ) ) );
		$this->profile_saved( $this->sam, 'sam@example.com', 'sam.second@example.com' );
		$no = function ( string $address ): string { return implode( ' ', $this->confirmed( array( $this->riley => $address ) ) ); };
		$this->assertStringContainsString( 'Riley Example was left as before', $no( 'alex@example.com' ) );
		$this->assertStringContainsString( 'alex@example.com is already the account email of Alex Example', $no( 'alex@example.com' ) );
		$this->assertStringContainsString( 'Take it off that person\'s profile first', $no( 'sam.second@example.com' ) );
		$this->assertStringContainsString( 'shared', $no( 'help@example.com' ) );
		$this->assertStringContainsString( 'is not an email address', $no( 'riley@' ) );
		$this->assertSame( '', ZSCH_Graph::mailbox_for_user( $this->riley ) );
		$this->confirmed( array( $this->riley => 'new@example.com' ) );
		$this->assertStringContainsString( 'Sam Example was left as before: New@example.com is confirmed for Riley Example.', implode( ' ', $this->confirmed( array( $this->sam => 'New@example.com' ) ) ), 'whoever has it is named' );
		$this->assertSame( '', ZSCH_Graph::mailbox_for_user( $this->sam ) );
		$this->assertStringNotContainsString( 'left as before', $no( 'new@example.com' ), 'the same address again is no change' );
	}

	public function test_a_mailbox_is_handed_on_in_one_save(): void {
		$this->confirmed( array( $this->sam => 'desk@example.com' ) );
		$this->assertSame( 'desk@example.com', ZSCH_Graph::mailbox_for_user( $this->sam ) );
		$said = implode( ' ', $this->confirmed( array( $this->alex => 'desk@example.com', $this->sam => '' ) ) );
		$this->assertStringNotContainsString( 'left as before', $said );
		$this->assertSame( array( 'desk@example.com', '' ), array( ZSCH_Graph::mailbox_for_user( $this->alex ), ZSCH_Graph::mailbox_for_user( $this->sam ) ) );
	}

	public function test_a_confirmed_mailbox_that_becomes_somebody_elses_stops_counting_and_the_page_says_why(): void {
		$this->confirmed( array( $this->riley => 'riley@example.com' ) );
		wp_update_user( array( 'ID' => $this->sam, 'user_email' => 'riley@example.com' ) );
		ZDZ_Mailbox_Identity::flush_index();
		$this->assertSame( '', ZSCH_Graph::mailbox_for_user( $this->riley ) );
		$page = $this->settings_page();
		$this->assertStringContainsString( 'Not synced any more', $page );
		$this->assertStringContainsString( 'riley@example.com is already the account email of Sam Example', html_entity_decode( $page, ENT_QUOTES ) );
	}

	public function test_an_account_whose_own_address_is_a_colleagues_mailbox_does_not_get_it(): void {
		$this->profile_saved( $this->riley, 'riley@example.com', '' );
		wp_update_user( array( 'ID' => $this->sam, 'user_email' => 'riley@example.com' ) );   // Riley's account has another address, so nothing stops this
		delete_user_meta( $this->riley, 'zdz_login_aliases' );
		ZDZ_Mailbox_Identity::flush_index();
		$this->assertStringContainsString( 'already assigned to Riley Example', implode( ' ', $this->confirmed( array( $this->sam => 'riley@example.com' ) ) ) );
		$this->assertSame( '', ZSCH_Graph::mailbox_for_user( $this->sam ) );
	}

	public function test_the_page_offers_the_address_it_knows_and_confirms_nothing_by_itself(): void {
		update_option( 'zsch_mailboxes_kept', array() );
		$this->profile_saved( $this->riley, 'riley@example.com', '' );
		$page = $this->settings_page();
		$this->assertMatchesRegularExpression( '/name="zsch_mailbox\[' . $this->riley . '\]"[^>]*value=""/', $page, 'the field is empty' );
		$this->assertStringContainsString( 'data-zsch-use="riley@example.com"', $page );
		$this->assertStringContainsString( 'data-zsch-use="sam@example.com"', $page );
		$this->assertStringContainsString( 'nothing is synced', $page );
		// Another part of the page is saved: whose mailbox is whose stays as it is.
		$_POST    = array( 'zsch_settings_save' => '1', 'default_tz' => 'Europe/Berlin', 'sync_enabled' => '1', 'tenant_id' => 't-1', 'client_id' => 'c-1' );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'zsch_settings' ) );
		( new ZSCH_Admin() )->maybe_save();
		$_POST = $_REQUEST = array();
		$this->assertSame( array( '', '' ), array( ZSCH_Graph::mailbox_for_user( $this->sam ), ZSCH_Graph::mailbox_for_user( $this->riley ) ) );
	}

	public function test_only_an_administrator_confirms(): void {
		wp_set_current_user( $this->sam );
		$_POST    = array( 'zsch_mailboxes_save' => '1', 'zsch_mailbox' => array( $this->sam => 'sam@example.com' ) );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'zsch_mailboxes' ) );
		try {
			ZSCH_Mailboxes::maybe_save();
			$this->fail( 'refused' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'administrator', $e->getMessage() );
		}
		$this->assertSame( '', (string) get_user_meta( $this->sam, 'zsch_mailbox_ok', true ) );
	}

	public function test_the_status_says_what_is_missing(): void {
		update_option( 'zsch_graph_config', array( 'tenant_id' => '', 'client_id' => 'c-1', 'sync_enabled' => true ) );
		$page = $this->settings_page();
		$this->assertStringContainsString( 'the directory (tenant) ID or the application (client) ID is missing', $page );
		$this->assertStringNotContainsString( 'switch "Enable sync" on', $page, 'it is on' );
	}

	/* ── a site that synced before ─────────────────────────────────────────── */

	public function test_a_sync_that_was_on_goes_on_with_the_same_mailboxes_and_says_so_until_somebody_looked(): void {
		delete_option( 'zsch_mailboxes_kept' );
		update_user_meta( $this->riley, 'zsch_mailbox', 'riley@example.com' );
		ZSCH_Mailboxes::keep_in_use();
		$this->assertSame( array( 'alex@example.com', 'sam@example.com', 'riley@example.com' ), array( ZSCH_Graph::mailbox_for_user( $this->alex ), ZSCH_Graph::mailbox_for_user( $this->sam ), ZSCH_Graph::mailbox_for_user( $this->riley ) ) );
		$page = $this->settings_page();
		$this->assertStringContainsString( 'In use since before the update', $page );
		ob_start();
		ZSCH_Mailboxes::notice();
		$this->assertStringContainsString( 'zsch-settings', (string) ob_get_clean() );

		delete_user_meta( $this->sam, 'zsch_mailbox_ok' );   // somebody takes one away
		ZSCH_Mailboxes::keep_in_use();
		$this->assertSame( '', ZSCH_Graph::mailbox_for_user( $this->sam ), 'this happens once and never again' );

		$this->confirmed( array() );
		$this->assertStringNotContainsString( 'In use since before the update', $this->settings_page() );
		ob_start();
		ZSCH_Mailboxes::notice();
		$this->assertSame( '', (string) ob_get_clean(), 'somebody has looked' );
	}

	public function test_an_address_that_was_a_colleagues_all_along_is_not_carried_on(): void {
		delete_option( 'zsch_mailboxes_kept' );
		update_user_meta( $this->riley, 'zsch_mailbox', 'alex@example.com' );
		ZSCH_Mailboxes::keep_in_use();
		$this->assertSame( array( 'alex@example.com', '' ), array( ZSCH_Graph::mailbox_for_user( $this->alex ), ZSCH_Graph::mailbox_for_user( $this->riley ) ) );
		$this->assertStringContainsString( 'Not synced any more', $this->settings_page() );
		$this->profile_page( $this->riley );
		$this->assertSame( 'alex@example.com', ZSCH_Graph::mailbox_for_user( $this->alex ), 'and a look at the profile takes nothing from whose it is' );
	}

	public function test_a_site_that_did_not_sync_begins_with_none(): void {
		delete_option( 'zsch_mailboxes_kept' );
		update_option( 'zsch_graph_config', array( 'tenant_id' => 't-1', 'client_id' => 'c-1', 'sync_enabled' => false ) );
		ZSCH_Mailboxes::keep_in_use();
		update_option( 'zsch_graph_config', array( 'tenant_id' => 't-1', 'client_id' => 'c-1', 'sync_enabled' => true ) );   // switched on later
		ZSCH_Mailboxes::keep_in_use();
		$this->assertSame( '', ZSCH_Graph::mailbox_for_user( $this->sam ) );
	}
}
