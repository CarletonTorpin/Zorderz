<?php
/**
 * ZPREP_Shop_Admin — who sends the shop's orders and who they go to: a form of its own on Prep's settings page, and the two
 * roles an Identity Pack may name.
 *
 *   org.yml  prep.shop_orders.to_role      the role whose holders a sent order goes to
 *            prep.shop_orders.from_roles   the roles whose holders may send one
 *
 * A pack names roles, never people. The people an administrator ticks here, and the person they pick, stand over the roles
 * once they are saved. The form is its own (not the page's main one) so that saving something else never turns "everyone
 * with this role" into a list of names by itself. Core names nobody.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Shop_Admin {

	const ACTION = 'zprep_photo_orders';

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	/* ================================================================
	 * THE FORM
	 * ================================================================ */

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$to     = isset( $_POST['router'] ) ? (int) $_POST['router'] : 0;
		$people = isset( $_POST['people'] ) && is_array( $_POST['people'] ) ? array_map( 'intval', wp_unslash( $_POST['people'] ) ) : array();
		update_option( ZPREP_Photo_Order::OPT_ROUTER, $to > 0 && ZPREP_Photo_Order::may_route( $to ) ? $to : 0, false );
		update_option( ZPREP_Photo_Order::OPT_PEOPLE, array_values( array_unique( array_filter( $people, static function ( $id ) {
			return $id > 0 && ! ZPREP_Photo_Order::excluded( $id );
		} ) ) ), false );
		wp_safe_redirect( add_query_arg( array( 'page' => ZPREP_Admin::PAGE, 'zprep_photo_saved' => 1 ), admin_url( 'admin.php' ) ) . '#zprep-photo-orders' );
		exit;
	}

	/** Everyone who could be named, by name: { id, name, manager }. Never the shared device or an account in Privacy View. */
	private static function people(): array {
		$out = array();
		$everybody = (array) get_users( array( 'fields' => array( 'ID', 'display_name' ), 'number' => 500, 'orderby' => 'display_name' ) );
		if ( function_exists( 'zdz_people_ready' ) ) {
			zdz_people_ready( $everybody );
		}
		foreach ( $everybody as $u ) {
			if ( ZPREP_Photo_Order::may_route( (int) $u->ID ) ) {
				$out[] = array( 'id' => (int) $u->ID, 'name' => (string) $u->display_name, 'manager' => ZPREP_Dashboard::is_manager( (int) $u->ID ) );
			}
		}
		return $out;
	}

	/** The names of roles, for a sentence. */
	private static function role_names( array $roles ): string {
		$labels = class_exists( 'ZDZ_User_Roles' ) ? ZDZ_User_Roles::get_role_labels() : array();
		return implode( ', ', array_map( static function ( $r ) use ( $labels ) { return (string) ( $labels[ $r ] ?? $r ); }, $roles ) );
	}

	public static function render_section(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$people = self::people();
		$may    = ZPREP_Photo_Order::people();
		$roles  = ZPREP_Photo_Order::roles();
		$router = (int) get_option( ZPREP_Photo_Order::OPT_ROUTER, 0 );
		$others = array_filter( $people, static function ( $p ) { return ! $p['manager']; } );
		?>
		<hr>
		<h2 id="zprep-photo-orders"><?php esc_html_e( 'Orders from the shop', 'zorderz' ); ?></h2>
		<?php if ( isset( $_GET['zprep_photo_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says "Saved" after the redirect; nothing is read from the value ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Saved.', 'zorderz' ); ?></p></div>
		<?php endif; ?>
		<p><?php esc_html_e( 'In Prep, an internal order can be filled in from a photo of a handwritten page. The Ai reads the page; the person compares each row with the photo before anything is saved, and the photo is not kept. Managers always may. An order from anyone else goes to the person below, who cuts it or gives it to someone; until then it is in nobody\'s cutting list.', 'zorderz' ); ?></p>
		<p><?php esc_html_e( 'A picture cannot be coded the way words are, so a photo is sent as it is: to the site\'s Ai on your own account, or, when that cannot read it, to your own hub. It is never sent to the model gateway.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<table class="form-table">
				<tr>
					<th><label for="zprep-photo-router"><?php esc_html_e( 'Shop orders go to', 'zorderz' ); ?></label></th>
					<td>
						<select id="zprep-photo-router" name="router">
							<option value="0" <?php selected( 0, $router ); ?>><?php esc_html_e( 'Any manager', 'zorderz' ); ?></option>
							<?php foreach ( $people as $p ) : ?>
								<option value="<?php echo (int) $p['id']; ?>" <?php selected( $p['id'], $router ); ?>><?php echo esc_html( $p['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php esc_html_e( 'Anyone with Prep can be named. They see the orders the shop sends and cut them or give them to someone; nothing else changes for them.', 'zorderz' ); ?>
							<?php
							if ( '' !== $roles['to'] && null === get_option( ZPREP_Photo_Order::OPT_ROUTER, null ) ) {
								/* translators: %s: a role's name. */
								echo esc_html( sprintf( __( 'Not saved yet: they go to everyone with the role %s.', 'zorderz' ), self::role_names( array( $roles['to'] ) ) ) );
							}
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Who else may send one', 'zorderz' ); ?></th>
					<td>
						<?php if ( ! $others ) : ?>
							<p class="description"><?php esc_html_e( 'Nobody but managers has Prep in their apps.', 'zorderz' ); ?></p>
						<?php else : ?>
							<?php foreach ( $others as $p ) : ?>
								<label style="display:block;margin:2px 0;"><input type="checkbox" name="people[]" value="<?php echo (int) $p['id']; ?>"<?php echo in_array( $p['id'], $may, true ) ? ' checked' : ''; ?>> <?php echo esc_html( $p['name'] ); ?></label>
							<?php endforeach; ?>
							<p class="description">
								<?php
								if ( ZPREP_Photo_Order::people_saved() ) {
									esc_html_e( 'Exactly the people ticked.', 'zorderz' );
								} elseif ( $roles['from'] ) {
									/* translators: %s: one or more roles. */
									echo esc_html( sprintf( __( 'Not saved yet: everyone with the role %s may, and is ticked above.', 'zorderz' ), self::role_names( $roles['from'] ) ) );
								} else {
									esc_html_e( 'Nobody yet: tick the people who may.', 'zorderz' );
								}
								?>
								<?php esc_html_e( 'Only people who have Prep in their apps are listed.', 'zorderz' ); ?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save who sends shop orders', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	/* ================================================================
	 * THE IDENTITY PACK
	 * ================================================================ */

	public static function register_pack( $consumers ) {
		$consumers               = is_array( $consumers ) ? $consumers : array();
		$consumers['prep-shop'] = array(
			'label'    => __( 'Prep: orders from the shop', 'zorderz' ),
			'files'    => array( 'org' ),
			'paths'    => array( 'org' => array( 'prep.shop_orders' ) ),
			'preview'  => array( __CLASS__, 'pack_preview' ),
			'apply'    => array( __CLASS__, 'pack_apply' ),
			'snapshot' => array( __CLASS__, 'pack_snapshot' ),
			'restore'  => array( __CLASS__, 'pack_restore' ),
		);
		return $consumers;
	}

	/** The roles the pack names, cleaned; null when it says nothing about shop orders. */
	public static function pack_roles( array $files ): ?array {
		$said = $files['org']['prep']['shop_orders'] ?? null;
		return is_array( $said ) ? ZPREP_Photo_Order::clean_roles( array( 'to' => $said['to_role'] ?? '', 'from' => $said['from_roles'] ?? array() ) ) : null;
	}

	public static function pack_preview( array $files ) {
		$new = self::pack_roles( $files );
		$was = get_option( ZPREP_Photo_Order::OPT_ROLES, null );
		if ( null === $new || $was === $new ) {
			return array();
		}
		return array( array(
			'file' => 'org',
			'path' => 'prep.shop_orders',
			'from' => null === $was ? __( '(none)', 'zorderz' ) : wp_json_encode( $was ),
			'to'   => wp_json_encode( $new ),
		) );
	}

	public static function pack_snapshot( array $files = array(), $slug = '' ) {
		return null === self::pack_roles( $files ) ? array() : array( 'roles' => get_option( ZPREP_Photo_Order::OPT_ROLES, null ) );
	}

	public static function pack_apply( array $files, $slug = '' ) {
		$new = self::pack_roles( $files );
		if ( null === $new ) {
			return array();
		}
		update_option( ZPREP_Photo_Order::OPT_ROLES, $new, false );
		return array( __( 'Prep: who sends shop orders and who they go to applied.', 'zorderz' ) );
	}

	public static function pack_restore( $kept ) {
		if ( ! is_array( $kept ) || ! array_key_exists( 'roles', $kept ) ) {
			return array();
		}
		null === $kept['roles'] ? delete_option( ZPREP_Photo_Order::OPT_ROLES ) : update_option( ZPREP_Photo_Order::OPT_ROLES, ZPREP_Photo_Order::clean_roles( $kept['roles'] ), false );
		return array( __( 'Prep: who sends shop orders and who they go to put back.', 'zorderz' ) );
	}
}
