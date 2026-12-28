<?php
/**
 * ZJOB_People_Admin — Settings, Zorderz Jobs: the teams of Projects and what being on one means, and who sees the drawings on
 * a Project's photos.
 *
 * The people to choose from are Team Roles' own list where that app is here, else everybody who can be given work. Only
 * administrators reach this page; every value is checked by its owner (ZJOB_Part_Teams::clean()) before it is kept.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_People_Admin {

	const CAP    = 'manage_options';
	const NONCE  = 'zjob_people_teams';
	const FIELD  = 'zjob_teams';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_save' ) );
		add_action( 'zjob_settings_after', array( __CLASS__, 'render' ), 5 );
	}

	public static function maybe_save(): void {
		if ( empty( $_POST['zjob_people_save'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( self::NONCE );
		$raw = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by map_deep() in this line, then held to its shape by ZJOB_Part_Teams::clean().
		$bad = self::save( $raw, ! empty( $_POST['zjob_teams_see'] ), isset( $_POST['zjob_marks_for'] ) ? sanitize_key( wp_unslash( $_POST['zjob_marks_for'] ) ) : '' );
		foreach ( $bad as $name => $why ) {
			/* translators: 1: a team's name, 2: what is wrong with it */
			add_settings_error( 'zjob', 'team_' . md5( (string) $name ), sprintf( __( 'The team "%1$s" was not saved: %2$s.', 'zorderz' ), $name, $why ) );
		}
		add_settings_error( 'zjob', 'people_saved', __( 'Teams saved.', 'zorderz' ), 'updated' );
	}

	/** Keep what the form sent; what was refused: a team's name => why. A row that was left empty is no team. */
	public static function save( array $raw, bool $see, string $marks ): array {
		$rows = array();
		foreach ( $raw as $t ) {
			$t = is_array( $t ) ? $t : array();
			if ( ! empty( $t['remove'] ) || ( '' === trim( (string) ( $t['label'] ?? '' ) ) && empty( $t['people'] ) ) ) {
				continue;
			}
			$t['codes'] = preg_split( '/[\s,;\/]+/', (string) ( $t['codes'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
			$rows[]     = $t;
		}
		$at  = array();
		$ok  = ZJOB_Part_Teams::clean( $rows, $at );
		$bad = array();
		foreach ( $at as $i => $why ) {
			$bad[ (string) ( $rows[ $i ]['label'] ?? '' ) ] = $why;
		}
		update_option( ZJOB_Part_Teams::OPTION, $ok, false );
		update_option( ZJOB_Part_Teams::SEE_OPTION, $see ? 1 : 0 );
		update_option( ZJOB_Part_Marks::FOR_OPTION, 'open' === $marks ? 'open' : 'people' );
		ZJOB_Part_Teams::flush_memo();
		return $bad;
	}

	/** The people a team may have: { id, name }. Team Roles' own list, else the platform's. */
	public static function people(): array {
		$list = function_exists( 'zro_team' ) ? zro_team() : ( class_exists( 'ZDZ_Party' ) ? ZDZ_Party::selectable_people( array( 'include_self' => true ) ) : array() );
		return array_map( static function ( $p ) { return array( 'id' => (int) $p['id'], 'name' => (string) $p['name'] ); }, (array) $list );
	}

	/** The abilities Team Roles knows, by their key: an item's are one for each thing done with it. */
	public static function abilities(): array {
		$out = array();
		foreach ( (array) apply_filters( 'zdz_abilities', array(), array() ) as $a ) {
			if ( ! is_array( $a ) || ! empty( $a['retired'] ) ) {
				continue;
			}
			if ( empty( $a['roles'] ) ) {
				$out[ (string) $a['key'] ] = (string) $a['label'];
				continue;
			}
			foreach ( (array) $a['roles'] as $r ) {
				$out[ (string) $r['key'] ] = $a['label'] . ': ' . $r['label'];
			}
		}
		return $out;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$teams   = array_merge( ZJOB_Part_Teams::clean( get_option( ZJOB_Part_Teams::OPTION, array() ) ), array( array( 'key' => '', 'label' => '', 'people' => array(), 'codes' => array(), 'can' => '' ) ) );
		$people  = self::people();
		$can     = self::abilities();
		$marks   = ZJOB_Part_Marks::seen_by();
		$listing = array_column( $people, 'id' );
		?>
		<h2 id="zjob-project-teams"><?php esc_html_e( 'Teams of Projects', 'zorderz' ); ?></h2>
		<p style="max-width:740px"><?php esc_html_e( 'People who do the same kind of work together. A team\'s people are suggested on its Projects, and the Projects list gets a button for each team. A Project is a team\'s when somebody on it started it, wrote its estimate, or made or holds one of its jobs, or when their initials stand on it.', 'zorderz' ); ?></p>
		<form method="post" style="max-width:900px">
			<?php wp_nonce_field( self::NONCE ); ?>
			<?php foreach ( $teams as $i => $t ) : ?>
			<fieldset class="card" style="max-width:none">
				<legend><?php echo esc_html( '' !== $t['label'] ? $t['label'] : __( 'Add a team', 'zorderz' ) ); ?></legend>
				<?php $f = self::FIELD . '[' . (int) $i . ']'; ?>
				<input type="hidden" name="<?php echo esc_attr( $f ); ?>[key]" value="<?php echo esc_attr( $t['key'] ); ?>">
				<p><label><?php esc_html_e( 'Name', 'zorderz' ); ?> <input type="text" name="<?php echo esc_attr( $f ); ?>[label]" value="<?php echo esc_attr( $t['label'] ); ?>" maxlength="60" class="regular-text"></label></p>
				<p>
					<?php foreach ( $people as $p ) : ?>
					<label style="display:inline-block;margin:0 14px 4px 0"><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[people][]" value="<?php echo (int) $p['id']; ?>" <?php checked( in_array( $p['id'], $t['people'], true ) ); ?>> <?php echo esc_html( $p['name'] ); ?></label>
					<?php endforeach; ?>
					<?php foreach ( array_diff( $t['people'], $listing ) as $gone ) : // somebody who is on no list any more stays until they are taken off here ?>
					<?php $u = get_userdata( $gone ); ?>
					<label style="display:inline-block;margin:0 14px 4px 0"><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[people][]" value="<?php echo (int) $gone; ?>" checked> <?php echo esc_html( $u ? $u->display_name : sprintf( /* translators: %d: a user's number */ __( 'User %d', 'zorderz' ), $gone ) ); ?></label>
					<?php endforeach; ?>
				</p>
				<?php if ( $can ) : ?>
				<p><label><?php esc_html_e( 'And everybody Team Roles marks Can for', 'zorderz' ); ?>
					<select name="<?php echo esc_attr( $f ); ?>[can]" style="max-width:100%"><option value=""><?php esc_html_e( '(nothing)', 'zorderz' ); ?></option>
						<?php foreach ( $can + ( '' !== $t['can'] ? array( $t['can'] => $t['can'] ) : array() ) as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $t['can'], (string) $k ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></label></p>
				<?php endif; ?>
				<p><label><?php esc_html_e( 'Initials', 'zorderz' ); ?> <input type="text" name="<?php echo esc_attr( $f ); ?>[codes]" value="<?php echo esc_attr( implode( ', ', $t['codes'] ) ); ?>" class="regular-text"></label><br>
					<span class="description"><?php esc_html_e( 'Only for somebody who is not in the list: the initials that stand on their estimates.', 'zorderz' ); ?></span></p>
				<?php if ( '' !== $t['key'] ) : ?>
				<p><label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[remove]" value="1"> <?php esc_html_e( 'Remove this team', 'zorderz' ); ?></label></p>
				<?php endif; ?>
			</fieldset>
			<?php endforeach; ?>
			<p><label><input type="checkbox" name="zjob_teams_see" value="1" <?php checked( ZJOB_Part_Teams::sees_on() ); ?>> <?php esc_html_e( 'Somebody on a team may open every Project of the team', 'zorderz' ); ?></label><br>
				<span class="description"><?php esc_html_e( 'Off by default: a team\'s button then shows only what they can open anyway. When on, they read the work of the team\'s Projects, whatever their role. Never the amounts, and it gives no button that changes anything.', 'zorderz' ); ?></span></p>
			<p><?php esc_html_e( 'A drawing or a note on a photo that is shared with "This Project\'s people" is seen by', 'zorderz' ); ?><br>
				<label><input type="radio" name="zjob_marks_for" value="people" <?php checked( 'people', $marks ); ?>> <?php esc_html_e( 'the people confirmed on the Project', 'zorderz' ); ?></label><br>
				<label><input type="radio" name="zjob_marks_for" value="open" <?php checked( 'open', $marks ); ?>> <?php esc_html_e( 'everybody who may open the Project', 'zorderz' ); ?></label></p>
			<p><button type="submit" name="zjob_people_save" value="1" class="button button-primary"><?php esc_html_e( 'Save teams', 'zorderz' ); ?></button></p>
		</form>
		<?php
	}
}
