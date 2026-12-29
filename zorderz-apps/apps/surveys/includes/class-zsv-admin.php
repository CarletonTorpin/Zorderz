<?php
/**
 * Zorderz Surveys — settings page.
 *
 * Every business-specific value (the operator's name, the exclusion list, the review
 * URLs + routing rule, the grace windows, the resurvey cooldown, the safety-floor
 * policy) is a field here. Review destinations + the sender identity are NOT duplicated:
 * those live in the theme's Business Profile and are only shown as read-only hints.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zsv-options.php';

class ZSV_Admin {

	const PAGE = 'zsv-settings';
	const GROUP = 'zsv_settings';

	/** How many e-mailed customers the "send again" list shows (the most recently e-mailed). */
	const SENT_LISTED = 50;

	/** How many follow-ups not e-mailed yet are looked through for one held back by its address (the newest). */
	const HELD_LOOKED = 200;

	/** Call outcomes that earn the review e-mail. */
	const EARNED = array( 'satisfied', 'no_primary_account' );

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_zsv_test_email', array( __CLASS__, 'ajax_test_email' ) );
	}

	/** The review e-mail, to the administrator who asks for it: their own address, never one a request names. */
	public static function ajax_test_email(): void {
		check_ajax_referer( ZSV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! ZSV_Dashboard::can_see( get_current_user_id() ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		$to = (string) wp_get_current_user()->user_email;
		$r  = ( new ZSV_Survey_Manager() )->send_test( $to );
		if ( $r['sent'] < 1 ) {
			wp_send_json_error( $r['failed'] > 0
				? __( 'The mail service did not take it. Nothing was sent.', 'zorderz' )
				: __( 'There is nothing to send yet: your account has no email address, or no review page is set up.', 'zorderz' ) );
		}
		/* translators: 1: a number of e-mails, 2: an address */
		wp_send_json_success( array( 'message' => sprintf( _n( '%1$d test email is on its way to %2$s.', '%1$d test emails are on their way to %2$s.', $r['sent'], 'zorderz' ), $r['sent'], $to ) ) );
	}

	/** The script behind "Send again", on this screen only. */
	public static function assets( $hook = '' ): void {
		if ( 'settings_page_' . self::PAGE !== (string) $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( 'zsv-admin', ZSV_URL . 'assets/js/admin.js', array(), zsv_asset_ver( 'assets/js/admin.js' ), true );
		wp_localize_script(
			'zsv-admin',
			'zsvAdmin',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( ZSV_NONCE ),
				'words'   => self::send_again_words(),
			)
		);
	}

	/** What the "send again" question and its answers say. %1$s the customer, %2$s when they were e-mailed, %3$s which send it was. */
	public static function send_again_words(): array {
		return array(
			/* translators: 1: customer's name, 2: when they were e-mailed */
			'ask'         => __( "%1\$s was ALREADY EMAILED (%2\$s).\n\nSend this customer the review request AGAIN?\n\nOK = send again.    Cancel = send nothing.", 'zorderz' ),
			'sending'     => __( 'Sending…', 'zorderz' ),
			/* translators: %3$s: which send this was (2, 3, …) */
			'sent'        => __( 'Sent again (send #%3$s). The CRM has a note saying so.', 'zorderz' ),
			'sent_first'  => __( 'Sent. The CRM has a note saying a person asked for it.', 'zorderz' ),
			'unrecorded'  => __( 'Sent again, but the time could not be saved on the record. Do not send again.', 'zorderz' ),
			'in_progress' => __( 'Another send to this customer is running right now: not sent again.', 'zorderz' ),
			'lock'        => __( 'Could not make sure this customer is emailed only once just now: not sent. Try again in a minute.', 'zorderz' ),
			'unreadable'  => __( 'Could not read this customer\'s record just now: not sent.', 'zorderz' ),
			/* translators: %2$s: when the address was e-mailed since */
			'since'       => __( 'This address was emailed on %2$s, after the time shown here: not sent again. Reload the page and decide again.', 'zorderz' ),
			'crm_closed'  => __( 'The lead is closed as lost or cancelled in the CRM: not sent.', 'zorderz' ),
			'held'        => __( 'Not sent: this customer\'s call outcome, address or review destination holds the email back.', 'zorderz' ),
			'failed'      => __( 'The mail service did not take it. Nothing was sent.', 'zorderz' ),
			'refused'     => __( 'Not sent again: only an administrator can ask for a second email.', 'zorderz' ),
			'test_error'  => __( 'The site did not answer. Try again in a minute.', 'zorderz' ),
			'error'       => __( 'That did not work. Nothing is known to have been sent; check the list before trying again.', 'zorderz' ),
		);
	}

	/** One row of the "send again" list, from a survey row. $other is ZSV_Send_Once::marks()'s answer for it. */
	private static function listed( array $r, string $at, int $sends, ?array $other ): array {
		return array(
			'id'       => (int) $r['id'],
			'name'     => trim( ( $r['first_name'] ?? '' ) . ' ' . ( $r['last_name'] ?? '' ) ),
			'at'       => ZSV_Settings::stamp_local( $at ),
			'sends'    => $sends,
			'other_at' => $other ? ZSV_Settings::stamp_local( $other['at'] ) : '',   // a NEWER e-mail to this address, on another follow-up
			'other_id' => $other ? $other['id'] : 0,
			'seen'     => $other ? $other['at'] : $at,                    // the last-e-mailed time the row shows, whole: sent back with "send again"
		);
	}

	/**
	 * The customers most recently e-mailed, for the "send again" list, and before them the ones held back
	 * only because their address was e-mailed on another follow-up. A customer whose e-mail went but whose
	 * record would not take the time (the remembered list) is e-mailed all the same, so they are listed too.
	 *
	 * @return array[] Rows as listed() makes them.
	 */
	public static function sent_rows(): array {
		global $wpdb;
		$t     = ZSV_DB::leads_table();
		$apart = array();
		foreach ( ZSV_Send_Once::unrecorded() as $id => $when ) {
			if ( (int) $id > 0 && is_scalar( $when ) && '' !== trim( (string) $when ) ) {
				$apart[ (int) $id ] = trim( (string) $when );
			}
		}

		$remembered = array();
		if ( $apart ) {
			$ids   = array_slice( array_reverse( array_keys( $apart ) ), 0, self::SENT_LISTED );
			$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$remembered = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, batch_id, first_name, last_name, email, email_sent_at, email_send_log FROM {$t} WHERE id IN ({$marks})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $t is $wpdb->prefix plus a fixed table name; $marks is one %d for each id handed to prepare().
					$ids
				),
				ARRAY_A
			);
		}
		$sent = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, batch_id, first_name, last_name, email, email_sent_at, email_send_log FROM {$t} WHERE email_sent_at IS NOT NULL ORDER BY email_sent_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
				self::SENT_LISTED
			),
			ARRAY_A
		);
		$waiting = self::waiting_rows();
		$other   = ZSV_Send_Once::marks( array_merge( $remembered, $sent, $waiting ) );

		$out = array();
		foreach ( $waiting as $r ) {
			$id = (int) $r['id'];
			if ( isset( $other[ $id ] ) && '' === ZSV_Send_Once::last_emailed( $r, $apart ) ) {
				$out[ $id ] = self::listed( $r, '', 0, $other[ $id ] );
			}
		}
		foreach ( array( true, false ) as $only_kept ) {
			foreach ( $only_kept ? $remembered : $sent as $r ) {
				$id   = (int) $r['id'];
				$at   = ZSV_Send_Once::last_emailed( (array) $r, $apart );
				$kept = $at !== ZSV_Send_Once::emailed_at( (array) $r );   // the newest send is one its record would not take
				if ( '' === $at || isset( $out[ $id ] ) || ( $only_kept && ! $kept ) ) {
					continue;
				}
				$out[ $id ] = self::listed( $r, $at, max( 1, count( ZSV_Send_Once::send_log( (array) $r ) ) + ( $kept ? 1 : 0 ) ), $other[ $id ] ?? null );
			}
		}
		return array_slice( array_values( $out ), 0, self::SENT_LISTED );
	}

	/** The newest follow-ups whose call earned the review e-mail and that were neither e-mailed, reviewed nor closed yet. */
	private static function waiting_rows(): array {
		global $wpdb;
		$t = ZSV_DB::leads_table();
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name; every value is a placeholder.
				"SELECT id, batch_id, first_name, last_name, email, email_sent_at, email_send_log FROM {$t}
				 WHERE operator_status IN (%s, %s) AND email_sent_at IS NULL AND ( review_left = 0 OR review_left IS NULL )
				   AND ( crm_status IS NULL OR LOWER(crm_status) NOT IN ('won','lost','cancelled','canceled','deleted') )
				 ORDER BY created_at DESC LIMIT %d",
				self::EARNED[0],
				self::EARNED[1],
				self::HELD_LOOKED
			),
			ARRAY_A
		);
	}

	/** When a row's customer was e-mailed, in words: on this follow-up, on another, or both. Plain text. */
	private static function emailed_words( array $r ): string {
		if ( '' === $r['other_at'] ) {
			return $r['at'];
		}
		if ( '' === $r['at'] ) {
			/* translators: 1: date and time, 2: the number of the other follow-up */
			return sprintf( __( '%1$s, on another follow-up (#%2$d)', 'zorderz' ), $r['other_at'], $r['other_id'] );
		}
		/* translators: 1: when this follow-up was e-mailed, 2: a newer date and time, 3: the number of the other follow-up */
		return sprintf( __( '%1$s. Newer on another follow-up: %2$s (#%3$d)', 'zorderz' ), $r['at'], $r['other_at'], $r['other_id'] );
	}

	/**
	 * "Review e-mails already sent": the one place a person can ask for a second e-mail to a
	 * customer. One customer at a time, behind a question (assets/js/admin.js); the site then
	 * sends it as "send again" (ZSV_Dashboard::asked_again, an administrator only), for the time
	 * the row shows and nothing newer.
	 */
	private static function render_sent(): void {
		$rows = self::sent_rows();
		?>
		<h2><?php esc_html_e( 'Review emails already sent', 'zorderz' ); ?></h2>
		<p class="description"><?php
			/* translators: %d: a number of days */
			echo esc_html( sprintf( __( 'A person is sent the review request once: a customer who was emailed is not emailed again, and neither is another follow-up with the same address for %d days. To send it to one of them all the same, press Send again: you are asked first, and the CRM lead gets a note saying so.', 'zorderz' ), ZSV_Settings::once_per_address_days() ) );
		?></p>
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'No review email has been sent yet.', 'zorderz' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped" id="zsv-sent" style="max-width:860px">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Customer', 'zorderz' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Emailed', 'zorderz' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Sends', 'zorderz' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Send again', 'zorderz' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td><?php echo esc_html( '' !== $r['name'] ? $r['name'] : '#' . $r['id'] ); ?></td>
					<td><?php echo esc_html( self::emailed_words( $r ) ); ?></td>
					<td class="zsv-sends"><?php echo esc_html( (string) $r['sends'] ); ?></td>
					<td>
						<button type="button" class="button zsv-send-again" data-id="<?php echo esc_attr( (string) $r['id'] ); ?>" data-name="<?php echo esc_attr( '' !== $r['name'] ? $r['name'] : '#' . $r['id'] ); ?>" data-at="<?php echo esc_attr( self::emailed_words( $r ) ); ?>" data-seen="<?php echo esc_attr( $r['seen'] ); ?>"><?php esc_html_e( 'Send again…', 'zorderz' ); ?></button>
						<span class="zsv-send-again-result" role="status" aria-live="polite"></span>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	public static function menu(): void {
		add_options_page(
			__( 'Surveys', 'zorderz' ),
			__( 'Surveys', 'zorderz' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/** Register every option with a sanitizer. */
	public static function register(): void {
		$opts = array(
			'zsv_operator_user_id'       => 'intval',
			'zsv_operator_crm_user_id'   => 'intval',
			'zsv_operator_name'          => 'sanitize_text_field',
			'zsv_operator_match'         => 'sanitize_text_field',
			'zsv_excluded_companies'     => array( __CLASS__, 'sanitize_lines' ),
			'zsv_do_not_survey_tag'      => 'sanitize_text_field',
			'zsv_review_routing'         => 'sanitize_text_field',
			'zsv_review_deeplink_domains' => array( __CLASS__, 'sanitize_lines' ),
			'zsv_review_url_primary'     => 'esc_url_raw',
			'zsv_review_url_custom'      => 'esc_url_raw',
			ZSV_Settings::INVITE_OPTION  => array( __CLASS__, 'sanitize_invite_words' ),
			'zsv_grace_hours_callback'   => 'intval',
			'zsv_grace_hours_default'    => 'intval',
			'zsv_resurvey_cooldown_days' => 'intval',
			'zsv_once_per_address_days'  => array( __CLASS__, 'sanitize_once_days' ),
			'zsv_fetch_lookback_days'    => 'intval',
			'zsv_batch_size'             => 'intval',
			'zsv_copies_first'           => array( __CLASS__, 'sanitize_switch' ),
			'zsv_copy_max_age_days'      => array( __CLASS__, 'sanitize_copy_age' ),
			'zsv_allow_system_close_won' => array( __CLASS__, 'sanitize_bool' ),
			'zsv_email_without_call'     => array( __CLASS__, 'sanitize_bool' ),
			'zsv_generic_work_phrase'    => 'sanitize_text_field',
			'zsv_greviews_lookback_days'  => array( __CLASS__, 'sanitize_lookback_days' ),
			'zsv_greviews_candidate_days' => array( __CLASS__, 'sanitize_candidate_days' ),
		);
		foreach ( array_keys( ZSV_Options::all() ) as $name ) {
			$opts[ $name ] = ZSV_Options::saver( $name );
		}
		foreach ( $opts as $name => $cb ) {
			register_setting( self::GROUP, $name, array( 'sanitize_callback' => $cb ) );
		}
	}

	public static function sanitize_lines( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\r\n,]+/', $value );
		}
		$out = array();
		foreach ( (array) $value as $v ) {
			$v = trim( sanitize_text_field( (string) $v ) );
			if ( '' !== $v ) {
				$out[] = $v;
			}
		}
		return $out;
	}

	public static function sanitize_bool( $value ): bool {
		return ! empty( $value );
	}

	/** Whole days inside a range; anything else (blank, a word, out of range) is the default. */
	public static function days_in( $value, int $min, int $max, int $default ): int {
		$v = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $v || ! ctype_digit( $v ) ) {
			return $default;
		}
		$n = (int) $v;
		return ( $n < $min || $n > $max ) ? $default : $n;
	}

	/** Days one review e-mail holds an address: whole days, never under the floor; blank or a word is the default. */
	public static function sanitize_once_days( $value ): int {
		$v = is_scalar( $value ) ? trim( (string) $value ) : '';
		return ctype_digit( $v ) ? max( ZSV_Settings::ONCE_DAYS_FLOOR, min( ZSV_Settings::ONCE_DAYS_MAX, (int) $v ) ) : ZSV_Settings::ONCE_DAYS;
	}

	/** A switch that is on by default: kept as '1' or '0', since a stored false would read as "never set". */
	public static function sanitize_switch( $value ): string {
		return empty( $value ) ? '0' : '1';
	}

	/** The review e-mail's words: a blank one, or one that cannot be used, is left out and Core's is sent; the page says which. */
	public static function sanitize_invite_words( $value ): array {
		$out  = array();
		$left = array();
		foreach ( is_array( $value ) ? $value : array() as $k => $v ) {
			$w = ZSV_Settings::invite_word( (string) $k, $v );
			if ( null !== $w && '' !== $w ) {
				$out[ $k ] = $w;
			} elseif ( null === $w && is_scalar( $v ) ) {
				$left[] = '"' . ( function_exists( 'mb_substr' ) ? mb_substr( (string) $v, 0, 60 ) : substr( (string) $v, 0, 60 ) ) . '"';
			}
		}
		if ( $left && function_exists( 'add_settings_error' ) ) {
			/* translators: %s: what was typed, in quotes */
			add_settings_error( ZSV_Settings::INVITE_OPTION, 'zsv_invite_words', esc_html( sprintf( __( 'The review email: %s was not kept, so the usual words are sent there. Leave out < and >, and keep to the length of the box.', 'zorderz' ), implode( ', ', $left ) ) ) );
		}
		return $out;
	}

	public static function sanitize_copy_age( $value ): int {
		return self::days_in( $value, 1, ZSV_Settings::COPY_AGE_DAYS_MAX, ZSV_Settings::COPY_AGE_DAYS );
	}

	public static function sanitize_lookback_days( $value ): int {
		return self::days_in( $value, 1, 365, 60 );
	}

	public static function sanitize_candidate_days( $value ): int {
		return self::days_in( $value, 1, 730, 120 );
	}

	/** One line saying where the business's own Google reviews stand, for the settings screen. */
	public static function google_reviews_line(): string {
		if ( ! class_exists( 'ZSV_Google_Reviews' ) || ! ZSV_Google_Reviews::ready() ) {
			return __( 'Not connected. Connect Google Business Profile under Zorderz → Credentials and the Surveys widget starts listing new reviews; until then nothing is asked of Google.', 'zorderz' );
		}
		return ZSV_Google_Reviews::automatic()
			? __( 'Connected. Automatic recording is ON: a review that matches exactly one surveyed customer by full name is recorded without a tap. An administrator switches this in the Surveys widget.', 'zorderz' )
			: __( 'Connected. Watch-only: new reviews are listed in the Surveys widget and nothing is recorded until a person presses Confirm. An administrator can switch automatic recording on there.', 'zorderz' );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$profile_hint = '';
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$g = (string) ZDZ_Business_Profile::get( 'web.review_google', '' );
			$p = (string) ZDZ_Business_Profile::get( 'web.review_page', '' );
			$profile_hint = sprintf(
				/* translators: 1: primary review URL, 2: custom review URL */
				__( 'From the Business Profile. Primary review page: %1$s. Your own rating page: %2$s.', 'zorderz' ),
				$g !== '' ? esc_html( $g ) : __( 'none', 'zorderz' ),
				$p !== '' ? esc_html( $p ) : __( 'none', 'zorderz' )
			);
		}
		$excluded = (array) get_option( 'zsv_excluded_companies', array() );
		$domains  = (array) get_option( 'zsv_review_deeplink_domains', array() );
		$routing  = (string) get_option( 'zsv_review_routing', 'auto' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Satisfaction Surveys', 'zorderz' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">

					<tr><th colspan="2"><h2><?php esc_html_e( 'Survey operator', 'zorderz' ); ?></h2>
						<p class="description"><?php esc_html_e( 'The person who calls customers and logs outcomes in the CRM. New survey leads are assigned to them; their CRM notes drive the status.', 'zorderz' ); ?></p></th></tr>
					<tr><th><label for="zsv_operator_user_id"><?php esc_html_e( 'Operator user', 'zorderz' ); ?></label></th>
						<td><?php wp_dropdown_users( array( 'name' => 'zsv_operator_user_id', 'id' => 'zsv_operator_user_id', 'selected' => ZSV_Settings::operator_user_id(), 'show_option_none' => __( '(none)', 'zorderz' ), 'option_none_value' => 0 ) ); ?></td></tr>
					<tr><th><label for="zsv_operator_name"><?php esc_html_e( 'Operator name (optional)', 'zorderz' ); ?></label></th>
						<td><input type="text" id="zsv_operator_name" name="zsv_operator_name" class="regular-text" value="<?php echo esc_attr( get_option( 'zsv_operator_name', '' ) ); ?>" /></td></tr>
					<tr><th><label for="zsv_operator_match"><?php esc_html_e( 'How CRM notes name them (optional)', 'zorderz' ); ?></label></th>
						<td><input type="text" id="zsv_operator_match" name="zsv_operator_match" class="regular-text" value="<?php echo esc_attr( get_option( 'zsv_operator_match', '' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'A part of the name that stands on their notes in the CRM; capitals do not matter. Blank: the operator\'s name.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_operator_crm_user_id"><?php esc_html_e( 'Their user number in the CRM (optional)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_operator_crm_user_id" name="zsv_operator_crm_user_id" value="<?php echo esc_attr( (string) get_option( 'zsv_operator_crm_user_id', 0 ) ); ?>" min="0" /></td></tr>

					<tr><th colspan="2"><h2><?php esc_html_e( 'Exclusions', 'zorderz' ); ?></h2></th></tr>
					<tr><th><label for="zsv_excluded_companies"><?php esc_html_e( 'Names and emails to leave out', 'zorderz' ); ?></label></th>
						<td><textarea id="zsv_excluded_companies" name="zsv_excluded_companies" rows="4" class="large-text" placeholder="<?php esc_attr_e( 'one per line', 'zorderz' ); ?>"><?php echo esc_textarea( implode( "\n", $excluded ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'A customer whose name or email contains one of these is skipped. Add whom you never survey.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_do_not_survey_tag"><?php esc_html_e( 'Do-not-survey CRM tag', 'zorderz' ); ?></label></th>
						<td><input type="text" id="zsv_do_not_survey_tag" name="zsv_do_not_survey_tag" class="regular-text" value="<?php echo esc_attr( get_option( 'zsv_do_not_survey_tag', 'Do Not Survey' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'A customer whose CRM contact has this tag is left out of every batch. Blank: there is no such tag, and the CRM is not asked.', 'zorderz' ); ?></p></td></tr>

					<tr><th colspan="2"><h2><?php esc_html_e( 'Review destination', 'zorderz' ); ?></h2>
						<?php if ( $profile_hint ) : ?><p class="description"><?php echo esc_html( $profile_hint ); ?></p><?php endif; ?></th></tr>
					<tr><th><label for="zsv_review_routing"><?php esc_html_e( 'Which page an email leads to', 'zorderz' ); ?></label></th>
						<td><select id="zsv_review_routing" name="zsv_review_routing">
							<?php foreach ( array( 'auto' => __( 'By the email address (see below)', 'zorderz' ), 'primary_only' => __( 'Always the primary review page', 'zorderz' ), 'custom_only' => __( 'Always your own rating page', 'zorderz' ), 'off' => __( 'Off (no review link)', 'zorderz' ) ) as $k => $label ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $routing, $k ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></td></tr>
					<tr><th><label for="zsv_review_deeplink_domains"><?php esc_html_e( 'Email domains for the primary page', 'zorderz' ); ?></label></th>
						<td><textarea id="zsv_review_deeplink_domains" name="zsv_review_deeplink_domains" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'one email domain per line', 'zorderz' ); ?>"><?php echo esc_textarea( implode( "\n", $domains ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'When the email address decides: customers with an address on these domains are led to the primary review page, everyone else to your own rating page. Empty: nobody is singled out by address.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_review_url_primary"><?php esc_html_e( 'Address of the primary review page', 'zorderz' ); ?></label></th>
						<td><input type="url" id="zsv_review_url_primary" name="zsv_review_url_primary" class="regular-text" value="<?php echo esc_attr( get_option( 'zsv_review_url_primary', '' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Used only while the Business Profile names no review page.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_review_url_custom"><?php esc_html_e( 'Address of your own rating page', 'zorderz' ); ?></label></th>
						<td><input type="url" id="zsv_review_url_custom" name="zsv_review_url_custom" class="regular-text" value="<?php echo esc_attr( get_option( 'zsv_review_url_custom', '' ) ); ?>" /></td></tr>

					<tr><th colspan="2"><h2><?php esc_html_e( 'Review email', 'zorderz' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Your own words. Blank sends the text shown in grey. {business} is your trading name, {work} is what was done, in a few words ("your recent repair").', 'zorderz' ); ?></p></th></tr>
					<?php
					$own    = (array) get_option( ZSV_Settings::INVITE_OPTION, array() );
					$core   = ZSV_Settings::invite_defaults();
					$labels = array(
						'subject'       => __( 'Subject', 'zorderz' ),
						'message'       => __( 'Message, after the greeting', 'zorderz' ),
						'button_review' => __( 'Button to the primary review page', 'zorderz' ),
						'button_rate'   => __( 'Button to your own rating page', 'zorderz' ),
						'signoff'       => __( 'Sign-off, under the button (optional)', 'zorderz' ),
						'last_line'     => __( 'Last line, in small letters (optional), for example how to get no more of these emails', 'zorderz' ),
						'subject_rate'  => __( 'Another subject when the email leads to your own rating page (optional)', 'zorderz' ),
						'message_rate'  => __( 'Another message for that email (optional)', 'zorderz' ),
						'no_account'    => __( 'One more sentence there for a customer who has no account at the primary review site (optional)', 'zorderz' ),
					);
					foreach ( $labels as $k => $label ) :
						?>
					<tr><th><label for="zsv_invite_<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td><input type="text" id="zsv_invite_<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( ZSV_Settings::INVITE_OPTION . '[' . $k . ']' ); ?>" class="large-text" value="<?php echo esc_attr( (string) ( $own[ $k ] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( $core[ $k ] ); ?>" maxlength="<?php echo esc_attr( (string) ZSV_Settings::INVITE_WORDS[ $k ] ); ?>" /></td></tr>
					<?php endforeach; ?>

					<?php ZSV_Options::render(); ?>

					<tr><th colspan="2"><h2><?php esc_html_e( 'Times and sizes', 'zorderz' ); ?></h2></th></tr>
					<tr><th><?php esc_html_e( 'The call comes first', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zsv_email_without_call" value="1" <?php checked( ZSV_Settings::email_without_call() ); ?> />
						<?php esc_html_e( 'Offer the review email for customers nobody has called yet, too.', 'zorderz' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off: only a customer whose call went well is offered. Tick it if your business does not call its customers after the work. A call note that asks for care still holds the email back.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_grace_hours_callback"><?php esc_html_e( 'Wait after a call that did not reach them (hours)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_grace_hours_callback" name="zsv_grace_hours_callback" value="<?php echo esc_attr( (string) ZSV_Settings::grace_hours_callback() ); ?>" min="1" /></td></tr>
					<tr><th><label for="zsv_grace_hours_default"><?php esc_html_e( 'Wait for every other follow-up (hours)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_grace_hours_default" name="zsv_grace_hours_default" value="<?php echo esc_attr( (string) ZSV_Settings::grace_hours_default() ); ?>" min="1" /></td></tr>
					<tr><th><label for="zsv_resurvey_cooldown_days"><?php esc_html_e( 'Days before the same customer is surveyed again', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_resurvey_cooldown_days" name="zsv_resurvey_cooldown_days" value="<?php echo esc_attr( (string) get_option( 'zsv_resurvey_cooldown_days', 365 ) ); ?>" min="0" /></td></tr>
					<tr><th><label for="zsv_once_per_address_days"><?php esc_html_e( 'One review email per address (days)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_once_per_address_days" name="zsv_once_per_address_days" value="<?php echo esc_attr( (string) ZSV_Settings::once_per_address_days() ); ?>" min="<?php echo esc_attr( (string) ZSV_Settings::ONCE_DAYS_FLOOR ); ?>" max="<?php echo esc_attr( (string) ZSV_Settings::ONCE_DAYS_MAX ); ?>" />
						<p class="description"><?php esc_html_e( 'After a review email, no other follow-up with the same address is emailed for this long. Default 365, at least 180.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_fetch_lookback_days"><?php esc_html_e( 'Paid invoices looked at (days back)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_fetch_lookback_days" name="zsv_fetch_lookback_days" value="<?php echo esc_attr( (string) ZSV_Settings::fetch_lookback_days() ); ?>" min="1" /></td></tr>
					<tr><th><label for="zsv_batch_size"><?php esc_html_e( 'Customers in a batch', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_batch_size" name="zsv_batch_size" value="<?php echo esc_attr( (string) ZSV_Settings::batch_size() ); ?>" min="1" max="50" /></td></tr>

					<tr><th><?php esc_html_e( 'Where a batch reads', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zsv_copies_first" value="1" <?php checked( ZSV_Settings::copies_first() ); ?> />
						<?php esc_html_e( 'Read the site\'s own copies first, and the billing system for what they lack.', 'zorderz' ); ?></label>
						<p class="description"><?php esc_html_e( 'The copies are the paid invoices Commission keeps (when its invoice copy is on) and the customers Estimates keeps. With them a batch also runs while the billing system is down. Without them it changes nothing.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_copy_max_age_days"><?php esc_html_e( 'Oldest copy used (days)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_copy_max_age_days" name="zsv_copy_max_age_days" value="<?php echo esc_attr( (string) ZSV_Settings::copy_max_age_days() ); ?>" min="1" max="<?php echo esc_attr( (string) ZSV_Settings::COPY_AGE_DAYS_MAX ); ?>" />
						<p class="description"><?php esc_html_e( 'A copy that was brought up to date longer ago than this is not used, even while the billing system is down. Default 14, at most 30.', 'zorderz' ); ?></p></td></tr>

					<tr><th colspan="2"><h2><?php esc_html_e( 'Leads closed by the site', 'zorderz' ); ?></h2></th></tr>
					<tr><th><?php esc_html_e( 'Satisfied customers', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zsv_allow_system_close_won" value="1" <?php checked( ZSV_Settings::allow_system_close_won() ); ?> />
						<?php esc_html_e( 'Close the lead of a satisfied customer as Won when the waiting time is over.', 'zorderz' ); ?></label>
						<p class="description"><?php esc_html_e( 'Ticked or not: a customer who needs attention, was left out, waits for a follow-up, or was never called is shown to a person, and the site never closes that lead by itself.', 'zorderz' ); ?></p></td></tr>

					<tr><th colspan="2"><h2><?php esc_html_e( 'Google reviews', 'zorderz' ); ?></h2>
						<p class="description"><?php echo esc_html( self::google_reviews_line() ); ?></p></th></tr>
					<tr><th><label for="zsv_greviews_lookback_days"><?php esc_html_e( 'Reviews listed (days back)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_greviews_lookback_days" name="zsv_greviews_lookback_days" value="<?php echo esc_attr( (string) ZSV_Settings::greviews_lookback_days() ); ?>" min="1" max="365" />
						<p class="description"><?php esc_html_e( 'Only a review this recent is listed and matched. Default 60.', 'zorderz' ); ?></p></td></tr>
					<tr><th><label for="zsv_greviews_candidate_days"><?php esc_html_e( 'Customers considered (days before the review)', 'zorderz' ); ?></label></th>
						<td><input type="number" id="zsv_greviews_candidate_days" name="zsv_greviews_candidate_days" value="<?php echo esc_attr( (string) ZSV_Settings::greviews_candidate_days() ); ?>" min="1" max="730" />
						<p class="description"><?php esc_html_e( 'Only a customer whose follow-up was opened at most this long before a review can be its writer. Default 120.', 'zorderz' ); ?></p></td></tr>

					<tr><th colspan="2"><h2><?php esc_html_e( 'Words', 'zorderz' ); ?></h2></th></tr>
					<tr><th><label for="zsv_generic_work_phrase"><?php esc_html_e( 'The work, when the invoice does not say', 'zorderz' ); ?></label></th>
						<td><input type="text" id="zsv_generic_work_phrase" name="zsv_generic_work_phrase" class="regular-text" value="<?php echo esc_attr( get_option( 'zsv_generic_work_phrase', '' ) ); ?>" placeholder="<?php esc_attr_e( 'your recent service', 'zorderz' ); ?>" /></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<h2><?php esc_html_e( 'See the review email', 'zorderz' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Sends the email as it is saved now, one for each review page it can lead to, to you and nobody else. Save first.', 'zorderz' ); ?></p>
			<p><button type="button" class="button" id="zsv-test-email"><?php
				/* translators: %s: the signed-in person's own address */
				echo esc_html( sprintf( __( 'Send me a test (%s)', 'zorderz' ), (string) wp_get_current_user()->user_email ) );
			?></button> <span id="zsv-test-result" role="status" aria-live="polite"></span></p>
			<?php self::render_sent(); ?>
		</div>
		<?php
	}
}
