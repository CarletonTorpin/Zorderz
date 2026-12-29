<?php
/**
 * Stand-ins for the tests of a chat of totals only (ChatAggLaneTest, ChatAggFloorTest). Not a test file itself.
 *
 *   - Privacy View as ZANA_Agg_Lane asks it: who is on, at which level, and whether the chat's switch is off; one kernel
 *     that knows the level but has no switch, and one that knows neither;
 *   - Charts' door for the level, which answers what a test puts there and keeps what it was asked;
 *   - the chat's in-memory database, which can also list one account's chats;
 *   - Zdz_Test_Agg: puts them in the lane's place and takes them out again.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/assistant-doubles.php';

if ( ! defined( 'ZANA_DIR' ) ) {
	define( 'ZANA_DIR', dirname( __DIR__, 3 ) . '/zorderz-apps/apps/analytics/' );
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-business-profile.php';
foreach ( array( 'markers', 'db', 'sealed', 'allowance', 'llm-client', 'turn-timings', 'pseudonym-route', 'chat', 'agg-lane' ) as $zdz_agg_part ) {
	require_once ZANA_DIR . 'includes/class-zana-' . $zdz_agg_part . '.php';
}
unset( $zdz_agg_part );

if ( ! class_exists( 'Zdz_Test_Agg_Kernel' ) ) {

	class Zdz_Test_Agg_Kernel {
		public static $on     = array();   // account => true: in Privacy View
		public static $level  = array();   // account => its level
		public static $off    = array();   // account => true: the chat's own switch is off
		public static $throws = false;

		public static function reset(): void {
			self::$on     = array();
			self::$level  = array();
			self::$off    = array();
			self::$throws = false;
		}
		public static function is_on( $uid = null ) { return ! empty( self::$on[ (int) $uid ] ); }
		public static function level( $uid = null ) { return self::is_on( $uid ) ? ( self::$level[ (int) $uid ] ?? '' ) : ''; }
		public static function chat_aggregate( $uid = 0 ) {
			if ( self::$throws ) {
				throw new RuntimeException( 'not readable now' );
			}
			return 'aggregate' === self::level( $uid ) && empty( self::$off[ (int) $uid ] );
		}
	}

	/** Knows the level; has no switch for the chat. */
	class Zdz_Test_Agg_Kernel_Level {
		public static function is_on( $uid = null ) { return Zdz_Test_Agg_Kernel::is_on( $uid ); }
		public static function level( $uid = null ) { return Zdz_Test_Agg_Kernel::level( $uid ); }
	}

	/** Knows no levels at all. */
	class Zdz_Test_Agg_Kernel_Plain {
		public static function is_on( $uid = null ) { return Zdz_Test_Agg_Kernel::is_on( $uid ); }
	}

	/** Charts' door for the level: answers $next, or throws it. */
	class Zdz_Test_Agg_Door {
		const NOTES = array(
			'A group with fewer than %d customers is never listed here and is in no total.',
			'A job can carry several details, so these groups overlap.',
		);
		public static $next  = null;
		public static $asked = array();
		public static function ask( $uid, $question, $via = null ) {
			self::$asked[] = array( $uid, $question, $via );
			if ( self::$next instanceof \Throwable ) {
				throw self::$next;
			}
			return self::$next;
		}
	}

	class Zdz_Test_Agg_Hub {
		public static $says = 'Charts hub unavailable: the hub computer may be asleep or offline.';
		public static function unavailable() { return array( 'ok' => false, 'error' => array( 'code' => 'hub_unavailable', 'message' => self::$says ) ); }
	}

	/** The chat's database, which also lists the chats of one account. */
	class Zdz_Test_Agg_DB extends ZDZ_Test_Asst_DB {
		public function get_col( $sql ) {
			$this->log[] = (string) $sql;
			if ( preg_match( '/^SELECT id FROM wp_zana_sessions WHERE user_id = (\d+)$/', (string) $sql, $m ) ) {
				return array_map( 'strval', array_keys( array_filter( $this->sessions, function ( $r ) use ( $m ) { return (int) $r['user_id'] === (int) $m[1]; } ) ) );
			}
			return array();
		}
	}

	class Zdz_Test_Agg {

		const TOTALS = 9;    // in Privacy View, at the level "aggregate", the chat's switch on
		const SWITCH = 12;   // the same, the chat's switch off
		const PLAIN  = 8;    // in Privacy View, no level
		const OWNER  = 1;    // an administrator
		const SALES  = 7;    // a salesperson

		/** The lane asks the stand-ins; the people above exist; $as is signed in. */
		public static function up( int $as = self::TOTALS ): void {
			Zdz_Test_Agg_Kernel::reset();
			Zdz_Test_Agg_Kernel::$on    = array( self::TOTALS => true, self::SWITCH => true, self::PLAIN => true );
			Zdz_Test_Agg_Kernel::$level = array( self::TOTALS => 'aggregate', self::SWITCH => 'aggregate' );
			Zdz_Test_Agg_Kernel::$off   = array( self::SWITCH => true );
			Zdz_Test_Agg_Door::$asked   = array();
			Zdz_Test_Agg_Door::$next    = null;
			self::set( array( 'kernel' => 'Zdz_Test_Agg_Kernel', 'door' => 'Zdz_Test_Agg_Door', 'hub' => 'Zdz_Test_Agg_Hub', 'carried' => array(), 'carried_uid' => 0 ) );
			$GLOBALS['zdz_test_user_roles']   = array(
				self::TOTALS => array( 'administrator' ),
				self::SWITCH => array( 'administrator' ),
				self::PLAIN  => array( 'administrator' ),
				self::OWNER  => array( 'administrator' ),
				self::SALES  => array( 'zdz_sales' ),
			);
			$GLOBALS['zdz_test_current_user'] = $as;
		}

		/** The lane asks what it asks on a site. */
		public static function down(): void {
			Zdz_Test_Agg_Kernel::reset();
			self::set( array( 'kernel' => 'ZDZ_Privacy_View', 'door' => 'ZCH_Agg', 'hub' => 'ZCH_Hub_Client', 'carried' => array(), 'carried_uid' => 0 ) );
		}

		public static function set( array $props ): void {
			foreach ( $props as $k => $v ) {
				$p = new ReflectionProperty( 'ZANA_Agg_Lane', $k );
				$p->setAccessible( true );
				$p->setValue( null, $v );
			}
		}

		/* What Charts' door answers. */

		/** An "ok" body: figures by group and period, every field as the door writes it; $over replaces fields. */
		public static function body( array $over = array() ): array {
			return $over + array(
				'status'        => 'ok',
				'kind'          => 'number',
				'title'         => 'Jobs in Springfield, 2025',
				'chips'         => array(
					array( 'kind' => 'measure', 'label' => 'Jobs' ),
					array( 'kind' => 'when', 'label' => '2025' ),
					array( 'kind' => 'town', 'label' => 'Springfield' ),
				),
				'read_as'       => array( 'Measure: jobs', 'Dates: 2025', 'Towns: Springfield' ),
				'measure'       => array( 'key' => 'jobs', 'label' => 'Jobs' ),
				'split'         => array( 'key' => 'none', 'label' => 'No split' ),
				'grain'         => array( 'key' => 'none', 'label' => 'No time split' ),
				'spec'          => array( 'measure' => 'jobs', 'periods' => array( '2025' ), 'filters' => array( 'areas' => array( 'Springfield' ) ) ),
				'min_customers' => 5,
				'meta'          => array( 'date' => '2026-06-14' ),
				'caption'       => '',
				'notes'         => array(),
				'periods'       => array( '2025' ),
				'groups'        => array( 'All jobs' ),
				'rows'          => array( array( '2025', 'All jobs', 120, false ) ),
				'total'         => array( 'value' => 120, 'customers' => 111, 'jobs' => 120, 'revenue' => 98765.5 ),
			);
		}

		/** A table by town. */
		public static function towns( array $over = array() ): array {
			return self::body( $over + array(
				'kind'    => 'chart',
				'title'   => 'Revenue by town, 2025',
				'chips'   => array( array( 'kind' => 'measure', 'label' => 'Revenue' ), array( 'kind' => 'when', 'label' => '2025' ), array( 'kind' => 'split', 'label' => 'By town' ) ),
				'measure' => array( 'key' => 'revenue', 'label' => 'Revenue' ),
				'split'   => array( 'key' => 'area', 'label' => 'Town' ),
				'spec'    => array( 'measure' => 'revenue', 'periods' => array( '2025' ), 'split' => 'area' ),
				'notes'   => array( 'A group with fewer than 5 customers is never listed here and is in no total.' ),
				'periods' => array( '2025' ),
				'groups'  => array( 'Springfield', 'Northtown' ),
				'rows'    => array( array( '2025', 'Springfield', 12345.5, false ), array( '2025', 'Northtown', 1001, false ) ),
				'total'   => array( 'value' => 13346.5 ),
			) );
		}
	}
}
