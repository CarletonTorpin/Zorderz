<?php
/**
 * ZJOB_Part_Search — which Projects a person's list holds: its sections with how many each has, its pages, the kinds of work
 * in it, and the Projects some words name.
 *
 * Every answer is one statement over the Projects this person may be listed (Zjob_Project::list_where(), the one rule) and
 * the kept rows of ZJOB_Part_Stage: nothing reads the Projects one by one, so a list of thousands counts and turns its pages
 * as quickly as a short one. Only the cards of a page are then filled in, together (ZJOB_Projects_Ajax).
 *
 * THE ORDER. Section, then the newest activity, then the id: a total order, so no card is repeated or left out between two
 * pages. It is written as one text per Project, the key: "<section 1-5><time, the newest smallest><id>". Somebody who does
 * not see every Project's money is given the order by the work alone, as an order by the billing days would tell them which
 * Project was just paid.
 *
 * ONE CARD PER HOME (ZJOB_Project_Homes). A home is the card of its first estimate in the list's own order, chosen before
 * the sections are counted, so it stands in exactly one section and the numbers are the numbers of cards.
 *
 * THE WORDS. Name, business, address, code and the number of an estimate, in small letters without accents; every word has
 * to be there, those with the whole of what was typed first. An invoice's number is looked in only for somebody who sees
 * every Project's money.
 *
 * TESTS. Where the business keeps them out of its lists (ZJOB_Part_Tests) they are left out of every answer here, but for an
 * administrator: whose list has them in a section of their own at its end, and whose search finds them.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-part-stage.php';

class ZJOB_Part_Search {

	/** Cards of a section that come at once. */
	const PAGE = 20;

	/** The most a request may ask for. */
	const MOST = 60;

	const MAX_WORDS = 6;
	const MAX_CHARS = 80;

	/** Section => its place in the key; '' is a Project not sorted yet, which stays in sight below the current sections. */
	const PLACE = array( ZJOB_Part_Stage::WORKING => '1', ZJOB_Part_Stage::QUOTE => '2', ZJOB_Part_Stage::DONE => '3', '' => '4', ZJOB_Part_Stage::OLDER => '5', ZJOB_Part_Stage::TESTS => '6' );

	/** Words as they are looked for: small letters without their accents, single spaces. */
	public static function fold( string $s ): string {
		$s = function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/** May this list be asked for in sections (are there kept rows)? */
	public static function ready(): bool {
		return ZJOB_Part_Stage::ready();
	}

	/* ── the statement ───────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * What of all the Projects a list is about: list_where()'s arguments, and the kind of work.
	 *
	 * @param string[]|null $only the ids of a filter, which only ever narrows
	 */
	public static function args( int $uid, string $view, ?array $only = null ): array {
		$mine = 'all' !== $view;
		return array( 'reading' => ! $mine, 'confirmed' => true ) + ( null === $only ? array() : array( 'only' => $only ) )
			+ ( $mine ? array( 'mine' => true, 'steps' => self::steps( $uid ) ) : array() );
	}

	/** @var array<int,string[]> the Projects each asker owns an open step of */
	private static $steps = array();

	/** The Projects this person owns an open step of (My next's own rule), read once in a request. @return string[] */
	public static function steps( int $uid ): array {
		if ( ! isset( self::$steps[ $uid ] ) ) {
			self::$steps[ $uid ] = class_exists( 'ZJOB_My_Next' ) ? array_map( 'strval', ZJOB_My_Next::step_project_ids( $uid ) ) : array();
		}
		return self::$steps[ $uid ];
	}

	/** Forget what this request found out. */
	public static function flush_memo(): void {
		self::$steps = array();
	}

	/** What this person's lists do with tests (ZJOB_Part_Tests). */
	private static function tests( int $uid ): string {
		return class_exists( 'ZJOB_Part_Tests' ) ? ZJOB_Part_Tests::in_lists( $uid ) : 'as_ever';
	}

	/** The section a kept row stands in for this person; $none for one that is not sorted yet. */
	public static function section_of( array $row, int $uid, string $none = '' ): string {
		if ( ! empty( $row['is_test'] ) && 'apart' === self::tests( $uid ) ) {
			return ZJOB_Part_Stage::TESTS;
		}
		return '' !== (string) $row['section'] ? (string) $row['section'] : $none;
	}

	/** The words that leave tests out for whoever is not shown them. Fixed SQL. */
	private static function no_tests( int $uid ): string {
		return 'out' === self::tests( $uid ) ? ' AND COALESCE( st.is_test, 0 ) = 0' : '';
	}

	/**
	 * The cards of a list as a derived table { k: the key, n: Projects on the card }, with its values. Null: an empty list.
	 *
	 * @return array{0:string,1:array}|null
	 */
	private static function cards_sql( int $uid, array $args, string $kind = '' ): ?array {
		global $wpdb;
		$rule = Zjob_Project::list_where( $uid, $args );
		if ( null === $rule ) {
			return null;
		}
		list( $where, $params ) = $rule;
		if ( '' !== $kind ) {
			$where   .= ' AND st.kinds LIKE %s';
			$params[] = '%' . $wpdb->esc_like( ',' . $kind . ',' ) . '%';
		}
		$where .= self::no_tests( $uid );
		$apart  = 'apart' === self::tests( $uid );
		$own    = $apart ? 'COALESCE( st.is_test, 0 ) = 1 OR ' : ''; // a test is a card of its own then, so that it takes no real one along
		$home   = class_exists( 'ZJOB_Project_Homes' ) && ZJOB_Project_Homes::on() ? "CASE WHEN {$own}COALESCE( st.home_key, '' ) = '' THEN wi.id ELSE st.home_key END" : 'wi.id';
		$ts   = ZJOB_Part_Stage::sees_billing( $uid ) ? 'st.activity_ts' : 'st.work_ts';
		$from = Zdz_Flow_DB::work_items() . ' wi LEFT JOIN ' . ZJOB_Part_Stage::table() . ' st ON st.project_id = wi.id';
		return array( "( SELECT MIN( x.k ) AS k, COUNT(*) AS n FROM ( SELECT CONCAT( " . self::place_sql( $apart ) . ", ( 9999999999 - COALESCE( {$ts}, 0 ) ), wi.id ) AS k, {$home} AS g FROM {$from} WHERE {$where} ) x GROUP BY x.g )", $params );
	}

	/** A Project's place in the key. $tests: do tests have a place of their own? */
	private static function place_sql( bool $tests ): string {
		$sql = "CASE COALESCE( st.section, '' )";
		foreach ( self::PLACE as $section => $at ) {
			$sql .= '' !== $section && ZJOB_Part_Stage::TESTS !== $section ? " WHEN '{$section}' THEN '{$at}'" : '';
		}
		$sql .= " ELSE '" . self::PLACE[''] . "' END";
		return $tests ? "CASE WHEN COALESCE( st.is_test, 0 ) = 1 THEN '" . self::PLACE[ ZJOB_Part_Stage::TESTS ] . "' ELSE {$sql} END" : $sql;
	}

	/** Rows of a statement; an empty list when it failed, said in the log. */
	private static function rows( string $sql, array $params ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL of this class over the app's own tables; every value is a placeholder.
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			error_log( 'Zorderz Jobs: the Projects list could not be read.' );
			return array();
		}
		return $rows;
	}

	/* ── the list ────────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * How many cards each section of a list has: [ section => cards ], every section named.
	 *
	 * @param string[]|null $only
	 * @return array<string,int>
	 */
	public static function counts( int $uid, string $view, ?array $only = null, string $kind = '' ): array {
		$out = array_fill_keys( array_map( 'strval', array_keys( self::PLACE ) ), 0 );
		if ( 'apart' !== self::tests( $uid ) ) {
			unset( $out[ ZJOB_Part_Stage::TESTS ] ); // a section only for whoever has it
		}
		$sql = self::cards_sql( $uid, self::args( $uid, $view, $only ), $kind );
		$at  = array_flip( self::PLACE );
		foreach ( $sql ? self::rows( "SELECT SUBSTR( c.k, 1, 1 ) AS s, COUNT(*) AS n FROM {$sql[0]} c GROUP BY SUBSTR( c.k, 1, 1 )", $sql[1] ) : array() as $r ) {
			$out[ (string) $at[ (string) $r['s'] ] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * One page of a section, the newest activity first: the ids of its cards, with how many Projects each stands for.
	 *
	 * @param string[]|null $only
	 * @return array<string,int> project id => Projects on the card
	 */
	public static function page( int $uid, string $view, string $section, int $offset = 0, int $limit = self::PAGE, ?array $only = null, string $kind = '' ): array {
		$sql = isset( self::PLACE[ $section ] ) ? self::cards_sql( $uid, self::args( $uid, $view, $only ), $kind ) : null;
		$out = array();
		foreach ( $sql ? self::rows( "SELECT c.k, c.n FROM {$sql[0]} c WHERE SUBSTR( c.k, 1, 1 ) = %s ORDER BY c.k ASC LIMIT %d OFFSET %d", array_merge( $sql[1], array( self::PLACE[ $section ], max( 1, min( self::MOST, $limit ) ), max( 0, $offset ) ) ) ) : array() as $r ) {
			$out[ substr( (string) $r['k'], 11 ) ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * The kinds of work a list holds: [ slug => current cards ], every kind any of its Projects has (one whose Projects are
	 * all in Older keeps its place, with 0), the most frequent first.
	 *
	 * @param string[]|null $only
	 */
	public static function kinds( int $uid, string $view, ?array $only = null ): array {
		$sql = self::cards_sql( $uid, self::args( $uid, $view, $only ) );
		$out = array();
		$old = "'" . self::PLACE[ ZJOB_Part_Stage::OLDER ] . "', '" . self::PLACE[ ZJOB_Part_Stage::TESTS ] . "'";
		foreach ( $sql ? self::rows( "SELECT st.kinds, CASE WHEN SUBSTR( c.k, 1, 1 ) IN ( {$old} ) THEN 0 ELSE 1 END AS now_so, COUNT(*) AS n FROM {$sql[0]} c JOIN " . ZJOB_Part_Stage::table() . " st ON st.project_id = SUBSTR( c.k, 12 ) WHERE st.kinds <> '' GROUP BY st.kinds, CASE WHEN SUBSTR( c.k, 1, 1 ) IN ( {$old} ) THEN 0 ELSE 1 END", $sql[1] ) : array() as $r ) {
			foreach ( ZJOB_Part_Stage::unpack( (string) $r['kinds'] ) as $k ) {
				$out[ $k ] = ( $out[ $k ] ?? 0 ) + ( (int) $r['now_so'] ? (int) $r['n'] : 0 );
			}
		}
		arsort( $out );
		return $out;
	}

	/**
	 * The other Projects on the cards of a page: [ card's id => ids of the others, the newest activity first ], only those
	 * this list may show.
	 *
	 * @param array<string,int> $page page()'s answer
	 * @param string[]|null     $only
	 */
	public static function others( int $uid, string $view, array $page, ?array $only = null ): array {
		$many = array_map( 'strval', array_keys( array_filter( $page, static function ( $n ) {
			return $n > 1;
		} ) ) );
		$keys = array();
		foreach ( $many ? (array) ZJOB_Part_Stage::rows( $many, false ) : array() as $pid => $r ) {
			$keys[ (string) $r['home_key'] ] = (string) $pid;
		}
		unset( $keys[''] );
		$rule = $keys ? Zjob_Project::list_where( $uid, self::args( $uid, $view, $only ) ) : null;
		$out  = array();
		if ( $rule ) {
			$ts   = ZJOB_Part_Stage::sees_billing( $uid ) ? 'st.activity_ts' : 'st.work_ts';
			$real = 'as_ever' === self::tests( $uid ) ? '' : ' AND COALESCE( st.is_test, 0 ) = 0'; // a test is never on another's card
			foreach ( self::rows( 'SELECT wi.id, st.home_key FROM ' . Zdz_Flow_DB::work_items() . ' wi JOIN ' . ZJOB_Part_Stage::table() . " st ON st.project_id = wi.id WHERE {$rule[0]}{$real} AND st.home_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ") ORDER BY {$ts} DESC, wi.id ASC LIMIT 500", array_merge( $rule[1], array_map( 'strval', array_keys( $keys ) ) ) ) as $r ) {
				$card = $keys[ (string) $r['home_key'] ] ?? '';
				if ( '' !== $card && $card !== (string) $r['id'] ) {
					$out[ $card ][] = (string) $r['id'];
				}
			}
		}
		return $out;
	}

	/* ── the words ───────────────────────────────────────────────────────────────────────────────────────── */

	/** Typed words as they are looked for, each once; a "#" before a number is left off. @return string[] */
	private static function split( string $typed ): array {
		$typed = self::fold( function_exists( 'mb_substr' ) ? mb_substr( $typed, 0, self::MAX_CHARS ) : substr( $typed, 0, self::MAX_CHARS ) );
		$words = array_map( static function ( $w ) {
			return ltrim( trim( $w, ',;' ), '#' );
		}, explode( ' ', $typed ) );
		return array_slice( array_values( array_unique( array_filter( $words, 'strlen' ) ) ), 0, self::MAX_WORDS );
	}

	/**
	 * The Projects some typed words name, of all this person may open: { ids, n: how many there are in all }. An account in
	 * Privacy View finds nothing: a search looks at names and streets in the clear, and could spell them out.
	 *
	 * @return array{ids:string[],n:int}
	 */
	public static function match( string $typed, int $uid, int $offset = 0, int $limit = self::PAGE ): array {
		global $wpdb;
		$none  = array( 'ids' => array(), 'n' => 0 );
		$words = self::split( $typed );
		if ( ! $words || ! self::ready() || ZJOB_Privacy_View::on() ) {
			return $none;
		}
		$rule = Zjob_Project::list_where( $uid, self::args( $uid, 'all', null ) );
		if ( null === $rule ) {
			return $none;
		}
		list( $where, $params ) = $rule;
		$where                 .= self::no_tests( $uid );
		$bill                   = ZJOB_Part_Stage::sees_billing( $uid );
		foreach ( $words as $w ) {
			$like     = '%' . $wpdb->esc_like( $w ) . '%';
			$where   .= $bill ? ' AND ( st.find_words LIKE %s OR st.bill_words LIKE %s )' : ' AND st.find_words LIKE %s';
			$params   = array_merge( $params, $bill ? array( $like, $like ) : array( $like ) );
		}
		$from = Zdz_Flow_DB::work_items() . ' wi JOIN ' . ZJOB_Part_Stage::table() . ' st ON st.project_id = wi.id';
		$n    = (int) ( self::rows( "SELECT COUNT(*) AS n FROM {$from} WHERE {$where}", $params )[0]['n'] ?? 0 );
		$ts   = $bill ? 'st.activity_ts' : 'st.work_ts';
		$rows = $n > $offset ? self::rows( "SELECT wi.id FROM {$from} WHERE {$where} ORDER BY CASE WHEN st.find_words LIKE %s THEN 0 ELSE 1 END ASC, {$ts} DESC, wi.id ASC LIMIT %d OFFSET %d",
			array_merge( $params, array( '%' . $wpdb->esc_like( implode( ' ', $words ) ) . '%', max( 1, min( self::MOST, $limit ) ), max( 0, $offset ) ) ) ) : array();
		return array( 'ids' => array_map( 'strval', array_column( $rows, 'id' ) ), 'n' => $n );
	}

	/**
	 * Projects some words name, for another screen to choose one from: { id, code, customer, address, stage }[], the best match
	 * first. Only Projects this person may open; the shared device and an account in Privacy View find none.
	 *
	 * @return array<int,array{id:string,code:string,customer:string,address:string,stage:array{key:string,label:string}}>
	 */
	public static function find( string $typed, int $uid, int $limit = self::PAGE ): array {
		if ( $uid <= 0 || ( class_exists( 'ZJOB_My_Next' ) && ! ZJOB_My_Next::is_person( $uid ) ) ) {
			return array();
		}
		ZJOB_Part_Stage::place_some();
		$ids   = self::match( $typed, $uid, 0, $limit )['ids'];
		$rows  = $ids ? (array) ZJOB_Part_Stage::rows( $ids, false ) : array();
		$facts = $ids ? (array) Zjob_Project::brief( $ids ) : array();
		$out   = array();
		foreach ( $ids as $pid ) {
			$r = $rows[ $pid ] ?? null;
			$p = $facts[ $pid ] ?? null;
			if ( ! $r || ! $p || ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
				continue;
			}
			$key   = ZJOB_Part_Stage::stage_for( $r, $uid, $p );
			$out[] = array(
				'id'       => $pid,
				'code'     => (string) $p['human_code'],
				'customer' => '' !== (string) $r['customer'] ? (string) $r['customer'] : (string) $r['business'],
				'address'  => (string) $r['address'],
				'stage'    => array( 'key' => $key, 'label' => ZJOB_Part_Stage::label( $key ) ),
			);
		}
		return $out;
	}
}
