<?php
/**
 * ZEST_Tax - the tax on an estimate and an invoice.
 *
 * What a business charges is its own: Business Profile, "Taxes you charge" (ZDZ_Business_Profile_Paper::rates(), an Identity
 * Pack's profile.yml `tax`). Without one nothing here does anything: no line is marked, no figure changes.
 *
 * WHICH TAX A LINE CARRIES (stamp()), decided once, when its document is saved:
 *   - the taxes the line's catalog item names in its fact `tax`: "VAT 7", "VAT 7%", "7", the name alone where one percent
 *     goes by it, two of them with a comma, or "none". The item is found by the line's name alone, never by its notes.
 *   - else the business's usual ones (at most two).
 *   - a line that takes money off (a discount, a credit) carries what the largest part of the document carries.
 *   - none: a line at no price; a line that charges a deposit, or takes off money already paid; and every line of a
 *     document on which somebody typed the tax itself as a line ("Sales tax", 45.00): that one stands, and none is added.
 *
 * A saved line keeps its taxes beside its price: `tax` [ [ name, percent ] ], and `tax_in` true where the price has them
 * inside. So a change of the list moves no document that is made; one whose lines are changed takes the list of that day.
 * An invoice made from an estimate has the estimate's.
 *
 * WHAT IT COMES TO (rows()) is ZEST_Payment_Plan::tax_rows(): added up for each tax, rounded once. It is what the billing
 * system works out for the same lines, so both papers say the same.
 *
 * A tax figure that came with a document from another program (an import) stays as it is: nothing is worked out over it.
 *
 * A BILLING SYSTEM adds the tax itself to prices without it, so prices with the tax inside cannot go there: blocked() says
 * so, and nothing is sent.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-same-lines.php';

final class ZEST_Tax {

	/** @var callable|null tests: is a billing system connected? */
	public static $connected = null;

	/** @var array|null the business's taxes, once a request */
	private static $rates = null;
	/** @var array<string,array|null> a line's name => what its item says */
	private static $said = array();

	public static function init(): void {
		add_filter( 'zdz_prices_include_refusal', array( __CLASS__, 'refuse_inside' ) );
		add_filter( 'zest_parse_result', array( __CLASS__, 'preview' ), 20 );
	}

	/** Read the business's list again (it was changed, or a test did). */
	public static function flush(): void {
		self::$rates = null;
		self::$said  = array();
	}

	/** The business's taxes: [ { name, percent, usual } ]. */
	public static function rates(): array {
		if ( null === self::$rates ) {
			self::$rates = class_exists( 'ZDZ_Business_Profile_Paper' ) ? ZDZ_Business_Profile_Paper::rates() : array();
		}
		return self::$rates;
	}

	/** Does this business charge a tax? */
	public static function on(): bool {
		return array() !== self::rates();
	}

	/** Are its prices with the tax inside? */
	public static function inside(): bool {
		return self::on() && ZDZ_Business_Profile_Paper::prices_include();
	}

	/* ------------------------------------------------------------------ a billing system */

	private static function billing(): bool {
		return null !== self::$connected ? (bool) call_user_func( self::$connected ) : class_exists( 'ZEST_FreshBooks' ) && ZEST_FreshBooks::is_configured();
	}

	/** Why nothing can go to the billing system: '' when it can. */
	public static function blocked(): string {
		return self::inside() && self::billing() ? self::why_not() : '';
	}

	private static function why_not(): string {
		return __( 'Your prices have the tax inside, and the billing system adds the tax itself. An administrator can change that in the Business Profile, under "On your paper".', 'zorderz' );
	}

	/** zdz_prices_include_refusal: with a billing system the prices cannot be with the tax inside. */
	public static function refuse_inside( $why ) {
		return self::billing() ? __( 'A billing system is connected. It adds the tax itself, so prices stay without tax.', 'zorderz' ) : $why;
	}

	/* ------------------------------------------------------------------ which tax a line carries */

	/** A tax as text, for finding it: "vat 7". */
	private static function word( $s ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( '%', ' ', is_scalar( $s ) ? (string) $s : '' ) ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** The place in the list of the one tax these words name; null when they name none, or more than one. */
	private static function find( string $words ): ?int {
		$w    = self::word( $words );
		$num  = str_replace( ',', '.', $w );
		$hits = array( array(), array(), array() );
		foreach ( self::rates() as $i => $r ) {
			$n = self::word( $r['name'] );
			$p = ZDZ_Business_Profile_Paper::percent( $r['percent'] );
			if ( $num === str_replace( ',', '.', $n ) . ' ' . $p ) {
				$hits[0][] = $i;
			} elseif ( $w === $n ) {
				$hits[1][] = $i;
			} elseif ( is_numeric( $num ) && (float) $num === (float) $p ) {
				$hits[2][] = $i;
			}
		}
		foreach ( $hits as $h ) {
			if ( $h ) {
				return 1 === count( $h ) ? $h[0] : null;
			}
		}
		return null;
	}

	/**
	 * What an item's fact `tax` says: the places in the list of at most two taxes, [] for "none"; null when it says nothing,
	 * or names a tax the list does not have (unknown() names those items).
	 */
	public static function named( $v ): ?array {
		if ( null === $v || '' === $v || array() === $v || true === $v ) {
			return null;
		}
		if ( false === $v || ( is_scalar( $v ) && in_array( self::word( $v ), array( 'none', 'no', '0', self::word( __( 'none', 'zorderz' ) ) ), true ) ) ) {
			return array();
		}
		if ( is_scalar( $v ) ) {
			$one = self::find( (string) $v );
			$v   = null !== $one ? array( (string) $v ) : (array) preg_split( '/\s*[,;+&]\s*/', (string) $v, -1, PREG_SPLIT_NO_EMPTY );
		}
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $w ) {
			$i = is_scalar( $w ) ? self::find( (string) $w ) : null;
			if ( null === $i ) {
				return null;
			}
			$out[ $i ] = $i;
		}
		return $out && count( $out ) <= 2 ? array_values( $out ) : null;
	}

	/** What the catalog item this line names says: as named(); null too without an item. */
	private static function of_item( string $name ): ?array {
		if ( ! array_key_exists( $name, self::$said ) ) {
			$item                = '' !== trim( $name ) && class_exists( 'ZDZ_Item_Engine' ) ? ZDZ_Item_Engine::match( $name ) : null;
			self::$said[ $name ] = is_array( $item ) ? self::named( $item['attributes']['tax'] ?? null ) : null;
		}
		return self::$said[ $name ];
	}

	/** The items whose fact `tax` names no tax of the list: their names. They carry the usual ones until that is put right. */
	public static function unknown(): array {
		$out = array();
		foreach ( self::on() && class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : array() as $item ) {
			$v = $item['attributes']['tax'] ?? null;
			if ( null !== $v && '' !== $v && array() !== $v && true !== $v && null === self::named( $v ) ) {
				$out[] = (string) $item['display_name'];
			}
		}
		return $out;
	}

	/** Is this a line on which somebody typed a tax itself: "Sales tax", "VAT 19%", or one named like a tax of the list? */
	private static function typed_tax( string $name ): bool {
		$n = trim( (string) preg_replace( '/[\s\d.,%()@:\-]+/u', ' ', self::word( $name ) ) );
		foreach ( self::rates() as $r ) {
			if ( $n === trim( (string) preg_replace( '/[\s\d.,%()@:\-]+/u', ' ', self::word( $r['name'] ) ) ) ) {
				return true;
			}
		}
		return 1 === preg_match( '/^(?:(?:sales|use|state|local|city|county) )*(?:tax|taxes|vat|gst|hst|pst|qst)\z/', $n );
	}

	/** One line, in the shapes the app has: [ name, sub-line, cents ]. */
	private static function read( $l ): array {
		if ( is_array( $l ) && array_key_exists( 'rate_cents', $l ) ) {   // the Document desk's
			return array( (string) ( $l['name'] ?? '' ), (string) ( $l['description'] ?? '' ), (int) ZEST_Docs_Gate::line_cents( (string) ( $l['qty'] ?? '1' ), (int) $l['rate_cents'] ) );
		}
		$p = ZEST_Payment_Plan::line( $l );
		if ( null === $p ) {
			return array( '', '', 0 );
		}
		return array( $p[0], $p[1], is_array( $l ) && is_numeric( $l['line_total'] ?? null ) ? (int) round( (float) $l['line_total'] * 100 ) : $p[3] );
	}

	/**
	 * The lines, each with the taxes it carries by the business's list of today. Marks that came with them are never taken
	 * over: a browser may have sent them. Without a list the lines come back as they are, less any mark.
	 */
	public static function stamp( array $lines ): array {
		foreach ( $lines as $i => $l ) {
			if ( is_array( $l ) ) {
				unset( $lines[ $i ]['tax'], $lines[ $i ]['tax_in'] );
			}
		}
		if ( ! self::on() ) {
			return $lines;
		}
		$usual = array_keys( array_filter( array_column( self::rates(), 'usual' ) ) );
		$typed = false;
		$takes = array();   // the lines that take money off and whose item says nothing
		$which = array();
		$part  = array();   // how much of the document carries the same taxes
		foreach ( $lines as $i => $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			list( $name, $sub, $c ) = self::read( $l );
			$which[ $i ]            = array();
			if ( 0 === $c ) {
				continue;
			}
			$typed = $typed || ( $c > 0 && self::typed_tax( $name ) );
			$bl    = array( 'name' => $name, 'description' => $sub );
			$says  = self::of_item( $name );
			if ( null === $says && ( $c > 0 ? ZEST_Deposit_Rule::deposit_line( $bl ) : ZEST_Deposit_Rule::credit_line( $bl ) ) ) {
				continue;
			}
			if ( null === $says && $c < 0 ) {
				$takes[] = $i;
				continue;
			}
			$which[ $i ] = $says ?? $usual;
			if ( $c > 0 ) {
				$key          = implode( ',', $which[ $i ] );
				$part[ $key ] = ( $part[ $key ] ?? 0 ) + $c;
			}
		}
		if ( $part ) {
			arsort( $part );
			$most = (string) array_key_first( $part );
			foreach ( $takes as $i ) {
				$which[ $i ] = '' === $most ? array() : array_map( 'intval', explode( ',', $most ) );
			}
		}
		$rates = self::rates();
		$in    = self::inside();
		foreach ( $which as $i => $places ) {
			$tax = array();
			foreach ( $typed ? array() : $places as $r ) {
				$tax[] = array( $rates[ $r ]['name'], $rates[ $r ]['percent'] );
			}
			$lines[ $i ]['tax'] = $tax;
			if ( $in && $tax ) {
				$lines[ $i ]['tax_in'] = true;
			}
		}
		return $lines;
	}

	/** Did this app mark these lines: has any of them a `tax` of its own, be it none? */
	public static function stamped( array $lines ): bool {
		foreach ( $lines as $l ) {
			if ( is_array( $l ) && is_array( $l['tax'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/** A line's marks as they go with it into another shape: { tax, tax_in }; [] for a line without a tax. */
	public static function marks( $l ): array {
		$tax = self::on_line( $l );
		return $tax ? array( 'tax' => $tax ) + ( empty( $l['tax_in'] ) ? array() : array( 'tax_in' => true ) ) : array();
	}

	/** What comes on top of these marked lines, in cents. */
	public static function added( array $lines ): int {
		return self::stamped( $lines ) ? self::rows( $lines )['added'] : 0;
	}

	/** Is there a line among these whose price has its tax inside? */
	public static function has_inside( array $lines ): bool {
		foreach ( $lines as $l ) {
			if ( is_array( $l ) && ! empty( $l['tax_in'] ) && self::on_line( $l ) ) {
				return true;
			}
		}
		return false;
	}

	/** A line's taxes: [ [ name, percent ] ], at most two. */
	private static function on_line( $l ): array {
		$out = array();
		foreach ( is_array( $l ) && is_array( $l['tax'] ?? null ) ? $l['tax'] : array() as $t ) {
			if ( is_array( $t ) && is_scalar( $t[0] ?? null ) && '' !== trim( (string) $t[0] ) && is_numeric( $t[1] ?? null ) && (float) $t[1] > 0 && (float) $t[1] <= 100 && count( $out ) < 2 ) {
				$out[] = array( trim( (string) $t[0] ), (float) $t[1] );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ what it comes to */

	/**
	 * The taxes of a document's marked lines: { rows: [ { name, percent, net (cents), tax (cents), inside } ], added (cents
	 * that come on top of the lines) }. $discount_type 'percent' or 'amount' with its value, as an estimate's row has them.
	 */
	public static function rows( array $lines, string $discount_type = 'none', float $discount_value = 0.0 ): array {
		$by  = array( array(), array() );   // on top, inside
		$sub = 0;
		foreach ( $lines as $l ) {
			$c    = self::read( $l )[2];
			$sub += $c;
			$tax  = 0 !== $c ? self::on_line( $l ) : array();
			if ( $tax ) {
				$by[ empty( $l['tax_in'] ) ? 0 : 1 ][] = array( $c, array_map( static function ( $t ) { return array( $t[0], (int) round( $t[1] * 1000 ) ); }, $tax ) );
			}
		}
		$out   = array();
		$added = 0;
		$bp    = 'percent' === $discount_type && $discount_value > 0 ? (int) round( $discount_value * 100 ) : 0;
		$off   = 'amount' === $discount_type ? (int) round( $discount_value * 100 ) : 0;
		foreach ( $by as $in => $taxed ) {
			foreach ( ZEST_Payment_Plan::tax_rows( $taxed, $sub, $off, $bp, 1 === $in ) as $r ) {
				$out[]  = array( 'name' => $r[0], 'percent' => $r[1] / 1000, 'net' => $r[2], 'tax' => $r[3], 'inside' => 1 === $in );
				$added += 1 === $in ? 0 : $r[3];
			}
		}
		return array( 'rows' => $out, 'added' => $added );
	}

	/** "VAT 19% on 840.34", or with the tax inside "Includes VAT 19% on 840.34", in the paper's words. $net: the amount as this paper writes one. */
	public static function label( array $r, string $net ): string {
		$say = static function ( string $k ): string { return ZEST_Paper_Words::say( $k ); };
		return ( ! empty( $r['inside'] ) ? $say( 'tax_inside' ) . ' ' : '' ) . self::named_as( (string) $r['name'], $r['percent'] ) . ' ' . $say( 'tax_on' ) . ' ' . $net;
	}

	/** "VAT 19%". */
	private static function named_as( string $name, $percent ): string {
		$pct = ZDZ_Business_Profile::typed_number( ZDZ_Business_Profile_Paper::percent( $percent ) ) . '%';
		return false !== strpos( str_replace( ' ', '', $name ), $pct ) ? $name : $name . ' ' . $pct;   // a name that says its percent already
	}

	/** The taxes that lines carry, by this app's marks or as the billing system has them: [ those on top, those inside the prices ], each by name and percent. */
	public static function names_on( array $lines ): array {
		$out = array( array(), array() );
		foreach ( $lines as $l ) {
			foreach ( array_merge( self::on_line( $l ), self::from_wire( $l ) ) as $t ) {
				$out[ is_array( $l ) && ! empty( $l['tax_in'] ) ? 1 : 0 ][ self::named_as( $t[0], $t[1] ) ] = true;
			}
		}
		return array_map( 'array_keys', $out );
	}

	/** zest_parse_result: what the lines a person is shown before they save an estimate come to, with the business's own ones (`house`, ZEST_Screen_Lines): tax { rows [ { label, amount } ], total }. */
	public static function preview( $res ) {
		if ( ! self::on() || ! is_array( $res ) || ! is_array( $res['estimate']['line_items'] ?? null ) ) {
			return $res;
		}
		$lines = $res['estimate']['line_items'];
		$lines = self::stamp( empty( $res['house'] ) ? $lines : ZEST_Screen_Lines::beside( $lines, (array) $res['house'] ) );
		$sum   = 0;
		foreach ( $lines as $l ) {
			$sum += self::read( $l )[2];
		}
		$got  = self::rows( $lines );
		$rows = array();
		foreach ( $got['rows'] as $r ) {
			$rows[] = array( 'label' => self::label( $r, ZDZ_Business_Profile::money( $r['net'] / 100 ) ), 'amount' => $r['tax'] / 100 );
		}
		$res['tax'] = array( 'rows' => $rows, 'total' => ( $sum + $got['added'] ) / 100 );
		return $res;
	}

	/* ------------------------------------------------------------------ an estimate's row */

	/**
	 * What is about to be written on an estimate's row, with the tax of its lines: the lines marked, and tax_amount what comes
	 * on top of them. $was: the row as it is ([] for a new one). $there: the lines as the billing system has them, where it
	 * keeps this estimate: then its own taxes are the ones, each on the line that has it there (ZEST_Same_Lines), for the
	 * billing system may have lines that this app's copy has not, or the same ones in another order.
	 *
	 * Nothing changes without a list and without marks; nor on a row whose tax figure came from another program. (Every change of a
	 * row's lines comes this way, so that it had prices is kept here too: ZEST_Put_Lines::remember().)
	 */
	public static function row( array $data, array $was = array(), ?array $there = null ): array {
		if ( ! array_key_exists( 'items_json', $data ) ) {
			return $data;
		}
		$data   = class_exists( 'ZEST_Put_Lines' ) ? ZEST_Put_Lines::remember( $data, $was ) : $data;
		$old    = json_decode( (string) ( $was['items_json'] ?? '' ), true );
		$marked = is_array( $old ) && self::stamped( $old );
		if ( ( ! self::on() && ! $marked ) || ( ! $marked && 0.0 !== round( (float) ( $was['tax_amount'] ?? 0 ), 2 ) ) ) {
			return $data;
		}
		$items = json_decode( (string) $data['items_json'], true );
		$items = is_array( $items ) ? $items : array();
		$items = self::stamp( array_values( $items ) );
		foreach ( null !== $there ? ZEST_Same_Lines::pairs( $items, $there, array( __CLASS__, 'said_there' ) ) : array() as $i => $k ) {
			unset( $items[ $i ]['tax_in'] );
			$items[ $i ]['tax'] = self::from_wire( array_values( $there )[ $k ] );
		}
		$data['items_json'] = wp_json_encode( $items );
		$data['tax_amount'] = self::rows( $items, (string) ( $was['discount_type'] ?? 'none' ), (float) ( $was['discount_value'] ?? 0 ) )['added'] / 100;
		return $data;
	}

	/** An estimate's row takes over the taxes its lines have in the billing system ($there), which somebody changed there. */
	public static function follow( array $row, array $there ): void {
		$data = self::row( array( 'items_json' => (string) ( $row['items_json'] ?? '' ) ), $row, $there );
		if ( isset( $data['tax_amount'] ) && $data['items_json'] !== (string) $row['items_json'] ) {
			global $wpdb;
			$wpdb->update( ZEST_DB::estimates_table(), $data, array( 'id' => (int) $row['id'] ) );
		}
	}

	/* ------------------------------------------------------------------ the billing system's lines */

	/** A line's marks as the billing system takes a tax: { taxName1, taxAmount1, taxName2, taxAmount2 }; [] with the tax inside, or none. */
	public static function wire( $l ): array {
		$out = array();
		foreach ( is_array( $l ) && empty( $l['tax_in'] ) ? self::on_line( $l ) : array() as $k => $t ) {
			$out[ 'taxName' . ( $k + 1 ) ]   = $t[0];
			$out[ 'taxAmount' . ( $k + 1 ) ] = ZDZ_Business_Profile_Paper::percent( $t[1] );
		}
		return $out;
	}

	/** The taxes on a line of the billing system as a text: two lines with the same ones have the same. */
	public static function said_there( $l ): string {
		return (string) wp_json_encode( self::from_wire( $l ) );
	}

	/** Has one of these lines of the billing system's ($at: their places) another tax there than the business's list would put on it? */
	public static function other( array $lines, array $at ): bool {
		$marked = $at ? self::stamp( $lines ) : array();
		foreach ( $at as $i ) {
			if ( self::said_there( $lines[ $i ] ) !== self::said_there( self::wire( $marked[ $i ] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** The taxes on a line of the billing system: [ [ name, percent ] ]. */
	private static function from_wire( $l ): array {
		$out = array();
		foreach ( array( 1, 2 ) as $k ) {
			$n = is_array( $l ) && is_scalar( $l[ 'taxName' . $k ] ?? null ) ? trim( (string) $l[ 'taxName' . $k ] ) : '';
			$p = is_array( $l ) ? ( $l[ 'taxAmount' . $k ] ?? null ) : null;
			if ( '' !== $n && is_numeric( $p ) && (float) $p > 0 ) {
				$out[] = array( $n, (float) $p );
			}
		}
		return $out;
	}

	/**
	 * Lines about to be written over a document of the billing system ($there: its lines now), with a tax on those that are
	 * new ($new: their places). [ lines, check ]: check true when a person has to look, because the document has prices and
	 * no tax at all. Then none is put on the new line either: half a document's tax would be worse than none.
	 */
	public static function wire_new( array $lines, array $there, array $new ): array {
		if ( ! $new || ! self::on() || self::inside() ) {
			return array( $lines, false );
		}
		$priced = false;
		$taxed  = false;
		foreach ( $there as $l ) {
			$p      = ZEST_Payment_Plan::line( $l );
			$priced = $priced || ( null !== $p && $p[3] > 0 );
			$taxed  = $taxed || (bool) self::from_wire( $l );
		}
		$marked = self::stamp( $lines );
		$ours   = false;
		foreach ( $new as $i ) {
			$ours = $ours || (bool) self::wire( $marked[ $i ] ?? array() );
		}
		if ( ! $ours || ( $priced && ! $taxed ) ) {
			return array( $lines, $ours );
		}
		foreach ( $new as $i ) {
			$lines[ $i ] = array_diff_key( $lines[ $i ], array_flip( array( 'taxName1', 'taxAmount1', 'taxNumber1', 'taxName2', 'taxAmount2', 'taxNumber2' ) ) ) + self::wire( $marked[ $i ] );
		}
		return array( $lines, false );
	}
}
