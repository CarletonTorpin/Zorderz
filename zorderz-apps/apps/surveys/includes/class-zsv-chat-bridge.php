<?php
/**
 * Zorderz Surveys — chat/orchestrator bridge.
 *
 * Two verbs, published to the orchestrator registry:
 *   - survey.lookup  (read-only, tier-aware, kiosk-BOUNDED): "what's <customer>'s last
 *     survey?" — returns a DERIVED outcome (reviewed/sent/pending), never an invented
 *     rating. A shared device gets name + high-level status + date only.
 *   - survey.exclude (write, draft->confirm, kiosk HARD REFUSE): record a request not to
 *     survey a customer. preview_exclude() finds the one customer that is meant and what is
 *     still missing before anybody is asked to confirm; only the confirmed turn writes, and
 *     what it answers is what is in the table afterwards.
 *
 * Identity/permission is re-derived server-side; a payload can never widen a caller's
 * tier. Marker tokens are constants (ZSV_MARKER_*), never literals in prose.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Chat_Bridge {

	const SOURCE = 'surveys';

	public static function init(): void {
		// Nothing to hook directly; the engine dispatches via the capability registry.
	}

	/**
	 * Resolve engine-authoritative context. The engine injects user_id/is_kiosk; kiosk
	 * is re-derived from ZDZ_Hierarchy so a payload uid can never impersonate.
	 *
	 * @param array $payload
	 * @return array{user_id:int,is_kiosk:bool}
	 */
	private static function ctx( array $payload ): array {
		$uid      = (int) ( $payload['user_id'] ?? get_current_user_id() );
		$is_kiosk = ! empty( $payload['is_kiosk'] );
		if ( class_exists( 'ZDZ_Hierarchy' ) && $uid > 0 && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			$is_kiosk = true;
		}
		return array( 'user_id' => $uid, 'is_kiosk' => (bool) $is_kiosk );
	}

	/** Can this user see other people's data (dollar figures, salesperson, contact)? */
	private static function can_see_others( int $uid ): bool {
		if ( $uid < 1 ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Data_Permissions' ) && method_exists( 'ZDZ_Data_Permissions', 'can' ) ) {
			return (bool) ZDZ_Data_Permissions::can( $uid, 'view_others_data' );
		}
		return user_can( $uid, 'manage_options' );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * survey.lookup — read-only, kiosk-bounded.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * @param array $payload { query|email, user_id, is_kiosk }
	 * @return array Structured result; never fabricates on empty.
	 */
	public static function lookup_for_chat( array $payload ): array {
		$ctx   = self::ctx( $payload );
		$query = trim( (string) ( $payload['query'] ?? $payload['email'] ?? '' ) );
		if ( '' === $query ) {
			return array( 'ok' => false, 'reason' => 'no_query' );
		}

		global $wpdb;
		$t   = ZSV_DB::leads_table();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT first_name, last_name, email, city, salesperson_name, operator_status, email_sent_at, review_left, review_date, created_at
				 FROM {$t}
				 WHERE email = %s OR CONCAT(first_name,' ',last_name) LIKE %s
				 ORDER BY created_at DESC LIMIT 1",
				strtolower( $query ),
				'%' . $wpdb->esc_like( $query ) . '%'
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return array( 'ok' => true, 'found' => false );
		}

		$outcome = self::derive_outcome( $row );
		$name    = trim( ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) );

		// Kiosk / unprivileged: name + high-level status + date only. No PII, no rep.
		if ( $ctx['is_kiosk'] || ! self::can_see_others( $ctx['user_id'] ) ) {
			return array(
				'ok'      => true,
				'found'   => true,
				'name'    => $name,
				'outcome' => $outcome,
				'date'    => $row['created_at'] ?? '',
			);
		}

		return array(
			'ok'          => true,
			'found'       => true,
			'name'        => $name,
			'email'       => $row['email'] ?? '',
			'city'        => $row['city'] ?? '',
			'salesperson' => $row['salesperson_name'] ?? '',
			'outcome'     => $outcome,
			'operator_status' => $row['operator_status'] ?? '',
			'date'        => $row['created_at'] ?? '',
		);
	}

	/** Derive an honest outcome; never invents a numeric score. */
	private static function derive_outcome( array $row ): string {
		if ( ! empty( $row['review_left'] ) ) {
			return 'reviewed';
		}
		if ( ! empty( $row['email_sent_at'] ) ) {
			return 'invited';
		}
		if ( 'satisfied' === ( $row['operator_status'] ?? '' ) ) {
			return 'confirmed_satisfied';
		}
		return 'pending';
	}

	/* ─────────────────────────────────────────────────────────────────
	 * survey.exclude — write, draft->confirm, kiosk HARD REFUSE.
	 * ────────────────────────────────────────────────────────────────── */

	/** A refusal or a failure: the code for code, the sentence for the person. */
	private static function no( string $reason, string $say, bool $refused = false ): array {
		return array( 'ok' => false, 'success' => false, 'reason' => $reason, 'message' => $say ) + ( $refused ? array( 'refused' => true ) : array() );
	}

	/** Why this person may not leave a customer out, or null when they may. */
	private static function may_not_exclude( array $ctx ): ?array {
		// Shared device: HARD REFUSE a side-effecting verb (safety floor).
		if ( $ctx['is_kiosk'] ) {
			return self::no( 'kiosk_no_side_effects', __( 'A customer cannot be left out of the surveys from the shared device.', 'zorderz' ), true );
		}
		if ( ! self::can_see_others( $ctx['user_id'] ) && ! user_can( $ctx['user_id'], 'manage_options' ) ) {
			return self::no( 'insufficient_capability', __( 'You do not have permission to leave customers out of the surveys.', 'zorderz' ), true );
		}
		return null;
	}

	/**
	 * The customers a name or an email means, newest follow-up first: [ { email, name, city, crm_lead_id } ], one for each
	 * address. An exclusion is kept under the address, so a follow-up without one is not in the list.
	 */
	private static function customers( string $name, string $email ): array {
		global $wpdb;
		$t    = ZSV_DB::leads_table();
		$cols = 'SELECT first_name, last_name, email, city, crm_lead_id FROM ' . $t;
		$rows = '' !== $email
			? $wpdb->get_results( $wpdb->prepare( $cols . ' WHERE email = %s ORDER BY id DESC LIMIT 50', strtolower( $email ) ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $cols holds the app's own table name and fixed column names; the value is a placeholder
			: $wpdb->get_results( $wpdb->prepare( $cols . " WHERE CONCAT(first_name,' ',last_name) LIKE %s AND email <> '' ORDER BY id DESC LIMIT 50", '%' . $wpdb->esc_like( $name ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$at = strtolower( trim( (string) ( $r['email'] ?? '' ) ) );
			if ( '' !== $at && ! isset( $out[ $at ] ) ) {
				$out[ $at ] = array(
					'email'       => $at,
					'name'        => trim( ( $r['first_name'] ?? '' ) . ' ' . ( $r['last_name'] ?? '' ) ),
					'city'        => trim( (string) ( $r['city'] ?? '' ) ),
					'crm_lead_id' => (int) ( $r['crm_lead_id'] ?? 0 ),
				);
			}
		}
		return array_values( $out );
	}

	/**
	 * What leaving this customer out would do, before anybody is asked to confirm it: a question when the customer or the
	 * reason is missing, or when several customers go by the name; else the one customer, by name and address. Writes nothing.
	 *
	 * @param array $payload { customer|name, email, reason, user_id }
	 * @return array the shape a write's `preview` answers in (ZANA_Actions)
	 */
	public static function preview_exclude( array $payload, array $said = array() ): array {
		$no = self::may_not_exclude( self::ctx( $payload ) );
		if ( $no ) {
			return $no;
		}
		$one = static function ( $v ): string { return is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/', ' ', (string) $v ) ) : ''; };
		$name   = mb_substr( $one( $payload['customer'] ?? ( $payload['name'] ?? '' ) ), 0, 120 );
		$email  = $one( $payload['email'] ?? '' );
		$reason = mb_substr( $one( $payload['reason'] ?? '' ), 0, 500 );
		if ( '' === $email && false !== strpos( $name, '@' ) ) {
			list( $name, $email ) = array( '', $name );
		}
		if ( '' === $name && '' === $email ) {
			return self::no( 'no_customer', __( 'Which customer should be left out of the surveys? Give their name or their email.', 'zorderz' ) );
		}
		$who = '' !== $name ? $name : $email;
		if ( '' === $reason ) {
			/* translators: %s: a customer */
			return self::no( 'reason_required', sprintf( __( 'Why should %s be left out? The reason is kept with it, so say it in your message.', 'zorderz' ), $who ) );
		}
		$found = self::customers( $name, $email );
		if ( ! $found && is_email( $email ) ) { // no follow-up yet: the address is left out all the same, before there is one
			$found = array( array( 'email' => strtolower( $email ), 'name' => $name, 'city' => '', 'crm_lead_id' => 0 ) );
			$new   = true;
		}
		if ( ! $found ) {
			/* translators: %s: a customer */
			return self::no( 'not_found', sprintf( __( 'Surveys has no follow-up for %s with an email, so there is nothing to leave out yet. Check the spelling, or give their email.', 'zorderz' ), $who ) );
		}
		if ( count( $found ) > 1 ) {
			$list = array_map( static function ( $c ) { return $c['name'] . ( '' !== $c['city'] ? ', ' . $c['city'] : '' ) . ' (' . $c['email'] . ')'; }, array_slice( $found, 0, 6 ) );
			/* translators: 1: a customer's name, 2: the customers who go by it */
			return self::no( 'several', sprintf( __( 'More than one customer goes by %1$s: %2$s. Which one? Give the email.', 'zorderz' ), $who, implode( '; ', $list ) ) );
		}
		$c     = $found[0];
		$label = '' !== $c['name'] ? $c['name'] : $c['email'];
		$noted = $c['crm_lead_id'] > 0 && class_exists( 'ZSV_Settings' ) && null !== ZSV_Settings::crm();
		$good  = ! isset( $payload['permanent'] ) || ! empty( $payload['permanent'] );
		return array(
			'ok'    => true,
			'args'  => array( 'email' => $c['email'], 'name' => $label, 'reason' => $reason, 'permanent' => $good ),
			/* translators: %s: a customer */
			'what'  => sprintf( __( 'leave %s out of the surveys', 'zorderz' ), $label ),
			'lines' => array_merge(
				array(
					__( 'Customer:', 'zorderz' ) . ' ' . $label . ( '' !== $c['city'] ? ', ' . $c['city'] : '' ),
					__( 'Email:', 'zorderz' ) . ' ' . $c['email'],
					__( 'Reason:', 'zorderz' ) . ' ' . $reason,
				),
				$good ? array() : array( __( 'For this job only.', 'zorderz' ) ),
				$noted ? array( __( 'Their CRM lead gets a note with the reason.', 'zorderz' ) ) : array(),
				empty( $new ) ? array() : array( __( 'Surveys has no follow-up for them yet. None will be sent to this address.', 'zorderz' ) )
			),
		);
	}

	/**
	 * @param array $payload { email, name, reason, confirmed, user_id, is_kiosk }
	 * @return array
	 */
	public static function exclude_for_chat( array $payload ): array {
		$ctx = self::ctx( $payload );
		$no  = self::may_not_exclude( $ctx );
		if ( $no ) {
			return $no;
		}

		$reason = trim( (string) ( $payload['reason'] ?? '' ) );
		$email  = trim( (string) ( $payload['email'] ?? '' ) );
		$name   = trim( (string) ( $payload['name'] ?? ( $payload['customer'] ?? '' ) ) );

		// Draft turn: never write; return a preview the UI/engine renders as a confirm
		// card. The write happens only on the confirmed turn.
		if ( empty( $payload['confirmed'] ) ) {
			return array(
				'ok'          => true,
				'needs_confirm' => true,
				'marker'      => ZSV_MARKER_EXCLUDE_DRAFT,
				'preview'     => sprintf(
					/* translators: 1: customer, 2: reason */
					__( 'Exclude %1$s from future surveys? Reason: %2$s', 'zorderz' ),
					$name !== '' ? $name : $email,
					$reason !== '' ? $reason : __( '(none given)', 'zorderz' )
				),
			);
		}

		$one = self::preview_exclude( $payload );   // the customer again, as the table has them now
		if ( empty( $one['ok'] ) ) {
			return $one;
		}
		$found   = self::customers( '', (string) $one['args']['email'] );
		$manager = new ZSV_Survey_Manager();
		$res     = $manager->exclude_customer_with_reason(
			array(
				'crm_lead_id' => (int) ( $found[0]['crm_lead_id'] ?? 0 ),   // the note goes on the customer's lead, when there is one
				'actor'       => self::actor_name( $ctx['user_id'] ),
				'user_id'     => $ctx['user_id'],
			) + $one['args']
		);
		$out     = array( 'wrote' => (array) ( $res['wrote'] ?? array() ), 'marker' => ZSV_MARKER_EXCLUDE );
		if ( empty( $res['ok'] ) ) {
			/* translators: %s: a customer */
			return $out + self::no( 'not_written', (string) ( $res['message'] ?? '' ) ?: sprintf( __( '%s could not be left out of the surveys just now. Try again, or do it in Surveys.', 'zorderz' ), $one['args']['name'] ) );
		}
		/* translators: 1: a customer, 2: their email */
		$say = $one['args']['name'] === $one['args']['email'] ? $one['args']['email'] . ':' : sprintf( __( '%1$s (%2$s):', 'zorderz' ), $one['args']['name'], $one['args']['email'] );
		return $out + array( 'ok' => true, 'success' => true, 'message' => $say . ' ' . (string) ( $res['message'] ?? '' ) );
	}

	private static function actor_name( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? $u->display_name : '';
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Registry descriptor.
	 * ────────────────────────────────────────────────────────────────── */

	public static function get_capability_descriptor(): array {
		return array(
			'survey.lookup'  => array(
				'verb'        => 'survey.lookup',
				'source'      => self::SOURCE,
				'callable'    => array( __CLASS__, 'lookup_for_chat' ),
				'marker'      => ZSV_MARKER_LOOKUP,
				'min_tier'    => 'kiosk',   // read is allowed, but bounded server-side.
				'kiosk'       => true,
				'side_effect' => false,
				'confirm'     => false,
				'summary'     => 'Look up a customer\'s most recent satisfaction follow-up (derived outcome, never an invented score).',
			),
			'survey.exclude' => array(
				'verb'        => 'survey.exclude',
				'source'      => self::SOURCE,
				'callable'    => array( __CLASS__, 'exclude_for_chat' ),
				'preview'     => array( __CLASS__, 'preview_exclude' ),
				'marker'      => ZSV_MARKER_EXCLUDE,
				'draft'       => ZSV_MARKER_EXCLUDE_DRAFT,
				'min_tier'    => 'staff',
				'kiosk'       => false,      // HARD REFUSE on a shared device.
				'side_effect' => true,
				'confirm'     => true,
				'summary'     => 'Leave a customer out of the surveys, with the reason (kept in Surveys, and noted on their CRM lead when they have one).',
			),
		);
	}
}
