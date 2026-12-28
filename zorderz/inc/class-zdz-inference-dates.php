<?php
/**
 * Zdz_Inference_Dates — the day of a job, read out of the words of an estimate or an invoice.
 *
 * Many businesses write the day of the work into the paper itself, on a line of its own:
 *
 *     Northtown (AB) Scheduled 1/6/26, 10 am
 *     Install Tue 6 January
 *     Appointment 2026-01-06, 14:30
 *
 * This is the parser `install_date` of Zdz_Inference: it turns such a line into a day, a time and the initials of who
 * goes. What it finds is shown as "Suggested" and fills a sheet; nothing is on anybody's calendar until a person books it.
 *
 * THE BUSINESS SAYS SO FIRST. It is off until somebody switches it on (Settings → Zorderz Jobs, or an Identity Pack:
 * rules.yml `schedule_paperwork`), because on other paper a date after such a word may be anything. While it is off, no
 * document is read at all. The setting (option `zdz_schedule_paperwork`), each part of which has a neutral start:
 *
 *   on            false
 *   words         the words a day stands after. A word is found at its start: "sched" finds "Scheduled" too. The first is the
 *                 plainest: the whole paper is looked through for it before any other.
 *   skip          a line with one of these phrases is not looked at ("installation included")
 *   line          only a line (or an item of the paper) that says this, such as "Location"; '' for every line
 *   not_initials  capitals that are nobody's initials
 *   days          how many days back a paper may be dated to be read (one kept on this site: dated or accepted)
 *
 * HOW A DAY IS READ. 1/6 in the business's own order of day and month (Business Profile); a date that does not exist in that
 * order is no date, never the other way round. The names of the months are English and those of the site's language. A
 * day without a year is the first such day that is not long before the paper itself. A fraction, a size, or a range of
 * hours ("1/2 in", "8-10 am") is not a date.
 *
 * No customer's text leaves this class: a hint is a day, a time, initials, and the paper's own number.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Zdz_Inference_Dates', false ) ) :

class Zdz_Inference_Dates {

	const OPTION = 'zdz_schedule_paperwork';

	/** The parser's name among those of Zdz_Inference. */
	const PARSER = 'install_date';

	/** What the lists start with. A business's own list takes the place of the one here. */
	const LISTS = array(
		'words'        => array( 'sched', 'install', 'appointment', 'appt', 'booked for', 'day of work' ),
		'skip'         => array( 'installation included', 'installation of', 'installation receipt', 'tax and installation', 'taxes and installation', 'payment schedule', 'schedule of payments', 'receipt:', 'receipt -' ),
		'not_initials' => array( 'USA', 'LLC', 'INC', 'LTD', 'TBD', 'TBA', 'AM', 'PM', 'EST', 'EDT', 'CST', 'CDT', 'MST', 'MDT', 'PST', 'PDT', 'GMT', 'UTC', 'PO', 'NO', 'OK' ),
	);

	const DAYS     = array( 60, 7, 730 ); // to start with, the fewest, the most
	const MAX_LIST = 40;
	const MAX_WORD = 60;

	/** A day without a year may stand this many days before the paper it is on. */
	const BEFORE_PAPER = 60;

	const MONTHS = array(
		array( 'january', 'jan' ), array( 'february', 'feb' ), array( 'march', 'mar' ), array( 'april', 'apr' ), array( 'may' ), array( 'june', 'jun' ),
		array( 'july', 'jul' ), array( 'august', 'aug' ), array( 'september', 'sept', 'sep' ), array( 'october', 'oct' ), array( 'november', 'nov' ), array( 'december', 'dec' ),
	);

	public static function boot(): void {
		add_filter( 'zdz_inference_parser', array( __CLASS__, 'register' ) );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
	}

	/** The parser is there only while the business has it on. */
	public static function register( $parsers ) {
		$parsers = is_array( $parsers ) ? $parsers : array();
		if ( self::settings()['on'] ) {
			$parsers += array( self::PARSER => array( __CLASS__, 'parse_doc' ) );
		}
		return $parsers;
	}

	/* ── the setting ─────────────────────────────────────────────────────────────────────────────────── */

	/** A list of short phrases, each once, or null when it holds something else. PURE. */
	private static function phrases( $v ): ?array {
		$out = array();
		foreach ( is_array( $v ) ? $v : (array) preg_split( '/[,\r\n]+/', is_scalar( $v ) ? (string) $v : '' ) as $w ) {
			if ( ! is_scalar( $w ) ) {
				return null;
			}
			$w = trim( (string) preg_replace( '/\s+/u', ' ', (string) $w ) );
			if ( '' === $w ) {
				continue;
			}
			if ( strlen( $w ) > self::MAX_WORD * 4 || preg_match( '/[<>\x00-\x1F]/', $w ) || ! preg_match( '/\A.{1,' . self::MAX_WORD . '}\z/u', $w ) ) {
				return null;
			}
			$out[ $w ] = $w;
		}
		return count( $out ) > self::MAX_LIST ? null : array_values( $out );
	}

	/** The parts of $raw that can be used; $refused names the others (part => why). */
	public static function clean( $raw, array &$refused = array() ): array {
		$refused = array();
		$out     = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			if ( 'on' === $k ) {
				if ( is_bool( $v ) || in_array( $v, array( 0, 1, '0', '1' ), true ) ) {
					$out['on'] = (bool) $v;
				} else {
					$refused['on'] = __( 'true or false', 'zorderz' );
				}
			} elseif ( isset( self::LISTS[ $k ] ) ) {
				$list = self::phrases( $v );
				if ( null !== $list ) {
					$out[ $k ] = $list;
				} else {
					/* translators: 1: how many phrases, 2: how many characters each */
					$refused[ $k ] = sprintf( __( 'a list of at most %1$d words or short phrases of plain text, %2$d characters each', 'zorderz' ), self::MAX_LIST, self::MAX_WORD );
				}
			} elseif ( 'line' === $k ) {
				$list = self::phrases( array( $v ) );
				if ( null !== $list ) {
					$out['line'] = $list[0] ?? '';
				} else {
					$refused['line'] = __( 'one word or short phrase of plain text', 'zorderz' );
				}
			} elseif ( 'days' === $k ) {
				if ( is_scalar( $v ) && preg_match( '/\A\d{1,4}\z/', (string) $v ) && (int) $v >= self::DAYS[1] && (int) $v <= self::DAYS[2] ) {
					$out['days'] = (int) $v;
				} else {
					/* translators: 1: the smallest number, 2: the largest */
					$refused['days'] = sprintf( __( 'a whole number from %1$d to %2$d', 'zorderz' ), self::DAYS[1], self::DAYS[2] );
				}
			} else {
				$refused[ $k ] = __( 'it holds on, words, skip, line, not_initials, and days', 'zorderz' );
			}
		}
		return $out;
	}

	/** What the business said, with the start of each part it left alone. */
	public static function settings(): array {
		$own = self::clean( self::own() );
		foreach ( self::LISTS as $k => $core ) {
			$own[ $k ] = empty( $own[ $k ] ) ? $core : $own[ $k ];
		}
		return $own + array( 'on' => false, 'line' => '', 'days' => self::DAYS[0] );
	}

	/** What the business said itself, as it is stored. */
	public static function own(): array {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	/** rules.yml schedule_paperwork: a part the pack leaves out stays as it is. */
	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['schedule-paperwork'] = ZDZ_Identity_Pack::option_consumer( __( 'The day in the paperwork', 'zorderz' ), 'rules', array( 'schedule_paperwork' ), array( __CLASS__, 'pack_plan' ) );
		}
		return $consumers;
	}

	public static function pack_plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data['schedule_paperwork'];
		$bad  = array();
		$keep = self::clean( $raw, $bad );
		foreach ( is_array( $raw ) ? $bad : array( '' => __( 'it holds on, words, skip, line, not_initials, and days', 'zorderz' ) ) as $k => $why ) {
			$plan['refused'][] = array( 'path' => rtrim( 'schedule_paperwork.' . $k, '.' ), 'why' => $why );
		}
		foreach ( $keep as $k => $v ) {
			ZDZ_Identity_Pack::plan_key( $plan, 'schedule_paperwork.' . $k, self::OPTION, $k, $v );
		}
		return $plan;
	}

	/* ── the parser ──────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * A document of a source, with its notes and its lines (name and description), as a hint for Zdz_Inference:
	 * { date, time, tz, assignee, confidence, basis }, or empty; with `diag` when a line has a word for the day of the work
	 * and no day could be read after it.
	 */
	public static function parse_doc( array $doc, array $about = array() ): array {
		$s   = self::settings();
		$ref = max( self::unix( $doc['create_date'] ?? '' ), self::unix( $doc['updated'] ?? '' ) );
		$hit = self::parse( self::text_of( $doc, $s['line'] ), $s, $ref > 0 ? $ref : null );
		if ( '' === $hit['date'] ) {
			return '' === $hit['seen'] ? array() : array( 'diag' => 'a word for the day of the work, and no day after it', 'diag_text' => array( 'line' => $hit['seen'] ) );
		}
		$invoice = false !== strpos( (string) ( $about['source'] ?? '' ), 'invoice' );
		$num     = ZDZ_Doc_Number::clean( $doc[ $invoice ? 'invoice_number' : 'estimate_number' ] ?? '' );
		return array(
			'date'       => $hit['date'],
			'time'       => $hit['time'],
			'tz'         => (string) ( $about['tz_default'] ?? 'UTC' ),
			'assignee'   => $hit['assignee'],
			'confidence' => $hit['plain'] ? 'high' : 'medium',
			'basis'      => ( $invoice ? 'Inv' : 'Est' ) . ( '' !== $num ? ' #' . $num : '' ),
		);
	}

	/** A day or a moment the billing system wrote, as a unix time; 0 for none. */
	private static function unix( $v ): int {
		$t = is_scalar( $v ) && preg_match( '/\A\d{4}-\d{2}-\d{2}/', (string) $v ) && 0 !== strpos( (string) $v, '0000' ) ? strtotime( (string) $v . ' UTC' ) : false;
		return false === $t ? 0 : (int) $t;
	}

	/**
	 * The words of a document, a line each: its notes, then each item's name and description. With $label only what says it:
	 * a line that has it, or a whole item whose name has it. PURE.
	 */
	public static function text_of( array $doc, string $label = '' ): string {
		$has  = static function ( string $s ) use ( $label ): bool {
			return '' === $label || false !== self::pos( $s, $label );
		};
		$keep = static function ( string $s ) use ( $has ): string {
			return implode( "\n", array_filter( (array) preg_split( '/\r\n|\r|\n/', $s ), $has ) );
		};
		$out  = array( $keep( is_scalar( $doc['notes'] ?? null ) ? (string) $doc['notes'] : '' ) );
		foreach ( is_array( $doc['lines'] ?? null ) ? $doc['lines'] : array() as $l ) {
			$name  = is_array( $l ) && is_scalar( $l['name'] ?? null ) ? trim( (string) $l['name'] ) : '';
			$all   = trim( $name . ' ' . ( is_array( $l ) && is_scalar( $l['description'] ?? null ) ? (string) $l['description'] : '' ) );
			$out[] = '' !== $label && $has( $name ) ? $all : $keep( $all );
		}
		return trim( implode( "\n", array_filter( $out, 'strlen' ) ) );
	}

	private static function pos( string $in, string $what ) {
		return function_exists( 'mb_stripos' ) ? mb_stripos( $in, $what, 0, 'UTF-8' ) : stripos( $in, $what );
	}

	/**
	 * The day of the work in a text: { date 'Y-m-d' or '', time 'HH:MM' or '', assignee initials or '', plain (the first word
	 * found it), seen (the last line that had one of the words and no day) }. PURE apart from the business's order of day and
	 * month and the site's names of the months, both of which $s may hold.
	 *
	 * @param array    $s   words, skip, not_initials; optional order ('j' day first, 'n' month first, 'Y' year first), region, now
	 * @param int|null $ref when the paper was written, for a day without a year; null when that is not known
	 */
	public static function parse( string $text, array $s = array(), ?int $ref = null ): array {
		$s    += self::LISTS;
		$none  = array( 'date' => '', 'time' => '', 'assignee' => '', 'plain' => false, 'seen' => '' );
		$order = (string) ( $s['order'] ?? ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_order' ) ? ZDZ_Business_Profile::date_order() : 'n' ) );
		$since = null !== $ref ? $ref - self::BEFORE_PAPER * 86400 : (int) ( $s['now'] ?? time() ) - 180 * 86400;
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]/', ' ', $text );
		}
		$tight = static function ( string $v ): string { // "receipt -" and "receipt-" are one
			return (string) preg_replace( array( '/\s+(?=[-:])/u', '/\s+/u' ), array( '', ' ' ), $v );
		};
		$skip  = array_map( $tight, $s['skip'] );
		$lines = (array) preg_split( '/\r\n|\r|\n/', $text );
		foreach ( array( array_slice( $s['words'], 0, 1 ), array_slice( $s['words'], 1 ) ) as $pass => $words ) {
			if ( ! $words ) {
				continue;
			}
			$re = '/(?<![\p{L}\p{N}])(?:' . implode( '|', array_map( static function ( $w ) {
				return str_replace( ' ', '\s+', preg_quote( $w, '/' ) );
			}, $words ) ) . ')/iu';
			foreach ( $lines as $line ) {
				if ( 1 !== preg_match( $re, $line, $m, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				$flat = $tight( $line );
				foreach ( $skip as $phrase ) {
					if ( '' !== $phrase && false !== self::pos( $flat, $phrase ) ) {
						continue 2;
					}
				}
				// The day of a change to the paper is not the day of the work.
				if ( $pass && preg_match( '/\brev(?:ision)?\.?\s*\d*\s*[:.\-]|\b(?:revised|restored)\b/iu', $line ) ) {
					continue;
				}
				$tail = substr( $line, $m[0][1] + strlen( $m[0][0] ) ); // only what stands after the word
				$day  = self::day_in( $tail, $order, $since, 0 === $pass );
				if ( ! $day ) {
					$none['seen'] = $line;
					continue;
				}
				return array(
					'date'     => $day[0],
					'time'     => self::time_in( substr_replace( $tail, str_repeat( ' ', $day[2] ), $day[1], $day[2] ) ),
					'assignee' => self::initials_in( substr( $line, 0, $m[0][1] ), $s ),
					'plain'    => 0 === $pass,
					'seen'     => '',
				);
			}
		}
		return $none;
	}

	/** What after a number without a year says that it is no day: a size, a share, a clock. */
	const NOT_A_DAY = '/\A\s*(?:["\x{201D}\x{2033}\'\x{2019}\x{00D7}%]|x\s*\d|(?:in|inch|inches|ft|feet|foot|mm|cm|m|yd|of|am|pm|a\.m|p\.m|uhr|h|hrs?|hours?)\b|:\d)/iu';

	/** The first day a text names: [ 'Y-m-d', offset, length ], or null. $since: the earliest unix time a day without a year may mean. */
	private static function day_in( string $t, string $order, int $since, bool $plain ): ?array {
		$found  = array();
		$months = self::month_names();
		$names  = implode( '|', array_map( static function ( $n ) {
			return preg_quote( $n, '/' );
		}, array_keys( $months ) ) );

		if ( preg_match_all( '~(?<![\p{L}\d/.\-#$])(\d{1,4})([/.\-])(\d{1,2})(?:\2(\d{1,4}))?(\.?)(?![\d/\-]|\.\d)~u', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $all as $m ) {
				$a    = $m[1][0];
				$b    = $m[3][0];
				$c    = isset( $m[4] ) && $m[4][1] >= 0 ? $m[4][0] : '';
				$rest = substr( $t, $m[0][1] + strlen( $m[0][0] ) );
				if ( '' === $c && ( strlen( $a ) > 2 || preg_match( self::NOT_A_DAY, $rest )
					|| ( '.' === $m[2][0] && '.' !== $m[5][0] && 4 !== strlen( $a . $b ) )
					|| ( ! $plain && ! self::ends_like_a_day( $rest ) ) ) ) {
					continue;
				}
				$ymd = self::numbers( $a, $b, $c, $order );
				if ( $ymd ) {
					$found[] = array( $ymd, $m[0] );
				}
			}
		}
		if ( preg_match_all( '/(?<!\p{L})(' . $names . ')(?!\p{L})\.?,?\s+(\d{1,2})(?:st|nd|rd|th|\x{00BA}|\.)?(?![\d:\/])(?:,?\s+(\d{4})(?!\d))?/iu', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $all as $m ) {
				if ( 'may' !== $m[1][0] ) { // "may 12" in small letters is not a month
					$found[] = array( array( isset( $m[3] ) ? (int) $m[3][0] : 0, $months[ self::low( $m[1][0] ) ], (int) $m[2][0] ), $m[0] );
				}
			}
		}
		if ( preg_match_all( '/(?<![\d.,:\/])(\d{1,2})(?:st|nd|rd|th|\x{00BA}|\.)?\s+(?:de\s+|of\s+)?(' . $names . ')(?!\p{L})\.?(?:,?\s+(?:de\s+)?(\d{4})(?!\d))?/iu', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $all as $m ) {
				if ( 'may' !== $m[2][0] ) {
					$found[] = array( array( isset( $m[3] ) ? (int) $m[3][0] : 0, $months[ self::low( $m[2][0] ) ], (int) $m[1][0] ), $m[0] );
				}
			}
		}
		usort( $found, static function ( $x, $y ) {
			return $x[1][1] <=> $y[1][1];
		} );
		foreach ( $found as list( $ymd, $at ) ) {
			$date = $ymd[0] > 0 ? self::real( $ymd[0], $ymd[1], $ymd[2] ) : self::next_after( $ymd[1], $ymd[2], $since );
			// A year far from the paper's is a slip of the pen.
			if ( '' !== $date && abs( (int) substr( $date, 0, 4 ) - (int) gmdate( 'Y', $since ) ) <= 4 ) {
				return array( $date, $at[1], strlen( $at[0] ) );
			}
		}
		return null;
	}

	/** Beside a word that says less than the first one does, "3/4" is a day only where a day could end: not before another word. */
	private static function ends_like_a_day( string $rest ): bool {
		$w = preg_match( '/\A[\s,;.()@]*(\p{L}+)/u', $rest, $m ) ? self::low( $m[1] ) : '';
		return '' === $w || in_array( $w, array( 'at', 'from', 'between', 'around', 'with' ), true ) || in_array( $w, self::weekdays(), true );
	}

	/** Three numbers as [ year (0 for none), month, day ] in the order the business writes them, or null. PURE. */
	private static function numbers( string $a, string $b, string $c, string $order ): ?array {
		if ( 4 === strlen( $a ) ) {
			return '' !== $c && strlen( $c ) <= 2 ? array( (int) $a, (int) $b, (int) $c ) : null;
		}
		if ( strlen( $a ) > 2 || ( '' !== $c && ! in_array( strlen( $c ), array( 2, 4 ), true ) ) ) {
			return null;
		}
		if ( 'Y' === $order && 2 === strlen( $c ) ) {
			return array( 2000 + (int) $a, (int) $b, (int) $c );
		}
		$y = '' === $c ? 0 : ( 2 === strlen( $c ) ? 2000 + (int) $c : (int) $c );
		if ( 'Y' === $order && $y > 0 ) { // the year at the end, which this business does not write: only when one of the two is no month
			return (int) $a > 12 ? array( $y, (int) $b, (int) $a ) : ( (int) $b > 12 ? array( $y, (int) $a, (int) $b ) : null );
		}
		return 'j' === $order ? array( $y, (int) $b, (int) $a ) : array( $y, (int) $a, (int) $b );
	}

	private static function real( int $y, int $m, int $d ): string {
		return $m >= 1 && $m <= 12 && $d >= 1 && checkdate( $m, $d, $y ) ? sprintf( '%04d-%02d-%02d', $y, $m, $d ) : '';
	}

	/** The first such day that is not before $since. PURE. */
	private static function next_after( int $m, int $d, int $since ): string {
		$from = gmdate( 'Y-m-d', $since );
		for ( $y = (int) substr( $from, 0, 4 ); $y <= (int) substr( $from, 0, 4 ) + 1; $y++ ) {
			$date = self::real( $y, $m, $d );
			if ( '' !== $date && $date >= $from ) {
				return $date;
			}
		}
		return '';
	}

	/** The first time of day a text names, 'HH:MM', or ''. Of a range of hours, its start. PURE. */
	public static function time_in( string $t ): string {
		$half = '(\d{1,2})(?::([0-5]\d))?';
		$mark = '([ap])\.?\s?m\b';
		if ( preg_match( "/(?<![\\d:.\\/])(?:{$half}\\s*(?:{$mark}\\.?\\s*)?(?:-|\\x{2013}|to)\\s*)?{$half}\\s*{$mark}/iu", $t, $m ) ) {
			$end   = self::hour( (int) $m[4], (int) ( $m[5] ?? 0 ), $m[6] );
			$start = '';
			if ( '' !== $m[1] ) {
				$start = self::hour( (int) $m[1], (int) $m[2], '' !== $m[3] ? $m[3] : $m[6] );
				$start = '' === $m[3] && $start > $end ? self::hour( (int) $m[1], (int) $m[2], 'a' ) : $start; // "10-2 pm" begins in the morning
			}
			return '' !== $start ? $start : $end;
		}
		return preg_match( '/(?<![\d:.\/])([01]?\d|2[0-3])[:h]([0-5]\d)(?![\d:])/iu', $t, $m ) ? sprintf( '%02d:%02d', $m[1], $m[2] ) : '';
	}

	private static function hour( int $h, int $min, string $mark ): string {
		return $h >= 1 && $h <= 12 ? sprintf( '%02d:%02d', $h % 12 + ( 'p' === strtolower( $mark ) ? 12 : 0 ), $min ) : '';
	}

	/**
	 * The initials before the word: those in brackets, "(AB)", else the last two or three capitals that stand by themselves.
	 * PURE apart from the business's own region, whose letters are nobody's.
	 */
	private static function initials_in( string $head, array $s ): string {
		$region = (string) ( $s['region'] ?? ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'contact.address.region', '' ) : '' ) );
		$not    = array_map( array( __CLASS__, 'low' ), array_merge( $s['not_initials'], array( $region ) ) );
		foreach ( array( '/\(\s*(\p{Lu}{2,4})\s*\)/u', '/(?<![\p{L}\p{N}.])(\p{Lu}{2,3})(?![\p{L}\p{N}])/u' ) as $re ) {
			preg_match_all( $re, $head, $m );
			foreach ( array_reverse( $m[1] ) as $c ) {
				if ( ! in_array( self::low( $c ), $not, true ) ) {
					return $c;
				}
			}
		}
		return '';
	}

	private static function low( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** Every name of a month here: name in small letters => 1 to 12, the longest first. English, and the site's own language. */
	private static function month_names(): array {
		global $wp_locale;
		$out = array();
		foreach ( self::MONTHS as $i => $names ) {
			foreach ( $names as $n ) {
				$out[ $n ] = $i + 1;
			}
			$full = is_object( $wp_locale ) ? (string) ( $wp_locale->month[ sprintf( '%02d', $i + 1 ) ] ?? '' ) : '';
			foreach ( '' !== $full ? array( $full, (string) ( $wp_locale->month_abbrev[ $full ] ?? '' ) ) : array() as $n ) {
				$n = rtrim( self::low( trim( $n ) ), '.' );
				if ( preg_match( '/\A\p{L}{3,}\z/u', $n ) && ! isset( $out[ $n ] ) ) {
					$out[ $n ] = $i + 1;
				}
			}
		}
		uksort( $out, static function ( $a, $b ) {
			return strlen( $b ) <=> strlen( $a );
		} );
		return $out;
	}

	/** @return string[] the days of the week, long and short, in small letters. */
	private static function weekdays(): array {
		global $wp_locale;
		$out = array( 'monday', 'mon', 'tuesday', 'tues', 'tue', 'wednesday', 'weds', 'wed', 'thursday', 'thurs', 'thur', 'thu', 'friday', 'fri', 'saturday', 'sat', 'sunday', 'sun' );
		foreach ( is_object( $wp_locale ) ? array_merge( array_values( (array) ( $wp_locale->weekday ?? array() ) ), array_values( (array) ( $wp_locale->weekday_abbrev ?? array() ) ) ) : array() as $n ) {
			$out[] = rtrim( self::low( (string) $n ), '.' );
		}
		return $out;
	}
}

endif;
