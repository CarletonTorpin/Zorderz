<?php
/**
 * ZLES_Admin — wp-admin, Zorderz, Lessons pages: one address a person, and the other sites a page may be on.
 *
 * Only an administrator (manage_options) who is not in Privacy View may open or save it. An empty box takes the person's
 * page away, and the Lessons app with it. An address that may not be used is refused and the person named in the notice:
 * never saved, and never dropped in silence. No password is asked for or kept.
 *
 * @package Zorderz\Lessons
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZLES_Admin {

	const SLUG   = 'zles-pages';
	const ACTION = 'zles_save_pages';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 41 ); // after the Zorderz menu itself
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	public static function may_manage( int $uid ): bool {
		return ! ZLES_Pages::excluded( $uid ) && user_can( $uid, 'manage_options' );
	}

	public static function menu(): void {
		$parent = menu_page_url( 'zdz-core-settings', false ) ? 'zdz-core-settings' : 'users.php';
		add_submenu_page( $parent, __( 'Lessons pages', 'zorderz' ), __( 'Lessons pages', 'zorderz' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function refuse(): void {
		wp_die( esc_html__( 'You may not change lessons pages.', 'zorderz' ), '', array( 'response' => 403 ) );
	}

	private static function refused_key(): string {
		return 'zles_refused_' . get_current_user_id();
	}

	public static function render(): void {
		if ( ! self::may_manage( get_current_user_id() ) ) {
			self::refuse();
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Lessons pages', 'zorderz' ) . '</h1>';
		self::notices();
		echo '<p>' . esc_html__( 'Give a person the address of their own training page. They then have the Lessons app, with a button that opens that page. Leave a box empty for no page and no Lessons app.', 'zorderz' ) . '</p>';
		echo '<p>' . esc_html__( 'If the page has a password, tell the person yourself. Do not write it here.', 'zorderz' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( ZLES_Pages::people() as $id => $name ) {
			$val = get_user_meta( $id, ZLES_Pages::META, true );
			$val = is_string( $val ) ? $val : '';
			$box = 'zles-' . (int) $id;
			echo '<tr><th scope="row"><label for="' . esc_attr( $box ) . '">' . esc_html( $name ) . '</label></th><td>'
				. '<input type="url" class="regular-text" id="' . esc_attr( $box ) . '" name="zles_url[' . (int) $id . ']" value="' . esc_attr( $val ) . '" placeholder="https://" maxlength="' . (int) ZLES_Pages::MAX_URL . '">'
				. ( '' !== $val && '' === ZLES_Pages::clean_url( $val ) ? '<p class="description">' . esc_html__( 'Not in use: this address may not be a lessons page.', 'zorderz' ) . '</p>' : '' )
				. '</td></tr>';
		}
		echo '<tr><th scope="row"><label for="zles-hosts">' . esc_html__( 'Other sites', 'zorderz' ) . '</label></th><td>'
			. '<textarea class="regular-text" id="zles-hosts" name="zles_hosts" rows="3" placeholder="videos.example.com">' . esc_textarea( implode( "\n", ZLES_Pages::more_hosts() ) ) . '</textarea>'
			. '<p class="description">'
			/* translators: %s: list of sites */
			. esc_html( sprintf( __( 'A page may be on %s. If you keep training pages somewhere else, such as a video service, name that site here, one a line.', 'zorderz' ), implode( ', ', ZLES_Pages::own_hosts() ) ) )
			. '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save lessons pages', 'zorderz' ) );
		echo '</form></div>';
	}

	/** What the last save did: how many changed, and what was refused. */
	private static function notices(): void {
		$n = isset( $_GET['zles_saved'] ) && is_scalar( $_GET['zles_saved'] ) ? (int) $_GET['zles_saved'] : -1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a count to show, nothing is done with it
		if ( $n >= 0 ) {
			/* translators: %d: number of changes */
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( _n( 'Saved. %d change.', 'Saved. %d changes.', $n, 'zorderz' ), $n ) ) . '</p></div>';
		}
		$no = get_transient( self::refused_key() );
		if ( ! is_array( $no ) ) {
			return;
		}
		delete_transient( self::refused_key() );
		if ( ! empty( $no['people'] ) ) {
			/* translators: 1: list of people, 2: list of sites */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'Not saved for: %1$s. A lessons page must start with https:// and be on %2$s.', 'zorderz' ), implode( ', ', (array) $no['people'] ), implode( ', ', ZLES_Pages::hosts() ) ) ) . '</p></div>';
		}
		if ( ! empty( $no['hosts'] ) ) {
			/* translators: %s: what was typed */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'Not a site\'s name, or one too many: %s.', 'zorderz' ), implode( ', ', (array) $no['hosts'] ) ) ) . '</p></div>';
		}
	}

	public static function save(): void {
		$changed = self::handle_save();
		$back    = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'zles_saved', $changed, $back ? $back : admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	/** Checks who and the nonce, writes, and keeps what was refused for the notice. How many things changed. */
	public static function handle_save(): int {
		if ( ! self::may_manage( get_current_user_id() ) ) {
			self::refuse();
		}
		check_admin_referer( self::ACTION );
		$changed = 0;
		$refused = array( 'people' => array(), 'hosts' => array() );
		// the other sites first: a page on one named in the same save is then accepted
		if ( isset( $_POST['zles_hosts'] ) && is_string( $_POST['zles_hosts'] ) ) {
			$list             = ZLES_Pages::host_list( preg_split( '/[\s,]+/', sanitize_textarea_field( wp_unslash( $_POST['zles_hosts'] ) ) ) );
			$refused['hosts'] = array_map( function ( $h ) { return mb_substr( $h, 0, 80 ); }, $list['refused'] );
			if ( $list['ok'] !== ZLES_Pages::more_hosts() ) {
				update_option( ZLES_Pages::HOSTS_OPTION, $list['ok'], false );
				$changed++;
			}
		}
		$sent   = isset( $_POST['zles_url'] ) && is_array( $_POST['zles_url'] ) ? wp_unslash( $_POST['zles_url'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each address goes through ZLES_Pages::clean_url() below, which refuses rather than repairs
		$people = ZLES_Pages::people();
		foreach ( $sent as $id => $raw ) {
			$id = (int) $id;
			if ( ! isset( $people[ $id ] ) ) {
				continue; // not on the form: the shared device, an account in Privacy View, or no such person
			}
			$raw = is_string( $raw ) ? trim( $raw ) : '';
			$old = get_user_meta( $id, ZLES_Pages::META, true );
			if ( '' === $raw ) {
				if ( '' !== $old ) {
					delete_user_meta( $id, ZLES_Pages::META );
					$changed++;
				}
				continue;
			}
			$url = ZLES_Pages::clean_url( $raw );
			if ( '' === $url ) {
				$refused['people'][] = $people[ $id ];
			} elseif ( $url !== $old ) {
				update_user_meta( $id, ZLES_Pages::META, $url );
				$changed++;
			}
		}
		if ( $refused['people'] || $refused['hosts'] ) {
			set_transient( self::refused_key(), $refused, 300 );
		}
		return $changed;
	}
}
