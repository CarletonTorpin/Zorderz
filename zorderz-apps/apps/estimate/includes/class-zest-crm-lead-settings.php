<?php
/**
 * ZEST_Crm_Lead_Settings - what the business says about its estimates' leads in the CRM (Zorderz -> Settings, option
 * zest_crm_lead), and the Identity Pack's part of it.
 *
 *   desk          make a lead when an estimate is first emailed from the Document desk (off until an administrator says so)
 *   estimates     make a lead when an estimate is made in Estimates (its own switch, off until an administrator says so)
 *   number_field  the lead's custom field that holds the estimate's number, by the name it has in the CRM
 *   stage         the stage a new lead starts in, by its name (or id) in the CRM
 *   accepted      the stage a lead moves to when its estimate is accepted, the same way (ZEST_Accept_Crm)
 *   pipelines     catalog item id => the pipeline its leads go in, by its name (or id) in the CRM
 *
 * The names answer the CRM mappings (filter zdz_crm_mappings), which everything of Estimates that touches a lead reads. A
 * mapping that other code sets already is left as it is. Nothing named: nothing is sent, and the CRM's defaults stand.
 *
 *   mappings.yml
 *     crm:
 *       desk_leads: true
 *       estimate_leads: true
 *       number_field: "Estimate Number"
 *       lead_stage: "New estimate"
 *       accepted_stage: "Order"
 *       lead_pipelines: { "sample-unit": "Installations" }
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Crm_Lead_Settings {

	const OPTION        = 'zest_crm_lead';
	const NAME_MAX      = 100;
	const PIPELINES_MAX = 100;

	public static function init(): void {
		add_filter( 'zdz_crm_mappings', array( __CLASS__, 'mappings' ), 5 );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ), 11 );   // under the desk's own
	}

	public static function register(): void {
		register_setting( 'zdz_core_settings_group', self::OPTION, array(
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => array( __CLASS__, 'clean' ),
		) );
	}

	/* ------------------------------------------------------------------ what is kept */

	/** @return array{desk:bool, estimates:bool, number_field:string, stage:string, accepted:string, pipelines:array<string,string>} */
	public static function get(): array {
		$v = get_option( self::OPTION, array() );
		$v = is_array( $v ) ? $v : array();
		return array(
			'desk'         => ! empty( $v['desk'] ),
			'estimates'    => ! empty( $v['estimates'] ),
			'number_field' => self::name( $v['number_field'] ?? '' ),
			'stage'        => self::name( $v['stage'] ?? '' ),
			'accepted'     => self::name( $v['accepted'] ?? '' ),
			'pipelines'    => array_filter( array_map( array( __CLASS__, 'name' ), is_array( $v['pipelines'] ?? null ) ? $v['pipelines'] : array() ), 'strlen' ),
		);
	}

	/** Are leads made for the estimates of the Document desk? */
	public static function desk(): bool {
		return self::get()['desk'];
	}

	/** Are leads made for the estimates made in Estimates? */
	public static function estimates(): bool {
		return self::get()['estimates'];
	}

	/** One line of text as the CRM names something. */
	private static function name( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F\s]+/u', ' ', wp_strip_all_tags( (string) $v ) ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, self::NAME_MAX, 'UTF-8' ) : substr( $v, 0, self::NAME_MAX );
	}

	/**
	 * What the form (or a pack) sends. The pipelines come as a list, or as typed: one "item = pipeline" a line, the item by its
	 * name in the catalog or by its id. An id is kept even when the catalog does not have it (yet); a name it does not have is
	 * left out, and the settings page says which line that was.
	 */
	public static function clean( $v ): array {
		$v     = is_array( $v ) ? $v : array();
		$pipes = $v['pipelines'] ?? array();
		if ( is_string( $pipes ) ) {
			$typed = array();
			$left  = array();
			foreach ( (array) preg_split( '/\R/u', $pipes ) as $l ) {
				$p = explode( '=', (string) $l, 2 );
				if ( 2 === count( $p ) && '' !== self::item_id( $p[0] ) && '' !== self::name( $p[1] ) ) {
					$typed[ trim( $p[0] ) ] = $p[1];
				} elseif ( '' !== self::name( $l ) ) {
					$left[] = '"' . self::name( $l ) . '"';
				}
			}
			$pipes = $typed;
			if ( $left && function_exists( 'add_settings_error' ) ) {
				/* translators: %s: the lines that were left out, in quotes */
				add_settings_error( self::OPTION, 'zest_crm_pipelines', esc_html( sprintf( __( 'Pipelines: these lines were left out: %s. Type an item of your catalog, an equals sign, and the pipeline.', 'zorderz' ), implode( ', ', array_slice( $left, 0, 5 ) ) ) ) );
			}
		}
		$out = array();
		foreach ( is_array( $pipes ) ? $pipes : array() as $item => $name ) {
			$id   = self::item_id( (string) $item );
			$name = self::name( $name );
			if ( '' !== $id && '' !== $name && count( $out ) < self::PIPELINES_MAX ) {
				$out[ $id ] = $name;
			}
		}
		return array( 'desk' => empty( $v['desk'] ) ? 0 : 1, 'estimates' => empty( $v['estimates'] ) ? 0 : 1, 'number_field' => self::name( $v['number_field'] ?? '' ), 'stage' => self::name( $v['stage'] ?? '' ), 'accepted' => self::name( $v['accepted'] ?? '' ), 'pipelines' => $out );
	}

	/** A catalog item's id has this shape. */
	const ITEM = '/^[a-z0-9][a-z0-9_-]{0,79}\z/';

	/** The catalog's id for an item given by its name or its id; '' for neither. */
	private static function item_id( string $asked ): string {
		$asked = trim( $asked );
		foreach ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'all' ) ? (array) ZDZ_Item_Engine::all() : array() as $id => $it ) {
			if ( '' !== $asked && 0 === strcasecmp( trim( (string) ( $it['display_name'] ?? '' ) ), $asked ) ) {
				return (string) $id;
			}
		}
		return 1 === preg_match( self::ITEM, $asked ) ? $asked : '';
	}

	/* ------------------------------------------------------------------ the CRM mappings */

	/** Filter zdz_crm_mappings: { kind => { id => { external_id, name } } }, what the business named added where nothing is. */
	public static function mappings( $map ): array {
		$map = is_array( $map ) ? $map : array();
		$own = self::get();
		$add = array( 'custom_fields' => array( 'billing_document_number' => $own['number_field'] ), 'milestones' => array( 'new_estimate' => $own['stage'], 'accepted' => $own['accepted'] ), 'pipelines' => $own['pipelines'] );
		foreach ( $add as $kind => $rows ) {
			foreach ( $rows as $id => $name ) {
				if ( '' !== $name && '' === (string) ( $map[ $kind ][ $id ]['external_id'] ?? '' ) ) {
					$map[ $kind ][ $id ] = array( 'external_id' => $name, 'name' => $name );
				}
			}
		}
		return $map;
	}

	/* ------------------------------------------------------------------ the Identity Pack */

	const PACK = array( 'crm.desk_leads' => 'desk', 'crm.estimate_leads' => 'estimates', 'crm.number_field' => 'number_field', 'crm.lead_stage' => 'stage', 'crm.accepted_stage' => 'accepted', 'crm.lead_pipelines' => 'pipelines' );

	public static function pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['estimate-crm-leads'] = ZDZ_Identity_Pack::option_consumer( __( 'Estimates: leads in the CRM', 'zorderz' ), 'mappings', array_keys( self::PACK ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	/** mappings.yml: each value checked, and written into the one option. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		foreach ( self::PACK as $path => $key ) {
			if ( ! array_key_exists( $path, $data ) ) {
				continue;
			}
			$v = $data[ $path ];
			if ( 'desk' === $key || 'estimates' === $key ) {
				$ok  = is_bool( $v );
				$new = $v ? 1 : 0;
				$why = __( 'true or false.', 'zorderz' );
			} elseif ( 'pipelines' === $key ) {
				$ok  = is_array( $v ) && $v && count( $v ) <= self::PIPELINES_MAX;
				$new = array();
				foreach ( $ok ? $v : array() as $item => $name ) {
					$ok = $ok && 1 === preg_match( self::ITEM, (string) $item ) && is_scalar( $name ) && '' !== self::name( $name );
					$new[ (string) $item ] = self::name( $name );
				}
				$why = sprintf( /* translators: %d: a number */ __( 'A map of at most %d catalog item ids to a pipeline\'s name in the CRM.', 'zorderz' ), self::PIPELINES_MAX );
			} else {
				$new = self::name( $v );
				$ok  = '' !== $new;
				$why = sprintf( /* translators: %d: a number */ __( 'One line of text, at most %d characters.', 'zorderz' ), self::NAME_MAX );
			}
			if ( ! $ok ) {
				$plan['refused'][] = array( 'path' => $path, 'why' => $why );
				continue;
			}
			ZDZ_Identity_Pack::plan_key( $plan, $path, self::OPTION, $key, $new );
		}
		return $plan;
	}

	/* ------------------------------------------------------------------ the settings screen */

	/** How the leads of the desk's estimates (ZEST_Desk_Lead::DOC) or of those made in Estimates (::ROW) stand, in one line. */
	private static function standing( string $kind ): string {
		$s = ZEST_Desk_Lead::standing( $kind );
		if ( null === $s ) {
			return __( 'How the leads stand could not be read just now.', 'zorderz' );
		}
		/* translators: 1: how many leads are there, 2: how many are still to be made */
		$out = sprintf( __( 'In the last 90 days: %1$d in the CRM, %2$d waiting.', 'zorderz' ), $s['there'], $s['waiting'] );
		if ( $s['missing'] ) {
			$some = implode( ', ', array_slice( $s['missing'], 0, 10 ) );
			/* translators: 1: how many, 2: their numbers */
			$out .= ' ' . sprintf( __( 'Not made: %1$d (%2$s).', 'zorderz' ), count( $s['missing'] ), $some );
		}
		return $out;
	}

	public static function rows(): void {
		$v     = self::get();
		$lines = array();
		foreach ( $v['pipelines'] as $item => $name ) {
			$lines[] = $item . ' = ' . $name;
		}
		$there = class_exists( 'ZEST_Desk_Lead' );
		$ready = $there && ZEST_Crm_Lead::ready();
		$desk  = $ready && $v['desk'] ? self::standing( ZEST_Desk_Lead::DOC ) : '';
		$own   = $ready && $v['estimates'] ? self::standing( ZEST_Desk_Lead::ROW ) : '';
		if ( ! $v['estimates'] ) {
			$own = __( 'This is off: nothing is sent when an estimate is made here. Follow-ups and changes reach the CRM only for an estimate that has a lead already. Added measurements can have one made, when the person adding them says so.', 'zorderz' );
		}
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Estimates\' leads in the CRM', 'zorderz' ); ?></th>
			<td>
				<fieldset>
					<label style="display:block;"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[desk]" value="1" <?php checked( $v['desk'] ); ?> /> <?php esc_html_e( 'Make a lead when an estimate is first emailed from the Document desk', 'zorderz' ); ?></label>
					<p class="description" style="max-width:700px;"><?php esc_html_e( 'The lead is made in the background, once. An estimate made from one that has a lead already gets a note on that lead instead. When a billing system gives the estimate its own number, the lead learns it.', 'zorderz' ); ?></p>
					<?php if ( '' !== $desk ) : ?>
					<p><?php echo esc_html( $desk ); ?></p>
					<?php endif; ?>
					<label style="display:block;margin-top:14px;"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[estimates]" value="1" <?php checked( $v['estimates'] ); ?> /> <?php esc_html_e( 'Make a lead when an estimate is made in Estimates', 'zorderz' ); ?></label>
					<p class="description" style="max-width:700px;"><?php esc_html_e( 'The lead is made in the background, once: the customer, the lines with what was measured, the total and the salesperson. Follow-ups, changes and added measurements then go on it. An estimate keeps its one lead when it is changed, and when it is sent again from the Document desk. Estimates made before this was switched on get none, nor does one whose customer has no email address, phone number or street.', 'zorderz' ); ?></p>
					<?php if ( '' !== $own ) : ?>
					<p><?php echo esc_html( $own ); ?></p>
					<?php endif; ?>
					<?php if ( ! $ready ) : ?>
					<p><?php esc_html_e( 'No CRM is connected yet (Zorderz → Credentials), so nothing is made.', 'zorderz' ); ?></p>
					<?php endif; ?>
				</fieldset>
				<p><label for="zest-crm-number"><strong><?php esc_html_e( 'Field for the estimate\'s number', 'zorderz' ); ?></strong></label><br />
					<input type="text" id="zest-crm-number" class="regular-text" maxlength="<?php echo (int) self::NAME_MAX; ?>" name="<?php echo esc_attr( self::OPTION ); ?>[number_field]" value="<?php echo esc_attr( $v['number_field'] ); ?>" /></p>
				<p><label for="zest-crm-stage"><strong><?php esc_html_e( 'Stage a new lead starts in', 'zorderz' ); ?></strong></label><br />
					<input type="text" id="zest-crm-stage" class="regular-text" maxlength="<?php echo (int) self::NAME_MAX; ?>" name="<?php echo esc_attr( self::OPTION ); ?>[stage]" value="<?php echo esc_attr( $v['stage'] ); ?>" /></p>
				<p><label for="zest-crm-accepted"><strong><?php esc_html_e( 'Stage a lead moves to when its estimate is accepted', 'zorderz' ); ?></strong></label><br />
					<input type="text" id="zest-crm-accepted" class="regular-text" maxlength="<?php echo (int) self::NAME_MAX; ?>" name="<?php echo esc_attr( self::OPTION ); ?>[accepted]" value="<?php echo esc_attr( $v['accepted'] ); ?>" /><br />
					<span class="description"><?php esc_html_e( 'A note on the lead says so. Empty: an accepted estimate moves nothing in the CRM.', 'zorderz' ); ?></span></p>
				<p><label for="zest-crm-pipelines"><strong><?php esc_html_e( 'Pipelines', 'zorderz' ); ?></strong></label><br />
					<textarea id="zest-crm-pipelines" class="large-text code" rows="4" style="max-width:700px;" name="<?php echo esc_attr( self::OPTION ); ?>[pipelines]"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea></p>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'Type each name exactly as the CRM shows it. Pipelines: one a line, the item from your catalog, an equals sign, the pipeline. Leave a box empty to use the CRM\'s own default.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}
}
