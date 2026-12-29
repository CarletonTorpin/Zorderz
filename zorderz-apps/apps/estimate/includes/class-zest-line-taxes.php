<?php
/**
 * ZEST_Line_Taxes - a tax stays on its line when a document of the billing system is changed here.
 *
 * The billing system takes the lines of a change as the whole document, so a line that comes without its tax has none from
 * then on. Lines that were edited one by one bring their own (ZEST_Line_Edits). Lines that were worked out anew, by a change
 * said in words or by a reading that is put on an estimate, do not: carry() finds the line each of them was by what it says,
 * the strictest first, and uses every line there once:
 *
 *   name, words, price, and quantity
 *   name, words, and price
 *   name and words
 *   name, price, and quantity
 *   name and price
 *   the name alone
 *   what is left on both sides is new or reworded: the only one at its price and quantity, the one in its place at its
 *   price, then in their order when there are as many. That is a guess, and is said
 *
 * When some of the lines that read alike are gone and their taxes were not the same, nobody can tell whose the one that is
 * left was: it goes without, and that is said. So is a change of more than one line where only some have a tax, unless each
 * changed line has a name of its own.
 *
 * What has to be said (said()): 'check' a line is new or reworded; 'unsure' which line had which tax was guessed, or could
 * not be; 'gone' the document had a tax, and no line has one now. The person who saved hears it on the screen, and the
 * administrators get a notice (tell()) when a line went without a tax, or may have another's: a number, never a customer.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-same-lines.php';

final class ZEST_Line_Taxes {

	/** What the billing system keeps of a tax on a line. */
	const FIELDS = array( 'taxName1', 'taxAmount1', 'taxNumber1', 'taxName2', 'taxAmount2', 'taxNumber2', 'compounded_tax' );

	const ALERT = 'estimate_tax_check';

	public static function init(): void {
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
	}

	public static function alert_type( $router ): void {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::ALERT, array(
				'label'            => __( 'A tax to check on an estimate', 'zorderz' ),
				'description'      => __( 'An estimate or invoice with a tax in the billing system was changed, and a line has none now, or may have another line\'s. Goes to administrators.', 'zorderz' ),
				'default_channels' => array( 'in_app' ),
				'source_plugin'    => 'estimate-creator',
				'category'         => 'system',
			) );
		}
	}

	/* ------------------------------------------------------------------ one line */

	/** The tax on a line of the billing system's, [] for none. */
	private static function of( array $l ): array {
		$t = array_filter( array_intersect_key( $l, array_flip( self::FIELDS ) ), static function ( $v ) { return is_scalar( $v ) && '' !== (string) $v; } );
		foreach ( array( 1, 2 ) as $k ) {
			if ( '' !== trim( (string) ( $t[ 'taxName' . $k ] ?? '' ) ) || ( is_numeric( $t[ 'taxAmount' . $k ] ?? null ) && 0.0 !== (float) $t[ 'taxAmount' . $k ] ) ) {
				return $t;
			}
		}
		return array();
	}

	/** Two lines carry the same tax when these are the same. */
	private static function sign( array $l ): string {
		$out = array();
		foreach ( self::of( $l ) as $k => $v ) {
			$out[ $k ] = is_numeric( $v ) ? (string) (float) $v : trim( (string) $v );
		}
		ksort( $out );
		return (string) wp_json_encode( $out );
	}

	private static function price( array $l ): float {
		$p = is_array( $l['unit_cost'] ?? null ) ? ( $l['unit_cost']['amount'] ?? 0 ) : ( $l['unit_cost'] ?? 0 );
		return is_numeric( $p ) ? (float) $p : 0.0;
	}

	/** Does any of these lines carry a tax? */
	public static function any( array $lines ): bool {
		foreach ( $lines as $l ) {
			if ( is_array( $l ) && self::of( $l ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is there a line with a price and without a tax at one of these places? */
	private static function bare( array $lines, array $at ): bool {
		foreach ( $at as $i ) {
			if ( is_array( $lines[ $i ] ?? null ) && 0.0 !== self::price( $lines[ $i ] ) && ! self::of( $lines[ $i ] ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ all of them */

	/**
	 * $lines (about to be written, in the billing system's shape), each with the tax its line has in the document ($there), and
	 * with the other fields the app never shows. A line that was one there has that one's tax and no other: also none, when it
	 * was taken off there. Only one that was none there keeps what it brings.
	 *
	 * @param bool $own These lines bring their own taxes, as far as the document had any: nothing is looked for, and nothing
	 *                  put on them but what belongs to the very same tax (its number).
	 * @return array{0:array,1:string,2:int[],3:int[]} the lines; what has to be said ('' | 'check' | 'unsure'); the places of
	 *   the lines that are new or reworded, or that nobody can tell apart; and of these the ones that were no line there, or one
	 *   without a price and a tax: a business that lists its taxes says what they carry (ZEST_Tax::wire_new())
	 */
	public static function carry( array $lines, array $there, bool $own = false ): array {
		$there = array_values( array_filter( $there, 'is_array' ) );
		$was   = array_map( array( 'ZEST_Same_Lines', 'facts' ), $there );
		$now   = array_map( array( 'ZEST_Same_Lines', 'facts' ), $lines );
		$sign  = array_map( array( __CLASS__, 'sign' ), $there );
		$costs = static function ( array $f ): bool { return 0.0 !== (float) $f['price']; };
		$names = array( array_count_values( array_column( $was, 'name' ) ), array_count_values( array_column( $now, 'name' ) ) );
		$only  = static function ( string $n ) use ( $names ): bool { return '' !== $n && 1 === ( $names[0][ $n ] ?? 0 ) && 1 === ( $names[1][ $n ] ?? 0 ); };

		$pair    = array();   // line here => line there
		$lost    = array();   // lines here of which nobody can tell which one they were
		$changed = 0;         // how many lines with a price say something else than they did
		$sure    = 0;         // of them, those with a name that only one line has, before and after
		foreach ( ZEST_Same_Lines::STEPS as $step => $by ) {
			$like = array();
			foreach ( array( 'was' => $was, 'now' => $now ) as $side => $all ) {
				foreach ( $all as $k => $f ) {
					if ( ( 'was' === $side ? in_array( $k, $pair, true ) : isset( $pair[ $k ] ) || isset( $lost[ $k ] ) ) || ( array( 'name' ) === $by && '' === $f['name'] ) ) {
						continue;
					}
					$like[ implode( "\n", array_intersect_key( $f, array_flip( $by ) ) ) ][ $side ][] = $k;
				}
			}
			foreach ( $like as $g ) {
				$old = $g['was'] ?? array();
				$new = $g['now'] ?? array();
				if ( $new && count( $old ) > count( $new ) && count( array_unique( array_intersect_key( $sign, array_flip( $old ) ) ) ) > 1 ) {
					$lost += array_flip( $new );
					continue;
				}
				foreach ( $new as $x => $i ) {
					if ( isset( $old[ $x ] ) ) {
						$pair[ $i ] = $old[ $x ];
						$n          = 0 === $step || ! $costs( $now[ $i ] ) ? 0 : ( array( 'name' ) === $by ? 2 : 1 );   // nothing but the name: one that went and one that came, perhaps
						$changed   += $n;
						$sure      += array( 'name' ) !== $by && $only( $now[ $i ]['name'] ) ? $n : 0;
					}
				}
			}
		}

		$new  = array_values( array_diff( array_keys( $lines ), array_keys( $pair ), array_keys( $lost ) ) );
		$left = array_values( array_diff( array_keys( $there ), $pair ) );
		$gone = count( array_filter( array_intersect_key( $was, array_flip( $left ) ), $costs ) );
		$came = count( array_filter( array_intersect_key( $now, array_flip( $new ) + $lost ), $costs ) );
		$pair = $pair + self::guessed( array_intersect_key( $now, array_flip( $new ) ), array_intersect_key( $was, array_flip( $left ) ), ! $lost, count( $lines ) === count( $there ) );

		$keep = array_flip( ZEST_FreshBooks::LINE_KEEP );
		$none = array_diff( array_merge( $new, array_keys( $lost ) ), array_keys( $pair ) );
		foreach ( $pair as $i => $k ) {
			$first = $costs( $now[ $i ] ) && ! $costs( $was[ $k ] ) && ! self::of( $there[ $k ] );   // it has a price for the first time
			if ( $first ) {
				$none[] = $i;
			} elseif ( ! $own ) {
				$lines[ $i ] = array_diff_key( $lines[ $i ], array_flip( self::FIELDS ) );
			}
			$has = array_filter( array_intersect_key( $there[ $k ], $keep ), static function ( $v ) { return null !== $v && '' !== $v; } );
			if ( $own && self::names( $lines[ $i ] ) !== self::names( $there[ $k ] ) ) {
				$has = array_diff_key( $has, array_flip( self::FIELDS ) );
			}
			$lines[ $i ] = $has + $lines[ $i ];
		}
		if ( $own || ! self::any( $there ) ) {
			return array( $lines, '', $new, array_values( $none ) );
		}
		$changed -= 0 === $gone + $came ? $sure : 0;   // with one gone or new, a line can have been given another's name
		$counts   = array_filter( $was, $costs ) + array_flip( array_intersect_key( $pair, array_filter( $now, $costs ) ) );   // a line without a price counts once it has got one
		$mixed    = $changed > 0 && $changed + $gone > 1 && count( array_unique( array_intersect_key( $sign, $counts ) ) ) > 1;
		$how      = $mixed || self::bare( $lines, array_keys( $lost ) ) ? 'unsure' : ( array_filter( array_intersect_key( $now, array_flip( $new ) ), $costs ) ? 'check' : '' );
		return array( $lines, $how, array_values( array_unique( array_merge( $new, array_keys( $lost ) ) ) ), array_values( $none ) );
	}

	/**
	 * Which of the lines that are left there ($was) the new or reworded ones ($now) may have been: [ here => there ].
	 *
	 * @param bool $all  Is every other line known? Else only a price says something.
	 * @param bool $many Has the document as many lines as before?
	 */
	private static function guessed( array $now, array $was, bool $all, bool $many ): array {
		$pair = array();
		$cost = static function ( array $f ): string { return $f['price'] . '|' . $f['qty']; };
		$here = array_count_values( array_map( $cost, $now ) );
		$held = array_count_values( array_map( $cost, $was ) );
		foreach ( $now as $i => $f ) {   // the only one of its price and quantity, on both sides
			$c = $cost( $f );
			if ( 0.0 !== (float) $f['price'] && 1 === $here[ $c ] && 1 === ( $held[ $c ] ?? 0 ) ) {
				$pair[ $i ] = array_search( $c, array_map( $cost, $was ), true );
			}
		}
		if ( ! $all ) {
			return $pair;
		}
		foreach ( $many ? array_diff_key( $now, $pair ) : array() as $i => $f ) {   // the one in its place, at its price
			if ( isset( $was[ $i ] ) && ! in_array( $i, $pair, true ) && $was[ $i ]['price'] === $f['price'] ) {
				$pair[ $i ] = $i;
			}
		}
		$rest = array_keys( array_diff_key( $now, $pair ) );
		$left = array_values( array_diff( array_keys( $was ), $pair ) );
		foreach ( count( $rest ) === count( $left ) ? $rest : array() as $n => $i ) {   // in their order
			$pair[ $i ] = $left[ $n ];
		}
		return $pair;
	}

	/** A line's taxes by name and percent alone. */
	private static function names( array $l ): string {
		return self::sign( array_diff_key( $l, array( 'taxNumber1' => 1, 'taxNumber2' => 1, 'compounded_tax' => 1 ) ) );
	}

	/** carry()'s word once the lines are as they will be written: 'gone' when the document had a tax and none of them has one. */
	public static function after( string $how, array $there, array $lines ): string {
		return '' !== $how && self::any( $there ) && ! self::any( $lines ) ? 'gone' : $how;
	}

	/** For lines that brought their own taxes ("Edit lines"): 'new' when the document carries a tax and a line at $new has a price and none; else ''. */
	public static function added( array $lines, array $new ): string {
		return self::any( $lines ) && self::bare( $lines, $new ) ? 'new' : '';
	}

	/* ------------------------------------------------------------------ what is said */

	/** What the person who changed estimate $number reads; '' when there is nothing to say. */
	public static function said( string $how, string $number ): string {
		switch ( $how ) {
			case 'check':
				/* translators: %s: estimate number */
				return sprintf( __( 'Estimate #%s is changed. A line of it is new or reworded: check the tax on that line in the billing system before it is sent.', 'zorderz' ), $number );
			case 'unsure':
				/* translators: %s: estimate number */
				return sprintf( __( 'Estimate #%s is changed. Its lines had different taxes in the billing system: check there that each line has the right one before it is sent.', 'zorderz' ), $number );
			case 'gone':
				/* translators: %s: estimate number */
				return sprintf( __( 'Estimate #%s is changed. It had a tax in the billing system, and no line has one now: check it there before it is sent.', 'zorderz' ), $number );
			case 'none':
				/* translators: %s: estimate number */
				return sprintf( __( 'Estimate #%s is changed. It has no tax in the billing system, so a new or reworded line has none either: check it there before it is sent.', 'zorderz' ), $number );
		}
		return '';
	}

	/** The administrators' notice, once a change is saved: whoever made it has read said() already. $lines, $new: carry()'s, as they were written. */
	public static function tell( string $kind, string $number, string $how, array $lines, array $new ): void {
		if ( ! in_array( $how, array( 'new', 'unsure', 'gone' ), true ) && ! ( 'check' === $how && self::bare( $lines, $new ) ) ) {
			return;
		}
		/* translators: %s: a document's number */
		$what = 'invoice' === $kind ? sprintf( __( 'Invoice #%s was changed.', 'zorderz' ), $number ) : sprintf( __( 'Estimate #%s was changed.', 'zorderz' ), $number );
		$say  = 'unsure' === $how ? __( 'Not all of its lines had the same tax, and lines were changed. Is each tax on the right line?', 'zorderz' )
			: ( 'gone' === $how ? __( 'It had a tax, and no line has one now. Is that right?', 'zorderz' ) : __( 'It has a tax, and a new or changed line has none. Is that right?', 'zorderz' ) );
		error_log( 'Zorderz Estimates: ' . $kind . ' ' . $number . ' was changed; its taxes want a look (' . $how . ').' );
		if ( ! class_exists( 'ZDZ_Alert_Router' ) || ! function_exists( 'get_users' ) ) {
			return;
		}
		$by  = (int) get_current_user_id();
		$ids = array_merge(
			(array) get_users( array( 'role__in' => array( 'administrator', 'zdz_owner', 'zdz_admin' ), 'fields' => 'ID', 'number' => 100 ) ),
			(array) get_users( array( 'capability' => 'manage_options', 'fields' => 'ID', 'number' => 100 ) )
		);
		foreach ( array_diff( array_unique( array_map( 'intval', $ids ) ), array( $by ) ) as $id ) {
			if ( ! ZEST_Access::is_admin_tier( $id ) || ZEST_Access::is_kiosk( $id ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $id ) ) ) {
				continue;
			}
			try {
				ZDZ_Alert_Router::send( self::ALERT, $id, __( 'A tax to check', 'zorderz' ), $what . ' ' . $say, array( 'plugin' => 'estimate-creator', 'sender_id' => 0, 'url' => '' ) );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Estimates: a notice about a tax failed (' . get_class( $e ) . ').' );
			}
		}
	}
}
