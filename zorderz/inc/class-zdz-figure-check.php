<?php
/**
 * ZDZ_Figure_Check -- where does each figure of an answer come from?
 *
 * An answer of the assistant is written from something: what an app or a record showed in this turn, a document, the
 * business's facts and prices, the turns before it, and what the person typed. The caller hands all of that over as
 * `evidence`, and this class looks each figure of the answer up in it. A figure is TRACED when it
 *
 *   - stands in the evidence, or in the figures the server worked out itself (`verified_figures`), rounded or not;
 *   - is a plain sum, difference, average, or share of two figures that stand there;
 *   - is the total or the average of the traced amounts written just before or after it (a list and its total);
 *   - comes from a number the person typed (their count times a price on file, their percentage of an amount).
 *
 * The numbers of a FILE the person added (`plain_figures`) stand for themselves, and for a sum of two of them to the cent. They are
 * never mixed with the amounts of the records, and never make a share: with a table of twenty rows nearly every figure would be the
 * share of some two. An amount that is worked out further is `beside` the file only where its own sentence shows it (about()).
 *
 * On a turn that read NO records of the business (advice, a document, a letter) the arithmetic an answer shows on its own
 * line counts too ("3 visits × $35 = $105"): there is nothing on file it could contradict.
 *
 * Whatever is left is untraced. The score is the share of the answer's figures, by weight, that was traced: an amount of
 * money weighs more than a percentage, and a figure with nothing like it in the evidence costs double. What the score
 * means for the answer (nothing, a note, or a refusal) is ZDZ_Answer_Authority::assess()'s to decide.
 *
 * Pure: it reads texts and gives numbers back. It writes nothing and asks nobody.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Figure_Check {

	/** At most this many amounts, and counts, are combined with one another: beyond it, sums match by chance. */
	const COMBINED = 50;
	/** Numbers of the person's own that may be multiplied. */
	const OWN = 12;
	/** An amount may stand rounded in an answer when it is within this share of the figure on file. */
	const ROUNDED = 0.005;
	/** Percentages agree within half a point. */
	const POINTS = 0.5;
	/** An untraced figure with a neighbour this close in the evidence is a slip; one without is likely made up. */
	const NEAR = 0.5;

	const W_LARGE = 3.0;   // an amount over 1,000
	const W_MONEY = 1.5;
	const W_OTHER = 1.0;   // a percentage, or a count of a hundred or more
	const W_TIMES = 0.5;   // "2.5x": hard to trace, so it can lower a score a little and never decide it

	/** @var array the evidence last read, so that an answer shown line by line does not read it again: [ hash, sources ] */
	private static $read = array( '', null );

	/**
	 * @param string $text    the answer, without what the server itself wrote into it
	 * @param array  $context {
	 *   @type string[] $evidence         the texts the answer was written from, the most telling first
	 *   @type string[] $verified_figures figures the server computed or read
	 *   @type string[] $allowed_fallback_claims figures that may be stated all the same
	 *   @type string   $own_words        what the person typed in this turn
	 *   @type bool     $records          the turn read the business's own records
	 *   @type float[]  $plain_figures    amounts written without a sign in a table the person added, and its columns' totals
	 * }
	 * @param float  $orphan what a figure with no neighbour costs, as a multiple of its weight
	 * @return array { score: int, money: string[] untraced amounts as written, other: string[] other untraced figures,
	 *                 beside: int the score when what is worked out from the file is not held against the answer }
	 */
	public static function run( string $text, array $context, float $orphan = 2.0 ): array {
		$found = self::figures_of( $text );
		if ( ! $found ) {
			return array( 'score' => 100, 'money' => array(), 'other' => array(), 'beside' => 100 );
		}
		$src     = self::sources( $context );
		$records = ! empty( $context['records'] );
		$total   = 0.0;
		$failed  = 0.0;
		$traced  = array();
		foreach ( $found as $i => $f ) {
			$total       += $f['weight'];
			$traced[ $i ] = self::stands( $f, $src, $records );
		}
		foreach ( $found as $i => $f ) {   // a list and its total: decided once every amount of the list is known
			if ( ! $traced[ $i ] && 'money' === $f['type'] ) {
				$traced[ $i ] = self::totals( $i, $found, $traced ) || ( ! $records && self::shown( $f, $found, $traced, $text ) );
			}
		}
		$out   = array( 'money' => array(), 'other' => array() );
		$alone = 0.0;   // what of it has nothing to do with the file
		$near = $traced;   // traced, or worked out from the file; a total of such amounts is as well ("Subtotal, Tax, Total")
		foreach ( $src['sheet'] ? $found : array() as $i => $f ) {
			$near[ $i ] = $traced[ $i ] || self::about( $f['at'], $text, $src['sheet'], 'money' === $f['type'] ? $f['value'] : 0.0 ) || ( 'money' === $f['type'] && self::totals( $i, $found, $near ) );
		}
		foreach ( $found as $i => $f ) {
			if ( $traced[ $i ] ) {
				continue;
			}
			$costs   = $f['weight'] * ( 'times' !== $f['type'] && ! self::near( $f, $src ) ? max( 1.0, $orphan ) : 1.0 );
			$failed += $costs;
			$alone  += $near[ $i ] || 'percent' === $f['type'] ? 0.0 : $costs;   // a share is a reason for a note, never to withhold
			$out[ 'money' === $f['type'] ? 'money' : 'other' ][] = $f['raw'];
		}
		$score = static function ( float $of ) use ( $total ): int { return max( 0, min( 100, (int) round( 100 * ( 1 - $of / $total ) ) ) ); };
		return array(
			'score'  => $score( $failed ),
			'money'  => array_values( array_unique( $out['money'] ) ),
			'other'  => array_values( array_unique( $out['other'] ) ),
			'beside' => $score( $alone ),
		);
	}

	/** Words that can only mean what the person added; with others beside them ("the table shows your sales") nothing is said yet. */
	const FILE_SURE = '/\b(?:files?|csv|pdf|spreadsheets?|screenshots?|attach\w*|upload\w*|you (?:added|sent|gave)|datei(?:en)?|anhang|fichiers?|pi\x{00E8}ces? jointes?|archivos?)\b/iu';

	/** Words by which a sentence says that it speaks of it, where it does not speak of the business. In a few languages: elsewhere the file's own amounts decide. */
	const FILE_WORDS = '/\b(?:datei(?:en)?|liste[n]?|tabellen?|anhang|spalten?|zeilen?|fichiers?|listes?|tableaux?|colonnes?|lignes?|archivos?|lista|tabla|files?|lists?|sheets?|spreadsheets?|tables?|columns?|rows?|csv|pdf|pictures?|photos?|screenshots?|scans?|documents?|attach\w*|upload\w*)\b/iu';

	/** Words by which it speaks of the business: a file with "10" in it does not back "Your sales this year were $812,345". */
	const RECORD_WORDS = '/\b(?:umsatz\w*|ums\x{00E4}tze\w*|einnahmen|gewinne?|provision\w*|verdien\w*|verkauf\w*|chiffre d.affaires|ventes?|b\x{00E9}n\x{00E9}fices?|gagn\w*|recettes?|ingresos|ventas|comisi\w*|income|made|paid|bank|balance|brought in|sales|sold|revenue|turnover|earn\w*|commissions?|profits?|margins?|payroll|invoiced|billed|collected|ow(?:e|es|ed|ing)|outstanding|(?:this|last)\s+(?:year|month|quarter|week))\b/iu';

	/**
	 * Is the sentence a figure stands in about the file? It names the file, or it (or the sentence before it) states one of the
	 * file's amounts, or one of them times a number it names, and it does not speak of the business's own figures.
	 *
	 * @param array $sheet The file's numbers, as keys.
	 * @param float $value The amount itself: "With 8.25% tax the bill comes to $1,044.40" is a number of the file and its share.
	 */
	private static function about( int $at, string $text, array $sheet, float $value = 0.0 ): bool {
		$said = preg_split( '/(?<=[.!?])\s+(?=[^\s\d])|\n+/u', $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE );
		$is   = null;
		foreach ( (array) $said as $i => $s ) {
			$is = $s[1] <= $at ? $i : $is;
		}
		if ( null === $is ) {
			return false;
		}
		$ours = preg_match( self::RECORD_WORDS, $said[ $is ][0] );
		if ( preg_match( $ours ? self::FILE_SURE : self::FILE_WORDS, $said[ $is ][0] ) ) {
			return true;
		}
		if ( $ours ) {
			return false;
		}
		if ( $value > 0 && preg_match_all( '/(?<![\d.,])(\d{1,3}(?:[.,]\d{1,3})?)\s?%/u', $said[ $is ][0], $m ) ) {   // "With 8.25% tax the bill comes to $1,044.40"
			foreach ( $m[1] as $k ) {
				$k = (float) str_replace( ',', '.', $k ) / 100;
				foreach ( array( $k, 1 + $k, 1 - $k ) as $of ) {
					foreach ( $of > 0 ? array_slice( array_keys( $sheet ), 0, 2000 ) : array() as $x ) {
						if ( abs( (float) $x * $of - $value ) <= 0.0051 ) {
							return true;
						}
					}
				}
			}
		}
		foreach ( array( $is, $is - 1 ) as $i ) {
			if ( ! isset( $said[ $i ] ) ) {
				continue;
			}
			preg_match_all( '/(?<![\d.,\p{Sc}])\d{1,4}(?![\d%]|[.,]\d)/u', $said[ $i ][0], $times );
			foreach ( self::money_in( $said[ $i ][0] ) as $m ) {
				foreach ( array_merge( array( '1' ), $times[0] ) as $k ) {
					if ( $k > 0 && isset( $sheet[ (string) ( $m['value'] / $k ) ] ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/* ─────────────────────────── the figures of an answer ─────────────────────────── */

	/** Every figure an answer states: { type: money|percent|count|times, value, step (its last digit), raw, at, weight }. */
	public static function figures_of( string $text ): array {
		// Links, document numbers, and measures are no statements about money, shares, or counts. "$48,700.00 in commission" is no measure.
		$sign = preg_quote( trim( (string) ( ZDZ_Answer_Authority::currency()['sigil'] ?? '$' ) ), '/' );
		$sign = '(?<![\d.,\p{Sc}])(?<!\d\s)' . ( '' !== $sign ? "(?<!{$sign})(?<!{$sign}\s)" : '' );
		$t    = preg_replace_callback(
			array( '~https?://[^\s)]+~u', '/#\s?\d{3,}/u', '/' . $sign . '\b\d+(?:[.,]\d+)?\s*-?\s*(?:feet|foot|ft|inch(?:es)?|in|miles?|mi|yards?|yd|mm|cm|m|km)\b/iu' ),
			static function ( $m ) { return str_repeat( ' ', strlen( $m[0] ) ); },
			$text
		);
		$t   = is_string( $t ) ? $t : $text;
		$out = array();
		foreach ( self::money_in( $t ) as $m ) {
			$out[] = array( 'type' => 'money', 'weight' => $m['value'] > 1000 ? self::W_LARGE : self::W_MONEY ) + $m;
			$t     = substr_replace( $t, str_repeat( ' ', strlen( $m['raw'] ) ), $m['at'], strlen( $m['raw'] ) );
		}
		if ( preg_match_all( '/(?<![\d.,])(\d{1,4}(?:[.,]\d{1,2})?)\s?%/u', $t, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $k => $x ) {
				$v = (float) str_replace( ',', '.', $x[0] );
				if ( $v > 0 ) {
					$out[] = array( 'type' => 'percent', 'value' => $v, 'step' => 1.0, 'raw' => $m[0][ $k ][0], 'at' => $m[0][ $k ][1], 'weight' => self::W_OTHER );
				}
			}
		}
		foreach ( self::counts_in( $t ) as $c ) {
			if ( $c['value'] >= 100 ) {   // "6 jobs" is everyday talk; "12,336 units" is a claim
				$out[] = array( 'type' => 'count', 'step' => 1.0, 'weight' => self::W_OTHER ) + $c;
			}
		}
		if ( preg_match_all( '/(?<![\d.,])(\d{1,3}(?:\.\d+)?)[x\x{00D7}](?![\p{L}\d]|\s*\d)/iu', $t, $m, PREG_OFFSET_CAPTURE ) ) {   // never "12 x 24" or "7 × $45"
			foreach ( $m[1] as $k => $x ) {
				$out[] = array( 'type' => 'times', 'value' => (float) $x[0], 'step' => 1.0, 'raw' => trim( $m[0][ $k ][0] ), 'at' => $m[0][ $k ][1], 'weight' => self::W_TIMES );
			}
		}
		usort( $out, static function ( $a, $b ) { return $a['at'] <=> $b['at']; } );
		return $out;
	}

	/** The amounts of money in a text, by the business's own sign, before or after the number: { value, step, raw, at }. */
	public static function money_in( string $text ): array {
		$sign = trim( (string) ( ZDZ_Answer_Authority::currency()['sigil'] ?? '$' ) );
		$s    = preg_quote( '' !== $sign ? $sign : '$', '/' );
		$num  = '\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d{1,2})?(?!\d)|\d[\d.,\'\x{2019}]*';
		if ( ! preg_match( '/^[ \x{00A0}\x{202F}]$/u', self::group() ) ) {   // a plain space parts thousands only where the business writes them so
			$num = '\d{1,3}(?:[\x{00A0}\x{202F}]\d{3})+(?:[.,]\d{1,2})?(?!\d)|\d[\d.,\'\x{2019}]*';
		}
		$k  = '(?:\s?(?:thousand|million)\b|[km](?![\p{L}\d]))?';
		$re = '/' . $s . '\s?(?:' . $num . ')' . $k . ( '$' === $sign || '' === $sign ? '' : '|(?<![\d.,])(?:' . $num . ')\s?' . $s . '(?![\p{L}\d])' ) . '/iu';
		if ( ! preg_match_all( $re, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out = array();
		foreach ( $m[0] as $x ) {
			$raw = rtrim( $x[0], ".,'\u{2019} " );
			$v   = self::value( $raw );
			if ( null !== $v && $v > 0 ) {
				$out[] = array( 'value' => $v, 'step' => self::step( $raw ), 'raw' => $raw, 'at' => $x[1] );
			}
		}
		return $out;
	}

	/** Numbers with what they count: { value, raw, at }. The words are the platform's own plus the catalog's. */
	private static function counts_in( string $text ): array {
		static $words = null;
		if ( null === $words ) {
			$words = array( 'invoices?', 'estimates?', 'quotes?', 'jobs?', 'orders?', 'items?', 'customers?', 'clients?', 'units?', 'pieces?', 'lines?', 'projects?', 'properties', 'leads?', 'visits?' );
		}
		$own = array();
		if ( class_exists( 'ZDZ_Item_Engine' ) && is_callable( array( 'ZDZ_Item_Engine', 'count_categories' ) ) ) {
			foreach ( (array) ZDZ_Item_Engine::count_categories() as $c ) {
				foreach ( array( 'unit_noun_plural', 'unit_noun_singular' ) as $key ) {
					$w = is_array( $c ) ? trim( (string) ( $c[ $key ] ?? '' ) ) : '';
					if ( '' !== $w ) {
						$own[ $w ] = preg_quote( $w, '/' );
					}
				}
			}
		}
		$re = '/(?<![\d.,\p{Sc}])(\d{1,3}(?:[.,\'\x{2019}\x{00A0}\x{202F}]\d{3})+|\d{1,7})\s+(?:' . implode( '|', array_merge( $words, array_values( $own ) ) ) . ')\b/iu';
		$out = array();
		if ( preg_match_all( $re, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $k => $x ) {
				$v = (float) preg_replace( '/\D+/', '', $x[0] );
				if ( $v > 0 && ! ( $v >= 2000 && $v <= 2099 && strlen( $x[0] ) === 4 ) ) {
					$out[] = array( 'value' => $v, 'raw' => $m[0][ $k ][0], 'at' => $m[0][ $k ][1] );
				}
			}
		}
		return $out;
	}

	/* ─────────────────────────── the evidence ─────────────────────────── */

	/** What the evidence holds: amounts, percentages, counts, every whole number, the person's own numbers, and what follows from them. */
	private static function sources( array $context ): array {
		$texts = array_values( array_filter( array_map( 'strval', (array) ( $context['evidence'] ?? array() ) ), 'strlen' ) );
		$known = array_merge( (array) ( $context['verified_figures'] ?? array() ), (array) ( $context['allowed_fallback_claims'] ?? array() ) );
		$known = array_map( 'strval', array_filter( $known, 'is_scalar' ) );
		$own   = (string) ( $context['own_words'] ?? '' );
		$cur   = ZDZ_Answer_Authority::currency();
		$plain = array_filter( (array) ( $context['plain_figures'] ?? array() ), 'is_numeric' );
		$hash  = md5( implode( "\x00", $texts ) . "\x02" . implode( ',', $plain ) . "\x01" . implode( "\x00", $known ) . "\x01" . $own . "\x01" . implode( '', array_map( 'strval', $cur ) ) );
		if ( self::$read[0] === $hash && null !== self::$read[1] ) {
			return self::$read[1];
		}
		$money = array();
		foreach ( $known as $k ) {
			$v = self::value( $k );
			if ( null !== $v && $v > 0 ) {
				$money[ (string) $v ] = $v;
			}
		}
		$percent = array();
		$counts  = array();
		$whole   = array();
		$bare    = array();
		$times   = array();
		foreach ( array_merge( $texts, array( $own ) ) as $t ) {
			foreach ( self::money_in( $t ) as $m ) {
				$money[ (string) $m['value'] ] = $m['value'];
			}
			foreach ( self::counts_in( $t ) as $c ) {
				$counts[ (string) $c['value'] ] = $c['value'];
			}
			if ( preg_match_all( '/(?<![\d.,])(\d{1,4}(?:[.,]\d{1,2})?)\s?%/u', $t, $m ) ) {
				foreach ( $m[1] as $x ) {
					$percent[ $x ] = (float) str_replace( ',', '.', $x );
				}
			}
			if ( preg_match_all( '/(?<![\d.,])(?:\d{1,3}(?:[.,\'\x{2019}\x{00A0}]\d{3})+|\d{3,7})(?![\d])/u', $t, $m ) ) {
				foreach ( $m[0] as $x ) {
					$whole[ (int) preg_replace( '/\D+/', '', $x ) ] = true;
				}
			}
			if ( preg_match_all( '/(?<![\d.,])\d[\d.,\'\x{2019}]*/u', $t, $m ) ) {
				foreach ( $m[0] as $x ) {
					$v = self::value( $x );
					if ( null !== $v && $v >= 10 ) {
						$bare[ (string) $v ] = true;
					}
				}
			}
			if ( preg_match_all( '/(\d{1,3}(?:\.\d+)?)[x\x{00D7}](?![\p{L}\d])/iu', $t, $m ) ) {
				foreach ( $m[1] as $x ) {
					$times[ $x ] = (float) $x;
				}
			}
		}
		$sheet = array();
		foreach ( $plain as $x ) {
			$sheet[ (string) (float) $x ] = true;
			$sheet[ (string) round( (float) $x ) ] = true;
		}
		$src = array(
			'sheet'   => $sheet,
			'money'   => array_values( $money ),
			'percent' => array_values( $percent ),
			'counts'  => array_values( $counts ),
			'whole'   => $whole,
			'bare'    => $bare,
			'times'   => array_values( $times ),
			'own'     => self::own_numbers( $own ),
		);
		$src += self::follows( $src );
		self::$read = array( $hash, $src );
		return $src;
	}

	/** The numbers the person typed, with a sign or without: { value, percent: bool }. */
	private static function own_numbers( string $own ): array {
		$out = array();
		if ( preg_match_all( '/(?<![\d.,])(\d[\d.,\'\x{2019}]*)\s?(k\b|thousand\b|million\b|%)?/iu', $own, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$v = self::value( rtrim( $x[1], ".,'\u{2019}" ) . ( isset( $x[2] ) && '%' !== $x[2] ? ' ' . $x[2] : '' ) );
				if ( null !== $v && $v > 0 ) {
					$out[] = array( 'value' => $v, 'percent' => '%' === ( $x[2] ?? '' ) );
				}
			}
		}
		return array_slice( $out, 0, self::OWN );
	}

	/** Two figures of the evidence put together: their sum, difference, average for each, and share of one another. */
	private static function follows( array $src ): array {
		$sum = array();
		$pct = array();
		$cnt = array();
		$own = array();   // what has to agree to the cent
		$a   = array_slice( $src['money'], 0, self::COMBINED );
		$s   = array_slice( array_map( 'floatval', array_keys( $src['sheet'] ) ), 0, self::COMBINED );
		foreach ( $s as $i => $x ) {
			foreach ( array_slice( $s, $i + 1 ) as $y ) {
				array_push( $own, $x + $y, abs( $x - $y ) );
			}
		}
		$c   = array_slice( $src['counts'], 0, self::COMBINED );
		$n   = count( $a );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$sum[] = $a[ $i ] + $a[ $j ];
				$sum[] = abs( $a[ $i ] - $a[ $j ] );
				$own[] = ( $a[ $i ] + $a[ $j ] ) / 2;
				foreach ( array( array( $a[ $i ], $a[ $j ] ), array( $a[ $j ], $a[ $i ] ) ) as $p ) {
					$pct[] = 100 * $p[0] / $p[1];
					$pct[] = 100 * abs( $p[0] - $p[1] ) / $p[1];
				}
			}
			foreach ( $c as $x ) {
				if ( $a[ $i ] / $x > 1 ) {
					$sum[] = $a[ $i ] / $x;
				}
			}
		}
		$n = count( $c );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$cnt[] = $c[ $i ] + $c[ $j ];
				$cnt[] = abs( $c[ $i ] - $c[ $j ] );
				foreach ( array( array( $c[ $i ], $c[ $j ] ), array( $c[ $j ], $c[ $i ] ) ) as $p ) {
					$pct[] = 100 * $p[0] / $p[1];
					$pct[] = 100 * abs( $p[0] - $p[1] ) / $p[1];
				}
			}
		}
		// the person's own numbers: with one another, and with an amount on file
		foreach ( $src['own'] as $i => $o ) {
			foreach ( $src['own'] as $j => $p ) {
				if ( $i !== $j ) {
					$own[] = $o['percent'] ? $p['value'] * $o['value'] / 100 : $p['value'] * $o['value'];
					$own[] = $p['value'] + $o['value'];
					$own[] = abs( $p['value'] - $o['value'] );
					$own[] = $p['value'] / $o['value'];
				}
			}
			$own[] = $o['value'];
			foreach ( array_merge( $a, $s ) as $x ) {
				if ( $o['percent'] ) {
					$own[] = $x * $o['value'] / 100;
					$own[] = $x * ( 100 - $o['value'] ) / 100;
					$own[] = $x * ( 100 + $o['value'] ) / 100;
				} else {
					$own[] = $x * $o['value'];
					$own[] = $x / $o['value'];
				}
			}
		}
		return array( 'sums' => $sum, 'shares' => $pct, 'count_sums' => $cnt, 'exact' => $own );
	}

	/* ─────────────────────────── the look-up ─────────────────────────── */

	/** Does a figure stand in the evidence, or follow from two that do? */
	private static function stands( array $f, array $src, bool $records ): bool {
		$v = $f['value'];
		switch ( $f['type'] ) {
			case 'money':
				foreach ( array( 'money', 'sums' ) as $k ) {
					foreach ( $src[ $k ] as $x ) {
						if ( self::rounds_to( (float) $x, $f ) ) {
							return true;
						}
					}
				}
				foreach ( $src['exact'] as $x ) {
					if ( abs( $x - $v ) <= self::exact( $f ) ) {
						return true;
					}
				}
				return isset( $src['sheet'][ (string) $v ] ) || ( ! $records && isset( $src['bare'][ (string) $v ] ) );   // a price list writes its amounts without a sign
			case 'percent':
				foreach ( array_merge( $src['percent'], $src['shares'] ) as $x ) {
					if ( abs( $x - $v ) <= self::POINTS ) {
						return true;
					}
				}
				foreach ( $src['own'] as $o ) {
					if ( abs( $o['value'] - $v ) <= 0.001 ) {
						return true;
					}
				}
				return false;
			case 'count':
				return isset( $src['whole'][ (int) $v ] ) || in_array( $v, $src['count_sums'], true );
			default:
				foreach ( $src['times'] as $x ) {
					if ( abs( $x - $v ) <= 0.02 * $v ) {
						return true;
					}
				}
				return false;
		}
	}

	/**
	 * Is an untraced amount the total, or the average, of the traced amounts written right before or right after it? Two or
	 * more in a row, to the cent (or to the whole unit when that is how it is written).
	 */
	private static function totals( int $at, array $found, array $traced ): bool {
		foreach ( array( -1, 1 ) as $way ) {
			$sum = 0.0;
			$n   = 0;
			for ( $i = $at + $way; isset( $found[ $i ] ); $i += $way ) {
				if ( 'money' !== $found[ $i ]['type'] ) {
					continue;
				}
				if ( ! $traced[ $i ] ) {
					break;
				}
				$sum += $found[ $i ]['value'];
				$n++;
				$room = self::exact( $found[ $at ] );
				if ( $n >= 2 && ( abs( $sum - $found[ $at ]['value'] ) <= $room || abs( $sum / $n - $found[ $at ]['value'] ) <= $room ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Does the answer show on the same line how the amount comes about: a traced amount times (or by, or a share of) a number there? */
	private static function shown( array $f, array $found, array $traced, string $text ): bool {
		$from = strrpos( substr( $text, 0, $f['at'] ), "\n" );
		$from = false === $from ? 0 : $from;
		$to   = strpos( $text, "\n", $f['at'] );
		$to   = false === $to ? strlen( $text ) : $to;
		$line = substr( $text, $from, $to - $from );
		$base = array();
		foreach ( $found as $i => $x ) {
			if ( 'money' === $x['type'] && $traced[ $i ] && $x['at'] >= $from && $x['at'] < $to ) {
				$base[] = $x['value'];
				$line   = str_replace( $x['raw'], ' ', $line );
			}
		}
		$line = str_replace( $f['raw'], ' ', $line );
		if ( ! $base || ! preg_match_all( '/(?<![\d.,])(\d{1,6}(?:[.,]\d+)?)\s?(%)?/u', $line, $m, PREG_SET_ORDER ) ) {
			return false;
		}
		foreach ( array_slice( $m, 0, self::OWN ) as $x ) {
			$k = (float) str_replace( ',', '.', $x[1] );
			if ( $k <= 0 ) {
				continue;
			}
			foreach ( $base as $b ) {
				$is = '%' === ( $x[2] ?? '' ) ? array( $b * $k / 100, $b * ( 100 - $k ) / 100, $b * ( 100 + $k ) / 100 ) : array( $b * $k, $b / $k );
				foreach ( $is as $r ) {
					if ( abs( $r - $f['value'] ) <= self::exact( $f ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/** Is there anything like an untraced figure in the evidence? */
	private static function near( array $f, array $src ): bool {
		if ( 'money' === $f['type'] ) {
			foreach ( array( 'money', 'sums' ) as $k ) {
				foreach ( $src[ $k ] as $x ) {
					if ( abs( $x - $f['value'] ) <= self::NEAR * max( $x, $f['value'] ) ) {
						return true;
					}
				}
			}
		} elseif ( 'count' === $f['type'] ) {
			foreach ( $src['counts'] as $x ) {
				if ( abs( $x - $f['value'] ) <= max( 5, self::NEAR * $x ) ) {
					return true;
				}
			}
		}
		return false;   // a percentage that agrees with nothing has no source at all
	}

	/* ─────────────────────────── numbers ─────────────────────────── */

	/** Is what is written ($f) the figure on file ($x), as it is or rounded? */
	private static function rounds_to( float $x, array $f ): bool {
		$off = abs( $x - $f['value'] );
		return $off <= 0.0051 || ( $off <= $f['step'] / 2 + 0.0001 && $off <= self::ROUNDED * max( $x, $f['value'] ) );
	}

	/** How far a result may be off: half a cent, or half a whole unit when no cents are written. */
	private static function exact( array $f ): float {
		return $f['step'] < 1 ? 0.0051 : min( 0.51, $f['step'] / 2 + 0.01 );
	}

	/** The last digit a written amount states: 0.01 for "1,234.50", 1 for "1,234", 100 for "1,200" and "1.2K". */
	private static function step( string $raw ): float {
		$n = strtolower( $raw );
		$x = preg_match( '/(k|thousand)$/', $n ) ? 1000 : ( preg_match( '/(m|million)$/', $n ) ? 1000000 : 1 );
		$d = (string) preg_replace( '/[^\d.,]+/', '', $n );
		if ( preg_match( '/[.,](\d{1,2})$/', $d, $m ) ) {
			return $x / pow( 10, strlen( $m[1] ) );
		}
		$d = (string) preg_replace( '/\D+/', '', $d );
		return $x * pow( 10, strlen( $d ) - strlen( rtrim( $d, '0' ) ) );
	}

	/** The number a figure is written as, whatever parts its thousands; null when there is none. */
	public static function value( string $raw ): ?float {
		$n = strtolower( trim( $raw ) );
		if ( ! preg_match( '/\d[\d.,\'\x{2019}\x{00A0}\x{202F} ]*/u', $n, $m ) ) {
			return null;
		}
		$d = rtrim( $m[0], ".,'\u{2019}\u{00A0}\u{202F} " );
		if ( preg_match( '/^\d+\.\d{3,}$/', $d ) && preg_match( '/^\D*\d+\.\d{4,}$/', $n ) ) {
			$v = (float) $d;   // a computed number, not a written one
		} elseif ( preg_match( '/^(.*\d)[.,](\d{1,2})$/su', $d, $x ) ) {
			$v = (float) ( preg_replace( '/\D+/', '', $x[1] ) . '.' . $x[2] );
		} else {
			$v = (float) preg_replace( '/\D+/', '', $d );
		}
		if ( preg_match( '/\d\s?(k|thousand)$/', $n ) ) {
			$v *= 1000;
		} elseif ( preg_match( '/\d\s?(m|million)$/', $n ) ) {
			$v *= 1000000;
		}
		return round( $v, 2 );
	}

	private static function group(): string {
		return (string) ( ZDZ_Answer_Authority::currency()['thousands'] ?? ',' );
	}
}
