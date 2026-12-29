<?php
/**
 * ZDZ_Work_Week: when the business works, day by day.
 *
 * Zorderz, Settings, "When we work" gives each weekday up to two stretches (09:00 to 14:00 and 17:00 to 20:00, Saturday short). It is
 * the `week` of the business's usual hours (option `zdz_work_hours_default`, ZDZ_For_You):
 *
 *   { days: [1,2,3], start: '09:00', end: '20:00', week: { 1: [ ['09:00','14:00'], ['17:00','20:00'] ], 2: …, 3: … } }
 *
 * `days`, `start` and `end` are worked out from it (the days with a stretch, the earliest start, the latest end), for a reader that
 * only knows one stretch. A stretch that ends at or before its start runs past midnight and belongs to the day it starts on.
 *
 * Who asks: the home screen (at work or after hours: ZDZ_For_You::mode_at()), Schedule (free times and the times offered), Estimates
 * (when it looks at the billing system), and Prep (the days the shop works). Until the week is filled in each keeps its own answer:
 * is_set() says whether it is. Hours keeps its own standard day: its totals are compared with that.
 *
 * A pack writes it as org.yml `work_hours.default.week` ({ monday: [["09:00","14:00"],["17:00","20:00"]] }).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Work_Week {

	const NAMES = array( 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7 );

	const PER_DAY = 2;

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'render_setting_row' ) );
	}

	/* ── reading ────────────────────────────────────────────────────────────────────────────────────── */

	/** Did the business fill in its week? */
	public static function is_set(): bool {
		return ! empty( ZDZ_For_You::default_hours()['week'] );
	}

	/** The days the business works (ISO, 1 = Monday), or null until the week is filled in. */
	public static function days(): ?array {
		$h = ZDZ_For_You::default_hours();
		return empty( $h['week'] ) ? null : $h['days'];
	}

	/** The stretches of a weekday in these hours: [ [start, end], … ], none on a day off. */
	public static function stretches( array $hours, int $dow ): array {
		if ( ! empty( $hours['week'] ) ) {
			return (array) ( $hours['week'][ $dow ] ?? array() );
		}
		return in_array( $dow, array_map( 'intval', (array) ( $hours['days'] ?? array() ) ), true ) ? array( array( (string) $hours['start'], (string) $hours['end'] ) ) : array();
	}

	/** Is this minute of this weekday inside the hours? */
	public static function is_open( array $hours, int $dow, int $minute ): bool {
		foreach ( self::stretches( $hours, $dow ) as $s ) {
			$from = self::mins( $s[0] );
			$to   = self::mins( $s[1] );
			if ( $minute >= $from && ( $minute < $to || $to < $from ) ) {
				return true;
			}
		}
		foreach ( self::stretches( $hours, 1 === $dow ? 7 : $dow - 1 ) as $s ) {   // what began the evening before
			if ( self::mins( $s[1] ) < self::mins( $s[0] ) && $minute < self::mins( $s[1] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function mins( string $hhmm ): int {
		$p = explode( ':', $hhmm );
		return 60 * (int) $p[0] + (int) ( $p[1] ?? 0 );
	}

	/* ── a clean week ───────────────────────────────────────────────────────────────────────────────── */

	/** A time as HH:MM, or null. */
	public static function time( $v ): ?string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return 1 === preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $v, $m ) ? sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] ) : null;
	}

	/**
	 * { 1..7: [ [start, end], … ] } from anything that says it, a day by its number or its English name; null when a part of it cannot be
	 * read (a time that is none, two stretches that meet, more than two), and for a week with no stretch at all.
	 */
	public static function clean( $in ): ?array {
		$out = array();
		foreach ( is_array( $in ) ? $in : array() as $day => $list ) {
			$d = is_numeric( $day ) ? (int) $day : ( self::NAMES[ strtolower( trim( (string) $day ) ) ] ?? 0 );
			if ( $d < 1 || $d > 7 || isset( $out[ $d ] ) || ! is_array( $list ) ) {
				return null;
			}
			$list = isset( $list[0] ) && is_scalar( $list[0] ) ? array( $list ) : array_values( $list );   // one stretch, without a list round it
			if ( count( $list ) > self::PER_DAY ) {
				return null;
			}
			$row = array();
			foreach ( $list as $s ) {
				$s    = is_array( $s ) ? array_values( $s ) : array();
				$from = self::time( $s[0] ?? null );
				$to   = self::time( $s[1] ?? null );
				if ( null === $from || null === $to || $from === $to || 2 !== count( $s ) ) {
					return null;
				}
				$row[] = array( $from, $to );
			}
			sort( $row );
			if ( 2 === count( $row ) && ( $row[0][1] <= $row[0][0] || $row[1][0] <= $row[0][1] ) ) {
				return null;   // the first runs into the second
			}
			if ( $row ) {
				$out[ $d ] = $row;
			}
		}
		ksort( $out );
		return $out ? $out : null;
	}

	/** A clean week as { days, start, end }: the days with a stretch, the earliest start and the latest end of all. */
	public static function envelope( array $week ): array {
		$from = 1440;
		$to   = 0;
		foreach ( $week as $row ) {
			foreach ( $row as $s ) {
				$a    = self::mins( $s[0] );
				$b    = self::mins( $s[1] );
				$from = min( $from, $a );
				$to   = max( $to, $b < $a ? $b + 1440 : $b );
			}
		}
		if ( $to - $from >= 1440 ) {   // some night's end is past some day's start: all day long
			$from = 0;
			$to   = 1439;
		}
		$at = static function ( int $m ): string {
			return sprintf( '%02d:%02d', intdiv( $m % 1440, 60 ), $m % 60 );
		};
		return array( 'days' => array_map( 'intval', array_keys( $week ) ), 'start' => $at( $from ), 'end' => $at( $to ) );
	}

	/** One stretch on some days, as a week. */
	public static function of_plain( array $hours ): array {
		return array_fill_keys( array_map( 'intval', (array) $hours['days'] ), array( array( (string) $hours['start'], (string) $hours['end'] ) ) );
	}

	/* ── Zorderz, Settings, "When we work" ──────────────────────────────────────────────────────────── */

	public static function register_setting(): void {
		register_setting( 'zdz_core_settings_group', ZDZ_For_You::OPT_HOURS, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	/**
	 * What is stored: the hours as a pack writes them, or the week of the form. A form left as it was drawn changes nothing, an empty one
	 * takes the week away, and one that cannot be read is said and leaves the hours as they are.
	 */
	public static function sanitize( $v ) {
		if ( null === $v ) {
			return get_option( ZDZ_For_You::OPT_HOURS, array() );   // a form of the same settings without this row
		}
		if ( ! is_array( $v ) || empty( $v['form'] ) ) {
			return ZDZ_For_You::sanitize_hours( $v ) ?? array();
		}
		$had  = ZDZ_For_You::sanitize_hours( get_option( ZDZ_For_You::OPT_HOURS, null ) );
		$week = array();
		foreach ( (array) ( $v['week'] ?? array() ) as $d => $row ) {
			foreach ( array_slice( array_values( (array) $row ), 0, self::PER_DAY ) as $s ) {
				$from = trim( is_scalar( $s['from'] ?? '' ) ? (string) ( $s['from'] ?? '' ) : '' );
				$to   = trim( is_scalar( $s['to'] ?? '' ) ? (string) ( $s['to'] ?? '' ) : '' );
				if ( '' !== $from . $to ) {
					$week[ $d ][] = array( $from, $to );
				}
			}
		}
		if ( ! $week ) {
			return array();
		}
		$clean = self::clean( $week );
		if ( null === $clean ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'zdz_core_settings_group', 'zdz_work_week', __( 'When we work was not changed: every stretch needs a start and an end, and the second one of a day starts after the first one ends.', 'zorderz' ) );
			}
			return $had ?? array();
		}
		if ( $had && empty( $had['week'] ) && self::of_plain( $had ) === $clean ) {
			return $had;
		}
		return self::envelope( $clean ) + array( 'week' => $clean );
	}

	public static function render_setting_row(): void {
		$had   = ZDZ_For_You::sanitize_hours( get_option( ZDZ_For_You::OPT_HOURS, null ) );
		$week  = $had ? ( $had['week'] ?? self::of_plain( $had ) ) : array();
		$names = array( 1 => __( 'Monday', 'zorderz' ), 2 => __( 'Tuesday', 'zorderz' ), 3 => __( 'Wednesday', 'zorderz' ), 4 => __( 'Thursday', 'zorderz' ), 5 => __( 'Friday', 'zorderz' ), 6 => __( 'Saturday', 'zorderz' ), 7 => __( 'Sunday', 'zorderz' ) );
		$name  = ZDZ_For_You::OPT_HOURS;
		$first = max( 0, min( 6, (int) get_option( 'start_of_week', 1 ) ) );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'When we work', 'zorderz' ); ?></th>
			<td>
				<fieldset><legend class="screen-reader-text"><?php esc_html_e( 'When we work', 'zorderz' ); ?></legend>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[form]" value="1" />
				<?php
				for ( $i = 0; $i < 7; $i++ ) :
					$d = ( $first + $i + 6 ) % 7 + 1;   // the week as WordPress starts it (0 = Sunday), in ISO numbers
					?>
				<div style="display:flex;flex-wrap:wrap;gap:4px 12px;align-items:center;margin:0 0 8px;">
					<span style="min-width:7em;"><?php echo esc_html( $names[ $d ] ); ?></span>
					<?php for ( $n = 0; $n < self::PER_DAY; $n++ ) : ?>
					<span style="white-space:nowrap;">
						<?php foreach ( array( 'from', 'to' ) as $k => $end ) : ?>
							<?php echo 1 === $k ? ' ' . esc_html_x( 'to', 'between the start and the end of a time', 'zorderz' ) . ' ' : ''; ?><input type="time" name="<?php echo esc_attr( $name . '[week][' . $d . '][' . $n . '][' . $end . ']' ); ?>" value="<?php echo esc_attr( $week[ $d ][ $n ][ $k ] ?? '' ); ?>" aria-label="<?php
							/* translators: 1: a weekday, 2: 1 or 2, the first or the second stretch of the day */
							echo esc_attr( sprintf( 0 === $k ? __( '%1$s, start %2$d', 'zorderz' ) : __( '%1$s, end %2$d', 'zorderz' ), $names[ $d ], $n + 1 ) ); ?>" />
						<?php endforeach; ?>
					</span>
					<?php endfor; ?>
				</div>
				<?php endfor; ?>
				</fieldset>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'Up to two stretches a day; leave a day off empty. The home screen, the free times in Schedule, the days Prep counts back over, and the look at the billing system go by it. While all of it is empty, each of them keeps its own usual hours. Hours keeps its own standard day.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}
}
