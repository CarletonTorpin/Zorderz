<?php
/**
 * ZCC_App — the Commission dashboard app (theme Widget interface).
 *
 * Registers the tile + inline widget. The heavy data (a statement, a piece-rate
 * paycheck, an invoice) loads asynchronously via REST after render,
 * so the skeleton here is light. Visibility is the theme's job:
 * ZDZ_Plugin_API::user_can_access_app gates the tile; the bridge enforces the
 * per-figure tier on read.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_App implements \Zorderz\Widget_App_Interface {

	public function get_config(): array {
		return [
			'id'          => ZCC_APP_ID,
			'nm'          => __( 'Commission', 'zorderz' ),
			'icon'        => 'calculator',
			'cat'         => 'Finance',
			'cc'          => '#0072B2',
			'desc'        => __( 'Commission, and work by the piece, worked out from your invoices.', 'zorderz' ),
			'roles'       => (array) apply_filters( 'zcc_roles', [ 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator' ] ),
			'bridge_type' => 'inline_widget',
			'admin_url'   => admin_url( 'options-general.php?page=' . ZCC_Admin::PAGE ),
		];
	}

	public function render_mobile_view( int $user_id ): void {
		echo $this->skeleton( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- skeleton is escaped internally
	}

	public function render_dashboard_widget( int $user_id ): ?string {
		return $this->skeleton( $user_id );
	}

	/**
	 * Whose figures this person may choose from, their own first: rows of { key: "c:<user>" for commission or "p:<user>" for
	 * pay per piece, name, plan }. Somebody paid both ways has one of each. The list helps to choose; whether a figure is
	 * shown is decided again where it is worked out.
	 */
	private function choices( int $user_id ): array {
		$own   = ZDZ_Compensation::get_plan( $user_id );
		$payer = ZCC_Visibility::is_pay_admin( $user_id );
		$plans = $payer ? ZDZ_Compensation::all_plans() : [];
		$plans = array_filter( $plans, static function ( $p ) use ( $user_id ) { return (int) $p['party_id'] !== $user_id; } );
		usort( $plans, static function ( $a, $b ) { return strcasecmp( (string) $a['display_name'], (string) $b['display_name'] ); } );
		$rows  = [];
		$guess = ZDZ_Compensation::piece_is_estimate();
		foreach ( array_merge( [ $own ], $plans ) as $p ) {
			$uid   = (int) $p['party_id'];
			$mine  = $uid === $user_id;
			$piece = ! empty( $p['is_piece_worker'] );
			$name  = (string) $p['display_name'] . ( '' !== (string) $p['code'] ? ' (' . $p['code'] . ')' : '' );
			// Somebody without a plan still has a figure to ask for, unless they are who pays: the answer says what is missing.
			if ( ! empty( $p['configured'] ) ? 'piece_rate' !== $p['structure'] : ( ! $piece && ! $payer ) ) {
				$rows[] = [ 'key' => 'c:' . $uid, 'name' => $mine ? __( 'My commission', 'zorderz' ) : $name, 'plan' => self::plan_words( $p ) ];
			}
			if ( $piece ) {
				$title  = $guess ? ( $mine ? __( 'My work by the piece, an estimate', 'zorderz' ) : /* translators: %s: a person */ sprintf( __( '%s: by the piece, an estimate', 'zorderz' ), $name ) )
					: ( $mine ? __( 'My pay per piece', 'zorderz' ) : /* translators: %s: a person */ sprintf( __( '%s: pay per piece', 'zorderz' ), $name ) );
				$rows[] = [ 'key' => 'p:' . $uid, 'name' => $title, 'plan' => ZDZ_Compensation::structure_label( 'piece_rate' ) ];
			}
		}
		return $rows;
	}

	/** A plan in a few words, for beside the person: "Flat rate: 10%, of what is left after costs". */
	private static function plan_words( array $plan ): string {
		if ( empty( $plan['configured'] ) ) {
			return __( 'No pay plan', 'zorderz' );
		}
		$rate = ZDZ_Compensation::plan_rates( $plan );
		if ( ! in_array( $plan['structure'], [ 'flat_rate', 'tiered', 'formula' ], true ) ) {
			return ZDZ_Compensation::structure_label( $plan['structure'] ) . ( '' !== $rate ? ': ' . $rate : '' );
		}
		return 'billed' === $plan['base']
			/* translators: %s: a rate, "10%" or "Tiered: 5% / 7%" */
			? sprintf( __( '%s, on what was billed', 'zorderz' ), $rate )
			/* translators: %s: a rate, "10%" or "Tiered: 5% / 7%" */
			: sprintf( __( '%s, on what is left after costs', 'zorderz' ), $rate );
	}

	/** "What was sold", closed until somebody opens it: the days to choose, and the place for the answer (assets/js/sales.js). */
	private function sales( string $today ): void {
		?>
		<details class="zcc-sales">
			<summary><?php esc_html_e( 'What was sold', 'zorderz' ); ?></summary>
			<p class="zcc-small"><?php esc_html_e( 'Every paid and partly paid invoice of the business, by the day it was paid, with what is on it.', 'zorderz' ); ?></p>
			<div class="zcc-quick">
				<button type="button" class="zdz-btn zdz-btn--secondary zdz-btn--sm zcc-sales-month" data-month="0"><?php esc_html_e( 'This month', 'zorderz' ); ?></button>
				<button type="button" class="zdz-btn zdz-btn--secondary zdz-btn--sm zcc-sales-month" data-month="-1"><?php esc_html_e( 'Last month', 'zorderz' ); ?></button>
			</div>
			<div class="zcc-fields">
				<label class="zcc-label"><?php esc_html_e( 'From', 'zorderz' ); ?> <input type="date" class="zcc-sales-from" value="<?php echo esc_attr( substr( $today, 0, 8 ) . '01' ); ?>"></label>
				<label class="zcc-label"><?php esc_html_e( 'To', 'zorderz' ); ?> <input type="date" class="zcc-sales-to" value="<?php echo esc_attr( $today ); ?>"></label>
			</div>
			<div class="zcc-go"><button type="button" class="zdz-btn zdz-btn--primary zcc-sales-run"><?php esc_html_e( 'Show sales', 'zorderz' ); ?></button></div>
			<div class="zcc-sales-result" aria-live="polite"></div>
		</details>
		<?php
	}

	/** Light, escaped skeleton: what to choose. widget.js draws the answers from the REST routes. */
	private function skeleton( int $user_id ): string {
		$connected = class_exists( 'ZCC_FreshBooks' ) && ZCC_FreshBooks::is_connected();
		$choices   = $connected ? $this->choices( $user_id ) : [];
		$payer     = $connected && ZCC_Visibility::is_pay_admin( $user_id );
		$today     = (string) current_time( 'Y-m-d' );
		$year      = (int) substr( $today, 0, 4 );
		$own       = $choices && in_array( $choices[0]['key'], [ 'c:' . $user_id, 'p:' . $user_id ], true );

		ob_start();
		?>
		<div class="zcc-widget" data-app="<?php echo esc_attr( ZCC_APP_ID ); ?>" data-today="<?php echo esc_attr( $today ); ?>" data-payer="<?php echo $payer ? '1' : '0'; ?>">
			<?php if ( ! $connected ) : ?>
				<p class="zcc-note"><?php esc_html_e( 'Commission is worked out from your billing system, which is not connected yet. An administrator connects it on Zorderz → Credentials.', 'zorderz' ); ?></p>
			<?php elseif ( ! $choices ) : ?>
				<p class="zcc-note"><?php esc_html_e( 'Nobody has a pay plan yet. Set one on a person’s profile: Users, then Edit, then Compensation plan.', 'zorderz' ); ?></p>
			<?php else : ?>
				<div class="zcc-controls">
					<div class="zcc-quick">
						<button type="button" class="zdz-btn zdz-btn--secondary zdz-btn--sm zcc-chip" data-month="0"><?php esc_html_e( 'This month', 'zorderz' ); ?></button>
						<button type="button" class="zdz-btn zdz-btn--secondary zdz-btn--sm zcc-chip" data-month="-1"><?php esc_html_e( 'Last month', 'zorderz' ); ?></button>
					</div>
					<details class="zcc-more"<?php echo $own ? '' : ' open'; ?>>
						<summary><?php echo $payer ? esc_html__( 'Another month or person', 'zorderz' ) : esc_html__( 'Another month', 'zorderz' ); ?></summary>
						<div class="zcc-fields">
							<?php if ( count( $choices ) > 1 || ! $own ) : ?>
								<label class="zcc-label zcc-wide"><?php echo $payer ? esc_html__( 'Person', 'zorderz' ) : esc_html__( 'Show', 'zorderz' ); ?>
									<select class="zcc-who">
										<?php if ( ! $own ) : ?>
											<option value=""><?php esc_html_e( 'Choose a person', 'zorderz' ); ?></option>
										<?php endif; ?>
										<?php foreach ( $choices as $c ) : ?>
											<option value="<?php echo esc_attr( $c['key'] ); ?>" data-plan="<?php echo esc_attr( $c['plan'] ); ?>"><?php echo esc_html( $c['name'] ); ?></option>
										<?php endforeach; ?>
									</select>
								</label>
							<?php else : ?>
								<input type="hidden" class="zcc-who" value="<?php echo esc_attr( $choices[0]['key'] ); ?>" data-plan="<?php echo esc_attr( $choices[0]['plan'] ); ?>">
							<?php endif; ?>
							<label class="zcc-label zcc-wide"><?php
								/* translators: %d: a year */
								echo esc_html( sprintf( __( 'Month of %d', 'zorderz' ), $year ) );
							?>
								<select class="zcc-month">
									<option value=""><?php esc_html_e( 'By the days below', 'zorderz' ); ?></option>
									<?php for ( $m = (int) substr( $today, 5, 2 ); $m >= 1; $m-- ) : ?>
										<option value="<?php echo esc_attr( sprintf( '%04d-%02d', $year, $m ) ); ?>"><?php echo esc_html( ZCC_Period::month_name( $year, $m ) ); ?></option>
									<?php endfor; ?>
								</select>
							</label>
							<label class="zcc-label"><?php esc_html_e( 'From', 'zorderz' ); ?> <input type="date" class="zcc-from" value="<?php echo esc_attr( substr( $today, 0, 8 ) . '01' ); ?>"></label>
							<label class="zcc-label"><?php esc_html_e( 'To', 'zorderz' ); ?> <input type="date" class="zcc-to" value="<?php echo esc_attr( $today ); ?>"></label>
							<label class="zcc-label zcc-wide zcc-only-commission"><?php esc_html_e( 'Invoices', 'zorderz' ); ?>
								<select class="zcc-status">
									<option value="paid,partial"><?php esc_html_e( 'Paid and partly paid', 'zorderz' ); ?></option>
									<option value="paid"><?php esc_html_e( 'Paid', 'zorderz' ); ?></option>
									<option value="partial"><?php esc_html_e( 'Partly paid', 'zorderz' ); ?></option>
									<option value="sent"><?php esc_html_e( 'Not paid yet', 'zorderz' ); ?></option>
									<option value="all"><?php esc_html_e( 'All', 'zorderz' ); ?></option>
								</select>
							</label>
						</div>
					</details>
					<div class="zcc-go">
						<button type="button" class="zdz-btn zdz-btn--primary zcc-run"><?php esc_html_e( 'Calculate', 'zorderz' ); ?></button>
						<span class="zcc-plan"></span>
					</div>
				</div>
				<div class="zcc-stale" role="status" hidden></div>
				<div class="zcc-result" aria-live="polite"></div>
			<?php endif; ?>
			<?php $connected && ZCC_Visibility::may_see_sales( $user_id ) ? $this->sales( $today ) : null; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
