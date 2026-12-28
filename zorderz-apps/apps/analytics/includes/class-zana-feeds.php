<?php
/**
 * ZANA_Feeds: what advertising cost and who visited the website, day by day, in this site's own tables.
 *
 *   zana_ad_days    a row a day and campaign: spent, clicks, times shown, conversions and their value
 *   zana_web_days   a row a day and: everything ("all"), a channel, a town, or a page. Two addresses that differ in one
 *                   accent or capital are two pages, whatever the database takes for the same letter: name_key tells them apart
 *
 * READING. Once a night each source that is connected (ZANA_Feed_Link) is asked for the days up to yesterday, and again for the
 * days before that may still change: advertising credits a conversion to the day of its click for up to a month, website
 * figures settle within two days. After that, a month a step, the past is read back to HISTORY_MONTHS ago. A span
 * is taken whole or not at all: its rows take the place of the old ones in one transaction. A read that fails is tried again
 * in an hour, three times a day at most, and the figures read before stay.
 *
 * WHAT CAN BE ADDED UP. Everything here is a sum over days, or worked out of sums (a click rate, the length of a visit).
 * People cannot be: somebody who came on two days is two visitors, so that figure is always called "visitors, day by day".
 *
 * Campaigns that were paused or ended since count for the days they ran: what a month cost does not change afterwards.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZANA_Feeds {

	const ADS_VERSION    = 'v26';                 // the edition asked unless another one is typed on the Credentials page
	const ADS_BASE       = 'https://googleads.googleapis.com/';
	const WEB_BASE       = 'https://analyticsdata.googleapis.com/v1beta/properties/';
	const DB_OPTION      = 'zana_feeds_db';
	const DB_VERSION     = '1';
	const STATE_OPT      = 'zana_feeds_state';    // feed => { account, from, through, read_day, ok_at, currency, tries: { day, n } }
	const CRON           = 'zana_feeds';          // every night
	const STEP           = 'zana_feeds_step';     // one read; it asks for the next one while there is work
	const AGAIN_DAYS     = array( 'ads' => 30, 'web' => 3 );
	const HISTORY_MONTHS = 36;
	const TRIES          = 3;
	const TOP            = 50;                    // towns and pages kept a day; the rest are one row, "(other)"
	const NAME_MAX       = 150;

	public static function boot(): void {
		self::maybe_install();
		add_action( self::CRON, array( __CLASS__, 'step' ) );
		add_action( self::STEP, array( __CLASS__, 'step' ) );
		if ( is_admin() || wp_doing_cron() ) {
			self::schedule();
		}
	}

	public static function table( string $feed ): string {
		global $wpdb;
		return $wpdb->prefix . ( 'ads' === $feed ? 'zana_ad_days' : 'zana_web_days' );
	}

	public static function maybe_install(): void {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$c = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::table( 'ads' ) . " (
			day date NOT NULL,
			campaign_id varchar(32) NOT NULL,
			campaign varchar(190) NOT NULL DEFAULT '',
			spent decimal(14,2) NOT NULL DEFAULT 0,
			clicks bigint(20) unsigned NOT NULL DEFAULT 0,
			shown bigint(20) unsigned NOT NULL DEFAULT 0,
			conversions decimal(12,2) NOT NULL DEFAULT 0,
			conversion_value decimal(14,2) NOT NULL DEFAULT 0,
			PRIMARY KEY  (day,campaign_id)
		) {$c};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'web' ) . " (
			day date NOT NULL,
			kind varchar(10) NOT NULL,
			name_key char(32) NOT NULL DEFAULT '',
			name varchar(150) NOT NULL DEFAULT '',
			sessions bigint(20) unsigned NOT NULL DEFAULT 0,
			engaged bigint(20) unsigned NOT NULL DEFAULT 0,
			visitors bigint(20) unsigned NOT NULL DEFAULT 0,
			new_visitors bigint(20) unsigned NOT NULL DEFAULT 0,
			views bigint(20) unsigned NOT NULL DEFAULT 0,
			seconds bigint(20) unsigned NOT NULL DEFAULT 0,
			conversions decimal(12,2) NOT NULL DEFAULT 0,
			PRIMARY KEY  (day,kind,name_key)
		) {$c};" );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/* ─────────────────────────── when ─────────────────────────── */

	/** The nightly read is planned while a source can be read, and only then. $soon: one read in a minute too. */
	public static function schedule( bool $soon = false ): void {
		if ( ! ZANA_Feed_Link::ready( 'ads' ) && ! ZANA_Feed_Link::ready( 'web' ) ) {
			self::clear_scheduled();
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( ( new DateTimeImmutable( 'tomorrow 04:20', wp_timezone() ) )->getTimestamp(), 'daily', self::CRON );
		}
		if ( $soon && ! wp_next_scheduled( self::STEP ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STEP );
		}
	}

	public static function clear_scheduled(): void {
		wp_clear_scheduled_hook( self::CRON );
		wp_clear_scheduled_hook( self::STEP );
	}

	/** Today by the site's clock. */
	public static function today(): string {
		return ( new DateTimeImmutable( '@' . ( null === ZANA_Feed_Link::$now ? time() : (int) ZANA_Feed_Link::$now ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	private static function add( string $day, string $change ): string {
		return ( new DateTimeImmutable( $day . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->modify( $change )->format( 'Y-m-d' );
	}

	/**
	 * How far a source was read, for the account that is set now: { account, from, through, read_day, ok_at, currency, tries }.
	 * Another account's reach is no reach: its days are read anew.
	 */
	public static function state( string $feed ): array {
		$all  = get_option( self::STATE_OPT, array() );
		$s    = is_array( $all ) && is_array( $all[ $feed ] ?? null ) ? $all[ $feed ] : array();
		$none = array( 'account' => '', 'from' => '', 'through' => '', 'read_day' => '', 'ok_at' => 0, 'currency' => '', 'tries' => array( 'day' => '', 'n' => 0 ) );
		$now  = ZANA_Feed_Link::account( $feed );
		return '' !== $now && $now !== (string) ( $s['account'] ?? '' ) ? $none : $s + $none;
	}

	private static function keep_state( string $feed, array $s ): void {
		$all          = get_option( self::STATE_OPT, array() );
		$all          = is_array( $all ) ? $all : array();
		$all[ $feed ] = $s;
		update_option( self::STATE_OPT, $all, false );
	}

	/** The span that is due now: [ from, to, recent? ], or null. Pure. The last days first, then the past, a month at a time. */
	public static function due( string $feed, array $s, string $today ): ?array {
		$yesterday = self::add( $today, '-1 day' );
		if ( $today !== $s['read_day'] ) {
			$from = '' === $s['through'] ? self::add( $yesterday, '-30 days' ) : min( $yesterday, self::add( $s['through'], '-' . self::AGAIN_DAYS[ $feed ] . ' days' ) );
			return array( '' !== $s['from'] ? max( $s['from'], $from ) : $from, $yesterday, true );
		}
		$floor = substr( self::add( substr( $today, 0, 8 ) . '01', '-' . self::HISTORY_MONTHS . ' months' ), 0, 10 );
		if ( '' === $s['from'] || $s['from'] <= $floor ) {
			return null;
		}
		$to = self::add( $s['from'], '-1 day' );
		return array( max( $floor, substr( $to, 0, 8 ) . '01' ), $to, false );
	}

	/** One read, for the first source that has one due; then the next is planned. */
	public static function step(): void {
		$today = self::today();
		$more  = 0;
		$did   = false;
		foreach ( array_keys( ZANA_Feed_Link::FEEDS ) as $feed ) {
			if ( ! ZANA_Feed_Link::ready( $feed ) ) {
				continue;
			}
			$s   = self::state( $feed );
			$due = self::due( $feed, $s, $today );
			if ( null === $due || ( $today === $s['tries']['day'] && (int) $s['tries']['n'] >= self::TRIES ) ) {
				continue;
			}
			if ( $did ) {
				$more = max( $more, 1 );
				continue;
			}
			$did = true;
			$why = self::read( $feed, $due[0], $due[1], $due[2] );
			if ( '' !== $why ) {
				$more = max( $more, HOUR_IN_SECONDS );
			} elseif ( null !== self::due( $feed, self::state( $feed ), $today ) ) {
				$more = max( $more, 1 );
			}
		}
		if ( $more && ! wp_next_scheduled( self::STEP ) ) {
			wp_schedule_single_event( time() + max( MINUTE_IN_SECONDS, $more ), self::STEP );
		}
	}

	/** The last days of a source, at once (the button on the Credentials page); '' or why not. */
	public static function read_recent( string $feed ): string {
		$s             = self::state( $feed );
		$s['read_day'] = '';
		$due           = self::due( $feed, $s, self::today() );
		return self::read( $feed, $due[0], $due[1], true );
	}

	/** Read one span and keep it: '' or why not. */
	private static function read( string $feed, string $from, string $to, bool $recent ): string {
		$today = self::today();
		$s     = self::state( $feed );
		$fresh = '' === $s['through'];
		$got   = 'ads' === $feed ? self::ask_ads( $from, $to ) : self::ask_web( $from, $to );
		$why   = $got['why'];
		if ( '' === $why && ! self::keep( $feed, $from, $to, $got['rows'], $fresh ) ) {
			$why = 'not_kept';
			ZANA_Feed_Link::set_status( $feed, 'error', $why );
		}
		if ( '' !== $why ) {
			$s['tries'] = array( 'day' => $today, 'n' => $today === $s['tries']['day'] ? (int) $s['tries']['n'] + 1 : 1 );
			self::keep_state( $feed, $s );
			error_log( 'Zorderz Analytics: "' . ZANA_Feed_Link::FEEDS[ $feed ] . '" could not be read (' . $why . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a short word, no key and no figure
			return $why;
		}
		$s['account'] = ZANA_Feed_Link::account( $feed );
		$s['from']    = '' === $s['from'] ? $from : min( $s['from'], $from );
		$s['through'] = max( $s['through'], $to );
		$s['ok_at']   = null === ZANA_Feed_Link::$now ? time() : (int) ZANA_Feed_Link::$now;
		$s['tries']   = array( 'day' => '', 'n' => 0 );
		if ( $recent ) {
			$s['read_day'] = $today;
		}
		if ( '' !== $got['currency'] ) {
			$s['currency'] = $got['currency'];
		}
		self::keep_state( $feed, $s );
		return '';
	}

	/* ─────────────────────────── asking ─────────────────────────── */

	/** The advertising account's days: { why, rows, currency }. */
	private static function ask_ads( string $from, string $to ): array {
		$account = ZANA_Feed_Link::account( 'ads' );
		$query   = 'SELECT segments.date, campaign.id, campaign.name, metrics.cost_micros, metrics.clicks, metrics.impressions, metrics.conversions, metrics.conversions_value, customer.currency_code'
			. " FROM campaign WHERE segments.date BETWEEN '{$from}' AND '{$to}'";
		list( $json, $why ) = ZANA_Feed_Link::ask( 'ads', self::ADS_BASE . ZANA_Feed_Link::version() . "/customers/{$account}/googleAds:searchStream", array( 'query' => $query ), array( 'developer-token' => ZANA_Feed_Link::developer_token() ) );
		return '' !== $why ? array( 'why' => $why, 'rows' => array(), 'currency' => '' ) : self::ads_rows( $json, $from, $to );
	}

	/** A number an answer gives, never below zero. */
	private static function num( $v ): float {
		return is_numeric( $v ) ? max( 0.0, (float) $v ) : 0.0;
	}

	/** The answer's parts as rows, by day and campaign. Pure. A part that is not of the asked days makes the answer a bad one. */
	public static function ads_rows( array $json, string $from, string $to ): array {
		$bad = array( 'why' => 'bad_answer', 'rows' => array(), 'currency' => '' );
		$out = array( 'why' => '', 'rows' => array(), 'currency' => '' );
		foreach ( $json as $part ) {
			if ( ! is_array( $part ) || ! is_array( $part['results'] ?? array() ) ) {
				return $bad;
			}
			foreach ( $part['results'] ?? array() as $r ) {
				$day = (string) ( $r['segments']['date'] ?? '' );
				$id  = (string) ( $r['campaign']['id'] ?? '' );
				if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || $day < $from || $day > $to || ! preg_match( '/^\d{1,32}$/', $id ) ) {
					return $bad;
				}
				$m   = is_array( $r['metrics'] ?? null ) ? $r['metrics'] : array();
				$row = $out['rows'][ $day . '|' . $id ] ?? array( 'day' => $day, 'campaign_id' => $id, 'campaign' => '', 'spent' => 0.0, 'clicks' => 0, 'shown' => 0, 'conversions' => 0.0, 'conversion_value' => 0.0 );
				$row['campaign']          = mb_substr( trim( sanitize_text_field( (string) ( $r['campaign']['name'] ?? '' ) ) ), 0, 190 );
				$row['spent']            += self::num( $m['costMicros'] ?? 0 ) / 1000000;
				$row['clicks']           += (int) self::num( $m['clicks'] ?? 0 );
				$row['shown']            += (int) self::num( $m['impressions'] ?? 0 );
				$row['conversions']      += self::num( $m['conversions'] ?? 0 );
				$row['conversion_value'] += self::num( $m['conversionsValue'] ?? 0 );
				$out['rows'][ $day . '|' . $id ] = $row;
				$code = strtoupper( (string) ( $r['customer']['currencyCode'] ?? '' ) );
				if ( preg_match( '/^[A-Z]{3}$/', $code ) ) {
					$out['currency'] = $code;
				}
			}
		}
		$out['rows'] = array_values( $out['rows'] );
		return $out;
	}

	/** What is asked of the website's property: kind => [ dimension, metrics ]. */
	const WEB_ASKS = array(
		'all'     => array( '', array( 'sessions', 'engagedSessions', 'totalUsers', 'newUsers', 'screenPageViews', 'averageSessionDuration', 'keyEvents' ) ),
		'channel' => array( 'sessionDefaultChannelGroup', array( 'sessions', 'engagedSessions', 'totalUsers', 'keyEvents' ) ),
		'town'    => array( 'city', array( 'sessions', 'engagedSessions', 'totalUsers', 'keyEvents' ) ),
		'page'    => array( 'pagePath', array( 'screenPageViews', 'sessions', 'engagedSessions' ) ),
	);

	private static function ask_web( string $from, string $to ): array {
		$out = array( 'why' => '', 'rows' => array(), 'currency' => '' );
		$url = self::WEB_BASE . ZANA_Feed_Link::account( 'web' ) . ':runReport';
		foreach ( self::WEB_ASKS as $kind => list( $by, $metrics ) ) {
			$name                = static function ( $n ) { return array( 'name' => $n ); };
			list( $json, $why )  = ZANA_Feed_Link::ask( 'web', $url, array(
				'dateRanges' => array( array( 'startDate' => $from, 'endDate' => $to ) ),
				'dimensions' => array_map( $name, '' === $by ? array( 'date' ) : array( 'date', $by ) ),
				'metrics'    => array_map( $name, $metrics ),
				'orderBys'   => array( array( 'metric' => array( 'metricName' => $metrics[0] ), 'desc' => true ) ),
				'limit'      => 50000,
			) );
			$rows = '' === $why ? self::web_rows( $kind, $json, $from, $to ) : null;
			if ( null === $rows ) {
				return array( 'why' => '' !== $why ? $why : 'bad_answer', 'rows' => array(), 'currency' => '' );
			}
			$out['rows'] = array_merge( $out['rows'], $rows );
		}
		return $out;
	}

	/** One report as rows; null when it is not of the asked days. Pure. Of towns and pages the first TOP a day, the rest as one. */
	public static function web_rows( string $kind, array $json, string $from, string $to ): ?array {
		if ( ! is_array( $json['rows'] ?? array() ) ) {
			return null;
		}
		$metrics = self::WEB_ASKS[ $kind ][1];
		$out     = array();
		$kept    = array();
		foreach ( $json['rows'] ?? array() as $r ) {
			$d = (string) ( $r['dimensionValues'][0]['value'] ?? '' );
			if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $d, $m ) ) {
				return null;
			}
			$day = "{$m[1]}-{$m[2]}-{$m[3]}";
			if ( $day < $from || $day > $to ) {
				return null;
			}
			$v = array();
			foreach ( $metrics as $i => $name ) {
				$v[ $name ] = self::num( $r['metricValues'][ $i ]['value'] ?? 0 );
			}
			$label = 'all' === $kind ? '' : mb_substr( trim( sanitize_text_field( (string) ( $r['dimensionValues'][1]['value'] ?? '' ) ) ), 0, self::NAME_MAX );
			$key   = $day . '|' . $label;
			if ( ! isset( $out[ $key ] ) && 'all' !== $kind && 'channel' !== $kind ) {
				if ( ( $kept[ $day ] ?? 0 ) >= self::TOP ) {
					$label = '(other)';
					$key   = $day . '|(other)';
				} else {
					$kept[ $day ] = ( $kept[ $day ] ?? 0 ) + 1;
				}
			}
			$row                  = $out[ $key ] ?? array( 'day' => $day, 'kind' => $kind, 'name_key' => md5( $label ), 'name' => $label, 'sessions' => 0, 'engaged' => 0, 'visitors' => 0, 'new_visitors' => 0, 'views' => 0, 'seconds' => 0, 'conversions' => 0.0 );
			$row['sessions']     += (int) ( $v['sessions'] ?? 0 );
			$row['engaged']      += (int) ( $v['engagedSessions'] ?? 0 );
			$row['visitors']     += (int) ( $v['totalUsers'] ?? 0 );
			$row['new_visitors'] += (int) ( $v['newUsers'] ?? 0 );
			$row['views']        += (int) ( $v['screenPageViews'] ?? 0 );
			$row['seconds']      += (int) round( ( $v['averageSessionDuration'] ?? 0 ) * ( $v['sessions'] ?? 0 ) );
			$row['conversions']  += $v['keyEvents'] ?? 0;
			$out[ $key ]          = $row;
		}
		return array_values( $out );
	}

	/* ─────────────────────────── keeping ─────────────────────────── */

	/** Put a span's rows in the place of what was there, all or none. $all: another account's days go too. */
	private static function keep( string $feed, string $from, string $to, array $rows, bool $all ): bool {
		global $wpdb;
		$t = self::table( $feed );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- the app's own table; every value goes through prepare()
		$wpdb->query( 'START TRANSACTION' );
		$ok = false !== ( $all ? $wpdb->query( "DELETE FROM {$t}" ) : $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE day >= %s AND day <= %s", $from, $to ) ) );
		foreach ( array_chunk( $rows, 200 ) as $part ) {
			$cols = array_keys( $part[0] );
			$sql  = array();
			$vals = array();
			foreach ( $part as $r ) {
				$sql[] = '(' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')';
				foreach ( $r as $v ) {
					$vals[] = is_float( $v ) ? number_format( $v, 2, '.', '' ) : (string) $v;
				}
			}
			$ok = $ok && false !== $wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (" . implode( ',', $cols ) . ') VALUES ' . implode( ',', $sql ), $vals ) );
		}
		$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return $ok;
	}

	/* ─────────────────────────── adding up ─────────────────────────── */

	/** The part of a span that was read: [ from, to ], or null when none of it was. */
	public static function covered( string $feed, string $from, string $to ): ?array {
		$s = self::state( $feed );
		if ( '' === $s['through'] || $from > $s['through'] || $to < $s['from'] ) {
			return null;
		}
		return array( max( $from, $s['from'] ), min( $to, $s['through'] ) );
	}

	/** Advertising over a span: { spent, clicks, shown, conversions, value, campaigns: [ the same with name ], currency }. */
	public static function ads( string $from, string $to ): array {
		global $wpdb;
		$t    = self::table( 'ads' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the app's own table
			"SELECT campaign_id, SUM(spent) AS all_spent, SUM(clicks) AS all_clicks, SUM(shown) AS all_shown, SUM(conversions) AS all_conversions, SUM(conversion_value) AS all_value, MAX(day) AS last_day
			   FROM {$t} WHERE day >= %s AND day <= %s GROUP BY campaign_id ORDER BY all_spent DESC, campaign_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table name
			$from, $to
		), ARRAY_A );
		ZANA_Ledger_Figures::db_ok();
		$out = array( 'spent' => 0.0, 'clicks' => 0, 'shown' => 0, 'conversions' => 0.0, 'value' => 0.0, 'campaigns' => array(), 'currency' => self::state( 'ads' )['currency'] );
		foreach ( $rows as $r ) {
			$c = array( 'name' => self::campaign_name( (string) $r['campaign_id'], (string) $r['last_day'] ), 'spent' => (float) $r['all_spent'], 'clicks' => (int) $r['all_clicks'], 'shown' => (int) $r['all_shown'], 'conversions' => (float) $r['all_conversions'], 'value' => (float) $r['all_value'] );
			foreach ( array( 'spent', 'clicks', 'shown', 'conversions', 'value' ) as $k ) {
				$out[ $k ] += $c[ $k ];
			}
			$out['campaigns'][] = $c;
		}
		return $out;
	}

	/** A campaign under the name it had last. */
	private static function campaign_name( string $id, string $day ): string {
		global $wpdb;
		$t = self::table( 'ads' );
		$n = (string) $wpdb->get_var( $wpdb->prepare( "SELECT campaign FROM {$t} WHERE day = %s AND campaign_id = %s", $day, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table
		/* translators: %s: a campaign's number */
		return '' !== $n ? $n : sprintf( __( 'Campaign %s', 'zorderz' ), $id );
	}

	/** Website traffic over a span: { all: row, channel: [ rows ], town: [ rows ], page: [ rows ] }, each list the biggest first. */
	public static function web( string $from, string $to, int $top = 15 ): array {
		global $wpdb;
		$t   = self::table( 'web' );
		$out = array();
		foreach ( array_keys( self::WEB_ASKS ) as $kind ) {
			$by   = 'page' === $kind ? 'views' : 'sessions';
			$rows = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the app's own table
				"SELECT MAX(name) AS all_name, SUM(sessions) AS all_sessions, SUM(engaged) AS all_engaged, SUM(visitors) AS all_visitors, SUM(new_visitors) AS all_new_visitors, SUM(views) AS all_views, SUM(seconds) AS all_seconds, SUM(conversions) AS all_conversions
				   FROM {$t} WHERE kind = %s AND day >= %s AND day <= %s AND name NOT IN ('(other)','(not set)') GROUP BY name_key ORDER BY all_{$by} DESC, all_name LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own names
				$kind, $from, $to, 'all' === $kind ? 1 : $top
			), ARRAY_A );
			ZANA_Ledger_Figures::db_ok();
			foreach ( $rows as $i => $r ) {
				$rows[ $i ] = array();
				foreach ( $r as $k => $v ) {
					$k                = substr( $k, 4 ); // a sum has a name of its own in the statement: a database may take the column's for the sum's
					$rows[ $i ][ $k ] = 'name' === $k ? (string) $v : ( 'conversions' === $k ? (float) $v : (int) $v );
				}
			}
			$out[ $kind ] = 'all' === $kind ? ( $rows[0] ?? array() ) : $rows;
		}
		return $out;
	}

	/** How far a source was read, in words. */
	public static function reach_words( string $feed ): string {
		$s = self::state( $feed );
		if ( '' === $s['through'] ) {
			return __( 'Nothing was read yet.', 'zorderz' );
		}
		$day = static function ( string $d ): string {
			return (string) wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y', strtotime( $d . ' 12:00:00 UTC' ), new DateTimeZone( 'UTC' ) );
		};
		/* translators: 1: a day, 2: a day */
		return sprintf( __( 'Read: every day from %1$s to %2$s.', 'zorderz' ), $day( $s['from'] ), $day( $s['through'] ) );
	}
}
