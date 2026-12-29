<?php
/**
 * ZEST_Desk_Settings - the Document desk on Zorderz -> Settings (administrators).
 *
 *   Document desk          what is in place, and the switch. It turns on only after the documents gateway answered a signed
 *                          request, and only when the sealing key opens what the store already holds.
 *   Who sees everything    the roles that see every document, besides administrators, owners and the office
 *   Ways to pay            how a payment can be recorded
 *   Limits                 how many emails a person may send, and how many lines a document may have, up to a fixed highest
 *   (the usual terms of a document whose terms are left empty: ZEST_Paper_Settings, on the same page)
 *
 * "How to pay" (the customer's side), the payment schedule and everything about the billing system are on the desk's own
 * Admin panel. The gateway's address and its two keys are on Zorderz -> Credentials.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Desk_Settings {

	const NONCE = 'zest_desk_switch';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ) );
		add_action( 'wp_ajax_zest_desk_switch', array( __CLASS__, 'ajax_switch' ) );
	}

	public static function register(): void {
		register_setting( 'zdz_core_settings_group', ZEST_Desk::SEE_ALL_ROLES, array(
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => array( __CLASS__, 'clean_roles' ),
		) );
		register_setting( 'zdz_core_settings_group', ZEST_Desk::PAY_METHODS, array(
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => array( __CLASS__, 'clean_ways' ),
		) );
		register_setting( 'zdz_core_settings_group', ZEST_Desk::LIMITS_OPT, array(
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => array( __CLASS__, 'clean_limits' ),
		) );
		register_setting( 'zdz_core_settings_group', ZEST_Desk::DEFAULT_TERMS, array(
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => array( __CLASS__, 'clean_terms' ),
		) );
	}

	/* ------------------------------------------------------------------ what a saved form becomes */

	/** The roles that can be chosen: the desk's own, less the ones that see everything already. */
	public static function choosable_roles(): array {
		return array_values( array_diff( ZEST_Desk::ROLES, array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_operator' ) ) );
	}

	public static function clean_roles( $v ): array {
		return array_values( array_intersect( self::choosable_roles(), array_map( 'strval', array_filter( is_array( $v ) ? $v : array(), 'is_scalar' ) ) ) );
	}

	/**
	 * The ways to pay as the form sends them. A new row's key is made from its label, once: it is what a payment is stored
	 * with, so it never changes when the label does. No row at all: card, check, cash and bank transfer.
	 */
	public static function clean_ways( $v ): array {
		$rows = array();
		$used = array();
		foreach ( is_array( $v ) ? $v : array() as $r ) {
			if ( is_array( $r ) && preg_match( '/^[a-z][a-z0-9_]{0,23}\z/', (string) ( $r['key'] ?? '' ) ) ) {
				$used[ (string) $r['key'] ] = true;
			}
		}
		foreach ( is_array( $v ) ? $v : array() as $r ) {
			if ( ! is_array( $r ) || '' === trim( (string) ( $r['label'] ?? '' ) ) ) {
				$other = is_array( $r ) && '' === (string) ( $r['key'] ?? '' ) ? trim( (string) ( $r['said'] ?? '' ) . ' ' . (string) ( $r['billing'] ?? '' ) ) : '';
				if ( '' !== $other && function_exists( 'add_settings_error' ) ) {
					/* translators: %s: what was typed in the other columns */
					add_settings_error( ZEST_Desk::PAY_METHODS, 'zest_way', esc_html( sprintf( __( 'Ways to pay on the desk: "%s" was left out, because it has no name in the column "On the desk".', 'zorderz' ), $other ) ) );
				}
				continue;   // taken off the list, or an empty row
			}
			if ( ! isset( $used[ (string) ( $r['key'] ?? '' ) ] ) ) {
				$base = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( function_exists( 'remove_accents' ) ? remove_accents( (string) $r['label'] ) : (string) $r['label'] ) ), '_' );
				$base = substr( preg_match( '/^[a-z]/', $base ) ? $base : rtrim( 'way_' . $base, '_' ), 0, 20 );
				$key  = $base;
				for ( $n = 2; isset( $used[ $key ] ); $n++ ) {
					$key = $base . '_' . $n;
				}
				$r['key']     = $key;
				$used[ $key ] = true;
			}
			$rows[] = $r;
		}
		return array_values( ZEST_Desk::clean_pay_methods( $rows ) );
	}

	/** The limits as the form sends them: an empty box is the usual number; one out of range leaves that limit as it was, and says so. */
	public static function clean_limits( $v ): array {
		$was = get_option( ZEST_Desk::LIMITS_OPT, array() );
		$was = is_array( $was ) ? $was : array();
		$out = array();
		foreach ( ZEST_Desk::LIMITS as $k => $about ) {
			$typed = is_array( $v ) && is_scalar( $v[ $k ] ?? null ) ? trim( (string) $v[ $k ] ) : '';
			$n     = '' === $typed ? null : ZEST_Desk::clean_limit( $k, $typed );
			if ( null === $n && '' !== $typed ) {
				if ( function_exists( 'add_settings_error' ) ) {
					/* translators: 1: what was typed, 2: the highest number there can be */
					add_settings_error( ZEST_Desk::LIMITS_OPT, 'zest_limit_' . $k, sprintf( __( 'A limit of the Document desk was not changed: "%1$s" is not a whole number from 1 to %2$d.', 'zorderz' ), $typed, $about[1] ), 'error' );
				}
				$n = ZEST_Desk::clean_limit( $k, $was[ $k ] ?? '' );
			}
			if ( null !== $n && $n !== $about[0] ) {
				$out[ $k ] = $n;
			}
		}
		return $out;
	}

	public static function clean_terms( $v ): string {
		$t = ZEST_Desk::plain( is_scalar( $v ) ? (string) $v : '' );
		return function_exists( 'mb_substr' ) ? mb_substr( $t, 0, 300 ) : substr( $t, 0, 300 );
	}

	/* ------------------------------------------------------------------ the switch */

	/** Why the desk cannot be turned on, in words; '' when nothing is missing on this site. */
	public static function missing(): string {
		$p     = ZEST_Docs_Gate::parts();
		$words = array(
			'address' => __( 'the gateway\'s address', 'zorderz' ),
			'secret'  => __( 'the signing secret', 'zorderz' ),
			'key'     => __( 'the sealing key', 'zorderz' ),
			'sodium'  => __( 'the sodium extension of PHP', 'zorderz' ),
		);
		$no    = array_intersect_key( $words, array_filter( $p, static function ( $ok ) {
			return ! $ok;
		} ) );
		if ( $no ) {
			/* translators: %s: a list of what is missing */
			return sprintf( __( 'Still missing: %s. The address and the two keys are typed on Zorderz → Credentials.', 'zorderz' ), implode( ', ', $no ) );
		}
		return ZEST_Desk::ready() ? '' : __( 'The desk\'s own files are not complete on this site. Install the update again.', 'zorderz' );
	}

	/**
	 * Asks the gateway: { ok, message }. A signed request must be answered, and what the store already holds must open with
	 * this site's sealing key: with another key nobody could read those documents, and new ones would be locked apart.
	 */
	public static function check(): array {
		$no = self::missing();
		if ( '' !== $no ) {
			return array( 'ok' => false, 'message' => $no );
		}
		$h = ZEST_Docs_Gate::health();
		if ( ! empty( $h['ok'] ) && in_array( false, $h['ready'], true ) ) {
			/* translators: %s: names of the gateway's own settings */
			return array( 'ok' => false, 'message' => sprintf( __( 'The gateway answers, but it is not set up on its side: %s.', 'zorderz' ), implode( ', ', array_keys( $h['ready'], false, true ) ) ) );
		}
		$s = ZEST_Docs_Gate::call( 'stats' );
		if ( empty( $s['ok'] ) ) {
			return array( 'ok' => false, 'message' => (string) $s['message'] );
		}
		$l   = ZEST_Docs_Gate::call( 'doc.list', array( 'limit' => 1 ) );
		$row = ! empty( $l['ok'] ) ? ( $l['result']['docs'][0] ?? null ) : null;
		if ( empty( $l['ok'] ) ) {
			return array( 'ok' => false, 'message' => (string) $l['message'] );
		}
		if ( is_array( $row ) && null === ZEST_Docs_Gate::unseal( (string) ( $row['label'] ?? '' ) ) ) {
			return array( 'ok' => false, 'message' => __( 'The desk\'s storage already holds documents that this sealing key cannot open. Type the key they were locked with on Zorderz → Credentials.', 'zorderz' ) );
		}
		$v = (string) ( $h['version'] ?? '' );
		return array( 'ok' => true, 'message' => '' !== $v
			/* translators: %s: a version number */
			? sprintf( __( 'The gateway answers (version %s).', 'zorderz' ), $v )
			: __( 'The gateway answers.', 'zorderz' ) );
	}

	/**
	 * Turns the desk on or off, or only asks the gateway ($to on | off | check), for this person: [ done, answer, HTTP status ].
	 * Administrators only, never the shared device nor an account in Privacy View. Off always works; on only when check() passes.
	 */
	public static function switch_to( int $uid, string $to ): array {
		if ( $uid <= 0 || ! user_can( $uid, 'manage_options' ) || ZEST_Access::is_kiosk( $uid ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on( $uid ) ) ) {
			return array( false, array( 'message' => __( 'Not allowed.', 'zorderz' ) ), 403 );
		}
		if ( 'off' === $to ) {
			ZEST_Desk::set_mode( false );
			self::log( $uid, false );
			return array( true, array( 'on' => false, 'message' => __( 'The desk is off. Links already sent to customers keep working until they end.', 'zorderz' ) ), 200 );
		}
		$c = self::check();
		if ( ! $c['ok'] || 'on' !== $to ) {
			return array( $c['ok'], array( 'on' => ZEST_Desk::on(), 'message' => $c['message'] ), 200 );
		}
		$on = ZEST_Desk::set_mode( true );
		self::log( $uid, $on );
		return array( true, array( 'on' => $on, 'message' => __( 'The desk is on. Its tile appears for your team the next time they open the app.', 'zorderz' ) ), 200 );
	}

	/** zest_desk_switch { to }: the button's request. */
	public static function ajax_switch(): void {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page and try again.', 'zorderz' ) ), 403 );
		}
		list( $done, $answer, $status ) = self::switch_to( (int) get_current_user_id(), isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : '' );
		if ( ! $done ) {
			wp_send_json_error( $answer, $status );
		}
		wp_send_json_success( $answer );
	}

	private static function log( int $uid, bool $on ): void {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( $uid, 'desk_switch', 'Document desk switched ' . ( $on ? 'on' : 'off' ), ZEST_Desk::APP_ID, array( 'on' => $on ) );
		}
	}

	/* ------------------------------------------------------------------ the rows */

	private static function role_name( string $slug ): string {
		$names = function_exists( 'wp_roles' ) ? (array) wp_roles()->role_names : array();
		return isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : ucfirst( str_replace( 'zdz_', '', $slug ) );
	}

	public static function rows(): void {
		$on    = ZEST_Desk::on();
		$seers = ZEST_Desk::see_all_roles();
		$ways  = array_values( ZEST_Desk::pay_methods() );
		$no    = self::missing();
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Document desk', 'zorderz' ); ?></th>
			<td>
				<p style="margin-top:0;"><strong id="zest-desk-state"><?php echo esc_html( $on ? __( 'On', 'zorderz' ) : __( 'Off', 'zorderz' ) ); ?></strong></p>
				<button type="button" class="button zest-desk-go" data-to="<?php echo $on ? 'off' : 'on'; ?>"><?php echo esc_html( $on ? __( 'Turn off', 'zorderz' ) : __( 'Turn on', 'zorderz' ) ); ?></button>
				<button type="button" class="button zest-desk-go" data-to="check"><?php esc_html_e( 'Check the gateway', 'zorderz' ); ?></button>
				<p id="zest-desk-say" role="status" aria-live="polite"><?php echo esc_html( $no ); ?></p>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'A desk where your team makes, sends and tracks estimates and invoices and records payments, in your own document storage (the documents gateway), with or without a billing system. Every customer detail is locked on this site before it leaves it.', 'zorderz' ); ?></p>
				<script>
				( function () {
					var say = document.getElementById( 'zest-desk-say' ), state = document.getElementById( 'zest-desk-state' ), all = document.querySelectorAll( '.zest-desk-go' );
					var words = <?php echo wp_json_encode( array(
						'on'     => __( 'On', 'zorderz' ),
						'off'    => __( 'Off', 'zorderz' ),
						'turn'   => array( 'on' => __( 'Turn on', 'zorderz' ), 'off' => __( 'Turn off', 'zorderz' ) ),
						'asking' => __( 'Asking the gateway', 'zorderz' ),
						'net'    => __( 'The server did not answer. Try again.', 'zorderz' ),
					) ); ?>;
					function busy( b ) { all.forEach( function ( x ) { x.disabled = b; } ); }
					all.forEach( function ( go ) {
						go.addEventListener( 'click', function () {
							var fd = new FormData();
							fd.append( 'action', 'zest_desk_switch' );
							fd.append( 'nonce', <?php echo wp_json_encode( wp_create_nonce( self::NONCE ) ); ?> );
							fd.append( 'to', go.dataset.to );
							busy( true );
							say.textContent = words.asking + '\u2026';
							fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: fd } ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
								var d = ( res && res.data ) || {};
								busy( false );
								say.textContent = d.message || words.net;
								if ( typeof d.on === 'boolean' ) {
									state.textContent = d.on ? words.on : words.off;
									all[0].dataset.to = d.on ? 'off' : 'on';
									all[0].textContent = words.turn[ all[0].dataset.to ];
								}
							} ).catch( function () { busy( false ); say.textContent = words.net; } );
						} );
					} );
				}() );
				</script>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Who sees every desk document', 'zorderz' ); ?></th>
			<td>
				<fieldset>
					<?php foreach ( self::choosable_roles() as $r ) : ?>
					<label style="display:block;"><input type="checkbox" name="<?php echo esc_attr( ZEST_Desk::SEE_ALL_ROLES ); ?>[]" value="<?php echo esc_attr( $r ); ?>" <?php checked( in_array( $r, $seers, true ) ); ?> /> <?php echo esc_html( self::role_name( $r ) ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'Administrators, owners and the office see every document. Everyone else sees what they made and what is for them, unless you tick their role here.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Ways to pay on the desk', 'zorderz' ); ?></th>
			<td>
				<?php ZEST_Settings::table_style(); ?>
				<div class="zest-set-scroll" style="overflow-x:auto;max-width:700px;">
				<table class="widefat striped zest-set-table zest-set-wide">
					<thead><tr>
						<th><?php esc_html_e( 'On the desk', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'On the customer\'s paper', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'In the billing system', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Has a number', 'zorderz' ); ?></th>
					</tr></thead>
					<tbody>
					<?php
					for ( $i = 0; $i < min( ZEST_Desk::PAY_METHODS_MAX, count( $ways ) + 2 ); $i++ ) :
						$w    = $ways[ $i ] ?? array( 'key' => '', 'label' => '', 'said' => '', 'number' => false, 'billing' => '' );
						$name = ZEST_Desk::PAY_METHODS . '[' . $i . ']';
						?>
						<tr>
							<td><input type="hidden" name="<?php echo esc_attr( $name . '[key]' ); ?>" value="<?php echo esc_attr( $w['key'] ); ?>" />
								<input type="text" maxlength="40" name="<?php echo esc_attr( $name . '[label]' ); ?>" value="<?php echo esc_attr( $w['label'] ); ?>" aria-label="<?php esc_attr_e( 'On the desk', 'zorderz' ); ?>" /></td>
							<td><input type="text" maxlength="40" name="<?php echo esc_attr( $name . '[said]' ); ?>" value="<?php echo esc_attr( $w['said'] ); ?>" aria-label="<?php esc_attr_e( 'On the customer\'s paper', 'zorderz' ); ?>" /></td>
							<td><input type="text" maxlength="40" name="<?php echo esc_attr( $name . '[billing]' ); ?>" value="<?php echo esc_attr( $w['billing'] ); ?>" aria-label="<?php esc_attr_e( 'In the billing system', 'zorderz' ); ?>" /></td>
							<td><input type="checkbox" name="<?php echo esc_attr( $name . '[number]' ); ?>" value="1" <?php checked( $w['number'] ); ?> aria-label="<?php esc_attr_e( 'Has a number', 'zorderz' ); ?>" /></td>
						</tr>
					<?php endfor; ?>
					</tbody>
				</table>
				</div>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'How a payment can be recorded. Empty the first box to take a row off. "Has a number" asks for a check number, which only your team sees.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
		$said = array(
			'emails_hour' => __( 'emails an hour', 'zorderz' ),
			'emails_day'  => __( 'emails a day', 'zorderz' ),
			'lines'       => __( 'lines on a document', 'zorderz' ),
		);
		$own  = get_option( ZEST_Desk::LIMITS_OPT, array() );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Limits on the desk', 'zorderz' ); ?></th>
			<td>
				<?php foreach ( ZEST_Desk::LIMITS as $k => $about ) : ?>
				<p><label><input type="number" min="1" max="<?php echo esc_attr( (string) $about[1] ); ?>" step="1" class="small-text" name="<?php echo esc_attr( ZEST_Desk::LIMITS_OPT . '[' . $k . ']' ); ?>" value="<?php echo esc_attr( is_array( $own ) && isset( $own[ $k ] ) ? (string) $own[ $k ] : '' ); ?>" placeholder="<?php echo esc_attr( (string) $about[0] ); ?>" /> <?php echo esc_html( $said[ $k ] ); ?></label></p>
				<?php endforeach; ?>
				<p class="description" style="max-width:700px;"><?php
					/* translators: 1, 2, 3: numbers */
					echo esc_html( sprintf( __( 'For each person who is not an administrator. Leave a box empty for the usual number. The most there can be is %1$d emails an hour, %2$d a day, and %3$d lines: more emails is also more that somebody could send who got into an account.', 'zorderz' ), ZEST_Desk::LIMITS['emails_hour'][1], ZEST_Desk::LIMITS['emails_day'][1], ZEST_Desk::LIMITS['lines'][1] ) );
				?></p>
			</td>
		</tr>
		<?php
	}
}
