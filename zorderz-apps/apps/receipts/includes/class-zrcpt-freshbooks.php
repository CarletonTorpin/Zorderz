<?php
/**
 * ZRCPT FreshBooks: finds invoices, estimates, and customers in FreshBooks for Receipts.
 *
 * The credentials are Core's (Zorderz → Credentials), and only Core refreshes the access token: a
 * refresh token works once, so a second refresher would lock the first one out.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ZRCPT_FreshBooks {

	private string $last_error = '';

	public function is_ready(): bool {
		return (bool) $this->get_credential( 'fb_access_token' )
			&& (bool) $this->get_credential( 'fb_account_id' );
	}

	/* ================================================================
	 * SEARCH
	 * ================================================================ */

	/**
	 * Search invoices and estimates, for one catalog item only when 'tag_filter' names one.
	 *
	 * $query is what was typed, or what it was read as:
	 *   $query['type']    'number' | 'name' | 'email' | 'phone' | 'address' | 'raw'
	 *   $query['value']   that number, name, …
	 *   $query['raw']     what was typed
	 *
	 * Return shape:
	 *   [
	 *     'status'  => 'ok' | 'not_found' | 'error' | 'not_configured',
	 *     'message' => string,
	 *     'matches' => [ { type, number, customer_id, customer_name, reference, invoice_url, ... } ]
	 *   ]
	 */
	public function search( $query, array $opts = [] ): array {
		$opts = array_merge( [
			'include_estimates' => true,
			'include_invoices'  => true,
			'tag_filter'        => '', // the id of the item receipts are for; '' = any job
		], $opts );

		if ( ! $this->is_ready() ) {
			return [
				'status'  => 'not_configured',
				'message' => 'The billing system is not connected. An administrator connects it in Zorderz → Credentials.',
				'matches' => [],
			];
		}

		if ( is_string( $query ) ) {
			$query = $this->classify_raw_query( $query );
		}

		$type  = $query['type'] ?? 'raw';
		$value = trim( $query['value'] ?? $query['raw'] ?? '' );

		if ( $value === '' ) {
			return [ 'status' => 'error', 'message' => 'Empty search query.', 'matches' => [] ];
		}

		$matches = [];
		$typed   = self::number_as_typed( (string) ( $query['raw'] ?? $value ) );

		try {
			switch ( $type ) {
				case 'number':
					// "INV-1001" can be the whole number, or a word in front of 1001: as typed first.
					if ( $typed !== '' && $typed !== $value ) {
						$matches = $this->search_by_number( $typed, $opts );
					}
					if ( empty( $matches ) ) {
						$matches = $this->search_by_number( $value, $opts );
					}
					break;
				case 'email':
					$matches = $this->search_by_email( $value, $opts );
					break;
				case 'phone':
					$matches = $this->search_by_phone( $value, $opts );
					break;
				case 'name':
					$matches = $this->search_by_name( $value, $opts );
					break;
				case 'address':
					$matches = $this->search_by_name( $value, $opts ); // Address searches via client name/org
					break;
				default:
					// A number first, then a name
					if ( preg_match( '/^\d{3,}$/', $value ) ) {
						$matches = $this->search_by_number( $value, $opts );
					}
					if ( empty( $matches ) ) {
						$matches = $this->search_by_name( $value, $opts );
					}
					break;
			}
			// Nobody by that phone or name: a business's own numbers can look like either (2026-014, 0001042, A7).
			if ( empty( $matches ) && $typed !== '' && $type !== 'number' ) {
				$matches = $this->search_by_number( $typed, $opts );
			}
		} catch ( \Exception $e ) {
			error_log( 'ZRCPT FreshBooks search error: ' . $e->getMessage() );
			return [ 'status' => 'error', 'message' => 'Search failed: ' . $e->getMessage(), 'matches' => [] ];
		}

		if ( ! empty( $opts['tag_filter'] ) && ! empty( $matches ) ) {
			$matches = $this->filter_tag_matches( $matches, (string) $opts['tag_filter'] );
		}

		if ( empty( $matches ) ) {
			return [ 'status' => 'not_found', 'message' => 'No matching jobs found.', 'matches' => [] ];
		}

		return [ 'status' => 'ok', 'message' => count( $matches ) . ( 1 === count( $matches ) ? ' match found.' : ' matches found.' ), 'matches' => $matches ];
	}

	/* ── Search Strategies ──────────────────────────────────────── */

	/** What was typed, when it can be a document's whole number: one word with a digit in it, and no email address; else ''. PURE. */
	public static function number_as_typed( string $typed ): string {
		return preg_match( '/\A#?\s*[^\s#@]*\d[^\s#@]*\z/u', trim( $typed ) ) ? ZRCPT_Guards::doc_number( $typed ) : '';
	}

	private function search_by_number( string $number, array $opts ): array {
		$account_id = $this->get_credential( 'fb_account_id' );
		$matches = [];

		// Invoices first: a receipt is made from one.
		if ( $opts['include_invoices'] ) {
			$resp = $this->api_get(
				"/accounting/account/{$account_id}/invoices/invoices",
				[ 'search[invoice_number]' => $number, 'include[]' => [ 'lines' ], 'per_page' => 5 ]
			);
			foreach ( ( $resp['response']['result']['invoices'] ?? [] ) as $inv ) {
				$matches[] = $this->format_match( 'invoice', $inv );
			}
		}

		// Then estimates
		if ( $opts['include_estimates'] ) {
			$resp = $this->api_get(
				"/accounting/account/{$account_id}/estimates/estimates",
				[ 'search[estimate_number]' => $number, 'include[]' => [ 'lines' ], 'per_page' => 5 ]
			);
			foreach ( ( $resp['response']['result']['estimates'] ?? [] ) as $est ) {
				$matches[] = $this->format_match( 'estimate', $est );
			}
		}

		return $matches;
	}

	private function search_by_email( string $email, array $opts ): array {
		$account_id = $this->get_credential( 'fb_account_id' );

		// Find client by email
		$resp = $this->api_get(
			"/accounting/account/{$account_id}/users/clients",
			[ 'search[email]' => $email, 'per_page' => 5 ]
		);
		$clients = $resp['response']['result']['clients'] ?? [];

		return $this->search_docs_for_clients( $clients, $opts );
	}

	private function search_by_phone( string $phone, array $opts ): array {
		$account_id = $this->get_credential( 'fb_account_id' );
		$digits = preg_replace( '/[^0-9]/', '', $phone );
		if ( strlen( $digits ) < 7 ) return [];

		// FreshBooks cannot search by phone: the customers are read page by page.
		$matched_clients = [];
		$page = 1;
		$max_pages = 5;

		while ( $page <= $max_pages ) {
			$resp = $this->api_get(
				"/accounting/account/{$account_id}/users/clients",
				[ 'per_page' => 100, 'page' => $page ]
			);
			$clients = $resp['response']['result']['clients'] ?? [];
			if ( empty( $clients ) ) break;

			foreach ( $clients as $c ) {
				$cp = preg_replace( '/[^0-9]/', '',
					( $c['mob_phone'] ?? '' ) . '|' .
					( $c['home_phone'] ?? '' ) . '|' .
					( $c['bus_phone'] ?? '' ) . '|' .
					( $c['p_street2'] ?? '' )
				);
				if ( $cp && ( strpos( $cp, $digits ) !== false || strpos( $digits, $cp ) !== false ) ) {
					$matched_clients[] = $c;
				}
			}

			if ( ! empty( $matched_clients ) || count( $clients ) < 100 ) break;
			$page++;
		}

		error_log( "ZRCPT FB: phone search read {$page} page(s), found " . count( $matched_clients ) . ' customer(s)' );

		return $this->search_docs_for_clients( $matched_clients, $opts );
	}

	private function search_by_name( string $name, array $opts ): array {
		$account_id = $this->get_credential( 'fb_account_id' );

		// Split into first/last name
		$parts = preg_split( '/\s+/', trim( $name ), 2 );
		$fname = $parts[0] ?? '';
		$lname = $parts[1] ?? '';

		$all_clients = [];

		// Strategy 1: First + last name search
		if ( $fname && $lname ) {
			$resp = $this->api_get(
				"/accounting/account/{$account_id}/users/clients",
				[ 'search[fname_like]' => $fname, 'search[lname_like]' => $lname, 'per_page' => 10 ]
			);
			$clients = $resp['response']['result']['clients'] ?? [];
			if ( count( $clients ) <= 50 ) {
				foreach ( $clients as $c ) $all_clients[ $c['id'] ] = $c;
			}
		}

		// Strategy 2: Last name only
		if ( $lname && count( $all_clients ) < 5 ) {
			$resp = $this->api_get(
				"/accounting/account/{$account_id}/users/clients",
				[ 'search[lname_like]' => $lname, 'per_page' => 10 ]
			);
			$clients = $resp['response']['result']['clients'] ?? [];
			if ( count( $clients ) <= 50 ) {
				foreach ( $clients as $c ) $all_clients[ $c['id'] ] = $c;
			}
		}

		// Strategy 3: Organization search (handles "Smith" matching org name)
		if ( count( $all_clients ) < 5 ) {
			$search_term = $lname ?: $fname ?: $name;
			$resp = $this->api_get(
				"/accounting/account/{$account_id}/users/clients",
				[ 'search[organization_like]' => $search_term, 'per_page' => 10 ]
			);
			$clients = $resp['response']['result']['clients'] ?? [];
			if ( count( $clients ) <= 50 ) {
				foreach ( $clients as $c ) $all_clients[ $c['id'] ] = $c;
			}
		}

		// Strategy 4: one word alone is a last name, or else a first name
		foreach ( $fname && ! $lname ? [ 'lname_like', 'fname_like' ] : [] as $field ) {
			if ( $all_clients ) {
				break;
			}
			$resp = $this->api_get(
				"/accounting/account/{$account_id}/users/clients",
				[ "search[{$field}]" => $fname, 'per_page' => 10 ]
			);
			$clients = $resp['response']['result']['clients'] ?? [];
			if ( count( $clients ) <= 50 ) {
				foreach ( $clients as $c ) $all_clients[ $c['id'] ] = $c;
			}
		}

		// Strategy 5: other spellings that sound like the surname, when little was found.
		$sound_seed = $lname ?: $fname;
		if ( count( $all_clients ) < 5 && $sound_seed !== '' && class_exists( 'ZDZ_Name_Match' ) ) {
			foreach ( \ZDZ_Name_Match::soundalike_variants( $sound_seed ) as $variant ) {
				$resp = $this->api_get(
					"/accounting/account/{$account_id}/users/clients",
					[ 'search[lname_like]' => $variant, 'per_page' => 10 ]
				);
				$clients = $resp['response']['result']['clients'] ?? [];
				if ( count( $clients ) <= 50 ) {
					foreach ( $clients as $c ) $all_clients[ $c['id'] ] = $c;
				}
				if ( count( $all_clients ) >= 5 ) break;
			}
		}

		return $this->search_docs_for_clients( array_values( $all_clients ), $opts );
	}

	/**
	 * Given a set of FreshBooks clients, find their recent invoices/estimates.
	 */
	private function search_docs_for_clients( array $clients, array $opts ): array {
		if ( empty( $clients ) ) return [];
		$account_id = $this->get_credential( 'fb_account_id' );
		$matches = [];

		// At most 5 customers, to spare the billing system.
		$clients = array_slice( $clients, 0, 5 );

		foreach ( $clients as $client ) {
			$client_id = $client['id'] ?? null;
			if ( ! $client_id ) continue;
			$want_cid = (int) $client_id;

			// Search invoices for this client
			if ( $opts['include_invoices'] ) {
				$resp = $this->api_get(
					"/accounting/account/{$account_id}/invoices/invoices",
					[ 'search[customerid]' => $client_id, 'include[]' => [ 'lines' ], 'per_page' => 10 ]
				);
				foreach ( ( $resp['response']['result']['invoices'] ?? [] ) as $inv ) {
					// FreshBooks can answer with another customer's invoices: each one's own customer is checked.
					$row_cid = (int) ( $inv['customerid'] ?? $inv['client_id'] ?? $inv['ownerid'] ?? 0 );
					if ( $row_cid !== $want_cid ) continue;
					$m = $this->format_match( 'invoice', $inv );
					$m['customer_detail'] = $this->format_client_detail( $client );
					$matches[] = $m;
				}
			}

			// Search estimates for this client
			if ( $opts['include_estimates'] ) {
				$resp = $this->api_get(
					"/accounting/account/{$account_id}/estimates/estimates",
					[ 'search[customerid]' => $client_id, 'include[]' => [ 'lines' ], 'per_page' => 10 ]
				);
				foreach ( ( $resp['response']['result']['estimates'] ?? [] ) as $est ) {
					$row_cid = (int) ( $est['customerid'] ?? $est['client_id'] ?? $est['ownerid'] ?? 0 );
					if ( $row_cid !== $want_cid ) continue;
					$m = $this->format_match( 'estimate', $est );
					$m['customer_detail'] = $this->format_client_detail( $client );
					$matches[] = $m;
				}
			}
		}

		// Sort: invoices first, then by number descending (most recent)
		usort( $matches, function ( $a, $b ) {
			if ( $a['type'] !== $b['type'] ) return $a['type'] === 'invoice' ? -1 : 1;
			return (int) $b['number'] - (int) $a['number'];
		} );

		// Cap at 10 results
		return array_slice( $matches, 0, 10 );
	}

	/* ── Item-tag filter (Item Engine) ─────────────────────────── */

	/**
	 * Keep the documents that are about one catalog item, by their reference, notes, description, and lines
	 * (zrcpt_count_classify()). When none is, the first three are given all the same, marked tag_match = false: somebody
	 * who searched for a customer should see what there is.
	 *
	 * @param array  $matches
	 * @param string $tag The item's id.
	 */
	private function filter_tag_matches( array $matches, string $tag ): array {
		if ( $tag === '' ) {
			return $matches;
		}
		$filtered = [];

		foreach ( $matches as $m ) {
			$searchable = trim(
				( $m['reference'] ?? '' ) . ' ' .
				( $m['notes'] ?? '' ) . ' ' .
				( $m['description'] ?? '' ) . ' ' .
				( $m['line_text'] ?? '' )
			);
			$kind = function_exists( 'zrcpt_count_classify' ) ? zrcpt_count_classify( $searchable ) : '';
			if ( $kind !== '' && ( $kind === $tag || strpos( $kind, $tag ) === 0 ) ) {
				$filtered[] = $m;
			}
		}

		if ( empty( $filtered ) && ! empty( $matches ) ) {
			$unfiltered = array_slice( $matches, 0, 3 );
			foreach ( $unfiltered as &$m ) {
				$m['tag_match'] = false;
			}
			return $unfiltered;
		}

		foreach ( $filtered as &$m ) {
			$m['tag_match'] = true;
		}

		return $filtered;
	}

	/* ── Format Helpers ────────────────────────────────────────── */

	private function format_match( string $type, array $doc ): array {
		$number_key = $type === 'invoice' ? 'invoice_number' : 'estimate_number';

		$line_text = '';
		foreach ( ( $doc['lines'] ?? [] ) as $line ) {
			$line_text .= ( $line['name'] ?? '' ) . ' ' . ( $line['description'] ?? '' ) . ' ';
		}

		// Customer name from the document
		$cust_name = trim( ( $doc['fname'] ?? '' ) . ' ' . ( $doc['lname'] ?? '' ) );
		if ( empty( trim( $cust_name ) ) ) {
			$cust_name = $doc['current_organization'] ?? $doc['organization'] ?? '(unknown)';
		}

		return [
			'type'          => $type,
			'number'        => (string) ( $doc[ $number_key ] ?? '' ),
			'customer_id'   => (int) ( $doc['customerid'] ?? 0 ),
			'customer_name' => $cust_name,
			'reference'     => $doc['po_number'] ?? $doc['reference'] ?? '',
			'notes'         => $doc['notes'] ?? '',
			'description'   => $doc['description'] ?? '',
			'status'        => $doc['display_status'] ?? $doc['v3_status'] ?? '',
			'amount'        => $doc['amount']['amount'] ?? $doc['total']['amount'] ?? '0.00',
			'currency'      => $doc['amount']['code'] ?? ( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD' ),
			// Never filled here: the invoice's customer link is asked for when the receipt is made
			// (ZRCPT_Receipt::fb_get_share_link()). An address put together from the document's id or a token of it
			// opens for staff only, or for nobody.
			'invoice_url'   => '',
			'line_text'     => $line_text,
			'lines'         => $doc['lines'] ?? [],
		];
	}

	private function format_client_detail( array $client ): array {
		// Build address string
		$addr_parts = array_filter( [
			$client['p_street'] ?? '',
			$client['p_city'] ?? '',
			$client['p_province'] ?? '',
			$client['p_code'] ?? '',
		] );

		// A phone number: one of the phone fields, or the second street line when somebody wrote it there.
		$phone = '';
		foreach ( [ 'mob_phone', 'home_phone', 'bus_phone' ] as $pf ) {
			if ( ! empty( $client[ $pf ] ) ) { $phone = $client[ $pf ]; break; }
		}
		if ( ! $phone && ! empty( $client['p_street2'] ) && preg_match( '/\(?\d{3}\)?[-.\s]?\d{3}[-.\s]?\d{4}/', $client['p_street2'] ) ) {
			$phone = $client['p_street2'];
		}

		return [
			'name'    => trim( ( $client['fname'] ?? '' ) . ' ' . ( $client['lname'] ?? '' ) ),
			'email'   => $client['email'] ?? '',
			'phone'   => $phone,
			'address' => implode( ', ', $addr_parts ),
			'id'      => (int) ( $client['id'] ?? 0 ),
		];
	}

	/**
	 * What was typed, read as an email address, a phone number, a document's number, or a name.
	 */
	private function classify_raw_query( string $raw ): array {
		$raw = trim( $raw );

		// Email (most specific)
		if ( filter_var( $raw, FILTER_VALIDATE_EMAIL ) ) {
			return [ 'type' => 'email', 'value' => $raw, 'raw' => $raw ];
		}

		// A phone number: 7 to 15 digits. Before a document's number, or 555-555-0142 would be read as "555".
		$all_digits = preg_replace( '/[^0-9]/', '', $raw );
		if ( strlen( $all_digits ) >= 7 && strlen( $all_digits ) <= 15 ) {
			return [ 'type' => 'phone', 'value' => $raw, 'raw' => $raw ];
		}

		// "1001", "#1001"
		if ( preg_match( '/^#?\d{3,}$/', preg_replace( '/[#\s]/', '', $raw ) ) ) {
			return [ 'type' => 'number', 'value' => preg_replace( '/[^0-9]/', '', $raw ), 'raw' => $raw ];
		}

		// "Invoice 1001", "Inv #1001"
		if ( preg_match( '/^(?:invoice|inv|estimate|est|receipt|rec)[#\s._-]*(\d+(?:[.\/_-]\d+)+|\d{3,})/i', $raw, $m ) ) {
			return [ 'type' => 'number', 'value' => $m[1], 'raw' => $raw ];
		}

		return [ 'type' => 'name', 'value' => $raw, 'raw' => $raw ];
	}

	/**
	 * Fetch client/customer detail by ID.
	 */
	public function get_client( $client_id ): ?array {
		$account_id = $this->get_credential( 'fb_account_id' );
		if ( ! $account_id || ! $client_id ) return null;

		$resp = $this->api_get(
			"/accounting/account/{$account_id}/users/clients/{$client_id}"
		);
		$client = $resp['response']['result']['client'] ?? null;
		return $client ? $this->format_client_detail( $client ) : null;
	}

	/* ================================================================
	 * CONNECTION DIAGNOSTICS
	 * ================================================================ */

	public function test_connection(): array {
		if ( ! $this->is_ready() ) {
			return [
				'overall' => [
					'label' => 'Billing',
					'ok'    => false,
					'error' => 'Not connected: connect the billing system in Zorderz → Credentials.',
				],
			];
		}

		$results = [];
		$account_id = $this->get_credential( 'fb_account_id' );

		// Test 1: Profile
		$resp = $this->api_get( '/auth/api/v1/users/me' );
		$results['profile'] = [
			'label' => 'Profile / Account',
			'ok'    => $resp !== null,
			'error' => $this->last_error,
		];

		// Test 2: Invoices
		$resp = $this->api_get(
			"/accounting/account/{$account_id}/invoices/invoices",
			[ 'per_page' => 1 ]
		);
		$results['invoices'] = [
			'label' => 'Invoices (read)',
			'ok'    => $resp !== null,
			'error' => $this->last_error,
		];

		// Test 3: Clients
		$resp = $this->api_get(
			"/accounting/account/{$account_id}/users/clients",
			[ 'per_page' => 1 ]
		);
		$results['clients'] = [
			'label' => 'Clients (read)',
			'ok'    => $resp !== null,
			'error' => $this->last_error,
		];

		return $results;
	}

	/* ================================================================
	 * CREDENTIALS
	 * ================================================================ */

	/** One billing credential from Zorderz Core, or ''. */
	private function get_credential( string $field ): string {
		if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_credential' ) ) {
			return trim( (string) ZDZ_Core_Settings::get_credential( $field ) );
		}
		return '';
	}

	private function get_client_secret(): string {
		return $this->get_credential( 'fb_client_secret' );
	}

	/**
	 * Is a credential present in Core's store? Masked: the value never leaves this method.
	 *
	 * @return array{present:bool,prefix:string,value_masked:string,cascade:string[]}
	 */
	public static function resolve_credential_source( string $field ): array {
		$v = ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_credential' ) )
			? (string) ZDZ_Core_Settings::get_credential( $field ) : '';
		$present = '' !== trim( $v );
		return [ 'present' => $present, 'prefix' => $present ? 'zdz_core_' : '', 'value_masked' => $present ? '•••' : '', 'cascade' => [ 'zdz_core_' ] ];
	}

	/* ================================================================
	 * HTTP
	 * ================================================================ */

	private function api_get( string $path, array $params = [] ): ?array {
		$url = 'https://api.freshbooks.com' . $path;
		if ( ! empty( $params ) ) {
			// Build query with literal brackets (FreshBooks requirement).
			// An ARRAY value repeats the key ('include[]' => [ 'a', 'b' ] becomes include[]=a&include[]=b),
			// which is how FreshBooks takes several includes.
			$parts = [];
			foreach ( $params as $key => $value ) {
				if ( is_array( $value ) ) {
					foreach ( $value as $v ) {
						$parts[] = $key . '=' . rawurlencode( (string) $v );
					}
				} else {
					$parts[] = $key . '=' . rawurlencode( (string) $value );
				}
			}
			$url .= '?' . implode( '&', $parts );
		}
		return $this->api_request( 'GET', $url );
	}

	private function api_request( string $method, string $url, $data = null ): ?array {
		$this->last_error = '';
		$access_token = $this->get_credential( 'fb_access_token' );

		if ( empty( $access_token ) ) {
			$this->last_error = 'FreshBooks access token not found.';
			return null;
		}

		$args = [
			'method'  => $method,
			'timeout' => 30,
			'headers' => [
				'Authorization' => 'Bearer ' . $access_token,
				'Content-Type'  => 'application/json',
				'Api-Version'   => 'alpha',
			],
		];
		if ( $data ) {
			$args['body'] = wp_json_encode( $data );
		}

		$resp = wp_remote_request( $url, $args );
		if ( is_wp_error( $resp ) ) {
			$this->last_error = 'HTTP error: ' . $resp->get_error_message();
			return null;
		}

		$code = wp_remote_retrieve_response_code( $resp );

		// Auto-refresh on 401
		if ( $code === 401 ) {
			$new_token = $this->refresh_token();
			if ( $new_token ) {
				$args['headers']['Authorization'] = 'Bearer ' . $new_token;
				$resp = wp_remote_request( $url, $args );
				if ( is_wp_error( $resp ) ) return null;
				$code = wp_remote_retrieve_response_code( $resp );
			} else {
				$this->last_error = 'Token expired and refresh failed.';
				return null;
			}
		}

		if ( $code >= 400 ) {
			$body = wp_remote_retrieve_body( $resp );
			$this->last_error = "HTTP {$code}: " . substr( $body, 0, 300 );
			// The log gets the error's numbers, not the answer: it can repeat a customer's details.
			preg_match_all( '/"errno"\s*:\s*"?(\d{1,9})/', (string) $body, $errno );
			error_log( "ZRCPT FB {$method} " . strtok( (string) $url, '?' ) . " → {$code}, error " . ( implode( ', ', $errno[1] ) ?: 'not numbered' ) );
			return null;
		}

		return json_decode( wp_remote_retrieve_body( $resp ), true );
	}

	/**
	 * A new access token, asked of Core (ZDZ_Core_FreshBooks, or ZDZ_Token_Service: one refresh at a time for the whole
	 * site) and read back from there.
	 *
	 * @return string|null null when there is none to be had
	 */
	private function refresh_token(): ?string {
		if ( class_exists( 'ZDZ_Core_FreshBooks' ) ) {
			$core = new ZDZ_Core_FreshBooks();
			if ( method_exists( $core, 'refresh_token' ) && $core->refresh_token() ) {
				$fresh = $this->get_credential( 'fb_access_token' );
				return $fresh !== '' ? $fresh : null;
			}
			return null;
		}
		if ( class_exists( 'ZDZ_Token_Service' ) && method_exists( 'ZDZ_Token_Service', 'refresh' ) ) {
			$svc_access = ZDZ_Token_Service::refresh( [
				'client_id'     => $this->get_credential( 'fb_client_id' ),
				'client_secret' => $this->get_client_secret(),
				'refresh_token' => $this->get_credential( 'fb_refresh_token' ),
			] );
			return ( is_string( $svc_access ) && $svc_access !== '' ) ? $svc_access : null;
		}
		$this->last_error = 'The billing access token could not be refreshed: the Zorderz theme is not active.';
		return null;
	}
}
