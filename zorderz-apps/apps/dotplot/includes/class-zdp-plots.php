<?php
/**
 * ZDP_Plots: the saved plots. Saved is how to look, never what was found.
 *
 * WHO. An administrator saves a plot. It is for everybody who has Dot Plot ('team'), or for its owner and the
 * administrators ('private'). Whoever opens it sees their own rows of it: the plot is the same, the rows are cut to the
 * person each time it is drawn. Its owner, or an administrator, puts it away; the row stays, off every list.
 *
 * A plot that is not yours to open and a plot that does not exist give the same answer.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_Plots {

	/** How many the card on the home screen shows. */
	const SHELF = 4;

	/** @return array|WP_Error the saved plot */
	public static function save( $spec, int $uid, string $visibility = 'team' ) {
		global $wpdb;
		if ( ! ZDP_Access::is_admin( $uid ) ) {
			return new WP_Error( 'zdp_admin', __( 'Only an administrator can save a plot.', 'zorderz' ), array( 'status' => 403 ) );
		}
		$spec = ZDP_Spec::check( $spec );
		if ( is_wp_error( $spec ) ) {
			return $spec;
		}
		$spec['title'] = ZDP_Spec::name( $spec );
		unset( $spec['family'] );
		$now = current_time( 'mysql', true );
		for ( $try = 0; $try < 5; $try++ ) {
			$code = self::next_code();
			$ok   = $wpdb->query( $wpdb->prepare(
				'INSERT IGNORE INTO ' . ZDP_DB::table() . ' (code, title, spec_json, row_kind, owner_user_id, visibility, created_at, updated_at, last_opened_at) VALUES (%s, %s, %s, %s, %d, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name
				$code, $spec['title'], (string) wp_json_encode( $spec ), $spec['rows'], $uid, 'private' === $visibility ? 'private' : 'team', $now, $now, $now
			) );
			if ( 1 === (int) $ok ) {
				return self::get( $code, $uid );
			}
			if ( false === $ok ) {
				break;
			}
			// Somebody saved at the same moment and has this number: look again.
		}
		return new WP_Error( 'zdp_save', __( 'The plot could not be saved. Nothing was written.', 'zorderz' ) );
	}

	/** A code that can be said over the phone: DP-2026-0007. */
	private static function next_code(): string {
		global $wpdb;
		$head = 'DP-' . substr( current_time( 'Y-m-d' ), 0, 4 ) . '-';
		$last = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT code FROM ' . ZDP_DB::table() . ' WHERE code LIKE %s ORDER BY LENGTH(code) DESC, code DESC LIMIT 1', $wpdb->esc_like( $head ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above
		return $head . sprintf( '%04d', (int) substr( $last, strlen( $head ) ) + 1 );
	}

	/** One plot this person may open; null when there is none for them. */
	public static function get( string $code, int $uid ): ?array {
		global $wpdb;
		if ( 1 !== preg_match( '/\ADP-\d{4}-\d{4,}\z/', $code ) ) {
			return null;
		}
		list( $mine, $args ) = self::mine( $uid );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZDP_DB::table() . " WHERE code = %s AND archived_at IS NULL AND {$mine}", array_merge( array( $code ), $args ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table's name is $wpdb->prefix plus a fixed name; $mine is one of mine()'s fixed texts
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/** The plots this person may open, the last opened first. $limit 0: all (200 at most). */
	public static function all_for( int $uid, int $limit = 0 ): array {
		global $wpdb;
		list( $mine, $args ) = self::mine( $uid );
		$args[] = $limit > 0 ? $limit : 200;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZDP_DB::table() . " WHERE archived_at IS NULL AND {$mine} ORDER BY COALESCE(last_opened_at, updated_at) DESC, id DESC LIMIT %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- as above
		return array_map( array( __CLASS__, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	public static function count_for( int $uid ): int {
		global $wpdb;
		list( $mine, $args ) = self::mine( $uid );
		$sql = 'SELECT COUNT(*) FROM ' . ZDP_DB::table() . " WHERE archived_at IS NULL AND {$mine}";
		return (int) $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above
	}

	/** It was opened: it moves to the front of the shelf. */
	public static function opened( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZDP_DB::table() . ' SET last_opened_at = %s, open_count = open_count + 1 WHERE id = %d', current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above
	}

	/** Put a plot away: its owner or an administrator. true, also when it was away already by the same press twice. */
	public static function archive( string $code, int $uid ): bool {
		global $wpdb;
		$plot = self::get( $code, $uid );
		if ( ! $plot || ! self::may_archive( $plot, $uid ) ) {
			return false;
		}
		$now = current_time( 'mysql', true );
		return false !== $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZDP_DB::table() . ' SET archived_at = %s, updated_at = %s WHERE id = %d AND archived_at IS NULL', $now, $now, $plot['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above
	}

	public static function may_archive( array $plot, int $uid ): bool {
		return $uid > 0 && ( $uid === $plot['owner'] || ZDP_Access::is_admin( $uid ) );
	}

	/** Whose plots: every one for an administrator, else one's own and the team's. */
	private static function mine( int $uid ): array {
		if ( $uid <= 0 ) {
			return array( '1 = 0', array() );
		}
		return ZDP_Access::is_admin( $uid ) ? array( '1 = 1', array() ) : array( "( owner_user_id = %d OR visibility = 'team' )", array( $uid ) );
	}

	private static function shape( array $r ): array {
		$spec = json_decode( (string) $r['spec_json'], true );
		return array( 'id' => (int) $r['id'], 'code' => (string) $r['code'], 'title' => (string) $r['title'], 'spec' => is_array( $spec ) ? $spec : array(), 'owner' => (int) $r['owner_user_id'], 'team' => 'team' === $r['visibility'] );
	}

	/** A plot as a list shows it. */
	public static function card( array $plot, int $uid ): array {
		$who  = get_userdata( $plot['owner'] );
		$n    = count( (array) ( $plot['spec']['marks'] ?? array() ) );
		$w    = (array) ( $plot['spec']['window'] ?? array() );
		$bits = array(
			$who ? (string) $who->display_name : '',
			(string) ( ZDP_Rows::get( (string) ( $plot['spec']['rows'] ?? '' ) )['label'] ?? '' ),
			/* translators: %s: how many different marks a plot shows */
			sprintf( _n( '%s mark', '%s marks', $n, 'zorderz' ), number_format_i18n( $n ) ),
			isset( $w['last'] )
				/* translators: %s: a number of days */
				? sprintf( _n( '%s day', '%s days', (int) $w['last'], 'zorderz' ), number_format_i18n( (int) $w['last'] ) )
				: trim( ( $w['from'] ?? '' ) . ' / ' . ( $w['to'] ?? '' ), ' /' ),
			$plot['team'] ? '' : __( 'only you and administrators', 'zorderz' ),
		);
		return array( 'code' => $plot['code'], 'title' => $plot['title'], 'sub' => implode( ' · ', array_filter( $bits ) ), 'archive' => self::may_archive( $plot, $uid ) );
	}
}
