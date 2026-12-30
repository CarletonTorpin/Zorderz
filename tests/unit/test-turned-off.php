<?php
/**
 * Zorderz → Turned off as it ships (ZDZ_Turned_Off): the list is made from what each app says of itself, so it is held
 * against the apps here. For every row of every app:
 *
 *   its words stand word for word on the settings page of that app (nobody types them a second way);
 *   its page is one that is registered;
 *   it says "off" on a site where nothing was chosen, and "on" once the setting is made (the list ON below).
 *
 * WHEN THIS FAILS after a change of yours: a label was changed on a settings page (change it in the app's turned-off.php
 * too), or a row was added without its setting in ON.
 *
 * A process of its own (StandaloneScriptsTest runs it): it loads one class of nearly every app.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap-unit.php';

// Every class of the theme and the apps, by its file, loaded when it is asked for.
$files = array();
foreach ( array( 'zorderz/inc', 'zorderz-apps/apps' ) as $dir ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$dir", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		$path = $f->getPathname();
		if ( 'php' === $f->getExtension() && ! preg_match( '#/(tests|vendor)/#', $path ) ) {
			$files[ $path ] = (string) file_get_contents( $path );
		}
	}
}
$class_file = array();
foreach ( $files as $path => $src ) {
	preg_match_all( '/^\s*(?:final\s+|abstract\s+)?(?:class|trait|interface)\s+([A-Za-z_]\w*)/m', $src, $m );
	foreach ( $m[1] as $c ) {
		$class_file[ strtolower( $c ) ] = $class_file[ strtolower( $c ) ] ?? $path;
	}
}
spl_autoload_register( function ( $c ) use ( $class_file ) {
	if ( isset( $class_file[ strtolower( $c ) ] ) ) {
		require_once $class_file[ strtolower( $c ) ];
	}
} );

$pass = 0;
$fail = 0;
function ok( $cond, $what ) {
	global $pass, $fail;
	$cond ? $pass++ : $fail++;
	if ( ! $cond ) {
		echo "FAIL $what\n";
	}
}

// What the pages need of WordPress. A page is there when some file registers it.
function menu_page_url( $slug, $display = true ) { return isset( $GLOBALS['pages'][ $slug ] ) ? 'https://app.example.com/wp-admin/admin.php?page=' . $slug : ''; }
function add_query_arg( $k, $v, $url ) { return $url . '&' . $k . '=' . $v; }
function wp_salt( $s = '' ) { return str_repeat( 'a', 64 ); }
function current_user_can( $c ) { return $GLOBALS['admin'] ?? true; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }

function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function has_filter( $h, $c = false ) { return false; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }

define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ZCH_OPTION', 'zch_settings' );
// Two apps keep the reader of their settings in the app's own file: those functions alone, as they stand there.
foreach ( array(
	'doorhangers/app.php'   => array( 'zdh_default_settings', 'zdh_get_settings' ),
	'route-planner/app.php' => array( 'zrp_default_settings', 'zrp_clean_settings', 'zrp_get_settings' ),
) as $file => $names ) {
	foreach ( $names as $name ) {
		if ( preg_match( '/^function ' . $name . '\(.*?^\}/ms', $files[ "$root/zorderz-apps/apps/$file" ], $m ) ) {
			eval( $m[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- sentinel:allow a test reads two apps' own functions out of this repository's files, without the hooks around them
		}
	}
}

require_once "$root/zorderz-apps/apps/route-planner/includes/zrp-names.php";
// The Document desk is on only where its documents gateway is set up.
define( 'ZDZ_DOCS_GATE_URL', 'https://docs.example.com' );
define( 'ZDZ_DOCS_GATE_SECRET', str_repeat( 's', 64 ) );
define( 'ZDZ_DOCS_KEY', base64_encode( str_repeat( 'k', 32 ) ) );

/** A source's words, as a person reads them. */
function plain( string $s ): string { return html_entity_decode( str_replace( array( "\\'", '\\"' ), array( "'", '"' ), $s ), ENT_QUOTES ); }

// The groups, as the site makes them: the theme's own, then each app's file.
$groups = array( 'zorderz' => ZDZ_Turned_Off::own() );
foreach ( glob( "$root/zorderz-apps/apps/*/turned-off.php" ) as $file ) {
	$groups[ basename( dirname( $file ) ) ] = include $file;
}
ok( count( $groups ) >= 20, 'the apps have their lists' );

// What makes each one "on": the setting as its page keeps it.
$on = array(
	'zorderz'          => array(
		'Addresses on the map'        => array( 'zdz_geocoder_choice' => array( 'service' => 'census', 'address' => '' ) ),
		'Place names'                 => array( 'zdz_place_names' => array( 'file' => 'places-abcdefgh.tsv' ) ),
		'One price for a whole job'   => array( 'zdz_price_book_packages' => array( array( 'name' => 'Room', 'price' => 100, 'parts' => array( array( 'name' => 'Work', 'qty' => 1 ) ) ) ) ),
		'Show the usage-records card' => array( 'zdz_consent_card_on' => '1' ),
		'Show my day at the top'      => array( 'zdz_home_day' => '1' ),
		'Sign in with a password'     => array( 'zdz_second_way_in' => '1' ),
		'Review Bridge URL'           => array( 'zdz_core_review_bridge_url' => 'https://www.example.com' ),
		'Who opens a stored file'     => array( 'zdz_file_door' => array( 'on' => true ) ),
		'A second reader'             => array( 'zdz_privacy_view_second_reader' => 'on' ),
	),
	'jobs'             => array(
		'Single-operator mode'               => array( 'zjob_solo_operator' => 1 ),
		'Who sets the time'                  => array( 'zjob_time_rule' => 'own' ),
		'A job without an estimate'          => array( 'zjob_rules' => array( 'manual_form' => 1 ) ),
		'Amounts on an opened job'           => array( 'zjob_rules' => array( 'job_amounts' => 1 ) ),
		'Test work'                          => array( 'zjob_rules' => array( 'hide_tests' => 1 ) ),
		'What you count'                     => array( 'zjob_amount_count_words' => array( 'tile' ) ),
		'The stage in your CRM'              => array( 'zjob_crm_names' => array( 'follow' => true ) ),
		'Whose move it is in each stage:'    => array( 'zjob_crm_names' => array( 'follow' => true, 'moves' => array( array( 'stage' => 'Cut', 'who' => 'shop' ) ) ) ),
		'Who does the next step'             => array( 'zjob_step_owners' => array( 'cut' => array( 3 ) ) ),
		'Log a repair'                       => array( 'zjob_log_repair' => 1 ),
		'The day in the paperwork'           => array( 'zdz_schedule_paperwork' => array( 'on' => true ) ),
		'Ask whether the work is finished'   => array( 'zjob_ask_finished' => array( 'on' => true ) ),
		'Teams of Projects'                  => array( 'zjob_project_teams' => array( array( 'key' => 'floors', 'label' => 'Floors', 'people' => array( 3 ) ) ) ),
		'Somebody on a team may open every Project of the team' => array( 'zjob_teams_see' => 1 ),
		'They see what the supplier charges' => array( 'zjob_order_rules' => array( 'operators_see_costs' => true ) ),
		'Jobs in Privacy View'               => array( 'zjob_privacy_view_mode' => 'on' ),
	),
	'estimate'         => array(
		"Sizes on the customer's paper"           => array( 'zest_sizes_on_paper' => 'team_only' ),
		'What is said about one line'             => array( 'zest_line_notes' => 'paper' ),
		'Days said in words'                      => array( 'zest_spoken_dates' => 'date' ),
		'The line that says where the job is'     => array( 'zest_location_line' => array( 'name' => 'Location' ) ),
		'Who may save an estimate without prices' => array( 'zest_zero_by' => 'sellers' ),
		"Bring a returning customer's details in the billing system up to date from a new estimate" => array( 'zest_returning_client' => 'update' ),
		'Lines without a price'                   => array( 'zest_free_lines' => 'on' ),
		'Safe Mode for prices'                    => array( 'zest_blind_pricing' => '1' ),
		'Who the office sees on the Open list'    => array( 'zest_office_sees_open' => 'on' ),
		'The shared device'                       => array( 'zest_shared_device_lookup' => '1' ),
		'Where open estimates stand'              => array( 'zest_follow_rhythm' => array( 'enabled' => 1 ) ),
		'When you are paid'                       => array( 'zest_payment_schedule' => array( 'every' => true ) ),
		'Payment schedule in estimate notes'      => array( 'zest_payment_notes_mode' => 'on' ),
		'Tax'                                     => array( 'zdz_business_profile' => array( 'tax' => array( 'rates' => array( array( 'name' => 'Sales tax', 'percent' => 8 ) ) ) ) ),
		'Follow-up line on billing estimates'     => array( 'zest_followup_line_mode' => 'on' ),
		"Estimates' leads in the CRM"             => array( 'zest_crm_lead' => array( 'estimates' => 1 ) ),
		'Stage a lead moves to when its estimate is accepted' => array( 'zest_crm_lead' => array( 'accepted' => 'Sold' ) ),
		'One lead, kept current'                  => array( 'zest_crm_keep' => array( 'current' => 1 ) ),
		'Put links to the photos an estimate or its measurements were read from on the lead' => array( 'zest_crm_keep' => array( 'photos' => 1 ) ),
		'Estimate changes on the CRM lead'        => array( 'zest_change_notes_mode' => 'on' ),
		'Changes made in the billing system itself' => array( 'zest_outside_watch' => 'on' ),
		'Document desk'                           => array( 'zest_desk_mode' => 'on' ),
		'Who sees every desk document'            => array( 'zest_desk_see_all_roles' => array( 'zdz_sales' ) ),
		'Make a lead when an estimate is first emailed from the Document desk' => array( 'zest_crm_lead' => array( 'desk' => 1 ) ),
		'Documents of the desk go to the billing system' => array( 'zest_desk_catchup' => 'on' ),
		'Estimates goes on while the billing system does not answer' => array( 'zest_away_mode' => 'on' ),
		'The history of the billing system is kept' => array( 'zest_history_mode' => 'on' ),
		'Estimates in Privacy View'               => array( 'zest_privacy_view_mode' => 'look' ),
		'Test estimates in Privacy View'          => array( 'zest_privacy_view_tests' => 'on' ),
	),
	'commission'       => array(
		'Costs in a commission, from'        => array( 'zcc_goods' => array( 'costs_from' => '2027-01' ) ),
		'Pieces and the pay per piece, from' => array( 'zcc_goods' => array( 'pieces_from' => '2027-01' ) ),
		'Not paid by the piece, from'        => array( 'zcc_goods' => array( 'site_from' => '2027-01', 'site_words' => array( 'on site' ), 'site_items' => array( 'lamp' ) ) ),
		'Invoice copy'                       => array( 'zcc_invoice_copy' => 'on' ),
		'Who sees the costs on a statement'  => array( 'zdz_compensation_settings' => array( 'statement' => array( 'costs' => 'everyone' ) ) ),
	),
	'scheduler'        => array(
		'Enable sync'                           => array( 'zsch_graph_config' => array( 'sync_enabled' => true ) ),
		'Enable Connected Calendars'            => array( 'zsch_connected_cals' => 'yes' ),
		"Appointments in people's own calendars" => array( 'zsch_writeback_enabled' => 'yes' ),
		'Schedule in Privacy View'              => array( 'zsch_privacy_view_mode' => 'on' ),
	),
	'inbox'            => array(
		'Email app'              => array( 'zib_enabled' => 'yes' ),
		'Indexing'               => array( 'zib_ingest_enabled' => 'yes' ),
		'Folders'                => array( 'zib_allfolder_sync' => '1' ),
		'Search inside messages' => array( 'zib_enrich_enabled' => 'yes' ),
		'Sending & triage'       => array( 'zib_write_enabled' => 'yes' ),
	),
	'analytics'        => array(
		'Deep research'                   => array( 'zana_research' => array( 'enabled' => 1 ) ),
		'Pictures and PDFs in the chat'   => array( 'zana_send_pictures' => '1' ),
		'A second look at answers'        => array( 'zana_second_look' => 'all' ),
		'"About you": weekly pass'        => array( ZANA_User_Memory::WEEKLY_OPT => '1' ),
		'Outreach rest period (days)'     => array( ZANA_Email_Cooldown::DAYS_OPT => 30 ),
		'Word for customer view'          => array( ZANA_Customer_View::WORD_OPT => 'Lantern' ),
		'Customer view: their own prices' => array( 'zana_customer_own' => '1' ),
		'Prices on the shared device'     => array( ZANA_Price_Route::SHARED_OPT => '1' ),
		'The shared device may ask questions' => array( 'zana_shared_device_chat' => '1' ),
		'People may share chats with administrators' => array( 'zana_share_with_admins' => '1' ),
		'Postal-code lookup'              => array( ZANA_Referrals::PLACE_URL_OPT => 'https://zip.example.com/{zip}' ),
		'Chat: daily Ai allowance per person (USD)' => array( 'zana_ai_allowance' => 2 ),
		'Website pages'                   => array( 'zana_page_nav_map' => array( 'primary_pages' => array( array( 'id' => 'home' ) ) ) ),
		'Privacy View: the assistant answers in Messages (USD a day)' => array( 'zana_pv_dm_daily_usd' => 1 ),
	),
	'surveys'          => array(
		'Operator user'                      => array( 'zsv_operator_user_id' => 3 ),
		'Names and emails to leave out'      => array( 'zsv_excluded_companies' => array( 'Example Realty' ) ),
		'Companies'                          => array( 'zsv_company_screen' => 'rules' ),
		'Address of the primary review page' => array( 'zsv_review_url_primary' => 'https://reviews.example.com' ),
		'Address of your own rating page'    => array( 'zsv_review_url_custom' => 'https://www.example.com/rate' ),
		'Five star buttons'                  => array( 'zsv_rating_stars' => '1' ),
		'The call comes first'               => array( 'zsv_email_without_call' => '1' ),
		'Google reviews: automatic recording' => array( 'zsv_greviews_auto' => '1' ),
		'Satisfied customers'                => array( 'zsv_allow_system_close_won' => '1' ),
	),
	'prep'             => array(
		'CRM cut stage'        => array( 'zprep_settings' => array( 'cut_stage_name' => 'Cut' ) ),
		'Approved in billing'  => array( ZPREP_Billing::SYNC_OPT => 'yes' ),
		'Jobs without a date'  => array( 'zprep_settings' => array( 'queue_scheduled_only' => 1 ) ),
		'Kinds of piece'       => array( 'zprep_kinds' => array( array( 'key' => 'table-top', 'label' => 'Table top', 'words' => array( 'table top' ) ) ) ),
		'Check each job against billing' => array( 'zprep_match' => array( 'on' => 1 ) ),
		'Prep in Privacy View' => array( 'zprep_privacy_view_mode' => 'on' ),
	),
	'receipts'         => array(
		'Who may read an uploaded invoice' => array( ZRCPT_Receipt::OPTION_KEY => array( 'reader_any_provider' => 1 ) ),
		'Test receipts in Privacy View'    => array( 'zrcpt_privacy_view_mode' => 'test' ),
		'Receipts without photos'          => array( ZRCPT_Receipt::OPTION_KEY => array( 'without_photos' => 1 ) ),
		'It comes in more than one grade or color' => array( 'zrcpt_cards' => array( array( 'title' => 'Example board', 'match' => array( 'board' ), 'grades' => array( array( 'id' => 'light', 'title' => 'Light' ), array( 'id' => 'heavy', 'title' => 'Heavy' ) ) ) ) ),
	),
	'route-planner'    => array(
		"The Ai may read places' rules (off until you turn it on: each reading costs money, inside your monthly Ai budget)." => array( 'zrp_settings' => array( 'trailer_read_rules' => 1 ) ),
		"The Ai may read places' rules on yard signs (off until you turn it on: each reading costs money, inside your monthly Ai budget and the most for one reading above). Off, a person writes them in below." => array( 'zrp_settings' => array( 'sign_read_rules' => 1 ) ),
		'Accounts in Privacy View' => array( 'zrp_privacy_view_mode' => 'on' ),
		'What the survey listens for' => array( 'zrp_settings' => array( 'vocab_extra' => 'corner_lots | Corner lots | | | corner lot' ) ),
		'The phone says back what it noted while driving (off by default).' => array( 'zrp_settings' => array( 'readback' => 1 ) ),
		'Sales and the admin tier hold the Route Planner by role (off: only the people given it in User Management; it can still be taken from one person there).' => array( 'zrp_settings' => array( 'everyone' => 1 ) ),
	),
	'team-roles'       => array( 'Team Roles in Privacy View' => array( 'zro_privacy_view_mode' => 'on' ) ),
	'mailbox-identity' => array( 'Show "Pull aliases from Microsoft" on profiles' => array( 'zmi_flags' => array( 'autofill' => 'yes' ) ) ),
	'doorhangers'      => array(
		'Service advertised'       => array( 'zdh_settings' => array( 'service' => 'Lamps' ) ),
		'Map key'                  => array( 'zdh_settings' => array( 'paper_key' => 'X = skipped' ) ),
		'Spoken turns'             => array( 'zdh_settings' => array( 'nav_voice' => 1 ) ),
		'Neighborhood figures'     => array( 'zdh_settings' => array( 'census_on' => 1 ) ),
		'School and worship hours' => array( 'zdh_walk_rules' => array( 'weekdays' => array( 'mon' ) ) ),
		'House addresses'          => array( 'zdh_address_source' => array( 'base' => 'https://gis.example.com/arcgis/rest/services', 'layers' => array( 'addresses' => 'Addresses' ) ) ),
	),
	'leads'            => array(
		'Kinds'                       => array( 'zl_sells' => array( 'from_catalog' => 1 ) ),
		'Who works where'             => array( 'zl_area_from' => 'territories' ),
		'CRM field with the territory' => array( 'zl_crm_territory_field' => 'Area' ),
		'Leads in Privacy View'       => array( 'zl_privacy_view_mode' => 'on' ),
	),
	'charts'           => array(
		'Offline snapshots'            => array( 'zch_settings' => array( 'snapshots' => true ) ),
		'Assistant'                    => array( 'zch_settings' => array( 'bot_totals' => true ) ),
		'Assistant: records'           => array( 'zch_settings' => array( 'bot_records' => true ) ),
		'Privacy View account: totals' => array( 'zch_settings' => array( 'pv_totals' => true ) ),
	),
	'ai-workspace'     => array( 'Web search' => array( 'zaw_settings' => array( 'web' => 1 ) ) ),
	'stock'            => array( 'Auto-deduct from billed jobs' => array( 'zstock_auto_sync' => '1' ), 'Who sees what things cost' => array( 'zstock_costs_for' => 'everyone' ) ),
	'security-monitor' => array( 'Armed' => array( ZSM::OPT . 'enabled' => 'on' ) ),
	'knowledge'        => array( 'Enable email-in' => array( 'zkv_mail_config' => array( 'enabled' => true ) ) ),
	'agreements'       => array( 'Who gets agreements' => array( 'zagr_mode' => 'on' ) ),
	'media'            => array(
		'Photo reader'          => array( 'zml_see_uses' => array( 'sign' => 'watch' ) ),
		'3D uploads'            => array( 'zml_3d_mode' => 'owners' ),
		'Media in Privacy View' => array( 'zml_privacy_view_mode' => 'on' ),
	),
	'notes'            => array(
		'Read notes to set reminders' => array( 'znote_reader_mode' => 'on' ),
		'Notes in Privacy View'       => array( 'znote_privacy_view_mode' => 'on' ),
	),
);

/** The answer of a row, or what stopped it. */
function answer( callable $on ) {
	try {
		return (bool) call_user_func( $on );
	} catch ( \Throwable $e ) {
		return $e->getMessage();
	}
}

/** A fresh request: what the classes a list asks have remembered is forgotten. */
function fresh( string $src ): void {
	preg_match_all( '/\b(Z[A-Z]+_\w+)::/i', $src . ' ZDZ_Business_Profile:: ZDZ_Business_Profile_Paper::', $m );
	foreach ( array_unique( $m[1] ) as $c ) {
		if ( ! class_exists( $c ) ) {
			continue;
		}
		$r = new ReflectionClass( $c );
		foreach ( $r->getDefaultProperties() as $name => $value ) {
			$p = $r->getProperty( $name );
			if ( $p->isStatic() ) {
				$p->setAccessible( true );
				$p->setValue( null, $value );
			}
		}
	}
}

// The pages: a slug as it is registered, itself or by the name of a constant.
$menus = '';
foreach ( $files as $path => $src ) {
	$menus .= false === strpos( basename( $path ), 'turned-off' ) && preg_match( '/add_(?:sub)?menu_page|add_options_page|const PAGE /', $src ) ? $src : '';
}
foreach ( $groups as $app => $rows ) {
	$own   = 'zorderz' === $app ? "$root/zorderz/inc/class-zdz-turned-off.php" : "$root/zorderz-apps/apps/$app/turned-off.php";
	$words = '';
	foreach ( $files as $path => $src ) {
		if ( $path !== $own && 0 === strpos( $path, 'zorderz' === $app ? "$root/zorderz/inc/" : "$root/zorderz-apps/apps/$app/" ) ) {
			$words .= plain( $src );
		}
	}
	ok( is_array( $rows ) && $rows, "$app: its list has rows" );
	$seen = array();
	foreach ( (array) $rows as $r ) {
		$label = (string) ( $r['label'] ?? '' );
		$name  = "$app: \"$label\"";
		ok( '' !== $label && ! isset( $seen[ $label ] ), "$name is there once" );
		$seen[ $label ] = true;
		ok( ! array_diff( array_keys( $r ), array( 'label', 'what', 'page', 'tab', 'in', 'needs', 'on' ) ), "$name has no part the page does not know" );
		if ( isset( $r['in'] ) ) {
			ok( '' !== $r['in'] && ! isset( $r['page'] ), "$name says where it is" );
		} else {
			$page = (string) ( $r['page'] ?? '' );
			ok( false !== strpos( $words, $label ), "$name stands on its settings page in the same words" );
			ok( '' === ( $r['what'] ?? '' ) || false !== strpos( $words, $r['what'] ), "$name: \"" . ( $r['what'] ?? '' ) . '" stands there too' );
			ok( false !== strpos( $menus, "'$page'" ) || ( 'zorderz-charts-settings' === $page && false !== strpos( $menus, "ZCH_SLUG . '-settings'" ) ), "$name leads to a page that is registered ($page)" );
			$GLOBALS['pages'][ $page ] = true;
		}
		$GLOBALS['zdz_test_options'] = array();
		fresh( $files[ $own ] ?? '' );
		$a = answer( $r['on'] );
		ok( false === $a, "$name is off where nothing was chosen " . ( is_string( $a ) ? $a : '' ) );
		if ( ! isset( $on[ $app ][ $label ] ) ) {
			ok( false, "$name has its setting in this test" );
			continue;
		}
		$GLOBALS['zdz_test_options'] = $on[ $app ][ $label ];
		fresh( $files[ $own ] ?? '' );
		$a = answer( $r['on'] );
		ok( true === $a, "$name is on once it is set " . ( is_string( $a ) ? $a : '' ) );
	}
	ok( ! array_diff( array_keys( $on[ $app ] ?? array() ), array_keys( $seen ) ), "$app: no setting here is without its row" );
}
$GLOBALS['zdz_test_options'] = array();

// The page itself.
$say  = static function ( array $g ): string {
	$GLOBALS['zdz_test_filters']['zdz_turned_off'] = static function () use ( $g ) { return $g; };
	ob_start();
	ZDZ_Turned_Off::render();
	return (string) ob_get_clean();
};
$is   = static function ( bool $v ) { return static function () use ( $v ) { return $v; }; };
$html = $say( array(
	'lamps' => array( 'label' => 'Lamps', 'rows' => array(
		array( 'label' => 'Warm-light, half', 'what' => 'Dim <them>', 'page' => 'zana-settings', 'tab' => 'two', 'on' => $is( true ) ),
		array( 'label' => 'Bulbs', 'page' => 'zana-settings', 'needs' => 'value', 'on' => $is( false ) ),
		array( 'label' => 'Inside', 'in' => 'In the app: Lamps.', 'on' => $is( false ) ),
		array( 'label' => 'No page', 'page' => 'not-there', 'on' => $is( true ) ),
		array( 'label' => 'Broken', 'page' => 'zana-settings', 'on' => static function () { return Not_Here::on(); } ),
		'nonsense',
	) ),
	'gone'  => array( 'label' => 'Gone', 'rows' => array( array( 'label' => 'x', 'page' => 'not-there', 'on' => $is( true ) ) ) ),
	'bad'   => 7,
) );
ok( false !== strpos( $html, 'On here: 1 of 3.' ), 'it counts what is on, of the features that are here' );
ok( false !== strpos( $html, 'page=zana-settings&amp;tab=two#:~:text=Warm%2Dlight%2C%20half' ), 'a link opens the page at the feature' );
ok( false !== strpos( $html, 'Dim &lt;them&gt;' ) && false === strpos( $html, '<them>' ), 'words are words' );
ok( false !== strpos( $html, 'Empty' ) && false !== strpos( $html, 'In the app: Lamps.' ), 'a value that is missing, and a switch inside an app, say so' );
ok( false === strpos( $html, 'No page' ) && false === strpos( $html, 'Broken' ) && false === strpos( $html, 'Gone' ), 'what is not on this site is not on the list' );
ok( false === strpos( $say( array() ), '<table' ), 'with nothing to list it lists nothing' );
$GLOBALS['admin'] = false;
ok( '' === $say( array( 'lamps' => array( 'label' => 'Lamps', 'rows' => array( array( 'label' => 'Bulbs', 'page' => 'zana-settings', 'on' => $is( true ) ) ) ) ) ), 'only an administrator sees it' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
