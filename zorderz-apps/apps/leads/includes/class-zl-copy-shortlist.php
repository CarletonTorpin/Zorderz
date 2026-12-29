<?php
/**
 * Zorderz Leads: which customers a search looks up, asked from the site's own copy of the billing system first.
 *
 * Without a copy, a search with a town, a postal code or a spend range reads every paid invoice of its lookback, looks up
 * every customer on them in the billing system and the CRM, and applies those filters last: many look-ups to keep a few.
 * The assistant's read `ledger.lead_customers` answers the same question from the site's hourly copy:
 *
 *   nobody     the search ends at once, saying what the copy holds over all years (none_message());
 *   some       only those customers are looked up (keep()). Nobody is lost: customers the copy cannot judge (an invoice that
 *              names no town, or no postal code) and customers with an invoice the copy does not hold in its present state
 *              are looked up too, and checked by their billing address (extras(), billing_ok());
 *   not used   every customer is checked, as without a copy, and the progress line says why.
 *
 * The copy matched the town of the job, so the billing-town filter is skipped for the customers it named. It applies the
 * lower spend bound only; both bounds are checked again from the invoices the billing system returns. It is asked through
 * the capability registry, as the signed-in person; never by reading another app's tables.
 *
 * Switch: the option `zl_copy_first`. Anything but off, 0, no or false is on.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Copy_Shortlist {

	const OPTION = 'zl_copy_first';
	const VERB   = 'ledger.lead_customers';

	/** @var callable|null ( verb, args ) => the registry's answer (tests) */
	public static $invoker = null;

	/** @var int|null the clock, a Unix time (tests) */
	public static $now = null;

	/* ─────────────────────────────── asking ─────────────────────────────── */

	/** The switch: on unless the option says off. */
	public static function enabled(): bool {
		return ! in_array( strtolower( trim( (string) get_option( self::OPTION, 'on' ) ) ), array( 'off', '0', 'no', 'false' ), true );
	}

	/** Pure. Does this search have something the copy can narrow by: a place, or a spend bound? */
	public static function wanted( array $opts ): bool {
		return array() !== self::terms( (string) ( $opts['city_zip_filter'] ?? '' ) ) || self::amount( $opts['spend_min'] ?? 0 ) > 0 || self::amount( $opts['spend_max'] ?? 0 ) > 0;
	}

	/** Pure. The location box, split as ZL_Lead_Generator::filter_by_city_zip() splits it. */
	public static function terms( string $filter ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $filter ) ), 'strlen' ) );
	}

	/** The lookback's first day, as the billing read of the same search works it out. All history begins in the year the business says its books do. */
	public static function date_min( int $lookback_days, int $now ): string {
		$first = ZL_Choices::is_all( $lookback_days ) && class_exists( 'ZANA_Ledger_Rules' ) ? (int) ( ZANA_Ledger_Rules::get()['history_from_year'] ?? 0 ) : 0;
		return $first > 0 ? sprintf( '%04d-01-01', $first ) : ZL_Choices::since( $lookback_days, $now );
	}

	/**
	 * Ask the copy. Always an array with 'used'. Used: ids (customer id => true), matched, all_years and what read_answer()
	 * lists. Not used: reason, in plain words.
	 */
	public static function ask( array $opts, int $lookback_days ): array {
		if ( ! self::enabled() ) {
			return self::unused( __( 'searching the site\'s copy first is switched off', 'zorderz' ) );
		}
		if ( ! self::wanted( $opts ) ) {
			return self::unused( __( 'no town, postal code or spend range to narrow by', 'zorderz' ) );
		}
		$args = array(
			'places'    => self::terms( (string) ( $opts['city_zip_filter'] ?? '' ) ),
			'spend_min' => max( 0.0, self::amount( $opts['spend_min'] ?? 0 ) ),
			'spend_max' => max( 0.0, self::amount( $opts['spend_max'] ?? 0 ) ),
			'date_min'  => self::date_min( max( 1, $lookback_days ), null !== self::$now ? (int) self::$now : time() ),
		);
		try {
			$r = self::invoke( $args );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: the site\'s copy could not be asked (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fixed words and the kind of failure, for whoever looks into it
			$r = array( 'success' => false );
		}
		return self::read_answer( $r, $args['places'] );
	}

	/**
	 * Pure. The registry's answer as ask() gives it. With places asked for ($terms), the copy is used only when it says that
	 * it read them all: an answer that does not is never taken for "nobody lives there".
	 */
	public static function read_answer( $r, array $terms = array() ): array {
		if ( ! is_array( $r ) ) {
			return self::unused( __( 'the site\'s copy did not answer', 'zorderz' ) );
		}
		if ( ! empty( $r['missing'] ) ) {
			return self::unused( __( 'this site keeps no copy that can be asked', 'zorderz' ) );
		}
		if ( ! empty( $r['denied'] ) ) {
			return self::unused( __( 'the site\'s copy is not available on this account', 'zorderz' ) );
		}
		if ( empty( $r['success'] ) ) {
			return self::unused( __( 'the site\'s copy could not answer', 'zorderz' ) );
		}
		if ( empty( $r['used'] ) ) {
			$why = is_string( $r['reason'] ?? null ) ? $r['reason'] : '';
			if ( 'places not read' === $why && ! empty( $r['places_unread'] ) ) {
				/* translators: %s: the towns or postal codes that were not understood */
				return self::unused( sprintf( __( 'the site\'s copy could not read the location "%s"', 'zorderz' ), implode( ', ', self::words( $r['places_unread'] ) ) ) );
			}
			return self::unused( self::reason_words( $why ) );
		}
		if ( $terms && ( empty( $r['places'] ) || ! empty( $r['places_unread'] ) ) ) {
			return self::unused( __( 'the site\'s copy could not read the whole location', 'zorderz' ) );
		}
		$ids    = self::id_set( $r['customer_ids'] ?? array() );
		$u_town = array_diff_key( self::id_set( $r['unplaced_town_ids'] ?? array() ), $ids );
		$u_code = array_diff_key( self::id_set( $r['unplaced_zip_ids'] ?? array() ), $ids );
		$recent = array();
		foreach ( (array) ( $r['recent'] ?? array() ) as $invoice => $when ) {
			$recent[ (string) $invoice ] = (string) $when;
		}
		$steps = array();
		foreach ( (array) ( $r['steps'] ?? array() ) as $label => $step ) {
			$steps[ (string) $label ] = (int) $step;
		}
		// A cut that is not a time would switch the "newer than the copy" check off without a word: then every invoice that
		// was changed at all is checked, as when the list of changed invoices was too long to send.
		$cut   = (string) ( $r['recent_cut'] ?? '' );
		$bad   = '' !== $cut && ! self::is_utc( $cut );
		return array(
			'used'           => true,
			'ids'            => $ids,
			'matched'        => count( $ids ),
			'unplaced'       => array_diff_key( self::id_set( $r['unplaced_ids'] ?? array() ), $ids ) + $u_town + $u_code,
			'unplaced_town'  => $u_town,
			'unplaced_code'  => $u_code,
			'recent'         => $recent,
			'recent_cut'     => $bad ? '0000-00-00 00:00:00' : $cut,
			'recent_capped'  => $bad || ! empty( $r['recent_capped'] ),
			'steps'          => $steps,
			'read_as'        => self::name_lists( $r['read_as'] ?? array() ),
			'left_out'       => self::name_lists( $r['left_out'] ?? array() ),
			'places_unknown' => self::words( $r['places_unknown'] ?? array() ),
			'all_years'      => max( 0, (int) ( $r['all_years'] ?? 0 ) ),
			'source_line'    => is_string( $r['source_line'] ?? null ) ? $r['source_line'] : '',
		);
	}

	/* ─────────────────────────────── who is looked up (pure) ─────────────────────────────── */

	/** The customers of $grouped (customer id => invoices) that are in $ids. */
	public static function keep( array $grouped, array $ids ): array {
		return array_filter( $grouped, function ( $cid ) use ( $ids ) { return isset( $ids[ (string) $cid ] ); }, ARRAY_FILTER_USE_KEY );
	}

	/**
	 * The customers looked up besides the ones the copy named, each with the places their billing address is checked against:
	 *   - one the copy cannot judge by a kind of place, because an invoice of theirs names none: the places of that kind;
	 *   - one with an invoice the copy does not hold in its present state (changed since recent_cut, and not listed with
	 *     that time): every place asked for. An invoice whose time is not known is taken as held.
	 *
	 * @param array $grouped customer id => the billing system's invoices
	 * @param array $res     read_answer()'s
	 * @return array customer id => places
	 */
	public static function extras( array $grouped, array $res, array $terms ): array {
		$split = self::split_terms( $terms );
		$out   = array();
		foreach ( array( 'unplaced_town' => 'town', 'unplaced_code' => 'code' ) as $key => $kind ) {
			foreach ( array_keys( (array) ( $res[ $key ] ?? array() ) ) as $id ) {
				if ( isset( $grouped[ $id ] ) && $split[ $kind ] ) {
					$out[ $id ] = array_values( array_unique( array_merge( $out[ $id ] ?? array(), $split[ $kind ] ) ) );
				}
			}
		}
		$cut = (string) ( $res['recent_cut'] ?? '' );
		if ( '' === $cut ) {
			return $out;
		}
		foreach ( $grouped as $cid => $invoices ) {
			if ( isset( $res['ids'][ (string) $cid ] ) ) {
				continue;
			}
			foreach ( (array) $invoices as $inv ) {
				$when = self::utc( $inv['updated'] ?? '' );
				if ( '' === $when || $when < $cut ) {
					continue;
				}
				$id = (string) ( $inv['invoiceid'] ?? ( $inv['id'] ?? '' ) );
				if ( ! empty( $res['recent_capped'] ) || '' === $id || ( $res['recent'][ $id ] ?? null ) !== $when ) {
					$out[ $cid ] = $terms;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Is this billing address ("Springfield, XX 12345") in one of these places? A postal code: written in the address. A
	 * town the copy knows by its whole name (step 1): the billing town is that name, so a town never matches a longer name
	 * that ends with it. Any other town: the search's own rule, the words anywhere in the address.
	 */
	public static function billing_ok( $address, array $terms, array $steps ): bool {
		if ( ! $terms ) {
			return true;   // no place was asked for
		}
		$address = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', (string) $address ) );
		$town    = self::town_key( self::billing_town( $address ) );
		$whole   = array();
		foreach ( $steps as $label => $step ) {
			if ( 1 === (int) $step ) {
				$whole[ self::town_key( (string) $label ) ] = true;
			}
		}
		foreach ( $terms as $t ) {
			$t = trim( (string) $t );
			if ( '' === $t ) {
				continue;
			}
			if ( self::is_code( $t ) ) {
				if ( self::has_code( $address, $t ) ) {
					return true;
				}
				continue;
			}
			$key = self::town_key( $t );
			if ( '' !== $key && isset( $whole[ $key ] ) ? $town === $key : false !== strpos( self::fold( $address ), self::fold( $t ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** The postal codes and the towns, apart: a place with a digit in it is a postal code, as the copy reads it. */
	public static function split_terms( array $terms ): array {
		$out = array( 'code' => array(), 'town' => array() );
		foreach ( $terms as $t ) {
			$out[ self::is_code( (string) $t ) ? 'code' : 'town' ][] = (string) $t;
		}
		return $out;
	}

	private static function is_code( string $t ): bool {
		return 1 === preg_match( '/\d/', $t );
	}

	/** Is this postal code in the address, whole or as the first part of a two-part one? "12345-6789" stands for "12345". */
	private static function has_code( string $address, string $code ): bool {
		$code = (string) preg_replace( '/^(\d{5})-\d{4}$/', '$1', strtoupper( trim( $code ) ) );
		$re   = implode( '[ -]?', array_map( function ( $c ) { return preg_quote( $c, '/' ); }, preg_split( '/[ -]+/', $code, -1, PREG_SPLIT_NO_EMPTY ) ) );
		return '' !== $re && 1 === preg_match( '/(?<![A-Z0-9])' . $re . '(?![A-Z0-9])/', strtoupper( $address ) );
	}

	/** The town of a billing address: what stands before the first comma, without a note, a code or a postal code after it. */
	public static function billing_town( string $address ): string {
		$t = explode( ',', $address )[0];
		$t = (string) preg_replace( array( '/\s*[(\[].*$/us', '/\s+[-\x{2013}]\s+.*$/us', '/(?:\s+\S*\d\S*)+$/u' ), '', $t );
		return trim( $t, " .;:\t" );
	}

	/** A town as it is compared: the copy's own rule when it is there, else without accents, capitals or punctuation. */
	private static function town_key( string $t ): string {
		if ( class_exists( 'ZANA_Lead_Shortlist' ) && class_exists( 'ZANA_Ledger_Figures' ) && class_exists( 'ZANA_Ledger_Enrich' ) ) {
			return ZANA_Lead_Shortlist::town_key( $t );
		}
		return trim( (string) preg_replace( array( "/[.'\x{2019}`]+/u", '/[\s\x{2010}-\x{2015}-]+/u' ), array( '', ' ' ), self::fold( $t ) ) );
	}

	/** Lower case, accents taken off. */
	private static function fold( string $s ): string {
		if ( function_exists( 'remove_accents' ) ) {
			$s = (string) remove_accents( $s );
		} elseif ( class_exists( 'Normalizer' ) ) {
			$s = (string) preg_replace( '/\p{Mn}+/u', '', (string) Normalizer::normalize( $s, Normalizer::FORM_D ) );
		}
		return mb_strtolower( $s, 'UTF-8' );
	}

	/* ─────────────────────────────── what a person is told (pure) ─────────────────────────────── */

	/** Why the copy was not used: the read's own reasons, in words. */
	public static function reason_words( string $why ): string {
		$words = array(
			'off'               => __( 'the site\'s copy is switched off', 'zorderz' ),
			'viewer'            => __( 'only owners and administrators search from the site\'s copy for now', 'zorderz' ),
			'not complete'      => __( 'the site\'s copy is still loading', 'zorderz' ),
			'not fresh'         => __( 'the site\'s copy has not caught up in the last 3 hours', 'zorderz' ),
			'recent window'     => __( 'a lookback of a week or less is read live', 'zorderz' ),
			'before the copy'   => __( 'the lookback starts before the site\'s copy does', 'zorderz' ),
			'no window'         => __( 'the lookback could not be read', 'zorderz' ),
			'read failed'       => __( 'the site\'s copy could not be read', 'zorderz' ),
			'too many matches'  => __( 'too many customers matched for a shortlist', 'zorderz' ),
			'places not read'   => __( 'the site\'s copy could not read the location', 'zorderz' ),
			'nothing to narrow' => __( 'a highest spend alone is checked from the invoices themselves', 'zorderz' ),
		);
		return $words[ $why ] ?? __( 'the site\'s copy was not used', 'zorderz' );
	}

	/** The progress line once the billing system answered: $found of the copy's customers are looked up, and $extra more. */
	public static function used_message( array $res, int $found, int $extra, bool $has_terms = true ): string {
		/* translators: 1: a number of customers, 2: how many of them are looked up */
		$m = sprintf( _n( 'The site\'s copy found %1$s matching customer: looking up %2$s', 'The site\'s copy found %1$s matching customers: looking up %2$s', (int) $res['matched'], 'zorderz' ), self::number( (int) $res['matched'] ), self::number( $found ) );
		return $m . self::plus( $extra, $has_terms ) . '.' . self::notes( $res );
	}

	/** The same at the end of a search that found nobody: never that the rest have no invoices, only what came back. */
	public static function end_words( array $res, int $found, int $extra, bool $has_terms = true ): string {
		/* translators: 1: a number of customers, 2: the billing system, 3: how many of them it returned an invoice for */
		$m = sprintf( _n( 'The site\'s copy found %1$s matching customer; %2$s returned paid invoices in this lookback for %3$s', 'The site\'s copy found %1$s matching customers; %2$s returned paid invoices in this lookback for %3$s', (int) $res['matched'], 'zorderz' ), self::number( (int) $res['matched'] ), self::billing_system(), self::number( $found ) );
		return $m . self::plus( $extra, $has_terms ) . '. ' . __( 'All of them were checked.', 'zorderz' ) . self::notes( $res );
	}

	/** And at the end of one that could have used the copy and did not. */
	public static function unused_words( string $reason ): string {
		/* translators: %s: why the site's copy was not used */
		return sprintf( __( 'Every customer was checked (%s).', 'zorderz' ), $reason );
	}

	private static function plus( int $extra, bool $has_terms ): string {
		/* translators: 1: a number of customers, 2: why they are looked up too */
		return $extra > 0 ? sprintf( __( ', plus %1$s %2$s', 'zorderz' ), self::number( $extra ), self::extra_words( $has_terms ) ) : '';
	}

	/** Why the extra customers are looked up. */
	public static function extra_words( bool $has_terms ): string {
		return $has_terms ? __( 'to check by billing address', 'zorderz' ) : __( 'with an invoice newer than the copy', 'zorderz' );
	}

	/** What the copy said beside its list: how loosely a town was read, places it does not know, how current it is. */
	public static function notes( array $res ): string {
		$m = '';
		foreach ( (array) ( $res['read_as'] ?? array() ) as $label => $towns ) {
			/* translators: 1: a place as typed, 2: the towns it was read as */
			$m .= ' ' . sprintf( __( '"%1$s" was read as %2$s.', 'zorderz' ), $label, implode( ', ', (array) $towns ) );
		}
		foreach ( (array) ( $res['left_out'] ?? array() ) as $label => $towns ) {
			/* translators: 1: a town as typed, 2: towns with a longer name */
			$m .= ' ' . sprintf( __( '"%1$s" is the town itself, not %2$s.', 'zorderz' ), $label, implode( ', ', (array) $towns ) );
		}
		if ( ! empty( $res['places_unknown'] ) ) {
			/* translators: %s: towns or postal codes */
			$m .= ' ' . sprintf( __( 'No paid jobs in the copy for: %s.', 'zorderz' ), implode( ', ', (array) $res['places_unknown'] ) );
		}
		return '' !== (string) ( $res['source_line'] ?? '' ) ? $m . ' ' . $res['source_line'] : $m;
	}

	/**
	 * The last word of a search the copy ended: what it looked for, and what all years would give. A longer lookback is
	 * advised only when it could help: with a highest spend it can only push a customer over it.
	 */
	public static function none_message( array $res, string $applied, float $spend_max = 0.0 ): string {
		/* translators: 1: the billing system, 2: the filters */
		$m   = sprintf( __( 'The site\'s copy of %1$s has no customer with paid invoices for: %2$s.', 'zorderz' ), self::billing_system(), $applied );
		$all = (int) ( $res['all_years'] ?? 0 );
		if ( $all > 0 && $spend_max <= 0 ) {
			/* translators: %s: a number of customers */
			$m .= ' ' . sprintf( _n( 'Over all years there is %s: try a longer lookback.', 'Over all years there are %s: try a longer lookback.', $all, 'zorderz' ), self::number( $all ) );
		}
		$m .= self::notes( $res );
		if ( '' !== (string) ( $res['source_line'] ?? '' ) ) {
			$m .= ' ' . __( 'An invoice entered or paid after that is not in it yet.', 'zorderz' );
		}
		return $m . ' ' . __( 'Nothing was looked up in the billing system or the CRM.', 'zorderz' );
	}

	/** The filters the copy applied, in words: the places, the lowest spend (it applies no highest) and the lookback. */
	public static function applied( array $opts, int $lookback_days ): string {
		return ZL_Lead_Groups::search_words( array(
			'city_zip_filter' => (string) ( $opts['city_zip_filter'] ?? '' ),
			'spend_min'       => self::amount( $opts['spend_min'] ?? 0 ),
			'lookback_days'   => $lookback_days,
		) );
	}

	/** What the billing system is called on a screen. */
	public static function billing_system(): string {
		$s = trim( (string) apply_filters( 'zdz_system_of_record_label', '' ) );
		return '' !== $s ? $s : __( 'the billing system', 'zorderz' );
	}

	/* ─────────────────────────────── small helpers ─────────────────────────────── */

	private static function invoke( array $args ) {
		if ( is_callable( self::$invoker ) ) {
			return call_user_func( self::$invoker, self::VERB, $args );
		}
		if ( ! class_exists( 'ZDZ_Capabilities' ) || null === ZDZ_Capabilities::get( self::VERB ) ) {
			return array( 'success' => false, 'missing' => true );
		}
		return ZDZ_Capabilities::invoke( self::VERB, $args );
	}

	private static function unused( string $reason ): array {
		return array( 'used' => false, 'reason' => $reason );
	}

	private static function amount( $v ): float {
		return is_numeric( $v ) ? (float) $v : 0.0;
	}

	private static function number( int $n ): string {
		return function_exists( 'number_format_i18n' ) ? number_format_i18n( $n ) : number_format( $n );
	}

	/** Customer ids as a set: positive whole numbers only. */
	public static function id_set( $list ): array {
		$out = array();
		foreach ( (array) $list as $id ) {
			if ( ( is_int( $id ) || is_string( $id ) ) && preg_match( '/^[1-9]\d{0,17}$/', (string) $id ) ) {
				$out[ (string) $id ] = true;
			}
		}
		return $out;
	}

	private static function words( $list ): array {
		return array_values( array_filter( array_map( 'strval', array_filter( (array) $list, 'is_scalar' ) ), 'strlen' ) );
	}

	/** place => names, from read_as and left_out. */
	private static function name_lists( $raw ): array {
		$out = array();
		foreach ( (array) $raw as $label => $names ) {
			$out[ (string) $label ] = self::words( $names );
		}
		return $out;
	}

	/** One of the billing system's times as the copy keeps it: UTC, "Y-m-d H:i:s"; '' when it is not a time. */
	public static function utc( $v ): string {
		$t = is_numeric( $v ) ? (int) $v : ( is_string( $v ) && '' !== $v ? strtotime( $v ) : false );
		return $t ? gmdate( 'Y-m-d H:i:s', $t ) : '';
	}

	private static function is_utc( string $v ): bool {
		return 1 === preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $v );
	}
}
