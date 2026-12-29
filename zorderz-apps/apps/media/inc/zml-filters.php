<?php
/**
 * Media's filters: narrow a list to one person's photos, the ones with notes, the ones for me, today's, this week's, one
 * day's, the ones taken here, the private ones, the ones with a keyword, or the ones just added.
 *
 * THE RULE. A filter only ever NARROWS the list the server already limited to the viewer. Every filtered read starts
 * from the same four scopes zml_ajax_list() serves (mine / team / public / all, after its own downgrades) and adds
 * conditions with AND. Nothing here widens a scope, and nothing answers about a row outside it: a person none of whose
 * photos the viewer may see is exactly like a person with no photos (the row of badges lists only people with a row in
 * the viewer's scope, and filtering by anyone else gives an empty list).
 *
 * HOW. Media reads the theme's media table itself, read-only, newest day first (zml_day_sql()). What SQL cannot decide
 * (who sees which drawing, a note addressed to me, the exact distance, the exact keyword) is decided in PHP on each row
 * by the theme's own answers. It reads on, page after page, until it has a page to show (ZML_FILTER_READS), and stops
 * exactly at the last row it keeps. Each kept row is then shaped by the theme's get_by_id(), so its addresses and counts
 * are what every other list gives. A list with no filter is read here too (zml_plain_page()), in the same order.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ZML_FILTER_READS = 8;      // reads made to fill one page of a filtered list
const ZML_FILTER_CHUNK = 40;     // rows a read asks for, whatever page size the request names
const ZML_CURSOR_LIFE  = 86400;  // seconds a list's place stays good
const ZML_HERE_M       = 150;    // "Here": within this many metres of where the viewer stands
const ZML_FACET_ROWS   = 1500;   // newest rows looked at for the keyword list
require_once __DIR__ . '/zml-day.php';

/**
 * The filters a request asks for, cleaned; an empty array when it asks for none.
 *   who    initials of one person            notes  1: has a drawing or note this viewer sees
 *   forme  1: a drawing or note for me       when   today | week | YYYY-MM-DD
 *   priv   1: private ones only              tag    one keyword
 *   lat, lng  "Here" (both, or neither)
 *   batch  the photos of one Add Photos, by the batch id they were saved with (source_ref 'bulk:<batch>:<n>'): what
 *          Show opens after an upload
 */
function zml_filters_from( array $in ): array {
	$f   = array();
	$who = isset( $in['who'] ) && is_scalar( $in['who'] ) ? trim( sanitize_text_field( (string) wp_unslash( $in['who'] ) ) ) : '';
	if ( '' !== $who ) {
		// initials as the badge shows them; anything else is a person nobody is, and matches nothing (never "no filter")
		$f['who'] = preg_match( '/^[\p{L}\p{N}.\'\-]{1,6}$/u', $who ) ? $who : "\0";
	}
	foreach ( array( 'notes', 'forme', 'priv' ) as $k ) {
		if ( ! empty( $in[ $k ] ) && is_scalar( $in[ $k ] ) && '0' !== (string) $in[ $k ] ) {
			$f[ $k ] = true;
		}
	}
	$when = isset( $in['when'] ) && is_scalar( $in['when'] ) ? (string) $in['when'] : '';
	if ( in_array( $when, array( 'today', 'week' ), true ) || preg_match( '/^\d{4}-\d{2}-\d{2}$/', $when ) ) {
		$f['when'] = $when;
	}
	$batch = isset( $in['batch'] ) && is_string( $in['batch'] ) ? (string) $in['batch'] : '';
	if ( '' !== $batch ) {
		$f['batch'] = preg_match( '/^batch_[A-Za-z0-9_-]{6,64}$/', $batch ) ? $batch : "\0";   // anything else is a batch nobody made: nothing
	}
	$tag = isset( $in['tag'] ) && is_scalar( $in['tag'] ) ? trim( sanitize_text_field( (string) wp_unslash( $in['tag'] ) ) ) : '';
	if ( '' !== $tag ) {
		$f['tag'] = function_exists( 'mb_substr' ) ? mb_substr( $tag, 0, 60 ) : substr( $tag, 0, 60 );
	}
	if ( isset( $in['lat'], $in['lng'] ) && is_numeric( $in['lat'] ) && is_numeric( $in['lng'] ) ) {
		$lat = (float) $in['lat'];
		$lng = (float) $in['lng'];
		if ( $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180 && ( 0.0 !== $lat || 0.0 !== $lng ) ) {
			$f['lat'] = $lat;
			$f['lng'] = $lng;
		}
	}
	return $f;
}

/**
 * The SQL condition, and its values, for a scope zml_ajax_list() has already settled. Null for a scope not read here.
 * The condition is one of four fixed strings; every value goes through prepare().
 */
function zml_scope_sql( string $scope, int $viewer ): ?array {
	if ( 'mine' === $scope ) {
		return array( 'user_id = %d', array( $viewer ) );
	}
	if ( 'all' === $scope ) {
		return array( '1 = 1', array() );
	}
	if ( 'public' === $scope ) {
		return array( "privacy = 'public'", array() );
	}
	if ( 'team' === $scope ) {
		$in = implode( ',', array_fill( 0, count( ZML_FEED_TYPES ), '%s' ) );
		return array( "privacy IN ('team','public') AND media_type IN ({$in})", ZML_FEED_TYPES );
	}
	return null;
}

/** The media table's name: the site's prefix and the theme's own constant, never anything from a request. */
function zml_table(): string {
	global $wpdb;
	return $wpdb->prefix . ZDZ_User_Media::TABLE;
}

/**
 * The people whose badge reads $initials AND who have a row in this scope, as user ids (two people may share initials:
 * both). Asked of the scope itself, so it agrees with the badges the row offers and can never name anyone outside it.
 */
function zml_ids_for_initials( string $initials, array $sc ): array {
	global $wpdb;
	if ( '' === $initials || "\0" === $initials ) {
		return array();
	}
	$table = zml_table();
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$table} WHERE {$sc[0]} AND id > %d LIMIT 300", array_merge( $sc[1], array( 0 ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$table} is zml_table(); {$sc[0]} is one of zml_scope_sql()'s four fixed conditions, its values in the same prepare()
	$out   = array();
	foreach ( (array) $rows as $r ) {
		$id = (int) ( $r['user_id'] ?? 0 );
		if ( $id > 0 && zml_uploader_initials( $id ) === $initials ) {
			$out[] = $id;
		}
	}
	return $out;
}

/**
 * A list's place, sealed. A filtered list never tells its reader how many rows it went through to find a page: that
 * number would say that something they may not see is there (a drawing that is only its maker's; a row whose other
 * details match a guessed word). So the place goes out encrypted, bound to the reader and to the exact filters, and
 * comes back the same way; a plain "offset" is ignored on a filtered list. '' when it cannot be sealed (then the list
 * simply ends after its first page).
 */
function zml_cursor_key(): string {
	$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : '';
	return '' === $salt ? '' : hash( 'sha256', 'zml-cursor-v1|' . $salt, true );
}
function zml_cursor_seal( int $n, int $viewer, string $sig ): string {
	$key = zml_cursor_key();
	if ( '' === $key || ! function_exists( 'sodium_crypto_secretbox' ) ) {
		return '';
	}
	try {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sprintf( '%010d|%010d|%010d|%s', max( 0, $n ), $viewer, time(), substr( $sig, 0, 16 ) );
		return rtrim( strtr( base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) ), '+/', '-_' ), '=' );
	} catch ( \Throwable $e ) {
		return '';
	}
}
/** The place a sealed cursor holds, or -1 when it is not one of ours, not this reader's, not these filters', or old. */
function zml_cursor_open( string $token, int $viewer, string $sig ): int {
	$key = zml_cursor_key();
	if ( '' === $key || '' === $token || strlen( $token ) > 200 || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
		return -1;
	}
	try {
		$raw = base64_decode( strtr( $token, '-_', '+/' ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return -1;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		if ( false === $plain ) {
			return -1;
		}
		$p = explode( '|', $plain );
		if ( 4 !== count( $p ) || (int) $p[1] !== $viewer || ! hash_equals( substr( $sig, 0, 16 ), $p[3] ) || abs( time() - (int) $p[2] ) > ZML_CURSOR_LIFE ) {
			return -1;
		}
		return (int) $p[0];
	} catch ( \Throwable $e ) {
		return -1;
	}
}
/** What a cursor is bound to: the scope, the type and every filter, as one short word. */
function zml_filter_sig( string $scope, string $type, array $f ): string {
	ksort( $f );
	return substr( hash( 'sha256', $scope . '|' . $type . '|' . wp_json_encode( $f ) ), 0, 16 );
}

/** The first and the day-after-last moment of a "when" choice, in the site's own time (what the table stores). */
function zml_when_range( string $when ): ?array {
	$today = (string) current_time( 'Y-m-d' );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $today ) ) {
		return null;
	}
	$day = function ( string $d, int $add ) {
		return gmdate( 'Y-m-d', strtotime( $d . ' 00:00:00 UTC' ) + $add * 86400 );
	};
	if ( 'today' === $when ) {
		return array( $today . ' 00:00:00', $day( $today, 1 ) . ' 00:00:00' );
	}
	if ( 'week' === $when ) {   // the seven days ending today
		return array( $day( $today, -6 ) . ' 00:00:00', $day( $today, 1 ) . ' 00:00:00' );
	}
	if ( false === strtotime( $when . ' 00:00:00 UTC' ) || $day( $when, 0 ) !== $when ) {
		return null;   // not a real day (31 February)
	}
	return array( $when . ' 00:00:00', $day( $when, 1 ) . ' 00:00:00' );
}

/** Metres between two points. */
function zml_metres( float $lat1, float $lng1, float $lat2, float $lng2 ): float {
	$r  = 6371000.0;
	$dp = deg2rad( $lat2 - $lat1 );
	$dl = deg2rad( $lng2 - $lng1 );
	$a  = sin( $dp / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $dl / 2 ) ** 2;
	return 2 * $r * asin( min( 1.0, sqrt( $a ) ) );
}

/**
 * Is there a drawing or note on this row that is FOR this viewer? Someone else's drawing the viewer may see, on a
 * photo that is theirs; or one shared with them by name; or one with a note that starts with their first name.
 */
function zml_row_is_for( array $row, int $viewer, string $first ): bool {
	if ( ! class_exists( 'ZDZ_Media_Marks' ) || empty( $row['marks_json'] ) ) {
		return false;
	}
	$doc  = ZDZ_Media_Marks::decode( $row['marks_json'] );
	$mine = (int) ( $row['user_id'] ?? 0 ) === $viewer;
	foreach ( (array) ( $doc['layers'] ?? array() ) as $l ) {
		if ( (int) ( $l['uid'] ?? 0 ) === $viewer || empty( $l['strokes'] ) || 'private' === (string) ( $l['share'] ?? 'private' ) ) {
			continue;
		}
		if ( '' === ZDZ_Media_Marks::audience( $l, $viewer, $row, false ) ) {
			continue;   // not a drawing this person may see
		}
		if ( $mine ) {
			return true;
		}
		if ( 'people' === (string) $l['share'] && in_array( $viewer, array_map( 'intval', (array) ( $l['people'] ?? array() ) ), true ) ) {
			return true;
		}
		if ( '' !== $first && class_exists( 'ZML_Note_Notice' ) ) {
			foreach ( ZML_Note_Notice::notes_of( $l ) as $n ) {
				if ( ZML_Note_Notice::addressed( $n ) === $first ) {
					return true;
				}
			}
		}
	}
	return false;
}

/**
 * One page of a filtered list.
 *
 * Two of the filters are never made from a request: 'team_layers' and 'feed_only' are set only by ZML_Privacy_View, for an
 * account in Privacy View. With team_layers, "has notes" counts only the drawings the WHOLE team may see, and only rows
 * whose stored drawings say one is shared with the team (or are of the older format, which had no other kind) are read
 * at all, so "more" can never count rows that hold only a drawing kept by its maker. feed_only holds any scope to the
 * kinds a feed shows.
 *
 * @return array{0:array,1:int,2:bool} the rows to show (shaped by the theme), how many rows were gone through, whether more follow
 */
function zml_filtered_page( int $viewer, string $scope, string $type, array $f, int $limit, int $offset ): array {
	global $wpdb;
	$none = array( array(), 0, false );
	$sc   = zml_scope_sql( $scope, $viewer );
	if ( null === $sc || ! class_exists( 'ZDZ_User_Media' ) ) {
		return $none;
	}
	list( $where, $args ) = $sc;
	$where = array( '(' . $where . ')' );

	if ( '' !== $type ) {
		$where[] = 'media_type = %s';
		$args[]  = $type;
	}
	if ( isset( $f['who'] ) ) {
		$ids = zml_ids_for_initials( $f['who'], $sc );
		if ( ! $ids ) {
			return $none;
		}
		$where[] = 'user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
		$args    = array_merge( $args, $ids );
	}
	if ( isset( $f['when'] ) ) {
		$r = zml_when_range( $f['when'] );
		if ( ! $r ) {
			return $none;
		}
		$day     = zml_day_sql();
		$where[] = "{$day} >= %s AND {$day} < %s";
		$args[]  = $r[0];
		$args[]  = $r[1];
	}
	if ( ! empty( $f['priv'] ) ) {
		$where[] = "privacy = 'private'";
	}
	if ( isset( $f['batch'] ) ) {
		if ( "\0" === $f['batch'] ) {
			return $none;
		}
		// The batch word holds only letters, digits, _ and -; in the LIKE (which can use the (user_id, source_ref) index)
		// a _ matches any one letter, so the exact prefix is then compared as well.
		$pre     = 'bulk:' . $f['batch'] . ':';
		$where[] = 'source_ref LIKE %s AND SUBSTR(source_ref, 1, %d) = %s';
		$args[]  = $pre . '%';
		$args[]  = strlen( $pre );
		$args[]  = $pre;
	}
	$marks = ! empty( $f['notes'] ) || ! empty( $f['forme'] );
	if ( $marks ) {
		if ( ! method_exists( 'ZDZ_User_Media', 'marks_ready' ) || ! ZDZ_User_Media::marks_ready() || ! class_exists( 'ZDZ_Media_Marks' ) ) {
			return $none;   // no drawings on this site yet
		}
		$where[] = "marks_json IS NOT NULL AND marks_json <> ''";
	}
	if ( $marks && ! empty( $f['team_layers'] ) ) {
		// the older format is told by what it IS (lines, and no "layers"), not by what it lacks: a photo whose every
		// drawing was cleared keeps a record with no "share" in it at all
		$where[] = '( marks_json LIKE %s OR ( marks_json NOT LIKE %s AND marks_json LIKE %s ) )';
		$args[]  = '%"share":"team"%';
		$args[]  = '%"layers"%';
		$args[]  = '%"strokes"%';
	}
	if ( ! empty( $f['feed_only'] ) ) {
		$where[] = 'media_type IN (' . implode( ',', array_fill( 0, count( ZML_FEED_TYPES ), '%s' ) ) . ')';
		$args    = array_merge( $args, ZML_FEED_TYPES );
	}
	if ( isset( $f['tag'] ) ) {
		// a row that has keywords and, after them, this whole quoted word; the exact check is made in PHP on each row
		$where[] = 'meta_json LIKE %s';
		$args[]  = '%"tags":[%' . $wpdb->esc_like( (string) wp_json_encode( $f['tag'] ) ) . '%';
	}
	if ( isset( $f['lat'] ) ) {
		$dlat    = ZML_HERE_M / 111000.0;
		$dlng    = ZML_HERE_M / ( 111000.0 * max( 0.2, cos( deg2rad( $f['lat'] ) ) ) );
		$where[] = 'gps_lat IS NOT NULL AND gps_lng IS NOT NULL AND gps_lat BETWEEN %f AND %f AND gps_lng BETWEEN %f AND %f';
		array_push( $args, $f['lat'] - $dlat, $f['lat'] + $dlat, $f['lng'] - $dlng, $f['lng'] + $dlng );
	}

	$first = '';
	if ( ! empty( $f['forme'] ) && class_exists( 'ZDZ_Media_Marks' ) ) {
		$p     = ZDZ_Media_Marks::person( $viewer );
		$first = (string) preg_split( '/\s+/u', trim( (string) ( $p['name'] ?? '' ) ) )[0];
		$first = function_exists( 'mb_strtolower' ) ? mb_strtolower( $first ) : strtolower( $first );
	}
	$keep = function ( array $r ) use ( $f, $viewer, $first ) {
		if ( ! empty( $f['notes'] ) ) {
			$c = ! empty( $f['team_layers'] ) && class_exists( 'ZML_Privacy_View' )
				? ZML_Privacy_View::team_counts( $r['marks_json'] ?? null )
				: ZDZ_Media_Marks::counts_for( $r['marks_json'] ?? null, $viewer, $r );
			if ( (int) ( $c[0] ?? 0 ) <= 0 ) {
				return false;
			}
		}
		if ( ! empty( $f['forme'] ) && ! zml_row_is_for( $r, $viewer, $first ) ) {
			return false;
		}
		if ( isset( $f['tag'] ) && ! in_array( $f['tag'], zml_extract_tags( $r ), true ) ) {
			return false;
		}
		if ( isset( $f['lat'] ) && zml_metres( $f['lat'], $f['lng'], (float) $r['gps_lat'], (float) $r['gps_lng'] ) > ZML_HERE_M ) {
			return false;
		}
		return true;
	};

	$table = zml_table();
	// only the columns the checks read (never the whole row: two of its columns can be large)
	$cols  = 'id, user_id, privacy, media_type, gps_lat, gps_lng' . ( $marks ? ', marks_json' : '' ) . ( isset( $f['tag'] ) ? ', meta_json' : '' );
	$sql   = "SELECT {$cols} FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY ' . zml_day_sql() . ' DESC, id DESC LIMIT %d OFFSET %d';
	$kept  = array();
	$gone  = 0;
	$chunk = ZML_FILTER_CHUNK;   // the same whatever page size is asked for, so a small page cannot probe
	// "More" must mean "another photo YOU would be shown follows", never "another row I went through follows": the
	// second would say that something hidden is there. So after the page is full the read goes on until it finds one
	// more photo to show (more), or the rows run out (no more). Only when it has made all its reads without settling
	// that does it say "more" on trust.
	$at_full = null;   // rows gone through when the page became full
	$extra   = false;  // one more photo to show was found after the page was full
	$ran_out = false;
	for ( $i = 0; $i < ZML_FILTER_READS && ! $extra && ! $ran_out; $i++ ) {
		$got = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $chunk, $offset + $gone ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is built above from fixed conditions, a fixed column list and zml_table(); every value is in this prepare()
		if ( ! is_array( $got ) ) {
			return $none;   // the read failed: an empty page, never a wrong one
		}
		foreach ( $got as $r ) {
			$gone++;
			if ( ! $keep( $r ) ) {
				continue;
			}
			if ( null !== $at_full ) {
				$extra = true;
				break;
			}
			$kept[] = (int) $r['id'];
			if ( count( $kept ) >= $limit ) {
				$at_full = $gone;
			}
		}
		if ( count( $got ) < $chunk && ! $extra ) {
			$ran_out = true;
		}
	}
	$more = $extra || ( ! $ran_out );
	if ( null !== $at_full ) {
		$gone = $at_full;   // the next page starts right after the last photo shown
	}
	$rows = array();
	foreach ( $kept as $id ) {
		$row = ZDZ_User_Media::get_by_id( $id );   // the theme shapes it: gated addresses, this viewer's counts
		if ( is_array( $row ) ) {
			$rows[] = $row;
		}
	}
	return array( $rows, $gone, $more );
}

/**
 * One page of a list with no filter set (mine / team / public / all), newest photo's DAY first, then the newest record.
 * The theme's getters read by the day added; this reads the same rows (zml_scope_sql() is the scope a filtered list
 * starts from, and it keeps exactly what those getters keep) in the order the full view draws its sections, so a section
 * only ever grows at the bottom as pages arrive. Every row the scope holds is shown, so the place stays a plain offset.
 * Null when the scope is not one read here, or when the read fails (the caller then reads the theme's getters, by the
 * day added: never an empty list where there are photos).
 *
 * @return array{0:array,1:int,2:bool}|null the rows (shaped by the theme), how many were read, whether more follow
 */
function zml_plain_page( int $viewer, string $scope, string $type, int $limit, int $offset ): ?array {
	global $wpdb;
	$sc = zml_scope_sql( $scope, $viewer );
	if ( null === $sc || ! class_exists( 'ZDZ_User_Media' ) || ! isset( $wpdb ) ) {
		return null;
	}
	list( $where, $args ) = $sc;
	$where = array( '(' . $where . ')' );
	if ( '' !== $type ) {
		$where[] = 'media_type = %s';
		$args[]  = $type;
	}
	$limit = max( 1, $limit );
	$table = zml_table();
	$sql   = "SELECT id FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY ' . zml_day_sql() . ' DESC, id DESC LIMIT %d OFFSET %d';
	$got   = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $limit + 1, max( 0, $offset ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is built above from fixed conditions and zml_table(); every value is in this prepare()
	if ( ! is_array( $got ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
		return null;   // WordPress hands back an empty array for a failed read and says why in last_error
	}
	$more = count( $got ) > $limit;
	$rows = array();
	foreach ( array_slice( $got, 0, $limit ) as $r ) {
		$row = ZDZ_User_Media::get_by_id( (int) ( $r['id'] ?? 0 ) );   // the theme shapes it: gated addresses, this viewer's counts
		if ( is_array( $row ) ) {
			$rows[] = $row;
		}
	}
	return array( $rows, min( count( $got ), $limit ), $more );
}

/**
 * What the filter row offers in a scope: the people with a photo there (as initials), and the keywords in use.
 * Only from rows the scope holds for this viewer, so the row of badges is never a list of who has private photos.
 */
function zml_facets( int $viewer, string $scope ): array {
	global $wpdb;
	$out = array( 'people' => array(), 'tags' => array() );
	$sc  = zml_scope_sql( $scope, $viewer );
	if ( null === $sc || ! class_exists( 'ZDZ_User_Media' ) ) {
		return $out;
	}
	$table = zml_table();
	$uids  = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, MAX(created_at) AS last_at FROM {$table} WHERE {$sc[0]} AND id > %d GROUP BY user_id ORDER BY last_at DESC LIMIT 60", array_merge( $sc[1], array( 0 ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$table} is zml_table(); {$sc[0]} is one of zml_scope_sql()'s four fixed conditions, its values in the same prepare()
	foreach ( (array) $uids as $r ) {
		$ini = zml_uploader_initials( (int) ( $r['user_id'] ?? 0 ) );
		if ( '' !== $ini && ! in_array( $ini, $out['people'], true ) ) {
			$out['people'][] = $ini;
		}
	}
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_json FROM {$table} WHERE {$sc[0]} AND meta_json LIKE %s ORDER BY created_at DESC LIMIT %d", array_merge( $sc[1], array( '%"tags"%', ZML_FACET_ROWS ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$table} is zml_table(); {$sc[0]} is one of zml_scope_sql()'s four fixed conditions, its values in the same prepare()
	$n    = array();
	foreach ( (array) $rows as $r ) {
		foreach ( zml_extract_tags( $r ) as $t ) {
			$n[ $t ] = ( $n[ $t ] ?? 0 ) + 1;
		}
	}
	arsort( $n );
	$out['tags'] = array_map( 'strval', array_slice( array_keys( $n ), 0, 30 ) );
	return $out;
}
