<?php
/**
 * ZJOB_Order_Checks_Admin — "Check before you confirm" in the business's own words, in Settings → Zorderz Jobs.
 *
 * An administrator writes each check in boxes: which forms it is for, where it looks, what it looks for, and the sentence
 * people read (ZJOB_Order_Checks). What the form itself asks for (a size, a field that has to be filled in) needs no check
 * here. An emptied sentence takes a check away. A check that cannot be used is not kept, and the page says why.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Order_Checks_Admin {

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_save' ) );
		add_action( 'zjob_settings_after', array( __CLASS__, 'render' ), 11 );
	}

	/** The checks the boxes describe, before they are checked. PURE. */
	public static function from_boxes( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$c = static function ( string $k ) use ( $r ): string {
				return is_array( $r ) && is_scalar( $r[ $k ] ?? '' ) ? trim( (string) ( $r[ $k ] ?? '' ) ) : '';
			};
			if ( '' === $c( 'say' ) ) {
				continue;
			}
			$list = static function ( string $k ) use ( $c ): array {
				return array_values( array_filter( array_map( 'trim', explode( ',', $c( $k ) ) ), 'strlen' ) );
			};
			$row  = array( 'id' => $c( 'id' ), 'forms' => $list( 'forms' ), 'for' => $list( 'for' ), 'on' => $list( 'on' ), 'words' => $list( 'words' ), 'with' => $list( 'with' ), 'say' => $c( 'say' ), 'say_many' => $c( 'say_many' ), 'unless' => $c( 'unless' ) );
			if ( array_intersect( $row['on'], array( 'line', 'part' ) ) ) {
				$row += array( 'field' => $list( 'field' ), 'is' => $c( 'is' ), 'value' => $list( 'value' ) );
			}
			$out[] = $row;
		}
		return $out;
	}

	public static function maybe_save(): void {
		if ( empty( $_POST['zjob_order_checks_save'] ) ) {
			return;
		}
		if ( ! current_user_can( ZJOB_Order_Forms_Admin::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zjob_order_checks' );
		$bad  = array();
		$keep = ZJOB_Order_Checks::clean( self::from_boxes( isset( $_POST['zjob_check'] ) && is_array( $_POST['zjob_check'] ) ? wp_unslash( $_POST['zjob_check'] ) : array() ), $bad ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every part is read as plain text and checked by ZJOB_Order_Checks::clean().
		update_option( ZJOB_Order_Checks::OPTION, $keep, false );
		foreach ( $bad as $id => $why ) {
			/* translators: 1: a check's id, 2: why it was not kept */
			add_settings_error( 'zjob', 'check_' . $id, sprintf( __( 'The check "%1$s" was not kept: %2$s.', 'zorderz' ), $id, $why ) );
		}
		/* translators: %d: how many checks */
		add_settings_error( 'zjob', 'checks_saved', sprintf( _n( '%d check saved.', '%d checks saved.', count( $keep ), 'zorderz' ), count( $keep ) ), 'updated' );
	}

	/** Where a check may look, in words. */
	private static function places(): array {
		return array(
			'line'                => __( 'the lines\' fields', 'zorderz' ),
			'part'                => __( 'the parts\' fields', 'zorderz' ),
			'order'               => __( 'the order\'s notes and parts', 'zorderz' ),
			'sold'                => __( 'the words of the estimate\'s lines on this order', 'zorderz' ),
			'estimate'            => __( 'the words of any line of the estimate', 'zorderz' ),
			'names'               => __( 'the names of the estimate\'s lines', 'zorderz' ),
			'order,sold,names'    => __( 'the notes and parts, this order\'s lines, and the names of all lines', 'zorderz' ),
			'order,sold,estimate' => __( 'everywhere', 'zorderz' ),
		);
	}

	public static function render(): void {
		if ( ! current_user_can( ZJOB_Order_Forms_Admin::CAP ) ) {
			return;
		}
		$is = array(
			''           => __( 'says one of the words', 'zorderz' ),
			'blank'      => __( 'is empty', 'zorderz' ),
			'filled'     => __( 'is filled in', 'zorderz' ),
			'one_of'     => __( 'is one of the values', 'zorderz' ),
			'not_one_of' => __( 'is something else than the values', 'zorderz' ),
			'over'       => __( 'is more than the value', 'zorderz' ),
			'under'      => __( 'is less than the value', 'zorderz' ),
		);
		?>
		<h2 id="zjob-order-checks"><?php esc_html_e( 'Check before you confirm', 'zorderz' ); ?></h2>
		<p style="max-width:740px"><?php esc_html_e( 'What whoever checks a material order would otherwise have to ask the seller. Each of these is shown on an open order when it finds something, to be ticked or answered. It never holds an order up. A missing size, an empty field that has to be filled in, and a line that is on two orders are found without a check here.', 'zorderz' ); ?></p>
		<form method="post" style="max-width:900px">
			<?php wp_nonce_field( 'zjob_order_checks' ); ?>
			<?php
			foreach ( array_merge( ZJOB_Order_Checks::all(), array( array(), array() ) ) as $i => $c ) {
				$text   = static function ( string $k ) use ( $c ): string {
					return implode( ', ', (array) ( $c[ $k ] ?? array() ) );
				};
				$on     = implode( ',', (array) ( $c['on'] ?? array( 'line' ) ) );
				$places = self::places() + array( $on => $on );
				$rows   = array(
					array( 'id', __( 'Short key', 'zorderz' ), (string) ( $c['id'] ?? '' ), 'text', array(), '' ),
					array( 'say', __( 'What people read', 'zorderz' ), (string) ( $c['say'] ?? '' ), 'area', array(), __( 'Empty it to take the check away.', 'zorderz' ) ),
					array( 'say_many', __( 'The same for several lines', 'zorderz' ), (string) ( $c['say_many'] ?? '' ), 'text', array(), __( '{n} stands for how many. May be empty.', 'zorderz' ) ),
					array( 'on', __( 'Look at', 'zorderz' ), $on, 'choice', $places, '' ),
					array( 'field', __( 'Field', 'zorderz' ), $text( 'field' ), 'text', array(), __( 'For lines and parts: its key, or several with commas.', 'zorderz' ) ),
					array( 'is', __( 'When it', 'zorderz' ), 'says' === ( $c['is'] ?? '' ) ? '' : (string) ( $c['is'] ?? '' ), 'choice', $is, '' ),
					array( 'value', __( 'Value or values', 'zorderz' ), $text( 'value' ), 'text', array(), '' ),
					array( 'words', __( 'Words', 'zorderz' ), $text( 'words' ), 'area', array(), __( 'With commas between them.', 'zorderz' ) ),
					array( 'with', __( 'Only beside one of these words', 'zorderz' ), $text( 'with' ), 'text', array(), '' ),
					array( 'forms', __( 'Only on these forms', 'zorderz' ), $text( 'forms' ), 'text', array(), __( 'Their keys, with commas. Empty: every form.', 'zorderz' ) ),
					array( 'for', __( 'Only on these orders', 'zorderz' ), $text( 'for' ), 'text', array(), __( 'new, addon, warranty, stock. Empty: every order.', 'zorderz' ) ),
					array( 'unless', __( 'Not when this check found something', 'zorderz' ), (string) ( $c['unless'] ?? '' ), 'text', array(), __( 'The key of a check further up.', 'zorderz' ) ),
				);
				echo '<details style="margin:.5em 0;padding:.5em;border:1px solid #c3c4c7"><summary>' . esc_html( $c ? $c['say'] : __( 'Add a check', 'zorderz' ) ) . '</summary><table class="form-table" role="presentation">';
				foreach ( $rows as $r ) {
					echo '<tr><th scope="row">' . esc_html( $r[1] ) . '</th><td>';
					ZJOB_Order_Forms_Admin::box( 'zjob_check[' . (int) $i . '][' . $r[0] . ']', '', $r[2], $r[3], $r[4], $r[1] );
					echo '' !== $r[5] ? '<p class="description">' . esc_html( $r[5] ) . '</p>' : '';
					echo '</td></tr>';
				}
				echo '</table></details>';
			}
			?>
			<p><button type="submit" name="zjob_order_checks_save" value="1" class="button button-primary"><?php esc_html_e( 'Save checks', 'zorderz' ); ?></button></p>
		</form>
		<?php
	}
}
