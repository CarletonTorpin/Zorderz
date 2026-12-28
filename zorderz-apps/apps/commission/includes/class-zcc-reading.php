<?php
/**
 * ZCC_Reading: the business's own words for reading its invoices, and how far back they are read.
 *
 * Commission settings, "Reading invoices", or an Identity Pack's rules file (`commission`):
 *
 *   places          names of the places the business works in, so that a town is never read as a product (ZCC_Places)
 *   product_words   words that say a line is about a product, beside a place that is a product's name too (ZCC_Places)
 *   location_items  names of the billing item that only says where a job is, beside "location" and "loc"
 *   quiet_words     words of a line at no price that only says something, beside QUIET: such a line is not listed to look at
 *   work_again      work done again that the business sells ("rekey"): "Rekey 3 locks" then counts as it is billed, and
 *                   nobody is asked (ZCC_Stated_Count)
 *   no_cost_lines   names of lines that are work or a fee and cost the business nothing ("Permit"): where the catalog does
 *                   not know such a line, no commission waits for it (ZCC_Held)
 *   ai_rules        sentences the Ai is given with every unclear line (ZCC_Ai)
 *   lookback_days   how many days before a period its invoices are read from (ZCC_Coverage)
 *
 * Every list is empty until a business fills it. A site that counted such work before it could say so has it in `work_again`
 * from the update on (keep_work_again()).
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Reading {

	/** setting => its option */
	const LISTS = [
		'places'         => 'zcc_places',
		'product_words'  => 'zcc_product_context_words',
		'location_items' => 'zcc_location_items',
		'quiet_words'    => 'zcc_quiet_words',
		'work_again'     => 'zcc_work_again',
		'no_cost_lines'  => 'zcc_no_cost_lines',
		'ai_rules'       => 'zcc_ai_rules',
	];

	/** setting => [ most entries, longest entry ] */
	const LIMITS = [ 'places' => [ 2000, 80 ], 'product_words' => [ 500, 60 ], 'location_items' => [ 20, 60 ], 'quiet_words' => [ 100, 60 ], 'work_again' => [ 100, 40 ], 'no_cost_lines' => [ 500, 80 ], 'ai_rules' => [ 40, 400 ] ];

	/** A line at no price with one of these is a remark: "tax included", "see notes", "receipt: ...". */
	const QUIET = [ 'included', 'incl', 'no charge', 'n/c', 'see notes', 'see note', 'tax', 'location', 'receipt', 'link' ];

	const MAX_LOOKBACK = 1095;

	/** One verb that says something is done again, as `work_again` holds it. */
	const AGAIN = '/^re-?\pL{2,}$/ui';

	/** What a business wrote for one of LISTS. */
	public static function words( string $which ): array {
		$v = function_exists( 'get_option' ) && isset( self::LISTS[ $which ] ) ? get_option( self::LISTS[ $which ], [] ) : [];
		return is_array( $v ) ? array_values( array_filter( array_map( static function ( $w ) { return is_scalar( $w ) ? trim( (string) $w ) : ''; }, $v ), 'strlen' ) ) : [];
	}

	/** The names of a billing item that only says where the job is. */
	public static function location_items(): array {
		return (array) apply_filters( 'zcc_location_item_names', array_merge( [ 'location', 'loc', 'loc.' ], self::words( 'location_items' ) ) );
	}

	/** Does this text of a line at no price only say something? */
	public static function is_quiet( string $text ): bool {
		$words = array_filter( array_map( 'strval', (array) apply_filters( 'zcc_quiet_words', array_merge( self::QUIET, self::words( 'quiet_words' ) ) ) ), 'strlen' );
		return $words && 1 === preg_match( '/(?<!\pL)(?:' . implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, $words ) ) . ')s?(?!\pL)/ui', $text );
	}

	/** The name of a line, without the salesperson's code: "Permit (AB)" is "Permit". '' when it has none that is short enough. */
	public static function line_name( array $line ): string {
		$name = trim( (string) ( $line['desc_head'] ?? $line['item_name'] ?? '' ) );   // never the text under it, which can be about a customer
		do {
			$name = (string) preg_replace( '/\([^()]*\)/u', ' ', $name, -1, $n );   // a code or a remark in brackets, also one in another
		} while ( $n > 0 );
		$name = trim( (string) preg_replace( '/[\s<>%]+/u', ' ', $name ), " \t\n\r\0\x0B.,;:-" );   // these signs do not come back whole from a form
		return mb_strlen( $name ) <= self::LIMITS['no_cost_lines'][1] ? $name : '';
	}

	/** Has the business said that lines of this name are work or a fee, without a cost? */
	public static function costs_nothing( array $line ): bool {
		$name = mb_strtolower( self::line_name( $line ) );
		return '' !== $name && in_array( $name, array_map( 'mb_strtolower', self::words( 'no_cost_lines' ) ), true );
	}

	/** An administrator says so of one more name, on a statement, or takes it back there. */
	public static function add_no_cost( string $name, bool $back = false ): bool {
		$name = self::line_name( [ 'desc_head' => $name ] );
		$was  = self::words( 'no_cost_lines' );
		if ( $back ) {
			$new = array_values( array_filter( $was, static function ( $w ) use ( $name ) { return mb_strtolower( $w ) !== mb_strtolower( $name ); } ) );
			update_option( self::LISTS['no_cost_lines'], $new, false );
			return count( $new ) < count( $was );
		}
		if ( '' === $name || count( $was ) >= self::LIMITS['no_cost_lines'][0] ) {
			return false;
		}
		update_option( self::LISTS['no_cost_lines'], self::clean( 'no_cost_lines', array_merge( $was, [ $name ] ) ), false );
		return true;
	}

	/** A typed or packed list as it is kept: each entry once, on one line, no more and no longer than its setting allows. */
	public static function clean( string $which, array $list ): array {
		$out = [];
		foreach ( $list as $w ) {
			if ( 'no_cost_lines' === $which ) {
				$w = is_scalar( $w ) ? self::line_name( [ 'desc_head' => html_entity_decode( (string) $w, ENT_QUOTES, 'UTF-8' ) ] ) : '';
			}
			$w = is_scalar( $w ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $w ) ) ) : '';
			if ( '' !== $w && ( 'work_again' !== $which || preg_match( self::AGAIN, $w ) ) ) {
				$out[ mb_strtolower( $w ) ] = mb_substr( $w, 0, self::LIMITS[ $which ][1] );
			}
		}
		return array_slice( array_values( $out ), 0, self::LIMITS[ $which ][0] );
	}

	/**
	 * An update from a version that had no `work_again`: the work that version counted as sold goes on being counted. Only
	 * where the business has said nothing yet.
	 */
	public static function keep_work_again(): void {
		add_option( self::LISTS['work_again'], ZCC_Stated_Count::WORK_AGAIN_BEFORE, '', false );
	}

	/** Keep what the settings screen sent: a text per list, one entry a line, and the look-back. */
	public static function save( array $in ): void {
		foreach ( self::LISTS as $which => $option ) {
			if ( isset( $in[ $which ] ) && is_string( $in[ $which ] ) ) {
				update_option( $option, self::clean( $which, preg_split( '/\R/', $in[ $which ] ) ?: [] ), false );
			}
		}
		$days = (int) ( $in['lookback_days'] ?? 0 );
		if ( $days > 0 && $days <= self::MAX_LOOKBACK ) {
			update_option( ZCC_Coverage::LOOKBACK_OPTION, $days, false );
		}
		ZCC_Places::flush();
		ZCC_Classifier::flush();
	}

	/** The settings tab. The caller has checked who is looking. */
	public static function render(): void {
		$labels = [
			'places'         => [ __( 'Places you work in', 'zorderz' ), __( 'Taken out of a line before it is matched to the catalog, so a town is never read as a product.', 'zorderz' ) ],
			'product_words'  => [ __( 'Words that say a line is a product', 'zorderz' ), __( 'Where a place and a product share a name: with one of these words on the line, it is the product.', 'zorderz' ) ],
			'location_items' => [ __( 'Billing items that only say where the job is', 'zorderz' ), __( 'Beside "location" and "loc". Such a line is never a product and never carries a cost.', 'zorderz' ) ],
			'quiet_words'    => [ __( 'Words of a line that only says something', 'zorderz' ), __( 'A line at no price with one of these is not listed for a person. Beside: included, no charge, see notes, tax, receipt, link.', 'zorderz' ) ],
			'work_again'     => [ __( 'Work done again that you sell', 'zorderz' ), __( 'A line such as "Rekey 3 locks" waits for a person, because the locks are there already. Do you sell such work? Write the verb here, such as rekey: then its lines count like any other, by the quantity on the bill. The Charts hub has a list of its own.', 'zorderz' ) ],
			'no_cost_lines'  => [ __( 'Lines that cost you nothing', 'zorderz' ), __( 'Names of lines that are work or a fee, such as Permit or Rush fee. Where the catalog does not know such a line, no commission waits for it. Goods belong into the catalog, with their cost.', 'zorderz' ) ],
			'ai_rules'       => [ __( 'Rules for the Ai', 'zorderz' ), __( 'Sentences it is given when you ask it about unclear lines.', 'zorderz' ) ],
		];
		?>
		<h2><?php esc_html_e( 'Reading invoices', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Your own words, one entry a line. Empty is fine: then only what every business writes is known.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_save_reading"><?php wp_nonce_field( 'zcc_save_reading' ); ?>
			<table class="form-table">
			<?php foreach ( $labels as $which => $t ) : ?>
				<tr>
					<th><label for="zcc-<?php echo esc_attr( $which ); ?>"><?php echo esc_html( $t[0] ); ?></label></th>
					<td><textarea id="zcc-<?php echo esc_attr( $which ); ?>" name="reading[<?php echo esc_attr( $which ); ?>]" rows="4" cols="60" class="zcc-text"><?php echo esc_textarea( implode( "\n", self::words( $which ) ) ); ?></textarea>
					<p class="description"><?php echo esc_html( $t[1] ); ?></p></td>
				</tr>
			<?php endforeach; ?>
				<tr>
					<th><label for="zcc-lookback"><?php esc_html_e( 'Look back this many days', 'zorderz' ); ?></label></th>
					<td><input type="number" id="zcc-lookback" name="reading[lookback_days]" min="1" max="<?php echo (int) self::MAX_LOOKBACK; ?>" value="<?php echo (int) ZCC_Coverage::lookback_days(); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Commission goes by the day an invoice was paid. One that is paid later than this after it was issued is found by its payment for commission and for pay by the piece, and not for the counts of what was sold. The Coverage tab says how close a month came.', 'zorderz' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	/* ── an Identity Pack ── */

	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : [];
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$paths = array_map( static function ( $k ) { return 'commission.' . $k; }, array_merge( array_keys( self::LISTS ), [ 'lookback_days' ] ) );
			$consumers['commission-reading'] = ZDZ_Identity_Pack::option_consumer( __( 'Commission', 'zorderz' ), 'rules', $paths, [ __CLASS__, 'plan' ] );
		}
		return $consumers;
	}

	/** rules.yml `commission`: each list in place of the one kept now. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		foreach ( self::LISTS as $which => $option ) {
			$path = 'commission.' . $which;
			if ( ! array_key_exists( $path, $data ) ) {
				continue;
			}
			$given = is_array( $data[ $path ] ) ? $data[ $path ] : [ $data[ $path ] ];
			$list  = self::clean( $which, $given );
			if ( 'work_again' === $which && ( count( $list ) < count( $given ) || ! $given ) ) {
				$plan['refused'][] = [ 'path' => $path, 'why' => __( 'A list of verbs that begin with "re" is needed here, each once, such as rekey.', 'zorderz' ) ];
			} elseif ( $list ) {
				ZDZ_Identity_Pack::plan_option( $plan, $path, $option, $list );
			} else {
				$plan['refused'][] = [ 'path' => $path, 'why' => __( 'A list of words is needed here.', 'zorderz' ) ];
			}
		}
		$path = 'commission.lookback_days';
		if ( array_key_exists( $path, $data ) ) {
			$days = is_numeric( $data[ $path ] ) ? (int) $data[ $path ] : 0;
			if ( $days > 0 && $days <= self::MAX_LOOKBACK ) {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZCC_Coverage::LOOKBACK_OPTION, $days );
			} else {
				/* translators: %d: a number of days */
				$plan['refused'][] = [ 'path' => $path, 'why' => sprintf( __( 'A whole number of days from 1 to %d is needed here.', 'zorderz' ), self::MAX_LOOKBACK ) ];
			}
		}
		return $plan;
	}
}
