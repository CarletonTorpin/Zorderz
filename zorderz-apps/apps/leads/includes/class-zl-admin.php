<?php
/**
 * ZL_Admin: the Leads settings page, the billing sign-in, and who may do what in the widget.
 *
 * Logins and keys are kept in Zorderz, Credentials, for every app; Leads reads them there first. The boxes on this page
 * are for a site that keeps a login of its own for Leads, and disappear for a service that Credentials manages.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZL_Admin {

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        // The way back from the billing sign-in
        add_action( 'admin_init', array( $this, 'handle_oauth_callback' ) );
        // Connect starts here: it issues the CSRF state, then sends the admin to the billing sign-in.
        add_action( 'admin_post_zl_fb_connect', array( $this, 'handle_fb_connect' ) );
        // The credentials screen can offer a one-click Connect while Leads holds the billing sign-in.
        add_filter( 'zdz_billing_connect_url', array( __CLASS__, 'billing_connect_url' ), 10, 2 );
        add_action( 'wp_ajax_zl_test_freshbooks', array( $this, 'ajax_test_freshbooks' ) );
    }

    /**
     * Adds the main menu page, sub-menu page, and a hidden page for OAuth callbacks.
     */
    public function add_admin_menu() {
        add_menu_page(
            'Leads',
            'Leads',
            'manage_options',
            'zl-settings',
            array( $this, 'settings_page_html' ),
            'dashicons-groups',
            51
        );
        add_submenu_page(
            'zl-settings',
            'Settings',
            'Settings',
            'manage_options',
            'zl-settings',
            array( $this, 'settings_page_html' )
        );
        // Where the billing sign-in comes back to; handled in admin_init, never shown
        add_submenu_page( '', 'OAuth Callback', 'OAuth Callback', 'manage_options', 'zl-callback', '__return_false' );
    }

    // ── Encryption helpers ──────────────────────────────────────────

    /** A key or a secret as the options table keeps it: AES-256-CBC, with the site's auth salt as its key. */
    private function encrypt( $data ) {
        if ( empty( $data ) ) return '';
        $key = wp_salt( 'auth' );
        $iv  = substr( hash( 'sha256', $key ), 0, 16 );
        return openssl_encrypt( $data, 'AES-256-CBC', $key, 0, $iv );
    }

    // ── Reading a login or a key ────────────────────────────────────
    /** A login or an id kept as it is: the platform's (Credentials), else the one saved on this page, else ''. */
    public static function get_shared_option( $zl_key ) {
        $core = self::core_first( $zl_key );
        if ( '' !== $core ) return $core;
        if ( 'zl_ns_email' === $zl_key ) {
            $managed = self::managed_nutshell();
            if ( null !== $managed ) return $managed['email'];
        }
        return get_option( $zl_key, '' );
    }

    /** A key or a secret, readable: the platform's (Credentials), else the one saved on this page, else ''. */
    public static function decrypt_shared( $zl_key ) {
        $core = self::core_first( $zl_key );
        if ( '' !== $core ) return $core;
        if ( 'zl_poe_api_key' === $zl_key ) {
            $managed = self::managed_key( 'poe' );
            if ( '' !== $managed ) return $managed;
        } elseif ( 'zl_ns_api_key' === $zl_key ) {
            $managed = self::managed_nutshell();
            if ( null !== $managed ) return $managed['api_key'];
        }
        $sealed = get_option( $zl_key, '' );
        if ( empty( $sealed ) ) return '';
        $key = wp_salt( 'auth' );
        return openssl_decrypt( $sealed, 'AES-256-CBC', $key, 0, substr( hash( 'sha256', $key ), 0, 16 ) );
    }
    // ── keys managed by Zorderz → Credentials ──

    /** The key Zorderz → Credentials manages for $svc, or '' (then use our own). */
    public static function managed_key( string $svc, string $field = 'api_key' ): string {
        if ( ! class_exists( 'ZDZ_Core_Credentials' ) || ! is_callable( array( 'ZDZ_Core_Credentials', 'engaged' ) )
            || ! ZDZ_Core_Credentials::engaged( $svc ) || ! class_exists( 'ZDZ_Core_Settings' ) ) {
            return '';
        }
        if ( 'poe' === $svc ) {
            $v = is_callable( array( 'ZDZ_Core_Settings', 'get_poe_api_key' ) ) ? ZDZ_Core_Settings::get_poe_api_key() : '';
        } elseif ( 'email' === $field ) {
            $v = is_callable( array( 'ZDZ_Core_Settings', 'get_ns_email' ) ) ? ZDZ_Core_Settings::get_ns_email() : '';
        } else {
            $v = is_callable( array( 'ZDZ_Core_Settings', 'get_ns_api_key' ) ) ? ZDZ_Core_Settings::get_ns_api_key() : '';
        }
        $v = trim( (string) $v );
        return ( '' !== $v && strlen( $v ) <= 200 && 1 === preg_match( '/^[\x20-\x7E]+$/', $v ) ) ? $v : '';
    }

    /**
     * The managed Nutshell login as a matched pair, or null (then both come from our own rows).
     *
     * @return array|null array( 'email' => …, 'api_key' => … ) only when BOTH are non-empty.
     */
    public static function managed_nutshell() {
        $email = self::managed_key( 'nutshell', 'email' );
        $key   = self::managed_key( 'nutshell', 'api_key' );
        return ( '' !== $email && '' !== $key ) ? array( 'email' => $email, 'api_key' => $key ) : null;
    }

    /** True while Zorderz → Credentials manages $svc ('poe' | 'nutshell'); false without that screen. */
    public static function managed_engaged( string $svc ): bool {
        return class_exists( 'ZDZ_Core_Credentials' ) && is_callable( array( 'ZDZ_Core_Credentials', 'engaged' ) )
            && (bool) ZDZ_Core_Credentials::engaged( $svc );
    }

    /**
     * True when the submitted form was rendered while $svc was managed (it carries the
     * zdz_cred_managed[$svc] marker and has no key input). Presence check only.
     */
    public static function managed_posted( string $svc ): bool {
        return isset( $_POST['zdz_cred_managed'] ) && is_array( $_POST['zdz_cred_managed'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- a presence check read inside an options.php save, which verifies its own settings nonce; it can only keep the stored value
            && ! empty( $_POST['zdz_cred_managed'][ $svc ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same check as the line above
    }

    /** Is $svc managed on Zorderz → Credentials? */
    public static function cred_managed( string $svc ): bool {
        return class_exists( 'ZDZ_Core_Credentials' )
            && is_callable( array( 'ZDZ_Core_Credentials', 'is_app' ) )
            && is_callable( array( 'ZDZ_Core_Credentials', 'engaged' ) )
            && ZDZ_Core_Credentials::engaged( $svc );
    }

    /** The one line shown in place of a managed key's inputs. No part of any key is printed. */
    private static function managed_note_html(): string {
        return '<p class="zl-managed-credentials">Managed in <a href="' . esc_url( is_callable( array( 'ZDZ_Core_Credentials', 'page_url' ) ) ? ZDZ_Core_Credentials::page_url() : admin_url( 'admin.php?page=zdz-core-credentials' ) )
            . '">Zorderz → Credentials</a>, one key for every app.</p>';
    }

    // ── Core-first credentials ─────────────────────────────────────

    /** This app's option => the platform credential it mirrors. Pairs are read together (see core_first()). */
    const CORE_KEYS = array(
        'zl_poe_api_key'      => 'poe_api_key',
        'zl_ns_email'         => 'ns_email',
        'zl_ns_api_key'       => 'ns_api_key',
        'zl_fb_client_id'     => 'fb_client_id',
        'zl_fb_client_secret' => 'fb_client_secret',
    );

    /** Credentials that only work as a matched pair: both from the platform, or neither. */
    const CORE_PAIRS = array(
        'zl_ns_email'         => 'zl_ns_api_key',
        'zl_ns_api_key'       => 'zl_ns_email',
        'zl_fb_client_id'     => 'zl_fb_client_secret',
        'zl_fb_client_secret' => 'zl_fb_client_id',
    );

    /** The platform's copy of one credential ('' when the credentials service is absent or holds none). */
    public static function core_credential( string $core_key ): string {
        if ( ! class_exists( 'ZDZ_Core_Credentials' ) || ! class_exists( 'ZDZ_Core_Settings' )
            || ! is_callable( array( 'ZDZ_Core_Settings', 'get_credential' ) ) ) {
            return '';
        }
        return trim( (string) ZDZ_Core_Settings::get_credential( $core_key ) );
    }

    /**
     * Read a credential Core-first: the platform's copy when it has one, else '' (the caller then reads this app's own).
     * A paired credential (the CRM login, the billing app's id and secret) comes from the platform only when BOTH
     * halves are there, so a half-moved pair never mixes two accounts. PURE given $lookup.
     *
     * @param string        $zl_key This app's option name.
     * @param callable|null $lookup fn( core_key ): string (tests); default core_credential().
     */
    public static function core_first( string $zl_key, $lookup = null ): string {
        if ( ! isset( self::CORE_KEYS[ $zl_key ] ) ) {
            return '';
        }
        $lookup = $lookup ? $lookup : array( __CLASS__, 'core_credential' );
        $mine   = (string) call_user_func( $lookup, self::CORE_KEYS[ $zl_key ] );
        if ( '' === $mine ) {
            return '';
        }
        if ( isset( self::CORE_PAIRS[ $zl_key ] ) ) {
            $other = (string) call_user_func( $lookup, self::CORE_KEYS[ self::CORE_PAIRS[ $zl_key ] ] );
            if ( '' === $other ) {
                return '';
            }
        }
        return $mine;
    }

    // ── Billing sign-in (OAuth) with a CSRF state ──────────────────

    /** The Connect button's address: this site's start action, nonce-protected. */
    public static function connect_start_url(): string {
        return wp_nonce_url( admin_url( 'admin-post.php?action=zl_fb_connect' ), 'zl_fb_connect' );
    }

    /**
     * zdz_billing_connect_url: Leads owns the billing sign-in callback (zl-callback), so for an admin it answers
     * with the provider's authorize URL for the given client id (the managed one from the credentials screen,
     * else Leads' own), carrying a fresh signed state that the callback checks. Anything already offered is
     * left alone; no client id or no admin means no URL.
     */
    public static function billing_connect_url( $url, $client_id = '' ) {
        if ( is_string( $url ) && '' !== $url ) {
            return $url;
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            return $url;
        }
        $client_id = trim( (string) $client_id );
        if ( '' === $client_id ) {
            $client_id = trim( (string) self::get_shared_option( 'zl_fb_client_id' ) );
        }
        $auth = self::authorize_url_for( $client_id, (int) get_current_user_id() );
        return '' !== $auth ? $auth : $url;
    }

    /** The provider's authorize URL for $client_id with a fresh state bound to $uid; '' without a client id or user. */
    public static function authorize_url_for( string $client_id, int $uid ): string {
        $client_id = trim( $client_id );
        if ( '' === $client_id || $uid <= 0 || ! class_exists( 'ZL_OAuth_State' ) || ! class_exists( 'ZL_FreshBooks' ) ) {
            return '';
        }
        $state = ZL_OAuth_State::issue( $uid );
        if ( '' === (string) $state ) {
            return '';
        }
        $fb = new ZL_FreshBooks( $client_id, '' );
        return (string) $fb->get_auth_url( $state );
    }

    /** Start: issue the state for this admin and send them to the billing sign-in. */
    public function handle_fb_connect() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Only an admin can connect the billing system.', 'zorderz' ) );
        }
        check_admin_referer( 'zl_fb_connect' );
        $client_id = self::get_shared_option( 'zl_fb_client_id' );
        if ( '' === (string) $client_id ) {
            wp_die( esc_html__( 'Add the billing app\'s Client ID in the Leads settings first.', 'zorderz' ) );
        }
        $state = ZL_OAuth_State::issue( (int) get_current_user_id() );
        $fb    = new ZL_FreshBooks( (string) $client_id, '' );
        // An external host: wp_redirect, not wp_safe_redirect. The address is the provider's fixed authorize URL.
        wp_redirect( $fb->get_auth_url( $state ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    // ── Register settings ──────────────────────────────────────────

    /**
     * Registers all WordPress options used by this plugin, including sanitization rules.
     */
    public function register_settings() {
        // A login that Zorderz → Credentials manages has no box here and is not registered, so saving never writes it.
        if ( ! self::cred_managed( 'freshbooks' ) ) {
            register_setting( 'zl_options_group', 'zl_fb_client_id' );
            register_setting( 'zl_options_group', 'zl_fb_client_secret', array(
                'sanitize_callback' => array( $this, 'sanitize_encrypted' ),
            ) );
        }
        register_setting( 'zl_options_group', 'zl_fb_account_id' );
        // The page may have been drawn while Credentials managed a login (it then posts a marker) and be saved after that
        // ended. Those rows keep their value: options.php would empty them.
        foreach ( array( 'zl_fb_client_id', 'zl_fb_client_secret' ) as $fb_opt ) {
            add_filter( 'pre_update_option_' . $fb_opt, function ( $new, $old ) {
                return self::managed_posted( 'freshbooks' ) ? $old : $new;
            }, 10, 2 );
        }

        add_filter( 'pre_update_option_zl_poe_api_key', function ( $new, $old ) {
            return self::managed_posted( 'poe' ) ? $old : $new;
        }, 10, 2 );
        foreach ( array( 'zl_ns_email', 'zl_ns_api_key' ) as $ns_opt ) {
            add_filter( 'pre_update_option_' . $ns_opt, function ( $new, $old ) {
                return self::managed_posted( 'nutshell' ) ? $old : $new;
            }, 10, 2 );
        }

        if ( ! self::managed_engaged( 'nutshell' ) ) {
            register_setting( 'zl_options_group', 'zl_ns_email' );
            register_setting( 'zl_options_group', 'zl_ns_api_key', array(
                'sanitize_callback' => array( $this, 'sanitize_encrypted' ),
            ) );
        }

        if ( ! self::managed_engaged( 'poe' ) ) {
            register_setting( 'zl_options_group', 'zl_poe_api_key', array(
                'sanitize_callback' => array( $this, 'sanitize_encrypted' ),
            ) );
        }
        register_setting( 'zl_options_group', 'zl_ai_model' );

        register_setting( 'zl_options_group', 'zl_leads_per_batch', array(
            'sanitize_callback' => 'absint',
        ) );
        register_setting( 'zl_options_group', 'zl_lookback_days', array(
            'sanitize_callback' => 'absint',
        ) );
        register_setting( 'zl_options_group', 'zl_cooldown_days', array(
            'sanitize_callback' => 'absint',
        ) );

        register_setting( 'zl_options_group', 'zl_salespeople', array(
            'sanitize_callback' => array( $this, 'sanitize_salespeople' ),
        ) );

        register_setting( 'zl_options_group', ZL_Choices::EXCLUDED_OPTION, array(
            'sanitize_callback' => 'sanitize_textarea_field',
        ) );
        register_setting( 'zl_options_group', ZL_Choices::LINES_OPTION, array(
            'sanitize_callback' => 'sanitize_textarea_field',
        ) );
        register_setting( 'zl_options_group', ZL_Choices::STEPS_OPTION, array(
            'sanitize_callback' => array( 'ZL_Choices', 'save_steps' ),
        ) );

        ZL_Sells::register();   // what is sold, the pipelines, the area

        register_setting( 'zl_options_group', ZL_Choices::FIELD_OPTION, array(
            'sanitize_callback' => 'sanitize_text_field',
        ) );

        // The CRM tag of a contact who asked not to be emailed; blank: the CRM is not asked (ZL_No_Email)
        register_setting( 'zl_options_group', ZL_No_Email::TAG_OPTION, array(
            'type'              => 'string',
            'default'           => ZL_No_Email::TAG_DEFAULT,
            'sanitize_callback' => 'sanitize_text_field',
        ) );
    }

    /**
     * Sanitizes and encrypts password/secret fields.
     * '********' is what the box shows for a value that is there: it keeps that value.
     * 
     * @param string $value The submitted input value.
     * @return string The encrypted value to store in the database.
     */
    public function sanitize_encrypted( $value ) {
        if ( empty( $value ) ) return '';
        
        if ( $value === '********' ) {
            $filter = current_filter();
            if ( strpos( $filter, 'fb_client_secret' ) !== false ) return get_option( 'zl_fb_client_secret' );
            if ( strpos( $filter, 'poe_api_key' ) !== false )     return get_option( 'zl_poe_api_key' );
            return get_option( 'zl_ns_api_key' );
        }
        
        return $this->encrypt( $value );
    }

    /**
     * Sanitizes the salespeople JSON string submitted from the dynamic frontend table.
     * 
     * @param string $value The JSON string.
     * @return string The validated JSON string.
     */
    public function sanitize_salespeople( $value ) {
        // Value comes as JSON string from hidden field
        if ( is_string( $value ) ) {
            $decoded = json_decode( stripslashes( $value ), true );
            if ( is_array( $decoded ) ) {
                return wp_json_encode( $decoded );
            }
        }
        // Fallback to default if invalid
        return get_option( 'zl_salespeople', wp_json_encode( zl_salespeople() ) );
    }

    // ── OAuth callback ────────────────────────────────────────────

    /**
     * Handles the FreshBooks OAuth 2.0 authorization code callback.
     * Exchanges the 'code' for an access token and refresh token, then discovers the Account ID.
     */
    public function handle_oauth_callback() {
        // Check if we are on the hidden callback page and have an auth code
        if ( isset( $_GET['page'] ) && $_GET['page'] === 'zl-callback' && isset( $_GET['code'] ) ) {
            if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized' );

            // The state must be the one this site issued to this admin, unused and unexpired: otherwise the code
            // could be someone else's account, sent here in a link. Nothing is exchanged without it.
            $state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
            $why   = ZL_OAuth_State::verify( $state, (int) get_current_user_id() );
            if ( '' !== $why ) {
                error_log( 'Zorderz Leads: billing sign-in refused, state ' . $why . '.' );
                wp_die( esc_html( ZL_OAuth_State::refusal( $why ) ), esc_html__( 'Sign-in refused', 'zorderz' ), array( 'response' => 403, 'back_link' => true ) );
            }

            $code          = sanitize_text_field( $_GET['code'] );
            $client_id     = self::get_shared_option( 'zl_fb_client_id' );
            $client_secret = self::decrypt_shared( 'zl_fb_client_secret' );
            $redirect_uri  = admin_url( 'admin.php?page=zl-callback' );

            $token_response = wp_remote_post( ZL_FreshBooks::TOKEN_URL, array(
                'body'    => wp_json_encode( array(
                    'grant_type'    => 'authorization_code',
                    'client_id'     => $client_id,
                    'client_secret' => $client_secret,
                    'code'          => $code,
                    'redirect_uri'  => $redirect_uri,
                ) ),
                'headers' => array( 'Content-Type' => 'application/json' ),
            ) );

            if ( is_wp_error( $token_response ) ) {
                self::go_home_from_signin( __( 'FreshBooks could not be reached. Try again.', 'zorderz' ) );
                wp_die( 'OAuth Error: ' . esc_html( $token_response->get_error_message() ) );
            }

            $token_body = json_decode( wp_remote_retrieve_body( $token_response ), true );

            if ( isset( $token_body['access_token'] ) ) {
                update_option( 'zl_fb_access_token', $token_body['access_token'] );
                if ( isset( $token_body['refresh_token'] ) ) {
                    update_option( 'zl_fb_refresh_token', $token_body['refresh_token'] );
                }

                // Which account the invoices are in.
                try {
                    $fb = new ZL_FreshBooks( $client_id, $client_secret );
                    $fb->set_access_token( $token_body['access_token'] );
                    $discovered_id = $fb->discover_account_id();
                    update_option( 'zl_fb_account_id', $discovered_id );
                } catch ( \Throwable $e ) {
                    error_log( 'Zorderz Leads: the billing account could not be read: ' . $e->getMessage() );
                    // The sign-in itself is saved; the page says what is missing.
                    self::go_home_from_signin( __( 'The sign-in is saved, but which account it is could not be read. Open Leads in wp-admin, Settings.', 'zorderz' ) );
                    wp_redirect( admin_url( 'admin.php?page=zl-settings&fb_success=1&fb_warn=' . urlencode( $e->getMessage() ) ) );
                    exit;
                }

                self::go_home_from_signin();
                // Redirect back to settings page with success flag
                wp_redirect( admin_url( 'admin.php?page=zl-settings&fb_success=1' ) );
                exit;
            } else {
                self::go_home_from_signin( __( 'FreshBooks did not accept the sign-in. Check the Client ID, the Client Secret, and the redirect address.', 'zorderz' ) );
                wp_die( 'Failed to retrieve access token.' );
            }
        } elseif ( isset( $_GET['page'], $_GET['error'] ) && 'zl-callback' === $_GET['page'] && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the provider's answer; nothing is changed by it
            self::go_home_from_signin( __( 'FreshBooks was not connected: the sign-in was turned down there.', 'zorderz' ) );
        }
    }

    /**
     * Back to the app's Settings, with what came of the sign-in, when it began there. Began on a wp-admin page: does
     * nothing, and that page says it.
     */
    private static function go_home_from_signin( string $error = '' ) {
        $url = method_exists( 'ZDZ_Core_Credentials', 'fb_way_home' ) ? ZDZ_Core_Credentials::fb_way_home( (int) get_current_user_id(), $error ) : '';
        if ( '' !== $url ) {
            wp_safe_redirect( $url );
            exit;
        }
    }

    // ── "Test the connection" ───────────────────────────────────────
    /**
     * Ask FreshBooks three things and say what came back, a line each: whose account this is, how many paid invoices it has
     * in the look-back, and whether it gives their lines (without those a search cannot filter by product).
     */
    public function ajax_test_freshbooks() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Not allowed.', 'zorderz' ) );
        }
        check_ajax_referer( 'zl_settings_nonce', 'nonce' );

        $token   = (string) self::get_shared_option( 'zl_fb_access_token' );
        $account = (string) self::get_shared_option( 'zl_fb_account_id' );
        if ( '' === $token ) {
            wp_send_json_success( array( 'lines' => array( array( false, __( 'FreshBooks is not connected yet. Press "Connect FreshBooks" first.', 'zorderz' ) ) ) ) );
        }
        $ask = function ( $path ) use ( $token ) {
            $r = wp_remote_get( ZL_FreshBooks::API_BASE . $path, array( 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ), 'timeout' => 30 ) );
            if ( is_wp_error( $r ) ) {
                return array( null, $r->get_error_message() );
            }
            $code = (int) wp_remote_retrieve_response_code( $r );
            $body = json_decode( (string) wp_remote_retrieve_body( $r ), true );
            return 200 === $code && is_array( $body ) ? array( $body['response'] ?? array(), '' ) : array( null, 'HTTP ' . $code );
        };
        /* translators: %s: what went wrong */
        $failed = __( 'FreshBooks did not answer: %s', 'zorderz' );
        $lines  = array();

        list( $me, $why ) = $ask( '/auth/api/v1/users/me' );
        if ( null === $me ) {
            $lines[] = array( false, sprintf( $failed, $why ) . '. ' . __( 'If it says HTTP 401, connect FreshBooks again.', 'zorderz' ) );
        } else {
            $accounts = array();
            foreach ( (array) ( $me['business_memberships'] ?? array() ) as $m ) {
                $accounts[ (string) ( $m['business']['account_id'] ?? '' ) ] = (string) ( $m['business']['name'] ?? '' );
            }
            $known   = isset( $accounts[ $account ] );
            $lines[] = array( $known, $known
                /* translators: 1: name of the business in FreshBooks, 2: account id */
                ? sprintf( __( 'Signed in to %1$s (account %2$s).', 'zorderz' ), $accounts[ $account ], $account )
                /* translators: %s: account id */
                : sprintf( __( 'The account Leads asks (%s) is not one of this sign-in. Connect FreshBooks again.', 'zorderz' ), '' !== $account ? $account : __( 'none', 'zorderz' ) ) );
        }

        $days  = ZL_Choices::lookback();
        $since = ZL_Choices::since( $days );
        /* translators: %s: a date */
        $when  = ZL_Choices::is_all( $days ) ? __( 'all history', 'zorderz' ) : sprintf( __( 'since %s', 'zorderz' ), $since );
        foreach ( '' !== $account ? array( '' => __( 'Paid invoices', 'zorderz' ), '&include%5B%5D=lines' => __( 'Paid invoices with their lines', 'zorderz' ) ) : array() as $more => $what ) {
            list( $n, $why ) = self::count_paid( $ask, $account, $since, $more );
            $lines[]         = null === $n ? array( false, sprintf( $failed, $why ) )
                /* translators: 1: what was counted, 2: from when, such as "since 2026-01-31" or "all history", 3: number */
                : array( $n > 0, sprintf( __( '%1$s, %2$s: %3$d.', 'zorderz' ), $what, $when, $n ) );
        }
        wp_send_json_success( array( 'lines' => $lines ) );
    }

    /**
     * How many paid invoices FreshBooks has since a day: [ number, '' ], or [ null, why ] when it did not answer. Those it
     * collected from a saved card are a list of their own: without an answer for them, or where its rows are others, the first
     * list alone is the number.
     *
     * @param callable $ask path => [ answer or null, why ].
     */
    public static function count_paid( callable $ask, string $account, string $since, string $more ): array {
        $n = 0;
        foreach ( ZL_FreshBooks::paid_codes() as $i => $code ) {
            list( $got, $why ) = $ask( '/accounting/account/' . rawurlencode( $account ) . '/invoices/invoices?search%5Bstatus%5D=' . (int) $code . '&search%5Bdate_min%5D=' . $since . '&page=1&per_page=1' . $more );
            if ( 0 === $i && null === $got ) {
                return array( null, $why );
            }
            $first = is_array( $got ) ? ( $got['result']['invoices'][0]['status'] ?? null ) : null;
            $n    += 0 === $i || (int) $code === (int) $first ? (int) ( $got['result']['total'] ?? 0 ) : 0;
        }
        return array( $n, '' );
    }

    // ── Settings page HTML ─────────────────────────────────────────

    /**
     * Renders the HTML for the plugin settings page.
     */
    public function settings_page_html() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        if ( isset( $_GET['fb_success'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a word in the address after the sign-in; it only shows a sentence
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'FreshBooks is connected.', 'zorderz' ) . '</p></div>';
        }
        if ( isset( $_GET['fb_warn'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'The account your invoices are in could not be read. Press "Test the connection" below to see why.', 'zorderz' ) . '</p></div>';
        }

        $fb_managed  = self::cred_managed( 'freshbooks' );
        $ns_managed  = self::managed_engaged( 'nutshell' );
        $poe_managed = self::managed_engaged( 'poe' );
        $own_key     = (string) self::decrypt_shared( 'zl_poe_api_key' );
        $ai_model    = (string) get_option( 'zl_ai_model', '' );
        $ai_words    = ZL_Poe_Client::road_words( $own_key, $ai_model ); // who answers Leads' questions, or what is missing
        $status      = array(
            array( 'FreshBooks', '' !== (string) self::get_shared_option( 'zl_fb_access_token' ), __( 'connected', 'zorderz' ), __( 'not connected', 'zorderz' ) ),
            array( 'Nutshell', '' !== (string) self::decrypt_shared( 'zl_ns_api_key' ), __( 'set up', 'zorderz' ), __( 'not set up', 'zorderz' ) ),
            array( 'Ai', ZL_Poe_Client::ready( $own_key, $ai_model ), $ai_words, $ai_words ),
        );

        $salespeople = json_decode( get_option( 'zl_salespeople', '[]' ), true );
        if ( ! is_array( $salespeople ) ) $salespeople = zl_salespeople();

        $client_id = self::get_shared_option( 'zl_fb_client_id' );
        $oauth_url = self::connect_start_url();

        ?>
        <style>@media (max-width:782px){.zl-set .form-table{table-layout:fixed}.zl-set select{max-width:100%}}</style>
        <div class="wrap zl-set">
            <h1>Leads: Settings</h1>
            <?php settings_errors(); // "Settings saved.", or why something was not ?>
            <p class="description">v<?php echo esc_html( ZL_VERSION ); ?></p>

            <div style="background:#fff;padding:15px;border:1px solid #ccd0d4;margin-bottom:20px;">
                <h3><?php esc_html_e( 'Connections', 'zorderz' ); ?></h3>
                <?php foreach ( $status as $s ) : ?>
                <p><strong><?php echo esc_html( $s[0] ); ?>:</strong> <span style="font-weight:600;color:<?php echo $s[1] ? '#065f46' : '#991b1b'; ?>;"><?php echo esc_html( $s[1] ? $s[2] : $s[3] ); ?></span></p>
                <?php endforeach; ?>
            </div>

            <form action="options.php" method="post">
                <?php settings_fields( 'zl_options_group' ); ?>
                <?php if ( $poe_managed ) : ?><input type="hidden" name="zdz_cred_managed[poe]" value="1" /><?php endif; ?>
                <?php if ( $ns_managed ) : ?><input type="hidden" name="zdz_cred_managed[nutshell]" value="1" /><?php endif; ?>
                <?php if ( $fb_managed ) : ?><input type="hidden" name="zdz_cred_managed[freshbooks]" value="1" /><?php endif; ?>

                <!-- ── Salespeople Configuration ────────────────── -->
                <h2>Salespeople and territories</h2>
                <p class="description">Who gets leads, their code in the CRM, and the territories they look after. A customer's territory is what the CRM says (the field named below), else the service area their postal code is in. With nobody listed here the team is used, each person with their initials as code and territory.</p>
                <table class="form-table" id="zl-salespeople-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Territory Codes (comma-separated)</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $salespeople as $i => $sp ) : ?>
                        <tr class="zl-sp-row">
                            <td><input type="text" class="zl-sp-code" value="<?php echo esc_attr( $sp['code'] ); ?>" style="width:60px;" /></td>
                            <td><input type="text" class="zl-sp-name" value="<?php echo esc_attr( $sp['name'] ); ?>" style="width:200px;" /></td>
                            <td><input type="text" class="zl-sp-territories" value="<?php echo esc_attr( $sp['territories'] ); ?>" style="width:200px;" placeholder="NORTH, EAST" /></td>
                            <td><button type="button" class="button zl-sp-remove" onclick="this.closest('tr').remove();zlUpdateSalespeople();">✕</button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <button type="button" class="button" onclick="zlAddSalesperson()">Add a salesperson</button>
                <input type="hidden" name="zl_salespeople" id="zl-salespeople-json" value="<?php echo esc_attr( wp_json_encode( $salespeople ) ); ?>" />
                <script>

                function zlAddSalesperson() {
                    var tbody = document.querySelector('#zl-salespeople-table tbody');
                    var row = document.createElement('tr');
                    row.className = 'zl-sp-row';
                    row.innerHTML = '<td><input type="text" class="zl-sp-code" value="" style="width:60px;" /></td>' +
                        '<td><input type="text" class="zl-sp-name" value="" style="width:200px;" /></td>' +
                        '<td><input type="text" class="zl-sp-territories" value="" style="width:200px;" placeholder="NORTH, EAST" /></td>' +
                        '<td><button type="button" class="button zl-sp-remove" onclick="this.closest(\'tr\').remove();zlUpdateSalespeople();">✕</button></td>';
                    tbody.appendChild(row);
                    zlUpdateSalespeople();
                }
                function zlUpdateSalespeople() {
                    var rows = document.querySelectorAll('.zl-sp-row');
                    var data = [];
                    rows.forEach(function(row) {
                        var code = row.querySelector('.zl-sp-code').value.trim();
                        var name = row.querySelector('.zl-sp-name').value.trim();
                        var territories = row.querySelector('.zl-sp-territories').value.trim();
                        if (code && name) data.push({code: code, name: name, territories: territories});
                    });
                    document.getElementById('zl-salespeople-json').value = JSON.stringify(data);
                }
                document.addEventListener('input', function(e) {
                    if (e.target.classList.contains('zl-sp-code') || e.target.classList.contains('zl-sp-name') || e.target.classList.contains('zl-sp-territories')) {
                        zlUpdateSalespeople();
                    }
                });
                </script>
                <hr>

                <!-- ── Searches ──────────────────────────────────── -->

                <h2>Searches</h2>
                <table class="form-table">
                    <tr>
                        <th>Leads in a full search</th>
                        <td><input type="number" name="zl_leads_per_batch" min="1" max="200" value="<?php echo esc_attr( get_option( 'zl_leads_per_batch', 50 ) ); ?>" class="small-text" />
                        <p class="description">At most this many, the best ones first.</p></td>
                    </tr>
                    <tr>
                        <th>How far back</th>
                        <td>
                            <select name="zl_lookback_days">
                                <?php
                                foreach ( ZL_Choices::lookbacks() as $val => $label ) {
                                    printf( '<option value="%d" %s>%s</option>', (int) $val, selected( ZL_Choices::lookback(), (int) $val, false ), esc_html( $label ) );
                                }
                                ?>
                            </select>
                            <p class="description">Customers with a paid invoice in this time are looked at. A search can choose another.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Cool-down (days)</th>
                        <td><input type="number" name="zl_cooldown_days" min="0" max="365" value="<?php echo esc_attr( get_option( 'zl_cooldown_days', 90 ) ); ?>" class="small-text" />
                        <p class="description">A customer who was made a lead is left alone for this long.</p></td>
                    </tr>
                    <tr>
                        <th>Companies to leave out</th>
                        <td><textarea name="zl_excluded_companies" rows="3" style="width:400px;max-width:100%;" placeholder="One per line"><?php echo esc_textarea( get_option( 'zl_excluded_companies', '' ) ); ?></textarea>
                        <p class="description">One per line: a company, or a part of its name. A customer whose company or name has it is never a lead.</p></td>
                    </tr>
                    <tr>
                        <th><label for="zl-line-words"><?php esc_html_e( 'Invoice lines that are no purchase', 'zorderz' ); ?></label></th>
                        <td><textarea id="zl-line-words" name="<?php echo esc_attr( ZL_Choices::LINES_OPTION ); ?>" rows="4" style="width:400px;max-width:100%;"><?php echo esc_textarea( implode( "\n", ZL_Choices::rows( (string) get_option( ZL_Choices::LINES_OPTION, implode( "\n", ZL_Choices::LINES ) ) ) ) ); ?></textarea>
                        <p class="description"><?php esc_html_e( 'One word or phrase per line, such as "discount". A line with one of them is not listed as something the customer bought.', 'zorderz' ); ?></p></td>
                    </tr>
                    <tr>
                        <th><label for="zl-steps"><?php esc_html_e( 'What a large customer spends', 'zorderz' ); ?></label></th>
                        <td><input type="text" id="zl-steps" name="<?php echo esc_attr( ZL_Choices::STEPS_OPTION ); ?>" value="<?php echo esc_attr( implode( ', ', ZL_Choices::steps() ) ); ?>" class="regular-text" />
                        <p class="description"><?php esc_html_e( 'Blank: each customer is compared with the middle customer of the search, and four times what that one spent is a large customer. To set it yourself, write four amounts in your own currency, largest first. Whoever spent the first earns 25 of a lead\'s 100 points, then 20, 15 and 10; less than the last earns 5.', 'zorderz' ); ?></p></td>
                    </tr>
                    <tr>
                        <th><label for="zl-territory-field"><?php esc_html_e( 'CRM field with the territory', 'zorderz' ); ?></label></th>
                        <td><input type="text" id="zl-territory-field" name="<?php echo esc_attr( ZL_Choices::FIELD_OPTION ); ?>" value="<?php echo esc_attr( ZL_Choices::territory_field() ); ?>" class="regular-text" maxlength="80" />
                        <p class="description"><?php esc_html_e( 'If the CRM keeps each contact\'s territory in a field of its own, the name of that field. Blank: the postal code decides.', 'zorderz' ); ?></p></td>
                    </tr>
                    <tr>
                        <th><label for="zl-no-email-tag"><?php esc_html_e( 'Do-not-email CRM tag', 'zorderz' ); ?></label></th>
                        <td><input type="text" id="zl-no-email-tag" name="<?php echo esc_attr( ZL_No_Email::TAG_OPTION ); ?>" value="<?php echo esc_attr( ZL_No_Email::tag() ); ?>" class="regular-text" maxlength="80" />
                        <p class="description"><?php esc_html_e( 'A contact with this tag in the CRM is never emailed from a lead\'s card. Leave it blank if the CRM has no such tag: it is then not asked. "Asked not to be emailed" on a card works either way.', 'zorderz' ); ?></p></td>
                    </tr>
                </table>
                <hr>

                <?php ZL_Sells::rows(); ?>
                <hr>

                <!-- ── Connections ──────────────────────────────── -->

                <h2>FreshBooks</h2>
                <?php if ( $fb_managed ) : ?>
                <?php echo self::managed_note_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url() and fixed text. ?>
                <?php else : ?>
                <p class="description"><?php esc_html_e( 'The FreshBooks app Leads signs in with. Better kept on Zorderz → Credentials, where every app reads it.', 'zorderz' ); ?></p>
                <?php endif; ?>
                <table class="form-table">
                    <?php if ( ! $fb_managed ) : ?>
                    <tr>
                        <th>Client ID</th>
                        <td><input type="text" name="zl_fb_client_id" value="<?php echo esc_attr( get_option( 'zl_fb_client_id' ) ); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Client Secret</th>
                        <td><input type="password" name="zl_fb_client_secret" value="<?php echo get_option( 'zl_fb_client_secret' ) ? '********' : ''; ?>" class="regular-text" /></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th>Account ID</th>
                        <td><input type="text" name="zl_fb_account_id" value="<?php echo esc_attr( get_option( 'zl_fb_account_id' ) ); ?>" class="regular-text" readonly /></td>
                    </tr>
                </table>
                <?php if ( $client_id ) : ?>
                    <p>
                        <?php if ( ! $fb_managed ) : // the one Connect link is on Zorderz → Credentials ?>
                        <a href="<?php echo esc_url( $oauth_url ); ?>" class="button button-secondary">Connect FreshBooks</a>
                        &nbsp;
                        <?php endif; ?>
                        <button type="button" id="zl-test-fb" class="button button-secondary"><?php esc_html_e( 'Test the connection', 'zorderz' ); ?></button>
                    </p>
                    <ul id="zl-fb-test-results" aria-live="polite" style="display:none;margin:10px 0;padding:12px 16px;background:#fafafa;border:1px solid #ccd0d4;border-radius:4px;max-width:700px;"></ul>
                    <script>
                    document.getElementById('zl-test-fb').addEventListener('click', function() {
                        var btn = this;
                        var box = document.getElementById('zl-fb-test-results');
                        var show = function(lines) {
                            box.textContent = '';
                            lines.forEach(function(l) {
                                var li = document.createElement('li');
                                li.textContent = l[1];
                                li.style.color = l[0] ? '#065f46' : '#991b1b';
                                box.appendChild(li);
                            });
                            box.style.display = 'block';
                            btn.disabled = false;
                        };
                        btn.disabled = true;
                        var fd = new FormData();
                        fd.append('action', 'zl_test_freshbooks');
                        fd.append('nonce', '<?php echo esc_js( wp_create_nonce( 'zl_settings_nonce' ) ); ?>');
                        fetch(ajaxurl, { method: 'POST', body: fd })
                            .then(function(r) { return r.json(); })
                            .then(function(r) { show(r.success ? r.data.lines : [[false, String(r.data || '')]]); })
                            .catch(function(err) { show([[false, err.message]]); });
                    });
                    </script>
                <?php endif; ?>
                <hr>
                <h2>Nutshell</h2>

                <?php if ( $ns_managed ) : ?>
                <?php echo self::managed_note_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- managed_note_html() is fixed text and an esc_url() link ?>
                <?php else : ?>
                <p class="description"><?php esc_html_e( 'The login Leads uses in the CRM. Better kept on Zorderz → Credentials, where every app reads it.', 'zorderz' ); ?></p>

                <table class="form-table">
                    <tr>
                        <th>Nutshell Email</th>
                        <td><input type="email" name="zl_ns_email" value="<?php echo esc_attr( get_option( 'zl_ns_email' ) ); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>API Key</th>
                        <td><input type="password" name="zl_ns_api_key" value="<?php echo get_option( 'zl_ns_api_key' ) ? '********' : ''; ?>" class="regular-text" /></td>
                    </tr>
                </table>
                <?php endif; ?>
                <hr>
                <h2>Ai: the model gateway</h2>

                <p class="description">Leads asks the site's own Ai as soon as it is set up (Zorderz → Ai usage). Until then it asks the model gateway, with the key and the model below. Customers' names, phones, emails and streets are coded either way.</p>

                <table class="form-table">
                    <tr>
                        <th>Poe API Key</th>
                        <?php if ( $poe_managed ) : ?>
                        <td><?php echo self::managed_note_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url() and fixed text. ?></td>
                        <?php else : ?>
                        <td><input type="password" name="zl_poe_api_key" value="<?php echo get_option( 'zl_poe_api_key' ) ? '********' : ''; ?>" class="regular-text" />
                        <p class="description">Get from <a href="https://poe.com/api_key" target="_blank">poe.com/api_key</a></p></td>
                        <?php endif; ?>
                    </tr>
                    <tr>
                        <th>Gateway model</th>
                        <td>
                            <?php
                            // The models the site knows (ZDZ_Model_Registry), else a box to type one in. The one that is
                            // saved is always among them.
                            $current_model = get_option( 'zl_ai_model', '' );
                            $choices = ( class_exists( 'ZDZ_Model_Registry' ) && method_exists( 'ZDZ_Model_Registry', 'choices' ) )
                                ? (array) ZDZ_Model_Registry::choices()
                                : array();
                            if ( ! empty( $choices ) ) {
                                if ( '' !== $current_model && ! isset( $choices[ $current_model ] ) ) {
                                    $choices[ $current_model ] = $current_model;
                                }
                                echo '<select name="zl_ai_model">';
                                foreach ( $choices as $val => $label ) {
                                    printf( '<option value="%s" %s>%s</option>', esc_attr( $val ), selected( $current_model, $val, false ), esc_html( $label ) );
                                }
                                echo '</select>';
                            } else {
                                printf(
                                    '<input type="text" name="zl_ai_model" value="%s" class="regular-text" placeholder="%s" />',
                                    esc_attr( $current_model ),
                                    esc_attr__( 'Model handle from your connections pack', 'zorderz' )
                                );
                            }
                            ?>
                            <p class="description">The Ai model is provided by your connections pack; leave blank to use the platform default.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button( 'Save Settings' ); ?>
            </form>

            <!-- ── Permission Management ──────────────── -->
            <hr>
            <h2>Who may do what</h2>
            <p class="description">
                What each role, or one person, may do in the Leads app on the dashboard. In wp-admin an administrator may always do everything.
            </p>

            <?php
            $perm_config = ZL_Permissions::get_config();
            $perm_defs   = ZL_Permissions::get_feature_definitions();
            $all_keys    = ZL_Permissions::get_all_feature_keys();
            $role_names  = wp_roles()->get_names();
            $role_name   = static function ( $slug ) use ( $role_names ) { return isset( $role_names[ $slug ] ) ? translate_user_role( $role_names[ $slug ] ) : $slug; };
            ?>

            <div id="zl-permissions-ui" style="background:#fff; border:1px solid #ccd0d4; padding:20px; margin-top:10px;">

                <!-- Role Permissions -->
                <h3>Roles</h3>
                <p class="description">What each Zorderz role may do.</p>

                <div style="overflow-x:auto;margin-bottom:20px;"><!-- on a phone the table moves in its own frame -->
                <table class="widefat">
                    <thead>
                        <tr>
                            <th style="width:200px;">Feature</th>
                            <th style="width:120px;"><?php echo esc_html( $role_name( 'zdz_owner' ) ); ?></th>
                            <th style="width:120px;"><?php echo esc_html( $role_name( 'zdz_admin' ) ); ?></th>
                            <th style="width:120px;"><?php echo esc_html( $role_name( 'zdz_sales' ) ); ?></th>
                            <th style="width:120px;"><?php echo esc_html( $role_name( 'zdz_operator' ) ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $owner_features    = $perm_config['roles']['zdz_owner'] ?? array();
                    $admin_features    = $perm_config['roles']['zdz_admin'] ?? array();
                    $sales_features    = $perm_config['roles']['zdz_sales'] ?? array();
                    $operator_features = $perm_config['roles']['zdz_operator'] ?? array();
                    $owner_has_all     = in_array( 'all', $owner_features, true );
                    $admin_has_all     = in_array( 'all', $admin_features, true );

                    foreach ( $perm_defs as $group_key => $group ) :
                        ?>
                        <tr style="background:#f0f0f1;">
                            <td colspan="5"><strong><?php echo esc_html( $group['label'] ); ?></strong></td>
                        </tr>
                        <?php foreach ( $group['features'] as $feat_key => $feat ) : ?>
                        <tr>
                            <td>
                                <?php echo esc_html( $feat['label'] ); ?>
                                <br><small style="color:#6b7280;"><?php echo esc_html( $feat['desc'] ); ?></small>
                            </td>
                            <td>
                                <input type="checkbox"
                                       class="zl-perm-role-cb"
                                       data-role="zdz_owner"
                                       data-feature="<?php echo esc_attr( $feat_key ); ?>"
                                       <?php checked( $owner_has_all || in_array( $feat_key, $owner_features, true ) ); ?>
                                       <?php if ( $owner_has_all ) echo 'disabled title="Owner has all permissions"'; ?>
                                />
                            </td>
                            <td>
                                <input type="checkbox"
                                       class="zl-perm-role-cb"
                                       data-role="zdz_admin"
                                       data-feature="<?php echo esc_attr( $feat_key ); ?>"
                                       <?php checked( $admin_has_all || in_array( $feat_key, $admin_features, true ) ); ?>
                                       <?php if ( $admin_has_all ) echo 'disabled title="Admin has all permissions"'; ?>
                                />
                            </td>
                            <td>
                                <input type="checkbox"
                                       class="zl-perm-role-cb"
                                       data-role="zdz_sales"
                                       data-feature="<?php echo esc_attr( $feat_key ); ?>"
                                       <?php checked( in_array( $feat_key, $sales_features, true ) ); ?>
                                />
                            </td>
                            <td>
                                <input type="checkbox"
                                       class="zl-perm-role-cb"
                                       data-role="zdz_operator"
                                       data-feature="<?php echo esc_attr( $feat_key ); ?>"
                                       <?php checked( in_array( $feat_key, $operator_features, true ) ); ?>
                                />
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>

                <p><label>
                    <input type="checkbox" id="zl-perm-owner-all" <?php checked( $owner_has_all ); ?> />
                    <strong><?php /* translators: %s: the name of a role */ echo esc_html( sprintf( __( '%s may do everything', 'zorderz' ), $role_name( 'zdz_owner' ) ) ); ?></strong>
                </label></p>
                <p><label>
                    <input type="checkbox" id="zl-perm-admin-all" <?php checked( $admin_has_all ); ?> />
                    <strong><?php /* translators: %s: the name of a role */ echo esc_html( sprintf( __( '%s may do everything', 'zorderz' ), $role_name( 'zdz_admin' ) ) ); ?></strong>
                </label></p>

                <!-- Username Overrides -->
                <h3 style="margin-top:20px;">One person</h3>
                <p class="description">
                    Give one person something their role may not do, or take it away with <code>!</code> in front: <code>!view_pricing</code> hides amounts from them.
                </p>

                <table class="widefat" id="zl-perm-users-table" style="margin-bottom:10px;table-layout:fixed;">
                    <thead>
                        <tr>
                            <th style="width:35%;">Username</th>
                            <th>What they may do, with commas</th>
                            <th style="width:60px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $user_overrides = $perm_config['users'] ?? array();
                    if ( empty( $user_overrides ) ) :
                    ?>
                        <tr class="zl-perm-user-row">
                            <td><input type="text" class="zl-perm-username" value="" style="width:100%;" placeholder="alex" /></td>
                            <td><input type="text" class="zl-perm-user-features" value="" style="width:100%;" placeholder="!view_pricing, can_generate_full" /></td>
                            <td><button type="button" class="button zl-perm-user-remove" onclick="this.closest('tr').remove();">✕</button></td>
                        </tr>
                    <?php
                    else :
                        foreach ( $user_overrides as $uname => $feats ) :
                    ?>
                        <tr class="zl-perm-user-row">
                            <td><input type="text" class="zl-perm-username" value="<?php echo esc_attr( $uname ); ?>" style="width:100%;" /></td>
                            <td><input type="text" class="zl-perm-user-features" value="<?php echo esc_attr( implode( ', ', $feats ) ); ?>" style="width:100%;" /></td>
                            <td><button type="button" class="button zl-perm-user-remove" onclick="this.closest('tr').remove();">✕</button></td>
                        </tr>
                    <?php
                        endforeach;
                    endif;
                    ?>
                    </tbody>
                </table>
                <button type="button" class="button" onclick="zlAddPermUserRow()">Add a person</button>

                <p style="margin-top:15px;">
                    <button type="button" class="button button-primary" id="zl-perm-save-btn" onclick="zlSavePermissions()">
                        Save Permissions
                    </button>
                    <span id="zl-perm-save-status" style="margin-left:10px;font-weight:600;"></span>
                </p>

                <script>
                function zlAddPermUserRow() {
                    var tbody = document.querySelector('#zl-perm-users-table tbody');
                    var row = document.createElement('tr');
                    row.className = 'zl-perm-user-row';
                    row.innerHTML = '<td><input type="text" class="zl-perm-username" value="" style="width:100%;" placeholder="alex" /></td>' +
                        '<td><input type="text" class="zl-perm-user-features" value="" style="width:100%;" placeholder="!view_pricing, can_generate_full" /></td>' +
                        '<td><button type="button" class="button zl-perm-user-remove" onclick="this.closest(\'tr\').remove();">✕</button></td>';
                    tbody.appendChild(row);
                }

                function zlSavePermissions() {
                    var btn    = document.getElementById('zl-perm-save-btn');
                    var status = document.getElementById('zl-perm-save-status');
                    btn.disabled = true;
                    status.textContent = 'Saving…';
                    status.style.color = '#2271b1';

                    // Build roles config
                    var roles = {};
                    var ownerAll = document.getElementById('zl-perm-owner-all').checked;
                    var adminAll = document.getElementById('zl-perm-admin-all').checked;

                    if (ownerAll) {
                        roles['zdz_owner'] = ['all'];
                    } else {
                        roles['zdz_owner'] = [];
                        document.querySelectorAll('.zl-perm-role-cb[data-role="zdz_owner"]:checked').forEach(function(cb) {
                            roles['zdz_owner'].push(cb.dataset.feature);
                        });
                    }

                    if (adminAll) {
                        roles['zdz_admin'] = ['all'];
                    } else {
                        roles['zdz_admin'] = [];
                        document.querySelectorAll('.zl-perm-role-cb[data-role="zdz_admin"]:checked').forEach(function(cb) {
                            roles['zdz_admin'].push(cb.dataset.feature);
                        });
                    }

                    roles['zdz_sales'] = [];
                    document.querySelectorAll('.zl-perm-role-cb[data-role="zdz_sales"]:checked').forEach(function(cb) {
                        roles['zdz_sales'].push(cb.dataset.feature);
                    });

                    roles['zdz_operator'] = [];
                    document.querySelectorAll('.zl-perm-role-cb[data-role="zdz_operator"]:checked').forEach(function(cb) {
                        roles['zdz_operator'].push(cb.dataset.feature);
                    });

                    // Build users config
                    var users = {};
                    document.querySelectorAll('.zl-perm-user-row').forEach(function(row) {
                        var uname = row.querySelector('.zl-perm-username').value.trim();
                        var feats = row.querySelector('.zl-perm-user-features').value.trim();
                        if (uname && feats) {
                            users[uname] = feats.split(',').map(function(f) { return f.trim(); }).filter(Boolean);
                        }
                    });

                    var config = { roles: roles, users: users };

                    // AJAX save
                    var fd = new FormData();
                    fd.append('action', 'zl_save_permissions');
                    fd.append('nonce', '<?php echo wp_create_nonce( 'zl_nonce' ); ?>');
                    fd.append('config', JSON.stringify(config));

                    fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
                        method: 'POST',
                        body: fd,
                        credentials: 'same-origin'
                    })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        btn.disabled = false;
                        if (res.success) {
                            status.textContent = 'Saved.';
                            status.style.color = '#065f46';
                            setTimeout(function() { status.textContent = ''; }, 3000);
                        } else {
                            status.textContent = (res.data || 'That could not be saved.');
                            status.style.color = '#991b1b';
                        }
                    })
                    .catch(function(err) {
                        btn.disabled = false;
                        status.textContent = 'No connection. Try again.';
                        status.style.color = '#991b1b';
                    });
                }

                // Toggle admin checkboxes when "all" is toggled
                document.getElementById('zl-perm-admin-all').addEventListener('change', function() {
                    var cbs = document.querySelectorAll('.zl-perm-role-cb[data-role="zdz_admin"]');
                    var allChecked = this.checked;
                    cbs.forEach(function(cb) {
                        cb.checked = allChecked;
                        cb.disabled = allChecked;
                        if (allChecked) cb.title = 'Admin has all permissions';
                        else cb.title = '';
                    });
                });
                </script>

                <details style="margin-top:15px;">
                    <summary style="cursor:pointer;color:#6b7280;font-size:12px;">The names of everything a person may do</summary>
                    <ul style="font-size:12px;color:#6b7280;columns:2;">
                        <?php foreach ( $all_keys as $key ) : ?>
                            <li><code><?php echo esc_html( $key ); ?></code></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            </div>

        </div>
        <?php
    }
}
new ZL_Admin();