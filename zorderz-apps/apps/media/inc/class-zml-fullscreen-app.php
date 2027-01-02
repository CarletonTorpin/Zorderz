<?php
/**
 * ZML_Fullscreen_App: the full-screen gallery (bridge_type ajax_html), opened by the dashboard card's "See All"
 * (window.ZMLMedia → Bridge.loadApp('zdz-media-all')).
 *
 * Markup only, no <script>: the theme puts this HTML into #app-body with innerHTML, which runs no scripts. The
 * controller (assets/js/media.js) is on the page already; it watches #app-body and mounts the gallery into #zml-fs
 * however the app was opened.
 *
 * @package ZDZ_Media
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ZML_Fullscreen_App implements \Zorderz\App_Interface {

	public function get_config(): array {
		return [
			'id'          => 'zdz-media-all',
			'nm'          => 'Media',
			'name'        => 'Media Library',
			'icon'        => 'images',
			'cat'         => 'Tools',
			'cc'          => '#CC79A7',
			'desc'        => 'Browse all organization photos & sketches, and your own uploads',
			'description' => 'Browse all organization photos & sketches, and your own uploads',
			'roles'       => [ 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech', 'zdz_general' ],
			'bridge_type' => 'ajax_html',
			'admin_url'   => '',
			// No tile of its own in the grid, the dock or the command palette: Media's tile is the dashboard card's
			// ('zdz-media'), and this view opens from its "See All". It stays a registered app, so /load-app authorizes it.
			'springboard' => false,
			'order'       => 61,
		];
	}

	/**
	 * Markup-only host. The global controller mounts the gallery into #zml-fs.
	 * We render the scope/type controls server-side so the surface looks correct
	 * the instant it appears (before the controller's first paint), and a
	 * loading state inside the grid.
	 */
	public function render_mobile_view( int $user_id ): void {
		// An administrator's Everyone is every photo in the organization, private ones
		// too. zml_list decides it again on every request.
		$is_admin = function_exists( 'zml_current_user_is_admin' ) && zml_current_user_is_admin();
		// An account in Privacy View is never an administrator here, and has nothing to add or select.
		$pv = class_exists( 'ZML_Privacy_View' ) && ZML_Privacy_View::on();
		if ( $pv ) { $is_admin = false; }
		?>
		<div class="zml-fs" id="zml-fs" data-surface="fullscreen">
			<div class="zml-fs-bar">
				<div class="zml-seg" role="tablist" aria-label="Library scope"<?php echo $is_admin && zml_alone() ? ' style="display:none"' : ''; // one person: every photo is theirs, and there is nothing to choose ?>>
					<?php /* Everyone's photos first, for everyone. One tab: every photo for an administrator (private ones too),
					        the team's photos for anyone else. The server decides what each scope may return; the tab is
					        never the gate. */ ?>
					<button class="zml-seg-btn zml-active" data-scope="<?php echo $is_admin ? 'all' : 'team'; ?>" role="tab" aria-selected="true"><?php esc_html_e( 'Everyone', 'zorderz' ); ?></button>
					<button class="zml-seg-btn"            data-scope="mine"   role="tab" aria-selected="false">My&nbsp;Photos</button>
					<button class="zml-seg-btn"            data-scope="shared" role="tab" aria-selected="false">Shared&nbsp;with&nbsp;me</button>
				</div>
				<div class="zml-chips" role="group" aria-label="Filter by type">
					<button class="zml-chip zml-active" data-type="">All</button>
					<button class="zml-chip" data-type="photo">Photos</button>
					<button class="zml-chip" data-type="sketch">Sketches</button>
					<button class="zml-chip" data-type="video"><?php esc_html_e( 'Videos', 'zorderz' ); ?></button>
				</div>
				<?php /* The filter row. media.js fills it (the people with a photo in this list, then one word each: Notes, For
				        me, Today, Week, Here, Private, Tags, Day) and sends the choices with the list request; the server only
				        ever narrows what this person may already see. */ ?>
				<div class="zml-fbar" id="zml-fs-fbar" role="group" aria-label="<?php esc_attr_e( 'Filters', 'zorderz' ); ?>" hidden></div>
				<?php if ( ! $pv ) : ?>
				<button type="button" class="zml-add" data-action="add" aria-label="Add photos">
					<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
					<span>Add&nbsp;Photos</span>
				</button>
				<?php /* Toggles selection mode (tap photos to check them,
				        then bulk-delete via the action bar). The controller wires
				        this via [data-action="select"]; only photos the viewer may
				        delete are selectable (owner-or-admin, server-enforced). */ ?>
				<button type="button" class="zml-select-toggle" data-action="select" aria-pressed="false" aria-label="Select photos">Select</button>
				<?php endif; ?>
			</div>
			<div class="zml-fs-scroll" id="zml-fs-scroll">
				<div class="zml-fs-grid-wrap" id="zml-fs-grid-wrap">
					<?php /* the kit's loader, the same in every app */ ?><div class="zdz-loading" role="status" aria-live="polite"><span class="zdz-loading-dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="zdz-loading-label">Loading…</span></div>
				</div>
				<div class="zml-sentinel" id="zml-fs-sentinel" aria-hidden="true"></div>
			</div>
		</div>
		<?php
	}
}
