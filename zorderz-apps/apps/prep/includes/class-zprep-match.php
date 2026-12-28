<?php
/**
 * Zorderz Prep: a job is checked against its invoice or estimate before it is made.
 *
 * Prep's rows come from a reading of the notes on a job's CRM lead. What the customer is billed is on another record, the
 * job's newest invoice or its estimate, and the two are changed by different people on different days. This class holds
 * one against the other, by code alone: the same answer every time, and nothing about a job is sent anywhere to get it.
 *
 *   the bill        the newest invoice made from the job's estimate, else the estimate: how many pieces, of which kind
 *   the notes       the measurement block Prep cuts from (ZPREP_Notes::pick_block()), counted by the same rule
 *   a person        a note no app wrote. Code cannot read one, so a job that has one waits for a person who can
 *   the rows        what Prep last read from the notes, when that reading is of this very record
 *
 * There are three answers: matched, differs, and cannot tell (a side could not be read; never the same as matched). Where
 * the two differ, the NEWER record wins if it is sure which one that is and the difference is of a kind code may settle;
 * otherwise the job waits for the office. A manager may release a waiting job as it stands; the release is of the record
 * they saw, so whatever moves afterwards takes it back.
 *
 * A bill with a line below 0 is never followed by code: was a piece taken off, or was money given back (ZPREP_Minus)? Where
 * its words or the counts leave that open, a person is asked.
 *
 * It does nothing until an administrator switches it on (Prep settings, "Check each job against billing"). Keeping waiting
 * jobs out of the shop's list is a second switch, off until somebody turns it on.
 *
 * Everything here is worked out from what it is handed, the settings and ZPREP_Kinds. The kept answers are
 * ZPREP_Match_Store's; the queue, the gate and the presses are ZPREP_Match_Desk's.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zprep-notes.php';
require_once __DIR__ . '/class-zprep-kinds.php';
require_once __DIR__ . '/class-zprep-minus.php';

class ZPREP_Match {

	const MATCHED = 'matched';
	const DIFFERS = 'differs';
	const CANT    = 'cant';

	/** The settings: { on, decide, cover, hide }. */
	const OPT = 'zprep_match';

	/** The billing system does not say which zone its "updated" times are in: they are trusted only with this much to spare. */
	const CLOCK_MARGIN = 43200;
	const GRACE_S      = 7200;  // the billing system did not answer: an answer this fresh still stands
	const FRESH_S      = 300;   // opening a job trusts the billing side the queue read this lately
	const PLAN_S       = 900;   // ... and settling its counts, this lately
	const SNIP         = 90;    // characters of a person's note shown to the office

	/** Reasons a job cannot be released: nobody could open it, or it is not one job. */
	const HOLDS = array( 'lead_none', 'lead_no_block', 'dup', 'no_key' );

	/* ------------------------------------------------------------------ the settings */

	private static function yes( $v ): bool {
		return true === $v || in_array( strtolower( trim( is_scalar( $v ) ? (string) $v : '' ) ), array( '1', 'on', 'yes', 'true' ), true );
	}

	/**
	 * The settings as data.
	 *
	 *   on       is any job checked at all
	 *   decide   where the counts differ: 'newer' (the newer record, where that is sure; else what is billed), 'billing'
	 *            (always what is billed), 'office' (code settles nothing: every such job waits)
	 *   cover    may code add a piece that is billed and has no size: at its kind's standard size, else one spare sheet
	 *   hide     are waiting jobs kept out of the shop's list
	 */
	public static function clean_settings( $raw ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$decide = is_scalar( $raw['decide'] ?? '' ) ? (string) ( $raw['decide'] ?? '' ) : '';
		return array(
			'on'     => self::yes( $raw['on'] ?? false ),
			'decide' => in_array( $decide, array( 'newer', 'billing', 'office' ), true ) ? $decide : 'newer',
			'cover'  => ! array_key_exists( 'cover', $raw ) || self::yes( $raw['cover'] ),
			'hide'   => self::yes( $raw['hide'] ?? false ),
		);
	}

	public static function settings(): array {
		return self::clean_settings( get_option( self::OPT, array() ) );
	}

	/** Is the check switched on? */
	public static function on(): bool {
		return self::settings()['on'];
	}

	/** Are jobs that are not matched or released kept out of the shop's list? */
	public static function hide_on(): bool {
		$s = self::settings();
		return $s['on'] && $s['hide'];
	}

	/* ------------------------------------------------------------------ counting */

	/** Rows of { kind, qty } as a tally: { total, types: { kind: n }, bundle }. $bundle: only the total is known. */
	public static function tally( array $rows, bool $bundle = false ): array {
		$types = array();
		$total = 0;
		foreach ( $rows as $r ) {
			$q = is_array( $r ) ? (int) ( $r['qty'] ?? 0 ) : 0;
			if ( $q <= 0 ) {
				continue;
			}
			$k           = (string) ( $r['kind'] ?? '' );
			$k           = '' !== $k ? $k : ZPREP_Kinds::OTHER;
			$types[ $k ] = ( $types[ $k ] ?? 0 ) + $q;
			$total      += $q;
		}
		ksort( $types );
		return array( 'total' => $total, 'types' => $bundle ? array() : $types, 'bundle' => $bundle );
	}

	/**
	 * The pieces among a billing document's lines ({ name, description, qty }), in their own order: [ { index, kind, qty } ].
	 * A piece taken off the order (a quantity below 0, ZPREP_Minus) comes off its kind, never below none: what is no longer
	 * ordered is not cut. Money given back takes none off, and neither does a line that can be read either way.
	 */
	public static function cut_pieces_of_lines( array $lines ): array {
		$read = ZPREP_Minus::read( $lines );
		return array_map( static function ( $p ) { return array( 'index' => $p['index'], 'kind' => $p['kind'], 'qty' => $p['qty'] ); }, ZPREP_Minus::less( $read['sold'], $read[ ZPREP_Minus::OFF ] ) );
	}

	/** Text that names no piece but may say "Total of N pieces", as a tally of the total alone. */
	private static function tally_of_total( string $text ): array {
		$n = ZPREP_Kinds::total_of( $text );
		return $n > 0 ? self::tally( array( array( 'qty' => $n ) ), true ) : self::tally( array() );
	}

	/**
	 * A billing document's lines as a tally. Where a line with a quantity below 0 speaks of a piece, it also carries 'minus':
	 *
	 *   sold    what the document sells, before anything is taken off
	 *   named   what the lines below 0 speak of
	 *   gone    the part of that which is, or may be, taken off (money given back is not)
	 *   ask     does one of them leave open which it is? Then a person is asked whatever the counts are
	 *   lines   the lines to show that person (ZPREP_Minus::said_of()): those that leave it open, else all of them. They hold a
	 *           document's words and a price, so they are not kept in Prep's table (doc_kept())
	 */
	public static function tally_lines( array $lines ): array {
		$read = ZPREP_Minus::read( $lines );
		$sold = self::tally( $read['sold'] );
		$left = self::tally( ZPREP_Minus::less( $read['sold'], $read[ ZPREP_Minus::OFF ] ) );
		if ( ! $read['sold'] ) {
			$sold = self::tally_of_total( implode( "\n", array_map( array( 'ZPREP_Minus', 'text' ), $lines ) ) );
			$left = $sold;
		}
		if ( ! ZPREP_Minus::any( $read ) ) {
			return $left;
		}
		$gone = array_merge( $read[ ZPREP_Minus::OFF ], $read[ ZPREP_Minus::EITHER ] );
		$show = $read[ ZPREP_Minus::EITHER ] ? $read[ ZPREP_Minus::EITHER ] : array_merge( $gone, $read[ ZPREP_Minus::MONEY ] );
		return $left + array( 'minus' => array(
			'sold'  => $sold,
			'named' => self::tally( array_merge( $gone, $read[ ZPREP_Minus::MONEY ] ) ),
			'gone'  => self::tally( $gone ),
			'ask'   => (bool) $read[ ZPREP_Minus::EITHER ],
			'lines' => array_column( $show, 'line' ),
		) );
	}

	/** A document's count alone, without what is said of its lines below 0. A release is of the counts, not of the words of a line. */
	private static function count_alone( $tally ) {
		return is_array( $tally ) ? array_diff_key( $tally, array( 'minus' => 1 ) ) : $tally;
	}

	/**
	 * How many a line of a measurement block says: the number after its "×", or 0. A size may be written with the same sign
	 * (12" × 24" × 3): a "×" that follows a number or an inch mark gives the count only when the line has no other.
	 *
	 * The app writes "×"; a person who adds a line types an x. That one is a count behind the size ("[12" x 24"] x 2",
	 * "12" x 24" x 2") or at the end of the line ("Lamp x 2"), never within a size, and never in what the app wrote below a
	 * line or beside the pieces ("Note: ...", "* ...").
	 */
	private static function line_count( string $line ): int {
		$line = (string) preg_replace( '/\[[^\]]*\]/u', ' [] ', $line );
		if ( preg_match( '/[^\s\d"”″\'×]\s*×\s*(\d+)/u', $line, $m ) ) {
			return (int) $m[1];
		}
		if ( preg_match_all( '/×\s*(\d+)/u', $line, $m ) ) {
			return (int) end( $m[1] );
		}
		if ( preg_match( '/^\s*(?:\*|(?:Note|Team|Price):)/iu', $line ) ) {
			return 0;
		}
		$end = '(?![\d.,]*\d|\s*(?:["”″\'’′xX\/]|in(?:ch(?:es)?)?\b|ft\b|feet\b|cm\b|mm\b))';   // no measure
		foreach ( array( '/\[\]\s*[xX]\s*(\d+)' . $end . '/u', '/[xX]\s*\d+(?:\.\d+)?\s*["”″\'’′]\s*[xX]\s*(\d+)' . $end . '/u', '/[^\s\d"”″\'’′]\s+x\s*(\d+)\s*[.,;]?\s*$/u' ) as $count ) {
			if ( preg_match( $count, $line, $m ) ) {
				return (int) $m[1];
			}
		}
		return 0;
	}

	/** The "... × N" lines of a measurement block that are pieces, in their order: [ { kind, qty } ]. One line is one size. */
	public static function block_rows( string $block ): array {
		$out = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $block ) as $line ) {
			$qty  = self::line_count( (string) $line );
			$kind = $qty > 0 ? ZPREP_Kinds::of_text( (string) $line ) : '';
			if ( '' !== $kind ) {
				$out[] = array( 'kind' => $kind, 'qty' => $qty );
			}
		}
		return $out;
	}

	/** A measurement block as a tally, by the same rule as a billing document's lines. */
	public static function tally_block( string $block ): array {
		$rows = self::block_rows( $block );
		return $rows ? self::tally( $rows ) : self::tally_of_total( $block );
	}

	/** Do two tallies say the same? Kinds are compared only when both sides name them. */
	public static function same( array $a, array $b ): bool {
		if ( (int) $a['total'] !== (int) $b['total'] ) {
			return false;
		}
		return ! empty( $a['bundle'] ) || ! empty( $b['bundle'] ) || $a['types'] === $b['types'];
	}

	/* ------------------------------------------------------------------ the notes' side */

	/**
	 * What the notes on a job's lead say: the block Prep cuts from, counted, and how many notes a person wrote.
	 *
	 *   est, tally, lines { kind: how many lines give it }, rows, m_at (when it was measured), events (count changes the
	 *   Estimates app noted), block_fp / people_fp (fingerprints), has_block, people, snips (each person's note, its first
	 *   words, for the office)
	 *
	 * @param array $notes every note body on the lead.
	 */
	public static function lead_side( array $notes ): array {
		// Only text: whatever else a browser may send is not a note.
		$notes = array_values( array_filter( $notes, static function ( $n ) { return is_string( $n ) && '' !== trim( $n ); } ) );
		$block = $notes ? ZPREP_Notes::pick_block( $notes ) : '';
		$has   = ZPREP_Notes::reads_as_block( $block );
		$marks = array();
		$snips = array();
		foreach ( $notes as $n ) {
			if ( ( $has && $n === $block ) || ! ZPREP_Notes::is_persons_note( $n ) ) {
				continue;
			}
			$marks[] = sha1( trim( $n ) );
			$one     = trim( (string) preg_replace( '/\s+/u', ' ', $n ) );
			$snips[] = function_exists( 'mb_substr' ) ? mb_substr( $one, 0, self::SNIP ) : substr( $one, 0, self::SNIP );
		}
		sort( $marks );
		$rows  = $has ? self::block_rows( $block ) : array();
		$lines = array();
		foreach ( $rows as $r ) {
			$lines[ $r['kind'] ] = ( $lines[ $r['kind'] ] ?? 0 ) + 1;
		}
		return array(
			'est'       => $has ? ZPREP_Notes::block_number( $block ) : '',
			'tally'     => $has ? self::tally_block( $block ) : self::tally( array() ),
			'lines'     => $lines,
			'rows'      => $rows,
			'm_at'      => $has ? ZPREP_Notes::measured_at( $block ) : 0,
			'events'    => self::change_events( $notes ),
			'block_fp'  => $has ? self::block_fp( $block ) : '',
			'has_block' => $has,
			'people'    => count( $marks ),
			'people_fp' => $marks ? sha1( implode( ',', $marks ) ) : '',
			'snips'     => $snips,
		);
	}

	/** The block's words, sizes and colours as one mark, blind to its two times and to spacing: a release is of THESE measurements. */
	private static function block_fp( string $block ): string {
		$text = (string) preg_replace( '/^[ \t]*(?:Measurements added|Note written):.*$/im', '', $block );
		return sha1( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ) );
	}

	/**
	 * The count changes the Estimates app noted on a lead: [ { at, kind, delta } ]. It writes them in a fixed form, so code
	 * reads them; a person's note is never read. A change that cannot be added up (a line removed, a line the note does
	 * not name) has no kind and no number: the bill moved then, and that is all it says.
	 */
	public static function change_events( array $notes ): array {
		$out = array();
		$num = '(\d+(?:\.\d+)?)';
		foreach ( $notes as $note ) {
			if ( ! is_string( $note ) || ! ( ZPREP_Notes::is_saved_change( $note ) || ZPREP_Notes::is_billing_change( $note ) ) ) {
				continue;
			}
			$at = ZPREP_Notes::changed_at( $note );
			if ( $at <= 0 ) {
				continue;
			}
			foreach ( (array) preg_split( '/\r\n|\r|\n/', $note ) as $line ) {
				$line  = trim( (string) preg_replace( '/^\s*[•\-\*]\s*/u', '', (string) $line ) );
				$line  = (string) preg_replace( '/^On invoice #\S+:\s*/i', '', $line );
				$label = '';
				$delta = 0;
				if ( preg_match( "/^(.+?): quantity changed from {$num} to {$num}\.?\$/u", $line, $m ) || preg_match( "/^(.+?): quantity {$num}\s*(?:→|->|to)\s*{$num}\.?\$/u", $line, $m ) ) {
					$label = trim( $m[1] );
					$delta = (int) round( (float) $m[3] ) - (int) round( (float) $m[2] );
				} elseif ( preg_match( "/^(Removed|Added): (.+) \(quantity {$num}\)\.?\$/u", $line, $m ) ) {
					$label = trim( $m[2] );
					$delta = ( 'Added' === $m[1] ? 1 : -1 ) * (int) round( (float) $m[3] );
				} elseif ( preg_match( '/^Line \d+ (?:removed|added): \S/u', $line ) ) {
					$out[] = array( 'at' => $at, 'kind' => '', 'delta' => 0 );
				}
				if ( '' === $label || 0 === $delta ) {
					continue;
				}
				if ( preg_match( '/^Line \d+$/u', $label ) ) {
					$out[] = array( 'at' => $at, 'kind' => '', 'delta' => 0 );
					continue;
				}
				$kind = ZPREP_Kinds::of_text( (string) preg_replace( '/^Line \d+\s*\((.+)\)$/u', '$1', $label ) );
				if ( '' !== $kind ) {
					$out[] = array( 'at' => $at, 'kind' => $kind, 'delta' => $delta );
				}
			}
		}
		return $out;
	}

	/** The part of a record that is the notes': the measurements and what people wrote. */
	public static function lead_fp( ?array $lead ): string {
		return $lead ? sha1( (string) wp_json_encode( array( $lead['tally'], (string) $lead['people_fp'], (string) $lead['block_fp'] ) ) ) : '';
	}

	/* ------------------------------------------------------------------ the bill's side */

	/** The two lists the queue has read, ordered so that a card's documents can be found. */
	public static function index_lists( array $approved, array $invoices ): array {
		$ix = array( 'est_by_num' => array(), 'est_by_id' => array(), 'inv_by_est' => array(), 'inv_by_num' => array() );
		foreach ( $approved as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$ix['est_by_num'][ (string) ( $e['estimate_number'] ?? '' ) ] = $e;
			$ix['est_by_id'][ (string) ( $e['estimate_id'] ?? '' ) ]      = $e;
		}
		foreach ( $invoices as $v ) {
			if ( ! is_array( $v ) ) {
				continue;
			}
			$eid = (string) ( $v['estimateid'] ?? '' );
			if ( '' !== $eid && '0' !== $eid ) {
				$ix['inv_by_est'][ $eid ][] = $v;
			}
			$ix['inv_by_num'][ (string) ( $v['invoice_number'] ?? '' ) ] = $v;
		}
		unset( $ix['est_by_num'][''], $ix['est_by_id'][''], $ix['inv_by_num'][''] );
		return $ix;
	}

	/**
	 * The documents a card is billed by: its estimate, and the newest invoice made from it. A document whose lines were
	 * not counted is "not read", never "no pieces".
	 *
	 *   est, inv (tallies or null), est_number, inv_number, dates, read, inv_unread (the estimate says it was invoiced,
	 *   and none of its invoices is among those read)
	 */
	public static function doc_side( array $job, array $ix ): array {
		$num  = (string) ( $job['estimate_number'] ?? '' );
		$est  = null;
		$invs = array();
		if ( 'invoice' === (string) ( $job['billing_source'] ?? '' ) ) {
			$eid  = (string) ( $job['billing_estimateid'] ?? '' );
			$est  = $ix['est_by_id'][ $eid ] ?? null;
			$invs = $ix['inv_by_est'][ $eid ] ?? array();
			if ( ! $invs && isset( $ix['inv_by_num'][ $num ] ) ) {
				$invs = array( $ix['inv_by_num'][ $num ] );
			}
		} elseif ( isset( $ix['est_by_num'][ $num ] ) ) {
			$est  = $ix['est_by_num'][ $num ];
			$invs = $ix['inv_by_est'][ (string) ( $est['estimate_id'] ?? '' ) ] ?? array();
		} elseif ( isset( $ix['inv_by_num'][ $num ] ) && self::same_customer( $job, $ix['inv_by_num'][ $num ] ) ) {
			// The number on the card is an invoice's. Estimates and invoices are numbered apart, so the same number on
			// both may be two customers: it is this job's invoice only when the customer is the same too.
			$v    = $ix['inv_by_num'][ $num ];
			$eid  = (string) ( $v['estimateid'] ?? '' );
			$est  = $ix['est_by_id'][ $eid ] ?? null;
			$invs = $ix['inv_by_est'][ $eid ] ?? array( $v );
		}
		$inv = null;
		foreach ( $invs as $v ) {
			if ( null === $inv || self::row_time( $v ) > self::row_time( $inv ) ) {
				$inv = $v;
			}
		}
		$counted = static function ( ?array $r ): bool { return null === $r || isset( $r['pieces']['total'] ); };
		$of      = static function ( ?array $r, string $k ): string { return $r ? (string) ( $r[ $k ] ?? '' ) : ''; };
		return array(
			'est'        => ( $est && $counted( $est ) ) ? $est['pieces'] : null,
			'inv'        => ( $inv && $counted( $inv ) ) ? $inv['pieces'] : null,
			'est_number' => $of( $est, 'estimate_number' ),
			'inv_number' => $of( $inv, 'invoice_number' ),
			'dates'      => array( 'est_created' => $of( $est, 'created_at' ), 'est_updated' => $of( $est, 'updated' ), 'inv_created' => $of( $inv, 'created_at' ), 'inv_updated' => $of( $inv, 'updated' ) ),
			'read'       => ( $est || $inv ) && $counted( $est ) && $counted( $inv ),
			'inv_unread' => $est && ! $inv && array() !== array_filter( (array) ( $est['invoice_statuses'] ?? array() ) ),
		);
	}

	private static function same_customer( array $job, array $invoice ): bool {
		return class_exists( 'ZPREP_Dashboard' ) && ZPREP_Dashboard::same_customer(
			(string) ( $job['customer'] ?? '' ),
			(string) ( $job['customer_id'] ?? '' ),
			(string) ( $invoice['customer_name'] ?? '' ),
			(string) ( $invoice['customer_id'] ?? '' )
		);
	}

	private static function row_time( array $row ): int {
		return max( self::unix( (string) ( $row['updated'] ?? '' ) ), self::unix( (string) ( $row['created_at'] ?? '' ) ) );
	}

	/** A time as the billing system or the database writes one, as a unix time; 0 when it is not one. UTC when it names no zone. */
	private static function unix( string $v ): int {
		if ( '' === trim( $v ) ) {
			return 0;
		}
		$t = strtotime( $v . ( preg_match( '/(?:Z|[+\-]\d\d:?\d\d)$/', $v ) ? '' : ' UTC' ) );
		return $t ? (int) $t : 0;
	}

	/**
	 * A card's documents: by the card's own number, else (its number is not one the billing system knows) by the estimate
	 * number its measurements name.
	 */
	public static function doc_for( array $job, ?array $lead, array $ix ): array {
		$doc = self::doc_side( $job, $ix );
		$est = $lead ? (string) ( $lead['est'] ?? '' ) : '';
		if ( ! $doc['read'] && '' !== $est && $est !== (string) ( $job['estimate_number'] ?? '' ) ) {
			$by = self::doc_side( array( 'estimate_number' => $est ), $ix );
			if ( $by['read'] ) {
				return $by;
			}
		}
		return $doc;
	}

	/** What is kept of a billing side, and how the card's documents are found again ('ref'). Numbers, counts and dates. */
	public static function doc_kept( array $doc, array $job = array() ): array {
		$ref   = (array) ( $doc['ref'] ?? array() );
		$count = static function ( $tally ) {
			if ( is_array( $tally ) ) {
				unset( $tally['minus']['lines'] );
			}
			return $tally;
		};
		return array(
			'est'        => $count( $doc['est'] ?? null ),
			'inv'        => $count( $doc['inv'] ?? null ),
			'est_number' => (string) ( $doc['est_number'] ?? '' ),
			'inv_number' => (string) ( $doc['inv_number'] ?? '' ),
			'read'       => ! empty( $doc['read'] ),
			'inv_unread' => ! empty( $doc['inv_unread'] ),
			'dates'      => (array) ( $doc['dates'] ?? array() ),
			'seen'       => (array) ( $doc['seen'] ?? array() ),
			'ref'        => array(
				'estimate_number'    => (string) ( $job['estimate_number'] ?? ( $ref['estimate_number'] ?? '' ) ),
				'billing_source'     => (string) ( $job['billing_source'] ?? ( $ref['billing_source'] ?? '' ) ),
				'billing_estimateid' => (string) ( $job['billing_estimateid'] ?? ( $ref['billing_estimateid'] ?? '' ) ),
			),
		);
	}

	/** Do two billing sides say the same: the same documents, the same counts, an invoice unread or not? */
	public static function doc_same( array $a, array $b ): bool {
		$f = static function ( array $x ): string {
			return (string) wp_json_encode( array( self::count_alone( $x['est'] ?? null ), self::count_alone( $x['inv'] ?? null ), (string) ( $x['est_number'] ?? '' ), (string) ( $x['inv_number'] ?? '' ), ! empty( $x['inv_unread'] ) ) );
		};
		return $f( $a ) === $f( $b );
	}

	/** The document a job is held against, by name: "invoice #1001", "estimate #1001", or ''. */
	public static function paper( array $doc ): string {
		if ( ! empty( $doc['inv'] ) ) {
			/* translators: %s: billing document number. */
			return sprintf( __( 'invoice #%s', 'zorderz' ), (string) ( $doc['inv_number'] ?? '' ) );
		}
		/* translators: %s: billing document number. */
		return ! empty( $doc['est'] ) ? sprintf( __( 'estimate #%s', 'zorderz' ), (string) ( $doc['est_number'] ?? '' ) ) : '';
	}

	/**
	 * A billing side with what Prep itself has seen of it over time ('seen'): since when its count has been what it is, and
	 * when Prep last saw it otherwise ('prev', 0: never). From the row kept about the job.
	 */
	public static function doc_seen( array $doc, ?array $row, int $now ): array {
		$mark = static function ( $tally, string $number ): string {
			return is_array( $tally ) ? sha1( (string) wp_json_encode( array( $tally['types'] ?? null, (int) ( $tally['total'] ?? 0 ), ! empty( $tally['bundle'] ), $number ) ) ) : '';
		};
		$number = static function ( array $d ): string { return ! empty( $d['inv'] ) ? 'i' . (string) ( $d['inv_number'] ?? '' ) : 'e' . (string) ( $d['est_number'] ?? '' ); };
		$count  = $doc['inv'] ?? $doc['est'] ?? null;
		$sig    = $mark( $count, $number( $doc ) );
		if ( '' === $sig ) {
			unset( $doc['seen'] );
			return $doc;
		}
		$seen = array( 'sig' => $sig, 'since' => $now, 'prev' => 0 );
		$kept = $row ? json_decode( (string) ( $row['bill_json'] ?? '' ), true ) : null;
		$was  = is_array( $kept ) ? ( $kept['inv'] ?? $kept['est'] ?? null ) : null;
		if ( is_array( $was ) ) {
			$old = (array) ( $kept['seen'] ?? array() );
			if ( $sig === (string) ( $old['sig'] ?? '' ) && (int) ( $old['since'] ?? 0 ) > 0 ) {
				$seen = array( 'sig' => $sig, 'since' => (int) $old['since'], 'prev' => (int) ( $old['prev'] ?? 0 ) );
			} elseif ( $mark( $was, '' ) !== $mark( $count, '' ) ) {
				$seen['prev'] = self::unix( (string) ( $row['checked_at'] ?? '' ) ); // Prep saw another count then: it changed later than that
			} else {
				$seen['prev'] = (int) ( $old['prev'] ?? 0 ); // the same count on another document (an estimate since invoiced)
			}
		}
		$doc['seen'] = $seen;
		return $doc;
	}

	/* ------------------------------------------------------------------ which record is the newer one */

	/**
	 * Which of the bill and the measurements was written last, where the two differ.
	 *
	 * The measurements only when it is sure that the bill's lines have not changed since they were written: Prep had seen
	 * the count as it is before then, or the billing system's own "updated" is well before. And only where both list the
	 * same kinds of piece: a kind one of them does not list may be one the measurer left out, so the measurements are then
	 * still said to be the newer ('hold'), and code does not bring them down to the bill or the bill up to them. In every
	 * other case the bill's count is used, and the office is told whether the bill is known to be the newer record or
	 * which of the two is newer could not be told.
	 *
	 * @return array{who:string,said:string,cross:string,hold:bool} who: 'notes' | 'bill'. cross: whether the Estimates
	 *         app's change notes add up to the difference.
	 */
	public static function newer( array $doc, array $lead, ?int $now = null ): array {
		$a    = $doc['inv'] ?? $doc['est'] ?? null;
		$m_at = (int) ( $lead['m_at'] ?? 0 );
		$out  = array( 'who' => 'bill', 'said' => __( 'Which of the two is newer could not be told, so what is billed is used.', 'zorderz' ), 'cross' => '', 'hold' => false );
		// A time later than now is a slip or a forgery, never "newer".
		if ( ! is_array( $a ) || $m_at <= 0 || $m_at > ( $now ?? time() ) + 300 ) {
			return $out;
		}
		$seen   = (array) ( $doc['seen'] ?? array() );
		$dates  = (array) ( $doc['dates'] ?? array() );
		$is_inv = ! empty( $doc['inv'] );
		$date   = static function ( string $k ) use ( $dates ): int { return self::unix( (string) ( $dates[ $k ] ?? '' ) ); };
		$day    = self::day( $m_at );

		// The changes the Estimates app noted after the measurements, by kind.
		$after = array();
		$noted = false;
		$vague = false;
		foreach ( (array) ( $lead['events'] ?? array() ) as $e ) {
			if ( ! is_array( $e ) || (int) ( $e['at'] ?? 0 ) <= $m_at ) {
				continue;
			}
			$noted = true;
			$kind  = (string) ( $e['kind'] ?? '' );
			if ( '' === $kind ) {
				$vague = true;
				continue;
			}
			$after[ $kind ] = ( $after[ $kind ] ?? 0 ) + (int) $e['delta'];
		}
		$after = array_filter( $after );

		$bill = '';
		if ( (int) ( $seen['prev'] ?? 0 ) > $m_at ) {
			/* translators: %s: a day. */
			$bill = sprintf( __( 'The bill is the newer record: its count changed after the measurements were written (%s).', 'zorderz' ), $day );
		} elseif ( $noted ) {
			/* translators: %s: a day. */
			$bill = sprintf( __( 'The bill is the newer record: the Estimates app noted a change to it after the measurements were written (%s).', 'zorderz' ), $day );
		} else {
			// When the document that first carried this count was made.
			$from_est = $is_inv && ! empty( $doc['est'] ) && self::same( $doc['est'], $doc['inv'] );
			$made     = $date( $is_inv && ! $from_est ? 'inv_created' : 'est_created' );
			if ( $made > 0 && $made - self::CLOCK_MARGIN > $m_at + 86400 ) {
				/* translators: %s: a day. */
				$bill = sprintf( __( 'The bill is the newer record: it was made after the measurements were written (%s).', 'zorderz' ), $day );
			}
		}
		$updated = $date( $is_inv ? 'inv_updated' : 'est_updated' );
		$still   = ( (int) ( $seen['since'] ?? 0 ) > 0 && (int) $seen['since'] < $m_at ) || ( $updated > 0 && $updated + self::CLOCK_MARGIN < $m_at );

		if ( $still && '' === $bill ) {
			/* translators: %s: a day. */
			$said  = sprintf( __( 'The measurements are the newer record: they were written on %s, and the bill has not changed since.', 'zorderz' ), $day );
			$kinds = static function ( array $t ): array { $k = array_keys( array_filter( (array) ( $t['types'] ?? array() ) ) ); sort( $k ); return $k; };
			$other = static function ( array $t ): int { return (int) ( $t['types'][ ZPREP_Kinds::OTHER ] ?? 0 ); };
			$c     = $lead['tally'];
			$hold  = ! empty( $a['bundle'] ) || ! empty( $c['bundle'] ) || $kinds( $a ) !== $kinds( $c ) || $other( $a ) !== $other( $c );
			return array( 'who' => $hold ? 'bill' : 'notes', 'said' => $said, 'cross' => '', 'hold' => $hold );
		}
		if ( '' !== $bill && ! $still ) {
			$out['said'] = $bill;
		}
		if ( $after && ! $vague ) {
			$gap = array();
			foreach ( array_keys( ( $a['types'] ?? array() ) + ( $lead['tally']['types'] ?? array() ) ) as $k ) {
				$gap[ $k ] = (int) ( $a['types'][ $k ] ?? 0 ) - (int) ( $lead['tally']['types'][ $k ] ?? 0 );
			}
			$gap = array_filter( $gap );
			ksort( $gap );
			ksort( $after );
			$out['cross'] = $gap === $after
				? __( 'The Estimates app\'s change notes on the lead say the same.', 'zorderz' )
				: __( 'The Estimates app\'s change notes on the lead do not add up to this difference.', 'zorderz' );
		}
		return $out;
	}

	/** A day as the business writes it. */
	public static function day( int $t ): string {
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'Y-m-d';
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $t ) : gmdate( $f, $t );
	}

	/* ------------------------------------------------------------------ what code may settle */

	/**
	 * The counts to cut where the bill and the measurements differ ONLY in how many of a kind there are, and the
	 * measurements give that kind on exactly one line (so there is one size it can be): kind => how many. Null when any
	 * difference is not of that sort. One kind up and another down is far more likely one line typed as the wrong kind
	 * than two wrong counts, and "other" is not one kind of piece: a person looks.
	 */
	public static function follow_plan( array $a, array $lead ): ?array {
		$c = $lead['tally'];
		if ( ! empty( $a['bundle'] ) || ! empty( $c['bundle'] ) || (int) $a['total'] <= 0 || (int) $c['total'] <= 0 ) {
			return null;
		}
		$plan = array();
		$up   = false;
		$down = false;
		foreach ( array_keys( $a['types'] + $c['types'] ) as $k ) {
			$billed   = (int) ( $a['types'][ $k ] ?? 0 );
			$measured = (int) ( $c['types'][ $k ] ?? 0 );
			if ( $billed === $measured ) {
				continue;
			}
			if ( $billed <= 0 || ZPREP_Kinds::OTHER === (string) $k || 1 !== (int) ( $lead['lines'][ $k ] ?? 0 ) ) {
				return null;
			}
			$plan[ $k ] = $billed;
			$up         = $up || $billed > $measured;
			$down       = $down || $billed < $measured;
		}
		return $up && $down ? null : $plan;
	}

	/**
	 * What to do about each kind billed more often than it was measured, step by step:
	 *
	 *   1. the measurements give it on exactly one line   -> 'plan': that row, at the billed count
	 *   2. they do not give it at all, and it has a standard size -> 'add': new pieces at that size
	 *   3. nothing says what size it is                   -> 'sheet': how many such pieces the ONE spare sheet is for
	 *
	 * $notes_newer: the measurements are the newer record, so their counts of the kinds they do list stand, and only what
	 * they do not list is covered. Otherwise a kind billed FEWER times, which step 1 cannot bring down, is 'over': nothing
	 * is taken out by code, and a person looks. So is a piece no spare sheet is set up for ('bare').
	 *
	 * @return array{plan:array<string,int>,add:array<string,int>,sheet:int,over:bool,bare:int}
	 */
	public static function settle( array $a, array $lead, bool $notes_newer ): array {
		$out = array( 'plan' => array(), 'add' => array(), 'sheet' => 0, 'over' => false, 'bare' => 0 );
		$c   = $lead['tally'];
		if ( (int) $a['total'] <= 0 ) {
			return $out;
		}
		if ( ! empty( $a['bundle'] ) || ! empty( $c['bundle'] ) ) {
			// One of the two only says how many in all.
			$more         = (int) $a['total'] - (int) $c['total'];
			$out['sheet'] = max( 0, $more );
			$out['over']  = $more < 0 && ! $notes_newer;
			return self::with_sheet( $out );
		}
		$up      = false;
		$down    = false;
		$covered = false;
		foreach ( array_keys( $a['types'] + $c['types'] ) as $k ) {
			$k        = (string) $k;
			$billed   = (int) ( $a['types'][ $k ] ?? 0 );
			$measured = (int) ( $c['types'][ $k ] ?? 0 );
			$one_line = ZPREP_Kinds::OTHER !== $k && 1 === (int) ( $lead['lines'][ $k ] ?? 0 );
			if ( $billed > $measured ) {
				if ( $notes_newer && $measured > 0 && ZPREP_Kinds::OTHER !== $k ) {
					continue; // the newer measurements list this kind: their count stands
				}
				if ( ! $notes_newer && $one_line ) {
					$out['plan'][ $k ] = $billed;
					$up                = true;
				} elseif ( 0 === $measured && ZPREP_Kinds::may_add( $k ) ) {
					$out['add'][ $k ] = $billed;
					$covered          = true;
				} else {
					$out['sheet'] += $billed - $measured;
					$covered       = true;
				}
			} elseif ( $billed < $measured && ! $notes_newer ) {
				if ( $billed > 0 && $one_line ) {
					$out['plan'][ $k ] = $billed;
					$down              = true;
				} else {
					$out['over'] = true;
				}
			}
		}
		// No row is ever brought down on a job where something else is billed that the measurements do not have: neither row
		// is changed, a person looks, and the piece that may be missing is covered meanwhile.
		if ( $down && ( $up || $covered ) ) {
			foreach ( $out['plan'] as $k => $n ) {
				$out['sheet'] += max( 0, $n - (int) ( $c['types'][ $k ] ?? 0 ) );
			}
			$out['plan'] = array();
			$out['over'] = true;
		}
		return self::with_sheet( $out );
	}

	/** With no spare sheet set up, a piece nobody gave a size for is covered by nothing: a person looks. */
	private static function with_sheet( array $out ): array {
		if ( $out['sheet'] > 0 && ! ZPREP_Kinds::spare_sheet() ) {
			$out['bare']  = $out['sheet'];
			$out['sheet'] = 0;
			$out['over']  = true;
		}
		return $out;
	}

	/** For the office: what code adds to the job, or why it could not, in one or two sentences ('' when nothing). */
	private static function cover_words( array $add, int $sheet, int $bare = 0 ): string {
		$out = array();
		if ( $add ) {
			/* translators: %s: how many of which kinds of piece. */
			$out[] = sprintf( __( 'Billed and not in the measurements: %s. Added at the standard size, to be trimmed on site.', 'zorderz' ), ZPREP_Kinds::words( array( 'total' => array_sum( $add ), 'types' => $add ) ) );
		}
		if ( $sheet > 0 ) {
			/* translators: 1: how many pieces, 2: the spare sheet's name. */
			$out[] = sprintf( _n( '%1$d more piece is billed than the measurements give a size for. One sheet goes with the job for it, just in case: %2$s.', '%1$d more pieces are billed than the measurements give a size for. One sheet goes with the job for them, just in case: %2$s.', $sheet, 'zorderz' ), $sheet, self::sheet_name() );
		}
		if ( $bare > 0 ) {
			/* translators: %d: how many pieces. */
			$out[] = sprintf( _n( '%d more piece is billed than the measurements give a size for.', '%d more pieces are billed than the measurements give a size for.', $bare, 'zorderz' ), $bare );
		}
		return implode( ' ', $out );
	}

	private static function sheet_name(): string {
		$s   = (array) ZPREP_Kinds::spare_sheet();
		$num = static function ( $n ): string { return rtrim( rtrim( number_format( (float) $n, 2, '.', '' ), '0' ), '.' ); };
		return $s ? $s['label'] . ', ' . $num( $s['w'] ) . '" × ' . $num( $s['h'] ) . '"' : '';
	}

	/* ------------------------------------------------------------------ the check */

	/** Why a job cannot be checked at all: code => what to tell the office. */
	private static function cannot( array $doc, ?array $lead, bool $answered, ?array $a, string $paper ): array {
		$out = array();
		if ( ! $answered ) {
			$out['bill_down'] = __( 'The billing system did not answer, so this job could not be checked.', 'zorderz' );
		} elseif ( empty( $doc['read'] ) || ! $a ) {
			$out['bill_none'] = __( 'This job\'s estimate or invoice was not among the ones read from the billing system.', 'zorderz' );
		} elseif ( ! empty( $doc['inv_unread'] ) ) {
			/* translators: %s: estimate number. */
			$out['inv_unread'] = sprintf( __( 'Estimate #%s has been invoiced, and its invoice was not among the ones read from the billing system. The invoice is the one to check against.', 'zorderz' ), (string) $doc['est_number'] );
		} elseif ( (int) $a['total'] <= 0 ) {
			$out['bill_no_pieces'] = (int) ( $a['minus']['sold']['total'] ?? 0 ) > 0
				? self::say( array( self::minus_lines( $a['minus']['lines'] ?? array(), ! empty( $doc['inv'] ) ), __( 'So no piece is left on it to make.', 'zorderz' ), ! empty( $lead['has_block'] ) ? self::release_words( $lead['tally'], $lead['tally']['types'], $a['minus']['sold']['types'], false, null ) : '' ) )
				/* translators: %s: "invoice #1001" or "estimate #1001". */
				: sprintf( __( 'No line on %s reads as a piece to cut.', 'zorderz' ), $paper );
		}
		if ( null === $lead ) {
			$out['lead_none'] = __( 'No lead with this job\'s measurements was found in the CRM.', 'zorderz' );
		} elseif ( empty( $lead['has_block'] ) ) {
			$out['lead_no_block'] = __( 'The job\'s lead in the CRM has no measurements note.', 'zorderz' );
		}
		return $out;
	}

	/**
	 * What is cut where the bill and the measurements differ.
	 *
	 *   code   why the job waits ('count' | 'kinds'), or '' when code settles it
	 *   said   what to tell the office, either way
	 *   took   'notes' | 'bill' | '': the record the counts were taken from
	 *   plan   kind => count: a measured row brought to the billed count
	 *   add    kind => count: pieces added at the standard size
	 *   sheet  how many pieces the spare sheet is for
	 *   want   how many pieces the job's rows should come to (the spare sheet apart), or null
	 */
	private static function difference( array $doc, array $lead, array $a, string $paper, array $set, int $now ): array {
		$out   = array( 'code' => '', 'said' => '', 'took' => 'bill', 'plan' => array(), 'add' => array(), 'sheet' => 0, 'want' => null );
		$c     = $lead['tally'];
		$base  = (int) $c['total'];
		/* translators: 1: "invoice #1001" or "estimate #1001", 2: how many of which kinds, 3: how many of which kinds. */
		$both  = sprintf( __( '%1$s says %2$s. The measurements say %3$s.', 'zorderz' ), self::capital( $paper ), ZPREP_Kinds::words( $a ), ZPREP_Kinds::words( $c ) );
		$waits = (int) $a['total'] !== $base ? 'count' : 'kinds';
		if ( 'office' === $set['decide'] ) {
			return array_merge( $out, array( 'code' => $waits, 'said' => $both, 'took' => '' ) );
		}
		$nw    = 'newer' === $set['decide'] ? self::newer( $doc, $lead, $now ) : array( 'who' => 'bill', 'said' => '', 'cross' => '', 'hold' => false );
		// A person's note may be the reason for the difference: nothing is added to such a job, and nothing is said to have been.
		$cover = $set['cover'] && 0 === (int) $lead['people'];
		$bill  = __( 'The bill is not what is being cut: change it in the Estimates app if it should be.', 'zorderz' );
		$notes = __( 'Prep cuts the measurements.', 'zorderz' );
		if ( 'notes' === $nw['who'] ) {
			return array_merge( $out, array( 'took' => 'notes', 'want' => $base, 'said' => implode( ' ', array( $both, $nw['said'], $notes, $bill ) ) ) );
		}
		if ( $nw['hold'] ) {
			// The measurements are the newer record and leave out something that is billed: their own rows stand, and what they
			// leave out is covered, or a person looks.
			$st = $cover ? self::settle( $a, $lead, true ) : null;
			if ( ! $st || $st['over'] ) {
				$person = __( 'The two do not list the same kinds of piece, so a person checks which is right.', 'zorderz' );
				return array_merge( $out, array( 'code' => $waits, 'took' => '', 'add' => $st['add'] ?? array(), 'sheet' => $st['sheet'] ?? 0, 'said' => self::say( array( $both, $st ? self::cover_words( $st['add'], $st['sheet'], $st['bare'] ) : '', $nw['said'], $person ) ) ) );
			}
			return array_merge( $out, array( 'took' => 'notes', 'add' => $st['add'], 'sheet' => $st['sheet'], 'want' => $base + array_sum( $st['add'] ), 'said' => self::say( array( $both, $nw['said'], $notes, self::cover_words( $st['add'], $st['sheet'] ), $bill ) ) ) );
		}
		$tail = array( $nw['said'], $nw['cross'] );
		$plan = self::follow_plan( $a, $lead );
		if ( $plan ) {
			return array_merge( $out, array( 'plan' => $plan, 'want' => (int) $a['total'], 'said' => self::say( array_merge( array( $both, __( 'Each of those kinds was measured in one size, so Prep cuts the billed count at that size.', 'zorderz' ) ), $tail ) ) ) );
		}
		$st = $cover ? self::settle( $a, $lead, false ) : null;
		if ( $st && ! $st['over'] && ( $st['plan'] || $st['add'] || $st['sheet'] ) ) {
			$want = $base + array_sum( $st['add'] );
			foreach ( $st['plan'] as $k => $n ) {
				$want += $n - (int) ( $c['types'][ $k ] ?? 0 );
			}
			$one = $st['plan'] ? __( 'Where the measurements give a kind in one size, Prep cuts the billed count at that size.', 'zorderz' ) : '';
			return array_merge( $out, array( 'plan' => $st['plan'], 'add' => $st['add'], 'sheet' => $st['sheet'], 'want' => $want, 'said' => self::say( array_merge( array( $both, $one, self::cover_words( $st['add'], $st['sheet'] ) ), $tail ) ) ) );
		}
		// A person looks. What may be missing is still covered meanwhile: the installer is never sent off short.
		return array_merge( $out, array( 'code' => $waits, 'took' => '', 'add' => $st['add'] ?? array(), 'sheet' => $st['sheet'] ?? 0, 'said' => self::say( array_merge( array( $both, $st ? self::cover_words( $st['add'], $st['sheet'], $st['bare'] ) : '' ), $tail ) ) ) );
	}

	/**
	 * A document with a line below 0 that speaks of a piece, where the measurements count otherwise or the line can be read
	 * either way. Was a piece taken off, or was only money given back? A wrong guess is a piece too few on the day of the
	 * installation, so code settles nothing by the document's count, whichever record is newer: a person looks, and is told what
	 * a release leaves the job. Same shape as difference().
	 *
	 * What is short meanwhile is covered as on any job that waits. A kind the line does not speak of: up to what was sold. The
	 * kind it does: up to what is left of it whatever the answer is (5 sold and 1 that may be off are 4 at least; money given
	 * back leaves all 5).
	 *
	 * @param int|null $rows how many pieces Prep last read from the notes of this record, or null.
	 */
	private static function minus_question( array $doc, array $lead, array $a, string $paper, array $set, ?int $rows, int $now ): array {
		$c     = $lead['tally'];
		$minus = $a['minus'];
		$st    = array( 'add' => array(), 'sheet' => 0, 'bare' => 0 );
		$newer = '';
		if ( 'office' !== $set['decide'] && $set['cover'] && 0 === (int) $lead['people'] ) {
			$nw    = 'newer' === $set['decide'] ? self::newer( $doc, $lead, $now ) : array( 'who' => 'bill', 'said' => '', 'hold' => false );
			$newer = 'notes' === $nw['who'] || $nw['hold'] ? $nw['said'] : '';
			$st    = 'notes' === $nw['who'] ? $st : self::cover_meanwhile( $minus, $lead, $nw['hold'] );
		}
		$has = $c['types'];
		foreach ( $st['add'] as $k => $n ) {
			$has[ $k ] = ( $has[ $k ] ?? 0 ) + $n;
		}
		ksort( $has );
		// The kinds in question: those the lines name, or, where one names a kind that is not sold, every kind that is.
		$sold  = $minus['sold']['types'];
		$named = $minus['named']['types'];
		$named = array_diff_key( $named, $sold ) ? $sold : $named;
		$whole = ! empty( $c['bundle'] ) || ! empty( $minus['sold']['bundle'] );
		// Said of the job: the kinds in question, and any other of which it has not what is billed. The rest agrees.
		$show  = array_filter( $has, static function ( $n, $k ) use ( $named, $sold ) { return isset( $named[ $k ] ) || (int) $n !== (int) ( $sold[ $k ] ?? 0 ); }, ARRAY_FILTER_USE_BOTH );
		// What the job is short of, should every piece be made after all: of the kinds in question, and of any other that no sheet goes for.
		$more  = $whole ? array() : array_filter( $st['sheet'] > 0 ? array_intersect_key( $sold, $named ) : $sold, static function ( $n, $k ) use ( $has ) { return $n > ( $has[ $k ] ?? 0 ); }, ARRAY_FILTER_USE_BOTH );
		$more  = $whole && (int) $c['total'] < (int) $minus['sold']['total'] ? ZPREP_Kinds::words( array( 'total' => (int) $minus['sold']['total'] ) )
			: ( $more ? ( 1 === count( $show + $named + $more ) ? (string) reset( $more ) : ZPREP_Kinds::words( array( 'total' => array_sum( $more ), 'types' => $more ) ) ) : '' );
		$want  = (int) $c['total'] + array_sum( $st['add'] );
		$lines = (array) ( $minus['lines'] ?? array() );
		$costs = self::shows_money() ? array_values( array_unique( array_merge( array(), ...array_map( static function ( $l ) { return array_map( static function ( $p ) use ( $l ) { return self::price_words( (float) $p, (string) $l['code'] ); }, (array) $l['one'] ); }, array_slice( $lines, 0, 2 ) ) ) ) ) : array();
		$said  = array(
			self::minus_lines( $lines, ! empty( $doc['inv'] ) ),
			$costs
				/* translators: %s: what one piece was sold for, or several such prices. The line has another price, and that is why the question is asked. */
				? sprintf( __( 'Was a piece at %s taken off, or is it only money?', 'zorderz' ), implode( ' / ', array_slice( $costs, 0, 3 ) ) )
				: __( 'Was a piece taken off, or is it only money?', 'zorderz' ),
			$newer,
			self::cover_words( $st['add'], $st['sheet'] ),
			self::release_words( $c, $show, $named, $st['sheet'] > 0, null !== $rows && $rows !== $want ? $rows : null ),
			/* translators: %s: how many, or how many of which kinds. */
			'' !== $more ? sprintf( __( 'For %s, correct the measurements.', 'zorderz' ), $more ) : '',
		);
		return array(
			'code'  => (int) $a['total'] === (int) $c['total'] && ! self::same( $a, $c ) ? 'kinds' : 'count',
			'said'  => self::say( $said ),
			'took'  => '',
			'plan'  => array(),
			'add'   => $st['add'],
			'sheet' => $st['sheet'],
			'want'  => $want,
		);
	}

	/** @var int|null for whom the checks are worded; null: the person signed in. */
	public static ?int $reader = null;

	/** May the reader see a price? A card in Prep shows none, so the question has one only for somebody who may see what the business sells for. */
	private static function shows_money(): bool {
		return class_exists( 'ZDZ_Data_Permissions' ) && ZDZ_Data_Permissions::can( self::$reader ?? (int) get_current_user_id(), 'view_company_revenue' );
	}

	/** Words without the amounts that stand in them. */
	private static function without_amounts( string $words ): string {
		return class_exists( 'ZDZ_Money_Text' ) ? ZDZ_Money_Text::without( $words ) : (string) preg_replace( '/-?\s*\p{Sc}\s*\d[\d.,]*|-?\d[\d.,]*\s*\p{Sc}/u', '', $words );
	}

	/** An amount in the document's own currency: "-$25.00". */
	private static function price_words( float $v, string $code ): string {
		if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
			return ( $v < 0 ? '-' : '' ) . trim( $code . ' ' . number_format( abs( $v ), 2 ) );
		}
		return ( $v < 0 ? '-' : '' ) . ( '' !== $code ? ZDZ_Business_Profile::sign_for( $code ) : ZDZ_Business_Profile::sign() ) . ZDZ_Business_Profile::number( abs( $v ), ZDZ_Business_Profile::minor_digits( $code ) );
	}

	/** The lines a person is asked about, in the document's own words and with what they give back: the first two of them. */
	private static function minus_lines( array $lines, bool $invoice ): string {
		$out   = array();
		$money = self::shows_money();
		$said  = false; // is an amount said? A line without one needs a word for what it does
		foreach ( array_slice( $lines, 0, 2 ) as $l ) {
			if ( ! $money || ! is_numeric( $l['price'] ?? null ) ) {
				$out[] = '"' . ( $money ? $l['words'] : trim( self::without_amounts( (string) $l['words'] ) ) ) . '"';
				continue;
			}
			$said  = true;
			$qty   = (float) $l['qty'];
			$price = (float) $l['price'];
			// "12 × -$3.00" where the price is what tells; "-$170.00" for two pieces at 85.00.
			$sum   = $price < 0 && $qty > 1 ? rtrim( rtrim( number_format( $qty, 2, '.', '' ), '0' ), '.' ) . ' × ' . self::price_words( $price, (string) $l['code'] ) : self::price_words( $qty * $price, (string) $l['code'] );
			/* translators: 1: the words of a line of an invoice, 2: its amount, below 0. */
			$out[] = sprintf( __( '"%1$s" for %2$s', 'zorderz' ), $l['words'], $sum );
		}
		$paper = $invoice ? __( 'The invoice', 'zorderz' ) : __( 'The estimate', 'zorderz' );
		if ( ! $out ) {
			/* translators: %s: "The invoice" or "The estimate". */
			return sprintf( __( '%s has a line that gives something back.', 'zorderz' ), $paper );
		}
		if ( 1 === count( $out ) ) {
			return $said
				/* translators: 1: "The invoice" or "The estimate", 2: a line in its own words and its amount, such as "Prepayment" for -$500.00 */
				? sprintf( __( '%1$s has a line %2$s.', 'zorderz' ), $paper, $out[0] )
				/* translators: 1: "The invoice" or "The estimate", 2: a line in its own words. */
				: sprintf( __( '%1$s has a line %2$s that gives something back.', 'zorderz' ), $paper, $out[0] );
		}
		$both = $said
			/* translators: 1: "The invoice" or "The estimate", 2 and 3: a line in its own words and its amount, such as "Prepayment" for -$500.00 */
			? sprintf( __( '%1$s has the lines %2$s and %3$s.', 'zorderz' ), $paper, $out[0], $out[1] )
			/* translators: 1: "The invoice" or "The estimate", 2 and 3: a line in its own words. */
			: sprintf( __( '%1$s has the lines %2$s and %3$s that give something back.', 'zorderz' ), $paper, $out[0], $out[1] );
		$rest = count( $lines ) - 2;
		/* translators: %d: how many. */
		return $rest > 0 ? $both . ' ' . sprintf( _n( '%d more line gives something back.', '%d more lines give something back.', $rest, 'zorderz' ), $rest ) : $both;
	}

	/** What is added to a job while a person is asked about a line below 0: { add, sheet, bare }, as settle() gives them. */
	private static function cover_meanwhile( array $minus, array $lead, bool $notes_newer ): array {
		$c    = $lead['tally'];
		$sold = $minus['sold']['types'];
		$have = $c['types'];
		$gone = $minus['gone'];
		if ( ! empty( $minus['sold']['bundle'] ) || ! empty( $c['bundle'] ) ) {
			$sure = max( 0, (int) $minus['sold']['total'] - (int) $gone['total'] );
			return self::settle( array( 'total' => $sure, 'types' => array(), 'bundle' => true ), $lead, $notes_newer );
		}
		foreach ( array_keys( $minus['named']['types'] ) as $k ) {
			$left = max( 0, (int) ( $sold[ $k ] ?? 0 ) - (int) ( $gone['types'][ $k ] ?? 0 ) );
			if ( $left > (int) ( $have[ $k ] ?? 0 ) ) {
				$sold[ $k ] = $left;
			} else {
				unset( $sold[ $k ], $have[ $k ] ); // enough of it, whatever the answer is
			}
		}
		$tally = static function ( array $types ): array { return array( 'total' => array_sum( $types ), 'types' => $types, 'bundle' => false ); };
		$st    = self::settle( $tally( $sold ), array( 'tally' => $tally( $have ) ) + $lead, $notes_newer );
		// A measured row is brought up only on a job that matches. Until then what it is short of is the spare sheet's.
		$st['sheet'] += $st['bare'];
		foreach ( $st['plan'] as $k => $n ) {
			$st['sheet'] += max( 0, $n - (int) ( $have[ $k ] ?? 0 ) );
		}
		return self::with_sheet( array_merge( $st, array( 'bare' => 0 ) ) );
	}

	/**
	 * What a job is made as when it is released now, in one sentence. A kind in question of which there is none is named too.
	 *
	 * @param array    $c     the measurements' tally.
	 * @param array    $has   kind => how many, with what code adds: the kinds to name.
	 * @param array    $named the kinds in question.
	 * @param bool     $sheet does the spare sheet go with it?
	 * @param int|null $read  how many pieces Prep read, where that is another number: what was read is what is cut.
	 */
	private static function release_words( array $c, array $has, array $named, bool $sheet, ?int $read ): string {
		if ( null !== $read ) {
			/* translators: %s: how many pieces. */
			return sprintf( __( 'If you release now, the job is made with the %s that Prep read from the notes.', 'zorderz' ), ZPREP_Kinds::words( array( 'total' => $read ) ) );
		}
		$parts = $has || ! empty( $c['bundle'] ) ? array( ZPREP_Kinds::words( ! empty( $c['bundle'] ) ? $c : array( 'total' => array_sum( $has ), 'types' => $has ) ) ) : array();
		foreach ( empty( $c['bundle'] ) ? array_keys( array_diff_key( $named, $has ) ) : array() as $k ) {
			if ( ZPREP_Kinds::OTHER !== (string) $k ) {
				/* translators: %s: a kind of piece. */
				$parts[] = sprintf( __( 'no %s', 'zorderz' ), ZPREP_Settings::kind_label( (string) $k ) );
			}
		}
		return $sheet
			/* translators: %s: how many of which kinds. */
			? sprintf( __( 'If you release now, the job is made with %s, and the spare sheet goes with it.', 'zorderz' ), implode( ', ', $parts ) )
			/* translators: %s: how many of which kinds. */
			: sprintf( __( 'If you release now, the job is made with %s.', 'zorderz' ), implode( ', ', $parts ) );
	}

	private static function say( array $sentences ): string {
		return implode( ' ', array_filter( array_map( 'trim', $sentences ), 'strlen' ) );
	}

	private static function capital( string $s ): string {
		return function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 ) : ucfirst( $s );
	}

	/**
	 * The check of one job.
	 *
	 * @param array      $doc      the bill's side (doc_for(), with doc_seen()).
	 * @param array|null $lead     the notes' side (lead_side()), or null when no lead's notes were read.
	 * @param bool       $answered did the billing system answer for both of its lists.
	 * @param int|null   $rows     how many pieces Prep last read from the notes of THIS record, or null.
	 * @return array{answer:string,codes:string[],diffs:string[],follows:string[],fp:string,release_fp:string,paper:string,
	 *               billed:int,plan:array,took:string,add:array,sheet:int,want:int,base:int}
	 */
	public static function compare( array $doc, ?array $lead, bool $answered = true, ?int $rows = null, ?int $now = null ): array {
		$set     = self::settings();
		$a       = $doc['inv'] ?? $doc['est'] ?? null;
		$paper   = self::paper( $doc );
		$cant    = self::cannot( $doc, $lead, $answered, $a, $paper );
		$codes   = array_keys( $cant );
		$diffs   = array_values( $cant );
		$follows = array();
		$d       = array( 'code' => '', 'said' => '', 'took' => '', 'plan' => array(), 'add' => array(), 'sheet' => 0, 'want' => null );
		$waits   = array();
		if ( ! $cant ) {
			$c = $lead['tally'];
			if ( ! empty( $doc['est'] ) && ! empty( $doc['inv'] ) && (int) $doc['est']['total'] > 0 && ! self::same( $doc['est'], $doc['inv'] ) ) {
				/* translators: 1: estimate number, 2: how many of which kinds, 3: invoice number, 4: how many of which kinds. */
				$said = sprintf( __( 'Estimate #%1$s says %2$s. Invoice #%3$s says %4$s.', 'zorderz' ), $doc['est_number'], ZPREP_Kinds::words( $doc['est'] ), $doc['inv_number'], ZPREP_Kinds::words( $doc['inv'] ) );
				// Both times are the billing system's own, so they compare as they are; five minutes for an invoice made from an
				// estimate saved in the same moment. An estimate changed after its invoice, or a time that cannot be read: a person.
				$eu = self::unix( (string) ( $doc['dates']['est_updated'] ?? '' ) );
				$iu = self::unix( (string) ( $doc['dates']['inv_updated'] ?? '' ) );
				if ( 'office' !== $set['decide'] && $eu > 0 && $iu > 0 && $eu <= $iu + 300 ) {
					$follows[] = $said . ' ' . __( 'The invoice is the newer of the two, so it is the one used.', 'zorderz' );
				} else {
					$waits['est_inv'] = $said;
				}
			}
			if ( (int) $c['total'] <= 0 ) {
				/* translators: 1: "invoice #1001" or "estimate #1001", 2: how many of which kinds. */
				$waits['no_pieces'] = sprintf( __( 'The measurements note names no piece to cut. %1$s says %2$s.', 'zorderz' ), self::capital( $paper ), ZPREP_Kinds::words( $a ) );
			} elseif ( ! empty( $a['minus'] ) && ( $a['minus']['ask'] || ! self::same( $a, $c ) ) ) {
				$d                   = self::minus_question( $doc, $lead, $a, $paper, $set, $rows, $now ?? time() );
				$waits[ $d['code'] ] = $d['said'];
			} elseif ( ! self::same( $a, $c ) ) {
				$d = self::difference( $doc, $lead, $a, $paper, $set, $now ?? time() );
				if ( '' !== $d['code'] ) {
					$waits[ $d['code'] ] = $d['said'];
				} else {
					array_unshift( $follows, $d['said'] );
				}
			}
			if ( (int) $lead['people'] > 0 ) {
				/* translators: %d: how many notes. */
				$waits['note'] = sprintf( _n( '%d note on the lead was written by a person. Code cannot read a person\'s note, so a person checks it.', '%d notes on the lead were written by a person. Code cannot read a person\'s note, so a person checks them.', (int) $lead['people'], 'zorderz' ), (int) $lead['people'] );
			}
			// What Prep read is held to what the job should come to. Where nothing was settled, a reading that is what is billed or
			// what was measured says nothing new.
			$right = null !== $d['want'] ? array( $d['want'] ) : array( (int) $a['total'], (int) $c['total'] + array_sum( $d['add'] ) );
			if ( null !== $rows && ! in_array( $rows, $right, true ) ) {
				/* translators: 1: how many pieces were read, 2: how many there should be. */
				$waits['rows'] = sprintf( __( 'Prep read %1$s from the notes. The job should come to %2$s.', 'zorderz' ), ZPREP_Kinds::words( array( 'total' => $rows ) ), ZPREP_Kinds::words( array( 'total' => $right[0] ) ) );
			}
			$codes = array_keys( $waits );
			$diffs = array_values( $waits );
		}
		// The record as it stands: the two documents, the measurements, what people wrote.
		$fp   = sha1( (string) wp_json_encode( array(
			self::count_alone( $doc['est'] ?? null ), self::count_alone( $doc['inv'] ?? null ), (string) ( $doc['est_number'] ?? '' ), (string) ( $doc['inv_number'] ?? '' ), ! empty( $doc['inv_unread'] ), self::lead_fp( $lead ),
		) ) );
		$base = ! $cant ? (int) $lead['tally']['total'] : -1;
		foreach ( $d['plan'] as $k => $n ) {
			$base += $n - (int) ( $lead['tally']['types'][ $k ] ?? 0 );
		}
		return array(
			'answer'     => $cant ? self::CANT : ( $waits ? self::DIFFERS : self::MATCHED ),
			'codes'      => $codes,
			'diffs'      => $diffs,
			'follows'    => $follows, // what Prep cuts and by which record: for the office to read, never a reason to wait
			'fp'         => $fp,
			// What a release is a release OF: this record, with exactly these differences (and this reading of it).
			'release_fp' => sha1( $fp . '|' . implode( ',', $codes ) . '|' . ( in_array( 'rows', $codes, true ) ? (string) $rows : '' ) ),
			'paper'      => $paper,
			'billed'     => $a ? (int) $a['total'] : -1,
			'plan'       => $d['plan'],
			'took'       => $d['took'],
			'add'        => $d['add'],
			'sheet'      => $d['sheet'],
			'want'       => null !== $d['want'] ? $d['want'] : -1,
			'base'       => $base, // what the rows come to after the plan, before anything is added
		);
	}

	/** May a manager release this one? Not a job nobody could open, or that is not one job. */
	public static function can_release( array $c ): bool {
		return '' !== (string) ( $c['key'] ?? '' ) && ! array_intersect( (array) $c['codes'], self::HOLDS );
	}

	/** A check that cannot be right and cannot be released: nothing is kept about it. */
	private static function hold( array $c, string $code, string $why ): array {
		return array_merge( $c, array( 'answer' => self::CANT, 'codes' => array( $code ), 'diffs' => array( $why ), 'follows' => array(), 'released' => false, 'ok' => false, 'kept' => true ) );
	}

	/** The key a job's answer is kept under: its estimate number where one is known, else its lead, else its card's number. */
	public static function job_key( string $est_number, int $lead_id = 0, string $card_number = '' ): string {
		$clean = array( 'ZDZ_Doc_Number', 'clean' );
		if ( '' !== $clean( $est_number ) ) {
			return 'est:' . $clean( $est_number );
		}
		if ( $lead_id > 0 ) {
			return 'lead:' . $lead_id;
		}
		return '' !== $clean( $card_number ) ? 'card:' . $clean( $card_number ) : '';
	}

	/** Is a kept answer still fresh enough to stand in for one that could not be worked out? */
	private static function in_grace( ?array $row, int $now ): bool {
		return $row && $now - self::unix( (string) $row['checked_at'] ) <= (int) apply_filters( 'zprep_match_grace_seconds', self::GRACE_S );
	}

	/** What a kept row says, over a check that could not be made now. */
	private static function as_kept( array $c, array $row, string $why ): array {
		$c['answer']     = (string) $row['answer'];
		$c['codes']      = array_values( array_filter( explode( ',', (string) $row['codes'] ), 'strlen' ) );
		$c['diffs']      = self::MATCHED === $c['answer'] ? array() : array( $why );
		$c['follows']    = array();
		$c['fp']         = (string) $row['fp'];
		$c['release_fp'] = (string) $row['release_fp'];
		$c['kept']       = true;
		return $c;
	}

	private static function with_release( array $c, ?array $row ): array {
		$c['released']    = $row && '' !== (string) $row['released_fp'] && (string) $row['released_fp'] === $c['release_fp'];
		$c['released_by'] = $c['released'] ? (int) $row['released_by'] : 0;
		$c['released_at'] = $c['released'] ? (string) $row['released_at'] : '';
		$c['ok']          = self::MATCHED === $c['answer'] || $c['released'];
		return $c;
	}

	/**
	 * One job's check, with what is kept about it: compare(), and key, est_number, lead_id, lead_fp, people, snips, released,
	 * released_by, released_at, ok (it may be made), kept (it stands on an earlier answer: nothing is written), read_known
	 * (Prep has read the notes of this very record).
	 *
	 * @param array|null $row the row kept under $key (ZPREP_Match_Store::rows_for()), or null.
	 */
	public static function check_one( array $doc, ?array $lead, bool $answered, ?array $row, string $key, string $est, int $lead_id, int $now ): array {
		$doc   = self::doc_seen( $doc, $row, $now );
		$c     = self::compare( $doc, $lead, $answered, null, $now );
		$known = $row && (int) $row['rows_total'] >= 0 && (string) $row['rows_fp'] === $c['fp'];
		if ( $known ) {
			$c = self::compare( $doc, $lead, $answered, (int) $row['rows_total'], $now );
		}
		$c['kept'] = false;
		// The billing system did not answer: an answer given a short while ago, about the same measurements and notes, stands.
		if ( ! $answered && $row && in_array( (string) $row['answer'], array( self::MATCHED, self::DIFFERS ), true ) && self::in_grace( $row, $now ) && (string) $row['lead_fp'] === self::lead_fp( $lead ) ) {
			$c = self::as_kept( $c, $row, __( 'The billing system did not answer just now. When it last did, this job did not match.', 'zorderz' ) );
		}
		$c = self::with_release( $c, $row );
		return array_merge( $c, array(
			'key'        => $key,
			'est_number' => $est,
			'lead_id'    => $lead_id,
			'lead_fp'    => self::lead_fp( $lead ),
			'people'     => $lead ? (int) $lead['people'] : 0,
			'snips'      => $lead ? (array) $lead['snips'] : array(),
			'read_known' => $known,
		) );
	}

	/**
	 * Check every card of a queue.
	 *
	 * @param array[] $jobs     queue cards. A card read from the CRM carries 'match_c' (lead_side()).
	 * @param array   $ix       index_lists().
	 * @param bool    $answered both billing lists answered.
	 * @param array   $stored   job key => the kept row.
	 * @param array   $sides    card number => lead_side(), for cards with no lead of their own (looked up; empty: none found).
	 * @param array   $pending  card number => true: its lead was not looked for on this build.
	 * @return array job index => its check. A card that is only a possible job has none.
	 */
	public static function check_cards( array $jobs, array $ix, bool $answered, array $stored, array $sides, int $now, array $pending = array() ): array {
		$out = array();
		foreach ( $jobs as $i => $job ) {
			if ( ! is_array( $job ) || ! empty( $job['billing_possible'] ) ) {
				continue;
			}
			$num     = (string) ( $job['estimate_number'] ?? '' );
			$lead_id = (int) ( $job['lead_id'] ?? 0 );
			$lead    = self::side_of( $job, $sides );
			$doc     = self::doc_for( $job, $lead, $ix );
			$est     = self::estimate_of( $job, $lead, $doc );
			$key     = self::job_key( $est, $lead_id, $num );
			$row     = $stored[ $key ] ?? null;
			$c       = self::check_one( $doc, $lead, $answered, $row, $key, $est, $lead_id, $now );
			if ( '' === $key ) {
				$c = self::hold( $c, 'no_key', __( 'This card has no estimate number and no lead, so it could not be checked.', 'zorderz' ) );
			} elseif ( null === $lead && ! empty( $pending[ $num ] ) ) {
				// Its lead was not looked for just now (a few are, each time). What is kept about it stands until it is, while the bill
				// is what it was then, and for the length of the grace at most. Nothing is written, so it does not flicker.
				$was = $row ? json_decode( (string) $row['bill_json'], true ) : null;
				if ( $row && '' !== (string) $row['answer'] && '' !== (string) $row['lead_fp'] && is_array( $was ) && self::doc_same( $was, $doc ) && self::in_grace( $row, $now ) ) {
					$c = self::with_release( self::as_kept( $c, $row, __( 'This job did not match when it was last checked. Load the list again in a moment for the details.', 'zorderz' ) ), $row );
				}
				$c['kept'] = true;
			}
			$out[ $i ] = $c;
		}
		// Two cards under one key are two records that cannot both be the job. Neither is right, and nothing is kept, until
		// there is one. (The same record twice is kept once.)
		$by_key = array();
		foreach ( $out as $i => $c ) {
			if ( '' !== $c['key'] ) {
				$by_key[ $c['key'] ][] = $i;
			}
		}
		foreach ( $by_key as $idx ) {
			if ( count( $idx ) < 2 ) {
				continue;
			}
			$one = 1 === count( array_unique( array_map( static function ( $i ) use ( $out ) { return $out[ $i ]['fp']; }, $idx ) ) );
			foreach ( $idx as $n => $i ) {
				if ( ! $one ) {
					$out[ $i ] = self::hold( $out[ $i ], 'dup', __( 'Two cards in this list are under this one estimate number, and they do not say the same. One of the two leads has to go, or be corrected.', 'zorderz' ) );
				} elseif ( $n > 0 ) {
					$out[ $i ]['kept'] = true;
				}
			}
		}
		return $out;
	}

	/** The notes' side of a card: its own lead's, else the one looked up under its number; null when none is known. */
	public static function side_of( array $job, array $sides ): ?array {
		$own = $job['match_c'] ?? null;
		if ( is_array( $own ) ) {
			return $own;
		}
		$by = $sides[ (string) ( $job['estimate_number'] ?? '' ) ] ?? null;
		return is_array( $by ) && $by ? $by : null;
	}

	/** The estimate number a card's answer is kept under: its document's, else its measurements', else its own (never an invoice's). */
	private static function estimate_of( array $job, ?array $lead, array $doc ): string {
		if ( '' !== $doc['est_number'] ) {
			return $doc['est_number'];
		}
		if ( $lead && '' !== (string) $lead['est'] ) {
			return (string) $lead['est'];
		}
		return 'invoice' === (string) ( $job['billing_source'] ?? '' ) ? '' : (string) ( $job['estimate_number'] ?? '' );
	}

	/** Counts for the office: how many cards got each answer. */
	public static function summary( array $checks ): array {
		$s = array( 'matched' => 0, 'released' => 0, 'differs' => 0, 'cant' => 0, 'waiting' => 0, 'note_only' => 0 );
		foreach ( $checks as $c ) {
			if ( self::MATCHED === $c['answer'] ) {
				++$s['matched'];
			} elseif ( $c['released'] ) {
				++$s['released'];
			} else {
				++$s['waiting'];
				++$s[ self::CANT === $c['answer'] ? 'cant' : 'differs' ];
				$s['note_only'] += array( 'note' ) === $c['codes'] ? 1 : 0;
			}
		}
		return $s;
	}

	/* ------------------------------------------------------------------ the rows Prep read */

	/** The kind of a row Prep read: by the line it was read from, else by what it is typed as, else by its own words. */
	public static function row_kind( array $m ): string {
		$k = ZPREP_Kinds::of_text( trim( (string) ( $m['source_line'] ?? '' ) ) );
		if ( '' !== $k ) {
			return $k;
		}
		$own = (string) ( $m['kind'] ?? '' );
		if ( '' !== $own && ( null !== ZPREP_Kinds::get( $own ) || is_array( ZPREP_Settings::item_get( $own ) ) ) ) {
			return $own;
		}
		return ZPREP_Kinds::of_text( trim( (string) ( $m['notes'] ?? '' ) . ' ' . str_replace( array( '_', '-' ), ' ', $own ) ) );
	}

	/** Is this row one of the job's pieces? Not the spare sheet, and not a ready-made unit or another product line's. */
	private static function counts( $m ): bool {
		if ( ! is_array( $m ) || (int) ( $m['qty'] ?? 0 ) <= 0 || ZPREP_Kinds::SHEET === (string) ( $m['kind'] ?? '' ) ) {
			return false;
		}
		return ZPREP_Settings::is_cuttable_piece( (string) ( $m['kind'] ?? '' ), 'rectangle' ) && ! ZPREP_Kinds::is_not_cut_here( (string) ( $m['source_line'] ?? '' ) );
	}

	/** What Prep read, as one number: the pieces it cuts. */
	public static function rows_total( array $rows ): int {
		$n = 0;
		foreach ( $rows as $m ) {
			$n += self::counts( $m ) ? (int) $m['qty'] : 0;
		}
		return $n;
	}

	/**
	 * Bring the rows Prep read to the billed counts of a follow_plan(). A kind is changed only when exactly one row is of it,
	 * and only while that row still says what the measurements do: a count the reader already moved is somebody's later note.
	 *
	 * @param array $measured kind => how many the measurement block gives.
	 * @return array{0:array,1:int} the rows, and how many were changed.
	 */
	public static function follow_rows( array $rows, array $plan, string $paper, array $measured ): array {
		$by = array();
		foreach ( $rows as $i => $m ) {
			if ( self::counts( $m ) ) {
				$by[ self::row_kind( $m ) ][] = $i;
			}
		}
		$n = 0;
		foreach ( $plan as $kind => $want ) {
			$at = $by[ $kind ] ?? array();
			if ( (int) $want <= 0 || 1 !== count( $at ) ) {
				continue;
			}
			$had = (int) $rows[ $at[0] ]['qty'];
			if ( $had === (int) $want || $had !== (int) ( $measured[ $kind ] ?? -1 ) ) {
				continue;
			}
			$rows[ $at[0] ]['qty'] = (int) $want;
			/* translators: 1: the count in the notes, 2: the count billed, 3: "invoice #1001" or "estimate #1001". */
			$rows[ $at[0] ]['adjustment'] = trim( (string) ( $rows[ $at[0] ]['adjustment'] ?? '' ) . ' ' . sprintf( __( 'Quantity %1$d to %2$d, as billed on %3$s.', 'zorderz' ), $had, (int) $want, $paper ) );
			++$n;
		}
		return array( $rows, $n );
	}

	/** The colour most of a job's pieces are: what code adds is cut in it. */
	public static function main_color( array $rows ): string {
		$n = array();
		foreach ( $rows as $m ) {
			$c = is_array( $m ) ? strtolower( trim( (string) ( $m['color'] ?? '' ) ) ) : '';
			if ( '' !== $c ) {
				$n[ $c ] = ( $n[ $c ] ?? 0 ) + max( 1, (int) ( $m['qty'] ?? 1 ) );
			}
		}
		arsort( $n );
		return $n ? (string) array_key_first( $n ) : ZPREP_Settings::default_color();
	}

	/**
	 * The rows code adds to a job: each kind of $add at its standard size, and one spare sheet for $sheet pieces nobody gave a
	 * size for. The note under each is the short reason the person cutting reads.
	 */
	public static function cover_rows( array $add, int $sheet, string $color, bool $invoiced, string $paper ): array {
		$rows = array();
		$row  = static function ( string $kind, int $qty, array $size, string $note, string $why ) use ( $color ): array {
			return array(
				'kind' => $kind, 'qty' => $qty, 'width_in' => $size['w'], 'height_in' => $size['h'], 'shape' => 'rectangle', 'color' => $color, 'side' => '',
				'source_line' => '', 'confidence' => 100, 'customer_install' => false, 'notes' => $note, 'adjustment' => $why, 'added' => true,
			);
		};
		foreach ( $add as $kind => $n ) {
			$size = ZPREP_Settings::default_dimensions_for( (string) $kind );
			if ( (int) $n <= 0 || ! $size ) {
				continue;
			}
			$rows[] = array( 'size_source' => 'standard' ) + $row(
				(string) $kind,
				(int) $n,
				$size,
				$invoiced ? __( 'On the invoice, not in the measurements: standard size, trimmed on site.', 'zorderz' ) : __( 'On the estimate, not in the measurements: standard size, trimmed on site.', 'zorderz' ),
				/* translators: 1: how many, 2: "invoice #1001" or "estimate #1001". */
				sprintf( __( 'Added: %1$d at the standard size, as billed on %2$s.', 'zorderz' ), (int) $n, $paper )
			);
		}
		$spare = ZPREP_Kinds::spare_sheet();
		if ( $sheet > 0 && $spare ) {
			$rows[] = $row(
				ZPREP_Kinds::SHEET,
				1,
				$spare,
				$invoiced
					/* translators: %d: how many pieces. */
					? sprintf( _n( 'Just in case: %d more piece is on the invoice than the measurements give a size for. The installer cuts it from this sheet on site.', 'Just in case: %d more pieces are on the invoice than the measurements give a size for. The installer cuts them from this sheet on site.', $sheet, 'zorderz' ), $sheet )
					/* translators: %d: how many pieces. */
					: sprintf( _n( 'Just in case: %d more piece is on the estimate than the measurements give a size for. The installer cuts it from this sheet on site.', 'Just in case: %d more pieces are on the estimate than the measurements give a size for. The installer cuts them from this sheet on site.', $sheet, 'zorderz' ), $sheet ),
				/* translators: 1: how many pieces, 2: "invoice #1001" or "estimate #1001". */
				sprintf( __( 'Added: one spare sheet, for %1$d with no size on %2$s.', 'zorderz' ), $sheet, $paper )
			);
		}
		return $rows;
	}

	/**
	 * A card shows what the job will be: where the check settles its count, that count, and not the one in the measurements.
	 * A plan preview on the card gives way only when it is plainly of the old count; any other is somebody's later work.
	 */
	public static function follow_card( array $job, array $c, array $lead ): array {
		if ( self::MATCHED !== $c['answer'] || $c['want'] <= 0 || ( ! $c['plan'] && ! $c['add'] && $c['sheet'] <= 0 ) ) {
			return $job;
		}
		$want = $c['want'] + ( $c['sheet'] > 0 ? 1 : 0 );
		if ( isset( $job['plan_preview'] ) ) {
			$shown = (int) ( $job['plan_preview']['pieces'] ?? 0 );
			if ( $shown !== $want && $shown !== (int) $lead['tally']['total'] ) {
				return $job;
			}
			if ( $shown !== $want ) {
				unset( $job['plan_preview'] );
			}
		}
		$job['cut_count'] = $want;
		return $job;
	}

	/* ------------------------------------------------------------------ what other apps may ask */

	/**
	 * Six read-only answers for other apps. Each filter starts from null, and null back means Prep did not answer. They are
	 * given only while the check is on, do not depend on who is signed in, and call no other service.
	 *
	 *   zdz_prep_piece_kind          ( null, string $text )     the kind of piece a billing line is, or ''
	 *   zdz_prep_measurement_block   ( null, string[] $notes )  { block, est, added_at, m_at, tally }; block '' = none
	 *   zdz_prep_block_tally         ( null, string $block )    { total, types, bundle }
	 *   zdz_prep_lines_tally         ( null, array $lines )     { total, types, bundle } of { name, description, qty } rows (and
	 *                                                           rate, their price: below 0, the row gives money back)
	 *   zdz_prep_reader_adjustments  ( null, string[] $notes )  the notes Prep's reader is handed on top of that block
	 *   zdz_prep_paper               ( null, string $estimate ) { paper: 'invoice' | 'estimate', number } Prep last held the job to
	 */
	public static function register_reads(): void {
		foreach ( array( 'piece_kind', 'measurement_block', 'block_tally', 'lines_tally', 'reader_adjustments', 'paper' ) as $what ) {
			add_filter( 'zdz_prep_' . $what, array( __CLASS__, 'read_' . $what ), 10, 2 );
		}
	}

	/** Ask only while the check is on, and never let a question take the asker down. */
	private static function answer( $prev, callable $ask ) {
		try {
			return self::on() ? $ask() : $prev;
		} catch ( \Throwable $e ) {
			return $prev;
		}
	}

	private static function texts( $notes ): array {
		return array_values( array_filter( (array) $notes, static function ( $n ) { return is_string( $n ) && '' !== trim( $n ); } ) );
	}

	public static function read_piece_kind( $prev, $text = '' ) {
		return self::answer( $prev, static function () use ( $prev, $text ) { return is_string( $text ) ? ZPREP_Kinds::of_text( $text ) : $prev; } );
	}

	public static function read_measurement_block( $prev, $notes = array() ) {
		return self::answer( $prev, static function () use ( $prev, $notes ) {
			if ( ! is_array( $notes ) ) {
				return $prev;
			}
			$block = ZPREP_Notes::pick_block( self::texts( $notes ) );
			$block = ZPREP_Notes::reads_as_block( $block ) ? $block : '';
			return array(
				'block'    => $block,
				'est'      => ZPREP_Notes::estimate_number( $block ),
				'added_at' => ZPREP_Notes::added_at( $block ),
				'm_at'     => ZPREP_Notes::measured_at( $block ),
				'tally'    => self::tally_block( $block ),
			);
		} );
	}

	public static function read_block_tally( $prev, $block = '' ) {
		return self::answer( $prev, static function () use ( $prev, $block ) { return is_string( $block ) ? self::tally_block( $block ) : $prev; } );
	}

	public static function read_lines_tally( $prev, $lines = array() ) {
		return self::answer( $prev, static function () use ( $prev, $lines ) { return is_array( $lines ) ? self::count_alone( self::tally_lines( $lines ) ) : $prev; } );
	}

	public static function read_reader_adjustments( $prev, $notes = array() ) {
		return self::answer( $prev, static function () use ( $prev, $notes ) { return is_array( $notes ) ? ZPREP_Notes::adjustments( self::texts( $notes ) ) : $prev; } );
	}

	public static function read_paper( $prev, $estimate = '' ) {
		return self::answer( $prev, static function () use ( $prev, $estimate ) {
			$row = is_scalar( $estimate ) ? self::kept_row( (string) $estimate ) : null;
			$doc = $row ? json_decode( (string) $row['bill_json'], true ) : null;
			if ( ! is_array( $doc ) ) {
				return $prev;
			}
			if ( ! empty( $doc['inv'] ) || ! empty( $doc['inv_unread'] ) ) {
				return array( 'paper' => 'invoice', 'number' => (string) ( $doc['inv_number'] ?? '' ) );
			}
			return ! empty( $doc['est'] ) ? array( 'paper' => 'estimate', 'number' => (string) ( $doc['est_number'] ?? '' ) ) : $prev;
		} );
	}

	private static function kept_row( string $estimate ): ?array {
		$key = self::job_key( $estimate );
		return '' !== $key && class_exists( 'ZPREP_Match_Store' ) ? ( ZPREP_Match_Store::rows_for( array( $key ) )[ $key ] ?? null ) : null;
	}

	/** The kept answer for one estimate number, for another part of the platform to tell a manager, or null. No counts, no reasons. */
	public static function status_of( string $estimate ): ?array {
		$r = self::on() ? self::kept_row( $estimate ) : null;
		if ( ! $r ) {
			return null;
		}
		$released = '' !== (string) $r['released_fp'] && (string) $r['released_fp'] === (string) $r['release_fp'];
		$ready    = $released || self::MATCHED === (string) $r['answer'];
		return array(
			'estimate_number' => (string) $r['est_number'],
			'answer'          => (string) $r['answer'],
			'codes'           => array_values( array_filter( explode( ',', (string) $r['codes'] ), 'strlen' ) ),
			'released'        => $released,
			'ready_to_cut'    => $ready,
			'checked_at'      => (string) $r['checked_at'],
			'hidden'          => self::hide_on() && ! $ready,
		);
	}
}
