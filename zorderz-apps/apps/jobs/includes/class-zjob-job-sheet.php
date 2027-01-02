<?php
/**
 * ZJOB_Job_Sheet — one opened job: what it is, where, for whom, what was sold for it, its photos, its notes and its history.
 *
 * WHO. Whoever may work on the job (ZJOB_Jobs::actor_can_manage(): whoever does it, whoever handed it off, their crew lead,
 * an administrator). Never the shared device, never an account in Privacy View. Every request here goes through gate().
 *
 * WHAT IT SAYS is read from the job and from the apps that hold the rest; nothing is kept a second time. The lines of its
 * estimate come without amounts, except for who may see that Project's money (Zjob_Project_Visibility::decide_money()), or
 * for everybody here where the business says so (ZJOB_Rules::job_amounts()). No request here waits for another company's
 * server, but the one that asks a lead where it came from, after the page is drawn (ZJOB_Lead_Source).
 *
 * NOTES. The notes of the job's Project are the Notes app's: the page puts its block there (window.ZDZNotes). A job in no
 * Project, or a site without that app, has the job's own notes (ZJOB_Notes): for the people of the job alone, unless whoever
 * writes one shares it with the team, and only a shared one can be copied to the CRM, on the specialist's own lead. Notes
 * other apps left on the job (the answer about a yard sign) stand there too. Whoever wrote one can take it away, and so can
 * whoever may sign the job off.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Job_Sheet {

	const NOTE_MAX = 2000;

	public static function init(): void {
		add_action( 'wp_ajax_zjob_job_sheet', array( __CLASS__, 'ajax_open' ) );
		add_action( 'wp_ajax_zjob_job_note_add', array( __CLASS__, 'ajax_note_add' ) );
		add_action( 'wp_ajax_zjob_job_note_remove', array( __CLASS__, 'ajax_note_remove' ) );
		// No _nopriv variants.
		add_filter( 'zdz_notes_copy_to_crm', array( __CLASS__, 'copy_note' ), 10, 5 );
	}

	/** The sheet's script and words, wherever a job can be opened. */
	public static function assets(): void {
		wp_enqueue_style( 'zjob-job-sheet', ZJOB_URL . 'assets/css/job-sheet.css', array( 'zjob-photos' ), zjob_asset_ver( 'assets/css/job-sheet.css' ) );
		wp_enqueue_script( 'zjob-job-sheet', ZJOB_URL . 'assets/js/job-sheet.js', array( 'zjob-photos' ), zjob_asset_ver( 'assets/js/job-sheet.js' ), true );
		wp_localize_script( 'zjob-job-sheet', 'zjobSheet', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( ZJOB_NONCE ),
			'words'   => self::words(),
		) );
	}

	/** What job-sheet.js says; %s is a number, a name or a day. */
	public static function words(): array {
		return array(
			'job'         => __( 'Job', 'zorderz' ),
			'overview'    => __( 'Overview', 'zorderz' ),
			'photos'      => __( 'Photos', 'zorderz' ),
			'notes'       => __( 'Notes', 'zorderz' ),
			'history'     => __( 'History', 'zorderz' ),
			'loading'     => __( 'Loading', 'zorderz' ),
			'customer'    => __( 'Customer', 'zorderz' ),
			'business'    => __( 'Business', 'zorderz' ),
			'address'     => __( 'Address', 'zorderz' ),
			'phone'       => __( 'Phone', 'zorderz' ),
			'when'        => __( 'When', 'zorderz' ),
			'noWhen'      => ZJOB_Jobs::solo() ? __( 'No day yet', 'zorderz' ) : __( 'Not scheduled', 'zorderz' ),
			'pickDay'     => __( 'Pick a day', 'zorderz' ),
			'shop'        => __( 'Shop', 'zorderz' ),
			'crm'         => __( 'In the CRM', 'zorderz' ),
			'cameFrom'    => __( 'Came from', 'zorderz' ),
			'change'      => __( 'Change', 'zorderz' ),
			'writeDown'   => __( 'Write down where they came from', 'zorderz' ),
			'whereFrom'   => __( 'Where did this customer come from?', 'zorderz' ),
			'filter'      => __( 'Type to find one', 'zorderz' ),
			'toLead'      => __( 'It is written on the customer\'s lead in the CRM, so it counts there too.', 'zorderz' ),
			'noSources'   => __( 'There is no list to choose from. An administrator can write one in Settings → Zorderz Jobs.', 'zorderz' ),
			'cancel'      => __( 'Cancel', 'zorderz' ),
			'does'        => __( 'Does the work', 'zorderz' ),
			'handed'      => __( 'Handed off by', 'zorderz' ),
			'brand'       => __( 'Brand', 'zorderz' ),
			'qty'         => __( 'Quantity', 'zorderz' ),
			'from'        => __( 'From', 'zorderz' ),
			'words'       => __( 'About the job', 'zorderz' ),
			'place'       => __( 'Location', 'zorderz' ),
			'onMap'       => __( 'The address is on the map.', 'zorderz' ),
			'offMap'      => __( 'The address is not on the map yet. "Look for photos of this job" finds it.', 'zorderz' ),
			/* translators: %s: how many photos */
			'withPlace'   => __( 'Photos that know where they were taken: %s.', 'zorderz' ),
			'openMaps'    => __( 'Open in Maps', 'zorderz' ),
			'scope'       => __( 'What was sold', 'zorderz' ),
			/* translators: %s: an estimate's number */
			'estimate'    => __( 'Estimate %s', 'zorderz' ),
			'thisJob'     => __( 'This job', 'zorderz' ),
			'total'       => __( 'Total', 'zorderz' ),
			'openProject' => __( 'Open the project', 'zorderz' ),
			'addNote'     => __( 'Add a note', 'zorderz' ),
			'noteHint'    => __( 'What happened, what is needed, what to watch out for', 'zorderz' ),
			'shareTeam'   => __( 'Share with the team', 'zorderz' ),
			'copyCrm'     => __( 'Copy it to the CRM too', 'zorderz' ),
			'notePlain'   => __( 'A note is for the people of this job, unless you share it.', 'zorderz' ),
			'noteCrm'     => __( 'A note is for the people of this job, unless you share it. Only a shared one can be copied to the CRM.', 'zorderz' ),
			'saveNote'    => __( 'Save the note', 'zorderz' ),
			'saving'      => __( 'Saving', 'zorderz' ),
			'writeFirst'  => __( 'Write something first.', 'zorderz' ),
			'noNotes'     => __( 'No notes yet.', 'zorderz' ),
			'keptHere'    => __( 'Kept with this job', 'zorderz' ),
			'team'        => __( 'Team', 'zorderz' ),
			'inCrm'       => __( 'In the CRM', 'zorderz' ),
			'remove'      => __( 'Remove', 'zorderz' ),
			'removeSure'  => __( 'Remove it?', 'zorderz' ),
			'noHistory'   => __( 'Nothing has happened on this job yet.', 'zorderz' ),
			'notShared'   => __( 'This job is not shared with you.', 'zorderz' ),
			'gone'        => __( 'That job could not be found.', 'zorderz' ),
			'signIn'      => __( 'Please sign in again.', 'zorderz' ),
			'kiosk'       => __( 'Not available on the shared device.', 'zorderz' ),
			'failed'      => __( 'That did not work. Try again.', 'zorderz' ),
			'noNet'       => __( 'No connection. Try again.', 'zorderz' ),
			'st_open'          => __( 'Open', 'zorderz' ),
			'st_in_progress'   => __( 'In progress', 'zorderz' ),
			'st_pending_close' => __( 'Awaiting close-out', 'zorderz' ),
			'st_done'          => __( 'Done', 'zorderz' ),
			'st_cancelled'     => __( 'Cancelled', 'zorderz' ),
		);
	}

	/** The gate every request about an opened job goes through: [ person, job ], or the request ends. */
	public static function gate(): array {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => 'kiosk_forbidden' ), 403 );
		}
		// A second lock behind the platform's own list of what a Privacy View account may ask for.
		if ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$job = $id > 0 ? ZJOB_Jobs::get( $id ) : null;
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => $id > 0 ? 'not_found' : 'bad_request' ), $id > 0 ? 404 : 400 );
		}
		if ( ! ZJOB_Jobs::actor_can_manage( $uid, $job ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		return array( $uid, $job );
	}

	private static function person( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? (string) $u->display_name : ( $uid > 0 ? __( 'Someone who left', 'zorderz' ) : '' );
	}

	/* ── what the job is part of ────────────────────────────────────────────────────────────────────────── */

	/** The job's Project when this person may open it, else null. */
	private static function project( int $job, int $uid ): ?array {
		$pid = class_exists( 'Zjob_Project' ) ? (string) Zjob_Project::of_job( $job ) : '';
		$p   = '' !== $pid ? Zjob_Project::get( $pid ) : null;
		return $p && class_exists( 'Zjob_Project_Visibility' ) && Zjob_Project_Visibility::may_view_project( $uid, $p ) ? $p : null;
	}

	/** The estimate a job was made from, or null. */
	private static function estimate( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 || ! class_exists( 'ZEST_DB' ) || ! is_callable( array( 'ZEST_DB', 'estimates_table' ) ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; the id is a placeholder.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The lines of the job's estimate, the job's own marked: { estimate_num, lines: [ { name, detail, size, qty, unit, total,
	 * mine } ], total } or null. `total` is null for somebody who may not see money here.
	 */
	private static function scope( array $job, ?array $estimate, ?array $project, int $uid ): ?array {
		if ( ! $estimate || ! class_exists( 'ZJOB_Part_Sold' ) ) {
			return null;
		}
		$money = ZJOB_Rules::job_amounts() || ( $project && Zjob_Project_Visibility::decide_money( $uid, $project ) );
		$mine  = mb_strtolower( (string) ( $job['estimate_line_sig'] ?? '' ), 'UTF-8' );
		$items = json_decode( (string) ( $estimate['items_json'] ?? '' ), true );
		$out   = array();
		$sum   = 0.0;
		foreach ( is_array( $items ) ? $items : array() as $it ) {
			// One line at a time, so that each is known by the signature the job was made with.
			$l = is_array( $it ) ? ( ZJOB_Part_Sold::lines_of( array( 'items_json' => wp_json_encode( array( $it ) ) ), $money )[0] ?? null ) : null;
			if ( ! $l ) {
				continue;
			}
			$many  = $it['quantity'] ?? ( $it['qty'] ?? 0 );
			$words = array( sanitize_text_field( (string) ( $it['description'] ?? '' ) ), sanitize_text_field( (string) ( $it['sub_description'] ?? '' ) ), sanitize_text_field( (string) ( $it['dimensions'] ?? '' ) ) );
			$own   = ZJOB_Jobs::WHOLE === $mine || '' !== $mine && ( ZJOB_Jobs::line_sig( $words[0], $words[1], $words[2], $many ) === $mine || ZJOB_Jobs::line_sig( $words[0], $words[1], $words[2], (int) $many ) === $mine );   // the second: a job made when a count was whole
			$sum  += (float) ( $l['total'] ?? 0 );
			$out[] = array_intersect_key( $l, array_flip( array( 'name', 'detail', 'size', 'qty', 'unit', 'total' ) ) ) + array( 'mine' => $own );
		}
		if ( ! $out ) {
			return null;
		}
		$num = trim( (string) ( $estimate['doc_number'] ?? '' ) );
		$num = '' !== $num ? $num : trim( (string) ( $estimate['billing_doc_num'] ?? '' ) );
		return array(
			'estimate_num' => ZDZ_Doc_Number::clean( $num ),
			'lines'        => $out,
			'total'        => $money ? round( $sum, 2 ) : null,
		);
	}

	/* ── the job's own notes ────────────────────────────────────────────────────────────────────────────── */

	/** Can a note of this job be copied to the CRM: it has a lead of its own there, and the CRM is connected? */
	private static function crm_notes( array $job ): bool {
		return (int) ( $job['crm_child_lead_id'] ?? 0 ) > 0 && class_exists( 'ZJOB_CRM' ) && ZJOB_CRM::available();
	}

	private static function may_remove( array $note, array $job, int $uid ): bool {
		return (int) $note['author_id'] === $uid || ZJOB_Jobs::actor_can_close( $uid, $job );
	}

	/** The job's own notes, oldest first, answers under what they answer: { id, by, when, words, team, crm, can_remove, answers }. */
	public static function notes( array $job, int $uid ): array {
		$out = array();
		foreach ( class_exists( 'ZJOB_Notes' ) ? ZJOB_Notes::for_jobs( array( (int) $job['id'] ), array( 'limit' => 200 ) ) : array() as $r ) {
			$n = array(
				'id'         => (int) $r['id'],
				'by'         => self::person( (int) $r['author_id'] ),
				'when'       => ZJOB_Job_History::when_said( ZJOB_Job_History::ts( $r['created_at'], true ) ),
				'words'      => (string) $r['body'],
				'team'       => ZJOB_Notes::VIS_TEAM === (string) $r['visibility'],
				'crm'        => ! empty( $r['crm_copied_at'] ),
				'can_remove' => self::may_remove( $r, $job, $uid ),
				'answers'    => array(),
			);
			$root = (int) $r['parent_id'];
			if ( $root > 0 && isset( $out[ $root ] ) ) {
				$out[ $root ]['answers'][] = $n;
			} else {
				$out[ $n['id'] ] = $n;
			}
		}
		return array_values( $out );
	}

	/**
	 * A note of the Notes app, shared with everybody on a job, copied to the CRM: the specialist's own lead of that job.
	 * Answered only for a note on the Project the job is in, by somebody who may work on the job.
	 *
	 * @param array|null $said    what another app answered
	 * @param int        $uid     who presses
	 * @param string     $pid     the Project the note is on
	 * @param int        $job_id  the job it was opened from
	 * @param string     $words   the note
	 * @return array|null { ok, error }
	 */
	public static function copy_note( $said, $uid, $pid, $job_id, $words ) {
		$job = ZJOB_Jobs::get( (int) $job_id );
		if ( null !== $said || ! $job || '' === (string) $pid || (string) Zjob_Project::of_job( (int) $job_id ) !== (string) $pid || ! ZJOB_Jobs::actor_can_manage( (int) $uid, $job ) || ! self::crm_notes( $job ) ) {
			return $said;
		}
		$r = ZJOB_CRM::provider()->post_job_note( $job, ZJOB_Sealed::cut( (string) $words ), (int) $uid );
		if ( ! empty( $r['ok'] ) ) {
			ZJOB_Handoff::record_event( (int) $job_id, 'job_note_copied', (int) $uid, __( 'Copied a note to the CRM.', 'zorderz' ) );
		}
		return array( 'ok' => ! empty( $r['ok'] ), 'error' => (string) ( $r['error'] ?? '' ) );
	}

	/* ── the whole answer ───────────────────────────────────────────────────────────────────────────────── */

	/** Everything the sheet draws. The caller has asked whether this person may open the job. */
	public static function reply( array $job, int $uid ): array {
		$id       = (int) $job['id'];
		$job      = ZJOB_Set_Time::seen( $uid, $job );
		$project  = self::project( $id, $uid );
		$estimate = self::estimate( (int) ( $job['estimate_id'] ?? 0 ) );
		$got      = ZJOB_Media::for_job_judged( $id, true, $uid );
		$address  = trim( (string) ( $job['customer_address'] ?? '' ) );
		$solo     = ZJOB_Jobs::solo();
		$hub      = $project && ( ! class_exists( 'ZDZ_Plugin_API' ) || ZDZ_Plugin_API::user_can_access_app( $uid, 'projects' ) );
		return array(
			'id'           => $id,
			'solo'         => $solo,   // nobody else is there to share a note with, or to have done a step
			'moves'        => ZJOB_Book::on( $uid ) && (int) $job['assigned_user_id'] === $uid && in_array( (string) $job['status'], array( 'open', 'in_progress' ), true ),
			'kind'         => $solo ? ZJOB_Book::called( $job ) : zjob_component_label( (string) $job['component'] ),
			'status'       => (string) $job['status'],
			'customer'     => (string) $job['customer_name'],
			'business'     => (string) ( $job['customer_business'] ?? '' ),
			'address'      => $address,
			'phone'        => (string) ( $job['customer_phone'] ?? '' ),
			'map'          => '' !== $address ? ZJOB_Map_Point::for_address( $address ) : null,
			'placed'       => count( array_filter( array_column( $got['media'], 'has_gps' ) ) ),
			'when'         => ZJOB_Jobs::is_scheduled( $job ) ? ZJOB_Visits::when_words( (string) $job['scheduled_start_utc'], (string) ( $job['scheduled_end_utc'] ?? '' ) ) : '',
			'ready'        => ZJOB_Job_Stage::ready_words( $job ),
			'stage'        => ZJOB_Job_Stage::said( $job ),
			'source'       => ZJOB_Lead_Source::known( $job, $estimate ),
			// one person does everything: who does it, and who handed it to them, says nothing
			'does'         => $solo && (int) $job['assigned_user_id'] === $uid ? '' : self::person( (int) $job['assigned_user_id'] ),
			'handed'       => $solo && (int) $job['created_by'] === $uid ? '' : self::person( (int) $job['created_by'] ),
			'brand'        => (string) ( $job['brand'] ?? '' ),
			'qty'          => ZJOB_Jobs::WHOLE === (string) ( $job['estimate_line_sig'] ?? '' ) ? 0 : ZJOB_Jobs::count_of( $job['qty'] ?? 0 ),   // a job of the whole estimate is not "1" of anything
			'from'         => (string) ( $job['source_ref'] ?? '' ),
			'words'        => (string) ( $job['notes'] ?? '' ),
			'scope'        => self::scope( $job, $estimate, $project, $uid ),
			'project'      => $hub ? array( 'id' => (string) $project['id'], 'code' => (string) ( $project['human_code'] ?? '' ) ) : null,
			'media'        => $got['media'],
			'media_reason' => $got['reason'],
			'access'       => ZJOB_Sealed::of_job( $job, $uid ),
			'take'         => (bool) ZJOB_Media::camera_jobs( array( $job ), $uid ),
			'notes'        => self::notes( $job, $uid ),
			'notes_on'     => $project ? (string) $project['id'] : '',
			'notes_crm'    => self::crm_notes( $job ),
			'history'      => $solo ? array_map( static function ( $l ) { unset( $l['by'] ); return $l; }, ZJOB_Job_History::lines_of( $job ) ) : ZJOB_Job_History::lines_of( $job ),
		);
	}

	/** POST zjob_job_sheet { nonce, id }. */
	public static function ajax_open(): void {
		list( $uid, $job ) = self::gate();
		ZJOB_Media::sync_finish_photos( $job ); // the photos of a finish from before they were listed with the others
		wp_send_json_success( self::reply( $job, $uid ) );
	}

	/** POST zjob_job_note_add { nonce, id, words, team, crm } -> the job again, and what came of it. */
	public static function ajax_note_add(): void {
		list( $uid, $job ) = self::gate();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate() above.
		$words = isset( $_POST['words'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['words'] ) ) ) : '';
		$team  = ! empty( $_POST['team'] );
		$crm   = ! empty( $_POST['crm'] ) && $team; // a note that is not shared never leaves this site
		// phpcs:enable
		if ( '' === $words ) {
			wp_send_json_error( array( 'message' => __( 'Write something first.', 'zorderz' ) ), 400 );
		}
		$words = function_exists( 'mb_substr' ) ? mb_substr( $words, 0, self::NOTE_MAX, 'UTF-8' ) : substr( $words, 0, self::NOTE_MAX );
		$id    = ZJOB_Notes::add( (int) $job['id'], $uid, wp_slash( $words ), array( 'visibility' => $team ? ZJOB_Notes::VIS_TEAM : ZJOB_Notes::VIS_INTERNAL ) );
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'The note could not be saved. Try again.', 'zorderz' ) ), 500 );
		}
		$said = __( 'Saved.', 'zorderz' );
		if ( $crm && self::crm_notes( $job ) ) {
			$r    = ZJOB_CRM::provider()->post_job_note( $job, ZJOB_Sealed::cut( $words ), $uid );
			$said = ! empty( $r['ok'] ) ? __( 'Saved, and copied to the CRM.', 'zorderz' ) : __( 'Saved here. The CRM did not take it.', 'zorderz' );
			if ( ! empty( $r['ok'] ) ) {
				ZJOB_Notes::copied( $id );
			}
		}
		wp_send_json_success( self::reply( $job, $uid ) + array( 'message' => $said ) );
	}

	/** POST zjob_job_note_remove { nonce, id, note } -> the job again. Only a note of this very job. */
	public static function ajax_note_remove(): void {
		list( $uid, $job ) = self::gate();
		$note = ZJOB_Notes::one( isset( $_POST['note'] ) ? (int) $_POST['note'] : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate() above.
		if ( ! $note || (int) $note['job_id'] !== (int) $job['id'] ) {
			wp_send_json_error( array( 'message' => __( 'That note is not here any more.', 'zorderz' ) ), 404 );
		}
		if ( ! self::may_remove( $note, $job, $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Only whoever wrote it, or whoever signs the job off, can remove it.', 'zorderz' ) ), 403 );
		}
		if ( ZJOB_Notes::remove( (int) $note['id'], $uid ) ) {
			ZJOB_Handoff::record_event( (int) $job['id'], 'note_removed', $uid, __( 'Removed a note.', 'zorderz' ), array( 'note_id' => (int) $note['id'] ) );
		}
		wp_send_json_success( self::reply( $job, $uid ) + array( 'message' => __( 'Removed.', 'zorderz' ) ) );
	}
}
