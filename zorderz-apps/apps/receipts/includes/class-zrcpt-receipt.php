<?php
/**
 * ZRCPT_Receipt: the Receipts app's engine.
 *
 * Makes a customer's receipt for completed work: finds the job by name, document number, phone, or
 * email in the billing system and the CRM, takes the photos of the work, counts the units on the
 * invoice, has ZRCPT_Receipt_Builder and ZRCPT_Writer make the page, and stores it. The page opens
 * by a private link, and is sent to the customer only after a person read and approved it.
 *
 * Also here: the settings, the wp-admin screens (Receipts, Manage Receipts), the requests of the
 * dashboard widget, and the receipt line on the invoice. Where each value comes from is in app.php.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class ZRCPT_Receipt {

    private static $instance = null;

    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private static $share_wordlist = null; // share-token wordlist cache
    private $fb_line_why = '';             // why fb_add_receipt_link() did not do it, in words
    private static $saving = false;        // a receipt's post is being saved: save_without_link()

    const POST_TYPE    = 'zrcpt_receipt';
    /** The test receipts of an account in Privacy View (ZRCPT_Privacy_View): a type of their own, so nothing that asks for POST_TYPE counts, lists, matches or updates one. */
    const TEST_POST_TYPE = 'zrcpt_receipt_test';
    const OPTION_GROUP = 'zrcpt';
    const OPTION_KEY   = 'zrcpt_options';
    /** A receipt's before photos, by their numbers in the library, in their order. */
    const BEFORE_META = '_zrcpt_before_media_ids';
    const NONCE_ACTION = 'zrcpt_nonce';

    /**
     * Revision of the receipt sanitizer. A stored page is marked "<rev>:<sha256 of the
     * page>" once it has been through ZRCPT_Sanitize; a page without the current mark is
     * sanitized again before it is shown for review, approved or served.
     */
    const SANITIZE_REV  = '2';
    const SANITIZE_META = '_zrcpt_sanitized';

    /** This app's id on the platform (ZRCPT_APP_ID, and 'id' in the app's config). */
    const APP_ID = 'receipts';

    /**
     * May this person use Receipts? The platform's own answer (ZDZ_Plugin_API::user_can_access_app()), so
     * per-person grants, Safe Mode, and Privacy View count here exactly as on the dashboard. It is asked of
     * the person who is really signed in, not of one an administrator is viewing as. Without the theme,
     * administrators only.
     */
    public static function user_can_access( ?int $user_id = null ): bool {
        $user_id = $user_id ?? get_current_user_id();
        if ( ! $user_id ) {
            return false;
        }
        $app_id = apply_filters( 'zrcpt_app_id', self::APP_ID );
        if ( is_callable( [ 'ZDZ_Plugin_API', 'user_can_access_app' ] ) ) {
            return (bool) ZDZ_Plugin_API::user_can_access_app( (int) $user_id, (string) $app_id );
        }
        return user_can( (int) $user_id, 'manage_options' );
    }

    /**
     * May this person open, approve, send, or change this receipt? Only the one who made it (the
     * _created_by meta) and administrators: a receipt shows a customer's details. One with no maker
     * on record is for administrators only.
     */
    public static function current_user_can_manage_receipt( int $post_id ): bool {
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }
        $owner = (int) get_post_meta( $post_id, '_created_by', true );
        if ( $owner <= 0 ) {
            return false;
        }
        return $owner === get_current_user_id();
    }

    /* =====================================================================
       SECRET SHARE LINKS (capability-URL word tokens): a link made of random
       words is the capability; it is minted by the Core share-link primitive.
       ===================================================================== */

    /**
     * The words a private link is made of (EFF short wordlist, 1288 words, CC-BY): short, easy to
     * read aloud and to type. Loaded once; anything that is not such a word is left out.
     * @return string[]
     */
    public static function share_wordlist(): array {
        if ( null === self::$share_wordlist ) {
            $file = dirname( __DIR__ ) . '/data/share-wordlist.php'; // the app's data folder, beside includes/
            $list = is_readable( $file ) ? ( require $file ) : [];
            $list = array_values( array_filter( (array) $list, static function ( $w ) {
                return is_string( $w ) && preg_match( '/^[a-z]{3,6}$/', $w );
            } ) );
            self::$share_wordlist = $list;
        }
        return self::$share_wordlist;
    }

    /**
     * A new link token: random words joined by hyphens. Four words of about 1288 are some 41 bits, too
     * many to guess against a rate-limited address, and still easy to read aloud. '' when the list is
     * too short to be safe: the caller then publishes nothing.
     */
    public static function generate_share_token( int $words = 4 ): string {
        $words = max( 4, $words );
        $list  = self::share_wordlist();
        // The platform's own draw, which refuses a list under 1000 words. The one below is for a site
        // whose theme is not active.
        if ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'mint_words' ) ) {
            return ZDZ_Share_Link::mint_words( $list, $words );
        }
        $n = count( $list );
        if ( $n < 1000 ) {
            return '';
        }
        $picked = [];
        for ( $i = 0; $i < $words; $i++ ) {
            $picked[] = $list[ random_int( 0, $n - 1 ) ];
        }
        return implode( '-', $picked );
    }

    /** A token as it came in, made ready for the lookup (ZDZ_Share_Link::normalize()). */
    public static function normalize_share_token( string $t ): string {
        if ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'normalize' ) ) {
            return ZDZ_Share_Link::normalize( $t );
        }
        $t = strtolower( trim( $t ) );
        $t = preg_replace( '/[\s_]+/', '-', $t );
        $t = preg_replace( '/[^a-z-]/', '', (string) $t );
        $t = preg_replace( '/-+/', '-', (string) $t );
        return trim( (string) $t, '-' );
    }

    /** After how many days a receipt's link stops working. 0 (the default): never, so a link a customer
     *  passed on keeps working. ZDZ_Share_Link::ttl_days( 'receipt' ) reads the Business Profile. */
    public static function share_ttl_days(): int {
        if ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'ttl_days' ) ) {
            return (int) ZDZ_Share_Link::ttl_days( 'receipt' );
        }
        return 0;
    }

    /** Write when a NEW link expires (0 = never). Written once, as the link is made: changing the
     *  setting later never moves the date of a link somebody already has. */
    private static function stamp_share_expiry( int $post_id ): void {
        $ttl = self::share_ttl_days();
        $expires_at = ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'expires_at_for' ) )
            ? (int) ZDZ_Share_Link::expires_at_for( $ttl )
            : 0;
        update_post_meta( (int) $post_id, '_share_expires_at', $expires_at );
    }

    /** Ensure a receipt has a share token; mint once and reuse across regenerates
     *  so a customer's link stays stable. Returns the token, or '' on failure. */
    public static function ensure_share_token( int $post_id ): string {
        $existing = (string) get_post_meta( $post_id, '_share_token', true );
        if ( $existing !== '' ) {
            return $existing;
        }
        // Never a token another receipt already has.
        $token = '';
        for ( $try = 0; $try < 5; $try++ ) {
            $candidate = self::generate_share_token();
            if ( $candidate === '' ) {
                return ''; // the word list is too short: publish nothing
            }
            if ( self::receipt_id_for_token( $candidate, true ) === 0 ) { // unique across real and test receipts
                $token = $candidate;
                break;
            }
        }
        if ( $token === '' ) {
            return '';
        }
        update_post_meta( $post_id, '_share_token', $token );
        self::stamp_share_expiry( $post_id );
        return $token;
    }

    /**
     * Give a receipt a new link. The one it had stops working at once.
     *
     * @return string the new token, or '' when none could be made
     */
    public static function regenerate_share_token( int $post_id ): string {
        $token = '';
        for ( $try = 0; $try < 6; $try++ ) {
            $candidate = self::generate_share_token();
            if ( $candidate === '' ) {
                return ''; // the word list is too short
            }
            $owner = self::receipt_id_for_token( $candidate, true ); // unique across real and test receipts
            if ( $owner === 0 || $owner === (int) $post_id ) {
                $token = $candidate;
                break;
            }
        }
        if ( $token === '' ) {
            return '';
        }
        update_post_meta( (int) $post_id, '_share_token', $token );
        self::stamp_share_expiry( (int) $post_id );
        return $token;
    }

    /** A receipt's private link: https://site/receipt/<token>/. It says nothing about the customer. */
    public static function receipt_share_url( int $post_id ): string {
        $token = self::ensure_share_token( $post_id );
        if ( $token === '' ) {
            return '';
        }
        return home_url( '/receipt/' . $token . '/' );
    }

    /**
     * Resolve a receipt id from a token, constant-time. 0 on any miss. $with_tests also finds a test receipt: only the
     * receipt's own page, its photos and the check that a new link is free ask for that. Everything else sees real
     * receipts only.
     */
    public static function receipt_id_for_token( string $incoming, bool $with_tests = false ): int {
        $token = self::normalize_share_token( $incoming );
        if ( $token === '' || strpos( $token, '-' ) === false ) {
            return 0; // a real token is >= 2 hyphen-joined words
        }
        $q = new WP_Query( [
            'post_type'      => $with_tests ? [ self::POST_TYPE, self::TEST_POST_TYPE ] : self::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'no_found_rows'  => true,
            'fields'         => 'ids',
            'meta_query'     => [ [ 'key' => '_share_token', 'value' => $token ] ],
        ] );
        if ( empty( $q->posts ) ) {
            return 0;
        }
        $post_id = (int) $q->posts[0];
        $stored  = (string) get_post_meta( $post_id, '_share_token', true );
        if ( ! hash_equals( $stored, $token ) ) {
            return 0;
        }
        return $post_id;
    }

    /** Is this post one of the test receipts (ZRCPT_Privacy_View)? */
    public static function is_test_receipt( int $post_id ): bool {
        return $post_id > 0 && self::TEST_POST_TYPE === (string) get_post_type( $post_id );
    }

    /**
     * The test receipt a link names, or 0. It reads the database itself: the platform's gate asks before WordPress has
     * registered any post type.
     */
    public static function test_id_for_token( string $incoming ): int {
        global $wpdb;
        $token = self::normalize_share_token( $incoming );
        if ( $token === '' || strpos( $token, '-' ) === false || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return 0;
        }
        $id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_share_token' WHERE p.post_type = %s AND p.post_status = 'publish' AND m.meta_value = %s ORDER BY p.ID LIMIT 1",
            self::TEST_POST_TYPE,
            $token
        ) );
        return $id > 0 && hash_equals( (string) get_post_meta( $id, '_share_token', true ), $token ) ? $id : 0;
    }

    /**
     * On the team's own screens (History, Manage Receipts, Review & Approve) get_permalink() of a receipt is its private
     * link. WordPress asks for a post's address on pages of its own that anybody may open too (trackback, the feed of
     * comments): there, and for whoever may not be told, its plain address stays (?post_type=&p=), which holds the number
     * that was asked and opens nothing, and no link is made for a receipt that has none.
     *
     * What this app writes or sends asks link_to_send(), and the customer's page, photos, and PDF receipt_share_url():
     * neither hangs on who is signed in. get_permalink() has no place there.
     */
    public function filter_receipt_permalink( $url, $post ) {
        if ( is_object( $post ) && isset( $post->post_type ) && in_array( $post->post_type, [ self::POST_TYPE, self::TEST_POST_TYPE ], true ) ) {
            if ( self::$saving || ! self::may_be_told_link( (int) $post->ID ) ) {
                return $url;
            }
            $token_url = self::receipt_share_url( (int) $post->ID );
            if ( $token_url !== '' ) {
                return $token_url;
            }
        }
        return $url;
    }

    /**
     * WordPress writes a post's address down once, when the post is made (its "guid"), and prints it in the feed of its
     * comments. A receipt that was made before save_without_link() has its private link there: the same rule for it.
     */
    public function filter_receipt_guid( $guid, $id = 0 ) {
        $type = $id ? (string) get_post_type( (int) $id ) : '';
        if ( in_array( $type, [ self::POST_TYPE, self::TEST_POST_TYPE ], true ) && ! self::may_be_told_link( (int) $id ) ) {
            return home_url( '/?post_type=' . $type . '&p=' . (int) $id );
        }
        return $guid;
    }

    /**
     * Who may be told a receipt's private link: somebody signed in who has this app, and the site's own work (WordPress'
     * cron, the command line). An account in Privacy View only that of a receipt it may open, also when a job runs for it.
     */
    private static function may_be_told_link( int $post_id ): bool {
        $in = is_user_logged_in();
        if ( $in && ZRCPT_Privacy_View::on() ) {
            return ZRCPT_Privacy_View::may_open( $post_id, (int) get_current_user_id() );
        }
        if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            return true;
        }
        return $in && ( current_user_can( 'manage_options' ) || self::user_can_access() );
    }

    /** A receipt's private link for what this app itself writes or sends: the invoice's line, the customer's email, the office's. */
    private static function link_to_send( int $post_id ): string {
        return self::receipt_share_url( $post_id ) ?: (string) get_permalink( $post_id );
    }

    /**
     * Save a receipt's post without telling its private link to anything that listens: WordPress would write it into the
     * post's guid, and a page cache asks for the address of every post that is saved, to fetch and keep the page.
     *
     * @return int|\WP_Error
     */
    private static function save_without_link( array $post ) {
        self::$saving = true;
        try {
            return empty( $post['ID'] ) ? wp_insert_post( $post, true ) : wp_update_post( $post, true );
        } finally {
            self::$saving = false;
        }
    }

    /** No receipt in an XML sitemap. */
    public function exclude_from_sitemaps( $post_types ) {
        unset( $post_types[ self::POST_TYPE ], $post_types[ self::TEST_POST_TYPE ] );
        return $post_types;
    }

    /** The ONLY front-end route to a receipt: /receipt/<its token>/. */
    public function add_share_rewrite() {
        add_rewrite_rule(
            '^receipt/([^/]+)/?$',
            'index.php?zrcpt_receipt_path=$matches[1]',
            'top'
        );
    }
    public function add_share_query_var( $vars ) {
        $vars[] = 'zrcpt_receipt_path';
        return $vars;
    }

    /** At most this many receipt pages a minute for one address (against guessing links). When the
     *  address cannot be told, the page opens. */
    private function share_rate_ok(): bool {
        $limit = (int) apply_filters( 'zrcpt_share_rate_limit', 30 );
        if ( $limit <= 0 ) {
            return true;
        }
        // The platform's counter, under this app's own name; the one below is for a site whose theme is
        // not active.
        if ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'rate_ok' ) ) {
            return ZDZ_Share_Link::rate_ok( 'receipt', $limit, MINUTE_IN_SECONDS );
        }
        $ip = $this->client_ip();
        if ( $ip === '' ) {
            return true;
        }
        $key  = 'zrcpt_rl_' . md5( $ip );
        $hits = (int) get_transient( $key );
        if ( $hits >= $limit ) {
            return false;
        }
        set_transient( $key, $hits + 1, MINUTE_IN_SECONDS );
        return true;
    }

    /** "Not found", the same whether or not such a receipt exists (ZDZ_Share_Link::not_found(), or the
     *  same by hand when the theme is not active). */
    private function receipt_404() {
        if ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'not_found' ) ) {
            nocache_headers();
            ZDZ_Share_Link::not_found();
        }
        status_header( 404 );
        nocache_headers();
        header( 'X-Robots-Tag: noindex', true );
        global $wp_query;
        if ( isset( $wp_query ) && is_object( $wp_query ) ) {
            $wp_query->set_404();
        }
        $tpl = get_query_template( '404' );
        if ( $tpl ) {
            include $tpl;
        }
        exit;
    }

    private function __construct() {
        // Custom Post Type
        add_action( 'init', [ $this, 'register_post_type' ] );

        // Admin
        add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );

        // Admin list columns
        add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', [ $this, 'receipt_columns' ] );
        add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', [ $this, 'receipt_column_content' ], 10, 2 );

        // "Regenerate link" in the list of receipts
        add_filter( 'post_row_actions', [ $this, 'receipt_row_actions' ], 10, 2 );
        add_action( 'admin_post_zrcpt_regenerate_link', [ $this, 'handle_regenerate_link' ] );
        add_action( 'admin_notices', [ $this, 'regenerate_link_notice' ] );

        // Manage Receipts and the deletion requests. For administrators:
        add_action( 'admin_post_zrcpt_admin_trash_receipt',   [ $this, 'handle_admin_trash_receipt' ] );
        add_action( 'admin_post_zrcpt_admin_restore_receipt', [ $this, 'handle_admin_restore_receipt' ] );
        add_action( 'admin_post_zrcpt_admin_delete_forever',  [ $this, 'handle_admin_delete_forever' ] );
        add_action( 'admin_post_zrcpt_admin_decline_delreq',  [ $this, 'handle_admin_decline_delreq' ] );
        add_action( 'admin_post_zrcpt_admin_sync_fb_link',    [ $this, 'handle_admin_sync_fb_link' ] );
        // From the widget:
        add_action( 'wp_ajax_zrcpt_request_deletion',      [ $this, 'ajax_request_deletion' ] );
        add_action( 'wp_ajax_zrcpt_cancel_delete_request', [ $this, 'ajax_cancel_delete_request' ] );
        add_action( 'wp_ajax_zrcpt_admin_delete_receipt',  [ $this, 'ajax_admin_delete_receipt' ] );

        // Allow HEIC uploads
        add_filter( 'upload_mimes', [ $this, 'allow_heic_mimes' ] );
        add_filter( 'zdz_team_file_ids', [ __CLASS__, 'team_files' ], 10, 2 ); // a receipt's photos and its invoice picture are the team's own files

        // The receipt's own page, before the theme's sign-in page would answer for it.
        add_action( 'template_redirect', [ $this, 'receipt_template' ], 1 );

        // Renew the links' rewrite rules when the app's version changes.
        add_action( 'admin_init', [ $this, 'maybe_flush_rewrite_rules' ] );

        // The private links.
        add_action( 'init', [ $this, 'add_share_rewrite' ] );
        add_action( 'init', [ $this, 'maybe_set_approval_cutoff' ], 0 );
        add_action( 'init', [ $this, 'maybe_flush_rewrite_rules' ], 99 ); // also when the first visit after an update is a customer's
        add_filter( 'query_vars', [ $this, 'add_share_query_var' ] );
        add_filter( 'post_type_link', [ $this, 'filter_receipt_permalink' ], 10, 2 );
        add_filter( 'get_the_guid', [ $this, 'filter_receipt_guid' ], 10, 2 );
        add_filter( 'wp_sitemaps_post_types', [ $this, 'exclude_from_sitemaps' ] );

        // A receipt in the trash leaves no kept PDF file behind.
        foreach ( [ 'wp_trash_post', 'before_delete_post' ] as $gone ) {
            add_action( $gone, static function ( $id ) {
                if ( in_array( get_post_type( (int) $id ), [ self::POST_TYPE, self::TEST_POST_TYPE ], true ) ) {
                    ZRCPT_Receipt_File::forget( (int) $id );
                }
            } );
        }

        // Shortcode
        add_shortcode( 'zrcpt_receipt_gen', [ $this, 'render_shortcode' ] );

        // AJAX — photo upload
        add_action( 'wp_ajax_zrcpt_upload_photo', [ $this, 'ajax_upload_photo' ] );

        // AJAX — generate receipt
        add_action( 'wp_ajax_zrcpt_generate', [ $this, 'ajax_generate' ] );

        // The lookup of the form page, and the settings page's connection checks.
        add_action( 'wp_ajax_zrcpt_lookup',                 [ $this, 'ajax_lookup' ] );
        add_action( 'wp_ajax_zrcpt_pull_nutshell_install',  [ $this, 'ajax_pull_nutshell_install' ] );
        add_action( 'wp_ajax_zrcpt_test_fb',                [ $this, 'ajax_test_fb' ] );
        add_action( 'wp_ajax_zrcpt_test_ns',                [ $this, 'ajax_test_ns' ] );

        // The widget's lookup.
        add_action( 'wp_ajax_zrcpt_smart_lookup', [ $this, 'ajax_smart_lookup' ] );

        // The person's own photos in the shared media library, as sets.
        add_action( 'wp_ajax_zrcpt_match_media', [ $this, 'ajax_match_media' ] );

        // Review & Approve: one receipt's page and state; the approval (who, when, and a hash of the page
        // they saw); the email to the customer, only once approved.
        add_action( 'wp_ajax_zrcpt_receipt_detail',  [ $this, 'ajax_receipt_detail' ] );
        add_action( 'wp_ajax_zrcpt_approve_receipt', [ $this, 'ajax_approve_receipt' ] );
        add_action( 'wp_ajax_zrcpt_send_receipt',    [ $this, 'ajax_send_receipt' ] );
        add_action( 'wp_ajax_zrcpt_remove_photos',   [ $this, 'ajax_remove_photos' ] );
        add_action( 'wp_ajax_zrcpt_reorder_photos',  [ $this, 'ajax_reorder_photos' ] );

        $this->forget_gateway_settings();
    }

    /**
     * A site that had 1.x may still keep an Ai key and a bot's name in this app's settings, in plain text. Nothing reads
     * them: both are removed, once.
     */
    private function forget_gateway_settings() {
        $opts = get_option( self::OPTION_KEY, [] );
        if ( ! is_array( $opts ) || ( ! array_key_exists( 'api_key', $opts ) && ! array_key_exists( 'bot_name', $opts ) ) ) {
            return;
        }
        unset( $opts['api_key'], $opts['bot_name'] );
        update_option( self::OPTION_KEY, $opts );
    }

    /* =====================================================================
       CUSTOM POST TYPE
       ===================================================================== */

    public function register_post_type() {
        register_post_type( self::POST_TYPE, [
            'labels' => [
                'name'               => __( 'Receipts', 'zorderz' ),
                'singular_name'      => __( 'Receipt', 'zorderz' ),
                'add_new_item'       => __( 'Add New Receipt', 'zorderz' ),
                'edit_item'          => __( 'Edit Receipt', 'zorderz' ),
                'view_item'          => __( 'View Receipt', 'zorderz' ),
                'all_items'          => __( 'All Receipts', 'zorderz' ),
                'search_items'       => __( 'Search Receipts', 'zorderz' ),
                'not_found'          => __( 'No receipts found.', 'zorderz' ),
                'not_found_in_trash' => __( 'No receipts found in Trash.', 'zorderz' ),
            ],
            // Not public: a receipt opens by its private link only (add_share_rewrite()), never by its
            // id, its name, or REST. show_ui is for wp-admin, where the list asks for edit_pages.
            'public'              => false,
            'show_ui'             => true,
            'show_in_menu'        => true,
            'menu_icon'           => 'dashicons-media-document',
            'menu_position'       => 25,
            'supports'            => [ 'title' ],
            'has_archive'         => false,
            'exclude_from_search' => true,
            'publicly_queryable'  => false,
            'show_in_rest'        => false,
            'capability_type'     => 'page',
            'rewrite'             => false,
            'query_var'           => false,
            'show_in_nav_menus'   => false,
        ] );

        // The test receipts (ZRCPT_Privacy_View): no admin screen, no page of their own, no REST, no export. One is
        // reached only through that class and its own /receipt/<token>/ link.
        register_post_type( self::TEST_POST_TYPE, [
            'labels'              => [ 'name' => __( 'Test receipts', 'zorderz' ), 'singular_name' => __( 'Test receipt', 'zorderz' ) ],
            'public'              => false,
            'show_ui'             => false,
            'show_in_menu'        => false,
            'show_in_admin_bar'   => false,
            'show_in_nav_menus'   => false,
            'supports'            => [ 'title' ],
            'has_archive'         => false,
            'exclude_from_search' => true,
            'publicly_queryable'  => false,
            'show_in_rest'        => false,
            'capability_type'     => 'page',
            'rewrite'             => false,
            'query_var'           => false,
            'can_export'          => false,
            'delete_with_user'    => true, // the account's own: they go with it
        ] );
    }

    /* =====================================================================
       ADMIN — SETTINGS & LIST COLUMNS
       ===================================================================== */

    public function add_admin_menu() {
        if ( ZRCPT_Privacy_View::on() ) {
            return; // for an account in Privacy View no page of Receipts exists, in any spelling
        }
        // Manage Receipts, with the number of open deletion requests beside its name.
        $pending = $this->pending_delete_request_count();
        $bubble  = $pending > 0
            ? ' <span class="awaiting-mod count-' . $pending . '"><span class="pending-count">' . $pending . '</span></span>'
            : '';
        add_submenu_page(
            'edit.php?post_type=' . self::POST_TYPE,
            'Manage Receipts',
            'Manage Receipts' . $bubble,
            'manage_options',
            'zorderz-manage',
            [ $this, 'render_manage_page' ]
        );

        add_submenu_page(
            'edit.php?post_type=' . self::POST_TYPE,
            'Receipt Settings',
            'Settings',
            'manage_options',
            'zrcpt-settings',
            [ $this, 'render_settings_page' ]
        );

        // The form as a page of its own ('read': the page itself asks who may use Receipts). It has no menu entry: an
        // empty parent, because a null one makes PHP 8.1+ log a deprecation notice on every admin page.
        $hook = add_submenu_page(
            '',
            __( 'Generate Receipt', 'zorderz' ),
            __( 'Generate Receipt', 'zorderz' ),
            'read',
            'zrcpt-dashboard',
            [ $this, 'render_dashboard_page' ]
        );
        // A hidden page has no menu entry for WordPress to take its title from: give it one.
        if ( $hook ) {
            add_action( 'load-' . $hook, function () {
                global $title;
                $title = __( 'Generate Receipt', 'zorderz' );
            } );
        }
    }

    public function receipt_columns( $columns ) {
        $new = [];
        $new['cb']           = $columns['cb'];
        $new['title']        = 'Title';
        $new['zrcpt_address'] = 'Address';
        $new['zrcpt_date']    = 'Date of the work';
        $new['zrcpt_slug']    = 'URL Slug';
        $new['date']         = 'Created';
        return $new;
    }

    public function receipt_column_content( $column, $post_id ) {
        switch ( $column ) {
            case 'zrcpt_address':
                echo esc_html( get_post_meta( $post_id, '_address_short', true ) );
                break;
            case 'zrcpt_date':
                echo esc_html( get_post_meta( $post_id, '_install_date', true ) );
                break;
            case 'zrcpt_slug':
                $slug = get_post_meta( $post_id, '_vanity_slug', true );
                if ( $slug ) {
                    $link = get_permalink( $post_id );
                    echo '<a href="' . esc_url( $link ) . '" target="_blank"><code>' . esc_html( $slug ) . '</code></a>';
                }
                break;
        }
    }

    /**
     * "Regenerate link" in the list of receipts: a link that got into the wrong hands stops working.
     */
    public function receipt_row_actions( $actions, $post ) {
        if ( ! ( $post instanceof \WP_Post ) || $post->post_type !== self::POST_TYPE ) {
            return $actions;
        }
        if ( ! self::user_can_access() || ! self::current_user_can_manage_receipt( (int) $post->ID ) ) {
            return $actions;
        }
        $url = wp_nonce_url(
            admin_url( 'admin-post.php?action=zrcpt_regenerate_link&post=' . (int) $post->ID ),
            'zrcpt_regenerate_link_' . (int) $post->ID
        );
        $actions['zrcpt_regenerate_link'] = sprintf(
            '<a href="%s" onclick="return confirm(&quot;Regenerate this secret link? The current link stops working immediately.&quot;);">Regenerate link</a>',
            esc_url( $url )
        );
        return $actions;
    }

    /**
     * Gives the receipt a new link and goes back to the list.
     */
    public function handle_regenerate_link() {
        $post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
        if ( ! $post_id || ! check_admin_referer( 'zrcpt_regenerate_link_' . $post_id ) ) {
            wp_die( 'Invalid request.' );
        }
        if ( ! self::user_can_access() || ! self::current_user_can_manage_receipt( $post_id ) ) {
            wp_die( 'You are not allowed to do that.' );
        }
        $post = get_post( $post_id );
        if ( ! $post || $post->post_type !== self::POST_TYPE ) {
            wp_die( 'Receipt not found.' );
        }
        $new    = self::regenerate_share_token( $post_id );
        $status = ( $new !== '' ) ? 'zrcpt_link_ok' : 'zrcpt_link_err';
        // The line on the invoice must follow, or it keeps pointing at the link that stopped working.
        if ( $new !== '' ) {
            try { $this->fb_sync_receipt_link( $post_id ); } catch ( \Throwable $e ) {
                error_log( 'ZRCPT FB SYNC: post-revoke sync failed for post ' . $post_id . ': ' . $e->getMessage() );
            }
        }
        wp_safe_redirect( add_query_arg(
            [ 'post_type' => self::POST_TYPE, $status => 1 ],
            admin_url( 'edit.php' )
        ) );
        exit;
    }

    /** Confirmation notice after a link regenerate. */
    public function regenerate_link_notice() {
        if ( ! empty( $_GET['zrcpt_link_ok'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>Receipt secret link regenerated: the old link no longer works.</p></div>';
        } elseif ( ! empty( $_GET['zrcpt_link_err'] ) ) {
            echo '<div class="notice notice-error is-dismissible"><p>Could not regenerate the receipt link. Check the share word-list.</p></div>';
        }
    }

    public function register_settings() {
        register_setting( self::OPTION_GROUP, self::OPTION_KEY, [
            'sanitize_callback' => [ $this, 'sanitize_options' ],
            'default'           => self::defaults(),
        ] );

        register_setting( self::OPTION_GROUP, ZRCPT_Privacy_View::MODE_OPTION, [
            'type'              => 'string',
            'sanitize_callback' => static function ( $v ) { return 'test' === $v ? 'test' : 'off'; },
            'default'           => 'off',
        ] );

        add_settings_section( 'zrcpt_api', __( 'How receipts are made', 'zorderz' ), function () {
            echo '<p>' . esc_html__( 'A receipt is built on this site from the invoice you look up: no Ai is needed. An invoice uploaded as a picture or a PDF is read by the Ai first (its models and budget: Zorderz → Ai usage).', 'zorderz' ) . '</p>'
                . '<p>' . esc_html__( 'Reading an uploaded invoice:', 'zorderz' ) . ' <strong>' . esc_html( ZRCPT_Invoice_Reader::ready_label() ) . '</strong></p>';
        }, 'zrcpt-settings' );

        add_settings_field( 'list_lines', __( 'What was done', 'zorderz' ), function () {
            echo '<label><input type="checkbox" name="' . esc_attr( self::OPTION_KEY ) . '[list_lines]" value="1" ' . checked( ! empty( self::get_options()['list_lines'] ), true, false ) . ' /> '
                . esc_html__( 'List what the invoice\'s lines are called on the receipt', 'zorderz' ) . '</label>'
                . '<p class="description">' . esc_html__( 'Names only: never a price, a discount, a phone number or an access code.', 'zorderz' ) . '</p>';
        }, 'zrcpt-settings', 'zrcpt_api' );

        add_settings_field( 'reader_any_provider', __( 'Who may read an uploaded invoice', 'zorderz' ), function () {
            echo '<label><input type="checkbox" name="' . esc_attr( self::OPTION_KEY ) . '[reader_any_provider]" value="1" ' . checked( ! empty( self::get_options()['reader_any_provider'] ), true, false ) . ' /> '
                . esc_html__( 'Use whichever Ai provider is set for documents', 'zorderz' ) . '</label>'
                . '<p class="description">' . esc_html__( 'An invoice picture shows your customer\'s address and cannot be coded. Leave this off to send it only to the site\'s primary Ai model, on the site\'s own key.', 'zorderz' ) . '</p>';
        }, 'zrcpt-settings', 'zrcpt_api' );

        add_settings_field( 'photo_days', __( 'Photos to choose from', 'zorderz' ), function () {
            $box = '<input type="number" name="' . esc_attr( self::OPTION_KEY ) . '[photo_days]" value="' . (int) self::get_options()['photo_days'] . '" min="1" max="' . (int) ZRCPT_Media::MAX_LOOKBACK . '" step="1" class="small-text" />';
            /* translators: %s: a box with a number */
            echo '<label>' . sprintf( esc_html__( 'Those of the last %s days', 'zorderz' ), $box ) . '</label>' // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
                . '<p class="description">' . esc_html__( 'A business that finishes work long after it was started looks back further.', 'zorderz' ) . '</p>';
        }, 'zrcpt-settings', 'zrcpt_api' );

        add_settings_field( 'without_photos', __( 'Receipts without photos', 'zorderz' ), function () {
            echo '<label><input type="checkbox" name="' . esc_attr( self::OPTION_KEY ) . '[without_photos]" value="1" ' . checked( ! empty( self::get_options()['without_photos'] ), true, false ) . ' /> '
                . esc_html__( 'A receipt may be made without a photo', 'zorderz' ) . '</label>'
                . '<p class="description">' . esc_html__( 'For work that nobody photographs, such as inside a customer\'s home. Whoever makes the receipt ticks a box for it each time, and the receipt says that it has no photos of the finished work.', 'zorderz' ) . '</p>';
        }, 'zrcpt-settings', 'zrcpt_api' );

        add_settings_field( 'photo_route', __( 'Photos on a receipt\'s page', 'zorderz' ), function () {
            $words = [
                'camera' => __( 'Photos the team stored load through the receipt\'s own link', 'zorderz' ),
                'all'    => __( 'Every photo loads through the receipt\'s own link', 'zorderz' ),
                'off'    => __( 'Every photo loads by its own file address', 'zorderz' ),
            ];
            echo '<select name="' . esc_attr( self::OPTION_KEY ) . '[photo_route]">';
            foreach ( $words as $k => $w ) {
                echo '<option value="' . esc_attr( $k ) . '" ' . selected( ZRCPT_Photo_Route::mode(), $k, false ) . '>' . esc_html( $w ) . '</option>';
            }
            echo '</select><p class="description">' . esc_html__( 'Through its own link, a receipt shows its photos even when your host refuses direct file addresses, and a link opens only the photos of its own receipt.', 'zorderz' ) . ( ZRCPT_Own_Files::door_on() ? ' <strong>' . esc_html__( 'Your server sends the addresses of stored files to Zorderz now (Zorderz → Settings, Who opens a stored file), so every photo of a receipt goes by its own link, whatever is chosen here.', 'zorderz' ) . '</strong>' : '' ) . '</p>';
        }, 'zrcpt-settings', 'zrcpt_api' );

        add_settings_field( 'cdn_base_url', 'Image CDN base URL', function () {
            $val = esc_attr( self::get_options()['cdn_base_url'] );
            echo "<input type='text' name='" . self::OPTION_KEY . "[cdn_base_url]' value='{$val}' class='regular-text' placeholder='https://cdn.example.com' />";
            echo "<p class='description'>Optional. If your site serves images through a CDN, enter its base URL and receipt photo URLs will be rewritten onto it. "
               . "Prefer setting this in Business Profile → Web (asset CDN host), which this field falls back to. "
               . "Leave blank to serve images from your site domain.</p>";
        }, 'zrcpt-settings', 'zrcpt_api' );

        add_settings_field( 'privacy_view', __( 'Test receipts in Privacy View', 'zorderz' ), function () {
            $words = [
                'off'  => __( 'Closed: an account in Privacy View has none of Receipts', 'zorderz' ),
                'test' => __( 'Open: it may make test receipts from a test Project', 'zorderz' ),
            ];
            echo '<select name="' . esc_attr( ZRCPT_Privacy_View::MODE_OPTION ) . '">';
            foreach ( $words as $k => $w ) {
                echo '<option value="' . esc_attr( $k ) . '" ' . selected( ZRCPT_Privacy_View::open() ? 'test' : 'off', $k, false ) . '>' . esc_html( $w ) . '</option>';
            }
            /* translators: %s: the words every test customer's name starts with */
            echo '</select><p class="description">' . esc_html( sprintf( __( 'A test Project is one whose customer is called "%s …". Its receipts are marked TEST, are kept apart from your customers\' receipts, are never counted, and can be sent only to the administrator the account may message.', 'zorderz' ), ZRCPT_Privacy_View::test_mark() ) ) . '</p>';
        }, 'zrcpt-settings', 'zrcpt_api' );
    }

    /**
     * Clean these settings before they are stored. WordPress asks this for every write in wp-admin: the settings page's own
     * form (it sends `form`), where a box that is not ticked is missing and means no, and a write by code, such as an
     * Identity Pack's, where a missing setting is one that nobody has chosen and stays missing.
     */
    public function sanitize_options( $input ) {
        $input = is_array( $input ) ? $input : [];
        $form  = isset( $input['form'] );
        $out   = [];
        if ( $form || isset( $input['cdn_base_url'] ) ) {
            $cdn = trim( (string) ( $input['cdn_base_url'] ?? '' ) );
            // Strip trailing slashes and ensure https://
            if ( $cdn ) {
                $cdn = rtrim( $cdn, '/' );
                if ( strpos( $cdn, '://' ) === false ) {
                    $cdn = 'https://' . $cdn;
                }
            }
            $out['cdn_base_url'] = esc_url_raw( $cdn );
        }
        foreach ( [ 'list_lines', 'reader_any_provider', 'without_photos' ] as $key ) {
            if ( $form || isset( $input[ $key ] ) ) {
                $out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
            }
        }
        if ( $form || isset( $input['photo_route'] ) ) {
            $out['photo_route'] = in_array( $input['photo_route'] ?? '', ZRCPT_Photo_Route::MODES, true ) ? $input['photo_route'] : 'camera';
        }
        if ( ZRCPT_Media::days_ok( $input['photo_days'] ?? '' ) ) {
            $out['photo_days'] = (int) $input['photo_days'];
        } elseif ( $form ) {
            $out['photo_days'] = (int) self::get_options()['photo_days']; // as it was
            /* translators: 1: the smallest number of days, 2: the largest */
            add_settings_error( self::OPTION_KEY, 'photo_days', sprintf( __( 'The number of days was not changed: it is a whole number from %1$d to %2$d.', 'zorderz' ), 1, ZRCPT_Media::MAX_LOOKBACK ) );
        }
        // The item receipts are for has no field here (a filter or a pack sets it): the form keeps it.
        $from = $form ? get_option( self::OPTION_KEY, [] ) : $input;
        if ( is_array( $from ) && isset( $from['item_tag'] ) && is_string( $from['item_tag'] ) ) {
            $out['item_tag'] = sanitize_text_field( $from['item_tag'] );
        }
        return $out;
    }

    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        // (That customer links need "Post name" permalinks is said on every screen by the theme: zdz_plain_links_notice().)
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Receipt settings', 'zorderz' ); ?></h1>
            <p><a class="button" href="<?php echo esc_url( ZRCPT_Words_Page::url() ); ?>"><?php esc_html_e( 'Your words and material cards', 'zorderz' ); ?></a></p>
            <?php settings_errors(); // "Settings saved.", or why something was not ?>
            <form method="post" action="options.php">
                <input type="hidden" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[form]" value="1" />
                <?php settings_fields( self::OPTION_GROUP ); do_settings_sections( 'zrcpt-settings' ); submit_button(); ?>
            </form>
            <hr />
            <p>Place <code>[zrcpt_receipt_gen]</code> on any page to show the form.</p>

            <hr />

            <h2>Credentials &amp; Connection Status</h2>
            <p>
                The lookup uses the billing and CRM connections of this site. They are set up once,
                in Zorderz &rarr; Credentials.
            </p>
            <p>
                <strong>Billing connection:</strong>
                <?php if ( ( class_exists( 'ZDZ_Core_Settings' ) && ( new ZRCPT_FreshBooks() )->is_ready() ) ) : ?>
                    <span style="color:#0a7a3a;font-weight:600;">✓ Connected: the lookup works</span>
                <?php else : ?>
                    <span style="color:#b32d2e;font-weight:600;">✗ Not set up: connect the billing system in Zorderz &rarr; Credentials to use the lookup</span>
                <?php endif; ?>
            </p>

            <p>
                <strong>Photo library:</strong>
                <?php if ( class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'get_user_media' ) ) : ?>
                    <span style="color:#0a7a3a;font-weight:600;">✓ Available: people can use the photos they already took in the app</span>
                <?php else : ?>
                    <span style="color:#b32d2e;font-weight:600;">✗ Not available: it needs the Zorderz theme. Photos can still be uploaded for each receipt.</span>
                <?php endif; ?>
                <br />
                <span class="description">
                    For a job somebody looked up, the app offers the photos that person took in the
                    last months, as sets: one set for each visit or upload, the newest first. The date
                    of the work is filled in from the photos and can be changed.
                </span>
            </p>

            <p>
                <button type="button" class="button button-primary" id="zrcpt-test-fb-btn">Test the billing connection</button>
                <button type="button" class="button button-primary" id="zrcpt-test-ns-btn">Test the CRM connection</button>
            </p>

            <div id="zrcpt-test-results" style="margin-top:1em;"></div>

            <style>
                .zrcpt-test-block { background:#fff; border:1px solid #ccd0d4; padding:12px 16px; margin-top:8px; border-radius:4px; font-family:-apple-system,BlinkMacSystemFont,sans-serif; }
                .zrcpt-test-block h4 { margin:0 0 8px 0; font-size:14px; }
                .zrcpt-test-block ul { margin:4px 0 0 0; padding-left:20px; }
                .zrcpt-test-block li { margin:2px 0; font-size:13px; }
                .zrcpt-test-ok { color:#0a7a3a; font-weight:600; }
                .zrcpt-test-fail { color:#b32d2e; font-weight:600; }
                .zrcpt-test-err { color:#666; font-size:12px; font-family:monospace; word-break:break-all; }
            </style>

            <script>
            (function(){
                var nonce = '<?php echo esc_js( wp_create_nonce( self::NONCE_ACTION ) ); ?>';
                var ajaxurl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
                var resultsEl = document.getElementById('zrcpt-test-results');

                function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }

                function run(btn, action, label) {
                    btn.disabled = true;
                    var orig = btn.textContent;
                    btn.textContent = 'Testing…';
                    var body = new FormData();
                    body.append('action', action);
                    body.append('nonce', nonce);
                    fetch(ajaxurl, { method:'POST', credentials:'same-origin', body:body })
                        .then(function(r){ return r.json(); })
                        .then(function(res){
                            btn.disabled = false;
                            btn.textContent = orig;
                            renderResult(label, res);
                        })
                        .catch(function(err){
                            btn.disabled = false;
                            btn.textContent = orig;
                            renderResult(label, { success:false, data:{ message:'Network error: '+err } });
                        });
                }

                function renderResult(label, res) {
                    var block = document.createElement('div');
                    block.className = 'zrcpt-test-block';
                    var html = '<h4>' + esc(label) + '</h4>';

                    if (!res || !res.success) {
                        html += '<p class="zrcpt-test-fail">✗ Failed</p>';
                        if (res && res.data && res.data.message) html += '<p class="zrcpt-test-err">' + esc(res.data.message) + '</p>';
                        block.innerHTML = html;
                        resultsEl.prepend(block);
                        return;
                    }

                    var d = res.data;
                    if (d.tests) {
                        html += '<ul>';
                        Object.keys(d.tests).forEach(function(k){
                            var t = d.tests[k];
                            var ok = t.ok ? '<span class="zrcpt-test-ok">✓</span>' : '<span class="zrcpt-test-fail">✗</span>';
                            html += '<li>' + ok + ' <strong>' + esc(t.label || k) + '</strong>';
                            if (!t.ok && t.error) html += '<div class="zrcpt-test-err">' + esc(t.error) + '</div>';
                            html += '</li>';
                        });
                        html += '</ul>';
                    } else if (d.result) {
                        var r = d.result;
                        var ok = r.ok ? '<span class="zrcpt-test-ok">✓ Connected</span>' : '<span class="zrcpt-test-fail">✗ Failed</span>';
                        html += '<p>' + ok + '</p>';
                        if (r.message) html += '<p>' + esc(r.message) + '</p>';
                        if (r.error) html += '<p class="zrcpt-test-err">' + esc(r.error) + '</p>';
                    }

                    if (d.sources) {
                        html += '<p style="margin-top:8px; font-size:12px; color:#666;"><em>Credentials resolved from:</em></p><ul>';
                        Object.keys(d.sources).forEach(function(k){
                            var s = d.sources[k];
                            if (s.present) {
                                html += '<li><code>' + esc(k) + '</code> ← <code>' + esc(s.prefix + k) + '</code></li>';
                            } else {
                                html += '<li><code>' + esc(k) + '</code> <span class="zrcpt-test-fail">not found</span></li>';
                            }
                        });
                        html += '</ul>';
                    }

                    block.innerHTML = html;
                    resultsEl.prepend(block);
                }

                document.getElementById('zrcpt-test-fb-btn').addEventListener('click', function(){ run(this, 'zrcpt_test_fb', 'Billing'); });
                document.getElementById('zrcpt-test-ns-btn').addEventListener('click', function(){ run(this, 'zrcpt_test_ns', 'CRM'); });
            })();
            </script>

            <p style="margin-top:2em;">Plugin version: <code><?php echo esc_html( ZRCPT_VERSION ); ?></code></p>
        </div>
        <?php
    }

    /* =====================================================================
       THE FORM AS A PAGE OF WP-ADMIN (?zdz_mobile=1: without wp-admin's own bars, for a frame)
       ===================================================================== */

    public function render_dashboard_page() {
        if ( ! is_user_logged_in() ) {
            wp_die( 'Please log in to use the receipt generator.' );
        }

        $is_mobile = isset( $_GET['zdz_mobile'] ) && $_GET['zdz_mobile'] === '1'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only

        if ( $is_mobile ) {
            echo '<style>
                #wpadminbar, #adminmenuwrap, #adminmenuback,
                #wpfooter, .update-nag, .notice { display: none !important; }
                #wpcontent { margin-left: 0 !important; padding-top: 0 !important; }
                html { margin-top: 0 !important; }
            </style>';
        }

        echo '<div class="wrap">';

        if ( ! $is_mobile ) {
            echo '<h1>Receipt Generator</h1>';
        }

        if ( ! ZRCPT_Invoice_Reader::ready() && current_user_can( 'manage_options' ) ) {
            echo '<div class="notice notice-info"><p>' . esc_html__( 'An invoice uploaded as a picture cannot be read yet:', 'zorderz' ) . ' '
               . esc_html( ZRCPT_Invoice_Reader::ready_label() ) . '. ' . esc_html__( 'Receipts from a looked-up job do not need it.', 'zorderz' ) . '</p></div>';
        }

        $this->render_form( $is_mobile );

        echo '</div>';
    }

    public function allow_heic_mimes( $mimes ) {
        $mimes['heic'] = 'image/heic';
        $mimes['heif'] = 'image/heif';
        return $mimes;
    }

    /* =====================================================================
       THE RECEIPT'S PAGE
       ===================================================================== */

    /**
     * On template_redirect, before the theme would show its sign-in page: a receipt opens for whoever has its link, as a
     * page of its own without the theme's header and footer. Any other request is left to WordPress.
     */
    public function receipt_template() {
        $path = (string) get_query_var( 'zrcpt_receipt_path' );
        if ( $path === '' ) {
            // No address but the private link shows a receipt, whatever else may lead to one.
            if ( is_singular( [ self::POST_TYPE, self::TEST_POST_TYPE ] ) ) {
                $this->receipt_404();
            }
            return;
        }

        // An account in Privacy View opens only its own test receipts; every other receipt is the same 404 as a wrong
        // link. Its photos come drawn again from their pixels, never a file's own bytes.
        $pv = ZRCPT_Privacy_View::on();

        // One of this receipt's photos, through its own link. Answered before the page's own count of requests:
        // receipt_photo_answer() says how it is limited.
        if ( isset( $_GET[ ZRCPT_Photo_Route::QUERY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public read by its own secret link
            $photo = is_string( $_GET[ ZRCPT_Photo_Route::QUERY ] ) ? sanitize_text_field( wp_unslash( $_GET[ ZRCPT_Photo_Route::QUERY ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above
            if ( $pv ) {
                ZRCPT_Privacy_View::send_redrawn( ZRCPT_Privacy_View::account_photo_file( $path, $photo, (int) get_current_user_id() ) ); // exits
            }
            $this->serve_receipt_photo( $path, $photo ); // exits
        }

        // Against guessing links.
        if ( ! $this->share_rate_ok() ) {
            status_header( 429 );
            header( 'Retry-After: 60' );
            nocache_headers();
            header( 'X-Robots-Tag: noindex', true );
            echo 'Too many requests. Please wait a minute and open your link again.';
            exit;
        }

        // Only a receipt's own private link opens it, a test receipt's too. Never the customer's street, though WordPress
        // keeps the page under that name: anybody can guess a street.
        $post_id = self::receipt_id_for_token( $path, true );
        if ( ! $post_id ) {
            $this->receipt_404();
        }
        $test = self::is_test_receipt( (int) $post_id );
        if ( $pv && ( ! $test || ! ZRCPT_Privacy_View::open() || ! ZRCPT_Privacy_View::may_open( (int) $post_id, (int) get_current_user_id() ) ) ) {
            $this->receipt_404(); // the account's own test receipt, or nothing
        }

        // Past its date (none by default): the same 404, never "expired".
        if ( self::link_expired( (int) $post_id ) ) {
            $this->receipt_404();
        }

        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        if ( $html === '' ) {
            $this->receipt_404();
        }

        // A receipt nobody has approved or sent is not public yet: the same 404 as a
        // wrong link, so its existence is not confirmed.
        if ( ! $this->public_view_allowed( (int) $post_id ) ) {
            $this->receipt_404();
        }
        // Never serve receipt HTML that has not been through the current sanitizer.
        if ( ! $this->is_sanitized( (int) $post_id, $html ) ) {
            $html = $this->sanitize_stored_receipt( (int) $post_id, $html );
            if ( $html === '' ) {
                $this->receipt_404(); // nothing on the page was safe to show
            }
        }

        // The same receipt as a PDF file. Never for the account in Privacy View: a file passes none of the platform's masks.
        $file = isset( $_GET[ ZRCPT_Receipt_File::QUERY ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public read by its own secret link
        if ( $file && $pv ) {
            $this->receipt_404();
        }
        if ( $file ) {
            $this->serve_receipt_file( (int) $post_id, $html ); // exits
        }

        if ( $pv ) {
            // The account's page: only the receipt's own recorded photos, each through its link, every other file address
            // taken out by the platform, and the platform's mask kept on the way out. If that cannot be done, nothing is
            // sent: not even the 404 template, because nothing would be in front of it to mask it.
            $html = ZRCPT_Privacy_View::account_page( (int) $post_id, $html );
            if ( $html === '' || ! ZRCPT_Privacy_View::keep_net_only() ) {
                ZRCPT_Privacy_View::plain_404(); // exits
            }
        } else {
            while ( ob_get_level() > 0 ) {
                ob_end_clean();
            }
        }

        status_header( 200 );
        header( 'Content-Type: text/html; charset=utf-8' );
        // The page may run only this app's own receipt script file.
        header( 'Content-Security-Policy: ' . $this->receipt_csp(), true );
        header( 'X-Content-Type-Options: nosniff', true );
        // Not indexed, not cached, and its address not passed on: the platform's headers for a private page, or the same
        // ones by hand when the theme is not active.
        if ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'send_private_headers' ) ) {
            ZDZ_Share_Link::send_private_headers();
        } else {
            header( 'X-Robots-Tag: noindex, nofollow', true );
            header( 'Referrer-Policy: no-referrer', true );
            header( 'Cache-Control: private, no-store, max-age=0', true );
        }
        nocache_headers();
        if ( ! $pv ) { // the account's page was made above, with its own allowed files
            // Its photos through its own link, so they show whatever the host refuses. Only what is sent changes. A test
            // receipt shows anyone else its recorded photos only, and says that it is a test.
            $file = self::receipt_file_url( (int) $post_id, $html );
            $html = $test ? ZRCPT_Privacy_View::test_page( (int) $post_id, $html ) : $this->receipt_page_photos( (int) $post_id, $html );
            $html = self::with_file_link( $html, $file );
        }
        echo $this->inject_receipt_runtime( $html ); // phpcs:ignore WordPress.Security.EscapeOutput -- sanitized at the write (ZRCPT_Sanitize) and checked above; the photo route only swaps an address for this receipt's own
        exit;
    }

    /* =====================================================================
       A RECEIPT AS A PDF FILE (ZRCPT_Receipt_File)
       ===================================================================== */

    /** The address of a receipt's PDF file, or '' when this server cannot make one of this page. */
    public static function receipt_file_url( int $post_id, string $html ): string {
        $url = self::receipt_share_url( $post_id );
        return '' !== $url && ZRCPT_Receipt_File::can( $html ) ? $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . ZRCPT_Receipt_File::QUERY . '=pdf' : '';
    }

    /** The page as sent, with "Download the PDF" beside "Print this page". The stored page has no such link, so an approval never covers one. */
    public static function with_file_link( string $html, string $url ): string {
        if ( $url === '' ) {
            return $html;
        }
        $a     = '<a href="' . esc_url( $url ) . '" class="zrcpt-file">' . esc_html__( 'Download the PDF', 'zorderz' ) . '</a>';
        $print = '#(<p class="zrcpt-print">.*?</a>)(</p>)#s';
        if ( preg_match( $print, $html ) ) {
            return (string) preg_replace_callback( $print, static function ( $m ) use ( $a ) { return $m[1] . ' &middot; ' . $a . $m[2]; }, $html, 1 );
        }
        $p  = '<style>@media print{.zrcpt-file-line{display:none}}</style><p class="zrcpt-file-line" style="text-align:center;margin:20px 0">' . $a . '</p>'; // a page without that line
        $at = stripos( $html, '</body>' );
        return $at === false ? $html . $p : substr( $html, 0, $at ) . $p . substr( $html, $at );
    }

    /** What a receipt's file is called where it is saved: the business and the street; of a test receipt, never the street. */
    public static function receipt_file_name( int $post_id ): string {
        $biz    = sanitize_title( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : (string) get_bloginfo( 'name' ) );
        $test   = self::is_test_receipt( $post_id );
        $street = $test ? '' : sanitize_title( (string) get_post_meta( $post_id, '_address_short', true ) );
        $name   = trim( $biz . ( $test ? '-test' : '' ) . '-receipt-' . ( $street !== '' ? $street : $post_id ), '-' );
        return ( preg_match( '/^[A-Za-z0-9\-_]{1,150}$/', $name ) ? $name : 'receipt-' . $post_id ) . '.pdf';
    }

    /** The bytes of a receipt's file: the kept copy, else made now; '' when it cannot be made. $html: the stored page. */
    public function receipt_file( int $post_id, string $html ): string {
        $test = self::is_test_receipt( $post_id );
        $env  = [
            'url'   => self::receipt_share_url( $post_id ),
            'name'  => class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : (string) get_bloginfo( 'name' ),
            'fetch' => ! $test,
        ];
        if ( $test ) { // its recorded photos only, asked again each time, and never a kept copy
            $files       = ZRCPT_Photo_Route::files( $html, ZRCPT_Privacy_View::account_env( $post_id ) );
            $env['disk'] = static function ( string $url ) use ( $files ): string {
                return preg_match( '/[?&]' . ZRCPT_Photo_Route::QUERY . '=([a-f0-9]{16})$/', $url, $m ) ? (string) ( $files[ $m[1] ] ?? '' ) : '';
            };
            $html = ZRCPT_Privacy_View::test_page( $post_id, $html );
            return ZRCPT_Receipt_File::can( $html ) ? ZRCPT_Receipt_File::make( $html, $env ) : '';
        }
        $keep  = ZRCPT_Receipt_File::kept_as( $post_id, $html, $env['url'] );
        $bytes = ZRCPT_Receipt_File::kept( $keep );
        if ( $bytes !== '' || ! ZRCPT_Receipt_File::can( $html ) ) {
            return $bytes;
        }
        $site        = ZRCPT_Photo_Route::env( null, true );
        $env['disk'] = static function ( string $url ) use ( $site, $post_id ): string {
            $rel = $site ? ZRCPT_Photo_Route::rel_path( $url, $site['hosts'], $site['base_path'] ) : '';
            return $rel === '' || ( ZRCPT_Own_Files::door_on() && ! ZRCPT_Own_Files::may_give( $post_id, $rel ) ) ? '' : ZRCPT_Photo_Route::disk_path( $rel, $site['dir'] );
        };
        $bytes = ZRCPT_Receipt_File::make( $html, $env );
        if ( $bytes !== '' ) {
            ZRCPT_Receipt_File::keep( $keep, $post_id, $bytes );
        }
        return $bytes;
    }

    /** Send a receipt's file and exit. receipt_template() has checked everything the page itself checks. */
    private function serve_receipt_file( int $post_id, string $html ): void {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a host can refuse it; then the host's own limit holds
        }
        $bytes = '';
        try {
            $bytes = $this->receipt_file( $post_id, $html );
        } catch ( \Throwable $e ) {
            error_log( 'ZRCPT PDF: the file of post ' . $post_id . ' could not be made: ' . $e->getMessage() );
        }
        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }
        nocache_headers();
        header( 'X-Robots-Tag: noindex, nofollow', true );
        header( 'Referrer-Policy: no-referrer', true );
        header( 'Cache-Control: private, no-store, max-age=0', true );
        header( 'X-Content-Type-Options: nosniff', true );
        if ( $bytes === '' ) {
            status_header( 500 );
            header( 'Content-Type: text/plain; charset=utf-8', true );
            echo esc_html__( 'The PDF could not be made. Open the receipt\'s link and print the page instead: your browser can save it as a PDF.', 'zorderz' );
            exit;
        }
        status_header( 200 );
        header( 'Content-Type: application/pdf', true );
        header( 'Content-Disposition: attachment; filename="' . self::receipt_file_name( $post_id ) . '"', true );
        header( 'Content-Length: ' . strlen( $bytes ), true );
        echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput -- the bytes of a PDF file made here
        exit;
    }

    /* =====================================================================
       A RECEIPT'S PHOTOS THROUGH ITS OWN LINK (ZRCPT_Photo_Route)
       ===================================================================== */

    /**
     * The page as sent: each routed photo address becomes this receipt's own /receipt/<token>/?photo=<id>. With no link of
     * its own, nothing changes. The stored page is never touched.
     */
    public function receipt_page_photos( int $post_id, string $html ): string {
        $base = $html === '' ? '' : self::receipt_share_url( $post_id );
        if ( $base === '' ) {
            return $html;
        }
        $html = ZRCPT_Photo_Route::rewrite( $html, $base, self::photo_env( $post_id ) )[0];
        // An invoice that is a file of this site: the code to scan leads where its button does.
        $code = '~(<section class="zrcpt-paid-panel"(?:(?!</section>).)*?<a href="([^"]*[?&](?:amp;)?' . ZRCPT_Photo_Route::QUERY . '=[a-f0-9]{16})"(?:(?!</section>).)*?<div class="zrcpt-invoice-code"[^>]*>)<svg\b.*?</svg>~s';
        $new  = preg_replace_callback( $code, static function ( array $m ): string {
            $svg = ZRCPT_QR::svg( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 132, __( 'Scan to open your invoice', 'zorderz' ) );
            return $m[1] . $svg;
        }, $html );
        return is_string( $new ) ? $new : $html;
    }

    /**
     * The key a receipt's photo ids are made with: an HMAC of the receipt's id under the site's salt, so an id comes from
     * the receipt's own page or Review & Approve and is never worked out from a file name. A change of the site's salts
     * changes every id; pages are sent fresh, so they follow. '' (no routing) on a site without a salt.
     */
    public static function photo_key( int $post_id ): string {
        $salt = (string) wp_salt( 'auth' );
        return $salt === '' ? '' : hash_hmac( 'sha256', 'zrcpt-photo-route|' . $post_id, $salt );
    }

    /** What the photo route needs, with this receipt's key; null when nothing is routed. */
    private static function photo_env( int $post_id ): ?array {
        $env = ZRCPT_Photo_Route::env();
        $key = self::photo_key( $post_id );
        $may = static function ( string $rel ) use ( $post_id ): bool { return ZRCPT_Own_Files::may_give( $post_id, $rel ); };
        return $env && $key !== '' ? [ 'key' => $key, 'may' => $may, 'light' => ZRCPT_Own_Files::door_on() ] + $env : null;
    }

    /**
     * Answer /receipt/<token>/?photo=<id> and exit. A found photo streams from disk; anything else gets the same small
     * 404, so the answer never confirms that a receipt exists, and a guessing address over the limit gets the page's 429.
     */
    private function serve_receipt_photo( string $path, string $id ): void {
        $a = $this->receipt_photo_answer( $path, $id );
        if ( 200 === $a['status'] && $a['file'] !== '' ) {
            ZRCPT_Photo_Route::send( $a['file'], 'HEAD' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), ZRCPT_Own_Files::door_on() ? 600 : 86400 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with 'HEAD'
        }
        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }
        status_header( 429 === $a['status'] ? 429 : 404 );
        nocache_headers();
        header( 'X-Robots-Tag: noindex', true );
        header( 'Content-Type: text/plain; charset=utf-8', true );
        if ( 429 === $a['status'] ) {
            header( 'Retry-After: 60' );
            echo esc_html__( 'Too many requests. Please wait a minute and open your link again.', 'zorderz' );
        } else {
            echo esc_html__( 'Not found.', 'zorderz' );
        }
        exit;
    }

    /**
     * Decide a photo request, with no output: { status: 200|404|429, file: path }.
     *
     * A photo is answered (200) only when everything the page checks holds (the link's token resolves and has not
     * expired, the receipt may be shown to whoever asks, and its stored page is the sanitized one the page serves) and
     * the id is one of the routed files that page shows. By token only, as the page itself.
     *
     * Every other answer is the same miss, so nothing tells a real link from a wrong one: under the guessing limit a miss
     * is counted, as a page request is, and gets 404; at or over it, 429. A full answer is given even over the limit, so
     * a page whose view took the last slot, or an office address many people share, still shows its photos. It tells a
     * guesser nothing: only the receipt's own page hands out an id.
     */
    public function receipt_photo_answer( string $path, string $id ): array {
        $under   = $this->share_rate_peek();
        $file    = '';
        $post_id = self::receipt_id_for_token( $path, true ); // a test receipt's own link too
        $id      = strtolower( trim( $id ) );
        $light   = ZRCPT_Photo_Route::LIGHT === substr( $id, 16 );
        $id      = $light ? substr( $id, 0, 16 ) : $id;
        if ( $post_id && preg_match( '/^[a-f0-9]{16}$/', $id ) && ! self::link_expired( $post_id ) && $this->public_view_allowed( $post_id ) ) {
            $html = (string) get_post_meta( $post_id, '_receipt_html', true );
            if ( $html !== '' && $this->is_sanitized( $post_id, $html ) ) {
                // a test receipt answers only its own recorded photos, never another file its page names
                $env  = self::is_test_receipt( $post_id ) ? ZRCPT_Privacy_View::account_env( $post_id ) : self::photo_env( $post_id );
                $file = (string) ( ZRCPT_Photo_Route::files( $html, $env )[ $id ] ?? '' );
                // The page takes the lighter copy; the viewer, and a browser that opens the photo by itself, the whole one.
                if ( $light && $file !== '' && 'document' !== sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '' ) ) ) {
                    $file = ZRCPT_Own_Files::light( (string) ZRCPT_Photo_Route::files( $html, $env, true )[ $id ], $file, (string) $env['dir'] );
                }
            }
        }
        if ( $file !== '' ) {
            return [ 'status' => 200, 'file' => $file ];
        }
        if ( ! $under ) {
            return [ 'status' => 429, 'file' => '' ];
        }
        $this->share_rate_ok(); // counts the miss
        return [ 'status' => 404, 'file' => '' ];
    }

    /** Is this receipt's link past the deadline stamped when it was made? Absent or 0 never expires. */
    private static function link_expired( int $post_id ): bool {
        return class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'is_expired' )
            && ZDZ_Share_Link::is_expired( (int) get_post_meta( $post_id, '_share_expires_at', true ) );
    }

    /** Is whoever asks under the guessing limit? Like share_rate_ok(), but it counts nothing. */
    private function share_rate_peek(): bool {
        $limit = (int) apply_filters( 'zrcpt_share_rate_limit', 30 );
        if ( $limit <= 0 ) {
            return true;
        }
        if ( class_exists( 'ZDZ_Share_Link' ) && method_exists( 'ZDZ_Share_Link', 'rate_peek' ) ) {
            return ZDZ_Share_Link::rate_peek( 'receipt', $limit );
        }
        $ip = $this->client_ip();
        return $ip === '' || (int) get_transient( 'zrcpt_rl_' . md5( $ip ) ) < $limit;
    }

    /**
     * For Review & Approve: the receipt with its photos through its own link (display_html), and each new address => the
     * stored one (photo_raw). The screen shows display_html, hashes html for the approval (the stored page, always), and
     * names a photo by its stored address when it removes or reorders it, because that is what the stored page holds.
     */
    private function review_photo_view( int $post_id, string $html ): array {
        $base = $html === '' ? '' : self::receipt_share_url( $post_id );
        $env  = $base === '' ? null : self::photo_env( $post_id );
        if ( ! $env ) {
            return [ 'display_html' => $html, 'photo_raw' => new \stdClass() ];
        }
        list( $out, $map ) = ZRCPT_Photo_Route::rewrite( $html, $base, $env );
        // Where one photo is written two ways (a CDN address in the gallery, this site's in another section), give back
        // the spelling that remove and reorder compare against.
        foreach ( $this->extract_receipt_photos( $html ) as $u ) {
            $to = ZRCPT_Photo_Route::route_for( (string) $u, $base, $env );
            if ( $to !== '' ) {
                $map[ $to ] = (string) $u;
            }
        }
        return [ 'display_html' => $out, 'photo_raw' => $map ? $map : new \stdClass() ];
    }

    /* =====================================================================
       REWRITE RULES
       ===================================================================== */

    /** Renewed when the app's version changes, so that /receipt/<token>/ works after an update too. */
    public function maybe_flush_rewrite_rules() {
        $stored = get_option( 'zrcpt_version', '' );
        if ( $stored !== ZRCPT_VERSION ) {
            $this->register_post_type();
            $this->add_share_rewrite();
            flush_rewrite_rules();
            update_option( 'zrcpt_version', ZRCPT_VERSION );
        }
    }

    /* =====================================================================
       SHORTCODE
       ===================================================================== */

    public function render_shortcode( $atts ) {
        if ( ZRCPT_Privacy_View::on() ) {
            return ''; // an account in Privacy View has no generator but its own test one, in the app
        }
        if ( ! is_user_logged_in() ) {
            return '<p style="text-align:center;padding:2rem;color:#888;">Please <a href="' . wp_login_url( get_permalink() ) . '">log in</a> to use the receipt generator.</p>';
        }
        if ( ! self::user_can_access() ) { // Only users granted this app see the generator UI
            return '<p style="text-align:center;padding:2rem;color:#888;">You do not have access to the receipt generator.</p>';
        }

        // The lookup bar.
        wp_enqueue_style(
            'zrcpt-lookup-css',
            ZRCPT_URL . 'assets/css/lookup.css',
            [],
            zrcpt_asset_ver( 'assets/css/lookup.css' )
        );
        wp_enqueue_script(
            'zrcpt-lookup-js',
            ZRCPT_URL . 'assets/js/lookup.js',
            [],
            zrcpt_asset_ver( 'assets/js/lookup.js' ),
            true
        );

        wp_localize_script( 'zrcpt-lookup-js', 'zrcptLookupData', [
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
        ] );

        ob_start();
        $this->render_lookup_bar();
        $this->render_form();
        return ob_get_clean();
    }

    /** The lookup bar, above the form. */
    private function render_lookup_bar() {
        ?>
        <div class="zrcpt-lookup" id="zrcpt-lookup">
            <div class="zrcpt-lookup-card-wrap">
                <h2 class="zrcpt-lookup-title">🔍 Find by estimate / invoice #</h2>
                <p class="zrcpt-lookup-hint">Type an estimate #, invoice #, customer name, or phone.</p>

                <div class="zrcpt-lookup-row">
                    <input type="text" id="zrcpt-lookup-input" placeholder="e.g. 1042 or Jordan Blake or 555-555-0123" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false">
                    <button type="button" id="zrcpt-lookup-btn">Find</button>
                </div>

                <div class="zrcpt-lookup-status" id="zrcpt-lookup-status"></div>
                <div class="zrcpt-lookup-error"  id="zrcpt-lookup-error"></div>

                <div class="zrcpt-lookup-cards"  id="zrcpt-lookup-cards"></div>

                <div class="zrcpt-lookup-confirmed" id="zrcpt-lookup-confirmed"></div>
                <div class="zrcpt-lookup-nutshell-hint" id="zrcpt-lookup-nutshell-hint"></div>
            </div>
        </div>
        <div class="zrcpt-lookup-divider">Or upload manually</div>
        <?php
    }

    /* =====================================================================
       FORM  (HTML + CSS + JS)
       ===================================================================== */

    /** One step of the business's brand ramp (Business Profile → Brand), as a hex; $default when unset or not a colour. */
    private function brand_hex( $step, $default ) {
        $v = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.ramp.' . $step, $default ) : $default;
        return preg_match( '/^#[0-9A-Fa-f]{6}$/', $v ) ? $v : $default;
    }

    /** @param bool $heading Its own heading; not on a page that has one already. */
    private function render_form( bool $heading = true ) {
        $nonce    = wp_create_nonce( self::NONCE_ACTION );
        $ajax_url = admin_url( 'admin-ajax.php' );
        ?>
<style>
.zrcpt{--zrcpt-ink:<?php echo esc_html( $this->brand_hex( '600', '#433FBD' ) ); ?>;--zrcpt-ink-hover:<?php echo esc_html( $this->brand_hex( '700', '#36339C' ) ); ?>;--zrcpt-ink-soft:<?php echo esc_html( $this->brand_hex( '50', '#F5F6FE' ) ); ?>}
.zrcpt{max-width:620px;margin:2rem auto;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#333}
.zrcpt *{box-sizing:border-box}
.zrcpt h2{color:var(--zrcpt-ink);font-size:1.55rem;font-weight:700;text-align:center;margin:0 0 .3rem}
.zrcpt .sub{text-align:center;color:#777;font-size:.88rem;margin:0 0 1.75rem}
.zrcpt-card{background:#fff;border:1px solid #ddd;border-radius:8px;padding:2rem}
.zrcpt-field{margin-bottom:1.4rem}
.zrcpt-field label{display:block;color:var(--zrcpt-ink);font-weight:600;font-size:.9rem;margin-bottom:.3rem}
.zrcpt-field .note{font-size:.78rem;color:#999;margin-bottom:.35rem}
.zrcpt-field input[type=text],.zrcpt-field input[type=url],.zrcpt-field input[type=date]{width:100%;padding:.55rem .7rem;border:1px solid #ddd;border-radius:6px;font-size:.9rem}
.zrcpt-field input:focus{outline:none;border-color:var(--zrcpt-ink)}
.zrcpt-material{border:0;padding:0;margin-left:0;margin-right:0}.zrcpt-material legend{color:var(--zrcpt-ink);font-weight:600;font-size:.9rem;padding:0;margin-bottom:.3rem}
.zrcpt-material-row{display:flex;flex-wrap:wrap;gap:.6rem}.zrcpt-material-row label{flex:1 1 170px;min-width:0}.zrcpt-material select{width:100%;padding:.55rem .7rem;font-size:.9rem;margin-top:.2rem}
.zrcpt-drop{border:2px dashed #ccc;border-radius:8px;padding:1.4rem 1rem;text-align:center;cursor:pointer;background:#fafafa;transition:all .15s}
.zrcpt-drop:hover,.zrcpt-drop.over{border-color:var(--zrcpt-ink);background:var(--zrcpt-ink-soft)}
.zrcpt-drop .ico{font-size:1.6rem;margin-bottom:.2rem}
.zrcpt-drop p{margin:.15rem 0;font-size:.85rem;color:#777}
.zrcpt-drop .name{color:#333;font-weight:600}
.zrcpt-drop input[type=file]{display:none}
.zrcpt-thumbs{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.6rem}
.zrcpt-thumb{width:72px;height:72px;border-radius:6px;overflow:hidden;position:relative;border:1px solid #ddd;background:#f5f5f5}
.zrcpt-thumb img{width:100%;height:100%;object-fit:cover}
.zrcpt-thumb .rm{position:absolute;top:2px;right:2px;width:18px;height:18px;background:rgba(0,0,0,.55);color:#fff;border:none;border-radius:50%;font-size:11px;cursor:pointer;display:flex;align-items:center;justify-content:center;line-height:1}
.zrcpt-thumb.loading::after{content:'';position:absolute;inset:0;background:rgba(255,255,255,.7);display:flex;align-items:center;justify-content:center}
.zrcpt-btn{display:block;width:100%;padding:.7rem;background:var(--zrcpt-ink);color:#fff;font-size:1rem;font-weight:600;border:none;border-radius:25px;cursor:pointer;transition:background .15s;margin-top:.5rem}
.zrcpt-btn:hover{background:var(--zrcpt-ink-hover)}
.zrcpt-btn:disabled{background:#a0b8c8;cursor:not-allowed}
.zrcpt-progress{display:none;text-align:center;padding:2.5rem 1.5rem}
.zrcpt-progress .spin{width:40px;height:40px;border:3px solid #e0e0e0;border-top-color:var(--zrcpt-ink);border-radius:50%;animation:zrcpt-spin .8s linear infinite;margin:0 auto 1rem}
@keyframes zrcpt-spin{to{transform:rotate(360deg)}}
.zrcpt-progress .st{font-size:.95rem;color:#333;font-weight:500}
.zrcpt-progress .sub{font-size:.82rem;color:#999;margin-top:.25rem}
.zrcpt-result{display:none;text-align:center;padding:2.5rem 1.5rem}
.zrcpt-result .ico{font-size:3rem;margin-bottom:.25rem}
.zrcpt-result h3{color:var(--zrcpt-ink);font-size:1.35rem;margin:.4rem 0 1rem;font-weight:700}
.zrcpt-result p{color:#666;font-size:.9rem;margin:.2rem 0}
.zrcpt-result .meta{text-align:left;background:#f8f9fa;border:1px solid #e8e8e8;border-radius:10px;padding:1.25rem 1.5rem;margin:0 0 1.25rem;font-size:.95rem;display:grid;grid-template-columns:auto 1fr;gap:.6rem 1rem;align-items:baseline}
.zrcpt-result .meta dt{font-weight:600;color:var(--zrcpt-ink);white-space:nowrap}
.zrcpt-result .meta dd{margin:0;color:#444;line-height:1.45}
.zrcpt-result .meta .permalink-row{grid-column:1/-1;border-top:1px solid #e8e8e8;padding-top:.6rem;margin-top:.2rem;font-size:.85rem;color:#888;word-break:break-all}
.zrcpt-result .meta .permalink-row a{color:var(--zrcpt-ink);text-decoration:none}
.zrcpt-result .meta .permalink-row a:hover{text-decoration:underline}
.zrcpt-result a.vbtn{display:inline-block;padding:.75rem 2rem;background:var(--zrcpt-ink);color:#fff;text-decoration:none;border-radius:25px;font-weight:600;font-size:1rem;transition:background .15s}
.zrcpt-result a.vbtn:hover{background:var(--zrcpt-ink-hover)}
.zrcpt-result.err h3{color:#b00}
.zrcpt-result .retry{display:inline-block;margin-top:.75rem;padding:.5rem 1.2rem;background:#555;color:#fff;border:none;border-radius:25px;cursor:pointer;font-size:.85rem;font-weight:600}
.zrcpt-photo-count{font-size:.82rem;color:var(--zrcpt-ink);font-weight:600;margin-top:.4rem}
</style>

<div class="zrcpt" id="zrcpt-app">
    <?php if ( $heading ) : ?><h2>Receipt Generator</h2><?php endif; ?>

    <p class="sub">Upload the invoice and the photos of the work to make a receipt page</p>

    <div class="zrcpt-card">
        <!-- FORM -->
        <form id="zrcpt-form" enctype="multipart/form-data">
            <input type="hidden" name="action" value="zrcpt_generate" />
            <input type="hidden" name="_nonce" value="<?php echo esc_attr( $nonce ); ?>" />
            <input type="hidden" name="photo_data" id="zrcpt-photo-data" value="[]" />

            <div class="zrcpt-field">
                <label>Invoice / Estimate</label>
                <p class="note">PDF, JPG, PNG, WEBP, or HEIC</p>
                <div class="zrcpt-drop" id="zrcpt-inv-drop">
                    <div class="ico">&#128196;</div>
                    <p id="zrcpt-inv-label">Drop file here or click to browse</p>
                    <input type="file" name="invoice_file" id="zrcpt-inv-input" accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.heif" />
                </div>
            </div>

            <div class="zrcpt-field">
                <label>Photos of the work</label>
                <p class="note">JPG, PNG, WEBP, or HEIC · uploaded to your media library</p>
                <div class="zrcpt-drop" id="zrcpt-photo-drop">
                    <div class="ico">&#128247;</div>
                    <p>Drop photos here or click to browse</p>
                    <input type="file" id="zrcpt-photo-input" accept=".jpg,.jpeg,.png,.webp,.heic,.heif" multiple />
                </div>
                <div class="zrcpt-thumbs" id="zrcpt-thumbs"></div>
                <div class="zrcpt-photo-count" id="zrcpt-photo-count"></div>
            </div>

            <div class="zrcpt-field">
                <label for="zrcpt-date">Date of the work</label>
                <input type="date" name="install_date" id="zrcpt-date" required />
            </div>

<?php echo ZRCPT_Grades::picker( ZRCPT_Receipt_Builder::configured_cards(), [ 'group' => 'zrcpt-field zrcpt-material', 'label' => '', 'select' => '' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in picker() ?>

            <div class="zrcpt-field">
                <label for="zrcpt-inv-url">Invoice Link <span style="font-weight:400;color:#999">(optional)</span></label>
                <input type="url" name="invoice_url" id="zrcpt-inv-url" placeholder="https://example.com/receipt-link/" />
            </div>

            <button type="submit" class="zrcpt-btn" id="zrcpt-submit">Generate Receipt</button>
        </form>

        <!-- PROGRESS -->
        <div class="zrcpt-progress" id="zrcpt-progress">
            <div class="spin"></div>
            <div class="st" id="zrcpt-status"><?php echo esc_html__( 'Reading the invoice…', 'zorderz' ); ?></div>
            <div class="sub" id="zrcpt-substatus"><?php echo esc_html__( 'An uploaded invoice can take up to a minute', 'zorderz' ); ?></div>
        </div>

        <!-- SUCCESS -->
        <div class="zrcpt-result" id="zrcpt-success">
            <div class="ico">&#9989;</div>
            <h3>Receipt Page Created</h3>
            <dl class="meta" id="zrcpt-meta"></dl>
            <a href="#" class="vbtn" id="zrcpt-link" target="_blank">View Receipt &rarr;</a>
        </div>

        <!-- ERROR -->
        <div class="zrcpt-result err" id="zrcpt-error">
            <div class="ico">&#10060;</div>
            <h3>Something went wrong</h3>
            <p id="zrcpt-errmsg"></p>
            <button class="retry" id="zrcpt-retry">Try Again</button>
        </div>
    </div>
</div>

<script>
(function(){
    var nonce   = '<?php echo esc_js( $nonce ); ?>';
    var ajaxUrl = '<?php echo esc_js( $ajax_url ); ?>';

    /* --- elements --- */
    var form      = document.getElementById('zrcpt-form');
    var invDrop   = document.getElementById('zrcpt-inv-drop');
    var invInput  = document.getElementById('zrcpt-inv-input');
    var invLabel  = document.getElementById('zrcpt-inv-label');
    var photoDrop = document.getElementById('zrcpt-photo-drop');
    var photoIn   = document.getElementById('zrcpt-photo-input');
    var thumbsEl  = document.getElementById('zrcpt-thumbs');
    var countEl   = document.getElementById('zrcpt-photo-count');
    var photoHid  = document.getElementById('zrcpt-photo-data');
    var progress  = document.getElementById('zrcpt-progress');
    var statusEl  = document.getElementById('zrcpt-status');
    var subEl     = document.getElementById('zrcpt-substatus');
    var successEl = document.getElementById('zrcpt-success');
    var errorEl   = document.getElementById('zrcpt-error');
    var errMsg    = document.getElementById('zrcpt-errmsg');
    var submitBtn = document.getElementById('zrcpt-submit');

    var photoData = [];      // [{url, id, thumb}]
    var uploading = 0;

    /* --- invoice drop --- */
    invDrop.addEventListener('click', function(){ invInput.click(); });
    wireDropzone(invDrop, function(files){ invInput.files = files; showInvFile(files[0]); });
    invInput.addEventListener('change', function(){ if(invInput.files.length) showInvFile(invInput.files[0]); });
    function showInvFile(f){
        var sz = f.size < 1048576
            ? (f.size / 1024).toFixed(0) + ' KB'
            : (f.size / 1048576).toFixed(1) + ' MB';
        invLabel.innerHTML = '<span class="name">' + esc(f.name) + '</span> (' + sz + ')';
    }

    /* --- photo drop --- */
    photoDrop.addEventListener('click', function(){ photoIn.click(); });
    wireDropzone(photoDrop, function(files){ handlePhotos(files); });
    photoIn.addEventListener('change', function(){ if(photoIn.files.length) handlePhotos(photoIn.files); });

    function wireDropzone(el, cb){
        el.addEventListener('dragover', function(e){ e.preventDefault(); el.classList.add('over'); });
        el.addEventListener('dragleave', function(){ el.classList.remove('over'); });
        el.addEventListener('drop', function(e){ e.preventDefault(); el.classList.remove('over'); if(e.dataTransfer.files.length) cb(e.dataTransfer.files); });
    }

    /* --- HEIC/HEIF → JPEG client-side conversion --- */
    function isHeic(file){
        var ext = (file.name || '').split('.').pop().toLowerCase();
        return ext === 'heic' || ext === 'heif';
    }
    function convertHeicToJpeg(file){
        return createImageBitmap(file).then(function(bmp){
            var c = document.createElement('canvas');
            c.width = bmp.width; c.height = bmp.height;
            c.getContext('2d').drawImage(bmp, 0, 0);
            if(bmp.close) bmp.close();
            return new Promise(function(resolve, reject){
                c.toBlob(function(blob){
                    if(!blob){ reject(new Error('Canvas conversion failed')); return; }
                    var newName = file.name.replace(/\.(heic|heif)$/i, '.jpg');
                    resolve(new File([blob], newName, {type:'image/jpeg'}));
                }, 'image/jpeg', 0.92);
            });
        });
    }

    /* --- photo upload --- */
    function handlePhotos(files){
        for(var i = 0; i < files.length; i++) processAndUpload(files[i]);
    }
    function processAndUpload(file){
        if(isHeic(file)){
            convertHeicToJpeg(file).then(function(jpgFile){
                uploadPhoto(jpgFile);
            }).catch(function(){
                /* Browser can't decode HEIC — upload raw, let server try */
                uploadPhoto(file);
            });
        } else {
            uploadPhoto(file);
        }
    }

    function uploadPhoto(file){
        var idx = photoData.length;
        var obj = { url: null, id: null, thumb: null };
        photoData.push(obj);
        updateCount();

        /* placeholder thumb */
        var el = document.createElement('div');
        el.className = 'zrcpt-thumb loading';
        el.innerHTML = '<img src="data:image/gif;base64,R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==" />';
        thumbsEl.appendChild(el);

        uploading++;
        updateSubmitState();

        var fd = new FormData();
        fd.append('action', 'zrcpt_upload_photo');
        fd.append('_nonce', nonce);
        fd.append('photo', file);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', ajaxUrl);
        xhr.onload = function(){
            uploading--;
            updateSubmitState();
            try { var res = JSON.parse(xhr.responseText); } catch(e) { el.remove(); photoData.splice(idx, 1); updateCount(); return; }
            if(res.success){
                obj.url   = res.data.url;
                obj.id    = res.data.id;
                obj.thumb = res.data.thumbnail || res.data.url;
                el.className = 'zrcpt-thumb';
                el.innerHTML = '<img src="' + esc(obj.thumb) + '" /><button class="rm" type="button">&times;</button>';
                el.querySelector('.rm').addEventListener('click', function(){
                    el.remove();
                    var i = photoData.indexOf(obj);
                    if(i > -1) photoData.splice(i, 1);
                    updateCount();
                    syncHidden();
                });
                syncHidden();
            } else {
                el.remove();
                photoData.splice(idx, 1);
                updateCount();
            }
        };
        xhr.onerror = function(){ uploading--; updateSubmitState(); el.remove(); photoData.splice(idx, 1); updateCount(); };
        xhr.send(fd);
    }

    function syncHidden(){
        photoHid.value = JSON.stringify(photoData.filter(function(p){ return p.url; }));
    }
    function updateCount(){
        var n = photoData.filter(function(p){ return p.url; }).length;
        countEl.textContent = n ? n + ' photo' + (n > 1 ? 's' : '') + ' uploaded' : '';
    }
    function updateSubmitState(){
        submitBtn.disabled = uploading > 0;
        if(uploading > 0) submitBtn.textContent = 'Uploading photos\u2026';
        else submitBtn.textContent = 'Generate Receipt';
    }

    /* --- panels --- */
    function show(panel){
        form.style.display     = 'none';
        progress.style.display = 'none';
        successEl.style.display = 'none';
        errorEl.style.display   = 'none';
        if(panel) panel.style.display = 'block';
    }

    document.getElementById('zrcpt-retry').addEventListener('click', function(){
        show(null); form.style.display = 'block'; submitBtn.disabled = false; submitBtn.textContent = 'Generate Receipt';
    });

    /* --- progress steps --- */
    var steps = <?php echo wp_json_encode( [
        [ __( 'Reading the invoice…', 'zorderz' ), __( 'An uploaded invoice can take up to a minute', 'zorderz' ) ],
        [ __( 'Building the receipt…', 'zorderz' ), __( 'Counts, sections and your photos', 'zorderz' ) ],
        [ __( 'Still working…', 'zorderz' ), __( 'A long invoice takes longer to read', 'zorderz' ) ],
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with every HTML character hex-escaped, inside a script ?>;
    var stepTimer;
    function startSteps(){
        var i = 0; setStep(0);
        stepTimer = setInterval(function(){ i++; if(i < steps.length) setStep(i); else clearInterval(stepTimer); }, 25000);
    }
    function setStep(i){ statusEl.textContent = steps[i][0]; subEl.textContent = steps[i][1]; }

    /* --- submit --- */
    form.addEventListener('submit', function(e){
        e.preventDefault();

        if(!invInput.files.length){ invLabel.textContent = 'Please select an invoice file'; invLabel.style.color = '#b00'; return; }
        if(!document.getElementById('zrcpt-date').value) return;
        var ready = photoData.filter(function(p){ return p.url; });
        if(!ready.length){ countEl.textContent = 'Please upload at least one photo'; countEl.style.color = '#b00'; return; }

        syncHidden();
        submitBtn.disabled = true;
        show(progress);
        startSteps();

        var fd = new FormData(form);
        fd.set('action', 'zrcpt_generate');

        var xhr = new XMLHttpRequest();
        xhr.open('POST', ajaxUrl);
        xhr.timeout = 200000; /* an uploaded invoice is read once, inside a minute or so */
        xhr.onload = function(){
            clearInterval(stepTimer);
            try { var res = JSON.parse(xhr.responseText); } catch(ex) { show(errorEl); errMsg.textContent = 'Invalid server response.'; return; }
            if(res.success){
                var d = res.data;
                var unitsText = esc(d.units_text).replace(/,\s*/g, '<br>');
                var fbHtml = '';
                if(d.fb_linked){
                    var docLabel = (d.fb_doc_type === 'estimate') ? 'Estimate' : 'Invoice';
                    fbHtml = '<dt>Billing</dt><dd style="color:#047857;">&#10003; Receipt link added to ' + docLabel + ' #' + esc(d.fb_doc_number) + '</dd>';
                } else if(d.fb_error){
                    fbHtml = '<dt>Billing</dt><dd style="color:#b00;">' + esc(d.fb_error) + '</dd>';
                }
                document.getElementById('zrcpt-meta').innerHTML =
                    '<dt>Address</dt><dd>' + esc(d.address) + '</dd>'
                  + '<dt>Date</dt><dd>' + esc(d.install_date) + '</dd>'
                  + '<dt>Units</dt><dd>' + unitsText + '</dd>'
                  + '<dt>Photos</dt><dd>' + d.photo_count + ' images</dd>'
                  + ((d.materials && d.materials.length) ? '<dt><?php echo esc_js( __( 'Material', 'zorderz' ) ); ?></dt><dd>' + d.materials.map(esc).join('<br>') + '</dd>' : '')
                  + fbHtml
                  + ((d.warnings && d.warnings.length) ? '<dt><?php echo esc_js( __( 'Check first', 'zorderz' ) ); ?></dt><dd style="color:#b45309;">' + d.warnings.map(esc).join('<br>') + '</dd>' : '')
                  + '<div class="permalink-row">&#128279; <a href="' + esc(d.permalink) + '">' + esc(d.permalink) + '</a></div>';
                document.getElementById('zrcpt-link').href = d.permalink;
                show(successEl);
            } else {
                show(errorEl);
                errMsg.textContent = (res.data && res.data.message) || res.data || 'Unknown error.';
            }
        };
        xhr.onerror = function(){ clearInterval(stepTimer); show(errorEl); errMsg.textContent = 'Network error.'; };
        xhr.ontimeout = function(){ clearInterval(stepTimer); show(errorEl); errMsg.textContent = 'Request timed out. Please try again.'; };
        xhr.send(fd);
    });

    function esc(s){ var d = document.createElement('div'); d.textContent = s; return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
})();
</script>
        <?php
    }

    /* =====================================================================
       AJAX — PHOTO UPLOAD (individual photos → media library)
       ===================================================================== */

    public function ajax_upload_photo() {

        $this->zrcpt_clean_output_buffer();
        if ( ! is_user_logged_in() || ! wp_verify_nonce( $_POST['_nonce'] ?? '', self::NONCE_ACTION ) ) {
            wp_send_json_error( 'Not authorized.', 403 );
        }
        if ( ! self::user_can_access() ) { // who may open the Receipts app, not anybody signed in
            wp_send_json_error( 'Not authorized.', 403 );
        }

        if ( empty( $_FILES['photo']['tmp_name'] ) ) {
            wp_send_json_error( 'No file received.' );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $ext = strtolower( pathinfo( $_FILES['photo']['name'], PATHINFO_EXTENSION ) );
        $tmp_path = $_FILES['photo']['tmp_name'];
        $base_name = pathinfo( $_FILES['photo']['name'], PATHINFO_FILENAME );

        // When and where the photo was taken, read from the original file before Imagick takes it out below, for the
        // photo's row in the shared library. A photo without it is saved without it.
        $exif_provenance = $this->read_exif_provenance( $tmp_path );

        $max_dim = 2048;   // Max width or height — keeps files web-friendly
        $quality = 85;     // JPEG quality — good balance of size vs clarity

        // Use Imagick for: HEIC conversion, and resizing any large image
        $is_heic = in_array( $ext, [ 'heic', 'heif' ], true );
        $needs_resize = ( $is_heic || in_array( $ext, [ 'jpg', 'jpeg', 'png', 'webp' ], true ) )
                        && class_exists( 'Imagick' );

        if ( $needs_resize ) {
            try {
                $im = new \Imagick();
                $im->readImage( $tmp_path );

                // Fix rotation FIRST (reads EXIF orientation, physically rotates pixels)
                $im->autoOrient();

                $im->setImageFormat( 'jpeg' );
                $im->setImageCompressionQuality( $quality );
                $im->stripImage(); // Safe to remove EXIF now — pixels are correctly oriented

                $w = $im->getImageWidth();
                $h = $im->getImageHeight();
                if ( $w > $max_dim || $h > $max_dim ) {
                    $im->thumbnailImage( $max_dim, $max_dim, true );
                }

                $tmp = wp_tempnam( 'photo.jpg' );
                $im->writeImage( $tmp );
                $im->destroy();

                $new_name = $base_name . '.jpg';
                $att_id = media_handle_sideload(
                    [ 'name' => zdz_team_file_name( $new_name ), 'tmp_name' => $tmp ],
                    0, __( 'Photo of the work', 'zorderz' ), zdz_team_file_post()
                );
                if ( is_wp_error( $att_id ) ) {
                    @unlink( $tmp );
                    wp_send_json_error( $att_id->get_error_message() );
                }
            } catch ( \Exception $e ) {
                if ( $is_heic ) {
                    // HEIC conversion failed — don't upload raw HEIC (browsers can't display it)
                    wp_send_json_error(
                        'Could not convert HEIC photo on this server. '
                        . 'Please convert your photo to JPEG before uploading, '
                        . 'or try using Safari/Chrome which can auto-convert HEIC.'
                    );
                }
                // Any other picture is kept as it came.
                $att_id = media_handle_upload( 'photo', 0, zdz_team_file_post( [ 'post_title' => __( 'Photo of the work', 'zorderz' ) ] ), zdz_team_file_overrides() );
                if ( is_wp_error( $att_id ) ) {
                    wp_send_json_error( $att_id->get_error_message() );
                }
            }
        } else {
            $att_id = media_handle_upload( 'photo', 0, zdz_team_file_post( [ 'post_title' => __( 'Photo of the work', 'zorderz' ) ] ), zdz_team_file_overrides() );
            if ( is_wp_error( $att_id ) ) {
                wp_send_json_error( $att_id->get_error_message() );
            }
        }

        // Keep it in the shared media library too, with the customer's name, for everyone. When that fails the photo
        // still goes on the receipt.
        $library_media_id = $this->mirror_upload_to_library( $att_id, $exif_provenance );

        wp_send_json_success( [
            'url'        => wp_get_attachment_url( $att_id ),
            'thumbnail'  => wp_get_attachment_image_url( $att_id, 'thumbnail' ),
            'id'         => $att_id,
            // The ZDZ_User_Media row id (0 when not mirrored), so the UI can
            // confirm "saved to the shared library" when it lands.
            'library_id' => (int) $library_media_id,
        ] );
    }

    /**
     * When and where a photo was taken, from the picture's own EXIF; each is null when the file does not say.
     *
     * @param string $path Absolute path to the original uploaded image.
     * @return array{captured_at:?string,gps_lat:?float,gps_lng:?float}
     */
    private function read_exif_provenance( string $path ): array {
        $out = [ 'captured_at' => null, 'gps_lat' => null, 'gps_lng' => null ];

        if ( ! function_exists( 'exif_read_data' ) || ! is_readable( $path ) ) {
            return $out;
        }
        // exif_read_data only reads JPEG/TIFF; HEIC/PNG/WEBP simply yield false.
        $exif = @exif_read_data( $path );
        if ( ! is_array( $exif ) ) {
            return $out;
        }

        // Capture time: prefer DateTimeOriginal, then DateTimeDigitized, then DateTime.
        foreach ( [ 'DateTimeOriginal', 'DateTimeDigitized', 'DateTime' ] as $k ) {
            if ( ! empty( $exif[ $k ] ) ) {
                // EXIF format is "Y:m:d H:i:s"; normalize to MySQL datetime.
                $ts = strtotime( str_replace( ':', '-', substr( (string) $exif[ $k ], 0, 10 ) ) . substr( (string) $exif[ $k ], 10 ) );
                if ( $ts ) { $out['captured_at'] = gmdate( 'Y-m-d H:i:s', $ts ); break; }
            }
        }

        // GPS, when present (degrees/minutes/seconds rationals → decimal).
        if ( ! empty( $exif['GPSLatitude'] ) && ! empty( $exif['GPSLongitude'] ) ) {
            $lat = $this->exif_gps_to_decimal( $exif['GPSLatitude'], $exif['GPSLatitudeRef'] ?? 'N' );
            $lng = $this->exif_gps_to_decimal( $exif['GPSLongitude'], $exif['GPSLongitudeRef'] ?? 'E' );
            if ( $lat !== null ) $out['gps_lat'] = $lat;
            if ( $lng !== null ) $out['gps_lng'] = $lng;
        }

        return $out;
    }

    /** Convert an EXIF GPS coordinate (array of "num/den" rationals + ref) to a signed decimal. */
    private function exif_gps_to_decimal( $coord, string $ref ): ?float {
        if ( ! is_array( $coord ) || count( $coord ) < 3 ) return null;
        $parts = [];
        foreach ( array_slice( $coord, 0, 3 ) as $piece ) {
            if ( is_string( $piece ) && strpos( $piece, '/' ) !== false ) {
                list( $n, $d ) = array_map( 'floatval', explode( '/', $piece, 2 ) );
                $parts[] = $d ? ( $n / $d ) : 0.0;
            } else {
                $parts[] = (float) $piece;
            }
        }
        $dec = $parts[0] + ( $parts[1] / 60 ) + ( $parts[2] / 3600 );
        $ref = strtoupper( substr( trim( $ref ), 0, 1 ) );
        if ( $ref === 'S' || $ref === 'W' ) $dec = -$dec;
        return round( $dec, 7 );
    }

    /**
     * Save an uploaded photo in the shared media library (ZDZ_User_Media), for everyone. The customer of the job the
     * person chose comes with the upload (customer_name, customer_id) and is written in the photo's title, its
     * description and meta_json.receipt, so the photo is found by customer. Never throws.
     *
     * @param int   $att_id          WP attachment id of the (web-friendly) upload.
     * @param array $exif_provenance Result of read_exif_provenance() on the original.
     * @return int  ZDZ_User_Media row id, or 0.
     */
    private function mirror_upload_to_library( int $att_id, array $exif_provenance ): int {
        if ( $att_id <= 0
            || ! class_exists( 'ZDZ_User_Media' )
            || ! method_exists( 'ZDZ_User_Media', 'save' ) ) {
            return 0;
        }

        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) return 0;

        // Customer tag from the selected job (sent with the upload by widget.js).
        $customer_name = isset( $_POST['customer_name'] )
            ? sanitize_text_field( wp_unslash( (string) $_POST['customer_name'] ) ) : '';
        $customer_id = isset( $_POST['customer_id'] )
            ? sanitize_text_field( wp_unslash( (string) $_POST['customer_id'] ) ) : '';
        $customer_name = trim( $customer_name );

        $file_url  = (string) wp_get_attachment_url( $att_id );
        if ( $file_url === '' ) return 0;
        $thumb_url = (string) ( wp_get_attachment_image_url( $att_id, 'large' ) ?: $file_url );
        // The name the file came with (the stored one is random), for whoever reads the media library.
        $filename  = isset( $_FILES['photo']['name'] ) && is_string( $_FILES['photo']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['photo']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ajax_upload_photo() checked the nonce before it calls this
        $filename  = $filename !== '' ? $filename : wp_basename( $file_url );

        /* translators: %s: the customer's name */
        $title = $customer_name !== '' ? sprintf( __( 'Work · %s', 'zorderz' ), $customer_name ) : __( 'Photo of the work', 'zorderz' );
        $description = $customer_name !== ''
            /* translators: %s: the customer's name */
            ? sprintf( __( 'Photo of the work, uploaded in Receipts for %s.', 'zorderz' ), $customer_name )
            : __( 'Photo of the work, uploaded in Receipts.', 'zorderz' );

        $meta = [
            'receipt' => array_filter( [
                'customer'    => $customer_name,
                'customer_id' => $customer_id,
                'uploaded_at' => current_time( 'mysql' ),
                'source'      => 'zorderz',
            ], static function ( $v ) { return $v !== '' && $v !== null; } ),
        ];

        $save_args = [
            'user_id'          => $user_id,
            'file_url'         => $file_url,
            'thumbnail_url'    => $thumb_url,
            'filename'         => $filename,
            'media_type'       => 'photo',
            'source_app'       => 'zorderz',
            'source_ref'       => $customer_id !== '' ? ( 'customer:' . $customer_id ) : 'receipt-upload',
            'title'            => $title,
            'description'      => $description,
            // For everyone in the company (Media's "Everyone").
            'privacy'          => 'public',
            'wp_attachment_id' => $att_id,
            'meta'             => $meta,
        ];

        // Without a time of its own, the library uses the time of the upload.
        if ( ! empty( $exif_provenance['captured_at'] ) ) {
            $save_args['captured_at'] = $exif_provenance['captured_at'];
        }
        if ( $exif_provenance['gps_lat'] !== null && $exif_provenance['gps_lng'] !== null ) {
            $save_args['gps_lat'] = $exif_provenance['gps_lat'];
            $save_args['gps_lng'] = $exif_provenance['gps_lng'];
        }

        try {
            $row = ZDZ_User_Media::save( $save_args );
            return ( is_array( $row ) && ! empty( $row['id'] ) ) ? (int) $row['id'] : 0;
        } catch ( \Throwable $e ) {
            error_log( '[zorderz] mirror_upload_to_library failed: ' . $e->getMessage() );
            return 0;
        }
    }

    /* =====================================================================
       AJAX — GENERATE RECEIPT
       ===================================================================== */

    public function ajax_generate() {
        $this->zrcpt_clean_output_buffer();
        if ( ! is_user_logged_in() || ! wp_verify_nonce( $_POST['_nonce'] ?? '', self::NONCE_ACTION ) ) {
            wp_send_json_error( 'Security check failed.', 403 );
        }
        if ( ! self::user_can_access() ) {
            wp_send_json_error( 'You are not allowed to do that.', 403 );
        }

        /* --- Validate --- */
        $install_date_raw = sanitize_text_field( $_POST['install_date'] ?? '' );
        $invoice_url      = esc_url_raw( $_POST['invoice_url'] ?? '' );
        $photo_json       = stripslashes( $_POST['photo_data'] ?? '[]' );
        $photo_items      = json_decode( $photo_json, true );
        if ( ! is_array( $photo_items ) ) $photo_items = [];

        if ( empty( $install_date_raw ) ) wp_send_json_error( 'Choose the date of the work.' );
        // Without a photo only where the business allows it, and only when somebody chose that for this very receipt.
        $no_photos = ! $photo_items && ! empty( self::get_options()['without_photos'] ) && '1' === sanitize_key( wp_unslash( $_POST['no_photos'] ?? '' ) );
        if ( empty( $photo_items ) && ! $no_photos ) {
            wp_send_json_error( 'No photos selected. Choose a photo set from your library, or upload photos manually.' );
        }

        // The invoice found by lookup: with one, no invoice file is needed.
        $lookup_json      = stripslashes( $_POST['lookup_data'] ?? '' );
        $lookup_data      = $lookup_json ? json_decode( $lookup_json, true ) : null;
        $has_lookup       = is_array( $lookup_data ) && ! empty( $lookup_data['number'] );
        $has_invoice_file = ! empty( $_FILES['invoice_file']['tmp_name'] );
        // The grade and colour that somebody picked for a material. A choice that is no longer there stops here: on Auto
        // the receipt could state another one than was picked.
        $picks = ZRCPT_Grades::picks( isset( $_POST['material'] ) ? map_deep( wp_unslash( $_POST['material'] ), 'sanitize_text_field' ) : [], ZRCPT_Receipt_Builder::configured_cards() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value through sanitize_text_field(), and picks() keeps only the ids of this business's own grades and colours
        if ( null === $picks ) {
            wp_send_json_error( __( 'The grades or colors of a material were changed after this page was opened. Load the page again and pick once more.', 'zorderz' ) );
        }

        if ( ! $has_invoice_file && ! $has_lookup ) wp_send_json_error( 'Find a job via lookup first (or upload an invoice file).' );

        // INVOICES ONLY. The documents this receipt is made from (one, or several combined): each must be an invoice,
        // whatever the page offered. An estimate is a proposal and never becomes a receipt.
        $invoice_set_json = stripslashes( $_POST['invoice_set'] ?? '' );
        $invoice_set      = $invoice_set_json ? json_decode( $invoice_set_json, true ) : [];
        if ( ! is_array( $invoice_set ) ) $invoice_set = [];

        $invoice_numbers_json = stripslashes( $_POST['invoice_numbers'] ?? '' );
        $invoice_numbers      = $invoice_numbers_json ? json_decode( $invoice_numbers_json, true ) : [];
        if ( ! is_array( $invoice_numbers ) ) $invoice_numbers = [];

        if ( $has_lookup ) {
            $types_to_check = [];
            if ( ! empty( $invoice_set ) ) {
                foreach ( $invoice_set as $doc ) {
                    $types_to_check[] = strtolower( (string) ( $doc['type'] ?? '' ) );
                }
            } else {
                $types_to_check[] = strtolower( (string) ( $lookup_data['type'] ?? '' ) );
            }
            foreach ( $types_to_check as $t ) {
                if ( $t !== 'invoice' ) {
                    wp_send_json_error(
                        'Receipts can only be generated from invoices, not estimates. '
                        . 'Invoice the job in the billing system, then generate the receipt.'
                    );
                }
            }
        }

        // The invoices this receipt is for, by their whole numbers (ZRCPT_Guards::doc_number()): what they are searched
        // by, what the receipt is found by later, and what a person reads. Falls back to the single lookup number.
        $source_invoice_numbers = ZRCPT_Guards::doc_numbers( $invoice_numbers );
        if ( empty( $source_invoice_numbers ) && $has_lookup ) {
            $source_invoice_numbers = ZRCPT_Guards::doc_numbers( [ $lookup_data['number'] ?? '' ] );
        }

        /* --- Format date --- */
        $ts = strtotime( $install_date_raw );
        if ( ! $ts ) wp_send_json_error( 'Invalid date.' );
        $install_date = self::work_date_text( $ts );

        /* --- Collect photo URLs --- */
        // A library photo that is on another published receipt is refused here, whatever the page offered. This job's own
        // receipt does not count: making it again keeps its photos.
        $used_index     = self::get_used_media_index( $source_invoice_numbers );
        $seen           = [];
        $taken          = self::collect_photos( $photo_items, $used_index, $seen );
        $photo_urls     = $taken['urls'];
        $photo_ids      = $taken['uploaded']; // uploaded here: they are filed under the receipt
        $library_ids    = $taken['library'];  // from the library: they stay where they are
        $used_rejected  = $taken['used'];
        $unknown_photos = $taken['unknown'];  // sent by an address that is no file of the library: the house check refuses them

        if ( empty( $photo_urls ) && $used_rejected > 0 ) {
            wp_send_json_error(
                'Those photos are already on another receipt and can’t be reused. '
                . 'Take or upload photos of this job, then generate.'
            );
        }

        if ( empty( $photo_urls ) && ! $no_photos ) {
            error_log( 'ZRCPT GEN REFUSED: no file found for any of ' . count( $photo_items ) . ' photos.' );
            wp_send_json_error( 'The files of these photos were not found. Upload the photos again, then generate.' );
        }

        // Photos of how it looked before the work, when there are any: read like the others, and never one that is among
        // them already. A receipt made again without a word about them keeps those it has.
        $before_items = json_decode( wp_unslash( $_POST['before_photo_data'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; collect_photos() takes ids and addresses only
        $before_items = is_array( $before_items ) ? $before_items : [];
        $before_clear = '1' === sanitize_key( wp_unslash( $_POST['before_clear'] ?? '' ) );
        $before_kept  = ! $before_items && ! $before_clear ? $this->before_photos_of( $source_invoice_numbers ) : [];
        $before       = self::collect_photos( $before_kept ?: $before_items, $used_index, $seen );
        if ( $before_items && ! $before['urls'] && $before['used'] > 0 ) {
            wp_send_json_error( __( 'The before photos are already on another receipt and cannot be used again. Choose others, or take the before photos off, then generate.', 'zorderz' ) );
        }

        // A photo that opens for its people only is not opened for a customer by somebody who may not see it himself.
        $foreign = ZRCPT_Own_Files::not_theirs( array_merge( $photo_urls, $before['urls'] ), array_filter( array_map( function ( $number ) { return (int) ( $this->receipt_for_invoice( $number )['post_id'] ?? 0 ); }, $source_invoice_numbers ) ) );
        if ( $foreign > 0 ) {
            /* translators: %d: a number of photos */
            wp_send_json_error( sprintf( _n( '%d of these photos is one you cannot see yourself, so you cannot put it on a receipt. Ask whose it is to share it with you, or choose others.', '%d of these photos are ones you cannot see yourself, so you cannot put them on a receipt. Ask whose they are to share them with you, or choose others.', $foreign, 'zorderz' ), $foreign ) );
        }

        /* --- An invoice uploaded as a file (read by the Ai only when the lookup gave no count) --- */
        $upload = null;
        if ( $has_invoice_file ) {
            $upload = $this->prepare_invoice_upload( $_FILES['invoice_file'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the name goes through sanitize_file_name() and the type through a fixed list in prepare_invoice_upload(); nothing else of it is used
            if ( is_wp_error( $upload ) ) {
                wp_send_json_error( $upload->get_error_message() );
            }
        } elseif ( $has_lookup && ! empty( $lookup_data['invoice_url'] ) && empty( $invoice_url ) ) {
            $invoice_url = esc_url_raw( $lookup_data['invoice_url'] );
        }
        $orig_name = $upload ? (string) $upload['name'] : 'Invoice-' . ( $lookup_data['number'] ?? 'lookup' ) . '.txt';

        /* --- The photos' addresses on the page --- */
        // On the image CDN's address when the business has one (Business Profile), else on this site's.
        $page_photo_urls  = $this->photo_urls_for_page( $photo_urls );
        $page_before_urls = $this->photo_urls_for_page( $before['urls'] );

        // The invoices themselves, asked of the billing system here: their lines, their customer, and whether they are
        // paid. What the page sent about them is not evidence.
        $authoritative_lines = [];
        $primary_invoice_id  = 0;  // the first invoice's id in the billing system, for its customer link
        $invoice_ids         = []; // every invoice's: number(string) => id(int)
        $payment_sources     = []; // each invoice's status and amounts, for the invoice panel (ZRCPT_Finalize)
        // ONE CUSTOMER. The first invoice kept fixes the receipt's customer; a later one of another customer, or of one
        // that cannot be told, is left out. When receipts are for one kind of work, invoices without it are left out too
        // (unless that would leave none). fb_add_receipt_link() checks the customer once more before it writes the link.
        $found_docs = [];
        $kept_docs  = []; // the invoices this receipt is made from, as the billing system gave them
        foreach ( $source_invoice_numbers as $inv_no ) {
            $f = $this->fb_find_invoice( $inv_no );
            if ( $f ) {
                $found_docs[ (string) $inv_no ] = $f;
            }
        }
        $tag_only  = zrcpt_receipt_item_tag() !== '';
        $partition = ZRCPT_Guards::partition_invoices(
            array_map( static function ( $f ) { return (array) $f['doc']; }, $found_docs ),
            $tag_only,
            [ $this, 'invoice_matches_item_tag' ]
        );
        $primary_customer_id = (string) $partition['anchor'];
        if ( ! empty( $partition['kept'] ) ) {
            $source_invoice_numbers = array_values( array_unique( array_merge(
                $partition['kept'],
                // a number that did not resolve stays (nothing is known against it)
                array_values( array_diff( $source_invoice_numbers, array_keys( $found_docs ) ) )
            ) ) );
        }
        if ( $partition['dropped_tag'] || $partition['dropped_customer'] || $partition['fail_open'] ) {
            error_log( 'ZRCPT GUARDS: kept=[' . implode( ',', $partition['kept'] )
                . '] dropped_untagged=[' . implode( ',', $partition['dropped_tag'] )
                . '] dropped_other_customer=[' . implode( ',', $partition['dropped_customer'] ) . ']'
                . ( $partition['fail_open'] ? ' (no invoice carried the tag: kept them)' : '' ) );
        }
        foreach ( $partition['kept'] as $inv_no ) {
            $found = $found_docs[ $inv_no ] ?? null;
            if ( $found && ! empty( $found['doc'] ) ) {
                $kept_docs[] = (array) $found['doc'];
                $this_id     = (int) ( $found['doc']['invoiceid'] ?? $found['doc']['id'] ?? 0 );
                if ( $this_id > 0 ) { $invoice_ids[ (string) $inv_no ] = $this_id; }
                if ( ! $primary_invoice_id ) {
                    $primary_invoice_id = $this_id;
                }
                $payment_sources[] = $this->fb_payment_source( (array) $found['doc'], $inv_no );
                if ( ! empty( $found['doc']['lines'] ) && is_array( $found['doc']['lines'] ) ) {
                    foreach ( $found['doc']['lines'] as $ln ) {
                        $authoritative_lines[] = $ln;
                    }
                }
            }
        }
        // Nothing found above (the list of source invoices can come through empty): once more, by the lookup's own number,
        // so the receipt still has its lines, its customer and its invoice's link.
        if ( ! $found_docs && $has_lookup ) {
            $fallback_no = ZRCPT_Guards::doc_number( $lookup_data['number'] ?? '' );
            if ( $fallback_no !== '' ) {
                $found = $this->fb_find_invoice( $fallback_no );
                if ( $found ) {
                    $found_docs[ $fallback_no ] = $found;
                    $kept_docs[]                = (array) $found['doc'];
                    $primary_invoice_id         = (int) ( $found['doc']['invoiceid'] ?? $found['doc']['id'] ?? 0 );
                    if ( $primary_invoice_id > 0 ) { $invoice_ids[ (string) $fallback_no ] = $primary_invoice_id; }
                    if ( $primary_customer_id === '' ) {
                        $primary_customer_id = trim( (string) ( $found['doc']['customerid'] ?? '' ) );
                    }
                    $payment_sources[] = $this->fb_payment_source( (array) $found['doc'], $fallback_no );
                    if ( ! empty( $found['doc']['lines'] ) && is_array( $found['doc']['lines'] ) ) {
                        $authoritative_lines = $found['doc']['lines'];
                    }
                    if ( empty( $source_invoice_numbers ) ) {
                        $source_invoice_numbers = [ $fallback_no ];
                    }
                }
            }
        }

        // Every invoice the receipt is for must be one the billing system has just confirmed. Without one of them its
        // count, its customer and whether it is paid are unknown, and the page's word for them is not evidence.
        $unconfirmed = array_values( array_diff( $source_invoice_numbers, array_map( 'strval', array_keys( $found_docs ) ) ) );
        if ( $has_lookup && ( $unconfirmed || ! $kept_docs ) ) {
            $unconfirmed = $unconfirmed ?: [ sanitize_text_field( (string) $lookup_data['number'] ) ];
            error_log( 'ZRCPT GEN REFUSED: not confirmed by the billing system: [' . implode( ',', $unconfirmed ) . ']' );
            wp_send_json_error( sprintf(
                /* translators: %s: invoice numbers, for example "#1001, #1002" */
                _n( 'The billing system did not confirm invoice %s just now, so this receipt was not made. Try again in a minute.', 'The billing system did not confirm invoices %s just now, so this receipt was not made. Try again in a minute.', count( $unconfirmed ), 'zorderz' ),
                '#' . implode( ', #', $unconfirmed )
            ) );
        }
        if ( empty( $authoritative_lines ) && $has_lookup ) {
            $authoritative_lines = $lookup_data['lines'] ?? []; // an invoice the billing system has without its lines
        }

        // Which house? A photo the system is not sure of, and nobody has answered for, stops the receipt here, whatever
        // the picker showed. It comes before anything is read by the Ai, written, or asked of the billing system again:
        // asking for an invoice's customer link can mark that invoice as sent.
        $shown_address = $has_lookup && is_scalar( $lookup_data['customer_detail']['address'] ?? '' ) ? trim( (string) ( $lookup_data['customer_detail']['address'] ?? '' ) ) : '';
        $house_address = $this->house_address( $kept_docs, $primary_customer_id, $shown_address );
        $vouched       = json_decode( sanitize_text_field( wp_unslash( $_POST['vouched_media_ids'] ?? '[]' ) ), true );
        $house_check   = ZRCPT_Houses::check( array_merge( $library_ids, $photo_ids, $before['library'], $before['uploaded'] ), $unknown_photos + $before['unknown'], $house_address, $source_invoice_numbers, is_array( $vouched ) ? $vouched : [], (int) get_current_user_id(), $primary_customer_id );
        if ( empty( $house_check['ok'] ) ) {
            error_log( 'ZRCPT which house: generate refused - ' . wp_json_encode( $house_check['counts'] ) );
            // with the address the photos were checked against: the picker places them by it again, to be answered for
            wp_send_json_error( [ 'message' => (string) $house_check['message'], 'house_address' => $house_address ] );
        }
        $job_address = $house_address !== '' ? $house_address : $shown_address; // what the receipt prints

        // The unit count, from the billing system's own lines. No count and an uploaded invoice: the picture is read.
        $unit_count   = $this->compute_unit_count( $authoritative_lines );
        $from_picture = ( null !== $upload && $unit_count <= 0 );

        // The invoice's own customer link (the billing system's "share via link", which opens without signing in) goes
        // on the receipt, in place of whatever address the request carried.
        if ( $primary_invoice_id > 0 ) {
            $share = $this->fb_get_share_link( $primary_invoice_id );
            if ( $share !== '' ) {
                $invoice_url = $share;
            }
        }

        // The primary invoice's customer-facing share link goes on the invoice panel (ZRCPT_Finalize); a receipt that
        // covers several invoices also lists one "View invoice #N" link per invoice. Only a
        // customer-facing link is used, never the internal staff /#/invoice/ view, and the share
        // URL is kept verbatim (esc_url_raw would strip the fragment that makes it work).
        $invoice_links = []; // number => customer-facing link
        if ( count( $source_invoice_numbers ) > 1 ) {
            foreach ( $source_invoice_numbers as $inv_no ) {
                $num = (string) $inv_no;
                $iid = $invoice_ids[ $num ] ?? 0;
                $url = '';
                if ( $iid > 0 && $iid === $primary_invoice_id && $invoice_url !== '' ) {
                    $url = $invoice_url;
                } elseif ( $iid > 0 ) {
                    $url = $this->fb_get_share_link( $iid );
                }
                if ( $url !== '' && strpos( $url, '#/invoice/' ) === false ) { // the primary's may be an address typed by hand
                    $invoice_links[ $num ] = $url;
                }
            }
            error_log( sprintf(
                'ZRCPT COMBO LINKS: invoices=[%s] resolved_links=%d',
                implode( ',', $source_invoice_numbers ), count( $invoice_links )
            ) );
        }

        // One log line of what the receipt is made from: counts and ids, never a customer's detail.
        error_log( sprintf(
            'ZRCPT GEN PRE: invoice_numbers=[%s] authoritative_lines=%d unit_count=%d primary_invoice_id=%d has_lookup=%s invoice_url=%s',
            implode( ',', $source_invoice_numbers ),
            count( $authoritative_lines ),
            $unit_count,
            $primary_invoice_id,
            $has_lookup ? 'yes' : 'no',
            ( $invoice_url !== '' ? 'yes' : 'no' )
        ) );

        /* --- The receipt, built here from the job's facts (ZRCPT_Receipt_Builder) --- */
        // Only after every photo passed the house check above. A looked-up invoice needs no Ai; an uploaded one is read
        // by it first (ZRCPT_Invoice_Reader). Neither ever sees a photo of the work, a link or a price to place.
        $checks = [];
        if ( $from_picture ) {
            $read = ZRCPT_Invoice_Reader::read( (string) $upload['b64'], (string) $upload['ext'], (int) get_current_user_id(), $this->reader_options() );
            if ( is_wp_error( $read ) ) {
                self::log_refusal( 'generate', $read );
                wp_send_json_error( $read->get_error_message() );
            }
            $facts  = $this->picture_facts( $read, $job_address );
            $checks = ZRCPT_Invoice_Reader::checks( $read, $job_address );
        } else {
            $said  = $has_lookup ? $this->note_texts( $lookup_data, $authoritative_lines ) : [ 'notes' => '', 'older_notes' => '', 'beside_lines' => [] ];
            $facts = $said + $this->job_facts( $authoritative_lines, $job_address, implode( ' ', array_merge( $said['beside_lines'], [ $said['notes'], $said['older_notes'] ] ) ) );
        }
        $receipt = $this->build_receipt_or_fail( [
            'heading'       => self::heading(),
            'install_date'  => $install_date,
            'photo_urls'    => $page_photo_urls,
            'no_photos'     => $no_photos,
            'invoice_links' => $invoice_links,
            'closing_line'  => (string) zrcpt_document_convention( 'closing_line', '' ),
            'colour'        => $this->color_from_prep( $has_lookup ? $lookup_data : [], $primary_customer_id, $install_date_raw ),
            'picks'         => $picks,
            'cut'           => $this->cut_from_prep( $has_lookup ? $lookup_data : [], $primary_customer_id, $install_date_raw ),
            'list_lines'    => ! empty( self::get_options()['list_lines'] ),
        ] + $facts, 'generate' );
        $html       = (string) base64_decode( $receipt['html_base64'] );
        $unit_count = $receipt['total_units'];

        // The full-size photos and the invoice panel, which says "Payment in Full" only when the billing system's own
        // facts do. Added before the page is stored, so an approval covers them too.
        if ( class_exists( 'ZRCPT_Finalize' ) ) {
            $gallery_urls = $this->extract_receipt_photos( $html );
            if ( empty( $gallery_urls ) ) { $gallery_urls = $photo_urls; }
            $html = ZRCPT_Finalize::finalize_html( $html, [
                'photo_urls'      => $gallery_urls,
                'before_urls'     => $page_before_urls,
                'invoice_url'     => $invoice_url,
                'invoice_numbers' => $source_invoice_numbers,
                'payment_sources' => $payment_sources,
            ] );
            // Only a sanitized page is ever stored: the review shows it on this site's own origin.
            $html = ZRCPT_Finalize::sanitize( $html );
            $receipt['html_base64'] = base64_encode( $html );
        }

        /* --- Create / UPDATE WordPress page --- */
        $slug  = sanitize_title( $receipt['vanity_slug'] );
        /* translators: %s: the short address of the job */
        $title = sprintf( __( 'Receipt · %s', 'zorderz' ), $receipt['address_short'] );

        // An invoice that already has a receipt keeps it: the page is updated and its link stays the same.
        $page = $this->create_receipt_page( $slug, $html, $title, $receipt, $source_invoice_numbers );
        if ( is_wp_error( $page ) ) wp_send_json_error( $page->get_error_message() );

        $post_id = $page['post_id'];

        // Its own files: what its link may hand out, and nothing else its page may name.
        ZRCPT_Own_Files::put( $post_id, array_merge( $photo_urls, $before['urls'] ), $invoice_url );

        /* --- A receipt made again ---
         * What was approved, and what the customer got, was the page as it was. So an update that changes the page takes
         * the approval back, and turns "sent" into "previously sent" (_prev_sent_at): the new page needs an approval and a
         * send of its own. The log of what was sent (_send_log) stays whole.
         */
        if ( ! empty( $page['updated'] ) ) {
            $new_hash      = hash( 'sha256', $html );
            $approved_hash = (string) get_post_meta( $post_id, '_approved_html_hash', true );
            $was_approved  = ( (string) get_post_meta( $post_id, '_approved_at', true ) !== '' );
            if ( $was_approved && ( $approved_hash === '' || ! hash_equals( $approved_hash, $new_hash ) ) ) {
                $this->invalidate_approval( $post_id );
                error_log( 'ZRCPT REDO: post_id=' . $post_id . ' — prior approval invalidated (content changed).' );
            }
            $sent_at = (string) get_post_meta( $post_id, '_sent_at', true );
            if ( $sent_at !== '' ) {
                update_post_meta( $post_id, '_prev_sent_at', $sent_at );
                delete_post_meta( $post_id, '_sent_at' );
                delete_post_meta( $post_id, '_sent_to' );
                delete_post_meta( $post_id, '_sent_by_user_id' );
                delete_post_meta( $post_id, '_sent_by_name' );
                error_log( 'ZRCPT REDO: post_id=' . $post_id . ' — previous send (' . $sent_at . ') archived; the redo needs approve + re-send.' );
            }
        }

        // What somebody picked for a material: making this receipt again starts from it. One that has left the list since cannot
        // be picked again by itself: the form stood at Auto, and the reviewer is told.
        $gone = ZRCPT_Grades::gone( get_post_meta( $post_id, ZRCPT_Grades::META, true ), ZRCPT_Receipt_Builder::configured_cards() );
        if ( $gone ) {
            /* translators: %s: names of grades or colors that were taken off a list */
            $checks[] = sprintf( __( 'This receipt was made before with a grade or a color that is not in your list any more: %s. Look at what it says now, or pick it and make the receipt again.', 'zorderz' ), ZRCPT_Receipt_Builder::join( $gone ) );
        }
        if ( $picks ) {
            update_post_meta( $post_id, ZRCPT_Grades::META, $picks );
        } else {
            delete_post_meta( $post_id, ZRCPT_Grades::META );
        }
        // What somebody has to look at: whoever opens this receipt later is told as well, each as far as their account goes.
        $look = ZRCPT_Grades::to_keep( $receipt['materials'] );
        if ( $look ) {
            update_post_meta( $post_id, ZRCPT_Grades::LOOK_META, $look );
        } else {
            delete_post_meta( $post_id, ZRCPT_Grades::LOOK_META );
        }

        /* --- The receipt's photos ---
         * Those uploaded for it are filed under it. Those from the library stay where they are; the receipt only keeps
         * which ones it used. */
        foreach ( $photo_ids as $pid ) {
            wp_update_post( [ 'ID' => $pid, 'post_parent' => $post_id ] );
        }
        if ( ! empty( $library_ids ) ) {
            update_post_meta( $post_id, '_source_media_ids', array_values( array_unique( $library_ids ) ) );
        } else {
            delete_post_meta( $post_id, '_source_media_ids' ); // made again without them: they are free for another receipt
        }

        foreach ( $before['uploaded'] as $pid ) {
            wp_update_post( [ 'ID' => $pid, 'post_parent' => $post_id ] );
        }
        if ( $before['order'] ) {
            update_post_meta( $post_id, self::BEFORE_META, $before['order'] );
        } else {
            delete_post_meta( $post_id, self::BEFORE_META );
        }

        /* --- The customer's email address, for sending later ---
         * Read here, on the server, from the billing system, or else from the CRM, by the customer's id. An address the
         * page sent is never used: it could have been changed to send the receipt to somebody else. The address is never
         * sent to the page either: whoever approves the receipt does not see it. */
        $verified_email = '';
        $verified_src   = 'none';
        $cust_id_hint   = 0;
        if ( is_array( $lookup_data ) ) {
            $cust_id_hint = (int) ( $lookup_data['customer_id'] ?? 0 );
        }

        // 1) The billing system's client, by id.
        if ( $cust_id_hint > 0 && class_exists( 'ZRCPT_FreshBooks' ) ) {
            try {
                $fb_v = new ZRCPT_FreshBooks();
                if ( $fb_v->is_ready() ) {
                    $client_v = $fb_v->get_client( $cust_id_hint );
                    $fb_email = is_array( $client_v ) ? sanitize_email( (string) ( $client_v['email'] ?? '' ) ) : '';
                    if ( $fb_email !== '' && is_email( $fb_email ) ) {
                        $verified_email = $fb_email;
                        $verified_src   = 'freshbooks';
                    }
                }
            } catch ( \Throwable $e ) {
                error_log( 'ZRCPT: FreshBooks email re-fetch failed for client ' . $cust_id_hint . ': ' . $e->getMessage() );
            }
        }

        // 2) The CRM's lead of this customer.
        if ( $verified_email === '' && class_exists( 'ZRCPT_Nutshell' ) ) {
            try {
                $ns_v = new ZRCPT_Nutshell();
                if ( method_exists( $ns_v, 'is_ready' ) && $ns_v->is_ready() && method_exists( $ns_v, 'find_lead_for_customer' ) ) {
                    // The name only finds the lead; the address is the CRM's own.
                    $name_key = is_array( $lookup_data ) ? (string) ( $lookup_data['customer_name'] ?? '' ) : '';
                    $lead_v = $ns_v->find_lead_for_customer( [ 'name' => $name_key ] );
                    $ns_email = '';
                    if ( is_array( $lead_v ) ) {
                        $ns_email = (string) ( $lead_v['email']
                            ?? ( is_array( $lead_v['emails'] ?? null ) ? ( $lead_v['emails'][0] ?? '' ) : '' )
                            ?? '' );
                    }
                    $ns_email = sanitize_email( $ns_email );
                    if ( $ns_email !== '' && is_email( $ns_email ) ) {
                        $verified_email = $ns_email;
                        $verified_src   = 'nutshell';
                    }
                }
            } catch ( \Throwable $e ) {
                error_log( 'ZRCPT: Nutshell email re-fetch failed: ' . $e->getMessage() );
            }
        }

        if ( $verified_email !== '' ) {
            update_post_meta( $post_id, '_customer_email', $verified_email );
            update_post_meta( $post_id, '_customer_email_source', $verified_src );
        } else {
            // None on record: Send then says so. Nobody is asked to type one.
            delete_post_meta( $post_id, '_customer_email' );
            update_post_meta( $post_id, '_customer_email_source', 'none' );
        }

        // The name is only for the greeting and the lists.
        if ( is_array( $lookup_data ) && ! empty( $lookup_data['customer_name'] ) ) {
            update_post_meta( $post_id, '_customer_name', sanitize_text_field( (string) $lookup_data['customer_name'] ) );
        }

        // The receipt's billing customer: the invoice's link line is written again later, and only on this customer's
        // invoices.
        if ( $primary_customer_id !== '' ) {
            update_post_meta( $post_id, '_fb_customer_id', $primary_customer_id );
        }
        // Every invoice it was made from, one row each, so a receipt for several is found by any of them.
        if ( ! empty( $source_invoice_numbers ) ) {
            delete_post_meta( $post_id, '_fb_doc_numbers' );
            foreach ( $source_invoice_numbers as $num ) {
                add_post_meta( $post_id, '_fb_doc_numbers', $num, false );
            }
            update_post_meta( $post_id, '_fb_doc_number', $source_invoice_numbers[0] );
            update_post_meta( $post_id, '_fb_numbers_whole', '1' ); // numbers_are_whole()
        }

        /* --- Upload hi-res invoice image --- */
        if ( $upload ) {
            $hires = $this->make_hires_invoice( $upload['tmp'], $upload['ext'], $upload['name'] );
            if ( $hires && ! is_wp_error( $hires ) ) {
                $media_id = $this->upload_to_media_library( $hires['path'], $hires['name'], $post_id );
                if ( ! is_wp_error( $media_id ) ) {
                    update_post_meta( $post_id, '_invoice_media_id', $media_id );
                }
            }
        }

        /* --- The receipt's link on each of its invoices --- */
        $fb_result = $this->fb_link_receipt(
            $post_id,
            $page['permalink'],
            $orig_name,
            $receipt,
            $source_invoice_numbers,
            $primary_customer_id
        );

        // The one line that answers "did this work?": which post was written, whether it was an
        // update, the count, where the facts came from and whether the invoice was linked. No
        // customer link goes into a log: whoever reads it could open the receipt or the invoice.
        error_log( sprintf(
            'ZRCPT GEN SUMMARY: post_id=%d updated=%s link=%s unit_count=%d facts=%s share_link=%s fb_linked=%s',
            $post_id,
            ! empty( $page['updated'] ) ? 'yes' : 'no(new)',
            self::receipt_share_url( $post_id ) !== '' ? 'yes' : 'no',
            $unit_count,
            $from_picture ? 'picture' : 'lookup',
            ( $fb_result['share_link'] ?? get_post_meta( $post_id, '_fb_share_link', true ) ) ? 'yes' : 'no',
            $fb_result['linked'] ? 'yes' : ( 'no:' . ( $fb_result['error'] ?: 'unknown' ) )
        ) );

        if ( empty( $page['updated'] ) ) {
            zrcpt_usage( 'receipt_generated', (int) $post_id ); // a new receipt: one made again is not counted
        }

        wp_send_json_success( [
            'permalink'     => $page['permalink'],
            'post_id'       => $post_id,
            'address'       => $receipt['address_short'],
            'install_date'  => $receipt['install_date'],
            'units_text'         => $receipt['unit_summary'] ?? '',
            'photo_count'   => count( $photo_urls ),
            // the grade and colour it states, by material: only for a business that has them
            'materials'     => array_values( array_filter( array_map( static function ( $m ) { return $m['text'] !== '' ? $m['title'] . ': ' . $m['text'] : ''; }, $receipt['materials'] ), 'strlen' ) ),
            'vanity_slug'   => $receipt['vanity_slug'],
            'fb_linked'     => $fb_result['linked'],
            'fb_doc_type'   => $fb_result['doc_type'],
            'fb_doc_number' => $fb_result['doc_number'],
            'fb_error'      => $fb_result['error'],
            // did it replace a receipt that was there?
            'updated'       => ! empty( $page['updated'] ),
            'state'         => $this->get_approval_state( $post_id ),
            // What to check before approving (a fact the receipt could not be sure of, never a
            // guess), and whether the invoice was looked up or read from a picture.
            'warnings'      => ZRCPT_Receipt_Builder::warnings( $receipt, $from_picture, $checks, ZRCPT_Grades::may_see( get_current_user_id() ) ),
            'built_by'      => $from_picture ? 'picture' : 'lookup',
        ] );
    }

    /* =====================================================================
       THE RECEIPT IS BUILT HERE
       ---------------------------------------------------------------------
       ZRCPT_Receipt_Builder makes the words and ZRCPT_Writer the page, on this
       site, with no Ai. Only an invoice uploaded as a file is read by the Ai
       (ZRCPT_Invoice_Reader), and only when the lookup gave no count. A refusal
       is one plain sentence on screen and one log line of codes.
       ===================================================================== */

    /**
     * An uploaded invoice, checked and ready: { b64, ext, name, tmp }. A photo is turned upright and made a JPEG of at
     * most 1600 pixels when this server can do that (HEIC included); otherwise it goes as it is.
     *
     * @return array|WP_Error
     */
    private function prepare_invoice_upload( array $file ) {
        $name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
        $ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        $tmp  = (string) ( $file['tmp_name'] ?? '' );
        if ( ! in_array( $ext, [ 'pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'heif' ], true ) ) {
            return new \WP_Error( 'zrcpt_upload_type', __( 'That kind of file cannot be used. Upload the invoice as a PDF, JPEG, PNG, WebP or HEIC.', 'zorderz' ) );
        }
        if ( (int) ( $file['size'] ?? 0 ) > 15 * 1024 * 1024 ) {
            return new \WP_Error( 'zrcpt_upload_size', __( 'That file is too large (15 MB at most).', 'zorderz' ) );
        }
        if ( $ext !== 'pdf' && class_exists( 'Imagick' ) ) {
            try {
                $im = new \Imagick();
                $im->readImage( $tmp );
                $im->autoOrient(); // upright before anything else
                $im->setImageFormat( 'jpeg' );
                $im->setImageCompressionQuality( 80 );
                $im->stripImage();
                if ( $im->getImageWidth() > 1600 || $im->getImageHeight() > 1600 ) {
                    $im->thumbnailImage( 1600, 1600, true );
                }
                $small = (string) $im->getImageBlob();
                $im->clear();
                if ( $small !== '' ) {
                    return [ 'b64' => base64_encode( $small ), 'ext' => 'jpeg', 'name' => pathinfo( $name, PATHINFO_FILENAME ) . '.jpg', 'tmp' => $tmp ];
                }
            } catch ( \Throwable $e ) {
                error_log( 'ZRCPT: an uploaded invoice picture could not be resized; it is used as it is.' );
            }
        }
        $raw = (string) file_get_contents( $tmp );
        if ( $raw === '' ) {
            return new \WP_Error( 'zrcpt_upload_empty', __( 'That file could not be opened. Upload the invoice again.', 'zorderz' ) );
        }
        return [ 'b64' => base64_encode( $raw ), 'ext' => $ext, 'name' => $name, 'tmp' => $tmp ];
    }

    /**
     * The files of the photos a page chose: { urls, uploaded: ids, library: ids, order: every id as it came, used: how many
     * are on another receipt, unknown: how many are no file of the library }.
     *
     * $seen holds what was taken so far. A list that comes after the first one never takes a photo that is in it: not by
     * its number, not by its address, and not a second copy of the same file.
     */
    private static function collect_photos( array $items, array $used_index, array &$seen ): array {
        $out    = [ 'urls' => [], 'uploaded' => [], 'library' => [], 'order' => [], 'used' => 0, 'unknown' => 0 ];
        $second = (bool) $seen;
        foreach ( $items as $item ) {
            $item = (array) $item;
            $url  = '';
            $id   = (int) ( $item['id'] ?? 0 );
            $list = ! empty( $item['library'] ) ? 'library' : 'uploaded';
            $unknown = false;
            if ( ! empty( $item['id'] ) ) {
                if ( 'library' === $list && $id > 0 && isset( $used_index[ $id ] ) ) {
                    $out['used']++;
                    continue;
                }
                $file = get_post_meta( $id, '_wp_attached_file', true );
                if ( $file ) {
                    $uploads = wp_upload_dir();
                    $url = trailingslashit( $uploads['baseurl'] ) . $file;
                }
                if ( ! $url ) {
                    $url = wp_get_attachment_url( $id );
                }
            }

            // No file by its id: the address the page sent, and the library's own record of that file, so it is checked
            // like every other photo.
            if ( empty( $url ) && ! empty( $item['url'] ) && is_string( $item['url'] ) ) {
                $url = $item['url'];
                $at  = function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( (string) preg_replace( '/[?#].*$/', '', $url ) ) : 0;
                if ( $at > 0 && isset( $used_index[ $at ] ) ) {
                    $out['used']++;
                    continue;
                }
                if ( $at > 0 ) {
                    if ( ! empty( $item['id'] ) && $id !== $at ) {
                        $out[ $list ][] = $id; // the number that has no file is checked too, and refused
                    }
                    $id   = $at;
                    $list = 'library';
                } else {
                    $unknown = true;
                }
            }

            if ( empty( $url ) ) {
                if ( ! empty( $item['id'] ) ) {
                    $out[ $list ][] = $id;
                }
                continue;
            }

            // Normalize: relative → absolute, https
            if ( strpos( $url, '/' ) === 0 ) {
                $url = rtrim( home_url(), '/' ) . $url;
            }
            $url = ZRCPT_Guards::photo_address( $url, home_url( '/' ) );

            $marks = [ 'url:' . strtolower( (string) preg_replace( '/[?#].*$/', '', $url ) ) ];
            $path  = $id > 0 && ! $unknown ? (string) get_attached_file( $id ) : '';
            if ( $path !== '' && is_file( $path ) && is_readable( $path ) ) {
                $marks[] = 'file:' . md5_file( $path );
            }
            if ( $second && array_intersect_key( array_flip( $marks ), $seen ) ) {
                continue;
            }
            $seen += array_fill_keys( $marks, true );
            if ( $unknown ) {
                $out['unknown']++;
            }
            if ( $id > 0 && ( ! $unknown || ! empty( $item['id'] ) ) ) {
                $out[ $list ][] = $id;
                $out['order'][] = $id;
            }
            $out['urls'][] = $url;
        }
        return $out;
    }

    /** The before photos of the receipt that these invoices have already, as collect_photos() reads them. */
    private function before_photos_of( array $invoice_numbers ): array {
        foreach ( $invoice_numbers as $number ) {
            $has = $this->receipt_for_invoice( $number );
            if ( $has && ! empty( $has['post_id'] ) ) {
                $ids = array_filter( array_map( 'intval', (array) get_post_meta( (int) $has['post_id'], self::BEFORE_META, true ) ) );
                return array_values( array_map( static function ( $id ) { return [ 'id' => $id, 'library' => true ]; }, $ids ) );
            }
        }
        return [];
    }

    /** The photos' addresses as the page shows them: on the image CDN when the business has one, as they are otherwise. */
    private function photo_urls_for_page( array $urls ): array {
        $cdn = self::cdn_base_url();
        if ( $cdn === '' ) {
            return array_values( $urls );
        }
        $site    = rtrim( home_url(), '/' );
        $origins = array_merge( [ $site ], $this->photo_alt_origins( $site ) );
        return array_values( array_map( static function ( $url ) use ( $cdn, $origins ) {
            foreach ( $origins as $origin ) {
                if ( $origin !== '' && strpos( (string) $url, $origin ) === 0 ) {
                    return $cdn . substr( (string) $url, strlen( $origin ) );
                }
            }
            return $url;
        }, $urls ) );
    }

    /**
     * A looked-up job as the builder takes it. The count is compute_unit_count()'s, the one every receipt uses; the kinds
     * are given beside it only when they make up the whole of it.
     */
    public function job_facts( array $lines, string $address, string $notes = '' ): array {
        $tag   = zrcpt_receipt_item_tag();
        $count = $this->compute_unit_count( $lines );
        return [
            'address'     => $address,
            'lines'       => $lines,
            'count'       => $count,
            'count_words' => $count > 0 ? zrcpt_count_phrase( $tag, $count ) : '',
            'parts'       => $this->unit_parts( $lines, $count ),
            'units'       => self::units_word( $tag ),
            'item'        => $tag,
            'items'       => $this->named_items( $lines, $notes ),
            'notes'       => $notes,
            'picture'     => false,
        ];
    }

    /** An uploaded invoice's fields as the builder takes them, with this business's own unit word. */
    private function picture_facts( array $read, string $job_address ): array {
        $facts = ZRCPT_Invoice_Reader::facts( $read, $job_address );
        $tag   = zrcpt_receipt_item_tag();
        return $facts + [
            'count_words' => $facts['count'] > 0 ? zrcpt_count_phrase( $tag, $facts['count'] ) : '',
            'units'       => self::units_word( $tag ),
            'item'        => $tag,
            'items'       => $this->named_items( $facts['lines'] ),
        ];
    }

    /** The unit word, plural: the receipt's own item's, else the business's neutral one. */
    public static function units_word( string $tag ): string {
        if ( $tag !== '' && class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'count_meta' ) ) {
            $word = trim( (string) ( ZDZ_Item_Engine::count_meta( $tag )['unit_noun_plural'] ?? '' ) );
            if ( $word !== '' ) {
                return $word;
            }
        }
        return zrcpt_unit_noun( true );
    }

    /**
     * The count by kind, as phrases ("8 lamps", "4 shelves"): only when every counted line names a kind of the catalog,
     * there are at least two, each has a unit word of its own, and together they are the whole count. Otherwise none, and
     * the receipt gives the total.
     *
     * @return string[]
     */
    private function unit_parts( array $lines, $total ): array {
        if ( $total <= 0 || ! zrcpt_catalog_has_kinds() ) {
            return [];
        }
        $by = $this->units_by_kind( $lines );
        if ( isset( $by[''] ) ) {
            return [];
        }
        $by = array_filter( $by );
        if ( count( $by ) < 2 || abs( array_sum( $by ) - $total ) > 0.005 ) {
            return [];
        }
        $out   = [];
        $words = [];
        foreach ( $by as $kind => $n ) {
            $phrase  = zrcpt_count_phrase( (string) $kind, $n );
            $out[]   = $phrase;
            $words[] = zrcpt_count_phrase( (string) $kind, 2 );
        }
        return count( array_unique( $words ) ) === count( $words ) ? $out : [];
    }

    /**
     * The catalog items the invoice's lines name: [ { id, label, own } ]. A line is the only evidence that something was
     * used; a note can only say which kind of it (a note's more specific child of an item a line names), never add an
     * item. `own` marks what the receipt is about: its item tag and anything under it or, with no tag set, the units the
     * catalog counts. An empty catalog names nothing.
     *
     * @return array<int,array{id:string,label:string,own:bool}>
     */
    private function named_items( array $lines, string $notes = '' ): array {
        $text = ZRCPT_Receipt_Builder::line_text( $lines );
        if ( $text === '' || ! class_exists( 'ZDZ_Item_Engine' ) || ! method_exists( 'ZDZ_Item_Engine', 'match_all' ) ) {
            return [];
        }
        $tag   = zrcpt_receipt_item_tag();
        $noted = trim( $notes ) !== '' ? (array) ZDZ_Item_Engine::match_all( $notes ) : [];
        $out   = [];
        foreach ( (array) ZDZ_Item_Engine::match_all( $text ) as $item ) {
            $id = is_array( $item ) ? (string) ( $item['id'] ?? '' ) : '';
            if ( $id === '' || isset( $out[ $id ] ) ) {
                continue;
            }
            $own  = $tag !== ''
                ? ( strpos( $id, $tag ) === 0 || (string) ( $item['subtype'] ?? '' ) === $tag )
                : ! empty( $item['countable'] );
            $emit = $item;
            foreach ( $noted as $n ) {
                $nid = is_array( $n ) ? (string) ( $n['id'] ?? '' ) : '';
                if ( $nid !== '' && $nid !== $id && strpos( $nid, $id ) === 0 ) {
                    $emit = $n;
                    break;
                }
            }
            $label = trim( (string) ( $emit['display_name'] ?? '' ) );
            $out[ $id ] = [
                'id'    => (string) $emit['id'],
                'label' => $label !== '' ? $label : (string) ( $emit['subtype'] ?? '' ),
                'own'   => $own,
            ];
        }
        return array_values( $out );
    }

    /**
     * Words that may add a detail to something the lines already name, matched against the business's own cards and catalog
     * and never printed themselves: { notes: the notes of the work that the form shows, older_notes: the rest of the
     * customer's record in the CRM, which is asked only when a match could change the receipt, beside_lines: the invoice's
     * reference and description }. A note is a line.
     */
    private function note_texts( array $lookup_data, array $lines ): array {
        $sent = json_decode( wp_unslash( (string) ( $_POST['install_notes'] ?? '' ) ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ajax_generate() verified the nonce; the words are only matched, never stored or shown
        $text = static function ( $n ): string {
            $n = is_array( $n ) ? ( $n['content'] ?? $n['note'] ?? $n['body'] ?? '' ) : $n;
            return is_scalar( $n ) ? trim( (string) preg_replace( '/[ \t]+/', ' ', (string) $n ) ) : '';
        };
        $work   = array_filter( array_map( $text, is_array( $sent ) ? $sent : [] ), 'strlen' );
        $older  = [];
        $useful = false;
        foreach ( ZRCPT_Receipt_Builder::configured_cards() as $card ) {
            $useful = $useful || ! empty( $card['pairs'] ) || ! empty( $card['grades'] ) || ! empty( $card['colours'] );
        }
        if ( ( $useful || $this->named_items( $lines ) ) && class_exists( 'ZRCPT_Nutshell' ) ) {
            try {
                $ns = new ZRCPT_Nutshell();
                if ( $ns->is_ready() ) {
                    $detail = (array) ( $lookup_data['customer_detail'] ?? [] );
                    $lead   = $ns->find_lead_for_customer( [
                        'name'            => $lookup_data['customer_name'] ?? '',
                        'email'           => $detail['email'] ?? '',
                        'phone'           => $detail['phone'] ?? '',
                        'estimate_number' => $lookup_data['number'] ?? '',
                    ] );
                    $older = array_filter( array_map( $text, is_array( $lead ) ? (array) ( $lead['notes'] ?? [] ) : [] ), 'strlen' );
                }
            } catch ( \Throwable $e ) {
                error_log( 'ZRCPT: the CRM notes could not be read: ' . $e->getMessage() );
            }
        }
        $facts = [ (string) ( $lookup_data['reference'] ?? '' ), (string) ( $lookup_data['description'] ?? '' ) ];
        return [ 'notes' => implode( "\n", $work ), 'older_notes' => implode( "\n", array_diff( $older, $work ) ), 'beside_lines' => array_values( array_filter( array_map( 'trim', $facts ), 'strlen' ) ) ];
    }

    /** What the invoice reader is told about this business: its unit word, the kinds it counts, and which model may read. */
    private function reader_options(): array {
        $kinds = [];
        if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'count_categories' ) ) {
            foreach ( (array) ZDZ_Item_Engine::count_categories() as $meta ) {
                $kinds[] = (string) ( $meta['display_name'] ?? '' );
            }
        }
        return [
            'units'        => self::units_word( zrcpt_receipt_item_tag() ),
            'kinds'        => $kinds,
            'primary_only' => empty( self::get_options()['reader_any_provider'] ),
            'seconds'      => (int) apply_filters( 'zrcpt_invoice_read_seconds', ZRCPT_Invoice_Reader::SECONDS ),
        ];
    }

    /** Build the receipt from its facts, or end the request with a plain sentence and one log line. */
    private function build_receipt_or_fail( array $facts, string $path ): array {
        $receipt = ZRCPT_Receipt_Builder::build( $facts );
        if ( is_wp_error( $receipt ) ) {
            self::log_refusal( $path, $receipt );
            wp_send_json_error( ZRCPT_Receipt_Builder::refusal( $receipt ) );
        }
        return $receipt;
    }

    /** One log line per refusal: where, which kind and why, as codes. Never a customer detail. */
    private static function log_refusal( string $path, \WP_Error $e ): void {
        error_log( ZRCPT_Receipt_Builder::refusal_line( $path, $e, (int) get_current_user_id(), ZRCPT_VERSION ) );
    }

    /* =====================================================================
       TEST RECEIPTS (ZRCPT_Privacy_View)
       ---------------------------------------------------------------------
       The generator's road from the builder onward, on made-up data.
       ZRCPT_Privacy_View has checked who asks, the test Project, the photos
       (its own, on test Projects only), the count and the day's limit before
       any of these runs. Each one acts only on a TEST_POST_TYPE post. None of
       them reads or writes the billing system or the CRM, writes a link onto
       an invoice, reads the shop's record, runs the house check or touches a
       real receipt (a real generate never matches a test one: its own type).
       ===================================================================== */

    /**
     * Build one test receipt like a real one and store it as a NEW test receipt. Returns the reply's fields, or a
     * WP_Error whose code ZRCPT_Privacy_View says plainly.
     *
     * @param array $spec uid, project_id (text), project_code, customer (it carries the business's test mark), address,
     *                    install_date (Y-m-d), units, colour, picks, photos (each media_id, att_id, url, rels): all checked by
     *                    ZRCPT_Privacy_View::do_generate().
     */
    public function test_receipt_build( array $spec ) {
        $uid    = (int) ( $spec['uid'] ?? 0 );
        $units  = (int) ( $spec['units'] ?? 0 );
        $pid    = ZRCPT_Privacy_View::project_id( $spec['project_id'] ?? '' );
        $photos = array_values( array_filter( (array) ( $spec['photos'] ?? [] ), 'is_array' ) );
        $ts     = strtotime( (string) ( $spec['install_date'] ?? '' ) );
        if ( $uid <= 0 || $units <= 0 || $pid === '' || ! $photos || ! $ts ) {
            return new \WP_Error( 'pv', __( 'This test receipt is missing something. Start it again.', 'zorderz' ) );
        }
        $tag   = zrcpt_receipt_item_tag();
        $word  = self::units_word( $tag );
        $lines = [ [ 'name' => ucfirst( $word ), 'description' => '' ] ]; // the made-up invoice: one line, named by the unit word
        $urls  = array_values( array_filter( array_map( static function ( $ph ) {
            return ZRCPT_Guards::photo_address( (string) ( $ph['url'] ?? '' ), home_url( '/' ) );
        }, $photos ) ) );

        $receipt = ZRCPT_Receipt_Builder::build( [
            'heading'      => self::heading(),
            'install_date' => self::work_date_text( $ts ), // as the generator prints it
            'address'      => (string) ( $spec['address'] ?? '' ),
            'count'        => $units,
            'count_words'  => zrcpt_count_phrase( $tag, $units ),
            'units'        => $word,
            'lines'        => $lines,
            'item'         => $tag,
            'colour'       => (string) ( $spec['colour'] ?? '' ),
            'picks'        => (array) ( $spec['picks'] ?? [] ), // never what the shop cut: that is read by a real customer
            'photo_urls'   => $this->photo_urls_for_page( $urls ),
            'closing_line' => (string) zrcpt_document_convention( 'closing_line', '' ),
            'list_lines'   => ! empty( self::get_options()['list_lines'] ),
        ] );
        if ( is_wp_error( $receipt ) ) {
            return $receipt; // logged and said plainly by ZRCPT_Privacy_View
        }
        // No invoice, so no invoice panel. Then the same sanitizer as every receipt.
        $html = (string) base64_decode( $receipt['html_base64'] );
        $html = ZRCPT_Finalize::finalize_html( $html, [ 'photo_urls' => $this->extract_receipt_photos( $html ) ] );
        $html = ZRCPT_Finalize::sanitize( $html );
        if ( trim( $html ) === '' ) {
            return new \WP_Error( 'pv', __( 'Nothing on this receipt was safe to show. Make it again.', 'zorderz' ) );
        }

        // Always a NEW post of the test type, under a name of its own: nothing is matched, so nothing is updated.
        $address = sanitize_text_field( (string) $receipt['address_short'] );
        $post_id = self::save_without_link( [
            /* translators: %s: the short address on the test receipt */
            'post_title'   => sprintf( __( 'Test receipt · %s', 'zorderz' ), $address ),
            'post_content' => '',
            'post_status'  => 'publish',
            'post_type'    => self::TEST_POST_TYPE,
            'post_author'  => $uid,
            'post_name'    => 'test-' . bin2hex( random_bytes( 6 ) ),
        ] );
        if ( is_wp_error( $post_id ) || ! $post_id ) {
            return new \WP_Error( 'zrcpt_not_saved', '', [ 'why' => 'insert' ] );
        }
        $post_id = (int) $post_id;
        update_post_meta( $post_id, '_created_by', $uid );
        update_post_meta( $post_id, '_zrcpt_test', '1' );
        update_post_meta( $post_id, '_zrcpt_test_project', $pid ); // text, never a number
        update_post_meta( $post_id, '_zrcpt_test_project_code', sanitize_text_field( (string) ( $spec['project_code'] ?? '' ) ) );
        // The photos it was made from, with their files: what its page and its photo links may show (allowed_rels()).
        update_post_meta( $post_id, '_zrcpt_test_media', array_map( static function ( $ph ) {
            return [
                'media_id' => (int) ( $ph['media_id'] ?? 0 ),
                'att_id'   => (int) ( $ph['att_id'] ?? 0 ),
                'rels'     => array_values( array_filter( array_map( 'strval', (array) ( $ph['rels'] ?? [] ) ), 'strlen' ) ),
            ];
        }, $photos ) );
        $this->store_receipt_html( $post_id, $html, false );
        self::ensure_share_token( $post_id );
        update_post_meta( $post_id, '_address_short', $address );
        update_post_meta( $post_id, '_install_date', sanitize_text_field( (string) $receipt['install_date'] ) );
        update_post_meta( $post_id, '_vanity_slug', sanitize_title( (string) $receipt['vanity_slug'] ) );
        update_post_meta( $post_id, '_customer_name', sanitize_text_field( (string) ( $spec['customer'] ?? '' ) ) );
        update_post_meta( $post_id, '_customer_email_source', 'none' ); // never a customer's address: Send goes to the administrator
        error_log( sprintf( 'ZRCPT TEST RECEIPT: post_id=%d by uid %d from test project %s, %d photo(s), count=%d (nothing sent to billing or the CRM)', $post_id, $uid, $pid, count( $urls ), $units ) );

        return [
            'post_id'      => $post_id,
            'permalink'    => self::receipt_share_url( $post_id ),
            'address'      => $address,
            'install_date' => (string) $receipt['install_date'],
            'units_text'        => (string) ( $receipt['unit_summary'] ?? '' ),
            'photo_count'  => count( $urls ),
            'state'        => $this->get_approval_state( $post_id ),
        ];
    }

    /**
     * Review & Approve's view of a test receipt for the account: the page as its own link shows it to the account
     * (display_html), the hash of the STORED page (what an approval binds to: the account's view differs in its photo
     * addresses and in what the platform's mask codes) and its state.
     */
    public function test_receipt_detail( int $post_id ) {
        if ( ! self::is_test_receipt( $post_id ) ) {
            return new \WP_Error( 'pv', __( 'Receipt not found.', 'zorderz' ) );
        }
        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        if ( $html !== '' && ! $this->is_sanitized( $post_id, $html ) ) {
            $html = $this->sanitize_stored_receipt( $post_id, $html );
        }
        return [
            'post_id'      => $post_id,
            'title'        => (string) get_the_title( $post_id ),
            'address'      => (string) get_post_meta( $post_id, '_address_short', true ),
            'install_date' => (string) get_post_meta( $post_id, '_install_date', true ),
            'permalink'    => self::receipt_share_url( $post_id ),
            'display_html' => $html === '' ? '' : ZRCPT_Privacy_View::account_page( $post_id, $html ),
            'html_hash'    => $html === '' ? '' : hash( 'sha256', $html ),
            'state'        => $this->get_approval_state( $post_id ),
        ];
    }

    /**
     * Approve a test receipt: ajax_approve_receipt()'s rule and records (the stored page's hash must be the one it was
     * shown; who, when, from which address, a log line). Nothing is sent by it.
     */
    public function test_receipt_approve( int $post_id, int $uid, string $hash ) {
        $changed = __( 'The receipt changed since you opened it. Please re-open and review it again.', 'zorderz' );
        if ( ! self::is_test_receipt( $post_id ) ) {
            return new \WP_Error( 'pv', __( 'Receipt not found.', 'zorderz' ) );
        }
        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        if ( $html === '' ) {
            return new \WP_Error( 'pv', __( 'This receipt has no content to approve.', 'zorderz' ) );
        }
        $server_hash = hash( 'sha256', $html );
        if ( $hash === '' || ! hash_equals( $server_hash, $hash ) || ! $this->is_sanitized( $post_id, $html ) ) {
            return new \WP_Error( 'pv', $changed );
        }
        $user = get_userdata( $uid );
        $name = $user ? ( $user->display_name ?: $user->user_login ) : ( 'User #' . $uid );
        $now  = current_time( 'mysql' );
        update_post_meta( $post_id, '_approved_by_user_id', $uid );
        update_post_meta( $post_id, '_approved_by_name', sanitize_text_field( $name ) );
        update_post_meta( $post_id, '_approved_by_email', sanitize_email( $user ? (string) $user->user_email : '' ) );
        update_post_meta( $post_id, '_approved_at', $now );
        update_post_meta( $post_id, '_approved_ip', $this->client_ip() );
        update_post_meta( $post_id, '_approved_user_agent', substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 300 ) );
        update_post_meta( $post_id, '_approved_html_hash', $server_hash );
        $log   = get_post_meta( $post_id, '_approval_log', true );
        $log   = is_array( $log ) ? $log : [];
        $log[] = [ 'user_id' => $uid, 'name' => $name, 'at' => $now, 'ip' => $this->client_ip(), 'html_hash' => $server_hash ];
        update_post_meta( $post_id, '_approval_log', $log );
        error_log( sprintf( 'ZRCPT TEST APPROVE: post_id=%d by uid %d hash=%s', $post_id, $uid, substr( $server_hash, 0, 12 ) ) );
        return [
            'post_id' => $post_id,
            'message' => __( 'Test receipt approved. You can send it to your administrator now.', 'zorderz' ),
            'state'   => $this->get_approval_state( $post_id ),
        ];
    }

    /** May this test receipt be sent now? Approved, and its page unchanged since: true, or a WP_Error. */
    public function test_receipt_send_ready( int $post_id ) {
        if ( ! self::is_test_receipt( $post_id ) ) {
            return new \WP_Error( 'pv', __( 'Receipt not found.', 'zorderz' ) );
        }
        if ( (string) get_post_meta( $post_id, '_approved_at', true ) === '' ) {
            return new \WP_Error( 'not_approved', __( 'Approve the receipt before sending it.', 'zorderz' ) );
        }
        $html  = (string) get_post_meta( $post_id, '_receipt_html', true );
        $bound = (string) get_post_meta( $post_id, '_approved_html_hash', true );
        if ( $html === '' || $bound === '' || ! hash_equals( $bound, hash( 'sha256', $html ) ) ) {
            return new \WP_Error( 'stale_approval', __( 'This receipt changed after it was approved. Please review and approve it again before sending.', 'zorderz' ) );
        }
        return true;
    }

    /**
     * Send a test receipt to $to, the account's administrator (ZRCPT_Privacy_View took the address from that person's own
     * account: it is never typed and never sent back). The customer's email itself, with a TEST note on top and TEST in
     * the subject. Logged like a real send; the CRM is not told.
     */
    public function test_receipt_send( int $post_id, int $uid, string $to ) {
        $ready = $this->test_receipt_send_ready( $post_id );
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }
        $to = sanitize_email( $to );
        if ( $to === '' || ! is_email( $to ) ) {
            return new \WP_Error( 'pv', __( 'No administrator is chosen for this account yet, so a test receipt has nobody to go to.', 'zorderz' ) );
        }
        $address = (string) get_post_meta( $post_id, '_address_short', true );
        $first   = $this->customer_first_name( ZRCPT_Privacy_View::without_mark( (string) get_post_meta( $post_id, '_customer_name', true ) ) );
        $subject = __( 'TEST receipt from Privacy View', 'zorderz' ) . ( $address !== '' ? ' · ' . $address : '' );
        // the note has no colour of its own: a border in the text's colour, so it reads in a light and a dark mail app
        $note = '<div style="border:2px solid;border-radius:8px;padding:12px 14px;margin:0 0 16px;font-family:Arial,Helvetica,sans-serif;font-size:14px;"><strong>'
              . esc_html__( 'This is a TEST receipt.', 'zorderz' ) . '</strong> '
              . esc_html__( 'The Privacy View account made it from a test Project, and it was sent only to you. No customer received anything.', 'zorderz' ) . '</div>';
        $body = $this->build_receipt_email_html( $first, $address, self::receipt_share_url( $post_id ), self::receipt_file_url( $post_id, (string) get_post_meta( $post_id, '_receipt_html', true ) ) );
        $at   = stripos( $body, '<body' );
        $gt   = $at !== false ? strpos( $body, '>', $at ) : false;
        $body = $gt !== false ? substr( $body, 0, $gt + 1 ) . $note . substr( $body, $gt + 1 ) : $note . $body;

        $force = static function () { return 'text/html'; };
        add_filter( 'wp_mail_content_type', $force, 99 );
        $sent = wp_mail( $to, $subject, $body, [ 'From: ' . $this->receipt_from_name() . ' <' . $this->receipt_from_email() . '>', 'Content-Type: text/html; charset=UTF-8' ] );
        remove_filter( 'wp_mail_content_type', $force, 99 );
        if ( ! $sent ) {
            return new \WP_Error( 'mail_failed', __( 'The email could not be sent. Please try again later.', 'zorderz' ) );
        }
        $now  = current_time( 'mysql' );
        $user = get_userdata( $uid );
        $name = $user ? ( $user->display_name ?: $user->user_login ) : ( 'User #' . $uid );
        update_post_meta( $post_id, '_sent_at', $now );
        update_post_meta( $post_id, '_sent_to', $to ); // kept for the record; never sent to the account
        update_post_meta( $post_id, '_sent_by_user_id', $uid );
        update_post_meta( $post_id, '_sent_by_name', sanitize_text_field( $name ) );
        delete_post_meta( $post_id, '_prev_sent_at' );
        $log   = get_post_meta( $post_id, '_send_log', true );
        $log   = is_array( $log ) ? $log : [];
        $log[] = [ 'at' => $now, 'to' => $to, 'by' => $name, 'by_uid' => $uid, 'auto' => false, 'test' => true ];
        update_post_meta( $post_id, '_send_log', $log );
        error_log( sprintf( 'ZRCPT TEST SEND: post_id=%d to the account\'s administrator by uid %d (send #%d)', $post_id, $uid, count( $log ) ) );
        return [ 'post_id' => $post_id, 'message' => __( 'Sent to your administrator.', 'zorderz' ), 'state' => $this->get_approval_state( $post_id ) ];
    }

    /**
     * The units a job had, from the billing system's own lines, by one rule for every receipt: the lines that are units
     * (line_is_countable_unit()), each with its quantity and the count in its text, what was taken back taken off
     * (units_by_kind()). A whole number, or a fraction (2.5 yards); 0 when there is none.
     *
     * @return int|float
     */
    private function compute_unit_count( $lines ) {
        if ( ! is_array( $lines ) ) { return 0; }

        // A total written out in words on a line of quantity 1 ("Total of 24 items") is the count, instead of the sum of
        // the lines: the lines beside it say the same units again.
        $doc_total = self::detect_document_total(
            $lines, zrcpt_unit_noun( false ), zrcpt_unit_noun( true ), self::noncount_words()
        );
        if ( $doc_total > 0 ) {
            return $doc_total;
        }
        $n = round( array_sum( $this->units_by_kind( $lines ) ), 2 );
        return floor( $n ) === $n ? (int) $n : $n;
    }

    /**
     * The units of the lines, by the catalog kind each names ('' for a line that names none, which counts only while the
     * catalog is empty).
     *
     *   - A quantity of 0 is an option nobody took, whatever its text says: nothing.
     *   - A quantity below 0 is something taken back: it comes off its own kind.
     *   - An amount below 0 with a quantity above it is a piece taken back when it gives back the very price of one, else a
     *     price lowered, which is no unit.
     *   - No kind counts below 0.
     *
     * @return array<string,float> kind => units, only what is above 0
     */
    private function units_by_kind( array $lines ): array {
        $sold = $back = $each = $maybe = [];
        foreach ( $lines as $ln ) {
            if ( ! is_array( $ln ) ) { continue; }
            $name = trim( (string) ( $ln['name'] ?? '' ) );
            $desc = trim( (string) ( $ln['description'] ?? '' ) );
            if ( '' === $name . $desc || ! $this->line_is_countable_unit( $name, $desc ) ) { continue; }
            $n = $this->line_effective_count( $name, $desc, $ln['qty'] ?? '' );
            if ( 0.0 === $n ) { continue; }
            $kind   = zrcpt_catalog_has_kinds() ? zrcpt_count_classify( $this->line_label( $name, $desc ) ) : '';
            $money  = static function ( $m ) { $m = is_array( $m ) ? ( $m['amount'] ?? null ) : $m; return is_numeric( $m ) ? (float) $m : null; };
            $amount = $money( $ln['amount'] ?? null ) ?? (float) $money( $ln['unit_cost'] ?? null ) * ( is_numeric( $ln['qty'] ?? null ) ? (float) $ln['qty'] : 1.0 );
            $one    = (int) round( abs( $amount / $n ) * 100 );
            if ( $n < 0 ) {
                $back[ $kind ] = ( $back[ $kind ] ?? 0 ) - $n;
            } elseif ( $amount < -0.004 ) {
                $maybe[] = [ $kind, $n, $one ];
            } else {
                $sold[ $kind ]        = ( $sold[ $kind ] ?? 0 ) + $n;
                $each[ $kind ][ $one ] = true;
            }
        }
        foreach ( $maybe as list( $kind, $n, $one ) ) {
            if ( isset( $each[ $kind ][ $one ] ) || isset( $each[ $kind ][ $one - 1 ] ) || isset( $each[ $kind ][ $one + 1 ] ) ) {
                $back[ $kind ] = ( $back[ $kind ] ?? 0 ) + $n;
            }
        }
        foreach ( $sold as $kind => $n ) {
            $sold[ $kind ] = max( 0, $n - ( $back[ $kind ] ?? 0 ) );
        }
        return array_filter( $sold );
    }

    /** Words that make a line no unit: money, places and flat labour. Whole words: "fee" is not in "coffee". */
    private static function noncount_words(): array {
        return array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) apply_filters( 'zrcpt_noncount_line_tokens', [
            'discount', 'refund', 'credit', 'fee', 'tip', 'gratuity',
            'receipt', 'location', 'tax', 'taxes', 'installation included',
            'installation of', 'install of', 'labor', 'labour',
        ] ) ) ), 'strlen' ) );
    }

    /**
     * The total a line states in words: "total of N items", the unit word within two words of the number, so "total of
     * 100 kilos" is none unless kilos are the unit. A line with one of $noncount_tokens ("discount, total of 99") is
     * never read for one. The largest such total, or 0. Pure.
     *
     * @param array    $lines           Billing line items (arrays or strings).
     * @param string   $unit_singular   The item's unit noun, singular.
     * @param string   $unit_plural     The item's unit noun, plural.
     * @param string[] $noncount_tokens Words that disqualify a line, as whole words.
     * @return int
     */
    public static function detect_document_total( array $lines, string $unit_singular, string $unit_plural, array $noncount_tokens = [] ): int {
        $stem  = preg_quote( rtrim( $unit_plural, 's' ), '/' );
        $forms = array_values( array_unique( array_filter( [
            preg_quote( $unit_plural, '/' ),
            preg_quote( $unit_singular, '/' ),
            $stem !== '' ? $stem . 's?' : '',
        ] ) ) );
        if ( empty( $forms ) ) { return 0; }
        $noun = '(?:' . implode( '|', $forms ) . ')';

        $best = 0;
        foreach ( $lines as $ln ) {
            if ( is_array( $ln ) ) {
                $name = trim( (string) ( $ln['name'] ?? '' ) );
                $desc = trim( (string) ( $ln['description'] ?? '' ) );
                if ( $name !== '' && $desc !== '' && $desc !== $name ) {
                    $label = $name . ' — ' . $desc;
                } else {
                    $label = ( $name !== '' ) ? $name : $desc;
                }
            } else {
                $label = trim( (string) $ln );
            }
            if ( $label === '' ) { continue; }
            $hay = strtolower( $label );

            if ( ZRCPT_Receipt_Builder::has_word( $label, $noncount_tokens ) ) { continue; }

            // "total of N [one word] <noun>"
            if ( preg_match( '/\btotal\s+of\s+(\d{1,4})\s+(?:[a-z0-9\-]+\s+){0,1}' . $noun . '\b/i', $hay, $m ) ) {
                $n = (int) $m[1];
                if ( $n > $best ) { $best = $n; }
            }
        }
        return $best;
    }

    /**
     * What a line is called, for the count (compute_unit_count()) and the count by kind (unit_parts()):
     * its name, with its description when that says more.
     */
    private function line_label( string $name, string $desc ): string {
        $label = $name !== '' ? $name : $desc;
        if ( $name !== '' && $desc !== '' && $desc !== $name ) {
            $label = $name . ' — ' . $desc;
        }
        return $label;
    }

    /**
     * Is this line a unit of the job: a thing sold or done, and not money, a place, or flat labour (noncount_words())?
     *
     * Those words are looked for in what the line is called, as whole words, and in its description too unless the name
     * itself names something of the catalog ("Lamp", "tax included" is a lamp). With a catalog, a unit is a line that
     * names one of its countable kinds, and the receipt's own item when one is set. With an empty catalog, every other
     * line is a unit.
     */
    private function line_is_countable_unit( string $name, string $desc ): bool {
        $label  = $this->line_label( $name, $desc );
        $called = ZRCPT_Receipt_Builder::line_name( [ 'name' => $name, 'description' => $desc ] );
        $words  = self::noncount_words();
        if ( ZRCPT_Receipt_Builder::is_link_label( $called ) || ZRCPT_Receipt_Builder::has_word( $called, $words )
            || ( ZRCPT_Receipt_Builder::has_word( $label, $words ) && ( ! zrcpt_catalog_has_kinds() || zrcpt_count_classify( $called ) === '' ) ) ) {
            return false;
        }
        if ( zrcpt_catalog_has_kinds() ) {
            $kind = zrcpt_count_classify( $label );
            if ( $kind === '' ) {
                return false;
            }
            $tag = zrcpt_receipt_item_tag();
            if ( $tag !== '' ) {
                return ( $kind === $tag || strpos( $kind, $tag ) === 0 );
            }
            return true;
        }
        return $label !== '';
    }

    /**
     * The number of units a line says in words, or 0. An invoice line can sell a set at one price: its quantity is 1, and
     * the count stands in its text. The first of these wins, the name before the description:
     *
     *   1. a whole number alone in brackets: "Lamps (6)", never "(50%)" or "(10x20)"
     *   2. "qty 6", "quantity: 6"
     *   3. a number in front: "6 lamps", never a size ("6 ft", "6 10x20")
     *   4. "6x lamps", "lamps x6", never a size ("10x20")
     */
    private function parse_count_from_text( string $name, string $desc ): int {
        $texts = [ trim( $name ), trim( $desc ) ];

        // 1. In brackets.
        foreach ( $texts as $t ) {
            if ( $t !== '' && preg_match( '/\(\s*(\d{1,3})\s*\)/', $t, $m ) ) {
                return (int) $m[1];
            }
        }
        // 2. After "qty".
        foreach ( $texts as $t ) {
            if ( $t !== '' && preg_match( '/\bq(?:uantity|ty)\.?\s*[:#]?\s*(\d{1,3})\b/i', $t, $m ) ) {
                return (int) $m[1];
            }
        }
        // 3. In front, when what follows is no measure and no number.
        foreach ( $texts as $t ) {
            if ( $t !== '' && preg_match( '/^\s*(\d{1,3})\s+(\S+)/', $t, $m ) ) {
                $next = strtolower( trim( $m[2], '.,()"\'' ) );
                $units = [ 'in', 'inch', 'inches', 'ft', 'foot', 'feet', 'cm', 'mm', 'by', 'gauge', 'x' ];
                if ( $next !== ''
                    && ! in_array( $next, $units, true )
                    && ! preg_match( '/^\d/', $next )
                    && ! preg_match( '/^[x×]/iu', $next ) ) {
                    return (int) $m[1];
                }
            }
        }
        // 4. With an x, and no number on its other side.
        foreach ( $texts as $t ) {
            if ( $t === '' ) { continue; }
            if ( preg_match( '/\b(\d{1,3})\s*[x×](?!\s*\d)/iu', $t, $m ) ) {
                return (int) $m[1];
            }
            if ( preg_match( '/(?<![0-9x×])[x×]\s*(\d{1,3})\b/iu', $t, $m ) ) {
                return (int) $m[1];
            }
        }
        return 0;
    }

    /**
     * How many units one line speaks of: the count in its text (when present) times its quantity (a quantity of 2 on a
     * "Lamps (6)" line means two sets, 12 units). A quantity of 0 is 0 whatever the text says, one below 0 stays below 0,
     * a fraction stays a fraction. A line that states no quantity is its text's count, else 0.
     */
    private function line_effective_count( string $name, string $desc, $qty_raw ): float {
        $text_n = $this->parse_count_from_text( $name, $desc );
        if ( ! is_numeric( $qty_raw ) ) {
            return (float) $text_n;
        }
        return (float) $qty_raw * max( 1, $text_n );
    }

    /* =====================================================================
       FILE PROCESSING
       ===================================================================== */

    private function make_hires_invoice( $path, $ext, $orig_name ) {
        if ( $ext === 'pdf' && class_exists( 'Imagick' ) ) {
            try {
                $im = new \Imagick();
                $im->setResolution( 300, 300 );
                $im->readImage( $path . '[0]' );
                $im->setImageFormat( 'png' );
                $out = $path . '-hires.png';
                $im->writeImage( $out );
                $im->destroy();
                return [ 'path' => $out, 'name' => pathinfo( $orig_name, PATHINFO_FILENAME ) . '-hires.png' ];
            } catch ( \Exception $e ) { unset( $im ); }   // Imagick draws a PDF only where Ghostscript is: the file is kept as it came
        }
        if ( in_array( $ext, [ 'heic', 'heif' ], true ) && class_exists( 'Imagick' ) ) {
            try {
                $im = new \Imagick();
                $im->readImage( $path );
                $im->autoOrient();  // Fix rotation
                $im->setImageFormat( 'jpeg' );
                $im->setImageCompressionQuality( 95 );
                $out = $path . '-hires.jpg';
                $im->writeImage( $out );
                $im->destroy();
                return [ 'path' => $out, 'name' => pathinfo( $orig_name, PATHINFO_FILENAME ) . '-hires.jpg' ];
            } catch ( \Exception $e ) { unset( $im ); }   // as above
        }
        return [ 'path' => $path, 'name' => $orig_name ];
    }

    /* =====================================================================
       WORDPRESS INTEGRATION
       ===================================================================== */

    private function create_receipt_page( $slug, $html, $title, $meta, $invoice_numbers = [] ) {
        // One job, one receipt: when it has one already, that page is updated and keeps its link.
        $existing_id  = 0;
        $existing_post = null;

        // 1) By the invoice's number. A receipt that keeps only the digits of its numbers can be another
        //    invoice's (A-1001, B-1001): that one is used again only by the address, below.
        foreach ( (array) $invoice_numbers as $inv_no ) {
            $hit = $this->receipt_for_invoice( $inv_no );
            if ( $hit && $hit['exact'] ) {
                $existing_id = (int) $hit['post_id'];
                break;
            }
        }
        // 2) By the address, for a receipt with no invoice number of its own: the oldest page there, asked whether it is
        //    this job's (page_is_this_jobs()).
        $address_short  = (string) ( $meta['address_short'] ?? '' );
        $address_full   = trim( (string) ( $meta['address_full'] ?? '' ) );
        $canonical_slug = $this->canonical_address_slug( $address_short, $slug );
        if ( ! $existing_id && $canonical_slug !== '' ) {
            $existing_id = $this->find_receipt_by_address( $canonical_slug, $address_short, (array) $invoice_numbers, $address_full );
        }

        // 3) By the page's own name. Never with an empty one: WordPress adds no filter for name '', so the
        //    answer would be the newest receipt, and this job's page would overwrite another customer's.
        if ( ! $existing_id && (string) $slug !== '' ) {
            $by_slug = get_posts( [
                'post_type'      => self::POST_TYPE,
                'name'           => $slug,
                'posts_per_page' => 1,
                'post_status'    => 'any',
            ] );
            if ( ! empty( $by_slug ) && $this->page_is_this_jobs( (int) $by_slug[0]->ID, (array) $invoice_numbers, $address_full ) ) { $existing_id = (int) $by_slug[0]->ID; }
        }

        if ( $existing_id ) {
            $existing_post = get_post( $existing_id );
        } elseif ( $canonical_slug !== '' && ! $this->slug_is_free_or_owned( $canonical_slug, 0 ) ) {
            error_log( 'ZRCPT DEDUPE GUARD: the page at this address is another job\'s or another house\'s; making a new receipt for [' . implode( ',', array_map( 'strval', (array) $invoice_numbers ) ) . '].' );
        }

        $post_data = [
            'post_title'   => $title,
            'post_content' => '',
            'post_status'  => 'publish',
            'post_type'    => self::POST_TYPE,
        ];

        if ( $existing_id && $existing_post ) {
            // The page takes the address's own name when no other page has it, and keeps its name otherwise.
            $post_data['ID'] = $existing_id;
            $target_slug = $existing_post->post_name;
            if ( $canonical_slug !== '' && $this->slug_is_free_or_owned( $canonical_slug, $existing_id ) ) {
                $target_slug = $canonical_slug;
            }
            $post_data['post_name'] = $target_slug;
            $post_id = self::save_without_link( $post_data );
        } else {
            $post_data['post_name'] = ( $canonical_slug !== '' ) ? $canonical_slug : $slug;
            $post_id = self::save_without_link( $post_data );
        }
        if ( is_wp_error( $post_id ) ) return $post_id;

        // Sanitized at the write, stored byte-for-byte (update_post_meta() unslashes).
        $html = class_exists( 'ZRCPT_Finalize' ) ? ZRCPT_Finalize::sanitize( (string) $html ) : (string) $html;
        $this->store_receipt_html( (int) $post_id, $html, false );
        // Whoever made it first stays its maker.
        if ( ! get_post_meta( $post_id, '_created_by', true ) ) {
            update_post_meta( $post_id, '_created_by', get_current_user_id() );
        }
        self::ensure_share_token( $post_id );
        update_post_meta( $post_id, '_address_short', $meta['address_short'] ?? '' );
        if ( $address_full !== '' ) {
            update_post_meta( $post_id, '_address_full', $address_full );
        }
        update_post_meta( $post_id, '_install_date', $meta['install_date'] ?? '' );
        update_post_meta( $post_id, '_vanity_slug', $meta['vanity_slug'] ?? '' );

        // So that the next time it is found by its invoice, however the address is spelled then.
        if ( ! empty( $invoice_numbers ) ) {
            $have = (array) get_post_meta( $post_id, '_fb_doc_numbers', false );
            foreach ( array_diff( ZRCPT_Guards::doc_numbers( (array) $invoice_numbers ), $have ) as $inv_no ) {
                add_post_meta( $post_id, '_fb_doc_numbers', $inv_no, false );
            }
        }

        return [ 'post_id' => $post_id, 'permalink' => self::link_to_send( (int) $post_id ), 'updated' => (bool) $existing_id ];
    }

    /**
     * The name of the page at an address: "100 Example St." is "100-example-st". '' when nothing can be made of it.
     */
    private function canonical_address_slug( string $address_short, string $vanity_slug ): string {
        $vs = sanitize_title( $vanity_slug );
        // Without the number WordPress adds to a name that is taken (-2, -3): one or two digits, so a postcode stays.
        $vs = preg_replace( '/-(?:[1-9]|[1-9][0-9])$/', '', $vs );
        if ( $vs !== '' ) {
            return $vs;
        }
        return sanitize_title( $address_short );
    }

    /**
     * The receipt at an address that this job may update: the OLDEST one whose name is the address's own (or that name
     * with a number after it), or whose street line is the same, and that page_is_this_jobs() accepts; 0 when none is.
     * The oldest first, because that is the page the customer's link and bookmarks already open.
     */
    private function find_receipt_by_address( string $canonical_slug, string $address_short, array $invoice_numbers, string $address_full ): int {
        if ( $canonical_slug === '' ) { return 0; }

        // 1) By its name.
        $candidates = get_posts( [
            'post_type'      => self::POST_TYPE,
            'post_status'    => [ 'publish', 'private', 'draft' ],
            'posts_per_page' => 50,
            'orderby'        => 'ID',
            'order'          => 'ASC', // oldest first → the canonical page
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ] );
        $slug_re = '/^' . preg_quote( $canonical_slug, '/' ) . '(?:-[0-9]+)?$/';
        foreach ( $candidates as $receipt_id ) {
            $p = get_post( $receipt_id );
            if ( $p && preg_match( $slug_re, $p->post_name ) && $this->page_is_this_jobs( (int) $receipt_id, $invoice_numbers, $address_full ) ) {
                return (int) $receipt_id;
            }
        }

        // 2) By its street line.
        if ( $address_short !== '' ) {
            $by_addr = get_posts( [
                'post_type'      => self::POST_TYPE,
                'post_status'    => [ 'publish', 'private', 'draft' ],
                'posts_per_page' => 50,
                'orderby'        => 'ID',
                'order'          => 'ASC',
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_query'     => [
                    [ 'key' => '_address_short', 'value' => $address_short, 'compare' => '=' ],
                ],
            ] );
            foreach ( $by_addr as $receipt_id ) {
                if ( $this->page_is_this_jobs( (int) $receipt_id, $invoice_numbers, $address_full ) ) { return (int) $receipt_id; }
            }
        }

        return 0;
    }

    /**
     * May this job take over a page found only by its address or its name? Two jobs at one place: a page bound to other
     * invoices is another job's, and its customer already has the link. The same street line in another town: when both
     * whole addresses are known they must be the same house. A page too many does no harm; writing over another
     * customer's page does.
     */
    private function page_is_this_jobs( int $post_id, array $invoice_numbers, string $address_full ): bool {
        if ( ! ZRCPT_Guards::reuse_allowed( false, self::numbers_of( $post_id ), $invoice_numbers, ! self::numbers_are_whole( $post_id ) ) ) {
            return false;
        }
        $kept = trim( (string) get_post_meta( $post_id, '_address_full', true ) );
        return $kept === '' || $address_full === '' || ZRCPT_Houses::norm( $kept ) === ZRCPT_Houses::norm( $address_full ) || ZRCPT_Houses::same_address( $kept, $address_full );
    }

    /**
     * Is this page name free, or $owner_id's own?
     */
    private function slug_is_free_or_owned( string $slug, int $owner_id ): bool {
        $holders = get_posts( [
            'post_type'      => self::POST_TYPE,
            'name'           => $slug,
            'post_status'    => [ 'publish', 'private', 'draft' ],
            'posts_per_page' => 2,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ] );
        if ( empty( $holders ) ) { return true; }
        if ( count( $holders ) === 1 && (int) $holders[0] === $owner_id ) { return true; }
        return false;
    }

    /**
     * zdz_team_file_ids: the pictures that hang under a receipt or that one names, whether or not the media store has a
     * row for them. (WordPress shows a picture under a published post to everybody, and a receipt is one.)
     */
    public static function team_files( $mine, $ids ) {
        global $wpdb;
        $mine = is_array( $mine ) ? $mine : [];
        $ids  = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
        if ( ! $ids ) {
            return $mine;
        }
        $in    = implode( ',', $ids );
        $types = [ self::POST_TYPE, self::TEST_POST_TYPE ];
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $ids and $in are whole numbers cast above
        $under = $wpdb->get_col( $wpdb->prepare( "SELECT a.ID FROM {$wpdb->posts} a INNER JOIN {$wpdb->posts} r ON r.ID = a.post_parent WHERE a.ID IN ({$in}) AND r.post_type IN (%s, %s)", $types ) );
        $named = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_invoice_media_id' AND meta_value IN ('" . implode( "','", $ids ) . "')" );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
        return array_merge( $mine, (array) $under, (array) $named );
    }

    private function upload_to_media_library( $file_path, $filename, $parent = 0 ) {
        if ( ! function_exists( 'media_handle_sideload' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $tmp = wp_tempnam( $filename );
        copy( $file_path, $tmp );
        $att_id = media_handle_sideload( [ 'name' => zdz_team_file_name( $filename ), 'tmp_name' => $tmp ], $parent, sanitize_text_field( pathinfo( $filename, PATHINFO_FILENAME ) ), zdz_team_file_post() );
        if ( is_wp_error( $att_id ) ) @unlink( $tmp );
        return $att_id;
    }

    /* =====================================================================
       HELPERS
       ===================================================================== */

    private static function defaults() {
        return [ 'cdn_base_url' => '', 'list_lines' => 1, 'reader_any_provider' => 0, 'photo_route' => 'camera', 'photo_days' => ZRCPT_Media::LOOKBACK_DAYS, 'without_photos' => 0 ];
    }

    /** This app's options (its settings page; the item tag comes from a pack or a filter). */
    public static function get_options() {
        return wp_parse_args( get_option( self::OPTION_KEY, [] ), self::defaults() );
    }

    /**
     * What Prep may know this job by besides its invoice's number: the estimate that invoice was made from, by the site's own
     * copy of the billing system. None without that copy.
     *
     * @return string[]
     */
    private static function estimate_keys( string $invoice_number ): array {
        global $wpdb;
        if ( $invoice_number === '' || ! class_exists( 'ZANA_Ledger_Store' ) ) {
            return [];
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the ledger's own table names; the numbers are placeholders
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT i.invoice_id, e.estimate_number FROM ' . ZANA_Ledger_Store::table( 'invoices' ) . ' i LEFT JOIN ' . ZANA_Ledger_Store::table( 'estimates' ) . ' e ON e.estimate_id = i.estimate_id AND i.estimate_id > 0 WHERE i.invoice_number IN ( %s, %s ) AND i.vis_state <> 1 LIMIT 2', $invoice_number, ltrim( $invoice_number, '0' ) ), ARRAY_A );
        $n    = is_array( $rows ) && count( $rows ) === 1 ? (string) $rows[0]['estimate_number'] : ''; // a number that two invoices carry says nothing
        return trim( $n ) !== '' ? [ trim( $n ), 'est:' . trim( $n ) ] : [];
    }

    /** The end of the day the work was done, in whatever time zone, for what cannot be of it any more; 0 when it is no day. */
    private static function end_of_day( string $install_date ): int {
        $t = $install_date !== '' ? strtotime( $install_date ) : false;
        return $t ? $t + 2 * DAY_IN_SECONDS : 0;
    }

    /**
     * The colour the shop recorded for this job in Prep (ZPREP_Plan_Preview::cut_color_for(): by the document number, else
     * what all of the customer's plans up to the work's day say). '' without Prep, without a record, or when the job was of
     * more than one colour.
     */
    private function color_from_prep( array $lookup_data, string $customer_id, string $install_date = '' ): string {
        if ( ! class_exists( 'ZPREP_Plan_Preview' ) || ! method_exists( 'ZPREP_Plan_Preview', 'cut_color_for' ) ) {
            return '';
        }
        $name = trim( (string) ( $lookup_data['customer_name'] ?? '' ) );
        if ( $name === '' ) {
            return '';
        }
        try {
            $c = (string) ZPREP_Plan_Preview::cut_color_for( $name, $customer_id !== '' ? $customer_id : trim( (string) ( $lookup_data['customer_id'] ?? '' ) ), trim( (string) ( $lookup_data['number'] ?? '' ) ), 0, self::end_of_day( $install_date ), self::estimate_keys( trim( (string) ( $lookup_data['number'] ?? '' ) ) ) );
        } catch ( \Throwable $e ) {
            return '';
        }
        return preg_match( '/^[a-z][a-z0-9 -]{0,30}$/', $c ) ? $c : '';
    }

    /**
     * The grades and colours the shop recorded for this job in Prep, by Prep's own names, the most of it first
     * (ZPREP_Plan_Preview::cut_for(), which also says how sure it is); both empty without Prep or a record. A plan made after
     * the work was done is no record of it. Asked only when a card has any.
     *
     * @return array{grade:string[],color:string[]}
     */
    private function cut_from_prep( array $lookup_data, string $customer_id, string $install_date = '' ): array {
        $none = [ 'grade' => [], 'color' => [] ];
        $name = trim( (string) ( $lookup_data['customer_name'] ?? '' ) );
        if ( $name === '' || ! ZRCPT_Grades::choices( ZRCPT_Receipt_Builder::configured_cards() ) || ! class_exists( 'ZPREP_Plan_Preview' ) || ! method_exists( 'ZPREP_Plan_Preview', 'cut_for' ) ) {
            return $none;
        }
        try {
            return (array) ZPREP_Plan_Preview::cut_for( $name, $customer_id !== '' ? $customer_id : trim( (string) ( $lookup_data['customer_id'] ?? '' ) ), trim( (string) ( $lookup_data['number'] ?? '' ) ), 0, self::end_of_day( $install_date ), self::estimate_keys( trim( (string) ( $lookup_data['number'] ?? '' ) ) ) ) + $none;
        } catch ( \Throwable $e ) {
            return $none;
        }
    }

    /**
     * Is this document about the item receipts are for? Yes when they are for any job; when its reference or purchase
     * order number has the item's id as a word; when its note names it; or when one of its lines is that item. It only
     * keeps other work off a receipt, and leaves everything on when nothing would be left.
     */
    public function invoice_matches_item_tag( array $doc ): bool {
        $tag = strtolower( trim( zrcpt_receipt_item_tag() ) );
        if ( $tag === '' ) {
            return true;
        }
        $ref = strtolower( (string) ( $doc['reference'] ?? '' ) . ' ' . (string) ( $doc['po_number'] ?? '' ) );
        if ( preg_match( '/(?:^|[^a-z0-9])' . preg_quote( $tag, '/' ) . '(?:[^a-z0-9]|$)/', $ref ) ) {
            return true;
        }
        if ( strpos( strtolower( (string) ( $doc['notes'] ?? '' ) ), $tag ) !== false ) {
            return true;
        }
        foreach ( (array) ( $doc['lines'] ?? [] ) as $ln ) {
            if ( ! is_array( $ln ) ) {
                continue;
            }
            $text = trim( (string) ( $ln['name'] ?? '' ) . ' ' . (string) ( $ln['description'] ?? '' ) );
            if ( $text === '' ) {
                continue;
            }
            if ( strpos( strtolower( $text ), $tag ) !== false || strtolower( zrcpt_count_classify( $text ) ) === $tag ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The heading of a receipt: the business's own (Receipts → Words); else the name of the item receipts are for ("Table Receipt"), or "Completed Work" when they
     * are for any completed job.
     */
    public static function heading(): string {
        $mine = ZRCPT_Receipt_Builder::say( 'document_heading' );
        if ( $mine !== '' ) {
            return $mine;
        }
        $tag   = zrcpt_receipt_item_tag();
        $item  = $tag !== '' && class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'get' ) ? ZDZ_Item_Engine::get( $tag ) : null;
        $label = is_array( $item ) ? (string) ( $item['display_name'] ?? $item['subtype'] ?? '' ) : '';
        return $label !== '' ? $label . ' Receipt' : __( 'Completed Work', 'zorderz' );
    }

    /** The date of the work as a receipt prints and keeps it: "March 4th, 2026", in the business's order of day and month. */
    public static function work_date_text( int $ts ): string {
        return date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'F jS, Y' ) : 'F jS, Y', $ts );
    }

    /* =====================================================================
       IMAGE CDN (none unless the business sets one)
       ===================================================================== */

    /** The image CDN's address: the Business Profile's, else this app's own setting, else ''. */
    public static function cdn_base_url(): string {
        $cdn = '';
        if ( class_exists( 'ZDZ_Business_Profile' ) ) {
            $cdn = (string) ZDZ_Business_Profile::get( 'web.asset_cdn_host', '' );
        }
        if ( $cdn === '' ) {
            $opts = self::get_options();
            $cdn  = (string) ( $opts['cdn_base_url'] ?? '' );
        }
        $cdn = trim( $cdn );
        if ( $cdn !== '' ) {
            $cdn = rtrim( $cdn, '/' );
            if ( strpos( $cdn, '://' ) === false ) {
                $cdn = 'https://' . $cdn;
            }
        }
        return (string) apply_filters( 'zrcpt_cdn_base_url', $cdn );
    }

    /**
     * The other addresses a photo of this site may have: the app's and the web site's domains in the Business Profile.
     * A photo under one of them is moved to the CDN too.
     *
     * @param string $site_url the current home_url() (already slash-trimmed)
     * @return string[]
     */
    private function photo_alt_origins( string $site_url ): array {
        $out = [];
        if ( class_exists( 'ZDZ_Business_Profile' ) ) {
            foreach ( [ 'web.app_domain', 'web.marketing_domain' ] as $path ) {
                $host = (string) ZDZ_Business_Profile::get( $path, '' );
                if ( $host === '' ) {
                    continue;
                }
                if ( strpos( $host, '://' ) === false ) {
                    $host = 'https://' . $host;
                }
                $host = rtrim( $host, '/' );
                if ( $host !== '' && $host !== $site_url && ! in_array( $host, $out, true ) ) {
                    $out[] = $host;
                }
            }
        }
        return (array) apply_filters( 'zrcpt_photo_alt_origins', $out, $site_url );
    }

    /* =====================================================================
       THE RECEIPT'S LINK ON THE INVOICE
       Once a receipt is made, its invoices get a line of no cost that holds its
       link. The billing connection is Core's (Zorderz → Credentials).
       ===================================================================== */

    /** One billing credential from Zorderz Core, or ''. */
    private function fb_credential( string $key ): string {
        if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_credential' ) ) {
            return trim( (string) ZDZ_Core_Settings::get_credential( $key ) );
        }
        return '';
    }

    private function fb_get_access_token()  { return $this->fb_credential( 'fb_access_token' ); }
    private function fb_get_account_id()    { return $this->fb_credential( 'fb_account_id' ); }

    /** Is the billing connection set up? */
    private function fb_has_credentials() {
        return ! empty( $this->fb_get_access_token() ) && ! empty( $this->fb_get_account_id() );
    }

    /**
     * A new access token, asked of Core and never fetched here: a refresh token works once, so two that refresh lock each
     * other out. When Core cannot, it is not tried again here.
     *
     * @return string|false the new access token, or false.
     */
    private function fb_refresh_access_token() {
        if ( class_exists( 'ZDZ_Core_FreshBooks' ) ) {
            $core = new ZDZ_Core_FreshBooks();
            if ( method_exists( $core, 'refresh_token' ) && $core->refresh_token() ) {
                $fresh = $this->fb_get_access_token();
                return $fresh !== '' ? $fresh : false;
            }
            error_log( 'ZRCPT billing: token refresh via the kernel failed; not retrying here.' );
            return false;
        }
        if ( class_exists( 'ZDZ_Token_Service' ) && method_exists( 'ZDZ_Token_Service', 'refresh' ) ) {
            $svc_access = ZDZ_Token_Service::refresh( [
                'client_id'     => $this->fb_credential( 'fb_client_id' ),
                'client_secret' => $this->fb_credential( 'fb_client_secret' ),
                'refresh_token' => $this->fb_credential( 'fb_refresh_token' ),
            ] );
            if ( is_string( $svc_access ) && $svc_access !== '' ) {
                return $svc_access;
            }
            error_log( 'ZRCPT billing: token refresh via the token service failed; not retrying here.' );
            return false;
        }
        error_log( 'ZRCPT billing: no kernel token service; refresh unavailable.' );
        return false;
    }

    /* --- HTTP helpers (with auto token refresh on 401) --- */

    private function fb_request( $method, $url, $data = null ) {
        $access_token = $this->fb_get_access_token();
        if ( empty( $access_token ) ) {
            error_log( 'ZRCPT FreshBooks: No access token available.' );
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
            error_log( 'ZRCPT FreshBooks HTTP error: ' . $resp->get_error_message() );
            return null;
        }

        $code = wp_remote_retrieve_response_code( $resp );

        // Auto-refresh on 401
        if ( $code === 401 ) {
            $new_token = $this->fb_refresh_access_token();
            if ( $new_token ) {
                $args['headers']['Authorization'] = 'Bearer ' . $new_token;
                $resp = wp_remote_request( $url, $args );
                if ( is_wp_error( $resp ) ) return null;
                $code = wp_remote_retrieve_response_code( $resp );
            } else {
                error_log( 'ZRCPT FreshBooks: Token expired and refresh failed.' );
                return null;
            }
        }

        if ( $code >= 400 ) {
            // The log gets the error's numbers, not the answer: it can repeat a customer's details.
            preg_match_all( '/"errno"\s*:\s*"?(\d{1,9})/', (string) wp_remote_retrieve_body( $resp ), $errno );
            error_log( "ZRCPT FreshBooks {$method} " . strtok( (string) $url, '?' ) . " → HTTP {$code}, error " . ( implode( ', ', $errno[1] ) ?: 'not numbered' ) );
            return null;
        }

        return json_decode( wp_remote_retrieve_body( $resp ), true );
    }

    /* --- Invoice / Estimate search --- */

    /**
     * Search FreshBooks for an invoice, else an estimate, by its whole number. An answer that holds another document's
     * number is passed over: what follows writes a customer's link onto it, or makes a receipt from it.
     *
     * @param string $number  The invoice/estimate number to search for.
     * @return array|null  [ 'type' => 'invoice'|'estimate', 'doc' => ... ] or null.
     */
    private function fb_find_document( $number ) {
        $number     = ZRCPT_Guards::doc_number( $number );
        $account_id = $this->fb_get_account_id();
        if ( empty( $account_id ) || $number === '' ) return null;

        foreach ( [ 'invoice', 'estimate' ] as $type ) {
            $resp = $this->fb_request( 'GET', "https://api.freshbooks.com/accounting/account/{$account_id}/{$type}s/{$type}s"
                . "?search[{$type}_number]=" . rawurlencode( $number ) . '&include[]=lines' );
            foreach ( (array) ( $resp['response']['result'][ $type . 's' ] ?? [] ) as $doc ) {
                if ( is_array( $doc ) && ZRCPT_Guards::same_number( ZRCPT_Guards::doc_number( $doc[ $type . '_number' ] ?? '' ), $number ) ) {
                    return [ 'type' => $type, 'doc' => $doc ];
                }
            }
        }
        return null;
    }

    /**
     * What the billing system says of one invoice's payment: its status word and its amounts. Whether that means "paid"
     * is decided in ZRCPT_Finalize::claim_paid(), not here.
     *
     * @param array      $doc    A FreshBooks invoice document.
     * @param int|string $number The invoice number (for the panel display).
     * @return array{status:string,number:string,amount?:float,outstanding?:float,paid?:float}
     */
    private function fb_payment_source( array $doc, $number ): array {
        $status = strtolower( trim( (string) ( $doc['v3_status'] ?? $doc['display_status'] ?? '' ) ) );
        $total  = isset( $doc['amount']['amount'] ) ? (float) $doc['amount']['amount']
                : ( isset( $doc['total']['amount'] ) ? (float) $doc['total']['amount'] : null );
        $out    = isset( $doc['outstanding']['amount'] ) ? (float) $doc['outstanding']['amount'] : null;
        $paid   = isset( $doc['paid']['amount'] ) ? (float) $doc['paid']['amount']
                : ( ( $total !== null && $out !== null ) ? max( 0.0, $total - $out ) : null );

        $src = [ 'status' => $status, 'number' => (string) $number ];
        if ( $total !== null ) { $src['amount']      = $total; }
        if ( $out   !== null ) { $src['outstanding'] = $out; }
        if ( $paid  !== null ) { $src['paid']        = $paid; }
        return $src;
    }

    /**
     * The house of a receipt, as the billing system has it: the invoice's own address, else the customer's record there;
     * '' when it has neither. $shown is the address the person was shown (the photo picker placed the photos by it): it
     * only chooses between those two, and counts for nothing when it is neither.
     */
    private function house_address( array $docs, string $customer_id, string $shown = '' ): string {
        $own = '';
        foreach ( $docs as $doc ) {
            $parts = [];
            foreach ( [ 'street', 'city', 'province', 'code' ] as $k ) {
                $parts[] = is_scalar( $doc[ $k ] ?? '' ) ? trim( (string) ( $doc[ $k ] ?? '' ) ) : '';
            }
            if ( $parts[0] !== '' ) {
                $own = implode( ', ', array_filter( $parts, 'strlen' ) );
                break;
            }
        }
        if ( ! $docs || $customer_id === '' || ( $own !== '' && ( $shown === '' || ZRCPT_Houses::same_address( $own, $shown ) ) ) ) {
            return $own;
        }
        try {
            $billing = new ZRCPT_FreshBooks();
            $client  = $billing->is_ready() ? $billing->get_client( $customer_id ) : null;
        } catch ( \Throwable $e ) {
            $client = null;
        }
        $record = is_array( $client ) ? trim( (string) ( $client['address'] ?? '' ) ) : '';
        return $own === '' || ( $record !== '' && ZRCPT_Houses::same_address( $record, $shown ) ) ? $record : $own;
    }

    /**
     * fb_find_document(), when what it found is the invoice with this number; else null. Estimates have numbers of their
     * own: one with the same number can be another customer's, and a receipt is never made from it.
     */
    private function fb_find_invoice( string $number ): ?array {
        $found = $this->fb_find_document( $number );
        return $found && 'invoice' === $found['type'] ? $found : null;
    }

    /**
     * An invoice's own customer link: the "share via link" address, which opens for a customer who is not signed in to
     * the billing system.
     *
     *   GET /accounting/account/{acct}/invoices/invoices/{id}/share_link?share_method=share_link
     *
     * The same request makes the link (which can mark the invoice as sent) and gives back the one that is there, so it
     * can be made again on every generate. It needs the user:invoices:write scope.
     *
     * '' when there is none: the receipt then names the invoice and shows no button. An address is never put together
     * from an id or a token, because neither opens for a customer. The log says why, never what the answer held.
     *
     * @param int|string $invoice_id The billing system's own id of the invoice, not its number.
     */
    private function fb_get_share_link( $invoice_id ): string {
        $account_id = $this->fb_get_account_id();
        $invoice_id = (int) $invoice_id;
        if ( ! $account_id || $invoice_id <= 0 ) {
            return '';
        }
        $resp = $this->fb_request( 'GET', "https://api.freshbooks.com/accounting/account/{$account_id}"
            . "/invoices/invoices/{$invoice_id}/share_link?share_method=share_link" );
        $link = self::share_link_from( $resp );
        if ( $link === '' ) {
            error_log( 'ZRCPT share_link: no customer link for invoice #' . $invoice_id . ( is_array( $resp ) ? ' (the answer held none)' : ' (no answer)' ) );
        }
        return $link;
    }

    /**
     * The customer link in the billing system's answer: a whole https address of its own share view (/#/link/...), or ''.
     * Its staff views (/#/invoice/, /#/estimate/), a bare token and any other site's address are none.
     */
    public static function share_link_from( $data ): string {
        $found = is_array( $data ) ? [
            $data['share_link'] ?? null,
            $data['response']['result']['share_link']['share_link'] ?? null,
            $data['response']['result']['share_link'] ?? null,
            $data['response']['result']['client_view_link'] ?? null,
        ] : [];
        foreach ( $found as $c ) {
            $c = is_string( $c ) ? trim( $c ) : '';
            if ( preg_match( '~^https://([a-z0-9-]+\.)*freshbooks\.com/#/link/[^/]~i', $c ) && ! preg_match( '/[\s<>"\'`]/', $c ) ) {
                return $c;
            }
        }
        return '';
    }

    /**
     * Are these the same receipt's address? A slash at the end and http or https make no difference.
     */
    public static function fb_receipt_url_equals( $a, $b ): bool {
        $norm = static function ( $u ) {
            $u = strtolower( trim( (string) $u ) );
            $u = preg_replace( '#^https?://#', '', $u );
            return rtrim( $u, '/' );
        };
        return $norm( $a ) !== '' && $norm( $a ) === $norm( $b );
    }

    /** What the line that holds the receipt's link is called on the invoice (zrcpt_document_convention()). */
    private function receipt_link_label(): string {
        $label = (string) zrcpt_document_convention( 'receipt_link_label', 'Receipt - Link' );
        return $label !== '' ? $label : 'Receipt - Link';
    }

    /**
     * Is this the line that holds the receipt's link? By its name now, or by one it had before: a line written then is found
     * and put right, never written a second time.
     */
    private function is_receipt_link_line( string $name ): bool {
        return ZRCPT_Receipt_Builder::is_link_label( $name );
    }

    /**
     * Make the receipt's line on an invoice hold $receipt_url: add the line when there is none, and put the address right
     * in every line that has another one (a receipt made anew, or given a new link). '' empties the line, for a receipt
     * that was deleted, and adds none. Every other line stays as it is, and so do the total and the date: what was saved is
     * compared with what was there (ZDZ_Invoice_Lines). $this->fb_line_why says why not, for the person who asked.
     *
     * @param string $doc_type             'invoice' or 'estimate'.
     * @param int    $doc_id               The billing system's own id of the document.
     * @param string $receipt_url          The receipt's link ('' = empty the line).
     * @param string $expected_customer_id The receipt's billing customer.
     * @return bool  Is the line as it should be now?
     */
    private function fb_add_receipt_link( $doc_type, $doc_id, $receipt_url, $expected_customer_id = '' ) {
        $this->fb_line_why = '';
        $account_id = $this->fb_get_account_id();
        if ( empty( $account_id ) || empty( $doc_id ) ) {
            error_log( 'ZRCPT fb_add_receipt_link: missing account_id=' . ( $account_id ?: 'EMPTY' ) . ' or doc_id=' . ( $doc_id ?: 'EMPTY' ) );
            return false;
        }

        $endpoint = ( $doc_type === 'estimate' ) ? 'estimates/estimates' : 'invoices/invoices';
        $doc_key  = ( $doc_type === 'estimate' ) ? 'estimate' : 'invoice';
        $base     = "https://api.freshbooks.com/accounting/account/{$account_id}";

        $url  = "{$base}/{$endpoint}/{$doc_id}?include[]=lines";
        $resp = $this->fb_request( 'GET', $url );
        $doc  = $resp['response']['result'][ $doc_key ] ?? null;
        if ( ! $doc ) {
            error_log( "ZRCPT fb_add_receipt_link: GET failed for {$doc_type} {$doc_id}" );
            return false;
        }

        // The link goes only onto a document of the receipt's own customer. When either is unknown, it is not written.
        if ( ! ZRCPT_Guards::link_write_allowed( (string) $receipt_url, (string) $expected_customer_id, (string) ( $doc['customerid'] ?? '' ) ) ) {
            error_log( "ZRCPT PRIVACY GUARD: refusing receipt-link write on {$doc_type} #{$doc_id} (customer mismatch or unresolved; fail-closed)." );
            return false;
        }

        $lines       = $doc['lines'] ?? [];
        $have_line   = false;
        $needs_write = false;   // one of them holds another address
        foreach ( $lines as $line ) {
            if ( ! $this->is_receipt_link_line( (string) ( $line['name'] ?? '' ) ) ) { continue; }
            $have_line = true;
            $current   = (string) ( $line['description'] ?? '' );
            $is_current = ( $receipt_url === '' )
                ? ( trim( $current ) === '' )
                : self::fb_receipt_url_equals( $current, $receipt_url );
            if ( ! $is_current ) { $needs_write = true; }
        }

        if ( $have_line && ! $needs_write ) {
            error_log( "ZRCPT FreshBooks: Receipt link already CURRENT on {$doc_type} #{$doc_id} — no write." );
            return true;
        }
        if ( ! $have_line && $receipt_url === '' ) {
            return true; // nothing to blank
        }

        // The document's own lines as they are, and the address in the receipt's line. Nothing is written when the lines did
        // not come with the answer, or when one of them would lose what it is tied to.
        if ( ! ZDZ_Invoice_Lines::whole( $doc ) ) {
            error_log( "ZRCPT fb_add_receipt_link: {$doc_type} #{$doc_id} came without its lines; nothing was written." );
            return false;
        }
        if ( ZDZ_Invoice_Lines::tied( $lines ) ) {
            $this->fb_line_why = __( 'one of its lines belongs to a project, to hours, or to a retainer, so the link has to be put there by hand', 'zorderz' );
            error_log( "ZRCPT fb_add_receipt_link: {$doc_type} #{$doc_id} has a line that cannot be written back whole; nothing was written." );
            return false;
        }
        $updated_lines = [];
        foreach ( $lines as $line ) {
            $preserved = ZDZ_Invoice_Lines::to_send( (array) $line );
            if ( $this->is_receipt_link_line( (string) ( $preserved['name'] ?? '' ) ) ) {
                $preserved['description'] = $receipt_url;
            }
            $updated_lines[] = $preserved;
        }

        if ( ! $have_line ) {
            $currency = $doc['currency_code'] ?? $doc['amount']['code'] ?? ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD' );
            $updated_lines[] = [
                'type'        => 0,
                'name'        => $this->receipt_link_label(),
                'description' => $receipt_url,
                'qty'         => '1',
                'unit_cost'   => [ 'amount' => '0.00', 'code' => (string) $currency ],
            ];
        }

        $put_url = "{$base}/{$endpoint}/{$doc_id}";
        $fields  = [ 'lines' => $updated_lines ];
        if ( ZDZ_Invoice_Lines::date( $doc ) !== '' ) {
            $fields['create_date'] = ZDZ_Invoice_Lines::date( $doc ); // a write without it can move the invoice to today
        }
        $resp = $this->fb_request( 'PUT', $put_url, [ $doc_key => $fields ] );

        if ( $resp ) {
            $now = $resp['response']['result'][ $doc_key ] ?? null;
            if ( ! ZDZ_Invoice_Lines::whole( $now ) || ! $now['lines'] ) { // the answer to a write can come without the lines: look
                $now = ( $this->fb_request( 'GET', $url ) )['response']['result'][ $doc_key ] ?? null;
            }
            $other = ZDZ_Invoice_Lines::whole( $now ) ? ZDZ_Invoice_Lines::changed( $doc, $now, function ( array $l ): bool {
                return $this->is_receipt_link_line( (string) ( $l['name'] ?? '' ) );
            } ) : [];
            if ( $other ) {
                $this->fb_line_why = __( 'please look at it in your billing system: something else on it is not as it was', 'zorderz' );
                error_log( "ZRCPT FreshBooks: {$doc_type} #{$doc_id} is not as it was after the receipt link was written (" . implode( ', ', array_keys( $other ) ) . ').' );
                return false;
            }
            if ( $have_line && $receipt_url === '' ) {
                error_log( "ZRCPT FreshBooks: Receipt link CLEARED on {$doc_type} #{$doc_id}." );
            } elseif ( $have_line ) {
                error_log( "ZRCPT FreshBooks: Receipt link REFRESHED on {$doc_type} #{$doc_id} (it held another address)." );
            } else {
                error_log( "ZRCPT FreshBooks: Receipt link added to {$doc_type} #{$doc_id}." );
            }
            return true;
        }

        return false;
    }

    /**
     * The invoice's number in the name of an uploaded file: 1001 for "Invoice 1001.pdf", "INV-1001.pdf", "1001.pdf", and
     * "Invoice 1001-2.pdf"; '' when the name has none.
     */
    private function extract_document_number( $filename ) {
        $name = pathinfo( $filename, PATHINFO_FILENAME );

        // "Invoice 1001", "Estimate 1001", "Invoice 1001-2"
        if ( preg_match( '/(?:invoice|estimate|est|inv)[#\s._-]*(\d{3,})/i', $name, $m ) ) {
            return $m[1];
        }

        // Only a number: "1001"
        if ( preg_match( '/^(\d{3,})(?:[_-]\d+)?$/', $name, $m ) ) {
            return $m[1];
        }

        // A number at the end: "doc-1001"
        if ( preg_match( '/(\d{3,})(?:-\d+)?$/', $name, $m ) ) {
            return $m[1];
        }

        return '';
    }

    /**
     * Put the receipt's link on each of its invoices (fb_add_receipt_link()) and keep on the receipt which ones have it.
     * The receipt is made already: what goes wrong here is logged and said, and never undoes it.
     *
     * @param int      $post_id              The receipt.
     * @param string   $receipt_url          Its link.
     * @param string   $invoice_name         The name of the uploaded invoice, for its number when no other is known.
     * @param array    $receipt_data         The receipt's record.
     * @param string[] $all_numbers          The numbers of its invoices.
     * @param string   $expected_customer_id Its billing customer.
     * @return array [ 'linked' => bool, 'doc_type', 'doc_number', 'error', 'share_link' ]
     */
    public function fb_link_receipt( $post_id, $receipt_url, $invoice_name, $receipt_data = [], $all_numbers = [], $expected_customer_id = '' ) {
        $result = [
            'linked'     => false,
            'doc_type'   => '',
            'doc_number' => '',
            'error'      => '',
            'share_link' => '',
        ];

        if ( ! $this->fb_has_credentials() ) {
            $result['error'] = 'The billing system is not connected: the receipt\'s link was not added to the invoice.';
            error_log( 'ZRCPT FreshBooks: No credentials available, skipping invoice link.' );
            return $result;
        }

        $numbers = ZRCPT_Guards::doc_numbers( (array) $all_numbers );
        if ( empty( $numbers ) ) {
            $doc_number = $this->extract_document_number( $invoice_name );
            if ( empty( $doc_number ) && ! empty( $receipt_data['invoice_number'] ) ) {
                $doc_number = ZRCPT_Guards::doc_number( $receipt_data['invoice_number'] );
            }
            if ( empty( $doc_number ) && ! empty( $receipt_data['estimate_number'] ) ) {
                $doc_number = ZRCPT_Guards::doc_number( $receipt_data['estimate_number'] );
            }
            if ( ! empty( $doc_number ) ) { $numbers[] = $doc_number; }
        }

        if ( empty( $numbers ) ) {
            $result['error'] = 'No invoice number was found in the name of the file "' . $invoice_name . '".';
            error_log( 'ZRCPT FreshBooks: No document number found in filename: ' . $invoice_name );
            return $result;
        }

        // The first one that takes the link is the receipt's main invoice (_fb_doc_type, _fb_doc_id, _fb_doc_number,
        // _fb_share_link); all of them are kept as lists too.
        $linked_ids     = [];
        $linked_numbers = [];
        $share_links    = []; // number => share link url
        $errors         = [];
        $primary_set    = false;

        foreach ( $numbers as $doc_number ) {
            $found = $this->fb_find_document( $doc_number );
            if ( ! $found || empty( $found['doc'] ) ) {
                $errors[] = "#{$doc_number} not found";
                error_log( "ZRCPT FreshBooks: Document #{$doc_number} not found." );
                continue;
            }
            // Another customer's document, or one of an unknown customer, is never written to.
            if ( ! ZRCPT_Guards::link_write_allowed( (string) $receipt_url, (string) $expected_customer_id, (string) ( $found['doc']['customerid'] ?? '' ) ) ) {
                $errors[] = "#{$doc_number} skipped (customer mismatch)";
                error_log( "ZRCPT IDENTITY GUARD: fb_link_receipt skipping #{$doc_number} (document customer differs from the receipt's, or one is unknown)." );
                continue;
            }
            $type = $found['type'];
            $fb_doc_id = $found['doc'][ ( $type === 'estimate' ) ? 'estimateid' : 'invoiceid' ]
                      ?? $found['doc']['id']
                      ?? '';
            if ( empty( $fb_doc_id ) ) {
                $errors[] = "#{$doc_number} id unresolved";
                continue;
            }

            $linked = $this->fb_add_receipt_link( $type, $fb_doc_id, $receipt_url, (string) $expected_customer_id );
            if ( ! $linked ) {
                $errors[] = "#{$doc_number} " . ( $this->fb_line_why !== '' ? $this->fb_line_why : 'link failed' );
                error_log( "ZRCPT FreshBooks: Failed to add receipt link to {$type} #{$doc_number}." );
                continue;
            }

            $linked_ids[]     = (string) $fb_doc_id;
            $linked_numbers[] = (string) $doc_number;

            $sl = $type === 'invoice' ? $this->fb_get_share_link( $fb_doc_id ) : ''; // an estimate has no invoice link
            if ( $sl !== '' ) { $share_links[ (string) $doc_number ] = $sl; }

            if ( ! $primary_set ) {
                $primary_set          = true;
                $result['linked']     = true;
                $result['doc_type']   = $type;
                $result['doc_number'] = (string) $doc_number;
                update_post_meta( $post_id, '_fb_doc_type',   $type );
                update_post_meta( $post_id, '_fb_doc_id',     $fb_doc_id );
                update_post_meta( $post_id, '_fb_doc_number', $doc_number );
                if ( $sl !== '' ) {
                    update_post_meta( $post_id, '_fb_share_link', $sl );
                    $result['share_link'] = $sl;
                }
            }

            error_log( "ZRCPT FreshBooks: Successfully linked receipt (post #{$post_id}) to {$type} #{$doc_number} (ID: {$fb_doc_id})." );
        }

        if ( ! empty( $linked_ids ) ) {
            update_post_meta( $post_id, '_fb_doc_ids', array_values( array_unique( $linked_ids ) ) );
        }
        if ( ! empty( $share_links ) ) {
            update_post_meta( $post_id, '_fb_share_links', $share_links );
        }

        if ( ! $result['linked'] ) {
            $result['error'] = 'Could not link any invoice: ' . ( $errors ? implode( '; ', $errors ) : 'unknown error' );
        } elseif ( ! empty( $errors ) ) {
            $result['error'] = 'Some invoices were not linked: ' . implode( '; ', $errors );
        }

        error_log( sprintf(
            'ZRCPT FB LINK SUMMARY: post_id=%d requested=[%s] linked=[%s] share_links=%d',
            $post_id, implode( ',', $numbers ), implode( ',', $linked_numbers ), count( $share_links )
        ) );

        return $result;
    }

    /* =====================================================================
       THE LINK ON THE INVOICE FOLLOWS THE RECEIPT
       Whatever changes a receipt's link, or which receipt an invoice has, puts
       the invoice's line right at once: a receipt made or made again, a new
       link, a receipt restored; one that is deleted leaves the line to the
       receipt that replaced it, or empty. "Fix invoice link" in Manage Receipts
       does the same by hand. Trouble with the billing system is logged and
       never stops what was being done.
       ===================================================================== */

    /**
     * Put this receipt's link as it is now on each of its invoices.
     *
     * @return array what fb_link_receipt() answers
     */
    public function fb_sync_receipt_link( int $post_id ): array {
        $numbers = (array) get_post_meta( $post_id, '_fb_doc_numbers', false );
        if ( empty( $numbers ) ) {
            $single = (string) get_post_meta( $post_id, '_fb_doc_number', true );
            if ( $single !== '' ) { $numbers = [ $single ]; }
        }
        if ( empty( $numbers ) ) {
            return [ 'linked' => false, 'doc_type' => '', 'doc_number' => '', 'error' => 'No linked invoice numbers on this receipt.', 'share_link' => '' ];
        }
        $url = self::link_to_send( $post_id );
        error_log( 'ZRCPT FB SYNC: post_id=' . $post_id . ' → re-pointing [' . implode( ',', $numbers ) . '] at its current link' );
        $expected_customer_id = (string) get_post_meta( $post_id, '_fb_customer_id', true );
        if ( $expected_customer_id === '' ) {
            // A site that had 1.x has receipts without their customer: their invoice names it.
            $primary = $this->fb_find_document( (string) $numbers[0] );
            if ( $primary && ! empty( $primary['doc']['customerid'] ) ) {
                $expected_customer_id = (string) $primary['doc']['customerid'];
                update_post_meta( $post_id, '_fb_customer_id', $expected_customer_id );
            }
        }
        return $this->fb_link_receipt( $post_id, $url, '', [], $numbers, $expected_customer_id );
    }

    /**
     * Empty the receipt's line on these invoices: the receipt is deleted and none replaced it.
     */
    private function fb_clear_receipt_link_for_numbers( array $numbers ): void {
        foreach ( array_unique( array_filter( array_map( 'strval', $numbers ) ) ) as $n ) {
            try {
                $found = $this->fb_find_document( $n );
                if ( ! $found || empty( $found['doc'] ) ) { continue; }
                $type = $found['type'];
                $id   = $found['doc'][ ( $type === 'estimate' ) ? 'estimateid' : 'invoiceid' ]
                      ?? $found['doc']['id'] ?? '';
                if ( $id ) { $this->fb_add_receipt_link( $type, $id, '' ); }
            } catch ( \Throwable $e ) {
                error_log( 'ZRCPT FB SYNC: clear failed for #' . $n . ': ' . $e->getMessage() );
            }
        }
    }

    /**
     * After a receipt is deleted: each of its invoices gets the link of the receipt that replaced it, or none.
     */
    private function fb_sync_after_trash( int $post_id ): void {
        $numbers = (array) get_post_meta( $post_id, '_fb_doc_numbers', false );
        if ( empty( $numbers ) ) {
            $single = (string) get_post_meta( $post_id, '_fb_doc_number', true );
            if ( $single !== '' ) { $numbers = [ $single ]; }
        }
        $orphaned = [];
        $synced_successors = [];
        foreach ( $numbers as $n ) {
            $successor = $this->receipt_for_invoice( $n ); // trash excluded by its query
            if ( $successor && $successor['exact'] && (int) $successor['post_id'] !== $post_id ) {
                $sid = (int) $successor['post_id'];
                if ( ! in_array( $sid, $synced_successors, true ) ) {
                    $synced_successors[] = $sid;
                    try { $this->fb_sync_receipt_link( $sid ); } catch ( \Throwable $e ) {
                        error_log( 'ZRCPT FB SYNC: successor sync failed for post ' . $sid . ': ' . $e->getMessage() );
                    }
                }
            } else {
                $orphaned[] = (string) $n;
            }
        }
        if ( ! empty( $orphaned ) ) {
            error_log( 'ZRCPT FB SYNC: trash of post ' . $post_id . ' leaves no receipt for [' . implode( ',', $orphaned ) . '] — blanking their invoice link lines.' );
            $this->fb_clear_receipt_link_for_numbers( $orphaned );
        }
    }

    /* =====================================================================
       THE LOOKUP AND THE CONNECTION CHECKS
       ===================================================================== */

    /** The nonce, and who may use Receipts. */
    private function zrcpt_ajax_guard() {
        $this->zrcpt_clean_output_buffer();
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! self::user_can_access() ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
        }
    }

    /**
     * Nothing but the answer in the answer: a PHP notice printed in front of it (another plugin's, say) would make the
     * JSON unreadable.
     */
    private function zrcpt_clean_output_buffer() {
        if ( ! headers_sent() ) {
            @ini_set( 'display_errors', '0' );
            while ( ob_get_level() > 0 ) { @ob_end_clean(); }
            ob_start();
        }
    }

    /**
     * zrcpt_lookup: the form page's lookup, by number, name, or phone.
     */
    public function ajax_lookup() {
        $this->zrcpt_ajax_guard();

        $query = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
        if ( $query === '' ) {
            wp_send_json_error( [ 'message' => 'Please enter something to search.' ] );
        }

        $fb = new ZRCPT_FreshBooks();
        if ( ! $fb->is_ready() ) {
            wp_send_json_error( [ 'message' => 'The billing system is not connected. An administrator connects it in Zorderz → Credentials.' ] );
        }

        $result = $fb->search( $query, [
            'include_estimates' => true,
            'include_invoices'  => true,
            'tag_filter'         => zrcpt_receipt_item_tag(),
        ] );

        if ( ( $result['status'] ?? '' ) !== 'ok' ) {
            wp_send_json_error( [ 'message' => $result['message'] ?? 'Lookup failed.' ] );
        }

        $matches = $result['matches'];

        // The first one with the customer's address, phone, and email.
        if ( ! empty( $matches[0]['customer_id'] ) ) {
            $client = $fb->get_client( $matches[0]['customer_id'] );
            if ( $client ) {
                $matches[0]['customer_detail'] = $client;
            }
        }

        wp_send_json_success( [ 'matches' => $matches, 'query' => $query ] );
    }

    /**
     * zrcpt_pull_nutshell_install: the notes about the work on this customer's lead in the CRM. A receipt is made without
     * them too.
     */
    public function ajax_pull_nutshell_install() {
        $this->zrcpt_ajax_guard();

        $customer_json = isset( $_POST['customer'] ) ? wp_unslash( $_POST['customer'] ) : '';
        $customer = json_decode( $customer_json, true );
        if ( ! is_array( $customer ) ) {
            wp_send_json_error( [ 'message' => 'Missing customer payload.' ] );
        }

        $ns = new ZRCPT_Nutshell();
        if ( ! $ns->is_ready() ) {
            wp_send_json_success( [ 'install_notes' => [], 'message' => 'The CRM is not connected; the receipt is made without its notes.' ] );
        }

        $lead = $ns->find_lead_for_customer( [
            'name'             => $customer['name']             ?? '',
            'email'            => $customer['email']            ?? '',
            'phone'            => $customer['phone']            ?? '',
            'estimate_number'  => $customer['estimate_number']  ?? '',
        ] );

        if ( ! $lead ) {
            wp_send_json_success( [
                'install_notes' => [],
                'trace'         => $ns->get_last_trace(),
                'message'       => 'This customer was not found in the CRM; the receipt is made without its notes.'
            ] );
        }

        $notes = $ns->find_install_notes_for_lead( $lead );

        wp_send_json_success( [
            'lead_id'       => $lead['id'],
            'install_notes' => $notes,
        ] );
    }

    /**
     * zrcpt_test_fb: the settings page's check of the billing connection.
     */
    public function ajax_test_fb() {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Admin access required.' ], 403 );
        }
        $fb = new ZRCPT_FreshBooks();
        $results = $fb->test_connection();

        $sources = [
            'fb_client_id'     => ZRCPT_FreshBooks::resolve_credential_source( 'fb_client_id' ),
            'fb_access_token'  => ZRCPT_FreshBooks::resolve_credential_source( 'fb_access_token' ),
            'fb_refresh_token' => ZRCPT_FreshBooks::resolve_credential_source( 'fb_refresh_token' ),
            'fb_account_id'    => ZRCPT_FreshBooks::resolve_credential_source( 'fb_account_id' ),
        ];

        wp_send_json_success( [
            'tests'   => $results,
            'sources' => $sources,
        ] );
    }

    /**
     * zrcpt_test_ns: the same for the CRM.
     */
    public function ajax_test_ns() {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Admin access required.' ], 403 );
        }
        $ns = new ZRCPT_Nutshell();
        $result = $ns->test_connection();

        $sources = [
            'ns_email'   => ZRCPT_FreshBooks::resolve_credential_source( 'ns_email' ),
            'ns_api_key' => ZRCPT_FreshBooks::resolve_credential_source( 'ns_api_key' ),
        ];

        wp_send_json_success( [
            'result'  => $result,
            'sources' => $sources,
        ] );
    }

    /**
     * zrcpt_smart_lookup: the widget's lookup, for whoever may use Receipts.
     */
    public function ajax_smart_lookup() {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! self::user_can_access() ) {
            wp_send_json_error( [ 'message' => 'You do not have access to the receipt generator.' ], 403 );
        }

        $raw_input = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
        if ( $raw_input === '' ) {
            wp_send_json_error( [ 'message' => 'Enter an invoice #, customer name, email, phone, or address.' ] );
        }

        $fb = new ZRCPT_FreshBooks();
        if ( ! $fb->is_ready() ) {
            wp_send_json_error( [ 'message' => 'Billing is not connected. Ask an administrator to connect it in Zorderz → Credentials.' ] );
        }

        $classified = $this->classify_lookup_input( $raw_input );

        $result = $fb->search( $classified, [
            'include_estimates' => true,
            'include_invoices'  => true,
            'tag_filter'         => zrcpt_receipt_item_tag(),
        ] );

        // Nothing by that reading: once more with what was typed.
        if ( empty( $result['matches'] ) && $classified['type'] !== 'raw' ) {
            $result = $fb->search( $raw_input, [
                'include_estimates' => true,
                'include_invoices'  => true,
                'tag_filter'         => zrcpt_receipt_item_tag(),
            ] );
        }

        if ( empty( $result['matches'] ) ) {
            wp_send_json_error( [ 'message' => $result['message'] ?? 'No matches found.' ] );
        }

        $matches = $result['matches'];

        // The first one with the customer's address, phone, and email.
        if ( ! empty( $matches[0]['customer_id'] ) && empty( $matches[0]['customer_detail'] ) ) {
            $client = $fb->get_client( $matches[0]['customer_id'] );
            if ( $client ) {
                $matches[0]['customer_detail'] = $client;
            }
        }

        $annotated = $this->annotate_matches_for_receipt( $matches );

        // Every receipt the customers found here have already, each with its invoices: a customer with two jobs is seen
        // before the wrong one is made.
        $customers = array_slice( array_values( array_unique( array_filter( array_map( static function ( $m ) {
            return trim( (string) ( $m['customer_id'] ?? '' ) );
        }, $matches ), 'strlen' ) ) ), 0, 10 );

        wp_send_json_success( [
            'matches'            => $annotated['matches'],
            'invoice_count'      => $annotated['invoice_count'],
            'selectable_count'   => $annotated['selectable_count'],
            'has_estimates_only' => $annotated['has_estimates_only'],
            'customer_receipts'  => $this->receipts_for_customers( $customers ),
            'query'              => $raw_input,
        ] );
    }

    /**
     * What was typed: an email address, a phone number, a document's number, or a name.
     */
    private function classify_lookup_input( $input ) {
        $trimmed = trim( $input );

        if ( filter_var( $trimmed, FILTER_VALIDATE_EMAIL ) ) {
            return [ 'type' => 'email', 'value' => $trimmed, 'raw' => $input ];
        }

        // A phone number: 7 to 15 digits, however they are written
        $all_digits = preg_replace( '/[^0-9]/', '', $trimmed );
        if ( strlen( $all_digits ) >= 7 && strlen( $all_digits ) <= 15 ) {
            return [ 'type' => 'phone', 'value' => $trimmed, 'raw' => $input ];
        }

        // "1001", "#1001"
        $clean = preg_replace( '/[\s#]/', '', $trimmed );
        if ( preg_match( '/^\d{3,}$/', $clean ) ) {
            return [ 'type' => 'number', 'value' => preg_replace( '/[^0-9]/', '', $trimmed ), 'raw' => $input ];
        }

        // "Invoice 1001", "Inv #1001"
        if ( preg_match( '/^(?:invoice|inv|estimate|est|receipt|rec)[#\s._-]*(\d+(?:[.\/_-]\d+)+|\d{3,})/i', $trimmed, $m ) ) {
            return [ 'type' => 'number', 'value' => $m[1], 'raw' => $input ];
        }

        return [ 'type' => 'name', 'value' => $trimmed, 'raw' => $input ];
    }

    /**
     * zrcpt_match_media: the photos of the job somebody looked up, as sets (ZRCPT_Media), with the day of the newest set.
     * Their own; the whole team's for the owner and administrators (ZRCPT_Media::sees_team()), with who took each set.
     * On the shared device, the shared account's.
     */
    public function ajax_match_media() {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! current_user_can( 'read' ) ) {
            wp_send_json_error( [ 'message' => 'Please log in.' ], 403 );
        }

        $user_id = get_current_user_id();

        if ( ! ZRCPT_Media::is_available() ) {
            wp_send_json_success( [
                'available' => false,
                'sessions'  => [],
                'message'   => 'Photo library not available on this site: upload photos manually.',
            ] );
        }

        $team   = ZRCPT_Media::sees_team( (int) $user_id );
        $result = ZRCPT_Media::get_sessions_for_user( $user_id, [ 'team' => $team ] );

        $suggested_date = '';
        if ( ! empty( $result['sessions'][0]['date_input'] ) ) {
            $suggested_date = $result['sessions'][0]['date_input'];
        }

        // Which house? Every photo is placed against THIS customer's house (the address and invoice numbers the
        // widget already holds) before the coordinates are stripped; only statuses, reasons, distances and each
        // house's letter and street line go to the browser.
        $raw_sessions = (array) ( $result['sessions'] ?? [] );
        $wh_address   = sanitize_text_field( wp_unslash( $_POST['address'] ?? '' ) );
        $wh_numbers   = json_decode( sanitize_text_field( wp_unslash( $_POST['invoice_numbers'] ?? '' ) ), true );
        if ( class_exists( 'ZRCPT_Houses' ) && $raw_sessions && ( '' !== $wh_address || ! empty( $wh_numbers ) ) ) {
            $raw_sessions = ZRCPT_Houses::annotate( $raw_sessions, ZRCPT_Houses::target( [
                'address'         => $wh_address,
                'invoice_numbers' => is_array( $wh_numbers ) ? $wh_numbers : [],
            ] ) );
        }
        $sessions = ZRCPT_Media::sanitize_sessions_for_client( $raw_sessions );
        foreach ( $sessions as &$s ) {
            $by           = (int) ( $s['taken_by'] ?? 0 );
            $person       = $team && $by > 0 && $by !== (int) $user_id ? get_userdata( $by ) : null;
            $s['by_name'] = $person ? (string) $person->display_name : '';
            unset( $s['taken_by'] );
        }
        unset( $s );

        // A photo that is on another published receipt cannot be chosen again (ajax_generate() refuses it too).
        $lk_json = stripslashes( $_POST['invoice_numbers'] ?? '' );
        $lk      = $lk_json ? json_decode( $lk_json, true ) : [];
        $used    = self::get_used_media_index( array_map( static function ( $n ) { return is_array( $n ) ? ( $n['number'] ?? '' ) : $n; }, is_array( $lk ) ? $lk : [] ) );
        if ( ! empty( $used ) ) {
            foreach ( $sessions as &$s ) {
                if ( empty( $s['photos'] ) || ! is_array( $s['photos'] ) ) { continue; }
                $all_used = true;
                foreach ( $s['photos'] as &$p ) {
                    $aid = (int) ( $p['attachment_id'] ?? 0 );
                    $p['used'] = ( $aid > 0 && isset( $used[ $aid ] ) );
                    if ( ! $p['used'] ) { $all_used = false; }
                }
                unset( $p );
                if ( $all_used ) { $s['selectable'] = false; }
                $s['has_used'] = $all_used;
            }
            unset( $s );
        }

        wp_send_json_success( [
            'available'      => $result['available'],
            'sessions'       => $sessions,
            'total_photos'   => $result['total_photos'],
            'suggested_date' => $suggested_date,
            'team'           => $team,
        ] );
    }

    /**
     * The library photos that are on a published receipt: a photo of one customer's job never goes on another's. A
     * deleted receipt gives its photos back.
     *
     * @param string[] $exclude_invoice_numbers The job being made: its own receipt does not count, so making it again
     *                                          keeps its photos.
     * @return array<int,bool> attachment id => true
     */
    public static function get_used_media_index( array $exclude_invoice_numbers = [] ): array {
        $exclude = ZRCPT_Guards::doc_numbers( $exclude_invoice_numbers );

        $used = [];
        foreach ( [ '_source_media_ids', self::BEFORE_META ] as $key ) {
            $q = new WP_Query( [
                'post_type'      => self::POST_TYPE,
                'post_status'    => 'publish',
                'posts_per_page' => -1,
                'no_found_rows'  => true,
                'fields'         => 'ids',
                'meta_key'       => $key,
            ] );
            foreach ( (array) $q->posts as $pid ) {
                $pid = (int) $pid;
                if ( self::is_for( $pid, $exclude ) ) { continue; }
                $ids = get_post_meta( $pid, $key, true );
                if ( ! is_array( $ids ) ) { continue; }
                foreach ( $ids as $mid ) {
                    $mid = (int) $mid;
                    if ( $mid > 0 ) { $used[ $mid ] = true; }
                }
            }
        }
        return $used;
    }

    /* =====================================================================
       WHICH INVOICE HAS WHICH RECEIPT
         • A receipt is made from invoices only. The lookup shows estimates too,
           but they cannot be chosen, and ajax_generate() refuses them.
         • An invoice that has a receipt already is not suggested; a person can
           choose to make its receipt again.
         • One receipt can be for several invoices of one customer: each number
           is kept (_fb_doc_numbers).
       ===================================================================== */

    /** The invoice numbers a receipt is for: the list, or the single number of a receipt saved before there was one. @return string[] */
    private static function numbers_of( int $post_id ): array {
        $list = ZRCPT_Guards::doc_numbers( (array) get_post_meta( $post_id, '_fb_doc_numbers', false ) );
        return $list ?: ZRCPT_Guards::doc_numbers( [ get_post_meta( $post_id, '_fb_doc_number', true ) ] );
    }

    /** Are they whole numbers? A receipt saved before this was marked keeps the digits only of a number like INV-1001. */
    public static function numbers_are_whole( int $post_id ): bool {
        return '1' === (string) get_post_meta( $post_id, '_fb_numbers_whole', true );
    }

    /** Is this receipt for one of these invoices? $exact: by the whole number, not by digits that are all the receipt keeps. */
    private static function is_for( int $post_id, array $numbers, bool $exact = false ): bool {
        $digits_kept = ! $exact && ! self::numbers_are_whole( $post_id );
        foreach ( $numbers ? self::numbers_of( $post_id ) : [] as $kept ) {
            foreach ( $numbers as $n ) {
                if ( ZRCPT_Guards::same_number( $kept, $n, $digits_kept ) ) { return true; }
            }
        }
        return false;
    }

    /**
     * The receipt that is for an invoice, by the invoice's number: its list of numbers, or the single one.
     *
     * @param string|int $number Invoice number, as the billing system writes it.
     * @return array|null { post_id, permalink, title, exact, before, material } or null if none. 'exact' is false when the receipt keeps
     *                    only the digits of its numbers, and these are the same: it can be another invoice's.
     */
    public function receipt_for_invoice( $number ) {
        $number = ZRCPT_Guards::doc_number( $number );
        if ( $number === '' ) { return null; }

        $asked = array_values( array_unique( [ $number, (string) preg_replace( '/[^0-9]/', '', $number ) ] ) );
        $q     = new \WP_Query( [
            'post_type'      => self::POST_TYPE,
            'post_status'    => [ 'publish', 'private', 'draft' ],
            'posts_per_page' => 50,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [
                'relation' => 'OR',
                [ 'key' => '_fb_doc_number', 'value' => $asked, 'compare' => 'IN' ],
                [ 'key' => '_fb_doc_numbers', 'value' => $asked, 'compare' => 'IN' ],
            ],
        ] );

        foreach ( [ true, false ] as $exact ) {
            foreach ( array_map( 'intval', (array) $q->posts ) as $receipt_id ) {
                if ( self::is_for( $receipt_id, [ $number ], $exact ) ) {
                    return [
                        'post_id'   => $receipt_id,
                        'permalink' => get_permalink( $receipt_id ),
                        'title'     => get_the_title( $receipt_id ),
                        'exact'     => $exact,
                        'before'    => count( array_filter( (array) get_post_meta( $receipt_id, self::BEFORE_META, true ) ) ), // how many before photos it has
                        'material'  => array_filter( (array) get_post_meta( $receipt_id, ZRCPT_Grades::META, true ), 'is_array' ), // the grade and colour picked for it
                    ];
                }
            }
        }
        return null;
    }

    /**
     * The receipts these customers of the billing system have, the newest first: at most 25. A receipt made before its
     * customer was kept (_fb_customer_id) is not among them.
     *
     * @param string[] $customer_ids
     * @return array<int,array{post_id:int,customer_id:string,permalink:string,address:string,install_date:string,created:string,invoices:string[]}>
     */
    public function receipts_for_customers( array $customer_ids ): array {
        $customer_ids = array_values( array_unique( array_filter( array_map( static function ( $c ) { return trim( (string) $c ); }, $customer_ids ), 'strlen' ) ) );
        if ( ! $customer_ids ) {
            return [];
        }
        $ids = get_posts( [
            'post_type'      => self::POST_TYPE,
            'post_status'    => [ 'publish', 'private', 'draft' ],
            'posts_per_page' => 25,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [ [ 'key' => '_fb_customer_id', 'value' => $customer_ids, 'compare' => 'IN' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
        ] );
        $day = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y';
        $out = [];
        foreach ( array_map( 'intval', (array) $ids ) as $pid ) {
            $post  = get_post( $pid );
            $out[] = [
                'post_id'      => $pid,
                'customer_id'  => (string) get_post_meta( $pid, '_fb_customer_id', true ),
                'permalink'    => (string) get_permalink( $pid ),
                'address'      => (string) get_post_meta( $pid, '_address_short', true ),
                'install_date' => (string) get_post_meta( $pid, '_install_date', true ),
                'created'      => $post ? (string) mysql2date( $day, (string) $post->post_date ) : '',
                'invoices'     => self::numbers_of( $pid ),
            ];
        }
        return $out;
    }

    /**
     * What the lookup found, with what may be done with each:
     *   is_invoice   only an invoice can have a receipt
     *   receipted    { post_id, permalink, title } of the receipt it has already, or null
     *   selectable   an invoice without a receipt
     *   suggested    ticked at first: the same, when it is the only one; of several, a person ticks theirs
     *   reason       why one cannot be chosen
     * Invoices first, the newest first.
     *
     * @param array $matches Raw matches from ZRCPT_FreshBooks::search().
     * @return array { matches, invoice_count, selectable_count, has_estimates_only }
     */
    public function annotate_matches_for_receipt( array $matches ): array {
        $out = [];
        $invoice_count = 0;
        $selectable_count = 0;

        foreach ( $matches as $m ) {
            $type      = strtolower( (string) ( $m['type'] ?? '' ) );
            $is_invoice = ( $type === 'invoice' );
            $m['is_invoice'] = $is_invoice;

            if ( $is_invoice ) {
                $invoice_count++;
                $existing = $this->receipt_for_invoice( $m['number'] ?? '' );
                if ( $existing ) {
                    $m['receipted']  = $existing;
                    $m['selectable'] = false;
                    $m['suggested']  = false;
                    $m['reason']     = 'This invoice has a receipt already.';
                } else {
                    $m['receipted']  = null;
                    $m['selectable'] = true;
                    $m['suggested']  = true;
                    $selectable_count++;
                }
            } else {
                $m['receipted']  = null;
                $m['selectable'] = false;
                $m['suggested']  = false;
                $m['reason']     = ( $type === 'estimate' )
                    ? 'Estimate, not yet invoiced. Receipts can only be made from invoices.'
                    : 'Not an invoice: cannot be receipted.';
            }
            $out[] = $m;
        }
        if ( $selectable_count > 1 ) {
            // Ticked for them, the one somebody taps would be the one left out of the receipt.
            $out = array_map( static function ( $m ) { $m['suggested'] = false; return $m; }, $out );
        }

        usort( $out, function ( $a, $b ) {
            $ai = ! empty( $a['is_invoice'] ) ? 0 : 1;
            $bi = ! empty( $b['is_invoice'] ) ? 0 : 1;
            if ( $ai !== $bi ) { return $ai - $bi; }
            $an = (int) preg_replace( '/[^0-9]/', '', (string) ( $a['number'] ?? 0 ) );
            $bn = (int) preg_replace( '/[^0-9]/', '', (string) ( $b['number'] ?? 0 ) );
            return $bn - $an;
        } );

        return [
            'matches'            => $out,
            'invoice_count'      => $invoice_count,
            'selectable_count'   => $selectable_count,
            'has_estimates_only' => ( $invoice_count === 0 && ! empty( $out ) ),
        ];
    }

    /* =====================================================================
       APPROVE & SEND
       ---------------------------------------------------------------------
       Whoever makes a receipt answers for it: they scroll through all of it
       and approve it before it can go to the customer. The approval keeps who,
       when, from which address and browser, and a hash of the exact page they
       saw; a page that changes needs a new one.

       Approving sends nothing. Sending is a step of its own in History (the
       filter zrcpt_auto_send_on_approve joins the two).
       ===================================================================== */

    /** The nonce, and who may use Receipts. The person's id, or the request ends here. */
    private function approve_send_guard(): int {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! self::user_can_access() ) {
            wp_send_json_error( [ 'message' => 'You are not allowed to do that.' ] );
        }
        $uid = get_current_user_id();
        if ( ! $uid ) {
            wp_send_json_error( [ 'message' => 'You must be signed in.' ] );
        }
        return (int) $uid;
    }

    /** One of our receipts that this person may act on, or the request ends here. */
    private function require_receipt_post( $post_id ): \WP_Post {
        $post_id = (int) $post_id;
        $post = $post_id ? get_post( $post_id ) : null;
        if ( ! $post || $post->post_type !== self::POST_TYPE ) {
            wp_send_json_error( [ 'message' => 'Receipt not found.' ] );
        }
        if ( ! self::current_user_can_manage_receipt( (int) $post->ID ) ) {
            wp_send_json_error( [ 'message' => 'You are not allowed to act on this receipt.' ], 403 );
        }
        return $post;
    }

    /**
     * The client IP an approval, a deletion request or a rate limit records: the connection's address
     * (ZDZ_Client_IP::get(): REMOTE_ADDR, or a trusted proxy's value on zdz_client_ip). Never a forwarded header,
     * which the client writes itself. '' when there is none.
     */
    private function client_ip(): string {
        if ( class_exists( 'ZDZ_Client_IP' ) ) {
            return ZDZ_Client_IP::get();
        }
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- validated by FILTER_VALIDATE_IP on the next line; anything else becomes ''
        return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
    }

    /**
     * Where a receipt stands: approved, sent, and by whom and when, in words.
     */
    public function get_approval_state( int $post_id ): array {
        $approved_at = (string) get_post_meta( $post_id, '_approved_at', true );
        $sent_at     = (string) get_post_meta( $post_id, '_sent_at', true );
        $by_name     = (string) get_post_meta( $post_id, '_approved_by_name', true );

        $approved = ( $approved_at !== '' );
        $sent     = ( $sent_at !== '' );

        $by_uid   = (int) get_post_meta( $post_id, '_approved_by_user_id', true );
        $is_me    = ( $by_uid && $by_uid === get_current_user_id() );

        // Made again after it was sent: the customer has the page as it was then, and not this one yet.
        $prev_sent = (string) get_post_meta( $post_id, '_prev_sent_at', true );

        return [
            'approved'        => $approved,
            'approved_at'     => $approved_at ? mysql2date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'M j, Y g:i a' ), $approved_at ) : '',
            'approved_by'     => $by_name,
            'approved_by_me'  => $is_me,
            'sent'            => $sent,
            'sent_at'         => $sent_at ? mysql2date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'M j, Y g:i a' ), $sent_at ) : '',
            'prev_sent_at'    => ( ! $sent && $prev_sent !== '' ) ? mysql2date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'M j, Y g:i a' ), $prev_sent ) : '',
            'can_send'        => ( get_post_meta( $post_id, '_customer_email', true ) !== '' ),
        ];
    }

    /** What a reviewer has to look at about the materials of a stored receipt, for the person who asks. @return string[] */
    private function material_checks( int $post_id ): array {
        $kept = array_filter( (array) get_post_meta( $post_id, ZRCPT_Grades::LOOK_META, true ), 'is_array' );
        $may  = $kept ? ZRCPT_Grades::may_see( get_current_user_id() ) : [];
        return array_merge( [], ...array_map( static function ( $m ) use ( $may ) { return ZRCPT_Grades::checks( $m, $may ); }, array_values( $kept ) ) );
    }

    /**
     * zrcpt_receipt_detail: one receipt for Review & Approve. The page is the stored one, which the customer will see, and
     * the customer's email address is not in the answer.
     */
    public function ajax_receipt_detail() {
        $this->approve_send_guard();
        $post = $this->require_receipt_post( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;

        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        // The preview is same-origin: never hand it a page that has not been sanitized.
        if ( $html !== '' && ! $this->is_sanitized( $post_id, $html ) ) {
            $html = $this->sanitize_stored_receipt( $post_id, $html );
        }

        wp_send_json_success( [
            'post_id'     => $post_id,
            'title'       => get_the_title( $post_id ),
            'address'     => (string) get_post_meta( $post_id, '_address_short', true ),
            'install_date'=> (string) get_post_meta( $post_id, '_install_date', true ),
            'permalink'   => get_permalink( $post_id ),
            'html'        => $html,
            'photos'      => $this->extract_receipt_photos( $html ),
            'state'       => $this->get_approval_state( $post_id ),
            // what to look at before approving, as far as this account may know where it comes from
            'warnings'    => $this->material_checks( $post_id ),
        ] + $this->review_photo_view( $post_id, $html ) );
    }

    /**
     * zrcpt_remove_photos: take photos off a receipt in Review & Approve. They stay in the media library. The page
     * changes, so it needs a new approval.
     *
     * Input: post_id, urls[] (the photos, by their address in the stored page).
     */
    public function ajax_remove_photos() {
        $this->approve_send_guard();
        $post = $this->require_receipt_post( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;

        $remove = [];
        if ( isset( $_POST['urls'] ) && is_array( $_POST['urls'] ) ) {
            $remove = array_map( 'strval', wp_unslash( $_POST['urls'] ) );
        } elseif ( isset( $_POST['urls'] ) ) {
            $decoded = json_decode( wp_unslash( (string) $_POST['urls'] ), true );
            if ( is_array( $decoded ) ) { $remove = array_map( 'strval', $decoded ); }
        }
        $remove = array_values( array_unique( array_filter( array_map( 'trim', $remove ) ) ) );
        if ( empty( $remove ) ) {
            wp_send_json_error( [ 'message' => 'No photos were selected to remove.' ] );
        }

        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        if ( $html === '' ) {
            wp_send_json_error( [ 'message' => 'This receipt has no content.' ] );
        }

        $current = $this->extract_receipt_photos( $html );
        if ( empty( $current ) ) {
            wp_send_json_error( [ 'message' => 'No photos found on this receipt.' ] );
        }

        // The set to keep, in original order.
        $remove_set = array_fill_keys( $remove, true );
        $kept = array_values( array_filter( $current, function ( $u ) use ( $remove_set ) {
            return ! isset( $remove_set[ $u ] );
        } ) );

        $removed_count = count( $current ) - count( $kept );
        if ( $removed_count <= 0 ) {
            wp_send_json_error( [ 'message' => 'Those photos are not on this receipt (it may have changed). Please reopen and try again.' ] );
        }
        // A receipt keeps at least one photo.
        if ( empty( $kept ) ) {
            wp_send_json_error( [ 'message' => 'You can’t remove every photo: a receipt needs at least one. Leave one photo, or regenerate the receipt instead.' ] );
        }

        $new_html = $this->rewrite_receipt_photos( $html, $kept );
        if ( $new_html === null || $new_html === $html ) {
            wp_send_json_error( [ 'message' => 'Could not update the receipt photos. Please regenerate the receipt.' ] );
        }

        // The full-size photos follow; the invoice panel stays as it is.
        if ( class_exists( 'ZRCPT_Finalize' ) ) {
            $new_html = ZRCPT_Finalize::refresh_fullsize_gallery( $new_html, $kept );
            $new_html = ZRCPT_Finalize::sanitize( $new_html );
        }

        $this->store_receipt_html( $post_id, $new_html, false );

        $this->prune_source_media_ids( $post_id, $remove );

        // The page changed: it needs a new approval.
        $this->invalidate_approval( $post_id );

        error_log( sprintf(
            'ZRCPT REMOVE PHOTOS: post_id=%d removed=%d kept=%d',
            $post_id, $removed_count, count( $kept )
        ) );

        wp_send_json_success( [
            'post_id'       => $post_id,
            'html'          => $new_html,
            'photos'        => $this->extract_receipt_photos( $new_html ),
            'removed_count' => $removed_count,
            'state'         => $this->get_approval_state( $post_id ),
        ] + $this->review_photo_view( $post_id, $new_html ) );
    }

    /**
     * zrcpt_reorder_photos: put the photos of a receipt in another order in Review & Approve. The list must be the same
     * photos, none added and none missing. The page changes, so it needs a new approval.
     *
     * Input: post_id, order[] (every photo, by its address in the stored page).
     */
    public function ajax_reorder_photos() {
        $this->approve_send_guard();
        $post = $this->require_receipt_post( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;

        $order = [];
        if ( isset( $_POST['order'] ) && is_array( $_POST['order'] ) ) {
            $order = array_map( 'strval', wp_unslash( $_POST['order'] ) );
        } elseif ( isset( $_POST['order'] ) ) {
            $decoded = json_decode( wp_unslash( (string) $_POST['order'] ), true );
            if ( is_array( $decoded ) ) { $order = array_map( 'strval', $decoded ); }
        }
        $order = array_values( array_filter( array_map( 'trim', $order ) ) );
        if ( empty( $order ) ) {
            wp_send_json_error( [ 'message' => 'No photo order was provided.' ] );
        }

        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        if ( $html === '' ) {
            wp_send_json_error( [ 'message' => 'This receipt has no content.' ] );
        }

        $current = $this->extract_receipt_photos( $html );
        if ( empty( $current ) ) {
            wp_send_json_error( [ 'message' => 'No photos found on this receipt.' ] );
        }

        // The same photos: one may have been taken off in another tab.
        $a = $current; $b = $order;
        sort( $a ); sort( $b );
        if ( $a !== $b ) {
            wp_send_json_error( [ 'message' => 'The photo set changed since you opened it. Please reopen the receipt and try again.' ] );
        }

        if ( $order === $current ) {
            wp_send_json_success( [
                'post_id'   => $post_id,
                'html'      => $html,
                'photos'    => $current,
                'reordered' => false,
                'state'     => $this->get_approval_state( $post_id ),
            ] + $this->review_photo_view( $post_id, $html ) );
        }

        $new_html = $this->rewrite_receipt_photos( $html, $order );
        if ( $new_html === null || $new_html === $html ) {
            wp_send_json_error( [ 'message' => 'Could not reorder the receipt photos. Please regenerate the receipt.' ] );
        }

        // The full-size photos follow.
        if ( class_exists( 'ZRCPT_Finalize' ) ) {
            $new_html = ZRCPT_Finalize::refresh_fullsize_gallery( $new_html, $order );
            $new_html = ZRCPT_Finalize::sanitize( $new_html );
        }

        $this->store_receipt_html( $post_id, $new_html, false );

        $this->invalidate_approval( $post_id );

        error_log( sprintf(
            'ZRCPT REORDER PHOTOS: post_id=%d count=%d',
            $post_id, count( $order )
        ) );

        wp_send_json_success( [
            'post_id'   => $post_id,
            'html'      => $new_html,
            'photos'    => $this->extract_receipt_photos( $new_html ),
            'reordered' => true,
            'state'     => $this->get_approval_state( $post_id ),
        ] + $this->review_photo_view( $post_id, $new_html ) );
    }

    /**
     * The photos of a stored page, in order. A page made on a site that had 2.1 or older lists them in its script
     * (`const images = [ 'a', 'b' ];`); every other page has them in its gallery.
     *
     * @param string $html Stored _receipt_html.
     * @return string[] Photo URLs, in order.
     */
    private function extract_receipt_photos( string $html ): array {
        if ( $html === '' ) { return []; }

        if ( preg_match( '/const\s+images\s*=\s*\[(.*?)\]\s*;/s', $html, $m ) ) {
            $inner = $m[1];
            if ( preg_match_all( '/([\'"])(.*?)\1/s', $inner, $um ) ) {
                $urls = array_map( function ( $u ) { return html_entity_decode( $u ); }, $um[2] );
                $urls = array_values( array_filter( array_map( 'trim', $urls ) ) );
                if ( ! empty( $urls ) ) { return $urls; }
            }
        }

        if ( preg_match( '/<div class="gallery">(.*?)<\/div>\s*<div class="gallery-note">/s', $html, $gm ) ) {
            if ( preg_match_all( '/<img[^>]+src="([^"]+)"/i', $gm[1], $im ) ) {
                return array_values( array_filter( array_map( 'trim', array_map( 'html_entity_decode', $im[1] ) ) ) );
            }
        }
        return [];
    }

    /**
     * The stored page with exactly these photos, in this order: its gallery, the list in the script of an older page,
     * and the number in the link down to the photos. Null when the page has no gallery.
     *
     * @param string   $html Stored HTML.
     * @param string[] $kept Ordered URLs to keep.
     * @return string|null
     */
    private function rewrite_receipt_photos( string $html, array $kept ): ?string {
        // (1) The gallery. The page's script file opens any .gallery-item photo larger, so none carries a handler.
        $items = '';
        foreach ( array_values( $kept ) as $i => $url ) {
            $u = esc_url( $url );
            $items .= '            <div class="gallery-item">' . "\n";
            /* translators: %d: photo number */
            $items .= '                <img src="' . $u . '" alt="' . esc_attr( sprintf( __( 'Photo %d', 'zorderz' ), $i + 1 ) ) . '" loading="eager">' . "\n";
            $items .= '            </div>' . "\n";
        }
        $gallery_new = '<div class="gallery">' . "\n" . $items . '        </div>';
        $replaced = preg_replace(
            '/<div class="gallery">.*?<\/div>(\s*<div class="gallery-note">)/s',
            $this->pcre_safe( $gallery_new ) . '$1',
            $html,
            1,
            $count_gallery
        );
        if ( $replaced === null || ! $count_gallery ) {
            return null;
        }
        $html = $replaced;

        // (2) The list in an older page's script.
        $entries = implode( ",\n            ", array_map( function ( $u ) {
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $u ) . "'";
        }, array_values( $kept ) ) );
        $images_new = 'const images = [' . "\n            " . $entries . "\n        ];";
        $html = preg_replace(
            '/const\s+images\s*=\s*\[.*?\]\s*;/s',
            $this->pcre_safe( $images_new ),
            $html,
            1
        );

        // (3) The number in the link down to the photos. A page made on a site that had 2.1 or older has it in the words
        //     "View N Installation Photos".
        $n = count( $kept );
        $html = preg_replace( '/(<span class="photo-count">)\d+(<\/span>)/', '${1}' . $n . '${2}', (string) $html, 1 );
        $html = preg_replace(
            '/(View\s+)\d+(\s+Installation Photos)/',
            '${1}' . $n . '${2}',
            $html,
            1
        );

        return $html;
    }

    /** Escape a replacement string for use in preg_replace (only `$` and `\`). */
    private function pcre_safe( string $replacement ): string {
        return str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $replacement );
    }

    /**
     * Take the removed photos off the receipt's own list of library photos (_source_media_ids).
     *
     * @param int      $post_id
     * @param string[] $removed_urls
     */
    private function prune_source_media_ids( int $post_id, array $removed_urls ): void {
        $ids = get_post_meta( $post_id, '_source_media_ids', true );
        if ( ! is_array( $ids ) || empty( $ids ) ) { return; }
        if ( ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'get_by_id' ) ) {
            return;
        }
        $removed_set = array_fill_keys( array_map( 'trim', $removed_urls ), true );
        $kept_ids = [];
        foreach ( $ids as $mid ) {
            $row = ZDZ_User_Media::get_by_id( (int) $mid );
            $url = is_array( $row ) ? trim( (string) ( $row['file_url'] ?? '' ) ) : '';
            if ( $url !== '' && isset( $removed_set[ $url ] ) ) { continue; }
            $kept_ids[] = (int) $mid;
        }
        update_post_meta( $post_id, '_source_media_ids', array_values( array_unique( $kept_ids ) ) );
    }

    /* =====================================================================
       THE STORED PAGE: sanitized whenever it is written, checked before it is shown
       ===================================================================== */

    /** Is the stored page marked as cleaned by the current sanitizer revision? */
    private function is_sanitized( int $post_id, ?string $html = null ): bool {
        $html = $html ?? (string) get_post_meta( $post_id, '_receipt_html', true );
        $mark = (string) get_post_meta( $post_id, self::SANITIZE_META, true );
        return $mark !== '' && hash_equals( self::SANITIZE_REV . ':' . hash( 'sha256', $html ), $mark );
    }

    /** Record that $html, as stored, has been through the current sanitizer. */
    private function mark_sanitized( int $post_id, string $html ): void {
        update_post_meta( $post_id, self::SANITIZE_META, self::SANITIZE_REV . ':' . hash( 'sha256', $html ) );
    }

    /**
     * Save sanitized receipt HTML byte-for-byte (update_post_meta() unslashes, so wp_slash()
     * first: a backslash in stored CSS or text survives) and mark it sanitized. $keep_approval
     * is true only for a rewrite that keeps the content (re-sanitizing an older page): an
     * approved receipt stays approved, its hash re-bound to the stored page.
     */
    private function store_receipt_html( int $post_id, string $html, bool $keep_approval ): void {
        update_post_meta( $post_id, '_receipt_html', wp_slash( $html ) );
        $this->mark_sanitized( $post_id, $html );
        if ( $keep_approval && (string) get_post_meta( $post_id, '_approved_at', true ) !== '' ) {
            update_post_meta( $post_id, '_approved_html_hash', hash( 'sha256', $html ) );
        }
    }

    /**
     * Sanitize a stored receipt that has no mark of the current sanitizer (a site that had an earlier release has such
     * pages) and store it: when it is opened for review, approved, or shown. An empty result is stored too: nothing on
     * the page was safe to show, and its link then answers "not found". Returns the page to use.
     */
    private function sanitize_stored_receipt( int $post_id, string $html ): string {
        $new = class_exists( 'ZRCPT_Finalize' ) ? ZRCPT_Finalize::sanitize( $html ) : '';
        if ( $new === $html ) {
            $this->mark_sanitized( $post_id, $html );
            return $html;
        }
        $this->store_receipt_html( $post_id, $new, true );
        error_log( 'ZRCPT SANITIZE: post_id=' . $post_id . ' stored receipt sanitized (rev ' . self::SANITIZE_REV . ').' );
        return $new;
    }

    /**
     * May this request see the public receipt page? Signed-in users with Receipts access:
     * always. Everyone else: only once the receipt was approved or sent (as it is now, or as it was before it was made
     * again), or when it is older than the approval rule.
     * Filter: zrcpt_public_view_allowed( $allowed, $post_id ) — it may only narrow: a filter
     * cannot open an unapproved receipt to the public.
     */
    public function public_view_allowed( int $post_id ): bool {
        $allowed = self::user_can_access()
            || (string) get_post_meta( $post_id, '_approved_at', true ) !== ''
            || (string) get_post_meta( $post_id, '_sent_at', true ) !== ''
            || (string) get_post_meta( $post_id, '_prev_sent_at', true ) !== ''
            || $this->predates_approval_flow( $post_id );
        return self::narrow_only( $allowed, apply_filters( 'zrcpt_public_view_allowed', $allowed, $post_id ) );
    }

    /** A filter may turn a yes into a no, never a no into a yes. */
    public static function narrow_only( bool $decided, $filtered ): bool {
        return $decided && (bool) $filtered;
    }

    /**
     * Record when the approval rule started on this install (option
     * `zrcpt_approval_cutoff_gmt`, 'Y-m-d H:i:s' GMT): the first request that runs this
     * code writes the current time, once. Receipt links shared before then keep working
     * (see predates_approval_flow()); every receipt made after it needs an approval before
     * its link opens for the public. On a fresh install the moment is its first boot, so
     * nothing predates it. A stored value is never moved, including an empty one an
     * administrator set to require approval for every receipt.
     */
    public function maybe_set_approval_cutoff() {
        $now = self::approval_cutoff_to_record( get_option( 'zrcpt_approval_cutoff_gmt', false ), gmdate( 'Y-m-d H:i:s' ) );
        if ( null !== $now ) {
            add_option( 'zrcpt_approval_cutoff_gmt', $now );
        }
    }

    /** Pure: the time to record on first run (nothing stored yet), otherwise null. */
    public static function approval_cutoff_to_record( $stored, string $now ): ?string {
        return ( false === $stored ) ? $now : null;
    }

    /** On a receipt that came from another site (Company Data): what approval_mark() said there. */
    const RULE_SINCE = '_approval_rule_since';
    const RULE_HOLDS = 'approval';

    /**
     * Created and last changed before the approval rule began, and never reviewed: its link was shared before there was a
     * rule, and stays working. The rule began here when it first ran (maybe_set_approval_cutoff()); with an empty cutoff
     * nothing predates it and every receipt needs an approval.
     */
    private function predates_approval_flow( int $post_id ): bool {
        return self::RULE_HOLDS !== self::approval_mark( $post_id );
    }

    /**
     * What a receipt takes along to another site: when the rule began, for one that predates it, and RULE_HOLDS for every
     * other. A receipt that came with such a mark is judged by it: the moment the rule began here says nothing about a
     * receipt made somewhere else, and every one of those is older.
     */
    public static function approval_mark( int $post_id ): string {
        $date   = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D';
        $cutoff = trim( (string) get_option( 'zrcpt_approval_cutoff_gmt', '' ) );
        if ( ! preg_match( $date, $cutoff ) ) {
            return self::RULE_HOLDS;
        }
        $came = (string) get_post_meta( $post_id, self::RULE_SINCE, true );
        if ( '' !== $came ) {
            if ( ! preg_match( $date, $came ) ) {
                return self::RULE_HOLDS;
            }
            $cutoff = $came;
        }
        $log = get_post_meta( $post_id, '_approval_log', true );
        if ( is_array( $log ) && ! empty( $log ) ) {
            return self::RULE_HOLDS;
        }
        $post = get_post( $post_id );
        if ( ! $post || ! self::before_cutoff( (string) ( $post->post_date_gmt ?? '' ), (string) ( $post->post_modified_gmt ?? '' ), $cutoff ) ) {
            return self::RULE_HOLDS;
        }
        return $cutoff;
    }

    /** Pure: created before $cutoff, and not changed since (a redo moves the modified date). */
    public static function before_cutoff( string $created, string $changed, string $cutoff ): bool {
        $empty = [ '', '0000-00-00 00:00:00' ];
        if ( $cutoff === '' || in_array( $created, $empty, true ) || strcmp( $created, $cutoff ) >= 0 ) {
            return false;
        }
        return in_array( $changed, $empty, true ) || strcmp( $changed, $cutoff ) < 0;
    }

    /** The URL of the folder the receipt page's script is served from. */
    private function receipt_script_base(): string {
        return defined( 'ZRCPT_URL' ) ? trailingslashit( ZRCPT_URL ) . 'assets/js/' : '';
    }

    /**
     * Content-Security-Policy for the public receipt page. Scripts only from this app's
     * receipt script file's folder (not all of 'self': WordPress answers ?_jsonp= callbacks
     * on its own origin); images from any https host (receipt photos may live on a CDN);
     * fonts and font stylesheets only from the hosts in `zrcpt_receipt_font_hosts` (none by
     * default). Filter: zrcpt_receipt_csp.
     */
    public function receipt_csp(): string {
        return (string) apply_filters( 'zrcpt_receipt_csp', self::build_csp( $this->receipt_script_base(), ZRCPT_Sanitize::font_hosts() ) );
    }

    /** Pure: the policy string for a script folder and the allowed font hosts. */
    public static function build_csp( string $script_base, array $font_hosts ): string {
        $script = $script_base !== '' ? $script_base : "'none'";
        $styles = "'self' 'unsafe-inline'";
        $fonts  = "'self' data:";
        foreach ( $font_hosts as $h ) {
            $styles .= ' https://' . $h;
            $fonts  .= ' https://' . $h;
        }
        return "default-src 'none'; script-src " . $script . "; img-src 'self' data: https:; media-src 'self' https:; "
            . 'style-src ' . $styles . '; font-src ' . $fonts . '; '
            . "connect-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";
    }

    /**
     * Load the page's behaviour (the photo lightbox and "Print this page" links) from a file,
     * added at serve time only. The stored receipt carries no inline script, so the page's
     * CSP can forbid it.
     */
    private function inject_receipt_runtime( string $html ): string {
        $base = $this->receipt_script_base();
        if ( $base === '' ) {
            return $html;
        }
        $ver = rawurlencode( function_exists( 'zrcpt_asset_ver' ) ? zrcpt_asset_ver( 'assets/js/zrcpt-receipt.js' ) : ZRCPT_VERSION );
        return $html . "\n" . '<script src="' . esc_url( $base . 'zrcpt-receipt.js?ver=' . $ver ) . '" defer></script>' . "\n";
    }

    /**
     * Take the approval back, because the page changed: the receipt needs a new one before it can be sent. The log of
     * approvals (_approval_log) stays whole.
     *
     * @param int $post_id
     */
    private function invalidate_approval( int $post_id ): void {
        foreach ( [
            '_approved_by_user_id', '_approved_by_name', '_approved_by_email',
            '_approved_at', '_approved_ip', '_approved_user_agent', '_approved_html_hash',
        ] as $key ) {
            delete_post_meta( $post_id, $key );
        }
    }

    /**
     * zrcpt_approve_receipt: the signed-in person approves a receipt. The page sends the hash of what it showed, and that
     * must be the stored page's: the approval is for exactly that page.
     */
    public function ajax_approve_receipt() {
        $uid  = $this->approve_send_guard();
        $post = $this->require_receipt_post( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;

        // The page sends it once the whole receipt was scrolled through and the box is ticked.
        $confirmed = isset( $_POST['confirm'] ) && in_array( (string) $_POST['confirm'], [ '1', 'true', 'on', 'yes' ], true );
        if ( ! $confirmed ) {
            wp_send_json_error( [ 'message' => 'Please confirm you have read and approved the receipt.' ] );
        }

        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        if ( $html !== '' && ! $this->is_sanitized( $post_id, $html ) ) {
            $html = $this->sanitize_stored_receipt( $post_id, $html );
        }
        if ( $html === '' ) {
            wp_send_json_error( [ 'message' => 'This receipt has no content to approve.' ] );
        }
        $server_hash = hash( 'sha256', $html );

        $client_hash = isset( $_POST['html_hash'] ) ? preg_replace( '/[^a-f0-9]/i', '', (string) $_POST['html_hash'] ) : '';
        if ( $client_hash === '' || ! hash_equals( $server_hash, strtolower( $client_hash ) ) ) {
            wp_send_json_error( [ 'message' => 'The receipt changed since you opened it. Please re-open and review it again.' ] );
        }

        // Sanitized once more: nothing that can run is ever on a page the customer opens. A page that is clean already,
        // as it should be, does not change.
        $clean = class_exists( 'ZRCPT_Finalize' ) ? ZRCPT_Finalize::sanitize( $html ) : $html;
        if ( $clean !== $html ) {
            error_log( 'ZRCPT APPROVE: the sanitizer removed active content from stored HTML for post ' . $post_id );
            $html = $clean;
        }
        if ( $html === '' ) {
            wp_send_json_error( [ 'message' => 'This receipt has no content that is safe to show.' ] );
        }
        $this->store_receipt_html( $post_id, $html, false );
        $server_hash = hash( 'sha256', $html );

        $user = get_userdata( $uid );
        $name = $user ? ( $user->display_name ?: $user->user_login ) : ( 'User #' . $uid );
        $now  = current_time( 'mysql' );

        update_post_meta( $post_id, '_approved_by_user_id', $uid );
        update_post_meta( $post_id, '_approved_by_name',    sanitize_text_field( $name ) );
        update_post_meta( $post_id, '_approved_by_email',   sanitize_email( (string) ( $user->user_email ?? '' ) ) );
        update_post_meta( $post_id, '_approved_at',         $now );
        update_post_meta( $post_id, '_approved_ip',         $this->client_ip() );
        update_post_meta( $post_id, '_approved_user_agent', sanitize_text_field( substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 300 ) ) );
        update_post_meta( $post_id, '_approved_html_hash',  $server_hash );

        // Every approval stays in the log.
        $log = get_post_meta( $post_id, '_approval_log', true );
        if ( ! is_array( $log ) ) { $log = []; }
        $log[] = [
            'user_id'    => $uid,
            'name'       => $name,
            'at'         => $now,
            'ip'         => $this->client_ip(),
            'html_hash'  => $server_hash,
        ];
        update_post_meta( $post_id, '_approval_log', $log );

        error_log( sprintf(
            'ZRCPT APPROVE: post_id=%d approved_by=%s (uid %d) at=%s ip=%s hash=%s',
            $post_id, $name, $uid, $now, $this->client_ip(), substr( $server_hash, 0, 12 )
        ) );

        zrcpt_usage( 'receipt_approved', $post_id, [ 'uid' => $uid ] );

        // Sending is a click of its own, unless a business joins the two with this filter.
        $auto_sent       = null;  // null: not tried
        $auto_send_error = '';
        if ( apply_filters( 'zrcpt_auto_send_on_approve', false, $post_id ) ) {
            $auto_result = $this->deliver_receipt_email( $post_id, $uid, true );
            if ( is_wp_error( $auto_result ) ) {
                $auto_sent       = false;
                $auto_send_error = $auto_result->get_error_message();
                error_log( 'ZRCPT AUTO-SEND failed for post ' . $post_id . ': ' . $auto_send_error );
            } else {
                $auto_sent = true;
            }
        }

        wp_send_json_success( [
            'message'         => 'Receipt approved. You can now send it to the customer.',
            'state'           => $this->get_approval_state( $post_id ),
            'auto_sent'       => $auto_sent,        // true | false | null
            'auto_send_error' => $auto_send_error,
        ] );
    }

    /**
     * zrcpt_send_receipt: email the customer the link to their receipt. It must be approved as it is now, and the
     * customer's address must be on record in the billing system or the CRM: nobody sees or types it here.
     */
    public function ajax_send_receipt() {
        $uid  = $this->approve_send_guard();
        $post = $this->require_receipt_post( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;

        $result = $this->deliver_receipt_email( $post_id, $uid, false );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        zrcpt_usage( 'receipt_sent', $post_id, [ 'uid' => $uid ] ); // here, where a person pressed Send: not for one its approval sent
        wp_send_json_success( [
            'message' => 'Receipt sent to the customer.',
            'state'   => $this->get_approval_state( $post_id ),
        ] );
    }

    /**
     * Send an approved receipt, from the business's own sender for documents (Business Profile), and log it.
     *
     * @param int  $post_id The receipt.
     * @param int  $uid     Who sends it.
     * @param bool $is_auto Sent by its approval (zrcpt_auto_send_on_approve).
     * @return true|\WP_Error
     */
    private function deliver_receipt_email( int $post_id, int $uid, bool $is_auto = false ) {
        // 1) Approved, and the page is still the one that was approved.
        $approved_at = (string) get_post_meta( $post_id, '_approved_at', true );
        if ( $approved_at === '' ) {
            return new \WP_Error( 'not_approved', 'Approve the receipt before sending it.' );
        }
        $html = (string) get_post_meta( $post_id, '_receipt_html', true );
        $approved_hash = (string) get_post_meta( $post_id, '_approved_html_hash', true );
        if ( $html === '' ) {
            return new \WP_Error( 'no_html', 'This receipt has no content to send.' );
        }
        if ( $approved_hash === '' || ! hash_equals( $approved_hash, hash( 'sha256', $html ) ) ) {
            return new \WP_Error( 'stale_approval', 'This receipt changed after it was approved. Please review and approve it again before sending.' );
        }

        // 2) The address on record.
        $to = sanitize_email( (string) get_post_meta( $post_id, '_customer_email', true ) );
        if ( $to === '' || ! is_email( $to ) ) {
            return new \WP_Error( 'no_email', 'Neither the billing system nor the CRM has an email address for this customer, so the receipt cannot be sent from here.' );
        }

        $first_name = $this->customer_first_name( (string) get_post_meta( $post_id, '_customer_name', true ) );
        $address    = (string) get_post_meta( $post_id, '_address_short', true );
        $receipt_url= self::link_to_send( $post_id );

        $subject = 'Your receipt' . ( $address !== '' ? ' for ' . $address : '' );
        $body    = $this->build_receipt_email_html( $first_name, $address, $receipt_url, self::receipt_file_url( $post_id, (string) get_post_meta( $post_id, '_receipt_html', true ) ) );

        // 3) Send.
        $headers = [
            'From: ' . $this->receipt_from_name() . ' <' . $this->receipt_from_email() . '>',
            'Content-Type: text/html; charset=UTF-8',
        ];

        // Another plugin may set the type of every email: this one is HTML.
        $force_html = function () { return 'text/html'; };
        add_filter( 'wp_mail_content_type', $force_html, 99 );
        $sent = wp_mail( $to, $subject, $body, $headers );
        remove_filter( 'wp_mail_content_type', $force_html, 99 );

        if ( ! $sent ) {
            error_log( 'ZRCPT SEND FAIL: post_id=' . $post_id . ' to=' . $to );
            return new \WP_Error( 'mail_failed', 'The email could not be sent. Please check the mail configuration and try again.' );
        }

        // 4) Log it.
        $now  = current_time( 'mysql' );
        $user = get_userdata( $uid );
        $name = $user ? ( $user->display_name ?: $user->user_login ) : ( 'User #' . $uid );

        update_post_meta( $post_id, '_sent_at', $now );
        update_post_meta( $post_id, '_sent_to', $to );
        update_post_meta( $post_id, '_sent_by_user_id', $uid );
        update_post_meta( $post_id, '_sent_by_name', sanitize_text_field( $name ) );
        delete_post_meta( $post_id, '_prev_sent_at' );

        $send_log = get_post_meta( $post_id, '_send_log', true );
        if ( ! is_array( $send_log ) ) { $send_log = []; }
        $send_log[] = [
            'at'      => $now,
            'to'      => $to,
            'by'      => $name,
            'by_uid'  => $uid,
            'auto'    => $is_auto,
        ];
        update_post_meta( $post_id, '_send_log', $send_log );

        error_log( sprintf(
            'ZRCPT SEND: post_id=%d to=%s by=%s (uid %d) auto=%s at=%s (send #%d)',
            $post_id, $to, $name, $uid, $is_auto ? 'yes' : 'no', $now, count( $send_log )
        ) );

        return true;
    }

    /**
     * The sender's name of receipt emails: the Business Profile's sender for documents, else the site's name.
     */
    private function receipt_from_name(): string {
        $name = '';
        if ( class_exists( 'ZDZ_Business_Profile' ) ) {
            $sender = ZDZ_Business_Profile::sender( 'documents' );
            $name   = (string) ( $sender['name'] ?? '' );
        }
        if ( $name === '' ) {
            $name = get_bloginfo( 'name' );
        }
        return (string) apply_filters( 'zrcpt_email_from_name', $name );
    }

    /** The sender's address of receipt emails: the same sender's, else the administrator's. */
    private function receipt_from_email(): string {
        $email = '';
        if ( class_exists( 'ZDZ_Business_Profile' ) ) {
            $sender = ZDZ_Business_Profile::sender( 'documents' );
            $email  = (string) ( $sender['email'] ?? '' );
        }
        if ( $email === '' ) {
            $email = (string) get_option( 'admin_email' );
        }
        return (string) apply_filters( 'zrcpt_email_from_email', $email );
    }

    /** The customer's first name for the greeting, or "there". */
    private function customer_first_name( string $full_name ): string {
        $full_name = trim( $full_name );
        if ( $full_name === '' ) { return 'there'; }
        $parts = preg_split( '/\s+/', $full_name );
        return $parts[0] !== '' ? $parts[0] : 'there';
    }

    /**
     * The email that tells a customer their receipt is ready, with a button that opens it. The names and colours are the
     * Business Profile's.
     */
    private function build_receipt_email_html( string $first_name, string $address, string $receipt_url, string $file_url = '' ): string {
        $url   = esc_url( $receipt_url );
        $fname = esc_html( $first_name );
        $addr  = $address !== '' ? esc_html( $address ) : '';

        $biz_name  = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' );
        $sign_name = $this->receipt_from_name();
        $header_bg = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.ramp.600', '#433FBD' ) : '#433FBD';
        $btn_bg    = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.ramp.500', '#5150D6' ) : '#5150D6';
        $biz_name  = esc_html( $biz_name );
        $sign_name = esc_html( $sign_name );
        $header_bg = esc_attr( $header_bg );
        $btn_bg    = esc_attr( $btn_bg );

        $addr_line = $addr !== ''
            ? '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#333333;">Your work at <strong>' . $addr . '</strong> is complete, and your receipt is ready.</p>'
            : '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#333333;">Your work is complete, and your receipt is ready.</p>';

        return '<!DOCTYPE html>
<html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
@media (prefers-color-scheme: dark) {
  .zrcpt-email-wrapper { background-color:#1a1a1a !important; }
  .zrcpt-email-card { background-color:#2a2a2a !important; border-color:#3a3a3a !important; }
  .zrcpt-email-body { color:#e0e0e0 !important; }
  .zrcpt-email-body p { color:#e0e0e0 !important; }
  .zrcpt-email-sig-name { color:#e0e0e0 !important; }
  .zrcpt-email-sig { color:#b0b0b0 !important; }
}
</style>
</head>
<body style="margin:0;padding:0;font-family:Arial,Helvetica,sans-serif;">
<table class="zrcpt-email-wrapper" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f5f5f5;">
<tr><td align="center" style="padding:30px 15px;">
<table class="zrcpt-email-card" width="600" cellpadding="0" cellspacing="0" border="0" style="background-color:#ffffff;border-radius:8px;border:1px solid #e0e0e0;">

<!-- Header -->
<tr><td class="zrcpt-email-header" style="background-color:' . $header_bg . ';padding:24px 30px;border-radius:8px 8px 0 0;">
<h1 style="margin:0;color:#ffffff;font-size:22px;font-weight:600;">' . $biz_name . '</h1>
</td></tr>

<!-- Body -->
<tr><td class="zrcpt-email-body" style="padding:30px;color:#333333;">
<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#333333;">Hi ' . $fname . ',</p>
' . $addr_line . '
<p style="margin:0 0 24px;font-size:15px;line-height:1.6;color:#333333;">You can view and save your receipt here:</p>

<!-- CTA Button -->
<table cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px;">
<tr><td align="center" style="background-color:' . $btn_bg . ';border-radius:8px;">
<a href="' . $url . '" target="_blank" style="display:inline-block;padding:14px 32px;color:#ffffff;font-size:16px;font-weight:700;text-decoration:none;letter-spacing:0.5px;">
View your receipt
</a>
</td></tr>
</table>

<p style="margin:0 0 8px;font-size:14px;line-height:1.6;color:#666666;">If the button doesn\'t work, copy and paste this link into your browser:<br><a href="' . $url . '" style="color:' . $header_bg . ';">' . $url . '</a></p>
' . ( $file_url !== '' ? '<p style="margin:0 0 8px;font-size:14px;line-height:1.6;color:#666666;"><a href="' . esc_url( $file_url ) . '" style="color:' . $header_bg . ';">' . esc_html__( 'Download your receipt as a PDF', 'zorderz' ) . '</a></p>' : '' ) . '
<p style="margin:16px 0 8px;font-size:15px;line-height:1.6;color:#333333;">Thank you for your business,</p>
<p style="margin:0;font-size:15px;line-height:1.6;">
<span class="zrcpt-email-sig-name" style="font-weight:600;color:#333333;">' . $sign_name . '</span>
</p>
</td></tr>

</table>
</td></tr></table>
</body></html>';
    }

    /* =====================================================================
       MANAGE RECEIPTS, AND ASKING FOR A DELETION
         • Administrators: a table of every receipt in wp-admin, to delete one
           (it goes to the Trash and its link stops at once), restore it (with
           the same link), delete it for good, or give it a new link.
         • Everyone else asks for a deletion in History, with a reason. The
           administrators see it here and by email, and agree or decline; who
           asked can take it back.

       _delete_request      the open request { user_id, name, reason, at, ip }
       _delete_request_log  every request and what became of it
       ===================================================================== */

    /** How many deletion requests are open. */
    public function pending_delete_request_count(): int {
        static $count = null;
        if ( null !== $count ) { return $count; }
        $q = new \WP_Query( [
            'post_type'      => self::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [ [ 'key' => '_delete_request', 'compare' => 'EXISTS' ] ],
        ] );
        $count = (int) $q->found_posts;
        return $count;
    }

    /** The pending deletion request on a receipt, or null. */
    public function delete_request_of( int $post_id ): ?array {
        $req = get_post_meta( $post_id, '_delete_request', true );
        return ( is_array( $req ) && ! empty( $req['at'] ) ) ? $req : null;
    }

    /** One more line in the receipt's deletion log. */
    private function delreq_log( int $post_id, string $event, array $extra = [] ): void {
        $log = get_post_meta( $post_id, '_delete_request_log', true );
        if ( ! is_array( $log ) ) { $log = []; }
        $user  = get_userdata( get_current_user_id() );
        $log[] = array_merge( [
            'event' => $event, // requested | cancelled | declined | trashed | restored | deleted_forever
            'by'    => $user ? ( $user->display_name ?: $user->user_login ) : 'system',
            'by_id' => get_current_user_id(),
            'at'    => current_time( 'mysql' ),
        ], $extra );
        update_post_meta( $post_id, '_delete_request_log', $log );
    }

    /** Delete a receipt (to the Trash), wherever that was asked for. */
    private function trash_receipt( int $post_id, string $context ): bool {
        $req = $this->delete_request_of( $post_id );
        $ok  = (bool) wp_trash_post( $post_id );
        if ( ! $ok ) { return false; }
        if ( $req ) {
            delete_post_meta( $post_id, '_delete_request' );
            $this->delreq_log( $post_id, 'trashed', [ 'note' => 'approved request by ' . ( $req['name'] ?? '?' ) . ': ' . ( $req['reason'] ?? '' ) ] );
        } else {
            $this->delreq_log( $post_id, 'trashed', [ 'note' => $context ] );
        }
        error_log( sprintf( 'ZRCPT DELETE: post_id=%d trashed (%s) by uid=%d — share link now 404s; restorable from Manage Receipts.',
            $post_id, $context, get_current_user_id() ) );
        try { $this->fb_sync_after_trash( $post_id ); } catch ( \Throwable $e ) {
            error_log( 'ZRCPT FB SYNC: post-trash sync failed for post ' . $post_id . ': ' . $e->getMessage() );
        }
        return true;
    }

    /** Where a receipt stands, for the table: [ key, words ]. */
    public function receipt_state_for_admin( int $post_id ): array {
        $state = $this->get_approval_state( $post_id );
        if ( ! empty( $state['sent'] ) ) {
            return [ 'sent', 'Sent ' . $state['sent_at'] . ( get_post_meta( $post_id, '_sent_to', true ) ? ' → ' . get_post_meta( $post_id, '_sent_to', true ) : '' ) ];
        }
        if ( ! empty( $state['approved'] ) ) {
            return [ 'approved', 'Approved by ' . $state['approved_by'] . ' ' . $state['approved_at'] ];
        }
        if ( ! empty( $state['prev_sent_at'] ) ) {
            return [ 'redone', 'Redone: approve & re-send (previously sent ' . $state['prev_sent_at'] . ')' ];
        }
        return [ 'draft', 'Needs approval' ];
    }

    /* ------------------------------------------------------------------
     * The Manage Receipts page.
     * ------------------------------------------------------------------ */
    public function render_manage_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized.' ); }

        $base_url = admin_url( 'edit.php?post_type=' . self::POST_TYPE . '&page=zorderz-manage' );
        $search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $status   = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all';
        $paged    = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
        $per_page = 20;

        $notices = [
            'trashed'    => [ 'success', 'Receipt moved to Trash. Its share link stops working immediately, and its invoice link line was re-pointed (or blanked if no other receipt exists). You can restore it from the Trash view.' ],
            'restored'   => [ 'success', 'Receipt restored. Its share link works again (same link as before), and the invoice link was re-synced.' ],
            'deleted'    => [ 'success', 'Receipt permanently deleted.' ],
            'declined'   => [ 'success', 'Deletion request declined. The receipt is untouched.' ],
            'fbsynced'   => [ 'success', 'The invoice now has this receipt’s link.' ],
            'fbsync_err' => [ 'error',   'The invoice could not be given this receipt’s link. The debug log says why (lines with ZRCPT FB SYNC).' ],
            'error'      => [ 'error',   'That action could not be completed.' ],
        ];
        if ( isset( $_GET['zrcpt_notice'], $notices[ $_GET['zrcpt_notice'] ] ) ) {
            $n = $notices[ $_GET['zrcpt_notice'] ];
            echo '<div class="notice notice-' . esc_attr( $n[0] ) . ' is-dismissible"><p>' . esc_html( $n[1] ) . '</p></div>';
        }

        $args = [
            'post_type'      => self::POST_TYPE,
            'post_status'    => ( $status === 'trash' ) ? 'trash' : 'publish',
            'posts_per_page' => $per_page,
            'paged'          => $paged,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];
        if ( $search !== '' ) {
            $digits = preg_replace( '/[^0-9]/', '', $search );
            if ( $digits !== '' && $digits === preg_replace( '/[^0-9#\s]/', '', $search ) ) {
                // Looks like an invoice number → match provenance meta: the whole number, or its digits.
                $asked = [ $digits, ZRCPT_Guards::doc_number( $search ) ];
                $args['meta_query'][] = [
                    'relation' => 'OR',
                    [ 'key' => '_fb_doc_numbers', 'value' => $asked, 'compare' => 'IN' ],
                    [ 'key' => '_fb_doc_number',  'value' => $asked, 'compare' => 'IN' ],
                ];
            } else {
                $args['s'] = $search; // title carries the address
            }
        }
        $status_meta = [
            'sent'     => [ [ 'key' => '_sent_at', 'compare' => 'EXISTS' ] ],
            'approved' => [ [ 'key' => '_approved_at', 'compare' => 'EXISTS' ], [ 'key' => '_sent_at', 'compare' => 'NOT EXISTS' ] ],
            'redone'   => [ [ 'key' => '_prev_sent_at', 'compare' => 'EXISTS' ], [ 'key' => '_sent_at', 'compare' => 'NOT EXISTS' ] ],
            'draft'    => [ [ 'key' => '_approved_at', 'compare' => 'NOT EXISTS' ], [ 'key' => '_sent_at', 'compare' => 'NOT EXISTS' ], [ 'key' => '_prev_sent_at', 'compare' => 'NOT EXISTS' ] ],
            'delreq'   => [ [ 'key' => '_delete_request', 'compare' => 'EXISTS' ] ],
        ];
        if ( isset( $status_meta[ $status ] ) ) {
            foreach ( $status_meta[ $status ] as $mq ) { $args['meta_query'][] = $mq; }
        }
        if ( ! empty( $args['meta_query'] ) && count( $args['meta_query'] ) > 1 ) {
            $args['meta_query']['relation'] = 'AND';
        }
        $q = new \WP_Query( $args );

        $count_for = function ( $key ) use ( $status_meta ) {
            $a = [
                'post_type' => self::POST_TYPE, 'posts_per_page' => 1, 'fields' => 'ids',
                'post_status' => ( $key === 'trash' ) ? 'trash' : 'publish',
            ];
            if ( isset( $status_meta[ $key ] ) ) { $a['meta_query'] = $status_meta[ $key ]; }
            $qq = new \WP_Query( $a );
            return (int) $qq->found_posts;
        };
        $tabs = [
            'all'      => 'All',
            'draft'    => 'Needs approval',
            'approved' => 'Approved',
            'sent'     => 'Sent',
            'redone'   => 'Redone',
            'delreq'   => 'Deletion requested',
            'trash'    => 'Trash',
        ];

        echo '<div class="wrap"><h1 class="wp-heading-inline">Manage Receipts</h1>';
        echo '<p>Every receipt, with the same state the app shows. '
           . '<strong>Delete moves a receipt to Trash</strong>: its customer link stops working immediately, and it can be restored (same link) or deleted forever from the Trash view.</p>';

        // ── The open deletion requests ──
        $pending_q = new \WP_Query( [
            'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 50,
            'meta_query' => [ [ 'key' => '_delete_request', 'compare' => 'EXISTS' ] ],
        ] );
        if ( $pending_q->have_posts() ) {
            echo '<div style="background:#FCF9E8;border:1px solid #D63638;border-left-width:4px;border-radius:4px;padding:12px 16px;margin:12px 0;">';
            echo '<h2 style="margin:0 0 8px;">🗑 Deletion requests (' . (int) $pending_q->found_posts . ')</h2>';
            foreach ( $pending_q->posts as $p ) {
                $req = $this->delete_request_of( (int) $p->ID );
                if ( ! $req ) { continue; }
                echo '<div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;padding:8px 0;border-top:1px solid #eee;">';
                echo '<div style="flex:1 1 320px;min-width:260px;">';
                echo '<strong>' . esc_html( get_post_meta( $p->ID, '_address_short', true ) ?: $p->post_title ) . '</strong>';
                $invs = (array) get_post_meta( $p->ID, '_fb_doc_numbers', false );
                if ( $invs ) { echo ' <span style="color:#666;">(Invoice ' . esc_html( '#' . implode( ', #', $invs ) ) . ')</span>'; }
                echo '<br /><span style="color:#8a1f1f;">“' . esc_html( (string) ( $req['reason'] ?? '' ) ) . '”</span>';
                echo '<br /><span style="color:#666;">Requested by ' . esc_html( (string) ( $req['name'] ?? '?' ) ) . ' on ' . esc_html( mysql2date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'M j, Y g:i a' ), (string) $req['at'] ) ) . '</span>';
                echo ' · <a href="' . esc_url( get_permalink( $p->ID ) ) . '" target="_blank" rel="noopener">view receipt ↗</a>';
                echo '</div><div style="display:flex;gap:6px;">';
                echo $this->admin_action_form( 'zrcpt_admin_trash_receipt', (int) $p->ID, 'Approve & delete', 'button button-primary', 'Delete this receipt? Its customer link stops working immediately. (It moves to Trash and can be restored.)' );
                echo $this->admin_action_form( 'zrcpt_admin_decline_delreq', (int) $p->ID, 'Decline', 'button' );
                echo '</div></div>';
            }
            echo '</div>';
            wp_reset_postdata();
        }

        // ── Filter tabs + search ──
        echo '<ul class="subsubsub" style="margin-top:4px;">';
        $t_i = 0;
        foreach ( $tabs as $key => $label ) {
            $url = esc_url( add_query_arg( [ 'status' => $key, 's' => $search ?: false ], $base_url ) );
            $cur = ( $status === $key ) ? ' class="current"' : '';
            $cnt = ( $key === 'all' ) ? $count_for( 'all' ) : $count_for( $key );
            echo '<li>' . ( $t_i++ ? ' | ' : '' ) . '<a href="' . $url . '"' . $cur . '>' . esc_html( $label ) . ' <span class="count">(' . $cnt . ')</span></a></li>';
        }
        echo '</ul>';
        echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" style="float:right;margin:0 0 8px;">';
        echo '<input type="hidden" name="post_type" value="' . esc_attr( self::POST_TYPE ) . '" />';
        echo '<input type="hidden" name="page" value="zorderz-manage" />';
        echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '" />';
        echo '<p class="search-box" style="margin:0;"><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="Address or invoice #" /> ';
        echo '<input type="submit" class="button" value="Search" /></p></form>';

        // ── The table ──
        echo '<table class="widefat striped" style="clear:both;"><thead><tr>';
        echo '<th style="width:26%;">Receipt</th><th>Invoices</th><th>Customer</th><th style="width:22%;">Status</th><th>Created</th><th style="width:200px;">Actions</th>';
        echo '</tr></thead><tbody>';

        if ( ! $q->have_posts() ) {
            echo '<tr><td colspan="6">No receipts match this view.</td></tr>';
        }
        foreach ( $q->posts as $p ) {
            $pid   = (int) $p->ID;
            $addr  = (string) get_post_meta( $pid, '_address_short', true );
            $idate = (string) get_post_meta( $pid, '_install_date', true );
            $invs  = (array) get_post_meta( $pid, '_fb_doc_numbers', false );
            $cust  = (string) get_post_meta( $pid, '_customer_name', true );
            $esrc  = [ 'freshbooks' => 'billing system', 'nutshell' => 'CRM' ][ (string) get_post_meta( $pid, '_customer_email_source', true ) ] ?? '';
            $creator = get_userdata( (int) get_post_meta( $pid, '_created_by', true ) );
            $req   = $this->delete_request_of( $pid );
            list( $skey, $slabel ) = $this->receipt_state_for_admin( $pid );
            $scolor = [ 'sent' => '#166534', 'approved' => $this->brand_hex( '600', '#433FBD' ), 'redone' => '#B45309', 'draft' => '#666' ][ $skey ] ?? '#666';

            echo '<tr' . ( $req ? ' style="background:#FCF0F0;"' : '' ) . '>';
            echo '<td><strong>' . esc_html( $addr ?: $p->post_title ) . '</strong>';
            if ( $idate ) { echo '<br /><span style="color:#666;">Work done ' . esc_html( $idate ) . '</span>'; }
            echo '</td>';
            echo '<td>' . ( $invs ? esc_html( '#' . implode( ', #', $invs ) ) : '–' ) . '</td>';
            echo '<td>' . esc_html( $cust ?: '–' ) . ( $esrc !== '' ? '<br /><span style="color:#666;">email from the ' . esc_html( $esrc ) . '</span>' : '' ) . '</td>';
            echo '<td><span style="color:' . esc_attr( $scolor ) . ';font-weight:600;">' . esc_html( $slabel ) . '</span>';
            if ( $req ) {
                echo '<br /><span style="color:#8a1f1f;">🗑 Deletion requested by ' . esc_html( (string) ( $req['name'] ?? '?' ) ) . ': “' . esc_html( (string) ( $req['reason'] ?? '' ) ) . '”</span>';
            }
            echo '</td>';
            echo '<td>' . esc_html( mysql2date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y' ), $p->post_date ) ) . ( $creator ? '<br /><span style="color:#666;">by ' . esc_html( $creator->display_name ) . '</span>' : '' ) . '</td>';
            echo '<td>';
            if ( $status === 'trash' ) {
                echo '<div style="display:flex;gap:6px;flex-wrap:wrap;">';
                echo $this->admin_action_form( 'zrcpt_admin_restore_receipt', $pid, 'Restore', 'button button-small' );
                echo $this->admin_action_form( 'zrcpt_admin_delete_forever', $pid, 'Delete forever', 'button button-small', 'Permanently delete this receipt? This CANNOT be undone.' );
                echo '</div>';
            } else {
                echo '<div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">';
                echo '<a class="button button-small" href="' . esc_url( get_permalink( $pid ) ) . '" target="_blank" rel="noopener">Open ↗</a>';
                $regen = wp_nonce_url(
                    admin_url( 'admin-post.php?action=zrcpt_regenerate_link&post=' . $pid ),
                    'zrcpt_regenerate_link_' . $pid
                );
                echo '<a class="button button-small" href="' . esc_url( $regen ) . '" onclick="return confirm(\'Regenerate this secret link? The current link stops working immediately (the invoice line is re-synced automatically).\');">New link</a>';
                echo $this->admin_action_form( 'zrcpt_admin_sync_fb_link', $pid, 'Fix invoice link', 'button button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- admin_action_form() escapes every value it prints; $pid is a whole number
                if ( $req ) {
                    echo $this->admin_action_form( 'zrcpt_admin_trash_receipt', $pid, 'Approve & delete', 'button button-small button-primary', 'Delete this receipt? Its customer link stops working immediately. (It moves to Trash and can be restored.)' );
                    echo $this->admin_action_form( 'zrcpt_admin_decline_delreq', $pid, 'Decline', 'button button-small' );
                } else {
                    echo $this->admin_action_form( 'zrcpt_admin_trash_receipt', $pid, 'Delete', 'button button-small zrcpt-danger', 'Delete this receipt? Its customer link stops working immediately. (It moves to Trash and can be restored.)' );
                }
                echo '</div>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        // ── Pagination ──
        $total_pages = (int) $q->max_num_pages;
        if ( $total_pages > 1 ) {
            // Not through esc_url_raw(): it would encode the %#% that paginate_links() fills in.
            $links = paginate_links( [
                'base'    => add_query_arg( [ 'paged' => '%#%', 'status' => $status, 's' => $search ?: false ], $base_url ),
                'format'  => '',
                'current' => $paged,
                'total'   => $total_pages,
                'type'    => 'plain',
            ] );
            if ( $links ) {
                echo '<div class="tablenav bottom"><div class="tablenav-pages" style="margin:12px 0;">' . $links . '</div></div>';
            }
        }

        echo '<style>.zrcpt-danger{color:#b32d2e !important;border-color:#b32d2e !important;}</style>';
        echo '</div>';
        wp_reset_postdata();
    }

    /** One button of the table: a small form with its own nonce, that may ask first. */
    private function admin_action_form( string $action, int $post_id, string $label, string $classes = 'button', string $confirm = '' ): string {
        $on = $confirm !== '' ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '';
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;margin:0;"' . $on . '>'
            . '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />'
            . '<input type="hidden" name="post_id" value="' . (int) $post_id . '" />'
            . wp_nonce_field( $action . '_' . $post_id, '_wpnonce', true, false )
            . '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button>'
            . '</form>';
    }

    /** Administrators only, with the action's nonce: the receipt's id, or the request ends here. */
    private function admin_action_guard( string $action ): int {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized.' ); }
        $post_id = (int) ( $_POST['post_id'] ?? 0 );
        if ( ! $post_id || ! check_admin_referer( $action . '_' . $post_id ) ) { wp_die( 'Invalid request.' ); }
        $post = get_post( $post_id );
        if ( ! $post || $post->post_type !== self::POST_TYPE ) { wp_die( 'Receipt not found.' ); }
        return $post_id;
    }

    /** Back to Manage Receipts, with one of its notices. */
    private function manage_redirect( string $notice, string $view = '' ): void {
        $url = admin_url( 'edit.php?post_type=' . self::POST_TYPE . '&page=zorderz-manage&zrcpt_notice=' . rawurlencode( $notice ) );
        if ( $view !== '' ) { $url .= '&status=' . rawurlencode( $view ); }
        wp_safe_redirect( $url );
        exit;
    }

    public function handle_admin_trash_receipt() {
        $post_id = $this->admin_action_guard( 'zrcpt_admin_trash_receipt' );
        $ok = $this->trash_receipt( $post_id, 'admin table' );
        $this->manage_redirect( $ok ? 'trashed' : 'error' );
    }

    public function handle_admin_restore_receipt() {
        $post_id = $this->admin_action_guard( 'zrcpt_admin_restore_receipt' );
        // WordPress restores a post as a draft, whose link would not open: a receipt comes back published.
        $to_publish = function () { return 'publish'; };
        add_filter( 'wp_untrash_post_status', $to_publish, 99 );
        $ok = (bool) wp_untrash_post( $post_id );
        remove_filter( 'wp_untrash_post_status', $to_publish, 99 );
        if ( $ok ) {
            $this->delreq_log( $post_id, 'restored' );
            error_log( 'ZRCPT DELETE: post_id=' . $post_id . ' restored to publish — share link live again.' );
            // The invoice gets this receipt's link again, unless a newer receipt has taken its place.
            try {
                $numbers = (array) get_post_meta( $post_id, '_fb_doc_numbers', false );
                $owner   = ! empty( $numbers ) ? $this->receipt_for_invoice( $numbers[0] ) : null;
                if ( $owner && (int) ( $owner['post_id'] ?? 0 ) === $post_id ) {
                    $this->fb_sync_receipt_link( $post_id );
                } elseif ( $owner ) {
                    error_log( 'ZRCPT FB SYNC: restore of post ' . $post_id . ' — invoice now owned by post ' . (int) $owner['post_id'] . '; leaving its link in place.' );
                }
            } catch ( \Throwable $e ) {
                error_log( 'ZRCPT FB SYNC: post-restore sync failed for post ' . $post_id . ': ' . $e->getMessage() );
            }
        }
        $this->manage_redirect( $ok ? 'restored' : 'error', 'trash' );
    }

    public function handle_admin_delete_forever() {
        $post_id = $this->admin_action_guard( 'zrcpt_admin_delete_forever' );
        $addr = (string) get_post_meta( $post_id, '_address_short', true );
        $ok = (bool) wp_delete_post( $post_id, true );
        if ( $ok ) {
            error_log( 'ZRCPT DELETE: post_id=' . $post_id . ' (' . $addr . ') PERMANENTLY deleted by uid=' . get_current_user_id() );
        }
        $this->manage_redirect( $ok ? 'deleted' : 'error', 'trash' );
    }

    public function handle_admin_decline_delreq() {
        $post_id = $this->admin_action_guard( 'zrcpt_admin_decline_delreq' );
        $req = $this->delete_request_of( $post_id );
        delete_post_meta( $post_id, '_delete_request' );
        $this->delreq_log( $post_id, 'declined', [ 'note' => $req ? ( 'request by ' . ( $req['name'] ?? '?' ) . ': ' . ( $req['reason'] ?? '' ) ) : '' ] );
        $this->manage_redirect( 'declined' );
    }

    /** "Fix invoice link": put this receipt's link on its invoice, whatever is there. */
    public function handle_admin_sync_fb_link() {
        $post_id = $this->admin_action_guard( 'zrcpt_admin_sync_fb_link' );
        $res = $this->fb_sync_receipt_link( $post_id );
        $this->manage_redirect( ! empty( $res['linked'] ) ? 'fbsynced' : 'fbsync_err' );
    }

    /* ------------------------------------------------------------------
     * Widget-side deletion endpoints.
     * ------------------------------------------------------------------ */

    /** Any receipt, whoever made it: asking for a deletion shows and changes nothing of it, and an administrator
     *  decides. approve_send_guard() has checked who asks. */
    private function require_receipt_post_any( $post_id ): \WP_Post {
        $post_id = (int) $post_id;
        $post = $post_id ? get_post( $post_id ) : null;
        if ( ! $post || $post->post_type !== self::POST_TYPE ) {
            wp_send_json_error( [ 'message' => 'Receipt not found.' ] );
        }
        return $post;
    }

    /**
     * zrcpt_request_deletion: ask the administrators to delete a receipt, with a reason. One open request per receipt.
     */
    public function ajax_request_deletion() {
        $uid  = $this->approve_send_guard();
        $post = $this->require_receipt_post_any( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;

        if ( $post->post_status === 'trash' ) {
            wp_send_json_error( [ 'message' => 'This receipt is already deleted.' ] );
        }

        $reason = isset( $_POST['reason'] ) ? trim( sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ) ) : '';
        if ( strlen( $reason ) < 5 ) {
            wp_send_json_error( [ 'message' => 'Please give a short reason for deleting this receipt (at least 5 characters).' ] );
        }
        $reason = substr( $reason, 0, 500 );

        if ( $this->delete_request_of( $post_id ) ) {
            wp_send_json_error( [ 'message' => 'A deletion request is already pending for this receipt.' ] );
        }

        $user = get_userdata( $uid );
        $name = $user ? ( $user->display_name ?: $user->user_login ) : ( 'User #' . $uid );
        $req  = [
            'user_id' => $uid,
            'name'    => $name,
            'reason'  => $reason,
            'at'      => current_time( 'mysql' ),
            'ip'      => $this->client_ip(),
        ];
        update_post_meta( $post_id, '_delete_request', $req );
        $this->delreq_log( $post_id, 'requested', [ 'reason' => $reason ] );

        // The request stands even when the email cannot be sent.
        $addr   = (string) get_post_meta( $post_id, '_address_short', true );
        $manage = admin_url( 'edit.php?post_type=' . self::POST_TYPE . '&page=zorderz-manage&status=delreq' );
        $body   = "Somebody asked for a receipt to be deleted.\n\n"
                . 'Receipt:  ' . ( $addr ?: get_the_title( $post_id ) ) . "\n"
                . 'Link:     ' . self::link_to_send( (int) $post_id ) . "\n"
                . 'By:       ' . $name . "\n"
                . 'Reason:   ' . $reason . "\n\n"
                . "Approve or decline it here:\n" . $manage . "\n";
        @wp_mail( get_option( 'admin_email' ), 'Receipt deletion requested: ' . ( $addr ?: '#' . $post_id ), $body );

        error_log( sprintf( 'ZRCPT DELREQ: post_id=%d requested by uid %d', $post_id, $uid ) );   // who and why stand on the receipt

        wp_send_json_success( [
            'message' => 'Request sent to the admin. The receipt stays up until they approve the deletion.',
            'del_req' => [
                'by_name' => $name,
                'at'      => mysql2date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'M j, Y g:i a' ), $req['at'] ),
                'reason'  => $reason,
                'mine'    => true,
            ],
        ] );
    }

    /** zrcpt_cancel_delete_request: who asked, or an administrator, takes the request back. */
    public function ajax_cancel_delete_request() {
        $uid  = $this->approve_send_guard();
        $post = $this->require_receipt_post_any( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;

        $req = $this->delete_request_of( $post_id );
        if ( ! $req ) {
            wp_send_json_error( [ 'message' => 'No deletion request is pending on this receipt.' ] );
        }
        if ( (int) ( $req['user_id'] ?? 0 ) !== $uid && ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Only the person who filed the request (or an admin) can cancel it.' ], 403 );
        }
        delete_post_meta( $post_id, '_delete_request' );
        $this->delreq_log( $post_id, 'cancelled' );
        wp_send_json_success( [ 'message' => 'Deletion request cancelled.' ] );
    }

    /** zrcpt_admin_delete_receipt: an administrator deletes a receipt from the widget (to the Trash, as in the table). */
    public function ajax_admin_delete_receipt() {
        $this->approve_send_guard();
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Only an admin can delete a receipt. Use “Request deletion” instead.' ], 403 );
        }
        $post = $this->require_receipt_post_any( $_POST['post_id'] ?? 0 );
        $post_id = (int) $post->ID;
        if ( $post->post_status === 'trash' ) {
            wp_send_json_error( [ 'message' => 'This receipt is already deleted.' ] );
        }
        if ( ! $this->trash_receipt( $post_id, 'widget (admin)' ) ) {
            wp_send_json_error( [ 'message' => 'Could not delete the receipt.' ] );
        }
        wp_send_json_success( [ 'message' => 'Receipt deleted (moved to Trash; restorable from Manage Receipts in wp-admin).' ] );
    }
}

