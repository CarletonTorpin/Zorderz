<?php
/**
 * ZJOB_Part_Repair — "Log a repair" in the Projects app: the button over the list, a logged repair's line on its card, and its
 * own section when it is opened. The rules, the photos, the houses, and the requests are ZJOB_Repair_Log's.
 *
 * An opened repair says what was repaired and done, by whom, and whether it stands with its home. Why it does not, and
 * the houses it could be joined to, are for an administrator. Never an amount, a phone number, or an email.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Repair {

	public static function init(): void {
		ZJOB_Project_Parts::add( 'repair', array( 'detail' => array( __CLASS__, 'detail' ), 'cards' => array( __CLASS__, 'cards' ) ) );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
	}

	/** "Hall lamp - New cord, Painted": the business's own words for the record. */
	private static function did( array $rec ): string {
		$p    = ZJOB_Repair_Log::products()[ (string) $rec['product'] ] ?? '';
		$w    = ZJOB_Repair_Log::work_kinds();
		$work = array();
		foreach ( array_filter( explode( ',', (string) $rec['work'] ), 'strlen' ) as $k ) {
			$work[] = (string) ( $w[ $k ] ?? '' );
		}
		return implode( ' - ', array_filter( array( $p, implode( ', ', array_filter( $work, 'strlen' ) ) ), 'strlen' ) );
	}

	/**
	 * The name of the customer whose job a nameless repair follows, for whoever may open that job: somebody who picked the
	 * house by its street was never told whose it is.
	 */
	private static function name_for( array $rec, string $own, int $uid ): string {
		if ( '' !== trim( $own ) || '' === (string) $rec['joined_to'] ) {
			return '';
		}
		$p = Zjob_Project::get( (string) $rec['joined_to'] );
		return $p && Zjob_Project_Visibility::may_view_project( $uid, $p ) ? (string) $p['customer_name'] : '';
	}

	/** [ project id => { line } ] for the logged repairs among the cards of a list. */
	public static function cards( array $ids, int $uid ): array {
		$out = array();
		foreach ( ZJOB_Repair_Log::records( $ids ) as $pid => $rec ) {
			$name = self::name_for( $rec, Zjob_Project::customer_facts( (string) $pid )['name'], $uid );
			$did  = self::did( $rec );
			$did  = '' !== $did ? $did : ZJOB_Repair_Log::line( (string) ( $rec['said'] ?? '' ), 60 ); // typed: how it begins
			$bits = array( '' !== $did ? __( 'Repair:', 'zorderz' ) . ' ' . $did : __( 'Repair', 'zorderz' ), $name );
			$out[ (string) $pid ] = array( 'line' => implode( " \xC2\xB7 ", array_filter( $bits, 'strlen' ) ) );
		}
		return $out;
	}

	/** { did, said, by, day, joined, why, homes: [ { id, street, about } ], can_join, name } or null for a Project that is no repair. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $jobs, $visible );
		$pid = (string) ( $project['id'] ?? '' );
		$rec = ZJOB_Repair_Log::records( array( $pid ) )[ $pid ] ?? null;
		if ( ! $rec ) {
			return null;
		}
		$admin  = ZJOB_Repair_Log::is_admin( $uid );
		$joined = '' !== (string) ( $rec['joined_to'] ?? '' );
		$day    = substr( function_exists( 'get_date_from_gmt' ) ? (string) get_date_from_gmt( (string) $rec['created_at'] ) : (string) $rec['created_at'], 0, 10 );
		$homes  = $admin && ! $joined && ZJOB_Repair_Log::current() ? ZJOB_Repair_Log::join_options( $pid, $rec ) : array();
		return array(
			'did'      => self::did( $rec ),
			'said'     => (string) ( $rec['said'] ?? '' ),
			'by'       => ZJOB_Projects_Ajax::person( (int) $rec['user_id'] ),
			'day'      => class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::day_words( $day ) : $day,
			'joined'   => $joined,
			'why'      => $admin && ! $joined ? ZJOB_Repair_Log::why_words( (string) $rec['join_why'] ) : '',
			'can_join' => $admin && ! $joined,
			'name'     => self::name_for( $rec, (string) ( $project['customer_name'] ?? '' ), $uid ),
			'homes'    => array_map( static function ( $h ) {
				return array( 'id' => $h['id'], 'street' => $h['street'], 'about' => implode( " \xC2\xB7 ", array_filter( array( $h['name'], $h['code'], $h['why'] ), 'strlen' ) ) );
			}, $homes ),
		);
	}

	public static function words( $words ): array {
		return array(
			'repLog'       => __( 'Log a repair', 'zorderz' ),
			'repHead'      => __( 'It becomes a project of yours.', 'zorderz' ),
			'repKept'      => __( 'What you picked and typed before is still here.', 'zorderz' ),
			'repFresh'     => __( 'Start again', 'zorderz' ),
			'repLooking'   => __( 'Finding your photos.', 'zorderz' ),
			'repNoPhotos'  => __( 'No photos from you today yet. Take them with the camera first, then come back here.', 'zorderz' ),
			'repTyped'     => __( 'Type it instead', 'zorderz' ),
			'repFromPhotos' => __( 'From my photos', 'zorderz' ),
			'repStep1'     => __( '1. Your photos of today', 'zorderz' ),
			/* translators: %d: how many photos */
			'repStep1Say'  => __( 'Tap a visit to pick all of it, or a photo to pick it or leave it out. Up to %d.', 'zorderz' ),
			/* translators: %d: how many photos */
			'repPicked'    => __( 'Picked: %d', 'zorderz' ),
			/* translators: %d: how many photos */
			'repPhotos'    => __( 'Photos: %d', 'zorderz' ),
			/* translators: %s: a time of day */
			'repPhotoAt'   => __( 'Photo at %s', 'zorderz' ),
			/* translators: %s: a project's code */
			'repOn'        => __( 'Already on %s', 'zorderz' ),
			'repNoPlace'   => __( 'No location', 'zorderz' ),
			'repVague'     => __( 'Location vague', 'zorderz' ),
			'repStep2'     => __( '2. The house', 'zorderz' ),
			'repPickFirst' => __( 'Pick photos first: where they were taken finds the house.', 'zorderz' ),
			'repFind'      => __( 'Find the house', 'zorderz' ),
			'repNear'      => __( 'Looking near your photos.', 'zorderz' ),
			'repGood'      => __( 'The location of your photos is good.', 'zorderz' ),
			'repTooVague'  => __( 'The location of your photos is too vague to be sure.', 'zorderz' ),
			'repUnknown'   => __( 'Your photos have a location, but not how exact it is.', 'zorderz' ),
			'repNone'      => __( 'Your photos have no location, so type the street.', 'zorderz' ),
			'repWorked'    => __( 'You have worked here', 'zorderz' ),
			'repWorkedBy'  => __( 'You have worked near here', 'zorderz' ),
			/* translators: %s: a distance, such as "20 m" */
			'repFrom'      => __( '%s from your photos', 'zorderz' ),
			'repOther'     => __( 'None of these', 'zorderz' ),
			'repTypeIt'    => __( 'Type the street', 'zorderz' ),
			'repOtherSay'  => __( 'Type the street and the customer\'s name', 'zorderz' ),
			'repNoHouse'   => __( 'No house you have worked at is near these photos', 'zorderz' ),
			'repNoHouse2'  => __( 'No house you have worked at and may see is near these photos', 'zorderz' ),
			'repStreet'    => __( 'Street', 'zorderz' ),
			'repCustomer'  => __( 'Customer\'s name', 'zorderz' ),
			'repOptional'  => __( '(optional)', 'zorderz' ),
			'repStep3'     => __( '3. What you repaired', 'zorderz' ),
			'repDid'       => __( 'What you did', 'zorderz' ),
			'repNote'      => __( 'A note, one line (optional)', 'zorderz' ),
			'repSave'      => __( 'Save the repair', 'zorderz' ),
			'repSaving'    => __( 'Saving.', 'zorderz' ),
			'repSaved'     => __( 'Saved.', 'zorderz' ),
			'repSavedHome' => __( 'Saved, with this home\'s history.', 'zorderz' ),
			'repFailed'    => __( 'The repair could not be saved. Try again.', 'zorderz' ),
			'repUnread'    => __( 'That could not be read just now. Try again.', 'zorderz' ),
			'repNeedPhoto' => __( 'Pick at least one of your photos.', 'zorderz' ),
			'repNeedHouse' => __( 'Wait until the house was looked for, or tap Find the house.', 'zorderz' ),
			'repNeedStreet' => __( 'Type the street, or pick a house.', 'zorderz' ),
			'repNeedName'  => __( 'Type the customer\'s name, as they give it to you.', 'zorderz' ),
			'repNeedWhat'  => __( 'Tap what you repaired.', 'zorderz' ),
			'repNeedDid'   => __( 'Tap what you did.', 'zorderz' ),
			'repNeedSay'   => __( 'Say what you repaired.', 'zorderz' ),
			'repNeedAll'   => __( 'Say whose house it is, its street address, and what needs fixing.', 'zorderz' ),
			'repFix'       => __( 'What needs fixing', 'zorderz' ),
			'repAddress'   => __( 'Street address', 'zorderz' ),
			'repTitle'     => __( 'Repair', 'zorderz' ),
			/* translators: 1: a person's name, 2: a day */
			'repBy'        => __( 'Repaired by %1$s, %2$s', 'zorderz' ),
			'repWith'      => __( 'With this home\'s history.', 'zorderz' ),
			'repAlone'     => __( 'On a card of its own.', 'zorderz' ),
			'repJoin'      => __( 'Join it to a home', 'zorderz' ),
			'repJoinNone'  => __( 'No home with this street, or near its photos, to join it to.', 'zorderz' ),
			'repJoining'   => __( 'Joining.', 'zorderz' ),
		) + (array) $words;
	}
}
