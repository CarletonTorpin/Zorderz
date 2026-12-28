<?php
/**
 * ZJOB_Admin_People — who does what around a Project, on Settings → Zorderz Jobs:
 *
 *   WHO DOES THE NEXT STEP (option zjob_step_owners, read by ZJOB_My_Next)
 *       { cut: [user ids], order: [...], office: [...], roles: { cut: [role slugs], ... } }
 *       people, or everybody with a role, so that somebody new has the step from their first day. A step nobody chose
 *       for goes on as it always did: shop prep to the production role, orders and the office to whoever checks and
 *       orders materials.
 *   LOG A REPAIR (options zjob_log_repair, zjob_repair_products, zjob_repair_work; ZJOB_Repair_Log)
 *       the switch, and the business's own two lists: what is repaired, and what is done.
 *   AN ACCEPTED ESTIMATE WITHOUT A SALESPERSON (option zjob_accept_fallback; ZJOB_Accept_Notice)
 *       { codes: [initials], admins: bool }: who hears of it.
 *   ONE CARD FOR A HOUSE (option zjob_group_homes; ZJOB_Project_Homes)
 *
 * The same by an Identity Pack: flows.yml `steps.<step>.who`; rules.yml `jobs.log_repair`,
 * `jobs.accepted_without_salesperson`, `jobs.group_homes` (ZJOB_Pack). A pack names a person by their initials.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Admin_People {

	const FIELD      = 'zjob_people_form';
	const STEPS      = array( 'cut', 'order', 'office' );
	const MAX_PEOPLE = 40; // holders of a role who are looked at

	/** @var array<string,int[]> this request's holders of a role */
	private static $holders = array();

	public static function init(): void {
		add_filter( ZJOB_My_Next::OWNERS_OPTION, array( __CLASS__, 'with_roles' ), 5 );
	}

	public static function flush_memo(): void {
		self::$holders = array();
	}

	/* ── Who does the next step ─────────────────────────────────────────────────────────────────────────── */

	/** The roles a step may be given to: slug => label. Never the shared device's, nor one that is nobody's work. */
	public static function roles(): array {
		$all = class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'get_role_labels' ) ? (array) ZDZ_User_Roles::get_role_labels() : array();
		return array_diff_key( $all, array( 'zdz_general' => 1, 'subscriber' => 1 ) );
	}

	/** @return int[] */
	private static function holders( string $role ): array {
		if ( ! isset( self::$holders[ $role ] ) ) {
			self::$holders[ $role ] = array_map( static function ( $u ) {
				return (int) ( is_object( $u ) ? $u->ID : $u );
			}, (array) get_users( array( 'role__in' => array( $role ), 'fields' => 'ID', 'number' => self::MAX_PEOPLE ) ) );
		}
		return self::$holders[ $role ];
	}

	/** Filter zjob_step_owners: a step given to a role is everybody's who holds it, beside the people named for it. */
	public static function with_roles( $owners ) {
		$o     = get_option( ZJOB_My_Next::OWNERS_OPTION, array() );
		$roles = is_array( $o ) && is_array( $o['roles'] ?? null ) ? $o['roles'] : array();
		foreach ( is_array( $owners ) ? self::STEPS : array() as $s ) {
			$held = array();
			foreach ( (array) ( $roles[ $s ] ?? array() ) as $role ) {
				$held = array_merge( $held, is_string( $role ) && isset( self::roles()[ $role ] ) ? self::holders( $role ) : array() );
			}
			if ( $held ) {
				$owners[ $s ] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $o[ $s ] ?? array() ) ), $held ) ) );
			}
		}
		return $owners;
	}

	/** One step's choice, checked: { ids, roles }. */
	private static function choice( $ids, $roles ): array {
		return array(
			array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ), array( 'ZJOB_My_Next', 'is_person' ) ) ) ),
			array_values( array_intersect( array_map( 'strval', array_filter( (array) $roles, 'is_scalar' ) ), array_map( 'strval', array_keys( self::roles() ) ) ) ),
		);
	}

	/** The option with these steps set anew: [ step => { ids, roles } ]. Nobody chosen: the step goes on as it always did. */
	private static function owners_with( array $steps ): array {
		$o = get_option( ZJOB_My_Next::OWNERS_OPTION, array() );
		$o = is_array( $o ) ? $o : array();
		foreach ( $steps as $s => $c ) {
			unset( $o[ $s ], $o['roles'][ $s ] );
			if ( $c[0] ) {
				$o[ $s ] = $c[0];
			}
			if ( $c[1] ) {
				$o['roles'][ $s ] = $c[1];
			}
		}
		if ( empty( $o['roles'] ) ) {
			unset( $o['roles'] );
		}
		return $o;
	}

	/** Everybody who may be chosen: [ { id, name, code } ], with whoever is chosen already. */
	private static function people( array $chosen = array() ): array {
		$out = array();
		foreach ( class_exists( 'ZDZ_Party' ) ? (array) ZDZ_Party::selectable_people() : array() as $p ) {
			$id = (int) ( $p['id'] ?? 0 );
			if ( ZJOB_My_Next::is_person( $id ) ) {
				$out[ $id ] = array( 'id' => $id, 'name' => (string) ( $p['name'] ?? '' ), 'code' => ZJOB_Repair_Log::initials( $id ) );
			}
		}
		foreach ( array_diff( array_map( 'intval', $chosen ), array_keys( $out ) ) as $id ) {
			if ( ZJOB_My_Next::is_person( $id ) && get_userdata( $id ) ) {
				$out[ $id ] = array( 'id' => $id, 'name' => self::name( $id ), 'code' => '' );
			}
		}
		return $out;
	}

	private static function name( int $id ): string {
		$u = get_userdata( $id );
		return $u ? (string) $u->display_name : '#' . $id;
	}

	/* ── An Identity Pack ───────────────────────────────────────────────────────────────────────────────── */

	/** Why a true or false was not taken. */
	private static function yes_no(): string {
		return __( 'true or false', 'zorderz' );
	}

	/**
	 * What a pack sets of these: option => value. $refuse( path, why ) is told of what cannot be used; a part the pack
	 * leaves out stays as it is.
	 */
	public static function plan( array $files, callable $refuse ): array {
		$out   = array();
		$steps = is_array( $files['flows']['steps'] ?? null ) ? $files['flows']['steps'] : array();
		$set   = array();
		foreach ( self::STEPS as $s ) {
			if ( ! is_array( $steps[ $s ] ?? null ) || ! array_key_exists( 'who', $steps[ $s ] ) ) {
				continue;
			}
			$ids   = array();
			$roles = array();
			foreach ( (array) $steps[ $s ]['who'] as $ref ) {
				if ( is_string( $ref ) && isset( self::roles()[ $ref ] ) ) {
					$roles[] = $ref;
					continue;
				}
				$p = self::person( $ref );
				if ( $p['id'] > 0 ) {
					$ids[] = $p['id'];
				} else {
					$refuse( 'flows.steps.' . $s . '.who.' . ( is_scalar( $ref ) ? (string) $ref : '?' ), $p['why'] );
				}
			}
			if ( $ids || $roles || ! (array) $steps[ $s ]['who'] ) {
				$set[ $s ] = self::choice( $ids, $roles );
			}
		}
		if ( $set ) {
			$out[ ZJOB_My_Next::OWNERS_OPTION ] = self::owners_with( $set );
		}

		$jobs = is_array( $files['rules']['jobs'] ?? null ) ? $files['rules']['jobs'] : array();
		foreach ( is_array( $jobs['log_repair'] ?? null ) ? $jobs['log_repair'] : array() as $k => $v ) {
			$at = 'rules.jobs.log_repair.' . $k;
			if ( 'on' === $k ) {
				if ( is_bool( $v ) ) {
					$out[ ZJOB_Repair_Log::OPTION ] = $v ? 1 : 0;
				} else {
					$refuse( $at, self::yes_no() );
				}
			} elseif ( 'products' === $k || 'work' === $k ) {
				$list = ZJOB_Repair_Log::clean_list( $v );
				if ( $list || array() === $v ) {
					$out[ 'products' === $k ? ZJOB_Repair_Log::OPT_PRODUCTS : ZJOB_Repair_Log::OPT_WORK ] = $list;
				} else {
					$refuse( $at, __( 'a list of what to choose from', 'zorderz' ) );
				}
			} else {
				$refuse( $at, __( 'it holds on, products and work', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['log_repair'] ) && ! is_array( $jobs['log_repair'] ) ) {
			$refuse( 'rules.jobs.log_repair', __( 'it holds on, products and work', 'zorderz' ) );
		}

		if ( isset( $jobs['accepted_without_salesperson'] ) ) {
			$a      = $jobs['accepted_without_salesperson'];
			$codes  = array();
			$admins = is_array( $a ) ? ( $a['administrators'] ?? true ) : null;
			foreach ( is_array( $a ) ? (array) ( $a['people'] ?? array() ) : array() as $ref ) {
				$p = self::person( $ref );
				if ( $p['id'] > 0 ) {
					$codes[] = ZDZ_Identity_Pack::person_ref( $ref );
				} else {
					$refuse( 'rules.jobs.accepted_without_salesperson.people.' . ( is_scalar( $ref ) ? (string) $ref : '?' ), $p['why'] );
				}
			}
			if ( is_bool( $admins ) && ! array_diff_key( $a, array( 'people' => 1, 'administrators' => 1 ) ) ) {
				$out[ ZJOB_Accept_Notice::OPT_FALLBACK ] = self::fallback( $codes, $admins );
			} else {
				$refuse( 'rules.jobs.accepted_without_salesperson', __( 'it holds people (initials) and administrators (true or false)', 'zorderz' ) );
			}
		}
		if ( isset( $jobs['group_homes'] ) ) {
			if ( is_bool( $jobs['group_homes'] ) ) {
				$out[ ZJOB_Project_Homes::OPT_ON ] = $jobs['group_homes'] ? '1' : '0';
			} else {
				$refuse( 'rules.jobs.group_homes', self::yes_no() );
			}
		}
		return $out;
	}

	/** Whom a pack's initials name here: { id, why }. */
	private static function person( $ref ): array {
		return class_exists( 'ZDZ_Identity_Pack' ) ? ZDZ_Identity_Pack::person_id( $ref, array_column( self::people(), 'id' ) ) : array( 'id' => 0, 'why' => '' );
	}

	/** Who hears of an accepted estimate without a salesperson. Somebody always does. */
	private static function fallback( array $codes, bool $admins ): array {
		$codes = array_values( array_unique( array_filter( array_map( static function ( $c ) {
			return strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', is_scalar( $c ) ? (string) $c : '' ) );
		}, $codes ), 'strlen' ) ) );
		return array( 'codes' => array_slice( $codes, 0, ZJOB_Accept_Notice::MAX_PEOPLE ), 'admins' => $admins || ! $codes );
	}

	/** One of these options in words, for the pack's preview. */
	public static function words( string $opt, $v ): string {
		if ( ZJOB_My_Next::OWNERS_OPTION === $opt ) {
			$bits = array();
			foreach ( self::STEPS as $s ) {
				$who = array_merge( array_map( array( __CLASS__, 'name' ), array_map( 'intval', (array) ( $v[ $s ] ?? array() ) ) ), array_values( array_intersect_key( self::roles(), array_flip( (array) ( $v['roles'][ $s ] ?? array() ) ) ) ) );
				if ( $who ) {
					$bits[] = $s . ': ' . implode( ', ', $who );
				}
			}
			return $bits ? implode( '; ', $bits ) : __( '(none)', 'zorderz' );
		}
		return is_scalar( $v ) ? ( $v ? __( 'on', 'zorderz' ) : __( 'off', 'zorderz' ) ) : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/** What was applied, in one line. */
	public static function applied( string $opt ): string {
		switch ( $opt ) {
			case ZJOB_My_Next::OWNERS_OPTION:
				return __( 'Jobs: who does the next step is applied.', 'zorderz' );
			case ZJOB_Accept_Notice::OPT_FALLBACK:
				return __( 'Jobs: who hears of an accepted estimate without a salesperson is applied.', 'zorderz' );
			case ZJOB_Project_Homes::OPT_ON:
				return __( 'Jobs: whether a customer\'s estimates at one house share a card is applied.', 'zorderz' );
		}
		return __( 'Jobs: "Log a repair" is applied.', 'zorderz' );
	}

	/* ── The settings page ──────────────────────────────────────────────────────────────────────────────── */

	/** Save the form's part of the page. The caller has checked the capability and the nonce. */
	public static function save( array $in ): void {
		$steps = array();
		foreach ( self::STEPS as $s ) {
			$steps[ $s ] = self::choice( $in['who'][ $s ] ?? array(), $in['roles'][ $s ] ?? array() );
		}
		update_option( ZJOB_My_Next::OWNERS_OPTION, self::owners_with( $steps ), false );
		update_option( ZJOB_Repair_Log::OPTION, empty( $in['log_repair'] ) ? 0 : 1 );
		update_option( ZJOB_Repair_Log::OPT_PRODUCTS, ZJOB_Repair_Log::clean_list( (string) ( $in['products'] ?? '' ) ), false );
		update_option( ZJOB_Repair_Log::OPT_WORK, ZJOB_Repair_Log::clean_list( (string) ( $in['work'] ?? '' ) ), false );
		update_option( ZJOB_Accept_Notice::OPT_FALLBACK, self::fallback( (array) ( $in['hears'] ?? array() ), ! empty( $in['hears_admins'] ) ), false );
		update_option( ZJOB_Project_Homes::OPT_ON, empty( $in['group_homes'] ) ? '0' : '1' );
		self::flush_memo();
	}

	/** A tick in a list. */
	private static function tick( string $name, string $value, bool $on, string $label ): void {
		?>
		<label style="display:inline-block;margin:0 0 6px;padding-right:16px"><input type="checkbox" name="<?php echo esc_attr( self::FIELD . $name ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $on ); ?>> <?php echo esc_html( $label ); ?></label>
		<?php
	}

	/** The form's rows (inside the settings page's own form and table). */
	public static function rows(): void {
		$o     = get_option( ZJOB_My_Next::OWNERS_OPTION, array() );
		$o     = is_array( $o ) ? $o : array();
		$now   = ZJOB_My_Next::owners();
		$steps = array(
			'cut'    => array( __( 'Prepares the work in the shop', 'zorderz' ), __( 'Nobody ticked: everybody with the production role.', 'zorderz' ) ),
			'order'  => array( __( 'Orders the materials', 'zorderz' ), __( 'Nobody ticked: whoever checks and orders materials (Projects, Materials).', 'zorderz' ) ),
			'office' => array( __( 'Sends the invoice and follows the payment', 'zorderz' ), __( 'Nobody ticked: whoever orders the materials.', 'zorderz' ) ),
		);
		$fb     = get_option( ZJOB_Accept_Notice::OPT_FALLBACK, array() );
		$fb     = self::fallback( (array) ( is_array( $fb ) ? ( $fb['codes'] ?? array() ) : array() ), ! is_array( $fb ) || ! array_key_exists( 'admins', $fb ) || $fb['admins'] );
		$people = self::people();
		$codes  = array_filter( array_column( $people, 'code', 'id' ), 'strlen' );
		$lists  = array(
			'products' => array( __( 'What is repaired', 'zorderz' ), ZJOB_Repair_Log::products() ),
			'work'     => array( __( 'What is done', 'zorderz' ), ZJOB_Repair_Log::work_kinds() ),
		);
		ZJOB_Admin::heading( 'zjob-who' );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Who does the next step', 'zorderz' ); ?></th>
			<td>
				<?php foreach ( $steps as $s => $w ) : ?>
				<fieldset style="margin-bottom:14px">
					<legend><strong><?php echo esc_html( $w[0] ); ?></strong></legend>
					<div>
						<?php
						foreach ( self::people( (array) ( $o[ $s ] ?? array() ) ) as $p ) {
							self::tick( '[who][' . $s . '][]', (string) $p['id'], in_array( $p['id'], array_map( 'intval', (array) ( $o[ $s ] ?? array() ) ), true ), $p['name'] );
						}
						?>
					</div>
					<div>
						<?php
						foreach ( self::roles() as $slug => $label ) {
							/* translators: %s: a role */
							self::tick( '[roles][' . $s . '][]', (string) $slug, in_array( (string) $slug, (array) ( $o['roles'][ $s ] ?? array() ), true ), sprintf( __( 'Everybody: %s', 'zorderz' ), $label ) );
						}
						?>
					</div>
					<p class="description"><?php echo esc_html( $w[1] ); ?>
						<?php
						/* translators: %s: names */
						echo esc_html( sprintf( __( 'Now: %s.', 'zorderz' ), $now[ $s ] ? implode( ', ', array_map( array( __CLASS__, 'name' ), array_slice( $now[ $s ], 0, 12 ) ) ) : __( 'nobody', 'zorderz' ) ) );
						?>
					</p>
				</fieldset>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'The step stands under My next for each of them. Somebody confirmed for it on a project has it there alone.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'An accepted estimate without a salesperson', 'zorderz' ); ?></th>
			<td>
				<fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Who hears of it', 'zorderz' ); ?></legend>
					<?php
					self::tick( '[hears_admins]', '1', $fb['admins'], __( 'Tell the administrators', 'zorderz' ) );
					foreach ( $codes as $id => $code ) {
						self::tick( '[hears][]', $code, in_array( $code, $fb['codes'], true ), $people[ $id ]['name'] . ' (' . $code . ')' );
					}
					foreach ( array_diff( $fb['codes'], $codes ) as $code ) {
						/* translators: %s: initials */
						self::tick( '[hears][]', $code, true, sprintf( __( '%s (nobody has these initials now)', 'zorderz' ), $code ) );
					}
					?>
				</fieldset>
				<p class="description"><?php esc_html_e( 'They are asked to see to it. With nobody ticked, the administrators are told. Only people with initials (User Management) stand here.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php ZJOB_Admin::heading( 'zjob-homes' ); ?>
		<tr>
			<th scope="row"><?php esc_html_e( 'A customer\'s estimates at one house', 'zorderz' ); ?></th>
			<td><?php self::tick( '[group_homes]', '1', ZJOB_Project_Homes::on(), __( 'Show them as one card in Projects', 'zorderz' ) ); ?>
				<p class="description"><?php esc_html_e( 'On by default. The same customer at the same street is one card, with a tab for each estimate and repair. An administrator can take a single one out on the project itself.', 'zorderz' ); ?></p></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Log a repair', 'zorderz' ); ?></th>
			<td><?php self::tick( '[log_repair]', '1', ZJOB_Repair_Log::on(), __( 'Show "Log a repair" in Projects', 'zorderz' ) ); ?>
				<p class="description"><?php esc_html_e( 'Off by default. Somebody who repaired something picks their photos of today, the house they were taken at is found, and the repair becomes a project of theirs, with that home\'s history where that is certain.', 'zorderz' ); ?></p>
				<?php foreach ( $lists as $k => $l ) : ?>
				<p><label for="zjob-repair-<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $l[0] ); ?></label><br>
					<textarea id="zjob-repair-<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( self::FIELD . '[' . $k . ']' ); ?>" rows="4" class="large-text code" style="max-width:480px"><?php echo esc_textarea( ZJOB_Rules::lines_of( $l[1] ) ); ?></textarea></p>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'One per line, such as "gate = Gate", to be tapped on the form. The part before the sign is what is kept with a repair; keep it when you only change the words. Without a list it is typed.', 'zorderz' ); ?></p></td>
		</tr>
		<?php
	}
}
