<?php
/**
 * ZEST_Dashboard: the requests of the Estimates app, and what they share with the chat.
 *
 * Every endpoint checks its nonce and who is asking. A row is somebody's by created_by
 * first (indexed, and there also for a person without a short code), then by the initials
 * in the line of the notes that says who made it. The people an estimate can go to are ZDZ_Party's.
 * Every estimate that leaves the app passes through ZDZ_Doc_Conventions. The billing
 * system's status is read as a signal (ZEST_FreshBooks), never as its raw number. What
 * could not be decided or read is logged.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-own-lines.php';
require_once __DIR__ . '/class-zest-rounded.php';
require_once __DIR__ . '/class-zest-code-gate.php';
require_once __DIR__ . '/class-zest-chat-lines.php';
require_once __DIR__ . '/class-zest-last-word.php';
require_once __DIR__ . '/class-zest-crm-keep.php';
require_once __DIR__ . '/class-zest-estimate-photos.php';
require_once __DIR__ . '/class-zest-lead-stub.php';
require_once __DIR__ . '/class-zest-readings.php';
require_once __DIR__ . '/class-zest-picked.php';
require_once __DIR__ . '/class-zest-returning-client.php';

class ZEST_Dashboard {

	/** @var ZEST_Estimate_Engine|null */
	private static $engine = null;

	public static function boot( $engine ): void {
		if ( $engine instanceof ZEST_Estimate_Engine ) {
			self::$engine = $engine;
		}
		$map = array(
			'zest_parse'         => 'ajax_parse',
			'zest_create'        => 'ajax_create',
			'zest_update'        => 'ajax_update',
			'zest_list_open'     => 'ajax_list_open',
			'zest_history'       => 'ajax_history',
			'zest_detail'        => 'ajax_detail',
			'zest_assignables'   => 'ajax_assignables',
			'zest_lead_to_stub'  => 'ajax_lead_to_stub',
			'zest_attach_email'  => 'ajax_attach_email',
		);
		foreach ( $map as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	private static function engine(): ZEST_Estimate_Engine {
		if ( ! self::$engine ) {
			self::$engine = new ZEST_Estimate_Engine();
		}
		return self::$engine;
	}

	/* ---- guards ---- */

	/**
	 * Nonce and a signed-in person, else 403. An account in Privacy View gets nothing here but the two lists ($look),
	 * and those only once an administrator opened Estimates to it and the platform lists the app for it
	 * (ZEST_Privacy_View).
	 */
	private static function guard( bool $look = false ): int {
		if ( ! check_ajax_referer( ZEST_NONCE, 'nonce', false ) || ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on() && ! ( $look && ZEST_Privacy_View::may_look( (int) get_current_user_id() ) ) ) {
			wp_send_json_error( ZEST_Privacy_View::refusal(), 403 );
		}
		return get_current_user_id();
	}

	/** Shared-device (kiosk) session test — a third-layer server-side write refusal. */
	private static function is_kiosk_session( int $uid ): bool {
		return class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid );
	}

	/**
	 * The admin tier, by ZEST_Salesperson's rule: an administrator role, unless the platform's data permissions say
	 * this person does not see other people's data (then only their own estimates, like anyone else).
	 */
	private static function is_admin_tier( int $uid ): bool {
		if ( class_exists( 'ZEST_Salesperson' ) ) {
			return ZEST_Salesperson::is_admin_tier( $uid );
		}
		$u     = get_userdata( $uid );
		$roles = $u ? (array) $u->roles : array();
		return user_can( $uid, 'manage_options' ) || (bool) array_intersect( array( 'zdz_owner', 'zdz_admin' ), $roles );
	}

	/**
	 * Is the row this person's? ZEST_Salesperson's rule: the admin tier; else, unless an administrator removed their
	 * access, its creator, a person its codes name (the salesperson column, the location line, the provenance line: so a
	 * stub Territories routed to someone is theirs) or an administrator's grant. Without that class: created_by first,
	 * provenance-initials fallback.
	 */
	public static function owns_row( array $row, int $uid ): bool {
		if ( class_exists( 'ZEST_Salesperson' ) ) {
			return ZEST_Salesperson::owned_by( $row, $uid );
		}
		if ( (int) ( $row['created_by'] ?? 0 ) === $uid ) {
			return true;
		}
		$code = self::user_code( $uid );
		if ( '' === $code || ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return false;
		}
		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $row['notes'] ?? '' ) ) as $line ) {
			if ( ZDZ_Doc_Conventions::is_provenance_line( (string) $line ) && stripos( (string) $line, $code ) !== false ) {
				return true;
			}
		}
		return false;
	}

	private static function user_code( int $uid ): string {
		return strtoupper( trim( (string) get_user_meta( $uid, 'zdz_user_initials', true ) ) );
	}

	private static function output_ctx( int $uid ): array {
		$paren = (string) get_user_meta( $uid, 'zdz_user_parenthetical', true );
		return array( 'initials' => self::user_code( $uid ), 'parenthetical' => $paren, 'user_id' => $uid );
	}

	/* ---- endpoints ---- */

	/**
	 * Read short words while the person waits; long ones and photos go through ZEST_Background. It is kept as a reading either
	 * way (ZEST_Readings): the answer carries its number, `job`. The same press sent again (`key`) finds the one it made and
	 * answers `pending` for as long as that is being read.
	 */
	public static function ajax_parse(): void {
		$uid  = self::guard();
		$text = isset( $_POST['text'] ) ? (string) apply_filters( 'zest_parse_input', sanitize_textarea_field( ZEST_Any_Words::mails( (string) wp_unslash( $_POST['text'] ) ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- sanitize_textarea_field() around it: mails() only keeps an address in pointed brackets from being cut out as a tag; nonce verified in guard() above
		$key  = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		$ctx  = ZEST_Background::new_ctx( $uid );
		if ( class_exists( 'ZEST_Sealed' ) && '' !== ZEST_Sealed::current_hold() ) {
			$ctx['seal_hold'] = ZEST_Sealed::current_hold();
		}
		$put = '' !== trim( $text ) ? ZEST_Readings::put( $uid, $text, array(), $ctx, $key ) : array( 'id' => 0, 'new' => false );
		if ( $put['new'] ) {
			ZEST_Background::run_job( $put['id'] );
		}
		$row = ZEST_Readings::one( $put['id'], $uid );
		if ( $row && in_array( $row['status'], array( 'queued', 'running' ), true ) ) {
			wp_send_json_success( array( 'job' => $put['id'], 'pending' => true ) );
		}
		$res = $row ? json_decode( (string) $row['result_json'], true ) : null;
		if ( $row && 'error' === $row['status'] ) {
			wp_send_json_error( array( 'job' => $put['id'], 'message' => (string) $row['error_msg'] ) );
		}
		$res = ZEST_Rounded::made( is_array( $res ) ? $res : self::engine()->parse( $text, $ctx ), $uid, (int) ( $ctx['for']['id'] ?? 0 ) );   // the queue could not take it: read all the same
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $res['error'] ?? __( 'It could not be read. Try again.', 'zorderz' ) ) ) );
		}
		/**
		 * A parse's answer on its way to the screen (gate codes cut, the seal hold attached, price book lines priced).
		 *
		 * @param array $res { ok, estimate, rejected, warnings }
		 */
		wp_send_json_success( array( 'job' => $put['id'] ) + (array) apply_filters( 'zest_parse_result', $res ) );
	}

	public static function ajax_create(): void {
		$uid = self::guard();
		// the direct create path refuses on a shared device too, as the chat's create does
		if ( self::is_kiosk_session( $uid ) ) {
			wp_send_json_error( array( 'message' => 'This action is not available on the shared device.' ), 403 );
		}
		$raw = isset( $_POST['estimate'] ) ? json_decode( wp_unslash( $_POST['estimate'] ), true ) : null;
		if ( ! is_array( $raw ) ) {
			wp_send_json_error( array( 'message' => 'Missing estimate.' ) );
		}
		// The reading it was made from is taken first: one reading, one estimate, however often the button's request arrives.
		$job = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard() above
		$got = ZEST_Readings::claim( $job, $uid );
		if ( 'busy' === $got['state'] ) {
			wp_send_json_error( array( 'code' => 'busy', 'message' => __( 'It is being saved.', 'zorderz' ) ) );
		}
		if ( 'made' === $got['state'] ) {
			$was = ZEST_Access::row( $got['row'], $uid );
			wp_send_json_success( array( 'number' => (string) ( $was['billing_doc_num'] ?? '' ), 'id' => (string) ( $was['billing_doc_id'] ?? '' ), 'local' => '' === (string) ( $was['billing_doc_id'] ?? '' ), 'row_id' => $got['row'], 'message' => '', 'note' => '', 'again' => true ) );
		}
		$job = 'yours' === $got['state'] ? $job : 0;
		$who = isset( $_POST['for_user'] ) ? absint( wp_unslash( $_POST['for_user'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard() above
		$res = self::create_core( array( 'zero_ok' => ! empty( $_POST['zero_ok'] ), 'reading' => $job ) + $raw, $uid, self::for_somebody( $who, $uid ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard() above
		if ( empty( $res['ok'] ) ) {
			ZEST_Readings::back( $job, $uid, $raw );
			wp_send_json_error( ( '' !== (string) ( $res['ask'] ?? '' ) ? array( 'code' => (string) $res['ask'] ) : ( ! empty( $res['lines'] ) ? array( 'code' => 'no_price', 'lines' => $res['lines'] ) : array() ) ) + array( 'message' => $res['error'] ) );
		}
		ZEST_Readings::made( $job, $uid, (int) $res['row_id'] );
		wp_send_json_success( array( 'number' => $res['number'], 'id' => $res['id'], 'local' => $res['local'], 'row_id' => (int) $res['row_id'], 'message' => (string) ( $res['message'] ?? '' ), 'note' => (string) ( $res['note'] ?? '' ) ) );
	}

	/**
	 * Whose estimate it is when somebody of the admin tier makes it for one of the salespeople: as output_ctx() says it, or null
	 * for their own. Only a person who can have estimates and has a short code, by which an estimate says whose it is.
	 */
	private static function for_somebody( int $who, int $uid ): ?array {
		if ( $who <= 0 || $who === $uid || ! self::is_admin_tier( $uid ) ) {
			return null;
		}
		foreach ( ZEST_Lead_Queue::assignables() as $p ) {
			if ( $who === (int) $p['id'] ) {
				return self::output_ctx( $who );
			}
		}
		return null;
	}

	/**
	 * The create itself, shared by the app and the chat's confirmed create: the $0 rules, Territories for a new operator
	 * stub, entitlements, this app's row, the billing estimate. Its CRM lead is only asked for here
	 * (ZEST_Estimate_Lead::queue()): it is made in the background, so the CRM never holds up a save. The caller has checked
	 * the person (signed in, not the shared device). { ok, number, id, local, row_id, message } or { ok: false, error, ask, lines }
	 * (ask 'ask_zero': the error is a question, and the same estimate with zero_ok true is the yes to it).
	 *
	 * The estimate is this app's first: it is saved, with a number of the app's own, before the billing system is asked. When
	 * that takes it, the row gets the billing system's number; when it does not, the estimate stays here (local) and message
	 * says why. Approving it tries again (to_billing()).
	 *
	 * @param array|null $for whose estimate it is, as output_ctx() says it, when that is not the person who makes it, and the lead
	 *                        it is made from: { initials ('' for nobody yet), parenthetical, user_id, lead, contact }. From
	 *                        ZEST_Lead_Stub and for_somebody() only, never from a request.
	 */
	public static function create_core( array $raw, int $uid, ?array $for = null ): array {
		if ( $uid <= 0 || self::is_kiosk_session( $uid ) ) {
			return array( 'ok' => false, 'error' => 'This action is not available on the shared device.' );
		}
		if ( class_exists( 'ZEST_Rights' ) && ! ZEST_Rights::may_make( $uid ) ) {
			return array( 'ok' => false, 'error' => __( 'Your account does not make estimates. Ask an administrator.', 'zorderz' ) );
		}
		$raw = class_exists( 'ZEST_Rights' ) ? ZEST_Rights::with_prices( $raw, $uid ) : $raw;   // for somebody whose screen showed none
		if ( null === $raw ) {
			return array( 'ok' => false, 'error' => __( 'The prices of this estimate are not kept any more, so nothing was saved. Read it again, then create it.', 'zorderz' ) );
		}
		$coded = ZEST_Code_Gate::of_estimate( $raw );
		if ( '' !== $coded ) {
			return array( 'ok' => false, 'error' => $coded );
		}
		// While the billing system does not answer, or where there is none, the Document desk takes the estimate over (ZEST_Away).
		$cust = is_array( $raw['customer'] ?? null ) ? $raw['customer'] : array();
		$away = class_exists( 'ZEST_Away' ) && ZEST_Away::active( $uid, (string) ( $raw['customer_name'] ?? ( $cust['name'] ?? '' ) ), (string) ( $cust['org'] ?? ( $cust['company'] ?? '' ) ) );
		$ask  = ZEST_FreshBooks::is_configured() && ( ! $away || ZEST_Away::answers( $uid ) );

		// The customer who was picked from the billing system's list: their own record fills what the estimate leaves empty.
		$pick = array( 'note' => '', 'add_email' => '' );
		if ( ! isset( $for['lead'] ) && ZEST_FreshBooks::is_configured() ) {
			$pick = ZEST_Picked::settle( $raw, $uid );
			if ( '' !== $pick['error'] ) {
				return array( 'ok' => false, 'error' => $pick['error'] );
			}
			$raw = $pick['raw'];
		}
		// The address is cleaned once, here, so the billing system and this app's row (from which the CRM lead is made) get the
		// same one (a dictated address without its sentence's full stop), or none.
		$email = ZEST_FreshBooks::clean_email( $raw['customer_email'] ?? ( $raw['customer']['email'] ?? '' ) );
		if ( array_key_exists( 'customer_email', $raw ) ) {
			$raw['customer_email'] = $email;
		}
		if ( isset( $raw['customer'] ) && is_array( $raw['customer'] ) && array_key_exists( 'email', $raw['customer'] ) ) {
			$raw['customer']['email'] = $email;
		}
		$is_operator = user_can( $uid, 'zest_create_zero_estimates' ) && ! self::is_admin_tier( $uid );
		if ( $away && '' !== $email && '' === (string) preg_replace( '/\D/', '', (string) ( $raw['billing_cust_id'] ?? '' ) ) ) {
			$raw['billing_cust_id'] = ZEST_Away_Client::for_email( $email );   // a customer whose record is about to get this address, so that there is no second one
		}

		// A size somebody typed into the words goes to its own field where sizes are the team's; a job's one price follows a
		// count that was changed; and an estimate without terms gets the business's usual ones.
		$raw['line_items'] = ZEST_Price_Book_Lines::still_right( ZEST_Sizes::settle( array_values( array_filter( (array) ( $raw['line_items'] ?? array() ), 'is_array' ) ) ) );
		if ( '' === trim( (string) ( $raw['terms'] ?? '' ) ) ) {
			$raw['terms'] = ZEST_Making::usual_terms();
		}

		// A priced (non-operator) estimate requires a valid email to reach the customer.
		$items = $raw['line_items'];
		$bare  = ZEST_Whole_Lines::wordless( $items, array(), ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) );
		if ( '' !== $bare ) {
			return array( 'ok' => false, 'error' => $bare );
		}
		$total = self::compute_doc_total( $items );   // half an hour is half its price

		// Who may save lines at no price (assess_zero_total()).
		$zero = self::assess_zero_total( $items, $uid, array( 'is_operator' => $is_operator || isset( $for['lead'] ), 'path' => 'create', 'zero_ok' => ! empty( $raw['zero_ok'] ) ) );
		if ( empty( $zero['allow'] ) ) {
			return array( 'ok' => false, 'error' => (string) $zero['refuse_message'], 'ask' => ! empty( $zero['ask'] ) ? 'ask_zero' : '', 'lines' => (array) ( $zero['lines'] ?? array() ) );
		}

		// A new operator stub asks Territories who gets it (guarded: without Territories nothing changes). The
		// answer is worked out here on the server, never taken from the browser.
		$ctx   = is_array( $for ) ? $for : self::output_ctx( $uid );
		$route = null;
		if ( null === $for && $is_operator && $total <= 0 && class_exists( 'ZEST_Territories' ) ) {
			$route = ZEST_Territories::route( $raw, (string) $ctx['initials'] );
			$ctx   = ZEST_Territories::out_ctx( $route, $ctx );
		}
		// The line that says where the job is: the town, and who sells it. Whoever only types an estimate in is not named.
		$given             = $route && 'live' === ( $route['mode'] ?? '' ) && (int) ( $route['user_id'] ?? 0 ) > 0;
		$raw['line_items'] = $items = ZEST_Making::complete_location( $items, (string) ( $raw['customer']['city'] ?? ( $raw['customer_city'] ?? '' ) ), $is_operator && null === $for && ! $given ? '' : (string) $ctx['initials'], $given );

		$grants = array();
		$unread = false;
		if ( ZEST_FreshBooks::is_configured() ) {
			// Billing connected: a priced estimate needs an email to deliver (and what else the business asks for), and we create through the provider.
			$missing = $total > 0 ? ZEST_Making::missing( $email, (string) ( $raw['customer']['phone'] ?? ( $raw['customer_phone'] ?? '' ) ) ) : '';
			if ( '' !== $missing ) {
				return array( 'ok' => false, 'error' => $missing );
			}
			// an entitlement the customer earned with an earlier purchase (the price book's rules), reserved first
			$cid = preg_replace( '/\D/', '', (string) ( $raw['billing_cust_id'] ?? ( $raw['customer']['client_id'] ?? '' ) ) );
			if ( ! $is_operator && '' !== $cid && class_exists( 'ZEST_Price_Book_Lines' ) ) {
				$lines  = $items;
				$grants = ZEST_Price_Book_Lines::apply_entitlements( $lines, $cid, '', static function ( $client, $days ) use ( $away, $ask, &$unread ) {
					if ( $away ) {
						return ZEST_Away::invoices_of( (string) $client, (int) $days, $ask, $unread );
					}
					$c = ZEST_FreshBooks::client();
					return ( $c && method_exists( $c, 'get_client_invoices' ) ) ? (array) $c->get_client_invoices( $client, (int) $days ) : array();
				} );
				$raw['line_items']      = $lines;
				$raw['billing_cust_id'] = $cid;
			}
		}
		if ( ( $away || ZEST_FreshBooks::is_configured() ) && class_exists( 'ZEST_Warranty_Note' ) ) {
			$raw['notes'] = ZEST_Warranty_Note::add( (string) ( $raw['notes'] ?? '' ), (array) ( $raw['line_items'] ?? array() ) );
		}

		$raw['line_items'] = ZEST_Chat_Lines::settled( (array) ( $raw['line_items'] ?? array() ) );   // rounded as the business rounds: this app's row, its paper, and the billing system say the same
		$raw['line_items'] = ZEST_Chat_Lines::with_house( (array) $raw['line_items'] );   // the lines the business puts on each paper: on the row as well
		if ( class_exists( 'ZEST_Tax' ) ) {
			$raw['line_items'] = ZEST_Tax::stamp( (array) ( $raw['line_items'] ?? array() ) );   // the tax each line carries, for the row and the billing system alike
		}

		// This app's row first (source of truth for "my estimates"). A routed stub's provenance line and salesperson column
		// name the person Territories routed it to; created_by stays the operator who typed it.
		// With its number, and noted on the reading it is made from: a request that ends here leaves all of it or nothing.
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		$eid = self::store_row( $raw, array( 'id' => '', 'number' => '' ), $uid, $ctx );
		if ( $eid <= 0 ) {
			$wpdb->query( 'ROLLBACK' );
			if ( class_exists( 'ZEST_Price_Book_Lines' ) ) {
				ZEST_Price_Book_Lines::release( $grants );
			}
			return array( 'ok' => false, 'error' => __( 'The estimate could not be saved just now, and nothing was sent. Try again in a minute.', 'zorderz' ) );
		}
		ZEST_Own_Lines::got( $eid );
		ZEST_Readings::has_row( (int) ( $raw['reading'] ?? 0 ), $uid, $eid );
		$desk    = $away ? ZEST_Away::begin( $eid, $uid ) : '';   // the desk's number, from the first moment; '' goes the usual way
		$res     = array( 'id' => '', 'number' => '' !== $desk ? $desk : self::local_number( $eid ) );
		$message = '';
		$wpdb->query( 'COMMIT' );
		$lock = self::hold( $eid );   // whoever opens it in the list this very moment and approves it does not send it there too
		if ( '' !== $desk && ! $ask ) {
			$message = ZEST_Away::take( $eid, $uid, false );
		} elseif ( ZEST_FreshBooks::is_configured() ) {
			$made = ZEST_FreshBooks::create_estimate( $raw, $ctx + array( 'mark' => $res['number'], 'lines_stand' => true ) + ( '' !== $desk ? array( 'wait' => ZEST_Away::ASK_S ) : array() ) );
			if ( ! empty( $made['ok'] ) ) {
				$res = array( 'id' => (string) $made['id'], 'number' => (string) $made['number'] );
				if ( self::is_there( $eid, $made, (string) ( $raw['reference'] ?? '' ) ) && '' !== $desk ) {
					ZEST_Away::over( $eid );
				}
				ZEST_Picked::afterwards( (string) $made['client_id'], $pick['add_email'], $eid, $uid );
			} elseif ( '' !== $desk && ZEST_Away::may_take( (string) $made['code'] ) ) {
				ZEST_Away::silent();
				$message = ZEST_Away::take( $eid, $uid, 'unclear' === $made['code'] );
			} else {
				if ( '' !== $desk ) {
					ZEST_Away::over( $eid );
				}
				$message = self::kept_words( $res['number'], (string) $made['error'] );
				error_log( 'Zorderz Estimates: estimate row ' . $eid . ' is kept here, not in the billing system (' . $made['code'] . ').' );   // sentinel:allow the words "billing system (" in a log line, no call
			}
		}
		self::let_go( $lock );
		if ( '' !== $desk && '' === $res['id'] ) {
			ZEST_Picked::afterwards( (string) preg_replace( '/\D/', '', (string) ( $raw['billing_cust_id'] ?? '' ) ), $pick['add_email'], $eid, $uid );
			ZEST_Returning_Client::later( $eid, ZEST_FreshBooks::client_fields( $raw, (array) ( $raw['customer'] ?? array() ) ), $uid );
			$res['number'] = (string) ( ZEST_Access::row( $eid )['billing_doc_num'] ?? $res['number'] );
		}
		if ( $grants && class_exists( 'ZEST_Price_Book_Lines' ) ) {
			ZEST_Price_Book_Lines::confirm( $grants, 'est:' . ( '' !== $res['id'] ? $res['id'] : $res['number'] ) );
		}
		self::after_save( $eid, $raw, (string) $res['number'], $uid );
		if ( $route ) {
			ZEST_Territories::after_save( $route, (string) $res['number'], (string) $ctx['initials'], (string) ( $raw['customer']['zip'] ?? ( $raw['customer_zip'] ?? '' ) ), $uid );
		}

		if ( $unread ) {
			$pick['note'] = trim( $pick['note'] . ' ' . ZEST_Away::unread_words() );
		}

		// Its lead in the CRM, where the business wants one: only noted down here, made in the background.
		ZEST_Estimate_Lead::queue( $eid, (string) $res['number'], (string) $res['id'] );
		if ( '' !== $desk ) {
			ZEST_Away::whole( $eid );
		}

		if ( function_exists( 'zest_usage' ) ) {
			zest_usage( 'estimate_created', $eid );
		}
		return array( 'ok' => true, 'number' => (string) $res['number'], 'id' => (string) $res['id'], 'local' => '' === (string) $res['id'], 'row_id' => $eid ) + ( '' !== $message ? array( 'message' => $message ) : array() ) + ( '' !== $pick['note'] ? array( 'note' => $pick['note'] ) : array() );
	}

	/**
	 * What follows a save, for one whose request ended before it came to it (ZEST_Away::tend()): its CRM lead, its reference in
	 * the billing system, its Project, its photos. Each knows what is there already. $noted is called once the lead is asked
	 * for: the rest is tried once.
	 */
	public static function finish_save( int $eid, int $uid, callable $noted ): void {
		$row = ZEST_Access::row( $eid );
		if ( null === $row || 'void' === (string) $row['status'] ) {
			$noted();
			return;
		}
		ZEST_Estimate_Lead::queue( $eid, (string) $row['billing_doc_num'], (string) $row['billing_doc_id'] );
		$noted();
		$bill = (string) $row['billing_doc_id'];
		$doc  = '' !== $bill ? ZEST_Billing_Doc::read( 'estimate', $bill ) : null;
		if ( is_array( $doc ) && ! isset( $doc['_away'] ) && ZEST_Docs_Gate::is_temp_number( trim( (string) ( $doc['po_number'] ?? '' ) ) ) ) {
			ZEST_FreshBooks::own_reference( array( 'ok' => true, 'id' => $bill, 'date' => (string) ( $doc['create_date'] ?? '' ) ), (string) $row['reference'] );
		}
		self::after_save( $eid, array( 'image_urls' => ZEST_Readings::photos_of( $eid, $uid ), 'input_text' => (string) ( $row['input_text'] ?? '' ), 'customer' => self::row_customer( $row ) ), (string) $row['billing_doc_num'], $uid );
	}

	/** The estimates this request brings to the billing system, or to the desk, at this moment: row id => the lock's name. */
	private static $held = array();

	/**
	 * One request at a time brings an estimate to the billing system or hands it to the desk, or it would be there twice. The
	 * lock's name; '' when this request has it already, or the database has no such locks; null: another one is at it.
	 */
	public static function hold( int $row_id ): ?string {
		global $wpdb;
		if ( isset( self::$held[ $row_id ] ) ) {
			return '';
		}
		$lock = 'zest_to_billing_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $row_id );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( null !== $got && '0' === (string) $got ) {
			return null;
		}
		if ( '1' !== (string) $got ) {
			return '';
		}
		self::$held[ $row_id ] = $lock;
		return $lock;
	}

	public static function let_go( ?string $lock ): void {
		global $wpdb;
		$row_id = array_search( $lock, self::$held, true );
		if ( null !== $lock && '' !== $lock && false !== $row_id ) {
			unset( self::$held[ $row_id ] );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** An estimate that is only here, in one sentence for the person who made it or approved it. */
	private static function kept_words( string $number, string $why ): string {
		/* translators: 1: the estimate's number in this app, 2: a sentence that says why */
		return sprintf( __( 'Estimate #%1$s is saved here, but it is not in the billing system. %2$s Approve the estimate to try again.', 'zorderz' ), $number, $why );
	}

	/** The billing system has this estimate now: its number, its id and its customer's go on the row. false: that could not be noted. */
	private static function is_there( int $row_id, array $made, string $reference ): bool {
		global $wpdb;
		$noted = $wpdb->update( ZEST_DB::estimates_table(), array(
			'billing_doc_id'  => substr( (string) $made['id'], 0, 50 ),
			'billing_doc_num' => substr( (string) $made['number'], 0, 50 ),
			'billing_cust_id' => substr( (string) $made['client_id'], 0, 50 ),
		), array( 'id' => $row_id ) );
		// It is there from now on, however long ago its row was made here.
		ZEST_Last_Word::heard( array( (string) $made['id'] => array( 'amount' => $made['total'] ?? null ) ), time(), 0 );
		if ( false === $noted ) {
			error_log( 'Zorderz Estimates: estimate row ' . $row_id . ' is in the billing system, and that could not be noted here.' );
			return false;   // it keeps the app's number in its reference field, by which it is found again
		}
		ZEST_FreshBooks::own_reference( $made, $reference );
		return true;
	}

	/**
	 * An estimate that goes to the billing system now, each of its prices as it is: what is approved is what stands on the screen,
	 * also on one from before the business rounded its prices, or before this app rounded them on the screen.
	 */
	private static function prices_stand( array $row ): array {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$open  = is_array( $items ) && ZEST_Chat_Lines::rounds() ? array_filter( $items, static function ( $l ) { return is_array( $l ) && is_numeric( $l['unit_price'] ?? null ) && empty( $l['price_stands'] ); } ) : array();
		if ( ! $open ) {
			return $row;
		}
		foreach ( array_keys( $open ) as $i ) {
			$items[ $i ]['price_stands'] = true;
		}
		global $wpdb;
		$row['items_json'] = (string) wp_json_encode( $items );
		$wpdb->update( ZEST_DB::estimates_table(), array( 'items_json' => $row['items_json'] ), array( 'id' => (int) $row['id'] ) );
		return $row;
	}

	/**
	 * An estimate that is only in this app (the billing system did not take it when it was made, or was not connected then):
	 * tried again, first looked for by the number it carries, so that one whose answer was lost is not made twice. The row
	 * as it is now, and what to tell the person ('' when there was nothing to do). look: it was not sent there, because its lines
	 * are others now (ZEST_Own_Lines), and the person looks at it first.
	 *
	 * @return array{ row:array, message:string, look?:bool }
	 */
	public static function to_billing( array $row, int $uid ): array {
		$same = array( 'row' => $row, 'message' => '' );
		$num  = (string) ( $row['billing_doc_num'] ?? '' );
		if ( '' !== (string) ( $row['billing_doc_id'] ?? '' ) || '' === $num || 'estimate' !== (string) ( $row['doc_type'] ?? 'estimate' ) || 'void' === (string) ( $row['status'] ?? '' )
			|| ZEST_Access::is_pv_test( $row ) || ! ZEST_FreshBooks::is_configured() || (int) ( $row['converted_invoice_id'] ?? 0 ) > 0 || ( class_exists( 'ZEST_Away' ) && ZEST_Away::stands_for( $row ) ) ) {
			return $same;   // (a document of the desk stands for it: it goes there by itself; one this site has invoiced is not billed there once more)
		}
		$id   = (int) $row['id'];
		$lock = self::hold( $id );
		if ( null === $lock ) {
			return $same;   // another press is at it
		}
		try {
			$now = ZEST_Access::row( $id );
			if ( ! is_array( $now ) || '' !== (string) ( $now['billing_doc_id'] ?? '' ) || ( class_exists( 'ZEST_Away' ) && ZEST_Away::stands_for( $now ) ) ) {
				return array( 'row' => is_array( $now ) ? $now : $row, 'message' => '' );
			}
			$own = ZEST_Own_Lines::before_it_goes( $now, $uid );
			$now = $own['row'];
			if ( $own['look'] ) {
				return array( 'row' => $now, 'message' => $own['said'], 'look' => true );
			}
			$now  = self::prices_stand( $now );
			$away = class_exists( 'ZEST_Away' ) && ZEST_Away::active( $uid, (string) ( $now['customer_name'] ?? '' ), (string) ( $now['customer_org'] ?? '' ) );
			if ( $away && ! ZEST_Away::answers( $uid ) ) {
				$said = ZEST_Away::take( $id, $uid, true );
				return array( 'row' => ZEST_Access::row( $id ) ?: $now, 'message' => $said );
			}
			$items = json_decode( (string) ( $now['items_json'] ?? '' ), true );
			$made  = ZEST_FreshBooks::create_estimate( array(
				'customer'        => self::row_customer( $now ),
				'billing_cust_id' => (string) ( $now['billing_cust_id'] ?? '' ),
				'line_items'      => is_array( $items ) ? $items : array(),
				'notes'           => (string) ( $now['notes'] ?? '' ),
				'terms'           => (string) ( $now['terms'] ?? '' ),
				'reference'       => (string) ( $now['reference'] ?? '' ),
				'seal_hold'       => (string) ( $now['seal_hold'] ?? '' ),
			), array( 'initials' => (string) ( $now['salesperson'] ?? '' ), 'parenthetical' => '', 'user_id' => $uid, 'mark' => $num, 'again' => true, 'lines_stand' => true ) + ( $away ? array( 'wait' => ZEST_Away::ASK_S ) : array() ) );
			if ( $away && empty( $made['ok'] ) && ZEST_Away::may_take( (string) $made['code'] ) ) {
				ZEST_Away::silent();
				$said = ZEST_Away::take( $id, $uid, true );
				return array( 'row' => ZEST_Access::row( $id ) ?: $now, 'message' => $said );
			}
			if ( empty( $made['ok'] ) ) {
				return array( 'row' => $now, 'message' => self::kept_words( $num, (string) $made['error'] ) );
			}
			self::is_there( $id, $made, (string) ( $now['reference'] ?? '' ) );
			$there = ZEST_Access::row( $id );
			/* translators: 1: the number an estimate had in this app, 2: its number in the billing system */
			return array( 'row' => is_array( $there ) ? $there : $now, 'message' => sprintf( __( 'Estimate #%1$s is in the billing system now, as #%2$s.', 'zorderz' ), $num, (string) $made['number'] ) );
		} finally {
			self::let_go( $lock );
		}
	}

	/**
	 * Update an existing estimate. Two-phase: with NO confirm_hash it returns
	 * a preview + a content hash and writes nothing; WITH a confirm_hash + the echoed doc it
	 * re-verifies and writes once. Nonce + login guarded (guard()), kiosk-refused server-side.
	 */
	public static function ajax_update(): void {
		$uid = self::guard();
		if ( self::is_kiosk_session( $uid ) ) {
			wp_send_json_error( array( 'message' => 'This action is not available on the shared device.' ), 403 );
		}
		$args = array(
			'estimate_number' => isset( $_POST['estimate_number'] ) ? sanitize_text_field( wp_unslash( $_POST['estimate_number'] ) ) : '',
			'estimate_id'     => isset( $_POST['estimate_id'] ) ? (int) $_POST['estimate_id'] : 0,
			'instruction'     => isset( $_POST['instruction'] ) ? sanitize_textarea_field( wp_unslash( $_POST['instruction'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard() above
			'image_urls'      => isset( $_POST['images'] ) ? array_map( 'esc_url_raw', (array) wp_unslash( $_POST['images'] ) ) : array(),
			'confirm_hash'    => isset( $_POST['confirm_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm_hash'] ) ) : '',
			'doc'             => isset( $_POST['doc'] ) ? json_decode( wp_unslash( $_POST['doc'] ), true ) : null,
		);
		if ( '' === $args['confirm_hash'] ) {
			$res = self::compute_update_preview( $args, $uid );
		} else {
			// A change that was read in the background is made once, however often the button's request arrives.
			$job = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard() above
			$got = ZEST_Readings::claim( $job, $uid );
			if ( 'busy' === $got['state'] ) {
				wp_send_json_error( array( 'code' => 'busy', 'message' => __( 'It is being saved.', 'zorderz' ) ) );
			}
			if ( 'made' === $got['state'] ) {
				$was = ZEST_Access::row( $got['row'], $uid );
				wp_send_json_success( array( 'ok' => true, 'updated' => true, 'row_id' => $got['row'], 'number' => (string) ( $was['billing_doc_num'] ?? '' ), 'again' => true ) );
			}
			$res = self::commit_update( $args, $uid );
			if ( empty( $res['ok'] ) ) {
				ZEST_Readings::back( $job, $uid );
			} else {
				ZEST_Readings::made( $job, $uid, (int) $res['row_id'] );
				if ( function_exists( 'zest_usage' ) ) {
					zest_usage( 'estimate_edited', (int) $res['row_id'] );
				}
			}
		}
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['error'] ?? 'Update failed.' ) );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Open estimates: the admin tier sees all, anyone else their own and those sent to them to follow up. Each row
	 * carries its follow-up (ZEST_Lists).
	 */
	public static function ajax_list_open(): void {
		$uid = self::guard( true );
		wp_send_json_success( ZEST_Lists::reply( $uid, 'open' ) );
	}

	public static function ajax_history(): void {
		$uid = self::guard( true );
		wp_send_json_success( ZEST_Lists::reply( $uid, 'history' ) );
	}

	/**
	 * One estimate's full detail (line items + customer + CRM ids), for the
	 * cross-app Jobs handoff bridge. Ownership-scoped: an admin tier may read any
	 * estimate; anyone else only their own (created_by or provenance-initials), so
	 * the id parameter is not an IDOR. Shapes the payload the bridge expects
	 * (parseItems() reads line_items; submit() reads customer_name + ns_*).
	 */
	public static function ajax_detail(): void {
		$uid = self::guard();
		$id  = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) )
			: ( isset( $_POST['estimate_id'] ) ? absint( wp_unslash( $_POST['estimate_id'] ) ) : 0 );
		if ( ! $id ) {
			wp_send_json_error( array( 'message' => 'Missing estimate id.' ), 400 );
		}
		$row = ZEST_Access::row( $id, $uid );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => 'Estimate not found.' ), 404 );
		}
		if ( ! self::is_admin_tier( $uid ) && ! self::owns_row( $row, $uid ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		if ( ZEST_Access::is_pv_test( $row ) ) {   // never handed to another app as an estimate of a customer's
			wp_send_json_error( array( 'code' => 'pv_test', 'message' => ZEST_PV_Test::words( 'fixed' ) ), 403 );
		}
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		if ( class_exists( 'ZEST_Rights' ) && empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			$items = ZEST_Rights::without_prices( is_array( $items ) ? $items : array() );
		}
		wp_send_json_success( array(
			'id'              => (int) $row['id'],
			'customer_name'   => (string) $row['customer_name'],
			'has_address'     => '' !== trim( (string) ( $row['customer_street'] ?? '' ) . (string) ( $row['customer_city'] ?? '' ) ),   // Jobs asks for it when it is not there
			'estimate_number' => (string) $row['billing_doc_num'],
			'fb_estimate_num' => (string) $row['billing_doc_num'],
			'ns_lead_id'      => (string) $row['crm_lead_id'],
			'ns_contact_id'   => (string) $row['crm_contact_id'],
			'line_items'      => is_array( $items ) ? array_values( $items ) : array(),
		) );
	}

	/** Assignable people from ZDZ_Party (active, emailable) — never a local roster. */
	public static function ajax_assignables(): void {
		$uid = self::guard();
		if ( ! self::is_admin_tier( $uid ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		wp_send_json_success( array( 'people' => self::assignable_people() ) );
	}

	public static function ajax_lead_to_stub(): void {
		$uid = self::guard();
		if ( ! self::is_admin_tier( $uid ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		// The person is picked from a list: a press without one is asked again, never taken as "nobody".
		$who = isset( $_POST['assignee_id'] ) ? absint( wp_unslash( $_POST['assignee_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it
		$res = $who > 0
			? self::create_stub_from_lead( isset( $_POST['lead_id'] ) ? (string) absint( wp_unslash( $_POST['lead_id'] ) ) : '', (string) $who, $uid, true ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it
			: array( 'ok' => false, 'error' => __( 'Pick who gets this lead.', 'zorderz' ) );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		wp_send_json_success( $res + array( 'estimate_num' => $res['number'] ) );
	}

	public static function ajax_attach_email(): void {
		$uid = self::guard();
		$res = self::attach_email(
			isset( $_POST['estimate_number'] ) ? sanitize_text_field( wp_unslash( $_POST['estimate_number'] ) ) : '',
			ZEST_FreshBooks::clean_email( $_POST['email'] ?? '' ),
			$uid
		);
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		wp_send_json_success( $res );
	}

	/* ---- shared cores (used by AJAX + the chat bridge) ---- */

	/** Active, emailable parties as assignees. Row shape: { id, name, initials }. */
	public static function assignable_people(): array {
		if ( ! class_exists( 'ZDZ_Party' ) || ! method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) ZDZ_Party::selectable_people() as $p ) {
			$out[] = array(
				'id'       => (int) ( $p['id'] ?? 0 ),
				'name'     => (string) ( $p['name'] ?? '' ),
				'initials' => strtoupper( (string) ( $p['shown'] ?? $p['initials'] ?? '' ) ),
			);
		}
		return $out;
	}

	/** Resolve a spoken assignee (id | code | name) to a party, unique-only. */
	private static function resolve_assignee( string $spoken ): ?array {
		$spoken = trim( $spoken );
		if ( '' === $spoken ) {
			return null;
		}
		$people = self::assignable_people();
		if ( ctype_digit( $spoken ) ) {
			foreach ( $people as $p ) {
				if ( (int) $p['id'] === (int) $spoken ) {
					return $p;
				}
			}
		}
		$up = strtoupper( $spoken );
		$by_code = array_values( array_filter( $people, fn( $p ) => $p['initials'] === $up ) );
		if ( 1 === count( $by_code ) ) {
			return $by_code[0];
		}
		$lc = strtolower( $spoken );
		$by_name = array_values( array_filter( $people, fn( $p ) => strtolower( $p['name'] ) === $lc || stripos( $p['name'], $spoken ) === 0 ) );
		return 1 === count( $by_name ) ? $by_name[0] : null;
	}

	/**
	 * Whom words name as an estimate's salesperson: "me", a code, or a name; "unassigned" is nobody, on purpose.
	 *
	 * @return array{ person:?array, ask:string } ask: the question back, when nobody is meant for sure
	 */
	public static function person_named( string $words, int $asker ): array {
		$words = trim( $words );
		if ( in_array( strtolower( $words ), array( 'unassigned', 'none', 'nobody', 'no one', 'nobody yet' ), true ) ) {
			return array( 'person' => null, 'ask' => '' );
		}
		$who = self::resolve_assignee( preg_match( '/^(?:me|myself|i)$/i', $words ) ? (string) $asker : $words );
		if ( null !== $who && '' !== $who['initials'] ) {
			return array( 'person' => $who, 'ask' => '' );
		}
		$names = array_column( array_filter( self::assignable_people(), static function ( $p ) {
			return '' !== $p['initials'];
		} ), 'name' );
		/* translators: %s: people's names */
		return array( 'person' => null, 'ask' => sprintf( __( 'Who gets it? One of these: %s.', 'zorderz' ), implode( ', ', array_slice( $names, 0, 12 ) ) ) );
	}

	/**
	 * An estimate without prices for a lead of the CRM (ZEST_Lead_Stub), for one person: their id, code, or name, "me", or
	 * "unassigned". $lead: words that name one of the newest open leads, or with $by_id its id in the CRM. The caller has
	 * checked that this is the admin tier.
	 */
	public static function create_stub_from_lead( string $lead, string $assignee, int $acting_uid, bool $by_id = false ): array {
		if ( class_exists( 'ZEST_Rights' ) && ! ZEST_Rights::may_make( $acting_uid ) ) {
			return array( 'ok' => false, 'error' => __( 'Your account does not make estimates. Ask an administrator.', 'zorderz' ) );
		}
		if ( $acting_uid <= 0 || self::is_kiosk_session( $acting_uid ) ) {
			return array( 'ok' => false, 'error' => 'This action is not available on the shared device.' );
		}
		$the = $by_id ? array( 'ok' => true, 'id' => $lead ) : ZEST_Lead_Stub::find( $lead );
		if ( empty( $the['ok'] ) ) {
			return $the;
		}
		$who = self::person_named( $assignee, $acting_uid );
		return '' !== $who['ask'] ? array( 'ok' => false, 'code' => 'which_person', 'error' => $who['ask'] ) : ZEST_Lead_Stub::make( (string) $the['id'], $who['person'], $acting_uid );
	}

	/** Attach an email to an owned estimate so it becomes sendable. */
	public static function attach_email( string $estimate_number, string $email, int $uid ): array {
		if ( '' === $email ) {
			return array( 'ok' => false, 'error' => 'Provide a valid email.' );
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE billing_doc_num = %s' . ZEST_Access::real_sql(), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()); real_sql() one of two fixed texts: a test estimate's address is its administrator's and stays so
			$estimate_number
		), ARRAY_A );
		if ( ! $row ) {
			return array( 'ok' => false, 'error' => 'Estimate not found.' );
		}
		if ( ! self::is_admin_tier( $uid ) && ! self::owns_row( $row, $uid ) ) {
			return array( 'ok' => false, 'error' => 'You can only edit your own estimates.' );
		}
		$r = ZEST_Sheet_Customer::save( $row, $uid, array( 'email' => $email ), true );   // on the customer's record in the billing system too
		if ( empty( $r['ok'] ) && 'same' !== $r['code'] ) {
			return array( 'ok' => false, 'error' => $r['message'] );
		}
		return array( 'ok' => true, 'number' => $estimate_number, 'email' => $email, 'message' => $r['message'] );
	}

	/* ---- update path — shared by AJAX + the chat bridge ---- */

	/**
	 * The first step of an update: its preview. Loads the owned row, reads the lines as they are,
	 * runs apply_modification (lock + conflict + vision), runs the guards, and returns a
	 * preview doc + a content hash. Writes nothing.
	 *
	 * @return array{ ok:bool, preview:array, confirm_verb:string, confirm_hash:string, warnings:array, needs_review:bool, error:string }
	 */
	public static function compute_update_preview( array $args, int $uid ): array {
		$out = array( 'ok' => false, 'error' => '' );
		$row = self::load_owned_row( $args, $uid );
		if ( is_string( $row ) ) {
			$out['error'] = $row;
			return $out;
		}
		if ( empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			$out['error'] = __( 'Prices are hidden from you, and this change would show them. Change the lines on the estimate itself.', 'zorderz' );
			return $out;
		}
		$photos = ZEST_Estimate_Photos::to_read( (array) ( $args['image_urls'] ?? array() ), $uid );
		if ( null === $photos ) {
			$out['error'] = ZEST_Estimate_Photos::not_theirs();
			return $out;
		}
		$row   = ZEST_Own_Lines::as_on_paper( $row );
		$prior = self::read_prior( $row );
		if ( null === $prior ) {
			$out['error'] = __( 'The billing system could not be read just now, so nothing was changed. Try again in a minute.', 'zorderz' );
			return $out;
		}
		$no = (string) ( $prior['gone'] ?? '' );
		$no = '' === $no && isset( $prior['doc'] ) ? ZEST_Lost_Answer::settle( 'estimate', $prior['doc'], $uid ) : $no;   // the change before this one got no answer, and is there: asked for again, it would be there twice
		if ( '' !== $no ) {
			$out['error'] = $no;
			return $out;
		}
		$ctx   = self::output_ctx( $uid );
		$ctx['zip'] = (string) ( $row['customer_zip'] ?? '' );
		if ( class_exists( 'ZEST_Sealed' ) ) {   // a gate code in the words goes with this estimate's others, never to the reader
			$args['instruction'] = ZEST_Sealed::cut( (string) $args['instruction'], array( 'estimate', (string) (int) $row['id'] ) );
		}
		$mod   = self::engine()->apply_modification( $prior['items'], (string) $args['instruction'], $ctx, $photos );
		if ( empty( $mod['ok'] ) ) {
			$out['error'] = $mod['error'] ?: 'Could not compute the update.';
			return $out;
		}
		$mine              = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$shown             = array_filter( array_column( array_filter( (array) $prior['items'], 'is_array' ), 'notes' ) );   // the reader saw the notes for the team, so one that is gone was taken off
		$mod['line_items'] = ZEST_Sizes::keep( (array) $mod['line_items'], is_array( $mine ) ? $mine : array(), $shown ? array( 'dimensions', 'side' ) : ZEST_Sizes::TEAM );   // the team's part of a line, which the billing system does not hold
		$was   = class_exists( 'Zdz_Doc_Preservation' ) ? Zdz_Doc_Preservation::normalize_provider_items( $prior['items'] ) : $prior['items'];
		$asked             = (array) $mod['line_items'];
		$mod['line_items'] = ZEST_Chat_Lines::house_prices( $asked, $was );   // rounded before anybody is shown them, and never what nobody spoke of
		$rounded           = ZEST_Chat_Lines::rounds() ? ZEST_Rounded::said( $asked, $mod['line_items'] ) : array();
		$right = class_exists( 'ZEST_Rights' ) ? ZEST_Rights::refuses( $was, (array) $mod['line_items'], $uid ) : '';
		$mod['line_items'] = self::with_house( $row, (array) $mod['line_items'], $was );   // before anybody is shown them: the row, the card, and the paper have the same lines
		$right = '' === $right && ZEST_Whole_Lines::names_gone( $mod['line_items'], $was ) ? ZEST_Whole_Lines::names_gone_words() : $right;
		$right = '' === $right ? ZEST_Whole_Lines::wordless( $mod['line_items'], $was ) : $right;
		if ( '' !== $right ) {
			$out['error'] = $right;
			return $out;
		}
		$doc   = self::build_update_doc( $row, $mod, $uid );
		if ( '' !== $prior['base'] ) {
			$doc['base'] = $prior['base'];   // what it was worked out on: a change made there meanwhile is never written over
		}
		$guard = self::run_update_guards( $row, $doc, $uid );
		if ( ! empty( $guard['refuse'] ) ) {
			$out['error'] = $guard['message'];
			return $out;
		}
		$out['ok']           = true;
		$out['preview']      = $doc;
		$out['confirm_verb'] = 'estimate.modify';
		$out['confirm_hash'] = self::canonical_doc_hash( $doc );
		$out['warnings']     = (array) ( $mod['warnings'] ?? array() );
		$out['needs_review'] = ! empty( $mod['needs_review'] );
		$out['id']           = (int) $row['id'];
		$out['number']       = (string) $row['billing_doc_num'];
		$out['was']          = array( 'lines' => array_values( $was ), 'total' => self::compute_doc_total( $was ) );
		$out['total']        = self::compute_doc_total( (array) $doc['line_items'] );
		$out['also']         = ZEST_Chat_Lines::also( ZEST_Sizes::keep( $was, is_array( $mine ) ? $mine : array(), array( 'notes' ) ), (array) $doc['line_items'] );
		$out['said']         = array_merge( ZEST_Line_Edits::summary( ZEST_Line_Edits::changed( $was, (array) $doc['line_items'] ) ), $out['also'] );   // what is different, one sentence each
		$out['rounded']      = $rounded;   // which price is another one than was asked for, and why: no warning, for nobody has to look at it
		$out['tax']          = self::taxes_after( (array) $doc['line_items'], isset( $prior['doc'] ) ? $prior['doc']['lines'] : null );
		return $out;
	}

	/**
	 * The second step: write the update. The confirmed doc comes back with its hash; the write
	 * is refused unless the doc still hashes to the confirm_hash. The row is re-loaded fresh, the
	 * guards re-run server-side, then the write executes once (provider when configured +
	 * a billing id exists, else local). Idempotent on retry (subtractive write).
	 *
	 * @return array{ ok:bool, number:string, id:string, updated:bool, error:string }
	 */
	public static function commit_update( array $args, int $uid ): array {
		$out = array( 'ok' => false, 'error' => '' );
		$doc = is_array( $args['doc'] ?? null ) ? $args['doc'] : null;
		if ( ! is_array( $doc ) ) {
			$out['error'] = 'Missing the confirmed document.';
			return $out;
		}
		// Content-hash approval: the doc to be written must match what was previewed.
		if ( ! hash_equals( (string) $args['confirm_hash'], self::canonical_doc_hash( $doc ) ) ) {
			$out['error'] = 'This confirmation no longer matches the previewed estimate. Review and confirm again.';
			return $out;
		}
		$row = self::load_owned_row( $args, $uid );
		if ( is_string( $row ) ) {
			$out['error'] = $row;
			return $out;
		}
		$coded = ZEST_Code_Gate::of_change( $doc, $row );
		if ( '' !== $coded ) {
			$out['error'] = $coded;
			return $out;
		}
		// Re-verify the guards server-side (defense in depth; the model is never trusted).
		$guard = self::run_update_guards( $row, $doc, $uid );
		if ( ! empty( $guard['refuse'] ) ) {
			$out['error'] = $guard['message'];
			return $out;
		}

		if ( class_exists( 'ZEST_Rights' ) && ! ZEST_Rights::all( $uid ) ) {   // asked again: what comes back from a screen was only shown there
			$prior = self::read_prior( $row );
			$had   = null === $prior ? array() : self::plain_lines( $prior['items'] );
			$right = null === $prior ? __( 'The billing system could not be read just now, so nothing was changed. Try again in a minute.', 'zorderz' )
				: ZEST_Rights::refuses( $had, class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::without_put_on( (array) ( $doc['line_items'] ?? array() ), $had, self::may_come( $row, $had ), ! empty( $row['house_lines'] ) ) : (array) ( $doc['line_items'] ?? array() ), $uid );   // (a line of the business's own that comes with the change is not theirs)
			if ( '' !== $right ) {
				$out['error'] = $right;
				return $out;
			}
		}

		$number = (string) $row['billing_doc_num'];
		$id     = (string) $row['billing_doc_id'];
		$base   = (string) ( $doc['base'] ?? '' );
		if ( '' !== $base && ( '' === $id || ! ZEST_FreshBooks::is_configured() ) && ! hash_equals( self::base_here( $row ), $base ) ) {   // (what the billing system has is compared where it is written)
			$out['error'] = __( 'This estimate changed since the change was worked out, so nothing was written. Ask for the change again.', 'zorderz' );
			return $out;
		}
		$batch = bin2hex( random_bytes( 16 ) );   // the change's own name in the history
		$was   = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		if ( ZEST_FreshBooks::is_configured() && '' !== $id ) {
			$res = ZEST_FreshBooks::update_estimate( $id, $doc, self::output_ctx( $uid ) + array( 'base' => (string) ( $doc['base'] ?? '' ), 'was_notes' => (string) ( $row['notes'] ?? '' ), 'batch' => $batch ) );
			$was = $res['was'] ?? array();
			if ( ! empty( $res['unsure'] ) ) {
				ZEST_Changes::keep( $row, ZEST_Changes::of( $row, $was, $doc ), $uid, '', $batch, 'unsure' );
			}
			if ( empty( $res['ok'] ) ) {
				$out['error'] = $res['error'] ?: 'Billing update failed.';
				return $out;
			}
			$said   = ZEST_Line_Taxes::said( (string) ( $res['tax'] ?? '' ), (string) ( $res['number'] ?: $number ) );
			$number = $res['number'] ?: $number;
			$id     = $res['id'] ?: $id;
		}
		// Always mirror the change locally (subtractive) so the console reflects it.
		$local = self::store_update( (int) $row['id'], $doc, $uid, $row, isset( $res['lines'] ) ? (array) $res['lines'] : null );
		if ( empty( $local['ok'] ) ) {
			$out['error'] = $local['error'] ?: 'Local update failed.';
			return $out;
		}
		if ( isset( $res['found'] ) ) {
			ZEST_Billing_View::landed( 'estimate', $res['found'], $uid, $res['batch'], array( 'lines', 'notes' ) );   // with what somebody else changed there since
		} else {
			$log = ZEST_Changes::of( $row, is_array( $was ) ? $was : array(), $doc );
			if ( '' !== ZEST_Changes::keep( $row, $log, $uid, '', $batch ) && '' !== $id && ZEST_Changes::of_lines( $log ) && ZEST_Change_Note::wanted( $row ) ) {
				ZEST_Change_Note::queue( $batch );
			}
		}
		if ( isset( $res['lines'] ) || ! empty( $args['house_told'] ) ) {
			ZEST_Own_Lines::got( (int) $row['id'] );   // the row has what is there; or the person was told what it goes without
		} else {
			ZEST_Own_Lines::look( $row, (array) ( $doc['line_items'] ?? array() ) );
		}
		ZEST_Crm_Keep::queue( $row );

		// The measurement rows read from the photo go on the estimate's own CRM lead, as one note, in the background.
		$rows = array_values( array_filter( array_map( 'strval', (array) ( $doc['measurement_rows'] ?? array() ) ) ) );
		ZEST_Rows_Note::queue( $row, $rows, $uid );
		// the photos and their place
		$transcript = ! empty( $args['image_urls'] ) ? implode( "\n", $rows ) : '';
		self::finalize_media_geo( (int) $row['id'], (string) $row['billing_doc_num'], (array) $args['image_urls'], $transcript, self::customer_from_doc( $doc, $row ), $uid );

		return array( 'ok' => true, 'number' => $number, 'id' => $id, 'row_id' => (int) $row['id'], 'updated' => true ) + ( '' !== ( $said ?? '' ) ? array( 'message' => $said ) : array() );
	}

	/**
	 * Subtractive local write: ONLY the fields the confirmed doc names
	 * change — items_json, item_count, reference, notes (provenance re-merged), updated_at.
	 * billing_doc_id / created_by are never touched, no column is blanket-overwritten.
	 *
	 * @param array      $was   The row as it is, for its tax (ZEST_Tax::row()).
	 * @param array|null $there The lines as they were written to the billing system, which has the tax on them.
	 * @return array{ ok:bool, id:int, error:string }
	 */
	public static function store_update( int $row_id, array $doc, int $uid, array $was = array(), ?array $there = null ): array {
		global $wpdb;
		if ( $row_id <= 0 ) {
			return array( 'ok' => false, 'id' => 0, 'error' => 'No row to update.' );
		}
		$fields = array();
		if ( array_key_exists( 'line_items', $doc ) ) {
			$items                = array_values( (array) $doc['line_items'] );
			$fields['items_json'] = wp_json_encode( $items );
			$fields['item_count'] = count( $items );
			$fields               = $was && class_exists( 'ZEST_Tax' ) ? ZEST_Tax::row( $fields, $was, $there ) : $fields;
		}
		if ( array_key_exists( 'reference', $doc ) ) {
			$fields['reference'] = (string) $doc['reference'];
		}
		if ( array_key_exists( 'notes', $doc ) ) {
			$notes = (string) $doc['notes'];
			if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
				$ctx  = self::output_ctx( $uid );
				$prov = ZDZ_Doc_Conventions::provenance_line( $ctx['initials'], $ctx['parenthetical'] );
				if ( '' !== $prov ) {
					$notes = ZDZ_Doc_Conventions::merge_provenance( $notes, $prov );
				}
			}
			$fields['notes'] = $notes;
		}
		$fields['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( ZEST_DB::estimates_table(), $fields, array( 'id' => $row_id ) );
		return array( 'ok' => true, 'id' => $row_id, 'error' => '' );
	}

	/* ---- the lines the business puts on its papers: whatever is connected, for with nothing but this app, the page that is printed or emailed here is the paper ---- */

	/** The lines of an estimate after a change, with the business's own (ZDZ_Doc_Conventions::house_lines()): one with a price only when it gets its first prices. */
	public static function with_house( array $row, array $lines, array $was, ?bool $first = null ): array {
		return class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::house_lines( $lines, $was, $first ?? self::may_come( $row, $was ), ! empty( $row['house_lines'] ) ) : $lines;
	}

	/** May any of them come on this row by a change? null: as the lines say; false: none, for it had prices before (ZEST_Put_Lines::waits()). */
	private static function may_come( array $row, array $was ): ?bool {
		return ! class_exists( 'ZEST_Put_Lines' ) || ZEST_Put_Lines::waits( $row, $was ) ? null : false;
	}

	/** The taxes on an estimate after a change, by name: [ those on top, those inside its prices ]. $there: its lines in the billing system, null for one that is not there. */
	private static function taxes_after( array $items, ?array $there ): array {
		if ( ! class_exists( 'ZEST_Tax' ) ) {
			return array( array(), array() );
		}
		return ZEST_Tax::names_on( null !== $there ? ZEST_FreshBooks::as_changed( $items, $there ) : ( ZEST_Tax::on() ? ZEST_Tax::stamp( $items ) : array() ) );
	}

	/** Lines in this app's own shape, whoever has them. */
	private static function plain_lines( array $items ): array {
		return class_exists( 'Zdz_Doc_Preservation' ) ? Zdz_Doc_Preservation::normalize_provider_items( $items ) : $items;
	}

	/** The checks before a write: a total that fell to nothing, and lines at no price. */
	private static function run_update_guards( array $row, array $doc, int $uid ): array {
		$items     = (array) ( $doc['line_items'] ?? array() );
		$new_total = self::compute_doc_total( $items );
		list( $prior, $stood ) = self::prior_for_row( $row );

		// a total that fell to nothing, against the one before; when that is not known, no check
		if ( class_exists( 'Zdz_Doc_Guard' ) ) {
			$g = Zdz_Doc_Guard::zero_regression_refusal( $prior, $new_total, array( 'row_id' => (int) $row['id'] ) );
			if ( ! empty( $g['refuse'] ) ) {
				return array( 'refuse' => true, 'message' => $g['message'] );
			}
		}
		// lines at no price
		$is_operator = user_can( $uid, 'zest_create_zero_estimates' ) && ! self::is_admin_tier( $uid );
		$zero        = self::assess_zero_total( $items, $uid, array( 'is_operator' => $is_operator, 'path' => 'update', 'zero_ok' => true, 'stood' => $stood ) );
		if ( empty( $zero['allow'] ) ) {
			return array( 'refuse' => true, 'message' => $zero['refuse_message'] );
		}
		return array( 'refuse' => false, 'message' => '' );
	}

	/* ---- lines at no price ---- */

	/**
	 * May this person save these lines, some or all of which have no price? Decided here, on the server.
	 *
	 *   all priced            yes.
	 *   none priced (a stub)  the admin tier, and whoever may type an estimate in for somebody else; anyone who makes estimates,
	 *                         once they answered the question ($ctx['zero_ok']), for a business that says so (ZEST_Making).
	 *   some of each          no, because a price was probably forgotten (money off, below zero, is a price); yes for a business that gives things away
	 *                         (option zest_free_lines "on", rules.yml `estimates.free_lines: true`).
	 *   an item whose own price in the catalog is 0 counts as a forgotten price too, unless an operator types it in.
	 *   a line whose price is in the one price of a job (ZEST_Price_Book_Lines::in_the_price()) is priced.
	 *   a line that stood there without a price ($ctx['stood']: the lines as they stand) is no forgotten one: a heading, a gift.
	 *   a line that one person, working alone, marked as included in the price of the others is none either.
	 *
	 * @return array{ allow:bool, kind:string, refuse_message:string, ask?:bool, lines?:array } lines: { at, name } of those without a price, when they are what stops it; ask: refuse_message is a question
	 */
	public static function assess_zero_total( array $items, int $uid, array $ctx = array() ): array {
		$priced           = 0;
		$zero             = 0;
		$matched_but_zero = false;
		$bare             = array();
		$in_the_price     = array_flip( ZEST_Price_Book_Lines::in_the_price( $items ) );
		$stood            = self::stood_at_zero( $items, (array) ( $ctx['stood'] ?? array() ) );
		foreach ( $items as $key => $li ) {
			if ( ! is_array( $li ) || isset( $in_the_price[ $key ] ) || isset( $stood[ $key ] ) ) {
				continue;
			}
			$kind = strtolower( trim( (string) ( $li['kind'] ?? '' ) ) );
			if ( '' !== $kind && 'item' !== $kind ) {
				continue; // context / discount / fee / note are not billable lines
			}
			$price = (float) ( $li['unit_price'] ?? 0 );
			if ( class_exists( 'ZDZ_Doc_Conventions' )
				&& ZDZ_Doc_Conventions::is_metadata_line( (string) ( $li['description'] ?? '' ), $price ) ) {
				continue; // a $0 metadata/context line by description is not billable
			}
			if ( 0.0 === $price && ! empty( $li['included'] ) && class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ) {
				continue; // "It is included" (easy.js)
			}
			if ( $price < 0 ) {
				continue; // money off: a price somebody gave, and nothing that is sold
			}
			if ( $price > 0 ) {
				$priced++;
			} else {
				$zero++;
				$bare[] = array( 'at' => $key, 'name' => trim( (string) ( $li['description'] ?? '' ) ) );
				if ( self::catalog_matched_but_zero( $li ) ) {
					$matched_but_zero = true;
				}
			}
		}

		// Classify.
		if ( 0 === $zero && $priced > 0 ) {
			return array( 'allow' => true, 'kind' => 'priced', 'refuse_message' => '' );
		}
		$is_operator     = ! empty( $ctx['is_operator'] );
		$forgotten_price = $matched_but_zero && ! $is_operator; // a forgotten price, not a stub
		$free            = 'on' === get_option( 'zest_free_lines', 'off' );
		if ( $free && $priced > 0 ) {
			return array( 'allow' => true, 'kind' => 'mixed', 'refuse_message' => '' );
		}
		if ( $priced > 0 || $forgotten_price ) {
			$names = implode( '; ', array_slice( array_unique( array_filter( array_column( $bare, 'name' ), 'strlen' ) ), 0, 10 ) );
			$msg   = ( '' !== $names ? sprintf( /* translators: %s: names of lines */ __( 'No price yet: %s.', 'zorderz' ), $names ) . ' ' : '' ) . ( $forgotten_price
				? __( 'Add its price before saving.', 'zorderz' )
				: __( 'Some lines have a price and some have none. Price every line, or none of them.', 'zorderz' ) );
			return array( 'allow' => false, 'kind' => 'mixed', 'refuse_message' => $msg, 'lines' => $bare );
		}
		// no price anywhere: a stub
		$privileged = self::is_zero_privileged( $uid, $ctx );
		if ( ! $privileged && ZEST_Making::sellers_may_zero() ) {
			if ( empty( $ctx['zero_ok'] ) ) {
				return array( 'allow' => false, 'kind' => 'stub', 'refuse_message' => ZEST_Making::zero_question(), 'ask' => true );
			}
			$privileged = true;
		}
		$allow      = $privileged && (bool) apply_filters( 'zdz_allow_zero_total', $privileged, $ctx );
		return array(
			'allow'          => $allow,
			'kind'           => 'stub',
			'refuse_message' => $allow ? '' : __( 'An estimate without prices can only be saved by an owner, an administrator or an operator.', 'zorderz' ),
		);
	}
	/** The places of those lines of $items without a price that stood there without one, each once: by its name, or, with other words, in its place. */
	private static function stood_at_zero( array $items, array $stood ): array {
		$name  = static function ( $li ): string { return is_array( $li ) && is_scalar( $li['description'] ?? '' ) ? mb_strtolower( trim( (string) ( $li['description'] ?? '' ) ), 'UTF-8' ) : ''; };
		$zero  = static function ( $li ): bool { return is_array( $li ) && 0.0 === (float) ( $li['unit_price'] ?? 0 ); };
		$items = array_values( $items ) === $items ? array_filter( $items, $zero ) : array();
		$stood = array_values( $stood );
		$left  = array_map( $name, array_filter( $stood, $zero ) );
		$sold  = array_map( $name, array_diff_key( $stood, $left ) );
		$out   = array();
		foreach ( $items as $key => $li ) {
			$at = array_search( $name( $li ), $left, true );
			if ( false !== $at ) {
				$out[ $key ] = true;
				unset( $left[ $at ] );
			}
		}
		foreach ( array_diff_key( $items, $out ) as $key => $li ) {
			if ( isset( $left[ $key ] ) && ! in_array( $name( $li ), $sold, true ) ) {
				$out[ $key ] = true;
			}
		}
		return $out;
	}


	/** The admin tier, whoever may save an estimate without prices, and an operator at work. */
	private static function is_zero_privileged( int $uid, array $ctx ): bool {
		if ( ! empty( $ctx['is_operator'] ) ) {
			return true;
		}
		if ( user_can( $uid, 'zest_create_zero_estimates' ) ) {
			return true;
		}
		return self::is_admin_tier( $uid );
	}

	/** A $0 billable line that matched a catalog item whose scheme resolved a real $0. */
	private static function catalog_matched_but_zero( array $li ): bool {
		if ( (float) ( $li['unit_price'] ?? 0 ) > 0 ) {
			return false;
		}
		$item_id = (string) ( $li['item_id'] ?? '' );
		if ( '' === $item_id ) {
			$item_id = (string) ZEST_Catalog::classify( (string) ( $li['description'] ?? '' ) );
		}
		if ( '' === $item_id ) {
			return false; // no catalog match → an intended $0, not a forgotten price
		}
		$r      = ZEST_Catalog::resolve_price( $item_id, array( 'qty' => 1 ) );
		$amount = $r['amount'] ?? null;
		return ( null !== $amount && (float) $amount <= 0 ); // matched + resolved a real $0
	}

	/* ---- where the photos were taken ---- */

	/**
	 * Keep an estimate's photos, and the text read off them, in the person's media
	 * (ZDZ_User_Media), with the place of the customer's address: one row each, told by its
	 * source_ref, so saving twice adds nothing. The address is looked up once; when it cannot
	 * be, the rows have no place. The media is read through ZDZ_User_Media's own addresses, never a
	 * public one. Only a photo that very person stored is taken, whatever addresses the request names;
	 * its id then stands on the estimate's row (ZEST_Estimate_Photos).
	 */
	public static function finalize_media_geo( int $eid, string $doc_number, array $image_urls, string $transcript, array $customer, int $uid ): void {
		if ( ! class_exists( 'ZDZ_User_Media' ) || $uid <= 0 ) {
			return;
		}
		$photos     = ZEST_Estimate_Photos::mine( $image_urls, $uid );
		$image_urls = array_keys( $photos );
		$transcript = (string) $transcript;
		if ( empty( $image_urls ) && '' === trim( $transcript ) ) {
			return; // nothing to persist
		}

		// The address goes in as its fields, so that the lookup is kept under the very key the
		// Jobs app's Project uses for the same address (ZDZ_Geocoder::address_cache_key()).
		$lat = null;
		$lng = null;
		$geo = null;
		try {
			if ( class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'resolve_address' ) ) {
				$geo = ZDZ_Geocoder::resolve_address( $customer ); // canonical field array → shared key
			} elseif ( class_exists( 'ZDZ_Media_Geocoder' ) && method_exists( 'ZDZ_Media_Geocoder', 'resolve_address' ) ) {
				$addr = self::geo_address( $customer );
				$geo  = '' !== $addr ? ZDZ_Media_Geocoder::resolve_address( $addr ) : null;
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: the address could not be looked up: ' . $e->getMessage() );
		}
		if ( is_array( $geo ) ) {
			$lat = isset( $geo['lat'] ) ? (float) $geo['lat'] : null;
			$lng = isset( $geo['lng'] ) ? (float) $geo['lng'] : null;
		}

		$key_base = ( '' !== trim( $doc_number ) )
			? 'est-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $doc_number )
			: 'est-h' . substr( md5( $transcript . implode( '|', $image_urls ) ), 0, 10 );

		$ids = array();
		foreach ( $image_urls as $i => $url ) {
			$ids[] = ZEST_Estimate_Photos::keep_one( $url, $photos[ $url ], $key_base . '-p' . substr( md5( $url ), 0, 10 ), $doc_number, $lat, $lng, $uid, $i + 1 );
		}
		ZEST_Estimate_Photos::on_row( $eid, $ids );

		if ( '' !== trim( $transcript ) ) {
			$ref = $key_base . '-transcript';
			if ( ! ZDZ_User_Media::get_by_source_ref( $uid, $ref ) ) {
				$file_url = self::write_transcript_file( $doc_number, $transcript );
				if ( '' !== $file_url ) {
					ZDZ_User_Media::save( array(
						'user_id'    => $uid,
						'file_url'   => $file_url,
						'media_type' => 'estimate_transcript',
						'source_app' => ZEST_APP_ID,
						'source_ref' => $ref,
						'privacy'    => 'private',
						'gps_lat'    => $lat,
						'gps_lng'    => $lng,
					) );
				}
			}
		}
	}

	/**
	 * The address as one line, "street, city, state zip", as the Jobs app's Project writes it, so that
	 * both find the same kept lookup.
	 */
	public static function geo_address( array $customer ): string {
		if ( class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'address_cache_key' ) ) {
			return (string) ZDZ_Geocoder::address_cache_key( $customer );
		}
		$street = trim( (string) ( $customer['street'] ?? '' ) );
		$city   = trim( (string) ( $customer['city'] ?? '' ) );
		$state  = trim( (string) ( $customer['state'] ?? '' ) );
		$zip    = trim( (string) ( $customer['zip'] ?? '' ) );
		$parts  = array();
		if ( '' !== $street ) {
			$parts[] = $street;
		}
		if ( '' !== $city ) {
			$parts[] = $city;
		}
		$sz = trim( $state . ' ' . $zip );
		if ( '' !== $sz ) {
			$parts[] = $sz;
		}
		$addr = implode( ', ', $parts );
		return (string) apply_filters( 'zdz_geo_address_normalize', $addr, $customer );
	}

	/** Write the transcript to a .txt in uploads; return its URL, or '' (fail-open). */
	private static function write_transcript_file( string $doc_number, string $transcript ): string {
		if ( ! function_exists( 'wp_upload_bits' ) ) {
			return '';
		}
		$slug = ( '' !== trim( $doc_number ) ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', $doc_number ) : 'doc';
		// A name nobody can guess: the file holds a customer's measurements, and the uploads folder
		// is public. The media row is found by source_ref, never by the file's name.
		$rand = function_exists( 'wp_generate_password' )
			? wp_generate_password( 24, false, false )
			: substr( hash( 'sha256', $slug . '|' . $transcript . '|' . uniqid( '', true ) ), 0, 24 );
		$res  = wp_upload_bits( 'estimate-transcript-' . $slug . '-' . $rand . '.txt', null, $transcript );
		if ( ! empty( $res['error'] ) || empty( $res['url'] ) ) {
			error_log( 'Zorderz Estimates: the text read off a photo could not be kept: ' . ( $res['error'] ?? '' ) );
			return '';
		}
		return (string) $res['url'];
	}

	/* ---- update-path helpers ---- */

	/** Load the owned estimate row by id or number; return the row, or an error string. */
	private static function load_owned_row( array $args, int $uid ) {
		global $wpdb;
		$table = ZEST_DB::estimates_table();
		$row   = null;
		$id    = (int) ( $args['estimate_id'] ?? 0 );
		$num   = trim( (string) ( $args['estimate_number'] ?? '' ) );
		if ( $id > 0 ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		} elseif ( '' !== $num ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE billing_doc_num = %s", $num ), ARRAY_A );
		}
		if ( ! $row || ! ZEST_Access::sees( $row, $uid ) ) {
			return 'Estimate not found.';
		}
		if ( ! self::is_admin_tier( $uid ) && ! self::owns_row( $row, $uid ) ) {
			return 'You can only update your own estimates.';
		}
		if ( ZEST_Access::is_pv_test( $row ) ) {
			return ZEST_PV_Test::words( 'fixed' );
		}
		return $row;
	}

	/**
	 * What a change is worked out on: { items, doc: the billing system's document, base, gone: why nothing is changed on it, when it was deleted or archived there }. The estimate as the billing system has it now when it is there (the
	 * office may have changed it since this app last did), with what base_of() makes of it; else this app's own lines, with what
	 * base_here() makes of its row. A change that waited is not written over a newer one, whichever holds the estimate.
	 * null: it is there, and could not be read.
	 */
	public static function read_prior( array $row ): ?array {
		$billing_id = (string) ( $row['billing_doc_id'] ?? '' );
		if ( '' !== $billing_id && ZEST_FreshBooks::is_configured() ) {
			$doc = ZEST_Billing_Doc::read( 'estimate', $billing_id );
			if ( ! is_array( $doc ) || ! is_array( $doc['lines'] ?? null ) ) {
				return null;
			}
			$lines = $doc['lines'];   // WIRE shape, normalized inside apply_modification
			if ( ZEST_Sizes::team_only() && class_exists( 'Zdz_Doc_Preservation' ) ) {   // with the sizes, which only this app's copy has
				$mine  = json_decode( (string) ( $row['items_json'] ?? '' ), true );
				$lines = ZEST_Sizes::keep( Zdz_Doc_Preservation::normalize_provider_items( ZEST_Sizes::read_back( $lines, is_array( $mine ) ? $mine : array() ) ), is_array( $mine ) ? $mine : array(), array( 'dimensions' ) );
			}
			return array( 'items' => $lines, 'doc' => $doc, 'base' => ZEST_FreshBooks::base_of( $doc ), 'gone' => ZEST_Billing_Doc::gone( $doc, (string) ( $row['billing_doc_num'] ?? '' ) ) );
		}
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		return array( 'items' => is_array( $items ) ? $items : array(), 'base' => self::base_here( $row ) );
	}

	/** What an estimate of this app alone held when a change to it was worked out: its lines, its reference, and its notes. */
	private static function base_here( array $row ): string {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		return 'here-' . substr( hash( 'sha256', (string) wp_json_encode( array( is_array( $items ) ? $items : array(), (string) ( $row['reference'] ?? '' ), (string) ( $row['notes'] ?? '' ) ) ) ), 0, 24 );
	}

	/** The document as it stands, for the checks before a write: [ its total (null: not known, no check), its lines ]. */
	private static function prior_for_row( array $row ): array {
		$billing_id = (string) ( $row['billing_doc_id'] ?? '' );
		if ( '' !== $billing_id ) {
			// Provider-backed: the provider is the prior authority; a transport error → null.
			$doc = ZEST_FreshBooks::is_configured() && class_exists( 'Zdz_Doc_Guard' ) ? ZEST_Billing_Doc::read( 'estimate', $billing_id ) : null;
			return is_array( $doc ) ? array( Zdz_Doc_Guard::total_from_provider( $doc ), self::plain_lines( (array) ( $doc['lines'] ?? array() ) ) ) : array( null, array() );
		}
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		return is_array( $items ) ? array( self::compute_doc_total( $items ), self::plain_lines( $items ) ) : array( null, array() );
	}


	/** Server-authoritative total of a model-shape line-item set, each line rounded as it is billed. */
	public static function compute_doc_total( array $items ): float {
		$sum = 0.0;
		foreach ( $items as $li ) {
			if ( is_array( $li ) ) {
				$p    = is_numeric( $li['unit_price'] ?? null ) ? (float) $li['unit_price'] : 0.0;
				$q    = is_numeric( $li['quantity'] ?? null ) ? (float) $li['quantity'] : 1.0;
				$sum += class_exists( 'ZEST_Doc_Renderer' ) ? (float) ZEST_Doc_Renderer::line_amount( $p, $q ) : round( $p * $q, 2 );
			}
		}
		return round( $sum, 2 );
	}

	/** Build the preview/write doc from the modify result, prepending any lock disclosure. */
	private static function build_update_doc( array $row, array $mod, int $uid ): array {
		$doc = array(
			'customer'         => self::row_customer( $row ),
			'line_items'       => array_values( (array) ( $mod['line_items'] ?? array() ) ),
			'reference'        => isset( $mod['reference'] ) ? (string) $mod['reference'] : (string) ( $row['reference'] ?? '' ),
			'notes'            => (string) ( $row['notes'] ?? '' ),
			'measurement_rows' => array_values( (array) ( $mod['measurement_rows'] ?? array() ) ),
		);
		if ( '' !== (string) ( $mod['disclosure'] ?? '' ) && class_exists( 'Zdz_Doc_Preservation' ) ) {
			$doc = Zdz_Doc_Preservation::prepend_disclosure( $doc, (string) $mod['disclosure'], 'notes' );
		}
		return $doc;
	}

	/** A stable content hash of the written document (content-hash approval). */
	public static function canonical_doc_hash( array $doc ): string {
		$proj = array(
			'customer'  => self::sort_map( (array) ( $doc['customer'] ?? array() ) ),
			'reference' => (string) ( $doc['reference'] ?? '' ),
			'notes'     => (string) ( $doc['notes'] ?? '' ),
			'lines'     => array(),
			'measures'  => array_values( array_map( 'strval', (array) ( $doc['measurement_rows'] ?? array() ) ) ),
		) + ( '' !== (string) ( $doc['base'] ?? '' ) ? array( 'base' => (string) $doc['base'] ) : array() );
		foreach ( (array) ( $doc['line_items'] ?? array() ) as $li ) {
			if ( ! is_array( $li ) ) {
				continue;
			}
			$qty = array_key_exists( 'quantity', $li ) ? $li['quantity'] : ( $li['qty'] ?? '' );
			$proj['lines'][] = array(
				'kind'  => strtolower( trim( (string) ( $li['kind'] ?? '' ) ) ),
				'desc'  => (string) ( $li['description'] ?? '' ),
				'sub'   => (string) ( $li['sub_description'] ?? '' ),
				'qty'   => is_numeric( $qty ) ? (string) ( 0 + $qty ) : trim( (string) $qty ),
				'cents' => (int) round( ( (float) ( $li['unit_price'] ?? 0 ) ) * 100 ),
			) + ( is_scalar( $li['dimensions'] ?? null ) && '' !== (string) $li['dimensions'] ? array( 'size' => (string) $li['dimensions'] ) : array() );
		}
		return hash( 'sha256', (string) wp_json_encode( $proj ) );
	}

	/** ksort a flat map for a stable projection. */
	private static function sort_map( array $a ): array {
		ksort( $a );
		return array_map( 'strval', $a );
	}

	/** Customer block from the row columns. */
	public static function row_customer( array $row ): array {
		return array(
			'name'   => (string) ( $row['customer_name'] ?? '' ),
			'org'    => (string) ( $row['customer_org'] ?? '' ),
			'email'  => (string) ( $row['customer_email'] ?? '' ),
			'phone'  => (string) ( $row['customer_phone'] ?? '' ),
			'street' => (string) ( $row['customer_street'] ?? '' ),
			'city'   => (string) ( $row['customer_city'] ?? '' ),
			'state'  => (string) ( $row['customer_state'] ?? '' ),
			'zip'    => (string) ( $row['customer_zip'] ?? '' ),
		);
	}

	/** The customer block from a doc, falling back to the row's columns. */
	private static function customer_from_doc( array $doc, array $row ): array {
		$c = (array) ( $doc['customer'] ?? array() );
		return ! empty( $c ) ? $c : self::row_customer( $row );
	}

	/** How long one comparison with the billing system may take, in seconds. */
	const SYNC_FOR_S = 40;

	/** The most estimates asked about in one round. */
	const SYNC_MOST = 100;

	/** When each estimate was last asked about in a round: [ its id in the billing system => time ]. */
	const SYNC_READS = 'zest_sync_reads';

	/**
	 * The estimates that are not accepted yet, each read at the billing system by its own address, and what it says of them kept
	 * here: twice a day, and when an administrator presses the button. A list asked for by an id it does not search by would
	 * come back as any other list, so each is read by itself. Those not asked about for longest come first, then the newest, so
	 * that each gets its turn. It ends when the sign-in is refused, after three in a row without an answer or without the
	 * permission to read them, or when its time is up.
	 *
	 * @return array{read:int,asked:int,of:int,why:string} how many documents came, how many were asked for, how many there are, and
	 *   what ended it early ('' nothing did | down | signin | off | denied | time | most)
	 */
	public static function cron_sync_estimates(): array {
		$out = array( 'read' => 0, 'asked' => 0, 'of' => 0, 'why' => '' );
		if ( ! class_exists( 'ZEST_Billing_Doc' ) ) {
			return $out;
		}
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id, billing_doc_id FROM ' . ZEST_DB::estimates_table() . " WHERE billing_doc_id <> '' AND doc_type = 'estimate' AND status NOT IN ('accepted','converted','void') ORDER BY id DESC LIMIT 5000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		$ids  = array();
		foreach ( (array) $rows as $r ) {
			$ids[ (string) $r['billing_doc_id'] ][] = (int) $r['id'];   // (rows of one estimate share its id there)
		}
		$reads     = get_option( self::SYNC_READS, array() );
		$reads     = array_intersect_key( is_array( $reads ) ? $reads : array(), $ids );
		$out['of'] = count( $ids );
		uksort( $ids, static function ( $a, $b ) use ( $reads, $ids ) { return array( (int) ( $reads[ $a ] ?? 0 ), $ids[ $b ][0] ) <=> array( (int) ( $reads[ $b ] ?? 0 ), $ids[ $a ][0] ); } );
		$began = time();
		$quiet = 0;   // in a row
		foreach ( $ids as $bill => $mine ) {
			$over = time() - $began >= self::SYNC_FOR_S ? 'time' : ( $out['asked'] >= self::SYNC_MOST ? 'most' : '' );
			if ( '' !== $over ) {
				$out['why'] = $over;
				break;
			}
			$asked = time();
			$code  = 0;
			$got   = ZEST_Billing_Doc::fetch_there( 'estimate', (string) $bill, '', 10, true, $code );
			$why   = 403 === $code ? 'denied' : $got['why'];
			++$out['asked'];
			$reads[ $bill ] = $asked;   // also without an answer: one that never answers does not hold up the others
			$out['why']     = $why;
			if ( in_array( $why, array( 'signin', 'off' ), true ) || ( '' !== $why && ++$quiet >= 3 ) ) {
				break;
			}
			$quiet = '' === $why ? 0 : $quiet;
			if ( ! is_array( $got['doc'] ) ) {
				continue;
			}
			++$out['read'];
			foreach ( $mine as $id ) {
				try {
					self::heard_of( (array) ZEST_Access::row( $id ), $got['doc'], $asked );
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz Estimates: sync failed for estimate id ' . $id . ': ' . $e->getMessage() );
				}
			}
		}
		update_option( self::SYNC_READS, $reads, false );
		return $out;
	}

	/** What the billing system says of an estimate now ($one, asked at $asked), kept on its row here. */
	private static function heard_of( array $r, array $one, int $asked ): void {
		if ( ! isset( $r['id'] ) ) {
			return;
		}
		if ( class_exists( 'ZEST_Last_Word' ) ) {
			ZEST_Last_Word::heard( array( (string) $r['billing_doc_id'] => $one ), $asked );
		}
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::keep_status( array( $r ), $one );   // sent, opened, replied: for the follow-up line
		}
		if ( ZEST_FreshBooks::reads_accepted( $one ) ) {
			if ( class_exists( 'ZEST_Accept_Watch' ) ) {
				ZEST_Accept_Watch::stamp( $r, 'sync', 0, ZEST_Accept_Watch::is_backlog( $r, $one ), $one );   // recorded once, its event fired once, whichever path saw it first
			} else {
				global $wpdb;
				$wpdb->update( ZEST_DB::estimates_table(), array( 'status' => 'accepted', 'accepted_source' => 'billing' ), array( 'id' => (int) $r['id'] ) );
			}
		}
	}

	/* ---- helpers ---- */

	/**
	 * The app's own number for a row that was just saved (EST-0001, EST-0002, ...), written on it. It comes from the row's own
	 * id, which the database gives once, so two people who save at the same moment never get the same one. A test estimate
	 * takes a row but no number of this kind: the test rows before it are counted off, so the numbers on real paper run on as
	 * if there were none (a test row is never deleted, so what is counted off never shrinks).
	 */
	private static function local_number( int $row_id ): string {
		global $wpdb;
		$t     = ZEST_DB::estimates_table();
		$tests = '' !== ZEST_Access::real_sql() ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE pv_test > 0 AND id < %d", $row_id ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		$no    = 'EST-' . str_pad( (string) max( 1, $row_id - $tests ), 4, '0', STR_PAD_LEFT );
		$wpdb->update( $t, array( 'billing_doc_num' => $no ), array( 'id' => $row_id ) );
		return $no;
	}

	/** The estimate's row; its id, or 0 when it could not be saved. */
	private static function store_row( array $raw, array $res, int $uid, ?array $ctx = null ): int {
		global $wpdb;
		$items = (array) ( $raw['line_items'] ?? array() );
		$notes = (string) ( $raw['notes'] ?? '' );
		$ctx   = is_array( $ctx ) ? $ctx : self::output_ctx( $uid );
		// the line that says who made it stands in the stored notes too: it says whose the estimate is
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			$prov = ZDZ_Doc_Conventions::provenance_line( $ctx['initials'], $ctx['parenthetical'] );
			if ( '' !== $prov ) {
				$notes = ZDZ_Doc_Conventions::merge_provenance( $notes, $prov );
			}
		}
		$cust = is_array( $raw['customer'] ?? null ) ? $raw['customer'] : array();
		$data = array(
			'customer_name'   => (string) ( $raw['customer_name'] ?? ( $cust['name'] ?? '' ) ),
			'customer_phone'  => mb_substr( (string) ( $cust['phone'] ?? ( $raw['customer_phone'] ?? '' ) ), 0, 50 ),
			'customer_street' => mb_substr( (string) ( $cust['street'] ?? ( $cust['address'] ?? ( $raw['customer_street'] ?? '' ) ) ), 0, 200 ),
			'customer_city'   => mb_substr( (string) ( $cust['city'] ?? ( $raw['customer_city'] ?? '' ) ), 0, 100 ),
			'customer_state'  => mb_substr( (string) ( $cust['state'] ?? ( $raw['customer_state'] ?? '' ) ), 0, 50 ),
			'customer_zip'    => mb_substr( (string) ( $cust['zip'] ?? ( $raw['customer_zip'] ?? '' ) ), 0, 20 ),
			'billing_cust_id' => substr( preg_replace( '/\D/', '', (string) ( $raw['billing_cust_id'] ?? ( $cust['client_id'] ?? '' ) ) ), 0, 50 ),
			'customer_email'  => ZEST_FreshBooks::clean_email( $raw['customer_email'] ?? ( $raw['customer']['email'] ?? '' ) ),
			'salesperson'     => mb_substr( '' !== (string) ( $ctx['initials'] ?? '' ) || isset( $ctx['lead'] ) ? (string) $ctx['initials'] : self::user_code( $uid ), 0, 50 ),
			'item_count'      => count( $items ),
			'items_json'      => wp_json_encode( $items ),
			'rejected_json'   => wp_json_encode( (array) ( $raw['rejected'] ?? array() ) ),
			'notes'           => $notes,
			'input_text'      => (string) ( $raw['input_text'] ?? '' ),
			'reference'       => (string) ( $raw['reference'] ?? '' ),
			'billing_doc_id'  => (string) $res['id'],
			'billing_doc_num' => (string) $res['number'],
			'status'          => 'created',
			'created_by'      => $uid,
			'created_at'      => current_time( 'mysql' ),   // the site's time, as every reader takes it; left out, it is the database server's
			'seal_hold'       => class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::adopt( (string) ( $raw['seal_hold'] ?? '' ) ) : '',
		) + ( '' !== (string) ( $raw['terms'] ?? '' ) ? array( 'terms' => (string) $raw['terms'] ) : array() )
			+ ( isset( $ctx['lead'] ) ? array( 'crm_lead_id' => (string) $ctx['lead'], 'crm_contact_id' => (string) ( $ctx['contact'] ?? '' ) ) : array() );
		$data = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::row( $data ) : $data;
		/**
		 * The row about to be stored (gate codes are cut here, ZEST_Sealed). Columns only; never adds a key.
		 *
		 * @param array $data Column => value.
		 * @param int   $uid  Who is saving.
		 */
		$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, $uid ), $data );
		return $wpdb->insert( ZEST_DB::estimates_table(), $data ) ? (int) $wpdb->insert_id : 0;
	}

	/** What follows a save, once the estimate has the number it keeps. */
	private static function after_save( int $eid, array $raw, string $number, int $uid ): void {
		/**
		 * An estimate was saved. Jobs makes its Project from this, so that a quote alone has one already; what is
		 * missed here its own sweep finds later. A listener must never break the save.
		 */
		do_action( 'zest_estimate_saved', $eid, array( 'source' => 'dashboard', 'created_by' => (int) $uid ) );

		// The photos, with the place of the address, and what was read off them. A typed estimate has none.
		$image_urls = array();
		foreach ( array( 'image_urls', 'images' ) as $k ) {
			if ( ! empty( $raw[ $k ] ) && is_array( $raw[ $k ] ) ) {
				$image_urls = array_map( 'strval', $raw[ $k ] );
				break;
			}
		}
		if ( '' !== (string) ( $raw['image_url'] ?? '' ) ) {
			$image_urls[] = (string) $raw['image_url'];
		}
		$transcript = ! empty( $image_urls ) ? (string) ( $raw['input_text'] ?? '' ) : '';
		$customer   = ! empty( $raw['customer'] ) && is_array( $raw['customer'] ) ? $raw['customer'] : array(
			'street' => (string) ( $raw['customer_street'] ?? '' ),
			'city'   => (string) ( $raw['customer_city'] ?? '' ),
			'state'  => (string) ( $raw['customer_state'] ?? '' ),
			'zip'    => (string) ( $raw['customer_zip'] ?? '' ),
		);
		self::finalize_media_geo( $eid, $number, $image_urls, $transcript, $customer, $uid );
	}

	/* ---- widget support ---- */

	/**
	 * Field-level permissions for the current user (widget config, line edits, the sale form): ZEST_Rights, then the filter.
	 */
	public static function get_resolved_permissions( int $user_id ): array {
		return ZEST_Access::field_permissions( $user_id );
	}
}
