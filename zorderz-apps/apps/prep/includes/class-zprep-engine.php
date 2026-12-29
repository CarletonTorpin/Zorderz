<?php
/**
 * Zorderz Prep: the cut plan. Measurements in, the sheets to cut out: the same measurements always give the same plan.
 *
 * What it asks for:
 *   - the rolls (width, colour, in stock, cost a foot), the rough edge and the longest sheet -> ZPREP_Settings
 *   - a piece's name and usual size, and whether it is cut here or comes ready made -> the catalog, through ZPREP_Settings
 *   - the blank a kind is cut from, and the roll tried first -> ZPREP_Kinds (none set: a piece is cut as noted, and
 *     the table decides the roll)
 *
 * A "kind" is an Item Engine item id (from classification) or the parser's own free token
 * when the catalog is empty; the engine never interprets it, only labels it.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Engine {

	const SHAPE_RECTANGLE   = 'rectangle';
	const SHAPE_CIRCLE      = 'circle';
	const SHAPE_HALF_CIRCLE = 'half_circle';

	/*
	 * WHAT A MEASURED LINE IS (`measure`). Most lines are pieces cut to their size. A line whose long side clears no
	 * roll's sheet cap is a long piece (a run) whose parts are measured later: how it divides is on no note. A run
	 * reserves its material and prints a page saying that its parts are still to be measured. Once someone measures them
	 * (ZPREP_Sections), each part is a section and is cut, in the order it was measured, on one continuous pull.
	 */
	const MEASURE_PIECE   = 'piece';
	const MEASURE_RUN     = 'run';
	const MEASURE_SECTION = 'section';

	/* Work class, derived, never an input: fits a sheet -> the bench; over the cap -> field work (one continuous pull,
	   printed compressed). The same test decides the printed scale. */
	const CLASS_BENCH = 'bench';
	const CLASS_FIELD = 'field';

	/* The table the work is laid on decides the roll when nothing else does: a small one takes the narrowest roll only, a
	   large one the widest first. */
	const TABLE_SMALL = 'small';
	const TABLE_LARGE = 'large';

	/** A stock sheet is at most this many inches on a side (beyond it, a typing slip, not a sheet). */
	const SHEET_MAX_IN = 120;

	private float $rough_edge;
	private float $min_saveable;
	private string $roll_tiebreaker;

	private array $leftover_reservations = array();
	private array $plan_options          = array();
	private array $pack_debug            = array();
	private array $dropped               = array(); // measurements no sheet could take, each named
	private array $runs                  = array(); // areas waiting for a field measurement
	private array $as_cut                = array(); // "kind|W×H" of every piece cut from its blank, not as noted

	/*
	 * STOCK SHEET. Null on a plan that is cut from rolls. A plan cut
	 * from sheets of a stated size (the `stock_sheet` option: { w: whole inches, l: inches }) treats the sheet as a
	 * roll exactly w wide whose page can be no longer than l, with no rough edge: one page is one sheet. Nothing
	 * longer than the sheet becomes a continuous pull (there is no roll to pull from); it is named as dropped.
	 */
	private ?array $sheet = null;

	public function __construct() {
		$this->rough_edge      = ZPREP_Settings::rough_edge_in();
		$this->min_saveable    = ZPREP_Settings::min_saveable_in();
		$this->roll_tiebreaker = ZPREP_Settings::roll_tiebreaker();
	}

	/* ================================================================
	 * PUBLIC — MAIN ENTRY POINT
	 * ================================================================ */
	public function compute_plan( array $measurements, array $options = array() ): array {
		$margin_was = $this->rough_edge;
		try {
			return $this->plan( $measurements, $options );
		} finally {
			// An engine that planned a sheet plans a roll afterwards as if it never had.
			$this->rough_edge = $margin_was;
			$this->sheet         = null;
		}
	}

	private function plan( array $measurements, array $options ): array {
		$this->plan_options = array_merge(
			array(
				'use_leftovers' => false,
				'source_job'    => '',
				'workspace'     => self::TABLE_SMALL,
				'force_roll'    => 0,
				'debug'         => false,
				'stock_sheet'   => null, // array( 'w' => whole inches, 'l' => inches ): cut from sheets, not a roll
			),
			$options
		);
		// A stock sheet, when one is named and sane. A roll's rough edge does not apply to a sheet, and the leftover
		// library (roll strips) is not drawn on. compute_plan() puts the margin back.
		$this->sheet = self::clean_stock_sheet( $this->plan_options['stock_sheet'] );
		if ( $this->sheet ) {
			$this->rough_edge                    = 0.0;
			$this->plan_options['use_leftovers'] = false;
		}
		$this->leftover_reservations = array();
		$this->pack_debug            = array();
		$this->dropped               = array();
		$this->runs                  = array();

		$normalized = array_map( array( $this, 'normalize_measurement' ), $measurements );

		// Runs never become pieces, and sections keep their measured order: neither is batched.
		$cuttable = array();
		$runs     = array();
		$sections = array();
		foreach ( $normalized as $nm ) {
			if ( self::MEASURE_RUN === $nm['measure'] ) {
				$runs[] = $nm;
			} elseif ( self::MEASURE_SECTION === $nm['measure'] ) {
				$sections[] = $nm;
			} else {
				$cuttable[] = $nm;
			}
		}

		if ( ! empty( $this->plan_options['use_leftovers'] ) && class_exists( 'ZPREP_Leftovers' ) ) {
			$cuttable = $this->reserve_leftovers( $cuttable );
		}

		$batches = $this->aggregate_batches( $cuttable );

		$warnings     = array();
		$total_pieces = 0;

		foreach ( $batches as &$batch ) {
			$batch         = $this->cut_from_blank( $batch );
			$batch['plan'] = $this->plan_batch( $batch, $warnings );
			if ( ! empty( $batch['plan']['needs_oversize'] ) ) {
				for ( $i = 0; $i < max( 1, (int) $batch['total_qty'] ); $i++ ) {
					$this->drop(
						array( 'kind' => (string) $batch['kind'], 'label' => $this->fmt_in( (float) $batch['width_in'] ) . '×' . $this->fmt_in( (float) $batch['height_in'] ), 'w' => (float) $batch['width_in'], 'h' => (float) $batch['height_in'] ),
						$this->sheet ? $this->off_sheet_message() : (string) ( $batch['plan']['message'] ?? __( 'No roll can take it.', 'zorderz' ) )
					);
				}
			}
			$total_pieces += (int) ( $batch['total_qty'] ?? 0 );
		}
		unset( $batch );

		// The 2-D packer is the single source of truth for the physical layout; sheet
		// count and material usage derive from the packed pages.
		$pages = $this->compute_nesting_pages( $batches );

		// Measured sections print as continuous pulls; unmeasured runs print a page that says so, and their material is
		// reserved by area so the job's material is the truth, not just its cuttable part.
		foreach ( $this->build_section_pages( $sections ) as $sp ) {
			$pages[] = $sp;
		}
		foreach ( $this->build_run_pages( $runs, $warnings ) as $rp ) {
			$pages[] = $rp;
		}
		$this->runs = $runs;
		foreach ( $sections as $sec ) {
			$total_pieces += max( 0, (int) $sec['qty'] );
		}

		$total_sheets   = count( $pages );
		$linear_in_used = array(); // "{width}_{color}" => inches
		foreach ( $pages as $pg ) {
			$key = $pg['roll_width_in'] . '_' . $pg['color'];
			if ( ! isset( $linear_in_used[ $key ] ) ) {
				$linear_in_used[ $key ] = 0.0;
			}
			$linear_in_used[ $key ] += (float) $pg['sheet_length'];
		}

		$deliverables = $this->build_deliverables( $batches );
		// A run is still work the job owes; flagged not cut so the checklist never reads as "cut this in one pass".
		foreach ( $runs as $r ) {
			if ( null === $r['width_in'] || null === $r['height_in'] ) {
				continue;
			}
			$across         = min( (float) $r['width_in'], (float) $r['height_in'] );
			$along          = max( (float) $r['width_in'], (float) $r['height_in'] );
			$deliverables[] = array(
				'label'            => $this->kind_label( (string) $r['kind'], __( 'Long run', 'zorderz' ) ),
				'customer_install' => (bool) $r['customer_install'],
				'not_cut'          => true,
				'is_run'           => true,
				'not_cut_reason'   => __( 'Waiting to be measured. Enter each panel in Prep to make the cut sheet.', 'zorderz' ),
				'qty'              => max( 1, (int) $r['qty'] ),
				'dimensions'       => array( $this->fmt_in( $along ) . '" × ' . $this->fmt_in( $across ) . '"' => max( 1, (int) $r['qty'] ) ),
				'color_mix'        => array( $r['color'] => max( 1, (int) $r['qty'] ) ),
				'measure'          => self::MEASURE_RUN,
				'run_key'          => (string) $r['run_key'],
			);
		}
		$leftover_deliverables = $this->build_leftover_deliverables();
		$material_cost         = $this->sheet ? $this->sheet_summary( $pages ) : $this->cost_summary( $linear_in_used );
		$leftover_savings      = $this->summarize_leftover_savings();

		if ( ! empty( $leftover_savings['summary_line'] ) ) {
			array_unshift( $warnings, $leftover_savings['summary_line'] );
		}

		$out = array(
			'summary'       => array(
				'total_pieces' => $total_pieces,
				'batch_count'  => count( $batches ),
				'total_sheets' => $total_sheets,
			),
			'batches'       => array_values( $batches ),
			'pages'         => $pages,
			'deliverables'  => $deliverables,
			'material_cost' => $material_cost,
			'warnings'      => $warnings,
			// What was placed plus what is named here equals what was measured: on a sound plan this stays empty.
			'dropped'       => array_values( $this->dropped ),
			'runs'          => array_values( $this->runs ),
		);
		foreach ( $this->dropped as $d ) {
			/* translators: 1: piece, 2: why. */
			$out['warnings'][] = sprintf( __( 'NOT ON ANY SHEET: %1$s. %2$s', 'zorderz' ), $d['label'], $d['message'] );
		}

		if ( ! empty( $this->plan_options['debug'] ) ) {
			$out['debug'] = array(
				'version'    => ZPREP_VERSION,
				'workspace'  => $this->plan_options['workspace'],
				'force_roll' => (int) $this->plan_options['force_roll'],
				'groups'     => $this->pack_debug,
			);
		}

		if ( ! empty( $leftover_deliverables ) ) {
			$out['leftover_deliverables'] = $leftover_deliverables;
		}
		if ( ! empty( $this->leftover_reservations ) ) {
			$out['leftover_reservations'] = array_values( $this->leftover_reservations );
		}
		if ( ! empty( $leftover_savings['used_count'] ) ) {
			$out['leftover_savings'] = $leftover_savings;
		}
		if ( $this->sheet ) {
			$out['stock_sheet'] = $this->sheet; // the screen words a sheet plan as sheets, not feet of roll
		}

		return $out;
	}

	/**
	 * A stock sheet from plan options, or null: { w: whole inches, l: inches to the half }, each from 1 to
	 * SHEET_MAX_IN, with w the shorter side. The one rule for what a sheet is.
	 *
	 * The shorter side is the width, whichever way round it was given: the packer lays a turned piece with its long
	 * side along the length, so on a sheet given wider than it is long a piece that plainly fits would be refused. A
	 * sheet has no "across" and "along" of its own. The width is cut down to a whole inch (a roll width is a whole
	 * number) and the length to a half inch: never rounded up, so nothing is planned past the real edge. PURE.
	 */
	public static function clean_stock_sheet( $sheet ): ?array {
		if ( ! is_array( $sheet ) || ! isset( $sheet['w'], $sheet['l'] ) || ! is_numeric( $sheet['w'] ) || ! is_numeric( $sheet['l'] ) ) {
			return null;
		}
		$a = (float) $sheet['w'];
		$b = (float) $sheet['l'];
		if ( $a > $b ) {
			$t = $a;
			$a = $b;
			$b = $t;
		}
		$w = (int) floor( $a + 1e-9 );
		$l = floor( $b * 2 + 1e-9 ) / 2;
		if ( $w < 1 || $l < 1 || $w > self::SHEET_MAX_IN || $l > self::SHEET_MAX_IN ) {
			return null;
		}
		return array( 'w' => $w, 'l' => (float) $l );
	}

	/** Why a piece is not on a sheet plan: it does not come out of the sheet. */
	private function off_sheet_message(): string {
		return sprintf(
			/* translators: 1: sheet width, 2: sheet length (inches). */
			__( 'It does not come out of a %1$s" x %2$s" sheet. Cut it from a roll.', 'zorderz' ),
			$this->fmt_in( (float) $this->sheet['w'] ),
			$this->fmt_in( (float) $this->sheet['l'] )
		);
	}

	/**
	 * The Material table of a sheet plan: how many sheets of each colour, never feet of a roll and never a roll
	 * price (a sheet has neither). The same row shape as cost_summary() plus `sheets` and `sq_ft`.
	 */
	private function sheet_summary( array $pages ): array {
		$n = array();
		foreach ( $pages as $pg ) {
			if ( empty( $pg['stock_sheet'] ) ) {
				continue;
			}
			$c       = (string) $pg['color'];
			$n[ $c ] = ( $n[ $c ] ?? 0 ) + 1;
		}
		ksort( $n );
		$w     = (int) $this->sheet['w'];
		$l     = (float) $this->sheet['l'];
		$rolls = array();
		foreach ( $n as $color => $count ) {
			$rolls[] = array(
				/* translators: 1: sheet width, 2: sheet length (inches), 3: colour. */
				'label'  => sprintf( __( '%1$s" x %2$s" sheet · %3$s', 'zorderz' ), $this->fmt_in( (float) $w ), $this->fmt_in( $l ), ucfirst( $color ) ),
				'feet'   => round( $count * $l / 12.0, 2 ),
				'cost'   => 0.0,
				'width'  => $w,
				'color'  => $color,
				'sheets' => $count,
				'sq_ft'  => round( $count * $w * $l / 144.0, 1 ),
			);
		}
		return array( 'rolls' => $rolls, 'total' => 0.0 );
	}

	/* ================================================================
	 * NESTING PAGES (true 2-D bin packing)
	 * ================================================================ */
	public function compute_nesting_pages( array $batches ): array {
		if ( ! class_exists( 'ZPREP_Nesting' ) ) {
			require_once __DIR__ . '/class-zprep-nesting.php';
		}

		$groups       = array();
		$this->as_cut = array();

		foreach ( $batches as $batch ) {
			$plan = $batch['plan'] ?? array();
			if ( empty( $plan['sheets'] ) ) {
				continue; // needs_dimensions / oversize / not-cut -> skip (warned elsewhere).
			}

			$color     = $batch['color'];
			$is_square = ( ( $batch['shape'] ?? '' ) === self::SHAPE_HALF_CIRCLE );

			list( $piece_w, $piece_h, $label ) = $this->piece_geometry_for_batch( $batch, $plan );
			if ( $piece_w <= 0 || $piece_h <= 0 ) {
				continue;
			}
			if ( ! empty( $batch['as_cut'] ) ) {
				$this->as_cut[ ( $batch['kind'] ?? 'custom' ) . '|' . $label ] = true;
			}

			$roll_w   = $this->roll_for_group( $color, $piece_w, $piece_h );
			if ( $roll_w <= 0 ) {
				continue; // no available roll for this colour.
			}
			$roll_key = $roll_w . '_' . $color . ( $is_square ? '_sq' : '' );

			if ( ! isset( $groups[ $roll_key ] ) ) {
				$groups[ $roll_key ] = array(
					'roll_width_in' => $roll_w,
					'color'         => $color,
					'is_square'     => $is_square,
					'pieces'        => array(),
				);
			}

			$qty   = (int) ( $batch['total_qty'] ?? 0 );
			$count = $is_square ? (int) ceil( $qty / 2 ) : $qty;

			for ( $i = 0; $i < $count; $i++ ) {
				$groups[ $roll_key ]['pieces'][] = array(
					'w'         => $piece_w,
					'h'         => $piece_h,
					'label'     => $label,
					'kind'      => $batch['kind'] ?? 'custom',
					'color'     => $color,
					'rotatable' => ! $is_square,
				);
			}
		}

		$pages = array();
		foreach ( $groups as $group ) {
			$roll_w  = $group['roll_width_in'];
			$color   = $group['color'];
			$gm      = $this->rough_edge;
			$max_len = $this->max_page_length( (int) $roll_w );

			// Pieces at or under the sheet cap go to the packer; a piece over it is a continuous pull
			// printed on its own page; one too wide for the roll is named, never swallowed.
			list( $normal, $oversize, $too_wide ) = $this->split_by_length( $group['pieces'], (int) $roll_w, $gm, $max_len );
			foreach ( $too_wide as $p ) {
				$this->drop( $p, $this->sheet ? $this->off_sheet_message() : sprintf( __( 'It is wider than the %d" roll can take.', 'zorderz' ), (int) $roll_w ) );
			}
			if ( $this->sheet ) {
				// A sheet cannot be pulled longer. A piece over its length is named, never laid out.
				foreach ( $oversize as $p ) {
					$this->drop( $p, $this->off_sheet_message() );
				}
				$oversize = array();
			}
			foreach ( $this->emit_run_pages( (int) $roll_w, $color, $gm, $oversize ) as $rp ) {
				$pages[] = $rp;
			}
			if ( empty( $normal ) ) {
				continue;
			}
			$packer = new ZPREP_Nesting( $roll_w, $gm, $max_len );
			$packed = $packer->pack( $normal );
			// What the packer was handed and did not place is named: a piece never leaves a plan unnoticed.
			if ( method_exists( $packer, 'get_dropped' ) ) {
				foreach ( (array) $packer->get_dropped() as $d ) {
					$this->drop( (array) $d, (string) ( $d['message'] ?? __( 'The layout left this piece off its sheets. Lay it out by hand, and report it to an administrator.', 'zorderz' ) ) );
				}
			}

			$gd          = $packer->get_debug();
			$gd['group'] = $roll_w . '" ' . $color;
			$this->pack_debug[] = $gd;

			foreach ( $packed as $pp ) {
				$deliverables = array();
				foreach ( $pp['deliverables'] as $d ) {
					$deliverables[] = array(
						'label' => $this->kind_label_from_piece( $d, $group ),
						'qty'   => (int) $d['qty'],
						'dims'  => $this->dims_from_piece_label( $d['label'] ),
						'color' => $color,
					) + $this->as_cut_mark( (string) ( $d['kind'] ?? '' ), (string) $d['label'] );
				}
				$pages[] = $this->emit_nesting_page( $roll_w, $color, $gm, (float) $pp['used_len'], $pp['pieces'], $deliverables );
			}
		}

		return array_values( $pages );
	}

	/**
	 * A single piece's cut geometry + display label. Half-circle pieces are cut as a
	 * square (each square yields two half-circles), as wide as the piece.
	 *
	 * @return array [ piece_w, piece_h, label ]
	 */
	private function piece_geometry_for_batch( array $batch, array $plan ): array {
		if ( ( $batch['shape'] ?? '' ) === self::SHAPE_HALF_CIRCLE ) {
			$sq = $this->half_square_dim( $batch );
			if ( ! empty( $plan['sheets'][0]['swath_width_in'] ) ) {
				$sq = (float) $plan['sheets'][0]['swath_width_in'];
			}
			return array( $sq, $sq, $this->fmt_in( $sq ) . '×' . $this->fmt_in( $sq ) );
		}
		$w     = (float) ( $batch['width_in'] ?? 0 );
		$h     = (float) ( $batch['height_in'] ?? 0 );
		$label = $this->fmt_in( $w ) . '×' . $this->fmt_in( $h );
		return array( $w, $h, $label );
	}

	/** The side of the square two half-circle pieces are cut from: the piece's width, else its kind's usual one, else the one in the settings; 0 when none is known. */
	private function half_square_dim( array $batch ): float {
		$w = (float) ( $batch['width_in'] ?? 0 );
		if ( $w > 0 ) {
			return $w;
		}
		$dims = ZPREP_Settings::default_dimensions_for( (string) ( $batch['kind'] ?? '' ) );
		if ( is_array( $dims ) && $dims['w'] > 0 ) {
			return (float) $dims['w'];
		}
		return max( 0.0, (float) apply_filters( 'zprep_half_square_default_in', (float) ZPREP_Settings::get( 'half_blank_in', 0 ), $batch ) );
	}

	/**
	 * The rolls that may take work this wide. Bench work: the bench's eligible rolls (the table decides what sheet a
	 * person can handle; a piece they cannot take is named, never moved to a roll nobody chose). Field work (a run or
	 * its sections, which are not laid out on the table): when none of those is wide enough and nobody forced a roll,
	 * the narrowest roll the shop stocks that is.
	 */
	private function rolls_that_take( string $color, float $short, bool $field = false ): array {
		$eligible = $this->eligible_rolls( $color );
		foreach ( $eligible as $r ) {
			if ( $short <= ( $r - $this->rough_edge ) + 1e-6 ) {
				return $eligible;
			}
		}
		if ( ! $field || $this->sheet || (int) ( $this->plan_options['force_roll'] ?? 0 ) > 0 ) {
			return $eligible; // what these cannot take is named as dropped
		}
		$stock = ZPREP_Settings::roll_widths_for_color( $color );
		sort( $stock );
		foreach ( $stock as $r ) {
			if ( $short <= ( $r - $this->rough_edge ) + 1e-6 ) {
				return array( (int) $r );
			}
		}
		return $eligible;
	}

	/**
	 * The one roll width for a packing group. A roll counts as a fit only when the piece clears both its usable width
	 * and its sheet cap; failing that, the first roll wide enough for it (the long-pull path); failing that, the
	 * widest candidate (and the piece is named as dropped).
	 */
	private function roll_for_group( string $color, float $piece_w, float $piece_h, bool $field = false ): int {
		$short      = min( $piece_w, $piece_h );
		$long       = max( $piece_w, $piece_h );
		$candidates = $this->rolls_that_take( $color, $short, $field );
		if ( empty( $candidates ) ) {
			return 0;
		}
		// A roll tried first is tried first for a piece. Work that is pulled off the roll (a run, a section, a piece no
		// sheet takes whole) goes to the narrowest roll that carries it: off a wide one, the rest of its width is waste.
		$first = $this->first_roll( $color ) > 0;
		if ( $first && $field ) {
			sort( $candidates );
		}
		foreach ( $candidates as $roll_w ) {
			if ( $short <= ( $roll_w - $this->rough_edge ) + 1e-6 && $long <= $this->max_page_length( (int) $roll_w ) + 1e-6 ) {
				return (int) $roll_w;
			}
		}
		if ( $first ) {
			sort( $candidates );
		}
		foreach ( $candidates as $roll_w ) {
			if ( $short <= ( $roll_w - $this->rough_edge ) + 1e-6 ) {
				return (int) $roll_w;
			}
		}
		return (int) ( max( $candidates ) ?: 0 );
	}

	/** Map a packed-deliverable record back to a human kind label (from the Item Engine). */
	private function kind_label_from_piece( array $deliverable, array $group ): string {
		if ( ! empty( $group['is_square'] ) ) {
			return $this->kind_label( (string) ( $deliverable['kind'] ?? '' ), __( 'Half piece', 'zorderz' ) );
		}
		$kind = (string) ( $deliverable['kind'] ?? '' );
		return $this->kind_label( $kind, __( 'Piece', 'zorderz' ) );
	}

	/** Turn a "W×H" label into the bracketed dims string the UI shows. */
	private function dims_from_piece_label( string $label ): string {
		$parts = preg_split( '/\s*[x×]\s*/u', $label );
		if ( count( $parts ) === 2 ) {
			return $parts[0] . '" × ' . $parts[1] . '"';
		}
		return '';
	}

	/** Build one nesting page record from accumulated pieces. */
	private function emit_nesting_page( int $roll_w, string $color, float $gm, float $raw_length, array $pieces, array $deliverables ): array {
		$sheet_length = ceil( $raw_length * 2 ) / 2; // round up to nearest 0.5"
		$linear_ft    = $sheet_length / 12.0;
		$cost_per_ft  = ZPREP_Settings::roll_cost_per_ft( $roll_w, $color );
		$cost         = round( $linear_ft * $cost_per_ft, 2 );

		$usable_w        = $roll_w - $gm;
		$max_piece_right = 0;
		foreach ( $pieces as $p ) {
			$max_piece_right = max( $max_piece_right, $p['x'] + $p['w'] );
		}
		$leftover_strip    = round( max( 0, $usable_w - $max_piece_right ), 2 );
		$leftover_saveable = ( $leftover_strip >= $this->min_saveable && $sheet_length >= $this->min_saveable );

		if ( $this->sheet ) {
			// One page is one sheet: its length is the sheet's, whatever the pieces reach to; it has no roll price,
			// and its offcut is not logged into the roll-strip library.
			$sheet_length = (float) $this->sheet['l'];
			return array(
				'roll_key'          => $roll_w . '_' . $color,
				'roll_width_in'     => $roll_w,
				'color'             => $color,
				'sheet_length'      => round( $sheet_length, 2 ),
				'sheet_length_in'   => round( $sheet_length, 2 ),
				'max_length_in'     => $sheet_length,
				'linear_feet'       => round( $sheet_length / 12.0, 2 ),
				'cost'              => 0.0,
				'pieces'            => $pieces,
				'piece_count'       => count( $pieces ),
				'deliverables'      => $deliverables,
				'leftover_strip'    => $leftover_strip,
				'leftover_in'       => $leftover_strip,
				'leftover_saveable' => false,
				'rough_edge'     => 0.0,
				'stock_sheet'       => $this->sheet,
			);
		}

		return array(
			'roll_key'          => $roll_w . '_' . $color,
			'roll_width_in'     => $roll_w,
			'color'             => $color,
			'sheet_length'      => round( $sheet_length, 2 ),
			'sheet_length_in'   => round( $sheet_length, 2 ),
			'max_length_in'     => $this->max_page_length( $roll_w ), // how long a person may make it when they move its pieces
			'linear_feet'       => round( $linear_ft, 2 ),
			'cost'              => $cost,
			'pieces'            => $pieces,
			'piece_count'       => count( $pieces ),
			'deliverables'      => $deliverables,
			'leftover_strip'    => $leftover_strip,
			'leftover_in'       => $leftover_strip,
			'leftover_saveable' => $leftover_saveable,
			'rough_edge'     => $gm,
		);
	}

	/* ================================================================
	 * RESERVE LEFTOVERS
	 * ================================================================ */
	private function reserve_leftovers( array $normalized ): array {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$out     = array();
		foreach ( $normalized as $m ) {
			if ( ( $m['shape'] ?? 'rectangle' ) === self::SHAPE_HALF_CIRCLE ) {
				$out[] = $m;
				continue;
			}
			$cut = $this->cut_from_blank( $m );
			$w   = $cut['width_in'] ?? null;
			$h   = $cut['height_in'] ?? null;
			if ( null === $w || null === $h || $m['qty'] <= 0 ) {
				$out[] = $m;
				continue;
			}
			$piece_short = min( (float) $w, (float) $h );
			$piece_long  = max( (float) $w, (float) $h );
			$remaining   = (int) $m['qty'];

			while ( $remaining > 0 ) {
				$cands = ZPREP_Leftovers::find_candidates( $m['color'], $piece_short, $piece_long );
				if ( empty( $cands ) ) {
					break;
				}
				$won = false;
				foreach ( $cands as $cand ) {
					if ( ZPREP_Leftovers::reserve( (int) $cand['id'], $user_id ) ) {
						$this->leftover_reservations[ (int) $cand['id'] ] = array(
							'leftover_id' => (int) $cand['id'],
							'material'    => $cand['material'],
							'width_in'    => (float) $cand['width_in'],
							'length_in'   => (float) $cand['length_in'],
							'source_job'  => (string) ( $cand['source_job'] ?? '' ),
							'covers'      => array(
								'kind'    => $m['kind'],
								'piece_w' => (float) $w,
								'piece_h' => (float) $h,
								'side'    => $m['side'] ?? '',
							),
						);
						--$remaining;
						$won = true;
						break;
					}
				}
				if ( ! $won ) {
					break;
				}
			}
			if ( $remaining < $m['qty'] ) {
				$m['qty'] = $remaining;
			}
			if ( $m['qty'] > 0 ) {
				$out[] = $m;
			}
		}
		return $out;
	}

	private function build_leftover_deliverables(): array {
		if ( empty( $this->leftover_reservations ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->leftover_reservations as $r ) {
			$label = $this->kind_label( (string) ( $r['covers']['kind'] ?? '' ), __( 'Piece', 'zorderz' ) );
			$key   = $label . '|leftover';
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array( 'label' => $label, 'qty' => 0, 'from_leftover' => true, 'pieces' => array() );
			}
			++$out[ $key ]['qty'];
			$out[ $key ]['pieces'][] = array(
				'leftover_id' => $r['leftover_id'],
				'source_job'  => $r['source_job'],
				'width_in'    => $r['width_in'],
				'length_in'   => $r['length_in'],
				'piece_w'     => $r['covers']['piece_w'],
				'piece_h'     => $r['covers']['piece_h'],
			);
		}
		return array_values( $out );
	}

	private function summarize_leftover_savings(): array {
		if ( empty( $this->leftover_reservations ) ) {
			return array( 'used_count' => 0, 'by_material' => array(), 'summary_line' => '' );
		}
		$used_count  = count( $this->leftover_reservations );
		$by_material = array();
		foreach ( $this->leftover_reservations as $r ) {
			$mat        = (string) ( $r['material'] ?? '' );
			$feet_saved = ( max( $r['covers']['piece_w'], $r['covers']['piece_h'] ) ) / 12.0;
			if ( ! isset( $by_material[ $mat ] ) ) {
				$by_material[ $mat ] = array( 'count' => 0, 'feet_saved' => 0.0 );
			}
			++$by_material[ $mat ]['count'];
			$by_material[ $mat ]['feet_saved'] += $feet_saved;
		}
		$parts = array();
		foreach ( $by_material as $mat => $info ) {
			$parts[] = sprintf( '%.1f ft of %s', $info['feet_saved'], $mat );
		}
		return array(
			'used_count'   => $used_count,
			'by_material'  => $by_material,
			'summary_line' => sprintf(
				/* translators: 1: count, 2: plural s, 3: material breakdown. */
				__( 'Used %1$d leftover piece%2$s (saved %3$s).', 'zorderz' ),
				$used_count,
				1 === $used_count ? '' : 's',
				implode( ' + ', $parts )
			),
		);
	}

	/* ================================================================
	 * NORMALIZE
	 * ================================================================ */
	private function normalize_measurement( array $m ): array {
		$kind  = (string) ( $m['kind'] ?? 'custom' );
		$qty   = max( 0, (int) ( $m['qty'] ?? 0 ) );
		$w     = ( isset( $m['width_in'] ) && '' !== $m['width_in'] && null !== $m['width_in'] ) ? (float) $m['width_in'] : null;
		$h     = ( isset( $m['height_in'] ) && '' !== $m['height_in'] && null !== $m['height_in'] ) ? (float) $m['height_in'] : null;
		// A size of nothing (0, less than 0, or text that is not a number) is no size: the piece is flagged as
		// needing its dimensions, like one whose size was left blank. It is never laid out at nothing.
		if ( null !== $w && $w <= 0 ) {
			$w = null;
		}
		if ( null !== $h && $h <= 0 ) {
			$h = null;
		}
		$shape = $m['shape'] ?? self::SHAPE_RECTANGLE;
		$valid_colors = ZPREP_Settings::roll_colors();
		$color = strtolower( (string) ( $m['color'] ?? '' ) );
		if ( ! in_array( $color, $valid_colors, true ) ) {
			$color = ZPREP_Settings::default_color();
		}
		$side = (string) ( $m['side'] ?? '' );
		$ci   = ! empty( $m['customer_install'] );

		if ( self::SHAPE_CIRCLE === $shape && $w && ! $h ) {
			$h = $w;
		}
		if ( self::SHAPE_CIRCLE === $shape && ! $w && $h ) {
			$w = $h;
		}

		// A kind with no size may have a usual one; without one it stays empty, and plan_batch() says that it needs its
		// dimensions.
		$standard = 'standard' === ( $m['size_source'] ?? '' ); // the review screen filled the shop's standard size in
		if ( self::SHAPE_HALF_CIRCLE !== $shape && self::SHAPE_CIRCLE !== $shape && null === $w && null === $h ) {
			$dims = ZPREP_Settings::default_dimensions_for( $kind );
			if ( is_array( $dims ) ) {
				$w        = (float) $dims['w'];
				$h        = (float) $dims['h'];
				$standard = true;
			}
		}
		// What a kind cut from a blank needs known of each row: a standard size is not one anybody measured, and a row a
		// person typed as the piece itself is cut as typed. No other row carries a mark.
		$marks = array();
		if ( class_exists( 'ZPREP_Kinds' ) && ZPREP_Kinds::from_blank( $kind ) ) {
			$marks = array_filter( array( 'size_standard' => $standard, 'as_typed' => ! empty( $m['as_typed'] ) ) );
		}

		return array(
			'kind'             => $kind,
			'measure'          => $this->measure_of( $m, $w, $h, $shape, $color ),
			'run_key'          => substr( (string) ( $m['run_key'] ?? '' ), 0, 40 ),
			'qty'              => $qty,
			'width_in'         => $w,
			'height_in'        => $h,
			'shape'            => $shape,
			'color'            => $color,
			'side'             => $side,
			'source_line'      => (string) ( $m['source_line'] ?? '' ),
			'customer_install' => $ci,
			'notes'            => (string) ( $m['notes'] ?? '' ),
		) + $marks;
	}

	/**
	 * A piece, a run or a section. A caller that measured the parts says `section`; one that knows it sold a length
	 * may say `run`. Otherwise: a rectangle whose short side some roll can take but whose long side clears no roll's
	 * sheet cap is a run (too LONG, never too WIDE: a piece wider than every roll stays a piece and is named as
	 * dropped). The test runs over every roll the shop stocks in that colour, not the ones this bench and override
	 * allow, so a toggle never changes what a measurement is.
	 */
	private function measure_of( array $m, ?float $w, ?float $h, string $shape, string $color ): string {
		$said = strtolower( (string) ( $m['measure'] ?? '' ) );
		if ( in_array( $said, array( self::MEASURE_PIECE, self::MEASURE_RUN, self::MEASURE_SECTION ), true ) ) {
			return $said;
		}
		if ( null === $w || null === $h || self::SHAPE_RECTANGLE !== $shape ) {
			return self::MEASURE_PIECE;
		}
		// On a stock-sheet plan nothing is a run: a run is pulled from a roll, and a sheet has an end. A piece that does
		// not come out of the sheet stays a piece and is named as dropped. (A sheet as wide as a stocked roll must not
		// borrow that roll's rule and file an ordinary piece as waiting for its parts to be measured.)
		if ( $this->sheet ) {
			return self::MEASURE_PIECE;
		}
		return self::classify( (float) $w, (float) $h, ZPREP_Settings::roll_widths_for_color( $color ), $this->rough_edge, array( 'ZPREP_Settings', 'max_page_length_in' ) );
	}

	/**
	 * PURE: piece or run for a W×H rectangle against the stocked roll widths. $cap is callable( int $roll_w ) => the
	 * longest sheet that roll prints.
	 */
	public static function classify( float $w, float $h, array $widths, float $margin, callable $cap ): string {
		$long       = max( $w, $h );
		$short      = min( $w, $h );
		$fits_width = false;
		foreach ( $widths as $roll_w ) {
			if ( $short > ( (float) $roll_w - $margin ) + 1e-6 ) {
				continue;
			}
			$fits_width = true;
			if ( $long <= (float) call_user_func( $cap, (int) $roll_w ) + 1e-6 ) {
				return self::MEASURE_PIECE;
			}
		}
		return $fits_width ? self::MEASURE_RUN : self::MEASURE_PIECE;
	}

	/** Name a measurement no sheet could take. */
	private function drop( array $p, string $why ): void {
		$label           = (string) ( $p['label'] ?? '' );
		$kind            = (string) ( $p['kind'] ?? '' );
		$this->dropped[] = array(
			'label'   => trim( $this->kind_label( $kind, __( 'Piece', 'zorderz' ) ) . ( '' !== $label ? ' (' . $label . ')' : '' ) ),
			'kind'    => $kind,
			'w'       => (float) ( $p['w'] ?? 0 ),
			'h'       => (float) ( $p['h'] ?? 0 ),
			'message' => $why,
		);
	}

	/* ================================================================
	 * LONG WORK: split, then emit as a continuous pull
	 * ================================================================ */

	/**
	 * Partition a packing group into bench work, field work and pieces too wide for the roll. A piece is field work
	 * when its long side is over the sheet cap and its short side fits the roll: it needs the compressed sheet for the
	 * same reason it is left to the field. PURE.
	 *
	 * @return array{0: array, 1: array, 2: array} [ bench, field, too_wide ]
	 */
	public static function split_by_length( array $pieces, int $roll_w, float $gm, float $max_len ): array {
		$usable = $roll_w - $gm;
		$bench  = array();
		$field  = array();
		$wide   = array();
		foreach ( $pieces as $p ) {
			$short = min( (float) $p['w'], (float) $p['h'] );
			$long  = max( (float) $p['w'], (float) $p['h'] );
			if ( $short > $usable + 1e-6 ) {
				$wide[] = $p;
			} elseif ( $long > $max_len + 1e-6 ) {
				$p['work_class'] = self::CLASS_FIELD;
				$field[]         = $p;
			} else {
				$p['work_class'] = self::CLASS_BENCH;
				$bench[]         = $p;
			}
		}
		return array( $bench, $field, $wide );
	}

	/**
	 * Place a run's pieces along one pull, in the order given: across the roll the short side, along it the long side;
	 * the tape marks are cumulative from the same end (a tape does not re-zero, so an error costs its own piece only).
	 * PURE.
	 *
	 * @return array{placed:array,crosscuts:array,length:float,widest:float}
	 */
	public static function lay_run( array $pieces, float $usable_w ): array {
		$placed    = array();
		$crosscuts = array();
		$cursor    = 0.0;
		$widest    = 0.0;
		foreach ( $pieces as $p ) {
			$across = min( (float) $p['w'], (float) $p['h'] );
			$along  = max( (float) $p['w'], (float) $p['h'] );
			if ( $across > $usable_w + 1e-6 ) {
				continue;
			}
			$placed[]    = array(
				'x'     => 0.0,
				'y'     => round( $cursor, 3 ),
				'w'     => round( $across, 3 ),
				'h'     => round( $along, 3 ),
				'label' => (string) ( $p['label'] ?? '' ),
				'kind'  => (string) ( $p['kind'] ?? '' ),
			);
			$cursor     += $along;
			$widest      = max( $widest, $across );
			$crosscuts[] = array( 'at_in' => round( $cursor, 2 ), 'piece' => round( $along, 2 ), 'label' => (string) ( $p['label'] ?? '' ) );
		}
		return array( 'placed' => $placed, 'crosscuts' => $crosscuts, 'length' => $cursor, 'widest' => $widest );
	}

	/**
	 * One page per run (one pull of the roll, cut to the width of its widest part, then across at the tape marks), never
	 * a sheet per part. Two runs are two pulls. Pieces keep their measured order.
	 */
	private function emit_run_pages( int $roll_w, string $color, float $gm, array $pieces ): array {
		if ( empty( $pieces ) ) {
			return array();
		}
		$by_run = array();
		foreach ( $pieces as $p ) {
			$by_run[ (string) ( $p['run_key'] ?? '' ) ][] = $p;
		}
		$out = array();
		foreach ( $by_run as $run_key => $list ) {
			$lay = self::lay_run( $list, $roll_w - $gm );
			if ( empty( $lay['placed'] ) ) {
				continue;
			}
			$deliv = array();
			foreach ( $lay['placed'] as $pl ) {
				$k = $pl['kind'] . '|' . $pl['label'];
				if ( ! isset( $deliv[ $k ] ) ) {
					$deliv[ $k ] = array( 'label' => $this->kind_label( $pl['kind'], __( 'Panel', 'zorderz' ) ), 'qty' => 0, 'dims' => $this->dims_from_piece_label( $pl['label'] ), 'color' => $color ) + $this->as_cut_mark( (string) $pl['kind'], (string) $pl['label'] );
				}
				$deliv[ $k ]['qty']++;
			}
			$page               = $this->emit_nesting_page( $roll_w, $color, $gm, $lay['length'], $lay['placed'], array_values( $deliv ) );
			$page['compressed'] = true;
			$page['work_class'] = self::CLASS_FIELD;
			$page['run_key']    = (string) $run_key;
			$page['crosscuts']  = $lay['crosscuts'];
			$page['trim_to_in'] = round( $lay['widest'], 2 );
			$out[]              = $page;
		}
		return $out;
	}

	/**
	 * Measured sections: every part of a run stays on its run's pull whatever its own length (a short part splits off
	 * into a sheet of its own otherwise, and the shop cuts twice what is one pull).
	 */
	private function build_section_pages( array $sections ): array {
		$groups = array();
		foreach ( $sections as $m ) {
			if ( null === $m['width_in'] || null === $m['height_in'] ) {
				continue;
			}
			$across = min( (float) $m['width_in'], (float) $m['height_in'] );
			$along  = max( (float) $m['width_in'], (float) $m['height_in'] );
			$roll_w = $this->roll_for_group( $m['color'], $across, $across, true );
			if ( $roll_w <= 0 ) {
				$this->drop( array( 'kind' => $m['kind'], 'label' => $this->fmt_in( $across ) . '×' . $this->fmt_in( $along ), 'w' => $across, 'h' => $along ), ZPREP_Settings::no_roll_message() );
				continue;
			}
			$gkey = $roll_w . '_' . $m['color'] . '_' . $m['run_key'];
			if ( ! isset( $groups[ $gkey ] ) ) {
				$groups[ $gkey ] = array( 'roll_w' => $roll_w, 'color' => $m['color'], 'pieces' => array() );
			}
			for ( $i = 0; $i < max( 1, (int) $m['qty'] ); $i++ ) { // a "x2" panel stays where the tape found it
				$groups[ $gkey ]['pieces'][] = array(
					'w'          => $across,
					'h'          => $along,
					'label'      => $this->fmt_in( $across ) . '×' . $this->fmt_in( $along ),
					'kind'       => (string) $m['kind'],
					'run_key'    => (string) $m['run_key'],
					'work_class' => self::CLASS_FIELD,
				);
			}
		}
		$out = array();
		foreach ( $groups as $g ) {
			$usable = $g['roll_w'] - $this->rough_edge;
			foreach ( $g['pieces'] as $p ) {
				if ( min( $p['w'], $p['h'] ) > $usable + 1e-6 ) {
					$this->drop( $p, sprintf( __( 'It is wider than the %d" roll can take.', 'zorderz' ), (int) $g['roll_w'] ) );
				}
			}
			foreach ( $this->emit_run_pages( (int) $g['roll_w'], $g['color'], $this->rough_edge, $g['pieces'] ) as $pg ) {
				$out[] = $pg;
			}
		}
		return $out;
	}

	/**
	 * Unmeasured runs: zero cut pieces, real material. The page says a field measurement is needed instead of
	 * pretending to be a cut plan, and its length still counts in the job's material.
	 */
	private function build_run_pages( array $runs, array &$warnings ): array {
		$out = array();
		foreach ( $runs as $r ) {
			$label = $this->kind_label( (string) $r['kind'], __( 'Long run', 'zorderz' ) );
			if ( null === $r['width_in'] || null === $r['height_in'] ) {
				/* translators: %s: line. */
				$warnings[] = sprintf( __( '"%s" is an area with no size: it cannot be planned.', 'zorderz' ), $label );
				continue;
			}
			$qty    = max( 1, (int) $r['qty'] );
			$across = min( (float) $r['width_in'], (float) $r['height_in'] );
			$along  = max( (float) $r['width_in'], (float) $r['height_in'] );
			$roll_w = $this->roll_for_group( $r['color'], $across, $across, true );
			if ( $roll_w <= 0 ) {
				$warnings[] = '"' . $label . '": ' . ZPREP_Settings::no_roll_message();
				continue;
			}
			$total = $along * $qty;
			$page  = $this->emit_nesting_page( $roll_w, $r['color'], $this->rough_edge, $total, array(), array(
				array( 'label' => $label, 'qty' => $qty, 'dims' => $this->fmt_in( $along ) . '" × ' . $this->fmt_in( $across ) . '"', 'color' => $r['color'] ),
			) );
			$page['compressed']        = true;
			$page['work_class']        = self::CLASS_FIELD;
			$page['needs_sections']    = true;
			$page['run_key']           = (string) $r['run_key'];
			$page['run_length_in']     = round( $total, 2 );
			$page['run_height_in']     = round( $across, 2 );
			$page['trim_to_in']        = round( $across, 2 );
			$page['crosscuts']         = array();
			$page['leftover_saveable'] = false; // its offcut does not exist until someone rips the roll
			$out[]                     = $page;
			$warnings[]                = sprintf(
				/* translators: 1: line, 2: run length, 3: run height, 4: feet, 5: roll width, 6: colour. */
				__( 'Measure before cutting: "%1$s" is an area (%2$s x %3$s), not a cut piece. About %4$s ft of the %5$d" %6$s roll is set aside for it. Enter its panels in Prep, then print again.', 'zorderz' ),
				$label,
				$this->fmt_feet( $total ),
				$this->fmt_in( $across ) . '"',
				$this->fmt_in( round( $total / 12, 2 ) ),
				$roll_w,
				$r['color']
			);
		}
		return $out;
	}

	/** Feet and inches, the way a tape reads: 504 -> 42' 0". */
	public function fmt_feet( float $inches ): string {
		$ft = (int) floor( $inches / 12 );
		return $ft . "' " . $this->fmt_in( $inches - $ft * 12 ) . '"';
	}

	/* ================================================================
	 * AGGREGATE
	 * ================================================================ */
	/** What a batch is known by. The size in it is the size NOTED, never the one it is cut at: the cut ledger keeps its rows by it. */
	private static function batch_key( array $m ): string {
		return implode(
			'|',
			array(
				$m['kind'],
				$m['shape'],
				$m['color'],
				null !== $m['width_in'] ? round( $m['width_in'], 2 ) : 'null',
				null !== $m['height_in'] ? round( $m['height_in'], 2 ) : 'null',
				$m['customer_install'] ? 'ci' : 'std',
			)
		);
	}

	private function aggregate_batches( array $measurements ): array {
		$out = array();
		foreach ( $measurements as $m ) {
			if ( $m['qty'] <= 0 ) {
				continue;
			}
			$key = self::batch_key( $m );
			// A batch is "standard" or "typed" only when every row in it is.
			foreach ( array( 'size_standard', 'as_typed' ) as $mark ) {
				if ( isset( $out[ $key ][ $mark ] ) && empty( $m[ $mark ] ) ) {
					unset( $out[ $key ][ $mark ] );
				}
			}
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'key'              => $key,
					'kind'             => $m['kind'],
					'shape'            => $m['shape'],
					'color'            => $m['color'],
					'width_in'         => $m['width_in'],
					'height_in'        => $m['height_in'],
					'customer_install' => $m['customer_install'],
					'total_qty'        => 0,
					'sides'            => array(),
					'source_lines'     => array(),
					'notes'            => array(),
				) + array_filter( array( 'size_standard' => ! empty( $m['size_standard'] ), 'as_typed' => ! empty( $m['as_typed'] ) ) );
			}
			$out[ $key ]['total_qty'] += $m['qty'];
			$side_label                 = self::side_label( (string) $m['side'] );
			$out[ $key ]['sides'][ $side_label ] = ( $out[ $key ]['sides'][ $side_label ] ?? 0 ) + $m['qty'];
			if ( '' !== $m['source_line'] ) {
				$out[ $key ]['source_lines'][] = $m['source_line'];
			}
			if ( '' !== $m['notes'] ) {
				$out[ $key ]['notes'][] = $m['notes'];
			}
		}
		return array_values( $out );
	}

	/** Where a piece goes, as a plan says it: "Side 2", "Side B", or the note's own word ("counter"). */
	private static function side_label( string $side ): string {
		$side = trim( $side );
		if ( '' === $side ) {
			return __( '(unspecified side)', 'zorderz' );
		}
		return preg_match( '/^(?:\d+|\p{L})$/u', $side ) ? 'Side ' . $side : $side;
	}

	/* ================================================================
	 * CUT FROM A BLANK
	 * ================================================================ */

	/**
	 * A batch (or one row) at the size it is CUT at. A kind the shop cuts from a standard blank (ZPREP_Kinds) takes the
	 * blank, or its measured size plus the allowance where that is larger; the measured size is kept beside it. Anything
	 * else comes back exactly as it was: every other kind, two pieces from one square, and a row a person typed as the
	 * piece.
	 */
	private function cut_from_blank( array $b ): array {
		if ( self::SHAPE_HALF_CIRCLE === $b['shape'] || ! empty( $b['as_typed'] ) || ! class_exists( 'ZPREP_Kinds' ) ) {
			return $b;
		}
		$size = ZPREP_Kinds::cut_size( (string) $b['kind'], $b['width_in'], $b['height_in'], ! empty( $b['size_standard'] ) );
		if ( null === $size ) {
			return $b;
		}
		$w = $b['width_in'];
		$h = $b['height_in'];
		// No measured size to name when there was none, or when it is the size it is cut at.
		$named          = null !== $w && null !== $h && empty( $b['size_standard'] )
			&& ( abs( max( $w, $h ) - max( $size['w'], $size['h'] ) ) > 1e-6 || abs( min( $w, $h ) - min( $size['w'], $size['h'] ) ) > 1e-6 );
		$b['as_cut']    = true;
		$b['measured']  = $named ? array( 'w' => (float) $w, 'h' => (float) $h ) : null;
		$b['width_in']  = $size['w'];
		$b['height_in'] = $size['h'];
		return $b;
	}

	/** array( 'as_cut' => true ) for a size on a page's list that is a blank's, else nothing. */
	private function as_cut_mark( string $kind, string $label ): array {
		return isset( $this->as_cut[ $kind . '|' . $label ] ) ? array( 'as_cut' => true ) : array();
	}

	/**
	 * The size each measurement row will be cut at, where that is not the size it shows: { w, h }, or null for a row cut
	 * as it shows (and for a run or a section, which are not cut from a blank). The rows are read and batched exactly as
	 * a plan's are, so the review screen says what the plan will cut. The rows of one job go through together: two rows
	 * of one size are one batch, and one cut size.
	 *
	 * @param array $rows measurement rows, as compute_plan() takes them.
	 * @return array the same keys => { w, h } | null
	 */
	public function cut_sizes_as_planned( array $rows ): array {
		$out = array_fill_keys( array_keys( $rows ), null );
		if ( ! class_exists( 'ZPREP_Kinds' ) || ! ZPREP_Kinds::all() ) {
			return $out;
		}
		$norm = array();
		foreach ( $rows as $i => $m ) {
			if ( is_array( $m ) ) {
				$n = $this->normalize_measurement( array_merge( $m, array( 'qty' => max( 1, (int) ( $m['qty'] ?? 1 ) ) ) ) );
				if ( self::MEASURE_PIECE === $n['measure'] ) {
					$norm[ $i ] = $n;
				}
			}
		}
		$cut = array();
		foreach ( $this->aggregate_batches( $norm ) as $b ) {
			$c = $this->cut_from_blank( $b );
			if ( ! empty( $c['as_cut'] ) ) {
				$cut[ $b['key'] ] = array( 'w' => (float) $c['width_in'], 'h' => (float) $c['height_in'] );
			}
		}
		foreach ( $norm as $i => $n ) {
			$out[ $i ] = $cut[ self::batch_key( $n ) ] ?? null;
		}
		return $out;
	}

	/** The rows, each that is cut at another size than it shows also saying which: as_cut, cut_w_in, cut_h_in. */
	public static function with_cut_sizes( array $rows ): array {
		foreach ( ( new self() )->cut_sizes_as_planned( $rows ) as $i => $size ) {
			if ( $size ) {
				$rows[ $i ]['as_cut']   = true;
				$rows[ $i ]['cut_w_in'] = $size['w'];
				$rows[ $i ]['cut_h_in'] = $size['h'];
			}
		}
		return $rows;
	}

	/** What the list of a plan says about a piece cut from its blank. */
	private function blank_note( array $b, bool $mixed = false ): string {
		$cut = $this->fmt_in( (float) $b['width_in'] ) . '" × ' . $this->fmt_in( (float) $b['height_in'] ) . '"';
		if ( $mixed || empty( $b['measured'] ) ) {
			/* translators: %s: the size it is cut at. */
			return sprintf( __( 'Cut %s, then trim to size.', 'zorderz' ), $cut );
		}
		return sprintf(
			/* translators: 1: the size it is cut at, 2: the size that was measured. */
			__( 'Cut %1$s, then trim to %2$s.', 'zorderz' ),
			$cut,
			$this->fmt_in( (float) $b['measured']['w'] ) . '" × ' . $this->fmt_in( (float) $b['measured']['h'] ) . '"'
		);
	}

	/* ================================================================
	 * PLAN A SINGLE BATCH
	 * ================================================================ */
	private function plan_batch( array $batch, array &$warnings ): array {
		$shape = $batch['shape'];
		$kind  = (string) ( $batch['kind'] ?? '' );

		// What is bought ready-made is not cut here. Whether a piece is made here comes from the Item Engine
		// (`attributes.is_fabricated`); where it says nothing, the shapes the business buys are not. Such a batch is listed
		// with the deliverables and not packed.
		if ( empty( $batch['as_cut'] ) && ! ZPREP_Settings::is_cuttable_piece( $kind, $shape ) ) {
			ZPREP_Settings::disposition( 'piece_not_cut', array( 'kind' => $kind, 'shape' => $shape, 'qty' => (int) $batch['total_qty'] ) );
			return array( 'needs_dimensions' => false, 'not_cut' => true, 'sheets' => array() );
		}

		$half = self::SHAPE_HALF_CIRCLE === $shape;
		if ( $half ? $this->half_square_dim( $batch ) <= 0 : ( null === $batch['width_in'] || null === $batch['height_in'] ) ) {
			$warnings[] = sprintf(
				/* translators: 1: piece label, 2: quantity. */
				__( '"%1$s" batch needs dimensions before it can be planned (qty %2$d).', 'zorderz' ),
				$this->kind_label( $kind, __( 'Piece', 'zorderz' ) ),
				$batch['total_qty']
			);
			ZPREP_Settings::disposition( 'needs_dimensions', array( 'kind' => $kind, 'qty' => (int) $batch['total_qty'] ) );
			return array( 'needs_dimensions' => true, 'sheets' => array() );
		}
		return $half ? $this->plan_half_rounds( $batch ) : $this->plan_rectangle_batch( $batch );
	}

	private function plan_rectangle_batch( array $batch ): array {
		$w               = (float) $batch['width_in'];
		$h               = (float) $batch['height_in'];
		$qty             = (int) $batch['total_qty'];
		$color           = $batch['color'];
		$candidate_rolls = $this->eligible_rolls( $color );
		$max_len         = ZPREP_Settings::max_sheet_length_in();

		if ( empty( $candidate_rolls ) ) {
			return array( 'needs_dimensions' => false, 'needs_oversize' => true, 'sheets' => array(), 'message' => ZPREP_Settings::no_roll_message() );
		}

		$best = null;
		foreach ( $candidate_rolls as $roll_w ) {
			foreach ( array( array( $w, $h, 'short-across' ), array( $h, $w, 'long-across' ) ) as $orient ) {
				list( $across, $along, $orient_label ) = $orient;
				$usable_w                               = $roll_w - $this->rough_edge;
				if ( $across > $usable_w || $usable_w <= 0 ) {
					continue;
				}
				$per_sheet_row = (int) floor( $usable_w / $across );
				if ( $per_sheet_row <= 0 ) {
					continue;
				}

				$max_rows_per_sheet = max( 1, (int) floor( $max_len / $along ) );
				$rows_needed        = (int) ceil( $qty / $per_sheet_row );
				$num_sheets         = (int) ceil( $rows_needed / $max_rows_per_sheet );
				$sheet_length       = min( $rows_needed, $max_rows_per_sheet ) * $along;
				$pieces_fit         = $rows_needed * $per_sheet_row;
				$extras             = $pieces_fit - $qty;
				$linear_ft          = ( $rows_needed * $along ) / 12.0;

				$score = array(
					'roll_w'             => $roll_w,
					'orient'             => $orient_label,
					'per_row'            => $per_sheet_row,
					'rows'               => $rows_needed,
					'max_rows_per_sheet' => $max_rows_per_sheet,
					'num_sheets'         => $num_sheets,
					'sheet_length'       => $sheet_length,
					'extras'             => $extras,
					'linear_ft'          => $linear_ft,
					'across'             => $across,
					'along'              => $along,
				);
				if ( null === $best || $this->beats( $score, $best, $color ) ) {
					$best = $score;
				}
			}
		}

		if ( null === $best ) {
			return array( 'needs_dimensions' => false, 'needs_oversize' => true, 'sheets' => array(), 'message' => __( 'Piece is too large for every available roll.', 'zorderz' ) );
		}

		$sheets    = array();
		$remaining = $qty;
		$max_rows  = $best['max_rows_per_sheet'];
		$per_row   = $best['per_row'];
		$along     = $best['along'];

		while ( $remaining > 0 ) {
			$rows_this   = min( $max_rows, (int) ceil( $remaining / $per_row ) );
			$pieces_this = min( $remaining, $rows_this * $per_row );
			$len_this    = $rows_this * $along;

			$sub_batch              = $batch;
			$sub_batch['total_qty'] = $pieces_this;

			$sheets[]   = $this->build_sheet_entry( (int) $best['roll_w'], $best['across'], $len_this, $color, $per_row, $rows_this, $along, $sub_batch );
			$remaining -= $pieces_this;
		}

		return array( 'needs_dimensions' => false, 'sheets' => $sheets );
	}

	private function beats( array $a, array $b, string $color ): bool {
		if ( $a['per_row'] !== $b['per_row'] ) {
			return $a['per_row'] > $b['per_row'];
		}
		if ( $a['rows'] !== $b['rows'] ) {
			return $a['rows'] < $b['rows'];
		}
		if ( $a['extras'] !== $b['extras'] ) {
			return $a['extras'] < $b['extras'];
		}
		// As good as each other: the shorter pull, or the narrower roll (a setting).
		if ( 'shortest_length' === $this->roll_tiebreaker ) {
			return $a['linear_ft'] < $b['linear_ft'];
		}
		return $a['roll_w'] < $b['roll_w'];
	}

	private function plan_half_rounds( array $batch ): array {
		$qty             = (int) $batch['total_qty'];
		$color           = $batch['color'];
		$squares_needed  = (int) ceil( $qty / 2 );
		$square_dim      = $this->half_square_dim( $batch );

		$candidates = $this->eligible_rolls( $color );
		if ( empty( $candidates ) ) {
			return array( 'needs_dimensions' => false, 'needs_oversize' => true, 'sheets' => array(), 'message' => ZPREP_Settings::no_roll_message() );
		}
		// The narrowest roll that takes the square, else the widest there is.
		$roll_w = 0;
		foreach ( $candidates as $cw ) {
			if ( $square_dim <= ( $cw - $this->rough_edge ) + 1e-6 ) {
				$roll_w = (int) $cw;
				break;
			}
		}
		if ( $roll_w <= 0 ) {
			$roll_w = (int) max( $candidates );
		}

		$usable_w = $roll_w - $this->rough_edge;
		$per_row  = max( 1, (int) floor( $usable_w / $square_dim ) );
		$max_len  = ZPREP_Settings::max_sheet_length_in();
		$max_rows = max( 1, (int) floor( $max_len / $square_dim ) );

		$sheets    = array();
		$remaining = $squares_needed;
		while ( $remaining > 0 ) {
			$rows_this    = min( $max_rows, (int) ceil( $remaining / $per_row ) );
			$squares_this = min( $remaining, $rows_this * $per_row );
			$length_this  = $rows_this * $square_dim;

			$sheets[]   = array(
				'label'              => sprintf( 'Sheet: %s"×%s", %s', $this->fmt_in( $square_dim ), $this->fmt_in( $length_this ), ucfirst( $color ) ),
				'roll_width_in'      => $roll_w,
				'color'              => $color,
				'swath_width_in'     => $square_dim,
				'sheet_length_in'    => $length_this,
				'perpendicular_cuts' => $rows_this - 1,
				'cut_interval_in'    => $square_dim,
				'pieces_per_row'     => $per_row,
				'rows'               => $rows_this,
				'pieces_produced'    => $squares_this,
				'kind_label'         => $this->kind_label( (string) ( $batch['kind'] ?? '' ), __( 'Half piece', 'zorderz' ) ),
				'instructions'       => sprintf(
					/* translators: 1: count, 2: dim, 3: dim, 4: colour. */
					__( 'Cut %1$d square(s) of %2$s"×%3$s" in %4$s. Two pieces come out of each.', 'zorderz' ),
					$squares_this,
					$this->fmt_in( $square_dim ),
					$this->fmt_in( $square_dim ),
					$color
				),
				'leftover_in'        => 0.0,
				'leftover_saveable'  => false,
				'customer_install'   => ! empty( $batch['customer_install'] ),
				'sides_breakdown'    => $batch['sides'] ?? array(),
				'source_lines'       => $batch['source_lines'] ?? array(),
				'notes'              => $batch['notes'] ?? array(),
				'extras'             => 0,
			);
			$remaining -= $squares_this;
		}

		return array( 'needs_dimensions' => false, 'sheets' => $sheets );
	}

	private function build_sheet_entry( int $roll_w_used, float $swath_w, float $sheet_len, string $color, int $per_row, int $rows, float $cut_interval, array $batch ): array {
		$pieces_produced = $per_row * $rows;
		$extras          = $pieces_produced - (int) $batch['total_qty'];

		$usable_w              = $roll_w_used - $this->rough_edge;
		$leftover_strip_across = max( 0.0, $usable_w - $per_row * $swath_w );
		$leftover_saveable     = ( $leftover_strip_across >= $this->min_saveable && $sheet_len >= $this->min_saveable );

		$label      = $this->kind_label( (string) $batch['kind'], __( 'Piece', 'zorderz' ) );
		$piece_desc = sprintf( '%s"×%s" %s', $this->fmt_in( $swath_w ), $this->fmt_in( $cut_interval ), $label );

		$instruction = sprintf(
			/* translators: 1: swath, 2: sheet length, 3: colour, 4: cuts, 5: rows, 6: pieces, 7: piece desc, 8: extras note. */
			__( 'Cut one sheet of %1$s"×%2$s" in %3$s. %4$d perpendicular cut(s), %5$d row(s). Yields %6$d piece(s) of %7$s.%8$s', 'zorderz' ),
			$this->fmt_in( $swath_w ),
			$this->fmt_in( $sheet_len ),
			$color,
			max( 0, $per_row - 1 ),
			$rows,
			$pieces_produced,
			$piece_desc,
			$extras > 0 ? sprintf( ' (%d extra)', $extras ) : ''
		);

		return array(
			'label'                 => sprintf( 'Sheet: %s"×%s", %s', $this->fmt_in( $swath_w ), $this->fmt_in( $sheet_len ), ucfirst( $color ) ),
			'roll_width_in'         => $roll_w_used,
			'color'                 => $color,
			'swath_width_in'        => $swath_w,
			'sheet_length_in'       => $sheet_len,
			'perpendicular_cuts'    => max( 0, $per_row - 1 ),
			'length_cuts'           => max( 0, $rows - 1 ),
			'cut_interval_in'       => $cut_interval,
			'cross_cut_interval_in' => $swath_w,
			'pieces_per_row'        => $per_row,
			'rows'                  => $rows,
			'pieces_produced'       => $pieces_produced,
			'kind_label'            => $label,
			'instructions'          => $instruction,
			'leftover_in'           => $leftover_strip_across,
			'leftover_saveable'     => $leftover_saveable,
			'customer_install'      => ! empty( $batch['customer_install'] ),
			'sides_breakdown'       => $batch['sides'] ?? array(),
			'source_lines'          => $batch['source_lines'] ?? array(),
			'notes'                 => $batch['notes'] ?? array(),
			'extras'                => $extras,
		);
	}

	/* ================================================================
	 * DELIVERABLES
	 * ================================================================ */
	private function build_deliverables( array $batches ): array {
		$out = array();
		foreach ( $batches as $b ) {
			$not_cut = ! empty( $b['plan']['not_cut'] );
			$label   = $this->kind_label( (string) ( $b['kind'] ?? '' ), __( 'Piece', 'zorderz' ) );
			$key     = $label . ( $b['customer_install'] ? ' [ci]' : '' ) . ( $not_cut ? ' [premade]' : '' );
			$as_cut  = ! empty( $b['as_cut'] );
			if ( $as_cut ) {
				// One line per size of blank, so that each line's note is about its own.
				$key .= ' [' . $this->fmt_in( (float) $b['width_in'] ) . 'x' . $this->fmt_in( (float) $b['height_in'] ) . ']';
				if ( isset( $out[ $key ] ) && $out[ $key ]['note'] !== $this->blank_note( $b ) ) {
					$out[ $key ]['note'] = $this->blank_note( $b, true ); // several measured sizes share it: none of them is named
				}
			}
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'label'            => $label,
					'customer_install' => (bool) $b['customer_install'],
					'not_cut'          => $not_cut,
					'not_cut_reason'   => $not_cut ? __( 'Bought ready-made: goes with the order, not cut here.', 'zorderz' ) : '',
					'qty'              => 0,
					'dimensions'       => array(),
					'color_mix'        => array(),
				) + ( $as_cut ? array( 'as_cut' => true, 'note' => $this->blank_note( $b ) ) : array() );
			}
			$out[ $key ]['qty'] += (int) $b['total_qty'];
			if ( null !== $b['width_in'] && null !== $b['height_in'] ) {
				$dim                                  = sprintf( '%s" × %s"', $this->fmt_in( $b['width_in'] ), $this->fmt_in( $b['height_in'] ) );
				$out[ $key ]['dimensions'][ $dim ]    = ( $out[ $key ]['dimensions'][ $dim ] ?? 0 ) + $b['total_qty'];
			}
			$out[ $key ]['color_mix'][ $b['color'] ] = ( $out[ $key ]['color_mix'][ $b['color'] ] ?? 0 ) + $b['total_qty'];
		}
		return array_values( $out );
	}

	/* ================================================================
	 * COST — from what the business says a foot of each roll costs.
	 * ================================================================ */
	private function cost_summary( array $linear_in_used ): array {
		$rolls = array();
		$total = 0.0;
		foreach ( $linear_in_used as $key => $inches ) {
			if ( $inches <= 0 ) {
				continue;
			}
			$parts = explode( '_', $key, 2 );
			$width = (int) ( $parts[0] ?? 0 );
			$color = (string) ( $parts[1] ?? '' );
			$ft    = $inches / 12.0;
			$cost  = round( $ft * ZPREP_Settings::roll_cost_per_ft( $width, $color ), 2 );
			$rolls[] = array(
				'label' => sprintf( '%d" %s', $width, ucfirst( $color ) ),
				'feet'  => round( $ft, 2 ),
				'cost'  => $cost,
				'width' => $width,
				'color' => $color,
			);
			$total += $cost;
		}
		return array( 'rolls' => $rolls, 'total' => round( $total, 2 ) );
	}

	/* ================================================================
	 * ROLL SELECTION
	 * ================================================================ */

	/**
	 * The roll widths a colour may be cut from, by the roll that was chosen, the roll the
	 * shop tries first, or the table.
	 *
	 * @return int[] Widths in preference order (empty if the colour has no roll).
	 */
	private function eligible_rolls( string $color ): array {
		// A plan cut from stock sheets has exactly one "roll": the sheet's width, whatever the colour.
		if ( $this->sheet ) {
			return array( (int) $this->sheet['w'] );
		}
		$widths = ZPREP_Settings::roll_widths_for_color( $color );
		if ( empty( $widths ) ) {
			return array();
		}
		sort( $widths ); // ascending

		$force = (int) ( $this->plan_options['force_roll'] ?? 0 );
		if ( $force > 0 ) {
			if ( in_array( $force, $widths, true ) ) {
				return array( $force );
			}
			// Forced width unavailable for this colour (e.g. "force widest" for a colour
			// that only has the narrow roll) -> degrade to what exists.
			return $widths;
		}

		// The roll this shop tries first in the colour, on either table; the others only for a piece it cannot take.
		$first = $this->first_roll( $color );
		if ( $first > 0 ) {
			return array_values( array_unique( array_merge( array( $first ), $widths ) ) );
		}

		if ( self::TABLE_LARGE === ( $this->plan_options['workspace'] ?? '' ) ) {
			rsort( $widths );
			return $widths;
		}
		return array( $widths[0] ); // the sheet that is easiest to handle
	}

	/** The roll width tried first in a colour, or 0: none is set, or this plan has no such choice (a sheet, a chosen roll). */
	private function first_roll( string $color ): int {
		if ( $this->sheet || (int) ( $this->plan_options['force_roll'] ?? 0 ) > 0 || ! class_exists( 'ZPREP_Kinds' ) ) {
			return 0;
		}
		return ZPREP_Kinds::first_roll( $color );
	}

	/** The longest page a roll prints. A page of a sheet plan is one sheet, so it is as long as the sheet. */
	private function max_page_length( int $roll_w ): float {
		if ( $this->sheet && $roll_w === (int) $this->sheet['w'] ) {
			return (float) $this->sheet['l'];
		}
		return ZPREP_Settings::max_page_length_in( $roll_w );
	}

	/* ================================================================
	 * UTILITY
	 * ================================================================ */
	public function fmt_in( float $in ): string {
		if ( abs( $in - round( $in ) ) < 0.001 ) {
			return (string) (int) round( $in );
		}
		return rtrim( rtrim( number_format( $in, 2, '.', '' ), '0' ), '.' );
	}

	/** A kind's name for a person to read; $fallback for a piece with no kind of its own. */
	private function kind_label( string $kind, string $fallback = '' ): string {
		$kind = trim( $kind );
		if ( '' === $kind || 'custom' === $kind ) {
			return '' !== $fallback ? $fallback : ZPREP_Settings::kind_label( $kind );
		}
		return ZPREP_Settings::kind_label( $kind );
	}
}
