<?php
/**
 * ZPREP_Pack — what Prep reads from an Identity Pack.
 *
 *   rules.yml  prep.sheets         the prep sheets: which kinds of work each is for, the words that pick it, how many
 *                                  working days before the install it must be ready, how many the shop prepares a day,
 *                                  the steps printed on it, the boxes to fill in for the job (fields) and for each piece
 *                                  (unit, unit_fields), and the abilities of whoever can prepare it (ZPREP_Upcoming)
 *              prep.working_days   the weekdays the shop works (1 = Monday)
 *              prep.upcoming_audience      'prep' (everyone who can open Prep) or 'admin'
 *              prep.upcoming_hidden_roles  role slugs never shown Upcoming production
 *              prep.side_convention        how the business names the places its pieces go to, one line the cut-list reader is
 *                                  told ("A is the front, B the back"); empty: a side is the number or letter the note gives
 *              prep.internal_orders        what the shop may cut for itself: purposes [{ key, label, code, customer, counted }]
 *                                  (the code is the middle of an order's reference code; customer: true, a customer's job
 *                                  whose paperwork is to follow; counted: false, left out of the year-end totals, as a
 *                                  customer's always is) and default_sheet { w, l } in inches (the stock sheet the form
 *                                  starts from)
 *              prep.first_roll             the roll width tried first: one number, or a number per roll colour
 *              prep.match                  is each job checked against its invoice or estimate: { on, decide (newer, billing
 *                                  or office), cover, hide }
 *              prep.cutting                how the shop cuts, in inches: { rough_edge_in, max_sheet_in, max_sheet_wide_in,
 *                                  wide_roll_in, min_saveable_in, half_blank_in, section_overage_grace_in,
 *                                  section_height_grace_in, roll_tiebreaker (fewest_sheets or shortest_length),
 *                                  bought_shapes ([circle, half_circle]: what comes ready-made where the catalog does not
 *                                  say) }; a key left out keeps what is set
 *              prep.jobs                   which jobs are prep work: { subtype, tag, cut_stage }
 *              prep.queue                  the list of jobs: { show (how many; 0: all), scheduled_only (true: only jobs whose
 *                                  install day is known) }
 *   catalog.yml prep.rolls         the rolls it cuts from: [{ width_in, color, available }]
 *              prep.kinds                  the kinds of piece the shop cuts, in the order a line of text is tried against them:
 *                                  [{ key, label, words [], blank { w, h }, extra, needs_size }] (ZPREP_Kinds)
 *              prep.spare_sheet            the sheet that goes with a job for a piece nobody gave a size for: { w, h, label }
 *              prep.materials              what the paperwork calls the material and its colours: { words [], colors
 *                                  [{ color, words [] }] } (ZPREP_Colors); its grades, where it has more than one: usual_grade,
 *                                  grades [{ grade, words [], colors { colour: the roll's own colour name } }] (ZPREP_Grades)
 *              prep.bring                  what goes with ready-made pieces: [{ text, words [] }] (ZPREP_Bring)
 *   costs.yml  prep.roll_cost_per_ft        what a foot of a roll costs: [{ width_in, color, cost }]
 *              prep.material_cost_per_sq_in  what the cut material costs per square inch: one number, or a number per
 *                                  roll colour (the year-end page's material cost)
 *   org.yml    prep.shop_orders    who sends the shop's orders and who they go to, by role (ZPREP_Shop_Admin)
 *
 * Registered on the Identity Pack's consumer registry. Each value is checked the way its reader checks it; revert puts
 * each option back exactly as it was, including "not set at all".
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Pack {

	public static function register( $consumers ) {
		$consumers         = is_array( $consumers ) ? $consumers : array();
		$consumers['prep'] = array(
			'label'    => __( 'Prep', 'zorderz' ),
			'files'    => array( 'catalog', 'rules', 'costs' ),
			'paths'    => array( 'catalog' => array( 'prep' ), 'rules' => array( 'prep' ), 'costs' => array( 'prep' ) ),
			'preview'  => array( __CLASS__, 'preview' ),
			'apply'    => array( __CLASS__, 'apply' ),
			'snapshot' => array( __CLASS__, 'snapshot' ),
			'restore'  => array( __CLASS__, 'restore' ),
		);
		return $consumers;
	}

	/**
	 * What the pack changes in the one stored settings value (ZPREP_Settings::OPT): the rolls, how the shop cuts, which jobs
	 * are listed. null when it says none of these. Each part is held to what the settings page holds it to, and what the
	 * pack does not name stays as it is set.
	 */
	private static function settings_from( array $files ): ?array {
		$rules = is_array( $files['rules']['prep'] ?? null ) ? $files['rules']['prep'] : array();
		$rolls = $files['catalog']['prep']['rolls'] ?? null;
		$costs = $files['costs']['prep']['roll_cost_per_ft'] ?? null;
		$cut   = $rules['cutting'] ?? null;
		$jobs  = $rules['jobs'] ?? null;
		$queue = $rules['queue'] ?? null;
		if ( ! is_array( $rolls ) && ! is_array( $costs ) && ! is_array( $cut ) && ! is_array( $jobs ) && ! is_array( $queue ) ) {
			return null;
		}
		$set = ZPREP_Settings::all();
		if ( is_array( $rolls ) ) {
			$set['rolls'] = ZPREP_Settings::clean_rolls( $rolls );
		}
		foreach ( is_array( $costs ) ? $costs : array() as $c ) {
			foreach ( $set['rolls'] as $i => $r ) {
				if ( is_array( $c ) && (int) ( $c['width_in'] ?? 0 ) === (int) $r['width_in'] && strtolower( trim( (string) ( $c['color'] ?? '' ) ) ) === $r['color'] ) {
					$set['rolls'][ $i ]['cost_per_ft'] = max( 0.0, (float) ( $c['cost'] ?? 0 ) );
				}
			}
		}
		if ( is_array( $cut ) ) {
			$set = ZPREP_Admin::clean_cutting( $cut + $set ) + $set;
		}
		foreach ( is_array( $jobs ) ? array( 'subtype' => 'queue_subtype', 'tag' => 'queue_tag', 'cut_stage' => 'cut_stage_name' ) : array() as $from => $to ) {
			if ( isset( $jobs[ $from ] ) && is_scalar( $jobs[ $from ] ) ) {
				$set[ $to ] = 'subtype' === $from ? sanitize_key( (string) $jobs[ $from ] ) : sanitize_text_field( (string) $jobs[ $from ] );
			}
		}
		if ( is_array( $queue ) ) {
			$said = array( 'queue_max_jobs' => $queue['show'] ?? null, 'queue_scheduled_only' => $queue['scheduled_only'] ?? null );
			$set  = ZPREP_Admin::clean_queue( array_filter( $said, static function ( $v ) { return null !== $v; } ) + $set ) + $set;
		}
		return $set;
	}

	/** option => value the pack would write. */
	public static function plan( array $files ): array {
		$prep = $files['rules']['prep'] ?? null;
		$out  = array();
		$set  = self::settings_from( $files );
		if ( null !== $set ) {
			$out[ ZPREP_Settings::OPT ] = $set;
		}
		$cost = is_array( $files['costs']['prep'] ?? null ) ? ( $files['costs']['prep']['material_cost_per_sq_in'] ?? null ) : null;
		if ( null !== $cost ) {
			$out[ ZPREP_Settings::COST_RATES_OPT ] = ZPREP_Settings::clean_cost_rates( $cost );
		}
		$list = is_array( $files['catalog']['prep'] ?? null ) ? $files['catalog']['prep'] : array();
		if ( isset( $list['kinds'] ) ) {
			$out[ ZPREP_Kinds::OPT ] = array_values( ZPREP_Kinds::clean_kinds( $list['kinds'] ) );
		}
		if ( isset( $list['spare_sheet'] ) ) {
			$out[ ZPREP_Kinds::SHEET_OPT ] = ZPREP_Kinds::clean_spare_sheet( $list['spare_sheet'] ) ?? array();
		}
		if ( isset( $list['materials'] ) && is_array( $list['materials'] ) ) {
			$out[ ZPREP_Colors::OPT ] = ZPREP_Colors::clean( array( 'material' => $list['materials']['words'] ?? array(), 'colors' => $list['materials']['colors'] ?? array(), 'usual_grade' => $list['materials']['usual_grade'] ?? '', 'grades' => $list['materials']['grades'] ?? array() ) );
		}
		if ( isset( $list['bring'] ) ) {
			$out[ ZPREP_Bring::OPT ] = ZPREP_Bring::clean( $list['bring'] );
		}
		if ( ! is_array( $prep ) ) {
			return $out;
		}
		if ( isset( $prep['first_roll'] ) ) {
			$out[ ZPREP_Kinds::ROLL_OPT ] = ZPREP_Kinds::clean_first_roll( $prep['first_roll'] );
		}
		if ( isset( $prep['match'] ) ) {
			$out[ ZPREP_Match::OPT ] = ZPREP_Match::clean_settings( $prep['match'] );
		}
		if ( isset( $prep['internal_orders'] ) && is_array( $prep['internal_orders'] ) ) {
			$out[ ZPREP_Settings::INTERNAL_OPT ] = array(
				'purposes'      => ZPREP_Settings::clean_internal_purposes( $prep['internal_orders']['purposes'] ?? array() ),
				'default_sheet' => ZPREP_Settings::clean_sheet( $prep['internal_orders']['default_sheet'] ?? null ),
			);
		}
		if ( isset( $prep['sheets'] ) ) {
			$sheets = array();
			foreach ( (array) $prep['sheets'] as $s ) {
				$c = ZPREP_Upcoming::clean_sheet( $s );
				if ( $c ) {
					$sheets[] = $c;
				}
			}
			$out[ ZPREP_Upcoming::SHEETS_OPT ] = $sheets;
		}
		if ( isset( $prep['working_days'] ) ) {
			$out[ ZPREP_Upcoming::DAYS_OPT ] = array_values( array_unique( array_filter( array_map( 'intval', (array) $prep['working_days'] ), static function ( $d ) {
				return $d >= 1 && $d <= 7;
			} ) ) );
		}
		if ( isset( $prep['upcoming_audience'] ) ) {
			$out[ ZPREP_Upcoming::AUDIENCE_OPT ] = ZPREP_Upcoming::audience( (string) $prep['upcoming_audience'] );
		}
		if ( isset( $prep['side_convention'] ) ) {
			$out[ ZPREP_Settings::SIDES_OPT ] = ZPREP_Settings::clean_side_convention( $prep['side_convention'] );
		}
		if ( isset( $prep['upcoming_hidden_roles'] ) ) {
			$out[ ZPREP_Upcoming::HIDDEN_OPT ] = ZPREP_Upcoming::hidden_roles( (array) $prep['upcoming_hidden_roles'] );
		}
		return $out;
	}

	/** The pack path an option comes from. */
	private static function path_of( string $opt ): string {
		$paths = array(
			ZPREP_Settings::OPT          => 'prep.rolls, prep.cutting, prep.jobs, prep.queue',
			ZPREP_Upcoming::SHEETS_OPT   => 'prep.sheets',
			ZPREP_Upcoming::DAYS_OPT     => 'prep.working_days',
			ZPREP_Upcoming::AUDIENCE_OPT => 'prep.upcoming_audience',
			ZPREP_Upcoming::HIDDEN_OPT   => 'prep.upcoming_hidden_roles',
			ZPREP_Settings::INTERNAL_OPT => 'prep.internal_orders',
			ZPREP_Settings::COST_RATES_OPT => 'prep.material_cost_per_sq_in',
			ZPREP_Settings::SIDES_OPT      => 'prep.side_convention',
			ZPREP_Kinds::OPT               => 'prep.kinds',
			ZPREP_Kinds::SHEET_OPT         => 'prep.spare_sheet',
			ZPREP_Kinds::ROLL_OPT          => 'prep.first_roll',
			ZPREP_Match::OPT               => 'prep.match',
			ZPREP_Colors::OPT              => 'prep.materials',
			ZPREP_Bring::OPT               => 'prep.bring',
		);
		return $paths[ $opt ] ?? $opt;
	}

	/** The pack file an option comes from. */
	private static function file_of( string $opt ): string {
		if ( in_array( $opt, array( ZPREP_Settings::OPT, ZPREP_Kinds::OPT, ZPREP_Kinds::SHEET_OPT, ZPREP_Colors::OPT, ZPREP_Bring::OPT ), true ) ) {
			return 'catalog';
		}
		return ZPREP_Settings::COST_RATES_OPT === $opt ? 'costs' : 'rules';
	}

	/** Every option this consumer may write, and so may put back. */
	private static function options(): array {
		return array( ZPREP_Settings::OPT, ZPREP_Upcoming::SHEETS_OPT, ZPREP_Upcoming::DAYS_OPT, ZPREP_Upcoming::AUDIENCE_OPT, ZPREP_Upcoming::HIDDEN_OPT, ZPREP_Settings::INTERNAL_OPT, ZPREP_Settings::COST_RATES_OPT, ZPREP_Settings::SIDES_OPT, ZPREP_Kinds::OPT, ZPREP_Kinds::SHEET_OPT, ZPREP_Kinds::ROLL_OPT, ZPREP_Match::OPT, ZPREP_Colors::OPT, ZPREP_Bring::OPT );
	}

	public static function preview( array $files ) {
		$rows = array();
		foreach ( self::plan( $files ) as $opt => $val ) {
			$was = get_option( $opt, null );
			if ( $was !== $val ) {
				$rows[] = array(
					'file' => self::file_of( $opt ),
					'path' => self::path_of( $opt ),
					'from' => null === $was ? __( '(none)', 'zorderz' ) : wp_json_encode( $was ),
					'to'   => wp_json_encode( $val ),
				);
			}
		}
		return $rows;
	}

	public static function snapshot( array $files = array(), $slug = '' ) {
		$keep = array();
		foreach ( array_keys( self::plan( $files ) ) as $opt ) {
			$keep[ $opt ] = get_option( $opt, null );
		}
		return $keep;
	}

	public static function apply( array $files, $slug = '' ) {
		$msgs = array();
		foreach ( self::plan( $files ) as $opt => $val ) {
			update_option( $opt, $val, false );
			$msgs[] = ZPREP_Upcoming::SHEETS_OPT === $opt
				/* translators: %d: sheets. */
				? sprintf( __( 'Prep: prep sheets applied: %d.', 'zorderz' ), count( $val ) )
				/* translators: %s: a pack path. */
				: sprintf( __( 'Prep: %s applied.', 'zorderz' ), self::path_of( $opt ) );
		}
		return $msgs;
	}

	public static function restore( $kept ) {
		foreach ( is_array( $kept ) ? $kept : array() as $opt => $val ) {
			if ( ! in_array( $opt, self::options(), true ) ) {
				continue;
			}
			null === $val ? delete_option( $opt ) : update_option( $opt, $val, false );
		}
		return array( __( 'Prep: the rolls, how the shop cuts, which jobs are listed, prep sheets, working days, who sees Upcoming production, internal orders, the material cost, the side numbering, the kinds of piece, the first roll, the job check, the words for the material and what goes with ready-made pieces put back.', 'zorderz' ) );
	}
}
