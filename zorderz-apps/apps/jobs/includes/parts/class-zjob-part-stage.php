<?php
/**
 * ZJOB_Part_Stage — where each Project stands, when anything last happened to it, what kind of work it is and who sold it.
 *
 * WHY IT IS KEPT. A list of thousands of Projects is sorted by where each stands and by its last activity, and counts
 * them. Both follow from a dozen other records, so they are worked out one batch at a time and kept in
 * {prefix}zjob_project_stage, one row per Project; the list, its counts and its pages are then plain statements over that
 * table (ZJOB_Part_Search). Nothing here is the truth itself: wiping the table loses nothing, the sweep fills it again.
 *
 *   stage         quote | accepted | scheduled | in_progress | installed | closed | cancelled   what a card says (STAGES)
 *   section       working | quote | done | older                                                which part of the list
 *   activity_ts   the newest thing that happened, as a UTC time
 *   work_ts       the same without what the billing system says (an invoice, a payment)
 *   kinds         the kinds of work, for a card and the Kind filter; line_kinds, for the steps of My next
 *   is_test       a test, by its customer's name or because an administrator said so (ZJOB_Project_Locate::is_test())
 *   and           the seller, the jobs done of how many, the day the work was finished, a receipt, the customer and the
 *                 words a search looks in
 *
 * WHO KEEPS IT. Whatever changes a Project says so (soon()): a job, an estimate, an acceptance, a visit, a confirmed person,
 * a mark, a close-out, the customer's agreement; its row is worked out again when that request has answered. The sweep
 * (Zjob_Project_Sweep) goes over the rest, the longest unseen first, because some of it moves with the clock alone.
 *
 * MONEY. That a Project is paid, or was billed on a day, is for people who may see its amounts. So `paid` is a column of its
 * own and is only said to somebody who may see this Project's money (of(), with a viewer), and the last activity somebody
 * reads leaves the billing days out unless they see every Project's money (sees_billing()). The section goes by the work
 * alone, as everybody sees it: a payment never moves a finished Project back up.
 *
 * Local reads only: no billing system, no CRM and no map is asked.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-zjob-stage-rules.php';
require_once dirname( __DIR__ ) . '/class-zjob-project-marks.php';
require_once dirname( __DIR__ ) . '/class-zjob-project-types.php';
require_once dirname( __DIR__ ) . '/class-zjob-visits.php';

class ZJOB_Part_Stage {

	const DB_VERSION = '1.1.0';
	const OPT_DB     = 'zjob_stage_db_version';

	const WORKING = 'working';
	const QUOTE   = 'quote';
	const DONE    = 'done';
	const OLDER   = 'older';

	/** The section of the tests, for an administrator, where the business keeps them out of its lists (ZJOB_Part_Tests). No row is kept under it. */
	const TESTS = 'tests';

	/** The sections of the list, top to bottom. */
	const SECTIONS = array( self::WORKING, self::QUOTE, self::DONE, self::OLDER );

	const STAGES = array( 'quote', 'accepted', 'scheduled', 'in_progress', 'installed', 'paid', 'closed', 'cancelled' );

	/** A visit that began this long ago still counts as booked: the work has just been done. */
	const VISIT_GRACE_DAYS = 7;

	/** Projects worked out in one go, and the most one look at the list places by itself. */
	const CHUNK = 50;
	const PLACE = 100;

	/** Rows go stale by the clock: a current one after an hour, an older one after a day. */
	const FRESH_S       = 3600;
	const FRESH_OLDER_S = 86400;

	/** Lines of one estimate looked at for its kinds of work. */
	const MAX_LINES = 40;

	/** Injected in tests: "now" as a unix time. */
	public static $now = null;

	/** @var array<string,true> Projects to work out again when this request has answered */
	private static $queue = array();

	/** @var array<string,int[]> what changed, still to be traced to its Project: system => ids */
	private static $trace = array();

	/** @var array<int,bool> */
	private static $billing = array();

	public static function init(): void {
		add_action( 'zjob_handoff_created', array( __CLASS__, 'on_job' ), 30, 1 );
		add_action( 'zjob_job_audited', array( __CLASS__, 'on_job' ), 30, 1 );
		add_action( 'zest_estimate_saved', array( __CLASS__, 'on_estimate' ), 30, 1 );
		add_action( 'zest_estimate_accepted', array( __CLASS__, 'on_estimate' ), 30, 1 );
		add_action( 'zest_estimate_accepted_backlog', array( __CLASS__, 'on_estimate' ), 30, 1 );
		foreach ( array( 'zsch_appointment_created', 'zsch_appointment_updated', 'zsch_appointment_deleted' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_visit' ), 99, 1 );
		}
		add_action( 'zjob_repair_logged', array( __CLASS__, 'soon' ), 30, 1 );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'phrases' ) );
		ZJOB_Project_Parts::add( 'stage', array( 'detail' => array( __CLASS__, 'detail' ), 'pv' => true ) );
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/* ── the table ───────────────────────────────────────────────────────────────────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_project_stage';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			project_id CHAR(26) NOT NULL DEFAULT '',
			section VARCHAR(10) NOT NULL DEFAULT '',
			stage VARCHAR(16) NOT NULL DEFAULT '',
			since_day DATE NULL DEFAULT NULL,
			paid TINYINT(1) NOT NULL DEFAULT 0,
			paid_on DATE NULL DEFAULT NULL,
			activity_ts INT(10) UNSIGNED NOT NULL DEFAULT 0,
			work_ts INT(10) UNSIGNED NOT NULL DEFAULT 0,
			jobs_n SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
			jobs_done SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
			finished_on DATE NULL DEFAULT NULL,
			seller_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			is_repair TINYINT(1) NOT NULL DEFAULT 0,
			is_test TINYINT(1) NOT NULL DEFAULT 0,
			kinds VARCHAR(190) NOT NULL DEFAULT '',
			line_kinds VARCHAR(190) NOT NULL DEFAULT '',
			kinds_key CHAR(32) NOT NULL DEFAULT '',
			receipt_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			receipt_proof TINYINT(1) NOT NULL DEFAULT 0,
			receipt_on DATE NULL DEFAULT NULL,
			home_key VARCHAR(40) NOT NULL DEFAULT '',
			customer VARCHAR(191) NOT NULL DEFAULT '',
			business VARCHAR(191) NOT NULL DEFAULT '',
			address VARCHAR(255) NOT NULL DEFAULT '',
			find_words TEXT NULL,
			bill_words VARCHAR(190) NOT NULL DEFAULT '',
			placed_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (project_id),
			KEY section (section, activity_ts),
			KEY home_key (home_key),
			KEY placed_at (placed_at)
		) " . $wpdb->get_charset_collate() . ';' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
			update_option( self::OPT_DB, self::DB_VERSION, true );
		}
	}

	public static function ready(): bool {
		return self::DB_VERSION === get_option( self::OPT_DB, '' );
	}

	/* ── the words ───────────────────────────────────────────────────────────────────────────────────────── */

	/** What a stage is called on a card. */
	public static function label( string $stage ): string {
		$words = array(
			'quote'       => __( 'Quote', 'zorderz' ),
			'accepted'    => __( 'Accepted', 'zorderz' ),
			'scheduled'   => __( 'Scheduled', 'zorderz' ),
			'in_progress' => __( 'In progress', 'zorderz' ),
			'installed'   => ZJOB_Stage_Rules::finished_word(),
			'paid'        => __( 'Paid', 'zorderz' ),
			'closed'      => __( 'Closed out', 'zorderz' ),
			'cancelled'   => __( 'Cancelled', 'zorderz' ),
		);
		return $words[ $stage ] ?? '';
	}

	/** The heading of a section, and the line under it: { label, note }. */
	public static function section_words( string $section ): array {
		$d = ZJOB_Stage_Rules::days();
		switch ( $section ) {
			case self::WORKING:
				return array( 'label' => __( 'Sold and in progress', 'zorderz' ), 'note' => __( 'Accepted or under way, newest activity first.', 'zorderz' ) );
			case self::QUOTE:
				/* translators: %d: days */
				return array( 'label' => __( 'Open quotes', 'zorderz' ), 'note' => sprintf( _n( 'Not accepted yet, with something happening in the last %d day.', 'Not accepted yet, with something happening in the last %d days.', $d['quote_days'], 'zorderz' ), $d['quote_days'] ) );
			case self::DONE:
				/* translators: %d: days */
				return array( 'label' => __( 'Finished lately', 'zorderz' ), 'note' => sprintf( _n( 'Finished in the last %d day.', 'Finished in the last %d days.', $d['finished_days'], 'zorderz' ), $d['finished_days'] ) );
			case self::OLDER:
				return array( 'label' => __( 'Older', 'zorderz' ), 'note' => __( 'Quiet quotes, work finished a while ago, and what was called off.', 'zorderz' ) );
			case self::TESTS:
				return array( 'label' => __( 'Tests', 'zorderz' ), 'note' => __( 'Kept out of everybody\'s list. Open one to say that it is not a test.', 'zorderz' ) );
			default:
				return array( 'label' => __( 'Being sorted', 'zorderz' ), 'note' => __( 'Just added. They are sorted within the hour.', 'zorderz' ) );
		}
	}

	/** What this class writes on a page itself, for the platform's list of an app's own phrases (an account in Privacy View). */
	public static function phrases( $phrases ) {
		$own = array_map( array( __CLASS__, 'label' ), self::STAGES );
		foreach ( array_merge( self::SECTIONS, array( self::TESTS, '' ) ) as $s ) {
			$own = array_merge( $own, array_values( self::section_words( $s ) ) );
		}
		return array_values( array_unique( array_merge( is_array( $phrases ) ? $phrases : array(), $own ) ) );
	}

	/* ── deciding (pure) ─────────────────────────────────────────────────────────────────────────────────── */

	/** A stored UTC time as seconds, 0 for none. PURE. */
	public static function ts( $utc ): int {
		$s = trim( (string) $utc );
		if ( '' === $s || 0 === strpos( $s, '0000' ) ) {
			return 0;
		}
		$t = strtotime( $s . ' UTC' );
		return false === $t || $t < 0 ? 0 : (int) $t;
	}

	/** The newest of some times. One that is more than a day ahead is a typing slip or an appointment, not something that happened. PURE. */
	public static function newest( array $times, int $now ): int {
		$best = 0;
		foreach ( $times as $t ) {
			if ( (int) $t > $best && (int) $t <= $now + 86400 ) {
				$best = (int) $t;
			}
		}
		return $best;
	}

	/** Is the work finished: every job that was not cancelled is done, somebody marked it, or a receipt proves it and no job is open? PURE. */
	public static function is_finished( array $f ): bool {
		if ( '' !== $f['installed_on'] || 'completed' === self::by_jobs( $f ) ) {
			return true;
		}
		return ! empty( $f['receipt']['proof'] ) && 0 === $f['jobs']['open'];
	}

	/** What its jobs say of a Project: 'completed' | 'cancelled' | 'open'; without jobs, the Project's own state. PURE. */
	private static function by_jobs( array $f ): string {
		$j = $f['jobs'];
		if ( $j['open'] > 0 ) {
			return 'open';
		}
		if ( $j['done'] > 0 ) {
			return 'completed';
		}
		if ( $j['cancelled'] > 0 ) {
			return 'cancelled';
		}
		return in_array( $f['state'], array( 'completed', 'cancelled' ), true ) ? $f['state'] : 'open';
	}

	/** Did the customer say yes? An accepted or billed estimate, a signed agreement, or a job that is not cancelled. PURE. */
	public static function is_sold( array $f ): bool {
		return in_array( $f['quote'], array( 'accepted', 'invoiced' ), true ) || $f['jobs']['open'] + $f['jobs']['done'] > 0;
	}

	/**
	 * Where a Project stands, from its facts alone: { stage, since, section }. PURE.
	 *
	 * @param array $f {
	 *   state (the Project's own), jobs { open, busy, done, cancelled: how many; busy: those of the open that are begun },
	 *   quote '' | quoted | accepted | invoiced, asked_on, accepted_on, installed_on, done_on, closed_reason, closed_on,
	 *   agr_state, agr_on, agr_refund_by: days or '', receipt { proof: bool, day } or null, visit_ts, work_ts, today 'Y-m-d'
	 * }
	 * @param array $days ZJOB_Stage_Rules::days()
	 */
	public static function decide( array $f, array $days, int $now ): array {
		$means = ZJOB_Stage_Rules::means( $f['closed_reason'] );
		$say   = static function ( string $stage, string $since, string $section ): array {
			return array( 'stage' => $stage, 'since' => $since, 'section' => $section );
		};
		$ago   = $f['work_ts'] > 0 ? ( $now - $f['work_ts'] ) / 86400 : PHP_INT_MAX;

		if ( '' !== $means ) {
			// Closing is not itself work: an old Project closed out today stays as old as its last work.
			return $say( 'cancelled' === $means ? 'cancelled' : 'closed', $f['closed_on'], 'finished' === $means && $ago <= $days['finished_days'] ? self::DONE : self::OLDER );
		}
		if ( 'cancelled' === $f['agr_state'] ) {
			// Somebody has to refund the customer: it stays in sight through the last day that is due, and for good while that day is not known.
			return $say( 'cancelled', $f['agr_on'], '' === $f['agr_refund_by'] || $f['today'] <= $f['agr_refund_by'] ? self::WORKING : self::OLDER );
		}
		$by     = self::by_jobs( $f );
		$booked = $f['visit_ts'] > 0 && $f['visit_ts'] >= $now - self::VISIT_GRACE_DAYS * 86400;
		if ( $f['jobs']['open'] > 0 ) {
			$section = self::WORKING; // work to do, however old
		} elseif ( 'completed' === $by ) {
			$section = $ago <= $days['finished_days'] ? self::DONE : self::OLDER;
		} elseif ( 'cancelled' === $by ) {
			$section = self::OLDER;
		} elseif ( self::is_sold( $f ) ) {
			$section = $booked || $ago <= $days['sold_days'] ? self::WORKING : self::OLDER;
		} else {
			$section = $ago <= $days['quote_days'] ? self::QUOTE : self::OLDER;
		}
		if ( 'cancelled' === $by ) {
			return $say( 'cancelled', '', $section );
		}
		if ( self::is_finished( $f ) ) {
			return $say( 'installed', self::finished_on( $f ), $section );
		}
		if ( $f['jobs']['busy'] > 0 || ( $f['jobs']['done'] > 0 && $f['jobs']['open'] > 0 ) ) {
			return $say( 'in_progress', '', $section );
		}
		if ( self::is_sold( $f ) ) {
			return $booked ? $say( 'scheduled', '', $section ) : $say( 'accepted', $f['accepted_on'], $section );
		}
		return $say( 'quote', $f['asked_on'], $section );
	}

	/** The day the work was finished: the one somebody gave, else the receipt's, else the last job's. '' when it is not, or nobody knows. PURE. */
	public static function finished_on( array $f ): string {
		if ( '' !== $f['installed_on'] ) {
			return $f['installed_on'];
		}
		if ( ! empty( $f['receipt']['proof'] ) && 0 === $f['jobs']['open'] && '' !== $f['receipt']['day'] ) {
			return $f['receipt']['day'];
		}
		return self::is_finished( $f ) ? $f['done_on'] : '';
	}

	/* ── the kinds of work ───────────────────────────────────────────────────────────────────────────────── */

	/** The lines of some estimates as { name, description }. */
	private static function lines( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$json = (string) ( $r['items_json'] ?? '' );
			$list = class_exists( 'ZEST_Book' ) ? ZEST_Book::lines_from_items( $json ) : array_map( static function ( $l ) {
				return is_array( $l ) ? array( 'name' => (string) ( $l['description'] ?? '' ), 'description' => (string) ( $l['sub_description'] ?? '' ) ) : array( 'name' => '', 'description' => '' );
			}, (array) json_decode( $json, true ) );
			$out  = array_merge( $out, array_slice( $list, 0, self::MAX_LINES ) );
		}
		return $out;
	}

	/** Some words as they are kept in a column: ",a,b,", '' for none. PURE. */
	public static function pack( array $slugs ): string {
		$out = ',';
		foreach ( array_unique( $slugs ) as $s ) {
			$s = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) );
			if ( '' !== $s && strlen( $out . $s ) < 189 ) {
				$out .= $s . ',';
			}
		}
		return ',' === $out ? '' : $out;
	}

	/** pack() taken apart. PURE. @return string[] */
	public static function unpack( string $kept ): array {
		return array_values( array_filter( explode( ',', $kept ), 'strlen' ) );
	}

	/**
	 * The kinds of work: { kinds, line_kinds }, both packed. `kinds` is what a card says and the filter picks: the business's
	 * own kinds of project its lines and jobs name (ZJOB_Project_Types); where the business has named none, the kinds of its
	 * jobs. `line_kinds` is every kind the lines alone name, kinds of project and kinds of job, for sold work that has no job yet.
	 *
	 * @param string[] $components the kinds of its jobs
	 */
	private static function kinds( array $rows, array $components, bool $repair ): array {
		$types = ZJOB_Project_Types::types();
		$shown = $repair && '' !== ZJOB_Project_Types::repair_type() ? array( ZJOB_Project_Types::repair_type() ) : array();
		$asked = array();
		foreach ( self::lines( $rows ) as $l ) {
			$name  = (string) $l['name'];
			$desc  = (string) $l['description'];
			$shown = $types ? array_merge( $shown, ZJOB_Project_Types::types_for_line( $name, $desc ) ) : $shown;
			$job   = apply_filters( 'zdz_job_classify_component', null, trim( $name . ' ' . $desc ) ); // the catalog's word, never a guess
			if ( is_string( $job ) && '' !== $job ) {
				$asked[] = sanitize_key( $job );
			}
		}
		$lines = array_merge( $shown, $asked );
		foreach ( $components as $c ) {
			$shown = isset( $types[ $c ] ) ? array_merge( $shown, array( $c ) ) : ( $types ? array_merge( $shown, ZJOB_Project_Types::types_for_line( zjob_component_label( $c ) ) ) : $shown );
		}
		$shown = $shown ? ZJOB_Project_Types::ordered( array_unique( $shown ) ) : array_diff( array_merge( $components, $asked ), array( 'other' ) );
		return array( 'kinds' => self::pack( $shown ), 'line_kinds' => self::pack( $lines ) );
	}

	/** What a kind is called, a kind of project or of job. */
	public static function kind_label( string $slug ): string {
		$types = ZJOB_Project_Types::types();
		return $types[ $slug ] ?? ( function_exists( 'zjob_component_label' ) ? zjob_component_label( $slug ) : $slug );
	}

	/* ── reading ─────────────────────────────────────────────────────────────────────────────────────────── */

	/** A time written on the site's clock as UTC seconds, 0 for none. */
	private static function site_ts( $at ): int {
		$s = substr( trim( (string) $at ), 0, 19 );
		if ( strlen( $s ) < 10 || 0 === strpos( $s, '0000' ) ) {
			return 0;
		}
		try {
			return max( 0, ( new DateTimeImmutable( $s, function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) ) )->getTimestamp() );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** A day at noon on the site's clock as UTC seconds, 0 for none. */
	private static function noon( string $day ): int {
		return '' === $day ? 0 : self::site_ts( $day . ' 12:00:00' );
	}

	/** The site's day of a UTC time, '' for none. */
	public static function day_of( int $ts ): string {
		return $ts > 0 ? ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) )->format( 'Y-m-d' ) : '';
	}

	/** Read rows, or say that it could not: a fact nobody read is not a fact that is not so. */
	private static function read( string $sql, array $args ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL of this class over the platform's own tables; every value is a placeholder or a whole number.
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			throw new RuntimeException( 'could not be read' );
		}
		return $rows;
	}

	private static function marks( int $n ): string {
		return implode( ',', array_fill( 0, $n, '%s' ) );
	}

	/** The columns of a job this class reads beside those of brief(). */
	const JOB_COLS = array( 'component', 'created_at', 'started_at', 'worker_done_at', 'closed_at', 'updated_at', 'eta_at', 'customer_name', 'customer_business', 'crm_contact_id', 'scheduled_appt_id', 'scheduled_start_utc' );

	/**
	 * Everything decide() and a card need of some Projects, in a few statements however many there are: [ project id => facts ];
	 * one that is gone is null. Throws when something could not be read.
	 *
	 * @param string[] $ids at most CHUNK of them
	 */
	private static function facts( array $ids ): array {
		$now   = self::now();
		$brief = Zjob_Project::brief( $ids, self::JOB_COLS );
		$rows  = Zjob_Project::estimate_rows( $ids );
		$marks = ZJOB_Project_Marks::rows( $ids );
		if ( null === $brief || null === $marks || ( null === $rows && class_exists( 'ZEST_DB' ) ) ) {
			throw new RuntimeException( 'could not be read' );
		}
		$bill  = Zjob_Project::billing_facts( $ids );
		$held  = array();
		foreach ( self::read( 'SELECT work_item_id, `system`, external_id, external_version FROM ' . Zdz_Flow_DB::refs() . " WHERE `system` IN ('appointment','repair','invoice') AND work_item_id IN (" . self::marks( count( $ids ) ) . ')', $ids ) as $r ) {
			// An invoice by the number printed on it, where that is kept beside the billing system's id.
			$held[ (string) $r['work_item_id'] ][ (string) $r['system'] ][] = 'invoice' === $r['system'] && '' !== (string) $r['external_version'] ? (string) $r['external_version'] : (string) $r['external_id'];
		}
		// The jobs' own record, on the site's clock.
		$jobs = array();
		$appt = array();
		foreach ( $brief as $pid => $p ) {
			foreach ( $p ? $p['jobs'] : array() as $j ) {
				$jobs[ (int) $j['id'] ] = true;
				$appt[]                 = (int) ( $j['scheduled_appt_id'] ?? 0 );
			}
			$appt[] = (int) ( $held[ $pid ]['appointment'][0] ?? 0 );
		}
		$last = array();
		if ( $jobs && class_exists( 'ZJOB_Events' ) ) {
			ZJOB_Events::ensure_schema();
			foreach ( self::read( 'SELECT job_id, MAX(created_at) AS at FROM ' . ZJOB_Events::table() . ' WHERE job_id IN (' . implode( ',', array_keys( $jobs ) ) . ') GROUP BY job_id', array() ) as $r ) {
				$last[ (int) $r['job_id'] ] = self::site_ts( $r['at'] );
			}
		}
		$noted  = self::noted( $ids );
		$visits = ZJOB_Visits::rows( $appt );
		if ( null === $visits ) {
			throw new RuntimeException( 'could not be read' );
		}
		$out = array();
		foreach ( $ids as $pid ) {
			$out[ $pid ] = empty( $brief[ $pid ] ) ? null
				: self::facts_of( $brief[ $pid ], (array) ( $rows[ $pid ] ?? array() ), $marks[ $pid ] ?? ZJOB_Project_Marks::NONE, (array) ( $bill[ $pid ] ?? array() ), $held[ $pid ] ?? array(), $last, (int) ( $noted[ $pid ] ?? 0 ), $visits, $now );
		}
		return $out;
	}

	/** When somebody last wrote a note everybody on the job may read; a note that is only its writer's says nothing here. */
	private static function noted( array $ids ): array {
		$out = array();
		if ( class_exists( 'ZNOTE_DB' ) && method_exists( 'ZNOTE_DB', 'notes' ) && method_exists( 'ZNOTE_DB', 'ready' ) && ZNOTE_DB::ready() ) {
			foreach ( self::read( 'SELECT anchor_id, MAX(created_at) AS at FROM ' . ZNOTE_DB::notes() . " WHERE anchor_kind = 'project' AND share = 'job' AND deleted_at IS NULL AND anchor_id IN (" . self::marks( count( $ids ) ) . ') GROUP BY anchor_id', $ids ) as $r ) {
				$out[ (string) $r['anchor_id'] ] = self::ts( $r['at'] );
			}
		}
		return $out;
	}

	/** One Project's facts, from what facts() read. */
	private static function facts_of( array $p, array $rows, array $mark, array $bill, array $held, array $last, int $noted, array $visits, int $now ): array {
		$n     = array( 'open' => 0, 'busy' => 0, 'done' => 0, 'cancelled' => 0 );
		$at    = array( $noted, self::noon( $mark['installed_on'] ), self::noon( $mark['agr_on'] ) );
		$done  = 0;
		$start = array();
		$kinds = array();
		$who   = array( 'customer' => '', 'business' => '', 'address' => '' );
		$words = array(); // every name and street there is, for the search: a job may be for a tenant and its estimate for the owner
		$cols  = array( 'customer' => 'customer_name', 'business' => 'customer_business', 'address' => 'customer_address' );
		foreach ( $p['jobs'] as $j ) {
			$st = (string) $j['status'];
			if ( in_array( $st, array( 'open', 'in_progress', 'pending_close' ), true ) ) {
				$n['open']++;
				$n['busy'] += 'open' === $st ? 0 : 1;
				$v          = $visits[ (int) $j['scheduled_appt_id'] ] ?? null;
				$start[]    = $v ? self::ts( $v['start_utc'] ) : 0;
			} else {
				$n[ 'done' === $st ? 'done' : 'cancelled' ]++;
			}
			foreach ( array( 'created_at', 'started_at', 'worker_done_at', 'closed_at', 'eta_at' ) as $c ) { // never updated_at: a pass over the calendar touches it
				$at[] = self::ts( $j[ $c ] );
			}
			$at[] = (int) ( $last[ (int) $j['id'] ] ?? 0 );
			if ( 'done' === $st ) {
				$done = max( $done, self::ts( $j['worker_done_at'] ) ?: ( self::ts( $j['closed_at'] ) ?: self::ts( $j['updated_at'] ) ) );
			}
			$kinds[] = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $j['component'] ) );
			foreach ( $cols as $k => $c ) {
				$words[]   = trim( (string) $j[ $c ] );
				$who[ $k ] = '' !== $who[ $k ] ? $who[ $k ] : end( $words );
			}
		}
		if ( ! empty( $held['repair'] ) && class_exists( 'ZJOB_Repair_Log' ) ) { // a repair stands under what was repaired, too
			$kinds[] = ZJOB_Repair_Log::kind_for( ZJOB_Repair_Log::records( array( (string) $p['id'] ) )[ (string) $p['id'] ] ?? array() );
		}
		$own     = $visits[ (int) ( $held['appointment'][0] ?? 0 ) ] ?? null;
		$start[] = $own ? self::ts( $own['start_utc'] ) : 0;

		// A Project may be made of an estimate months after it was written: what happened then is the estimate, not the Project.
		$made     = 0;
		$sent     = 0;
		$accepted = array();
		$numbers  = array();
		$invoices = array_map( 'strval', $held['invoice'] ?? array() );
		foreach ( $rows as $r ) {
			$made       = max( $made, self::site_ts( $r['created_at'] ?? '' ) );
			$sent       = max( $sent, self::ts( $r['sent_at'] ?? '' ) );
			$accepted[] = self::ts( $r['accepted_at'] ?? '' );
			$numbers    = array_merge( $numbers, array( (string) ( $r['doc_number'] ?? '' ), (string) ( $r['billing_doc_num'] ?? '' ) ) );
			$invoices[] = (string) ( $r['billing_invoice_num'] ?? '' );
			foreach ( Zjob_Project::facts_of_estimate( $r ) as $k => $v ) {
				$k         = 'name' === $k ? 'customer' : $k;
				$words[]   = $v;
				$who[ $k ] = '' !== $who[ $k ] ? $who[ $k ] : $v;
			}
		}
		$at[] = $made > 0 ? $made : self::ts( $p['created_at'] );
		$at   = array_merge( $at, array( $sent ), $accepted );
		if ( '' === $who['customer'] && '' === $who['business'] ) { // neither a job nor an estimate: what was said when it was made
			$said            = Zjob_Project::customer_facts( $p['id'] );
			$who['customer'] = $said['name'];
			$who['business'] = $said['business'];
			$who['address']  = '' !== $who['address'] ? $who['address'] : $said['address'];
		}
		$clean    = static function ( array $list ): array {
			return array_values( array_unique( array_filter( array_map( static function ( $v ) {
				return ltrim( trim( (string) $v ), '#' );
			}, $list ), static function ( $v ) {
				return '' !== $v && '0' !== $v;
			} ) ) );
		};
		$numbers  = $clean( $numbers );
		$invoices = $clean( $invoices );
		$signed   = 'signed' === $mark['agr_state'];
		$f        = array(
			'id'            => (string) $p['id'],
			'state'         => (string) $p['state'],
			'code'          => (string) $p['human_code'],
			'jobs'          => $n,
			'quote'         => Zjob_Project::quote_of( $rows, $signed, ! empty( $bill['invoiced'] ) ),
			'asked_on'      => self::day_of( $sent > 0 ? $sent : ( $made > 0 ? $made : self::ts( $p['created_at'] ) ) ),
			'accepted_on'   => array_filter( $accepted ) ? self::day_of( min( array_filter( $accepted ) ) ) : ( $signed ? $mark['agr_on'] : '' ),
			'installed_on'  => $mark['installed_on'],
			'done_on'       => self::day_of( $done ),
			'closed_reason' => $mark['closed_reason'],
			'closed_on'     => self::day_of( self::ts( $mark['closed_at'] ) ),
			'agr_state'     => $mark['agr_state'],
			'agr_on'        => $mark['agr_on'],
			'agr_refund_by' => $mark['agr_refund_by'],
			'visit_ts'      => max( $start ),
			'work_ts'       => self::newest( $at, $now ),
			'today'         => self::day_of( $now ),
			'paid'          => ! empty( $bill['paid'] ),
			'paid_on'       => ZJOB_Project_Marks::day( $bill['paid_on'] ?? '' ),
			'seller_id'     => (int) ( $p['confirmed']['seller'] ?? 0 ) > 0 ? (int) $p['confirmed']['seller'] : (int) $p['created_by'],
			'repair'        => ! empty( $held['repair'] ),
			'components'    => array_values( array_unique( array_filter( $kinds, 'strlen' ) ) ),
			'job_ids'       => array_map( 'intval', array_column( $p['jobs'], 'id' ) ),
			'rows'          => $rows,
			'words'         => array_values( array_unique( array_filter( array_merge( $words, array_values( $who ) ), 'strlen' ) ) ),
			'numbers'       => $numbers,
			'invoices'      => $invoices,
			'all_jobs'      => $p['jobs'],
		) + $who;
		$f['activity_ts'] = self::newest( array( $f['work_ts'], self::noon( ZJOB_Project_Marks::day( $bill['invoiced_on'] ?? '' ) ), self::noon( $f['paid_on'] ) ), $now );
		return $f;
	}

	/**
	 * The receipt for a Project's finished work, asked of whichever app makes receipts: { id, proof, day }. An array of
	 * nothing when there is none, null when it could not be asked (what is kept then stays).
	 *
	 * A receipt a person signed or approved is proof that the work is finished; a draft proves nothing yet. Payment never does.
	 */
	public static function receipt_for( array $numbers, array $job_ids ): ?array {
		$none = array( 'id' => 0, 'proof' => false, 'day' => '' );
		if ( ! has_filter( 'zrcpt_receipt_for' ) ) {
			return null;
		}
		try {
			$r = $numbers || $job_ids ? apply_filters( 'zrcpt_receipt_for', null, array_map( 'strval', $numbers ), array_map( 'intval', $job_ids ) ) : null;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: whether a Project has a receipt could not be asked (' . get_class( $e ) . ').' );
			return null;
		}
		if ( ! is_array( $r ) || (int) ( $r['id'] ?? 0 ) <= 0 ) {
			return $none;
		}
		return array( 'id' => (int) $r['id'], 'proof' => ! empty( $r['signed'] ) || ! empty( $r['approved'] ), 'day' => ZJOB_Project_Marks::day( is_string( $r['day'] ?? null ) ? $r['day'] : '' ) );
	}

	/* ── keeping ─────────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Work these Projects out again and keep them; a row of a Project that is gone is dropped. How many were kept.
	 *
	 * @param string[] $ids
	 */
	public static function refresh( array $ids ): int {
		$n   = 0;
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ), static function ( $id ) {
			return 1 === preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $id );
		} ) ) );
		foreach ( self::ready() ? array_chunk( $ids, self::CHUNK ) : array() as $part ) {
			try {
				$n += self::keep( self::facts( $part ), (array) self::rows( $part, false ) );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Jobs: where some Projects stand could not be worked out (' . get_class( $e ) . ').' ); // they keep what they had
			}
		}
		return $n;
	}

	/** Keep the rows of some facts. $was: what is kept of them now. */
	private static function keep( array $facts, array $was ): int {
		global $wpdb;
		$days = ZJOB_Stage_Rules::days();
		$now  = self::now();
		$rows = array();
		$gone = array();
		$set  = implode( '|', array_keys( ZJOB_Project_Types::types() ) );
		if ( is_callable( array( 'ZJOB_Project_Homes', 'ready_for' ) ) ) { // whose home each is, read for all of them at once
			ZJOB_Project_Homes::ready_for( array_map( 'strval', array_keys( array_filter( $facts ) ) ) );
		}
		foreach ( $facts as $pid => $f ) {
			if ( null === $f ) {
				$gone[] = (string) $pid;
				continue;
			}
			$old = $was[ $pid ] ?? array();
			$got = 'cancelled' !== $f['agr_state'] && self::is_sold( $f ) ? self::receipt_for( array_merge( $f['invoices'], $f['numbers'] ), $f['job_ids'] ) : array( 'id' => 0, 'proof' => false, 'day' => '' );
			$f['receipt'] = null !== $got ? $got : array( 'id' => (int) ( $old['receipt_id'] ?? 0 ), 'proof' => ! empty( $old['receipt_proof'] ), 'day' => (string) ( $old['receipt_on'] ?? '' ) );

			// Naming the items of an estimate's lines takes a moment, so it is done again only when what it is read from changed.
			$key   = md5( implode( "\n", array_map( 'strval', array_column( $f['rows'], 'items_json' ) ) ) . '|' . implode( ',', $f['components'] ) . '|' . ( $f['repair'] ? 'r' : '' ) . '|' . $set );
			$kinds = ( $old['kinds_key'] ?? '' ) === $key ? array( 'kinds' => $old['kinds'], 'line_kinds' => $old['line_kinds'] ) : self::kinds( $f['rows'], $f['components'], $f['repair'] );
			$at    = self::decide( $f, $days, $now );
			$done  = self::finished_on( $f );
			$rows[] = array(
				'project_id'    => (string) $pid,
				'section'       => $at['section'],
				'stage'         => $at['stage'],
				'since_day'     => '' !== $at['since'] ? $at['since'] : null,
				'paid'          => $f['paid'] ? 1 : 0,
				'paid_on'       => '' !== $f['paid_on'] ? $f['paid_on'] : null,
				'activity_ts'   => $f['activity_ts'],
				'work_ts'       => $f['work_ts'],
				'jobs_n'        => min( 65000, $f['jobs']['open'] + $f['jobs']['done'] ),
				'jobs_done'     => min( 65000, $f['jobs']['done'] ),
				'finished_on'   => '' !== $done ? $done : null,
				'seller_id'     => $f['seller_id'],
				'is_repair'     => $f['repair'] ? 1 : 0,
				'is_test'       => ZJOB_Project_Locate::is_test( (string) $pid, $f['customer'] ) || ZJOB_Project_Locate::is_test( (string) $pid, $f['business'] ) ? 1 : 0,
				'kinds'         => $kinds['kinds'],
				'line_kinds'    => $kinds['line_kinds'],
				'kinds_key'     => $key,
				'receipt_id'    => $f['receipt']['id'],
				'receipt_proof' => $f['receipt']['proof'] ? 1 : 0,
				'receipt_on'    => '' !== $f['receipt']['day'] ? $f['receipt']['day'] : null,
				'home_key'      => class_exists( 'ZJOB_Project_Homes' ) ? ZJOB_Project_Homes::home_key( ZJOB_Project_Homes::client_of( (string) $pid, $f['all_jobs'] ), $f['address'] ) : '',
				'customer'      => self::cut( $f['customer'], 191 ),
				'business'      => self::cut( $f['business'], 191 ),
				'address'       => self::cut( $f['address'], 255 ),
				'find_words'    => self::cut( ZJOB_Part_Search::fold( implode( ' | ', array_filter( array_merge( $f['words'], array( $f['code'] ), $f['numbers'] ), 'strlen' ) ) ), 2000 ),
				'bill_words'    => self::cut( ZJOB_Part_Search::fold( implode( ' | ', $f['invoices'] ) ), 190 ),
				'placed_at'     => gmdate( 'Y-m-d H:i:s', $now ),
			);
		}
		if ( $gone ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE project_id IN (' . self::marks( count( $gone ) ) . ')', $gone ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table; one %s per id.
		}
		return $rows ? self::write( $rows ) : 0;
	}

	private static function cut( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n ) : substr( $s, 0, $n );
	}

	/** One statement for a chunk of rows: each replaces the one that is there. */
	private static function write( array $rows ): int {
		global $wpdb;
		$cols = array_keys( $rows[0] );
		$sets = array();
		$args = array();
		foreach ( $rows as $r ) {
			$one = array();
			foreach ( $r as $v ) {
				if ( null === $v ) {
					$one[] = 'NULL';
					continue;
				}
				$one[]  = is_int( $v ) ? '%d' : '%s';
				$args[] = $v;
			}
			$sets[] = '(' . implode( ', ', $one ) . ')';
		}
		$same = array_map( static function ( $c ) {
			return "{$c} = VALUES({$c})";
		}, array_slice( $cols, 1 ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table and column names; a placeholder for every value.
		$ok = $wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::table() . ' (' . implode( ', ', $cols ) . ') VALUES ' . implode( ', ', $sets ) . ' ON DUPLICATE KEY UPDATE ' . implode( ', ', $same ), $args ) );
		return false === $ok ? 0 : count( $rows );
	}

	/** The Projects to work out next, those with no row first, then the longest unseen. @return string[] */
	public static function due( int $limit ): array {
		global $wpdb;
		if ( ! self::ready() || ! class_exists( 'Zdz_Flow_DB' ) ) {
			return array();
		}
		$lim = max( 1, min( 2000, $limit ) );
		$ids = self::unplaced( $lim );
		if ( count( $ids ) < $lim ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; values are placeholders.
			$old = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT project_id FROM ' . self::table() . ' WHERE placed_at < %s AND ( section <> %s OR placed_at < %s ) ORDER BY placed_at ASC LIMIT %d', gmdate( 'Y-m-d H:i:s', self::now() - self::FRESH_S ), self::OLDER, gmdate( 'Y-m-d H:i:s', self::now() - self::FRESH_OLDER_S ), $lim - count( $ids ) ) );
			$ids = array_merge( $ids, array_map( 'strval', $old ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/** Projects with no row yet, the newest first. @return string[] */
	private static function unplaced( int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables; values are placeholders.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT wi.id FROM ' . Zdz_Flow_DB::work_items() . ' wi LEFT JOIN ' . self::table() . ' st ON st.project_id = wi.id WHERE wi.work_type = %s AND wi.tenant_id = %d AND st.project_id IS NULL ORDER BY wi.created_at DESC LIMIT %d', Zjob_Project::WORK_TYPE, Zdz_Flow_DB::tenant_id(), $limit ) );
		return is_array( $ids ) ? array_map( 'strval', $ids ) : array();
	}

	/** Place a few Projects that have no row yet, so that the list is in order from its first look on. The sweep does the rest. */
	public static function place_some(): void {
		if ( self::ready() ) {
			$ids = self::unplaced( self::PLACE );
			if ( $ids ) {
				self::refresh( $ids );
			}
		}
	}

	/* ── what changes a Project ──────────────────────────────────────────────────────────────────────────── */

	/** Work this Project out again when the request has answered. Never breaks what changed it. @param string $project_id */
	public static function soon( $project_id ): void {
		if ( is_string( $project_id ) && '' !== $project_id ) {
			self::$queue[ $project_id ] = true;
			self::at_the_end();
		}
	}

	private static function trace( string $system, int $id ): void {
		if ( $id > 0 ) {
			self::$trace[ $system ][ $id ] = $id;
			self::at_the_end();
		}
	}

	private static function at_the_end(): void {
		static $asked = false;
		if ( ! $asked ) {
			$asked = true;
			add_action( 'shutdown', array( __CLASS__, 'run_queue' ), 20 );
		}
	}

	/** @param int|array $job a job's id, or what the event says of it */
	public static function on_job( $job ): void {
		self::trace( 'job', is_array( $job ) ? (int) ( $job['job_id'] ?? 0 ) : (int) $job );
	}

	/** @param int|array $estimate an estimate's id, or its row */
	public static function on_estimate( $estimate ): void {
		self::trace( 'estimate', is_array( $estimate ) ? (int) ( $estimate['id'] ?? $estimate['estimate_id'] ?? 0 ) : (int) $estimate );
	}

	/** @param int|array $appt an appointment's id, or what the event says of it */
	public static function on_visit( $appt ): void {
		self::trace( 'appointment', is_array( $appt ) ? (int) ( $appt['id'] ?? $appt['appointment_id'] ?? 0 ) : (int) $appt );
	}

	/** What changed in this request, traced to its Projects and worked out again. */
	public static function run_queue(): void {
		$ids         = self::$queue;
		$trace       = self::$trace;
		self::$queue = array();
		self::$trace = array();
		try {
			foreach ( $trace as $system => $what ) {
				$of = 'job' === $system ? Zjob_Project::of_jobs( array_values( $what ) ) : Zjob_Project::ref_owners( $system, array_values( $what ) );
				foreach ( array_filter( array_map( 'strval', (array) $of ), 'strlen' ) as $pid ) {
					$ids[ $pid ] = true;
				}
			}
			self::refresh( array_map( 'strval', array_keys( $ids ) ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a changed Project could not be placed (' . get_class( $e ) . '). The sweep will.' );
		}
	}

	/* ── answering ───────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The kept rows of these Projects: [ project id => row ]. $place: those with none are worked out first, up to PLACE.
	 * Null when they could not be read.
	 *
	 * @param string[] $ids
	 */
	public static function rows( array $ids, bool $place = true ): ?array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ), 'strlen' ) ) );
		$out = array();
		if ( ! $ids || ! self::ready() ) {
			return $out;
		}
		foreach ( array_chunk( $ids, 300 ) as $part ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table; one %s per id.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE project_id IN (' . self::marks( count( $part ) ) . ')', $part ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $rows as $r ) {
				foreach ( array( 'since_day', 'paid_on', 'finished_on', 'receipt_on' ) as $c ) {
					$r[ $c ] = ZJOB_Project_Marks::day( $r[ $c ] );
				}
				$out[ (string) $r['project_id'] ] = $r;
			}
		}
		$none = $place ? array_slice( array_diff( $ids, array_map( 'strval', array_keys( $out ) ) ), 0, self::PLACE ) : array();
		if ( $none && self::refresh( $none ) > 0 ) {
			$out += (array) self::rows( $none, false );
		}
		return $out;
	}

	/** The Projects of one home (ZJOB_Project_Homes::home_key()). Who may see each is asked elsewhere. @return string[] */
	public static function of_home( string $home_key ): array {
		global $wpdb;
		if ( '' === $home_key || ! self::ready() ) {
			return array();
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT project_id FROM ' . self::table() . ' WHERE home_key = %s ORDER BY project_id DESC LIMIT 200', $home_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; the key is a placeholder.
		return is_array( $ids ) ? array_map( 'strval', $ids ) : array();
	}

	/** Does this person see every Project's money, and so the billing days in "last activity" and in the order of the list? */
	public static function sees_billing( int $uid ): bool {
		if ( ! isset( self::$billing[ $uid ] ) ) {
			$may = $uid > 0 && class_exists( 'ZDZ_Data_Permissions' ) && ZDZ_Data_Permissions::can( $uid, Zjob_Project_Visibility::KEY_REVENUE )
				&& ! ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) && ! ZJOB_Privacy_View::on();
			self::$billing[ $uid ] = (bool) apply_filters( 'zjob_activity_sees_billing', $may, $uid );
		}
		return self::$billing[ $uid ];
	}

	/** Forget what this request found out about people. */
	public static function flush_memo(): void {
		self::$billing = array();
		self::$queue   = array();
		self::$trace   = array();
	}

	/**
	 * What a card says of a kept row: 'paid' in place of 'installed' only for somebody who may see this Project's money.
	 *
	 * @param array|null $project the Project's facts (Zjob_Project::brief()); null: nobody was asked about, and nothing of money is said
	 */
	public static function stage_for( array $row, int $viewer, ?array $project ): string {
		$stage = (string) $row['stage'];
		if ( 'installed' !== $stage || empty( $row['paid'] ) || $viewer <= 0 || null === $project || ZJOB_Privacy_View::on() ) {
			return $stage;
		}
		return Zjob_Project_Visibility::decide_money( $viewer, $project ) ? 'paid' : $stage;
	}

	/**
	 * Where these Projects stand: [ project id => { key, label, since 'Y-m-d' or '', last_activity 'Y-m-d H:i:s' (UTC) } ]. One
	 * nothing is known of is not in the answer. It opens nothing: who may see a Project is asked elsewhere. 'paid' is said
	 * only to a $viewer who may see that Project's money; with none, such a Project is 'installed'.
	 *
	 * @param string[] $project_ids
	 */
	public static function of( array $project_ids, int $viewer = 0 ): array {
		$rows  = (array) self::rows( $project_ids );
		$paid  = $viewer > 0 ? array_keys( array_filter( $rows, static function ( $r ) {
			return ! empty( $r['paid'] ) && 'installed' === $r['stage'];
		} ) ) : array();
		$facts = $paid ? (array) Zjob_Project::brief( array_map( 'strval', $paid ) ) : array();
		$out   = array();
		foreach ( $rows as $pid => $r ) {
			$key                  = self::stage_for( $r, $viewer, $facts[ $pid ] ?? null );
			$out[ (string) $pid ] = array(
				'key'           => $key,
				'label'         => self::label( $key ),
				'since'         => 'paid' === $key ? $r['paid_on'] : $r['since_day'],
				'last_activity' => gmdate( 'Y-m-d H:i:s', (int) $r[ $viewer > 0 && self::sees_billing( $viewer ) ? 'activity_ts' : 'work_ts' ] ),
			);
		}
		return $out;
	}

	/** Projects some words name, only those this person may open: { id, code, customer, address, stage }[]. See ZJOB_Part_Search. */
	public static function search( string $words, int $uid, int $limit = 20 ): array {
		return ZJOB_Part_Search::find( $words, $uid, $limit );
	}

	/** What an opened Project gets: its stage in words. Its row is worked out again first, so the page never says less than it knows. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $jobs, $visible );
		$pid = (string) ( $project['id'] ?? '' );
		if ( ! ZJOB_Privacy_View::on() ) {
			self::refresh( array( $pid ) );
		}
		$row = ( self::rows( array( $pid ) ) ?? array() )[ $pid ] ?? null;
		return $row ? self::say( $row, $uid, $project ) : null;
	}

	/** A first name for a card; a pseudonym in Privacy View. */
	private static function first_name( int $uid ): string {
		return ZJOB_Privacy_View::on() ? ZJOB_Projects_Ajax::person( $uid ) : ( class_exists( 'ZJOB_Accept_Notice' ) ? ZJOB_Accept_Notice::first_name_of( $uid ) : (string) strtok( ZJOB_Projects_Ajax::person( $uid ), ' ' ) );
	}

	/** A day as a card says it: "Fri Nov 27", with its year when that is another one. '' without a day. */
	public static function day_said( string $ymd ): string {
		$w = ZJOB_Visits::day_words( $ymd );
		return '' === $w || substr( $ymd, 0, 4 ) === substr( self::day_of( self::now() ), 0, 4 ) ? $w : $w . ', ' . substr( $ymd, 0, 4 );
	}

	/**
	 * A kept row in words for one person: { key, label, kinds: labels, installed: "Installed Fri Nov 27" or '', about:
	 * the jobs done, who sold it, and its last activity, as one line }.
	 *
	 * @param array|null $project the Project's facts, for who may see its money
	 */
	public static function say( array $row, int $uid, ?array $project ): array {
		$key    = self::stage_for( $row, $uid, $project );
		$n      = (int) $row['jobs_n'];
		$by     = (int) ( $project['confirmed']['seller'] ?? 0 ) > 0 ? (int) $project['confirmed']['seller'] : (int) $row['seller_id']; // confirmed a moment ago counts
		$seller = $by > 0 ? self::first_name( $by ) : '';
		$ts     = (int) $row[ self::sees_billing( $uid ) ? 'activity_ts' : 'work_ts' ];
		/* translators: 1: jobs done, 2: all jobs. */
		$jobs   = $n > 0 ? sprintf( _n( '%1$d of %2$d job done', '%1$d of %2$d jobs done', $n, 'zorderz' ), (int) $row['jobs_done'], $n ) : '';
		/* translators: %s: a first name */
		$sold   = '' === $seller ? '' : sprintf( ! empty( $row['is_repair'] ) ? __( 'Repaired by %s', 'zorderz' ) : __( 'Sold by %s', 'zorderz' ), $seller );
		$day    = self::day_said( self::day_of( $ts ) );
		/* translators: %s: a day, such as "Fri Nov 27" */
		$active = '' !== $day ? sprintf( __( 'Last activity %s', 'zorderz' ), $day ) : '';
		return array(
			'key'       => $key,
			'label'     => self::label( $key ),
			'kinds'     => array_map( array( __CLASS__, 'kind_label' ), self::unpack( (string) $row['kinds'] ) ),
			/* translators: 1: what finished work is called, such as "Installed", 2: a day */
			'installed' => '' !== $row['finished_on'] ? sprintf( __( '%1$s %2$s', 'zorderz' ), ZJOB_Stage_Rules::finished_word(), self::day_said( $row['finished_on'] ) ) : '',
			'about'     => implode( " \xC2\xB7 ", array_filter( array( $jobs, $sold, $active ), 'strlen' ) ),
		);
	}
}
