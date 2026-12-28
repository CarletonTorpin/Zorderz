<?php
/**
 * ZPREP_AI_Admin — the part of Prep's settings page about the Ai that reads notes: who reads, which lines of a note may
 * leave, the business's own words, how long a read may take, and who is told when part of a note was not read.
 *
 * It draws rows inside the page's own form (ZPREP_Admin) and registers its options in the same group, so one Save saves
 * the page. Administrators only, as the page is.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_AI_Admin {

	const GROUP = 'zprep_settings_group';

	public static function register(): void {
		register_setting( self::GROUP, ZPREP_AI::OPT, array( 'sanitize_callback' => array( 'ZPREP_AI', 'clean_options' ), 'default' => array() ) );
		register_setting( self::GROUP, ZPREP_Reader_Words::OPT, array( 'sanitize_callback' => array( 'ZPREP_Reader_Words', 'clean' ), 'default' => array() ) );
		register_setting( self::GROUP, ZPREP_Reader_Pack::backup_opt(), array( 'sanitize_callback' => array( 'ZPREP_Reader_Pack', 'clean_model' ), 'default' => '' ) );
	}

	/** The lists of words: key => [ what it is, what to write in it ]. */
	private static function word_boxes(): array {
		return array(
			'pieces'      => array( __( 'Pieces', 'zorderz' ), __( 'What you cut, and what it goes on or over. The names in your catalog are read already.', 'zorderz' ) ),
			'colors'      => array( __( 'Colors', 'zorderz' ), __( 'Colors beyond the ordinary ones. The colors of your rolls are read already.', 'zorderz' ) ),
			'brands'      => array( __( 'Brands', 'zorderz' ), __( 'Product and brand names your notes use.', 'zorderz' ) ),
			'short_forms' => array( __( 'Short forms', 'zorderz' ), __( 'Two to five letters your notes write in capitals, like HVAC.', 'zorderz' ) ),
			'ordinary'    => array( __( 'Other words', 'zorderz' ), __( 'Any other word of your trade that is nobody\'s name.', 'zorderz' ) ),
		);
	}

	/** The rows, inside the settings page's form. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o     = ZPREP_AI::options();
		$words = ZPREP_Reader_Words::stored();
		$roads = array(
			'both'    => __( 'The site\'s Ai first, the model gateway when it cannot', 'zorderz' ),
			'router'  => __( 'The site\'s Ai only', 'zorderz' ),
			'gateway' => __( 'The model gateway only', 'zorderz' ),
		);
		$lines = array(
			'strict' => __( 'Only lines made of words Prep knows (recommended)', 'zorderz' ),
			'coded'  => __( 'Every line, with the customer details the site knows coded', 'zorderz' ),
		);
		$name  = ZPREP_AI::OPT;
		?>
				<h2><?php esc_html_e( 'The Ai that reads notes', 'zorderz' ); ?></h2>
				<p class="description"><?php echo esc_html( ZPREP_AI::road_label() ); ?></p>
				<table class="form-table">
					<tr>
						<th><label for="zprep_reader_road"><?php esc_html_e( 'Who reads', 'zorderz' ); ?></label></th>
						<td>
							<select id="zprep_reader_road" name="<?php echo esc_attr( $name ); ?>[road]">
								<?php foreach ( $roads as $k => $label ) : ?>
									<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $o['road'], $k ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'The site\'s Ai (Zorderz → Ai usage) uses your own key, models and monthly budget. The model gateway uses the model above.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="zprep_backup_model"><?php esc_html_e( 'Backup model', 'zorderz' ); ?></label></th>
						<td>
							<input type="text" id="zprep_backup_model" name="<?php echo esc_attr( ZPREP_Reader_Pack::backup_opt() ); ?>" value="<?php echo esc_attr( (string) get_option( ZPREP_Reader_Pack::backup_opt(), '' ) ); ?>" class="regular-text" maxlength="100" />
							<p class="description"><?php esc_html_e( 'Optional: a fast model of the gateway. It reads when the first one gives nothing, or when little time is left.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="zprep_reader_seconds"><?php esc_html_e( 'Seconds a read may take', 'zorderz' ); ?></label></th>
						<td>
							<input type="number" min="20" max="170" step="1" id="zprep_reader_seconds" name="<?php echo esc_attr( $name ); ?>[seconds]" value="<?php echo esc_attr( (string) $o['seconds'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Many hosts end a request after sixty seconds. Raise this only if yours waits longer.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="zprep_reader_lines"><?php esc_html_e( 'Which lines may go to the Ai', 'zorderz' ); ?></label></th>
						<td>
							<select id="zprep_reader_lines" name="<?php echo esc_attr( $name ); ?>[lines]">
								<?php foreach ( $lines as $k => $label ) : ?>
									<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $o['lines'], $k ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Names, streets, phones, emails and gate codes the site knows are always coded. The first choice also keeps back any line with something on it Prep cannot place, and shows you that line, so a name nobody has saved yet stays here. A numbered row still gives its size and count when only its words must stay. Its lists are English: choose the second only if your notes are in another language.', 'zorderz' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Words your notes use', 'zorderz' ); ?></th>
						<td>
							<p class="description"><?php esc_html_e( 'Prep knows sizes, shapes, ordinary colors and everyday words. Add your trade\'s own, one per line or with commas, when a line is held back for a word you use. A word that says a person, a phone, a code or money is never accepted.', 'zorderz' ); ?></p>
							<?php foreach ( self::word_boxes() as $k => $box ) : ?>
								<p>
									<label for="zprep_words_<?php echo esc_attr( $k ); ?>"><strong><?php echo esc_html( $box[0] ); ?></strong> <?php echo esc_html( $box[1] ); ?></label><br>
									<textarea id="zprep_words_<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( ZPREP_Reader_Words::OPT ); ?>[<?php echo esc_attr( $k ); ?>]" rows="2" class="large-text"><?php echo esc_textarea( implode( ', ', $words[ $k ] ) ); ?></textarea>
								</p>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'When part of a note was not read', 'zorderz' ); ?></th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( $name ); ?>[tell_team]" value="0" />
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[tell_team]" value="1" <?php checked( $o['tell_team'] ); ?> /> <?php esc_html_e( 'Tell whoever opened the job to ask the office before cutting', 'zorderz' ); ?></label>
							<p class="description"><?php esc_html_e( 'People who manage Prep always see the lines themselves, above the rows.', 'zorderz' ); ?></p>
						</td>
					</tr>
				</table>
		<?php
	}
}
