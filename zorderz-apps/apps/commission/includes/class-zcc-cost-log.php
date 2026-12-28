<?php
/**
 * ZCC_Cost_Log: the history of the cost book. Which cost was changed, by whom, when, from what, to what, and where: one row
 * for every entry that ZCC_Cost_Book::write() changed, never altered afterwards. A commission that looks different from last
 * week's can be explained by it.
 *
 * Table `zcc_cost_log` (db/migrate-1.3.0.php). The two entries are kept as JSON, so that a later kind of cost needs no other
 * column. Only administrators who may see costs read it (the Costs tab).
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Cost_Log {

	/** Where a cost can be changed. */
	const HOW = [ 'screen', 'file', 'pack', 'undo', 'moved' ];

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zcc_cost_log';
	}

	/** One change. A null entry: there was none before, or there is none now. */
	public static function add( string $item_id, ?array $was, ?array $now, int $by, string $how ): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return;
		}
		$bare = static function ( ?array $e ): ?string {
			return null === $e ? null : (string) wp_json_encode( array_diff_key( $e, [ 'by' => 1, 'at' => 1, 'before' => 1 ] ) );   // what counted before has a row of its own
		};
		$wpdb->insert( self::table(), [
			'item_id'    => mb_substr( $item_id, 0, 80 ),
			'changed_at' => gmdate( 'Y-m-d H:i:s' ),
			'changed_by' => max( 0, $by ),
			'how'        => in_array( $how, self::HOW, true ) ? $how : 'screen',
			'was_json'   => $bare( $was ),
			'now_json'   => $bare( $now ),
		] );
	}

	/**
	 * The newest changes, of one item or of all.
	 *
	 * @return array[]|null each: item_id, at (a Unix time), by (a user id), how, was (entry|null), now (entry|null); null when
	 *                      the table could not be read
	 */
	public static function recent( string $item_id = '', int $limit = 50 ): ?array {
		global $wpdb;
		$limit = max( 1, min( 200, $limit ) );
		$cols  = 'SELECT item_id, changed_at, changed_by, how, was_json, now_json FROM ' . self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $cols is fixed words and table(), which is $wpdb->prefix plus a fixed name
		$rows = '' === $item_id
			? $wpdb->get_results( $wpdb->prepare( $cols . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( $cols . ' WHERE item_id = %s ORDER BY id DESC LIMIT %d', $item_id, $limit ), ARRAY_A );
		// phpcs:enable
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$entry = static function ( $json ): ?array {
			$e = is_string( $json ) ? json_decode( $json, true ) : null;
			return is_array( $e ) ? $e : null;
		};
		return array_map( static function ( $r ) use ( $entry ) {
			return [ 'item_id' => (string) $r['item_id'], 'at' => (int) strtotime( $r['changed_at'] . ' UTC' ), 'by' => (int) $r['changed_by'], 'how' => (string) $r['how'], 'was' => $entry( $r['was_json'] ), 'now' => $entry( $r['now_json'] ) ];
		}, $rows );
	}

	/** Where a change was made, in words. */
	public static function how_text( string $how ): string {
		$t = [
			'screen' => __( 'typed here', 'zorderz' ),
			'file'   => __( 'from a file', 'zorderz' ),
			'pack'   => __( 'from an Identity Pack', 'zorderz' ),
			'undo'   => __( 'an Identity Pack was taken back', 'zorderz' ),
			'moved'  => __( 'moved out of the catalog', 'zorderz' ),
		];
		return $t[ $how ] ?? $how;
	}
}
