<?php
/**
 * ZEST_Line_Edits - changes to an estimate's lines, made on purpose and said by whom.
 *
 * Easy to change, hard to change by accident, and every change says who made it. The pure part takes the document's
 * lines, the person's changes and their rights, and gives back the new lines and a log; the endpoints read the
 * document, hand it here, and write what comes back.
 *
 * A change is one of:
 *   text    {line, field: name|description, to}   the whole wording, typed (a deliberate second step)
 *   option  {line, field, start, end, from, to, slot, option}
 *           one word swapped for another choice of the same kind (the press-and-hold menu), checked against the
 *           business's option map (ZEST_Line_Options::check_option): `from` must be what is there and name an option
 *           of `slot`, the slot must belong to the line's family, and `to` must be exactly the chosen option's words
 *   qty     {line, to}
 *   rate    {line, to}
 *   remove  {line}
 *   add     {name, description, qty, rate}
 * Lines are numbered as loaded (0-based). The whole set applies, or none of it does. A change to a line that no longer
 * reads as the person saw it is refused (base_hash), never guessed.
 *
 * Rights (rights()): the wording for the estimate's owner; quantities and prices only with the price rights
 * (ZEST_Rights, zest_field_permissions: edit_pricing, edit_quantity) and never for somebody who does not see
 * prices (Safe Mode among the reasons); an invoice with a payment on it keeps its prices and quantities for the admin tier; an archived
 * document is read only. Adding or removing a line needs both price and quantity rights. Deny by default: a right
 * nobody granted is no right.
 *
 * The reference and the notes ride along with the same save (`words`, ZEST_Doc_Words).
 *
 * Endpoints: zest_line_edits_load {id} (the lines, the rights, the base hash, where the estimate stands (ZEST_Sheet) and an
 * edit token, ZEST_Edit_Token);
 * zest_line_edits_save {id, token, base, changes, reason, batch, sizes, words} (checked and applied; an estimate the billing system
 * holds is saved as the document view saves one, ZEST_Billing_View::save(): one at a time, its history first, every other
 * field of each line kept, read back and compared, this app's row updated, the change told to the CRM when the business
 * wants that; one it does not hold is saved in this app; an "Edited by" line in the notes once per editor per day).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-code-gate.php';
require_once __DIR__ . '/class-zest-own-lines.php';

class ZEST_Line_Edits {

	const MAX_CHANGES = 60;
	const MAX_NAME    = 300;
	const MAX_DESC    = 2000;
	const MAX_REASON  = 300;
	const MAX_QTY     = 10000;
	const MAX_RATE    = 100000;

	public static function init(): void {
		add_action( 'wp_ajax_zest_line_edits_load', array( __CLASS__, 'ajax_load' ) );
		add_action( 'wp_ajax_zest_line_edits_save', array( __CLASS__, 'ajax_save' ) );
	}

	/* ------------------------------------------------------------ reading a document */

	/** Billing-shape lines -> the editor's plain shape; fields it does not edit (taxes, type) ride in `keep`. */
	public static function lines_from_doc( array $doc ): array {
		$out = array();
		foreach ( array_values( (array) ( $doc['lines'] ?? array() ) ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$keep = array();
			foreach ( array( 'type', 'taxName1', 'taxAmount1', 'taxName2', 'taxAmount2', 'taxNumber1', 'taxNumber2', 'expenseid', 'compounded_tax' ) as $k ) {
				if ( array_key_exists( $k, $l ) && null !== $l[ $k ] && '' !== $l[ $k ] ) {
					$keep[ $k ] = $l[ $k ];
				}
			}
			$out[] = array(
				'name'        => (string) ( $l['name'] ?? '' ),
				'description' => (string) ( $l['description'] ?? '' ),
				'qty'         => self::num( $l['qty'] ?? 1 ),
				'rate'        => self::num( is_array( $l['unit_cost'] ?? null ) ? ( $l['unit_cost']['amount'] ?? 0 ) : ( $l['unit_cost'] ?? 0 ) ),
				'keep'        => $keep,
				'raw_qty'     => is_scalar( $l['qty'] ?? null ) ? (string) $l['qty'] : '',
				'raw_rate'    => is_array( $l['unit_cost'] ?? null ) ? (string) ( $l['unit_cost']['amount'] ?? '' ) : (string) ( $l['unit_cost'] ?? '' ),
			);
		}
		return $out;
	}

	/** A hash of what the person saw: wording, quantities, rates and notes. */
	public static function base_hash( array $lines, string $notes ): string {
		$rows = array();
		foreach ( $lines as $l ) {
			$rows[] = array( (string) $l['name'], (string) $l['description'], self::fmt( $l['qty'] ), self::fmt( $l['rate'] ) );
		}
		return substr( hash( 'sha256', (string) json_encode( array( $rows, self::nl( $notes ) ) ) ), 0, 24 );
	}

	public static function total( array $lines ): float {
		$t = 0.0;
		foreach ( $lines as $l ) {
			$t += self::line_amount( $l );
		}
		return round( $t, 2 );
	}

	/**
	 * What this person may change on this document. $perms: the resolved field permissions; $admin: the admin tier;
	 * $kind: estimate | invoice; $blind: they do not see prices.
	 *
	 * @return array{text:bool,qty:bool,price:bool,add_remove:bool,note:string}
	 */
	public static function rights( array $doc, string $kind, array $perms, bool $admin, bool $blind = false ): array {
		$active  = 0 === (int) ( $doc['vis_state'] ?? 0 );
		$wording = $active && ! empty( $perms['edit_wording'] );
		$price   = $active && ! empty( $perms['edit_pricing'] ) && ! $blind;
		$qty     = $active && ! empty( $perms['edit_quantity'] );
		$note    = $active ? '' : __( 'Archived in the billing system: read only.', 'zorderz' );
		$paid    = self::num( is_array( $doc['paid'] ?? null ) ? ( $doc['paid']['amount'] ?? 0 ) : ( $doc['paid'] ?? 0 ) );
		if ( 'invoice' === $kind && $paid > 0.0 && ! $admin ) {
			$price = false;
			$qty   = false;
			$note  = __( 'This invoice has a payment, so only an admin can change its prices or quantities. Wording changes are fine.', 'zorderz' );
		}
		return array( 'text' => $wording, 'qty' => $qty, 'price' => $price, 'add_remove' => $price && $qty, 'note' => $note );
	}

	/* ------------------------------------------------------------ applying */

	/**
	 * Validate and apply. $rights: text, qty, price, add_remove (and options, defaulting to text). $map: the option map
	 * for option swaps (ZEST_Line_Options::get()); without one an option swap is refused.
	 *
	 * @return array { ok, error?, lines?, from?, log? }  from: for each of the lines, which one of $lines it was, null for a new one; log rows: { line_no, type, field, before, after, before_amount, after_amount, slot?, option?, label? }
	 *         label: the line's own name as loaded, on a quantity or a price (so the history says which line it was)
	 */
	public static function apply( array $lines, array $changes, array $rights, ?array $map = null ): array {
		if ( ! $changes ) {
			return self::fail( __( 'There are no changes to save.', 'zorderz' ) );
		}
		if ( count( $changes ) > self::MAX_CHANGES ) {
			return self::fail( __( 'Too many changes at once. Save in smaller steps.', 'zorderz' ) );
		}
		$n      = count( $lines );
		$text   = array();
		$qty    = array();
		$rate   = array();
		$remove = array();
		$adds   = array();
		$swaps  = array();
		foreach ( $changes as $c ) {
			if ( ! is_array( $c ) ) {
				return self::fail( __( 'A change was not understood.', 'zorderz' ) );
			}
			$type = (string) ( $c['type'] ?? '' );
			if ( 'add' === $type ) {
				if ( empty( $rights['add_remove'] ) ) {
					return self::fail( __( 'You cannot add lines to this document.', 'zorderz' ) );
				}
				$adds[] = $c;
				continue;
			}
			$i = $c['line'] ?? null;
			if ( ! is_int( $i ) && ! ( is_string( $i ) && ctype_digit( $i ) ) ) {
				return self::fail( __( 'A change named no line.', 'zorderz' ) );
			}
			$i = (int) $i;
			if ( $i < 0 || $i >= $n ) {
				return self::fail( __( 'A change named a line that is not on this document.', 'zorderz' ) );
			}
			switch ( $type ) {
				case 'text':
					$field = (string) ( $c['field'] ?? '' );
					if ( 'name' !== $field && 'description' !== $field ) {
						return self::fail( __( 'A change named no part of the line.', 'zorderz' ) );
					}
					if ( empty( $rights['text'] ) ) {
						return self::fail( __( 'You cannot change the wording of this document.', 'zorderz' ) );
					}
					if ( isset( $text[ $i . '|' . $field ] ) || isset( $swaps[ $i . '|' . $field ] ) ) {
						/* translators: %d: line number */
						return self::fail( sprintf( __( 'Line %d was changed two ways at once. Undo one and save again.', 'zorderz' ), $i + 1 ) );
					}
					$text[ $i . '|' . $field ] = $c;
					break;
				case 'option':
					$field = (string) ( $c['field'] ?? '' );
					if ( 'name' !== $field && 'description' !== $field ) {
						return self::fail( __( 'A change named no part of the line.', 'zorderz' ) );
					}
					if ( empty( $rights['options'] ?? $rights['text'] ?? false ) ) {
						return self::fail( __( 'You cannot change the wording of this document.', 'zorderz' ) );
					}
					if ( isset( $text[ $i . '|' . $field ] ) ) {
						/* translators: %d: line number */
						return self::fail( sprintf( __( 'Line %d was changed two ways at once. Undo one and save again.', 'zorderz' ), $i + 1 ) );
					}
					$swaps[ $i . '|' . $field ][] = $c;
					break;
				case 'qty':
					if ( empty( $rights['qty'] ) ) {
						return self::fail( __( 'You cannot change quantities on this document.', 'zorderz' ) );
					}
					if ( isset( $qty[ $i ] ) ) {
						/* translators: %d: line number */
						return self::fail( sprintf( __( 'Line %d\'s quantity was changed twice.', 'zorderz' ), $i + 1 ) );
					}
					$qty[ $i ] = $c;
					break;
				case 'rate':
					if ( empty( $rights['price'] ) ) {
						return self::fail( __( 'You cannot change prices on this document.', 'zorderz' ) );
					}
					if ( isset( $rate[ $i ] ) ) {
						/* translators: %d: line number */
						return self::fail( sprintf( __( 'Line %d\'s price was changed twice.', 'zorderz' ), $i + 1 ) );
					}
					$rate[ $i ] = $c;
					break;
				case 'remove':
					if ( empty( $rights['add_remove'] ) ) {
						return self::fail( __( 'You cannot remove lines from this document.', 'zorderz' ) );
					}
					$remove[ $i ] = true;
					break;
				default:
					return self::fail( __( 'A change was not understood.', 'zorderz' ) );
			}
		}

		$out  = $lines;
		$from = array_keys( $lines );
		$log  = array();
		foreach ( $text as $k => $c ) {
			list( $i, $field ) = explode( '|', $k );
			$i      = (int) $i;
			$before = (string) $lines[ $i ][ $field ];
			$to     = self::clean_text( (string) ( $c['to'] ?? '' ) );
			$max    = 'name' === $field ? self::MAX_NAME : self::MAX_DESC;
			if ( mb_strlen( $to, 'UTF-8' ) > $max && mb_strlen( $to, 'UTF-8' ) > mb_strlen( $before, 'UTF-8' ) ) {
				/* translators: 1: line number, 2: name or description, 3: most characters */
				return self::fail( sprintf( __( 'Line %1$d: the %2$s is too long (%3$d characters at most).', 'zorderz' ), $i + 1, $field, $max ) );
			}
			if ( 'name' === $field && '' === trim( $to ) ) {
				/* translators: %d: line number */
				return self::fail( sprintf( __( 'Line %d needs a name.', 'zorderz' ), $i + 1 ) );
			}
			if ( $to === $before ) {
				continue;
			}
			$out[ $i ][ $field ] = $to;
			$log[]               = self::row( $i, 'text', $field, $before, $to );
		}
		foreach ( $swaps as $k => $set ) {
			if ( ! $map || ! class_exists( 'ZEST_Line_Options' ) ) {
				return self::fail( __( 'The list of choices is not available right now, so nothing was saved.', 'zorderz' ) );
			}
			list( $i, $field ) = explode( '|', $k );
			$i   = (int) $i;
			$fam = ZEST_Line_Options::family_of( (string) $lines[ $i ]['name'] . ' - ' . (string) $lines[ $i ]['description'], $map ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- ZEST_Line_Options::family_of() is a method of this app, not the removed fam extension
			$res = ZEST_Line_Options::apply_swaps( (string) $lines[ $i ][ $field ], $set, $map, $fam ? (array) $fam['slots'] : array() );
			if ( is_string( $res ) ) {
				/* translators: 1: line number, 2: the reason */
				return self::fail( sprintf( __( 'Line %1$d: %2$s', 'zorderz' ), $i + 1, $res ) );
			}
			$out[ $i ][ $field ] = $res[0];
			foreach ( $res[1] as $v ) {
				$log[] = self::row( $i, 'option', $field, $v['from'], $v['to'] ) + array( 'slot' => $v['slot'], 'option' => $v['option'] );
			}
		}
		foreach ( $qty as $i => $c ) {
			$to = self::parse_num( $c['to'] ?? null, false );
			if ( null === $to || $to <= 0 || $to > self::MAX_QTY ) {
				/* translators: %d: line number */
				return self::fail( sprintf( __( 'Line %d: the quantity must be a number above 0.', 'zorderz' ), $i + 1 ) . self::type_it_like( $to, false, $c['to'] ?? '' ) );
			}
			if ( self::fmt( $to ) === self::fmt( $lines[ $i ]['qty'] ) ) {
				continue;
			}
			$out[ $i ]['qty'] = $to;
			$log[] = self::row( $i, 'qty', 'qty', self::fmt( $lines[ $i ]['qty'] ), self::fmt( $to ), self::line_amount( $lines[ $i ] ), self::amount( (float) $to, (float) $out[ $i ]['rate'] ) ) + array( 'label' => self::line_label( $lines[ $i ] ) );
		}
		foreach ( $rate as $i => $c ) {
			$to = self::parse_num( $c['to'] ?? null );
			if ( null === $to || abs( $to ) > self::max_rate() ) {
				/* translators: %d: line number */
				return self::fail( sprintf( __( 'Line %d: the price must be a number.', 'zorderz' ), $i + 1 ) . self::type_it_like( $to, true, $c['to'] ?? '' ) );
			}
			if ( self::fmt( $to ) === self::fmt( $lines[ $i ]['rate'] ) ) {
				continue;
			}
			$out[ $i ]['rate'] = $to;
			$log[] = self::row( $i, 'rate', 'rate', self::money( $lines[ $i ]['rate'] ), self::money( $to ), self::line_amount( $lines[ $i ] ), self::amount( (float) $out[ $i ]['qty'], (float) $to ) ) + array( 'label' => self::line_label( $lines[ $i ] ) );
		}
		krsort( $remove );
		foreach ( array_keys( $remove ) as $i ) {
			$log[] = self::row( $i, 'remove', 'line', self::line_label( $out[ $i ] ), '', self::line_amount( $out[ $i ] ), 0.0 );
			array_splice( $out, $i, 1 );
			array_splice( $from, $i, 1 );
		}
		// one of two options removed: the option kept loses its option wording, so the customer's copy reads as one line
		if ( $remove && class_exists( 'ZEST_Price_Book_Lines' ) ) {
			$clean = ZEST_Price_Book_Lines::clean_lone_option( $out, 'description' );
			foreach ( $clean as $k => $l ) {
				if ( (string) $l['description'] !== (string) $out[ $k ]['description'] ) {
					$log[] = self::row( $k, 'text', 'description', (string) $out[ $k ]['description'], (string) $l['description'] );
					$out[ $k ]['description'] = (string) $l['description'];
				}
			}
		}
		$last = $adds ? ZEST_Own_Lines::closing( $out ) : 0;   // what the business ends with stays last
		foreach ( $adds as $c ) {
			$name = self::clean_text( (string) ( $c['name'] ?? '' ) );
			$desc = self::clean_text( (string) ( $c['description'] ?? '' ) );
			if ( mb_strlen( $name, 'UTF-8' ) > self::MAX_NAME || mb_strlen( $desc, 'UTF-8' ) > self::MAX_DESC ) {
				return self::fail( __( 'A new line is too long.', 'zorderz' ) );
			}
			$q = self::parse_num( $c['qty'] ?? 1, false );
			$r = self::parse_num( $c['rate'] ?? 0 );
			if ( '' === trim( $name ) ) {
				return self::fail( __( 'A new line needs a name.', 'zorderz' ) );
			}
			if ( null === $q || $q <= 0 || $q > self::MAX_QTY ) {
				return self::fail( __( 'A new line needs a quantity above 0.', 'zorderz' ) . self::type_it_like( $q, false, $c['qty'] ?? '' ) );
			}
			if ( null === $r || abs( $r ) > self::max_rate() ) {
				return self::fail( __( 'A new line needs a price (0 is fine).', 'zorderz' ) . self::type_it_like( $r, true, $c['rate'] ?? '' ) );
			}
			$new = array( 'name' => $name, 'description' => $desc, 'qty' => $q, 'rate' => $r, 'keep' => array( 'type' => 0 ), 'new' => true );
			$at  = count( $out ) - $last;
			array_splice( $out, $at, 0, array( $new ) );
			array_splice( $from, $at, 0, array( null ) );
			$log[] = self::row( $at, 'add', 'line', '', self::line_label( $new ), 0.0, self::amount( $q, $r ) );
		}
		if ( ! $out ) {
			return self::fail( __( 'A document needs at least one line.', 'zorderz' ) );
		}
		// a job at one price: when what is in it changed, its price is worked out again (the review said what it becomes)
		foreach ( class_exists( 'ZEST_Price_Book_Lines' ) ? ZEST_Price_Book_Lines::again( $lines, $out ) : array() as $k => $to ) {
			$was               = $out[ $k ];
			$out[ $k ]['rate'] = $to;
			$log[]             = self::row( $k, 'rate', 'rate', self::money( $was['rate'] ), self::money( $to ), self::line_amount( $was ), self::line_amount( $out[ $k ] ) ) + array( 'label' => self::line_label( $was ) );
		}
		if ( ! $log ) {
			return self::fail( __( 'Nothing would change, so nothing was saved.', 'zorderz' ) );
		}
		return array( 'ok' => true, 'lines' => $out, 'from' => $from, 'log' => $log );
	}

	/* ------------------------------------------------------------ writing */

	/** The editor's lines -> billing-shape lines, every kept field written back; an untouched figure goes back as read. */
	public static function to_wire_lines( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$row                = array_merge( array( 'type' => 0 ), (array) ( $l['keep'] ?? array() ) );
			$row['name']        = (string) $l['name'];
			$row['description'] = (string) $l['description'];
			$raw_q              = (string) ( $l['raw_qty'] ?? '' );
			$raw_r              = (string) ( $l['raw_rate'] ?? '' );
			$row['qty']         = ( '' !== $raw_q && is_numeric( $raw_q ) && (float) $raw_q == (float) $l['qty'] ) ? $raw_q : self::fmt( $l['qty'] ); // phpcs:ignore WordPress.PHP.StrictComparisons -- numeric equality of a figure as read
			$row['unit_cost']   = array( 'amount' => ( '' !== $raw_r && is_numeric( $raw_r ) && (float) $raw_r == (float) $l['rate'] ) ? $raw_r : number_format( (float) $l['rate'], 2, '.', '' ) ); // phpcs:ignore WordPress.PHP.StrictComparisons -- as above
			$out[]              = $row;
		}
		return $out;
	}

	/** Do the saved lines read as what was sent? '' or the first line that differs (1-based), or 'count'. */
	public static function verify( array $sent, array $doc ): string {
		$got = self::lines_from_doc( $doc );
		if ( count( $got ) !== count( $sent ) ) {
			return 'count';
		}
		foreach ( $sent as $i => $l ) {
			$g = $got[ $i ];
			if ( self::nl( $g['name'] ) !== self::nl( $l['name'] ) || self::nl( $g['description'] ) !== self::nl( $l['description'] )
				|| self::fmt( $g['qty'] ) !== self::fmt( $l['qty'] ) || self::fmt( $g['rate'] ) !== self::fmt( $l['rate'] ) ) {
				return (string) ( $i + 1 );
			}
		}
		return '';
	}

	/**
	 * The "Edited by" line (document conventions estimate.edited_by_line, default "Edited by: {initials} - {date}"),
	 * added once per editor per day, and not for the person the provenance line names.
	 */
	public static function edited_by( string $notes, string $initials, string $date ): string {
		$initials = strtoupper( trim( $initials ) );
		if ( '' === $initials ) {
			return $notes;
		}
		if ( class_exists( 'ZEST_Salesperson' ) && in_array( $initials, ZEST_Salesperson::provenance_codes( $notes ), true ) ) {
			return $notes;
		}
		$tmpl = class_exists( 'ZDZ_Doc_Conventions' ) ? (string) ZDZ_Doc_Conventions::get( 'estimate.edited_by_line', '' ) : '';
		$tmpl = ( '' !== trim( $tmpl ) && false !== strpos( $tmpl, '{initials}' ) ) ? $tmpl : 'Edited by: {initials} - {date}';
		$line = strtr( $tmpl, array( '{initials}' => $initials, '{date}' => $date ) );
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $notes ) as $l ) {
			if ( trim( (string) $l ) === $line ) {
				return $notes;
			}
		}
		return '' === rtrim( $notes ) ? $line : rtrim( $notes ) . "\n" . $line;
	}

	/**
	 * Plain one-line descriptions of a save, for the review sheet and the history, a quantity or a price with its line's
	 * name: "Line 3 (Widget): quantity 5 to 6".
	 */
	public static function summary( array $log, bool $money = true ): array {
		$out = array();
		foreach ( $log as $r ) {
			if ( 'words' === $r['type'] || 'also' === $r['type'] ) {
				$out[] = 'words' === $r['type'] ? ZEST_Doc_Words::said( $r ) : (string) $r['after'];   // (a sentence as it stood on the card: ZEST_Chat_Lines::also())
				continue;
			}
			/* translators: %d: line number */
			$line = sprintf( __( 'Line %d', 'zorderz' ), (int) $r['line_no'] );
			$name = self::plain_label( (string) ( $r['label'] ?? '' ) );
			$n    = $line . ( '' !== $name ? ' (' . $name . ')' : '' );
			switch ( $r['type'] ) {
				case 'text':
					$out[] = $n . ': ' . ( 'size' === $r['field'] ? __( 'size changed', 'zorderz' ) : ( 'name' === $r['field'] ? __( 'name reworded', 'zorderz' ) : __( 'description reworded', 'zorderz' ) ) );
					break;
				case 'option':
					/* translators: 1: the word before, 2: the word after */
					$out[] = $n . ': ' . sprintf( __( '"%1$s" to "%2$s"', 'zorderz' ), $r['before'], $r['after'] );
					break;
				case 'qty':
					$out[] = $n . ': ' . sprintf( __( 'quantity %1$s to %2$s', 'zorderz' ), $r['before'], $r['after'] );
					break;
				case 'rate':
					$out[] = $n . ': ' . ( $money ? sprintf( __( 'price %1$s to %2$s', 'zorderz' ), $r['before'], $r['after'] ) : __( 'price changed', 'zorderz' ) );
					break;
				case 'remove':
					$out[] = $line . ' ' . __( 'removed:', 'zorderz' ) . ' ' . $r['before'];   // its name stands in what follows
					break;
				case 'add':
					$out[] = $line . ' ' . __( 'added:', 'zorderz' ) . ' ' . $r['after'];
					break;
			}
		}
		return $out;
	}

	/**
	 * The same, for a note on the CRM lead. The preparation app reads counts out of these sentences, so they are never
	 * translated and carry no square bracket and no multiplication sign (it reads both as sizes and counts), and a price
	 * is said to have changed without its amounts.
	 */
	public static function note_lines( array $log ): array {
		$out = array();
		foreach ( $log as $r ) {
			$n    = 'Line ' . (int) $r['line_no'];
			$name = self::plain_label( (string) ( $r['label'] ?? '' ) );
			$n   .= '' !== $name ? ' (' . $name . ')' : '';
			$from = self::plain_words( (string) $r['before'] );
			$to   = self::plain_words( (string) $r['after'] );
			switch ( $r['type'] ) {
				case 'text':
					$out[] = $n . ': ' . ( 'size' === $r['field'] ? 'size' : ( 'name' === $r['field'] ? 'name' : 'description' ) ) . ' now reads "' . $to . '"';
					break;
				case 'option':
					$out[] = $n . ': "' . $from . '" to "' . $to . '"';
					break;
				case 'qty':
					$out[] = $n . ': quantity ' . $from . ' to ' . $to;
					break;
				case 'rate':
					$out[] = $n . ': its price changed';
					break;
				case 'remove':
					$out[] = $n . ' removed: ' . $from;
					break;
				case 'add':
					$out[] = $n . ' added: ' . $to;
					break;
			}
		}
		return $out;
	}

	/** Lines as this app's rows hold them, whichever way they came: its own, or the billing system's { name, description, qty, unit_cost }. */
	public static function own_shape( array $lines ): array {
		$out = array();
		foreach ( array_filter( $lines, 'is_array' ) as $l ) {
			if ( ! array_key_exists( 'qty', $l ) && ! array_key_exists( 'unit_cost', $l ) ) {
				$out[] = $l;
				continue;
			}
			$p     = is_array( $l['unit_cost'] ?? null ) ? ( $l['unit_cost']['amount'] ?? 0 ) : ( $l['unit_cost'] ?? 0 );
			$out[] = array( 'description' => $l['name'] ?? '', 'sub_description' => $l['description'] ?? '', 'quantity' => $l['qty'] ?? 1, 'unit_price' => $p ) + array_intersect_key( $l, array( 'dimensions' => 1 ) );
		}
		return $out;
	}

	/**
	 * What changed between an estimate's lines before and after, as the rows of a save's log. A line is the same one when its
	 * words are; then when its name is, and no other line on either side bears it; then when it stands at the same place and has
	 * the same quantity, or half its words. Whatever is left was taken off, or put on.
	 *
	 * @param array $was, $now lines { description, sub_description, quantity, unit_price, dimensions }, or as the billing system gives them
	 * @param array $from      set to the line each one was: its place now => its place before
	 */
	public static function changed( array $was, array $now, ?array &$from = null ): array {
		$shape = static function ( array $lines ): array {
			$out = array();
			foreach ( self::own_shape( $lines ) as $l ) {
				$t     = static function ( $v ): string {
					return is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) ) : '';
				};
				$out[] = array( 'name' => $t( $l['description'] ?? '' ), 'text' => $t( $l['sub_description'] ?? '' ), 'qty' => self::num( $l['quantity'] ?? 1 ), 'rate' => self::num( $l['unit_price'] ?? 0 ), 'size' => $t( $l['dimensions'] ?? '' ) );
			}
			return $out;
		};
		$was   = $shape( array_values( array_filter( $was, 'is_array' ) ) );
		$now   = $shape( array_values( array_filter( $now, 'is_array' ) ) );
		$is    = array();   // index now => index before
		$free  = array_fill_keys( array_keys( $was ), true );
		$same  = static function ( array $a, array $b, array $by ): bool {
			foreach ( $by as $k ) {
				if ( is_string( $a[ $k ] ) ? 0 !== strcasecmp( $a[ $k ], $b[ $k ] ) : abs( $a[ $k ] - $b[ $k ] ) > 0.00001 ) {
					return false;
				}
			}
			return true;
		};
		foreach ( array( array( 'name', 'text', 'size', 'qty', 'rate' ), array( 'name', 'text', 'size' ), array( 'name', 'text' ) ) as $by ) {
			foreach ( $now as $j => $n ) {
				foreach ( isset( $is[ $j ] ) ? array() : array_keys( $free ) as $i ) {
					if ( $same( $was[ $i ], $n, $by ) ) {
						$is[ $j ] = $i;
						unset( $free[ $i ] );
						break;
					}
				}
			}
		}
		$count = static function ( array $lines, array $keys, string $name ): int {
			return count( array_filter( $keys, static function ( $k ) use ( $lines, $name ) {
				return 0 === strcasecmp( $lines[ $k ]['name'], $name );
			} ) );
		};
		foreach ( $now as $j => $n ) {
			$left = array_keys( array_diff_key( $now, $is ) );
			foreach ( isset( $is[ $j ] ) || '' === $n['name'] || 1 !== $count( $now, $left, $n['name'] ) || 1 !== $count( $was, array_keys( $free ), $n['name'] ) ? array() : array_keys( $free ) as $i ) {
				if ( 0 === strcasecmp( $was[ $i ]['name'], $n['name'] ) ) {
					$is[ $j ] = $i;
					unset( $free[ $i ] );
					break;
				}
			}
			if ( ! isset( $is[ $j ] ) && isset( $free[ $j ] ) && ( $same( $was[ $j ], $n, array( 'qty' ) ) || ( '' !== $n['text'] && $same( $was[ $j ], $n, array( 'text' ) ) ) ) ) {
				$is[ $j ] = $j;
				unset( $free[ $j ] );
			}
		}
		$from  = $is;
		$whole = static function ( array $l ): string {
			return implode( ', ', array_filter( array( $l['name'], $l['text'], $l['size'] ), 'strlen' ) ) . ' (quantity ' . self::fmt( $l['qty'] ) . ')';
		};
		$log   = array();
		foreach ( $now as $j => $n ) {
			$label = self::line_label( $n );
			if ( ! isset( $is[ $j ] ) ) {
				$log[] = array( 'label' => $label ) + self::row( $j, 'add', 'line', '', $whole( $n ), 0.0, self::amount( $n['qty'], $n['rate'] ) );
				continue;
			}
			$o = $was[ $is[ $j ] ];
			foreach ( array( 'name' => 'name', 'text' => 'description', 'size' => 'size' ) as $k => $field ) {
				if ( $o[ $k ] !== $n[ $k ] ) {
					$log[] = array( 'label' => $label ) + self::row( $j, 'text', $field, $o[ $k ], $n[ $k ] );
				}
			}
			foreach ( array( 'qty', 'rate' ) as $k ) {
				if ( abs( $o[ $k ] - $n[ $k ] ) > 0.00001 ) {
					$say   = 'rate' === $k ? array( __CLASS__, 'money' ) : array( __CLASS__, 'fmt' );
					$log[] = array( 'label' => $label ) + self::row( $j, $k, $k, call_user_func( $say, $o[ $k ] ), call_user_func( $say, $n[ $k ] ), self::amount( $o['qty'], $o['rate'] ), self::amount( $n['qty'], $n['rate'] ) );
				}
			}
		}
		foreach ( array_keys( $free ) as $i ) {
			$log[] = array( 'label' => self::line_label( $was[ $i ] ) ) + self::row( $i, 'remove', 'line', $whole( $was[ $i ] ), '', self::amount( $was[ $i ]['qty'], $was[ $i ]['rate'] ), 0.0 );
		}
		return $log;
	}

	/** Words for a CRM note: one line, no money, no square bracket, no multiplication sign, at most $max characters. */
	public static function plain_words( string $s, int $max = 200 ): string {
		$s = class_exists( 'ZEST_Added_Measurements' ) ? ZEST_Added_Measurements::strip_money( $s ) : $s;
		$s = trim( (string) preg_replace( '/\s+/u', ' ', strtr( $s, array( '[' => '(', ']' => ')', "\u{00D7}" => 'x' ) ) ) );
		return mb_strlen( $s, 'UTF-8' ) > $max ? rtrim( mb_substr( $s, 0, $max - 3, 'UTF-8' ) ) . '...' : $s;
	}

	/** A line's name as it stands in brackets after its number. */
	private static function plain_label( string $s ): string {
		return self::plain_words( $s, 80 );
	}

	/* ------------------------------------------------------------ endpoints */

	private static function perms( int $uid ): array {
		$p = class_exists( 'ZEST_Dashboard' ) ? ZEST_Dashboard::get_resolved_permissions( $uid ) : array();
		return is_array( $p ) ? $p : array();
	}

	/**
	 * What stands above an opened estimate's lines: whose it is, what it comes to (null for somebody who sees no prices), the
	 * address of its paper, and whether a billing system is connected at all.
	 */
	public static function head( array $row, array $doc, string $from, bool $prices ): array {
		$s      = static function ( $v ): string {
			$v = is_scalar( $v ) ? trim( (string) $v ) : '';
			return class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $v ) : $v;
		};
		$theirs = '' !== (string) ( $row['billing_doc_id'] ?? '' );   // the billing system's, and not read just now: its tax and discount are not here, so no total is said and nothing is printed
		$total  = 'billing' === $from ? ( is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['amount'] ?? null ) : ( $doc['amount'] ?? null ) )
			: ( class_exists( 'ZEST_Doc_Renderer' ) && ! $theirs ? ZEST_Doc_Renderer::row_total( $row ) : null );
		return array(
			'customer' => implode( ', ', array_unique( array_filter( array( $s( $row['customer_name'] ?? '' ), $s( $row['customer_org'] ?? '' ) ), 'strlen' ) ) ),
			'address'  => implode( ', ', array_filter( array( $s( $row['customer_street'] ?? '' ), $s( $row['customer_city'] ?? '' ), trim( $s( $row['customer_state'] ?? '' ) . ' ' . $s( $row['customer_zip'] ?? '' ) ) ), 'strlen' ) ),
			'contact'  => implode( ', ', array_filter( array( $s( $row['customer_email'] ?? '' ), $s( $row['customer_phone'] ?? '' ) ), 'strlen' ) ),
			'total'    => $prices && is_numeric( $total ) ? round( (float) $total, 2 ) : null,
			'paper'    => 'billing' === $from || $theirs || ! $prices ? '' : home_url( '/?zest_doc=' . (int) $row['id'] ),   // a billing document prints from there
			'billing'  => 'billing' === $from || $theirs || ( class_exists( 'ZEST_FreshBooks' ) && ZEST_FreshBooks::is_configured() && ! ( class_exists( 'ZEST_Away' ) && ZEST_Away::stands_for( $row ) ) ),   // (what the desk stands in for is whole, and gets there by itself)
		);
	}

	public static function ajax_load(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$asked = time();
		list( $doc, $from ) = ZEST_Deposit_Check::doc_for( $row );
		if ( 'billing' === $from && class_exists( 'ZEST_Last_Word' ) ) {
			ZEST_Last_Word::seen( $doc, $asked );   // the lists show the price that is on the screen now
		}
		$lost = 'billing' === $from ? ZEST_Lost_Answer::settle( 'estimate', $doc, $uid, true ) : '';   // whoever opens it hears whether the last change is there
		$lines  = self::lines_from_doc( $doc );
		$rights = self::rights( $doc, 'estimate', self::perms( $uid ), ZEST_Access::is_admin_tier( $uid ), ! ZEST_Billing_View::sees_prices( $uid ) );
		$cut    = static function ( string $s ): string {
			return class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $s ) : $s;
		};
		$show  = array();
		$kinds = 'billing' === $from && class_exists( 'ZEST_Change_Note' ) && ZEST_Change_Note::wanted( $doc ) ? ZEST_FB_Sizes::kinds( $lines ) : array();   // the pieces whose count, raised, asks a size
		foreach ( $lines as $i => $l ) {
			$show[] = array( 'name' => $cut( $l['name'] ), 'description' => $cut( $l['description'] ), 'qty' => $l['qty'], 'rate' => empty( self::perms( $uid )['view_pricing'] ) ? null : $l['rate'], 'piece' => $kinds[ $i ] ?? '' );
		}
		wp_send_json_success( ( $kinds ? array( 'size_limits' => ZEST_FB_Sizes::limits() ) : array() ) + ZEST_Price_Book_Lines::jobs_for_screen( $lines, ! empty( self::perms( $uid )['view_pricing'] ) ) + array(
			'lines'  => $show,
			'closing' => ZEST_Own_Lines::closing( $lines ),   // so many at the end are the business's own: a new line stands above them
			'lost'   => $lost,
			'rights' => $rights,
			'base'   => self::base_hash( $lines, (string) ( $doc['notes'] ?? '' ) ),
			'from'   => $from,
			'head'   => self::head( $row, $doc, $from, ! empty( self::perms( $uid )['view_pricing'] ) ),
			'state'  => ZEST_Sheet::state( $row, $doc, $from, $uid ),
			'paper'  => ZEST_Sheet::paper( $row, $doc, $from ),
			'desk'   => class_exists( 'ZEST_Desk_Door' ) ? ZEST_Desk_Door::for_row( $row, $from, $uid ) : null,   // its invoice, a payment, and its PDF, while only the desk can make them
			'words'  => ZEST_Doc_Words::shown( $doc, ! empty( $rights['text'] ) ),
			'customer' => array( 'boxes' => ZEST_Sheet_Customer::boxes( $row ), 'print' => ZEST_Sheet_Customer::print_of( $row ) ),
			'token'  => ZEST_Edit_Token::issue( $uid, (int) $row['id'] ),
			'may_say' => ! empty( self::perms( $uid )['view_pricing'] ) && ( $rights['text'] || $rights['qty'] || $rights['price'] ) && 'void' !== (string) ( $row['status'] ?? '' ) && ZEST_Background::reads(),   // may they change it with words?
			'may_measure' => ZEST_Crm_Lead::ready(),   // is there a CRM whose lead takes measurements?
			'codes'  => class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::for_row( $row, $uid ) : array(),
			'changes' => 'billing' === $from ? array( 'kind' => 'estimate', 'id' => (string) ( $doc['id'] ?? '' ) ) + ZEST_Billing_View::changes_of( $doc, 'estimate', ! empty( self::perms( $uid )['view_pricing'] ) ) : ZEST_Changes::here( $row, ! empty( self::perms( $uid )['view_pricing'] ) ),
		) + ( class_exists( 'ZEST_Line_Options' ) ? ZEST_Line_Options::for_browser( isset( $_POST['have_map'] ) ? sanitize_text_field( wp_unslash( $_POST['have_map'] ) ) : '' ) : array() ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
	}

	public static function ajax_save(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$no = ZEST_Edit_Token::check( $uid, (int) $row['id'], isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( '' !== $no ) {
			wp_send_json_error( array( 'code' => 'token', 'message' => $no ) );
		}
		list( $doc, $from ) = ZEST_Deposit_Check::doc_for( $row );
		$base    = isset( $_POST['base'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['base'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- hex only; nonce verified in ZEST_Access::load_owned() above
		$changes = isset( $_POST['changes'] ) ? json_decode( wp_unslash( $_POST['changes'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON, each value checked by apply(); nonce verified in ZEST_Access::load_owned() above
		if ( 'billing' === $from ) {
			self::save_in_billing( $row, $base, is_array( $changes ) ? $changes : array(), $uid );   // it answers a retry of the same save first, then asks whether the estimate moved
		}
		$lines = self::lines_from_doc( $doc );
		if ( ! hash_equals( self::base_hash( $lines, (string) ( $doc['notes'] ?? '' ) ), $base ) ) {
			wp_send_json_error( array( 'code' => 'changed', 'message' => __( 'The estimate changed since you opened it, so nothing was saved. Open it again.', 'zorderz' ) ) );
		}
		$rights  = self::rights( $doc, 'estimate', self::perms( $uid ), ZEST_Access::is_admin_tier( $uid ), ! ZEST_Billing_View::sees_prices( $uid ) );
		$words   = ZEST_Doc_Words::apply( $doc, ZEST_Doc_Words::from_post(), ! empty( $rights['text'] ) );
		if ( is_string( $words ) ) {
			wp_send_json_error( array( 'message' => $words ) );
		}
		if ( ! empty( $words['moved'] ) ) {
			wp_send_json_error( array( 'code' => 'changed', 'message' => __( 'The estimate changed since you opened it, so nothing was saved. Open it again.', 'zorderz' ) ) );
		}
		$changes = is_array( $changes ) ? $changes : array();
		$res     = ! $changes && $words['fields'] ? array( 'ok' => true, 'lines' => $lines, 'log' => array() ) : self::apply( $lines, $changes, $rights, class_exists( 'ZEST_Line_Options' ) ? ZEST_Line_Options::get() : null );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		$coded = ZEST_Code_Gate::of_lines( $res['lines'], $lines, $words['fields'], array( $doc['notes'] ?? '', $doc['po_number'] ?? '' ) );
		if ( '' !== $coded ) {
			wp_send_json_error( array( 'message' => $coded ) );
		}
		$res['log'] = array_merge( $res['log'], $words['log'] );
		$reason = self::clean_text( isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '', ZEST_Billing_View::MAX_REASON ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		wp_send_json_success( array( 'saved' => true ) + self::store_here( $row, $doc, $res, $words['fields'], $uid, $reason ) );
	}

	/**
	 * Changed lines (apply()) of an estimate this app itself holds, written to its row with an "Edited by" line in the notes.
	 * $fields: the reference and the notes when they changed too (ZEST_Doc_Words). $reason: why, for the history. The caller
	 * checked whose it is.
	 *
	 * @return array { summary, total, invoice: what became of the invoice that was made of it, where there is something to say }
	 */
	public static function store_here( array $row, array $doc, array $res, array $fields, int $uid, string $reason = '' ): array {
		$notes = self::edited_by( (string) ( $fields['notes'] ?? ( $doc['notes'] ?? '' ) ), class_exists( 'ZEST_Salesperson' ) && ! ZEST_Sheet::alone() ? ZEST_Salesperson::initials_of( $uid ) : '', function_exists( 'wp_date' ) ? (string) wp_date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y' ) ) : gmdate( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y' ) ) );
		if ( class_exists( 'ZEST_Warranty_Note' ) ) {
			$notes = ZEST_Warranty_Note::add( $notes, self::to_wire_lines( $res['lines'] ) );
		}
		$items = array();
		$mine  = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$old   = array_values( array_filter( is_array( $mine ) ? $mine : array(), 'is_array' ) );
		$at    = ZEST_Same_Lines::pairs( self::lines_from_doc( $doc ), $old, array( 'ZEST_Sizes', 'of_team' ) );
		foreach ( $res['lines'] as $i => $l ) {
			$item    = array( 'description' => (string) $l['name'], 'sub_description' => (string) $l['description'], 'quantity' => (float) $l['qty'], 'unit_price' => (float) $l['rate'] );
			$was     = $old[ $at[ $res['from'][ $i ] ?? ( isset( $res['from'] ) ? -1 : $i ) ] ?? -1 ] ?? array();
			$items[] = $item + array_filter( array_intersect_key( ZEST_Sizes::rest( $item, $was ), array_flip( ZEST_Sizes::TEAM ) ) );   // the team's part of a line: the editor does not show it, so it takes none off
		}
		$items = ZEST_Chat_Lines::by_hand( $items, is_array( $mine ) ? $mine : array() );
		global $wpdb;
		$data = array( 'items_json' => wp_json_encode( $items ), 'item_count' => count( $items ), 'notes' => $notes, 'updated_at' => current_time( 'mysql', true ), 'seal_hold' => (string) ( $row['seal_hold'] ?? '' ) );
		if ( isset( $fields['po_number'] ) ) {
			$data['reference'] = $fields['po_number'];
		}
		$data = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::row( $data, $row ) : $data;
		$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, $uid ), $data );
		$wpdb->update( ZEST_DB::estimates_table(), $data, array( 'id' => (int) $row['id'] ) );
		ZEST_Own_Lines::look( $row, $items );
		ZEST_Changes::keep( $row, (array) ( $res['log'] ?? array() ), $uid, $reason );
		if ( function_exists( 'zest_usage' ) ) {
			zest_usage( 'estimate_edited', (int) $row['id'] );
		}
		ZEST_Crm_Keep::queue( $row );
		$bill = class_exists( 'ZEST_Own_Invoice' ) ? ZEST_Own_Invoice::follow( (int) $row['id'] ) : '';   // one person's invoice says what its estimate says
		return ( '' !== $bill ? array( 'invoice' => $bill ) : array() ) + array( 'summary' => self::summary( $res['log'] ), 'total' => array_key_exists( 'tax_amount', $data ) ? ZEST_Doc_Renderer::row_total( $data + $row ) : self::total( $res['lines'] ) );
	}

	/**
	 * Save an estimate the billing system holds, as the document view does (the caller checked whose it is and the token).
	 * Ends the request.
	 */
	private static function save_in_billing( array $row, string $base, array $changes, int $uid ): void {
		$reason = self::clean_text( isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '', self::MAX_REASON ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ajax_save()
		$sizes  = isset( $_POST['sizes'] ) ? json_decode( wp_unslash( $_POST['sizes'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON, each value checked by ZEST_FB_Sizes::given(); nonce verified in ajax_save()
		$sizes  = is_array( $sizes ) ? $sizes : array();
		$words  = ZEST_Doc_Words::from_post();
		$batch  = isset( $_POST['batch'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['batch'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- hex only; nonce verified in ajax_save()
		if ( strlen( $batch ) < 16 ) {   // a page that names no batch: the same changes to the same copy are the same save
			$batch = substr( hash( 'sha256', wp_json_encode( array( $uid, $row['id'], $base, $changes, $reason, $sizes, $words ) ) ), 0, 48 );
		}
		list( $ok, $out ) = ZEST_Billing_View::save( 'estimate', (string) $row['billing_doc_id'], $base, $batch, $reason, $changes, $uid, $sizes, true, $words );
		if ( ! $ok ) {
			wp_send_json_error( empty( $out['moved'] ) ? array( 'message' => $out['message'] ) : array( 'code' => 'changed', 'message' => __( 'The estimate changed since you opened it, so nothing was saved. Open it again.', 'zorderz' ) ) );
		}
		wp_send_json_success( array( 'saved' => true, 'summary' => $out['summary'], 'sizes' => $out['sizes'], 'verify_note' => $out['verify_note'], 'total' => $out['doc']['totals']['total'] ?? null ) );
	}

	/* ------------------------------------------------------------ helpers */

	private static function row( int $i, string $type, string $field, string $before, string $after, ?float $ba = null, ?float $aa = null ): array {
		return array( 'line_no' => $i + 1, 'type' => $type, 'field' => $field, 'before' => $before, 'after' => $after, 'before_amount' => $ba, 'after_amount' => $aa );
	}

	private static function fail( string $why ): array {
		return array( 'ok' => false, 'error' => $why );
	}

	private static function line_label( array $l ): string {
		$s = trim( (string) $l['name'] );
		return mb_strlen( $s, 'UTF-8' ) > 80 ? mb_substr( $s, 0, 77, 'UTF-8' ) . '...' : $s;
	}

	private static function line_amount( array $l ): float {
		return self::amount( (float) $l['qty'], (float) $l['rate'] );
	}

	/** Quantity x price, rounded as the currency is paid. */
	private static function amount( float $qty, float $rate ): float {
		return class_exists( 'ZEST_Doc_Renderer' ) ? ZEST_Doc_Renderer::line_amount( $rate, $qty ) : round( $qty * $rate, 2 );
	}

	/** Typed text as typed: line endings unified, control characters out, ends trimmed (length is the caller's check). */
	public static function clean_text( string $s, int $max = 0 ): string {
		$s = str_replace( array( "\r\n", "\r" ), "\n", $s );
		$s = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s ) );
		if ( $max > 0 && mb_strlen( $s, 'UTF-8' ) > $max ) {
			$s = mb_substr( $s, 0, $max, 'UTF-8' );
		}
		return $s;
	}

	private static function nl( string $s ): string {
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $s ) );
	}

	private static function num( $v ): float {
		return is_numeric( $v ) ? (float) $v : 0.0;
	}

	/**
	 * A figure somebody typed, null when it is not one: a price to two places, a quantity to four, for an eighth or a third of
	 * something is one. It is read in the business's own number format
	 * ("1.234,50" where that is 1234.50): never two ways, then null. A comma of a business that writes a decimal point only
	 * ever stands between thousands ("1,234", "12,34,567"): "1234,50" is refused, never read as 123,450. $price false: a
	 * quantity, which has no thousands mark where the business writes a decimal comma. Cents that the currency does not have
	 * are no price.
	 */
	public static function parse_num( $v, bool $price = true ): ?float {
		$to = $price ? 2 : 4;
		if ( is_int( $v ) || is_float( $v ) ) {
			return round( (float) $v, $to );
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'read_number' ) ) {
			$v = ZDZ_Business_Profile::read_number( $v, $to, $price );
			if ( null === $v ) {
				return null;
			}
		}
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '';
		$s    = trim( str_replace( array_filter( array( $sign, '$' ), 'strlen' ), '', (string) $v ) );
		if ( ! preg_match( '/^-?(?:\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(\.\d{1,' . $to . '})?\z/', $s ) ) {
			return null;
		}
		$n = round( (float) str_replace( ',', '', $s ), $to );
		return $price && class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'round_money' ) && ZDZ_Business_Profile::round_money( $n ) !== $n ? null : $n;
	}

	/** The highest price of one line: MAX_RATE dollars, and what that is, to a power of ten, in a currency of smaller units. */
	private static function max_rate(): int {
		return self::MAX_RATE * ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money_scale' ) ? (int) ZDZ_Business_Profile::money_scale() : 1 );
	}

	/** After a refusal of a figure that could not be read: how this business writes one. '' for one that writes "1,234.56", unless a comma was typed. */
	private static function type_it_like( ?float $read, bool $price, $typed = '' ): string {
		return null === $read && class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'type_it_like' )
			? ZDZ_Business_Profile::type_it_like( $price, is_string( $typed ) && false !== strpos( $typed, ',' ) ) : '';
	}

	/** A number with no trailing zeros ("1", "2.5", "1750"). */
	public static function fmt( $v ): string {
		$s = number_format( (float) $v, 4, '.', '' );
		return rtrim( rtrim( $s, '0' ), '.' ) ?: '0';
	}

	/** An amount in the business's money. */
	public static function money( $v ): string {
		$v = (float) $v;
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( $v ) : ( $v < 0 ? '-$' : '$' ) . number_format( abs( $v ), 2 );
	}
}
