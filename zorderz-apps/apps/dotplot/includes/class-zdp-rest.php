<?php
/**
 * ZDP_Rest: Dot Plot's routes under zorderz/v1 (ZDZ_REST_NS). Every one asks ZDP_Access first, for the signed-in person;
 * whose rows are drawn is never read from a request.
 *
 *   GET  /dotplot/plots                 the saved plots this person may open (shelf: the first four, and how many there are)
 *   POST /dotplot/plots                 save one (an administrator)
 *   POST /dotplot/plots/<code>/archive  put one away (its owner or an administrator)
 *   GET  /dotplot/options               what this person may put on a plot: rows, marks, groups, orders, and the Ai's state
 *   POST /dotplot/draw                  a plot, by its code or as a description; the description is checked, never trusted
 *   POST /dotplot/dictate               a sentence turned into a description; nothing is drawn or saved by it
 *   POST /dotplot/retry                 end the Ai's pause (an administrator)
 *
 * A refusal is a sentence: { ok: false, message }.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZDP_Rest' ) ) {

	class ZDP_Rest {

		public static function register_routes(): void {
			$ns  = defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1';
			$add = static function ( string $path, string $method, string $does ) use ( $ns ) {
				register_rest_route( $ns, '/dotplot/' . $path, array( 'methods' => $method, 'callback' => array( __CLASS__, $does ), 'permission_callback' => array( __CLASS__, 'gate' ) ) );
			};
			$add( 'plots', 'GET', 'plots' );
			$add( 'plots', 'POST', 'save' );
			$add( 'plots/(?P<code>DP-\d{4}-\d{4,8})/archive', 'POST', 'archive' );
			$add( 'options', 'GET', 'options' );
			$add( 'draw', 'POST', 'draw' );
			$add( 'dictate', 'POST', 'dictate' );
			$add( 'retry', 'POST', 'retry' );
		}

		/** @return bool|WP_Error */
		public static function gate() {
			$why = ZDP_Access::why_not( (int) get_current_user_id() );
			return '' === $why ? true : new WP_Error( 'zdp_closed', $why, array( 'status' => is_user_logged_in() ? 403 : 401 ) );
		}

		private static function body( $request ): array {
			$b = $request->get_json_params();
			return is_array( $b ) ? $b : (array) $request->get_body_params();
		}

		private static function text( $v ): string {
			return is_scalar( $v ) ? trim( (string) $v ) : '';
		}

		/** An answer, or an error as the page reads one. */
		private static function say( $r, string $as = '' ) {
			if ( is_wp_error( $r ) ) {
				$d = (array) $r->get_error_data();
				return new WP_REST_Response( array( 'ok' => false, 'message' => $r->get_error_message() ), (int) ( $d['status'] ?? 200 ) );
			}
			return new WP_REST_Response( array( 'ok' => true ) + ( '' !== $as ? array( $as => $r ) : (array) $r ), 200 );
		}

		public static function plots( $request ) {
			$uid  = (int) get_current_user_id();
			$all  = '1' === self::text( $request->get_param( 'all' ) );
			$list = array_map( static function ( $p ) use ( $uid ) { return ZDP_Plots::card( $p, $uid ); }, ZDP_Plots::all_for( $uid, $all ? 0 : ZDP_Plots::SHELF ) );
			return self::say( array( 'plots' => $list, 'total' => ZDP_Plots::count_for( $uid ), 'can_save' => ZDP_Access::is_admin( $uid ) ) );
		}

		public static function save( $request ) {
			$b    = self::body( $request );
			$uid  = (int) get_current_user_id();
			$plot = ZDP_Plots::save( $b['spec'] ?? null, $uid, 'private' === self::text( $b['visibility'] ?? '' ) ? 'private' : 'team' );
			return self::say( is_wp_error( $plot ) ? $plot : ZDP_Plots::card( $plot, $uid ), 'plot' );
		}

		public static function archive( $request ) {
			return ZDP_Plots::archive( self::text( $request->get_param( 'code' ) ), (int) get_current_user_id() )
				? self::say( array() )
				: self::say( new WP_Error( 'zdp_none', __( 'There is no such plot.', 'zorderz' ), array( 'status' => 404 ) ) );
		}

		public static function draw( $request ) {
			$b    = self::body( $request );
			$uid  = (int) get_current_user_id();
			$code = self::text( $b['code'] ?? '' );
			if ( '' === $code ) {
				return self::say( ZDP_Grid::draw( $b['spec'] ?? null, $uid ), 'plot' );
			}
			$plot = ZDP_Plots::get( $code, $uid );
			if ( ! $plot ) {
				return self::say( new WP_Error( 'zdp_none', __( 'There is no such plot.', 'zorderz' ), array( 'status' => 404 ) ) );
			}
			ZDP_Plots::opened( $plot['id'] );
			$grid = ZDP_Grid::draw( $plot['spec'], $uid, $code );
			return self::say( is_wp_error( $grid ) ? $grid : $grid + array( 'saved' => ZDP_Plots::card( $plot, $uid ) ), 'plot' );
		}

		public static function options( $request ) {
			$uid  = (int) get_current_user_id();
			$rows = array();
			foreach ( ZDP_Ai::menu( $uid ) as $key => $m ) {
				$marks = array();
				foreach ( $m['marks'] as $mk => $mark ) {
					$marks[] = array( 'key' => $mk, 'label' => $mark['label'], 'family' => $mark['family'], 'money' => $mark['money'] );
				}
				$rows[] = array( 'key' => $key, 'label' => $m['kind']['label'], 'marks' => $marks, 'groups' => (object) $m['kind']['groups'], 'sorts' => (object) ( $m['kind']['sorts'] + ZDP_Rows::dot_sorts() ) );
			}
			$admin = ZDP_Access::is_admin( $uid );
			return self::say( array( 'rows' => $rows, 'most' => array( 'marks' => ZDP_Spec::MARKS, 'steps' => ZDP_Spec::STEPS ), 'can_save' => $admin, 'ai' => ZDP_Ai::availability( $uid ) + array( 'can_retry' => $admin ) ) );
		}

		public static function dictate( $request ) {
			$b    = self::body( $request );
			$uid  = (int) get_current_user_id();
			$spec = ZDP_Ai::plan( wp_strip_all_tags( self::text( $b['say'] ?? '' ) ), $uid );
			if ( is_wp_error( $spec ) ) {
				return new WP_REST_Response( array( 'ok' => false, 'message' => $spec->get_error_message(), 'ai' => ZDP_Ai::availability( $uid ) + array( 'can_retry' => ZDP_Access::is_admin( $uid ) ) ), 200 );
			}
			return self::say( $spec, 'spec' );
		}

		public static function retry( $request ) {
			$uid = (int) get_current_user_id();
			if ( ! ZDP_Access::is_admin( $uid ) ) {
				return self::say( new WP_Error( 'zdp_admin', __( 'Only an administrator can do that.', 'zorderz' ), array( 'status' => 403 ) ) );
			}
			ZDP_Ai::retry();
			return self::say( ZDP_Ai::availability( $uid ) + array( 'can_retry' => true ), 'ai' );
		}
	}
}
