<?php
/**
 * A note or a drawing on a photo tells the people it is for.
 *
 * A note one person writes on a photo a teammate took should reach that teammate, and the other way round, as ONE notice
 * that opens the photo with the drawing and the note on it; and never so many notices that people tune them out.
 *
 * HOW. The drawings are the theme's (ZDZ_Media_Marks; saved through POST media/{id}/marks and .../marks/share), and the
 * theme announces nothing when one is saved. So Media listens at WordPress's own REST seam: it reads the saver's layer
 * on that photo before the theme's handler runs and again after it answered without an error, and compares the two.
 * Nothing here can change or fail the save: every step is inside try/catch and the response is returned untouched.
 *
 * WHO IS TOLD. Only about a drawing its maker has shown to others (never one that is "only you"), and only people who
 * can see both the photo and that drawing, by the theme's own answers (ZDZ_User_Media::may_see_photo(),
 * ZDZ_Media_Marks::audience()), and for whom the notice's link will open (zml_may_open()):
 *   - the person the photo belongs to;
 *   - the people the drawing was shared with by name ("Chosen people");
 *   - anyone else who has a drawing of their own on that photo (the conversation so far);
 *   - a teammate a new note is addressed to by first name at its start ("Alex - here is the loose handle").
 * Never the saver, never the shared device, never an account in Privacy View.
 *
 * HOW OFTEN. One notice for one save, whatever number of notes it added. A drawing with no new words: at most one notice
 * for each photo in six hours, and at most one an hour from one person to another across photos. Never the same note
 * twice to the same person. At most 20 a day from one person to another.
 *
 * WHAT IT SAYS. Title: who, and that it is a note on a photo. Message, in the app only: the note's own words. The
 * phone's lock screen gets the title and "Tap to see it.", never the note; and if this person's notices of this kind
 * would also go out by email, the message says "Open it to see the note." instead of the words. The link opens the
 * photo in the viewer (?zml_photo=<id>), where the drawings and notes this person sees load by themselves.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZML_Note_Notice {

	const TYPE           = 'media_photo_note';
	const QUIET_PHOTO_S  = 21600;   // a drawing with no new words: one notice a photo in six hours
	const QUIET_PERSON_S = 3600;    // ... and one an hour from one person to another
	const MAX_A_DAY      = 20;      // from one person to another
	const MSG_MAX        = 240;     // characters of note shown in the notice
	const SEEN_KEEP      = 60;      // note fingerprints remembered for one person and photo

	/** The saver's layer before the theme's handler ran, by photo id. */
	private static $before = array();

	public static function init(): void {
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'register_type' ) );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'before' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'after' ), 10, 3 );
	}

	public static function register_type( $router ): void {
		if ( ! is_object( $router ) || ! method_exists( $router, 'register_type' ) ) {
			return;
		}
		$router->register_type( self::TYPE, array(
			'label'            => __( 'A note on a photo', 'zorderz' ),
			'description'      => __( 'Someone drew or wrote a note on a photo of yours, or wrote one to you on a photo.', 'zorderz' ),
			'default_channels' => array( 'in_app', 'push' ),
			'source_plugin'    => 'media',
			// 'jobs', deliberately: a field or production role gets no notices of its own, only the categories the
			// organization grants it (ZDZ_Alert_Router::role_category_grants()), and 'jobs' is the one a business opens
			// to them. In a category of its own, the people who take most of the photos would never be told.
			'category'         => 'jobs',
		) );
	}

	/** The photo id when this request saves a drawing or its sharing; 0 otherwise. */
	public static function photo_of( $request ): int {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return 0;
		}
		$ns = defined( 'ZDZ_REST_NS' ) ? (string) ZDZ_REST_NS : 'zorderz/v1';
		return preg_match( '#^/' . preg_quote( trim( $ns, '/' ), '#' ) . '/media/(\d{1,12})/marks(?:/share)?/?$#', (string) $request->get_route(), $m ) ? (int) $m[1] : 0;
	}

	public static function before( $response, $handler, $request ) {
		$id = 0;
		try {
			$id  = self::photo_of( $request );
			$uid = (int) get_current_user_id();
			if ( $id > 0 && $uid > 0 && ! is_wp_error( $response ) ) {
				$got = self::read( $id );
				self::$before[ $id ] = $got ? self::layer_of( $got['doc'], $uid ) : null;
			}
		} catch ( \Throwable $e ) {
			unset( self::$before[ $id ] );
		}
		return $response;
	}

	public static function after( $response, $handler, $request ) {
		try {
			$id  = self::photo_of( $request );
			$uid = (int) get_current_user_id();
			if ( $id <= 0 || $uid <= 0 || ! array_key_exists( $id, self::$before ) ) {
				return $response;
			}
			$was = self::$before[ $id ];
			unset( self::$before[ $id ] );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			if ( is_object( $response ) && method_exists( $response, 'get_status' ) && (int) $response->get_status() >= 300 ) {
				return $response;
			}
			if ( is_object( $response ) && method_exists( $response, 'is_error' ) && $response->is_error() ) {
				return $response;
			}
			self::saved( $id, $uid, $was );
		} catch ( \Throwable $e ) {
			error_log( 'ZML note notice: skipped (' . get_class( $e ) . ').' );
		}
		return $response;
	}

	/* ------------------------------------------------------------------ reading */

	/** The photo's row (what the theme's checks need) and its drawings, or null. */
	public static function read( int $media_id ): ?array {
		global $wpdb;
		if ( $media_id <= 0 || ! class_exists( 'ZDZ_User_Media' ) || ! class_exists( 'ZDZ_Media_Marks' ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $wpdb->prefix . ZDZ_User_Media::TABLE . ' WHERE id = %d', $media_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus the class constant TABLE
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'row' => array(
				'id'         => (int) $row['id'],
				'user_id'    => (int) ( $row['user_id'] ?? 0 ),
				'privacy'    => (string) ( $row['privacy'] ?? 'private' ),
				'media_type' => (string) ( $row['media_type'] ?? 'photo' ),
			),
			'doc' => ZDZ_Media_Marks::decode( $row['marks_json'] ?? null ),
		);
	}

	/** One person's layer in a document, or null when they have none with a line in it. */
	public static function layer_of( array $doc, int $uid ): ?array {
		foreach ( (array) ( $doc['layers'] ?? array() ) as $l ) {
			if ( (int) ( $l['uid'] ?? 0 ) === $uid && ! empty( $l['strokes'] ) ) {
				return $l;
			}
		}
		return null;
	}

	/** A line's note as plain text with its spaces made one ('' for none). */
	private static function note_text( $stroke ): string {
		return is_array( $stroke ) && isset( $stroke['n'] ) && is_string( $stroke['n'] ) ? trim( (string) preg_replace( '/\s+/u', ' ', $stroke['n'] ) ) : '';
	}

	/** The notes on a layer, in order, as plain trimmed text (never empty ones). */
	public static function notes_of( ?array $layer ): array {
		$out = array();
		foreach ( (array) ( $layer['strokes'] ?? array() ) as $s ) {
			$n = self::note_text( $s );
			if ( '' !== $n ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/**
	 * What a save changed, as far as telling people goes (pure).
	 *
	 * new_notes: the words on a line that carried none before (a new arrow, or a note added to an old one). A note whose
	 * words were CHANGED is `edited`, never new words: fixing a typo three times is not three notices.
	 *
	 * @return array{shown:bool,new_notes:string[],more_lines:bool,edited:bool}
	 */
	public static function change( ?array $was, ?array $now ): array {
		$out = array( 'shown' => false, 'new_notes' => array(), 'more_lines' => false, 'edited' => false );
		if ( ! $now || 'private' === (string) ( $now['share'] ?? 'private' ) ) {
			return $out;   // cleared, or only its maker sees it: nobody is told
		}
		$out['shown'] = true;
		$had = array();   // stroke id => its note before ('' for none)
		foreach ( (array) ( $was['strokes'] ?? array() ) as $s ) {
			$had[ (string) ( $s['id'] ?? '' ) ] = self::note_text( $s );
		}
		foreach ( (array) ( $now['strokes'] ?? array() ) as $s ) {
			$id = (string) ( $s['id'] ?? '' );
			$n  = self::note_text( $s );
			if ( ! array_key_exists( $id, $had ) ) {
				$out['more_lines'] = true;
				if ( '' !== $n ) {
					$out['new_notes'][] = $n;
				}
			} elseif ( $n !== $had[ $id ] ) {
				if ( '' === $had[ $id ] && '' !== $n ) {
					$out['new_notes'][] = $n;
				} else {
					$out['edited'] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * The first name a note is addressed to, lower-cased, or '': "Alex - here is the loose handle", "alex: look",
	 * "@Alex, the handle". A name, then a dash, a colon or a comma. Pure.
	 */
	public static function addressed( string $note ): string {
		if ( preg_match( '/^\s*@?([\p{L}][\p{L}\'\-]{1,24}?)\s*(?:[:,]|\s[-\x{2013}\x{2014}]|[\x{2013}\x{2014}])\s*\S/u', $note, $m ) ) {
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $m[1] ) : strtolower( $m[1] );
		}
		return '';
	}

	/** The people of the business, as [ id => lower-cased first name ], from the platform's one list of them. */
	public static function first_names(): array {
		if ( ! class_exists( 'ZDZ_Party' ) || ! method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) ZDZ_Party::selectable_people( array( 'include_self' => true ) ) as $p ) {
			$id   = (int) ( $p['id'] ?? 0 );
			$name = trim( (string) ( $p['name'] ?? '' ) );
			if ( $id <= 0 || '' === $name ) {
				continue;
			}
			$first      = (string) preg_split( '/\s+/u', $name )[0];
			$out[ $id ] = function_exists( 'mb_strtolower' ) ? mb_strtolower( $first ) : strtolower( $first );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ deciding */

	private static function saved( int $media_id, int $actor, ?array $was ): void {
		$got = self::read( $media_id );
		if ( ! $got || ! class_exists( 'ZDZ_Alert_Router' ) ) {
			return;
		}
		$now = self::layer_of( $got['doc'], $actor );
		$chg = self::change( $was, $now );
		if ( ! $chg['shown'] ) {
			return;
		}
		$same_reach = $was && (string) ( $was['share'] ?? '' ) === (string) $now['share']
			&& array_map( 'intval', (array) ( $was['people'] ?? array() ) ) === array_map( 'intval', (array) ( $now['people'] ?? array() ) );
		if ( $same_reach && ! $chg['new_notes'] && ! $chg['more_lines'] && ! $chg['edited'] ) {
			return;   // nothing changed that anyone could be told
		}
		$row   = $got['row'];
		$owner = (int) $row['user_id'];

		// who might be told, and why (the first reason found for a person is the one the title uses)
		$to = array();
		$names = null;
		foreach ( ( $same_reach ? $chg['new_notes'] : self::notes_of( $now ) ) as $n ) {
			$first = self::addressed( $n );
			if ( '' === $first ) {
				continue;
			}
			$names = null === $names ? self::first_names() : $names;
			$hits  = array_values( array_filter( array_keys( $names, $first, true ), function ( $h ) {
				return ZDZ_Media_Marks::reader( (int) $h );   // people who use the app; never a customer's account of the same name
			} ) );
			if ( 1 === count( $hits ) ) {   // two people of that first name: nobody is guessed
				$to[ (int) $hits[0] ] = 'addressed';
			}
		}
		if ( $owner > 0 && ! isset( $to[ $owner ] ) ) {
			$to[ $owner ] = 'owner';
		}
		foreach ( ( 'people' === (string) $now['share'] ? (array) $now['people'] : array() ) as $p ) {
			if ( ! isset( $to[ (int) $p ] ) ) {
				$to[ (int) $p ] = 'named';
			}
		}
		foreach ( (array) $got['doc']['layers'] as $l ) {
			$u = (int) ( $l['uid'] ?? 0 );
			if ( $u > 0 && ! empty( $l['strokes'] ) && ! isset( $to[ $u ] ) ) {
				$to[ $u ] = 'drew';
			}
		}
		unset( $to[ $actor ], $to[0] );

		$who   = ZDZ_Media_Marks::person( $actor );
		$first = (string) preg_split( '/\s+/u', trim( (string) ( $who['name'] ?? '' ) ) )[0];
		$first = '' !== $first ? $first : __( 'Someone', 'zorderz' );
		$sent  = 0;
		foreach ( $to as $uid => $why ) {
			$uid = (int) $uid;
			if ( $uid <= 0 || ZDZ_Media_Marks::is_kiosk( $uid ) || self::privacy_view( $uid ) ) {
				continue;
			}
			// the theme's own two answers: this person may see the photo, and may see this drawing on it; and Media's: the
			// notice's link will open for them (the same rule zml_item answers by)
			if ( ! ZDZ_User_Media::may_see_photo( $uid, $row ) || '' === ZDZ_Media_Marks::audience( $now, $uid, $row, false ) ) {
				continue;
			}
			if ( function_exists( 'zml_may_open' ) && ! zml_may_open( $uid, $row ) ) {
				continue;
			}
			// Could this person see the drawing as it was? If not (it was only its maker's, or shared with other people, or
			// with a Project they are not on), all of it is new to them; otherwise only what was added.
			$could = $was && 'private' !== (string) ( $was['share'] ?? 'private' ) && '' !== ZDZ_Media_Marks::audience( $was, $uid, $row, false );
			if ( $could && ! $chg['new_notes'] && ! $chg['more_lines'] && ! $chg['edited'] ) {
				continue;   // nothing new for this person
			}
			$notes = $could ? $chg['new_notes'] : self::notes_of( $now );
			$notes = self::unseen( $actor, $uid, $media_id, $notes );
			if ( ! self::may_send( $actor, $uid, $media_id, (bool) $notes ) ) {
				continue;
			}
			list( $title, $msg ) = self::words( $first, $why, $owner === $uid, $notes );
			// The notice's own channels are the bell and the phone. If a setting would also email this person, the note's
			// words stay in the app.
			if ( $notes && self::would_email( $uid ) ) {
				$msg = __( 'Open it to see the note.', 'zorderz' );
			}
			$used = (array) ZDZ_Alert_Router::send( self::TYPE, $uid, $title, $msg, array(
				'plugin'    => 'media',
				'source_id' => $media_id,
				'url'       => home_url( '/?zml_photo=' . $media_id ),
				'push_body' => __( 'Tap to see it.', 'zorderz' ),
				'sender_id' => $actor,
			) );
			if ( $used ) {
				self::sent( $actor, $uid, $media_id, $notes );
				$sent++;
			}
		}
		if ( $sent ) {
			error_log( sprintf( 'ZML note notice: media #%d - user #%d told %d.', $media_id, $actor, $sent ) );
		}
	}

	/** An account in Privacy View is an assistant's screen, never a person a note is for. If that cannot be asked: yes. */
	private static function privacy_view( int $uid ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Privacy_View::is_on( $uid );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** Would the theme's router email this person this kind of notice? Unknown: treated as yes. */
	public static function would_email( int $uid ): bool {
		try {
			if ( ! class_exists( 'ZDZ_Alert_Router' ) || ! method_exists( 'ZDZ_Alert_Router', 'get_instance' ) ) {
				return true;
			}
			$router = ZDZ_Alert_Router::get_instance();
			if ( ! is_object( $router ) || ! method_exists( $router, 'resolve_channels' ) ) {
				return true;
			}
			return in_array( 'email', (array) $router->resolve_channels( self::TYPE, $uid ), true );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/**
	 * The title and the message (pure). $first: the writer's first name; $why: why this person is told; $theirs: the photo
	 * is theirs; $notes: the words new to this person, or none for a drawing alone.
	 */
	public static function words( string $first, string $why, bool $theirs, array $notes ): array {
		if ( ! $notes ) {
			/* translators: %s: the first name of the person who drew */
			$title = $theirs ? __( '%s drew on your photo', 'zorderz' ) : __( '%s drew on a photo', 'zorderz' );
			return array( sprintf( $title, $first ), __( 'Open it to see the drawing.', 'zorderz' ) );
		}
		if ( 'addressed' === $why ) {
			/* translators: %s: the first name of the person who wrote the note */
			$title = $theirs ? __( '%s wrote to you on your photo', 'zorderz' ) : __( '%s wrote to you on a photo', 'zorderz' );
		} elseif ( count( $notes ) > 1 ) {
			/* translators: %s: the first name of the person who wrote the notes */
			$title = $theirs ? __( '%s left notes on your photo', 'zorderz' ) : __( '%s left notes on a photo', 'zorderz' );
		} else {
			/* translators: %s: the first name of the person who wrote the note */
			$title = $theirs ? __( '%s left a note on your photo', 'zorderz' ) : __( '%s left a note on a photo', 'zorderz' );
		}
		$msg = implode( ' · ', $notes );
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $msg ) : strlen( $msg );
		if ( $len > self::MSG_MAX ) {
			$msg = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $msg, 0, self::MSG_MAX - 1 ) : substr( $msg, 0, self::MSG_MAX - 1 ) ) . '…';
		}
		return array( sprintf( $title, $first ), $msg );
	}

	/* ------------------------------------------------------------------ how often */

	private static function key( string $kind, int $from, int $to, int $media_id = 0 ): string {
		return 'zml_nn_' . $kind . '_' . md5( $from . '|' . $to . '|' . $media_id );
	}

	/** The notes this person has not been told of yet, for this photo and this writer. */
	private static function unseen( int $from, int $to, int $media_id, array $notes ): array {
		$seen = (array) get_transient( self::key( 's', $from, $to, $media_id ) );
		$out  = array();
		foreach ( $notes as $n ) {
			if ( ! in_array( md5( $n ), $seen, true ) ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	private static function may_send( int $from, int $to, int $media_id, bool $has_words ): bool {
		$day = self::key( 'd' . gmdate( 'Ymd' ), $from, $to );
		if ( (int) get_transient( $day ) >= self::MAX_A_DAY ) {
			return false;
		}
		if ( $has_words ) {
			return true;
		}
		// a drawing alone: quiet for this photo, and quiet from this person
		return ! get_transient( self::key( 'p', $from, $to, $media_id ) ) && ! get_transient( self::key( 'h', $from, $to ) );
	}

	private static function sent( int $from, int $to, int $media_id, array $notes ): void {
		$day = self::key( 'd' . gmdate( 'Ymd' ), $from, $to );
		set_transient( $day, (int) get_transient( $day ) + 1, DAY_IN_SECONDS );
		set_transient( self::key( 'p', $from, $to, $media_id ), 1, self::QUIET_PHOTO_S );
		set_transient( self::key( 'h', $from, $to ), 1, self::QUIET_PERSON_S );
		if ( $notes ) {
			$k    = self::key( 's', $from, $to, $media_id );
			$seen = (array) get_transient( $k );
			foreach ( $notes as $n ) {
				$seen[] = md5( $n );
			}
			set_transient( $k, array_slice( array_values( array_unique( array_filter( $seen, 'is_string' ) ) ), -self::SEEN_KEEP ), 30 * DAY_IN_SECONDS );
		}
	}
}
