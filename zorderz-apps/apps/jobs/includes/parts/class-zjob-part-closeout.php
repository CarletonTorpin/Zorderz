<?php
/**
 * ZJOB_Part_Closeout — an administrator closes a Project out for good, with a reason, and can reopen it; and the history of
 * what people marked.
 *
 * WHAT CLOSING DOES. The Project leaves Sold and in progress and has no steps left in My next. Its state, its jobs, its money
 * and whose sale it was stay as they are, and nothing is deleted. The reasons are the business's (ZJOB_Stage_Rules); what each
 * means decides where the Project goes:
 *   finished    Finished lately while its last work is recent, then Older. Where nobody has said on which day the work was
 *               done, the day is asked: no default of today, as closing a pile of old jobs must not say that they were done
 *               today. A receipt's day is offered.
 *   cancelled   Older
 *   test        Older
 * REOPENING takes back the finished mark that closing itself wrote; one somebody made on its own stays.
 *
 * WHO MAY: an administrator who sees every Project. Never the shared device, never an account in Privacy View.
 *
 *   zjob_project_close_out   { project_id, reason: a key of ZJOB_Stage_Rules::reasons() | 'reopen', day?: 'Y-m-d', expect }
 *
 * As with the mark, `expect` is what the screen showed: when the Project reads otherwise by now, nothing is written.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-part-install.php';

class ZJOB_Part_Closeout {

	const HISTORY = 10;

	public static function init(): void {
		add_action( 'wp_ajax_zjob_project_close_out', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
		ZJOB_Project_Parts::add( 'closeout', array( 'detail' => array( __CLASS__, 'detail' ) ) );
	}

	/** Only an administrator who sees every Project. */
	public static function can_close( int $uid ): bool {
		return $uid > 0 && ZJOB_Project_Marks::ready() && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $uid ) && ! ZDZ_Hierarchy::is_kiosk( $uid )
			&& ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	/**
	 * What to write to close or reopen, from what is kept: [ columns, detail for the log ], or null when it cannot be done so.
	 * PURE.
	 *
	 * @param string $reason a key of $reasons, or '' to reopen
	 * @param array  $want   ZJOB_Project_Marks::parse_token() of what the screen showed
	 * @param array  $row    the Project's marks now
	 * @param string $day    the day the work was done, already found valid, or ''
	 */
	public static function plan( string $reason, array $want, array $row, string $day, array $reasons, int $uid, string $now ): ?array {
		if ( '' === $reason ) {
			if ( '' === $want['reason'] ) {
				return null; // it was not closed
			}
			$set = array( 'closed_reason' => '', 'closed_by' => 0, 'closed_at' => null );
			$own = '' !== $want['on'] && '' !== $row['closed_at'] && $row['installed_at'] === $row['closed_at'] && $row['installed_by'] === $row['closed_by'];
			return array( $set + ( $own ? array( 'installed_on' => null, 'installed_by' => 0, 'installed_at' => null ) : array() ), $own ? 'mark' : '' );
		}
		if ( ! isset( $reasons[ $reason ] ) || '' !== $want['reason'] ) {
			return null;
		}
		$set = array( 'closed_reason' => $reason, 'closed_by' => $uid, 'closed_at' => $now );
		if ( 'finished' === $reasons[ $reason ]['means'] && '' === $want['on'] ) {
			if ( '' === $day ) {
				return null;
			}
			return array( $set + array( 'installed_on' => $day, 'installed_by' => $uid, 'installed_at' => $now ), $reason . '|' . $day );
		}
		return array( $set, $reason );
	}

	/**
	 * Close a Project out, or reopen it: true, or [ message, status code ] for the refusal.
	 *
	 * @param string $reason a key of the reasons, or 'reopen'
	 * @return true|array{0:string,1:int}
	 */
	public static function close( string $project_id, string $reason, string $day, string $expect, int $uid ) {
		if ( ! self::can_close( $uid ) ) {
			return array( __( 'Only an administrator can close out a project.', 'zorderz' ), 403 );
		}
		$project = '' !== $project_id ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ! Zjob_Project_Visibility::may_view_project( $uid, $project ) ) {
			return array( __( 'That project is not available.', 'zorderz' ), 404 );
		}
		$want = ZJOB_Project_Marks::parse_token( $expect );
		if ( null === $want || '' === $reason ) {
			return array( __( 'This screen is out of date. Reload the app and try again.', 'zorderz' ), 409 );
		}
		$reasons = ZJOB_Stage_Rules::reasons();
		$back    = 'reopen' === $reason;
		$valid   = ZJOB_Part_Install::valid_day( $day, ZJOB_Part_Install::today() );
		if ( ! $back && 'finished' === ( $reasons[ $reason ]['means'] ?? '' ) && '' === $want['on'] && '' === $valid ) {
			return array( ZJOB_Part_Install::day_words(), 400 );
		}
		$plan = self::plan( $back ? '' : $reason, $want, ZJOB_Project_Marks::row( $project_id ), $valid, $reasons, $uid, current_time( 'mysql', true ) );
		if ( null === $plan ) {
			return $back ? array( ZJOB_Project_Marks::stale_words(), 409 ) : array( __( 'Pick a reason.', 'zorderz' ), 400 );
		}
		$done = ZJOB_Project_Marks::change( $project_id, $expect, $plan[0], $uid, $back ? 'reopen' : 'close_out', $plan[1] );
		if ( 'stale' === $done ) {
			return array( ZJOB_Project_Marks::stale_words(), 409 );
		}
		if ( 'ok' !== $done ) {
			return array( __( 'That could not be saved. Try again.', 'zorderz' ), 500 );
		}
		ZJOB_Part_Stage::refresh( array( $project_id ) );
		if ( ! $back && 'test' !== $reasons[ $reason ]['means'] ) {
			ZJOB_Project_Marks::count( 'project_closed_out', $project_id );
		}
		return true;
	}

	public static function ajax(): void {
		$uid = ZJOB_Projects_Ajax::gate();
		$in  = static function ( string $k ): string {
			return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		};
		$r = self::close( $in( 'project_id' ), sanitize_key( $in( 'reason' ) ), $in( 'day' ), $in( 'expect' ), $uid );
		if ( true !== $r ) {
			wp_send_json_error( array( 'message' => $r[0] ), $r[1] );
		}
		wp_send_json_success( array( 'id' => $in( 'project_id' ) ) );
	}

	/* ── what a screen reads ─────────────────────────────────────────────────────────────────────────────── */

	/** One line of the history in words. PURE but for the translations. */
	public static function line( array $h ): string {
		$word = ZJOB_Stage_Rules::lower( ZJOB_Stage_Rules::finished_word() );
		$bits = explode( '|', $h['detail'] );
		switch ( $h['action'] ) {
			case 'install_mark':
				/* translators: 1: what finished work is called, such as "installed", 2: a day */
				return sprintf( __( 'Marked %1$s %2$s', 'zorderz' ), $word, ZJOB_Part_Stage::day_said( $h['detail'] ) );
			case 'install_undo':
				/* translators: %s: what finished work is called, such as "installed" */
				return sprintf( __( 'Took back that it is %s', 'zorderz' ), $word );
			case 'close_out':
				/* translators: %s: the reason, such as "Installed, receipt" */
				$s = sprintf( __( 'Closed out: %s', 'zorderz' ), ZJOB_Stage_Rules::reason_label( $bits[0] ) );
				return isset( $bits[1] ) ? $s . ', ' . ZJOB_Part_Stage::day_said( $bits[1] ) : $s;
			case 'reopen':
				/* translators: %s: what finished work is called, such as "installed" */
				return 'mark' === $h['detail'] ? sprintf( __( 'Reopened; that it is %s was taken back with it', 'zorderz' ), $word ) : __( 'Reopened', 'zorderz' );
			case 'test_mark':
				return 'test' === $h['detail'] ? __( 'Said that this is a test', 'zorderz' ) : ( 'real' === $h['detail'] ? __( 'Said that this is not a test', 'zorderz' ) : __( 'Let the name say again whether this is a test', 'zorderz' ) );
			default:
				return '';
		}
	}

	/** What an opened Project gets: { said, can_close, can_reopen, … }, or null when it is open and this person may not close it. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $visible );
		$pid    = (string) ( $project['id'] ?? '' );
		$row    = ZJOB_Project_Marks::row( $pid );
		$may    = self::can_close( $uid );
		$closed = '' !== $row['closed_reason'];
		if ( ! $closed && ! $may ) {
			return null;
		}
		$out = array( 'said' => '', 'can_close' => $may && ! $closed, 'can_reopen' => $may && $closed );
		if ( $closed ) {
			$by  = ZJOB_Accept_Notice::first_name_of( (int) $row['closed_by'] );
			$day = ZJOB_Part_Stage::day_said( ZJOB_Part_Stage::day_of( ZJOB_Part_Stage::ts( $row['closed_at'] ) ) );
			/* translators: 1: a day, 2: the reason, such as "Installed, receipt" */
			$out['said'] = sprintf( __( 'Closed out %1$s: %2$s', 'zorderz' ), $day, ZJOB_Stage_Rules::reason_label( $row['closed_reason'] ) ) . ( '' !== $by ? ' (' . $by . ')' : '' );
		}
		if ( ! $may ) {
			return $out;
		}
		$kept    = ( ZJOB_Part_Stage::rows( array( $pid ), false ) ?? array() )[ $pid ] ?? array();
		$receipt = ! empty( $kept['receipt_proof'] ) ? (string) $kept['receipt_on'] : '';
		$word    = ZJOB_Stage_Rules::finished_word();
		$rules   = ZJOB_Stage_Rules::reasons();
		$pick    = ! empty( $kept['receipt_proof'] ) ? 'finished_receipt' : 'finished_no_receipt';
		$now     = array( '' !== $row['installed_on'] ? ZJOB_Part_Install::said( $row ) : sprintf( /* translators: %s: what finished work is called, such as "installed" */ __( 'Not marked %s', 'zorderz' ), ZJOB_Stage_Rules::lower( $word ) ) );
		if ( ! empty( $kept['receipt_proof'] ) ) {
			$now[] = '' !== $receipt ? sprintf( /* translators: %s: a day */ __( 'signed receipt %s', 'zorderz' ), ZJOB_Part_Stage::day_said( $receipt ) ) : __( 'signed receipt', 'zorderz' );
		}
		$history = array();
		foreach ( ZJOB_Project_Marks::history( $pid, self::HISTORY ) as $h ) {
			$line = self::line( $h );
			$by   = ZJOB_Accept_Notice::first_name_of( $h['user_id'] );
			if ( '' !== $line ) {
				$history[] = implode( " \xC2\xB7 ", array_filter( array( ZJOB_Part_Stage::day_said( ZJOB_Part_Stage::day_of( ZJOB_Part_Stage::ts( $h['at'] ) ) ), $by, $line ), 'strlen' ) );
			}
		}
		return $out + array(
			'now'     => implode( ', ', $now ) . '. ' . __( 'Closing moves it out of Sold and in progress. It can be reopened.', 'zorderz' ),
			'reasons' => array_map( static function ( $k ) use ( $rules, $row, $pick ) {
				return array( 'key' => $k, 'label' => $rules[ $k ]['label'], 'day' => 'finished' === $rules[ $k ]['means'] && '' === $row['installed_on'], 'on' => $k === $pick );
			}, array_map( 'strval', array_keys( $rules ) ) ),
			'day'     => $receipt,
			'today'   => ZJOB_Part_Install::today(),
			'token'   => ZJOB_Project_Marks::token( (string) ( $project['state'] ?? '' ), $row ),
			'history' => $history,
			'words'   => array(
				'close'   => __( 'Close out', 'zorderz' ),
				'why'     => __( 'Why?', 'zorderz' ),
				'pick'    => __( 'Pick a reason.', 'zorderz' ),
				/* translators: %s: what finished work is called, such as "Installed" */
				'day'     => sprintf( __( '%s on', 'zorderz' ), $word ),
				'badDay'  => ZJOB_Part_Install::day_words(),
				'save'    => __( 'Close it out', 'zorderz' ),
				'cancel'  => __( 'Cancel', 'zorderz' ),
				'reopen'  => __( 'Reopen', 'zorderz' ),
				'saving'  => __( 'Saving', 'zorderz' ),
				'history' => __( 'History', 'zorderz' ),
			),
		);
	}
}
