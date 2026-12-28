<?php
/**
 * Module: Zorderz - Knowledge
 * Description: The business's documents in one place. Upload, scan, paste, or email a document in: the Ai gives it a
 *   title, a category, and a summary, and its whole text becomes searchable, here and in the chat. A document is for all
 *   employees, for administrators, Private (never read by an Ai, stored encrypted), or a private transcript that only the
 *   people who speak in it can open.
 * Version:     1.10.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin. It registers with the theme through
 * the `zdz_register_apps` filter on after_setup_theme and declines cleanly when the theme is absent. The business's name,
 * trade, and sign-in page, and the Ai's key and model, come from the theme (ZDZ_Business_Profile, ZDZ_Core_Settings,
 * ZDZ_LLM_Road, the Model Registry's slot `knowledge`).
 *
 * FILES. Stored in uploads/zkv-vault (or ZKV_PRIVATE_DIR) under names of 32 random characters (ZKV_File_Names); the name a
 * person sees is the document's. They are served only through /vault/{slug}, which asks for a sign-in, the app, and the
 * right to open that document before it sends a byte. The folder also carries a deny-all .htaccess and web.config; a server
 * that reads neither (nginx) is covered by the route and the random names (zkv_vault_protection_report()). /vault/{slug}
 * itself is a readable page (ZKV_Viewer); the file is ?raw=1, and &dl=1 downloads it.
 *
 * WHO MAY OPEN WHAT. ZKV_ACL is the one rule every query uses, in two modes: view (lists, search, the file) and chat
 * (which never takes a share into account). Other apps ask through the zdz_vault_* filters (ZKV_Files).
 *
 * PRIVATE DOCUMENTS (ZKV_Private, column is_private), a switch per document, off by default. Never sent to any Ai: no
 * title suggestion, no index, no page images, never in the chat. The file is stored encrypted, with no plain copy, and is
 * found by its title and the Context the person typed. The key is wrapped by the site's own secret keys in wp-config.php
 * (or ZKV_PRIVATE_KEK); a recovery code, shown only to administrators and logged on every showing, unlocks it if those
 * keys are ever reset. Fails closed.
 *
 * PRIVATE TRANSCRIPTS (ZKV_Transcript, visibility 'transcript_private'). Open only to the uploader and to the people who speak in
 * them. An administrator who is neither sees nothing, not even that it exists.
 *   - Only the uploader makes one: the "Private transcript" choice, or [transcript] in an email's subject. The Ai may only
 *     suggest it, in the administrators' queue; the document stays an ordinary one until somebody confirms.
 *   - The speakers found are proposed to the uploader, who confirms who may see it. Nobody else is let in
 *     before that.
 *   - With no speaker matched to an account it waits in the queue, which shows the file's name, the speakers' labels, and
 *     one line around each, never the text.
 *   - Somebody who speaks in it may share it, whole or as chosen lines, for reading only, with an end date if they like,
 *     and stop it. Chosen lines are stored as their own text, so what was left out is not in the copy. A share is never
 *     part of the chat. /vault/shared lists what was shared with a person, with or without the Knowledge app.
 *
 * OUTSIDE LINKS (ZKV_Ext_Links): /vault/l/<token>, no sign-in, for a set number of days (filter zkv_ext_link_days). Only
 * the token's hash is stored, and every request checks the link and its maker's right to share again.
 *
 * PRICE SOURCES. An administrator may mark a document as a price source; the chat then reads its price tables first
 * (ZKV_Bridge, ZKV_ZANA_Bridge). Uploading never marks one.
 *
 * EMAIL-IN (ZKV_Mailbox, ZKV_Email_Ingest). Staff forward an email to the mailbox the administrator set; every few minutes
 * it is read and filed. Replies to a direct message that arrive in the same mailbox are handed to Messages first.
 *
 * THE BUSINESS'S OWN WORDS come from its Identity Pack, knowledge.yml `documents` (ZKV_Pack): its categories, its product
 * names, its words for a price, and the categories a price source must be filed in. Without a pack there are none of them.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

/**
 * Safe response headers for serving a stored file, shared by both routes that serve one: X-Content-Type-Options: nosniff
 * always, and Content-Disposition: inline ONLY for the few types that are safe to show in the site's own origin (raster
 * images, PDF, plain text). Every other type, one that can carry a script above all (SVG, HTML, XML), is sent as an
 * attachment, so the browser downloads it instead of running it.
 */
if ( ! function_exists( 'zkv_safe_disposition' ) ) {
	function zkv_safe_disposition( string $mime ): string {
		$inline_ok = array(
			'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/tiff',
			'application/pdf', 'text/plain',
		);
		return in_array( strtolower( trim( $mime ) ), $inline_ok, true ) ? 'inline' : 'attachment';
	}
}
if ( ! function_exists( 'zkv_serve_file_headers' ) ) {
	function zkv_serve_file_headers( string $mime, string $name ): void {
		header( 'Content-Type: ' . $mime );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: ' . zkv_safe_disposition( $mime ) . '; filename="' . sanitize_file_name( $name ) . '"' );
	}
}

define( 'ZKV_VERSION', '1.10.1' );
define( 'ZKV_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZKV_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ZKV_NONCE', 'zkv_nonce' );
if ( ! defined( 'ZKV_MAX_UPLOAD_BYTES' ) ) {
	define( 'ZKV_MAX_UPLOAD_BYTES', 50 * 1024 * 1024 );   // the server's own php.ini limits apply too
}

// Where the files are. They are served ONLY through the signed-in /vault/{slug} route; the deny-all .htaccess and
// web.config written there are a second layer (see zkv_vault_protection_report()).
$zkv_upload_dir = wp_upload_dir();
// In uploads/zkv-vault, so a host's uploads backup includes them, under random 32-character names (ZKV_File_Names):
// a file can only be fetched by someone who already holds its name. ZKV_PRIVATE_DIR in wp-config.php can move the folder
// elsewhere. A web-server rule denying /wp-content/uploads/zkv-vault/ is still recommended on hosts that serve static
// files directly.
zdz_app_file( ZKV_PLUGIN_DIR . 'includes/class-zkv-file-names.php' );
define( 'ZKV_VAULT_DIR', ZKV_File_Names::vault_dir() );
ZKV_File_Names::boot();
define( 'ZKV_VAULT_URL', $zkv_upload_dir['baseurl'] . '/zkv-vault' ); // Reference only, NOT for serving

/**
 * The page people sign in on: WordPress's own wp_login_url(), which the theme points at the business's sign-in page. The
 * filter `zkv_login_url` has the last word.
 *
 * @param string $redirect Where to go after signing in ('' for nowhere in particular).
 * @return string
 */
function zkv_login_url( $redirect = '' ) {
	$url = wp_login_url( $redirect );
	/**
	 * The address people sign in on, for the Knowledge app.
	 */
	return (string) apply_filters( 'zkv_login_url', $url, $redirect );
}

/**
 * Words that say a question is about a price: these, and the business's own (its price words and its product names).
 * A question with one of them reads the price sources first (ZKV_ZANA_Bridge::get_context()). Filter
 * `zkv_pricing_keywords`.
 *
 * @return string[] lower case
 */
function zkv_pricing_keywords() {
	$base  = array( 'price', 'pricing', 'cost', 'charge', 'how much', 'msrp', 'retail', 'quote', 'rate', 'fee' );
	$words = array_merge( $base, class_exists( 'ZKV_Pack' ) ? ZKV_Pack::words( 'price_words' ) : array(), zkv_product_keywords() );
	$words = apply_filters( 'zkv_pricing_keywords', array_values( array_unique( $words ) ) );
	return array_values( array_filter( array_map( 'strtolower', array_map( 'strval', is_array( $words ) ? $words : array() ) ) ) );
}

/**
 * The business's own product and brand names, in lower case: none until its Identity Pack (knowledge.yml
 * documents.product_words) or the filter `zkv_product_keywords` gives them. They find the pages of a price source that
 * name a product.
 *
 * @return string[]
 */
function zkv_product_keywords() {
	$custom = get_option( 'zkv_product_keywords', array() );
	if ( ! is_array( $custom ) ) {
		$custom = array_filter( array_map( 'trim', explode( ',', (string) $custom ) ) );
	}
	$custom = apply_filters( 'zkv_product_keywords', $custom );
	$custom = is_array( $custom ) ? array_map( 'strtolower', array_map( 'strval', $custom ) ) : array();
	return array_values( array_unique( array_filter( $custom ) ) );
}

/** The paper a scan is laid out on, 'letter' or 'a4': the Business Profile's paper size, which follows the country until one is chosen. */
function zkv_paper(): string {
	return class_exists( 'ZDZ_Business_Profile_Paper' ) ? ZDZ_Business_Profile_Paper::size() : 'letter';
}

/**
 * Who the document questions to the Ai are asked for, from the Business Profile: "Example Co, a garden care business",
 * or "the business" while the profile is empty.
 *
 * @return string
 */
function zkv_business_descriptor() {
	if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
		return 'the business';
	}
	$name     = trim( (string) ZDZ_Business_Profile::name() );
	$industry = trim( (string) ZDZ_Business_Profile::get( 'identity.industry', '' ) );
	if ( '' === $name ) {
		return $industry !== '' ? 'a ' . $industry . ' business' : 'the business';
	}
	return $industry !== '' ? $name . ', a ' . $industry . ' business' : $name;
}

/**
 * May this person use the Knowledge app?
 */
function zkv_user_has_access( $user_id = null ) {
	$uid = ( $user_id && (int) $user_id > 0 ) ? (int) $user_id : get_current_user_id();
	if ( ! $uid ) { return false; }
	// The platform's own answer: does this account hold the app? The capability test below is for a theme without it.
	if ( is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) ) {
		return ZDZ_Plugin_API::user_can_access_app( $uid, 'knowledge-vault' );
	}
	return user_can( $uid, 'manage_options' ) || user_can( $uid, 'zdz_access_app' );
}

/**
 * The address of a document: {home_url}/vault/{slug}. The route asks for a sign-in and the right to open it.
 *
 * @param int    $document_id
 * @param string $slug Optional — if known, avoids a DB lookup.
 * @return string Pretty vault URL
 */
function zkv_secure_url( $document_id, $slug = '' ) {
	if ( empty( $slug ) ) {
		global $wpdb;
		$slug = $wpdb->get_var( $wpdb->prepare(
			"SELECT slug FROM {$wpdb->prefix}zkv_documents WHERE id = %d",
			(int) $document_id
		) );
	}
	if ( empty( $slug ) ) {
		$slug = 'doc-' . (int) $document_id;
	}
	return home_url( '/vault/' . $slug );
}

/**
 * Generate a unique slug for a vault document.
 * Uses the Ai-generated title, falls back to filename.
 * Appends doc ID if there's a collision.
 */
function zkv_generate_slug( $title, $document_id ) {
	$slug = sanitize_title( $title );
	if ( empty( $slug ) ) {
		$slug = 'document-' . $document_id;
	}
	// Truncate to reasonable length.
	if ( strlen( $slug ) > 80 ) {
		$slug = substr( $slug, 0, 80 );
		$slug = preg_replace( '/-[^-]*$/', '', $slug ); // Clean partial word
	}
	// Check uniqueness.
	global $wpdb;
	$exists = $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM {$wpdb->prefix}zkv_documents WHERE slug = %s AND id != %d",
		$slug, (int) $document_id
	) );
	if ( $exists ) {
		$slug .= '-' . $document_id;
	}
	return $slug;
}

/**
 * Add a FULLTEXT index where the table has none by that name. Activation runs again on every update, and asking for an
 * index that is there is an error. A server that cannot make one says so quietly.
 */
function zkv_ensure_fulltext( string $table, string $name, string $column ): void {
	global $wpdb;
	if ( $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $name ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix plus a fixed name
		return;
	}
	$quiet = $wpdb->suppress_errors( true );
	$wpdb->query( "ALTER TABLE {$table} ADD FULLTEXT {$name} ({$column})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed names of this app's own table, index and column
	$wpdb->suppress_errors( $quiet );
}

// ── Activation ─────────────────────────────────────────────────────
register_activation_hook( __FILE__, 'zkv_activate' );

function zkv_activate() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();

	$t_docs = $wpdb->prefix . 'zkv_documents';
	dbDelta( "CREATE TABLE {$t_docs} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
		uploaded_by bigint(20) unsigned NOT NULL,
		slug varchar(200) NOT NULL DEFAULT '',
		title varchar(500) NOT NULL,
		original_name varchar(255) NOT NULL,
		mime_type varchar(100) NOT NULL,
		file_size bigint(20) unsigned NOT NULL DEFAULT 0,
		file_url varchar(2048) NOT NULL DEFAULT '',
		file_hash varchar(64) DEFAULT NULL,
		source_type varchar(20) NOT NULL DEFAULT 'upload',
		description text DEFAULT NULL,
		user_context text DEFAULT NULL,
		category_id bigint(20) unsigned DEFAULT NULL,
		status varchar(20) NOT NULL DEFAULT 'pending',
		processing_error text DEFAULT NULL,
		visibility varchar(100) NOT NULL DEFAULT 'all_employees',
		is_private tinyint(1) NOT NULL DEFAULT 0,
		title_locked tinyint(1) NOT NULL DEFAULT 0,
		category_locked tinyint(1) NOT NULL DEFAULT 0,
		is_pricing_authority tinyint(1) NOT NULL DEFAULT 0,
		transcript_status varchar(24) NOT NULL DEFAULT '',
		letter varchar(40) NOT NULL DEFAULT '',
		version int(10) unsigned NOT NULL DEFAULT 1,
		retry_count int(10) unsigned NOT NULL DEFAULT 0,
		indexed_at datetime DEFAULT NULL,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY idx_status (status),
		KEY idx_uploaded_by (uploaded_by),
		KEY idx_category (category_id),
		KEY idx_created (created_at),
		KEY idx_slug (slug),
		KEY idx_private (is_private),
		KEY idx_visibility (visibility),
		KEY idx_pricing_authority (is_pricing_authority),
		KEY idx_transcript_status (transcript_status),
		KEY idx_letter (letter)
	) {$charset};" );

	$t_idx = $wpdb->prefix . 'zkv_index';
	dbDelta( "CREATE TABLE {$t_idx} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		document_id bigint(20) unsigned NOT NULL,
		version int(10) unsigned NOT NULL DEFAULT 1,
		is_current tinyint(1) NOT NULL DEFAULT 1,
		summary_json longtext NOT NULL,
		synopsis text NOT NULL,
		key_entities text NOT NULL,
		key_facts text NOT NULL,
		document_type varchar(50) NOT NULL DEFAULT 'general',
		tags varchar(500) DEFAULT NULL,
		search_text text NOT NULL,
		tokens_used int(10) unsigned DEFAULT 0,
		model_used varchar(50) DEFAULT NULL,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY idx_document (document_id),
		KEY idx_current (is_current),
		KEY idx_doc_type (document_type)
	) {$charset};" );

	// FULLTEXT separately: dbDelta doesn't handle it.
	zkv_ensure_fulltext( $t_idx, 'idx_search', 'search_text' );

	// The whole text of a document in searchable pieces, so that search reaches its words and not only the Ai's summary:
	// a price, a dimension, a part number.
	$t_chunks = $wpdb->prefix . 'zkv_chunks';
	dbDelta( "CREATE TABLE {$t_chunks} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		document_id bigint(20) unsigned NOT NULL,
		chunk_index int(10) unsigned NOT NULL DEFAULT 0,
		chunk_text mediumtext NOT NULL,
		search_text mediumtext NOT NULL,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY idx_document (document_id),
		KEY idx_chunk_order (document_id, chunk_index)
	) {$charset};" );

	zkv_ensure_fulltext( $t_chunks, 'idx_chunk_search', 'search_text' );

	$t_cats = $wpdb->prefix . 'zkv_categories';
	dbDelta( "CREATE TABLE {$t_cats} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		slug varchar(100) NOT NULL,
		label varchar(200) NOT NULL,
		description text DEFAULT NULL,
		sort_order int(11) NOT NULL DEFAULT 100,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		UNIQUE KEY idx_slug (slug)
	) {$charset};" );

	// Private transcripts.
	// zkv_doc_parties: who speaks in it, one row per document and person, by account id and never by name. The access rule
	// asks only whether the row exists; speaker_label and match_method are for the screen and the log.
	$t_parties = $wpdb->prefix . 'zkv_doc_parties';
	dbDelta( "CREATE TABLE {$t_parties} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		document_id bigint(20) unsigned NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		speaker_label varchar(190) NOT NULL DEFAULT '',
		match_method varchar(24) NOT NULL DEFAULT '',
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		UNIQUE KEY uniq_doc_user (document_id, user_id),
		KEY idx_user (user_id),
		KEY idx_document (document_id)
	) {$charset};" );

	// zkv_doc_shares: what a speaker shared, for reading only. scope 'whole': the person may open the document. scope
	// 'excerpt': they are sent ONLY the excerpt_text stored on this row; the document itself is never read for them.
	// Active means not revoked and not past expires_at, checked on every read. The chat never looks here, and somebody a
	// document was shared with cannot share it on (only a speaker can).
	$t_shares = $wpdb->prefix . 'zkv_doc_shares';
	dbDelta( "CREATE TABLE {$t_shares} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		document_id bigint(20) unsigned NOT NULL,
		shared_by bigint(20) unsigned NOT NULL,
		shared_with bigint(20) unsigned NOT NULL,
		scope varchar(12) NOT NULL DEFAULT 'whole',
		excerpt_mode varchar(10) NOT NULL DEFAULT '',
		excerpt_text mediumtext,
		span_map longtext,
		expires_at datetime DEFAULT NULL,
		revoked_at datetime DEFAULT NULL,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY idx_shared_with (shared_with),
		KEY idx_document (document_id),
		KEY idx_live (shared_with, document_id)
	) {$charset};" );
	// excerpt_text has no FULLTEXT index and is never searched or given to the chat: it is shown to its reader only.

	// zkv_transcript_lines: the transcript line by line, made once when it is filed. Lines are what an excerpt is chosen
	// from and what the queue shows around a label (the pieces in zkv_chunks overlap, so they cannot be chosen). Never
	// searched: no FULLTEXT index.
	$t_lines = $wpdb->prefix . 'zkv_transcript_lines';
	dbDelta( "CREATE TABLE {$t_lines} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		document_id bigint(20) unsigned NOT NULL,
		line_no int(10) unsigned NOT NULL DEFAULT 0,
		speaker varchar(190) NOT NULL DEFAULT '',
		line_text text,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		UNIQUE KEY uniq_doc_line (document_id, line_no),
		KEY idx_document (document_id)
	) {$charset};" );

	// Outside links (ZKV_Ext_Links) - token hash only.
	if ( class_exists( 'ZKV_Ext_Links' ) || file_exists( ZKV_PLUGIN_DIR . 'includes/class-zkv-ext-links.php' ) ) {
		zdz_app_file( ZKV_PLUGIN_DIR . 'includes/class-zkv-ext-links.php' );
		dbDelta( ZKV_Ext_Links::schema( $charset ) );
	}

	$t_log = $wpdb->prefix . 'zkv_access_log';
	dbDelta( "CREATE TABLE {$t_log} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		user_id bigint(20) unsigned NOT NULL,
		action varchar(30) NOT NULL,
		document_id bigint(20) unsigned DEFAULT NULL,
		search_query varchar(500) DEFAULT NULL,
		results_count int(10) unsigned DEFAULT NULL,
		context varchar(50) DEFAULT NULL,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY idx_user (user_id),
		KEY idx_created (created_at)
	) {$charset};" );


	// ── Create secure vault storage directory ──
	// The /vault/{slug} route is what guards a file; the rules written here are a second layer.
	zkv_create_secure_vault_dir();

	// Flag for rewrite rules flush on next init (can't flush during activation).
	set_transient( 'zkv_flush_rewrite', '1', 60 );

	update_option( 'zkv_db_version', ZKV_VERSION );
}

/**
 * Create the folder for the files and write the web-server rules that deny it: .htaccess (Apache), web.config (IIS), and
 * an index.php and index.html against directory listings. A server that reads none of them (nginx) is covered by the
 * /vault/{slug} route and the files' random names; zkv_vault_protection_report() says when a rule is missing. Runs on
 * every activation and upgrade, so deleted files come back.
 */
function zkv_create_secure_vault_dir() {
	$dir = ZKV_VAULT_DIR;

	if ( ! file_exists( $dir ) ) {
		wp_mkdir_p( $dir );
	}

	// Apache — deny ALL direct access.
	$htaccess_content = "# Zorderz Knowledge — DENY ALL DIRECT ACCESS\n"
		. "# Files are served through the authenticated route only.\n"
		. "# DO NOT REMOVE THIS FILE.\n\n"
		. "Order deny,allow\nDeny from all\n\n"
		. "# Also block via Apache 2.4+ syntax\n"
		. "<IfModule mod_authz_core.c>\n"
		. "  Require all denied\n"
		. "</IfModule>\n";
	file_put_contents( $dir . '/.htaccess', $htaccess_content );

	// IIS — deny ALL direct access.
	$webconfig_content = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
		. "<configuration>\n  <system.webServer>\n    <authorization>\n"
		. "      <deny users=\"*\" />\n    </authorization>\n"
		. "  </system.webServer>\n</configuration>\n";
	file_put_contents( $dir . '/web.config', $webconfig_content );

	// Prevent directory listing.
	$index_php_path = $dir . '/index.php';
	if ( ! file_exists( $index_php_path ) ) {
		file_put_contents( $index_php_path, "<?php\n// Silence is golden.\n" );
	}
	$index_html_path = $dir . '/index.html';
	if ( ! file_exists( $index_html_path ) ) {
		file_put_contents( $index_html_path, '' );
	}
}

/**
 * How well the files are guarded on this server: the route always guards them; this says whether the web server also
 * honours the deny rule, and warns when that rule should be there and is not.
 *
 * @return array{route_auth:bool,htaccess_present:bool,file_rule_effective:bool,server:string,warn:bool,message:string}
 */
function zkv_vault_protection_report() {
	$server   = isset( $_SERVER['SERVER_SOFTWARE'] ) ? (string) $_SERVER['SERVER_SOFTWARE'] : '';
	$is_apache = ( stripos( $server, 'apache' ) !== false ) || ( stripos( $server, 'litespeed' ) !== false );
	$is_iis    = ( stripos( $server, 'microsoft-iis' ) !== false );
	$htaccess_present = file_exists( ZKV_VAULT_DIR . '/.htaccess' );

	// The deny rule works only where the server reads .htaccess (Apache, LiteSpeed) or web.config (IIS).
	$file_rule_effective = $is_apache || $is_iis;

	// Without it the route and the random names still guard every file, so that alone is no warning.
	$report = array(
		'route_auth'          => true, // always — the serve handler enforces it
		'htaccess_present'    => $htaccess_present,
		'file_rule_effective' => $file_rule_effective,
		'server'              => $server,
		'warn'                => false,
		'message'             => '',
	);

	if ( $file_rule_effective && ! $htaccess_present ) {
		$report['warn']    = true;
		$report['message'] = __( 'Knowledge vault: the deny-all .htaccess is missing from the uploads/zkv-vault/ directory. Deactivate and reactivate the app, or ensure the directory is writable, to restore the file-level deny. The authenticated route and unguessable storage paths still protect files.', 'zorderz' );
	}

	return $report;
}

/**
 * Tell administrators when the deny rule is missing and there is something to do about it.
 */
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! defined( 'ZKV_VAULT_DIR' ) ) {
		return;
	}
	$report = zkv_vault_protection_report();
	if ( empty( $report['warn'] ) || empty( $report['message'] ) ) {
		return;
	}
	printf(
		'<div class="notice notice-warning"><p><strong>Zorderz Knowledge:</strong> %s</p></div>',
		esc_html( $report['message'] )
	);
} );

// ── Deactivation ───────────────────────────────────────────────────
register_deactivation_hook( __FILE__, 'zkv_deactivate' );

function zkv_deactivate() {
	// Don't drop tables — prevent accidental data loss.
	// Stop the email-in poll (rescheduled automatically on reactivation).
	wp_clear_scheduled_hook( 'zkv_mail_poll_event' );
	wp_clear_scheduled_hook( 'zkv_private_sweep' );
}

// ── DB Upgrade ─────────────────────────────────────────────────────
add_action( 'plugins_loaded', 'zkv_maybe_upgrade', 5 );

/**
 * Is the schema there and whole? Runs on every load, whatever version is stored: a column can be missing although the
 * version is current (a database copied from another site), and a query that fails on it would take the page down. It is
 * cheap on a healthy site (a short-lived transient and one SHOW COLUMNS) and only adds what is missing; it never writes
 * a row.
 */
function zkv_ensure_schema() {
	global $wpdb;
	$docs = $wpdb->prefix . 'zkv_documents';

	// Fast path: recently verified and the sentinel column is still present.
	if ( get_transient( 'zkv_schema_ok' ) ) {
		$sentinel = static function () use ( $wpdb, $docs ) {
			return ! empty( $wpdb->get_results( "SHOW COLUMNS FROM {$docs} LIKE 'letter'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a fixed literal; no input.
		};
		if ( function_exists( 'zdz_tables_seen' ) ? zdz_tables_seen( 'knowledge', ZKV_VERSION, $sentinel ) : $sentinel() ) {
			return;
		}
		delete_transient( 'zkv_schema_ok' ); // a column is missing: look at all of them
	}

	// The whole table is missing: make every table.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $docs ) ) !== $docs ) {
		zkv_activate();
		set_transient( 'zkv_schema_ok', 1, HOUR_IN_SECONDS );
		return;
	}

	// Add the columns that are missing. transcript_status is where a transcript stands ('' for none, 'suggested', 'detected',
	// 'pending_confirm', 'active', 'latent', 'not_transcript'); whether a document IS one is visibility='transcript_private'.
	$columns = array(
		'is_pricing_authority' => 'ADD COLUMN is_pricing_authority TINYINT(1) NOT NULL DEFAULT 0 AFTER visibility',
		'transcript_status'    => "ADD COLUMN transcript_status VARCHAR(24) NOT NULL DEFAULT '' AFTER visibility",
		// A person's title and category are theirs: the index leaves a locked one alone.
		// Existing rows stay unlocked (nobody's choice is on record for them).
		'title_locked'         => 'ADD COLUMN title_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER visibility',
		'category_locked'      => 'ADD COLUMN category_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER visibility',
		// A Private document (ZKV_Private) is never sent to an Ai service and its file is
		// stored encrypted. Every existing document starts ordinary (0).
		'is_private'           => 'ADD COLUMN is_private TINYINT(1) NOT NULL DEFAULT 0 AFTER visibility',
		// Which email made a document, and as which of its files (ZKV_Email_Ingest::made_before()). No mark of its content.
		'letter'               => "ADD COLUMN letter VARCHAR(40) NOT NULL DEFAULT '' AFTER visibility",
	);
	foreach ( $columns as $col => $add_sql ) {
		if ( empty( $wpdb->get_results( "SHOW COLUMNS FROM {$docs} LIKE '{$col}'" ) ) ) {
			$wpdb->query( "ALTER TABLE {$docs} {$add_sql}" );
		}
	}

	// Ensure supporting indexes exist.
	$indexes = array(
		'idx_pricing_authority' => 'ADD KEY idx_pricing_authority (is_pricing_authority)',
		'idx_transcript_status' => 'ADD KEY idx_transcript_status (transcript_status)',
		'idx_visibility'        => 'ADD KEY idx_visibility (visibility)',
		'idx_private'           => 'ADD KEY idx_private (is_private)',
		'idx_letter'            => 'ADD KEY idx_letter (letter)',
	);
	foreach ( $indexes as $idx => $add_sql ) {
		if ( empty( $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$docs} WHERE Key_name = %s", $idx ) ) ) ) {
			$wpdb->query( "ALTER TABLE {$docs} {$add_sql}" );
		}
	}

	set_transient( 'zkv_schema_ok', 1, HOUR_IN_SECONDS );
}

function zkv_maybe_upgrade() {
	$db_ver = get_option( 'zkv_db_version', '0' );
	$needs  = version_compare( $db_ver, ZKV_VERSION, '<' );

	if ( $needs ) {
		zkv_activate();
	}

	// Whatever version is stored (see zkv_ensure_schema).
	zkv_ensure_schema();

	if ( $needs ) {
		// The /vault/l/<token> route needs the rewrite rules flushed (replacing the files never runs activation), and the
		// chat's cached lists may name documents that are Private now: drop them once.
		if ( version_compare( $db_ver, '1.8.0', '<' ) ) {
			set_transient( 'zkv_flush_rewrite', '1', 60 );
			if ( class_exists( 'ZKV_ZANA_Bridge' ) && method_exists( 'ZKV_ZANA_Bridge', 'invalidate_cache' ) ) {
				ZKV_ZANA_Bridge::invalidate_cache();
			}
			if ( class_exists( 'ZKV_Bridge' ) && method_exists( 'ZKV_Bridge', 'invalidate_cache' ) ) {
				ZKV_Bridge::invalidate_cache();
			}
		}
		update_option( 'zkv_db_version', ZKV_VERSION );
	}
}

// ── Load all class files ───────────────────────────────────────────
add_action( 'plugins_loaded', 'zkv_load_includes' );

function zkv_load_includes() {
	$dir = ZKV_PLUGIN_DIR . 'includes/';
	foreach ( glob( $dir . '*.php' ) as $file ) {
		zdz_app_file( $file );
	}
	if ( class_exists( 'ZKV_Categories' ) ) { ZKV_Categories::boot(); }
	if ( class_exists( 'ZKV_Files' ) ) { ZKV_Files::boot(); } // the access check other apps ask through
	if ( class_exists( 'ZKV_Ext_Links' ) ) { add_filter( 'zdz_privacy_view_secret_links', array( 'ZKV_Ext_Links', 'secret_links' ) ); }
}

// The business's own categories and words, from its Identity Pack (knowledge.yml documents).
add_filter( 'zdz_identity_pack_consumers', array( 'ZKV_Pack', 'register' ) );

// Hourly: finish a "make Private" that a request did not, remove the upload form's abandoned files, and begin a reading
// again that the server cut off.
add_action( 'zkv_private_sweep', function () {
	if ( class_exists( 'ZKV_Private' ) ) { ZKV_Private::sweep(); }
	if ( class_exists( 'ZKV_Indexer' ) ) { ZKV_Indexer::sweep(); }
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'zkv_private_sweep' ) ) { wp_schedule_event( time() + 300, 'hourly', 'zkv_private_sweep' ); }
} );

// Outside links, at priority 1: before the theme's sign-in gate (10) and the /vault/{slug} handler.
add_action( 'template_redirect', function () {
	if ( class_exists( 'ZKV_Ext_Links' ) ) { ZKV_Ext_Links::maybe_serve(); }
}, 1 );

// What says how far this server is, and not what the business knows, never travels in a Company Data file: the record of
// the files' new names (paths on THIS server) and the notes the hourly sweep works from. The wrapped Private key does
// travel: it opens nothing without this site's secret keys or the recovery code, and the recovery code needs it.
add_filter( 'zdz_export_non_portable_option_patterns', function ( $patterns ) {
	$patterns   = is_array( $patterns ) ? $patterns : array();
	$patterns[] = '/^zkv_(pend|tmpf|parts)_/';
	$patterns[] = '/^zkv_rename_/';
	$patterns[] = '/^zkv_renamed_paths$/';
	$patterns[] = '/^zkv_names_done$/';
	return $patterns;
} );

// The Model Registry slot this app's Ai calls resolve through (ZKV_Dashboard::get_ai_model).
add_filter( 'zdz_model_slots', function ( $slots ) {
	if ( is_array( $slots ) && ! isset( $slots['knowledge'] ) ) {
		$slots['knowledge'] = array( 'tier' => 'frontier', 'purpose' => 'reads, titles and indexes knowledge documents' );
	}
	return $slots;
} );

// ── Reading a new document (WP-Cron) ───────────────────────────────
// Scheduled for each document by whatever filed it.
add_action( 'zkv_process_pending_doc', 'zkv_cron_process_document' );

function zkv_cron_process_document( $document_id ) {
	if ( class_exists( 'ZKV_Indexer' ) ) {
		ZKV_Indexer::job( (int) $document_id );
	}
}


// ── REST API ───────────────────────────────────────────────────────
add_action( 'rest_api_init', function () {
	if ( class_exists( 'ZKV_Rest' ) ) {
		ZKV_Rest::register_routes();
	}
} );

// ── The chat ───────────────────────────────────────────────────────
// The chat gathers what each question may draw on through the filter `zdz_analytics_data_context`. This adds the list of
// documents and what they say about THIS question (ZKV_ZANA_Bridge), both already limited to what this person may read.
// It is handed back as material: `verified_figures` is not touched, so a number the answer repeats from a document is
// still checked like any other.
add_filter(
	'zdz_analytics_data_context',
	function ( $data, $message, $user_id, $context ) {
		if ( ! class_exists( 'ZKV_ZANA_Bridge' ) ) {
			return $data;
		}
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		$uid = (int) $user_id;

		$parts = array();

		// The documents there are, by title.
		$inventory = ZKV_ZANA_Bridge::get_inventory( $uid );
		if ( is_string( $inventory ) && '' !== trim( $inventory ) ) {
			$parts[] = $inventory;
		}

		// What they say about this question.
		$matched = ZKV_ZANA_Bridge::get_context( (string) $message, 8, $uid );
		if ( is_string( $matched ) && '' !== trim( $matched ) ) {
			$parts[] = $matched;
		}

		if ( ! empty( $parts ) ) {
			$vault_text   = implode( "\n", $parts );
			$existing     = isset( $data['text'] ) ? (string) $data['text'] : '';
			$data['text'] = ( '' !== $existing ) ? $existing . "\n\n" . $vault_text : $vault_text;
		}

		return $data;
	},
	10,
	4
);

// ── File types ─────────────────────────────────────────────────────
// WordPress refuses types it does not know. These are text; whoever may upload may upload them.
add_filter( 'upload_mimes', function ( $mimes ) {
	// Markdown.
	$mimes['md']   = 'text/markdown';
	// Transcript & caption formats.
	$mimes['srt']  = 'application/x-subrip';
	$mimes['vtt']  = 'text/vtt';
	$mimes['itt']  = 'application/xml';
	$mimes['sbv']  = 'text/plain';
	$mimes['ass']  = 'text/plain';
	$mimes['ssa']  = 'text/plain';
	$mimes['sub']  = 'text/plain';
	$mimes['lrc']  = 'text/plain';
	return $mimes;
} );

// WordPress compares a file's name with what PHP makes of its bytes, and PHP reads .md and the caption formats as plain
// text: say which type the name means, so the upload is not refused for the difference.
add_filter( 'wp_check_filetype_and_ext', function ( $data, $file, $filename, $mimes ) {
	$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	$override_exts = array(
		'md'  => 'text/markdown',
		'srt' => 'application/x-subrip',
		'vtt' => 'text/vtt',
		'itt' => 'application/xml',
		'sbv' => 'text/plain',
		'ass' => 'text/plain',
		'ssa' => 'text/plain',
		'sub' => 'text/plain',
		'lrc' => 'text/plain',
	);
	if ( isset( $override_exts[ $ext ] ) ) {
		$data['ext']             = $ext;
		$data['type']            = $override_exts[ $ext ];
		$data['proper_filename'] = false;
	}
	return $data;
}, 10, 4 );

// ── How big a file may be ──────────────────────────────────────────
// WordPress's own limit is raised to ZKV_MAX_UPLOAD_BYTES (50 MB) for this app's uploads only. The server's php.ini has
// to allow it too (upload_max_filesize, and post_max_size a little above it).
add_filter( 'upload_size_limit', function ( $size ) {
	if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
		$action = $_REQUEST['action'] ?? '';
		if ( in_array( $action, array( 'zkv_preanalyze', 'zkv_upload_document', 'zkv_upload_from_chat' ), true ) ) {
			return max( $size, ZKV_MAX_UPLOAD_BYTES );
		}
	}
	return $size;
} );

// ── Admin Page ────────────────────────────────────────────────────
add_action( 'admin_menu', function () {
	add_menu_page(
		__( 'Knowledge Vault', 'zorderz' ),
		__( 'Knowledge Vault', 'zorderz' ),
		'manage_options',
		'zkv-settings',
		'zkv_render_admin_page',
		'dashicons-book-alt',
		58
	);
} );

function zkv_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
	}

	// Handle form submission.
	if ( isset( $_POST['zkv_save_settings'] ) && wp_verify_nonce( $_POST['_wpnonce'], 'zkv_admin_settings' ) ) {
		$api_key = sanitize_text_field( wp_unslash( $_POST['zkv_api_key'] ?? '' ) );
		$model   = sanitize_text_field( wp_unslash( $_POST['zkv_ai_model'] ?? '' ) );
		if ( class_exists( 'ZKV_Dashboard' ) ) {
			$model = ZKV_Dashboard::approved_model( $model ); // only an approved model is stored
		}

		// Managed (or sent from a form that showed it managed): the row belongs to the Credentials screen.
		$poe_managed = class_exists( 'ZKV_Dashboard' ) && ( ZKV_Dashboard::poe_managed() || ZKV_Dashboard::managed_posted( 'poe' ) );
		if ( ! $poe_managed && ! empty( $api_key ) ) {
			if ( class_exists( 'ZKV_Dashboard' ) ) {
				$encrypted = ZKV_Dashboard::encrypt_key( $api_key );
				update_option( 'zkv_poe_api_key', $encrypted ?: $api_key );
			} else {
				update_option( 'zkv_poe_api_key', $api_key );
			}
		}
		update_option( 'zkv_ai_model', $model );
		$link_days = absint( $_POST['zkv_link_days'] ?? 0 );
		if ( $link_days >= 1 && $link_days <= ZKV_Ext_Links::MOST ) { // anything else leaves it as it is
			update_option( ZKV_Ext_Links::OPTION, $link_days );
		}
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'zorderz' ) . '</p></div>';
	}

	// Email-In (Microsoft 365) settings: Save / Save & Test / Check now.
	// All three buttons save the posted fields first (secret blank = keep existing).
	if ( class_exists( 'ZKV_Mailbox' )
		&& ( isset( $_POST['zkv_mail_save'] ) || isset( $_POST['zkv_mail_test'] ) || isset( $_POST['zkv_mail_poll_now'] ) )
		&& wp_verify_nonce( $_POST['_wpnonce'] ?? '', 'zkv_mail_settings' ) ) {

		// While the mail-in app is managed on Zorderz → Credentials (or the form said so), its directory id, client id,
		// and secret are that screen's: update_config() keeps the stored values and the secret is not written.
		$mail_app_locked = class_exists( 'ZKV_Dashboard' ) && ZKV_Dashboard::mail_app_locked();
		$mail_patch = array(
			'mailbox'   => sanitize_email( $_POST['zkv_mail_mailbox'] ?? '' ),
			'enabled'   => ! empty( $_POST['zkv_mail_enabled'] ),
		);
		if ( ! $mail_app_locked ) {
			$mail_patch['tenant_id'] = sanitize_text_field( wp_unslash( $_POST['zkv_mail_tenant'] ?? '' ) );
			$mail_patch['client_id'] = sanitize_text_field( wp_unslash( $_POST['zkv_mail_client'] ?? '' ) );
		}
		ZKV_Mailbox::update_config( $mail_patch );
		$posted_secret = trim( (string) wp_unslash( $_POST['zkv_mail_secret'] ?? '' ) );
		if ( ! $mail_app_locked && '' !== $posted_secret ) {
			ZKV_Mailbox::set_secret( $posted_secret );
		}
		ZKV_Mailbox::maybe_schedule();
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Email-in settings saved.', 'zorderz' ) . '</p></div>';

		if ( isset( $_POST['zkv_mail_test'] ) ) {
			$t = ZKV_Mailbox::test_connection();
			echo '<div class="notice notice-' . ( $t['ok'] ? 'success' : 'error' ) . '"><p>' . esc_html( $t['message'] ) . '</p></div>';
		}
		if ( isset( $_POST['zkv_mail_poll_now'] ) ) {
			$p = ZKV_Mailbox::poll( true );
			if ( ! empty( $p['ran'] ) ) {
				/* translators: %s: what the look came to */
				$msg = sprintf( __( 'Checked the mailbox. %s', 'zorderz' ), $p['note'] );
				if ( ! empty( $p['errors'] ) ) { $msg .= ' ' . __( 'Errors:', 'zorderz' ) . ' ' . implode( ' · ', array_slice( $p['errors'], 0, 3 ) ); }
				echo '<div class="notice notice-' . ( $p['failed'] > 0 ? 'warning' : 'success' ) . '"><p>' . esc_html( $msg ) . '</p></div>';
			} else {
				echo '<div class="notice notice-error"><p>' . esc_html( __( 'Could not check the mailbox:', 'zorderz' ) . ' ' . implode( ' · ', $p['errors'] ) ) . '</p></div>';
			}
		}
	}

	// The older emails in that mailbox: file them, or leave them there.
	if ( class_exists( 'ZKV_Mailbox' )
		&& ( isset( $_POST['zkv_mail_older_file'] ) || isset( $_POST['zkv_mail_older_leave'] ) )
		&& current_user_can( 'manage_options' ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'zkv_mail_older' ) ) {
		ZKV_Mailbox::answer_older( isset( $_POST['zkv_mail_older_file'] ) );
		echo '<div class="notice notice-success"><p>' . esc_html( isset( $_POST['zkv_mail_older_file'] )
			? __( 'The older emails are filed now, ten at each check, after the new ones.', 'zorderz' )
			: __( 'The older emails stay in the mailbox as they are.', 'zorderz' ) ) . '</p></div>';
	}

	// Get current settings.
	$current_key = '';
	$poe_set     = false;
	$poe_managed = class_exists( 'ZKV_Dashboard' ) && ZKV_Dashboard::poe_managed();
	if ( $poe_managed ) {
		$poe_set = '' !== (string) ZKV_Dashboard::get_poe_api_key(); // managed: no part of the key is shown
	} elseif ( class_exists( 'ZKV_Dashboard' ) ) {
		$k = ZKV_Dashboard::get_poe_api_key();
		if ( ! empty( $k ) ) { $current_key = substr( $k, 0, 8 ) . '...' . substr( $k, -4 ); }
	}
	$model         = (string) get_option( 'zkv_ai_model', '' );
	$model_used    = class_exists( 'ZKV_Dashboard' ) ? ZKV_Dashboard::get_ai_model() : '';
	$model_choices = class_exists( 'ZKV_Dashboard' ) ? ZKV_Dashboard::model_choices() : array();
	$has_own = ! empty( get_option( 'zkv_poe_api_key', '' ) );

	// Get document stats.
	global $wpdb;
	$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents" );
	$indexed  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE status = 'indexed'" );
	$pending  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE status IN ('pending','processing')" );
	$failed   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE status = 'failed'" );

	$docs = $wpdb->get_results(
		"SELECT d.*, c.label as category_label, u.display_name as uploader_name
		 FROM {$wpdb->prefix}zkv_documents d
		 LEFT JOIN {$wpdb->prefix}zkv_categories c ON d.category_id = c.id
		 LEFT JOIN {$wpdb->users} u ON d.uploaded_by = u.ID
		 ORDER BY d.created_at DESC LIMIT 50",
		ARRAY_A
	);

	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Knowledge Vault', 'zorderz' ); ?></h1>

		<div style="display:flex;flex-wrap:wrap;gap:12px 20px;margin:20px 0;">
			<div class="card" style="flex:1;min-width:8em;margin:0;padding:15px;"><h3 style="margin:0 0 5px;"><?php echo (int) $total; ?></h3><p style="margin:0;color:#50575e;"><?php esc_html_e( 'Total Documents', 'zorderz' ); ?></p></div>
			<div class="card" style="flex:1;min-width:8em;margin:0;padding:15px;"><h3 style="margin:0 0 5px;color:#047857;"><?php echo (int) $indexed; ?></h3><p style="margin:0;color:#50575e;"><?php esc_html_e( 'Indexed', 'zorderz' ); ?></p></div>
			<div class="card" style="flex:1;min-width:8em;margin:0;padding:15px;"><h3 style="margin:0 0 5px;color:#B45309;"><?php echo (int) $pending; ?></h3><p style="margin:0;color:#50575e;"><?php esc_html_e( 'Pending', 'zorderz' ); ?></p></div>
			<div class="card" style="flex:1;min-width:8em;margin:0;padding:15px;"><h3 style="margin:0 0 5px;color:#DC2626;"><?php echo (int) $failed; ?></h3><p style="margin:0;color:#50575e;"><?php esc_html_e( 'Not read', 'zorderz' ); ?></p></div>
		</div>

		<div class="card" style="max-width:600px;padding:20px;margin-bottom:20px;">
			<h2><?php esc_html_e( 'Ai Settings', 'zorderz' ); ?></h2>
			<p><?php echo class_exists( 'ZKV_Dashboard' ) ? esc_html( ZKV_Dashboard::ai_words() ) : ''; ?></p>
			<p class="description"><?php esc_html_e( 'Customer details are coded in a document\'s words. A photo and a scan go to the Ai as pictures, as they are. So do the pages of a PDF whose words this server cannot take out. Of a document kept Private nothing goes.', 'zorderz' ); ?></p>
			<form method="post">
				<?php wp_nonce_field( 'zkv_admin_settings' ); ?>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Poe API Key', 'zorderz' ); ?></th>
						<td>
							<?php if ( $poe_managed ) : // no key field, no part of the key ?>
							<input type="hidden" name="zdz_cred_managed[poe]" value="1">
							<p><?php echo ZKV_Dashboard::managed_note_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built ?></p>
							<p class="description"><?php echo esc_html( $poe_set ? __( 'Poe: configured', 'zorderz' ) : __( 'Poe: not set', 'zorderz' ) ); ?></p>
							<?php else : ?>
							<input type="password" name="zkv_api_key" class="regular-text" placeholder="sk-poe-..." autocomplete="new-password" />
							<p class="description">
								<?php if ( ! empty( $current_key ) ) : ?>
									<?php esc_html_e( 'Current:', 'zorderz' ); ?> <code><?php echo esc_html( $current_key ); ?></code>
									(<?php echo esc_html( ZKV_Dashboard::key_source() ); ?>)
								<?php else : ?>
									<?php esc_html_e( 'No API key configured. Get one at', 'zorderz' ); ?> <a href="https://poe.com/api/keys" target="_blank" rel="noopener">poe.com/api/keys</a>
								<?php endif; ?>
							</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Gateway model', 'zorderz' ); ?></th>
						<td>
							<?php if ( $model_choices ) : // the models the business offers (Model Registry roster) ?>
							<select name="zkv_ai_model">
								<option value="" <?php selected( $model, '' ); ?>><?php esc_html_e( 'Platform model', 'zorderz' ); ?></option>
								<?php foreach ( $model_choices as $handle => $label ) : ?>
								<option value="<?php echo esc_attr( $handle ); ?>" <?php selected( $model, $handle ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php else : // no roster: type the handle your gateway uses, or leave blank for the platform model ?>
							<input type="text" name="zkv_ai_model" class="regular-text" value="<?php echo esc_attr( $model ); ?>" placeholder="<?php esc_attr_e( 'Platform model', 'zorderz' ); ?>" />
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'In use:', 'zorderz' ); ?> <code><?php echo esc_html( '' !== $model_used ? $model_used : __( 'none configured', 'zorderz' ) ); ?></code></p>
						</td>
					</tr>
					<tr>
						<th><label for="zkv-link-days"><?php esc_html_e( 'A link to somebody outside lasts', 'zorderz' ); ?></label></th>
						<td>
							<input type="number" min="1" max="<?php echo (int) ZKV_Ext_Links::MOST; ?>" step="1" class="small-text" id="zkv-link-days" name="zkv_link_days" value="<?php echo (int) ZKV_Ext_Links::usual_days(); ?>" /> <?php esc_html_e( 'days', 'zorderz' ); ?>
							<p class="description"><?php esc_html_e( 'What "Share outside" offers first, 1 to 90. Links that are out keep the days they were given.', 'zorderz' ); ?></p>
						</td>
					</tr>
				</table>
				<p><button type="submit" name="zkv_save_settings" class="button button-primary"><?php esc_html_e( 'Save Settings', 'zorderz' ); ?></button></p>
			</form>
		</div>

		<?php if ( class_exists( 'ZKV_Mailbox' ) ) :
			$mail_cfg    = ZKV_Mailbox::get_config();
			$mail_status = ZKV_Mailbox::status();
			$mail_creds  = ZKV_Mailbox::effective_credentials();
			$mail_app_managed = class_exists( 'ZKV_Dashboard' ) && ZKV_Dashboard::cred_managed( 'ms_vault_mail' );
		?>
		<div class="card" style="max-width:600px;padding:20px;margin-bottom:20px;">
			<h2><?php esc_html_e( 'Email-In: Forward Mail to the Vault (Microsoft 365)', 'zorderz' ); ?></h2>
			<p class="description" style="margin-bottom:10px;">
				<?php
				/* translators: %s: the tag such a document gets */
				echo esc_html( sprintf( __( 'Staff forward an email to the address below and it is filed into the vault automatically: the Ai picks a category, tags it "%s", records who sent it, and replies with a confirmation link. Only emails from active staff accounts that may upload to Knowledge are accepted.', 'zorderz' ), class_exists( 'ZKV_Email_Ingest' ) ? ZKV_Email_Ingest::TAG_LABEL : 'Email Correspondence' ) );
				?>
				<?php echo wp_kses_post( __( 'Requires the Azure app permission <code>Mail.Read</code> (Application, admin-consented). That is enough: this site keeps its own list of the emails it has handled, whether somebody opened them or not. With <code>Mail.ReadWrite</code>, they are also marked as read and moved to the folders "Vault Processed", "Vault Rejected", and "Vault Failed".', 'zorderz' ) ); ?>
				<?php esc_html_e( 'What a program wrote, such as an out-of-office message, is put aside and never answered. A person whose email is not filed, or not all of it, is told why.', 'zorderz' ); ?>
				<?php esc_html_e( 'Photos in an email are filed like any other file, and the Ai looks at them. With [private] in the subject, everything in the email is kept Private; with [admin], only administrators see it.', 'zorderz' ); ?>
			</p>
			<p style="margin:0 0 10px;">
				<strong><?php esc_html_e( 'Status:', 'zorderz' ); ?></strong>
				<?php if ( $mail_status['enabled'] && $mail_status['configured'] && ! $mail_status['reading'] && '' !== (string) $mail_status['last_poll'] ) : ?>
					<span style="color:#B45309;font-weight:600;"><?php esc_html_e( 'Switched on, but not read within the last hour', 'zorderz' ); ?></span>. <?php esc_html_e( 'The last check says why, or this site\'s background jobs do not run.', 'zorderz' ); ?>
				<?php elseif ( $mail_status['enabled'] && $mail_status['configured'] ) : ?>
					<span style="color:#047857;font-weight:600;"><?php esc_html_e( 'Active', 'zorderz' ); ?></span>. <?php esc_html_e( 'The mailbox is read every 5 minutes.', 'zorderz' ); ?>
				<?php elseif ( $mail_status['configured'] ) : ?>
					<span style="color:#B45309;font-weight:600;"><?php esc_html_e( 'Configured but disabled', 'zorderz' ); ?></span>
				<?php else : ?>
					<span style="color:#DC2626;font-weight:600;"><?php esc_html_e( 'Not configured', 'zorderz' ); ?></span>
				<?php endif; ?>
				<?php if ( 'scheduler' === $mail_creds['source'] ) : ?>
					<br><em><?php echo wp_kses_post( __( 'Using the Scheduler\'s Microsoft connection: add <code>Mail.Read</code> to that same Azure app.', 'zorderz' ) ); ?></em>
				<?php endif; ?>
				<?php if ( ! empty( $mail_status['last_poll'] ) ) : ?>
					<br><?php esc_html_e( 'Last check:', 'zorderz' ); ?> <?php echo esc_html( $mail_status['last_poll'] ); ?> · <?php echo esc_html( $mail_status['last_result'] ); ?>
				<?php endif; ?>
				<?php if ( ! $mail_status['tidies'] ) : ?>
					<br><?php esc_html_e( 'The Azure app may read mail, but not mark or move it, so the emails stay in the Inbox as they are. Nothing is filed twice.', 'zorderz' ); ?>
				<?php endif; ?>
			</p>
			<?php
			$mail_day   = static function ( $t ) { return wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y', (int) $t ); };
			$mail_older = ZKV_Mailbox::older();
			if ( $mail_older['n'] > 0 ) : ?>
			<form method="post" id="zkv-mail-older" style="border-left:4px solid #B45309;background:#FFFBEB;color:#1F2937;padding:10px 14px;margin:0 0 12px;">
				<?php wp_nonce_field( 'zkv_mail_older' ); ?>
				<p style="margin:0 0 8px;"><strong><?php
					/* translators: %d: how many emails */
					echo esc_html( sprintf( _n( '%d older unread email from your team', '%d older unread emails from your team', $mail_older['n'], 'zorderz' ), $mail_older['n'] ) . ( $mail_older['more'] ? ' ' . __( '(and more, not counted yet)', 'zorderz' ) : '' ) ); ?></strong>
					<?php
					/* translators: 1 and 2: dates */
					echo esc_html( sprintf( __( '(%1$s to %2$s).', 'zorderz' ), $mail_day( $mail_older['first'] ), $mail_day( $mail_older['last'] ) ) . ' ' );
					echo esc_html( $mail_older['filing'] ? __( 'They are being filed, ten at each check, after the new ones.', 'zorderz' )
						: __( 'They came in before this site began to keep its list, so it asks first. Filed now, they go the way of any forwarded email, ten at each check, and their senders get the usual answer.', 'zorderz' ) ); ?></p>
				<?php if ( ! $mail_older['filing'] ) : ?><button type="submit" name="zkv_mail_older_file" value="1" class="button"><?php esc_html_e( 'File them', 'zorderz' ); ?></button><?php endif; ?>
				<button type="submit" name="zkv_mail_older_leave" value="1" class="button"><?php echo esc_html( $mail_older['filing'] ? __( 'Leave the rest', 'zorderz' ) : __( 'Leave them', 'zorderz' ) ); ?></button>
			</form>
			<?php elseif ( '' !== $mail_older['error'] ) : ?>
			<p class="description"><?php
				/* translators: %s: what Microsoft said */
				echo esc_html( sprintf( __( 'Older emails in the mailbox could not be counted yet: %s', 'zorderz' ), $mail_older['error'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( $mail_older['answers'] > 0 ) : ?>
			<p class="description"><?php
				/* translators: %d: how many */
				echo esc_html( sprintf( _n( '%d old answer to a direct message lies unread in the mailbox. It is not put into its conversation now: there it would stand as if written today.', '%d old answers to direct messages lie unread in the mailbox. They are not put into their conversations now: there they would stand as if written today.', $mail_older['answers'], 'zorderz' ), $mail_older['answers'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( $mail_status['troubles'] ) : ?>
			<div id="zkv-mail-troubles" style="margin:0 0 12px;"><strong><?php esc_html_e( 'Not taken in, or not all of it (the last five of thirty days)', 'zorderz' ); ?></strong>
				<ul style="margin:4px 0 0 18px;list-style:disc;">
				<?php foreach ( $mail_status['troubles'] as $mail_t ) : ?>
					<li><?php
						/* translators: 1: a day and time, 2: why */
						echo esc_html( sprintf( empty( $mail_t[1] ) ? __( 'An email received %1$s: %2$s', 'zorderz' ) : __( 'An answer to a direct message, received %1$s: %2$s', 'zorderz' ), $mail_day( $mail_t[2] ) . ' ' . wp_date( (string) get_option( 'time_format', 'g:i a' ), (int) $mail_t[2] ), (string) $mail_t[3] ) ); ?></li>
				<?php endforeach; ?>
				</ul>
			</div>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( 'zkv_mail_settings' ); ?>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Vault mailbox', 'zorderz' ); ?></th>
						<td>
							<input type="email" name="zkv_mail_mailbox" class="regular-text" placeholder="documents@example.com"
								value="<?php echo esc_attr( $mail_cfg['mailbox'] ); ?>" />
							<p class="description"><?php esc_html_e( 'The dedicated address staff forward to (a free shared mailbox works).', 'zorderz' ); ?></p>
						</td>
					</tr>
					<?php if ( $mail_app_managed ) : // managed elsewhere: no fields here ?>
					<tr>
						<th><?php esc_html_e( 'Microsoft 365 app', 'zorderz' ); ?></th>
						<td>
							<input type="hidden" name="zdz_cred_managed[ms_vault_mail]" value="1">
							<p><?php echo ZKV_Dashboard::managed_app_note_html(); // phpcs:ignore -- built with esc_url ?></p>
						</td>
					</tr>
					<?php else : ?>
					<tr>
						<th><?php esc_html_e( 'Directory (tenant) ID', 'zorderz' ); ?></th>
						<td><input type="text" name="zkv_mail_tenant" class="regular-text" value="<?php echo esc_attr( $mail_cfg['tenant_id'] ); ?>"
							placeholder="<?php echo 'scheduler' === $mail_creds['source'] ? esc_attr__( 'using Scheduler credentials', 'zorderz' ) : ''; ?>" /></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Application (client) ID', 'zorderz' ); ?></th>
						<td><input type="text" name="zkv_mail_client" class="regular-text" value="<?php echo esc_attr( $mail_cfg['client_id'] ); ?>"
							placeholder="<?php echo 'scheduler' === $mail_creds['source'] ? esc_attr__( 'using Scheduler credentials', 'zorderz' ) : ''; ?>" /></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Client secret', 'zorderz' ); ?></th>
						<td>
							<input type="password" name="zkv_mail_secret" class="regular-text" autocomplete="new-password"
								placeholder="<?php echo ZKV_Mailbox::has_secret() ? esc_attr( '•••••• ' . __( '(saved; leave blank to keep)', 'zorderz' ) ) : ''; ?>" />
							<p class="description"><?php esc_html_e( 'Stored in its own isolated option; read only server-side. Leave blank to keep the saved value.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th><?php esc_html_e( 'Enable email-in', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zkv_mail_enabled" value="1" <?php checked( ! empty( $mail_cfg['enabled'] ) ); ?> />
							<?php esc_html_e( 'Poll the mailbox every 5 minutes', 'zorderz' ); ?></label>
							<p class="description"><?php esc_html_e( 'What somebody opens in the mailbox while this is off for a day or longer is not filed later.', 'zorderz' ); ?></p></td>
					</tr>
				</table>
				<p>
					<button type="submit" name="zkv_mail_save" class="button button-primary"><?php esc_html_e( 'Save', 'zorderz' ); ?></button>
					<button type="submit" name="zkv_mail_test" class="button"><?php esc_html_e( 'Save & Test Connection', 'zorderz' ); ?></button>
					<button type="submit" name="zkv_mail_poll_now" class="button"><?php esc_html_e( 'Check Mailbox Now', 'zorderz' ); ?></button>
				</p>
			</form>
		</div>
		<?php endif; ?>

		<div class="card" style="padding:20px;">
			<h2><?php esc_html_e( 'Documents', 'zorderz' ); ?></h2>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th style="width:30%;"><?php esc_html_e( 'Title', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Category', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Status', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Uploaded By', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Date', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Size', 'zorderz' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $docs ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No documents uploaded yet.', 'zorderz' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $docs as $doc ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $doc['title'] ); ?></strong><br><small><?php echo esc_html( $doc['original_name'] ); ?></small><?php if ( ! empty( $doc['user_context'] ) ) : ?><br><small style="color:#5150D6;"><?php echo esc_html( mb_substr( $doc['user_context'], 0, 80, 'UTF-8' ) . ( mb_strlen( $doc['user_context'], 'UTF-8' ) > 80 ? '…' : '' ) ); ?></small><?php endif; ?></td>
							<td><?php echo esc_html( $doc['category_label'] ?? __( 'General', 'zorderz' ) ); ?></td>
							<td>
								<?php
								$status_colors = array( 'indexed' => '#047857', 'pending' => '#B45309', 'processing' => '#2563EB', 'failed' => '#DC2626' );
								$status_words  = array( 'indexed' => __( 'Indexed', 'zorderz' ), 'pending' => __( 'Waiting', 'zorderz' ), 'processing' => __( 'Being read', 'zorderz' ), 'failed' => __( 'Not read', 'zorderz' ) );
								$color = $status_colors[ $doc['status'] ] ?? '#666';
								echo '<span style="color:' . esc_attr( $color ) . ';font-weight:600;">' . esc_html( $status_words[ $doc['status'] ] ?? ucfirst( (string) $doc['status'] ) ) . '</span>';
								if ( ! empty( $doc['processing_error'] ) ) { echo '<br><small>' . esc_html( preg_replace( '/^Error:\s*/', '', (string) $doc['processing_error'] ) ) . '</small>'; }
								?>
							</td>
							<td><?php echo esc_html( $doc['uploader_name'] ?? __( 'Unknown', 'zorderz' ) ); ?></td>
							<td><?php echo esc_html( date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y' ), strtotime( $doc['created_at'] ) ) ); ?></td>
							<td><?php echo size_format( (int) $doc['file_size'] ); ?></td>
						</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
	</div>
	<?php
}

// ── Addresses under /vault/ ────────────────────────────────────────
// Through WordPress, so that the theme's sign-in gate stands before each of them (but /vault/l/, the outside links).

add_action( 'init', function () {
	// Two segments, so it never meets the one-segment rule below (whose letters exclude "/").
	add_rewrite_rule(
		'^vault/excerpt/([0-9]+)/?$',
		'index.php?zkv_excerpt_id=$matches[1]',
		'top'
	);
	add_rewrite_tag( '%zkv_excerpt_id%', '([0-9]+)' );
	add_rewrite_rule(
		'^vault/([a-z0-9-]+)/?$',
		'index.php?zkv_doc_slug=$matches[1]',
		'top'
	);
	add_rewrite_tag( '%zkv_doc_slug%', '([a-z0-9-]+)' );

	// "Shared with me". Registered LAST, so it stands before the one-segment rule, which would take 'shared' for a document.
	// It opens without the Knowledge app: that is how somebody who does not hold the app finds what was shared with them.
	add_rewrite_rule( '^vault/shared/?$', 'index.php?zkv_shared=1', 'top' );
	add_rewrite_tag( '%zkv_shared%', '([0-9]+)' );
	// /vault/l/<token>[/file] - a link for someone outside, for 14 or 30 days.
	if ( class_exists( 'ZKV_Ext_Links' ) ) { ZKV_Ext_Links::rewrite(); }
} );

// ── An excerpt: /vault/excerpt/{share_id} ──────────────────────────
// Sends ONLY the excerpt_text stored on an ACTIVE share made for this person. The document's file, pieces, and index are
// not read, so what was left out is nowhere in the answer. The share itself is the right to read it, checked on every
// request; ZDZ_Share_Link brings the rate limit, the private headers, and the plain 404.
add_action( 'template_redirect', function () {
	$share_id = (int) get_query_var( 'zkv_excerpt_id', 0 );
	if ( $share_id <= 0 ) {
		return; // Not an excerpt URL.
	}

	$deny = function () {
		if ( class_exists( 'ZDZ_Share_Link' ) ) {
			ZDZ_Share_Link::not_found();
		}
		status_header( 404 );
		echo esc_html__( 'There is nothing to show at this address', 'zorderz' );
		exit;
	};

	if ( ! is_user_logged_in() ) {
		ZKV_Viewer::remember_and_login( '/vault/excerpt/' . $share_id ); // signing in comes back here
	}
	// No test for the Knowledge app: somebody who does not hold it must be able to open what was shared with them. What they
	// may read is checked below (active_excerpt_share), and it is the stored excerpt and nothing else.
	if ( class_exists( 'ZDZ_Share_Link' ) && ! ZDZ_Share_Link::rate_ok( 'zkv-excerpt' ) ) {
		$deny(); // Blunt id enumeration; 404 not 429.
	}
	if ( ! class_exists( 'ZKV_ACL' ) ) {
		$deny(); // Fail closed.
	}

	$share = ZKV_ACL::active_excerpt_share( $share_id, get_current_user_id() );
	if ( ! $share ) {
		$deny(); // No such share / not yours / revoked / expired — all identical.
	}

	global $wpdb;
	$doc = $wpdb->get_row( $wpdb->prepare(
		"SELECT title FROM {$wpdb->prefix}zkv_documents WHERE id = %d",
		(int) $share['document_id']
	), ARRAY_A );
	$sharer = get_userdata( (int) $share['shared_by'] );

	ZKV_ACL::log( 'excerpt_viewed', (int) $share['document_id'], get_current_user_id(),
		'share=' . $share_id );

	if ( class_exists( 'ZDZ_Share_Link' ) ) {
		ZDZ_Share_Link::send_private_headers();
	} else {
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Cache-Control: private, no-store, max-age=0' );
	}
	header( 'Content-Type: text/html; charset=utf-8' );

	$title   = $doc ? $doc['title'] : 'Transcript excerpt';
	$by      = $sharer ? $sharer->display_name : __( 'a colleague', 'zorderz' );
	$expires = ! empty( $share['expires_at'] )
		? date_i18n( get_option( 'date_format', 'M j, Y' ), strtotime( $share['expires_at'] ) )
		: '';
	?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php
	/* translators: %s: a document's title */
	echo esc_html( sprintf( __( 'Excerpt: %s', 'zorderz' ), $title ) ); ?></title>
<style>
	body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;margin:0;background:#f4f5f7;color:#1f2937;}
	.zkv-x-wrap{max-width:760px;margin:0 auto;padding:24px 16px 64px;}
	.zkv-x-banner{background:#eef2ff;border:1px solid #c7d2fe;border-radius:10px;padding:12px 16px;font-size:14px;color:#3730a3;margin-bottom:18px;}
	.zkv-x-title{font-size:20px;font-weight:700;margin:0 0 4px;}
	.zkv-x-meta{font-size:13px;color:#6b7280;margin-bottom:18px;}
	.zkv-x-body{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:20px 22px;white-space:pre-wrap;line-height:1.55;font-size:15px;}
	.zkv-x-body .redacted{color:#9ca3af;font-style:italic;}
	@media (prefers-color-scheme: dark){
		body{background:#111827;color:#e5e7eb;}
		.zkv-x-banner{background:#1e1b4b;border-color:#3730a3;color:#c7d2fe;}
		.zkv-x-body{background:#1f2937;border-color:#374151;}
		.zkv-x-meta{color:#9ca3af;}
	}
</style>
</head><body><div class="zkv-x-wrap">
	<div class="zkv-x-banner"><?php
		/* translators: %s: a person's name */
		echo esc_html( sprintf( __( 'Excerpt shared with you by %s', 'zorderz' ), $by ) . ' · ' . __( 'view only', 'zorderz' ) . ( $expires ? ' · ' . sprintf( /* translators: %s: a date */ __( 'expires %s', 'zorderz' ), $expires ) : '' ) . '. ' . __( 'This is the shared portion only: there is no full-document link.', 'zorderz' ) );
	?></div>
	<h1 class="zkv-x-title"><?php
		/* translators: %s: a document's title */
		echo esc_html( sprintf( __( 'Excerpt from “%s”', 'zorderz' ), $title ) ); ?></h1>
	<div class="zkv-x-meta"><?php
		/* translators: %s: a date */
		echo esc_html( sprintf( __( 'Private transcript excerpt · shared %s', 'zorderz' ), date_i18n( get_option( 'date_format', 'M j, Y' ), strtotime( $share['created_at'] ) ) ) ); ?></div>
	<div class="zkv-x-body"><?php
		// The ONLY content source is the materialized excerpt_text.
		$out = esc_html( (string) $share['excerpt_text'] );
		$out = str_replace( '[redacted]', '<span class="redacted">[redacted]</span>', $out );
		echo $out; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above; marker span re-inserted after escaping.
	?></div>
</div></body></html><?php
	exit;
} );

// ── "Shared with me": /vault/shared ────────────────────────────────
// Every transcript this person speaks in or was given whole (each opens /vault/{slug}), and every excerpt shared with
// them (each opens /vault/excerpt/{id}). It opens without the Knowledge app, and lists only what the person may open
// already: the same rule is asked again when they open it.
add_action( 'template_redirect', function () {
	if ( (int) get_query_var( 'zkv_shared', 0 ) !== 1 ) {
		return; // Not the /vault/shared URL.
	}
	if ( ! is_user_logged_in() ) {
		ZKV_Viewer::remember_and_login( '/vault/shared' );
	}
	if ( ! class_exists( 'ZKV_ACL' ) ) {
		status_header( 404 ); echo 'Not found.'; exit; // Fail closed.
	}

	global $wpdb;
	$uid = get_current_user_id();

	// Whole-document access = party OR active whole-share (both open /vault/{slug}).
	$party_ids = ZKV_ACL::party_doc_ids( $uid );
	$party_set = array_flip( array_map( 'intval', $party_ids ) );
	$whole_ids = array_values( array_unique( array_merge(
		$party_ids, ZKV_ACL::whole_share_doc_ids( $uid )
	) ) );

	$whole_docs = array();
	if ( ! empty( $whole_ids ) ) {
		$in = implode( ',', array_map( 'intval', $whole_ids ) );
		$whole_docs = $wpdb->get_results(
			"SELECT id, slug, title FROM {$wpdb->prefix}zkv_documents
			 WHERE id IN ({$in}) AND visibility = 'transcript_private'
			 ORDER BY updated_at DESC", ARRAY_A
		);
	}

	$excerpts = ZKV_ACL::excerpt_shares_for( $uid );
	$ex_titles = array();
	if ( ! empty( $excerpts ) ) {
		$ex_ids = implode( ',', array_map( function ( $e ) { return (int) $e['document_id']; }, $excerpts ) );
		$rows   = $wpdb->get_results(
			"SELECT id, title FROM {$wpdb->prefix}zkv_documents WHERE id IN ({$ex_ids})", ARRAY_A
		);
		foreach ( (array) $rows as $r ) { $ex_titles[ (int) $r['id'] ] = $r['title']; }
	}

	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Cache-Control: private, no-store, max-age=0' );
	$total = count( $whole_docs ) + count( $excerpts );
	?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php esc_html_e( 'Shared with me · Knowledge Vault', 'zorderz' ); ?></title>
<style>
	body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;margin:0;background:#f4f5f7;color:#1f2937;}
	.zkv-s-wrap{max-width:760px;margin:0 auto;padding:24px 16px 64px;}
	.zkv-s-head{font-size:22px;font-weight:700;margin:0 0 4px;}
	.zkv-s-sub{font-size:13px;color:#6b7280;margin:0 0 20px;}
	.zkv-s-item{display:block;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:14px 16px;margin-bottom:12px;text-decoration:none;color:inherit;}
	.zkv-s-item:hover{border-color:#a5b4fc;}
	.zkv-s-title{font-size:16px;font-weight:600;margin:0 0 3px;}
	.zkv-s-badge{display:inline-block;font-size:11px;font-weight:600;letter-spacing:.02em;text-transform:uppercase;padding:2px 8px;border-radius:999px;background:#eef2ff;color:#3730a3;margin-right:6px;}
	.zkv-s-badge.excerpt{background:#fef3c7;color:#92400e;}
	.zkv-s-meta{font-size:12px;color:#6b7280;}
	.zkv-s-empty{background:#fff;border:1px dashed #d1d5db;border-radius:12px;padding:28px 20px;text-align:center;color:#6b7280;font-size:14px;}
	@media (prefers-color-scheme: dark){
		body{background:#111827;color:#e5e7eb;}
		.zkv-s-item{background:#1f2937;border-color:#374151;}
		.zkv-s-sub,.zkv-s-meta{color:#9ca3af;}
		.zkv-s-empty{background:#1f2937;border-color:#374151;color:#9ca3af;}
		.zkv-s-badge{background:#1e1b4b;color:#c7d2fe;}
		.zkv-s-badge.excerpt{background:#3f2d0a;color:#fcd34d;}
	}
</style>
</head><body><div class="zkv-s-wrap">
	<h1 class="zkv-s-head"><?php esc_html_e( 'Shared with me', 'zorderz' ); ?></h1>
	<p class="zkv-s-sub"><?php esc_html_e( 'Transcripts you\'re a named party to, or that a colleague has shared with you. View only.', 'zorderz' ); ?></p>
	<?php if ( $total === 0 ) : ?>
		<div class="zkv-s-empty"><?php esc_html_e( 'Nothing has been shared with you yet.', 'zorderz' ); ?></div>
	<?php else : ?>
		<?php foreach ( $whole_docs as $d ) :
			$is_party = isset( $party_set[ (int) $d['id'] ] );
			$url = home_url( '/vault/' . $d['slug'] ); ?>
			<a class="zkv-s-item" href="<?php echo esc_url( $url ); ?>">
				<div class="zkv-s-title"><?php echo esc_html( $d['title'] ); ?></div>
				<span class="zkv-s-badge"><?php echo esc_html( $is_party ? __( 'You’re a party', 'zorderz' ) : __( 'Shared with you', 'zorderz' ) ); ?></span>
				<span class="zkv-s-meta"><?php esc_html_e( 'Full transcript', 'zorderz' ); ?></span>
			</a>
		<?php endforeach; ?>
		<?php foreach ( $excerpts as $e ) :
			$title = $ex_titles[ (int) $e['document_id'] ] ?? __( 'Transcript excerpt', 'zorderz' );
			$url   = home_url( '/vault/excerpt/' . (int) $e['id'] );
			$exp   = ! empty( $e['expires_at'] ) ? date_i18n( get_option( 'date_format', 'M j, Y' ), strtotime( $e['expires_at'] ) ) : ''; ?>
			<a class="zkv-s-item" href="<?php echo esc_url( $url ); ?>">
				<div class="zkv-s-title"><?php echo esc_html( $title ); ?></div>
				<span class="zkv-s-badge excerpt"><?php esc_html_e( 'Excerpt', 'zorderz' ); ?></span>
				<span class="zkv-s-meta"><?php echo esc_html( __( 'Selected portion only', 'zorderz' ) . ( $exp ? ' · ' . sprintf( /* translators: %s: a date */ __( 'expires %s', 'zorderz' ), $exp ) : '' ) ); ?></span>
			</a>
		<?php endforeach; ?>
	<?php endif; ?>
</div></body></html><?php
	exit;
} );

// Flush the rewrite rules once after an activation or an upgrade that added an address.
add_action( 'init', function () {
	if ( get_transient( 'zkv_flush_rewrite' ) ) {
		flush_rewrite_rules();
		delete_transient( 'zkv_flush_rewrite' );
	}
}, 99 );

// Serve the document when /vault/{slug} is hit by a logged-in user.
add_action( 'template_redirect', function () {
	$slug = get_query_var( 'zkv_doc_slug', '' );
	if ( empty( $slug ) ) {
		return; // Not a vault URL — let WordPress handle normally.
	}

	// The theme's sign-in gate runs at priority 10, before this. Asked again here all the same.
	if ( ! is_user_logged_in() ) {
		// Remember the document so signing in comes back to it.
		ZKV_Viewer::remember_and_login( '/vault/' . sanitize_title( $slug ) );
	}

	global $wpdb;
	$slug = sanitize_title( $slug );
	$doc  = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, slug, title, file_url, attachment_id, original_name, mime_type, visibility, is_private FROM {$wpdb->prefix}zkv_documents WHERE slug = %s",
		$slug
	), ARRAY_A );

	// A transcript: whoever speaks in it, or was given ALL of it, may open it without holding the Knowledge app. That holds for
	// transcripts the access rule admits and for nothing else: every other document needs the app (below), and so do the list
	// and the search. Somebody with an excerpt never comes here; they have /vault/excerpt/{id}.
	$is_transcript = $doc && class_exists( 'ZKV_ACL' )
		&& ZKV_ACL::is_transcript_visibility( $doc['visibility'] );
	$acl_transcript_ok = $is_transcript
		&& ZKV_ACL::can_view_whole( get_current_user_id(), (int) $doc['id'] );

	// Everything else needs the app. The same 403 for a document that exists and one that does not.
	if ( ! $acl_transcript_ok && ! zkv_user_has_access() ) {
		status_header( 403 );
		echo 'Access denied.';
		exit;
	}

	if ( ! $doc ) {
		status_header( 404 );
		echo 'Document not found.';
		exit;
	}

	// A private transcript has no way in for administrators: only whoever speaks in it or was given all of it. Anyone else
	// gets the 404 of a document that does not exist. It comes before the admin_only rule for that reason.
	if ( $is_transcript ) {
		if ( ! $acl_transcript_ok ) {
			status_header( 404 );
			echo 'Document not found.'; // never "it exists, but"
			exit;
		}
		// They may: on to the file.
	} elseif ( 'transcript_private' === $doc['visibility'] ) {
		// The access rule is not loaded: closed, never open.
		status_header( 404 );
		echo 'Document not found.';
		exit;
	}

	// For administrators only.
	if ( $doc['visibility'] === 'admin_only' ) {
		$is_admin = false;
		if ( class_exists( 'ZDZ_User_Roles' ) ) {
			$user  = wp_get_current_user();
			$roles = (array) $user->roles;
			$role  = ! empty( $roles ) ? $roles[0] : '';
			$is_admin = ZDZ_User_Roles::is_admin_role( $role );
		} else {
			$is_admin = current_user_can( 'manage_options' );
		}
		if ( ! $is_admin ) {
			status_header( 404 );
			echo 'Document not found.'; // never "it exists, but"
			exit;
		}
	}

	// Find the file the way the indexer does (a stored path, a stored uploads URL, the media
	// attachment, the record of a random rename), plus a re-base onto this server's uploads
	// folder when the stored absolute path names an older server location.
	$file_path = ZKV_Viewer::locate( $doc );
	if ( '' === $file_path ) {
		if ( ! ZKV_Viewer::wants_file() ) {
			ZKV_Viewer::render( $doc, '' ); // the viewer says the file is missing and shows the text the Vault kept
		}
		error_log( 'ZKV: /vault/ file not found for doc #' . (int) $doc['id'] . ' (stored path does not resolve on this server).' );
		status_header( 404 );
		echo 'File not found.';
		exit;
	}

	// It must be inside the Vault folder or uploads, with the folder separator
	// required after the root (ZKV_File_Names::is_allowed_path).
	$real = realpath( $file_path );
	if ( ! $real || ! ZKV_File_Names::is_allowed_path( $real ) ) {
		status_header( 403 );
		exit;
	}

	// A Private document opens only with its key; locked (the site's keys changed) says so.
	if ( ! empty( $doc['is_private'] ) && ( ! class_exists( 'ZKV_Private' ) || ! ZKV_Private::is_encrypted_file( $real ) || null === ZKV_Private::key( false ) ) ) {
		status_header( 503 );
		ZKV_Viewer::private_headers();
		echo 'This Private document is locked. An administrator can unlock it with the recovery code (Knowledge settings).';
		exit;
	}

	// A used "come back here" cookie is spent.
	if ( class_exists( 'ZDZ_Login_Next' ) && isset( $_COOKIE[ ZDZ_Login_Next::KEY ] ) ) {
		ZDZ_Login_Next::forget();
	}

	// The address itself is the viewer page; the file is ?raw=1 (&dl=1 downloads it).
	if ( ! ZKV_Viewer::wants_file() ) {
		ZKV_Viewer::render( $doc, $real );
	}

	// Serve the file.
	$mime = $doc['mime_type'] ?: 'application/octet-stream';
	$name = $doc['original_name'] ?: basename( $file_path );

	ZKV_Viewer::private_headers(); // no-store, noindex, same-site framing, nosniff
	if ( ZKV_Viewer::wants_download() ) {
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name ) . '"' );
	} else {
		zkv_serve_file_headers( $mime, $name ); // Content-Type + nosniff + safe Content-Disposition
	}
	// A Private document's file is decrypted on the way out, never written anywhere in plain.
	if ( ! empty( $doc['is_private'] ) ) {
		if ( ZKV_Private::stream( $real ) < 0 ) {
			error_log( 'ZKV: Private doc #' . (int) $doc['id'] . ' did not decrypt whole (file damaged).' );
		}
		exit;
	}
	header( 'Content-Length: ' . filesize( $real ) );
	readfile( $real );
	exit;
} );

// ══════════════════════════════════════════════════════════════════
// THE HOME-SCREEN CARD
// ══════════════════════════════════════════════════════════════════
add_action( 'after_setup_theme', function () {

	if ( interface_exists( '\Zorderz\Widget_App_Interface' ) ) {

		class ZKV_App implements \Zorderz\Widget_App_Interface {

			public function get_config(): array {
				return [
					'id'          => 'knowledge-vault',
					'nm'          => 'Knowledge',
					'icon'        => 'library',
					'cat'         => 'Admin',
					'cc'          => '#0072B2',
					'desc'        => 'The business\'s documents, read by the Ai and searchable.',
					'roles'       => [ 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' ],
					'bridge_type' => 'inline_widget',
					'admin_url'   => admin_url( 'admin.php?page=zkv-settings' ),
				];
			}

			public function render_mobile_view( int $user_id ): void {
				echo '<p>' . esc_html__( 'Open Knowledge from the home page.', 'zorderz' ) . '</p>';
			}

			public function render_dashboard_widget( int $user_id ): ?string {

				wp_enqueue_style(
					'zkv-widget-css',
					ZKV_PLUGIN_URL . 'assets/css/widget.css',
					[],
					ZKV_VERSION
				);
				wp_enqueue_script(
					'zkv-widget-js',
					ZKV_PLUGIN_URL . 'assets/js/widget.js',
					[],
					ZKV_VERSION,
					true
				);
				wp_enqueue_script(
					'zkv-scanner-js',
					ZKV_PLUGIN_URL . 'assets/js/scanner.js',
					[],
					ZKV_VERSION,
					true
				);

				$is_admin = false;
				if ( class_exists( 'ZDZ_User_Roles' ) ) {
					$user  = get_userdata( $user_id );
					$roles = (array) ( $user ? $user->roles : [] );
					$role  = ! empty( $roles ) ? $roles[0] : '';
					$is_admin = ZDZ_User_Roles::is_admin_role( $role );
				} else {
					$is_admin = user_can( $user_id, 'manage_options' );
				}

				wp_localize_script( 'zkv-widget-js', 'zkvData', [
					'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
					'nonce'     => wp_create_nonce( ZKV_NONCE ),
					'userId'    => $user_id,
					'isAdmin'   => $is_admin,
					'wpAdmin'   => user_can( $user_id, 'manage_options' ) ? '1' : '0', // the recovery code is theirs
					'maxUpload' => ZKV_MAX_UPLOAD_BYTES,
					'mayUpload' => ZKV_ACL::may_upload( $user_id ) ? '1' : '',
					'version'   => ZKV_VERSION,
					'paper'     => zkv_paper(),
					// The bundled pdf-lib writes a scan (the Jobs app owns the copy); pdf.js reads one (the Estimates app's).
					'pdfMaker'  => plugins_url( 'jobs/assets/vendor/pdf-lib.min.js', dirname( __FILE__ ) ) . '?v=' . rawurlencode( ZKV_VERSION ),
					'pdfLib'    => plugins_url( 'estimate/assets/js/vendor/pdfjs/pdf.min.js', dirname( __FILE__ ) ) . '?v=' . rawurlencode( ZKV_VERSION ),
					'pdfWorker' => plugins_url( 'estimate/assets/js/vendor/pdfjs/pdf.worker.min.js', dirname( __FILE__ ) ) . '?v=' . rawurlencode( ZKV_VERSION ),
				] );

				ob_start();
				?>
				<div id="zkv-vault" class="zkv-vault" style="display:none;">
					<div class="zkv-header">
						<div class="zkv-header-title">
							<i data-lucide="library"></i>
							<span><?php esc_html_e( 'Knowledge Vault', 'zorderz' ); ?></span>
						</div>
						<div class="zkv-header-actions">
							<?php if ( current_user_can( 'manage_options' ) ) : ?>
							<button class="zkv-btn-icon" id="zkv-settings-btn" title="<?php esc_attr_e( 'Settings', 'zorderz' ); ?>"><i data-lucide="settings"></i></button>
							<?php endif; ?>
							<?php if ( ZKV_ACL::may_upload( $user_id ) ) : ?>
							<button class="zkv-btn zkv-btn-upload" id="zkv-upload-btn">
								<i data-lucide="upload"><?php echo wp_kses_post( __( '</i> Upload', 'zorderz' ) ); ?>
							</button>
							<?php endif; ?>
						</div>
					</div>

					<!-- Settings Modal (admin only) -->
					<div class="zkv-modal-overlay" id="zkv-settings-modal" style="display:none;">
						<div class="zkv-modal">
							<div class="zkv-modal-header">
								<span><?php esc_html_e( 'Vault Settings', 'zorderz' ); ?></span>
								<button class="zkv-modal-close" id="zkv-settings-close"><i data-lucide="x"></i></button>
							</div>
							<div class="zkv-modal-body">
								<?php // The Private key and its recovery code (WordPress administrators only). ?>
								<div class="zkv-form-group" id="zkv-private-admin">
									<label><?php esc_html_e( 'Private documents', 'zorderz' ); ?></label>
									<span class="zkv-hint" id="zkv-private-state"><?php esc_html_e( 'Checking…', 'zorderz' ); ?></span>
									<div id="zkv-private-code-box" style="display:none;"><code id="zkv-private-code" class="zkv-private-code"></code>
										<span class="zkv-hint"><?php esc_html_e( 'Write this down and keep it somewhere safe, off this computer. Whoever has it can open every Private document. If the site\'s security keys are ever reset, typing it below unlocks them again.', 'zorderz' ); ?></span>
										<button type="button" class="zkv-btn zkv-btn-secondary" id="zkv-private-saved"><?php esc_html_e( 'I\'ve written it down', 'zorderz' ); ?></button></div>
									<div id="zkv-private-unlock-box" style="display:none;"><input type="text" id="zkv-private-unlock-code" placeholder="<?php esc_attr_e( 'Recovery code', 'zorderz' ); ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" />
										<button type="button" class="zkv-btn zkv-btn-primary" id="zkv-private-unlock"><?php esc_html_e( 'Unlock', 'zorderz' ); ?></button><span class="zkv-hint" id="zkv-private-unlock-msg"></span></div>
									<button type="button" class="zkv-btn zkv-btn-secondary" id="zkv-private-show" style="display:none;"><?php esc_html_e( 'Show the recovery code', 'zorderz' ); ?></button>
								</div>
								<div class="zkv-form-group">
									<?php if ( class_exists( 'ZKV_Dashboard' ) && ZKV_Dashboard::poe_managed() ) : ?>
									<label><?php esc_html_e( 'Poe API Key', 'zorderz' ); ?></label>
									<input type="hidden" id="zkv-settings-managed-poe" name="zdz_cred_managed[poe]" value="1">
									<span class="zkv-hint"><?php echo ZKV_Dashboard::managed_note_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built ?></span>
									<span class="zkv-hint" id="zkv-key-status"></span>
									<?php else : ?>
									<label for="zkv-settings-apikey"><?php esc_html_e( 'Poe API Key', 'zorderz' ); ?></label>
									<input type="password" id="zkv-settings-apikey" placeholder="sk-poe-..." autocomplete="new-password" />
									<span class="zkv-hint" id="zkv-key-status"></span>
									<?php endif; ?>
								</div>
								<div class="zkv-form-group">
									<span class="zkv-hint" id="zkv-ai-words"></span>
									<span class="zkv-hint"><?php esc_html_e( 'Customer details are coded in a document\'s words. Photos and scans go to the Ai as they are. Of a document kept Private nothing goes.', 'zorderz' ); ?></span>
									<label for="zkv-settings-model"><?php esc_html_e( 'Gateway model', 'zorderz' ); ?></label>
									<?php $zkv_models = class_exists( 'ZKV_Dashboard' ) ? ZKV_Dashboard::model_choices() : array(); ?>
									<?php if ( $zkv_models ) : // the models the business offers (Model Registry roster) ?>
									<select id="zkv-settings-model">
										<option value=""><?php esc_html_e( 'Platform model', 'zorderz' ); ?></option>
										<?php foreach ( $zkv_models as $zkv_handle => $zkv_label ) : ?>
										<option value="<?php echo esc_attr( $zkv_handle ); ?>"><?php echo esc_html( $zkv_label ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php else : ?>
									<input type="text" id="zkv-settings-model" placeholder="<?php esc_attr_e( 'Platform model', 'zorderz' ); ?>" autocomplete="off" spellcheck="false" />
									<?php endif; ?>
									<span class="zkv-hint" id="zkv-model-used"></span>
								</div>
								<div class="zkv-form-group">
									<button class="zkv-btn zkv-btn-secondary" id="zkv-reindex-all-btn" style="width:100%">
										<i data-lucide="refresh-cw"><?php echo wp_kses_post( __( '</i> Re-index All Documents', 'zorderz' ) ); ?>
									</button>
								</div>
							</div>
							<div class="zkv-modal-footer">
								<button class="zkv-btn zkv-btn-cancel" id="zkv-settings-cancel"><?php esc_html_e( 'Cancel', 'zorderz' ); ?></button>
								<button class="zkv-btn zkv-btn-primary" id="zkv-settings-save"><?php esc_html_e( 'Save Settings', 'zorderz' ); ?></button>
							</div>
						</div>
					</div>

					<div class="zkv-search-bar">
						<i data-lucide="search" class="zkv-search-icon"></i>
						<input type="text" id="zkv-search-input" placeholder="<?php esc_attr_e( 'Search documents…', 'zorderz' ); ?>" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" />
					</div>

					<div class="zkv-filters" id="zkv-filters">
						<button class="zkv-filter-pill active" data-category=""><?php esc_html_e( 'All', 'zorderz' ); ?></button>
					</div>

					<div class="zkv-doc-list" id="zkv-doc-list">
						<div class="zkv-loading" id="zkv-loading">
							<div class="zkv-spinner"></div>
							<span><?php esc_html_e( 'Loading documents…', 'zorderz' ); ?></span>
						</div>
					</div>

					<div class="zkv-status" id="zkv-status"></div>

					<!-- Upload Modal -->
					<div class="zkv-modal-overlay" id="zkv-upload-modal" style="display:none;">
						<div class="zkv-modal">
							<div class="zkv-modal-header">
								<span id="zkv-modal-title"><?php esc_html_e( 'Upload Document', 'zorderz' ); ?></span>
								<button class="zkv-modal-close" id="zkv-modal-close"><i data-lucide="x"></i></button>
							</div>
							<div class="zkv-modal-body">
								<?php // Chosen FIRST, so nothing is read by the Ai before the person decides. ?>
								<div class="zkv-private-pick" id="zkv-private-pick">
									<label class="zkv-private-label"><input type="checkbox" id="zkv-private" /> <strong><?php esc_html_e( 'Keep private', 'zorderz' ); ?></strong></label>
									<span class="zkv-hint"><?php esc_html_e( 'Never sent to any Ai service, and stored encrypted. Only its title and the Context you type are searchable, so keep sensitive details out of those. Choose this before picking the file.', 'zorderz' ); ?></span>
									<span class="zkv-hint zkv-private-warn" id="zkv-private-warn" style="display:none;"><?php esc_html_e( 'The Ai already read this file to suggest a title. Remove it and pick it again to keep it from the Ai completely.', 'zorderz' ); ?></span>
								</div>
								<div class="zkv-input-toggle">
									<button class="zkv-toggle-btn active" id="zkv-mode-file"><?php esc_html_e( 'Upload File', 'zorderz' ); ?></button>
									<button class="zkv-toggle-btn" id="zkv-mode-scan"><?php esc_html_e( 'Scan', 'zorderz' ); ?></button>
									<button class="zkv-toggle-btn" id="zkv-mode-paste"><?php esc_html_e( 'Paste Text', 'zorderz' ); ?></button>
								</div>
								<div id="zkv-file-mode">
									<div class="zkv-dropzone" id="zkv-dropzone">
										<i data-lucide="upload-cloud"></i>
										<p><?php esc_html_e( 'Tap to select files or drag & drop', 'zorderz' ); ?></p>
										<span class="zkv-dropzone-hint"><?php
										/* translators: %s: a size, such as "25 MB" */
										echo esc_html( sprintf( __( 'PDF, DOC, MD, TXT, SRT, VTT, images & more, up to %s each, 10 at a time', 'zorderz' ), size_format( ZKV_MAX_UPLOAD_BYTES ) ) ); ?></span>
										<input type="file" id="zkv-file-input" multiple style="display:none;" />
									</div>
									<div class="zkv-file-preview" id="zkv-file-preview" style="display:none;">
										<i data-lucide="file-text"></i>
										<span id="zkv-file-name"></span>
										<button class="zkv-btn-text" id="zkv-file-remove"><i data-lucide="x"></i></button>
									</div>
									<div class="zkv-batch-list" id="zkv-batch-list" style="display:none;">
										<div class="zkv-batch-header">
											<span id="zkv-batch-count"></span>
											<button class="zkv-btn-text" id="zkv-batch-clear"><?php esc_html_e( 'Clear all', 'zorderz' ); ?></button>
										</div>
										<div class="zkv-batch-items" id="zkv-batch-items"></div>
									</div>
								</div>
								<div id="zkv-paste-mode" style="display:none;">
									<textarea id="zkv-paste-input" rows="8" placeholder="<?php esc_attr_e( 'Paste your text here: meeting transcripts, notes, copy from phone, etc. No length limit.', 'zorderz' ); ?>"></textarea>
								</div>
								<div id="zkv-duplicate-warning" class="zkv-duplicate-warning" style="display:none;">
									<i data-lucide="alert-triangle"></i>
									<span id="zkv-duplicate-msg"></span>
									<button class="zkv-btn-text" id="zkv-duplicate-dismiss"><?php esc_html_e( 'Upload anyway', 'zorderz' ); ?></button>
								</div>
								<div class="zkv-form-group">
									<label for="zkv-title"><?php esc_html_e( 'Title', 'zorderz' ); ?></label>
									<input type="text" id="zkv-title" placeholder="<?php esc_attr_e( 'Auto-detected from filename', 'zorderz' ); ?>" />
								</div>
								<div class="zkv-form-group">
									<label for="zkv-category"><?php esc_html_e( 'Category', 'zorderz' ); ?></label>
									<select id="zkv-category"><option value=""><?php esc_html_e( 'General', 'zorderz' ); ?></option></select>
								</div>
								<div class="zkv-form-group">
									<label for="zkv-description"><?php esc_html_e( 'Notes (optional)', 'zorderz' ); ?></label>
									<textarea id="zkv-description" rows="2" placeholder="<?php esc_attr_e( 'What is this document about?', 'zorderz' ); ?>"></textarea>
								</div>
								<div class="zkv-form-group zkv-context-group">
									<label for="zkv-user-context"><?php esc_html_e( 'Context', 'zorderz' ); ?> <span class="zkv-label-hint"><?php esc_html_e( 'stored exactly as you type it, always searchable', 'zorderz' ); ?></span></label>
									<textarea id="zkv-user-context" rows="3" placeholder="<?php esc_attr_e( 'Anything you\'d search by later: a number, an address, a name…', 'zorderz' ); ?>"></textarea>
								</div>
								<div class="zkv-form-group">
									<label><?php esc_html_e( 'Visibility', 'zorderz' ); ?></label>
									<div class="zkv-radio-group">
										<label><input type="radio" name="zkv-visibility" value="all_employees" checked /> <?php esc_html_e( 'All employees', 'zorderz' ); ?></label>
										<label><input type="radio" name="zkv-visibility" value="admin_only" /> <?php esc_html_e( 'Admin only', 'zorderz' ); ?></label>
										<label><input type="radio" name="zkv-visibility" value="transcript_private" /> <?php esc_html_e( 'Private transcript', 'zorderz' ); ?></label>
									</div>
									<span class="zkv-hint" id="zkv-transcript-hint" style="display:none;"><?php esc_html_e( 'Only you can see it at first. We look for its speakers among the staff accounts and ask you which of them may see it too. Administrators cannot, unless they speak in it.', 'zorderz' ); ?></span>
								</div>
							</div>
							<div class="zkv-modal-footer">
								<button class="zkv-btn zkv-btn-cancel" id="zkv-cancel-upload"><?php esc_html_e( 'Cancel', 'zorderz' ); ?></button>
								<button class="zkv-btn zkv-btn-primary" id="zkv-submit-upload" disabled>
									<i data-lucide="sparkles"><?php echo wp_kses_post( __( '</i> Upload &amp; Index', 'zorderz' ) ); ?>
								</button>
							</div>
							<div class="zkv-processing" id="zkv-processing" style="display:none;">
								<div class="zkv-spinner"></div>
								<p id="zkv-processing-msg"><?php esc_html_e( 'Uploading document…', 'zorderz' ); ?></p>
							</div>
						</div>
					</div>

					<!-- Detail Modal -->
					<div class="zkv-modal-overlay" id="zkv-detail-modal" style="display:none;">
						<div class="zkv-modal zkv-modal-detail">
							<div class="zkv-modal-header">
								<span id="zkv-detail-title"><?php esc_html_e( 'Document', 'zorderz' ); ?></span>
								<button class="zkv-modal-close" id="zkv-detail-close"><i data-lucide="x"></i></button>
							</div>
							<div class="zkv-modal-body" id="zkv-detail-body"></div>
						</div>
					</div>
				</div>
				<?php
				return ob_get_clean();
			}
		}

		add_filter( 'zdz_register_apps', function( $apps ) {
			$apps['knowledge-vault'] = new ZKV_App();
			return $apps;
		} );
	}

} );
