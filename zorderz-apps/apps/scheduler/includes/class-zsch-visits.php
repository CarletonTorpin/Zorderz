<?php
/**
 * ZSCH_Visits — what a business calls its booked visits, how long they take and
 * when they may start.
 *
 * Booking (ZSCH_Booking) knows two kinds of visit. Their keys are fixed because
 * other apps store and compare them; everything a business would word or set
 * differently is here:
 *
 *   install   the visit that does the work of a sold Project
 *   visit     a visit before the sale, to measure and quote
 *
 * SETTINGS (option `zsch_visits`; Settings, Zorderz Scheduler, "Booked visits";
 * or an Identity Pack's flows.yml, `visits`). Nothing is stored until somebody
 * sets it, and every part left out keeps its default:
 *
 *   kinds.<kind>.label      the words on the calendar      Install / Estimate visit
 *   kinds.<kind>.book       the words on the sheet         Book install / Book a visit
 *   kinds.install.person    who does that work             Installer
 *   kinds.<kind>.minutes    how long one usually takes     what the Project asks for, else 120
 *   times.first / last      the first and last time shown  two hours before the usual start to
 *                                                          two hours after the usual end
 *   times.step_minutes      15, 30 or 60                   30
 *   days                    the days offered first         the business's working days
 *   ahead_days              how far ahead a visit may be   400
 *   installer_roles         who is listed for the work     the site's field role
 *                           when Team Roles has no answer
 *
 * The usual hours are the business's own (Zsch_Suggest::business_hours()). Any
 * day can still be picked by date; `days` only chooses which ones are offered.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Visits {

	const OPTION = 'zsch_visits';

	const INSTALL = 'install';
	const VISIT   = 'visit';
	const KINDS   = array( self::INSTALL, self::VISIT );

	/** Minutes between two offered times. */
	const STEPS        = array( 15, 30, 60 );
	const DEFAULT_STEP = 30;

	/** How long a visit takes when neither the business nor the Project says. */
	const DEFAULT_MINUTES = 120;

	/** Times are offered from this many minutes before the usual start to as many after the usual end. */
	const AROUND_MIN = 120;

	const DEFAULT_AHEAD = 400;
	const MAX_AHEAD     = 1095;
	const MAX_WORDS     = 40;

	/** Site roles listed as installers when Team Roles cannot say. */
	const DEFAULT_INSTALLER_ROLES = array( 'zdz_tech' );

	/** Who installs, worked out once a request: false until asked, null when Team Roles cannot say. */
	private static $installers = false;

	/** Hook once: the pack, the length of an install, and this app's settings form. */
	public static function boot(): void {
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
		add_filter( 'zdz_job_appt_duration_min', array( __CLASS__, 'install_minutes' ), 5 );
		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'maybe_save' ) );
		}
	}

	/** Forget what this request worked out (tests, and after a save). */
	public static function flush(): void {
		self::$installers = false;
	}

	/* ------------------------------------------------------------------ the settings */

	/** The settings as stored, each part checked: a part that is not valid is not there. */
	public static function stored(): array {
		$v = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$v = self::clean( is_array( $v ) ? $v : array() );
		$f = apply_filters( 'zsch_visit_settings', $v );
		return is_array( $f ) && $f !== $v ? self::clean( $f ) : $v;
	}

	/**
	 * Keep only the parts of $raw that are valid. PURE.
	 *
	 * @param array      $raw
	 * @param array|null $why set to [ path => reason ] for every part refused.
	 * @return array
	 */
	public static function clean( array $raw, ?array &$why = null ): array {
		$why = array();
		$out = array();

		$kinds = $raw['kinds'] ?? array();
		foreach ( is_array( $kinds ) ? $kinds : array() as $k => $set ) {
			if ( ! in_array( $k, self::KINDS, true ) || ! is_array( $set ) ) {
				$why[ 'kinds.' . $k ] = __( 'the kinds are install and visit', 'zorderz' );
				continue;
			}
			foreach ( self::INSTALL === $k ? array( 'label', 'book', 'person' ) : array( 'label', 'book' ) as $w ) {
				if ( ! isset( $set[ $w ] ) || '' === trim( (string) ( is_scalar( $set[ $w ] ) ? $set[ $w ] : '' ) ) ) {
					continue;
				}
				$words = sanitize_text_field( (string) $set[ $w ] );
				if ( '' === $words || self::length( $words ) > self::MAX_WORDS || false !== strpos( $words, '·' ) ) {
					/* translators: %d: the longest the words may be */
					$why[ "kinds.$k.$w" ] = sprintf( __( 'at most %d characters, without a middle dot', 'zorderz' ), self::MAX_WORDS );
					continue;
				}
				$out['kinds'][ $k ][ $w ] = $words;
			}
			if ( isset( $set['minutes'] ) && '' !== $set['minutes'] && 0 !== (int) $set['minutes'] ) {
				$m = is_numeric( $set['minutes'] ) ? (int) $set['minutes'] : 0;
				if ( $m < 15 || $m > 720 ) {
					$why[ "kinds.$k.minutes" ] = __( 'a number of minutes from 15 to 720', 'zorderz' );
				} else {
					$out['kinds'][ $k ]['minutes'] = $m;
				}
			}
		}

		$times = is_array( $raw['times'] ?? null ) ? $raw['times'] : array();
		if ( isset( $times['step_minutes'] ) && '' !== $times['step_minutes'] ) {
			if ( is_numeric( $times['step_minutes'] ) && in_array( (int) $times['step_minutes'], self::STEPS, true ) ) {
				$out['times']['step_minutes'] = (int) $times['step_minutes'];
			} else {
				$why['times.step_minutes'] = __( '15, 30 or 60', 'zorderz' );
			}
		}
		$first = self::minutes_of( $times['first'] ?? '' );
		$last  = self::minutes_of( $times['last'] ?? '' );
		$asked = array_filter( array( $times['first'] ?? '', $times['last'] ?? '' ), static function ( $v ) {
			return null !== $v && '' !== $v;
		} );
		if ( null !== $first && null !== $last && $last - $first >= 60 ) {
			$out['times']['first'] = self::hhmm( $first );
			$out['times']['last']  = self::hhmm( $last );
		} elseif ( $asked ) {
			$why['times'] = __( 'a first and a last time, 24-hour HH:MM, at least an hour apart', 'zorderz' );
		}

		if ( isset( $raw['days'] ) && array() !== $raw['days'] && '' !== $raw['days'] ) {
			$days = self::weekdays( $raw['days'] );
			if ( null === $days ) {
				$why['days'] = __( 'weekday names, or numbers from 1 (Monday) to 7', 'zorderz' );
			} else {
				$out['days'] = $days;
			}
		}

		if ( isset( $raw['ahead_days'] ) && '' !== $raw['ahead_days'] ) {
			$n = is_numeric( $raw['ahead_days'] ) ? (int) $raw['ahead_days'] : 0;
			if ( $n < 7 || $n > self::MAX_AHEAD ) {
				/* translators: %d: the most days ahead */
				$why['ahead_days'] = sprintf( __( 'a number of days from 7 to %d', 'zorderz' ), self::MAX_AHEAD );
			} else {
				$out['ahead_days'] = $n;
			}
		}

		if ( isset( $raw['installer_roles'] ) && array() !== $raw['installer_roles'] && '' !== $raw['installer_roles'] ) {
			$roles = array();
			$bad   = false;
			foreach ( self::as_list( $raw['installer_roles'] ) as $r ) {
				$r = sanitize_key( (string) $r );
				$r = '' !== $r && 0 !== strpos( $r, 'zdz_' ) ? 'zdz_' . $r : $r;
				if ( in_array( $r, array( 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' ), true ) ) {
					$roles[ $r ] = $r;
				} else {
					$bad = true;
				}
			}
			if ( $bad || ! $roles ) {
				$why['installer_roles'] = __( 'site roles: owner, admin, sales, operator, mfg, tech', 'zorderz' );
			} else {
				$out['installer_roles'] = array_values( $roles );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ what the app asks */

	/** The words for a kind of visit on the calendar: "Install". '' for anything that is not a kind. */
	public static function label( string $kind ): string {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return '';
		}
		$own = (string) ( self::stored()['kinds'][ $kind ]['label'] ?? '' );
		if ( '' !== $own ) {
			return $own;
		}
		return self::VISIT === $kind ? __( 'Estimate visit', 'zorderz' ) : __( 'Install', 'zorderz' );
	}

	/** The words on the sheet that books one: "Book install". */
	public static function book_label( string $kind ): string {
		$own = (string) ( self::stored()['kinds'][ $kind ]['book'] ?? '' );
		if ( '' !== $own ) {
			return $own;
		}
		return self::VISIT === $kind ? __( 'Book a visit', 'zorderz' ) : __( 'Book install', 'zorderz' );
	}

	/** What the business calls somebody who does the work of a sold Project: "Installer". */
	public static function person_label(): string {
		$own = (string) ( self::stored()['kinds'][ self::INSTALL ]['person'] ?? '' );
		return '' !== $own ? $own : __( 'Installer', 'zorderz' );
	}

	/** Has the business a word of its own for the visit that does the work? */
	public static function has_own_label( string $kind ): bool {
		return '' !== (string) ( self::stored()['kinds'][ $kind ]['label'] ?? '' );
	}

	/** How long this kind usually takes, when the business has said; 0 when it has not. */
	public static function own_minutes( string $kind ): int {
		return (int) ( self::stored()['kinds'][ $kind ]['minutes'] ?? 0 );
	}

	/**
	 * How long the sheet offers for one visit: the business's own length for the
	 * kind, else what the Project asked for, else two hours.
	 */
	public static function minutes( string $kind, int $asked = 0 ): int {
		$own = self::own_minutes( $kind );
		// An install's length reaches the Project's own answer already (install_minutes()), where another app may refine it.
		$m = self::VISIT === $kind && $own > 0 ? $own : ( $asked > 0 ? $asked : $own );
		return max( 15, $m > 0 ? $m : self::DEFAULT_MINUTES );
	}

	/** On `zdz_job_appt_duration_min`: the business's usual install, when it has set one. */
	public static function install_minutes( $minutes ) {
		$own = self::own_minutes( self::INSTALL );
		return $own > 0 ? $own : $minutes;
	}

	/**
	 * The times a visit may start and end, in minutes since midnight:
	 * first, last, step, and `usual` (when the business usually opens).
	 *
	 * @return array{first:int,last:int,step:int,usual:int}
	 */
	public static function times(): array {
		$set   = self::stored()['times'] ?? array();
		$step  = (int) ( $set['step_minutes'] ?? self::DEFAULT_STEP );
		$hours = self::usual_hours();
		$open  = (int) self::minutes_of( $hours['start'] );
		$shut  = (int) self::minutes_of( $hours['end'] );

		$first = self::minutes_of( $set['first'] ?? '' );
		$last  = self::minutes_of( $set['last'] ?? '' );
		if ( null === $first || null === $last ) {
			// Hours that run past midnight have no simple window: the whole day is offered.
			$first = $shut > $open ? $open - self::AROUND_MIN : 0;
			$last  = $shut > $open ? $shut + self::AROUND_MIN : 1440;
		}
		$first = max( 0, intdiv( $first, $step ) * $step );
		$last  = min( 1440 - $step, (int) ceil( $last / $step ) * $step );
		if ( $last <= $first ) {
			$first = 0;
			$last  = 1440 - $step;
		}
		return array(
			'first' => $first,
			'last'  => $last,
			'step'  => $step,
			'usual' => max( $first, min( $last - $step, intdiv( $open, $step ) * $step ) ),
		);
	}

	/** @return int[] the days offered first, as ISO numbers (1 = Monday). */
	public static function days(): array {
		$own = self::stored()['days'] ?? array();
		return $own ? $own : self::usual_hours()['days'];
	}

	public static function ahead_days(): int {
		return (int) ( self::stored()['ahead_days'] ?? self::DEFAULT_AHEAD );
	}

	/** The business's usual hours, as the free-time finder reads them. */
	private static function usual_hours(): array {
		return class_exists( 'Zsch_Suggest' )
			? Zsch_Suggest::business_hours()
			: array( 'days' => array( 1, 2, 3, 4, 5 ), 'start' => '08:00', 'end' => '17:00' );
	}

	/* ------------------------------------------------------------------ who installs */

	/**
	 * Is this person listed as an installer? From Team Roles when somebody has
	 * marked it, else from the site role. It decides an order and a hint on the
	 * sheet, never a permission.
	 */
	public static function installs( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( false === self::$installers ) {
			self::$installers = self::installer_ids();
		}
		if ( null !== self::$installers ) {
			return in_array( $user_id, self::$installers, true );
		}
		$u     = get_userdata( $user_id );
		$roles = (array) ( self::stored()['installer_roles'] ?? self::DEFAULT_INSTALLER_ROLES );
		return $u && array() !== array_intersect( $roles, (array) $u->roles );
	}

	/**
	 * Everyone Team Roles marks as able to install, or null when it cannot say
	 * (the app is not there, or nobody has marked anything yet). A task that
	 * stands for the installer's step is asked first; without one, the Install
	 * column of each item.
	 *
	 * @return int[]|null
	 */
	private static function installer_ids(): ?array {
		if ( true !== apply_filters( 'zdz_team_roles_in_use', null ) ) {
			return null;
		}
		$tasks = array();
		$cells = array();
		foreach ( (array) apply_filters( 'zdz_abilities', null, array( 'retired' => false ) ) as $a ) {
			if ( ! is_array( $a ) || empty( $a['key'] ) ) {
				continue;
			}
			if ( 'installer' === (string) ( $a['job_role'] ?? '' ) ) {
				$tasks[] = (string) $a['key'];
			}
			foreach ( (array) ( $a['roles'] ?? array() ) as $r ) {
				if ( is_array( $r ) && 'install' === (string) ( $r['role'] ?? '' ) && ! empty( $r['key'] ) ) {
					$cells[] = (string) $r['key'];
				}
			}
		}
		$keys = array_slice( $tasks ? $tasks : $cells, 0, 40 );
		if ( ! $keys ) {
			return null;
		}
		$ids = array();
		foreach ( $keys as $key ) {
			$who = apply_filters( 'zdz_people_who_can', null, $key, array( 'learning' => false ) );
			foreach ( is_array( $who ) ? $who : array() as $w ) {
				$id = (int) ( is_array( $w ) ? ( $w['user_id'] ?? 0 ) : 0 );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		return array_values( $ids );
	}

	/* ------------------------------------------------------------------ days and times in words */

	/** Does the business write 14:00 rather than 2 PM? */
	public static function clock24(): bool {
		$f = ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'time_format' ) )
			? (string) ZDZ_Business_Profile::time_format()
			: 'g:i a';
		return 1 !== preg_match( '/(?<!\\\\)[gh]/', $f );
	}

	/** A time of day in words: "2 PM", "9:30 AM", or "14:00" for a business on the 24-hour clock. */
	public static function clock( int $min, bool $half = true ): string {
		if ( $min >= 1440 ) {
			return __( 'midnight', 'zorderz' );
		}
		$h = intdiv( $min, 60 );
		$m = $min % 60;
		if ( self::clock24() ) {
			return sprintf( '%02d:%02d', $h, $m );
		}
		$t = (string) ( $h % 12 ? $h % 12 : 12 ) . ( $m ? sprintf( ':%02d', $m ) : '' );
		return $half ? $t . ' ' . ( $h < 12 ? __( 'AM', 'zorderz' ) : __( 'PM', 'zorderz' ) ) : $t;
	}

	/** "2 to 4 PM", "9:30 to 11 AM", "11 AM to 1 PM", "14:00 to 16:00"; "all day" without two times. */
	public static function range_label( string $start, string $end ): string {
		$s = self::minutes_of( $start, true );
		$e = self::minutes_of( $end, true );
		if ( null === $s || null === $e || ( 0 === $s && 1440 === $e ) ) {
			return __( 'all day', 'zorderz' );
		}
		$same = $e < 1440 && ( $s < 720 ) === ( $e < 720 );
		/* translators: 1: start time, 2: end time ("2 to 4 PM") */
		return sprintf( __( '%1$s to %2$s', 'zorderz' ), self::clock( $s, ! $same ), self::clock( $e ) );
	}

	/** A day in words, the business's way: "Fri Nov 27" or "Fri 27 Nov". '' for no date. */
	public static function day_label( string $ymd ): string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return '';
		}
		$ts = strtotime( $ymd . ' 12:00:00 UTC' );
		$f  = ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) )
			? (string) ZDZ_Business_Profile::date_text( 'D M j' )
			: 'D M j';
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $ts, new DateTimeZone( 'UTC' ) ) : gmdate( $f, $ts );
	}

	/** 'HH:MM' as minutes since midnight, or null. '24:00' only when $whole says so. */
	public static function minutes_of( $hm, bool $whole = false ): ?int {
		if ( ! is_scalar( $hm ) || ! preg_match( '/^(\d{1,2}):(\d{2})$/', trim( (string) $hm ), $m ) ) {
			return null;
		}
		$n = (int) $m[1] * 60 + (int) $m[2];
		if ( (int) $m[2] > 59 || $n > 1440 || ( 1440 === $n && ! $whole ) ) {
			return null;
		}
		return $n;
	}

	public static function hhmm( int $min ): string {
		return sprintf( '%02d:%02d', intdiv( $min, 60 ), $min % 60 );
	}

	/** What the booking sheet and the board need to write the same words on the page. */
	public static function page_data(): array {
		return array(
			'times'     => self::times(),
			'clock'     => self::clock24() ? 24 : 12,
			'day_first' => class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_order' )
				&& 'n' !== ZDZ_Business_Profile::date_order(),
			'locale'    => ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'js_locale' ) )
				? (string) ZDZ_Business_Profile::js_locale()
				: 'en-US',
			'kinds'     => array(
				self::INSTALL => array( 'label' => self::label( self::INSTALL ), 'book' => self::book_label( self::INSTALL ) ),
				self::VISIT   => array( 'label' => self::label( self::VISIT ), 'book' => self::book_label( self::VISIT ) ),
			),
		);
	}

	/* ------------------------------------------------------------------ the pack */

	/** Registered on `zdz_identity_pack_consumers`: flows.yml, `visits`. */
	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['scheduler-visits'] = ZDZ_Identity_Pack::option_consumer(
				__( 'Schedule: booked visits', 'zorderz' ),
				'flows',
				array( 'visits' ),
				array( __CLASS__, 'plan_pack' )
			);
		}
		return $consumers;
	}

	/** What a pack's `visits` would write. Each part is checked; one that fails is refused and the rest still apply. */
	public static function plan_pack( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data['visits'] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => 'visits', 'why' => __( 'a group of settings: kinds, times, days, ahead_days, installer_roles', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, 'visits', $raw, array( 'kinds', 'times', 'days', 'ahead_days', 'installer_roles' ) );
		$why   = array();
		$clean = self::clean( $raw, $why );
		foreach ( $why as $path => $reason ) {
			$plan['refused'][] = array( 'path' => 'visits.' . $path, 'why' => $reason );
		}
		if ( $clean ) {
			ZDZ_Identity_Pack::plan_option( $plan, 'visits', self::OPTION, $clean );
		}
		return $plan;
	}

	/**
	 * The hours of a day a person can paint as free or busy: 8 to 20, and wider where the business's usual hours begin
	 * earlier or end later. Whole hours; the last is 24 at most.
	 *
	 * @return array{first:int,last:int}
	 */
	public static function paint_hours(): array {
		$h    = self::usual_hours();
		$open = (int) self::minutes_of( $h['start'] );
		$shut = (int) self::minutes_of( $h['end'] );
		if ( $shut <= $open ) { // past midnight: the whole day
			return array( 'first' => 0, 'last' => 24 );
		}
		return array( 'first' => min( 8, intdiv( $open, 60 ) ), 'last' => max( 20, (int) ceil( $shut / 60 ) ) );
	}

	/* ------------------------------------------------------------------ the settings form */

	/** Save the form (Settings, Zorderz Scheduler). Administrators only. */
	public static function maybe_save(): void {
		if ( empty( $_POST['zsch_visits_save'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only whether this form was sent; the nonce is checked before anything is read
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zsch_visits' );
		$in = isset( $_POST['zsch_visits'] ) && is_array( $_POST['zsch_visits'] )
			? map_deep( wp_unslash( $_POST['zsch_visits'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value goes through sanitize_text_field here and is checked again by clean()
			: array();
		$why   = array();
		$clean = self::clean( $in, $why );
		if ( $clean ) {
			update_option( self::OPTION, $clean, true );
		} else {
			delete_option( self::OPTION );
		}
		self::flush();
		foreach ( $why as $path => $reason ) {
			/* translators: 1: the box on the page, 2: what it takes */
			add_settings_error( 'zsch', 'visits_' . sanitize_key( $path ), esc_html( sprintf( __( '%1$s was not kept: it takes %2$s.', 'zorderz' ), self::box_name( $path ), $reason ) ), 'error' );
		}
		add_settings_error( 'zsch', 'saved_visits', __( 'Booked visits saved.', 'zorderz' ), 'updated' );
	}

	/** A box of the form as the page names it, from clean()'s path to it. */
	private static function box_name( string $path ): string {
		$boxes = array(
			'label' => __( 'On the calendar', 'zorderz' ), 'book' => __( 'On the sheet', 'zorderz' ), 'person' => __( 'Who does it', 'zorderz' ), 'minutes' => __( 'Minutes', 'zorderz' ),
			'times' => __( 'Times offered', 'zorderz' ), 'days' => __( 'Days offered', 'zorderz' ), 'ahead_days' => __( 'How far ahead', 'zorderz' ),
		);
		$p     = explode( '.', $path );
		$name  = $boxes[ 'kinds' === $p[0] ? (string) end( $p ) : $p[0] ] ?? $path;
		if ( 'kinds' !== $p[0] || 3 !== count( $p ) ) {
			return $name;
		}
		return ( self::INSTALL === $p[1] ? __( 'The visit that does the work', 'zorderz' ) : __( 'The visit before the sale', 'zorderz' ) ) . ', ' . $name;
	}

	/** The form. Every box shows its default as a placeholder; an empty box keeps it. */
	public static function render_panel(): void {
		$set   = self::stored();
		$t     = self::times();
		$names = array( 1 => __( 'Mon', 'zorderz' ), 2 => __( 'Tue', 'zorderz' ), 3 => __( 'Wed', 'zorderz' ), 4 => __( 'Thu', 'zorderz' ), 5 => __( 'Fri', 'zorderz' ), 6 => __( 'Sat', 'zorderz' ), 7 => __( 'Sun', 'zorderz' ) );
		$rows  = array(
			self::INSTALL => __( 'The visit that does the work', 'zorderz' ),
			self::VISIT   => __( 'The visit before the sale', 'zorderz' ),
		);
		?>
		<h2><?php esc_html_e( 'Booked visits', 'zorderz' ); ?></h2>
		<p style="max-width:740px"><?php esc_html_e( 'What the booking sheet, the week board and Projects call the two kinds of visit and who does the work, how long a visit usually takes and which times are offered. Leave a box empty to keep its default.', 'zorderz' ); ?></p>
		<form method="post">
			<?php wp_nonce_field( 'zsch_visits' ); ?>
			<table class="form-table" role="presentation">
				<?php foreach ( $rows as $kind => $title ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $title ); ?></th>
					<td>
						<label class="zdz-pair"><?php esc_html_e( 'On the calendar', 'zorderz' ); ?>
							<input type="text" maxlength="<?php echo (int) self::MAX_WORDS; ?>" name="zsch_visits[kinds][<?php echo esc_attr( $kind ); ?>][label]" value="<?php echo esc_attr( (string) ( $set['kinds'][ $kind ]['label'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( self::label( $kind ) ); ?>"></label>
						<label class="zdz-pair"><?php esc_html_e( 'On the sheet', 'zorderz' ); ?>
							<input type="text" maxlength="<?php echo (int) self::MAX_WORDS; ?>" name="zsch_visits[kinds][<?php echo esc_attr( $kind ); ?>][book]" value="<?php echo esc_attr( (string) ( $set['kinds'][ $kind ]['book'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( self::book_label( $kind ) ); ?>"></label>
						<label class="zdz-pair"><?php esc_html_e( 'Minutes', 'zorderz' ); ?>
							<input type="number" min="15" max="720" step="5" style="width:90px" name="zsch_visits[kinds][<?php echo esc_attr( $kind ); ?>][minutes]" value="<?php echo esc_attr( (string) ( $set['kinds'][ $kind ]['minutes'] ?? '' ) ); ?>" placeholder="<?php echo (int) self::DEFAULT_MINUTES; ?>"></label>
						<?php if ( self::INSTALL === $kind ) : ?>
						<label class="zdz-pair"><?php esc_html_e( 'Who does it', 'zorderz' ); ?>
							<input type="text" maxlength="<?php echo (int) self::MAX_WORDS; ?>" name="zsch_visits[kinds][install][person]" value="<?php echo esc_attr( (string) ( $set['kinds'][ self::INSTALL ]['person'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( self::person_label() ); ?>"></label>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Times offered', 'zorderz' ); ?></th>
					<td>
						<label class="zdz-pair"><?php esc_html_e( 'From', 'zorderz' ); ?>
							<input type="text" size="6" name="zsch_visits[times][first]" value="<?php echo esc_attr( (string) ( $set['times']['first'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( self::hhmm( $t['first'] ) ); ?>"></label>
						<label class="zdz-pair"><?php esc_html_e( 'To', 'zorderz' ); ?>
							<input type="text" size="6" name="zsch_visits[times][last]" value="<?php echo esc_attr( (string) ( $set['times']['last'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( self::hhmm( $t['last'] ) ); ?>"></label>
						<label class="zdz-pair"><?php esc_html_e( 'Every', 'zorderz' ); ?>
							<select name="zsch_visits[times][step_minutes]">
								<?php foreach ( self::STEPS as $s ) : ?>
								<option value="<?php echo (int) $s; ?>" <?php selected( $s === $t['step'] ); ?>><?php
									/* translators: %d: minutes */
									echo esc_html( sprintf( __( '%d minutes', 'zorderz' ), $s ) );
								?></option>
								<?php endforeach; ?>
							</select></label>
						<p class="description"><?php esc_html_e( '24-hour HH:MM. Empty: from two hours before to two hours after the business\'s usual hours.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Days offered', 'zorderz' ); ?></th>
					<td>
						<?php foreach ( $names as $n => $name ) : ?>
						<label style="margin-right:10px"><input type="checkbox" name="zsch_visits[days][]" value="<?php echo (int) $n; ?>" <?php checked( in_array( $n, (array) ( $set['days'] ?? array() ), true ) ); ?>> <?php echo esc_html( $name ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'None ticked: the business\'s working days. Any other day can still be picked by its date.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'How far ahead', 'zorderz' ); ?></th>
					<td><label><input type="number" min="7" max="<?php echo (int) self::MAX_AHEAD; ?>" style="width:90px" name="zsch_visits[ahead_days]" value="<?php echo esc_attr( (string) ( $set['ahead_days'] ?? '' ) ); ?>" placeholder="<?php echo (int) self::DEFAULT_AHEAD; ?>"> <?php esc_html_e( 'days', 'zorderz' ); ?></label></td>
				</tr>
			</table>
			<?php foreach ( (array) ( $set['installer_roles'] ?? array() ) as $r ) : ?>
			<input type="hidden" name="zsch_visits[installer_roles][]" value="<?php echo esc_attr( $r ); ?>">
			<?php endforeach; ?>
			<p><button type="submit" name="zsch_visits_save" value="1" class="button button-primary"><?php esc_html_e( 'Save booked visits', 'zorderz' ); ?></button></p>
		</form>
		<?php
		$s = class_exists( 'ZSCH_Booking' ) ? ZSCH_Booking::suggestion_stats() : array( 'booked' => 0, 'kept' => 0 );
		if ( $s['booked'] > 0 ) {
			/* translators: 1: visits that kept the first time offered, 2: visits booked */
			echo '<p class="description">' . esc_html( sprintf( __( 'The first time the sheet offered was kept for %1$d of the last %2$d visits booked.', 'zorderz' ), $s['kept'], $s['booked'] ) ) . '</p>';
		}
	}

	/* ------------------------------------------------------------------ pieces */

	/** @return int[]|null sorted ISO weekdays, or null when any entry is not one. */
	private static function weekdays( $raw ): ?array {
		$names = array( 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7 );
		$out   = array();
		foreach ( self::as_list( $raw ) as $d ) {
			if ( ! is_scalar( $d ) ) {
				return null;
			}
			$n = is_numeric( $d ) ? (int) $d : 0;
			if ( ! $n ) {
				$w = strtolower( trim( (string) $d ) );
				foreach ( $names as $name => $i ) {
					if ( strlen( $w ) >= 3 && 0 === strpos( $name, $w ) ) {
						$n = $i;
					}
				}
			}
			if ( $n < 1 || $n > 7 ) {
				return null;
			}
			$out[ $n ] = $n;
		}
		ksort( $out );
		return $out ? array_values( $out ) : null;
	}

	/** A list, from a list or one comma-separated string. */
	private static function as_list( $v ): array {
		if ( is_array( $v ) ) {
			return array_values( $v );
		}
		return is_scalar( $v ) && '' !== trim( (string) $v ) ? (array) preg_split( '/\s*,\s*/', trim( (string) $v ) ) : array();
	}

	private static function length( string $s ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );
	}
}
