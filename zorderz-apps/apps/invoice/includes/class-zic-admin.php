<?php
/**
 * WP-Admin screens for the invoicing module: dashboard, new invoice, settings,
 * webhook events.
 *
 * Among the settings:
 *   - Platform fee (%): 0 is off. Applied as a Stripe Connect application fee,
 *     only when a connected account is set.
 *   - Thank-you / return URL: blank shows the built-in on-site thank-you page.
 *
 * Secrets (Stripe secret key and webhook signing secret, the FreshBooks client
 * secret, the fixed access token) are write-only: their inputs render empty,
 * a "Currently set" note says one is stored, and a blank submit keeps the stored
 * value. A secret is never printed into the page. When Stripe is managed on
 * Zorderz → Credentials the Stripe boxes are replaced by a pointer there, and a
 * missing field keeps its stored value.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Admin {

	const CAP  = 'manage_options';
	const SLUG = 'zic_dashboard';

	public static function register_menus() {
		add_menu_page( 'Invoice Creator', 'Invoices', self::CAP, self::SLUG, array( __CLASS__, 'render_dashboard' ), 'dashicons-money-alt', 56 );
		add_submenu_page( self::SLUG, 'Dashboard', 'Dashboard', self::CAP, self::SLUG, array( __CLASS__, 'render_dashboard' ) );
		add_submenu_page( self::SLUG, 'New Invoice', 'New Invoice', self::CAP, 'zic_new_invoice', array( __CLASS__, 'render_new_invoice' ) );
		add_submenu_page( self::SLUG, 'Settings', 'Settings', self::CAP, 'zic_settings', array( __CLASS__, 'render_settings' ) );
		add_submenu_page( self::SLUG, 'Webhook Events', 'Webhook Events', self::CAP, 'zic_webhook_events', array( __CLASS__, 'render_events' ) );
	}

	/** Options that hold a secret: write-only on this screen. */
	const SECRET_OPTIONS = array(
		'zic_stripe_secret',
		'zic_stripe_webhook_secret',
		'zic_fb_client_secret',
		'zic_freshbooks_token',
	);

	/** The Stripe options Zorderz → Credentials can manage. */
	const STRIPE_OPTIONS = array(
		'zic_stripe_publishable',
		'zic_stripe_secret',
		'zic_stripe_webhook_secret',
		'zic_stripe_connected_account',
	);

	public static function register_settings() {
		$opts = array(
			'zic_stripe_secret',
			'zic_stripe_publishable',
			'zic_stripe_webhook_secret',
			'zic_stripe_connected_account',
			'zic_freshbooks_token',
			'zic_freshbooks_account_id',
			'zic_fb_client_id',
			'zic_fb_client_secret',
			'zic_fb_redirect_uri',
			'zic_notify_email',
		);
		foreach ( $opts as $o ) {
			if ( in_array( $o, self::SECRET_OPTIONS, true ) ) {
				register_setting( 'zic_settings_group', $o, array(
					'type'              => 'string',
					'sanitize_callback' => function ( $value ) use ( $o ) {
						return self::sanitize_secret( $value, $o );
					},
				) );
			} elseif ( in_array( $o, self::STRIPE_OPTIONS, true ) ) {
				register_setting( 'zic_settings_group', $o, array(
					'type'              => 'string',
					'sanitize_callback' => function ( $value ) use ( $o ) {
						return self::sanitize_kept_when_absent( $value, $o );
					},
				) );
			} else {
				register_setting( 'zic_settings_group', $o );
			}
		}

		register_setting(
			'zic_settings_group',
			'zic_platform_fee_percent',
			array(
				'type'              => 'string',
				'default'           => '0',
				'sanitize_callback' => array( __CLASS__, 'sanitize_fee_percent' ),
			)
		);
		register_setting(
			'zic_settings_group',
			'zic_return_url',
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_return_url' ),
			)
		);
		ZIC_Words::register_settings();
	}

	/**
	 * A write-only secret: the box renders empty, so a blank (or absent) submit keeps
	 * the stored value; anything typed replaces it.
	 */
	public static function sanitize_secret( $value, $option ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return (string) get_option( $option, '' );
		}
		return sanitize_text_field( $value );
	}

	/** A field the form may leave out (Stripe managed elsewhere): absent keeps the stored value. */
	public static function sanitize_kept_when_absent( $value, $option ) {
		if ( null === $value ) {
			return (string) get_option( $option, '' );
		}
		return sanitize_text_field( (string) $value );
	}

	/** Is Stripe managed on Zorderz → Credentials? */
	public static function stripe_managed_elsewhere() {
		return class_exists( 'ZDZ_Core_Credentials' ) && ZDZ_Core_Credentials::engaged( 'stripe' );
	}

	/** One write-only secret box: empty value, and a note when one is stored. */
	public static function secret_input( $option, $size = 60 ) {
		$set = '' !== (string) get_option( $option, '' );
		$h   = '<input type="password" name="' . esc_attr( $option ) . '" value="" size="' . (int) $size . '" autocomplete="new-password" placeholder="' . esc_attr( $set ? 'Enter a new value to replace' : 'Not set' ) . '" />';
		if ( $set ) {
			$h .= ' <span class="description">' . esc_html( 'Currently set (hidden). Leave blank to keep it.' ) . '</span>';
		}
		return $h;
	}

	/** Clamp the platform fee to a plain 0–100 percentage string. */
	public static function sanitize_fee_percent( $value ) {
		$n = (float) $value;
		if ( $n < 0 ) {
			$n = 0.0;
		}
		if ( $n > 100 ) {
			$n = 100.0;
		}
		// A tidy string with up to 3 decimals: "0", "2", "1.25".
		return rtrim( rtrim( number_format( $n, 3, '.', '' ), '0' ), '.' );
	}

	/** A blank return URL is valid (means "on-site thank-you"); else esc_url_raw. */
	public static function sanitize_return_url( $value ) {
		$value = trim( (string) $value );
		return '' === $value ? '' : esc_url_raw( $value );
	}

	/** The key of the press this page belongs to, from its address. */
	private static function said_key(): string {
		return isset( $_GET['zic_said'] ) ? (string) preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['zic_said'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- it only finds a line kept for the person who asks
	}

	private static function own_currency(): string {
		return strtolower( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD' );
	}

	/** Which client a form was drawn for: what its boxes say is said of that one. */
	private static function client_key( array $who ): string {
		return md5( ( $who['client_name'] ?? '' ) . '|' . ( $who['client_email'] ?? '' ) );
	}

	public static function render_new_invoice() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$said = ZIC_Said::read( self::said_key(), true );
		$v    = $said['form'] + array( 'client_name' => '', 'client_email' => '', 'description' => '', 'amount' => '', 'currency' => self::own_currency(), 'freshbooks_invoice_number' => '', 'box' => '', 'box_value' => '', 'box_on' => false, 'alone' => '', 'alone_on' => false );   // refused: what was typed is still there
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'New Invoice', 'zorderz' ); ?></h1>
			<?php ZIC_Said::notices( $said['lines'] ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zic_create_invoice" />
				<input type="hidden" name="zic_once" value="<?php echo esc_attr( wp_generate_password( 20, false, false ) ); ?>" />
				<input type="hidden" name="zic_client" value="<?php echo esc_attr( self::client_key( $v ) ); ?>" />
				<?php wp_nonce_field( 'zic_create_invoice' ); ?>
				<table class="form-table">
					<tr><th><label for="zic_client_name"><?php esc_html_e( 'Client name', 'zorderz' ); ?></label></th><td><input type="text" id="zic_client_name" name="client_name" value="<?php echo esc_attr( $v['client_name'] ); ?>" required size="40" /></td></tr>
					<tr><th><label for="zic_client_email"><?php esc_html_e( 'Client email', 'zorderz' ); ?></label></th><td><input type="email" id="zic_client_email" name="client_email" value="<?php echo esc_attr( $v['client_email'] ); ?>" required size="40" /></td></tr>
					<tr><th><label for="zic_description"><?php esc_html_e( 'Description', 'zorderz' ); ?></label></th><td><textarea id="zic_description" name="description" rows="4" cols="60" required><?php echo esc_textarea( $v['description'] ); ?></textarea></td></tr>
					<tr><th><label for="zic_amount"><?php esc_html_e( 'Amount', 'zorderz' ); ?></label></th><td><input type="number" id="zic_amount" step="any" min="0" name="amount" value="<?php echo esc_attr( $v['amount'] ); ?>" required /></td></tr>
					<tr><th><label for="zic_currency"><?php esc_html_e( 'Currency', 'zorderz' ); ?></label></th><td><input type="text" id="zic_currency" name="currency" value="<?php echo esc_attr( $v['currency'] ); ?>" size="6" /></td></tr>
					<tr><th><label for="zic_number"><?php esc_html_e( 'FreshBooks invoice number (optional)', 'zorderz' ); ?></label></th><td><input type="text" id="zic_number" name="freshbooks_invoice_number" value="<?php echo esc_attr( $v['freshbooks_invoice_number'] ); ?>" size="20" />
						<p class="description"><?php esc_html_e( 'The number printed on the invoice, such as 1001. The pay link is added to it as one more line. Its own lines, its total, and its date stay as they are.', 'zorderz' ); ?></p></td></tr>
					<?php if ( '' !== $v['box'] ) : // that invoice has a pay link already ?>
					<tr><th></th><td><label><input type="checkbox" name="replace" value="<?php echo esc_attr( $v['box_value'] ); ?>"<?php echo $v['box_on'] ? ' checked' : ''; ?> /> <?php echo esc_html( $v['box'] ); ?></label></td></tr>
					<?php endif; ?>
					<?php if ( '' !== $v['alone'] ) : // FreshBooks does not answer ?>
					<tr><th></th><td><label><input type="checkbox" name="alone" value="<?php echo esc_attr( $v['freshbooks_invoice_number'] ); ?>"<?php echo $v['alone_on'] ? ' checked' : ''; ?> /> <?php echo esc_html( $v['alone'] ); ?></label></td></tr>
					<?php endif; ?>
				</table>
				<?php submit_button( __( 'Create Invoice', 'zorderz' ) ); ?>
			</form>
		</div>
		<?php
	}

	public static function handle_create_invoice() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do this.', 'zorderz' ) );
		}
		check_admin_referer( 'zic_create_invoice' );
		ignore_user_abort( true );   // a page closed too soon stops nothing half-way
		$in = array_map( static function ( $v ) { return is_scalar( $v ) ? (string) $v : ''; }, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- press() cleans each value where it takes it
		list( $page, $key ) = self::press( $in );
		ZIC_Said::go( $page, $key );
	}

	/**
	 * One press of Create Invoice: [ the page that says what came of it, its key ].
	 *
	 * Pressed twice, the same form comes twice: the second request waits for the first and makes nothing, and the page says
	 * what came of the first. A form whose press was refused may be sent again, put right; one that made its link may not.
	 *
	 * @param string[] $in The form, unslashed.
	 */
	public static function press( array $in ): array {
		$page     = 'zic_new_invoice';
		$currency = ZIC_Money::code( sanitize_text_field( $in['currency'] ?? '' ) );
		$typed    = sanitize_text_field( $in['amount'] ?? '' );
		$amount   = ZIC_Money::read( $typed, $currency );
		$number   = ZIC_FreshBooks::bare( sanitize_text_field( $in['freshbooks_invoice_number'] ?? '' ) );
		$data     = array(
			'client_name'               => sanitize_text_field( $in['client_name'] ?? '' ),
			'client_email'              => sanitize_email( $in['client_email'] ?? '' ),
			'description'               => wp_kses_post( $in['description'] ?? '' ),
			'amount_cents'              => (int) $amount,
			'currency'                  => strtolower( $currency ),
			'freshbooks_invoice_number' => sanitize_text_field( $in['freshbooks_invoice_number'] ?? '' ),
			'replace'                   => (string) preg_replace( '/[^0-9,;]/', '', $in['replace'] ?? '' ),   // the links its box named
			'alone'                     => '' !== $number && $number === ZIC_FreshBooks::bare( sanitize_text_field( $in['alone'] ?? '' ) ),   // the box is for one number, not for another that is typed after
		);
		$data['same_client'] = self::client_key( $data ) === ( $in['zic_client'] ?? '' );   // not another one than the form was drawn for
		$form  = array(   // as typed: wp_kses_post() makes "&" "&amp;"
			'client_name'               => $data['client_name'],
			'client_email'              => '' !== $data['client_email'] ? $data['client_email'] : sanitize_text_field( $in['client_email'] ?? '' ),
			'currency'                  => '' !== $currency ? strtolower( $currency ) : sanitize_text_field( $in['currency'] ?? '' ),
			'freshbooks_invoice_number' => $data['freshbooks_invoice_number'],
			'amount'                    => $typed,
			'description'               => $in['description'] ?? '',
		);
		$alone = static function ( bool $offer ) use ( $number, $data ) {   // that box, for the invoice whose number was typed
			/* translators: %s: an invoice's number */
			return array( 'alone' => $offer ? sprintf( __( 'Make the pay link without FreshBooks. I will put it on invoice %s myself', 'zorderz' ), $number ) : '', 'alone_on' => $data['alone'] );
		};

		$once = (string) preg_replace( '/[^A-Za-z0-9]/', '', $in['zic_once'] ?? '' );
		if ( '' !== $once ) {
			$sent  = md5( (string) wp_json_encode( array( $data, $typed ) ) );
			$mine  = ZIC_DB::hold( 'once-' . $once, 45 );
			$was   = get_transient( 'zic_once_' . $once );
			$again = $mine && $was === $sent ? ZIC_Said::twice( $once ) : '';
			if ( '' !== $again ) {
				ZIC_DB::let_go( 'once-' . $once );
				return array( $page, $again );
			}
			$first = ZIC_Said::of_form( $once );
			$final = array_filter( $first, static function ( $r ) { return empty( $r['form'] ) || ! empty( $r['form']['stop'] ); } );
			if ( $mine && $first && ! $final ) {   // that press was refused, so nothing was made: the form as it is now takes its place
				foreach ( $first as $raw => $r ) {
					ZIC_Said::forget( (string) $raw );
					$same = array_intersect_key( (array) $r['form'], $form ) == $form;   // but for its boxes: what comes of it now is then all there is to say of that press; else what was refused is said first
					foreach ( $r['lines'] as $n ) {
						if ( $same && ! isset( $n['at'] ) ) {
							continue;
						}
						if ( ! isset( $n['at'] ) && 'error' === $n['type'] ) {
							$n['text'] .= ' ' . ( empty( $r['form']['box'] ) && empty( $r['form']['alone'] )
								? __( 'After that the form was changed and sent again.', 'zorderz' )
								: __( 'After that the form was changed and sent again, and a box below is for the form as it is now.', 'zorderz' ) );
						}
						ZIC_Said::say_again( $n + array( 'at' => $r['at'] ) );
					}
				}
			} elseif ( ! $mine || $was || $first ) {
				ZIC_Said::say( 'warning', $mine
					? __( 'This form was sent already. Look at the Invoices page to see what became of it before you send it again.', 'zorderz' )
					: __( 'This form was sent already, and the first press is still being worked on. Look at the Invoices page to see what became of it before you send it again.', 'zorderz' ) );
				ZIC_Said::form( $form + ZIC_Links::box_again( $data['replace'], $data ) + $alone( $data['alone'] ) );
				$key = ZIC_Said::keep();
				if ( $mine ) {
					ZIC_DB::let_go( 'once-' . $once );
				}
				return array( $page, $key );
			}
			set_transient( 'zic_once_' . $once, $sent, HOUR_IN_SECONDS );
		}

		$no = '';
		if ( '' === $data['client_name'] || '' === $data['client_email'] ) {
			$no = __( 'Type the client\'s name and an email address.', 'zorderz' );
		} elseif ( '' === $currency ) {
			$no = __( 'Type the currency as its three letters, like USD or GBP.', 'zorderz' );
		} elseif ( null === $amount ) {
			$no = ZIC_Money::refusal( $currency );
		} elseif ( $amount < ZIC_Money::least( $currency ) ) {
			/* translators: %s: an amount of money */
			$no = sprintf( __( 'The smallest amount a card is charged is %s.', 'zorderz' ), ZIC_Money::text( ZIC_Money::least( $currency ), $currency ) );
		}
		$res = '' !== $no ? new WP_Error( 'typed', $no ) : ZIC_Links::create( $data );
		if ( is_wp_error( $res ) ) {   // nothing was made
			$code = (string) $res->get_error_code();
			$down = in_array( $code, array( 'fb_down', 'fb_off' ), true );
			$then = $down
				? ' ' . __( 'To make the link without FreshBooks, tick the box above the button.', 'zorderz' )
				: ( 'fb_none' === $code ? ' ' . __( 'To make a link that is not for a FreshBooks invoice, leave the number empty.', 'zorderz' ) : '' );
			/* translators: %s: a client's name */
			ZIC_Said::say( 'error', ( '' !== $data['client_name'] ? sprintf( __( 'No pay link was made for %s.', 'zorderz' ), $data['client_name'] ) : __( 'No pay link was made.', 'zorderz' ) ) . ' ' . $res->get_error_message() . $then );
			ZIC_Said::form( $form
				+ ( 'open' === $code ? (array) $res->get_error_data() : ZIC_Links::box_again( $data['replace'], $data ) )
				+ $alone( $down || $data['alone'] )
				+ array( 'stop' => 'settled' === $code ) );   // the earlier link was paid in that very moment: this form does not go on by itself when it is sent once more
		} else {
			self::say_made( $res, $data, $number );
		}
		$key = ZIC_Said::keep( $once );
		if ( '' !== $once ) {
			ZIC_DB::let_go( 'once-' . $once );
		}
		return array( $page, $key );
	}

	/** What the page says of a pay link that was made (ZIC_Links::create()). $number: the invoice's, as it was typed, '' without one. */
	private static function say_made( array $res, array $data, string $number ): void {
		/* translators: 1: a client's name, 2: an amount of money */
		ZIC_Said::say( 'success', sprintf( __( 'Invoice created for %1$s, %2$s. Pay URL:', 'zorderz' ), $data['client_name'], ZIC_Money::text( $data['amount_cents'], $data['currency'] ) ), $res['pay_url'] );
		foreach ( $res['closed'] as $old ) {
			/* translators: %s: a pay link, "#7 on the Invoices page, $250.00, made Dec 26, 2026" */
			ZIC_Said::say( 'success', sprintf( __( 'The earlier pay link (%s) is closed. If the client has it, send the new one.', 'zorderz' ), ZIC_Links::link_told( $old ) ) );
		}
		foreach ( $res['still'] as $old ) {
			ZIC_Said::say( 'error', empty( $old['unsure'] )
				/* translators: %s: a pay link */
				? sprintf( __( 'The earlier pay link (%s) was not closed and can still be paid. Look at the Invoices page.', 'zorderz' ), ZIC_Links::link_told( array( 'whose' => ZIC_Links::client( $old ) ) + $old ) )
				/* translators: %s: a pay link */
				: sprintf( __( 'It could not be looked up whether the earlier pay link (%s) is closed. Look at the Invoices page.', 'zorderz' ), ZIC_Links::link_told( $old ) ) );
		}
		foreach ( $res['left'] as $line ) {
			ZIC_Said::say( 'warning', $line );
		}
		$fb   = $res['billing'];
		$gone = $res['closed'] ? ' ' . __( 'If the invoice shows the earlier link, that one no longer works.', 'zorderz' ) : '';
		if ( is_wp_error( $fb ) ) {
			ZIC_Said::say( 'error', ( in_array( $fb->get_error_code(), array( 'fb_changed', 'fb_unsure' ), true )
				? __( 'The pay link was made, but something went wrong on the FreshBooks invoice.', 'zorderz' ) . ' ' . $fb->get_error_message()
				: __( 'The pay link was made, but it is not on the FreshBooks invoice.', 'zorderz' ) . ' ' . $fb->get_error_message() . ' ' . __( 'You can copy the link above into the invoice yourself.', 'zorderz' ) ) . $gone );
		} elseif ( ! $fb && '' !== $res['for'] ) {
			$words = '' === $number
				? __( 'The new pay link is not on the FreshBooks invoice.', 'zorderz' )
				/* translators: %s: an invoice's number */
				: sprintf( __( 'The new pay link is not on FreshBooks invoice %s. Copy the link above into it when FreshBooks answers again.', 'zorderz' ), $number );
			ZIC_Said::say( 'warning', $words . $gone . ( $res['unknown'] ? ' ' . ( '' === $number
				? __( 'This page cannot be sure that the invoice had no other pay link before. Look at the Invoices page.', 'zorderz' )
				: __( 'While FreshBooks does not answer, this page cannot be sure that the invoice had no other pay link before. Look at the Invoices page.', 'zorderz' ) ) : '' ) );
		} elseif ( $fb ) {
			$none = 0 === $fb['lines'] && abs( $fb['total'] ) < 0.005;
			$words = $fb['moved']
				/* translators: %s: an invoice's number */
				? sprintf( __( 'The pay link is on FreshBooks invoice %s in place of the earlier one.', 'zorderz' ), $fb['number'] )
				/* translators: %s: an invoice's number */
				: sprintf( __( 'The pay link is on FreshBooks invoice %s as one more line.', 'zorderz' ), $fb['number'] );
			/* translators: %s: "2 lines and a total of $1,000.00" */
			ZIC_Said::say( 'success', $words . ( $none ? '' : ' ' . sprintf( __( 'The invoice still has its %s.', 'zorderz' ), ZIC_FreshBooks::told( $fb ) ) ) );
			if ( $none ) {
				/* translators: 1: an invoice's number, 2: an amount of nothing, "$0.00" */
				ZIC_Said::say( 'warning', sprintf( __( 'Look at invoice %1$s in FreshBooks: it has no lines of its own and a total of %2$s. An earlier version of this page emptied an invoice when it put a pay link on it.', 'zorderz' ), $fb['number'], ZIC_Money::text( 0, $fb['currency'] ) ) );
			} elseif ( $fb['paid'] ) {
				/* translators: %s: an invoice's number */
				ZIC_Said::say( 'warning', sprintf( __( 'FreshBooks has invoice %s as paid already. Check it before you send the link.', 'zorderz' ), $fb['number'] ) );
			}
		}
	}

	/** An invoice's status as the page says it. */
	public static function status_words( string $status, int $back = 0 ): string {
		$words = array(
			'pending'          => __( 'pending', 'zorderz' ),
			'paid'             => $back > 0 ? __( 'partly refunded', 'zorderz' ) : __( 'paid', 'zorderz' ),
			'check'            => __( 'paid, please check', 'zorderz' ),
			'refunded'         => __( 'refunded', 'zorderz' ),
			ZIC_DB::REPLACED   => __( 'replaced', 'zorderz' ),
		);
		return $words[ $status ] ?? $status;
	}

	public static function render_dashboard() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		global $wpdb;
		$rows   = (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}zic_invoices ORDER BY id DESC LIMIT 100", ARRAY_A );
		$many   = ZIC_DB::paid_more_than_once();
		$pays   = ZIC_DB::payments_for( array_merge( array_column( $rows, 'id' ), array_column( $many, 'id' ) ) );
		$of     = static function ( $r ) use ( $pays ) { return ZIC_Payment_Engine::standing( $r, $pays[ (int) $r['id'] ] ?? array() ); };
		$twice  = array();
		foreach ( $many as $r ) {
			foreach ( $of( $r )['extra'] as $p ) {
				$twice[] = $p + array( 'client' => ZIC_Links::client( $r ) );
			}
		}
		$fees   = ZIC_DB::platform_fees_since( ( new DateTimeImmutable( 'first day of this month midnight', wp_timezone() ) )->getTimestamp() );
		$fees   = $fees ? $fees : array( self::own_currency() => 0 );
		$fee_on = zic_platform_fee_rate() > 0;
		$card   = 'background:#fff;border:1px solid #ddd;padding:14px 20px;border-radius:6px;';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Invoice Creator: Dashboard', 'zorderz' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=zic_new_invoice' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add New', 'zorderz' ); ?></a>
			</h1>
			<?php ZIC_Said::notices( ZIC_Said::read( self::said_key() )['lines'] ); ?>
			<?php if ( $twice ) : ?>
			<div class="notice notice-warning" style="padding-bottom:12px">
				<p><strong><?php esc_html_e( 'Paid twice.', 'zorderz' ); ?></strong> <?php echo esc_html( _n( 'A second payment came in for an invoice that was already paid. Give it back here.', 'A second payment came in for invoices that were already paid. Give it back here.', count( $twice ), 'zorderz' ) ); ?></p>
				<div style="overflow-x:auto"><table class="widefat striped" style="max-width:760px">
					<thead><tr><th><?php esc_html_e( 'Invoice', 'zorderz' ); ?></th><th><?php esc_html_e( 'Client', 'zorderz' ); ?></th><th><?php esc_html_e( 'Came in', 'zorderz' ); ?></th><th><?php esc_html_e( 'Second payment', 'zorderz' ); ?></th><th><?php esc_html_e( 'Give back', 'zorderz' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $twice as $p ) : ?>
					<tr><td><?php echo (int) $p['invoice_id']; ?></td><td><?php echo esc_html( $p['client'] ); ?></td><td><?php echo esc_html( ZIC_DB::when( $p['created_at'], true ) ); ?></td><td><?php echo esc_html( ZIC_Money::text( $p['amount_cents'], $p['currency'] ) ); ?></td><td><?php self::refund_form( $p, $pays[ (int) $p['invoice_id'] ], true ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
			</div>
			<?php endif; ?>
			<div style="display:flex;gap:16px;flex-wrap:wrap;margin:12px 0 20px">
				<?php if ( $fee_on ) : ?>
				<div style="<?php echo esc_attr( $card ); ?>">
					<div style="font-size:12px;color:#666"><?php esc_html_e( 'Retained Platform Fees (MTD)', 'zorderz' ); ?></div>
					<div style="font-size:22px;font-weight:600"><?php
					echo esc_html( implode( ' · ', array_map( static function ( $c, $v ) {
						return ZIC_Money::text( $v, $c );
					}, array_keys( $fees ), $fees ) ) );
					?></div>
				</div>
				<?php endif; ?>
				<div style="<?php echo esc_attr( $card ); ?>">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="zic_export_csv" />
						<?php wp_nonce_field( 'zic_export_csv' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Export All Invoices (CSV)', 'zorderz' ); ?></button>
					</form>
				</div>
			</div>

			<?php if ( empty( $rows ) ) : ?>
				<div style="background:#fff;border:1px dashed #bbb;padding:24px;text-align:center;border-radius:8px;">
					<p style="margin:0 0 12px"><?php esc_html_e( 'No invoices yet.', 'zorderz' ); ?></p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=zic_new_invoice' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Create Your First Invoice', 'zorderz' ); ?></a>
				</div>
			<?php else : ?>
			<div style="overflow-x:auto"><table class="widefat striped">
				<thead><tr><th>ID</th><th><?php esc_html_e( 'Client', 'zorderz' ); ?></th><th><?php esc_html_e( 'Amount', 'zorderz' ); ?></th><th><?php esc_html_e( 'Refunded', 'zorderz' ); ?></th><th><?php esc_html_e( 'Status', 'zorderz' ); ?></th><th><?php esc_html_e( 'Pay URL', 'zorderz' ); ?></th><th><?php esc_html_e( 'Refund', 'zorderz' ); ?></th></tr></thead>
				<tbody>
				<?php
				foreach ( $rows as $r ) :
					$cur  = (string) ( $r['currency'] ?? '' );
					$mine = $pays[ (int) $r['id'] ] ?? array();
					$is   = $of( $r );   // what its payments add up to, whatever an earlier version wrote on it
					$pay  = $is['by'];
					?>
				<tr>
					<td><?php echo (int) $r['id']; ?></td>
					<td><?php echo esc_html( ZIC_Links::client( $r ) ); ?><br><small><?php echo esc_html( $r['client_email'] ); ?></small></td>
					<td><?php echo esc_html( ZIC_Money::text( $r['amount_cents'], $cur ) ); ?></td>
					<td><?php echo esc_html( ZIC_Money::text( $is['back'], $pay ? $pay['currency'] : $cur ) ); ?></td>
					<td><?php
					echo esc_html( self::status_words( $is['status'], $is['back'] ) );
					if ( $pay && 'check' === $is['status'] ) {
						/* translators: 1: an amount of money the invoice asks, 2: the amount that came in */
						echo '<br><small>' . esc_html( sprintf( __( 'asked %1$s, got %2$s', 'zorderz' ), ZIC_Money::text( $r['amount_cents'], $cur ), ZIC_Money::text( $pay['amount_cents'], $pay['currency'] ) ) ) . '</small>';
					}
					?></td>
					<td><?php if ( ZIC_DB::REPLACED === $r['status'] ) : ?><?php esc_html_e( 'closed', 'zorderz' ); ?><?php else : ?><a href="<?php echo esc_url( home_url( '/pay/' . rawurlencode( $r['token'] ) ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'open', 'zorderz' ); ?></a><?php endif; ?></td>
					<td><?php
					if ( $pay && $is['back'] < (int) $pay['amount_cents'] ) {
						self::refund_form( $pay, $mine );
					} elseif ( $pay ) {
						self::ask_form( $mine );
					} else {
						echo '–';
					}
					?></td>
				</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** The hidden part of a Refund form: which payment of which invoice, and what this page shows of all of them. */
	private static function refund_fields( array $p, array $all ): void {
		?>
							<input type="hidden" name="action" value="zic_refund" />
							<input type="hidden" name="invoice_id" value="<?php echo (int) $p['invoice_id']; ?>" />
							<input type="hidden" name="payment_id" value="<?php echo (int) $p['id']; ?>" />
							<input type="hidden" name="seen" value="<?php echo esc_attr( ZIC_Refunds::seen( $all ) ); ?>" />
							<?php wp_nonce_field( 'zic_refund', '_wpnonce', true, true ); ?>
		<?php
	}

	/** The Refund button of one payment. $all: the payments of its invoice. $whole: the whole amount is filled in (a second payment goes back whole). */
	private static function refund_form( array $p, array $all, bool $whole = false ): void {
		$left = ZIC_Money::plain( max( 0, (int) $p['amount_cents'] - (int) $p['refunded_cents'] ), $p['currency'] );
		$step = ZIC_Money::step( $p['currency'] );
		?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:4px;align-items:center">
							<?php self::refund_fields( $p, $all ); ?>
							<input type="number" step="<?php echo esc_attr( $step ); ?>" min="<?php echo esc_attr( $step ); ?>" max="<?php echo esc_attr( $left ); ?>" name="amount" required placeholder="<?php echo esc_attr( $left ); ?>"<?php echo $whole ? ' value="' . esc_attr( $left ) . '"' : ''; ?> style="width:110px" aria-label="<?php esc_attr_e( 'Amount to give back', 'zorderz' ); ?>" />
							<button class="button button-small" type="submit"><?php esc_html_e( 'Refund', 'zorderz' ); ?></button>
						</form>
		<?php
	}

	/**
	 * An invoice with nothing left to give back, as this page has it. That can be more than what went back: an earlier version
	 * wrote one refund on every payment of an invoice, and a refund can fail at the bank days later.
	 */
	private static function ask_form( array $all ): void {
		?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::refund_fields( $all[0], $all ); ?>
							<button class="button button-small" type="submit" name="ask" value="1"><?php esc_html_e( 'Check with the card service', 'zorderz' ); ?></button>
							<?php if ( count( $all ) > 1 ) : ?>
								<?php /* translators: %d: how many payments */ ?>
								<br><small><?php echo esc_html( sprintf( __( '%d payments came in for this invoice', 'zorderz' ), count( $all ) ) ); ?></small>
							<?php endif; ?>
						</form>
		<?php
	}

	public static function render_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$fb_status        = class_exists( 'ZIC_FreshBooks_OAuth' ) ? ZIC_FreshBooks_OAuth::token_status_label() : '–';
		$default_redirect = class_exists( 'ZIC_FreshBooks_OAuth' ) ? ZIC_FreshBooks_OAuth::default_redirect_uri() : '';
		$flash            = isset( $_GET['zic_fb'] ) ? sanitize_text_field( wp_unslash( $_GET['zic_fb'] ) ) : '';
		?>
		<div class="wrap">
			<h1>Invoice Creator: Settings</h1>
			<?php settings_errors(); // "Settings saved.", or why something was not ?>
			<?php if ( 'connected' === $flash ) : ?>
				<div class="notice notice-success is-dismissible"><p>FreshBooks connected successfully.</p></div>
			<?php elseif ( 'state_mismatch' === $flash ) : ?>
				<div class="notice notice-error is-dismissible"><p>OAuth state mismatch. Try again.</p></div>
			<?php elseif ( 'exchange_failed' === $flash ) : ?>
				<div class="notice notice-error is-dismissible"><p>OAuth token exchange failed. Check error log.</p></div>
			<?php elseif ( 'not_configured' === $flash ) : ?>
				<div class="notice notice-warning is-dismissible"><p>Set Client ID + Client Secret below before connecting.</p></div>
			<?php endif; ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'zic_settings_group' ); ?>

				<h2>Payments (Stripe)</h2>
				<?php if ( self::stripe_managed_elsewhere() ) : ?>
				<p>Managed in <a href="<?php echo esc_url( ZDZ_Core_Credentials::page_url() ); ?>">Zorderz → Credentials</a>: the Stripe keys are changed there, for every app at once.</p>
				<?php else : ?>
				<table class="form-table">
					<tr><th>Publishable Key</th><td><input type="text" name="zic_stripe_publishable" value="<?php echo esc_attr( get_option( 'zic_stripe_publishable' ) ); ?>" size="60" placeholder="pk_live_..." /></td></tr>
					<tr><th>Secret Key</th><td><?php echo self::secret_input( 'zic_stripe_secret' ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?></td></tr>
					<tr><th>Webhook Secret</th><td><?php echo self::secret_input( 'zic_stripe_webhook_secret' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<tr>
						<th>Connected Account ID (optional)</th>
						<td>
							<input type="text" name="zic_stripe_connected_account" value="<?php echo esc_attr( get_option( 'zic_stripe_connected_account' ) ); ?>" size="40" placeholder="acct_..." />
							<p class="description">For Stripe Connect. Leave blank to charge to this site's own Stripe account (no platform fee applies).</p>
						</td>
					</tr>
				</table>
				<?php endif; ?>

				<h2>Platform fee</h2>
				<table class="form-table">
					<tr>
						<th><label for="zic_platform_fee_percent">Platform fee (%)</label></th>
						<td>
							<input type="number" step="0.001" min="0" max="100" id="zic_platform_fee_percent" name="zic_platform_fee_percent" value="<?php echo esc_attr( get_option( 'zic_platform_fee_percent', '0' ) ); ?>" style="width:120px" />
							<p class="description">
								Optional application fee retained by this site on each payment, taken via Stripe Connect.
								<strong>Default 0 (off).</strong> A fee applies only when a Connected Account ID is set above; with no connected account it is ignored.
								Example: <code>2</code> means 2%.
							</p>
						</td>
					</tr>
				</table>

				<h2>Payment page</h2>
				<table class="form-table">
					<tr>
						<th><label for="zic_return_url">Thank-you / return URL</label></th>
						<td>
							<input type="url" id="zic_return_url" name="zic_return_url" value="<?php echo esc_attr( get_option( 'zic_return_url', '' ) ); ?>" size="80" placeholder="https://" />
							<p class="description">Where customers go after a successful payment. Leave blank to show the built-in on-site thank-you page. Must be a full URL.</p>
						</td>
					</tr>
					<?php ZIC_Words::rows( array( 'thanks_heading', 'thanks_text' ) ); ?>
				</table>

				<h2>FreshBooks (OAuth 2.0)</h2>
				<p><strong>Token status:</strong> <?php echo esc_html( $fb_status ); ?></p>
				<table class="form-table">
					<tr><th>Client ID</th><td><input type="text" name="zic_fb_client_id" value="<?php echo esc_attr( get_option( 'zic_fb_client_id' ) ); ?>" size="60" /></td></tr>
					<tr><th>Client Secret</th><td><?php echo self::secret_input( 'zic_fb_client_secret' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<tr><th>Redirect URI</th><td><input type="text" name="zic_fb_redirect_uri" value="<?php echo esc_attr( get_option( 'zic_fb_redirect_uri', $default_redirect ) ); ?>" size="80" /><p class="description">Default: <code><?php echo esc_html( $default_redirect ); ?></code></p></td></tr>
					<tr><th>Account ID</th><td><input type="text" name="zic_freshbooks_account_id" value="<?php echo esc_attr( get_option( 'zic_freshbooks_account_id' ) ); ?>" size="40" /></td></tr>
					<tr><th>Access token (used while not connected)</th><td><?php echo self::secret_input( 'zic_freshbooks_token' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
				</table>

				<h2>Notifications</h2>
				<table class="form-table">
					<tr><th>Merchant Email</th><td><input type="email" name="zic_notify_email" value="<?php echo esc_attr( get_option( 'zic_notify_email' ) ); ?>" size="40" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" /></td></tr>
					<?php ZIC_Words::rows( array( 'receipt_subject', 'receipt_text' ) ); ?>
				</table>

				<?php submit_button( 'Save Settings' ); ?>
			</form>

			<h2>Connect FreshBooks</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zic_fb_oauth_start" />
				<?php wp_nonce_field( 'zic_fb_oauth_start' ); ?>
				<p><button type="submit" class="button button-primary" <?php echo class_exists( 'ZIC_FreshBooks_OAuth' ) && ZIC_FreshBooks_OAuth::is_configured() ? '' : 'disabled'; ?>>Connect FreshBooks (OAuth)</button></p>
			</form>
		</div>
		<?php
	}

	public static function render_events() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$events = class_exists( 'ZIC_DB' ) ? ZIC_DB::recent_webhook_events( 100 ) : array();
		echo '<div class="wrap"><h1>Stripe Webhook Events (last 100)</h1>';
		if ( empty( $events ) ) {
			echo '<p>No webhook events received yet.</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Received</th><th>Type</th><th>Event ID</th></tr></thead><tbody>';
		foreach ( (array) $events as $e ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td><code>%s</code></td></tr>',
				esc_html( empty( $e['created_at'] ) ? '' : get_date_from_gmt( (string) $e['created_at'] ) ),
				esc_html( $e['type'] ?? '' ),
				esc_html( $e['stripe_event_id'] ?? '' )
			);
		}
		echo '</tbody></table></div>';
	}
}
