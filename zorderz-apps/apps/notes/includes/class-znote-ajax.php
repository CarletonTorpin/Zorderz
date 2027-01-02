<?php
/**
 * ZNOTE_Ajax - the requests of Notes. Each runs gate() first: the nonce, the person really signed in (never an id from
 * the page), not the shared device, and the app on their account. Nothing answers a signed-out visitor.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Ajax {

	const ACTIONS = array(
		'znote_add'         => 'add',
		'znote_one'         => 'one',
		'znote_set_anchor'  => 'set_anchor',
		'znote_set_share'   => 'set_share',
		'znote_tell'        => 'tell',
		'znote_copy_crm'    => 'copy_crm',
		'znote_set_when'    => 'set_when',
		'znote_edit'        => 'edit',
		'znote_remove'      => 'remove',
		'znote_done'        => 'done',
		'znote_today'       => 'today',
		'znote_mine'        => 'mine',
		'znote_for_project' => 'for_project',
		'znote_remind'      => 'remind',
		'znote_set_mkt'     => 'set_mkt',
		'znote_for_mkt'     => 'for_mkt',
	);

	public static function init(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	/** @return int The person signed in. A refused caller never gets past here. */
	private static function gate(): int {
		check_ajax_referer( ZNOTE_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( __( 'You are signed out. Reload the app and sign in again.', 'zorderz' ), 401 );
		}
		if ( ZNOTE_Notes::is_kiosk( $uid ) ) {
			wp_send_json_error( __( 'Not available on a shared device.', 'zorderz' ), 403 );
		}
		if ( ! ZNOTE_Notes::may_use( $uid ) ) {
			wp_send_json_error( __( 'Notes are not available on this account.', 'zorderz' ), 403 );
		}
		if ( ! ZNOTE_DB::ready() ) {
			wp_send_json_error( __( 'Notes are not set up yet. Try again in a minute.', 'zorderz' ), 503 );
		}
		return $uid;
	}

	private static function num( string $k ): int {
		return isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? (int) $_POST[ $k ] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- gate() checked the nonce before any handler reads a field
	}

	/** A field as typed. Each caller checks it against its own list or shape; a note's words are cleaned by ZNOTE_Notes::words(). */
	private static function text( string $k ): string {
		return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- gate() checked the nonce; the store checks each value and the page writes words as text, never as markup
	}

	/** The phone's fix as sent; ZNOTE_Notes::point() checks it. */
	private static function fix(): array {
		return array( 'lat' => self::text( 'lat' ), 'lng' => self::text( 'lng' ), 'acc' => self::text( 'acc' ) );
	}

	/** The note as this person may see it; missing and forbidden get the same answer. */
	private static function send_note( int $id, int $uid, array $extra = array() ): void {
		ZNOTE_Notes::flush_memo();
		$r = ZNOTE_Notes::row( $id );
		if ( ! $r || ! ZNOTE_Notes::may_read( $r, $uid ) ) {
			wp_send_json_error( ZNOTE_Notes::gone(), ZNOTE_Notes::unread() ? 503 : 404 );
		}
		wp_send_json_success( $extra + array( 'note' => ZNOTE_Notes::views( array( $r ), $uid )[0] ) );
	}

	private static function answer( array $res, int $id, int $uid ): void {
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( (string) $res['error'], 400 );
		}
		self::send_note( $id, $uid, array( 'said' => (array) ( $res['said'] ?? array() ) ) );
	}

	public static function add(): void {
		$uid = self::gate();
		$res = ZNOTE_Notes::add( $uid, array(
			'body'       => self::text( 'body' ),
			'origin'     => self::text( 'origin' ),
			'project_id' => self::text( 'project_id' ),
			'mkt_key'    => self::text( 'mkt_key' ),
		) + self::fix() );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( (string) $res['error'], 400 );
		}
		ZNOTE_Alone::written( $uid, (int) $res['id'], self::text( 'body' ) );
		self::send_note( (int) $res['id'], $uid, array( 'ask' => $res['ask'], 'said' => $res['said'] ) );
	}

	/** A reminder from the ask bar: saved at once, or answered with the jobs to choose from and nothing saved. */
	public static function remind(): void {
		$uid = self::gate();
		$res = ZNOTE_Remind::save( $uid, array( 'words' => self::text( 'words' ), 'project_id' => self::text( 'project_id' ) ) + self::fix() );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( (string) $res['error'], 400 );
		}
		if ( empty( $res['saved'] ) ) {
			wp_send_json_success( array(
				'saved'   => false,
				'need'    => 'job',
				'choices' => $res['choices'],
				'words'   => $res['words'],
				'who'     => $res['who'],
				'lines'   => $res['lines'],
			) );
		}
		self::send_note( (int) $res['id'], $uid, array( 'saved' => true, 'said' => $res['said'], 'lines' => $res['lines'], 'ask' => $res['ask'] ) );
	}

	public static function one(): void {
		$uid = self::gate();
		self::send_note( self::num( 'id' ), $uid );
	}

	public static function set_anchor(): void {
		$uid = self::gate();
		$id  = self::num( 'id' );
		self::answer( ZNOTE_Notes::set_anchor( $uid, $id, self::text( 'project_id' ) ), $id, $uid );
	}

	public static function set_share(): void {
		$uid = self::gate();
		$id  = self::num( 'id' );
		$res = ZNOTE_Notes::set_share( $uid, $id, self::text( 'share' ) );
		if ( ! empty( $res['ok'] ) && 'job' === self::text( 'share' ) && '1' === self::text( 'tell' ) ) {
			// "Tell the people on it" was ticked. The note is shared whatever comes of the message, and what came of it is said.
			$told        = ZNOTE_Notes::tell( $uid, $id );
			$res['said'] = empty( $told['ok'] ) ? array( (string) $told['error'] ) : (array) $told['said'];
		}
		self::answer( $res, $id, $uid );
	}

	/** The people on the job are told of a note that is shared already. */
	public static function tell(): void {
		$uid = self::gate();
		$id  = self::num( 'id' );
		self::answer( ZNOTE_Notes::tell( $uid, $id ), $id, $uid );
	}

	/** A shared note is copied to the CRM, on the lead of the job it was opened from. */
	public static function copy_crm(): void {
		$uid = self::gate();
		$id  = self::num( 'id' );
		self::answer( ZNOTE_Notes::copy_crm( $uid, $id, self::num( 'job' ) ), $id, $uid );
	}

	public static function set_mkt(): void {
		$uid = self::gate();
		$id  = self::num( 'id' );
		self::answer( ZNOTE_Notes::set_mkt( $uid, $id, self::text( 'key' ) ), $id, $uid );
	}

	public static function set_when(): void {
		$uid = self::gate();
		$id  = self::num( 'id' );
		self::answer( ZNOTE_Notes::set_when( $uid, $id, self::text( 'kind' ), self::text( 'date' ) ), $id, $uid );
	}

	public static function edit(): void {
		$uid = self::gate();
		$id  = self::num( 'id' );
		$res = ZNOTE_Notes::edit( $uid, $id, self::text( 'body' ) );
		if ( ! empty( $res['ok'] ) ) {
			ZNOTE_Alone::written( $uid, $id, self::text( 'body' ) );
		}
		self::answer( $res, $id, $uid );
	}

	public static function remove(): void {
		$uid = self::gate();
		$res = ZNOTE_Notes::remove( $uid, self::num( 'id' ) );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( (string) $res['error'], 400 );
		}
		wp_send_json_success( array( 'removed' => true ) );
	}

	public static function done(): void {
		$uid  = self::gate();
		$done = '1' === self::text( 'done' );
		$res  = ZNOTE_Notes::set_done( $uid, self::num( 'id' ), $done );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( (string) $res['error'], ZNOTE_Notes::unread() ? 503 : 404 );
		}
		wp_send_json_success( array( 'done' => $done ) );
	}

	/** A list, or why there is none: never an empty list for one that could not be read. */
	private static function send_list( array $res ): void {
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( __( 'Notes could not be read just now. Try again in a minute.', 'zorderz' ), 503 );
		}
		unset( $res['ok'] );
		wp_send_json_success( $res );
	}

	public static function today(): void {
		self::send_list( ZNOTE_Today::for_user( self::gate() ) );
	}

	public static function mine(): void {
		self::send_list( ZNOTE_Notes::mine( self::gate(), max( 1, self::num( 'pg' ) ) ) );
	}

	/** The notes on one thing: 404 for one that is missing and for one that is not theirs. */
	private static function send_kept( array $res ): void {
		if ( empty( $res['ok'] ) && empty( $res['failed'] ) ) {
			wp_send_json_error( __( 'Not found.', 'zorderz' ), 404 );
		}
		self::send_list( $res );
	}

	public static function for_project(): void {
		self::send_kept( ZNOTE_Notes::for_project( self::gate(), self::text( 'project_id' ) ) );
	}

	public static function for_mkt(): void {
		self::send_kept( ZNOTE_Notes::for_mkt( self::gate(), self::text( 'key' ) ) );
	}
}
