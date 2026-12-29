<?php
/**
 * Zorderz Prep: two sections of its settings page.
 *
 *   What the shop cuts     the kinds of piece and the words that name them, the blank each is cut from, the spare sheet, the
 *                          roll tried first (ZPREP_Kinds)
 *   The job check          is each job held against its invoice or estimate before it is made, what decides where the counts
 *                          differ, and are waiting jobs kept from the shop (ZPREP_Match)
 *
 * They are saved with the rest of the page (the same settings group, so the same nonce and the same right to change it).
 * Nothing here is filled in until an administrator, or an Identity Pack, does it.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Match_Admin {

	const GROUP = 'zprep_settings_group';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	public static function register_settings(): void {
		foreach ( array(
			ZPREP_Kinds::OPT       => 'sanitize_kinds',
			ZPREP_Kinds::SHEET_OPT => 'sanitize_spare_sheet',
			ZPREP_Kinds::ROLL_OPT  => 'sanitize_first_roll',
			ZPREP_Match::OPT       => 'sanitize_match',
		) as $option => $clean ) {
			register_setting( self::GROUP, $option, array( 'type' => 'array', 'sanitize_callback' => array( __CLASS__, $clean ), 'default' => array() ) );
		}
	}

	/** The kinds as stored, a list. From the page they come as lines of text; what an Identity Pack writes is a list already. */
	public static function sanitize_kinds( $input ): array {
		$kinds = is_array( $input ) && isset( $input['text'] ) ? ZPREP_Kinds::from_text( (string) $input['text'] ) : ZPREP_Kinds::clean_kinds( $input );
		return array_values( $kinds );
	}

	/** The spare sheet as stored, or an empty array when none is set. */
	public static function sanitize_spare_sheet( $input ): array {
		return ZPREP_Kinds::clean_spare_sheet( $input ) ?? array();
	}

	/** The first rolls as stored: colour (or * for every colour) => width. From the page they come as lines of "colour,width". */
	public static function sanitize_first_roll( $input ): array {
		if ( is_array( $input ) && isset( $input['text'] ) ) {
			$map = array();
			ZPREP_Admin::say_unread(
				(string) $input['text'],
				static function ( string $line ): bool {
					$p = array_map( 'trim', explode( ',', $line ) );
					return 2 === count( $p ) && ZPREP_Kinds::clean_first_roll( array( $p[0] => $p[1] ) );
				},
				__( 'Roll tried first', 'zorderz' ),
				'grey,40'
			);
			foreach ( (array) preg_split( '/\r\n|\r|\n/', (string) $input['text'] ) as $line ) {
				$parts = array_map( 'trim', explode( ',', (string) $line ) );
				if ( 2 === count( $parts ) ) {
					$map[ $parts[0] ] = $parts[1];
				}
			}
			$input = $map;
		}
		return ZPREP_Kinds::clean_first_roll( $input );
	}

	public static function sanitize_match( $input ): array {
		return ZPREP_Match::clean_settings( $input );
	}

	/** What stands in the way of the check, for the administrator: '' when nothing does, or when it is off. $connected: is there a billing system? */
	public static function trouble( bool $connected ): string {
		if ( ! ZPREP_Match::on() ) {
			return '';
		}
		if ( ! $connected ) {
			return __( 'The check is on, and the billing system is not connected: there is nothing to check a job against.', 'zorderz' );
		}
		if ( ! ZPREP_Kinds::known() ) {
			return __( 'The check is on, and Prep has no words to tell a piece by: list the kinds of piece above, or bind the queue to an item subtype.', 'zorderz' );
		}
		return '';
	}

	private static function checkbox( string $key, bool $on, string $label ): void {
		$name = ZPREP_Match::OPT . '[' . $key . ']';
		?>
		<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
		<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> /> <?php echo esc_html( $label ); ?></label>
		<?php
	}

	/** The two sections, inside the settings page's own form (ZPREP_Admin::render_settings_page()). $connected: null asks. */
	public static function render_section( ?bool $connected = null ): void {
		$sheet = ZPREP_Kinds::clean_spare_sheet( get_option( ZPREP_Kinds::SHEET_OPT, null ) );
		$rolls = '';
		foreach ( ZPREP_Kinds::clean_first_roll( get_option( ZPREP_Kinds::ROLL_OPT, array() ) ) as $color => $width ) {
			$rolls .= $color . ',' . $width . "\n";
		}
		$set     = ZPREP_Match::settings();
		$trouble = self::trouble( $connected ?? null !== ZPREP_Settings::billing() );
		$decide  = array(
			'newer'   => __( 'The newer record, where it is sure which one that is; otherwise what is billed', 'zorderz' ),
			'billing' => __( 'Always what is billed', 'zorderz' ),
			'office'  => __( 'Nothing by itself: every job whose counts differ waits for the office', 'zorderz' ),
		);
		?>
		<h2><?php esc_html_e( 'What the shop cuts', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'The kinds of piece you make and what each is cut from. While this is empty, a piece is cut to the size that was noted.', 'zorderz' ); ?></p>
		<table class="form-table">
			<tr>
				<th><label for="zprep_kinds_text"><?php esc_html_e( 'Kinds of piece', 'zorderz' ); ?></label></th>
				<td>
					<textarea id="zprep_kinds_text" name="<?php echo esc_attr( ZPREP_Kinds::OPT ); ?>[text]" rows="7" class="large-text code" placeholder="table-top | Table top | table top, desk top | 40x20 +5"><?php echo esc_textarea( ZPREP_Kinds::to_text( ZPREP_Kinds::all() ) ); ?></textarea>
					<p class="description">
						<?php esc_html_e( 'One per line: key | Label | words that name it, words | standard size in inches | needs size. The key may be an item of your catalog. A line on an invoice, an estimate or a measurement note is the first kind here whose words are on it.', 'zorderz' ); ?><br />
						<?php esc_html_e( 'The standard size (40x20) is used for a piece nobody gave a size for. With an extra after it (40x20 +5) the piece is always cut from that blank: the blank itself or, where that is larger, the measured size made 5 inches wider and 5 inches longer, to be trimmed afterwards.', 'zorderz' ); ?><br />
						<?php esc_html_e( '"needs size" at the end: Prep never adds one by itself at the standard size.', 'zorderz' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Spare sheet', 'zorderz' ); ?></th>
				<td>
					<input type="number" min="1" max="<?php echo (int) ZPREP_Kinds::MAX_IN; ?>" step="0.5" name="<?php echo esc_attr( ZPREP_Kinds::SHEET_OPT ); ?>[w]" value="<?php echo esc_attr( $sheet ? (string) $sheet['w'] : '' ); ?>" class="small-text" aria-label="<?php esc_attr_e( 'Spare sheet width, inches', 'zorderz' ); ?>" />
					&times;
					<input type="number" min="1" max="<?php echo (int) ZPREP_Kinds::MAX_IN; ?>" step="0.5" name="<?php echo esc_attr( ZPREP_Kinds::SHEET_OPT ); ?>[h]" value="<?php echo esc_attr( $sheet ? (string) $sheet['h'] : '' ); ?>" class="small-text" aria-label="<?php esc_attr_e( 'Spare sheet height, inches', 'zorderz' ); ?>" />
					<input type="text" maxlength="60" name="<?php echo esc_attr( ZPREP_Kinds::SHEET_OPT ); ?>[label]" value="<?php echo esc_attr( $sheet ? $sheet['label'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Spare sheet (just in case)', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'What it is called', 'zorderz' ); ?>" />
					<p class="description"><?php esc_html_e( 'One sheet that goes with a job when something is billed that nobody gave a size for, for the installer to cut from on site. Leave the size empty and such a job waits for the office.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zprep_first_roll_text"><?php esc_html_e( 'Roll tried first', 'zorderz' ); ?></label></th>
				<td>
					<textarea id="zprep_first_roll_text" name="<?php echo esc_attr( ZPREP_Kinds::ROLL_OPT ); ?>[text]" rows="2" class="large-text code"><?php echo esc_textarea( trim( $rolls ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line: color,width. Use * for every color. "Auto" then tries that width first on either table, and the others only for a piece it cannot take. Long runs take the narrowest roll that carries them. A width you have no roll of in that color is not used. Leave this empty and the table decides, as now.', 'zorderz' ); ?></p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Check each job against billing', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Before a job is made, its pieces are counted on its newest invoice (or its estimate) and in its measurements, and the two are compared. The office sees the answers under Prep\'s list of jobs.', 'zorderz' ); ?></p>
		<?php if ( '' !== $trouble ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $trouble ); ?></p></div>
		<?php endif; ?>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'The check', 'zorderz' ); ?></th>
				<td><?php self::checkbox( 'on', $set['on'], __( 'Check each job against billing', 'zorderz' ) ); ?></td>
			</tr>
			<tr>
				<th><label for="zprep_match_decide"><?php esc_html_e( 'Where the counts differ, cut', 'zorderz' ); ?></label></th>
				<td>
					<select id="zprep_match_decide" name="<?php echo esc_attr( ZPREP_Match::OPT ); ?>[decide]">
						<?php foreach ( $decide as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $set['decide'], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'A count is only changed by itself for a kind that was measured in one size. Anything else, and any job whose lead has a note a person wrote, waits for the office, who can release it. So does a job whose invoice has a line that gives something back, unless the counts agree and the line says plainly what it is.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Billed with no size', 'zorderz' ); ?></th>
				<td><?php self::checkbox( 'cover', $set['cover'], __( 'Add the piece at its standard size, or one spare sheet when it has none, and say so on the job', 'zorderz' ) ); ?></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Waiting jobs', 'zorderz' ); ?></th>
				<td>
					<?php self::checkbox( 'hide', $set['hide'], __( 'Keep a job that is waiting for the office out of the shop\'s list', 'zorderz' ) ); ?>
					<p class="description"><?php esc_html_e( 'Look at the first answers before you turn this on: a job that could not be checked is kept back too.', 'zorderz' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}
}
