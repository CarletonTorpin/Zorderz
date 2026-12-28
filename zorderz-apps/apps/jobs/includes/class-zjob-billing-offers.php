<?php
/**
 * ZJOB_Billing_Offers — an estimate somebody wrote straight in the billing system, found by searching the Projects, and made
 * into one with one press.
 *
 * A Project is made for every estimate that Estimates knows. One written in the billing system is not known there, so whoever
 * looks for that customer finds nothing. When somebody searches, this site's own copy of the billing system's estimates is
 * asked too: those that match, are active there, and have no row in Estimates are offered below the results. Nothing is made
 * of the others, and nothing before somebody presses.
 *
 * WHO. Whoever sees every Project's basic info, and administrators: any of them. Everybody else: those that carry one of their
 * own salesperson codes, and, where the business lets a team see its Projects (ZJOB_Part_Teams), a code of their team or of
 * somebody on it. Never the shared device, never an account in Privacy View. No amount is part of an offer.
 *
 * ONE PRESS (bring()) asks the same rule again, reads that one estimate from the billing system (READ_S seconds at most: it is
 * the thing the person asked for), and hands it to Estimates' own importer. Its Project is then made the way every estimate's
 * is. Pressed twice, or by two people, it is one estimate and one Project.
 *
 * WHEN THE BILLING SYSTEM DOES NOT ANSWER the Project is made all the same, from this site's copy: whose it is and the town. It
 * holds the estimate's id there (the reference `billing`) and says that the rest follows. fill_pass(), with the Projects' own
 * sweep, asks again; once the estimate is here, however it came, it goes onto the Project that waits for it (waiting_for()).
 *
 * WHOSE IT IS. The people its location line or its code names, as on any estimate; when that is not the one who brought it in,
 * and they would not see it otherwise, it is theirs as whoever typed an estimate in is its maker. The billing system keeps the
 * CUSTOMER's address: the street is taken for the job's only where its town is the job's town, or no other town is known, and
 * never against a location line that names another street.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Billing_Offers {

	/** Offers for one search. */
	const MAX = 5;
	/** How long the one read of a press may take. */
	const READ_S = 8;
	/** Waiting Projects that one sweep asks the billing system about. */
	const FILL = 5;
	/** Transient: which of them got no answer, and when. */
	const TRIED = 'zjob_billing_fill_tried';

	/** Injected in tests: callable( string $id ) => { doc: array or null, why }, in place of the billing system. */
	public static $read = null;

	public static function init(): void {
		add_action( 'wp_ajax_zjob_billing_offers', array( __CLASS__, 'ajax_offers' ) );
		add_action( 'wp_ajax_zjob_project_from_billing', array( __CLASS__, 'ajax_bring' ) );
		// No _nopriv variants.
		add_action( 'zjob_project_sweep', array( __CLASS__, 'fill_pass' ), 15 );
	}

	/* ── Who ────────────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Whose estimates this person may bring in: null for anybody's, else the salesperson codes they hold, and those of their
	 * teams where a team sees its Projects; none for nobody's.
	 *
	 * @return string[]|null
	 */
	public static function codes_for( int $uid ): ?array {
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return array();
		}
		if ( ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $uid ) ) || ( class_exists( 'Zjob_Project_Visibility' ) && Zjob_Project_Visibility::sees_all_basic( $uid ) ) ) {
			return null;
		}
		return array_values( array_unique( array_merge( self::own_codes( $uid ), self::team_codes( $uid ) ) ) );
	}

	/** @return string[] */
	private static function own_codes( int $uid ): array {
		return class_exists( 'ZJOB_Scope' ) ? array_values( array_unique( array_map( 'strtoupper', ZJOB_Scope::sp_codes_for( $uid ) ) ) ) : array();
	}

	/** The codes of this person's teams and of the people on them, while a team may open its Projects: the same it is opened by afterwards. @return string[] */
	private static function team_codes( int $uid ): array {
		$out = array();
		foreach ( class_exists( 'ZJOB_Part_Teams' ) && ZJOB_Part_Teams::sees_on() ? ZJOB_Part_Teams::of_person( $uid ) : array() as $team ) {
			$out = array_merge( $out, $team['codes'] );
			foreach ( ZJOB_Part_Teams::members( $team ) as $member ) {
				$out = array_merge( $out, self::own_codes( $member ) );
			}
		}
		return array_values( array_unique( array_filter( array_map( 'strtoupper', $out ), 'strlen' ) ) );
	}

	/** Do these codes let somebody have an estimate that carries this one ("AB", or "AB/CD")? PURE. */
	public static function code_fits( ?array $codes, string $rep ): bool {
		return null === $codes || array() !== array_intersect( $codes, array_filter( (array) preg_split( '/[^A-Z]+/', strtoupper( $rep ) ), 'strlen' ) );
	}

	/* ── The search ─────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The billing system's estimates that match these words and are no Project yet, newest first: { id, title, customer, city,
	 * day, status, seller, same_name }.
	 */
	public static function search( string $words, int $uid, int $limit = self::MAX ): array {
		global $wpdb;
		$q     = trim( (string) preg_replace( '/\s+/u', ' ', $words ) );
		$codes = self::codes_for( $uid );
		$t     = ZJOB_Billing_Copy::table( 'zana_ledger_estimates' );
		$e     = class_exists( 'ZEST_DB' ) ? ZJOB_Billing_Copy::table( 'zest_estimates' ) : '';
		if ( ( strlen( $q ) < 3 && ! ctype_digit( $q ) ) || strlen( $q ) > 80 || array() === $codes || ! $t || ! $e || ! self::can_bring() ) {
			return array();
		}
		$like  = ZJOB_Project_Locate::like_typed( $q );
		$digits = ctype_digit( $q ) ? ltrim( $q, '0' ) : '';
		$where = array( 'l.vis_state = 0', '( l.customer_name LIKE %s OR l.city LIKE %s' . ( '' !== $digits ? ' OR l.estimate_number LIKE %s' : '' ) . ' )', "l.estimate_id NOT IN ( SELECT CAST( e.billing_doc_id AS UNSIGNED ) FROM {$e} e WHERE e.billing_doc_id <> '' )",
			'l.estimate_id NOT IN ( SELECT CAST( w.external_id AS UNSIGNED ) FROM ' . Zdz_Flow_DB::refs() . " w WHERE w.`system` = 'billing' AND w.entity = 'estimate' )" ); // that Project waits for it already
		$args  = '' !== $digits ? array( $like, $like, '%' . $digits ) : array( $like, $like );
		if ( null !== $codes ) {
			$any = array();
			foreach ( $codes as $c ) {
				$any[]  = "CONCAT( '/', REPLACE( REPLACE( REPLACE( UPPER( l.rep_code ), ' ', '' ), '&', '/' ), ',', '/' ), '/' ) LIKE %s";
				$args[] = '%/' . $wpdb->esc_like( $c ) . '/%';
			}
			$where[] = '( ' . implode( ' OR ', $any ) . ' )';
		}
		$limit  = max( 1, min( 10, $limit ) );
		$args[] = '' !== $digits ? 60 : $limit;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT l.estimate_id, l.estimate_number, l.customer_name, l.city, l.est_date, l.rep_code, l.accepted, l.invoiced, l.status_label FROM {$t} l WHERE " . implode( ' AND ', $where ) . ' ORDER BY l.est_date DESC, l.estimate_id DESC LIMIT %d', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the apps' own table names and the fixed clauses above; every value is a placeholder.
		$rows   = is_array( $rows ) ? $rows : array();
		if ( '' !== $digits ) { // the whole number, not the end of another
			$rows = array_slice( array_values( array_filter( $rows, static function ( $r ) use ( $q, $digits ) {
				return ltrim( (string) $r['estimate_number'], '0' ) === $digits || false !== strpos( $r['customer_name'] . "\n" . $r['city'], $q );
			} ) ), 0, $limit );
		}
		$there  = null === $codes ? self::named( array_column( $rows, 'customer_name' ) ) : array(); // said only to whoever sees every Project anyway
		return array_map( static function ( $r ) use ( $there ) {
			$number = self::text( $r['estimate_number'], 40 );
			$name   = self::text( $r['customer_name'], 80 );
			return array(
				'id'        => (string) (int) $r['estimate_id'],
				/* translators: %s: an estimate number */
				'title'     => '' !== $number ? sprintf( __( 'Estimate %s', 'zorderz' ), $number ) : '',
				'customer'  => '' !== $name ? $name : __( 'No name', 'zorderz' ),
				'city'      => self::text( $r['city'], 60 ),
				'day'       => self::day( (string) $r['est_date'] ),
				'status'    => self::status_word( $r ),
				'seller'    => self::text( strtoupper( (string) $r['rep_code'] ), 12 ),
				'same_name' => isset( $there[ self::fold( $name ) ] ),
			);
		}, $rows );
	}

	/** Is there an importer to hand one to, and a billing system to read it from? */
	private static function can_bring(): bool {
		return is_callable( array( 'ZEST_Doc_Renderer', 'import_estimate' ) ) && ( null !== self::$read || ( class_exists( 'ZEST_Billing_Doc' ) && ZEST_Billing_Doc::available() ) );
	}

	/** Which of these customers have an estimate here already: [ folded name => true ]. */
	private static function named( array $names ): array {
		global $wpdb;
		$names = array_values( array_unique( array_filter( array_map( 'strval', $names ), 'strlen' ) ) );
		if ( ! $names ) {
			return array();
		}
		$real = is_callable( array( 'ZEST_Privacy_View', 'real_sql' ) ) ? ZEST_Privacy_View::real_sql() : '';
		$got  = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT customer_name FROM ' . ZEST_DB::estimates_table() . ' WHERE customer_name IN (' . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')' . $real, $names ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the Estimates app's own table name, one %s per name, and one of its two fixed texts.
		return array_fill_keys( array_map( array( __CLASS__, 'fold' ), $got ), true );
	}

	private static function fold( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $s ) ) : strtolower( trim( $s ) );
	}

	/** Where the copy says the estimate stands, in a word. PURE apart from the translations. */
	public static function status_word( array $r ): string {
		if ( ! empty( $r['invoiced'] ) ) {
			return __( 'Invoiced', 'zorderz' );
		}
		if ( ! empty( $r['accepted'] ) ) {
			return __( 'Accepted', 'zorderz' );
		}
		$words = array( 'draft' => __( 'Draft', 'zorderz' ), 'sent' => __( 'Sent', 'zorderz' ), 'viewed' => __( 'Opened by the customer', 'zorderz' ), 'replied' => __( 'The customer replied', 'zorderz' ) );
		return $words[ strtolower( trim( (string) ( $r['status_label'] ?? '' ) ) ) ] ?? __( 'Quote', 'zorderz' );
	}

	/* ── One press ──────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The Project of one estimate of the billing system for this person, made when there is none: { project_id, code, made },
	 * or { error: words, status }.
	 */
	public static function bring( string $id, int $uid ): array {
		$no    = static function ( string $words, int $status ): array {
			return array( 'error' => $words, 'status' => $status );
		};
		$gone  = $no( __( 'That estimate is not in this site\'s copy of the billing system. It may have been deleted.', 'zorderz' ), 404 );
		$codes = self::codes_for( $uid );
		$row   = self::row( $id );
		if ( ! $row || ZJOB_Billing_Copy::ACTIVE !== (int) $row['vis_state'] ) {
			return $gone;
		}
		if ( ! self::code_fits( $codes, (string) $row['rep_code'] ) ) {
			return $no( __( 'That estimate is not one you can open as a project.', 'zorderz' ), 403 );
		}
		$eid  = self::here( $id );
		$pid  = $eid > 0 ? '' : Zjob_Project::find_by_origin( 'billing', $id ); // one that waits: opened as it is
		$made = false;
		if ( $eid <= 0 && '' === $pid ) {
			$got = self::ask( $id );
			$doc = $got['doc'];
			if ( ( null === $doc && '' === $got['why'] ) || ZJOB_Billing_Copy::DELETED === (int) ( $doc['vis_state'] ?? 0 ) ) {
				return $no( __( 'The billing system does not have that estimate any more.', 'zorderz' ), 404 );
			}
			if ( null === $doc ) {
				list( $eid, $pid, $made ) = self::from_copy_once( $row, $uid, $codes );
			} else {
				list( $eid, $made ) = self::import_once( $row, $doc, $uid, $codes );
			}
		}
		$pid     = $eid > 0 ? Zjob_Project::ensure_for_estimate( $eid ) : $pid;
		$project = '' !== $pid ? Zjob_Project::get( $pid ) : null;
		if ( ! $project ) {
			return $no( __( 'That could not be made into a project just now. Try again in a minute.', 'zorderz' ), 500 );
		}
		if ( ! Zjob_Project_Visibility::may_view_project( $uid, $project ) ) {
			return $no( __( 'That estimate is not one you can open as a project.', 'zorderz' ), 403 );
		}
		return array( 'project_id' => $pid, 'code' => (string) ( $project['human_code'] ?? '' ), 'made' => $made );
	}

	/** The billing system's own document: { doc: array or null, why: '' when it answered }. */
	private static function ask( string $id ): array {
		$got = null !== self::$read ? call_user_func( self::$read, $id ) : ( class_exists( 'ZEST_Billing_Doc' ) ? ZEST_Billing_Doc::fetch( 'estimate', $id, '', self::READ_S ) : null );
		return array( 'doc' => is_array( $got['doc'] ?? null ) ? $got['doc'] : null, 'why' => is_array( $got ) ? (string) ( $got['why'] ?? '' ) : 'off' );
	}

	/** One at a time for one estimate of the billing system, whether it is imported or a Project is made from the copy. */
	private static function alone( string $id, callable $make ): array {
		return is_callable( array( 'ZEST_Desk_Catchup', 'locked' ) ) ? ZEST_Desk_Catchup::locked( 'zjob_bring_' . $id, $make, 30, 8.0 ) : $make();
	}

	/** Import it once, however many press: [ its row's id here (0: it could not be), whether this made it ]. */
	private static function import_once( array $row, array $doc, int $uid, ?array $codes ): array {
		$id = (string) (int) $row['estimate_id'];
		return self::alone( $id, static function () use ( $id, $row, $doc, $uid, $codes ): array {
			$there = self::here( $id ); // somebody was quicker
			return $there > 0 ? array( $there, false ) : array( self::import( $row, $doc, $uid, $codes ), true );
		} );
	}

	/**
	 * from_copy(), once: [ the estimate's row here (0: none), the Project, whether this made it ]. Seconds went by while the billing
	 * system was asked: the estimate may have come in meanwhile, by somebody who got an answer, and then has its own Project.
	 */
	private static function from_copy_once( array $row, int $uid, ?array $codes ): array {
		$id = (string) (int) $row['estimate_id'];
		return self::alone( $id, static function () use ( $id, $row, $uid, $codes ): array {
			$there = self::here( $id );
			$pid   = $there > 0 ? '' : Zjob_Project::find_by_origin( 'billing', $id );
			if ( $there > 0 || '' !== $pid ) {
				return array( $there, $pid, false );
			}
			$pid = self::from_copy( $row, $uid, $codes );
			return array( 0, $pid, '' !== $pid );
		} );
	}

	/* ── While the billing system does not answer ───────────────────────────────────────────────────────── */

	/**
	 * A Project from this site's copy alone: whose it is and the town, with the estimate's id in the billing system. It belongs to
	 * whoever holds the estimate's code; to the one who asked for it when nobody here does.
	 */
	private static function from_copy( array $row, int $uid, ?array $codes ): string {
		$who = array();
		foreach ( class_exists( 'ZJOB_Project_People' ) ? array_filter( (array) preg_split( '/[^A-Z]+/', strtoupper( (string) $row['rep_code'] ) ), 'strlen' ) : array() as $code ) {
			$who = array_merge( $who, ZJOB_Project_People::code_holders( $code ) );
		}
		$who = array_map( 'intval', $who );
		return Zjob_Project::ensure( array(
			'origin_system' => 'billing',
			'origin_id'     => (string) (int) $row['estimate_id'],
			'created_by'    => in_array( $uid, $who, true ) ? $uid : (int) ( $who[0] ?? ( null === $codes ? 0 : $uid ) ),
			'customer'      => array( 'name' => self::text( $row['customer_name'], 200 ), 'business' => '', 'address' => self::text( $row['city'], 100 ) ),
		) );
	}

	/** The Project that waits for this estimate of Estimates, or ''. */
	public static function waiting_for( int $estimate_id ): string {
		global $wpdb;
		if ( ! class_exists( 'ZEST_DB' ) ) {
			return '';
		}
		$there = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT billing_doc_id FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $estimate_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; the id is a placeholder.
		return preg_match( '/\A[1-9]\d{0,17}\z/', $there ) ? Zjob_Project::find_by_origin( 'billing', $there ) : '';
	}

	/** Does this Project still wait for its estimate? Then why it says so little, in words; else ''. */
	public static function waits( string $project_id ): string {
		if ( '' === ZJOB_Project_Refs::get( $project_id, 'billing' ) || '' !== ZJOB_Project_Refs::get( $project_id, 'estimate' ) ) {
			return '';
		}
		return __( 'The billing system did not answer when this was made. What was sold and the street follow by themselves.', 'zorderz' );
	}

	/**
	 * With the Projects' sweep, every quarter of an hour: the estimates that Projects wait for are asked for again, FILL of them at
	 * most. The first that gets no answer ends the pass, and goes behind the others for the next one: a single document that the
	 * billing system never answers for holds up nobody. One that is not there any more is not asked for again, nor one whose
	 * estimate turns out to have a Project of its own.
	 */
	public static function fill_pass(): void {
		global $wpdb;
		if ( ! class_exists( 'Zdz_Flow_DB' ) || ! self::can_bring() || ( class_exists( 'ZEST_Away' ) && method_exists( 'ZEST_Away', 'is_silent' ) && ZEST_Away::is_silent() ) ) {
			return;
		}
		$r    = Zdz_Flow_DB::refs();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT b.work_item_id, b.external_id FROM {$r} b WHERE b.`system` = 'billing' AND b.entity = 'estimate' AND b.sync_state <> 'suggested' AND NOT EXISTS ( SELECT 1 FROM {$r} e WHERE e.work_item_id = b.work_item_id AND e.`system` = 'estimate' ) ORDER BY b.external_id DESC LIMIT %d", 40 * self::FILL ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table.
		$rows = is_array( $rows ) ? $rows : array();
		$last = get_transient( self::TRIED );   // estimate id => when it was asked for in vain
		$last = array_intersect_key( is_array( $last ) ? $last : array(), array_flip( array_column( $rows, 'external_id' ) ) );
		usort( $rows, static function ( $a, $b ) use ( $last ) {
			return ( $last[ $a['external_id'] ] ?? 0 ) <=> ( $last[ $b['external_id'] ] ?? 0 );
		} );
		$later = static function ( string $id ) use ( &$last ): void {
			$last[ $id ] = max( array_merge( array( time() ), array_values( $last ) ) ) + 1;
			set_transient( self::TRIED, $last, DAY_IN_SECONDS );
		};
		foreach ( array_slice( $rows, 0, self::FILL ) as $w ) {
			$id  = (string) $w['external_id'];
			$row = self::row( $id ) ?? array( 'estimate_id' => $id ); // the copy may be loading anew: the document says the rest
			$got = self::ask( $id );
			if ( '' !== $got['why'] ) {
				$later( $id );
				return; // still silent: the next sweep asks
			}
			$at = '-';
			if ( null !== $got['doc'] && ZJOB_Billing_Copy::DELETED !== (int) ( $got['doc']['vis_state'] ?? 0 ) ) {
				$by          = Zjob_Project::created_by( (string) $w['work_item_id'] );
				// It is its seller's. Whoever pressed is taken for its maker only when they hold its code: not for a team they were on then.
				$own         = $by > 0 && self::code_fits( self::own_codes( $by ), (string) ( $row['rep_code'] ?? '' ) );
				list( $eid ) = self::import_once( $row, $got['doc'], $by, $own ? self::codes_for( $by ) : null );
				$at          = $eid > 0 ? Zjob_Project::ensure_for_estimate( $eid ) : '';
			}
			if ( '' === $at ) {
				$later( $id );
			} elseif ( $at !== (string) $w['work_item_id'] ) {
				ZJOB_Project_Refs::put( (string) $w['work_item_id'], 'billing', $id, array( 'confidence' => 'suggested' ) );
			}
		}
	}

	/** The copy's row of one estimate, or null. */
	private static function row( string $id ): ?array {
		global $wpdb;
		$t = ZJOB_Billing_Copy::table( 'zana_ledger_estimates' );
		if ( ! $t || ! preg_match( '/\A[1-9]\d{0,17}\z/', $id ) ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE estimate_id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the Assistant's own table name; the id is a placeholder.
		return is_array( $r ) ? $r : null;
	}

	/** The estimate's row in Estimates, or 0. */
	private static function here( string $id ): int {
		global $wpdb;
		return class_exists( 'ZEST_DB' ) ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . ZEST_DB::estimates_table() . ' WHERE billing_doc_id = %s ORDER BY id DESC LIMIT 1', $id ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; the id is a placeholder.
	}

	/** Hand it to Estimates' own importer. Its row's id there, or 0. */
	private static function import( array $row, array $doc, int $uid, ?array $codes ): int {
		$as  = self::as_estimate( $row, $doc );
		$say = class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::for_row( array( 'salesperson' => $as['salesperson'], 'items_json' => (string) wp_json_encode( $as['items'] ), 'notes' => $as['notes'] ) ) : array( 'salesperson_uids' => array() );
		$who = array_map( 'intval', (array) $say['salesperson_uids'] );
		// Its own code, or their team's: then they see it anyway, and it is its seller's.
		$see = null === $codes || in_array( $uid, $who, true ) || ( ! self::code_fits( self::own_codes( $uid ), $as['salesperson'] ) && self::code_fits( $codes, $as['salesperson'] ) );
		$by  = $see ? (int) ( $who[0] ?? 0 ) : $uid;
		$eid = (int) ZEST_Doc_Renderer::import_estimate( $as, array(
			'status'          => 'created',
			'created_by'      => $by,
			'billing_doc_id'  => (string) (int) $row['estimate_id'],
			'billing_doc_num' => $as['number'],
			'billing_cust_id' => (string) preg_replace( '/\D/', '', (string) ( $doc['customerid'] ?? '' ) ),
			'billing_status'  => max( 1, class_exists( 'ZEST_FreshBooks' ) ? (int) ZEST_FreshBooks::status_int( $doc ) : 1 ),
		) );
		if ( $eid > 0 && class_exists( 'ZEST_FreshBooks' ) && class_exists( 'ZEST_Accept_Watch' ) && ZEST_FreshBooks::reads_accepted( $doc ) ) {
			// It was accepted before it came here: recorded, and nobody is told as if it were news.
			$mine = ZEST_Access::row( $eid );
			if ( $mine ) {
				ZEST_Accept_Watch::stamp( $mine, 'sync', 0, true, $doc );
			}
		}
		return $eid;
	}

	/**
	 * The billing system's document as Estimates' importer takes one: { number, date, customer, salesperson, reference, items,
	 * notes, terms, discount_type, discount_value, tax }. PURE apart from the document conventions.
	 */
	public static function as_estimate( array $row, array $doc ): array {
		$s = static function ( string $k ) use ( $doc ): string {
			return is_scalar( $doc[ $k ] ?? null ) ? trim( (string) $doc[ $k ] ) : '';
		};
		$num = static function ( $v ): float {
			$v = is_array( $v ) ? ( $v['amount'] ?? 0 ) : $v;
			return is_numeric( $v ) ? (float) $v : 0.0;
		};
		$person = trim( $s( 'fname' ) . ' ' . $s( 'lname' ) );
		$org    = '' !== $s( 'current_organization' ) ? $s( 'current_organization' ) : $s( 'organization' );
		$name   = '' !== $person ? $person : ( '' !== $org ? $org : trim( (string) ( $row['customer_name'] ?? '' ) ) );
		$items  = array();
		$sum    = 0.0;
		$codes  = array();
		$town   = '';
		$where  = ''; // a location line that holds a whole address, not a town
		foreach ( (array) ( $doc['lines'] ?? array() ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$n    = is_scalar( $l['name'] ?? null ) ? (string) $l['name'] : '';
			$d    = is_scalar( $l['description'] ?? null ) ? (string) $l['description'] : '';
			$qty  = $num( $l['qty'] ?? 1 );
			$rate = $num( $l['unit_cost'] ?? 0 );
			$sum += round( $qty * $rate, 2 );
			$items[] = array( 'description' => $n, 'sub_description' => $d, 'quantity' => $qty, 'unit_price' => $rate );
			if ( ! $codes && '' === $town . $where && preg_match( '/^\s*(?:property\s+)?location\b/i', $n ) && class_exists( 'ZDZ_Doc_Conventions' ) ) {
				$place = ZDZ_Doc_Conventions::parse_location_line( '' !== trim( $d ) ? $d : (string) preg_replace( '/^\s*(?:property\s+)?location\s*[-:|]?\s*/i', '', $n ) );
				$codes = (array) $place['party_codes'];
				$town  = trim( (string) $place['locality'] );
				if ( preg_match( '/\d/', $town ) ) {
					$where = $town;
					$town  = '';
				}
			}
		}
		$rep  = strtoupper( trim( (string) ( $row['rep_code'] ?? '' ) ) );
		$sp   = $codes ? implode( ' & ', $codes ) : ( preg_match( '/\A[A-Z]{2,4}(?:\/[A-Z]{2,4})*\z/', $rep ) ? str_replace( '/', ' & ', $rep ) : '' );
		$site = '' !== $town ? $town : trim( (string) ( $row['city'] ?? '' ) );
		$same = ( '' === $site || 0 === strcasecmp( self::fold( $site ), self::fold( $s( 'city' ) ) ) )
			&& ( '' === $where || ( '' !== $s( 'street' ) && false !== stripos( $where, $s( 'street' ) ) ) );
		$off  = min( 100.0, max( 0.0, $num( $doc['discount_value'] ?? 0 ) ) );
		$tax  = round( $num( $doc['amount'] ?? 0 ) - ( $sum - round( $sum * $off / 100, 2 ) ), 2 );
		return array(
			'number'         => self::clip( '' !== $s( 'estimate_number' ) ? $s( 'estimate_number' ) : ( $row['estimate_number'] ?? '' ), 50 ),
			'date'           => ZJOB_Billing_Copy::day( '' !== $s( 'create_date' ) ? $s( 'create_date' ) : ( $row['est_date'] ?? '' ) ),
			'customer'       => array(
				'name'   => self::clip( $name, 200 ),
				'org'    => 0 === strcasecmp( $org, $name ) ? '' : self::clip( $org, 200 ),
				'email'  => self::clip( $s( 'email' ), 200 ),
				'phone'  => self::clip( $s( 'phone' ), 50 ),
				'street' => $same ? self::clip( trim( $s( 'street' ) . ' ' . $s( 'street2' ) ), 200 ) : '',
				'city'   => self::clip( '' !== $site ? $site : $s( 'city' ), 100 ),
				'state'  => $same ? self::clip( $s( 'province' ), 50 ) : '',
				'zip'    => $same ? self::clip( $s( 'code' ), 20 ) : '',
			),
			'salesperson'    => self::clip( $sp, 50 ),
			'reference'      => self::clip( $s( 'po_number' ), 100 ),
			'items'          => $items,
			'notes'          => $s( 'notes' ),
			'terms'          => $s( 'terms' ),
			'discount_type'  => $off > 0 ? 'percent' : 'none',
			'discount_value' => $off,
			'tax'            => isset( $doc['amount'] ) && $tax > 0.004 ? $tax : 0,
		);
	}

	/* ── The two requests ───────────────────────────────────────────────────────────────────────────────── */

	/** Signed in, nonce, a person of their own (not the shared device, not Privacy View), with the Projects app. */
	private static function gate(): int {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) )
			|| ( class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) && ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Not available on this account.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	/** POST q. */
	public static function ajax_offers(): void {
		$uid = self::gate();
		wp_send_json_success( array( 'rows' => self::search( isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '', $uid ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
	}

	/** POST estimate: the billing system's id. */
	public static function ajax_bring(): void {
		$uid = self::gate();
		$res = self::bring( isset( $_POST['estimate'] ) ? sanitize_text_field( wp_unslash( $_POST['estimate'] ) ) : '', $uid ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		if ( isset( $res['error'] ) ) {
			wp_send_json_error( array( 'message' => $res['error'] ), (int) $res['status'] );
		}
		wp_send_json_success( $res );
	}

	/** One line of plain text, at most $max characters. */
	private static function clip( $v, int $max ): string {
		$v = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', is_scalar( $v ) ? (string) $v : '' ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	/** The same for the screen: with every access code cut. (What is imported keeps them for Estimates, which seals them.) */
	private static function text( $v, int $max ): string {
		$v = is_scalar( $v ) ? (string) $v : '';
		return self::clip( class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'cut' ) ? ZDZ_Sealed::cut( $v ) : $v, $max );
	}

	private static function day( string $ymd ): string {
		$ymd = ZJOB_Billing_Copy::day( $ymd );
		if ( '' === $ymd ) {
			return '';
		}
		$f = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::date_format() : 'Y-m-d';
		return gmdate( $f, (int) strtotime( $ymd . ' 12:00:00 UTC' ) );
	}
}
