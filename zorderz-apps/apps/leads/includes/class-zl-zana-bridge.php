<?php
/**
 * ZL_ZANA_Bridge: what the chat may ask of Leads. app.php registers its verbs on `zdz_register_capabilities`; the chat plans a
 * question, calls one, and draws what comes back.
 *
 *   lookup_for_zana()        one customer's leads and where they stand
 *   find_leads_for_zana()    leads by territory, place, status, age or salesperson
 *   assign_leads_from_zana() leads given to a person, after preview_assign() has shown whose they are and the person pressed yes
 *   create_lead_from_zana()  a new lead in the CRM, without an estimate, after preview_create() has shown it, with the open leads
 *                            this customer has there already
 *   assigned_leads_grouped() for Estimates: every assigned lead by salesperson
 *
 * The answers come from the app's own leads (zl_leads). Only a fresh stage is read from the CRM, through the theme's shared
 * client (ZDZ_Core_Nutshell), and an answer never waits for it.
 *
 * WHAT HOLDS FOR EVERY ANSWER, decided here and never left to the Ai:
 *   - Who asks is worked out from the signed-in person, not from the payload. The shared device, and a device in Demo Mode,
 *     get name, town, stage and work only: no phone, email, address or amount. Elsewhere the person's own rights in
 *     Leads decide (view_contact_info, view_pricing).
 *   - A Privacy View account gets nothing.
 *   - An amount is one that is kept with the lead. Nothing is added up here.
 *   - Nobody found is said as that. Several who could be meant are asked about, not guessed.
 *   - The CRM's lead number is passed on, so that a link is made from it and not from a name.
 *   - Every method returns an array and never throws.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_ZANA_Bridge {

	/** Source tag for the audit trail (every return carries `source`). */
	const SOURCE = 'leads';

	/** How sure a match on a name must be, 0 to 1. Below it the answer is a question. */
	const CONFIDENCE_FLOOR = 0.45;

	/** Can the chat ask about leads? When their table is there: no CRM and no billing system is needed for that. */
	public static function is_available(): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'zl_leads';
		return ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * ONE CUSTOMER
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * One customer's leads, and where they stand.
	 *
	 * @param array $payload customer or query (the name), user_id (only read with nobody signed in), tier and is_kiosk (they can
	 *                       only make the answer shorter), enrich (true: ask the CRM for the stage now)
	 * @return array base()'s fields: success, error, message, kiosk (the short answer was given), needs_clarify with candidates
	 *               ({ label, lead_id } each) when nobody is meant for sure, resolved { first_name, last_name, city, confidence },
	 *               leads (shape_lead_view()), pipeline_stage
	 */
	public static function lookup_for_zana( array $payload ): array {
		try {
			$ctx   = self::resolve_context( $payload );
			if ( self::is_closed_to( $ctx, $payload ) ) {
				return self::closed();
			}
			$query = self::clean_query( $payload['customer'] ?? $payload['query'] ?? '' );

			if ( $query === '' ) {
				return self::clarify( $ctx, 'Who would you like me to look up? Give me a name.' );
			}

			$matches = self::match_leads_by_name( $query );

			// The table holds every lead there ever was, so nobody found is nobody.
			if ( empty( $matches ) ) {
				return array_merge( self::base( $ctx ), array(
					'success'  => true,
					'message'  => sprintf(
						"I couldn't find a lead matching \"%s\" in the lead pipeline. Want me to check the spelling, or search a different name?",
						$query
					),
					'leads'    => array(),
					'resolved' => null,
				) );
			}

			// Not sure enough: ask, with the ones it could be.
			$best = $matches[0];
			if ( (float) $best['confidence'] < self::CONFIDENCE_FLOOR ) {
				$cands = array();
				foreach ( array_slice( $matches, 0, 4 ) as $m ) {
					$cands[] = array(
						'label'   => trim( $m['first_name'] . ' ' . $m['last_name'] )
							. ( $m['city'] ? ' (' . $m['city'] . ')' : '' ),
						'lead_id' => (int) $m['id'],
					);
				}
				$out = self::clarify(
					$ctx,
					sprintf( "I found a few possible matches for \"%s\". Which one did you mean?", $query )
				);
				$out['candidates'] = $cands;
				return $out;
			}

			// Every lead of that person: they may have one of each search.
			$person_rows = self::rows_for_same_person( $matches, $best );
			$lead_views  = array();
			foreach ( $person_rows as $row ) {
				$lead_views[] = self::shape_lead_view( $row, $ctx );
			}

			$pipeline_stage = self::derive_pipeline_stage( $person_rows, $ctx );

			if ( ! $ctx['is_kiosk'] && ! empty( $payload['enrich'] ) ) {
				$live = self::enrich_stage_via_core( $best );
				if ( $live !== '' ) {
					$pipeline_stage = $live;
				}
			}

			$resolved = array(
				'first_name' => $best['first_name'],
				'last_name'  => $best['last_name'],
				'city'       => $best['city'],
				'confidence' => round( (float) $best['confidence'], 2 ),
			);

			$name = trim( $best['first_name'] . ' ' . $best['last_name'] );
			$msg  = $ctx['is_kiosk']
				? sprintf( '%s: %d lead%s on file. (Contact details are hidden on the shared device.)',
					$name ?: 'This customer', count( $lead_views ), count( $lead_views ) === 1 ? '' : 's' )
				: sprintf( '%s: %d lead%s on file%s.',
					$name ?: 'This customer', count( $lead_views ), count( $lead_views ) === 1 ? '' : 's',
					$pipeline_stage ? ', current stage: ' . $pipeline_stage : '' );

			return array_merge( self::base( $ctx ), array(
				'success'        => true,
				'message'        => $msg,
				'resolved'       => $resolved,
				'leads'          => $lead_views,
				'pipeline_stage' => $pipeline_stage,
			) );

		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: a look-up for the chat failed: ' . $e->getMessage() );
			return self::hard_error( __( 'The leads could not be read. Try again.', 'zorderz' ) );
		}
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * LEADS BY FILTER
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Leads that match: city, territory, contact_status ('pending', 'contacted', 'skipped'), within_days, assigned_to (a
	 * salesperson's code), limit (25, at most 100). The same fields as lookup_for_zana(), with `count` and nobody `resolved`.
	 */
	public static function find_leads_for_zana( array $payload ): array {
		try {
			global $wpdb;
			$ctx = self::resolve_context( $payload );
			if ( self::is_closed_to( $ctx, $payload ) ) {
				return self::closed();
			}

			// The same leads the app's own counts are of: never one that was not picked, nor a candidate of a search that nobody
			// has filed yet.
			$where  = array( '1=1' . ZL_Lead_Groups::work_sql( 'l' ) );
			$args   = array();
			$t      = $wpdb->prefix . 'zl_leads';

			$city = self::clean_query( $payload['city'] ?? '' );
			if ( $city !== '' ) {
				$where[] = 'l.city LIKE %s';
				$args[]  = '%' . $wpdb->esc_like( $city ) . '%';
			}

			$territory = self::clean_query( $payload['territory'] ?? '' );
			if ( $territory !== '' ) {
				$where[] = 'l.territory = %s';
				$args[]  = $territory;
			}

			$cs = self::clean_query( $payload['contact_status'] ?? '' );
			if ( in_array( $cs, array( 'pending', 'contacted', 'skipped' ), true ) ) {
				$where[] = 'l.contact_status = %s';
				$args[]  = $cs;
			}

			$within = isset( $payload['within_days'] ) ? max( 0, (int) $payload['within_days'] ) : 0;
			if ( $within > 0 ) {
				$where[] = 'l.created_at >= %s';
				$args[]  = gmdate( 'Y-m-d H:i:s', time() - $within * 86400 );   // created_at is UTC
			}

			$assigned = self::clean_query( $payload['assigned_to'] ?? '' );
			if ( $assigned !== '' ) {
				$where[] = 'b.assigned_to = %s';
				$args[]  = strtoupper( $assigned );
			}

			$limit = isset( $payload['limit'] ) ? (int) $payload['limit'] : 25;
			$limit = max( 1, min( 100, $limit ) );

			$sql = "SELECT l.*, b.assigned_to AS batch_assigned_to
			        FROM {$t} l
			        LEFT JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id
			        WHERE " . implode( ' AND ', $where ) . "
			        ORDER BY l.created_at DESC
			        LIMIT %d";
			$args[] = $limit;

			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : array();

			if ( empty( $rows ) ) {
				return array_merge( self::base( $ctx ), array(
					'success' => true,
					'message' => 'No leads matched those filters.',
					'leads'   => array(),
					'count'   => 0,
				) );
			}

			$views = array();
			foreach ( $rows as $row ) {
				$views[] = self::shape_lead_view( $row, $ctx );
			}

			$msg = sprintf( '%d lead%s matched.', count( $views ), count( $views ) === 1 ? '' : 's' );
			if ( $ctx['is_kiosk'] ) {
				$msg .= ' (Contact details hidden on the shared device.)';
			} else {
				$msg .= "\n" . self::listed( $views );   // each with its number, by which "assign those" knows them again
			}

			return array_merge( self::base( $ctx ), array(
				'success' => true,
				'message' => $msg,
				'leads'   => $views,
				'count'   => count( $views ),
			) );

		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: a search for the chat failed: ' . $e->getMessage() );
			return self::hard_error( __( 'The leads could not be searched. Try again.', 'zorderz' ) );
		}
	}

	/** The most leads one answer lists, and the most one yes assigns. */
	const LIST_MAX   = 25;
	const ASSIGN_MAX = 100;

	/** Leads one a line, as the person may see them: "- Lead 12: Alex Morgan, Springfield (not yet contacted)". */
	private static function listed( array $views ): string {
		$say = array( 'pending' => __( 'not yet contacted', 'zorderz' ), 'contacted' => __( 'contacted', 'zorderz' ), 'skipped' => __( 'skipped', 'zorderz' ) );
		$out = array();
		foreach ( array_slice( $views, 0, self::LIST_MAX ) as $v ) {
			$who = trim( $v['first_name'] . ' ' . $v['last_name'] );
			/* translators: 1: a lead's number, 2: a customer's name */
			$out[] = '- ' . sprintf( __( 'Lead %1$d: %2$s', 'zorderz' ), $v['lead_id'], '' !== $who ? $who : __( 'no name', 'zorderz' ) ) . ( '' !== $v['city'] ? ', ' . $v['city'] : '' )
				. ( isset( $say[ $v['contact_status'] ] ) ? ' (' . $say[ $v['contact_status'] ] . ')' : '' );
		}
		if ( count( $views ) > self::LIST_MAX ) {
			/* translators: %d: how many more there are */
			$out[] = '- ' . sprintf( __( 'and %d more', 'zorderz' ), count( $views ) - self::LIST_MAX );
		}
		return implode( "\n", $out );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * WHOSE LEADS THEY ARE
	 * ═══════════════════════════════════════════════════════════════════════ */

	/** Every assigned lead by the salesperson who has it. The caller has checked that $viewer_id may see other people's. */
	public static function assigned_leads_grouped( int $viewer_id = 0 ): array {
		return ZL_Lead_Handoff::by_person( $viewer_id > 0 ? $viewer_id : (int) get_current_user_id() );
	}

	/**
	 * "Assign those leads to Sam": who and which leads, worked out and shown, nothing written. The same people may do it as in the
	 * app: administrators and operators, never the shared device or a Privacy View account.
	 *
	 * @param array $payload { assignee: words that name one person, leads: numbers of leads (as lead.find lists them) }
	 * @return array { ok, args (what is held for the yes: ids only), words, lines, message (why not, or the question back) }
	 */
	public static function preview_assign( array $payload ): array {
		$ctx = self::resolve_context( $payload );
		$no  = static function ( string $message ): array {
			return array( 'ok' => false, 'message' => $message );
		};
		if ( self::is_closed_to( $ctx, $payload ) ) {
			return $no( __( 'Not available in Privacy View.', 'zorderz' ) );
		}
		if ( $ctx['is_kiosk'] || ZL_Lead_Assignment::is_kiosk( $ctx['user_id'] ) ) {
			return $no( __( 'Leads cannot be assigned on the shared device.', 'zorderz' ) );
		}
		if ( ! ZL_Lead_Assignment::is_lead_admin( $ctx['user_id'] ) ) {
			return $no( __( 'Only administrators and operators can assign leads.', 'zorderz' ) );
		}
		$ids = array();
		foreach ( (array) ( $payload['leads'] ?? ( $payload['lead_ids'] ?? array() ) ) as $v ) {
			$n = is_scalar( $v ) ? (int) preg_replace( '/^\D+/', '', (string) $v ) : 0;
			if ( $n > 0 ) {
				$ids[ $n ] = $n;
			}
		}
		if ( ! $ids ) {
			return $no( __( 'Which leads? Ask for the leads first, then say who gets them.', 'zorderz' ) );
		}
		if ( count( $ids ) > self::ASSIGN_MAX ) {
			/* translators: %d: a number */
			return $no( sprintf( __( 'That is more than %d leads at once. Assign them in the Leads app.', 'zorderz' ), self::ASSIGN_MAX ) );
		}
		$to = trim( self::clean_query( $payload['assignee'] ?? '' ) );
		if ( '' === $to ) {
			return $no( __( 'Who should get these leads?', 'zorderz' ) );
		}
		$who = isset( $payload['assignee_id'] ) ? self::still_there( (int) $payload['assignee_id'] ) : ZL_Lead_Assignment::person_named( $to, $ctx['user_id'] );
		if ( ! $who['id'] ) {
			/* translators: 1: what was said, 2: people's names */
			return $no( sprintf( __( 'I cannot tell who "%1$s" is. One of these: %2$s.', 'zorderz' ), $to, implode( ', ', array_slice( $who['among'], 0, 12 ) ) ) );
		}
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.* FROM {$wpdb->prefix}zl_leads l WHERE l.id IN ({$in})" . ZL_Lead_Groups::work_sql( 'l' ) . ' ORDER BY l.id', ...array_values( $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in is one %d for each lead, work_sql() fixed text
		if ( ! $rows ) {
			return $no( __( 'None of those numbers is a lead here. Ask for the leads first, and I will offer it from there.', 'zorderz' ) );
		}
		$lines = array();
		foreach ( $rows as $r ) {
			$has     = (int) $r['assigned_user_id'];
			$name    = trim( $r['first_name'] . ' ' . $r['last_name'] );
			$lines[] = ( '' !== $name ? $name : __( 'no name', 'zorderz' ) ) . ( '' !== (string) $r['city'] ? ', ' . $r['city'] : '' )
				/* translators: %s: a person */
				. ( $has > 0 && $has !== $who['id'] ? ' (' . sprintf( __( 'now with %s', 'zorderz' ), ZL_Lead_Groups::name_of( $has ) ) . ')' : '' );
		}
		$n = count( $rows );
		return array(
			'ok'      => true,
			'args'    => array( 'leads' => array_map( 'intval', array_column( $rows, 'id' ) ), 'assignee' => $who['name'], 'assignee_id' => $who['id'] ),
			/* translators: 1: how many leads, 2: a person */
			'what'    => sprintf( _n( 'assign %1$d lead to %2$s', 'assign %1$d leads to %2$s', $n, 'zorderz' ), $n, $who['name'] ),
			'lines'   => $lines,
			'message' => '',
		);
	}

	/** Somebody a preview named, if leads can still be given to them. */
	private static function still_there( int $id ): array {
		foreach ( ZL_Lead_Assignment::people() as $u ) {
			if ( (int) $u->ID === $id ) {
				return array( 'id' => $id, 'name' => (string) $u->display_name, 'among' => array() );
			}
		}
		return array( 'id' => 0, 'name' => '', 'among' => array_map( static function ( $u ) {
			return (string) $u->display_name;
		}, ZL_Lead_Assignment::people() ) );
	}

	/** The person said yes: everything is checked again, then the leads are assigned as the app's own Assign does it. */
	public static function assign_leads_from_zana( array $payload ): array {
		$ctx = self::resolve_context( $payload );
		if ( self::is_closed_to( $ctx, $payload ) ) {
			return self::closed();
		}
		$p = self::preview_assign( $payload );
		if ( empty( $p['ok'] ) ) {
			return array_merge( self::base( $ctx ), array( 'error' => 'refused', 'message' => $p['message'] ) );
		}
		if ( empty( $payload['confirmed'] ) ) {
			return array_merge( self::base( $ctx ), array( 'requires_confirm' => true, 'message' => $p['what'] ) );
		}
		$r = ZL_Lead_Assignment::give( $p['args']['leads'], $p['args']['assignee_id'], $ctx['user_id'] );
		if ( empty( $r['success'] ) ) {
			return array_merge( self::base( $ctx ), array( 'error' => 'refused', 'message' => __( 'The leads could not be assigned. Try again.', 'zorderz' ) ) );
		}
		$n = (int) $r['assigned'];
		return array_merge( self::base( $ctx ), array(
			'success' => true,
			'count'   => $n,
			/* translators: 1: how many leads, 2: a person */
			'message' => sprintf( _n( '%1$d lead is with %2$s now.', '%1$d leads are with %2$s now.', $n, 'zorderz' ), $n, $p['args']['assignee'] ),
		) );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * A NEW LEAD
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * A new lead in the CRM without an estimate: checked and shown, nothing written. An open lead the CRM has for this customer
	 * already is the first thing on the card (`known` in args is what was shown), so that nobody makes a second one unawares.
	 *
	 * @param array $payload { customer: { name or first_name and last_name, organization, email, phone, street, city, state, zip },
	 *                       items: [ { description, sub_description, quantity, unit_price, dimensions, notes } ], notes, salesperson,
	 *                       estimate_number: an estimate it belongs to }
	 * @return array { ok, args, words, lines, message }
	 */
	public static function preview_create( array $payload ): array {
		$ctx = self::resolve_context( $payload );
		$no  = static function ( string $message ): array {
			return array( 'ok' => false, 'message' => $message );
		};
		if ( self::is_closed_to( $ctx, $payload ) ) {
			return $no( __( 'Not available in Privacy View.', 'zorderz' ) );
		}
		if ( $ctx['is_kiosk'] || ZL_Lead_Assignment::is_kiosk( $ctx['user_id'] ) ) {
			return $no( __( 'A lead cannot be added on the shared device.', 'zorderz' ) );
		}
		if ( ! class_exists( 'ZEST_Crm_Lead' ) || ! ZEST_Crm_Lead::ready() ) {
			return $no( __( 'No CRM is connected, so there is nowhere to add a lead. An administrator connects one under Zorderz → Credentials.', 'zorderz' ) );
		}
		$text = static function ( $v, int $max = 200 ): string {
			return is_scalar( $v ) ? mb_substr( trim( (string) preg_replace( '/[ \t]+/', ' ', wp_strip_all_tags( (string) $v ) ) ), 0, $max ) : '';
		};
		$in   = is_array( $payload['customer'] ?? null ) ? $payload['customer'] : array( 'name' => $payload['customer'] ?? '' );
		$cust = array();
		foreach ( array( 'first_name', 'last_name', 'organization', 'email', 'phone', 'street', 'city', 'state', 'zip' ) as $k ) {
			$cust[ $k ] = $text( $in[ $k ] ?? '' );
		}
		if ( '' === $cust['first_name'] . $cust['last_name'] ) {
			$parts              = (array) preg_split( '/\s+/u', $text( $in['name'] ?? '' ), 2 );
			$cust['first_name'] = (string) ( $parts[0] ?? '' );
			$cust['last_name']  = (string) ( $parts[1] ?? '' );
		}
		$cust['email'] = is_email( $cust['email'] ) ? $cust['email'] : '';
		$name          = trim( $cust['first_name'] . ' ' . $cust['last_name'] );
		$name          = '' !== $name ? $name : $cust['organization'];
		if ( '' === $name ) {
			return $no( __( 'Whose lead is it? A lead needs at least a name.', 'zorderz' ) );
		}
		if ( '' === trim( $cust['first_name'] . $cust['last_name'] ) ) {
			$cust['first_name'] = $name;
		}
		$number = ltrim( $text( $payload['estimate_number'] ?? '', 40 ), '#' );
		$why    = self::no_lead_for( $number );
		if ( '' !== $why ) {
			return $no( $why );
		}
		$items = array();
		$said  = array_slice( (array) ( $payload['items'] ?? array() ), 0, 60 );
		if ( class_exists( 'ZEST_Chat_Lines' ) ) {   // "2 1/2", "$1,250.00": read once, or asked about, as on an estimate
			$read = ZEST_Chat_Lines::read( $said, null, false );
			if ( '' !== $read['ask'] ) {
				return $no( $read['ask'] );
			}
			$said = $read['items'];
		}
		foreach ( $said as $it ) {
			$it   = is_array( $it ) ? $it : array( 'description' => $it );
			$desc = $text( $it['description'] ?? '' );
			if ( '' === $desc ) {
				continue;
			}
			$items[] = array(
				'description'     => $desc,
				'sub_description' => $text( $it['sub_description'] ?? '', 500 ),
				'quantity'        => is_numeric( $it['quantity'] ?? null ) ? 0 + $it['quantity'] : 1,
				'unit_price'      => is_numeric( $it['unit_price'] ?? null ) ? round( (float) $it['unit_price'], 2 ) : 0.0,
				'size'            => $text( $it['dimensions'] ?? ( $it['size'] ?? '' ) ),
				'note'            => $text( $it['notes'] ?? '', 500 ),
			);
		}
		$there = ZEST_Crm_Lead::open_for( $cust['email'], $name );
		$lines = null === $there ? array( __( 'The CRM did not say whether this customer has a lead there already.', 'zorderz' ) ) : self::already( $there );
		$lines = array_merge( $lines, array_filter( array( implode( ', ', array_filter( array( $cust['organization'] !== $name ? $cust['organization'] : '', $cust['email'], $cust['phone'], trim( $cust['street'] . ', ' . $cust['city'], ', ' ), trim( $cust['state'] . ' ' . $cust['zip'] ) ), 'strlen' ) ) ), 'strlen' ) );
		foreach ( $items as $it ) {
			$lines[] = $it['quantity'] . ' x ' . implode( ', ', array_filter( array( $it['description'], $it['sub_description'], $it['size'], $it['note'] ), 'strlen' ) )
				/* translators: %s: the price of one */
				. ( 0.0 !== $it['unit_price'] ? ' ' . sprintf( __( 'at %s', 'zorderz' ), class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( $it['unit_price'], 2 ) : number_format( $it['unit_price'], 2 ) ) : '' );
		}
		$notes = $text( $payload['notes'] ?? '', 1500 );
		if ( '' !== $notes ) {
			$lines[] = $notes;
		}
		$seller = $text( $payload['salesperson'] ?? '' );
		if ( '' !== $seller ) {
			/* translators: %s: a person */
			$lines[] = sprintf( __( 'Salesperson: %s', 'zorderz' ), $seller );
		}
		if ( '' !== $number ) {
			/* translators: %s: an estimate's number */
			$lines[] = sprintf( __( 'For estimate #%s', 'zorderz' ), $number );
		}
		return array(
			'ok'      => true,
			'args'    => array( 'customer' => $cust, 'items' => $items, 'notes' => $notes, 'salesperson' => $seller, 'estimate_number' => $number, 'known' => null === $there ? null : array_map( 'strval', array_keys( $there ) ) ),
			/* translators: %s: a customer's name */
			'what'    => sprintf( __( 'add a lead for %s to the CRM, without an estimate', 'zorderz' ), $name ),
			'lines'   => array_values( $lines ),
			'message' => '',
		);
	}

	/** The most open leads the card names. */
	const KNOWN_MAX = 3;

	/** Open leads the CRM has already, in words for the card, the newest first. */
	private static function already( array $there ): array {
		$out = array();
		foreach ( array_slice( $there, 0, self::KNOWN_MAX, true ) as $id => $l ) {
			$day = $l['made'] > 0 ? (string) wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : (string) get_option( 'date_format', 'Y-m-d' ), $l['made'] ) : '';
			/* translators: %s: a lead's number in the CRM */
			$is = sprintf( __( 'number %s', 'zorderz' ), $id ) . ( '' !== $day ? ', ' . $day : '' );
			$out[] = 'email' === $l['how']
				/* translators: 1: what a lead is called, 2: its number and day */
				? sprintf( __( 'There already for this customer: "%1$s" (%2$s). Confirm adds another one.', 'zorderz' ), $l['words'], $is )
				/* translators: 1: what a lead is called, 2: its number and day */
				: sprintf( __( 'There already under this name: "%1$s" (%2$s). Confirm adds another one.', 'zorderz' ), $l['words'], $is );
		}
		$more = count( $there ) - self::KNOWN_MAX;
		if ( $more > 0 ) {
			/* translators: %d: how many more there are */
			$out[] = sprintf( __( 'and %d more', 'zorderz' ), $more );
		}
		return $out;
	}

	/** Why the estimate of this number gets no new lead: it is a test, or it has its lead or soon will. '' when nothing speaks against one. */
	private static function no_lead_for( string $number ): string {
		global $wpdb;
		if ( '' === $number || ! class_exists( 'ZEST_DB' ) || ! class_exists( 'ZEST_Access' ) ) {
			return '';
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE billing_doc_num = %s LIMIT 5', $number ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
			if ( ZEST_Access::is_pv_test( $row ) ) {
				return __( 'That number is a test estimate\'s, so it gets no lead.', 'zorderz' );
			}
			$lead = trim( (string) ( $row['crm_lead_id'] ?? '' ) );
			if ( '' !== $lead && '0' !== $lead ) {
				/* translators: 1: an estimate's number, 2: a lead's number in the CRM */
				return sprintf( __( 'Estimate #%1$s has its lead in the CRM already (number %2$s).', 'zorderz' ), $number, $lead );
			}
			if ( class_exists( 'ZEST_Desk_Lead' ) && ZEST_Desk_Lead::on_its_way( (int) ( $row['id'] ?? 0 ) ) ) {
				/* translators: %s: an estimate's number */
				return sprintf( __( 'Estimate #%s gets its lead in the CRM by itself, in a few minutes.', 'zorderz' ), $number );
			}
		}
		return '';
	}

	/** The person said yes: the contact is found or made, then one lead on it, with a note that says what was written. */
	public static function create_lead_from_zana( array $payload ): array {
		$ctx = self::resolve_context( $payload );
		if ( self::is_closed_to( $ctx, $payload ) ) {
			return self::closed();
		}
		$p = self::preview_create( $payload );
		if ( empty( $p['ok'] ) ) {
			return array_merge( self::base( $ctx ), array( 'error' => 'refused', 'message' => $p['message'] ) );
		}
		if ( empty( $payload['confirmed'] ) ) {
			return array_merge( self::base( $ctx ), array( 'requires_confirm' => true, 'message' => $p['what'] ) );
		}
		$a = $p['args'];
		if ( null === $a['known'] ) {
			return array_merge( self::base( $ctx ), array( 'error' => 'crm', 'message' => __( 'The CRM did not answer. Nothing was added. Try again in a minute.', 'zorderz' ) ) );
		}
		if ( array_diff( $a['known'], is_array( $payload['known'] ?? null ) ? array_map( 'strval', $payload['known'] ) : array() ) ) {
			// one that was not on the card: made since, or by a request whose answer was lost
			return array_merge( self::base( $ctx ), array( 'error' => 'refused', 'message' => __( 'The CRM has a lead for this customer now that you were not shown, so nothing was added. Ask again, and I will show it.', 'zorderz' ) ) );
		}
		$value = 0.0;
		foreach ( $a['items'] as $it ) {
			$value += (float) $it['quantity'] * (float) $it['unit_price'];
		}
		$contact = ZEST_Crm_Lead::contact( $a['customer'] );
		$made    = '' !== $contact ? ZEST_Crm_Lead::make( array(
			'contact'     => $contact,
			'number'      => $a['estimate_number'],
			'customer'    => $a['customer'],
			'items'       => $a['items'],
			'value'       => $value,
			'salesperson' => '' !== $a['salesperson'] ? $a['salesperson'] : ZL_Lead_Groups::name_of( $ctx['user_id'] ),
			'line'        => '(Lead added from the chat by ' . ZL_Lead_Groups::name_of( $ctx['user_id'] ) . ', without an estimate.)',
		) ) : array( 'state' => 'none', 'lead_id' => '' );
		if ( 'made' !== $made['state'] ) {
			return array_merge( self::base( $ctx ), array(
				'error'   => 'crm',
				'message' => 'unclear' === $made['state']
					? __( 'The CRM did not answer clearly, so the lead may be there already. Look in the CRM before you ask again.', 'zorderz' )
					: __( 'The CRM did not take the lead. Nothing was added. Try again in a minute.', 'zorderz' ),
			) );
		}
		if ( '' !== $a['notes'] ) {
			ZEST_Crm_Lead::note( $made['lead_id'], $a['notes'] );   // a note of its own: in the lead's first one every row is a thing to make
		}
		if ( class_exists( '\Zorderz\ZDZ_Admin_Dashboard' ) && method_exists( '\Zorderz\ZDZ_Admin_Dashboard', 'log_action' ) ) {
			\Zorderz\ZDZ_Admin_Dashboard::log_action( $ctx['user_id'], 'lead_created', sprintf( 'Added CRM lead %s from the chat', $made['lead_id'] ), 'leads', array( 'crm_lead_id' => $made['lead_id'] ) );
		}
		return array_merge( self::base( $ctx ), array(
			'success'     => true,
			'crm_lead_id' => $made['lead_id'],
			/* translators: 1: a customer's name, 2: a lead's number in the CRM */
			'message'     => sprintf( __( 'The lead for %1$s is in the CRM (number %2$s). There is no estimate yet.', 'zorderz' ), trim( $a['customer']['first_name'] . ' ' . $a['customer']['last_name'] ), $made['lead_id'] ),
		) );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * WHO ASKS
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Who asks and what they may see. The signed-in person decides, never the payload: its hints can only make the answer
	 * shorter. The short answer is for the platform's shared device (ZDZ_User_Roles::is_shared_device(): the capability,
	 * whichever role carries it, or the role), and for a device in Demo Mode.
	 *
	 * @param array $payload
	 * @return array { user_id:int, is_kiosk:bool, can_view_contact:bool, can_view_pricing:bool }
	 */
	private static function resolve_context( array $payload ): array {
		// Only with nobody signed in (the chat's background run) does the caller say who it is for.
		$session_uid = (int) get_current_user_id();
		$user_id     = $session_uid > 0 ? $session_uid : (int) ( $payload['user_id'] ?? 0 );

		$is_kiosk_hint = ! empty( $payload['is_kiosk'] )
			|| ( isset( $payload['tier'] ) && strtolower( (string) $payload['tier'] ) === 'kiosk' );

		$is_kiosk = $is_kiosk_hint;
		$user     = $user_id ? get_userdata( $user_id ) : null;

		if ( $user && in_array( 'zdz_general', (array) $user->roles, true ) ) {
			$is_kiosk = true;
		}
		if ( $user_id > 0 && class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $user_id ) ) {
			$is_kiosk = true;
		}
		if ( $session_uid > 0 && class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active() ) {
			$is_kiosk = true;
		}

		$can_view_contact = false;
		$can_view_pricing = false;
		if ( ! $is_kiosk && class_exists( 'ZL_Permissions' ) ) {
			$can_view_contact = ZL_Permissions::user_can( 'view_contact_info', $user_id );
			$can_view_pricing = ZL_Permissions::user_can( 'view_pricing', $user_id );
		}

		return array(
			'user_id'          => $user_id,
			'is_kiosk'         => (bool) $is_kiosk,
			'can_view_contact' => (bool) $can_view_contact,
			'can_view_pricing' => (bool) $can_view_pricing,
		);
	}

	/**
	 * Is a Privacy View account asking? The chat's leads are the business's own, so it gets none of them here, whatever Leads
	 * itself is open to: by who is signed in, or with nobody signed in (the chat's background run) by whom the call is for.
	 */
	private static function is_closed_to( array $ctx, array $payload ): bool {
		foreach ( array( $ctx['user_id'] ?? 0, $payload['requesting_user_id'] ?? 0, $payload['user_id'] ?? 0 ) as $u ) {
			if ( is_scalar( $u ) && ZL_Lead_Groups::pv_on( (int) $u ) ) {
				return true;
			}
		}
		return false;
	}

	private static function closed(): array {
		return array_merge( self::hard_error( 'privacy_view' ), array( 'denied' => true, 'kiosk' => false, 'message' => __( 'Not available in Privacy View.', 'zorderz' ) ) );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * WHO IS MEANT
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Leads whose first or last name has a word of this one, the surest first (`confidence`, 0 to 1), then the newest.
	 *
	 * @param string $query
	 * @return array<int,array>
	 */
	private static function match_leads_by_name( string $query ): array {
		global $wpdb;
		$t = $wpdb->prefix . 'zl_leads';

		$q      = trim( $query );
		$tokens = preg_split( '/\s+/', $q );
		$like   = '%' . $wpdb->esc_like( $q ) . '%';

		$clauses = array();
		$args    = array();
		foreach ( $tokens as $tok ) {
			$tok = trim( $tok );
			if ( $tok === '' ) {
				continue;
			}
			$tl        = '%' . $wpdb->esc_like( $tok ) . '%';
			$clauses[] = '(l.first_name LIKE %s OR l.last_name LIKE %s)';
			$args[]    = $tl;
			$args[]    = $tl;
		}
		if ( empty( $clauses ) ) {
			return array();
		}

		$sql  = "SELECT l.*, b.assigned_to AS batch_assigned_to
		         FROM {$t} l
		         LEFT JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id
		         WHERE ( " . implode( ' OR ', $clauses ) . " ) AND l.contact_status <> 'dropped' AND COALESCE( b.pv_test, 0 ) = 0
		         ORDER BY l.created_at DESC
		         LIMIT 50";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		$ql = strtolower( $q );
		foreach ( $rows as &$r ) {
			$full = strtolower( trim( $r['first_name'] . ' ' . $r['last_name'] ) );
			$last = strtolower( trim( $r['last_name'] ) );
			$first= strtolower( trim( $r['first_name'] ) );

			$score = 0.30; // a token matched at all
			if ( $full === $ql ) {
				$score = 1.00;                       // exact full name
			} elseif ( $last === $ql || $first === $ql ) {
				$score = 0.80;                       // exact single-name match
			} elseif ( $last !== '' && strpos( $ql, $last ) !== false ) {
				$score = 0.65;                       // query contains the last name
			} elseif ( $first !== '' && strpos( $ql, $first ) !== false ) {
				$score = 0.55;                       // query contains the first name
			} elseif ( strpos( $full, $ql ) !== false ) {
				$score = 0.50;                       // substring of the full name
			}
			$r['confidence'] = $score;
		}
		unset( $r );

		usort( $rows, function ( $a, $b ) {
			if ( $a['confidence'] === $b['confidence'] ) {
				return strcmp( $b['created_at'], $a['created_at'] );
			}
			return ( $a['confidence'] < $b['confidence'] ) ? 1 : -1;
		} );

		return $rows;
	}

	/**
	 * Every row of the person meant: the same customer of the billing system, or the same name and town.
	 *
	 * @param array $all  what match_leads_by_name() found
	 * @param array $best the one that is meant
	 * @return array<int,array>
	 */
	private static function rows_for_same_person( array $all, array $best ): array {
		$out = array();
		$fb  = (string) ( $best['freshbooks_client_id'] ?? '' );
		$key = strtolower( trim( $best['first_name'] . '|' . $best['last_name'] . '|' . $best['city'] ) );

		foreach ( $all as $r ) {
			$same = false;
			if ( $fb !== '' && (string) ( $r['freshbooks_client_id'] ?? '' ) === $fb ) {
				$same = true;
			} elseif ( strtolower( trim( $r['first_name'] . '|' . $r['last_name'] . '|' . $r['city'] ) ) === $key ) {
				$same = true;
			}
			if ( $same ) {
				$out[] = $r;
			}
		}
		return $out ?: array( $best );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * WHAT IS SHOWN
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * One lead as the person may see it. What they may not see is left out, so nothing after this can show it.
	 *
	 * @param array $row
	 * @param array $ctx resolve_context()'s
	 * @return array
	 */
	private static function shape_lead_view( array $row, array $ctx ): array {
		$show_contact = ! $ctx['is_kiosk'] && $ctx['can_view_contact'];
		$show_money   = ! $ctx['is_kiosk'] && $ctx['can_view_pricing'];

		$view = array(
			'lead_id'         => (int) $row['id'],
			'first_name'      => (string) $row['first_name'],
			'last_name'       => (string) $row['last_name'],
			'city'            => (string) $row['city'],
			'territory'       => (string) $row['territory'],
			'contact_status'  => (string) $row['contact_status'],
			'nutshell_status' => (string) ( $row['nutshell_status'] ?? '' ),
			'nutshell_lead_id'=> (string) ( $row['nutshell_lead_id'] ?? '' ),
			'kiosk'           => $ctx['is_kiosk'],
		);

		// What they bought says which job it is, so the shared device keeps it, without amounts and addresses.
		$summary = (string) ( $row['purchase_summary'] ?? '' );
		if ( $summary !== '' ) {
			if ( ! $show_money ) {
				$summary = self::scrub_money( $summary );
			}
			if ( $ctx['is_kiosk'] ) {
				$summary = self::scrub_address_lines( $summary );
			}
			$view['work_summary'] = $summary;
		}

		if ( $show_contact ) {
			$view['email'] = (string) ( $row['email'] ?? '' );
			$view['phone'] = (string) ( $row['phone'] ?? '' );
		}

		if ( $show_money ) {
			// (the score is worked out from what they spent)
			$view['score'] = (float) $row['score'];
		}

		return $view;
	}

	/** Where they stand: the CRM's status as last read, else what was done with the lead here. */
	private static function derive_pipeline_stage( array $rows, array $ctx ): string {
		foreach ( $rows as $r ) {
			if ( ! empty( $r['nutshell_status'] ) ) {
				return (string) $r['nutshell_status'];
			}
		}
		$cs = strtolower( (string) ( $rows[0]['contact_status'] ?? '' ) );
		switch ( $cs ) {
			case 'contacted': return 'Contacted';
			case 'skipped':   return 'Skipped';
			case 'pending':   return 'Not yet contacted';
			default:          return '';
		}
	}

	/** The lead's stage as the CRM has it now; '' when it cannot be read, and the one that is known stays. */
	private static function enrich_stage_via_core( array $best ): string {
		try {
			$ns_id = (int) ( $best['nutshell_lead_id'] ?? 0 );
			if ( $ns_id <= 0 || ! class_exists( 'ZDZ_Core_Nutshell' ) ) {
				return '';
			}
			$core = new ZDZ_Core_Nutshell();
			if ( ! $core->is_configured() ) {
				return '';
			}
			$lead = $core->get_lead( $ns_id, 'REV_NEWEST' );
			if ( is_array( $lead ) ) {
				// (the CRM names the stage in one of these)
				$stage = $lead['stagesetStageId']['name']
					?? $lead['status']
					?? $lead['stage']['name']
					?? '';
				if ( is_string( $stage ) && $stage !== '' ) {
					return $stage;
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: the stage of a lead could not be read from the CRM: ' . $e->getMessage() );
		}
		return '';
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * SMALL HELPERS
	 * ═══════════════════════════════════════════════════════════════════════ */

	/** The text without its amounts. */
	private static function scrub_money( string $text ): string {
		if ( class_exists( 'ZL_Permissions' ) ) {
			return ZL_Permissions::scrub_pricing( $text );
		}
		return preg_replace( '/\$[\d,]+(?:\.\d{1,2})?/', '[hidden]', $text );
	}

	/** The text without a part that is an address: one marked "Location:", or a house number and a street. */
	private static function scrub_address_lines( string $text ): string {
		$parts = preg_split( '/[\n;]+/', $text );
		$kept  = array();
		foreach ( $parts as $p ) {
			$p = trim( $p );
			if ( $p === '' ) {
				continue;
			}
			if ( preg_match( '/^location\s*:/i', $p ) ) {
				continue;
			}
			if ( preg_match( '/\b\d{2,6}\s+\w+(\s+\w+){0,3}\s+(st|street|ave|avenue|rd|road|way|dr|drive|ln|lane|ct|court|blvd|pl|place|cir|circle)\b/i', $p ) ) {
				continue;
			}
			$kept[] = $p;
		}
		return implode( '; ', $kept );
	}

	/** A text from outside: no tags, one space between words. */
	private static function clean_query( $raw ): string {
		$s = is_string( $raw ) ? $raw : '';
		$s = trim( wp_strip_all_tags( $s ) );
		return preg_replace( '/\s+/', ' ', $s );
	}

	/** The fields every answer has. */
	private static function base( array $ctx ): array {
		return array(
			'success'       => false,
			'error'         => '',
			'source'        => self::SOURCE,
			'kiosk'         => (bool) $ctx['is_kiosk'],
			'needs_clarify' => false,
			'message'       => '',
			'resolved'      => null,
			'leads'         => array(),
			'pipeline_stage'=> '',
			'candidates'    => array(),
		);
	}

	/** An answer that is a question back. */
	private static function clarify( array $ctx, string $message ): array {
		return array_merge( self::base( $ctx ), array(
			'success'       => true,   // nothing failed: one more word is needed
			'needs_clarify' => true,
			'message'       => $message,
		) );
	}

	/** Something failed. */
	private static function hard_error( string $message ): array {
		return array(
			'success'       => false,
			'error'         => $message,
			'source'        => self::SOURCE,
			'kiosk'         => true,   // when in doubt, the short answer
			'needs_clarify' => false,
			'message'       => $message,
			'resolved'      => null,
			'leads'         => array(),
			'pipeline_stage'=> '',
			'candidates'    => array(),
		);
	}
}
