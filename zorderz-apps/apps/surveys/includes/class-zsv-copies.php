<?php
/**
 * Zorderz Surveys — the site's own copies of what the billing system knows: the paid invoices of the last weeks
 * (Commission keeps them, verb `invoices.paid_recent`) and the customers' contact details (Estimates keeps them, verb
 * `clients.contacts`). With them a batch runs without the billing system, and while it is down.
 *
 * Both are asked through the platform's capability registry as the signed-in person. The app that owns a copy decides
 * who may ask and what it gives; Surveys never reads another app's tables. A copy that is not there, is switched off,
 * refuses this person or fails is simply "no answer" (never "there are none"), and the reason is kept as one word.
 *
 * How old is too old is decided here (ZSV_Settings::copy_max_age_days()):
 *   - the invoice list is current until its owner says otherwise. One it calls stale is used only when the caller asks
 *     for that (the billing system did not give the list), and only up to the limit;
 *   - customers are judged by the copy's last WHOLE pass over the billing system's list: older than the limit, or never,
 *     and the copy is treated as not answering for anyone. Within CONTACTS_FRESH_S it answers on its own.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Copies {

	const PAID_VERB     = 'invoices.paid_recent';
	const CONTACTS_VERB = 'clients.contacts';

	/** Days the invoice copy always answers for (asked for when it says a longer time is too long), and the most customers
	 *  one ask may name. */
	const PAID_DAYS_SURE = 120;
	const CONTACTS_MAX   = 500;

	/** The customer copy answers on its own (nobody asks the billing system) this long after a whole pass. */
	const CONTACTS_FRESH_S = 108000;   // 30 hours: a daily pass, and room for a late one

	/** The owner refused this person, not the copy itself: somebody else may be answered. */
	const PERSON_REFUSED = array( 'tier', 'app', 'kiosk', 'privacy', 'signed_out' );

	/** Reasons that are a site's or a person's normal state, so they are not logged on every request. */
	const QUIET = array( 'first_off', 'no verb', 'off', 'paused', 'not ready', 'too old', 'tier', 'app', 'kiosk', 'privacy', 'signed_out' );

	/** @var string Why the last paid() gave nothing: '' it did, else one word ('off', 'paused', 'stale', 'too old', 'no verb', …). */
	public $paid_why = '';

	/** @var int|null When the invoice copy last caught up with the billing system (unix), as it said last. */
	public $paid_at = null;

	/** @var int How many days back the last paid() goes: the answer's own word, which may be less than was asked. */
	public $paid_days = 0;

	/** @var string The customer copy in this request: '' not asked yet, 'ok' it answers, else why not (one word). */
	public $contacts = '';

	/** @var array<int,array|false> What it answered: customer id => the row, or false when it does not hold them. */
	private $rows = array();

	/** @var int|null Its last whole pass over the billing system's list (unix). */
	private $swept = null;

	/** @var bool An ask failed after others had answered: those are kept, and nothing more is asked. */
	private $closed = false;

	/* ── paid invoices ──────────────────────────────────────────── */

	/**
	 * The paid invoices of the last $days days (fewer when the copy does not go back that far: $paid_days), in the
	 * billing system's own shape, or null when the copy cannot answer ($paid_why says why).
	 *
	 * @param bool $stale_ok The billing system did not give the list: a stale copy will do, up to the age limit.
	 */
	public function paid( int $days, bool $stale_ok = false ): ?array {
		$days            = max( 1, $days );
		$this->paid_at   = null;
		$this->paid_days = 0;
		$more            = $stale_ok ? array( 'stale_ok' => true ) : array();
		$a               = self::ask( self::PAID_VERB, array( 'days' => $days ) + $more );
		if ( 'too long' === $a && $days > self::PAID_DAYS_SURE ) {
			$days = self::PAID_DAYS_SURE;
			$a    = self::ask( self::PAID_VERB, array( 'days' => $days ) + $more );
		}
		$this->paid_why = is_string( $a ) ? $a : ( is_array( $a['invoices'] ?? null ) ? '' : 'error' );
		if ( '' !== $this->paid_why ) {
			self::note( 'invoice', $this->paid_why );
			return null;
		}
		$this->paid_at   = self::time_of( $a['caught_up_at'] ?? null );
		$this->paid_days = (int) ( $a['days'] ?? $days );
		if ( ! empty( $a['stale'] ) && ( ! $stale_ok || self::too_old( $this->paid_at ) ) ) {
			$this->paid_why = 'too old';
			error_log( 'Zorderz Surveys: the invoice copy is too old to use (' . self::age( $this->paid_at ) . ').' );
			return null;
		}
		return array_values( array_filter( $a['invoices'], 'is_array' ) );
	}

	/* ── customers ──────────────────────────────────────────────── */

	/**
	 * Ask the customer copy about these customers and keep the answers for this request. A customer already asked about
	 * is not asked again; with nobody new, the first call is a probe. The first refusal closes the copy for this request.
	 *
	 * @param int[] $ids Customer ids as the billing system numbers them.
	 */
	public function fetch( array $ids ): void {
		if ( $this->closed || ! in_array( $this->contacts, array( '', 'ok' ), true ) ) {
			return;
		}
		$new = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! array_key_exists( $id, $this->rows ) ) {
				$new[ $id ] = $id;
			}
		}
		if ( ! $new && '' !== $this->contacts ) {
			return;
		}
		foreach ( $new ? array_chunk( $new, self::CONTACTS_MAX ) : array( array() ) as $some ) {
			$why = $this->fetch_some( $some );
			if ( '' !== $why ) {
				self::note( 'customer', $why );
				if ( 'ok' === $this->contacts ) {
					$this->closed = true;
				} else {
					$this->contacts = $why;
				}
				return;
			}
			$this->contacts = 'ok';
		}
	}

	/** One ask: '' when it answered (and the rows are kept), else why not. */
	private function fetch_some( array $ids ): string {
		if ( ! ZSV_Settings::copies_first() ) {
			return 'first_off';
		}
		$a = self::ask( self::CONTACTS_VERB, array( 'ids' => $ids ) );
		if ( is_string( $a ) ) {
			return $a;
		}
		if ( ! is_array( $a['clients'] ?? null ) ) {
			return 'error';
		}
		$swept = self::time_of( $a['last_full'] ?? null );
		if ( self::too_old( $swept ) ) {
			if ( ! get_transient( 'zsv_copy_old_logged' ) ) {   // once an hour, not once a request
				set_transient( 'zsv_copy_old_logged', 1, HOUR_IN_SECONDS );
				error_log( 'Zorderz Surveys: the customer copy is too old to use (last whole pass: ' . self::age( $swept ) . '); customers come from the billing system.' );
			}
			return 'too old';
		}
		$this->swept = $swept;
		foreach ( $ids as $id ) {
			$row               = $a['clients'][ $id ] ?? null;
			$this->rows[ $id ] = is_array( $row ) ? $row : false;
		}
		return '';
	}

	/** Does the customer copy answer in this request? */
	public function answering(): bool {
		return 'ok' === $this->contacts;
	}

	/** Is it recent enough to answer on its own, without the billing system being asked? */
	public function fresh(): bool {
		return $this->answering() && null !== $this->swept && time() - $this->swept <= self::CONTACTS_FRESH_S;
	}

	/** Did its owner refuse this PERSON (their role, their account, the shared device), rather than fail? */
	public function refused_person(): bool {
		return in_array( $this->contacts, self::PERSON_REFUSED, true );
	}

	/**
	 * Does the copy hold this customer with an e-mail address that can be written to? Not one it says the billing system
	 * has deleted (1) or no longer lists (9): about those only the billing system itself is asked.
	 */
	public function has_email( int $id ): bool {
		$row = $this->answering() ? ( $this->rows[ $id ] ?? false ) : false;
		return is_array( $row ) && ! in_array( (int) ( $row['vis_state'] ?? 0 ), array( 1, 9 ), true ) && self::plain_email( (string) ( $row['email'] ?? '' ) );
	}

	/**
	 * One customer from the copy, in the billing system's own shape, or null. A phone box that holds something else (a
	 * code's label) is no phone; a phone written on the second address line is the one the copy found there.
	 */
	public function customer( int $id ): ?array {
		$row = $this->rows[ $id ] ?? false;
		if ( ! is_array( $row ) ) {
			return null;
		}
		$out = array();
		foreach ( array( 'fname', 'lname', 'organization', 'email', 'mob_phone', 'home_phone', 'bus_phone', 'p_street', 'p_street2', 'p_city', 'p_province', 'p_code', 'street2_phone' ) as $k ) {
			$v         = is_scalar( $row[ $k ] ?? null ) ? trim( (string) $row[ $k ] ) : '';
			$out[ $k ] = '_phone' === substr( $k, -6 ) && ( false !== strpos( $v, '[' ) || ! preg_match( '/\d/', $v ) ) ? '' : $v;
		}
		return $out;
	}

	/** One plain address and nothing else: no label where a code was cut out, no list, no quoted or commented part. */
	public static function plain_email( string $e ): bool {
		return '' !== $e
			&& ! preg_match( '/[\s\[\]<>,;"():]/', $e )
			&& 1 === preg_match( '/\.([A-Za-z]{2,}|xn--[A-Za-z0-9-]+)\z/', $e )   // a domain ends in letters ("…example.com4321" does not)
			&& false !== filter_var( $e, FILTER_VALIDATE_EMAIL );
	}

	/* ── asking, and how old ────────────────────────────────────── */

	/**
	 * One question to the registry: the answer, or the reason there is none (one word, never data). Never throws. A
	 * refusal by the registry itself says `success` true beside `denied`, so `denied` is looked at first.
	 *
	 * @return array|string
	 */
	private static function ask( string $verb, array $args ) {
		try {
			if ( ! class_exists( 'ZDZ_Capabilities' ) || null === ZDZ_Capabilities::get( $verb ) ) {
				return 'no verb';
			}
			$a = ZDZ_Capabilities::invoke( $verb, $args );
		} catch ( \Throwable $e ) {
			return 'error';
		}
		if ( is_array( $a ) && empty( $a['denied'] ) && ! empty( $a['success'] ) ) {
			return $a;
		}
		$why = is_array( $a ) && is_string( $a['reason'] ?? null ) ? trim( (string) preg_replace( '/[^a-z _-]/', '', strtolower( $a['reason'] ) ) ) : '';
		return '' !== $why ? substr( $why, 0, 40 ) : 'error';
	}

	private static function note( string $which, string $why ): void {
		if ( ! in_array( $why, self::QUIET, true ) ) {
			error_log( sprintf( 'Zorderz Surveys: the %s copy did not answer (%s).', $which, $why ) );
		}
	}

	private static function time_of( $v ): ?int {
		return is_numeric( $v ) && (int) $v > 0 ? (int) $v : null;
	}

	/** Older than the business allows, or of no known age. */
	private static function too_old( ?int $at ): bool {
		return null === $at || time() - $at > ZSV_Settings::copy_max_age_days() * DAY_IN_SECONDS;
	}

	private static function age( ?int $at ): string {
		return null === $at ? 'no date' : gmdate( 'Y-m-d H:i', $at ) . ' UTC';
	}
}
