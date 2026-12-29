<?php
/**
 * ZL_Nutshell: the Nutshell CRM, as Leads uses it: contacts, leads, notes, and what happened on a lead.
 *
 * Nutshell speaks JSON-RPC 2.0. A first "discovery" request names the address this account's requests go to; every other
 * request carries the login (Basic Auth). A lead's description may hold at most 100 characters.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class ZL_Nutshell {

	/**
	 * @var string Nutshell login email (used for Basic Auth and discovery).
	 */
	private $email;

	/**
	 * @var string Nutshell API key.
	 */
	private $api_key;

	/**
	 * @var int JSON-RPC request ID counter.
	 */
	private $_id;

	/**
	 * @var string|null The discovered user-specific API endpoint URL.
	 */
	private $_api_url;

	/**
	 * @var array Log of discovery attempts for diagnostic purposes.
	 */
	private $_discovery_log;

	/**
	 * Without a login of its own (or with half of one) the site's is used: the pair kept in Zorderz, Credentials, else the
	 * theme's settings.
	 *
	 * @param string $email   Nutshell login email.
	 * @param string $api_key Nutshell API key.
	 */
	public function __construct( $email = '', $api_key = '' ) {
		if ( '' === $email && '' === $api_key && class_exists( 'ZL_Admin' )
			&& is_callable( array( 'ZL_Admin', 'managed_nutshell' ) ) ) {
			$managed = ZL_Admin::managed_nutshell();
			if ( null !== $managed ) {
				$email   = $managed['email'];
				$api_key = $managed['api_key'];
			}
		}
		if ( ( '' === $email || '' === $api_key ) && class_exists( 'ZDZ_Core_Settings' ) ) {
			if ( '' === $email && method_exists( 'ZDZ_Core_Settings', 'get_ns_email' ) ) {
				$email = (string) ZDZ_Core_Settings::get_ns_email();
			}
			if ( '' === $api_key && method_exists( 'ZDZ_Core_Settings', 'get_ns_api_key' ) ) {
				$api_key = (string) ZDZ_Core_Settings::get_ns_api_key();
			}
		}
		$this->email          = $email;
		$this->api_key        = $api_key;
		$this->_id            = 0;
		$this->_api_url       = null;
		$this->_discovery_log = array();
	}

	/**
	 * Discover the user-specific API endpoint.
	 * 
	 * Nutshell requires clients to call 'getApiForUsername' on the generic endpoint
	 * to receive a dedicated host (e.g., app01.nutshell.com) for subsequent API calls.
	 * Caches the result in $this->_api_url for the lifecycle of the object.
	 *
	 * @return void
	 */
	private function _discover() {
		// If we already discovered the endpoint, skip.
		if ( $this->_api_url ) {
			return;
		}
		$this->_discovery_log = array();

		// Try HTTPS first, fallback to HTTP if needed during discovery.
		$schemes = array( 'https', 'http' );
		foreach ( $schemes as $scheme ) {
			$discovery_url = "{$scheme}://api.nutshell.com/v1/json";
			$this->_discovery_log[] = "Trying discovery: {$discovery_url}";

			// Build JSON-RPC 2.0 payload for discovery
			$payload = array(
				'jsonrpc' => '2.0',
				'method'  => 'getApiForUsername',
				'params'  => array( 'username' => $this->email ),
				'id'      => 'discovery',
			);

			$response = wp_remote_post(
				$discovery_url,
				array(
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( $payload ),
					'timeout' => 15,
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->_discovery_log[] = "Discovery error ({$scheme}): " . $response->get_error_message();
				continue;
			}

			$status_code = wp_remote_retrieve_response_code( $response );
			$this->_discovery_log[] = "Discovery response: {$status_code}";

			if ( 200 === $status_code ) {
				$data   = json_decode( wp_remote_retrieve_body( $response ), true );
				$result = isset( $data['result'] ) ? $data['result'] : null;

				// Parse the dedicated API host from the result
				if ( is_array( $result ) && ! empty( $result['api'] ) ) {
					$host = $result['api'];
					if ( strpos( $host, 'http' ) === 0 ) {
						$this->_api_url = rtrim( $host, '/' ) . '/api/v1/json';
					} else {
						$this->_api_url = "https://{$host}/api/v1/json";
					}
					$this->_discovery_log[] = "Discovered endpoint: {$this->_api_url}";
					return;
				}
				$this->_discovery_log[] = 'Unexpected discovery response: ' . strlen( (string) wp_remote_retrieve_body( $response ) ) . ' bytes';
			}
		}

		// Fallback to the default app endpoint if discovery completely fails
		$this->_api_url = 'https://app.nutshell.com/api/v1/json';
		$this->_discovery_log[] = "Using fallback endpoint: {$this->_api_url}";
	}

	/**
	 * Execute a JSON-RPC 2.0 call.
	 * 
	 * Handles endpoint discovery, payload formatting, Basic Authentication,
	 * and error parsing.
	 *
	 * @param string $method The RPC method name (e.g., 'newLead').
	 * @param array  $params The RPC parameters.
	 * @return mixed The result data from the JSON-RPC response.
	 * @throws Exception If the HTTP request or RPC call fails.
	 */
	private function _rpc( $method, $params = array() ) {
		$this->_discover();
		$this->_id++;

		$payload = array(
			'jsonrpc' => '2.0',
			'method'  => $method,
			'params'  => $params,
			'id'      => (string) $this->_id,
		);

		// Nutshell uses Basic Auth with the user's email and API key
		$auth_header = 'Basic ' . base64_encode( "{$this->email}:{$this->api_key}" );

		$response = wp_remote_post(
			$this->_api_url,
			array(
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => $auth_header,
				),
				'body'    => wp_json_encode( $payload ),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( "Nutshell HTTP error on '{$method}': " . $response->get_error_message() );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body_json   = wp_remote_retrieve_body( $response );

		if ( 401 === $status_code ) {
			throw new Exception( 'Nutshell authentication failed. Check the Nutshell key and login email on Zorderz → Credentials.' );
		}

		$data = json_decode( (string) $body_json, true );
		$err  = is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : null;

		if ( 200 !== $status_code ) {
			error_log( "Zorderz Leads: the CRM refused '{$method}' (HTTP {$status_code}" . self::error_number( $err ) . ', ' . strlen( (string) $body_json ) . ' bytes)' );
			throw new Exception( "Nutshell API error (HTTP {$status_code}) calling '{$method}'" . self::error_number( $err ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: a method's name and numbers, for the log and for an answer the page shows as text.
		}
		if ( null !== $err ) {
			if ( self::is_sign_in_error( $err ) ) {
				throw new Exception( 'Nutshell authentication failed. Check the Nutshell key and login email on Zorderz → Credentials.' );
			}
			throw new Exception( "Nutshell RPC error on '{$method}'" . self::error_number( $err ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: a method's name and numbers, for the log and for an answer the page shows as text.
		}

		// A web page, or nothing, is no answer. It must not read as "there is no such lead", which marks a lead as deleted
		// and gives its customer to the next search: only the CRM's own "result": null says that.
		if ( ! is_array( $data ) || ! array_key_exists( 'result', $data ) ) {
			error_log( "Zorderz Leads: the CRM gave no answer to '{$method}' (HTTP 200, " . strlen( (string) $body_json ) . ' bytes that are not its own)' );
			throw new Exception( "Nutshell gave no answer to '{$method}' (HTTP 200, but not its own data)" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: a method's name and numbers, for the log and for an answer the page shows as text.
		}
		return $data['result'];
	}

	/** Did the CRM itself answer, with an error about what it was asked? No for silence, a page that is not its own, and a refused sign-in. */
	public static function answered( string $why ): bool {
		return 0 === strpos( $why, 'Nutshell RPC error' );
	}

	/**
	 * The number of an error, for the log and for the page: " (error -32602)", or ''. Never its words: they can repeat what
	 * was sent, a customer's name and address among it.
	 *
	 * @param mixed $err The answer's "error".
	 */
	private static function error_number( $err ): string {
		$n = is_array( $err ) ? ( $err['code'] ?? null ) : null;
		return is_numeric( $n ) ? ' (error ' . (int) $n . ')' : '';
	}

	/** Did it refuse the sign-in, under a status that does not say so? Then the error says so, without its words. */
	private static function is_sign_in_error( $err ): bool {
		$words = is_array( $err ) ? ( $err['message'] ?? '' ) : $err;
		return is_string( $words ) && 1 === preg_match( '/authentication failed|unauthori[sz]ed|invalid (?:api[ _-]?key|login|credentials)/i', $words );
	}

	// -- Nutshell's own methods, by their names ------------------------

	// --- Contacts ---

	/**
	 * Search for a contact by exact email address.
	 */
	public function search_by_email( $email ) {
		return $this->_rpc( 'searchByEmail', array( 'emailAddressString' => $email ) );
	}

	/**
	 * Search contacts by a general string.
	 */
	public function search_contacts( $string, $limit = 10 ) {
		return $this->_rpc( 'searchContacts', array( 'string' => $string, 'limit' => $limit ) );
	}

	/**
	 * Look many emails up at once: one request each, side by side (ZL_Parallel_Dispatch).
	 *
	 * The answer is how things stood when it was asked. Who makes a contact later looks once more first.
	 *
	 * @param string[] $emails  List of email addresses (case-insensitive;
	 *                          dedup happens internally).
	 * @param int      $cap     Max concurrent requests. Default 8.
	 * @return array  Map  email_lower → { contact_id: int|null, raw: array|null }
	 *                Non-matched emails map to { contact_id: null, raw: null }.
	 */
	public function bulk_search_contacts( array $emails, $cap = 8 ) {
		if ( empty( $emails ) ) {
			return array();
		}

		$this->_discover();
		if ( ! $this->_api_url ) {
			throw new Exception( 'Nutshell discovery failed: cannot bulk search.' );
		}

		// Each address once: customers of one household often share one.
		$unique = array();
		foreach ( $emails as $e ) {
			$e = strtolower( trim( (string) $e ) );
			if ( $e !== '' && strpos( $e, '@' ) !== false && ! isset( $unique[ $e ] ) ) {
				$unique[ $e ] = true;
			}
		}
		$unique_list = array_keys( $unique );
		if ( empty( $unique_list ) ) {
			return array();
		}

		$auth = 'Basic ' . base64_encode( "{$this->email}:{$this->api_key}" );
		$requests = array();
		foreach ( $unique_list as $i => $e ) {
			$this->_id++;
			$payload = array(
				'jsonrpc' => '2.0',
				'method'  => 'searchByEmail',
				'params'  => array( 'emailAddressString' => $e ),
				'id'      => 'bulk_' . $this->_id,
			);
			$requests[] = array(
				'id'      => 'em:' . $e,
				'url'     => $this->_api_url,
				'method'  => 'POST',
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => $auth,
				),
				'body'    => wp_json_encode( $payload ),
				'timeout' => 30,
			);
		}

		$results = ZL_Parallel_Dispatch::run( $requests, max( 1, (int) $cap ) );

		// Decode results.
		$out = array();
		foreach ( $unique_list as $e ) {
			$key  = 'em:' . $e;
			$r    = $results[ $key ] ?? null;
			$body = is_array( $r ) ? (string) ( $r['body'] ?? '' ) : '';
			$dec  = $body === '' ? null : json_decode( $body, true );

			if ( is_array( $dec ) && isset( $dec['result'] ) ) {
				$cid = $this->extract_contact_id_or_null( $dec['result'] );
				$out[ $e ] = array(
					'contact_id' => $cid,
					'raw'        => $dec['result'],
				);
			} else {
				// Network error, 5xx, or malformed body — treat as "no match"
				// but surface the error for the caller's audit log.
				$out[ $e ] = array(
					'contact_id' => null,
					'raw'        => null,
					'error'      => is_array( $r ) ? ( $r['error'] ?? '' ) : '',
					'status'     => is_array( $r ) ? (int) ( $r['status'] ?? 0 ) : 0,
				);
			}
		}

		return $out;
	}

	/** The first contact's id in what a search answered, whichever of its two shapes it has; null for none. */
	public function extract_contact_id_or_null( $search ) {
		if ( ! is_array( $search ) ) {
			return null;
		}
		// searchByEmail: { contacts: [ { id: 123, ... }, ... ] }
		if ( isset( $search['contacts'] ) && is_array( $search['contacts'] ) && ! empty( $search['contacts'] ) ) {
			$first = $search['contacts'][0];
			if ( isset( $first['id'] ) ) {
				return (int) $first['id'];
			}
		}
		// searchContacts: flat array of stubs.
		if ( isset( $search[0]['id'] )
			&& isset( $search[0]['entityType'] )
			&& $search[0]['entityType'] === 'Contacts' ) {
			return (int) $search[0]['id'];
		}
		return null;
	}

	/**
	 * Get a specific contact by ID.
	 */
	public function get_contact( $contact_id ) {
		return $this->_rpc( 'getContact', array( 'contactId' => $contact_id ) );
	}

	/**
	 * Create a new contact.
	 */
	public function new_contact( $contact ) {
		return $this->_rpc( 'newContact', array( 'contact' => $contact ) );
	}

	/**
	 * Edit an existing contact. Requires the current revision number ($rev).
	 */
	public function edit_contact( $contact_id, $rev, $contact ) {
		return $this->_rpc( 'editContact', array(
			'contactId' => $contact_id,
			'rev'       => $rev,
			'contact'   => $contact,
		) );
	}

	// --- Leads ---

	/**
	 * Create a new lead.
	 * Its 'description' may hold at most 100 characters.
	 */
	public function new_lead( $lead ) {
		return $this->_rpc( 'newLead', array( 'lead' => $lead ) );
	}

	/**
	 * Edit an existing lead. Requires the current revision number ($rev).
	 */
	public function edit_lead( $lead_id, $rev, $lead ) {
		return $this->_rpc( 'editLead', array(
			'leadId' => $lead_id,
			'rev'    => $rev,
			'lead'   => $lead,
		) );
	}

	/**
	 * Add a note to an entity (Lead, Contact, or Account).
	 */
	public function new_note( $entity, $note ) {
		return $this->_rpc( 'newNote', array( 'entity' => $entity, 'note' => $note ) );
	}

	/**
	 * Search leads by a general string.
	 */
	public function search_leads( $string, $limit = 40 ) {
		return $this->_rpc( 'searchLeads', array( 'string' => $string, 'limit' => $limit ) );
	}

	/**
	 * Get a specific lead by ID.
	 */
	public function get_lead( $lead_id ) {
		return $this->_rpc( 'getLead', array( 'leadId' => $lead_id ) );
	}

	/** The CRM's pipelines, which its API calls stagesets: [ { id, name, … }, … ]. */
	public function find_stagesets() {
		return $this->_rpc( 'findStagesets', array() );
	}

	/**
	 * What happened on a lead: its activities, notes and emails. An empty list when there is nothing.
	 *
	 * @throws Exception When what came is no list: that is not "nothing", which would empty the notes kept here.
	 */
	public function find_timeline_for_lead( $lead_id ) {
		$result = $this->_rpc( 'findTimeline', array(
			'query' => array(
				'leadId' => (int) $lead_id,
			),
		) );

		if ( ! is_array( $result ) ) {
			throw new Exception( "Nutshell gave no answer to 'findTimeline' (no list)" );
		}

		return $result;
	}
}