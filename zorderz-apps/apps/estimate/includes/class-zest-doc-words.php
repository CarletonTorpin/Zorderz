<?php
/**
 * ZEST_Doc_Words - the reference and the notes of an estimate or an invoice, as a person reads and changes them.
 *
 *   shown( doc, may )          { reference, notes, may }: gate codes cut, and without the payment schedule that the app writes
 *                              into the notes itself (ZEST_Terms_Note), which nobody types over
 *   from_post()                what the screen sent: { reference: { to, was }, notes: { to, was } }, only the ones changed.
 *                              was: the words as the person saw them
 *   apply( doc, sent, may )    { fields: { po_number?, notes? }, log } to write, or a sentence that refuses, or
 *                              { moved: true } when the words on the document are not those the person saw
 *
 * It is a save like one of the lines and goes with it (ZEST_Billing_View::save_locked(), ZEST_Line_Edits): the history first,
 * the same lock, the same answer to a retry. Who may change the wording may change these.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Doc_Words {

	const MAX_REFERENCE = 100;
	const MAX_NOTES     = 8000;

	private static function cut( string $s ): string {
		return class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $s ) : $s;
	}

	private static function plain( string $s ): string {
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $s ) );
	}

	/** The words of $doc as a person sees them. */
	private static function seen( array $doc ): array {
		$notes = (string) ( $doc['notes'] ?? '' );
		return array(
			'reference' => self::plain( self::cut( (string) ( $doc['po_number'] ?? '' ) ) ),
			'notes'     => self::plain( self::cut( class_exists( 'ZEST_Terms_Note' ) ? ZEST_Terms_Note::take_out( $notes ) : $notes ) ),
		);
	}

	public static function shown( array $doc, bool $may ): array {
		return self::seen( $doc ) + array( 'may' => $may, 'max_reference' => self::MAX_REFERENCE );
	}

	public static function from_post(): array {
		$v   = isset( $_POST['words'] ) ? json_decode( wp_unslash( $_POST['words'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON, each value checked below and by apply(); every caller verified the nonce
		$out = array();
		foreach ( array( 'reference', 'notes' ) as $k ) {
			if ( is_array( $v[ $k ] ?? null ) && is_string( $v[ $k ]['to'] ?? null ) && is_string( $v[ $k ]['was'] ?? null ) ) {
				$out[ $k ] = array( 'to' => $v[ $k ]['to'], 'was' => $v[ $k ]['was'] );
			}
		}
		return $out;
	}

	/** @return array|string */
	public static function apply( array $doc, array $sent, bool $may ) {
		$out  = array( 'fields' => array(), 'log' => array() );
		$sent = array_intersect_key( $sent, array( 'reference' => 1, 'notes' => 1 ) );
		if ( ! $sent ) {
			return $out;
		}
		if ( ! $may ) {
			return __( 'You cannot change the wording of this document.', 'zorderz' );
		}
		$now = self::seen( $doc );
		foreach ( $sent as $k => $v ) {
			if ( self::plain( (string) $v['was'] ) !== $now[ $k ] ) {
				return array( 'moved' => true );
			}
			$to = ZEST_Line_Edits::clean_text( (string) $v['to'] );
			if ( 'reference' === $k ) {
				$to = trim( (string) preg_replace( '/\s+/u', ' ', $to ) );
			}
			$max = 'reference' === $k ? self::MAX_REFERENCE : self::MAX_NOTES;
			if ( mb_strlen( $to, 'UTF-8' ) > $max && mb_strlen( $to, 'UTF-8' ) > mb_strlen( $now[ $k ], 'UTF-8' ) ) {
				/* translators: %d: most characters */
				return 'reference' === $k ? sprintf( __( 'The reference is too long (%d characters at most).', 'zorderz' ), $max ) : sprintf( __( 'The notes are too long (%d characters at most).', 'zorderz' ), $max );
			}
			if ( $to === $now[ $k ] ) {
				continue;
			}
			if ( 'reference' === $k ) {
				$out['fields']['po_number'] = $to;
			} else {
				$was   = (string) ( $doc['notes'] ?? '' );
				$block = class_exists( 'ZEST_Terms_Note' ) ? ZEST_Terms_Note::block_text( $was ) : '';
				$new   = '' !== $block ? ZEST_Terms_Note::put( $to, $block ) : $to;
				if ( '' !== $block && ! ZEST_Terms_Note::has_block( $new ) ) {
					return __( 'The notes hold a payment schedule that the app writes itself. Leave its heading out of what you type.', 'zorderz' );
				}
				$out['fields']['notes'] = $new;
			}
			$out['log'][] = array( 'line_no' => 0, 'type' => 'words', 'field' => $k, 'before' => $now[ $k ], 'after' => $to, 'before_amount' => null, 'after_amount' => null );
		}
		return $out;
	}

	/** One change of these in words, for the history and the review. */
	public static function said( array $r ): string {
		if ( 'terms' === (string) $r['field'] ) {
			return '' === trim( (string) $r['after'] ) ? __( 'Terms taken off', 'zorderz' ) : __( 'Terms changed', 'zorderz' );
		}
		if ( 'reference' !== (string) $r['field'] ) {
			return '' === trim( (string) $r['after'] ) ? __( 'Notes taken off', 'zorderz' ) : __( 'Notes changed', 'zorderz' );
		}
		if ( '' === trim( (string) $r['before'] ) ) {
			/* translators: %s: the new reference */
			return sprintf( __( 'Reference "%s" added', 'zorderz' ), $r['after'] );
		}
		/* translators: 1: the reference before, 2: the reference after */
		return '' === trim( (string) $r['after'] ) ? sprintf( __( 'Reference "%s" taken off', 'zorderz' ), $r['before'] ) : sprintf( __( 'Reference "%1$s" to "%2$s"', 'zorderz' ), $r['before'], $r['after'] );
	}
}
