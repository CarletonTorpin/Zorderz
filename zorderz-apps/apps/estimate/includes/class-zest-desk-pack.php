<?php
/**
 * ZEST_Desk_Pack - the Document desk's part of an Identity Pack: each value is checked here, shown in the pack's preview,
 * written on apply and put back exactly on revert (ZDZ_Identity_Pack::option_consumer()).
 *
 *   document-conventions.yml
 *     desk:
 *       pay_methods:                       # the ways a payment can be recorded, in order (default: card, check, cash, transfer)
 *         - { key: "check", label: "Check", said: "Check", number: true, billing: "Check" }
 *       how_to_pay:                        # what the customer's invoice says under "How to pay" (default: nothing)
 *         - { label: "Card", text: "call us at {phone}" }
 *       default_terms: "Due upon completion"
 *       see_all_roles: [ "zdz_sales" ]     # roles that see every document, besides administrators and the office
 *       payment_schedule: off              # off | test | on: whether the desk's estimates carry Estimates' payment schedule
 *       limits: { emails_hour: 15, emails_day: 60, lines: 60 }   # up to 200, 1000, and 200
 *       history_resend: off                # off | on: estimates made in the billing system itself open and are sent again
 *     reference_code:
 *       categories: { "widget": "WI" }     # a word on a line => what a reference says for it, in reading order
 *   connections.yml
 *     documents_gateway:
 *       url: "https://zdz-docs-gate.example.workers.dev"
 *       secret: "secret://docs_gate_secret"      # references only: the values are typed on Zorderz -> Credentials
 *       sealing_key: "secret://docs_key"
 *
 * A pack never turns the desk on: an administrator does, on Zorderz -> Settings, once the gateway answers. Nor the history of
 * the billing system: that asks for the check code of the sealing key, on the desk's Admin page.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Desk_Pack {

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		$label = __( 'Document desk', 'zorderz' );
		$consumers['document-desk']       = ZDZ_Identity_Pack::option_consumer( $label, 'document-conventions', array( 'desk.pay_methods', 'desk.how_to_pay', 'desk.default_terms', 'desk.see_all_roles', 'desk.payment_schedule', 'desk.limits', 'desk.history_resend', 'reference_code.categories' ), array( __CLASS__, 'plan_words' ) );
		$consumers['document-desk-store'] = ZDZ_Identity_Pack::option_consumer( $label, 'connections', array( 'documents_gateway.url', 'documents_gateway.secret', 'documents_gateway.sealing_key' ), array( __CLASS__, 'plan_store' ) );
		return $consumers;
	}

	/** document-conventions.yml: ways to pay, "How to pay", the default terms, who sees everything, the reference's codes. */
	public static function plan_words( array $data ): array {
		$plan   = ZDZ_Identity_Pack::plan();
		$refuse = static function ( string $path, string $why ) use ( &$plan ): void {
			$plan['refused'][] = array( 'path' => $path, 'why' => $why );
		};

		$path = 'desk.pay_methods';
		if ( array_key_exists( $path, $data ) ) {
			$rows = is_array( $data[ $path ] ) ? array_values( $data[ $path ] ) : array();
			$good = array_values( ZEST_Desk::clean_pay_methods( $rows ) );
			if ( ! $good || count( $good ) !== count( $rows ) ) {
				$refuse( $path, sprintf( /* translators: %d: a number */ __( 'A list of at most %d rows, each with its own key (lower-case letters, digits and underscores, a letter first, at most 24) and a label.', 'zorderz' ), ZEST_Desk::PAY_METHODS_MAX ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Desk::PAY_METHODS, $good );
			}
		}

		$path = 'desk.how_to_pay';
		if ( array_key_exists( $path, $data ) ) {
			$got = ZEST_Desk::check_pay_lines( is_array( $data[ $path ] ) ? array_values( $data[ $path ] ) : array() );
			if ( '' !== $got['why'] || ! $got['rows'] ) {
				$refuse( $path, 'letters' === $got['why']
					? sprintf( /* translators: %s: a character */ __( 'It holds "%s", which the PDF cannot print.', 'zorderz' ), $got['char'] )
					: sprintf( /* translators: %d: a number */ __( 'A list of at most %d rows, each with a label (at most 40 characters) and a text (at most 300).', 'zorderz' ), ZEST_Desk::HOW_TO_PAY_MAX ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Desk::HOW_TO_PAY, $got['rows'] );
			}
		}

		$path = 'desk.default_terms';
		if ( array_key_exists( $path, $data ) ) {
			$v = is_scalar( $data[ $path ] ) ? ZEST_Desk::plain( (string) $data[ $path ] ) : '';
			if ( '' === $v || strlen( $v ) > 300 ) {
				$refuse( $path, __( 'One line of text, at most 300 characters.', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Desk::DEFAULT_TERMS, $v );
			}
		}

		$path = 'desk.see_all_roles';
		if ( array_key_exists( $path, $data ) ) {
			$v   = array_map( static function ( $r ): string {
				return is_scalar( $r ) ? (string) $r : '?';   // a list inside the list is no role
			}, ZDZ_Identity_Pack::as_list( $data[ $path ] ) );
			$bad = array_diff( $v, ZEST_Desk::ROLES );
			if ( $bad ) {
				$refuse( $path, sprintf( /* translators: 1: what the pack wrote, 2: the roles there are */ __( 'Not a role of the desk: %1$s (roles: %2$s).', 'zorderz' ), implode( ', ', $bad ), implode( ', ', ZEST_Desk::ROLES ) ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Desk::SEE_ALL_ROLES, array_values( array_unique( $v ) ) );
			}
		}

		$path = 'desk.payment_schedule';
		if ( array_key_exists( $path, $data ) ) {
			$v = false === $data[ $path ] ? 'off' : ( true === $data[ $path ] ? 'on' : $data[ $path ] );   // YAML reads a bare off and on as false and true
			if ( ! in_array( $v, array( 'off', 'test', 'on' ), true ) ) {
				$refuse( $path, __( 'off, test or on', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Desk_Paper::SCHEDULE, $v );
			}
		}

		$path = 'desk.limits';
		if ( array_key_exists( $path, $data ) ) {
			$v   = is_array( $data[ $path ] ) ? $data[ $path ] : array( '' => '' );
			$got = array();
			foreach ( $v as $k => $n ) {
				$n = isset( ZEST_Desk::LIMITS[ $k ] ) ? ZEST_Desk::clean_limit( (string) $k, $n ) : null;
				if ( null === $n ) {
					$got = array();
					break;
				}
				$got[ (string) $k ] = $n;
			}
			if ( ! $got ) {
				$refuse( $path, __( 'emails_hour (1 to 200), emails_day (1 to 1000), and lines (1 to 200), each a whole number.', 'zorderz' ) );
			} else {
				$now = get_option( ZEST_Desk::LIMITS_OPT, array() );
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Desk::LIMITS_OPT, $got + ( is_array( $now ) ? $now : array() ) );
			}
		}

		$path = 'desk.history_resend';
		if ( array_key_exists( $path, $data ) ) {
			$v = false === $data[ $path ] ? 'off' : ( true === $data[ $path ] ? 'on' : $data[ $path ] );
			if ( ! in_array( $v, array( 'off', 'on' ), true ) ) {
				$refuse( $path, __( 'off or on', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_History_Copy::RESEND, $v );
			}
		}

		$path = 'reference_code.categories';
		if ( array_key_exists( $path, $data ) ) {
			$map = array();
			$ok  = is_array( $data[ $path ] ) && class_exists( 'ZDZ_Doc_Conventions' ) && count( $data[ $path ] ) <= 200;
			foreach ( $ok ? $data[ $path ] : array() as $word => $code ) {
				$word = strtolower( trim( (string) $word ) );
				$code = is_scalar( $code ) ? trim( (string) $code ) : '';
				if ( strlen( $word ) < 2 || strlen( $word ) > 40 || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9 ]{0,19}\z/', $code ) ) {
					$ok = false;
					break;
				}
				$map[ $word ] = $code;
			}
			if ( ! $ok || ! $map ) {
				$refuse( $path, __( 'A map of at most 200 words (2 to 40 characters) to a code each (letters, digits and spaces, at most 20).', 'zorderz' ) );
			} else {
				$now = get_option( ZDZ_Doc_Conventions::OPTION, array() );
				$now = is_array( $now ) && is_array( $now['reference_code'] ?? null ) ? $now['reference_code'] : array();
				ZDZ_Identity_Pack::plan_key( $plan, $path, ZDZ_Doc_Conventions::OPTION, 'reference_code', array( 'categories' => $map ) + $now );
			}
		}
		return $plan;
	}

	/** connections.yml: where the documents gateway is, and which credentials rows its two keys are typed in. */
	public static function plan_store( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'documents_gateway.url';
		if ( array_key_exists( $path, $data ) ) {
			$v = rtrim( trim( is_scalar( $data[ $path ] ) ? (string) $data[ $path ] : '' ), '/' );
			if ( ZEST_Docs_Gate::valid_url( $v ) ) {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Docs_Gate::URL_OPTION, $v );
			} else {
				$plan['refused'][] = array( 'path' => $path, 'why' => __( 'An https address: a host, and a port or path when it has one.', 'zorderz' ) );
			}
		}
		foreach ( array( 'documents_gateway.secret' => ZEST_Docs_Gate::SECRET_ROW, 'documents_gateway.sealing_key' => ZEST_Docs_Gate::KEY_ROW ) as $path => $row ) {
			if ( ! array_key_exists( $path, $data ) ) {
				continue;
			}
			if ( ZDZ_Identity_Pack::secret_row( $data[ $path ] ) !== $row ) {
				$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( /* translators: %s: a row of the Credentials page */ __( 'Write secret://%s here, never a value.', 'zorderz' ), substr( $row, strlen( 'zdz_core_' ) ) ) );
				continue;
			}
			$plan['notes'][] = '' !== (string) get_option( $row, '' )
				? sprintf( /* translators: 1: a key of the pack, 2: a row of the Credentials page */ __( '%1$s: the credentials row %2$s is filled.', 'zorderz' ), $path, $row )
				: sprintf( /* translators: 1: a key of the pack, 2: a row of the Credentials page */ __( '%1$s: the credentials row %2$s is empty; enter it on Zorderz → Credentials.', 'zorderz' ), $path, $row );
		}
		return $plan;
	}
}
