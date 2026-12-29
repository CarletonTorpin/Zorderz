<?php
/**
 * ZEST_Lost_Answer - a change went to the billing system, and no answer came back.
 *
 * It may be there, or on its way, or never have arrived: nobody can tell from silence. ZEST_Billing_Doc::put() reads the
 * document again at once, and when it says what was sent, the change is made. When that cannot be read either, or does not
 * have it (yet), the person is told so, and what was sent is remembered here for two days, as fingerprints and never as words:
 *
 *   note()     what was sent, what stood there before, and the wish it came from
 *   is_this()  is this very wish there already? Then a second press writes nothing and is answered as made
 *   settle()   before anything else is written, or once somebody opens the document: is the change there after all? This
 *              app's copy follows then, and whoever asks for the next change is told first, so that nothing is put on twice
 *   forget()   a later change was written on what the person saw
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Lost_Answer {

	const OPT    = 'zest_lost_answers';
	const KEEP_S = 172800;
	const MOST   = 50;

	/** The fields of a document that a change of the lines or the words can write. */
	const FIELDS = array( 'lines', 'notes', 'terms', 'po_number' );

	/** Which wish this is: the same lines, words, and copy it was worked out on. */
	public static function wish( ...$parts ): string {
		return hash( 'sha256', (string) wp_json_encode( $parts ) );
	}

	/**
	 * These $fields of a document as fingerprints: what its reader reads, not how the billing system writes a number or a space.
	 * lines: one for each line; any other field: one.
	 */
	private static function prints( array $doc, array $fields ): array {
		$text = static function ( $s ): string {
			return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( is_scalar( $s ) ? (string) $s : '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		};
		$sign = static function ( $v ): string { return substr( hash( 'sha256', (string) wp_json_encode( $v ) ), 0, 24 ); };
		$out  = array();
		foreach ( $fields as $f ) {
			if ( 'lines' !== $f ) {
				$out[ $f ] = $sign( $text( $doc[ $f ] ?? '' ) );
				continue;
			}
			$out[ $f ] = array();
			foreach ( ZEST_Line_Edits::lines_from_doc( $doc ) as $l ) {
				$line = array( $text( $l['name'] ), $text( $l['description'] ), ZEST_Line_Edits::fmt( $l['qty'] ), ZEST_Line_Edits::fmt( $l['rate'] ) );
				foreach ( array( 1, 2 ) as $k ) {
					$line[] = (float) ( $l['keep'][ 'taxAmount' . $k ] ?? 0 ) > 0 ? $text( $l['keep'][ 'taxName' . $k ] ?? '' ) . ' ' . (float) $l['keep'][ 'taxAmount' . $k ] : '';
				}
				$out[ $f ][] = $sign( $line );
			}
		}
		return $out;
	}

	/** Does the document say what was sent? */
	public static function is_there( array $sent, array $doc ): bool {
		$fields = array_values( array_intersect( self::FIELDS, array_keys( $sent ) ) );
		return $fields && self::prints( $sent, $fields ) === self::prints( $doc, $fields );
	}

	/**
	 * Is the change $r in this document: 'there', 'not', or '' when nobody can tell? Somebody may have changed other lines since,
	 * so what counts is what the change itself did: the lines it put on are there, and those it took off are gone.
	 */
	private static function found( array $r, array $doc ): string {
		$now = self::prints( $doc, (array) $r['fields'] );
		if ( $now === $r['sent'] ) {
			return 'there';
		}
		if ( $now === $r['was'] ) {
			return 'not';
		}
		$n    = array( array_count_values( $r['was']['lines'] ?? array() ), array_count_values( $r['sent']['lines'] ?? array() ), array_count_values( $now['lines'] ?? array() ) );
		$here = array();   // for each thing it did: is it so now?
		foreach ( $n[0] + $n[1] as $line => $x ) {
			$did = ( $n[1][ $line ] ?? 0 ) <=> ( $n[0][ $line ] ?? 0 );
			if ( 0 !== $did ) {
				$is     = $n[2][ $line ] ?? 0;
				$here[] = $did > 0 ? $is >= $n[1][ $line ] : $is <= ( $n[1][ $line ] ?? 0 );
			}
		}
		if ( ! $here ) {   // it changed words beside the lines, or their order
			foreach ( $r['fields'] as $f ) {
				if ( $r['sent'][ $f ] !== $r['was'][ $f ] ) {
					$here[] = $now[ $f ] === $r['sent'][ $f ];
				}
			}
		}
		return in_array( false, $here, true ) ? ( in_array( true, $here, true ) ? '' : 'not' ) : 'there';
	}

	/** What is remembered, less what is too old. */
	private static function all(): array {
		$all = get_option( self::OPT, array() );
		return array_filter( is_array( $all ) ? $all : array(), static function ( $r ) { return is_array( $r ) && is_array( $r['sent'] ?? null ) && (int) ( $r['at'] ?? 0 ) > time() - self::KEEP_S; } );
	}

	/**
	 * No answer came to this change, and the document did not have it when it was looked at, or could not be read.
	 *
	 * @param array  $sent  the fields that were sent
	 * @param array  $was   the document as it stood before
	 * @param string $batch the save's own name in the history, where it has one
	 */
	public static function note( string $kind, string $id, string $wish, array $sent, array $was, string $batch = '' ): void {
		$fields = array_values( array_intersect( self::FIELDS, array_keys( $sent ) ) );
		$all    = self::all();
		unset( $all[ $kind . '|' . $id ] );
		$all[ $kind . '|' . $id ] = array( 'at' => time(), 'wish' => $wish, 'fields' => $fields, 'sent' => self::prints( $sent, $fields ), 'was' => self::prints( $was, $fields ), 'batch' => $batch );
		update_option( self::OPT, array_slice( $all, -self::MOST, null, true ), false );
	}

	public static function forget( string $kind, string $id ): void {
		$all = self::all();
		if ( isset( $all[ $kind . '|' . $id ] ) ) {
			unset( $all[ $kind . '|' . $id ] );
			update_option( self::OPT, $all, false );
		}
	}

	/** The name in the history of the change to this document that got no answer; '' for none. */
	public static function batch( string $kind, string $id ): string {
		return (string) ( self::all()[ $kind . '|' . $id ]['batch'] ?? '' );
	}

	/** Is what this wish sent in the document now, though no answer said so? Then the fields it wrote; else null. */
	public static function is_this( string $kind, string $id, array $doc, string $wish ): ?array {
		$r = self::all()[ $kind . '|' . $id ] ?? null;
		return null !== $r && hash_equals( (string) $r['wish'], $wish ) && 'there' === self::found( $r, $doc ) ? (array) $r['fields'] : null;
	}

	/**
	 * The document as it is now, against a change that got no answer: '' when there was none, or when it is not there so far. Else
	 * it is looked for no more, this app's copy of an estimate follows the document, and what comes back is told: to whoever
	 * wants to change it next, or, with $opens, to whoever opens it.
	 */
	public static function settle( string $kind, array $doc, int $uid, bool $opens = false ): string {
		$id = (string) ( $doc['id'] ?? ( $doc[ $kind . 'id' ] ?? '' ) );
		$r  = '' !== $id ? ( self::all()[ $kind . '|' . $id ] ?? null ) : null;
		$is = null !== $r ? self::found( $r, $doc ) : 'not';
		if ( 'not' === $is ) {
			return '';
		}
		self::forget( $kind, $id );
		ZEST_Billing_View::landed( $kind, $doc, $uid, 'there' === $is ? (string) $r['batch'] : '', (array) $r['fields'] );
		if ( $opens ) {
			return 'there' === $is ? __( 'The billing system gave no answer to the last change, and it is there after all.', 'zorderz' )
				: __( 'The billing system gave no answer to the last change, and the same lines were changed there since. Look whether they are right.', 'zorderz' );
		}
		return 'there' === $is ? __( 'The last change is there after all, so nothing was changed again. Look at the lines, then ask for what is still missing.', 'zorderz' )
			: __( 'The billing system gave no answer to the last change, and the same lines were changed there since. Look at them, then ask again.', 'zorderz' );
	}
}
