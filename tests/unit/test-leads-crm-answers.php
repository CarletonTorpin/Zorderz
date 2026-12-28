<?php
/**
 * Leads: what an answer of the CRM means, and what one that is none must not do. On a real SQL database, with the CRM
 * scripted at its HTTP door.
 *
 *   no answer    a web page with status 200, nothing, half an answer, a refusal, or silence never reads as "there is no such
 *                lead": nothing is marked as deleted, no customer is given back to the next search, no note is lost;
 *   its own null only that means that a lead is gone;
 *   in between   one lead that cannot be read holds up no other; three in a row end the sync;
 *   the words    an error of the CRM repeats the customer it was about, so only its number is logged and shown;
 *   the audit    a line about a search or a lead names who it was.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-crm-answers.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';

/** The audit log keeps its lines. */
class ZDZ_Admin_Dashboard {
	public static $log = array();
	public static function log_action( $user_id, $type, $detail = '', $app = '', $meta = array() ) { self::$log[] = array( $user_id, $type, $detail, $app, $meta ); return true; }
}

leads_harness_load( array(
	'interface-zl-crm-port.php', 'class-zl-choices.php', 'class-zl-freshbooks.php', 'class-zl-admin.php', 'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php',
	'class-zl-poe-client.php', 'class-zl-nutshell.php', 'class-zl-nutshell-crm-port.php', 'class-zl-nutshell-writeback.php', 'class-zl-lead-groups.php', 'class-zl-lead-calls.php',
	'class-zl-lead-recovery.php', 'class-zl-lead-generator.php', 'class-zl-dashboard.php',
) );
global $wpdb;
$D = new ZL_Dashboard();
$N = ZL_Lead_Interaction::get_instance();
$log = tempnam( sys_get_temp_dir(), 'zl' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $log );
$logged = function () use ( $log ) { $t = (string) file_get_contents( $log ); file_put_contents( $log, '' ); return $t; };

/** What the CRM answers: 'method' or 'method:lead id' => a whole HTTP answer, a WP_Error, or a result. */
$say  = array();
$http = static function ( int $code, string $body ) { return array( 'response' => array( 'code' => $code ), 'body' => $body ); };
$GLOBALS['leads_http'] = function ( $url, $args ) use ( &$say, $http ) {
	$q = is_array( $args['body'] ) ? array( 'method' => '' ) : json_decode( $args['body'], true );
	if ( 'getApiForUsername' === $q['method'] ) {
		return $http( 200, '{"result":{"api":"app.example.com"}}' );
	}
	$id = $q['params']['leadId'] ?? $q['params']['query']['leadId'] ?? '';
	$a  = $say[ $q['method'] . ':' . $id ] ?? $say[ $q['method'] ] ?? array();
	return $a instanceof WP_Error || isset( $a['response'] ) ? $a : $http( 200, json_encode( array( 'result' => $a ) ) );
};
$salt = wp_salt( 'auth' );
update_option( 'zl_fb_access_token', 'token' );
update_option( 'zl_ns_email', 'crm@example.com' );
update_option( 'zl_ns_api_key', openssl_encrypt( 'test-key', 'AES-256-CBC', $salt, 0, substr( hash( 'sha256', $salt ), 0, 16 ) ) );
leads_person( 1, 'Alex', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );

/** Two leads in the CRM with notes and a cool-down, a sync, and what became of them. */
$sync = function () use ( $D, $wpdb ) {
	foreach ( array( 'zl_leads', 'zl_batches', 'zl_lead_history' ) as $t ) {
		$wpdb->query( "DELETE FROM wp_{$t}" );
	}
	list( , $ids ) = leads_search( array(), array(
		array( 'nutshell_lead_id' => '71', 'nutshell_status' => 'Open', 'salesperson_notes' => 'Called on Monday', 'freshbooks_client_id' => 'c1' ),
		array( 'nutshell_lead_id' => '72', 'nutshell_status' => 'Open', 'salesperson_notes' => 'Wants two', 'freshbooks_client_id' => 'c2' ),
	) );
	foreach ( array( 'c1', 'c2' ) as $c ) {
		$wpdb->insert( 'wp_zl_lead_history', array( 'freshbooks_client_id' => $c, 'last_batch_id' => 1, 'last_generated_at' => '2026-03-02 15:05:00' ) );
	}
	$r = leads_call( array( $D, 'ajax_sync_nutshell' ), 1 );
	return array( 'said' => $r, 'leads' => array_map( function ( $id ) { $l = leads_row( 'zl_leads', $id ); return array( $l['nutshell_status'], $l['salesperson_notes'] ); }, $ids ), 'held' => $wpdb->get_col( 'SELECT freshbooks_client_id FROM wp_zl_lead_history ORDER BY freshbooks_client_id' ) );
};
$as_before = array( array( 'Open', 'Called on Monday' ), array( 'Open', 'Wants two' ) );

/* ── an answer that is none ── */
$none = array(
	'a web page'         => $http( 200, '<html><body>Back in a minute</body></html>' ),
	'nothing'            => $http( 200, '' ),
	'"null"'             => $http( 200, 'null' ),
	'an empty object'    => $http( 200, '{}' ),
	'half an answer'     => $http( 200, '{"id":"3","jsonrpc":"2.0"}' ),
	'an answer cut off'  => $http( 200, '{"id":"3","result":{"id":71,"sta' ),
	'"result": false'    => $http( 200, '{"result":false,"id":"3"}' ),
	'a word for a lead'  => $http( 200, '{"result":"ok","id":"3"}' ),
	'an error'           => $http( 200, '{"error":{"code":-32000,"message":"No lead for Casey Morgan"}}' ),
	'a page with a 502'  => $http( 502, '<html>Bad gateway</html>' ),
	'silence'            => new WP_Error( 'http', 'cURL error 28: Operation timed out' ),
);
foreach ( $none as $what => $answer ) {
	$say = array( 'getLead' => $answer );
	$got = $sync();
	same( array( $as_before, array( 'c1', 'c2' ) ), array( $got['leads'], $got['held'] ), $what . ': no lead is deleted, no customer is given back, no note is lost' );
	ok( false === $got['said']->ok && 0 === strpos( (string) $got['said']->data, 'The CRM did not answer. Every lead stays as it was.' ), $what . ': and it is said', $got['said']->data );
}
ok( false === strpos( $logged(), 'Casey' ), 'and no customer is in the log' );

/* ── a lead without anything in it ── */
foreach ( array( '{}', '[]' ) as $empty ) {
	$say = array( 'getLead' => $http( 200, '{"result":' . $empty . ',"id":"3"}' ) );
	$got = $sync();
	same( array( $as_before, array( 'c1', 'c2' ) ), array( $got['leads'], $got['held'] ), $empty . ' is no lead, and no word that it is gone' );
}
$say = array( 'getLead' => array( 'id' => 71, 'status' => array( 'id' => 2 ) ), 'findTimeline' => $http( 200, '{"result":null,"id":"3"}' ) );
same( array( 'Lost', 'Called on Monday' ), $sync()['leads'][0], '"null" instead of the list of notes: they stay' );
$logged();

/* ── its own word ── */
$say = array( 'getLead' => $http( 200, '{"result":null,"error":null,"id":"4"}' ) );
$got = $sync();
same( array( 'Deleted', array(), 2 ), array( $got['leads'][0][0], $got['held'], $got['said']->data['freed'] ), '"result": null is the CRM saying that the lead is gone' );
$say = array( 'getLead:71' => array( 'id' => 71, 'status' => array( 'id' => 1 ) ), 'getLead:72' => array( 'id' => 72, 'deletedTime' => '2026-03-01' ), 'findTimeline' => array( array( 'entityType' => 'Notes', 'note' => 'Bought it', 'createdTime' => '2026-03-05 10:00:00' ) ) );
$got = $sync();
same( array( array( 'Won', '[2026-03-05] Bought it' ), array( 'c1' ) ), array( $got['leads'][0], $got['held'] ), 'a lead that is there gets its state and its notes' );

/* ── notes that could not be read ── */
foreach ( $none as $what => $answer ) {
	$say = array( 'getLead' => array( 'id' => 71, 'status' => array( 'id' => 2 ) ), 'findTimeline' => $answer );
	$got = $sync();
	same( array( array( 'Lost', 'Called on Monday' ), array( 'Lost', 'Wants two' ) ), $got['leads'], $what . ' instead of the notes: the state is kept, and the notes stay' );
}
$say = array( 'getLead' => array( 'id' => 71, 'status' => array( 'id' => 2 ) ), 'findTimeline' => array() );
same( array( 'Lost', '' ), $sync()['leads'][0], 'no notes in the CRM: none here' );
$logged();

/* ── one lead that cannot be read ── */
$say = array( 'getLead:71' => $none['a web page'], 'getLead:72' => array( 'id' => 72, 'status' => array( 'id' => 1 ) ), 'findTimeline' => array() );
$got = $sync();
same( array( $as_before[0], array( 'Won', '' ) ), $got['leads'], 'it holds up no other' );
same( array( 1, 1, 'The CRM\'s status of 1 lead was read. 1 could not be read and stays as it was.' ), array( $got['said']->data['synced'], $got['said']->data['missed'], $got['said']->data['message'] ), 'and is counted' );

/* ── when a sync gives up ── */
$five = function ( $answer ) use ( $D, $wpdb, &$say ) {
	$wpdb->query( 'DELETE FROM wp_zl_leads' );
	leads_search( array(), array_map( function ( $n ) { return array( 'nutshell_lead_id' => (string) $n, 'nutshell_status' => 'Open' ); }, range( 81, 85 ) ) );
	$say = array( 'findTimeline' => array(), 'getLead:81' => array( 'id' => 81, 'status' => array( 'id' => 1 ) ), 'getLead' => $answer, 'getLead:85' => array( 'id' => 85, 'status' => array( 'id' => 1 ) ) );
	$r   = leads_call( array( $D, 'ajax_sync_nutshell' ), 1 );
	return array( $r->data['synced'], $r->data['missed'], false !== strpos( $r->data['message'], 'stopped answering' ) );
};
same( array( 1, 3, true ), $five( $none['a web page'] ), 'three in a row without an answer: it ends, and says so' );
same( array( 2, 3, false ), $five( $none['an error'] ), 'an error about one lead is an answer: it goes on' );
// It says where each lead stands, and is silent about the notes: each question for them would take half a minute.
$wpdb->query( 'DELETE FROM wp_zl_leads' );
leads_search( array(), array_map( function ( $n ) { return array( 'nutshell_lead_id' => (string) $n, 'nutshell_status' => 'Open', 'salesperson_notes' => 'Called' ); }, range( 81, 88 ) ) );
$say   = array( 'getLead' => array( 'id' => 81, 'status' => array( 'id' => 1 ) ), 'findTimeline' => $none['silence'] );
$door  = $GLOBALS['leads_http'];
$times = 0;
$GLOBALS['leads_http'] = function ( $url, $args ) use ( $door, &$times ) { $times += false !== strpos( is_string( $args['body'] ) ? $args['body'] : '', 'findTimeline' ) ? 1 : 0; return $door( $url, $args ); };
$r = leads_call( array( $D, 'ajax_sync_nutshell' ), 1 );
$GLOBALS['leads_http'] = $door;
same( array( 8, 3, array( 'Won|Called' ) ), array( $r->data['synced'], $times, $wpdb->get_col( "SELECT DISTINCT nutshell_status || '|' || salesperson_notes FROM wp_zl_leads" ) ), 'silent about the notes: three questions, not one for each lead; every lead gets its state and keeps its notes' );
ok( false !== strpos( $r->data['message'], 'The notes could not be read' ), 'and it is said', $r->data['message'] );
$logged();

/* ── a lead's notes on its card ── */
list( , $l ) = leads_search( array(), array( array( 'nutshell_lead_id' => '73' ) ) );
$say = array( 'getLead' => $none['a web page'] );
$r   = leads_call( array( $N, 'ajax_get_lead_notes' ), 1, array( 'lead_id' => (string) $l[0] ) );
same( array( true, array(), true ), array( $r->ok, $r->data['notes'], $r->data['unread'] ), 'a card says that the notes could not be read' );
$say = array( 'getLead' => array( 'id' => 73, 'notes' => array( array( 'body' => 'Side door' ) ) ) );
$r   = leads_call( array( $N, 'ajax_get_lead_notes' ), 1, array( 'lead_id' => (string) $l[0] ) );
same( array( 'Side door', false ), array( $r->data['notes'][0]['text'], $r->data['unread'] ), 'and that is not kept: the next look asks again' );
$logged();

/* ── the CRM's words ── */
$crm  = new ZL_Nutshell();
$told = function ( $answer ) use ( &$say, $crm ) {
	$say = array( 'newContact' => $answer );
	try {
		$crm->new_contact( array( 'name' => 'Casey Morgan' ) );
	} catch ( Throwable $e ) {
		return $e->getMessage();
	}
	return '';
};
same( 'Nutshell API error (HTTP 400) calling \'newContact\' (error -32602)', $told( $http( 400, '{"error":{"code":-32602,"message":"Casey Morgan, 12 Oak Lane is not valid"}}' ) ), 'a refusal: the call, the status, and the number' );
same( 'Nutshell RPC error on \'newContact\' (error 12)', $told( $http( 200, '{"error":{"code":12,"message":"duplicate of Casey Morgan"}}' ) ), 'a refusal inside an answer' );
same( 'Nutshell RPC error on \'newContact\'', $told( $http( 200, '{"error":"duplicate of Casey Morgan"}' ) ), 'one without a number' );
ok( 0 === strpos( $told( $http( 200, '{"error":{"code":1,"message":"Invalid API key for crm@example.com"}}' ) ), 'Nutshell authentication failed.' ), 'a refused sign-in is still known as one' );
same( false, ZL_Lead_Recovery::classify_error( $told( $http( 401, '' ) ) )['retryable'], 'by the Create button too' );
same( true, ZL_Lead_Recovery::classify_error( $told( $http( 503, '' ) ) )['retryable'], 'which tries again after a short trouble' );
$said = $logged();
ok( '' !== $said && false === strpos( $said, 'Casey' ) && false === strpos( $said, 'Oak' ), 'none of it is in the log', $said );

/* ── the audit log ── */
list( $b ) = leads_search( array( 'batch_tag' => 'FULL · Everyone · Mar 2' ), array( array() ) );
ZDZ_Admin_Dashboard::$log = array();
leads_call( array( $D, 'ajax_delete_batch' ), 1, array( 'batch_id' => (string) $b ) );
same( array( array( 1, 'lead_generator', 'Search deleted: FULL · Everyone · Mar 2 (1 leads)', 'leads', array( 'batch_id' => $b ) ) ), ZDZ_Admin_Dashboard::$log, 'a line says who did it' );

unlink( $log );
leads_harness_done( 'what an answer of the CRM means' );
