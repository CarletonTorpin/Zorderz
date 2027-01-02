<?php

/**
 * THE ONE version floor. Keep in lock-step with style.css.
 *
 * wp_get_theme()->get('Version') can return '' when a host runs early callbacks
 * before the theme header is read, so the asset version, the boot version the
 * page reports and the footer's update ping each need a fallback. They all take
 * it from here: two copies that disagree would show a permanent "App update
 * ready" toast, because the update check compares the strings for INEQUALITY,
 * not for order.
 */
if ( ! defined( 'ZDZ_THEME_VER_FLOOR' ) ) {
	define( 'ZDZ_THEME_VER_FLOOR', '2.6.0' );
}
/**
 * The REST namespace, in exactly one place.
 *
 * Every register_rest_route() and every rest_url() handed to the browser must agree: where one does not, the page only
 * gets a 404 and nothing says why.
 */
if ( ! defined( 'ZDZ_REST_NS' ) ) {
	define( 'ZDZ_REST_NS', 'zorderz/v1' );
}

/**
 * Zorderz Theme Functions
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Silence the WooCommerce "translation triggered too early" notice.
 *
 * WordPress 6.7 added a _doing_it_wrong notice when any textdomain is loaded
 * before the `init` hook. WooCommerce core (and several WC-aware plugins) register
 * `woocommerce`-domain strings at plugin-load time, so this notice fires on EVERY
 * request and fills debug.log. It is benign (a WooCommerce timing quirk, not a
 * fault), and there is no hook to defer WooCommerce's own early load.
 *
 * This filter suppresses ONLY that one notice and ONLY for the `woocommerce`
 * textdomain — every other _doing_it_wrong notice (including for our own domains)
 * still logs normally, so we don't lose real signal. Scoped as narrowly as possible.
 */
add_filter(
	'doing_it_wrong_trigger_error',
	function ( $trigger, $function_name, $message ) {
		if ( '_load_textdomain_just_in_time' === $function_name
			&& is_string( $message )
			&& false !== strpos( $message, 'woocommerce' ) ) {
			return false; // do not emit this specific notice
		}
		return $trigger;
	},
	10,
	3
);

// Force display_errors off for AJAX requests.
// A PHP warning or notice printed into the response body makes its JSON
// unreadable, and a chain of requests stops there without a word. Errors
// still go to debug.log via WP_DEBUG_LOG; this only prevents screen output.
if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
	@ini_set( 'display_errors', '0' );
}

// Load all inc/ class files explicitly
require_once get_template_directory() . '/inc/php-jit.php'; // Before any other file: PHP's JIT is off for Zorderz where the server runs it in the mode that gives wrong answers
require_once get_template_directory() . '/inc/missing-php-functions.php'; // Then: the mb_ and ctype_ functions, on a server whose PHP lacks them
require_once get_template_directory() . '/inc/request-path.php'; // zdz_request_path(): the asked-for address below this site's home, also when WordPress is in a subfolder
require_once get_template_directory() . '/inc/table-collation.php'; // A new table can be compared with the ones that are there, also on a site that was moved
require_once get_template_directory() . '/inc/named-locks.php'; // A site on SQLite has the locks that MySQL has
require_once get_template_directory() . '/inc/user-list-cache.php'; // Two ways to ask for the accounts never get each other's answer from WordPress' cache
require_once get_template_directory() . '/inc/interface-zdz-app.php';
require_once get_template_directory() . '/inc/class-zdz-salesperson-code.php'; // ZDZ_Salesperson_Code — one person's salesperson code (the profile's, else the party code)
require_once get_template_directory() . '/inc/class-zdz-core-settings.php';
// Core Settings starts NOW, so that its parent admin menu (zdz-core-settings) hooks admin_menu
// before the submenu classes loaded just below. A submenu registered under a parent that is not
// there yet is orphaned, and WordPress refuses it ("Sorry, you are not allowed to access this
// page.") even to administrators. get_instance() is a singleton: the call in the init block is a
// no-op.
ZDZ_Core_Settings::get_instance();
require_once get_template_directory() . '/inc/class-zdz-business-profile.php'; // The business's own identity (names, brand, contact, senders, locale)
require_once get_template_directory() . '/inc/class-zdz-identity-pack.php';    // Import a business as data — preview, confirm, revert
require_once get_template_directory() . '/inc/class-zdz-identity-pack-upload.php'; // A pack from a person's computer, for the Identity Pack page
require_once get_template_directory() . '/inc/class-zdz-business-profile-admin.php'; // The screens for both of the above
require_once get_template_directory() . '/inc/class-zdz-admin-pages.php';      // Every page of ours in wp-admin reads well on a phone

require_once get_template_directory() . '/inc/class-zdz-item-engine.php';       // Item Engine — the shared admin-defined catalog (Products/Services, subtypes, aliases, pricing schemes) and the single authority for the cross-app COUNTS CONTRACT. Self-boots (schema only); jobs taxonomy filters resolve through it.
require_once get_template_directory() . '/inc/class-zdz-item-engine-admin.php'; // The Item Engine admin screen (catalog, subtypes, pricing schemes, counts-contract status, optional sample set)
require_once get_template_directory() . '/inc/class-zdz-item-pack.php';         // The catalog out of an Identity Pack (catalog.yml: subtypes, items)
require_once get_template_directory() . '/inc/class-zdz-doc-number.php';       // What an invoice's or an estimate's number can look like (ZDZ_Doc_Number)
require_once get_template_directory() . '/inc/class-zdz-doc-conventions.php'; // Document Conventions (ZDZ_Doc_Conventions) — the business's house style applied ON OUTPUT. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-compensation.php'; // Compensation Core service (ZDZ_Compensation) — commission structures/tiers, split policies, product minimums, ledger kinds, when a sale is payable, who a sale belongs to. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-answer-authority.php'; // Answer Authority — confidence tier (confirmed>derived>inferred>unknown, propagates through arithmetic) + the SINGLE outbound gate (chat/email/push/digest/stream): no answer leaves stronger than its evidence. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-rule-governance.php'; // Rule Governance — rules as typed parameterised objects; the prompt is a rendering of the rule set. A cited rule must exist (fails loudly); the safety floor is non-overridable. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-doc-preservation.php'; // Zdz_Doc_Preservation — keeps the priced lines of an estimate or invoice as they were when its wording is edited. Stateless; no self-boot.
require_once get_template_directory() . '/inc/class-zdz-doc-guard.php';        // Zdz_Doc_Guard — an update never loses money from a document without a word. Stateless; no self-boot.
require_once get_template_directory() . '/inc/class-zdz-model-registry.php'; // Model Registry — the model for each task: a slot of its own, else the base model of ZDZ_Core_Settings; capability, fallback and successor maps on filters. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-request-guard.php';   // Zdz_Request_Guard — wall-clock request budget (reserve-next-call), per-cURL-handle timeout clamp, crash-safe global cron lock. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-service-breaker.php'; // Zdz_Service_Breaker — general per-service circuit breaker (3 fails → 15-min pause) + auth-wall. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-sweep.php';           // Zdz_Sweep — budgeted wall-clock background sweep composing guard+breaker (cursor, lock, starved-pass logging). The shared sweep that background jobs (schedule inference, the Jobs project and geo sweeps) build on. Self-boots.

require_once get_template_directory() . '/inc/class-zdz-core-poe.php';
require_once get_template_directory() . '/inc/class-zdz-core-freshbooks.php';
require_once get_template_directory() . '/inc/class-zdz-token-service.php'; // Connections credential authority — provider-agnostic single-flight OAuth refresher (ZDZ_Token_Service). Self-boots; registers the bundled FreshBooks provider via zdz_token_providers. Consumed by ZDZ_Core_FreshBooks::refresh_token().
require_once get_template_directory() . '/inc/class-zdz-core-nutshell.php';
require_once get_template_directory() . '/inc/class-zdz-core-review-bridge.php';
require_once get_template_directory() . '/inc/class-zdz-name-match.php'; // ZDZ_Name_Match — shared soundalike/homophone name matcher. The business's own groups are in the option zdz_name_homophones (+ the zdz_name_homophones_map filter).
require_once get_template_directory() . '/inc/class-zdz-contact-bridge.php'; // a customer's contact details, for the home page's card (contact.lookup)
require_once get_template_directory() . '/inc/class-zdz-orchestrator.php'; // what a typed ask on the home page is, by rules (/zorderz/v1/orchestrate)
require_once get_template_directory() . '/inc/class-zdz-plugin-api.php';
require_once get_template_directory() . '/inc/class-zdz-share-link.php'; // reusable secret share-link primitives (ZDZ_Share_Link)
require_once get_template_directory() . '/inc/class-zdz-postcode.php'; // ZDZ_Postcode: a postal code read the way the business's country writes one; areas by code or by place
require_once get_template_directory() . '/inc/class-zdz-maps.php'; // ZDZ_Maps — map-provider seam (zdz_maps_providers filter, Core default) + client config emitter for the shared zdzMapsUrl() helper. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-rest-api.php';
require_once get_template_directory() . '/inc/class-zdz-user-roles.php';
require_once get_template_directory() . '/inc/class-zdz-leaving-person.php';  // ZDZ_Leaving_Person — what WordPress's "Delete Users" page says of a person's work

// ── Stored names that changed ───────────────────────────────────────
// Carries what a site stored under an earlier name to the current one, from the
// rows apps declare on `zdz_rename_map` (options, user meta, roles, capabilities,
// tables, cron, app ids). Guarded by a stored version; a no-op on a fresh install.
// Must load before anything that reads such an option or resolves a role.
require_once get_template_directory() . '/inc/class-zdz-rename-migration.php';
// Runs at the earliest point a theme can act. NOTE: WordPress loads plugins
// BEFORE themes, so a plugin's own schema code may already have created a
// new-named table by now; migrate_tables() copies the rows across then.
add_action( 'after_setup_theme', [ 'ZDZ_Rename_Migration', 'maybe_run' ], 0 );

require_once get_template_directory() . '/inc/class-zdz-admin-ui.php';
require_once get_template_directory() . '/inc/class-zdz-bug-tracker.php';
require_once get_template_directory() . '/inc/class-zdz-admin-dashboard.php';
require_once get_template_directory() . '/inc/class-zdz-view-as.php';
require_once get_template_directory() . '/inc/class-zdz-kiosk-demo.php'; // PIN-gated kiosk/demo identity switch
require_once get_template_directory() . '/inc/class-zdz-kpi-metrics.php';
require_once get_template_directory() . '/inc/class-zdz-data-permissions.php'; // Cross-plugin data permission resolution
require_once get_template_directory() . '/inc/class-zdz-hierarchy.php'; // Crew Lead hierarchy (ZDZ_Hierarchy)
require_once get_template_directory() . '/inc/class-zdz-report-spec.php';    // report/chart spec validator — the security boundary (pure; allow-lists source/entity/filter/window). Self-contained.
require_once get_template_directory() . '/inc/class-zdz-report-sources.php'; // report event-source registry + money-entitlement gate + Flow-outbox reader. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-party.php'; // ZDZ_Party — the authoritative roster of selectable people
require_once get_template_directory() . '/inc/class-zdz-inference.php'; // Zdz_Inference — reads the paperwork in the background and suggests, never writes. Self-boots its cron; reads nothing until a parser is there.
require_once get_template_directory() . '/inc/class-zdz-inference-dates.php'; // Zdz_Inference_Dates — that parser: the day of the work in an estimate's or invoice's own words. Off until the business switches it on.
Zdz_Inference_Dates::boot();
require_once get_template_directory() . '/inc/class-zdz-integration-tests.php'; // Integration health check panel

// ── Kernel: verbs, people, app groups, consent, credential formats ──────
require_once get_template_directory() . '/inc/class-zdz-capabilities.php';  // ZDZ_Capabilities — one list of every app's verbs; can()/invoke() with a fail-closed write rule; GET /zorderz/v1/capabilities (admins)
require_once get_template_directory() . '/inc/class-zdz-person-color.php';  // ZDZ_Person_Color — one tone and one role shape per person (initials only reach the browser)
require_once get_template_directory() . '/inc/class-zdz-app-groups.php';    // ZDZ_App_Groups — five app groups with fixed accessible colours; arrangement is the business's (org.yml app_groups)
require_once get_template_directory() . '/inc/class-zdz-consent.php';       // ZDZ_Consent — one usage-records consent; card off until switched on; notice from the Business Profile
require_once get_template_directory() . '/inc/class-zdz-core-crypto.php';   // ZDZ_Core_Crypto — exact round-trip reader for the three at-rest credential formats
require_once get_template_directory() . '/inc/class-zdz-salt-watch.php';   // ZDZ_Salt_Watch — notices (and Site Health) when wp-config.php's salts change, naming what breaks
require_once get_template_directory() . '/inc/class-zdz-cred-expiry.php';   // ZDZ_Cred_Expiry — an expiry DATE per provider credential, with a notice from 30 days before

// ── Credentials: one key per service, one billing credential, the staging guard ──
// The staging guard decides first: on a copy of the live site it holds mail, provider
// writes and background jobs from this request on.
require_once get_template_directory() . '/inc/class-zdz-staging-guard.php';      // ZDZ_Staging_Guard — a copy of the live site never reaches customers (fail-safe live-site pin)
ZDZ_Staging_Guard::boot();
// The billing views are registered now (before any request-time read of an app's billing
// rows), then the credentials layer, which re-encodes their client secret per reader
// (priority 20 on the same filters) and adds its write guards before any settings save.
require_once get_template_directory() . '/inc/class-zdz-fb-credentials.php';     // ZDZ_Core_FB_Credentials — one billing credential, served to each app family in the format it reads
require_once get_template_directory() . '/inc/class-zdz-core-credentials.php';   // ZDZ_Core_Credentials — Zorderz → Credentials: one key per service, every copy in its reader's format
ZDZ_Core_FB_Credentials::init();
ZDZ_Core_Credentials::init();
// The business's own Google reviews (read-only): its OAuth client is a Credentials entry, registered before the
// credentials layer arms its write guards (after_setup_theme).
require_once get_template_directory() . '/inc/class-zdz-core-google-business.php'; // ZDZ_Core_Google_Business — Connect, the location, the total and average for the home tile
ZDZ_Core_Google_Business::init();
// One-time election of the billing app, on an admin request only (housekeeping, never a front-end request).
add_action( 'admin_init', array( 'ZDZ_Core_FB_Credentials', 'consolidate' ) );

require_once get_template_directory() . '/inc/class-zdz-quiet-hours.php';   // ZDZ_Quiet_Hours — when a phone notification waits: the person's window, the business's, or Core's overnight one
require_once get_template_directory() . '/inc/class-zdz-push-setup.php';    // ZDZ_Push_Setup — GET /zorderz/v1/push/setup asks every <app>.push_setup verb (Settings -> Notifications)
require_once get_template_directory() . '/inc/class-zdz-contacts.php';      // ZDZ_Contacts — the contact log behind "Contacted": log() / reached() / counts(), owed CRM notes, contact.log / contact.counts
ZDZ_Capabilities::init();
ZDZ_Consent::boot();
ZDZ_Quiet_Hours::boot();
ZDZ_Push_Setup::init();
ZDZ_Contacts::boot();
ZDZ_Salt_Watch::boot();
ZDZ_Cred_Expiry::boot();

// ── Kernel: request and outbound safety (BEGIN) ─────────────────────────
// Helpers the apps call before the server sends to an address a person or an administrator
// gave it, or records who asked. No hooks of their own.
require_once get_template_directory() . '/inc/class-zdz-push-endpoint.php'; // ZDZ_Push_Endpoint — a Web Push endpoint is stored and sent to only on a known push service (zdz_push_endpoint_hosts adds hosts)
require_once get_template_directory() . '/inc/class-zdz-plain-text.php';    // ZDZ_Plain_Text — a "<" somebody typed stays one, and the rest of the note with it. Self-boots.
require_once get_template_directory() . '/inc/class-zdz-csv.php';           // ZDZ_Csv — every export writes its cells through it, so a spreadsheet runs none of them as a formula
require_once get_template_directory() . '/inc/class-zdz-fresh-page.php';   // ZDZ_Fresh_Page: after a customer's press the page as it is now, also where the host keeps copies
require_once get_template_directory() . '/inc/class-zdz-mail-address.php';  // ZDZ_Mail_Address: how long an address may be, and an email that goes even when its reply address is refused
add_filter( 'wp_mail', array( 'ZDZ_Mail_Address', 'no_machine_answers' ), 100 );   // what the site writes by itself, no program answers
add_action( 'wp_mail_failed', array( 'ZDZ_Mail_Address', 'line_refused' ) );
require_once get_template_directory() . '/inc/class-zdz-client-ip.php';     // ZDZ_Client_IP — the address a record keeps: REMOTE_ADDR, or a trusted proxy's value on zdz_client_ip; never a forwarded header
require_once get_template_directory() . '/inc/class-zdz-outbound.php';      // ZDZ_Outbound — admin-configured addresses through wp_safe_remote_request(), redirects capped; private only where a service sits there by design
// ── Kernel: request and outbound safety (END) ───────────────────────────

// ── Kernel: public pages read by the server, and long work in steps (BEGIN) ──
require_once get_template_directory() . '/inc/class-zdz-page-fetch.php';   // ZDZ_Page_Fetch — one public https page as text: public addresses only (checked again on every redirect), no cookies, size and time caps, a per-run budget; off on a staging copy
require_once get_template_directory() . '/inc/class-zdz-step-runner.php';  // ZDZ_Step_Runner — a long job as short steps, one request each: one worker a job, Stop, a watchdog
ZDZ_Step_Runner::boot();
// ── Kernel: public pages read by the server, and long work in steps (END) ──

// ── Kernel: privacy and usage records ────────────────────────────────
require_once get_template_directory() . '/inc/class-zdz-access-words.php'; // ZDZ_Access_Words — access codes in other languages, and the business's own words for one
require_once get_template_directory() . '/inc/class-zdz-sealed.php';       // ZDZ_Sealed — the vault for gate, lockbox, alarm, door and keypad codes; POST /zorderz/v1/sealed/<id>/open
require_once get_template_directory() . '/inc/class-zdz-contact-text.php'; // ZDZ_Contact_Text — phones and street addresses as other countries write them, for every place that hides a person's details
require_once get_template_directory() . '/inc/class-zdz-contact-reader.php'; // ZDZ_Contact_Reader — phone numbers and streets however people write them, and what only looks like one
require_once get_template_directory() . '/inc/class-zdz-private.php';      // ZDZ_Private — codes customer details before words reach a model or an app's own tables (ZDZ_Private::for( 'assistant' ))
require_once get_template_directory() . '/inc/class-zdz-sealed-admin.php'; // Zorderz → Gate code key: the codes' key state, printed recovery code, ZDZ_SEALED_KEY
require_once get_template_directory() . '/inc/class-zdz-sealed-scan.php';  // the same page: codes that still stand in older words, counted and then sealed; who opened a code lately
require_once get_template_directory() . '/inc/class-zdz-ask-context.php';  // ZDZ_Ask_Context — "Ask chat about this": a widget's text, privacy-checked, POST /zorderz/v1/ask-context
require_once get_template_directory() . '/inc/class-zdz-usage.php';        // ZDZ_Usage — the Usage view (GET /zorderz/v1/admin/usage), each person's own (GET /zorderz/v1/usage/mine), record()
ZDZ_Sealed::boot();
ZDZ_Sealed_Admin::boot();
ZDZ_Sealed_Scan::boot();
ZDZ_Ask_Context::init();
ZDZ_Usage::boot();
// ── Kernel: the app's own key (BEGIN) ───────────────────────────────────
// One master key of the app's own (ZDZ_APP_KEY, in zdz-secrets.php beside wp-config.php), a subkey per purpose, and
// sealed values that name their key, so that a change to the WordPress salts only signs people out. Nothing calls it
// yet: until that file exists there is only the page Zorderz → App key, and no stored value changes.
require_once get_template_directory() . '/inc/class-zdz-keys.php';         // ZDZ_Keys — the key's state, seal() / open(), mac(), recording the key id; fails closed
require_once get_template_directory() . '/inc/class-zdz-keys-migrate.php'; // ZDZ_Keys_Migrate — jobs on zdz_keys_migrations: batches with read-back, resumable, never wipes
require_once get_template_directory() . '/inc/class-zdz-keys-admin.php';   // Zorderz → App key: key ids only, the jobs, Check a printed key, Record; notices and Site Health
ZDZ_Keys_Admin::boot();
// ── Kernel: the app's own key (END) ─────────────────────────────────────
// ── Kernel: the Ai router ───────────────────────────────────────────────
// One router for every app's Ai call: roles (not model names) resolved through the
// Model Registry's llm_* slots, customer details coded before anything leaves, a
// zero-data-retention guard, spend booked before a call is sent, one ledger row per
// call (numbers only). Nothing is sent until an admin sets the models, their prices
// and a monthly budget (Zorderz → Ai usage → Setup).
require_once get_template_directory() . '/inc/llm/class-zdz-llm-provider.php';           // ZDZ_LLM_Provider (the seam) + ZDZ_LLM_Wire
require_once get_template_directory() . '/inc/class-zdz-llm-guard.php';                  // ZDZ_LLM_Guard — refuses anything outside zero data retention
require_once get_template_directory() . '/inc/llm/class-zdz-llm-anthropic.php';          // the native Messages API adapter
require_once get_template_directory() . '/inc/llm/class-zdz-llm-openai-compatible.php'; // any OpenAI-style provider entry
require_once get_template_directory() . '/inc/llm/class-zdz-llm-poe.php';                // an admin's choice to point a role at the Poe gateway
if ( defined( 'ZDZ_LLM_FAKE' ) && ZDZ_LLM_FAKE ) {
	require_once get_template_directory() . '/inc/llm/class-zdz-llm-fake.php';           // scripted answers, for test runs only
}
require_once get_template_directory() . '/inc/class-zdz-llm-ledger.php';                 // ZDZ_LLM_Ledger — one row per call + the spend holds
require_once get_template_directory() . '/inc/class-zdz-core-llm.php';                   // ZDZ_Core_LLM::ask( $role, $request, $ctx )
require_once get_template_directory() . '/inc/llm/class-zdz-llm-meter.php';              // ZDZ_LLM_Meter — the model gateway's own calls in the same ledger and budget
require_once get_template_directory() . '/inc/class-zdz-plain-letter.php';               // ZDZ_Plain_Words and ZDZ_Plain_Letter — which words are known to be nobody's, for an outside Ai service
require_once get_template_directory() . '/inc/llm/class-zdz-llm-stand-ins.php';          // ZDZ_LLM_Stand_Ins — "[NAME-1]" for every other word, put back in the answer
ZDZ_Outside_Ai::boot();                                                                  // the business's own words for it: Zorderz → Ai usage, knowledge.yml outside_ai
require_once get_template_directory() . '/inc/llm/class-zdz-llm-cover.php';              // ZDZ_LLM_Cover — "[private 1]" for the details an app holds in its own columns
require_once get_template_directory() . '/inc/llm/class-zdz-llm-road.php';               // ZDZ_LLM_Road::ask() — router, else gateway; coded and counted on both
require_once get_template_directory() . '/inc/class-zdz-llm-admin.php';                  // Zorderz → Ai usage (with Setup) and Ai checks
require_once get_template_directory() . '/db/migrate-llm-ledger.php';                    // the ledger and holds tables, once per schema version
ZDZ_Core_LLM::boot();
ZDZ_LLM_Ledger::boot();
ZDZ_LLM_Admin::boot();

require_once get_template_directory() . '/inc/class-zdz-form-keys.php'; // ZDZ_Form_Keys: a page filled in before signing in works whatever a page cache does (its key's clock, and no kept copy)

// ── Kernel: Privacy View and the price book ─────────────────────────────
// ZDZ_Privacy_View boots here, before after_setup_theme: its gate runs first of
// all on that hook, before any plugin's init, for an account an administrator
// has put in Privacy View.
require_once get_template_directory() . '/inc/class-zdz-privacy-view.php';  // ZDZ_Privacy_View — deny-by-default surfaces and pseudonyms for one account; Zorderz → Privacy View look-up
require_once get_template_directory() . '/inc/class-zdz-privacy-view-gate-file.php'; // ZDZ_Privacy_View_Gate_File — the optional must-use file that runs that gate before any plugin loads: status, an administrator's install / update / remove, Site Health
require_once get_template_directory() . '/inc/class-zdz-privacy-asks.php';  // ZDZ_Privacy_Asks — such an account asks to see one photo; the administrator chosen on that page allows it for an hour or denies it
require_once get_template_directory() . '/inc/class-zdz-price-book.php';    // ZDZ_Price_Book — the priced catalog over the Item Engine (grid schemes); costs admin-only; filled by the Identity Pack
require_once get_template_directory() . '/inc/class-zdz-price-book-packages.php'; // ZDZ_Price_Book_Packages — one price for a whole job, its parts listed with a count
require_once get_template_directory() . '/inc/class-zdz-price-book-admin.php'; // Zorderz → Price Book
require_once get_template_directory() . '/inc/class-zdz-price-book-versions.php'; // ZDZ_Price_Book_Versions: every earlier price list, what changed, and bringing one back
require_once get_template_directory() . '/inc/class-zdz-passkey.php';      // ZDZ_Passkey — an account in Privacy View confirms its sign-in with a passkey, when an administrator requires it; Zorderz → Privacy View
ZDZ_Privacy_View::boot();
ZDZ_Privacy_Asks::boot();
ZDZ_Privacy_View_Gate_File::boot();
ZDZ_Passkey::boot();
ZDZ_Price_Book::boot();
ZDZ_Price_Book_Packages::boot();
ZDZ_Price_Book_Admin::init();
ZDZ_Price_Book_Versions::boot();
// ── end Privacy View and the price book ─────────────────────────────────

// ── The assistant's kernel: ask-bar phrases and actions, each person's apps (BEGIN) ──
// The ask bar's rules are data (ZDZ_Ask_Phrases, ZDZ_Ask_Actions), sent to the page so the page and the server run the
// same rules; each person's home apps, at work and after hours, come from ZDZ_For_You. Both reach the page on
// zdzData (askPhrases, forYou), added after the main data block so this stays one self-contained piece.
require_once get_template_directory() . '/inc/class-zdz-ask-phrases.php'; // ZDZ_Ask_Phrases — launch rows, the commission and stock rules (zdz_ask_launch_rows, zdz_ask_trade_words)
require_once get_template_directory() . '/inc/class-zdz-ask-actions.php'; // ZDZ_Ask_Actions — the work people do, said or typed, opens the app that does it (zdz_ask_actions)
require_once get_template_directory() . '/inc/class-zdz-for-you.php';     // ZDZ_For_You — each person's apps by work hours and the hour; POST /zorderz/v1/for-you/reset
ZDZ_For_You::init();
require_once get_template_directory() . '/inc/class-zdz-work-week.php';   // ZDZ_Work_Week — when the business works, day by day (Zorderz, Settings, "When we work")
ZDZ_Work_Week::init();
add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_user_logged_in() || ! function_exists( 'wp_script_is' ) || ! wp_script_is( 'zdz-app-js', 'enqueued' ) ) {
		return;
	}
	$uid  = (int) get_current_user_id();
	$user = wp_get_current_user();
	$role = $user && ! empty( $user->roles ) ? (string) reset( $user->roles ) : '';
	if ( class_exists( 'ZDZ_View_As' ) && ZDZ_View_As::is_emulating() && ZDZ_View_As::get_emulated_role() ) {
		$role = (string) ZDZ_View_As::get_emulated_role();   // the row the page draws is the viewed role's
	}
	$add = array(
		'forYou'     => ZDZ_For_You::for_js( $uid, $role ),
		'askPhrases' => ZDZ_Ask_Phrases::for_js( $uid ),
	);
	wp_add_inline_script( 'zdz-app-js', 'window.zdzData=Object.assign(window.zdzData||{},' . wp_json_encode( $add ) . ');', 'before' );
}, 30 );
// ── The assistant's kernel (END) ──

// ── Goals, personal records, and the media every app shares ───
require_once get_template_directory() . '/inc/class-zdz-user-goals.php';
require_once get_template_directory() . '/inc/class-zdz-personal-records.php';
require_once get_template_directory() . '/inc/class-zdz-file-stream.php'; // ZDZ_File_Stream: a file, or the stretch of it a video player asks for
require_once get_template_directory() . '/inc/class-zdz-user-media.php'; // Shared media management for sketches, photos, documents
require_once get_template_directory() . '/inc/class-zdz-team-files.php'; // ZDZ_Team_Files: the team's files are private media items
require_once get_template_directory() . '/inc/class-zdz-visitor-door.php'; // ZDZ_Visitor_Door: what WordPress tells somebody who is not signed in, and whether the business shows its pages to visitors
require_once get_template_directory() . '/inc/class-zdz-file-door.php'; // ZDZ_File_Door: /?zdz_file=, a stored file for whom it is, where the business's server sends its address there
require_once get_template_directory() . '/inc/class-zdz-file-rule.php'; // ZDZ_File_Rule: that rule for the server, "Who opens a stored file" on Zorderz → Settings
ZDZ_File_Door::boot();
ZDZ_File_Rule::boot();
require_once get_template_directory() . '/inc/class-zdz-media-share.php';  // ZDZ_Media_Share — per-recipient media share grants under the tokened media links
require_once get_template_directory() . '/inc/class-zdz-media-marks.php';  // ZDZ_Media_Marks — drawings on a photo, kept apart from it: per-person layers, sharing, notes; /media/{id}/marks
require_once get_template_directory() . '/inc/class-zdz-media-geocoder.php';   // EXIF inspector: offline reverse geocoder (privacy-first)
require_once get_template_directory() . '/inc/class-zdz-media-exif.php';       // EXIF inspector: report builder
require_once get_template_directory() . '/inc/class-zdz-media-exif-rest.php';  // EXIF inspector: GET /zorderz/v1/media/{id}/exif
require_once get_template_directory() . '/inc/class-zdz-geocoder.php';         // ZDZ_Geocoder — forward geocoder + shared address cache-key contract (networked-off by default). Server-side only; coordinates never cross a client boundary.
require_once get_template_directory() . '/inc/class-zdz-place-names.php';      // ZDZ_Place_Names: the business's own list of places, for a photo's details
require_once get_template_directory() . '/inc/class-zdz-geocoder-settings.php'; // ZDZ_Geocoder_Settings: which service finds addresses on the map (off until an administrator chooses)
ZDZ_Place_Names::boot();
ZDZ_Geocoder_Settings::boot();
require_once get_template_directory() . '/inc/class-zdz-home-start.php';       // ZDZ_Home_Start: which apps stand on home, the day at the top, and the one question a new site asks
ZDZ_Home_Start::init();
require_once get_template_directory() . '/inc/class-zdz-setup.php';            // ZDZ_Setup: what a business says about itself, on the front and as it goes
ZDZ_Setup::init();
require_once get_template_directory() . '/inc/class-zdz-setup-file.php';       // ZDZ_Setup_File: the same as one file, to take along and to bring in
ZDZ_Setup_File::init();
require_once get_template_directory() . '/inc/class-zdz-turned-off.php';       // Zorderz → Turned off as it ships: every feature that waits for a switch or a value, and whether it is on here
ZDZ_Turned_Off::init();
require_once get_template_directory() . '/inc/class-zdz-media-location.php';   // ZDZ_Media_Location — media-set location classifier (answers with one word, never a coordinate).
require_once get_template_directory() . '/inc/class-zdz-magic-link-bridge.php'; // PWA magic login bridge
require_once get_template_directory() . '/inc/class-zdz-login-next.php';         // ZDZ_Login_Next — signing in returns to the in-app page that asked for it (same-site, allow-listed paths only)
require_once get_template_directory() . '/inc/class-zdz-signin-routes.php';      // ZDZ_Signin_Routes — sign-in codes kept per account, backup sign-in addresses, the one-time code a person gives; Zorderz → Sign-in routes
ZDZ_Signin_Routes::boot();
require_once get_template_directory() . '/inc/class-zdz-one-at-a-time.php';      // ZDZ_One_At_A_Time::with(): look and change as one step, for two requests in the same moment
require_once get_template_directory() . '/inc/class-zdz-password-signin.php';    // ZDZ_Password_Signin: a strong password as the second way in, off as it ships
ZDZ_Password_Signin::init();
require_once get_template_directory() . '/inc/class-zdz-alert-router.php'; // Cross-plugin alert routing + notification delivery
require_once get_template_directory() . '/inc/class-zdz-alert-grants-setting.php'; // ZDZ_Alert_Grants_Setting: "Notices for the field and the shop" on Zorderz -> Settings
ZDZ_Alert_Grants_Setting::boot();
require_once get_template_directory() . '/inc/class-zdz-data-portability.php'; // Company Data Export / Import (portability, backup, migration) under Tools -> Zorderz Data
require_once get_template_directory() . '/inc/class-zdz-tour.php'; // the guided tour, offered once the sample company is loaded (ZDZ_Tour; player in assets/js/zdz-tour.js)
require_once get_template_directory() . '/inc/class-zdz-site-clock.php'; // ZDZ_Site_Clock: Home asks an administrator for the time zone while nobody has set one
ZDZ_Site_Clock::boot();
require_once get_template_directory() . '/inc/class-zdz-apps-autoinstall.php'; // One-upload onboarding — the active theme installs + activates the bundled apps plugin once, so a first install is a single upload
require_once get_template_directory() . '/db/migrate-goals-and-records.php'; // zdz_user_goals and zdz_personal_records tables
require_once get_template_directory() . '/db/migrate-alert-router.php'; // zdz_notifications table
require_once get_template_directory() . '/db/migrate-bell.php';         // the bell's first day: alerts older than 30 days marked read
require_once get_template_directory() . '/db/migrate-places.php';       // zdz_places: the geocoder's permanent cache
require_once get_template_directory() . '/db/migrate-privacy-asks.php'; // zdz_privacy_asks: the asks to see a photo (Privacy View)

// Initialize PWA Magic Link Bridge (registers REST routes + login_redirect filter)
ZDZ_Magic_Link_Bridge::get_instance();

// Initialize View-As role switcher (registers hooks before 'init' fires)
ZDZ_View_As::init();

// Company Data Export / Import (admin_menu + admin_post handlers)
ZDZ_Data_Portability::init();

// One-upload onboarding — install + activate the bundled apps plugin once.
ZDZ_Apps_AutoInstall::init();

// Initialize Singleton Classes
add_action( 'init', function() {
	ZDZ_Core_Settings::get_instance();
	ZDZ_Plugin_API::get_instance();
	ZDZ_Rest_API::get_instance();
	ZDZ_Admin_Dashboard::get_instance();
	ZDZ_KPI_Metrics::get_instance();
	ZDZ_Alert_Router::get_instance(); // Alert routing + notification delivery
} );

// Theme Setup
add_action( 'after_setup_theme', function() {
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'html5', [ 'search-form', 'comment-form', 'comment-list', 'gallery', 'caption', 'style', 'script' ] );
	add_theme_support( 'woocommerce' );
	add_theme_support( 'custom-logo' );

	register_nav_menus( [
		'primary' => __( 'Primary Menu', 'zorderz' ),
	] );
} );

/* ── Strip WordPress core bloat ──
 * This SPA doesn't use the block editor, emoji detection, oEmbed, or RSS
 * feeds. Each of these adds render-blocking or parser-blocking resources
 * to <head> via wp_head(). Removing them cuts 3-5 HTTP requests and ~60KB
 * of CSS/JS the browser would otherwise download and parse before the
 * skeleton can paint.
 */

// Remove emoji detection script + inline CSS (~15KB JS + inline CSS)
remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
remove_action( 'wp_print_styles', 'print_emoji_styles' );
remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
remove_action( 'admin_print_styles', 'print_emoji_styles' );

// Remove block editor CSS — this is a custom SPA, no Gutenberg blocks
// Also remove WooCommerce frontend CSS — the SPA doesn't render WC
// elements (cart, product pages) on the front page. WC styles are only
// needed on the register page (handled by page-register.php separately).
add_action( 'wp_enqueue_scripts', function() {
	wp_dequeue_style( 'wp-block-library' );
	wp_dequeue_style( 'wp-block-library-theme' );
	wp_dequeue_style( 'global-styles' );       // WP 5.9+ global styles
	wp_dequeue_style( 'classic-theme-styles' ); // WP 6.1+ classic theme compat
	// WooCommerce frontend CSS (~30KB combined, all render-blocking)
	if ( ! is_page( 'register' ) ) {
		wp_dequeue_style( 'woocommerce-general' );
		wp_dequeue_style( 'woocommerce-layout' );
		wp_dequeue_style( 'woocommerce-smallscreen' );
		wp_dequeue_style( 'wc-blocks-style' );
		wp_dequeue_style( 'wc-blocks-vendors-style' );
	}
}, 100 ); // Priority 100 = runs after core + plugin enqueues

// Remove oEmbed discovery links + scripts (not used in this SPA)
remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
remove_action( 'wp_head', 'wp_oembed_add_host_js' );

// Remove RSS feed links from <head> (SPA has no feed)
remove_action( 'wp_head', 'feed_links', 2 );
remove_action( 'wp_head', 'feed_links_extra', 3 );

// Remove WP version meta tag (security + no value for SPA)
remove_action( 'wp_head', 'wp_generator' );

// Remove wlwmanifest + RSD links (XML-RPC era relics)
remove_action( 'wp_head', 'wlwmanifest_link' );
remove_action( 'wp_head', 'rsd_link' );

// Remove REST API discovery link (SPA already knows its API URL via zdzData)
remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );

// Remove shortlink
remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );

// Enqueue Scripts and Styles
add_action( 'wp_enqueue_scripts', function() {
	// get( 'Version' ) can be '' this early on some hosts; WordPress would then put its own version after ?ver=, which
	// no update of the theme changes.
	$version = wp_get_theme()->get( 'Version' );
	if ( ! is_string( $version ) || $version === '' ) {
		$version = ZDZ_THEME_VER_FLOOR; // single source — see the constant's docblock
	}

	// The theme's own files carry the time they last changed (?ver=<version>.<time>), so every cache takes a changed file
	// at once. No time to be had: the version alone.
	$asset_ver = function( $rel_path ) use ( $version ) {
		$abs   = get_template_directory() . $rel_path;
		$mtime = @filemtime( $abs );
		return $mtime ? ( $version . '.' . $mtime ) : $version;
	};

	// The font (Inter) and the icons (Lucide) come from the theme itself: no other server is asked before the page is drawn.
	wp_enqueue_style( 'zdz-fonts', get_template_directory_uri() . '/assets/css/fonts.css', [], $asset_ver( '/assets/css/fonts.css' ) );
	wp_enqueue_script( 'zdz-lucide', get_template_directory_uri() . '/assets/js/vendor/lucide.min.js', [], $version, true );

	wp_enqueue_style( 'zdz-style', get_stylesheet_uri(), [ 'zdz-fonts' ], $asset_ver( '/style.css' ) );
	wp_enqueue_style( 'zdz-app-css', get_template_directory_uri() . '/assets/css/app.css', [ 'zdz-fonts' ], $asset_ver( '/assets/css/app.css' ) );
	wp_enqueue_style( 'zdz-bug-reporter-css', get_template_directory_uri() . '/assets/css/bug-reporter.css', [ 'zdz-app-css' ], $asset_ver( '/assets/css/bug-reporter.css' ) );
	if ( class_exists( 'ZDZ_App_Groups' ) ) {
		wp_add_inline_style( 'zdz-app-css', ZDZ_App_Groups::css_vars() ); // the five group colours + the reserved "needs you" colour
	}

	wp_enqueue_script( 'zdz-overlay-escape-js', get_template_directory_uri() . '/assets/js/overlay-escape.js', [], $asset_ver( '/assets/js/overlay-escape.js' ), true );
	wp_enqueue_script( 'zdz-app-js', get_template_directory_uri() . '/assets/js/app.js', ['zdz-lucide', 'zdz-overlay-escape-js'], $asset_ver( '/assets/js/app.js' ), true );
	wp_enqueue_script( 'zdz-bridge-js', get_template_directory_uri() . '/assets/js/bridge.js', ['zdz-app-js'], $asset_ver( '/assets/js/bridge.js' ), true );
	// The kit of parts (ZDZ.ui): one loader, toast, sheet, request helper, person badge and paper for every app.
	wp_enqueue_style( 'zdz-kit-css', get_template_directory_uri() . '/assets/css/zdz-kit.css', [ 'zdz-app-css' ], $asset_ver( '/assets/css/zdz-kit.css' ) );
	wp_enqueue_script( 'zdz-kit-js', get_template_directory_uri() . '/assets/js/zdz-kit.js', [ 'zdz-app-js' ], $asset_ver( '/assets/js/zdz-kit.js' ), true );
	// The usage-records card (does nothing while the card is off).
	wp_enqueue_style( 'zdz-consent-css', get_template_directory_uri() . '/assets/css/consent.css', [ 'zdz-kit-css' ], $asset_ver( '/assets/css/consent.css' ) );
	wp_enqueue_script( 'zdz-consent-js', get_template_directory_uri() . '/assets/js/zdz-consent.js', [ 'zdz-kit-js' ], $asset_ver( '/assets/js/zdz-consent.js' ), true );
	// Settings -> Notifications: one switch for phone notifications on this device (ZDZPush), the self-heal on each
	// start, and the routine an app's own bell runs. Before the bell, which asks it.
	wp_enqueue_style( 'zdz-push-css', get_template_directory_uri() . '/assets/css/push.css', [ 'zdz-kit-css' ], $asset_ver( '/assets/css/push.css' ) );
	wp_enqueue_script( 'zdz-push-js', get_template_directory_uri() . '/assets/js/zdz-push.js', [ 'zdz-kit-js' ], $asset_ver( '/assets/js/zdz-push.js' ), true );
	// The bell: ZDZ_Alert_Router's in-app alerts, on the home screen and the bottom navigation.
	wp_enqueue_style( 'zdz-bell-css', get_template_directory_uri() . '/assets/css/bell.css', [ 'zdz-kit-css' ], $asset_ver( '/assets/css/bell.css' ) );
	wp_enqueue_script( 'zdz-bell-js', get_template_directory_uri() . '/assets/js/zdz-bell.js', [ 'zdz-kit-js', 'zdz-push-js' ], $asset_ver( '/assets/js/zdz-bell.js' ), true );
	// The bell's words on the bottom bar, in the site's language.
	wp_localize_script( 'zdz-bell-js', 'zdzBellText', [
		'notices' => __( 'Notices', 'zorderz' ),
		/* translators: %d: how many notices are unread */
		'unread'  => __( 'Notices, %d unread', 'zorderz' ),
	] );
	// The day at the top of home, "Add apps", and the one question of a new site. After the kit, and before the page starts.
	wp_enqueue_style( 'zdz-home-css', get_template_directory_uri() . '/assets/css/home.css', [ 'zdz-app-css', 'zdz-kit-css' ], $asset_ver( '/assets/css/home.css' ) );
	wp_enqueue_script( 'zdz-home-js', get_template_directory_uri() . '/assets/js/zdz-home.js', [ 'zdz-app-js', 'zdz-kit-js' ], $asset_ver( '/assets/js/zdz-home.js' ), true );
	// "Fill it all in", and the one thing that is asked when it is needed: for whoever may set the business up. Before the apps, which ask it.
	if ( ZDZ_Setup::may( (int) get_current_user_id() ) ) {
		wp_enqueue_script( 'zdz-setup-js', get_template_directory_uri() . '/assets/js/zdz-setup.js', [ 'zdz-kit-js' ], $asset_ver( '/assets/js/zdz-setup.js' ), true );
		wp_enqueue_script( 'zdz-mine-js', get_template_directory_uri() . '/assets/js/zdz-mine.js', [ 'zdz-setup-js', 'zdz-home-js' ], $asset_ver( '/assets/js/zdz-mine.js' ), true );   // what the business has built up, and the file to take along
	}
	// Settings → Password, where a password is a second way in.
	if ( ZDZ_Password_Signin::may( (int) get_current_user_id() ) ) {
		wp_enqueue_script( 'zdz-password-js', get_template_directory_uri() . '/assets/js/zdz-password.js', [ 'zdz-kit-js' ], $asset_ver( '/assets/js/zdz-password.js' ), true );
	}
	// Contacts made from the page: marked Call / Text / E-mail taps, and "How did the call go?".
	wp_enqueue_script( 'zdz-contacts-js', get_template_directory_uri() . '/assets/js/zdz-contacts.js', [ 'zdz-kit-js' ], $asset_ver( '/assets/js/zdz-contacts.js' ), true );
	// Settings → Your app use: this person's own last 30 days (draws nothing for the shared device or in Demo Mode).
	wp_enqueue_script( 'zdz-usage-js', get_template_directory_uri() . '/assets/js/zdz-usage.js', [ 'zdz-kit-js' ], $asset_ver( '/assets/js/zdz-usage.js' ), true );
	// "Ask chat about this" on every widget: the server (ZDZ_Ask_Context) removes private details before the preview.
	wp_enqueue_style( 'zdz-ask-chat-css', get_template_directory_uri() . '/assets/css/ask-chat.css', [ 'zdz-app-css' ], $asset_ver( '/assets/css/ask-chat.css' ) );
	wp_enqueue_script( 'zdz-ask-chat-js', get_template_directory_uri() . '/assets/js/ask-chat.js', [ 'zdz-bridge-js' ], $asset_ver( '/assets/js/ask-chat.js' ), true );
	wp_enqueue_script( 'zdz-bug-reporter-js', get_template_directory_uri() . '/assets/js/bug-reporter.js', ['zdz-app-js'], $asset_ver( '/assets/js/bug-reporter.js' ), true );
	// The guided tour: drawn only while a tour is offered to this person (an administrator's once the sample company is
	// loaded, everyone else's on any site), or the person can switch the team tours; see ZDZ_Tour.
	if ( class_exists( 'ZDZ_Tour' ) && ZDZ_Tour::page_needs( get_current_user_id() ) ) {
		wp_enqueue_style( 'zdz-tour-css', get_template_directory_uri() . '/assets/css/zdz-tour.css', [ 'zdz-app-css' ], $asset_ver( '/assets/css/zdz-tour.css' ) );
		wp_enqueue_script( 'zdz-tour-js', get_template_directory_uri() . '/assets/js/zdz-tour.js', [ 'zdz-bridge-js' ], $asset_ver( '/assets/js/zdz-tour.js' ), true );
	}
	// "Set your clock", on an administrator's Home while the site has no time zone; its card looks like the tour's.
	if ( class_exists( 'ZDZ_Site_Clock' ) && ZDZ_Site_Clock::page_needs( get_current_user_id() ) ) {
		wp_enqueue_style( 'zdz-tour-css', get_template_directory_uri() . '/assets/css/zdz-tour.css', [ 'zdz-app-css' ], $asset_ver( '/assets/css/zdz-tour.css' ) );
		wp_enqueue_script( 'zdz-site-clock-js', get_template_directory_uri() . '/assets/js/site-clock.js', [ 'zdz-app-js' ], $asset_ver( '/assets/js/site-clock.js' ), true );
		wp_localize_script( 'zdz-site-clock-js', 'zdzClockCard', ZDZ_Site_Clock::for_js() );
	}

	// EXIF inspector: on-demand photo metadata panel. CSS depends on
	// zdz-app-css for the shared design tokens; JS depends on zdz-app-js so the
	// localized `zdzData` (carrying the wp_rest nonce the panel sends as
	// X-WP-Nonce) is defined before the panel runs. The REST route self-registers.
	wp_enqueue_style(
		'zdz-exif-panel-css',
		get_template_directory_uri() . '/assets/css/exif-panel.css',
		[ 'zdz-app-css' ],
		$asset_ver( '/assets/css/exif-panel.css' )
	);
	wp_enqueue_script(
		'zdz-exif-panel-js',
		get_template_directory_uri() . '/assets/js/exif-panel.js',
		[ 'zdz-app-js' ],   // dependency is REQUIRED — guarantees window.zdzData (wp_rest nonce) first
		$asset_ver( '/assets/js/exif-panel.js' ),
		true
	);

	// Dragging the home tiles into another order, and the strip of personal records. It switches itself off for the
	// session when something in it fails.
	wp_enqueue_style(
		'zdz-dashboard-personalization-css',
		get_template_directory_uri() . '/assets/css/dashboard-personalization.css',
		[ 'zdz-app-css' ],
		$version
	);
	wp_enqueue_script(
		'zdz-dashboard-personalization-js',
		get_template_directory_uri() . '/assets/js/dashboard-personalization.js',
		[ 'zdz-app-js' ],
		$version,
		true
	);

	$user_id = get_current_user_id();
	$user = wp_get_current_user();
	$roles = (array) $user->roles;
	$role = ! empty( $roles ) ? $roles[0] : '';
	$display_name = $user->display_name;
	$initial = ! empty( $display_name ) ? substr( $display_name, 0, 1 ) : '';

	$user_initials = (string) get_user_meta( $user_id, 'zdz_user_initials', true );
	$user_notes    = (string) get_user_meta( $user_id, 'zdz_user_notes', true );

	$first_name = $user->first_name;
	if ( empty( $first_name ) ) {
		// Many have only the name WordPress gave the account: "Good evening" is better than "Good evening, admin".
		$first_name = $display_name === $user->user_login && ( 'admin' === strtolower( $display_name ) || ( class_exists( 'ZDZ_Home_Start' ) && ZDZ_Home_Start::alone() ) ) ? '' : explode( ' ', $display_name )[0];
	}

	// View-As: override effective role for frontend rendering
	$effective_role = $role;
	if ( class_exists( 'ZDZ_View_As' ) && ZDZ_View_As::is_emulating() ) {
		$effective_role = ZDZ_View_As::get_emulated_role();
	}

	// The shared device greets by the business's name, not by its account's ("General"): everybody uses it. The role in
	// effect decides, so an administrator previewing it sees the same. Filter zdz_general_greeting_name.
	if ( 'zdz_general' === $effective_role ) {
		$first_name = apply_filters(
			'zdz_general_greeting_name',
			( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ) ) ?: 'there'   // "Good afternoon, Example Co", or "... there"
		);
	}

	$is_admin = ZDZ_User_Roles::is_admin_role( $effective_role );

	// Human-readable role label for display
	$role_labels  = ZDZ_User_Roles::get_role_labels();
	$role_label   = $role_labels[ $effective_role ] ?? ucfirst( str_replace( [ 'zdz_', '_' ], [ '', ' ' ], $effective_role ) );

	$custom_logo_id  = get_theme_mod( 'custom_logo' );
	$custom_logo_url = $custom_logo_id ? wp_get_attachment_image_url( $custom_logo_id, 'full' ) : '';

	$logo_light = get_theme_mod( 'zdz_logo_light', '' );
	$logo_dark  = get_theme_mod( 'zdz_logo_dark', '' );
	$logo_vertical = get_theme_mod( 'zdz_logo_vertical', '' );

	// Logo variant fallbacks — if only one variant is uploaded,
	// use it for both so the logo never goes blank on theme switch.
	if ( empty( $logo_dark ) && ! empty( $logo_light ) ) {
		$logo_dark = $logo_light;
	}
	if ( empty( $logo_light ) && ! empty( $logo_dark ) ) {
		$logo_light = $logo_dark;
	}

	$zdz_data = [
		'nonce'          => wp_create_nonce( 'wp_rest' ),
		'apiUrl'         => esc_url_raw( rest_url( ZDZ_REST_NS . '/' ) ),
		'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
		'userId'         => $user_id,
		'userRole'       => $effective_role,
		'userRoleLabel'  => $role_label,
		'privacyView'    => ZDZ_Privacy_View::is_on( $user_id ), // this page is an account's in Privacy View (its photos can be asked for; nothing of its home is kept in the browser)
		'isAdmin'        => $is_admin,
		'userName'       => $display_name,
		'userInitial'    => $initial,
		'userInitials'   => $user_initials,
		'userNotes'      => $user_notes,
		'apps'           => ZDZ_Plugin_API::get_instance()->get_user_app_configs( $user_id ),
		'appOrder'       => get_user_meta( $user_id, 'zdz_app_order', true ) ?: [],
		'widgetOrder'    => get_user_meta( $user_id, 'zdz_dash_widget_order', true ) ?: [],
		// ── Home screen: the focus view, pins, each person's apps and the ask bar's rules ──
		// focusView: tapping an app opens it as its own page, unless the person turned it off in Settings (a site
		// changes the default with the 'zdz_focus_view_default' filter). homePins: the widgets this person keeps on
		// home. forYou: this person's apps ranked for work hours and after hours, with their hours and the site's
		// zone (null for the shared device, or when that service is not installed). askPhrases: the ask bar's
		// phrase rules, the one copy the page and ZDZ_Orchestrator both run (null when not installed: the page
		// uses its own written-out rules). askHint: the business's own trade words that also mark a typed question
		// for the quick answers ('' when it lists none; ZDZ_Orchestrator::quick_hint_pattern()).
		'focusView'      => ZDZ_Rest_API::focus_view_for( $user_id ),
		'homePins'       => ZDZ_Rest_API::home_pins_for( $user_id ),
		'forYou'         => ( class_exists( 'ZDZ_For_You' ) && method_exists( 'ZDZ_For_You', 'for_js' ) ) ? ZDZ_For_You::for_js( $user_id, $effective_role ) : null,
		'askPhrases'     => ( is_user_logged_in() && class_exists( 'ZDZ_Ask_Phrases' ) && method_exists( 'ZDZ_Ask_Phrases', 'for_js' ) ) ? ZDZ_Ask_Phrases::for_js( (int) $user_id ) : null,
		'askHint'        => ZDZ_Orchestrator::quick_hint_pattern(),
		// The apps this business keeps on home (null: every app), the day at the top, and the question a new site asks.
		'home'           => ZDZ_Home_Start::for_js( (int) $user_id ),
		'setup'          => ZDZ_Setup::for_js( (int) $user_id ),   // null for whoever may not
		'mine'           => ZDZ_Setup_File::for_js( (int) $user_id ),   // the same for one person: so far, and the file
		'password'       => ZDZ_Password_Signin::for_js( (int) $user_id ),   // Settings → Password; null where a password opens nothing here
		// ── end home screen ──
		'themeVersion'   => $version,
		'homeUrl'        => home_url( '/' ),
		'adminUrl'       => admin_url(),
		'logoutUrl'      => wp_logout_url( zdz_login_page_url() ),
		'userFirstName'  => $first_name,
		'customLogoUrl'  => $custom_logo_url,
		'logoLight'      => $logo_light,
		'logoDark'       => $logo_dark,
		'logoVertical'   => $logo_vertical,
		'reviewBridge'   => ( new ZDZ_Core_ReviewBridge() )->is_configured(),
		'dataPermissions' => class_exists( 'ZDZ_Data_Permissions' ) ? ZDZ_Data_Permissions::resolve( $user_id ) : [], // Cross-plugin data permissions for frontend gating
		// Kiosk / Demo mode flags. These are computed against the
		// REAL (cookie-authenticated) administrator — NOT the switched runtime
		// user — so the SPA shows the right control in each state:
		//   • kioskDemoActive = true  → currently running as the General
		//     account via demo mode; show the PIN-protected "Exit Demo" control.
		//   • canEnterKiosk   = true  → a genuine admin who is NOT yet in demo
		//     mode; show the "Enter Demo / Kiosk Mode" button in Settings.
		// During an active demo, the runtime user is the kiosk account (so
		// isAdmin is false and the WP-Admin link is hidden), but kioskDemoActive
		// stays true so the exit affordance remains available.
		'kioskDemoActive' => class_exists( 'ZDZ_Kiosk_Demo' ) && ZDZ_Kiosk_Demo::is_active(),
		'canEnterKiosk'   => class_exists( 'ZDZ_Kiosk_Demo' )
			&& ! ZDZ_Kiosk_Demo::is_active()
			&& user_can( ZDZ_Kiosk_Demo::get_real_user_id_public(), 'manage_options' )
			&& ZDZ_Kiosk_Demo::get_target_user_id() > 0,
		'appGroups'       => class_exists( 'ZDZ_App_Groups' ) ? ZDZ_App_Groups::for_js() : [],      // the five groups in launcher order + the "needs you" colour
		'people'          => class_exists( 'ZDZ_Person_Color' ) ? ZDZ_Person_Color::for_js() : [],  // initials, tone and shape per person — no names, no e-mails
		'consent'         => class_exists( 'ZDZ_Consent' ) ? ZDZ_Consent::for_page( $user_id ) : [ 'on' => false ],
		// The bell is drawn for a signed-in person, never the shared device and never in Demo Mode (the server
		// refuses them too). siteOffsetMin turns the alerts' site-local times into "5 min ago".
		'bellOn'          => is_user_logged_in() && ! ( class_exists( 'ZDZ_Kiosk_Demo' ) && ZDZ_Kiosk_Demo::is_active() )
			&& ! ( class_exists( 'ZDZ_Alert_Router' ) && ZDZ_Alert_Router::is_kiosk_user( $user_id ) ),
		'siteOffsetMin'   => (int) round( (float) get_option( 'gmt_offset', 0 ) * 60 ),
		// Settings -> Notifications is drawn on the same terms as the bell (GET /zorderz/v1/push/setup refuses the rest).
		'pushOn'          => is_user_logged_in() && class_exists( 'ZDZ_Push_Setup' ) && ZDZ_Push_Setup::allowed( $user_id ),
		// The name on the Home Screen icon, for the iPhone steps in Settings -> Notifications.
		'appName'         => class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.pwa.short_name', ZDZ_Business_Profile::name() ) : get_bloginfo( 'name' ),
		// The business's money sign and language (Business Profile → Locale), for the page's own sums and dates:
		// ZDZ.ui.money(), .num() and .ymd() read them.
		'currencySign'    => class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency_sign', '$' ) : '$',
		'locale'          => class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::js_locale() : 'en-US',
		// Units, the words for postal code and region, the clock and number grouping (ZDZ.ui.units(), .temp(), …).
		'l10n'            => class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::l10n_for_js() : null,
		// The activity beacon's settings: beat = the one heartbeat rhythm; rec = may this page's person be recorded at
		// all (ZDZ_Consent::may_record), so a "no" sends nothing; mine = Settings → Your app use is drawn (never the
		// shared device, never Demo Mode).
		'track'           => [
			'beat' => ZDZ_Admin_Dashboard::HEARTBEAT_S,
			'rec'  => is_user_logged_in() && ZDZ_Admin_Dashboard::may_record( $user_id ),
			'mine' => is_user_logged_in() && class_exists( 'ZDZ_Usage' ) && ! ZDZ_Usage::is_shared( $user_id ) && ! ( class_exists( 'ZDZ_Kiosk_Demo' ) && ZDZ_Kiosk_Demo::is_active() ),
		],
		'askChatApps'     => class_exists( 'ZDZ_Ask_Context' ) ? ZDZ_Ask_Context::chat_apps() : [],
		'customerLinkPatterns' => zdz_customer_link_patterns(), // regex sources the kit's paper may copy as a customer link
		// This person's guided tour (an administrator's sample tour or a team member's own), their place in it, and for
		// someone who can change the settings the team tours' switch; or only {available:false} (ZDZ_Tour::for_js).
		'tour'            => class_exists( 'ZDZ_Tour' ) ? ZDZ_Tour::for_js( (int) $user_id ) : [ 'available' => false ],
	];

	wp_localize_script( 'zdz-app-js', 'zdzData', $zdz_data );
} );

/* ── Minimal Service Worker for the PWA login bridge ──
 * A page cache or CDN still handles all caching (browser cache headers). The SW
 * has a minimal scope: it handles the virtual /_zdz-bridge-token endpoint used
 * to pass auth tokens from Safari to the standalone PWA via CacheStorage, plus
 * the network-first shell and the camera upload drain. No asset caching logic.
 *
 * The SW must be registered for ALL users (including logged-out) because
 * the bridge operates during the login flow.
 *
 * Virtual /sw.js endpoint: serves the theme's sw.js from root scope.
 */
add_action( 'template_redirect', function () {
	$path = trim( zdz_request_path(), '/' );

	// Many managed hosts configure nginx to serve *.js paths statically and to
	// 404 a .js URL that has no physical file, without ever consulting
	// WordPress. On such a host navigator.serviceWorker.register('/sw.js')
	// fails silently: no PWA bridge SW, no camera Background-Sync drain, and no
	// service worker to keep app shells fresh. The SW is therefore ALSO served
	// at the extension-less path /zdz-sw, which nginx passes through to
	// WordPress like any permalink. Registration (below) points there; /sw.js
	// is kept for hosts that route it to WordPress.
	if ( 'sw.js' !== $path && 'zdz-sw' !== $path ) {
		return;
	}

	$sw_file = get_template_directory() . '/sw.js';
	if ( ! file_exists( $sw_file ) ) {
		status_header( 404 );
		exit;
	}

	// WordPress marks this unknown path 404 in the main query (handle_404)
	// BEFORE template_redirect fires, so without an explicit status the route
	// serves the sw.js BODY with a 404 status line, and browsers REFUSE to
	// register a service worker from a non-200 response. Another app's
	// service worker would then take the root scope and the network-first
	// shell and self-heal flows would never run. status_header(200) prevents it.
	status_header( 200 );
	header( 'Content-Type: application/javascript; charset=utf-8' );
	header( 'Service-Worker-Allowed: /' );
	header( 'Cache-Control: no-cache, no-store, must-revalidate' );
	header( 'X-Robots-Tag: none' );

	readfile( $sw_file );
	exit;
}, 1 ); // Priority 1: run before access control

/**
 * /zdz-version — tiny JSON version beacon for the installed-PWA freshness
 * cycle. The SW update check compares sw.js bytes; this beacon catches
 * everything the byte-diff can't see (the inline registration script, theme +
 * component versions) for PWAs that stay open for days without a navigation.
 * Extension-less for the same nginx reason as /zdz-sw; no-store so no cache
 * layer (host page cache, optimisation plugin, browser HTTP cache) can pin it.
 */
add_action( 'template_redirect', function () {
	$path = trim( zdz_request_path(), '/' );
	if ( 'zdz-version' !== $path ) {
		return;
	}

	// Same empty-version hardening as the enqueue callback (see ZDZ_THEME_VER_FLOOR).
	$theme_ver = wp_get_theme()->get( 'Version' );
	if ( ! is_string( $theme_ver ) || $theme_ver === '' ) {
		$theme_ver = ZDZ_THEME_VER_FLOOR; // single source — see the constant's docblock
	}

	$out  = array( 'theme' => (string) $theme_ver );
	$list = array(
		'apps' => 'ZDZ_APPS_VERSION', // the apps come in one bundle: a theme that is newer than its apps shows here
		'zana' => 'ZANA_VERSION',
		'zest' => 'ZEST_VERSION',
		'zcc'  => 'ZCC_VERSION',
		'zsch' => 'ZSCH_VERSION',
		'zim'  => 'ZIM_VERSION',
		'zdzpvg' => 'ZDZ_PV_GATE_VERSION', // the Privacy View early gate, when its must-use file is installed
	);
	/**
	 * What /zdz-version tells beside the theme: short name => the name of a constant ('MY_APP_VERSION' or
	 * 'My_App::VERSION'). A business's own app adds itself here. An answer that is no list is not taken, so nobody can
	 * silence the page by mistake. Nothing is loaded for it and nothing is read from the database.
	 */
	$more = apply_filters( 'zdz_version_components', $list );
	foreach ( is_array( $more ) && $more ? $more : $list as $key => $const ) {
		if ( ! is_string( $const ) || ! preg_match( '/^(?:([A-Za-z_\\\\][\w\\\\]*)::)?[A-Za-z_]\w*$/', $const, $m ) || ( ! empty( $m[1] ) && ! class_exists( $m[1], false ) ) ) {
			continue;
		}
		if ( defined( $const ) && is_scalar( constant( $const ) ) && 'theme' !== $key ) {
			$out[ sanitize_key( (string) $key ) ] = (string) constant( $const );
		}
	}

	status_header( 200 ); // WP pre-marks unknown paths 404 (see the /zdz-sw note)
	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
	header( 'X-Robots-Tag: none' );
	echo wp_json_encode( $out );
	exit;
}, 1 );

// SW registration — runs for all users (logged-in and logged-out)
// Registers /zdz-sw (extension-less; see the route handler above for why /sw.js
// cannot be served on some hosts). Default scope for a root-level script URL
// is '/', and the route also sends Service-Worker-Allowed: /.
add_action( 'wp_footer', function () {
	if ( ! is_user_logged_in() && class_exists( 'ZDZ_Visitor_Door' ) && ZDZ_Visitor_Door::opens() ) {
		return; // a page of the business's website, not the app
	}
	// Same empty-version hardening as the enqueue callback (see ZDZ_THEME_VER_FLOOR).
	$zdz_boot_ver = wp_get_theme()->get( 'Version' );
	if ( ! is_string( $zdz_boot_ver ) || $zdz_boot_ver === '' ) {
		$zdz_boot_ver = ZDZ_THEME_VER_FLOOR; // the boot version the update toast compares against
	}
	// Theme-SW registration is FLAG-GATED (default off). Another app's service
	// worker may own scope '/' carrying its push subscriptions; registering this
	// one as well would make the two workers REPLACE each other on alternating
	// page loads (network-first shell vs push). Until one worker carries both,
	// set the option zdz_sw_register='on' only for testing.
	$zdz_sw_on = ( 'on' === get_option( 'zdz_sw_register', 'off' ) );
	?>
	<script>
	(function () {
		var bootVer = <?php echo wp_json_encode( (string) $zdz_boot_ver ); ?>;

		var toastShown = false;
		function zdzUpdateToast(onTap) {
			if (toastShown || !document.body) { return; }
			toastShown = true;
			var t = document.createElement('div');
			t.id = 'zdz-update-toast';
			t.setAttribute('role', 'status');
			t.style.cssText = 'position:fixed;left:50%;transform:translateX(-50%);' +
				'bottom:calc(96px + env(safe-area-inset-bottom, 0px));z-index:2147483000;' +
				'background:var(--sys-surface-raised, var(--sys-surface, #1c2333));' +
				'color:var(--sys-text, var(--sys-on-surface, #ffffff));' +
				'border:1px solid var(--sys-outline-variant, #3a4358);border-radius:999px;' +
				'padding:6px 8px 6px 18px;font-family:inherit;font-size:14px;font-weight:600;' +
				'line-height:1.2;box-shadow:0 6px 24px rgba(0,0,0,.35);' +
				'display:flex;gap:8px;align-items:center;max-width:calc(100vw - 32px);';
			var label = document.createElement('span');
			label.textContent = 'App update ready';
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.textContent = 'Refresh';
			btn.style.cssText = 'all:unset;cursor:pointer;box-sizing:border-box;' +
				'color:var(--sys-primary, #7aa2ff);font-weight:700;font-size:14px;' +
				'min-height:44px;min-width:44px;display:inline-flex;align-items:center;' +
				'justify-content:center;padding:0 10px;';
			btn.addEventListener('click', function () {
				try { t.remove(); } catch (e) {}
				onTap();
			});
			t.appendChild(label);
			t.appendChild(btn);
			document.body.appendChild(t);
		}

		// ── FRESHNESS CYCLE — SW-INDEPENDENT ────────────────────────────
		// The /zdz-version poll and the update pill run unconditionally, so a
		// service worker that fails to register cannot park them. The SW
		// update() ride-along happens only when a registration exists
		// (window.__zdzReg).
		var lastCheck = Date.now();
		var verNagged = false;
		// An ordinary reload may bring the same kept page again (a phone's own store, a page cache), so the address
		// changes: "cb" is a name every gate of this site lets through.
		function zdzBustReload() {
			try {
				var u = new URL(window.location.href);
				u.searchParams.set('cb', Date.now().toString(36));
				window.location.replace(u.toString());
			} catch (e) { window.location.reload(); }
		}
		// Somebody who has begun is never interrupted: a box with the cursor in it, or anything typed or picked since the
		// page opened, wherever the cursor is now.
		var began = false;
		['input', 'change'].forEach(function (what) { document.addEventListener(what, function () { began = true; }, true); });
		function zdzBusy() {
			var el = document.activeElement, tag = el ? String(el.tagName || '').toLowerCase() : '';
			return began || tag === 'input' || tag === 'textarea' || tag === 'select' || !!(el && el.isContentEditable);
		}
		// Once per version in six hours: where the new page does not come even so, the phone must not load for ever.
		function zdzOnceFor(version) {
			try {
				var was = JSON.parse(localStorage.getItem('zdz_fresh_reload') || 'null');
				if (was && was.v === version && Date.now() - (was.t || 0) < 6 * 60 * 60 * 1000) { return false; }
				localStorage.setItem('zdz_fresh_reload', JSON.stringify({ v: version, t: Date.now() }));
				return true;
			} catch (e) { return false; }   // no storage to remember it in: the pill asks
		}
		// atOpening: the look just after the page opened. A page from before an update heals itself then; later on it asks.
		function zdzVersionPing(atOpening) {
			if (verNagged || !bootVer) return;
			fetch(<?php echo wp_json_encode( (string) wp_parse_url( home_url( '/zdz-version' ), PHP_URL_PATH ) ); ?>, { cache: 'no-store', credentials: 'same-origin' })
				.then(function (r) { return r.ok ? r.json() : null; })
				.then(function (j) {
					if (j && j.theme && j.theme !== bootVer) {
						if (atOpening === true && !zdzBusy() && zdzOnceFor(j.theme)) { zdzBustReload(); return; }
						verNagged = true;
						zdzUpdateToast(zdzBustReload);
					}
				})
				.catch(function () {});
		}
		function zdzFreshnessCheck(force) {
			if (document.visibilityState !== 'visible') return;
			if (!force && Date.now() - lastCheck < 5 * 60 * 1000) return;
			lastCheck = Date.now();
			if (window.__zdzReg) { try { window.__zdzReg.update(); } catch (e) {} }
			zdzVersionPing();
		}
		document.addEventListener('visibilitychange', function () { zdzFreshnessCheck(false); });
		setInterval(function () { zdzFreshnessCheck(true); }, 60 * 60 * 1000);
		setTimeout(function () { zdzVersionPing(true); }, 10000);

		// ── SW registration (gated; see PHP note above) ─────────────────
		var SW_ON = <?php echo $zdz_sw_on ? 'true' : 'false'; ?>;
		if (SW_ON && 'serviceWorker' in navigator) {
		navigator.serviceWorker.register(<?php echo wp_json_encode( (string) wp_parse_url( home_url( '/zdz-sw' ), PHP_URL_PATH ) ); ?>, { scope: <?php echo wp_json_encode( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ); ?>, updateViaCache: 'none' }).then(function (reg) {
			window.__zdzReg = reg;
			try {
				// ── UPDATE FLOW ──
				// Applying an update the moment it installs is the right self-heal
				// at launch: the user hasn't started anything yet. MID-SESSION it is
				// exactly wrong: a deploy while someone is halfway through dictating
				// an estimate would reload the page under them. Never yank a working
				// user; offer a consented refresh instead of a blanket skipWaiting.
				// So: updates found within LAUNCH_MS of boot auto-apply silently;
				// updates found later show a small "App update ready — Refresh" pill
				// and wait.
				var bootT = Date.now();
				var LAUNCH_MS = 15000;

				function zdzApplyUpdate(nw) {
					try { nw.postMessage({ type: 'zdz-skip-waiting' }); } catch (e) {}
				}


				function zdzOnUpdateReady(nw) {
					if (Date.now() - bootT < LAUNCH_MS) {
						zdzApplyUpdate(nw); // launch-window self-heal
					} else {
						zdzUpdateToast(function () { zdzApplyUpdate(nw); });
					}
				}

				// A worker may already be parked in "waiting" from a previous visit.
				if (reg.waiting && navigator.serviceWorker.controller) {
					zdzOnUpdateReady(reg.waiting);
				}
				reg.addEventListener('updatefound', function () {
					var nw = reg.installing;
					if (!nw) return;
					nw.addEventListener('statechange', function () {
						if (nw.state === 'installed' && navigator.serviceWorker.controller) {
							zdzOnUpdateReady(nw);
						}
					});
				});

				var reloaded = false;
				navigator.serviceWorker.addEventListener('controllerchange', function () {
					if (reloaded) return;
					reloaded = true;
					window.location.reload();
				});

				reg.update();
			} catch (e) {}
		}).catch(function(){});
		}
	})();
	</script>
	<?php
}, 99 );

/* ── Logged-in HTML must never be cached by the device ──
 * Devices can reuse a CACHED dashboard shell for days: an iOS home-screen PWA
 * keeps serving its locally cached HTML, with a nonce that has run out and
 * script URLs from before an update, and purging a server cache cannot reach a
 * device's own HTTP cache. Send
 * explicit no-cache headers on logged-in front-end page loads so browsers and
 * PWAs revalidate the shell on every launch. A visitor's pages are untouched: a
 * page cache may keep them, except those with a form, which say so themselves
 * (ZDZ_Form_Keys::not_kept()). (Belt and braces: the service
 * worker also fetches navigations network-first with an HTTP-cache bypass;
 * this header makes the non-SW first load correct too.)
 */
add_action( 'send_headers', function () {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
		nocache_headers();
	}
} );

/* ── Performance — defer non-critical JS ──
 * Bug reporter and dashboard personalization are interactive features that
 * don't need to block initial render. Adding `defer` lets the browser parse
 * and paint the page before downloading/executing these scripts. The core
 * app.js and bridge.js stay synchronous (in-footer) since the SPA depends
 * on them for initial routing.
 *
 * The Game app's script (zg-game-js) is deferred too: the block-breaker is
 * purely interactive and never needed for initial render (either as a
 * dashboard tile or a chat embed). The app enqueues it; this only defers it.
 */
add_filter( 'script_loader_tag', function( $tag, $handle ) {
	$defer_handles = [
		'zdz-bug-reporter-js',
		'zdz-dashboard-personalization-js',
		'zg-game-js',   // the Game app's block-breaker
	];
	if ( in_array( $handle, $defer_handles, true ) && false === strpos( $tag, 'defer' ) ) {
		$tag = str_replace( ' src=', ' defer src=', $tag );
	}

	// ── The boot chain runs in the order WordPress enqueued it ──
	// An optimisation plugin may defer, combine or reorder scripts, but these depend on each other:
	//   zdz-lucide before zdz-app-js (app.js calls lucide.createIcons)
	//   zdz-app-js before zdz-bridge-js (bridge reads window state)
	// The marks below are the ones Autoptimize, WP Rocket, SG Optimizer, Cloudflare's Rocket Loader and
	// NitroPack read as "leave this script alone". A plugin that has a list of its own to fill in wants
	// lucide.min.js, app.js and bridge.js on it.
	if ( in_array( $handle, [ 'zdz-lucide', 'zdz-app-js', 'zdz-bridge-js' ], true ) ) {
		$tag = str_replace( '<script ', '<script class="nitro-exclude" data-no-optimize="1" data-no-defer="1" data-cfasync="false" ', $tag );
	}

	return $tag;
}, 10, 2 );

/* ── Performance — non-render-blocking CSS for secondary sheets ──
 * Bug reporter, personalization, and game CSS are not needed for first paint.
 * Switching them to media="print" with an onload swap to "all" lets the
 * browser download them without blocking rendering.
 *
 * Core CSS (zdz-fonts, zdz-style, zdz-app-css) stays render-blocking: the first
 * paint needs it.
 *
 * App CSS (Messaging zim-*, Game zg-*, Estimates zest-*, Leads zl-*,
 * Invoices zic-*) is also deferred via prefix match: these apps' styles are
 * only needed when their specific sub-view is active, well after first paint.
 */
add_filter( 'style_loader_tag', function( $tag, $handle ) {
	$lazy_handles = [
		'zdz-bug-reporter-css',
		'zdz-dashboard-personalization-css',
		'zg-game-css',
	];
	// Also catch app CSS by prefix (see the docblock above).
	$is_lazy = in_array( $handle, $lazy_handles, true )
		|| preg_match( '/^(zim-|zg-|zest-|zl-|zic-)/', $handle );
	if ( $is_lazy ) {
		// Swap to print → all on load (Filament Group pattern)
		$tag = str_replace(
			"media='all'",
			"media='print' onload=\"this.media='all'\"",
			$tag
		);
		// Also handle the alternate quoting WP sometimes uses
		$tag = str_replace(
			'media="all"',
			'media="print" onload="this.media=\'all\'"',
			$tag
		);
		// noscript fallback
		$noscript = str_replace(
			[ "media='print' onload=\"this.media='all'\"",
			  'media="print" onload="this.media=\'all\'"' ],
			"media='all'",
			$tag
		);
		$tag .= '<noscript>' . $noscript . '</noscript>';
	}
	return $tag;
}, 10, 2 );

// Access Control
add_action( 'template_redirect', function() {
	// Skip for API, AJAX, CLI, and cron requests.
	if ( wp_is_json_request() || wp_doing_ajax() ) {
		return;
	}
	if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return;
	}

	// Health checks, and the checks before a certificate is issued.
	if ( zdz_is_well_known_request() ) {
		return;
	}

	// Let login and register pages pass through normally.
	if ( is_page( 'login' ) || is_page( 'register' ) ) {
		return;
	}

	$path = trim( zdz_request_path(), '/' );
	if ( $path === 'login' || $path === 'register' ) {
		return;
	}

	if ( ! is_user_logged_in() ) {
		// A page of the business's own website, where it shows those to visitors.
		if ( class_exists( 'ZDZ_Visitor_Door' ) && ZDZ_Visitor_Door::opens() ) {
			return;
		}
		// An in-app page opened signed out (a vault document, say) is remembered, so signing in
		// comes back to it. ZDZ_Login_Next keeps only an allow-listed, same-site path.
		if ( class_exists( 'ZDZ_Login_Next' ) ) {
			ZDZ_Login_Next::remember( zdz_request_path() );
		}
		// Serve the login page directly with HTTP 200 instead of redirecting (HTTP 302).
		// A host that checks a domain before it issues a certificate may not follow a
		// redirect.
		status_header( 200 );
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) ); // WordPress has said "a feed" already where one was asked for
		}
		include get_theme_file_path( 'page-login.php' );
		exit;
	}
} );

/**
 * The sign-in page's own address: "/login/", or "/index.php/login/" on a server that cannot rewrite addresses. There
 * "/login/" answers with the sign-in address again, and the browser goes round in circles.
 *
 * @param object|null $page The page, where the caller has it already.
 */
function zdz_login_page_url( $page = null ): string {
	$page = $page ? $page : get_page_by_path( 'login' );
	$own  = $page ? get_permalink( $page ) : '';
	return is_string( $own ) && '' !== $own ? $own : home_url( '/login/' );
}

add_filter( 'login_url', function( $login_url, $redirect, $force_reauth ) {
	// Only use the custom login page if it exists and is published.
	$login_page = get_page_by_path( 'login' );
	if ( ! $login_page || 'publish' !== $login_page->post_status ) {
		return $login_url; // Fall back to default wp-login.php.
	}

	// Return the clean login URL without redirect_to in the query string.
	// The login form's hidden field already handles post-login redirect to home_url('/').
	// Passing redirect_to here causes infinite nesting when multiple redirects interact.
	return zdz_login_page_url( $login_page );
}, 10, 3 );

// Hide WP admin bar on the frontend — this is an app, not a dashboard.
add_filter( 'show_admin_bar', '__return_false' );

// Audit: track login/logout events
add_action( 'wp_login', [ 'ZDZ_Admin_Dashboard', 'track_login' ], 10, 2 );
add_action( 'wp_logout', [ 'ZDZ_Admin_Dashboard', 'track_logout' ] );

// Customizer: Light & Dark Logo uploads
add_action( 'customize_register', function( $wp_customize ) {
	$wp_customize->add_section( 'zdz_logos', [
		'title'    => __( 'Zorderz Logos', 'zorderz' ),
		'priority' => 30,
	] );

	// Logo for light backgrounds (dark text version)
	$wp_customize->add_setting( 'zdz_logo_light', [
		'default'           => '',
		'sanitize_callback' => 'esc_url_raw',
	] );
	$wp_customize->add_control( new WP_Customize_Image_Control( $wp_customize, 'zdz_logo_light', [
		'label'       => __( 'Logo: Light Background', 'zorderz' ),
		'description' => __( 'Dark-text logo used on white/light surfaces (login card, light theme topbar).', 'zorderz' ),
		'section'     => 'zdz_logos',
	] ) );

	// Logo for dark backgrounds (light text version)
	$wp_customize->add_setting( 'zdz_logo_dark', [
		'default'           => '',
		'sanitize_callback' => 'esc_url_raw',
	] );
	$wp_customize->add_control( new WP_Customize_Image_Control( $wp_customize, 'zdz_logo_dark', [
		'label'       => __( 'Logo: Dark Background', 'zorderz' ),
		'description' => __( 'Light-text logo used on dark surfaces (topbar, dark theme).', 'zorderz' ),
		'section'     => 'zdz_logos',
	] ) );

	// Vertical / square logo for the sidebar nav
	$wp_customize->add_setting( 'zdz_logo_vertical', [
		'default'           => '',
		'sanitize_callback' => 'esc_url_raw',
	] );
	$wp_customize->add_control( new WP_Customize_Image_Control( $wp_customize, 'zdz_logo_vertical', [
		'label'       => __( 'Logo: Vertical / Square (Sidebar)', 'zorderz' ),
		'description' => __( 'Portrait or 1:1 logo for the sidebar navigation. Used on tablet/desktop where the nav is a vertical sidebar. Falls back to the standard logo if not set.', 'zorderz' ),
		'section'     => 'zdz_logos',
	] ) );
} );

// Theme Activation
add_action( 'after_switch_theme', function() {
	flush_rewrite_rules();

	// Create custom roles
	ZDZ_User_Roles::activate();

	// Create default pages if missing
	$pages = [
		'login'    => 'Login',
		'register' => 'Register',
		'terms'    => 'Terms & Conditions'
	];

	foreach ( $pages as $slug => $title ) {
		if ( ! get_page_by_path( $slug ) ) {
			wp_insert_post( [
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_status'  => 'publish',
				'post_type'    => 'page',
			] );
		}
	}

	// Wire the Terms page to WooCommerce if WooCommerce is active
	if ( class_exists( 'WooCommerce' ) ) {
		$terms_page = get_page_by_path( 'terms' );
		if ( $terms_page ) {
			update_option( 'woocommerce_terms_page_id', $terms_page->ID );
		}
	}
} );


/* ── Fresh-nonce endpoint for widget keepalive ──
 * Installed PWAs hold their auth cookie for days, but WP nonces expire in
 * 12–24h, and a page left open past that quietly stops saving. Widgets (the
 * Scheduler; Analytics has its own twin) call
 * this on a 6h timer + on foreground to keep a live REST nonce. Cookie-auth
 * only; minting a nonce for the logged-in user is exactly what a page load
 * does, so this exposes nothing new. */
$zdz_fresh_nonce = function () {
	if ( ! is_user_logged_in() ) {
		wp_send_json_error( 'not_logged_in', 401 );
	}
	$zdz_fresh = wp_create_nonce( 'wp_rest' );
	wp_send_json_success( array(
		'rest'  => $zdz_fresh,
		// The same nonce under "nonce" too: a key an account in Privacy View is always sent whole (its replies are
		// masked, and a value under any other key could come back rewritten), so that account's page reads it from
		// there. "rest" stays for the pages and widgets that read it.
		'nonce' => $zdz_fresh,
		// Whether THIS device is in Demo Mode, so the PIN sheet can tell the truth after a failed request (the
		// nonce above is already for whichever identity the device now runs as).
		'demo'  => class_exists( 'ZDZ_Kiosk_Demo' ) && ZDZ_Kiosk_Demo::is_active(),
	) );
};
add_action( 'wp_ajax_zdz_fresh_nonce', $zdz_fresh_nonce );

/* ── Session hygiene ──
 * 1. A password reset kills every OTHER session for that user — a stolen
 *    or shared login can be evicted by resetting the password.
 * 2. Admin-capable accounts get a capped "remember me" (3 days instead of
 *    14): an account that can see pay data shouldn't ride a month-old cookie
 *    on a lost phone. Everyone else, the shared device included, keeps the
 *    long one.
 * NOTE: a managed host may set an auth cookie of its own. It is the host's:
 * never build logic on it. */
add_action( 'after_password_reset', function ( $user ) {
	if ( $user instanceof WP_User ) {
		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$manager->destroy_all(); // includes the resetting device — they just got a new password; one fresh login is the safe trade.
		error_log( 'Zorderz: destroyed all sessions for user #' . $user->ID . ' after password reset.' );
	}
}, 10, 1 );

add_filter( 'auth_cookie_expiration', function ( $seconds, $user_id, $remember ) {
	// Whoever works alone is always the administrator: signing in twice a week, on their own phone, would be all it asks. They
	// keep WordPress's own two weeks.
	if ( $remember && user_can( $user_id, 'manage_options' ) && ! ZDZ_Home_Start::only_one() ) {
		return min( $seconds, 3 * DAY_IN_SECONDS );
	}
	return $seconds;
}, 10, 3 );

/**
 * The customer-link shapes the kit's paper may copy (regex sources). The bundled billing connector
 * contributes its own; another connector adds its shape on the `zdz_customer_link_patterns` filter.
 * Nothing matching: the paper offers no copy at all.
 */
function zdz_customer_link_patterns(): array {
	$p = apply_filters( 'zdz_customer_link_patterns', [ '^https://([a-z0-9-]+\\.)*freshbooks\\.com/#/link/[A-Za-z0-9._~-]+$' ] );
	return array_values( array_filter( (array) $p, 'is_string' ) );
}

/**
 * The kit of parts also loads on wp-admin pages opened inside the app (?zdz_mobile=1), so an app's full
 * view and its home-screen widget share one set of parts. There is no zdzData there; the kit gets the few
 * values it reads.
 */
add_action( 'admin_enqueue_scripts', function ( $hook_suffix = '' ) {
	// Also on Zorderz → User Management, which draws the person badges with the kit.
	if ( empty( $_GET['zdz_mobile'] ) && 'zorderz_page_zdz-user-management' !== $hook_suffix ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only
		return;
	}
	$dir = get_template_directory();
	$uri = get_template_directory_uri();
	$ver = function ( $rel ) use ( $dir ) {
		$m = @filemtime( $dir . $rel );
		return ZDZ_THEME_VER_FLOOR . ( $m ? '.' . $m : '' );
	};
	wp_enqueue_style( 'zdz-kit-css', $uri . '/assets/css/zdz-kit.css', [], $ver( '/assets/css/zdz-kit.css' ) );
	if ( class_exists( 'ZDZ_App_Groups' ) ) {
		wp_add_inline_style( 'zdz-kit-css', ZDZ_App_Groups::css_vars() );
	}
	wp_enqueue_script( 'zdz-kit-js', $uri . '/assets/js/zdz-kit.js', [], $ver( '/assets/js/zdz-kit.js' ), true );
	$kit = [
		'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
		'apiUrl'               => esc_url_raw( rest_url( ZDZ_REST_NS . '/' ) ),
		'nonce'                => wp_create_nonce( 'wp_rest' ),
		'appGroups'            => class_exists( 'ZDZ_App_Groups' ) ? ZDZ_App_Groups::for_js() : [],
		'people'               => ( class_exists( 'ZDZ_Person_Color' ) && is_user_logged_in() ) ? ZDZ_Person_Color::for_js() : [],
		'customerLinkPatterns' => zdz_customer_link_patterns(),
	];
	wp_add_inline_script( 'zdz-kit-js', 'window.zdzData=Object.assign(' . wp_json_encode( $kit ) . ',window.zdzData||{});', 'before' );
} );

/**
 * Every wp-admin page knows the business's money sign, language, units and address words (Business Profile → Locale),
 * so an app's admin screen writes sums, dates and measures the business's way with or without the kit.
 */
add_action( 'admin_print_scripts', function () {
	if ( ! class_exists( 'ZDZ_Business_Profile' ) || ! function_exists( 'wp_print_inline_script_tag' ) ) {
		return;
	}
	$loc = [
		'currencySign' => (string) ZDZ_Business_Profile::get( 'locale.currency_sign', '$' ),
		'locale'       => ZDZ_Business_Profile::js_locale(),
		'l10n'         => ZDZ_Business_Profile::l10n_for_js(),
	];
	wp_print_inline_script_tag( 'window.zdzData=Object.assign(' . wp_json_encode( $loc ) . ',window.zdzData||{});' );
} );

/**
 * ── Business Profile: dynamic PWA manifest ────────────────────────────
 * The name, colours and icons a home screen shows come from the Business Profile,
 * so the manifest is generated and served at /zdz-manifest.json (extension-less
 * routes are unreliable on some managed hosts, so this one keeps its extension).
 *
 * It is served to everyone, signed in or not, ahead of the access control below.
 * Browsers fetch a manifest WITHOUT cookies (unless the link asks for credentials),
 * so a signed-in person adding the app to a home screen is a signed-out request
 * here; behind the sign-in gate the browser got the sign-in page instead of the
 * name, colours and icons. The manifest holds only what a home screen shows.
 */
add_action( 'init', function () {
	add_rewrite_rule( '^zdz-manifest\\.json$', 'index.php?zdz_manifest=1', 'top' );
} );
add_filter( 'query_vars', function ( $vars ) { $vars[] = 'zdz_manifest'; return $vars; } );
add_action( 'template_redirect', function () {
	if ( ! get_query_var( 'zdz_manifest' ) ) {
		return;
	}
	// The main query can mark this request 404 before template_redirect runs, and a
	// browser rejects a manifest that comes with an error status (as with /zdz-sw).
	status_header( 200 );
	nocache_headers();
	header( 'Content-Type: application/manifest+json; charset=utf-8' );
	echo wp_json_encode( ZDZ_Business_Profile::manifest() );
	exit;
}, 1 ); // Priority 1: before access control and the sign-in redirects.
