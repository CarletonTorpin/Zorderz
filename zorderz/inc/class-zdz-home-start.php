<?php
/**
 * ZDZ_Home_Start: which apps stand on the home screen, and the day at the top of it.
 *
 * A new site has every app, which is a lot to look at for somebody who works alone. So a business may choose:
 *
 *   - THE APPS ON HOME (option zdz_home_apps, a list of app ids). Only these have a tile, a place in the dock and a tab at
 *     the bottom. The others are put away, not turned off: the search box still finds them, a link between two apps still
 *     opens them, and "Add apps" at the end of the tiles brings them back. No option means every app, as Zorderz ships.
 *     Who may open an app at all is somebody else's decision (User Management, the filter zdz_withheld_apps).
 *   - THE DAY (option zdz_home_day, '1'): the next visit, what is owed, what waits for a yes, and the first steps, above the
 *     tiles. Each app says its own part on the filter zdz_home_day; an app that is not there says nothing. The parts:
 *       visits  the person's visits ahead: { key, at, end (time stamps), name, what, address, phone, app, open (what openApp()
 *               is told), started, act: { label, action, data }, one request of the app's own, then: { label, open }, where its
 *               next press leads once it is started }. Two with one key are one
 *               visit: the app that spoke first knows more of it
 *       over    the keys of visits that are finished before their time was up
 *       tiles   { key, value, label, app, open, order }: one figure each
 *       notes   { key, text, app, open, order }: a sentence with something to do in it
 *       steps   { key, label, done, says, order }: what a new site needs once. None of it stands in anybody's way: home says one
 *               line about it ("Fill it all in"), and each thing is asked for when it is needed (ZDZ_Setup). Where a step
 *               leads: `screen` (a screen of assets/js/zdz-setup.js), `settings` (a part of the Settings screen), app and open (work to
 *               do in an app: not a part of the setup), or `url`
 *
 * ONE QUESTION ("Who is this for?") is asked once, at the top of the home screen, of the administrator of a site with one
 * person and no work in it yet. "Just me" sets the starting apps, the day, single-operator mode in Jobs, the password
 * as a second way to sign in, and the clock of the device it was pressed on while the site has none. "Me and a team" keeps every app and sets the day and the clock. Both are ordinary settings that a setup file carries, and
 * each can be changed by itself.
 *
 * Filters: zdz_home_start_apps (the starting apps), zdz_home_needs (what an app needs before it does anything),
 * zdz_home_day (the parts of the day), zdz_home_ask (whether the question is asked).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Home_Start {

	const APPS   = 'zdz_home_apps';
	const CHOICE = 'zdz_home_choice';   // 'alone', 'team', or not there: never asked
	const AFTER  = 3;                   // visits named under the next one
	const DAY    = 'zdz_home_day';
	const SOLO   = 'zjob_solo_operator'; // Jobs' own switch: one person runs everything here
	const MAX    = 80;

	/** What a person who works alone uses in the first week, in the order it is used. Seven, so "Add apps" ends the second row of a phone. */
	const START = array( 'estimate-creator', 'jobs', 'scheduler', 'hours', 'zdz-camera', 'zdz-media', 'zdz-notes' );

	/** Apps that have no tile, but a tab at the bottom: they are in the list too. */
	const TABS = array( 'sales-analytics' => 'ni-chat', 'internal-messaging' => 'ni-team', 'jobs' => 'ni-jobs' );

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
	}

	/* ------------------------------------------------------------------ which apps */

	/** Only what can be an app id. */
	public static function clean( $ids ): array {
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_string( $id ) && 1 === preg_match( '/^[a-z0-9_\-]{1,64}$/', $id ) ) {
				$out[ $id ] = true;
			}
		}
		return array_slice( array_map( 'strval', array_keys( $out ) ), 0, self::MAX );
	}

	/** The apps on home, or null: every app. An empty or a broken list is "every app" too, so home is never empty. */
	public static function apps(): ?array {
		$ids = self::clean( get_option( self::APPS, null ) );
		return $ids ? $ids : null;
	}

	/** Is this app on home here? */
	public static function has( string $app ): bool {
		$ids = self::apps();
		return null === $ids || in_array( $app, $ids, true );
	}

	/** @return string[] */
	public static function start_apps(): array {
		$ids = self::clean( apply_filters( 'zdz_home_start_apps', self::START ) );
		return $ids ? $ids : self::START;
	}

	/** Does one person run everything here? */
	public static function alone(): bool {
		return (bool) get_option( self::SOLO, false );
	}

	/** ... and is nobody else here? With somebody hired, what is safe or true only for one person ends by itself. */
	public static function only_one(): bool {
		return self::alone() && self::people() <= 1;
	}

	public static function day_on(): bool {
		return '1' === (string) get_option( self::DAY, '0' );
	}

	/** Who may choose for the business. Never the shared device, never an account in Privacy View. */
	public static function may_choose( int $uid ): bool {
		return $uid > 0 && user_can( $uid, 'manage_options' ) && self::may_see_day( $uid );
	}

	/** The day has names, addresses and money in it. */
	public static function may_see_day( int $uid ): bool {
		return $uid > 0
			&& ! ( class_exists( 'ZDZ_User_Roles' ) && ZDZ_User_Roles::is_shared_device( $uid ) )
			&& ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) )
			&& ! ( class_exists( 'ZDZ_Kiosk_Demo' ) && ZDZ_Kiosk_Demo::is_active() )
			&& ! ( class_exists( 'ZDZ_View_As' ) && ( ZDZ_View_As::is_emulating() || ( method_exists( 'ZDZ_View_As', 'get_emulated_user_id' ) && ZDZ_View_As::get_emulated_user_id() ) ) );   // a role, or one person
	}

	/* ------------------------------------------------------------------ the question */

	/** Is it asked now? Only on a site that has not begun: a business at work is not asked what it is. */
	public static function asks( int $uid ): bool {
		// Single-operator mode alone is no answer: a setup file made before this question was there turns it on and says no more.
		if ( '' !== (string) get_option( self::CHOICE, '' ) || null !== self::apps() || ! self::may_choose( $uid ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Tour' ) && ZDZ_Tour::sample_loaded() ) {
			return false;
		}
		if ( ! has_filter( 'zdz_home_has_work' ) ) {
			return false;   // half an update: apps from before this question cannot say that there is work
		}
		$there = array_column( ZDZ_Plugin_API::get_instance()->get_user_app_configs( $uid ), 'id' );   // before the apps are there, there is nothing to choose from
		return (bool) apply_filters( 'zdz_home_ask', array_intersect( self::START, $there ) && self::people() <= 1 && ! self::has_work(), $uid );
	}

	/** How many accounts there are, the shared device apart. More than two is all this needs to know. */
	private static function people(): int {
		$n = 0;
		foreach ( (array) get_users( array( 'number' => 5, 'fields' => 'ID' ) ) as $id ) {
			$n += class_exists( 'ZDZ_User_Roles' ) && ZDZ_User_Roles::is_shared_device( (int) $id ) ? 0 : 1;
		}
		return $n;
	}

	/** Has anything been made here? Each app that keeps work says so. */
	private static function has_work(): bool {
		return (bool) apply_filters( 'zdz_home_has_work', false );
	}

	/**
	 * What the answer sets. "Just me" writes four ordinary settings; "team" writes that it was answered, puts the day at the top
	 * where nobody has said whether it goes there, and ends single-operator mode where a setup file had turned it on.
	 *
	 * @return bool was it an answer?
	 */
	public static function choose( string $who ): bool {
		if ( 'alone' !== $who && 'team' !== $who ) {
			return false;
		}
		update_option( self::CHOICE, $who );
		/** Somebody said who this is for: an app sets what is its own ('alone' or 'team'). */
		do_action( 'zdz_home_chosen', $who );
		if ( 'alone' === $who ) {
			update_option( self::APPS, self::start_apps() );
			update_option( self::DAY, '1' );
			update_option( self::SOLO, 1 );
			if ( class_exists( 'ZDZ_Password_Signin' ) ) {
				update_option( ZDZ_Password_Signin::OPTION, '1' );
			}
		} else {
			if ( false === get_option( self::DAY, false ) ) {
				update_option( self::DAY, '1' );   // without it a new team looks at every app there is and at no first step
			}
			if ( self::alone() ) {
				update_option( self::SOLO, 0 );
			}
		}
		return true;
	}

	/* ------------------------------------------------------------------ what an app needs first */

	/**
	 * What an app needs before it does anything: app id => { needs: in a few words, ready: a function, team: for more than
	 * one person }. An app that is not named here works as it is.
	 */
	public static function needs(): array {
		$billing = static function () { return class_exists( 'ZDZ_Core_FreshBooks' ) && ( new ZDZ_Core_FreshBooks() )->is_configured(); };
		$crm     = static function () { return class_exists( 'ZDZ_Core_Nutshell' ) && ( new ZDZ_Core_Nutshell() )->is_configured(); };
		$hub     = static function () { return class_exists( 'ZCH_Config' ) && 'connected' === ZCH_Config::state(); };
		$fb      = __( 'FreshBooks', 'zorderz' );
		$all     = array(
			'sales-analytics'       => array( 'needs' => __( 'an Ai key', 'zorderz' ), 'ready' => array( __CLASS__, 'ai_ready' ) ),
			'ai-workspace'          => array( 'needs' => __( 'a Charts computer', 'zorderz' ), 'ready' => $hub ),
			'charts'                => array( 'needs' => __( 'a Charts computer', 'zorderz' ), 'ready' => $hub ),
			'commission-calculator' => array( 'needs' => $fb, 'ready' => $billing, 'team' => true ),
			'receipts'              => array( 'needs' => $fb, 'ready' => $billing ),
			'surveys'               => array( 'needs' => $fb, 'ready' => $billing ),
			'leads'                 => array( 'needs' => __( 'a customer list (CRM)', 'zorderz' ), 'ready' => $crm ),
			'inbox'                 => array( 'needs' => __( 'Microsoft 365 email', 'zorderz' ), 'ready' => static function () { return 'yes' === get_option( 'zib_enabled', 'no' ); } ),
			'internal-messaging'    => array( 'team' => true ),
			'team-roles'            => array( 'team' => true ),
			'territories'           => array( 'team' => true ),
			'zdz-lessons'           => array( 'team' => true ),
		);
		return (array) apply_filters( 'zdz_home_needs', $all );
	}

	/** What the search on home says it finds. One person without an Ai has customers and apps to look for, and nobody to ask. */
	public static function search_words(): string {
		return self::alone() && ! self::ai_ready() ? __( 'Find a customer or an app', 'zorderz' ) : __( 'Search apps or ask a question', 'zorderz' );
	}

	/** Can the chat answer a question here? */
	public static function ai_ready(): bool {
		return class_exists( 'ZDZ_Core_LLM' ) && '' !== (string) ( ZDZ_Core_LLM::role( 'reason' )['model'] ?? '' );   // as the chat itself decides (ZANA_Surface::no_ai(), which is its own)
	}

	/** What an app does for somebody who works alone, in the "Add apps" list. Where there is none, the app's own line stands. */
	private static function plain(): array {
		return array(
			'estimate-creator' => __( 'Write an estimate, send it, and make the invoice from it.', 'zorderz' ),
			'jobs'             => __( 'The visits you have booked. Start, take photos, finish.', 'zorderz' ),
			'scheduler'        => __( 'Your week, your month, and your days off.', 'zorderz' ),
			'hours'            => __( 'How long you worked, by day and by job.', 'zorderz' ),
			'zdz-camera'       => __( 'Take photos. While a job is running, they go to that job.', 'zorderz' ),
			'zdz-media'        => __( 'All your photos and sketches in one place.', 'zorderz' ),
			'zdz-notes'        => __( 'What you want to remember. A note with a day comes back on that day.', 'zorderz' ),
			// what can be added, the most useful to one person first
			'invoice'          => __( 'Let customers pay an invoice by card, online.', 'zorderz' ),
			'zdz-sketch-pad'   => __( 'Draw with your finger: a plan, or how something goes together.', 'zorderz' ),
			'agreements'       => __( 'Agreements your customers read and sign.', 'zorderz' ),
			'projects'         => __( 'Bigger work with several visits and orders: where it stands, and what comes next.', 'zorderz' ),
			'stock'            => __( 'What you have on the shelf, and what runs low.', 'zorderz' ),
			'knowledge-vault'  => __( 'Your own papers in one place: manuals, price lists, warranties.', 'zorderz' ),
			'marketing'        => __( 'Where your yard signs and your trailer stand now.', 'zorderz' ),
			'doorhangers'      => __( 'Where to hang door hangers, and where you have been.', 'zorderz' ),
			'route-planner'    => __( 'A route for door hangers, planned around the weather.', 'zorderz' ),
			'prep'             => __( 'Plan your cuts, so less goes to waste.', 'zorderz' ),
			'dotplot'          => __( 'Your days at a glance: a dot for each thing that happened.', 'zorderz' ),
			'game'             => __( 'A small game for a break.', 'zorderz' ),
		);
	}

	/** One app's need, in words, or '' when it can be used as it is. */
	private static function lacks( array $row ): string {
		$words = (string) ( $row['needs'] ?? '' );
		if ( '' === $words || ! is_callable( $row['ready'] ?? null ) ) {
			return $words;
		}
		try {
			return call_user_func( $row['ready'] ) ? '' : $words;
		} catch ( \Throwable $e ) {
			return $words;
		}
	}

	/** Every app this person has, for the "Add apps" list: { id, on, needs, team, start: its place among the starting apps, or 0; for one person says, place }. */
	public static function listing( int $uid ): array {
		$needs = self::needs();
		$plain = self::alone() ? self::plain() : array();
		$on    = self::apps();
		$out   = array();
		foreach ( ZDZ_Plugin_API::get_instance()->get_user_app_configs( $uid ) as $a ) {
			$id = (string) ( $a['id'] ?? '' );
			if ( '' === $id || '' === (string) ( $a['nm'] ?? '' ) || ( false === ( $a['springboard'] ?? true ) && ! isset( self::TABS[ $id ] ) ) ) {
				continue;
			}
			$row   = is_array( $needs[ $id ] ?? null ) ? $needs[ $id ] : array();
			$out[] = array(
				'id'    => $id,
				'on'    => null === $on || in_array( $id, $on, true ),
				'needs' => self::lacks( $row ),
				'team'  => ! empty( $row['team'] ),
				'start' => (int) array_search( $id, array_merge( array( '' ), self::start_apps() ), true ),
			) + ( isset( $plain[ $id ] ) ? array( 'says' => $plain[ $id ], 'place' => 1 + (int) array_search( $id, array_keys( $plain ), true ) ) : array() );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the page */

	/** What the home screen is told (zdzData.home). */
	public static function for_js( int $uid ): array {
		$may = self::may_choose( $uid );
		$day = self::day_on() && self::may_see_day( $uid );
		return array(
			'apps'  => self::apps(),
			'may'   => $may,
			'ask'   => $may && self::asks( $uid ),
			'day'   => $day,
			'now'   => $day ? self::day( $uid, time() ) : null,   // drawn with the page; asked again when the person comes back to it
			'alone' => self::alone(),
			'business' => class_exists( 'ZDZ_Setup' ) && ZDZ_Setup::named() ? (string) ZDZ_Business_Profile::name() : '',
			// The number tiles come from the billing system, the CRM and the business's website: with none of them they are a row of dashes.
			'quiet' => $day && self::no_figures(),
			'list'  => $may ? self::listing( $uid ) : array(),
			'tabs'  => self::TABS,
			'url'   => esc_url_raw( rest_url( ZDZ_REST_NS . '/home' ) ),
			'text'  => self::words(),
			'asks'  => ! self::alone() || self::ai_ready(),   // is there somebody to ask? Else the search leaves the chat out
		);
	}

	/** Is there nothing the number tiles could count? */
	private static function no_figures(): bool {
		try {
			return ! ( class_exists( 'ZDZ_Core_FreshBooks' ) && ( new ZDZ_Core_FreshBooks() )->is_configured() )
				&& ! ( class_exists( 'ZDZ_Core_Nutshell' ) && ( new ZDZ_Core_Nutshell() )->is_configured() )
				&& ! ( class_exists( 'ZDZ_Core_ReviewBridge' ) && ( new ZDZ_Core_ReviewBridge() )->is_configured() );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The tabs at the bottom follow the same list, from the first paint on; and one person has nobody to report a bug to. */
	public static function body_class( $classes ) {
		$classes = is_array( $classes ) ? $classes : array();
		$on      = self::apps();
		if ( null !== $on ) {
			$classes[] = 'zdz-home-set';
			foreach ( self::TABS as $app => $tab ) {
				if ( ! in_array( $app, $on, true ) ) {
					$classes[] = 'zdz-no-' . $tab;
				}
			}
		}
		if ( self::alone() ) {
			$classes[] = 'zdz-alone';
		}
		return $classes;
	}

	private static function words(): array {
		return array(
			'askTitle'   => __( 'Who is this for?', 'zorderz' ),
			'askLead'    => __( 'It decides what you see first. You can change it any time.', 'zorderz' ),
			'alone'      => __( 'Just me', 'zorderz' ),
			'you'        => __( 'You', 'zorderz' ),
			/* translators: %d: how many more lines there are */
			'moreNotes'  => __( '%d more', 'zorderz' ),
			'services'   => __( 'Connect other services', 'zorderz' ),
			/* translators: %d: how many apps */
			'aloneSays'  => 7 === count( self::start_apps() ) ? __( 'Seven apps to start, and your day at the top. Add more when you need them.', 'zorderz' ) : sprintf( _n( '%d app to start, and your day at the top. Add more when you need them.', '%d apps to start, and your day at the top. Add more when you need them.', count( self::start_apps() ), 'zorderz' ), count( self::start_apps() ) ),
			'team'       => __( 'Me and a team', 'zorderz' ),
			'teamSays'   => __( 'Every app, with jobs to hand out and sign off.', 'zorderz' ),
			'add'        => __( 'Add apps', 'zorderz' ),
			'addTitle'   => __( 'Apps on your home screen', 'zorderz' ),
			'addLead'    => __( 'Turn on what you want to see. The rest are put away, and search still finds them.', 'zorderz' ),
			'ready'      => __( 'Ready to use', 'zorderz' ),
			'canAdd'     => __( 'You can add', 'zorderz' ),
			'onNow'      => __( 'On your home screen now', 'zorderz' ),
			'connect'    => __( 'Connect something first', 'zorderz' ),
			'forTeam'    => __( 'For when you have a team', 'zorderz' ),
			/* translators: %s: what an app needs first ("an Ai key") */
			'needs'      => __( 'Needs %s', 'zorderz' ),
			'dayTop'     => __( 'Show my day at the top', 'zorderz' ),
			'dayTopSays' => __( 'The next visit, what you are owed, and what waits for a yes.', 'zorderz' ),
			'every'      => __( 'Show every app', 'zorderz' ),
			'hired'      => __( 'I have a team now', 'zorderz' ),
			'hiredSays'  => __( 'Jobs are handed out and signed off again. The apps on home stay as they are.', 'zorderz' ),
			'save'       => __( 'Save', 'zorderz' ),
			'one'        => __( 'Leave at least one app on.', 'zorderz' ),
			'saved'      => __( 'Home screen saved', 'zorderz' ),
			'failed'     => __( 'That did not save. Check the signal and try again.', 'zorderz' ),
			'choose'     => __( 'Choose the apps on home', 'zorderz' ),
			'next'       => __( 'Next', 'zorderz' ),
			'now'        => __( 'Now', 'zorderz' ),
			'today'      => __( 'today', 'zorderz' ),
			'tomorrow'   => __( 'tomorrow', 'zorderz' ),
			'started'    => __( 'Started', 'zorderz' ),
			'open'       => __( 'Open', 'zorderz' ),
			'directions' => __( 'Directions', 'zorderz' ),
			'call'       => __( 'Call', 'zorderz' ),
			/* translators: %d: how many more visits there are today */
			'later'      => __( 'and %d more today', 'zorderz' ),
			'free'       => self::alone() ? __( 'Nothing booked right now', 'zorderz' ) : __( 'Nothing booked yet', 'zorderz' ),
			'freeSays'   => __( 'Your next visit shows here, with the address and a button to call.', 'zorderz' ),
			'newOne'     => __( 'New estimate', 'zorderz' ),
			'phone'      => __( 'Put this app on your phone', 'zorderz' ),
		);
	}

	/* ------------------------------------------------------------------ its address */

	public static function routes(): void {
		$choose = static function () { return self::may_choose( (int) get_current_user_id() ); };
		register_rest_route( ZDZ_REST_NS, '/home/choice', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_choice' ),
			'permission_callback' => $choose,
		) );
		register_rest_route( ZDZ_REST_NS, '/home/apps', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_apps' ),
			'permission_callback' => $choose,
		) );
		register_rest_route( ZDZ_REST_NS, '/home/day', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'rest_day' ),
			'permission_callback' => static function () { return self::day_on() && self::may_see_day( (int) get_current_user_id() ); },
		) );
	}

	public static function rest_choice( WP_REST_Request $r ) {
		$who = (string) $r->get_param( 'who' );
		if ( ! self::choose( $who ) ) {
			return new WP_Error( 'zdz_home_choice', __( 'Choose one of the two.', 'zorderz' ), array( 'status' => 400 ) );
		}
		$zone = self::clock_of( (string) $r->get_param( 'zone' ) );
		return rest_ensure_response( array( 'success' => true, 'zone' => $zone ) );
	}

	/**
	 * Whoever starts a site stands where the business is: their device's time zone is the site's, while it has none. World
	 * time is no answer, a device on it knows no better. The zone, or ''.
	 */
	private static function clock_of( string $zone ): string {
		if ( ! class_exists( 'ZDZ_Site_Clock' ) ) {
			return '';
		}
		if ( ! ZDZ_Site_Clock::unset_yet() ) {
			self::country_of( (string) wp_timezone_string() );   // set in WordPress before the app was opened
			return '';
		}
		if ( '' === $zone || 1 === preg_match( '#^(?:Etc/|GMT|UTC|UCT|Zulu|Universal)#i', $zone ) ) {
			return '';
		}
		$set = ZDZ_Site_Clock::set( $zone );
		if ( is_wp_error( $set ) ) {
			return '';
		}
		self::country_of( $set );
		return $set;
	}

	/**
	 * A clock in London says pounds, too: the country of the zone is the business's while it has named none and the one it
	 * would go by is another. The money sign, the dates, and the words of an address follow it (Fill it all in → Your address).
	 */
	private static function country_of( string $zone ): void {
		$own = get_option( ZDZ_Business_Profile::OPTION, array() );
		if ( is_array( $own ) && ( trim( (string) ( $own['contact']['address']['country'] ?? '' ) ) . trim( (string) ( $own['locale']['currency'] ?? '' ) ) ) !== '' ) {
			return;
		}
		$zone = ZDZ_Business_Profile::known_timezone( $zone );   // by the name it has today, which every server knows
		if ( '' === $zone ) {
			return;
		}
		$cc = class_exists( 'IntlTimeZone' ) ? (string) IntlTimeZone::getRegion( $zone ) : '';
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $cc ) ) {
			try {
				$at = ( new DateTimeZone( $zone ) )->getLocation();
			} catch ( \Throwable $e ) {
				return;   // an offset like "+02:00" is no place
			}
			$cc = strtoupper( (string) ( is_array( $at ) ? ( $at['country_code'] ?? '' ) : '' ) );
		}
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $cc ) || 'ZZ' === $cc || $cc === ZDZ_Business_Profile::country() || $cc !== ZDZ_Business_Profile::known_country( $cc ) ) {
			return;
		}
		$name = class_exists( 'Locale' ) ? (string) Locale::getDisplayRegion( '-' . $cc, 'en' ) : '';
		ZDZ_Business_Profile::set( array( 'contact' => array( 'address' => array( 'country' => $cc === ZDZ_Business_Profile::known_country( $name ) ? $name : $cc ) ) ), 'setup' );
	}

	/** { apps: [ids], or "all"; day: true or false }. */
	public static function rest_apps( WP_REST_Request $r ) {
		$apps = $r->get_param( 'apps' );
		if ( 'all' === $apps ) {
			delete_option( self::APPS );
		} elseif ( null !== $apps ) {
			$own = array_column( ZDZ_Plugin_API::get_instance()->get_user_app_configs( (int) get_current_user_id() ), 'id' );
			$ids = array_values( array_intersect( self::clean( $apps ), array_map( 'strval', $own ) ) );
			if ( ! $ids ) {
				return new WP_Error( 'zdz_home_apps', self::words()['one'], array( 'status' => 400 ) );
			}
			$ids = array_merge( $ids, array_values( array_diff( (array) self::apps(), $own ) ) );   // what they cannot see they cannot have taken off
			update_option( self::APPS, $ids );
		}
		if ( null !== $r->get_param( 'day' ) ) {
			update_option( self::DAY, rest_sanitize_boolean( $r->get_param( 'day' ) ) ? '1' : '0' );
		}
		return rest_ensure_response( array( 'success' => true, 'apps' => self::apps(), 'day' => self::day_on() ) );
	}

	/* ------------------------------------------------------------------ the day */

	public static function rest_day() {
		$res = rest_ensure_response( self::day( (int) get_current_user_id(), time() ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * The parts every app gave, put in order: { visit, after (the next ones, in a line each), later (how many more today), buttons, tiles, notes, steps }. A visit is the first one that is not
	 * over; one that was started comes before one that has not. An app that breaks costs only its own part.
	 */
	public static function day( int $uid, int $now ): array {
		$day = array( 'visits' => array(), 'tiles' => array(), 'notes' => array(), 'steps' => array() );
		try {
			$got = apply_filters( self::DAY, $day, $uid, $now );
			$day = is_array( $got ) ? $got + $day : $day;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz home day: ' . $e->getMessage() );
		}
		$visits = array_values( array_filter( (array) $day['visits'], static function ( $v ) use ( $now ) {
			return is_array( $v ) && (int) ( $v['at'] ?? 0 ) > 0 && ( ! empty( $v['started'] ) || max( (int) ( $v['end'] ?? 0 ), (int) $v['at'] ) > $now );
		} ) );
		$seen   = array_fill_keys( array_map( 'strval', (array) ( $day['over'] ?? array() ) ), true );
		$visits = array_values( array_filter( $visits, static function ( $v ) use ( &$seen ) {
			$k = (string) ( $v['key'] ?? '' );
			if ( '' !== $k && isset( $seen[ $k ] ) ) {
				return false;
			}
			$seen[ $k ] = true;
			return true;
		} ) );
		usort( $visits, static function ( $a, $b ) {
			return array( empty( $a['started'] ) ? 1 : 0, (int) $a['at'] ) <=> array( empty( $b['started'] ) ? 1 : 0, (int) $b['at'] );
		} );
		$tz    = wp_timezone();
		$date  = static function ( int $t ) use ( $tz ): string { return (string) wp_date( 'Y-m-d', $t, $tz ); };
		$first = $visits[0] ?? null;
		$later = count( array_filter( array_slice( $visits, 1 ), static function ( $v ) use ( $date, $now ) { return $date( (int) $v['at'] ) === $date( $now ); } ) );
		if ( $first ) {
			$d    = $date( (int) $first['at'] );
			$next = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->modify( 'tomorrow noon' )->getTimestamp();   // not 24 hours on: when the clocks change, a day has 23 or 25
			$near = $d === $date( $now ) ? 'today' : ( $d === $date( $next ) ? 'tomorrow' : '' );
			$first += array( 'name' => '', 'what' => '', 'address' => '', 'phone' => '', 'app' => '', 'open' => null, 'started' => false );
			$first['near'] = $near;
			$first['day']  = '' === $near ? (string) wp_date( ZDZ_Business_Profile::date_text( 'l, F j' ), (int) $first['at'], $tz ) : '';
			$first['time'] = (string) wp_date( ZDZ_Business_Profile::time_format(), (int) $first['at'], $tz );   // the day and the clock as the business writes them
		}
		$after = array();
		foreach ( self::alone() ? array_slice( $visits, 1, self::AFTER ) : array() as $v ) {   // one person: the day is theirs, and no board shows it
			$d       = $date( (int) $v['at'] );
			$after[] = array(
				'near' => $d === $date( $now ) ? 'today' : '',
				'day'  => $d === $date( $now ) ? '' : (string) wp_date( ZDZ_Business_Profile::date_text( 'D, M j' ), (int) $v['at'], $tz ),
				'time' => (string) wp_date( ZDZ_Business_Profile::time_format(), (int) $v['at'], $tz ),
				'name' => (string) ( ( $v['name'] ?? '' ) ?: ( $v['what'] ?? '' ) ),
				'app'  => (string) ( $v['app'] ?? '' ),
				'open' => $v['open'] ?? null,
			);
		}
		$steps = self::in_order( $day['steps'] );
		$to_begin = static function ( $s ) { return ! empty( $s['app'] ) && empty( $s['done'] ); };   // the first piece of work
		if ( self::alone() && array_filter( $steps, $to_begin ) && self::has_work() ) {   // one person who booked a visit before the first estimate has begun as well
			$steps = array_map( static function ( $s ) use ( $to_begin ) { return $to_begin( $s ) ? array( 'done' => true ) + $s : $s; }, $steps );
		}
		return array(
			'visit' => $first,
			'after' => $after,
			'later' => max( 0, $later - count( array_filter( $after, static function ( $v ) { return 'today' === $v['near']; } ) ) ),
			'buttons' => array_slice( array_values( array_filter( (array) ( $day['buttons'] ?? array() ), static function ( $b ) { return is_array( $b ) && ! empty( $b['label'] ) && ! empty( $b['event'] ); } ) ), 0, 2 ),
			'built' => self::alone() && class_exists( 'ZDZ_Setup_File' ) ? array_map( static function ( $r ) { return array( 'says' => (string) $r['says'], 'label' => (string) $r['label'] ); }, array_slice( ZDZ_Setup_File::so_far( $uid ), 0, 3 ) ) : array(),   // the line under the apps
			'tiles' => array_slice( self::in_order( $day['tiles'] ), 0, 4 ),
			'notes' => array_slice( self::in_order( $day['notes'] ), 0, self::alone() ? 8 : 3 ),   // of eight the page shows three, and says how many more
			'steps' => array_filter( $steps, static function ( $s ) { return empty( $s['done'] ); } ) ? $steps : array(),
		);
	}

	private static function in_order( $rows ): array {
		$rows = array_values( array_filter( (array) $rows, 'is_array' ) );
		usort( $rows, static function ( $a, $b ) { return (int) ( $a['order'] ?? 50 ) <=> (int) ( $b['order'] ?? 50 ); } );
		return $rows;
	}
}
