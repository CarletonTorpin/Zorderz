<?php
/**
 * What every test of the Document desk's line starts from: a clean site with the line on, and short ways to break things.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/desk-catchup-doubles.php';

abstract class DeskCatchupCase extends TestCase {

	private static $parts;
	private $log = '';

	public static function setUpBeforeClass(): void { self::$parts = ZEST_Desk_Catchup::$parts; }
	public static function tearDownAfterClass(): void { DeskLine::restore( self::$parts ); }

	protected function setUp(): void {
		DeskLine::reset();
		$this->log = (string) tempnam( sys_get_temp_dir(), 'desk-line' );
		ini_set( 'error_log', $this->log );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null' );
		@unlink( $this->log );
	}

	/** The log lines so far. */
	protected function logged(): string { return (string) file_get_contents( $this->log ); }

	/** One request goes wrong: $match( method, path, query, data ) picks it. 'before': it wrote nothing; 'after': it did. */
	protected function fault( callable $match, string $when, array $answer ): void {
		DeskLineBooks::$fault = static function ( ...$r ) use ( $match, $when, $answer ) {
			return $match( ...$r ) ? array( $when, $answer ) : null;
		};
	}

	/** Every create of this kind (estimates, invoices, payments, users/clients) goes wrong. */
	protected function create_fails( string $what, string $when, array $answer ): void {
		$this->fault( static function ( $m, $path ) use ( $what ) {
			return 'POST' === $m && false !== strpos( $path, '/' . $what );
		}, $when, $answer );
	}

	protected function all_well(): void {
		DeskLineBooks::$fault  = null;
		DeskLineBooks::$writes = array();
	}

	/** The run dies right after the billing system made something, before the store hears of it. */
	protected function dies_before_done(): void {
		DeskLineStore::$before = static function ( $op ) {
			if ( 'fb.done' === $op ) {
				throw new RuntimeException( 'the host ended the request' );
			}
		};
	}

	/** That run is long gone: the next one sweeps what it left. */
	protected function swept(): array {
		DeskLineStore::$before = null;
		return DeskLine::later( 1000 );
	}

	/** Calls a private method. */
	protected function call( string $method, ...$args ) {
		$m = new ReflectionMethod( 'ZEST_Desk_Catchup', $method );
		$m->setAccessible( true );
		return $m->invoke( null, ...$args );
	}

	protected function assertDone( string $id, string $why = '' ): void { $this->assertSame( 'done', DeskLine::state( $id ), $why . ' ' . DeskLine::note( $id ) ); }

	/** In "Check by hand" with this code. */
	protected function assertChecked( string $id, string $code, string $why = '' ): void { $this->assertSame( array( 'check', $code ), array( DeskLine::state( $id ), DeskLine::code( $id ) ), $why . ' ' . DeskLine::note( $id ) ); }

	/** Back on the line with this code. */
	protected function assertBack( string $id, string $code, string $why = '' ): void { $this->assertSame( array( 'waiting', $code ), array( DeskLine::state( $id ), DeskLine::code( $id ) ), $why . ' ' . DeskLine::note( $id ) ); }

	/** "Dates to check". */
	protected function dates(): array { return array_values( (array) DeskLine::option( ZEST_Desk_Catchup::DATES_CHECK ) ); }

	/** The business marks an invoice that still owes sent, too. */
	protected function owing( bool $on = true ): void { $GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::OWING ] = $on ? 'on' : 'off'; }

	/** A write of $field leaves the document dated 18 December, whatever it carried; $answer: what it answers instead. */
	protected function moves_date( string $field, ?array $answer = null ): void {
		DeskLineBooks::$fault = static function ( $m, $path, $q, $d ) use ( $field, $answer ) {
			$hit                   = 'PUT' === $m && array_key_exists( $field, (array) reset( $d ) );
			DeskLineBooks::$writes = $hit ? array( 'create_date' => '2026-12-18' ) : array();
			return $hit && null !== $answer ? array( 'after', $answer ) : null;
		};
	}

	protected function assertNothingWritten( string $what = '' ): void { $this->assertSame( array(), DeskLineBooks::sent( $what ) ); }
}
