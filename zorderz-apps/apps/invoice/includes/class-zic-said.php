<?php
/**
 * ZIC_Said: what a press of a button on the Invoices pages has to say, kept until somebody has read it.
 *
 * A press ends on another page, and that page says what came of it. Each press keeps its own row (user meta), so two at the
 * same moment cannot write over each other, and only a random key stands in the address, since the lines can name a customer.
 * The page a press leads to says it once, and draws the form that came back. Where nobody saw that page (gone on too soon,
 * or the tab closed), the next Invoices page says it, each line with the time of the press: "Open invoice 1001 and check it
 * now" is never lost.
 *
 * A row: key; at (when); once (the form that was sent); told (0 not yet, 1 by another page, 2 by its own); drawn (did its
 * form come back); lines [ type, text, url, at ]; form (what was typed, or null).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Said {

	const META = 'zic_said';

	/** A row that was said stays this long: for its own page in another window, a second press of the same form, and the form to come back. */
	const AFTER_S = 600;

	/** One that nobody read is given up after this. */
	const UNREAD_S = 345600;

	/** A form sent once more within this time is the same press. */
	const TWICE_S = 60;

	private static $lines = array();
	private static $form  = null;

	/** @param string $type success | info | warning | error */
	public static function say( string $type, string $text, string $url = '' ): void {
		self::$lines[] = array( 'type' => $type, 'text' => $text, 'url' => $url );
	}

	/** A line of an earlier press of the same form, with its time. */
	public static function say_again( array $line ): void {
		self::$lines[] = $line;
	}

	/** The form comes back to the person, with these values. */
	public static function form( array $values ): void {
		self::$form = $values;
	}

	/** To the page that says it, and end. $once: the form that was sent. */
	public static function show( string $page, string $once = '' ): void {
		self::go( $page, self::keep( $once ) );
	}

	/** What was said so far, as a row of this person; its key. */
	public static function keep( string $once = '' ): string {
		$key = wp_generate_password( 20, false, false );
		add_user_meta( get_current_user_id(), self::META, wp_slash( wp_json_encode( array(
			'key'   => $key,
			'at'    => time(),
			'once'  => $once,
			'told'  => 0,
			'drawn' => false,
			'lines' => self::$lines,
			'form'  => self::$form,
		) ) ) );
		self::$lines = array();
		self::$form  = null;
		return $key;
	}

	public static function go( string $page, string $key ): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page . '&zic_said=' . $key ) );
		exit;
	}

	/**
	 * A form that was sent once more as it was, within a minute: the key of a page that says all of what came of it, and that
	 * it was sent more than once. '' when there is no such row. The row gets a new key, since the page under the old one may
	 * be marking it as said at this moment (hence three tries, too).
	 */
	public static function twice( string $once ): string {
		$line = array( 'type' => 'info', 'text' => __( 'That form was sent more than once, and nothing was made twice.', 'zorderz' ), 'url' => '' );
		for ( $i = 0; $i < 3; $i++ ) {
			$rows = self::of_form( $once );
			$row  = end( $rows );   // the newest
			if ( ! $row || time() - $row['at'] >= self::TWICE_S ) {
				return '';
			}
			$key   = wp_generate_password( 20, false, false );
			$lines = in_array( $line, $row['lines'], true ) ? $row['lines'] : array_merge( $row['lines'], array( $line ) );
			if ( self::told( (string) key( $rows ), array( 'key' => $key, 'lines' => $lines ) + $row, 0, false ) ) {
				return $key;
			}
		}
		return '';
	}

	/** The rows of the presses of one form: as stored => as an array. */
	public static function of_form( string $once ): array {
		return array_filter( self::rows(), static function ( $r ) use ( $once ) { return $once === $r['once']; } );
	}

	public static function forget( string $raw ): void {
		delete_user_meta( get_current_user_id(), self::META, wp_slash( $raw ) );
	}

	/** The rows of this person, as another request may have left them just now. */
	private static function rows(): array {
		$out = array();
		wp_cache_delete( get_current_user_id(), 'user_meta' );
		foreach ( array_filter( (array) get_user_meta( get_current_user_id(), self::META ), 'is_string' ) as $raw ) {
			if ( '' !== $raw ) {
				$row         = json_decode( $raw, true );
				$out[ $raw ] = ( is_array( $row ) && is_array( $row['lines'] ?? null ) ? $row : array( 'told' => 2 ) ) + array( 'key' => '', 'at' => 0, 'once' => '', 'told' => 0, 'drawn' => false, 'lines' => array(), 'form' => null );
			}
		}
		return $out;
	}

	/** Mark a row as said. False when another request has just changed it. */
	private static function told( string $raw, array $row, int $told, bool $drawn ): bool {
		return (bool) update_user_meta( get_current_user_id(), self::META, wp_slash( wp_json_encode( array( 'told' => $told, 'drawn' => $drawn ) + $row ) ), $raw ); // WordPress takes the value slashed and the one to find as it is
	}

	/**
	 * What this page says: first what other presses had to say and no page has said yet, then what the press that led here
	 * says ($key, from the address).
	 *
	 * @param bool $new New Invoice, which draws a form as well. On the page of a press it is that press's own, refused, or
	 *                  an empty one; opened from the menu it is the last one that was refused and has not come back yet.
	 * @return array lines, form
	 */
	public static function read( string $key, bool $new = false ): array {
		$rows = self::rows();
		$own  = '' === $key ? array() : array_filter( $rows, static function ( $r ) use ( $key ) { return $key === $r['key'] && $r['told'] < 2; } );
		$form = key( $own );   // the row whose form is drawn
		$more = array();
		foreach ( array_diff_key( $rows, $own ) as $raw => $row ) {
			$raw  = (string) $raw;
			$age  = time() - (int) $row['at'];
			$back = $new && ! $own && $row['form'] && ! $row['drawn'] && $age < self::AFTER_S;
			if ( $age >= ( $row['told'] ? self::AFTER_S : self::UNREAD_S ) ) {
				self::forget( $raw );
			} elseif ( ! $row['told'] || $back ) {
				$more[ $raw ] = $row;
			}
			if ( $back ) {
				$form = $raw;
			}
		}
		$out  = array();
		$when = static function ( $at ) {
			$f = 'M j, g:i a';
			/* translators: %s: a day and a time */
			return sprintf( __( 'Pressed %s:', 'zorderz' ), wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( $f ) : $f, (int) $at ) ) . ' ';
		};
		foreach ( $more as $raw => $row ) {
			$raw = (string) $raw;
			foreach ( $row['lines'] as $n ) {
				if ( ! $row['told'] || ! isset( $n['at'] ) ) {   // 'at': of an earlier press of this form; not once more when only its form comes back
					$out[] = array( 'text' => $when( $n['at'] ?? $row['at'] ) . $n['text'] ) + $n;
				}
			}
			if ( $row['form'] && $raw !== $form && $out ) {
				$out[ count( $out ) - 1 ]['text'] .= ' ' . ( time() - (int) $row['at'] >= self::AFTER_S
					? __( 'Its form has to be filled in again.', 'zorderz' )
					: ( $new ? __( 'Its form comes back when you open New Invoice again.', 'zorderz' ) : __( 'Its form comes back when you open New Invoice.', 'zorderz' ) ) );
			}
			self::told( $raw, $row, 1, $raw === $form );
		}
		foreach ( $own as $raw => $row ) {
			foreach ( $row['lines'] as $n ) {
				$out[] = array( 'text' => ( isset( $n['at'] ) ? $when( $n['at'] ) : '' ) . $n['text'] ) + $n;
			}
			self::told( (string) $raw, $row, 2, true );
		}
		return array( 'lines' => $out, 'form' => (array) ( null === $form ? array() : ( $rows[ $form ]['form'] ?? array() ) ) );
	}

	/** Those lines, as WordPress' notices. */
	public static function notices( array $lines ): void {
		foreach ( $lines as $n ) {
			$type = in_array( $n['type'] ?? '', array( 'success', 'info', 'warning', 'error' ), true ) ? $n['type'] : 'info';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( (string) $n['text'] );
			if ( ! empty( $n['url'] ) ) {
				echo ' <a href="' . esc_url( $n['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $n['url'] ) . '</a>';
			}
			echo '</p></div>';
		}
	}
}
