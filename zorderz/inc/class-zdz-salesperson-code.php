<?php
/**
 * ZDZ_Salesperson_Code -- one person's salesperson code, read the same way everywhere.
 *
 * The code is the short handle that ties a person to their sales, leads and documents ("AB"). Two screens keep one:
 *
 *   the profile     "Salesperson Code" on the person's WordPress profile, the lead generator's match key
 *                   (PROFILE_KEY, also read by the Leads app);
 *   the commission  the person's party code, set by the commission plan or a compensation pack (PARTY_KEY).
 *
 * get() reads the profile's code, then the party code, and returns the first that is set; party() reads the party
 * code first. Every reader of "this person's code" in the theme goes through here, so a code set on either screen is
 * seen by both.
 *
 * Beside them stands the person's short code (SHORT_KEY, "Initials" on Zorderz → Dashboard and on the profile). shown()
 * is what a list writes for a person: that short code, else the code above, else the first letters of their name.
 * held() says which of some words are somebody's own code: such a word names that person on paperwork
 * (ZDZ_Doc_Conventions::reserved_tokens()).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Salesperson_Code {

	/** The profile's "Salesperson Code" (the lead generator's match key). The profile screen writes it. */
	const PROFILE_KEY = 'zl_salesperson_code';

	/** The person's party code (the commission plan's). */
	const PARTY_KEY = 'zdz_party_code';

	/** The person's short code (initials), as their badge shows it. */
	const SHORT_KEY = 'zdz_user_initials';

	/** One more code that a person's invoices, jobs, or leads carry ("Second salesperson code" on the profile). */
	const BILLING_KEY = 'zdz_salesperson_initials';

	/** The longest code the profile field keeps. */
	const MAX = 10;

	/** The person's code: the profile's, else the party code ('' when neither is set). */
	public static function get( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$code = self::profile( $user_id );
		return '' !== $code ? $code : self::party( $user_id );
	}

	/** The profile field's code. */
	public static function profile( int $user_id ): string {
		return $user_id > 0 ? self::clean( self::read( $user_id, self::PROFILE_KEY ) ) : '';
	}

	/** The party code. */
	public static function party( int $user_id ): string {
		return $user_id > 0 ? self::clean( self::read( $user_id, self::PARTY_KEY ) ) : '';
	}

	/** The person's own code as a badge can show it: one to five letters or digits; '' when they have none. */
	public static function own( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		foreach ( array( self::clean( self::read( $user_id, self::SHORT_KEY ) ), self::get( $user_id ) ) as $c ) {
			if ( '' !== $c && preg_match( '/^[\p{L}\p{N}]{1,5}$/u', $c ) ) {
				return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $c, 'UTF-8' ) : strtoupper( $c );
			}
		}
		return '';
	}

	/** What a list shows for a person: their own code, else the first letters of their name, else "?". */
	public static function shown( int $user_id, string $name = '' ): string {
		$own = self::own( $user_id );
		if ( '' !== $own ) {
			return $own;
		}
		$ini = self::from_name( $name );
		return '' !== $ini ? $ini : '?';
	}

	/** PURE: the first letters of a name's first two words. */
	public static function from_name( string $name ): string {
		$out = '';
		foreach ( array_slice( (array) preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY ), 0, 2 ) as $w ) {
			$out .= function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( (string) $w, 0, 1, 'UTF-8' ), 'UTF-8' ) : strtoupper( substr( (string) $w, 0, 1 ) );
		}
		return $out;
	}

	/**
	 * Which of these words are somebody's own code here, in capitals. Someone who has left counts: the paperwork with
	 * their code stays theirs. The shared device is nobody.
	 *
	 * @param string[] $words
	 * @return string[]
	 */
	public static function held( array $words ): array {
		$words = array_values( array_unique( array_map( 'strtoupper', array_filter( array_map( 'strval', $words ), 'strlen' ) ) ) );
		if ( ! $words || ! function_exists( 'get_users' ) ) {
			return array();
		}
		$keys = array( self::SHORT_KEY, self::BILLING_KEY, self::PROFILE_KEY, self::PARTY_KEY );
		$any  = array( 'relation' => 'OR' );
		foreach ( $keys as $k ) {
			$any[] = array( 'key' => $k, 'value' => array_merge( $words, array_map( 'strtolower', $words ) ), 'compare' => 'IN' );
		}
		$out = array();
		foreach ( (array) get_users( array( 'fields' => 'ID', 'number' => 200, 'meta_query' => $any ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- once a request, a few fixed words
			$id = (int) ( is_object( $id ) ? ( $id->ID ?? 0 ) : $id );
			if ( $id <= 0 || ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $id ) ) ) {
				continue;
			}
			foreach ( $keys as $k ) {
				$out[ strtoupper( self::clean( self::read( $id, $k ) ) ) ] = true;
			}
		}
		return array_values( array_intersect( $words, array_map( 'strval', array_keys( $out ) ) ) );
	}

	/** PURE: a stored value as a code: trimmed text without line breaks, or ''. A value that is not a short line of text is no code. */
	public static function clean( $v ): string {
		if ( ! is_string( $v ) && ! is_int( $v ) ) {
			return '';
		}
		$v = trim( (string) $v );
		if ( '' === $v || strlen( $v ) > 64 || preg_match( '/[\x00-\x1F\x7F]/', $v ) ) {
			return '';
		}
		return $v;
	}

	/**
	 * Save the profile field. The code is kept as typed (codes are matched exactly), at most MAX characters; an empty
	 * value clears it.
	 */
	public static function save_profile( int $user_id, string $code ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$code = substr( trim( $code ), 0, self::MAX );
		update_user_meta( $user_id, self::PROFILE_KEY, $code );
	}

	/** @return mixed The stored value. */
	private static function read( int $user_id, string $key ) {
		return function_exists( 'get_user_meta' ) ? get_user_meta( $user_id, $key, true ) : '';
	}
}
