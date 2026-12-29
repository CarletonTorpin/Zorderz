<?php
/**
 * ZEST_Added_Measurements - measurements added after the estimate was made.
 *
 * An estimate is sometimes made before anyone has measured: a price is quoted, the billing system gets the estimate,
 * and the CRM lead gets no sizes. The prep app cuts from the measurement block on the lead, so it has nothing to cut
 * from. "Add measurements" reads what the person types or says now, and puts one measurement block on THAT estimate's
 * lead. Nothing is written to the billing system: the estimate and any invoice stay exactly as they are, and the block
 * carries no price.
 *
 * The request itself, and which lead the block goes on: ZEST_Measurements_Add.
 *
 * The block's markers are the prep app's own contract (ZPREP_CONTRACT_MEAS_MARKER / _MARKER2 when the prep app is here),
 * plus ADDED_MARKER, which says this block replaces any earlier one on the lead.
 *
 * A count raised in the app, with the size of each extra piece given, adds those pieces to the block the lead already has
 * (extend_block(), asked by ZEST_FB_Sizes): the same rows, the new ones numbered on, a new time.
 *
 * The pure parts (note_item_lines(), build_note(), extend_block(), lead_matches(), ...) touch no service and are tested on
 * their own.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Added_Measurements {

	/** Says this block replaces any earlier measurement block on the lead. */
	const ADDED_MARKER = 'MEASUREMENTS ADDED';

	/** The line the time the block was added is read from (the newest block wins). */
	const ADDED_AT_LABEL = 'Measurements added:';

	/** The block's first line: the prep contract's markers, then this block's own. */
	public static function header(): string {
		$a = defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER' ) : 'ZDZ Measurements';
		$b = defined( 'ZPREP_CONTRACT_MEAS_MARKER2' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER2' ) : 'FULL MEASUREMENTS';
		return '=== ' . $a . ' - ' . $b . ' - ' . self::ADDED_MARKER . ' ===';
	}

	/* ------------------------------------------------------------------ the block (pure) */

	/** A line that carries the address, the appointment or a reference, never a measured piece. */
	public static function is_metadata_line( array $item ): bool {
		$desc = (string) ( $item['description'] ?? '' );
		if ( class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'is_metadata_line' ) && ZDZ_Doc_Conventions::is_metadata_line( $desc, 0 ) ) {
			return true;
		}
		return (bool) preg_match( '/\b(location|property location|appt\.?\s*summary|reference\s*info)\b/i', $desc );
	}

	/**
	 * One line of text: newlines and runs of space become one space, so words from a model can never start a line of
	 * their own in the note (a second "Estimate #:" line, a fake header, a counted "x N" row). The multiplication sign
	 * is kept for the quantity this class appends.
	 */
	public static function one_line( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', str_replace( "\u{00D7}", 'x', $text ) ) );
	}

	/**
	 * Money amounts out: the block is not a price, and a figure in it would read as if it had been re-priced. A size is never
	 * one (ZDZ_Money_Text tells them apart in every currency); a text without a price comes back as it is.
	 */
	public static function strip_money( string $text ): string {
		$out = class_exists( 'ZDZ_Money_Text' ) ? ZDZ_Money_Text::without( $text ) : (string) preg_replace( '/[ \t]*[@=]?[ \t]*\$[ \t]*\d(?:[\d.,]*\d)?/', ' ', $text );   // an older theme beside this app: dollars only
		return $out === $text ? $text : trim( (string) preg_replace( '/[ \t]{2,}/', ' ', $out ) );
	}

	/**
	 * The numbered lines: "N. <name> - <description> [<size>] × <qty>", no price; a line's own note on a row of its own
	 * ("   Note: ..."), and the words kept for the team ("   Team: ...", ZEST_Side_Notes).
	 *
	 * @return string[]
	 */
	public static function note_item_lines( array $items ): array {
		$lines = array();
		$n     = 0;
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || self::is_metadata_line( $item ) ) {
				continue;
			}
			$desc = self::one_line( self::strip_money( (string) ( $item['description'] ?? '' ) ) );
			if ( '' === $desc ) {
				continue;
			}
			$qty = isset( $item['quantity'] ) && is_numeric( $item['quantity'] ) ? round( (float) $item['quantity'], 4 ) : 1.0;
			if ( $qty <= 0 ) {
				continue;   // explicitly counted as none: nothing to cut
			}
			$n++;
			$line = $n . '. ' . $desc;
			$sub  = self::one_line( self::strip_money( (string) ( $item['sub_description'] ?? '' ) ) );
			if ( '' !== $sub ) {
				$line .= ' - ' . $sub;
			}
			$dims = self::one_line( (string) ( $item['dimensions'] ?? ( $item['measurements'] ?? '' ) ) );
			if ( '' !== $dims ) {
				$line .= ' [' . $dims . ']';
			}
			$line .= " \u{00D7} " . $qty;   // 2.5 as "2.5", as on a lead of the CRM
			$note  = self::one_line( self::strip_money( (string) ( $item['notes'] ?? '' ) ) );
			if ( '' !== $note ) {
				$line .= "\n   Note: " . $note;
			}
			$team = self::one_line( ZEST_Side_Notes::text( $item ) );
			if ( '' !== $team ) {
				$line .= "\n   Team: " . $team;
			}
			$lines[] = $line;
		}
		return $lines;
	}

	/**
	 * The whole block, or '' when there is nothing measured to add (the caller refuses rather than post an empty block).
	 *
	 * @param array    $ctx   { est_num (required), customer_name, address, salesperson, invoice_num, added_by, added_at }
	 * @param array    $items the parsed lines
	 * @param string[] $image_urls photos taken with the measurements (gated addresses only)
	 */
	public static function build_note( array $ctx, array $items, array $image_urls = array() ): string {
		$est_num = self::one_line( (string) ( $ctx['est_num'] ?? '' ) );
		$rows    = self::note_item_lines( $items );
		if ( '' === $est_num || ! $rows ) {
			return '';
		}
		$out = array( self::header() );
		foreach ( array(
			'customer_name' => __( 'Customer:', 'zorderz' ),
			'address'       => __( 'Address:', 'zorderz' ),
		) as $k => $label ) {
			$v = self::one_line( (string) ( $ctx[ $k ] ?? '' ) );
			if ( '' !== $v ) {
				$out[] = $label . ' ' . $v;
			}
		}
		$out[] = 'Estimate #: ' . $est_num;
		$sp    = self::one_line( (string) ( $ctx['salesperson'] ?? '' ) );
		if ( '' !== $sp ) {
			$out[] = __( 'Salesperson:', 'zorderz' ) . ' ' . $sp;
		}
		$inv = self::one_line( (string) ( $ctx['invoice_num'] ?? '' ) );
		if ( '' !== $inv ) {
			$out[] = 'Invoice #: ' . $inv;
		}
		$at    = self::one_line( (string) ( $ctx['added_at'] ?? '' ) );
		$by    = self::one_line( (string) ( $ctx['added_by'] ?? '' ) );
		$out[] = self::ADDED_AT_LABEL . ' ' . ( '' !== $at ? $at : __( 'unknown time', 'zorderz' ) ) . ( '' !== $by ? ' ' . sprintf( __( 'by %s', 'zorderz' ), $by ) : '' );
		$out[] = __( '(Measured after the estimate was made. The estimate and any invoice were NOT changed, and there are no prices here. This block replaces any earlier measurement block on this lead.)', 'zorderz' );
		$out[] = '';
		$out[] = __( '-- LINE ITEMS (with measurements) --', 'zorderz' );
		foreach ( $rows as $l ) {
			$out[] = $l;
		}
		$out = array_merge( $out, self::photo_lines( $image_urls ) );
		return implode( "\n", $out );
	}

	/** The section of a note that names its photos, or nothing. Words close it: an address at the very end can run into what comes after it. */
	public static function photo_lines( array $image_urls ): array {
		$urls = array_values( array_filter( array_map( 'strval', $image_urls ) ) );
		$out  = $urls ? array( '', __( '-- PHOTOS AND SKETCHES --', 'zorderz' ) ) : array();
		foreach ( $urls as $i => $u ) {
			$out[] = sprintf( __( 'Photo %d:', 'zorderz' ), $i + 1 ) . ' ' . self::one_line( $u );
		}
		return $urls ? array_merge( $out, array( __( '(Measurement photos for the team, not the customer)', 'zorderz' ) ) ) : $out;
	}

	/* ------------------------------------------------------------------ the block with more pieces in it (pure) */

	/** The line that names the save a block was written for, so a second try finds it. Not one of the block's stamps. */
	const RAISED_MARK = 'Change saved in the app:';

	/** The block says how it came about. The first words of confirm_line() tell the two apart. */
	private static function raised_line(): string {
		return '(Written when a count was raised in the Estimates app and the size of each extra piece was given there. No prices here. The rows are the measurements as they stood, with the extra pieces at the end. This block replaces any earlier measurement block on this lead.)';
	}
	private static function confirm_line(): string {
		return '(Confirmed when a count was raised in the Estimates app: these measurements already held it, and no row was added. No prices here. This block replaces any earlier measurement block on this lead.)';
	}

	/** Was this block only confirmed as it stood? */
	public static function is_confirmed( string $block ): bool {
		return false !== strpos( $block, '(Confirmed when a count was raised in the Estimates app' );
	}

	/** Inches as the block writes them: "14", "14.5", "3.25". */
	public static function inches( float $v ): string {
		$t = rtrim( rtrim( number_format( round( $v, 2 ), 2, '.', '' ), '0' ), '.' );
		return '' === $t ? '0' : $t;
	}

	/** A billing line's words as a row of the block: no money, no square bracket (it holds the size), no count sign. */
	public static function row_words( string $name, string $description ): string {
		$text = trim( $name ) . ( '' !== trim( $description ) ? ' - ' . trim( $description ) : '' );
		return self::one_line( strtr( self::strip_money( $text ), array( '[' => '(', ']' => ')' ) ) );
	}

	/** Is this one of this app's own measurement blocks (its first line says so)? */
	public static function is_app_block( string $block ): bool {
		$a    = defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER' ) : 'ZDZ Measurements';
		$b    = defined( 'ZPREP_CONTRACT_MEAS_MARKER2' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER2' ) : 'FULL MEASUREMENTS';
		$head = trim( (string) strtok( ltrim( $block ), "\n" ) );
		return (bool) preg_match( '/^=+\s*' . preg_quote( $a, '/' ) . '\s*[\x{2013}\x{2014}-]+\s*' . preg_quote( $b, '/' ) . '\b/iu', $head );
	}

	/**
	 * The measurements as they stood, with these extra pieces, or '' when they cannot be added: the block is not this app's
	 * own, names another estimate, has no section of rows, or there is nothing to add. $extras: { text, w, h, qty } in
	 * inches. $ctx: est_num, added_at, added_by, mark, invoice_num, confirm (write the block again as it is).
	 */
	public static function extend_block( string $block, array $extras, array $ctx ): string {
		$est = trim( (string) ( $ctx['est_num'] ?? '' ) );
		if ( '' === $est || ! self::is_app_block( $block ) || ! preg_match( '/^\s*Estimate #:[ \t]*(\S[^\r\n]*?)[ \t]*$/m', $block, $m ) || $m[1] !== $est ) {
			return '';
		}
		$rows = array();
		foreach ( $extras as $x ) {
			$w = is_array( $x ) ? (float) ( $x['w'] ?? 0 ) : 0.0;
			$h = is_array( $x ) ? (float) ( $x['h'] ?? 0 ) : 0.0;
			$q = is_array( $x ) ? (int) ( $x['qty'] ?? 0 ) : 0;
			$t = is_array( $x ) ? self::row_words( (string) ( $x['text'] ?? '' ), '' ) : '';
			if ( $w > 0 && $h > 0 && $q > 0 && '' !== $t ) {
				$rows[] = $t . ' [' . self::inches( $w ) . '" x ' . self::inches( $h ) . "\"] \u{00D7} " . $q;
			}
		}
		$confirm = ! empty( $ctx['confirm'] );
		if ( ! $rows && ! $confirm ) {
			return '';
		}
		// The rows are the block's first "-- ... --" section, whatever language its title is in; the next one ends them.
		$lines = (array) preg_split( '/\R/u', $block );
		$heads = array_keys( preg_grep( '/^\s*--\s/', $lines ) );
		if ( ! $heads ) {
			return '';
		}
		$start = $heads[0];
		$end   = $heads[1] ?? count( $lines );

		// The top: this class's own first line; the lines about the old block's time and why it was written go.
		$out = array( self::header() );
		$inv = self::one_line( (string) ( $ctx['invoice_num'] ?? '' ) );
		foreach ( array_slice( $lines, 1, max( 0, $start - 1 ) ) as $l ) {
			$l = trim( (string) $l );
			if ( '' === $l || '(' === $l[0] || preg_match( '/^(?:' . preg_quote( self::ADDED_AT_LABEL, '/' ) . '|' . preg_quote( self::RAISED_MARK, '/' ) . '|Note written:)/i', $l ) ) {
				continue;
			}
			if ( preg_match( '/^Invoice #:/i', $l ) ) {
				$inv = '';   // already named
			}
			$out[] = self::strip_money( $l );
		}
		if ( '' !== $inv ) {
			$out[] = 'Invoice #: ' . $inv;
		}
		$by    = self::one_line( (string) ( $ctx['added_by'] ?? '' ) );
		$out[] = self::ADDED_AT_LABEL . ' ' . self::one_line( (string) ( $ctx['added_at'] ?? '' ) ) . ( '' !== $by ? ' by ' . $by : '' );
		$out[] = $confirm ? self::confirm_line() : self::raised_line();
		$mark  = self::one_line( (string) ( $ctx['mark'] ?? '' ) );
		if ( '' !== $mark ) {
			$out[] = self::RAISED_MARK . ' ' . $mark;
		}
		$out[] = '';

		// The rows as they were (money out), then the new ones, numbered on from the highest number there.
		$sec  = array_slice( $lines, $start, $end - $start );
		$last = 0;
		$n    = 0;
		foreach ( $sec as $i => $l ) {
			if ( preg_match( '/^\s*(\d+)\.\s/', (string) $l, $nm ) ) {
				$n = max( $n, (int) $nm[1] );
			}
			$last      = '' !== trim( (string) $l ) ? $i : $last;
			$sec[ $i ] = rtrim( self::keep_indent( (string) $l ) );
		}
		$add = array();
		foreach ( $rows as $r ) {
			$add[] = ( ++$n ) . '. ' . $r;
		}
		array_splice( $sec, $last + 1, 0, $add );
		foreach ( array_merge( $sec, array_slice( $lines, $end ) ) as $l ) {
			$out[] = rtrim( self::keep_indent( (string) $l ) );
		}
		return rtrim( implode( "\n", $out ) );
	}

	/** Money out of a line, its leading spaces kept (a row's own notes stand under it, indented). */
	private static function keep_indent( string $l ): string {
		preg_match( '/^\s*/', $l, $m );
		return $m[0] . self::strip_money( substr( $l, strlen( $m[0] ) ) );
	}

	/* ------------------------------------------------------------------ is it this estimate's lead? (pure) */

	/** Does this text name this estimate number? The number must end there: "#10" never matches "#1042" or "#10/2026". */
	public static function text_names_estimate( string $text, string $est_num ): bool {
		$est_num = trim( $est_num );
		if ( '' === $text || ! ZDZ_Doc_Number::ok( $est_num ) ) {
			return false;
		}
		return (bool) preg_match( '/\b(?:estimate|est\.?)\s*(?:number|num|no\.?)?\s*#?\s*:?\s*0*' . preg_quote( ltrim( $est_num, '0' ), '/' ) . '(?![\p{L}\d]|[.\/_-][\p{L}\d])/iu', $text );
	}

	/** Every note body on a CRM lead, whatever the field is called. */
	public static function lead_note_bodies( array $lead ): array {
		$bodies = array();
		foreach ( (array) ( $lead['notes'] ?? array() ) as $note ) {
			if ( is_string( $note ) ) {
				$bodies[] = $note;
				continue;
			}
			if ( ! is_array( $note ) ) {
				continue;
			}
			foreach ( array( 'body', 'noteBody', 'htmlBody', 'note', 'text', 'content', 'noteMarkup' ) as $f ) {
				if ( ! empty( $note[ $f ] ) && is_string( $note[ $f ] ) ) {
					$bodies[] = $note[ $f ];
					break;
				}
			}
		}
		return $bodies;
	}

	/** The lead's estimate-number custom field ($fields: the names or ids it may be under), in either shape. */
	public static function lead_estimate_field( array $lead, array $fields ): string {
		$cf = $lead['customFields'] ?? array();
		if ( ! is_array( $cf ) || ! $fields ) {
			return '';
		}
		foreach ( $fields as $f ) {
			$f = (string) $f;
			if ( '' !== $f && isset( $cf[ $f ] ) && is_scalar( $cf[ $f ] ) ) {
				return trim( (string) $cf[ $f ] );
			}
		}
		foreach ( $cf as $v ) {
			if ( ! is_array( $v ) || ! isset( $v['value'] ) || ! is_scalar( $v['value'] ) ) {
				continue;
			}
			foreach ( $fields as $f ) {
				if ( '' !== (string) $f && ( 0 === strcasecmp( (string) ( $v['name'] ?? '' ), (string) $f ) || (string) ( $v['id'] ?? '' ) === (string) $f ) ) {
					return trim( (string) $v['value'] );
				}
			}
		}
		return '';
	}

	/** Contact ids on a lead. */
	public static function lead_contact_ids( array $lead ): array {
		$ids = array();
		foreach ( (array) ( $lead['contacts'] ?? array() ) as $c ) {
			if ( is_array( $c ) && isset( $c['id'] ) ) {
				$ids[] = (string) (int) $c['id'];
			} elseif ( is_scalar( $c ) ) {
				$ids[] = (string) (int) $c;
			}
		}
		return array_values( array_filter( $ids, static function ( $v ) { return '0' !== $v; } ) );
	}

	/**
	 * Is this lead positively the one for this estimate? A note is written only onto the same customer's record; when that
	 * cannot be shown, the write is refused, not guessed. Any one is enough: the lead's estimate-number field is this
	 * number; a note on the lead names this estimate; the lead carries the contact this app recorded for the estimate.
	 * The lead id alone is not evidence: it is the claim being checked. A field naming ANOTHER estimate refuses outright.
	 *
	 * @return array{ok:bool, why:string}
	 */
	public static function lead_matches( array $lead, string $est_num, string $contact_id = '', array $fields = array() ): array {
		$est_num = ltrim( trim( $est_num ), '0' );
		if ( '' === $est_num || ! $lead ) {
			return array( 'ok' => false, 'why' => 'no lead or no estimate number' );
		}
		$field = ltrim( self::lead_estimate_field( $lead, $fields ), '0#' );
		if ( '' !== $field ) {
			return $field === $est_num ? array( 'ok' => true, 'why' => 'estimate-number field' ) : array( 'ok' => false, 'why' => 'the lead names another estimate' );
		}
		foreach ( self::lead_note_bodies( $lead ) as $body ) {
			if ( self::text_names_estimate( $body, $est_num ) ) {
				return array( 'ok' => true, 'why' => 'a note names the estimate' );
			}
		}
		$contact_id = trim( $contact_id );
		if ( '' !== $contact_id && '0' !== $contact_id && in_array( (string) (int) $contact_id, self::lead_contact_ids( $lead ), true ) ) {
			return array( 'ok' => true, 'why' => 'same contact as the estimate' );
		}
		return array( 'ok' => false, 'why' => 'nothing on the lead ties it to this estimate' );
	}

	/** The custom field the estimate number is kept in on a lead: the CRM mapping's id and name. */
	public static function estimate_fields(): array {
		$map = function_exists( 'apply_filters' ) ? (array) apply_filters( 'zdz_crm_mappings', array() ) : array();
		$row = (array) ( $map['custom_fields']['billing_document_number'] ?? array() );
		return array_values( array_filter( array( (string) ( $row['external_id'] ?? '' ), (string) ( $row['name'] ?? '' ) ), 'strlen' ) );
	}
}
