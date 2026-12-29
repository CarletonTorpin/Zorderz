<?php
/**
 * ZEST_Client_Contacts - the read verb `clients.contacts`: a billing customer's name, email, phones and address, from
 * this site's own copy of the billing system's client list (ZEST_Client_Index), for another app.
 *
 * Surveys needs each paid customer's email while a person waits. Asking the billing system one customer at a time stops
 * a whole batch whenever that system is slow or down, and this app already keeps the list. The owner of the data
 * publishes the verb; the other app asks the platform's registry and never reads this app's table.
 *
 *   ZDZ_Capabilities::invoke( 'clients.contacts', array( 'ids' => array( 5001, 5002 ) ) )
 *   { success, verb, source, from: 'client copy', as_of, last_full, count,
 *     clients: { 5001: { fname, lname, organization, email, mob_phone, home_phone, bus_phone, p_street, p_street2,
 *                        p_city, p_province, p_code, vis_state, street2_phone } },
 *     missing: [ 5002 ] }
 *
 * as_of is the copy's last pass; last_full its last WHOLE sweep, the one that says how old the copy is. How old is too
 * old is the asker's own limit.
 *
 * Who gets an answer (the people Estimates' own look-up shows everyone's details to, who also have the asking app):
 *   the administrator tier, and the office role, each with "view others' data"     the asked customers
 *   a salesperson, the shop, an administrator without "view others' data"          refused: tier
 *   the shared device, an account in Privacy View, nobody signed in                refused: kiosk, privacy, signed_out
 *   anyone, before the copy's first whole sweep                                    not ready (the asker reads the
 *                                                                                  billing system itself)
 *
 * It never calls the billing system, never writes, never logs a name, email, phone or address, and gives no field
 * beyond FIELDS. A read that failed is an error, never an empty answer.
 *
 * Access codes never leave. Every field but a plain email address goes through the platform's code cutter here, field by
 * field: an address line is where a gate code is written. A plain email address is given as stored, because an address
 * such as "pin1234@example.com" only looks like a code and cutting it would hand the asker a made-up address. For the
 * same reason the verb's name does not start with `estimate.`: ZEST_Sealed::guard_verbs() cuts whole answers of those.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Client_Contacts {

	const VERB = 'clients.contacts';

	/** The app whose people may ask. */
	const APP = 'surveys';

	/** The most customers one ask may name. More is refused, never cut short. */
	const MAX_IDS = 500;

	/** The registry's tier words the verb answers: the office comes as 'operator'. Never sales, never a viewer. */
	const TIERS       = array( 'operator', 'admin' );
	const OFFICE_ROLE = 'zdz_operator';

	/** The fields given, as the copy keeps them. */
	const FIELDS = array( 'fname', 'lname', 'organization', 'email', 'mob_phone', 'home_phone', 'bus_phone', 'p_street', 'p_street2', 'p_city', 'p_province', 'p_code', 'vis_state' );

	/** Phone boxes: when the cutter changed one, only the whole phone number left in it is given. */
	const PHONE_FIELDS = array( 'mob_phone', 'home_phone', 'bus_phone' );

	public static function init(): void {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
	}

	public static function register( $caps ) {
		$caps               = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'verb'          => self::VERB,
			'provider'      => 'estimate-creator',
			'app'           => self::APP,
			'tier'          => 'staff',
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'outside'       => false,
			'needs_app'     => true,
			'summary'       => 'For Surveys: name, email, phones and billing address of up to ' . self::MAX_IDS . ' billing customers by their billing id, from the site\'s client copy. Office staff and administrators who have Surveys and may view others\' data; never a salesperson, the shared device or an account in Privacy View. Refused until the copy has finished its first sweep.',
			'callback'      => array( __CLASS__, 'from_capability' ),
		);
		return $caps;
	}

	/** The verb. user_id, tier and is_kiosk are stamped by the registry, never taken from the asker; `ids` is the asker's. */
	public static function from_capability( $args = array() ): array {
		$args = is_array( $args ) ? $args : array();
		$uid  = (int) ( $args['user_id'] ?? 0 );
		$tier = (string) ( $args['tier'] ?? '' );
		if ( $uid <= 0 ) {
			return self::refuse( 'signed_out' );
		}
		if ( ! empty( $args['is_kiosk'] ) || 'kiosk' === $tier || ZEST_Access::is_kiosk( $uid ) ) {
			return self::refuse( 'kiosk' );
		}
		if ( ! in_array( $tier, self::TIERS, true ) || ! self::sees_everyone( $uid ) ) {
			return self::refuse( 'tier' );
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return self::refuse( 'privacy' );
		}
		return self::answer( $args['ids'] ?? array() );
	}

	/** The administrator tier, or the office role; either only while the person may view others' data. */
	private static function sees_everyone( int $uid ): bool {
		if ( ZEST_Access::is_admin_tier( $uid ) ) {
			return true;
		}
		$u = get_userdata( $uid );
		if ( ! $u || ! in_array( self::OFFICE_ROLE, (array) $u->roles, true ) ) {
			return false;
		}
		return ! class_exists( 'ZDZ_Data_Permissions' ) || ! method_exists( 'ZDZ_Data_Permissions', 'can' ) || ZDZ_Data_Permissions::can( $uid, 'view_others_data' );
	}

	/** The ids asked for: positive whole numbers (ints or digit strings), each once, in the order asked. */
	public static function ids( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $v ) {
			if ( is_string( $v ) && 1 === preg_match( '/\A\s*\d{1,19}\s*\z/', $v ) ) {
				$v = (int) trim( $v );
			}
			if ( is_int( $v ) && $v > 0 ) {
				$out[ $v ] = $v;
			}
		}
		return array_values( $out );
	}

	/** The answer, for an asker already allowed. */
	public static function answer( $raw_ids ): array {
		try {
			$ids = self::ids( $raw_ids );
			if ( count( $ids ) > self::MAX_IDS ) {
				return self::not_now( 'too many', sprintf( 'At most %d customers may be asked for at once.', self::MAX_IDS ) );
			}
			if ( ! class_exists( 'ZEST_Client_Index' ) ) {
				return self::not_now( 'no index', 'The client copy is not part of this version.' );
			}
			if ( ! ZEST_Client_Index::ready() ) {
				return self::not_now( 'not ready', 'The client copy has not finished reading the billing system\'s client list yet.' );
			}
			$by = $ids ? self::rows( $ids ) : array();
			if ( null === $by ) {
				return self::not_now( 'error', 'The client copy could not be read.' );
			}
			$clients = array();
			$missing = array();
			foreach ( $ids as $id ) {
				if ( isset( $by[ $id ] ) ) {
					$clients[ $id ] = self::given( $by[ $id ] );
				} else {
					$missing[] = $id;
				}
			}
			$state = ZEST_Client_Index::state();
			return array(
				'success'   => true,
				'verb'      => self::VERB,
				'source'    => 'estimate-creator',
				'from'      => 'client copy',
				'as_of'     => (int) $state['last_pass'] > 0 ? (int) $state['last_pass'] : null,
				'last_full' => (int) $state['last_full'] > 0 ? (int) $state['last_full'] : null,
				'count'     => count( $clients ),
				'clients'   => $clients,
				'missing'   => $missing,
			);
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: the client copy could not be read for ' . self::VERB . ' (' . get_class( $e ) . ').' );
			return self::not_now( 'error', 'The client copy could not be read.' );
		}
	}

	/** The asked rows of the copy by id; null when they could not be read. */
	private static function rows( array $ids ): ?array {
		global $wpdb;
		$cols = 'client_id, ' . implode( ', ', self::FIELDS );
		$ph   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . $cols . ' FROM ' . ZEST_Client_Index::table() . " WHERE client_id IN ( {$ph} )", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column names, the app's own table and one %d per id
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$by = array();
		foreach ( $rows as $r ) {
			$by[ (int) $r['client_id'] ] = $r;
		}
		return $by;
	}

	/** One customer as the verb gives it. */
	private static function given( array $row ): array {
		$out = array();
		foreach ( self::FIELDS as $f ) {
			if ( 'vis_state' === $f ) {
				$out[ $f ] = (int) $row[ $f ];
				continue;
			}
			$v   = (string) $row[ $f ];
			$cut = self::cut( $v );
			if ( 'email' === $f ) {
				$out[ $f ] = self::plain_email( $v ) ? $v : $cut;
			} elseif ( in_array( $f, self::PHONE_FIELDS, true ) ) {
				$out[ $f ] = $cut === $v ? $v : self::phone_in( $cut );
			} else {
				$out[ $f ] = $cut;
			}
		}
		$out['street2_phone'] = self::phone_in( $out['p_street2'] );   // read after the line's cut
		return $out;
	}

	private static function cut( string $v ): string {
		return '' !== $v && class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::cut( $v ) : $v;
	}

	/** One plain email address and nothing else: no second address, no words, no quoted or commented part. */
	public static function plain_email( string $s ): bool {
		return '' !== $s && 1 !== preg_match( '/[\s,;<>\[\]"():]/', $s ) && 1 === preg_match( '/\.(?:[A-Za-z]{2,}|xn--[A-Za-z0-9-]+)\z/', $s )
			&& false !== filter_var( $s, FILTER_VALIDATE_EMAIL );
	}

	/**
	 * The first WHOLE phone number in a text, or '': ten digits as a person writes them (an optional +1), or a number
	 * written with its country code. Never digits taken from inside a longer number.
	 */
	public static function phone_in( string $s ): string {
		$intl = '\+[1-9]\d{0,2}(?:[\s().-]*\d){6,12}(?!\d)';
		return 1 === preg_match( '/' . $intl . '|' . ZEST_Contract_Address::PHONE . '/i', $s, $m ) ? trim( $m[0] ) : '';
	}

	private static function refuse( string $why ): array {
		return array( 'success' => false, 'denied' => true, 'reason' => $why, 'verb' => self::VERB );
	}

	private static function not_now( string $code, string $why ): array {
		return array( 'success' => false, 'reason' => $code, 'error' => $why, 'verb' => self::VERB );
	}
}
