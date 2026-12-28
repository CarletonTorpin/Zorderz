<?php
/**
 * The Document desk with its other parts there and a billing system connected: what an invoice's customer is told once the
 * billing system has it, the customer's link, what the paper's checks hold back, documents that began in the billing
 * system, the PDF, and the administrators' panel.
 *
 * Standalone (its own PHP process): it declares small stand-ins for the desk's other classes, which the in-process unit
 * tests must not. Run: php tests/unit/test-desk-with-billing.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );
require __DIR__ . '/../bootstrap-unit.php';
$zdz_log = tempnam( sys_get_temp_dir(), 'desk' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $zdz_log );

/* ── the desk's other parts, as small as they can be ──────────────────────── */

final class ZEST_Desk_Old {
	/** @var array kind:id => the billing system's document as this site has it */
	public static $docs = array();
	/** @var array user id => may they see it (null: not read just now) */
	public static $see = array();
	/** @var mixed fb_balance()'s answer, and whether it could be read */
	public static $fb = null;
	public static $unread  = false;
	public static $refuse  = array();   // purpose => { code, message }
	public static $stamped = array();
	public static function say( string $k ): string { return 'OLD ' . $k; }
	public static function allowed( int $uid ): bool { return in_array( $uid, array( 1, 2 ), true ); }
	public static function read_failed(): bool { return self::$unread; }
	/** @var string why a document cannot be read, in words; and does the record hold other words than the history has? */
	public static $why      = '';
	public static $reworded = false;
	/** @var array estimate id => { number, key } of the invoice the billing system has of it */
	public static $invoiced = array();
	public static function none_words(): string { return self::$why; }
	public static function history_none( int $uid, array $old ): string { return self::$why; }
	public static function history_reworded( array $d, array $body ): bool { return self::$reworded; }
	public static function invoiced( string $id ): ?array { return self::$invoiced[ $id ] ?? null; }
	public static function is_linked_number( string $n ): bool { return 1 === preg_match( '/^DESK-[EI]-13\d\d-/', $n ); }
	public static function linked_numbers( string $kind, string $id ): array { return array( 'DESK-' . ( 'invoice' === $kind ? 'I' : 'E' ) . '-13' . substr( '0' . ( (int) $id % 100 ), -2 ) . '-R4HW' ); }
	public static function old_of_body( array $b ): ?array { return is_array( $b['old_fb'] ?? null ) ? $b['old_fb'] : null; }
	public static function old_of_label( array $l ): ?array { return is_array( $l['old'] ?? null ) ? $l['old'] : null; }
	public static function view_body( array $b ): array { return $b; }
	public static function may_see_estimate( int $uid, string $id ): ?bool { return array_key_exists( $uid, self::$see ) ? self::$see[ $uid ] : false; }
	public static function may_see_invoice( int $uid, string $id ): ?bool { return self::may_see_estimate( $uid, $id ); }
	public static function doc( int $uid, string $kind, string $id, bool $history = false ): ?array { return true === self::may_see_estimate( $uid, $id ) ? ( self::$docs[ $kind . ':' . $id ] ?? null ) : null; }
	public static function refusal( array $d, string $purpose ): ?array { return self::$refuse[ $purpose ] ?? null; }
	public static function deposit_refusal( array $d ): ?array { return null; }
	public static function fb_balance( string $id, bool &$unread = false ): ?array { $unread = self::$unread; return self::$fb; }
	public static function inv_copy( string $id ): ?array { return isset( self::$docs[ 'invoice:' . $id ] ) ? array( 'number' => self::$docs[ 'invoice:' . $id ]['number'], 'estimate_id' => '' ) : null; }
	public static function newest_real_row( string $id ): ?array { return array( 'id' => 9, 'sent_at' => '', 'status' => 'created' ); }
	public static function stamp_desk_send( string $id, string $utc ): array { self::$stamped[] = array( $id, $utc ); return array( 9, true ); }
	public static function body_of( int $uid, array $d, string $email, string $number ): array {
		$old = array( 'id' => $d['fb_id'], 'paid_before_cents' => $d['paid_cents'] ) + array_intersect_key( $d, array_flip( array( 'kind', 'number', 'status', 'as_of', 'amount_cents', 'outstanding_cents' ) ) ) + array( 'discount_cents' => 0, 'client_id' => '77' );
		return array( 'customer' => array( 'name' => 'Morgan Example', 'email' => $email ), 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'rate_cents' => $d['amount_cents'], 'amount_cents' => $d['amount_cents'] ) ), 'issued' => '2026-01-05', 'old_fb' => $old );
	}
	public static function link( int $uid, array $d, string $email ): array {
		$n = self::linked_numbers( $d['kind'], $d['fb_id'] )[0];
		$f = ZEST_Docs_Gate::call( 'doc.find', array( 'number' => $n ) );
		if ( ! empty( $f['ok'] ) ) {
			return array( 'ok' => true, 'made' => false, 'id' => $f['result']['doc']['id'] );
		}
		$b = self::body_of( $uid, $d, $email, $n );
		$r = ZEST_Docs_Gate::call( 'doc.create', array( 'kind' => $d['kind'], 'number' => $n, 'total_cents' => $d['amount_cents'], 'label' => ZEST_Docs_Gate::seal( array( 'name' => 'Morgan Example', 'old' => $b['old_fb'] ) ), 'body' => ZEST_Docs_Gate::seal( $b ), 'created_by' => $uid ) );
		return empty( $r['ok'] ) ? array( 'ok' => false, 'code' => $r['error'], 'message' => $r['message'] ) : array( 'ok' => true, 'made' => true, 'id' => $r['result']['id'] );
	}
	public static function estimates( int $uid, string $q ): array {
		return array( 'ok' => true, 'rows' => array( array( 'fb_id' => '501', 'number' => '1001', 'status' => 'sent' ), array( 'fb_id' => '502', 'number' => '1002', 'status' => 'sent', 'fb_only' => true ) ), 'as_of' => '2026-01-05T10:00:00Z' );
	}
	public static function invoices( int $uid, string $q ): array { return array( 'ok' => false, 'why' => 'no_copy' ); }
	public static function desk_states( string $kind, array $ids ): ?array { return array_fill_keys( $ids, array( 'emailed_count' => 1 ) ); }
	public static function state_of( array $row ): array { return array( 'id' => $row['id'], 'emailed_count' => $row['emailed_count'] ); }
}

final class ZEST_Desk_Paper {
	const SCHEDULE = 'zest_desk_schedule';
	public static $blocking = array();   // the document's findings that hold it back
	public static $message  = array();   // the message's
	public static $broken   = false;     // the rule cannot read it
	public static $schedule = null;      // [ code, words ]
	public static function findings( string $kind, string $number, array $body, int $job = 0, string $id = '' ): array { return self::found( self::$blocking ); }
	public static function message_findings( string $m, string $kind, string $number, array $body, int $job = 0, string $id = '' ): array { return self::found( self::$message ); }
	private static function found( array $f ): array {
		if ( self::$broken ) {
			throw new RuntimeException( 'the rule failed on Morgan Example, morgan@example.com' );
		}
		return array( 'findings' => $f, 'blocking' => $f, 'limit' => '1000.00' );
	}
	public static function refusal( array $b, string $kind, string $number, string $as = '', string $maker = '' ): string { return 'It asks for more than the limit (' . $as . ').'; }
	public static function placeholder( array $lines, ?array $tokens = null ): ?array {
		foreach ( $lines as $i => $l ) {
			if ( preg_match( '/\[[^\]]+\]/', $l['name'], $m ) && ( null === $tokens || isset( $tokens[ strtolower( $m[0] ) ] ) ) ) {
				return array( $i, $m[0] );
			}
		}
		return null;
	}
	public static function fill_ins( array $texts ): array {
		preg_match_all( '/\[[^\]]+\]/', strtolower( implode( ' ', $texts ) ), $m );
		return array_fill_keys( $m[0], true );
	}
	public static function fb_doc( string $kind, string $number, array $body, string $id = '' ): array { return array( 'kind' => $kind, 'lines' => array() ); }
	public static function schedule_mode(): string { return 'off'; }
	public static function schedule_wanted( array $d ): bool { return null !== self::$schedule; }
	public static function schedule_refusal( array $d ): ?array { return self::$schedule; }
	public static function schedule_notes( string $n, string $t, array $d ): array { return array( $n, $t ); }
	public static function is_tax_line( array $l ): bool { return false; }
	public static function priced_tax_line( array $l ): int { return -1; }
	public static function tax_line( array $l ): array { return $l; }
	public static function tax_line_name(): string { return 'Tax included'; }
	public static function warranty( string $n, array $l ): string { return $n; }
	public static function email_notes( string $n ): string { return preg_replace( '#https?://\S+#', '', $n ); }
	public static function job_pretax( string $k, array $b ): int { return 0; }
	public static function state_end( string $why, string $maker = '' ): string { return 'Ask ' . $maker . '.'; }
	public static function with_end( string $t, string $end ): string { return $t . ' ' . $end; }
}

final class ZEST_Desk_Pdf {
	public static $answer = array( 'ok' => true, 'pdf' => '%PDF-1.4 example' );
	public static $sheet  = array();
	public static function make( array $s ): array { self::$sheet = $s; return self::$answer; }
	public static function cannot_print( string $t ): string { return false !== strpos( $t, '漢' ) ? '漢' : ''; }
}

final class ZEST_Desk_View {
	public static $n       = 0;
	public static $expired = false;
	public static function new_token(): string { self::$n++; return str_pad( 'token-' . self::$n . '-', 43, 'x' ); }
	public static function token_ok( string $t ): bool { return 1 === preg_match( '/^[A-Za-z0-9_-]{43}\z/', $t ); }
	public static function url( string $t, string $kind = 'estimate' ): string { return home_url( '/' . $kind . '/' . $t . '/' ); }
	public static function link_expired( array $row ): bool { return self::$expired && '' !== $row['view_at']; }
	public static function link_until( array $row ): int { return self::$expired ? time() - 60 : time() + 60; }
}

final class ZEST_Desk_Catchup {
	const STREAK = 'zest_desk_streak';
	public static $there = true;
	public static $plan  = null;
	public static $send  = null;
	public static $marks = array();
	public static $seen  = null;
	public static $asked = 0;   // how often it was asked for a document's salesperson
	public static function available(): bool { return self::$there; }
	public static function salesperson( array $body, array $row ): ?array {
		self::$asked++;
		$uid = (int) ( $body['for']['uid'] ?? 0 );
		$ini = (string) ( $GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_user_initials'] ?? '' );
		return '' !== $ini ? array( 'uid' => $uid, 'name' => get_userdata( $uid )->display_name, 'initials' => $ini, 'paren' => '', 'how' => 'for' ) : null;
	}
	public static function billing_label(): string { return 'Billing Example'; }
	public static function set( bool $on ): void { update_option( 'zest_desk_catchup', $on ? 'on' : 'off' ); }
	public static function last(): array { return array( 'notes' => array() ); }
	public static function sign_in(): array { return array( 'state' => 'ok', 'expires_at' => time() + 3600, 'token' => 'never-shown' ); }
	public static function run_once(): array { return array( 'docs' => 1 ); }
	public static function plan_for( array $row, array $body ): array { return ( self::$plan )( $row, $body ); }
	public static function send_one( string $id ): array { return ( self::$send )( $id ); }
	public static function old_mark_add( string $id, string $fb_id, string $number, bool $emailed ): bool { self::$marks[] = array( $fb_id, $number, $emailed ); return true; }
	public static function dates_check_clear( array $seen, int $dropped ) { self::$seen = array( $seen, $dropped ); return 'busy' === $seen ? 'busy' : count( $seen ); }
}

/** Demo Mode: an administrator looking at the shared device's screens. */
final class ZDZ_Kiosk_Demo {
	public static $on = false;
	public static function is_active(): bool { return self::$on; }
}

require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';   // the platform's data permissions, as they ship
require __DIR__ . '/support/desk-core-doubles.php';

/* ── the cases ────────────────────────────────────────────────────────────── */

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want ) . "\n     got      " . json_encode( $got );
	}
}
function has( string $needle, string $hay, string $what, bool $want = true ): void { is_same( $want, false !== strpos( $hay, $needle ), $what . ' [' . $needle . ']' ); }

const ADMIN = 1;
const SALES = 2;
const OTHER = 3;

/** A new team, an empty store, the other parts as they are at first. */
function fresh(): array {
	ZEST_Desk_Old::$docs = array(
		'estimate:501' => array( 'kind' => 'estimate', 'fb_id' => '501', 'number' => '1001', 'status' => 'sent', 'as_of' => '2026-01-05T10:00:00Z', 'source' => 'copy', 'email' => 'morgan@example.com', 'customer' => array( 'name' => 'Morgan Example' ), 'amount_cents' => 30000, 'paid_cents' => 0, 'outstanding_cents' => 0 ),
		'invoice:601'  => array( 'kind' => 'invoice', 'fb_id' => '601', 'number' => '2001', 'status' => 'draft', 'as_of' => '2026-01-05T10:00:00Z', 'source' => 'copy', 'email' => 'morgan@example.com', 'customer' => array( 'name' => 'Morgan Example' ), 'amount_cents' => 30000, 'paid_cents' => 10000, 'outstanding_cents' => 20000 ),
	);
	ZEST_Desk_Old::$see     = array( ADMIN => true, SALES => true );
	ZEST_Desk_Old::$fb      = null;
	ZEST_Desk_Old::$unread  = false;
	ZEST_Desk_Old::$refuse  = array();
	ZEST_Desk_Old::$stamped = array();
	ZEST_Desk_Paper::$blocking = ZEST_Desk_Paper::$message = array();
	ZEST_Desk_Paper::$broken   = false;
	ZEST_Desk_Paper::$schedule = null;
	ZEST_Desk_Pdf::$answer     = array( 'ok' => true, 'pdf' => '%PDF-1.4 example' );
	ZEST_Desk_View::$expired   = false;
	ZEST_Desk_Catchup::$there  = true;
	ZEST_Desk_Catchup::$marks  = array();
	return zdz_test_deskcore_start( array( ADMIN => array( 'administrator', 'AA', 'Alex' ), SALES => array( 'zdz_sales', 'BB', 'Jordan' ), OTHER => array( 'zdz_operator', 'CC', 'Casey' ) ) );
}
function press( int $uid, string $action, array $post = array() ): ZDZ_Test_DeskCore_Reply { return zdz_test_deskcore_press( $uid, $action, $post ); }
function make( string $kind = 'estimate', array $over = array(), int $uid = SALES ): string {
	$r = press( $uid, 'save', $over + array( 'kind' => $kind, 'customer' => array( 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com' ), 'lines' => array( array( 'name' => 'Widget', 'qty' => '2', 'rate' => '100' ) ), 'from_old' => '' ) );
	is_same( true, $r->ok, 'a document is made: ' . $r->getMessage() );
	return (string) ( $r->data['id'] ?? '' );
}
function email( string $id, array $over = array(), int $uid = SALES ): ZDZ_Test_DeskCore_Reply { return press( $uid, 'email', $over + array( 'id' => $id, 'to' => 'morgan@example.com' ) ); }

/* 1. what an invoice's customer is told is paid and owed */

fresh();
$now  = time();
$iso  = static function ( int $t ): string { return gmdate( 'Y-m-d\TH:i:s\Z', $t ); };
$pay  = static function ( int $cents, array $over = array() ) use ( $iso, $now ): array { return $over + array( 'id' => 'p_' . $cents, 'amount_cents' => $cents, 'paid_on' => '2026-01-06', 'method' => 'check', 'void' => 0, 'fb_state' => 'done', 'fb_checked' => 0, 'fb_at' => $iso( $now - 600 ) ); };
$fb   = static function ( array $over = array() ) use ( $now ): array { return $over + array( 'total' => 20000, 'paid' => 5000, 'owed' => 15000, 'whole' => true, 'read_at' => $now - 60 ); };
$row  = array( 'id' => 'd_aaaaaaaaaaaaaaaaaaaa', 'kind' => 'invoice', 'number' => 'DESK-I-0105-R4HW', 'fb_state' => 'done', 'fb_id' => '601', 'fb_checked' => 0 );
$body = array( 'lines' => array( array( 'name' => 'Widget', 'qty' => '2', 'rate_cents' => 10000 ) ) );
$old  = array( 'old_fb' => array( 'kind' => 'invoice', 'id' => '601', 'number' => '2001', 'amount_cents' => 30000, 'paid_before_cents' => 10000, 'outstanding_cents' => 20000 ) );
$told = static function ( array $row, array $body, array $pays, ?array $copy, bool $unread = false ): array {
	ZEST_Desk_Old::$fb     = $copy;
	ZEST_Desk_Old::$unread = $unread;
	$b = ZEST_Desk::balance( $row, $body, $pays );
	return array( $b['state'], $b['why'] ?? '', $b['paid'], $b['due'], $b['other'] );
};
$one     = array( $pay( 5000 ) );
$differs = array( 'unsure', 'differs', 5000, 15000, 0 );
$cannot  = array( 'unsure', 'cannot', 5000, 15000, 0 );
foreach ( array(
	'a whole and recent copy that agrees'                    => array( array( 'fb', '', 5000, 15000, 0 ), $row, $body, $one, $fb() ),
	'more was paid there'                                    => array( array( 'fb', '', 7500, 12500, 2500 ), $row, $body, $one, $fb( array( 'paid' => 7500, 'owed' => 12500 ) ) ),
	'its own sums are one cent apart'                        => array( array( 'fb', '', 5000, 14999, 0 ), $row, $body, $one, $fb( array( 'owed' => 14999 ) ) ),
	'its own sums do not add up'                             => array( $differs, $row, $body, $one, $fb( array( 'owed' => 14998 ) ) ),
	'another total'                                          => array( $differs, $row, $body, $one, $fb( array( 'total' => 21000, 'owed' => 16000 ) ) ),
	'less was paid there than here'                          => array( $differs, $row, $body, $one, $fb( array( 'paid' => 4000, 'owed' => 16000 ) ) ),
	'a copy read before the payment got there'               => array( $differs, $row, $body, $one, $fb( array( 'read_at' => $now - 900 ) ) ),
	'a payment there with no time to compare'                => array( $differs, $row, $body, array( $pay( 5000, array( 'fb_at' => '' ) ) ), $fb() ),
	'a payment that is not there yet'                        => array( $differs, $row, $body, array( $pay( 5000, array( 'fb_state' => 'waiting', 'fb_at' => '' ) ) ), $fb() ),
	'no copy, or copies that disagree'                       => array( $differs, $row, $body, $one, null ),
	'a payment that may be there'                            => array( $cannot, $row, $body, array( $pay( 5000, array( 'fb_state' => 'check' ) ) ), $fb() ),
	'a payment that was looked at by hand'                   => array( $cannot, $row, $body, array( $pay( 5000, array( 'fb_state' => 'waiting', 'fb_checked' => 1 ) ) ), $fb() ),
	'a copy over three hours old'                            => array( $cannot, $row, $body, $one, $fb( array( 'read_at' => $now - 10900 ) ) ),
	'a copy from the future'                                 => array( $cannot, $row, $body, $one, $fb( array( 'read_at' => $now + 900 ) ) ),
	'only a part of the copy'                                => array( $cannot, $row, $body, $one, $fb( array( 'whole' => false ) ) ),
	'an invoice entered there by hand'                       => array( $cannot, array( 'fb_id' => 'manual' ) + $row, $body, $one, $fb() ),
	'an invoice that may be there'                           => array( $cannot, array( 'fb_state' => 'check', 'fb_id' => '' ) + $row, $body, $one, $fb() ),
	'only the desk has it'                                   => array( array( 'desk', '', 5000, 15000, 0 ), array( 'fb_state' => 'waiting', 'fb_id' => '' ) + $row, $body, $one, null ),
	'one of theirs, as it came'                              => array( array( 'desk', '', 10000, 20000, 0 ), array( 'number' => 'DESK-I-1301-R4HW' ) + $row, $old, array(), array( 'total' => 30000, 'paid' => 10000, 'owed' => 20000, 'whole' => false, 'read_at' => 1 ) ),
	'one of theirs, as it came, from a copy over a day old'  => array( array( 'unsure', 'cannot', 10000, 20000, 0 ), array( 'number' => 'DESK-I-1301-R4HW' ) + $row, $old, array(), array( 'total' => 30000, 'paid' => 10000, 'owed' => 20000, 'whole' => false, 'read_at' => 1, 'fresh' => false ) ),
	'one of theirs, as it came, paid on here'                => array( array( 'desk', '', 12500, 17500, 0 ), array( 'number' => 'DESK-I-1301-R4HW' ) + $row, $old, array( $pay( 2500, array( 'fb_state' => 'waiting', 'fb_at' => '' ) ) ), array( 'total' => 30000, 'paid' => 10000, 'owed' => 20000, 'whole' => true, 'read_at' => $now - 60 ) ),
	'one of theirs, paid on there since'                     => array( array( 'fb', '', 15000, 15000, 5000 ), array( 'number' => 'DESK-I-1301-R4HW' ) + $row, $old, array(), array( 'total' => 30000, 'paid' => 15000, 'owed' => 15000, 'whole' => true, 'read_at' => $now - 60 ) ),
	'one of theirs, with another total since'                => array( array( 'unsure', 'differs', 10000, 20000, 0 ), array( 'number' => 'DESK-I-1301-R4HW' ) + $row, $old, array(), array( 'total' => 31000, 'paid' => 10000, 'owed' => 21000, 'whole' => true, 'read_at' => $now - 60 ) ),
) as $what => $c ) {
	is_same( $c[0], $told( $c[1], $c[2], $c[3], $c[4] ), 'balance: ' . $what );
}
is_same( $cannot, $told( $row, $body, $one, $fb(), true ), 'balance: a copy that could not be read' );


/* 2. the customer's one link */

list( $store, $db, $mails ) = fresh();
$link_in = static function ( array $mail ): string { return preg_match( '#https://app\.example\.com/[^"\s]+#', $mail['html'], $m ) ? $m[0] : ''; };
$id      = make();
is_same( true, email( $id )->data['link'], 'link: the email has one' );
$first = $link_in( $mails->sent[0] );
is_same( true, ZEST_Desk::link_shape_ok( $first, 'estimate' ), 'link: to this site\'s own page' );
$asked = $store->last( 'doc.view' );
is_same( 64, strlen( $asked['view_hash'] ), 'link: the store is given the token\'s hash' );
is_same( hash( 'sha256', explode( '/', $first )[4] ), $asked['view_hash'], 'link: of this very token' );
has( explode( '/', $first )[4], json_encode( $store->calls ), 'link: never the token itself', false );
$store->docs[ $id ]['emailed_at'] = $iso( $now - 300 );
email( $id, array(), ADMIN );
is_same( $first, $link_in( $mails->sent[1] ), 'link: the same in every email' );
has( 'View and approve estimate', $mails->sent[1]['html'], 'link: its button' );

$store->docs[ $id ]['emailed_at'] = $iso( $now - 300 );
ZEST_Desk_View::$expired = true;
email( $id );
is_same( true, in_array( 'doc.unview', $store->ops(), true ), 'link: one that has run out is cleared first' );
is_same( true, '' !== $link_in( $mails->sent[2] ) && $first !== $link_in( $mails->sent[2] ), 'link: and a new one goes' );

list( $store, $db, $mails ) = fresh();
$id    = make();
$other = make();
email( $other );
$store->say['doc.view'] = array( 'doc' => array( 'view_sealed' => $store->tokens[ $other ] ) );
$r = email( $id );
is_same( array( true, false, '' ), array( $r->ok, $r->data['link'], $link_in( $mails->sent[1] ) ), 'link: another document\'s token is never used; the email still goes' );
$store->say['doc.view'] = 'view_taken';
$store->docs[ $id ]['emailed_at'] = '';
$store->calls = array();
is_same( false, email( $id )->data['link'], 'link: a token that is taken' );
is_same( 2, count( array_keys( $store->ops(), 'doc.view', true ) ), 'link: is drawn once more, then left' );
unset( $store->say['doc.view'] );
$GLOBALS['zdz_test_home'] = 'https://app.example.com/shop';
$store->docs[ $id ]['emailed_at'] = '';
is_same( true, email( $id )->data['link'], 'link: WordPress in a sub-folder has one too' );
$GLOBALS['zdz_test_home'] = 'http://app.example.com';
$store->docs[ $id ]['emailed_at'] = '';
is_same( false, email( $id )->data['link'], 'link: none from an address that cannot carry it' );

/* 3. what is held back, before anything is spent */

list( $store, $db, $mails ) = fresh();
$id    = make();
$over  = array( array( 'where' => 'notes', 'words' => '50% deposit', 'why' => 'over', 'sure' => true, 'fixable' => true, 'secret' => 'x' ) );
$spent = static function () use ( $db, $mails, $store ): array {
	return array( count( $mails->sent ), (int) $db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '_zest_%' AND option_value <> '0'" ), in_array( 'doc.emailed', $store->ops(), true ) );
};
ZEST_Desk_Paper::$blocking = $over;
$r = email( $id );
is_same( array( 'deposit_over', '1000.00', array( array( 'where' => 'notes', 'words' => '50% deposit', 'why' => 'over', 'sure' => true, 'fixable' => true ) ) ), array( $r->code(), $r->data['limit'], $r->data['findings'] ), 'held: a deposit over the limit' );
$p = press( SALES, 'pdf', array( 'id' => $id ) );
is_same( 'deposit_over', $p->code(), 'held: its PDF too' );
is_same( 0, strpos( $p->getMessage(), 'No PDF was made, for the reason Email gives: ' ), 'held: and says why' );
ZEST_Desk_Paper::$blocking = array();
ZEST_Desk_Paper::$broken   = true;
is_same( 'deposit_unread', email( $id )->code(), 'held: wording that cannot be checked' );
ZEST_Desk_Paper::$broken   = false;
ZEST_Desk_Paper::$message  = $over;
$r = email( $id, array( 'message' => 'Half now, please' ) );
is_same( array( 'deposit_over', 'message' ), array( $r->code(), $r->data['part'] ), 'held: the message asks for too much' );
ZEST_Desk_Paper::$message  = array();
ZEST_Desk_Paper::$schedule = array( 'schedule_missing', 'The payment schedule is not on it.' );
is_same( 'schedule_missing', email( $id )->code(), 'held: a schedule that should be there' );
$store->docs[ $id ]['approved_at'] = $iso( $now );
is_same( true, email( $id )->ok, 'held: never asked of one the customer approved' );
$mails->sent               = array();
ZEST_Desk_Paper::$schedule = null;

list( $store, $db, $mails ) = fresh();
$db->item( 'widget', array( 'display_name' => 'Widget [Color]' ), array( 'flat', array( 'price' => 10 ) ) );
press( SALES, 'prices' );
$id = make( 'estimate', array( 'lines' => array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => '10' ), array( 'name' => 'Widget [Color]', 'qty' => '1', 'rate' => '10' ) ) ) );
$r  = email( $id );
is_same( 'placeholder', $r->code(), 'held: a word of the price list to fill in' );
has( 'Line 2', $r->getMessage(), 'held: and which line' );
$mine = make( 'estimate', array( 'lines' => array( array( 'name' => 'Widget [as agreed]', 'qty' => '1', 'rate' => '10' ) ) ) );
is_same( true, email( $mine )->ok, 'held: a person\'s own square brackets are their own' );
$mails->sent = array();
$db->broken  = array( 'wp_' . ZDZ_Item_Engine::ITEMS_TABLE );
delete_option( ZEST_Desk::FILL_INS_SEEN );
$store->docs[ $mine ]['emailed_at'] = '';
$unread = email( $mine );
$db->broken = array();
is_same( 'placeholder', $unread->code(), 'held: a price list that cannot be read holds every one' );
is_same( 0, count( $mails->sent ), 'held: nothing went' );

/* 4. a document that began in the billing system */

list( $store, $db, $mails ) = fresh();
is_same( false, press( OTHER, 'old_list' )->data['allowed'], 'earlier: not for everyone' );
is_same( 'not_allowed', press( OTHER, 'old_get', array( 'kind' => 'estimate', 'fb_id' => '501' ) )->code(), 'earlier: nor one of them' );
$l = press( SALES, 'old_list', array( 'kind' => 'estimate' ) )->data;
is_same( array( array( 'emailed_count' => 1 ), null ), array_column( $l['rows'], 'desk' ), 'earlier: what the desk has of each; one only there is not asked for' );
is_same( 'no_copy', press( SALES, 'old_list', array( 'kind' => 'invoice' ) )->code(), 'earlier: no copy yet is said' );
is_same( 'short', press( SALES, 'old_list', array( 'q' => '%_' ) )->code(), 'earlier: signs alone find nothing' );
$g = press( SALES, 'old_get', array( 'kind' => 'invoice', 'fb_id' => '601' ) );
is_same( array( '2001', '300.00', '100.00', '200.00', true, true ), array( $g->data['old']['number'], $g->data['old']['total'], $g->data['old']['paid'], $g->data['old']['owed'], $g->data['old']['can_resend'], $g->data['old']['can_pay'] ), 'earlier: one of them, with its figures' );
is_same( array(), array_diff( array_unique( $store->ops() ), array( 'doc.find' ) ), 'earlier: looking brings nothing onto the desk' );

$again = static function ( int $uid ) use ( &$store ): array { return $store->opened( make( 'estimate', array( 'from_old' => '501' ), $uid ) )['from_old']; };
is_same( array( 'kind' => 'estimate', 'id' => '501' ), $again( SALES ), 'earlier: a new estimate from one of them says which' );
is_same( array( 'kind' => 'none' ), $again( OTHER ), 'earlier: naming one that is not theirs says nothing' );
$store->docs  = array();
$store->calls = array();

$link = static function ( array $post ): ZDZ_Test_DeskCore_Reply { return press( SALES, 'old_link', $post + array( 'kind' => 'estimate', 'fb_id' => '501', 'for' => 'send' ) ); };
foreach ( array( '' => 'no_email', 'not an address' => 'bad_email', 'a@example.com, b@example.com' => 'bad_email', '<a@example.com>' => 'bad_email' ) as $to => $code ) {
	is_same( $code, $link( array( 'to' => $to ) )->code(), 'linked: to "' . $to . '"' );
}
ZEST_Desk_Old::$refuse = array( 'send' => array( 'code' => 'declined', 'message' => 'The customer said no.' ), 'pay' => array( 'code' => 'stale', 'message' => 'Look again.' ) );
is_same( array( 'declined', 'The customer said no.' ), array( $link( array( 'to' => 'robin@example.com' ) )->code(), $link( array( 'to' => 'robin@example.com' ) )->getMessage() ), 'linked: one that may not be sent again' );
is_same( 'stale', $link( array( 'kind' => 'invoice', 'fb_id' => '601', 'for' => 'pay' ) )->code(), 'linked: nor paid on' );
ZEST_Desk_Old::$refuse = array();
is_same( array(), $store->docs, 'linked: nothing was made' );
$r   = $link( array( 'to' => 'robin@example.com' ) );
$lid = (string) $r->data['id'];
is_same( array( true, true, 'robin@example.com', '1001', true ), array( $r->ok, $r->data['made'], $r->data['to'], $r->data['doc']['number'], $r->data['doc']['linked'] ), 'linked: brought onto the desk under its own number' );
is_same( array( null, false, false, false ), array( $r->data['doc']['for'], $r->data['doc']['temporary'], $r->data['doc']['editable'], $r->data['doc']['can_void'] ), 'linked: it stays the billing system\'s' );
is_same( false, $link( array( 'to' => 'robin@example.com' ) )->data['made'], 'linked: once' );
is_same( false, press( OTHER, 'get', array( 'id' => $lid ) )->ok, 'linked: seeing every desk document is not enough' );
is_same( array(), press( OTHER, 'list' )->data['docs'], 'linked: nor in the list' );
ZEST_Desk_Old::$see[ OTHER ] = null;
is_same( 'read_failed', press( OTHER, 'get', array( 'id' => $lid ) )->code(), 'linked: what could not be checked is not "not found"' );
is_same( 1, press( OTHER, 'list' )->data['unchecked'], 'linked: and is counted in the list' );

is_same( 'no_email', email( $lid, array( 'to' => '' ) )->code(), 'linked: email asks where to' );
$r = email( $lid, array( 'to' => 'robin@example.com' ) );
is_same( array( true, 'robin@example.com' ), array( $r->ok, $mails->sent[0]['to'] ?? '' ), 'linked: it goes to the address typed' );
is_same( 'Estimate 1001 from Example Co', $mails->sent[0]['subject'], 'linked: under the number its customer knows' );
is_same( '501', ZEST_Desk_Old::$stamped[0][0] ?? '', 'linked: Estimates is told' );
is_same( true, abs( strtotime( ZEST_Desk_Old::$stamped[0][1] . ' UTC' ) - time() ) < 60, 'linked: when, in UTC' );
$kept = $GLOBALS['zdz_test_options'][ ZEST_Desk::OLD_SENT_TO ];
has( 'robin', json_encode( $kept ), 'linked: where it went is kept sealed', false );
is_same( array( 'to' => 'robin@example.com' ), ZEST_Docs_Gate::unseal( $kept[ $lid ] ), 'linked: and opens here' );
is_same( 'robin@example.com', press( SALES, 'old_get', array( 'kind' => 'estimate', 'fb_id' => '501' ) )->data['desk']['sent_to'], 'linked: for who may see it' );
ZEST_Desk_Old::$docs['estimate:601'] = array( 'fb_id' => '601', 'number' => '1101' ) + ZEST_Desk_Old::$docs['estimate:501'];
is_same( ZEST_Desk_Old::linked_numbers( 'estimate', '501' ), ZEST_Desk_Old::linked_numbers( 'estimate', '601' ), 'linked: two documents whose numbers here are the same' );
is_same( null, press( SALES, 'old_get', array( 'kind' => 'estimate', 'fb_id' => '601' ) )->data['desk'], 'linked: what the desk has of one is never shown as the other\'s' );
is_same( 'linked', press( ADMIN, 'void', array( 'id' => $lid ) )->code(), 'linked: never voided here' );
$store->docs[ $lid ]['emailed_at']                    = '';
ZEST_Desk_Old::$docs['estimate:501']['amount_cents'] = 31000;
is_same( 'changed_since', email( $lid, array( 'to' => 'robin@example.com' ) )->code(), 'linked: one changed there since is not sent as it was' );
ZEST_Desk_Old::$refuse['send'] = array( 'code' => 'accepted', 'message' => 'It was accepted.' );
is_same( 'accepted', email( $lid, array( 'to' => 'robin@example.com' ) )->code(), 'linked: nor one that is done with' );
is_same( 'changed_since', press( SALES, 'pdf', array( 'id' => $lid ) )->code(), 'linked: an accepted one may still be downloaded, when it is the same' );
ZEST_Desk_Old::$docs['estimate:501']['amount_cents'] = 30000;
is_same( true, press( SALES, 'pdf', array( 'id' => $lid ) )->ok, 'linked: and then it is' );

list( $store, $db, $mails ) = fresh();
$iid   = (string) press( SALES, 'old_link', array( 'kind' => 'invoice', 'fb_id' => '601', 'for' => 'pay' ) )->data['id'];
$paid  = static function ( string $amount, string $pay_id = 'p_aaaaaaaaaaaaaaaaaaaa' ) use ( $iid ): ZDZ_Test_DeskCore_Reply { return press( SALES, 'pay', array( 'id' => $iid, 'amount' => $amount, 'method' => 'cash', 'paid_on' => gmdate( 'Y-m-d' ), 'pay_id_new' => $pay_id ) ); };
$r     = $paid( '200.01' );
is_same( 'over', $r->code(), 'paid on: never more than is owed there' );
has( '$200.00', $r->getMessage(), 'paid on: and how much that is' );
$r = $paid( '150' );
is_same( array( true, '250.00', '50.00', '' ), array( $r->ok, $r->data['doc']['totals']['paid'], $r->data['doc']['totals']['due'], $r->data['doc']['pay_no'] ), 'paid on: what was paid there counts' );
is_same( array( array( '601', '2001', false ) ), ZEST_Desk_Catchup::$marks, 'paid on: a draft there is to be marked sent' );
is_same( 'over', $paid( '50.01', 'p_bbbbbbbbbbbbbbbbbbbb' )->code(), 'paid on: nor more than is left' );
is_same( true, $paid( '50', 'p_bbbbbbbbbbbbbbbbbbbb' )->ok, 'paid on: the rest' );
is_same( 'nothing_owed', $paid( '1', 'p_cccccccccccccccccccc' )->code(), 'paid on: then nothing is owed' );
ZEST_Desk_Old::$docs['invoice:601']['paid_cents'] = 15000;
is_same( 'changed_since', $paid( '1', 'p_cccccccccccccccccccc' )->code(), 'paid on: not when it was paid on there meanwhile' );
unset( ZEST_Desk_Old::$docs['invoice:601'] );
is_same( 'deleted', $paid( '1', 'p_cccccccccccccccccccc' )->code(), 'paid on: nor when it is gone' );

/* 5. the PDF */

list( $store, $db, $mails ) = fresh();
$id = make( 'invoice' );
$r  = press( SALES, 'pdf', array( 'id' => $id ) );
is_same( '%PDF-1.4 example', base64_decode( $r->data['pdf'] ), 'pdf: the file' );
is_same( 'Example-Co-Invoice-' . $store->docs[ $id ]['number'] . '.pdf', $r->data['filename'], 'pdf: its name' );
has( 'temporary', ZEST_Desk_Pdf::$sheet['small'], 'pdf: a number that will change says so' );
foreach ( array( 'letters' => '漢', 'long' => '20 pages', 'tall' => 'Print', 'error' => 'administrator' ) as $why => $says ) {
	ZEST_Desk_Pdf::$answer = array( 'ok' => false, 'why' => $why, 'char' => '漢' );
	$r = press( SALES, 'pdf', array( 'id' => $id ) );
	is_same( 'pdf_' . $why, $r->code(), 'pdf: refused, ' . $why );
	has( $says, $r->getMessage(), 'pdf: in words, ' . $why );
}
ZEST_Desk_Pdf::$answer = array( 'ok' => true, 'pdf' => '%PDF-1.4 example' );
$sheet     = ZEST_Desk::customer_doc( $store->docs[ $id ], $store->opened( $id ) );
$unchecked = new ReflectionProperty( 'ZEST_Desk', 'unchecked' );
$unchecked->setAccessible( true );
is_same( true, ZEST_Desk::customer_pdf( $sheet )['ok'], 'pdf: the customer\'s page asks the same way' );
$unchecked->setValue( null, true );
is_same( array( 'ok' => false, 'why' => 'error' ), ZEST_Desk::customer_pdf( $sheet ), 'pdf: none when a text could not be checked for codes' );
$unchecked->setValue( null, false );
is_same( 'pay_letters', press( ADMIN, 'admin_set', array( 'pay_lines' => array( array( 'label' => 'Card', 'text' => '漢' ) ) ) )->code(), 'pdf: "How to pay" holds nothing it cannot print' );

/* 6. the administrators' panel */

list( $store, $db, $mails ) = fresh();
$mine  = make( 'estimate', array(), SALES );
$lost  = make( 'estimate', array(), SALES );
$held  = array( 'fb_state' => 'check', 'fb_checked' => 1 );
$store->docs[ $mine ] = $held + array( 'fb_note' => 'unknown' ) + $store->docs[ $mine ];
$store->docs[ $lost ] = $held + array( 'fb_note' => 'no_salesperson: nobody' ) + $store->docs[ $lost ];
$unnamed              = $store->opened( $lost );
$unnamed['for']       = array( 'uid' => 0 );
$store->body[ $lost ] = ZEST_Docs_Gate::seal( $unnamed );
$store->say['fb.checklist']    = static function ( $a, $st ) use ( $mine, $lost ) { return array( 'docs' => array( $st->docs[ $mine ], $st->docs[ $lost ] ), 'pays' => array( array( 'id' => 'p_aaaaaaaaaaaaaaaaaaaa', 'doc_number' => 'DESK-I-0105-R4HW', 'amount_cents' => 1250, 'fb_note' => 'refused' ) ) ); };
$store->say['fb.accept_queue'] = array( 'items' => array( array( 'id' => $mine, 'number' => 'DESK-E-0105-R4HW', 'fb_note' => 'manual', 'fb_number' => '1001' ), array( 'id' => $lost, 'number' => 'DESK-E-0105-K7QN', 'fb_note' => 'refused' ), 'x' ) );
$a = press( ADMIN, 'admin' );
is_same( array( 'connected' => true, 'name' => 'Billing Example' ), $a->data['billing'], 'panel: the billing system by its own name' );
is_same( 'ok', $a->data['sign_in']['state'], 'panel: how its sign-in stands' );
has( 'never-shown', json_encode( $a->data ), 'panel: never a token', false );
is_same( array( array( 'BB', true, false ), array( null, true, true ), array( null, null, false ) ), array_map( static function ( $i ) { return array( $i['salesperson']['initials'] ?? null, $i['salesperson_known'] ?? null, $i['can_set_for'] ); }, $a->data['check'] ), 'panel: who each is credited to, and who can still be chosen' );
is_same( array( $lost, $mine ), array_column( array_values( array_map( static function ( $c ) { return $c[1]; }, array_filter( $store->calls, static function ( $c ) { return 'doc.get' === $c[0]; } ) ) ), 'id' ), 'panel: the ones held for want of a salesperson are opened first' );
is_same( array( true, false ), array_column( $a->data['accepts'], 'manual' ), 'panel: approvals it would not mark' );
has( 'by hand as 1001', $a->data['accepts'][0]['message'], 'panel: one entered by hand' );
$tick = 0;
ZEST_Desk::$clock = static function () use ( &$tick ) { return $tick += 5; };
$store->calls = array();
$a = press( ADMIN, 'admin' );
is_same( array( false, true ), array( $a->data['check'][0]['salesperson_known'], $a->data['check'][1]['salesperson_known'] ), 'panel: when time runs out, one not opened says so' );
ZEST_Desk::$clock = null;

$store->say['fb.queue']       = static function ( $a, $st ) use ( $mine, $lost ) { return array( 'docs' => array( array( 'doc' => $st->docs[ $mine ], 'body' => $st->body[ $mine ] ), array( 'doc' => $st->docs[ $lost ], 'body' => 's1:rubbish' ), array( 'doc' => array( 'id' => '' ), 'body' => '' ) ), 'pays' => array(), 'missing_body' => array() ); };
ZEST_Desk_Catchup::$plan      = static function ( $row, $body ) { return array( 'id' => $row['id'], 'problems' => array() ); };
$pv = press( ADMIN, 'admin_preview' )->data;
is_same( array( array( array(), array( 'cannot_unlock' ) ), false ), array( array_column( $pv['items'], 'problems' ), $pv['more'] ), 'preview: each planned, one that cannot be opened said' );
ZEST_Desk_Catchup::$plan = static function () { throw new RuntimeException( 'Morgan Example' ); };
is_same( array( 'plan_failed' ), press( ADMIN, 'admin_preview' )->data['items'][0]['problems'], 'preview: one that cannot be planned' );
$tick = 0;
ZEST_Desk::$clock      = static function () use ( &$tick ) { return $tick += 11; };
ZEST_Desk_Catchup::$plan = static function ( $row ) { return array( 'id' => $row['id'], 'problems' => array() ); };
$pv = press( ADMIN, 'admin_preview' )->data;
is_same( array( 1, true ), array( count( $pv['items'] ), $pv['more'] ), 'preview: it stops in good time and says there is more' );
ZEST_Desk::$clock      = null;
ZEST_Desk::$exec_limit = 5;
is_same( array( 0, true ), array( count( press( ADMIN, 'admin_preview' )->data['items'] ), true ), 'preview: nothing is begun when the request is about to end' );
ZEST_Desk::$exec_limit = null;

ZEST_Desk_Catchup::$send = static function ( $id ) { return array( 'ok' => true, 'number' => '1001', 'code' => '' ); };
is_same( array( true, '1001' ), array( press( ADMIN, 'admin_send_one', array( 'id' => $mine ) )->data['ok'], press( ADMIN, 'admin_send_one', array( 'id' => $mine ) )->data['number'] ), 'send one: what came of it' );
ZEST_Desk_Catchup::$send = static function () { throw new RuntimeException( 'morgan@example.com' ); };
$r = press( ADMIN, 'admin_send_one', array( 'id' => $mine ) );
is_same( array( true, false, 'error' ), array( $r->ok, $r->data['ok'], $r->data['code'] ), 'send one: when it breaks off, nothing is claimed' );
is_same( 'not_found', press( ADMIN, 'admin_send_one', array( 'id' => 'p_aaaaaaaaaaaaaaaaaaaa' ) )->code(), 'send one: a document only' );
is_same( array( 'docs' => 1 ), press( ADMIN, 'admin_run' )->data['ran'], 'run: once, now' );

$store->say['fb.done']  = array( 'ok' => true );
$store->say['fb.retry'] = array( 'ok' => true );
$done = static function ( array $post ) use ( $mine ): ZDZ_Test_DeskCore_Reply { return press( ADMIN, 'admin_done', $post + array( 'kind' => 'doc', 'id' => $mine ) ); };
is_same( 'no_number', $done( array() )->code(), 'done by hand: a document needs its number there' );
is_same( 'bad_number', $done( array( 'fb_number' => 'the blue one' ) )->code(), 'done by hand: a number, not a sentence' );
is_same( true, $done( array( 'fb_number' => ' #1001 ' ) )->ok, 'done by hand: done' );
is_same( array( 'kind' => 'doc', 'id' => $mine, 'fb_id' => 'manual', 'fb_number' => '1001' ), $store->last( 'fb.done' ), 'done by hand: what the store is told' );
is_same( true, $done( array( 'kind' => 'pay', 'id' => 'p_aaaaaaaaaaaaaaaaaaaa' ) )->ok, 'done by hand: a payment needs none' );
is_same( 'not_found', $done( array( 'kind' => 'pay', 'id' => $mine ) )->code(), 'done by hand: an id of the other kind' );
$lid = (string) press( SALES, 'old_link', array( 'kind' => 'estimate', 'fb_id' => '501', 'for' => 'send', 'to' => 'robin@example.com' ) )->data['id'];
$done( array( 'id' => $lid, 'fb_number' => '9999' ) );
is_same( array( 'kind' => 'doc', 'id' => $lid, 'fb_id' => '501', 'fb_client_id' => '77', 'fb_number' => '1001' ), $store->last( 'fb.done' ), 'done by hand: the billing system\'s own document keeps its own id and number' );
press( ADMIN, 'admin_retry', array( 'kind' => 'doc', 'id' => $mine ) );
is_same( array( 'kind' => 'doc', 'id' => $mine, 'by' => ADMIN ), $store->last( 'fb.retry' ), 'retry: back in the line' );

press( ADMIN, 'admin_set', array( 'catchup' => 'on', 'owing_sent' => 'on', 'schedule' => 'nonsense' ) );
is_same( array( 'on', 'on', 'off' ), array( get_option( 'zest_desk_catchup' ), get_option( 'zest_desk_owing_sent' ), get_option( 'zest_desk_schedule' ) ), 'switches: as asked, and off for anything else' );
$r = press( ADMIN, 'admin_set', array( 'dates_checked' => '1', 'dates_seen' => array( array( 'estimate:501', '2026-01-05T10:00:00Z' ), array( 'x:501', '2026-01-05T10:00:00Z' ), array( 'invoice:601', 'yesterday' ), 'x', array( 'estimate:1' ) ), 'dates_dropped_seen' => '3x' ) );
is_same( array( array( 'estimate:501' => '2026-01-05T10:00:00Z' ), 3 ), ZEST_Desk_Catchup::$seen, 'dates: only what the screen can have shown' );
is_same( array( 1, 1 ), array( $r->data['dates_gone'], $r->data['dates_sent'] ), 'dates: how many went' );

ZEST_Desk_Catchup::$there = false;
is_same( 'no_billing', press( ADMIN, 'admin_run' )->code(), 'disconnected: nothing about sending' );
is_same( false, press( ADMIN, 'admin' )->data['catchup_on'], 'disconnected: and the panel says so' );

/* 7. "see other people's data", the platform's data permission: without it an administrator or the office sees their own */

list( $store, $db, $mails ) = fresh();
$id     = make();
$listed = static function ( int $uid ): array { return array_column( press( $uid, 'list' )->data['docs'], 'id' ); };
is_same( array( array( $id ), true ), array( $listed( OTHER ), press( OTHER, 'get', array( 'id' => $id ) )->ok ), 'data: the office sees every document' );
$GLOBALS['zdz_test_user_meta'][ OTHER ]['zdz_data_permissions'] = array( 'view_others_data' => 'deny' );
is_same( array( array(), false, false ), array( $listed( OTHER ), press( OTHER, 'get', array( 'id' => $id ) )->ok, press( OTHER, 'boot' )->data['me']['sees_all'] ), 'data: not without the permission' );
$own = make( 'estimate', array(), OTHER );
is_same( array( $own ), $listed( OTHER ), 'data: then what they made' );

/* 8. Demo Mode shows the shared device's screens, so the desk is closed there too */

ZDZ_Kiosk_Demo::$on = true;
is_same( array( false, 403 ), array( ZEST_Desk::may_use( ADMIN ), press( ADMIN, 'boot' )->status ), 'demo: closed' );
ZDZ_Kiosk_Demo::$on = false;
is_same( true, press( ADMIN, 'boot' )->ok, 'demo: and open again after it' );

/* 9. whose a document is: the billing system's own sender says, but where nobody has a salesperson code it is the maker's, by name */

list( $store, $db, $mails ) = fresh();
$whose = static function ( string $id ): ?array { return press( SALES, 'get', array( 'id' => $id ) )->data['doc']['salesperson']; };
$id    = make();
ZEST_Desk_Catchup::$asked = 0;
is_same( array( array( 'uid' => SALES, 'name' => 'Jordan', 'initials' => 'BB', 'how' => 'for' ), 1 ), array( $whose( $id ), ZEST_Desk_Catchup::$asked ), 'whose: with codes, its sender is asked' );
foreach ( array( ADMIN, SALES, OTHER ) as $uid ) {
	unset( $GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_user_initials'] );
}
$id    = make();
$maker = array( 'uid' => SALES, 'name' => 'Jordan', 'initials' => '', 'how' => 'maker' );
$held  = array( 'fb_state' => 'check', 'fb_note' => 'no_salesperson: nobody' ) + $store->docs[ $id ];
$store->say['fb.checklist'] = array( 'docs' => array( $held ), 'pays' => array() );
$store->say['fb.queue']     = array( 'docs' => array( array( 'doc' => $held, 'body' => $store->body[ $id ] ) ), 'pays' => array(), 'missing_body' => array() );
ZEST_Desk_Catchup::$plan    = static function ( $row ) { return array( 'id' => $row['id'], 'problems' => array() ); };
ZEST_Desk_Catchup::$asked   = 0;
is_same( $maker, $whose( $id ), 'whose: without codes, its maker\'s' );
$panel = press( ADMIN, 'admin' )->data['check'][0];
is_same( array( $maker, true, false ), array( $panel['salesperson'], $panel['salesperson_known'], $panel['can_set_for'] ), 'whose: the panel says so and offers nobody' );
is_same( array( false ), array_column( press( ADMIN, 'admin_preview' )->data['items'], 'can_set_for' ), 'whose: nor does the preview' );
is_same( 0, ZEST_Desk_Catchup::$asked, 'whose: and no code is asked for' );

/* 10. the log: numbers, ids and codes, never a person, an address, a token or a sealed text */

$log = (string) file_get_contents( $zdz_log );
unlink( $zdz_log );
if ( in_array( '--show-log', $argv, true ) ) {
	echo $log;
}
is_same( true, strlen( $log ) > 200, 'log: it was written to' );
foreach ( array( 'Morgan', 'morgan', 'robin', '@example', 'token-', 's1:', 'example-secret', 'Widget', '555-' ) as $never ) {
	has( $never, $log, 'log: never holds this', false );
}

if ( $failed ) {
	echo implode( "\n", $failed ), "\n", count( $failed ), ' of ', $checks, " checks failed\n";
	exit( 1 );
}
echo $checks, " checks passed\n";
