<?php
/**
 * Zorderz Prep: the settings page (the rolls, how the shop cuts, which jobs are listed, internal orders, the Ai), the
 * leftover inventory page, and the hidden page that shows Prep inside the dashboard's frame.
 *
 * The keys of the CRM, the Ai and billing are set once for the whole site, in the theme's settings, never here.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Admin {

	const PAGE = 'zprep-settings';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	public static function register_admin_page(): void {
		add_menu_page(
			__( 'Prep', 'zorderz' ),
			__( 'Prep', 'zorderz' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_settings_page' ),
			'dashicons-image-crop',
			58
		);
		add_submenu_page( self::PAGE, __( 'Leftover Inventory', 'zorderz' ), __( 'Leftover Inventory', 'zorderz' ), 'manage_options', 'zprep-leftovers', array( __CLASS__, 'render_leftovers_page' ) );
		$hook = add_submenu_page( '', __( 'Prep', 'zorderz' ), __( 'Prep', 'zorderz' ), 'read', 'zprep-dashboard', array( __CLASS__, 'render_dashboard_page' ) );
		// A hidden page has no menu entry for WordPress to take its title from: give it one (PHP 8.1+ warns on none).
		if ( $hook ) {
			add_action(
				'load-' . $hook,
				function () {
					global $title;
					$title = __( 'Prep', 'zorderz' );
				}
			);
		}
	}

	public static function register_settings(): void {
		register_setting(
			'zprep_settings_group',
			'zprep_settings',
			array(
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => ZPREP_Settings::defaults(),
			)
		);
		register_setting( 'zprep_settings_group', ZPREP_Bring::OPT, array( 'type' => 'array', 'sanitize_callback' => array( 'ZPREP_Bring', 'sanitize' ), 'default' => array() ) );
		register_setting( 'zprep_settings_group', ZPREP_Crm::ACTIVITY_OPT, array( 'sanitize_callback' => 'absint', 'default' => 0 ) );
		// The billing sync's switch.
		register_setting(
			'zprep_settings_group',
			ZPREP_Billing::SYNC_OPT,
			array(
				'sanitize_callback' => static function ( $v ) { return 'yes' === $v ? 'yes' : 'no'; },
				'default'           => 'no',
			)
		);
		// How the business numbers a building's sides (one line the cut-list reader is told; empty keeps Core's).
		register_setting(
			'zprep_settings_group',
			ZPREP_Settings::SIDES_OPT,
			array(
				'sanitize_callback' => array( 'ZPREP_Settings', 'clean_side_convention' ),
				'default'           => '',
			)
		);
		// Internal orders: what an order may be for, the sheet the form starts from, what the material costs.
		register_setting(
			'zprep_settings_group',
			ZPREP_Settings::INTERNAL_OPT,
			array(
				'sanitize_callback' => array( __CLASS__, 'sanitize_internal_orders' ),
				'default'           => array(),
			)
		);
		register_setting(
			'zprep_settings_group',
			ZPREP_Settings::COST_RATES_OPT,
			array(
				'sanitize_callback' => array( __CLASS__, 'sanitize_cost_rates' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * The internal-orders settings as stored: { purposes, default_sheet }. From the settings page the purposes come
	 * as lines of "key,CODE,Label" and the sheet as two boxes; a value already in the stored shape (an Identity Pack
	 * writes one) is cleaned the same way. Whatever does not read as a purpose or a sheet is left out.
	 */
	public static function sanitize_internal_orders( $input ): array {
		$input = is_array( $input ) ? $input : array();
		if ( isset( $input['purposes_text'] ) ) {
			$list = array();
			self::say_unread(
				(string) $input['purposes_text'],
				static function ( string $line ): bool {
					$p = array_map( 'trim', explode( ',', $line, 3 ) );
					return 3 === count( $p ) && ZPREP_Settings::clean_internal_purposes( array( array( 'key' => $p[0], 'code' => $p[1], 'label' => $p[2] ) ) );
				},
				__( 'What an order may be for', 'zorderz' ),
				'stock,STK,For the shelf'
			);
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $input['purposes_text'] ) as $line ) {
				$parts = array_map( 'trim', explode( ',', $line, 3 ) ); // the label comes last, so it may hold a comma
				if ( 3 === count( $parts ) ) {
					$marks = array();
					$label = $parts[2];
					while ( preg_match( '/\s*\[(measured|customer|not counted)\]\s*$/i', $label, $m ) ) { // what the label ends with says more about such an order
						$marks[ strtolower( $m[1] ) ] = true;
						$label                        = substr( $label, 0, -strlen( $m[0] ) );
					}
					$list[] = array( 'key' => $parts[0], 'code' => $parts[1], 'label' => sanitize_text_field( $label ), 'sizes' => isset( $marks['measured'] ) ? 'measured' : '', 'customer' => isset( $marks['customer'] ), 'counted' => ! isset( $marks['not counted'] ) );
				}
			}
		} else {
			$list = $input['purposes'] ?? array();
		}
		$sheet = ( isset( $input['sheet_w'] ) || isset( $input['sheet_l'] ) )
			? array( 'w' => $input['sheet_w'] ?? 0, 'l' => $input['sheet_l'] ?? 0 )
			: ( $input['default_sheet'] ?? null );
		return array(
			'purposes'      => ZPREP_Settings::clean_internal_purposes( $list ),
			'default_sheet' => ZPREP_Settings::clean_sheet( $sheet ),
		);
	}

	/**
	 * What the material costs per square inch, as stored: colour (or * for every colour) => cost. From the settings
	 * page it comes as lines of "colour,cost"; a number or a map (an Identity Pack writes one) is cleaned the same way.
	 * A line that does not read as a colour and a cost is left out, and the page says which.
	 */
	public static function sanitize_cost_rates( $input ): array {
		if ( is_array( $input ) && isset( $input['rates_text'] ) && ! is_numeric( $input['rates_text'] ) ) {
			$map = array();
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $input['rates_text'] ) as $line ) {
				if ( '' === trim( $line ) ) {
					continue;
				}
				$parts = self::line_parts( $line, 1, 2 );
				$cost  = null !== $parts && 2 === count( $parts ) ? self::typed_cost( $parts[1] ) : null;
				$one   = null !== $cost ? ZPREP_Settings::clean_cost_rates( array( $parts[0] => $cost ) ) : array();
				if ( $one ) {
					$map = $one + $map;
				} else {
					/* translators: 1: the line as it was typed, 2: an example of such a line. */
					self::say_line( sprintf( __( 'Material cost: this line could not be read and was left out: "%1$s". Type it like "%2$s".', 'zorderz' ), trim( $line ), self::list_line( array( 'grey', '0.015' ) ) ) );
				}
			}
			$input = array_reverse( $map, true );
		}
		return ZPREP_Settings::clean_cost_rates( $input );
	}

	/* The two lists of costs: a line is its parts with a comma between them, or a semicolon. A business that writes a
	 * decimal comma (Locale) sees its lists with semicolons and its costs as it writes them: "36;white;1,25;1". */

	private static function decimal_comma(): bool {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) && '1,5' === ZDZ_Business_Profile::typed_number( '1.5' );
	}

	/** The parts of a line; costs are given as plain numbers ("1.25"). */
	private static function list_line( array $parts ): string {
		$comma = self::decimal_comma();
		return implode( $comma ? ';' : ',', $comma ? array_map( array( 'ZDZ_Business_Profile', 'typed_number' ), $parts ) : $parts );
	}

	/** A cost as the lists show it: "1.25", "0.015", "0". */
	private static function plain_cost( $cost ): string {
		return rtrim( rtrim( number_format( (float) $cost, 6, '.', '' ), '0' ), '.' );
	}

	/**
	 * A typed line as its parts. $at: where the cost stands (counted from 0). $most: how many parts there can be. Commas
	 * alone from a business that also writes its cents with one are read where that is possible in one way only
	 * ("grey,0,015", "36,white,1,25"); null where it is not ("36,white,1,1").
	 *
	 * @return string[]|null
	 */
	private static function line_parts( string $line, int $at, int $most ): ?array {
		if ( false !== strpos( $line, ';' ) ) {
			return array_map( 'trim', explode( ';', $line ) );
		}
		$parts = array_map( 'trim', explode( ',', $line ) );
		$tail  = array_slice( $parts, $at );
		if ( ! self::decimal_comma() || count( $tail ) < 2 || '' === $tail[0] || '' === $tail[1] ) {
			return $parts;
		}
		if ( 2 === count( $tail ) && $at + 1 < $most && in_array( $tail[1], array( '0', '1' ), true ) ) {
			return null;
		}
		return array_merge( array_slice( $parts, 0, $at ), array( $tail[0] . ',' . $tail[1] ), array_slice( $tail, 2 ) );
	}

	/** A typed cost as a number, with or without the money sign; 0 for an empty one; null when it is no number. */
	private static function typed_cost( string $typed ): ?float {
		$sign  = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$';
		$typed = trim( str_replace( array_filter( array( $sign, '$' ), 'strlen' ), '', $typed ) );
		if ( '' === $typed ) {
			return 0.0;
		}
		$plain = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'read_number' ) ? ZDZ_Business_Profile::read_number( $typed, 6, false ) : $typed;
		return null !== $plain && is_numeric( $plain ) ? (float) $plain : null;
	}

	/** The lines of a box of which $keeps says "nothing": the settings page names each, with an example of such a line. */
	public static function say_unread( string $text, callable $keeps, string $box, string $example ): void {
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			if ( '' !== trim( (string) $line ) && ! $keeps( (string) $line ) ) {
				/* translators: 1: the name of the box, 2: the line as it was typed, 3: an example of such a line. */
				self::say_line( sprintf( __( '%1$s: this line could not be read and was left out: "%2$s". Type it like "%3$s".', 'zorderz' ), $box, trim( sanitize_text_field( (string) $line ) ), $example ) );
			}
		}
	}

	/** What the settings page says after a save about a line it could not read. */
	private static function say_line( string $message ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'zprep_lists', 'zprep_line_' . substr( md5( $message ), 0, 8 ), esc_html( $message ) );
		}
	}

	public static function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();

		// Rolls: one per line, "width,color,cost,available" (available optional -> 1). A cost that cannot be read leaves
		// the roll in stock without one, and the page says so.
		$rolls = array();
		if ( isset( $input['rolls_text'] ) ) {
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $input['rolls_text'] ) as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				$parts   = self::line_parts( $line, 2, 4 );
				$cost    = null !== $parts ? self::typed_cost( (string) ( $parts[2] ?? '' ) ) : null;
				$parts   = $parts ?? array_slice( array_map( 'trim', explode( ',', $line ) ), 0, 2 );
				$w       = (int) ( $parts[0] ?? 0 );
				$c       = strtolower( sanitize_text_field( $parts[1] ?? '' ) );
				$example = self::list_line( array( '48', 'grey', '1.25', '1' ) );
				if ( $w <= 0 || '' === $c ) {
					/* translators: 1: the line as it was typed, 2: an example of such a line. */
					self::say_line( sprintf( __( 'Rolls: this line could not be read and was left out: "%1$s". Type it like "%2$s".', 'zorderz' ), $line, $example ) );
					continue;
				}
				if ( null === $cost ) {
					/* translators: 1: the line as it was typed, 2: an example of such a line. */
					self::say_line( sprintf( __( 'Rolls: the cost could not be read in the line "%1$s", so that roll was saved without one. Type it like "%2$s".', 'zorderz' ), $line, $example ) );
				}
				$rolls[] = array(
					'width_in'    => $w,
					'color'       => $c,
					'cost_per_ft' => max( 0.0, (float) $cost ),
					'available'   => ! isset( $parts[3] ) || '' === $parts[3] || '0' !== $parts[3],
				);
			}
		} elseif ( isset( $input['rolls'] ) && is_array( $input['rolls'] ) ) {
			$rolls = ZPREP_Settings::clean_rolls( $input['rolls'] );
		}

		return self::clean_cutting( $input ) + self::clean_queue( $input ) + array(
			'cut_ability'    => sanitize_key( $input['cut_ability'] ?? '' ),
			'ai_model'       => sanitize_text_field( $input['ai_model'] ?? '' ),
			'queue_tag'      => sanitize_text_field( $input['queue_tag'] ?? '' ),
			'queue_subtype'  => sanitize_key( $input['queue_subtype'] ?? '' ),
			'cut_stage_name' => sanitize_text_field( $input['cut_stage_name'] ?? '' ),
			'rolls'          => $rolls,
		);
	}

	/** How the shop cuts, as stored. A number that is not one, or a longest sheet of 0, is the default; no shape named, none is bought. */
	public static function clean_cutting( array $input ): array {
		$defaults = ZPREP_Settings::defaults();
		$out      = array();
		foreach ( array( 'rough_edge_in', 'min_saveable_in', 'max_sheet_wide_in', 'wide_roll_in', 'half_blank_in', 'section_overage_grace_in', 'section_height_grace_in' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) && is_numeric( $input[ $k ] ) ? max( 0.0, (float) $input[ $k ] ) : $defaults[ $k ];
		}
		$longest             = isset( $input['max_sheet_in'] ) && is_numeric( $input['max_sheet_in'] ) ? (float) $input['max_sheet_in'] : 0.0;
		$out['max_sheet_in'] = $longest > 0 ? $longest : $defaults['max_sheet_in'];
		$out['bought_shapes'] = ZPREP_Settings::clean_shapes( $input['bought_shapes'] ?? array() );
		$out['roll_tiebreaker'] = in_array( $input['roll_tiebreaker'] ?? '', array( 'fewest_sheets', 'shortest_length' ), true ) ? $input['roll_tiebreaker'] : $defaults['roll_tiebreaker'];
		return $out;
	}

	/** The settings of the list of jobs, held to what they may be: how many it shows, and whether only those with a date. */
	public static function clean_queue( array $input ): array {
		$most = $input['queue_max_jobs'] ?? null;
		return array(
			'queue_max_jobs'       => is_numeric( $most ) ? max( 0, min( 1000, (int) $most ) ) : ZPREP_Settings::defaults()['queue_max_jobs'],
			'queue_scheduled_only' => ! empty( $input['queue_scheduled_only'] ) && 'no' !== $input['queue_scheduled_only'],
		);
	}

	/** One row of the settings page: a number of inches. */
	private static function inches_row( string $key, string $label, string $says ): void {
		$v = ZPREP_Settings::all()[ $key ];
		?>
					<tr>
						<th><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td><input type="number" step="0.1" min="0" id="<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( ZPREP_Settings::OPT . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $v ); ?>" class="small-text" /> <span class="description"><?php echo esc_html( $says ); ?></span></td>
					</tr>
		<?php
	}

	public static function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = ZPREP_Settings::all();

		// Serialize rolls to the textarea format.
		$rolls_text = '';
		foreach ( ZPREP_Settings::rolls() as $r ) {
			$rolls_text .= self::list_line( array( (string) (int) $r['width_in'], (string) $r['color'], self::plain_cost( $r['cost_per_ft'] ), $r['available'] ? '1' : '0' ) ) . "\n";
		}

		// Subtype choices from the Item Engine (if present).
		$subtypes = array();
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'subtypes' ) ) {
			foreach ( (array) ZDZ_Item_Engine::subtypes() as $st ) {
				$slug = is_array( $st ) ? ( $st['slug'] ?? '' ) : (string) $st;
				$lbl  = is_array( $st ) ? ( $st['label'] ?? $slug ) : (string) $st;
				if ( '' !== $slug ) {
					$subtypes[ $slug ] = $lbl;
				}
			}
		}

		// Internal orders, in the forms the boxes below take.
		$io            = ZPREP_Settings::internal_orders();
		$purposes_text = '';
		foreach ( $io['purposes'] as $key => $p ) {
			$purposes_text .= $key . ',' . $p['code'] . ',' . $p['label'] . ( isset( $p['sizes'] ) ? ' [measured]' : '' ) . ( isset( $p['customer'] ) ? ' [customer]' : ( isset( $p['counted'] ) ? ' [not counted]' : '' ) ) . "\n";
		}
		$cost_text = '';
		foreach ( ZPREP_Settings::clean_cost_rates( get_option( ZPREP_Settings::COST_RATES_OPT, array() ) ) as $color => $rate ) {
			$cost_text .= self::list_line( array( (string) $color, self::plain_cost( $rate ) ) ) . "\n";
		}
		$io_core = ZPREP_Settings::default_internal_purposes();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Prep Settings', 'zorderz' ); ?></h1>
			<?php settings_errors(); // "Settings saved.", or why something was not (a line of a list that could not be read) ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'zprep_settings_group' ); ?>

				<h2><?php esc_html_e( 'Rolls', 'zorderz' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'The rolls you cut from, one per line: width in inches, color, what a foot costs, in stock (1 or 0). Prep plans on nothing until a roll is listed. The cost may be left at 0: it is used only for the material cost of a plan.', 'zorderz' ); ?>
					<?php if ( self::decimal_comma() ) : /* translators: %s: an example line. */ ?>
						<?php echo esc_html( sprintf( __( 'Put a semicolon between the parts: %s.', 'zorderz' ), self::list_line( array( '48', 'grey', '1.25', '1' ) ) ) ); ?>
					<?php endif; ?>
				</p>
				<table class="form-table">
					<tr>
						<th><label for="zprep_rolls_text"><?php esc_html_e( 'Rolls', 'zorderz' ); ?></label></th>
						<td>
							<textarea id="zprep_rolls_text" name="zprep_settings[rolls_text]" rows="5" class="large-text code" placeholder="<?php echo esc_attr( self::list_line( array( '48', 'grey', '0', '1' ) ) ); ?>"><?php echo esc_textarea( trim( $rolls_text ) ); ?></textarea>
						</td>
					</tr>
					<?php
					ZPREP_Colors::render_rows();
					ZPREP_Bring::render_row();
					?>
				</table>

				<h2><?php esc_html_e( 'How you cut', 'zorderz' ); ?></h2>
				<table class="form-table">
					<?php
					self::inches_row( 'rough_edge_in', __( 'Rough edge', 'zorderz' ), __( 'inches of a roll\'s width that are never cut from.', 'zorderz' ) );
					self::inches_row( 'max_sheet_in', __( 'Longest sheet', 'zorderz' ), __( 'inches: the longest sheet you lay out. A longer piece is cut as one pull off the roll.', 'zorderz' ) );
					self::inches_row( 'max_sheet_wide_in', __( 'Longest sheet off a wide roll', 'zorderz' ), __( 'inches. 0: the same as the longest sheet.', 'zorderz' ) );
					self::inches_row( 'wide_roll_in', __( 'A wide roll', 'zorderz' ), __( 'inches: a roll at least this wide is one. 0: none is.', 'zorderz' ) );
					self::inches_row( 'min_saveable_in', __( 'Smallest leftover kept', 'zorderz' ), __( 'inches: an offcut is kept for later when both its sides are at least this.', 'zorderz' ) );
					if ( $s['half_blank_in'] > 0 ) { // a kind's own blank says this for a kind; this one stands in for all of them
						self::inches_row( 'half_blank_in', __( 'Two pieces from one square', 'zorderz' ), __( 'inches: the side of that square where a note gives no size. 0: Prep asks for the size.', 'zorderz' ) );
					}
					self::inches_row( 'section_overage_grace_in', __( 'Parts measured later', 'zorderz' ), __( 'inches they may run over what was sold before Prep says to check the stock.', 'zorderz' ) );
					self::inches_row( 'section_height_grace_in', __( 'A part higher than the longer piece', 'zorderz' ), __( 'inches it may be higher before Prep asks whether it is right.', 'zorderz' ) );
					?>
					<tr>
						<th><label for="roll_tiebreaker"><?php esc_html_e( 'When two rolls fit equally well', 'zorderz' ); ?></label></th>
						<td>
							<select id="roll_tiebreaker" name="zprep_settings[roll_tiebreaker]">
								<option value="fewest_sheets" <?php selected( $s['roll_tiebreaker'], 'fewest_sheets' ); ?>><?php esc_html_e( 'The narrower roll', 'zorderz' ); ?></option>
								<option value="shortest_length" <?php selected( $s['roll_tiebreaker'], 'shortest_length' ); ?>><?php esc_html_e( 'The one that uses the shorter length', 'zorderz' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Shapes you buy ready-made', 'zorderz' ); ?></th>
						<td>
							<?php foreach ( array( 'circle' => __( 'Round pieces', 'zorderz' ), 'half_circle' => __( 'Half-round pieces', 'zorderz' ) ) as $shape => $words ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( ZPREP_Settings::OPT ); ?>[bought_shapes][]" value="<?php echo esc_attr( $shape ); ?>" <?php checked( in_array( $shape, ZPREP_Settings::bought_shapes(), true ) ); ?> /> <?php echo esc_html( $words ); ?></label>&nbsp;
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'They are listed with the order and stand on no cut sheet. What your catalog says of an item comes first.', 'zorderz' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Which jobs', 'zorderz' ); ?></h2>
				<p class="description"><?php esc_html_e( 'What makes a job prep work. With no kind of product and no tag, every job is.', 'zorderz' ); ?></p>
				<table class="form-table">
					<tr>
						<th><label for="queue_subtype"><?php esc_html_e( 'Kind of product', 'zorderz' ); ?></label></th>
						<td>
							<?php if ( $subtypes ) : ?>
								<select id="queue_subtype" name="zprep_settings[queue_subtype]">
									<option value=""><?php esc_html_e( 'Any', 'zorderz' ); ?></option>
									<?php foreach ( $subtypes as $slug => $lbl ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $s['queue_subtype'], $slug ); ?>><?php echo esc_html( $lbl ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php else : ?>
								<input type="text" id="queue_subtype" name="zprep_settings[queue_subtype]" value="<?php echo esc_attr( $s['queue_subtype'] ); ?>" class="regular-text" />
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Only jobs with an item of this kind in your catalog.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="queue_tag"><?php esc_html_e( 'Tag in the reference', 'zorderz' ); ?></label></th>
						<td><input type="text" id="queue_tag" name="zprep_settings[queue_tag]" value="<?php echo esc_attr( $s['queue_tag'] ); ?>" class="regular-text" /> <span class="description"><?php esc_html_e( 'Optional: letters a job\'s reference carries when it is prep work.', 'zorderz' ); ?></span></td>
					</tr>
					<tr>
						<th><label for="cut_stage_name"><?php esc_html_e( 'CRM cut stage', 'zorderz' ); ?></label></th>
						<td><input type="text" id="cut_stage_name" name="zprep_settings[cut_stage_name]" value="<?php echo esc_attr( $s['cut_stage_name'] ); ?>" class="regular-text" /> <span class="description"><?php esc_html_e( 'The pipeline stage that means "ready to cut". While it is empty, no jobs are listed from the CRM.', 'zorderz' ); ?></span></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Approved in billing', 'zorderz' ); ?></th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( ZPREP_Billing::SYNC_OPT ); ?>" value="no" />
							<label><input type="checkbox" name="<?php echo esc_attr( ZPREP_Billing::SYNC_OPT ); ?>" value="yes" <?php checked( 'yes', get_option( ZPREP_Billing::SYNC_OPT, 'no' ) ); ?> /> <?php esc_html_e( 'Move a job\'s lead to the cut stage when its estimate is approved in your billing system', 'zorderz' ); ?></label>
							<p class="description"><?php esc_html_e( 'For a CRM that is not always brought up to date. It is checked every five minutes, and a lead is never moved back.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="queue_max_jobs"><?php esc_html_e( 'How many jobs the list shows', 'zorderz' ); ?></label></th>
						<td><input type="number" min="0" max="1000" step="1" id="queue_max_jobs" name="zprep_settings[queue_max_jobs]" value="<?php echo esc_attr( (string) (int) $s['queue_max_jobs'] ); ?>" class="small-text" /> <span class="description"><?php esc_html_e( 'With more than that, the list says how many there are and offers to show them all. 0: always all.', 'zorderz' ); ?></span></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Jobs without a date', 'zorderz' ); ?></th>
						<td>
							<label><input type="checkbox" name="zprep_settings[queue_scheduled_only]" value="yes" <?php checked( ! empty( $s['queue_scheduled_only'] ) ); ?> /> <?php esc_html_e( 'Leave a job out of the list until its install day is known', 'zorderz' ); ?></label>
							<p class="description"><?php esc_html_e( 'It is still found by looking it up. The dates come from the Jobs app: without it, every job is listed.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="zprep_crm_activity"><?php esc_html_e( 'Activity logged in the CRM', 'zorderz' ); ?></label></th>
						<td><input type="number" min="0" step="1" id="zprep_crm_activity" name="<?php echo esc_attr( ZPREP_Crm::ACTIVITY_OPT ); ?>" value="<?php echo esc_attr( (string) ( (int) get_option( ZPREP_Crm::ACTIVITY_OPT, 0 ) ?: '' ) ); ?>" class="small-text" /> <span class="description"><?php esc_html_e( 'Optional: the number your CRM gives the kind of activity to log when a job is cut. Empty: the first kind it has.', 'zorderz' ); ?></span></td>
					</tr>
					<tr>
						<th><label for="cut_ability"><?php esc_html_e( 'Who may be given a job', 'zorderz' ); ?></label></th>
						<td><input type="text" id="cut_ability" name="zprep_settings[cut_ability]" value="<?php echo esc_attr( $s['cut_ability'] ); ?>" class="regular-text" /> <span class="description"><?php esc_html_e( 'Optional: the key of an ability in Team Roles. Only someone marked Can or Learning for it is given a job. Empty: anyone.', 'zorderz' ); ?></span></td>
					</tr>
					<tr>
						<th><label for="zprep_side_convention"><?php esc_html_e( 'How places are named', 'zorderz' ); ?></label></th>
						<td>
							<input type="text" id="zprep_side_convention" name="<?php echo esc_attr( ZPREP_Settings::SIDES_OPT ); ?>" value="<?php echo esc_attr( (string) get_option( ZPREP_Settings::SIDES_OPT, '' ) ); ?>" class="large-text" maxlength="300" placeholder="<?php echo esc_attr( ZPREP_Settings::DEFAULT_SIDES ); ?>" />
							<p class="description"><?php esc_html_e( 'One line telling the cut-list reader how your paperwork numbers or letters the places pieces go to. Leave it empty for the line shown.', 'zorderz' ); ?></p>
						</td>
					</tr>
				</table>

				<?php ZPREP_Match_Admin::render_section(); // the kinds of piece, the first roll and the job check ?>

				<h2><?php esc_html_e( 'Internal orders', 'zorderz' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Work the shop cuts for itself.', 'zorderz' ); ?></p>
				<table class="form-table">
					<tr>
						<th><label for="zprep_io_purposes"><?php esc_html_e( 'What an order may be for', 'zorderz' ); ?></label></th>
						<td>
							<textarea id="zprep_io_purposes" name="<?php echo esc_attr( ZPREP_Settings::INTERNAL_OPT ); ?>[purposes_text]" rows="4" class="large-text code" placeholder="<?php echo esc_attr( key( $io_core ) . ',' . reset( $io_core )['code'] . ',' . reset( $io_core )['label'] ); ?>"><?php echo esc_textarea( trim( $purposes_text ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line: key,CODE,Label. The code (2 to 6 letters or digits) goes in each order\'s reference code. Leave this empty and the form offers one general purpose.', 'zorderz' ); ?> <?php esc_html_e( 'The sizes on an order are the pieces themselves; end the label with [measured] where they are what was measured, and a kind cut from a blank is then cut from it.', 'zorderz' ); ?> <?php esc_html_e( 'End it with [customer] for a customer\'s job whose paperwork is to follow, or with [not counted]: the year-end page then lists such an order apart and leaves it out of its totals.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Stock sheet the form starts from', 'zorderz' ); ?></th>
						<td>
							<input type="number" min="1" max="<?php echo (int) ZPREP_Engine::SHEET_MAX_IN; ?>" step="1" name="<?php echo esc_attr( ZPREP_Settings::INTERNAL_OPT ); ?>[sheet_w]" value="<?php echo esc_attr( $io['default_sheet'] ? ZPREP_Remakes::num( (float) $io['default_sheet']['w'] ) : '' ); ?>" class="small-text" aria-label="<?php esc_attr_e( 'Sheet width, inches', 'zorderz' ); ?>" />
							&times;
							<input type="number" min="1" max="<?php echo (int) ZPREP_Engine::SHEET_MAX_IN; ?>" step="0.5" name="<?php echo esc_attr( ZPREP_Settings::INTERNAL_OPT ); ?>[sheet_l]" value="<?php echo esc_attr( $io['default_sheet'] ? ZPREP_Remakes::num( (float) $io['default_sheet']['l'] ) : '' ); ?>" class="small-text" aria-label="<?php esc_attr_e( 'Sheet length, inches', 'zorderz' ); ?>" />
							<span class="description"><?php esc_html_e( 'inches. Leave both empty and the size is typed on each order.', 'zorderz' ); ?></span>
						</td>
					</tr>
					<tr>
						<th><label for="zprep_io_cost"><?php esc_html_e( 'Material cost per square inch', 'zorderz' ); ?></label></th>
						<td>
							<textarea id="zprep_io_cost" name="<?php echo esc_attr( ZPREP_Settings::COST_RATES_OPT ); ?>[rates_text]" rows="3" class="large-text code"><?php echo esc_textarea( trim( $cost_text ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line: color,cost. Use * for every color. It is read only for the internal orders year-end page, and kept on each order when the order is made. Leave this empty and that page says no rate is on file.', 'zorderz' ); ?><?php echo self::decimal_comma() ? ' ' . esc_html( sprintf( /* translators: %s: an example line. */ __( 'Put a semicolon between the parts: %s.', 'zorderz' ), self::list_line( array( 'grey', '0.015' ) ) ) ) : ''; ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Ai Parsing', 'zorderz' ); ?></h2>
				<table class="form-table">
					<tr>
						<th><label for="ai_model"><?php esc_html_e( 'Ai Model', 'zorderz' ); ?></label></th>
						<td><input type="text" id="ai_model" name="zprep_settings[ai_model]" value="<?php echo esc_attr( $s['ai_model'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( ZPREP_Settings::ai_model() ); ?>" /> <p class="description"><?php esc_html_e( 'Model name for measurement parsing. Blank uses the platform default.', 'zorderz' ); ?></p></td>
					</tr>
				</table>
				<?php ZPREP_AI_Admin::render(); ?>

				<?php submit_button(); ?>
			</form>

			<?php ZPREP_Shop_Admin::render_section(); // who sends shop orders, and who they go to: a form of its own ?>
			<?php ZPREP_Upcoming_Admin::render_section(); // the prep sheets, the days the shop works, who sees what is coming: a form of its own ?>

			<hr>
			<h2><?php esc_html_e( 'Connections', 'zorderz' ); ?></h2>
			<p><?php esc_html_e( 'The CRM, the Ai and billing are connected once for the whole site, under Zorderz → Credentials.', 'zorderz' ); ?></p>
			<p>
				<button type="button" class="button" id="zprep-test-crm-btn"><?php esc_html_e( 'Test CRM', 'zorderz' ); ?></button>
				<button type="button" class="button" id="zprep-test-billing-btn" style="margin-left:8px;"><?php esc_html_e( 'Test Billing', 'zorderz' ); ?></button>
				<button type="button" class="button" id="zprep-test-ai-btn" style="margin-left:8px;"><?php esc_html_e( 'Test Ai', 'zorderz' ); ?></button>
			</p>
			<div id="zprep-test-results" style="margin-top:1em;"></div>

			<script>
			(function(){
				var nonce='<?php echo esc_js( wp_create_nonce( ZPREP_NONCE ) ); ?>', ajaxurl='<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
				var out=document.getElementById('zprep-test-results');
				function esc(s){var d=document.createElement('div');d.textContent=(s==null?'':String(s));return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');}
				function run(btn,action,label){btn.disabled=true;var o=btn.textContent;btn.textContent='…';var b=new FormData();b.append('action',action);b.append('nonce',nonce);
					fetch(ajaxurl,{method:'POST',credentials:'same-origin',body:b}).then(function(r){return r.json();}).then(function(res){btn.disabled=false;btn.textContent=o;
						var r=(res&&res.data&&res.data.result)||{ok:false,message:(res&&res.data&&res.data.message)||'Failed'};
						var el=document.createElement('p');el.innerHTML='<strong>'+esc(label)+':</strong> '+(r.ok?'✓ ':'✗ ')+esc(r.message);out.prepend(el);
					}).catch(function(e){btn.disabled=false;btn.textContent=o;var el=document.createElement('p');el.textContent=label+': '+e;out.prepend(el);});}
				document.getElementById('zprep-test-crm-btn').addEventListener('click',function(){run(this,'zprep_test_crm','CRM');});
				document.getElementById('zprep-test-billing-btn').addEventListener('click',function(){run(this,'zprep_test_billing','Billing');});
				document.getElementById('zprep-test-ai-btn').addEventListener('click',function(){run(this,'zprep_test_ai','Ai');});
			})();
			</script>

			<hr>
			<p><?php esc_html_e( 'Module version:', 'zorderz' ); ?> <code><?php echo esc_html( ZPREP_VERSION ); ?></code></p>
		</div>
		<?php
	}

	public static function render_dashboard_page(): void {
		if ( ! is_user_logged_in() || ! ZPREP_Dashboard::user_can_access() ) {
			wp_die( esc_html__( 'You do not have access to Prep.', 'zorderz' ) );
		}
		$is_mobile = isset( $_GET['zdz_mobile'] ) && '1' === $_GET['zdz_mobile']; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $is_mobile ) {
			echo '<style>#wpadminbar,#adminmenuwrap,#adminmenuback,#wpfooter,.update-nag,.notice{display:none!important;}#wpcontent{margin-left:0!important;padding-top:0!important;}html{margin-top:0!important;}</style>';
		}
		if ( class_exists( 'ZPREP_App' ) && interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
			$app = new ZPREP_App();
			echo '<div class="wrap"><div style="max-width:720px;margin:0 auto;">';
			echo $app->render_dashboard_widget( get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo '</div></div>';
		} else {
			echo '<p>' . esc_html__( 'The Zorderz theme is not active.', 'zorderz' ) . '</p>';
		}
	}

	public static function render_leftovers_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( 'zprep-leftovers-admin', ZPREP_URL . 'assets/js/leftovers-admin.js', array(), zprep_asset_ver( 'assets/js/leftovers-admin.js' ), true );
		wp_localize_script( 'zprep-leftovers-admin', 'zprepLeftoversData', array( 'ajaxurl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( ZPREP_NONCE ) ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Leftover Inventory', 'zorderz' ); ?></h1>
			<p><?php esc_html_e( 'Save-for-future offcuts produced by the cut engine are logged here. Enable "Use available leftovers?" on a new job to consume from this list. Pieces are reserved for 4 hours when a plan is computed; they auto-release if the plan is not posted to the CRM.', 'zorderz' ); ?></p>

			<div class="zprep-lo-filters" style="display:flex;gap:12px;align-items:flex-end;margin:1em 0;flex-wrap:wrap;">
				<label><?php esc_html_e( 'Material', 'zorderz' ); ?>
					<select id="zprep-lo-mat"><option value=""><?php esc_html_e( 'All', 'zorderz' ); ?></option>
						<?php foreach ( ZPREP_Settings::roll_colors() as $c ) : ?>
							<option value="<?php echo esc_attr( $c ); ?>"><?php echo esc_html( ucfirst( $c ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Status', 'zorderz' ); ?>
					<select id="zprep-lo-status">
						<option value=""><?php esc_html_e( 'All', 'zorderz' ); ?></option>
						<option value="available" selected><?php esc_html_e( 'Available', 'zorderz' ); ?></option>
						<option value="reserved"><?php esc_html_e( 'Reserved', 'zorderz' ); ?></option>
						<option value="used"><?php esc_html_e( 'Used', 'zorderz' ); ?></option>
						<option value="discarded"><?php esc_html_e( 'Discarded', 'zorderz' ); ?></option>
					</select>
				</label>
				<label><?php esc_html_e( 'Min width (in)', 'zorderz' ); ?> <input type="number" id="zprep-lo-mw" step="0.1" min="0" style="width:90px;"></label>
				<label><?php esc_html_e( 'Min length (in)', 'zorderz' ); ?> <input type="number" id="zprep-lo-ml" step="0.1" min="0" style="width:90px;"></label>
				<button type="button" class="button" id="zprep-lo-reload"><?php esc_html_e( 'Apply filters', 'zorderz' ); ?></button>
				<a class="button" id="zprep-lo-csv" href="#" style="margin-left:auto;"><?php esc_html_e( 'Export CSV', 'zorderz' ); ?></a>
			</div>

			<div class="zprep-lo-bulk" style="margin:.5em 0;">
				<button type="button" class="button" id="zprep-lo-discard" disabled><?php esc_html_e( 'Discard selected', 'zorderz' ); ?></button>
				<span id="zprep-lo-count" style="margin-left:1em;color:#666;"></span>
			</div>

			<table class="widefat striped" id="zprep-lo-table">
				<thead>
					<tr>
						<th style="width:32px;"><input type="checkbox" id="zprep-lo-all"></th>
						<th><?php esc_html_e( 'Created', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Source job', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Material', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Roll', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'W × L (in)', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Bin', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Status', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Used in', 'zorderz' ); ?></th>
					</tr>
				</thead>
				<tbody><tr><td colspan="9"><em><?php esc_html_e( 'Loading…', 'zorderz' ); ?></em></td></tr></tbody>
			</table>
		</div>
		<?php
	}
}
