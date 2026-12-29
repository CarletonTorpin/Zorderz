<?php
/**
 * Module: Zorderz - Leads
 * Description: Past customers worth contacting again. Leads reads the paid invoices in the billing system, looks each
 *   customer up in the CRM, scores them, leaves out whoever was contacted lately, and hands the best to a salesperson
 *   to call or email. A search can be filed as a lead group with an owner and a reason.
 * Version:     2.14.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin. It registers with the theme
 * through the `zdz_register_apps` filter on after_setup_theme and declines cleanly when the theme is absent.
 *
 * WHAT A BUSINESS SETS
 *   Service area   who works where: as the Territories app says, or this app's own list on the settings page. With neither every
 *                  candidate passes; with one, a candidate outside the salesperson's territories is held back and counted
 *                  (`zdz_flow_disposition`), never dropped without a word.
 *   Salespeople    the team, from ZDZ_Party, until somebody lists salespeople and their territories in the settings.
 *   Products       what the business sells, in its own words, and its season: from the catalog and the settings page (ZL_Sells).
 *                  The `zl_product_categories`, `zl_product_aliases`, `zl_single_word_product_terms`, `zl_general_product_words`,
 *                  `zl_seasonality_boost` and `zl_product_humanize_map` filters may change them.
 *   CRM            which pipeline a lead goes to: the settings page (ZL_Sells), then the `zl_crm_pipeline_rules`,
 *                  `zl_crm_pipeline_default` and `zl_crm_skip_pipelines` filters. Which of the CRM's own fields are worth showing:
 *                  the `zl_crm_interest_fields` filter. The field with a contact's territory, if the CRM has one, is on the
 *                  settings page.
 *   Its choices    leads per search, look-back, cool-down, what the score calls a large customer, companies and invoice
 *                  lines to leave out: the settings page, or rules.yml `leads` in an Identity Pack (ZL_Choices).
 *   Voice          an email to a lead is written in the assistant's `writing.voice_for`, with the business's own words
 *                  (voice.yml `leads.checkin`); the plain email uses the `zl_email_voice` filter.
 * Until a business fills them in, a search works from the invoices alone.
 *
 * ONE SEARCH (ZL_Dashboard; it runs on the server, and the page only watches it)
 *   1   the paid invoices of the look-back are read and grouped by customer; the Ai reads the product filter as the invoice
 *       lines that match it. With the site's own copy of the billing system, that says first who can match at all
 *   2   the customers are looked up in the billing system and the CRM, a few in each request; whoever is in cool-down, or
 *       fails a filter, is left out
 *   3   the service area and the score choose the leads; with a product filter the Ai checks each one; it writes in a few
 *       words what each bought, and a summary of the search
 *   4   a full search for a salesperson is filed to them as a lead group, whose queue makes its leads in the CRM. Any other
 *       search waits for a person to pick its leads and file them
 *
 * WHO MAY DO WHAT: a lead has one owner, a user of the app (assigned_user_id). Administrators and operators assign and
 * see all leads; a salesperson sees and acts on their own; the shared device acts on none (ZL_Lead_Assignment). The chat
 * reads leads through ZL_ZANA_Bridge, and ZL_Dashboard_Tile puts "N leads to contact" on the home screen.
 *
 * TABLES (zl_create_tables())
 *   zl_batches        a search and its filters. Filed (filed_at), it is a lead group: a premise, an owner, and the leads
 *                     that were picked. pv_test is the Privacy View account whose test search it is, 0 for an ordinary one.
 *   zl_leads          the leads of each search, their score and their ids in the CRM. ns_state is a lead's place in the CRM
 *                     queue ('' queued creating done failed skipped).
 *   zl_lead_history   when each customer was last made a lead: the cool-down reads it.
 *   zl_lead_events    the trail of a group: filed, assigned, called, contacted, skipped, sent to the CRM.
 *   zl_lead_forwards  notes and tasks about a lead sent to a colleague.
 *   zl_lead_emails    every email drafted for a lead: a draft, sent, marked as sent, or one that may have gone.
 *   zl_no_email       the addresses that asked not to be emailed.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

define( 'ZL_VERSION', '2.14.0' );
/** What the tables and the kept choices are stamped with: raise the last number when an update has something to do and the app's own version stays. */
define( 'ZL_DB_VERSION', ZL_VERSION . '.2' );
define( 'ZL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

zdz_app_file( ZL_PLUGIN_DIR . 'includes/class-zl-sells.php' );   // the functions below ask it, some before the other classes are loaded

// How long what one request of a search leaves for the next is kept: 4 hours, enough for a large customer list and slow answers.
define( 'ZL_TRANSIENT_TTL', 14400 );

/**
 * How many customers the CRM is asked about side by side. More is faster and changes nothing about which leads are chosen.
 * The `zlg_nutshell_parallel` filter changes it, for a CRM that answers "too many requests".
 */
if ( ! defined( 'ZL_NUTSHELL_PARALLEL' ) ) { define( 'ZL_NUTSHELL_PARALLEL', 10 ); }

/**
 * The salespeople: { code, name, territories } each, where `code` is their label in the CRM (their initials) and
 * `territories` a comma-separated list of the territory codes they own. The list on the settings page when there is one;
 * else everybody ZDZ_Party knows who has initials, each owning the territory of the same name.
 *
 * @return array<int,array{code:string,name:string,territories:string}>
 */
function zl_salespeople(): array {
	$raw  = get_option( 'zl_salespeople', '' );
	$list = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : array() );
	if ( is_array( $list ) && ! empty( $list ) ) {
		return array_values( $list );
	}
	$out = array();
	if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
		foreach ( (array) ZDZ_Party::selectable_people() as $p ) {
			$code = isset( $p['initials'] ) ? strtoupper( trim( (string) $p['initials'] ) ) : '';
			if ( $code === '' ) {
				continue;
			}
			$out[] = array(
				'code'        => $code,
				'name'        => (string) ( $p['name'] ?? '' ),
				'territories' => $code,
			);
		}
	}
	return (array) apply_filters( 'zl_salespeople', $out );
}

/**
 * What the business sells, in the words its invoices use. A category is a name and the words that mean it (they add to a
 * lead's score and count its items); an alias is a word of the product filter and what else the invoices call it. They come
 * from the catalog and the settings page (ZL_Sells). Empty: no category scores and no word is expanded.
 */
function zl_product_categories(): array {
	return (array) apply_filters( 'zl_product_categories', ZL_Sells::kinds() );
}
function zl_product_aliases(): array {
	return (array) apply_filters( 'zl_product_aliases', ZL_Sells::aliases() );
}
function zl_single_word_product_terms(): array {
	return (array) apply_filters( 'zl_single_word_product_terms', ZL_Sells::single_words() );
}
/** The business's most general product words, lower case: typed alone in the product filter they never match by themselves. */
function zl_general_product_words(): array {
	return array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'zl_general_product_words', ZL_Sells::get()['general'] ) ) );
}

/**
 * The service area: postal code (or place) => territory code, from Territories or from this app's own list (ZL_Sells::area()),
 * then the `zl_zip_territories` filter. Empty: every candidate passes. Read once in a request: a search asks it of every
 * customer.
 *
 * @return array<string,string>
 */
function zl_zip_territories(): array {
	static $kept = array( '', array() );
	$as = (string) get_option( ZL_Sells::AREA_OPTION, 'own' ) . '|' . md5( (string) wp_json_encode( get_option( ZL_Sells::AREA_LIST, '' ) ) ) . '|' . (string) get_option( 'zter_generation', '' );
	if ( $as !== $kept[0] ) {
		$kept = array( $as, ZL_Sells::area() );
	}
	return (array) apply_filters( 'zl_zip_territories', $kept[1] );
}

/**
 * The territory a postal code belongs to, or ''. In a country whose postal codes are read from the left (the first letters
 * and digits name the area), a map may name an area by its first characters: the longest one that fits answers. Where areas
 * are places (ZL_Sells::by_place()) the place answers.
 */
function zl_territory_for_postal( $postal, string $place = '' ): string {
	$by_place = ZL_Sells::by_place();
	$key      = $by_place ? ZDZ_Postcode::place_key( $place ) : ZL_Place::postal_key( (string) $postal );
	if ( '' === $key ) {
		return '';
	}
	$map  = zl_zip_territories();
	$code = $by_place ? (string) ( $map[ $key ] ?? '' ) : ZL_Place::in_map( $key, $map );
	return (string) apply_filters( 'zl_territory_for_postal', $code, $key, $map );
}

/** Has the business set its service area? Without one nothing is held back for its territory. */
function zl_coverage_configured(): bool {
	return ! empty( zl_zip_territories() );
}

/**
 * Territory code => the name people read for it (`zl_territory_names`, the filter of the same name). A code without a name
 * is shown as it is.
 *
 * @return array<string,string>
 */
function zl_territory_names(): array {
	$raw = get_option( 'zl_territory_names', '' );
	$map = ( is_string( $raw ) && $raw !== '' ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : array() );
	if ( ! is_array( $map ) ) {
		$map = array();
	}
	if ( ! $map && 'territories' === ZL_Sells::area_from() ) {
		$map = array_column( zl_salespeople(), 'name', 'code' );   // there a territory is the person's who works it
	}
	return (array) apply_filters( 'zl_territory_names', $map );
}

/**
 * Say why candidates were left out or held back, so a search's numbers always add up: the platform's `zdz_flow_disposition`
 * action, and a line in the log.
 *
 * @param string $disposition what happened, as a slug: 'territory_unmatched'
 * @param array  $context     the numbers and the reason
 */
function zl_log_disposition( string $disposition, array $context = array() ): void {
	$context = array_merge( array( 'app' => 'leads', 'disposition' => $disposition ), $context );
	do_action( 'zdz_flow_disposition', $disposition, $context );
	error_log( 'Zorderz Leads disposition: ' . $disposition . ' ' . wp_json_encode( $context ) );
}

/**
 * The words of the plain email to a past customer (no Ai): subjects, openings, offers, and what to call a purchase with no
 * better name. The `zl_email_voice` filter gives the business's own. Marks: {name} {product} {time} {signName} {phone}.
 *
 * @return array{subjects:array<string>,openers:array<string>,offers:array<string>,fallback_product:string}
 */
function zl_email_voice(): array {
	$default = array(
		'subjects'         => array( 'Checking in, {name}', 'Following up, {name}', 'A quick hello, {name}' ),
		'openers'          => array( 'It’s been {time} since we completed your order.' ),
		'offers'           => array( 'If there’s anything else we can help with, I’d be glad to take a look.' ),
		'fallback_product' => __( 'the items we provided', 'zorderz' ),
	);
	$voice = apply_filters( 'zl_email_voice', $default );
	return is_array( $voice ) ? array_merge( $default, $voice ) : $default;
}

/**
 * The lead events table: what happened to each lead of a group, one plain line each.
 *
 * lead_id 0 is an event of the group itself (filed, assigned, reassigned). `at` is UTC. `kind` is one of
 * ZL_Lead_Groups::KINDS and `outcome` a call's (ZL_Lead_Calls::OUTCOMES). `ns_state` says whether the line goes to the
 * CRM: '' (it does not), 'queued', 'posting', 'sent', 'skip' (never).
 *
 * @param string $table   the table's full name
 * @param string $charset $wpdb->get_charset_collate()
 */
function zl_lead_events_schema( string $table, string $charset ): string {
	return "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
        batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
        at datetime NOT NULL,
        actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
        kind varchar(24) NOT NULL DEFAULT '',
        detail varchar(500) NOT NULL DEFAULT '',
        ns_state varchar(8) NOT NULL DEFAULT '',
        outcome varchar(16) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        KEY lead_id (lead_id),
        KEY batch_id (batch_id),
        KEY ns_state (ns_state)
    ) {$charset};";
}

/**
 * The emails of leads (ZL_Lead_Email). Times are UTC. `state` is draft, sending, sent, logged, test_sent, unsure or failed;
 * `via` '', inbox, mail_app or test_admin; `to_addr` the address in lower case, from the moment the email is claimed for
 * sending. A deleted search empties `subject` and `body` and leaves the rest.
 *
 * @param string $table   the table's full name
 * @param string $charset $wpdb->get_charset_collate()
 */
function zl_lead_emails_schema( string $table, string $charset ): string {
	return "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
        batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
        user_id bigint(20) unsigned NOT NULL DEFAULT 0,
        state varchar(12) NOT NULL DEFAULT 'draft',
        via varchar(12) NOT NULL DEFAULT '',
        subject varchar(300) NOT NULL DEFAULT '',
        body text NOT NULL,
        edited tinyint(1) NOT NULL DEFAULT 0,
        model varchar(40) NOT NULL DEFAULT '',
        to_addr varchar(190) NOT NULL DEFAULT '',
        created_at datetime NOT NULL,
        sent_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY lead_id (lead_id),
        KEY batch_id (batch_id),
        KEY user_state (user_id, state),
        KEY to_addr (to_addr)
    ) {$charset};";
}

/** The addresses, in lower case, that asked not to be emailed (ZL_No_Email). No search and no lead owns a row. */
function zl_no_email_schema( string $table, string $charset ): string {
	return "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        addr varchar(190) NOT NULL,
        added_at datetime NOT NULL,
        added_by bigint(20) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        UNIQUE KEY addr (addr)
    ) {$charset};";
}

// ── Activation ─────────────────────────────────────────────────────
register_activation_hook( __FILE__, 'zl_activate' );

/** Activation: the tables, and three settings to start from. */
function zl_activate() {
    foreach ( array( 'zl_leads_per_batch' => 50, 'zl_lookback_days' => 730, 'zl_cooldown_days' => 90 ) as $option => $start ) {
        if ( ! get_option( $option ) ) {
            update_option( $option, $start );
        }
    }
    zl_maybe_upgrade();
}

/**
 * Make or complete every table. dbDelta adds what is missing and leaves the rest alone, so this runs at activation and
 * once after every update. The names of the tables come back.
 *
 * @return string[]
 */
function zl_create_tables(): array {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset = $wpdb->get_charset_collate();
    $p       = $wpdb->prefix;

    dbDelta( "CREATE TABLE {$p}zl_batches (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        batch_tag varchar(255) NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'generating',
        is_test tinyint(1) NOT NULL DEFAULT 0,
        total_leads int(11) unsigned NOT NULL DEFAULT 0,
        leads_contacted int(11) unsigned NOT NULL DEFAULT 0,
        assigned_to varchar(10) DEFAULT NULL,
        lookback_days int(11) unsigned NOT NULL DEFAULT 730,
        product_filter varchar(500) DEFAULT '',
        city_zip_filter varchar(500) DEFAULT '',
        spend_min decimal(15,2) DEFAULT NULL,
        spend_max decimal(15,2) DEFAULT NULL,
        ai_summary longtext DEFAULT NULL,
        error_message text DEFAULT NULL,
        created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT NULL,
        created_by bigint(20) unsigned DEFAULT NULL,
        owner_user_id bigint(20) unsigned DEFAULT NULL,
        premise varchar(255) DEFAULT '',
        filed_at datetime DEFAULT NULL,
        filed_by bigint(20) unsigned DEFAULT NULL,
        closed_at datetime DEFAULT NULL,
        pv_test bigint(20) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY idx_status (status),
        KEY idx_assigned (assigned_to),
        KEY idx_owner (owner_user_id)
    ) {$charset};" );

    // purchase_summary is what the CRM shows as the lead's description: at most 100 characters once the Ai wrote it.
    dbDelta( "CREATE TABLE {$p}zl_leads (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        batch_id bigint(20) unsigned NOT NULL,
        freshbooks_client_id varchar(50) DEFAULT NULL,
        nutshell_contact_id varchar(100) DEFAULT NULL,
        nutshell_lead_id varchar(100) DEFAULT NULL,
        first_name varchar(255) NOT NULL DEFAULT '',
        last_name varchar(255) NOT NULL DEFAULT '',
        email varchar(255) DEFAULT '',
        phone varchar(100) DEFAULT '',
        city varchar(255) DEFAULT '',
        organization varchar(255) DEFAULT '',
        territory varchar(50) DEFAULT '',
        purchase_summary text,
        purchase_history longtext,
        nutshell_interests text,
        nutshell_custom_fields longtext DEFAULT NULL,
        nutshell_status varchar(50) DEFAULT NULL,
        nutshell_synced_at datetime DEFAULT NULL,
        salesperson_notes longtext DEFAULT NULL,
        score decimal(5,2) DEFAULT 0.00,
        status varchar(50) NOT NULL DEFAULT 'pending',
        contact_status varchar(20) NOT NULL DEFAULT 'pending',
        contact_notes text DEFAULT NULL,
        contacted_at datetime DEFAULT NULL,
        status_updated_by bigint(20) unsigned DEFAULT NULL,
        callback_date datetime DEFAULT NULL,
        assigned_user_id bigint(20) unsigned DEFAULT NULL,
        assigned_at datetime DEFAULT NULL,
        assigned_by bigint(20) unsigned DEFAULT NULL,
        created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ns_state varchar(12) NOT NULL DEFAULT '',
        ns_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
        ns_retry_at datetime DEFAULT NULL,
        callback_on date DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY idx_batch_id (batch_id),
        KEY idx_contact_status (contact_status),
        KEY idx_score (score),
        KEY idx_nutshell_status (nutshell_status),
        KEY idx_assigned_user (assigned_user_id, assigned_at),
        KEY idx_ns_state (ns_state)
    ) {$charset};" );

    dbDelta( "CREATE TABLE {$p}zl_lead_history (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        freshbooks_client_id varchar(50) NOT NULL,
        email varchar(255) DEFAULT NULL,
        last_generated_at datetime NOT NULL,
        last_batch_id bigint(20) unsigned NOT NULL,
        times_generated int(11) unsigned NOT NULL DEFAULT 1,
        last_contact_status varchar(20) DEFAULT 'pending',
        PRIMARY KEY  (id),
        UNIQUE KEY idx_fb_client (freshbooks_client_id),
        KEY idx_email (email),
        KEY idx_last_generated (last_generated_at)
    ) {$charset};" );

    dbDelta( "CREATE TABLE {$p}zl_lead_forwards (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        lead_id bigint(20) unsigned NOT NULL,
        batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
        sender_id bigint(20) unsigned NOT NULL,
        recipient_id bigint(20) unsigned NOT NULL,
        note_text text NOT NULL,
        is_task tinyint(1) NOT NULL DEFAULT 0,
        status varchar(20) NOT NULL DEFAULT 'pending',
        completed_at datetime DEFAULT NULL,
        created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY idx_lead_id (lead_id),
        KEY idx_recipient_id (recipient_id),
        KEY idx_status (status)
    ) {$charset};" );

    dbDelta( zl_lead_events_schema( "{$p}zl_lead_events", $charset ) );
    dbDelta( zl_lead_emails_schema( "{$p}zl_lead_emails", $charset ) );
    dbDelta( zl_no_email_schema( "{$p}zl_no_email", $charset ) );

    return array( "{$p}zl_batches", "{$p}zl_leads", "{$p}zl_lead_history", "{$p}zl_lead_forwards", "{$p}zl_lead_events", "{$p}zl_lead_emails", "{$p}zl_no_email" );
}

// ── After an update ────────────────────────────────────────────────

add_action( 'plugins_loaded', 'zl_maybe_upgrade', 5 );

/**
 * An updated site finds the same customers in the same order: the usual choices are written into its settings, where they
 * can be changed. $was: the version it had.
 */
function zl_keep_earlier_choices( string $was ): void {
    add_option( 'zl_crm_territory_field', 'Territory' );
    // Invoice lines that are no purchase.
    add_option( 'zl_ignored_line_words', implode( "\n", array( 'address:', 'adjustment', 'appointment summary', 'appt summary', 'appt. summary', 'balance', 'contact:', 'credit',
        'deposit', 'discount', 'downpayment', 'location', 'lockbox', 'misc', 'miscellaneous', 'note:', 'notes:', 'payment', 'sales tax', 'service call', 'subtotal', 'tax &', 'tax and',
        'tax included', 'tax is included', 'tenant:', 'total' ) ) );
    if ( version_compare( $was, '2.13.0', '>=' ) ) {
        return;
    }
    add_option( 'zl_score_value_steps', '5000, 2000, 1000, 500' );
    $out = array( 'property management', 'property mgmt', 'prop mgmt', 'prop management', 'real estate', 'realty', 'hoa', 'homeowners association',
        'home owners association', 'management company', 'mgmt company', 'management co', 'mgmt co', 'management group', 'mgmt group', 'management llc',
        'mgmt llc', 'management inc', 'mgmt inc', 'property group', 'properties llc', 'properties inc', 'apartment', 'commercial', 'industrial',
        'construction co', 'construction llc', 'construction inc', 'builders', 'building co', 'general contractor' );
    $own = array_filter( array_map( 'trim', explode( "\n", (string) get_option( 'zl_excluded_companies', '' ) ) ), 'strlen' );
    update_option( 'zl_excluded_companies', implode( "\n", array_unique( array_merge( $own, $out ) ) ) );
}

/**
 * The first request after an update completes the tables. The version is stamped only once every table is there, so a
 * failed attempt is made again.
 */
function zl_maybe_upgrade() {
    $was = (string) get_option( 'zl_db_version', '0' );
    if ( version_compare( $was, ZL_DB_VERSION, '>=' ) ) {
        return;
    }
    global $wpdb;
    foreach ( zl_create_tables() as $table ) {
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            error_log( 'Zorderz Leads: the table ' . $table . ' could not be made; it is tried again on the next request.' );
            return;
        }
    }
    if ( '0' === $was ) {
        ZL_Sells::start();
    } else {
        zl_keep_earlier_choices( $was );
        delete_option( 'zl_assignment_backfill_pending' );
    }
    update_option( 'zl_db_version', ZL_DB_VERSION );
}

// ── The classes ───────────────────────────────────────────────────
add_action( 'plugins_loaded', 'zl_load_includes' );

function zl_load_includes() {
    $dir = ZL_PLUGIN_DIR . 'includes/';
    // The interface first: the files load in the order of the alphabet, and the class that implements it comes earlier.
    $iface = $dir . 'interface-zl-crm-port.php';
    if ( is_file( $iface ) ) {
        zdz_app_file( $iface );
    }
    foreach ( glob( $dir . '*.php' ) as $file ) {
        zdz_app_file( $file );
    }

    if ( class_exists( 'ZL_Lead_Interaction' ) ) {
        ZL_Lead_Interaction::get_instance();
    }

    // "N leads to contact" on the home screen
    if ( class_exists( 'ZL_Dashboard_Tile' ) ) {
        ZL_Dashboard_Tile::init();
    }

    // "Try again" on a lead the CRM did not take
    if ( class_exists( 'ZL_Lead_Recovery' ) ) {
        ZL_Lead_Recovery::init();
    }

    // lead.counts, the home screen's lead figures through the registry.
    if ( class_exists( 'ZL_Counts' ) ) {
        ZL_Counts::init();
    }
}

/** The dashboard app. On after_setup_theme: WordPress loads plugins before the theme, whose interface this needs. */
add_action( 'after_setup_theme', function() {

    if ( interface_exists( '\Zorderz\Widget_App_Interface' ) ) {

        class ZL_App implements \Zorderz\Widget_App_Interface {

            public function get_config(): array {
                return [
                    'id'          => 'leads',
                    'nm'          => 'Leads',
                    'icon'        => 'target',
                    'cat'         => 'Sales',
                    'cc'          => '#E69F00',
                    'desc'        => 'Past customers worth contacting again.',
                    'roles'       => (array) apply_filters( 'zl_app_roles', [ 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales' ] ),
                    'bridge_type' => 'inline_widget',
                    'admin_url'   => admin_url( 'admin.php?page=zl-dashboard' ),
                ];
            }

            public function render_mobile_view( int $user_id ): void {
                echo '<iframe src="' . esc_url(
                    admin_url( 'admin.php?page=zl-dashboard&zdz_mobile=1' )
                ) . '" style="width:100%;height:100%;border:none;"></iframe>';
            }

            public function render_dashboard_widget( int $user_id ): ?string {
                // Enqueue widget assets
                wp_enqueue_style( 'zl-widget-css',
                    ZL_PLUGIN_URL . 'assets/css/widget.css', [], ZL_VERSION );
                wp_enqueue_script( 'zl-widget-js',
                    ZL_PLUGIN_URL . 'assets/js/widget.js', [], ZL_VERSION, true );

                // Build permission-aware config for JavaScript
                $user_features = ZL_Permissions::get_user_features( $user_id );

                $salespeople = zl_salespeople();

                $lookback_options = array();
                foreach ( ZL_Choices::lookbacks() as $days => $label ) {
                    $lookback_options[] = array( 'value' => $days, 'label' => $label );
                }

                $current_user  = wp_get_current_user();
                $is_admin_user = current_user_can( 'manage_options' )
                    || in_array( 'zdz_admin', (array) $current_user->roles, true )
                    || in_array( 'zdz_owner', (array) $current_user->roles, true );
                $is_sales_user = in_array( 'zdz_sales', (array) $current_user->roles, true )
                    && ! $is_admin_user;

                $user_role = 'operator'; // default
                if ( $is_admin_user ) {
                    $user_role = 'admin';
                } elseif ( $is_sales_user ) {
                    $user_role = 'sales';
                }

                // The Team leads panel, for the admin tier where the theme's view_others_data allows it (as
                // ZEST_Dashboard::lead_queue_gate). Only with the Estimates app, whose requests do the work.
                $show_team_leads = $is_admin_user && class_exists( 'ZEST_Dashboard' )
                    && has_action( 'wp_ajax_zest_list_assigned_leads' ) && has_action( 'wp_ajax_zest_list_ns_leads' )
                    && ( ! class_exists( 'ZDZ_Data_Permissions' )
                        || ZDZ_Data_Permissions::can( (int) $current_user->ID, 'view_others_data' ) );

                $resolved_sp_code = '';
                if ( class_exists( 'ZL_Lead_Interaction' ) ) {
                    $resolved_sp_code = ZL_Lead_Interaction::resolve_salesperson_code( $user_id );
                }

                // Who an email is from, and the phone under the name: the person's own, else the company's (the theme's
                // settings). What neither has is left out of the email.
                $email_sign_name = '';
                $user_phone      = '';
                $company_phone   = '';
                if ( class_exists( 'ZDZ_Core_Settings' ) ) {
                    if ( method_exists( 'ZDZ_Core_Settings', 'get_user_email_name' ) ) {
                        $email_sign_name = (string) ZDZ_Core_Settings::get_user_email_name( $user_id );
                    }
                    if ( method_exists( 'ZDZ_Core_Settings', 'get_company_phone' ) ) {
                        $company_phone = (string) ZDZ_Core_Settings::get_company_phone();
                    }
                    if ( method_exists( 'ZDZ_Core_Settings', 'get_user_phone' ) ) {
                        $user_phone = (string) ZDZ_Core_Settings::get_user_phone( $user_id );
                    }
                }
                if ( empty( $email_sign_name ) ) {
                    $u = get_userdata( $user_id );
                    $email_sign_name = $u ? $u->display_name : '';
                }
                if ( empty( $user_phone ) ) {
                    $user_phone = $company_phone;
                }

                // An account in Privacy View: no colleague's name, code or phone is on its page, and the buttons it gets are
                // those of the requests Leads opens to it (ZL_Privacy_View).
                if ( ZL_Lead_Groups::pv_on( (int) $user_id ) ) {
                    $salespeople      = array();
                    $resolved_sp_code = '';
                    $email_sign_name  = '';
                    $user_phone       = '';
                    $company_phone    = '';
                    $show_team_leads  = false;
                    $user_features    = class_exists( 'ZL_Privacy_View' ) ? ZL_Privacy_View::features( $user_features ) : array();
                }

                $email_voice   = zl_email_voice();
                $product_human = (array) apply_filters( 'zl_product_humanize_map', array() ); // what an invoice calls it => what a customer does

                // A salesperson sees only their own leads. Their counts are in the page itself, so the banner is there at once.
                $is_rep_mode  = class_exists( 'ZL_Dashboard_Tile' )
                    ? ZL_Dashboard_Tile::is_rep_mode( $user_id )
                    : ( $is_sales_user );
                $lead_counts  = class_exists( 'ZL_Dashboard_Tile' )
                    ? ZL_Dashboard_Tile::get_counts( $user_id )
                    : array( 'new_today' => 0, 'open_pending' => 0, 'total' => 0 );

                wp_localize_script( 'zl-widget-js', 'zlWidgetData', [
                    'ajaxurl'        => admin_url( 'admin-ajax.php' ),
                    'nonce'          => wp_create_nonce( 'zl_nonce' ),
                    'version'        => ZL_VERSION,
                    'features'       => $user_features,
                    'salespeople'    => $salespeople,
                    'lookback'       => $lookback_options,
                    'adminUrl'       => admin_url( 'admin.php?page=zl-dashboard' ),
                    'userRole'       => $user_role,
                    'isSales'        => $is_sales_user,
                    'isAdmin'        => $is_admin_user,
                    'spCode'         => $resolved_sp_code,
                    'userEmailName'  => $email_sign_name,
                    'userPhone'      => $user_phone,
                    'companyPhone'   => $company_phone,
                    'emailVoice'     => $email_voice,
                    'productHumanize' => $product_human,
                    'ignoredLines'   => ZL_Choices::ignored_lines(),   // invoice lines that are no purchase
                    'isRepMode'      => (bool) $is_rep_mode,
                    'myLeadCounts'   => $lead_counts,
                    // the Estimates app's nonce, only for someone shown the Team leads panel.
                    'teamLeads'      => $show_team_leads ? array(
                        'nonce'    => wp_create_nonce( 'zest_nonce' ),
                        'currency' => class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD',
                        'locale'   => str_replace( '_', '-', (string) get_locale() ),
                    ) : null,
                    // Lead groups: who I am (Assign to starts with me), whether I am a lead admin (Mine / All, Assign to,
                    // Reassign), whether this is a Privacy View account (then only its own is asked for), and whether the Jobs
                    // app shows a filed group on its owner's My next (then filing is "File to Jobs").
                    'userId'         => (int) $user_id,
                    'isLeadAdmin'    => ZL_Lead_Assignment::is_lead_admin( $user_id ),
                    'pv'             => ZL_Lead_Groups::pv_on( (int) $user_id ),
                    'jobs'           => ZL_Lead_Groups::in_jobs(),
                ] );

                // A list is drawn only for somebody it answers: for anybody else it would load for ever, or be refused.
                $shows_searches = in_array( 'view_batch_history', $user_features, true );
                $shows_groups   = ZL_Lead_Groups::answers_to( (int) $user_id );
                $shows_leads    = $shows_searches || $shows_groups || $is_rep_mode;

                $postcode_word = ZL_Place::postcode_word();
                ob_start();
                ?>
                <div class="zl-w" id="zl-widget-wrap" data-role="<?php echo esc_attr( $user_role ); ?>"<?php echo $is_rep_mode ? ' data-rep-mode="1"' : ''; ?>>

                    <?php
                    // How many leads wait for this salesperson; a tap shows them.
                    if ( $is_rep_mode ) :
                        $new_today = (int) $lead_counts['new_today'];
                        $open_pend = (int) $lead_counts['open_pending'];
                        $banner_has_work = ( $open_pend > 0 );
                        ?>
                        <button type="button"
                                class="zl-w-leadbanner<?php echo $banner_has_work ? ' zl-w-leadbanner--active' : ' zl-w-leadbanner--clear'; ?>"
                                id="zl-w-leadbanner"
                                aria-label="<?php echo esc_attr(
                                    $banner_has_work
                                        ? sprintf( 'You have %d leads to contact. Open your leads.', $open_pend )
                                        : 'You are all caught up on leads.'
                                ); ?>">
                            <span class="zl-w-leadbanner-icon" aria-hidden="true">
                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
                            </span>
                            <span class="zl-w-leadbanner-text">
                                <?php if ( $banner_has_work ) : ?>
                                    <span class="zl-w-leadbanner-count" id="zl-w-leadbanner-count"><?php echo esc_html( $open_pend ); ?></span>
                                    <span class="zl-w-leadbanner-label">
                                        <?php
                                        echo esc_html(
                                            $new_today > 0
                                                ? sprintf(
                                                    /* translators: %d new today */
                                                    _n( 'lead to contact · %d new today', 'leads to contact · %d new today', $open_pend, 'zorderz' ),
                                                    $new_today
                                                )
                                                : _n( 'lead to contact', 'leads to contact', $open_pend, 'zorderz' )
                                        );
                                        ?>
                                    </span>
                                <?php else : ?>
                                    <span class="zl-w-leadbanner-label zl-w-leadbanner-clear-label">You’re all caught up; no leads waiting</span>
                                <?php endif; ?>
                            </span>
                            <?php if ( $banner_has_work ) : ?>
                                <span class="zl-w-leadbanner-cta" aria-hidden="true">View →</span>
                            <?php endif; ?>
                        </button>
                    <?php endif; ?>

                    <!-- The figures. "Ready to Email" is a button: it shows just those leads below (widget.js). -->
                    <div class="zl-w-stats">
                        <div class="zl-w-stat zl-w-stat-primary<?php echo $shows_leads ? ' zl-w-stat-clickable' : ''; ?>"<?php if ( $shows_leads ) : ?> id="zl-stat-tile-ready" role="button" tabindex="0" aria-label="Show leads that are ready to email"<?php endif; ?>>
                            <span class="zl-w-stat-icon"><svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg></span>
                            <span class="zl-w-stat-val" id="zl-stat-ready">--</span>
                            <span class="zl-w-stat-label">Ready to Email</span>
                        </div>
                        <div class="zl-w-stat">
                            <span class="zl-w-stat-icon"><svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg></span>
                            <span class="zl-w-stat-val" id="zl-stat-untouched">--</span>
                            <span class="zl-w-stat-label">Not Yet Contacted</span>
                        </div>
                        <div class="zl-w-stat">
                            <span class="zl-w-stat-icon"><svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v4"/><path d="m16.2 7.8 2.9-2.9"/><path d="M18 12h4"/><path d="m16.2 16.2 2.9 2.9"/><path d="M12 18v4"/><path d="m4.9 19.1 2.9-2.9"/><path d="M2 12h4"/><path d="m4.9 4.9 2.9 2.9"/></svg></span>
                            <span class="zl-w-stat-val" id="zl-stat-newweek">--</span>
                            <span class="zl-w-stat-label">New This Week</span>
                        </div>
                        <div class="zl-w-stat">
                            <span class="zl-w-stat-icon"><svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                            <span class="zl-w-stat-val" id="zl-stat-contactedweek">--</span>
                            <span class="zl-w-stat-label">Contacted This Week</span>
                        </div>
                    </div>

                    <!-- ═══ PANEL 1: GENERATE ═══ -->
                    <div class="zl-w-panel <?php echo $is_sales_user ? 'collapsed' : 'expanded'; ?>" id="zl-panel-generate">
                        <div class="zl-w-panel-header" id="zl-panel-generate-header">
                            <span class="zl-w-panel-title">Find leads</span>
                            <span class="zl-w-panel-toggle" id="zl-panel-generate-toggle">▼</span>
                        </div>
                        <div class="zl-w-panel-body" id="zl-panel-generate-body">

                            <!-- Filters -->
                            <div class="zl-w-filters" id="zl-filter-panel">
                                <?php if ( ! $is_sales_user ) : ?>
                                <div class="zl-w-filter-row" id="zl-row-salesperson">
                                    <label for="zl-filter-salesperson">Salesperson</label>
                                    <select id="zl-filter-salesperson"></select>
                                    <p class="zl-w-field-hint">The people on the Leads settings page, by their code in the CRM.</p>
                                    <p class="zl-w-field-hint zl-w-field-hint-warn" id="zl-sp-unlinked-hint" hidden>You have no code there yet: ask an administrator to add it on the Leads settings page.</p>
                                </div>
                                <?php endif; ?>

                                <div class="zl-w-filter-row">
                                    <label for="zl-filter-lookback">Lookback</label>
                                    <select id="zl-filter-lookback"></select>
                                </div>
                                <div class="zl-w-filter-row">
                                    <label for="zl-filter-product">Product Filter</label>
                                    <input type="text" id="zl-filter-product" placeholder="A product or service, or several with commas" />
                                </div>
                                <div class="zl-w-filter-row">
                                    <label for="zl-filter-city-zip"><?php echo esc_html( 'City or ' . $postcode_word ); ?></label>
                                    <input type="text" id="zl-filter-city-zip" placeholder="<?php echo esc_attr( 'A city or ' . $postcode_word . ', or several with commas' ); ?>" />
                                </div>

                                <?php if ( ! $is_sales_user ) : ?>
                                <div class="zl-w-filter-row zl-w-filter-row-pair" id="zl-row-spend">
                                    <label>Spend Range</label>
                                    <div class="zl-w-spend-inputs">
                                        <span><?php echo esc_html( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency_sign', '$' ) : '$' ); ?></span><input type="number" id="zl-filter-spend-min" min="0" step="50" placeholder="Min" />
                                        <span>to <?php echo esc_html( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency_sign', '$' ) : '$' ); ?></span><input type="number" id="zl-filter-spend-max" min="0" step="50" placeholder="No limit" />
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>

                            <!-- Action Buttons -->
                            <div class="zl-w-actions" id="zl-w-actions">
                                <button id="zl-btn-test" class="zl-w-btn zl-w-btn-secondary" type="button">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
                                    3 Test Leads
                                </button>
                                <button id="zl-btn-full" class="zl-w-btn zl-w-btn-primary" type="button">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m16 12-4-4-4 4"/><path d="M12 16V8"/></svg>
                                    Full Search
                                </button>
                                <button id="zl-btn-sync" class="zl-w-btn zl-w-btn-outline" type="button">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
                                    Sync CRM
                                </button>
                                <button id="zl-btn-refresh" class="zl-w-btn zl-w-btn-outline" type="button">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"/><path d="M20.49 15a9 9 0 0 1-14.85 3.36L1 14"/></svg>
                                    Refresh
                                </button>
                            </div>

                            <!-- "Pick the leads to work", after a search (filled by widget.js) -->
                            <div id="zl-pick-panel" class="zl-lg-pickwrap" hidden></div>

                            <!-- Progress Panel (hidden) -->
                            <div id="zl-progress-panel" class="zl-w-progress" style="display:none;">
                                <div class="zl-w-progress-header">
                                    <span id="zl-progress-label">Searching…</span>
                                    <span id="zl-progress-pct">0%</span>
                                </div>
                                <div class="zl-w-progress-bar">
                                    <div class="zl-w-progress-fill" id="zl-progress-bar"></div>
                                </div>
                                <div class="zl-w-progress-log" id="zl-log"></div>
                                <button id="zl-btn-clear-log" class="zl-w-btn zl-w-btn-outline zl-w-btn-sm" type="button" style="margin-top:6px;">Clear Log</button>
                            </div>
                        </div>
                    </div>

                    <?php if ( ! $shows_leads ) : ?>
                    <div class="zl-w-empty"><?php echo esc_html( ZL_Lead_Assignment::is_kiosk( $user_id ) ? __( 'The shared device shows no leads. Sign in with your own account to see yours.', 'zorderz' ) : __( 'Leads is not open to this account. An administrator can change that on the Leads settings page.', 'zorderz' ) ); ?></div>
                    <?php endif; ?>

                    <?php if ( $shows_groups ) : ?>
                    <!-- ═══ LEAD GROUPS: the searches somebody filed, one row each ═══ -->
                    <div class="zl-w-panel expanded" id="zl-panel-groups">
                        <div class="zl-w-panel-header" id="zl-panel-groups-header">
                            <span class="zl-w-panel-title"><?php esc_html_e( 'Lead groups', 'zorderz' ); ?></span>
                            <span class="zl-w-panel-toggle">▼</span>
                        </div>
                        <div class="zl-w-panel-body" id="zl-panel-groups-body">
                            <div id="zl-lg" class="zl-lg">
                                <div class="zl-w-loading"><?php esc_html_e( 'Loading groups…', 'zorderz' ); ?></div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ( $is_rep_mode ) : ?>
                    <!-- ═══ EARLIER LEADS: assigned to this person and in no lead group; shown when there are any (widget.js) ═══ -->
                    <div class="zl-w-panel expanded" id="zl-panel-mine" style="display:none;">
                        <div class="zl-w-panel-header">
                            <span class="zl-w-panel-title"><?php esc_html_e( 'Earlier leads', 'zorderz' ); ?></span>
                            <span class="zl-w-panel-toggle">▼</span>
                        </div>
                        <div class="zl-w-panel-body">
                            <div id="zl-my-leads" class="zl-w-batches-list"></div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ( $shows_searches ) : ?>
                    <!-- ═══ PANEL 2: MY LEADS (primary surface) ═══ -->
                    <div class="zl-w-panel expanded" id="zl-panel-leads">
                        <div class="zl-w-panel-header" id="zl-panel-leads-header">
                            <span class="zl-w-panel-title" id="zl-batch-section-title"><?php echo $is_sales_user ? 'My Leads' : 'All Leads'; ?></span>
                            <span class="zl-w-panel-toggle" id="zl-panel-leads-toggle">▼</span>
                        </div>
                        <div class="zl-w-panel-body" id="zl-panel-leads-body">
                            <div id="zl-batch-list" class="zl-w-batches-list">
                                <div class="zl-w-loading">Loading searches…</div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ( $show_team_leads ) : ?>
                    <!-- ═══ PANEL 3: TEAM LEADS (the Estimates app does the work) ═══ -->
                    <div class="zl-w-panel collapsed" id="zl-panel-team">
                        <div class="zl-w-panel-header" id="zl-panel-team-header">
                            <span class="zl-w-panel-title">Team leads</span>
                            <span class="zl-w-panel-toggle">▼</span>
                        </div>
                        <div class="zl-w-panel-body" id="zl-panel-team-body">
                            <div class="zl-tl-modebar" role="group" aria-label="Which leads">
                                <button type="button" class="zl-tl-mode zl-tl-mode-active" data-mode="team" aria-pressed="true">By salesperson</button>
                                <button type="button" class="zl-tl-mode" data-mode="ns" aria-pressed="false">CRM queue</button>
                            </div>
                            <div class="zl-tl-head">
                                <div class="zl-tl-title" id="zl-tl-title">Assigned leads by salesperson</div>
                                <div class="zl-tl-controls">
                                    <select id="zl-tl-sp" class="zl-tl-select" aria-label="Salesperson" style="display:none;"><option value="">All salespeople</option></select>
                                    <label class="zl-tl-toggle" id="zl-tl-showlinked-wrap" style="display:none;"><input type="checkbox" id="zl-tl-showlinked"> Show linked</label>
                                    <button type="button" id="zl-tl-refresh" class="zl-tl-refresh" title="Refresh" aria-label="Refresh">↻</button>
                                </div>
                            </div>
                            <div id="zl-tl-list" class="zl-tl-list" aria-live="polite"></div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Full Dashboard Link (admin only) -->
                    <?php if ( $is_admin_user && ! ZL_Lead_Groups::pv_on( (int) $user_id ) ) : ?>
                    <a id="zl-admin-link" href="<?php echo esc_url( admin_url( 'admin.php?page=zl-dashboard' ) ); ?>"
                       class="zl-w-link" target="_blank">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                        Open the Leads page
                    </a>
                    <?php endif; ?>
                </div>
                <?php
                return ob_get_clean();
            }
        }

        add_filter( 'zdz_register_apps', function( $apps ) {
            $apps['leads'] = new ZL_App();
            return $apps;
        } );
    }

} );

/**
 * What the rest of the platform may ask of Leads. The registry (ZDZ_Capabilities::invoke) decides who may use each verb;
 * the shared device gets a short answer without contact details or money, and a verb that changes something is confirmed
 * by the person first.
 */
add_filter( 'zdz_register_capabilities', function( $caps ) {
    if ( ! class_exists( 'ZL_ZANA_Bridge' ) ) {
        return $caps;
    }

    // One customer's leads and where they stand.
    $caps['lead.lookup'] = array(
        'provider'      => 'leads',
        'tier'          => 'sales',
        'callback'      => array( 'ZL_ZANA_Bridge', 'lookup_for_zana' ),
        'kiosk'         => false,
        'kiosk_bounded' => true,
        'side_effect'   => false,
    );

    // Leads by territory or postal code, status, age or salesperson.
    $caps['lead.find'] = array(
        'provider'      => 'leads',
        'tier'          => 'sales',
        'callback'      => array( 'ZL_ZANA_Bridge', 'find_leads_for_zana' ),
        'kiosk'         => false,
        'kiosk_bounded' => true,
        'side_effect'   => false,
    );

    // A new lead in the CRM, without an estimate.
    $caps['lead.create'] = array(
        'provider'      => 'leads',
        'tier'          => 'sales',
        'callback'      => array( 'ZL_ZANA_Bridge', 'create_lead_from_zana' ),
        'preview'       => array( 'ZL_ZANA_Bridge', 'preview_create' ),
        'summary'       => 'Adds a lead to the CRM without an estimate.',
        'kiosk'         => false,
        'kiosk_bounded' => false,
        'side_effect'   => true,
    );

    // Leads given to somebody. Who may is Leads' own rule (administrators and operators), asked again in the callback.
    $caps['lead.assign'] = array(
        'provider'      => 'leads',
        'app'           => 'leads',
        'tier'          => 'sales',
        'callback'      => array( 'ZL_ZANA_Bridge', 'assign_leads_from_zana' ),
        'preview'       => array( 'ZL_ZANA_Bridge', 'preview_assign' ),
        'summary'       => 'Gives leads to a person.',
        'kiosk'         => false,
        'kiosk_bounded' => false,
        'side_effect'   => true,
        'outside'       => false,
        'needs_app'     => true,
    );

    return $caps;
} );

/** The product words typed under "What you sell" may be told to an outside Ai: they name things. */
add_filter( 'zdz_outside_ai_products', static function ( $list ) {
	$v = class_exists( 'ZL_Sells' ) ? ZL_Sells::get() : array();
	$list = array_merge( is_array( $list ) ? $list : array(), array_map( 'strval', array_keys( $v['kinds'] ?? array() ) ), $v['general'] ?? array() );
	foreach ( $v['kinds'] ?? array() as $words ) {
		$list = array_merge( $list, (array) $words );
	}
	return $list;
} );

/** The app's other id, which people's app grants may hold on an updated site; the theme's ZDZ_Rename_Migration changes it. */
add_filter( 'zdz_rename_map', function ( $map ) {
    $map['app_ids'] = array_merge( $map['app_ids'] ?? array(), array( 'lead-generator' => 'leads' ) );
    return $map;
} );


/*
 * This app's main actions, counted in the theme's Usage view (wp-admin -> User Management ->
 * Usage, "What people do inside the apps"). Each is recorded on the server where the action succeeded, never on a
 * click that failed, through ZDZ_Usage::record(), which applies the
 * usage-records consent (ZDZ_Consent::may_record), keeps no IP and stores the item's number only, never a name.
 */
add_filter( 'zdz_register_usage_actions', function ( $a ) {
	$a['leads'] = array(
		'leads_generated' => 'Generated leads',
		'lead_contacted' => 'Contacted a lead',
		'lead_forwarded' => 'Forwarded a lead',
		'forward_completed' => 'Completed a forwarded task',
		'leads_assigned' => 'Assigned leads',
	);
	return $a;
} );
if ( ! function_exists( 'zl_usage' ) ) {
	/** Record one of this app's actions; $ref a number (the item's id) or 0. Nothing at all without the usage service. */
	function zl_usage( $key, $ref = 0, $opts = array() ) {
		if ( class_exists( 'ZDZ_Usage' ) && method_exists( 'ZDZ_Usage', 'record' ) ) {
			ZDZ_Usage::record( 'leads', (string) $key, $ref, (array) $opts );
		}
	}
}
