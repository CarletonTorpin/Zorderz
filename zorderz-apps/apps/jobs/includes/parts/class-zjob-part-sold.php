<?php
/**
 * ZJOB_Part_Sold — what was sold: the lines of a Project's estimates, with their sizes, and the money for those who may see it.
 *
 * WHICH ESTIMATES. The ones the customer accepted, or that were made into an invoice. While none is, the Project is a quote
 * and all of its estimates are shown as such. At most MAX_ESTIMATES, the first recorded first; the rest are counted.
 *
 * WHICH LINES. Every line of the estimate but those that say something about the document (its place, a revision, the
 * business's own lines at no charge: ZEST_Book::is_admin_line()) and those that hold nothing at all.
 *
 * TWO HALVES. The work (names, descriptions, sizes, quantities) goes to everyone who may open the Project, with every
 * amount written into a text taken out and every access code cut. The money (the price of one, the line's total and the
 * estimate's totals) is read only where Zjob_Project_Visibility::decide_money() says yes: it is never worked out and then
 * left out. Never in Privacy View and never on the shared device.
 *
 * A LINE'S SIZE is the size the estimate keeps for it (`dimensions`), else the sizes its words hold ("12 x 24").
 *
 * For other apps and parts: lines( $project, $user_id ).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Sold {

	const MAX_ESTIMATES = 4;
	const MAX_LINES     = 300;

	/** @var array<string,array> a Project's estimate rows, once a request */
	private static $rows = array();

	public static function init(): void {
		ZJOB_Project_Parts::add( 'sold', array( 'detail' => array( __CLASS__, 'detail' ), 'pv' => true ) );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
	}

	public static function flush_memo(): void {
		self::$rows = array();
	}

	public static function words( $w ) {
		return ( is_array( $w ) ? $w : array() ) + array(
			'soldTitle'     => __( 'What was sold', 'zorderz' ),
			'quotedTitle'   => __( 'What the estimate holds', 'zorderz' ),
			'measures'      => __( 'Measurements', 'zorderz' ),
			'measureSheets' => __( 'Photos added to the estimate', 'zorderz' ),
			'qty'           => __( 'Qty', 'zorderz' ),
			'rate'          => __( 'Rate', 'zorderz' ),
			'lineTotal'     => __( 'Line total', 'zorderz' ),
			'subtotal'      => __( 'Subtotal', 'zorderz' ),
			'discount'      => __( 'Discount', 'zorderz' ),
			'tax'           => __( 'Tax', 'zorderz' ),
			'shipping'      => __( 'Shipping', 'zorderz' ),
			'total'         => __( 'Total', 'zorderz' ),
			'moreSold'      => __( 'This project has more estimates. Open them in Estimates.', 'zorderz' ),
		);
	}

	/* ── reading ────────────────────────────────────────────────────────────────────────────────────────── */

	/** The rows of the estimates a Project holds, the first recorded first. Empty when there are none or they could not be read. */
	public static function estimates( string $pid ): array {
		global $wpdb;
		if ( '' === $pid ) {
			return array();
		}
		if ( ! isset( self::$rows[ $pid ] ) ) {
			$out = array();
			$ids = class_exists( 'Zdz_Flow_Refs' ) ? array_values( array_unique( array_filter( array_map( 'intval', Zdz_Flow_Refs::ids( $pid, 'estimate', 'document' ) ) ) ) ) : array();
			if ( $ids && isset( $wpdb ) && class_exists( 'ZEST_DB' ) && is_callable( array( 'ZEST_DB', 'estimates_table' ) ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
				$rows = (array) $wpdb->get_results( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', $ids ) . ')', ARRAY_A );
				$by   = array_column( $rows, null, 'id' );
				foreach ( $ids as $id ) {
					// A row whose number was given to another account's test estimate is not this Project's.
					if ( isset( $by[ $id ] ) && ( ! class_exists( 'ZJOB_Project_PV_Test' ) || ZJOB_Project_PV_Test::pair_ok( $pid, $id ) ) ) {
						$out[] = $by[ $id ];
					}
				}
			}
			self::$rows[ $pid ] = $out;
		}
		return self::$rows[ $pid ];
	}

	/** Has the customer said yes to this one (or was it made into an invoice)? */
	public static function accepted( array $row ): bool {
		return (int) ( $row['converted_invoice_id'] ?? 0 ) > 0
			|| in_array( strtolower( (string) ( $row['status'] ?? '' ) ), Zjob_Project::ACCEPTED, true )
			|| ( class_exists( 'ZEST_FreshBooks' ) && method_exists( 'ZEST_FreshBooks', 'reads_accepted' ) && (int) ( $row['billing_status'] ?? 0 ) > 0 && ZEST_FreshBooks::reads_accepted( array( 'status' => (int) $row['billing_status'] ) ) );
	}

	/** The estimates to show: the accepted ones, or all of a Project that is still a quote. */
	public static function shown( string $pid ): array {
		$all = self::estimates( $pid );
		$yes = array_values( array_filter( $all, array( __CLASS__, 'accepted' ) ) );
		return $yes ? $yes : $all;
	}

	/* ── one line ───────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * An amount taken out of a line's own words, for people who may not see money: the resolver's rule, then what billing
	 * lines also hold: a figure written as money ("1,111.00") unless a measure follows it, a unit price ("at 111 each"), a
	 * currency code joined to its figure, a figure in brackets, and "Price per piece - 111".
	 */
	public static function plain( string $s ): string {
		$s = class_exists( 'ZJOB_Sealed' ) ? (string) ZJOB_Sealed::cut( $s ) : $s;
		$n = '\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?|\d+\.\d{2}';
		$s = Zjob_Project_Resolver::text_only( $s );
		// a marked price of one goes with its "each", which says nothing on its own
		$s = (string) preg_replace( '/,?[^\S\n]*(?:\bat\b|@)?[^\S\n]*(?:\p{Sc}|\b(?:USD|CAD|AUD|NZD|EUR|GBP|CHF)\b)[^\S\n]?(?:' . $n . '|\d+)[^\S\n]*(?:each\b|ea\b\.?|per[^\S\n]+\w+|\/\w+)/iu', '', $s );
		$s = Zjob_Project_Resolver::without_amounts( $s );
		foreach ( array(
			'/\b(?:USD|CAD|AUD|NZD|EUR|GBP|CHF)[^\S\n]*(?:' . $n . '|\d+)/iu'                                                        => '',
			'/\((?:' . $n . '|\d{3,})\)/u'                                                                                          => '',
			'/[^\S\n]*(?:\bat\b|@)[^\S\n]*(?:' . $n . '|\d+)[^\S\n]*(?:each|ea\b\.?|per[^\S\n]+\w+|\/\w+)/iu'                       => '',
			'/\b(?:price|cost|rate|total|amount|charge|fee|labou?r)\b[^\n\d]{0,24}?[-:=][^\S\n]*(?:' . $n . '|\d+)\b/iu'            => '',
			'/(?<![\d.,])(?:' . $n . ')(?![\d.,])(?![^\S\n]*(?:"|\'|\x{201D}|\x{2019}|in\b|inch|ft\b|feet|yd\b|yards?\b|sq\b|mm\b|cm\b|m\b|x\b|\x{00D7}))/iu' => '',
			'/[^\S\n]{2,}/u'                                                                                                        => ' ',
			'/[^\S\n]+([,.;:])/u'                                                                                                   => '$1',
		) as $find => $put ) {
			$s = preg_replace( $find, $put, $s );
			if ( null === $s ) {
				return ''; // it could not be read: nothing, rather than a text with its amounts still in it
			}
		}
		return trim( $s );
	}

	/** The sizes written in a text ("12 x 24", "12 1/2\" x 24\"", "300 x 600 mm"), each once, joined by commas. PURE. */
	public static function sizes_in( string $s ): string {
		$num  = '\d{1,5}(?:[.,]\d{1,3})?(?:[\s-]\d{1,2}\/\d{1,2})?';
		$unit = '(?:\s?(?:"|\x{201D}|\'\'|\'|\x{2019}|mm|cm|m|in\.?|inches|inch|ft\.?|feet)(?![\p{L}]))?';
		if ( ! preg_match_all( '/(?<![\d.,\/])' . $num . $unit . '\s?(?:x|\x{00D7})\s?' . $num . $unit . '(?:\s?(?:x|\x{00D7})\s?' . $num . $unit . ')?(?![\d\/])/iu', $s, $m ) ) {
			return '';
		}
		return implode( ', ', array_slice( array_values( array_unique( array_map( 'trim', $m[0] ) ) ), 0, 8 ) );
	}

	/** A quantity: a whole number where it is one. Null when the line has none. */
	private static function qty( $v ) {
		if ( ! is_numeric( $v ) ) {
			return null;
		}
		$f = (float) $v;
		return abs( $f - round( $f ) ) < 0.0001 ? (int) round( $f ) : round( $f, 4 );
	}

	/** One line's total: the one it states, else the price of one times the quantity. */
	private static function line_total( array $it, float $rate, $qty ): float {
		if ( isset( $it['line_total'] ) && is_numeric( $it['line_total'] ) ) {
			return round( (float) $it['line_total'], 2 );
		}
		return class_exists( 'ZEST_Doc_Renderer' ) ? (float) ZEST_Doc_Renderer::line_amount( $rate, null === $qty ? 1 : $qty ) : round( $rate * (float) ( $qty ?? 1 ), 2 );
	}

	/**
	 * The lines of one estimate: { name, detail, note, size, qty, unit, rate, total }. `unit` is the word the line counts in
	 * ('' for pieces); `rate` and `total` are null unless $money.
	 */
	public static function lines_of( array $row, bool $money ): array {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$out   = array();
		foreach ( is_array( $items ) ? $items : array() as $it ) {
			if ( ! is_array( $it ) || count( $out ) >= self::MAX_LINES ) {
				continue;
			}
			$l = class_exists( 'ZEST_Book' ) ? ZEST_Book::lines_from_items( array( $it ) )[0] : array(
				'name'        => (string) ( $it['description'] ?? ( $it['name'] ?? '' ) ),
				'description' => (string) ( $it['sub_description'] ?? '' ),
				'rate'        => (float) ( $it['unit_price'] ?? 0 ),
			);
			$name = trim( (string) $l['name'] );
			$desc = trim( (string) $l['description'] );
			$rate = (float) $l['rate'];
			if ( ( '' === $name && '' === $desc ) || ( class_exists( 'ZEST_Book' ) && ZEST_Book::is_admin_line( $name, $desc, $rate ) ) ) {
				continue;
			}
			$note = trim( is_scalar( $it['notes'] ?? null ) ? (string) $it['notes'] : '' );
			$kept = '';
			foreach ( array( 'dimensions', 'dims', 'size' ) as $k ) {
				$kept = '' === $kept && is_scalar( $it[ $k ] ?? null ) ? trim( (string) $it[ $k ] ) : $kept;
			}
			$qty   = self::qty( $it['quantity'] ?? ( $it['qty'] ?? null ) );
			$out[] = array(
				'name'   => self::plain( $name ),
				'detail' => 0 === strcasecmp( $desc, $name ) ? '' : self::plain( $desc ),
				'note'   => 0 === strcasecmp( $note, $desc ) ? '' : self::plain( $note ),
				'size'   => '' !== $kept ? self::plain( $kept ) : self::sizes_in( $desc . "\n" . $note . "\n" . $name ),
				'qty'    => $qty,
				'unit'   => is_scalar( $it['unit'] ?? null ) ? self::plain( (string) $it['unit'] ) : '',
				'rate'   => $money ? round( $rate, 2 ) : null,
				'total'  => $money ? self::line_total( $it, $rate, $qty ) : null,
			);
		}
		return $out;
	}

	/** May this person see what the lines cost here and now? */
	private static function sees_money( array $project, int $uid ): bool {
		return ! ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) && Zjob_Project_Visibility::decide_money( $uid, $project );
	}

	/**
	 * What was sold, for another app or part: every line of the shown estimates, { name, size, qty, unit, total } and the
	 * rest of lines_of(). `rate` and `total` are null for somebody who may not see money. The caller has already found that
	 * this person may open the Project.
	 */
	public static function lines( array $project, int $uid ): array {
		$money = self::sees_money( $project, $uid );
		$out   = array();
		foreach ( self::shown( (string) ( $project['id'] ?? '' ) ) as $row ) {
			$out = array_merge( $out, self::lines_of( $row, $money ) );
		}
		return array_slice( $out, 0, self::MAX_LINES );
	}

	/* ── what the opened Project shows ──────────────────────────────────────────────────────────────────── */

	/** The estimate's own totals, as its paper prints them. Only ever asked for somebody who may see money. */
	private static function totals( array $row ): ?array {
		if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
			return null;
		}
		$d = ZEST_Doc_Renderer::from_estimate_row( $row );
		$t = ZEST_Doc_Renderer::compute_totals( (array) $d['items'], $d['discount_type'], $d['discount_value'], $d['tax'], $d['shipping'] );
		return array(
			'subtotal' => (float) $t['subtotal'],
			'discount' => (float) $t['discount_amount'],
			'tax'      => (float) $t['tax'],
			'shipping' => (float) $t['shipping'],
			'total'    => ZEST_Doc_Renderer::row_total( $row ),
		);
	}

	/**
	 * { sold, papers: [ { estimate_num, lines, totals } ], more } for the opened Project, or null when there is nothing to
	 * show. `totals` is null for somebody who may not see money.
	 */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $visible );
		$pid    = (string) $project['id'];
		$rows   = self::shown( $pid );
		$money  = $rows && self::sees_money( $project, $uid );
		$papers = array();
		foreach ( array_slice( $rows, 0, self::MAX_ESTIMATES ) as $row ) {
			$lines = self::lines_of( $row, $money );
			if ( $lines ) {
				$num      = trim( (string) ( $row['doc_number'] ?? '' ) );
				$num      = '' !== $num ? $num : trim( (string) ( $row['billing_doc_num'] ?? '' ) );
				$papers[] = array(
					'estimate_num' => ZDZ_Doc_Number::clean( $num ),
					'lines'        => $lines,
					'totals'       => $money ? self::totals( $row ) : null,
				);
			}
		}
		if ( ! $papers ) {
			return null;
		}
		return array(
			'sold'   => (bool) array_filter( $rows, array( __CLASS__, 'accepted' ) ) || ZJOB_My_Next::is_sold( $jobs ),
			'papers' => $papers,
			'more'   => max( 0, count( $rows ) - self::MAX_ESTIMATES ),
		);
	}
}
