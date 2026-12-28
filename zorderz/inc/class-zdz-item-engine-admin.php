<?php
/**
 * Zorderz — Item Engine admin screen
 *
 * One screen under the Zorderz menu where a business defines its catalog:
 * Items (product/service), their user-named subtypes, aliases, and the reusable
 * Pricing Schemes. It also shows which Items are counted across the
 * apps.
 *
 * The catalog is empty until an administrator adds Items by hand, loads the sample
 * set (with a typed confirmation), or approves a proposal item by item, or an
 * Identity Pack fills it.
 *
 * @package Zorderz
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zdz-item-form.php'; // stored lists and maps <-> the rows of the two forms below

class ZDZ_Item_Engine_Admin {

	const PARENT = 'zdz-core-settings';
	const SLUG   = 'zdz-item-engine';

	/** A part the form keeps as text is offered for changing up to this length; a longer one (a price book) is only named. */
	const TEXT_MAX = 20000;

	/** Notices to render on the next page load of this request. */
	private static $notices = [];

	/** What somebody typed in a form that could not be saved: [ 'item' or 'scheme' => the posted form ]. Shown again. */
	private static $draft = [];

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'add_pages' ] );
		add_action( 'admin_init', [ __CLASS__, 'handle_post' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	/** The rows' "Add" and "Remove", and which numbers a pricing method uses. Without the script every box is there. */
	public static function enqueue( $hook = '' ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		$rel = '/assets/js/zdz-item-form.js';
		wp_enqueue_script( 'zdz-item-form', get_template_directory_uri() . $rel, [], (string) @filemtime( get_template_directory() . $rel ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file gives no version
	}

	public static function add_pages() {
		add_submenu_page(
			self::PARENT,
			__( 'Item Engine', 'zorderz' ),
			__( 'Item Engine', 'zorderz' ),
			'manage_options',
			self::SLUG,
			[ __CLASS__, 'render' ]
		);
	}

	// ───────────────────────────────────────────────────────── POST

	public static function handle_post() {
		if ( ! isset( $_POST['zdz_ie_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change the catalog.', 'zorderz' ) );
		}
		$action = sanitize_key( wp_unslash( $_POST['zdz_ie_action'] ) );
		check_admin_referer( 'zdz_ie_' . $action );

		switch ( $action ) {
			case 'save_item':
				self::save_item();
				break;
			case 'delete_item':
				$id = isset( $_POST['item_id'] ) ? ZDZ_Item_Engine::slug( wp_unslash( $_POST['item_id'] ) ) : '';
				self::notice( ZDZ_Item_Engine::delete_item( $id ) ? __( 'Item deleted.', 'zorderz' ) : __( 'Item not found.', 'zorderz' ), 'success' );
				break;
			case 'save_scheme':
				self::save_scheme();
				break;
			case 'delete_scheme':
				$id = isset( $_POST['scheme_id'] ) ? ZDZ_Item_Engine::slug( wp_unslash( $_POST['scheme_id'] ) ) : '';
				self::notice( ZDZ_Item_Engine::delete_scheme( $id ) ? __( 'Pricing scheme deleted.', 'zorderz' ) : __( 'Scheme not found.', 'zorderz' ), 'success' );
				break;
			case 'clone_scheme':
				self::clone_scheme();
				break;
			case 'save_subtype':
				self::save_subtype();
				break;
			case 'delete_subtype':
				$slug = isset( $_POST['subtype'] ) ? ZDZ_Item_Engine::slug( wp_unslash( $_POST['subtype'] ) ) : '';
				self::notice( ZDZ_Item_Engine::delete_subtype( $slug ) ? __( 'Subtype deleted.', 'zorderz' ) : __( 'Subtype not found.', 'zorderz' ), 'success' );
				break;
			case 'apply_sample':
				self::apply_sample();
				break;
			case 'clear_catalog':
				self::clear_catalog();
				break;
		}

		// Re-render on this same screen (PRG would drop our notices without a store). A form that could not be saved is opened
		// again, on the entry it was for, with what was typed.
		$to  = [ 'page' => self::SLUG, 'zdz_ie_done' => $action ];
		$at  = '';
		foreach ( self::$draft as $form => $in ) {
			$at = '#' . $form . '-form';
			if ( ! empty( $in['editing'] ) ) {
				$to[ 'edit_' . $form ] = ZDZ_Item_Engine::slug( $in['editing'] );
			}
			set_transient( 'zdz_ie_draft_' . get_current_user_id(), self::$draft, 10 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( add_query_arg( $to, admin_url( 'admin.php' ) ) . $at );
		exit;
	}

	/**
	 * May this form be written over what is stored? Refuses a form of which a part is missing, a new entry with an id that is
	 * taken, and a form that was opened before somebody else changed the entry.
	 *
	 * @param array      $in   The posted form (editing: the id it was opened on; seen: the mark of what it was opened on;
	 *                         whole: the last box of the form).
	 * @param array|null $old  What is stored under the id now.
	 * @param string     $id   The id it would be saved under.
	 * @param string[]   $why  Sentences for the person.
	 */
	private static function may_write( array &$in, ?array $old, string $id, array &$why ): void {
		$editing = ! empty( $in['editing'] );
		if ( empty( $in['whole'] ) ) {
			$why[] = __( 'Only a part of the form arrived, so nothing was saved. This server takes too few boxes at a time (max_input_vars in PHP): ask your host to raise it.', 'zorderz' );
		} elseif ( $old && ! $editing ) {
			/* translators: %s: an id */
			$why[] = sprintf( __( 'There is already one with the id %s. Open that one to change it, or give this one another id.', 'zorderz' ), $id );
		} elseif ( $old && ( $in['seen'] ?? '' ) !== ZDZ_Item_Form::stamp( $old ) ) {
			$why[]      = __( 'Somebody changed it while you had it open, so nothing was saved. What you typed is below: look at it once more, and save again to put it in place of what is there now.', 'zorderz' );
			$in['seen'] = ZDZ_Item_Form::stamp( $old );
		} elseif ( ! $old && $editing ) {
			$why[]         = __( 'It was deleted while you had it open. What you typed is below: save it again to add it anew.', 'zorderz' );
			$in['editing'] = '';
		}
	}

	/** Say how a save went. What could not be saved is kept for the form. */
	private static function saved( string $form, array $in, array $why, string $ok ): void {
		if ( ! $why ) {
			self::notice( $ok, 'success' );
			return;
		}
		self::$draft = [ $form => $in ];
		self::notice( __( 'Not saved.', 'zorderz' ) . ' ' . implode( ' ', array_map( 'esc_html', array_unique( $why ) ) ), 'error' );
	}

	/** An item's own word for one of it. */
	public static function unit_of( string $id ): string {
		$it = ZDZ_Item_Engine::get( $id );
		return $it ? (string) $it['unit_noun_singular'] : '';
	}

	private static function save_item() {
		$in  = isset( $_POST['item'] ) && is_array( $_POST['item'] ) ? wp_unslash( $_POST['item'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce and manage_options are checked in handle_post(); each box is cleaned in ZDZ_Item_Form and in ZDZ_Item_Engine::save_item().
		$id  = ZDZ_Item_Engine::slug( $in['id'] ?? '' ) ?: ZDZ_Item_Engine::slug( $in['display_name'] ?? '' );
		$old = '' !== $id ? ZDZ_Item_Engine::get( $id ) : null;
		$why = [];
		self::may_write( $in, $old, $id, $why );
		$attrs = is_array( $in['fact'] ?? null ) ? $in['fact'] : [];
		$refs  = is_array( $in['ref'] ?? null ) ? $in['ref'] : [];
		$item  = [
			'id'                 => $in['id'] ?? '',
			'type'               => in_array( $in['type'] ?? '', ZDZ_Item_Engine::TYPES, true ) ? $in['type'] : 'product',
			'subtype'            => $in['subtype'] ?? '',
			'subtype_label'      => $in['subtype_label'] ?? '',
			'subtype_scope'      => in_array( $in['subtype_scope'] ?? '', ZDZ_Item_Engine::SCOPES, true ) ? $in['subtype_scope'] : 'global',
			'display_name'       => $in['display_name'] ?? '',
			'aliases'            => ZDZ_Item_Form::close_aliases( (string) ( $in['aliases'] ?? '' ), $old['aliases'] ?? [] ),
			'negative_aliases'   => ZDZ_Item_Form::close_aliases( (string) ( $in['negative_aliases'] ?? '' ), $old['negative_aliases'] ?? [] ),
			'sellable'           => $in['sellable'] ?? 'standalone',
			'unit_noun_singular' => $in['unit_noun_singular'] ?? '',
			'unit_noun_plural'   => $in['unit_noun_plural'] ?? '',
			'parent_item_id'     => $in['parent_item_id'] ?? '',
			'pricing_scheme_id'  => $in['pricing_scheme_id'] ?? '',
			'match_priority'     => (int) ( $in['match_priority'] ?? 50 ),
			'countable'          => ! empty( $in['countable'] ),
			'active'             => ! empty( $in['active'] ),
			'attributes'         => ZDZ_Item_Form::close_facts( $attrs, $old['attributes'] ?? [], $why ),
			'consumes'           => ZDZ_Item_Form::close_made( $in['made'] ?? null, (array) ( $in['made_drop'] ?? [] ), $old['consumes'] ?? [], $id, [ __CLASS__, 'unit_of' ], $why ),
			'external_refs'      => ZDZ_Item_Form::close_map( $refs, $old['external_refs'] ?? [], [], $why ),
			'rules'              => array_merge( self::lines_to_list( $in['rules'] ?? '' ), array_values( array_filter( $old['rules'] ?? [], 'is_array' ) ) ),
			'sort_order'         => (int) ( $old['sort_order'] ?? 0 ), // no box for it: it stays
		];
		if ( ! $why ) {
			$r = ZDZ_Item_Engine::save_item( $item );
			if ( is_wp_error( $r ) ) {
				$why[] = $r->get_error_message();
			}
		}
		self::saved( 'item', $in, $why, __( 'Item saved.', 'zorderz' ) );
	}

	private static function save_scheme() {
		$in  = isset( $_POST['scheme'] ) && is_array( $_POST['scheme'] ) ? wp_unslash( $_POST['scheme'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce and manage_options are checked in handle_post(); each box is cleaned in ZDZ_Item_Form and in ZDZ_Item_Engine::save_scheme().
		$id  = ZDZ_Item_Engine::slug( $in['id'] ?? '' ) ?: ZDZ_Item_Engine::slug( $in['name'] ?? '' );
		$old = '' !== $id ? ZDZ_Item_Engine::pricing_scheme( $id ) : null;
		$why = [];
		self::may_write( $in, $old, $id, $why );
		$scheme = [
			'id'          => $in['id'] ?? '',
			'name'        => $in['name'] ?? '',
			'method'      => $in['method'] ?? 'flat',
			'scope'       => $in['scope'] ?? 'global',
			'currency'    => $in['currency'] ?? ( $old['currency'] ?? '' ), // no box for these two: they stay
			'cloned_from' => $old['cloned_from'] ?? '',
			'expression'  => $in['expression'] ?? '',
			'params'      => ZDZ_Item_Form::close_price( is_array( $in['price'] ?? null ) ? $in['price'] : [], $old['params'] ?? [], $why ),
		];
		if ( ! $why ) {
			$r = ZDZ_Item_Engine::save_scheme( $scheme );
			if ( is_wp_error( $r ) ) {
				$why[] = $r->get_error_message();
			}
		}
		self::saved( 'scheme', $in, $why, __( 'Pricing scheme saved.', 'zorderz' ) );
	}

	private static function clone_scheme() {
		$src  = isset( $_POST['scheme_id'] ) ? ZDZ_Item_Engine::slug( wp_unslash( $_POST['scheme_id'] ) ) : '';
		$name = isset( $_POST['new_name'] ) ? sanitize_text_field( wp_unslash( $_POST['new_name'] ) ) : '';
		$nid  = isset( $_POST['new_id'] ) ? sanitize_text_field( wp_unslash( $_POST['new_id'] ) ) : '';
		$r    = ZDZ_Item_Engine::clone_scheme( $src, $nid, $name );
		self::notice(
			is_wp_error( $r ) ? $r->get_error_message() : sprintf( /* translators: %s: new scheme id. */ __( 'Cloned to %s.', 'zorderz' ), $r ),
			is_wp_error( $r ) ? 'error' : 'success'
		);
	}

	private static function save_subtype() {
		$in = isset( $_POST['subtype'] ) && is_array( $_POST['subtype'] ) ? wp_unslash( $_POST['subtype'] ) : [];
		$r  = ZDZ_Item_Engine::ensure_subtype(
			$in['slug'] ?? '',
			$in['label'] ?? '',
			in_array( $in['scope'] ?? '', ZDZ_Item_Engine::SCOPES, true ) ? $in['scope'] : 'global',
			in_array( $in['type'] ?? '', ZDZ_Item_Engine::TYPES, true ) ? $in['type'] : 'product',
			(int) ( $in['match_priority'] ?? 50 )
		);
		self::notice(
			is_wp_error( $r ) ? $r->get_error_message() : __( 'Subtype saved.', 'zorderz' ),
			is_wp_error( $r ) ? 'error' : 'success'
		);
	}

	private static function apply_sample() {
		$typed = isset( $_POST['confirm'] ) ? trim( (string) wp_unslash( $_POST['confirm'] ) ) : '';
		if ( 0 !== strcasecmp( $typed, 'SAMPLE' ) ) {
			self::notice(
				sprintf( /* translators: %s: confirmation word. */ __( 'Nothing was applied. Type %s to load the sample set.', 'zorderz' ), '<code>SAMPLE</code>' ),
				'warning'
			);
			return;
		}
		$r = ZDZ_Item_Engine::apply_sample_pack( true );
		if ( is_wp_error( $r ) ) {
			self::notice( $r->get_error_message(), 'error' );
			return;
		}
		self::notice(
			sprintf(
				/* translators: 1: items, 2: schemes, 3: subtypes. */
				__( 'Sample set loaded: %1$d items, %2$d pricing schemes, %3$d subtypes. This is fictional demo data: clear it before going live.', 'zorderz' ),
				$r['items'],
				$r['schemes'],
				$r['subtypes']
			),
			'success'
		);
	}

	private static function clear_catalog() {
		$typed = isset( $_POST['confirm'] ) ? trim( (string) wp_unslash( $_POST['confirm'] ) ) : '';
		if ( 0 !== strcasecmp( $typed, 'CLEAR' ) ) {
			self::notice(
				sprintf( /* translators: %s: confirmation word. */ __( 'Nothing was cleared. Type %s to empty the catalog.', 'zorderz' ), '<code>CLEAR</code>' ),
				'warning'
			);
			return;
		}
		$items = 0;
		foreach ( array_keys( ZDZ_Item_Engine::all( [ 'active' => true ] ) + ZDZ_Item_Engine::all( [ 'active' => false ] ) ) as $id ) {
			if ( ZDZ_Item_Engine::delete_item( $id ) ) {
				$items++;
			}
		}
		$schemes = 0;
		foreach ( array_keys( ZDZ_Item_Engine::pricing_schemes() ) as $sid ) {
			if ( ZDZ_Item_Engine::delete_scheme( $sid ) ) {
				$schemes++;
			}
		}
		$subs = 0;
		foreach ( ZDZ_Item_Engine::subtypes() as $s ) {
			if ( ZDZ_Item_Engine::delete_subtype( $s['slug'] ) ) {
				$subs++;
			}
		}
		self::notice(
			sprintf(
				/* translators: 1: items, 2: schemes, 3: subtypes. */
				__( 'Catalog cleared: %1$d items, %2$d schemes, %3$d subtypes removed.', 'zorderz' ),
				$items,
				$schemes,
				$subs
			),
			'success'
		);
	}

	// ───────────────────────────────────────────────────────── render

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::absorb_redirect_notice();
		$empty = ZDZ_Item_Engine::is_empty();
		?>
		<style>
			.zie-row{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 8px;max-width:60em}
			.zie-row input[type=text]{flex:1 1 9em;min-width:0}.zie-row input[type=text].small-text{flex:0 1 8.5em;width:8.5em}.zie-row select{flex:1 1 9em;max-width:100%}
			.zie-row [hidden],.zie-rows>[hidden]{display:none}.zie-kept{margin-top:8px}.zie-kept summary{cursor:pointer}
			.form-table td.zie-boxes>label{display:block;margin:10px 0 2px}.form-table td.zie-boxes>label:first-child{margin-top:0}
			@media (max-width:782px){.zie-page table.widefat{display:block;overflow-x:auto}} /* a list wider than a phone scrolls in its own frame, not the page with it */
		</style>
		<div class="wrap zie-page">
			<h1><?php esc_html_e( 'Item Engine', 'zorderz' ); ?></h1>
			<p style="max-width:52em">
				<?php esc_html_e( 'Everything this business sells is an Item: a product (tangible) or a service (intangible). Underneath, you name your own subtypes. Prices are reusable Pricing Schemes. What every app counts comes from this catalog.', 'zorderz' ); ?>
			</p>
			<?php self::render_notices(); ?>

			<?php if ( $empty ) : ?>
				<div class="notice notice-info inline"><p>
					<?php esc_html_e( 'The catalog is empty. Add Items below, load the sample set to try the screens, or connect a system that proposes a catalog you approve item by item.', 'zorderz' ); ?>
				</p></div>
			<?php endif; ?>

			<?php
			self::render_counts_status();
			self::render_subtypes();
			self::render_schemes();
			self::render_items();
			self::render_discovery();
			self::render_sample_and_danger();
			?>
		</div>
		<?php
	}

	private static function render_counts_status() {
		$cats  = ZDZ_Item_Engine::count_categories();
		?>
		<h2><?php esc_html_e( 'What is counted', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:52em">
			<?php
			printf(
				/* translators: %s: shape token. */
				esc_html__( 'Any Item marked "counted" can be counted, grouped, and named by every app, in the Item\'s own words for one and for many (contract %s). With no counted Items, each app uses its own general words.', 'zorderz' ),
				'<code>' . esc_html( ZDZ_Item_Engine::COUNTS_SHAPE ) . '</code>'
			);
			?>
		</p>
		<table class="widefat striped" style="max-width:60em">
			<thead><tr>
				<th><?php esc_html_e( 'Count category (kind)', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Type', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Subtype', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Unit noun', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Parent', 'zorderz' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $cats ) : ?>
				<tr><td colspan="5"><em><?php esc_html_e( 'No count categories yet. Mark an Item as "counted" to add one.', 'zorderz' ); ?></em></td></tr>
			<?php else : ?>
				<?php foreach ( $cats as $id => $meta ) : ?>
					<tr>
						<td><code><?php echo esc_html( $id ); ?></code><br><?php echo esc_html( $meta['display_name'] ); ?></td>
						<td><?php echo esc_html( $meta['type'] ); ?></td>
						<td><?php echo esc_html( $meta['subtype'] ?: '–' ); ?></td>
						<td><?php echo esc_html( trim( $meta['unit_noun_singular'] . ' / ' . $meta['unit_noun_plural'], ' /' ) ?: '–' ); ?></td>
						<td><?php echo esc_html( $meta['parent_item_id'] ?: '–' ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_subtypes() {
		$subs = ZDZ_Item_Engine::subtypes();
		?>
		<hr>
		<h2><?php esc_html_e( 'Subtypes', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:52em"><?php esc_html_e( 'Your own labels under the two fixed types. A "global" subtype is offered when you create future Items; a "one-off" is used once and not offered again. Subtypes are ordinary taxonomy terms.', 'zorderz' ); ?></p>
		<table class="widefat striped" style="max-width:60em">
			<thead><tr>
				<th><?php esc_html_e( 'Subtype', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Type', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Scope', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Priority', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Items', 'zorderz' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $subs ) : ?>
				<tr><td colspan="6"><em><?php esc_html_e( 'No subtypes yet.', 'zorderz' ); ?></em></td></tr>
			<?php else : ?>
				<?php foreach ( $subs as $s ) : ?>
					<tr>
						<td><code><?php echo esc_html( $s['slug'] ); ?></code>: <?php echo esc_html( $s['label'] ); ?></td>
						<td><?php echo esc_html( $s['type'] ); ?></td>
						<td><?php echo esc_html( $s['scope'] ); ?></td>
						<td><?php echo esc_html( (string) $s['match_priority'] ); ?></td>
						<td><?php echo esc_html( (string) $s['count'] ); ?></td>
						<td>
							<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this subtype?', 'zorderz' ) ); ?>');" style="display:inline">
								<?php wp_nonce_field( 'zdz_ie_delete_subtype' ); ?>
								<input type="hidden" name="zdz_ie_action" value="delete_subtype">
								<input type="hidden" name="subtype" value="<?php echo esc_attr( $s['slug'] ); ?>">
								<button class="button-link delete"><?php esc_html_e( 'Delete', 'zorderz' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<h3><?php esc_html_e( 'Add / update a subtype', 'zorderz' ); ?></h3>
		<form method="post">
			<?php wp_nonce_field( 'zdz_ie_save_subtype' ); ?>
			<input type="hidden" name="zdz_ie_action" value="save_subtype">
			<table class="form-table" role="presentation"><tbody>
				<tr><th><?php esc_html_e( 'Name / slug', 'zorderz' ); ?></th><td><input type="text" name="subtype[slug]" class="regular-text" required></td></tr>
				<tr><th><?php esc_html_e( 'Label', 'zorderz' ); ?></th><td><input type="text" name="subtype[label]" class="regular-text" placeholder="<?php esc_attr_e( 'defaults from the name', 'zorderz' ); ?>"></td></tr>
				<tr><th><?php esc_html_e( 'Type', 'zorderz' ); ?></th><td><?php self::type_select( 'subtype[type]', 'product' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Scope', 'zorderz' ); ?></th><td><?php self::scope_select( 'subtype[scope]', 'global' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Match priority', 'zorderz' ); ?></th><td><input type="number" name="subtype[match_priority]" value="50" class="small-text"> <span class="description"><?php esc_html_e( 'higher wins on ambiguous text', 'zorderz' ); ?></span></td></tr>
			</tbody></table>
			<?php submit_button( __( 'Save subtype', 'zorderz' ), 'secondary' ); ?>
		</form>
		<?php
	}

	private static function render_schemes() {
		$schemes = ZDZ_Item_Engine::pricing_schemes();
		$edit    = self::edit_target( 'edit_scheme' );
		$current = $edit ? ZDZ_Item_Engine::pricing_scheme( $edit ) : null;
		$in      = self::$draft['scheme'] ?? null;
		$form    = $in ? $in + [ 'id' => '', 'name' => '', 'method' => 'flat', 'expression' => '', 'scope' => 'global', 'seen' => '' ] : ( $current ? $current + [ 'seen' => ZDZ_Item_Form::stamp( $current ) ] : [ 'seen' => '' ] );
		$price   = ZDZ_Item_Form::open_price( $current['params'] ?? [] );
		$typed   = is_array( $in['price'] ?? null ) ? $in['price'] : [];
		$forms   = [   // which methods use which number; the others stay out of the way until a method needs them
			'amount'     => 'flat',
			'rate'       => 'per_unit per_hour per_area per_visit',
			'min_charge' => 'per_area',
			'min'        => 'flat per_unit per_hour per_area per_visit tiered formula',
			'max'        => 'flat per_unit per_hour per_area per_visit tiered formula',
			'area_basis' => 'per_area',
			'axis'       => 'tiered',
		];
		$hint    = [
			'rate'       => __( 'for one unit, one hour, one square of area, or one visit', 'zorderz' ),
			'min_charge' => __( 'a small area is charged at least this', 'zorderz' ),
			'min'        => __( 'a price that comes out lower is raised to this', 'zorderz' ),
			'max'        => __( 'for your information; it does not hold a price down', 'zorderz' ),
			'area_basis' => __( 'such as sq_ft or sq_m; shown beside the price', 'zorderz' ),
			'axis'       => __( 'qty (how many) unless you say otherwise; also hours or area', 'zorderz' ),
		];
		?>
		<hr>
		<h2><?php esc_html_e( 'Pricing schemes', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:52em"><?php esc_html_e( 'How you price things: reusable and cloneable. Build one rate, clone it, adjust. Methods: flat, per unit, per hour, per area, per visit, tiered, formula (e.g. cost x markup), and quote-only.', 'zorderz' ); ?></p>
		<table class="widefat striped" style="max-width:70em">
			<thead><tr>
				<th><?php esc_html_e( 'Scheme', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Method', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Numbers', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Scope', 'zorderz' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $schemes ) : ?>
				<tr><td colspan="5"><em><?php esc_html_e( 'No pricing schemes yet.', 'zorderz' ); ?></em></td></tr>
			<?php else : ?>
				<?php foreach ( $schemes as $s ) : ?>
					<tr>
						<td><code><?php echo esc_html( $s['id'] ); ?></code><br><?php echo esc_html( $s['name'] ); ?><?php echo $s['cloned_from'] ? '<br><span class="description">' . esc_html( sprintf( /* translators: %s: source id */ __( 'cloned from %s', 'zorderz' ), $s['cloned_from'] ) ) . '</span>' : ''; ?></td>
						<td><?php echo esc_html( self::method_names()[ $s['method'] ] ?? $s['method'] ); ?></td>
						<td>
							<?php if ( 'formula' === $s['method'] && '' !== $s['expression'] ) : ?>
								<code><?php echo esc_html( $s['expression'] ); ?></code><br>
							<?php endif; ?>
							<?php echo esc_html( 'grid' === $s['method'] ? sprintf( /* translators: %d: number of variants */ __( '%d variants (see Price Book)', 'zorderz' ), count( (array) ( $s['params']['variants'] ?? [] ) ) ) : ZDZ_Item_Form::said( $s['params'] ) ); ?>
						</td>
						<td><?php echo esc_html( $s['scope'] ); ?></td>
						<td>
							<a class="button-link" href="<?php echo esc_url( add_query_arg( [ 'page' => self::SLUG, 'edit_scheme' => $s['id'] ] ) ); ?>#scheme-form"><?php esc_html_e( 'Edit', 'zorderz' ); ?></a>
							<form method="post" style="display:inline">
								<?php wp_nonce_field( 'zdz_ie_clone_scheme' ); ?>
								<input type="hidden" name="zdz_ie_action" value="clone_scheme">
								<input type="hidden" name="scheme_id" value="<?php echo esc_attr( $s['id'] ); ?>">
								<button class="button-link"><?php esc_html_e( 'Clone', 'zorderz' ); ?></button>
							</form>
							<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this scheme?', 'zorderz' ) ); ?>');" style="display:inline">
								<?php wp_nonce_field( 'zdz_ie_delete_scheme' ); ?>
								<input type="hidden" name="zdz_ie_action" value="delete_scheme">
								<input type="hidden" name="scheme_id" value="<?php echo esc_attr( $s['id'] ); ?>">
								<button class="button-link delete"><?php esc_html_e( 'Delete', 'zorderz' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>

		<h3 id="scheme-form"><?php echo $current ? esc_html__( 'Edit pricing scheme', 'zorderz' ) : esc_html__( 'Add a pricing scheme', 'zorderz' ); ?></h3>
		<form method="post">
			<?php wp_nonce_field( 'zdz_ie_save_scheme' ); ?>
			<input type="hidden" name="zdz_ie_action" value="save_scheme">
			<input type="hidden" name="scheme[editing]" value="<?php echo esc_attr( $current['id'] ?? '' ); ?>">
			<input type="hidden" name="scheme[seen]" value="<?php echo esc_attr( $form['seen'] ); ?>">
			<table class="form-table" role="presentation"><tbody>
				<tr><th><?php esc_html_e( 'Id', 'zorderz' ); ?></th><td><input type="text" name="scheme[id]" class="regular-text" value="<?php echo esc_attr( $form['id'] ?? '' ); ?>" <?php echo $current ? 'readonly' : ''; ?> placeholder="<?php esc_attr_e( 'defaults from the name', 'zorderz' ); ?>"></td></tr>
				<tr><th><?php esc_html_e( 'Name', 'zorderz' ); ?></th><td><input type="text" name="scheme[name]" class="regular-text" value="<?php echo esc_attr( $form['name'] ?? '' ); ?>"></td></tr>
				<tr><th><label for="zie-method"><?php esc_html_e( 'Method', 'zorderz' ); ?></label></th><td>
					<select name="scheme[method]" id="zie-method">
						<?php foreach ( self::method_names() as $m => $label ) : ?>
							<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $form['method'] ?? 'flat', $m ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td></tr>
				<tr data-zie-for="formula"><th><?php esc_html_e( 'Formula', 'zorderz' ); ?></th><td><input type="text" name="scheme[expression]" class="large-text code" value="<?php echo esc_attr( $form['expression'] ?? '' ); ?>" placeholder="cost * markup">
					<p class="description"><?php esc_html_e( 'It may use qty, hours, cost, and every number you name under "Other numbers".', 'zorderz' ); ?></p></td></tr>
				<?php foreach ( $price['boxes'] as $name => $v ) : ?>
					<tr data-zie-for="<?php echo esc_attr( $forms[ $name ] ); ?>"><th><label for="zie-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( ZDZ_Item_Form::name_of( $name ) ); ?></label></th>
						<td><?php self::box( 'scheme[price][box][' . $name . ']', 'zie-' . $name, self::typed_box( $typed, $name, $v ), ZDZ_Item_Form::PRICE_BOXES[ $name ][0], $hint[ $name ] ?? '' ); ?></td></tr>
				<?php endforeach; ?>
				<?php if ( null !== $price['steps'] ) : ?>
				<tr data-zie-for="tiered"><th><?php esc_html_e( 'Steps', 'zorderz' ); ?></th><td>
					<?php self::step_rows( is_array( $typed['step'] ?? null ) ? array_values( $typed['step'] ) : $price['steps'] ); ?>
					<p class="description"><?php esc_html_e( '"Up to" empty: the price of everything above. The steps are put in order when you save.', 'zorderz' ); ?></p>
				</td></tr>
				<?php endif; ?>
				<tr><th><?php esc_html_e( 'Other numbers', 'zorderz' ); ?></th><td>
					<?php self::map_rows( 'scheme[price]', is_array( $typed['row'] ?? null ) ? array_values( $typed['row'] ) : $price['rows'], 'number', 'markup' ); ?>
					<?php self::kept( 'scheme[price][kept]', $price['kept'], $typed['kept'] ?? null ); ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Scope', 'zorderz' ); ?></th><td>
					<select name="scheme[scope]">
						<option value="global" <?php selected( $form['scope'] ?? 'global', 'global' ); ?>><?php esc_html_e( 'global (reusable)', 'zorderz' ); ?></option>
						<option value="item" <?php selected( $form['scope'] ?? '', 'item' ); ?>><?php esc_html_e( 'item-specific', 'zorderz' ); ?></option>
					</select>
				</td></tr>
			</tbody></table>
			<input type="hidden" name="scheme[whole]" value="1">
			<?php submit_button( $current ? __( 'Update scheme', 'zorderz' ) : __( 'Add scheme', 'zorderz' ), 'secondary' ); ?>
		</form>
		<?php
	}

	private static function render_items() {
		$items = ZDZ_Item_Engine::all( [ 'active' => true ] ) + ZDZ_Item_Engine::all( [ 'active' => false ] );
		$edit  = self::edit_target( 'edit_item' );
		$old   = $edit ? ZDZ_Item_Engine::get( $edit ) : null;
		$in    = self::$draft['item'] ?? null;
		$cur   = self::item_for_form( $old, $in );
		$facts = ZDZ_Item_Form::open_facts( $old['attributes'] ?? [] );
		$made  = ZDZ_Item_Form::open_made( $old['consumes'] ?? [] );
		$refs  = ZDZ_Item_Form::open_map( $old['external_refs'] ?? [] );
		$fact  = is_array( $in['fact'] ?? null ) ? $in['fact'] : [];
		$ref   = is_array( $in['ref'] ?? null ) ? $in['ref'] : [];
		$hint  = [
			'stock.reorder_point' => __( 'Stock lists it as something to order from here on', 'zorderz' ),
			'stock.par'           => __( 'an order fills the shelf up to this', 'zorderz' ),
			'unit_cost'           => __( 'what you pay for one; shown to the owner and administrators', 'zorderz' ),
		];
		?>
		<hr>
		<h2><?php esc_html_e( 'Items', 'zorderz' ); ?></h2>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Item', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Type', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Subtype', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Aliases', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Counted', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'Pricing', 'zorderz' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $items ) : ?>
				<tr><td colspan="7"><em><?php esc_html_e( 'No items yet.', 'zorderz' ); ?></em></td></tr>
			<?php else : ?>
				<?php foreach ( $items as $it ) : ?>
					<tr<?php echo $it['active'] ? '' : ' style="opacity:.55"'; ?>>
						<td><code><?php echo esc_html( $it['id'] ); ?></code><br><?php echo esc_html( $it['display_name'] ); ?><?php echo $it['active'] ? '' : ' <em>(' . esc_html__( 'inactive', 'zorderz' ) . ')</em>'; ?></td>
						<td><?php echo esc_html( $it['type'] ); ?></td>
						<td><?php echo esc_html( $it['subtype'] ?: '–' ); ?></td>
						<td><span class="description"><?php echo esc_html( implode( ', ', array_map( fn( $a ) => is_array( $a ) ? ( $a['value'] ?? '' ) : $a, array_slice( $it['aliases'], 0, 6 ) ) ) ); ?></span></td>
						<td><?php echo $it['countable'] ? '✓' : '–'; ?></td>
						<td><?php echo esc_html( $it['pricing_scheme_id'] ?: '–' ); ?></td>
						<td>
							<a class="button-link" href="<?php echo esc_url( add_query_arg( [ 'page' => self::SLUG, 'edit_item' => $it['id'] ] ) ); ?>#item-form"><?php esc_html_e( 'Edit', 'zorderz' ); ?></a>
							<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this item?', 'zorderz' ) ); ?>');" style="display:inline">
								<?php wp_nonce_field( 'zdz_ie_delete_item' ); ?>
								<input type="hidden" name="zdz_ie_action" value="delete_item">
								<input type="hidden" name="item_id" value="<?php echo esc_attr( $it['id'] ); ?>">
								<button class="button-link delete"><?php esc_html_e( 'Delete', 'zorderz' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>

		<h3 id="item-form"><?php echo $old ? esc_html__( 'Edit item', 'zorderz' ) : esc_html__( 'Add an item', 'zorderz' ); ?></h3>
		<form method="post">
			<?php wp_nonce_field( 'zdz_ie_save_item' ); ?>
			<input type="hidden" name="zdz_ie_action" value="save_item">
			<input type="hidden" name="item[editing]" value="<?php echo esc_attr( $old['id'] ?? '' ); ?>">
			<input type="hidden" name="item[seen]" value="<?php echo esc_attr( $cur['seen'] ); ?>">
			<table class="form-table" role="presentation"><tbody>
				<tr><th><?php esc_html_e( 'Id', 'zorderz' ); ?></th><td><input type="text" name="item[id]" class="regular-text" value="<?php echo esc_attr( $cur['id'] ?? '' ); ?>" <?php echo $old ? 'readonly' : ''; ?> placeholder="<?php esc_attr_e( 'defaults from the name', 'zorderz' ); ?>"></td></tr>
				<tr><th><?php esc_html_e( 'Display name', 'zorderz' ); ?></th><td><input type="text" name="item[display_name]" class="regular-text" value="<?php echo esc_attr( $cur['display_name'] ?? '' ); ?>" required></td></tr>
				<tr><th><?php esc_html_e( 'Type', 'zorderz' ); ?></th><td><?php self::type_select( 'item[type]', $cur['type'] ?? 'product' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Subtype', 'zorderz' ); ?></th><td>
					<input list="zdz-subtype-list" type="text" name="item[subtype]" class="regular-text" value="<?php echo esc_attr( $cur['subtype'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'your own label; new ones are created', 'zorderz' ); ?>">
					<datalist id="zdz-subtype-list"><?php foreach ( ZDZ_Item_Engine::subtypes() as $s ) : ?><option value="<?php echo esc_attr( $s['slug'] ); ?>"><?php echo esc_html( $s['label'] ); ?></option><?php endforeach; ?></datalist>
					<span class="description"><?php esc_html_e( 'scope for a new subtype:', 'zorderz' ); ?></span> <?php self::scope_select( 'item[subtype_scope]', $cur['subtype_scope'] ?? 'global' ); ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Aliases', 'zorderz' ); ?></th><td>
					<textarea name="item[aliases]" rows="3" class="large-text code" placeholder="<?php esc_attr_e( 'one per line: every way it shows up in speech, invoices, notes', 'zorderz' ); ?>"><?php echo esc_textarea( self::aliases_to_text( $cur['aliases'] ?? [] ) ); ?></textarea>
				</td></tr>
				<tr><th><?php esc_html_e( 'Negative aliases', 'zorderz' ); ?></th><td>
					<textarea name="item[negative_aliases]" rows="2" class="large-text code" placeholder="<?php esc_attr_e( 'one per line: tokens whose presence PREVENTS a match', 'zorderz' ); ?>"><?php echo esc_textarea( self::aliases_to_text( $cur['negative_aliases'] ?? [] ) ); ?></textarea>
				</td></tr>
				<tr><th><?php esc_html_e( 'Sellable', 'zorderz' ); ?></th><td>
					<select name="item[sellable]">
						<?php foreach ( ZDZ_Item_Engine::SELLABLE as $s ) : ?>
							<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $cur['sellable'] ?? 'standalone', $s ); ?>><?php echo esc_html( $s ); ?></option>
						<?php endforeach; ?>
					</select>
				</td></tr>
				<tr><th><?php esc_html_e( 'Unit nouns', 'zorderz' ); ?></th><td>
					<input type="text" name="item[unit_noun_singular]" value="<?php echo esc_attr( $cur['unit_noun_singular'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'singular', 'zorderz' ); ?>" class="small-text">
					<input type="text" name="item[unit_noun_plural]" value="<?php echo esc_attr( $cur['unit_noun_plural'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'plural', 'zorderz' ); ?>" class="small-text">
					<span class="description"><?php esc_html_e( 'used when a count is written out, and by Stock for how many are there', 'zorderz' ); ?></span>
				</td></tr>
				<tr><th><?php esc_html_e( 'Stock', 'zorderz' ); ?></th><td class="zie-boxes">
					<?php foreach ( $facts['boxes'] as $name => $v ) : ?>
						<label for="zie-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( ZDZ_Item_Form::name_of( $name ) ); ?></label>
						<?php self::box( 'item[fact][box][' . $name . ']', 'zie-' . $name, self::typed_box( $fact, $name, $v ), ZDZ_Item_Form::ITEM_BOXES[ $name ][0], $hint[ $name ] ?? '' ); ?>
					<?php endforeach; ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'What it is made of', 'zorderz' ); ?></th><td>
					<p class="description"><?php esc_html_e( 'What one of it takes off the shelf when it is sold. Something you sell as it stands on the shelf is made of one of itself. Leave it empty for what is not in Stock.', 'zorderz' ); ?></p>
					<?php self::made_rows( is_array( $in['made'] ?? null ) ? array_values( $in['made'] ) : $made['rows'], $old['id'] ?? '' ); ?>
					<?php foreach ( $made['kept'] as $i => $c ) : ?>
						<p class="zie-kept"><?php esc_html_e( 'Kept as it is, because a row cannot show it:', 'zorderz' ); ?> <code><?php echo esc_html( mb_substr( (string) wp_json_encode( $c ), 0, 300 ) ); ?></code>
							<label><input type="checkbox" name="item[made_drop][]" value="<?php echo esc_attr( (string) $i ); ?>" <?php checked( in_array( (string) $i, array_map( 'strval', array_filter( (array) ( $in['made_drop'] ?? [] ), 'is_scalar' ) ), true ) ); ?>> <?php esc_html_e( 'Take it out', 'zorderz' ); ?></label></p>
					<?php endforeach; ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Counted', 'zorderz' ); ?></th><td><label><input type="checkbox" name="item[countable]" value="1" <?php checked( $cur['countable'] ?? false ); ?>> <?php esc_html_e( 'Include this item as a cross-app count category', 'zorderz' ); ?></label></td></tr>
				<tr><th><?php esc_html_e( 'Parent item', 'zorderz' ); ?></th><td><input type="text" name="item[parent_item_id]" class="regular-text" value="<?php echo esc_attr( $cur['parent_item_id'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'for a job line whose count comes from child lines', 'zorderz' ); ?>"></td></tr>
				<tr><th><?php esc_html_e( 'Pricing scheme', 'zorderz' ); ?></th><td>
					<select name="item[pricing_scheme_id]">
						<option value=""><?php esc_html_e( '(none)', 'zorderz' ); ?></option>
						<?php foreach ( ZDZ_Item_Engine::pricing_schemes() as $s ) : ?>
							<option value="<?php echo esc_attr( $s['id'] ); ?>" <?php selected( $cur['pricing_scheme_id'] ?? '', $s['id'] ); ?>><?php echo esc_html( $s['name'] . ' (' . $s['method'] . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
				</td></tr>
				<tr><th><?php esc_html_e( 'Match priority', 'zorderz' ); ?></th><td><input type="number" name="item[match_priority]" value="<?php echo esc_attr( (string) ( $cur['match_priority'] ?? 50 ) ); ?>" class="small-text"></td></tr>
				<tr><th><?php esc_html_e( 'Other facts', 'zorderz' ); ?></th><td>
					<p class="description"><?php esc_html_e( 'A name and a value for anything else the apps read or you want to keep, such as brand.', 'zorderz' ); ?></p>
					<?php self::map_rows( 'item[fact]', is_array( $fact['row'] ?? null ) ? array_values( $fact['row'] ) : $facts['rows'], 'text', 'brand' ); ?>
					<?php self::kept( 'item[fact][kept]', $facts['kept'], $fact['kept'] ?? null ); ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Its ids in other systems', 'zorderz' ); ?></th><td>
					<p class="description"><?php esc_html_e( 'The name of the system, and what the item is called there.', 'zorderz' ); ?></p>
					<?php self::map_rows( 'item[ref]', is_array( $ref['row'] ?? null ) ? array_values( $ref['row'] ) : $refs['rows'], 'text', 'billing' ); ?>
					<?php self::kept( 'item[ref][kept]', $refs['kept'], $ref['kept'] ?? null ); ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Rules', 'zorderz' ); ?></th><td><textarea name="item[rules]" rows="2" class="large-text code" placeholder="<?php esc_attr_e( 'one rule attach-point per line', 'zorderz' ); ?>"><?php echo esc_textarea( implode( "\n", array_filter( (array) ( $cur['rules'] ?? [] ), 'is_scalar' ) ) ); ?></textarea></td></tr>
				<tr><th><?php esc_html_e( 'Active', 'zorderz' ); ?></th><td><label><input type="checkbox" name="item[active]" value="1" <?php checked( $cur['active'] ?? true ); ?>> <?php esc_html_e( 'Active', 'zorderz' ); ?></label></td></tr>
			</tbody></table>
			<input type="hidden" name="item[whole]" value="1">
			<?php submit_button( $old ? __( 'Update item', 'zorderz' ) : __( 'Add item', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	private static function render_discovery() {
		$disc = ZDZ_Item_Engine::discover();
		?>
		<hr>
		<h2><?php esc_html_e( 'Discovery', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:52em"><?php esc_html_e( 'When a system is connected, Zorderz can read how your catalog is already set up and propose Items and prices, named from your own data, with the reasoning shown. Nothing is applied without your yes, item by item.', 'zorderz' ); ?></p>
		<?php if ( empty( $disc['sources'] ) && empty( $disc['items'] ) ) : ?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'No connected sources are proposing a catalog right now. Connect a CRM, invoicing, or a price list to enable discovery.', 'zorderz' ); ?></p></div>
		<?php else : ?>
			<p><?php echo esc_html( sprintf( /* translators: 1: item count, 2: scheme count. */ __( '%1$d proposed items, %2$d proposed schemes. Review and approve each below.', 'zorderz' ), count( $disc['items'] ), count( $disc['schemes'] ) ) ); ?></p>
		<?php endif; ?>
		<?php
	}

	private static function render_sample_and_danger() {
		?>
		<hr>
		<h2><?php esc_html_e( 'Sample set', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:52em"><?php esc_html_e( 'Made-up items that use both types, the subtype scopes, counted items, and every pricing method. Clear them before you go live.', 'zorderz' ); ?></p>
		<form method="post">
			<?php wp_nonce_field( 'zdz_ie_apply_sample' ); ?>
			<input type="hidden" name="zdz_ie_action" value="apply_sample">
			<p>
				<label><?php esc_html_e( 'Type SAMPLE to confirm:', 'zorderz' ); ?> <input type="text" name="confirm" class="small-text" autocomplete="off"></label>
				<?php submit_button( __( 'Load sample set', 'zorderz' ), 'secondary', 'submit', false ); ?>
			</p>
		</form>

		<h2 style="margin-top:2em"><?php esc_html_e( 'Empty the catalog', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:52em"><?php esc_html_e( 'Remove every item, scheme, and subtype.', 'zorderz' ); ?></p>
		<form method="post">
			<?php wp_nonce_field( 'zdz_ie_clear_catalog' ); ?>
			<input type="hidden" name="zdz_ie_action" value="clear_catalog">
			<p>
				<label><?php esc_html_e( 'Type CLEAR to confirm:', 'zorderz' ); ?> <input type="text" name="confirm" class="small-text" autocomplete="off"></label>
				<?php submit_button( __( 'Empty the catalog', 'zorderz' ), 'delete', 'submit', false ); ?>
			</p>
		</form>
		<?php
	}

	// ───────────────────────────────────────────────────────── helpers

	private static function type_select( $name, $current ) {
		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( ZDZ_Item_Engine::TYPES as $t ) {
			echo '<option value="' . esc_attr( $t ) . '" ' . selected( $current, $t, false ) . '>' . esc_html( $t ) . '</option>';
		}
		echo '</select>';
	}

	private static function scope_select( $name, $current ) {
		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( ZDZ_Item_Engine::SCOPES as $s ) {
			echo '<option value="' . esc_attr( $s ) . '" ' . selected( $current, $s, false ) . '>' . esc_html( $s ) . '</option>';
		}
		echo '</select>';
	}

	private static function edit_target( $key ) {
		return isset( $_GET[ $key ] ) ? ZDZ_Item_Engine::slug( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	private static function aliases_to_text( $aliases ) {
		$lines = [];
		foreach ( (array) $aliases as $a ) {
			$lines[] = is_array( $a ) ? (string) ( $a['value'] ?? '' ) : (string) $a;
		}
		return implode( "\n", array_filter( $lines ) );
	}

	private static function lines_to_list( $raw ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $raw ) ), fn( $v ) => '' !== $v ) );
	}

	// ───────────────────────────────────────────────────────── the rows of the two forms

	/** The pricing methods by their names. */
	private static function method_names(): array {
		$names = [
			'flat'       => __( 'One price', 'zorderz' ),
			'per_unit'   => __( 'For each unit', 'zorderz' ),
			'per_hour'   => __( 'For each hour', 'zorderz' ),
			'per_area'   => __( 'By area', 'zorderz' ),
			'per_visit'  => __( 'For each visit', 'zorderz' ),
			'tiered'     => __( 'In steps', 'zorderz' ),
			'formula'    => __( 'By a formula', 'zorderz' ),
			'quote_only' => __( 'Quoted by hand', 'zorderz' ),
			'grid'       => __( 'A price for each variant (Price Book)', 'zorderz' ),
		];
		$out   = [];
		foreach ( ZDZ_Item_Engine::PRICING_METHODS as $m ) {
			$out[ $m ] = $names[ $m ] ?? $m;
		}
		return $out;
	}

	/** An item as the form shows it: what is stored, or what somebody typed and could not save. */
	private static function item_for_form( ?array $old, ?array $in ): array {
		if ( ! $in ) {
			return $old ? $old + [ 'seen' => ZDZ_Item_Form::stamp( $old ) ] : [ 'seen' => '' ];
		}
		$out = [];
		foreach ( [ 'id', 'display_name', 'type', 'subtype', 'subtype_scope', 'sellable', 'unit_noun_singular', 'unit_noun_plural', 'parent_item_id', 'pricing_scheme_id', 'match_priority', 'seen' ] as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? (string) $in[ $k ] : '';
		}
		foreach ( [ 'aliases', 'negative_aliases', 'rules' ] as $k ) {
			$out[ $k ] = self::lines_to_list( is_scalar( $in[ $k ] ?? null ) ? $in[ $k ] : '' );
		}
		$out['countable'] = ! empty( $in['countable'] );
		$out['active']    = ! empty( $in['active'] );
		return $out;
	}

	/** What stands in a box: what was typed and not saved, else what is stored. */
	private static function typed_box( array $typed, string $name, string $stored ): string {
		return isset( $typed['box'][ $name ] ) && is_scalar( $typed['box'][ $name ] ) ? (string) $typed['box'][ $name ] : $stored;
	}

	/** One box with a line that says what it is for. */
	private static function box( string $name, string $id, string $value, string $kind, string $hint ): void {
		printf(
			'<input type="text" name="%s" id="%s" value="%s" class="%s"%s>%s',
			esc_attr( $name ),
			esc_attr( $id ),
			esc_attr( $value ),
			'number' === $kind ? 'small-text' : 'regular-text',
			'number' === $kind ? ' inputmode="decimal"' : '',
			'' !== $hint ? ' <span class="description">' . esc_html( $hint ) . '</span>' : ''
		);
	}

	/** One text of a row, or '' for whatever is no text. */
	private static function cell( array $row, string $key ): string {
		return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? (string) $row[ $key ] : '';
	}

	/** A list of rows: each stored one, an empty one to fill in, and the button for more. $draw prints the boxes of one row. */
	private static function rows( string $name, array $rows, callable $draw, string $add ): void {
		$rows   = array_values( array_filter( $rows, static function ( $r ) {   // one that comes back empty is not shown again
			return is_array( $r ) && '' !== implode( '', array_filter( array_diff_key( $r, [ 'was' => 1, 'kind' => 1 ] ), 'is_scalar' ) );
		} ) );
		$rows[] = [];
		echo '<div class="zie-rows" data-zie-next="' . esc_attr( (string) count( $rows ) ) . '">';
		foreach ( $rows as $i => $row ) {
			$at = $name . '[' . $i . ']';
			echo '<div class="zie-row"><input type="hidden" name="' . esc_attr( $at . '[was]' ) . '" value="' . esc_attr( self::cell( $row, 'was' ) ) . '">';
			$draw( $at, $row );
			echo '<button type="button" class="button-link delete" data-zie-remove hidden aria-label="' . esc_attr__( 'Take this row out', 'zorderz' ) . '">' . esc_html__( 'Remove', 'zorderz' ) . '</button></div>';
		}
		echo '<button type="button" class="button" data-zie-add hidden>' . esc_html( $add ) . '</button></div>';
	}

	/** Rows of a name and a value. $kind is what a new value usually is, $example a name to show in the empty row. */
	private static function map_rows( string $name, array $rows, string $kind, string $example ): void {
		$kinds = [
			'text'   => __( 'Words', 'zorderz' ),
			'number' => __( 'A number', 'zorderz' ),
			'yesno'  => __( 'Yes or no', 'zorderz' ),
			'list'   => __( 'Several, with commas', 'zorderz' ),
		];
		self::rows( $name . '[row]', $rows, static function ( $at, $row ) use ( $kinds, $kind, $example ) {
			printf(
				'<input type="text" name="%s" value="%s" placeholder="%s" aria-label="%s"> <input type="text" name="%s" value="%s" placeholder="%s" aria-label="%s"> ',
				esc_attr( $at . '[name]' ),
				esc_attr( self::cell( $row, 'name' ) ),
				esc_attr( $example ),
				esc_attr__( 'Name', 'zorderz' ),
				esc_attr( $at . '[value]' ),
				esc_attr( self::cell( $row, 'value' ) ),
				esc_attr__( 'Value', 'zorderz' ),
				esc_attr__( 'Value', 'zorderz' )
			);
			echo '<select name="' . esc_attr( $at . '[kind]' ) . '" aria-label="' . esc_attr__( 'What kind of value it is', 'zorderz' ) . '">';
			foreach ( $kinds as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '" ' . selected( self::cell( $row, 'kind' ) ?: $kind, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select> ';
		}, __( 'Add another', 'zorderz' ) );
	}

	/** Rows of what an item is made of: which item, how many, and in what unit. */
	private static function made_rows( array $rows, string $own_id ): void {
		$items = [];
		foreach ( ZDZ_Item_Engine::all( [ 'type' => 'product' ] ) as $id => $it ) {
			if ( (string) $id !== $own_id ) {
				$items[ (string) $id ] = (string) ( $it['display_name'] ?: $id );
			}
		}
		natcasesort( $items );
		self::rows( 'item[made]', $rows, static function ( $at, $row ) use ( $items, $own_id ) {
			$now = self::cell( $row, 'item_id' );
			$now = '' !== $own_id && $now === $own_id ? ZDZ_Item_Form::ITSELF : $now;
			echo '<select name="' . esc_attr( $at . '[item_id]' ) . '" aria-label="' . esc_attr__( 'Which item', 'zorderz' ) . '"><option value="">' . esc_html__( 'Pick an item', 'zorderz' ) . '</option>';
			echo '<option value="' . esc_attr( ZDZ_Item_Form::ITSELF ) . '" ' . selected( $now, ZDZ_Item_Form::ITSELF, false ) . '>' . esc_html__( 'This item itself', 'zorderz' ) . '</option>';
			if ( '' !== $now && ZDZ_Item_Form::ITSELF !== $now && ! isset( $items[ $now ] ) ) {
				/* translators: %s: an item's id */
				echo '<option value="' . esc_attr( $now ) . '" selected>' . esc_html( sprintf( __( '%s (not among the products in use)', 'zorderz' ), $now ) ) . '</option>';
			}
			foreach ( $items as $id => $label ) {
				echo '<option value="' . esc_attr( (string) $id ) . '" ' . selected( $now, (string) $id, false ) . '>' . esc_html( $label ) . '</option>';
			}
			printf(
				'</select> <input type="text" inputmode="decimal" class="small-text" name="%s" value="%s" placeholder="%s" aria-label="%s"> <input type="text" name="%s" value="%s" placeholder="%s" aria-label="%s"> ',
				esc_attr( $at . '[qty]' ),
				esc_attr( self::cell( $row, 'qty' ) ),
				esc_attr__( 'How many', 'zorderz' ),
				esc_attr__( 'How many of it go into one', 'zorderz' ),
				esc_attr( $at . '[uom]' ),
				esc_attr( self::cell( $row, 'uom' ) ),
				esc_attr__( 'Unit (the item’s own when empty)', 'zorderz' ),
				esc_attr__( 'Unit', 'zorderz' )
			);
		}, __( 'Add another item', 'zorderz' ) );
	}

	/** Rows of a price in steps. */
	private static function step_rows( array $rows ): void {
		self::rows( 'scheme[price][step]', $rows, static function ( $at, $row ) {
			printf(
				'<input type="text" inputmode="decimal" class="small-text" name="%s" value="%s" placeholder="%s" aria-label="%s"> <input type="text" inputmode="decimal" class="small-text" name="%s" value="%s" placeholder="%s" aria-label="%s"> ',
				esc_attr( $at . '[up_to]' ),
				esc_attr( self::cell( $row, 'up_to' ) ),
				esc_attr__( 'Up to', 'zorderz' ),
				esc_attr__( 'Up to', 'zorderz' ),
				esc_attr( $at . '[amount]' ),
				esc_attr( self::cell( $row, 'amount' ) ),
				esc_attr__( 'Price', 'zorderz' ),
				esc_attr__( 'Price', 'zorderz' )
			);
		}, __( 'Add another step', 'zorderz' ) );
	}

	/** What neither a box nor a row can show: named, kept, and open to a change as text for whoever knows how. */
	private static function kept( string $name, array $kept, $typed ): void {
		$text = ZDZ_Item_Form::kept_text( $kept );
		$typed = is_scalar( $typed ) ? (string) $typed : null;
		echo '<div class="zie-kept">';
		if ( $kept ) {
			/* translators: %s: names of facts */
			echo '<p>' . esc_html( sprintf( __( 'Kept as it is, because a row cannot show it: %s.', 'zorderz' ), implode( ', ', array_map( 'strval', array_keys( $kept ) ) ) ) ) . '</p>';
		}
		if ( strlen( $text ) <= self::TEXT_MAX ) {
			echo '<details' . ( null !== $typed && trim( str_replace( "\r\n", "\n", $typed ) ) !== trim( $text ) ? ' open' : '' ) . '><summary>' . esc_html__( 'As text, for a programmer (JSON)', 'zorderz' ) . '</summary>'
				. '<textarea name="' . esc_attr( $name ) . '" rows="4" class="large-text code" aria-label="' . esc_attr__( 'As text, for a programmer (JSON)', 'zorderz' ) . '">' . esc_textarea( $typed ?? $text ) . '</textarea></details>';
		}
		echo '</div>';
	}

	// ───────────────────────────────────────────────────────── notices

	private static function notice( $msg, $type = 'info' ) {
		self::$notices[] = [ 'msg' => $msg, 'type' => $type ];
		set_transient( 'zdz_ie_notices_' . get_current_user_id(), self::$notices, 60 );
	}

	private static function absorb_redirect_notice() {
		$stored = get_transient( 'zdz_ie_notices_' . get_current_user_id() );
		if ( is_array( $stored ) ) {
			self::$notices = array_merge( $stored, self::$notices );
			delete_transient( 'zdz_ie_notices_' . get_current_user_id() );
		}
		$typed = get_transient( 'zdz_ie_draft_' . get_current_user_id() );
		if ( is_array( $typed ) ) {
			self::$draft = array_filter( $typed, 'is_array' );
			delete_transient( 'zdz_ie_draft_' . get_current_user_id() );
		}
	}

	private static function render_notices() {
		foreach ( self::$notices as $n ) {
			printf(
				'<div class="notice notice-%s inline"><p>%s</p></div>',
				esc_attr( $n['type'] ),
				wp_kses( $n['msg'], [ 'code' => [], 'strong' => [], 'br' => [], 'em' => [] ] )
			);
		}
		self::$notices = [];
	}
}

ZDZ_Item_Engine_Admin::init();
