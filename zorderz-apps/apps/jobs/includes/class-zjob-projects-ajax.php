<?php
/**
 * ZJOB_Projects_Ajax — the Projects hub's two reads: the list and one opened Project.
 *
 *   zdz_jobs_projects_list    the Projects a person may see (the Projects scope, in SQL), in sections, each with how many it
 *                             has and its first cards (ZJOB_Part_Search). In the request:
 *                               view     mine | all, and "-due" after either: only those whose quote somebody has to follow up
 *                                        now (it narrows the list, whoever asks)
 *                               kind     only this kind of work
 *                               stage    the next cards of one section, from `offset` on ("show more")
 *                               q        words: the Projects they name, of all this person may open, whatever the view is
 *   zdz_jobs_project_detail   one Project: where it stands, its next step (ZJOB_Project_Next), the install date, its
 *                             jobs, its people, what its
 *                             estimates say in words (their notes, and what the salesperson wrote or said: whole,
 *                             with every amount taken out), its material orders (ZJOB_Project_Orders) and the go
 *                             sign for ordering (ZJOB_Order_Gate).
 *
 * A CARD says where the Project stands (ZJOB_Part_Stage), its kinds of work, who sold it, the jobs that are done, the day it
 * was finished, its last activity, its install chip (Zjob_Install_Date, gated per row), its orders in brief and where its
 * quote stands with the customer (ZJOB_Project_Follow). A page of cards is filled in together: how many statements that
 * takes does not depend on how many cards there are.
 *
 * Both: signed in, nonce, never the shared device, the Projects app on the person's account; the detail also passes
 * the Projects visibility rule, and a missing Project and a forbidden one get the same answer. A Privacy View account
 * gets both reads masked on the server (ZJOB_Privacy_View) and nothing that writes; it has no search. No phone number, no
 * amount.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/parts/class-zjob-part-search.php';

class ZJOB_Projects_Ajax {

	/** Cards of the plain list, shown while nothing is sorted into sections yet. */
	const LIST_LIMIT = 60;

	/** How the page names the section of Projects that are not sorted yet. */
	const NOT_SORTED = 'new';

	public static function init(): void {
		add_action( 'wp_ajax_zdz_jobs_projects_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_zdz_jobs_project_detail', array( __CLASS__, 'ajax_detail' ) );
		// No _nopriv variants.
	}

	/** The gate every request about Projects goes through first. Returns the signed-in person's id, or ends the request. */
	public static function gate(): int {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => 'kiosk_forbidden' ), 403 );
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' )
			&& ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		return $uid;
	}

	/** A person's display name (a pseudonym in Privacy View). */
	public static function person( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		if ( ZJOB_Privacy_View::on() && class_exists( 'ZDZ_Privacy_View' ) ) {
			return (string) ZDZ_Privacy_View::staff( $uid );
		}
		$u = get_userdata( $uid );
		return $u ? (string) $u->display_name : '';
	}

	private static function plain( $s ): string {
		return html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	/** The install chip for a Project: the paper line and its status, never a raw date to render. */
	public static function install_chip( string $pid, int $uid ): array {
		return self::chip( class_exists( 'Zjob_Install_Date' ) ? Zjob_Install_Date::for_project( $pid, $uid ) : null );
	}

	/** The chip of what Zjob_Install_Date answered. */
	private static function chip( ?array $env ): array {
		if ( null === $env ) {
			return array( 'line' => '', 'status' => 'unknown' );
		}
		$line = Zjob_Install_Date::paper_line( $env );
		$time = Zjob_Install_Date::is_scheduled( $env ) ? substr( (string) ( $env['time'] ?? '' ), 0, 5 ) : '';
		if ( class_exists( 'ZJOB_Visits' ) && ZJOB_Visits::is_day( $line ) ) { // a bare date: said in words, unless the business words it itself
			$line = ZJOB_Visits::day_time_words( $line, $time );
			$time = '';
		}
		return array(
			'line'   => $line,
			'status' => (string) ( $env['status'] ?? 'unknown' ),
			'time'   => $time,
			'spread' => ! empty( $env['spread'] ),
		);
	}

	public static function ajax_list(): void {
		$uid  = self::gate();
		$in   = static function ( string $k ): string {
			return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		};
		$view = '' !== $in( 'view' ) ? sanitize_key( $in( 'view' ) ) : 'mine';
		$due  = '-due' === substr( $view, -4 ); // "mine-due", "all-due": only what is to be followed up now
		wp_send_json_success( self::list_reply( $uid, $due ? substr( $view, 0, -4 ) : $view, $due, array( 'stage' => sanitize_key( $in( 'stage' ) ), 'kind' => sanitize_key( $in( 'kind' ) ), 'offset' => (int) $in( 'offset' ), 'q' => $in( 'q' ) ) ) );
	}

	/** Do the estimates of one home stand on one card? */
	private static function by_home(): bool {
		return class_exists( 'ZJOB_Project_Homes' ) && ZJOB_Project_Homes::on();
	}

	/**
	 * The list for a person: { rows: the cards, section after section, each with its `section`; sections: [ { section, label, note,
	 * n: its cards } ]; kinds: [ { key, label, n } ] for the filter; view, label, follow }.
	 *
	 * With `stage`, only the next cards of that section from `offset` on (rows, stage, offset, and the sections' numbers).
	 * With `q`, the Projects those words name, of all this person may open, whatever $view is: { rows, q, found: how many }.
	 *
	 * @param string $view 'mine' | 'all'. "All I can see" includes every Project's basic info for a person with the reading
	 *                     grant; the Projects a person is confirmed on are theirs to read in either view.
	 * @param bool   $due  only what is to be followed up now, where Estimates says
	 * @param array  $more { stage?, kind?, offset?, q? }
	 */
	public static function list_reply( int $uid, string $view, bool $due = false, array $more = array() ): array {
		$pv     = ZJOB_Privacy_View::on();
		$asked  = $view;
		$team   = class_exists( 'ZJOB_Part_Teams' ) ? ZJOB_Part_Teams::only( $uid, $view ) : null; // a team's view: all this person can see, kept to the team's Projects
		$view   = 'all' === $view || null !== $team ? 'all' : 'mine';
		$q      = trim( (string) ( $more['q'] ?? '' ) );
		$offset = max( 0, (int) ( $more['offset'] ?? 0 ) );
		$sorted = class_exists( 'Zjob_Project' ) && ZJOB_Part_Search::ready();
		if ( $sorted && ! $pv ) { // an account in Privacy View writes nothing by looking
			ZJOB_Part_Stage::place_some();
		}
		if ( '' !== $q && ! $pv ) {
			$hit = $sorted ? ZJOB_Part_Search::match( $q, $uid, $offset ) : array( 'ids' => array(), 'n' => 0 );
			return array( 'rows' => self::rows( $hit['ids'], $uid, 'all', array() ), 'q' => $q, 'found' => $hit['n'], 'offset' => $offset );
		}

		$due_ids = class_exists( 'ZJOB_Project_Follow' ) ? ZJOB_Project_Follow::due_project_ids( $uid ) : null;
		$due     = $due && null !== $due_ids; // Estimates did not answer: no filter, the list as it is
		$due_ids = null !== $due_ids && null !== $team ? array_values( array_intersect( $due_ids, $team ) ) : $due_ids;
		$only    = $due ? $due_ids : $team;
		$kind    = (string) ( $more['kind'] ?? '' );
		$stage   = (string) ( $more['stage'] ?? '' );
		$scope   = class_exists( 'ZJOB_Scope' ) ? ZJOB_Scope::for_user( $uid ) : array( 'tier' => 'none' );
		$reply   = array( 'rows' => array(), 'view' => $view, 'label' => 'all' === $view ? self::all_label( $uid, $scope ) : __( 'Mine', 'zorderz' ) );
		$name    = null !== $team ? ZJOB_Part_Teams::label( $uid, $asked ) : '';
		$reply   = '' !== $name ? array( 'view' => $asked, 'label' => $name ) + $reply : $reply;
		if ( ! $sorted ) {
			$ids           = class_exists( 'Zjob_Project' ) ? array_column( Zjob_Project::list_for( $uid, array( 'limit' => self::LIST_LIMIT ) + ZJOB_Part_Search::args( $uid, $view, $only ) ), 'id' ) : array();
			$reply['rows'] = self::rows( $ids, $uid, $view, array() );
		} else {
			$counts = ZJOB_Part_Search::counts( $uid, $view, $only, $kind );
			$page   = array();
			if ( '' !== $stage ) {
				$stage = self::NOT_SORTED === $stage ? '' : $stage;
				$page  = ZJOB_Part_Search::page( $uid, $view, $stage, $offset, ZJOB_Part_Search::PAGE, $only, $kind );
				$reply = array( 'stage' => '' === $stage ? self::NOT_SORTED : $stage, 'offset' => $offset ) + $reply;
			} else {
				foreach ( $counts as $section => $n ) {
					// Older and the tests stay closed until they are asked for; what somebody has to follow up is shown wherever it is.
					if ( $n > 0 && ( ! in_array( (string) $section, array( ZJOB_Part_Stage::OLDER, ZJOB_Part_Stage::TESTS ), true ) || $due ) ) {
						$page += ZJOB_Part_Search::page( $uid, $view, (string) $section, 0, ZJOB_Part_Search::PAGE, $only, $kind );
					}
				}
				$reply['kinds'] = array();
				foreach ( ZJOB_Part_Search::kinds( $uid, $view, $only ) as $k => $n ) {
					$reply['kinds'][] = array( 'key' => (string) $k, 'label' => ZJOB_Part_Stage::kind_label( (string) $k ), 'n' => $n );
				}
			}
			$reply['kind']     = $kind;
			$reply['sections'] = array();
			foreach ( $counts as $section => $n ) {
				$reply['sections'][] = array( 'section' => '' === (string) $section ? self::NOT_SORTED : (string) $section, 'n' => $n ) + ZJOB_Part_Stage::section_words( (string) $section );
			}
			$reply['rows'] = self::rows( array_map( 'strval', array_keys( $page ) ), $uid, $view, self::by_home() ? ZJOB_Part_Search::others( $uid, $view, $page, $only ) : array() );
		}
		if ( '' === $stage ) { // The Follow up filter: null when there is none to offer; else whether this list is narrowed, and how many cards it has.
			$n               = ! $due_ids ? 0 : ( $sorted ? array_sum( ZJOB_Part_Search::counts( $uid, $view, $due_ids ) ) : count( Zjob_Project::list_for( $uid, ZJOB_Part_Search::args( $uid, $view, $due_ids ) ) ) );
			$reply['follow'] = null === $due_ids ? null : array( 'on' => $due, 'n' => $n );
		}
		return $pv ? ZJOB_Privacy_View::rows( $reply ) : $reply;
	}

	/** How many orders each Project has, and how many of them were placed: [ project id => { count, placed } ]. */
	private static function orders_of( array $ids ): array {
		global $wpdb;
		$out = array();
		if ( $ids && class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::ready() ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the app's own table; a placeholder for every value.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT project_id, COUNT(*) AS n, SUM( CASE WHEN status = %s THEN 1 ELSE 0 END ) AS placed FROM ' . ZJOB_Project_Orders::table() . ' WHERE status <> %s AND project_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') GROUP BY project_id', array_merge( array( ZJOB_Project_Orders::ST_ORDERED, ZJOB_Project_Orders::ST_DISCARDED ), $ids ) ), ARRAY_A ) as $r ) {
				$out[ (string) $r['project_id'] ] = array( 'count' => (int) $r['n'], 'placed' => (int) $r['placed'] );
			}
		}
		return $out;
	}

	/**
	 * The cards of some Projects, in this order, filled in together: whatever a card says is read once for all of them.
	 *
	 * @param string[]               $ids    Projects this person has already been found to be able to open
	 * @param array<string,string[]> $others a card's id => the other Projects on it
	 */
	private static function rows( array $ids, int $uid, string $view, array $others ): array {
		$all   = array_values( array_unique( array_merge( $ids, ...array_values( $others ) ) ) );
		$facts = $all ? (array) Zjob_Project::brief( $all, class_exists( 'Zjob_Install_Date' ) ? Zjob_Install_Date::ROW_COLS : array() ) : array();
		if ( ! array_filter( $facts ) ) {
			return array();
		}
		$ids    = array_values( array_filter( $ids, static function ( $id ) use ( $facts ) {
			return ! empty( $facts[ $id ] );
		} ) );
		$stage  = (array) ZJOB_Part_Stage::rows( $ids, ! ZJOB_Privacy_View::on() );
		$dates  = class_exists( 'Zjob_Install_Date' ) ? Zjob_Install_Date::for_projects( array_intersect_key( $facts, array_flip( $ids ) ), $uid ) : array();
		$orders = self::orders_of( $ids );
		$lines  = class_exists( 'ZJOB_Project_Follow' ) ? ZJOB_Project_Follow::lines( $all, $uid ) : array();
		$said   = class_exists( 'ZJOB_Project_Parts' ) ? ZJOB_Project_Parts::cards( $ids, $uid ) : array();
		$mine   = 'all' === $view ? array_flip( array_column( Zjob_Project::list_for( $uid, array( 'limit' => 500 ) + ZJOB_Part_Search::args( $uid, 'mine', $all ) ), 'id' ) ) : array_flip( $all );
		$rows   = array();
		foreach ( $ids as $pid ) {
			$p    = $facts[ $pid ];
			$st   = $stage[ $pid ] ?? null;
			$cust = $st ? array( 'name' => $st['customer'], 'business' => $st['business'], 'address' => $st['address'] ) : Zjob_Project::customer_facts( $pid );
			$with = array();
			foreach ( $others[ $pid ] ?? array() as $o ) {
				if ( ! empty( $facts[ $o ] ) ) {
					$with[] = array( 'id' => $o, 'code' => $facts[ $o ]['human_code'], 'status' => $facts[ $o ]['state'], 'created' => substr( $facts[ $o ]['created_at'], 0, 10 ) );
				}
			}
			$card = array_merge( array( $pid ), array_column( $with, 'id' ) );
			$row  = array(
				'id'       => $pid,
				'home'     => $st && self::by_home() ? (string) $st['home_key'] : '',
				'code'     => $p['human_code'],
				'status'   => $p['state'],
				'customer' => self::plain( $cust['name'] ),
				'business' => self::plain( $cust['business'] ),
				'address'  => self::plain( $cust['address'] ),
				'mine'     => (bool) array_intersect_key( $mine, array_flip( $card ) ),
				'install'  => self::chip( $dates[ $pid ] ?? null ),
				'orders'   => $orders[ $pid ] ?? array( 'count' => 0, 'placed' => 0 ),
				'created'  => substr( $p['created_at'], 0, 10 ),
				'section'  => $st ? ZJOB_Part_Search::section_of( $st, $uid, self::NOT_SORTED ) : self::NOT_SORTED,
			);
			if ( $st ) {
				$say           = ZJOB_Part_Stage::say( $st, $uid, $p );
				$row['stage']  = array( 'key' => $say['key'], 'label' => $say['label'] );
				$row          += array( 'kinds' => $say['kinds'], 'installed' => $say['installed'], 'about' => $say['about'] );
			}
			if ( '' !== $row['home'] ) {
				$row['parts'] = $with;
			}
			if ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::shown_as_test( $pid, $uid ) ) {
				$row['test'] = true;
			}
			if ( isset( $said[ $pid ] ) ) {
				$row['parts_said'] = $said[ $pid ];
			}
			// A card that stands for several Projects says the one somebody has to act on first.
			$row['follow'] = $lines ? ZJOB_Project_Follow::first_of( array_intersect_key( $lines, array_flip( $card ) ) ) : null;
			$rows[]        = $row;
		}
		return $rows;
	}

	/** The "All I can see" heading: every Project for the reading grant, else the person's scope. */
	private static function all_label( int $uid, array $scope ): string {
		if ( empty( $scope['sees_all'] ) && class_exists( 'Zjob_Project_Visibility' ) && Zjob_Project_Visibility::sees_all_basic( $uid ) ) {
			return __( 'All projects', 'zorderz' );
		}
		return class_exists( 'ZJOB_Scope' ) ? ZJOB_Scope::project_label( $scope ) : '';
	}

	public static function ajax_detail(): void {
		$uid = self::gate();
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$out = self::detail_reply( $uid, $pid );
		if ( null === $out ) {
			// One answer for a missing Project and a forbidden one.
			wp_send_json_error( array( 'message' => __( 'That project is not available.', 'zorderz' ) ), 404 );
		}
		wp_send_json_success( $out );
	}

	/**
	 * What the Project's estimates say in words: their notes, and what the salesperson wrote or said to make them
	 * (Zjob_Project_Resolver::src_said: whole, no amounts, no access codes). null when there is nothing to show.
	 */
	private static function said( array $project ): ?array {
		if ( ! class_exists( 'Zjob_Project_Resolver' ) || ! method_exists( 'Zjob_Project_Resolver', 'src_said' ) ) {
			return null;
		}
		try {
			$r = Zjob_Project_Resolver::src_said( 0, $project, false );
		} catch ( \Throwable $e ) {
			return null;
		}
		return ( Zjob_Project_Resolver::STATE_OK === ( $r['state'] ?? '' ) && is_array( $r['data'] ?? null ) ) ? $r['data'] : null;
	}

	/** The opened Project for a person, or null when it is missing or not theirs to see. */
	public static function detail_reply( int $uid, string $pid ): ?array {
		$p = ( '' !== $pid && class_exists( 'Zjob_Project' ) ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $p || ! class_exists( 'Zjob_Project_Visibility' ) || ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
			return null;
		}
		$jobs = Zjob_Project::jobs_for( $pid );
		$vis  = class_exists( 'Zjob_Install_Date' ) ? Zjob_Install_Date::visible_rows( $uid, $jobs ) : array();
		$cust = (array) ( $p['customer'] ?? array() );

		$job_rows = array();
		foreach ( $vis as $j ) {
			$job_rows[] = array(
				'id'        => (int) $j['id'],
				'kind'      => function_exists( 'zjob_component_label' ) ? zjob_component_label( (string) $j['component'] ) : (string) $j['component'],
				'status'    => (string) $j['status'],
				'assignee'  => self::person( (int) $j['assigned_user_id'] ),
				'scheduled' => (int) ( $j['scheduled_appt_id'] ?? 0 ) > 0,
				'opens'     => ZJOB_Jobs::actor_can_manage( $uid, $j ), // may this person open the job itself (ZJOB_Job_Sheet asks again)
			);
		}
		$people = array();
		if ( class_exists( 'ZJOB_Project_People' ) ) {
			$labels = ZJOB_Project_People::labels();
			foreach ( ZJOB_Project_People::confirmed( $pid ) as $role => $c ) {
				$people[] = array( 'role' => (string) $role, 'label' => (string) ( $labels[ $role ] ?? $role ), 'name' => self::person( (int) $c['user_id'] ) );
			}
		}
		$out = array(
			'project' => array(
				'id'                => $pid,
				'code'              => (string) ( $p['human_code'] ?? '' ),
				'status'            => (string) ( $p['state'] ?? '' ),
				'customer_name'     => self::plain( $cust['name'] ?? '' ),
				'customer_business' => self::plain( $cust['business'] ?? '' ),
				'customer_address'  => self::plain( $cust['address'] ?? '' ),
				'created'           => substr( (string) ( $p['created_at'] ?? '' ), 0, 10 ),
			),
			'install' => self::install_chip( $pid, $uid ),
			'jobs'    => $job_rows,
			'people'  => $people,
			'said'    => self::said( $p ),
			'orders'  => class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::ready() ? ZJOB_Project_Orders::view( $p, $jobs, $uid ) : null,
			'gate'    => class_exists( 'ZJOB_Order_Gate' ) ? ZJOB_Order_Gate::view( $p, $jobs ) : null,
			'next'    => class_exists( 'ZJOB_Project_Next' ) ? ZJOB_Project_Next::for_project( $p, $jobs, $uid ) : null,
			'home'    => class_exists( 'ZJOB_Project_Homes' ) && ! ZJOB_Privacy_View::on() ? ZJOB_Project_Homes::view( $p, $jobs, $uid ) : null,
			'media'   => class_exists( 'ZJOB_Project_Media' ) ? ZJOB_Project_Media::view( $p, $vis, $uid ) : null,
			'test'    => class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::view( $pid, $uid ) : null,
			'parts'   => class_exists( 'ZJOB_Project_Parts' ) ? ZJOB_Project_Parts::detail( $p, $jobs, $uid, $vis ) : array(),
		);
		if ( ! empty( $out['home']['parts'] ) ) { // where the home's other estimates stand
			$ids   = array_map( 'strval', array_column( $out['home']['parts'], 'id' ) );
			$lines = class_exists( 'ZJOB_Project_Follow' ) ? ZJOB_Project_Follow::lines( $ids, $uid ) : array();
			$at    = ZJOB_Part_Stage::of( $ids, $uid );
			foreach ( $ids as $i => $id ) {
				$out['home']['parts'][ $i ]['follow'] = $lines[ $id ] ?? null;
				$out['home']['parts'][ $i ]['stage']  = $at[ $id ]['label'] ?? '';
			}
		}
		if ( class_exists( 'ZJOB_Map_Point' ) ) { // for the address's map link; null in Privacy View and until it is placed
			$out['project']['map'] = ZJOB_Map_Point::for_address( (string) $p['customer_address'] );
		}
		if ( class_exists( 'ZJOB_Sealed' ) ) {
			$out = ZJOB_Sealed::deep( $out );
		}
		return ZJOB_Privacy_View::on() ? ZJOB_Privacy_View::detail( $out ) : $out;
	}
}
