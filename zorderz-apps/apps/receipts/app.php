<?php
/**
 * Module: Zorderz - Receipts
 * Description: Receipts for completed work on the Zorderz dashboard, built from the invoice and the photos.
 *   Look up a job by customer name, document number, phone, or email in the billing system and
 *   the CRM, add the photos of the work, and publish a receipt page with a private link. A
 *   person reads and approves each receipt before it can be sent to the customer.
 * Version:     3.15.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin.
 * It registers with the theme through the `zdz_register_apps` filter on after_setup_theme
 * and declines cleanly when the theme is absent.
 *
 * WHERE THINGS COME FROM:
 *   - Item Engine        : the kind of work receipts are for (an item an administrator picks in the
 *                          settings; none = any completed job), what a line counts as, and the unit
 *                          words (zrcpt_count_classify(), zrcpt_count_phrase()). With an empty catalog
 *                          every priced line counts, as "items".
 *   - Paper rules         : the receipt's closing line (for example "Tax included.") and the name of
 *                          the receipt line on an invoice are words of the business (Receipts → Words); the
 *                          filter `zrcpt_document_convention` can change them.
 *   - Business Profile    : letterhead and email identity (name, colours, logo, address, sender), the
 *                          image CDN and the app's own domain (web.asset_cdn_host, web.app_domain).
 *   - Billing             : invoices and estimates through the FreshBooks connection. The access token
 *                          is refreshed by ZDZ_Core_FreshBooks / ZDZ_Token_Service only: two refreshers
 *                          would lock each other out.
 *   - Words               : a receipt is built on this site, with no Ai (ZRCPT_Receipt_Builder makes
 *                          the words from the invoice, ZRCPT_Writer the page). The business's own
 *                          sentences, material cards and words for where the work was are written on
 *                          Receipts → Words (ZRCPT_Words_Page) or come from an Identity Pack
 *                          (voice.yml, catalog.yml and rules.yml, `receipts`; ZRCPT_Pack).
 *   - Ai                  : only an invoice uploaded as a picture or a PDF is read by the Ai, when the
 *                          lookup gave no count (ZRCPT_Invoice_Reader: ZDZ_Core_LLM, caller
 *                          'receipts', role read_document). Every photo is checked against the job's
 *                          house before that (ZRCPT_Houses), and no photo is ever sent.
 *   - Media               : the photos of the work come from ZDZ_User_Media.
 *   - Privacy View        : an account in Privacy View has none of Receipts. An administrator can open one
 *                          thing to it, test receipts made from a test Project (ZRCPT_Privacy_View).
 *
 * A receipt is never emailed to a customer without a person's recorded approval: preview, approve,
 * confirm, and the server checks that the page is still the approved one before it sends.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZRCPT_VERSION', '3.15.0' );
define( 'ZRCPT_FILE', __FILE__ );
define( 'ZRCPT_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZRCPT_URL', plugin_dir_url( __FILE__ ) );
define( 'ZRCPT_APP_ID', 'receipts' );


/**
 * Content-keyed asset version: module version + file mtime, so a byte change to a CSS/JS
 * asset busts caches even within one version.
 */
function zrcpt_asset_ver( $rel ) {
    $abs   = ZRCPT_DIR . ltrim( (string) $rel, '/' );
    $mtime = @filemtime( $abs );
    return $mtime ? ZRCPT_VERSION . '.' . $mtime : ZRCPT_VERSION;
}

/**
 * Record one of this app's actions in the platform's usage records ($ref the receipt's or photo's number, never a name).
 * Called where the action succeeded, and never for a test receipt. Does nothing on a theme without the usage service.
 */
function zrcpt_usage( string $key, int $ref = 0, array $opts = array() ): void {
    if ( class_exists( 'ZDZ_Usage' ) && method_exists( 'ZDZ_Usage', 'record' ) ) {
        ZDZ_Usage::record( ZRCPT_APP_ID, $key, $ref, $opts );
    }
}

add_filter( 'zdz_register_usage_actions', function ( $a ) {
    $a                 = is_array( $a ) ? $a : array();
    $a[ ZRCPT_APP_ID ] = array(
        'receipt_generated' => __( 'Made a receipt', 'zorderz' ),
        'receipt_approved'  => __( 'Approved a receipt', 'zorderz' ),
        'receipt_sent'      => __( 'Sent a receipt to the customer', 'zorderz' ),
        'photos_filed'      => __( 'Filed photos to a house', 'zorderz' ),
    );
    return $a;
} );

/* ══════════════════════════════════════════════════════════════════════
   WHAT RECEIPTS ARE FOR, AND WHAT IS COUNTED
   The receipt's product and its unit count both come from the Item Engine. An
   empty catalog means no tag filter, and units are counted as "priced lines"
   with a generic unit noun.
   ══════════════════════════════════════════════════════════════════════ */

/**
 * The catalog item this business's receipts are about, as an administrator chose it. Empty (a new
 * install) means any completed job.
 */
function zrcpt_receipt_item_tag(): string {
    $opts = get_option( 'zrcpt_options', array() );
    $tag  = is_array( $opts ) ? (string) ( $opts['item_tag'] ?? '' ) : '';
    return (string) apply_filters( 'zrcpt_receipt_item_tag', $tag );
}

/**
 * The catalog item (a "kind") one line's text is about, or '' when none is recognised. The filter
 * `zdz_item_classify` answers first, then the Item Engine.
 */
function zrcpt_count_classify( string $text ): string {
    $pre = apply_filters( 'zdz_item_classify', null, $text );
    if ( is_string( $pre ) && $pre !== '' ) {
        return $pre;
    }
    if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'classify' ) ) {
        $id = ZDZ_Item_Engine::classify( $text );
        return is_string( $id ) ? $id : '';
    }
    return '';
}

/**
 * Has the catalog any item to count by? Without one, every priced line counts.
 */
function zrcpt_catalog_has_kinds(): bool {
    $pre = apply_filters( 'zdz_item_count_categories', null );
    if ( is_array( $pre ) ) {
        return ! empty( $pre );
    }
    if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'count_categories' ) ) {
        return ! empty( ZDZ_Item_Engine::count_categories() );
    }
    return false;
}

/**
 * "4 tables": a count with the item's own unit word, or with zrcpt_unit_noun() when the item has none.
 *
 * @param string $item_id item id (a "kind"); '' uses zrcpt_unit_noun().
 * @param int|float $n    count
 */
function zrcpt_count_phrase( string $item_id, $n ): string {
    if ( $item_id !== '' && class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'count_phrase' ) ) {
        $phrase = ZDZ_Item_Engine::count_phrase( $item_id, $n );
        if ( is_string( $phrase ) && $phrase !== '' ) {
            return $phrase;
        }
    }
    $noun = zrcpt_unit_noun( 1.0 !== (float) $n );
    return ( is_int( $n ) || ! method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? $n : ZDZ_Business_Profile::typed_number( (string) $n ) ) . ' ' . $noun;
}

/**
 * The word for a counted thing that has no unit word of its own: "item" or "items". A business sets
 * unit words on its catalog items; the filter `zrcpt_unit_noun` changes this one.
 */
function zrcpt_unit_noun( bool $plural = false ): string {
    $noun = (string) apply_filters( 'zrcpt_unit_noun', $plural ? 'items' : 'item', $plural );
    return $noun !== '' ? $noun : ( $plural ? 'items' : 'item' );
}

/* ══════════════════════════════════════════════════════════════════════
   PAPER RULES
   The closing line on a receipt and the name of the line on the invoice that
   links to it.
   ══════════════════════════════════════════════════════════════════════ */

/**
 * One of the business's paper rules: its own words (Receipts → Words, or an Identity Pack), then the filter
 * `zrcpt_document_convention`, which has the last word. Without either:
 *   - closing_line      : '' (none is printed)
 *   - receipt_link_label: 'Receipt - Link'
 *
 * @param string $key
 * @param mixed  $default
 * @return mixed
 */
function zrcpt_document_convention( string $key, $default = '' ) {
    $neutral = array(
        'closing_line'       => ZRCPT_Receipt_Builder::say( 'closing_line' ),
        'receipt_link_label' => ZRCPT_Receipt_Builder::say( 'link_label' ),
    );
    $val = array_key_exists( $key, $neutral ) ? $neutral[ $key ] : $default;
    return apply_filters( 'zrcpt_document_convention', $val, $key, $default );
}

/**
 * The words the dashboard widget's scripts show (widget.js: words; test-receipts.js: words.tests, only on the pages that
 * load it). {names} are filled in by the script.
 */
function zrcpt_widget_words( bool $tests = false ): array {
    $w = array(
        'steps'          => array(
            __( 'Gathering the invoice and the photos…', 'zorderz' ),
            __( 'Building the receipt…', 'zorderz' ),
            __( 'Still working: an uploaded invoice takes longer to read…', 'zorderz' ),
            __( 'Almost done, building the receipt page…', 'zorderz' ),
            __( 'Wrapping up…', 'zorderz' ),
        ),
        'upload_invoice' => __( 'Upload the invoice instead', 'zorderz' ),
        'date_needed'    => __( '(choose the day the work was done)', 'zorderz' ),
        // a photo of a set that cannot go on this receipt, and houses.js
        'photo_used'     => __( 'On another receipt', 'zorderz' ),
        'photo_house'    => __( 'Filed to another house', 'zorderz' ),
        'photos_none'    => __( 'None of these photos can go on this receipt.', 'zorderz' ),
        /* translators: {n}: how many photos */
        'filed_away'     => __( 'Photos left out of this receipt because they are filed to another house: {n}.', 'zorderz' ),
        /* translators: {n}: how many photos */
        'filed_here'     => __( 'Photos that somebody filed to this house: {n}.', 'zorderz' ),
        'file_again'     => __( 'Answer again', 'zorderz' ),
        'wh_ask_one'     => __( 'Which house? 1 photo could be of another house.', 'zorderz' ),
        /* translators: {n}: how many photos */
        'wh_ask'         => __( 'Which house? {n} photos could be of another house.', 'zorderz' ),
        'wh_pics'        => __( 'The photos that your answer is about', 'zorderz' ),
        /* translators: {n}: a photo's number */
        'wh_pic'         => __( 'Photo {n}', 'zorderz' ),
        /* translators: {n}: how many photos */
        'wh_all'         => __( 'Your answer is about all {n} photos. Tap a photo to leave it out of the answer.', 'zorderz' ),
        /* translators: {n}, {all}: how many photos */
        'wh_some'        => __( 'Your answer is about {n} of {all} photos. The others can be answered next.', 'zorderz' ),
        'wh_this'        => __( 'This house', 'zorderz' ),
        /* translators: {x}: the letter of a house, for example "B" */
        'wh_house'       => __( 'House {x}', 'zorderz' ),
        'wh_neither'     => __( 'Neither', 'zorderz' ),
        'wh_kept'        => __( 'Your answer is kept with your name and the time.', 'zorderz' ),
        'wh_failed'      => __( 'That choice could not be saved. Try again.', 'zorderz' ),
        'wh_anyway'      => __( 'Include anyway: these were taken away from the address, and no other house with work that day is near.', 'zorderz' ),
        /* translators: {d}: a distance, for example "2.4 mi" */
        'wh_away'        => __( 'They are about {d} from it.', 'zorderz' ),
        /* translators: {n}: how many sets of photos */
        'sort_title'     => __( 'Photos to sort ({n})', 'zorderz' ),
        'sort_sub'       => __( 'More than one house nearby had work that day. Say which house each photo is of.', 'zorderz' ),
        // the sets of photos
        /* translators: {n}: how many sets */
        'sets_own'       => __( 'You have {n} photo sets from the app. Tap one to review its photos: everything starts included. Leave out or reorder any before generating.', 'zorderz' ),
        'sets_own_one'   => __( 'You have one photo set from the app. Tap it to review the photos: everything starts included. Leave out or reorder any before generating.', 'zorderz' ),
        /* translators: {n}: how many sets */
        'sets_team'      => __( 'Your team has {n} photo sets in the app, the newest first. Tap one of this job to review its photos: everything starts included. Leave out or reorder any before generating.', 'zorderz' ),
        'sets_team_one'  => __( 'Your team has one photo set in the app. If it is of this job, tap it to review the photos: everything starts included. Leave out or reorder any before generating.', 'zorderz' ),
        /* translators: {name}: who took the photos */
        'taken_by'       => __( 'Taken by {name}', 'zorderz' ),
        /* translators: {i}: this set's place, {n}: how many sets are on the receipt */
        'set_place'      => __( 'Set {i} of {n} on the receipt', 'zorderz' ),
        'set_earlier'    => __( 'Move this set earlier', 'zorderz' ),
        'set_later'      => __( 'Move this set later', 'zorderz' ),
        // what the lookup found
        /* translators: {n}: how many invoices, {c}: how many customers */
        'many_customers' => __( '{n} invoices of {c} different customers. Pick one customer: a receipt is for one.', 'zorderz' ),
        /* translators: {n}: how many receipts */
        'on_file'        => __( 'Receipts on file for this customer ({n})', 'zorderz' ),
        'on_file_many'   => __( 'This customer has more than one job. Each invoice gets a receipt of its own: make sure that you are making the right one.', 'zorderz' ),
        /* translators: {n}: one invoice number or several, for example "#1001, #1002" */
        'on_file_invoice'    => __( 'Invoice {n}', 'zorderz' ),
        'on_file_no_invoice' => __( 'No invoice number', 'zorderz' ),
        'on_file_view'   => __( 'view', 'zorderz' ),
        // photos of how it looked before the work (before.js)
        'before_title'   => __( 'Before photos (optional)', 'zorderz' ),
        'before_sub'     => __( 'Show how it looked before the work. The receipt shows these photos first, and then those of the finished work.', 'zorderz' ),
        'before_add'     => __( 'Add before photos', 'zorderz' ),
        'before_shut'    => __( 'No before photos', 'zorderz' ),
        /* translators: {n}: how many photos */
        'before_kept'    => __( 'Before photos on this receipt now: {n}. They stay on it unless you change them.', 'zorderz' ),
        /* translators: {n}: how many photos */
        'before_replace' => __( 'What you choose here replaces the before photos on the receipt now ({n}). Choose none, and those stay.', 'zorderz' ),
        'before_change'  => __( 'Change them', 'zorderz' ),
        'before_off'     => __( 'Take them off', 'zorderz' ),
        'before_gone'    => __( 'The new receipt will have no before photos.', 'zorderz' ),
        'before_keep'    => __( 'Keep those it has', 'zorderz' ),
        /* translators: {n}: how many photos */
        'before_split'   => __( 'The earlier photos of this visit ({n})', 'zorderz' ),
        /* translators: {n}: how many photos */
        'before_split_sub' => __( 'The photos taken later ({n}) stay with the finished work.', 'zorderz' ),
        'before_sets'    => __( 'Sets that may show it before the work. Tap each that does.', 'zorderz' ),
        /* translators: {d}: a date, {n}: how many photos */
        'before_set'     => __( '{d} · photos: {n}', 'zorderz' ),
        /* translators: {n}: how many sets */
        'before_more'    => __( 'Show more sets ({n})', 'zorderz' ),
        'before_upload'  => __( 'Add before photos from this device', 'zorderz' ),
        'before_failed'  => __( 'A photo could not be added. Take it off here, and try again.', 'zorderz' ),
        'before_remove'  => __( 'Take this photo off', 'zorderz' ),
        /* translators: {n}: how many photos */
        'before_count'   => __( 'Before photos for this receipt: {n}', 'zorderz' ),
        'before_none'    => __( 'No before photos chosen yet.', 'zorderz' ),
        'to_label'       => __( 'Where this photo goes', 'zorderz' ),
        'to_after'       => __( 'After', 'zorderz' ),
        'to_before'      => __( 'Before', 'zorderz' ),
        'to_out'         => __( 'Out', 'zorderz' ),
        /* translators: {a}, {b}, {o}: how many photos */
        'count_both'     => __( 'After: {a} · Before: {b} · Out: {o}', 'zorderz' ),
        'help_both'      => __( 'Tap a photo to see it big. Its buttons say where it goes: with the finished work (After), Before, or Out. Press and drag to reorder.', 'zorderz' ),
    );
    if ( ! $tests ) {
        return $w;
    }
    return $w + array(
        'send'       => __( 'Send to your administrator', 'zorderz' ),
        'send_again' => __( 'Send to your administrator again', 'zorderz' ),
        'tests'      => ZRCPT_Privacy_View::words(),
    );
}

// ── Load the classes and the letterhead ─────────────────────────────
require_once ZRCPT_DIR . 'templates/receipt-letterhead.php';
require_once dirname( ZRCPT_DIR, 2 ) . '/invoice-lines.php';
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-heic.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-media.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-nutshell.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-freshbooks.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-sanitize.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-guards.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-qr.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-pdf.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-receipt-file.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-finalize.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-writer.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-grades.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-receipt-builder.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-invoice-reader.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-own-files.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-photo-route.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-receipt.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-houses.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-photo-check.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-receipt-for.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-privacy-view.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-pack.php' );
zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-words-page.php' );

// Boot the engine (registers post type, admin, AJAX, routes, template hooks).
ZRCPT_Privacy_View::boot(); // first: its lock is asked before any other handler of this app
ZRCPT_Receipt::get_instance();
ZRCPT_Houses::init();
ZRCPT_Photo_Check::init();
ZRCPT_Own_Files::init();
ZRCPT_Words_Page::init();
ZRCPT_Receipt_For::init();
add_filter( 'zrcpt_receipt_section_text', array( 'ZRCPT_Receipt_Builder', 'section_text' ), 10, 2 );
add_filter( 'zdz_identity_pack_consumers', array( 'ZRCPT_Pack', 'register' ) );

/**
 * Activation (called by the zorderz-apps bundle activator through the manifest entry: a bundled
 * module's own register_activation_hook never fires). Registers the post type so its links work,
 * and makes the table of "Which house?" answers.
 */
function zrcpt_activate() {
    $inst = ZRCPT_Receipt::get_instance();
    if ( method_exists( $inst, 'register_post_type' ) ) {
        $inst->register_post_type();
    }
    ZRCPT_Houses::ensure_table(); // the "Which house?" filings
    flush_rewrite_rules();
}

/** Deactivation: the links' rewrite rules go; the receipts stay. */
function zrcpt_deactivate() {
    flush_rewrite_rules();
}


/**
 * The app on the dashboard: a widget of its own (Widget_App_Interface, inline_widget). Registered on
 * after_setup_theme because WordPress loads plugins before the theme that has the interface.
 */
add_action( 'after_setup_theme', function() {

    if ( interface_exists( '\Zorderz\Widget_App_Interface' ) ) {

        class ZRCPT_App implements \Zorderz\Widget_App_Interface {

            public function get_config(): array {
                return [
                    'id'          => 'receipts',
                    'nm'          => 'Receipts',
                    'icon'        => 'receipt',
                    'cat'         => 'Admin',
                    'cc'          => '#009E73',
                    'desc'        => __( 'Receipts for completed work, built from the invoice and your photos.', 'zorderz' ),
                    'roles'       => (array) apply_filters( 'zrcpt_app_roles', [ 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales' ] ),
                    'bridge_type' => 'inline_widget',
                    'admin_url'   => admin_url( 'admin.php?page=zrcpt-dashboard' ),
                ];
            }

            public function render_mobile_view( int $user_id ): void {
                echo '<p>Please use the main dashboard to open the Receipts app.</p>';
            }

            public function render_dashboard_widget( int $user_id ): ?string {
                // An account in Privacy View makes test receipts only; its administrator sees them in History too.
                $pv       = ZRCPT_Privacy_View::on( $user_id );
                $pv_admin = ! $pv && ZRCPT_Privacy_View::is_account_admin( $user_id );
                // Enqueue widget assets
                wp_enqueue_style(
                    'zrcpt-widget-css',
                    plugin_dir_url( __FILE__ ) . 'assets/css/widget.css',
                    [],
                    zrcpt_asset_ver( 'assets/css/widget.css' )
                );
                $needs = [];
                if ( ! $pv ) {
                    foreach ( [ 'houses', 'before' ] as $part ) {
                        $needs[] = "zrcpt-$part-js";
                        wp_enqueue_script( "zrcpt-$part-js", plugin_dir_url( __FILE__ ) . "assets/js/$part.js", [], zrcpt_asset_ver( "assets/js/$part.js" ), true );
                    }
                }
                if ( $pv || $pv_admin ) {
                    $needs[] = 'zrcpt-tests-js';
                    wp_enqueue_script(
                        'zrcpt-tests-js',
                        plugin_dir_url( __FILE__ ) . 'assets/js/test-receipts.js',
                        [],
                        zrcpt_asset_ver( 'assets/js/test-receipts.js' ),
                        true
                    );
                }
                wp_enqueue_script(
                    'zrcpt-widget-js',
                    plugin_dir_url( __FILE__ ) . 'assets/js/widget.js',
                    $needs,
                    zrcpt_asset_ver( 'assets/js/widget.js' ),
                    true
                );
                wp_localize_script( 'zrcpt-widget-js', 'zrcptWidgetData', [
                    'ajaxurl'      => admin_url( 'admin-ajax.php' ),
                    'nonce'        => wp_create_nonce( ZRCPT_Receipt::NONCE_ACTION ),
                    'dashboardUrl' => $pv ? '' : admin_url( 'admin.php?page=zrcpt-dashboard' ),
                    'version'      => ZRCPT_VERSION,
                    'hasLookup'    => ! $pv,
                    // Administrators delete from History; everyone else asks for a deletion, with a reason.
                    'isAdmin'      => ! $pv && current_user_can( 'manage_options' ),
                    // Is the shared photo library here to choose photos from?
                    'hasMedia'     => ! $pv && class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'get_user_media' ),
                    // May a receipt be made without a photo?
                    'noPhotos'     => ! $pv && ! empty( ZRCPT_Receipt::get_options()['without_photos'] ),
                    // Can an uploaded invoice be read? Without the Ai, the widget offers no upload of one.
                    'canRead'      => ! $pv && ZRCPT_Invoice_Reader::ready(),
                    'pv'           => $pv,
                    'pvAdmin'      => $pv_admin,
                    'words'        => zrcpt_widget_words( $pv || $pv_admin ),
                ] + ( $pv ? [
                    'pvMaxPhotos'  => ZRCPT_Privacy_View::MAX_PHOTOS,
                    'pvMaxUnits'   => ZRCPT_Privacy_View::MAX_UNITS,
                    'pvPerDay'     => ZRCPT_Privacy_View::MAX_PER_DAY,
                ] : [] ) );

                ob_start();
                ?>
                <div class="zrcpt-w" id="zrcpt-widget">

                    <!-- ── TAB BAR ── -->
                    <div class="zrcpt-w-tabs">
                        <button class="zrcpt-w-tab zrcpt-w-tab-active" data-tab="input"><?php echo $pv ? esc_html__( 'New test receipt', 'zorderz' ) : 'New Receipt'; ?></button>
                        <button class="zrcpt-w-tab" data-tab="history">History</button>
                    </div>

                    <!-- ═══════════════════════════════════════════
                         TAB: NEW RECEIPT (input → status → success / error)
                         ═══════════════════════════════════════════ -->
                    <div class="zrcpt-w-panel" id="zrcpt-w-tab-input">

                        <!-- INPUT VIEW -->
                        <div id="zrcpt-w-input">
                        <?php if ( $pv ) : // an account in Privacy View: test-receipts.js draws its form here, and nothing of the generator is on its page ?>
                            <div class="zrcpt-w-section zrcpt-w-pv" id="zrcpt-w-pv"></div>
                        <?php else : ?>

                            <!-- This person's own photos that could be of more than one house (houses.js). -->
                            <div id="zrcpt-w-sort" class="zrcpt-w-section zrcpt-w-sort" style="display:none;"></div>

                            <!-- STEP 1: FIND THE JOB -->
                            <div class="zrcpt-w-section zrcpt-w-lookup" id="zrcpt-w-lookup">
                                <label class="zrcpt-w-label">Find the job</label>
                                <p class="zrcpt-w-hint">Customer name, invoice/estimate #, phone, or email.</p>
                                <div class="zrcpt-w-lookup-row">
                                    <input type="text" id="zrcpt-w-lookup-input" class="zrcpt-w-input" placeholder="e.g. Jordan Blake, 1001, or 555-555-0123" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" />
                                    <button type="button" id="zrcpt-w-lookup-btn" class="zrcpt-w-btn zrcpt-w-btn-sm">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                                        Find
                                    </button>
                                </div>
                                <div id="zrcpt-w-lookup-status" class="zrcpt-w-lookup-status" style="display:none;"></div>
                                <div id="zrcpt-w-lookup-error" class="zrcpt-w-lookup-error" style="display:none;"></div>
                                <div id="zrcpt-w-lookup-cards" class="zrcpt-w-lookup-cards"></div>
                                <div id="zrcpt-w-lookup-confirmed" class="zrcpt-w-lookup-confirmed" style="display:none;"></div>
                                <div id="zrcpt-w-lookup-nutshell" class="zrcpt-w-lookup-nutshell" style="display:none;"></div>
                            </div>

                            <!-- STEP 2: THE PHOTOS OF THE WORK (shown once a job is chosen) -->
                            <div class="zrcpt-w-section zrcpt-w-photoset" id="zrcpt-w-photoset" style="display:none;">
                                <label class="zrcpt-w-label">Photos of the work</label>

                                <!-- Upload the photos for this receipt -->
                                <div id="zrcpt-w-upload-primary" class="zrcpt-w-upload-primary">
                                    <p class="zrcpt-w-hint" id="zrcpt-w-upload-hint">Upload the photos of the work for this receipt, then generate. They're saved to the shared library for everyone and tagged with the customer.</p>
                                    <div class="zrcpt-w-dropzone zrcpt-w-dropzone-primary" id="zrcpt-w-photos-drop">
                                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>
                                        <span class="zrcpt-w-dropzone-text">Drag &amp; drop or tap to add the photos</span>
                                        <span class="zrcpt-w-dropzone-types">JPG, PNG, WEBP, HEIC, add as many as you need</span>
                                        <input type="file" id="zrcpt-w-photos-file" accept="image/*,.heic,.heif" multiple style="display:none;" />
                                    </div>
                                    <div id="zrcpt-w-thumbs" class="zrcpt-w-thumbs"></div>
                                    <span id="zrcpt-w-photo-count" class="zrcpt-w-muted"></span>

                                    <!-- Shown once an upload is ready: Generate waits until it is ticked. -->
                                    <label id="zrcpt-w-upload-confirm-wrap" class="zrcpt-w-upload-confirm" style="display:none;">
                                        <input type="checkbox" id="zrcpt-w-upload-confirm" />
                                        <span id="zrcpt-w-upload-confirm-text">These are the photos I want to use for this receipt.</span>
                                    </label>
                                </div>

                                <!-- Or photos taken in the app: the person's own; for administrators, the team's. -->
                                <div id="zrcpt-w-library" class="zrcpt-w-library" style="display:none;">
                                    <div class="zrcpt-w-library-divider"><span>or use photos taken in the app</span></div>
                                    <p class="zrcpt-w-hint" id="zrcpt-w-photoset-hint"></p>
                                    <div id="zrcpt-w-photoset-status" class="zrcpt-w-lookup-status" style="display:none;"></div>
                                    <div id="zrcpt-w-sessions" class="zrcpt-w-sessions"></div>
                                </div>

                                <!-- Photos of how it looked before the work, for a receipt that wants them (before.js). -->
                                <div id="zrcpt-w-before" class="zrcpt-w-before" style="display:none;"></div>

                                <div id="zrcpt-w-photoset-empty" class="zrcpt-w-photoset-empty" style="display:none;"></div>
                            </div>

                            <?php if ( ! empty( ZRCPT_Receipt::get_options()['without_photos'] ) ) : // shown while no photo is chosen ?>
                            <label id="zrcpt-w-no-photos-wrap" class="zrcpt-w-upload-confirm" style="display:none;">
                                <input type="checkbox" id="zrcpt-w-no-photos" />
                                <span><?php esc_html_e( 'Make this receipt without photos. It will say so.', 'zorderz' ); ?></span>
                            </label>
                            <?php endif; ?>

                            <!-- AN INVOICE FILE, when no job was found by lookup -->
                            <div id="zrcpt-w-manual" class="zrcpt-w-manual" style="display:none;">
                                <div class="zrcpt-w-section" id="zrcpt-w-invoice-section">
                                    <label class="zrcpt-w-label">Invoice file <span class="zrcpt-w-optional">(only if you didn't use Find)</span></label>
                                    <div class="zrcpt-w-dropzone" id="zrcpt-w-invoice-drop">
                                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                        <span class="zrcpt-w-dropzone-text">Drag &amp; drop or click to upload</span>
                                        <span class="zrcpt-w-dropzone-types">PDF, JPG, PNG, WEBP, HEIC</span>
                                        <input type="file" id="zrcpt-w-invoice-file" accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.heif" style="display:none;" />
                                    </div>
                                    <span id="zrcpt-w-invoice-name" class="zrcpt-w-file-name"></span>
                                </div>
                            </div>

                            <!-- DETAILS (the date is filled in from the photos) -->
                            <div class="zrcpt-w-section" id="zrcpt-w-details" style="display:none;">
                                <label class="zrcpt-w-label" for="zrcpt-w-date">
                                    Date of the work
                                    <span class="zrcpt-w-optional" id="zrcpt-w-date-source"></span>
                                </label>
                                <input type="date" id="zrcpt-w-date" class="zrcpt-w-input" />

                                <!-- The grade and colour of a material that comes in more than one. -->
                                <?php echo ZRCPT_Grades::picker( ZRCPT_Receipt_Builder::configured_cards(), [ 'group' => 'zrcpt-w-material', 'label' => 'zrcpt-w-label', 'select' => 'zrcpt-w-input' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in picker() ?>

                                <label class="zrcpt-w-label" for="zrcpt-w-link" style="margin-top:12px;">Invoice link <span class="zrcpt-w-optional">(optional)</span></label>
                                <input type="url" id="zrcpt-w-link" class="zrcpt-w-input" placeholder="https://..." />
                            </div>

                            <!-- Generate Button -->
                            <button id="zrcpt-w-generate" class="zrcpt-w-btn zrcpt-w-btn-primary zrcpt-w-btn-full" style="display:none;">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a10 10 0 1 0 10 10"/><path d="M12 12l5-3"/></svg>
                                Generate Receipt
                            </button>
                        <?php endif; ?>
                        </div>

                        <!-- STATUS VIEW (shown during AJAX) -->
                        <div id="zrcpt-w-status" class="zrcpt-w-status" style="display:none;">
                            <div class="zrcpt-w-spinner"></div>
                            <span id="zrcpt-w-status-text">Working&hellip;</span>
                        </div>

                        <!-- SUCCESS VIEW (shown after generation) -->
                        <div id="zrcpt-w-success" style="display:none;">
                            <div class="zrcpt-w-success-panel">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                                <h3 class="zrcpt-w-success-title">Receipt Generated</h3>
                                <div class="zrcpt-w-success-details">
                                    <div class="zrcpt-w-detail"><strong>Address:</strong> <span id="zrcpt-w-res-address">--</span></div>
                                    <div class="zrcpt-w-detail"><strong>Date:</strong> <span id="zrcpt-w-res-date">--</span></div>
                                    <div class="zrcpt-w-detail"><strong>Units:</strong> <span id="zrcpt-w-res-units">--</span></div>
                                    <div class="zrcpt-w-detail"><strong>Photos:</strong> <span id="zrcpt-w-res-photos">--</span></div>
                                    <div class="zrcpt-w-detail" id="zrcpt-w-res-material" style="display:none;"><strong><?php echo esc_html__( 'Material:', 'zorderz' ); ?></strong> <span></span></div>
                                    <div class="zrcpt-w-detail" id="zrcpt-w-res-fb" style="display:none;"><strong><?php echo esc_html__( 'Billing:', 'zorderz' ); ?></strong> <span id="zrcpt-w-res-fb-text">--</span></div>
                                </div>
                                <a id="zrcpt-w-view-link" href="#" class="zrcpt-w-btn zrcpt-w-btn-primary zrcpt-w-btn-full" target="_blank" rel="noopener">
                                    View Receipt &rarr;
                                </a>
                                <button id="zrcpt-w-new-after" class="zrcpt-w-btn zrcpt-w-btn-secondary zrcpt-w-btn-full" style="margin-top:8px;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
                                    <?php echo $pv ? esc_html__( 'New test receipt', 'zorderz' ) : 'New Receipt'; ?>
                                </button>
                            </div>
                        </div>

                        <!-- ERROR VIEW -->
                        <div id="zrcpt-w-error" style="display:none;">
                            <div class="zrcpt-w-error-panel">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                                <p id="zrcpt-w-error-msg" class="zrcpt-w-error-text">Something went wrong.</p>
                                <button id="zrcpt-w-retry" class="zrcpt-w-btn zrcpt-w-btn-primary zrcpt-w-btn-full">
                                    Try Again
                                </button>
                            </div>
                        </div>

                    </div><!-- /tab-input -->

                    <!-- ═══════════════════════════════════════════
                         TAB: HISTORY
                         ═══════════════════════════════════════════ -->
                    <div class="zrcpt-w-panel" id="zrcpt-w-tab-history" style="display:none;">
                        <?php if ( ! $pv ) : // test receipts are never counted ?>
                        <!-- Stats Row -->
                        <div class="zrcpt-w-stats">
                            <div class="zrcpt-w-stat">
                                <span class="zrcpt-w-stat-val" id="zrcpt-w-total">--</span>
                                <span class="zrcpt-w-stat-label">Total Receipts</span>
                            </div>
                            <div class="zrcpt-w-stat">
                                <span class="zrcpt-w-stat-val" id="zrcpt-w-month">--</span>
                                <span class="zrcpt-w-stat-label">This Month</span>
                            </div>
                            <div class="zrcpt-w-stat">
                                <span class="zrcpt-w-stat-val" id="zrcpt-w-latest">--</span>
                                <span class="zrcpt-w-stat-label">Last Created</span>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div id="zrcpt-w-recent" class="zrcpt-w-recent">
                            <div class="zrcpt-w-loading">Loading recent receipts&hellip;</div>
                        </div>
                        <?php if ( ! $pv ) : ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=zrcpt-dashboard' ) ); ?>"
                           class="zrcpt-w-btn zrcpt-w-btn-secondary zrcpt-w-btn-full" style="margin-top:12px;">
                            Open in WP Admin &rarr;
                        </a>
                        <?php endif; ?>
                    </div><!-- /tab-history -->


                <!-- ═══════════════════════════════════════════
                     APPROVE & SEND
                     The person scrolls through the whole receipt and ticks "I have
                     read this receipt and approve it" before Approve works. Sending
                     is a click of its own, after the approval.
                     ═══════════════════════════════════════════ -->
                <div class="zrcpt-w-modal" id="zrcpt-w-approve-modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="zrcpt-w-modal-title">
                    <div class="zrcpt-w-modal-backdrop" id="zrcpt-w-modal-backdrop"></div>
                    <div class="zrcpt-w-modal-card" role="document">
                        <div class="zrcpt-w-modal-head">
                            <div>
                                <h3 class="zrcpt-w-modal-title" id="zrcpt-w-modal-title"><?php echo $pv ? esc_html__( 'Review & approve test receipt', 'zorderz' ) : 'Review &amp; approve receipt'; ?></h3>
                                <div class="zrcpt-w-modal-sub" id="zrcpt-w-modal-sub">--</div>
                            </div>
                            <button type="button" class="zrcpt-w-modal-x" id="zrcpt-w-modal-close" aria-label="Close">&times;</button>
                        </div>

                        <!-- Approval banner: only shown when already approved -->
                        <div class="zrcpt-w-approved-banner" id="zrcpt-w-approved-banner" style="display:none;"></div>

                        <p class="zrcpt-w-modal-instruct" id="zrcpt-w-modal-instruct">
                            Please read the full receipt below. You must scroll to the end before you can approve it.
                        </p>

                        <!-- The exact receipt the customer will get. Each photo in it has an × that
                             opens the "Delete this photo?" dialog below. -->
                        <div class="zrcpt-w-preview" id="zrcpt-w-preview" tabindex="0">
                            <!-- What to look at before approving, as far as this account may know it. It scrolls with the page, so that Approve stays on a small screen -->
                            <div class="zrcpt-w-modal-check" id="zrcpt-w-modal-check" style="display:none;"></div>
                            <div class="zrcpt-w-preview-loading" id="zrcpt-w-preview-loading">Loading receipt&hellip;</div>
                            <iframe id="zrcpt-w-preview-frame" class="zrcpt-w-preview-frame" title="Receipt preview" style="display:none;"></iframe>
                            <div class="zrcpt-w-preview-end" id="zrcpt-w-preview-end">End of receipt</div>
                        </div>
                        <div class="zrcpt-w-scroll-hint" id="zrcpt-w-scroll-hint">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14"/><path d="m19 12-7 7-7-7"/></svg>
                            Scroll to the bottom to continue
                        </div>

                        <!-- Affirmative consent: the "signature" -->
                        <label class="zrcpt-w-approve-check" id="zrcpt-w-approve-check-wrap">
                            <input type="checkbox" id="zrcpt-w-approve-check" disabled />
                            <span><?php echo $pv ? esc_html__( 'I have read this test receipt and approve it. This records me as the one who approved it.', 'zorderz' ) : 'I have read this receipt and approve it. I understand this records me as the person who approved it for sending to the customer.'; ?></span>
                        </label>

                        <div class="zrcpt-w-modal-actions">
                            <button type="button" class="zrcpt-w-btn zrcpt-w-btn-secondary" id="zrcpt-w-modal-cancel">Cancel</button>
                            <div class="zrcpt-w-modal-actions-right">
                                <button type="button" class="zrcpt-w-btn zrcpt-w-btn-primary" id="zrcpt-w-approve-btn" disabled>
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                                    Approve
                                </button>
                                <!-- Send appears only once approved -->
                                <button type="button" class="zrcpt-w-btn zrcpt-w-btn-send" id="zrcpt-w-send-btn" style="display:none;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>
                                    Send via email
                                </button>
                            </div>
                        </div>
                        <div class="zrcpt-w-modal-msg" id="zrcpt-w-modal-msg" style="display:none;"></div>

                        <!-- "Send via email" asks once more here, over the middle of the modal.
                             The customer's email address is never shown. -->
                        <div class="zrcpt-w-sendconfirm" id="zrcpt-w-sendconfirm" style="display:none;" role="alertdialog" aria-modal="true" aria-labelledby="zrcpt-w-sendconfirm-title">
                            <div class="zrcpt-w-sendconfirm-backdrop" id="zrcpt-w-sendconfirm-backdrop"></div>
                            <div class="zrcpt-w-sendconfirm-card" role="document">
                                <div class="zrcpt-w-sendconfirm-inner">
                                    <div class="zrcpt-w-sendconfirm-icon">
                                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>
                                    </div>
                                    <div class="zrcpt-w-sendconfirm-body">
                                        <h4 class="zrcpt-w-sendconfirm-title" id="zrcpt-w-sendconfirm-title"><?php echo $pv ? esc_html__( 'Send this test receipt to your administrator?', 'zorderz' ) : 'Send this receipt to the customer?'; ?></h4>
                                        <p class="zrcpt-w-sendconfirm-text"><?php echo $pv ? esc_html__( 'This emails the test receipt to your administrator only. No customer gets anything.', 'zorderz' ) : 'This emails the finished receipt to the customer on file right now. This action can&rsquo;t be undone.'; ?></p>
                                    </div>
                                </div>
                                <div class="zrcpt-w-sendconfirm-actions">
                                    <button type="button" class="zrcpt-w-btn zrcpt-w-btn-secondary" id="zrcpt-w-sendconfirm-cancel">Cancel</button>
                                    <button type="button" class="zrcpt-w-btn zrcpt-w-btn-send" id="zrcpt-w-sendconfirm-yes">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>
                                        Yes, send via email
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- "Delete this photo?", over the middle of the modal -->
                        <div class="zrcpt-w-delconfirm" id="zrcpt-w-delconfirm" style="display:none;" role="alertdialog" aria-modal="true" aria-labelledby="zrcpt-w-delconfirm-title">
                            <div class="zrcpt-w-delconfirm-backdrop" id="zrcpt-w-delconfirm-backdrop"></div>
                            <div class="zrcpt-w-delconfirm-card" role="document">
                                <div class="zrcpt-w-delconfirm-thumb" id="zrcpt-w-delconfirm-thumb"></div>
                                <h4 class="zrcpt-w-delconfirm-title" id="zrcpt-w-delconfirm-title">Delete this photo?</h4>
                                <p class="zrcpt-w-delconfirm-text">It will be removed from this receipt. The photo stays in your media library.</p>
                                <div class="zrcpt-w-delconfirm-actions">
                                    <button type="button" class="zrcpt-w-btn zrcpt-w-btn-secondary" id="zrcpt-w-delconfirm-cancel">Cancel</button>
                                    <button type="button" class="zrcpt-w-btn zrcpt-w-btn-danger" id="zrcpt-w-delconfirm-yes">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                        Delete photo
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                </div><!-- /zrcpt-widget -->
                <?php
                return ob_get_clean();
            }
        }

        add_filter( 'zdz_register_apps', function( $apps ) {
            $apps['receipts'] = new ZRCPT_App();
            return $apps;
        } );
    }

} );

/** The History tab: how many receipts there are, and the newest ones. */
add_action( 'wp_ajax_zrcpt_widget_stats', function() {
    check_ajax_referer( ZRCPT_Receipt::NONCE_ACTION, 'nonce' );

    if ( ! ZRCPT_Receipt::user_can_access() ) { // who may open the Receipts app
        wp_send_json_error( 'Unauthorized' );
    }

    global $wpdb;
    $post_type = ZRCPT_Receipt::POST_TYPE;

    // Total receipts
    $total = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
        $post_type
    ) );

    // This month
    $month_start = current_time( 'Y-m-01 00:00:00' ); // post_date is on the site's clock, and so is the month
    $this_month = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_date >= %s",
        $post_type,
        $month_start
    ) );

    // The newest receipts
    $recent = $wpdb->get_results( $wpdb->prepare(
        "SELECT ID, post_title, post_date, post_name FROM {$wpdb->posts}
         WHERE post_type = %s AND post_status = 'publish'
         ORDER BY post_date DESC LIMIT 12",
        $post_type
    ) );

    $recent_list = [];
    $instance = ZRCPT_Receipt::get_instance();
    foreach ( $recent as $r ) {
        // Its state, for the badge and the button of its row.
        $state = method_exists( $instance, 'get_approval_state' )
            ? $instance->get_approval_state( (int) $r->ID )
            : [ 'approved' => false, 'sent' => false, 'can_send' => false ];
        $recent_list[] = [
            'id'        => $r->ID,
            'title'     => $r->post_title,
            'date'      => date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j' ) : 'M j' ), strtotime( $r->post_date ) ),
            'address'   => get_post_meta( $r->ID, '_address_short', true ),
            'permalink' => get_permalink( $r->ID ),
            'approved'  => ! empty( $state['approved'] ),
            'sent'      => ! empty( $state['sent'] ),
            'can_send'  => ! empty( $state['can_send'] ),
            'approved_by'   => $state['approved_by'] ?? '',
            'approved_at'   => $state['approved_at'] ?? '',
            'approved_by_me'=> ! empty( $state['approved_by_me'] ),
            'sent_at'       => $state['sent_at'] ?? '',
            // made again after it was sent
            'prev_sent_at'  => $state['prev_sent_at'] ?? '',
            // an open deletion request, or null
            'del_req'       => ( function () use ( $r, $instance ) {
                $req = method_exists( $instance, 'delete_request_of' ) ? $instance->delete_request_of( (int) $r->ID ) : null;
                if ( ! $req ) { return null; }
                return [
                    'by_name' => (string) ( $req['name'] ?? '?' ),
                    'at'      => ! empty( $req['at'] ) ? mysql2date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'M j, Y g:i a' ), (string) $req['at'] ) : '',
                    'reason'  => (string) ( $req['reason'] ?? '' ),
                    'mine'    => ( (int) ( $req['user_id'] ?? 0 ) === get_current_user_id() ),
                ];
            } )(),
        ];
    }

    // Latest receipt date
    $latest_date = ! empty( $recent ) ? date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j' ) : 'M j' ), strtotime( $recent[0]->post_date ) ) : '–';

    wp_send_json_success( [
        'total'       => $total,
        'this_month'  => $this_month,
        'latest_date' => $latest_date,
        'recent'      => $recent_list,
    ] );
} );
