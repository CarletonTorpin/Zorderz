<?php
/**
 * The statements of Invoices (a payment kept once, a pay link in another's place, a refund noted once, what a press had
 * to say, older amounts counted anew) and of the Company
 * Data file (rows read a page at a time without the ones that stay, and written in together).
 *
 * @package Zorderz\Tests
 */

final class StatementsMoneyTest extends ZDZ_Database_Case {

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $ago );
	}

	private function row( string $table, int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( $table ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	private function invoice( array $more = array() ): int {
		static $n = 0;
		return $this->put( 'zic_invoices', $more + array( 'token' => 'token-' . ( ++$n ), 'client_name' => 'Alex Reed', 'client_email' => 'alex@example.com', 'description' => 'Work', 'amount_cents' => 12500, 'currency' => 'usd', 'created_at' => self::utc() ) );
	}

	private function payment( int $invoice, array $more = array() ): int {
		static $n = 0;
		return $this->put( 'zic_payments', $more + array( 'invoice_id' => $invoice, 'payment_intent_id' => 'pay-' . ( ++$n ), 'amount_cents' => 12500, 'currency' => 'usd', 'status' => 'succeeded', 'created_at' => self::utc() ) );
	}

	/* ── Invoices ───────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_payment_pays_once(): void {
		$e   = 'ZIC_Payment_Engine';
		$id  = $this->invoice();
		$pay = function ( string $pi, int $amount ) use ( $e, $id ) { return $e::record_payment_succeeded( $id, array( 'id' => $pi, 'currency' => 'usd', 'amount_received' => $amount ) ); };
		$this->assertSame( array( 'first', 'known', 'again', 'known' ), array( $pay( 'one', 12500 ), $pay( 'one', 12500 ), $pay( 'two', 12500 ), $pay( 'two', 12500 ) ) );
		$this->assertSame( array( 'paid', 'one' ), array( $this->row( 'zic_invoices', $id )['status'], $this->row( 'zic_invoices', $id )['payment_intent_id'] ), 'the first one' );
		$this->assertCount( 2, ZIC_DB::payments_for( array( $id, $id + 1 ) )[ $id ] );
		$less = $this->invoice();
		$this->assertSame( 'first', $e::record_payment_succeeded( $less, array( 'id' => 'three', 'currency' => 'usd', 'amount_received' => 100 ) ) );
		$this->assertSame( 'check', $this->row( 'zic_invoices', $less )['status'] );
	}

	/** A payment that was started is noted on the invoice, also on one that has none yet (NULL). */
	public function test_a_started_payment_is_noted(): void {
		$keep = function ( int $id, string $kept, string $pi ) { return self::call( 'ZIC_Payment_Engine', 'keep_intent', $this->row( 'zic_invoices', $id ), $kept, $pi ); };
		$id   = $this->invoice();
		$this->assertSame( 1, $keep( $id, '', 'one' ) );
		$this->assertSame( 0, $keep( $id, '', 'two' ), 'another page was first' );
		$this->assertSame( 1, $keep( $id, 'one', 'two' ) );
		$this->assertSame( 'two', $this->row( 'zic_invoices', $id )['payment_intent_id'] );
	}

	/** Closing the earlier pay link and making the new one is one step; a link that was opened or paid meanwhile is not closed. */
	public function test_a_pay_link_takes_the_place_of_another(): void {
		global $wpdb;
		$make = function ( array $more = array() ) { return ZIC_Links::create( $more + array( 'client_name' => 'Morgan Example', 'client_email' => 'morgan@example.com', 'description' => 'Work', 'amount_cents' => 5000, 'currency' => 'usd', 'freshbooks_invoice_number' => '1005', 'alone' => true, 'same_client' => true ) ); };
		$one  = $make();
		$this->assertSame( array( 'pending', '#1005' ), array( $this->row( 'zic_invoices', $one['id'] )['status'], $this->row( 'zic_invoices', $one['id'] )['freshbooks_invoice_id'] ) );
		$ask = $make();
		$this->assertSame( array( 'open', $one['id'] . ';' ), array( $ask->get_error_code(), $ask->get_error_data()['box_value'] ) );
		$two = $make( array( 'replace' => $one['id'] . ';' ) );
		$this->assertSame( array( 'replaced', 'pending' ), array( $this->row( 'zic_invoices', $one['id'] )['status'], $this->row( 'zic_invoices', $two['id'] )['status'] ) );
		$this->assertSame( array( $one['id'], $two['id'] ), array_map( 'intval', array_column( ZIC_DB::links_of( '7000055', '0001005' ), 'id' ) ), 'found by the number, however it is written' );
		$old = $this->row( 'zic_invoices', $two['id'] );
		$wpdb->update( self::t( 'zic_invoices' ), array( 'payment_intent_id' => 'opened' ), array( 'id' => $two['id'] ) );
		$this->assertFalse( ZIC_Links::mark_replaced( $old, '#1005' ), 'opened since it was read' );
		$this->assertTrue( ZIC_Links::mark_replaced( $this->row( 'zic_invoices', $two['id'] ), '#1005' ) );
	}

	/** One request at a time, with the database's named locks (on SQLite: named-locks.php); whoever holds it may take it again. */
	public function test_one_request_at_a_time(): void {
		global $wpdb;
		$name = self::call( 'ZIC_DB', 'lock_name', 'a thing' );
		$this->assertTrue( ZIC_DB::hold( 'a thing', 0 ) );
		$this->assertTrue( ZIC_DB::hold( 'a thing', 0 ), 'its own' );
		if ( ZDZ_DB_Watch::is_sqlite() ) {
			$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) ), 'no row is needed for it' );
		} else {
			$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) ) );
		}
		ZIC_DB::let_go( 'a thing' );
		ZIC_DB::let_go( 'a thing' );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) ) );
		// a row somebody else holds, and one that was left behind
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
		$this->assertFalse( self::call( 'ZIC_DB', 'row_lock', $name, 0 ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", (string) ( time() - ZIC_DB::LOCK_STALE - 5 ), $name ) );
		$this->assertTrue( self::call( 'ZIC_DB', 'row_lock', $name, 1 ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/** What a press had to say is one row of the person's, found and marked by its own text. */
	public function test_what_a_press_said_is_read_once(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ZIC_Said::say( 'error', 'It\'s "Invoice 1005" \\ £5 for Łucja' );
		$key = ZIC_Said::keep( 'a form' );
		ZIC_Said::say( 'success', 'Another press' );
		ZIC_Said::keep();
		$got = ZIC_Said::read( $key )['lines'];
		$this->assertSame( 'It\'s "Invoice 1005" \\ £5 for Łucja', end( $got )['text'] );
		$this->assertMatchesRegularExpression( '/^Pressed .+: Another press$/', $got[0]['text'] );
		$this->assertSame( array(), ZIC_Said::read( $key )['lines'], 'once' );
		$this->assertCount( 1, ZIC_Said::of_form( 'a form' ) );
		ZIC_Said::forget( (string) key( ZIC_Said::of_form( 'a form' ) ) );
		$this->assertCount( 0, ZIC_Said::of_form( 'a form' ), 'and it can be taken out by its own text' );
	}

	public function test_money_given_back(): void {
		update_option( 'zic_stripe_secret', 'a placeholder' );
		$back  = array();   // payment => what the card service has given back of it
		$asked = 0;
		add_filter( 'pre_http_request', function ( $no, $args, $url ) use ( &$back, &$asked ) {
			parse_str( (string) ( $args['body'] ?? '' ), $f );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			if ( 'POST' === $args['method'] ) {
				$asked++;
				$back[ $f['payment_intent'] ] = ( $back[ $f['payment_intent'] ] ?? 0 ) + (int) $f['amount'];
				$say = array( 'id' => 'back' );
			} else {
				$say = isset( $q['payment_intent'] ) ? array( 'data' => array( array( 'amount' => $back[ $q['payment_intent'] ] ?? 0, 'status' => 'succeeded' ) ) ) : array( 'id' => basename( $url ) );
			}
			return array( 'headers' => array(), 'body' => wp_json_encode( $say ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}, 10, 3 );
		$id    = $this->invoice( array( 'status' => 'paid', 'payment_intent_id' => 'a' ) );
		$a     = $this->payment( $id, array( 'payment_intent_id' => 'a' ) );
		$b     = $this->payment( $id, array( 'payment_intent_id' => 'b' ) );
		$press = function ( int $payment, string $typed ) use ( $id ) { return ZIC_Refunds::press( $id, $payment, $typed, ZIC_Refunds::seen( ZIC_DB::payments_for( array( $id ) )[ $id ] ) )[0]; };
		$says  = function () use ( $id, $a, $b ) { $i = $this->row( 'zic_invoices', $id ); return array( $this->row( 'zic_payments', $a )['refunded_cents'], $this->row( 'zic_payments', $b )['refunded_cents'], $i['refunded_cents'], $i['status'], $i['payment_intent_id'] ); };
		$this->assertSame( array( (string) $id ), array_column( ZIC_DB::paid_more_than_once(), 'id' ) );
		$this->assertSame( 'success', $press( $a, '25.00' ) );
		$this->assertSame( array( '2500', '0', '2500', 'paid', 'a' ), $says() );
		$this->assertSame( 'error', $press( $a, '100.01' ), 'more than is left' );
		$this->assertSame( 'success', $press( $a, '100.00' ) );
		$this->assertSame( array( '12500', '0', '0', 'paid', 'b' ), $says(), 'the other payment is what the client paid' );
		$this->assertSame( 'success', $press( $b, '125.00' ) );
		$this->assertSame( array( '12500', '12500', '12500', 'refunded', 'b' ), $says() );
		$this->assertSame( 3, $asked );
	}

	public function test_older_amounts_are_counted_anew_once(): void {
		$id   = $this->invoice();
		$rows = array(
			'jpy' => $this->payment( $id, array( 'currency' => 'JPY', 'amount_cents' => 5000, 'refunded_cents' => 1000 ) ),
			'kwd' => $this->payment( $id, array( 'currency' => 'kwd', 'amount_cents' => 12340, 'application_fee_cents' => 20 ) ),
			'usd' => $this->payment( $id ),
			'omr' => $this->payment( $id, array( 'currency' => 'omr', 'amount_cents' => 12345 ) ),
		);
		delete_option( 'zic_payments_in_hundredths' );
		ZIC_DB::payments_to_hundredths();
		ZIC_DB::payments_to_hundredths();
		$say = function ( string $c ) use ( $rows ) { $p = $this->row( 'zic_payments', $rows[ $c ] ); return array( $p['amount_cents'], $p['refunded_cents'], $p['application_fee_cents'] ); };
		$this->assertSame( array( '500000', '100000', '0' ), $say( 'jpy' ) );
		$this->assertSame( array( '1234', '0', '2' ), $say( 'kwd' ) );
		$this->assertSame( array( '12500', '0', '0' ), $say( 'usd' ) );
		if ( ! ZDZ_DB_Watch::is_sqlite() ) { // SQLite divides whole numbers without a remainder
			$this->assertSame( '1235', $say( 'omr' )[0], 'half a hundredth is rounded up' );
		}
	}

	/* ── The Company Data file ──────────────────────────────────────────────────────────────────────────────── */

	/** Notes: only those for the whole team go, and with them only the ticks that hang on one of those. */
	public function test_the_rows_that_go(): void {
		$c    = 'ZDZ_Data_Portability';
		$note = function ( string $share, string $body ) { return $this->put( 'zdz_notes', array( 'author_id' => 5, 'share' => $share, 'body' => $body, 'created_at' => self::utc(), 'updated_at' => self::utc() ) ); };
		$go   = $note( 'job', "It's \"50%\" done \\ here \u{1F4DD}" );
		$stay = $note( 'me', 'mine' );
		foreach ( array( $go, $stay ) as $id ) {
			$this->put( 'zdz_note_done', array( 'note_id' => $id, 'user_id' => 5, 'done_at' => self::utc() ) );
		}
		self::call( $c, 'begin' );
		$this->assertSame( array( 1, 1 ), array( self::call( $c, 'going', 'zdz_notes' ), self::call( $c, 'going', 'zdz_note_done' ) ) );
		$read = function ( string $bare ) use ( $c ) {
			$m = new ReflectionMethod( $c, 'read_rows' );
			$m->setAccessible( true );
			$held = array();
			return iterator_to_array( $m->invokeArgs( null, array( self::t( $bare ), $bare, &$held ) ), false );
		};
		$this->assertSame( array( (string) $go ), array_map( 'strval', array_column( $read( 'zdz_notes' ), 'id' ) ) );
		$this->assertSame( array( (string) $go ), array_map( 'strval', array_column( $read( 'zdz_note_done' ), 'note_id' ) ) );
		update_option( 'znote_reader_mode', 'on' );
		update_option( 'znoteXreader', 'x' );
		$names = array_column( self::call( $c, 'option_rows', false ), 'option_name' );
		$this->assertContains( 'znote_reader_mode', $names );
		$this->assertNotContains( 'znoteXreader', $names, 'the _ of a name\'s beginning is a letter' );
	}

	/** A hundred rows a statement; a second import of the same file changes nothing; one bad row does not take the others along. */
	public function test_rows_are_written_in_together(): void {
		global $wpdb;
		$c    = 'ZDZ_Data_Portability';
		$t    = self::t( 'zdz_notes' );
		$rows = array();
		for ( $i = 1; $i <= 40; $i++ ) {
			$rows[] = array( 'id' => (string) ( 7000 + $i ), 'author_id' => '5', 'body' => "row {$i}: it's \"50%\" of %d and %s \\ \u{1F4DD}", 'when_date' => $i % 2 ? null : '2026-03-04', 'lat' => '40.0000001', 'created_at' => '2026-03-04 10:00:00', 'updated_at' => '2026-03-04 10:00:00' );
		}
		$put = function ( array $rows ) use ( $c, $t ) {
			$m   = new ReflectionMethod( $c, 'put_rows' );
			$res = array( 'errors' => array() );
			$m->setAccessible( true );
			return $m->invokeArgs( null, array( $t, $rows, &$res ) );
		};
		$this->assertSame( array( 0, 0 ), array( $put( $rows ), $put( $rows ) ) );
		$this->assertSame( '40', $this->value( "SELECT COUNT(*) FROM {$t} WHERE id > 7000" ) );
		$have = $wpdb->get_row( "SELECT body, when_date, lat FROM {$t} WHERE id = 7001", ARRAY_A );
		$this->assertSame( array( $rows[0]['body'], null ), array( $have['body'], $have['when_date'] ) );
		$this->assertEqualsWithDelta( 40.0000001, (float) $have['lat'], 0.00000001 );
		$rows[1]['body'] = null; // what may not be empty
		$rows[2]['body'] = 'changed';
		$this->means_fault( '/cannot be null|NOT NULL constraint/i' );
		$this->assertSame( 1, $put( array_slice( $rows, 0, 5 ) ) );
		$this->assertSame( 'changed', $this->value( "SELECT body FROM {$t} WHERE id = 7003" ), 'the others are in' );
		$one = self::call( $c, 'unique_columns', $t );
		$this->assertSame( array( 'id' => true ), $one );
	}
}
