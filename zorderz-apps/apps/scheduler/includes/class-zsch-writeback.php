<?php
/**
 * ZSCH_Writeback — a person's appointments, copied into their own calendar.
 *
 * The other direction of ZSCH_Sync: that one reads when people are busy, this one puts what they have here into the one
 * calendar of theirs they picked for it.
 *
 * OFF UNTIL TWO PEOPLE SAY YES. An administrator allows it (`zsch_writeback_enabled`), and then each person decides for
 * themselves: which of their connected calendars, how much a copy may say, and whether their own appointments go there
 * too or only those somebody else put them on. Writing needs a wider permission from Google or Microsoft than reading
 * does, and nobody is asked for it before they want this.
 *
 * WHO GETS A COPY (targets_for()): the owner and everybody who is on the appointment, each in their one calendar. A test
 * visit goes to the two it is for only, as they are at the moment of writing.
 *
 * WHAT A COPY SAYS (event_payload()): `full` the title, the notes, and the place; `title_time`, where everybody begins,
 * the title and the time; `busy_only` one neutral word and the time. A personal calendar may be shared at home or shown
 * on a car's screen, so only the person widens it. Never any guests: a guest on a write in somebody's name makes their
 * own account send everybody an invitation.
 *
 * A REPEATING APPOINTMENT is copied day by day, as far ahead as calendars are read here (ZSCH_Sync::window()); twice a
 * day the days that came into reach are added. So a day that was moved, cancelled, or given to somebody else needs
 * nothing of its own.
 *
 * NEVER TWICE. One row a copy (zsch_writeback_map, a unique key). Before an entry is made the calendar is asked whether it
 * has one with this appointment's mark; the request carries an id the provider takes only once; and while the answer to a
 * request is missing nothing else is sent for two minutes, then it is looked up. An owner whose mailbox the company's own
 * Microsoft 365 connection writes to has the appointment there already, and gets no copy in it.
 *
 * WHO WINS. The Schedule has the right time: an entry somebody moved in their own calendar is put right with the next
 * change here. An entry somebody DELETED there is a decision, and is never made again (`orphan`), until they pick the
 * calendar anew. What is cancelled here, or no longer theirs, is taken out; so is everything when they pick another
 * calendar, untick this one, or disconnect. Taking out goes on when the switch is off: a switch that left other people's
 * calendars full of old appointments would be none.
 *
 * WHEN. Rows are written with the change itself; the provider is asked after the reply has gone out, for a few of them,
 * and the five-minute tick does the rest, with waits that grow when a provider does not answer.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Writeback {

	/** The administrator's switch. */
	const FLAG_OPTION = 'zsch_writeback_enabled';

	/** Where a copy stands. See db/migrate-1.9.0.php. */
	const STATE_PENDING    = 'pending';
	const STATE_SYNCED     = 'synced';
	const STATE_CANCELLING = 'cancelling';
	const STATE_ERROR      = 'error';
	const STATE_ORPHAN     = 'orphan';

	/** The name of the mark an entry of ours carries (mark_of()). */
	const STAMP_KEY = 'zdz_appt_id';

	/** Tries before a copy is given up (taking one out never is), and the waits between them in seconds. */
	const MAX_ATTEMPTS = 6;
	const BACKOFF      = array( 60, 300, 900, 1800, 3600, 3600 );

	/** How long the answer to a request that made an entry may still be on its way, in seconds. */
	const SETTLE = 120;

	/** One tick: this many rows, and no new one after this many seconds. */
	const DRAIN_PER_TICK = 40;
	const DRAIN_SECONDS  = 60;

	/** After a reply: this many requests to a provider, each at most this long. The rest is the next tick's. */
	const ON_DEMAND_MAX     = 4;
	const ON_DEMAND_TIMEOUT = 10;

	/** At most this many copies are begun at once for one person; the rest follow. */
	const FILL_CAP = 500;

	/** When a calendar is about to be forgotten its copies are taken out while somebody waits: this many, this long. */
	const PURGE_MAX     = 200;
	const PURGE_SECONDS = 40;

	/** @var array<int,bool> appointments, and calendars, with something to do after the reply. */
	private static $soon_appts = array();
	private static $soon_feeds = array();

	/** @var array<int,bool> accounts whose provider asked for a rest in this request. */
	private static $resting = array();

	/** Entries this request could not take out of a calendar that is being forgotten. */
	private static $left = 0;

	/** Is the table there, in the shape this class needs? Only a yes is remembered. */
	private static $ready = false;

	/* ══ the switch and the wiring ════════════════════════════════════ */

	/** May appointments be copied into people's own calendars here? */
	public static function is_enabled(): bool {
		$on = 'yes' === (string) get_option( self::FLAG_OPTION, 'no' )
			&& class_exists( 'ZSCH_OAuth' ) && ZSCH_OAuth::feature_enabled();
		return (bool) apply_filters( 'zsch_writeback_enabled', $on );
	}

	public static function register(): void {
		add_action( 'zsch_appointment_created', array( __CLASS__, 'on_created' ), 20, 1 );
		add_action( 'zsch_appointment_updated', array( __CLASS__, 'on_updated' ), 20, 1 );
		add_action( 'zsch_appointment_deleted', array( __CLASS__, 'on_deleted' ), 20, 1 );
		add_action( 'zsch_series_changed', array( __CLASS__, 'on_updated' ), 20, 1 );
		add_action( 'zsch_participant_added', array( __CLASS__, 'on_participant' ), 20, 1 );
		add_action( 'zsch_participant_removed', array( __CLASS__, 'on_participant_removed' ), 20, 2 );
		add_action( 'shutdown', array( __CLASS__, 'after_reply' ), 20 );
	}

	public static function on_created( $payload ): void {
		self::changed( (int) ( is_array( $payload ) ? ( $payload['appt_id'] ?? 0 ) : $payload ) );
	}

	public static function on_updated( $id ): void {
		self::changed( (int) $id );
	}

	public static function on_deleted( $id ): void {
		self::changed( (int) $id );
	}

	public static function on_participant( $id ): void {
		if ( self::in_use() ) {
			self::sync_appointment( (int) $id );
		}
	}

	public static function on_participant_removed( $id, $user_id ): void {
		if ( ! self::in_use() ) {
			return;
		}
		self::take_out( 'appointment_id = %d AND target_user_id = %d', array( (int) $id, (int) $user_id ) );
		self::$soon_appts[ (int) $id ] = true;
	}

	/** Is there anything for this class to do on this site: the switch is on, or copies stand in calendars from before? */
	private static function in_use(): bool {
		global $wpdb;
		return self::ready() && ( self::is_enabled() || $wpdb->get_var( 'SELECT id FROM ' . self::t_map() . ' LIMIT 1' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
	}

	/** An appointment changed, and with a series the days that are rows of their own, or were split off it. */
	private static function changed( int $id ): void {
		global $wpdb;
		if ( $id <= 0 || ! self::in_use() ) {
			return;
		}
		self::sync_appointment( $id );
		$row = ZSCH_Appointments::get_raw( $id );
		$uid = $row ? trim( (string) ( $row['uid'] ?? '' ) ) : '';
		if ( '' === $uid ) {
			return;
		}
		$t = self::t_appts();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE series_uid = %s OR related_to = %s ORDER BY id LIMIT 1000", $uid, $uid ) ) as $other ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's name is $wpdb->prefix plus a fixed name
			if ( (int) $other !== $id ) {
				self::sync_appointment( (int) $other );
			}
		}
	}

	/* ══ who, and which copies ════════════════════════════════════════ */

	/**
	 * Everybody who may have a copy of this appointment: the owner first, then whoever is on it, each once. The one place
	 * this is decided. A test visit (ZSCH_PV_Test) is for the two it is for only, as they are at this moment.
	 *
	 * @return int[]
	 */
	public static function targets_for( int $appt_id ): array {
		if ( $appt_id <= 0 || ! class_exists( 'ZSCH_Appointments' ) || ! is_callable( array( 'ZSCH_Appointments', 'get_raw' ) ) ) {
			return array();
		}
		$raw = ZSCH_Appointments::get_raw( $appt_id );
		if ( ! is_array( $raw ) || ! empty( $raw['deleted_at'] ) ) {
			return array();
		}
		$targets = array( (int) ( $raw['owner_user_id'] ?? 0 ) );
		if ( class_exists( 'ZSCH_Participants' ) && is_callable( array( 'ZSCH_Participants', 'participant_ids' ) ) ) {
			$targets = array_merge( $targets, array_map( 'intval', ZSCH_Participants::participant_ids( $appt_id ) ) );
		}
		$targets = array_values( array_unique( array_filter( $targets ) ) );
		$two     = self::test_two( $raw );
		return null === $two ? $targets : array_values( array_intersect( $targets, $two ) );
	}

	/** The two a test visit is for, or null for any other appointment. Without ZSCH_PV_Test a marked one is for nobody. */
	private static function test_two( array $appt ): ?array {
		if ( ! class_exists( 'ZSCH_PV_Test' ) ) {
			return empty( $appt['pv_test'] ) ? null : array();
		}
		$pv = ZSCH_PV_Test::of( $appt );
		return $pv > 0 ? ZSCH_PV_Test::two( $pv ) : null;
	}

	/**
	 * The calendar each of them has their copies in: user id => feed. Somebody who picked none is not in it; somebody
	 * whose account waits to be connected again is, and their copy waits with it.
	 *
	 * @return array<int,object>
	 */
	private static function feeds_for( array $appt ): array {
		$out = array();
		foreach ( self::targets_for( (int) $appt['id'] ) as $uid ) {
			if ( $uid === (int) $appt['owner_user_id'] && ! ZSCH_Settings::owner_writeback_for( $uid ) && ! ZSCH_Participants::is_participant( (int) $appt['id'], $uid ) ) {
				continue;
			}
			$feed = ZSCH_Connections::writeback_feed_for_user( $uid );
			if ( $feed ) {
				$out[ $uid ] = $feed;
			}
		}
		return $out;
	}

	/**
	 * The copies an appointment asks for: '' => itself, or for a series one a day, by its place in the series.
	 *
	 * @param string $from,$to 'Y-m-d H:i:s' UTC, for a series; as far as calendars are read when not given
	 * @return array<string,array> appointment rows with that day's start and end
	 */
	private static function copies_of( array $appt, string $from = '', string $to = '' ): array {
		if ( ! empty( $appt['deleted_at'] ) || 'cancelled' === (string) ( $appt['status'] ?? '' ) ) {
			return array();
		}
		if ( '' === trim( (string) ( $appt['rrule'] ?? '' ) ) ) {
			return array( '' => $appt );
		}
		if ( '' === $from ) {
			list( $from, $to ) = ZSCH_Sync::window();
		}
		$out = array();
		foreach ( ZSCH_Appointments::expand_window( array( $appt ), $from, $to ) as $day ) {
			if ( (int) $day['id'] === (int) $appt['id'] && empty( $day['_is_override'] ) ) {
				$out[ (string) $day['recurrence_id'] ] = $day;   // a day with a row of its own is that row's
			}
		}
		return $out;
	}

	/** One of them, or null when the appointment no longer has it. */
	private static function copy_of( array $appt, string $occurrence ): ?array {
		if ( '' === $occurrence ) {
			return self::copies_of( $appt )[''] ?? null;
		}
		$at = strtotime( $occurrence . ' UTC' );
		return $at ? ( self::copies_of( $appt, gmdate( 'Y-m-d H:i:s', $at - 2 * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', $at + 2 * DAY_IN_SECONDS ) )[ $occurrence ] ?? null ) : null;
	}

	/**
	 * Does it stand in that mailbox already, by the company's own Microsoft 365 connection? That one writes the owner's
	 * appointments (of a series the first day), and reads the owner's own events in: those are not written back to where
	 * they came from, also after the connection was switched off.
	 */
	private static function company_has_it( array $appt, int $uid, $feed, array $copy ): bool {
		if ( 'microsoft' !== (string) $feed->provider || $uid !== (int) $appt['owner_user_id'] || (string) $copy['start_utc'] !== (string) $appt['start_utc'] ) {
			return false;
		}
		$box = self::company_mailbox( $uid );
		if ( '' === $box && 0 === (int) ( $appt['created_by'] ?? 0 ) ) {
			global $wpdb;
			$box = strtolower( (string) $wpdb->get_var( $wpdb->prepare( "SELECT graph_user FROM {$wpdb->prefix}zsch_graph_map WHERE appointment_id = %d", (int) $appt['id'] ) ) );
		}
		return '' !== $box && strtolower( (string) $feed->email_label ) === $box;
	}

	/** The mailbox the company's connection keeps for this person, in small letters, or '' while there is none. */
	private static function company_mailbox( int $uid ): string {
		return class_exists( 'ZSCH_Graph' ) && ZSCH_Graph::is_available() ? strtolower( ZSCH_Graph::mailbox_for_user( $uid ) ) : '';
	}

	/* ══ what is wanted, written down ═════════════════════════════════ */

	/**
	 * Write down what people's calendars should have of this appointment: a copy for everybody who is to have one, and
	 * out with every other. Nothing is sent from here.
	 */
	public static function sync_appointment( int $id ): void {
		if ( $id <= 0 || ! self::ready() ) {
			return;
		}
		$appt = ZSCH_Appointments::get_raw( $id );
		$gone = ! $appt || ! empty( $appt['deleted_at'] ) || 'cancelled' === (string) ( $appt['status'] ?? '' );
		if ( ! $gone && ! self::is_enabled() ) {
			return;   // switched off: what is cancelled still comes out, and nothing else happens
		}
		$feeds  = $gone ? array() : self::feeds_for( $appt );
		$copies = $feeds ? self::copies_of( $appt ) : array();
		$wanted = array();
		foreach ( $feeds as $uid => $feed ) {
			foreach ( $copies as $occurrence => $copy ) {
				if ( ! self::company_has_it( $appt, $uid, $feed, $copy ) ) {
					$wanted[ $feed->feed_id . '|' . $occurrence ] = true;
					self::want( $id, (string) $occurrence, $uid, (int) $feed->feed_id );
				}
			}
		}
		$past = substr( ZSCH_Sync::window()[0], 0, 10 );
		foreach ( self::rows( 'appointment_id = %d', array( $id ) ) as $row ) {
			if ( isset( $wanted[ $row->feed_id . '|' . $row->occurrence ] ) ) {
				continue;
			}
			if ( ! $gone && '' !== $row->occurrence && substr( $row->occurrence, 0, 10 ) <= $past ) {
				continue;   // a day of the series that has been: it stays in their calendar as it was
			}
			self::take_out( 'id = %d', array( (int) $row->id ) );
		}
		self::$soon_appts[ $id ] = true;
	}

	/** Ask for one copy. An entry the person deleted stays deleted: an `orphan` is not asked for again. */
	private static function want( int $appt_id, string $occurrence, int $uid, int $feed_id ): void {
		global $wpdb;
		$t   = self::t_map();
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's name is $wpdb->prefix plus a fixed name
		$n = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET state = 'pending', rev = rev + 1, attempts = 0, next_attempt_at = NULL, target_user_id = %d, updated_at = %s
			 WHERE appointment_id = %d AND feed_id = %d AND occurrence = %s AND state <> 'orphan'",
			$uid, $now, $appt_id, $feed_id, $occurrence
		) );
		if ( 0 === $n ) {
			$wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$t} (appointment_id, occurrence, feed_id, target_user_id, state, created_at, updated_at) VALUES (%d, %s, %d, %d, 'pending', %s, %s)",
				$appt_id, $occurrence, $feed_id, $uid, $now, $now
			) );
		}
		// phpcs:enable
	}

	/**
	 * Ask for copies to be taken out.
	 *
	 * @param string $where one of the literals in this class, with placeholders
	 * @return int how many
	 */
	private static function take_out( string $where, array $values ): int {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::t_map() . " SET state = 'cancelling', rev = rev + 1, attempts = 0, next_attempt_at = NULL, updated_at = %s WHERE state NOT IN ('orphan','cancelling') AND " . $where, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where is a literal of this class; values are placeholders
			array_merge( array( gmdate( 'Y-m-d H:i:s' ) ), $values )
		) );
	}

	/**
	 * Ask for everything of this person's that is missing in the calendar they picked, as far ahead as calendars are read.
	 *
	 * @param bool $again also what was given up
	 * @return int how many copies were asked for
	 */
	public static function fill( int $uid, bool $again = false ): int {
		global $wpdb;
		$feed = self::ready() && self::is_enabled() ? ZSCH_Connections::writeback_feed_for_user( $uid ) : null;
		if ( ! $feed ) {
			return 0;
		}
		list( $from, $to ) = ZSCH_Sync::window();
		$have = array();
		foreach ( self::rows( 'feed_id = %d', array( (int) $feed->feed_id ) ) as $row ) {
			$have[ $row->appointment_id . '|' . $row->occurrence ] = (string) $row->state;
		}
		$t    = self::t_appts();
		$part = $wpdb->prefix . 'zsch_participants';
		$own  = ZSCH_Settings::owner_writeback_for( $uid );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t and $part are $wpdb->prefix plus fixed names; window_where() is fixed SQL with placeholders
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE deleted_at IS NULL AND status <> 'cancelled' AND " . ZSCH_Appointments::window_where()
			. " AND ( owner_user_id = %d OR id IN ( SELECT appointment_id FROM {$part} WHERE user_id = %d AND removed_at IS NULL ) ) ORDER BY start_utc ASC, id ASC LIMIT 1000",
			$to, $from, $to, $from, $own ? $uid : 0, $uid
		), ARRAY_A );
		// phpcs:enable
		$n = 0;
		foreach ( $rows as $appt ) {
			$two = self::test_two( $appt );
			if ( null !== $two && ! in_array( $uid, $two, true ) ) {
				continue;
			}
			foreach ( self::copies_of( $appt, $from, $to ) as $occurrence => $copy ) {
				$is = $have[ $appt['id'] . '|' . $occurrence ] ?? '';
				if ( ! in_array( $is, $again ? array( '', 'cancelling', 'error' ) : array( '', 'cancelling' ), true ) || self::company_has_it( $appt, $uid, $feed, $copy ) ) {
					continue;
				}
				if ( $n >= self::FILL_CAP ) {
					self::log( "person {$uid}: more than {$n} copies at once; the rest follow" );
					break 2;
				}
				self::want( (int) $appt['id'], (string) $occurrence, $uid, (int) $feed->feed_id );
				$n++;
			}
		}
		self::$soon_feeds[ (int) $feed->feed_id ] = true;
		return $n;
	}

	/* ══ a person's choices ═══════════════════════════════════════════ */

	/**
	 * Pick a calendar for copies, or say no more to one.
	 *
	 * Whose the calendar is, is asked here, before anything is taken out: calendar ids are small numbers, and a request
	 * about somebody else's must not touch what stands in it. Whether the new one can be written to is asked before the old
	 * one is emptied, so a refusal leaves everything as it was.
	 *
	 * @return array{ok:bool, error?:string, reconnect?:bool, queued?:int, cancelling?:int}
	 */
	public static function choose( int $uid, int $feed_id, bool $on ): array {
		$feed = $feed_id > 0 ? ZSCH_Connections::feed( $feed_id ) : null;
		if ( ! $feed || (int) $feed->owner_user_id !== $uid || ! self::ready() ) {
			return array( 'ok' => false, 'error' => __( 'That calendar is not one of yours any more. Close this and open it again.', 'zorderz' ) );
		}
		$before = ZSCH_Connections::writeback_feed_for_user( $uid );
		if ( ! $on ) {
			$n = self::empty_feed( $feed_id );
			if ( $before && (int) $before->feed_id === $feed_id ) {
				ZSCH_Connections::set_writeback_feed( $uid, 0 );
			}
			return array( 'ok' => true, 'cancelling' => $n );
		}
		if ( ! self::is_enabled() ) {
			return array( 'ok' => false, 'error' => __( 'Copying appointments into your own calendar is not switched on here.', 'zorderz' ) );
		}
		if ( ! $feed->ready ) {
			return array( 'ok' => false, 'reconnect' => true, 'error' => __( 'This account is connected for reading only. Connect it again and allow adding to your calendar.', 'zorderz' ) );
		}
		if ( ! self::may_write( $feed ) ) {
			return array( 'ok' => false, 'error' => __( 'You can see this calendar but not add to it. Pick another one.', 'zorderz' ) );
		}
		$out = array( 'ok' => true, 'cancelling' => 0 );
		if ( $before && (int) $before->feed_id !== $feed_id ) {
			$out['cancelling'] = self::empty_feed( (int) $before->feed_id );
		}
		ZSCH_Connections::set_writeback_feed( $uid, $feed_id );
		$out['queued'] = self::fill( $uid, true );
		return $out;
	}

	/** May the account add to this calendar? Asked of the provider's list; when that does not answer, the first copy will tell. */
	private static function may_write( $feed ): bool {
		$list = self::client( $feed )::calendar_list( (int) $feed->account_id );
		foreach ( is_array( $list ) ? $list : array() as $c ) {
			if ( (string) $c['id'] === (string) $feed->external_cal_id ) {
				return ! empty( $c['writable'] );
			}
		}
		return true;
	}

	/** How much a copy may say. What stands in the calendar already is written again to say the same. False: not theirs. */
	public static function set_detail( int $uid, int $feed_id, string $detail ): bool {
		global $wpdb;
		$feed = $feed_id > 0 ? ZSCH_Connections::feed( $feed_id ) : null;
		if ( ! $feed || (int) $feed->owner_user_id !== $uid || ! self::ready() ) {
			return false;
		}
		ZSCH_Connections::set_writeback_detail( $feed_id, $detail );
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::t_map() . " SET state = 'pending', rev = rev + 1, attempts = 0, next_attempt_at = NULL, updated_at = %s WHERE feed_id = %d AND state IN ('synced','error')", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
			gmdate( 'Y-m-d H:i:s' ), $feed_id
		) );
		self::$soon_feeds[ $feed_id ] = true;
		return true;
	}

	/**
	 * Whether the appointments a person owns go there too. Both ways it is done at once, not with the next change of each
	 * appointment: "saved" would say more than happened.
	 *
	 * @return array{queued?:int, cancelling?:int}
	 */
	public static function set_own( int $uid, bool $on ): array {
		global $wpdb;
		ZSCH_Settings::set_owner_writeback_for( $uid, $on );
		if ( $on ) {
			return array( 'queued' => self::fill( $uid, true ) );
		}
		if ( ! self::ready() ) {
			return array( 'cancelling' => 0 );
		}
		$a    = self::t_appts();
		$part = $wpdb->prefix . 'zsch_participants';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are $wpdb->prefix plus fixed names; values are placeholders
		$ids  = $wpdb->get_col( $wpdb->prepare(
			'SELECT w.id FROM ' . self::t_map() . " w INNER JOIN {$a} a ON a.id = w.appointment_id
			 WHERE w.target_user_id = %d AND a.owner_user_id = %d AND w.state NOT IN ('orphan','cancelling')
			   AND NOT EXISTS ( SELECT 1 FROM {$part} p WHERE p.appointment_id = w.appointment_id AND p.user_id = %d AND p.removed_at IS NULL )",
			$uid, $uid, $uid
		) );
		// phpcs:enable
		$n = 0;
		foreach ( array_chunk( array_map( 'intval', (array) $ids ), 200 ) as $some ) {
			$n += self::take_out( 'id IN (' . implode( ',', array_fill( 0, count( $some ), '%d' ) ) . ')', $some );
		}
		$feed = ZSCH_Connections::writeback_feed_for_user( $uid );
		if ( $feed ) {
			self::$soon_feeds[ (int) $feed->feed_id ] = true;
		}
		return array( 'cancelling' => $n );
	}

	/** Everything out of this calendar. What the person deleted there is forgotten: picking it anew begins anew. */
	private static function empty_feed( int $feed_id ): int {
		global $wpdb;
		$wpdb->delete( self::t_map(), array( 'feed_id' => $feed_id, 'state' => self::STATE_ORPHAN ), array( '%d', '%s' ) );
		self::$soon_feeds[ $feed_id ] = true;
		return self::take_out( 'feed_id = %d', array( $feed_id ) );
	}

	/**
	 * A calendar is about to be forgotten (unticked, or its account disconnected): take our copies out now, while there is
	 * still a sign-in to do it with. What could not be taken out in the time there is, is counted (left_behind()); each
	 * such entry has its mark, so it is found again when the person connects this calendar once more.
	 */
	public static function purge_feed( int $feed_id ): void {
		global $wpdb;
		if ( $feed_id <= 0 || ! self::ready() ) {
			return;
		}
		$feed  = ZSCH_Connections::feed( $feed_id );
		$until = time() + self::PURGE_SECONDS;
		$bad   = 0;
		foreach ( $feed && $feed->ready ? self::rows( "feed_id = %d AND state <> 'orphan'", array( $feed_id ), self::PURGE_MAX ) : array() as $row ) {
			self::alone( (int) $row->id, 5, static function ( $row ) use ( $feed ) {
				self::remove( $row, $feed, self::ON_DEMAND_TIMEOUT );
			} );
			if ( isset( self::$resting[ (int) $feed->account_id ] ) ) {
				unset( self::$resting[ (int) $feed->account_id ] );
				$bad++;   // one answer that did not come is no reason to leave the rest
			}
			if ( $bad >= 3 || time() >= $until ) {
				break;
			}
		}
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t_map() . " WHERE feed_id = %d AND state <> 'orphan' AND ( external_event_id <> '' OR sent_at IS NOT NULL )", $feed_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
		if ( $left > 0 ) {
			self::$left += $left;
			self::log( "calendar {$feed_id}: {$left} copies could not be taken out before it was forgotten" );
		}
		$wpdb->delete( self::t_map(), array( 'feed_id' => $feed_id ), array( '%d' ) );
	}

	/** How many entries purge_feed() had to leave in people's calendars in this request. */
	public static function left_behind(): int {
		return self::$left;
	}

	/** An account was connected again: what waited for it, and what was given up, is tried now. */
	public static function wake( int $account_id ): void {
		global $wpdb;
		if ( $account_id <= 0 || ! self::ready() ) {
			return;
		}
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::t_map() . " SET state = CASE WHEN state = 'error' THEN 'pending' ELSE state END, attempts = 0, next_attempt_at = NULL WHERE state IN ('pending','cancelling','error') AND feed_id IN ( SELECT id FROM {$wpdb->prefix}zsch_calendar_feeds WHERE account_id = %d )", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are $wpdb->prefix plus fixed names
			$account_id
		) );
	}

	/**
	 * The switch was put on (again): what changed while it was off is looked at once. An entry that says what it should is
	 * settled without asking anybody.
	 */
	public static function catch_up(): void {
		global $wpdb;
		if ( self::ready() ) {
			$wpdb->query( 'UPDATE ' . self::t_map() . " SET state = 'pending', rev = rev + 1, attempts = 0, next_attempt_at = NULL WHERE state = 'synced'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
			delete_transient( 'zsch_writeback_filled' );
		}
	}

	/* ══ doing it ═════════════════════════════════════════════════════ */

	/**
	 * The end of the request that changed something: a few copies at once, so somebody who is put on a job that begins in a
	 * quarter of an hour sees it. The person who pressed Save has their reply first, where the server can do that.
	 */
	public static function after_reply(): void {
		$appts            = array_keys( self::$soon_appts );
		$feeds            = array_keys( self::$soon_feeds );
		self::$soon_appts = array();
		self::$soon_feeds = array();
		if ( ( ! $appts && ! $feeds ) || ! self::ready() ) {
			return;
		}
		$rows = array();
		foreach ( array( 'appointment_id' => $appts, 'feed_id' => $feeds ) as $column => $ids ) {
			foreach ( array_chunk( $ids, 200 ) as $some ) {
				$rows = array_merge( $rows, self::due( $column . ' IN (' . implode( ',', array_fill( 0, count( $some ), '%d' ) ) . ')', $some, 50 ) );
			}
		}
		if ( ! $rows ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		$asked = 0;
		foreach ( $rows as $row ) {
			$asked += self::one( (int) $row->id, self::ON_DEMAND_TIMEOUT ) ? 1 : 0;
			if ( $asked >= self::ON_DEMAND_MAX ) {
				break;
			}
		}
	}

	/** The five-minute tick. Each row has a lock of its own; the note only keeps a slow tick from being joined by the next. */
	public static function cron_drain(): void {
		if ( ! self::ready() || get_transient( 'zsch_writeback_running' ) ) {
			return;
		}
		set_transient( 'zsch_writeback_running', 1, 5 * MINUTE_IN_SECONDS );
		try {
			if ( self::is_enabled() && ! get_transient( 'zsch_writeback_filled' ) ) {
				set_transient( 'zsch_writeback_filled', 1, 12 * HOUR_IN_SECONDS );
				self::fill_everybody();
			}
			$until = time() + self::DRAIN_SECONDS;
			foreach ( self::due( '1 = %d', array( 1 ), self::DRAIN_PER_TICK ) as $row ) {
				if ( time() >= $until ) {
					break;
				}
				self::one( (int) $row->id, 25 );
			}
		} catch ( \Throwable $e ) {
			self::log( 'tick: ' . $e->getMessage() );
		} finally {
			delete_transient( 'zsch_writeback_running' );
		}
	}

	/** Twice a day: the days that came into reach, one more try for what was given up, and off the list what is long past. */
	private static function fill_everybody(): void {
		global $wpdb;
		foreach ( ZSCH_Connections::people_with_copies() as $uid ) {
			self::fill( $uid );
		}
		self::$soon_feeds = array();   // this tick does them
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_map() . " SET state = 'pending', attempts = %d, next_attempt_at = NULL WHERE state = 'error'", self::MAX_ATTEMPTS - 1 ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t_map() . " WHERE occurrence <> '' AND occurrence < %s AND state IN ('synced','orphan')", gmdate( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ) ) );
		// phpcs:enable
	}

	/**
	 * One row, with nobody else at it. Never throws: a calendar that does not take a copy costs nobody their appointment.
	 *
	 * @return bool whether a provider was asked
	 */
	private static function one( int $row_id, int $seconds ): bool {
		try {
			return (bool) self::alone( $row_id, 0, static function ( $row ) use ( $seconds ) {
				$feed = ZSCH_Connections::feed( (int) $row->feed_id );
				if ( ! $feed ) {
					self::forget( $row );   // the calendar is gone, and with it every way to its entries
					return false;
				}
				if ( isset( self::$resting[ (int) $feed->account_id ] ) ) {
					return false;
				}
				return self::STATE_CANCELLING === $row->state ? self::remove( $row, $feed, $seconds ) : self::put( $row, $feed, $seconds );
			} );
		} catch ( \Throwable $e ) {
			self::log( "copy {$row_id}: " . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Run $do with this row's lock held and the row read anew under it: whoever had the lock a moment ago may have made the
	 * very entry this one was about to make. The database gives the lock up by itself when a request dies.
	 */
	private static function alone( int $row_id, int $wait, callable $do ) {
		global $wpdb;
		$lock = 'zsch_wb_' . $row_id . '_' . substr( md5( $wpdb->prefix . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) ), 0, 16 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $wait ) ) ) {
			return false;   // somebody is at it: it stays on the list
		}
		try {
			$row = self::rows( 'id = %d', array( $row_id ) )[0] ?? null;
			return $row && in_array( $row->state, array( self::STATE_PENDING, self::STATE_CANCELLING, self::STATE_SYNCED, self::STATE_ERROR ), true ) ? $do( $row ) : false;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Make or change the entry this row stands for. True when a provider was asked. */
	private static function put( $row, $feed, int $seconds ): bool {
		if ( self::STATE_PENDING !== $row->state || ! self::is_enabled() ) {
			return false;
		}
		$appt = ZSCH_Appointments::get_raw( (int) $row->appointment_id );
		$copy = $appt ? self::copy_of( $appt, (string) $row->occurrence ) : null;
		$uid  = (int) $row->target_user_id;
		if ( ! $copy || ! in_array( $uid, self::targets_for( (int) $appt['id'] ), true ) || self::company_has_it( $appt, $uid, $feed, $copy ) ) {
			self::take_out( 'id = %d', array( (int) $row->id ) );
			$row = self::rows( 'id = %d', array( (int) $row->id ) )[0] ?? null;
			return $row ? self::remove( $row, $feed, $seconds ) : false;
		}
		if ( ! $feed->ready ) {
			self::later( $row, HOUR_IN_SECONDS );   // until the account is connected again (wake())
			return false;
		}
		if ( self::unsettled( $row ) ) {
			return false;
		}
		$say   = self::event_payload( $copy, (string) $feed->writeback_detail, $uid ) + array( 'mark' => self::mark_of( $appt, (string) $row->occurrence ) );
		$hash  = self::hash_of( $copy, (string) $feed->writeback_detail );
		$there = '' !== $row->external_event_id && null === $row->sent_at;
		if ( $there && $hash === $row->content_hash ) {
			self::settle( $row );   // it says so already: one save tells this class several times
			return false;
		}
		$res = $there
			? self::client( $feed )::patch_event( (int) $feed->account_id, (string) $feed->external_cal_id, (string) $row->external_event_id, $say, $seconds )
			: self::make( $row, $feed, $say, $seconds );
		if ( is_wp_error( $res ) ) {
			if ( 'zsch_gone' === $res->get_error_code() ) {
				self::note( $row, array( 'state' => self::STATE_ORPHAN, 'sent_at' => null, 'next_attempt_at' => null, 'last_error' => 'deleted in the calendar' ) );
			} else {
				self::fail( $row, $feed, $res );
			}
			return true;
		}
		// What is there now is written down whatever was asked for since; whether that settles it is asked separately.
		self::note( $row, array(
			'external_event_id' => (string) $res['external_event_id'], 'etag' => substr( (string) $res['etag'], 0, 191 ), 'content_hash' => $hash,
			'sent_at' => null, 'attempts' => 0, 'next_attempt_at' => null, 'last_pushed_at' => gmdate( 'Y-m-d H:i:s' ), 'last_error' => '',
		) );
		self::settle( $row );
		return true;
	}

	/** A new entry, or the one that is there already with this mark. */
	private static function make( $row, $feed, array $say, int $seconds ) {
		$client = self::client( $feed );
		$acct   = (int) $feed->account_id;
		$cal    = (string) $feed->external_cal_id;
		$found  = $client::find_event( $acct, $cal, (string) $say['mark'], $seconds );
		if ( is_wp_error( $found ) ) {
			if ( 'zsch_gone' === $found->get_error_code() ) {
				return new WP_Error( 'zsch_no_calendar', 'That calendar is not there any more.' );
			}
			if ( ! in_array( $found->get_error_code(), array( 'zsch_google_api', 'zsch_ms_api' ), true ) || ! self::refused( $found ) ) {
				return $found;
			}
			$found = '';   // a calendar that cannot be searched: the id below still keeps it from being made twice
		}
		if ( '' !== $found ) {
			self::note( $row, array( 'external_event_id' => $found, 'sent_at' => null ) );
			return $client::patch_event( $acct, $cal, $found, $say, $seconds );
		}
		$sent = null === $row->sent_at ? gmdate( 'Y-m-d H:i:s' ) : (string) $row->sent_at;
		$id   = 'a' . md5( $row->id . '|' . $sent . '|' . $say['mark'] );   // the same one for every try of this entry
		self::note( $row, array( 'sent_at' => $sent, 'external_event_id' => 'google' === (string) $feed->provider ? $id : '' ) );
		$res = $client::create_event( $acct, $cal, $say, $id, $seconds );
		if ( ! is_wp_error( $res ) ) {
			return $res;
		}
		if ( 'zsch_exists' === $res->get_error_code() ) {
			$at = 'google' === (string) $feed->provider ? $id : $client::find_event( $acct, $cal, (string) $say['mark'], $seconds );
			return is_string( $at ) && '' !== $at ? $client::patch_event( $acct, $cal, $at, $say, $seconds ) : new WP_Error( 'zsch_no_answer', 'The entry is there and could not be found.' );
		}
		if ( self::refused( $res ) ) {
			self::note( $row, array( 'sent_at' => null, 'external_event_id' => '' ) );   // certainly not made
			if ( 'zsch_gone' === $res->get_error_code() ) {
				return new WP_Error( 'zsch_no_calendar', 'That calendar is not there any more.' );
			}
		}
		return $res;
	}

	/** Take the entry this row stands for out of the calendar, and then the row. True when a provider was asked. */
	private static function remove( $row, $feed, int $seconds ): bool {
		global $wpdb;
		if ( '' === $row->external_event_id && null === $row->sent_at ) {
			self::forget( $row );   // it was never there
			return false;
		}
		if ( ! $feed->ready ) {
			self::later( $row, HOUR_IN_SECONDS );
			return false;
		}
		if ( self::unsettled( $row ) ) {
			return false;
		}
		$client = self::client( $feed );
		$id     = (string) $row->external_event_id;
		if ( '' === $id ) {
			$appt = ZSCH_Appointments::get_raw( (int) $row->appointment_id );
			$id   = $appt ? $client::find_event( (int) $feed->account_id, (string) $feed->external_cal_id, self::mark_of( $appt, (string) $row->occurrence ), $seconds ) : '';
			if ( is_wp_error( $id ) ) {
				self::fail( $row, $feed, $id );
				return true;
			}
		}
		// Two people may keep their copies in one shared calendar: the entry stays while the other's row stands for it.
		$shared = '' !== $id && $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t_map() . " WHERE external_event_id = %s AND id <> %d AND state IN ('pending','synced') LIMIT 1", $id, (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
		if ( '' !== $id && ! $shared ) {
			$res = $client::delete_event( (int) $feed->account_id, (string) $feed->external_cal_id, $id, $seconds );
			if ( is_wp_error( $res ) && 'zsch_gone' !== $res->get_error_code() ) {
				self::fail( $row, $feed, $res );
				return true;
			}
		}
		self::forget( $row );
		return true;
	}

	/** Is the answer to the request that made this entry still on its way? Then the row waits until it can be looked up. */
	private static function unsettled( $row ): bool {
		$age = null === $row->sent_at ? self::SETTLE : time() - (int) strtotime( $row->sent_at . ' UTC' );
		if ( $age >= self::SETTLE ) {
			return false;
		}
		self::later( $row, self::SETTLE - $age );
		return true;
	}

	/* ══ rows ═════════════════════════════════════════════════════════ */

	/** @return object[] */
	private static function rows( string $where, array $values, int $limit = 100000 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t_map() . ' WHERE ' . $where . ' ORDER BY id ASC LIMIT %d', array_merge( $values, array( $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where is a literal of this class; values are placeholders
	}

	/** Rows with something to do now; while the switch is off only those to be taken out. */
	private static function due( string $where, array $values, int $limit ): array {
		global $wpdb;
		$states = self::is_enabled() ? "'pending','cancelling'" : "'cancelling'";
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT id FROM ' . self::t_map() . ' WHERE ' . $where . " AND state IN ({$states}) AND ( next_attempt_at IS NULL OR next_attempt_at <= %s ) ORDER BY next_attempt_at IS NULL DESC, next_attempt_at ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- literals of this class; values are placeholders
			array_merge( $values, array( gmdate( 'Y-m-d H:i:s' ), $limit ) )
		) );
	}

	/** Write something down about a row, whatever has been asked for since. */
	private static function note( $row, array $fields ): void {
		global $wpdb;
		$wpdb->update( self::t_map(), $fields + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row->id ) );
	}

	/** Done, unless something else has been asked for since the row was read: then it stays on the list. */
	private static function settle( $row ): void {
		global $wpdb;
		$wpdb->update( self::t_map(), array( 'state' => self::STATE_SYNCED, 'attempts' => 0, 'next_attempt_at' => null ), array( 'id' => (int) $row->id, 'rev' => (int) $row->rev, 'state' => self::STATE_PENDING ) );
	}

	/** Not now: again in this many seconds, and it does not count as a try. */
	private static function later( $row, int $seconds ): void {
		global $wpdb;
		$wpdb->update( self::t_map(), array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $seconds ) ), array( 'id' => (int) $row->id, 'rev' => (int) $row->rev ) );
	}

	/** The entry is out. When the copy has been asked for again meanwhile, the row stays and begins anew. */
	private static function forget( $row ): void {
		global $wpdb;
		if ( ! $wpdb->delete( self::t_map(), array( 'id' => (int) $row->id, 'rev' => (int) $row->rev ) ) ) {
			self::note( $row, array( 'external_event_id' => '', 'etag' => '', 'content_hash' => '', 'sent_at' => null ) );
		}
	}

	/** It did not work: when to try again, or that it is given up. Taking out is never given up; it goes on once a day. */
	private static function fail( $row, $feed, WP_Error $e ): void {
		global $wpdb;
		$code = $e->get_error_code();
		if ( in_array( $code, array( 'zsch_reauth', 'zsch_vault_busy' ), true ) ) {
			self::later( $row, 'zsch_reauth' === $code ? HOUR_IN_SECONDS : 60 );
			self::$resting[ (int) $feed->account_id ] = true;
			return;
		}
		$data = (array) $e->get_error_data();
		if ( 'zsch_throttled' === $code || ! self::refused( $e ) ) {
			self::$resting[ (int) $feed->account_id ] = true;   // it does not answer, or asks for a rest: the others need not try now
		}
		$tries = (int) $row->attempts + 1;
		$gives = $tries >= self::MAX_ATTEMPTS;
		$wait  = (int) ( $data['retry_after'] ?? 0 );
		$wait  = $wait > 0 ? min( $wait, DAY_IN_SECONDS ) : ( $gives ? DAY_IN_SECONDS : self::BACKOFF[ $tries - 1 ] );
		$wpdb->update( self::t_map(), array(
			'state'           => $gives && self::STATE_CANCELLING !== $row->state ? self::STATE_ERROR : $row->state,
			'attempts'        => $tries,
			'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $wait ),
			'last_error'      => substr( sanitize_text_field( $code . ': ' . $e->get_error_message() ), 0, 250 ),
		), array( 'id' => (int) $row->id, 'rev' => (int) $row->rev ) );
	}

	/** Did the provider say for certain that it did nothing? */
	private static function refused( WP_Error $e ): bool {
		return ! empty( ( (array) $e->get_error_data() )['refused'] );
	}

	/** The class that talks to this calendar's provider. */
	private static function client( $feed ): string {
		return 'microsoft' === (string) $feed->provider ? 'ZSCH_Graph_Delegated' : 'ZSCH_Google';
	}

	/* ══ what a copy says ═════════════════════════════════════════════ */

	/**
	 * An appointment, cut down to what this calendar may hold.
	 *
	 * @param array  $copy   an appointment row (a day of a series with that day's times)
	 * @param string $detail 'full' | 'title_time' | 'busy_only'; anything else is 'title_time'
	 * @param int    $uid    whose calendar it is: the words are in their language
	 * @return array{title:string,body:string,location:string,start_utc:string,end_utc:string,is_all_day:bool,time_zone:string,busy_status:string} no guests, and no figure of money
	 */
	public static function event_payload( array $copy, string $detail, int $uid = 0 ): array {
		$in    = $uid > 0 && function_exists( 'switch_to_user_locale' ) && switch_to_user_locale( $uid );
		$says  = self::facts( $copy, $detail );
		/* translators: %s: the business's name. Stands at the end of an entry in a person's own calendar */
		$end   = sprintf( __( 'Added by %s. What is copied here is chosen in the Schedule, under Connected calendars.', 'zorderz' ), self::business_name() );
		$says['title'] = '' !== $says['title'] ? $says['title'] : self::neutral_subject();
		$says['body']  = ( '' !== $says['body'] ? $says['body'] . "\n\n" : '' ) . $end;
		if ( $in ) {
			restore_previous_locale();
		}
		return $says;
	}

	/** The appointment's own part of a copy: what hash_of() goes by, so that a word in another language is no change. */
	private static function facts( array $copy, string $detail ): array {
		$full = 'full' === $detail;
		return array(
			'title'       => 'busy_only' === $detail ? '' : trim( (string) ( $copy['title'] ?? '' ) ),
			'body'        => $full ? trim( (string) ( $copy['body'] ?? '' ) ) : '',
			'location'    => $full ? trim( (string) ( $copy['location'] ?? '' ) ) : '',
			'start_utc'   => (string) ( $copy['start_utc'] ?? '' ),
			'end_utc'     => (string) ( $copy['end_utc'] ?? '' ),
			'is_all_day'  => ! empty( $copy['is_all_day'] ),
			'time_zone'   => (string) ( $copy['time_zone'] ?? '' ),
			'busy_status' => (string) ( $copy['busy_status'] ?? 'busy' ),
		);
	}

	private static function hash_of( array $copy, string $detail ): string {
		return sha1( (string) wp_json_encode( self::facts( $copy, $detail ) ) );
	}

	/** What an entry is called when it says no more than that somebody is busy. */
	private static function neutral_subject(): string {
		$s = trim( (string) apply_filters( 'zsch_writeback_neutral_subject', __( 'Work', 'zorderz' ) ) );
		return '' !== $s ? $s : 'Work';
	}

	/* ══ knowing a copy when one is met ═══════════════════════════════ */

	/** The mark on an entry: the appointment's own id for life (its uid), and the day for a series. */
	private static function mark_of( array $appt, string $occurrence ): string {
		$uid = trim( (string) ( $appt['uid'] ?? '' ) );
		return ( '' !== $uid ? $uid : self::id_mark( (int) $appt['id'] ) ) . ( '' !== $occurrence ? '|' . $occurrence : '' );
	}

	/** For an appointment that has no uid yet. */
	private static function id_mark( int $id ): string {
		return 'appointment-' . $id . '@' . ZSCH_Identity::uid_host();
	}

	/**
	 * Is this entry one of our copies? By our list of ids, or by the mark on it, so that either one alone is enough: the
	 * list lacks an entry whose answer was lost, and a mark can be taken off by hand.
	 *
	 * @param array $ev an event as a provider or one of its clients gives it
	 */
	public static function is_own_writeback( array $ev ): bool {
		global $wpdb;
		if ( self::has_our_mark( $ev ) ) {
			return true;
		}
		$id = (string) ( $ev['external_event_id'] ?? ( $ev['id'] ?? '' ) );
		return '' !== $id && self::ready()
			&& (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . self::t_map() . ' WHERE external_event_id = %s LIMIT 1', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
	}

	/**
	 * Google: the mark names an appointment of THIS site. A person may work for two businesses that both use Zorderz: the
	 * other one's appointments are busy time here. Microsoft: our category, which has the business's name in it.
	 */
	public static function has_our_mark( array $ev ): bool {
		global $wpdb;
		$mark = $ev['extendedProperties']['private'][ self::STAMP_KEY ] ?? '';
		if ( is_scalar( $mark ) && '' !== (string) $mark ) {
			$uid = (string) preg_replace( '/\|\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', '', (string) $mark );
			if ( preg_match( '/^appointment-(\d+)@/', $uid, $m ) && self::id_mark( (int) $m[1] ) === $uid ) {
				return true;
			}
			$t = self::t_appts();
			return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t} WHERE uid = %s LIMIT 1", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's name is $wpdb->prefix plus a fixed name
		}
		$cats = $ev['categories'] ?? array();
		return is_array( $cats ) && in_array( self::category_label(), $cats, true );
	}

	/** @return array<string,true> the ids of our entries in one calendar */
	public static function ids_in_feed( int $feed_id ): array {
		global $wpdb;
		if ( $feed_id <= 0 || ! self::ready() ) {
			return array();
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT external_event_id FROM ' . self::t_map() . " WHERE feed_id = %d AND external_event_id <> ''", $feed_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
		return array_fill_keys( array_map( 'strval', (array) $ids ), true );
	}

	/**
	 * The category on a copy in an Outlook calendar: the business's name, so its owner sees where the entry is from, and
	 * "(Zorderz)" after it, because a person may well have a category with their employer's name on meetings of their own,
	 * and those are busy time.
	 */
	public static function category_label(): string {
		$name = '';
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			foreach ( array( 'identity.short_name', 'identity.short_code' ) as $path ) {
				$name = '' !== $name ? $name : trim( (string) ZDZ_Business_Profile::get( $path, '' ) );
			}
		}
		$name = '' !== $name ? $name : self::business_name();
		return '' !== $name ? $name . ' (Zorderz)' : 'Zorderz';
	}

	private static function business_name(): string {
		$name = is_callable( array( 'ZDZ_Business_Profile', 'name' ) ) ? trim( (string) ZDZ_Business_Profile::name() ) : '';
		return '' !== $name ? $name : trim( (string) get_bloginfo( 'name' ) );
	}

	/* ══ for the screens ══════════════════════════════════════════════ */

	/**
	 * How the copies of these appointments stand, by person: 'synced', 'pending', 'error', or 'orphan'; somebody without a
	 * copy is not in it. Never which calendar: whoever looks may be somebody else.
	 *
	 * @param int[] $appt_ids
	 * @return array<int,array<int,string>> appointment id => user id => state
	 */
	public static function states_map( array $appt_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $appt_ids ) ) ) );
		$out = array();
		if ( ! $ids || ! self::ready() ) {
			return $out;
		}
		$worst = array( 'orphan' => 1, 'synced' => 2, 'cancelling' => 3, 'pending' => 3, 'error' => 4 );   // of a series' days
		foreach ( array_chunk( $ids, 200 ) as $some ) {
			$ph = implode( ',', array_fill( 0, count( $some ), '%d' ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT appointment_id, target_user_id, state FROM ' . self::t_map() . " WHERE appointment_id IN ({$ph})", $some ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is a list of %d
				$state = 'cancelling' === $r['state'] ? 'pending' : (string) $r['state'];
				$is    = $out[ (int) $r['appointment_id'] ][ (int) $r['target_user_id'] ] ?? '';
				if ( ( $worst[ $state ] ?? 0 ) > ( $worst[ $is ] ?? 0 ) ) {
					$out[ (int) $r['appointment_id'] ][ (int) $r['target_user_id'] ] = $state;
				}
			}
		}
		return $out;
	}

	/**
	 * What a person's own card says about their copies.
	 *
	 * @return array{enabled:bool,target:int,detail:string,own:bool,waiting:bool,company:bool,pending:int,synced:int,error:int,orphan:int,there:int}
	 */
	public static function status_for_user( int $uid ): array {
		global $wpdb;
		$feed = self::ready() ? ZSCH_Connections::writeback_feed_for_user( $uid ) : null;
		$out  = array(
			'enabled' => self::is_enabled(),
			'target'  => $feed ? (int) $feed->feed_id : 0,
			'detail'  => $feed ? (string) $feed->writeback_detail : 'title_time',
			'own'     => ZSCH_Settings::owner_writeback_for( $uid ),
			'waiting' => $feed && ! $feed->ready,
			'company' => $feed && 'microsoft' === (string) $feed->provider && '' !== self::company_mailbox( $uid ) && self::company_mailbox( $uid ) === strtolower( (string) $feed->email_label ),
			'pending' => 0, 'synced' => 0, 'error' => 0, 'orphan' => 0,
			'there'   => 0,   // entries of ours that stand in a calendar of theirs
		);
		if ( ! self::ready() ) {
			return $out;
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT state, COUNT(*) AS n, SUM( CASE WHEN content_hash <> \'\' THEN 1 ELSE 0 END ) AS there FROM ' . self::t_map() . ' WHERE target_user_id = %d GROUP BY state', $uid ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
			$state          = 'cancelling' === $r['state'] ? 'pending' : (string) $r['state'];
			$out[ $state ] += (int) $r['n'];
			$out['there']  += 'orphan' === $state ? 0 : (int) $r['there'];
		}
		return $out;
	}

	/** The sentences of the card, in the site's language; the English is the key (assets/js/connections.js). */
	public static function words(): array {
		return array(
			'My appointments in my own calendar' => __( 'My appointments in my own calendar', 'zorderz' ),
			'Your accounts are connected for reading only. Connect one again and allow adding to your calendar; then your appointments can be copied into it.' => __( 'Your accounts are connected for reading only. Connect one again and allow adding to your calendar; then your appointments can be copied into it.', 'zorderz' ),
			'Connect %s again and allow adding' => __( 'Connect %s again and allow adding', 'zorderz' ),
			'Copy my appointments into' => __( 'Copy my appointments into', 'zorderz' ),
			'No calendar' => __( 'No calendar', 'zorderz' ),
			'A copy says' => __( 'A copy says', 'zorderz' ),
			'Title and time only (recommended)' => __( 'Title and time only (recommended)', 'zorderz' ),
			'Everything: title, place, and notes' => __( 'Everything: title, place, and notes', 'zorderz' ),
			'Only that I am busy' => __( 'Only that I am busy', 'zorderz' ),
			'Also the appointments I own, not only those I was added to' => __( 'Also the appointments I own, not only those I was added to', 'zorderz' ),
			'Take my appointments out again' => __( 'Take my appointments out again', 'zorderz' ),
			'Press again to take them out' => __( 'Press again to take them out', 'zorderz' ),
			'Your appointments are not copied into any calendar.' => __( 'Your appointments are not copied into any calendar.', 'zorderz' ),
			'%d in your calendar' => __( '%d in your calendar', 'zorderz' ),
			'%d on the way' => __( '%d on the way', 'zorderz' ),
			'%d did not work' => __( '%d did not work', 'zorderz' ),
			'%d deleted there' => __( '%d deleted there', 'zorderz' ),
			'Nothing copied yet.' => __( 'Nothing copied yet.', 'zorderz' ),
			'This account has to be connected again. Until then nothing is added or taken out.' => __( 'This account has to be connected again. Until then nothing is added or taken out.', 'zorderz' ),
			'Appointments you own are in this mailbox already, through the company\'s connection. Only the others are copied.' => __( 'Appointments you own are in this mailbox already, through the company\'s connection. Only the others are copied.', 'zorderz' ),
			'Copying was switched off here. Still in your calendar: %d' => __( 'Copying was switched off here. Still in your calendar: %d', 'zorderz' ),
			'On their way into your calendar: %d' => __( 'On their way into your calendar: %d', 'zorderz' ),
			'Being taken out of your calendar: %d' => __( 'Being taken out of your calendar: %d', 'zorderz' ),
			'Nothing to add yet. New appointments will be copied from now on.' => __( 'Nothing to add yet. New appointments will be copied from now on.', 'zorderz' ),
			'Saved' => __( 'Saved', 'zorderz' ),
			'That could not be saved. Try again.' => __( 'That could not be saved. Try again.', 'zorderz' ),
			'Copies of appointments that could not be taken out of that calendar: %d. Please delete them there.' => __( 'Copies of appointments that could not be taken out of that calendar: %d. Please delete them there.', 'zorderz' ),
			'Your appointments in it will be taken out. Press again.' => __( 'Your appointments in it will be taken out. Press again.', 'zorderz' ),
		);
	}

	/* ══ small things ═════════════════════════════════════════════════ */

	private static function t_map(): string {
		global $wpdb;
		return $wpdb->prefix . 'zsch_writeback_map';
	}

	private static function t_appts(): string {
		global $wpdb;
		return $wpdb->prefix . 'zsch_appointments';
	}

	/** Until the site's tables are brought up to date (files copied over an older version) this class does nothing. */
	private static function ready(): bool {
		global $wpdb;
		if ( ! self::$ready ) {
			self::$ready = 'occurrence' === $wpdb->get_var( 'SHOW COLUMNS FROM `' . self::t_map() . "` LIKE 'occurrence'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
		}
		return self::$ready;
	}

	/** Forget what this request worked out (tests: each is a request). */
	public static function flush(): void {
		self::$soon_appts = array();
		self::$soon_feeds = array();
		self::$resting    = array();
		self::$left       = 0;
	}

	/** Numbers only, never what an appointment says. */
	private static function log( string $msg ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZSCH Writeback: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
