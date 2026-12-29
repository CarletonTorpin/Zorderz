<?php
/**
 * ZJOB_Projects_App — the Projects hub as a dashboard app (app id `projects`).
 *
 * Everyone's place to see the work that is theirs: Mine first (what they made, are on, or were confirmed for), then
 * everything the Projects scope lets them see; each card with its install chip; an opened Project with where it stands,
 * its next step, its jobs, its people, its estimates' notes and its material orders. A link of the form
 * /?zprj=<project id>[&at=next|orders] opens a Project straight away, and /?zprj=desk the materials desk. Where an app logs marketing, a switch at the top
 * shows that side instead (ZJOB_Marketing). Never on the shared device.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Projects_App implements \Zorderz\Widget_App_Interface {

	const APP_ID = 'projects';

	public function get_config(): array {
		return array(
			'id'          => self::APP_ID,
			'nm'          => __( 'Projects', 'zorderz' ),
			'icon'        => 'folder-kanban',
			'cat'         => 'Field',
			'cc'          => '#009E73',
			'desc'        => __( 'Every project you are part of: where it stands, when the work is booked, who is on it, and its material orders.', 'zorderz' ),
			'roles'       => (array) apply_filters( 'zjob_projects_roles', array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' ) ),
			'bridge_type' => 'inline_widget',
			'admin_url'   => '',
		);
	}

	public function render_mobile_view( int $user_id ): void {
		echo '<div class="zjob-fullscreen" data-app-id="projects">' . $this->body_html( $user_id ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped below.
	}

	public function render_dashboard_widget( int $user_id ): ?string {
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $user_id ) ) {
			return null;
		}
		return $this->body_html( $user_id );
	}

	private function body_html( int $user_id ): string {
		$desk = class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::desk_ok( $user_id )
			&& ! ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() );
		wp_enqueue_style( 'zjob-projects', ZJOB_URL . 'assets/css/projects.css', array(), zjob_asset_ver( 'assets/css/projects.css' ) );
		wp_enqueue_style( 'zjob-project-orders', ZJOB_URL . 'assets/css/project-orders.css', array( 'zjob-projects' ), zjob_asset_ver( 'assets/css/project-orders.css' ) );
		wp_enqueue_script( 'zjob-order-paper', ZJOB_URL . 'assets/js/order-paper.js', array(), zjob_asset_ver( 'assets/js/order-paper.js' ), true );
		wp_enqueue_script( 'zjob-project-orders', ZJOB_URL . 'assets/js/project-orders.js', array( 'zjob-order-paper' ), zjob_asset_ver( 'assets/js/project-orders.js' ), true );
		ZJOB_Media::assets();
		// What draws on the hub is on the page before the hub starts.
		wp_enqueue_script( 'zjob-project-next', ZJOB_URL . 'assets/js/project-next.js', array(), zjob_asset_ver( 'assets/js/project-next.js' ), true );
		$deps      = array( 'zjob-project-orders', 'zjob-photos', 'zjob-project-next' );
		if ( ZJOB_Project_PV_Test::may_mark( $user_id ) || ZJOB_Privacy_View::on() ) {
			wp_enqueue_script( 'zjob-project-test', ZJOB_URL . 'assets/js/project-test.js', array(), zjob_asset_ver( 'assets/js/project-test.js' ), true );
			$deps[] = 'zjob-project-test';
		}
		$marketing = ZJOB_Marketing::switch_on( $user_id );
		if ( $marketing ) {
			wp_enqueue_script( 'zjob-marketing', ZJOB_URL . 'assets/js/marketing.js', array( 'zjob-photos' ), zjob_asset_ver( 'assets/js/marketing.js' ), true );
			wp_localize_script( 'zjob-marketing', 'zjobMarketing', ZJOB_Marketing::page( $user_id ) );
			$deps[] = 'zjob-marketing';
		}
		$deps = array_merge( $deps, ZJOB_Project_Parts::scripts() );
		wp_enqueue_script( 'zjob-projects', ZJOB_URL . 'assets/js/projects.js', $deps, zjob_asset_ver( 'assets/js/projects.js' ), true );
		wp_localize_script( 'zjob-projects', 'zjobProjects', array(
			'ajaxurl'     => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( ZJOB_NONCE ),
			'readOnly'    => class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on(),
			'canRepair'   => class_exists( 'ZJOB_Repair_Log' ) && ZJOB_Repair_Log::can( $user_id ),
			'pdfLib'      => ZJOB_URL . 'assets/vendor/pdf-lib.min.js?ver=1.17.1',
			'via'         => array(
				'counter' => __( 'at the counter', 'zorderz' ),
				'phone'   => __( 'by phone', 'zorderz' ),
				'email'   => __( 'by email', 'zorderz' ),
				'form'    => __( 'on the order form', 'zorderz' ),
			),
			'words'       => (array) apply_filters( 'zjob_projects_words', array() ) + array(
				'headJobs'      => __( 'Jobs', 'zorderz' ),
				'noJobs'        => __( 'No jobs you can open yet.', 'zorderz' ),
				'headPeople'    => __( 'People', 'zorderz' ),
				'noPeople'      => __( 'Nobody confirmed yet.', 'zorderz' ),
				'headHome'      => __( 'This home\'s other estimates', 'zorderz' ),
				'headBilling'   => __( 'Billing', 'zorderz' ),
				'noInvoices'    => __( 'No invoices on file yet.', 'zorderz' ),
				'notScheduled'  => __( 'not scheduled', 'zorderz' ),
				'jobOpen'       => __( 'open', 'zorderz' ),
				'jobGoing'      => __( 'in progress', 'zorderz' ),
				'jobWaits'      => __( 'waiting to be signed off', 'zorderz' ),
				'jobClosed'     => __( 'closed', 'zorderz' ),
				'jobOff'        => __( 'cancelled', 'zorderz' ),
				'orderMore'     => __( 'Order something for this job', 'zorderz' ),
				'saidTitle'     => __( 'From the estimate', 'zorderz' ),
				'estimate'      => __( 'Estimate', 'zorderz' ),
				'estimateNotes' => __( 'Estimate notes', 'zorderz' ),
				'saidWords'     => __( 'What the salesperson wrote or said', 'zorderz' ),
				'moreEstimates' => __( 'This project has more estimates. Their notes are on the estimates themselves.', 'zorderz' ),
				'noAmounts'     => __( 'Amounts are left out here.', 'zorderz' ),
				'followUp'      => __( 'Follow up', 'zorderz' ),
				'followNone'    => __( 'No estimate here has to be followed up now.', 'zorderz' ),
				'allKinds'      => __( 'All kinds', 'zorderz' ),
				'allStages'     => __( 'All stages', 'zorderz' ),
				'pickedNone'    => __( 'Nothing of this kind here.', 'zorderz' ),
				'showMore'      => __( 'Show more', 'zorderz' ),
				'showOlder'     => __( 'Show older', 'zorderz' ),
				'dayUnknown'    => __( 'Day not known', 'zorderz' ),
				'openJob'       => __( 'Open the job', 'zorderz' ),
				/* translators: %s: a kind of job */
				'openJobNamed'  => __( 'Open the job: %s', 'zorderz' ),
				'showTests'     => __( 'Show tests', 'zorderz' ),
				'moreFailed'    => __( 'Could not load more. Try again.', 'zorderz' ),
				/* translators: %d: how many projects a search found */
				'found'         => __( 'Found: %d', 'zorderz' ),
				'foundNone'     => __( 'No project matches that.', 'zorderz' ),
				'looking'       => __( 'Looking in every project.', 'zorderz' ),
				'foundHere'     => __( 'The search could not be reached. These are the matches on this page.', 'zorderz' ),
				'nextStep'      => __( 'Next step', 'zorderz' ),
				'noStep'        => __( 'Nothing is waiting for you here.', 'zorderz' ),
				'move'          => __( 'Move', 'zorderz' ),
				'thisQuote'     => __( 'this project\'s estimate', 'zorderz' ),
				'reload'        => __( 'Reload the app and try again.', 'zorderz' ),
				'test'          => __( 'Test', 'zorderz' ),
				'cancel'        => __( 'Cancel', 'zorderz' ),
				'testOn'        => __( 'Mark as a test', 'zorderz' ),
				'testOff'       => __( 'No longer a test', 'zorderz' ),
				'testFor'       => __( 'For', 'zorderz' ),
				'testOnAsk'     => __( 'Everybody goes on seeing this project. The Privacy View account can open it, write notes, book a visit, make a receipt and see its photos as they are. Mark only a project with nothing real on it.', 'zorderz' ) . ( class_exists( 'ZPREP_Test_Jobs' ) ? ' ' . __( 'In Prep, its jobs are then shown to that account and its administrator only.', 'zorderz' ) : '' ),
				'testOffAsk'    => __( 'Take the mark off? The account can then no longer write here, and sees its photos as gray squares again.', 'zorderz' ),
			),
		) );
		ob_start();
		?>
		<div class="zprj" id="zjob-projects">
			<?php if ( $marketing ) : ?>
			<div class="zprj-side" role="group" aria-label="<?php esc_attr_e( 'Customers or marketing', 'zorderz' ); ?>">
				<button type="button" class="zprj-side-b is-active" data-side="customers" aria-pressed="true"><?php esc_html_e( 'Customers', 'zorderz' ); ?></button>
				<button type="button" class="zprj-side-b" data-side="marketing" aria-pressed="false"><?php esc_html_e( 'Marketing', 'zorderz' ); ?></button>
			</div>
			<?php endif; ?>
			<div class="zprj-bar" role="group" aria-label="<?php esc_attr_e( 'Which projects', 'zorderz' ); ?>">
				<button type="button" class="zprj-tab is-active" data-view="mine"><?php esc_html_e( 'Mine', 'zorderz' ); ?></button>
				<button type="button" class="zprj-tab" data-view="all"><?php esc_html_e( 'All I can see', 'zorderz' ); ?></button>
				<?php do_action( 'zjob_projects_tabs', $user_id ); // more views of the list, each a button.zprj-tab with its data-view ?>
				<button type="button" class="zprj-tab zprj-follow-only" aria-pressed="false" hidden></button>
				<input type="search" class="zprj-search" placeholder="<?php esc_attr_e( 'Name, address, code or number', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Search projects', 'zorderz' ); ?>" />
				<select class="zprj-only zprj-kind-only" aria-label="<?php esc_attr_e( 'Kind of work', 'zorderz' ); ?>" hidden></select>
				<select class="zprj-only zprj-stage-only" aria-label="<?php esc_attr_e( 'Where the projects stand', 'zorderz' ); ?>" hidden></select>
				<?php if ( $desk ) : ?>
					<?php $badge = ZJOB_Materials_Desk::badge( $user_id ); ?>
				<button type="button" class="zprj-tab zprj-tool" data-view="desk"><?php esc_html_e( 'Materials desk', 'zorderz' ); ?> <span class="zprj-desk-n" title="<?php echo esc_attr( $badge['says'] ); ?>"<?php echo $badge['n'] ? '' : ' hidden'; ?>><?php echo $badge['n'] ? (int) $badge['n'] : ''; ?></span></button>
				<?php endif; ?>
			</div>
			<div class="zprj-list" aria-live="polite"><div class="zprj-empty"><?php esc_html_e( 'Loading', 'zorderz' ); ?>&hellip;</div></div>
			<div class="zprj-detail" hidden></div>
			<div class="zprj-desk" hidden></div>
			<?php if ( $marketing ) : ?>
			<div class="zprj-mkt" aria-live="polite" hidden></div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
