<?php
/**
 * ZL_Permissions: what each person may do in Leads.
 *
 * The settings (the option zl_permissions, edited on the settings page) give each role a list of features ("all" for
 * everything), and one person a feature more ("can_generate_full") or less ("!view_pricing"). A person's own row wins over
 * their role; an administrator of the site and an owner have everything that is not taken from them by name.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Permissions {

	/**
	 * wp_options key for the permissions configuration.
	 */
	const OPTION_KEY = 'zl_permissions';

	/**
	 * Every feature, in groups, with what the settings page says about it.
	 *
	 * @return array
	 */
	public static function get_feature_definitions() {
		return array(
			'generation' => array(
				'label'    => 'Searches',
				'features' => array(
					'can_generate_test' => array(
						'label' => 'Run a test search',
						'desc'  => 'Three leads, not sent to the CRM.',
					),
					'can_generate_full' => array(
						'label' => 'Run a full search',
						'desc'  => 'The leads it finds may go to the CRM.',
					),
					'can_edit_filters' => array(
						'label' => 'Change the filters',
						'desc'  => 'How far back, products, places, and spend.',
					),
				),
			),
			'crm' => array(
				'label'    => 'The CRM and the leads',
				'features' => array(
					'can_sync_nutshell' => array(
						'label' => 'Read the CRM again',
						'desc'  => 'Where each lead stands there now.',
					),
					'can_send_to_nutshell' => array(
						'label' => 'Send test leads to the CRM',
						'desc'  => 'The leads of a test search become real ones.',
					),
					'can_mark_contacted' => array(
						'label' => 'Mark a lead contacted or skipped',
						'desc'  => 'One lead at a time.',
					),
					'can_delete_batch' => array(
						'label' => 'Delete a search',
						'desc'  => 'With its leads, for good.',
					),
				),
			),
			'viewing' => array(
				'label'    => 'What is shown',
				'features' => array(
					'view_batch_history' => array(
						'label' => 'See past searches',
						'desc'  => 'The list, with its figures.',
					),
					'view_lead_details' => array(
						'label' => 'See the leads of a search',
						'desc'  => 'Each lead\'s card.',
					),
					'view_contact_info' => array(
						'label' => 'See contact details',
						'desc'  => 'Email addresses and phone numbers.',
					),
					'view_pricing' => array(
						'label' => 'See amounts',
						'desc'  => 'What a customer bought for how much.',
					),
				),
			),
			'filters' => array(
				'label'    => 'Filters that are shown',
				'features' => array(
					'can_choose_salesperson' => array(
						'label' => 'Choose the salesperson',
						'desc'  => 'Without it a search is for the person who runs it.',
					),
					'can_filter_spend' => array(
						'label' => 'Filter by spend',
						'desc'  => 'From and to an amount.',
					),
				),
			),
			'interaction' => array(
				'label'    => 'Working a lead',
				'features' => array(
					'can_update_status' => array(
						'label' => 'Say how a contact went',
						'desc'  => 'Contacted, skipped, or call again on a day.',
					),
					'can_forward_note' => array(
						'label' => 'Send a lead to a colleague',
						'desc'  => 'With a note, or as a task.',
					),
					'can_view_notes' => array(
						'label' => 'See the CRM\'s notes',
						'desc'  => 'What was written on the lead there.',
					),
				),
			),
		);
	}

	/**
	 * Flat list of all feature keys.
	 *
	 * @return string[]
	 */
	public static function get_all_feature_keys() {
		$keys = array();
		foreach ( self::get_feature_definitions() as $group ) {
			$keys = array_merge( $keys, array_keys( $group['features'] ) );
		}
		return $keys;
	}

	/**
	 * What each role may do until somebody changes it on the settings page.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'roles' => array(
				'zdz_owner' => array( 'all' ),
				'zdz_admin' => array( 'all' ),
				// A salesperson searches in their own territories and works what they find.
				'zdz_sales' => array(
					'can_generate_test',
					'can_generate_full',
					'can_sync_nutshell',
					'can_mark_contacted',
					'can_update_status',
					'can_forward_note',
					'can_view_notes',
					'view_batch_history',
					'view_lead_details',
					'view_contact_info',
					'view_pricing',
				),
				'zdz_operator' => array(
					'can_generate_test',
					'can_edit_filters',
					'can_choose_salesperson',
					'can_sync_nutshell',
					'can_mark_contacted',
					'can_update_status',
					'can_forward_note',
					'can_view_notes',
					'view_batch_history',
					'view_lead_details',
					'view_contact_info',
					'view_pricing',
				),
			),
			'users' => array(
				// 'alex' => array( '!view_pricing', 'can_generate_full' )
			),
		);
	}

	/**
	 * Load the current permission configuration from wp_options.
	 *
	 * @return array { roles: array, users: array }
	 */
	public static function get_config() {
		$config = get_option( self::OPTION_KEY );
		if ( ! is_array( $config ) ) {
			$json = get_option( self::OPTION_KEY, '' );
			if ( is_string( $json ) && ! empty( $json ) ) {
				$config = json_decode( $json, true );
			}
		}
		if ( ! is_array( $config ) || empty( $config ) ) {
			$config = self::get_defaults();
		}
		// Ensure structure
		if ( ! isset( $config['roles'] ) || ! is_array( $config['roles'] ) ) {
			$config['roles'] = self::get_defaults()['roles'];
		}
		if ( ! isset( $config['users'] ) || ! is_array( $config['users'] ) ) {
			$config['users'] = array();
		}
		return $config;
	}

	/**
	 * Save the permission configuration to wp_options.
	 *
	 * @param array $config { roles: array, users: array }
	 * @return bool
	 */
	public static function save_config( $config ) {
		return update_option( self::OPTION_KEY, $config, false );
	}

	/**
	 * Get the list of features granted to a specific role.
	 *
	 * @param string $role Role slug (e.g. 'zdz_admin', 'zdz_operator').
	 * @return string[] Feature keys. Contains 'all' if role has full access.
	 */
	public static function get_role_features( $role ) {
		$config = self::get_config();
		if ( isset( $config['roles'][ $role ] ) && is_array( $config['roles'][ $role ] ) ) {
			return $config['roles'][ $role ];
		}
		return array();
	}

	/**
	 * Get username-specific overrides.
	 *
	 * @param string $username
	 * @return string[] Feature keys (with optional '!' prefix for revocation).
	 */
	public static function get_user_overrides( $username ) {
		$config = self::get_config();
		if ( isset( $config['users'][ $username ] ) && is_array( $config['users'][ $username ] ) ) {
			return $config['users'][ $username ];
		}
		return array();
	}

	/**
	 * Check if a specific user has a specific feature permission.
	 *
	 * Resolution order:
	 * 1. If user has manage_options (WP Admin), they get ALL features
	 *    UNLESS specifically revoked by username override.
	 * 2. Check username overrides: '!feature' revokes, 'feature' grants.
	 * 3. Check role features: 'all' grants everything, or check feature list.
	 *
	 * @param int|null    $user_id  WordPress user ID (null = current user).
	 * @param string      $feature  Feature key to check.
	 * @return bool
	 */
	public static function user_can( $feature, $user_id = null ) {
		if ( null === $user_id ) {
			$user_id = get_current_user_id();
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		$username   = $user->user_login;
		$overrides  = self::get_user_overrides( $username );

		// Check username-level revocation first (highest priority)
		if ( in_array( '!' . $feature, $overrides, true ) ) {
			return false;
		}

		// Check username-level grant
		if ( in_array( $feature, $overrides, true ) ) {
			return true;
		}

		// WP Admin (manage_options) or zdz_owner gets everything not explicitly revoked
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		// zdz_owner role has full access (the super-admin role)
		if ( in_array( 'zdz_owner', (array) $user->roles, true ) ) {
			return true;
		}

		// Check each of the user's roles
		$roles = (array) $user->roles;
		foreach ( $roles as $role ) {
			$role_features = self::get_role_features( $role );
			// 'all' grants everything
			if ( in_array( 'all', $role_features, true ) ) {
				return true;
			}
			if ( in_array( $feature, $role_features, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get all features the current user has access to.
	 * Used to build the permission-aware JS config sent to the widget.
	 *
	 * @param int|null $user_id
	 * @return string[] List of granted feature keys.
	 */
	public static function get_user_features( $user_id = null ) {
		$all_keys = self::get_all_feature_keys();
		$granted  = array();
		foreach ( $all_keys as $key ) {
			if ( self::user_can( $key, $user_id ) ) {
				$granted[] = $key;
			}
		}
		return $granted;
	}

	/**
	 * A text without its amounts, for someone who may not see them.
	 *
	 * @param string $text
	 * @return string
	 */
	public static function scrub_pricing( $text ) {
		if ( empty( $text ) ) {
			return $text;
		}
		// Replace $1,234.56 patterns with [HIDDEN], and sums in the business's own currency, whichever side its sign is on.
		$find = '\$[\d,]+(?:\.\d{1,2})?';
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$';
		if ( ! in_array( $sign, array( '', '$' ), true ) ) {
			$sign  = preg_quote( $sign, '/' );
			$find .= "|{$sign} ?\d(?:[\d.,]*\d)?|\d(?:[\d.,]*\d)? ?{$sign}(?! ?\d)";
		}
		return preg_replace( '/' . $find . '/', '[HIDDEN]', $text );
	}

	/**
	 * Scrub pricing from lead data array if user lacks view_pricing.
	 * Applied server-side before sending lead data to the widget.
	 *
	 * @param array    $lead   Lead data array.
	 * @param int|null $user_id
	 * @return array   Scrubbed lead data.
	 */
	public static function maybe_scrub_lead( $lead, $user_id = null ) {
		if ( self::user_can( 'view_pricing', $user_id ) ) {
			return $lead;
		}

		// Scrub purchase summary
		if ( isset( $lead['purchase_summary'] ) ) {
			$lead['purchase_summary'] = self::scrub_pricing( $lead['purchase_summary'] );
		}

		// Scrub purchase history JSON
		if ( isset( $lead['purchase_history'] ) ) {
			$history = json_decode( $lead['purchase_history'], true );
			if ( is_array( $history ) ) {
				foreach ( $history as &$item ) {
					if ( isset( $item['amount'] ) ) {
						$item['amount'] = 0;
						$item['amount_display'] = '[HIDDEN]';
					}
				}
				unset( $item );
				$lead['purchase_history'] = wp_json_encode( $history );
			}
		}

		return $lead;
	}

	/**
	 * Scrub contact info from lead data if user lacks view_contact_info.
	 *
	 * @param array    $lead
	 * @param int|null $user_id
	 * @return array
	 */
	public static function maybe_scrub_contact_info( $lead, $user_id = null ) {
		if ( self::user_can( 'view_contact_info', $user_id ) ) {
			return $lead;
		}

		if ( isset( $lead['email'] ) && ! empty( $lead['email'] ) ) {
			// Show partial: first char + domain
			$parts = explode( '@', $lead['email'] );
			if ( count( $parts ) === 2 ) {
				$lead['email'] = substr( $parts[0], 0, 1 ) . '***@' . $parts[1];
			} else {
				$lead['email'] = '***@hidden';
			}
		}
		if ( isset( $lead['phone'] ) && ! empty( $lead['phone'] ) ) {
			$lead['phone'] = '***-****';
		}

		return $lead;
	}
}
