<?php
/**
 * Deleting a person: what WordPress's own page cannot say.
 *
 * WordPress counts posts. For somebody with jobs, visits, and hours in Zorderz its "Delete Users" page says "This user
 * does not have any content." This adds what is true: what is still open on their name, that the work stays and the name
 * does not, and how to keep the name. It deletes nothing and stops nothing.
 *
 * An app says what is open on a person through the filter `zdz_person_open_work` ( string[] $lines, int $user_id ):
 * short words, such as "2 open jobs".
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Leaving_Person {

	public static function init(): void {
		add_action( 'delete_user_form', array( __CLASS__, 'form' ), 10, 2 );
	}

	/** What is open on this person, in the apps' own words. */
	public static function open_work( int $user_id ): array {
		$out = array();
		foreach ( (array) apply_filters( 'zdz_person_open_work', array(), $user_id ) as $line ) {
			$line = is_scalar( $line ) ? trim( wp_strip_all_tags( (string) $line ) ) : '';
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * On WordPress's own "Delete Users" page, above its button.
	 *
	 * @param WP_User $me  Who deletes.
	 * @param int[]   $ids Who is deleted.
	 */
	public static function form( $me, $ids = array() ): void {
		echo '<h2>' . esc_html__( 'In Zorderz', 'zorderz' ) . '</h2>';
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$u    = get_userdata( $id );
			$open = $u ? self::open_work( $id ) : array();
			if ( $open ) {
				/* translators: 1: a person's name, 2: what is open on them, for example "2 open jobs, 1 visit to come" */
				echo '<p><strong>' . esc_html( sprintf( __( '%1$s has %2$s. See to this first.', 'zorderz' ), $u->display_name, implode( ', ', $open ) ) ) . '</strong></p>';
			}
		}
		echo '<p>' . esc_html__( 'What a deleted person did stays: their jobs, visits, hours, messages, and notes. Their name does not: others read "Someone who left" in its place, and no longer see their direct messages with this person.', 'zorderz' ) . '</p>';
		echo '<p>' . esc_html__( 'To keep the name, do not delete the account. Take away its role on the Users page, and its apps on Zorderz → User Management.', 'zorderz' ) . '</p>';
	}
}

ZDZ_Leaving_Person::init();
