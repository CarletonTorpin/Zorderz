<?php
/**
 * Ids of other systems that tell capital letters from small ones: two that differ only in the case of a letter are two.
 *
 * @package Zorderz\Tests
 */

final class StatementsExactIdsTest extends ZDZ_Database_Case {

	const ONE = 'AAMkAGI2ExampleMessageA=';
	const TWO = 'AAMkAGI2ExampleMessagea=';

	private function message( string $id, string $subject ): void {
		$norm = array(
			'ms_message_id' => $id, 'ms_internet_message_id' => '', 'ms_conversation_id' => '', 'direction' => 'in', 'from_addr' => 'alex@example.com', 'from_name' => 'Alex Reed',
			'received_at' => '2026-02-03 10:00:00', 'sent_at' => '2026-02-03 10:00:00', 'subject' => $subject, 'snippet' => '', 'parties_text' => '', 'has_attachments' => 0, 'importance' => 'normal', 'parties' => array(),
		);
		self::call( 'ZIB_Ingest', 'store_message', (object) array( 'id' => 7, 'owner_user_id' => 1 ), $norm, 'external', array( 'content' => 'Hello', 'format' => 'text' ), 'inbox' );
		self::call( 'ZIB_Ingest', 'record_seen', 7, $id, 'external', 'indexed', '2026-02-03 10:00:00' );
	}

	private function subjects(): array {
		global $wpdb;
		return $wpdb->get_col( 'SELECT subject FROM ' . self::t( 'zib_messages' ) . ' WHERE account_id = 7 ORDER BY id' );
	}

	public function test_two_messages_whose_ids_differ_in_one_capital_letter(): void {
		$this->message( self::ONE, 'the first' );
		$this->assertTrue( self::call( 'ZIB_Ingest', 'seen_exists', 7, self::ONE ) );
		$this->assertFalse( self::call( 'ZIB_Ingest', 'seen_exists', 7, self::TWO ), 'another message, never read' );
		$this->message( self::TWO, 'the second' );
		$this->assertSame( array( 'the first', 'the second' ), $this->subjects() );
		$this->assertSame( '2', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_seen' ) . ' WHERE account_id = 7' ) );
		self::call( 'ZIB_Ingest', 'delete_by_ms_id', 7, self::TWO );
		$this->assertSame( array( 'the first' ), $this->subjects(), 'only the one that was deleted in the mailbox goes' );
	}

	public function test_the_same_message_is_kept_once(): void {
		$this->message( self::ONE, 'the first' );
		$this->means_fault( '/zib_messages/' );
		$this->message( self::ONE, 'the first again' );
		$this->assertSame( array( 'the first' ), $this->subjects() );
		$this->assertSame( '1', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zib_seen' ) . ' WHERE account_id = 7' ) );
	}

	/**
	 * The fresh look (step 1.12.0): what was noted as indexed but never stored is read once more; what the owner's choice left
	 * out, and what was taken out because it left the mailbox, never is.
	 */
	public function test_the_fresh_look_brings_back_what_was_lost_and_nothing_left_out_on_purpose(): void {
		global $wpdb;
		require_once ZIB_PLUGIN_DIR . 'db/migrate-1.12.0.php';
		$this->message( 'STORED=', 'stored' );
		$this->message( 'DELETED=', 'deleted by its owner' );
		self::call( 'ZIB_Ingest', 'delete_by_ms_id', 7, 'DELETED=' );
		self::call( 'ZIB_Ingest', 'record_seen', 7, 'LEFTOUT=', 'internal', 'excluded', '2026-02-03 10:00:00' );
		self::call( 'ZIB_Ingest', 'record_seen', 7, 'LOST=', 'external', 'indexed', '2026-02-03 10:00:00' );
		delete_option( ZIB_Migrate_1_12_0::OPT_DONE );
		ZIB_Migrate_1_12_0::run();
		$seen = static function ( string $id ): bool { return self::call( 'ZIB_Ingest', 'seen_exists', 7, $id ); };
		$this->assertSame( array( true, true, true, false ), array( $seen( 'STORED=' ), $seen( 'DELETED=' ), $seen( 'LEFTOUT=' ), $seen( 'LOST=' ) ) );
		$this->assertSame( array( 'indexed', 'removed', 'excluded' ), $wpdb->get_col( 'SELECT decision FROM ' . self::t( 'zib_seen' ) . ' WHERE account_id = 7 ORDER BY id' ) );
		$this->assertSame( array( 'stored' ), $this->subjects() );

		// Once per site: a later update leaves the notes alone.
		self::call( 'ZIB_Ingest', 'record_seen', 7, 'LOST=', 'external', 'indexed', '2026-02-03 10:00:00' );
		ZIB_Migrate_1_12_0::run();
		$this->assertTrue( $seen( 'LOST=' ) );
	}

	/** On a site updated from an older version too, whose rows had no hash and whose history had been read through. */
	public function test_an_updated_site_has_the_exact_key_and_reads_the_kept_months_once_more(): void {
		global $wpdb;
		foreach ( ZDZ_Test_Site::$old as $version => $old ) {
			foreach ( array( 'zib_messages' => 'uq_msg', 'zib_seen' => 'uq_seen' ) as $table => $key ) {
				$keys = array_unique( array_column( (array) $wpdb->get_results( "SHOW INDEX FROM `{$old}{$table}`", ARRAY_A ), 'Key_name' ) );
				$this->assertContains( $key . '_hash', $keys, "{$version}: {$table}" );
				$this->assertNotContains( $key, $keys, "{$version}: {$table}" );
				$this->assertNotContains( 'idx_msg_hash', $keys, "{$version}: {$table}" );
				$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM `{$old}{$table}` WHERE ms_message_hash <> MD5(ms_message_id)" ) );
			}
			$this->assertSame( array( 'pending' ), $wpdb->get_col( "SELECT DISTINCT backfill_status FROM `{$old}zib_accounts`" ), $version );
		}
	}

	public function test_ids_of_other_calendars_are_compared_letter_by_letter(): void {
		global $wpdb;
		require_once ZSCH_PLUGIN_DIR . 'db/migrate-1.12.0.php';
		foreach ( array_merge( array( $wpdb->prefix ), array_values( ZDZ_Test_Site::$old ) ) as $prefix ) {
			foreach ( ZSCH_Migrate_1_12_0::COLUMNS as $table => $columns ) {
				foreach ( array_keys( $columns ) as $column ) {
					$is = $wpdb->get_row( $wpdb->prepare( "SHOW FULL COLUMNS FROM `{$prefix}{$table}` WHERE Field = %s", $column ) );
					$this->assertStringEndsWith( '_bin', (string) $is->Collation, "{$prefix}{$table}.{$column}" );
				}
			}
		}
	}

	public function test_two_events_whose_ids_differ_in_one_capital_letter(): void {
		$this->needs_server( 'the database of a developer\'s machine compares without regard to capitals whatever the column says' );
		$ev = array( 'start_utc' => '2026-02-03 10:00:00', 'end_utc' => '2026-02-03 11:00:00' );
		foreach ( array( self::ONE, self::TWO, self::ONE ) as $id ) {
			self::call( 'ZSCH_Sync', 'upsert_event', 5, array( 'external_event_id' => $id ) + $ev, 'Busy', '2026-02-03 09:00:00' );
		}
		$this->assertSame( '2', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zsch_external_events' ) . ' WHERE feed_id = 5' ) );
	}
}
