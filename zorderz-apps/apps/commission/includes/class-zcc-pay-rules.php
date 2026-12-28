<?php
/**
 * ZCC_Pay_Rules: the "Pay rules" tab of the Commission settings.
 *
 * What a business decides once for everybody who sells: whose sale an invoice is, what a part-paid invoice earns, whether a
 * sale with something in question waits for a person, how a
 * shared sale is divided, who sees the costs behind a commission, and the least commission on a kind of product. What one person is paid (a rate, tiers,
 * what it is worked out on) stands on that person's profile. An Identity Pack brings the same choices in its compensation
 * file.
 *
 * The rules themselves belong to ZDZ_Compensation; this class draws them and hands over what was typed.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZCC_Pay_Rules {

	/** Rows for new least amounts under the ones there are. */
	const EMPTY_ROWS = 3;

	public static function init(): void {
		add_action( 'admin_post_zcc_save_pay_rules', [ __CLASS__, 'save' ] );
	}

	/** The choices of each list: value => words. The first of each is how it is until somebody chooses. */
	public static function choices(): array {
		return [
			'part_paid' => [
				'all'   => __( 'All of its commission, as soon as a part is paid', 'zorderz' ),
				'share' => __( 'The share that is paid; the rest follows as it is paid', 'zorderz' ),
				'none'  => __( 'Nothing until it is paid in full', 'zorderz' ),
			],
			'question'  => [
				'wait' => __( 'It waits, and nothing is paid on it until an administrator has looked at it', 'zorderz' ),
				'pay'  => __( 'It is paid as it was worked out, and the statement says what to look at', 'zorderz' ),
			],
			'pool'      => [
				'max'     => __( 'One rate for the sale: the highest of the people on it', 'zorderz' ),
				'min'     => __( 'One rate for the sale: the lowest of the people on it', 'zorderz' ),
				'average' => __( 'One rate for the sale: the average of the people on it', 'zorderz' ),
				'first'   => __( 'One rate for the sale: that of the first person on it', 'zorderz' ),
				'own'     => __( 'Each at their own rate, on their own share', 'zorderz' ),
			],
			'costs'     => [
				'administrators' => __( 'Administrators', 'zorderz' ),
				'everyone'       => __( 'Administrators, whoever pays commission, and each person on their own statement', 'zorderz' ),
			],
			'sold'      => [
				'code'             => __( 'The code on the invoice. Without one it waits for a person', 'zorderz' ),
				'code_or_estimate' => __( 'The code on the invoice. Without one, the salesperson of the estimate it was made from', 'zorderz' ),
			],
			'codes'     => [
				'letters' => __( 'Two to four letters from A to Z', 'zorderz' ),
				'any'     => __( 'Also one to four letters of any alphabet or digits, if they are exactly somebody’s code', 'zorderz' ),
			],
		];
	}

	private static function select( string $name, array $choices, string $now ): void {
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" style="max-width:100%">';
		foreach ( $choices as $value => $words ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $now, $value, false ) . '>' . esc_html( $words ) . '</option>';
		}
		echo '</select>';
	}

	public static function render(): void {
		$c     = self::choices();
		$rules = ZDZ_Compensation::product_minimums();
		$kinds = [];
		foreach ( class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [] as $item ) {
			$kinds[ (string) ( $item['subtype'] ?? '' ) ] = true;
		}
		unset( $kinds[''] );
		$sign   = ZDZ_Business_Profile::sign();
		$whose  = ZDZ_Compensation::attribution();
		$unread = ZDZ_Compensation::unread_codes();
		?>
		<h2><?php esc_html_e( 'Pay rules', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'These count for every sale from the next calculation on. A locked month keeps the numbers it was paid at. A person’s own rate, tiers, and what they earn on are on their profile: Users, then Edit, then Compensation plan.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_save_pay_rules">
			<?php wp_nonce_field( 'zcc_save_pay_rules' ); ?>
			<table class="form-table">
				<tr>
					<th><label for="sold"><?php esc_html_e( 'Who sold it', 'zorderz' ); ?></label></th>
					<td>
						<?php self::select( 'sold', $c['sold'], (string) $whose['source'] ); ?>
						<p class="description"><?php esc_html_e( 'A code stands in brackets anywhere on the invoice: (AB), or (AB/CD) for two people. Where the code and the estimate name different people, nobody is paid until a person settles it under Review. A sale you give to somebody there is theirs; if the invoice names somebody else later, it waits.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="codes"><?php esc_html_e( 'What counts as a code', 'zorderz' ); ?></label></th>
					<td>
						<?php self::select( 'codes', $c['codes'], (string) $whose['codes'] ); ?>
						<p class="description"><?php esc_html_e( 'A person’s code is the initials of their name, and with the second choice also the Salesperson Code on their profile.', 'zorderz' ); ?></p>
						<?php foreach ( $unread as $code => $name ) : ?>
							<p><strong><?php
								/* translators: 1: a salesperson code, 2: a person */
								echo esc_html( sprintf( __( '%1$s is the code of %2$s, and it does not count on an invoice as it is set now.', 'zorderz' ), $code, $name ) );
							?></strong></p>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th><label for="no_codes"><?php esc_html_e( 'In brackets, but nobody’s code', 'zorderz' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" style="max-width:100%" name="no_codes" id="no_codes" value="<?php echo esc_attr( implode( ', ', $whose['reserved_tokens'] ) ); ?>">
						<p class="description"><?php esc_html_e( 'Short words your invoices have in brackets, such as places or materials: PVC, LED. With a comma between them.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="part_paid"><?php esc_html_e( 'A part-paid invoice earns', 'zorderz' ); ?></label></th>
					<td>
						<?php self::select( 'part_paid', $c['part_paid'], (string) ZDZ_Compensation::payability()['part_paid'] ); ?>
						<p class="description"><?php esc_html_e( 'With the share: what is paid after a month was locked is a line of its own in the first month that is still open, so nothing is paid twice.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="question"><?php esc_html_e( 'A sale whose commission is in question', 'zorderz' ); ?></label></th>
					<td>
						<?php self::select( 'question', $c['question'], (string) ZDZ_Compensation::payability()['in_question'] ); ?>
						<p class="description"><?php esc_html_e( 'Such as a line that matches nothing in the catalog, a cost nobody knows (type 0 for an item that costs you nothing), or a number that can be read two ways. Put the invoice, the catalog, or the cost right, or decide on the statement or under Review: it is paid as it was worked out, or not at all, and stays so until you take that back. A sale of which it is not clear whose it is always waits.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pool"><?php esc_html_e( 'A sale of more than one person', 'zorderz' ); ?></label></th>
					<td>
						<?php self::select( 'pool', $c['pool'], (string) ZDZ_Compensation::split_settings()['pool_rate_policy'] ); ?>
						<p class="description"><?php esc_html_e( 'How large each share is, is on each person’s profile. Tiers are no single rate: people paid by tiers earn by them on a shared sale only with each at their own rate.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="costs"><?php esc_html_e( 'Who sees the costs on a statement', 'zorderz' ); ?></label></th>
					<td>
						<?php self::select( 'costs', $c['costs'], ZDZ_Compensation::statement_costs() ); ?>
						<p class="description"><?php esc_html_e( 'The costs of a sale, what is left after them, how each cost was worked out, and the shares of a shared sale. Nobody sees them in Privacy View or on the shared device.', 'zorderz' ); ?></p>
					</td>
				</tr>
			</table>

			<h3><?php esc_html_e( 'Least amounts', 'zorderz' ); ?></h3>
			<p class="description"><?php esc_html_e( 'The least commission on a kind of product, for invoices that bill at least so much of it. It counts for the people whose profile says so. Leave the kind empty to take a row out.', 'zorderz' ); ?></p>
			<table class="widefat striped zcc-table zcc-card">
				<thead><tr>
					<th><?php esc_html_e( 'Kind of product', 'zorderz' ); ?></th>
					<th><?php
						/* translators: %s: the sign of the currency */
						echo esc_html( sprintf( __( 'Billed at least (%s)', 'zorderz' ), $sign ) );
					?></th>
					<th><?php
						/* translators: %s: the sign of the currency */
						echo esc_html( sprintf( __( 'Least commission (%s)', 'zorderz' ), $sign ) );
					?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( array_merge( $rules, array_fill( 0, self::EMPTY_ROWS, [] ) ) as $i => $r ) : ?>
					<tr>
						<td data-label="<?php esc_attr_e( 'Kind of product', 'zorderz' ); ?>"><input type="hidden" name="least[<?php echo (int) $i; ?>][id]" value="<?php echo esc_attr( (string) ( $r['id'] ?? '' ) ); ?>">
							<input type="text" list="zcc-kinds" name="least[<?php echo (int) $i; ?>][kind]" value="<?php echo esc_attr( (string) ( $r['item_subtype'] ?? '' ) ); ?>" aria-label="<?php esc_attr_e( 'Kind of product', 'zorderz' ); ?>"></td>
						<td data-label="<?php esc_attr_e( 'Billed at least', 'zorderz' ); ?>"><input type="number" step="0.01" min="0" class="small-text" style="width:8em" name="least[<?php echo (int) $i; ?>][from]" value="<?php echo esc_attr( $r ? (string) $r['min_job_gross'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Billed at least', 'zorderz' ); ?>"></td>
						<td data-label="<?php esc_attr_e( 'Least commission', 'zorderz' ); ?>"><input type="number" step="0.01" min="0" class="small-text" style="width:8em" name="least[<?php echo (int) $i; ?>][least]" value="<?php echo esc_attr( $r ? (string) $r['min_commission'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Least commission', 'zorderz' ); ?>"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<datalist id="zcc-kinds"><?php foreach ( array_keys( $kinds ) as $k ) { echo '<option value="' . esc_attr( (string) $k ) . '">'; } ?></datalist>
			<?php submit_button( __( 'Save pay rules', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zcc_save_pay_rules' ) ) {
			wp_die( 'Forbidden' );
		}
		$word = static function ( string $k ): string { return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_key( wp_unslash( $_POST[ $k ] ) ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked above
		$rows = isset( $_POST['least'] ) && is_array( $_POST['least'] ) ? wp_unslash( $_POST['least'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- take() cleans each field
		$not  = isset( $_POST['no_codes'] ) && is_string( $_POST['no_codes'] ) ? sanitize_text_field( wp_unslash( $_POST['no_codes'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked above
		$msg  = self::take( [ 'part_paid' => $word( 'part_paid' ), 'question' => $word( 'question' ), 'pool' => $word( 'pool' ), 'costs' => $word( 'costs' ), 'sold' => $word( 'sold' ), 'codes' => $word( 'codes' ), 'no_codes' => $not ], $rows );
		wp_safe_redirect( add_query_arg( [ 'page' => ZCC_Admin::PAGE, 'tab' => 'rules', 'zcc_msg' => $msg ], admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * Keep what was typed. A choice that is not on its list changes nothing, and a least amount without a number is refused
	 * by name instead of being kept as 0.
	 *
	 * @param array $choices { part_paid, question, pool, costs, sold, codes, no_codes (words with commas between them; null: as they are) }
	 * @param array $rows    { id, kind, from, least } each, as typed.
	 * @return string What to tell the person.
	 */
	public static function take( array $choices, array $rows ): string {
		$c      = self::choices();
		$change = [];
		foreach ( [ 'part_paid' => [ 'payability', 'part_paid' ], 'question' => [ 'payability', 'in_question' ], 'pool' => [ 'splits', 'pool_rate_policy' ], 'costs' => [ 'statement', 'costs' ], 'sold' => [ 'attribution', 'source' ], 'codes' => [ 'attribution', 'codes' ] ] as $k => $at ) {
			if ( isset( $c[ $k ][ $choices[ $k ] ?? '' ] ) ) {
				$change[ $at[0] ][ $at[1] ] = $choices[ $k ];
			}
		}
		if ( is_string( $choices['no_codes'] ?? null ) ) {
			$words = array_unique( array_filter( array_map( [ 'ZDZ_Compensation', 'code_key' ], explode( ',', $choices['no_codes'] ) ), 'strlen' ) );

			$change['attribution']['reserved_tokens'] = array_slice( array_values( $words ), 0, 200 );
		}
		ZDZ_Compensation::save_settings( $change );

		$old = array_column( ZDZ_Compensation::product_minimums(), null, 'id' );
		$new = [];
		$bad = [];
		foreach ( $rows as $r ) {
			$get  = static function ( string $k ) use ( $r ): string { return is_array( $r ) && is_scalar( $r[ $k ] ?? null ) ? trim( sanitize_text_field( (string) $r[ $k ] ) ) : ''; };
			$kind = sanitize_key( $get( 'kind' ) );
			if ( '' === $kind ) {
				continue;
			}
			$was  = $old[ sanitize_key( $get( 'id' ) ) ] ?? [];
			$from = '' === $get( 'from' ) ? '0' : $get( 'from' );
			if ( ! is_numeric( $from ) || (float) $from < 0 || ! is_numeric( $get( 'least' ) ) || (float) $get( 'least' ) <= 0 ) {
				$bad[] = $kind;
				if ( $was ) {
					$new[] = $was;   // it stays as it was
				}
				continue;
			}
			// Whom else a rule is narrowed to (a pack can say it) is kept: there is no field for it here.
			$new[] = [ 'item_subtype' => $kind, 'min_job_gross' => (float) $from, 'min_commission' => (float) $get( 'least' ) ] + $was + [ 'id' => self::free_id( $kind, array_merge( array_keys( $old ), array_column( $new, 'id' ) ) ) ];
		}
		ZDZ_Compensation::save_product_minimums( $new );
		return $bad
			/* translators: %s: kinds of product */
			? sprintf( __( 'Saved, but not the least amount for: %s. It needs a least commission above 0.', 'zorderz' ), implode( ', ', $bad ) )
			: __( 'Saved.', 'zorderz' );
	}

	private static function free_id( string $kind, array $taken ): string {
		$id = $kind;
		for ( $n = 2; in_array( $id, $taken, true ); $n++ ) {
			$id = $kind . '-' . $n;
		}
		return $id;
	}
}
