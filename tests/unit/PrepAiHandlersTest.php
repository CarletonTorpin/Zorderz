<?php
/**
 * What the page is answered when a job's notes, or a remake's pasted text, are read by the Ai, and by whom it may be asked.
 *
 *   - the office gets the rows, and the lines the Ai was not shown, with why; anyone else gets the rows, and is told only
 *     that there is something to ask the office;
 *   - a read that gave nothing says its real reason, never the service's own words;
 *   - the test button is an administrator's, a remake's paste a manager's.
 *
 * The handlers are the shipping ones; only the gateway's answers are a test's.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-reader-doubles.php';

final class PrepAiHandlersTest extends ZPrepAi_Case {

	const OFFICE = 1;
	const CUTTER = 2;

	const NOTE = "=== ZDZ Measurements - FULL MEASUREMENTS ===\nCustomer: Alex Example\nAddress: 1450 Example Avenue, Springfield, NY 10001\n\n"
		. "-- LINE ITEMS (with measurements) --\n1. Bench bookcase [12\" x 24\"] × 2 @ $40.00 = $80.00\n2. Wall bookcase [10\" x 8\"] × 4\n";

	/** @var ZPrepAi_Gateway */
	private $gw;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['zdz_test_options']['zprep_settings']['ai_model'] = 'example-gateway-1';
		$GLOBALS['zdz_test_user_roles'] = array( self::OFFICE => array( 'administrator' ), self::CUTTER => array( 'zdz_tech' ) );
		$GLOBALS['zdz_test_user_caps']  = array( self::OFFICE => array( 'manage_options' ) );
		$GLOBALS['zdz_test_user_meta']  = array( self::CUTTER => array( 'zdz_allowed_apps' => array( ZPREP_APP_ID ) ) );
		$this->gw          = new ZPrepAi_Gateway();
		$gw                = $this->gw;
		ZPREP_AI::$gateway = static function () use ( $gw ) { return $gw; };
	}

	/** Run one request as one person; what it sent: [ ok, status, data ]. */
	private function ask( string $handler, int $uid, array $post = array() ): array {
		if ( ! zprepio_doubles_are_live( 'wp_send_json_error', 'wp_send_json_success', 'check_ajax_referer' ) ) {
			$this->markTestSkipped( 'another test file defined the JSON reply functions first' );
		}
		$GLOBALS['zdz_test_current_user'] = $uid;
		$_POST                            = array_map( static function ( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; }, array_merge( array( 'nonce' => 'good' ), $post ) );   // as WordPress hands a request over
		$level                            = ob_get_level();
		$sent                             = array( null, 0, 'the handler sent nothing' );
		try {
			call_user_func( array( 'ZPREP_Dashboard', $handler ) );
		} catch ( ZPrepIo_Stop $stop ) {
			$sent = array( $stop->ok, $stop->status, $stop->data );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			while ( ob_get_level() < $level ) {
				ob_start();   // the request guard empties the buffers it finds
			}
			$_POST = array();
		}
		return $sent;
	}

	private static function rows(): callable {
		return static function ( $user ): array {
			$name = preg_match( '/Customer: (⟦[ce]:[A-Za-z0-9_\-]+⟧|\[private \d+\])/u', $user, $m ) ? $m[1] : '';
			return array( 'text' => ZPREP_Parser::SENTINEL . "\n" . json_encode( array(
				'customer'     => array( 'name' => $name ),
				'measurements' => array( array( 'kind' => 'bench', 'qty' => 2, 'width_in' => 12, 'height_in' => 24, 'color' => 'BLACK' ), array( 'kind' => 'wall', 'qty' => 4, 'width_in' => 10, 'height_in' => 8, 'color' => 'mauve' ) ),
			), JSON_UNESCAPED_UNICODE ), 'seconds' => 3.0 );
		};
	}

	private function notes( array $more = array() ): array {
		return array(
			'customer' => (string) json_encode( array( 'name' => 'Alex Example', 'estimate_number' => '1001' ) ),
			'notes'    => (string) json_encode( array_merge( array( self::NOTE ), $more ) ),
			'lead_id'  => 77,
		);
	}

	public function test_the_office_reads_a_job(): void {
		$this->gw->script = array( self::rows() );
		list( $ok, , $d ) = $this->ask( 'ajax_parse_measurements', self::OFFICE, $this->notes( array( "Avery said add 2 bench 12 x 24\nSpoke to Alex, all black" ) ) );
		$this->assertTrue( $ok );
		$this->assertSame( array( 2, 4 ), array_column( $d['parsed']['measurements'], 'qty' ) );
		$this->assertSame( 'Alex Example', $d['parsed']['customer']['name'], 'the name comes back for the person at the screen' );
		$this->assertTrue( $d['applied_adjustments'] );
		$this->assertSame( array( 'gateway', 'example-gateway-1', false, 1 ), array( $d['ai']['via'], $d['ai']['model'], $d['ai']['backup'], $d['ai']['withheld'] ) );
		$this->assertStringContainsString( 'Avery said add 2 bench 12 x 24', $d['ai']['check'] );
		$this->assertSame( array( '“Avery” is not a word Prep knows' ), $d['ai']['held'] );
		$this->assertArrayNotHasKey( 'ask_office', $d['ai'] );

		// what left the site: every size, and nobody
		$u = $this->gw->calls[0]['user'];
		$this->assertStringContainsString( '1. Bench bookcase [12" x 24"] × 2', $u );
		$this->assertStringContainsString( "\n2. Wall bookcase [10\" x 8\"] × 4\n", $u );
		$this->assertStringContainsString( ', all black', $u );
		$this->assertSame( array(), self::leaks( $u . $this->gw->calls[0]['system'], array( 'Alex', '1450', 'Springfield', '10001', 'Avery', '$40', '$80', '40.00' ) ) );
	}

	public function test_a_cutter_reads_the_same_job(): void {
		$this->gw->script = array( self::rows(), self::rows(), self::rows() );
		$post             = $this->notes( array( 'Avery said add 2 bench 12 x 24' ) );
		list( $ok, , $d ) = $this->ask( 'ajax_parse_measurements', self::CUTTER, $post );
		$this->assertTrue( $ok );
		$this->assertCount( 2, $d['parsed']['measurements'] );
		$this->assertArrayNotHasKey( 'check', $d['ai'] );
		$this->assertArrayNotHasKey( 'held', $d['ai'] );
		$this->assertStringContainsString( 'Ask the office', $d['ai']['ask_office'] );
		$this->assertStringNotContainsString( 'Avery', (string) json_encode( $d['ai'] ) );
		$this->ask( 'ajax_parse_measurements', self::CUTTER, $this->notes() );
		$this->assertSame( '', ZPREP_AI::for_page()['ask_office'], 'nothing was held: nothing is asked' );
	}

	public function test_a_failed_read_says_why(): void {
		$this->gw->script = array( array( 'kind' => 'key' ) );
		list( $ok, , $d ) = $this->ask( 'ajax_parse_measurements', self::OFFICE, $this->notes() );
		$this->assertFalse( $ok );
		$this->assertSame( 'The Ai could not read the notes: it refused the site’s key. An administrator can check Zorderz → Credentials. Tap Reload to try again.', $d['message'] );

		$this->gw->script = array( array( 'kind' => 'busy' ) );
		list( $ok, , $d ) = $this->ask( 'ajax_remake_parse', self::OFFICE, array( 'text' => '2 bench 12 x 24' ) );
		$this->assertFalse( $ok );
		$this->assertSame( 'The Ai could not read the cut list: it is busy right now. Try again, or add the pieces by hand below.', $d['message'] );
	}

	public function test_with_nobody_set_up_nothing_is_asked(): void {
		ZPREP_AI::$gateway = null;
		$this->assertFalse( ZPREP_AI::ready() );
		list( $ok, , $d ) = $this->ask( 'ajax_parse_measurements', self::OFFICE, $this->notes() );
		$this->assertSame( array( false, 'The Ai service is not configured.' ), array( $ok, $d['message'] ) );
		list( $ok, , $d ) = $this->ask( 'ajax_remake_parse', self::OFFICE, array( 'text' => '2 bench 12 x 24' ) );
		$this->assertSame( array( false, 'The Ai reader is not set up. Add the rows by hand below.' ), array( $ok, $d['message'] ) );
		$this->assertSame( array(), $this->gw->calls );
	}

	public function test_a_pasted_cut_list(): void {
		$this->gw->script = array( self::rows() );
		list( $ok, , $d ) = $this->ask( 'ajax_remake_parse', self::OFFICE, array( 'text' => "Estimate #1001\nRemake for Jordan Sample\n2 bench 12 x 24 black\n4 wall 10 x 8\nbenchh 9 x 9\n" ) );
		$this->assertTrue( $ok );
		$this->assertSame( array( 6, array( 'type' => 'est', 'num' => '1001' ) ), array( $d['count'], $d['parent'] ) );
		$this->assertSame( array( 'black', '' ), array_column( $d['pieces'], 'color' ), 'a colour there is no roll of is left for the person' );
		$this->assertStringContainsString( 'benchh 9 x 9', $d['ai']['check'] );
		$this->assertSame( array(), self::leaks( $this->gw->calls[0]['user'], array( 'Jordan', 'Sample', '1001' ) ) );
		$this->assertStringContainsString( '2 bench 12 x 24 black', $this->gw->calls[0]['user'] );
	}

	public function test_a_paste_with_no_pieces_says_what_was_not_read(): void {
		$this->gw->script = array( ZPREP_Parser::SENTINEL . "\n{\"measurements\":[]}" );
		list( $ok, , $d ) = $this->ask( 'ajax_remake_parse', self::OFFICE, array( 'text' => "gizmo 12 x 24\n" ) );
		$this->assertFalse( $ok );
		$this->assertStringStartsWith( 'No pieces were found in that text. Add them by hand below. The Ai was not shown all of 1 line', $d['message'] );
		$this->assertStringContainsString( 'gizmo 12 x 24', $d['message'] );
	}

	/** A row whose words were covered: its size and count are the Ai's, its name and kind come from the note itself. */
	public function test_a_row_whose_words_stayed_here(): void {
		$note             = "=== ZDZ Measurements - FULL MEASUREMENTS ===\n-- LINE ITEMS (with measurements) --\n1. Under-seat gizmo - Sheet, cut to length [14\" x 36\"] × 5\n2. Avery's gizmo [12\" x 24\"] × 2\n";
		$this->gw->script = array( static function ( $user ) {
			preg_match_all( '/^\d\. (\[private \d+\]) \[(\d+)" x (\d+)"\] × (\d+)$/m', $user, $m, PREG_SET_ORDER );
			return ZPREP_Parser::SENTINEL . "\n" . json_encode( array( 'measurements' => array_map( static function ( $r ) {
				return array( 'kind' => $r[1], 'qty' => (int) $r[4], 'width_in' => (int) $r[2], 'height_in' => (int) $r[3], 'source_line' => $r[0] );
			}, $m ) ), JSON_UNESCAPED_UNICODE );
		} );
		list( $ok, , $d ) = $this->ask( 'ajax_parse_measurements', self::OFFICE, array( 'notes' => (string) json_encode( array( $note ) ) ) + $this->notes() );
		$this->assertTrue( $ok );
		$rows = $d['parsed']['measurements'];
		$this->assertSame( array( array( 5, 14, 36 ), array( 2, 12, 24 ) ), array_map( static function ( $r ) { return array( $r['qty'], $r['width_in'], $r['height_in'] ); }, $rows ) );
		$this->assertSame( 'under-seat_gizmo', $rows[0]['kind'] );
		$this->assertSame( '1. Under-seat gizmo - Sheet, cut to length [14" x 36"] × 5', $rows[0]['source_line'] );
		$this->assertSame( 2, $d['ai']['withheld'] );
		$this->assertStringContainsString( "2. Avery's gizmo", $d['ai']['check'] );
		$this->assertStringNotContainsString( 'izmo', $this->gw->calls[0]['user'] );
	}

	public function test_who_may_ask(): void {
		list( $ok, $status, $d ) = $this->ask( 'ajax_remake_parse', self::CUTTER, array( 'text' => '2 bench 12 x 24' ) );
		$this->assertSame( array( false, 403, 'Only a manager can do that.' ), array( $ok, $status, $d['message'] ) );
		list( $ok, $status ) = $this->ask( 'ajax_test_ai', self::CUTTER );
		$this->assertSame( array( false, 403 ), array( $ok, $status ) );
		foreach ( array( 'ajax_parse_measurements', 'ajax_remake_parse', 'ajax_test_ai' ) as $h ) {
			list( $ok, $status ) = $this->ask( $h, self::OFFICE, array( 'nonce' => 'bad' ) );
			$this->assertFalse( $ok, $h );
			list( $ok, $status ) = $this->ask( $h, 9 );
			$this->assertSame( array( false, 403 ), array( $ok, $status ), $h . ': an account without Prep' );
		}
		$this->assertSame( array(), $this->gw->calls, 'nobody was asked anything' );

		$this->gw->script = array( 'PONG' );
		list( $ok, , $d ) = $this->ask( 'ajax_test_ai', self::OFFICE );
		$this->assertTrue( $ok );
		$this->assertTrue( $d['result']['ok'] );
		$this->assertStringContainsString( 'The model gateway (example-gateway-1) answered', $d['result']['message'] );
	}
}
