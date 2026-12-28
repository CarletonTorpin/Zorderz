<?php
/**
 * ZJOB_Visits — the visits booked for a Project, as the Schedule has them, and the day its paperwork names.
 *
 * Which appointment is a Project's install, and which its look before the sale, is this app's link
 * (Zjob_Appointment_Link). Whether that visit is still on, when it is and who goes is the Schedule's, read here in one
 * place so that the opened Project, the week board and the booking sheet all say the same. A deleted or cancelled
 * visit is no visit.
 *
 * WHO GOES IS SAID IN INITIALS, never in names: the line stands on a Project other people open.
 *
 * THE DAY THE PAPERWORK NAMES (suggested()) is what the platform's schedule reader kept of an estimate or its invoice, from
 * its own store and never from the network. It is a suggestion: it fills a sheet and books nothing. Where it came from is told
 * as the document's number and nothing else, because the line it was read from is whatever somebody typed.
 *
 * A read that fails answers null, never "nothing is booked".
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Visits {

	/** Appointments read at once. */
	const MAX = 1000;

	/** @var bool|null is the Schedule's table there? */
	private static $there = null;

	/** Injected in tests: "now" as a unix time. */
	public static $now = null;

	public static function flush_memo(): void {
		self::$there = null;
	}

	public static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zsch_appointments'; // the Schedule's own table
	}

	/* ------------------------------------------------------------------ the business's words (Schedule's settings) */

	/** What the visit that does the work is called: "Install". */
	public static function work_word(): string {
		return class_exists( 'ZSCH_Visits' ) ? ZSCH_Visits::label( ZSCH_Visits::INSTALL ) : __( 'Install', 'zorderz' );
	}

	/** The step that puts it on the calendar. */
	public static function schedule_words(): string {
		return class_exists( 'ZSCH_Visits' ) && ZSCH_Visits::has_own_label( ZSCH_Visits::INSTALL )
			/* translators: %s: what the business calls the visit that does the work, such as "Fitting" */
			? sprintf( __( 'Schedule: %s', 'zorderz' ), self::work_word() )
			: __( 'Schedule the install', 'zorderz' );
	}

	/** What somebody who does the work is called: "Installer"; $second, the other one of two. */
	public static function person_word( bool $second = false ): string {
		$word = class_exists( 'ZSCH_Visits' ) ? ZSCH_Visits::person_label() : __( 'Installer', 'zorderz' );
		if ( ! $second ) {
			return $word;
		}
		return __( 'Installer', 'zorderz' ) === $word
			? __( 'Second installer', 'zorderz' )
			/* translators: %s: what the business calls somebody who does the work, such as "Fitter" */
			: sprintf( __( '%s (second)', 'zorderz' ), $word );
	}

	/** Does this site have a Schedule? */
	public static function there(): bool {
		global $wpdb;
		if ( null === self::$there ) {
			self::$there = isset( $wpdb ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) === self::table();
		}
		return self::$there;
	}

	/**
	 * The visits among these appointments that are still on: [ id => { id, start_utc, end_utc, owner } ]. Null when the
	 * calendar could not be read; empty when there is no Schedule.
	 *
	 * @param int[] $ids
	 */
	public static function rows( array $ids ): ?array {
		global $wpdb;
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $i ) {
			return $i > 0;
		} ) ) ), 0, self::MAX );
		if ( ! $ids || ! self::there() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a fixed table name; whole numbers only.
		$rows = $wpdb->get_results( 'SELECT id, start_utc, end_utc, owner_user_id FROM ' . self::table() . ' WHERE id IN (' . implode( ',', $ids ) . ") AND deleted_at IS NULL AND status <> 'cancelled'", ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$start = (string) ( $r['start_utc'] ?? '' );
			if ( '' === $start || 0 === strpos( $start, '0000-00-00' ) ) {
				continue; // no day: not a visit
			}
			$end                     = (string) ( $r['end_utc'] ?? '' );
			$out[ (int) $r['id'] ] = array(
				'id'        => (int) $r['id'],
				'start_utc' => $start,
				'end_utc'   => 0 === strpos( $end, '0000-00-00' ) ? '' : $end,
				'owner'     => (int) ( $r['owner_user_id'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * One Project's own visit of a kind, while it is still on: a row of rows(), or null (none, or it could not be read).
	 *
	 * @param string $kind 'install' or 'visit'
	 */
	public static function of( string $project_id, string $kind ): ?array {
		$id   = class_exists( 'Zjob_Appointment_Link' ) ? Zjob_Appointment_Link::booked_for( $project_id, $kind ) : 0;
		$rows = $id > 0 ? self::rows( array( $id ) ) : array();
		return $rows[ $id ] ?? null;
	}

	/**
	 * The id of that visit, 0 for none. An appointment whose state cannot be read is taken as still on, so a second one is
	 * never booked because the first could not be looked up.
	 */
	public static function live_id( string $project_id, string $kind ): int {
		$id = class_exists( 'Zjob_Appointment_Link' ) ? Zjob_Appointment_Link::booked_for( $project_id, $kind ) : 0;
		if ( $id <= 0 ) {
			return 0;
		}
		$rows = self::rows( array( $id ) );
		return null === $rows || isset( $rows[ $id ] ) || ! self::there() ? $id : 0;
	}

	/** Who goes on a visit: its owner first, then the helpers. */
	public static function people( array $row ): array {
		$ids = array( (int) ( $row['owner'] ?? 0 ) );
		if ( class_exists( 'ZSCH_Participants' ) && method_exists( 'ZSCH_Participants', 'user_ids_for' ) ) {
			try {
				$ids = array_merge( $ids, array_map( 'intval', (array) ZSCH_Participants::user_ids_for( (int) ( $row['id'] ?? 0 ) ) ) );
			} catch ( \Throwable $e ) {
				unset( $e ); // the lead alone is still said
			}
		}
		return array_values( array_unique( array_filter( $ids, static function ( $i ) {
			return $i > 0;
		} ) ) );
	}

	/** A person's initials, the platform's own; '' for nobody. */
	public static function initials( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Person_Color' ) ) {
			$i = trim( (string) ( ZDZ_Person_Color::for_user( $uid )['initials'] ?? '' ) );
			if ( '' !== $i ) {
				return $i;
			}
		}
		$u   = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
		$out = '';
		foreach ( array_slice( array_values( array_filter( (array) preg_split( '/\s+/u', $u ? trim( (string) $u->display_name ) : '' ), 'strlen' ) ), 0, 2 ) as $w ) {
			$out .= function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $w, 0, 1 ) ) : strtoupper( substr( $w, 0, 1 ) );
		}
		return $out;
	}

	/** A visit in words: "Fri Nov 27, 2 to 4 PM · AL, JO". */
	public static function line( array $row ): string {
		$when = self::when_words( (string) ( $row['start_utc'] ?? '' ), (string) ( $row['end_utc'] ?? '' ) );
		$who  = array_values( array_filter( array_map( array( __CLASS__, 'initials' ), self::people( $row ) ), 'strlen' ) );
		return $who ? $when . " \xC2\xB7 " . implode( ', ', $who ) : $when;
	}

	/** A visit's day and times on the business's clock, in its own way of writing them. '' without a start. */
	public static function when_words( string $start_utc, string $end_utc = '' ): string {
		$a = self::local( $start_utc );
		if ( ! $a ) {
			return '';
		}
		$b   = self::local( $end_utc );
		$day = self::day_words( $a->format( 'Y-m-d' ) );
		if ( class_exists( 'ZSCH_Visits' ) && $b && $b > $a && $b->format( 'Y-m-d' ) === $a->format( 'Y-m-d' ) ) {
			return $day . ', ' . ZSCH_Visits::range_label( $a->format( 'H:i' ), $b->format( 'H:i' ) );
		}
		return $day . ', ' . self::clock( $a->format( 'H:i' ) );
	}

	/** A day ('Y-m-d') and, when there is one, a time of day ('HH:MM') in words: "Fri Nov 27, 2 PM". '' without a real day. */
	public static function day_time_words( string $ymd, string $hm = '' ): string {
		$day  = self::day_words( $ymd );
		$time = '' !== $day ? self::clock( $hm ) : '';
		return '' !== $time ? $day . ', ' . $time : $day;
	}

	/** A time of day ('HH:MM') the way the business writes one; '' for anything else. */
	private static function clock( string $hm ): string {
		if ( ! preg_match( '/\A([01]?\d|2[0-3]):([0-5]\d)\z/', $hm, $m ) ) {
			return '';
		}
		$min = (int) $m[1] * 60 + (int) $m[2];
		if ( class_exists( 'ZSCH_Visits' ) ) {
			return ZSCH_Visits::clock( $min );
		}
		return gmdate( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'time_format' ) ? (string) ZDZ_Business_Profile::time_format() : 'g:i a', $min * 60 );
	}

	/** A day ('Y-m-d') the way the business writes one: "Fri Nov 27" or "Fri 27 Nov". */
	public static function day_words( string $ymd ): string {
		if ( ! self::is_day( $ymd ) ) {
			return '';
		}
		if ( class_exists( 'ZSCH_Visits' ) && method_exists( 'ZSCH_Visits', 'day_label' ) ) {
			return ZSCH_Visits::day_label( $ymd );
		}
		$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? (string) ZDZ_Business_Profile::date_text( 'D M j' ) : 'D M j';
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $t, new DateTimeZone( 'UTC' ) ) : gmdate( $f, $t );
	}

	/** A real day written 'Y-m-d'? PURE. */
	public static function is_day( string $ymd ): bool {
		return 1 === preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $ymd, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	private static function local( string $utc ): ?DateTimeImmutable {
		if ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) {
			return null;
		}
		try {
			return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( self::tz() );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private static function tz(): DateTimeZone {
		try {
			return new DateTimeZone( class_exists( 'ZJOB_Scheduler' ) ? ZJOB_Scheduler::default_tz() : 'UTC' );
		} catch ( \Throwable $e ) {
			return new DateTimeZone( 'UTC' );
		}
	}

	/** Today, on the business's clock. */
	public static function today(): string {
		return ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( self::tz() )->format( 'Y-m-d' );
	}

	/* ── the day the paperwork names ──────────────────────────────────────────────────────────────────── */

	/**
	 * The day a Project's paper names for the work, or null when it names none:
	 * { date 'Y-m-d', time 'HH:MM' or '', assignee_user_id (0 unless one person is meant without a doubt), basis, passed }.
	 */
	public static function suggested( string $project_id, int $viewer = 0 ): ?array {
		unset( $viewer ); // whoever shows it has asked who may see the Project
		return self::suggested_many( array( $project_id ) )[ $project_id ] ?? null;
	}

	/**
	 * suggested() for a whole list: [ project id => the same facts ], a Project whose paper names no day left out. A few
	 * reads for the list, and none while nothing has been found on any paper. `crm` beside them: what the CRM says
	 * (Zdz_Inference::crm_beside()).
	 *
	 * @param string[] $project_ids
	 */
	public static function suggested_many( array $project_ids ): array {
		$out = array();
		if ( ! class_exists( 'Zdz_Inference' ) || ! is_callable( array( 'Zdz_Inference', 'known' ) ) ) {
			return $out;
		}
		try {
			foreach ( self::papers( $project_ids ) as $pid => $refs ) {
				$best = null;
				foreach ( Zdz_Inference::known( $refs ) as $ref ) {
					list( $scope, $id ) = explode( ':', $ref, 2 );
					$h = (array) Zdz_Inference::infer( array( 'scope' => $scope, 'id' => $id ) );
					if ( ! self::is_day( (string) ( $h['date'] ?? '' ) ) ) {
						continue;
					}
					$best = $best ?? $h;
					if ( false !== strpos( (string) ( $h['source'] ?? '' ), 'invoice' ) ) {
						$best = $h; // the invoice is written after the estimate, so its day is the newer word
						break;
					}
				}
				if ( $best ) {
					$time               = (string) ( $best['time'] ?? '' );
					$out[ (string) $pid ] = array(
						'date'             => (string) $best['date'],
						'time'             => preg_match( '/\A([01]?\d|2[0-3]):[0-5]\d\z/', $time ) ? substr( '0' . $time, -5 ) : '',
						'assignee_user_id' => max( 0, (int) ( $best['assignee_user_id'] ?? 0 ) ),
						'basis'            => self::basis_words( (string) ( $best['basis'] ?? '' ) ),
						'passed'           => (string) $best['date'] < self::today(),
						'crm'              => Zdz_Inference::crm_beside( $best ),
					);
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: the day the paperwork names could not be read (' . get_class( $e ) . ').' );
		}
		return $out;
	}

	/**
	 * The papers of each Project, as the schedule reader names them ('scope:id'): its estimates and invoices in the billing
	 * system, by id and by number, and those kept on this site. [ project id => refs ].
	 */
	private static function papers( array $project_ids ): array {
		global $wpdb;
		$pids = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), 'strlen' ) ) );
		if ( ! $pids || ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) || ! class_exists( 'ZEST_DB' ) || ! get_option( Zdz_Inference::INDEX_OPTION, array() ) ) {
			return array();
		}
		$refs = array();
		$est  = array(); // estimate row id => the Projects it is in
		$t    = Zdz_Flow_DB::refs();
		foreach ( array_chunk( $pids, 200 ) as $part ) {
			$in = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table is $wpdb->prefix plus a fixed name; one %s per id.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE `system` IN ( 'estimate', 'invoice' ) AND entity = 'document' AND work_item_id IN ({$in})", $part ), ARRAY_A );
			foreach ( Zdz_Flow_Refs::in_recorded_order( $rows ) as $r ) {
				if ( 'estimate' === $r['system'] && (int) $r['external_id'] > 0 ) {
					$est[ (int) $r['external_id'] ][] = (string) $r['work_item_id'];
				} elseif ( 'invoice' === $r['system'] ) {
					$refs[ (string) $r['work_item_id'] ][] = 'invoice_no:' . Zdz_Inference::number_key( (string) $r['external_id'] );
				}
			}
		}
		$rows = array();
		foreach ( array_chunk( array_keys( $est ), 200 ) as $part ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
			$rows = array_merge( $rows, (array) $wpdb->get_results( 'SELECT id, billing_doc_id, billing_doc_num, converted_invoice_id, billing_invoice_id, billing_invoice_num FROM ' . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', $part ) . ') ORDER BY id ASC', ARRAY_A ) );
		}
		foreach ( $rows as $r ) {
			$own = array();
			foreach ( array( 'billing_invoice_id' => 'invoice', 'billing_invoice_num' => 'invoice_no', 'converted_invoice_id' => 'own_invoice', 'billing_doc_id' => 'estimate', 'billing_doc_num' => 'estimate_no', 'id' => 'own_estimate' ) as $col => $scope ) {
				$v = trim( (string) ( $r[ $col ] ?? '' ) );
				if ( '' !== trim( $v, '0' ) ) {
					$own[] = $scope . ':' . ( '_no' === substr( $scope, -3 ) ? Zdz_Inference::number_key( $v ) : $v );
				}
			}
			foreach ( $est[ (int) $r['id'] ] as $pid ) {
				$refs[ $pid ] = array_merge( $refs[ $pid ] ?? array(), $own );
			}
		}
		return $refs;
	}

	/** Which paper a day came from: "estimate 1001", "invoice 111", else "the paperwork". PURE apart from the translation. */
	public static function basis_words( string $basis ): string {
		if ( preg_match( '/^\s*(est|estimate|quote|inv|invoice)\b\.?\s*(?:no\.?\s*)?#?\s*(' . ZDZ_Doc_Number::WORD . ')/iu', $basis, $m ) ) {
			return 0 === stripos( $m[1], 'inv' )
				/* translators: %s: invoice number */
				? sprintf( __( 'invoice %s', 'zorderz' ), $m[2] )
				/* translators: %s: estimate number */
				: sprintf( __( 'estimate %s', 'zorderz' ), $m[2] );
		}
		return __( 'the paperwork', 'zorderz' );
	}

	/**
	 * An address as { street, city }. The street is the first part with a number in it, so a name typed before the street
	 * is not taken for one (an address with no number at all gives its first part). The town as My next finds it, and never
	 * a unit, a region or a postcode for one.
	 */
	public static function street_city( string $address ): array {
		$parts  = array_values( array_filter( array_map( 'trim', (array) preg_split( '/[,\n]/', $address ) ), 'strlen' ) );
		$street = (string) ( $parts[0] ?? '' );
		foreach ( $parts as $part ) {
			if ( preg_match( '/\d/', $part ) ) {
				$street = $part;
				break;
			}
		}
		return array(
			'street' => $street,
			'city'   => count( $parts ) > 1 && class_exists( 'ZJOB_My_Next' ) ? ZJOB_My_Next::city_of( implode( ', ', $parts ) ) : '',
		);
	}
}
