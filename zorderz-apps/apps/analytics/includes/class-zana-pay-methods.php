<?php
/**
 * ZANA_Pay_Methods — payments received, by how they were paid: "Payments by method this month", "How much came in by
 * check in June?", "How many card payments did we get this year?". Answered from the ledger's copy of the billing system's
 * payments; no model.
 *
 *   - a payment counts on the day it is dated, whichever invoice it is for. A credit applied to an invoice is no money
 *     received: it is said apart and never in a sum.
 *   - the methods are the billing system's own payment types. People ask for some in other words ("card" for a card's
 *     brand, "bank transfer"); a business that calls one something else says so (option zana_pay_method_names, Zorderz →
 *     Chat, or the Identity Pack's rules.yml ledger.pay_methods): "Quick transfer = Bank Transfer".
 *
 * Who: company rights (ZANA_Ledger_Access), never the shared device or Demo Mode. Only for days the payments copy holds.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Pay_Methods extends ZANA_Ledger_Answers {

	/** What the business calls the billing system's payment types: lines "its word = the billing system's type". */
	const OPTION = 'zana_pay_method_names';

	/** Methods people ask for in a word that names several types: the word => [ how it is asked, which types it means ]. */
	const KINDS = array(
		'card'     => array( '/\b(?:(?:credit|debit)[- ]?)?cards?\b/', '/\b(?:visa|master ?card|amex|american express|discover|diners|jcb|maestro|credit card|debit|card)\b/' ),
		'check'    => array( '/\b(?:checks?|cheques?)\b/', '/\b(?:check|cheque)\b/' ),
		'cash'     => array( '/\bcash\b/', '/\bcash\b/' ),
		'transfer' => array( '/\b(?:(?:bank|wire|direct) ?(?:transfers?|deposits?)|transfers?|wires?|ach|eft)\b/', '/\b(?:transfer|wire|ach|eft|direct deposit)\b/' ),
	);

	/** Injected in tests: the coverage of the payments copy. */
	public static $coverage = null;

	public static function init(): void {
		add_filter( 'zana_quick_routes', array( __CLASS__, 'quick_routes' ) );
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 17, 4 );
	}

	public static function quick_routes( $routes ) {
		$routes   = is_array( $routes ) ? $routes : array();
		$routes[] = function ( $q, $uid ) {
			$a = ZANA_Pay_Methods::route( (string) $q, (int) $uid, true );
			return null === $a ? null : array( 'ledger', $a );
		};
		return $routes;
	}

	/* ─────────────────────────── the business's names ─────────────────────────── */

	/** "Quick transfer = Bank Transfer", one a line, as [ name => type ]. */
	public static function names(): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', function_exists( 'get_option' ) ? (string) get_option( self::OPTION, '' ) : '' ) as $l ) {
			$p = array_map( array( 'ZANA_Ledger_Rules', 'label' ), explode( '=', $l, 2 ) );
			if ( 2 === count( $p ) && '' !== $p[0] && '' !== $p[1] ) {
				$out[ $p[0] ] = $p[1];
			}
		}
		return array_slice( $out, 0, 30, true );
	}

	/** The setting as it is kept: only lines that name a method and a type. */
	public static function sanitize( $v ): string {
		$out = array();
		foreach ( is_array( $v ) ? $v : preg_split( '/\r\n|\r|\n/', (string) $v ) as $k => $l ) {
			$p = array_map( array( 'ZANA_Ledger_Rules', 'label' ), is_string( $k ) ? array( $k, $l ) : explode( '=', (string) $l, 2 ) );
			if ( 2 === count( $p ) && '' !== $p[0] && '' !== $p[1] && false === strpos( $p[0], '=' ) ) {
				$out[ strtolower( $p[0] ) ] = $p[0] . ' = ' . $p[1];
			}
		}
		return implode( "\n", array_slice( array_values( $out ), 0, 30 ) );
	}

	/** How a payment type is written in an answer: the business's own word for it, else the billing system's. */
	private static function said( string $type ): string {
		$type = trim( $type );
		if ( '' === $type ) {
			return __( '(no method written)', 'zorderz' );
		}
		foreach ( self::names() as $name => $t ) {
			if ( strtolower( $t ) === strtolower( $type ) && strtolower( $name ) !== strtolower( $type ) ) {
				return $name . ' (' . $type . ')';
			}
		}
		return $type;
	}

	/* ─────────────────────────── the question ─────────────────────────── */

	/** The methods a question (norm()) names, taken out of it: [ word in the answer => pattern for the types it means ]. */
	private static function methods_cut( string &$m ): array {
		$out = array();
		foreach ( self::names() as $name => $type ) {
			if ( ZANA_Ledger_Rules::has_phrase( $m, ZANA_Ledger_Rules::fold( $name ) ) ) {
				$out[ $name ] = '/^' . preg_quote( strtolower( $type ), '/' ) . '$/';
				$m            = (string) preg_replace( '/(?:\b(?:by|with|in|via|through) )?' . preg_quote( ZANA_Ledger_Rules::fold( $name ), '/' ) . '/u', ' ', $m );
			}
		}
		foreach ( self::KINDS as $word => $k ) {
			if ( self::cut( $m, '/(?:\b(?:by|with|in|via|through) (?:an? )?)?' . substr( $k[0], 1 ) ) ) {
				$out[ $word ] = $k[1];
			}
		}
		return $out;
	}

	/** Is this a whole question about payments received? { methods, by, count, period } or null. */
	public static function detect( string $question ): ?array {
		$m = self::norm( $question );
		if ( '' === $m || strlen( $m ) > 200 || preg_match( self::WE_PAY, $m ) || preg_match( '/\b(?:we|i) (?:paid|pay|owe)\b|\b(?:commissions?|vendors?|suppliers?|payroll|invoices?|estimates?|quotes?|overdue|unpaid|owed)\b/', $m ) ) {
			return null;
		}
		$rest = ' ' . $m . ' ';
		$by   = (bool) self::cut( $rest, '/\b(?:by|per|each|which|what) (?:payment )?(?:methods?|types?|kinds?)(?: of payments?)?\b|\bpayment (?:methods?|types?)\b|\bmethods? of payment\b|\bhow (?:do|did|have|are) (?:our |the )?(?:customers?|clients?|people|they) (?:pay|paid|paying)(?: us)?\b/' );
		$meth = self::methods_cut( $rest );
		$got  = (bool) self::cut( $rest, '/\bpayments?\b|\b(?:did|have|has|do) (?:we|i|customers?|people) (?:collect(?:ed)?|receive[d]?|take[n]?(?: in)?|get|got(?:ten)?|bring in)\b|\b(?:we|customers?|people) (?:collected|received|took in|paid(?: us)?|got)\b|\b(?:came|come|coming|has come) in\b|\b(?:collected|received|taken in|paid(?: to us)?)\b|\bdid (?:customers?|people) pay\b/' );
		if ( ! $by && ! $got && ! $meth ) {
			return null;
		}
		if ( ! $got && $meth && ! $by ) {
			return null;   // "cash", "the card reader": a method alone is no question about payments
		}
		$count = (bool) self::cut( $rest, '/\b(?:how many|number of|count(?: of)?)\b/' );
		$all   = (bool) self::cut( $rest, '/\ball[- ]time\b|\bever\b|\bin total\b|\bso far\b(?! this| in)/' );
		$p     = ZANA_Ledger_Periods::period_in( trim( $rest ) );
		if ( false === $p ) {
			return null;
		}
		$rest = self::strip_period_words( $rest );
		$left = trim( (string) preg_replace( '/[\s,.\'-]+/', ' ', (string) preg_replace( '/\b(?:how|much|many|what|was|were|is|are|the|a|an|of|our|we|us|you|in|on|by|with|via|through|from|for|to|did|do|does|have|has|had|total|totals|sum|amount|money|show|me|give|tell|list|please|break|down|breakdown|split|split up|and|or|all|get|got|customers?|clients?|people|that|there|so|far|vs|receive|received|each|much|dollars?|euros?|pounds?|worth|value)\b/', ' ', $rest ) ) );
		if ( '' !== $left ) {
			return null;   // a name, a town, a product: not this reader's
		}
		if ( null === $p && ! $all ) {
			$today = ZANA_Ledger_Periods::today();
			$p     = array( substr( $today, 0, 4 ) . '-01-01', $today, substr( $today, 0, 4 ) . ' so far' );
		}
		return array( 'methods' => $meth, 'by' => $by, 'count' => $count, 'period' => $p );
	}

	/* ─────────────────────────── the figures ─────────────────────────── */

	/** Does the payments copy hold every day of this period, and is it current? */
	private static function holds( $p ): bool {
		if ( is_array( self::$coverage ) ) {
			$c = self::$coverage;
		} else {
			$c = (array) ( ZANA_Ledger::coverage()['payments'] ?? array() );
		}
		$t = strtotime( (string) ( $c['last_ok'] ?? '' ) . ' UTC' );
		if ( ! $t || $t < ZANA_Ledger_Periods::now() - self::FRESH_HOURS * 3600 ) {
			return false;
		}
		return ! empty( $c['complete'] ) || ( null !== $p && (int) ( $c['loaded_from'] ?? 0 ) > 0 && (int) $c['loaded_from'] <= (int) substr( $p[0], 0, 4 ) );
	}

	/** { value, n, types: type => { value, n }, credits: { value, n } } for a period (null: every payment on file). */
	public static function sums( $p ): array {
		$out = array( 'value' => 0.0, 'n' => 0, 'types' => array(), 'credits' => array( 'value' => 0.0, 'n' => 0 ) );
		foreach ( ZANA_Ledger_Figures::rows( 'payments', $p ) as $r ) {
			$a    = (float) ( $r['amount'] ?? 0 );
			$type = trim( (string) ( $r['pay_type'] ?? '' ) );
			if ( ZANA_Ledger_Figures::CREDIT_TYPE === strtolower( $type ) ) {
				$out['credits']['value'] += $a;
				$out['credits']['n']++;
				continue;
			}
			$k = strtolower( $type );
			if ( ! isset( $out['types'][ $k ] ) ) {
				$out['types'][ $k ] = array( 'type' => $type, 'value' => 0.0, 'n' => 0 );
			}
			$out['types'][ $k ]['value'] += $a;
			$out['types'][ $k ]['n']++;
			$out['value'] += $a;
			$out['n']++;
		}
		uasort( $out['types'], function ( $a, $b ) { return $b['value'] <=> $a['value']; } );
		return $out;
	}

	/** The answer, or null (not such a question, not for this person, or not days the copy holds). */
	public static function route( string $question, int $uid, bool $quick = false ): ?string {
		$f = self::detect( $question );
		if ( null === $f || ! ZANA_Ledger_Access::may( ZANA_Ledger_Access::context( $uid ), 'company' ) || ! self::holds( $f['period'] ) ) {
			return null;
		}
		$s    = self::sums( $f['period'] );
		$out  = array( '**' . ucfirst( __( 'payments received', 'zorderz' ) ) . ' · ' . self::when( $f['period'] ) . '**', '' );
		$rows = $s['types'];
		if ( $f['methods'] ) {
			$sum  = array( 'value' => 0.0, 'n' => 0 );
			$rows = array_filter( $rows, function ( $t, $k ) use ( $f ) {
				foreach ( $f['methods'] as $rx ) {
					if ( preg_match( $rx, (string) $k ) ) {
						return true;
					}
				}
				return false;
			}, ARRAY_FILTER_USE_BOTH );
			foreach ( $rows as $t ) {
				$sum['value'] += $t['value'];
				$sum['n']     += $t['n'];
			}
			$what  = implode( ' or ', array_keys( $f['methods'] ) );
			$out[] = $sum['n']
				? ( $f['count'] ? '**' . self::plural( $sum['n'], 'payment', 'payments' ) . ' by ' . self::cell( $what ) . '** · ' . self::money( $sum['value'] ) : '**' . self::money( $sum['value'] ) . ' by ' . self::cell( $what ) . '** in ' . self::plural( $sum['n'], 'payment', 'payments' ) )
					. ' (' . self::pct( $sum['value'], $s['value'] ) . ' of ' . self::money( $s['value'] ) . ' received)'
				: 'No payment by ' . self::cell( $what ) . ' is on file for that time, of ' . self::plural( $s['n'], 'payment', 'payments' ) . '.';
		} else {
			$out[] = $f['count'] ? '**' . self::plural( $s['n'], 'payment', 'payments' ) . '** · ' . self::money( $s['value'] ) : '**' . self::money( $s['value'] ) . '** in ' . self::plural( $s['n'], 'payment', 'payments' );
		}
		if ( count( $rows ) > 1 || ( $f['by'] && $rows ) ) {
			$out = array_merge( $out, self::rows_table( $rows, $s['value'], $quick ? 8 : self::TABLE_ROWS ) );
		}
		if ( $s['credits']['n'] && ! $quick ) {
			$out[] = '- Not counted: ' . self::plural( $s['credits']['n'], 'credit', 'credits' ) . ' applied to invoices, ' . self::money( $s['credits']['value'] ) . '. That is no money received.';
		}
		if ( ! $quick ) {
			$t     = self::synced_text();
			$out[] = '';
			$out[] = '_' . self::MARK . ( '' !== $t ? ' (' . $t . ')' : '' ) . '. A payment counts on its own day, whenever the invoice was made._';
		}
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $out ) ) );
	}

	private static function rows_table( array $rows, float $total, int $max ): array {
		$out = array( '', '| Method | Received | Payments |', '|---|---:|---:|' );
		foreach ( array_slice( $rows, 0, $max ) as $t ) {
			$out[] = '| ' . self::cell( self::said( $t['type'] ) ) . ' | ' . self::money( $t['value'] ) . ' (' . self::pct( $t['value'], $total ) . ') | ' . self::n( $t['n'] ) . ' |';
		}
		$more = array_slice( $rows, $max );
		if ( $more ) {
			$out[] = '| Everything else (' . self::n( count( $more ) ) . ') | ' . self::money( array_sum( array_column( $more, 'value' ) ) ) . ' | ' . self::n( array_sum( array_column( $more, 'n' ) ) ) . ' |';
		}
		$out[] = '';
		return $out;
	}

	/* ─────────────────────────── the same figures, for the model ─────────────────────────── */

	/** The chat's data seam: payments by method for the ranges of a question that is about payments and more. */
	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data    = is_array( $data ) ? $data : array();
		$context = is_array( $context ) ? $context : array();
		$m       = self::norm( (string) $message );
		if ( ! empty( $context['signals']['web'] ) || strlen( $m ) > 1000 || ! preg_match( '/\bpayments?\b|\b(?:collected|money (?:came|coming) in|cash flow|took in)\b|\bpaid (?:by|with|in) (?:cash|checks?|cheques?|cards?)\b/', $m ) || preg_match( '/\b(?:commissions?|payroll)\b/', $m ) ) {
			return $data;
		}
		try {
			if ( ! ZANA_Ledger_Access::may( ZANA_Ledger_Access::context( (int) $user_id ), 'company' ) || ( class_exists( 'ZANA_Copy_Age' ) && ZANA_Copy_Age::pay_waits() ) ) {
				return $data;
			}
			$out = array();
			foreach ( array_slice( (array) self::periods_named( (string) $message ), 0, 2 ) as $p ) {
				if ( ! self::holds( $p ) ) {
					continue;
				}
				$s     = self::sums( $p );
				$out[] = 'Payments received, ' . $p[0] . ' to ' . $p[1] . ': ' . self::money( $s['value'] ) . ' in ' . (int) $s['n'] . ' payments (each on its own day, whenever the invoice was made).';
				foreach ( array_slice( $s['types'], 0, 12 ) as $t ) {
					$out[] = '- ' . self::cell( self::said( $t['type'] ) ) . ': ' . self::money( $t['value'] ) . ' in ' . (int) $t['n'];
				}
				if ( $s['credits']['n'] ) {
					$out[] = '- not in the sum, credits applied to invoices: ' . self::money( $s['credits']['value'] ) . ' in ' . (int) $s['credits']['n'];
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: payments by method failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return $data;
		}
		if ( ! $out ) {
			return $data;
		}
		$text                     = "=== PAYMENTS BY METHOD ===\n" . implode( "\n", $out ) . "\n=== END OF PAYMENTS BY METHOD ===";
		$data['text']             = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . $text );
		$data['records']          = true;
		$data['verified_figures'] = array_merge( (array) ( $data['verified_figures'] ?? array() ), ZANA_Copy_First::figures_in( $text ) );
		return $data;
	}
}
