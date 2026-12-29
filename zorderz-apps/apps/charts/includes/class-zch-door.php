<?php
/**
 * What the narrow doors to the Charts hub share.
 *
 * The hub is the business's own computer, so it can do more for this site than draw charts: read a note to say when it
 * matters, read a photo, look through free text for names, say how many customers live on a private street, say what a
 * street is like to walk. Each of those is a door of its own: one class in this folder, one caller name, one flag on
 * the sealed access block and one or two ops. The hub answers such a block with that door's ops and its own health, and
 * with nothing of the business's records, whatever else the block asks for. (ZCH_Agg, the one door that does give
 * figures, gives totals and nothing else.)
 *
 *   block()          the sealed block of a door: its caller, its flag, its ops and health. No scope, no money, no names.
 *   privacy_view()   is the person named, or the person signed in, an account in Privacy View? ZCH_Access decides, and
 *                    it fails closed.
 *   rest(), resting(), wake()
 *                    a door's memory of a hub that did not answer or cannot do this: a time in an option. A time from
 *                    the future (a clock set back) counts for nothing. forget() clears every door's, when an
 *                    administrator connects another hub or changes the keys.
 *   ready()          can this hub do what the door asks? Its health answer says so, in the door's own row ("on" and,
 *                    where a model does the reading, a model). A yes is kept an hour; a hub without the feature is left
 *                    alone for an hour; one that did not answer, for the door's few minutes. No version number is
 *                    compared: a hub that does not know a feature has no row for it.
 *
 * What a door sends goes to the business's own hub and nowhere else, and is kept nowhere on this site: the audit line
 * holds the op, whether it worked, a short code and the time.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Door {

	/** How long a hub without the feature (or with it switched off) is left alone, and how long a yes is kept. */
	const OFF_FOR   = 3600;
	const READY_FOR = 3600;

	/** What the doors remember of the hub, by option name (forget() clears it all). */
	const MEMORY = array(
		'zch_last_fail', 'zch_local_fail', 'zch_local_off', 'zch_notes_ready', 'zch_notes_fail', 'zch_notes_off', 'zch_photos_ready', 'zch_photos_fail', 'zch_photos_off',
		'zch_pv_ready', 'zch_pv_fail', 'zch_pv_off', 'zch_see_ready', 'zch_see_fail', 'zch_see_off', 'zch_see_look', 'zch_agg_on', 'zch_agg_fail', 'zch_agg_off',
	);

	/** The hub, or null when none is connected here (or this is not the live site). */
	public static function client() {
		return ZCH_Hub_Client::from_config();
	}

	/** The access block of one door. */
	public static function block( string $caller, string $flag, array $ops ): array {
		return array(
			'caller'     => $caller,
			$flag        => true,
			'ops'        => array_merge( array( 'health' ), $ops ),
			'scope'      => array(),
			'money'      => false,
			'by_person'  => false,
			'line_items' => 'none',
			'kiosk'      => false,
			'accounts'   => false,
			'invoices'   => 'none',
			'me'         => null,
			'compare'    => false,
		);
	}

	/** Is $uid, or the person signed in, an account in Privacy View? */
	public static function privacy_view( int $uid = 0 ): bool {
		$me = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return ZCH_Access::privacy_view( $uid ) || ZCH_Access::privacy_view( $me );
	}

	/* ── the memory ─────────────────────────────────────────────────────── */

	/** Was this time written less than $for seconds ago? */
	public static function resting( string $option, int $for ): bool {
		$t = (int) get_option( $option, 0 );
		return $t > 0 && $t <= time() && time() - $t < $for;
	}

	public static function rest( string $option ): void {
		update_option( $option, time(), false );
	}

	public static function wake( string $option ): void {
		delete_option( $option );
	}

	/** Another hub, or other keys: nothing the last one said or failed to say counts for it. */
	public static function forget(): void {
		array_map( array( __CLASS__, 'wake' ), self::MEMORY );
	}

	/* ── can the hub do it? ─────────────────────────────────────────────── */

	/**
	 * What one health answer says of a feature: 'on' | 'busy' (too many requests just now) | 'asleep' (no answer, or a
	 * failed one) | 'old' (answered, and does not offer it: it does not know the block, or has no row for the feature, or
	 * has it switched off, or no model set up).
	 */
	public static function feature( $reply, string $row ): string {
		$reply = is_array( $reply ) ? $reply : array();
		$code  = $reply['error']['code'] ?? null;
		if ( 'rate_limited' === $code ) {
			return 'busy';
		}
		if ( empty( $reply['ok'] ) ) {
			return in_array( $code, array( 'forbidden', 'bad_request' ), true ) ? 'old' : 'asleep';
		}
		$d = is_array( $reply['data'] ?? null ) ? $reply['data'] : array();
		$r = is_array( $d[ $row ] ?? null ) ? $d[ $row ] : array();
		if ( 'on' !== ( $r['mode'] ?? '' ) || ( array_key_exists( 'model', $r ) && ( ! is_string( $r['model'] ) || '' === $r['model'] ) ) ) {
			return 'old';
		}
		return 'on';
	}

	/**
	 * Null when the hub can do what the door named $door asks, else 'asleep', 'busy' or 'old', with the door's memory
	 * written: zch_<door>_ready, zch_<door>_fail, zch_<door>_off. $also: a door's own look at the feature's row (true =
	 * ready), asked only when the feature is on; it may note what it learns.
	 */
	public static function ready( $client, string $door, string $row, array $block, string $user, int $wait, ?callable $also = null ): ?string {
		if ( self::resting( 'zch_' . $door . '_ready', self::READY_FOR ) ) {
			return null;
		}
		$h    = $client->call( 'health', array( 'access' => $block ), $user, wp_date( 'Y-m-d' ), $wait );
		$says = self::feature( $h, $row );
		if ( 'on' === $says && null !== $also && true !== $also( $h['data'][ $row ] ) ) {
			$says = 'old';
		}
		if ( 'on' === $says ) {
			self::rest( 'zch_' . $door . '_ready' );
			return null;
		}
		if ( 'asleep' === $says ) {
			self::rest( 'zch_' . $door . '_fail' );
		} elseif ( 'old' === $says ) {
			self::rest( 'zch_' . $door . '_off' );
		}
		return $says;
	}
}
