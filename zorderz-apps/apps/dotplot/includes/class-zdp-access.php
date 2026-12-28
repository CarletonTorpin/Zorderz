<?php
/**
 * ZDP_Access: who may open Dot Plot, whose rows a person sees, and whether marks that say something about money are read
 * for them. It decides; it reads no app's records.
 *
 * WHO OPENS IT. Whoever the platform gives the app (ZDZ_Plugin_API::user_can_access_app(), the one ladder every app
 * asks). Never the shared device, never while Demo Mode runs, and never a Privacy View account: the plots name people, and
 * the app has no coded form of them.
 *
 * WHOSE ROWS (the tier):
 *   none  nobody: signed out, or one of the refusals above
 *   own   exactly the person's own row, and the jobs they made, have, or carry the code of
 *   crew  a crew lead (the "Lead a crew" right and somebody in the crew): themselves and their crew
 *   all   an administrator
 *   The production floor has no tier of its own: that it sees every job is about work, and these rows are people.
 *
 * MONEY. A mark that says money came in, or that pay was settled, is read for somebody who sees the company's revenue, or who
 * sees their own commission. The second is for their own row only: leading a crew is oversight, so on rows of people a
 * crew lead needs the company right. A mark a person may not see is never read, and the plot says only that it is not there.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_Access {

	const NONE = 'none';
	const OWN  = 'own';
	const CREW = 'crew';
	const ALL  = 'all';

	/** The rows that are people. */
	const PEOPLE = 'party';

	/** A site switches the whole app off with one filter: no card, no route. */
	public static function on(): bool {
		return (bool) apply_filters( 'zdz_dotplot_enabled', true );
	}

	/** May this person open Dot Plot at all? '' when yes, else why not, as a sentence. */
	public static function why_not( int $uid ): string {
		if ( ! self::on() ) {
			return __( 'Dot Plot is switched off on this site.', 'zorderz' );
		}
		if ( $uid <= 0 ) {
			return __( 'Sign in first.', 'zorderz' );
		}
		if ( self::shared( $uid ) ) {
			return __( 'Dot Plot is not on the shared device.', 'zorderz' );
		}
		if ( class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active() ) {
			return __( 'Dot Plot is not available in Demo Mode.', 'zorderz' );
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return __( 'Dot Plot is not available on this account.', 'zorderz' );
		}
		$may = class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' )
			? (bool) ZDZ_Plugin_API::user_can_access_app( $uid, ZDP_APP_ID )
			: user_can( $uid, 'manage_options' );
		return $may ? '' : __( 'You do not have this app.', 'zorderz' );
	}

	/** The shared device is a device, never a person. */
	public static function shared( int $uid ): bool {
		return ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) )
			|| ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) );
	}

	public static function is_admin( int $uid ): bool {
		return $uid > 0 && ( class_exists( 'ZDZ_Hierarchy' ) ? ZDZ_Hierarchy::is_admin( $uid ) : user_can( $uid, 'manage_options' ) );
	}

	/**
	 * What this person sees of rows of this kind.
	 *
	 * @return array{viewer:int,tier:string,money:bool,people:int[],why:string} people: the accounts whose rows they see
	 *         (own and crew); empty for an administrator, who sees everybody's
	 */
	public static function of( int $uid, string $rows = self::PEOPLE ): array {
		$out = array( 'viewer' => $uid, 'tier' => self::NONE, 'money' => false, 'people' => array(), 'why' => self::why_not( $uid ) );
		if ( '' !== $out['why'] ) {
			return $out;
		}
		$company      = self::may( $uid, 'view_company_revenue' );
		$out['money'] = $company || self::may( $uid, 'view_own_commission' );
		if ( self::is_admin( $uid ) ) {
			$out['tier'] = self::ALL;
			return $out;
		}
		$crew = self::crew_of( $uid );
		if ( $crew ) {
			$out['tier']   = self::CREW;
			$out['people'] = $crew;
			$out['money']  = self::PEOPLE === $rows ? $company : $out['money'];
			return $out;
		}
		$out['tier']   = self::OWN;
		$out['people'] = array( $uid );
		return $out;
	}

	/** The person and the crew they lead; nobody when they lead none. */
	private static function crew_of( int $uid ): array {
		if ( ! class_exists( 'ZDZ_Hierarchy' ) || ! ZDZ_Hierarchy::is_crew_lead( $uid ) ) {
			return array();
		}
		$ids = array_values( array_unique( array_merge( array( $uid ), array_map( 'intval', ZDZ_Hierarchy::get_crew( $uid ) ) ) ) );
		return count( $ids ) > 1 ? $ids : array();
	}

	/** Without the platform's rights nobody sees money. */
	private static function may( int $uid, string $right ): bool {
		return class_exists( 'ZDZ_Data_Permissions' ) && ZDZ_Data_Permissions::can( $uid, $right );
	}
}
