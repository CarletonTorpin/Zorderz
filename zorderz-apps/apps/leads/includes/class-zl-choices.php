<?php
/**
 * ZL_Choices: what a business decides about its lead searches, beside the filters of one search.
 *
 *   how far back an invoice may lie, and the choices offered for it          lookbacks(), lookback(), since()
 *   which invoice lines are no purchase (a discount, a deposit, a note)       is_ignored_line()
 *   how much a customer must have spent to count as a large one in the score  value_points()
 *   which field of a contact in the CRM holds their territory                 territory_field()
 *
 * Each has a default any business can start from and a field on the settings page. An Identity Pack writes them too:
 *
 *   # rules.yml
 *   leads:
 *     per_search: 50                       # leads in a full search, 1 to 200
 *     lookback_days: 730                   # one of the choices of the settings page, or "all"
 *     cooldown_days: 90                    # how long a customer is left alone after a search, 0 to 365
 *     excluded_companies: [Example Co]     # part of a company's or a person's name: never a lead
 *     ignored_invoice_lines: [discount, deposit, "note:"]   # words of invoice lines that are no purchase
 *     spend_steps: [400, 300, 200, 100]    # largest first: what earns 25, 20, 15 and 10 of a lead's 100 points; less earns 5
 *     crm_territory_field: Area            # the CRM's own field with a contact's territory code
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Choices {

	const LINES_OPTION    = 'zl_ignored_line_words';
	const STEPS_OPTION    = 'zl_score_value_steps';
	const EXCLUDED_OPTION = 'zl_excluded_companies';
	const FIELD_OPTION    = 'zl_crm_territory_field';

	/** How far back a search looks until somebody chooses, in days: two years. */
	const LOOKBACK = 730;

	/** The look-back that stands for "all history": no invoice is too old for it. So does any one longer than the longest offered. */
	const ALL_HISTORY = 36500;

	/**
	 * Invoice lines that are no purchase, until the business writes its own list: money, a tax, and what an office writes
	 * down (where the job is, who to ask for, how to get in). Whole words, in lower case; an "s" may follow a word.
	 */
	const LINES = array( 'address:', 'adjustment', 'balance', 'contact:', 'credit', 'deposit', 'discount', 'down payment', 'downpayment', 'location', 'lockbox', 'misc', 'miscellaneous', 'note:',
		'notes:', 'payment', 'sales tax', 'service call', 'subtotal', 'tax &', 'tax and', 'tax included', 'tenant:', 'total' );

	/** The points for what a customer spent, the most first; whoever reaches no step earns LEAST. */
	const POINTS = array( 25, 20, 15, 10 );
	const LEAST  = 5;

	/** The steps while the business sets none: so many times what the middle customer of the same search spent. */
	const TIMES  = array( 4, 2, 1, 0.5 );

	/** @var array{0:mixed,1:string[]}|null The option as last read, and its words: one search asks about every invoice line. */
	private static $lines = null;

	/* ── how far back ─────────────────────────────────────────────────────────────────────────── */

	/** The look-backs offered: days => label. */
	public static function lookbacks(): array {
		return array(
			180               => __( '6 months', 'zorderz' ),
			365               => __( '1 year', 'zorderz' ),
			730               => __( '2 years', 'zorderz' ),
			1095              => __( '3 years', 'zorderz' ),
			1825              => __( '5 years', 'zorderz' ),
			3650              => __( '10 years', 'zorderz' ),
			5475              => __( '15 years', 'zorderz' ),
			self::ALL_HISTORY => __( 'All history', 'zorderz' ),
		);
	}

	/** The business's own look-back, in days: one that lookbacks() offers. */
	public static function lookback(): int {
		$days = (int) get_option( 'zl_lookback_days', self::LOOKBACK );
		return self::is_all( $days ) ? self::ALL_HISTORY : ( $days > 0 ? $days : self::LOOKBACK );
	}

	/** Is this look-back all history? */
	public static function is_all( $days ): bool {
		$offered = array_keys( self::lookbacks() );
		return (int) $days > $offered[ count( $offered ) - 2 ];
	}

	/** The first day of a look-back, as Y-m-d; $now is a Unix time (tests). */
	public static function since( $days, ?int $now = null ): string {
		$days = (int) $days;
		return self::is_all( $days ) ? '1970-01-01' : gmdate( 'Y-m-d', ( $now ?? time() ) - max( 0, $days ) * 86400 );
	}

	/* ── invoice lines that are no purchase ───────────────────────────────────────────────────── */

	/** The words, lower case: the settings page's, else LINES; the `zl_ignored_line_words` filter has the last word. */
	public static function ignored_lines(): array {
		$own = get_option( self::LINES_OPTION, null );
		if ( null === self::$lines || $own !== self::$lines[0] ) {
			$list        = apply_filters( 'zl_ignored_line_words', is_string( $own ) ? self::rows( $own ) : self::LINES );
			$list        = array_map( static function ( $w ) { return is_scalar( $w ) ? strtolower( trim( (string) $w ) ) : ''; }, is_array( $list ) ? $list : array() );
			self::$lines = array( $own, array_values( array_filter( $list, 'strlen' ) ) );
		}
		return self::$lines[1];
	}

	/** Is this invoice line no purchase: too short to name one, an amount alone, one of the words above in it, or an access code? */
	public static function is_ignored_line( $name ): bool {
		$line = strtolower( trim( (string) $name ) );
		if ( strlen( $line ) < 3 || ! preg_match( '/\p{L}/u', $line ) ) {
			return true;
		}
		foreach ( self::ignored_lines() as $word ) {
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . ( preg_match( '/[\p{L}\p{N}]$/u', $word ) ? 's?(?![\p{L}\p{N}])' : '' ) . '/u', $line ) ) {
				return true;
			}
		}
		return class_exists( 'ZDZ_Sealed' ) && ZDZ_Sealed::has_code( (string) $name );   // a gate's code is nothing anybody bought
	}

	/* ── what counts as a large customer ──────────────────────────────────────────────────────── */

	/** The business's own four amounts, largest first; none while it sets none. */
	public static function steps(): array {
		return self::clean_steps( get_option( self::STEPS_OPTION, '' ) );
	}

	/** What the middle one of these customers spent, whoever spent nothing left out; 0 when nobody did. */
	public static function middle( array $spent ): float {
		$spent = array_values( array_filter( array_map( 'floatval', $spent ), static function ( $n ) { return $n > 0; } ) );
		$n     = count( $spent );
		if ( ! $n ) {
			return 0.0;
		}
		sort( $spent );
		$half = intdiv( $n, 2 );
		return $n % 2 ? $spent[ $half ] : ( $spent[ $half - 1 ] + $spent[ $half ] ) / 2;
	}

	/** "400, 300, 200, 100", or a list: four different amounts above zero, largest first; else none. */
	public static function clean_steps( $raw ): array {
		$list = array();
		foreach ( is_array( $raw ) ? $raw : (array) preg_split( '/[\s;,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY ) as $n ) {
			if ( ! is_numeric( $n ) || (float) $n <= 0 ) {
				return array();
			}
			$list[] = (float) $n + 0;
		}
		$list = array_values( array_unique( $list, SORT_NUMERIC ) );
		rsort( $list, SORT_NUMERIC );
		return count( $list ) === count( self::POINTS ) ? $list : array();
	}

	/**
	 * The points a customer's spending earns: by the business's own steps, else beside the middle customer of the search, so
	 * that "a large customer" means the same to a business of any size, in any currency.
	 *
	 * @param float $middle what the middle customer spent (middle()); only read while the business sets no steps
	 */
	public static function value_points( $spent, float $middle = 0.0 ): int {
		$steps = self::steps();
		if ( ! $steps ) {
			if ( $middle <= 0 ) {
				return self::LEAST;
			}
			$steps = array_map( static function ( $times ) use ( $middle ) { return $times * $middle; }, self::TIMES );
		}
		foreach ( $steps as $i => $from ) {
			if ( (float) $spent >= $from ) {
				return self::POINTS[ $i ];
			}
		}
		return self::LEAST;
	}

	/* ── the CRM ──────────────────────────────────────────────────────────────────────────────── */

	/** The CRM's own field that holds a contact's territory code; '' = the CRM is not asked, and the service area says it. */
	public static function territory_field(): string {
		return trim( (string) get_option( self::FIELD_OPTION, '' ) );
	}

	/* ── the settings page ────────────────────────────────────────────────────────────────────── */

	/** Lines of a text box, trimmed, the empty ones left out. */
	public static function rows( string $text ): array {
		return array_values( array_filter( array_map( 'trim', (array) preg_split( '/\r?\n/', $text ) ), 'strlen' ) );
	}

	/** The spend steps as the settings page saves them: a list that cannot be read keeps the one that was there. */
	public static function save_steps( $raw ): string {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		$new = self::clean_steps( $raw );
		if ( $new || '' === $raw ) {
			return implode( ', ', $new );
		}
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'zl_options_group', 'zl_steps', __( 'The spend steps were not changed: write four different amounts, such as 400, 300, 200, 100.', 'zorderz' ) );
		}
		return (string) get_option( self::STEPS_OPTION, '' );
	}

	/* ── an Identity Pack ─────────────────────────────────────────────────────────────────────── */

	const PACK = array( 'leads.per_search', 'leads.lookback_days', 'leads.cooldown_days', 'leads.excluded_companies', 'leads.ignored_invoice_lines', 'leads.spend_steps', 'leads.crm_territory_field' );

	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['leads-rules'] = ZDZ_Identity_Pack::option_consumer( __( 'Leads', 'zorderz' ), 'rules', self::PACK, array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	/** rules.yml `leads`: what is written in the settings, and what is refused and why. */
	public static function plan( array $data ): array {
		$plan  = ZDZ_Identity_Pack::plan();
		$whole = array(
			'leads.per_search'    => array( 'zl_leads_per_batch', 1, 200 ),
			'leads.cooldown_days' => array( 'zl_cooldown_days', 0, 365 ),
		);
		foreach ( $data as $path => $v ) {
			if ( isset( $whole[ $path ] ) ) {
				list( $option, $min, $max ) = $whole[ $path ];
				if ( is_numeric( $v ) && (int) $v == $v && $v >= $min && $v <= $max ) {
					ZDZ_Identity_Pack::plan_option( $plan, $path, $option, (int) $v );
				} else {
					/* translators: 1: smallest, 2: largest number */
					$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( __( 'A whole number from %1$d to %2$d.', 'zorderz' ), $min, $max ) );
				}
			} elseif ( 'leads.lookback_days' === $path ) {
				$v = is_string( $v ) && 'all' === strtolower( trim( $v ) ) ? self::ALL_HISTORY : $v;
				if ( is_numeric( $v ) && isset( self::lookbacks()[ (int) $v ] ) ) {
					ZDZ_Identity_Pack::plan_option( $plan, $path, 'zl_lookback_days', (int) $v );
				} else {
					/* translators: %s: list of numbers */
					$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( __( '"all", or one of these numbers of days: %s.', 'zorderz' ), implode( ', ', array_diff( array_keys( self::lookbacks() ), array( self::ALL_HISTORY ) ) ) ) );
				}
			} elseif ( 'leads.spend_steps' === $path ) {
				$steps = self::clean_steps( $v );
				if ( $steps ) {
					ZDZ_Identity_Pack::plan_option( $plan, $path, self::STEPS_OPTION, implode( ', ', $steps ) );
				} else {
					$plan['refused'][] = array( 'path' => $path, 'why' => __( 'Four different amounts, largest first.', 'zorderz' ) );
				}
			} elseif ( 'leads.crm_territory_field' === $path ) {
				$name = is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
				if ( '' !== $name ) {
					ZDZ_Identity_Pack::plan_option( $plan, $path, self::FIELD_OPTION, $name );
				} else {
					$plan['refused'][] = array( 'path' => $path, 'why' => __( 'The name of a field in the CRM.', 'zorderz' ) );
				}
			} elseif ( in_array( $path, self::PACK, true ) ) {
				$rows = array();
				foreach ( is_array( $v ) ? $v : array( $v ) as $row ) {
					$row = is_scalar( $row ) ? sanitize_text_field( (string) $row ) : '';
					if ( '' !== $row ) {
						$rows[] = $row;
					}
				}
				if ( $rows ) {
					ZDZ_Identity_Pack::plan_option( $plan, $path, 'leads.excluded_companies' === $path ? self::EXCLUDED_OPTION : self::LINES_OPTION, implode( "\n", $rows ) );
				} else {
					$plan['refused'][] = array( 'path' => $path, 'why' => __( 'A list of words.', 'zorderz' ) );
				}
			}
		}
		return $plan;
	}
}

add_filter( 'zdz_identity_pack_consumers', array( 'ZL_Choices', 'register_pack' ) );
