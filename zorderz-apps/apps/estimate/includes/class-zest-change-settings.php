<?php
/**
 * ZEST_Change_Settings - the switches for what Estimates does about changes, on Zorderz -> Settings and in an Identity Pack.
 * Every one is off, or neutral, until a business sets it.
 *
 *   option                     rules.yml, under `estimates`     what it is
 *   zest_change_notes_mode     change_notes: test               off (the default) | test (test customers only) | on: one note
 *                                                               on the CRM lead for each save, and with it the question for
 *                                                               the size of an extra piece (ZEST_Change_Note, ZEST_FB_Sizes)
 *   zest_outside_watch         outside_changes: { watch: on     off (the default) | on: notice lines changed in the billing
 *                                                               system itself (ZEST_Outside_Watch)
 *   zest_outside_watch_for       documents: all                 all (the default) | pieces: only those with a piece the
 *                                                               preparation app makes
 *   zest_outside_watch_notes     notes: off                     off (the default) | on: add them to the CRM lead too
 *   zest_outside_watch_hours     hours: { days: [ 1, 2, 3, 4, 5 ], start: "09:00", end: "17:00" } }   its own hours, where
 *                                                               they are not the business's usual ones (none: those)
 *   zest_extra_piece_limits    extra_pieces: { min_inches: 1, max_inches: 240 }   the smallest and largest size taken
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Change_Settings {

	/** option => [ its values, the default first ]. */
	const CHOICES = array(
		'zest_change_notes_mode'   => array( 'off', 'test', 'on' ),
		'zest_outside_watch'       => array( 'off', 'on' ),
		'zest_outside_watch_for'   => array( 'all', 'pieces' ),
		'zest_outside_watch_notes' => array( 'off', 'on' ),
	);

	/** A pack's keys under `outside_changes`, and the option each is. */
	const OUTSIDE = array( 'watch' => 'zest_outside_watch', 'documents' => 'zest_outside_watch_for', 'notes' => 'zest_outside_watch_notes' );

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ), 11 );
	}

	public static function register(): void {
		foreach ( self::CHOICES as $o => $values ) {
			register_setting( 'zdz_core_settings_group', $o, array(
				'type'              => 'string',
				'default'           => $values[0],
				'sanitize_callback' => static function ( $v ) use ( $values ) { return in_array( $v, $values, true ) ? $v : $values[0]; },
			) );
		}
		register_setting( 'zdz_core_settings_group', ZEST_FB_Sizes::LIMITS_OPT, array(
			'type'              => 'array',
			'sanitize_callback' => array( __CLASS__, 'save_limits' ),
		) );
	}

	/** The two limits as the form sends them; both boxes empty: the app's own. What is no range changes nothing, and is said. */
	public static function save_limits( $v ): array {
		$v = is_array( $v ) ? array_filter( $v, 'is_scalar' ) : array();
		if ( '' === trim( (string) ( $v['min_inches'] ?? '' ) . (string) ( $v['max_inches'] ?? '' ) ) ) {
			return array();
		}
		return self::limits( $v ) ?? ZEST_Settings::keep( ZEST_FB_Sizes::LIMITS_OPT, __( 'The size of an extra piece was not changed: type two numbers above 0 and below 1000, the smaller one first.', 'zorderz' ) );
	}

	/** { min_inches, max_inches } as two numbers of inches, the first the smaller, or null. */
	public static function limits( $v ): ?array {
		$min = is_array( $v ) ? ( $v['min_inches'] ?? null ) : null;
		$max = is_array( $v ) ? ( $v['max_inches'] ?? null ) : null;
		if ( ! is_numeric( $min ) || ! is_numeric( $max ) || (float) $min <= 0 || (float) $max <= (float) $min || (float) $max >= 1000 ) {
			return null;
		}
		return array( 'min_inches' => round( (float) $min, 2 ), 'max_inches' => round( (float) $max, 2 ) );
	}

	/**
	 * One of a pack's keys (change_notes, outside_changes, extra_pieces), checked:
	 * { writes: option => value, refused: [ { path, why } ], unconsumed: [ path ] }.
	 */
	public static function from_pack( string $key, $value ): array {
		$p    = array( 'writes' => array(), 'refused' => array(), 'unconsumed' => array() );
		$pick = static function ( string $path, string $option, $v ) use ( &$p ): void {
			$v = is_bool( $v ) ? ( $v ? 'on' : 'off' ) : $v;   // some readers of a pack take "on" and "off" for true and false
			if ( in_array( $v, self::CHOICES[ $option ], true ) ) {
				$p['writes'][ $option ] = $v;
			} else {
				/* translators: %s: the values that may stand there, as "off, test, on" */
				$p['refused'][] = array( 'path' => $path, 'why' => sprintf( __( 'one of: %s', 'zorderz' ), implode( ', ', self::CHOICES[ $option ] ) ) );
			}
		};
		if ( 'change_notes' === $key ) {
			$pick( 'estimates.change_notes', 'zest_change_notes_mode', $value );
		} elseif ( 'outside_changes' === $key ) {
			foreach ( (array) $value as $k => $v ) {
				if ( 'hours' === $k ) {
					$h = ZDZ_For_You::sanitize_hours( $v );
					if ( $h && $h['days'] ) {
						$p['writes'][ ZEST_Outside_Watch::HOURS_OPT ] = $h;
					} else {
						$p['refused'][] = array( 'path' => 'estimates.outside_changes.hours', 'why' => __( 'days (1 for Monday to 7 for Sunday), and a start and an end as "HH:MM"', 'zorderz' ) );
					}
				} elseif ( isset( self::OUTSIDE[ $k ] ) ) {
					$pick( 'estimates.outside_changes.' . $k, self::OUTSIDE[ $k ], $v );
				} else {
					$p['unconsumed'][] = 'estimates.outside_changes.' . $k;
				}
			}
		} elseif ( 'extra_pieces' === $key ) {
			$l = self::limits( $value );
			if ( null === $l ) {
				$p['refused'][] = array( 'path' => 'estimates.extra_pieces', 'why' => __( 'min_inches and max_inches: two numbers above 0 and below 1000, the first the smaller', 'zorderz' ) );
			} else {
				$p['writes'][ ZEST_FB_Sizes::LIMITS_OPT ] = $l;
			}
		}
		return $p;
	}

	/* ---------------------------------------------------------------- the screen */

	private static function choice( string $option, string $label, array $words, string $about ): void {
		$is = (string) get_option( $option, self::CHOICES[ $option ][0] );
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
					<?php foreach ( $words as $v => $w ) : ?>
					<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $v, $is ); ?>><?php echo esc_html( $w ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php echo esc_html( $about ); ?></p>
			</td>
		</tr>
		<?php
	}

	/** The hours it runs in, in words: "Mon, Tue, 9:00 am to 5:00 pm". */
	private static function hours_words(): string {
		$h   = ZEST_Outside_Watch::hours();
		$say = static function ( string $format, string $when ): string {
			$t = (int) strtotime( $when . ' UTC' );
			return function_exists( 'wp_date' ) ? (string) wp_date( $format, $t, new DateTimeZone( 'UTC' ) ) : gmdate( $format, $t );
		};
		$time = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::time_format() : 'g:i a';
		$days = array_map( static function ( $d ) use ( $say ) { return $say( 'D', '2026-01-0' . ( 4 + (int) $d ) ); }, (array) $h['days'] );   // 5 January 2026 is a Monday
		/* translators: 1: days, 2: a time, 3: a time */
		return sprintf( __( '%1$s, %2$s to %3$s', 'zorderz' ), implode( ', ', $days ), $say( $time, '2026-01-05 ' . $h['start'] ), $say( $time, '2026-01-05 ' . $h['end'] ) );
	}

	public static function rows(): void {
		$off = array( 'off' => __( 'Off', 'zorderz' ) );
		$on  = array( 'on' => __( 'On', 'zorderz' ) );
		self::choice(
			'zest_change_notes_mode',
			__( 'Estimate changes on the CRM lead', 'zorderz' ),
			$off + array( 'test' => __( 'Test customers only', 'zorderz' ) ) + $on,
			__( 'Each save on an estimate or invoice adds one note to that estimate\'s CRM lead: which lines changed, who saved and why, never a price. When a save raises the count of a piece Prep makes, the size of each extra one is asked and goes with it.', 'zorderz' )
		);
		$last = class_exists( 'ZEST_Outside_Watch' ) ? (int) ZEST_Outside_Watch::state()['last_ok'] : 0;
		self::choice(
			'zest_outside_watch',
			__( 'Changes made in the billing system itself', 'zorderz' ),
			$off + $on,
			/* translators: %s: days and hours */
			sprintf( __( 'Every 15 minutes in working hours (now %s; an Identity Pack sets them), look for estimates and invoices whose lines were changed in the billing system itself, and show on each document what changed. It only reads.', 'zorderz' ), self::hours_words() )
			/* translators: %s: a date and time */
			. ( $last > 0 ? ' ' . sprintf( __( 'Last complete look: %s.', 'zorderz' ), ZEST_Change_Note::when( $last ) ) : '' )
		);
		self::choice(
			'zest_outside_watch_for',
			__( 'Which documents that covers', 'zorderz' ),
			array( 'all' => __( 'Every estimate and invoice', 'zorderz' ), 'pieces' => __( 'Only those with a piece Prep makes', 'zorderz' ) ),
			__( 'While Prep does not say what a piece is, every document is covered.', 'zorderz' )
		);
		self::choice(
			'zest_outside_watch_notes',
			__( 'Those changes on the CRM lead', 'zorderz' ),
			array( 'off' => __( 'No: show them on the document only', 'zorderz' ), 'on' => __( 'Yes: add a note to the lead as well', 'zorderz' ) ),
			__( 'Only on a lead that already holds measurements, and never a price.', 'zorderz' )
		);
		list( $min, $max ) = ZEST_FB_Sizes::limits();
		$name              = ZEST_FB_Sizes::LIMITS_OPT;
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Size of an extra piece, in inches', 'zorderz' ); ?></th>
			<td>
				<label><?php esc_html_e( 'From', 'zorderz' ); ?> <input type="number" name="<?php echo esc_attr( $name ); ?>[min_inches]" value="<?php echo esc_attr( ZEST_Added_Measurements::inches( $min ) ); ?>" min="0.01" max="999" step="0.01" style="width:100px;" /></label>
				<label><?php esc_html_e( 'to', 'zorderz' ); ?> <input type="number" name="<?php echo esc_attr( $name ); ?>[max_inches]" value="<?php echo esc_attr( ZEST_Added_Measurements::inches( $max ) ); ?>" min="0.02" max="999" step="0.01" style="width:100px;" /></label>
				<p class="description"><?php esc_html_e( 'A size outside this range is not taken: it is most likely a slip of the finger.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}
}
