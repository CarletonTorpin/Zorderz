<?php
/**
 * Zorderz — Business Profile: what stands on the business's paper
 *
 *   registrations   identity.registrations [ { label, number, on_paper } ]: the numbers a business has to print (a VAT
 *                   number, a tax number, a licence). Those marked for paper stand under its address on every estimate and
 *                   invoice. None until it lists one.
 *   paper size      locale.paper_size: "letter", "a4", or blank for what the business's country prints on. Everything the
 *                   apps print or draw as a PDF asks size().
 *   tax             tax.rates [ { name, percent, usual } ]: the taxes the business charges, and which of them stand on
 *                   a line whose item names none of its own (at most two: a line carries no more). tax.prices_include:
 *                   its prices have the tax inside. No rates: no app works out any tax. What a line is taxed at, and
 *                   how it is rounded, is the estimate app's (ZEST_Tax).
 *
 * Each has a field on Zorderz → Business Profile ("On your paper") and a key in an Identity Pack:
 *
 *   profile.yml
 *     identity:
 *       registrations:
 *         - { label: "VAT no.", number: "GB000000000", on_paper: true }
 *     locale:
 *       paper_size: a4
 *     tax:
 *       rates:
 *         - { name: "VAT", percent: 20, usual: true }
 *         - { name: "VAT", percent: 5 }
 *       prices_include: true
 *
 * A registration a pack lists under compliance.registrations is taken too when it says on_paper: true.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Business_Profile_Paper {

	/** The countries that print on US Letter; everywhere else prints on A4. */
	const LETTER_COUNTRIES = [ 'US', 'BZ', 'CA', 'CL', 'CO', 'CR', 'GT', 'MX', 'NI', 'PA', 'PH', 'PR', 'SV', 'VE' ];

	/** The most numbers a business lists. */
	const REGISTRATIONS_MAX = 8;

	/** The most taxes a business lists, and the most that can stand on one line. */
	const RATES_MAX = 12;
	const USUAL_MAX = 2;

	/** The profile paths that hold rows of a table, with the columns of each: key => [ label, kind, longest ]. */
	public static function columns( $path ) {
		if ( 'identity.registrations' === $path ) {
			return [
				'label'    => [ __( 'What it is', 'zorderz' ), 'text', 40 ],
				'number'   => [ __( 'Number', 'zorderz' ), 'text', 60 ],
				'on_paper' => [ __( 'on your paper', 'zorderz' ), 'check', 0 ],
			];
		}
		if ( 'tax.rates' === $path ) {
			return [
				'name'    => [ __( 'Tax', 'zorderz' ), 'text', 40 ],
				'percent' => [ __( 'Percent', 'zorderz' ), 'number', 12 ],
				'usual'   => [ __( 'on everything that names no other', 'zorderz' ), 'check', 0 ],
			];
		}
		return [];
	}

	public static function init() {
		add_filter( 'zdz_identity_pack_consumers', [ __CLASS__, 'register' ] );
		add_filter( 'zdz_business_profile_choices', [ __CLASS__, 'choices' ] );
	}

	// ─────────────────────────────────────────────── the business's own numbers

	/**
	 * Registrations as a form or a pack gives them, cleaned: { rows, why }. why is '' when every row is sound, else what the
	 * first unsound one needs; an empty row is left out without a word.
	 *
	 * @return array{rows:array,why:string}
	 */
	public static function check_registrations( $v ) {
		$rows = [];
		$why  = '';
		foreach ( is_array( $v ) ? array_values( $v ) : [] as $r ) {
			$label  = self::one_line( is_array( $r ) ? ( $r['label'] ?? '' ) : '' );
			$number = self::one_line( is_array( $r ) ? ( $r['number'] ?? '' ) : '' );
			if ( '' === $label . $number ) {
				continue;
			}
			if ( '' === $number || self::length( $label ) > 40 || self::length( $number ) > 60 || count( $rows ) >= self::REGISTRATIONS_MAX ) {
				/* translators: %d: how many rows there can be */
				$why = '' !== $why ? $why : sprintf( __( 'Each row needs a number of up to 60 characters, and what it is in up to 40. At most %d rows.', 'zorderz' ), self::REGISTRATIONS_MAX );
				continue;
			}
			$rows[] = [ 'label' => $label, 'number' => $number, 'on_paper' => self::yes( $r['on_paper'] ?? false ) ];
		}
		return [ 'rows' => $rows, 'why' => $why ];
	}

	/** The numbers this business lists: [ { label, number, on_paper } ]; $on_paper: only those that stand on its paper. */
	public static function registrations( $on_paper = false ) {
		$rows = self::check_registrations( ZDZ_Business_Profile::get( 'identity.registrations', [] ) )['rows'];
		return $on_paper ? array_values( array_filter( $rows, static function ( $r ) { return $r['on_paper']; } ) ) : $rows;
	}

	/** One line of paper for each number that stands on it: "VAT no.: GB000000000". A label that says the number already stands alone. */
	public static function registration_lines() {
		$out = [];
		foreach ( self::registrations( true ) as $r ) {
			$out[] = self::numbered( $r['label'], $r['number'] );
		}
		return $out;
	}

	/** "VAT no.: GB000000000" from a label and a number, whichever of the two there is. */
	public static function numbered( $label, $number ) {
		$label = rtrim( trim( (string) $label ), ': ' );
		if ( '' === $label || '' === (string) $number ) {
			return '' === $label ? (string) $number : $label;
		}
		/* translators: 1: what a number is ("VAT no."), 2: the number */
		return false !== strpos( $label, (string) $number ) ? $label : sprintf( __( '%1$s: %2$s', 'zorderz' ), $label, $number );
	}

	// ─────────────────────────────────────────────── tax

	/**
	 * Taxes as a form or a pack gives them, cleaned: { rows, why }. A percent is above 0, at most 100, with up to three
	 * decimals. why is '' when every row is sound; an empty row is left out without a word.
	 *
	 * @param bool $typed The percents were typed by a person, in the business's own way of writing numbers.
	 * @return array{rows:array,why:string}
	 */
	public static function check_rates( $v, $typed = false ) {
		$rows = [];
		$bad  = static function ( $why ) { return [ 'rows' => [], 'why' => $why ]; };
		if ( ! is_array( $v ) ) {
			return $bad( '' === $v || null === $v ? '' : __( 'A list of { name, percent, usual }.', 'zorderz' ) );
		}
		foreach ( array_values( $v ) as $r ) {
			$name = self::one_line( is_array( $r ) ? ( $r['name'] ?? '' ) : '' );
			$pct  = is_array( $r ) && is_scalar( $r['percent'] ?? null ) && ! is_bool( $r['percent'] ) ? trim( rtrim( trim( (string) $r['percent'] ), '%' ) ) : '';
			if ( '' === $name . $pct ) {
				continue;
			}
			$n = $typed && '' !== $pct ? ZDZ_Business_Profile::read_number( $pct, 3, false ) : $pct;
			if ( '' === $name || self::length( $name ) > 40 || ! is_string( $n ) || 1 !== preg_match( '/^\d{1,3}(?:\.\d{1,3})?\z/', $n ) || (float) $n <= 0 || (float) $n > 100 ) {
				return $bad( __( 'Each tax needs a name of up to 40 characters and a percent above 0 and up to 100, with at most three decimals.', 'zorderz' ) . ( $typed ? ZDZ_Business_Profile::type_it_like( false ) : '' ) );
			}
			foreach ( $rows as $other ) {
				if ( self::lower( $other['name'] ) === self::lower( $name ) && $other['percent'] === (float) $n ) {
					/* translators: 1: the name of a tax, 2: its percent */
					return $bad( sprintf( __( '%1$s at %2$s%% is there twice.', 'zorderz' ), $name, ZDZ_Business_Profile::typed_number( self::percent( (float) $n ) ) ) );
				}
			}
			$rows[] = [ 'name' => $name, 'percent' => (float) $n, 'usual' => self::yes( $r['usual'] ?? false ) ];
		}
		if ( count( $rows ) > self::RATES_MAX ) {
			/* translators: %d: how many rows there can be */
			return $bad( sprintf( __( 'At most %d taxes.', 'zorderz' ), self::RATES_MAX ) );
		}
		if ( count( array_filter( array_column( $rows, 'usual' ) ) ) > self::USUAL_MAX ) {
			return $bad( __( 'At most two taxes can stand on everything: a line carries no more than two.', 'zorderz' ) );
		}
		return [ 'rows' => $rows, 'why' => '' ];
	}

	/** The business's taxes: [ { name, percent (float), usual } ]. A list that is not sound as a whole counts as none: never half a tax. */
	public static function rates() {
		return self::check_rates( ZDZ_Business_Profile::get( 'tax.rates', [] ) )['rows'];
	}

	/** Do this business's prices have the tax inside? Never without a tax. */
	public static function prices_include() {
		return self::yes( ZDZ_Business_Profile::get( 'tax.prices_include', '' ) ) && (bool) self::rates();
	}

	/** "19", "8.875": a percent as plain text, without zeros at its end. Pure. */
	public static function percent( $n ) {
		$s = rtrim( rtrim( number_format( (float) $n, 3, '.', '' ), '0' ), '.' );
		return '' === $s ? '0' : $s;
	}

	// ─────────────────────────────────────────────── the paper

	/** 'letter' or 'a4': the business's choice, else what its country prints on. */
	public static function size() {
		$own = strtolower( trim( (string) ZDZ_Business_Profile::get( 'locale.paper_size', '' ) ) );
		return in_array( $own, [ 'letter', 'a4' ], true ) ? $own : self::size_for( ZDZ_Business_Profile::country() );
	}

	/** What a country prints on; US Letter without a country. Pure. */
	public static function size_for( $country ) {
		$c = strtoupper( trim( (string) $country ) );
		return '' === $c || in_array( $c, self::LETTER_COUNTRIES, true ) ? 'letter' : 'a4';
	}

	// ─────────────────────────────────────────────── the Business Profile's screen

	/** The group "On your paper" of the Business Profile's form. */
	public static function group() {
		return [
			'label'  => __( 'On your paper', 'zorderz' ),
			'intro'  => __( 'What stands on every estimate and invoice, and the paper they are printed on.', 'zorderz' ),
			'fields' => [
				'identity.registrations' => [ __( 'Your registration numbers', 'zorderz' ), 'rows', __( 'A VAT number, a tax number, or a license your paper has to carry. Those ticked stand under your address on every estimate and invoice. Empty a row to remove it.', 'zorderz' ) ],
				'documents.payment_methods' => [ __( 'Ways to pay', 'zorderz' ), 'list', __( 'One per line, such as Check, Cash, or Card. Named at the top of every printed estimate and invoice. Leave it empty and the list on the Settings page of Estimates counts, where there is one.', 'zorderz' ) ],
				'locale.paper_size'      => [ __( 'Paper size', 'zorderz' ), 'select', __( 'For everything the apps print or draw as a PDF: estimates, invoices, agreements, cut sheets, and scans.', 'zorderz' ) ],
				'tax.rates'              => [ __( 'Taxes you charge', 'zorderz' ), 'rows', __( 'A name and a percent, such as VAT 19 and VAT 7. The ticked ones (at most two) are on every line whose catalog item names no other. An item can name its own, or none: in the catalog, under its other facts, "tax" with "VAT 7" or "none". Without a tax here nothing is worked out, and estimates and invoices are as they were. One that is made keeps the tax it was made with. Ask whoever does your taxes which ones you need.', 'zorderz' ) ],
				'tax.prices_include'     => [ __( 'Your prices are', 'zorderz' ), 'select', __( 'With the tax inside, the total is what the lines add up to, and the paper says how much of it is tax. A connected billing system adds the tax itself: with it, prices are without tax.', 'zorderz' ) ],
			],
		];
	}

	public static function choices( $choices ) {
		$choices = is_array( $choices ) ? $choices : [];
		$sizes   = [ 'letter' => __( 'US Letter', 'zorderz' ), 'a4' => __( 'A4', 'zorderz' ) ];
		/* translators: %s: the value the country gives. */
		$choices['locale.paper_size'] = [ '' => sprintf( __( 'Follow the country (%s)', 'zorderz' ), $sizes[ self::size_for( ZDZ_Business_Profile::country() ) ] ) ] + $sizes;
		$choices['tax.prices_include'] = [ '' => __( 'without tax: it is added at the end', 'zorderz' ), 'yes' => __( 'with the tax inside', 'zorderz' ) ];
		return $choices;
	}

	/** What the form sent for a path of rows: { rows, why } (see check_registrations()). */
	public static function read( $path, $raw ) {
		if ( 'tax.rates' === $path ) {
			return self::check_rates( $raw, true );
		}
		return 'identity.registrations' === $path ? self::check_registrations( $raw ) : [ 'rows' => [], 'why' => '' ];
	}

	/**
	 * The rows there are, with two empty ones under them. Each box says what it is for by itself (its placeholder, or the words
	 * beside a tick), so a row reads the same on a phone, where it breaks. $name: the field's own name in the form; $id: the
	 * first box's, for the label of the whole.
	 */
	public static function render_rows( $path, $name, $rows, $id = '' ) {
		$rows = is_array( $rows ) ? array_values( $rows ) : [];
		for ( $i = 0; $i < count( $rows ) + 2; $i++ ) {
			echo '<div class="zdz-bp-row" style="display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;margin:0 0 10px">';
			foreach ( self::columns( $path ) as $key => $c ) {
				$field = $name . '[' . $i . '][' . $key . ']';
				$value = $rows[ $i ][ $key ] ?? '';
				if ( 'check' === $c[1] ) {
					echo '<label><input type="checkbox" name="' . esc_attr( $field ) . '" value="1"' . ( self::yes( $value ) ? ' checked' : '' ) . '> ' . esc_html( $c[0] ) . '</label>';
					continue;
				}
				$number = 'number' === $c[1];
				$value  = $number && is_numeric( $value ) ? ZDZ_Business_Profile::typed_number( self::percent( (float) $value ) ) : $value;
				/* translators: 1: the number of a row, 2: what a box of it is for */
				$say    = sprintf( __( 'Row %1$d: %2$s', 'zorderz' ), $i + 1, $c[0] );
				echo '<input type="text"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' name="' . esc_attr( $field ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" maxlength="' . esc_attr( (string) $c[2] ) . '" placeholder="' . esc_attr( $c[0] ) . '" aria-label="' . esc_attr( $say ) . '"'
					. ( $number ? ' inputmode="decimal"' : '' ) . ' style="' . ( $number ? 'flex:0 0 6em;width:6em' : 'flex:1 1 9em;max-width:16em' ) . '">';
				$id = '';
			}
			echo '</div>';
		}
	}

	// ─────────────────────────────────────────────── an Identity Pack

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : [];
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['profile-paper'] = ZDZ_Identity_Pack::option_consumer( __( 'On your paper', 'zorderz' ), 'profile', [ 'identity.registrations', 'compliance.registrations' ], [ __CLASS__, 'plan' ] );
			$consumers['profile-tax']   = ZDZ_Identity_Pack::option_consumer( __( 'Taxes you charge', 'zorderz' ), 'profile', [ 'tax.rates', 'tax.prices_include' ], [ __CLASS__, 'plan_tax' ] );
		}
		return $consumers;
	}

	/** profile.yml: the registration numbers. (locale.paper_size is an ordinary value of the profile.) */
	public static function plan( array $data ) {
		$plan = ZDZ_Identity_Pack::plan();
		$own  = 'identity.registrations';
		$path = array_key_exists( $own, $data ) ? $own : 'compliance.registrations';
		$list = is_array( $data[ $path ] ?? null ) ? $data[ $path ] : [];
		if ( $own !== $path ) {   // a pack's fuller list: only what it marks for paper
			$list = array_filter( $list, static function ( $r ) { return is_array( $r ) && self::yes( $r['on_paper'] ?? false ); } );
			if ( ! $list ) {
				return $plan;
			}
		}
		$got = self::check_registrations( $list );
		if ( '' !== $got['why'] || ! $got['rows'] ) {
			$plan['refused'][] = [ 'path' => $path, 'why' => '' !== $got['why'] ? $got['why'] : __( 'A list of { label, number, on_paper }.', 'zorderz' ) ];
			return $plan;
		}
		self::plan_group( $plan, $path, 'identity', 'registrations', $got['rows'] );
		return $plan;
	}

	/** profile.yml: the taxes, and whether the prices have them inside. Both or neither: one that cannot be read refuses the other too. */
	public static function plan_tax( array $data ) {
		$plan = ZDZ_Identity_Pack::plan();
		$set  = [];
		if ( array_key_exists( 'tax.rates', $data ) ) {
			$got = self::check_rates( $data['tax.rates'] );
			if ( '' !== $got['why'] ) {
				$plan['refused'][] = [ 'path' => 'tax.rates', 'why' => $got['why'] ];
			}
			$set['rates'] = $got['rows'];
		}
		if ( array_key_exists( 'tax.prices_include', $data ) ) {
			$why = ZDZ_Business_Profile::refusal( 'tax.prices_include', $data['tax.prices_include'] );
			if ( '' !== $why ) {
				$plan['refused'][] = [ 'path' => 'tax.prices_include', 'why' => $why ];
			}
			$set['prices_include'] = self::yes( $data['tax.prices_include'] ) ? 'yes' : '';
		}
		if ( ! $plan['refused'] && $set ) {
			self::plan_group( $plan, 'tax.' . implode( ', tax.', array_keys( $set ) ), 'tax', null, $set );
		}
		return $plan;
	}

	/** One value of a group of the profile ($key null: several, by their keys), written beside the group's others. */
	private static function plan_group( array &$plan, $path, $group, $key, $value ) {
		$now = get_option( ZDZ_Business_Profile::OPTION, [] );
		$all = is_array( $now ) && is_array( $now[ $group ] ?? null ) ? $now[ $group ] : [];
		if ( null === $key ) {
			$to = array_merge( $all, $value );
			if ( $to != $all ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 19 and 19.0 are the same percent
				$plan['writes'][]  = [ 'option' => ZDZ_Business_Profile::OPTION, 'key' => $group, 'value' => $to ];
				$plan['changes'][] = [ 'path' => $path, 'from' => ZDZ_Identity_Pack::show( $all ), 'to' => ZDZ_Identity_Pack::show( $to ) ];
			}
			return;
		}
		if ( ( $all[ $key ] ?? null ) === $value ) {
			return;
		}
		$plan['writes'][]  = [ 'option' => ZDZ_Business_Profile::OPTION, 'key' => $group, 'value' => array_merge( $all, [ $key => $value ] ) ];
		$plan['changes'][] = [ 'path' => $path, 'from' => ZDZ_Identity_Pack::show( $all[ $key ] ?? '' ), 'to' => ZDZ_Identity_Pack::show( $value ) ];
	}

	// ─────────────────────────────────────────────── small things

	private static function one_line( $v ) {
		$v = is_scalar( $v ) && ! is_bool( $v ) ? (string) $v : '';
		return trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', $v ) );
	}

	private static function lower( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $s, 'UTF-8' ) : strtolower( (string) $s );
	}

	private static function length( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $s ) : strlen( (string) $s );
	}

	/** Is this a tick: true, "1", "yes", "on"? */
	private static function yes( $v ) {
		return is_bool( $v ) ? $v : in_array( strtolower( trim( is_scalar( $v ) ? (string) $v : '' ) ), [ '1', 'yes', 'true', 'on' ], true );
	}
}

ZDZ_Business_Profile_Paper::init();
