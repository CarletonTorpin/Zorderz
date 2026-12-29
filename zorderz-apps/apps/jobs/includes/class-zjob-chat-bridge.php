<?php
/**
 * Zorderz Jobs — orchestrator/chat bridge: the job-handoff verb.
 *
 * Lets an authorized person say, in chat: "hand the second part of estimate
 * #1001 to Sam". The assistant emits the ZJOB_MARKER token; the chat engine parses it
 * server-side, injects the TRUE caller identity, and calls handoff_from_chat(). The
 * assistant never touches the DB or the CRM directly.
 *
 * MARKER: ZJOB_MARKER = '[ZDZ_JOB_HANDOFF]' (defined in app.php). The token lives in
 * ONE constant, referenced here and exposed to the engine via the `zdz_job_markers`
 * filter — never typed as a literal.
 *
 * CONTRACT:
 *   - SIDE-EFFECTING -> preview-then-confirm (two turns). Turn 1 writes nothing.
 *   - kiosk-forbidden, resolved server-side (most-restrictive-wins).
 *   - requires the job-handoff data permission (server-authoritative).
 *   - NEVER writes to billing (the customer's estimate/invoice is untouched; the
 *     split lives only in the app + a CRM child lead).
 *
 * And one that only reads: jobs.project_lookup, "Where does the job on Oak Street stand?" (project_lookup()).
 *
 * Reuses the same core the widget uses (ZJOB_Jobs::create + the ZJOB_CRM seam), so a
 * chat handoff and a tapped handoff are identical records.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Chat_Bridge {

	/** Source tag for the audit trail. */
	const SOURCE = 'jobs';

	/* =======================================================================
	 * AVAILABILITY
	 * ======================================================================= */

	/** Usable for the orchestrator when the jobs table exists. */
	public static function is_available(): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! class_exists( 'ZJOB_DB' ) ) {
			return false;
		}
		$table = ZJOB_DB::table();
		return ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
	}

	/* =======================================================================
	 * THE VERB: project_lookup()  (READ)
	 * ======================================================================= */

	/** Projects looked at for a few words, and named when more than one fits. */
	const LOOK_AT = 200;
	const NAMED   = 6;

	/** The registry's row for jobs.project_lookup. */
	public static function project_lookup_descriptor(): array {
		return array(
			'verb'          => 'jobs.project_lookup',
			'source'        => self::SOURCE,
			'app'           => 'jobs',
			'min_tier'      => 'viewer', // whose Project it is decides, below
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'outside'       => false,
			'needs_app'     => true,
			'summary'       => 'Where one Project stands (is it scheduled, how much of it is done, its photos and notes), by a customer, an address, or its code.',
		);
	}

	/**
	 * Where a Project stands, for the person asking: found by its code, or by part of a customer's name or an address, among
	 * the Projects this person may open. One they may not open and one that is not there get the same words. Several that fit
	 * are named, never guessed between.
	 *
	 * The sentence is composed here from what the opened Project shows this person: no note's words, no photo, and what was
	 * billed only where the Project's own money rule says so. In Privacy View a Project is found by its code only, and its
	 * customer and street are their pseudonyms.
	 *
	 * @param array $payload { query: the words, project_id: a Project's id }; the registry stamps who is asking
	 * @return array the envelope; `project` { id, code, customer, address, status } and `facts` when one Project is meant
	 */
	public static function project_lookup( array $payload ): array {
		$ctx = self::resolve_context( $payload );
		$out = self::base( $ctx );
		if ( ! empty( $ctx['is_kiosk'] ) ) {
			return array_merge( $out, array( 'error' => 'forbidden_on_kiosk', 'denied' => true, 'message' => __( 'Projects are not looked up on the shared device.', 'zorderz' ) ) );
		}
		$uid = (int) $ctx['user_id'];
		if ( $uid <= 0 ) {
			return array_merge( $out, array( 'error' => 'forbidden', 'denied' => true, 'message' => __( 'Sign in first.', 'zorderz' ) ) );
		}
		if ( ! class_exists( 'Zjob_Project' ) || ! class_exists( 'Zjob_Project_Resolver' ) || ! class_exists( 'Zjob_Project_Visibility' ) ) {
			return array_merge( $out, array( 'error' => 'unavailable', 'message' => __( 'Projects can\'t be read just now.', 'zorderz' ) ) );
		}
		$words = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $payload['query'] ?? '' ) ) );
		$id    = trim( (string) ( $payload['project_id'] ?? '' ) );
		if ( '' === $words && '' === $id ) {
			return self::clarify( $ctx, __( 'Which project? Give me a customer, an address, or the project\'s code.', 'zorderz' ) );
		}
		$pv    = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		$found = '' !== $id ? array( $id => array() ) : self::projects_like( $words, $uid, $pv );
		$open  = array();
		foreach ( array_keys( $found ) as $pid ) {
			$p = Zjob_Project::get( (string) $pid );
			if ( is_array( $p ) && Zjob_Project::WORK_TYPE === ( $p['work_type'] ?? '' ) && Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
				$open[] = $p;
				if ( count( $open ) > self::NAMED ) {
					break;
				}
			}
		}
		if ( ! $open ) {
			/* translators: %s: the words somebody looked for */
			return self::clarify( $ctx, sprintf( __( 'I found no project of yours for "%s".', 'zorderz' ), '' !== $words ? $words : $id ) ) + array( 'found' => 0 );
		}
		if ( count( $open ) > 1 ) {
			$list = array();
			foreach ( array_slice( $open, 0, self::NAMED ) as $p ) {
				$r      = self::project_row( $p, $pv );
				$list[] = '- ' . $r['code'] . ' · ' . $r['customer'] . ( '' !== $r['address'] ? ' · ' . $r['address'] : '' );
			}
			/* translators: %s: the words somebody looked for */
			$head = sprintf( __( 'More than one project fits "%s":', 'zorderz' ), $words );
			return self::clarify( $ctx, $head . "\n" . implode( "\n", $list ) . ( count( $open ) > self::NAMED ? "\n- …" : '' ) . "\n\n" . __( 'Ask again with the code of the one you mean.', 'zorderz' ) ) + array( 'found' => count( $open ) );
		}
		$p = $open[0];
		$g = Zjob_Project_Resolver::gather( $uid, (string) $p['id'] );
		if ( empty( $g['ok'] ) ) {
			/* translators: %s: the words somebody looked for */
			return self::clarify( $ctx, sprintf( __( 'I found no project of yours for "%s".', 'zorderz' ), '' !== $words ? $words : $id ) ) + array( 'found' => 0 );
		}
		$row = self::project_row( $p, $pv );
		$say = self::where_it_stands( $p, $g, $uid );
		return array_merge( $out, array(
			'success' => true,
			'verb'    => 'jobs.project_lookup',
			'found'   => 1,
			'project' => $row,
			'facts'   => $say['facts'],
			'message' => '**' . $row['customer'] . '** (' . $row['code'] . ')' . ( '' !== $row['address'] ? ', ' . $row['address'] : '' ) . "\n" . implode( "\n", $say['lines'] ),
		) );
	}

	/** The Projects some words may mean, not yet asked who may open them: [ id => true ]. A code written whole means that Project alone. */
	private static function projects_like( string $words, int $uid, bool $pv ): array {
		$fold = static function ( $s ): string {
			$s = function_exists( 'remove_accents' ) ? remove_accents( (string) $s ) : (string) $s;
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		};
		$w     = $fold( $words );
		$rows  = Zjob_Project::list_for( $uid, array( 'limit' => self::LOOK_AT, 'reading' => true, 'confirmed' => true ) );
		$codes = array();
		foreach ( $rows as $r ) {
			$codes[ (string) $r['id'] ] = (string) ( $r['human_code'] ?? '' );
		}
		$index = class_exists( 'ZJOB_Project_Locate' ) ? ZJOB_Project_Locate::search( $words, self::LOOK_AT ) : array();
		$more  = array_diff( $index, array_map( 'strval', array_keys( $codes ) ) );
		foreach ( $more ? (array) Zjob_Project::brief( $more ) : array() as $pid => $b ) { // older than the list reaches
			if ( is_array( $b ) ) {
				$codes[ (string) $pid ] = (string) $b['human_code'];
			}
		}
		$exact = array_filter( $codes, static function ( $c ) use ( $w, $fold ) {
			return '' !== $c && $fold( $c ) === $w;
		} );
		if ( $exact || $pv || strlen( $w ) < 3 ) {
			return array_fill_keys( array_map( 'strval', array_keys( $exact ) ), true ); // in Privacy View a name typed is never confirmed
		}
		$out    = array_fill_keys( array_intersect( $index, array_map( 'strval', array_keys( $codes ) ) ), true );
		$listed = class_exists( 'ZJOB_Project_Locate' ) ? (array) ZJOB_Project_Locate::rows( array_map( 'strval', array_keys( $codes ) ) ) : array();
		foreach ( $rows as $r ) { // what the address index has not listed yet, and the name of a business, are read from the Project itself
			$pid = (string) $r['id'];
			if ( ! isset( $out[ $pid ] ) && ( ! isset( $listed[ $pid ] ) || '' === (string) $listed[ $pid ]['name'] )
				&& false !== strpos( $fold( implode( "\n", Zjob_Project::customer_facts( $pid ) ) ), $w ) ) {
				$out[ $pid ] = true;
			}
		}
		return $out;
	}

	/** Whose Project it is, as the Projects list writes it for this person. */
	private static function project_row( array $p, bool $pv ): array {
		$c   = Zjob_Project::customer_facts( (string) $p['id'] );
		$row = array(
			'id'       => (string) $p['id'],
			'code'     => (string) ( $p['human_code'] ?? '' ),
			'customer' => '' !== (string) $c['name'] ? (string) $c['name'] : (string) $c['business'],
			'business' => (string) $c['business'],
			'address'  => (string) $c['address'],
			'status'   => (string) ( $p['state'] ?? '' ),
		);
		if ( $pv ) {
			$row = ZJOB_Privacy_View::rows( array( 'rows' => array( $row ) ) )['rows'][0];
		} elseif ( class_exists( 'ZJOB_Sealed' ) ) {
			$row = ZJOB_Sealed::deep( $row );
		}
		foreach ( array( 'code', 'customer', 'business', 'address' ) as $k ) {
			$row[ $k ] = trim( (string) preg_replace( '/[<>\[\]*_`~\\\\|]+|\s+/u', ' ', $row[ $k ] ) );
		}
		$row['customer'] = '' !== $row['customer'] ? $row['customer'] : __( 'No customer named', 'zorderz' );
		return $row;
	}

	/** The lines about one Project, each built from what the opened Project shows this person: { lines, facts }. */
	private static function where_it_stands( array $p, array $g, int $uid ): array {
		$pid   = (string) $p['id'];
		$sum   = Zjob_Project::summarize_project( $pid );
		$rows  = Zjob_Project::project_rows_for( $uid, $pid );
		$lines = array();
		$facts = array();
		$stage = class_exists( 'ZJOB_Part_Stage' ) && method_exists( 'ZJOB_Part_Stage', 'of' ) ? ( ZJOB_Part_Stage::of( array( $pid ) )[ $pid ] ?? null ) : null;
		if ( is_array( $stage ) && '' !== (string) ( $stage['label'] ?? '' ) ) {
			$facts['stage'] = (string) $stage['key'];
			/* translators: %s: how far a Project is, such as "Scheduled" */
			$lines[] = '- ' . sprintf( __( 'Stage: %s.', 'zorderz' ), (string) $stage['label'] );
		} else {
			$facts['status'] = (string) ( $p['state'] ?? '' );
			$words           = array(
				'open'      => __( 'Not started yet.', 'zorderz' ),
				'active'    => __( 'In progress.', 'zorderz' ),
				'waiting'   => __( 'Waiting on a sign-off.', 'zorderz' ),
				'completed' => __( 'Finished.', 'zorderz' ),
				'cancelled' => __( 'Cancelled.', 'zorderz' ),
			);
			if ( 0 === (int) ( $sum['job_count'] ?? 0 ) && 'open' === $facts['status'] && class_exists( 'Zjob_Project' ) ) {
				$q               = Zjob_Project::quoted_status( $pid );
				$facts['status'] = $q['code'] >= 3 ? 'accepted' : 'quoted';
				$lines[]         = '- ' . ( $q['code'] >= 3 ? __( 'Accepted, with no work booked on it yet.', 'zorderz' ) : __( 'Still a quote.', 'zorderz' ) );
			} else {
				$lines[] = '- ' . ( $words[ $facts['status'] ] ?? __( 'I can\'t tell how far it is.', 'zorderz' ) );
			}
		}
		if ( $rows ) {
			$done  = 0;
			$kinds = array();
			foreach ( $rows as $j ) {
				$done += in_array( (string) $j['status'], array( 'done', 'cancelled' ), true ) ? 1 : 0;
				$kinds[ function_exists( 'zjob_component_label' ) ? zjob_component_label( (string) $j['component'] ) : (string) $j['component'] ] = true;
			}
			$facts['parts'] = array( 'total' => count( $rows ), 'done' => $done );
			/* translators: 1: how many parts of a job are finished, 2: how many there are, 3: what the parts are */
			$lines[] = '- ' . sprintf( _n( '%1$d of %2$d part finished (%3$s).', '%1$d of %2$d parts finished (%3$s).', count( $rows ), 'zorderz' ), $done, count( $rows ), implode( ', ', array_keys( $kinds ) ) );
		}
		$day = class_exists( 'ZJOB_Projects_Ajax' ) ? ZJOB_Projects_Ajax::install_chip( $pid, $uid ) : array();
		if ( 'scheduled' === ( $day['status'] ?? '' ) && '' !== (string) $day['line'] ) {
			$facts['scheduled'] = true;
			/* translators: %s: a day, and a time when there is one */
			$lines[] = '- ' . sprintf( __( 'On the calendar: %s.', 'zorderz' ), $day['line'] . ( '' !== (string) ( $day['time'] ?? '' ) ? ', ' . $day['time'] : '' ) );
		} elseif ( 'cancelled' !== ( $p['state'] ?? '' ) && 'completed' !== ( $p['state'] ?? '' ) && 'not_applicable' !== ( $day['status'] ?? '' ) ) {
			$facts['scheduled'] = false;
			$lines[]            = '- ' . __( 'Nothing is on the calendar for it.', 'zorderz' );
		}
		$rec = $g['panels']['record'] ?? array();
		if ( Zjob_Project_Resolver::STATE_OK === ( $rec['state'] ?? '' ) ) {
			$facts['photos'] = (int) ( $rec['data']['photo_count'] ?? 0 );
			$facts['notes']  = (int) ( $rec['data']['note_count'] ?? 0 );
			$lines[]         = '- ' . sprintf(
				/* translators: 1: "3 photos", 2: "1 note" */
				__( '%1$s and %2$s on file.', 'zorderz' ),
				/* translators: %d: how many photos */
				sprintf( _n( '%d photo', '%d photos', $facts['photos'], 'zorderz' ), $facts['photos'] ),
				/* translators: %d: how many notes */
				sprintf( _n( '%d note', '%d notes', $facts['notes'], 'zorderz' ), $facts['notes'] )
			);
		}
		if ( ! empty( $g['see_money'] ) ) {
			$bill = self::billed( $pid, $g );
			if ( '' !== $bill ) {
				$lines[] = '- ' . $bill;
			}
		}
		foreach ( (array) $g['panels'] as $sid => $panel ) {
			if ( Zjob_Project_Resolver::STATE_UNAVAILABLE === ( $panel['state'] ?? '' ) && in_array( $sid, array( 'schedule', 'record' ), true ) ) {
				$lines[] = '- ' . ( 'schedule' === $sid ? __( 'The calendar could not be read just now.', 'zorderz' ) : __( 'Its photos and notes could not be read just now.', 'zorderz' ) );
			}
		}
		return array( 'lines' => $lines, 'facts' => $facts );
	}

	/** What was billed, for someone the Project's own money rule lets see it; '' when nobody looked. */
	private static function billed( string $pid, array $g ): string {
		$f = class_exists( 'ZJOB_Part_Billing' ) && method_exists( 'ZJOB_Part_Billing', 'facts' ) ? ( ZJOB_Part_Billing::facts( array( $pid ) )[ $pid ] ?? null ) : null;
		$b = $g['panels']['billing_amount'] ?? array();
		if ( Zjob_Project_Resolver::STATE_OK === ( $b['state'] ?? '' ) && class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money' ) ) {
			$m = static function ( $cents ) {
				return ZDZ_Business_Profile::money( (int) $cents / 100 );
			};
			$d = $b['data'];
			return (int) $d['due_cents'] > 0
				/* translators: 1: an amount, 2: an amount */
				? sprintf( __( 'Invoiced: %1$s, of which %2$s is still owed.', 'zorderz' ), $m( $d['total_cents'] ), $m( $d['due_cents'] ) )
				/* translators: %s: an amount */
				: sprintf( __( 'Invoiced: %s, paid in full.', 'zorderz' ), $m( $d['total_cents'] ) );
		}
		$states = (array) ( $g['panels']['billing']['data']['billing'] ?? array() );
		if ( is_array( $f ) ? ! empty( $f['invoiced'] ) : in_array( 'invoiced', $states, true ) ) {
			return is_array( $f ) && ! empty( $f['paid'] ) ? __( 'Invoiced, and paid in full.', 'zorderz' ) : __( 'It has been invoiced.', 'zorderz' );
		}
		return is_array( $f ) || in_array( 'not_invoiced', $states, true ) ? __( 'Not invoiced yet.', 'zorderz' ) : '';
	}

	/* =======================================================================
	 * THE VERB — handoff_from_chat()  (WRITE, preview->confirm)
	 * ======================================================================= */

	/**
	 * Hand a job component to a specialist as a tracked sub-job (+ CRM child lead).
	 *
	 * Turn 1 (confirmed=false): returns a preview (requires_confirm=true), writes nothing.
	 * Turn 2 (confirmed=true) : app record + CRM child lead (fail-open on the CRM).
	 *
	 * @param array $payload
	 * @return array
	 */
	public static function handoff_from_chat( array $payload ): array {
		$ctx = self::resolve_context( $payload );
		$out = self::base( $ctx );

		// Never on the shared kiosk.
		if ( ! empty( $ctx['is_kiosk'] ) ) {
			return array_merge( $out, array(
				'error'   => 'forbidden_on_kiosk',
				'message' => 'Handing off jobs is not allowed on the shared device.',
			) );
		}

		// Never by an account in Privacy View, nor while that cannot be told: a chat cannot show what is a test.
		if ( class_exists( 'ZDZ_Privacy_View' ) && class_exists( 'ZJOB_Project_PV_Test' ) && false !== ZJOB_Project_PV_Test::is_pv( (int) $ctx['user_id'] ) ) {
			return array_merge( $out, array(
				'error'   => 'forbidden',
				'message' => __( 'Jobs cannot be handed off from the chat in Privacy View.', 'zorderz' ),
			) );
		}

		// Must hold the job-handoff data permission.
		if ( ! class_exists( 'ZJOB_Jobs' )
			|| ! ZJOB_Jobs::user_can_hand_off( (int) $ctx['user_id'] ) ) {
			return array_merge( $out, array(
				'error'   => 'forbidden',
				'message' => 'You do not have permission to hand off jobs.',
			) );
		}

		// Resolve the specialist (assignee) -> a WP user id.
		$assignee_raw = trim( (string) ( $payload['assignee'] ?? '' ) );
		if ( $assignee_raw === '' ) {
			return self::clarify( $ctx, 'Who should I hand this off to?' );
		}
		$assignee_id = self::resolve_assignee_to_wp_user( $assignee_raw, (int) $ctx['user_id'] );
		if ( $assignee_id <= 0 ) {
			return self::clarify( $ctx, sprintf(
				'I could not find an app user for "%s". Give me the exact name, or set their code / initials on their profile.',
				$assignee_raw
			) );
		}
		$assignee_user = get_userdata( $assignee_id );
		$assignee_name = $assignee_user ? $assignee_user->display_name : $assignee_raw;
		if ( isset( $payload['assignee_user_id'] ) && (int) $payload['assignee_user_id'] !== $assignee_id ) {   // whom the card named (preview_handoff())
			return self::clarify( $ctx, __( 'That name stands for somebody else in the team now.', 'zorderz' ) );
		}

		$component = sanitize_key( (string) ( $payload['component'] ?? '' ) );
		if ( $component === '' ) {
			$component = function_exists( 'zjob_default_component' ) ? zjob_default_component() : 'other';
		}
		$comp_label     = function_exists( 'zjob_component_label' ) ? zjob_component_label( $component ) : $component;
		$customer_name  = sanitize_text_field( (string) ( $payload['customer_name'] ?? '' ) );
		$source_ref     = sanitize_text_field( (string) ( $payload['source_ref'] ?? '' ) );
		$parent_lead_id = (int) ( $payload['parent_lead_id'] ?? 0 );
		$contact_id     = (int) ( $payload['crm_contact_id'] ?? 0 );
		$brand          = sanitize_text_field( (string) ( $payload['brand'] ?? '' ) );
		$qty            = ZJOB_Jobs::count_of( $payload['qty'] ?? 0 );
		$notes          = sanitize_textarea_field( (string) ( $payload['notes'] ?? '' ) );

		$label = $customer_name !== '' ? $customer_name : ( $source_ref !== '' ? $source_ref : 'this job' );

		// TURN 1 — preview only, write nothing.
		$confirmed = ! empty( $payload['confirmed'] );
		if ( ! $confirmed ) {
			return array_merge( $out, array(
				'success'          => true,
				'requires_confirm' => true,
				'action'           => 'handoff_component',
				'assignee'         => array( 'wp_user_id' => $assignee_id, 'name' => $assignee_name ),
				'component'        => $component,
				'customer_name'    => $customer_name,
				'source_ref'       => $source_ref,
				'message'          => sprintf(
					'Ready to hand the %s%s for %s to %s. This stays internal - it will NOT appear on the customer\'s billing document. Reply "yes" to confirm.',
					$comp_label,
					$qty > 0 ? ' (' . $qty . ')' : '',
					$label,
					$assignee_name
				),
			) );
		}

		// TURN 2 — create the app record, then mirror to the CRM (fail-open).
		$data = array(
			'component'        => $component,
			'customer_name'    => $customer_name,
			'source_ref'       => $source_ref,
			'parent_lead_id'   => $parent_lead_id,
			'crm_contact_id'   => $contact_id,
			'assigned_user_id' => $assignee_id,
			'brand'            => $brand,
			'qty'              => $qty,
			'notes'            => $notes,
		);
		$id = ZJOB_Jobs::create( $data, (int) $ctx['user_id'] );
		if ( $id <= 0 ) {
			return array_merge( $out, array(
				'error'   => 'create_failed',
				'message' => 'I could not record the handoff.',
			) );
		}

		$crm_ok        = false;
		$child_lead_id = 0;
		if ( class_exists( 'ZJOB_CRM' ) ) {
			$row = ZJOB_Jobs::get( $id );
			if ( $row ) {
				$crm = ZJOB_CRM::provider()->create_child_lead( $row );
				$crm_ok = ! empty( $crm['ok'] );
				$child_lead_id = (int) ( $crm['child_lead_id'] ?? 0 );
				if ( $child_lead_id > 0 ) {
					ZJOB_Jobs::attach_child_lead( $id, $child_lead_id );
				}
			}
		}

		return array_merge( $out, array(
			'success'       => true,
			'action'        => 'handoff_component',
			'job_id'        => $id,
			'assignee'      => array( 'wp_user_id' => $assignee_id, 'name' => $assignee_name ),
			'component'     => $component,
			'child_lead_id' => $child_lead_id,
			'message'       => sprintf(
				'Handed the %s for %s to %s.%s Not billed on the customer\'s document.',
				$comp_label,
				$label,
				$assignee_name,
				$crm_ok
					? ( $child_lead_id > 0 ? ' CRM lead #' . $child_lead_id . ' created and assigned.' : ' Mirrored to the CRM.' )
					: ' (Recorded in the app; CRM sync incomplete - assign in the CRM if needed.)'
			),
		) );
	}

	/**
	 * jobs.handoff before the press of Confirm: who it goes to, worked out (a question when that is not one person of the
	 * team), and what of which job. A refusal is said here, before a card is shown. Writes nothing.
	 *
	 * @return array the shape a write's `preview` answers in (ZANA_Actions)
	 */
	public static function preview_handoff( array $payload, array $said = array() ): array {
		$r = self::handoff_from_chat( array( 'confirmed' => false ) + array_diff_key( $payload, array( 'assignee_user_id' => 1 ) ) );
		if ( empty( $r['requires_confirm'] ) ) {
			return array( 'ok' => false, 'message' => (string) ( $r['message'] ?? '' ) );
		}
		$what = function_exists( 'zjob_component_label' ) ? (string) zjob_component_label( (string) $r['component'] ) : (string) $r['component'];
		$qty  = ZJOB_Jobs::count_of( $payload['qty'] ?? 0 );
		$of   = '' !== (string) $r['customer_name'] ? (string) $r['customer_name'] : (string) $r['source_ref'];
		$line = static function ( string $label, $value ): string {
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			return '' !== $value ? $label . ' ' . $value : '';
		};
		return array(
			'ok'    => true,
			'args'  => array( 'assignee_user_id' => (int) $r['assignee']['wp_user_id'] ) + array_intersect_key( $payload, array_flip( array( 'assignee', 'component', 'customer_name', 'source_ref', 'parent_lead_id', 'crm_contact_id', 'brand', 'qty', 'notes' ) ) ),
			'what'  => '' !== $of
				/* translators: 1: a part of a job, 2: whose job, 3: a teammate */
				? sprintf( __( 'hand the %1$s of %2$s to %3$s', 'zorderz' ), $what, $of, (string) $r['assignee']['name'] )
				/* translators: 1: a part of a job, 2: a teammate */
				: sprintf( __( 'hand the %1$s to %2$s', 'zorderz' ), $what, (string) $r['assignee']['name'] ),
			'lines' => array_values( array_filter( array(
				$line( __( 'To:', 'zorderz' ), $r['assignee']['name'] ),
				$line( __( 'Part:', 'zorderz' ), $what . ( $qty > 0 ? ' × ' . $qty : '' ) ),
				$line( __( 'Customer:', 'zorderz' ), $r['customer_name'] ),
				$line( __( 'Estimate:', 'zorderz' ), $r['source_ref'] ),
				$line( __( 'CRM lead:', 'zorderz' ), (int) ( $payload['parent_lead_id'] ?? 0 ) > 0 ? '#' . (int) $payload['parent_lead_id'] : '' ),
				$line( __( 'CRM contact:', 'zorderz' ), (int) ( $payload['crm_contact_id'] ?? 0 ) > 0 ? '#' . (int) $payload['crm_contact_id'] : '' ),
				$line( __( 'Brand:', 'zorderz' ), $payload['brand'] ?? '' ),
				$line( __( 'Notes:', 'zorderz' ), $payload['notes'] ?? '' ),
				__( 'This stays inside the team: nothing changes on the customer\'s estimate or invoice.', 'zorderz' ),
			), 'strlen' ) ),
		);
	}

	/* =======================================================================
	 * HELPERS (self-contained envelope, same SHAPE as the platform contract)
	 * ======================================================================= */

	/**
	 * Resolve engine-authoritative context. The engine injects user_id/is_kiosk; we
	 * re-derive kiosk from the role most-restrictive-wins so a forged hint can never
	 * lift the kiosk block.
	 */
	private static function resolve_context( array $payload ): array {
		$uid = (int) ( $payload['user_id'] ?? 0 );
		if ( $uid <= 0 && function_exists( 'get_current_user_id' ) ) {
			$uid = (int) get_current_user_id();
		}
		$is_kiosk = ! empty( $payload['is_kiosk'] );
		if ( class_exists( 'ZDZ_Hierarchy' ) && $uid > 0 && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			$is_kiosk = true;
		}
		return array( 'user_id' => $uid, 'is_kiosk' => $is_kiosk );
	}

	/** The base response envelope every return merges onto. */
	private static function base( array $ctx ): array {
		return array(
			'success' => false,
			'error'   => '',
			'source'  => self::SOURCE,
			'kiosk'   => ! empty( $ctx['is_kiosk'] ),
		);
	}

	/** A "needs clarification" return — never a silent no-op. */
	private static function clarify( array $ctx, string $message ): array {
		return array_merge( self::base( $ctx ), array(
			'success'       => true,
			'needs_clarify' => true,
			'message'       => $message,
		) );
	}

	/**
	 * Resolve a free-text specialist (a name, a code, or "me") to a WP user id.
	 *
	 * Party binding: the authoritative roster is ZDZ_Party::selectable_people(). A
	 * `zdz_resolve_party_code` filter lets the Party service (or a site) supply a
	 * hardened code resolver. Matching is EXACT (never fuzzy — the identity safety
	 * floor): exact code (case-sensitive), then exact initials, then exact display
	 * name, then a unique first-name match. Returns 0 when unsure (never guesses).
	 */
	private static function resolve_assignee_to_wp_user( string $assignee, int $actor_id ): int {
		$assignee = trim( $assignee );
		if ( $assignee === '' ) {
			return 0;
		}
		if ( in_array( strtolower( $assignee ), array( 'me', 'myself' ), true ) ) {
			return $actor_id;
		}
		// Party-service (or site) code resolver, when present.
		$pre = (int) apply_filters( 'zdz_resolve_party_code', 0, $assignee );
		if ( $pre > 0 ) {
			return $pre;
		}

		// The authoritative roster.
		$people = ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) )
			? ZDZ_Party::selectable_people( array( 'include_self' => true ) )
			: array();

		if ( empty( $people ) ) {
			// Fallback: exact/first-name match over app users.
			return self::resolve_over_users( $assignee );
		}

		// (a) exact salesperson code (case-sensitive), unique.
		if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_salesperson_code' ) ) {
			$codes = array();
			foreach ( $people as $p ) {
				$code = (string) ZDZ_Core_Settings::get_salesperson_code( (int) $p['id'] );
				if ( $code !== '' && $code === $assignee ) { // exact, case-sensitive
					$codes[] = (int) $p['id'];
				}
			}
			if ( count( $codes ) === 1 ) {
				return $codes[0];
			}
		}
		// (b) exact initials (case-insensitive), unique: a person's own code first, then the first letters of a name.
		foreach ( array( 'shown', 'initials' ) as $key ) {
			$ini = array();
			foreach ( $people as $p ) {
				if ( ! empty( $p[ $key ] ) && strcasecmp( (string) $p[ $key ], $assignee ) === 0 ) {
					$ini[] = (int) $p['id'];
				}
			}
			if ( count( $ini ) === 1 ) {
				return $ini[0];
			}
		}
		// (c) exact display name (case-insensitive), unique.
		$names = array();
		foreach ( $people as $p ) {
			if ( strcasecmp( trim( (string) $p['name'] ), $assignee ) === 0 ) {
				$names[] = (int) $p['id'];
			}
		}
		if ( count( $names ) === 1 ) {
			return $names[0];
		}
		// (d) unique first-name match.
		$first = array();
		foreach ( $people as $p ) {
			$fn = strtok( trim( (string) $p['name'] ), ' ' );
			if ( $fn !== false && strcasecmp( $fn, $assignee ) === 0 ) {
				$first[] = (int) $p['id'];
			}
		}
		if ( count( $first ) === 1 ) {
			return $first[0];
		}
		return 0; // ambiguous / not found -> caller asks
	}

	/** Fallback resolver over app users (exact display name, then unique first name). */
	private static function resolve_over_users( string $assignee ): int {
		$users = get_users( array( 'fields' => array( 'ID', 'display_name' ), 'number' => 500 ) );
		$names = array();
		foreach ( $users as $u ) {
			if ( strcasecmp( trim( (string) $u->display_name ), $assignee ) === 0 ) {
				$names[] = (int) $u->ID;
			}
		}
		if ( count( $names ) === 1 ) {
			return $names[0];
		}
		$first = array();
		foreach ( $users as $u ) {
			$fn = strtok( trim( (string) $u->display_name ), ' ' );
			if ( $fn !== false && strcasecmp( $fn, $assignee ) === 0 ) {
				$first[] = (int) $u->ID;
			}
		}
		return count( $first ) === 1 ? $first[0] : 0;
	}

	/**
	 * Capability descriptor for the orchestrator registry. HIGH-trust,
	 * side-effecting, kiosk-forbidden.
	 */
	public static function get_capability_descriptor(): array {
		return array(
			'verb'        => 'jobs.handoff',
			'source'      => self::SOURCE,
			'marker'      => defined( 'ZJOB_MARKER' ) ? ZJOB_MARKER : '[ZDZ_JOB_HANDOFF]',
			'min_tier'    => 'staff',
			'kiosk'       => false,
			'side_effect' => true,
			'confirm'     => true,
			'preview'     => array( __CLASS__, 'preview_handoff' ),
			'summary'     => 'Hand a job component to a specialist as a tracked sub-job (app + CRM child lead; never billing).',
		);
	}
}
