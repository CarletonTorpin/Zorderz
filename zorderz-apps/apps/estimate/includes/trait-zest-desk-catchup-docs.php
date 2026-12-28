<?php
/**
 * ZEST_Desk_Catchup_Docs - one desk document on its way to the billing system: its claim, what this site remembers of an
 * earlier try, its customer, the estimate an invoice comes from, the create, and recording it done.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Docs {

	/* ─────────────────────────── what waits, unclaimed ─────────────────────────── */

	/** On the line without a salesperson (never one that stands for a document the billing system already has). */
	private static function no_salesperson_yet( array $item ): bool {
		$row  = is_array( $item['doc'] ?? null ) ? $item['doc'] : array();
		$body = self::unseal( $item['body'] ?? '' );
		$num  = (string) ( $row['number'] ?? '' );
		return is_array( $body ) && self::is_desk( (string) ( $row['kind'] ?? '' ), $num ) && ! self::is_linked( $num, $body ) && ! self::nobodys( $body ) && null === self::salesperson( $body, $row );
	}

	/**
	 * On the line, never tried, with nothing to find its customer by: no email, none picked, none found by an earlier try,
	 * and no estimate to take one from. It is left where it is, so its email can still be typed on the desk.
	 */
	private static function no_email_yet( array $item ): bool {
		$row = is_array( $item['doc'] ?? null ) ? $item['doc'] : array();
		if ( ! array_key_exists( 'fb_checked', $row ) || 0 !== (int) $row['fb_checked'] ) {
			return false;
		}
		$num  = (string) ( $row['number'] ?? '' );
		$body = self::unseal( $item['body'] ?? '' );
		if ( ! is_array( $body ) || ! self::is_desk( (string) ( $row['kind'] ?? '' ), $num ) || self::is_linked( $num, $body ) || self::of_estimates( $body ) ) {
			return false;
		}
		if ( '' !== trim( (string) ( $row['from_doc'] ?? '' ) ) || '' !== self::from_bill( $row, $body ) ) {
			return false;
		}
		if ( '' !== self::picked( $body ) || '' !== self::client_hint( (string) ( $row['fb_note'] ?? '' ), (int) ( $row['version'] ?? 0 ) ) ) {
			return false;
		}
		return '' === self::customer( (array) ( $body['customer'] ?? array() ) )['email'];
	}

	/* ─────────────────────────── one document ─────────────────────────── */

	/**
	 * One document: claimed, checked, made, recorded. { to done | back | check | skipped, stop (why the run ends, ''), ... }.
	 * "skipped": not claimed, or another claim has it now, or the store did not take the answer (it then shows as "sending",
	 * and goes to "Check by hand" by itself).
	 */
	private static function one_doc( ZEST_Desk_Billing $billing, array $item ): array {
		$row  = is_array( $item['doc'] ?? null ) ? $item['doc'] : array();
		$id   = (string) ( $row['id'] ?? '' );
		$kind = (string) ( $row['kind'] ?? '' );
		$num  = (string) ( $row['number'] ?? '' );
		if ( '' === $id ) {
			return array( 'to' => 'skipped', 'stop' => '' );
		}
		self::$patient = false;
		$c             = self::gate( 'fb.claim', array( 'kind' => 'doc', 'id' => $id ) );
		if ( empty( $c['ok'] ) ) {
			return array( 'to' => 'skipped', 'stop' => 'store_unreachable' );
		}
		if ( empty( $c['result']['claimed'] ) ) {
			return array( 'to' => 'skipped', 'stop' => '' );
		}
		$tries   = (int) ( $c['result']['tries'] ?? 0 );
		$version = (int) ( $c['result']['version'] ?? 0 );
		$hint    = self::client_hint( (string) ( $row['fb_note'] ?? '' ), $version );
		$unc     = self::uncounted( $id );
		$counted = $tries - $unc;   // the tries that may have sent something, this one included
		$num     = '' !== $num ? $num : '(no number)';
		if ( ! self::is_desk( $kind, $num ) ) {
			return self::move( 'check', 'doc', $id, $num, $tries, 'not_a_desk_document: ' . __( 'nothing was sent.', 'zorderz' ), '' );
		}
		// What the claim answered, never what the line showed: it is closed to edits from the claim on.
		$body = self::unseal( $c['result']['body'] ?? '' );
		if ( ! is_array( $body ) ) {
			return self::back( 'doc', $id, $num, $tries, 'cannot_unlock', __( 'the app could not unlock this document; nothing was sent.', 'zorderz' ), 'unseal_failed', $counted );
		}
		if ( self::is_linked( $num, $body ) ) {
			return self::linked_done( $id, $num, $tries, $kind, $body );
		}
		self::$patient = self::of_estimates( $body );
		if ( self::$patient ) {
			$r = self::there_already( $id, $num, $tries, $body );
			if ( null !== $r ) {
				return $r;
			}
			if ( self::is_change( $body ) ) {
				return self::one_change( $billing, $id, $num, $tries, $counted, $row, $body );
			}
			$body['est']['told'] = '' !== (string) ( $row['emailed_at'] ?? '' );   // its customer has read the desk's number
		}
		self::fresh_option( self::OVERRIDE );
		$sp       = self::salesperson( $body, $row );
		$customer = self::customer( (array) ( $body['customer'] ?? array() ) );
		$out      = self::outgoing( $body, $sp, $num, $customer, $kind );
		$ctx      = array( 'sp' => $sp, 'customer' => $customer, 'out' => $out, 'body' => $body, 'link' => '', 'reference' => trim( (string) ( $body['reference'] ?? '' ) ) );
		$looked   = ! array_key_exists( 'fb_checked', $row ) || 0 !== (int) $row['fb_checked'];   // it was in "Check by hand": a person sent it again
		$kept     = self::record_of( $id );
		$again    = $counted > 1 || null !== $kept || ! empty( $body['est']['sent'] );   // sent: Estimates asked the billing system for it already
		$nobodys  = self::nobodys( $body );

		if ( 'unreadable' === ( $kept['state'] ?? '' ) ) {
			self::set_uncounted( $id, $unc + 1 );
			return self::move( 'back', 'doc', $id, $num, $tries, 'no_record: ' . self::words( 'NO_RECORD' ) . self::client_tail( $hint, $version ), 'no_record' );
		}
		if ( null === $sp && ! $nobodys && self::people_unreadable() ) {
			return self::no_people_back( $id, $num, $tries, $unc );
		}
		// Nothing can have been sent before a salesperson was chosen, unless a person looked at it in "Check by hand".
		if ( null === $sp && ! $nobodys && ! ( $again && $looked ) ) {
			return self::no_sp_check( $id, $num, $tries, $unc );
		}
		if ( null !== $kept ) {
			$r = self::sent_before( $billing, $kept, $id, $num, $kind, $tries, $counted, $looked, $row, $ctx, self::client_tail( $hint, $version ) );
			if ( null !== $r ) {
				return $r;
			}
		}
		if ( $again ) {
			$r = self::look_first( $billing, $id, $num, $kind, $tries, $counted, $row, $ctx, self::client_tail( $hint, $version ) );
			if ( null !== $r ) {
				return $r;
			}
		}
		if ( null === $sp && ! $nobodys ) {
			return self::no_sp_check( $id, $num, $tries, $unc );
		}
		if ( ! empty( $out['mixed'] ) ) {
			self::set_uncounted( $id, $unc + 1 );
			return self::move( 'check', 'doc', $id, $num, $tries, self::mixed_words( $out, $sp ), '' );
		}

		$src = 'invoice' === $kind ? self::source( $row, $body, $customer ) : self::no_source();
		$r   = self::source_waits( $src, $id, $num, $tries, $unc, $counted );
		if ( null !== $r ) {
			return $r;
		}

		$client = self::client( $billing, $body, $customer, $hint, $src, $num );
		if ( 'ok' !== $client['state'] ) {
			if ( 'billing_refusing' === $client['code'] ) {
				self::set_uncounted( $id, $unc + 1 );
				return self::move( 'back', 'doc', $id, $num, $tries, $client['code'] . ': ' . $client['note'], $client['stop'] );
			}
			return 'back' === $client['state']
				? self::back( 'doc', $id, $num, $tries, $client['code'], $client['note'], $client['stop'], $counted )
				: self::move( 'check', 'doc', $id, $num, $tries, $client['code'] . ': ' . $client['note'], $client['stop'] );
		}
		$ctx['client'] = $client['id'];
		// The link to its estimate goes only when both belong to the very same customer there.
		$ctx['link']   = '' !== $src['link'] && $src['link_client'] === $client['id'] ? $src['link'] : '';
		return self::make( $billing, $id, $num, $kind, $tries, $row, $ctx, $src, self::client_tail( $client['id'], $version ) );
	}

	/** The create itself: noted here first, sent once, and what its answer means. */
	private static function make( ZEST_Desk_Billing $billing, string $id, string $num, string $kind, int $tries, array $row, array $ctx, array $src, string $tail ): array {
		if ( ! self::write_ok() ) {
			return self::back( 'doc', $id, $num, $tries, 'out_of_time', self::words( 'OUT_OF_TIME' ) . $tail, 'budget' );
		}
		$body = $ctx['body'];
		if ( class_exists( 'ZEST_Tax' ) && ZEST_Tax::has_inside( (array) ( $body['lines'] ?? array() ) ) ) {
			/* translators: %s: a temporary number */
			return self::move( 'check', 'doc', $id, $num, $tries, 'tax_inside: ' . sprintf( __( 'the prices of %s have the tax inside, and the billing system adds the tax itself; nothing was sent. Enter it by hand there.', 'zorderz' ), $num ) . $tail, '' );
		}
		try {
			$doc = array(
				'client_id'   => $ctx['client'],
				'lines'       => array_map( static function ( $l ) {
					return array( 'name' => self::cut_codes( $l['name'] ), 'description' => self::cut_codes( $l['description'] ) ) + $l;
				}, $ctx['out']['lines'] ),
				'notes'       => self::cut_codes( $ctx['out']['notes'] ),
				'terms'       => self::cut_codes( (string) ( $body['terms'] ?? '' ) ),
				'po'          => $num,
				'date'        => self::create_date( $body ),
				'estimate_id' => $ctx['link'],
				'due_days'    => self::due_days( $kind, $body ),
			);
		} catch ( \Throwable $e ) {
			self::log( 'the text of ' . $num . ' could not be checked for gate codes (' . get_class( $e ) . ').' );
			return self::back( 'doc', $id, $num, $tries, 'codes_unchecked', __( 'its text could not be checked for gate codes; nothing was sent.', 'zorderz' ) . $tail, 'error' );
		}
		if ( ! self::record_sending( $id, $kind, $num ) ) {
			return self::back( 'doc', $id, $num, $tries, 'no_record', self::words( 'NO_RECORD' ) . $tail, 'no_record' );
		}
		$bill = self::create( $billing, $kind, $doc );
		if ( null === $bill && ZEST_Desk_Billing::OUTCOME_REFUSED === $billing->last_outcome() && '' !== $ctx['link'] ) {
			// Refused with its estimate's link: nothing was made, and it goes once more without the link.
			$was          = $ctx['link'];
			$ctx['link']  = '';
			$doc['estimate_id'] = '';
			if ( ! self::write_ok() ) {
				self::record_drop( $id );
				return self::back( 'doc', $id, $num, $tries, 'out_of_time', __( 'the billing system refused the link to its estimate, and the run ran out of time before sending it without; nothing was sent.', 'zorderz' ) . $tail, 'budget' );
			}
			$bill = self::create( $billing, $kind, $doc );
			if ( null !== $bill ) {
				/* translators: %s: an estimate number in the billing system */
				self::admin_note( 'not_linked', $num, $was, sprintf( __( 'The billing system refused the invoice while it carried the link to estimate #%s; it was sent again without the link.', 'zorderz' ), '' !== $src['link_num'] ? $src['link_num'] : $was ) );
			}
		}
		if ( null !== $bill ) {
			self::record_made( $id, $kind, $num, $bill, $ctx['client'] );
			self::wrote_clean();
			return self::done_doc( $billing, $id, $num, $tries, $kind, $bill, $ctx['client'], false, $row, $ctx );
		}
		$o = $billing->last_outcome();
		if ( ZEST_Desk_Billing::OUTCOME_NOT_SENT === $o ) {
			self::record_drop( $id );
			return self::back( 'doc', $id, $num, $tries, 'not_sent', self::words( 'NOT_REACHED' ) . $tail, 'billing_down' );
		}
		if ( ZEST_Desk_Billing::OUTCOME_REFUSED === $o ) {
			self::record_drop( $id );
			$said = $billing->last_refusal_note();
			if ( self::refused_again( $billing ) ) {
				/* translators: %s: codes the billing system answered with */
				return self::move( 'back', 'doc', $id, $num, $tries, 'billing_refusing: ' . sprintf( __( 'the billing system refused this the same way as the one before it (%s); nothing was made. It waits for the next run.', 'zorderz' ), $said ) . $tail, 'billing_refusing' );
			}
			/* translators: 1: a temporary number, 2: codes the billing system answered with */
			return self::move( 'check', 'doc', $id, $num, $tries, 'refused: ' . sprintf( __( 'the billing system refused %1$s (%2$s).', 'zorderz' ), $num, $said ) . $tail, '' );
		}
		if ( self::looks_again( $id, $body ) ) {
			/* translators: %s: a temporary number */
			return self::move( 'back', 'doc', $id, $num, $tries, 'unsure: ' . sprintf( __( 'the billing system did not answer clearly; %s may have been made. It is looked for again by itself.', 'zorderz' ), $num ) . $tail, 'billing_down' );
		}
		// Not clear: it may have been made. This site's note stays "sending", and only a person sends it again.
		/* translators: %s: a temporary number */
		return self::move( 'check', 'doc', $id, $num, $tries, 'unknown: ' . sprintf( __( 'the billing system did not answer clearly; %s may have been made. Send again first checks whether it is already there.', 'zorderz' ), $num ) . $tail, 'billing_down' );
	}

	private static function create( ZEST_Desk_Billing $billing, string $kind, array $doc ): ?array {
		return $billing->with_timeout( self::REQ_S, static function ( $b ) use ( $kind, $doc ) {
			return $b->create_document( $kind, $doc );
		} );
	}

	/** A second try: is its number already there? null: plainly not, so it may be made. */
	private static function look_first( ZEST_Desk_Billing $billing, string $id, string $num, string $kind, int $tries, int $counted, array $row, array $ctx, string $tail ): ?array {
		$t = self::t_for( 1 );
		if ( $t < 2 ) {
			return self::back( 'doc', $id, $num, $tries, 'out_of_time', self::words( 'OUT_OF_TIME' ) . $tail, 'budget', $counted );
		}
		$find = static function ( string $as ) use ( $billing, $kind, $t ): array {
			return $billing->with_timeout( (int) $t, static function ( $b ) use ( $kind, $as ) {
				return $b->find_by_po( $kind, $as );
			} );
		};
		$look = $find( $num );
		$mark = 'none' === $look['state'] ? (string) ( $ctx['body']['est']['mark'] ?? '' ) : '';
		$look = '' !== $mark ? $find( $mark ) : $look;   // the number it had in Estimates when it was sent
		if ( 'none' === $look['state'] ) {
			return null;
		}
		if ( 'found' === $look['state'] ) {
			$bill        = $look['doc'];
			$ctx['link'] = self::link_for( $kind, $row, $ctx, $bill['client_id'] );
			self::record_made( $id, $kind, $num, $bill, $bill['client_id'] );
			return self::done_doc( $billing, $id, $num, $tries, $kind, $bill, $bill['client_id'], true, $row, $ctx );
		}
		if ( 'failed' === $look['state'] ) {
			/* translators: %s: a temporary number */
			return self::back( 'doc', $id, $num, $tries, 'lookup_failed', sprintf( __( 'the billing system could not say whether %s is already there; nothing was sent.', 'zorderz' ), $num ) . $tail, 'billing_down', $counted );
		}
		/* translators: %s: a temporary number */
		return self::move( 'check', 'doc', $id, $num, $tries, 'lookup_unclear: ' . sprintf( __( 'more than one document in the billing system carries %s, or one carries it changed, or the search was ignored; nothing was sent. If one of them is this one, press Entered by hand; if none is, Send again.', 'zorderz' ), $num ) . $tail, '' );
	}

	/** The estimate an invoice that is there already came from, when both are the same customer's: its row learns of the invoice. */
	private static function link_for( string $kind, array $row, array $ctx, string $client_id ): string {
		if ( 'invoice' !== $kind || ! self::store_ok() ) {
			return '';
		}
		$src = self::source( $row, $ctx['body'], $ctx['customer'] );
		return 'ok' === $src['state'] && '' !== $src['link'] && $src['link_client'] === $client_id ? $src['link'] : '';
	}

	/* ─────────────────────────── what this site remembers of sending it ─────────────────────────── */

	/**
	 * This site's own note of an earlier try decides first. Its document is still there: recorded, whatever its reference
	 * says by now. It was made and is gone, or it was sent and never answered for, and nobody has looked at it since: a
	 * person looks (the store was put back to an earlier copy, or it would be in "Check by hand"). null: go on.
	 */
	private static function sent_before( ZEST_Desk_Billing $billing, array $kept, string $id, string $num, string $kind, int $tries, int $counted, bool $looked, array $row, array $ctx, string $tail ): ?array {
		if ( 'made' !== $kept['state'] ) {
			return $looked || self::is_unsure( $id ) ? null
				/* translators: %s: a temporary number */
				: self::move( 'check', 'doc', $id, $num, $tries, 'tried_before: ' . sprintf( __( 'this site has sent %s before and never learned whether it was made; nothing was sent now. Send again first checks whether it is already there.', 'zorderz' ), $num ) . $tail, '' );
		}
		$t = self::t_for( 1 );
		if ( $t < 2 ) {
			return self::back( 'doc', $id, $num, $tries, 'out_of_time', self::words( 'OUT_OF_TIME' ) . $tail, 'budget', $counted );
		}
		$now = self::bill_now( $billing, $kind, $kept['bill_id'] );
		if ( null !== $now && ! $now['gone'] ) {
			$bill = array( 'id' => $kept['bill_id'], 'number' => $kept['bill_number'], 'client_id' => $kept['client_id'], 'date' => $now['date'], 'po' => $now['po'], 'total' => $now['total'], 'status' => $now['status'] );
			if ( trim( $now['po'] ) !== $num ) {
				$ctx['reference'] = '';   // its reference was set, or changed by a person, since: it stays as it is
			}
			$ctx['link'] = self::link_for( $kind, $row, $ctx, $kept['client_id'] );
			return self::done_doc( $billing, $id, $num, $tries, $kind, $bill, $kept['client_id'], true, $row, $ctx );
		}
		if ( null === $now && ! $billing->last_not_found() ) {
			/* translators: %s: a temporary number */
			return self::back( 'doc', $id, $num, $tries, 'lookup_failed', sprintf( __( 'the billing system could not say whether %s is already there; nothing was sent.', 'zorderz' ), $num ) . $tail, 'billing_down', $counted );
		}
		if ( ! $looked ) {
			$no = '' !== $kept['bill_number'] ? $kept['bill_number'] : $kept['bill_id'];
			/* translators: 1: a temporary number, 2: a document number in the billing system */
			return self::move( 'check', 'doc', $id, $num, $tries, 'tried_before: ' . sprintf( __( '%1$s was made before, as #%2$s, and the billing system no longer has it; nothing was sent. Send again only if it is to be made once more.', 'zorderz' ), $num, $no ) . $tail, '' );
		}
		self::record_drop( $id );
		return null;
	}

	/**
	 * What is noted of one document or payment: { state sending | made | unreadable, bill_id, bill_number, client_id }, or
	 * null: nothing is. Unreadable (the database did not answer) is never taken for nothing.
	 */
	private static function record_of( string $id ): ?array {
		global $wpdb;
		$none = array( 'state' => 'unreadable', 'bill_id' => '', 'bill_number' => '', 'client_id' => '' );
		if ( ! self::rows_kept() ) {
			return $none;
		}
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT state, bill_id, bill_number, client_id FROM {$wpdb->prefix}zest_desk_made WHERE desk_id = %s", $id ), ARRAY_A );
		if ( ! is_array( $r ) ) {
			return '' === (string) $wpdb->last_error ? null : $none;
		}
		if ( ! in_array( (string) ( $r['state'] ?? '' ), array( 'sending', 'made' ), true ) ) {
			return $none;
		}
		$r = array( 'state' => (string) $r['state'], 'bill_id' => self::bill_id( $r['bill_id'] ?? '' ), 'bill_number' => self::bill_no( $r['bill_number'] ?? '' ), 'client_id' => self::bill_id( $r['client_id'] ?? '' ) );
		if ( 'made' === $r['state'] && '' === $r['bill_id'] ) {
			$r['state'] = 'sending';   // made, but not known as what: a person looks
		}
		return $r;
	}

	/** Can this site read what it has sent? Asked before anything is claimed: without that nothing may go. */
	private static function record_ready(): bool {
		return 'unreadable' !== ( self::record_of( '' )['state'] ?? '' );
	}

	/** Noted before anything leaves. false: it could not be noted, so nothing may be sent. */
	private static function record_sending( string $id, string $kind, string $num ): bool {
		if ( self::record_put( $id, $kind, $num, 'sending', '', '', '' ) ) {
			return true;
		}
		self::log( 'what is about to be sent could not be noted (' . $num . '); nothing was sent.' );
		return false;
	}

	/** Made, or found there: with its id, so that it is known again whatever becomes of its number. */
	private static function record_made( string $id, string $kind, string $num, array $bill, string $client_id ): void {
		// Only what fits its columns: a number of another shape is left out, and its id still tells which one it is.
		if ( ! self::record_put( $id, $kind, $num, 'made', self::bill_id( $bill['id'] ?? '' ), self::bill_no( $bill['number'] ?? '' ), self::bill_id( $client_id ) ) ) {
			self::log( 'that ' . $num . ' is in the billing system could not be noted here.' );
		}
	}

	private static function record_put( string $id, string $kind, string $num, string $state, string $bill_id, string $bill_number, string $client_id ): bool {
		global $wpdb;
		if ( ! self::rows_kept() ) {
			return false;
		}
		return false !== $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$wpdb->prefix}zest_desk_made (desk_id, kind, number, state, bill_id, bill_number, client_id, noted_at) VALUES (%s, %s, %s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE state = VALUES(state), bill_id = VALUES(bill_id), bill_number = VALUES(bill_number), client_id = VALUES(client_id), noted_at = VALUES(noted_at)",
			$id, $kind, $num, $state, $bill_id, $bill_number, $client_id, gmdate( 'Y-m-d H:i:s' )
		) );
	}

	/** Plainly not made: there is nothing to remember. */
	private static function record_drop( string $id ): void {
		global $wpdb;
		if ( self::rows_kept() ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zest_desk_made WHERE desk_id = %s", $id ) );
		}
	}

	/* ─────────────────────────── its customer ─────────────────────────── */

	/**
	 * The billing system's customer for this document: the one an earlier try found; the one picked on the desk, when it is
	 * there; its estimate's; the one with this email; else a new one, made only when it plainly has none. { state ok | back
	 * | check, id } or { state, code, note, stop }.
	 */
	private static function client( ZEST_Desk_Billing $billing, array $body, array $customer, string $hint, array $src, string $num ): array {
		$say = static function ( string $state, string $code, string $note, string $stop ): array {
			return array( 'state' => $state, 'code' => $code, 'note' => $note, 'stop' => $stop );
		};
		$late = static function () use ( $say ): array {
			return $say( 'back', 'out_of_time', self::words( 'OUT_OF_TIME' ), 'budget' );
		};
		if ( '' !== $hint ) {
			return array( 'state' => 'ok', 'id' => $hint );
		}
		$pick = self::picked( $body );
		if ( '' === $pick && self::of_estimates( $body ) && class_exists( 'ZEST_Away_Client' ) ) {
			$pick = ZEST_Away_Client::for_email( $customer['email'] );   // their record is about to get this address: no second customer for it
		}
		if ( '' !== $pick ) {
			$t = self::t_for( 1 );
			if ( $t < 2 ) {
				return $late();
			}
			$st = $billing->with_timeout( (int) $t, static function ( $b ) use ( $pick ) {
				return $b->client_state( $pick );
			} );
			if ( 'found' === $st['state'] ) {
				return array( 'state' => 'ok', 'id' => $pick );
			}
			if ( 'none' !== $st['state'] ) {
				return $say( 'back', 'client_unknown', __( 'the billing system did not answer clearly about the customer picked on the desk; nothing was made or sent.', 'zorderz' ), 'billing_down' );
			}
			self::log( $num . ': the customer picked on the desk (' . $pick . ') is not in the billing system; found the usual way.' );
		}
		if ( '' !== $src['client'] ) {
			return array( 'state' => 'ok', 'id' => $src['client'] );
		}
		if ( '' === $customer['email'] && self::of_estimates( $body ) ) {
			return self::client_without_email( $billing, $customer, $say, $late );
		}
		if ( '' === $customer['email'] ) {
			return $say( 'check', 'no_email_client', __( 'no email to find the customer by, and nothing of theirs to take the customer from; nothing was sent.', 'zorderz' ) . ' ' . self::words( 'HAND' ), '' );
		}
		$find = static function () use ( $billing, $customer ): ?array {
			$t = self::t_for( 1 );
			return $t < 2 ? null : $billing->with_timeout( (int) $t, static function ( $b ) use ( $customer ) {
				return $b->find_client( $customer['email'] );
			} );
		};
		$found = $find();
		if ( null === $found ) {
			return $late();
		}
		if ( 'found' === $found['state'] ) {
			return array( 'state' => 'ok', 'id' => $found['id'] );
		}
		if ( 'none' !== $found['state'] ) {
			return $say( 'back', 'client_unknown', __( 'the billing system did not answer the customer search; nothing was made or sent.', 'zorderz' ), 'billing_down' );
		}
		if ( ! self::write_ok() ) {
			return $late();
		}
		$fields = self::new_client( $customer );
		$make   = static function ( array $f ) use ( $billing ): string {
			return $billing->with_timeout( self::REQ_S, static function ( $b ) use ( $f ) {
				return $b->create_client( $f );
			} );
		};
		$cid    = $make( $fields );
		if ( '' !== $cid ) {
			return array( 'state' => 'ok', 'id' => $cid );
		}
		if ( ZEST_Desk_Billing::OUTCOME_REFUSED === $billing->last_outcome() ) {
			// Perhaps one of the extra details. Looked for once more, then made with the usual ones only.
			$again = self::write_ok() ? $find() : null;
			if ( null !== $again && 'found' === $again['state'] ) {
				return array( 'state' => 'ok', 'id' => $again['id'] );
			}
			if ( null !== $again && 'none' !== $again['state'] ) {
				return $say( 'back', 'client_unknown', __( 'the billing system did not answer the customer search after refusing the customer\'s extra details; nothing was made or sent.', 'zorderz' ), 'billing_down' );
			}
			if ( null === $again || ! self::write_ok() ) {
				return $say( 'back', 'out_of_time', __( 'the billing system refused the customer\'s extra details, and the run ran out of time before making the customer without them; nothing was sent.', 'zorderz' ), 'budget' );
			}
			$usual              = array_intersect_key( $fields, array_flip( array( 'fname', 'lname', 'email', 'p_street', 'p_street2', 'p_city', 'p_province', 'p_code', 'organization' ) ) );
			$usual['mob_phone'] = self::phone_like( $customer['phone'] ) ? $customer['phone'] : '';
			$cid                = $make( $usual );
			if ( '' !== $cid ) {
				self::admin_note( 'extra_fields_refused', $num, $cid, __( 'The billing system refused the new customer\'s extra details (phones, shipping address, note); it was made with the usual ones.', 'zorderz' ) );
				return array( 'state' => 'ok', 'id' => $cid );
			}
		}
		$o = $billing->last_outcome();
		if ( ZEST_Desk_Billing::OUTCOME_REFUSED === $o ) {
			$said = $billing->last_refusal_note();
			if ( self::refused_again( $billing ) ) {
				/* translators: %s: codes the billing system answered with */
				return $say( 'back', 'billing_refusing', sprintf( __( 'the billing system refused the customer the same way as the one before it (%s); nothing was made. It waits for the next run.', 'zorderz' ), $said ), 'billing_refusing' );
			}
			/* translators: %s: codes the billing system answered with */
			return $say( 'check', 'client_refused', sprintf( __( 'the billing system refused the customer (%s); nothing was sent.', 'zorderz' ), $said ), '' );
		}
		// Not clear: the customer may be there now. The next try looks by email again before making one.
		return $say( 'back', ZEST_Desk_Billing::OUTCOME_NOT_SENT === $o ? 'not_sent' : 'client_unknown', __( 'the billing system did not answer clearly while making the customer; nothing was sent.', 'zorderz' ), 'billing_down' );
	}

	/** Is this estimate's customer the document's? By email when the document has one, else by the whole name. */
	private static function same_customer( array $customer, string $src_email, string $src_name ): bool {
		if ( '' !== $customer['email'] ) {
			$src_email = ZEST_FreshBooks::clean_email( $src_email );
			return '' !== $src_email && 0 === strcasecmp( $customer['email'], $src_email );
		}
		$mine = self::plain_name( $customer['name'] );
		return '' !== $mine && self::plain_name( $src_name ) === $mine;
	}

	private static function plain_name( string $n ): string {
		$n = trim( (string) preg_replace( '/\s+/u', ' ', $n ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $n, 'UTF-8' ) : strtolower( $n );
	}

	/** The customer a person picked on the desk (its id in the billing system), or ''. */
	private static function picked( array $body ): string {
		return self::bill_id( is_scalar( $body['fb_client'] ?? null ) ? trim( (string) $body['fb_client'] ) : '' );
	}

	/** Does the picked customer have another email than the one typed (from this site's own list of customers)? */
	private static function picked_email_differs( string $pick, string $typed ): bool {
		global $wpdb;
		if ( '' === $pick || '' === trim( $typed ) || ! class_exists( 'ZEST_Client_Index' ) || ! self::rows_kept() ) {
			return false;
		}
		try {
			if ( empty( ZEST_Client_Index::state()['complete'] ) ) {
				return false;
			}
			$has = $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$wpdb->prefix}zest_client_index WHERE client_id = %s LIMIT 1", $pick ) );
		} catch ( \Throwable $e ) {
			return false;
		}
		$flat = static function ( $v ): string {
			return strtolower( (string) preg_replace( '/\s+/', '', (string) $v ) );
		};
		return '' !== $flat( $has ) && $flat( $has ) !== $flat( $typed );
	}

	/* ─────────────────────────── the estimate an invoice comes from ─────────────────────────── */

	/** The number, in the billing system, of the estimate this was started from; '' when none. */
	private static function from_bill( array $row, array $body ): string {
		$v = $body['from_fb'] ?? ( $row['from_fb'] ?? '' );
		return self::bill_no( is_scalar( $v ) ? ltrim( trim( (string) $v ), '#' ) : '' );
	}

	private static function no_source(): array {
		return array( 'state' => 'ok', 'wait' => false, 'client' => '', 'link' => '', 'link_client' => '', 'link_num' => '', 'how' => 'none', 'error' => '' );
	}

	/**
	 * The estimate an invoice was made from: whose customer it is, and the id to link to; both only when it is the very same
	 * customer. state ok | store_down | missing | estimate_unreadable | estimate_check | no_people; wait: its estimate has
	 * not reached the billing system yet, and goes first.
	 */
	private static function source( array $row, array $body, array $customer ): array {
		$out      = self::no_source();
		$from_doc = (string) ( $row['from_doc'] ?? '' );
		$old      = self::part( 'old' );
		if ( '' !== $from_doc ) {
			$g = self::gate( 'doc.get', array( 'id' => $from_doc ) );
			if ( empty( $g['ok'] ) ) {
				$err          = substr( (string) preg_replace( '/[^a-z_]/', '', (string) ( $g['error'] ?? '' ) ), 0, 30 );
				$out['error'] = $err;
				if ( in_array( $err, self::TRANSPORT, true ) ) {
					$out['state'] = 'store_down';
				} elseif ( 'body_missing' === $err ) {
					$out = array( 'state' => 'estimate_unreadable', 'wait' => true, 'how' => 'waits' ) + $out;
				} else {
					$out['state'] = 'missing';
				}
				return $out;
			}
			$src = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : array();
			$sb  = self::unseal( $g['result']['body'] ?? '' );
			if ( is_array( $sb ) ) {
				$sb              = '' !== $old && method_exists( $old, 'view_body' ) ? (array) $old::view_body( $sb ) : $sb;
				$out['src_body'] = $sb;
			}
			$sc    = self::customer( is_array( $sb ) ? (array) ( $sb['customer'] ?? array() ) : array() );
			$same  = is_array( $sb ) && self::same_customer( $customer, $sc['email'], $sc['name'] );
			$state = (string) ( $src['fb_state'] ?? '' );
			if ( $same && 'done' === $state ) {
				$out['client'] = self::bill_id( $src['fb_client_id'] ?? '' );
				$is            = '' !== $old ? $old::old_of_body( $sb ) : null;
				if ( '' === $out['client'] && is_array( $is ) && 'estimate' === (string) $is['kind'] ) {
					$out['client'] = self::bill_id( $is['client_id'] ?? '' );   // an older estimate of the billing system's own: its record says whose it is
				}
				$fid = self::bill_id( $src['fb_id'] ?? '' );
				if ( '' !== $fid ) {
					$out = array( 'link' => $fid, 'link_client' => $out['client'], 'link_num' => self::bill_no( $src['fb_number'] ?? '' ), 'how' => 'desk_estimate' ) + $out;
				}
			} elseif ( $same && 'void' !== (string) ( $src['status'] ?? '' ) ) {
				$out['wait'] = true;
				$out['how']  = 'waits';
				if ( 'check' === $state ) {
					$out['state'] = 'estimate_check';
				} elseif ( 'waiting' === $state && null === self::salesperson( $sb, $src ) ) {
					$out['state'] = self::people_unreadable() ? 'no_people' : 'estimate_check';
				}
				return $out;
			}
		}
		$no = self::from_bill( $row, $body );
		if ( '' !== $no && '' === $out['client'] && '' === $out['link'] ) {
			$who = self::row_by_number( $no, 'billing_cust_id' );
			if ( null !== $who && self::same_customer( $customer, (string) $who['customer_email'], (string) $who['customer_name'] ) ) {
				$out['client'] = self::bill_id( $who['billing_cust_id'] );
			}
			$est = self::row_by_number( $no, 'billing_doc_id' );
			if ( null !== $est && self::same_customer( $customer, (string) $est['customer_email'], (string) $est['customer_name'] ) ) {
				$out['link']        = self::bill_id( $est['billing_doc_id'] );
				$out['link_client'] = self::bill_id( $est['billing_cust_id'] );
				$out['link_num']    = $no;
				$out['how']         = 'billing_estimate';
			}
		}
		return $out;
	}

	/** What an invoice does while its estimate is not ready, or null when it is. */
	private static function source_waits( array $src, string $id, string $num, int $tries, int $unc, int $counted ): ?array {
		switch ( $src['state'] ) {
			case 'no_people':
				return self::no_people_back( $id, $num, $tries, $unc );
			case 'store_down':
				$down = self::count_of( self::SRC_DOWN, $id );
				if ( $down < self::SRC_DOWN_MAX ) {
					self::set_count( self::SRC_DOWN, $id, $down + 1 );
					self::set_uncounted( $id, $unc + 1 );
					return self::move( 'back', 'doc', $id, $num, $tries, 'source_not_ready: ' . __( 'the desk\'s storage did not answer for the estimate it was made from; nothing was sent.', 'zorderz' ), 'store_unreachable' );
				}
				return self::back( 'doc', $id, $num, $tries, 'source_not_ready', __( 'the desk\'s storage did not answer for the estimate it was made from, time after time; nothing was sent.', 'zorderz' ), '', $counted );
			case 'missing':
				$why = '' !== $src['error'] && 'not_found' !== $src['error']
					/* translators: %s: an error code */
					? sprintf( __( 'the desk\'s storage refused to read the estimate it was made from (%s); nothing was sent.', 'zorderz' ), $src['error'] )
					: __( 'the estimate it was made from is not in the desk\'s storage; nothing was sent.', 'zorderz' );
				return self::back( 'doc', $id, $num, $tries, 'source_not_ready', $why, '', $counted );
			case 'estimate_check':
				self::set_uncounted( $id, $unc + 1 );
				return self::move( 'check', 'doc', $id, $num, $tries, 'estimate_in_check: ' . __( 'its estimate is in Check by hand: fix that one first, then Send again on both.', 'zorderz' ), '' );
			case 'estimate_unreadable':
				self::set_uncounted( $id, $unc + 1 );
				return self::move( 'check', 'doc', $id, $num, $tries, 'estimate_unreadable: ' . __( 'the estimate it was made from cannot be read in the desk\'s storage.', 'zorderz' ) . ' ' . self::words( 'HAND' ), '' );
		}
		if ( $src['wait'] ) {
			self::set_uncounted( $id, $unc + 1 );
			return self::move( 'back', 'doc', $id, $num, $tries, 'source_not_ready: ' . __( 'the estimate it was made from is not in the billing system yet; nothing was sent.', 'zorderz' ), '' );
		}
		return null;
	}

	/** Estimates' newest row of this number that has a value in $need (billing_cust_id or billing_doc_id), or null. */
	private static function row_by_number( string $number, string $need ): ?array {
		global $wpdb;
		if ( ! self::rows_kept() ) {
			return null;
		}
		try {
			$row = 'billing_cust_id' === $need
				? $wpdb->get_row( $wpdb->prepare( "SELECT billing_doc_id, billing_cust_id, customer_email, customer_name FROM {$wpdb->prefix}zest_estimates WHERE billing_doc_num = %s AND billing_cust_id <> '' ORDER BY id DESC LIMIT 1", $number ), ARRAY_A )
				: $wpdb->get_row( $wpdb->prepare( "SELECT billing_doc_id, billing_cust_id, customer_email, customer_name FROM {$wpdb->prefix}zest_estimates WHERE billing_doc_num = %s AND billing_doc_id <> '' ORDER BY id DESC LIMIT 1", $number ), ARRAY_A );
		} catch ( \Throwable $e ) {
			self::log( 'the estimate an invoice started from could not be read (' . get_class( $e ) . '); no link.' );
			return null;
		}
		return is_array( $row ) && '' !== self::bill_id( $row[ $need ] ?? '' ) ? $row : null;
	}

	/* ─────────────────────────── tries that never count ─────────────────────────── */

	/** No salesperson: a person chooses one on its card in "Check by hand". It was never sent, so the try does not count. */
	private static function no_sp_check( string $id, string $num, int $tries, int $unc ): array {
		self::set_uncounted( $id, $unc + 1 );
		$r          = self::move( 'check', 'doc', $id, $num, $tries, 'no_salesperson: ' . __( 'choose a salesperson on its card here, then Send again.', 'zorderz' ), '' );
		$r['no_sp'] = 'check' === $r['to'];
		return $r;
	}

	/** The list of salespeople could not be read: that is nobody's fault, so it goes back and the try does not count. */
	private static function no_people_back( string $id, string $num, int $tries, int $unc ): array {
		self::set_uncounted( $id, $unc + 1 );
		return self::move( 'back', 'doc', $id, $num, $tries, 'no_people: ' . __( 'the list of salespeople could not be read; nothing was sent.', 'zorderz' ), '' );
	}

	private static function uncounted( string $id ): int {
		return self::count_of( self::UNCOUNTED, $id );
	}

	private static function set_uncounted( string $id, int $n ): void {
		self::set_count( self::UNCOUNTED, $id, $n );
	}

	private static function count_of( string $option, string $id ): int {
		$m = get_option( $option, array() );
		return is_array( $m ) ? max( 0, (int) ( $m[ $id ] ?? 0 ) ) : 0;
	}

	/** One document's count in $option; 0 takes it off. The newest are kept, LIST_CAP of them. */
	private static function set_count( string $option, string $id, int $n ): void {
		$m = get_option( $option, array() );
		$m = is_array( $m ) ? $m : array();
		if ( '' === $id || ( $n <= 0 && ! isset( $m[ $id ] ) ) ) {
			return;
		}
		unset( $m[ $id ] );
		if ( $n > 0 ) {
			$m[ $id ] = $n;
		}
		if ( count( $m ) > self::LIST_CAP ) {
			self::log( ( count( $m ) - self::LIST_CAP ) . ' count(s) dropped from ' . $option . ' (it keeps ' . self::LIST_CAP . ').' );
			$m = array_slice( $m, -self::LIST_CAP, null, true );
		}
		update_option( $option, $m, false );
	}

	private static function forget_counts( string $id ): void {
		self::set_count( self::UNCOUNTED, $id, 0 );
		self::set_count( self::SRC_DOWN, $id, 0 );
		self::sure_now( $id );
	}

	/* ─────────────────────────── recording it done ─────────────────────────── */

	/** A number of the desk's own, of this kind. */
	private static function is_desk( string $kind, string $num ): bool {
		return 1 === preg_match( self::TEMP, $num, $m ) && ( 'E' === $m[1] ? 'estimate' : 'invoice' ) === $kind;
	}

	/**
	 * It is in the billing system: recorded done. What must follow (its Estimates row, the link to its estimate, its mark as
	 * sent, its reference) is noted on this site first, so a run that dies here loses nothing.
	 *
	 * @param bool $found It was there already (made by an earlier try), not by this one.
	 */
	private static function done_doc( ZEST_Desk_Billing $billing, string $id, string $num, int $tries, string $kind, array $bill, string $client_id, bool $found, array $row, array $ctx ): array {
		$fid  = $bill['id'];
		$fno  = self::bill_no( $bill['number'] );
		$link = (string) ( $ctx['link'] ?? '' );
		$want = self::want_date( $ctx, $bill );
		if ( 'invoice' !== $kind ) {
			self::row_pend( $id, $fid, $num, is_array( $ctx['sp'] ?? null ) ? $ctx['sp'] : null );
		} else {
			if ( '' !== $link ) {
				self::link_pend( $id, $link, $fid, $fno, $num );
			}
			self::pend_mark( $id, $fid, $want );
		}
		$date       = $want;
		$read_first = false;
		if ( $found ) {
			// Its date there may be a person's by now: it is kept, and shown when it is not the desk's.
			$date       = (string) ( $bill['date'] ?? '' );
			$read_first = '' === $date;
			if ( ! $read_first && $date !== $want ) {
				self::date_check( $kind, $num, $fid, $want, $date, 'found_again' );
			}
		}
		$ref  = self::ref_pend( $id, $kind, $fid, $num, (string) ( $ctx['reference'] ?? '' ), $date, $want, $read_first );
		$args = array( 'kind' => 'doc', 'id' => $id, 'tries' => $tries, 'fb_id' => $fid );
		if ( '' !== $fno ) {
			$args['fb_number'] = $fno;
		}
		if ( '' !== self::bill_id( $client_id ) ) {
			$args['fb_client_id'] = $client_id;
		}
		$d = self::gate( 'fb.done', $args );
		if ( empty( $d['ok'] ) ) {
			if ( 'bad_state' === (string) ( $d['error'] ?? '' ) ) {
				self::log( $num . ' is another claim\'s now; left alone.' );
				return array( 'to' => 'skipped', 'stop' => '' );
			}
			self::log( $kind . ' ' . $fid . ' (' . $num . ') is in the billing system; the store did not record it (it will show under Check by hand).' );
			return array( 'to' => 'skipped', 'stop' => 'store_unreachable' );
		}
		$res = array( 'to' => 'done', 'stop' => '', 'found' => $found, 'also' => array(), 'fb_number' => $fno );
		self::forget_counts( $id );
		self::clear_note( 'no_salesperson', $num );
		if ( ! $found || self::is_change( (array) ( $ctx['body'] ?? array() ) ) ) {   // one that was found again may have changes of its own on their way
			self::two_totals( $kind, $num, $fid, '' !== $fno ? $fno : $fid, $row, $bill );
		}
		if ( 'invoice' !== $kind ) {
			self::reference( $billing, $id, $ref );
			self::$seen[ 'row:' . $id ] = true;
			if ( self::settle_row( $num, $fid, $fno, $bill, $client_id, $row, $ctx ) ) {
				self::row_unpend( $id );
				self::settled( $id, $num, $fid, $fno, $row, $ctx, (string) ( $bill['total'] ?? '' ), ! $found );
			}
			return $res;
		}
		self::$seen[ 'link:' . $id ] = true;
		if ( '' !== $link && self::link_invoice_row( $link, $fid, $fno, $num ) ) {
			self::link_unpend( $id );
		}
		if ( ! self::store_ok() ) {
			$res['stop'] = 'budget';
			return $res;
		}
		// Its payments go right behind it, oldest first (the store answers them newest first), then it is marked sent.
		$g    = self::gate( 'doc.get', array( 'id' => $id ) );
		$pays = is_array( $g['result']['pays'] ?? null ) ? array_reverse( array_values( $g['result']['pays'] ) ) : array();
		usort( $pays, static function ( $x, $y ) {
			return strcmp( (string) ( $x['created_at'] ?? '' ), (string) ( $y['created_at'] ?? '' ) );
		} );
		foreach ( $pays as $p ) {
			if ( ! is_array( $p ) || 'waiting' !== (string) ( $p['fb_state'] ?? '' ) || 0 !== (int) ( $p['void'] ?? 0 ) ) {
				continue;
			}
			if ( ! self::still_on() || ! self::write_ok() ) {
				break;
			}
			$r             = self::one_pay( $billing, array( 'doc_fb_id' => $fid, 'doc_number' => $num ) + $p, ! $found, self::pay_ids_done( $pays ) );
			$res['also'][] = $r;
			if ( '' !== $r['stop'] ) {
				$res['stop'] = $r['stop'];
				break;
			}
		}
		if ( '' === $res['stop'] ) {
			$m                 = self::mark_one( $billing, $id, $fid );
			$res['marked']     = 'marked' === $m;
			$res['left_draft'] = 'left_draft' === $m;
		}
		self::reference( $billing, $id, $ref );
		return $res;
	}

	/**
	 * It is in the billing system, which comes to another total for it than this desk's paper says: a tax or a discount was put
	 * on there and nobody here could know, or somebody changed it. An administrator hears of both.
	 */
	private static function two_totals( string $kind, string $num, string $fid, string $fno, array $row, array $bill ): void {
		$there = $bill['total'] ?? '';
		$here  = $row['total_cents'] ?? null;
		if ( ! is_numeric( $there ) || ! is_numeric( $here ) || (int) $here === (int) round( (float) $there * 100 ) ) {
			return;
		}
		$say = static function ( float $v ): string {
			return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( $v ) : '$' . number_format( $v, 2 );
		};
		/* translators: 1: an invoice's or estimate's number, 2: its total in the billing system, 3: its total here, 4: its number here */
		$is  = 'invoice' === $kind ? __( 'Invoice #%1$s comes to %2$s in the billing system, and to %3$s on this app\'s own copy (%4$s). Look at it there. If the customer was sent that copy, tell them which price is right.', 'zorderz' )
			/* translators: 1: an invoice's or estimate's number, 2: its total in the billing system, 3: its total here, 4: its number here */
			: __( 'Estimate #%1$s comes to %2$s in the billing system, and to %3$s on this app\'s own copy (%4$s). Look at it there. If the customer was sent that copy, tell them which price is right.', 'zorderz' );
		$say = sprintf( $is, $fno, $say( (float) $there ), $say( (int) $here / 100 ), $num );
		if ( class_exists( 'ZEST_Away' ) ) {
			ZEST_Away::tell( 'total_differs', $fno, $fid, __( 'Two prices to look at', 'zorderz' ), $say );
		} else {
			self::admin_note( 'total_differs', $fno, $fid, $say );
		}
	}

	/* ─────────────────────────── a record of a document the billing system already has ─────────────────────────── */

	/** Does this desk record stand for a document that began in the billing system? Then nothing of it is ever made there. */
	private static function is_linked( string $num, array $body ): bool {
		$old = self::part( 'old' );
		return isset( $body['old_fb'] ) || self::is_linked_no( $num ) || ( '' !== $old && null !== $old::old_of_body( $body ) );
	}

	/** Recorded done with the id it already has; nothing is sent. Not plainly which one: a person looks. */
	private static function linked_done( string $id, string $num, int $tries, string $kind, array $body ): array {
		$old = self::part( 'old' );
		$is  = '' !== $old ? $old::old_of_body( $body ) : null;
		$fid = is_array( $is ) ? self::bill_id( $is['id'] ?? '' ) : '';
		if ( '' === $fid || (string) $is['kind'] !== $kind || ! in_array( $num, array_map( 'strval', (array) $old::linked_numbers( $kind, $fid ) ), true ) ) {
			return self::move( 'check', 'doc', $id, $num, $tries, 'linked_mismatch: ' . __( 'this record stands for a document already in the billing system, but not plainly which one; nothing was sent.', 'zorderz' ), '' );
		}
		$fno  = self::bill_no( $is['number'] ?? '' );
		$args = array( 'kind' => 'doc', 'id' => $id, 'tries' => $tries, 'fb_id' => $fid );
		if ( '' !== $fno ) {
			$args['fb_number'] = $fno;
		}
		if ( '' !== self::bill_id( $is['client_id'] ?? '' ) ) {
			$args['fb_client_id'] = self::bill_id( $is['client_id'] );
		}
		$d = self::gate( 'fb.done', $args );
		if ( empty( $d['ok'] ) ) {
			$other = 'bad_state' === (string) ( $d['error'] ?? '' );
			self::log( $other ? $num . ' is another claim\'s now; left alone.' : 'the store did not record ' . $num . ' done; nothing was sent.' );
			return array( 'to' => 'skipped', 'stop' => $other ? '' : 'store_unreachable' );
		}
		self::forget_counts( $id );
		self::log( $num . ' is ' . $kind . ' ' . $fid . ' of the billing system already; recorded done, nothing sent.' );
		return array( 'to' => 'done', 'stop' => '', 'found' => true, 'also' => array(), 'fb_number' => $fno, 'linked' => true );
	}
}
