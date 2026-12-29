<?php
/**
 * ZIB_Folders — the folders of a mailbox: whether every folder is read, which folders there are, and how far each was read.
 *
 * A site reads Inbox and Sent of each connected mailbox. An administrator can have EVERY folder read instead (Settings →
 * Zorderz Inbox, "Read every folder"): then a message that was archived or filed stays findable, the Email app lists the
 * folders, and a message can be moved to any of them. It is one switch for the whole site, off until it is pressed, and it
 * empties the index and reads the mailboxes anew (ZIB_Ingest::rebuild()), because the index then holds ids of another kind.
 *
 * WHICH FOLDERS. All of them, Archive, Drafts, Deleted Items, and Junk included, except the mail program's own (Outbox, Sync
 * Issues, the Recoverable Items, chat history) and those an administrator named under "Folders to leave out"; what lies
 * inside such a folder is left out with it.
 *
 * This class keeps the table wp_zib_folders and reads no mail. ZIB_Ingest does the reading, folder by folder. Whose folders
 * are shown to whom is ZIB_Gatekeeper's business.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Folders {

	/** '1': every folder is read. Written only by ZIB_Ingest::rebuild(), together with a fresh index. */
	const OPTION = 'zib_allfolder_sync';

	/** The names of the folders an administrator leaves out: a list. */
	const OPT_LEFT_OUT = 'zib_folders_left_out';

	/** How often the list of folders is read again, and how soon after it could not be read. */
	const REFRESH_SECONDS = 6 * HOUR_IN_SECONDS;
	const RETRY_SECONDS   = 30 * MINUTE_IN_SECONDS;

	/** Never read, by Microsoft's own fixed name. */
	const SYSTEM_KNOWN = array(
		'outbox', 'conversationhistory', 'recoverableitemsdeletions', 'recoverableitemsroot',
		'serverfailures', 'localfailures', 'syncissues', 'conflicts',
	);

	/** Never read, by name: hidden folders that have no fixed name, and the ones above where the fixed name is not told. */
	const SYSTEM_NAMES = array(
		'outbox', 'conversation history', 'sync issues', 'conflicts', 'local failures', 'server failures', 'recoverable items',
		'purges', 'versions', 'discoveryholds', 'discovery holds', 'audits', 'calendar logging',
	);

	/** The folders everybody has, in the order the app lists them; then all others by name. */
	const ORDER = array( 'inbox' => 0, 'sentitems' => 1, 'drafts' => 2, 'archive' => 3, 'junkemail' => 4, 'deleteditems' => 5 );

	private static function t(): string { global $wpdb; return $wpdb->prefix . 'zib_folders'; }
	private static function t_acct(): string { global $wpdb; return $wpdb->prefix . 'zib_accounts'; }
	private static function t_msg(): string { global $wpdb; return $wpdb->prefix . 'zib_messages'; }

	/** Is every folder read (and not only Inbox and Sent)? */
	public static function on(): bool {
		return '1' === (string) get_option( self::OPTION, '' );
	}

	// ── which folders ───────────────────────────────────────────────

	/** @return string[] the names an administrator leaves out, as they were written */
	public static function left_out(): array {
		$names = get_option( self::OPT_LEFT_OUT, array() );
		return is_array( $names ) ? self::names( $names ) : array();
	}

	/** Trimmed, each once, at most 200. PURE. */
	public static function names( array $raw ): array {
		$out = array();
		foreach ( $raw as $n ) {
			$n = is_scalar( $n ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $n ) ) : '';
			if ( '' !== $n && count( $out ) < 200 ) {
				$out[ mb_strtolower( $n, 'UTF-8' ) ] = mb_substr( $n, 0, 255, 'UTF-8' );
			}
		}
		return array_values( $out );
	}

	/** Keep the list of names an administrator leaves out; an empty one is the default. */
	public static function set_left_out( array $names ): void {
		$names = self::names( $names );
		if ( $names ) {
			update_option( self::OPT_LEFT_OUT, $names, false );
		} else {
			delete_option( self::OPT_LEFT_OUT );
		}
	}

	/** Identity Pack: rules.yml `inbox.folders_left_out`, a list of folder names, in place of the ones listed now. */
	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['inbox-folders'] = ZDZ_Identity_Pack::option_consumer( __( 'Email', 'zorderz' ), 'rules', array( 'inbox.folders_left_out' ), array( __CLASS__, 'plan_left_out' ) );
		}
		return $consumers;
	}

	public static function plan_left_out( array $data ): array {
		$path = 'inbox.folders_left_out';
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data[ $path ] ?? null;
		$bad  = is_array( $raw ) ? array_filter( $raw, static function ( $n ) { return ! is_string( $n ) && ! is_int( $n ) && ! is_float( $n ); } ) : ( is_string( $raw ) ? array() : array( $raw ) );
		if ( $bad ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => __( 'A list of folder names, one a line.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, self::OPT_LEFT_OUT, self::names( (array) $raw ) );
		return $plan;
	}

	/** Read the list of folders of every mailbox at its next turn, not hours later. */
	public static function look_soon(): void {
		global $wpdb;
		if ( self::on() ) {
			$wpdb->query( 'UPDATE ' . self::t_acct() . ' SET folders_at = NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
		}
	}

	/**
	 * Why this folder is not read: '' (it is read), 'system:…', or 'left-out'. By the fixed name where there is one, else by
	 * the name on screen. PURE.
	 *
	 * @param string[] $left_out names in small letters
	 */
	public static function folder_exclusion( string $display_name, string $well_known, array $left_out = array() ): string {
		$known = strtolower( trim( $well_known ) );
		$name  = mb_strtolower( trim( $display_name ), 'UTF-8' );
		if ( in_array( $known, self::SYSTEM_KNOWN, true ) ) {
			return 'system:' . $known;
		}
		if ( '' === $known && in_array( $name, self::SYSTEM_NAMES, true ) ) {
			return 'system:name';
		}
		// Inbox and Sent are what Email is: the list cannot take them away.
		if ( 'other' !== self::label( $known, $name ) ) {
			return '';
		}
		return '' !== $name && in_array( $name, $left_out, true ) ? 'left-out' : '';
	}

	/** inbox | sent | other: the coarse label a message carries, which the chat reads. PURE. */
	public static function label( string $well_known, string $display_name ): string {
		$known = strtolower( trim( $well_known ) );
		if ( '' === $known ) {
			$known = array( 'inbox' => 'inbox', 'sent items' => 'sentitems', 'sent' => 'sentitems' )[ strtolower( trim( $display_name ) ) ] ?? '';
		}
		return array( 'inbox' => 'inbox', 'sentitems' => 'sent' )[ $known ] ?? 'other';
	}

	/** Is this the folder of unsent drafts? PURE. */
	public static function is_drafts( string $well_known, string $display_name ): bool {
		return 'drafts' === strtolower( trim( $well_known ) ) || ( '' === trim( $well_known ) && 'drafts' === strtolower( trim( $display_name ) ) );
	}

	/** What a message is told about the folder it was found in (ZIB_Ingest::ingest_one()). */
	public static function place( object $folder ): array {
		$known = (string) $folder->well_known;
		$name  = (string) $folder->display_name;
		return array(
			'hash'   => (string) $folder->folder_hash,
			'name'   => $name,
			'known'  => $known,
			'label'  => self::label( $known, $name ),
			'drafts' => self::is_drafts( $known, $name ),
		);
	}

	// ── finding them ────────────────────────────────────────────────

	/** Read the list of folders again when it is due. */
	public static function look_if_due( object $acct ): void {
		$at = strtotime( (string) ( $acct->folders_at ?? '' ) . ' UTC' );
		if ( ! empty( $acct->folders_at ) && $at && time() - $at < self::REFRESH_SECONDS ) {
			return;
		}
		self::discover( $acct );
	}

	/**
	 * Read the list of folders and note it. How far a known folder was read is never touched. A folder that is gone, or is
	 * left out from now on, takes what was indexed from it along.
	 *
	 * @return array{ok:bool,total:int,tracked:int,excluded:int,error:string}
	 */
	public static function discover( object $acct ): array {
		global $wpdb;
		$id = (int) $acct->id;
		if ( ZIB_Ingest::waiting( $acct ) ) {
			return array( 'ok' => false, 'total' => 0, 'tracked' => 0, 'excluded' => 0, 'error' => 'waiting' );
		}
		$list = ZIB_Graph::list_all_folders( $id );
		if ( is_wp_error( $list ) ) {
			ZIB_Ingest::slow_down( $acct, $list );
			self::stamp( $acct, time() - self::REFRESH_SECONDS + self::RETRY_SECONDS ); // not at every turn of the clock
			self::log( 'mailbox ' . $id . ': the folders could not be read (' . $list->get_error_code() . ')' );
			return array( 'ok' => false, 'total' => 0, 'tracked' => 0, 'excluded' => 0, 'error' => (string) $list->get_error_code() );
		}
		$stopped = $list['stopped'] && ZIB_Ingest::slow_down( $acct, $list['stopped'] );
		$before  = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, folder_hash, well_known, is_tracked FROM ' . self::t() . ' WHERE account_id = %d', $id ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
			$before[ (string) $r->folder_hash ] = $r;
		}

		$folders = self::with_known_names( $id, $list['folders'], $before, $stopped );
		$reasons = self::reasons( $folders, array_map( static function ( $n ) { return mb_strtolower( $n, 'UTF-8' ); }, self::left_out() ) );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$out     = array( 'ok' => true, 'total' => count( $folders ), 'tracked' => 0, 'excluded' => 0, 'error' => $list['stopped'] ? 'partly' : '' );
		$there   = array();
		foreach ( $folders as $f ) {
			$hash           = md5( $f['id'] );
			$reason         = $reasons[ $f['id'] ];
			$there[ $hash ] = true;
			$out[ '' === $reason ? 'tracked' : 'excluded' ]++;
			// One statement, so two readers at once do not both find nothing and both insert.
			$wpdb->query( $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- t() is $wpdb->prefix plus a fixed name; every value is a placeholder
				'INSERT INTO ' . self::t() . ' (account_id, ms_folder_id, folder_hash, parent_ms_id, display_name, well_known, total_items, is_tracked, excluded_reason, backfill_status, created_at, updated_at)
				 VALUES (%d, %s, %s, %s, %s, %s, %d, %d, %s, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE parent_ms_id = VALUES(parent_ms_id), display_name = VALUES(display_name), well_known = VALUES(well_known),
				 total_items = VALUES(total_items), is_tracked = VALUES(is_tracked), excluded_reason = VALUES(excluded_reason), updated_at = VALUES(updated_at)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name; a placeholder for every value
				$id, $f['id'], $hash, self::clip( $f['parent_ms_id'] ), self::clip( $f['display_name'] ), substr( $f['well_known'], 0, 64 ),
				$f['total_items'], '' === $reason ? 1 : 0, substr( $reason, 0, 64 ), 'pending', $now, $now
			) );
			if ( '' !== $reason && ! empty( $before[ $hash ]->is_tracked ) ) {
				self::start_over( $id, (int) $before[ $hash ]->id, $hash );
			}
		}
		if ( $list['complete'] ) {
			foreach ( $before as $hash => $r ) {
				if ( ! isset( $there[ $hash ] ) && $r->is_tracked ) {
					self::gone( $id, (int) $r->id, $hash );
				}
			}
		}
		self::stamp( $acct, $list['stopped'] ? time() - self::REFRESH_SECONDS + self::RETRY_SECONDS : time() );
		self::log( 'mailbox ' . $id . ': ' . $out['total'] . ' folders, ' . $out['tracked'] . ' read, ' . $out['excluded'] . ' left out' );
		return $out;
	}

	/**
	 * The fixed names, where the list did not bring them: from the table when they were told before (they do not change),
	 * else asked for once. When nobody can tell, the names on screen have to do.
	 */
	private static function with_known_names( int $account_id, array $folders, array $before, bool $stopped ): array {
		if ( ! $folders || array_filter( array_column( $folders, 'well_known' ) ) ) {
			return $folders;
		}
		$known = array_filter( array_map( static function ( $r ) { return (string) $r->well_known; }, $before ) );
		if ( ! $known && ! $stopped ) {
			foreach ( ZIB_Graph::known_folders( $account_id ) as $folder_id => $name ) {
				$known[ md5( $folder_id ) ] = $name;
			}
		}
		foreach ( $folders as $i => $f ) {
			$folders[ $i ]['well_known'] = (string) ( $known[ md5( $f['id'] ) ] ?? '' );
		}
		return $folders;
	}

	/**
	 * Why each folder is not read ('' when it is): its own reason, else that of the folder it lies in. PURE.
	 *
	 * @return array<string,string> folder id => reason
	 */
	public static function reasons( array $folders, array $left_out ): array {
		$by = array_column( $folders, null, 'id' );
		$of = static function ( string $id, int $deep ) use ( &$of, $by, $left_out ): string {
			$f   = $by[ $id ] ?? null;
			$own = $f ? self::folder_exclusion( $f['display_name'], $f['well_known'], $left_out ) : '';
			return $f && '' === $own && $deep < 30 ? $of( $f['parent_ms_id'], $deep + 1 ) : $own;
		};
		$out = array();
		foreach ( $by as $id => $f ) {
			$out[ (string) $id ] = 'other' === self::label( $f['well_known'], $f['display_name'] ) ? $of( (string) $id, 0 ) : self::folder_exclusion( $f['display_name'], $f['well_known'] );
		}
		return $out;
	}

	/**
	 * Read the list of every mailbox that is indexed now ("Look for folders now").
	 *
	 * @return array{mailboxes:int,failed:int}
	 */
	public static function discover_all(): array {
		$out = array( 'mailboxes' => 0, 'failed' => 0 );
		foreach ( ZIB_Ingest::eligible_accounts() as $acct ) {
			$out['mailboxes']++;
			try {
				$ok = self::discover( $acct )['ok'];
			} catch ( \Throwable $e ) {
				$ok = false;
				self::log( 'mailbox ' . (int) $acct->id . ': ' . $e->getMessage() );
			}
			$out['failed'] += $ok ? 0 : 1;
		}
		return $out;
	}

	private static function stamp( object $acct, int $at ): void {
		global $wpdb;
		$acct->folders_at = gmdate( 'Y-m-d H:i:s', $at );
		$wpdb->update( self::t_acct(), array( 'folders_at' => $acct->folders_at ), array( 'id' => (int) $acct->id ), array( '%s' ), array( '%d' ) );
	}

	// ── how far each was read ───────────────────────────────────────

	/**
	 * The folders to read, in the order to read them: Inbox and Sent first, so that new mail comes at every turn, then the
	 * one that has waited longest. A pass that runs out of time so goes on with the others next time.
	 *
	 * @return object[]
	 */
	public static function to_read( int $account_id ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT id, account_id, ms_folder_id, folder_hash, display_name, well_known, delta_cursor, backfill_status, backfill_cursor, last_synced_at, second_look_at
			 FROM ' . self::t() . ' WHERE account_id = %d AND is_tracked = 1 ORDER BY last_synced_at, id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
			$account_id
		) );
		$first = array( 'inbox' => 0, 'sent' => 1, 'other' => 2 );
		usort( $rows, static function ( $a, $b ) use ( $first ) { // usort() keeps the order of equals
			return $first[ self::label( (string) $a->well_known, (string) $a->display_name ) ] <=> $first[ self::label( (string) $b->well_known, (string) $b->display_name ) ];
		} );
		return array_values( array_filter( $rows, static function ( $f ) { return '' !== (string) $f->ms_folder_id; } ) );
	}

	/** Note how far a folder was read. $set: columns of its row. The row in hand follows. */
	public static function note( object $folder, array $set ): void {
		global $wpdb;
		foreach ( $set as $k => $v ) {
			$folder->$k = $v;
		}
		$wpdb->update( self::t(), $set, array( 'id' => (int) $folder->id ), array_fill( 0, count( $set ), '%s' ), array( '%d' ) );
	}

	/** The mailbox has no such folder any more: its mail leaves the index with it. Should it come back, it is read anew. */
	public static function gone( int $account_id, int $folder_id, string $hash ): void {
		global $wpdb;
		self::start_over( $account_id, $folder_id, $hash );
		$wpdb->update( self::t(), array( 'is_tracked' => 0, 'excluded_reason' => 'system:removed' ), array( 'id' => $folder_id ), array( '%d', '%s' ), array( '%d' ) );
	}

	/** Nothing of this folder is in the index any more, and nothing of it was read. */
	private static function start_over( int $account_id, int $folder_id, string $hash ): void {
		global $wpdb;
		ZIB_Ingest::forget_folder( $account_id, $hash );
		$wpdb->update( self::t(), self::UNREAD, array( 'id' => $folder_id ), null, array( '%d' ) );
	}

	/** A folder that was never read. */
	const UNREAD = array( 'delta_cursor' => null, 'backfill_status' => 'pending', 'backfill_cursor' => null, 'last_synced_at' => null, 'second_look_at' => null );

	/** Every folder of every mailbox is unread again; the list of folders stays. */
	public static function all_unread(): void {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . self::t() . " SET delta_cursor = NULL, backfill_status = 'pending', backfill_cursor = NULL, last_synced_at = NULL, second_look_at = NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
	}

	/** Are the kept months of every folder of this mailbox read? */
	public static function all_read( int $account_id ): bool {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, SUM( CASE WHEN backfill_status = %s THEN 1 ELSE 0 END ) AS done FROM ' . self::t() . ' WHERE account_id = %d AND is_tracked = 1', 'done', $account_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
		return $r && (int) $r->n > 0 && (int) $r->n === (int) $r->done;
	}

	/** The mailbox was disconnected, or is indexed afresh: its folders are found again when they are needed. */
	public static function forget( int $account_id ): void {
		global $wpdb;
		$wpdb->delete( self::t(), array( 'account_id' => $account_id ), array( '%d' ) );
		$wpdb->update( self::t_acct(), array( 'folders_at' => null ), array( 'id' => $account_id ), array( '%s' ), array( '%d' ) );
	}

	// ── lists for people ────────────────────────────────────────────

	/**
	 * Everything there is to know of a person's folders, in the order the app lists them: Inbox, Sent, Drafts, Archive, Junk,
	 * Deleted Items, then the others by name. `name` is the way to the folder ("Customers / Springfield"); a folder of the
	 * mail program itself is listed last.
	 *
	 * @return array[] { hash, name, well_known, known (the fixed name, also where only the name tells it), label, items, indexed, tracked, reason, state }
	 */
	public static function of_owner( int $owner_user_id ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT f.folder_hash, f.parent_ms_id, f.display_name, f.well_known, f.total_items, f.is_tracked, f.excluded_reason, f.backfill_status
			 FROM ' . self::t() . ' f INNER JOIN ' . self::t_acct() . ' a ON a.id = f.account_id WHERE a.owner_user_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table names
			$owner_user_id
		) );
		if ( ! $rows ) {
			return array();
		}
		$indexed = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT folder_hash, COUNT(*) AS n FROM ' . self::t_msg() . ' WHERE owner_user_id = %d GROUP BY folder_hash', $owner_user_id ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
			$indexed[ (string) $r->folder_hash ] = (int) $r->n;
		}
		$by  = array();
		foreach ( $rows as $r ) {
			$by[ (string) $r->folder_hash ] = array( 'name' => (string) $r->display_name, 'parent' => md5( (string) $r->parent_ms_id ) );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$hash  = (string) $r->folder_hash;
			$known = strtolower( (string) $r->well_known );
			if ( '' === $known ) {
				$known = array( 'inbox' => 'inbox', 'sent items' => 'sentitems', 'drafts' => 'drafts', 'archive' => 'archive', 'junk email' => 'junkemail', 'deleted items' => 'deleteditems' )[ strtolower( (string) $r->display_name ) ] ?? '';
			}
			$out[] = array(
				'hash'       => $hash,
				'name'       => self::path( $by, $hash ),
				'well_known' => (string) $r->well_known,
				'known'      => $known,
				'label'      => self::label( (string) $r->well_known, (string) $r->display_name ),
				'items'      => (int) $r->total_items,
				'indexed'    => $indexed[ $hash ] ?? 0,
				'tracked'    => (bool) $r->is_tracked,
				'reason'     => (string) $r->excluded_reason,
				'state'      => (string) $r->backfill_status,
			);
		}
		$rank = static function ( array $f ): int {
			return 0 === strpos( $f['reason'], 'system:' ) ? 99 : ( self::ORDER[ $f['known'] ] ?? 50 );
		};
		usort( $out, static function ( $a, $b ) use ( $rank ) {
			return $rank( $a ) <=> $rank( $b ) ?: strnatcasecmp( remove_accents( $a['name'] ), remove_accents( $b['name'] ) );
		} );
		return $out;
	}

	/**
	 * What each folder of a person is called, the way to it included.
	 *
	 * @return array<string,string> hash => "Customers / Springfield"
	 */
	public static function paths( int $owner_user_id ): array {
		global $wpdb;
		$by = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT f.folder_hash, f.parent_ms_id, f.display_name FROM ' . self::t() . ' f INNER JOIN ' . self::t_acct() . ' a ON a.id = f.account_id WHERE a.owner_user_id = %d', $owner_user_id ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table names
			$by[ (string) $r->folder_hash ] = array( 'name' => (string) $r->display_name, 'parent' => md5( (string) $r->parent_ms_id ) );
		}
		$out = array();
		foreach ( array_keys( $by ) as $hash ) {
			$out[ (string) $hash ] = self::path( $by, (string) $hash );
		}
		return $out;
	}

	/** "Customers / Springfield": the names from the top down to a folder. PURE. */
	private static function path( array $by, string $hash ): string {
		$names = array();
		for ( $deep = 0; isset( $by[ $hash ] ) && $deep < 10; $deep++ ) {
			array_unshift( $names, trim( $by[ $hash ]['name'] ) );
			$hash = $by[ $hash ]['parent'];
		}
		return implode( ' / ', array_filter( $names, 'strlen' ) );
	}

	/**
	 * The folder a person may move a message to, by what the app sent: a fixed name, or the hash of a folder of THIS
	 * mailbox. Null for anything else: another mailbox's folder, one of the mail program's own, one that is gone.
	 *
	 * @return array{id:string,row:object|null}|null id: what Microsoft is told; row: the folder's row, when it is known
	 */
	public static function destination( int $account_id, string $asked ): ?array {
		global $wpdb;
		$asked = strtolower( trim( $asked ) );
		if ( in_array( $asked, array( 'inbox', 'archive', 'junkemail', 'deleteditems' ), true ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE account_id = %d AND well_known = %s', $account_id, $asked ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
			return array( 'id' => $asked, 'row' => $row ? $row : null );
		}
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $asked ) ) {
			return null;
		}
		$row = self::by_hash( $account_id, $asked );
		return $row && '' !== (string) $row->ms_folder_id && 0 !== strpos( (string) $row->excluded_reason, 'system:' )
			? array( 'id' => (string) $row->ms_folder_id, 'row' => $row ) : null;
	}

	/** A folder of this mailbox by the hash of its id. */
	public static function by_hash( int $account_id, string $hash ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE account_id = %d AND folder_hash = %s', $account_id, $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
		return is_object( $row ) ? $row : null;
	}

	private static function clip( string $s ): string {
		return mb_substr( wp_check_invalid_utf8( $s, true ), 0, 255, 'UTF-8' );
	}

	private static function log( string $msg ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZIB Folders: ' . $msg );
		}
	}
}
