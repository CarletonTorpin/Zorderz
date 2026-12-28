<?php
/**
 * Zsch_Intake — the platform Schedule-Job handoff (the receiving side).
 *
 * A launch CARRIES CONTEXT, NEVER AUTHORITY. Any surface adds one HTML attribute
 * `data-zdz-schedule data-ns="project" data-ref="42"`; a single document-level
 * delegated listener (assets/js/schedule-button.js) POSTs `{ns, ref_id}` to
 * POST zorderz/v1/scheduler/intake. This class:
 *
 *   1. fires apply_filters('zdz_compose_context', $bundle, {ns,ref_id,actor})
 *      — a contributor (Jobs' Zjob_Schedule_Context) answers with a prefill
 *      bundle (title/location/body/owner/duration/attendees, ≤4 facts) or a
 *      refusal naming an already-booked date. NO network, NO money in the bundle.
 *   2. SANITIZES EVERY field of the contributor's bundle (a contributor is
 *      another plugin — "the day one forgets is the day a note reaches Outlook
 *      unescaped").
 *   3. asks Zsch_Suggest for genuinely-free start times (local reads only).
 *   4. STASHES the bundle under a 32-char, single-user, single-use, TTL token,
 *      SERVER-SIDE. The origin `{ns, ref_id}` is held under that token and NEVER
 *      travels to the client, a query arg, the URL, referrer, or history (the
 *      server is the boundary; the PII-in-transit control). Only the opaque token handle goes to the
 *      browser.
 *
 * ON SAVE the create route resolves the token → origin and passes it to
 * ZSCH_Appointments::create(); the origin is read from the token, NEVER from the
 * request body. A token is single-USER (bound to the actor who minted it: one
 * presented by another user is refused, IDOR) and single-USE: peek() reads it, and
 * release() spends it once the save has succeeded, so a save that is refused for a
 * bad time can be corrected and sent again. claim() does both at once.
 * Even so, the receiver RE-DERIVES its own gate: the born-linked write re-runs both
 * of Jobs' fail-closed gates (Zjob_Schedule_Context::on_created → attach()).
 *
 * THE BOOKING SHEET (ZSCH_Booking) uses the same contract through compose() and
 * stash_sheet(): there the whole cleaned bundle stays on the server, so what the
 * visit is for and where it is are never the page's to say.
 *
 * A TEST PROJECT'S bundle carries `pv_test`, the Privacy View account's id, set by
 * the contributor. It is read from a bundle composed here or claimed by its token,
 * never from a request. Only the booking sheet may use one: this editor road
 * refuses it, and nothing of it is stashed or sent back.
 *
 * How long a token lasts is Jobs' to say (Zjob_Schedule_Context::token_ttl(), two hours
 * unless the `zdz_compose_context_token_ttl` filter says otherwise); without Jobs the same
 * filter is asked here.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Zsch_Intake {

	/** Token stash key prefix (a transient; the value never leaves the server). */
	const TRANSIENT_PREFIX = 'zsch_intake_';

	/** ZDZ_Share_Link namespace for the opaque token mint / rate control. */
	const TOKEN_NS = 'zsch-intake';

	/** Core-default TTL fallback (seconds) — 2h; Jobs is the authority when present. */
	const TOKEN_TTL_FALLBACK = 7200;

	/**
	 * The REST entry — POST zorderz/v1/scheduler/intake  { ns, ref_id }.
	 * can_write is enforced by the route's permission_callback; the actor is
	 * re-derived from the session here (never from the body).
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|array
	 */
	public static function rest_intake( $req ) {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 ) {
			return array( 'ok' => false, 'error' => 'not_logged_in' );
		}
		$ns  = function_exists( 'sanitize_key' ) ? sanitize_key( (string) $req->get_param( 'ns' ) ) : strtolower( trim( (string) $req->get_param( 'ns' ) ) );
		$ref = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $req->get_param( 'ref_id' ) ) : trim( (string) $req->get_param( 'ref_id' ) );
		if ( '' === $ns || '' === $ref ) {
			return array( 'ok' => false, 'error' => 'bad_args' );
		}
		return self::open( $ns, $ref, $uid );
	}

	/**
	 * Compose + suggest + stash. Returns the bundle the editor opens with (never
	 * the origin — that stays server-side under the token).
	 *
	 * @param string $ns     origin namespace (from the launch, re-gated by the contributor).
	 * @param string $ref    origin ref id.
	 * @param int    $actor  the acting user (server-derived).
	 * @return array
	 */
	public static function open( string $ns, string $ref, int $actor ): array {
		if ( '' === $ns || '' === $ref || $actor <= 0 ) {
			return array( 'ok' => false, 'error' => 'bad_args' );
		}

		$bundle = self::compose( $ns, $ref, $actor );

		// A test Project's visit is the booking sheet's alone.
		if ( ! empty( $bundle['pv_test'] ) ) {
			return array(
				'ok'    => false,
				'error' => class_exists( 'ZSCH_PV_Test' ) ? ZSCH_PV_Test::w_book_only() : __( 'That could not be done from here.', 'zorderz' ),
				'code'  => 'zsch_pv_book_only',
			);
		}

		// A refusal (already booked) needs no token — the UI jumps to the existing
		// appointment. Never leak anything beyond the id, the date and the sentence.
		if ( '' !== $bundle['refused'] ) {
			return array(
				'ok'      => true,
				'refused' => $bundle['refused'],
				'appt_id' => $bundle['appt_id'],
				'when'    => $bundle['when'],
				'error'   => $bundle['error'],
			);
		}

		if ( $bundle['told_no'] ) {
			return array( 'ok' => false, 'error' => $bundle['error'] );
		}

		// The origin to stash: a contributor that stayed silent leaves the bundle empty,
		// and the launch origin is still kept, so a blank editor can be saved & linked.
		$origin  = $bundle['origin'];
		$prefill = $bundle['prefill'];
		$facts   = $bundle['facts'];

		// Free-slot suggestion — LOCAL reads only.
		$suggest = class_exists( 'Zsch_Suggest' )
			? Zsch_Suggest::open_slots( $actor, array(
				'duration_min' => (int) ( $prefill['duration_min'] ?? 0 ),
				'owner_id'     => $bundle['suggest']['user_id'] > 0 ? $bundle['suggest']['user_id'] : (int) ( $prefill['owner_id'] ?? 0 ),
			) )
			: array();

		// The editor says whose calendar the visit goes on, so it is told only of
		// somebody this person may book: for anyone else the visit stays their own.
		if ( ! class_exists( 'ZSCH_Appointments' ) || ! ZSCH_Appointments::may_set_owner( $actor, (int) $prefill['owner_id'], 'shared' ) ) {
			$prefill['owner_id'] = 0;
		}

		// Stash the origin (+ actor) under an opaque, single-user token. The origin
		// NEVER reaches the client.
		$token = self::stash( array(
			'origin'  => $origin,
			'actor'   => $actor,
			'created' => time(),
		) );
		if ( '' === $token ) {
			return array( 'ok' => false, 'error' => 'token_unavailable' );
		}

		return array(
			'ok'      => true,
			'token'   => $token,
			'prefill' => $prefill,
			'suggest' => $suggest,
			'facts'   => $facts,
		);
	}

	/**
	 * Ask the contributors about one origin, and clean what they answer.
	 *
	 * The context's origin comes from the launch; the CONTRIBUTOR re-gates the
	 * actor and decides what (if anything) to return. `ok` is true only when one
	 * gave a prefill: nobody answering, a Project this person may not open and a
	 * Project that is already booked all come back not ok, with one sentence.
	 *
	 * @param string $ns
	 * @param string $ref
	 * @param int    $actor the acting user (server-derived).
	 * @return array{ok:bool,told_no:bool,error:string,refused:string,appt_id:int,when:?string,origin:array,prefill:array,suggest:array,facts:array,pv_test?:int}
	 */
	public static function compose( string $ns, string $ref, int $actor ): array {
		$raw = function_exists( 'apply_filters' )
			? apply_filters( 'zdz_compose_context', array(), array( 'ns' => $ns, 'ref_id' => $ref, 'actor' => $actor ) )
			: array();
		$raw = is_array( $raw ) ? $raw : array();

		$text   = function_exists( 'sanitize_text_field' ) ? 'sanitize_text_field' : 'trim';
		$origin = ( isset( $raw['origin'] ) && is_array( $raw['origin'] ) ) ? $raw['origin'] : array();
		$given  = isset( $raw['prefill'] ) && is_array( $raw['prefill'] ) && $raw['prefill'];
		$out    = array(
			'ok'      => false,
			'told_no' => array_key_exists( 'ok', $raw ) && empty( $raw['ok'] ), // a contributor said no in words, rather than staying silent
			'error'   => call_user_func( $text, (string) ( is_scalar( $raw['error'] ?? '' ) ? ( $raw['error'] ?? '' ) : '' ) ),
			'refused' => call_user_func( $text, (string) ( is_scalar( $raw['refused'] ?? '' ) ? ( $raw['refused'] ?? '' ) : '' ) ),
			'appt_id' => max( 0, (int) ( $raw['appt_id'] ?? 0 ) ),
			'when'    => isset( $raw['when'] ) && is_scalar( $raw['when'] ) ? call_user_func( $text, (string) $raw['when'] ) : null,
			'origin'  => array(
				'ns'     => (string) ( $origin['ns'] ?? $ns ),
				'ref_id' => (string) ( $origin['ref_id'] ?? $ref ),
			),
			// SANITIZE every prefill field (a contributor is another plugin). The
			// whitelist STRUCTURALLY excludes any money key — none can pass.
			'prefill' => self::sanitize_prefill( $given ? $raw['prefill'] : array() ),
			'suggest' => array( 'user_id' => max( 0, (int) ( is_array( $raw['suggest'] ?? null ) ? ( $raw['suggest']['user_id'] ?? 0 ) : 0 ) ) ),
			'facts'   => self::sanitize_facts( ( isset( $raw['facts'] ) && is_array( $raw['facts'] ) ) ? $raw['facts'] : array() ),
		);

		$pv = $raw['pv_test'] ?? 0;
		$pv = ( is_int( $pv ) || ( is_string( $pv ) && preg_match( '/^\d{1,20}$/', $pv ) ) ) ? max( 0, (int) $pv ) : 0; // an id, nothing else
		if ( $pv > 0 ) {
			$out['pv_test'] = $pv;
		}

		if ( '' !== $out['refused'] || $out['told_no'] ) {
			$out['error'] = '' !== $out['error'] ? $out['error'] : __( 'That cannot be booked from here.', 'zorderz' );
			return $out;
		}
		$out['ok'] = $given;
		if ( ! $given && '' === $out['error'] ) {
			$out['error'] = __( 'That is not available on your account.', 'zorderz' );
		}
		if ( $given && ! ZSCH_Time_Ask::may_book( $actor, $out['origin']['ns'], $out['origin']['ref_id'] ) ) {
			$out['ok']      = false;
			$out['told_no'] = true;
			$out['error']   = ZSCH_Time_Ask::not_yours_to_book();
		}
		return $out;
	}

	/**
	 * Keep a composed bundle for the booking sheet, whole, under a token of its own.
	 *
	 * @return string the token, or '' when none could be made.
	 */
	public static function stash_sheet( array $bundle, int $actor ): string {
		if ( $actor <= 0 || empty( $bundle['ok'] ) ) {
			return '';
		}
		return self::stash( array(
			'origin'  => $bundle['origin'],
			'actor'   => $actor,
			'created' => time(),
			'sheet'   => $bundle,
		) );
	}

	/**
	 * What a token holds, for the person it was made for, without spending it:
	 * `origin` {ns, ref_id}, and `sheet` (the whole bundle) for a booking sheet's.
	 * Empty when it is missing, expired, or somebody else's (IDOR).
	 *
	 * @return array{origin?:array{ns:string,ref_id:string},sheet?:array}
	 */
	public static function peek( string $token, int $actor ): array {
		$token = self::normalize_token( $token );
		if ( '' === $token || $actor <= 0 || ! function_exists( 'get_transient' ) ) {
			return array();
		}
		$payload = get_transient( self::TRANSIENT_PREFIX . $token );
		if ( ! is_array( $payload ) || (int) ( $payload['actor'] ?? 0 ) !== $actor ) {
			return array();
		}
		$ns  = (string) ( $payload['origin']['ns'] ?? '' );
		$ref = (string) ( $payload['origin']['ref_id'] ?? '' );
		if ( '' === $ns || '' === $ref ) {
			return array();
		}
		$out = array( 'origin' => array( 'ns' => $ns, 'ref_id' => $ref ) );
		if ( isset( $payload['sheet'] ) && is_array( $payload['sheet'] ) ) {
			$out['sheet'] = $payload['sheet'];
		}
		return $out;
	}

	/** Spend a token after the save it was for has succeeded. Only its own person can. */
	public static function release( string $token, int $actor ): void {
		if ( self::peek( $token, $actor ) && function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_PREFIX . self::normalize_token( $token ) );
		}
	}

	/**
	 * Claim the origin for a token — single-USE (deleted on read) and single-USER
	 * (bound to the minting actor). Returns the origin `{ns, ref_id}` or an EMPTY
	 * array when the token is missing, expired, or presented by another user
	 * (IDOR). For a caller whose save cannot fail after this; the create route
	 * uses peek() and release().
	 *
	 * @param string $token
	 * @param int    $actor
	 * @return array{ns?:string,ref_id?:string}
	 */
	public static function claim( string $token, int $actor ): array {
		$token = self::normalize_token( $token );
		if ( '' === $token || $actor <= 0 || ! function_exists( 'get_transient' ) ) {
			return array();
		}
		$payload = get_transient( self::TRANSIENT_PREFIX . $token );
		// Single-use: consume the token regardless of the outcome below.
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_PREFIX . $token );
		}
		if ( ! is_array( $payload ) ) {
			return array();
		}
		// Single-user: a token minted for one user is not claimable by another.
		if ( (int) ( $payload['actor'] ?? 0 ) !== $actor ) {
			return array();
		}
		$origin = ( isset( $payload['origin'] ) && is_array( $payload['origin'] ) ) ? $payload['origin'] : array();
		$ns     = (string) ( $origin['ns'] ?? '' );
		$ref    = (string) ( $origin['ref_id'] ?? '' );
		if ( '' === $ns || '' === $ref ) {
			return array();
		}
		return array( 'ns' => $ns, 'ref_id' => $ref );
	}

	/* ===================================================================
	 * INTERNAL
	 * =================================================================== */

	/** Mint a 32-char opaque token and stash the payload under it, single-user, TTL. */
	private static function stash( array $payload ): string {
		$token = '';
		if ( class_exists( 'ZDZ_Share_Link' ) && is_callable( array( 'ZDZ_Share_Link', 'mint_opaque' ) ) ) {
			$token = (string) ZDZ_Share_Link::mint_opaque( 16 ); // 16 bytes → 32 hex chars.
		} else {
			try {
				$token = bin2hex( random_bytes( 16 ) );
			} catch ( \Exception $e ) {
				return ''; // refuse rather than mint a weak token.
			}
		}
		if ( '' === $token || ! function_exists( 'set_transient' ) ) {
			return '';
		}
		set_transient( self::TRANSIENT_PREFIX . $token, $payload, self::token_ttl() );
		return $token;
	}

	/** The Core-default compose-context token TTL — Jobs is the authority when present. */
	private static function token_ttl(): int {
		if ( class_exists( 'Zjob_Schedule_Context' ) && is_callable( array( 'Zjob_Schedule_Context', 'token_ttl' ) ) ) {
			$ttl = (int) Zjob_Schedule_Context::token_ttl();
			if ( $ttl > 0 ) {
				return $ttl;
			}
		}
		$ttl = function_exists( 'apply_filters' ) ? (int) apply_filters( 'zdz_compose_context_token_ttl', self::TOKEN_TTL_FALLBACK ) : self::TOKEN_TTL_FALLBACK;
		return $ttl > 0 ? $ttl : self::TOKEN_TTL_FALLBACK;
	}

	/** Canonical token form: 32 lowercase hex chars. */
	private static function normalize_token( string $token ): string {
		$token = strtolower( trim( $token ) );
		$token = preg_replace( '/[^a-f0-9]/', '', $token );
		return (string) $token;
	}

	/**
	 * Whitelist-sanitize the prefill. ONLY these keys survive — a money/price/cost
	 * key is structurally impossible to pass. Every value is escaped for storage.
	 *
	 * @param array $p
	 * @return array
	 */
	private static function sanitize_prefill( array $p ): array {
		$s_text = function_exists( 'sanitize_text_field' ) ? 'sanitize_text_field' : 'trim';
		$s_area = function_exists( 'sanitize_textarea_field' ) ? 'sanitize_textarea_field' : 'trim';

		$out = array(
			'title'                => isset( $p['title'] ) ? call_user_func( $s_text, (string) $p['title'] ) : '',
			'location'             => isset( $p['location'] ) ? call_user_func( $s_text, (string) $p['location'] ) : '',
			'body'                 => isset( $p['body'] ) ? call_user_func( $s_area, (string) $p['body'] ) : '',
			'owner_id'             => isset( $p['owner_id'] ) ? max( 0, (int) $p['owner_id'] ) : 0,
			'duration_min'         => isset( $p['duration_min'] ) ? max( 0, (int) $p['duration_min'] ) : 0,
			'attendees'            => array(),
			// What the visit IS: an estimate visit, or the install. The contributor knows the Project's stage.
			'kind'                 => 'visit' === ( $p['kind'] ?? '' ) ? 'visit' : 'install',
			// People already on the job, as accounts.
			'participant_user_ids' => array(),
		);
		foreach ( is_array( $p['participant_user_ids'] ?? null ) ? $p['participant_user_ids'] : array() as $uid ) {
			$uid = is_scalar( $uid ) ? (int) $uid : 0;
			if ( $uid > 0 && ! in_array( $uid, $out['participant_user_ids'], true ) && count( $out['participant_user_ids'] ) < 20 ) {
				$out['participant_user_ids'][] = $uid;
			}
		}

		// Attendees: valid emails only (never a money value, never free text).
		if ( isset( $p['attendees'] ) && is_array( $p['attendees'] ) ) {
			$emails = array();
			foreach ( $p['attendees'] as $a ) {
				if ( function_exists( 'is_email' ) && is_email( $a ) ) {
					$emails[] = function_exists( 'sanitize_email' ) ? sanitize_email( $a ) : (string) $a;
				}
			}
			$out['attendees'] = array_values( array_unique( $emails ) );
		}

		// An optional start and end, in local time, that a contributor may suggest
		// (a person still confirms). Anything that is not one is left out.
		foreach ( array( 'start_local', 'end_local' ) as $k ) {
			if ( isset( $p[ $k ] ) ) {
				$out[ $k ] = self::local_time( $p[ $k ] );
			}
		}

		return $out;
	}

	/** 'Y-m-d H:i' or 'Y-m-d H:i:s' (a T between them is fine) as 'Y-m-d H:i:s', else ''. */
	private static function local_time( $v ): string {
		return is_scalar( $v ) && preg_match( '/^(\d{4}-\d{2}-\d{2})[ T]([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim( (string) $v ), $m )
			? $m[1] . ' ' . $m[2] . ':' . $m[3] . ':00'
			: '';
	}

	/** Sanitize the ≤4 context chips; label/value text only, no money. */
	private static function sanitize_facts( array $facts ): array {
		$s_text = function_exists( 'sanitize_text_field' ) ? 'sanitize_text_field' : 'trim';
		$out    = array();
		foreach ( $facts as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$out[] = array(
				'label' => call_user_func( $s_text, (string) ( $f['label'] ?? '' ) ),
				'value' => call_user_func( $s_text, (string) ( $f['value'] ?? '' ) ),
			);
			if ( count( $out ) >= 4 ) {
				break;
			}
		}
		return $out;
	}
}
