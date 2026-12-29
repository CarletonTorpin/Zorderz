<?php
/**
 * ZANA_Doc_Route — an invoice or an estimate named by its number, answered in the chat without a model: "What is on
 * invoice 1001?", "estimate 1042", "is invoice 1001 paid?".
 *
 * The whole question must be about that one document; one word more ("email Sam about invoice 1001") and it goes on. It is
 * read as the document view reads it (ZANA_Invoice_Doc::open): the same people, the same amounts or none, live from the
 * billing system. When that has nothing to show, the apps that answer the home screen's ask bar are asked for the
 * document (`zana_quick_routes`: the Estimates app knows its own). A number that does not exist and one that belongs to
 * somebody else get the same words.
 *
 * quick() asks those apps' routes for any other question ("my open estimates"). Never in Privacy View: what they answer
 * names customers.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Doc_Route {

	/** Lines of a document that are written out. */
	const LINES = 40;

	/** The document a question is wholly about: array( 'invoice'|'estimate', number ), or null. */
	public static function asked( string $question ): ?array {
		$q = strtolower( trim( (string) preg_replace( '/\s+/', ' ', str_replace( "\u{2019}", "'", $question ) ) ) );
		$q = rtrim( $q, ' ?.!' );
		if ( '' === $q || strlen( $q ) > 120 ) {
			return null;
		}
		$num  = '(?!\d{1,2}[.\/-]\d{1,2}[.\/-](?:\d{4}|\d{2})\b|(?:19|20)\d{2}[.\/-]\d{1,2}[.\/-]\d{1,2}\b)[\p{L}]{0,6}[.\/_-]?\d[\d\p{L}]{0,15}(?:[.\/_-][\d\p{L}]{1,12}){0,4}';
		$doc  = '(?:the )?(?:(?<a>invoice|estimate|quote|inv|est)\.?(?: number| no\.?| num\.?)? ?#? ?(?<n>' . $num . ')|#(?<m>' . $num . ') (?<b>invoice|estimate|quote))';
		$open = array(
			'(?:(?:please |can you |could you )?(?:show|open|pull up|find|look up|see|get|read|bring up|give)(?: me| us)? )?' . $doc . '(?: details?| please| lines?| for me)?',
			'(?:what|which lines|what lines|which items|what items)(?:\'s| is| are| was| were)? (?:on|in|there on|there in) ' . $doc,
			'what (?:did|do) (?:we|i) (?:bill|charge|quote|sell|put|have)(?: them| the customer)? (?:on|in|for|with) ' . $doc,
			'(?:how much|what)(?:\'s| is| was| are)? (?:is |was )?(?:the )?(?:total|amount|balance|status|date|customer|due date)? ?(?:of |on |for )?' . $doc . '(?: for)?',
			'(?:is|was|has) ' . $doc . ' (?:been )?(?:paid|sent|accepted|overdue|still open|open|a draft)(?: yet| already| in full)?',
			'(?:who|when|what) (?:is|was) ' . $doc . '(?: for| to| made| sent| from| about)?',
		);
		foreach ( $open as $rx ) {
			if ( preg_match( '/^' . $rx . '$/u', $q, $m ) ) {
				$word   = '' !== ( $m['a'] ?? '' ) ? $m['a'] : ( $m['b'] ?? '' );
				$number = '' !== ( $m['n'] ?? '' ) ? $m['n'] : ( $m['m'] ?? '' );
				if ( '' === $word || '' === $number || strlen( (string) preg_replace( '/\D+/', '', $number ) ) < 2 ) {
					return null;
				}
				return array( 0 === strpos( $word, 'inv' ) ? 'invoice' : 'estimate', strtoupper( $number ) );
			}
		}
		return null;
	}

	/** The answer, or null (the question is not one document's, or nothing here can say anything about it). */
	public static function route( int $uid, string $question ): ?string {
		$d = self::asked( $question );
		if ( null === $d || $uid <= 0 || ! class_exists( 'ZANA_Invoice_Doc' ) ) {
			return null;
		}
		try {
			$ctx = ZANA_Ledger_Access::context( $uid );
			$why = ZANA_Ledger_Access::why_not( $ctx, 'doc_all' );
			if ( in_array( $why, array( 'signed_out', 'kiosk', 'demo', 'access_level', 'privacy_view' ), true ) ) {
				return ZANA_Ledger_Access::refusal_text( $why );
			}
			// an estimate of the Estimates app opens as its card, under one line that says what it is
			$e = 'estimate' === $d[0] && class_exists( 'ZANA_Ledger_Admin' ) ? ZANA_Ledger_Admin::estimate( $uid, $d[1] ) : null;
			if ( null !== $e ) {
				return ! empty( $e['ok'] ) ? self::opener( (array) $e['doc'], (string) ( $e['card']['number'] ?? '' ) ) : (string) $e['message'];
			}
			$r = ZANA_Invoice_Doc::open( $uid, $d[0], $d[1] );
			if ( ! empty( $r['ok'] ) ) {
				return self::words( (array) $r['doc'] );
			}
			$a = self::quick( $uid, $d[0] . ' ' . $d[1], $ctx );
			if ( null !== $a ) {
				return $a;
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: a document could not be answered (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return null;
		}
		$code = (string) ( $r['code'] ?? '' );
		if ( 'no_billing' === $code ) {
			return null;   // no billing system on this site: the chat goes on as it did
		}
		if ( in_array( $code, array( 'billing_error', 'rate' ), true ) ) {
			return (string) $r['message'];
		}
		return 'invoice' === $d[0]
			/* translators: %s: an invoice's number */
			? sprintf( __( 'I can\'t show you invoice %s. There is no invoice with that number, or it is not one that you may open.', 'zorderz' ), '#' . $d[1] )
			/* translators: %s: an estimate's number */
			: sprintf( __( 'I can\'t show you estimate %s. There is no estimate with that number, or it is not one that you may open.', 'zorderz' ), '#' . $d[1] );
	}

	/** One line about an estimate, with its number as the button that opens the card (ZANA_Actions::openers() writes the same link). */
	private static function opener( array $doc, string $number ): string {
		$number = ZDZ_Doc_Number::ok( $number ) ? $number : self::cell( $doc['number'] ?? '', 40 );
		$bits   = array( __( 'Estimate', 'zorderz' ) . ' <a href="#" data-zana-doc-kind="estimate" data-zana-doc-number="' . esc_attr( $number ) . '" data-zana-doc-open="1">#' . esc_html( $number ) . '</a>' );
		$bits[] = self::cell( ( (array) ( $doc['billed_to'] ?? array() ) )[0] ?? '' );
		$bits[] = '' !== (string) ( $doc['issued'] ?? '' ) ? self::day( (string) $doc['issued'] ) : '';
		$bits[] = self::cell( str_replace( '-', ' ', (string) ( $doc['status'] ?? '' ) ), 40 );
		$bits[] = ! empty( $doc['money'] ) && isset( $doc['totals']['total'] ) ? self::money( $doc['totals']['total'] ) : '';
		return implode( ' · ', array_filter( $bits, 'strlen' ) );
	}

	/** What another app's ask-bar route answers a question with; null when none does, and always in Privacy View. */
	public static function quick( int $uid, string $question, ?array $ctx = null ): ?string {
		$ctx = $ctx ?? ZANA_Ledger_Access::context( $uid );
		if ( ! function_exists( 'apply_filters' ) || in_array( ZANA_Ledger_Access::why_not( $ctx, 'list' ), array( 'signed_out', 'kiosk', 'demo', 'access_level' ), true ) || ! empty( $ctx['privacy_view'] ) ) {
			return null;
		}
		$q = trim( (string) preg_replace( '/\s+/', ' ', $question ) );
		if ( '' === $q || strlen( $q ) > 400 ) {
			return null;
		}
		$routes = apply_filters( 'zana_quick_routes', array() );
		foreach ( is_array( $routes ) ? $routes : array() as $route ) {
			if ( ! is_callable( $route ) ) {
				continue;
			}
			try {
				$r = call_user_func( $route, $q, $uid );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( is_array( $r ) && isset( $r[0], $r[1] ) && '' !== trim( (string) $r[1] ) ) {
				return trim( (string) $r[1] );
			}
		}
		return null;
	}

	/** One word of a document as a cell or a phrase: no mark-up, no table edge. */
	private static function cell( $s, int $max = 160 ): string {
		$t = (string) preg_replace( '/[<>\[\]*_`~\\\\|]/', '', (string) $s );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
		return mb_strlen( $t ) > $max ? rtrim( mb_substr( $t, 0, $max - 1 ) ) . '…' : $t;
	}

	private static function money( $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( (float) $v ) : '$' . number_format( (float) $v, 2 );
	}

	private static function day( string $ymd ): string {
		return '' === $ymd ? '' : gmdate( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y', strtotime( $ymd . ' 12:00:00 UTC' ) );
	}

	/** A document (ZANA_Invoice_Doc::shape()) in words: whose, when, its state, its lines, and its sums when they may be shown. */
	public static function words( array $doc ): string {
		$est  = 'estimate' === ( $doc['kind'] ?? '' );
		$head = array( '**' . ( $est ? __( 'Estimate', 'zorderz' ) : __( 'Invoice', 'zorderz' ) ) . ' #' . self::cell( $doc['number'] ?? '', 40 ) . '**' );
		$who  = self::cell( ( (array) ( $doc['billed_to'] ?? array() ) )[0] ?? '' );
		if ( '' !== $who ) {
			$head[] = $who;
		}
		if ( '' !== (string) ( $doc['issued'] ?? '' ) ) {
			$head[] = self::day( (string) $doc['issued'] );
		}
		if ( '' !== (string) ( $doc['status'] ?? '' ) ) {
			$head[] = self::cell( str_replace( '-', ' ', (string) $doc['status'] ), 40 );
		}
		$out   = array( implode( ' · ', $head ), '' );
		$money = ! empty( $doc['money'] );
		$lines = (array) ( $doc['lines'] ?? array() );
		if ( $lines ) {
			$out[] = $money ? '| ' . __( 'Line', 'zorderz' ) . ' | ' . __( 'Qty', 'zorderz' ) . ' | ' . __( 'Amount', 'zorderz' ) . ' |' : '| ' . __( 'Line', 'zorderz' ) . ' | ' . __( 'Qty', 'zorderz' ) . ' |';
			$out[] = $money ? '|---|---:|---:|' : '|---|---:|';
			foreach ( array_slice( $lines, 0, self::LINES ) as $l ) {
				$name = self::cell( $l['name'] ?? '' );
				$more = self::cell( $l['description'] ?? '', 200 );
				$text = '' !== $name && '' !== $more ? $name . ': ' . $more : $name . $more;
				$qty  = null === ( $l['qty'] ?? null ) ? '' : (string) ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( (float) $l['qty'], floor( (float) $l['qty'] ) === (float) $l['qty'] ? 0 : 2 ) : $l['qty'] );
				$out[] = '| ' . ( '' !== $text ? $text : '-' ) . ' | ' . $qty . ( $money ? ' | ' . ( null === ( $l['amount'] ?? null ) ? '' : self::money( $l['amount'] ) ) : '' ) . ' |';
			}
			if ( count( $lines ) > self::LINES ) {
				/* translators: %d: how many lines are not written out */
				$out[] = '';
				$out[] = sprintf( _n( 'And %d more line.', 'And %d more lines.', count( $lines ) - self::LINES, 'zorderz' ), count( $lines ) - self::LINES );
			}
			$out[] = '';
		} else {
			$out[] = __( 'It has no lines.', 'zorderz' );
			$out[] = '';
		}
		$t = $money ? (array) ( $doc['totals'] ?? array() ) : array();
		if ( isset( $t['total'] ) ) {
			$bits = array();
			if ( ! empty( $t['discount'] ) ) {
				/* translators: %s: an amount */
				$bits[] = sprintf( __( 'discount %s', 'zorderz' ), self::money( $t['discount'] ) );
			}
			if ( ! empty( $t['tax'] ) ) {
				/* translators: %s: an amount */
				$bits[] = sprintf( __( 'tax %s', 'zorderz' ), self::money( $t['tax'] ) );
			}
			if ( isset( $t['paid'] ) ) {
				/* translators: %s: an amount */
				$bits[] = sprintf( __( 'paid %s', 'zorderz' ), self::money( $t['paid'] ) );
			}
			if ( isset( $t['due'] ) ) {
				/* translators: %s: an amount */
				$bits[] = sprintf( __( 'still owed %s', 'zorderz' ), self::money( $t['due'] ) );
			}
			/* translators: %s: an amount */
			$out[] = '**' . sprintf( __( 'Total %s', 'zorderz' ), self::money( $t['total'] ) ) . '**' . ( $bits ? ' (' . implode( ', ', $bits ) . ')' : '' );
		} elseif ( ! $money ) {
			$out[] = '_' . __( 'Your account shows counts here, not amounts.', 'zorderz' ) . '_';
		}
		if ( ! $est && '' !== (string) ( $doc['due'] ?? '' ) ) {
			/* translators: %s: a date */
			$out[] = sprintf( __( 'Due %s.', 'zorderz' ), self::day( (string) $doc['due'] ) );
		}
		return trim( implode( "\n", $out ) );
	}
}
