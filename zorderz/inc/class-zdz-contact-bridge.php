<?php
/**
 * A customer's contact details, asked for by name: the home page's contact card, and the registry's contact.lookup.
 *
 * It reads the connected services through Core's own clients: ZDZ_Core_FreshBooks (phone, email, address, and the
 * salesperson initials that say whose customer it is) and ZDZ_Core_Nutshell (to fill what is missing).
 *
 * The signed-in person decides what comes back, and is asked here, never taken from the caller. A refusal is an
 * answer too: success, a sentence that says why, and no contact details.
 *
 * DISCLOSURE (what fields are returned), by tier:
 *   - kiosk (zdz_general / shared device): NAME + CITY ONLY. No phone/email/address.
 *   - every other logged-in tier: full contact info (subject to SCOPE below).
 *
 * SCOPE (whose contact a person may see):
 *   A requester may see a customer's full contact when ANY of:
 *     (a) the requester is admin/owner (sees anyone), OR
 *     (b) the customer is on the requester's OWN lead/job, OR
 *     (c) the requester SHARES the job — determined by the billing system's salesperson
 *         INITIALS on the customer's invoices/estimates. Initials like "(AB)" +
 *         "(CD)" (or composite "(AB/CD)", "(AB, CD)", "(AB & CD)") mean both reps
 *         are attached and BOTH may see that customer's data.
 *   The requester's own initials are their party code (the commission plan's),
 *   else their profile's salesperson code (ZDZ_Salesperson_Code). When no
 *   relationship exists and the requester isn't admin, the bridge returns
 *   denied:true with a polite message and no data.
 *
 * @package ZorderzTheme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Contact_Bridge {

	/**
	 * Is anything connected that knows customers?
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		$ns_ok = class_exists( 'ZDZ_Core_Nutshell' )
			&& ( ! method_exists( 'ZDZ_Core_Nutshell', 'is_configured' )
				|| ( new \ZDZ_Core_Nutshell() )->is_configured() );
		$fb_ok = class_exists( 'ZDZ_Core_FreshBooks' )
			&& ( ! method_exists( 'ZDZ_Core_FreshBooks', 'is_configured' )
				|| ( new \ZDZ_Core_FreshBooks() )->is_configured() );
		return $ns_ok || $fb_ok;
	}

	/**
	 * Look a customer up for the person asking.
	 *
	 * @param array $payload {
	 *     @type string $query              REQUIRED. The customer name as spoken.
	 *     @type string $tier               Caller's resolved tier (for disclosure).
	 *     @type bool   $is_kiosk           Whether this is the shared device.
	 *     @type int    $requesting_user_id The person asking, when nobody is signed in (a scheduled run).
	 * }
	 * @return array {
	 *     @type bool   $success   Always present. True even for a denial/clarify.
	 *     @type bool   $denied    True when scope/permission forbids disclosure.
	 *     @type bool   $needs_clarify True when the name was ambiguous/empty.
	 *     @type string $message   Human-readable message (the answer on denial/clarify).
	 *     @type string $error     Hard-failure text (config/parse), else ''.
	 *     @type array  $contact   { name, company, phone, email, address, city, zip,
	 *                               nutshell_url, freshbooks_client_id, sources{} }
	 *                             — populated fields only; redacted per tier.
	 *     @type string $source    Always 'zdz_contact_bridge'.
	 * }
	 */
	public static function lookup_for_zana( array $payload ): array {
		$result = array(
			'success'       => true,
			'denied'        => false,
			'needs_clarify' => false,
			'message'       => '',
			'error'         => '',
			'contact'       => array(),
			'source'        => 'zdz_contact_bridge',
		);

		$query          = trim( (string) ( $payload['query'] ?? '' ) );
		// The signed-in person wins over the payload. Only with no session (a cron run) is the caller's id used, so a
		// payload can never borrow someone else's rights.
		$session_uid    = (int) get_current_user_id();
		$requesting_uid = $session_uid > 0 ? $session_uid : (int) ( $payload['requesting_user_id'] ?? 0 );
		$is_kiosk       = self::resolve_is_kiosk( $payload, $requesting_uid );

		if ( $query === '' ) {
			$result['needs_clarify'] = true;
			$result['message']       = 'Which customer should I look up?';
			return $result;
		}

		if ( ! self::is_available() ) {
			$result['error'] = 'Contact lookup is not available: neither your CRM nor your billing system is connected.';
			return $result;
		}

		// Find the customer; never guess between two. The shared device only ever gets a name and a town, so whose
		// customer it is (years of documents to read) is not looked up for it.
		$record = self::resolve_contact( $query, ! $is_kiosk );
		if ( ! empty( $record['several'] ) ) {
			$result['needs_clarify'] = true;
			$result['message']       = preg_match( '/\S\s+\S/', $query )
				/* translators: %s: the name that was asked for */
				? sprintf( __( 'Several customers fit "%s". Ask in Chat, and say the town or the street too.', 'zorderz' ), $query )
				/* translators: %s: the family name that was asked for */
				: sprintf( __( 'Several customers are called "%s". What is the first name?', 'zorderz' ), $query );
			return $result;
		}
		if ( empty( $record ) ) {
			$result['needs_clarify'] = true;
			$result['message']       = 'I couldn\'t find a customer matching "' . $query . '". Could you give me their full name?';
			return $result;
		}

		// Is the record found surely the person asked for? If not, a name and a town only, never somebody else's phone
		// or address (full_disclosure_ok() has the rule).
		$full_ok = self::full_disclosure_ok( $query, (string) ( $record['name'] ?? '' ) );

		// ── DISCLOSURE: kiosk gets name + city ONLY, regardless of scope ──
		if ( $is_kiosk ) {
			$result['contact'] = array(
				'name' => $record['name'],
				'city' => $record['city'],
			);
			$result['message'] = 'On this shared device I can only show the customer name and city. Sign in on your own device for full contact details.';
			return $result;
		}

		// ── PRECISION GATE: a low-confidence match is name + city ONLY. ──
		if ( ! $full_ok ) {
			$result['closest_match'] = true;
			$result['asked']         = $query;
			$result['contact']       = array(
				'name' => $record['name'],
				'city' => $record['city'],
			);
			$city              = (string) ( $record['city'] ?? '' );
			$result['message'] = 'The closest customer I found is ' . $record['name']
				. ( $city !== '' ? ' (' . $city . ')' : '' )
				. ', but it may be a different person than "' . $query . '". Open it in chat to confirm before using their contact details.';
			return $result;
		}

		// ── SCOPE: may this requester see this customer's full contact? ──
		$scope = self::check_scope( $record, $requesting_uid );
		if ( ! $scope['allowed'] ) {
			$result['denied']  = true;
			$result['message'] = $scope['message'];
			// On denial we still confirm the customer EXISTS by name+city (no PII),
			// so the user knows the lookup worked but isn't theirs to see.
			$result['contact'] = array(
				'name' => $record['name'],
				'city' => $record['city'],
			);
			return $result;
		}

		// ── Full disclosure (populated fields only; never fabricate) ──
		$result['contact'] = array_filter( array(
			'name'                 => $record['name'],
			'company'              => $record['company'],
			'phone'                => $record['phone'],
			'email'                => $record['email'],
			'address'              => $record['address'],
			'city'                 => $record['city'],
			'zip'                  => $record['zip'],
			'nutshell_url'         => $record['nutshell_url'],
			'freshbooks_client_id' => $record['freshbooks_client_id'],
			'sources'              => $record['sources'],
		), function ( $v ) {
			return $v !== '' && $v !== null && $v !== array();
		} );

		if ( $record['phone'] === '' && $record['email'] === '' ) {
			$result['message'] = 'Found ' . $record['name'] . ', but no phone or email is on file.';
		}

		return $result;
	}

	/**
	 * Resolve + MERGE a contact from Nutshell (primary) and FreshBooks
	 * (corroboration). Returns a normalized record, or [] when not confidently
	 * found, or { several: true } when the name fits more than one customer.
	 * Prefers non-empty fields; records the source of phone/email/address.
	 *
	 * @param string $query
	 * @return array
	 */
	private static function resolve_contact( string $query, bool $need_codes = true ): array {
		$rec = array(
			'name'                 => '',
			'company'              => '',
			'phone'                => '',
			'email'                => '',
			'address'              => '',
			'city'                 => '',
			'zip'                  => '',
			'nutshell_url'         => '',
			'freshbooks_client_id' => '',
			'sp_codes'             => array(),   // initials attached to this customer
			'sources'              => array(),
		);
		$found = false;

		// ── FreshBooks first: it carries the salesperson initials we need for
		//    scope, plus reliable billing phone/email/address. ──
		$fb_client = self::resolve_freshbooks_client( $query );
		if ( ! empty( $fb_client['several'] ) ) {
			return array( 'several' => true );   // the CRM may know only one of them: that would be a guess
		}
		if ( ! empty( $fb_client ) ) {
			$found = true;
			$fname = trim( (string) ( $fb_client['fname'] ?? '' ) );
			$lname = trim( (string) ( $fb_client['lname'] ?? '' ) );
			$org   = trim( (string) ( $fb_client['organization'] ?? '' ) );
			$rec['name']    = trim( $fname . ' ' . $lname );
			if ( $rec['name'] === '' ) { $rec['name'] = $org; }
			$rec['company'] = $org;

			// FreshBooks names the mobile phone `mob_phone`, and an email may stand in the contacts list, the user name, or
			// pref_email.
			$fb_phone = trim( (string) ( $fb_client['mob_phone'] ?? $fb_client['home_phone'] ?? $fb_client['bus_phone'] ?? $fb_client['mobile_phone'] ?? '' ) );
			$fb_email = self::extract_fb_email( $fb_client );
			if ( $fb_phone !== '' ) { $rec['phone'] = $fb_phone; $rec['sources']['phone'] = 'freshbooks'; }
			if ( $fb_email !== '' ) { $rec['email'] = $fb_email; $rec['sources']['email'] = 'freshbooks'; }

			// Address: primary p_* fields (with p_street2), falling back to shipping s_*.
			$street = trim( (string) ( $fb_client['p_street'] ?? '' ) . ' ' . (string) ( $fb_client['p_street2'] ?? '' ) );
			$city   = trim( (string) ( $fb_client['p_city'] ?? '' ) );
			$prov   = trim( (string) ( $fb_client['p_province'] ?? '' ) );
			$code   = trim( (string) ( $fb_client['p_code'] ?? '' ) );
			if ( $city === '' && ! empty( $fb_client['s_city'] ) ) {
				$street = trim( (string) ( $fb_client['s_street'] ?? '' ) . ' ' . (string) ( $fb_client['s_street2'] ?? '' ) );
				$city   = trim( (string) ( $fb_client['s_city'] ?? '' ) );
				$prov   = trim( (string) ( $fb_client['s_province'] ?? '' ) );
				$code   = trim( (string) ( $fb_client['s_code'] ?? '' ) );
			}
			// FreshBooks sometimes appends the phone onto the street string; if we
			// still have no phone, salvage a phone-looking tail from the street.
			if ( $fb_phone === '' && $street !== '' && preg_match( '/(\+?\d[\d\-\.\(\) ]{7,}\d)\s*$/', $street, $pm ) ) {
				$rec['phone'] = trim( $pm[1] ); $rec['sources']['phone'] = 'freshbooks';
				$street = trim( preg_replace( '/\s*\+?\d[\d\-\.\(\) ]{7,}\d\s*$/', '', $street ) );
			}
			$rec['city'] = $city;
			$rec['zip']  = $code;
			$addr_parts  = array_filter( array( $street, $city, trim( $prov . ' ' . $code ) ) );
			if ( ! empty( $addr_parts ) ) {
				$rec['address'] = implode( ', ', $addr_parts );
				$rec['sources']['address'] = 'freshbooks';
			}
			if ( ! empty( $fb_client['id'] ) ) { $rec['freshbooks_client_id'] = (string) $fb_client['id']; }

			// Salesperson initials attached to this customer (drives scope).
			// Skipped on kiosk ($need_codes false) — scope is never evaluated there.
			if ( $need_codes ) {
				$rec['sp_codes'] = self::collect_sp_codes_for_client( $fb_client );
			}
		}

		// ── Nutshell corroboration: fill gaps; prefer to keep FreshBooks values. ──
		//    Only for the same person: the two systems are searched apart, and may each have found somebody else.
		$ns_contact = self::resolve_nutshell_contact( $query );
		if ( ! empty( $ns_contact ) && '' !== $rec['name'] && ! in_array( self::closeness( $rec['name'], array( 'organization' => (string) $ns_contact['name'] ) + self::split_name( (string) $ns_contact['name'] ) ), array( 'exact', 'strong' ), true ) ) {
			$ns_contact = array();
		}
		if ( ! empty( $ns_contact ) ) {
			$found = true;
			if ( $rec['name'] === '' && ! empty( $ns_contact['name'] ) ) {
				$rec['name'] = trim( (string) $ns_contact['name'] );
			}
			if ( $rec['phone'] === '' && ! empty( $ns_contact['phone'] ) ) {
				$rec['phone'] = trim( (string) $ns_contact['phone'] );
				$rec['sources']['phone'] = 'nutshell';
			}
			if ( $rec['email'] === '' && ! empty( $ns_contact['email'] ) ) {
				$rec['email'] = trim( (string) $ns_contact['email'] );
				$rec['sources']['email'] = 'nutshell';
			}
			if ( $rec['city'] === '' && ! empty( $ns_contact['city'] ) ) {
				$rec['city'] = trim( (string) $ns_contact['city'] );
			}
			if ( ! empty( $ns_contact['url'] ) ) {
				$rec['nutshell_url'] = (string) $ns_contact['url'];
			}
		}

		return $found ? $rec : array();
	}

	/**
	 * FreshBooks clients whose name is like this one: search[user_like] looks at every name field, and include[]=contacts
	 * brings phone and email. When no active client answers, the archived ones (vis_state 2) are asked.
	 *
	 * @param \ZDZ_Core_FreshBooks $fb
	 * @param string              $name
	 * @param int                 $limit
	 * @return array
	 */
	private static function fb_search_clients( $fb, string $name, int $limit = 10 ): array {
		$name = trim( $name );
		if ( $name === '' ) {
			return array();
		}
		$resp = $fb->get_clients( array(
			'search[user_like]' => $name,
			'include[]'         => 'contacts',
			'per_page'          => $limit,
		) );
		$clients = $resp['response']['result']['clients'] ?? ( $resp['response']['result']['client'] ?? array() );

		// Retry archived (vis_state=2) — a separate pool FreshBooks excludes by default.
		if ( ( ! is_array( $clients ) || empty( $clients ) ) ) {
			$resp = $fb->get_clients( array(
				'search[user_like]' => $name,
				'search[vis_state]' => 2,
				'include[]'         => 'contacts',
				'per_page'          => $limit,
			) );
			$clients = $resp['response']['result']['clients'] ?? ( $resp['response']['result']['client'] ?? array() );
		}
		return is_array( $clients ) ? array_values( $clients ) : array();
	}

	/**
	 * The one FreshBooks client a name means, or { several: true } when it means more than one, or [].
	 *
	 * What is found under the name as it was said is ranked by closeness (closeness()). Unless one is the name itself, the
	 * other spellings the business listed are searched too, and all of them are ranked together: a hit that only sounds
	 * alike never hides the right one, nor stands in for it.
	 */
	private static function resolve_freshbooks_client( string $query ): array {
		if ( ! class_exists( 'ZDZ_Core_FreshBooks' ) ) {
			return array();
		}
		$fb = new \ZDZ_Core_FreshBooks();
		if ( method_exists( $fb, 'is_configured' ) && ! $fb->is_configured() ) {
			return array();
		}
		$query = trim( $query );
		list( 'fname' => $fname, 'lname' => $lname ) = self::split_name( $query );

		// search[user_like] bears a slip in the name and returns whole clients; search[lname] does neither. Nothing for the
		// whole name: the last name alone, then the first.
		$clients = self::fb_search_clients( $fb, $query, 10 );
		if ( ! $clients && '' !== $fname ) {
			$clients = self::fb_search_clients( $fb, $lname, 10 );
			$clients = $clients ? $clients : self::fb_search_clients( $fb, $fname, 10 );
		}
		$pick = self::pick_client( $query, $clients );
		if ( 'exact' !== $pick['tier'] && '' !== $lname && class_exists( 'ZDZ_Name_Match' ) ) {
			$more = array();
			foreach ( \ZDZ_Name_Match::soundalike_variants( $lname ) as $v ) {
				$more[] = (string) $v;
			}
			foreach ( '' !== $fname ? \ZDZ_Name_Match::soundalike_variants( $fname ) : array() as $v ) {
				$more[] = trim( $v . ' ' . $lname );
			}
			$more = array_filter( $more, static function ( $v ) use ( $query, $lname ) { return '' !== $v && 0 !== strcasecmp( $v, $lname ) && 0 !== strcasecmp( $v, $query ); } );
			foreach ( array_slice( array_unique( $more ), 0, 8 ) as $v ) {   // each is a request, and somebody is waiting
				$clients = array_merge( $clients, self::fb_search_clients( $fb, $v, 10 ) );
			}
			$pick = self::pick_client( $query, $clients );
		}
		if ( $pick['several'] ) {
			error_log( 'ZDZ_Contact_Bridge: a name fits several FreshBooks clients; the person is asked.' );
			return array( 'several' => true );
		}
		return $pick['client'];
	}

	/** { fname, lname }: the first and the last word of a name; one word is a last name. */
	private static function split_name( string $name ): array {
		$w = array_values( array_filter( (array) preg_split( '/\s+/u', trim( $name ) ), 'strlen' ) );
		return array( 'fname' => count( $w ) > 1 ? (string) $w[0] : '', 'lname' => $w ? (string) end( $w ) : '' );
	}

	/**
	 * Which of these clients is meant. PURE. The closest one; of several that are equally close, the one with the first
	 * name asked for; one customer entered twice (the same name, and the same email or phone) counts once. Otherwise it is
	 * several, and never a guess.
	 *
	 * @param array[] $clients Raw FreshBooks client rows; the same one may come twice.
	 * @return array{client:array,tier:string,several:bool}
	 */
	public static function pick_client( string $query, array $clients ): array {
		$none = array( 'client' => array(), 'tier' => 'none', 'several' => false );
		$rank = array( 'exact' => 0, 'strong' => 1, 'weak' => 2 );
		$best = array();
		$tier = 'none';
		foreach ( $clients as $c ) {
			$t = is_array( $c ) ? self::closeness( $query, $c ) : 'none';
			if ( ! isset( $rank[ $t ] ) || ( isset( $rank[ $tier ] ) && $rank[ $t ] > $rank[ $tier ] ) ) {
				continue;
			}
			if ( $t !== $tier ) {
				$tier = $t;
				$best = array();
			}
			$name = self::fold( ( $c['fname'] ?? '' ) . ' ' . ( $c['lname'] ?? '' ) . ' ' . ( $c['organization'] ?? '' ) );
			$mail = self::fold( self::extract_fb_email( $c ) );
			$tel  = (string) preg_replace( '/\D+/', '', (string) ( $c['mob_phone'] ?? $c['home_phone'] ?? $c['bus_phone'] ?? '' ) );
			foreach ( $best as $b ) {
				if ( ( '' !== (string) ( $c['id'] ?? '' ) && (string) ( $b['c']['id'] ?? '' ) === (string) $c['id'] )
					|| ( $b['name'] === $name && ( ( '' !== $mail && $b['mail'] === $mail ) || ( '' !== $tel && $b['tel'] === $tel ) ) ) ) {
					continue 2;
				}
			}
			$best[] = array( 'c' => $c, 'name' => $name, 'mail' => $mail, 'tel' => $tel );
		}
		if ( ! $best ) {
			return $none;
		}
		$fname = self::fold( self::split_name( $query )['fname'] );
		if ( count( $best ) > 1 && '' !== $fname ) {
			$same = array_values( array_filter( $best, static function ( $b ) use ( $fname ) { return self::fold( (string) ( $b['c']['fname'] ?? '' ) ) === $fname; } ) );
			$best = 1 === count( $same ) ? $same : $best;
		}
		return 1 === count( $best ) ? array( 'client' => $best[0]['c'], 'tier' => $tier, 'several' => false ) : array( 'client' => array(), 'tier' => $tier, 'several' => true );
	}

	/**
	 * How close a FreshBooks client is to the name asked for. PURE.
	 *   exact   the last name, and the first name when one was asked for; or a firm whose name holds all that was asked
	 *   strong  a last name that is near or sounds alike, or one of two, and a first name that fits
	 *   weak    the last name fits and the first does not, or the record only speaks of that person ("neighbor of ...")
	 *   none    somebody else
	 */
	private static function closeness( string $query, array $client ): string {
		$q     = self::fold( $query );
		$first = self::fold( (string) ( $client['fname'] ?? '' ) );
		$last  = self::fold( (string) ( $client['lname'] ?? '' ) );
		$org   = self::fold( (string) ( $client['organization'] ?? '' ) );
		if ( '' === $q ) {
			return 'none';
		}
		if ( false !== strpos( $q, '@' ) ) {
			return self::fold( self::extract_fb_email( $client ) ) === $q ? 'exact' : 'none';
		}
		$about = self::only_speaks_of( $first . ' ' . $last . ' ' . $org ) && ! self::only_speaks_of( $q );
		if ( '' !== $org && ! $about ) {
			$w = static function ( string $v ): array { return array_filter( (array) preg_split( '/[^\p{L}\p{N}]+/u', $v ), 'strlen' ); };
			if ( false !== strpos( ' ' . $org, ' ' . $q ) || ! array_diff( $w( $q ), $w( $org ) ) || ( count( $w( $org ) ) > 1 && ! array_diff( $w( $org ), $w( $q ) ) ) ) {
				return 'exact';
			}
		}
		list( 'fname' => $qf, 'lname' => $ql ) = self::split_name( $q );
		if ( '' === $last ) {
			return '' !== $qf && $qf === $first ? 'weak' : 'none';   // no last name there to check: a first name alone is a hint
		}
		$one_of_two = in_array( $ql, (array) preg_split( '/[\s\-]+/u', $last ), true );   // "Lopez" of "Garcia Lopez"
		if ( ! $one_of_two && ! self::surname_related( $ql, $last ) ) {
			return 'none';
		}
		if ( $about ) {
			return 'weak';
		}
		if ( $ql === $last && ( '' === $qf || $qf === $first ) ) {
			return 'exact';
		}
		return self::first_name_compatible( $qf, $first ) ? 'strong' : 'weak';
	}

	/** Lower case, without accents, single spaces: names are compared this way, never shown. */
	private static function fold( string $s ): string {
		$s = function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
		return trim( (string) preg_replace( '/\s+/u', ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s ) ) );
	}

	/**
	 * Does this record's name only speak of the person ("Neighbor of Lee Example", "not actually Lee Example")? Then its
	 * phone is somebody else's. "c/o" and "aka" are not among the words: there it is the person.
	 */
	private static function only_speaks_of( string $name ): bool {
		$words = array( 'neighbor of', 'neighbour of', 'friend of', 'not actually', 'not really' );
		$words = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_contact_only_speaks_of', $words ) : $words;   // a business writes them in its own language
		foreach ( is_array( $words ) ? $words : array() as $w ) {
			$w = is_string( $w ) ? self::fold( $w ) : '';
			if ( '' !== $w && false !== strpos( self::fold( $name ), $w ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is the record found surely the person asked for? Only then are phone, email, and address shown; else a name and a
	 * town, so nobody gets the wrong person's details.
	 *
	 * Confident (true) when ANY of:
	 *   (A) every asked word is a whole WORD of the resolved name (exact name, "Smith" ->
	 *       "John Smith", or an organisation name) — word equality, never a substring;
	 *   (B) the surname is EXACT and the first name is compatible or was not asked;
	 *   (C) the surname is near, or sounds alike, and the first name asked for fits.
	 * Never when the record's name only speaks of that person ("Neighbor of Lee Example").
	 * Pure and side-effect-free, so it is unit-tested directly
	 * (tests/unit/test-contact-bridge-disclosure.php).
	 *
	 * @param string $query         The name the operator asked for.
	 * @param string $resolved_name The single record the resolver returned.
	 * @return bool True to disclose full contact; false to disclose name + city only.
	 */
	public static function full_disclosure_ok( string $query, string $resolved_name ): bool {
		if ( self::only_speaks_of( $resolved_name ) && ! self::only_speaks_of( $query ) ) {
			return false;
		}
		$aq          = array_values( array_filter( preg_split( '/\s+/', trim( $query ) ) ) );
		$asked_fname = count( $aq ) > 1 ? $aq[0] : '';
		$asked_lname = count( $aq ) > 1 ? (string) end( $aq ) : (string) ( $aq[0] ?? '' );
		$rq          = array_values( array_filter( preg_split( '/\s+/', trim( $resolved_name ) ) ) );
		$res_fname   = count( $rq ) > 1 ? $rq[0] : '';
		$res_lname   = count( $rq ) > 1 ? (string) end( $rq ) : (string) ( $rq[0] ?? '' );
		$tier        = self::name_match_tier( $asked_fname, $asked_lname, $res_fname, $res_lname );

		$asked_l   = strtolower( trim( $asked_lname ) );
		$res_l     = strtolower( trim( $res_lname ) );
		// Rule (A) compares whole WORDS, not substrings: "Don Lee" must not unlock "Brandon
		// Lee", nor "Ed Smith" unlock "Fred Smith". Every significant asked word has to be a
		// word of the resolved name.
		$word_split = function ( string $v ): array {
			$parts = preg_split( '/[^\p{L}\p{N}]+/u', function_exists( 'mb_strtolower' ) ? mb_strtolower( $v ) : strtolower( $v ) );
			return array_values( array_filter( (array) $parts, function ( $t ) { return '' !== $t; } ) );
		};
		$res_words = $word_split( $resolved_name );
		$sig_toks  = array_values( array_filter( $word_split( $query ), function ( $t ) { return strlen( $t ) > 1; } ) );
		$contained = ! empty( $sig_toks );
		foreach ( $sig_toks as $tok ) {
			if ( ! in_array( $tok, $res_words, true ) ) { $contained = false; break; }
		}
		$surname_exact   = ( $asked_l !== '' && $asked_l === $res_l );
		$fn_corroborated = ( $asked_fname !== '' && $res_fname !== '' && self::first_name_compatible( $asked_fname, $res_fname ) );

		return $contained
			|| ( $surname_exact && ( $asked_fname === '' || $fn_corroborated ) )
			|| ( $tier === 'strong' && $fn_corroborated );
	}

	/**
	 * Confidence tier for a resolved candidate vs the asked name.
	 *   exact  — surname equal AND first name equal/compatible (or none asked)
	 *   strong — surname related (typo/soundalike) AND first name compatible
	 *   weak   — surname related but the first name DIVERGES  → name+city only
	 *   none   — surname unrelated
	 * ZDZ_Name_Match knows names; what each step may show is decided here.
	 *
	 * @return string one of exact|strong|weak|none
	 */
	private static function name_match_tier( string $asked_fname, string $asked_lname, string $cand_fname, string $cand_lname ): string {
		$af = strtolower( trim( $asked_fname ) );
		$al = strtolower( trim( $asked_lname ) );
		$cf = strtolower( trim( $cand_fname ) );
		$cl = strtolower( trim( $cand_lname ) );
		if ( $al === '' && $cl === '' ) {
			return 'none';
		}
		if ( ! self::surname_related( $al, $cl ) ) {
			return 'none';
		}
		// First name is "compatible" when either side is absent (a surname-only query
		// cannot diverge), equal, or nickname/soundalike-equivalent.
		$fn_ok = ( $af === '' || $cf === '' ) || $af === $cf || self::first_name_compatible( $af, $cf );
		$surname_exact = ( $al !== '' && $al === $cl );
		if ( $surname_exact && $fn_ok ) {
			return 'exact';
		}
		if ( $fn_ok ) {
			return 'strong';
		}
		return 'weak';
	}

	/**
	 * Could these be one surname? The same, one the start of the other, at most two letters apart, a listed spelling, or
	 * the same sound. Not ZDZ_Name_Match::sounds_like(), which also takes one name written inside another: right for
	 * finding people, wrong for deciding who somebody is.
	 */
	private static function surname_related( string $a, string $b ): bool {
		$a = strtolower( trim( $a ) );
		$b = strtolower( trim( $b ) );
		if ( $a === '' || $b === '' ) {
			return false;
		}
		if ( $a === $b ) {
			return true;
		}
		if ( strpos( $a, $b ) === 0 || strpos( $b, $a ) === 0 ) {
			return true;
		}
		$d = levenshtein( $a, $b ); // PHP returns -1 when either arg > 255 bytes; treat that as "not close"
		if ( $d >= 0 && $d <= 2 ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Name_Match' ) ) {
			if ( in_array( $b, \ZDZ_Name_Match::soundalike_variants( $a ), true ) ) {
				return true;
			}
			$ka = \ZDZ_Name_Match::name_sound_key( $a );
			if ( $ka !== '' && $ka === \ZDZ_Name_Match::name_sound_key( $b ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Could these be one first name? One is missing, the same, a nickname of the other, or the same sound.
	 */
	private static function first_name_compatible( string $a, string $b ): bool {
		$a = strtolower( trim( $a ) );
		$b = strtolower( trim( $b ) );
		if ( $a === '' || $b === '' ) {
			return true;
		}
		if ( $a === $b ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Name_Match' ) ) {
			// As in surname_related(): never sounds_like(), which could hand back somebody else's details.
			if ( \ZDZ_Name_Match::first_names_equivalent( $a, $b ) ) {
				return true;
			}
			if ( in_array( $b, \ZDZ_Name_Match::soundalike_variants( $a ), true ) || in_array( $a, \ZDZ_Name_Match::soundalike_variants( $b ), true ) ) {
				return true;
			}
			$ka = \ZDZ_Name_Match::name_sound_key( $a );
			return $ka !== '' && $ka === \ZDZ_Name_Match::name_sound_key( $b );
		}
		if ( strpos( $a, $b ) === 0 || strpos( $b, $a ) === 0 ) {
			return true;
		}
		$d = levenshtein( $a, $b ); // -1 when either arg > 255 bytes; treat as not-compatible
		return $d >= 0 && $d <= 1;
	}

	/**
	 * Nutshell contact resolution via the shared client's findContacts RPC.
	 * Returns a small normalized stub or [].
	 *
	 * @param string $query
	 * @return array
	 */
	private static function resolve_nutshell_contact( string $query ): array {
		if ( ! class_exists( 'ZDZ_Core_Nutshell' ) ) {
			return array();
		}
		$ns = new \ZDZ_Core_Nutshell();
		if ( method_exists( $ns, 'is_configured' ) && ! $ns->is_configured() ) {
			return array();
		}

		// searchContacts reads the whole contact, phone numbers too. It returns a list of { id, name, entityType, ... },
		// plain or under 'result'.
		$resp = null;
		if ( method_exists( $ns, 'rpc_call' ) ) {
			$resp = $ns->rpc_call( 'searchContacts', array( 'string' => $query, 'limit' => 10 ) );
		} elseif ( method_exists( $ns, 'find_contacts' ) ) {
			$resp = $ns->find_contacts( array( 'string' => $query, 'limit' => 10 ) );
		}

		$rows = array();
		if ( is_array( $resp ) ) {
			if ( isset( $resp['result'] ) && is_array( $resp['result'] ) ) {
				$rows = $resp['result'];
			} elseif ( isset( $resp[0] ) ) {
				$rows = $resp; // already a flat array of stubs
			}
		}
		if ( empty( $rows ) ) {
			return array();
		}
		$rows = array_values( $rows );

		// Accept only a confident single match (or unique last-name match) — never
		// guess between two people.
		$pick = null;
		if ( count( $rows ) === 1 ) {
			$pick = $rows[0];
		} else {
			$parts = preg_split( '/\s+/', trim( $query ) );
			$lname = strtolower( (string) end( $parts ) );
			$matches = array_values( array_filter( $rows, function ( $r ) use ( $lname ) {
				$nm = strtolower( (string) ( $r['name'] ?? '' ) );
				return $lname !== '' && substr( $nm, -strlen( $lname ) ) === $lname;
			} ) );
			if ( count( $matches ) === 1 ) {
				$pick = $matches[0];
			}
		}
		if ( ! $pick ) {
			return array();
		}

		// searchContacts stubs are shallow (id + name + entityType). Some Nutshell
		// configs return contact detail inline; pull phone/email/city when present,
		// tolerating both scalar and Nutshell's array-of-{value} shapes.
		$contact = $pick['contact'] ?? $pick;
		$phone = '';
		if ( ! empty( $contact['phone'] ) ) {
			$phone = is_array( $contact['phone'] )
				? (string) ( $contact['phone'][0]['value'] ?? reset( $contact['phone'] ) )
				: (string) $contact['phone'];
		}
		$email = '';
		if ( ! empty( $contact['email'] ) ) {
			$email = is_array( $contact['email'] )
				? (string) ( $contact['email'][0]['value'] ?? reset( $contact['email'] ) )
				: (string) $contact['email'];
		}

		return array(
			'name'  => (string) ( $pick['name'] ?? $contact['name'] ?? '' ),
			'phone' => $phone,
			'email' => $email,
			'city'  => (string) ( $contact['city'] ?? '' ),
			'url'   => (string) ( $pick['htmlUrl'] ?? $pick['url'] ?? '' ),
		);
	}

	/**
	 * Pull the salesperson INITIALS attached to a FreshBooks customer by reading
	 * the codes off their recent invoices/estimates: "(AB)", or "(AB/CD)" for two people.
	 *
	 * @param array $fb_client
	 * @return array Upper-cased initials, e.g. ['AB','CD'].
	 */
	private static function collect_sp_codes_for_client( array $fb_client ): array {
		$codes = array();
		$client_id = (int) ( $fb_client['id'] ?? 0 );
		if ( $client_id <= 0 || ! class_exists( 'ZDZ_Core_FreshBooks' ) ) {
			return $codes;
		}
		$fb = new \ZDZ_Core_FreshBooks();
		if ( method_exists( $fb, 'is_configured' ) && ! $fb->is_configured() ) {
			return $codes;
		}

		// Recent invoices carry the line-item text with "(SP)" codes.
		$rows = array();
		if ( method_exists( $fb, 'get_client_invoices' ) ) {
			$rows = $fb->get_client_invoices( $client_id, 1825 ); // ~5y of history
		}
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		foreach ( $rows as $inv ) {
			$haystack = '';
			// Top-level notes/po + each line description.
			$haystack .= ' ' . ( $inv['notes'] ?? '' ) . ' ' . ( $inv['po_number'] ?? '' );
			$lines = $inv['lines'] ?? array();
			if ( is_array( $lines ) ) {
				foreach ( $lines as $ln ) {
					$haystack .= ' ' . ( $ln['name'] ?? '' ) . ' ' . ( $ln['description'] ?? '' );
				}
			}
			foreach ( self::extract_sp_codes( $haystack ) as $c ) {
				$codes[ $c ] = true;
			}
		}

		return array_keys( $codes );
	}

	/**
	 * The email of a FreshBooks client: its own, else a contact's, else a user name that is one, else pref_email.
	 *
	 * @param array $client
	 * @return string
	 */
	private static function extract_fb_email( $client ): string {
		if ( empty( $client ) || ! is_array( $client ) ) {
			return '';
		}
		if ( ! empty( $client['email'] ) ) {
			return trim( (string) $client['email'] );
		}
		if ( ! empty( $client['contacts'] ) && is_array( $client['contacts'] ) ) {
			foreach ( $client['contacts'] as $contact ) {
				if ( ! empty( $contact['email'] ) ) {
					return trim( (string) $contact['email'] );
				}
			}
		}
		if ( ! empty( $client['username'] ) && filter_var( $client['username'], FILTER_VALIDATE_EMAIL ) ) {
			return trim( (string) $client['username'] );
		}
		if ( ! empty( $client['pref_email'] ) && is_string( $client['pref_email'] )
			&& filter_var( $client['pref_email'], FILTER_VALIDATE_EMAIL ) ) {
			return trim( (string) $client['pref_email'] );
		}
		return '';
	}

	/**
	 * The salesperson codes in brackets in a text: two to four letters that are not an ordinary abbreviation. The
	 * Commission app reads them by the same rule.
	 *
	 * @param string $text
	 * @return array Upper-cased codes.
	 */
	private static function extract_sp_codes( string $text ): array {
		$codes = array();
		if ( $text === '' ) {
			return $codes;
		}
		if ( preg_match_all( '/\(\s*([A-Za-z][A-Za-z0-9 ,\/&+\.\-]*?)\s*\)/', $text, $groups ) ) {
			$deny = array( 'TAX', 'INCL', 'EA', 'QTY', 'PER', 'NA', 'TBD', 'NEW', 'OLD', 'SEE', 'PO', 'CC' );
			foreach ( $groups[1] as $inner ) {
				// Split composite groups: "AB/CD", "AB, CD", "AB & CD", "AB and CD", "AB+CD".
				$tokens = preg_split( '/\s*(?:\/|,|&|\+|\band\b)\s*/i', trim( $inner ) );
				foreach ( $tokens as $tok ) {
					$tok = strtoupper( trim( $tok ) );
					if ( $tok === '' ) { continue; }
					if ( ! preg_match( '/^[A-Z]{2,4}$/', $tok ) ) { continue; }
					if ( in_array( $tok, $deny, true ) ) { continue; }
					$codes[ $tok ] = true;
				}
			}
		}
		return array_keys( $codes );
	}

	/**
	 * SCOPE decision: may $requesting_uid see $record's full contact?
	 * admin/owner → yes; else allowed only if the requester's own salesperson
	 * code is among the codes attached to the customer (own job or shared job).
	 *
	 * @param array $record
	 * @param int   $requesting_uid
	 * @return array { @type bool $allowed; @type string $message }
	 */
	private static function check_scope( array $record, int $requesting_uid ): array {
		// Admin / owner see everyone.
		if ( self::user_is_admin_like( $requesting_uid ) ) {
			return array( 'allowed' => true, 'message' => '' );
		}

		$mine = strtoupper( trim( self::get_user_sp_code( $requesting_uid ) ) );
		$attached = array_map( 'strtoupper', (array) ( $record['sp_codes'] ?? array() ) );

		if ( $mine !== '' && in_array( $mine, $attached, true ) ) {
			return array( 'allowed' => true, 'message' => '' );
		}

		// No relationship → deny disclosure, but stay friendly + actionable.
		$who = $record['name'] !== '' ? $record['name'] : 'that customer';
		$msg = 'That customer (' . $who . ') isn\'t on one of your jobs, so I can\'t share their contact details. '
			. 'If you should have access, ask an admin to add your initials to the job.';
		return array( 'allowed' => false, 'message' => $msg );
	}

	/**
	 * The requester's salesperson initials: their party code (set by the commission
	 * plan), else the profile's salesperson code (ZDZ_Core_Settings).
	 *
	 * @param int $uid
	 * @return string
	 */
	private static function get_user_sp_code( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		$code = class_exists( 'ZDZ_Salesperson_Code' ) ? ZDZ_Salesperson_Code::party( $uid ) : (string) get_user_meta( $uid, 'zdz_party_code', true );
		if ( $code === '' && class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_salesperson_code' ) ) {
			$code = (string) \ZDZ_Core_Settings::get_salesperson_code( $uid );
		}
		return trim( $code );
	}

	/**
	 * admin/owner-like check. The tier Data Permissions gives, else the WordPress role.
	 *
	 * @param int $uid
	 * @return bool
	 */
	private static function user_is_admin_like( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Data_Permissions' ) && method_exists( 'ZDZ_Data_Permissions', 'get_tier' ) ) {
			$tier = strtolower( (string) \ZDZ_Data_Permissions::get_tier( $uid ) );
			if ( in_array( $tier, array( 'admin', 'owner', 'operator' ), true ) ) {
				return true;
			}
		}
		$u = get_userdata( $uid );
		if ( $u && ( in_array( 'administrator', (array) $u->roles, true )
			|| in_array( 'zdz_owner', (array) $u->roles, true )
			|| in_array( 'zdz_admin', (array) $u->roles, true ) ) ) {
			return true;
		}
		return user_can( $uid, 'manage_options' );
	}

	/**
	 * Resolve kiosk most-restrictive-wins: explicit flag OR tier OR runtime role.
	 *
	 * @param array $payload
	 * @param int   $uid
	 * @return bool
	 */
	private static function resolve_is_kiosk( array $payload, int $uid ): bool {
		if ( ! empty( $payload['is_kiosk'] ) ) {
			return true;
		}
		$tier = strtolower( trim( (string) ( $payload['tier'] ?? '' ) ) );
		if ( in_array( $tier, array( 'kiosk', 'zdz_general', 'general' ), true ) ) {
			return true;
		}
		// The shared device by its capability, whatever its role is called.
		if ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) ) {
			if ( ZDZ_User_Roles::is_shared_device( $uid ) ) {
				return true;
			}
		} else {
			$u = $uid > 0 ? get_userdata( $uid ) : null;
			if ( $u && in_array( 'zdz_general', (array) $u->roles, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The contact lookup as the registry lists it (ZDZ_Capabilities::register_theme_verbs()).
	 *
	 * @return array
	 */
	public static function get_capability_descriptor(): array {
		return array(
			'verb'        => 'contact.lookup',
			'provider'    => 'theme-contacts',
			'tier'        => 'viewer',   // minimum to reach the verb; scope refined in-callback
			'callback'    => array( 'ZDZ_Contact_Bridge', 'lookup_for_zana' ),
			'kiosk'       => true,        // reachable on kiosk, but DISCLOSURE is name+city only
			'side_effect' => false,
		);
	}
}
