<?php
/**
 * ZEST_Lead_Stub - a lead that waits in the CRM becomes an estimate without a price, given to a salesperson: whoever goes there
 * opens it and puts the prices in. Asked for in the chat (estimate.stub), on the Leads tab, and in the Leads app
 * (zest_lead_to_stub), by the admin tier (the callers ask that).
 *
 *   find( words )              which lead is meant: its number, "the newest", or its customer's name, among the newest open ones
 *                              (ZEST_Lead_Queue::newest()). Only one that fits is taken; else the ones it could be are named
 *   taken( id )                has it an estimate that is still open? Then it gets no second one
 *   make( lead, person, uid )  reads the lead and its first contact, then makes the estimate as any other is made
 *                              (ZEST_Dashboard::create_core()): its row, the billing system, its Project. The lead stands on
 *                              the row from the start, and learns the estimate's number a moment later (ZEST_Lead_Queue::tell())
 *
 * One open estimate for a lead, two presses at once included (a named lock). One that was accepted, declined, or taken off the
 * lists is in nobody's way.
 *
 * The address is put right before it goes anywhere: a phone number, a postal code, or the town typed into the street go where
 * they belong, and a street that is only a number is left out, for a billing system may look a place up by it and fill in one
 * far away.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Lead_Stub {

	/** How many leads are named when it is not clear which is meant. */
	const NAMED = 5;

	private static function no( string $code, string $words, array $more = array() ): array {
		return array( 'ok' => false, 'code' => $code, 'error' => $words ) + $more;
	}

	/** Not from a copy of the site, nor for an account in Privacy View, and only with a CRM. */
	private static function refusal(): ?array {
		if ( ! ZEST_Crm_Lead::ready() ) {
			return self::no( 'no_crm', __( 'No CRM is connected, so there is no lead to make an estimate from.', 'zorderz' ) );
		}
		if ( ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) ) {
			return self::no( 'held', __( 'Nothing is written to the CRM from here.', 'zorderz' ) );
		}
		return null;
	}

	/* ------------------------------------------------------------------ which lead */

	/**
	 * @return array { ok, id, name, about: string[] what else there is to know it by } or { ok: false, code, error, candidates:
	 *               [ { id, name, number } ] }
	 */
	public static function find( string $said ): array {
		$no = self::refusal();
		if ( null !== $no ) {
			return $no;
		}
		$open = ZEST_Lead_Queue::newest();
		if ( null === $open ) {
			return self::no( 'silent', __( 'The CRM did not answer just now. Try again in a minute.', 'zorderz' ) );
		}
		$open = array_map( static function ( $l ) {
			return array( 'id' => (string) $l['id'], 'number' => ZEST_Lead_Queue::number_of( $l ), 'name' => ZEST_Lead_Queue::customer_name( $l ), 'words' => ZEST_Crm_Lead::lead_words( $l ) );
		}, $open );
		$has  = ZEST_Lead_Queue::estimates_of( array_column( $open, 'id' ) );
		$free = array_values( array_filter( $open, static function ( $l ) use ( $has ) {
			return ! isset( $has[ $l['id'] ] );
		} ) );
		$q = self::lower( ltrim( $said, '# ' ) );
		if ( '' === $q ) {
			return self::which( __( 'Which lead? The newest ones without an estimate are:', 'zorderz' ), $free );
		}
		if ( preg_match( '/^(?:the )?(?:newest|latest|most recent)(?: open)?(?: lead)?$/', $q ) ) {
			return $free ? self::the( $free[0] ) : self::no( 'none', __( 'Each of the newest open leads has an estimate already.', 'zorderz' ) );
		}
		if ( ctype_digit( $q ) ) {
			$hits = array_values( array_filter( $open, static function ( $l ) use ( $q ) {
				return $l['number'] === $q || $l['id'] === $q;
			} ) );
			return 1 === count( $hits ) ? self::the( $hits[0] )
				/* translators: %s: a lead's number */
				: self::which( sprintf( __( 'No open lead #%s is among the newest. The newest ones without an estimate are:', 'zorderz' ), $q ), $hits ? $hits : $free );
		}
		foreach ( array( 'same', 'begins', 'near' ) as $how ) {   // by the name: whole, how one of its words begins, one or two letters off
			$hits = array_values( array_filter( $open, static function ( $l ) use ( $q, $how ) {
				$n = self::lower( $l['name'] );
				return 'same' === $how ? $n === $q : ( 'begins' === $how ? false !== strpos( ' ' . $n, ' ' . $q ) : strlen( $q ) > 3 && strlen( $q ) < 200 && strlen( $n ) < 200 && levenshtein( $q, $n ) <= 2 );
			} ) );
			if ( 1 === count( $hits ) ) {
				return self::the( $hits[0] );
			}
			if ( $hits ) {
				/* translators: %s: a name */
				return self::which( sprintf( __( 'More than one of the newest leads fits "%s". Which one?', 'zorderz' ), trim( $said ) ), $hits );
			}
		}
		/* translators: %s: a name */
		return self::which( sprintf( __( 'No open lead among the newest fits "%s". The newest ones without an estimate are:', 'zorderz' ), trim( $said ) ), $free );
	}

	private static function the( array $l ): array {
		/* translators: %s: a lead's number */
		$about = array_filter( array( '' !== $l['number'] ? sprintf( __( 'Lead #%s', 'zorderz' ), $l['number'] ) : '', $l['words'] !== $l['name'] ? $l['words'] : '' ), 'strlen' );
		return array( 'ok' => true, 'id' => $l['id'], 'name' => $l['name'], 'about' => array_values( $about ) );
	}

	private static function which( string $words, array $leads ): array {
		$leads = array_slice( $leads, 0, self::NAMED );
		if ( ! $leads ) {
			return self::no( 'which_lead', __( 'No open leads are waiting in the CRM.', 'zorderz' ), array( 'candidates' => array() ) );
		}
		$names = array_map( static function ( $l ) {
			return $l['name'] . ( '' !== $l['number'] ? ' (#' . $l['number'] . ')' : '' );
		}, $leads );
		return self::no( 'which_lead', $words . ' ' . implode( ', ', $names ) . '.', array( 'candidates' => array_map( static function ( $l ) {
			return array_intersect_key( $l, array( 'id' => 1, 'name' => 1, 'number' => 1 ) );
		}, $leads ) ) );
	}

	private static function lower( string $s ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** Why this lead gets no estimate now: it has one that is still open. null: it has none. */
	public static function taken( string $id ): ?array {
		$has = ZEST_Lead_Queue::estimates_of( array( $id ), true );
		/* translators: %s: an estimate's number */
		return isset( $has[ $id ] ) ? self::no( 'has_one', sprintf( __( 'This lead already has estimate #%s, which is still open.', 'zorderz' ), $has[ $id ]['est_num'] ), array( 'number' => $has[ $id ]['est_num'] ) ) : null;
	}

	/* ------------------------------------------------------------------ made */

	/**
	 * @param array|null $who a row of ZEST_Dashboard::assignable_people(), null: nobody yet
	 * @return array { ok, number, id, row_id, customer_name, assignee, appt_label, message } or { ok: false, code, error, number? }
	 */
	public static function make( string $lead_id, ?array $who, int $uid ): array {
		$no = self::refusal();
		$id = ZEST_Crm_Lead::id( $lead_id );
		if ( null !== $no || '' === $id ) {
			return $no ?? self::no( 'which_lead', __( 'Which lead?', 'zorderz' ) );
		}
		if ( null !== $who && '' === (string) ( $who['initials'] ?? '' ) ) {
			/* translators: %s: a person */
			return self::no( 'no_code', sprintf( __( '%s has no initials on their profile yet, so the estimate could not say whose it is. Add them, then try again.', 'zorderz' ), (string) ( $who['name'] ?? '' ) ) );
		}
		global $wpdb;
		$lock = 'zest_lead_stub_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $id );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( null !== $held && '0' === (string) $held ) {
			return self::no( 'busy', __( 'An estimate is being made from this lead right now. Give it a moment.', 'zorderz' ) );
		}
		try {
			return self::make_locked( $id, $who, $uid );
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	private static function make_locked( string $id, ?array $who, int $uid ): array {
		$has = self::taken( $id );
		if ( null !== $has ) {
			return $has;
		}
		$lead = ZEST_Crm_Lead::read( $id );
		if ( ! is_array( $lead ) ) {
			return null === $lead ? self::no( 'silent', __( 'The CRM did not answer just now. Nothing was made. Try again in a minute.', 'zorderz' ) ) : self::no( 'which_lead', __( 'The CRM has no such lead.', 'zorderz' ) );
		}
		$contact  = (string) ( ZEST_Added_Measurements::lead_contact_ids( $lead )[0] ?? '' );
		$customer = '' !== $contact ? ZEST_Crm_Lead::customer( $contact ) : array();
		if ( null === $customer ) {
			return self::no( 'silent', __( 'The CRM did not answer just now. Nothing was made. Try again in a minute.', 'zorderz' ) );
		}
		$customer         = self::right_address( $customer );
		$customer['name'] = '' !== $customer['name'] ? $customer['name'] : ZEST_Lead_Queue::customer_name( array( 'contacts' => $lead['contacts'] ?? array() ) );
		if ( '' === $customer['name'] ) {
			return self::no( 'no_customer', __( 'This lead has no customer\'s name. Add a contact to it in the CRM first.', 'zorderz' ) );
		}
		$appt = ZEST_Lead_Queue::appt_label( ZEST_Lead_Queue::appointments( array( array( 'id' => $id ) + $lead ) )[ $id ] ?? '' );
		$line = ZEST_Making::stub_line();
		$item = self::item_of( $lead );
		$from = 'Made from lead ' . $id . ' in the CRM' . ( '' !== ZEST_Crm_Lead::lead_words( $lead ) ? ': ' . ZEST_Crm_Lead::lead_words( $lead ) : '' ) . '.' . self::source( $lead );
		$made = ZEST_Dashboard::create_core( array(
			'customer'       => $customer,
			'customer_name'  => $customer['name'],
			'customer_email' => $customer['email'],
			'line_items'     => array( array( 'description' => $line['name'], 'sub_description' => '' !== $item['name'] ? trim( $item['name'] . "\n" . ( $line['own'] ? $line['text'] : '' ) ) : $line['text'], 'quantity' => 1, 'unit_price' => 0 ) ),
			/* translators: %s: a day and a time */
			'notes'          => '' !== $appt ? sprintf( __( 'Appointment: %s', 'zorderz' ), $appt ) : '',
			'reference'      => '' !== $customer['zip'] . $item['code'] && class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::format_reference( array( 'postal' => $customer['zip'], 'category' => $item['code'] ) ) : '',
			'input_text'     => $from,
			'zero_ok'        => true,
		), $uid, array(
			'initials'      => null !== $who ? (string) $who['initials'] : '',
			'parenthetical' => null !== $who ? (string) get_user_meta( (int) $who['id'], 'zdz_user_parenthetical', true ) : '',
			'user_id'       => null !== $who ? (int) $who['id'] : 0,
			'lead'          => $id,
			'contact'       => $contact,
		) );
		if ( empty( $made['ok'] ) ) {
			return self::no( 'not_saved', (string) ( $made['error'] ?? '' ) );
		}
		$name = null !== $who ? $who['name'] . ' (' . $who['initials'] . ')' : __( 'nobody yet', 'zorderz' );
		ZEST_Lead_Queue::made( (int) $made['row_id'], 0, $id, (string) $made['number'], $uid );
		if ( class_exists( '\Zorderz\ZDZ_Admin_Dashboard' ) && method_exists( '\Zorderz\ZDZ_Admin_Dashboard', 'log_action' ) ) {
			\Zorderz\ZDZ_Admin_Dashboard::log_action( $uid, 'estimate_created', sprintf( 'Made estimate #%s from CRM lead %s, assigned to %s', $made['number'], $id, $name ), 'estimate-creator', array( 'estimate' => (int) $made['row_id'], 'crm_lead_id' => $id ) );
		}
		return array(
			'ok'            => true,
			'number'        => (string) $made['number'],
			'id'            => (string) $made['id'],
			'row_id'        => (int) $made['row_id'],
			'customer_name' => $customer['name'],
			'assignee'      => $name,
			'appt_label'    => $appt,
			'message'       => (string) ( $made['message'] ?? '' ),
		);
	}

	/** Where the lead came from, as the CRM says it, for the team: it stands with what the estimate was made from. */
	private static function source( array $lead ): string {
		foreach ( is_array( $lead['sources'] ?? null ) ? $lead['sources'] : array() as $s ) {
			$n = is_array( $s ) ? ( $s['name'] ?? '' ) : $s;
			if ( is_scalar( $n ) && '' !== trim( (string) $n ) ) {
				return ' Source: ' . ZEST_Added_Measurements::one_line( (string) $n ) . '.';
			}
		}
		return '';
	}

	/**
	 * What the lead is about, by the pipeline it stands in: the catalog item whose leads go there (Zorderz, Settings,
	 * "Pipelines"), its name and the code it has in a reference. Both '' when nothing says so, or more than one item does.
	 */
	private static function item_of( array $lead ): array {
		$none = array( 'name' => '', 'code' => '' );
		$map  = (array) ( ( (array) apply_filters( 'zdz_crm_mappings', array() ) )['pipelines'] ?? array() );
		$on   = $map && class_exists( 'ZDZ_Item_Engine' ) ? ZEST_Crm_Lead::pipeline_of( $lead ) : array( 'id' => '', 'name' => '' );
		$is   = array_filter( array( $on['id'], self::lower( $on['name'] ) ), 'strlen' );
		$hit  = array();
		foreach ( $is ? $map : array() as $item => $to ) {
			$its = is_array( $to ) && is_scalar( $to['external_id'] ?? null ) ? self::lower( (string) $to['external_id'] ) : '';
			if ( '' !== $its && in_array( $its, $is, true ) ) {
				$hit[] = (string) $item;
			}
		}
		$it = 1 === count( $hit ) ? ZDZ_Item_Engine::get( $hit[0] ) : null;
		return is_array( $it ) ? array( 'name' => trim( (string) ( $it['display_name'] ?? '' ) ), 'code' => is_scalar( $it['attributes']['reference_code'] ?? null ) ? trim( (string) $it['attributes']['reference_code'] ) : '' ) : $none;
	}

	/** See the header. */
	public static function right_address( array $c ): array {
		$c     += array_fill_keys( array( 'name', 'email', 'phone', 'street', 'city', 'state', 'zip' ), '' );
		$phone  = '/(?<![\d#-])(?:\+\d{1,3}[\s.-]?)?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]\d{4}(?!\d)/';
		if ( ( ! class_exists( 'ZDZ_Postcode' ) || ZDZ_Postcode::zip() ) && preg_match( $phone, $c['street'], $m ) ) {
			$c['phone']  = '' !== trim( $c['phone'] ) ? $c['phone'] : trim( $m[0] );
			$c['street'] = trim( (string) preg_replace( array( $phone, '/\s{2,}/' ), array( ' ', ' ' ), $c['street'] ), " \t,.;" );
		}
		if ( class_exists( 'ZDZ_Postcode' ) && preg_match( '/\p{L}/u', $c['street'] ) ) {
			list( $code, $left ) = ZDZ_Postcode::at_end( $c['street'] );
			if ( '' !== $code && ( '' === $c['zip'] || ZDZ_Postcode::key( $c['zip'] ) === $code ) ) {
				$c['zip'] = '' !== $c['zip'] ? $c['zip'] : ZDZ_Postcode::show( $code );
				// the town before it, with or without its state; a state alone only after a comma, for "Ct" is also a street
				$state = '' !== $c['state'] ? preg_quote( $c['state'], '/' ) : '(?!)';
				$town  = '' !== $c['city'] ? '[,\s]+' . preg_quote( $c['city'], '/' ) . '(?:[,\s]+' . $state . ')?|' : '';
				$c['street'] = trim( (string) preg_replace( '/(?:' . $town . ',\s*' . $state . ')\.?\s*$/iu', '', $left ), " \t,." );
			}
		}
		if ( preg_match( '/^\d{1,9}$/', trim( $c['street'] ) ) ) {
			$c['street'] = '';
		}
		return $c;
	}
}
