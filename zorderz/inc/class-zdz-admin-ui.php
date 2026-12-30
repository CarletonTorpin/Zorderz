<?php
/**
 * Admin interface for per-user app permissions
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Admin_UI {

	public function __construct() {
		add_action( 'show_user_profile', [ $this, 'render_app_permissions' ] );
		add_action( 'edit_user_profile', [ $this, 'render_app_permissions' ] );
		add_action( 'personal_options_update', [ $this, 'save_app_permissions' ] );
		add_action( 'edit_user_profile_update', [ $this, 'save_app_permissions' ] );
		add_filter( 'rest_pre_insert_user', [ __CLASS__, 'own_address_is_confirmed' ], 10, 2 );
	}

	/**
	 * WordPress asks for a confirmation when somebody changes their own e-mail address on the profile page, but not when
	 * the same change comes as a REST request. The address says whose mailbox and calendar the site reads for an account,
	 * so without the right to edit people it is changed on the profile page only, where its owner has to confirm it.
	 *
	 * @param object|WP_Error  $user    The account as it is about to be saved (ID, user_email, …).
	 * @param WP_REST_Request  $request The request.
	 * @return object|WP_Error
	 */
	public static function own_address_is_confirmed( $user, $request = null ) {
		if ( ! is_object( $user ) || is_wp_error( $user ) || empty( $user->ID ) || ! isset( $user->user_email )
			|| current_user_can( 'edit_users' ) || current_user_can( 'manage_options' ) ) {
			return $user;
		}
		$now = get_userdata( (int) $user->ID );
		if ( $now && 0 === strcasecmp( trim( (string) $now->user_email ), trim( (string) $user->user_email ) ) ) {
			return $user;
		}
		return new WP_Error( 'zdz_email_unconfirmed', __( 'Change your email address on your profile page: WordPress sends a confirmation to the new address first.', 'zorderz' ), array( 'status' => 403 ) );
	}

	public function render_app_permissions( $user ) {
		if ( ! current_user_can( 'edit_users' ) ) {
			return;
		}

		$allowed_apps = get_user_meta( $user->ID, 'zdz_allowed_apps', true );
		if ( ! is_array( $allowed_apps ) ) {
			$allowed_apps = [];
		}

		$all_apps  = class_exists( 'ZDZ_Plugin_API' ) ? ZDZ_Plugin_API::get_instance()->get_all_apps() : [];
		$app_names = $all_apps ? ZDZ_Plugin_API::get_instance()->app_names() : [];

		wp_nonce_field( 'zdz_save_app_permissions', 'zdz_app_permissions_nonce' );
		?>
		<h3><?php esc_html_e( 'Zorderz App Permissions', 'zorderz' ); ?></h3>
		<table class="form-table">
			<tr>
				<th><label><?php esc_html_e( 'Allowed Apps', 'zorderz' ); ?></label></th>
				<td>
					<?php if ( class_exists( 'ZDZ_User_Roles' ) && ZDZ_User_Roles::is_admin_role( $user->roles[0] ?? '' ) ) : ?>
						<p><em><?php esc_html_e( 'All Apps (Administrator)', 'zorderz' ); ?></em></p>
					<?php else : ?>
						<?php if ( empty( $all_apps ) ) : ?>
							<p><?php esc_html_e( 'No apps registered.', 'zorderz' ); ?></p>
						<?php else : ?>
							<?php foreach ( $all_apps as $app_id => $app ) :
								$checked = in_array( $app_id, $allowed_apps, true ) ? 'checked' : '';
							?>
								<label style="display:block; margin-bottom:5px;">
									<input type="checkbox" name="zdz_allowed_apps[]" value="<?php echo esc_attr( $app_id ); ?>" <?php echo $checked; ?>>
									<?php echo esc_html( $app_names[ $app_id ] ?? $app_id ); ?>
								</label>
							<?php endforeach; ?>
						<?php endif; ?>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<?php // -- Data Permissions (per-user override of role defaults) -- ?>
		<?php if ( class_exists( 'ZDZ_Data_Permissions' ) ) : ?>
		<h3><?php esc_html_e( 'Zorderz Data Permissions', 'zorderz' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Override role-based defaults for data access across all apps. "Default" follows the person\'s role.', 'zorderz' ); ?></p>
		<table class="form-table">
		<?php
			$dp_overrides = get_user_meta( $user->ID, 'zdz_data_permissions', true );
			if ( ! is_array( $dp_overrides ) ) $dp_overrides = [];
			$user_role = $user->roles[0] ?? 'subscriber';
			$role_defaults = ZDZ_Data_Permissions::role_defaults( (string) $user_role );
			$dp_labels = [
				'view_company_revenue'      => 'Company Revenue Figures',
				'view_others_data'          => 'Other Employees\' Data',
				'view_own_commission'       => 'Own Commission Details',
				'view_others_commissions'   => 'Others\' Commission Details',
				'run_commission_calculation' => 'Run Commission Calculations',
				'edit_cogs_catalog'         => 'Edit COGS Catalog',
				'view_commission_audit_trail'=> 'Commission Audit Trail',
				'access_web_research'       => 'Web Research Queries',
				'access_deep_research'      => 'Deep Research Queries',
				'upload_to_knowledge_vault' => 'Knowledge Vault Uploads',
				'lead_crew'                 => 'Crew Lead - assign work to & oversee a crew',
				'handoff_jobs'              => 'Hand off job components to another person',
				'view_team_projects'        => 'Every Project\'s basic info (customer, sizes, photos, notes; never amounts)',
			];
			foreach ( ZDZ_Data_Permissions::ALL_KEYS as $dp_key ) :
				$current  = $dp_overrides[ $dp_key ] ?? 'default';
				$role_val = $role_defaults[ $dp_key ] ?? 'deny';
		?>
		<tr>
			<th><label for="zdz_dp_<?php echo esc_attr( $dp_key ); ?>"><?php
				echo esc_html( $dp_labels[ $dp_key ] ?? $dp_key );
			?></label></th>
			<td>
				<select name="zdz_data_permissions[<?php echo esc_attr( $dp_key ); ?>]"
						id="zdz_dp_<?php echo esc_attr( $dp_key ); ?>">
					<option value="default" <?php selected( $current, 'default' ); ?>>
						Default (<?php echo esc_html( ucfirst( $role_val ) ); ?>)
					</option>
					<option value="allow" <?php selected( $current, 'allow' ); ?>>Allow</option>
					<option value="deny" <?php selected( $current, 'deny' ); ?>>Deny</option>
				</select>
			</td>
		</tr>
		<?php endforeach; ?>
		</table>
		<?php endif; ?>

		<?php // -- Crew (hierarchy) - who this person leads -- ?>
		<?php if ( class_exists( 'ZDZ_Hierarchy' ) ) :
			// A user can be given a crew when they are (or can be) a Crew Lead.
			// We show the picker whenever the resolved lead_crew cap is allow, OR
			// they are admin, OR they already have a crew - so an admin can build
			// the relationship right here on the profile screen.
			$is_lead_capable = ZDZ_Hierarchy::is_crew_lead( (int) $user->ID );
			$existing_crew   = ZDZ_Hierarchy::get_crew( (int) $user->ID );
			$reports_to      = ZDZ_Hierarchy::get_lead( (int) $user->ID );
			if ( $is_lead_capable || ! empty( $existing_crew ) ) :
				// Candidate crew members = every other app-capable user (exclude self,
				// exclude admins/owners - you don't put an owner in someone's crew).
				$candidates = get_users( [
					'fields'  => [ 'ID', 'display_name' ],
					'number'  => 500,
					'orderby' => 'display_name',
					'order'   => 'ASC',
				] );
		?>
		<h3><?php esc_html_e( 'Zorderz Crew (who this person leads)', 'zorderz' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Select the people this Crew Lead is in charge of. They can assign work to, check in on, and manage the work of everyone in their crew. Requires the "Crew Lead" data permission above (set it to Allow to enable).', 'zorderz' ); ?></p>
		<?php // Hidden marker so a fully-deselected list still clears the crew on save. ?>
		<input type="hidden" name="zdz_crew_present" value="1" />
		<table class="form-table">
			<tr>
				<th><label for="zdz_crew_members"><?php esc_html_e( 'Crew Members', 'zorderz' ); ?></label></th>
				<td>
					<select name="zdz_crew_members[]" id="zdz_crew_members" multiple size="8" style="min-width:280px;">
					<?php foreach ( $candidates as $cand ) :
						$cid = (int) $cand->ID;
						if ( $cid === (int) $user->ID ) { continue; } // never yourself
						if ( class_exists( 'ZDZ_User_Roles' ) ) {
							$c_user = get_userdata( $cid );
							$c_role = $c_user ? ( $c_user->roles[0] ?? '' ) : '';
							if ( ZDZ_User_Roles::is_admin_role( $c_role ) ) { continue; } // no owners/admins as crew
						}
						$sel = in_array( $cid, $existing_crew, true ) ? 'selected' : '';
					?>
						<option value="<?php echo esc_attr( $cid ); ?>" <?php echo $sel; ?>>
							<?php echo esc_html( $cand->display_name ); ?>
						</option>
					<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Ctrl/Cmd-click to select multiple. A person can report to only one Crew Lead - assigning them here moves them.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<?php if ( $reports_to ) :
				$lead_user = get_userdata( $reports_to ); ?>
			<tr>
				<th><?php esc_html_e( 'Reports to', 'zorderz' ); ?></th>
				<td><em><?php echo esc_html( $lead_user ? $lead_user->display_name : ( '#' . $reports_to ) ); ?></em>
				<p class="description"><?php esc_html_e( 'This user is currently a member of the above person\'s crew.', 'zorderz' ); ?></p></td>
			</tr>
			<?php endif; ?>
		</table>
		<?php
			endif; // lead-capable
		endif; // ZDZ_Hierarchy exists
		?>

		<?php // -- Extended profile fields for cross-app use, shown for all roles -- ?>
		<h3><?php esc_html_e( 'Zorderz Profile', 'zorderz' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Leads, Estimates, and the other apps read these.', 'zorderz' ); ?></p>
		<table class="form-table">
			<?php self::code_fields( (int) $user->ID ); ?>
			<tr>
				<th><label for="zdz_user_phone"><?php esc_html_e( 'Phone Number', 'zorderz' ); ?></label></th>
				<td>
					<input type="tel" id="zdz_user_phone" name="zdz_user_phone"
						value="<?php echo esc_attr( get_user_meta( $user->ID, 'zdz_user_phone', true ) ); ?>"
						class="regular-text" placeholder="e.g. 555-555-0100" />
					<p class="description"><?php esc_html_e( 'Direct phone number for this user. Used in email sign-offs and lead contact cards.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_user_email_name"><?php esc_html_e( 'Email Sign-Off Name', 'zorderz' ); ?></label></th>
				<td>
					<input type="text" id="zdz_user_email_name" name="zdz_user_email_name"
						value="<?php echo esc_attr( get_user_meta( $user->ID, 'zdz_user_email_name', true ) ); ?>"
						class="regular-text" placeholder="<?php echo esc_attr( $user->display_name ); ?>" />
					<p class="description"><?php esc_html_e( 'How this person signs off emails: a first name, a full name, or a name plus role. Defaults to their display name if left empty.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_user_territories"><?php esc_html_e( 'Territories', 'zorderz' ); ?></label></th>
				<td>
					<input type="text" id="zdz_user_territories" name="zdz_user_territories"
						value="<?php echo esc_attr( implode( ', ', (array) ( get_user_meta( $user->ID, 'zdz_user_territories', true ) ?: [] ) ) ); ?>"
						class="regular-text" placeholder="e.g. NORTH, EAST, WEST" />
					<p class="description"><?php esc_html_e( 'Comma-separated territory codes this person covers. Leads shows them their own.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<?php
			// Backup sign-in addresses: other addresses this person may type on the sign-in screen. A sign-in code goes
			// to the address that was typed, so an address at another mail service is the way in when the work mailbox
			// is down. Only the person who manages sign-in routes changes them (Zorderz → Sign-in routes); before anyone
			// has been named, an administrator. Never for the shared device or an account in Privacy View.
			$zdz_sr_gets = ! class_exists( 'ZDZ_Signin_Routes' ) || ZDZ_Signin_Routes::gets_routes( (int) $user->ID );
			$zdz_sr_can  = class_exists( 'ZDZ_Signin_Routes' ) && $zdz_sr_gets && ZDZ_Signin_Routes::may_edit_addresses( (int) get_current_user_id() );
			?>
			<tr>
				<th><label for="zdz_login_aliases"><?php esc_html_e( 'Backup sign-in addresses', 'zorderz' ); ?></label></th>
				<td>
					<input type="text" id="zdz_login_aliases" name="zdz_login_aliases"
						value="<?php echo esc_attr( implode( ', ', (array) ( get_user_meta( $user->ID, 'zdz_login_aliases', true ) ?: [] ) ) ); ?>"
						class="regular-text" placeholder="<?php esc_attr_e( 'e.g. a personal, non-work address', 'zorderz' ); ?>" <?php disabled( ! $zdz_sr_can ); ?> />
					<p class="description"><?php
					if ( ! $zdz_sr_gets ) {
						esc_html_e( 'The shared device and an account in Privacy View get no backup sign-in.', 'zorderz' );
					} elseif ( ! $zdz_sr_can ) {
						esc_html_e( 'Only the person who manages sign-in routes changes these (Zorderz → Sign-in routes).', 'zorderz' );
					} else {
						esc_html_e( 'Other addresses this person may type on the sign-in screen, comma-separated. The sign-in code is sent to the address that was typed, so an address at a different mail service gets them in when the work mailbox is down. Also for a mail alias of the same mailbox (a shared inbox). An address already used by another account (to sign in, or as a backup) is refused, and named after you save.', 'zorderz' );
					}
					?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * The two rows of a person's codes: their salesperson code, and one more for somebody whose invoices or jobs carry two.
	 * Jobs, the chat, and Commission read both; Leads and what asks ZDZ_Salesperson_Code::get() read the first (Leads the
	 * second one where the first is empty). Capital or small makes no difference. The code that is printed on estimates and
	 * shown on the person's badge is a third one, with a field of its own.
	 */
	public static function code_fields( int $user_id ): void {
		$first  = class_exists( 'ZDZ_Salesperson_Code' ) ? ZDZ_Salesperson_Code::profile( $user_id ) : '';
		$second = (string) get_user_meta( $user_id, 'zdz_salesperson_initials', true );
		?>
			<tr>
				<th><label for="zdz_profile_salesperson_code"><?php esc_html_e( 'Salesperson Code', 'zorderz' ); ?></label></th>
				<td>
					<input type="text" id="zdz_profile_salesperson_code" name="zdz_profile_salesperson_code"
						value="<?php echo esc_attr( $first ); ?>"
						class="regular-text" maxlength="10" placeholder="<?php esc_attr_e( 'e.g. AB', 'zorderz' ); ?>" />
					<p class="description"><?php esc_html_e( 'The code this person\'s work carries. Jobs, Leads, and the chat tell by it which jobs, lead searches, and invoices are theirs, and Commission counts it on an invoice where its settings say so. Two to four letters work everywhere; capital or small makes no difference.', 'zorderz' ); ?></p>
					<p class="description"><?php esc_html_e( 'The code printed on their estimates and shown on their badge is another one: "Initials" on Zorderz → User Management.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_salesperson_initials"><?php esc_html_e( 'Second salesperson code', 'zorderz' ); ?></label></th>
				<td>
					<input type="text" id="zdz_salesperson_initials" name="zdz_salesperson_initials"
						value="<?php echo esc_attr( $second ); ?>"
						class="regular-text" maxlength="8" />
					<p class="description"><?php esc_html_e( 'Only for somebody whose invoices or jobs carry another code as well, an older one for example. Jobs, the chat, and Commission count it beside the one above; Leads uses it only when the one above is empty. Leave it empty otherwise.', 'zorderz' ); ?></p>
					<?php if ( '' === $first && '' !== $second ) : ?>
						<p class="description"><?php esc_html_e( 'The field above is empty, so this is the one that counts for this person.', 'zorderz' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		<?php
	}

	public function save_app_permissions( $user_id ) {
		// Mirror render_app_permissions(): these fields are only ever shown to someone who can
		// edit OTHER users. WordPress grants 'edit_user' to everyone for their own profile, so
		// that check alone let a staff member (a) wipe their own app grants just by saving their
		// profile, and (b) post their own app grants and data-permission overrides.
		if ( ! current_user_can( 'edit_users' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		// The nonce is emitted with the section, so it is required: no nonce means the section
		// was not on the submitted form, and nothing here may change.
		if ( ! isset( $_POST['zdz_app_permissions_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['zdz_app_permissions_nonce'] ) ), 'zdz_save_app_permissions' ) ) {
			return;
		}

		// Initials (a team membership), territories, apps and data permissions (view_company_revenue included) are an
		// administrator's to set, never one's own: this handler also runs on personal_options_update. The check above
		// already returns for anyone who cannot edit other users; this second one keeps these fields closed if that
		// gate is ever loosened to let a person save their own phone, e-mail name or login aliases.
		$can_manage = current_user_can( 'edit_users' ) || current_user_can( 'manage_options' );

		// The second salesperson code, for every role. It is kept as typed; whoever reads it takes capital and small letters alike.
		if ( $can_manage && isset( $_POST['zdz_salesperson_initials'] ) ) {
			$raw   = wp_unslash( (string) $_POST['zdz_salesperson_initials'] );
			$clean = preg_replace( '/[^\p{L}\p{N}]/u', '', $raw ) ?? '';
			$clean = substr( $clean, 0, 8 );
			update_user_meta( $user_id, 'zdz_salesperson_initials', $clean );
		}

		// Extended profile fields for cross-app use.
		if ( $can_manage && isset( $_POST['zdz_profile_salesperson_code'] ) && class_exists( 'ZDZ_Salesperson_Code' ) ) {
			ZDZ_Salesperson_Code::save_profile( (int) $user_id, sanitize_text_field( wp_unslash( $_POST['zdz_profile_salesperson_code'] ) ) );
		}

		if ( isset( $_POST['zdz_user_phone'] ) ) {
			$phone = sanitize_text_field( wp_unslash( $_POST['zdz_user_phone'] ) );
			// Strip everything except digits, dashes, parens, plus, spaces
			$phone = preg_replace( '/[^\d\-\+\(\)\s]/', '', $phone );
			update_user_meta( $user_id, 'zdz_user_phone', $phone );
		}

		if ( isset( $_POST['zdz_user_email_name'] ) ) {
			$email_name = sanitize_text_field( wp_unslash( $_POST['zdz_user_email_name'] ) );
			update_user_meta( $user_id, 'zdz_user_email_name', $email_name );
		}

		if ( $can_manage && isset( $_POST['zdz_user_territories'] ) ) {
			$raw_territories = sanitize_text_field( wp_unslash( $_POST['zdz_user_territories'] ) );
			// Parse comma-separated codes into an array, trim each
			$territories = array_filter( array_map( 'trim', explode( ',', $raw_territories ) ) );
			// Uppercase and limit to valid code format
			$territories = array_map( function( $t ) {
				return substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $t ) ), 0, 10 );
			}, $territories );
			update_user_meta( $user_id, 'zdz_user_territories', array_values( array_unique( $territories ) ) );
		}

		// Backup sign-in addresses: saved for ALL roles (admins included) — this runs
		// BEFORE the admin-role early-return below so an owner/admin can also carry
		// one. Only the person who manages sign-in routes saves them (before anyone has
		// been named: an administrator), never the account itself, and never under View As
		// or in Demo Mode: ZDZ_Signin_Routes::save_addresses() decides. Each entry must be a
		// valid email that is not this account's own address, another account's sign-in
		// address or another person's backup address; an entry that is refused is not
		// stored and is named in a notice with its reason.
		if ( isset( $_POST['zdz_login_aliases'] ) && class_exists( 'ZDZ_Signin_Routes' ) ) {
			$refused = ZDZ_Signin_Routes::save_addresses( (int) get_current_user_id(), (int) $user_id, sanitize_text_field( wp_unslash( $_POST['zdz_login_aliases'] ) ) );
			if ( is_array( $refused ) ) {
				ZDZ_Signin_Routes::remember_refused( $refused );
			}
		}

		// -- Save the Crew (hierarchy). This is intentionally saved for
		// ALL roles (admins included, since an admin could hypothetically lead a
		// crew) - the picker only renders for lead-capable users, and set_crew()
		// re-guards the actor + validates every member id. We only touch crew meta
		// when the field is present (i.e. the section was rendered), so saving an
		// unrelated profile tab never clears a crew.
		if ( isset( $_POST['zdz_crew_members'] ) && class_exists( 'ZDZ_Hierarchy' ) ) {
			$raw_crew = wp_unslash( $_POST['zdz_crew_members'] );
			$member_ids = is_array( $raw_crew ) ? array_map( 'intval', $raw_crew ) : [];
			ZDZ_Hierarchy::set_crew( (int) $user_id, $member_ids, get_current_user_id() );
		} elseif ( class_exists( 'ZDZ_Hierarchy' ) && isset( $_POST['zdz_crew_present'] ) ) {
			// The section rendered but nothing was selected -> clear the crew.
			ZDZ_Hierarchy::set_crew( (int) $user_id, [], get_current_user_id() );
		}

		if ( ! $can_manage ) {
			return; // apps and data permissions are an administrator's to set, never one's own
		}

		$user = get_userdata( $user_id );
		if ( class_exists( 'ZDZ_User_Roles' ) && ZDZ_User_Roles::is_admin_role( $user->roles[0] ?? '' ) ) {
			return; // Admin-level roles have all apps, don't save specific meta to override
		}

		$apps = isset( $_POST['zdz_allowed_apps'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['zdz_allowed_apps'] ) ) : [];
		update_user_meta( $user_id, 'zdz_allowed_apps', $apps );

		// Save data permissions overrides
		if ( isset( $_POST['zdz_data_permissions'] ) && is_array( $_POST['zdz_data_permissions'] ) && class_exists( 'ZDZ_Data_Permissions' ) ) {
			$raw_perms   = wp_unslash( $_POST['zdz_data_permissions'] );
			$clean_perms = [];
			$valid_vals  = [ 'default', 'allow', 'deny' ];
			foreach ( ZDZ_Data_Permissions::ALL_KEYS as $key ) {
				$val = $raw_perms[ $key ] ?? 'default';
				$clean_perms[ $key ] = in_array( $val, $valid_vals, true ) ? $val : 'default';
			}
			update_user_meta( $user_id, 'zdz_data_permissions', $clean_perms );
		}
	}
}

new ZDZ_Admin_UI();
