<?php
/**
 * ZJOB_Pack — what the jobs app reads from an Identity Pack.
 *
 *   mappings.yml  order_forms.<key>      the business's supplier order forms: fields, paper maps, which lines of an estimate
 *                                        each takes and where its fields' values are from (ZJOB_Order_Fill), how its rows
 *                                        are found in the price book (cost: ZJOB_Order_Costs), the supplier's address
 *                                        (email, email_file). Blanks are not carried in a pack: they are uploaded in
 *                                        Settings → Zorderz Jobs, and a form prints once its blank is there and matches
 *                                        the map's pin.
 *   flows.yml     steps.order.kinds      the kinds of work that need materials ordered (My next opens the step)
 *                 steps.cut.kinds        the kinds of work prepared in the shop
 *                 steps.invoice.when     'accepted' when the business invoices before the work; else 'finished'
 *                 projects               { quote_days, sold_days, finished_days, finished_word, close_reasons: [ { label, means } ] }:
 *                                        how the Projects list is sorted, what finished work is called, and why a Project is
 *                                        closed out (ZJOB_Stage_Rules)
 *                 steps.<step>.who       who does the step: cut (shop prep), order, office; initials, or a role's slug
 *   territories.yml  property_lots       the region's map layer of property lots (ZJOB_Parcels), which tells two
 *                                        neighbours' photos apart
 *   rules.yml     marketing.sign_homes   { days, near_days, near_m }: how long after the work a home is offered for a yard
 *                                        sign, and what counts as work near a corner (ZJOB_Sign_Homes)
 *                 jobs.rules             { close_days, extend_days, soon_days, finish_photos, gps_m, board_days, upcoming_days,
 *                                        manual_form, job_amounts, hide_tests } (ZJOB_Rules)
 *                 jobs.solo_operator     true when one person runs everything: they give a job to themselves, set its time and
 *                                        close it with a written statement (ZJOB_Jobs::solo())
 *                 jobs.time_rule         ask | own | office: who sets the time of a job, and who asks (ZJOB_Set_Time)
 *                 jobs.log_repair        { on, products, work }: "Log a repair" and its two lists (ZJOB_Admin_People)
 *                 jobs.accepted_without_salesperson  { people, administrators }: who hears of such an estimate
 *                 jobs.group_homes       whether a customer's estimates at one house share a card
 *                 jobs.purchase_orders   { prefix, separator, stock_word, drop_zeros, supplier_invoices_shown_to, required }
 *                                        (ZJOB_Project_Orders::clean_po)
 *                 jobs.orders            { operators_see_costs } (ZJOB_Project_Orders::rules())
 *                 jobs.order_checks      what to check before an order is confirmed: a list (ZJOB_Order_Checks)
 *                 jobs.repair_words      the words that make a line a repair; they replace Core's (ZJOB_Project_Types)
 *                 jobs.count_words       what the business counts, so that "Total 250 tiles" is no amount (Zjob_Project_Resolver)
 *                 jobs.teams_see_projects  true when somebody on a team may open every Project of the team (ZJOB_Part_Teams)
 *                 jobs.photo_notes_for   people | open: who "This Project's people" are for a drawing or a note on one of its
 *                                        photos, the ones confirmed on it or everybody who may open it (ZJOB_Part_Marks)
 *   org.yml       project_teams          who works a line of work together: [ { key, label, people: [initials], can: an ability
 *                                        of Team Roles }, … ] (ZJOB_Part_Teams)
 *                 project_types          the kinds of project: [ { slug, label }, … ], or slug: label
 *                 repair_type            the one of them that means service and repairs
 *   mappings.yml  jobs.crm               { tag, outcome, stages: { <kind of job>: <stage> }, follow, moves: [ { stage, who, says } ],
 *                                        sources: [names] }: names in the CRM account, whose move each stage is, and where
 *                                        customers come from (ZJOB_Rules)
 *
 * Registered on the Identity Pack's consumer registry (`zdz_identity_pack_consumers`). Every value is checked the way
 * the setting's own reader checks it; a value that fails is refused and listed. Revert puts each option back exactly
 * as it was, including "not set at all".
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-rules.php';
require_once __DIR__ . '/class-zjob-set-time.php';
require_once __DIR__ . '/class-zjob-project-types.php';
require_once __DIR__ . '/class-zjob-stage-rules.php';
require_once __DIR__ . '/parts/class-zjob-part-teams.php';
require_once __DIR__ . '/parts/class-zjob-part-marks.php';
require_once __DIR__ . '/class-zjob-admin-people.php';

class ZJOB_Pack {

	public static function register( $consumers ) {
		$consumers         = is_array( $consumers ) ? $consumers : array();
		$consumers['jobs'] = array(
			'label'    => __( 'Jobs', 'zorderz' ),
			'files'    => array( 'org', 'mappings', 'flows', 'territories', 'rules' ),
			'paths'    => array( 'org' => array( 'project_types', 'repair_type', 'project_teams' ), 'mappings' => array( 'order_forms', 'jobs.crm' ), 'flows' => array( 'steps', 'projects' ), 'territories' => array( 'property_lots' ), 'rules' => array( 'marketing.sign_homes', 'jobs.ask_finished', 'jobs.solo_operator', 'jobs.time_rule', 'jobs.rules', 'jobs.repair_words', 'jobs.purchase_orders', 'jobs.orders', 'jobs.order_checks', 'jobs.teams_see_projects', 'jobs.photo_notes_for', 'jobs.log_repair', 'jobs.accepted_without_salesperson', 'jobs.group_homes', 'jobs.count_words' ) ),
			'preview'  => array( __CLASS__, 'preview' ),
			'apply'    => array( __CLASS__, 'apply' ),
			'snapshot' => array( __CLASS__, 'snapshot' ),
			'restore'  => array( __CLASS__, 'restore' ),
		);
		return $consumers;
	}

	/**
	 * What the pack would write: option => value, plus what was refused. PURE apart from the form check.
	 *
	 * @return array{write:array,refused:array}
	 */
	public static function plan( array $files ): array {
		$out   = array( 'write' => array(), 'refused' => array() );
		$forms = $files['mappings']['order_forms'] ?? null;
		if ( is_array( $forms ) ) {
			$keep = array();
			foreach ( $forms as $k => $f ) {
				$key = sanitize_key( (string) $k );
				if ( '' === $key || 'materials' === $key ) {
					$out['refused'][] = array( 'path' => 'mappings.order_forms.' . $k, 'why' => __( 'a form needs its own key, other than "materials"', 'zorderz' ) );
					continue;
				}
				if ( is_array( $f ) && isset( $f['paper'] ) && is_array( $f['paper'] ) ) {
					foreach ( array( 'pdf', 'xlsx' ) as $kind ) {
						if ( isset( $f['paper'][ $kind ] ) && is_array( $f['paper'][ $kind ] ) ) {
							$f['paper'][ $kind ]['where'] = 'site'; // a pack never points at Core's own files
						}
					}
				}
				if ( null === ZJOB_Project_Orders::clean_form( $f ) ) {
					$out['refused'][] = array( 'path' => 'mappings.order_forms.' . $key, 'why' => __( 'not a form: it needs at least one field with a key and a label', 'zorderz' ) );
					continue;
				}
				$keep[ $key ] = $f;
			}
			$out['write'][ ZJOB_Project_Orders::OPT_FORMS ] = $keep;
		}
		$steps = $files['flows']['steps'] ?? null;
		if ( is_array( $steps ) ) {
			$rules = array();
			foreach ( array( 'order', 'cut' ) as $s ) {
				if ( isset( $steps[ $s ]['kinds'] ) ) {
					$rules[ $s ] = array( 'kinds' => array_values( array_filter( array_map( static function ( $k ) {
						return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) );
					}, (array) $steps[ $s ]['kinds'] ) ) ) );
				}
			}
			if ( isset( $steps['invoice']['when'] ) ) {
				if ( in_array( $steps['invoice']['when'], array( 'accepted', 'finished' ), true ) ) {
					$rules['invoice'] = array( 'when' => $steps['invoice']['when'] );
				} else {
					$out['refused'][] = array( 'path' => 'flows.steps.invoice.when', 'why' => __( 'it is either "accepted" or "finished"', 'zorderz' ) );
				}
			}
			if ( $rules ) {
				$out['write'][ ZJOB_My_Next::RULES_OPTION ] = $rules;
			}
		}
		if ( isset( $files['territories']['property_lots'] ) ) {
			$lots = ZJOB_Parcels::clean( $files['territories']['property_lots'] );
			if ( $lots ) {
				$out['write'][ ZJOB_Parcels::OPTION ] = $lots;
			} else {
				$out['refused'][] = array( 'path' => 'territories.property_lots', 'why' => __( 'not a layer: it needs an https address ending in /query, and the names of its lot, number and street fields', 'zorderz' ) );
			}
		}
		if ( isset( $files['rules']['marketing']['sign_homes'] ) ) {
			$keep = array();
			foreach ( (array) $files['rules']['marketing']['sign_homes'] as $k => $v ) {
				$between = ZJOB_Sign_Homes::LIMITS[ $k ] ?? null;
				if ( $between && 1 === preg_match( '/\A\d{1,5}\z/', is_scalar( $v ) ? (string) $v : '' ) && (int) $v >= $between[0] && (int) $v <= $between[1] ) {
					$keep[ $k ] = (int) $v;
					continue;
				}
				$out['refused'][] = array(
					'path' => 'rules.marketing.sign_homes.' . $k,
					'why'  => $between
						/* translators: 1: the smallest number, 2: the largest */
						? sprintf( __( 'a whole number from %1$d to %2$d', 'zorderz' ), $between[0], $between[1] )
						: __( 'it holds days, near_days and near_m', 'zorderz' ),
				);
			}
			if ( $keep ) {
				$out['write'][ ZJOB_Sign_Homes::OPTION ] = $keep;
			}
		}
		if ( isset( $files['rules']['jobs']['ask_finished'] ) ) {
			$ask  = $files['rules']['jobs']['ask_finished'];
			$keep = ZJOB_Ask_Finished::clean( $ask );
			if ( null !== $keep && ( ! isset( $ask['minutes'] ) || (string) $keep['minutes'] === (string) ( is_scalar( $ask['minutes'] ) ? $ask['minutes'] : '' ) ) ) {
				$out['write'][ ZJOB_Ask_Finished::OPTION ] = $keep;
			} else {
				/* translators: 1: the smallest number, 2: the largest */
				$out['refused'][] = array( 'path' => 'rules.jobs.ask_finished', 'why' => sprintf( __( 'it holds on (true or false) and minutes (%1$d to %2$d)', 'zorderz' ), ...ZJOB_Ask_Finished::LIMITS ) );
			}
		}
		self::plan_work( $files, $out );
		return $out;
	}

	/** Every option this pack writes: where in the pack it is from. */
	const OPTIONS = array(
		'zjob_order_forms'    => array( 'mappings', 'order_forms' ),
		'zjob_step_rules'     => array( 'flows', 'steps' ),
		'zjob_stage_rules'    => array( 'flows', 'projects' ),
		'zjob_property_lots'  => array( 'territories', 'property_lots' ),
		'zjob_sign_homes'     => array( 'rules', 'marketing.sign_homes' ),
		'zjob_ask_finished'   => array( 'rules', 'jobs.ask_finished' ),
		'zjob_solo_operator'  => array( 'rules', 'jobs.solo_operator' ),
		'zjob_time_rule'      => array( 'rules', 'jobs.time_rule' ),
		'zjob_rules'          => array( 'rules', 'jobs.rules' ),
		'zjob_repair_words'   => array( 'rules', 'jobs.repair_words' ),
		'zjob_amount_count_words' => array( 'rules', 'jobs.count_words' ),
		'zjob_order_po'       => array( 'rules', 'jobs.purchase_orders' ),
		'zjob_order_rules'    => array( 'rules', 'jobs.orders' ),
		'zjob_order_checks'   => array( 'rules', 'jobs.order_checks' ),
		'zjob_crm_names'      => array( 'mappings', 'jobs.crm' ),
		'zjob_project_types'  => array( 'org', 'project_types' ),
		'zjob_repair_type'    => array( 'org', 'repair_type' ),
		'zjob_project_teams'  => array( 'org', 'project_teams' ),
		'zjob_teams_see'      => array( 'rules', 'jobs.teams_see_projects' ),
		'zjob_marks_for'      => array( 'rules', 'jobs.photo_notes_for' ),
	) + self::PEOPLE;

	/** Those of them that are ZJOB_Admin_People's. */
	const PEOPLE = array(
		'zjob_step_owners'     => array( 'flows', 'steps' ),
		'zjob_log_repair'      => array( 'rules', 'jobs.log_repair' ),
		'zjob_repair_products' => array( 'rules', 'jobs.log_repair.products' ),
		'zjob_repair_work'     => array( 'rules', 'jobs.log_repair.work' ),
		'zjob_accept_fallback' => array( 'rules', 'jobs.accepted_without_salesperson' ),
		'zjob_group_homes'     => array( 'rules', 'jobs.group_homes' ),
	);

	/** The kinds of project, the words for a repair, the numbers and the names in the CRM. */
	private static function plan_work( array $files, array &$out ): void {
		$refuse = static function ( string $path, string $why ) use ( &$out ) {
			$out['refused'][] = array( 'path' => $path, 'why' => $why );
		};
		$out['write'] += ZJOB_Admin_People::plan( $files, $refuse );
		$org           = is_array( $files['org'] ?? null ) ? $files['org'] : array();
		if ( isset( $org['project_types'] ) ) {
			$kinds = array();
			foreach ( is_array( $org['project_types'] ) ? $org['project_types'] : array() as $k => $v ) {
				$slug  = strtolower( (string) preg_replace( '/[^a-z0-9_]/i', '', (string) ( is_array( $v ) ? ( $v['slug'] ?? '' ) : $k ) ) );
				$label = trim( wp_strip_all_tags( is_array( $v ) ? (string) ( $v['label'] ?? $slug ) : ( is_scalar( $v ) ? (string) $v : '' ) ) );
				if ( '' === $slug || '' === $label ) {
					$refuse( 'org.project_types.' . $k, __( 'each kind needs a slug (letters, digits, underscores) and a label', 'zorderz' ) );
					continue;
				}
				$kinds[ $slug ] = $label;
			}
			if ( $kinds ) {
				$out['write'][ ZJOB_Project_Types::OPTION ] = array_slice( $kinds, 0, ZJOB_Project_Types::MAX_TYPES, true );
			}
		}
		if ( isset( $org['repair_type'] ) ) {
			$kinds = $out['write'][ ZJOB_Project_Types::OPTION ] ?? ZJOB_Project_Types::types();
			$slug  = is_scalar( $org['repair_type'] ) ? sanitize_key( (string) $org['repair_type'] ) : '';
			if ( isset( $kinds[ $slug ] ) ) {
				$out['write'][ ZJOB_Project_Types::REPAIR_OPTION ] = $slug;
			} else {
				$refuse( 'org.repair_type', __( 'it is not one of the kinds of project', 'zorderz' ) );
			}
		}
		if ( isset( $org['project_teams'] ) ) {
			$bad   = array();
			$teams = ZJOB_Part_Teams::clean( $org['project_teams'], $bad );
			foreach ( $bad as $i => $why ) {
				$refuse( 'org.project_teams.' . ( $i + 1 ), $why );
			}
			if ( $teams ) {
				$out['write'][ ZJOB_Part_Teams::OPTION ] = $teams;
			}
		}
		$jobs = is_array( $files['rules']['jobs'] ?? null ) ? $files['rules']['jobs'] : array();
		if ( isset( $jobs['solo_operator'] ) ) {
			if ( is_bool( $jobs['solo_operator'] ) ) {
				$out['write']['zjob_solo_operator'] = $jobs['solo_operator'] ? 1 : 0;
			} else {
				$refuse( 'rules.jobs.solo_operator', __( 'true or false', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['time_rule'] ) ) {
			if ( is_string( $jobs['time_rule'] ) && isset( ZJOB_Set_Time::choices()[ $jobs['time_rule'] ] ) ) {
				$out['write'][ ZJOB_Set_Time::OPTION ] = $jobs['time_rule'];
			} else {
				$refuse( 'rules.jobs.time_rule', __( 'it is "ask", "own", or "office"', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['teams_see_projects'] ) ) {
			if ( is_bool( $jobs['teams_see_projects'] ) ) {
				$out['write'][ ZJOB_Part_Teams::SEE_OPTION ] = $jobs['teams_see_projects'] ? 1 : 0;
			} else {
				$refuse( 'rules.jobs.teams_see_projects', __( 'true or false', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['photo_notes_for'] ) ) {
			if ( in_array( $jobs['photo_notes_for'], array( 'people', 'open' ), true ) ) {
				$out['write'][ ZJOB_Part_Marks::FOR_OPTION ] = $jobs['photo_notes_for'];
			} else {
				$refuse( 'rules.jobs.photo_notes_for', __( 'it is either "people" or "open"', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['repair_words'] ) ) {
			$words = ZJOB_Project_Types::clean_words( $jobs['repair_words'] );
			if ( $words ) {
				$out['write'][ ZJOB_Project_Types::WORDS_OPTION ] = $words;
			} else {
				$refuse( 'rules.jobs.repair_words', __( 'a list of words', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['count_words'] ) ) {
			$words = ZJOB_Project_Types::clean_words( $jobs['count_words'] );
			if ( $words ) {
				$out['write'][ Zjob_Project_Resolver::COUNT_WORDS ] = $words;
			} else {
				$refuse( 'rules.jobs.count_words', __( 'a list of words', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['order_checks'] ) ) {
			$bad  = array();
			$keep = ZJOB_Order_Checks::clean( $jobs['order_checks'], $bad );
			foreach ( $bad as $k => $why ) {
				$refuse( 'rules.jobs.order_checks.' . $k, $why );
			}
			if ( $keep || array() === $jobs['order_checks'] ) {
				$out['write'][ ZJOB_Order_Checks::OPTION ] = $keep;
			}
		}
		$parts = array(
			ZJOB_Rules::OPTION           => array( 'rules.jobs.rules', $jobs['rules'] ?? null, array( 'ZJOB_Rules', 'clean' ) ),
			ZJOB_Rules::CRM_OPTION       => array( 'mappings.jobs.crm', $files['mappings']['jobs']['crm'] ?? null, array( 'ZJOB_Rules', 'clean_crm' ) ),
			ZJOB_Stage_Rules::OPTION     => array( 'flows.projects', $files['flows']['projects'] ?? null, array( 'ZJOB_Stage_Rules', 'clean' ) ),
			ZJOB_Project_Orders::OPT_PO  => array( 'rules.jobs.purchase_orders', $jobs['purchase_orders'] ?? null, array( 'ZJOB_Project_Orders', 'clean_po' ) ),
			ZJOB_Project_Orders::OPT_RULES => array( 'rules.jobs.orders', $jobs['orders'] ?? null, array( 'ZJOB_Project_Orders', 'clean_rules' ) ),
		);
		foreach ( $parts as $opt => $p ) {
			if ( null === $p[1] ) {
				continue;
			}
			$bad  = array();
			$keep = call_user_func_array( $p[2], array( $p[1], &$bad ) );
			foreach ( $bad as $k => $why ) {
				$refuse( $p[0] . '.' . $k, $why );
			}
			if ( $keep ) {
				$was                  = get_option( $opt, array() );
				$out['write'][ $opt ] = $keep + ( is_array( $was ) ? $was : array() ); // a part the pack leaves out stays as it is
			}
		}
	}

	public static function preview( array $files ) {
		$plan = self::plan( $files );
		$rows = array();
		foreach ( $plan['write'] as $opt => $val ) {
			$was = get_option( $opt, null );
			if ( $was === $val || ( is_scalar( $was ) && is_scalar( $val ) && (string) $was === (string) $val ) ) { // a database gives a number back as text
				continue;
			}
			list( $file, $path ) = self::OPTIONS[ $opt ];
			$rows[] = array(
				'file' => $file,
				'path' => $path,
				'from' => null === $was ? __( '(none)', 'zorderz' ) : self::words( $opt, $was ),
				'to'   => self::words( $opt, $val ),
			);
		}
		foreach ( $plan['refused'] as $r ) {
			$rows[] = array( 'file' => strtok( $r['path'], '.' ), 'path' => $r['path'], 'from' => '', 'to' => __( 'refused: ', 'zorderz' ) . $r['why'] );
		}
		return $rows;
	}

	private static function words( string $opt, $v ): string {
		if ( isset( self::PEOPLE[ $opt ] ) ) {
			return ZJOB_Admin_People::words( $opt, $v );
		}
		if ( ZJOB_Project_Orders::OPT_FORMS === $opt ) {
			$bits = array();
			foreach ( (array) $v as $k => $f ) {
				$bits[] = $k . ( empty( $f['paper'] ) ? '' : ' (' . __( 'with paper', 'zorderz' ) . ')' );
			}
			return $bits ? implode( ', ', $bits ) : __( 'no forms', 'zorderz' );
		}
		if ( ZJOB_Parcels::OPTION === $opt ) {
			$v = is_array( $v ) ? $v : array();
			return trim( (string) ( $v['label'] ?? '' ) . ' ' . (string) ( $v['url'] ?? '' ) );
		}
		if ( ZJOB_Ask_Finished::OPTION === $opt ) {
			$v = ZJOB_Ask_Finished::clean( $v );
			/* translators: %d: minutes */
			return $v && $v['on'] ? sprintf( __( 'on, after %d minutes', 'zorderz' ), $v['minutes'] ) : __( 'off', 'zorderz' );
		}
		if ( in_array( $opt, array( 'zjob_solo_operator', ZJOB_Part_Teams::SEE_OPTION ), true ) ) {
			return $v ? __( 'on', 'zorderz' ) : __( 'off', 'zorderz' );
		}
		if ( in_array( $opt, array( ZJOB_Set_Time::OPTION, ZJOB_Part_Marks::FOR_OPTION ), true ) ) {
			return is_string( $v ) ? $v : '';
		}
		if ( ZJOB_Order_Checks::OPTION === $opt ) {
			return implode( ', ', array_column( is_array( $v ) ? $v : array(), 'id' ) );
		}
		$bits = array();
		if ( ZJOB_Project_Orders::OPT_PO === $opt && is_array( $v ) ) {
			$v = array_intersect_key( $v, array_flip( array( 'prefix', 'sep', 'stock_prefix', 'drop_zeros', 'bills', 'required' ) ) );
		}
		if ( in_array( $opt, array( ZJOB_Project_Orders::OPT_PO, ZJOB_Project_Orders::OPT_RULES, ZJOB_Stage_Rules::OPTION, ZJOB_Rules::OPTION, ZJOB_Rules::CRM_OPTION, ZJOB_Project_Types::OPTION, ZJOB_Project_Types::REPAIR_OPTION, ZJOB_Project_Types::WORDS_OPTION, ZJOB_Part_Teams::SEE_OPTION, ZJOB_Part_Marks::FOR_OPTION ), true ) ) {
			return is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		if ( ZJOB_Part_Teams::OPTION === $opt ) {
			return implode( ', ', array_column( ZJOB_Part_Teams::clean( $v ), 'label' ) );
		}
		if ( ZJOB_Sign_Homes::OPTION === $opt ) {
			foreach ( (array) $v as $k => $n ) {
				$bits[] = $k . ': ' . (int) $n;
			}
			return implode( ', ', $bits );
		}
		foreach ( (array) $v as $s => $r ) {
			$bits[] = $s . ': ' . ( isset( $r['when'] ) ? (string) $r['when'] : implode( ', ', (array) ( $r['kinds'] ?? array() ) ) );
		}
		return implode( '; ', $bits );
	}

	public static function snapshot( array $files = array(), $slug = '' ) {
		$keep = array();
		foreach ( array_keys( self::plan( $files )['write'] ) as $opt ) {
			$keep[ $opt ] = get_option( $opt, null );
		}
		return $keep;
	}

	public static function apply( array $files, $slug = '' ) {
		$plan = self::plan( $files );
		$msgs = array();
		foreach ( $plan['write'] as $opt => $val ) {
			update_option( $opt, $val, false );
			if ( ZJOB_Project_Orders::OPT_FORMS === $opt ) {
				$n = count( (array) $val );
				/* translators: %d: forms. */
				$msgs[] = sprintf( _n( 'Jobs: %d supplier order form applied. Upload its blank in Settings → Zorderz Jobs.', 'Jobs: %d supplier order forms applied. Upload the blank of each in Settings → Zorderz Jobs.', $n, 'zorderz' ), $n );
			} elseif ( ZJOB_Parcels::OPTION === $opt ) {
				$msgs[] = __( 'Jobs: the region\'s property lots are applied. They are read a street at a time, as photos need them.', 'zorderz' );
			} elseif ( ZJOB_Sign_Homes::OPTION === $opt ) {
				$msgs[] = __( 'Jobs: how long a finished home is offered for a yard sign, and what counts as work near a corner, are applied.', 'zorderz' );
			} elseif ( ZJOB_Ask_Finished::OPTION === $opt ) {
				$msgs[] = $val['on'] ? __( 'Jobs: whether work is finished is asked after the camera.', 'zorderz' ) : __( 'Jobs: whether work is finished is not asked after the camera.', 'zorderz' );
			} elseif ( 'zjob_solo_operator' === $opt ) {
				$msgs[] = $val ? __( 'Jobs: one person runs everything. Jobs can be given to yourself, and closed with a written statement.', 'zorderz' ) : __( 'Jobs: single-operator mode is off. A second person signs a job off.', 'zorderz' );
			} elseif ( ZJOB_Rules::OPTION === $opt ) {
				$msgs[] = __( 'Jobs: the rules for finishing and closing a job are applied.', 'zorderz' );
			} elseif ( ZJOB_Stage_Rules::OPTION === $opt ) {
				$msgs[] = __( 'Jobs: how the Projects list is sorted, what finished work is called, and why a Project is closed out are applied.', 'zorderz' );
			} elseif ( ZJOB_Rules::CRM_OPTION === $opt ) {
				$msgs[] = __( 'Jobs: the names used in the CRM are applied.', 'zorderz' );
			} elseif ( ZJOB_Project_Orders::OPT_PO === $opt ) {
				$msgs[] = __( 'Jobs: the way purchase orders are numbered is applied. Orders already placed keep their number.', 'zorderz' );
			} elseif ( ZJOB_Project_Orders::OPT_RULES === $opt ) {
				$msgs[] = $val['operators_see_costs'] ? __( 'Jobs: the people who check and order materials see what the supplier charges.', 'zorderz' ) : __( 'Jobs: what the supplier charges is shown to administrators only.', 'zorderz' );
			} elseif ( ZJOB_Order_Checks::OPTION === $opt ) {
				/* translators: %d: how many checks. */
				$msgs[] = sprintf( _n( 'Jobs: %d check for material orders applied.', 'Jobs: %d checks for material orders applied.', count( (array) $val ), 'zorderz' ), count( (array) $val ) );
			} elseif ( ZJOB_Project_Types::OPTION === $opt ) {
				/* translators: %d: kinds of project. */
				$msgs[] = sprintf( _n( 'Jobs: %d kind of project applied.', 'Jobs: %d kinds of project applied.', count( (array) $val ), 'zorderz' ), count( (array) $val ) );
			} elseif ( ZJOB_Project_Types::REPAIR_OPTION === $opt || ZJOB_Project_Types::WORDS_OPTION === $opt ) {
				$msgs[] = __( 'Jobs: what counts as a repair is applied.', 'zorderz' );
			} elseif ( ZJOB_Part_Teams::OPTION === $opt ) {
				/* translators: %d: teams. */
				$msgs[] = sprintf( _n( 'Jobs: %d team of Projects applied.', 'Jobs: %d teams of Projects applied.', count( (array) $val ), 'zorderz' ), count( (array) $val ) );
			} elseif ( ZJOB_Part_Teams::SEE_OPTION === $opt ) {
				$msgs[] = $val ? __( 'Jobs: somebody on a team may open every Project of the team, without its amounts.', 'zorderz' ) : __( 'Jobs: being on a team opens no Project.', 'zorderz' );
			} elseif ( ZJOB_Part_Marks::FOR_OPTION === $opt ) {
				$msgs[] = __( 'Jobs: who sees the drawings and notes on a Project\'s photos is applied.', 'zorderz' );
			} elseif ( isset( self::PEOPLE[ $opt ] ) ) {
				$msgs[] = ZJOB_Admin_People::applied( $opt );
			} else {
				$msgs[] = __( 'Jobs: the kinds of work that open an order or a shop prep step are applied.', 'zorderz' );
			}
		}
		foreach ( $plan['refused'] as $r ) {
			/* translators: 1: pack path, 2: reason. */
			$msgs[] = sprintf( __( 'Jobs: %1$s refused, %2$s.', 'zorderz' ), $r['path'], $r['why'] );
		}
		if ( class_exists( 'ZJOB_Project_Orders' ) ) {
			ZJOB_Project_Orders::flush_memo();
		}
		ZJOB_Project_Types::flush_memo();
		ZJOB_Stage_Rules::flush_memo();
		ZJOB_Part_Teams::flush_memo();
		ZJOB_Admin_People::flush_memo();
		return array_values( array_unique( $msgs ) );
	}

	public static function restore( $kept ) {
		if ( ! is_array( $kept ) ) {
			return array( __( 'nothing to put back.', 'zorderz' ) );
		}
		foreach ( $kept as $opt => $val ) {
			if ( ! isset( self::OPTIONS[ $opt ] ) ) {
				continue;
			}
			if ( null === $val ) {
				delete_option( $opt );
			} else {
				update_option( $opt, $val, false );
			}
		}
		ZJOB_Project_Types::flush_memo();
		ZJOB_Stage_Rules::flush_memo();
		return array( __( 'Jobs: what the pack had set is put back as it was.', 'zorderz' ) );
	}
}
