<?php
/**
 * ZCC_Admin — the Commission settings screen.
 *
 * Tabs: the piece rates (keyed by catalog item id, with the check that counts and
 * rates meet), the pay rules (ZCC_Pay_Rules), what waits for a person, errors and omissions (ZCC_Errors), the costs, the material cost rules, the
 * words that read an invoice, the goods on an invoice (ZCC_Goods_Admin), the coverage of a month, the invoice copy, and the
 * newest calculations.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Admin {

	const PAGE = 'zcc-settings';

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_enqueue_scripts', static function ( $hook ) {
			if ( 'settings_page_' . self::PAGE === $hook ) {
				wp_enqueue_style( 'zcc-admin', ZCC_URL . 'assets/css/admin.css', [], zcc_asset_ver( 'assets/css/admin.css' ) );
				if ( 'errors' === sanitize_key( wp_unslash( (string) ( $_GET['tab'] ?? '' ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab is open
					wp_enqueue_style( 'zdz-kit-css', get_template_directory_uri() . '/assets/css/zdz-kit.css', [], (string) @filemtime( get_template_directory() . '/assets/css/zdz-kit.css' ) );   // the look of an invoice's sheet
					wp_enqueue_style( 'zcc-errors', ZCC_URL . 'assets/css/errors.css', [ 'zcc-admin' ], zcc_asset_ver( 'assets/css/errors.css' ) );
				}
			}
		} );
		add_action( 'admin_post_zcc_save_rates', [ __CLASS__, 'save_rates' ] );
		add_action( 'admin_post_zcc_save_reading', [ __CLASS__, 'save_reading' ] );
		add_action( 'admin_post_zcc_save_material', [ __CLASS__, 'save_material' ] );
		add_action( 'admin_post_zcc_ai', [ __CLASS__, 'ai_action' ] );
		add_action( 'admin_post_zcc_review_dismiss', [ __CLASS__, 'review_dismiss' ] );
		add_action( 'admin_post_zcc_settle_held', [ __CLASS__, 'settle_held' ] );
		add_action( 'admin_post_zcc_give_sale', [ __CLASS__, 'give_sale' ] );
		add_action( 'admin_post_zcc_save_job_rules', [ __CLASS__, 'save_job_rules' ] );
		ZCC_Pay_Rules::init();
		ZCC_Cost_Admin::init();
		ZCC_Goods_Admin::init();
		ZCC_Copy_Admin::init();
	}

	/** Cost screens and actions: the administrator tier that may see costs (not View As, Privacy View or the shared device). */
	private static function costs_ok(): bool {
		return current_user_can( 'manage_options' ) && class_exists( 'ZCC_Visibility' ) && ZCC_Visibility::may_see_costs( get_current_user_id() );
	}

	/** The same, and other people's commission: Review, "Errors and omissions", and the calculations. */
	private static function pay_ok(): bool {
		return self::costs_ok() && ZCC_Visibility::is_pay_admin( get_current_user_id() );
	}

	private static function back( string $tab, array $args = [] ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => self::PAGE, 'tab' => $tab ], $args ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	/** How many sales and pieces wait for a person, for whoever may settle them. */
	private static function waiting(): int {
		return self::pay_ok() && class_exists( 'ZCC_Review' ) ? count( ZCC_Review::open() ) : 0;
	}

	/** How many problems about money are open under "Errors and omissions", for whoever may see them. */
	private static function wrong(): int {
		return self::pay_ok() && class_exists( 'ZCC_Errors' ) ? ZCC_Errors::open_count() : 0;
	}

	public static function menu(): void {
		$n = self::waiting() + self::wrong();
		add_submenu_page(
			'options-general.php',
			__( 'Commission', 'zorderz' ),
			__( 'Commission', 'zorderz' ) . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ),   // money waits: an administrator sees it without opening the page
			'manage_options',
			self::PAGE,
			[ __CLASS__, 'render' ]
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = [
			'rates'       => __( 'Piece rates', 'zorderz' ),
			'rules'       => __( 'Pay rules', 'zorderz' ),
			'review'      => __( 'Review', 'zorderz' ) . ( self::waiting() ? ' (' . self::waiting() . ')' : '' ),
			'errors'      => __( 'Errors and omissions', 'zorderz' ) . ( self::wrong() ? ' (' . self::wrong() . ')' : '' ),
			'costs'       => __( 'Costs', 'zorderz' ),
			'material'    => __( 'Material cost', 'zorderz' ),
			'reading'     => __( 'Reading invoices', 'zorderz' ),
			'goods'       => __( 'Goods on invoices', 'zorderz' ),
			'coverage'    => __( 'Coverage', 'zorderz' ),
			'copy'        => __( 'Invoice copy', 'zorderz' ),
			'history'     => __( 'Calculations', 'zorderz' ),
		];
		if ( ! self::costs_ok() ) {
			unset( $tabs['costs'], $tabs['material'], $tabs['review'], $tabs['errors'], $tabs['copy'], $tabs['history'] );
		} elseif ( ! self::pay_ok() ) {
			unset( $tabs['review'], $tabs['errors'], $tabs['history'] );
		}
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'rates'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab select
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'rates';
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Commission', 'zorderz' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'How people are paid is among the most private things a business keeps: only administrators see this screen. A person\'s commission plan is set on their user profile; the piece rates below go by catalog item, so what is counted and what is paid are always the same item.', 'zorderz' ); ?>
			</p>
			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a class="nav-tab<?php echo $active === $slug ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => $slug ], admin_url( 'options-general.php' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</h2>
			<?php
			if ( isset( $_GET['zcc_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a notice after a redirect
				echo '<div class="notice notice-info"><p>' . esc_html( sanitize_text_field( wp_unslash( (string) $_GET['zcc_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			foreach ( class_exists( 'ZDZ_Compensation' ) && method_exists( 'ZDZ_Compensation', 'shared_code_notices' ) ? ZDZ_Compensation::shared_code_notices() : [] as $notice ) {
				echo '<div class="notice notice-warning"><p>' . esc_html( $notice ) . '</p></div>';
			}
			if ( $active === 'rules' ) {
				ZCC_Pay_Rules::render();
			} elseif ( $active === 'review' ) {
				self::render_review_tab();
			} elseif ( $active === 'errors' ) {
				self::script( 'zcc-errors', 'errors.js', 'zccErrors', ZCC_Errors::script_data() );
				ZCC_Errors::render();
			} elseif ( $active === 'costs' ) {
				ZCC_Cost_Admin::render();
			} elseif ( $active === 'material' ) {
				self::render_material_tab();
			} elseif ( $active === 'coverage' ) {
				self::render_coverage_tab();
			} elseif ( $active === 'reading' ) {
				ZCC_Reading::render();
				ZCC_Job_Rules::render();
			} elseif ( $active === 'goods' ) {
				ZCC_Goods_Admin::render();
				if ( self::costs_ok() ) {
					self::render_material_report( 'goods' );
				}
			} elseif ( $active === 'copy' ) {
				ZCC_Copy_Admin::render();
			} elseif ( $active === 'history' ) {
				self::render_history_tab();
			} else {
				self::render_rates_tab();
			}
			?>
		</div>
		<?php
	}

	/** The newest calculations as they were answered (ZCC_Audit), so that a figure somebody was shown can be explained. */
	private static function render_history_tab(): void {
		$rows = ZCC_Audit::recent();
		$name = static function ( $uid ): string {
			$u = get_userdata( (int) $uid );
			/* translators: %d: the number of a person's account */
			return $u ? (string) $u->display_name : sprintf( __( 'account %d', 'zorderz' ), (int) $uid );
		};
		?>
		<h2><?php esc_html_e( 'Calculations', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'The newest 50 commissions the chat worked out: who asked, about whom, and what the answer was at that moment.', 'zorderz' ); ?></p>
		<?php
		if ( ! $rows ) {
			echo '<p><em>' . esc_html( null === $rows ? __( 'The list could not be read. Reload the page.', 'zorderz' ) : __( 'None yet.', 'zorderz' ) ) . '</em></p>';
			return;
		}
		echo '<table class="widefat striped zcc-wide-table"><thead><tr>';
		foreach ( [ __( 'When', 'zorderz' ), __( 'Who asked', 'zorderz' ), __( 'About', 'zorderz' ), __( 'From', 'zorderz' ), __( 'To', 'zorderz' ), __( 'Invoices', 'zorderz' ), __( 'Rate', 'zorderz' ), __( 'Commission', 'zorderz' ) ] as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$when  = (int) $r['at'] > 0 ? (string) wp_date( trim( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ) ), (int) $r['at'] ) : '';
			$money = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( (float) $r['total_commission'], 2 ) : number_format( (float) $r['total_commission'], 2 );
			echo '<tr>';
			foreach ( [ $when, $name( $r['user_id'] ), $name( $r['target_user_id'] ), (string) $r['date_range_start'], (string) $r['date_range_end'], (string) (int) $r['invoice_count'], (string) $r['commission_rate'], $money ] as $cell ) {
				echo '<td>' . esc_html( $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/** The piece rates, and the check that counts and rates meet (ZCC_Self_Test). */
	private static function render_rates_tab(): void {
		$rates    = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::piece_rates() : [];
		$selftest = class_exists( 'ZCC_Self_Test' ) ? ZCC_Self_Test::run() : [ 'passed' => false, 'results' => [] ];
		$payable  = class_exists( 'ZCC_Installer_Pay' ) ? ZCC_Installer_Pay::payable_item_ids() : [];
		?>
		<h2><?php esc_html_e( 'Check: counts and rates', 'zorderz' ); ?></h2>
		<p>
			<strong><?php echo $selftest['passed'] ? '✅ ' . esc_html__( 'PASS', 'zorderz' ) : '❌ ' . esc_html__( 'FAIL', 'zorderz' ); ?></strong>
			 · <?php esc_html_e( 'pay for made-up counts and rates comes out right, and a missing rate is said, never paid as 0.', 'zorderz' ); ?>
		</p>
		<ul>
			<?php foreach ( (array) $selftest['results'] as $r ) : ?>
				<li><?php echo ( ! empty( $r['ok'] ) ? '✅' : '❌' ) . ' ' . esc_html( $r['name'] ) . ': ' . esc_html( $r['detail'] ); ?></li>
			<?php endforeach; ?>
		</ul>

		<h2><?php esc_html_e( 'Piece rates (per item)', 'zorderz' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_save_rates">
			<?php wp_nonce_field( 'zcc_save_rates' ); ?>
			<table class="form-table">
				<?php
				$ids = array_values( array_unique( array_merge( array_keys( $rates ), $payable ) ) );
				if ( empty( $ids ) ) :
					?>
					<tr><td><em><?php esc_html_e( 'No item ids yet. Add countable items to the Item Engine (with a bench_payable attribute), then set what one pays here.', 'zorderz' ); ?></em></td></tr>
				<?php else : ?>
					<?php foreach ( $ids as $item_id ) : $row = $rates[ $item_id ] ?? [ 'rate' => '', 'unit' => 'per_item' ]; ?>
						<tr>
							<th><label><?php echo esc_html( $item_id ); ?></label></th>
							<td>
								<input type="number" step="0.01" min="0" name="rates[<?php echo esc_attr( $item_id ); ?>][rate]" value="<?php echo esc_attr( $row['rate'] === '' ? '' : (float) $row['rate'] ); ?>" class="small-text">
								<input type="hidden" name="rates[<?php echo esc_attr( $item_id ); ?>][unit]" value="<?php echo esc_attr( $row['unit'] ?? 'per_item' ); ?>">
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</table>
			<p><label><input type="checkbox" name="estimate" value="1" <?php checked( ZDZ_Compensation::piece_is_estimate() ); ?>> <?php esc_html_e( 'Nobody is paid by the piece here: the sums are an estimate, to see what the work would come to. Every page says so then.', 'zorderz' ); ?></label></p>
			<?php submit_button( __( 'Save piece rates', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Coverage (ZCC_Coverage): how many invoices of this month name a salesperson, what the
	 * others come to, and how near the look-back the late payments came. The invoices are
	 * read only when an administrator presses "Measure now".
	 */
	private static function render_coverage_tab(): void {
		$connected = class_exists( 'ZCC_FreshBooks' ) && ZCC_FreshBooks::is_connected();
		$lookback  = ZCC_Coverage::lookback_days();
		$measure   = isset( $_GET['measure'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only diagnostic, no state change
		?>
		<h2><?php esc_html_e( 'Attribution coverage', 'zorderz' ); ?></h2>
		<p class="description">
			<?php
			printf(
				/* translators: %d: a number of days. */
				esc_html__( 'Does every invoice name a salesperson, and was any paid so late that it could be missed? Commission reads the invoices issued up to %d days before a period (change it under Reading invoices). This page counts invoices and gives one total for the whole company, never what a person earns. It changes no figure.', 'zorderz' ),
				(int) $lookback
			);
			?>
		</p>
		<?php if ( ! $connected ) : ?>
			<p><em><?php esc_html_e( 'The billing system is not connected, so there is nothing to measure.', 'zorderz' ); ?></em></p>
		<?php endif; ?>
		<p>
			<a class="button" href="<?php echo esc_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => 'coverage', 'measure' => 1 ], admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Measure now (this month)', 'zorderz' ); ?></a>
		</p>
		<?php
		if ( $measure && $connected && class_exists( 'ZCC_Coverage' ) ) {
			$start = current_time( 'Y-m-01' );
			$end   = current_time( 'Y-m-d' );
			$cov   = [];
			try {
				$invoices = ZCC_FreshBooks::get_invoices( $start, $end );
				$cov      = ! $invoices && '' !== ZCC_FreshBooks::last_error() ? [] : ZCC_Coverage::snapshot( $invoices );
			} catch ( \Throwable $e ) {
				$cov = [];
			}
			if ( ! $cov ) {
				echo '<p><em>' . esc_html__( 'The invoices could not be loaded just now, so nothing was measured. Try again in a minute.', 'zorderz' ) . '</em></p>';
			}
			if ( $cov ) {
				$binding = ( (int) ( $cov['gap_over_floor'] ?? 0 ) ) > 0;
				?>
				<table class="widefat striped" style="max-width:640px">
					<tbody>
						<tr><th><?php esc_html_e( 'Invoices read', 'zorderz' ); ?></th><td><?php echo (int) $cov['fetched']; ?></td></tr>
						<tr><th><?php esc_html_e( 'With a salesperson code', 'zorderz' ); ?></th><td><?php echo (int) $cov['attributed']; ?></td></tr>
						<tr><th><?php esc_html_e( 'With none', 'zorderz' ); ?></th><td><?php echo (int) $cov['unattributed']; ?></td></tr>
						<?php if ( ZCC_Attribution::by_estimate() ) : ?>
							<tr><th><?php esc_html_e( 'Of those, sold by whoever their estimate names', 'zorderz' ); ?></th><td><?php echo (int) $cov['by_estimate']; ?></td></tr>
						<?php endif; ?>
						<tr><th><?php esc_html_e( 'Billed on those with none, whole company', 'zorderz' ); ?></th><td><?php echo esc_html( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$' ) . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( (float) $cov['unattributed_rev'], 2 ) : number_format( (float) $cov['unattributed_rev'], 2 ) ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Of those, with somebody\'s initials but no brackets: look at these', 'zorderz' ); ?></th><td><?php echo (int) $cov['initials_only']; ?></td></tr>
						<tr><th><?php esc_html_e( 'Look-back', 'zorderz' ); ?></th><td><?php echo (int) $cov['lookback_days']; ?> <?php esc_html_e( 'days', 'zorderz' ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Paid in the last fifth of it', 'zorderz' ); ?></th><td><?php echo (int) $cov['gap_near_floor']; ?></td></tr>
						<tr><th><?php esc_html_e( 'Paid, or still open, after it', 'zorderz' ); ?></th><td><?php echo ( $binding ? '⚠ ' : '' ) . (int) $cov['gap_over_floor']; ?></td></tr>
						<tr><th><?php esc_html_e( 'Longest wait for a payment', 'zorderz' ); ?></th><td><?php echo (int) $cov['max_gap_days']; ?> <?php esc_html_e( 'days', 'zorderz' ); ?></td></tr>
					</tbody>
				</table>
				<?php if ( $binding ) : ?>
					<p><strong>⚠ <?php esc_html_e( 'Some invoices waited longer than the look-back. Make it longer under Reading invoices, so that one paid late is not missed.', 'zorderz' ); ?></strong></p>
				<?php endif; ?>
				<?php
			}
		}
	}

	/** Who made the estimates behind the sales that wait: item key => { name, code, estimate }. Shown and chosen in advance, paid only when an administrator says so. */
	public static function who_sold( array $items ): array {
		if ( ! class_exists( 'ZEST_Salesperson' ) || ! method_exists( 'ZEST_Salesperson', 'who_sold' ) ) {
			return [];
		}
		$ask  = [];
		$keys = [];
		foreach ( $items as $key => $r ) {
			if ( ! in_array( $r['role'] ?? '', [ 'install', 'held' ], true ) ) {
				$ask[ (int) $r['invoice_id'] ] = [ 'number' => (string) ( $r['invoice_number'] ?? '' ), 'estimate_number' => (string) ( $r['estimate_number'] ?? '' ) ];
				$keys[ (int) $r['invoice_id'] ] = $key;
			}
		}
		try {
			$out   = [];
			$found = $ask ? ZEST_Salesperson::who_sold( $ask ) : [];
			$codes = $found ? array_column( ZDZ_Compensation::all_plans(), 'code', 'party_id' ) : [];
			foreach ( $found as $id => $who ) {
				$out[ $keys[ $id ] ] = [ 'code' => ZDZ_Compensation::code_key( $codes[ (int) $who['user_id'] ] ?? '' ) ] + $who;   // the code a sale is given to them by
			}
			return $out;
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * The people a sale can be given to, who have a pay plan and a code: code => name. Where two people have one code, each of
	 * them by "#" and their user id, with the code behind the name (ZCC_Rep_Overrides::assign()).
	 */
	private static function sellers(): array {
		$names  = [];
		$shared = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::shared_codes() : [];
		foreach ( class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::all_plans() : [] as $plan ) {
			$code = ZDZ_Compensation::code_key( $plan['code'] ?? '' );
			if ( '' === $code ) {
				continue;
			}
			$name = (string) ( $plan['display_name'] ?? $code );
			if ( in_array( (int) ( $plan['party_id'] ?? 0 ), $shared[ $code ] ?? [], true ) ) {
				$names[ '#' . (int) $plan['party_id'] ] = $name . ' (' . $code . ')';
			} else {
				$names[ $code ] = $name;
			}
		}
		asort( $names );
		return $names;
	}

	/** One of sellers() as it is shown. */
	private static function seller( string $value, string $name ): string {
		return '#' === substr( $value, 0, 1 ) ? $name : $name . ' (' . $value . ')';
	}

	/** The form that says whose sale a row of the Review list is. */
	private static function give_form( string $key, array $names, string $chosen = '' ): void {
		?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_give_sale"><input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>"><?php wp_nonce_field( 'zcc_give_sale' ); ?>
						<select name="code" required aria-label="<?php esc_attr_e( 'Whose sale is it?', 'zorderz' ); ?>"><option value=""><?php esc_html_e( 'Whose sale is it?', 'zorderz' ); ?></option><?php foreach ( $names as $code => $name ) : ?><option value="<?php echo esc_attr( (string) $code ); ?>"<?php echo (string) $code === $chosen ? ' selected' : ''; ?>><?php echo esc_html( self::seller( (string) $code, $name ) ); ?></option><?php endforeach; ?></select>
						<button class="button button-primary"><?php esc_html_e( 'It is theirs', 'zorderz' ); ?></button></form><?php
	}

	/** Review items (money nobody is paid on yet) and the Ai's proposals for unclear lines. */
	private static function render_review_tab(): void {
		$items = class_exists( 'ZCC_Review' ) ? ZCC_Review::open() : [];
		$props = class_exists( 'ZCC_Ai' ) ? ZCC_Ai::all() : [];
		$given = class_exists( 'ZCC_Rep_Overrides' ) ? ZCC_Rep_Overrides::rows() : [];
		$names = self::sellers();
		$sold = self::who_sold( $items );
		?>
		<h2><?php esc_html_e( 'Waiting for a person', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Nobody is paid on these until they are settled: choose whose sale it is here, record the installer, or mark the installer in Team Roles. "Settled" only takes the item off this list. Where something is in question, the statement in Commission says on which line: put it right there and work the month out again, or decide here.', 'zorderz' ); ?></p>
		<?php if ( ! $items ) : ?>
			<p><em><?php esc_html_e( 'Nothing waiting.', 'zorderz' ); ?></em></p>
		<?php else : ?>
			<table class="widefat striped zcc-table"><thead><tr><th><?php esc_html_e( 'Invoice', 'zorderz' ); ?></th><th><?php esc_html_e( 'Pay', 'zorderz' ); ?></th><th><?php esc_html_e( 'Why', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
			<?php foreach ( $items as $key => $r ) : ?>
				<tr>
					<td class="zcc-short" data-label="<?php esc_attr_e( 'Invoice', 'zorderz' ); ?>"><?php echo esc_html( (string) ( $r['invoice_number'] ?? '' ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Pay', 'zorderz' ); ?>"><?php echo esc_html( 'install' === ( $r['role'] ?? '' ) ? __( 'Piece rate', 'zorderz' ) : __( 'Commission', 'zorderz' ) ); ?><?php echo ! empty( $r['item_id'] ) ? ' · ' . esc_html( (string) $r['item_id'] ) : ''; ?><?php echo 'held' === ( $r['role'] ?? '' ) || ! empty( $r['asked'] ) ? '<br>' . esc_html( implode( ' · ', array_filter( [ self::person( (int) ( $r['people'][0] ?? 0 ) ), '' !== (string) ( $r['month'] ?? '' ) ? ZCC_Month_Lock::month_name( (string) $r['month'] ) : '' ], 'strlen' ) ) ) : ''; ?></td>
					<?php $mine = $sold[ $key ] ?? []; ?>
					<td data-label="<?php esc_attr_e( 'Why', 'zorderz' ); ?>"><?php echo esc_html( ZCC_Review::why( $r ) ); ?><?php if ( $mine ) : ?><br><strong><?php
						/* translators: 1: a person, 2: the number of an estimate */
						echo esc_html( sprintf( __( '%1$s made estimate %2$s for it.', 'zorderz' ), $mine['name'], $mine['estimate'] ) ); ?></strong><?php if ( ! isset( $names[ $mine['code'] ] ) ) : ?> <?php esc_html_e( 'They have no pay plan with a code yet, so the sale cannot be given to them.', 'zorderz' ); ?><?php endif; ?><?php endif; ?></td>
					<td class="zcc-act"><?php if ( ! empty( $r['asked'] ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_settle_held"><input type="hidden" name="key" value="<?php echo esc_attr( (string) $key ); ?>"><input type="hidden" name="asked" value="<?php echo esc_attr( (string) $r['asked'] ); ?>"><?php wp_nonce_field( 'zcc_settle_held' ); ?>
						<button class="button button-primary" name="say" value="pay"><?php echo esc_html( 'install' === ( $r['role'] ?? '' ) ? __( 'Pay them as they were counted', 'zorderz' ) : __( 'Pay it as it was worked out', 'zorderz' ) ); ?></button>
						<button class="button" name="say" value="not"><?php esc_html_e( 'Pay nothing on it', 'zorderz' ); ?></button></form><?php endif; ?>
						<?php
						$whose = 'held' === ( $r['role'] ?? '' ) ? (bool) array_intersect( (array) ( $r['asks'] ?? [] ), ZCC_Held::WHOSE ) && empty( $r['shared'] ) : 'install' !== ( $r['role'] ?? '' );
						if ( $whose && $names ) {
							self::give_form( (string) $key, $names, (string) ( $mine['code'] ?? '' ) );
						}
						?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_review_dismiss"><input type="hidden" name="key" value="<?php echo esc_attr( (string) $key ); ?>"><?php wp_nonce_field( 'zcc_review_dismiss' ); ?><button class="button"><?php esc_html_e( 'Settled', 'zorderz' ); ?></button></form></td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
		<?php endif; ?>
		<?php if ( $given ) : ?>
			<h2><?php esc_html_e( 'Sales given by hand', 'zorderz' ); ?></h2>
			<table class="widefat striped zcc-table"><thead><tr><th><?php esc_html_e( 'Invoice', 'zorderz' ); ?></th><th><?php esc_html_e( 'Whose sale', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
			<?php foreach ( $given as $r ) : ?>
				<tr>
					<td class="zcc-short" data-label="<?php esc_attr_e( 'Invoice', 'zorderz' ); ?>"><?php echo esc_html( '' !== (string) ( $r['note'] ?? '' ) ? (string) $r['note'] : (string) $r['invoice_id'] ); ?></td>
					<td data-label="<?php esc_attr_e( 'Whose sale', 'zorderz' ); ?>"><?php
					$code = ZDZ_Compensation::code_key( $r['rep_code'] ?? '' );
					$name = (int) ( $r['user_id'] ?? 0 ) > 0 ? self::person( (int) $r['user_id'] ) : ( $names[ $code ] ?? '' );   // a row from before persons were kept has only the code
					echo esc_html( '' !== $name ? $name . ' (' . $code . ')' : $code );
					?></td>
					<td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_give_sale"><input type="hidden" name="take_back" value="<?php echo esc_attr( (string) $r['invoice_id'] ); ?>"><?php wp_nonce_field( 'zcc_give_sale' ); ?><button class="button"><?php esc_html_e( 'Take back', 'zorderz' ); ?></button></form></td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
		<?php endif; ?>

		<?php self::render_decided(); ?>

		<?php self::render_unassigned( $names ); ?>

		<h2><?php esc_html_e( 'Ai proposals for unclear lines', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Lines the catalog could not place are booked at no cost and flagged. The Ai can propose which catalog item each one is; nothing changes until you confirm a proposal, which teaches the classifier that exact line. Customer details are hidden from the Ai and from this list.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_ai"><input type="hidden" name="do" value="propose"><?php wp_nonce_field( 'zcc_ai' ); ?>
			<button class="button"><?php esc_html_e( 'Ask about this month’s unclear lines', 'zorderz' ); ?></button>
		</form>
		<?php if ( $props ) : ?>
			<table class="widefat striped zcc-table"><thead><tr><th><?php esc_html_e( 'Line', 'zorderz' ); ?></th><th><?php esc_html_e( 'Proposed item', 'zorderz' ); ?></th><th><?php esc_html_e( 'Status', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
			<?php foreach ( array_reverse( $props, true ) as $key => $p ) : ?>
				<tr>
					<td data-label="<?php esc_attr_e( 'Line', 'zorderz' ); ?>"><?php echo esc_html( (string) ( $p['shown'] ?? '' ) ); ?><?php echo '' !== (string) ( $p['note'] ?? '' ) ? '<br><small>' . esc_html( (string) $p['note'] ) . '</small>' : ''; ?></td>
					<td data-label="<?php esc_attr_e( 'Proposed item', 'zorderz' ); ?>"><?php echo esc_html( '' !== (string) ( $p['item_id'] ?? '' ) ? (string) $p['item_id'] : ( ! empty( $p['non_product'] ) ? __( '(not a product)', 'zorderz' ) : __( '(no item)', 'zorderz' ) ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Status', 'zorderz' ); ?>"><?php echo esc_html( (string) ( $p['status'] ?? '' ) ); ?></td>
					<td>
						<?php if ( 'proposed' === ( $p['status'] ?? '' ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="zcc_ai"><input type="hidden" name="key" value="<?php echo esc_attr( (string) $key ); ?>"><?php wp_nonce_field( 'zcc_ai' ); ?>
							<input type="text" name="item_id" class="regular-text" placeholder="<?php echo esc_attr( (string) ( $p['item_id'] ?? '' ) ); ?>">
							<button class="button button-primary" name="do" value="confirm"><?php esc_html_e( 'Confirm', 'zorderz' ); ?></button>
							<button class="button" name="do" value="reject"><?php esc_html_e( 'Reject', 'zorderz' ); ?></button>
						</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
		<?php endif; ?>
		<?php
	}

	private static function person( int $uid ): string {
		return $uid > 0 ? (string) ( ZDZ_Compensation::get_plan( $uid )['display_name'] ?? '' ) : '';
	}

	/** So many decisions are listed; the others are found by the number of the invoice. */
	const DECIDED = 100;

	/** What was decided on sales in question, the newest first, to take back while the sale is not locked. */
	private static function render_decided(): void {
		$every = array_reverse( ZCC_Held::all(), true );
		if ( ! $every ) {
			return;
		}
		$find   = isset( $_GET['invoice'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_GET['invoice'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only search
		$all    = '' === $find ? $every : array_filter( $every, static function ( $d ) use ( $find ) { return ltrim( (string) ( $d['number'] ?? '' ), '0' ) === ltrim( $find, '0' ); } );
		$all    = array_slice( $all, 0, self::DECIDED, true );
		$of     = static function ( string $key ): array { return array_pad( explode( ':', $key, 4 ), 4, '' ); };   // role, person, invoice, item
		$ask    = [];
		foreach ( array_keys( $all ) as $key ) {
			list( , $uid, $invoice ) = $of( (string) $key );
			$ask[ (int) $uid ][]     = (int) $invoice;
		}
		$locked = [];
		foreach ( $ask as $uid => $ids ) {
			$locked[ $uid ] = ZCC_Held::is_shut( $uid, $ids );
		}
		?>
		<h2 id="zcc-decided"><?php esc_html_e( 'Decided', 'zorderz' ); ?></h2>
		<?php if ( '' !== $find || count( $every ) > self::DECIDED ) : ?>
			<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>#zcc-decided"><input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>"><input type="hidden" name="tab" value="review">
				<label><?php esc_html_e( 'Invoice', 'zorderz' ); ?> <input type="text" name="invoice" value="<?php echo esc_attr( $find ); ?>"></label> <button class="button"><?php esc_html_e( 'Find', 'zorderz' ); ?></button>
				<?php /* translators: %d: a number of decisions */ echo esc_html( sprintf( __( 'The newest %d are listed. Find an older one by its invoice.', 'zorderz' ), self::DECIDED ) ); ?></form>
			<?php if ( ! $all ) : ?><p><em><?php esc_html_e( 'Nothing was decided on that invoice.', 'zorderz' ); ?></em></p><?php return; endif; ?>
		<?php endif; ?>
		<table class="widefat striped zcc-table"><thead><tr><th><?php esc_html_e( 'Invoice', 'zorderz' ); ?></th><th><?php esc_html_e( 'For', 'zorderz' ); ?></th><th><?php esc_html_e( 'What was decided', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
		<?php foreach ( $all as $key => $d ) : ?>
			<?php
			list( $role, $uid, $invoice, $item ) = $of( (string) $key );
			$shut = 'sale' === $role && in_array( (int) $invoice, $locked[ (int) $uid ] ?? [], true );
			?>
			<tr>
				<td class="zcc-short" data-label="<?php esc_attr_e( 'Invoice', 'zorderz' ); ?>"><?php echo esc_html( '' !== (string) ( $d['number'] ?? '' ) ? (string) $d['number'] : $invoice ); ?></td>
				<td data-label="<?php esc_attr_e( 'For', 'zorderz' ); ?>"><?php echo esc_html( self::person( (int) $uid ) . ( '' !== $item ? ' · ' . $item : '' ) ); ?></td>
				<td data-label="<?php esc_attr_e( 'What was decided', 'zorderz' ); ?>"><?php echo esc_html( ( 'pay' === ( $d['say'] ?? '' ) ? __( 'Paid as it was worked out', 'zorderz' ) : __( 'Nothing is paid on it', 'zorderz' ) ) . ' · ' . ZCC_Held::by_whom( $d ) ); ?></td>
				<td><?php if ( $shut ) : ?><?php esc_html_e( 'Locked', 'zorderz' ); ?><?php else : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_settle_held"><input type="hidden" name="back" value="<?php echo esc_attr( (string) $key ); ?>"><?php wp_nonce_field( 'zcc_settle_held' ); ?><button class="button"><?php esc_html_e( 'Take back', 'zorderz' ); ?></button></form><?php endif; ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}

	/**
	 * Sales of any days that nobody is named for, the ones no calculation has met yet too. assets/js/unassigned.js asks for
	 * them and gives them to somebody, one at a time, in place: a whole year is a slow read, so the page is not loaded again.
	 */
	private static function render_unassigned( array $names ): void {
		self::script( 'zcc-unassigned', 'unassigned.js', 'zccUnassigned', [
			'url'    => esc_url_raw( rest_url( ZCC_REST_NS . '/commission/' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'people' => (object) $names,
			'words'  => [
				'loading' => __( 'Reading the invoices…', 'zorderz' ),
				'dates'   => __( 'Choose both days, the first one no later than the second.', 'zorderz' ),
				/* translators: %s: a number of invoices */
				'none'    => __( 'Somebody is named for each of the %s paid invoices of these days.', 'zorderz' ),
				/* translators: 1: a number of invoices, 2: a number of invoices */
				'found'   => __( 'Nobody is named for %1$s of the %2$s paid invoices of these days.', 'zorderz' ),
				'nobody'  => __( 'Nobody has a pay plan with a code yet, so a sale cannot be given to anybody.', 'zorderz' ),
				'invoice' => __( 'Invoice', 'zorderz' ),
				'customer' => __( 'Customer', 'zorderz' ),
				'date'    => __( 'Date', 'zorderz' ),
				'amount'  => __( 'Amount', 'zorderz' ),
				'why'     => __( 'Why', 'zorderz' ),
				'whose'   => __( 'Whose sale is it?', 'zorderz' ),
				'give'    => __( 'It is theirs', 'zorderz' ),
				/* translators: %s: a person */
				'given'   => __( 'Given to %s.', 'zorderz' ),
				'back'    => __( 'Take back', 'zorderz' ),
				'taken'   => __( 'Taken back.', 'zorderz' ),
				'failed'  => __( 'That did not work. Try again.', 'zorderz' ),
			],
		] );
		$today = (string) current_time( 'Y-m-d' );
		?>
		<h2><?php esc_html_e( 'Find sales without a salesperson', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'The list above has only what a calculation has met. Here any days can be searched, for example the time before you wrote codes on invoices. It looks at paid and partly paid invoices, by the day they were paid. Giving a sale to somebody is kept here and never written into the billing system.', 'zorderz' ); ?></p>
		<p>
			<label><?php esc_html_e( 'From', 'zorderz' ); ?> <input type="date" id="zcc-un-from" value="<?php echo esc_attr( substr( $today, 0, 4 ) . '-01-01' ); ?>"></label>
			<label><?php esc_html_e( 'to', 'zorderz' ); ?> <input type="date" id="zcc-un-to" value="<?php echo esc_attr( $today ); ?>"></label>
			<button type="button" class="button" id="zcc-un-run"><?php esc_html_e( 'Find them', 'zorderz' ); ?></button>
		</p>
		<p id="zcc-un-status" role="status"></p>
		<div id="zcc-un-list"></div>
		<?php
	}

	/** One of this app's scripts on the settings screen, with the theme's kit under it, which the dashboard's own pages do not bring. */
	private static function script( string $handle, string $file, string $name, array $data ): void {
		if ( ! wp_script_is( 'zdz-kit-js', 'registered' ) ) {
			wp_register_script( 'zdz-kit-js', get_template_directory_uri() . '/assets/js/zdz-kit.js', [], (string) @filemtime( get_template_directory() . '/assets/js/zdz-kit.js' ), true );
		}
		wp_add_inline_script( 'zdz-kit-js', 'window.zdzData=Object.assign(' . wp_json_encode( [ 'l10n' => ZDZ_Business_Profile::l10n_for_js() ], JSON_HEX_TAG | JSON_HEX_AMP ) . ',window.zdzData||{});', 'before' );   // the business's money and dates
		wp_enqueue_script( $handle, ZCC_URL . 'assets/js/' . $file, [ 'zdz-kit-js' ], zcc_asset_ver( 'assets/js/' . $file ), true );
		wp_localize_script( $handle, $name, $data );
	}

	/** The material cost rules and the what-if report. */
	private static function render_material_tab(): void {
		$c = ZCC_Material_Cost::get();
		$areas = '';
		foreach ( $c['areas'] as $n => $r ) {
			$areas .= $n . ' | ' . self::shown_rate( $r ) . "\n";
		}
		$fams = '';
		foreach ( $c['families'] as $f => $g ) {
			$fams .= $f . ' | ' . $g . "\n";
		}
		$groups = '';
		foreach ( $c['groups'] as $g => $l ) {
			$groups .= $g . ' | ' . $l . ' | ' . ( $c['tax_areas'][ $g ] ?? '' ) . "\n";
		}
		?>
		<h2><?php esc_html_e( 'Material cost rules', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Price-book families whose lines take the supplier cost from the price book, and the purchase tax paid on materials by supplier group. They change nothing until the start date, and then only invoices paid on or after it. Locked months are never recalculated. Set the start date only once the written commission plan says so.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_save_material"><?php wp_nonce_field( 'zcc_save_material' ); ?>
			<p><label><?php esc_html_e( 'Start date (YYYY-MM-DD, empty = off)', 'zorderz' ); ?> <input type="text" name="start_date" value="<?php echo esc_attr( (string) $c['start_date'] ); ?>"></label>
			<label><input type="checkbox" name="confirm_past" value="1"> <?php esc_html_e( 'The signed plan covers invoices paid since that day', 'zorderz' ); ?></label></p>
			<p><label><?php esc_html_e( 'Tax areas: one per line, "name | rate %"', 'zorderz' ); ?><br><textarea name="areas" rows="4" cols="60" class="zcc-text"><?php echo esc_textarea( $areas ); ?></textarea></label></p>
			<p><label><?php esc_html_e( 'Supplier groups: "key | label | tax area"', 'zorderz' ); ?><br><textarea name="groups" rows="4" cols="60" class="zcc-text"><?php echo esc_textarea( $groups ); ?></textarea></label></p>
			<p><label><?php esc_html_e( 'Price-book families: "family key | supplier group"', 'zorderz' ); ?><br><textarea name="families" rows="3" cols="60" class="zcc-text"><?php echo esc_textarea( $fams ); ?></textarea></label></p>
			<?php submit_button( __( 'Save material cost rules', 'zorderz' ) ); ?>
		</form>
		<?php
		self::render_material_report();
	}

	/** "What would change": each salesperson's commission with and without the rules above ($rules: ZCC_Material_Cost::report_row()). assets/js/material-report.js asks month by month. */
	private static function render_material_report( string $rules = 'material' ): void {
		$people = [];
		foreach ( ZDZ_Compensation::all_plans() as $p ) {
			if ( '' !== (string) $p['code'] && ! in_array( $p['structure'], [ 'piece_rate', 'salary_only' ], true ) ) {
				$people[] = [ 'id' => (int) $p['party_id'], 'name' => (string) $p['display_name'] ];
			}
		}
		$last = gmdate( 'Y-m', strtotime( 'first day of last month', strtotime( current_time( 'Y-m-d' ) ) ) );
		self::script( 'zcc-material-report', 'material-report.js', 'zccReport', [
			'url'    => esc_url_raw( add_query_arg( 'rules', $rules, rest_url( ZCC_REST_NS . '/commission/material-report' ) ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'people' => $people,
			'words'  => [
				/* translators: 1: a person, 2: a month, 3: how many months were asked for so far, 4: how many there are */
				'reading' => __( 'Reading %1$s, %2$s (%3$s of %4$s)…', 'zorderz' ),
				'done'    => __( 'Done.', 'zorderz' ),
				/* translators: %s: a number of months */
				'failed'  => __( 'Done, but some months could not be read: %s. The sums leave them out.', 'zorderz' ),
				'bad'     => __( 'Choose the first and the last month, at most two years.', 'zorderz' ),
				'nobody'  => __( 'Nobody with a salesperson code has a commission plan yet.', 'zorderz' ),
			],
		] );
		?>
		<h2><?php esc_html_e( 'What would change', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'For each salesperson over the months you choose: the costs and the commission without these rules, and with them. Nothing is saved. Locked months are compared too; they still never change. A sale in question is in both, as it is worked out.', 'zorderz' ); ?></p>
		<p>
			<label><?php esc_html_e( 'From', 'zorderz' ); ?> <input type="month" id="zcc-mr-from" value="<?php echo esc_attr( substr( $last, 0, 4 ) . '-01' ); ?>"></label>
			<label><?php esc_html_e( 'to', 'zorderz' ); ?> <input type="month" id="zcc-mr-to" value="<?php echo esc_attr( $last ); ?>"></label>
			<button type="button" class="button" id="zcc-mr-run"><?php esc_html_e( 'Work it out', 'zorderz' ); ?></button>
			<span id="zcc-mr-status" role="status"></span>
		</p>
		<table class="widefat striped zcc-wide-table" id="zcc-mr-table" style="max-width:900px" hidden>
			<thead><tr><th><?php esc_html_e( 'Salesperson', 'zorderz' ); ?></th><th><?php esc_html_e( 'Invoices', 'zorderz' ); ?></th><th><?php esc_html_e( 'Costs without the rules', 'zorderz' ); ?></th><th><?php esc_html_e( 'With the rules', 'zorderz' ); ?></th><th><?php esc_html_e( 'Commission without the rules', 'zorderz' ); ?></th><th><?php esc_html_e( 'With the rules', 'zorderz' ); ?></th><th><?php esc_html_e( 'Change', 'zorderz' ); ?></th></tr></thead>
			<tbody></tbody>
		</table>
		<?php
	}

	/** A stored rate as the business types one: "8.1", or "8,1" with a decimal comma. */
	private static function shown_rate( $rate ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? ZDZ_Business_Profile::typed_number( $rate ) : (string) $rate;
	}

	/** The same the other way, with a decimal point; '' when it could be read in two ways, which the save then refuses. */
	private static function typed_rate( string $typed ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'read_number' ) ? (string) ZDZ_Business_Profile::read_number( $typed, 4, false ) : $typed;
	}

	/** "a | b | c" lines → rows of trimmed cells. */
	private static function rows( string $text ): array {
		$out = [];
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$cells = array_map( 'trim', explode( '|', $line ) );
			if ( '' !== ( $cells[0] ?? '' ) ) {
				$out[] = $cells;
			}
		}
		return $out;
	}

	public static function save_material(): void {
		if ( ! self::costs_ok() || ! check_admin_referer( 'zcc_save_material' ) ) {
			wp_die( 'Forbidden' );
		}
		$in = [
			'start_date'   => isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['start_date'] ) ) : '',
			'confirm_past' => ! empty( $_POST['confirm_past'] ),
			'areas'        => [],
			'groups'       => [],
			'tax_areas'    => [],
			'families'     => [],
		];
		foreach ( self::rows( isset( $_POST['areas'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['areas'] ) ) : '' ) as $r ) {
			$in['areas'][ $r[0] ] = self::typed_rate( $r[1] ?? '' );
		}
		foreach ( self::rows( isset( $_POST['groups'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['groups'] ) ) : '' ) as $r ) {
			$in['groups'][ $r[0] ] = $r[1] ?? $r[0];
			if ( '' !== ( $r[2] ?? '' ) ) {
				$in['tax_areas'][ $r[0] ] = $r[2];
			}
		}
		foreach ( self::rows( isset( $_POST['families'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['families'] ) ) : '' ) as $r ) {
			$in['families'][ $r[0] ] = $r[1] ?? 'other';
		}
		$res = ZCC_Material_Cost::save( $in, get_current_user_id() );
		self::back( 'material', [ 'zcc_msg' => ! empty( $res['ok'] ) ? __( 'Saved.', 'zorderz' ) : (string) $res['error'] ] );
	}

	public static function ai_action(): void {
		if ( ! self::costs_ok() || ! check_admin_referer( 'zcc_ai' ) ) {
			wp_die( 'Forbidden' );
		}
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( (string) $_POST['do'] ) ) : '';
		$uid = get_current_user_id();
		if ( 'propose' === $do ) {
			$invoices = ZCC_FreshBooks::get_invoices( current_time( 'Y-m-01' ), current_time( 'Y-m-d' ) );
			if ( ! $invoices && '' !== ZCC_FreshBooks::last_error() ) {
				self::back( 'review', [ 'zcc_msg' => __( 'The invoices could not be loaded just now. Try again in a minute.', 'zorderz' ) ] );
			}
			$res = ZCC_Ai::propose( ZCC_Ai::unclear_lines( $invoices ), $uid );
			$msg = ! empty( $res['ok'] ) ? sprintf( /* translators: %d: proposals. */ __( 'Proposals: %d.', 'zorderz' ), count( (array) ( $res['proposals'] ?? [] ) ) )
				: ( 'too_soon' === ( $res['error'] ?? '' ) ? __( 'Asked a few minutes ago; try again later.', 'zorderz' ) : __( 'The Ai did not answer; nothing changed.', 'zorderz' ) );
		} else {
			$res = ZCC_Ai::settle(
				isset( $_POST['key'] ) ? sanitize_key( wp_unslash( (string) $_POST['key'] ) ) : '',
				'confirm' === $do ? 'confirm' : 'reject',
				isset( $_POST['item_id'] ) ? sanitize_key( wp_unslash( (string) $_POST['item_id'] ) ) : '',
				$uid
			);
			$msg = ! empty( $res['ok'] ) ? __( 'Done.', 'zorderz' ) : __( 'Not changed: ', 'zorderz' ) . (string) ( $res['error'] ?? '' );
		}
		self::back( 'review', [ 'zcc_msg' => $msg ] );
	}

	public static function review_dismiss(): void {
		if ( ! self::costs_ok() || ! check_admin_referer( 'zcc_review_dismiss' ) ) {
			wp_die( 'Forbidden' );
		}
		ZCC_Review::dismiss( isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['key'] ) ) : '' );
		self::back( 'review' );
	}

	/** A sale or pieces in question, settled by an administrator on the Review tab; "Take back" undoes it. */
	public static function settle_held(): void {
		if ( ! self::costs_ok() || ! check_admin_referer( 'zcc_settle_held' ) ) {
			wp_die( 'Forbidden' );
		}
		self::back( 'review', [ 'zcc_msg' => self::settled( array_map( static function ( $v ) { return is_string( $v ) ? sanitize_text_field( wp_unslash( $v ) ) : ''; }, array_intersect_key( $_POST, [ 'back' => 1, 'key' => 1, 'asked' => 1, 'say' => 1 ] ) ), get_current_user_id() ) ] );
	}

	/**
	 * @param array $said { back: the key of a decision } or { key: of a review item, asked: what the page showed, say: pay | not }
	 * @return string What to tell the person.
	 */
	public static function settled( array $said, int $by ): string {
		return '' !== ( $said['back'] ?? '' ) ? ZCC_Held::take_back( $said['back'], $by )['message']
			: ZCC_Held::settle( (string) ( $said['key'] ?? '' ), (string) ( $said['say'] ?? '' ), (string) ( $said['asked'] ?? '' ), $by )['message'];
	}

	/** Whose sale an invoice is, said by an administrator on the Review tab; "Take back" undoes it. */
	public static function give_sale(): void {
		if ( ! self::costs_ok() || ! check_admin_referer( 'zcc_give_sale' ) ) {
			wp_die( 'Forbidden' );
		}
		$text = static function ( string $k ): string { return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
		$back = absint( $text( 'take_back' ) );
		self::back( 'review', [ 'zcc_msg' => $back ? ZCC_Held::take_gift_back( $back, get_current_user_id() )['message'] : self::gave( $text( 'key' ), $text( 'code' ), get_current_user_id() ) ] );
	}

	/**
	 * A row of the Review list is said to be somebody's sale.
	 *
	 * @param string $who One of sellers().
	 * @return string What to tell the person.
	 */
	public static function gave( string $key, string $who, int $by ): string {
		$item = ZCC_Review::open()[ $key ] ?? [];
		return ! $item || 'install' === ( $item['role'] ?? '' ) ? __( 'That item is no longer on the list.', 'zorderz' ) : ZCC_Held::give( $item, $who, $by )['message'];
	}

	public static function save_reading(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zcc_save_reading' ) ) {
			wp_die( 'Forbidden' );
		}
		ZCC_Reading::save( isset( $_POST['reading'] ) && is_array( $_POST['reading'] ) ? array_map( static function ( $v ) { return is_string( $v ) ? sanitize_textarea_field( wp_unslash( $v ) ) : ''; }, $_POST['reading'] ) : [] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field unslashed and sanitized in this line
		self::back( 'reading', [ 'zcc_msg' => __( 'Saved.', 'zorderz' ) ] );
	}

	/** The rows of "When the job says more" (ZCC_Job_Rules). They decide counts, pay per piece, and costs, never who may see one. */
	public static function save_job_rules(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zcc_save_job_rules' ) ) {
			wp_die( 'Forbidden' );
		}
		$rows = isset( $_POST['job'] ) && is_array( $_POST['job'] ) ? wp_unslash( $_POST['job'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ZCC_Job_Rules::take() cleans every field
		self::back( 'reading', [ 'zcc_msg' => ZCC_Job_Rules::take( $rows ) ] );
	}

	public static function save_rates(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zcc_save_rates' ) ) {
			wp_die( 'Forbidden' );
		}
		$rows = isset( $_POST['rates'] ) && is_array( $_POST['rates'] ) ? wp_unslash( $_POST['rates'] ) : [];
		if ( class_exists( 'ZDZ_Compensation' ) ) {
			ZDZ_Compensation::save_piece_rates( $rows );
			ZDZ_Compensation::save_settings( [ 'piece_rate_eligibility' => [ 'estimate' => ! empty( $_POST['estimate'] ) ? true : null ] ] );
		}
		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'saved' => 1 ], admin_url( 'options-general.php' ) ) );
		exit;
	}
}
