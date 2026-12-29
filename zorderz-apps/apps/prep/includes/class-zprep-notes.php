<?php
/**
 * Zorderz Prep: which note on a CRM lead is which.
 *
 * A job's lead carries notes from several hands: the measurement blocks and change notes the Estimates app writes, the
 * lines the apps log there, and what people typed. Prep has to tell them apart before it can cut anything:
 *
 *   the base block        the measurements the job is cut from. Measurements added after the estimate was made replace
 *                         the ones before them, until a later estimate or a later full block replaces those
 *   an adjustment         every other note the reader is handed on top of the base block
 *   an app's own line     a stage change, a call logged, a review request. Never an instruction about the job
 *   a person's note       everything else. Code never reads one: it is only counted
 *
 * Pure: every method answers from the text it is handed. The headings, labels and stamps are the contract Prep shares
 * with the Estimates app; they are never translated. All times are UTC, YYYY-MM-DDTHH:MM:SSZ.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Notes {

	/** Heading parts, after the measurement marker(s) and a hyphen. */
	const ADDED_MARKER   = 'MEASUREMENTS ADDED';   // measurements taken after the estimate was made
	const SAVED_MARKER   = 'CHANGES SAVED';        // a change made in the Estimates app
	const BILLING_MARKER = 'CHANGED IN BILLING';   // a change made in the billing system itself

	/** A size in brackets: [24" x 36"]. */
	const SIZE = '/\[\s*\d+(?:\.\d+)?\s*"?\s*[xX×]\s*\d+/u';

	const STAMP = '(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)';

	/* ------------------------------------------------------------------ the contract's own words */

	/** The marker every note of the Estimates app holds in its first line. */
	private static function marker(): string {
		return defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER' ) : 'ZDZ Measurements';
	}

	/** The marker of a full measurement block. */
	private static function full_marker(): string {
		return defined( 'ZPREP_CONTRACT_MEAS_MARKER2' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER2' ) : 'FULL MEASUREMENTS';
	}

	/** The first marker, then the older ones this business's notes may carry. */
	private static function markers(): array {
		$dep = function_exists( 'zprep_contract_deprecated_aliases' ) ? (array) ( zprep_contract_deprecated_aliases()['meas'] ?? array() ) : array();
		return array_values( array_filter( array_map( 'strval', array_merge( array( self::marker() ), $dep ) ), 'strlen' ) );
	}

	/** Is this the note's heading: "=== <marker> - <part> [- <part>] ===", as its first line? */
	private static function has_heading( string $note, string ...$parts ): bool {
		$names = implode( '|', array_map( static function ( $m ) { return preg_quote( $m, '/' ); }, self::markers() ) );
		$rest  = '';
		foreach ( $parts as $p ) {
			$rest .= '\s*[-–—]+\s*' . preg_quote( $p, '/' );
		}
		return (bool) preg_match( '/\A\s*=+\s*(?:' . $names . ')' . $rest . '\s*=+/iu', $note );
	}

	/** The note's first line, spaces trimmed. */
	public static function first_line( string $note ): string {
		return trim( (string) strtok( ltrim( $note ), "\r\n" ) );
	}

	/* ------------------------------------------------------------------ what a note is */

	/** Does this note hold a measurement block (both markers, anywhere in it)? */
	public static function has_measurements( string $note ): bool {
		if ( '' === $note || false === stripos( $note, self::full_marker() ) ) {
			return false;
		}
		foreach ( self::markers() as $m ) {
			if ( false !== stripos( $note, $m ) ) {
				return true;
			}
		}
		return false;
	}

	/** Measurements added after the estimate was made (or written again by a raise that gave the sizes). */
	public static function is_added_block( string $note ): bool {
		return self::has_heading( $note, self::full_marker(), self::ADDED_MARKER );
	}

	/** A change saved in the Estimates app. */
	public static function is_saved_change( string $note ): bool {
		return self::has_heading( $note, self::SAVED_MARKER );
	}

	/** A change the Estimates app noticed in the billing system. */
	public static function is_billing_change( string $note ): bool {
		return self::has_heading( $note, self::BILLING_MARKER );
	}

	/** Did the Estimates app write this note? Its name is in the heading: a note that only mentions it lower down is a person's. */
	public static function is_estimates_note( string $note ): bool {
		$first = self::first_line( $note );
		foreach ( self::markers() as $m ) {
			if ( false !== stripos( $first, $m ) ) {
				return true;
			}
		}
		return false;
	}

	/** One of Prep's own cut-completion notes: the job it is on has been cut. */
	public static function is_cut_note( string $note ): bool {
		if ( defined( 'ZPREP_CONTRACT_CUT_COMPLETE' ) && false !== stripos( $note, (string) constant( 'ZPREP_CONTRACT_CUT_COMPLETE' ) ) ) {
			return true;
		}
		if ( defined( 'ZPREP_CONTRACT_SIGNATURE' ) && preg_match( '/\b' . preg_quote( (string) constant( 'ZPREP_CONTRACT_SIGNATURE' ), '/' ) . '\s+v\d/i', $note ) ) {
			return true;
		}
		$dep = function_exists( 'zprep_contract_deprecated_aliases' ) ? (array) ( zprep_contract_deprecated_aliases()['cut'] ?? array() ) : array();
		foreach ( $dep as $alias ) {
			if ( '' !== (string) $alias && false !== stripos( $note, (string) $alias ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The forms of the notes the platform's apps log on a lead by themselves. Each pattern takes the app's own sentence
	 * and nothing a person typed into it: a call logged with somebody's words under it is a person's note.
	 *
	 * @return string[] regular expressions, matched against the whole note.
	 */
	private static function app_patterns(): array {
		$follow = array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, array( __( 'Estimates', 'zorderz' ), __( 'FOLLOW-UP', 'zorderz' ) ) );
		$remake = preg_quote( __( 'REMAKE added in Prep: a new set of pieces to replace an earlier set.', 'zorderz' ), '/' );
		$own    = array(
			'/\A\s*\[Zorderz[ \]]/',                                                                     // an app's stamped line
			'/\A\s*\[Surveys\]/',                                                                        // review requests
			'/\A\s*=+\s*' . $follow[0] . '\s*[-–—]+\s*' . $follow[1] . '\s*=+/u',                         // an estimate follow-up
			'/\A\s*' . $remake . '/u',                                                                   // a remake opened in Prep
			'/\A[^\r\n]{1,200}\)\s*\R\s*\RRef: zdc-\d+-[ar]\s*\z/u',                                      // a call or a message logged, no words typed
			'/\AContacted (?:by phone|via email) on [^\r\n]{1,200}\z/u',                                  // the same, from Leads
			'/\A-> [^\r\n]{1,300} (?:component handed off to|component completed by|is on the way to|is running late for|internal job) [^\r\n]{1,300}\.\s*\z/u', // Jobs, on the customer's lead
			'/\A\* [^\r\n]{1,300} (?:handoff assigned to|work marked complete by|internal work) [^\r\n]{1,200}\.(?:\R(?!Notes:)[^\r\n]*)*\s*\z/u', // Jobs, on the worker's lead
			'/\AEstimate #:[^\r\n]*(?:\R- [^\r\n]*\R {3}Team:[^\r\n]*)+\s*\z/u',                          // the side a door handle goes on
		);
		/**
		 * More notes that an app writes on a lead by itself (never one a person typed), so that they do not count as a
		 * person's note when a job is checked. Regular expressions, matched against the whole note.
		 */
		$all = function_exists( 'apply_filters' ) ? apply_filters( 'zprep_app_note_patterns', $own ) : $own;
		return is_array( $all ) ? $all : $own;
	}

	/** Is this a line an app logged on the lead (Prep's own included), with nothing a person typed? */
	public static function is_app_note( string $note ): bool {
		if ( self::is_cut_note( $note ) ) {
			return true;
		}
		foreach ( self::app_patterns() as $p ) {
			if ( is_string( $p ) && '' !== $p && 1 === @preg_match( $p, $note ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern another plugin added may not compile; it then matches nothing.
				return true;
			}
		}
		return false;
	}

	/** Did a person write this note? Everything no app wrote. */
	public static function is_persons_note( string $note ): bool {
		return '' !== trim( $note ) && ! self::is_estimates_note( $note ) && ! self::is_app_note( $note );
	}

	/* ------------------------------------------------------------------ the lines a note is read by */

	/** The number on the note's "Estimate #: 1001" line, or ''. The colon is what makes it that line. */
	public static function estimate_number( string $note ): string {
		return preg_match( '/^[ \t]*Estimate[ \t]*#[ \t]*:[ \t]*(' . ZDZ_Doc_Number::WORD . ')/imu', $note, $m ) ? $m[1] : '';
	}

	/** The estimate a measurement block names: its own line, else (a block a person laid out) the words "estimate 1001". */
	public static function block_number( string $block ): string {
		$n = self::estimate_number( $block );
		return '' === $n && preg_match( '/\bEstimate\s*#?\s*:?\s*(\d+(?:[.\/_-]\d+)*)/i', $block, $m ) ? $m[1] : $n;
	}

	/** The latest time on the note's lines that begin with $label, as written, or ''. Words may follow the time. */
	private static function stamp( string $note, string $label ): string {
		if ( ! preg_match_all( '/^[ \t]*' . preg_quote( $label, '/' ) . '[ \t]*' . self::STAMP . '/im', $note, $m ) ) {
			return '';
		}
		rsort( $m[1], SORT_STRING );
		return $m[1][0];
	}

	/** When these measurements were added (only an added block says so), as written, or ''. */
	public static function added_at( string $note ): string {
		return self::is_added_block( $note ) ? self::stamp( $note, 'Measurements added:' ) : '';
	}

	/** When the note was written, as written, or ''. */
	public static function written_at( string $note ): string {
		return self::stamp( $note, 'Note written:' );
	}

	private static function unix( string $stamp ): int {
		$t = '' !== $stamp ? strtotime( $stamp ) : false;
		return $t ? (int) $t : 0;
	}

	/** When a block's measurements were written down: the later of its two stamps, as a unix time. 0: it does not say. */
	public static function measured_at( string $block ): int {
		return max( self::unix( self::added_at( $block ) ), self::unix( self::written_at( $block ) ) );
	}

	/** When the change a change note tells of was made, as a unix time. 0: it does not say. */
	public static function changed_at( string $note ): int {
		$saved = self::unix( self::stamp( $note, 'Change saved:' ) );
		return $saved > 0 ? $saved : self::unix( self::written_at( $note ) );
	}

	/* ------------------------------------------------------------------ which block, and which notes go with it */

	/** Was this note written after that time? A note that does not say is not. */
	private static function written_after( string $note, string $stamp ): bool {
		$w = self::written_at( $note );
		return '' !== $w && '' !== $stamp && strcmp( $w, $stamp ) > 0;
	}

	/** Is this a full measurement block that really holds a size? Only such a block can replace measurements. */
	private static function is_sized_block( string $note ): bool {
		return self::has_measurements( $note ) && 1 === preg_match( self::SIZE, $note );
	}

	/** The newest added block by the time it records, or ''. */
	private static function newest_added( array $notes ): string {
		$best = '';
		$at   = '';
		foreach ( $notes as $n ) {
			$n = (string) $n;
			if ( ! self::is_added_block( $n ) ) {
				continue;
			}
			$t = self::added_at( $n );
			if ( '' === $best || strcmp( $t, $at ) > 0 ) {
				$best = $n;
				$at   = $t;
			}
		}
		return $best;
	}

	/**
	 * The full block that has taken an added block's place, or ''. Only one with sizes can: for a later estimate (a
	 * higher number: making the estimate again gives a new one), or for the same estimate and written after it. A note
	 * that only changes a price does not. Of several, the highest estimate, then the latest written.
	 */
	private static function successor( array $notes, string $added ): string {
		$est  = self::estimate_number( $added );
		$at   = self::added_at( $added );
		$best = '';
		$b_no = -1;
		$b_at = '';
		foreach ( $notes as $n ) {
			$n = (string) $n;
			if ( $n === $added || self::is_added_block( $n ) || ! self::is_sized_block( $n ) || self::is_cut_note( $n ) ) {
				continue;
			}
			$no     = self::estimate_number( $n );
			$higher = '' !== $est && '' !== $no && (int) $no > (int) $est;
			$later  = ( '' === $no || $no === $est ) && self::written_after( $n, $at );
			if ( ! $higher && ! $later ) {
				continue;
			}
			$e = '' !== $no ? (int) $no : 0;
			$w = self::written_at( $n );
			if ( '' === $best || $e > $b_no || ( $e === $b_no && strcmp( $w, $b_at ) > 0 ) ) {
				$best = $n;
				$b_no = $e;
				$b_at = $w;
			}
		}
		return $best;
	}

	/**
	 * The block the job is cut from. Measurements added later stand in place of the ones before them, until something
	 * replaces those (successor()). Never decided by the order the CRM lists its notes in. With no added block: the
	 * first note with both markers, else the first with a size in brackets, else the first note.
	 */
	public static function pick_block( array $notes ): string {
		$added = self::newest_added( $notes );
		if ( '' !== $added ) {
			$next = self::successor( $notes, $added );
			return '' !== $next ? $next : $added;
		}
		foreach ( $notes as $n ) {
			if ( self::has_measurements( (string) $n ) ) {
				return (string) $n;
			}
		}
		foreach ( $notes as $n ) {
			if ( preg_match( self::SIZE, (string) $n ) ) {
				return (string) $n;
			}
		}
		$first = reset( $notes );
		return false === $first ? '' : (string) $first;
	}

	/** Is this text a measurement block, or only the note pick_block() falls back to? */
	public static function reads_as_block( string $note ): bool {
		return '' !== $note && ( self::is_estimates_note( $note ) || self::has_measurements( $note ) || 1 === preg_match( self::SIZE, $note ) );
	}

	/**
	 * The notes the reader is handed on top of the base block, trimmed, in the lead's order.
	 *
	 * Left out: Prep's own notes; an older added block (it is replaced, never added on top); and, when the base is an
	 * added block, the Estimates app's other notes for the same estimate that are not later than it, because their
	 * counts are in it already. A note that names no estimate is always handed over. A change made in the billing
	 * system is left out while waiting jobs are kept from the shop: the check then holds the job to the document's own
	 * lines.
	 *
	 * @param string[] $notes every note body on the lead.
	 * @param string   $block the base block; '' picks it here.
	 * @return string[]
	 */
	public static function adjustments( array $notes, string $block = '' ): array {
		$block = '' === $block ? self::pick_block( $notes ) : $block;
		$added = self::is_added_block( $block );
		$est   = $added ? self::estimate_number( $block ) : '';
		$at    = $added ? self::added_at( $block ) : '';
		$held  = class_exists( 'ZPREP_Match' ) && ZPREP_Match::hide_on();
		$out   = array();
		foreach ( $notes as $n ) {
			$n = (string) $n;
			if ( '' === trim( $n ) || $n === $block || self::is_cut_note( $n ) || self::is_added_block( $n ) ) {
				continue;
			}
			if ( $held && self::is_billing_change( $n ) ) {
				continue;
			}
			if ( $added && '' !== $est && self::is_estimates_note( $n ) && self::estimate_number( $n ) === $est && ! self::written_after( $n, $at ) ) {
				continue;
			}
			$out[] = trim( $n );
		}
		return $out;
	}
}
