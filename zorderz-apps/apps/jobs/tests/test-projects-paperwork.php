<?php
/**
 * The day the paperwork names, from the estimates and invoices kept on this site to a Project's card: read by the
 * platform's schedule reader, with what the CRM says beside it, and gone as soon as a visit is booked.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-paperwork.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
$root = dirname( __DIR__, 4 );
foreach ( array( 'zorderz/inc/class-zdz-inference', 'zorderz/inc/class-zdz-inference-dates', 'zorderz-apps/apps/estimate/includes/class-zest-book', 'zorderz-apps/apps/jobs/includes/class-zjob-paperwork', 'zorderz-apps/apps/jobs/includes/class-zjob-project-parts', 'zorderz-apps/apps/jobs/includes/parts/class-zjob-part-paper' ) as $f ) {
	require_once $root . '/' . $f . '.php';
}
/** The CRM: one lead, and two activities of which one is another lead's. */
final class ZDZ_Core_Nutshell {
	public static $calls = 0;
	public function is_configured() { return true; }
	public function get_lead( $id, $rev = '' ) {
		self::$calls++;
		return array( 'id' => $id, 'contacts' => array( array( 'name' => array( 'displayName' => 'Casey  Sampleton' ) ) ), 'assignee' => array( 'name' => 'Jordan' ) );
	}
	public function get_activities( $q ) {
		return array( array( 'leadId' => 1, 'startTime' => '2020-01-01T10:00:00Z' ), array( 'links' => array( 'leads' => array( $q['query']['leadId'] ) ), 'startTime' => $GLOBALS['crm_day'] ) );
	}
}
foreach ( array( 'pv_test BIGINT NOT NULL DEFAULT 0', 'pv_removed_at DATETIME', 'doc_date DATE', 'updated_at DATETIME', "crm_lead_id VARCHAR(50) NOT NULL DEFAULT ''" ) as $col ) {
	$wpdb->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN ' . $col );
}
$wpdb->make( "CREATE TABLE wp_zest_invoices (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	invoice_number VARCHAR(50) NOT NULL DEFAULT '',
	source_estimate_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	items_json LONGTEXT NULL,
	notes TEXT NULL,
	status VARCHAR(20) NOT NULL DEFAULT 'draft',
	doc_date DATE NULL DEFAULT NULL,
	created_at DATETIME NULL DEFAULT NULL,
	updated_at DATETIME NULL DEFAULT NULL,
	PRIMARY KEY  (id)
) " . $wpdb->get_charset_collate() . ';' );
/** The team, as the pickers have it. */
final class ZDZ_Party { public static function selectable_people( $a = array() ) { return array_map( static function ( $id ) { return array( 'id' => $id, 'name' => '', 'initials' => '' ); }, array( ALEX, JORDAN, SAM, ROBIN ) ); } }
ZJOB_Paperwork::init();
Zdz_Inference_Dates::boot();
ZJOB_Part_Paper::init();

$monday = ( new DateTimeImmutable( 'next monday', wp_timezone() ) )->modify( '+7 days' );
$day    = static function ( int $n, string $f = 'Y-m-d' ) use ( $monday ): string { return $monday->modify( '+' . $n . ' days' )->format( $f ); };
$now    = gmdate( 'Y-m-d H:i:s' );
$crm_day = $day( 4 ) . 'T18:00:00Z';
$items  = static function ( string $line ): string { return (string) json_encode( array( array( 'description' => 'Location', 'sub_description' => $line, 'qty' => 1 ) ) ); };
$read   = static function () { $was = ini_set( 'error_log', '/dev/null' ); Zdz_Inference::run_now(); ini_set( 'error_log', (string) $was ); flush_all(); };
$card   = static function ( string $pid, int $who = ALEX ): string { return (string) ( ZJOB_Project_Parts::cards( array( $pid ), $who )[ $pid ]['paper']['line'] ?? '' ); };
$opened = static function ( string $pid ): ?array { return ZJOB_Project_Parts::detail( Zjob_Project::get( $pid ), array(), ALEX, array() )['paper'] ?? null; };

section( 'Off until the business says so' );
list( $eA, $A ) = quote( ALEX, 'Casey Sampelton', '12 Sample St', array( 'doc_number' => '1001', 'status' => 'accepted', 'created_at' => $now, 'crm_lead_id' => '900', 'items_json' => $items( 'Springfield (SE) Scheduled ' . $day( 3, 'n/j' ) . ', 10 am' ) ) );
list( $eB, $B ) = quote( ALEX, 'Riley Sampleford', '3 Sample Ln', array( 'doc_number' => '1002', 'status' => 'sent', 'created_at' => $now, 'items_json' => $items( 'Scheduled ' . $day( 3, 'n/j' ) ) ) );
list( $eC, $C ) = quote( ALEX, 'Blake Sampleby', '4 Sample Ln', array( 'doc_number' => '1003', 'status' => 'accepted', 'created_at' => $now, 'items_json' => $items( 'Scheduled ' . $day( 2, 'n/j' ) ) ) );
$read();
same( array( '', null ), array( $card( $A ), Zdz_Inference::last_run() ), 'no paper is read' );

section( 'Read, and shown as a suggestion' );
$GLOBALS['options'][ Zdz_Inference_Dates::OPTION ] = array( 'on' => true );
$GLOBALS['meta'][ SAM ]['zdz_user_initials'] = 'SE';
$read();
$l = Zdz_Inference::last_run();
same( array( 'ok', 2, 2 ), array( $l['status'], $l['read'], $l['hints'] ), 'the two accepted estimates, never the quote' );
$who = ZJOB_Visits::suggested( $A )['assignee_user_id'];
same( array( SAM, '10:00', 'estimate 1001', false ), array( $who, ZJOB_Visits::suggested( $A )['time'], ZJOB_Visits::suggested( $A )['basis'], ZJOB_Visits::suggested( $A )['passed'] ), 'who goes, at what time, and from which paper' );
ok( 0 === strpos( $card( $A ), 'Suggested: ' . ZJOB_Visits::day_words( $day( 3 ) ) ), 'the card suggests it', $card( $A ) );
same( '', $card( $B ), 'a quote nobody accepted has no day' );
$d = $opened( $A );
ok( 'Suggested' === $d['title'] && 'From estimate 1001. Not on the calendar yet.' === $d['note'], 'the opened Project says from which paper, and that nothing is booked', $d );
same( array( 'The CRM writes the name "Casey Sampleton".', 'The CRM has an activity on ' . ZJOB_Visits::day_words( $day( 4 ) ) . '.', 'In the CRM the lead is Jordan\'s.' ), $d['crm'], 'with what the CRM says beside it' );
same( 1, ZDZ_Core_Nutshell::$calls, 'one lead read' );
$read();
same( 1, ZDZ_Core_Nutshell::$calls, 'and not again an hour later' );
ok( false === strpos( (string) json_encode( $GLOBALS['options'] ), 'Sampelton' ), 'nothing of the paper\'s own text is kept' );

$long = gmdate( 'Y-m-d H:i:s', time() - 100 * 86400 );
list( $eF, $F ) = quote( ALEX, 'Robin Sampleway', '6 Sample Ln', array( 'doc_number' => '1006', 'status' => 'accepted', 'created_at' => $long, 'accepted_at' => $now, 'items_json' => $items( 'Scheduled ' . $day( 2, 'n/j' ) ) ) );
list( , $G )    = quote( ALEX, 'Blake Sampleway', '7 Sample Ln', array( 'doc_number' => '1007', 'status' => 'accepted', 'created_at' => $long, 'accepted_at' => $long, 'items_json' => $items( 'Scheduled ' . $day( 2, 'n/j' ) ) ) );
$read();
same( array( true, '' ), array( '' !== $card( $F ), $card( $G ) ), 'an old quote somebody accepted lately is read; one that was accepted long ago is not' );

section( 'The invoice, and a booked visit' );
$wpdb->insert( 'wp_zest_invoices', array( 'invoice_number' => '111', 'source_estimate_id' => $eC, 'created_at' => $now, 'items_json' => $items( 'Scheduled ' . $day( 6, 'n/j' ) ) ) );
$wpdb->update( 'wp_zest_estimates', array( 'converted_invoice_id' => $wpdb->insert_id, 'status' => 'converted' ), array( 'id' => $eC ) );
$read();
same( array( $day( 6 ), 'invoice 111' ), array( ZJOB_Visits::suggested( $C )['date'], ZJOB_Visits::suggested( $C )['basis'] ), 'the invoice is the later word' );
$GLOBALS['me'] = ALEX;
$s = ZSCH_Booking::options( ALEX, 'project', $C );
ok( ! empty( $s['token'] ), 'the sheet opens on it', $s );
ZSCH_Booking::book( ALEX, array( 'token' => $s['token'], 'date' => $day( 1 ), 'start' => '10:00', 'end' => '12:00', 'crew' => array( ALEX ), 'client_request_id' => 'request-1' ) );
flush_all();
same( array( '', null ), array( $card( $C ), $opened( $C ) ), 'a booked visit wins: nothing is suggested any more' );

section( 'A day that has passed, and one taken off the paper' );
$wpdb->update( 'wp_zest_estimates', array( 'items_json' => $items( 'Scheduled ' . gmdate( 'n/j', time() - 5 * 86400 ) ) ), array( 'id' => $eA ) );
$read();
$d = $opened( $A );
ok( '' === $card( $A ) && 'Paperwork named' === $d['title'] && $d['passed'] && false !== strpos( $d['note'], 'passed' ), 'it is no suggestion on a card, and said as passed on the Project', $d );
$wpdb->update( 'wp_zest_estimates', array( 'items_json' => $items( 'Not yet scheduled' ) ), array( 'id' => $eA ) );
$read();
same( array( '', null ), array( $card( $A ), $opened( $A ) ), 'gone from the paper, gone here' );
finish();
