<?php
/**
 * ZEST_Making - what the business says about how an estimate is made (Zorderz -> Settings, and an Identity Pack). Each one
 * starts as "as it was read": a business that sets none gets the same lines, words, and prices with this class as without.
 *
 *   option                  pack key                                               what it is
 *   zest_sizes_on_paper     document-conventions.yml estimate.sizes_on_paper       keep (the default) | team_only: sizes stay off
 *                                                                                  the customer's paper (ZEST_Sizes)
 *   zest_size_names         estimate.size_names: [ "2x4 lumber" ]                  names whose size is part of the name
 *   zest_line_notes         estimate.line_notes_on_paper: false                    team (the default) | paper: what is said about one
 *                                                                                  line is printed under it
 *   zest_spoken_dates       estimate.spoken_dates_as_dates: false                  keep (the default) | date: "next Tuesday" is
 *                                                                                  written as that day's date
 *   zest_location_line      estimate.location_line: { name: "Location",            the line that says where the job is: its name
 *                             also: [ "Property location" ], complete: true,       ('' : the conventions' own, or none), other
 *                             format: "{locality} ({initials})", note_sep: "" }    names it may have, and whether the town and the
 *                                                                                  seller's initials are filled in when missing
 *   zest_zero_by            rules.yml estimates.zero_by: office                    office (the default) | sellers: who may save an
 *                                                                                  estimate without any price
 *   zest_required           estimates.required: [ email ]                          what a priced estimate needs before it goes to
 *                                                                                  the billing system: email, or email and phone
 *   zest_stub_line          estimates.stub_line: { name: "To be priced",           the one line of an estimate that was made from a
 *                             text: "The lines follow after the visit." }          lead, until somebody prices it (ZEST_Lead_Stub)
 *   zest_same_customer      estimates.same_customer: { days: 180,                  how far back an estimate without prices is
 *                             many_places: [ "property management" ] }             offered when a new one is for the same customer
 *                                                                                  (0: never asked), and what the name of a customer
 *                                                                                  with many addresses says (ZEST_Picked::waiting())
 *   zest_returning_client   estimates.returning_customer: keep                     keep (the default) | update: a new estimate brings a
 *                                                                                  returning customer's record in the billing system up
 *                                                                                  to date (ZEST_Returning_Client)
 *
 * The date and location rules are plain functions of their arguments and are tested so.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Making {

	const DATES    = 'zest_spoken_dates';
	const LOCATION = 'zest_location_line';
	const ZERO_BY  = 'zest_zero_by';
	const REQUIRED = 'zest_required';
	const STUB     = 'zest_stub_line';
	const SAME     = 'zest_same_customer';
	const COMES    = 'zest_returning_client';

	const SAME_DAYS = 180;
	const MANY      = 5;   // more estimates without prices than this for one customer: they have many addresses

	/** option => [ its values, the default first ]. */
	const CHOICES = array(
		'zest_sizes_on_paper' => array( 'keep', 'team_only' ),
		'zest_line_notes'     => array( 'team', 'paper' ),
		self::DATES           => array( 'keep', 'date' ),
		self::ZERO_BY         => array( 'office', 'sellers' ),
		self::REQUIRED        => array( 'email', 'email_phone' ),
		self::COMES           => array( 'keep', 'update' ),
	);

	/** Every option of this class, for the pack's snapshot. */
	const OPTIONS = array( 'zest_sizes_on_paper', 'zest_size_names', 'zest_line_notes', 'zest_spoken_dates', 'zest_location_line', 'zest_zero_by', 'zest_required', 'zest_stub_line', 'zest_same_customer', 'zest_returning_client' );

	/** Pack keys under document-conventions.yml `estimate`, and under rules.yml `estimates`. */
	const DOC_KEYS  = array( 'sizes_on_paper', 'size_names', 'line_notes_on_paper', 'spoken_dates_as_dates', 'location_line' );
	const RULE_KEYS = array( 'zero_by', 'required', 'stub_line', 'same_customer', 'returning_customer' );

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ), 11 );
		add_filter( 'zdz_document_conventions', array( __CLASS__, 'conventions' ), 5 );
	}

	private static function is( string $option ): string {
		$v = function_exists( 'get_option' ) ? get_option( $option, self::CHOICES[ $option ][0] ) : self::CHOICES[ $option ][0];
		return in_array( $v, self::CHOICES[ $option ], true ) ? $v : self::CHOICES[ $option ][0];
	}

	public static function register(): void {
		foreach ( self::CHOICES as $o => $values ) {
			register_setting( 'zdz_core_settings_group', $o, array(
				'type'              => 'string',
				'default'           => $values[0],
				'sanitize_callback' => static function ( $v ) use ( $values ) { return in_array( $v, $values, true ) ? $v : $values[0]; },
			) );
		}
		register_setting( 'zdz_core_settings_group', ZEST_Sizes::NAMES_OPT, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'save_size_names' ) ) );
		register_setting( 'zdz_core_settings_group', self::STUB, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'stub_clean' ) ) );
		register_setting( 'zdz_core_settings_group', self::SAME, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'save_same' ) ) );
		register_setting( 'zdz_core_settings_group', self::LOCATION, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'save_location' ) ) );
	}

	/* ------------------------------------------------------------------ what the settings page sends; what cannot be kept is said there */

	public static function save_size_names( $v ): array {
		$kept = ZEST_Sizes::clean_names( $v );
		/* translators: %s: the names that were left out, in quotes */
		ZEST_Settings::say_left_out( ZEST_Sizes::NAMES_OPT, $v, $kept, __( 'Names with a size in them: %s was left out. A name has a figure in it, such as 2x4 lumber, and at most 80 characters.', 'zorderz' ) );
		return $kept;
	}

	public static function save_same( $v ): array {
		$got = self::same_clean( $v );
		if ( null === $got ) {
			return is_array( $v ) && $v ? ZEST_Settings::keep( self::SAME, __( 'When a customer has an estimate without prices: the number of days was not changed. It is a whole number from 0 to 3650.', 'zorderz' ) ) : array();
		}
		/* translators: %s: the words that were left out, in quotes */
		ZEST_Settings::say_left_out( self::SAME, is_array( $v ) ? ( $v['places'] ?? null ) : null, $got['places'], __( 'Customers with many addresses: %s was left out. At most 30 words or names fit, with up to 60 characters each.', 'zorderz' ) );
		return $got;
	}

	public static function save_location( $v ): array {
		$got = is_array( $v ) ? self::location_clean( $v + self::location() ) : array();
		return null !== $got ? $got : ZEST_Settings::keep( self::LOCATION, __( 'The line that says where the job is was not changed: its name has at most 60 characters, and no < or >.', 'zorderz' ) );
	}

	/* ------------------------------------------------------------------ days said in words */

	/** The estimate with the days its words name written as dates, where the business wants that. */
	public static function dates_in( array $estimate ): array {
		if ( 'date' !== self::is( self::DATES ) ) {
			return $estimate;
		}
		$today  = function_exists( 'current_time' ) ? (string) current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		$format = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::date_format() : 'n/j/Y';
		$first  = function_exists( 'get_option' ) ? (int) get_option( 'start_of_week', 1 ) : 1;
		$fix    = static function ( $v ) use ( $today, $format, $first ) {
			return is_string( $v ) ? self::dates( $v, $today, $format, $first ) : $v;
		};
		foreach ( (array) ( $estimate['line_items'] ?? array() ) as $k => $li ) {
			foreach ( is_array( $li ) ? array( 'description', 'sub_description', 'notes' ) : array() as $f ) {
				if ( isset( $li[ $f ] ) ) {
					$estimate['line_items'][ $k ][ $f ] = $fix( $li[ $f ] );
				}
			}
		}
		if ( isset( $estimate['notes'] ) ) {
			$estimate['notes'] = $fix( $estimate['notes'] );
		}
		return $estimate;
	}

	/**
	 * "tomorrow", "today", "yesterday", "next Tuesday", "this Friday", "this weekend", and "next week" as dates, so that they
	 * still mean the same day next week. "next Tuesday" is the first one after $today; "this Tuesday" is today when it is one;
	 * "this weekend" is its Saturday; "next week" is its first day ($first: 0 Sunday to 6 Saturday).
	 */
	public static function dates( string $text, string $today, string $format, int $first = 1 ): string {
		if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $today ) || 1 !== preg_match( '/\b(?:to(?:day|morrow)|yesterday|next|this)\b/i', $text ) ) {
			return $text;
		}
		$from  = new DateTimeImmutable( $today . ' 12:00:00', new DateTimeZone( 'UTC' ) );
		$names = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
		$in    = static function ( int $days ) use ( $from, $format ): string {
			return $from->modify( ( $days < 0 ? '' : '+' ) . $days . ' days' )->format( $format );
		};
		$until = static function ( int $day, bool $may_be_today ) use ( $from ): int {   // days until the next such weekday
			$d = ( $day - (int) $from->format( 'w' ) + 7 ) % 7;
			return 0 === $d && ! $may_be_today ? 7 : $d;
		};
		return (string) preg_replace_callback(
			'/\b(?:(today|tomorrow|yesterday)|(next|this)\s+(' . implode( '|', $names ) . '|weekend|week))\b(?![\'\x{2019}]\p{L})/iu',
			static function ( $m ) use ( $in, $until, $names, $first ) {
				$one = strtolower( $m[1] );
				if ( '' !== $one ) {
					return $in( array( 'today' => 0, 'tomorrow' => 1, 'yesterday' => -1 )[ $one ] );
				}
				$which = strtolower( $m[2] );
				$what  = strtolower( $m[3] );
				if ( 'week' === $what ) {
					return 'next' === $which ? $in( $until( ( $first % 7 + 7 ) % 7, false ) ) : $m[0];
				}
				if ( 'weekend' === $what ) {
					return 'this' === $which ? $in( $until( 6, true ) ) : $m[0];
				}
				return $in( $until( (int) array_search( $what, $names, true ), 'this' === $which ) );
			},
			$text
		);
	}

	/* ------------------------------------------------------------------ the line that says where the job is */

	/** { name, also, complete, format, note_sep }: what the business set; '' , [] and false: nothing. */
	public static function location(): array {
		return ( self::location_clean( function_exists( 'get_option' ) ? get_option( self::LOCATION, array() ) : array() ) ?? array() ) + array( 'name' => '', 'also' => array(), 'complete' => false, 'format' => '', 'note_sep' => '' );
	}

	private static function location_clean( $v ): ?array {
		if ( ! is_array( $v ) ) {
			return null;
		}
		$line = static function ( $x, int $max ): ?string {
			$x = is_scalar( $x ) ? (string) $x : null;
			return null !== $x && strlen( $x ) <= $max && ! preg_match( '/[<>\r\n]/', $x ) ? $x : null;
		};
		$name = $line( $v['name'] ?? '', 60 );
		$fmt  = $line( $v['format'] ?? '', 120 );
		$sep  = $line( $v['note_sep'] ?? '', 10 );
		$also = array();
		foreach ( is_array( $v['also'] ?? null ) ? $v['also'] : (array) preg_split( '/\s*,\s*/', is_scalar( $v['also'] ?? '' ) ? (string) ( $v['also'] ?? '' ) : '' ) as $a ) {
			$a = $line( $a, 60 );
			if ( null === $a || count( $also ) > 9 ) {
				return null;
			}
			if ( '' !== trim( $a ) ) {
				$also[] = trim( $a );
			}
		}
		if ( null === $name || null === $fmt || null === $sep || ( '' !== $fmt && ( false === strpos( $fmt, '{locality}' ) || false === strpos( $fmt, '{initials}' ) ) ) ) {
			return null;
		}
		return array( 'name' => trim( $name ), 'also' => $also, 'complete' => ! empty( $v['complete'] ), 'format' => $fmt, 'note_sep' => $sep );
	}

	/** Filter zdz_document_conventions: the line a business names here is one its estimates begin with, unless its conventions have one. */
	public static function conventions( $config ) {
		$l = self::location();
		if ( ! is_array( $config ) || ( '' === $l['name'] && '' === $l['format'] ) ) {
			return $config;
		}
		if ( '' !== $l['name'] ) {
			$there = array_filter( (array) ( $config['estimate']['leading'] ?? array() ), static function ( $s ) { return is_array( $s ) && 'location' === ( $s['id'] ?? '' ); } );
			if ( ! $there ) {
				$config['estimate']['leading'] = array_merge( array( array( 'id' => 'location', 'description' => $l['name'], 'description_synonyms' => $l['also'], 'price' => 0, 'quantity' => 1 ) ), (array) ( $config['estimate']['leading'] ?? array() ) );
			}
		}
		if ( '' !== $l['format'] ) {
			$config['estimate']['location_line']['format']   = $l['format'];
			$config['estimate']['location_line']['note_sep'] = $l['note_sep'];
		}
		return $config;
	}

	/** What the line that says where the job is may be called, in lower case; [] where this business's estimates have none. */
	public static function location_names(): array {
		$names = array();
		foreach ( class_exists( 'ZDZ_Doc_Conventions' ) ? (array) ZDZ_Doc_Conventions::get( 'estimate.leading', array() ) : array() as $s ) {
			if ( is_array( $s ) && ( 'location' === ( $s['id'] ?? '' ) || false !== stripos( (string) ( $s['description'] ?? '' ), 'location' ) ) ) {
				$names = array_merge( $names, array( (string) ( $s['description'] ?? '' ) ), array_map( 'strval', (array) ( $s['description_synonyms'] ?? array() ) ) );
			}
		}
		return array_values( array_filter( array_map( static function ( $n ) { return mb_strtolower( trim( $n ) ); }, $names ), 'strlen' ) );
	}

	/** The key of the line that says where the job is; null when there is none. */
	public static function location_key( array $items ) {
		$names = self::location_names();
		foreach ( $names ? $items : array() as $k => $li ) {
			if ( is_array( $li ) && is_scalar( $li['description'] ?? null ) && in_array( mb_strtolower( trim( (string) $li['description'] ) ), $names, true ) ) {
				return $k;
			}
		}
		return null;
	}

	/** Is that line completed here, which puts the lines on that estimates begin with? */
	public static function completes_location(): bool {
		return self::location()['complete'] && class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'complete_location_line' ) && (bool) self::location_names();
	}

	/**
	 * The lines with the one that says where the job is made whole: the customer's town and the seller's initials where it has
	 * none ($instead: in place of the ones it has, for an estimate that was given to somebody else). Only where the business
	 * asked for that and its estimates begin with such a line.
	 *
	 * @param string $initials "AB", or "AB & CD"
	 * @param bool   $alone    of the lines that estimates begin with, only this one is put on
	 */
	public static function complete_location( array $items, string $town, string $initials, bool $instead = false, bool $alone = false ): array {
		if ( ! self::completes_location() ) {
			return $items;
		}
		$all   = array_values( ZDZ_Doc_Conventions::apply_leading_lines( $items ) );
		$k     = $alone && null === self::location_key( $items ) ? self::location_key( $all ) : null;
		$items = ! $alone ? $all : ( null === $k ? $items : array_merge( array( $all[ $k ] ), array_values( $items ) ) );
		$codes = '' !== trim( $initials ) ? ZDZ_Doc_Conventions::parse_initials( $initials ) : array();
		$k     = self::location_key( $items );
		if ( null !== $k ) {
			$items[ $k ]['sub_description'] = ZDZ_Doc_Conventions::complete_location_line( (string) ( $items[ $k ]['sub_description'] ?? '' ), $town, $codes, $instead );
		}
		return $items;
	}

	/* ------------------------------------------------------------------ who may, and what is needed */

	/** May whoever makes estimates save one without any price, once they said so? */
	public static function sellers_may_zero(): bool {
		return 'sellers' === self::is( self::ZERO_BY );
	}

	/** What is asked before that. */
	public static function zero_question(): string {
		return __( 'No line of this estimate has a price. Save it without prices? You can add them later.', 'zorderz' );
	}

	/** What a priced estimate still needs before it goes to the billing system, in one sentence; '' for nothing. */
	public static function missing( string $email, string $phone ): string {
		$no_phone = 'email_phone' === self::is( self::REQUIRED ) && strlen( (string) preg_replace( '/\D/', '', $phone ) ) < 7;
		if ( '' === $email && $no_phone ) {
			return __( 'This estimate needs a valid email address and a phone number before it is made. Add them and try again.', 'zorderz' );
		}
		if ( '' === $email ) {
			return 'This estimate needs a valid email address to create and deliver the customer document.';
		}
		return $no_phone ? __( 'This estimate needs a phone number before it is made. Add it and try again.', 'zorderz' ) : '';
	}

	/** The line of an estimate nobody has priced yet: { name, text, own: are they the business's own words? }. */
	public static function stub_line(): array {
		$v = self::stub_clean( function_exists( 'get_option' ) ? get_option( self::STUB, array() ) : array() );
		return '' !== $v['name'] ? $v + array( 'own' => true ) : array( 'name' => __( 'To be priced', 'zorderz' ), 'text' => __( 'The lines follow after the visit.', 'zorderz' ), 'own' => false );
	}

	/** @return array{name:string,text:string} */
	public static function stub_clean( $v ): array {
		$out = array();
		foreach ( array( 'name' => 100, 'text' => 300 ) as $k => $max ) {
			$t         = is_array( $v ) && is_scalar( $v[ $k ] ?? null ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $v[ $k ] ) ) ) : '';
			$out[ $k ] = function_exists( 'mb_substr' ) ? mb_substr( $t, 0, $max, 'UTF-8' ) : substr( $t, 0, $max );
		}
		return $out;
	}

	/** When a new estimate may be meant for one the customer has already: { days, places }. */
	public static function same(): array {
		return self::same_clean( function_exists( 'get_option' ) ? get_option( self::SAME, array() ) : array() ) ?? array( 'days' => self::SAME_DAYS, 'places' => array() );
	}

	/** @return array{days:int,places:string[]}|null */
	private static function same_clean( $v ): ?array {
		$days = is_array( $v ) ? ( $v['days'] ?? self::SAME_DAYS ) : null;
		if ( ! is_numeric( $days ) || (int) $days < 0 || (int) $days > 3650 ) {
			return null;
		}
		$words = $v['places'] ?? ( $v['many_places'] ?? array() );
		$words = is_array( $words ) ? $words : (array) preg_split( '/\s*,\s*/', is_scalar( $words ) ? (string) $words : '' );
		$out   = array();
		foreach ( $words as $w ) {
			$w = is_scalar( $w ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $w ) ) ) : '';
			if ( '' !== $w && mb_strlen( $w, 'UTF-8' ) <= 60 && count( $out ) < 30 && ! in_array( $w, $out, true ) ) {
				$out[] = $w;
			}
		}
		return array( 'days' => (int) $days, 'places' => $out );
	}

	/** The business's usual payment terms, for an estimate that has none; '' until it has some, or where they are the Document desk's only. */
	public static function usual_terms(): string {
		return class_exists( 'ZEST_Doc_Renderer' ) ? ZEST_Doc_Renderer::usual_terms() : '';
	}

	/* ------------------------------------------------------------------ the Identity Pack */

	/** One of a pack's keys, checked: { writes: option => value, refused: [ { path, why } ], unconsumed: [] }. */
	public static function from_pack( string $file, string $key, $v ): array {
		$p    = array( 'writes' => array(), 'refused' => array(), 'unconsumed' => array() );
		$path = ( 'rules' === $file ? 'estimates.' : 'estimate.' ) . $key;
		$no   = static function ( string $why ) use ( &$p, $path ): array {
			$p['refused'][] = array( 'path' => $path, 'why' => $why );
			return $p;
		};
		switch ( $key ) {
			case 'sizes_on_paper':
				if ( ! in_array( $v, self::CHOICES['zest_sizes_on_paper'], true ) ) {
					return $no( 'keep, team_only' );
				}
				$p['writes']['zest_sizes_on_paper'] = $v;
				return $p;
			case 'size_names':
				$names = ZEST_Sizes::clean_names( $v );
				if ( ! is_array( $v ) || count( $names ) !== count( $v ) ) {
					return $no( __( 'a list of up to 200 names, each once and with a figure in it', 'zorderz' ) );
				}
				$p['writes'][ ZEST_Sizes::NAMES_OPT ] = $names;
				return $p;
			case 'line_notes_on_paper':
			case 'spoken_dates_as_dates':
				if ( ! is_bool( $v ) ) {
					return $no( __( 'true or false', 'zorderz' ) );
				}
				$o = 'line_notes_on_paper' === $key ? 'zest_line_notes' : self::DATES;
				$p['writes'][ $o ] = self::CHOICES[ $o ][ $v ? 1 : 0 ];
				return $p;
			case 'location_line':
				$l = is_array( $v ) && ! array_diff( array_keys( $v ), array( 'name', 'also', 'complete', 'format', 'note_sep' ) ) ? self::location_clean( $v ) : null;
				if ( null === $l ) {
					return $no( __( 'name, also (a list), complete (true or false), and a format with {locality} and {initials}', 'zorderz' ) );
				}
				$p['writes'][ self::LOCATION ] = $l;
				return $p;
			case 'zero_by':
				if ( ! in_array( $v, self::CHOICES[ self::ZERO_BY ], true ) ) {
					return $no( 'office, sellers' );
				}
				$p['writes'][ self::ZERO_BY ] = $v;
				return $p;
			case 'returning_customer':
				if ( ! in_array( $v, self::CHOICES[ self::COMES ], true ) ) {
					return $no( 'keep, update' );
				}
				$p['writes'][ self::COMES ] = $v;
				return $p;
			case 'required':
				$list = is_array( $v ) ? array_values( array_unique( array_map( 'strval', array_filter( $v, 'is_scalar' ) ) ) ) : array();
				sort( $list );
				if ( array( 'email' ) !== $list && array( 'email', 'phone' ) !== $list ) {
					return $no( '[ email ], [ email, phone ]' );
				}
				$p['writes'][ self::REQUIRED ] = 2 === count( $list ) ? 'email_phone' : 'email';
				return $p;
			case 'stub_line':
				$l = is_array( $v ) && ! array_diff( array_keys( $v ), array( 'name', 'text' ) ) ? self::stub_clean( $v ) : array( 'name' => '' );
				if ( '' === $l['name'] ) {
					return $no( __( 'a name, and a text if you like', 'zorderz' ) );
				}
				$p['writes'][ self::STUB ] = $l;
				return $p;
			case 'same_customer':
				$l = is_array( $v ) && ! array_diff( array_keys( $v ), array( 'days', 'many_places' ) ) ? self::same_clean( $v ) : null;
				if ( null === $l || ( isset( $v['many_places'] ) && ( ! is_array( $v['many_places'] ) || count( $l['places'] ) !== count( $v['many_places'] ) ) ) ) {
					return $no( __( 'days (0 to 3650), and many_places: a list of up to 30 words', 'zorderz' ) );
				}
				$p['writes'][ self::SAME ] = $l;
				return $p;
		}
		$p['unconsumed'][] = $path;
		return $p;
	}

	/* ------------------------------------------------------------------ the screen */

	private static function choice( string $option, string $label, array $words, string $about ): void {
		$is = self::is( $option );
		echo '<tr><th scope="row"><label for="' . esc_attr( $option ) . '">' . esc_html( $label ) . '</label></th><td><select name="' . esc_attr( $option ) . '" id="' . esc_attr( $option ) . '">';
		foreach ( $words as $v => $w ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( $v, $is, false ) . '>' . esc_html( $w ) . '</option>';
		}
		echo '</select><p class="description" style="max-width:700px;">' . esc_html( $about ) . '</p></td></tr>';
	}

	public static function rows(): void {
		self::choice( 'zest_sizes_on_paper', __( 'Sizes on the customer\'s paper', 'zorderz' ),
			array( 'keep' => __( 'As they were written', 'zorderz' ), 'team_only' => __( 'Team only', 'zorderz' ) ),
			__( 'Team only: the size of each line is kept apart. You see it when you check the estimate and it goes on the lead in the CRM, for whoever cuts, orders, and installs; the customer\'s estimate never shows one. Two lines with the same name are then marked Set 1, Set 2. Prices that go by size or area use it.', 'zorderz' ) );
		echo '<tr><th scope="row"><label for="zest-size-names">' . esc_html__( 'Names with a size in them', 'zorderz' ) . '</label></th><td><input type="text" id="zest-size-names" class="large-text" name="' . esc_attr( ZEST_Sizes::NAMES_OPT ) . '" value="' . esc_attr( implode( ', ', ZEST_Sizes::clean_names( get_option( ZEST_Sizes::NAMES_OPT, array() ) ) ) ) . '">'
			. '<p class="description" style="max-width:700px;">' . esc_html__( 'With commas between them, such as: 2x4 lumber, 60x40 cotton. These stay on the customer\'s paper. The names in your catalog are known already.', 'zorderz' ) . '</p></td></tr>';
		self::choice( 'zest_line_notes', __( 'What is said about one line', 'zorderz' ),
			array( 'team' => __( 'Goes to the CRM only', 'zorderz' ), 'paper' => __( 'Is printed under that line too', 'zorderz' ) ),
			__( 'Such as "match existing color". Printed, the customer reads it; what the Ai remarks about its own reading is taken out first.', 'zorderz' ) );
		self::choice( self::DATES, __( 'Days said in words', 'zorderz' ),
			array( 'keep' => __( 'As they were said', 'zorderz' ), 'date' => __( 'Written as the date', 'zorderz' ) ),
			__( '"Tomorrow" or "next Tuesday" in a note becomes the date, so it still means the same day next week.', 'zorderz' ) );
		$l = self::location();
		echo '<tr><th scope="row"><label for="zest-location-name">' . esc_html__( 'The line that says where the job is', 'zorderz' ) . '</label></th><td><input type="text" id="zest-location-name" class="regular-text" maxlength="60" name="' . esc_attr( self::LOCATION ) . '[name]" value="' . esc_attr( $l['name'] ) . '" placeholder="' . esc_attr__( 'none', 'zorderz' ) . '">'
			. '<input type="hidden" name="' . esc_attr( self::LOCATION ) . '[complete]" value="0"><p><label><input type="checkbox" name="' . esc_attr( self::LOCATION ) . '[complete]" value="1"' . checked( $l['complete'], true, false ) . '> ' . esc_html__( 'Fill in the customer\'s town and the initials of whoever sells it, when they were left out', 'zorderz' ) . '</label></p>'
			. '<p class="description" style="max-width:700px;">' . esc_html__( 'An estimate can begin with a line without a price that says where the job is, such as Site: "Springfield". Its name here, or nothing. Whose an estimate is can be read from initials in brackets at its end.', 'zorderz' ) . '</p></td></tr>';
		self::choice( self::ZERO_BY, __( 'Who may save an estimate without prices', 'zorderz' ),
			array( 'office' => __( 'Owners, administrators, and operators', 'zorderz' ), 'sellers' => __( 'Whoever makes estimates, after a question', 'zorderz' ) ),
			__( 'For a visit that has to happen before anyone can name a price.', 'zorderz' ) );
		self::choice( self::REQUIRED, __( 'Needed before a priced estimate is made', 'zorderz' ),
			array( 'email' => __( 'An email address', 'zorderz' ), 'email_phone' => __( 'An email address and a phone number', 'zorderz' ) ),
			__( 'While your billing system is connected.', 'zorderz' ) );
		self::choice( self::COMES, __( 'Bring a returning customer\'s details in the billing system up to date from a new estimate', 'zorderz' ),
			array( 'keep' => __( 'No: their record stays as it is', 'zorderz' ), 'update' => __( 'Yes, before the estimate is made', 'zorderz' ) ),
			__( 'The address on the estimate, when it has a street; a phone number where the record has none; and the name, when the surname is the one on the record or the customer\'s email address spells it so. Never the email address, and never an empty box. Leave it at No if a customer of yours has jobs at many addresses: the newest one would become theirs.', 'zorderz' ) );
		$same = self::same();
		echo '<tr><th scope="row"><label for="zest-same-days">' . esc_html__( 'When a customer has an estimate without prices', 'zorderz' ) . '</label></th><td><label><input type="number" id="zest-same-days" min="0" max="3650" style="width:6em;" name="' . esc_attr( self::SAME ) . '[days]" value="' . esc_attr( (string) $same['days'] ) . '"> ' . esc_html__( 'days back', 'zorderz' ) . '</label>'
			. '<p class="description" style="max-width:700px;">' . esc_html__( 'A new estimate for them then asks first whether it is for that one, so that it gets its prices and there is no second one. 0: never ask.', 'zorderz' ) . '</p>'
			. '<p><input type="text" class="large-text" name="' . esc_attr( self::SAME ) . '[places]" value="' . esc_attr( implode( ', ', $same['places'] ) ) . '" placeholder="' . esc_attr__( 'Property management, Housing association', 'zorderz' ) . '" aria-label="' . esc_attr__( 'Words in the names of customers with many addresses', 'zorderz' ) . '"></p>'
			. '<p class="description" style="max-width:700px;">' . esc_html__( 'Customers with many addresses, by words in their names, with commas between them. For those only an estimate at the same address is asked about.', 'zorderz' ) . '</p></td></tr>';
		$s = self::stub_clean( get_option( self::STUB, array() ) );
		echo '<tr><th scope="row"><label for="zest-stub-name">' . esc_html__( 'An estimate made from a lead, not priced yet', 'zorderz' ) . '</label></th><td><input type="text" id="zest-stub-name" class="regular-text" maxlength="100" name="' . esc_attr( self::STUB ) . '[name]" value="' . esc_attr( $s['name'] ) . '" placeholder="' . esc_attr__( 'To be priced', 'zorderz' ) . '">'
			. '<p><input type="text" class="large-text" maxlength="300" name="' . esc_attr( self::STUB ) . '[text]" value="' . esc_attr( $s['text'] ) . '" placeholder="' . esc_attr__( 'The lines follow after the visit.', 'zorderz' ) . '" aria-label="' . esc_attr__( 'The words under it', 'zorderz' ) . '"></p>'
			. '<p class="description" style="max-width:700px;">' . esc_html__( 'Its one line until somebody prices it: the name, and the words under it. When the lead\'s pipeline belongs to one item of your catalog, that item\'s name stands there instead.', 'zorderz' ) . '</p></td></tr>';
	}
}
