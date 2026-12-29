<?php
/**
 * ZEST_FB_Sizes - raising the count of a piece the preparation app makes asks the size of each extra piece, so the
 * customer's paper and the measurements never part.
 *
 *   the save   asks()    which counts went up on a line that is a piece to make (the preparation app says so)
 *              given()   the sizes typed, or "Not measured yet", checked before anything is written
 *              keep()    once the billing system took the save, kept by its batch
 *   the note   note_lines()   the sizes in words, on the change note (ZEST_Change_Note)
 *              plan()    before that note goes: may a measurements block go with it, and the block itself: the one on the
 *                        lead now with the extra pieces added, or confirmed as it stands
 *              post_block(), release()   the block, first; then the estimate's lock is let go
 *
 * WHEN IT ASKS. Only when the change will reach the CRM (ZEST_Change_Note::wanted()) and the preparation app answers
 * (zdz_prep_piece_kind; it answers once an administrator switched its check on). Otherwise nothing is asked and a save is
 * exactly what it was.
 *
 * WHEN A BLOCK IS WRITTEN. A new block replaces every earlier note of this app about the estimate in the preparation app's
 * reading, so one that did not already hold every change would quietly drop one. It is written only when:
 *   0. every count this save changed on a line that is a piece is a raise with its sizes given, the save changed only
 *      counts and prices, and the billing system read back what was sent;
 *   1. no other change note of this app is waiting to be read on top of the block (zdz_prep_reader_adjustments): it would
 *      be applied again on a block that holds it, or be dropped by it;
 *   2. the paper that was edited is the one the job is checked against (zdz_prep_paper: an invoice, once there is one), and
 *      the billing system still holds what the save wrote (read again);
 *   3. by the preparation app's own count, the block already equals the paper after the save (it is confirmed as it
 *      stands), or the block plus exactly these pieces does. Pieces whose kind the business has not named cannot be
 *      counted so: two of them may be two products, and a paper or a block that has any gets no block.
 * When any of them fails, or the CRM or the billing system does not answer, nothing new is written: the sizes stay in the
 * change note, in words, which is read as a change to apply, and the history says why. A change note is never held back for
 * a block, but for one case: the CRM's answer to the block was lost and the lead cannot say whether it is there.
 *
 * Sizes are in inches, as the preparation app's blocks are. The smallest and largest are 1 and 240 unless the business
 * says otherwise (option zest_extra_piece_limits, rules.yml `estimates.extra_pieces`).
 *
 * Nothing here writes to the billing system, and nothing is guessed.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_FB_Sizes {

	/** One option per save that asked a size (not autoloaded): its lines, the sizes, where they got to. */
	const OPT_PREFIX = 'zest_bv_sz_';

	/** The block this app last wrote for an estimate, for an hour (a lead read right after a post may not show it yet). */
	const LAST_PREFIX = 'zest_bv_szlast_';

	const LIMITS_OPT = 'zest_extra_piece_limits';
	const MIN_IN     = 1.0;
	const MAX_IN     = 240.0;

	/** Most extra pieces of one line that get sizes in one save. */
	const MAX_EXTRA = 50;

	/** The preparation app's word for a piece whose kind the business has not named: two of them may be two products. */
	const UNNAMED = 'other';

	/* ================================================================== the preparation app's rules, asked */

	/** The kind of piece this billing line is; '' when it is none, or the preparation app did not answer. */
	public static function kind( string $name, string $description ): string {
		$k = apply_filters( 'zdz_prep_piece_kind', null, trim( $name . ' - ' . $description, " \t\n-" ) );
		return is_string( $k ) ? $k : '';
	}

	/** Which of these lines ({ name, description }) are pieces to make: line index => kind. */
	public static function kinds( array $lines ): array {
		$out = array();
		foreach ( array_values( $lines ) as $i => $l ) {
			$k = self::kind( (string) ( $l['name'] ?? '' ), (string) ( $l['description'] ?? '' ) );
			if ( '' !== $k ) {
				$out[ $i ] = $k;
			}
		}
		return $out;
	}

	/** The smallest and largest size, in inches: [ min, max ]. */
	public static function limits(): array {
		$v   = get_option( self::LIMITS_OPT, null );
		$min = is_array( $v ) && isset( $v['min_inches'] ) && is_numeric( $v['min_inches'] ) ? (float) $v['min_inches'] : self::MIN_IN;
		$max = is_array( $v ) && isset( $v['max_inches'] ) && is_numeric( $v['max_inches'] ) ? (float) $v['max_inches'] : self::MAX_IN;
		return ( $min > 0 && $max > $min && $max < 1000 ) ? array( $min, $max ) : array( self::MIN_IN, self::MAX_IN );
	}

	/* ================================================================== the save */

	/**
	 * The raised counts of pieces to make, from ZEST_Line_Edits::apply()'s answer and the lines as loaded.
	 *
	 * @return array<int,array{i:int,line:int,label:string,text:string,kind:string,from:int,to:int,k:int}> by the line's index
	 *         on the document as loaded, which is the screen's own
	 */
	public static function asks( array $res, array $loaded ): array {
		$out    = array();
		$loaded = array_values( $loaded );
		$gone   = array();
		foreach ( (array) ( $res['log'] ?? array() ) as $r ) {
			if ( 'remove' === ( $r['type'] ?? '' ) ) {
				$gone[ (int) $r['line_no'] - 1 ] = true;
			}
		}
		foreach ( (array) ( $res['log'] ?? array() ) as $r ) {
			if ( 'qty' !== ( $r['type'] ?? '' ) ) {
				continue;
			}
			$i    = (int) $r['line_no'] - 1;
			$from = (int) round( (float) $r['before'] );
			$to   = (int) round( (float) $r['after'] );
			$l    = $loaded[ $i ] ?? null;
			if ( $to <= $from || ! is_array( $l ) || isset( $gone[ $i ] ) ) {
				continue;
			}
			// the line as the page showed it, so the page and the server ask the same question even when the save rewords it
			$kind = self::kind( (string) $l['name'], (string) $l['description'] );
			if ( '' === $kind ) {
				continue;
			}
			$out[ $i ] = array(
				'i'     => $i,
				'line'  => $i + 1,
				'label' => (string) ( $r['label'] ?? $l['name'] ),
				'text'  => ZEST_Added_Measurements::row_words( (string) $l['name'], (string) $l['description'] ),
				'kind'  => $kind,
				'from'  => $from,
				'to'    => $to,
				'k'     => $to - $from,
			);
		}
		return $out;
	}

	/**
	 * The sizes the page sent for those lines ({ "<line index>": { "sizes": [ [w, h], ... ] } | { "skip": true } }), checked.
	 * A line it sent nothing for is 'none': the save goes on as before. "Not measured yet" is 'skip'.
	 *
	 * @return array|string by line index: { state: sized | skip | none, sizes: [ [w, h], ... ] }, or the refusal
	 */
	public static function given( array $sent, array $asks ) {
		$out = array();
		foreach ( $asks as $i => $a ) {
			$e = $sent[ (string) $i ] ?? null;
			if ( null === $e ) {
				$out[ $i ] = array( 'state' => 'none', 'sizes' => array() );
				continue;
			}
			/* translators: %d: line number */
			$what = sprintf( __( 'Line %d', 'zorderz' ), (int) $a['line'] ) . ': ';
			if ( ! is_array( $e ) ) {
				return $what . __( 'the size was not understood. Type it again.', 'zorderz' );
			}
			if ( ! empty( $e['skip'] ) ) {
				$out[ $i ] = array( 'state' => 'skip', 'sizes' => array() );
				continue;
			}
			$k = (int) $a['k'];
			if ( $k > self::MAX_EXTRA ) {
				/* translators: %d: how many */
				return $what . sprintf( __( 'sizes can be given for %d extra pieces at most in one save. Raise it in smaller steps, or choose "Not measured yet".', 'zorderz' ), self::MAX_EXTRA );
			}
			$sizes = is_array( $e['sizes'] ?? null ) ? array_values( $e['sizes'] ) : array();
			if ( count( $sizes ) !== $k ) {
				/* translators: %d: how many */
				return $what . ( 1 === $k ? __( 'give the size of the extra piece, or choose "Not measured yet".', 'zorderz' ) : sprintf( __( 'give the size of each of the %d extra pieces, or choose "Not measured yet".', 'zorderz' ), $k ) );
			}
			$ok = array();
			foreach ( $sizes as $wh ) {
				$w = is_array( $wh ) ? self::inches( $wh[0] ?? null ) : null;
				$h = is_array( $wh ) ? self::inches( $wh[1] ?? null ) : null;
				if ( null === $w || null === $h ) {
					list( $min, $max ) = self::limits();
					/* translators: 1: smallest, 2: largest number of inches */
					return $what . sprintf( __( 'a size must be two numbers in inches, from %1$s to %2$s (for a round piece, its diameter in both).', 'zorderz' ), ZEST_Added_Measurements::inches( $min ), ZEST_Added_Measurements::inches( $max ) );
				}
				$ok[] = array( $w, $h );
			}
			$out[ $i ] = array( 'state' => 'sized', 'sizes' => $ok );
		}
		return $out;
	}

	/** A number of inches within the limits, at most two decimals, or null. */
	private static function inches( $v ): ?float {
		$v = is_int( $v ) || is_float( $v ) ? (string) $v : $v;
		if ( ! is_string( $v ) || ! preg_match( '/^\d{1,3}(?:\.\d{1,2})?$/', trim( $v ) ) ) {
			return null;
		}
		$f                 = (float) trim( $v );
		list( $min, $max ) = self::limits();
		return ( $f >= $min && $f <= $max ) ? $f : null;
	}

	/** The paper's lines after the save, as the preparation app counts them; null when it does not answer. */
	private static function lines_tally( array $lines ): ?array {
		$rows = array();
		foreach ( $lines as $l ) {
			if ( is_array( $l ) ) {
				$rows[] = array( 'name' => (string) ( $l['name'] ?? '' ), 'description' => (string) ( $l['description'] ?? '' ), 'qty' => $l['qty'] ?? 0, 'rate' => $l['rate'] ?? null );
			}
		}
		$t = apply_filters( 'zdz_prep_lines_tally', null, $rows );
		return is_array( $t ) ? $t : null;
	}

	/** What the paper says of its pieces, as one short string: the same string, the same pieces and counts, line by line. */
	private static function paper_sig( array $lines ): string {
		$rows = array();
		foreach ( self::kinds( $lines ) as $i => $k ) {
			$l      = array_values( $lines )[ $i ];
			$rows[] = array( trim( (string) $l['name'] ), trim( (string) $l['description'] ), ZEST_Line_Edits::fmt( $l['qty'] ), $k );
		}
		return hash( 'sha256', (string) wp_json_encode( $rows ) );
	}

	/**
	 * The billing system took the save: keep what the note run needs, by the batch. Returns the state it starts in, ''
	 * when no size was asked. $verified: the billing system read back exactly what was sent.
	 */
	public static function keep( string $batch, array $asks, array $given, array $res, array $loaded, bool $verified ): string {
		$items = array();
		$sized = false;
		foreach ( $asks as $i => $a ) {
			$g = $given[ $i ] ?? array( 'state' => 'none', 'sizes' => array() );
			if ( 'none' === $g['state'] ) {
				continue;
			}
			$sized   = $sized || 'sized' === $g['state'];
			$items[] = array( 'line' => (int) $a['line'], 'label' => (string) $a['label'], 'text' => (string) $a['text'], 'kind' => (string) $a['kind'], 'k' => (int) $a['k'], 'skip' => 'skip' === $g['state'], 'sizes' => (array) $g['sizes'] );
		}
		if ( ! $items || '' === $batch ) {
			return '';
		}
		$tally = self::lines_tally( (array) ( $res['lines'] ?? array() ) );
		$state = self::first_state( $sized, $given, $res, array_values( $loaded ), $tally, $verified );
		$v     = array( 'v' => 1, 'at' => time(), 'state' => $state, 'items' => $items, 'after' => $tally, 'paper' => self::paper_sig( (array) ( $res['lines'] ?? array() ) ) );
		if ( ! add_option( self::OPT_PREFIX . $batch, $v, '', 'no' ) ) {
			update_option( self::OPT_PREFIX . $batch, $v, false );
		}
		return $state;
	}

	/** The first rule of the header: 'waiting' only when a block may still go with this save. */
	private static function first_state( bool $sized, array $given, array $res, array $loaded, ?array $tally, bool $verified ): string {
		if ( ! $sized ) {
			return 'skipped';
		}
		foreach ( (array) ( $res['log'] ?? array() ) as $r ) {
			if ( ! in_array( $r['type'] ?? '', array( 'qty', 'rate' ), true ) ) {
				return 'not_counts';
			}
		}
		foreach ( (array) $res['log'] as $r ) {
			$i = (int) $r['line_no'] - 1;
			$l = $loaded[ $i ] ?? null;
			if ( 'qty' === $r['type'] && is_array( $l ) && 'sized' !== ( $given[ $i ]['state'] ?? '' ) && '' !== self::kind( (string) $l['name'], (string) $l['description'] ) ) {
				return 'mixed';
			}
		}
		if ( ! $verified ) {
			return 'moved';
		}
		if ( null === $tally || ! empty( $tally['bundle'] ) ) {
			return 'no_prep';
		}
		return self::unnamed( $tally ) ? 'unnamed' : 'waiting';
	}

	/** One sentence for the screen after the save, or ''. It says what the save does, never more. */
	public static function said( array $given, string $state ): string {
		$n = 0;
		foreach ( $given as $g ) {
			$n += 'sized' === ( $g['state'] ?? '' ) ? count( $g['sizes'] ) : 0;
		}
		if ( $n > 0 ) {
			return 'waiting' === $state
				? _n( 'The size goes on the CRM lead with this change. Open the document again to see whether it joined the measurements.', 'The sizes go on the CRM lead with this change. Open the document again to see whether they joined the measurements.', $n, 'zorderz' )
				: _n( 'The size is in the change note on the CRM lead.', 'The sizes are in the change note on the CRM lead.', $n, 'zorderz' );
		}
		return 'skipped' === $state ? __( 'No size given: the change note says the extra piece is not measured yet.', 'zorderz' ) : '';
	}

	/* ================================================================== the note run */

	private static function kept( string $batch ): ?array {
		$v = '' !== $batch ? get_option( self::OPT_PREFIX . $batch, null ) : null;
		return is_array( $v ) && is_array( $v['items'] ?? null ) ? $v : null;
	}

	private static function set_state( string $batch, string $state ): void {
		$v = self::kept( $batch );
		if ( $v ) {
			$v['state'] = $state;
			update_option( self::OPT_PREFIX . $batch, $v, false );
		}
	}

	/** The sizes in words, for the change note: one line per raised line. Never translated (the preparation app reads them). */
	public static function note_lines( string $batch ): array {
		$v   = self::kept( $batch );
		$out = array();
		foreach ( $v ? $v['items'] : array() as $it ) {
			$label = ZEST_Line_Edits::plain_words( (string) $it['label'], 80 );
			$line  = 'line ' . (int) $it['line'] . ( '' !== $label ? ' (' . $label . ')' : '' );
			if ( ! empty( $it['skip'] ) ) {
				$out[] = 'Not measured yet: the extra piece' . ( (int) $it['k'] > 1 ? 's' : '' ) . ' on ' . $line . '.';
				continue;
			}
			$sz = array();
			foreach ( (array) $it['sizes'] as $wh ) {
				$sz[] = ZEST_Added_Measurements::inches( (float) $wh[0] ) . ' x ' . ZEST_Added_Measurements::inches( (float) $wh[1] ) . ' in';
			}
			$out[] = ( count( $sz ) > 1 ? 'Sizes of the ' . count( $sz ) . ' extra pieces on ' : 'Size of the extra piece on ' ) . $line . ': ' . implode( ', ', $sz ) . '.';
		}
		return $out;
	}

	/** The rows to add: one per size, equal sizes of one line together. */
	private static function extras( array $v ): array {
		$rows = array();
		foreach ( $v['items'] as $it ) {
			foreach ( empty( $it['skip'] ) ? (array) $it['sizes'] : array() as $wh ) {
				$key = (int) $it['line'] . '|' . ZEST_Added_Measurements::inches( (float) $wh[0] ) . '|' . ZEST_Added_Measurements::inches( (float) $wh[1] );
				$rows[ $key ] = $rows[ $key ] ?? array( 'text' => (string) $it['text'], 'w' => (float) $wh[0], 'h' => (float) $wh[1], 'qty' => 0, 'kind' => (string) $it['kind'] );
				++$rows[ $key ]['qty'];
			}
		}
		return array_values( $rows );
	}

	/**
	 * Decide, before the change note is posted, whether a measurements block goes with it, and build it. The estimate's lock
	 * is held from here until release() when a block is to be posted, so a second save of the estimate decides only after
	 * this one has posted.
	 *
	 * @param array  $first the save's first history row (created_at UTC, initials, doc_kind, doc_number, billing_id)
	 * @param string $note  this save's change note, as it would go without a block
	 * @return array{post:bool,stamp:bool,block:string,t:int,state:string,lock:string,held:bool} stamp: this save's block is on
	 *         the lead already
	 */
	public static function plan( string $batch, int $lead_id, string $est_num, array $first, string $note ): array {
		$none = array( 'post' => false, 'stamp' => false, 'block' => '', 't' => 0, 'state' => '', 'lock' => '', 'held' => false );
		$v    = self::kept( $batch );
		if ( ! $v ) {
			return $none;
		}
		if ( in_array( $v['state'], array( 'written', 'confirmed' ), true ) ) {
			return array( 'stamp' => true ) + $none;
		}
		if ( ! in_array( $v['state'], array( 'waiting', 'no_lead', 'post_unknown' ), true ) ) {
			return $none;   // nothing sized, or a save that can write no block
		}
		global $wpdb;
		$lock = 'zest_block_' . $est_num;
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
		if ( '0' === (string) $held && null !== $held ) {
			self::set_state( $batch, 'unanswered' );
			return $none;
		}
		$held = '1' === (string) $held;
		$keep = false;
		try {
			$got = self::decide( $v, $batch, $lead_id, $est_num, $first, $note );
			if ( is_string( $got ) ) {
				self::set_state( $batch, $got );
				return array( 'stamp' => in_array( $got, array( 'written', 'confirmed' ), true ) ) + $none;
			}
			$keep = true;
			return array( 'post' => true, 'lock' => $lock, 'held' => $held ) + $got + $none;
		} finally {
			if ( $held && ! $keep ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/** The rules, under the estimate's lock: the state that says why no block goes ('written' / 'confirmed': it is there already), or { block, t, state }. */
	private static function decide( array $v, string $batch, int $lead_id, string $est_num, array $first, string $note ) {
		$client = ZEST_Nutshell::client();
		$lead   = $client && method_exists( $client, 'read_lead' ) ? $client->read_lead( $lead_id ) : null;
		if ( ! is_array( $lead ) || ! $lead ) {
			return 'unanswered';
		}
		$bodies = array_values( array_filter( array_map( 'strval', ZEST_Added_Measurements::lead_note_bodies( $lead ) ), 'strlen' ) );
		$mark   = substr( $batch, 0, 12 );
		$there  = self::marked( $bodies, $mark );
		if ( '' !== $there ) {
			return ZEST_Added_Measurements::is_confirmed( $there ) ? 'confirmed' : 'written';   // a try whose answer was lost
		}
		$pick = apply_filters( 'zdz_prep_measurement_block', null, $bodies );
		if ( ! is_array( $pick ) ) {
			return 'no_prep';
		}
		// 2. the paper edited is the one the job is checked against, and the billing system still holds what was saved
		$kind  = (string) $first['doc_kind'];
		$paper = apply_filters( 'zdz_prep_paper', null, $est_num );
		if ( is_array( $paper ) && ( ( $paper['paper'] ?? '' ) !== $kind || ( 'invoice' === $kind && ltrim( (string) ( $paper['number'] ?? '' ), '0' ) !== ltrim( (string) $first['doc_number'], '0' ) ) ) ) {
			return 'other_paper';
		}
		$now = ZEST_Billing_Doc::fetch( $kind, (string) $first['billing_id'], '', 15 );
		if ( ! is_array( $now['doc'] ) ) {
			return 'unanswered';
		}
		if ( 'estimate' === $kind && ZEST_Billing_Doc::is_invoiced( $now['doc'] ) ) {
			return 'other_paper';   // its invoice is what the job is made from now
		}
		if ( self::paper_sig( ZEST_Line_Edits::lines_from_doc( $now['doc'] ) ) !== (string) ( $v['paper'] ?? '' ) ) {
			return 'moved';
		}
		$block = (string) ( $pick['block'] ?? '' );
		$b_at  = max( 0, (int) strtotime( (string) strtok( (string) ( $pick['added_at'] ?? '' ), ' ' ) ), (int) ( $pick['m_at'] ?? 0 ) );
		$last  = get_transient( self::LAST_PREFIX . $est_num );
		if ( is_array( $last ) && (int) ( $last['t'] ?? 0 ) > $b_at && '' !== (string) ( $last['block'] ?? '' ) ) {
			$block    = (string) $last['block'];   // this app's own newer block, not in the lead's answer yet
			$b_at     = (int) $last['t'];
			$bodies[] = $block;                    // and the reader is asked as if it were
		}
		if ( '' === $block ) {
			return 'no_block';
		}
		// 1. no other change of this app's is waiting to be read on top of it
		$waiting = apply_filters( 'zdz_prep_reader_adjustments', null, $bodies );
		if ( ! is_array( $waiting ) ) {
			return 'no_prep';
		}
		foreach ( $waiting as $n ) {
			if ( self::is_change_note( (string) $n ) && ! ZEST_Change_Note::same_note( (string) $n, $note ) ) {
				return 'pending';
			}
		}
		// The block's time is the save's, and never older than the block it stands on: the reader goes by it.
		$at  = (int) strtotime( (string) $first['created_at'] . ' UTC' );
		$t   = max( $at > 0 ? $at : time(), $b_at + 1 );
		$ctx = array(
			'est_num'     => $est_num,
			'added_at'    => ZEST_Change_Note::stamp( $t ),
			'added_by'    => (string) $first['initials'],
			'mark'        => $mark,
			'invoice_num' => 'invoice' === $kind ? (string) $first['doc_number'] : '',
		);
		// 3. by the preparation app's own count
		$old = apply_filters( 'zdz_prep_block_tally', null, $block );
		if ( self::unnamed( $old ) ) {
			return 'unnamed';
		}
		if ( self::same( $old, $v['after'] ) ) {
			$new = ZEST_Added_Measurements::extend_block( $block, array(), $ctx + array( 'confirm' => true ) );
			return '' === $new ? 'not_app' : array( 'block' => $new, 't' => $t, 'state' => 'confirmed' );
		}
		$extras = self::extras( $v );
		$new    = ZEST_Added_Measurements::extend_block( $block, $extras, $ctx );
		if ( '' === $new ) {
			return 'not_app';
		}
		$want = array();
		foreach ( $extras as $x ) {
			$want[ $x['kind'] ] = ( $want[ $x['kind'] ] ?? 0 ) + (int) $x['qty'];
		}
		$tally = apply_filters( 'zdz_prep_block_tally', null, $new );
		if ( ! self::adds_up( $old, $tally, $want ) ) {
			return 'not_counted';
		}
		return self::same( $tally, $v['after'] ) ? array( 'block' => $new, 't' => $t, 'state' => 'written' ) : 'differs';
	}

	/** The block one save wrote, found by its mark, or ''. */
	private static function marked( array $bodies, string $mark ): string {
		foreach ( $bodies as $b ) {
			if ( false !== strpos( (string) $b, ZEST_Added_Measurements::RAISED_MARK . ' ' . $mark ) && ZEST_Added_Measurements::is_app_block( (string) $b ) ) {
				return (string) $b;
			}
		}
		return '';
	}

	/**
	 * Post the planned block, before its change note. True: it is on the lead. False: it is not (the note goes without the
	 * two lines). Null: the CRM's answer was lost and the lead cannot say: the note waits for the next try, which reads the
	 * lead again.
	 */
	public static function post_block( string $batch, int $lead_id, string $est_num, array $plan ): ?bool {
		if ( ! ZEST_Nutshell::add_lead_note( $lead_id, (string) $plan['block'] ) ) {
			$client = ZEST_Nutshell::client();
			$lead   = $client && method_exists( $client, 'read_lead' ) ? $client->read_lead( $lead_id ) : null;
			if ( ! is_array( $lead ) || ! $lead ) {
				self::set_state( $batch, 'post_unknown' );
				return null;
			}
			if ( '' === self::marked( ZEST_Added_Measurements::lead_note_bodies( $lead ), substr( $batch, 0, 12 ) ) ) {
				self::set_state( $batch, 'unanswered' );
				return false;
			}
		}
		set_transient( self::LAST_PREFIX . $est_num, array( 't' => (int) $plan['t'], 'block' => (string) $plan['block'] ), HOUR_IN_SECONDS );
		self::set_state( $batch, (string) $plan['state'] );
		return true;
	}

	/** Let the estimate's lock go (plan() held it for a block to post). */
	public static function release( array $plan ): void {
		global $wpdb;
		if ( ! empty( $plan['held'] ) && '' !== (string) $plan['lock'] ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', (string) $plan['lock'] ) );
		}
	}

	/** Is this one of this app's notes that carry a change of counts? Its other notes hold nothing back. */
	private static function is_change_note( string $n ): bool {
		$head = trim( (string) strtok( ltrim( $n ), "\n" ) );
		return ZEST_Change_Note::heading( ZEST_Change_Note::SAVED ) === $head || ZEST_Change_Note::heading( ZEST_Change_Note::OUTSIDE ) === $head;
	}

	/* ================================================================== counts */

	private static function types( $t ): ?array {
		if ( ! is_array( $t ) || ! empty( $t['bundle'] ) ) {
			return null;   // only "Total of N": it does not say of what
		}
		$k = array_filter( array_map( 'intval', (array) ( $t['types'] ?? array() ) ) );
		ksort( $k );
		return $k;
	}

	/** Does this count hold pieces whose kind the business has not named? */
	public static function unnamed( $t ): bool {
		$x = self::types( $t );
		return null !== $x && isset( $x[ self::UNNAMED ] );
	}

	/** Are these two the same count, kind by kind? Never when either holds pieces with no named kind. */
	public static function same( $a, $b ): bool {
		$x = self::types( $a );
		$y = self::types( $b );
		return null !== $x && null !== $y && ! self::unnamed( $a ) && $x === $y && (int) ( $a['total'] ?? 0 ) === (int) ( $b['total'] ?? 0 );
	}

	/** Is $new exactly $old plus $want (kind => pieces), with nothing else moved? */
	public static function adds_up( $old, $new, array $want ): bool {
		$x = self::types( $old );
		$y = self::types( $new );
		if ( null === $x || null === $y || isset( $want[ self::UNNAMED ] ) ) {
			return false;
		}
		foreach ( array_keys( $x + $y + $want ) as $k ) {
			if ( ( $y[ $k ] ?? 0 ) - ( $x[ $k ] ?? 0 ) !== (int) ( $want[ $k ] ?? 0 ) ) {
				return false;
			}
		}
		return (int) ( $new['total'] ?? 0 ) - (int) ( $old['total'] ?? 0 ) === array_sum( $want );
	}

	/* ================================================================== the screen */

	/** The change found no lead: its sizes wait with it. */
	public static function no_lead( string $batch ): void {
		$v = self::kept( $batch );
		if ( $v && 'waiting' === $v['state'] ) {
			self::set_state( $batch, 'no_lead' );
		}
	}

	/** What the history says of a save's sizes ('' when none was asked). */
	public static function history_words( string $batch ): string {
		$v = self::kept( $batch );
		if ( ! $v ) {
			return '';
		}
		$only  = ' ' . __( 'The size is in the change note only.', 'zorderz' );
		$words = array(
			'written'      => __( 'Size added to the measurements on the CRM lead.', 'zorderz' ),
			'confirmed'    => __( 'The measurements on the lead already held this count, so they were confirmed as they stand.', 'zorderz' ),
			'waiting'      => __( 'Size on its way to the CRM lead.', 'zorderz' ),
			'no_lead'      => __( 'No CRM lead names this estimate yet, so the size waits with the change.', 'zorderz' ),
			'post_unknown' => __( 'Size not on the CRM lead yet: the CRM did not answer. It is tried again with this change.', 'zorderz' ),
			'skipped'      => __( 'Not measured yet.', 'zorderz' ),
			'pending'      => __( 'Other changes to this estimate are still waiting in notes on the lead.', 'zorderz' ) . $only,
			'moved'        => __( 'The billing system does not hold what this save wrote any more.', 'zorderz' ) . $only,
			'differs'      => __( 'The measurements on the lead did not match the paper before this change.', 'zorderz' ) . $only,
			'not_counts'   => __( 'This save changed more than counts.', 'zorderz' ) . $only,
			'mixed'        => __( 'This save also changed a count with no size.', 'zorderz' ) . $only,
			'unanswered'   => __( 'The CRM or the billing system did not answer when the size was to be written.', 'zorderz' ) . $only,
			'other_paper'  => __( 'The job is checked against another paper.', 'zorderz' ) . $only,
			'no_block'     => __( 'The lead has no measurements note.', 'zorderz' ) . $only,
			'not_app'      => __( 'The lead\'s measurements note is not one this app can add to.', 'zorderz' ) . $only,
			'unnamed'      => __( 'Some pieces here have no kind the business has named, so the count could not be checked.', 'zorderz' ) . $only,
			'not_counted'  => __( 'The new piece would not be counted as this line\'s kind.', 'zorderz' ) . $only,
			'no_prep'      => __( 'Prep did not answer.', 'zorderz' ) . $only,
		);
		return $words[ (string) $v['state'] ] ?? '';
	}

	/** Sizes older than this many days leave the options table (cron, once a day): their notes are long posted. */
	const KEEP_DAYS = 200;

	public static function prune(): void {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT 200", $wpdb->esc_like( self::OPT_PREFIX ) . '%' ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$v = maybe_unserialize( $r['option_value'] );
			if ( is_array( $v ) && (int) ( $v['at'] ?? 0 ) < time() - self::KEEP_DAYS * 86400 ) {
				delete_option( (string) $r['option_name'] );
			}
		}
	}
}
