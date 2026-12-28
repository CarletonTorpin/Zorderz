<?php
/**
 * Zorderz Prep: what the business has set, and where Prep asks for the rest.
 *
 *   - which work is prep work: the queue tag, the queue subtype and the CRM stage that means "ready to cut";
 *   - the rolls: width, colour, whether it is in stock, what a foot costs. None until the business lists its own;
 *   - how the shop cuts: the rough edge, the longest sheet, what is worth keeping;
 *   - internal orders: what they are for, the sheet they start from, what the material costs;
 *   - the letterhead of a cut sheet (Business Profile), and the shared clients for the CRM, the Ai and billing;
 *   - the catalog's answers (Item Engine): what a piece is called, whether it is cut here, its usual size. An empty
 *     catalog answers by the shape and the size alone.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Settings {

	/* ─────────────────────────────────────────────────────────────────
	 * The stored settings
	 * ────────────────────────────────────────────────────────────────── */

	const OPT = 'zprep_settings';

	/** What each setting is until the business sets it. */
	public static function defaults(): array {
		return array(
			'rough_edge_in'            => 0.0,             // taken off the far edge of a roll; 0 = the whole width is used
			'min_saveable_in'          => 12.0,            // an offcut is kept when both its sides are at least this
			'roll_tiebreaker'          => 'fewest_sheets',
			'max_sheet_in'             => 100.0,           // the longest sheet; what is longer is one pull off the roll
			'max_sheet_wide_in'        => 0.0,             // ... off a roll of at least wide_roll_in; 0 = the same as max_sheet_in
			'wide_roll_in'             => 0.0,             // 0 = no roll counts as a wide one
			'half_blank_in'            => 0.0,             // the square two pieces are cut from when a note gives no size; 0 = ask for it
			'bought_shapes'            => array(),         // shapes that come ready-made where the catalog says nothing of the piece (ROUND_SHAPES)
			'section_overage_grace_in' => 6.0,             // how far parts measured later may run over what was sold (ZPREP_Sections)
			'section_height_grace_in'  => 0.0,             // how much higher than the longer piece a part may be before a person is asked
			'cut_ability'              => '',              // a Team Roles ability a person must hold to be given a job; '' = anyone
			'ai_model'                 => '',              // '' = the site's own model
			'queue_tag'                => '',              // '' = every job
			'queue_subtype'            => '',              // '' = every kind of product
			'cut_stage_name'           => '',              // '' = no list of jobs from the CRM; a lookup still works
			'queue_max_jobs'           => 25,              // how many jobs the list shows before it says that there are more; 0 = all
			'queue_scheduled_only'     => false,           // true: only jobs whose install day is known are listed (ZPREP_Queue)
			'rolls'                    => array(),         // the rolls the business cuts from
		);
	}

	/** The shapes `bought_shapes` may name. A rectangle is always cut here. */
	const ROUND_SHAPES = array( 'circle', 'half_circle' );

	/** Shapes as stored: those of ROUND_SHAPES, each once. PURE. */
	public static function clean_shapes( $raw ): array {
		$raw = is_array( $raw ) ? array_filter( $raw, 'is_string' ) : array();
		return array_values( array_intersect( self::ROUND_SHAPES, array_map( 'strtolower', array_map( 'trim', $raw ) ) ) );
	}

	/**
	 * Numbers that versions before 2.2 had built in. An updated site keeps them, written into its settings once by
	 * keep_how_it_cuts() where it typed none of its own; a new one has the defaults above.
	 */
	const CUT_BEFORE = array(
		'rough_edge_in'            => 0.5,
		'min_saveable_in'          => 12.0,
		'roll_tiebreaker'          => 'fewest_sheets',
		'max_sheet_in'             => 60.0,
		'max_sheet_wide_in'        => 48.0,
		'wide_roll_in'             => 60.0,
		'half_blank_in'            => 0.0,
		'bought_shapes'            => array( 'circle' ),
		'section_overage_grace_in' => 6.0,
	);

	/**
	 * After an update: a site that has used Prep gets the numbers above written into its settings where it has none of
	 * its own, so that its plans stay the same. One that has not used it gets the defaults. Runs until the settings
	 * hold every one of these keys, which a site set up today does from the start.
	 *
	 * @param callable|null $used fn(): bool, for tests; the site's own tables when null.
	 */
	public static function keep_how_it_cuts( ?callable $used = null ): void {
		$stored = get_option( self::OPT, null );
		$have   = is_array( $stored ) ? $stored : array();
		if ( ! array_diff_key( self::CUT_BEFORE, $have ) ) {
			return;
		}
		if ( ! is_array( $stored ) && false === get_option( 'zprep_db_version', false ) ) {
			return; // Prep was never set up here: activation writes the defaults
		}
		$ran = ! empty( $have['rolls'] ) || (bool) ( $used ? $used() : self::was_used() );
		update_option( self::OPT, $have + ( $ran ? self::CUT_BEFORE : array_intersect_key( self::defaults(), self::CUT_BEFORE ) ) );
	}

	/** Has this site ever planned a cut here: a leftover, a cut list, or an order of its own? */
	private static function was_used(): bool {
		global $wpdb;
		foreach ( array( 'zdz_prep_leftovers', 'zprep_cut_state', 'zprep_remakes' ) as $name ) {
			$table = $wpdb->prefix . $name;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is one of the three above, after the site's own prefix.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table && $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return array the stored settings over the defaults. */
	public static function all(): array {
		$opts = get_option( self::OPT, array() );
		return array_merge( self::defaults(), is_array( $opts ) ? $opts : array() );
	}

	/** @return mixed One setting value. */
	public static function get( string $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * The site's shared clients; null when one is not there or not set up.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return object|null CRM client, or null when unavailable/unconfigured. */
	public static function crm() {
		if ( ! class_exists( 'ZDZ_Core_Nutshell' ) ) {
			return null;
		}
		$ns = new ZDZ_Core_Nutshell();
		return $ns->is_configured() ? $ns : null;
	}

	/** @return object|null Billing provider client, or null when unavailable/unconfigured. */
	public static function billing() {
		if ( ! class_exists( 'ZDZ_Core_Freshbooks' ) ) {
			return null;
		}
		$fb = new ZDZ_Core_Freshbooks();
		return $fb->is_configured() ? $fb : null;
	}

	/** @return string the gateway model that reads measurements. */
	public static function ai_model(): string {
		$m = trim( (string) self::get( 'ai_model', '' ) );
		if ( '' === $m && class_exists( 'ZDZ_Core_Settings' ) ) {
			$m = (string) ZDZ_Core_Settings::get_ai_model();
		}
		return $m;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * The QUEUE TAG + SUBTYPE: which work is prep work is the business's own
	 * setting. A queue tag is a reference token that marks a job as prep work; a
	 * queue subtype binds the queue to an Item Engine subtype, so the product-line
	 * gate reads the item's own subtype. Neither is set to begin with.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return string The reference-code token that marks a prep job. '' = accept all. */
	public static function queue_tag(): string {
		return strtoupper( trim( (string) apply_filters( 'zprep_queue_tag', self::get( 'queue_tag', '' ) ) ) );
	}

	/** @return string The Item-Engine subtype the queue is bound to. '' = no subtype gate. */
	public static function queue_subtype(): string {
		return trim( (string) apply_filters( 'zprep_queue_subtype', self::get( 'queue_subtype', '' ) ) );
	}

	/**
	 * Does a reference/description qualify for the prep queue?
	 *
	 *   1. With a queue subtype set, the catalog is asked whether the text names an item of it.
	 *   2. With a queue tag set, the reference must carry it.
	 *   3. With neither, every job does, and that is recorded as a disposition.
	 *
	 * @param string $reference The record's reference/PO token.
	 * @param string $text      Free text (description / notes) to classify.
	 * @return bool
	 */
	public static function job_in_queue( string $reference, string $text = '' ): bool {
		$subtype = self::queue_subtype();
		if ( '' !== $subtype && ( class_exists( 'ZDZ_Item_Engine' ) || has_filter( 'zdz_item_match' ) ) ) {
			$hay  = trim( $reference . ' ' . $text );
			$item = self::item_match( $hay, array( 'subtype' => $subtype ) );
			if ( is_array( $item ) ) {
				return true;
			}
			// Subtype configured but nothing matched: fall through to the tag gate.
		}

		$tag = self::queue_tag();
		if ( '' !== $tag ) {
			$letters = strtoupper( preg_replace( '/[^A-Za-z]/', '', $reference . $text ) );
			return '' !== $letters && strpos( $letters, preg_replace( '/[^A-Z]/', '', $tag ) ) !== false;
		}

		// Nothing configured — allow-all, but record the disposition (nothing silent).
		self::disposition( 'queue_allow_all', array( 'reason' => 'no queue tag or subtype configured' ) );
		return true;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * The rolls the business cuts from. A width it does not stock in a colour is
	 * simply not on the list.
	 * ────────────────────────────────────────────────────────────────── */

	/** Rolls as data: each a whole width in inches and a colour, with what a foot costs (0: not said). Any other is left out. PURE. */
	public static function clean_rolls( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $r ) {
			$w = is_array( $r ) ? (int) ( $r['width_in'] ?? 0 ) : 0;
			$c = is_array( $r ) ? strtolower( trim( (string) ( $r['color'] ?? '' ) ) ) : '';
			if ( $w <= 0 || '' === $c ) {
				continue;
			}
			$out[] = array(
				'width_in'    => $w,
				'color'       => $c,
				'cost_per_ft' => max( 0.0, (float) ( $r['cost_per_ft'] ?? 0.0 ) ),
				'available'   => ! isset( $r['available'] ) || (bool) $r['available'],
			);
		}
		return $out;
	}

	/**
	 * The rolls (Prep settings, or catalog.yml prep.rolls). None until the business lists its own.
	 *
	 * @return array<int,array{width_in:int,color:string,cost_per_ft:float,available:bool}>
	 */
	public static function rolls(): array {
		/**
		 * The rolls the business cuts from.
		 *
		 * @param array $rolls each { width_in, color, cost_per_ft, available }.
		 */
		return (array) apply_filters( 'zprep_rolls', self::clean_rolls( self::get( 'rolls', array() ) ) );
	}

	/** Why nothing can be laid out in a colour: there is no roll at all (Prep then makes no plan and says this), or none in that colour. */
	public static function no_roll_message(): string {
		return self::rolls()
			? __( 'No roll in this color.', 'zorderz' )
			: __( 'No roll is set up yet. An administrator lists the rolls you cut from in Prep\'s settings.', 'zorderz' );
	}

	/** @return int[] the widths in stock in a colour, in the order they are listed. */
	public static function roll_widths_for_color( string $color ): array {
		$color = strtolower( trim( $color ) );
		$out   = array();
		foreach ( self::rolls() as $r ) {
			if ( $r['available'] && $r['color'] === $color ) {
				$out[] = (int) $r['width_in'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** @return float what a foot of this roll costs; 0.0 when the business has not said. */
	public static function roll_cost_per_ft( int $width_in, string $color ): float {
		$color = strtolower( trim( $color ) );
		foreach ( self::rolls() as $r ) {
			if ( (int) $r['width_in'] === $width_in && $r['color'] === $color ) {
				return (float) $r['cost_per_ft'];
			}
		}
		return 0.0;
	}

	/** The word for the one colour of a business that has listed no roll. */
	const PLAIN_COLOR = 'standard';

	/** @return string[] the colours of the rolls in stock; PLAIN_COLOR alone when no roll is listed. */
	public static function roll_colors(): array {
		$out = array();
		foreach ( self::rolls() as $r ) {
			if ( $r['available'] ) {
				$out[ $r['color'] ] = true;
			}
		}
		$colors = array_keys( $out );
		return $colors ?: array( self::PLAIN_COLOR );
	}

	/** @return string The default roll colour (first declared available colour). */
	public static function default_color(): string {
		$colors = self::roll_colors();
		return $colors[0] ?? self::PLAIN_COLOR;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * How the shop cuts (Prep settings, or rules.yml prep.cutting)
	 * ────────────────────────────────────────────────────────────────── */

	/** What is taken off a roll's far edge, in inches: that much of its width is never planned on. */
	public static function rough_edge_in(): float {
		return max( 0.0, (float) self::get( 'rough_edge_in', 0 ) );
	}

	public static function min_saveable_in(): float {
		return max( 0.0, (float) self::get( 'min_saveable_in', 12.0 ) );
	}

	/** Between two rolls that take a piece equally well: 'fewest_sheets' (the narrower roll) or 'shortest_length'. */
	public static function roll_tiebreaker(): string {
		$v = (string) self::get( 'roll_tiebreaker', 'fewest_sheets' );
		return in_array( $v, array( 'fewest_sheets', 'shortest_length' ), true ) ? $v : 'fewest_sheets';
	}

	/** A number of the settings, or its default when it is not above 0. */
	private static function length_of( string $key ): float {
		$v = (float) self::get( $key, 0 );
		return $v > 0 ? $v : (float) self::defaults()[ $key ];
	}

	/**
	 * The longest sheet cut off a roll of this width: what the shop can handle, not a limit of the material. A roll of
	 * at least `wide_roll_in` may have its own.
	 *
	 * @param int $roll_w Roll width in inches.
	 */
	public static function max_page_length_in( int $roll_w ): float {
		$wide    = self::length_of( 'wide_roll_in' );
		$longest = $wide > 0 && $roll_w >= $wide ? self::length_of( 'max_sheet_wide_in' ) : 0.0;
		$longest = $longest > 0 ? $longest : self::length_of( 'max_sheet_in' );
		return (float) apply_filters( 'zprep_max_page_length', $longest, $roll_w );
	}

	/** The longest sheet a batch is counted in. */
	public static function max_sheet_length_in(): float {
		return (float) apply_filters( 'zprep_max_sheet_length', self::length_of( 'max_sheet_in' ) );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * CRM cut STAGE + letterhead.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * The CRM pipeline stage that means "approved, ready to cut", as the business's CRM names
	 * it. While none is set there is no list of jobs from the CRM (the lookup box still works).
	 * Filter `zprep_cut_stage_name`.
	 *
	 * @return string
	 */
	public static function cut_stage_name(): string {
		return trim( (string) apply_filters( 'zprep_cut_stage_name', self::get( 'cut_stage_name', '' ) ) );
	}

	/** The paper cut sheets are printed on, 'letter' or 'A4': the Business Profile's paper size, which follows the country until one is chosen. */
	public static function paper(): string {
		return class_exists( 'ZDZ_Business_Profile_Paper' ) && 'a4' === ZDZ_Business_Profile_Paper::size() ? 'A4' : 'letter';
	}

	/** @return string The cut-sheet letterhead, from Business Profile (site name fallback). */
	public static function letterhead(): string {
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$n = trim( (string) ZDZ_Business_Profile::name() );
			if ( '' !== $n ) {
				return $n;
			}
		}
		return (string) get_bloginfo( 'name' );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * What the catalog (Item Engine) says of a piece: its name, whether it is
	 * cut here, its usual size. With an empty catalog the shape decides.
	 * ────────────────────────────────────────────────────────────────── */

	/** Item Engine match with the mirrored-filter fallback. @return array|null item. */
	public static function item_match( string $text, array $opts = array() ) {
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			return ZDZ_Item_Engine::match( $text, $opts );
		}
		$pre = apply_filters( 'zdz_item_match', null, $text, $opts );
		return is_array( $pre ) ? $pre : null;
	}

	/** Item Engine get with the mirrored-filter fallback. @return array|null item. */
	public static function item_get( string $item_id ) {
		if ( '' === $item_id ) {
			return null;
		}
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			return ZDZ_Item_Engine::get( $item_id );
		}
		$pre = apply_filters( 'zdz_item_get', null, $item_id );
		return is_array( $pre ) ? $pre : null;
	}

	/**
	 * Human label for a piece "kind". The kind is either an Item Engine item id (from
	 * classification) or the Ai's own word when the catalog is empty. The catalog's display
	 * name first; otherwise the word itself, written out.
	 *
	 * @param string $kind
	 * @return string
	 */
	public static function kind_label( string $kind ): string {
		$kind = trim( $kind );
		if ( '' === $kind ) {
			return __( 'Piece', 'zorderz' );
		}
		$own = class_exists( 'ZPREP_Kinds' ) ? ZPREP_Kinds::own_label( $kind ) : ''; // the name in Prep's own list of kinds
		if ( '' !== $own ) {
			return $own;
		}
		$item = self::item_get( $kind );
		if ( is_array( $item ) && ! empty( $item['display_name'] ) ) {
			return (string) $item['display_name'];
		}
		return ucwords( str_replace( array( '_', '-' ), ' ', $kind ) );
	}

	/**
	 * The size a kind is cut at when a note gives it none. Prep's own list of kinds first (its standard size),
	 * then the item's attributes when the catalog has it; else null, and the engine says
	 * that the piece needs its dimensions.
	 *
	 * @param string $kind
	 * @return array{w:float,h:float}|null
	 */
	public static function default_dimensions_for( string $kind ) {
		$blank = class_exists( 'ZPREP_Kinds' ) ? ZPREP_Kinds::blank_for( $kind ) : null;
		if ( $blank ) {
			return $blank;
		}
		$item = self::item_get( $kind );
		if ( is_array( $item ) ) {
			$attr = isset( $item['attributes'] ) && is_array( $item['attributes'] ) ? $item['attributes'] : array();
			$w    = isset( $attr['default_w_in'] ) ? (float) $attr['default_w_in'] : 0.0;
			$h    = isset( $attr['default_h_in'] ) ? (float) $attr['default_h_in'] : 0.0;
			if ( $w > 0 && $h > 0 ) {
				return array( 'w' => $w, 'h' => $h );
			}
		}
		/**
		 * The size of a kind that came with none. None unless this answers.
		 *
		 * @param array|null $dims { w, h } or null.
		 * @param string     $kind
		 */
		$dims = apply_filters( 'zprep_default_dimensions', null, $kind );
		return ( is_array( $dims ) && ! empty( $dims['w'] ) && ! empty( $dims['h'] ) )
			? array( 'w' => (float) $dims['w'], 'h' => (float) $dims['h'] )
			: null;
	}

	/** @return string[] the shapes that come ready-made where the catalog says nothing of the piece (rules.yml prep.cutting.bought_shapes). */
	public static function bought_shapes(): array {
		return self::clean_shapes( self::get( 'bought_shapes', array() ) );
	}

	/**
	 * Is a piece CUT here, or bought ready-made and sent with the order? The catalog says (`attributes.is_fabricated`).
	 *
	 * Where it says nothing, the shapes the business buys (setting `bought_shapes`) are ready-made, and everything else
	 * is cut once it has its dimensions.
	 *
	 * @param string $kind
	 * @param string $shape 'rectangle' | 'circle' | 'half_circle'
	 * @return bool True: cut here. False: ready-made, on no cut sheet.
	 */
	public static function is_cuttable_piece( string $kind, string $shape ): bool {
		$item = self::item_get( $kind );
		if ( is_array( $item ) ) {
			$attr = isset( $item['attributes'] ) && is_array( $item['attributes'] ) ? $item['attributes'] : array();
			if ( array_key_exists( 'is_fabricated', $attr ) ) {
				return (bool) $attr['is_fabricated'];
			}
		}
		$cuttable = ! in_array( $shape, self::bought_shapes(), true );
		return (bool) apply_filters( 'zprep_is_cuttable_piece', $cuttable, $kind, $shape );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * INTERNAL ORDERS — what the shop cuts for itself. What an order may be
	 * for (and the short code each purpose puts in a reference code), the
	 * stock sheet the form starts from, the kinds of piece it offers and what
	 * the material costs are the business's: an administrator sets them on
	 * Prep's settings page, or an Identity Pack does (rules.yml
	 * prep.internal_orders, costs.yml prep.material_cost_per_sq_in). Until
	 * then there is one general purpose, no sheet size and no cost.
	 * ────────────────────────────────────────────────────────────────── */

	const INTERNAL_OPT   = 'zprep_internal_orders';
	const COST_RATES_OPT = 'zprep_material_cost_rates';
	/** How the business names the places pieces go to, as one line the parser is told (Identity Pack rules.yml prep.side_convention). */
	const SIDES_OPT      = 'zprep_side_convention';
	const DEFAULT_SIDES  = 'A side is the number or the letter the note gives it.';

	/** A side convention as stored: one line of at most 300 characters, or '' (Core's line applies). */
	public static function clean_side_convention( $raw ): string {
		$v = is_scalar( $raw ) ? trim( preg_replace( '/\s+/u', ' ', (string) $raw ) ) : '';
		$v = preg_replace( '/[\x00-\x1F\x7F]/u', '', $v );
		return mb_substr( (string) $v, 0, 300 );
	}

	/** The side convention the parser is told: the business's own, else Core's; code may change it (zprep_side_convention filter). */
	public static function side_convention(): string {
		$own   = function_exists( 'get_option' ) ? self::clean_side_convention( get_option( self::SIDES_OPT, '' ) ) : '';
		$sides = '' !== $own ? $own : self::DEFAULT_SIDES;
		$f     = function_exists( 'apply_filters' ) ? apply_filters( 'zprep_side_convention', $sides ) : $sides;
		$f     = self::clean_side_convention( $f );
		return '' !== $f ? $f : self::DEFAULT_SIDES;
	}
	const MAX_PURPOSES   = 20;

	/** The one purpose there is until the business lists its own: key => { label, code }. */
	public static function default_internal_purposes(): array {
		return array(
			'general' => array( 'label' => __( 'Internal use', 'zorderz' ), 'code' => 'GEN' ),
		);
	}

	/** The purpose of a Privacy View account's test order. Kept for those: no business purpose can take this key. */
	const TEST_PURPOSE = 'pv_test';

	/**
	 * Purposes as data: key => { label, code }. A key is a slug; a code is 2 to 6 capital letters or digits (it is the
	 * middle of a reference code); a purpose missing either, or its label, is left out, and a code is used once. A
	 * purpose may also say:
	 *   sizes => 'measured'   the sizes typed on such an order are what was measured, not the pieces themselves: a kind
	 *                         cut from a blank is then cut from it. 'pieces', or nothing, is the other way; any other word
	 *                         is read as 'measured'
	 *   customer => true      it is a customer's job whose paperwork is to follow: never the shop's own use
	 *   counted => false      not the shop's own use: the year-end page lists it apart, outside its totals
	 * Accepts a list of { key, label, code } or a map key => { label, code }. PURE apart from sanitize_key.
	 */
	public static function clean_internal_purposes( $raw ): array {
		$out  = array();
		$used = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$key   = substr( sanitize_key( (string) ( $p['key'] ?? ( is_string( $k ) ? $k : '' ) ) ), 0, 40 );
			$label = trim( strip_tags( (string) ( $p['label'] ?? '' ) ) );
			$code  = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $p['code'] ?? '' ) ) );
			if ( '' === $key || self::TEST_PURPOSE === $key || '' === $label || strlen( $code ) < 2 || strlen( $code ) > 6 || isset( $out[ $key ] ) || isset( $used[ $code ] ) ) {
				continue;
			}
			$used[ $code ] = true;
			$out[ $key ]   = array( 'label' => mb_substr( $label, 0, 60 ), 'code' => $code ) + ( in_array( self::sizes_word( $p['sizes'] ?? '' ), array( '', 'pieces' ), true ) ? array() : array( 'sizes' => 'measured' ) );
			$customer      = isset( $p['customer'] ) && self::says( $p['customer'], true );
			if ( $customer ) {
				$out[ $key ]['customer'] = true;
			}
			if ( $customer || ( isset( $p['counted'] ) && self::says( $p['counted'], false ) ) ) {
				$out[ $key ]['counted'] = false;
			}
			if ( count( $out ) >= self::MAX_PURPOSES ) {
				break;
			}
		}
		return $out;
	}

	/** What a purpose says of its sizes, in lower case; '' for nothing. PURE. */
	private static function sizes_word( $v ): string {
		return is_string( $v ) ? strtolower( trim( $v ) ) : '';
	}

	/** Does a setting plainly say yes ($want true) or no ($want false)? Anything else says neither. PURE. */
	private static function says( $v, bool $want ): bool {
		$v = is_string( $v ) ? strtolower( trim( $v ) ) : $v;
		return in_array( $v, $want ? array( true, 1, '1', 'yes', 'true', 'on' ) : array( false, 0, '0', 'no', 'false', 'off' ), true );
	}

	/** The stored internal-orders settings, cleaned: { purposes, default_sheet }. */
	public static function internal_orders(): array {
		$raw = get_option( self::INTERNAL_OPT, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'purposes'      => self::clean_internal_purposes( $raw['purposes'] ?? array() ),
			'default_sheet' => self::clean_sheet( $raw['default_sheet'] ?? null ),
		);
	}

	/** A stock sheet { w, l } by the engine's one rule, or null. */
	public static function clean_sheet( $sheet ): ?array {
		if ( ! class_exists( 'ZPREP_Engine' ) ) {
			require_once __DIR__ . '/class-zprep-engine.php';
		}
		return ZPREP_Engine::clean_stock_sheet( $sheet );
	}

	/** What an internal order may be for: the business's purposes, else the general one. key => { label, code }. */
	public static function internal_purposes(): array {
		$mine = self::internal_orders()['purposes'];
		$mine = self::clean_internal_purposes( apply_filters( 'zprep_internal_purposes', $mine ) );
		return $mine ? $mine : self::default_internal_purposes();
	}

	/** The stock sheet the internal-order form starts from, or null (the boxes start empty). */
	public static function internal_default_sheet(): ?array {
		return self::clean_sheet( apply_filters( 'zprep_internal_default_sheet', self::internal_orders()['default_sheet'] ) );
	}

	/**
	 * The kinds of piece an internal order may hold: the catalog's kinds for this queue that are cut from stock, those of
	 * Prep's own list, and Custom. slug => label. With an empty catalog and no list: Custom alone.
	 */
	public static function internal_kinds(): array {
		$out = array();
		foreach ( class_exists( 'ZPREP_Kinds' ) ? ZPREP_Kinds::all() : array() as $id => $kind ) {
			if ( self::is_cuttable_piece( (string) $id, 'rectangle' ) ) {
				$out[ (string) $id ] = self::kind_label( (string) $id );
			}
		}
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			$filter  = array();
			$subtype = self::queue_subtype();
			if ( '' !== $subtype ) {
				$filter['subtype'] = $subtype;
			}
			foreach ( ZDZ_Item_Engine::all( $filter ) as $id => $item ) {
				$id = (string) $id;
				if ( 'custom' !== $id && preg_match( '/^[a-z0-9_\-]{1,80}$/', $id ) && self::is_cuttable_piece( $id, 'rectangle' ) ) {
					$out[ $id ] = (string) ( $item['display_name'] ?? self::kind_label( $id ) );
				}
			}
		}
		$out   = (array) apply_filters( 'zprep_internal_kinds', $out );
		$clean = array();
		foreach ( $out as $id => $label ) {
			$id = (string) $id;
			if ( 'custom' !== $id && preg_match( '/^[a-z0-9_\-]{1,80}$/', $id ) && '' !== trim( (string) $label ) ) {
				$clean[ $id ] = (string) $label;
			}
		}
		$clean['custom'] = __( 'Custom', 'zorderz' );
		return $clean;
	}

	/**
	 * Material cost rates as data: colour (or '*' for every colour) => cost per square inch, each over 0 and under
	 * 100. Accepts one number (every colour) or a map colour => number. PURE.
	 */
	public static function clean_cost_rates( $raw ): array {
		if ( is_numeric( $raw ) ) {
			$raw = array( '*' => $raw );
		}
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $color => $rate ) {
			$color = strtolower( trim( (string) $color ) );
			if ( '' === $color || ! preg_match( '/^(\*|[a-z0-9 _\-]{1,32})$/', $color ) || ! is_numeric( $rate ) ) {
				continue;
			}
			$rate = (float) $rate;
			if ( $rate > 0 && $rate < self::rate_max() ) {
				$out[ $color ] = round( $rate, 6 );
			}
		}
		return $out;
	}

	/**
	 * What the cut material costs per square inch in one colour, or 0.0 when the business has not said. Never a
	 * figure worked out here: an order made with no rate on file says so on the year-end page.
	 */
	public static function material_cost_rate( string $color ): float {
		$color = strtolower( trim( $color ) );
		$rates = self::clean_cost_rates( get_option( self::COST_RATES_OPT, array() ) );
		$rate  = $rates[ $color ] ?? ( $rates['*'] ?? 0.0 );
		$rate  = apply_filters( 'zprep_material_cost_rate', $rate, $color );
		$rate  = is_numeric( $rate ) ? (float) $rate : 0.0;
		return ( $rate > 0 && $rate < self::rate_max() ) ? $rate : 0.0;
	}

	/** What a square inch cannot cost: 100 dollars, or as much in a currency with smaller units (10,000 yen). */
	private static function rate_max(): int {
		return 100 * ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money_scale' ) ? (int) ZDZ_Business_Profile::money_scale() : 1 );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Dispositions: every job or piece Prep leaves out, moves or completes is
	 * announced here, so nothing happens unsaid.
	 * ────────────────────────────────────────────────────────────────── */

	public static function disposition( string $code, array $context = array() ): void {
		$context = array_merge( array( 'code' => $code, 'app' => 'prep' ), $context );
		do_action( 'zdz_flow_disposition', $code, $context, get_current_user_id() );
	}
}
