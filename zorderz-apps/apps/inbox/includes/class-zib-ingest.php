<?php
/**
 * ZIB_Ingest — reads the mail each person chose to index into the site's own index.
 *
 * FLOW (per 'ok' account whose index_mode != 'none', on the sync cron):
 *   1. Initialize forward-sync cursors at "now" (delta) once.
 *   2. Backfill the history window (ZIB_Settings::history_months()) in bounded page batches (Inbox + Sent).
 *   3. Forward-sync via delta each tick; honor upstream removals.
 * With every folder read (ZIB_Folders) the same three happen folder by folder, each folder with a place of its own, inside
 * a time budget: what is not reached waits for the next tick. A fourth, twice a day, looks through the last two weeks of
 * each folder for what the other three missed.
 * For every message: dedupe (seen) → classify from participants →
 * keep_for_mode? → if not, record a CONTENT-FREE 'excluded' seen row and stop;
 * if yes, TWO-STAGE fetch the body, encrypt it (ZIB_Crypto), store.
 *
 * cron_all() does nothing unless BOTH the feature flag and the separate indexing
 * switch (ZIB_Settings::ingest_enabled()) are on.
 *
 * normalize_graph_message() is PURE (no WP/Graph) so the parse + participant
 * extraction is unit-testable.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Ingest {

	const MAX_BACKFILL_PAGES_PER_TICK = 4;   // ~100 messages/account/tick
	const MAX_DELTA_PAGES             = 10;
	const PRIME_PAGES                 = 80;   // Max metadata pages per folder per priming burst
	const PRIME_BUDGET                = 120;  // Wall-clock seconds for one prime_all pass
	const PRIME_DELAY                 = 75;   // Seconds between bursts (< the ~9-min skiptoken TTL)
	const FOLDERS                     = array( 'inbox', 'sent' );

	// Every folder read (ZIB_Folders::on()):
	const FOLDER_SYNC_BUDGET = 90;                   // seconds one mailbox may take in one tick
	const TICK_SYNC_BUDGET   = 150;                  // seconds all mailboxes together may take: many hosts end a request at three minutes
	const SECOND_LOOK_EVERY  = 12 * HOUR_IN_SECONDS; // per folder
	const SECOND_LOOK_DAYS   = 14;
	const SECOND_LOOK_PAGES  = 3;                    // per folder and look

	// ── tables ──────────────────────────────────────────────────────
	private static function t_acct(): string { global $wpdb; return $wpdb->prefix . 'zib_accounts'; }
	private static function t_msg(): string { global $wpdb; return $wpdb->prefix . 'zib_messages'; }
	private static function t_party(): string { global $wpdb; return $wpdb->prefix . 'zib_participants'; }
	private static function t_seen(): string { global $wpdb; return $wpdb->prefix . 'zib_seen'; }

	// ── cron entry ──────────────────────────────────────────────────

	/** Sync every eligible account. Feature + ingest gated, self-locking, fail-soft. */
	public static function cron_all(): void {
		if ( ! ZIB_Settings::feature_enabled() ) {
			return;
		}
		$do_ingest = ZIB_Settings::ingest_enabled();
		$do_enrich = ZIB_Settings::enrich_enabled() && class_exists( 'ZIB_Enrich' );
		if ( ! $do_ingest && ! $do_enrich ) {
			return;
		}
		if ( get_transient( 'zib_ingest_running' ) ) {
			return;
		}
		set_transient( 'zib_ingest_running', 1, 4 * MINUTE_IN_SECONDS );
		try {
			if ( $do_ingest && ZIB_Folders::on() ) {
				self::sync_all_folders();
			} elseif ( $do_ingest ) {
				foreach ( self::eligible_accounts() as $acct ) {
					if ( self::waiting( $acct ) ) {
						continue;
					}
					try {
						self::sync_account( $acct );
					} catch ( \Throwable $e ) {
						self::log( 'account ' . (int) $acct->id . ' sync error: ' . $e->getMessage() );
					}
				}
			}
			// Enrich already-indexed mail in bounded batches (runs even with
			// forward ingest paused, so the owner can enrich the existing index alone).
			if ( $do_enrich ) {
				try {
					ZIB_Enrich::backfill_batch();
				} catch ( \Throwable $e ) {
					self::log( 'enrich backfill error: ' . $e->getMessage() );
				}
			}
		} finally {
			delete_transient( 'zib_ingest_running' );
		}
	}

	// ── priming: drain the initial enumeration to a stable anchor, cheaply ──

	/**
	 * When delta_init returns a nextLink ENUMERATION rather than an empty "now" anchor,
	 * walk it to the deltaLink in bounded, METADATA-ONLY, time-boxed bursts, self-rescheduling a
	 * fast follow-up (< the skiptoken TTL) until anchored. No body fetches — history is the
	 * backfill's job — so a huge enumeration converges across bursts, each short enough for a host that ends a request
	 * after about three minutes. Runs on the 'zib_prime_sync' single-event hook. Feature/ingest gated, locked.
	 */
	public static function prime_all(): void {
		if ( ! ZIB_Settings::feature_enabled() || ! ZIB_Settings::ingest_enabled() ) {
			return;
		}
		if ( get_transient( 'zib_priming_running' ) ) {
			return;
		}
		set_transient( 'zib_priming_running', 1, 3 * MINUTE_IN_SECONDS );
		$deadline = microtime( true ) + self::PRIME_BUDGET;
		$more     = false;
		try {
			$every = ZIB_Folders::on();
			foreach ( self::eligible_accounts() as $acct ) {
				foreach ( $every ? ZIB_Folders::to_read( (int) $acct->id ) : self::FOLDERS as $folder ) {
					if ( microtime( true ) >= $deadline ) { $more = true; break 2; }
					if ( 'priming' === ( $every ? self::prime_a_folder( $acct, $folder, $deadline ) : self::prime_folder( $acct, $folder, $deadline ) ) ) { $more = true; }
				}
			}
		} catch ( \Throwable $e ) {
			self::log( 'prime error: ' . $e->getMessage() );
			$more = true;
		} finally {
			delete_transient( 'zib_priming_running' );
		}
		if ( $more ) {
			self::prime_soon();
		}
	}

	/** The next priming burst, unless one is waiting already. */
	private static function prime_soon(): void {
		if ( ! wp_next_scheduled( 'zib_prime_sync' ) ) {
			wp_schedule_single_event( time() + self::PRIME_DELAY, 'zib_prime_sync' );
		}
	}

	/** Is this place a stable one ("tell me what changed since")? Else the list that leads to it is still being walked. */
	private static function anchored( string $cursor ): bool {
		return false !== stripos( $cursor, 'deltatoken=' );
	}

	/** The same for one folder of many: walk on where the last burst stopped. A folder nobody has begun is begun by its pass. */
	private static function prime_a_folder( $acct, object $folder, float $deadline ): string {
		$cursor = (string) $folder->delta_cursor;
		if ( '' === $cursor || self::anchored( $cursor ) ) {
			return 'idle';
		}
		for ( $i = 0; $i < self::PRIME_PAGES && microtime( true ) < $deadline; $i++ ) {
			if ( self::waiting( $acct ) ) {
				return 'priming';
			}
			$res = ZIB_Graph::delta_page( (int) $acct->id, $cursor );
			if ( is_wp_error( $res ) ) {
				self::folder_trouble( $acct, $folder, $res, 'priming' );
				return self::waiting( $acct ) ? 'priming' : 'error';
			}
			$cursor = '' !== $res['next'] ? $res['next'] : $res['delta'];
			ZIB_Folders::note( $folder, array( 'delta_cursor' => $cursor ) );
			if ( '' === $res['next'] ) {
				return 'anchored';
			}
		}
		return 'priming';
	}

	/** Drain one folder's enumeration toward the deltaLink, metadata-only, until PRIME_PAGES or the
	 *  shared wall-clock deadline. Returns 'anchored' | 'priming' | 'idle' | 'error'. */
	private static function prime_folder( $acct, string $folder, float $deadline ): string {
		$acct_id = (int) $acct->id;
		$cursor  = ( 'inbox' === $folder ) ? (string) $acct->delta_inbox_cursor : (string) $acct->delta_sent_cursor;
		if ( '' === $cursor ) {
			$c = ZIB_Graph::delta_init( $acct_id, $folder );
			if ( is_wp_error( $c ) ) { self::log( 'prime acct ' . $acct_id . ' ' . $folder . ': init ' . $c->get_error_code() ); return 'error'; }
			self::save_cursor( $acct_id, $folder, $c ); $cursor = $c;
		}
		if ( self::anchored( $cursor ) ) {
			return 'idle'; // already anchored — normal run_delta owns it
		}
		$pages = 0;
		for ( $i = 0; $i < self::PRIME_PAGES && microtime( true ) < $deadline; $i++ ) {
			$res = ZIB_Graph::delta_page( $acct_id, $cursor );
			if ( is_wp_error( $res ) ) {
				$code = $res->get_error_code();
				if ( 'zib_delta_invalid' === $code || 'zib_graph_410' === $code ) {
					self::save_cursor( $acct_id, $folder, '' ); // restart the walk next burst
					self::log( 'prime acct ' . $acct_id . ' ' . $folder . ': cursor expired mid-prime — restart' );
				} else {
					self::log( 'prime acct ' . $acct_id . ' ' . $folder . ': ' . $code );
				}
				return 'error';
			}
			$pages++;
			if ( '' !== $res['next'] ) {
				$cursor = $res['next'];
				self::save_cursor( $acct_id, $folder, $cursor ); // persist each page — the next burst resumes HERE
				continue;
			}
			if ( '' !== $res['delta'] ) {
				self::save_cursor( $acct_id, $folder, $res['delta'] );
			}
			self::log( 'primed acct ' . $acct_id . ' ' . $folder . ': anchored (drained ' . $pages . ' page(s) this burst)' );
			return 'anchored';
		}
		self::log( 'prime acct ' . $acct_id . ' ' . $folder . ': +' . $pages . ' page(s), still priming — resume in ' . self::PRIME_DELAY . 's' );
		return 'priming';
	}

	/** @return array<int,object> accounts that are ok and actually indexing. */
	public static function eligible_accounts(): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			"SELECT * FROM " . self::t_acct() . " WHERE status = 'ok' AND index_mode <> 'none'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	// ── per-account sync ────────────────────────────────────────────

	public static function sync_account( $acct ): void {
		$acct_id = (int) $acct->id;

		// 1) Initialize delta cursors at "now" once (best-effort; retried later).
		if ( '' === (string) $acct->delta_inbox_cursor ) {
			$c = ZIB_Graph::delta_init( $acct_id, 'inbox' );
			if ( ! is_wp_error( $c ) ) { self::save_cursor( $acct_id, 'inbox', $c ); $acct->delta_inbox_cursor = $c; }
			else { self::log( 'delta_init acct ' . $acct_id . ' inbox: ' . $c->get_error_code() ); }
		}
		if ( '' === (string) $acct->delta_sent_cursor ) {
			$c = ZIB_Graph::delta_init( $acct_id, 'sent' );
			if ( ! is_wp_error( $c ) ) { self::save_cursor( $acct_id, 'sent', $c ); $acct->delta_sent_cursor = $c; }
			else { self::log( 'delta_init acct ' . $acct_id . ' sent: ' . $c->get_error_code() ); }
		}

		// 2) Backfill the history window in a bounded batch.
		if ( in_array( (string) $acct->backfill_status, array( 'pending', 'running' ), true ) ) {
			self::run_backfill_batch( $acct );
		}

		// 3) Forward delta each folder.
		foreach ( self::FOLDERS as $folder ) {
			if ( self::waiting( $acct ) ) {
				return; // the mail service asked for a pause meanwhile
			}
			self::run_delta( $acct, $folder );
		}
	}

	private static function window_iso( $acct ): string {
		$ws = (string) $acct->window_start;
		if ( '' === $ws ) {
			$ws = gmdate( 'Y-m-d H:i:s', strtotime( '-' . ZIB_Settings::history_months() . ' months' ) );
		}
		return str_replace( ' ', 'T', $ws ) . 'Z';
	}

	private static function run_backfill_batch( $acct ): void {
		global $wpdb;
		$acct_id = (int) $acct->id;
		$state   = json_decode( (string) $acct->backfill_cursor, true );
		if ( ! is_array( $state ) || empty( $state['folder'] ) ) {
			$state = array( 'folder' => 'inbox', 'next' => '' );
		}
		$wpdb->update( self::t_acct(), array( 'backfill_status' => 'running' ), array( 'id' => $acct_id ), array( '%s' ), array( '%d' ) );

		$since = self::window_iso( $acct );
		for ( $page = 0; $page < self::MAX_BACKFILL_PAGES_PER_TICK; $page++ ) {
			$res = ZIB_Graph::backfill_page( $acct_id, (string) $state['folder'], $since, (string) $state['next'] );
			if ( is_wp_error( $res ) ) {
				self::log( 'backfill ' . $state['folder'] . ' acct ' . $acct_id . ': ' . $res->get_error_code() );
				self::save_backfill( $acct_id, $state ); // resume next tick
				return;
			}
			foreach ( $res['messages'] as $m ) {
				if ( 'stop' === self::ingest_one( $acct, $m, (string) $state['folder'] ) ) {
					self::save_backfill( $acct_id, $state ); // this page once more next time; what is known is not asked for again
					return;
				}
			}
			if ( '' !== $res['next'] ) {
				$state['next'] = $res['next'];
				continue;
			}
			// Folder exhausted → advance.
			if ( 'inbox' === $state['folder'] ) {
				$state = array( 'folder' => 'sent', 'next' => '' );
				continue;
			}
			// Both folders done.
			$wpdb->update( self::t_acct(), array( 'backfill_status' => 'done', 'backfill_cursor' => '', 'last_synced_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $acct_id ), array( '%s', '%s', '%s' ), array( '%d' ) );
			self::log( 'backfill complete acct ' . $acct_id );
			return;
		}
		self::save_backfill( $acct_id, $state );
	}

	private static function run_delta( $acct, string $folder ): void {
		global $wpdb;
		$acct_id = (int) $acct->id;
		$cursor  = ( 'inbox' === $folder ) ? (string) $acct->delta_inbox_cursor : (string) $acct->delta_sent_cursor;
		if ( '' === $cursor ) {
			return; // not initialized yet (delta_init runs in sync_account)
		}
		// A skiptoken cursor means the initial "latest" enumeration is still being walked (priming), not
		// incremental delta. Fetching a body for every one of those pages can outlast the request, so the
		// metadata-only prime pass does it (bounded, self-rescheduled in fast bursts) and no body is read here.
		if ( ! self::anchored( $cursor ) ) {
			self::prime_soon();
			return;
		}
		$pulled = 0; $removed_n = 0;
		for ( $i = 0; $i < self::MAX_DELTA_PAGES; $i++ ) {
			$res = ZIB_Graph::delta_page( $acct_id, $cursor );
			if ( is_wp_error( $res ) ) {
				$code = $res->get_error_code();
				// A 410 / invalid delta token NEVER clears on retry: Graph requires a full re-sync. Reset the cursor
				// so delta starts again next tick, and re-arm the bounded, dedupe-guarded backfill so mail that
				// arrived in between is read too (wp_zib_seen absorbs the overlap: no dupes, no loss).
				if ( 'zib_delta_invalid' === $code || 'zib_graph_410' === $code ) {
					self::save_cursor( $acct_id, $folder, '' );
					// Re-arm the history backfill ONCE, and only when it had COMPLETED: a cursor can expire several
					// times during the first sync, and each restart would begin the history again.
					$rearmed = false;
					if ( 'done' === (string) $acct->backfill_status ) {
						$wpdb->update( self::t_acct(), array( 'backfill_status' => 'pending', 'backfill_cursor' => '' ), array( 'id' => $acct_id ), array( '%s', '%s' ), array( '%d' ) );
						$acct->backfill_status = 'pending';
						$rearmed = true;
					}
					self::log( 'delta acct ' . $acct_id . ' ' . $folder . ': cursor expired (' . $code . ') — reset' . ( $rearmed ? ' + backfill re-armed' : '' ) . '; resync next tick' );
				} else {
					self::log( 'delta acct ' . $acct_id . ' ' . $folder . ': ' . $code . ' — cursor kept, retry next tick' );
				}
				return;
			}
			foreach ( $res['removed'] as $rid ) {
				self::delete_by_ms_id( $acct_id, $rid );
				$removed_n++;
			}
			foreach ( $res['items'] as $m ) {
				if ( 'stop' === self::ingest_one( $acct, $m, $folder, true ) ) {
					return; // its place is kept: this page once more next time
				}
				$pulled++;
			}
			if ( '' !== $res['next'] ) {
				$cursor = $res['next'];
				self::save_cursor( $acct_id, $folder, $cursor ); // Persist progress — a budget stop / mid-tick timeout resumes HERE, not from the start
				continue;
			}
			if ( '' !== $res['delta'] ) {
				self::save_cursor( $acct_id, $folder, $res['delta'] );
			}
			$wpdb->update( self::t_acct(), array( 'last_synced_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $acct_id ), array( '%s' ), array( '%d' ) );
			if ( $pulled > 0 || $removed_n > 0 ) {
				self::log( 'delta acct ' . $acct_id . ' ' . $folder . ': pulled ' . $pulled . ' new, ' . $removed_n . ' removed' );
			}
			return;
		}
		self::log( 'delta acct ' . $acct_id . ' ' . $folder . ': page budget reached — resuming next tick (pulled ' . $pulled . ' so far)' );
	}

	// ── every folder ────────────────────────────────────────────────

	/**
	 * One tick for all mailboxes, the one that has waited longest first. They share the tick: each gets an equal part, never
	 * less than half a minute, and those that find no time left are first next time.
	 */
	private static function sync_all_folders(): void {
		global $wpdb;
		$accts = self::eligible_accounts();
		usort( $accts, static function ( $a, $b ) { return strcmp( (string) $a->turn_at, (string) $b->turn_at ); } );
		$end   = microtime( true ) + self::TICK_SYNC_BUDGET;
		$share = max( 30.0, min( (float) self::FOLDER_SYNC_BUDGET, floor( self::TICK_SYNC_BUDGET / max( 1, count( $accts ) ) ) ) );
		foreach ( $accts as $acct ) {
			if ( microtime( true ) >= $end ) {
				return;
			}
			if ( self::waiting( $acct ) ) {
				continue;
			}
			$wpdb->update( self::t_acct(), array( 'turn_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $acct->id ), array( '%s' ), array( '%d' ) );
			try {
				self::sync_account_folders( $acct, min( $end, microtime( true ) + $share ) );
			} catch ( \Throwable $e ) {
				self::log( 'account ' . (int) $acct->id . ' folder sync error: ' . $e->getMessage() );
			}
		}
	}

	/** One mailbox: first what is new in every folder, then the kept months of those not read yet, then the second look. */
	private static function sync_account_folders( object $acct, float $deadline ): void {
		global $wpdb;
		$id = (int) $acct->id;
		ZIB_Folders::look_if_due( $acct );
		$folders = ZIB_Folders::to_read( $id );
		if ( ! $folders ) {
			return; // the list could not be read yet
		}
		$steps = array(
			static function ( $f ) use ( $acct, $deadline ) { self::folder_changes( $acct, $f, $deadline ); },
			static function ( $f ) use ( $acct, $deadline ) { self::folder_history( $acct, $f, $deadline ); },
			static function ( $f ) use ( $acct, $deadline ) { self::folder_second_look( $acct, $f, $deadline ); },
		);
		foreach ( $steps as $step ) {
			foreach ( $folders as $f ) {
				if ( microtime( true ) >= $deadline || self::waiting( $acct ) ) {
					break 2;
				}
				if ( empty( $f->is_gone ) ) {
					$step( $f );
				}
			}
		}
		// The mailbox's own row says it in one word, for the page and the roster.
		$wpdb->update( self::t_acct(), array( 'backfill_status' => ZIB_Folders::all_read( $id ) ? 'done' : 'running', 'last_synced_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ), array( '%s', '%s' ), array( '%d' ) );
	}

	/** What changed in one folder since the last time: new mail in, moved and deleted mail out, read or unread. */
	private static function folder_changes( object $acct, object $f, float $deadline ): void {
		$id = (int) $acct->id;
		ZIB_Folders::note( $f, array( 'last_synced_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // its turn, whatever comes of it
		if ( '' === (string) $f->delta_cursor ) {
			$c = ZIB_Graph::delta_init_folder( $id, (string) $f->ms_folder_id );
			if ( is_wp_error( $c ) ) {
				self::folder_trouble( $acct, $f, $c, 'start' );
				return;
			}
			ZIB_Folders::note( $f, array( 'delta_cursor' => $c ) );
		}
		if ( ! self::anchored( (string) $f->delta_cursor ) ) {
			self::prime_soon(); // as in run_delta(): the long list is walked in bursts of its own, without a body
			return;
		}
		$place  = ZIB_Folders::place( $f );
		$pulled = 0;
		$gone   = 0;
		for ( $i = 0; $i < self::MAX_DELTA_PAGES && microtime( true ) < $deadline; $i++ ) {
			$res = ZIB_Graph::delta_page( $id, (string) $f->delta_cursor );
			if ( is_wp_error( $res ) ) {
				self::folder_trouble( $acct, $f, $res, 'changes' );
				return;
			}
			foreach ( $res['removed'] as $ms_id ) {
				self::left_folder( $id, (string) $ms_id, $place['hash'] );
				$gone++;
			}
			foreach ( $res['items'] as $m ) {
				if ( microtime( true ) >= $deadline || 'stop' === self::ingest_one( $acct, $m, $place['label'], true, $place ) ) {
					return; // the place stays before this page: it is read again next time, and what is known is passed over
				}
				$pulled++;
			}
			$cursor = '' !== $res['next'] ? $res['next'] : $res['delta'];
			if ( '' !== $cursor ) {
				ZIB_Folders::note( $f, array( 'delta_cursor' => $cursor ) );
			}
			if ( '' === $res['next'] ) {
				break;
			}
		}
		if ( $pulled || $gone ) {
			self::log( 'acct ' . $id . ' folder ' . (int) $f->id . ': ' . $pulled . ' new or changed, ' . $gone . ' left' );
		}
	}

	/** The kept months of one folder, a few pages at a time. */
	private static function folder_history( object $acct, object $f, float $deadline ): void {
		if ( ! in_array( (string) $f->backfill_status, array( 'pending', 'running' ), true ) ) {
			return;
		}
		$since = self::window_iso( $acct );
		$place = ZIB_Folders::place( $f );
		for ( $page = 0; $page < self::MAX_BACKFILL_PAGES_PER_TICK && microtime( true ) < $deadline; $page++ ) {
			$res = ZIB_Graph::backfill_page_folder( (int) $acct->id, (string) $f->ms_folder_id, $since, (string) $f->backfill_cursor );
			if ( is_wp_error( $res ) ) {
				self::folder_trouble( $acct, $f, $res, 'history' );
				if ( '' !== (string) $f->backfill_cursor && in_array( $res->get_error_code(), array( 'zib_graph_400', 'zib_delta_invalid' ), true ) ) {
					ZIB_Folders::note( $f, array( 'backfill_cursor' => '' ) ); // the next page's address is no good any more: from the top, past what is known
				}
				return;
			}
			foreach ( $res['messages'] as $m ) {
				if ( microtime( true ) >= $deadline || 'stop' === self::ingest_one( $acct, $m, $place['label'], false, $place ) ) {
					return; // the place stays before this page
				}
			}
			if ( '' === $res['next'] ) {
				ZIB_Folders::note( $f, array( 'backfill_status' => 'done', 'backfill_cursor' => '', 'second_look_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // just looked through
				self::log( 'acct ' . (int) $acct->id . ' folder ' . (int) $f->id . ': history read' );
				return;
			}
			ZIB_Folders::note( $f, array( 'backfill_status' => 'running', 'backfill_cursor' => $res['next'] ) );
		}
	}

	/**
	 * The last two weeks of one folder once more, twice a day: a message moved at an unlucky moment between two folders can be
	 * reported by neither. Only the list is read; a body only for a message that is missing.
	 */
	private static function folder_second_look( object $acct, object $f, float $deadline ): void {
		$at = '' !== (string) $f->second_look_at ? (int) strtotime( $f->second_look_at . ' UTC' ) : 0;
		if ( 'done' !== (string) $f->backfill_status || time() - $at < self::SECOND_LOOK_EVERY ) {
			return;
		}
		$since = gmdate( 'Y-m-d\TH:i:s\Z', time() - self::SECOND_LOOK_DAYS * DAY_IN_SECONDS );
		$place = ZIB_Folders::place( $f );
		$next  = '';
		$found = 0;
		for ( $page = 0; $page < self::SECOND_LOOK_PAGES; $page++ ) {
			$res = ZIB_Graph::backfill_page_folder( (int) $acct->id, (string) $f->ms_folder_id, $since, $next );
			if ( is_wp_error( $res ) ) {
				self::folder_trouble( $acct, $f, $res, 'second look' );
				return;
			}
			foreach ( $res['messages'] as $m ) {
				$r = microtime( true ) >= $deadline ? 'stop' : self::ingest_one( $acct, $m, $place['label'], false, $place );
				if ( 'stop' === $r ) {
					return; // this folder is looked at again next time
				}
				$found += 'stored' === $r ? 1 : 0;
			}
			$next = $res['next'];
			if ( '' === $next ) {
				break;
			}
		}
		ZIB_Folders::note( $f, array( 'second_look_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		if ( $found ) {
			self::log( 'acct ' . (int) $acct->id . ' folder ' . (int) $f->id . ': the second look found ' . $found );
		}
	}

	/** A request about a folder failed. What is known of the folder and its place stay, but for a folder that is gone and a place that died. */
	private static function folder_trouble( object $acct, object $f, WP_Error $e, string $doing ): void {
		$code = (string) $e->get_error_code();
		self::log( 'acct ' . (int) $acct->id . ' folder ' . (int) $f->id . ' (' . $doing . '): ' . $code );
		if ( 'zib_graph_404' === $code ) {
			ZIB_Folders::gone( (int) $acct->id, (int) $f->id, (string) $f->folder_hash );
			$f->is_gone = true;
		} elseif ( 'zib_delta_invalid' === $code ) {
			// It never recovers by itself: start again from now, and read the kept months once more for what came in between.
			ZIB_Folders::note( $f, array( 'delta_cursor' => '' ) + ( 'done' === (string) $f->backfill_status ? array( 'backfill_status' => 'pending', 'backfill_cursor' => '' ) : array() ) );
		} else {
			self::slow_down( $acct, $e );
		}
	}

	/**
	 * Did Microsoft ask to be left alone (429, or any answer that names a time)? Then this mailbox waits as long as it was
	 * asked to, a minute at least and an hour at most, and nothing more is asked for it until then.
	 */
	public static function slow_down( object $acct, WP_Error $e ): bool {
		global $wpdb;
		$data = $e->get_error_data();
		$wait = ZIB_Graph::retry_after();
		if ( 'zib_graph_transient' !== $e->get_error_code() || ( $wait <= 0 && 429 !== ( is_array( $data ) ? (int) ( $data['http'] ?? 0 ) : 0 ) ) ) {
			return false;
		}
		$acct->wait_until = gmdate( 'Y-m-d H:i:s', time() + max( MINUTE_IN_SECONDS, min( $wait, HOUR_IN_SECONDS ) ) );
		$wpdb->update( self::t_acct(), array( 'wait_until' => $acct->wait_until ), array( 'id' => (int) $acct->id ), array( '%s' ), array( '%d' ) );
		return true;
	}

	/** Is this mailbox to be left alone for now? */
	public static function waiting( object $acct ): bool {
		return ! empty( $acct->wait_until ) && strcmp( (string) $acct->wait_until, gmdate( 'Y-m-d H:i:s' ) ) > 0;
	}

	// ── one message ─────────────────────────────────────────────────

	/**
	 * Index one message, once.
	 *
	 * @param bool  $refresh from the delta, where a message already indexed carries its read state again
	 * @param array $place   the folder it was found in (ZIB_Folders::place()), when every folder is read; else empty
	 * @return string stored | known | left-out | unread (its body cannot be read, or the row could not be stored) | stop (the
	 *                mailbox cannot be read now: ask nothing more, and begin with this message next time)
	 */
	public static function ingest_one( $acct, array $m, string $folder, bool $refresh = false, array $place = array() ): string {
		$acct_id = (int) $acct->id;
		$norm    = self::normalize_graph_message( $m, $folder, $place, array( (string) ( $acct->upn ?? '' ), (string) ( $acct->email_label ?? '' ) ) );
		if ( '' === $norm['ms_message_id'] ) {
			return 'unread';
		}
		$known = self::seen_exists( $acct_id, $norm['ms_message_id'] );
		if ( $known && $place ) {
			if ( self::still_the_same( $acct_id, $norm, $place, $refresh ) ) {
				return 'known';
			}
		} elseif ( $known ) {
			// Indexed already. Delta reports a message again when it was read or unread somewhere else.
			if ( $refresh && null !== $norm['is_read'] ) {
				self::save_read( $acct_id, $norm['ms_message_id'], (int) $norm['is_read'] );
			}
			return 'known'; // dedupe
		}

		$class = ZIB_Classifier::classify_message( $norm['participant_addrs'] );

		if ( ! ZIB_Classifier::keep_for_mode( $class, (string) $acct->index_mode ) ) {
			self::record_seen( $acct_id, $norm['ms_message_id'], $class, 'excluded', $norm['received_at'] );
			return 'left-out'; // out of scope — body NEVER fetched
		}

		$body = ZIB_Graph::fetch_body( $acct_id, $norm['ms_message_id'] );
		if ( is_wp_error( $body ) ) {
			return self::no_body( $acct, $norm['ms_message_id'], $body );
		}

		if ( ! self::store_message( $acct, $norm, $class, $body, $folder ) ) {
			// Not stored, so not noted as indexed: the next fresh look at the mailbox tries it again.
			self::log( 'acct ' . $acct_id . ' ' . $folder . ': a message could not be stored' );
			return 'unread';
		}
		self::record_seen( $acct_id, $norm['ms_message_id'], $class, 'indexed', $norm['received_at'] );
		return 'stored';
	}

	/**
	 * A message's body was refused. When the mailbox cannot be read at all now (slow down, no connection, signed out), the
	 * pass stops with its place kept. A message that alone is refused stops it once; the second time it is passed over, so
	 * that one broken message never holds up a folder.
	 */
	private static function no_body( object $acct, string $ms_id, WP_Error $e ): string {
		$code = (string) $e->get_error_code();
		if ( 'zib_graph_404' === $code ) {
			return 'unread'; // deleted between the list and now
		}
		if ( self::slow_down( $acct, $e ) || 0 !== strpos( $code, 'zib_graph_' ) || 'zib_graph_401' === $code ) {
			return 'stop';
		}
		$note = 'zib_no_body_' . md5( (int) $acct->id . '|' . $ms_id );
		if ( get_transient( $note ) ) {
			return 'unread';
		}
		set_transient( $note, 1, DAY_IN_SECONDS );
		return 'stop';
	}

	/**
	 * A message whose id is known, found in this folder: is it the one in the index? Then its row follows it here when it was
	 * moved, and takes over read or unread. No when it has to be read anew: a draft that is no draft any more (it was sent,
	 * perhaps with other words), and one that came out of Junk or Deleted Items, which Stock has not heard of.
	 */
	private static function still_the_same( int $acct_id, array $norm, array $place, bool $refresh ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, folder, folder_hash, folder_name, direction FROM ' . self::t_msg() . ' WHERE account_id = %d AND ms_message_hash = %s', $acct_id, md5( $norm['ms_message_id'] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
		if ( ! $row ) {
			return true; // left out by its owner's choice: nothing of it is kept but that
		}
		$set = $refresh && null !== $norm['is_read'] ? array( 'is_read' => (int) $norm['is_read'] ) : array();
		if ( (string) $row->folder_hash !== $place['hash'] ) {
			$was = ZIB_Folders::by_hash( $acct_id, (string) $row->folder_hash );
			$was = $was ? ZIB_Folders::place( $was ) : array( 'label' => (string) $row->folder, 'name' => (string) $row->folder_name, 'known' => '' );
			if ( ( 'draft' === $row->direction && ! $place['drafts'] ) || ( ZIB_Supplier_Feed::skip_folder( $was['label'], $was['name'], $was['known'] ) && ! ZIB_Supplier_Feed::skip_folder( $place['label'], $place['name'], $place['known'] ) ) ) {
				self::drop( $acct_id, (int) $row->id, $norm['ms_message_id'] );
				return false;
			}
			$set += self::place_columns( $place );
		}
		if ( $set ) {
			$wpdb->update( self::t_msg(), $set, array( 'id' => (int) $row->id ) );
		}
		return true;
	}

	/** The columns that say where a message is. */
	private static function place_columns( array $place ): array {
		return array( 'folder' => $place['label'], 'folder_hash' => $place['hash'], 'folder_name' => self::clip( $place['name'], 255 ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * A person moved a message in the app: the index follows at once. $answer is Microsoft's, with the folder the message is in
	 * now. When that folder is not read, or not known, the message leaves the index; a folder that is read brings it back.
	 *
	 * @param object|null $to the folder's row, as far as the caller knows it
	 */
	public static function moved( int $acct_id, string $ms_id, array $answer, ?object $to ): void {
		global $wpdb;
		$to  = ZIB_Folders::by_hash( $acct_id, md5( (string) ( $answer['parentFolderId'] ?? '' ) ) ) ?? $to;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM ' . self::t_msg() . ' WHERE account_id = %d AND ms_message_hash = %s', $acct_id, md5( $ms_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
		if ( ! $row ) {
			return;
		}
		if ( ! $to || ! $to->is_tracked || (string) ( $answer['id'] ?? $ms_id ) !== $ms_id ) {
			self::drop( $acct_id, (int) $row->id, $ms_id );
			return;
		}
		$wpdb->update( self::t_msg(), self::place_columns( ZIB_Folders::place( $to ) ), array( 'id' => (int) $row->id ) );
	}

	/** A folder says that a message is not in it any more. The message goes, unless it is known to be in another folder by now. */
	private static function left_folder( int $acct_id, string $ms_id, string $folder_hash ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, folder_hash FROM ' . self::t_msg() . ' WHERE account_id = %d AND ms_message_hash = %s', $acct_id, md5( $ms_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
		if ( ! $row || (string) $row->folder_hash === $folder_hash ) {
			self::drop( $acct_id, $row ? (int) $row->id : 0, $ms_id );
		}
	}

	/** Forget a message, and that it was ever read: in whatever folder it turns up next, it is read there. */
	private static function drop( int $acct_id, int $row_id, string $ms_id ): void {
		global $wpdb;
		self::delete_row( $row_id );
		$wpdb->delete( self::t_seen(), array( 'account_id' => $acct_id, 'ms_message_hash' => md5( $ms_id ) ), array( '%d', '%s' ) );
	}

	/** Everything indexed from one folder leaves the index (the folder is gone, or is left out from now on). */
	public static function forget_folder( int $acct_id, string $folder_hash ): void {
		global $wpdb;
		if ( '' === $folder_hash ) {
			return;
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, ms_message_hash FROM ' . self::t_msg() . ' WHERE account_id = %d AND folder_hash = %s', $acct_id, $folder_hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
		foreach ( $rows as $r ) {
			self::delete_row( (int) $r->id );
			$wpdb->delete( self::t_seen(), array( 'account_id' => $acct_id, 'ms_message_hash' => (string) $r->ms_message_hash ), array( '%d', '%s' ) );
		}
	}

	/**
	 * PURE parse of a Graph message into a normalized record. No WP/Graph calls.
	 *
	 * @param array    $place ZIB_Folders::place(), when every folder is read
	 * @param string[] $own   the mailbox's own addresses: with every folder read, a message FROM one of them was sent by its
	 *                        owner, in whatever folder it lies. One that lies among the drafts was not sent: 'draft'.
	 * @return array
	 */
	public static function normalize_graph_message( array $m, string $folder, array $place = array(), array $own = array() ): array {
		$parties     = array();
		$addrs       = array();
		$from        = self::addr_of( $m['from'] ?? null );
		if ( '' !== $from['addr'] ) {
			$parties[] = array( 'role' => 'from', 'addr' => $from['addr'], 'name' => $from['name'] );
			$addrs[]   = $from['addr'];
		}
		foreach ( array( 'toRecipients' => 'to', 'ccRecipients' => 'cc' ) as $key => $role ) {
			foreach ( (array) ( $m[ $key ] ?? array() ) as $r ) {
				$a = self::addr_of( $r );
				if ( '' !== $a['addr'] ) {
					$parties[] = array( 'role' => $role, 'addr' => $a['addr'], 'name' => $a['name'] );
					$addrs[]   = $a['addr'];
				}
			}
		}

		$direction = 'sent' === $folder ? 'out' : 'in';
		if ( ! empty( $place['drafts'] ) ) {
			$direction = 'draft';
		} elseif ( $place && '' !== $from['addr'] && in_array( $from['addr'], array_map( static function ( $a ) { return strtolower( trim( (string) $a ) ); }, $own ), true ) ) {
			$direction = 'out';
		}

		return array(
			'ms_message_id'          => (string) ( $m['id'] ?? '' ), // whole, always: it is what the message is asked for by
			'ms_internet_message_id' => self::clip( (string) ( $m['internetMessageId'] ?? '' ), 255 ),
			'ms_conversation_id'     => self::clip( (string) ( $m['conversationId'] ?? '' ), 255 ),
			'folder'                 => $folder,
			'folder_hash'            => (string) ( $place['hash'] ?? '' ),
			'folder_name'            => self::clip( (string) ( $place['name'] ?? '' ), 255 ),
			'folder_known'           => (string) ( $place['known'] ?? '' ),
			'direction'              => $direction,
			'from_addr'              => $from['addr'],
			'from_name'              => $from['name'],
			'received_at'            => self::iso_to_mysql( (string) ( $m['receivedDateTime'] ?? '' ) ),
			'sent_at'                => self::iso_to_mysql( (string) ( $m['sentDateTime'] ?? '' ) ),
			'subject'                => self::clip( (string) ( $m['subject'] ?? '' ), 512 ),
			'snippet'                => self::clip( (string) ( $m['bodyPreview'] ?? '' ), 512 ),
			'has_attachments'        => ! empty( $m['hasAttachments'] ) ? 1 : 0,
			'importance'             => self::clip( (string) ( $m['importance'] ?? 'normal' ), 16 ),
			'is_read'                => isset( $m['isRead'] ) ? ( $m['isRead'] ? 1 : 0 ) : null, // null: not told, so left as it is
			'parties'                => $parties,
			'participant_addrs'      => $addrs,
			'parties_text'           => self::clip( trim( implode( ' ', array_map( function ( $p ) {
				return $p['addr'] . ' ' . $p['name'];
			}, $parties ) ) ), 2000 ),
		);
	}

	private static function addr_of( $node ): array {
		$e = is_array( $node ) && isset( $node['emailAddress'] ) ? $node['emailAddress'] : array();
		return array(
			'addr' => strtolower( trim( (string) ( $e['address'] ?? '' ) ) ),
			'name' => trim( (string) ( $e['name'] ?? '' ) ),
		);
	}

	private static function iso_to_mysql( string $iso ): ?string {
		if ( '' === $iso ) { return null; }
		$ts = strtotime( $iso );
		return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
	}

	/** At most $len characters. Whole characters: half of one is not valid text, and the row would be refused. */
	private static function clip( string $s, int $len ): string {
		$s = wp_check_invalid_utf8( $s, true );
		return ( mb_strlen( $s, 'UTF-8' ) > $len ) ? mb_substr( $s, 0, $len, 'UTF-8' ) : $s;
	}

	// ── storage ─────────────────────────────────────────────────────

	private static function store_message( $acct, array $norm, string $class, array $body, string $folder ): bool {
		global $wpdb;
		$owner = (int) $acct->owner_user_id;

		$ok = $wpdb->insert( self::t_msg(), array(
			'owner_user_id'          => $owner,
			'account_id'             => (int) $acct->id,
			'ms_message_id'          => $norm['ms_message_id'],
			'ms_message_hash'        => md5( $norm['ms_message_id'] ),
			'ms_internet_message_id' => $norm['ms_internet_message_id'],
			'ms_conversation_id'     => $norm['ms_conversation_id'],
			'folder'                 => $folder,
			'folder_hash'            => (string) ( $norm['folder_hash'] ?? '' ),
			'folder_name'            => (string) ( $norm['folder_name'] ?? '' ),
			'direction'              => $norm['direction'],
			'class'                  => $class,
			'from_addr'              => $norm['from_addr'],
			'from_name'              => $norm['from_name'],
			'received_at'            => $norm['received_at'],
			'sent_at'                => $norm['sent_at'],
			'subject'                => $norm['subject'],
			'snippet'                => $norm['snippet'],
			'parties_text'           => $norm['parties_text'],
			'body_enc'               => ZIB_Crypto::encrypt( (string) $body['content'] ),
			'body_format'            => (string) $body['format'],
			'has_attachments'        => (int) $norm['has_attachments'],
			'importance'             => $norm['importance'],
			'is_read'                => 0 === ( $norm['is_read'] ?? null ) ? 0 : 1, // not told: read
			'indexed_at'             => gmdate( 'Y-m-d H:i:s' ),
			'updated_at'             => gmdate( 'Y-m-d H:i:s' ),
		) );
		if ( false === $ok ) {
			return false;
		}
		$message_id       = (int) $wpdb->insert_id;
		$internal_domains = ZIB_Settings::internal_domains();

		foreach ( $norm['parties'] as $pt ) {
			$is_internal = ZIB_Classifier::is_internal( $pt['addr'], $internal_domains, array( 'ZIB_Classifier', 'wp_is_registered_internal' ) );
			$matched     = null;
			if ( $is_internal ) {
				if ( class_exists( 'ZDZ_Mailbox_Identity' ) ) {
					$matched = ZDZ_Mailbox_Identity::user_for_address( $pt['addr'] ) ?: null;
				} else {
					$u = get_user_by( 'email', $pt['addr'] );
					$matched = $u ? (int) $u->ID : null;
				}
			}
			$wpdb->insert( self::t_party(), array(
				'message_id'      => $message_id,
				'owner_user_id'   => $owner,
				'role'            => $pt['role'],
				'addr'            => $pt['addr'],
				'name'            => self::clip( $pt['name'], 255 ),
				'is_internal'     => $is_internal ? 1 : 0,
				'matched_user_id' => $matched,
			) );
		}

		// The index card, extracts, and tags, from the body we already hold (fail-soft inside enrich_message()).
		if ( ZIB_Settings::enrich_enabled() && class_exists( 'ZIB_Enrich' ) ) {
			ZIB_Enrich::enrich_message( $message_id, array(
				'owner_user_id'   => $owner,
				'account_id'      => (int) $acct->id,
				'subject'         => $norm['subject'],
				'from_addr'       => $norm['from_addr'],
				'from_name'       => $norm['from_name'],
				'direction'       => $norm['direction'],
				'class'           => $class,
				'has_attachments' => (int) $norm['has_attachments'],
				'received_at'     => $norm['received_at'],
			), (string) $body['content'], (string) $body['format'] );
		}

		// Mail FROM a supplier on Stock's list -> Stock's Incoming (order number + lines only; never the
		// body or the subject). Owner-scoped (this message's own owner); fail-soft; nothing without Stock.
		if ( class_exists( 'ZIB_Supplier_Feed' ) ) {
			ZIB_Supplier_Feed::on_stored( $owner, (int) $acct->id, $norm, (string) $body['content'], (string) $body['format'], $class );
		}
		return true;
	}

	/** Read or unread, as the mail service has it now. */
	private static function save_read( int $acct_id, string $ms_id, int $is_read ): void {
		global $wpdb;
		$wpdb->update( self::t_msg(), array( 'is_read' => $is_read ), array( 'account_id' => $acct_id, 'ms_message_hash' => md5( $ms_id ) ), array( '%d' ), array( '%d', '%s' ) );
	}

	/** Take a message out of the index: it left Inbox and Sent, where only these two folders are read. */
	public static function delete_by_ms_id( int $acct_id, string $ms_id ): void {
		global $wpdb;
		$msg_id = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . self::t_msg() . ' WHERE account_id = %d AND ms_message_hash = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$acct_id, md5( $ms_id )
		) );
		self::delete_row( $msg_id );
		// The note of the id stays, so it is not read again should it turn up once more, and says from now on why there is no
		// message to it: it was taken out, not lost (migrate-1.12.0.php tells the two apart by this word).
		$wpdb->update( self::t_seen(), array( 'decision' => 'removed' ), array( 'account_id' => $acct_id, 'ms_message_hash' => md5( $ms_id ), 'decision' => 'indexed' ), array( '%s' ), array( '%d', '%s', '%s' ) );
	}

	/** One message's row, and all that hangs on it. */
	private static function delete_row( int $msg_id ): void {
		global $wpdb;
		if ( $msg_id <= 0 ) {
			return;
		}
		$wpdb->delete( self::t_party(), array( 'message_id' => $msg_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zib_extracts', array( 'message_id' => $msg_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zib_message_tags', array( 'message_id' => $msg_id ), array( '%d' ) );
		$wpdb->delete( self::t_msg(), array( 'id' => $msg_id ), array( '%d' ) );
	}

	// ── ledger + cursors ────────────────────────────────────────────

	/** Was this very message here before? By the hash: the ids tell capital letters from small ones, the column of the id does not. */
	private static function seen_exists( int $acct_id, string $ms_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			'SELECT 1 FROM ' . self::t_seen() . ' WHERE account_id = %d AND ms_message_hash = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$acct_id, md5( $ms_id )
		) );
	}

	private static function record_seen( int $acct_id, string $ms_id, string $class, string $decision, ?string $received_at ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- t_seen() is $wpdb->prefix plus a fixed name; every value is a placeholder
			'INSERT INTO ' . self::t_seen() . ' (account_id, ms_message_id, ms_message_hash, class, decision, received_at, seen_at)
			 VALUES (%d, %s, %s, %s, %s, %s, %s)
			 ON DUPLICATE KEY UPDATE class = VALUES(class), decision = VALUES(decision)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$acct_id, $ms_id, md5( $ms_id ), $class, $decision, $received_at, gmdate( 'Y-m-d H:i:s' )
		) );
	}

	private static function save_cursor( int $acct_id, string $folder, string $link ): void {
		global $wpdb;
		$col = ( 'inbox' === $folder ) ? 'delta_inbox_cursor' : 'delta_sent_cursor';
		$wpdb->update( self::t_acct(), array( $col => $link ), array( 'id' => $acct_id ), array( '%s' ), array( '%d' ) );
	}

	private static function save_backfill( int $acct_id, array $state ): void {
		global $wpdb;
		$wpdb->update( self::t_acct(), array( 'backfill_cursor' => wp_json_encode( $state ) ), array( 'id' => $acct_id ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * Delete everything indexed for one account (disconnect, or a mode change that
	 * demands a clean re-index), and what is known of its folders.
	 */
	public static function purge_account( int $acct_id ): void {
		self::wipe( $acct_id );
		ZIB_Folders::forget( $acct_id );
	}

	/** The index of one account, emptied. */
	private static function wipe( int $acct_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE p FROM ' . self::t_party() . ' p INNER JOIN ' . self::t_msg() . ' m ON m.id = p.message_id WHERE m.account_id = %d', $acct_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE mt FROM ' . $wpdb->prefix . 'zib_message_tags mt INNER JOIN ' . self::t_msg() . ' m ON m.id = mt.message_id WHERE m.account_id = %d', $acct_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->delete( $wpdb->prefix . 'zib_extracts', array( 'account_id' => $acct_id ), array( '%d' ) );
		$wpdb->delete( self::t_msg(), array( 'account_id' => $acct_id ), array( '%d' ) );
		$wpdb->delete( self::t_seen(), array( 'account_id' => $acct_id ), array( '%d' ) );
	}

	/**
	 * Read every folder from now on, or only Inbox and Sent again. The one place that turns the switch (ZIB_Folders::OPTION).
	 *
	 * The two ways hold ids of different kinds, and Microsoft takes an id of one kind for unknown in the other. So the index
	 * of every mailbox is emptied and read anew; the mailboxes themselves are not touched. The list of folders stays.
	 *
	 * @return array{ok:bool,accounts:int,error:string} error: busy (a tick is at work: try again), tables (the columns could
	 *                not be made ready; the switch is as it was before, and the index fills again the old way)
	 */
	public static function rebuild( bool $every_folder ): array {
		global $wpdb;
		foreach ( array( 'zib_ingest_running', 'zib_priming_running' ) as $lock ) {
			if ( get_transient( $lock ) ) {
				return array( 'ok' => false, 'accounts' => 0, 'error' => 'busy' );
			}
		}
		set_transient( 'zib_ingest_running', 1, 4 * MINUTE_IN_SECONDS );  // nothing is written while the tables change
		set_transient( 'zib_priming_running', 1, 3 * MINUTE_IN_SECONDS );
		try {
			$ids = array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . self::t_acct() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name
			foreach ( $ids as $id ) {
				set_transient( 'zib_ingest_running', 1, 4 * MINUTE_IN_SECONDS ); // a large index takes its time
				self::wipe( $id );
				$wpdb->update( self::t_acct(), array( 'delta_inbox_cursor' => '', 'delta_sent_cursor' => '', 'backfill_status' => 'pending', 'backfill_cursor' => '' ), array( 'id' => $id ), array( '%s', '%s', '%s', '%s' ), array( '%d' ) );
			}
			ZIB_Folders::all_unread();
			if ( $every_folder && ! self::widen_ids() ) {
				error_log( 'Zorderz Inbox: the message tables could not be made ready for reading every folder.' );
				return array( 'ok' => false, 'accounts' => count( $ids ), 'error' => 'tables' );
			}
			if ( $every_folder ) {
				update_option( ZIB_Folders::OPTION, '1' );
			} else {
				delete_option( ZIB_Folders::OPTION );
			}
		} finally {
			delete_transient( 'zib_ingest_running' );
			delete_transient( 'zib_priming_running' );
		}
		if ( ZIB_Settings::ingest_enabled() ) {
			wp_schedule_single_event( time(), 'zib_cron_sync', array( 'now' ) ); // with an argument, as in ZIB_Connections::set_index_mode()
		}
		return array( 'ok' => true, 'accounts' => count( $ids ), 'error' => '' );
	}

	/**
	 * Room for ids of any length in the two tables that hold them. They are empty when this runs, so nothing is copied. True
	 * only when the database says that it is so, and that each table still has its key on the exact id: an id that is cut off
	 * finds no message.
	 */
	private static function widen_ids(): bool {
		global $wpdb;
		require_once ZIB_PLUGIN_DIR . 'db/migrate-1.1.0.php';
		$prev = $wpdb->suppress_errors( true );
		$ok   = true;
		foreach ( array( self::t_msg() => 'uq_msg_hash', self::t_seen() => 'uq_seen_hash' ) as $table => $key ) {
			if ( ! ZIB_Migrate_1_1_0::is_wide( $table ) ) {
				$wpdb->query( "ALTER TABLE {$table} MODIFY ms_message_id TEXT NOT NULL" ); // phpcs:ignore WordPress.DB
			}
			$ok = $ok && ZIB_Migrate_1_1_0::is_wide( $table )
				&& (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(1) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s AND non_unique = 0', $table, $key ) ) > 0;
		}
		$wpdb->suppress_errors( $prev );
		return $ok;
	}

	private static function log( string $msg ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZIB Ingest: ' . $msg );
		}
	}
}
