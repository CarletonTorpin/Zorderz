<?php
/**
 * ZDZ_Mail_Address: an address this site puts into the head of an email.
 *
 * An address may have 64 characters before its @ and 254 in all (RFC 5321, 4.5.3.1). WordPress's is_email() does not
 * count them, and some mail services refuse the WHOLE email for one character more in its reply address. So:
 *
 *   - ok() is asked for every address the site makes up, and before one is kept in a setting;
 *   - name() is what may stand beside an address: one name, no longer than a mail service takes;
 *   - send() is how an email with a reply address goes out. Whatever is wrong with that address costs the address, never
 *     the email: one that is not ok() is left out, and when the mail service refuses the email because of it, the email is
 *     sent once more without it. A refusal for any other reason is not repeated here;
 *   - no_machine_answers() says of an email whose answers come into the mailbox the site reads by itself that a program wrote
 *     it, so that no program answers it and starts a round. from_a_program() says so of any other email.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Mail_Address {

	const LOCAL_MAX   = 64;
	const ADDRESS_MAX = 254;

	/** Characters in the name beside an address; the strictest of the common mail services takes this many. */
	const NAME_MAX = 70;

	/** Would a mail service take this address? */
	public static function ok( $address ): bool {
		$address = is_string( $address ) ? $address : '';
		$at      = strrpos( $address, '@' );
		return false !== $at && $at > 0 && $at <= self::LOCAL_MAX && strlen( $address ) <= self::ADDRESS_MAX
			&& false !== filter_var( $address, FILTER_VALIDATE_EMAIL );
	}

	/** A name to stand beside an address: nothing in it that ends a name, an address, or a line of the head. */
	public static function name( $name, int $max = self::NAME_MAX ): string {
		$name = (string) preg_replace( '/[\s\x00-\x1F\x7F"<>,;]+/u', ' ', mb_scrub( (string) $name, 'UTF-8' ) );
		return trim( mb_substr( trim( $name ), 0, max( 0, $max ), 'UTF-8' ) );
	}

	/**
	 * Send an email that has a reply address.
	 *
	 * @param callable $send  function ( string $reply ): bool. Makes the email and hands it to wp_mail(); $reply is the
	 *                        address, or '' for none, so that the words can fit. Asked a second time only with ''.
	 * @param string   $reply The reply address wanted.
	 * @return array{sent:bool,reply:string} Whether it went, and with which reply address.
	 */
	public static function send( callable $send, string $reply ): array {
		$reply  = self::ok( $reply ) ? $reply : '';
		$why    = '';
		$listen = static function ( $error ) use ( &$why ) {
			// Added to, not replaced: another plugin may try to send an email about the refusal, and fail as well.
			$why .= is_wp_error( $error ) ? ' ' . $error->get_error_message() : '';
		};
		add_action( 'wp_mail_failed', $listen );
		try {
			$sent = (bool) call_user_func( $send, $reply );
			if ( ! $sent && '' !== $reply && preg_match( '/reply[\s_-]?to/i', $why ) ) {
				$reply = '';
				$sent  = (bool) call_user_func( $send, '' );
			}
		} finally {
			remove_action( 'wp_mail_failed', $listen );
		}
		return array( 'sent' => $sent, 'reply' => $reply );
	}

	/** The email that was given its lines last, as it was before: sent again when a mail service refuses the lines. */
	private static $bare = null;

	/** @var bool an email that goes out now was written by a program, whatever its reply address. */
	private static $program = false;

	/** Send an email that no program should answer. $send hands it to wp_mail(). */
	public static function from_a_program( callable $send ) {
		$was           = self::$program;
		self::$program = true;
		try {
			return $send();
		} finally {
			self::$program = $was;
		}
	}

	/** For so long the first line is left out where a mail service refused it. */
	const NO_LINE = 'zdz_mail_no_auto_line';

	/**
	 * wp_mail filter: an email whose answers come into the mailbox that this site reads by itself (Email-In) says that a
	 * program wrote it, so that no program answers it and starts a round of its own. Every other email of the site, and of any
	 * other plugin, is left as it is, and so is one that says something about it already. Notices that an email could not be
	 * delivered still come ("All" would stop those too).
	 */
	public static function no_machine_answers( $mail ) {
		if ( ! is_array( $mail ) ) { return $mail; }
		$box = class_exists( 'ZKV_Mailbox' ) && is_callable( array( 'ZKV_Mailbox', 'get_config' ) ) ? strtolower( trim( (string) ( ZKV_Mailbox::get_config()['mailbox'] ?? '' ) ) ) : '';
		if ( '' === $box && ! self::$program ) { return $mail; }
		$head = $mail['headers'] ?? array();
		$head = is_array( $head ) ? $head : array_filter( (array) preg_split( '/\r\n|\r|\n/', (string) $head ), 'strlen' );
		$all  = implode( "\n", array_filter( $head, 'is_string' ) );
		if ( preg_match( '/^\s*(?:auto-submitted|x-auto-response-suppress)\s*:/im', $all ) ) { return $mail; }
		$to = '';
		foreach ( array( 'reply-to', 'from' ) as $line ) {
			if ( '' === $to && preg_match( '/^\s*' . $line . '\s*:.*?([^\s<>,;"]+@[^\s<>,;"]+)/im', $all, $m ) ) {
				$to = $m[1];
			}
		}
		$to = '' !== $to ? $to : (string) apply_filters( 'wp_mail_from', '' );
		if ( ! self::$program && strtolower( (string) preg_replace( '/\+[^@]*(?=@)/', '', $to ) ) !== $box ) { return $mail; }
		self::$bare      = $mail;
		$mail['headers'] = array_merge( array_values( $head ), get_transient( self::NO_LINE ) ? array() : array( 'Auto-Submitted: auto-generated' ), array( 'X-Auto-Response-Suppress: OOF, AutoReply' ) );
		return $mail;
	}

	/** wp_mail_failed action: some mail services take only lines that begin with X-. Then it goes without the other one, now and for a month. */
	public static function line_refused( $error ): void {
		$mail       = self::$bare;
		self::$bare = null;
		if ( ! $mail || ! is_wp_error( $error ) || ! preg_match( '/auto-submitted/i', $error->get_error_message() ) || get_transient( self::NO_LINE ) ) { return; }
		set_transient( self::NO_LINE, 1, MONTH_IN_SECONDS );
		if ( get_transient( self::NO_LINE ) ) {
			wp_mail( $mail['to'] ?? '', $mail['subject'] ?? '', $mail['message'] ?? '', $mail['headers'] ?? '', $mail['attachments'] ?? array() );
		}
	}
}
