<?php
/**
 * ZEST_Lead_Queue: leads in Estimates. The Leads tab, and "Team leads" in the Leads app.
 *
 *   zest_my_leads             the person's own leads from the Leads app
 *   zest_lead_start           "Start an estimate" from one of them: the words for the New estimate box. The estimate that is then
 *                             saved for that customer is the lead's (link())
 *   zest_list_assigned_leads  every assigned lead by salesperson                             the admin tier
 *   zest_list_ns_leads        the CRM's newest open leads, with their next appointment       the admin tier
 *   zest_lead_to_stub         one of those becomes a $0 estimate for a salesperson (ZEST_Lead_Stub)   the admin tier
 *
 * The admin tier is ZEST_Salesperson::is_admin_tier(): an administrator whom the platform lets see other people's data. The
 * shared device and an account in Privacy View get none of it.
 *
 * THE LINK. An estimate begun from a lead learns that lead (its row's crm_lead_id), so no second lead is made for it, and the
 * lead learns the estimate's number: a note and the number field, a moment later, in the background, because the CRM never
 * holds up a save. A start is remembered for a few hours, and only an estimate for the same customer takes the lead.
 *
 * THE CRM'S TIMES. It gives an appointment as the clock on the wall where the business is, without a zone. Such a time is shown
 * as it stands; only one that names its zone is moved to the site's.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Lead_Queue {

	/** How many of the CRM's newest open leads are listed. */
	const NEWEST = 20;

	/** Appointments are looked for this many days ahead, and kept for ten minutes. */
	const APPT_DAYS = 90;
	const APPTS     = 'zest_crm_appts';

	/** How long all the questions about appointments may take together, in seconds. */
	const APPT_S = 8;

	/** What a person started from a lead (transient, with their id), and how long it waits for its estimate. */
	const START   = 'zest_lead_start_';
	const START_S = 14400;

	/** The event that tells the CRM of an estimate made from a lead, and how often it is tried. */
	const HOOK  = 'zest_lead_told';
	const TRIES = 3;

	/** Estimates a lead may have had without being kept from a new one. */
	const CLOSED = "'accepted','converted','declined','void'";

	public static function init(): void {
		foreach ( array(
			'zest_my_leads'            => 'ajax_mine',
			'zest_lead_start'          => 'ajax_start',
			'zest_list_assigned_leads' => 'ajax_assigned',
			'zest_list_ns_leads'       => 'ajax_crm',
		) as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
		add_filter( 'zest_parse_result', array( __CLASS__, 'known_customer' ), 20 );
		add_action( 'zest_estimate_saved', array( __CLASS__, 'link' ), 5, 2 );
		add_action( self::HOOK, array( __CLASS__, 'tell' ), 10, 2 );
	}

	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::HOOK );
		}
	}

	/* ------------------------------------------------------------------ who sees what */

	/** @return array{mine:bool, queue:bool} what the Leads tab has for this person; with neither there is no tab */
	public static function views( int $uid ): array {
		$no = $uid <= 0 || ZEST_Access::is_kiosk( $uid ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on( $uid ) );
		return array(
			'mine'  => ! $no && class_exists( 'ZL_Lead_Handoff' ) && ZL_Lead_Handoff::open_to( $uid ),
			'queue' => ! $no && ZEST_Access::is_admin_tier( $uid ) && ZEST_Nutshell::is_configured(),
		);
	}

	/** The tab's words (leads-tab.js), in the site's language. */
	public static function words(): array {
		return array(
			'mine'         => __( 'My leads', 'zorderz' ),
			'queue'        => __( 'Waiting in the CRM', 'zorderz' ),
			'loading'      => __( 'Loading', 'zorderz' ) . '…',
			'failed'       => __( 'That did not work. Try again in a minute.', 'zorderz' ),
			'nomine'       => __( 'No leads are assigned to you.', 'zorderz' ),
			'noqueue'      => __( 'No open leads are waiting in the CRM.', 'zorderz' ),
			'noname'       => __( 'No name', 'zorderz' ),
			'is_pending'   => __( 'not yet contacted', 'zorderz' ),
			'is_contacted' => __( 'contacted', 'zorderz' ),
			'is_skipped'   => __( 'skipped', 'zorderz' ),
			/* translators: %s: an estimate's number, put in by the page */
			'has'          => __( 'Estimate #%s', 'zorderz' ),
			'start'        => __( 'Start an estimate', 'zorderz' ),
			'another'      => __( 'Start another estimate', 'zorderz' ),
			'call'         => __( 'Call', 'zorderz' ),
			'email'        => __( 'Email', 'zorderz' ),
			/* translators: %s: a lead's number, put in by the page */
			'number'       => __( 'Lead #%s', 'zorderz' ),
			'noappt'       => __( 'no appointment', 'zorderz' ),
			'who'          => __( 'Give it to…', 'zorderz' ),
			'pickone'      => __( 'Pick who gets this lead.', 'zorderz' ),
			'make'         => __( 'Make a $0 estimate', 'zorderz' ),
			'making'       => __( 'Making the estimate…', 'zorderz' ),
			/* translators: 1: an estimate's number, 2: a person; both are put in by the page */
			'made'         => __( 'Estimate #%1$s is made for %2$s. It waits on Open for its prices.', 'zorderz' ),
		);
	}

	/** Nonce, a signed-in person who is not the shared device or an account in Privacy View. */
	private static function person(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		return $uid;
	}

	private static function admin(): int {
		$uid = self::person();
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Only administrators see other people\'s leads.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	/* ------------------------------------------------------------------ the person's own leads */

	public static function ajax_mine(): void {
		$uid = self::person();
		if ( ! self::views( $uid )['mine'] ) {
			wp_send_json_error( array( 'message' => __( 'The Leads app is not open to you.', 'zorderz' ) ), 403 );
		}
		wp_send_json_success( array( 'leads' => ZL_Lead_Handoff::mine( $uid ) ) );
	}

	public static function ajax_start(): void {
		$uid  = self::person();
		$lead = isset( $_POST['lead'] ) ? absint( wp_unslash( $_POST['lead'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::guard(), called by person() above
		$row  = class_exists( 'ZL_Lead_Handoff' ) ? ZL_Lead_Handoff::one( $lead, $uid ) : null;
		if ( null === $row ) {
			wp_send_json_error( array( 'message' => __( 'That lead is not yours to work on any more. Open the tab again.', 'zorderz' ) ), 403 );
		}
		$name = trim( $row['first_name'] . ' ' . $row['last_name'] );
		$name = '' !== $name ? $name : trim( (string) $row['organization'] );
		set_transient( self::START . $uid, array(
			'lead'    => $lead,
			'crm'     => ZEST_Crm_Lead::id( $row['nutshell_lead_id'] ?? '' ),
			'contact' => ZEST_Crm_Lead::id( $row['nutshell_contact_id'] ?? '' ),
			'client'  => (string) preg_replace( '/\D/', '', (string) ( $row['freshbooks_client_id'] ?? '' ) ),
			'name'    => $name,
			'email'   => (string) $row['email'],
			'phone'   => (string) $row['phone'],
		), self::START_S );
		// the customer as the box reads one, on its first line
		wp_send_json_success( array( 'text' => implode( ', ', array_filter( array( $name, (string) $row['email'], (string) $row['phone'], trim( (string) $row['city'] ) ), 'strlen' ) ) ) );
	}

	/** Is this estimate for the customer the person started from? By email address, phone number, or the whole name. */
	public static function same_customer( array $start, array $row ): bool {
		$mail = static function ( $v ): string {
			return strtolower( trim( (string) $v ) );
		};
		$digits = static function ( $v ): string {
			$d = substr( (string) preg_replace( '/\D/', '', (string) $v ), -10 );
			return strlen( $d ) >= 7 ? $d : '';
		};
		$words = static function ( $v ): string {
			$v = trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', (string) $v ) );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $v, 'UTF-8' ) : strtolower( $v );
		};
		$client = (string) ( $start['client'] ?? '' );
		return ( '' !== $client && $client === (string) ( $row['billing_cust_id'] ?? '' ) )
			|| ( '' !== $mail( $start['email'] ?? '' ) && $mail( $start['email'] ) === $mail( $row['customer_email'] ?? '' ) )
			|| ( '' !== $digits( $start['phone'] ?? '' ) && $digits( $start['phone'] ) === $digits( $row['customer_phone'] ?? '' ) )
			|| ( '' !== $words( $start['name'] ?? '' ) && $words( $start['name'] ) === $words( $row['customer_name'] ?? '' ) );
	}

	/**
	 * The words of a new estimate were read (filter zest_parse_result). A lead's customer is in the billing system already, so
	 * the estimate goes to that customer there, not to a second one of the same name.
	 */
	public static function known_customer( $res ) {
		$uid   = (int) get_current_user_id();
		$start = $uid > 0 && is_array( $res ) && is_array( $res['estimate'] ?? null ) ? get_transient( self::START . $uid ) : null;
		if ( ! is_array( $start ) || '' === (string) ( $start['client'] ?? '' ) || ! empty( $res['estimate']['billing_cust_id'] ) ) {
			return $res;
		}
		$c = is_array( $res['estimate']['customer'] ?? null ) ? $res['estimate']['customer'] : array();
		if ( self::same_customer( $start, array(
			'customer_name'  => $c['name'] ?? ( $res['estimate']['customer_name'] ?? trim( self::text( $c['first_name'] ?? '' ) . ' ' . self::text( $c['last_name'] ?? '' ) ) ),
			'customer_email' => $c['email'] ?? ( $res['estimate']['customer_email'] ?? '' ),
			'customer_phone' => $c['phone'] ?? '',
		) ) ) {
			$res['estimate']['billing_cust_id'] = (string) $start['client'];
		}
		return $res;
	}

	/**
	 * An estimate was saved (action zest_estimate_saved, before a lead is asked for it): the lead it was begun from becomes its
	 * lead. Never throws, and asks the CRM nothing: the save is done, whatever comes of this.
	 */
	public static function link( $row_id, $info = array() ): void {
		try {
			$uid   = is_array( $info ) ? (int) ( $info['created_by'] ?? 0 ) : 0;
			$start = $uid > 0 ? get_transient( self::START . $uid ) : null;
			$row   = is_array( $start ) ? ZEST_Access::row( (int) $row_id ) : null;
			if ( ! is_array( $row ) || '' !== ZEST_Crm_Lead::id( $row['crm_lead_id'] ?? '' ) || ZEST_Access::is_pv_test( $row ) || ! self::same_customer( $start, $row ) ) {
				return;
			}
			$crm = (string) $start['crm'];
			if ( '' !== $crm ) {
				ZEST_Crm_Lead::row( (int) $row_id, $crm, (string) $start['contact'] );
			}
			delete_transient( self::START . $uid );
			self::made( (int) $row_id, (int) $start['lead'], $crm, (string) $row['billing_doc_num'], $uid );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates (leads): linking estimate row ' . (int) $row_id . ' to its lead stopped on ' . get_class( $e ) . '.' );
		}
	}

	/** A lead has an estimate now: the Leads app hears of it ($lead: its own lead, 0 when it goes by the CRM's), and the CRM in a moment. */
	public static function made( int $row_id, int $lead, string $crm, string $number, int $by ): void {
		if ( class_exists( 'ZL_Lead_Handoff' ) ) {
			ZL_Lead_Handoff::estimate_made( $lead, $crm, $number, $by );
		}
		if ( '' !== $crm ) {
			wp_schedule_single_event( time() + 5, self::HOOK, array( $row_id, 1 ) );
		}
	}

	/** Tell the CRM's lead of its estimate, in the background. The number field is set until it is; the note goes with the first try. */
	public static function tell( $row_id, $try = 1 ): void {
		$row = ZEST_Access::row( (int) $row_id );
		if ( ! is_array( $row ) || ZEST_Access::is_pv_test( $row ) || ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() ) ) {
			return;
		}
		$lead   = ZEST_Crm_Lead::id( $row['crm_lead_id'] ?? '' );
		$number = (string) ( $row['billing_doc_num'] ?? '' );
		if ( '' === $lead || '' === $number || ! ZEST_Crm_Lead::ready() ) {
			return;
		}
		if ( 1 === (int) $try ) {
			$own  = (string) get_user_meta( (int) $row['created_by'], 'zdz_user_initials', true );
			$whose = strtoupper( trim( (string) ( $row['salesperson'] ?? '' ) ) );
			ZEST_Crm_Lead::note( $lead, ZEST_Crm_Lead::STAMP . 'Estimate #' . $number . ' was made for this lead by ' . self::name_of( (int) $row['created_by'] )
				. ( strtoupper( trim( $own ) ) !== $whose ? ', for ' . ( '' !== $whose ? self::name_by( $whose ) : 'nobody yet' ) : '' ) . '.'
				. ( ZEST_Doc_Renderer::row_total( $row ) <= 0 ? ' It has no prices yet.' : '' ) . "\nEstimate #: " . $number );   // the last line is what a look-up by the number reads
		}
		if ( ! ZEST_Crm_Lead::number( $lead, $number ) && (int) $try < self::TRIES ) {
			wp_schedule_single_event( time() + 300 * (int) $try, self::HOOK, array( (int) $row_id, (int) $try + 1 ) );
		}
	}

	private static function name_of( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? (string) $u->display_name : 'Estimates';
	}

	/** "Jordan Example (JO)" for a short code; the code alone when nobody has it any more. */
	private static function name_by( string $code ): string {
		foreach ( ZEST_Dashboard::assignable_people() as $p ) {
			if ( $code === $p['initials'] ) {
				return $p['name'] . ' (' . $code . ')';
			}
		}
		return $code;
	}

	/* ------------------------------------------------------------------ everybody's */

	/** Every assigned lead of the Leads app, by salesperson. `zl_active` false: that app is not there. */
	public static function ajax_assigned(): void {
		$uid = self::admin();
		$on  = class_exists( 'ZL_ZANA_Bridge' ) && method_exists( 'ZL_ZANA_Bridge', 'assigned_leads_grouped' ) && ZL_ZANA_Bridge::is_available();
		wp_send_json_success( array(
			'groups'    => $on ? ZL_ZANA_Bridge::assigned_leads_grouped( $uid ) : array(),
			'zl_active' => $on,
		) );
	}

	public static function ajax_crm(): void {
		$uid   = self::admin();
		$leads = self::newest();
		if ( null === $leads ) {
			wp_send_json_error( array( 'message' => ZEST_Nutshell::is_configured()
				? __( 'The CRM did not answer. Try again in a minute.', 'zorderz' )
				: __( 'No CRM is connected (Zorderz → Credentials).', 'zorderz' ) ) );
		}
		$ids    = array_map( 'strval', array_column( $leads, 'id' ) );
		$linked = self::estimates_of( $ids );
		$appts  = self::appointments( $leads );
		$out    = array();
		foreach ( $leads as $l ) {
			$id    = (string) $l['id'];
			$out[] = array(
				'id'          => (int) $id,
				'number'      => self::number_of( $l ),
				'name'        => self::customer_name( $l ),
				'description' => trim( self::text( $l['description'] ?? '' ) ),
				'milestone'   => trim( self::text( $l['milestone']['name'] ?? '' ) ),
				'created_at'  => self::text( $l['createdTime'] ?? '' ),
				'appt'        => $appts[ $id ] ?? '',
				'appt_label'  => self::appt_label( $appts[ $id ] ?? '' ),
				'linked'      => $linked[ $id ] ?? null,
			);
		}
		wp_send_json_success( array( 'leads' => $out, 'assignables' => self::assignables(), 'current_user' => $uid ) );
	}

	/** The people a $0 estimate can go to: those with a short code, by which an estimate says whose it is. */
	public static function assignables(): array {
		$out = array();
		foreach ( ZEST_Dashboard::assignable_people() as $p ) {
			if ( '' !== $p['initials'] ) {
				$out[] = $p + array( 'label' => $p['name'] . ' (' . $p['initials'] . ')' );
			}
		}
		return $out;
	}

	/** The CRM's newest open leads, whole; null when it did not answer. @return array<int,array>|null */
	public static function newest(): ?array {
		$crm = ZEST_Nutshell::client();
		if ( ! $crm || ! method_exists( $crm, 'find_leads_page' ) ) {
			return null;
		}
		try {
			$leads = $crm->find_leads_page( array( 'status' => 0 ), 1, self::NEWEST, 'createdTime', 'DESC' );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates (leads): the CRM\'s open leads could not be read (' . get_class( $e ) . ').' );
			return null;
		}
		return array_values( array_filter( (array) $leads, static function ( $l ) {
			return is_array( $l ) && '' !== ZEST_Crm_Lead::id( $l['id'] ?? '' ) && ZEST_Crm_Lead::is_open( $l );
		} ) );
	}

	/** CRM lead id => { est_num, status } of its newest estimate that is not void; with $open_only of its newest that is still open. */
	public static function estimates_of( array $ids, bool $open_only = false ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$not  = $open_only ? self::CLOSED : "'void'";
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT crm_lead_id, billing_doc_num, status FROM ' . ZEST_DB::estimates_table() . " WHERE doc_type = 'estimate' AND crm_lead_id IN ({$in}) AND status NOT IN ({$not})" . ZEST_Access::real_sql() . ' ORDER BY id DESC', ...$ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table; $in is one %s for each lead, $not and real_sql() fixed texts
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['crm_lead_id'] ] = $out[ (string) $r['crm_lead_id'] ] ?? array( 'est_num' => (string) $r['billing_doc_num'], 'status' => (string) $r['status'] );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ reading a CRM lead */

	private static function text( $v ): string {
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** The number people know the lead by: its own, else the first digits in its name. */
	public static function number_of( array $lead ): string {
		$n = trim( self::text( $lead['number'] ?? '' ) );
		return '' !== $n ? $n : ( preg_match( '/(\d{2,})/', self::text( $lead['name'] ?? '' ), $m ) ? $m[1] : '' );
	}

	/** Whose lead it is: its first contact's name, else what the lead is called. */
	public static function customer_name( array $lead ): string {
		foreach ( (array) ( $lead['contacts'] ?? array() ) as $c ) {
			$n = is_array( $c ) ? ( $c['name'] ?? '' ) : '';
			$n = is_array( $n ) ? ( $n['displayName'] ?? trim( self::text( $n['givenName'] ?? '' ) . ' ' . self::text( $n['familyName'] ?? '' ) ) ) : $n;
			if ( '' !== trim( self::text( $n ) ) ) {
				return trim( self::text( $n ) );
			}
		}
		$d = trim( self::text( $lead['description'] ?? '' ) );
		return '' !== $d ? $d : trim( self::text( $lead['name'] ?? '' ) );
	}

	/** One of the CRM's times as the clock on the site's wall, 'Y-m-d H:i:s'; '' when it is none. */
	public static function wall_clock( $raw ): string {
		$raw = trim( self::text( $raw ) );
		if ( '' === $raw ) {
			return '';
		}
		try {
			$d = new DateTimeImmutable( $raw, new DateTimeZone( 'UTC' ) );
			return ( preg_match( '/(?:Z|[+\-]\d{2}:?\d{2})\z/i', $raw ) ? $d->setTimezone( wp_timezone() ) : $d )->format( 'Y-m-d H:i:s' );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	/** "Fri 7/3/2026, 10:00 am", a day and a time as the business writes them. */
	public static function appt_label( string $at ): string {
		$d = '' !== $at ? DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $at, wp_timezone() ) : false;
		$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_format' ) ? (string) ZDZ_Business_Profile::date_format() : 'n/j/Y';
		return $d ? (string) wp_date( 'D ' . $f . ', ' . (string) get_option( 'time_format', 'g:i a' ), $d->getTimestamp() ) : '';
	}

	/**
	 * lead id => its next appointment, for the leads that have one. The lead often carries it; for the others the CRM is asked
	 * once for the coming weeks and then lead by lead, stopping at the first refusal and after APPT_S seconds.
	 *
	 * @return array<string,string>
	 */
	public static function appointments( array $leads ): array {
		$from = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - DAY_IN_SECONDS );
		$out  = array();
		$ask  = array();
		foreach ( $leads as $l ) {
			$id   = ZEST_Crm_Lead::id( $l['id'] ?? '' );
			$next = self::wall_clock( $l['nextActivityStartTime'] ?? '' );
			$next = '' !== $next && $next >= $from ? $next : self::earliest( (array) ( $l['activities'] ?? array() ), $from );
			if ( '' !== $next ) {
				$out[ $id ] = $next;
			} else {
				$ask[] = $id;
			}
		}
		if ( ! $ask ) {
			return $out;
		}
		$kept = get_transient( self::APPTS );
		$kept = is_array( $kept ) ? $kept : array();
		$new  = array_values( array_diff( $ask, array_map( 'strval', array_keys( $kept ) ) ) );
		if ( $new ) {
			$kept = self::ask_appointments( $new, $from ) + $kept;
			set_transient( self::APPTS, array_slice( $kept, 0, 200, true ), 10 * MINUTE_IN_SECONDS );
		}
		foreach ( $ask as $id ) {
			if ( '' !== ( $kept[ $id ] ?? '' ) ) {
				$out[ $id ] = $kept[ $id ];
			}
		}
		return $out;
	}

	private static function earliest( array $activities, string $from ): string {
		$best = '';
		foreach ( $activities as $a ) {
			$at = is_array( $a ) ? self::wall_clock( $a['startTime'] ?? '' ) : '';
			if ( '' !== $at && $at >= $from && ( '' === $best || $at < $best ) ) {
				$best = $at;
			}
		}
		return $best;
	}

	/** id => 'Y-m-d H:i:s', or '' for a lead that was asked about and has none. */
	private static function ask_appointments( array $ids, string $from ): array {
		$crm = ZEST_Nutshell::client();
		$out = array();
		if ( ! $crm || ! method_exists( $crm, 'rpc_outcome' ) ) {
			return $out;
		}
		$until = microtime( true ) + self::APPT_S;
		$get   = static function ( array $query, int $limit ) use ( $crm ): ?array {
			$r = (array) $crm->rpc_outcome( 'findActivities', array( 'query' => $query, 'orderBy' => 'startTime', 'orderDirection' => 'ASC', 'limit' => $limit, 'stubResponses' => false ), 5 );
			return ! empty( $r['ok'] ) && is_array( $r['result'] ) ? $r['result'] : null;
		};
		foreach ( count( $ids ) > 1 ? (array) $get( array( 'startTime' => time() - DAY_IN_SECONDS, 'endTime' => time() + self::APPT_DAYS * DAY_IN_SECONDS ), 100 ) : array() as $a ) {
			$at = is_array( $a ) ? self::wall_clock( $a['startTime'] ?? '' ) : '';
			foreach ( '' !== $at && $at >= $from ? self::leads_of( $a ) : array() as $id ) {
				if ( in_array( $id, $ids, true ) && ( ! isset( $out[ $id ] ) || $at < $out[ $id ] ) ) {
					$out[ $id ] = $at;
				}
			}
		}
		foreach ( array_diff( $ids, array_map( 'strval', array_keys( $out ) ) ) as $id ) {
			$list = microtime( true ) < $until ? $get( array( 'leadId' => (int) $id ), 25 ) : null;
			if ( null === $list ) {
				break;
			}
			$out[ $id ] = self::earliest( $list, $from );
		}
		return $out;
	}

	/** The leads an activity is on, in whichever shape the CRM says it. @return string[] */
	private static function leads_of( array $a ): array {
		$out = array();
		foreach ( array_merge( (array) ( $a['leads'] ?? array() ), isset( $a['lead'] ) ? array( $a['lead'] ) : array(), (array) ( $a['links']['leads'] ?? array() ) ) as $l ) {
			$id = ZEST_Crm_Lead::id( is_array( $l ) ? ( $l['id'] ?? '' ) : $l );
			if ( '' !== $id ) {
				$out[ $id ] = $id;
			}
		}
		return array_values( $out );
	}
}
