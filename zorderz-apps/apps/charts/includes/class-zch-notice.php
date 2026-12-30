<?php
/**
 * The two emails about the Charts hub: "it does not answer", and "its nightly self-check found something".
 *
 * Whoever gets one may never have heard of a hub: the address is the website's own unless another is set. So each says which
 * website writes, what the hub is, what waits and what does not, whether there is anything to do (nothing, after a test),
 * where to do it, and how to get no more of them.
 *
 * How often: once for an outage, and never more than one a day for a hub that comes and goes. A trial address ends with the
 * window that made it, so it is worth one email in all. The same finding of the self-check comes again after a week.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Notice {

	/** This long without an answer before anybody is written to. */
	const AWAY_S = 1800;
	/** A hub that has not answered once at this address: the settings page said so when the address was saved. */
	const NEVER_S = 86400;
	/** Never two emails about a hub that is away within this time. */
	const PAUSE_S = 86400;
	/** The self-check's same sentence, again. */
	const AGAIN_S = 604800;

	const GUIDE = 'https://github.com/CarletonTorpin/Zorderz/blob/main/docs/HUB-FOR-AI.md#when-something-goes-wrong';

	/** @var callable|null ( to, subject, body ) => bool, in place of wp_mail() (tests) */
	public static $mailer = null;

	/* ── When ───────────────────────────────────────────────────────────── */

	/** No hub is connected here (any more): an outage that was being counted is over. */
	public static function no_hub(): void {
		delete_option( 'zch_down_since' );
	}

	/**
	 * What the five-minute check heard from the hub.
	 *
	 * @param mixed $reply ZCH_Hub_Client::call( 'health' )
	 * @return string which email went out: 'away', 'look' or ''
	 */
	public static function heard( $reply, int $now = 0 ): string {
		$now = $now ? $now : time();
		$at  = md5( ZCH_Config::hub_url() );
		$was = (string) get_option( 'zch_hub_at', '' );
		if ( $at !== $was ) {
			update_option( 'zch_hub_at', $at, false );
			if ( '' !== $was ) {                          // another hub: what is known is about the one before
				delete_option( 'zch_down_since' );
				delete_option( 'zch_last_ok' );
			}
		}
		if ( is_array( $reply ) && ! empty( $reply['ok'] ) ) {
			delete_option( 'zch_down_since' );
			update_option( 'zch_last_ok', $now, false );
			return self::look( $reply['data'] ?? null, $now ) ? 'look' : '';
		}
		return self::away( $now ) ? 'away' : '';
	}

	private static function away( int $now ): bool {
		$since = (int) get_option( 'zch_down_since', 0 );
		if ( ! $since ) {
			update_option( 'zch_down_since', $now, false );
			return false;
		}
		$ever = (int) get_option( 'zch_last_ok', 0 ) > 0;
		if ( $now - $since <= ( $ever ? self::AWAY_S : self::NEVER_S ) ) {
			return false;
		}
		$told = (int) get_option( 'zch_alerted', 0 );
		if ( 1 === $told ) {                              // up to 2.2.1 a mark and no time: this outage has had its email
			update_option( 'zch_alerted', $now, false );
			return false;
		}
		if ( $told >= $since || ( $told && ( self::trial_address() || $now - $told < self::PAUSE_S ) ) || ! self::may_write( $now ) ) {
			return false;
		}
		update_option( 'zch_alerted', $now, false );      // before it goes out: two checks at once write one email
		list( $subject, $body ) = self::away_mail( $since, $ever );
		self::send( $subject, $body );
		return true;
	}

	/**
	 * The hub's nightly self-check puts one plain sentence in /health when something needs a person (an answer about a
	 * finished period moved, past years no longer match, the invoice feed or the data is old, the model is not loaded). The
	 * sentence carries codes' wording only: no figures of the business, no names.
	 */
	public static function look( $data, int $now = 0 ): bool {
		$now  = $now ? $now : time();
		$text = is_array( $data ) && is_string( $data['attention'] ?? null ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $data['attention'] ) ) ) : '';
		if ( '' === $text || ! self::may_write( $now ) ) {
			return false;
		}
		// "for 4 business days" is the same finding tomorrow, when it is 5
		$key  = md5( (string) preg_replace( array( '/\s*\(self-check [^)]*\)$/', '/\d+/' ), array( '', '#' ), $text ) );
		$sent = get_option( 'zch_selfcheck_alerted', array() );
		$sent = array_filter( is_array( $sent ) ? $sent : array(), static function ( $t ) use ( $now ) {
			return $now - (int) $t < self::AGAIN_S;
		} );
		if ( isset( $sent[ $key ] ) ) {
			return false;
		}
		$sent[ $key ] = $now;
		update_option( 'zch_selfcheck_alerted', $sent, false );
		list( $subject, $body ) = self::look_mail( mb_substr( $text, 0, 400 ) );
		self::send( $subject, $body );
		return true;
	}

	/** Are these emails wanted, and is it business hours (the settings' hours and days)? */
	private static function may_write( int $now ): bool {
		$s    = ZCH_Store::settings();
		$hour = (int) wp_date( 'G', $now );
		return ! empty( $s['alerts'] ) && $hour >= $s['business_hours'][0] && $hour < $s['business_hours'][1]
			&& in_array( (int) wp_date( 'N', $now ), $s['business_days'], true );
	}

	/** An address of a tunnel that was started only to try: it ends with its window, and the next one has another name. */
	public static function trial_address(): bool {
		return 1 === preg_match( '#^https?://[^/:]+\.trycloudflare\.com(?:[:/]|\z)#i', ZCH_Config::hub_url() );
	}

	/* ── What it says ───────────────────────────────────────────────────── */

	/** @return string[] subject, body */
	public static function away_mail( int $since, bool $ever = true ): array {
		$hub   = ZCH_Config::hub_label();
		$when  = wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'D, M j, g:i a' ) : 'D, M j, g:i a', $since ) . ' ' . self::zone( $since );
		$trial = self::trial_address();
		$p     = array();
		$p[]   = self::what_it_is() . ' ' . ( $ever
			/* translators: %s: a day and a time */
			? sprintf( __( 'The hub has not answered since %s.', 'zorderz' ), $when )
			/* translators: %s: a day and a time */
			: sprintf( __( 'The hub has not answered yet: the website has asked it since %s. Its setup may not be finished.', 'zorderz' ), $when ) );
		if ( $trial ) {
			$p[] = __( 'It has a trial address (trycloudflare.com). Such an address ends when the window that made it is closed, so after a test this is what to expect.', 'zorderz' );
		}
		$p[] = __( 'Only Charts waits, and whatever else you let the hub do. The rest of the website works as usual, and nothing is lost.', 'zorderz' );
		$p[] = __( 'DO YOU NEED TO DO ANYTHING?', 'zorderz' );
		$p[] = self::only_a_test();
		$p[] = '* ' . __( 'You use Charts:', 'zorderz' ) . "\n  " . __( 'Yes, when it suits you.', 'zorderz' ) . "\n"
			/* translators: %s: what the business calls the hub's machine */
			. '  1. ' . sprintf( __( 'See that %s is on, awake, and online.', 'zorderz' ), $hub ) . "\n"
			. '  2. ' . ( $trial
				/* translators: %s: the name of a field */
				? sprintf( __( 'Start the hub and the tunnel again. A trial tunnel gets a new address each time: put it into "%s", with /v1/rpc at the end. It can take about five minutes until a new address is found.', 'zorderz' ), __( 'Hub address', 'zorderz' ) )
				: __( 'See that the hub program runs there, and the tunnel or proxy in front of it. One that was started by hand in a window ends when that window is closed or the computer restarts.', 'zorderz' ) ) . "\n"
			. '  3. ' . __( 'Open Charts settings. The first lines say whether the hub answers.', 'zorderz' );
		$p[] = '* ' . __( 'You switched the hub off yourself for a while:', 'zorderz' ) . "\n  " . __( 'No. Charts goes on by itself when the hub is back.', 'zorderz' );
		$p[] = self::links();
		$p[] = self::why( $trial
			? __( 'The website asks its hub every five minutes. It writes when the hub has been away for more than half an hour, in business hours. About a trial address it writes only this once.', 'zorderz' )
			: __( 'The website asks its hub every five minutes. It writes once when the hub has been away for more than half an hour, in business hours, and never more than one email a day.', 'zorderz' ) );
		return array( self::subject( __( 'Charts has no answer from its hub', 'zorderz' ) ), implode( "\n\n", $p ) . "\n" );
	}

	/** @return string[] subject, body */
	public static function look_mail( string $finding ): array {
		$p = array(
			self::what_it_is() . ' ' . __( 'The hub checks itself every night, and this is what it found:', 'zorderz' ),
			'    ' . $finding,
			/* translators: %s: what the business calls the hub's machine */
			sprintf( __( "The hub is running, the rest of the website works as usual, and nothing is lost. The hub's self-check log on %s has the details.", 'zorderz' ), ZCH_Config::hub_label() ),
			__( 'DO YOU NEED TO DO ANYTHING?', 'zorderz' ),
			self::only_a_test(),
			'* ' . __( 'You use Charts:', 'zorderz' ) . "\n  " . __( 'Yes, when it suits you. The sentence above says what to look at. Whoever set up the hub will know it, and the guide below explains the most common ones.', 'zorderz' ),
			self::links(),
			self::why( __( 'The website passes on what the self-check finds, in business hours. If it is still so after a week, you hear about it again.', 'zorderz' ) ),
		);
		return array( self::subject( __( 'The Charts hub asks for a look', 'zorderz' ) ), implode( "\n\n", $p ) . "\n" );
	}

	/** "PST", or "UTC+05:30" on a website (or in a zone) that has no letters for it. */
	private static function zone( int $at ): string {
		$name = (string) wp_date( 'T', $at );
		$from = (string) wp_date( 'P', $at );
		return preg_match( '/^[A-Z]{2,5}\z/', $name ) ? $name : 'UTC' . ( '+00:00' === $from ? '' : $from );
	}

	private static function what_it_is(): string {
		$own = trim( (string) ( ZCH_Config::stored()['label'] ?? '' ) );      // "the hub computer" would explain a hub with itself
		/* translators: 1: the business, 2: its website, 3: a computer, e.g. "one of your own computers" or "the office Mac" */
		return sprintf( __( '%1$s (%2$s) gets the figures of its Charts app from a Charts hub: a small program on %3$s.', 'zorderz' ), self::company(), ZCH_Config::this_host(), '' !== $own ? $own : __( 'one of your own computers', 'zorderz' ) );
	}

	private static function only_a_test(): string {
		return '* ' . __( 'It was only a test, or you no longer use Charts:', 'zorderz' ) . "\n  " . __( 'No, there is nothing to repair.', 'zorderz' ) . ' '
			. ( ZCH_Config::from_constants() || ZCH_Config::managed()
				/* translators: %s: the words beside a checkbox */
				? sprintf( __( 'To end these emails, open Charts settings, untick "%s", and save.', 'zorderz' ), self::switch_words() )
				/* translators: 1: the name of a field, 2: the words on a button */
				: sprintf( __( 'To end these emails, open Charts settings, empty "%1$s", and press "%2$s". The website then stops asking.', 'zorderz' ), __( 'Hub address', 'zorderz' ), __( 'Save hub connection', 'zorderz' ) ) );
	}

	private static function links(): string {
		return __( 'Charts settings:', 'zorderz' ) . ' ' . admin_url( 'admin.php?page=' . ZCH_SLUG . '-settings' ) . "\n"
			. __( 'The guide, for you or your Ai assistant:', 'zorderz' ) . ' ' . self::GUIDE;
	}

	private static function why( string $when ): string {
		$own = '' !== (string) ZCH_Store::settings()['alert_email'];
		return __( 'WHY DID YOU GET THIS?', 'zorderz' ) . "\n\n" . $when . ' '
			. ( $own ? __( 'It writes to the alert email in Charts settings, which is this address.', 'zorderz' )
				: __( "It writes to the website's administration address, which is this one, until another is set in Charts settings.", 'zorderz' ) ) . ' '
			/* translators: %s: the words beside a checkbox */
			. sprintf( __( 'For no such emails at all, untick "%s" there.', 'zorderz' ), self::switch_words() );
	}

	/** The words beside the checkbox on the settings page, which the emails name. */
	public static function switch_words(): string {
		return __( 'Send an email when the hub needs a look', 'zorderz' );
	}

	private static function company(): string {
		$name = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : (string) get_bloginfo( 'name' );
		$name = trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ) ) );
		return '' !== $name ? $name : __( 'Your website', 'zorderz' );
	}

	private static function subject( string $title ): string {
		return '[' . self::company() . '] ' . $title;
	}

	private static function send( string $subject, string $body ): bool {
		$own = (string) ZCH_Store::settings()['alert_email'];
		$to  = '' !== $own ? $own : (string) get_option( 'admin_email' );
		return is_callable( self::$mailer ) ? (bool) call_user_func( self::$mailer, $to, $subject, $body ) : (bool) wp_mail( $to, $subject, $body );
	}
}
