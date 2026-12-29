<?php
/**
 * What the survey listens for from the street, and the product line each tag points to.
 *
 * Core ships only the two canvassing tags every door-hanger team needs -- a gated community and a no-soliciting sign
 * -- with no product line. What a business looks for (the features of a home that point to what it sells) is the
 * business's own: catalog.yml `survey_tags` (ZRP_Pack::plan_tags()), stored as the `zrp_vocabulary` option in the same row
 * shape; the box under Zorderz -> Route Planner, which takes the same; or the filter `zrp_default_vocabulary`.
 *
 * A row: slug => [ label, product slug, product label, [ phrases ], flags, [ choice slugs ] ]. A phrase is matched as
 * whole words, case and plurals aside ("corner lot" also hears "corner lots"); the longest phrase wins where two overlap. Flags:
 *   hard_to_see  rarely visible from the street: one home seen means the neighborhood likely has them
 *   ask          the words leave the kind open; the Review list asks which of the row's choice slugs it is
 *   code         the words may carry a gate or lockbox code, which is sealed, never kept in the note
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The canvassing tags Core ships: no product, only "this street is gated" and "this street posts no-soliciting". */
function zrp_core_vocabulary() {
	return array(
		'hoa_gated'        => array( 'HOA / gated community', '', '', array( 'hoa', 'h o a', 'homeowners association', 'gated', 'gated community', 'guard gate', 'guard shack', 'gate code', 'community gate' ), array( 'code' ) ),
		'no_solicit_signs' => array( 'No-solicitation', '', '', array( 'no soliciting', 'no solicitation', 'no solicitors', 'no soliciting sign', 'no soliciting signs', 'no salesmen', 'no salespeople', 'no sales people', 'no flyers', 'no fliers', 'no door hangers', 'no handbills', 'no advertising', 'no trespassing', 'do not knock', 'please do not knock', "don't knock", 'locked gate', 'locked front gate', 'gate is locked', 'gate was locked', 'locked yard gate' ) ),
	);
}

/** Core's tags plus the business's own (the `zrp_vocabulary` option a pack writes). A business row may add to a Core tag. */
function zrp_builtin_vocabulary() {
	$v     = zrp_core_vocabulary();
	$extra = function_exists( 'get_option' ) ? get_option( 'zrp_vocabulary', array() ) : array();
	foreach ( is_array( $extra ) ? $extra : array() as $slug => $row ) {
		if ( ! is_string( $slug ) || ! is_array( $row ) ) {
			continue;
		}
		if ( isset( $v[ $slug ] ) ) {
			// a Core tag keeps its meaning (no product line can be pinned on "no soliciting"); only phrases are added
			$v[ $slug ][3] = array_values( array_unique( array_merge( (array) $v[ $slug ][3], array_map( 'strval', (array) ( $row[3] ?? array() ) ) ) ) );
			continue;
		}
		$v[ $slug ] = $row;
	}
	return $v;
}

/**
 * Tags that count AGAINST a planned route: a street the survey says is gated, or posts no-soliciting signs, is a
 * poorer walk for door hangers. A business may add its own (filter `zrp_plan_negative_tags`); the two Core tags always
 * stay on the list.
 */
function zrp_plan_negative_tags() {
	$core  = array( 'no_solicit_signs', 'hoa_gated' );
	$added = function_exists( 'apply_filters' ) ? (array) apply_filters( 'zrp_plan_negative_tags', $core ) : $core;
	return array_values( array_unique( array_filter( array_map( 'strval', array_merge( $core, $added ) ) ) ) );
}

/**
 * The places the business works in, by the code the region's road map gives each side of a street:
 *
 *   code => [ name, search, code_name?, places?, hosts? ]
 *
 *   name       what a card says ("Exampleton")
 *   search     the place written out in full, for whoever looks its rules up ("Town of Exampleton, Example State")
 *   code_name  what its book of rules is called, where it is not a municipal code ("the Example County Code")
 *   places     the neighbourhoods and communities whose streets its rules hold on, so a search that names one is known
 *   hosts      the web sites that publish its rules, beside the government's own and the usual publishers
 *
 * Core names no region, so the list is empty until the business fills it: territories.yml `canvassing.jurisdictions`,
 * stored as the `zrp_jurisdictions` option, or the filter `zrp_trailer_jurisdictions`. One list for everything in this app
 * that names a place or reads its rules. The last three are only there when they were given.
 */
function zrp_trailer_jurisdictions() {
	$rows = function_exists( 'get_option' ) ? get_option( 'zrp_jurisdictions', array() ) : array();
	return zrp_clean_jurisdictions( apply_filters( 'zrp_trailer_jurisdictions', is_array( $rows ) ? $rows : array() ) );
}

/** Rows as code => [ name, … ] or as a list of [ code, name, … ]; one with no usable code or name is left out. Pure. */
function zrp_clean_jurisdictions( $rows ) {
	$text = function ( $v, $max ) { return is_scalar( $v ) ? mb_substr( trim( (string) $v ), 0, $max ) : ''; };
	$list = function ( $v, $max, $ok ) use ( $text ) {
		$out = array();
		foreach ( is_array( $v ) ? $v : explode( ',', $text( $v, 4000 ) ) as $x ) {
			$x = $text( $x, $max );
			if ( '' !== $x && $ok( $x ) && ! in_array( strtolower( $x ), array_map( 'strtolower', $out ), true ) && count( $out ) < 100 ) {
				$out[] = $x;
			}
		}
		return $out;
	};
	$rows = is_array( $rows ) ? $rows : array();
	$keys = array_keys( $rows );
	$bare = $keys === array_keys( $keys );   // a plain list: its numbers are no codes. A region's codes may be numbers too, 0 aside
	$out  = array();
	foreach ( $rows as $k => $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$code = strtoupper( trim( (string) ( $row['code'] ?? ( $bare || 0 === $k ? '' : $k ) ) ) );
		$name = $text( $row['name'] ?? '', 60 );
		if ( '' === $name || ! preg_match( '/\A[A-Z0-9_-]{1,16}\z/', $code ) ) {
			continue;
		}
		$search       = $text( $row['search'] ?? '', 200 );
		$out[ $code ] = array( 'name' => $name, 'search' => '' !== $search ? $search : $name );
		$more         = array(
			'code_name' => $text( $row['code_name'] ?? '', 80 ),
			'places'    => $list( $row['places'] ?? '', 40, function ( $x ) { return (bool) preg_match( '/\pL/u', $x ); } ),
			'hosts'     => array_map( 'strtolower', $list( $row['hosts'] ?? '', 100, function ( $x ) { return (bool) preg_match( '/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,24}\z/i', $x ); } ) ),
		);
		$out[ $code ] += array_filter( $more );
	}
	return $out;
}

/** Neighbourhoods and communities by the place whose rules hold there: name as written => code. */
function zrp_trailer_places() {
	$out = array();
	foreach ( zrp_trailer_jurisdictions() as $code => $j ) {
		foreach ( $j['places'] ?? array() as $n ) {
			$out += array( $n => $code );   // the first place to name it keeps it
		}
	}
	return $out;
}
