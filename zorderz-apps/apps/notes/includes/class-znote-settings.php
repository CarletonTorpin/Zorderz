<?php
/**
 * ZNOTE_Settings - the two switches of Notes on Zorderz, Settings (administrators). Both are off until turned on.
 *
 *   Read notes to set reminders   znote_reader_mode: off / on, as ZNOTE_Read reads it.
 *   Notes in Privacy View         znote_privacy_view_mode: off / on, as ZNOTE_Privacy_View reads it.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Settings {

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ) );
	}

	public static function on_off( $v ): string {
		return 'on' === $v ? 'on' : 'off';
	}

	public static function register(): void {
		foreach ( array( ZNOTE_Read::MODE_OPTION, ZNOTE_Privacy_View::MODE_OPTION ) as $option ) {
			register_setting( 'zdz_core_settings_group', $option, array(
				'type'              => 'string',
				'default'           => 'off',
				'sanitize_callback' => array( __CLASS__, 'on_off' ),
			) );
		}
	}

	private static function choice( string $option, string $label, bool $on, string $about ): void {
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<select id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>">
					<option value="off" <?php selected( ! $on ); ?>><?php esc_html_e( 'Off', 'zorderz' ); ?></option>
					<option value="on" <?php selected( $on ); ?>><?php esc_html_e( 'On', 'zorderz' ); ?></option>
				</select>
				<p class="description"><?php echo esc_html( $about ); ?></p>
			</td>
		</tr>
		<?php
	}

	public static function rows(): void {
		$reads = __( 'After a note is saved, its words go to your own Charts hub, which works out when the note matters and whether the crew should see it. It sets a day only where nobody chose one, and only suggests sharing; the person who wrote the note sees that and can undo it. Never read: the notes of an account in Privacy View.', 'zorderz' );
		if ( ! has_filter( 'zdz_charts_note_read' ) ) {
			$reads .= ' ' . __( 'Charts does not read notes on this site yet, so this has no effect until it does.', 'zorderz' );
		}
		self::choice( ZNOTE_Read::MODE_OPTION, __( 'Read notes to set reminders', 'zorderz' ), ZNOTE_Read::on(), $reads );
		self::choice(
			ZNOTE_Privacy_View::MODE_OPTION,
			__( 'Notes in Privacy View', 'zorderz' ),
			ZNOTE_Privacy_View::open(),
			__( 'Whether an account in Privacy View may use Notes: its own notes and Today list, and the notes on Projects it may open, with customers, streets and team members shown as codes. It can write only its own notes, and only on a Project marked as a test or on no job. Its location is never asked for or kept.', 'zorderz' )
		);
	}
}
