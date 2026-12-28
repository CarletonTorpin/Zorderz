<?php
/**
 * ZJOB_Stage_Rules — how this business wants its Projects sorted and closed, as settings (option zjob_stage_rules).
 *
 *   quote_days      a quote with nothing happening this long moves from Open quotes to Older
 *   sold_days       sold work with no job, no visit and nothing happening this long moves to Older
 *   finished_days   finished work stays under Finished lately this long
 *   finished_word   what finished work is called ("Installed", "Fitted", "Delivered"); '' = Core's word
 *   close_reasons   why a Project is closed out: [ { label, means } ], means one of
 *                     finished    the work was done (the day is asked where none is known)
 *                     cancelled   it will not be done
 *                     test        it was never real
 *                   none = Core's four
 *
 * Set under Settings, Zorderz Jobs, or by an Identity Pack: flows.yml `projects` (ZJOB_Pack). A part nobody set has its
 * default. A reason is kept on the Project by its key, "<means>_<words of the label>", so what it means stays known when
 * the business later takes it off the list.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Stage_Rules {

	const OPTION = 'zjob_stage_rules';
	const FIELD  = 'zjob_stage_form';

	/** name => [ default, fewest, most ] */
	const NUMBERS = array(
		'quote_days'    => array( 60, 1, 3650 ),
		'sold_days'     => array( 60, 1, 3650 ),
		'finished_days' => array( 30, 1, 3650 ),
	);

	const MEANS       = array( 'finished', 'cancelled', 'test' );
	const MAX_REASONS = 12;
	const WORD_MAX    = 40;
	const LABEL_MAX   = 60;

	/** @var array|null this request's settings */
	private static $memo = null;

	public static function flush_memo(): void {
		self::$memo = null;
	}

	private static function cut( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n ) : substr( $s, 0, $n );
	}

	/** One line of plain text, at most $max characters. PURE but for the tag stripper. */
	private static function text( $v, int $max ): string {
		return is_scalar( $v ) && ! is_bool( $v ) ? self::cut( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $v ) ) ), $max ) : '';
	}

	/** The key a reason is kept under. PURE. */
	public static function key_of( string $means, string $label ): string {
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $label ) ), '_' );
		return $means . '_' . substr( '' !== $slug ? $slug : 'r' . substr( md5( $label ), 0, 8 ), 0, 28 );
	}

	/** What a kept reason means: finished | cancelled | test, '' for none. PURE. */
	public static function means( string $key ): string {
		$m = (string) strtok( $key, '_' );
		return '' === $key ? '' : ( in_array( $m, self::MEANS, true ) ? $m : 'cancelled' );
	}

	/** The parts of $raw that can be used; $refused names the others (part => why). */
	public static function clean( $raw, array &$refused = array() ): array {
		$refused = array();
		$out     = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			if ( isset( self::NUMBERS[ $k ] ) ) {
				list( , $low, $high ) = self::NUMBERS[ $k ];
				if ( is_scalar( $v ) && 1 === preg_match( '/\A\d{1,4}\z/', trim( (string) $v ) ) && (int) $v >= $low && (int) $v <= $high ) {
					$out[ $k ] = (int) $v;
				} else {
					/* translators: 1: the smallest number, 2: the largest */
					$refused[ $k ] = sprintf( __( 'a whole number from %1$d to %2$d', 'zorderz' ), $low, $high );
				}
			} elseif ( 'finished_word' === $k ) {
				$out[ $k ] = self::text( $v, self::WORD_MAX );
			} elseif ( 'close_reasons' === $k ) {
				$out[ $k ] = array();
				foreach ( is_array( $v ) ? array_values( $v ) : array() as $i => $r ) {
					$label = self::text( is_array( $r ) ? ( $r['label'] ?? '' ) : '', self::LABEL_MAX );
					$means = is_array( $r ) && is_string( $r['means'] ?? null ) ? $r['means'] : '';
					if ( '' === $label || ! in_array( $means, self::MEANS, true ) ) {
						$refused[ 'close_reasons.' . $i ] = __( 'a reason needs a label, and means: finished, cancelled or test', 'zorderz' );
					} elseif ( count( $out[ $k ] ) < self::MAX_REASONS ) {
						$out[ $k ][] = array( 'label' => $label, 'means' => $means );
					}
				}
			} else {
				$refused[ $k ] = __( 'not a rule Projects knows', 'zorderz' );
			}
		}
		return $out;
	}

	private static function all(): array {
		if ( null === self::$memo ) {
			$raw        = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
			self::$memo = self::clean( $raw );
		}
		return self::$memo;
	}

	/** The three numbers: the business's, else the defaults. @return array{quote_days:int,sold_days:int,finished_days:int} */
	public static function days(): array {
		return array_intersect_key( self::all(), self::NUMBERS ) + array_map( static function ( $n ) {
			return $n[0];
		}, self::NUMBERS );
	}

	/* ── the words ───────────────────────────────────────────────────────────────────────────────────────── */

	/** Does the business have a word of its own for the visit that does the work, and none here for work that is done? */
	private static function other_work(): bool {
		return class_exists( 'ZSCH_Visits' ) && method_exists( 'ZSCH_Visits', 'has_own_label' ) && ZSCH_Visits::has_own_label( ZSCH_Visits::INSTALL );
	}

	/** What finished work is called. Core says "Installed", as its visit is an "Install"; where that visit has another name, "Finished". */
	public static function finished_word(): string {
		$own = (string) ( self::all()['finished_word'] ?? '' );
		return '' !== $own ? $own : ( self::other_work() ? __( 'Finished', 'zorderz' ) : __( 'Installed', 'zorderz' ) );
	}

	/** The button that says it is. */
	public static function mark_words(): string {
		if ( '' === (string) ( self::all()['finished_word'] ?? '' ) ) {
			return self::other_work() ? __( 'Mark finished', 'zorderz' ) : __( 'Mark installed', 'zorderz' );
		}
		/* translators: %s: what the business calls finished work, such as "Fitted" */
		return sprintf( __( 'Mark as %s', 'zorderz' ), self::lower( self::finished_word() ) );
	}

	/** A word as it stands inside a sentence. */
	public static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
	}

	/** Why a Project may be closed out: key => { label, means }, in the order they are offered. */
	public static function reasons(): array {
		$own = (array) ( self::all()['close_reasons'] ?? array() );
		if ( ! $own ) {
			$word = self::finished_word();
			return array(
				/* translators: %s: what finished work is called, such as "Installed" */
				'finished_receipt'    => array( 'label' => sprintf( __( '%s, receipt', 'zorderz' ), $word ), 'means' => 'finished' ),
				/* translators: %s: what finished work is called, such as "Installed" */
				'finished_no_receipt' => array( 'label' => sprintf( __( '%s, no receipt', 'zorderz' ), $word ), 'means' => 'finished' ),
				'cancelled'           => array( 'label' => __( 'Cancelled', 'zorderz' ), 'means' => 'cancelled' ),
				'test'                => array( 'label' => __( 'A test', 'zorderz' ), 'means' => 'test' ),
			);
		}
		$out = array();
		foreach ( $own as $r ) {
			$out[ self::key_of( $r['means'], $r['label'] ) ] = $r;
		}
		return $out;
	}

	/** The words of a kept reason, also one that is no longer on the list. */
	public static function reason_label( string $key ): string {
		$all = self::reasons();
		if ( isset( $all[ $key ] ) ) {
			return $all[ $key ]['label'];
		}
		$rest = trim( str_replace( '_', ' ', (string) preg_replace( '/\A[a-z]+_?/', '', $key ) ) );
		return '' !== $rest ? ucfirst( $rest ) : ( 'finished' === self::means( $key ) ? self::finished_word() : ( 'test' === self::means( $key ) ? __( 'A test', 'zorderz' ) : __( 'Cancelled', 'zorderz' ) ) );
	}

	/* ── the settings form ───────────────────────────────────────────────────────────────────────────────── */

	/** "finished = Installed, receipt" lines as a list of reasons, and back. PURE but for the tag stripper. */
	public static function reasons_from_lines( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$p = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $p ) && in_array( strtolower( $p[0] ), self::MEANS, true ) && '' !== $p[1] ) {
				$out[] = array( 'label' => $p[1], 'means' => strtolower( $p[0] ) );
			}
		}
		return $out;
	}

	public static function lines_of( array $reasons ): string {
		return implode( "\n", array_map( static function ( $r ) {
			return $r['means'] . ' = ' . $r['label'];
		}, $reasons ) );
	}

	/** Save the form's part of the settings page. The caller has checked the capability and the nonce. */
	public static function save( array $in ): void {
		$raw = array( 'finished_word' => $in['finished_word'] ?? '', 'close_reasons' => self::reasons_from_lines( (string) ( $in['close_reasons'] ?? '' ) ) );
		foreach ( array_keys( self::NUMBERS ) as $k ) {
			$raw[ $k ] = $in[ $k ] ?? '';
		}
		$keep  = self::clean( $raw );
		$lines = array_filter( array_map( 'trim', preg_split( '/\R/', (string) ( $in['close_reasons'] ?? '' ) ) ) );
		if ( count( $lines ) > count( $raw['close_reasons'] ) && function_exists( 'add_settings_error' ) ) {
			$left = array_filter( $lines, static function ( $l ) { return ! self::reasons_from_lines( $l ); } );
			/* translators: %s: the lines that were left out */
			add_settings_error( 'zjob', 'zjob_close_reasons', sprintf( __( 'Reasons to close a Project: "%s" was left out. A line begins with finished, cancelled, or test, then an equals sign and the reason.', 'zorderz' ), implode( '", "', array_slice( $left, 0, 5 ) ) ) );
		}
		foreach ( self::NUMBERS as $k => $n ) {
			if ( ( $keep[ $k ] ?? null ) === $n[0] ) {
				unset( $keep[ $k ] ); // the default needs no setting
			}
		}
		update_option( self::OPTION, array_filter( $keep ), false );
		self::flush_memo();
	}

	/** The form's rows (inside the settings page's own form and table). */
	public static function rows(): void {
		$n     = self::FIELD;
		$days  = self::days();
		$own   = (array) ( self::all()['close_reasons'] ?? array() );
		$words = array(
			'quote_days'    => array( __( 'An open quote moves to Older after this many days', 'zorderz' ), __( 'Counted from the last thing that happened on it.', 'zorderz' ) ),
			'sold_days'     => array( __( 'Sold work with no job and no visit moves to Older after this many days', 'zorderz' ), __( 'Work with a job still to do, or a visit on the calendar, never does.', 'zorderz' ) ),
			'finished_days' => array( __( 'Finished work stays under Finished lately this many days', 'zorderz' ), '' ),
		);
		ZJOB_Admin::heading( 'zjob-list' );
		foreach ( $words as $k => $w ) :
			?>
		<tr>
			<th scope="row"><label for="zjob-stage-<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $w[0] ); ?></label></th>
			<td><input id="zjob-stage-<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( $n ); ?>[<?php echo esc_attr( $k ); ?>]" type="number" class="small-text" min="<?php echo (int) self::NUMBERS[ $k ][1]; ?>" max="<?php echo (int) self::NUMBERS[ $k ][2]; ?>" value="<?php echo (int) $days[ $k ]; ?>">
				<?php if ( '' !== $w[1] ) : ?><p class="description"><?php echo esc_html( $w[1] ); ?></p><?php endif; ?></td>
		</tr>
		<?php endforeach; ?>
		<tr>
			<th scope="row"><label for="zjob-stage-word"><?php esc_html_e( 'What finished work is called', 'zorderz' ); ?></label></th>
			<td><input id="zjob-stage-word" name="<?php echo esc_attr( $n ); ?>[finished_word]" type="text" class="regular-text" maxlength="<?php echo (int) self::WORD_MAX; ?>" value="<?php echo esc_attr( (string) ( self::all()['finished_word'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( self::finished_word() ); ?>">
				<p class="description"><?php esc_html_e( 'One word, such as "Installed", "Fitted" or "Delivered". It stands on a project\'s card, its progress bar, and the button that marks it.', 'zorderz' ); ?></p></td>
		</tr>
		<tr>
			<th scope="row"><label for="zjob-stage-reasons"><?php esc_html_e( 'Why a project is closed out', 'zorderz' ); ?></label></th>
			<td><textarea id="zjob-stage-reasons" name="<?php echo esc_attr( $n ); ?>[close_reasons]" rows="5" class="large-text code" style="max-width:480px" placeholder="<?php echo esc_attr( self::lines_of( self::reasons() ) ); ?>"><?php echo esc_textarea( self::lines_of( $own ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'One per line: finished, cancelled or test, then "=" and the words people choose, such as "cancelled = The customer moved". Your list replaces the one shown in grey; empty keeps it.', 'zorderz' ); ?></p></td>
		</tr>
		<?php
	}
}
