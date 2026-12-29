<?php
/**
 * ZCC_Paid_Recent: the read verb `invoices.paid_recent`, the invoices paid among those of the last N days, from the
 * invoice copy. It exists for the Surveys app, whose batch otherwise pages the billing system while a person waits, and
 * stops when one page fails.
 *
 * WHAT IT ANSWERS. The paid invoices issued in the last `days` days (UTC, as a live read asks for them), of the billing
 * system's main list, newest first, each cut to FIELDS and LINE_FIELDS: none of its name, email, phone or address fields.
 * Its notes, terms and line texts are free text, given as stored (codes taken out). Paid is what the pay rules call paid
 * (its text status, one collected automatically included), or the numeric 4 or 5 where there is no text status. More than
 * MAX_INVOICES, or more than MAX_DAYS, is refused rather than cut short.
 *
 * WHO. Staff and administrators who have the Surveys app; never the shared device, never a Privacy View account. The
 * registry (ZDZ_Capabilities) decides that first, and it is checked again here.
 *
 * WHEN IT DOES NOT ANSWER. While the copy is switched off, only compared ("paused") or not trusted, with the copy's own
 * short reason; the asker then reads the billing system itself. One exception: an asker that passes `stale_ok`, because
 * the billing system did not answer it, is given a copy whose ONLY fault is its age, marked `stale` with `caught_up_at`, and
 * decides for itself how old is too old. A failed read is an error, never an empty success.
 *
 * It writes nothing, schedules nothing and never asks the billing system.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Paid_Recent {

	const VERB = 'invoices.paid_recent';
	/** The app the verb is for: people who have it may ask. */
	const FOR_APP = 'surveys';

	const DEFAULT_DAYS = 90;
	const MAX_DAYS     = 366;
	const MAX_INVOICES = 5000;

	/** All that leaves of an invoice, and of a line. */
	const FIELDS      = array( 'id', 'invoiceid', 'invoice_number', 'customerid', 'create_date', 'status', 'v3_status', 'amount', 'outstanding', 'notes', 'terms' );
	const LINE_FIELDS = array( 'name', 'description', 'qty', 'amount' );

	/** Injected in tests: "now" (unix). */
	public static $now = null;

	public static function init(): void {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
	}

	public static function register( $caps ) {
		$caps = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'callable'   => array( __CLASS__, 'from_capability' ),
			'descriptor' => array(
				'verb'          => self::VERB,
				'source'        => 'commission-calculator',
				'app'           => self::FOR_APP,
				'needs_app'     => true,
				'min_tier'      => 'staff',
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'confirm'       => false,
				'summary'       => 'For Surveys: the paid invoices of the last days (at most 366) from the site\'s copy of the billing system, with their lines and notes, codes sealed, without the customer\'s name, email, phone or address fields. Refused while the copy is off, paused or not trusted; with stale_ok a copy that is only old answers, marked stale.',
			),
		);
		return $caps;
	}

	/** The verb. user_id, tier and is_kiosk are the registry's stamps; `days` and `stale_ok` are the asker's. */
	public static function from_capability( $args ): array {
		$args = is_array( $args ) ? $args : array();
		$uid  = (int) ( $args['user_id'] ?? 0 );
		$tier = (string) ( $args['tier'] ?? '' );
		if ( $uid <= 0 ) {
			return self::refuse( 'signed_out' );
		}
		if ( ! empty( $args['is_kiosk'] ) || 'kiosk' === $tier
			|| ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) )
			|| ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) ) ) {
			return self::refuse( 'kiosk' );
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return self::refuse( 'privacy' );
		}
		if ( ! in_array( $tier, array( 'staff', 'operator', 'admin' ), true ) ) {
			return self::refuse( 'tier' );
		}
		$days = $args['days'] ?? self::DEFAULT_DAYS;
		return self::answer( is_scalar( $days ) ? (int) $days : 0, ! empty( $args['stale_ok'] ) );
	}

	/** The answer, for an asker already allowed. Never throws. */
	public static function answer( int $days, bool $stale_ok = false ): array {
		$days = $days > 0 ? $days : self::DEFAULT_DAYS;
		if ( $days > self::MAX_DAYS ) {
			/* translators: %d: a number of days */
			return self::not_now( 'too long', sprintf( __( 'At most %d days can be asked for.', 'zorderz' ), self::MAX_DAYS ) );
		}
		try {
			$code = ZCC_Invoice_Copy::why_code();
			if ( '' !== $code && ! ( $stale_ok && 'stale' === $code ) ) {
				return self::not_now( $code, ZCC_Invoice_Copy::why_not() );
			}
			if ( ZCC_Invoice_Copy::shadow_only() ) {
				return self::not_now( 'paused', __( 'The invoice copy is only being compared with the billing system for now.', 'zorderz' ) );
			}
			$from = gmdate( 'Y-m-d', strtotime( "-{$days} days", self::now() ) );
			$out  = array();
			foreach ( ZCC_Invoice_Copy::series( $from, '' ) as $inv ) {
				if ( self::is_paid( $inv ) ) {
					$out[] = self::shape( $inv );
				}
			}
			if ( count( $out ) > self::MAX_INVOICES ) {
				/* translators: %d: a number of invoices */
				return self::not_now( 'too many', sprintf( __( 'There are more than %d paid invoices in that time.', 'zorderz' ), self::MAX_INVOICES ) );
			}
			return array(
				'success'      => true,
				'verb'         => self::VERB,
				'source'       => 'commission-calculator',
				'from'         => 'copy',
				'days'         => $days,
				'date_min'     => $from,
				'count'        => count( $out ),
				'caught_up_at' => ZCC_Invoice_Copy::caught_up_at(),
				'stale'        => 'stale' === $code,
				'invoices'     => $out,
			) + ( 'stale' === $code ? array( 'stale_why' => ZCC_Invoice_Copy::why_not() ) : array() );
		} catch ( \Throwable $e ) {
			return self::not_now( 'error', __( 'The invoice copy could not be read.', 'zorderz' ) );
		}
	}

	/** Paid, by its text status as the pay rules read it; by the numeric one (4 paid, 5 paid automatically) when it has no text. */
	public static function is_paid( array $inv ): bool {
		$word = is_scalar( $inv['v3_status'] ?? null ) ? ZCC_FreshBooks::pay_word( (string) $inv['v3_status'] ) : '';
		return '' !== $word && ! ctype_digit( $word ) ? 'paid' === $word : in_array( (int) ( $inv['status'] ?? 0 ), array( 4, 5 ), true );
	}

	/** One invoice, cut to FIELDS and its lines to LINE_FIELDS. */
	public static function shape( array $inv ): array {
		$cut = static function ( array $row, array $keys ): array {
			$o = array();
			foreach ( $keys as $k ) {
				if ( array_key_exists( $k, $row ) ) {
					$o[ $k ] = $row[ $k ];
				}
			}
			return $o;
		};
		$out          = $cut( $inv, self::FIELDS );
		$out['lines'] = array();
		foreach ( (array) ( $inv['lines'] ?? array() ) as $line ) {
			if ( is_array( $line ) ) {
				$out['lines'][] = $cut( $line, self::LINE_FIELDS );
			}
		}
		return $out;
	}

	private static function refuse( string $why ): array {
		return array( 'success' => false, 'denied' => true, 'reason' => $why, 'verb' => self::VERB );
	}

	private static function not_now( string $code, string $why ): array {
		return array( 'success' => false, 'reason' => $code, 'error' => $why, 'verb' => self::VERB );
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}
}
