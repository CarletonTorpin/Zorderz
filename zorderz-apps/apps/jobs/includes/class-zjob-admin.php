<?php
/**
 * Zorderz Jobs — admin settings screen (Settings → Zorderz Jobs).
 *
 * How this business works its jobs. The rules start as a TEAM's: a dispatcher schedules
 * the work and a distinct second party signs off when it is done.
 *
 * SINGLE-OPERATOR MODE (option zjob_solo_operator) is for one person who runs everything:
 * they schedule their own jobs and close them with a RECORDED single-party attestation.
 * It never touches the floor of a completion: the finish photos, and a solo close
 * recorded as `single_party_attested`, never as `two_party`.
 *
 * The numbers (ZJOB_Rules: how long a finished job waits for its sign-off, how many photos
 * it needs, …), the names Jobs uses in the CRM, the kinds of work, who does what around a
 * Project and "Log a repair" (ZJOB_Admin_People) are here too. Only manage_options users
 * reach this page.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Admin {

	const CAP  = 'manage_options';
	const SLUG = 'zjob-settings';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_save' ) );
	}

	/**
	 * The parts of this page that keep and draw their own settings: each a class with FIELD (the name of its fields in the
	 * form), save( array $in ) and rows().
	 *
	 * @return string[]
	 */
	private static function parts(): array {
		return array_values( array_filter( array( 'ZJOB_Rules', 'ZJOB_Stage_Rules', 'ZJOB_Admin_People' ), 'class_exists' ) );
	}

	/** The headings of the page, top to bottom: the id a link goes to => its words. Those after the form have their own boxes. */
	public static function sections(): array {
		return array(
			'zjob-signing'       => __( 'Scheduling and signing off', 'zorderz' ),
			'zjob-work'          => __( 'Jobs and kinds of work', 'zorderz' ),
			'zjob-crm'           => __( 'Your CRM', 'zorderz' ),
			'zjob-list'          => __( 'The Projects list', 'zorderz' ),
			'zjob-who'           => __( 'Who does what', 'zorderz' ),
			'zjob-homes'         => __( 'Homes and repairs', 'zorderz' ),
			'zjob-reads'         => __( 'What Jobs reads and asks', 'zorderz' ),
			'zjob-project-teams' => __( 'Teams of Projects', 'zorderz' ),
			'zjob-order-forms'   => __( 'Supplier order forms', 'zorderz' ),
			'zjob-order-checks'  => __( 'Check before you confirm', 'zorderz' ),
			'zjob-property-lots' => __( 'Property lots', 'zorderz' ),
			'zjob-practice'      => __( 'A practice job', 'zorderz' ),
		);
	}

	/** A heading between two rows of the form. */
	public static function heading( string $id ): void {
		echo '</table><h2 id="' . esc_attr( $id ) . '">' . esc_html( self::sections()[ $id ] ) . '</h2><table class="form-table" role="presentation">';
	}

	/** Settings → Zorderz Jobs. */
	public function menu(): void {
		add_options_page(
			__( 'Zorderz Jobs', 'zorderz' ),
			__( 'Zorderz Jobs', 'zorderz' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Persist the toggles. An unchecked checkbox is absent from POST, so each is stored
	 * explicitly as 1/0 — the option always reflects the box, never a stale value.
	 */
	public function maybe_save(): void {
		if ( empty( $_POST['zjob_settings_save'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zjob_settings' );

		update_option( 'zjob_solo_operator', ! empty( $_POST['zjob_solo_operator'] ) ? 1 : 0 );
		$rule = isset( $_POST[ ZJOB_Set_Time::OPTION ] ) ? sanitize_key( wp_unslash( $_POST[ ZJOB_Set_Time::OPTION ] ) ) : '';
		if ( isset( ZJOB_Set_Time::choices()[ $rule ] ) ) {
			update_option( ZJOB_Set_Time::OPTION, $rule );
		}
		update_option( ZJOB_Ask_Finished::OPTION, ZJOB_Ask_Finished::clean( array( 'on' => ! empty( $_POST['zjob_ask_finished'] ), 'minutes' => isset( $_POST['zjob_ask_minutes'] ) ? (int) $_POST['zjob_ask_minutes'] : null ) ), false );
		update_option( ZJOB_Privacy_View::MODE_OPTION, ! empty( $_POST['zjob_privacy_view'] ) ? 'on' : 'off' );
		foreach ( self::parts() as $part ) {
			if ( isset( $_POST[ $part::FIELD ] ) && is_array( $_POST[ $part::FIELD ] ) ) {
				$part::save( map_deep( wp_unslash( $_POST[ $part::FIELD ] ), 'sanitize_textarea_field' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by map_deep() in this line, then part by part in the class's own save().
			}
		}

		if ( class_exists( 'Zdz_Inference_Dates' ) && isset( $_POST[ ZJOB_Paperwork::FIELD ] ) && is_array( $_POST[ ZJOB_Paperwork::FIELD ] ) ) {
			ZJOB_Paperwork::save( map_deep( wp_unslash( $_POST[ ZJOB_Paperwork::FIELD ] ), 'sanitize_text_field' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by map_deep() in this line, then part by part in Zdz_Inference_Dates::clean().
		}

		add_settings_error( 'zjob', 'saved', __( 'Settings saved.', 'zorderz' ), 'updated' );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ) );
		}
		$solo = (bool) get_option( 'zjob_solo_operator', false );
		$rule = ZJOB_Set_Time::rule();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Zorderz Jobs: Settings', 'zorderz' ); ?></h1>

			<p style="max-width:740px">
				<?php esc_html_e( 'The rules start as a team\'s: a time somebody else set is asked about, not changed, and a second person signs off when the work is done. If ONE person runs everything, turn on single-operator mode so those two-person rules do not block you. Teams leave it off.', 'zorderz' ); ?>
			</p>

			<div style="margin:12px 0;padding:10px 14px;border-radius:8px;background:<?php echo $solo ? '#ecfdf5' : '#f8fafc'; ?>;border:1px solid <?php echo $solo ? '#a7f3d0' : '#e2e8f0'; ?>;max-width:740px">
				<strong><?php esc_html_e( 'Status:', 'zorderz' ); ?></strong>
				<?php
				if ( $solo ) {
					esc_html_e( 'Single-operator mode is ON: you can schedule and close your own jobs (with a recorded single-party attestation).', 'zorderz' );
				} else {
					esc_html_e( 'Single-operator mode is OFF (default): "Who sets the time" below holds, and a distinct second party closes out.', 'zorderz' );
				}
				?>
			</div>

			<p style="max-width:1000px">
				<?php
				$links = array();
				foreach ( self::sections() as $id => $label ) {
					$links[] = '<a href="#' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a>';
				}
				echo implode( ' &middot; ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each link is escaped where it is made.
				?>
			</p>

			<form method="post">
				<?php wp_nonce_field( 'zjob_settings' ); ?>
				<h2 id="zjob-signing"><?php echo esc_html( self::sections()['zjob-signing'] ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Single-operator mode', 'zorderz' ); ?></th>
						<td>
							<label>
								<input name="zjob_solo_operator" type="checkbox" value="1" <?php checked( $solo ); ?>>
								<?php esc_html_e( 'Single-operator mode (one person runs everything: allow self-scheduling and self-attested completion)', 'zorderz' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Off by default. When on, you can give a job to yourself, the person a job is assigned to may set its time, and may close their own job with a written single-party attestation when no second person is available to sign off. Completion still requires the finish photos set below, and a solo close is recorded as single_party_attested, never as a two-party sign-off.', 'zorderz' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Who sets the time', 'zorderz' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Who sets the time', 'zorderz' ); ?></legend>
								<?php foreach ( ZJOB_Set_Time::choices() as $value => $says ) : ?>
									<label style="display:block;margin-bottom:6px">
										<input name="<?php echo esc_attr( ZJOB_Set_Time::OPTION ); ?>" type="radio" value="<?php echo esc_attr( $value ); ?>" <?php checked( $rule, $value ); ?> <?php disabled( $solo ); ?>>
										<?php echo esc_html( $says ); ?>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<p class="description">
								<?php if ( $solo ) : ?>
									<?php esc_html_e( 'In single-operator mode nobody is asked.', 'zorderz' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'For the time of a job, and of a visit in the Schedule. Whoever is in charge always sets it: whoever made the job or its project, whoever hands out jobs, the crew lead, and administrators. Finishing a job is not changed by it: the photos and the second person\'s sign-off still apply.', 'zorderz' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<?php
					foreach ( self::parts() as $part ) {
						$part::rows();
					}
					self::heading( 'zjob-reads' );
					if ( class_exists( 'Zdz_Inference_Dates' ) ) {
						ZJOB_Paperwork::settings_rows();
					}
					?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Ask whether the work is finished', 'zorderz' ); ?></th>
						<td>
							<?php $ask = ZJOB_Ask_Finished::settings(); ?>
							<label>
								<input name="zjob_ask_finished" type="checkbox" value="1" <?php checked( $ask['on'] ); ?>>
								<?php esc_html_e( 'After Done in the camera at a customer\'s house, ask once whether the job is finished', 'zorderz' ); ?>
							</label>
							<p>
								<label><?php esc_html_e( 'Only when their photos at that house go back this many minutes:', 'zorderz' ); ?>
									<input name="zjob_ask_minutes" type="number" min="<?php echo (int) ZJOB_Ask_Finished::LIMITS[0]; ?>" max="<?php echo (int) ZJOB_Ask_Finished::LIMITS[1]; ?>" value="<?php echo (int) $ask['minutes']; ?>" class="small-text">
								</label>
							</p>
							<p class="description">
								<?php esc_html_e( 'Off by default. It asks only when one open job at the house where the last photo was taken is theirs, and shows nothing whenever there is a doubt. One tap marks their part complete with the photos they took there; somebody still signs the job off. How often it is shown stands under Tools → "Finished?" question.', 'zorderz' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Jobs in Privacy View', 'zorderz' ); ?></th>
						<td>
							<label>
								<input name="zjob_privacy_view" type="checkbox" value="1" <?php checked( ZJOB_Privacy_View::open() ); ?>>
								<?php esc_html_e( 'Open the Jobs tile to an account in Privacy View', 'zorderz' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Off by default. When on, such an account has My next with the steps of its own test records and nothing else, and the Marketing side of Projects with its own test logs. It never sees a job, a team member or a step of anybody else.', 'zorderz' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<p><button type="submit" name="zjob_settings_save" value="1" class="button button-primary"><?php esc_html_e( 'Save settings', 'zorderz' ); ?></button></p>
			</form>
			<?php do_action( 'zjob_settings_after' ); ?>
		</div>
		<?php
	}
}
