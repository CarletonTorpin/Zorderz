<?php
/**
 * Media's door to the hub's photo reader (ZCH_See, the filter zdz_see_read): null, WP_Error and an answer mean three
 * different things to Media, the reading is held to a closed form, and the look at the business's own products is checked
 * by its shape and can never spoil a reading.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';

final class ChartsReaderDoorTest extends TestCase {

	const WORDS = array( 'Example Co', 'Example Lamps' );
	const FORM  = array( 'what' => 'yard_sign', 'standing' => 'in_the_ground', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'neither' );
	const PLAIN = array( 'what' => 'none_of_these', 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'neither' );
	const READ  = array( 'form' => self::FORM, 'words_found' => array( 'Example Co' ), 'reader_ver' => 'r1+form', 'model' => 'maker/local-9b', 'ms' => 1840 );
	const LOOK  = array( 'main_kind' => 'bench', 'kinds_seen' => array( 'bench', 'table' ), 'count' => 2, 'state' => 'fitted', 'colour' => 'not_sure' );

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;
	private $b64;

	protected function setUp(): void {
		$this->b64 = base64_encode( "\xff\xd8\xff\xe0" . str_repeat( "\0", 300 ) );
		$this->hub( self::READ );
	}
	protected function tearDown(): void { zdz_test_doors_stop(); }

	/** A hub that reads photos; $product: what its health answer says of the product look (null: nothing). */
	private function hub( $data, ?string $product = 'on' ): void {
		$row       = array( 'mode' => 'on', 'vision' => 'ready' ) + ( null === $product ? array() : array( 'product' => $product ) );
		$this->hub = new ZDZ_Test_Doors_Hub( is_string( $data ) && '' !== $data ? zdz_test_doors_error( $data ) : array( 'ok' => true, 'data' => $data ), array( 'see' => $row ) );
		zdz_test_doors_start( $this->hub );
	}
	private function req( array $more = array() ): array { return $more + array( 'image_b64' => $this->b64, 'mime' => 'image/jpeg', 'words' => self::WORDS, 'kinds' => array( 'sign', 'trailer' ) ); }
	private function read( $req = null ) { return ZCH_See::read( null, null === $req ? $this->req() : $req ); }
	private function look( array $answer = array(), ?string $product = 'on' ) {
		$this->hub( $answer + array( 'form' => self::PLAIN, 'words_found' => array(), 'product' => self::LOOK, 'product_why' => 'read', 'product_ver' => 'p1+768' ) + self::READ, $product );
		return $this->read( $this->req( array( 'kinds' => array( 'sign', 'product' ) ) ) );
	}
	private function said( $x ): string { return $x instanceof WP_Error ? $x->get_error_code() : ( null === $x ? 'null' : 'read' ); }

	/* ── what is sent ──────────────────────────────────────────────────────────────────────────────── */

	public function test_one_photo_its_words_and_its_uses_are_sent_under_media_s_own_name(): void {
		$this->assertSame( self::READ, $this->read() );
		$call = $this->hub->calls[0];
		$this->assertSame( array( 'see_read', 'wp_see', 20 ), array( $call['op'], $call['user'], $call['timeout'] ) );
		$this->assertSame( array( 'image', 'words', 'kinds', 'seconds', 'access' ), array_keys( $call['body'] ) );
		$this->assertSame( array( 'data:image/jpeg;base64,' . $this->b64, self::WORDS, array( 'sign', 'trailer' ), 15 ), array( $call['body']['image'], $call['body']['words'], $call['body']['kinds'], $call['body']['seconds'] ) );
		$this->assertSame( ZCH_See::block(), $call['body']['access'] );
		$this->read();
		$this->assertCount( 1, $this->hub->asked, 'the hub\'s yes is kept' );
		foreach ( array( 'yard_sign', 'Example Co', substr( $this->b64, 10, 30 ) ) as $secret ) {
			$this->assertStringNotContainsString( $secret, zdz_test_doors_audit() );
		}
	}

	public function test_what_is_not_a_photo_spends_a_try_and_is_not_sent(): void {
		foreach ( array(
			$this->req( array( 'image_b64' => '' ) ), $this->req( array( 'image_b64' => '@@@@' . $this->b64 ) ), $this->req( array( 'image_b64' => base64_encode( "\x89PNG\r\n\x1a\n" . str_repeat( "\0", 50 ) ) ) ),
			$this->req( array( 'mime' => 'image/png' ) ), $this->req( array( 'words' => 'Example Co' ) ), $this->req( array( 'words' => array( str_repeat( 'x', 41 ) ) ) ), $this->req( array( 'words' => array_fill( 0, 21, 'x' ) ) ),
			$this->req( array( 'words' => array( "Example\x07" ) ) ), $this->req( array( 'kinds' => array( 'lawn' ) ) ), $this->req( array( 'kinds' => array( array( 'sign' ) ) ) ), 'a photo',
		) as $i => $bad ) {
			$this->assertSame( 'zch_see_bad', $this->said( $this->read( $bad ) ), 'case ' . $i );
		}
		$this->assertSame( 'zch_see_too_big', $this->said( $this->read( $this->req( array( 'image_b64' => str_repeat( 'A', ZCH_See::MAX_B64 + 4 ) ) ) ) ) );
		$this->assertSame( 0, $this->hub->spoken() );
		$this->assertSame( 'theirs', ZCH_See::read( 'theirs', $this->req() ) );
		zdz_test_doors_start( false );
		$this->assertNull( $this->read(), 'no hub connected here: the photo waits' );
	}

	public function test_the_words_are_sent_once_each_and_none_are_added(): void {
		$this->read( $this->req( array( 'words' => array( ' Example   Co ', 'Example Co' ) ) ) );
		$this->assertSame( array( 'Example Co' ), $this->hub->calls[0]['body']['words'] );
		$req = $this->req();
		unset( $req['words'] );
		$this->hub->answer['data']['words_found'] = array();
		$this->assertSame( array(), $this->read( $req )['words_found'] );
		$this->assertSame( array(), $this->hub->calls[1]['body']['words'], 'a site that names no business has no sign of its own' );
	}

	/* ── what comes back ───────────────────────────────────────────────────────────────────────────── */

	public function test_the_reading_is_held_to_the_closed_form(): void {
		$this->hub( array( 'lines' => array( 'JORDAN 555-0100' ), 'form' => self::FORM + array( 'note' => 'at Jordan\'s' ) ) + self::READ );
		$this->assertSame( self::READ, $this->read(), 'keys that are not on the form are left behind' );
		$this->hub( array( 'words_found' => array( 'example  co', 'EXAMPLE CO' ), 'reader_ver' => 'r1 <b>', 'ms' => 9999999 ) + self::READ );
		$r = $this->read();
		$this->assertSame( array( array( 'Example Co' ), 'r1b', 600000 ), array( $r['words_found'], $r['reader_ver'], $r['ms'] ) );
		foreach ( array(
			array( 'form' => array( 'what' => 'lawn' ) + self::FORM ), array( 'form' => array_diff_key( self::FORM, array( 'which_trailer' => 1 ) ) ), array( 'form' => 'yard_sign' ), array( 'words_found' => array( 'Another Co' ) ),
			array( 'words_found' => 'Example Co' ), array( 'ms' => 'soon' ), array( 'form' => array( 'which_trailer' => 'The big one' ) + self::FORM ), array( 'form' => array( 'which_trailer' => str_repeat( 'a', 25 ) ) + self::FORM ),
		) as $i => $bad ) {
			$this->hub( $bad + self::READ );
			$this->assertSame( 'zch_see_shape', $this->said( $this->read() ), 'case ' . $i );
			$this->assertArrayHasKey( 'zch_see_fail', $GLOBALS['zdz_test_options'], 'a hub that answers off the form is left alone for a while' );
		}
	}

	public function test_the_trailer_is_named_by_the_business_s_own_key(): void {
		foreach ( array( 'big_blue', 'neither', 'not_sure', 'a' ) as $key ) {
			$this->hub( array( 'form' => array( 'what' => 'trailer', 'which_trailer' => $key ) + self::FORM ) + self::READ );
			$this->assertSame( $key, $this->read()['form']['which_trailer'] );
		}
	}

	/* ── null, an error, and rests ─────────────────────────────────────────────────────────────────── */

	public function test_the_hub_s_own_trouble_never_costs_a_photo_its_tries(): void {
		foreach ( array( 'hub_unavailable', 'see_unavailable' ) as $code ) {
			$this->hub( $code );
			$this->assertNull( $this->read() );
			$this->assertSame( array( 'zch_see_fail' ), array_keys( $GLOBALS['zdz_test_options'] ), $code . ': five minutes, and its yes forgotten' );
			$n = $this->hub->spoken();
			$this->assertNull( $this->read() );
			$this->assertSame( $n, $this->hub->spoken() );
		}
		foreach ( array( 'bad_request', 'forbidden', 'see_off', 'see_not_ready', 'see_time' ) as $code ) {
			$this->hub( $code );
			$this->assertNull( $this->read() );
			$this->assertSame( array( 'zch_see_off' ), array_keys( $GLOBALS['zdz_test_options'] ), $code . ': an hour' );
		}
		foreach ( array( 'see_busy', 'rate_limited' ) as $code ) {
			$this->hub( $code );
			$this->assertNull( $this->read() );
			$this->assertSame( array( 'zch_see_look', 'zch_see_ready' ), array_keys( $GLOBALS['zdz_test_options'] ), $code . ': no rest' );
		}
	}

	public function test_a_photo_that_cannot_be_read_spends_one_try(): void {
		foreach ( array( 'see_bad', 'see_too_big', 'see_model', 'see_vision' ) as $code ) {
			$this->hub( $code );
			$this->assertSame( 'zch_see_' . $code, $this->said( $this->read() ) );
			$this->assertArrayNotHasKey( 'zch_see_fail', $GLOBALS['zdz_test_options'] );
		}
		foreach ( array( 'internal', 'payload_too_large', 'something_new' ) as $code ) {
			$this->hub( $code );
			$this->assertSame( 'zch_see_' . $code, $this->said( $this->read() ), 'one try, so one photo can never hold the queue' );
			$this->assertNull( $this->read(), '... and the hub rests, so its fault cannot run through every photo' );
			$this->assertCount( 1, $this->hub->calls );
		}
	}

	public function test_a_hub_that_cannot_read_is_never_sent_a_photo(): void {
		foreach ( array( array( 'mode' => 'off', 'vision' => 'ready' ), array( 'mode' => 'on', 'vision' => 'missing' ), array( 'mode' => 'on', 'vision' => 'stale' ), null ) as $row ) {
			$this->hub->health = array( 'ok' => true, 'data' => null === $row ? array() : array( 'see' => $row ) );
			$GLOBALS['zdz_test_options'] = array();
			$this->assertNull( $this->read() );
			$this->assertArrayHasKey( 'zch_see_off', $GLOBALS['zdz_test_options'] );
		}
		$this->assertCount( 0, $this->hub->calls );
	}

	public function test_nothing_is_sent_while_an_account_in_privacy_view_is_signed_in(): void {
		$GLOBALS['zdz_test_current_user'] = 3;
		$this->assertNull( $this->read() );
		$this->assertSame( 0, $this->hub->spoken() );
	}

	/* ── the look at the business's own products ───────────────────────────────────────────────────── */

	public function test_the_product_look_comes_back_beside_the_reading(): void {
		$this->assertContains( 'product', ZCH_See::KINDS );
		$r = $this->look();
		$this->assertSame( array( self::LOOK, 'read', 'p1+768' ), array( $r['product'], $r['product_why'], $r['product_ver'] ) );
		$this->assertSame( array( 'sign', 'product' ), $this->hub->calls[0]['body']['kinds'] );
		$this->assertSame( array( 'image', 'words', 'kinds', 'seconds', 'access' ), array_keys( $this->hub->calls[0]['body'] ), 'the lists are the hub\'s own to know' );
		$this->assertStringNotContainsString( 'bench', zdz_test_doors_audit() );
		foreach ( array( 'look1+768+1a2b3c4d+ex4+m3f9a1c+u2+s10x20', 'look1+768+1a2b3c4d+s30.5x60cm', 'look9+a.part/nobody:knows+s10x20' ) as $ver ) {
			$this->assertSame( $ver, $this->look( array( 'product_ver' => $ver ) )['product_ver'], 'how it was read, and the size it measured, go on as they are' );
		}
		$this->hub( self::READ + array( 'product' => self::LOOK, 'product_why' => 'read' ) );
		$this->assertSame( self::READ, $this->read(), 'not asked: none of its three fields' );
	}

	public function test_a_look_off_its_shape_is_dropped_and_the_reading_kept(): void {
		$long = self::LOOK + array( 'q3' => 'a', 'q4' => 'a', 'q5' => 'a', 'q6' => 'a', 'q7' => 'a' );
		foreach ( array(
			array( 'count' => true ), array( 'count' => 21 ), array( 'count' => -1 ), array( 'count' => '1' ), array( 'count' => 1.0 ), array( 'main_kind' => 'A bench' ), array( 'main_kind' => 'neither' ), array( 'main_kind' => 7 ),
			array( 'kinds_seen' => array( 'none' ) ), array( 'kinds_seen' => 'bench' ), array( 'kinds_seen' => array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ) ), array( 'kinds_seen' => array( 'a' => 'bench' ) ), array( 'state' => 'Fitted, at Jordan\'s' ),
			array( 'state' => array( 'fitted' ) ), array( 'Note' => 'fitted' ), array( 'neither' => 'fitted' ), $long, array( 7 => 'fitted' ),
		) as $i => $change ) {
			$r = $this->look( array( 'product' => $change + self::LOOK ) );
			$this->assertSame( array( null, 'shape', '', 'none_of_these' ), array( $r['product'], $r['product_why'], $r['product_ver'], $r['form']['what'] ), 'case ' . $i );
		}
		foreach ( array( 'main_kind', 'kinds_seen', 'count' ) as $k ) {
			$this->assertNull( $this->look( array( 'product' => array_diff_key( self::LOOK, array( $k => 1 ) ) ) )['product'] );
		}
		$this->assertSame( array( 'bench' ), $this->look( array( 'product' => array( 'kinds_seen' => array( 'bench', 'bench' ) ) + self::LOOK ) )['product']['kinds_seen'] );
		foreach ( array( 'none', 'not_sure' ) as $main ) {
			$this->assertSame( $main, $this->look( array( 'product' => array( 'main_kind' => $main ) + self::LOOK ) )['product']['main_kind'] );
		}
	}

	public function test_why_there_is_no_look(): void {
		foreach ( array( 'skipped', 'time', 'shrink', 'busy', 'call', 'form', 'off' ) as $why ) {
			$r = $this->look( array( 'product' => null, 'product_why' => $why ) );
			$this->assertSame( array( null, $why, '' ), array( $r['product'], $r['product_why'], $r['product_ver'] ) );
		}
		foreach ( array( array( 'product' => null, 'product_why' => 'read' ), array( 'product' => null, 'product_why' => 'x' ), array( 'product_why' => 'busy' ), array( 'product_why' => null ) ) as $i => $odd ) {
			$r = $this->look( $odd );
			$this->assertSame( array( null, 'shape' ), array( $r['product'], $r['product_why'] ), 'an answer that does not hang together: ' . $i );
		}
	}

	public function test_the_use_goes_only_to_a_hub_that_takes_the_look(): void {
		foreach ( array( 'off' => 'off', '' => 'hub_old' ) as $row => $why ) {
			$r = $this->look( array( 'product' => null ), '' === $row ? null : $row );
			$this->assertSame( array( 'sign' ), $this->hub->calls[0]['body']['kinds'] );
			$this->assertSame( array( null, $why, 'none_of_these' ), array( $r['product'], $r['product_why'], $r['form']['what'] ) );
			$r = $this->look( array( 'form' => self::FORM ), '' === $row ? null : $row );
			$this->assertSame( 'skipped', $r['product_why'], 'a photo the first look placed says what the hub would have said' );
		}
	}

	public function test_a_hub_put_back_to_an_older_one_costs_the_photo_nothing(): void {
		$req = $this->req( array( 'kinds' => array( 'sign', 'product' ) ) );
		$this->hub( 'see_bad', null );
		$GLOBALS['zdz_test_options'] = array( 'zch_see_ready' => time() - 60, 'zch_see_look' => 'on' );
		$this->assertNull( $this->read( $req ), 'asked again at once: it no longer has the look, so the try is given back' );
		$this->assertCount( 1, $this->hub->asked );
		$this->hub->answer = array( 'ok' => true, 'data' => self::READ );
		$this->assertSame( 'skipped', $this->read( $req )['product_why'] );
		$this->assertSame( array( 'sign' ), $this->hub->calls[1]['body']['kinds'], '... and the next photo goes without it' );

		$this->hub( 'see_bad' );
		$GLOBALS['zdz_test_options'] = array( 'zch_see_ready' => time() - 60, 'zch_see_look' => 'on' );
		$this->assertSame( 'zch_see_see_bad', $this->said( $this->read( $req ) ), 'a hub that still has it: the photo\'s own' );
		$this->hub( 'see_bad' );
		$this->read();
		$this->assertCount( 1, $this->hub->asked, 'without the use, no second health call' );
	}
}
