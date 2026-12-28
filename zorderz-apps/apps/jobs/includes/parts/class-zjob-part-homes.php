<?php
/**
 * ZJOB_Part_Homes — the homeowner of an opened Project: their other estimates and repairs at this house, their other
 * properties, and every invoice of theirs.
 *
 * WHICH PROJECTS ARE ONE HOME is ZJOB_Project_Homes' answer, worked out from who the customer is and the street, never
 * stored on a Project. This class tells it whose Project it is where the billing system does not know yet
 * (`zjob_project_client`): by the CRM contact of its estimate or its jobs; and for a logged repair, whoever the job it
 * follows was for (ZJOB_Repair_Log).
 *
 * KEPT APART. Two estimates for one customer at one street may be two pieces of work that do not belong together (two flats
 * of one owner). An administrator takes one out: from then on it is on a card of its own, until it is put back. Only that
 * it was taken out is kept (table zjob_homes_apart); nothing about either Project changes.
 *
 * WHO SEES WHAT. A home never widens anything: each other Project is there only for whoever may open it by itself. Every
 * invoice of a customer is the company's money: only for somebody who may see this Project's money and the whole company's
 * revenue as well.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Homes {

	const OPT_READY  = 'zjob_homes_apart_ready';
	const MAX_PARTS  = 12;
	const MAX_PLACES = 6;
	const MAX_BILLS  = 40;

	/** @var array<string,bool>|null this request's Projects that are kept apart */
	private static $apart = null;

	public static function init(): void {
		ZJOB_Project_Parts::add( 'homes', array( 'detail' => array( __CLASS__, 'detail' ) ) );
		add_filter( 'zjob_project_client', array( __CLASS__, 'by_contact' ), 50, 2 );
		add_filter( 'zjob_project_client', array( __CLASS__, 'by_repair' ), 60, 2 );
		add_filter( 'zjob_project_client', array( __CLASS__, 'by_hand' ), 99, 2 );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
		add_action( 'wp_ajax_zjob_home_split', array( __CLASS__, 'ajax_split' ) );
		// No _nopriv variant.
	}

	/* ── The table ──────────────────────────────────────────────────────────────────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_homes_apart';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			project_id VARCHAR(40) NOT NULL DEFAULT '',
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (project_id)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( self::OPT_READY, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ? 1 : 0, true );
	}

	public static function ready(): bool {
		return 1 === (int) get_option( self::OPT_READY, 0 );
	}

	public static function flush_memo(): void {
		self::$apart = null;
	}

	/** The Projects that are kept apart: [ id => true ]. */
	private static function apart(): array {
		global $wpdb;
		if ( null === self::$apart ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; no input in the query.
			self::$apart = self::ready() ? array_fill_keys( array_map( 'strval', (array) $wpdb->get_col( 'SELECT project_id FROM ' . self::table() . ' LIMIT 10000' ) ), true ) : array();
		}
		return self::$apart;
	}

	/* ── Whose Project it is ────────────────────────────────────────────────────────────────────────────── */

	/** The CRM contact of a Project's estimate, else of its jobs; 0 for none. */
	private static function contact( string $pid ): int {
		global $wpdb;
		$ids = class_exists( 'ZEST_DB' ) && class_exists( 'ZJOB_Project_Refs' ) ? array_filter( array_map( 'intval', ZJOB_Project_Refs::all( $pid, 'estimate' ) ) ) : array();
		if ( $ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
			$c = (int) $wpdb->get_var( 'SELECT crm_contact_id FROM ' . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', $ids ) . ") AND crm_contact_id <> '' ORDER BY id ASC LIMIT 1" );
			if ( $c > 0 ) {
				return $c;
			}
		}
		foreach ( Zjob_Project::jobs_for( $pid ) as $j ) {
			if ( (int) ( $j['crm_contact_id'] ?? 0 ) > 0 ) {
				return (int) $j['crm_contact_id'];
			}
		}
		return 0;
	}

	/** Where the billing system says nothing: the CRM contact, by the billing client it stands for where one is known. */
	public static function by_contact( $client, $pid ) {
		$contact = '' === (string) $client ? self::contact( (string) $pid ) : 0;
		if ( $contact <= 0 ) {
			return $client;
		}
		$billing = class_exists( 'ZJOB_Part_Billing' ) && method_exists( 'ZJOB_Part_Billing', 'client_of_contact' ) ? (string) ZJOB_Part_Billing::client_of_contact( $contact ) : '';
		return '' !== $billing ? $billing : 'c' . $contact;
	}

	/**
	 * A logged repair is for whoever the job it follows was for. Where nobody knows who that is, the two are one home by
	 * themselves.
	 */
	public static function by_repair( $client, $pid ) {
		$joined = class_exists( 'ZJOB_Repair_Log' ) ? ZJOB_Repair_Log::joined() : array();
		$to     = (string) ( $joined[ (string) $pid ] ?? '' );
		if ( '' !== $to ) {
			$theirs = (string) apply_filters( 'zjob_project_client', '', $to );
			return '' !== $theirs ? $theirs : 'p' . $to;
		}
		return '' === (string) $client && in_array( (string) $pid, $joined, true ) ? 'p' . $pid : $client;
	}

	/** One that is kept apart is nobody's but its own. */
	public static function by_hand( $client, $pid ) {
		return isset( self::apart()[ (string) $pid ] ) ? 'apart' . $pid : $client;
	}

	/* ── What the opened Project gets ───────────────────────────────────────────────────────────────────── */

	/** The Projects among these that a person may open: [ id => its facts ], in the order given. */
	private static function openable( array $pids, int $uid ): array {
		$out = array();
		foreach ( (array) Zjob_Project::brief( $pids ) as $pid => $p ) {
			if ( $p && Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
				$out[ (string) $pid ] = $p;
			}
		}
		return array_replace( array_intersect_key( array_fill_keys( array_map( 'strval', $pids ), null ), $out ), $out );
	}

	/**
	 * { tabs: [ { id, name, sub, on } ], more, places: [ { id, address } ], split, can_split, invoices: null or [ … ],
	 * inv_note } or null when there is nothing to say.
	 */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $visible );
		$pid = (string) ( $project['id'] ?? '' );
		if ( '' === $pid || ! ZJOB_Project_Homes::on() || ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $pid ) ) ) {
			return null;
		}
		$admin = ZJOB_Repair_Log::is_admin( $uid );
		$out   = array( 'tabs' => array(), 'more' => 0, 'places' => array(), 'split' => isset( self::apart()[ $pid ] ), 'can_split' => $admin && self::ready(), 'invoices' => null, 'inv_note' => '' );
		$here  = ZJOB_Project_Locate::place( $pid );
		$ids   = self::home_of( $pid, $here['home_key'] );
		$open  = self::openable( $ids, $uid );
		$open  = array( $pid => $open[ $pid ] ?? $project ) + $open; // the opened one always has its tab
		uasort( $open, static function ( $a, $b ) {
			return strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) );
		} );
		if ( count( $open ) > 1 ) {
			$show = array_slice( $open, 0, self::MAX_PARTS, true );
			if ( ! isset( $show[ $pid ] ) ) {
				$show = array_slice( $show, 0, self::MAX_PARTS - 1, true ) + array( $pid => $open[ $pid ] );
			}
			$out['tabs'] = self::tabs( $show, $pid );
			$out['more'] = count( $open ) - count( $show );
		}
		$client = $out['split'] ? '' : ZJOB_Project_Homes::client_of( $pid, $jobs );
		$theirs = '' !== $client ? array_diff( self::of_client( $client ), $ids ) : array();
		$out['places'] = $theirs ? self::places( $theirs, (string) $here['address'], $uid ) : array();
		if ( '' !== $client && self::sees_company_money( $uid, $project ) ) {
			list( $out['invoices'], $out['inv_note'] ) = self::invoices( $client, (string) $here['address'] );
		}
		return $out['tabs'] || $out['places'] || $out['invoices'] || $out['split'] ? $out : null;
	}

	/** The Projects of one home, and the repairs that follow one of them or the one a repair follows. @return string[] */
	private static function home_of( string $pid, string $home_key ): array {
		$ids    = array( $pid );
		$rows   = '' !== $home_key ? ZJOB_Project_Locate::of_home( $home_key ) : array();
		$joined = isset( self::apart()[ $pid ] ) ? array() : ZJOB_Repair_Log::joined();
		$more   = '' !== $home_key && class_exists( 'ZJOB_Part_Stage' ) ? ZJOB_Part_Stage::of_home( $home_key ) : array(); // the card in the list goes by these
		foreach ( array_merge( (array) $rows, $more ? (array) ZJOB_Part_Stage::rows( $more, false ) : array() ) as $r ) {
			if ( empty( $r['is_test'] ) ) {
				$ids[] = (string) $r['project_id'];
			}
		}
		if ( isset( $joined[ $pid ] ) ) {
			$ids[] = (string) $joined[ $pid ];
		}
		foreach ( $joined as $repair => $to ) {
			if ( in_array( (string) $to, $ids, true ) ) {
				$ids[] = (string) $repair;
			}
		}
		$apart = self::apart();
		return array_values( array_filter( array_unique( $ids ), static function ( $id ) use ( $apart, $pid ) {
			return $id === $pid || ! isset( $apart[ $id ] );
		} ) );
	}

	/** One tab each: which estimate or repair it is, and where it stands. No money, no name. */
	private static function tabs( array $projects, string $now ): array {
		global $wpdb;
		$ids     = array_map( 'strval', array_keys( $projects ) );
		$repairs = ZJOB_Repair_Log::records( $ids );
		$stages  = class_exists( 'ZJOB_Part_Stage' ) && method_exists( 'ZJOB_Part_Stage', 'of' ) ? (array) ZJOB_Part_Stage::of( $ids ) : array();
		$states  = array( 'open' => __( 'Open', 'zorderz' ), 'active' => __( 'In progress', 'zorderz' ), 'waiting' => __( 'Waiting', 'zorderz' ), 'completed' => __( 'Completed', 'zorderz' ), 'cancelled' => __( 'Cancelled', 'zorderz' ) );
		$numbers = array();
		if ( class_exists( 'ZEST_DB' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the apps' own table names; one %s per id.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT r.work_item_id AS pid, e.doc_number, e.billing_doc_num FROM ' . Zdz_Flow_DB::refs() . ' r JOIN ' . ZEST_DB::estimates_table() . " e ON e.id = CAST( r.external_id AS UNSIGNED ) WHERE r.`system` = 'estimate' AND r.entity = 'document' AND r.work_item_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') ORDER BY e.id ASC', $ids ), ARRAY_A ) as $r ) {
				$n = (string) ( '' !== (string) $r['billing_doc_num'] ? ltrim( (string) $r['billing_doc_num'], '0' ) : $r['doc_number'] );
				if ( '' !== $n && ! isset( $numbers[ (string) $r['pid'] ] ) ) {
					$numbers[ (string) $r['pid'] ] = $n;
				}
			}
		}
		$out = array();
		foreach ( $projects as $id => $p ) {
			$id    = (string) $id;
			$kinds = isset( $repairs[ $id ] ) ? (string) ( ZJOB_Repair_Log::products()[ (string) $repairs[ $id ]['product'] ] ?? '' ) : ( class_exists( 'ZJOB_Board' ) && method_exists( 'ZJOB_Board', 'kind_words' ) ? ZJOB_Board::kind_words( $id ) : '' );
			$stage = (string) ( $stages[ $id ]['label'] ?? ( $states[ (string) ( $p['state'] ?? '' ) ] ?? '' ) );
			$out[] = array(
				'id'   => $id,
				/* translators: %s: an estimate's number */
				'name' => isset( $repairs[ $id ] ) ? __( 'Repair', 'zorderz' ) : ( isset( $numbers[ $id ] ) ? sprintf( __( 'Estimate %s', 'zorderz' ), $numbers[ $id ] ) : (string) ( $p['human_code'] ?? $id ) ),
				'sub'  => implode( " \xC2\xB7 ", array_filter( array( $kinds, $stage ), 'strlen' ) ),
				'on'   => $id === $now,
			);
		}
		return $out;
	}

	/**
	 * The Projects of a customer, by the billing client or the CRM contact their estimates and jobs carry.
	 *
	 * @param string $client as ZJOB_Project_Homes::client_of() says it: 'bill:77', 'bill:c12' or 'crm:12'
	 * @return string[]
	 */
	private static function of_client( string $client ): array {
		global $wpdb;
		if ( ! class_exists( 'ZEST_DB' ) || 1 !== preg_match( '/\A(bill|crm):(c?)(\d+)\z/', $client, $m ) ) {
			return array();
		}
		$refs    = Zdz_Flow_DB::refs();
		$contact = 'crm' === $m[1] || 'c' === $m[2];
		$col     = $contact ? 'crm_contact_id' : 'billing_cust_id';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the apps' own table names and a column of two fixed ones; the id is a placeholder.
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT r.work_item_id FROM {$refs} r JOIN " . ZEST_DB::estimates_table() . " e ON e.id = CAST( r.external_id AS UNSIGNED ) WHERE r.`system` = 'estimate' AND r.entity = 'document' AND e.{$col} = %s LIMIT 200", $m[3] ) );
		if ( $contact ) {
			$ids = array_merge( $ids, (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT r.work_item_id FROM {$refs} r JOIN " . ZJOB_DB::table() . " j ON j.id = CAST( r.external_id AS UNSIGNED ) WHERE r.`system` = 'job' AND r.entity = 'handoff' AND j.crm_contact_id = %d LIMIT 200", (int) $m[3] ) ) );
		}
		// phpcs:enable
		return array_values( array_unique( array_map( 'strval', $ids ) ) );
	}

	/** Their other properties, each by one Project this person may open: [ { id, address } ]. */
	private static function places( array $pids, string $here, int $uid ): array {
		$own  = ZJOB_Repair_Log::addr_key( $here );
		$rows = (array) ZJOB_Project_Locate::rows( array_slice( array_values( $pids ), 0, 200 ) );
		$at   = array();
		foreach ( array_reverse( $rows, true ) as $id => $r ) { // the newest of each street first
			$key = ZJOB_Repair_Log::addr_key( (string) $r['address'] );
			if ( '' !== $key && $key !== $own && empty( $r['is_test'] ) && ! isset( self::apart()[ (string) $id ] ) ) {
				$at[ $key ][] = (string) $id;
			}
		}
		$open = $at ? self::openable( array_merge( ...array_values( $at ) ), $uid ) : array();
		$out  = array();
		foreach ( $at as $ids ) {
			foreach ( $ids as $id ) {
				if ( isset( $open[ $id ] ) && count( $out ) < self::MAX_PLACES ) {
					$out[] = array( 'id' => $id, 'address' => (string) $rows[ $id ]['address'] );
					break;
				}
			}
		}
		return $out;
	}

	/* ── Every invoice of the customer ──────────────────────────────────────────────────────────────────── */

	/** This Project's money, and the whole company's revenue: both, or nothing. */
	public static function sees_company_money( int $uid, array $project ): bool {
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) || ! Zjob_Project_Visibility::decide_money( $uid, $project ) ) {
			return false;
		}
		return user_can( $uid, 'manage_options' ) || ( class_exists( 'ZDZ_Data_Permissions' ) && ZDZ_Data_Permissions::can( $uid, 'view_company_revenue' ) );
	}

	/** The letters and digits of a postcode at the end of an address, or ''. PURE. */
	public static function postcode( string $address ): string {
		return preg_match( '/(?:^|[\s,])([A-Z]{0,2}\d[A-Z0-9]{1,5}(?:[ -]?\d[A-Z0-9]{2,3})?)\s*$/i', trim( $address ), $m ) ? strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $m[1] ) ) : '';
	}

	/** One word for paid, also when the billing system collected it from a saved card. */
	private static function pay_word( string $word ): string {
		return method_exists( 'ZDZ_Compensation', 'pay_word' ) ? ZDZ_Compensation::pay_word( $word ) : $word;
	}

	/**
	 * Every invoice of a customer, newest first, from this site's copy of the billing system and from the invoices made
	 * here: [ rows, a sentence saying which they are ]. Where an invoice and this property both say their postcode, only
	 * this property's. Null rows when there is no copy to read.
	 */
	private static function invoices( string $client, string $address ): array {
		global $wpdb;
		$zip  = self::postcode( $address );
		$rows = array();
		$read = false;
		$t    = $wpdb->prefix . 'zana_ledger_invoices';
		if ( preg_match( '/\Abill:(\d+)\z/', $client, $m ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
			$read = true;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT invoice_number, inv_date, amount, outstanding, status, pay_status, zip FROM {$t} WHERE customer_id = %d AND vis_state <> 1 ORDER BY inv_date DESC, invoice_id DESC LIMIT %d", (int) $m[1], self::MAX_BILLS ), ARRAY_A ) as $r ) {
				$rows[] = array( 'number' => ltrim( (string) $r['invoice_number'], '0' ), 'day' => substr( (string) $r['inv_date'], 0, 10 ), 'amount' => (float) $r['amount'], 'due' => (float) $r['outstanding'], 'status' => self::pay_word( (string) $r['pay_status'] ), 'draft' => 0 === (int) $r['status'], 'zip' => (string) $r['zip'] );
			}
		}
		if ( class_exists( 'ZEST_DB' ) && method_exists( 'ZEST_DB', 'invoices_table' ) && preg_match( '/\A(bill|crm):(c?)(\d+)\z/', $client, $m ) ) {
			$col = 'crm' === $m[1] || 'c' === $m[2] ? 'crm_contact_id' : 'billing_cust_id';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table names and a column of two fixed ones.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT i.invoice_number, i.doc_date, i.created_at, i.total_amount, i.amount_paid, i.status, i.customer_zip FROM ' . ZEST_DB::invoices_table() . ' i JOIN ' . ZEST_DB::estimates_table() . " e ON e.id = i.source_estimate_id WHERE e.{$col} = %s AND e.billing_doc_id = '' AND i.status NOT IN ( 'void', 'cancelled' ) ORDER BY i.id DESC LIMIT %d", $m[3], self::MAX_BILLS ), ARRAY_A ) as $r ) {
				$read   = true;
				$rows[] = array( 'number' => (string) $r['invoice_number'], 'day' => substr( (string) ( $r['doc_date'] ? $r['doc_date'] : $r['created_at'] ), 0, 10 ), 'amount' => (float) $r['total_amount'], 'due' => max( 0.0, (float) $r['total_amount'] - (float) $r['amount_paid'] ), 'status' => (string) $r['status'], 'draft' => 'draft' === $r['status'], 'zip' => (string) $r['customer_zip'] );
			}
		}
		if ( ! $read ) {
			return array( null, '' );
		}
		$rows = array_filter( $rows, static function ( $r ) use ( $zip ) {
			$z = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $r['zip'] ) );
			return '' === $zip || '' === $z || 0 === strpos( $z, $zip ) || 0 === strpos( $zip, $z );
		} );
		usort( $rows, static function ( $a, $b ) {
			return strcmp( $b['day'], $a['day'] );
		} );
		$rows = array_map( static function ( $r ) {
			return array(
				'number' => $r['number'],
				'day'    => ZJOB_Visits::is_day( $r['day'] ) ? ( function_exists( 'wp_date' ) && class_exists( 'ZDZ_Business_Profile' ) ? (string) wp_date( ZDZ_Business_Profile::date_format(), strtotime( $r['day'] . ' 12:00:00 UTC' ), new DateTimeZone( 'UTC' ) ) : $r['day'] ) : '',
				'amount' => self::money( $r['amount'] ),
				'due'    => $r['due'] > 0.004 ? self::money( $r['due'] ) : '',
				'status' => $r['draft'] ? __( 'Draft', 'zorderz' ) : ucfirst( str_replace( '_', ' ', $r['status'] ) ),
			);
		}, array_slice( $rows, 0, self::MAX_BILLS ) );
		return array( $rows, '' !== $zip ? __( 'All invoices of this customer at this property.', 'zorderz' ) : __( 'All invoices of this customer. This property\'s postcode is not known, so those of other properties are among them.', 'zorderz' ) );
	}

	private static function money( float $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money' ) ? (string) ZDZ_Business_Profile::money( $v ) : number_format( $v, 2 );
	}

	/* ── Taking one out, and putting it back ────────────────────────────────────────────────────────────── */

	/** @return true|WP_Error */
	public static function split( string $pid, bool $apart, int $actor ) {
		global $wpdb;
		if ( ! ZJOB_Repair_Log::is_admin( $actor ) ) {
			return new WP_Error( 'zjob_home_admin', __( 'Only an administrator can do that.', 'zorderz' ) );
		}
		$p = ZJOB_Project_Locate::is_id( $pid ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $actor, $p ) || ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $pid ) ) ) {
			return new WP_Error( 'zjob_home_none', __( 'That project is not available.', 'zorderz' ) );
		}
		$ok = self::ready();
		if ( $ok && $apart && ! isset( self::apart()[ $pid ] ) ) {
			$wpdb->insert( self::table(), array( 'project_id' => $pid, 'user_id' => $actor, 'created_at' => current_time( 'mysql', true ) ), array( '%s', '%d', '%s' ) );
		} elseif ( $ok && ! $apart ) {
			$ok = false !== $wpdb->delete( self::table(), array( 'project_id' => $pid ), array( '%s' ) );
		}
		self::flush_memo();
		if ( ! $ok || $apart !== isset( self::apart()[ $pid ] ) ) {
			return new WP_Error( 'zjob_home_write', __( 'That did not work. Try again.', 'zorderz' ) );
		}
		ZJOB_Project_Locate::refresh( $pid ); // the list groups by what is kept there
		do_action( 'zjob_project_home_changed', $pid, $actor );
		return true;
	}

	/** POST zjob_home_split { nonce, project_id, apart: 1 or 0 } (administrators). */
	public static function ajax_split(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		if ( ZJOB_Privacy_View::on() ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		$on  = isset( $_POST['apart'] ) && '1' === $_POST['apart'];
		$res = self::split( $pid, $on, (int) get_current_user_id() );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), array( 'zjob_home_admin' => 403, 'zjob_home_none' => 404 )[ $res->get_error_code() ] ?? 400 );
		}
		wp_send_json_success( array( 'project_id' => $pid, 'apart' => $on ) );
	}

	public static function words( $words ): array {
		return array(
			/* translators: %d: how many estimates and repairs */
			'homeTitle'   => __( 'This customer here: %d', 'zorderz' ),
			/* translators: %d: how many more */
			'homeMore'    => __( '%d older ones are not shown here. The search finds them by name.', 'zorderz' ),
			'homePlaces'  => __( 'Other properties', 'zorderz' ),
			'homeSplit'   => __( 'Show this one by itself', 'zorderz' ),
			'homeWhy'     => __( 'It is with the others because it is the same customer at the same street.', 'zorderz' ),
			'homeApart'   => __( 'Shown by itself.', 'zorderz' ),
			'homeBack'    => __( 'Put it back with this customer', 'zorderz' ),
			'homeBills'   => __( 'Every invoice of this customer', 'zorderz' ),
			'homeInvoice' => __( 'Invoice', 'zorderz' ),
			'homeDay'     => __( 'Date', 'zorderz' ),
			'homeTotal'   => __( 'Total', 'zorderz' ),
			'homeDue'     => __( 'Due', 'zorderz' ),
			'homeStatus'  => __( 'Status', 'zorderz' ),
			'homeFailed'  => __( 'That did not work. Try again.', 'zorderz' ),
		) + (array) $words;
	}
}
