<?php
/**
 * ZEST_Measurements_Add - "Add measurements": what somebody measured after the estimate was made goes on that estimate's lead,
 * as one measurement block (ZEST_Added_Measurements). The estimate and the billing system are never written.
 *
 *   zest_add_measurements { id | doc, step }     id: this app's own row; doc: an estimate only the billing system knows, by its
 *                                                id there. Whose it is, is asked as for a change of it
 *     check                                      which lead they would go on, before anything is typed, photographed or read:
 *                                                { lead: { state: one | choose, words, leads: [ { id, words } ], make: { ok, words } } }
 *     preview { text } or { job }                the block as it would be written: { note, token, lines }. job: photos, read by
 *                                                the background worker (zest_enqueue_parse, mode measure)
 *     apply { token, text, choice }              the block that was shown, and nothing else: it is kept under the token for half
 *                                                an hour and never read a second time. choice: a lead's id, or "new"
 *
 * WHICH LEAD. The one on the estimate's row, or any the CRM has for this customer or by this number, when it positively is this
 * estimate's (lead_matches()). Exactly one: that one. More than one: refused, for nobody could tell which is meant. A lead that
 * names another estimate is never written to: the block would stand above that estimate's own. When none names the estimate, the
 * person chooses among the customer's own leads (the contact with their email address, or with exactly their name), or has the
 * lead made that the estimate never got. What they choose is checked against what the server finds, at that moment.
 *
 * ONCE. A block that went stays marked for a day, and a block whose answer was lost is found on the lead by its time before it
 * is written again. One lead for an estimate: a named lock, a mark while it is being made, and the lead itself for a day after.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Measurements_Add {

	const KEPT    = 'zest_meas_';          // transients: + the token: what was shown
	const MADE    = 'zest_meas_made_';     // + the estimate: the lead made for it here
	const MAKING  = 'zest_meas_making_';   // + the estimate: one is being made
	const KEEP_S  = 1800;
	const DONE_S  = 86400;
	const BUSY_S  = 600;
	const OFFERED = 6;                     // leads somebody may choose from
	const LOOKED  = 12;                    // leads read whole in one look

	public static function init(): void {
		add_action( 'wp_ajax_zest_add_measurements', array( __CLASS__, 'ajax' ) );
	}

	/* ------------------------------------------------------------------ the request */

	public static function ajax(): void {
		list( $uid, $row ) = self::estimate();
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : 'preview'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::estimate() above
		if ( '' === (string) ( $row['billing_doc_num'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => __( 'This estimate has no number yet, so measurements can\'t be added to it.', 'zorderz' ) ) );
		}
		$r = 'check' === $step ? self::check( $row ) : ( 'apply' === $step ? self::apply( $row, $uid ) : self::preview( $row, $uid ) );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array_diff_key( $r, array( 'ok' => 1 ) ) );
		}
		wp_send_json_success( array_diff_key( $r, array( 'ok' => 1 ) ) );
	}

	private static function no( string $words, string $code = '' ): array {
		return array( 'ok' => false, 'message' => $words ) + ( '' !== $code ? array( 'code' => $code ) : array() );
	}

	/** The person, and the estimate as this app's row has it, or as such a row would be. Ends the request when it is not theirs. */
	private static function estimate(): array {
		$doc = isset( $_POST['doc'] ) ? (string) preg_replace( '/\D/', '', (string) wp_unslash( $_POST['doc'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- digits only; nonce verified in ZEST_Access::guard() (load_owned() asks it too)
		if ( '' === $doc ) {
			return ZEST_Access::load_owned( 'id', true );
		}
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Changes are not made in this view.', 'zorderz' ) ), 403 );
		}
		$est = ZEST_Billing_Doc::available() ? ZEST_Billing_Doc::read( 'estimate', $doc ) : null;
		if ( ! is_array( $est ) ) {
			wp_send_json_error( array( 'message' => __( 'The billing system could not be read just now. Try again in a minute.', 'zorderz' ) ) );
		}
		if ( ! ZEST_Billing_View::owns( $est, 'estimate', $uid ) ) {
			wp_send_json_error( array( 'code' => 'not_yours', 'message' => __( 'This estimate is not yours. You can ask an administrator for access to it.', 'zorderz' ) ), 403 );
		}
		$row = ZEST_Billing_View::local_row( $est, 'estimate' ) ?? self::row_of( $est );
		if ( ZEST_Access::is_pv_test( $row ) || false !== ZEST_Estimate_Lead::is_test( $row ) ) {
			wp_send_json_error( array( 'code' => 'pv_test', 'message' => ZEST_PV_Test::words( 'fixed' ) ), 403 );
		}
		return array( $uid, $row );
	}

	/** An estimate only the billing system has, in the columns of this app's rows. It is kept nowhere. */
	private static function row_of( array $est ): array {
		$s     = static function ( string $k ) use ( $est ): string {
			return is_scalar( $est[ $k ] ?? null ) ? trim( (string) $est[ $k ] ) : '';
		};
		$codes = class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::location_codes( (array) ( $est['lines'] ?? array() ) ) : array();
		$items = array();
		foreach ( ZEST_Line_Edits::lines_from_doc( $est ) as $l ) {
			$items[] = array( 'description' => (string) $l['name'], 'sub_description' => (string) $l['description'], 'quantity' => (float) $l['qty'], 'unit_price' => (float) $l['rate'] );
		}
		return array(
			'id'              => 0,
			'pv_test'         => 0,
			'doc_type'        => 'estimate',
			'status'          => 'created',
			'billing_doc_id'  => $s( 'id' ),
			'billing_doc_num' => $s( 'estimate_number' ),
			'billing_cust_id' => $s( 'customerid' ),
			'customer_name'   => trim( $s( 'fname' ) . ' ' . $s( 'lname' ) ),
			'customer_org'    => $s( 'organization' ),
			'customer_email'  => $s( 'email' ),
			'customer_phone'  => '',
			'customer_street' => trim( $s( 'street' ) . ' ' . $s( 'street2' ) ),
			'customer_city'   => $s( 'city' ),
			'customer_state'  => $s( 'province' ),
			'customer_zip'    => $s( 'code' ),
			'salesperson'     => implode( ' & ', $codes ),
			'notes'           => $s( 'notes' ),
			'created_by'      => 0,
			'crm_lead_id'     => '',
			'crm_contact_id'  => '',
			'items_json'      => (string) wp_json_encode( $items ),
		);
	}

	/** One estimate, by what does not change: its row here, else its id in the billing system. */
	public static function ref( array $row ): string {
		return (int) ( $row['id'] ?? 0 ) > 0 ? 'row:' . (int) $row['id'] : 'doc:' . preg_replace( '/\D/', '', (string) ( $row['billing_doc_id'] ?? '' ) );
	}

	/** Its email address and name, from its customer's own record in the billing system where the row has none. */
	private static function with_customer( array $row ): array {
		$name  = trim( (string) ( $row['customer_name'] ?? '' ) );
		$email = trim( (string) ( $row['customer_email'] ?? '' ) );
		$id    = (string) ( $row['billing_cust_id'] ?? '' );
		$c     = ( '' === $name || '' === $email ) && '' !== $id && ZEST_Billing_Doc::available() ? ZEST_Billing_Doc::client( $id ) : null;
		if ( ! is_array( $c ) ) {
			return $row;
		}
		$v    = static function ( string ...$keys ) use ( $c ): string {
			foreach ( $keys as $k ) {
				if ( is_scalar( $c[ $k ] ?? null ) && '' !== trim( (string) $c[ $k ] ) ) {
					return trim( (string) $c[ $k ] );
				}
			}
			return '';
		};
		$fill = array( 'customer_name' => trim( $v( 'fname' ) . ' ' . $v( 'lname' ) ), 'customer_org' => $v( 'organization' ), 'customer_email' => $v( 'email' ), 'customer_phone' => $v( 'mob_phone', 'home_phone', 'bus_phone', 'phone' ),
			'customer_street' => $v( 'p_street' ), 'customer_city' => $v( 'p_city' ), 'customer_state' => $v( 'p_province' ), 'customer_zip' => $v( 'p_code' ) );
		foreach ( $fill as $k => $t ) {
			if ( '' === trim( (string) ( $row[ $k ] ?? '' ) ) ) {
				$row[ $k ] = $t;
			}
		}
		return $row;
	}

	/* ------------------------------------------------------------------ which lead */

	/**
	 * { ok, lead: { id } } the one lead that is this estimate's; { ok, choose: id => words, make: { ok, words, contact } } when
	 * none names it; or { ok: false, message, code }. $row as with_customer() gives it. Writes nothing.
	 */
	public static function lead_for( array $row ): array {
		$num   = ltrim( trim( (string) ( $row['billing_doc_num'] ?? '' ) ), '#' );
		$known = ZEST_Crm_Lead::id( preg_replace( '/\D/', '', (string) ( $row['crm_lead_id'] ?? '' ) ) );
		if ( ! ZEST_Crm_Lead::ready() ) {
			return self::no( __( 'No CRM is connected, so there is no lead to put the measurements on.', 'zorderz' ), 'no_crm' );
		}
		if ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() ) {
			return self::no( __( 'This is a copy of your site, so nothing is written to the CRM from here.', 'zorderz' ), 'held' );
		}
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) {
			return self::no( __( 'Nothing is written to the CRM from here.', 'zorderz' ), 'held' );
		}
		if ( '' === $known && (int) ( $row['id'] ?? 0 ) > 0 && ZEST_Desk_Lead::on_its_way( (int) $row['id'] ) ) {
			return self::no( __( 'The CRM lead of this estimate is still being made, so the measurements were not added yet. Try again in a few minutes. Nothing changed.', 'zorderz' ), 'lead_waits' );
		}
		$silent = self::no( __( 'The CRM did not answer just now, so it can\'t be told which lead is this estimate\'s. Try again in a minute. Nothing changed.', 'zorderz' ), 'silent' );
		$fields = ZEST_Added_Measurements::estimate_fields();
		$had    = static function ( string $f ) use ( $row ): bool {   // the number it had before the billing system gave it this one: the lead may not have learned it yet
			return class_exists( 'ZEST_Away' ) && ZEST_Away::had_number( (int) ( $row['id'] ?? 0 ), $f );
		};
		$its    = static function ( array $lead, string $contact ) use ( $num, $fields, $had ): array {
			$f = ltrim( ZEST_Added_Measurements::lead_estimate_field( $lead, $fields ), '0#' );
			return ZEST_Added_Measurements::lead_matches( $lead, $had( $f ) ? $f : $num, $contact, $fields );
		};
		$others = static function ( array $lead ) use ( $num, $fields, $had ): string {
			$f = ltrim( ZEST_Added_Measurements::lead_estimate_field( $lead, $fields ), '0#' );
			return '' !== $f && $f !== ltrim( $num, '0' ) && ! $had( $f ) ? $f : '';
		};

		// the lead made for it here a while ago: a search may not find it yet
		$made = ZEST_Crm_Lead::id( get_transient( self::MADE . md5( self::ref( $row ) ) ) );
		foreach ( array_unique( array_filter( array( $made, $known ), 'strlen' ) ) as $id ) {
			$lead = ZEST_Crm_Lead::read( $id );
			if ( null === $lead ) {
				return $silent;
			}
			$other = is_array( $lead ) ? $others( $lead ) : '';
			if ( '' !== $other && $id === $known ) {
				/* translators: 1: this estimate's number, 2: another estimate's number */
				return self::no( sprintf( __( 'The CRM lead of #%1$s belongs to estimate #%2$s now, and these measurements would stand above that estimate\'s own. Nothing was added. Add them to #%2$s.', 'zorderz' ), $num, $other ), 'other_estimate' );
			}
			if ( is_array( $lead ) && '' === $other && ( $id === $made || ! empty( $its( $lead, (string) ( $row['crm_contact_id'] ?? '' ) )['ok'] ) ) ) {
				return array( 'ok' => true, 'lead' => array( 'id' => $id ) );
			}
		}

		// everything the CRM has for this customer, and what it finds by the number
		$people = ZEST_Crm_Lead::people( (string) ( $row['customer_email'] ?? '' ), (string) ( $row['customer_name'] ?? '' ) );
		$found  = null !== $people ? ZEST_Crm_Lead::leads_about( $num ) : null;
		if ( null === $found ) {
			return $silent;
		}
		$look = array_fill_keys( array_keys( $found ), null );   // lead id => whose it is, null: only found by the number, never offered
		foreach ( $people as $contact => $who ) {
			$own = ZEST_Crm_Lead::leads_of( (string) $contact );
			if ( null === $own ) {
				return $silent;
			}
			foreach ( $own as $id => $words ) {
				$look[ $id ] = array( 'words' => $words, 'who' => (string) $who['name'] );
			}
		}
		uasort( $look, static function ( $a, $b ) {
			return ( null === $a ? 1 : 0 ) <=> ( null === $b ? 1 : 0 );   // the customer's own first
		} );
		$yes   = array();
		$offer = array();
		foreach ( array_slice( $look, 0, self::LOOKED, true ) as $id => $own ) {
			$lead = ZEST_Crm_Lead::read( (string) $id );
			if ( null === $lead ) {
				return $silent;   // it may be the one
			}
			if ( ! is_array( $lead ) || '' !== $others( $lead ) ) {
				continue;
			}
			if ( ! empty( $its( $lead, '' )['ok'] ) ) {   // the contact proves nothing here: every one of them is the customer's
				$yes[] = (string) $id;
			} elseif ( null !== $own && count( $offer ) < self::OFFERED ) {
				$words        = '' !== $own['words'] ? $own['words'] : ZEST_Crm_Lead::lead_words( $lead );
				$offer[ $id ] = trim( $words . ( '' !== $own['who'] && false === stripos( $words, $own['who'] ) ? ' (' . $own['who'] . ')' : '' ) );
			}
		}
		if ( 1 === count( $yes ) ) {
			return array( 'ok' => true, 'lead' => array( 'id' => $yes[0] ) );
		}
		if ( $yes ) {
			/* translators: 1: an estimate's number, 2: how many leads */
			return self::no( sprintf( __( '%2$d leads in the CRM name estimate #%1$s, so it can\'t be told which one is meant. Nothing was added.', 'zorderz' ), $num, count( $yes ) ), 'too_many' );
		}
		return array( 'ok' => true, 'choose' => $offer, 'make' => self::make_plan( $people, $row ) );
	}

	/** Whom a new lead would be made for: { ok, words, contact }. */
	private static function make_plan( array $people, array $row ): array {
		$name  = trim( (string) ( $row['customer_name'] ?? '' ) );
		$email = array_keys( array_filter( $people, static function ( $p ) {
			return 'email' === $p['how'];
		} ) );
		if ( $email ) {
			return array( 'ok' => true, 'words' => __( 'For the contact with this customer\'s email address.', 'zorderz' ), 'contact' => (string) $email[0] );
		}
		if ( 1 === count( $people ) ) {
			/* translators: %s: a customer's name */
			return array( 'ok' => true, 'words' => sprintf( __( 'For the one contact named %s.', 'zorderz' ), $name ), 'contact' => (string) array_key_first( $people ) );
		}
		if ( $people ) {
			/* translators: 1: how many contacts, 2: a customer's name */
			return array( 'ok' => false, 'words' => sprintf( __( '%1$d contacts in the CRM are named %2$s, so it can\'t be told which one a new lead is for. Put the customer\'s email address on the estimate, or join the contacts in the CRM.', 'zorderz' ), count( $people ), $name ), 'contact' => '' );
		}
		return '' === $name ? array( 'ok' => false, 'words' => __( 'The estimate has no customer\'s name, so no lead is made for it.', 'zorderz' ), 'contact' => '' )
			: array( 'ok' => true, 'words' => __( 'The CRM has nobody of this name or email address, so a new contact is made too.', 'zorderz' ), 'contact' => '' );
	}

	/** Step check. */
	private static function check( array $row ): array {
		$w = self::lead_for( self::with_customer( $row ) );
		if ( empty( $w['ok'] ) ) {
			return $w;
		}
		if ( isset( $w['lead'] ) ) {
			return array( 'ok' => true, 'ref' => self::ref( $row ), 'lead' => array( 'state' => 'one', 'words' => __( 'They go on this estimate\'s lead in the CRM. The estimate itself is not changed.', 'zorderz' ), 'leads' => array(), 'make' => null ) );
		}
		$leads = array();
		foreach ( $w['choose'] as $id => $words ) {
			$leads[] = array( 'id' => (string) $id, 'words' => class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::cut( $words ) : $words );
		}
		return array( 'ok' => true, 'ref' => self::ref( $row ), 'lead' => array(
			'state' => 'choose',
			'words' => $leads ? __( 'No lead in the CRM names this estimate. Which one is it?', 'zorderz' ) : __( 'The CRM has no lead for this estimate, and none of this customer that could be it.', 'zorderz' ),
			'leads' => $leads,
			'make'  => array( 'ok' => $w['make']['ok'], 'words' => $w['make']['words'] ),
		) );
	}

	/* ------------------------------------------------------------------ what would be written */

	private static function preview( array $row, int $uid ): array {
		$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::estimate()
		$job  = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		if ( $job > 0 ) {
			$read = self::of_job( $job, $uid, self::ref( $row ) );
		} elseif ( '' === trim( $text ) ) {
			return self::no( __( 'Type or say the measurements first.', 'zorderz' ) );
		} else {
			// the words are read as an operator's stub would be: no prices are worked out, none are kept
			$read = ZEST_Sizes::apart( static function () use ( $text, $uid ) {
				return ( new ZEST_Estimate_Engine() )->parse( $text, array( 'is_operator_mode' => true, 'is_new_estimate' => false, 'measure' => true, 'user_id' => $uid ) );
			} );
		}
		return self::shown( $row, $uid, $text, (array) $read );
	}

	/** What the worker read off the photos sent for THIS estimate by this person: as parse() answers, with the photos' addresses. */
	private static function of_job( int $job, int $uid, string $ref ): array {
		global $wpdb;
		$j   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::jobs_table() . ' WHERE id = %d AND user_id = %d', $job, $uid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		$ctx = is_array( $j ) ? (array) json_decode( (string) $j['context_json'], true ) : array();
		if ( 'measure' !== ( $ctx['mode'] ?? '' ) || $ref !== ( $ctx['for'] ?? '' ) || 'done' !== ( $j['status'] ?? '' ) ) {
			return array( 'ok' => false, 'error' => __( 'These photos were not read for this estimate, or they are not kept any more. Send them again.', 'zorderz' ) );
		}
		$r = json_decode( (string) $j['result_json'], true );
		return ( is_array( $r ) ? $r : array( 'ok' => false ) ) + array( 'photos' => (array) json_decode( (string) $j['image_urls'], true ) );
	}

	/** The block of what was read, kept under a token as it is shown. $read: { ok, estimate, error, photos }. */
	public static function shown( array $row, int $uid, string $text, array $read ): array {
		if ( empty( $read['ok'] ) ) {
			return self::no( '' !== (string) ( $read['error'] ?? '' ) ? (string) $read['error'] : __( 'The measurements could not be read.', 'zorderz' ) );
		}
		$items = array_values( array_filter( (array) ( $read['estimate']['line_items'] ?? array() ), 'is_array' ) );
		$links = array();
		$media = array();
		if ( ! empty( $read['photos'] ) ) {
			$num = (string) $row['billing_doc_num'];
			foreach ( ZEST_Estimate_Photos::mine( (array) $read['photos'], $uid ) as $url => $its ) {
				$media[] = ZEST_Estimate_Photos::keep_one( $url, $its, 'est-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $num ) . '-m' . substr( md5( $url ), 0, 10 ), $num, null, null, $uid, count( $media ) + 1 );
			}
			$media = array_values( array_filter( $media ) );
			$links = ZEST_Estimate_Photos::links( $media );
		}
		$at   = gmdate( 'Y-m-d\TH:i:s\Z' );
		$note = ZEST_Added_Measurements::build_note( array(
			'est_num'       => (string) $row['billing_doc_num'],
			'customer_name' => (string) ( $row['customer_name'] ?? '' ),
			'address'       => trim( (string) ( $row['customer_street'] ?? '' ) . ', ' . (string) ( $row['customer_city'] ?? '' ), ', ' ),
			'salesperson'   => (string) ( $row['salesperson'] ?? '' ),
			'added_by'      => class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::initials_of( $uid ) : '',
			'added_at'      => $at,
		), $items, $links );
		if ( '' === $note ) {
			return self::no( __( 'Nothing measured was found in that, so nothing was added.', 'zorderz' ) );
		}
		$note  = class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::cut( $note ) : $note;
		$note  = class_exists( 'ZDZ_Answer_Authority' ) && method_exists( 'ZDZ_Answer_Authority', 'sanitize_outbound' ) ? (string) ZDZ_Answer_Authority::sanitize_outbound( $note ) : $note;   // cleaned here, so that what is shown is what goes
		$tell = array_map( 'strval', (array) ( $read['warnings'] ?? array() ) );
		foreach ( (array) ( $read['rejected'] ?? array() ) as $r ) {   // what is not in the block is said, or a piece is missing in the shop
			$r = is_array( $r ) ? ( $r['text'] ?? ( $r['description'] ?? '' ) ) : $r;
			if ( is_scalar( $r ) && '' !== trim( (string) $r ) ) {
				/* translators: %s: words that were typed or read */
				$tell[] = sprintf( __( 'Not in it: "%s". Say it another way, or add it to your catalog.', 'zorderz' ), ZEST_Added_Measurements::one_line( (string) $r ) );
			}
		}
		$token = bin2hex( random_bytes( 16 ) );
		if ( ! set_transient( self::KEPT . $token, array( 'uid' => $uid, 'ref' => self::ref( $row ), 'words' => hash( 'sha256', $text ), 'note' => $note, 'at' => $at, 'media' => $media ), self::KEEP_S ) ) {
			return self::no( __( 'That could not be kept just now, so nothing can be added. Try again in a minute.', 'zorderz' ) );
		}
		return array( 'ok' => true, 'note' => $note, 'token' => $token, 'lines' => count( ZEST_Added_Measurements::note_item_lines( $items ) ), 'warnings' => array_values( $tell ) );
	}

	/* ------------------------------------------------------------------ written, once */

	private static function apply( array $row, int $uid ): array {
		$post  = static function ( string $k ): string {
			return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::estimate()
		};
		$token = (string) preg_replace( '/[^a-f0-9]/', '', $post( 'token' ) );
		$text  = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		return self::put( $row, $uid, $token, $text, $post( 'choice' ) );
	}

	/** What was shown under $token goes on the lead. $text: the words as they stand now (null: not asked), $choice: a lead's id or "new". */
	public static function put( array $row, int $uid, string $token, ?string $text, string $choice ): array {
		$kept = 32 === strlen( $token ) ? get_transient( self::KEPT . $token ) : false;
		if ( ! is_array( $kept ) || (int) $kept['uid'] !== $uid || $kept['ref'] !== self::ref( $row ) ) {
			return self::no( __( 'What you saw is not kept any more. Look at the measurements again, then add them.', 'zorderz' ), 'again' );
		}
		if ( null !== $text && ! hash_equals( (string) $kept['words'], hash( 'sha256', $text ) ) ) {
			return self::no( __( 'The words changed since the preview. Look at it again, then add it.', 'zorderz' ), 'again' );
		}
		global $wpdb;
		$site = md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . self::ref( $row ) );
		$lock = 'zest_meas_' . $site;   // one estimate, one at a time: two readings of it never make two leads
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( null !== $held && '0' === (string) $held ) {
			return self::no( __( 'Measurements are being added to this estimate right now. Give it a moment.', 'zorderz' ), 'busy' );
		}
		try {
			return self::put_locked( $row, $uid, $token, $choice );
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	private static function put_locked( array $row, int $uid, string $token, string $choice ): array {
		$kept = (array) get_transient( self::KEPT . $token );   // as the one before this one left it
		if ( ! empty( $kept['done'] ) ) {
			return array( 'ok' => true, 'added' => true, 'already' => true, 'message' => (string) $kept['done'] );
		}
		$full = self::with_customer( $row );
		$w    = self::lead_for( $full );
		if ( empty( $w['ok'] ) ) {
			return $w;
		}
		// The block's time is when it goes, so that of two readings the one added last stands. A second try keeps the first one's.
		if ( empty( $kept['sent'] ) ) {
			$now          = gmdate( 'Y-m-d\TH:i:s\Z' );
			$label        = ZEST_Added_Measurements::ADDED_AT_LABEL . ' ';
			$kept['note'] = str_replace( $label . $kept['at'], $label . $now, (string) $kept['note'] );
			$kept['at']   = $now;
			$kept['sent'] = 1;
			set_transient( self::KEPT . $token, $kept, self::KEEP_S );
		}
		$new = '';
		$got = array();
		if ( isset( $w['lead'] ) ) {
			$lead = $w['lead']['id'];
			if ( '' !== $choice && $choice !== $lead && ! ( 'new' === $choice && $lead === ZEST_Crm_Lead::id( get_transient( self::MADE . md5( self::ref( $row ) ) ) ) ) ) {
				return self::no( __( 'The CRM has a lead for this estimate now, and it is not the one you chose. Nothing was added. Open "Add measurements" again.', 'zorderz' ), 'changed' );
			}
		} elseif ( 'new' === $choice ) {
			$got = self::make( $full, $w['make'], (string) $kept['note'] );
			if ( empty( $got['ok'] ) ) {
				return $got;
			}
			$lead = $got['lead'];
			$new  = $lead;
		} elseif ( '' !== $choice && isset( $w['choose'][ $choice ] ) ) {
			$lead = $choice;
		} else {
			return self::no( __( 'No lead in the CRM names this estimate. Choose one of the customer\'s leads, or have one made.', 'zorderz' ), 'choose' );
		}
		if ( '' === $new || empty( $got['noted'] ) ) {
			$there = ZEST_Crm_Lead::read( $lead );
			if ( null === $there ) {
				return self::no( __( 'The CRM did not answer just now. Press it again in a minute: nothing is added twice.', 'zorderz' ), 'silent' );
			}
			if ( ! self::is_on( is_array( $there ) ? $there : array(), $kept ) && ! ZEST_Nutshell::add_lead_note( (int) $lead, (string) $kept['note'] ) ) {
				return self::no( __( 'The CRM did not take the note just now. Press it again in a minute: nothing is added twice.', 'zorderz' ), 'silent' );
			}
		}
		if ( (int) ( $row['id'] ?? 0 ) > 0 ) {
			if ( '' === trim( (string) ( $row['crm_lead_id'] ?? '' ) ) ) {
				ZEST_Crm_Lead::row( (int) $row['id'], $lead, '' !== $new ? (string) ( $got['contact'] ?? '' ) : '' );   // from now on the app knows its lead
			}
			ZEST_Estimate_Photos::on_row( (int) $row['id'], (array) ( $kept['media'] ?? array() ) );
		}
		$words        = '' !== $new ? __( 'A lead was made in the CRM, with the measurements on it. The estimate was not changed.', 'zorderz' ) : __( 'The measurements are on the lead. The estimate was not changed.', 'zorderz' );
		$kept['done'] = $words;
		set_transient( self::KEPT . $token, $kept, self::DONE_S );
		$lines = preg_match_all( '/\x{00D7} \d+$/mu', (string) $kept['note'] );
		error_log( 'Zorderz Estimates: measurements (' . (int) $lines . ' line(s)) were added to ' . self::ref( $row ) . ' on lead ' . $lead . ( '' !== $new ? ', made for it,' : '' ) . ' by user ' . $uid . '.' );
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			/* translators: %s: an estimate's number */
			ZDZ_Admin_Dashboard::log_action( $uid, 'estimate_measurements_added', sprintf( __( 'Measurements were added to estimate #%s, on its lead in the CRM. The estimate was not changed.', 'zorderz' ), (string) $row['billing_doc_num'] ), 'estimate-creator', array( 'lead' => $lead ) );
		}
		return array( 'ok' => true, 'added' => true, 'message' => $words );
	}

	/** Is this very block, its time and every row of it, on the lead already, from a try whose answer was lost? */
	private static function is_on( array $lead, array $kept ): bool {
		$lines = array_filter( array_map( 'trim', explode( "\n", (string) $kept['note'] ) ), 'strlen' );
		foreach ( ZEST_Added_Measurements::lead_note_bodies( $lead ) as $body ) {
			$plain = html_entity_decode( $body, ENT_QUOTES, 'UTF-8' );   // the CRM may give a note back as markup
			$has   = array_filter( $lines, static function ( $l ) use ( $body, $plain ) {
				return false !== strpos( $body, $l ) || false !== strpos( $plain, $l );
			} );
			if ( count( $has ) === count( $lines ) ) {
				return true;
			}
		}
		return false;
	}

	/** The lead the estimate never got, as one is made for a new estimate, with the measurements as its note. { ok, lead, contact, noted } */
	private static function make( array $row, array $plan, string $note ): array {
		if ( empty( $plan['ok'] ) ) {
			return self::no( (string) $plan['words'], 'whose' );
		}
		$key = md5( self::ref( $row ) );
		if ( get_transient( self::MAKING . $key ) ) {
			return self::no( __( 'A lead for this estimate was asked for some minutes ago and may be there already. Look in the CRM, then try again.', 'zorderz' ), 'making' );
		}
		$paper = ZEST_Estimate_Lead::told( $row );
		set_transient( self::MAKING . $key, 1, self::BUSY_S );
		$contact = '' !== $plan['contact'] ? $plan['contact'] : ZEST_Crm_Lead::contact( $paper['customer'] );
		$made    = '' !== $contact ? ZEST_Crm_Lead::make( array( 'contact' => $contact, 'number' => ltrim( trim( (string) $row['billing_doc_num'] ), '#' ), 'text' => $note ) + $paper ) : array( 'state' => 'none' );
		if ( 'made' !== $made['state'] ) {
			if ( 'none' === $made['state'] ) {
				delete_transient( self::MAKING . $key );
				return self::no( __( 'The CRM did not make the lead, so nothing was added. Try again in a minute.', 'zorderz' ), 'none' );
			}
			return self::no( __( 'The CRM did not say whether it made the lead. Look there in a few minutes, then try again.', 'zorderz' ), 'making' );
		}
		set_transient( self::MADE . $key, $made['lead_id'], self::DONE_S );
		delete_transient( self::MAKING . $key );
		return array( 'ok' => true, 'lead' => $made['lead_id'], 'contact' => $contact, 'noted' => $made['noted'] );
	}
}
