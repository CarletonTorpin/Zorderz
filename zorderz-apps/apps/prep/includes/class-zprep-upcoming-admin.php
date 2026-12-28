<?php
/**
 * ZPREP_Upcoming_Admin — "Upcoming production" on Prep's settings page: who sees it, the days the shop works, and the prep
 * sheets (what each is for, when it must be ready, what is printed on it, who can prepare it).
 *
 * It writes the options ZPREP_Upcoming reads, which an Identity Pack may write too; each value is held to what the reader
 * holds it to. A form of its own: saving it changes nothing else on the page. A sheet whose name is emptied is removed;
 * without any, each kind of work has one plain sheet.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Upcoming_Admin {

	const ACTION = 'zprep_upcoming_save';

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	/**
	 * What the form says, as option => value. PURE.
	 *
	 * @param array $in audience, days[], hidden[], sheets[] (each with its lists as text).
	 */
	public static function read( array $in ): array {
		$sheets = array();
		$taken  = array();
		$rows   = is_array( $in['sheets'] ?? null ) ? $in['sheets'] : array();
		foreach ( $rows as $s ) { // a sheet that has a key keeps it, whatever a new one is called
			$taken[ is_array( $s ) ? (string) ( $s['key'] ?? '' ) : '' ] = true;
		}
		foreach ( $rows as $s ) {
			if ( ! is_array( $s ) || '' === trim( (string) ( $s['label'] ?? '' ) ) ) {
				continue;
			}
			$key = trim( (string) ( $s['key'] ?? '' ) );
			if ( '' === $key ) {
				$base = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s['label'] ) ), '-' );
				$base = '' !== $base ? substr( $base, 0, 40 ) : 'sheet';
				$key  = $base;
				for ( $n = 2; isset( $taken[ $key ] ); $n++ ) {
					$key = $base . '-' . $n;
				}
				$taken[ $key ] = true;
			}
			$lines = static function ( string $k ) use ( $s ): array { return array_values( array_filter( array_map( 'trim', (array) preg_split( '/\r\n|\r|\n/', (string) ( $s[ $k ] ?? '' ) ) ), 'strlen' ) ); };
			$words = static function ( string $k ) use ( $s ): array { return array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $s[ $k ] ?? '' ) ) ), 'strlen' ) ); };
			$c     = ZPREP_Upcoming::clean_sheet( array(
				'key'         => $key,
				'label'       => $s['label'],
				'kinds'       => is_array( $s['kinds'] ?? null ) ? $s['kinds'] : $words( 'kinds' ),
				'words'       => $words( 'words' ),
				'lead_days'   => $s['lead_days'] ?? 0,
				'capacity'    => $s['capacity'] ?? null,
				'steps'       => $lines( 'steps' ),
				'fields'      => $lines( 'fields' ),
				'unit'        => $s['unit'] ?? '',
				'unit_fields' => $words( 'unit_fields' ),
				'abilities'   => $words( 'abilities' ),
			) );
			if ( $c && count( $sheets ) < ZPREP_Upcoming::MAX_SHEETS ) {
				$sheets[] = $c;
			}
		}
		$days = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $in['days'] ?? array() ) ), static function ( $d ) { return $d >= 1 && $d <= 7; } ) ) );
		sort( $days );
		return array(
			ZPREP_Upcoming::SHEETS_OPT   => $sheets,
			ZPREP_Upcoming::DAYS_OPT     => 7 === count( $days ) ? array() : $days, // every day is what Core does
			ZPREP_Upcoming::AUDIENCE_OPT => ZPREP_Upcoming::audience( (string) ( $in['audience'] ?? 'prep' ) ),
			ZPREP_Upcoming::HIDDEN_OPT   => ZPREP_Upcoming::hidden_roles( $in['hidden'] ?? array() ),
		);
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$in = isset( $_POST['zprep_up'] ) && is_array( $_POST['zprep_up'] ) ? wp_unslash( $_POST['zprep_up'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is cleaned in read(), by the rules of its reader.
		$set = self::read( $in );
		update_option( ZPREP_Upcoming::SHEETS_OPT, $set[ ZPREP_Upcoming::SHEETS_OPT ], false );
		update_option( ZPREP_Upcoming::DAYS_OPT, $set[ ZPREP_Upcoming::DAYS_OPT ], false );
		update_option( ZPREP_Upcoming::AUDIENCE_OPT, $set[ ZPREP_Upcoming::AUDIENCE_OPT ], false );
		update_option( ZPREP_Upcoming::HIDDEN_OPT, $set[ ZPREP_Upcoming::HIDDEN_OPT ], false );
		wp_safe_redirect( add_query_arg( array( 'page' => ZPREP_Admin::PAGE, 'zprep_up_saved' => 1 ), admin_url( 'admin.php' ) ) . '#zprep-upcoming' );
		exit;
	}

	/** The kinds of work the Jobs app has: slug => name. */
	private static function kinds(): array {
		return function_exists( 'zjob_components' ) ? (array) zjob_components() : array();
	}

	/** The abilities Team Roles knows, for the boxes to suggest: key => name. */
	private static function abilities(): array {
		$out = array();
		foreach ( (array) apply_filters( 'zdz_abilities', array(), array() ) as $a ) {
			if ( ! is_array( $a ) ) {
				continue;
			}
			foreach ( ! empty( $a['roles'] ) ? (array) $a['roles'] : array( array( 'key' => $a['key'] ?? '', 'label' => '' ) ) as $r ) {
				if ( '' !== (string) ( $r['key'] ?? '' ) ) {
					$out[ (string) $r['key'] ] = trim( (string) ( $a['label'] ?? '' ) . ' ' . (string) ( $r['label'] ?? '' ) );
				}
			}
		}
		return $out;
	}

	private static function sheet_box( int $i, ?array $s, array $kinds ): void {
		$n    = 'zprep_up[sheets][' . $i . ']';
		$get  = static function ( string $k ) use ( $s ) { return $s[ $k ] ?? ''; };
		$list = static function ( string $k, string $glue ) use ( $s ): string { return implode( $glue, (array) ( $s[ $k ] ?? array() ) ); };
		$row  = static function ( string $key, string $label, string $html, string $says = '' ) use ( $i ): void {
			echo '<tr><th><label for="' . esc_attr( "zprep-up-$i-$key" ) . '">' . esc_html( $label ) . '</label></th><td>' . $html . ( '' !== $says ? '<p class="description">' . esc_html( $says ) . '</p>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html is built below from escaped parts.
		};
		$text = static function ( string $key, string $value, string $more = 'class="large-text"' ) use ( $n, $i ): string {
			return '<input type="text" id="' . esc_attr( "zprep-up-$i-$key" ) . '" name="' . esc_attr( $n . '[' . $key . ']' ) . '" value="' . esc_attr( $value ) . '" ' . $more . '>';
		};
		$area = static function ( string $key, string $value ) use ( $n, $i ): string {
			return '<textarea rows="3" class="large-text" id="' . esc_attr( "zprep-up-$i-$key" ) . '" name="' . esc_attr( $n . '[' . $key . ']' ) . '">' . esc_textarea( $value ) . '</textarea>';
		};
		?>
		<details class="zprep-up-set" style="margin:8px 0;padding:8px 12px;border:1px solid #c3c4c7;background:#fff;"<?php echo $s ? '' : ' open'; ?>>
			<summary><strong><?php echo esc_html( $s ? (string) $s['label'] : __( 'Add a sheet', 'zorderz' ) ); ?></strong></summary>
			<input type="hidden" name="<?php echo esc_attr( $n ); ?>[key]" value="<?php echo esc_attr( (string) $get( 'key' ) ); ?>">
			<table class="form-table">
				<?php
				$row( 'label', __( 'Name', 'zorderz' ), $text( 'label', (string) $get( 'label' ), 'class="regular-text" maxlength="80"' ), $s ? __( 'Empty it to remove the sheet.', 'zorderz' ) : '' );
				$known = $kinds + array_combine( (array) ( $s['kinds'] ?? array() ), (array) ( $s['kinds'] ?? array() ) );
				if ( $kinds ) {
					$html = '';
					foreach ( $known as $k => $label ) {
						$html .= '<label style="margin-right:12px;display:inline-block;"><input type="checkbox" name="' . esc_attr( $n . '[kinds][]' ) . '" value="' . esc_attr( (string) $k ) . '"' . ( in_array( (string) $k, (array) ( $s['kinds'] ?? array() ), true ) ? ' checked' : '' ) . '> ' . esc_html( (string) $label ) . '</label>';
					}
					$row( 'kinds', __( 'For these kinds of work', 'zorderz' ), $html );
				} else {
					$row( 'kinds', __( 'For these kinds of work', 'zorderz' ), $text( 'kinds', $list( 'kinds', ', ' ) ), __( 'The keys of the kinds, with commas between them.', 'zorderz' ) );
				}
				$row( 'words', __( 'Only when a line names', 'zorderz' ), $text( 'words', $list( 'words', ', ' ) ), __( 'Optional: words with commas between them. A sheet with words is offered when a sold line holds one of them.', 'zorderz' ) );
				$row( 'lead_days', __( 'Ready before the install', 'zorderz' ), '<input type="number" min="0" max="30" class="small-text" id="' . esc_attr( "zprep-up-$i-lead_days" ) . '" name="' . esc_attr( $n . '[lead_days]' ) . '" value="' . esc_attr( (string) (int) $get( 'lead_days' ) ) . '"> ' . esc_html__( 'working days', 'zorderz' ) );
				$row( 'capacity', __( 'Most in one day', 'zorderz' ), '<input type="number" min="0" class="small-text" id="' . esc_attr( "zprep-up-$i-capacity" ) . '" name="' . esc_attr( $n . '[capacity]' ) . '" value="' . esc_attr( (string) $get( 'capacity' ) ) . '"> ' . esc_html__( 'jobs. Empty: no limit.', 'zorderz' ) );
				$row( 'steps', __( 'Steps printed on it', 'zorderz' ), $area( 'steps', $list( 'steps', "\n" ) ), __( 'One per line.', 'zorderz' ) );
				$row( 'fields', __( 'Boxes to fill in for the job', 'zorderz' ), $area( 'fields', $list( 'fields', "\n" ) ), __( 'One per line, such as "Color".', 'zorderz' ) );
				$row( 'unit', __( 'What one piece is called', 'zorderz' ), $text( 'unit', (string) $get( 'unit' ), 'class="regular-text" maxlength="40"' ) );
				$row( 'unit_fields', __( 'Boxes to fill in for each piece', 'zorderz' ), $text( 'unit_fields', $list( 'unit_fields', ', ' ) ), __( 'With commas between them, such as "Where, Width, Height". The sheet then has a row for each piece sold.', 'zorderz' ) );
				$row( 'abilities', __( 'Who can prepare it', 'zorderz' ), $text( 'abilities', $list( 'abilities', ', ' ), 'class="large-text" list="zprep-up-abilities"' ), __( 'Optional: the keys of abilities in Team Roles, with commas between them. The people marked Can or Learning for one of them are offered on the sheet.', 'zorderz' ) );
				?>
			</table>
		</details>
		<?php
	}

	public static function render_section(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wp_locale;
		$raw    = get_option( ZPREP_Upcoming::SHEETS_OPT, array() );
		$sheets = array_values( array_filter( array_map( array( 'ZPREP_Upcoming', 'clean_sheet' ), is_array( $raw ) ? $raw : array() ) ) );
		$days   = ZPREP_Upcoming::working_days();
		$who    = ZPREP_Upcoming::audience( get_option( ZPREP_Upcoming::AUDIENCE_OPT, 'prep' ) );
		$hidden = ZPREP_Upcoming::hidden_roles( get_option( ZPREP_Upcoming::HIDDEN_OPT, array() ) );
		$roles  = class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'get_role_labels' ) ? (array) ZDZ_User_Roles::get_role_labels() : array();
		$roles += array_combine( $hidden, $hidden );
		?>
		<hr>
		<h2 id="zprep-upcoming"><?php esc_html_e( 'Upcoming production', 'zorderz' ); ?></h2>
		<?php if ( isset( $_GET['zprep_up_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says "Saved" after the redirect; nothing is read from the value ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Saved.', 'zorderz' ); ?></p></div>
		<?php endif; ?>
		<p><?php esc_html_e( 'The sold work coming up, listed in Prep with the day each job must be ready and a sheet to print for it. It needs the Jobs app.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<table class="form-table">
				<tr>
					<th><label for="zprep-up-audience"><?php esc_html_e( 'Who sees it', 'zorderz' ); ?></label></th>
					<td>
						<select id="zprep-up-audience" name="zprep_up[audience]">
							<option value="prep" <?php selected( $who, 'prep' ); ?>><?php esc_html_e( 'Everyone who can open Prep', 'zorderz' ); ?></option>
							<option value="admin" <?php selected( $who, 'admin' ); ?>><?php esc_html_e( 'Owners and administrators', 'zorderz' ); ?></option>
						</select>
					</td>
				</tr>
				<?php if ( $roles ) : ?>
				<tr>
					<th><?php esc_html_e( 'Never shown to', 'zorderz' ); ?></th>
					<td>
						<?php foreach ( $roles as $slug => $label ) : ?>
							<label style="margin-right:12px;display:inline-block;"><input type="checkbox" name="zprep_up[hidden][]" value="<?php echo esc_attr( (string) $slug ); ?>"<?php echo in_array( (string) $slug, $hidden, true ) ? ' checked' : ''; ?>> <?php echo esc_html( (string) $label ); ?></label>
						<?php endforeach; ?>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<th><?php esc_html_e( 'The shop works on', 'zorderz' ); ?></th>
					<td>
						<?php for ( $d = 1; $d <= 7; $d++ ) : ?>
							<label style="margin-right:12px;display:inline-block;"><input type="checkbox" name="zprep_up[days][]" value="<?php echo (int) $d; ?>"<?php echo in_array( $d, $days, true ) ? ' checked' : ''; ?>> <?php echo esc_html( is_object( $wp_locale ) ? (string) $wp_locale->get_weekday( $d % 7 ) : gmdate( 'l', strtotime( '2024-01-0' . $d . ' 12:00:00 UTC' ) ) ); ?></label>
						<?php endfor; ?>
						<p class="description"><?php esc_html_e( 'The day a job must be ready is counted back over these days.', 'zorderz' ); ?></p>
					</td>
				</tr>
			</table>
			<h3><?php esc_html_e( 'Prep sheets', 'zorderz' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Without any, each kind of work has one plain sheet, ready on the install day.', 'zorderz' ); ?></p>
			<datalist id="zprep-up-abilities">
				<?php foreach ( self::abilities() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( (string) $key ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</datalist>
			<?php
			$kinds = self::kinds();
			foreach ( $sheets as $i => $s ) {
				self::sheet_box( $i, $s, $kinds );
			}
			if ( count( $sheets ) < ZPREP_Upcoming::MAX_SHEETS ) {
				self::sheet_box( count( $sheets ), null, $kinds );
			}
			submit_button( __( 'Save upcoming production', 'zorderz' ) );
			?>
		</form>
		<?php
	}
}
