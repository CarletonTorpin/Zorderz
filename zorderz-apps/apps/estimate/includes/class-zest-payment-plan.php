<?php
/**
 * ZEST_Payment_Plan - the payment schedule of an estimate, worked out by fixed rules.
 *
 * Which estimates get a schedule is the business's: option zest_payment_schedule (rules.yml
 * `estimates.payment_schedule`), Core default empty = no estimate gets one.
 *
 *   groups     [ { id, label?, names?: [words], price_book_family?: key } ] - a line belongs to the first group whose
 *              words are in the line's NAME (whole words; "not <word>" / "non-<word>" never counts), or that is a line
 *              of the price book family (ZDZ_Price_Book::is_family_line: the name, or the sub-line where the family
 *              says so; notes are never read). The ids are what the customer-agreements app knows as lead-time groups.
 *   deposit    { at_limit: true } the most the deposit limit allows (ZEST_Deposit_Limit), or { percent?, fixed_cents? }
 *              the business's own rule (the smaller of the two), never over the limit. No rule: no schedule.
 *   parts      [ { percent | fixed_cents, when, words? } ... { rest: true, when, words? } ] - two to six payments in place of
 *              the deposit and the rest. A percent is of the whole price. when: approve, sign or start (before any work is
 *              done), half, done; words are the business's own for it. What is asked before the work, all of it together, is
 *              never over the limit: what the limit takes off goes to the last payment, which is always the rest.
 *   every      true: every estimate with a price has a schedule, whatever is on it.
 *
 * Typed on Zorderz -> Settings ("When you are paid") or given by an Identity Pack.
 *
 * An estimate with any line in a group is ONE job: a deposit when the customer signs the agreement, the rest when the
 * work is done; the deposit is worked out on the whole price.
 *
 *   contract    the billing system's saved total (amount). Tax is worked out the way the billing system does it: a line's
 *               tax is the line x (1 - the document discount) x its rate, summed per tax and rounded once (tax_rows(), the
 *               one place taxes are added up); a negative line takes nothing off another line's tax, unless the app itself
 *               put a tax on it (ZEST_Tax). A tax typed as a priced line is tax too. Prices with the tax inside are the
 *               whole price as they stand.
 *   deposit     on the deposit reader's pre-tax price (ZEST_Deposit_Rule::base), in whole dollars where the limit says so.
 *   balance     the contract amount less the deposit, due when the work is done (the cents land here).
 *   the check   the price is above $0; the lines, the discount and the tax add up to the billing system's total to the
 *               cent; the deposit is within the limit on the price worked out here too; no line charges a deposit or
 *               credits money already paid (the schedule could not say what is owed). A failure means no schedule.
 *
 * Pure but for reading its two settings. Whole cents throughout; the same estimate always gives the same schedule.
 * When the document has no saved total yet (a write about to happen), its own sum is the total ('predicted').
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-exact.php';

final class ZEST_Payment_Plan {

	/** The rules' version, sent to the agreements app with each schedule (schedule.plan_version). */
	const VERSION = '1';
	const VERSION_PARTS = '2';
	const OPT     = 'zest_payment_schedule';

	/** When a payment is due; the first three are before any work is done, which is what a deposit limit is about. */
	const WHENS     = array( 'approve', 'sign', 'start', 'half', 'done' );
	const BEFORE    = array( 'approve', 'sign', 'start' );
	const PARTS_MAX = 6;

	/** @var array|null the configuration in force (tests set it). */
	private static $config = null;

	public static function set_config( ?array $c ): void {
		self::$config = $c;
	}

	public static function config(): array {
		if ( null !== self::$config ) {
			return self::$config;
		}
		$c = function_exists( 'get_option' ) ? get_option( self::OPT, array() ) : array();
		if ( function_exists( 'apply_filters' ) ) {
			$c = apply_filters( 'zest_payment_schedule', $c );
		}
		return is_array( $c ) ? $c : array();
	}

	/** A group's word as lines are read for it: letters of any alphabet, digits, spaces and hyphens, small, up to 40; '' for anything else. */
	public static function clean_name( $w ): string {
		$w = trim( is_scalar( $w ) ? (string) $w : '' );
		$w = function_exists( 'mb_strtolower' ) ? mb_strtolower( $w, 'UTF-8' ) : strtolower( $w );
		return 1 === preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} \-]{0,39}\z/u', $w ) ? $w : '';
	}

	/** The groups, cleaned: [ { id, label, names: [regex], family } ]. */
	public static function groups(): array {
		$out = array();
		foreach ( (array) ( self::config()['groups'] ?? array() ) as $g ) {
			$id = is_array( $g ) ? strtolower( trim( (string) ( $g['id'] ?? '' ) ) ) : '';
			if ( ! preg_match( '/^[a-z0-9][a-z0-9_\-]{0,39}$/', $id ) ) {
				continue;
			}
			$words = array();
			foreach ( (array) ( $g['names'] ?? array() ) as $w ) {
				$w = self::clean_name( $w );
				if ( '' !== $w ) {
					$words[] = str_replace( array( ' ', '\\-' ), array( '[\s\-]*', '[\s\-]*' ), preg_quote( $w, '/' ) );
				}
			}
			$out[] = array(
				'id'     => $id,
				'label'  => '' !== trim( (string) ( $g['label'] ?? '' ) ) ? (string) $g['label'] : $id,
				'names'  => $words,
				'family' => is_string( $g['price_book_family'] ?? null ) ? (string) $g['price_book_family'] : '',
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the parts */

	/**
	 * Parts as typed or as a pack gives them, checked: { parts, why }. A part: { percent | fixed_cents | rest: true, when,
	 * words }; the last is the rest, whatever stands there. Percents alone must come to 100. [] and '' for no parts at all.
	 */
	public static function check_parts( $v ): array {
		$bad  = static function ( string $why ): array { return array( 'parts' => array(), 'why' => $why ); };
		$rows = is_array( $v ) ? array_values( $v ) : array();
		if ( ! $rows ) {
			return $bad( is_array( $v ) ? '' : __( 'The payments are a list.', 'zorderz' ) );
		}
		if ( count( $rows ) < 2 || count( $rows ) > self::PARTS_MAX ) {
			/* translators: %d: a number of payments */
			return $bad( sprintf( __( 'A schedule has 2 to %d payments.', 'zorderz' ), self::PARTS_MAX ) );
		}
		$out  = array();
		$sum  = 0;       // the percents, in hundredths
		$only = true;    // nothing but percents
		$last = count( $rows ) - 1;
		foreach ( $rows as $i => $r ) {
			$when  = is_array( $r ) && is_scalar( $r['when'] ?? null ) ? strtolower( trim( (string) $r['when'] ) ) : '';
			$words = is_array( $r ) && is_scalar( $r['words'] ?? null ) ? rtrim( trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', (string) $r['words'] ) ), '. ' ) : '';
			if ( ! in_array( $when, self::WHENS, true ) ) {
				/* translators: %d: which payment */
				return $bad( sprintf( __( 'Payment %d needs a time: approve, sign, start, half, or done.', 'zorderz' ), $i + 1 ) );
			}
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $words ) : strlen( $words ) ) > 100 || 1 === preg_match( '/[{}]/', $words ) ) {
				/* translators: %d: which payment */
				return $bad( sprintf( __( 'Payment %d: the words for when it is due are one line of up to 100 characters.', 'zorderz' ), $i + 1 ) );
			}
			$p = $r['percent'] ?? null;
			$c = $r['fixed_cents'] ?? null;
			$p = is_numeric( $p ) && (float) $p > 0 && (float) $p <= 100 ? (int) round( (float) $p * 100 ) : 0;
			$c = is_numeric( $c ) && (int) $c > 0 ? (int) $c : 0;
			if ( $i < $last && ( 0 === $p ) === ( 0 === $c ) ) {
				/* translators: %d: which payment */
				return $bad( sprintf( __( 'Payment %d needs a percent of the price or an amount, one of the two.', 'zorderz' ), $i + 1 ) );
			}
			$sum  += $p;
			$only  = $only && 0 === $c;
			$out[] = ( $i === $last ? array( 'rest' => true ) : ( $p > 0 ? array( 'percent' => $p / 100 ) : array( 'fixed_cents' => $c ) ) ) + array( 'when' => $when ) + ( '' !== $words ? array( 'words' => $words ) : array() );
			if ( $i === $last && $p > 0 && $only && 10000 !== $sum ) {
				/* translators: %s: a number */
				return $bad( sprintf( __( 'The payments come to %s percent of the price, not 100.', 'zorderz' ), self::qty( $sum / 100 ) ) );
			}
		}
		if ( $only && $sum > 10000 ) {
			/* translators: %s: a number */
			return $bad( sprintf( __( 'The payments come to %s percent of the price, not 100.', 'zorderz' ), self::qty( $sum / 100 ) ) );
		}
		return array( 'parts' => $out, 'why' => '' );
	}

	/** The business's own payments, or [] for a deposit and the rest. */
	public static function parts(): array {
		return self::check_parts( self::config()['parts'] ?? array() )['parts'];
	}

	/** Has this business a schedule at all: work that gets one? */
	public static function any(): bool {
		return ! empty( self::config()['every'] ) || (bool) self::groups();
	}

	/** Does the schedule speak of an agreement the customer signs? */
	public static function needs_agreement(): bool {
		$parts = self::parts();
		return ! $parts || in_array( 'sign', array_column( $parts, 'when' ), true );
	}

	/**
	 * The payments of a job of this price: [ { cents, when, words, before } ], none of nothing. What is due before the work
	 * comes to no more than the limit on the price before tax.
	 */
	public static function split( array $parts, int $total, int $pretax ): array {
		$lim   = ZEST_Deposit_Limit::active() ? ZEST_Deposit_Limit::cap_cents( $pretax ) : null;
		$whole = ZEST_Deposit_Limit::active() && ZEST_Deposit_Limit::get()['whole'];
		$left  = max( 0, $total );
		$out   = array();
		foreach ( $parts as $i => $p ) {
			$before = in_array( $p['when'], self::BEFORE, true );
			$last   = $i === count( $parts ) - 1;
			$c      = $last ? $left : min( $left, isset( $p['fixed_cents'] ) ? (int) $p['fixed_cents'] : ZEST_Exact::round( max( 0, $total ), (int) round( (float) ( $p['percent'] ?? 0 ) * 100 ), 10000, self::unit() ) );
			if ( $before && ! $last ) {
				$c   = null === $lim ? $c : min( $c, $lim );
				$c   = $whole || ZEST_Deposit_Limit::no_cents() ? intdiv( $c, 100 ) * 100 : $c;
				$lim = null === $lim ? null : $lim - $c;
			}
			$left -= $c;
			if ( $c > 0 ) {
				$out[] = array( 'cents' => $c, 'when' => $p['when'], 'words' => (string) ( $p['words'] ?? '' ), 'before' => $before );
			}
		}
		return $out;
	}

	/** What a split asks before the work, in cents. */
	private static function before( array $split ): int {
		return (int) array_sum( array_column( array_filter( $split, static function ( $p ) { return $p['before']; } ), 'cents' ) );
	}

	/* ------------------------------------------------------------------ lines */

	private static function cents( $v ): int {
		if ( is_array( $v ) ) {
			$v = $v['amount'] ?? 0;
		}
		return is_numeric( $v ) ? (int) round( (float) $v * 100 ) : 0;
	}

	/** "1" for 1, "2.5" for 2.5, as the billing system and the sale form print a quantity. */
	public static function qty( float $q ): string {
		$s = rtrim( rtrim( number_format( $q, 4, '.', '' ), '0' ), '.' );
		return '' === $s || '-0' === $s ? '0' : $s;
	}

	/**
	 * One line, in any shape the app passes around (a billing line {name, description, qty, unit_cost}; an engine item
	 * {description, sub_description, quantity, unit_price}), as [ name, sub-line, qty, cents, taxes [ [name, thousandths of
	 * a percent] ], the line in billing shape ]. null for junk.
	 */
	public static function line( $l ): ?array {
		if ( ! is_array( $l ) ) {
			return null;
		}
		if ( array_key_exists( 'name', $l ) ) {
			$name = (string) $l['name'];
			$sub  = (string) ( $l['full_description'] ?? $l['description'] ?? '' );
		} else {
			$name = (string) ( $l['description'] ?? '' );
			$sub  = (string) ( $l['sub_description'] ?? '' );
		}
		$q    = $l['qty'] ?? ( $l['quantity'] ?? 1 );
		$q    = is_numeric( $q ) ? (float) $q : 1.0;
		$unit = $l['unit_cost'] ?? ( $l['rate'] ?? ( $l['unit_price'] ?? 0 ) );
		$rate = is_array( $unit ) ? ( $unit['amount'] ?? 0 ) : $unit;
		$rate = is_numeric( $rate ) && abs( round( (float) $rate, 2 ) - (float) $rate ) > 0.00001 ? (float) $rate * 100 : self::cents( $unit );   // 0.125 a piece is 12.5 cents: a thousand of them are 125.00
		$own  = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::wire( $l ) : array();   // the app's own tax on the line, as the billing system has one
		$tax  = array();
		$l   += $own;
		foreach ( array( 1, 2 ) as $k ) {
			$tn = trim( (string) ( $l[ 'taxName' . $k ] ?? '' ) );
			$tr = $l[ 'taxAmount' . $k ] ?? null;
			if ( '' !== $tn && is_numeric( $tr ) && (float) $tr > 0 ) {
				$tax[] = array( $tn, (int) round( (float) $tr * 1000 ) );   // "7.75" (percent) -> 7750
			}
		}
		$bl = array_key_exists( 'unit_cost', $l ) && array_key_exists( 'name', $l ) ? $l
			: array( 'name' => $name, 'description' => $sub, 'qty' => self::qty( $q ), 'unit_cost' => array( 'amount' => is_array( $unit ) ? ( $unit['amount'] ?? 0 ) : $unit ) ) + $own;
		return array( $name, $sub, $q, self::whole( round( $q * $rate, 6 ) ), $tax, $bl );
	}

	/** An amount in cents, rounded as the business's currency is paid: to the cent, or to the whole unit where there are none. */
	private static function whole( float $cents ): int {
		return ZEST_Deposit_Limit::no_cents() ? 100 * (int) round( $cents / 100 ) : (int) round( $cents );
	}

	/* ------------------------------------------------------------------ groups */

	/** The group of one line by its own words: a group id, or ''. */
	public static function family( string $name, string $sub ): string {
		$n = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		foreach ( self::groups() as $g ) {
			foreach ( $g['names'] as $w ) {
				$as    = 1 === preg_match( '/[^\x00-\x7F]/', $w ) ? 'iu' : 'i';   // a word with letters beyond a to z is read as text, not bytes
				$clean = (string) preg_replace( '/\b(?:non|not)[\s\-]*(?:' . $w . ')/' . $as, ' ', $n );
				if ( preg_match( '/\b(?:' . $w . ')\b/' . $as, $clean ) ) {
					return $g['id'];
				}
			}
			if ( '' !== $g['family'] && class_exists( 'ZDZ_Price_Book' ) && method_exists( 'ZDZ_Price_Book', 'is_family_line' )
				&& ZDZ_Price_Book::is_family_line( $g['family'], $name, $sub ) ) {
				return $g['id'];
			}
		}
		return '';
	}

	/** The groups on an estimate, in the configured order. */
	public static function families( array $lines ): array {
		$seen = array();
		foreach ( $lines as $l ) {
			$p = self::line( $l );
			if ( null === $p ) {
				continue;
			}
			$f = self::family( $p[0], $p[1] ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- self::family() is a method of this class, not the removed fam extension
			if ( '' !== $f ) {
				$seen[ $f ] = true;
			}
		}
		$out = array();
		foreach ( self::groups() as $g ) {
			if ( isset( $seen[ $g['id'] ] ) ) {
				$out[] = $g['id'];
			}
		}
		return $out;
	}

	public static function in_scope( array $lines ): bool {
		return self::covered( $lines, self::families( $lines ) ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- self::families() is a method of this class, not the removed fam extension
	}

	/** Does an estimate with these lines and groups get a schedule: one of its lines is in a group, or every estimate with a price does? */
	private static function covered( array $lines, array $fams ): bool {
		if ( $fams || empty( self::config()['every'] ) ) {
			return (bool) $fams;
		}
		$sum = 0;
		foreach ( $lines as $l ) {
			$p    = self::line( $l );
			$sum += null === $p ? 0 : $p[3];
		}
		return $sum > 0;
	}

	/** [ [ family, units ] ]: units = the summed quantity of the group's priced lines (for the agreement's dates). */
	public static function family_units( array $lines ): array {
		$fams  = self::families( $lines ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- self::families() is a method of this class, not the removed fam extension
		$units = array_fill_keys( $fams, 0.0 );
		foreach ( $lines as $l ) {
			$p = self::line( $l );
			if ( null === $p || $p[3] <= 0 ) {
				continue;
			}
			$f = self::family( $p[0], $p[1] ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- self::family() is a method of this class, not the removed fam extension
			if ( '' !== $f && isset( $units[ $f ] ) ) {
				$units[ $f ] += $p[2];
			}
		}
		$out = array();
		foreach ( $fams as $f ) {
			$out[] = array( 'family' => $f, 'units' => (int) round( $units[ $f ] ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ money */

	/** 50000 -> "$500", 123450 -> "$1,234.50" ("€1.234,50"), in the business's money and number format; the deposit limit's own words. */
	public static function money( int $c ): string {
		return ( $c < 0 ? '-' : '' ) . ZEST_Deposit_Limit::money( abs( $c ) );
	}

	/** The smallest sum of the business's currency in hundredths: 1, or 100 where it has no cents. */
	private static function unit(): int {
		return ZEST_Deposit_Limit::no_cents() ? 100 : 1;
	}

	/**
	 * The taxes of a document, one row for each tax and percent: [ [ name, thousandths of a percent, net cents it is on, tax
	 * cents ] ], in the order they first stand on a line. Pure but for the currency's cents.
	 *
	 * THE ROUNDING. Every line's share of the document discount comes off it, what is on the lines of one tax is added up
	 * unrounded, and the sum is rounded once (ZEST_Exact, exact at any sum), half up, to what the currency is paid in. So 3 lines of 0.10 at 5 percent carry
	 * 0.02 (0.015 rounded), not 0.03 (0.005 rounded three times).
	 *
	 * With the tax inside ($inside), a line of gross G with taxes that come to R percent has G x r / (100 + R) of each in it.
	 *
	 * @param array $taxed    [ cents, [ [ name, thousandths ] ] ] of each line that carries a tax (money off is below 0).
	 * @param int   $sub      every line of the document added up.
	 * @param int   $discount the whole-document discount in cents.
	 * @param int   $dv_bp    the same as hundredths of a percent, where it is a percent.
	 */
	public static function tax_rows( array $taxed, int $sub = 0, int $discount = 0, int $dv_bp = 0, bool $inside = false ): array {
		$less = $dv_bp > 0 ? array( array( 10000 - $dv_bp, 10000 ) ) : ( $discount > 0 && $sub > 0 ? array( array( $sub - $discount, $sub ) ) : array() );
		$sums = array();   // what the lines of one tax come to; with the tax inside, apart for each percent that is in such a price
		$rows = array();
		foreach ( $taxed as $t ) {
			$all = 100000 + ( $inside ? array_sum( array_column( $t[1], 1 ) ) : 0 );
			foreach ( $t[1] as $tx ) {
				$key                  = strtolower( $tx[0] ) . '|' . $tx[1];
				$rows[ $key ]         = $rows[ $key ] ?? array( $tx[0], $tx[1], 0, 0 );
				$sums[ $key ][ $all ] = ( $sums[ $key ][ $all ] ?? 0 ) + $t[0];
			}
		}
		foreach ( $sums as $key => $by ) {
			foreach ( array( 2 => 100000, 3 => $rows[ $key ][1] ) as $at => $of ) {   // the net, and the tax on it
				$whole = 0;
				$over  = 0.0;
				foreach ( $by as $all => $sum ) {
					list( $w, $o ) = ZEST_Exact::parts( $sum, array_merge( $less, array( array( $of, $all ) ) ) );
					$whole        += $w;
					$over         += $o;
				}
				$rows[ $key ][ $at ] = ZEST_Exact::settle( $whole, $over, self::unit() );   // rounded once: 159.495 of a currency without cents is 159, not 159.50 and then 160
			}
		}
		return array_values( $rows );
	}

	/**
	 * The deposit on this pre-tax price by the business's rule, never over the limit; null when no rule says one. With payments
	 * of the business's own it is what they ask before the work, on a whole price of $total (the pre-tax one when not said).
	 */
	public static function deposit_for( int $pretax, ?int $total = null ): ?int {
		$parts = self::parts();
		if ( $parts ) {
			return self::before( self::split( $parts, $total ?? $pretax, $pretax ) );
		}
		$rule = (array) ( self::config()['deposit'] ?? array() );
		$lim  = ZEST_Deposit_Limit::active() ? ZEST_Deposit_Limit::cap_cents( $pretax ) : null;
		if ( ! empty( $rule['at_limit'] ) ) {
			return $lim;
		}
		$own = null;
		if ( isset( $rule['percent'] ) && is_numeric( $rule['percent'] ) && (float) $rule['percent'] >= 0 ) {
			$own = ZEST_Exact::floor( max( 0, $pretax ), (int) round( (float) $rule['percent'] * 100 ), 10000 );
		}
		if ( isset( $rule['fixed_cents'] ) && is_numeric( $rule['fixed_cents'] ) && (int) $rule['fixed_cents'] >= 0 ) {
			$own = null === $own ? (int) $rule['fixed_cents'] : min( $own, (int) $rule['fixed_cents'] );
		}
		if ( null === $own ) {
			return null;
		}
		if ( ! empty( $rule['whole_dollars'] ) || ZEST_Deposit_Limit::no_cents() || ( ZEST_Deposit_Limit::active() && ZEST_Deposit_Limit::get()['whole'] ) ) {
			$own = intdiv( $own, 100 ) * 100;
		}
		return null === $lim ? $own : min( $own, $lim );
	}

	/* ------------------------------------------------------------------ the plan */

	/**
	 * The schedule of an estimate (or invoice) as it is saved, or as it is about to be written (no 'amount'):
	 * [ in_scope, families, ok, why[] (with figures), why_plain[] (no figures), predicted, lines_cents, discount_cents,
	 *   pretax_cents, tax_cents, total_cents (the contract amount), deposit_cents, balance_cents, version ]; and with payments of
	 * the business's own `parts` (split()): deposit_cents is then what they ask before the work, balance_cents the rest.
	 */
	public static function build( array $doc ): array {
		$raw  = array_values( (array) ( $doc['lines'] ?? array() ) );
		$fams = self::families( $raw ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- self::families() is a method of this class, not the removed fam extension
		$out  = array(
			'in_scope' => self::covered( $raw, $fams ), 'families' => $fams, 'ok' => false, 'why' => array(), 'why_plain' => array(),
			'predicted' => ! array_key_exists( 'amount', $doc ), 'lines_cents' => 0, 'discount_cents' => 0, 'pretax_cents' => 0,
			'tax_cents' => 0, 'total_cents' => 0, 'deposit_cents' => 0, 'balance_cents' => 0, 'version' => self::VERSION,
		);
		if ( ! $out['in_scope'] ) {
			$out['why'][] = $out['why_plain'][] = 'none of its lines is in a group that has a payment schedule';
			return $out;
		}

		$sub    = 0;        // every line, as the billing system's subtotal
		$job    = 0;        // the work: every line but tax typed as a line
		$taxl   = 0;        // tax typed as a priced line
		$locked = false;    // a deposit charge or a credit for money already paid
		$taxed  = array();  // [ cents, taxes ] of each line with a tax
		$bl     = array();  // billing-shape lines, for the deposit reader
		$signed = ! empty( $doc['tax_marked'] ) || ( class_exists( 'ZEST_Tax' ) && ZEST_Tax::on() );   // a line that takes money off takes its tax off too
		foreach ( $raw as $l ) {
			$p = self::line( $l );
			if ( null === $p ) {
				continue;
			}
			$c    = $p[3];
			$bl[] = $p[5];
			$sub += $c;
			if ( ( $c > 0 && ZEST_Deposit_Rule::deposit_line( $p[5] ) ) || ( $c < 0 && ZEST_Deposit_Rule::credit_line( $p[5] ) ) ) {
				$locked = true;
				continue;
			}
			if ( $c > 0 && ZEST_Deposit_Rule::tax_line( $p[5] ) ) {
				$taxl += $c;
			} else {
				$job += $c;
			}
			if ( $p[4] && ( $c > 0 || ( $c < 0 && $signed ) ) ) {
				$taxed[] = array( $c, $p[4] );
			}
		}
		$taxl += self::cents( $doc['own_tax'] ?? 0 );        // the tax and the shipping an estimate from another program came with
		$job  += self::cents( $doc['own_shipping'] ?? 0 );

		// the whole-document discount (discount_value is a percent; discount_total its money, negative)
		$dv_bp = is_numeric( $doc['discount_value'] ?? null ) ? (int) round( (float) $doc['discount_value'] * 100 ) : 0;
		$dt    = abs( self::cents( $doc['discount_total'] ?? 0 ) );
		if ( ! $out['predicted'] && $dt > 0 ) {
			$discount = $dt;
		} elseif ( $dv_bp > 0 && $sub > 0 ) {
			$discount = ZEST_Exact::round( $sub, $dv_bp, 10000, self::unit() );
		} else {
			$discount = $dt;
		}

		// line taxes: line x (1 - discount) x rate, summed per tax, rounded once
		$tax_l = (int) array_sum( array_column( self::tax_rows( $taxed, $sub, $discount, $dv_bp ), 3 ) );

		$pretax = $job - $discount;
		$tax    = $taxl + $tax_l;
		$ours   = $pretax + $tax;
		$total  = $out['predicted'] ? $ours : self::cents( $doc['amount'] ?? 0 );

		// the deposit reader's own price, never worked out again
		$bdoc          = $doc;
		$bdoc['lines'] = $bl;
		if ( $out['predicted'] ) {
			$bdoc['amount']         = number_format( $total / 100, 2, '.', '' );
			$bdoc['discount_total'] = number_format( -$discount / 100, 2, '.', '' );
		}
		$base    = ZEST_Deposit_Rule::base( $bdoc );
		$parts   = self::parts();
		$split   = $parts ? self::split( $parts, $total, $base ) : array();
		$dep     = $parts ? self::before( $split ) : self::deposit_for( $base );
		$deposit = null === $dep ? 0 : $dep;

		$out = array_merge( $out, array(
			'lines_cents' => $sub, 'discount_cents' => $discount, 'pretax_cents' => $pretax, 'tax_cents' => $tax,
			'total_cents' => $total, 'deposit_cents' => $deposit, 'balance_cents' => $total - $deposit,
		) );
		if ( $parts ) {
			$out['parts']   = $split;
			$out['version'] = self::VERSION_PARTS;
		}

		$why = array();
		if ( null === $dep ) {
			$why[] = array( 'no deposit rule is set for this business', 'no deposit rule is set for this business' );
		}
		if ( $locked ) {
			$why[] = array( 'it has a line for a deposit charge or for money already paid', 'it has a line for a deposit charge or for money already paid' );
		}
		if ( $total <= 0 ) {
			$why[] = array( 'its price is ' . self::money( 0 ) . ' or less', 'it has no price yet' );
		} elseif ( $pretax <= 0 ) {
			$why[] = array( 'its price before tax can\'t be worked out', 'its price before tax can\'t be worked out' );
		}
		if ( ! $locked && $total > 0 && $ours !== $total ) {
			$why[] = array( 'its lines, discount, and tax add up to ' . self::money( $ours ) . ', but the billing system\'s total is ' . self::money( $total ),
				'its lines, discount, and tax don\'t add up to the billing system\'s total' );
		}
		if ( $deposit < 0 || ( ZEST_Deposit_Limit::active() && null !== ZEST_Deposit_Limit::limit_cents( max( 0, $pretax ) ) && $deposit > ZEST_Deposit_Limit::cap_cents( max( 0, $pretax ) ) ) ) {
			$why[] = array( 'its deposit would be over the deposit limit', 'its deposit would be over the deposit limit' );
		}
		foreach ( $why as $w ) {
			$out['why'][]       = $w[0];
			$out['why_plain'][] = $w[1];
		}
		$out['ok'] = ! $why;
		if ( ! $out['ok'] ) {
			$out['deposit_cents'] = 0;
			$out['balance_cents'] = 0;
		}
		return $out;
	}
}
