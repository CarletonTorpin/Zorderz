<?php
/**
 * ZDZ_Document_Check -- is a document of an answer given to its own customer?
 *
 * Every piece of a sentence can stand in the records and the sentence still be wrong: "#1001, Alex Example, $900" when
 * #1001 is Sam Example's, and $900 belongs to another invoice. ZDZ_Figure_Check looks at amounts one by one and cannot
 * see that. This class compares the pairs: which name, and which amount, the answer writes beside a document's number,
 * and which ones stand beside that number in what the answer was written from.
 *
 * WHEN IT SPEAKS: only when the records name somebody, or something, beside that number, the answer's name shares no word
 * with it, AND the answer's name stands nowhere in anything the answer was written from. A name that stands anywhere
 * there is a real one, and rows hold other names too (a salesperson, a town, a note), so such a pair is never judged. An amount
 * alone never counts against an answer: what was billed, paid, and is still open differ. An amount far from every amount
 * beside that number makes a wrong name a made-up record (`made_up`).
 *
 * Pure: it reads texts and gives the wrong pairs back.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Document_Check {

	/** An amount this far (as a share) from every amount beside the number has nothing to do with the document. */
	const FAR = 0.5;

	const NUMBER_RE = '/(?:\b(?:invoice|inv|estimate|est|quote)\b\.?\s*(?:no\b\.?|number\b)?\s*#?\s*|#\s?)((?:[A-Z]{1,4}-?)?\d{3,7})\b(?![.,]\d)/iu';

	/** Capitalized words that stand beside a number and are no name. */
	const LABELS = array(
		'total', 'totals', 'subtotal', 'revenue', 'paid', 'unpaid', 'partial', 'partially', 'invoice', 'invoices', 'inv', 'estimate', 'estimates', 'est', 'quote',
		'customer', 'customers', 'client', 'status', 'draft', 'sent', 'viewed', 'overdue', 'outstanding', 'owed', 'open', 'closed', 'due', 'amount', 'balance', 'sum',
		'count', 'date', 'dated', 'week', 'month', 'quarter', 'year', 'summary', 'key', 'details', 'detail', 'note', 'notes', 'billing', 'job', 'jobs', 'order', 'orders',
		'service', 'services', 'new', 'location', 'url', 'reference', 'item', 'items', 'line', 'lines', 'number', 'next', 'step', 'steps', 'reminder', 'follow-up', 'call', 'email',
		'accepted', 'approved', 'declined', 'disputed', 'deposit', 'discount', 'tax', 'today', 'yesterday', 'tomorrow', 'late', 'current', 'not', 'yes', 'no', 'none',
		'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun',
		'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december',
		'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec',
	);

	/** Words of a name that say nothing about whose it is. */
	const COMMON = array( 'the', 'and', 'inc', 'llc', 'ltd', 'co', 'corp', 'company', 'gmbh', 'of', 'for', 'at', 'mr', 'mrs', 'ms', 'dr' );

	/**
	 * @param string   $text     the answer, without what the server itself wrote into it
	 * @param string[] $evidence the texts it was written from
	 * @return array the wrong pairs: { number, name, amount: string as written or '', made_up: bool }
	 */
	public static function run( string $text, array $evidence ): array {
		$claims = self::claims( $text );
		if ( ! $claims ) {
			return array();
		}
		$all    = implode( "\n", array_map( 'strval', $evidence ) );
		$beside = self::beside( $all, array_keys( $claims ) );
		$words  = array_flip( self::words( $all ) );
		$out    = array();
		foreach ( $claims as $number => $claim ) {
			$real = $beside[ $number ] ?? null;
			$name = self::words( $claim['name'] );
			if ( null === $real || ! $real['names'] || ! $name ) {
				continue;   // not among what was read, or nobody is named there
			}
			$telling = array_filter( $name, static function ( $w ) { return mb_strlen( $w ) >= 4; } );
			$missing = array_filter( $telling ? $telling : $name, static function ( $w ) use ( $words ) { return ! isset( $words[ $w ] ); } );
			if ( ! $missing || array_intersect( $name, self::words( implode( ' ', $real['names'] ) ) ) ) {
				continue;
			}
			$far = null !== $claim['amount'] && $real['amounts'];
			foreach ( $far ? $real['amounts'] : array() as $a ) {
				if ( abs( $a - $claim['amount']['value'] ) <= self::FAR * max( $a, $claim['amount']['value'] ) ) {
					$far = false;
					break;
				}
			}
			$out[] = array(
				'number'  => (string) $number,
				'name'    => $claim['name'],
				'amount'  => null === $claim['amount'] ? '' : $claim['amount']['raw'],
				'made_up' => (bool) $far,
			);
		}
		return $out;
	}

	/** Who, and how much, the answer writes beside each number: number => { name, amount }. The first line of each number counts. */
	private static function claims( string $text ): array {
		$out = array();
		foreach ( self::lines( $text ) as $line ) {
			$no = self::numbers( $line );
			if ( ! $no || isset( $out[ $no[0] ] ) ) {
				continue;
			}
			$money = ZDZ_Figure_Check::money_in( $line );
			$name  = '';
			foreach ( self::names( $line ) as $n ) {
				$name = substr_count( $n, ' ' ) * 100 + mb_strlen( $n ) > substr_count( $name, ' ' ) * 100 + mb_strlen( $name ) || '' === $name ? $n : $name;
			}
			if ( '' === $name || ( ! $money && false === strpos( $name, ' ' ) ) ) {
				continue;   // one capitalized word in a sentence is nobody's name
			}
			$out[ $no[0] ] = array( 'name' => $name, 'amount' => $money[0] ?? null );
		}
		return $out;
	}

	/** What stands beside these numbers in the evidence: number => { names: string[], amounts: float[] }. */
	private static function beside( string $all, array $numbers ): array {
		$want = array_flip( array_map( 'strval', $numbers ) );
		$out  = array();
		foreach ( self::lines( $all ) as $line ) {
			foreach ( array_intersect_key( array_flip( self::numbers( $line ) ), $want ) as $no => $x ) {
				$out[ $no ]            = $out[ $no ] ?? array( 'names' => array(), 'amounts' => array() );
				$out[ $no ]['names']   = array_merge( $out[ $no ]['names'], self::names( $line ) );
				$out[ $no ]['amounts'] = array_merge( $out[ $no ]['amounts'], array_column( ZDZ_Figure_Check::money_in( $line ), 'value' ) );
			}
		}
		return $out;
	}

	/** The lines of a text, a link as its words. */
	private static function lines( string $text ): array {
		$t = (string) preg_replace(
			array( '/<a\s[^>]*>(.*?)<\/a>/si', '/\[([^\]\n]*)\]\((?:https?:|\/|#)[^)\s]*\)/', '~https?://\S+~i', '/[*_`]{1,3}/' ),
			array( ' $1 ', '$1', ' ', '' ),
			$text
		);
		return (array) preg_split( '/\r\n|\r|\n/', $t );
	}

	/** The document numbers of a line, as written after "#", "invoice", or "estimate". */
	private static function numbers( string $line ): array {
		if ( ! preg_match_all( self::NUMBER_RE, $line, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $m as $x ) {
			if ( false === strpos( $x[0], '#' ) && preg_match( '/^(?:19|20)\d\d$/', $x[1] ) ) {
				continue;   // "invoice 2026" is a year
			}
			$out[] = strtoupper( $x[1] );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The names of a line: a part of it (between bars, dashes, commas, dots, or brackets) that is written like one, or what
	 * follows "for", "to", or "customer". "Front door repair" is none, "Alex Example" is.
	 */
	private static function names( string $line ): array {
		$line = (string) preg_replace( self::NUMBER_RE, ' | ', $line );
		foreach ( ZDZ_Figure_Check::money_in( $line ) as $m ) {
			$line = str_replace( $m['raw'], '|', $line );
		}
		$word = '\p{Lu}[\p{L}\p{M}\'\x{2019}&.\-]*';
		$run  = $word . '(?:\s+(?:(?:&|and|of|de|da|van|von|the)\s+)?' . $word . '){0,5}';
		$out  = array();
		foreach ( (array) preg_split( '/\s*[|\x{00B7}\x{2014}\x{2013},;:()\t]\s*|\s-\s|\.\s+/u', $line ) as $part ) {
			$part = trim( (string) preg_replace( '/^\s*(?:[-+\x{2022}>]|\d{1,3}[.)])\s*/u', '', (string) $part ), " .\"'" );
			if ( preg_match( '/^' . $run . '$/u', $part ) || preg_match( '/^(?:is|was|goes|belongs)?\s*(?:for|to|from|by|customer|client)\s+(' . $run . ')(?=\s+\p{Ll}|$)/u', $part, $m ) ) {
				$name = $m[1] ?? $part;
				$m    = array();
				if ( ! array_intersect( (array) preg_split( '/\s+/', mb_strtolower( rtrim( $name, '.' ) ) ), self::LABELS ) && mb_strlen( $name ) > 2 ) {
					$out[] = $name;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** The words of a name or a text that say whose it is, in small letters. */
	private static function words( string $s ): array {
		$w = (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( (string) preg_replace( '/[\'\x{2019}]s\b/u', '', $s ) ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_unique( array_filter( $w, static function ( $x ) { return mb_strlen( $x ) >= 2 && ! in_array( $x, self::COMMON, true ); } ) ) );
	}
}
