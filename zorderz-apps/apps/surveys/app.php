<?php
/**
 * Module: Zorderz - Surveys
 * Description: Satisfaction-survey follow-up for the Zorderz dashboard. Pulls settled
 *   invoices from the configured billing provider, screens them, opens a follow-up per
 *   customer as a CRM lead, tracks a configurable SURVEY OPERATOR's call outcomes, sends
 *   a review invite routed to the business's review destination, and closes the loop — with
 *   a non-overridable SAFETY FLOOR: a survey may never auto-close as "Won" without human
 *   review. Consumes the theme's Business Profile (senders + review dests), Party roster
 *   (operator + salesperson resolution), and the Core billing / CRM / review-bridge
 *   services. Every drop is a logged disposition.
 * Version:     2.16.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin.
 * It registers with the theme through the `zdz_register_apps` filter on
 * after_setup_theme and declines cleanly when the theme is absent.
 *
 * ── CORE-SERVICE BINDINGS ─────────────────────────────────────────────
 * Identity is READ from the theme:
 *   - Business Profile : sender identity (`ZDZ_Business_Profile::sender('surveys')`) and
 *                        review destinations (`web.review_google` / `web.review_page`).
 *   - Party            : the survey OPERATOR user + the salesperson roster
 *                        (`ZDZ_Party::selectable_people()`).
 *   - Connections      : billing (`ZDZ_Core_Freshbooks`), CRM (`ZDZ_Core_Nutshell`),
 *                        review bridge (`ZDZ_Core_ReviewBridge`).
 *   - Work categories  : the business's own words, from the settings, an Identity Pack or the
 *                        `zdz_survey_work_categories` filter; repair, installation, service
 *                        and other without them.
 *   - Flow             : every drop/skip/close is fired on
 *                        `do_action('zdz_flow_disposition', ...)`.
 *
 * ── SAFETY FLOOR (non-overridable) ────────────────────────────────────
 * The auto-closer may NEVER close a survey as "Won" without human review. Statuses that
 * still need a human (needs_attention / excluded / follow-up / not-contacted / NULL) are
 * ESCALATED with a logged disposition, never system-Won — even if a business enables the
 * optional `zsv_allow_system_close_won` policy (which only ever reaches genuinely
 * satisfied outcomes). An excluded customer is never closed as Won by time alone.
 *
 * ── HOW A CUSTOMER COMES IN ───────────────────────────────────────────
 * - A batch reads the paid invoices, looks each customer up, and stops: the page shows whom it
 *   chose with a tick for each, and only the ticked ones get a CRM lead and a follow-up
 *   (ZSV_Batch). Which ones it looks at first is ZSV_Choice's part, who is a company
 *   ZSV_Screening's, and what the lead carries ZSV_Lead's.
 * - A person can search for a paid job and add its customer to the next batch (ZSV_Picks), and
 *   can leave somebody out of surveys with a reason, for good or for one job (ZSV_Exclusions).
 *
 * ── WHAT PEOPLE DO WITH A FOLLOW-UP ───────────────────────────────────
 * - The list comes in pages, by batch, or as the ones waiting too long; an opened customer shows
 *   everything kept of them (ZSV_List). A call note, or a part of it, can be passed on to a
 *   colleague, for information or as a task, and a note that tells of a problem makes a task for
 *   the salesperson by itself (ZSV_Tasks).
 * - A lead that somebody closed as lost or cancelled in the CRM, or deleted, is noticed at sync
 *   (ZSV_Sync) and asked about once more just before an e-mail: its customer gets none.
 *
 * ── HOW A REVIEW E-MAIL GOES OUT ──────────────────────────────────────
 * - The page asks first how many customers get one, with a tick for each.
 * - One customer per request (the widget shows "Sending 2 of 6"), so a slow CRM on one customer
 *   never stops the rest; one log line per press (numbers and reason codes).
 * - A customer is e-mailed once unless a person asks again (ZSV_Send_Once): the site decides, under
 *   one lock per customer and with a fresh read of the row; an e-mail that went but whose time the
 *   row would not take is remembered apart, so the next press is refused all the same. "Send again"
 *   is asked for on the Surveys settings screen, one customer at a time, after a question; the app
 *   never asks.
 * - One person can be on two follow-ups. A review e-mail to an ADDRESS, on any of them, holds the
 *   others for a year (`zsv_once_per_address_days`, never under 180 days); the list says so.
 * - The call comes first: only an outcome that earns it lets an e-mail go. A business that does not
 *   call its customers switches that off (`zsv_email_without_call`), and then a customer nobody has
 *   called may be e-mailed too.
 *
 * ── CALL NOTES ────────────────────────────────────────────────────────
 * - A call note with an explicit send instruction is read sentence by sentence and clause by
 *   clause (ZSV_Note_Reader): an aside that only says the customer may call later does not hold
 *   the e-mail; a call still owed, a follow-up or unfinished work anywhere in the note does. The
 *   word lists are the business's (ZSV_Settings::status_vocabulary / note_reading; an Identity
 *   Pack's voice.yml through ZSV_Pack).
 * - A full voice mailbox is "not reached"; a newer voicemail outranks an older unclear note.
 * - A customer nobody has handled is listed with the call notes showing.
 *
 * ── WORK FOR THE CRM ──────────────────────────────────────────────────
 * - What could not be done now is OWED, never lost (ZSV_Owed): a note is posted by the next sweep
 *   (each carries a Ref line and is never posted twice); a Won mark that fails after an e-mail is
 *   made by the daily sweep while the CRM still reads the lead open.
 * - The auto-close sweep and the review check run under a time budget (ZSV_Budget over the
 *   kernel's request guard and circuit breaker) and say what they left for the next run.
 *
 * ── BATCHES ───────────────────────────────────────────────────────────
 * - A batch is worked through in short steps and keeps its place (ZSV_Batch): what stops it halfway
 *   costs nothing, and the next press goes on from there. It looks each customer up itself, and
 *   leaves out one whose CRM contact has the do-not-survey tag.
 * - A billing system that hiccups is asked again; one that does not answer is left alone for a few
 *   minutes (ZSV_Billing). A customer who could not be looked up is left out of that batch only.
 * - The site's own copies come first (ZSV_Sources, ZSV_Copies): paid invoices from Commission
 *   (`invoices.paid_recent`) and customers from Estimates (`clients.contacts`), through the
 *   capability registry. A batch runs on them while billing is down, says how old they are, and
 *   uses none older than `zsv_copy_max_age_days`. Without those apps it asks the billing system.
 *
 * ── REVIEWS AND COUNTS ────────────────────────────────────────────────
 * - "Check reviews" sits beside the sync button for the people the site lets run it, and one press
 *   checks to the end.
 * - Once an administrator has connected the business's Google Business Profile, the hourly check
 *   (ZSV_Google_Reviews) lists the business's own Google reviews in the widget and matches each
 *   reviewer's public name to a surveyed customer. Watch-only until an administrator turns
 *   automatic recording on; a person presses Confirm, or "Not them". Not connected: nothing runs
 *   and the panel stays hidden.
 * - `survey.counts` on the capability registry (ZSV_Counts): a month's counts in the site's time
 *   zone plus the call list as it stands now. Staff and admins; never the shared device.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZSV_VERSION', '2.16.0' );
define( 'ZSV_FILE', __FILE__ );
define( 'ZSV_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZSV_URL', plugin_dir_url( __FILE__ ) );
define( 'ZSV_NONCE', 'zsv_nonce' );
define( 'ZSV_APP_ID', 'surveys' );

/**
 * Chat/orchestrator marker tokens. Protocol strings live in ONE constant each,
 * referenced by the bridge and exposed via `zdz_survey_markers` — never typed twice.
 */
if ( ! defined( 'ZSV_MARKER_LOOKUP' ) ) {
	define( 'ZSV_MARKER_LOOKUP', '[ZDZ_SURVEY_LOOKUP]' );
}
if ( ! defined( 'ZSV_MARKER_EXCLUDE' ) ) {
	define( 'ZSV_MARKER_EXCLUDE', '[ZDZ_SURVEY_EXCLUDE]' );
}
if ( ! defined( 'ZSV_MARKER_EXCLUDE_DRAFT' ) ) {
	define( 'ZSV_MARKER_EXCLUDE_DRAFT', '[ZDZ_SURVEY_EXCLUDE_DRAFT]' );
}

/**
 * Content-keyed asset version: module version + file mtime, so a byte change to a
 * CSS/JS asset busts caches even within one version.
 */
function zsv_asset_ver( $rel ) {
	$abs   = ZSV_DIR . ltrim( (string) $rel, '/' );
	$mtime = @filemtime( $abs );
	return $mtime ? ZSV_VERSION . '.' . $mtime : ZSV_VERSION;
}

// ── Load the plumbing (no theme-interface dependency) ──────────────
// class-zsv-app.php implements the theme interface and is required later, inside
// after_setup_theme, once \Zorderz\Widget_App_Interface exists.
zdz_app_file( ZSV_DIR . 'includes/class-zsv-db.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-budget.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-owed.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-counts.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-settings.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-note-reader.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-send-once.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-billing.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-copies.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-sources.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-crm.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-exclusions.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-invite.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-tasks.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-list.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-sync.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-choice.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-screening.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-lead.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-picks.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-batch.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-survey-manager.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-review-checker.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-auto-closer.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-options.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-admin.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-dashboard.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-chat-bridge.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-google-reviews.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-pack.php' );
zdz_app_file( ZSV_DIR . 'includes/class-zsv-dotplot-source.php' );   // what Dot Plot may show of surveys

/**
 * Activation (called by the zorderz-apps bundle activator via the manifest entry).
 * Creates or upgrades the tables and
 * schedules the review + auto-close crons.
 */
function zsv_activate() {
	ZSV_DB::install();
	ZSV_Review_Checker::schedule();
	ZSV_Auto_Closer::schedule();
	ZSV_Google_Reviews::schedule();
	update_option( 'zsv_db_version', ZSV_DB::DB_VERSION, false );
}

/** Deactivation — clear scheduled events. Data + tables are preserved. */
function zsv_deactivate() {
	ZSV_Review_Checker::unschedule();
	ZSV_Auto_Closer::unschedule();
	ZSV_Google_Reviews::unschedule();
}

// ── Boot ───────────────────────────────────────────────────────────
add_action(
	'plugins_loaded',
	function () {
		// Bring the tables up to date where the files were replaced without an activation.
		ZSV_DB::maybe_upgrade();

		ZSV_Dashboard::init();
		ZSV_Review_Checker::init();
		ZSV_Auto_Closer::init();
		ZSV_Batch::init();
		ZSV_Chat_Bridge::init();
		ZSV_Counts::init();
		ZSV_Google_Reviews::init();

		if ( is_admin() ) {
			ZSV_Admin::init();
		}

		// Publish this module's chat verbs to the orchestrator registry so they are
		// discoverable like the other bridges. Until the central resolver exists this
		// just adds rows nobody reads.
		add_filter(
			'zdz_register_capabilities',
			function ( $caps ) {
				if ( class_exists( 'ZSV_Chat_Bridge' ) && method_exists( 'ZSV_Chat_Bridge', 'get_capability_descriptor' ) ) {
					foreach ( ZSV_Chat_Bridge::get_capability_descriptor() as $verb => $descriptor ) {
						$caps[ $verb ] = $descriptor;
					}
				}
				return $caps;
			}
		);

		// Expose this module's marker tokens via one map (never a literal).
		add_filter(
			'zdz_survey_markers',
			function ( $markers ) {
				if ( ! is_array( $markers ) ) {
					$markers = array();
				}
				$markers['survey.lookup']  = array( 'token' => ZSV_MARKER_LOOKUP, 'deprecated' => array() );
				$markers['survey.exclude'] = array(
					'token'      => ZSV_MARKER_EXCLUDE,
					'draft'      => ZSV_MARKER_EXCLUDE_DRAFT,
					'deprecated' => array(),
				);
				return $markers;
			}
		);
	},
	20
);

// ── Usage records (the theme's Usage view: what people do inside the apps) ──
// Recorded on the server once an action has succeeded, never for a click that failed, through
// ZDZ_Usage::record(), which applies the usage-records consent, keeps no network address and
// stores the item's number only, never a name. Customers' answers are never counted.
add_filter(
	'zdz_register_usage_actions',
	function ( $a ) {
		if ( ! is_array( $a ) ) {
			$a = array();
		}
		$a[ ZSV_APP_ID ] = array(
			'survey_batch_created'   => __( 'Created a survey batch', 'zorderz' ),
			'survey_emails_sent'     => __( 'Sent survey emails', 'zorderz' ),
			'survey_review_recorded' => __( 'Recorded a customer review', 'zorderz' ),
			'survey_note_forwarded'  => __( 'Forwarded a survey note to a teammate', 'zorderz' ),
			'survey_task_completed'  => __( 'Completed a follow-up task', 'zorderz' ),
		);
		return $a;
	}
);

if ( ! function_exists( 'zsv_usage' ) ) {
	/** Record one of this app's actions in the Usage view (no-op without the theme's usage records). */
	function zsv_usage( string $key, $ref = 0, array $opts = array() ): void {
		if ( class_exists( 'ZDZ_Usage' ) && method_exists( 'ZDZ_Usage', 'record' ) ) {
			ZDZ_Usage::record( ZSV_APP_ID, $key, $ref, $opts );
		}
	}
}

// Pending CRM work (owed notes and Won marks) and a batch that is under way belong to this install's own
// connections: they never travel in a Company Data export or import.
add_filter(
	'zdz_export_non_portable_option_patterns',
	function ( $p ) {
		$p   = is_array( $p ) ? $p : array();
		$p[] = '/^zsv_owed_/';
		$p[] = '/^zsv_won_owed$/';
		$p[] = '/^zsv_batch_run/';
		$p[] = '/^zsv_batch_picks$/';
		return $p;
	}
);

// The business's own call-note wording and review windows may come from an Identity Pack.
add_filter( 'zdz_identity_pack_consumers', array( 'ZSV_Pack', 'register' ) );

// ── Ensure HTML content-type only for our own outbound survey mail ──
add_filter(
	'wp_mail_content_type',
	function ( $content_type ) {
		return ! empty( $GLOBALS['zsv_sending_html'] ) ? 'text/html' : $content_type;
	}
);

// ── Dashboard app registration (theme interface — after_setup_theme) ──
add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
			return; // degrade gracefully on a missing/older theme — never fatal.
		}
		zdz_app_file( ZSV_DIR . 'includes/class-zsv-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				if ( class_exists( 'ZSV_App' ) ) {
					$apps[ ZSV_APP_ID ] = new ZSV_App();
				}
				return $apps;
			}
		);
	},
	20
);

/**
 * The app's earlier id, kept in people's app grants by older Zorderz releases, becomes the current one
 * (the theme's ZDZ_Rename_Migration performs it; a fresh install has nothing to rename).
 */
add_filter(
	'zdz_rename_map',
	function ( $map ) {
		$map['app_ids'] = array_merge( $map['app_ids'] ?? array(), array( 'satisfaction-surveys' => ZSV_APP_ID ) );
		return $map;
	}
);
