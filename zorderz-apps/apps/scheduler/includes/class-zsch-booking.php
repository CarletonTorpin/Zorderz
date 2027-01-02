<?php
/**
 * ZSCH_Booking — book a visit yourself, and the week by person.
 *
 * The calendar editor asks about an appointment. A visit is about a job, so this
 * is the short road: a sheet that asks who is going, which day, a start and an
 * end, and a board that shows the week one row a person. It adds no table: a
 * booking is an ordinary shared appointment with `visit_kind` on its row, linked
 * to its Project by whichever app listens to `zsch_appointment_created`.
 *
 * WHO MAY BOOK FOR WHOM (decided here and nowhere else)
 *   anyone who may write             themselves
 *   an administrator, or a person who may hand out jobs (the platform's
 *   `handoff_jobs` permission)        anybody on the team
 * The shared device books nobody. may_book_for() is also what
 * ZSCH_Appointments asks before it honours an owner, or lets somebody other than
 * the owner and the creator change a booked visit.
 *
 * WHAT A CALENDAR COPY MAY SAY. The title is the kind of visit, the street and
 * the town; the notes name the Project's code and nothing about the customer. A
 * booking is copied to its owner's mailbox, which may be a phone other people
 * see. The full address stays in `location`, because the person going navigates
 * by it.
 *
 * NOTHING IS BOOKED BY ITSELF. A suggested day fills the sheet; a press books it.
 *
 * A TEST PROJECT (its bundle carries `pv_test`) books a test visit: by the
 * Privacy View account or its admin, for those two only, through
 * ZSCH_PV_Test::create().
 *
 * REST, under the scheduler's base: GET book/options, GET book/days, POST book,
 * POST book/<id>/move, POST book/<id>/cancel, GET board,
 * POST board/hint/<project>/dismiss, GET projects/search.
 *
 * ASKED OF OTHER APPS, each a filter that may have no answer:
 *   zsch_booked_for_origin( 0, $ns, $ref, $viewer, $kind )         the visit already booked
 *   zsch_board_appointment_projects( [], $appt_ids, $viewer )      what each visit is linked to
 *   zsch_board_needs_day( [], $viewer, { from, to } )              sold work with no visit
 * A Project's id is a string: it is kept as it came and never read as a number.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Booking {

	const KIND_INSTALL = 'install';
	const KIND_VISIT   = 'visit';

	/** Core's own title words. A visit's kind is on its row (`visit_kind`); these read a title that has none. */
	const PREFIX_INSTALL = 'Install · ';
	const PREFIX_VISIT   = 'Estimate visit · ';

	/** People on one visit, the lead included. */
	const MAX_CREW = 8;

	const LOG_OPTION     = 'zsch_suggestion_log';
	const LOG_MAX        = 500;
	const DISMISS_OPTION = 'zsch_hint_dismissed';
	const DISMISS_MAX    = 1000;
	const NOTE_MAX       = 500;

	/** Bookings, moves and cancellations one person may send in an hour. */
	const WRITES_AN_HOUR = 60;

	/** How many Projects the search reads one by one when Jobs has no search of its own. */
	const SEARCH_READS = 80;

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		if ( ! defined( 'ZDZ_REST_NS' ) || ! class_exists( 'ZSCH_REST' ) ) {
			return;
		}
		$base = ZSCH_REST::ROUTE_BASE;
		$add  = static function ( $path, $method, $callback, $gate ) use ( $base ) {
			register_rest_route( ZDZ_REST_NS . $base, $path, array(
				'methods'             => $method,
				'callback'            => array( __CLASS__, $callback ),
				'permission_callback' => array( 'ZSCH_REST', $gate ),
			) );
		};
		$add( '/book/options', 'GET', 'rest_options', 'can_write' );
		$add( '/book/days', 'GET', 'rest_days', 'can_write' );
		$add( '/book', 'POST', 'rest_book', 'can_write' );
		$add( '/book/(?P<id>\d+)/move', 'POST', 'rest_move', 'can_write' );
		$add( '/book/(?P<id>\d+)/cancel', 'POST', 'rest_cancel', 'can_write' );
		$add( '/board', 'GET', 'rest_board', 'can_read' );
		$add( '/board/hint/(?P<project_id>[A-Za-z0-9_-]{1,64})/dismiss', 'POST', 'rest_dismiss', 'can_write' );
		$add( '/projects/search', 'GET', 'rest_search', 'can_write' );
	}

	/* ── who ──────────────────────────────────────────────────────────── */

	/**
	 * May this person book visits for others? An administrator, or anyone the
	 * platform lets hand out jobs. `zsch_is_booker` may say otherwise for a site,
	 * but never for an account without the Schedule or one that cannot write.
	 */
	public static function is_booker( $actor_id ): bool {
		$actor_id = (int) $actor_id;
		if ( ! self::is_team_member( $actor_id ) ) {
			return false;
		}
		$ok = user_can( $actor_id, 'manage_options' )
			|| ( class_exists( 'ZDZ_Data_Permissions' ) && method_exists( 'ZDZ_Data_Permissions', 'can' )
				&& ZDZ_Data_Permissions::can( $actor_id, 'handoff_jobs' ) );
		return (bool) apply_filters( 'zsch_is_booker', $ok, $actor_id );
	}

	/** Somebody a visit can belong to: has the Schedule, and is a person (never the shared device). */
	public static function is_team_member( $user_id ): bool {
		$user_id = (int) $user_id;
		return $user_id > 0 && (bool) get_userdata( $user_id )
			&& ! zsch_user_is_read_only( $user_id ) && (bool) zsch_user_has_access( $user_id );
	}

	/**
	 * May $actor put a visit on $target's calendar? Yourself, if you can write at
	 * all; anybody on the team, if you book for others. `zsch_may_book_for` may
	 * narrow or widen that for a site, but never to an account that cannot write
	 * nor for somebody who is not on the team.
	 */
	public static function may_book_for( $actor_id, $target_id ): bool {
		$actor_id  = (int) $actor_id;
		$target_id = (int) $target_id;
		if ( $actor_id <= 0 || ! zsch_user_can_write( $actor_id ) || ! self::is_team_member( $target_id ) ) {
			return false;
		}
		return (bool) apply_filters( 'zsch_may_book_for', $actor_id === $target_id || self::is_booker( $actor_id ), $actor_id, $target_id );
	}

	/** Moving and cancelling ask what editing asks. */
	public static function may_move( $actor_id, array $row ): bool {
		return (bool) ZSCH_Appointments::can_modify( (int) $actor_id, $row );
	}

	/** One sentence for "no such person" and "not yours to book", so nobody can list the team by asking. */
	public static function not_that_person(): string {
		return __( 'You can\'t book that person.', 'zorderz' );
	}

	/** The team for the sheet: installers first, then by name. Never the shared device. */
	public static function people( $viewer_id ): array {
		$viewer_id = (int) $viewer_id;
		$out       = array();
		foreach ( class_exists( 'ZSCH_Availability' ) ? ZSCH_Availability::team_members() : array() as $m ) {
			$uid = (int) $m['user_id'];
			if ( ! self::is_team_member( $uid ) ) {
				continue;
			}
			$out[] = array(
				'user_id'  => $uid,
				'name'     => (string) $m['name'],
				'initials' => self::who( $uid )['initials'],
				'installs' => ZSCH_Visits::installs( $uid ),
				'me'       => $uid === $viewer_id,
			);
		}
		usort( $out, static function ( $a, $b ) {
			return $a['installs'] !== $b['installs'] ? ( $a['installs'] ? -1 : 1 ) : strcasecmp( $a['name'], $b['name'] );
		} );
		return $out;
	}

	/* ── the sheet's options ──────────────────────────────────────────── */

	/**
	 * Everything the booking sheet needs, for one reference.
	 *
	 * With an appointment, or a Project that already has its visit, the answer is
	 * in Move mode and nothing is kept for a later booking: one Project, one visit
	 * of each kind.
	 */
	public static function options( $actor_id, $ns, $ref, $appt_id = 0 ): array {
		$actor_id = (int) $actor_id;
		$ns       = sanitize_key( (string) $ns );
		$ref      = self::clean_ref( $ref );
		$appt_id  = (int) $appt_id;

		if ( ! zsch_user_can_write( $actor_id ) ) {
			return self::fail( __( 'Your account cannot book visits.', 'zorderz' ) );
		}
		$people = self::people( $actor_id );
		if ( $appt_id > 0 ) {
			return self::move_options( $actor_id, $ns, $ref, $appt_id, $people );
		}
		if ( '' === $ns || '' === $ref || ! class_exists( 'Zsch_Intake' ) ) {
			return self::fail( __( 'That could not be booked from here.', 'zorderz' ) );
		}

		$bundle = Zsch_Intake::compose( $ns, $ref, $actor_id );
		if ( empty( $bundle['ok'] ) ) {
			/* The Project may already be on the calendar. Open that visit to move it
			 * rather than saying no, whichever kind it is. */
			$have = 0;
			foreach ( ZSCH_Visits::KINDS as $k ) {
				$have = $have > 0 ? $have : self::booked_for( $ns, $ref, $actor_id, $k );
			}
			$have = $have > 0 ? $have : (int) $bundle['appt_id'];
			if ( $have > 0 ) {
				$move = self::move_options( $actor_id, $ns, $ref, $have, $people );
				if ( ! empty( $move['success'] ) ) {
					return $move;
				}
			}
			return self::fail( (string) $bundle['error'] );
		}

		/* A test Project's sheet is for the two only and offers only them. Anyone
		 * else holding one is refused before anything is kept. */
		$two = self::test_two( $bundle['pv_test'] ?? 0 );
		if ( null !== $two ) {
			if ( ! in_array( $actor_id, $two, true ) ) {
				return self::fail( self::w_crew() );
			}
			$people = self::only( $people, $two );
		}
		$kind = self::bundle_kind( $bundle );
		$have = self::booked_for( $ns, $ref, $actor_id, $kind );
		if ( $have > 0 ) {
			return self::move_options( $actor_id, $ns, $ref, $have, $people );
		}
		$token = Zsch_Intake::stash_sheet( $bundle, $actor_id );
		if ( '' === $token ) {
			return self::fail( __( 'That could not be booked from here.', 'zorderz' ) );
		}

		$p    = $bundle['prefill'];
		$dur  = ZSCH_Visits::minutes( $kind, (int) ( $p['duration_min'] ?? 0 ) );
		$hint = self::hint_of( $bundle );
		$crew = self::default_crew( $actor_id, $kind, $bundle, $people );
		if ( null !== $two ) {
			// The people the job names, of the two only; else the one booking, who is one of them.
			$crew = array_values( array_intersect( $crew, $two ) );
			$crew = $crew ? $crew : array( $actor_id );
			if ( $hint ) {
				// Why a day is suggested can name an installer, who may be anyone: the day and the times stay.
				$hint['basis']            = '';
				$hint['assignee_user_id'] = in_array( $hint['assignee_user_id'], $two, true ) ? $hint['assignee_user_id'] : 0;
			}
		}

		$suggested = null;
		if ( $crew && class_exists( 'Zsch_Suggest' ) ) {
			$slots = Zsch_Suggest::open_slots( $actor_id, array( 'owner_id' => (int) $crew[0], 'duration_min' => $dur ) );
			if ( ! empty( $slots[0]['start_local'] ) ) {
				$suggested = array(
					'date'  => substr( (string) $slots[0]['start_local'], 0, 10 ),
					'start' => substr( (string) $slots[0]['start_local'], 11, 5 ),
					'end'   => substr( (string) $slots[0]['end_local'], 11, 5 ),
				);
			}
		}

		return array(
			'success'         => true,
			'token'           => $token,
			'kind'            => $kind,
			'origin'          => array( 'ns' => (string) $bundle['origin']['ns'], 'ref_id' => (string) $bundle['origin']['ref_id'] ),
			'place'           => self::place_from_address( (string) ( $p['location'] ?? '' ) ),
			'duration_min'    => $dur,
			'times'           => ZSCH_Visits::times(),
			'hint'            => $hint,
			'crew_default'    => $crew,
			'people'          => $people,
			'can_book_others' => self::is_booker( $actor_id ),
			'booked'          => null,
			'suggested'       => $suggested,
		);
	}

	/** The sheet in Move mode, for one booked visit. Nothing is composed or kept. */
	private static function move_options( int $actor_id, string $ns, string $ref, int $appt_id, array $people ): array {
		$row = ZSCH_Appointments::get_raw( $appt_id );
		// To anyone but the two, a test visit answers as one that is gone: its place, crew and Project are not theirs to read.
		if ( ! $row || ! ZSCH_Appointments::can_view( $actor_id, $row ) ) {
			return self::fail( self::gone() );
		}
		$two = self::test_two( self::row_pv( $row ) );
		if ( null !== $two ) {
			$people = self::only( $people, $two );
		}
		$local = self::row_local( $row );
		$crew  = self::crew_of( $row );
		$link  = self::link_for( (int) $row['id'], $actor_id );
		$place = ( $link && '' !== (string) ( $link['street'] ?? '' ) )
			? array( 'street' => sanitize_text_field( (string) $link['street'] ), 'city' => sanitize_text_field( (string) ( $link['city'] ?? '' ) ), 'address' => (string) $row['location'] )
			: self::place_from_address( (string) $row['location'] );
		$time  = ZSCH_Time_Ask::parts( $actor_id, $row, ZSCH_Time_Ask::open_for( (int) $row['id'] ) );
		return array(
			'success'         => true,
			'token'           => '',
			'kind'            => self::KIND_VISIT === self::kind_of_row( $row, $link ) ? self::KIND_VISIT : self::KIND_INSTALL,
			'origin'          => array( 'ns' => $ns, 'ref_id' => $ref ),
			'place'           => $place,
			'duration_min'    => self::minutes_between( $local['start'], $local['end'] ),
			'times'           => ZSCH_Visits::times(),
			'hint'            => null,
			'crew_default'    => $crew,
			'people'          => $people,
			'can_book_others' => self::is_booker( $actor_id ),
			'booked'          => array(
				'appt_id'  => (int) $row['id'],
				'date'     => $local['date'],
				'start'    => $local['start'],
				'end'      => $local['end'],
				'crew'     => $crew,
				'can_move' => self::may_move( $actor_id, $row ) && ! self::repeats( $row ) && '' === $time['stays'],
			) + $time,
			'suggested'       => null,
		);
	}

	/** Where a visit is, in the words the week uses: "<street>, <town>" of its Project, else its title; and that Project. */
	public static function place_line( array $row, int $viewer_id ): array {
		$link  = (int) ( $row['id'] ?? 0 ) > 0 ? self::link_for( (int) $row['id'], $viewer_id ) : null;
		$place = self::link_place( $link );
		return array(
			'place'      => '' !== $place ? $place : self::place_of_title( (string) ( $row['title'] ?? '' ) ),
			'project_id' => $link ? (string) $link['project_id'] : '',
		);
	}

	/** The live visit already booked for this reference and kind, or 0. */
	private static function booked_for( string $ns, string $ref, int $actor_id, string $kind ): int {
		if ( '' === $ns || '' === $ref ) {
			return 0;
		}
		return max( 0, (int) apply_filters( 'zsch_booked_for_origin', 0, $ns, $ref, $actor_id, $kind ) );
	}

	/** The day a contributor suggested: { date, start, end, assignee_user_id, basis }, or null. */
	private static function hint_of( array $bundle ): ?array {
		$start = (string) ( $bundle['prefill']['start_local'] ?? '' );
		if ( '' === $start ) {
			return null;
		}
		$end = (string) ( $bundle['prefill']['end_local'] ?? '' );
		return array(
			'date'             => substr( $start, 0, 10 ),
			'start'            => substr( $start, 11, 5 ),
			'end'              => '' !== $end ? substr( $end, 11, 5 ) : '',
			'assignee_user_id' => (int) ( $bundle['suggest']['user_id'] ?? 0 ),
			'basis'            => self::fact( $bundle, array( 'basis', 'suggested' ) ),
		);
	}

	/** One of a bundle's facts by its label, any case; '' when it has none. */
	private static function fact( array $bundle, array $labels ): string {
		foreach ( (array) ( $bundle['facts'] ?? array() ) as $f ) {
			if ( in_array( strtolower( trim( (string) ( $f['label'] ?? '' ) ) ), $labels, true ) ) {
				return (string) ( $f['value'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * Who the sheet starts with. A visit before the sale is the booker's own. An
	 * install starts with the people the job already names; failing that, with the
	 * person booking only if they install. Nobody is an honest answer: the sheet
	 * then asks.
	 */
	private static function default_crew( int $actor_id, string $kind, array $bundle, array $people ): array {
		if ( self::KIND_VISIT === $kind ) {
			return array( $actor_id );
		}
		$p     = (array) ( $bundle['prefill'] ?? array() );
		$owner = (int) ( $p['owner_id'] ?? 0 );
		$crew  = $owner > 0 && $owner !== $actor_id ? array( $owner ) : array();
		$crew  = array_merge( $crew, array_map( 'intval', (array) ( $p['participant_user_ids'] ?? array() ) ) );
		$crew  = array_slice( array_values( array_unique( array_filter( $crew, array( __CLASS__, 'is_team_member' ) ) ) ), 0, self::MAX_CREW );
		if ( $crew ) {
			return $crew;
		}
		foreach ( $people as $pp ) {
			if ( (int) $pp['user_id'] === $actor_id && ! empty( $pp['installs'] ) ) {
				return array( $actor_id );
			}
		}
		return array();
	}

	private static function bundle_kind( array $bundle ): string {
		return self::KIND_VISIT === ( $bundle['prefill']['kind'] ?? '' ) ? self::KIND_VISIT : self::KIND_INSTALL;
	}

	/* ── free and busy, by day ────────────────────────────────────────── */

	/**
	 * The next days a visit may be offered on, for a group of people: on each, the
	 * times somebody among them is already busy, and whether anyone has the day off.
	 *
	 * This is free/busy, not visibility: a personal appointment the booker may not
	 * see still makes its owner busy. Only times leave here, never a title.
	 *
	 * One day asked for on its own ($count 1) is that day, whichever weekday it is:
	 * somebody picked it by its date.
	 *
	 * @param int[] $user_ids   at most MAX_CREW of them, team members only.
	 * @param int   $exclude_id an appointment not to count (the one being moved).
	 */
	public static function days( $actor_id, array $user_ids, $from, $count = 10, $exclude_id = 0 ): array {
		$ids = array();
		foreach ( $user_ids as $u ) {
			$u = is_scalar( $u ) ? (int) $u : 0;
			if ( $u > 0 && ! in_array( $u, $ids, true ) && self::is_team_member( $u ) ) {
				$ids[] = $u;
			}
			if ( count( $ids ) >= self::MAX_CREW ) {
				break;
			}
		}
		$count = max( 1, min( 21, (int) $count ) );
		$d     = self::parse_date( (string) $from );
		$d     = $d ? $d : new DateTime( 'today', self::tz() );
		$offer = 1 === $count ? array( 1, 2, 3, 4, 5, 6, 7 ) : ZSCH_Visits::days();
		$out   = array();
		for ( $guard = 0; count( $out ) < $count && $guard < 160; $guard++ ) {
			if ( in_array( (int) $d->format( 'N' ), $offer, true ) ) {
				$ymd         = $d->format( 'Y-m-d' );
				$out[ $ymd ] = array( 'date' => $ymd, 'label' => ZSCH_Visits::day_label( $ymd ), 'off' => false, 'busy' => array() );
			}
			$d->modify( '+1 day' );
		}
		if ( ! $ids || ! $out ) {
			return array( 'success' => true, 'days' => array_values( $out ) );
		}

		$dates     = array_keys( $out );
		$win_start = self::local_to_utc( $dates[0] . ' 00:00:00' );
		$win_end   = self::local_to_utc( end( $dates ) . ' 23:59:59' );
		$busy      = array();   // rows of { user_id, date, start, end, all_day }
		foreach ( ZSCH_Appointments::busy_rows_for( $ids, $win_start, $win_end, (int) $exclude_id ) as $r ) {
			$busy = array_merge( $busy, self::busy_rows( 0, (string) $r['start_utc'], (string) $r['end_utc'], ! empty( $r['is_all_day'] ) ) );
		}
		$outside = self::outside_busy( $ids, $win_start, $win_end );
		foreach ( array_merge( $busy, $outside['busy'] ) as $b ) {
			if ( isset( $out[ $b['date'] ] ) ) {
				$out[ $b['date'] ]['busy'][] = $b['all_day'] ? array( 'start' => '00:00', 'end' => '24:00' ) : array( 'start' => $b['start'], 'end' => $b['end'] );
			}
		}
		foreach ( $outside['off'] as $b ) {
			if ( isset( $out[ $b['date'] ] ) ) {
				$out[ $b['date'] ]['off'] = true;   // a whole day somebody marked busy is a day off
			}
		}
		foreach ( $out as $ymd => $day ) {
			$out[ $ymd ]['busy'] = self::merge_spans( $day['busy'] );
		}
		return array( 'success' => true, 'days' => array_values( $out ) );
	}

	/**
	 * Busy time that is not an appointment here: connected calendars, and what
	 * people painted on the team calendar. `off` holds whole days painted busy.
	 *
	 * @return array{busy:array,off:array} rows of { user_id, date, start, end, all_day }
	 */
	private static function outside_busy( array $ids, string $win_start, string $win_end ): array {
		$busy = array();
		$off  = array();
		if ( class_exists( 'ZSCH_Sync' ) ) {
			foreach ( ZSCH_Sync::read_busy( $ids, $win_start, $win_end ) as $uid => $blocks ) {
				foreach ( (array) $blocks as $b ) {
					$busy = array_merge( $busy, self::busy_rows( (int) $uid, (string) $b['start_utc'], (string) $b['end_utc'], ! empty( $b['is_all_day'] ) ) );
				}
			}
		}
		if ( class_exists( 'ZSCH_Availability' ) ) {
			foreach ( ZSCH_Availability::query( $ids, $win_start, $win_end ) as $b ) {
				if ( 'busy' !== (string) ( $b['kind'] ?? '' ) ) {
					continue;
				}
				$rows = self::busy_rows( (int) $b['owner_user_id'], (string) $b['start_utc'], (string) $b['end_utc'], ! empty( $b['is_all_day'] ) );
				if ( ! empty( $b['is_all_day'] ) ) {
					$off = array_merge( $off, $rows );
				} else {
					$busy = array_merge( $busy, $rows );
				}
			}
		}
		return array( 'busy' => $busy, 'off' => $off );
	}

	/**
	 * Is each of these people free for one span of time? [ user id => { state: 'free' | 'busy' | 'off', and for what is in the
	 * way date, start, end } ]. Times only, like days(). A whole day somebody marked busy is a day off.
	 *
	 * @param string $start 'Y-m-d H:i' on the business's clock
	 * @param string $end
	 * @param int    $exclude_id an appointment not to count (the one being edited), with every day of it when it repeats
	 */
	public static function free_at( array $user_ids, string $start, string $end, int $exclude_id = 0 ): array {
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		$from = self::local_to_utc( $start . ':00' );
		$to   = self::local_to_utc( $end . ':00' );
		$rows = $ids ? ZSCH_Appointments::busy_rows_for( $ids, $from, $to, $exclude_id ) : array();
		$on   = $rows && class_exists( 'ZSCH_Participants' ) ? ZSCH_Participants::map_for( array_column( $rows, 'id' ) ) : array();
		$busy = array();
		foreach ( $rows as $r ) {
			$busy = array_merge( $busy, self::crew_busy( array_unique( array_merge( array( (int) $r['owner_user_id'] ), $on[ (int) $r['id'] ] ?? array() ) ), $r ) );
		}
		$outside = $ids ? self::outside_busy( $ids, $from, $to ) : array( 'busy' => array(), 'off' => array() );
		$out     = array();
		foreach ( $ids as $uid ) {
			$out[ $uid ] = array( 'state' => 'free' );
		}
		foreach ( array( 'busy' => array_merge( $busy, $outside['busy'] ), 'off' => $outside['off'] ) as $state => $spans ) {
			foreach ( $spans as $b ) {
				$a = $b['date'] . ' ' . ( $b['all_day'] ? '00:00' : $b['start'] );
				$z = $b['date'] . ' ' . ( $b['all_day'] ? '24:00' : $b['end'] );
				$u = (int) $b['user_id'];
				if ( ! isset( $out[ $u ] ) || $a >= $end || $z <= $start ) {
					continue;
				}
				if ( $state !== $out[ $u ]['state'] || $a < $out[ $u ]['date'] . ' ' . $out[ $u ]['start'] ) { // the first thing in the way
					$out[ $u ] = array( 'state' => $state, 'date' => $b['date'], 'start' => substr( $a, 11 ), 'end' => substr( $z, 11 ) );
				}
			}
		}
		return $out;
	}

	/* ── book, move, cancel ───────────────────────────────────────────── */

	/**
	 * Book a visit from a sheet.
	 *
	 * The token is required: it is the server's record of what the visit is FOR
	 * and WHERE it is. A request can say neither.
	 *
	 * @param array $in token, date, start, end, crew, note, client_request_id, shown
	 */
	public static function book( $actor_id, array $in ): array {
		$actor_id = (int) $actor_id;
		if ( ! zsch_user_can_write( $actor_id ) ) {
			return self::fail( __( 'Your account cannot book visits.', 'zorderz' ) );
		}

		/* A press sent again (a double tap, a phone that resends) answers with the
		 * visit the first one made. Looked up BEFORE the token, which the first
		 * press has spent. */
		$request_id = ZSCH_Appointments::sanitize_request_id( $in['client_request_id'] ?? '' );
		$prior      = '' !== $request_id ? self::find_booked( $actor_id, $request_id ) : null;
		if ( $prior ) {
			$res             = self::answer( $prior, $actor_id );
			$res['replayed'] = true;
			return $res;
		}

		$token  = is_string( $in['token'] ?? null ) ? $in['token'] : '';
		$held   = class_exists( 'Zsch_Intake' ) ? Zsch_Intake::peek( $token, $actor_id ) : array();
		$bundle = (array) ( $held['sheet'] ?? array() );
		if ( empty( $bundle['ok'] ) ) {
			return self::fail( self::expired() );
		}
		$ns   = (string) $bundle['origin']['ns'];
		$ref  = (string) $bundle['origin']['ref_id'];
		$kind = self::bundle_kind( $bundle );

		/* ONE BOOKING AT A TIME PER PROJECT AND KIND. The app that links a visit to
		 * its Project does so while create() is finishing, after the copy to the
		 * owner's mailbox. Two presses inside that window would both find nothing
		 * booked, so the check and the create run under one lock. Somebody else
		 * holds it: say so and spend nothing. A database without locks carries on
		 * with the check alone. */
		$lock = self::book_lock( $ns, $ref, $kind );
		$got  = self::lock_get( $lock );
		if ( 0 === $got ) {
			return self::fail( __( 'Someone else is booking this job right now. Try again in a moment.', 'zorderz' ) );
		}
		try {
			return self::book_locked( $actor_id, $in, $bundle, $token, $kind, $request_id );
		} finally {
			if ( 1 === $got ) {
				self::lock_release( $lock );
			}
		}
	}

	/** book(), from the last check on, with the Project's lock held when the database has one. */
	private static function book_locked( int $actor_id, array $in, array $bundle, string $token, string $kind, string $request_id ): array {
		$ns  = (string) $bundle['origin']['ns'];
		$ref = (string) $bundle['origin']['ref_id'];
		$pv  = max( 0, (int) ( $bundle['pv_test'] ?? 0 ) );
		$two = self::test_two( $pv );
		if ( null !== $two && ! in_array( $actor_id, $two, true ) ) {
			return self::fail( self::w_crew() );
		}

		/* Asked again now, before anything is written: a second sheet opened for the
		 * same Project before the first was pressed holds a live token too, and the
		 * Project may have been closed to this person since. */
		$now  = Zsch_Intake::compose( $ns, $ref, $actor_id );
		$have = self::booked_for( $ns, $ref, $actor_id, $kind );
		if ( $have <= 0 && '' !== $now['refused'] ) {
			$have = (int) $now['appt_id'];
			if ( $have <= 0 ) {
				return self::fail( (string) $now['error'] );
			}
		}
		if ( $have > 0 ) {
			return self::fail( self::already_booked( $have, $actor_id ) );
		}
		if ( empty( $now['ok'] ) ) {
			return self::fail( (string) $now['error'] );
		}
		if ( max( 0, (int) ( $now['pv_test'] ?? 0 ) ) !== $pv ) {
			return self::fail( self::expired() );   // it has become a test Project, or stopped being one
		}

		$crew = self::clean_ids( $in['crew'] ?? array() );
		if ( null !== $two && array() !== array_diff( $crew, $two ) ) {
			return self::fail( self::w_crew() );
		}
		$err = self::check_crew( $actor_id, $crew );
		if ( '' !== $err ) {
			return self::fail( $err );
		}
		$when = self::check_when( $in['date'] ?? '', $in['start'] ?? '', $in['end'] ?? '' );
		if ( is_string( $when ) ) {
			return self::fail( $when );
		}

		$address = trim( (string) ( $bundle['prefill']['location'] ?? '' ) );
		$note    = is_string( $in['note'] ?? null ) ? self::cut( sanitize_textarea_field( $in['note'] ), self::NOTE_MAX ) : '';
		$data    = array(
			'title'             => self::title_for( $kind, self::place_from_address( $address ), null !== $two ? ZSCH_PV_Test::test_mark() : '' ),
			'location'          => $address,
			'body'              => self::body_for( self::fact( $bundle, array( 'code' ) ), $note ),
			'start_local'       => $when['start_local'],
			'end_local'         => $when['end_local'],
			'time_zone'         => self::tz()->getName(),
			'calendar_scope'    => 'shared',
			'busy_status'       => 'busy',
			'color'             => '',
			'owner_id'          => $crew[0],
			'client_request_id' => $request_id,
			'_source'           => 'book',
		);
		$origin  = array( 'ns' => $ns, 'ref_id' => $ref );
		$server  = array( 'visit_kind' => $kind, 'participant_user_ids' => array_slice( $crew, 1 ) );
		$res     = null !== $two
			? ZSCH_PV_Test::create( $actor_id, $data, $pv, $origin, $server )   // the only writer of the test mark
			: ZSCH_Appointments::create( $actor_id, $data, $origin, $server );
		if ( is_wp_error( $res ) ) {
			return self::fail( $res->get_error_message() );
		}
		if ( empty( $res['success'] ) || empty( $res['id'] ) ) {
			return self::fail( (string) ( $res['error'] ?? __( 'The visit could not be booked. Try again in a minute.', 'zorderz' ) ) );
		}
		Zsch_Intake::release( $token, $actor_id );

		$hint = self::hint_of( $bundle );
		self::log_choice( array(
			'actor'      => $actor_id,
			'kind'       => $kind,
			'project_id' => 'project' === $ns ? $ref : null,
			'shown'      => self::clean_shown( $in['shown'] ?? null ),
			'chosen'     => array( 'date' => $when['date'], 'start' => $when['start'], 'end' => $when['end'], 'crew' => $crew ),
			'hint'       => $hint ? array( 'date' => $hint['date'], 'time' => $hint['start'], 'assignee' => $hint['assignee_user_id'] ) : null,
			'moved_from' => null,
		) );

		$out             = self::answer( ZSCH_Appointments::get_raw( (int) $res['id'] ), $actor_id, 'project' === $ns ? $ref : '' );
		$out['warnings'] = (array) ( $res['warnings'] ?? array() );
		return $out;
	}

	/**
	 * Move a visit: another day or other times, and its helpers. The lead stays
	 * the lead. Handing a visit to somebody else is a cancel and a new booking:
	 * the lead's mailbox holds its copy, and a change of owner would leave that
	 * copy behind.
	 */
	public static function move( $actor_id, $id, array $in ): array {
		$actor_id = (int) $actor_id;
		$row      = ZSCH_Appointments::get_raw( (int) $id );
		if ( ! $row || ! empty( $row['deleted_at'] ) ) {
			return self::fail( self::gone() );
		}
		$two = self::test_two( self::row_pv( $row ) );
		if ( null !== $two && ! in_array( $actor_id, $two, true ) ) {
			return self::fail( self::w_crew() );
		}
		if ( ! ZSCH_Appointments::can_view( $actor_id, $row ) ) {
			return self::fail( self::gone() );
		}
		if ( ! self::may_move( $actor_id, $row ) ) {
			return self::fail( __( 'You can\'t move this visit.', 'zorderz' ) );
		}
		if ( self::repeats( $row ) ) {
			return self::fail( __( 'A repeating appointment is changed from the calendar.', 'zorderz' ) );
		}
		if ( ! self::is_team_member( (int) $row['owner_user_id'] ) ) {
			return self::fail( self::lead_gone() );
		}
		$crew = self::clean_ids( $in['crew'] ?? array() );
		$crew = $crew ? $crew : self::crew_of( $row );
		if ( null !== $two && array() !== array_diff( $crew, $two ) ) {
			return self::fail( self::w_crew() );
		}
		if ( (int) $crew[0] !== (int) $row['owner_user_id'] ) {
			return self::fail( __( 'To hand this visit to someone else, cancel it and book again.', 'zorderz' ) );
		}
		$err = self::check_crew( $actor_id, array_diff( $crew, array_slice( self::crew_of( $row ), 1 ) ), (int) $row['owner_user_id'] );   // whoever is on it already may stay on it
		if ( '' !== $err ) {
			return self::fail( $err );
		}
		$before = self::row_local( $row );
		// Only who goes is changed: the time the visit has is neither judged nor written, on whatever minute it stands.
		$stays = array_values( $before ) === array( $in['date'] ?? '', $in['start'] ?? '', $in['end'] ?? '' );
		$when  = $stays ? $before : self::check_when( $in['date'] ?? '', $in['start'] ?? '', $in['end'] ?? '' );
		if ( is_string( $when ) ) {
			return self::fail( $when );
		}

		/* translators: %s: day and times */
		$moved = self::moved_meanwhile( $row, $in['was'] ?? null, __( 'Somebody moved this visit just now: it is on %s. Press Move again if yours is right.', 'zorderz' ) );
		if ( $moved ) {
			return $moved;
		}
		$res = $stays ? array( 'success' => true ) : ZSCH_Appointments::update( $actor_id, (int) $row['id'], array(
			'start_local' => $when['start_local'],
			'end_local'   => $when['end_local'],
			'time_zone'   => self::tz()->getName(),
			'_source'     => 'book',
		) );
		if ( empty( $res['success'] ) ) {
			return self::refused( $res, __( 'The visit could not be moved. Try again in a minute.', 'zorderz' ) );
		}

		// Helpers: add the new, take off the gone. The lead is never a row.
		if ( class_exists( 'ZSCH_Participants' ) ) {
			$want = array_slice( $crew, 1 );
			$have = ZSCH_Participants::user_ids_for( (int) $row['id'] );
			$add  = array_values( array_diff( $want, $have ) );
			if ( $add ) {
				ZSCH_Participants::add( $actor_id, (int) $row['id'], $add );
			}
			foreach ( array_diff( $have, $want ) as $gone ) {
				ZSCH_Participants::remove( $actor_id, (int) $row['id'], (int) $gone );
			}
		}

		$out = self::answer( ZSCH_Appointments::get_raw( (int) $row['id'] ), $actor_id, '', true );
		self::log_choice( array(
			'actor'      => $actor_id,
			'kind'       => self::kind_of_row( $row ),
			'project_id' => $out['appointment']['project_id'] ?? null,
			'shown'      => self::clean_shown( $in['shown'] ?? null ),
			'chosen'     => array( 'date' => $when['date'], 'start' => $when['start'], 'end' => $when['end'], 'crew' => $crew ),
			'hint'       => null,
			'moved_from' => $before,
		) );
		$out['warnings'] = (array) ( $res['warnings'] ?? array() );
		return $out;
	}

	public static function cancel( $actor_id, $id ): array {
		$actor_id = (int) $actor_id;
		$row      = ZSCH_Appointments::get_raw( (int) $id );
		if ( ! $row || ! empty( $row['deleted_at'] ) ) {
			return self::fail( self::gone() );
		}
		$two = self::test_two( self::row_pv( $row ) );
		if ( null !== $two && ! in_array( $actor_id, $two, true ) ) {
			return self::fail( self::w_crew() );
		}
		if ( ! ZSCH_Appointments::can_view( $actor_id, $row ) ) {
			return self::fail( self::gone() );
		}
		if ( ! self::may_move( $actor_id, $row ) ) {
			return self::fail( __( 'You can\'t cancel this visit.', 'zorderz' ) );
		}
		if ( self::repeats( $row ) ) {
			return self::fail( __( 'A repeating appointment is changed from the calendar.', 'zorderz' ) );
		}
		$res = ZSCH_Appointments::delete( $actor_id, (int) $row['id'] );
		if ( empty( $res['success'] ) ) {
			return self::refused( $res, __( 'The visit could not be cancelled. Try again in a minute.', 'zorderz' ) );
		}
		return array( 'success' => true, 'id' => (int) $row['id'] );
	}

	/** A change the calendar did not make, with its sentence and the code a screen acts on ("ask for another time"). */
	private static function refused( array $res, string $else ): array {
		return self::fail( (string) ( $res['error'] ?? $else ) ) + ( ! empty( $res['code'] ) ? array( 'code' => (string) $res['code'] ) : array() );
	}

	/**
	 * Somebody else moved the visit while a sheet stood open: said once, with where it is now, and a second press is meant.
	 * Null when it stands where the sheet showed it.
	 *
	 * @param mixed  $was  'Y-m-d HH:MM HH:MM' as the sheet had it
	 * @param string $says the sentence, with %s for the day and times
	 */
	public static function moved_meanwhile( array $row, $was, string $says ): ?array {
		$l   = self::row_local( $row );
		$now = $l['date'] . ' ' . $l['start'] . ' ' . $l['end'];
		if ( ! is_string( $was ) || '' === $was || $was === $now ) {
			return null;
		}
		return self::fail( sprintf( $says, ZSCH_Visits::day_label( $l['date'] ) . ', ' . ZSCH_Visits::range_label( $l['start'], $l['end'] ) ) ) + array( 'was' => $now );
	}

	/* ── the board ────────────────────────────────────────────────────── */

	/**
	 * The week, by person.
	 *
	 * What a viewer may see is ZSCH_Appointments::query()'s decision. On top of it,
	 * one rule: another person's PERSONAL appointment is shown as busy time only.
	 * On a board everyone reads, what it is is that person's business; when it is
	 * is the team's. The shared device is shown visits and nothing about anyone's
	 * own calendar, and no work list.
	 *
	 * `needs_day` is null when no app answers what still needs a visit, so the page
	 * says nothing about it rather than that nothing is left.
	 */
	public static function board( $viewer_id, $start = '', $days = 7 ): array {
		$viewer_id = (int) $viewer_id;
		$days      = max( 1, min( 14, (int) $days ) );
		$today     = new DateTime( 'today', self::tz() );
		$first     = self::parse_date( (string) $start );
		if ( null === $first ) {
			$first = clone $today;
			$first->modify( '-' . ( ( (int) $first->format( 'w' ) - self::week_start() + 7 ) % 7 ) . ' days' );
		}
		$dates    = array();
		$days_out = array();
		for ( $i = 0, $d = clone $first; $i < $days; $i++, $d->modify( '+1 day' ) ) {
			$dates[]    = $d->format( 'Y-m-d' );
			$days_out[] = array( 'date' => $d->format( 'Y-m-d' ), 'label' => ZSCH_Visits::day_label( $d->format( 'Y-m-d' ) ) );
		}
		$last      = $dates[ count( $dates ) - 1 ];
		$win_start = self::local_to_utc( $dates[0] . ' 00:00:00' );
		$win_end   = self::local_to_utc( $last . ' 23:59:59' );
		$read_only = zsch_user_is_read_only( $viewer_id );

		$people = array();
		foreach ( class_exists( 'ZSCH_Availability' ) ? ZSCH_Availability::team_members() : array() as $m ) {
			$people[] = self::board_person( (int) $m['user_id'], (string) $m['name'], $viewer_id );
		}
		$ids = array_column( $people, 'user_id' );   // the team: whoever is added below has a row for the visit alone

		$rows   = ZSCH_Appointments::query( $viewer_id, $win_start, $win_end, array( 'scope' => 'all', 'rights' => true ) );
		$seen   = array();
		$shown  = array();
		$busy   = array();
		$visits = array();
		foreach ( $rows as $r ) {
			$owner = (int) $r['owner_user_id'];
			$crew  = array_values( array_unique( array_merge( array( $owner ), array_map( 'intval', (array) ( $r['participant_ids'] ?? array() ) ) ) ) );
			$seen[ (int) $r['id'] ] = true;
			if ( ! empty( $r['busy_only'] ) || ( 'personal' === (string) $r['scope'] && ! in_array( $viewer_id, $crew, true ) ) ) {
				$busy = array_merge( $busy, self::crew_busy( $crew, $r ) );
				continue;
			}
			$shown[] = array( $r, $owner, $crew );
			// Whoever a visit names has a row this week, also when they left or have no Schedule any more: it is still somebody's to see to.
			foreach ( array_diff( $crew, array_column( $people, 'user_id' ) ) as $uid ) {
				$u        = get_userdata( $uid );
				$people[] = self::board_person( $uid, $u ? (string) $u->display_name : __( 'Someone who left', 'zorderz' ), $viewer_id ) + array( 'former' => true ) + ( $u ? array() : array( 'gone' => true ) ); // no name any more: the words are kept whole
			}
		}
		// Nobody is asked what a busy-only row is linked to.
		$links = $shown ? self::links_for( array_values( array_unique( array_map( static function ( $x ) {
			return (int) $x[0]['id'];
		}, $shown ) ) ), $viewer_id ) : array();
		$jobs = self::jobs_for( array_map( static function ( $x ) { return (int) $x[0]['id']; }, $shown ), $viewer_id );
		foreach ( $shown as list( $r, $owner, $crew ) ) {
			$link  = $links[ (int) $r['id'] ] ?? null;
			$place = self::link_place( $link );
			$visit = array(
				'id'           => (int) $r['id'],
				'owner_id'     => $owner,
				'crew'         => $crew,
				/* A visit linked to a Project is named by its street and town, never by
				 * its stored title, which the full editor may have filled with a
				 * customer's name. Any other shared appointment keeps its title, as the
				 * month shows it. */
				'kind'         => self::kind_of_row( array( 'title' => (string) $r['title'], 'visit_kind' => (string) ( $r['kind'] ?? '' ) ), $link ),
				'title'        => '' !== $place ? $place : self::place_of_title( (string) $r['title'] ),
				'project_id'   => $link ? (string) $link['project_id'] : null,
				'project_code' => $link ? (string) ( $link['code'] ?? '' ) : null,
				'job_id'       => $jobs[ (int) $r['id'] ] ?? 0,
				'can_move'     => ! $read_only && empty( $r['repeats'] ) && empty( $r['is_instance'] ) && empty( $r['is_override'] ) && ! empty( $r['can_edit'] ) && empty( $r['time']['stays'] ),
				'test'         => ! empty( $r['test_visit'] ),   // only the two it is for are ever told
			) + (array) ( $r['time'] ?? array() );   // whether this person asks about its time, and what is asked
			// One card a day for an appointment that runs over midnight.
			foreach ( self::busy_rows( 0, (string) $r['start_utc'], (string) $r['end_utc'], ! empty( $r['is_all_day'] ) ) as $part ) {
				unset( $part['user_id'] );
				if ( in_array( $part['date'], $dates, true ) ) {
					$visits[] = $visit + $part;
				}
			}
		}

		if ( ! $read_only && $ids ) {
			/* Appointments this viewer may not see still take their people's time, as
			 * the booking sheet already says when one of them is picked. */
			$hidden = array_filter( ZSCH_Appointments::busy_rows_for( $ids, $win_start, $win_end ), static function ( $r ) use ( $seen ) {
				return ! isset( $seen[ (int) $r['id'] ] );
			} );
			$on     = $hidden && class_exists( 'ZSCH_Participants' ) ? ZSCH_Participants::map_for( array_column( $hidden, 'id' ) ) : array();
			foreach ( $hidden as $r ) {
				$crew = array_unique( array_merge( array( (int) $r['owner_user_id'] ), $on[ (int) $r['id'] ] ?? array() ) );
				$busy = array_merge( $busy, self::crew_busy( array_intersect( $crew, $ids ), $r ) );
			}
			$outside = self::outside_busy( $ids, $win_start, $win_end );
			$busy    = array_merge( $busy, $outside['busy'], array_map( static function ( $b ) {
				return $b + array( 'off' => true );   // a whole day somebody marked busy is a day off
			}, $outside['off'] ) );
		}
		$busy = array_values( array_filter( $busy, static function ( $b ) use ( $dates, $ids ) {
			return in_array( $b['date'], $dates, true ) && in_array( (int) $b['user_id'], $ids, true );
		} ) );

		$work = $read_only ? array( 'needs_day' => array(), 'hints' => array() ) : self::work_list( $viewer_id, $dates );
		return array(
			'success'         => true,
			'start'           => $dates[0],
			'today'           => $today->format( 'Y-m-d' ),
			'days'            => $days_out,
			'people'          => $people,
			'visits'          => $visits,
			'busy'            => $busy,
			'hints'           => $work['hints'],
			'needs_day'       => $work['needs_day'],
			'can_book'        => ! $read_only,
			'can_search'      => ! $read_only && self::projects_there(),
			'can_book_others' => ! $read_only && self::is_booker( $viewer_id ),
			'read_only'       => $read_only,
		);
	}

	/** One row of the board. */
	private static function board_person( int $uid, string $name, int $viewer_id ): array {
		$who = self::who( $uid );
		return array(
			'user_id'  => $uid,
			'name'     => $name,
			'initials' => $who['initials'],
			'color'    => $who['color'],
			'me'       => $uid === $viewer_id,
		);
	}

	/**
	 * Sold work with no visit, and the days suggested for some of it that fall in
	 * the shown week and nobody has set aside.
	 *
	 * @return array{needs_day:array|null,hints:array}
	 */
	private static function work_list( int $viewer_id, array $dates ): array {
		if ( function_exists( 'has_filter' ) && ! has_filter( 'zsch_board_needs_day' ) ) {
			return array( 'needs_day' => null, 'hints' => array() );
		}
		$list      = apply_filters( 'zsch_board_needs_day', array(), $viewer_id, array( 'from' => $dates[0], 'to' => $dates[ count( $dates ) - 1 ] ) );
		$dismissed = self::dismissed();
		$needs     = array();
		$hints     = array();
		foreach ( is_array( $list ) ? $list : array() as $item ) {
			$pid = is_array( $item ) ? self::clean_ref( $item['project_id'] ?? '' ) : '';
			if ( '' === $pid ) {
				continue;
			}
			$entry = array( 'project_id' => $pid );
			foreach ( array( 'code', 'street', 'city', 'kind_label', 'sold_on' ) as $k ) {
				$entry[ $k ] = is_scalar( $item[ $k ] ?? '' ) ? sanitize_text_field( (string) ( $item[ $k ] ?? '' ) ) : '';
			}
			$sold                = self::parse_date( substr( $entry['sold_on'], 0, 10 ) );
			$entry['sold_on']    = $sold ? $sold->format( 'Y-m-d' ) : '';
			$entry['sold_label'] = $sold ? ZSCH_Visits::day_label( $entry['sold_on'] ) : '';
			$entry['stage']      = self::KIND_VISIT === ( $item['stage'] ?? '' ) ? self::KIND_VISIT : self::KIND_INSTALL;
			$needs[]             = $entry;

			$h    = is_array( $item['hint'] ?? null ) ? $item['hint'] : array();
			$date = (string) ( $h['date'] ?? '' );
			if ( '' === $date || ! in_array( $date, $dates, true ) || ( $dismissed[ $pid ]['date'] ?? '' ) === $date ) {
				continue;   // a day somebody set aside stays away; another day for the same job shows again
			}
			$at      = ZSCH_Visits::minutes_of( $h['time'] ?? '' );
			$hints[] = array(
				'project_id'       => $pid,
				'code'             => $entry['code'],
				'street'           => $entry['street'],
				'city'             => $entry['city'],
				'date'             => $date,
				'start'            => null !== $at ? ZSCH_Visits::hhmm( $at ) : '',
				'end'              => '',
				'assignee_user_id' => (int) ( $h['assignee_user_id'] ?? 0 ),
				'basis'            => is_scalar( $h['basis'] ?? '' ) ? sanitize_text_field( (string) ( $h['basis'] ?? '' ) ) : '',
			);
		}
		return array( 'needs_day' => $needs, 'hints' => $hints );
	}

	/** "Not right" on a suggested day: hidden for everyone until another day is suggested. */
	public static function dismiss_hint( $actor_id, $project_id, $date ): array {
		$actor_id   = (int) $actor_id;
		$project_id = self::clean_ref( $project_id );
		if ( ! self::is_booker( $actor_id ) ) {
			return self::fail( __( 'Only somebody who books for others can set a suggestion aside.', 'zorderz' ) );
		}
		$day = self::parse_date( (string) $date );
		if ( '' === $project_id || null === $day ) {
			return self::fail( __( 'Which suggestion?', 'zorderz' ) );
		}
		$all = self::dismissed();
		unset( $all[ $project_id ] );   // the newest last, so the oldest fall off the end
		$all[ $project_id ] = array( 'by' => $actor_id, 'at' => gmdate( 'Y-m-d H:i:s' ), 'date' => $day->format( 'Y-m-d' ) );
		if ( count( $all ) > self::DISMISS_MAX ) {
			$all = array_slice( $all, -self::DISMISS_MAX, null, true );
		}
		update_option( self::DISMISS_OPTION, $all, false );
		return array( 'success' => true, 'project_id' => $project_id, 'date' => $day->format( 'Y-m-d' ) );
	}

	private static function dismissed(): array {
		$v = get_option( self::DISMISS_OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	/* ── which job? ───────────────────────────────────────────────────── */

	/**
	 * Projects this person may act on that match a few words: the customer, the
	 * street or the Project's code. Jobs' own search is asked when it has one;
	 * otherwise its list is read and matched here.
	 *
	 * @return array{success:bool,available:bool,results:array}
	 */
	public static function find_projects( $viewer_id, $q ): array {
		$viewer_id = (int) $viewer_id;
		$q         = trim( sanitize_text_field( is_scalar( $q ) ? (string) $q : '' ) );
		$there     = self::projects_there();
		$rows      = array();
		// Under two characters every Project matches, which is the whole list and not a search.
		if ( $there && $viewer_id > 0 && self::length( $q ) >= 2 ) {
			$rows = is_callable( array( 'ZJOB_Appointment_Link', 'search' ) )
				? (array) ZJOB_Appointment_Link::search( $q, $viewer_id )
				: self::match_projects( $viewer_id, $q );
		}
		return array( 'success' => true, 'available' => $there, 'results' => self::project_rows( array_slice( $rows, 0, 12 ) ) );
	}

	/** Jobs' search rows as the pages get them: { id, code, name, address, appointment_id }. A row without an id is dropped. */
	public static function project_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$id = is_array( $r ) ? self::clean_ref( $r['id'] ?? '' ) : '';
			if ( '' === $id ) {
				continue;
			}
			$out[] = array(
				'id'             => $id,
				'code'           => sanitize_text_field( (string) ( $r['code'] ?? '' ) ),
				'name'           => sanitize_text_field( (string) ( $r['customer_name'] ?? '' ) ),
				'address'        => sanitize_text_field( (string) ( $r['customer_address'] ?? '' ) ),
				'appointment_id' => max( 0, (int) ( $r['appointment_id'] ?? 0 ) ),
			);
		}
		return $out;
	}

	/** Is there a Projects app whose jobs can be searched? */
	private static function projects_there(): bool {
		return class_exists( 'ZJOB_Appointment_Link' ) || class_exists( 'ZJOB_Project' );
	}

	/** The Projects Jobs lists for this viewer (its own scope), matched on their code, then on their jobs' customer. */
	private static function match_projects( int $viewer_id, string $q ): array {
		if ( ! is_callable( array( 'ZJOB_Project', 'list_for' ) ) || ! is_callable( array( 'ZJOB_Project', 'jobs_for' ) ) ) {
			return array();
		}
		$out  = array();
		$read = 0;
		foreach ( (array) ZJOB_Project::list_for( $viewer_id, array( 'limit' => 200 ) ) as $p ) {
			$id   = (string) ( $p['id'] ?? '' );
			$code = (string) ( $p['human_code'] ?? '' );
			$hit  = '' !== $code && false !== stripos( $code, $q );
			if ( '' === $id || ( ! $hit && $read >= self::SEARCH_READS ) ) {
				continue;
			}
			$read++;
			$job  = array();
			foreach ( (array) ZJOB_Project::jobs_for( $id ) as $j ) {
				$is  = false !== stripos( implode( "\n", array( (string) ( $j['customer_name'] ?? '' ), (string) ( $j['customer_business'] ?? '' ), (string) ( $j['customer_address'] ?? '' ) ) ), $q );
				$job = $job ? $job : (array) $j;
				if ( $is ) {
					$job = (array) $j;
					$hit = true;
					break;
				}
			}
			if ( $hit ) {
				$out[ $id ] = array(
					'id'               => $id,
					'code'             => $code,
					'customer_name'    => (string) ( $job['customer_name'] ?? '' ),
					'customer_address' => (string) ( $job['customer_address'] ?? '' ),
				);
			}
			if ( count( $out ) >= 12 ) {
				break;
			}
		}
		$booked = ( $out && is_callable( array( 'ZJOB_Appointment_Link', 'appointments_for' ) ) )
			? (array) ZJOB_Appointment_Link::appointments_for( array_map( 'strval', array_keys( $out ) ) )
			: array();
		foreach ( $out as $id => $r ) {
			$out[ $id ]['appointment_id'] = (int) ( $booked[ $id ] ?? 0 );
		}
		return array_values( $out );
	}

	/* ── what the sheet proposed, and what was chosen ─────────────────── */

	/**
	 * Keep what the sheet first proposed beside what the person chose. Dates, times
	 * and ids only: no address and no name. Shown on the settings page as how often
	 * the proposal was kept (suggestion_stats()).
	 */
	private static function log_choice( array $entry ): void {
		$log   = self::choices();
		$log[] = array(
			'at'         => gmdate( 'Y-m-d H:i:s' ),
			'actor'      => (int) ( $entry['actor'] ?? 0 ),
			'kind'       => (string) ( $entry['kind'] ?? '' ),
			'project_id' => $entry['project_id'] ?? null,
			'shown'      => $entry['shown'] ?? null,
			'chosen'     => $entry['chosen'] ?? null,
			'hint'       => $entry['hint'] ?? null,
			'moved_from' => $entry['moved_from'] ?? null,
		);
		update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_MAX ), false );
	}

	public static function choices(): array {
		$v = get_option( self::LOG_OPTION, array() );
		return is_array( $v ) ? array_values( $v ) : array();
	}

	/** Of the visits booked from a sheet that proposed a time: how many, and how many kept it. */
	public static function suggestion_stats(): array {
		$booked = 0;
		$kept   = 0;
		foreach ( self::choices() as $c ) {
			$s = $c['shown'] ?? null;
			if ( ! is_array( $s ) || '' === (string) ( $s['date'] ?? '' ) || ! empty( $c['moved_from'] ) ) {
				continue;
			}
			$booked++;
			$kept += ( $s['date'] === ( $c['chosen']['date'] ?? '' ) && $s['start'] === ( $c['chosen']['start'] ?? '' ) ) ? 1 : 0;
		}
		return array( 'booked' => $booked, 'kept' => $kept );
	}

	/* ── REST ─────────────────────────────────────────────────────────── */

	public static function rest_options( $req ) {
		return self::hidden() ? self::not_available() : self::respond( self::options( get_current_user_id(), (string) $req['ns'], (string) $req['ref'], (int) $req['appt'] ) );
	}

	public static function rest_days( $req ) {
		if ( self::hidden() ) {
			return self::not_available();
		}
		$ids   = is_array( $req['user_ids'] ) ? $req['user_ids'] : explode( ',', (string) $req['user_ids'] );
		$count = (int) $req['count'];
		return self::respond( self::days( get_current_user_id(), $ids, (string) $req['from'], $count > 0 ? $count : 10, (int) $req['exclude'] ) );
	}

	public static function rest_book( $req ) {
		$in = array();
		foreach ( array( 'token', 'date', 'start', 'end', 'crew', 'note', 'client_request_id', 'shown' ) as $k ) {
			$in[ $k ] = $req[ $k ];
		}
		return self::write( static function ( $uid ) use ( $in ) {
			return self::book( $uid, $in );
		} );
	}

	public static function rest_move( $req ) {
		$id = (int) $req['id'];
		$in = array();
		foreach ( array( 'date', 'start', 'end', 'crew', 'shown', 'was' ) as $k ) {
			$in[ $k ] = $req[ $k ];
		}
		return self::write( static function ( $uid ) use ( $id, $in ) {
			return self::move( $uid, $id, $in );
		} );
	}

	public static function rest_cancel( $req ) {
		$id = (int) $req['id'];
		return self::write( static function ( $uid ) use ( $id ) {
			return self::cancel( $uid, $id );
		} );
	}

	public static function rest_board( $req ) {
		$days = (int) $req['days'];
		return self::hidden() ? self::not_available() : self::respond( self::board( get_current_user_id(), (string) $req['start'], $days > 0 ? $days : 7 ) );
	}

	public static function rest_dismiss( $req ) {
		return self::hidden() ? self::not_available() : self::respond( self::dismiss_hint( get_current_user_id(), (string) $req['project_id'], (string) $req['date'] ) );
	}

	public static function rest_search( $req ) {
		return self::hidden() ? self::not_available() : self::respond( self::find_projects( get_current_user_id(), $req['q'] ) );
	}

	/** One read, for the person who is signed in. */
	public static function read( callable $work ) {
		return self::hidden() ? self::not_available() : self::respond( $work( get_current_user_id() ) );
	}

	/** One booking write: hidden, then the hourly limit, then the work. */
	public static function write( callable $work ) {
		if ( self::hidden() ) {
			return self::not_available();
		}
		$uid  = get_current_user_id();
		$wait = self::wait_for( $uid );
		if ( $wait > 0 ) {
			return new WP_Error( 'zsch_rate_limited', self::too_many( $wait ), array( 'status' => 429, 'retry_after' => $wait ) );
		}
		return self::respond( $work( $uid ) );
	}

	/** Count one booking write for this person; the seconds to wait when the hour's are used up, else 0. */
	public static function wait_for( int $uid ): int {
		$window = 3600;
		$k      = 'zsch_rl_book_' . $uid . '_' . (int) floor( time() / $window );
		$n      = (int) get_transient( $k );
		if ( $n >= self::WRITES_AN_HOUR ) {
			return max( 1, $window - ( time() % $window ) );
		}
		set_transient( $k, $n + 1, $window + 5 );
		return 0;
	}

	public static function too_many( int $wait ): string {
		/* translators: %d: minutes */
		return sprintf( _n( 'Too many requests. Try again in %d minute.', 'Too many requests. Try again in %d minutes.', (int) ceil( $wait / 60 ), 'zorderz' ), (int) ceil( $wait / 60 ) );
	}

	private static function respond( array $res ) {
		return rest_ensure_response( $res );   // a refusal is a 200 with success:false and one sentence, as the app's other routes answer
	}

	private static function hidden(): bool {
		return class_exists( 'ZSCH_Widget' ) && ! ZSCH_Widget::should_render();
	}

	private static function not_available() {
		return new WP_Error( 'zsch_unavailable', __( 'Not available.', 'zorderz' ), array( 'status' => 404 ) );
	}

	/* ── pieces ───────────────────────────────────────────────────────── */

	private static function fail( string $why ): array {
		return array( 'success' => false, 'error' => '' !== $why ? $why : __( 'That could not be booked from here.', 'zorderz' ) );
	}

	private static function gone(): string {
		return __( 'That visit is not there any more.', 'zorderz' );
	}

	/** Why a visit cannot be moved whose lead left, or has no Schedule any more: it stays its lead's, and nobody can be sent in their place. */
	public static function lead_gone(): string {
		return __( 'Whoever it was booked for is no longer on the Schedule. Cancel it, and book it again for somebody else.', 'zorderz' );
	}

	private static function expired(): string {
		return __( 'This booking sheet has expired. Close it and press Book again.', 'zorderz' );
	}

	/** Why a second visit is refused, naming the first when this person may see it. */
	private static function already_booked( int $appt_id, int $viewer_id ): string {
		$row = ZSCH_Appointments::get_raw( $appt_id );
		if ( $row && ZSCH_Appointments::can_view( $viewer_id, $row ) ) {
			$l = self::row_local( $row );
			/* translators: 1: day, 2: times */
			return sprintf( __( 'This job already has a visit booked for %1$s, %2$s. Move that one instead.', 'zorderz' ), ZSCH_Visits::day_label( $l['date'] ), ZSCH_Visits::range_label( $l['start'], $l['end'] ) );
		}
		return __( 'This job already has a visit booked. Move that one instead.', 'zorderz' );
	}

	/**
	 * The two a test visit or a test Project's bundle is for, or null when $pv is
	 * 0: not a test one, and nothing changes. Without ZSCH_PV_Test: nobody.
	 *
	 * @return int[]|null
	 */
	private static function test_two( $pv ): ?array {
		$pv = (int) $pv;
		if ( $pv <= 0 ) {
			return null;
		}
		return class_exists( 'ZSCH_PV_Test' ) ? ZSCH_PV_Test::two( $pv ) : array();
	}

	private static function row_pv( array $row ): int {
		return class_exists( 'ZSCH_PV_Test' ) ? ZSCH_PV_Test::of( $row ) : max( 0, (int) ( $row['pv_test'] ?? 0 ) );
	}

	private static function w_crew(): string {
		return class_exists( 'ZSCH_PV_Test' ) ? ZSCH_PV_Test::w_crew() : self::not_that_person();
	}

	/** The sheet's people whose ids are in $ids, in the same order. */
	private static function only( array $people, array $ids ): array {
		return array_values( array_filter( $people, static function ( $p ) use ( $ids ) {
			return in_array( (int) ( $p['user_id'] ?? 0 ), $ids, true );
		} ) );
	}

	private static function repeats( array $row ): bool {
		return '' !== trim( (string) ( $row['rrule'] ?? '' ) ) || '' !== trim( (string) ( $row['series_uid'] ?? '' ) );
	}

	/** One answer shape for a booking, a booking sent again, and a move. */
	private static function answer( $row, int $viewer_id, string $project_id = '', bool $moved = false ): array {
		if ( ! is_array( $row ) ) {
			return self::fail( $moved ? __( 'The visit may have been moved. Look at the week before you try again.', 'zorderz' ) : __( 'The visit may have been booked. Look at the week before you try again.', 'zorderz' ) );
		}
		$local = self::row_local( $row );
		$who   = array();
		foreach ( self::crew_of( $row ) as $uid ) {
			$u     = get_userdata( $uid );
			$who[] = array( 'user_id' => $uid, 'initials' => self::who( $uid )['initials'], 'name' => $u ? (string) $u->display_name : '' );
		}
		$link = self::link_for( (int) $row['id'], $viewer_id );
		return array(
			'success'     => true,
			'appointment' => array(
				'id'         => (int) $row['id'],
				'date'       => $local['date'],
				'start'      => $local['start'],
				'end'        => $local['end'],
				'crew'       => $who,
				'title'      => (string) $row['title'],
				'kind'       => self::kind_of_row( $row, $link ),
				'project_id' => $link ? (string) $link['project_id'] : ( '' !== $project_id ? $project_id : null ),
			),
			'line'        => self::line( $local, array_column( $who, 'initials' ), $moved ),
			'moved'       => $moved,
			'warnings'    => array(),
		);
	}

	/** "Booked Fri Nov 27, 2 to 4 PM · AL, JO", or "Moved to …". */
	public static function line( array $local, array $who, bool $moved = false ): string {
		$when = ZSCH_Visits::day_label( (string) $local['date'] ) . ', ' . ZSCH_Visits::range_label( (string) $local['start'], (string) $local['end'] );
		$line = $moved
			/* translators: %s: day and times */
			? sprintf( __( 'Moved to %s', 'zorderz' ), $when )
			/* translators: %s: day and times */
			: sprintf( __( 'Booked %s', 'zorderz' ), $when );
		$who = array_filter( array_map( 'strval', $who ), 'strlen' );
		return $who ? $line . ' · ' . implode( ', ', $who ) : $line;
	}

	/**
	 * What each appointment is linked to, for this viewer: [ id => { project_id,
	 * code, street, city, kind } ]. Only well-formed answers about the ids asked.
	 */
	private static function links_for( array $ids, int $viewer_id ): array {
		$m   = apply_filters( 'zsch_board_appointment_projects', array(), $ids, $viewer_id );
		$out = array();
		foreach ( is_array( $m ) ? $m : array() as $id => $l ) {
			$pid = is_array( $l ) ? self::clean_ref( $l['project_id'] ?? '' ) : '';
			if ( '' !== $pid && in_array( (int) $id, $ids, true ) ) {
				$l['project_id']  = $pid;
				$out[ (int) $id ] = $l;
			}
		}
		return $out;
	}

	/**
	 * The job an appointment is the time of, where one person runs everything: [ appointment id => job id ]. A press on it then
	 * opens the job (who, where, what to do next) and not a calendar's form. Nobody answers for a team.
	 */
	public static function jobs_for( array $ids, int $viewer_id ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids || ! has_filter( 'zsch_appointment_jobs' ) ) {
			return array();
		}
		/**
		 * @param array $jobs [ appointment id => job id ]
		 * @param int[] $ids
		 * @param int   $viewer_id
		 */
		$m = apply_filters( 'zsch_appointment_jobs', array(), $ids, $viewer_id );
		return array_intersect_key( array_filter( array_map( 'intval', is_array( $m ) ? $m : array() ) ), array_flip( $ids ) );
	}

	private static function link_for( int $appt_id, int $viewer_id ): ?array {
		return self::links_for( array( $appt_id ), $viewer_id )[ $appt_id ] ?? null;
	}

	/** The Project one appointment is linked to, for this viewer; '' when none or nobody can say. */
	public static function project_for( $appt_id, $viewer_id ): string {
		$l = (int) $appt_id > 0 ? self::link_for( (int) $appt_id, (int) $viewer_id ) : null;
		return $l ? (string) $l['project_id'] : '';
	}

	/**
	 * A visit's kind: 'install', 'visit', or 'other' for an appointment that is
	 * not a booked visit. What it is linked as says it first, then the row's own
	 * mark, then a title in Core's words.
	 */
	public static function kind_of_row( array $row, $link = null ): string {
		foreach ( array( is_array( $link ) ? ( $link['kind'] ?? '' ) : '', $row['visit_kind'] ?? '' ) as $k ) {
			if ( self::KIND_INSTALL === $k || self::KIND_VISIT === $k ) {
				return $k;
			}
		}
		return self::kind_of_title( (string) ( $row['title'] ?? '' ) );
	}

	/** Is this a booked visit's title, in Core's words or the business's? */
	public static function is_booking_title( $title ): bool {
		return 'other' !== self::kind_of_title( $title );
	}

	public static function kind_of_title( $title ): string {
		$title = (string) $title;
		foreach ( self::title_heads() as $kind => $heads ) {
			foreach ( $heads as $head ) {
				if ( $title === $head || 0 === strpos( $title, $head . ' · ' ) ) {
					return $kind;
				}
			}
		}
		return 'other';
	}

	/** The words a booked visit's title may start with, per kind. */
	private static function title_heads(): array {
		return array(
			self::KIND_VISIT   => array_unique( array( ZSCH_Visits::label( self::KIND_VISIT ), rtrim( self::PREFIX_VISIT, ' ·' ) ) ),
			self::KIND_INSTALL => array_unique( array( ZSCH_Visits::label( self::KIND_INSTALL ), rtrim( self::PREFIX_INSTALL, ' ·' ) ) ),
		);
	}

	/** "Install · 12 Sample Street, Springfield" as "12 Sample Street, Springfield"; any other title as it is. */
	private static function place_of_title( string $title ): string {
		foreach ( self::title_heads() as $heads ) {
			foreach ( $heads as $head ) {
				if ( 0 === strpos( $title, $head . ' · ' ) ) {
					return trim( substr( $title, strlen( $head . ' · ' ) ) );
				}
			}
		}
		return $title;
	}

	/** "Install · 12 Sample Street, Springfield". Street and town only, never a name; a test visit ends with the test mark. */
	public static function title_for( $kind, array $place, string $mark = '' ): string {
		$where = trim( $place['street'] . ( '' !== $place['city'] ? ', ' . $place['city'] : '' ) );
		$parts = array( ZSCH_Visits::label( self::KIND_VISIT === $kind ? self::KIND_VISIT : self::KIND_INSTALL ), $where, $mark );
		return self::cut( implode( ' · ', array_filter( $parts, 'strlen' ) ), 200 );
	}

	private static function body_for( string $code, string $note ): string {
		$line = '' !== $code
			/* translators: %s: Project code */
			? sprintf( __( 'Project %s. Open it in the app.', 'zorderz' ), $code )
			: __( 'Open the Project in the app.', 'zorderz' );
		return '' !== trim( $note ) ? $line . "\n\n" . trim( $note ) : $line;
	}

	/** "<street>, <town>" from a Project link, or '' when it names no street. */
	private static function link_place( $link ): string {
		$street = is_array( $link ) ? sanitize_text_field( (string) ( $link['street'] ?? '' ) ) : '';
		$city   = is_array( $link ) ? sanitize_text_field( (string) ( $link['city'] ?? '' ) ) : '';
		return '' === $street ? '' : $street . ( '' !== $city ? ', ' . $city : '' );
	}

	/**
	 * An address as its street and its town: "12 Sample Street, Springfield, NY
	 * 90000" gives "12 Sample Street" and "Springfield". A part that is only a
	 * unit, a region or a postcode is never the town, and a postcode or region
	 * written beside the town is taken off it. An address with no comma is all
	 * street.
	 */
	public static function place_from_address( $address ): array {
		$address = trim( (string) preg_replace( '/\s+/', ' ', (string) $address ) );
		$parts   = array_values( array_filter( array_map( 'trim', explode( ',', $address ) ), 'strlen' ) );
		$street  = $parts[0] ?? '';
		$city    = '';
		$code    = '[A-Z]{0,2}\d[A-Z0-9]{0,4}(?:[ -][A-Z0-9]{2,4})?';   // 90000, 90000-1234, SW1A 1AA, K1A 0B1, 2000
		foreach ( array_slice( $parts, 1 ) as $part ) {
			if ( preg_match( '/^(?:unit|apt\.?|apartment|suite|ste\.?|flat|floor|level|lot|#)\s*[a-z0-9-]*$/i', $part )
				|| preg_match( '/^[A-Z]{2,3}(?: ' . $code . ')?$/', $part )
				|| preg_match( '/^' . $code . '$/', $part ) ) {
				continue;
			}
			$city = trim( (string) preg_replace( array( '/^\d{4,6} /', '/ ' . $code . '$/', '/ [A-Z]{2,3}$/' ), '', $part ) );
			break;
		}
		return array( 'street' => $street, 'city' => $city, 'address' => $address );
	}

	/** The lead first, then the helpers, as ids. */
	private static function crew_of( array $row ): array {
		$crew = array( (int) $row['owner_user_id'] );
		foreach ( class_exists( 'ZSCH_Participants' ) ? ZSCH_Participants::user_ids_for( (int) $row['id'] ) : array() as $uid ) {
			if ( ! in_array( (int) $uid, $crew, true ) ) {
				$crew[] = (int) $uid;
			}
		}
		return $crew;
	}

	/** The lock's name: this site, this reference, this kind. Hashed, to fit the database's 64 characters. */
	private static function book_lock( string $ns, string $ref, string $kind ): string {
		global $wpdb;
		return 'zsch_book_' . md5( (string) $wpdb->prefix . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $ns . '|' . $ref . '|' . $kind );
	}

	/** 1 = held, 0 = somebody else holds it after 5 seconds, null = this database has no such lock. */
	private static function lock_get( string $name ): ?int {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) );
		if ( null === $v || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return '1' === (string) $v ? 1 : ( '0' === (string) $v ? 0 : null );
	}

	private static function lock_release( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/** The live visit this person booked with this key, if the first press already made it. */
	private static function find_booked( int $actor_id, string $request_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . $wpdb->prefix . "zsch_appointments WHERE created_by = %d AND client_request_id = %s AND visit_kind <> '' AND deleted_at IS NULL LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is $wpdb->prefix plus a fixed name; both values are placeholders
			$actor_id,
			$request_id
		), ARRAY_A );
		return is_array( $row ) && $row && ZSCH_Appointments::can_view( $actor_id, $row ) ? $row : null;
	}

	/** A Project's id as it came, when it is one: letters, digits, - and _, at most 64. */
	public static function clean_ref( $ref ): string {
		$ref = is_scalar( $ref ) ? trim( (string) $ref ) : '';
		return preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $ref ) && '0' !== $ref ? $ref : '';
	}

	/** @return int[] positive, each once, at most MAX_CREW, in the order given. */
	public static function clean_ids( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : explode( ',', is_scalar( $raw ) ? (string) $raw : '' ) as $v ) {
			$v = is_scalar( $v ) ? (int) $v : 0;
			if ( $v > 0 && ! in_array( $v, $out, true ) ) {
				$out[] = $v;
			}
			if ( count( $out ) >= self::MAX_CREW ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * '' when this person may send these people, else the sentence. The lead needs
	 * may_book_for(). So does a helper, unless the person booking is the lead: an
	 * installer may bring someone along on their own job. An unknown person and one
	 * who is not theirs to book get the same sentence.
	 */
	private static function check_crew( int $actor_id, array $crew, int $existing_lead = 0 ): string {
		$crew = array_values( $crew );
		if ( ! $crew ) {
			return __( 'Choose who is going.', 'zorderz' );
		}
		$lead = (int) $crew[0];
		if ( $lead === $existing_lead ? ! self::is_team_member( $lead ) : ! self::may_book_for( $actor_id, $lead ) ) {
			return self::not_that_person();
		}
		foreach ( array_slice( $crew, 1 ) as $uid ) {
			if ( ! self::is_team_member( $uid ) || ( $actor_id !== $lead && ! self::may_book_for( $actor_id, $uid ) ) ) {
				return self::not_that_person();
			}
		}
		return '';
	}

	/**
	 * A day with a start and an end, as local times, or the sentence that says
	 * which part is wrong.
	 *
	 * @return array|string
	 */
	public static function check_when( $date, $start, $end ) {
		$day = self::parse_date( is_scalar( $date ) ? (string) $date : '' );
		if ( null === $day ) {
			return __( 'Pick a day.', 'zorderz' );
		}
		$today = new DateTime( 'today', self::tz() );
		if ( $day < $today ) {
			return __( 'That day has passed. Pick today or a later day.', 'zorderz' );
		}
		if ( $day > ( clone $today )->modify( '+' . ZSCH_Visits::ahead_days() . ' days' ) ) {
			return __( 'That day is too far ahead.', 'zorderz' );
		}
		$s = ZSCH_Visits::minutes_of( $start );
		$e = ZSCH_Visits::minutes_of( $end );
		if ( null === $s ) {
			return __( 'Pick a start time.', 'zorderz' );
		}
		if ( null === $e ) {
			return __( 'Pick an end time.', 'zorderz' );
		}
		$t = ZSCH_Visits::times();
		if ( $s < $t['first'] || $e < $t['first'] || $s > $t['last'] || $e > $t['last'] || 0 !== ( $s - $t['first'] ) % $t['step'] || 0 !== ( $e - $t['first'] ) % $t['step'] ) {
			/* translators: 1: first time, 2: last time, 3: minutes */
			return sprintf( __( 'Times run from %1$s to %2$s, every %3$d minutes.', 'zorderz' ), ZSCH_Visits::clock( $t['first'] ), ZSCH_Visits::clock( $t['last'] ), $t['step'] );
		}
		if ( $e <= $s ) {
			return __( 'The end has to be after the start.', 'zorderz' );
		}
		$ymd = $day->format( 'Y-m-d' );
		return array(
			'date'        => $ymd,
			'start'       => ZSCH_Visits::hhmm( $s ),
			'end'         => ZSCH_Visits::hhmm( $e ),
			'start_local' => $ymd . ' ' . ZSCH_Visits::hhmm( $s ) . ':00',
			'end_local'   => $ymd . ' ' . ZSCH_Visits::hhmm( $e ) . ':00',
		);
	}

	/** What the sheet says it first proposed, each part checked; null when it says nothing. */
	private static function clean_shown( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$day = self::parse_date( is_scalar( $raw['date'] ?? '' ) ? (string) ( $raw['date'] ?? '' ) : '' );
		$s   = ZSCH_Visits::minutes_of( $raw['start'] ?? '' );
		$e   = ZSCH_Visits::minutes_of( $raw['end'] ?? '' );
		return array(
			'date'  => $day ? $day->format( 'Y-m-d' ) : '',
			'start' => null !== $s ? ZSCH_Visits::hhmm( $s ) : '',
			'end'   => null !== $e ? ZSCH_Visits::hhmm( $e ) : '',
			'crew'  => self::clean_ids( $raw['crew'] ?? array() ),
		);
	}

	/** A person's initials and colour, the platform's own when it has them. */
	private static function who( int $uid ): array {
		if ( class_exists( 'ZDZ_Person_Color' ) ) {
			$c = ZDZ_Person_Color::for_user( $uid );
			if ( '' !== (string) ( $c['initials'] ?? '' ) ) {
				return array( 'initials' => (string) $c['initials'], 'color' => (string) ( $c['color'] ?? '' ) );
			}
		}
		$u   = get_userdata( $uid );
		$ini = '';
		foreach ( array_slice( array_filter( explode( ' ', $u ? (string) $u->display_name : '' ), 'strlen' ), 0, 2 ) as $p ) {
			$ini .= strtoupper( function_exists( 'mb_substr' ) ? mb_substr( $p, 0, 1 ) : substr( $p, 0, 1 ) );
		}
		return array( 'initials' => '' !== $ini ? $ini : '?', 'color' => '' );
	}

	/* ── time ─────────────────────────────────────────────────────────── */

	private static function tz(): DateTimeZone {
		try {
			return new DateTimeZone( ZSCH_Settings::default_tz() );
		} catch ( \Exception $e ) {
			return new DateTimeZone( 'UTC' );
		}
	}

	/** The day a week starts on: the site's own setting, 0 = Sunday. */
	public static function week_start(): int {
		return max( 0, min( 6, (int) get_option( 'start_of_week', 1 ) ) );
	}

	private static function parse_date( string $ymd ): ?DateTime {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return new DateTime( $ymd . ' 00:00:00', self::tz() );
	}

	private static function minutes_between( string $start, string $end ): int {
		$s = ZSCH_Visits::minutes_of( $start );
		$e = ZSCH_Visits::minutes_of( $end );
		return ( null !== $s && null !== $e && $e > $s ) ? $e - $s : ZSCH_Visits::DEFAULT_MINUTES;
	}

	public static function local_to_utc( string $local ): string {
		return ( new DateTime( $local, self::tz() ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** A stored or an ISO time, both UTC, on the business's clock; null when it is not one. */
	private static function local( string $utc ): ?DateTime {
		$utc = trim( str_replace( array( 'T', 'Z' ), array( ' ', '' ), $utc ) );
		if ( '' === $utc ) {
			return null;
		}
		try {
			return ( new DateTime( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( self::tz() );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/** A stored row's local day, start and end ('HH:MM'). */
	private static function row_local( array $row ): array {
		$s = self::local( (string) $row['start_utc'] );
		$e = self::local( (string) $row['end_utc'] );
		return array(
			'date'  => $s ? $s->format( 'Y-m-d' ) : '',
			'start' => $s ? $s->format( 'H:i' ) : '',
			'end'   => $e ? $e->format( 'H:i' ) : '',
		);
	}

	/**
	 * A UTC span as one row a local day: cut at midnight (a span that reaches it
	 * ends at 24:00), or whole days for an all-day one.
	 */
	private static function busy_rows( int $uid, string $start_utc, string $end_utc, bool $all_day ): array {
		$s = self::local( $start_utc );
		$e = self::local( $end_utc );
		if ( ! $s || ! $e || $e <= $s ) {
			return array();
		}
		$out = array();
		$day = new DateTime( $s->format( 'Y-m-d' ) . ' 00:00:00', self::tz() );
		for ( $guard = 0; $day < $e && $guard < 400; $guard++ ) {
			$next  = ( clone $day )->modify( '+1 day' );
			$out[] = array(
				'user_id' => $uid,
				'date'    => $day->format( 'Y-m-d' ),
				'start'   => $all_day ? '' : ( $s > $day ? $s->format( 'H:i' ) : '00:00' ),
				'end'     => $all_day ? '' : ( $e < $next ? $e->format( 'H:i' ) : '24:00' ),
				'all_day' => $all_day,
			);
			$day = $next;
		}
		return $out;
	}

	/** The time one appointment takes from each of its people. */
	private static function crew_busy( array $crew, array $row ): array {
		$out = array();
		foreach ( $crew as $uid ) {
			$out = array_merge( $out, self::busy_rows( (int) $uid, (string) $row['start_utc'], (string) $row['end_utc'], ! empty( $row['is_all_day'] ) ) );
		}
		return $out;
	}

	/** Spans of one day in order, those that touch joined. */
	private static function merge_spans( array $spans ): array {
		usort( $spans, static function ( $a, $b ) {
			return strcmp( $a['start'], $b['start'] );
		} );
		$out = array();
		foreach ( $spans as $s ) {
			$n = count( $out );
			if ( $n && strcmp( $s['start'], $out[ $n - 1 ]['end'] ) <= 0 ) {
				if ( strcmp( $s['end'], $out[ $n - 1 ]['end'] ) > 0 ) {
					$out[ $n - 1 ]['end'] = $s['end'];
				}
				continue;
			}
			$out[] = array( 'start' => $s['start'], 'end' => $s['end'] );
		}
		return $out;
	}

	private static function cut( string $s, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}

	private static function length( string $s ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );
	}
}
