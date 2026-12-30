<?php
/**
 * PHP's JIT, switched off for Zorderz where the server runs it in its "function" mode.
 *
 * The JIT (just-in-time compiler, `opcache.jit`) turns PHP code into machine code. PHP ships with it off. Switched on in the
 * usual way it runs in "tracing" mode, which gave no wrong answer in any test of ours. A server can also be set to compile
 * whole functions ("function", 1205, 1235), and there PHP 8.2 and 8.3 made mistakes in this code: a memory address stood where a
 * number of pieces belongs, and text that an email hides was not taken out before a model read it. Nothing says so when it
 * happens. After 47 of 50 restarts of a web server in that mode one visit was answered wrongly; with this file, after none of 50.
 *
 * So the setting is switched off for the rest of the request, before any other file of ours is read: a file that is read while
 * it is off is not compiled that way. Nothing else changes, and the server's own setting stays as it is. What it is, and what
 * to ask the host for, is said under Tools → Zorderz Integration Health and under Site Health (ZDZ_Integration_Tests).
 *
 * WordPress' own files, the other plugins, and the must-use file that guards Privacy View are read before this one, or by
 * others: the lasting repair is the server's setting.
 *
 * The theme and the apps both hold this file, word for word (tests/unit/PhpJitTest.php): either may be updated first.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZDZ_PHP_Jit', false ) ) {

	final class ZDZ_PHP_Jit {

		/** @var array{kind:string,set:string,quiet:bool}|null what the server is set to, and whether it was switched off here */
		private static $state = null;

		/**
		 * What a setting means: 'off', 'tracing', or 'function'.
		 *
		 * @param string $set    opcache.jit: a word, or up to four digits. The last is how much is compiled (0: nothing), the one
		 *                       before it when (5: tracing; every other one compiles whole functions).
		 * @param string $buffer opcache.jit_buffer_size: with none there is no JIT, whatever the first one says.
		 */
		public static function kind( string $set, string $buffer ): string {
			$set = strtolower( trim( $set ) );
			if ( (int) $buffer <= 0 || in_array( $set, array( '', '0', 'off', 'no', 'false', 'disable' ), true ) ) {
				return 'off';
			}
			if ( in_array( $set, array( '1', 'on', 'yes', 'true', 'tracing' ), true ) ) {
				return 'tracing';
			}
			if ( 'function' === $set ) {
				return 'function';
			}
			if ( ! preg_match( '/^[0-9]{1,4}\z/', $set ) || 0 === (int) $set % 10 ) {
				return 'off';
			}
			return 5 === intdiv( (int) $set, 10 ) % 10 ? 'tracing' : 'function';
		}

		/** Switch the "function" mode off for the rest of this request. Once a request; what it found is kept for state(). */
		public static function quiet(): void {
			if ( null !== self::$state ) {
				return;
			}
			$set         = (string) ini_get( 'opcache.jit' );
			$kind        = ini_get( 'opcache.enable' ) ? self::kind( $set, (string) ini_get( 'opcache.jit_buffer_size' ) ) : 'off';
			self::$state = array( 'kind' => $kind, 'set' => $set, 'quiet' => false );
			if ( 'function' === $kind && function_exists( 'ini_set' ) ) {
				self::$state['quiet'] = false !== @ini_set( 'opcache.jit', 'off' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky -- some hosts forbid it, and then it is said
			}
		}

		/** @return array{kind:string,set:string,quiet:bool} */
		public static function state(): array {
			self::quiet();
			return self::$state;
		}

		/**
		 * The same for a person: is it fine, and a sentence or two. Plain text.
		 *
		 * @param array{kind:string,set:string,quiet:bool}|null $s null: this server's
		 * @return array{0:bool,1:string}
		 */
		public static function in_words( ?array $s = null ): array {
			$s = $s ?? self::state();
			if ( 'function' !== $s['kind'] ) {
				return array( true, 'tracing' === $s['kind']
					? 'On, in the usual mode ("tracing"), which gave no wrong answers in our tests'
					: 'Off, as PHP ships' );
			}
			return array( false, 'This server runs PHP\'s JIT in its "function" mode (opcache.jit=' . $s['set'] . '), which can give wrong answers without a word: a wrong count, or hidden text of an email that is not taken out before the Ai reads it. '
				. ( $s['quiet']
					? 'Zorderz switches it off for itself on every visit. WordPress and your other plugins can still run with it.'
					: 'Zorderz tried to switch it off for itself, and this server does not allow that.' )
				. ' Ask your host to set opcache.jit_buffer_size=0 (off, as PHP ships) or opcache.jit=tracing.' );
		}
	}

	ZDZ_PHP_Jit::quiet();
}
