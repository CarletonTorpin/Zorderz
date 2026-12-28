<?php
/**
 * ZL_Lead_Generator: the work of a lead search, step by step, called by the requests in class-zl-dashboard.php.
 *
 *   paid invoices        a page at a time, from the billing system
 *   enrich_customer()    one customer: name, contact details, what they bought, and what the CRM knows of them
 *   the filters          products, places, spend, the salesperson's service area, the cool-down
 *   score_lead()         0 to 100 from what is known, never from the Ai: how recent, how much, how varied, how often, and
 *                        whether the CRM knows them
 *   the Ai               reads which invoice lines a product filter means, checks each lead against it, and writes the short
 *                        descriptions and the summary. Without an Ai the person's own words filter, and the rest is as it is
 *   the CRM              a contact, a lead and a note with everything a salesperson needs for the call
 *
 * What the business sells, where it works and what its CRM calls things come from its settings and filters (app.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Lead_Generator {

	/** @var ZL_FreshBooks The billing system. */
	private $fb;

	/** @var ZL_Nutshell The CRM. */
	private $ns;

	/** @var ZL_Poe_Client|null The Ai; null when none is set up. */
	private $poe;

	/** @var array The settings (load_settings()). */
	private $settings;

	/**
	 * What the CRM answered for each email, looked up for a whole group of customers at once: email in lower case =>
	 * { contact_id, raw, error, status } (ZL_Nutshell::bulk_search_contacts()).
	 *
	 * @var array<string,array>
	 */
	private $ns_email_cache = array();

	/** @var array<string,array|null> The customers read so far, by id: the lookup above needs their email first. */
	private $fb_client_cache = array();

	/**
	 * Called after every answer inside a long step, so the page sees that the search is alive: fn( step, done, total ).
	 *
	 * @var callable|null
	 */

	/** The initials of who runs the search, for the note in the CRM; "System" for nobody. */
	public static function get_user_initials() {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID ) {
			return 'System';
		}
		$first = trim( $user->first_name );
		$last  = trim( $user->last_name );
		if ( ! empty( $first ) && ! empty( $last ) ) {
			return strtoupper( mb_substr( $first, 0, 1 ) . mb_substr( $last, 0, 1 ) );
		}
		// Fallback to display_name initials
		$parts = preg_split( '/\s+/', trim( $user->display_name ), 2 );
		if ( count( $parts ) >= 2 ) {
			return strtoupper( mb_substr( $parts[0], 0, 1 ) . mb_substr( $parts[1], 0, 1 ) );
		}
		return strtoupper( mb_substr( $user->display_name ?: $user->user_login, 0, 2 ) );
	}

	public function __construct() {
		$this->settings = $this->load_settings();
	}

	/** The settings a search works with. */
	private function load_settings() {
		$sp = function_exists( 'zl_salespeople' ) ? zl_salespeople() : array();

		$excluded = ZL_Choices::rows( strtolower( (string) get_option( ZL_Choices::EXCLUDED_OPTION, '' ) ) );

		return array(
			'leads_per_batch'    => (int) get_option( 'zl_leads_per_batch', 50 ),
			'lookback_days'      => ZL_Choices::lookback(),
			'cooldown_days'      => (int) get_option( 'zl_cooldown_days', 90 ),
			'salespeople'        => $sp,
			'excluded_companies' => $excluded,
			// '' = the platform's own choice (ZL_Poe_Client)
			'ai_model'           => get_option( 'zl_ai_model', '' ),
		);
	}

	// ═══════════════════════════════════════════════════════════════════
	// What a step keeps, and how it says that it is alive
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Give the generator its CRM client directly: the lead groups' queue creates leads with nothing else set up.
	 *
	 * @param object $client Anything with new_lead / new_note / new_contact / get_contact / edit_contact.
	 * @return void
	 */
	public function set_ns_client( $client ) {
		$this->ns = $client;
	}

	/** A customer as the billing system has them, read once in a request; null when there is none. */
	public function get_fb_client_cached( $customer_id ) {
		$cid = (string) $customer_id;
		if ( array_key_exists( $cid, $this->fb_client_cache ) ) {
			return $this->fb_client_cache[ $cid ];
		}
		try {
			$this->fb_client_cache[ $cid ] = $this->fb ? $this->fb->get_client( $cid ) : null;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: a customer could not be read from the billing system, id ' . $cid . ': ' . $e->getMessage() );
			$this->fb_client_cache[ $cid ] = null;
		}
		return $this->fb_client_cache[ $cid ];
	}

	/**
	 * Ask the CRM about many emails at once, before their customers are looked at one by one.
	 *
	 * @param string[] $emails
	 * @param int      $cap    how many at a time
	 * @return int             how many different emails were asked about
	 */
	public function prime_nutshell_cache_from_emails( array $emails, $cap = 8 ) {
		if ( empty( $emails ) || ! $this->ns ) {
			return 0;
		}

		$to_fetch = array();
		foreach ( $emails as $e ) {
			$norm = strtolower( trim( (string) $e ) );
			if ( $norm === '' || strpos( $norm, '@' ) === false ) continue;
			if ( isset( $this->ns_email_cache[ $norm ] ) ) continue;
			$to_fetch[ $norm ] = true;
		}
		$to_fetch = array_keys( $to_fetch );
		if ( empty( $to_fetch ) ) {
			return 0;
		}

		try {
			$results = $this->ns->bulk_search_contacts( $to_fetch, $cap );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: the CRM could not be asked about many at once, so one by one: ' . $e->getMessage() );
			return 0;
		}

		foreach ( $results as $email_lower => $res ) {
			$this->ns_email_cache[ $email_lower ] = is_array( $res ) ? $res : array(
				'contact_id' => null,
				'raw'        => null,
			);
		}
		return count( $results );
	}

	/** What the CRM answered for an email in this step, or null when it was not asked. */
	public function get_cached_nutshell_by_email( $email ) {
		$norm = strtolower( trim( (string) $email ) );
		return $this->ns_email_cache[ $norm ] ?? null;
	}

	/**
	 * Sign in to the billing system and the CRM, and find out who answers Ai questions. Without an Ai a search still runs.
	 *
	 * @throws Exception When the billing system or the CRM is not set up.
	 */
	public function init_clients() {
		$token = ZL_Admin::get_shared_option( 'zl_fb_access_token' );
		if ( empty( $token ) ) {
			throw new Exception( 'The billing system is not connected yet. An administrator connects it on the Leads settings page.' );
		}
		$this->fb = new ZL_FreshBooks( ZL_Admin::get_shared_option( 'zl_fb_client_id' ), ZL_Admin::decrypt_shared( 'zl_fb_client_secret' ), ZL_Admin::get_shared_option( 'zl_fb_account_id' ) );
		$this->fb->set_access_token( $token );

		$this->init_nutshell_only();

		$key   = (string) ZL_Admin::decrypt_shared( 'zl_poe_api_key' );
		$model = (string) $this->settings['ai_model'];
		if ( ZL_Poe_Client::ready( $key, $model ) ) {
			$this->poe = new ZL_Poe_Client( $key, $model );
		} else {
			error_log( 'Zorderz Leads: no Ai is set up, so searches use the person\'s own words. Check Zorderz > Credentials and Zorderz > Ai usage.' );
		}
	}

	/**
	 * Sign in to the CRM alone, for what needs nothing else: a lead sent there after its search.
	 *
	 * @throws Exception When the CRM is not set up.
	 */
	public function init_nutshell_only() {
		$ns_email   = ZL_Admin::get_shared_option( 'zl_ns_email' );
		$ns_api_key = ZL_Admin::decrypt_shared( 'zl_ns_api_key' );

		if ( empty( $ns_email ) || empty( $ns_api_key ) ) {
			throw new Exception( 'The CRM is not set up yet. An administrator adds its login on the Leads settings page.' );
		}

		$this->ns = new ZL_Nutshell( $ns_email, $ns_api_key );
	}

	// ═══════════════════════════════════════════════════════════════════
	// The paid invoices
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * One page of the paid invoices of the look-back.
	 *
	 * @param int|null $lookback_days null: the settings'
	 * @return array { invoices, page, total_pages, total }
	 */
	public function fetch_invoices_page( $lookback_days = null, $page = 1, $per_page = 100, $skip_lines = false ) {
		if ( $lookback_days === null ) {
			$lookback_days = $this->settings['lookback_days'];
		}
		return $this->fb->get_paid_invoices_page( $lookback_days, $page, $per_page, $skip_lines );
	}

	// ═══════════════════════════════════════════════════════════════════
	// One customer
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * One customer with everything a search weighs: contact details and place from the billing system, what they bought, and
	 * what the CRM knows. null when they are on the settings' list of companies to leave out, or cannot be read; $fail_reason
	 * says which.
	 *
	 * @param string $customerid their id in the billing system
	 * @param array  $invoices   their paid invoices
	 * @return array|null
	 */
	public function enrich_customer( $customerid, $invoices, &$fail_reason = null ) {
		$client = $this->get_fb_client_cached( $customerid );
		if ( ! $client ) {
			$fail_reason = 'freshbooks_api';
			return null;
		}

		$fname = isset( $client['fname'] )        ? trim( $client['fname'] ) : '';
		$lname = isset( $client['lname'] )         ? trim( $client['lname'] ) : '';
		$email = isset( $client['email'] )         ? trim( $client['email'] ) : '';
		$org   = isset( $client['organization'] )  ? trim( $client['organization'] ) : '';

		// A whole name may be in the first-name field alone: the first word is the first name.
		if ( empty( $lname ) && ! empty( $fname ) && strpos( $fname, ' ' ) !== false ) {
			$name_parts = explode( ' ', $fname );
			$fname      = array_shift( $name_parts );
			$lname      = implode( ' ', $name_parts );
		}

		// The billing system repeats a person's name as their company when there is none.
		$person_name = strtolower( trim( $fname . ' ' . $lname ) );
		if ( ! empty( $org ) && strtolower( $org ) === $person_name ) {
			$org = '';
		}

		$city  = '';
		$phone = '';

		// The mobile first, then home, then work, then a number written on the address's second line.
		if ( ! empty( $client['mob_phone'] ) ) {
			$phone = trim( $client['mob_phone'] );
		} elseif ( ! empty( $client['home_phone'] ) ) {
			$phone = trim( $client['home_phone'] );
		} elseif ( ! empty( $client['bus_phone'] ) ) {
			$phone = trim( $client['bus_phone'] );
		} elseif ( ! empty( $client['p_street2'] ) ) {
			$phone = $this->extract_phone_from_street2( $client['p_street2'] );
		}

		$zip  = trim( (string) ( $client['p_code'] ?? '' ) );
		$city = ZL_Place::line( (string) ( $client['p_city'] ?? '' ), (string) ( $client['p_province'] ?? '' ), $zip );
		$check_org  = strtolower( $org );
		$check_name = strtolower( $fname . ' ' . $lname );
		foreach ( $this->settings['excluded_companies'] as $excluded ) {
			if ( ! empty( $excluded ) && (
				strpos( $check_org, $excluded ) !== false ||
				strpos( $check_name, $excluded ) !== false
			) ) {
				$fail_reason = 'excluded_company';
				return null;
			}
		}


		$purchase = $this->parse_purchase_history( $invoices );

		$nutshell = $this->enrich_from_nutshell( $email, $fname, $lname );

		if ( empty( $phone ) && ! empty( $nutshell['phone'] ) ) {
			$phone = $nutshell['phone'];
		}

		// The CRM's territory, else the one the postal code is in.
		$territory = $nutshell['territory'];
		if ( empty( $territory ) && ( ! empty( $zip ) || ZL_Sells::by_place() ) && function_exists( 'zl_territory_for_postal' ) ) {
			$territory = zl_territory_for_postal( $zip, (string) ( $client['p_city'] ?? '' ) );
		}

		// The purchases as JSON: much smaller than PHP's own form in what one step leaves for the next.
		return array(
			'freshbooks_client_id' => $customerid,
			'first_name'           => $fname,
			'last_name'            => $lname,
			'email'                => $email,
			'phone'                => $phone,
			'city'                 => $city,
			'organization'         => $org,
			'territory'            => $territory,
			'nutshell_contact_id'  => $nutshell['contact_id'],
			'nutshell_interests'   => $nutshell['interests'],
			'nutshell_custom_fields' => wp_json_encode( $nutshell['custom_fields'] ),
			'purchase_history'     => wp_json_encode( $purchase['items'] ),
			'purchase_summary'     => $purchase['summary'],
			'total_value'          => $purchase['total_value'],
			'most_recent_date'     => $purchase['most_recent_date'],
			'product_categories'   => $purchase['categories'],
			'invoice_count'        => count( $invoices ),
		);
	}

	/**
	 * What a customer bought, from their invoices: every line (the product filter reads them all), the lines that name a
	 * purchase (ZL_Choices::is_ignored_line()), a summary of those, the total, the last date, and the categories they fall in.
	 * 
	 * @param array $invoices Array of FreshBooks invoices.
	 * @return array Parsed history including all items, clean items, summary, total value, etc.
	 */
	public function parse_purchase_history( $invoices ) {
		$items       = array();
		$all_items   = array();
		$total_value = 0.0;
		$most_recent = '';
		$categories  = array();

		foreach ( $invoices as $inv ) {
			$inv_date   = isset( $inv['create_date'] ) ? $inv['create_date'] : '';
			$inv_amount = $this->safe_amount( isset( $inv['amount'] ) ? $inv['amount'] : 0 );
			$total_value += $inv_amount;

			if ( $inv_date > $most_recent ) {
				$most_recent = $inv_date;
			}

			$lines = isset( $inv['lines'] ) ? $inv['lines'] : array();
			foreach ( $lines as $line ) {
				$desc = isset( $line['description'] ) ? $line['description'] : '';
				$name = isset( $line['name'] )        ? $line['name'] : $desc;
				$qty  = isset( $line['qty'] )          ? self::pieces( $line['qty'] ) : 1;
				$amt  = $this->safe_amount( isset( $line['amount'] ) ? $line['amount'] : 0 );

				$item_data = array(
					'date'        => $inv_date,
					'name'        => $name,
					'description' => $desc,
					'qty'         => $qty,
					'amount'      => $amt,
				);

				$all_items[] = $item_data;

				if ( ! ZL_Choices::is_ignored_line( $name ) ) {
					$items[] = $item_data;
				}

				$lower = strtolower( $name . ' ' . $desc );
				foreach ( zl_product_categories() as $cat => $keywords ) {
					foreach ( $keywords as $kw ) {
						if ( strpos( $lower, $kw ) !== false ) {
							$categories[ $cat ] = true;
							break 2;
						}
					}
				}
			}
		}

		$parts = array();
		foreach ( $items as $item ) {
			$label = trim( $item['name'] );
			if ( strpos( $label, "\n" ) !== false ) {
				$label = trim( explode( "\n", $label )[0] );
			}
			if ( strlen( $label ) > 60 ) {
				$label = substr( $label, 0, 57 ) . '...';
			}
			$label .= self::times( $item['qty'] );
			$parts[] = $label;
		}
		$unique_parts = array_unique( $parts );
		$summary = implode( ', ', array_slice( $unique_parts, 0, 8 ) );
		if ( count( $unique_parts ) > 8 ) {
			$summary .= ' + ' . ( count( $unique_parts ) - 8 ) . ' more';
		}

		return array(
			'items'            => $all_items,
			'clean_items'      => $items,
			'summary'          => $summary,
			'total_value'      => $total_value,
			'most_recent_date' => $most_recent,
			'categories'       => array_keys( $categories ),
		);
	}

	/**
	 * An amount as the billing system sends one, a number or { amount, code }.
	 * 
	 * @param mixed $val Amount value.
	 * @return float Safe float amount.
	 */
	private function safe_amount( $val ) {
		if ( is_array( $val ) && isset( $val['amount'] ) ) {
			return (float) $val['amount'];
		}
		return (float) $val;
	}

	/**
	 * What the CRM knows of a customer: found by email, else by name.
	 * 
	 * @param string $email Email address.
	 * @param string $fname First name.
	 * @param string $lname Last name.
	 * @return array Enrichment result including contact_id, territory, interests, and custom_fields.
	 */
	private function enrich_from_nutshell( $email, $fname, $lname ) {
		$result = array(
			'contact_id'    => '',
			'phone'         => '',
			'territory'     => '',
			'interests'     => '',
			'custom_fields' => array(),
		);

		try {
			$contact_id = null;

			// The email was asked about for the whole group already; "no contact" there is an answer too.
			if ( ! empty( $email ) ) {
				$cached = $this->get_cached_nutshell_by_email( $email );
				if ( is_array( $cached ) ) {
					$contact_id = $cached['contact_id'] ?? null;
				} else {
					$search     = $this->ns->search_by_email( $email );
					$contact_id = $this->extract_contact_id_from_search( $search );
				}
			}

			if ( $contact_id === null && ( ! empty( $fname ) || ! empty( $lname ) ) ) {
				$search_str = trim( $fname . ' ' . $lname );
				$search     = $this->ns->search_contacts( $search_str, 5 );
				$contact_id = $this->extract_contact_id_from_search( $search );
			}

			if ( $contact_id === null ) {
				return $result;
			}

			$result['contact_id'] = (string) $contact_id;

			$contact = $this->ns->get_contact( $contact_id );
			if ( empty( $contact ) ) {
				return $result;
			}

			$custom = $this->extract_custom_fields( $contact );

			$result['custom_fields'] = $custom;

			$result['phone'] = $this->extract_phone_from_contact( $contact );

			$territory_field = ZL_Choices::territory_field();
			if ( '' !== $territory_field && ! empty( $custom[ $territory_field ] ) ) {
				$result['territory'] = trim( $custom[ $territory_field ] );
			}

			// The CRM's own fields that say what a customer is interested in: field name => label (none until a filter names them).
			$interest_parts  = array();
			$interest_fields = array_keys( (array) apply_filters( 'zl_crm_interest_fields', array() ) );
			foreach ( $interest_fields as $field ) {
				if ( isset( $custom[ $field ] ) && $custom[ $field ] !== '' ) {
					$interest_parts[] = $field . ': ' . $custom[ $field ];
				}
			}
			$result['interests'] = implode( '; ', $interest_parts );

		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: the CRM could not be read for a customer: ' . $e->getMessage() );
		}

		return $result;
	}

	/**
	 * Extract a usable contact ID from various Nutshell search response formats.
	 *
	 * searchByEmail returns:  { contacts: [{id: 123, ...}], leads: [...] }
	 * searchContacts returns: [{id: 123, entityType: "Contacts", ...}]
	 * 
	 * @param array $search Search response array.
	 * @return int|null Contact ID or null.
	 */
	private function extract_contact_id_from_search( $search ) {
		if ( empty( $search ) || ! is_array( $search ) ) {
			return null;
		}

		// Format: { contacts: [{id:…}] } (searchByEmail)
		if ( isset( $search['contacts'] ) && is_array( $search['contacts'] ) ) {
			foreach ( $search['contacts'] as $c ) {
				if ( isset( $c['id'] ) ) {
					return (int) $c['id'];
				}
			}
		}

		// Format: [{id:…, entityType:"Contacts"}] (searchContacts)
		if ( isset( $search[0] ) ) {
			foreach ( $search as $item ) {
				if ( isset( $item['id'] ) ) {
					$entity = isset( $item['entityType'] ) ? $item['entityType'] : '';
					if ( empty( $entity ) || $entity === 'Contacts' ) {
						return (int) $item['id'];
					}
				}
			}
		}

		// Single object: {id: 123}
		if ( isset( $search['id'] ) ) {
			return (int) $search['id'];
		}

		return null;
	}

	/** A contact's own fields in the CRM, name => value, whichever way it sends them; its tags under '_tags'. */
	private function extract_custom_fields( $contact ) {
		$fields = array();

		// Primary: 'customFields' keyed by field-ID
		if ( isset( $contact['customFields'] ) && is_array( $contact['customFields'] ) ) {
			foreach ( $contact['customFields'] as $fd ) {
				if ( ! is_array( $fd ) ) {
					continue;
				}
				$name  = isset( $fd['name'] )  ? $fd['name']  : ( isset( $fd['label'] ) ? $fd['label'] : '' );
				$value = isset( $fd['value'] ) ? $fd['value'] : '';

				// Multi-select values are arrays
				if ( is_array( $value ) ) {
					$value = implode( ', ', $value );
				}

				if ( ! empty( $name ) ) {
					$fields[ $name ] = (string) $value;
				}
			}
		}

		// Tags
		if ( isset( $contact['tags'] ) && is_array( $contact['tags'] ) ) {
			$fields['_tags'] = implode( ', ', $contact['tags'] );
		}

		return $fields;
	}

	/**
	 * A phone number written on the second line of an address ("555-555-0148"), or '' when that line is part of the address
	 * ("Apt 2B").
	 */
	private function extract_phone_from_street2( $street2 ) {
		if ( empty( $street2 ) || ! is_string( $street2 ) ) {
			return '';
		}

		$trimmed = trim( $street2 );
		if ( empty( $trimmed ) ) {
			return '';
		}

		// Strip everything except digits
		$digits_only = preg_replace( '/[^0-9]/', '', $trimmed );

		if ( strlen( $digits_only ) < 7 || strlen( $digits_only ) > 15 ) {
			return '';
		}

		// Mostly digits and the marks a phone is written with.
		$non_space   = preg_replace( '/\s/', '', $trimmed );
		$phone_chars = preg_replace( '/[^0-9\-\(\)\.\+]/', '', $non_space );
		if ( strlen( $non_space ) > 0 && ( strlen( $phone_chars ) / strlen( $non_space ) ) < 0.6 ) {
			return '';
		}

		return $trimmed;
	}

	/** The first phone number of a contact in the CRM, or ''. */
	private function extract_phone_from_contact( $contact ) {
		if ( ! isset( $contact['phone'] ) || ! is_array( $contact['phone'] ) ) {
			return '';
		}
		foreach ( $contact['phone'] as $ph ) {
			$number = '';
			if ( is_array( $ph ) ) {
				$number = isset( $ph['number'] ) ? $ph['number'] : ( isset( $ph['value'] ) ? $ph['value'] : '' );
			} elseif ( is_string( $ph ) ) {
				$number = $ph;
			}
			if ( ! empty( trim( $number ) ) ) {
				return trim( $number );
			}
		}
		return '';
	}

	// ═══════════════════════════════════════════════════════════════════
	// The product filter
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Which of the invoices' lines does a product filter mean? The Ai reads the list of line names once for the whole search.
	 *
	 * A host ends a request after a fixed time whatever set_time_limit() says, so a caller inside one gives the seconds it can
	 * spare. With too few left the Ai is not asked; past them its answer is not waited for. Either way the search goes on with
	 * the person's own words ('raw_keywords'), which matches_product_filter() matches as whole words, and 'timed_out' says why.
	 *
	 * @param array  $unique_names   Array of unique line-item name strings.
	 * @param string $filter_string  The user's product filter query.
	 * @param int    $max_seconds    The most this call may take; 0 = the Ai client's own patience.
	 * @return array Array with 'matched_names', 'keywords', 'raw_keywords', 'ai_used', etc.; 'not_asked' (names, lines, or people)
	 *               where there was nothing the Ai could be asked, which is no failure.
	 */
	public function ai_expand_product_filter_from_names( $unique_names, $filter_string, $max_seconds = 0 ) {
		error_log( 'Zorderz Leads: Found ' . count( $unique_names ) . ' unique line item names/descriptions for Ai filter expansion' );

		$raw_keywords = preg_split( '/[,\/;]+/', strtolower( $filter_string ) );
		$raw_keywords = array_values( array_filter( array_map( 'trim', $raw_keywords ) ) );
		$max_seconds  = (int) $max_seconds;
		$unique_names = array_values( (array) $unique_names );

		if ( ! $this->poe || empty( $unique_names ) ) {
			$reason = ! $this->poe ? 'The Ai is not set up' : 'No line item names found in invoice data';
			error_log( 'Zorderz Leads: Ai filter expansion skipped: ' . $reason );
			return array(
				'matched_names' => array(),
				'keywords'      => $raw_keywords,
				'raw_keywords'  => $raw_keywords,
				'ai_used'       => false,
				'error'         => $reason,
			);
		}
		if ( $max_seconds > 0 && $max_seconds < ZL_Poe_Client::MIN_SECONDS ) {
			error_log( 'Zorderz Leads: Ai filter expansion skipped: only ' . $max_seconds . 's of the request left' );
			return array(
				'matched_names' => array(),
				'keywords'      => $raw_keywords,
				'raw_keywords'  => $raw_keywords,
				'ai_used'       => false,
				'timed_out'     => true,
				'no_time'       => true,
				'error'         => 'no time left in the request for the Ai step',
			);
		}

		// A line about where or who says nothing of what was bought, so it is not asked about. The others keep their number in the
		// whole list: the answer comes back by number, and the wording it stands for is looked up here.
		$outside = $this->told_outside();
		$filter  = $outside ? ZDZ_Plain_Words::asked( $filter_string ) : trim( (string) $filter_string );
		$asked   = array();
		foreach ( array_slice( $unique_names, 0, 500, true ) as $i => $n ) {
			$n = trim( (string) preg_replace( '/\s+/', ' ', (string) $n ) );
			if ( '' !== $n && ! ZDZ_Plain_Words::where_or_who( $n ) ) {
				$asked[ $i + 1 ] = $n;
			}
		}
		$not_asked = $outside && ! ZDZ_Plain_Words::knows_people() ? 'people' : ( '' === $filter ? 'names' : ( ! $asked ? 'lines' : '' ) );
		if ( '' !== $not_asked ) {
			error_log( 'Zorderz Leads: Ai filter expansion not asked: ' . $not_asked );
			return array(
				'matched_names' => array(),
				'keywords'      => $raw_keywords,
				'raw_keywords'  => $raw_keywords,
				'ai_used'       => false,
				'not_asked'     => $not_asked,
				'error'         => 'not asked: ' . $not_asked,
			);
		}
		foreach ( $outside ? ZDZ_Plain_Words::clean_all( $asked, array(), $filter ) : $asked as $i => $n ) {
			$asked[ $i ] = 'Item ' . $i . ': ' . ( $outside && mb_strlen( $n ) > 300 ? mb_substr( $n, 0, 297 ) . '...' : $n ); // not "100. ": a number after "garden gate" reads as its code
		}
		$names_list = implode( "\n", $asked );

		$biz       = self::described();
		$shorthand = '';
		$alias_map = function_exists( 'zl_product_aliases' ) ? zl_product_aliases() : array();
		if ( ! empty( $alias_map ) ) {
			$shorthand = "THE BUSINESS'S OWN SHORT WORDS (treat these as the same when matching):\n";
			foreach ( $alias_map as $trigger => $aliases ) {
				$shorthand .= '- "' . $trigger . '" also matches: ' . implode( ', ', (array) $aliases ) . "\n";
			}
			$shorthand .= "\n";
		}
		// Our own instructions and the words of the invoices are kept apart: the coder reads the second as notes that may
		// name a customer.
		$intro = "You are a STRICT product-matching assistant for {$biz}.\n\n"
			. "The user wants to find customers who purchased products matching this filter:";
		$rules = "Below is the complete list of line-item names from the business's invoices. "
			. "Identify ONLY line items that SPECIFICALLY match the filter categories.\n\n"
			. $shorthand
			. "MATCHING RULES:\n"
			. "- Match items that relate to the specific product types in the filter, including any short word listed above\n"
			. "- A narrower filter category is NOT matched by an unrelated broader item\n"
			. "- A bare generic material/word alone is NOT a match — the product type must specifically match\n"
			. "- Generic terms only match if the filter is equally generic\n"
			. "- Each filter term (comma-separated) is a separate product category to match\n"
			. "- When in doubt about a short word, include the item (the downstream validator will double-check)\n\n"
			. 'LINE ITEMS:';
		$form  = "Return ONLY the matching line-item numbers as a comma-separated list. "
			. "Example: 1,4,7,12,15\n"
			. "If NONE match, return: NONE\n"
			. "Also add a line starting with KEYWORDS: followed by comma-separated lowercase search "
			. "phrases that specifically describe the filter products. Include both multi-word phrases "
			. "AND any specific single-word product terms. "
			. "Do NOT include overly generic single words. "
			. "Example format: <specific phrase>, <specific phrase>, <specific term>";
		$prompt = array( self::ours( $intro ), self::theirs( "FILTER: \"{$filter}\"" ), self::ours( $rules ), self::theirs( $names_list ), self::ours( $form ) );

		error_log( 'Zorderz Leads: Ai filter expansion: sending ' . count( $unique_names ) . ' items' );

		try {
			$response = $this->poe->query( $prompt, null, '', 0.0, array(
				'thinking_budget' => 32768,
				'web_search'      => false,
			), array( 'role' => 'classify', 'plain' => $this->product_words( $filter ), 'sums' => true, 'checked' => $outside ) + ( $max_seconds > 0 ? array( 'timeout' => $max_seconds ) : array() ) );
			$result   = trim( $response );

			$matched_names = array();
			$ai_keywords   = array();

			$lines = explode( "\n", $result );
			foreach ( $lines as $line ) {
				$line = trim( $line );

				if ( stripos( $line, 'KEYWORDS:' ) === 0 ) {
					$kw_str      = trim( substr( $line, 9 ) );
					$ai_keywords = array_filter( array_map( array( 'ZDZ_Plain_Words', 'drop_marks' ), preg_split( '/[,;]+/', strtolower( $kw_str ) ) ) ); // never "[private] tables", which nothing matches
					continue;
				}

				// Parse number list (e.g., "1,4,7,12,15", "1, 4, 7", or "Item 1, Item 4")
				$line = (string) preg_replace( '/\bitems?\b[\s#:]*/i', '', $line );
				if ( preg_match( '/^[\d,\s]+$/', $line ) ) {
					$nums = array_filter( array_map( 'intval', preg_split( '/[,\s]+/', $line ) ) );
					foreach ( $nums as $num ) {
						$idx = $num - 1;
						if ( isset( $unique_names[ $idx ] ) ) {
							$matched_names[] = strtolower( $unique_names[ $idx ] );
						}
					}
				}

				if ( strtoupper( $line ) === 'NONE' ) {
					break;
				}
			}

			error_log( 'Zorderz Leads: Ai filter expansion: ' . count( $matched_names ) . ' matched names, ' . count( $ai_keywords ) . ' keywords' );

			$all_keywords = array_unique( array_merge( $raw_keywords, $ai_keywords ) );

			return array(
				'matched_names' => $matched_names,
				'keywords'      => $all_keywords,
				'raw_keywords'  => $raw_keywords,
				'ai_used'       => true,
				'ai_response'   => $result,
			);
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: Ai filter expansion error: ' . get_class( $e ) . ': ' . $e->getMessage() );
			return array(
				'matched_names' => array(),
				'keywords'      => $raw_keywords,
				'raw_keywords'  => $raw_keywords,
				'ai_used'       => false,
				'timed_out'     => $max_seconds > 0 && ZL_Poe_Client::is_timeout( $e->getMessage() ),
				'error'         => get_class( $e ) . ': ' . $e->getMessage(),
			);
		}
	}

	/**
	 * Did this customer buy what the product filter means: one of the lines the Ai named, or one of its phrases in their
	 * purchases?
	 *
	 * @param array $candidate      Enriched candidate data.
	 * @param array $expanded_filter What ai_expand_product_filter_from_names() answered, or the filter as it was typed.
	 * @return bool True if any purchase item matches.
	 */
	public function matches_product_filter( $candidate, $expanded_filter ) {
		if ( empty( $expanded_filter ) ) {
			return true;
		}

		if ( is_string( $expanded_filter ) ) {
			$raw = array_values( array_filter( array_map( 'trim', preg_split( '/[,\/;]+/', strtolower( $expanded_filter ) ) ) ) );
			$expanded_filter = array(
				'matched_names' => array(),
				'keywords'      => $raw,
				'raw_keywords'  => $raw,   // a plain filter is the person's own words, with no Ai behind it
				'ai_used'       => false,
			);
		}

		$matched_names = isset( $expanded_filter['matched_names'] ) ? $expanded_filter['matched_names'] : array();
		$keywords      = isset( $expanded_filter['keywords'] ) ? $expanded_filter['keywords'] : array();

		if ( empty( $matched_names ) && empty( $keywords ) ) {
			return true;
		}

		$search_parts = array();
		$search_parts[] = $candidate['purchase_summary'] ?? '';
		$search_parts[] = $candidate['nutshell_interests'] ?? '';

		$line_names = array();
		$ph = $candidate['purchase_history'] ?? '';
		if ( ! empty( $ph ) ) {
			$ph_items = is_array( $ph ) ? $ph : json_decode( $ph, true );
			if ( ! is_array( $ph_items ) ) { $ph_items = array(); }
			foreach ( $ph_items as $item ) {
				$n = strtolower( $item['name'] ?? '' );
				$d = strtolower( $item['description'] ?? '' );
				$search_parts[] = $n;
				$search_parts[] = $d;
				if ( ! empty( $n ) ) { $line_names[] = $n; }
				if ( ! empty( $d ) ) { $line_names[] = $d; }
			}
		}

		$full_text = strtolower( implode( ' ', $search_parts ) );

		foreach ( $matched_names as $mn ) {
			foreach ( $line_names as $ln ) {
				if ( $ln === $mn || strpos( $ln, $mn ) !== false || strpos( $mn, $ln ) !== false ) {
					return true;
				}
			}
		}

		// The business's own short words for what it sells (zl_product_aliases) stand for each other.
		$all_keywords = $keywords;
		$aliases_map  = zl_product_aliases();
		if ( ! empty( $aliases_map ) ) {
			foreach ( $keywords as $kw ) {
				foreach ( $aliases_map as $trigger => $aliases ) {
					if ( strpos( $kw, $trigger ) !== false || strpos( $trigger, $kw ) !== false ) {
						$all_keywords = array_merge( $all_keywords, (array) $aliases );
					}
				}
			}
			$all_keywords = array_unique( $all_keywords );
		}

		// Phrases of two words or more, and the single words the business says are clear enough (zl_single_word_product_terms):
		// any other single word is in too many lines.
		$allowed_singles = zl_single_word_product_terms();
		foreach ( $all_keywords as $kw ) {
			if ( empty( $kw ) ) {
				continue;
			}
			$word_count      = count( array_filter( explode( ' ', $kw ) ) );
			$is_safe_single  = ( $word_count === 1 && in_array( strtolower( $kw ), $allowed_singles, true ) );
			if ( ( $word_count >= 2 || $is_safe_single ) && strpos( $full_text, $kw ) !== false ) {
				return true;
			}
		}

		// When no Ai expanded the filter (it ran out of time, failed, or is not set up), the person's own single words
		// count too, as WHOLE words with an optional plural: "lamp" finds "Lamps" and "lamp-shade", not "clamp". A business's
		// most general words (zl_general_product_words) are left out: alone they would take nearly every customer.
		if ( empty( $expanded_filter['ai_used'] ) && ! empty( $expanded_filter['raw_keywords'] ) && is_array( $expanded_filter['raw_keywords'] ) ) {
			return self::has_whole_word( $full_text, $expanded_filter['raw_keywords'], zl_general_product_words() );
		}

		return false;
	}

	/**
	 * Pure. Does the text hold one of these single words as a whole word (a plural "s" / "es" allowed)? Words of fewer than
	 * three letters, phrases, and the words in $general are not looked for.
	 *
	 * @param string   $text    lower case
	 * @param string[] $words
	 * @param string[] $general lower case
	 */
	public static function has_whole_word( $text, array $words, array $general = array() ): bool {
		$text = (string) mb_convert_encoding( (string) $text, 'UTF-8', 'UTF-8' );   // a cut-off character would make every pattern fail
		foreach ( $words as $kw ) {
			$kw = strtolower( trim( (string) $kw ) );
			if ( mb_strlen( $kw ) < 3 || count( array_filter( explode( ' ', $kw ) ) ) !== 1 || in_array( $kw, $general, true ) ) {
				continue;
			}
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $kw, '/' ) . '(?:e?s)?(?![\p{L}\p{N}])/u', $text ) ) {
				return true;
			}
		}
		return false;
	}

	// ═══════════════════════════════════════════════════════════════════
	// The cool-down
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Was this customer made a lead lately?
	 * 
	 * @param string $freshbooks_client_id The FreshBooks customer ID.
	 * @return bool True if within cooldown period.
	 */
	public function is_within_cooldown( $freshbooks_client_id ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'zl_lead_history';
		$days    = $this->settings['cooldown_days'];
		$cutoff  = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE freshbooks_client_id = %s AND last_generated_at > %s LIMIT 1",
			$freshbooks_client_id,
			$cutoff
		) );

		return ! empty( $row );
	}

	// ═══════════════════════════════════════════════════════════════════
	// The score
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * How promising a lead is, 0 to 100, from what is known:
	 *
	 *   how recent    25   the last invoice within 90 days; 20, 15, 10 and 5 the older it is
	 *   how much      25   what they spent, beside the middle customer of the search or the business's own steps
	 *                      (ZL_Choices::value_points())
	 *   how varied    20   5 for each product category they bought from
	 *   how often     15   five invoices or more; 10 for three, 7 for two, 3 for one
	 *   known         10   5 for a contact in the CRM, 5 for interests noted there
	 *   season         5   what the business gives this month (ZL_Sells; the `zl_seasonality_boost` filter), 1-12 => points
	 *
	 * @param array $candidate Enriched candidate data from enrich_customer().
	 * @return float Score 0–100.
	 */
	public function score_lead( $candidate, float $middle = 0.0 ) {
		$score = 0.0;

		$mr = $candidate['most_recent_date'];
		if ( ! empty( $mr ) ) {
			$days_ago = max( 0, ( time() - strtotime( $mr ) ) / 86400 );
			if ( $days_ago < 90 )       { $score += 25; }
			elseif ( $days_ago < 180 )  { $score += 20; }
			elseif ( $days_ago < 365 )  { $score += 15; }
			elseif ( $days_ago < 730 )  { $score += 10; }
			else                        { $score += 5;  }
		}

		$score += ZL_Choices::value_points( $candidate['total_value'], $middle );

		$cat_count = count( $candidate['product_categories'] );
		$score += min( 20, $cat_count * 5 );

		$inv = $candidate['invoice_count'];
		if ( $inv >= 5 )      { $score += 15; }
		elseif ( $inv >= 3 )  { $score += 10; }
		elseif ( $inv >= 2 )  { $score += 7;  }
		else                  { $score += 3;  }

		if ( ! empty( $candidate['nutshell_contact_id'] ) ) { $score += 5; }
		if ( ! empty( $candidate['nutshell_interests'] ) )  { $score += 5; }

		$season = (array) apply_filters( 'zl_seasonality_boost', ZL_Sells::get()['season'] );
		if ( ! empty( $season ) ) {
			$month = (int) current_time( 'n' );
			if ( isset( $season[ $month ] ) ) {
				$score += min( 5, max( 0, (int) $season[ $month ] ) );
			}
		}

		return min( 100.0, $score );
	}

	// ═══════════════════════════════════════════════════════════════════
	// The filters
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * The candidates in a salesperson's territories. With no service area set, everybody. With one, whoever is in another
	 * territory, or in none that is known, is held back, and how many is said (zl_log_disposition()), so kept and held
	 * always add up to what came in.
	 *
	 * @param array  $candidates       Array of enriched candidate data.
	 * @param string $salesperson_code  Salesperson code ("AB").
	 * @return array Candidates within coverage (all, when coverage is unconfigured).
	 */
	public function filter_by_territory( $candidates, $salesperson_code ) {
		$total = is_array( $candidates ) ? count( $candidates ) : 0;

		if ( ! function_exists( 'zl_coverage_configured' ) || ! zl_coverage_configured() ) {
			return $candidates;
		}

		$sp = null;
		foreach ( $this->settings['salespeople'] as $s ) {
			if ( strtoupper( $s['code'] ) === strtoupper( $salesperson_code ) ) {
				$sp = $s;
				break;
			}
		}

		if ( ! $sp ) {
			throw new Exception( "There is no salesperson '{$salesperson_code}' on the Leads settings page." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by the search: logged, kept, and answered as JSON, which the page's script escapes
		}

		$territory_codes = ZL_Sells::codes_of( $sp );
		$filtered        = array();
		$held_unresolved = 0;
		$held_other_area = 0;

		foreach ( $candidates as $c ) {
			$lead_territory = strtoupper( trim( $c['territory'] ?? '' ) );

			if ( $lead_territory === '' ) {
				$held_unresolved++;
				continue;
			}
			if ( ZL_Sells::covers( $lead_territory, $territory_codes ) ) {
				$filtered[] = $c;
			} else {
				$held_other_area++;
			}
		}

		if ( $held_unresolved > 0 && function_exists( 'zl_log_disposition' ) ) {
			zl_log_disposition( 'territory_unmatched', array(
				'salesperson' => $salesperson_code,
				'held'        => $held_unresolved,
				'of_input'    => $total,
				'policy'      => 'hold_for_review',
				'reason'      => 'postal code did not resolve to any territory',
			) );
		}
		if ( $held_other_area > 0 && function_exists( 'zl_log_disposition' ) ) {
			zl_log_disposition( 'territory_out_of_area', array(
				'salesperson' => $salesperson_code,
				'held'        => $held_other_area,
				'of_input'    => $total,
				'kept'        => count( $filtered ),
			) );
		}

		return $filtered;
	}

	// ═══════════════════════════════════════════════════════════════════
	// Places and spend
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * The candidates of one or more places: a city, a region or a postal code, separated by commas, found anywhere in their
	 * place line.
	 */
	public function filter_by_city_zip( $candidates, $city_zip_filter ) {
		$terms = is_string( $city_zip_filter ) ? array_filter( array_map( 'trim', explode( ',', mb_strtolower( $city_zip_filter ) ) ), 'strlen' ) : array();
		if ( ! $terms ) {
			return $candidates;
		}
		return array_values( array_filter( $candidates, static function ( $c ) use ( $terms ) {
			$place = mb_strtolower( (string) ( $c['city'] ?? '' ) );
			foreach ( $terms as $term ) {
				if ( false !== strpos( $place, $term ) ) {
					return true;
				}
			}
			return false;
		} ) );
	}

	/**
	 * The candidates who spent from $spend_min to $spend_max in the time looked at; 0 or empty is no limit on that side.
	 *
	 * @param array     $candidates Array of enriched candidate data.
	 * @param float|int $spend_min  Minimum total spend (0 or empty = no minimum).
	 * @param float|int $spend_max  Maximum total spend (0 or empty = no maximum).
	 * @return array Filtered candidates within the spend range.
	 */
	public function filter_by_spend( $candidates, $spend_min, $spend_max ) {
		$min = (float) $spend_min;
		$max = (float) $spend_max;

		if ( empty( $min ) && empty( $max ) ) {
			return $candidates;
		}

		$filtered = array();

		foreach ( $candidates as $candidate ) {
			$total = (float) ( $candidate['total_value'] ?? 0 );

			if ( ! empty( $min ) && $total < $min ) {
				continue;
			}

			if ( ! empty( $max ) && $total > $max ) {
				continue;
			}

			$filtered[] = $candidate;
		}

		return $filtered;
	}

	// ═══════════════════════════════════════════════════════════════════
	// What the Ai is shown of a customer
	// ═══════════════════════════════════════════════════════════════════

	/** A part of a question that this app wrote. */
	private static function ours( string $text ): array {
		return array( 'type' => 'text', 'text' => $text, 'company' => true );
	}

	/** A part of a question that holds a person's words or an invoice's: the coder looks for names in it. */
	private static function theirs( string $text ): array {
		return array( 'type' => 'text', 'text' => $text );
	}

	/** Words that are products and never people in this question: what the business sells and what was searched for. */
	private function product_words( string $filter = '' ): array {
		$out = (array) preg_split( '/[,\/;]+/u', $filter, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( function_exists( 'zl_product_aliases' ) ? zl_product_aliases() : array() as $word => $same ) {
			$out = array_merge( $out, array( (string) $word ), array_map( 'strval', (array) $same ) );
		}
		foreach ( function_exists( 'zl_product_categories' ) ? zl_product_categories() : array() as $name => $words ) {
			$out = array_merge( $out, array( (string) $name ), array_map( 'strval', (array) $words ) );
		}
		return array_merge( $out, function_exists( 'zl_general_product_words' ) ? zl_general_product_words() : array() );
	}

	/** Does whoever answers keep what it is asked, or pass it on? Then a customer's words go only as far as they are known to be harmless. */
	private function told_outside( string $role = 'classify' ): bool {
		return $this->poe && method_exists( $this->poe, 'outside' ) && $this->poe->outside( $role );
	}

	/** A quantity as it was billed: 2.5 stays 2.5, a whole one is a whole number, and what is no number is 0. */
	private static function pieces( $v ) {
		$n = is_numeric( $v ) ? round( (float) $v, 4 ) : 0.0;
		return floor( $n ) === $n && abs( $n ) < 1e9 ? (int) $n : $n;
	}

	/** The same in words, with the business's own decimal mark. */
	private static function pieces_text( $n ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? (string) ZDZ_Business_Profile::typed_number( (string) $n ) : (string) $n;
	}

	/** " (x3)" behind the name of what was bought; nothing for one, or for none. */
	private static function times( $qty ): string {
		return $qty > 0 && 1 !== $qty ? ' (x' . self::pieces_text( $qty ) . ')' : '';
	}

	/** A summary of purchases ("Table lamp (x2), Address - ..., ...") without the parts about where or who. */
	private static function bought( $summary ): string {
		return implode( ', ', array_filter( explode( ', ', (string) $summary ), static function ( $part ) { return ! ZDZ_Plain_Words::where_or_who( $part ); } ) );
	}

	/**
	 * Words of one lead as the Ai is asked about them, in one line each: with a cover over what the lead's own row holds of its
	 * customer, or, for an outside service, only the words that are known to be harmless. No question names a customer: a lead is
	 * its number, and the answer finds it again by that.
	 *
	 * @param string[] $texts
	 * @param string   $filter the search they are read for, as ZDZ_Plain_Words::asked() gave it.
	 */
	private static function as_asked( array $texts, array $lead, ZDZ_LLM_Cover $cover, bool $outside, string $filter = '' ): array {
		if ( $outside ) {
			$texts = ZDZ_Plain_Words::clean_all( $texts, $lead, $filter );
		} else {
			$who   = self::who( $lead ) + array( 'name' => trim( ( $lead['first_name'] ?? '' ) . ' ' . ( $lead['last_name'] ?? '' ) ) );
			$texts = array_map( static function ( $t ) use ( $cover, $who ) { return $cover->hide( (string) $t, $who ); }, $texts );
		}
		return array_map( static function ( $t ) { return trim( (string) preg_replace( '/\s+/', ' ', (string) $t ) ); }, $texts );
	}

	/** What a lead's own row holds of its customer, for the cover (ZDZ_LLM_Cover). */
	private static function who( array $lead ): array {
		$of = array( 'first' => 'first_name', 'last' => 'last_name', 'company' => 'organization', 'email' => 'email', 'phone' => 'phone', 'street' => 'street' );
		return array_map( static function ( $k ) use ( $lead ) { return $lead[ $k ] ?? ''; }, $of );
	}

	// ═══════════════════════════════════════════════════════════════════
	// How many of what
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * How many of each product category (zl_product_categories) a customer bought, only those above none: { "Lamps": 10 }.
	 * A line counts for the first category one of whose words is in it. With no categories set, nothing is counted.
	 *
	 * @param array $items purchases, each with 'name' and 'qty'
	 */
	public function infer_product_counts( $items ) {
		if ( empty( $items ) || ! is_array( $items ) ) {
			return array();
		}

		$patterns = zl_product_categories();
		if ( empty( $patterns ) ) {
			return array();
		}
		$counts = array_fill_keys( array_keys( $patterns ), 0 );

		foreach ( $items as $item ) {
			$name  = strtolower( trim( $item['name'] ?? '' ) );
			$qty   = self::pieces( $item['qty'] ?? 1 );
			$qty   = $qty > 0 ? $qty : 1;

			if ( empty( $name ) ) {
				continue;
			}

			if ( ZL_Choices::is_ignored_line( $name ) ) {
				continue;
			}

			foreach ( $patterns as $category => $keywords ) {
				foreach ( $keywords as $kw ) {
					if ( strpos( $name, strtolower( (string) $kw ) ) !== false ) {
						$counts[ $category ] = self::pieces( $counts[ $category ] + $qty );
						break 2;
					}
				}
			}
		}

		return array_filter( $counts, function( $count ) {
			return $count > 0;
		} );
	}

	// ═══════════════════════════════════════════════════════════════════
	// The descriptions
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Let the Ai write what each customer bought in five to eight words: the CRM takes 100 characters.
	 *
	 * @param array $leads Array of leads with 'purchase_summary' keys.
	 * @return array Same leads with refined summaries.
	 */
	public function ai_refine_descriptions( $leads ) {
		if ( ! $this->poe || empty( $leads ) ) {
			return $leads;
		}

		$outside = $this->told_outside( 'write' );
		if ( $outside && ! ZDZ_Plain_Words::knows_people() ) {
			return $leads;
		}
		$chunks = array_chunk( $leads, 10 );
		$items  = array();
		$number = array();
		foreach ( $chunks as $chunk_idx => $chunk ) {
			// A summary names nobody: the row's own details are covered before it is asked, and what is left of a cover in
			// the answer is taken out rather than put back.
			$cover = new ZDZ_LLM_Cover( $this->product_words() );
			$lines = array();
			foreach ( $chunk as $i => $lead ) {
				$said = self::as_asked( array( self::bought( $lead['purchase_summary'] ?? '' ) ), (array) $lead, $cover, $outside )[0];
				if ( '' === ZDZ_Plain_Words::drop_marks( $said ) ) {
					continue; // nothing left to ask about: this one keeps its words
				}
				$number[ $chunk_idx ][ $i ] = count( $lines ) + 1; // no gaps: an answer may count for itself
				$lines[]                    = 'Item ' . $number[ $chunk_idx ][ $i ] . ': ' . $said;
			}
			if ( ! $lines ) {
				continue;
			}
			$items[] = array(
				'id'          => 'refine_' . $chunk_idx,
				'prompt'      => array(
					self::ours( 'You are a concise business assistant. Below are raw purchase descriptions from invoices for ' . self::described() . ".\n\n"
						. "Rewrite each one as a SHORT, clean summary (5-8 words max).\n"
						. "STRICT RULES:\n"
						. "- NO customer names\n"
						. "- NO addresses or locations\n"
						. "- NO cities or neighborhoods\n"
						. "- Leave out every code and every mark like [private] or [private 1]\n"
						. "- Focus ONLY on the product/service type and quantity\n"
						. "- Example: \"Standard service (x3)\"\n\n"
						. 'Return ONLY one line for each item: its number, a period, and the summary ("1. Standard service (x3)").' ),
					self::theirs( implode( "\n", $lines ) ),
				),
				'http'        => array( 'role' => 'write', 'cover' => $cover, 'drop' => true, 'plain' => $this->product_words(), 'sums' => true, 'checked' => $outside ),
			);
		}

		try {
			$results = $this->poe->query_each( $items );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: refining descriptions failed: ' . $e->getMessage() );
			$results = array();
		}

		// Where the Ai said nothing for a lead, its description stays.
		$refined = array();
		foreach ( $chunks as $chunk_idx => $chunk ) {
			$said = $results[ 'refine_' . $chunk_idx ] ?? null;
			if ( is_array( $said ) && '' !== (string) ( $said['error'] ?? '' ) ) {
				error_log( 'Zorderz Leads: Ai refine error: ' . $said['error'] );
			}
			$new = array();
			foreach ( explode( "\n", is_array( $said ) ? (string) ( $said['text'] ?? '' ) : '' ) as $line ) {
				if ( preg_match( '/^\s*(?:item\s*)?(\d+)[.):]\s*(\S.*)$/iu', $line, $m ) && ! isset( $new[ (int) $m[1] ] ) ) {
					$words = ZDZ_Plain_Words::drop_marks( $m[2] );
					if ( preg_match( '/[\p{L}\p{N}]/u', $words ) ) {
						$new[ (int) $m[1] ] = $words;
					}
				}
			}
			foreach ( $chunk as $i => $lead ) {
				$lead['purchase_summary'] = $new[ $number[ $chunk_idx ][ $i ] ?? 0 ] ?? $lead['purchase_summary'];
				$refined[]                = $lead;
			}
		}
		return $refined;
	}

	// ═══════════════════════════════════════════════════════════════════
	// Each lead against the product filter
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Pure. The verdicts of an answer, in the ways an Ai writes them when a customer is "Lead 2": "2. REJECT - ...", "Lead 2: REJECT
	 * ...", "- 2. Lead 2 - REJECT ...", "### Lead 2 (REJECT)", "Leads 2, 4: REJECT ...", "Leads 2-4: REJECT", "| 2 | REJECT | ... |",
	 * and "Lead 2:" with the verdict in the next line. Where it is not sure who is meant ("Leads 1-6: REJECT, except 3", "Lead 3:
	 * REJECT? No, it has a lamp: PASS") there is no verdict, and nobody is thrown out.
	 *
	 * @return array[] each: the numbers, 'PASS' or 'REJECT', the reason
	 */
	public static function verdicts( string $answer ): array {
		$out   = array();
		$heads = false;
		foreach ( explode( "\n", $answer ) as $line ) { // a line of PASS alone, or of REJECT alone, before the first number ("PASS (3)", "**Passed leads:**") is a heading, and what is under it is no "next line"
			if ( preg_match( '/^[^\p{L}\d]*(?:leads?\s*#?\s*)?\d+(?!\s*(?:leads?|customers?|of)\b)/iu', $line ) ) {
				break;
			}
			$one = preg_match( '/\bPASS/i', $line ) xor preg_match( '/\bREJECT/i', $line );
			if ( $one && ! preg_match( '/\b(?:I|will|must|only|if|to|any|each|every|should|can|need|needs|when)\b/i', $line ) ) { // not "Only leads with a lamp PASS."
				$heads = true;
				break;
			}
		}
		if ( ! $heads ) {
			$answer = (string) preg_replace( '/^([^\p{L}\d\n]*(?:leads?\s*#?)?\d+[^\p{L}\d\n]*)\n\s*(?=[^\p{L}\d\n]*(?:(?:verdict|result|decision)[^\p{L}\d\n]*)?(?:PASS|REJECT))/imu', '$1 ', $answer );
		}
		$many   = '((?:\s*(?:,\s*(?:and|&)?|&|and|to|through|[-–—])\s*(?:lead\s*)?#?\d+)*)';
		$line_1 = '/^[*#\s>|•\-–—\[(]*(?!\d+\s+(?:PASS|REJECT)(?!\s+[-–—]\s))(?:leads?\s*#?)?(\d+)' . $many . '[\]).:*|\s]*(?:lead\s*#?\1\b)?[\s.):*|\-–—(\[]*(?:(?:verdict|result|decision)[\s:*]*)?(PASS|REJECT)(?:ED|ES|S)?\b(?!\s+leads?\b)[\s*)\]]*[-–—:|]*\s*(.*?)[\s|]*$/iu';
		$except = '/\b(?:except(?:ing)?|exception of|excluding|other than|apart from|but not|all but|besides|not|although|though|unless|save)[\s:]+(?:(?:for|perhaps|maybe|the|leads?|numbers?|no\.|customers?|#)[\s#]*)*'
			. '(?:\d+(?![\d\p{L}])(?=\s*(?:$|[^\p{L}\d\s]|(?:and|or|has|had|is|was|did|does|may|might|could|would|should|bought|ordered|pass|passes)\b))|(?:first|second|third|fourth|fifth|sixth|last)\b(?=\s*(?:$|[.,;:)\]]|(?:one|two|lead|and)\b)))/iu';
		$undone = '/^\?|(?<!not |n\'t |n’t |nnot |that |ould |to |ever |items |none )\bPASS(?:ED|ES)?\b\W*$/u';
		foreach ( explode( "\n", $answer ) as $line ) {
			if ( ! preg_match( $line_1, trim( $line ), $m ) ) {
				continue;
			}
			$nums = array();
			preg_match_all( '/(\d+)(?:\s*(?:to|through|[-–—])\s*(?:lead\s*)?#?(\d+))?/iu', $m[1] . $m[2], $all, PREG_SET_ORDER );
			foreach ( $all as $one ) {
				$from = (int) $one[1];
				$to   = isset( $one[2] ) ? (int) $one[2] : $from;
				$nums = array_merge( $nums, $to >= $from && $to - $from < 1000 ? range( $from, $to ) : array( $from, $to ) );
			}
			$verdict = strtoupper( $m[3] );
			if ( ( count( $nums ) > 1 && preg_match( $except, $m[4] ) ) || ( 'REJECT' === $verdict && preg_match( $undone, $m[4] ) ) ) {
				continue;
			}
			$out[] = array( $nums, $verdict, trim( $m[4], " \t,;:" ) );
		}
		return $out;
	}

	/**
	 * Let the Ai read each chosen lead's purchases once more and say whether they really match the product filter. A lead it
	 * says nothing about stays, and all of them stay when it cannot be asked.
	 *
	 * @param array  $leads          Leads from DB (with purchase_summary, purchase_history).
	 * @param string $product_filter The original product filter string.
	 * @return array Array with 'passed' (IDs), 'rejected' (array of {id, name, reason}), 'ai_used'.
	 */
	public function ai_strict_validate( $leads, $product_filter ) {
		if ( ! $this->poe || empty( $leads ) || empty( $product_filter ) ) {
			return array(
				'passed'   => array_column( $leads, 'id' ),
				'rejected' => array(),
				'ai_used'  => false,
			);
		}

		$outside = $this->told_outside();
		$filter  = $outside ? ZDZ_Plain_Words::asked( $product_filter ) : trim( (string) $product_filter );
		$leads   = array_values( (array) $leads );
		$nobody  = array( 'passed' => array_column( $leads, 'id' ), 'rejected' => array(), 'ai_used' => false );
		if ( '' === $filter || ( $outside && ! ZDZ_Plain_Words::knows_people() ) ) {
			return $nobody; // only a name: there is nothing to check a purchase against, and nobody is thrown out
		}

		$lead_info = array();
		foreach ( $leads as $lead ) {
			$name    = trim( ( $lead['first_name'] ?? '' ) . ' ' . ( $lead['last_name'] ?? '' ) );
			$summary = $lead['purchase_summary'] ?? '';

			$history_items = array();
			$raw_history   = $lead['purchase_history'] ?? '';
			if ( ! empty( $raw_history ) ) {
				$decoded = json_decode( $raw_history, true );
				if ( is_array( $decoded ) ) {
					foreach ( $decoded as $item ) {
						$item_name = $item['name'] ?? '';
						if ( ! empty( $item_name ) && ! ZL_Choices::is_ignored_line( $item_name ) && ! ZDZ_Plain_Words::where_or_who( $item_name ) ) {
							$history_items[] = $item_name;
						}
					}
				}
			}

			$lead_info[] = array(
				'id'         => $lead['id'],
				'number'     => 0,
				'name'       => $name,
				'summary'    => self::bought( $summary ),
				'line_items' => array_slice( array_values( array_unique( $history_items ) ), 0, 15 ),
				'lead'       => (array) $lead,
			);
		}

		// Build prompt. A lead is its number; its name stays here, for the answer. What its own row holds of the customer is
		// covered, or held back, in every line.
		$cover = new ZDZ_LLM_Cover( $this->product_words( $filter ) );
		$lines = array();
		foreach ( $lead_info as $k => $info ) {
			$said  = self::as_asked( array_merge( array( $info['summary'] ), $info['line_items'] ), $info['lead'], $cover, $outside, $filter );
			$items = array_map( static function ( $it ) { return mb_strlen( $it ) > 300 ? mb_substr( $it, 0, 297 ) . '...' : $it; }, array_slice( $said, 1 ) );
			if ( '' === ZDZ_Plain_Words::drop_marks( implode( ' ', $said ) ) || ( $outside && ZDZ_Plain_Words::is_called( $filter, $info['lead'] ) ) ) {
				continue; // nothing left to ask about, or a customer called Lamp and a search for lamps: nobody is thrown out unasked
			}
			$lead_info[ $k ]['number'] = count( $lines ) + 1; // no gaps: an answer may count for itself
			$lines[]                   = sprintf( "Lead %d:\n   Summary: %s\n   Line items: %s", $lead_info[ $k ]['number'], $said[0], $items ? implode( '; ', $items ) : 'N/A' );
		}
		if ( ! $lines ) {
			return $nobody;
		}

		$biz       = self::described();
		$shorthand = '';
		$alias_map = function_exists( 'zl_product_aliases' ) ? zl_product_aliases() : array();
		if ( ! empty( $alias_map ) ) {
			$shorthand = "THE BUSINESS'S OWN SHORT WORDS (treat these as the same):\n";
			foreach ( $alias_map as $trigger => $aliases ) {
				$shorthand .= '- "' . $trigger . '" also matches: ' . implode( ', ', (array) $aliases ) . "\n";
			}
			$shorthand .= "\n";
		}
		$intro = "You are a STRICT product validation assistant for {$biz}.";
		$rules = "Below are sales leads with their purchase histories. For each lead, determine if they "
			. "ACTUALLY purchased products that specifically match the filter above.\n\n"
			. $shorthand
			. "VALIDATION RULES:\n"
			. "- A narrower filter category is NOT matched by an unrelated broader item\n"
			. "- A bare generic material/word alone is too vague — the purchase must specifically match the filter categories\n"
			. "- Match customers whose line items fall under the filter categories, including any short word listed above\n"
			. "- Generic work does NOT match unless the filter is equally generic\n"
			. "- Be STRICT on product category, but ACCEPT the short words listed above.\n\n"
			. 'LEADS:';
		$form  = "For EACH lead, respond with the lead number followed by PASS or REJECT and a brief reason.\n"
			. "Format, one line for each lead:\n"
			. "1. PASS - matches the filter category\n"
			. "2. REJECT - purchase is outside the filter category";
		$prompt = array( self::ours( $intro ), self::theirs( "PRODUCT FILTER: \"{$filter}\"" ), self::ours( $rules ), self::theirs( implode( "\n\n", $lines ) ), self::ours( $form ) );

		try {
			$response = $this->poe->query( $prompt, null, '', 0.0, array(
				'thinking_budget' => 32768,
				'web_search'      => false,
			), array( 'role' => 'classify', 'cover' => $cover, 'plain' => $this->product_words( $filter ), 'sums' => true, 'checked' => $outside, 'max_output' => 8000 ) );
			$result = trim( $response );

			$passed   = array();
			$rejected = array();
			$said     = array(); // the last verdict of a lead counts, and a lead is in one of the two lists only
			foreach ( self::verdicts( $result ) as list( $nums, $verdict, $reason ) ) {
				foreach ( $nums as $n ) {
					$said[ $n ] = array( $verdict, $reason );
				}
			}
			foreach ( $lead_info as $info ) {
				$one = $info['number'] > 0 ? ( $said[ $info['number'] ] ?? null ) : null;
				if ( $one && 'PASS' === $one[0] ) {
					$passed[] = $info['id'];
				} elseif ( $one ) {
					$called     = '' !== $info['name'] ? $info['name'] : __( 'the customer', 'zorderz' );
					$rejected[] = array(
						'id'     => $info['id'],
						'name'   => $info['name'],
						// "Lead 3" is this customer; so is, in this line, a code the model garbled
						'reason' => ZDZ_Plain_Words::drop_marks( (string) preg_replace( array( '/\blead\s*#?' . $info['number'] . '\b/iu', $outside ? '/(?!)/' : '/\[private\]/' ), addcslashes( $called, '\\$' ), $one[1] ) ),
					);
				}
			}

			$all_ids   = array_column( $lead_info, 'id' );
			$mentioned = array_merge( $passed, array_column( $rejected, 'id' ) );
			foreach ( $all_ids as $id ) {
				if ( ! in_array( $id, $mentioned, true ) ) {
					$passed[] = $id;
				}
			}

			error_log( 'Zorderz Leads: Ai strict validation: ' . count( $passed ) . ' passed, ' . count( $rejected ) . ' rejected' );

			return array(
				'passed'      => $passed,
				'rejected'    => $rejected,
				'ai_used'     => true,
				'ai_response' => $result,
			);
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: Ai validation error: ' . $e->getMessage() );
			return array(
				'passed'   => array_column( $lead_info, 'id' ),
				'rejected' => array(),
				'ai_used'  => false,
				'error'    => $e->getMessage(),
			);
		}
	}

	// ═══════════════════════════════════════════════════════════════════
	// The lead in the CRM
	// ═══════════════════════════════════════════════════════════════════

	/** @var array|null The CRM's pipelines, read once in a request. */
	private $cached_stagesets = null;

	/**
	 * Which pipeline of the CRM a lead belongs in, by what the customer bought, or '' to leave it to the CRM. The rules are
	 * the business's (ZL_Sells, then `zl_crm_pipeline_rules`): { pipeline: its name, keywords: words of the purchases, all: true when every
	 * one of them must be there }. The rule with the most words found wins; with none, `zl_crm_pipeline_default`.
	 *
	 * @param string $purchase_history_json JSON-encoded purchase history items.
	 * @param string $purchase_summary      Textual purchase summary.
	 */
	private function detect_pipeline( $purchase_history_json, $purchase_summary ) {
		$rules            = (array) apply_filters( 'zl_crm_pipeline_rules', ZL_Sells::pipeline_rules() );
		$default_pipeline = (string) apply_filters( 'zl_crm_pipeline_default', ZL_Sells::get()['other'] );

		if ( empty( $rules ) ) {
			return $default_pipeline;
		}

		$items = json_decode( $purchase_history_json, true );
		if ( ! is_array( $items ) ) {
			$items = array();
		}

		$text = strtolower( (string) $purchase_summary );
		foreach ( $items as $item ) {
			$text .= ' ' . strtolower( ( $item['name'] ?? '' ) . ' ' . ( $item['description'] ?? '' ) );
		}

		$scores = array();
		foreach ( $rules as $rule ) {
			$pipeline = (string) ( $rule['pipeline'] ?? '' );
			$keywords = array_filter( array_map( 'strtolower', (array) ( $rule['keywords'] ?? array() ) ) );
			if ( $pipeline === '' || empty( $keywords ) ) {
				continue;
			}
			$require_all = ! empty( $rule['all'] );
			$hits        = 0;
			$missed      = false;
			foreach ( $keywords as $kw ) {
				if ( strpos( $text, $kw ) !== false ) {
					$hits++;
				} else {
					$missed = true;
				}
			}
			$matched = $require_all ? ! $missed : ( $hits > 0 );
			if ( $matched ) {
				$scores[ $pipeline ] = ( $scores[ $pipeline ] ?? 0 ) + $hits;
			}
		}

		if ( empty( $scores ) ) {
			return $default_pipeline;
		}
		arsort( $scores );
		return (string) key( $scores );
	}

	/**
	 * That pipeline's id in the CRM: by its name, by a part of its name, or by at least two words of a pipeline's name in the
	 * purchases; else the default one's, or null. Pipelines whose name holds a word of the settings' "Not for leads" (by itself
	 * "satisfaction" and "survey") are not for sales and are never picked by their words.
	 *
	 * @param string $purchase_history_json JSON-encoded purchase history.
	 * @param string $purchase_summary      Textual purchase summary.
	 * @return int|null
	 */
	private function resolve_stageset_id( $purchase_history_json, $purchase_summary ) {
		$target = $this->detect_pipeline( $purchase_history_json, $purchase_summary );

		if ( null === $this->cached_stagesets ) {
			try {
				$raw = $this->ns->find_stagesets();
				$this->cached_stagesets = is_array( $raw ) ? $raw : array();
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Leads: the CRM\'s pipelines could not be read: ' . $e->getMessage() );
				$this->cached_stagesets = array();
			}
		}

		if ( empty( $this->cached_stagesets ) ) {
			return null;
		}

		$fallback_id = null;
		$default_name = (string) apply_filters( 'zl_crm_pipeline_default', ZL_Sells::get()['other'] );

		foreach ( $this->cached_stagesets as $ss ) {
			$ss_name = $ss['name'] ?? '';
			$ss_id   = (int) ( $ss['id'] ?? 0 );

			if ( $target !== '' && strcasecmp( $ss_name, $target ) === 0 ) {
				return $ss_id;
			}
			if ( $default_name !== '' && strcasecmp( $ss_name, $default_name ) === 0 ) {
				$fallback_id = $ss_id;
			}
		}

		if ( $target !== '' ) {
			foreach ( $this->cached_stagesets as $ss ) {
				$ss_name = strtolower( $ss['name'] ?? '' );
				$ss_id   = (int) ( $ss['id'] ?? 0 );
				$tgt_low = strtolower( $target );

				if ( $tgt_low !== '' && ( stripos( $ss_name, $tgt_low ) !== false || stripos( $tgt_low, $ss_name ) !== false ) ) {
					return $ss_id;
				}
			}
		}

		$skip       = array_filter( array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'zl_crm_skip_pipelines', ZL_Sells::get()['not_for_leads'] ) ) ), 'strlen' );
		$best_id    = null;
		$best_score = 0;
		$inv_lower  = strtolower( $purchase_history_json . ' ' . $purchase_summary );
		foreach ( $this->cached_stagesets as $ss ) {
			$ss_name = strtolower( $ss['name'] ?? '' );
			$ss_id   = (int) ( $ss['id'] ?? 0 );
			foreach ( $skip as $word ) {
				if ( strpos( $ss_name, $word ) !== false ) {
					continue 2;
				}
			}
			$words = preg_split( '/[\s\-\/]+/', $ss_name );
			$score = 0;
			foreach ( $words as $word ) {
				if ( strlen( $word ) <= 3 || in_array( $word, array( 'the', 'and', 'for', 'new', 'all', 'customer' ), true ) ) {
					continue;
				}
				if ( strpos( $inv_lower, $word ) !== false ) {
					$score++;
				}
			}
			if ( $score > $best_score ) {
				$best_score = $score;
				$best_id    = $ss_id;
			}
		}
		if ( $best_score >= 2 ) {
			return $best_id;
		}

		return $fallback_id;
	}

	/**
	 * What the lead is called in the CRM, at most 100 characters: "Call Alex Morgan about garden tables (bought: 3 lamps)" when
	 * the search looked for a product, else "Call Alex Morgan (bought: 3 lamps, 1 chair)". What they bought is counted in the
	 * business's own product categories, and left out without them. The `zl_crm_lead_name` filter may say it another way.
	 *
	 * @param string $full_name             Customer's full name.
	 * @param string $purchase_history_json JSON-encoded purchase history items.
	 * @param string $product_filter        The search's product filter.
	 */
	private function build_smart_description( $full_name, $purchase_history_json, $product_filter ) {
		$bought = array();
		foreach ( $this->infer_product_counts( json_decode( (string) $purchase_history_json, true ) ) as $category => $n ) {
			$bought[] = self::pieces_text( $n ) . ' ' . $category;
		}
		$product = trim( (string) $product_filter );
		$name    = 'Call ' . $full_name . ( '' !== $product ? ' about ' . $product : '' );
		$more    = $bought ? ' (bought: ' . implode( ', ', $bought ) . ')' : '';
		$name    = mb_strlen( $name . $more ) <= 100 ? $name . $more : $name;
		$name    = (string) apply_filters( 'zl_crm_lead_name', $name, $full_name, $product, $bought );
		return mb_strlen( $name ) > 100 ? mb_substr( $name, 0, 97 ) . '...' : $name;
	}

	/**
	 * Make the lead in the CRM: its contact when there is none yet, the lead, and a note with everything a salesperson needs.
	 *
	 * What the call did is left in $this->last_create, so a caller knows whether a failure may be tried again: until newLead is
	 * sent nothing was made; from then on the CRM may have made the lead before it failed.
	 *
	 * @param array  $lead_data       Lead data from the zl_leads row.
	 * @param string $salesperson_name Display name of the assigned salesperson.
	 * @param string $product_filter   Filter string to use in description.
	 * @param string $provenance       Put at the top of the lead's brief: where it came from and its history
	 *                                 (ZL_Lead_Groups::provenance()). '' = the brief alone.
	 * @param array  $opts             'strict' => true: stop before newLead when the CRM did not answer at the contact step, or
	 *                                 when too little of an open request budget is left to send it safely.
	 * @return string Nutshell lead ID, or empty string on failure.
	 */
	public function create_nutshell_lead( $lead_data, $salesperson_name, $product_filter = '', $provenance = '', $opts = array() ) {
		$this->last_create = array( 'reached' => false, 'new_lead_attempted' => false, 'brief_posted' => false, 'brief_text' => '', 'budget' => false, 'error' => '' );
		$strict            = ! empty( $opts['strict'] );
		$ref               = 'lead #' . (int) ( $lead_data['id'] ?? 0 );   // the log names the lead by its number, never the customer
		$full_name         = trim( ( $lead_data['first_name'] ?? '' ) . ' ' . ( $lead_data['last_name'] ?? '' ) );

		$purchase_history_json = $lead_data['purchase_history'] ?? '[]';
		$purchase_summary      = $lead_data['purchase_summary'] ?? '';

		$desc = $this->build_smart_description( $full_name, $purchase_history_json, $product_filter );

		$stageset_id = $this->resolve_stageset_id( $purchase_history_json, $purchase_summary );
		error_log( 'Zorderz Leads: CRM lead for ' . $ref . ', stagesetId=' . ( $stageset_id ?: 'null' ) );

		$contact_id = null;
		if ( ! empty( $lead_data['nutshell_contact_id'] ) ) {
			$contact_id = (int) $lead_data['nutshell_contact_id'];

			// What the CRM lacks of their phone and email is added.
			$this->last_create['reached'] = $this->update_nutshell_contact_info( $contact_id, $lead_data );
		} else {
			$contact_id                   = $this->create_nutshell_contact( $lead_data );
			$this->last_create['reached'] = (bool) $contact_id;
			if ( $contact_id ) {
				global $wpdb;
				$wpdb->update(
					$wpdb->prefix . 'zl_leads',
					array( 'nutshell_contact_id' => (string) $contact_id ),
					array( 'id' => $lead_data['id'] ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}

		$lead_params = array(
			'description' => $desc,
		);

		if ( ! empty( $stageset_id ) ) {
			$lead_params['stagesetId'] = $stageset_id;
		}

		if ( $contact_id ) {
			$lead_params['contacts'] = array(
				array( 'id' => $contact_id ),
			);
		}

		if ( $strict && ! $this->last_create['reached'] ) {
			error_log( 'Zorderz Leads: the CRM did not answer for ' . $ref . '; its lead was not sent.' );
			return '';
		}
		if ( $strict && class_exists( 'Zdz_Request_Guard' ) && ! Zdz_Request_Guard::can_afford() ) {
			$this->last_create['budget'] = true;
			error_log( 'Zorderz Leads: too little time left to send ' . $ref . ' to the CRM; it waits for the next run.' );
			return '';
		}
		// From here a failure is uncertain: the CRM may have made the lead before it failed.
		$this->last_create['new_lead_attempted'] = true;
		try {
			$result = $this->ns->new_lead( $lead_params );
		} catch ( \Throwable $e ) {
			$this->last_create['error'] = $e->getMessage();
			error_log( 'Zorderz Leads: Failed to create the CRM lead for ' . $ref . ': ' . $e->getMessage() );
			return '';
		}
		if ( ! isset( $result['id'] ) ) {
			return '';
		}
		// The lead exists now, so its id is returned whatever happens to its notes: a caller that tries again would make it twice.
		$lead_id = (int) $result['id'];

		$comprehensive_note = '';
		try {
			$comprehensive_note = $this->build_comprehensive_lead_note( $lead_data, $salesperson_name );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: could not write the note for ' . $ref . ': ' . $e->getMessage() );
		}
		$provenance = trim( (string) $provenance );
		if ( '' !== $provenance ) {
			$comprehensive_note = '' !== $comprehensive_note ? $provenance . "\n\n" . $comprehensive_note : $provenance;
		}
		$this->last_create['brief_text'] = $comprehensive_note;
		if ( '' !== $comprehensive_note ) {
			try {
				$this->ns->new_note(
					array( 'entityType' => 'Leads', 'id' => $lead_id ),
					$comprehensive_note
				);
				$this->last_create['brief_posted'] = true;
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Leads: could not add the note to CRM lead #' . $lead_id . ': ' . $e->getMessage() );
			}
		}

		// A person the CRM knew already gets what they bought on their own page too.
		if ( $contact_id && ! empty( $lead_data['nutshell_contact_id'] ) ) {
			try {
				$person_note = $this->build_purchase_history_note( $lead_data );
				if ( ! empty( $person_note ) ) {
					$this->ns->new_note(
						array( 'entityType' => 'Contacts', 'id' => $contact_id ),
						$person_note
					);
				}
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Leads: could not add a note to CRM contact #' . $contact_id . ': ' . $e->getMessage() );
			}
		}

		return (string) $lead_id;
	}

	/**
	 * What the last create_nutshell_lead() did: 'reached' (the CRM answered at the contact step), 'new_lead_attempted' (newLead
	 * was sent, so a failure is uncertain), 'brief_posted' and 'brief_text' (a brief that did not post goes to the write-back),
	 * 'budget' (stopped for lack of time), 'error' (what the CRM said). null: no call yet.
	 *
	 * @var array|null
	 */
	public $last_create = null;

	/**
	 * Make a customer the CRM does not know a contact there: name, phone, email, place, and what they bought as a note.
	 *
	 * @param array $lead_data Lead data from zl_leads row.
	 * @return int|null The new Nutshell contact ID, or null on failure.
	 */
	private function create_nutshell_contact( $lead_data ) {
		$fname = trim( $lead_data['first_name'] ?? '' );
		$lname = trim( $lead_data['last_name'] ?? '' );

		$contact = array(
			'name' => array(
				'givenName'  => $fname,
				'familyName' => $lname,
			),
		);

		if ( ! empty( $lead_data['phone'] ) ) {
			$clean_phone = ZL_Place::phone( $lead_data['phone'] );
			if ( ! empty( $clean_phone ) ) {
				$contact['phone'] = array(
					array( 'number' => $clean_phone ),
				);
			}
		}

		// Email
		if ( ! empty( $lead_data['email'] ) ) {
			$contact['email'] = array(
				array( 'address' => trim( $lead_data['email'] ) ),
			);
		}

		$address = ZL_Place::parts( (string) ( $lead_data['city'] ?? '' ) );
		if ( ! empty( $address ) ) {
			$contact['address'] = array( $address );
		}

		$contact['description'] = self::contact_words();

		try {
			$result = $this->ns->new_contact( $contact );

			if ( isset( $result['id'] ) ) {
				$contact_id = (int) $result['id'];
				$history_note = $this->build_purchase_history_note( $lead_data );
				if ( ! empty( $history_note ) ) {
					try {
						$this->ns->new_note(
							array( 'entityType' => 'Contacts', 'id' => $contact_id ),
							$history_note
						);
					} catch ( \Throwable $e ) {
						error_log( 'Zorderz Leads: Failed to add purchase history note to contact #' . $contact_id . ': ' . $e->getMessage() );
					}
				}

				return $contact_id;
			}
		} catch ( \Throwable $e ) {
			$this->last_create['error'] = $e->getMessage();
			error_log( 'Zorderz Leads: Failed to create Nutshell contact for lead #' . (int) ( $lead_data['id'] ?? 0 ) . ': ' . $e->getMessage() );
		}

		return null;
	}

	/**
	 * Give a contact the phone and the email the CRM lacks. What is there is never changed.
	 *
	 * @param int   $contact_id Nutshell contact ID.
	 * @param array $lead_data  Lead data from the zl_leads row.
	 * @return bool Did the CRM answer with the contact, whatever happened to the update?
	 */
	private function update_nutshell_contact_info( $contact_id, $lead_data ) {
		$reached = false;
		try {
			$existing = $this->ns->get_contact( $contact_id );
			if ( empty( $existing ) || ! isset( $existing['rev'] ) ) {
				error_log( "Zorderz Leads: Cannot update contact #{$contact_id}: the CRM gave no revision number." );
				return false;
			}
			$reached = true;

			$rev     = $existing['rev'];
			$updates = array();

			$has_phone = false;
			if ( ! empty( $existing['phone'] ) && is_array( $existing['phone'] ) ) {
				foreach ( $existing['phone'] as $ph ) {
					$number = '';
					if ( is_array( $ph ) ) {
						$number = $ph['number'] ?? ( $ph['value'] ?? '' );
					} elseif ( is_string( $ph ) ) {
						$number = $ph;
					}
					if ( ! empty( trim( $number ) ) ) {
						$has_phone = true;
						break;
					}
				}
			}

			if ( ! $has_phone && ! empty( $lead_data['phone'] ) ) {
				$clean_phone = ZL_Place::phone( $lead_data['phone'] );
				if ( ! empty( $clean_phone ) ) {
					$updates['phone'] = array(
						array( 'number' => $clean_phone ),
					);
				}
			}

			$has_email = false;
			if ( ! empty( $existing['email'] ) && is_array( $existing['email'] ) ) {
				foreach ( $existing['email'] as $em ) {
					$addr = '';
					if ( is_array( $em ) ) {
						$addr = $em['address'] ?? ( $em['value'] ?? '' );
					} elseif ( is_string( $em ) ) {
						$addr = $em;
					}
					if ( ! empty( trim( $addr ) ) ) {
						$has_email = true;
						break;
					}
				}
			}

			if ( ! $has_email && ! empty( $lead_data['email'] ) ) {
				$updates['email'] = array(
					array( 'address' => trim( $lead_data['email'] ) ),
				);
			}

			if ( ! empty( $updates ) ) {
				$this->ns->edit_contact( $contact_id, $rev, $updates );
				error_log( "Zorderz Leads: Updated contact #{$contact_id} with " . implode( ', ', array_keys( $updates ) ) );
			}
		} catch ( \Throwable $e ) {
			$this->last_create['error'] = $e->getMessage();
			error_log( "Zorderz Leads: Failed to update contact #{$contact_id}: " . $e->getMessage() );
		}
		return $reached;
	}

	/** An amount in the business's currency. */
	private static function money( $amount ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( (float) $amount, 2 ) : number_format( (float) $amount, 2 );
	}

	/** What the business is called where the CRM or the Ai reads it: its name in the Business Profile (`zl_business_name`). */
	public static function business(): string {
		$name = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : (string) get_bloginfo( 'name' );
		$name = trim( (string) apply_filters( 'zl_business_name', $name ) );
		return '' !== $name ? $name : __( 'the business', 'zorderz' );
	}

	/** What the business is in a question to the Ai: "the business", or what `zl_business_descriptor` says ("a garden centre"). */
	private static function described(): string {
		return (string) apply_filters( 'zl_business_descriptor', __( 'the business', 'zorderz' ) );
	}

	/** What is written on a contact that Leads makes in the CRM. */
	public static function contact_words(): string {
		/* translators: %s: name of the business */
		return sprintf( __( 'Customer of %s, added by Leads.', 'zorderz' ), self::business() );
	}

	/** The purchases in a lead's row. */
	private static function purchases( array $lead ): array {
		$raw   = $lead['purchase_history'] ?? '';
		$items = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		return is_array( $items ) ? $items : array();
	}

	/** Purchases as lines of a note, newest first ("- 2026-05-01: Garden table (x2), $120.00"); lines that name none are left out. */
	private static function purchase_lines( array $items ): array {
		$items = array_filter( $items, static function ( $i ) { return ! ZL_Choices::is_ignored_line( $i['name'] ?? '' ); } );
		usort( $items, static function ( $a, $b ) { return strcmp( $b['date'] ?? '', $a['date'] ?? '' ); } );
		$lines = array();
		foreach ( $items as $i ) {
			$name    = trim( explode( "\n", trim( (string) $i['name'] ) )[0] );
			$date    = (string) ( $i['date'] ?? '' );
						$amount  = (float) ( $i['amount'] ?? 0 );
			$lines[] = '- ' . ( '' !== $date ? $date . ': ' : '' ) . ( mb_strlen( $name ) > 60 ? mb_substr( $name, 0, 57 ) . '...' : $name )
				. self::times( self::pieces( $i['qty'] ?? 1 ) ) . ( $amount > 0 ? ', ' . self::money( $amount ) : '' );
		}
		return $lines;
	}

	/** The note on a customer's own page in the CRM: what they bought, the total, and when last. '' without a purchase. */
	private function build_purchase_history_note( $lead_data ) {
		$items = self::purchases( $lead_data );
		$lines = self::purchase_lines( $items );
		if ( ! $lines ) {
			return '';
		}
		array_unshift( $lines, __( 'What they bought', 'zorderz' ) );
		$total = array_sum( array_map( static function ( $i ) { return (float) ( $i['amount'] ?? 0 ); }, $items ) );
		$dates = array_filter( array_map( static function ( $i ) { return (string) ( $i['date'] ?? '' ); }, $items ) );
		if ( $total > 0 ) {
			$lines[] = __( 'Total:', 'zorderz' ) . ' ' . self::money( $total );
		}
		if ( $dates ) {
			$lines[] = __( 'Last purchase:', 'zorderz' ) . ' ' . max( $dates );
		}
		return implode( "\n", $lines );
	}

	/**
	 * The note on the lead: who the customer is, what the CRM's own fields say of them, what they bought, the score, and who
	 * ran the search. Everything a salesperson needs for the call.
	 *
	 * @param array  $lead_data        the lead's row
	 * @param string $salesperson_name whose lead it is
	 */
	public function build_comprehensive_lead_note( $lead_data, $salesperson_name ) {
		$or   = static function ( $v ) { return '' !== trim( (string) $v ) ? trim( (string) $v ) : __( 'not known', 'zorderz' ); };
		$name = trim( ( $lead_data['first_name'] ?? '' ) . ' ' . ( $lead_data['last_name'] ?? '' ) );
		$rows = array(
			/* translators: %s: name of a customer */
			sprintf( __( 'Sales lead: %s', 'zorderz' ), $name ),
			'',
			__( 'Email:', 'zorderz' ) . ' ' . $or( $lead_data['email'] ?? '' ),
			__( 'Phone:', 'zorderz' ) . ' ' . $or( $lead_data['phone'] ?? '' ),
			__( 'Place:', 'zorderz' ) . ' ' . $or( $lead_data['city'] ?? '' ),
			__( 'Company:', 'zorderz' ) . ' ' . $or( $lead_data['organization'] ?? '' ),
			__( 'Salesperson:', 'zorderz' ) . ' ' . $salesperson_name,
		);

		// The CRM's own fields: first those the business names (zl_crm_interest_fields), under its labels, then the others.
		$raw    = $lead_data['nutshell_custom_fields'] ?? '';
		$fields = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		$fields = is_array( $fields ) ? array_filter( $fields, static function ( $v ) { return '' !== (string) $v; } ) : array();
		$known  = array_intersect_key( (array) apply_filters( 'zl_crm_interest_fields', array() ), $fields );
		$about  = array();
		foreach ( $known as $field => $label ) {
			$about[] = $label . ': ' . $fields[ $field ];
		}
		foreach ( array_diff_key( $fields, $known ) as $field => $value ) {
			if ( 0 !== strpos( (string) $field, '_' ) && ZL_Choices::territory_field() !== (string) $field ) {
				$about[] = $field . ': ' . $value;
			}
		}
		if ( $about ) {
			$rows = array_merge( $rows, array( '', __( 'About them, from the CRM', 'zorderz' ) ), $about );
		}

		$items  = self::purchases( $lead_data );
		$lines  = self::purchase_lines( $items );
		$total  = array_sum( array_map( static function ( $i ) { return (float) ( $i['amount'] ?? 0 ); }, $items ) );
		$total  = $total > 0 ? $total : (float) ( $lead_data['total_value'] ?? 0 );
		$rows   = array_merge( $rows, array( '', __( 'What they bought', 'zorderz' ) ), $lines ? $lines : array( __( 'Nothing is listed.', 'zorderz' ) ) );
		$rows[] = __( 'Total:', 'zorderz' ) . ' ' . self::money( $total );
		$rows[] = __( 'Score:', 'zorderz' ) . ' ' . ( $lead_data['score'] ?? '0' ) . '/100';

		$counts = $this->infer_product_counts( $items );
		if ( $counts ) {
			$rows = array_merge( $rows, array( '', __( 'About how many of each', 'zorderz' ) ) );
			foreach ( $counts as $category => $n ) {
				$rows[] = $category . ': ' . self::pieces_text( $n );
			}
		}
		$rows[] = '';
		/* translators: %s: initials of the person who ran the search */
		$rows[] = sprintf( __( 'From Zorderz Leads (%s)', 'zorderz' ), self::get_user_initials() );
		return implode( "\n", $rows ) . "\n";
	}

	// ═══════════════════════════════════════════════════════════════════
	// The summary
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Two or three sentences about a whole search, by the Ai.
	 * 
	 * @param int $batch_id The batch to summarize.
	 * @return string Summary text.
	 */
	public function ai_batch_summary( $batch_id ) {
		if ( ! $this->poe ) {
			return __( 'No Ai summary: the site\'s Ai is not set up (Zorderz → Ai usage).', 'zorderz' );
		}

		global $wpdb;
		$leads = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d ORDER BY score DESC",
			$batch_id
		), ARRAY_A );

		if ( empty( $leads ) ) {
			return __( 'No leads in this search.', 'zorderz' );
		}

		$outside = $this->told_outside( 'write' );
		if ( $outside && ! ZDZ_Plain_Words::knows_people() ) {
			return __( 'No Ai summary: the site does not know its customers by name yet, so the Ai was not asked.', 'zorderz' );
		}
		// The town, the score, and the purchases: no customer's name, and not who ran the search.
		$cover = new ZDZ_LLM_Cover( $this->product_words() );
		$lines = array();
		foreach ( $leads as $l ) {
			$town    = $outside ? ZDZ_Plain_Words::town( $l['city'] ?? '' ) : trim( (string) ( $l['city'] ?? '' ) );
			$lines[] = sprintf(
				'- %s | Score: %s | %s',
				'' !== $town ? $town : 'Unknown city',
				$l['score'],
				self::as_asked( array( self::bought( $l['purchase_summary'] ?? '' ) ), (array) $l, $cover, $outside )[0]
			);
		}

		$prompt = array(
			self::ours( 'You are a sales operations assistant. Summarize this batch of sales leads for ' . self::described() . ".\n\n"
				. 'Leads:' ),
			self::theirs( implode( "\n", $lines ) ),
			self::ours( "Write a 2-3 sentence executive summary covering: total lead count, geographic spread, top product opportunities, and average lead quality. Be concise." ),
		);

		try {
			return ZDZ_Plain_Words::drop_marks( $this->poe->query( $prompt, null, '', 0.0, array(
				'thinking_budget' => 32768,
				'web_search'      => false,
			), array( 'role' => 'write', 'cover' => $cover, 'plain' => $this->product_words(), 'sums' => true, 'checked' => $outside ) ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: Ai summary error: ' . $e->getMessage() );
			return 'Ai summary generation failed. ' . count( $leads ) . ' leads generated successfully.';
		}
	}

	// ═══════════════════════════════════════════════════════════════════
	// Keeping it
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Insert a lead into zl_leads.
	 *
	 * @param int   $batch_id   Batch ID.
	 * @param array $lead_data  Enriched candidate data.
	 * @param float $score      Computed score.
	 * @return int Inserted row ID.
	 */
	public function save_lead_to_db( $batch_id, $lead_data, $score ) {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'zl_leads',
			array(
				'batch_id'               => $batch_id,
				'freshbooks_client_id'   => $lead_data['freshbooks_client_id'],
				'nutshell_contact_id'    => $lead_data['nutshell_contact_id'],
				'first_name'             => $lead_data['first_name'],
				'last_name'              => $lead_data['last_name'],
				'email'                  => $lead_data['email'],
				'phone'                  => $lead_data['phone'],
				'city'                   => $lead_data['city'],
				'organization'           => $lead_data['organization'],
				'territory'              => $lead_data['territory'],
				'purchase_summary'       => $lead_data['purchase_summary'],
				'purchase_history'       => is_string( $lead_data['purchase_history'] )
					? $lead_data['purchase_history']
					: wp_json_encode( $lead_data['purchase_history'] ),
				'nutshell_interests'     => $lead_data['nutshell_interests'],
				'nutshell_custom_fields' => isset( $lead_data['nutshell_custom_fields'] ) ? $lead_data['nutshell_custom_fields'] : '',
				'score'                  => $score,
				'status'                 => 'pending',
				'created_at'             => current_time( 'mysql', true ),   // UTC, as every reader takes it; left out, it is the database server's
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s' )
		);

		return $wpdb->insert_id;
	}

	/**
	 * Remember that this customer was made a lead now: the cool-down starts.
	 * 
	 * @param string $freshbooks_client_id FreshBooks customer ID.
	 * @param string $email Customer email.
	 * @param int    $batch_id Batch ID.
	 */
	public function update_lead_history( $freshbooks_client_id, $email, $batch_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'zl_lead_history';

		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE freshbooks_client_id = %s",
			$freshbooks_client_id
		) );

		$now = current_time( 'mysql', true );

		if ( $existing ) {
			$wpdb->update(
				$table,
				array(
					'last_generated_at' => $now,
					'last_batch_id'     => $batch_id,
					'times_generated'   => $existing->times_generated + 1,
					'email'             => $email,
				),
				array( 'id' => $existing->id ),
				array( '%s', '%d', '%d', '%s' ),
				array( '%d' )
			);
		} else {
			$wpdb->insert(
				$table,
				array(
					'freshbooks_client_id' => $freshbooks_client_id,
					'email'                => $email,
					'last_generated_at'    => $now,
					'last_batch_id'        => $batch_id,
					'times_generated'      => 1,
				),
				array( '%s', '%s', '%s', '%d', '%d' )
			);
		}
	}

	// ═══════════════════════════════════════════════════════════════════
	// What happened to a lead in the CRM
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Where a lead stands in the CRM, and what was written on it there.
	 * 
	 * @param array $lead_row  The lead data from the database.
	 * @param bool  $ask_notes No: only where it stands (its notes were asked for in vain a few times just now).
	 * @return array|false { status, notes }, or false for a lead that is not in the CRM. `notes` is null when they could not
	 *                     be read: then the lead keeps the ones it has.
	 * @throws Exception When the CRM did not answer about the lead itself. That is never taken for "deleted".
	 */
	public function sync_lead_from_nutshell( $lead_row, bool $ask_notes = true ) {
		if ( empty( $lead_row['nutshell_lead_id'] ) ) {
			return false;
		}

		$lead_id = (int) $lead_row['nutshell_lead_id'];
		$ns_lead = $this->ns->get_lead( $lead_id );

		// Its own "null": it was deleted there, and its customer may be a lead again. An empty lead is half an answer.
		if ( null !== $ns_lead && ( ! is_array( $ns_lead ) || ! $ns_lead ) ) {
			throw new Exception( "Nutshell gave no answer to 'getLead' (an empty lead)" );
		}
		if ( null === $ns_lead ) {
			return array(
				'status' => 'Deleted',
				'notes'  => '',
			);
		}

		$timeline = null;
		try {
			$timeline = $ask_notes ? $this->ns->find_timeline_for_lead( $lead_id ) : null;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: Timeline fetch failed for lead #' . $lead_id . ' (non-fatal): ' . $e->getMessage() );
		}

		$status = $this->get_nutshell_lead_status( $ns_lead );
		$notes  = null === $timeline ? null : $this->extract_salesperson_notes( $timeline );

		return array(
			'status' => $status,
			'notes'  => $notes,
		);
	}

	/**
	 * The notes and activities of a lead's timeline, as text, each with its date.
	 * 
	 * @param array $timeline Timeline entries from Nutshell.
	 * @return string Extracted notes.
	 */
	public function extract_salesperson_notes( $timeline ) {
		if ( empty( $timeline ) || ! is_array( $timeline ) ) {
			return '';
		}

		$notes = array();
		foreach ( $timeline as $entry ) {
			$type = isset( $entry['entityType'] ) ? $entry['entityType'] : '';
			if ( $type === 'Activities' || $type === 'Notes' ) {
				$note_text = '';
				if ( isset( $entry['note'] ) ) {
					$note_text = $entry['note'];
				} elseif ( isset( $entry['body'] ) ) {
					$note_text = $entry['body'];
				}

				if ( ! empty( $note_text ) ) {
					$date = isset( $entry['createdTime'] ) ? wp_date( 'Y-m-d', strtotime( $entry['createdTime'] ) ) : '';
					$notes[] = "[{$date}] {$note_text}";
				}
			}
		}

		return implode( "\n\n", $notes );
	}

	/**
	 * Open, Won, Lost, Cancelled or Deleted, or the CRM's own word.
	 * 
	 * @param array $ns_lead Nutshell lead object.
	 * @return string Lead status.
	 */
	public function get_nutshell_lead_status( $ns_lead ) {
		$status_name = 'Open';
		if ( isset( $ns_lead['status'] ) ) {
			if ( is_array( $ns_lead['status'] ) && isset( $ns_lead['status']['id'] ) ) {
				$sid = (int) $ns_lead['status']['id'];
				$status_map = array( 0 => 'Open', 1 => 'Won', 2 => 'Lost', 3 => 'Cancelled' );
				$status_name = isset( $status_map[ $sid ] ) ? $status_map[ $sid ] : 'Open';
			} elseif ( is_array( $ns_lead['status'] ) && isset( $ns_lead['status']['name'] ) ) {
				$status_name = $ns_lead['status']['name'];
			}
		}
		if ( ! empty( $ns_lead['deletedTime'] ) ) {
			$status_name = 'Deleted';
		}
		return $status_name;
	}

	// ═══════════════════════════════════════════════════════════════════
	// For the callers
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Get the current settings array.
	 * 
	 * @return array
	 */
	public function get_settings() {
		return $this->settings;
	}

	/**
	 * Is an Ai set up?
	 * 
	 * @return bool
	 */
	public function has_ai() {
		return $this->poe !== null;
	}
}