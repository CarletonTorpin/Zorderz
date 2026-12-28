<?php
/**
 * ZEST_Desk_Catchup_Rows - Estimates' own rows follow what the line sent: an estimate gets its row, an invoice is written
 * on its estimate's row, an approval given on the desk's page stamps the row, and the agreement and the CRM lead that go
 * with an estimate are announced. What cannot be finished now is kept on a list and finished by a later run.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Rows {

	/** Set by settle_row(): its row was added by this very call; it was held back because it no longer is what was approved. */
	private static $row_added = false;
	private static $row_held  = false;

	/* ─────────────────────────── the lists of unfinished work ─────────────────────────── */

	private static function rows_kept(): bool {
		global $wpdb;
		return is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'get_row' );
	}

	private static function list_of( string $option ): array {
		$p = get_option( $option, array() );
		return is_array( $p ) ? $p : array();
	}

	/** Saved, the newest LIST_CAP entries; each one that has to go leaves a note that says what was not done. */
	private static function save_list( string $option, array $p, string $code, string $what ): void {
		while ( count( $p ) > self::LIST_CAP ) {
			$k = array_key_first( $p );
			$e = is_array( $p[ $k ] ) ? $p[ $k ] : array();
			unset( $p[ $k ] );
			/* translators: 1: how many entries a list keeps, 2: what was not done */
			self::admin_note( $code, (string) ( $e['number'] ?? '' ), (string) ( $e['fb_id'] ?? ( $e['inv_fb_id'] ?? '' ) ), sprintf( __( 'Dropped from the waiting list (it keeps %1$d): %2$s', 'zorderz' ), self::LIST_CAP, $what ) );
		}
		update_option( $option, $p, false );
	}

	private static function unlist( string $option, string $doc_id ): void {
		$p = self::list_of( $option );
		if ( isset( $p[ $doc_id ] ) ) {
			unset( $p[ $doc_id ] );
			update_option( $option, $p, false );
		}
	}

	/** May a list look up one more entry, and still leave what the claims behind it need? */
	private static function pass_on(): bool {
		return self::$looks < self::LOOKS && self::store_ok() && self::left() >= self::$floor + self::REQ_S;
	}

	private static function pass_write_ok(): bool {
		return self::write_ok() && self::left() - self::REQ_S >= self::$floor;
	}

	private static function resting( array $e ): bool {
		return isset( $e['next'] ) && self::now() < (float) $e['next'];
	}

	/** Looked at again after WAIT_FIRST_S, and each time twice as long after that, up to WAIT_MAX_S. */
	private static function rest( array $e ): array {
		$gap       = (int) ( $e['gap'] ?? 0 );
		$e['gap']  = $gap > 0 ? min( self::WAIT_MAX_S, 2 * $gap ) : self::WAIT_FIRST_S;
		$e['next'] = self::now() + $e['gap'];
		return $e;
	}

	/** An entry whose document is not done yet rests; null when it has waited WAIT_DROP_S. */
	private static function waited( array $e ): ?array {
		if ( ! is_numeric( $e['at'] ?? null ) ) {
			$e['at'] = self::now();
		}
		return self::now() - (float) $e['at'] > self::WAIT_DROP_S ? null : self::rest( $e );
	}

	/** Is this document still the one recorded done as $fid? done | wait | gone | error (its own) | stop (the store's). */
	private static function doc_state( string $doc_id, string $fid ): string {
		return self::state_in( self::gate( 'doc.get', array( 'id' => $doc_id ) ), $fid );
	}

	private static function state_in( array $g, string $fid ): string {
		if ( empty( $g['ok'] ) ) {
			$err = (string) ( $g['error'] ?? '' );
			return 'not_found' === $err ? 'gone' : ( in_array( $err, self::TRANSPORT, true ) ? 'stop' : 'error' );
		}
		$doc = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : array();
		if ( 'void' === (string) ( $doc['status'] ?? '' ) ) {
			self::forget_counts( (string) ( $doc['id'] ?? '' ) );
			return 'gone';
		}
		$st = (string) ( $doc['fb_state'] ?? '' );
		if ( 'done' === $st ) {
			return (string) ( $doc['fb_id'] ?? '' ) === $fid ? 'done' : 'gone';
		}
		return in_array( $st, array( 'waiting', 'sending', 'check' ), true ) ? 'wait' : 'gone';
	}

	/* ─────────────────────────── an invoice, on its estimate's row ─────────────────────────── */

	private static function link_pend( string $doc_id, string $est_fid, string $inv_fid, string $inv_num, string $num ): void {
		if ( '' === self::bill_id( $est_fid ) || '' === self::bill_id( $inv_fid ) || ! self::rows_kept() ) {
			return;
		}
		$p            = self::list_of( self::LINK_PENDING );
		$p[ $doc_id ] = array( 'est_fb_id' => $est_fid, 'inv_fb_id' => $inv_fid, 'inv_number' => $inv_num, 'number' => $num, 'tries' => 0, 'at' => self::now() );
		self::save_list( self::LINK_PENDING, $p, 'row_not_linked', __( 'its estimate\'s row was not told of the invoice.', 'zorderz' ) );
	}

	private static function link_unpend( string $doc_id ): void {
		self::unlist( self::LINK_PENDING, $doc_id );
	}

	/** Invoices that were waiting for this estimate's row. */
	private static function apply_links( string $est_fid ): void {
		foreach ( self::list_of( self::LINK_PENDING ) as $doc_id => $e ) {
			if ( is_array( $e ) && $est_fid === (string) ( $e['est_fb_id'] ?? '' ) && self::link_invoice_row( $est_fid, (string) ( $e['inv_fb_id'] ?? '' ), (string) ( $e['inv_number'] ?? '' ), (string) ( $e['number'] ?? '' ) ) ) {
				self::link_unpend( (string) $doc_id );
			}
		}
	}

	/** The rows of the estimate $est_fid are told of the invoice made from it. false: it has no row (yet). */
	private static function link_invoice_row( string $est_fid, string $inv_id, string $inv_num, string $num ): bool {
		global $wpdb;
		if ( '' === self::bill_id( $est_fid ) || '' === self::bill_id( $inv_id ) || strlen( $inv_id ) > 50 || ! self::rows_kept() ) {
			return false;
		}
		try {
			if ( 0 === self::row_id_of( $est_fid ) ) {
				return false;
			}
			$n = $wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}zest_estimates SET billing_invoice_id = %s, billing_invoice_num = %s, status = 'converted', invoice_checked_at = %s WHERE billing_doc_id = %s AND billing_invoice_id = ''",
				$inv_id, $inv_num, current_time( 'mysql' ), $est_fid
			) );
			if ( (int) $n > 0 ) {
				self::follow_ups_changed();
				self::log( $num . ' (invoice ' . $inv_id . ' in the billing system) recorded on the row of estimate ' . $est_fid . '.' );
			}
			return false !== $n;
		} catch ( \Throwable $e ) {
			self::log( 'the row of estimate ' . $est_fid . ' could not be told of its invoice (' . get_class( $e ) . ').' );
			return false;
		}
	}

	/** The follow-up list works out again which estimates are due. */
	private static function follow_ups_changed(): void {
		if ( class_exists( 'ZEST_Follow_Clock' ) && method_exists( 'ZEST_Follow_Clock', 'forget_due' ) ) {
			ZEST_Follow_Clock::forget_due();
		}
	}

	/** The links earlier runs left. How many were made. */
	private static function link_pass(): int {
		$was  = self::rows_kept() ? self::list_of( self::LINK_PENDING ) : array();
		$p    = $was;
		$done = 0;
		foreach ( $was as $doc_id => $e ) {
			$doc_id = (string) $doc_id;
			if ( ! self::pass_on() ) {
				break;
			}
			if ( ! is_array( $e ) || '' === self::bill_id( $e['est_fb_id'] ?? '' ) || '' === self::bill_id( $e['inv_fb_id'] ?? '' ) ) {
				unset( $p[ $doc_id ] );
				continue;
			}
			if ( self::resting( $e ) || isset( self::$seen[ 'link:' . $doc_id ] ) ) {
				continue;
			}
			$note = static function ( string $why ) use ( $e ): void {
				self::admin_note( 'row_not_linked', (string) ( $e['number'] ?? '' ), (string) $e['inv_fb_id'], $why );
			};
			self::$looks++;
			$st = self::doc_state( $doc_id, (string) $e['inv_fb_id'] );
			unset( $p[ $doc_id ] );
			if ( 'stop' === $st ) {
				$p[ $doc_id ] = $e;
				break;
			}
			self::$seen[ 'link:' . $doc_id ] = true;
			if ( 'wait' === $st ) {
				$w = self::waited( $e );
				if ( null !== $w ) {
					$p[ $doc_id ] = $w;
				} else {
					$note( __( 'The invoice was still not done after 7 days of waiting, so its estimate\'s row was not told of it.', 'zorderz' ) );
				}
				continue;
			}
			if ( 'gone' === $st ) {
				$note( __( 'The invoice is no longer the one sent to the billing system (void, gone, or done another way), so its estimate\'s row was not told of it.', 'zorderz' ) );   // sentinel:allow the words "billing system (" in a sentence, no call
				continue;
			}
			if ( 'done' === $st && self::link_invoice_row( (string) $e['est_fb_id'], (string) $e['inv_fb_id'], (string) ( $e['inv_number'] ?? '' ), (string) ( $e['number'] ?? '' ) ) ) {
				$done++;
				continue;
			}
			$e['tries'] = (int) ( $e['tries'] ?? 0 ) + 1;
			if ( $e['tries'] < self::ROW_TRIES ) {
				$p[ $doc_id ] = $e;
				continue;
			}
			/* translators: %d: how many runs */
			$note( sprintf( 'error' === $st ? __( 'The desk\'s storage could not read the invoice after %d runs, so its estimate\'s row was not told of it.', 'zorderz' ) : __( 'Its estimate still has no row in Estimates after %d runs.', 'zorderz' ), self::ROW_TRIES ) );
		}
		if ( $p !== $was ) {
			update_option( self::LINK_PENDING, $p, false );
		}
		return $done;
	}

	/* ─────────────────────────── an estimate's own row ─────────────────────────── */

	/** Its row (and the stamp of an approval) is still to be finished. The salesperson it was sent with is kept with it. */
	private static function row_pend( string $doc_id, string $fid, string $num, ?array $sp = null ): void {
		if ( '' === self::bill_id( $fid ) || ! self::rows_kept() ) {
			return;
		}
		$p   = self::list_of( self::ROW_PENDING );
		$was = is_array( $p[ $doc_id ] ?? null ) ? $p[ $doc_id ] : array();
		if ( $fid === (string) ( $was['fb_id'] ?? '' ) ) {
			if ( isset( $was['next'] ) || isset( $was['gap'] ) ) {
				unset( $p[ $doc_id ]['next'], $p[ $doc_id ]['gap'] );   // there is something new to do: not later, now
				update_option( self::ROW_PENDING, $p, false );
			}
			return;
		}
		$p[ $doc_id ] = array( 'fb_id' => $fid, 'number' => $num, 'tries' => 0, 'at' => self::now() );
		if ( null !== $sp && (int) ( $sp['uid'] ?? 0 ) > 0 ) {
			$p[ $doc_id ]['sp'] = array_intersect_key( $sp, array_flip( array( 'uid', 'name', 'initials', 'paren' ) ) );
		}
		self::save_list( self::ROW_PENDING, $p, 'row_not_added', __( 'its row was not added to Estimates.', 'zorderz' ) );
	}

	private static function row_unpend( string $doc_id ): void {
		self::unlist( self::ROW_PENDING, $doc_id );
	}

	/** The id of Estimates' row of this document of the billing system, 0 when it has none. */
	private static function row_id_of( string $fid ): int {
		global $wpdb;
		if ( '' === self::bill_id( $fid ) || ! self::rows_kept() ) {
			return 0;
		}
		return max( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}zest_estimates WHERE billing_doc_id = %s ORDER BY id ASC LIMIT 1", $fid ) ) );
	}

	/** That row, an accepted one first when it has several; null when it has none. */
	private static function accept_row( string $fid ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zest_estimates WHERE billing_doc_id = %s ORDER BY ( accepted_at IS NULL ) ASC, id ASC LIMIT 1", $fid ), ARRAY_A );
		return is_array( $row ) && (int) ( $row['id'] ?? 0 ) > 0 ? $row : null;
	}

	/**
	 * Its row is there and, when the customer approved it on the desk's page, stamped. true: nothing more to do.
	 *
	 * @param array $row The document as the store has it.
	 */
	private static function settle_row( string $num, string $fid, string $fno, array $bill, string $client_id, array $row, array $ctx ): bool {
		self::$row_held  = false;
		self::$row_added = false;
		if ( ! self::rows_kept() ) {
			return true;
		}
		if ( ! self::estimates_row( $num, $fid, $fno, $bill, $client_id, $row, $ctx ) ) {
			return false;
		}
		if ( '' === (string) ( $row['approved_at'] ?? '' ) ) {
			return true;
		}
		$id = (string) ( $row['id'] ?? '' );
		if ( ! self::$row_added && '' !== self::part( 'old', 'row_holds' ) ) {
			// A row that was there already may have been changed since the customer approved the document.
			$same = self::row_same( $id, $fid, (array) $ctx['body'] );
			if ( null === $same ) {
				return false;
			}
			if ( false === $same ) {
				self::$row_held = true;
				self::approved_changed( $num, $fid, $id, self::accepted_there( $row, $fid ) );
				return true;
			}
		}
		if ( 'stamped' !== self::stamp_accepted( $fid, $num ) ) {
			return false;
		}
		self::held_note_again( $row, $num, $fid );
		return true;
	}

	/** Adds the row Estimates would have if the estimate had been made there. true: it has one. */
	private static function estimates_row( string $num, string $fid, string $fno, array $bill, string $client_id, array $row, array $ctx ): bool {
		global $wpdb;
		if ( '' === self::bill_id( $fid ) || strlen( $fid ) > 50 || ! self::rows_kept() ) {
			return false;   // an id the column would cut would never be found again
		}
		try {
			$ours = self::of_estimates( $ctx['body'] ) ? ZEST_Away::landed( (string) ( $row['id'] ?? '' ), $ctx['body'], $fid, $fno, $client_id ) : null;
			if ( null !== $ours ) {
				if ( $ours ) {
					self::follow_ups_changed();
					self::apply_links( $fid );
				}
				return $ours;
			}
			if ( self::row_id_of( $fid ) > 0 ) {
				return true;
			}
			if ( ! empty( $wpdb->last_error ) ) {
				self::log( 'could not look for the row of ' . $num . '; none added.' );
				return false;
			}
			$sp    = is_array( $ctx['sp'] ?? null ) ? $ctx['sp'] : null;
			$c     = $ctx['customer'];
			$body  = $ctx['body'];
			$items = self::items_of( $ctx['out']['lines'] );
			$made  = (int) ( is_array( $body['made_by'] ?? null ) ? ( $body['made_by']['id'] ?? 0 ) : 0 );
			$by    = null !== $sp ? (int) $sp['uid'] : $made;
			$text  = static function ( $v, int $max ): string {
				return self::cut( sanitize_text_field( (string) $v ), $max );
			};
			$phone = '' !== $c['phone'] ? $c['phone'] : ( '' !== $c['phone_home'] ? $c['phone_home'] : $c['phone_work'] );
			$at    = self::site_time( (string) ( $row['created_at'] ?? '' ) );
			$data  = array(
				'customer_name'   => $text( $c['name'], 200 ),
				'customer_org'    => $text( $c['company'], 200 ),
				'customer_email'  => self::cut( $c['email'], 200 ),
				'customer_phone'  => $text( $phone, 50 ),
				'customer_street' => $text( $c['street'], 200 ),
				'customer_city'   => $text( $c['city'], 100 ),
				'customer_state'  => $text( $c['state'], 50 ),
				'customer_zip'    => $text( $c['zip'], 20 ),
				'customer_tax_no' => $text( $c['tax_no'] ?? '', 60 ),
				'billing_cust_id' => strlen( $client_id ) <= 50 ? $client_id : '',
				'salesperson'     => null !== $sp ? self::cut( (string) $sp['initials'], 50 ) : '',
				'item_count'      => count( $items ),
				'rejected_count'  => 0,
				'items_json'      => (string) wp_json_encode( $items ),
				'rejected_json'   => '[]',
				'notes'           => (string) $ctx['out']['notes'],
				'terms'           => (string) ( $body['terms'] ?? '' ),
				'input_text'      => '',
				'reference'       => $text( $body['reference'] ?? '', 100 ),
				'billing_doc_id'  => $fid,
				'billing_doc_num' => self::cut( $fno, 50 ),
				'billing_status'  => max( 1, (int) ( $bill['status'] ?? 0 ) ),
				'status'          => 'created',
				'doc_type'        => 'estimate',
				'created_by'      => $by,
				'created_at'      => '' !== $at ? $at : current_time( 'mysql' ),
				'seal_hold'       => '',
			);
			$tax = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( $items ) : 0;
			if ( 0 !== $tax ) {
				$data['tax_amount'] = $tax / 100;
			}
			$sent = self::site_time( (string) ( $row['emailed_at'] ?? '' ) );
			if ( '' !== $sent ) {
				$data['sent_at'] = $sent;
			}
			if ( class_exists( 'ZEST_Sealed' ) ) {
				ZEST_Sealed::reset();   // codes cut from this row are kept under this row's own hold, never the one before it
			}
			/** This filter is documented in class-zest-dashboard.php: the row about to be stored (gate codes are cut here). */
			$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, $by ), $data );
			if ( false === $wpdb->insert( $wpdb->prefix . 'zest_estimates', $data ) ) {
				self::log( 'the row of ' . $num . ' (estimate ' . $fid . ' in the billing system) could not be added.' );
				return false;
			}
			self::$row_added = true;
			$eid             = (int) $wpdb->insert_id;   // read before anything else is written
			if ( class_exists( 'ZEST_Last_Word' ) ) {   // the row says when it was made at the desk, not that it is in the billing system since now
				ZEST_Last_Word::heard( array( $fid => array( 'amount' => $bill['total'] ?? null ) ), time(), 0 );
			}
			self::log( 'row added for ' . $num . ' (estimate ' . $fid . ' in the billing system).' );
			if ( isset( $data['sent_at'] ) ) {
				self::follow_ups_changed();
			}
			self::apply_links( $fid );
		} catch ( \Throwable $e ) {
			self::log( 'the row of ' . $num . ' could not be added (' . get_class( $e ) . ').' );
			return false;
		}
		if ( $eid > 0 ) {
			try {
				/** This action is documented in class-zest-dashboard.php: an estimate was saved. */
				do_action( 'zest_estimate_saved', $eid, array( 'source' => 'desk', 'created_by' => $by ) );
			} catch ( \Throwable $e ) {
				self::log( 'something that follows a saved estimate stopped on ' . get_class( $e ) . ' (row ' . $eid . ').' );
			}
		}
		return true;
	}

	/** A stored UTC time in the site's own time, as Estimates keeps its times. */
	private static function site_time( string $iso ): string {
		$ts = '' !== $iso ? strtotime( $iso ) : false;
		return false === $ts ? '' : (string) get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $ts ), 'Y-m-d H:i:s' );
	}

	/* ─────────────────────────── the rows earlier runs left ─────────────────────────── */

	/** How many were finished. Five at most in a pass: each reads its document from the store. */
	private static function row_pass(): int {
		$was  = self::rows_kept() ? self::list_of( self::ROW_PENDING ) : array();
		$p    = $was;
		$done = 0;
		$n    = 0;
		foreach ( $was as $doc_id => $e ) {
			$doc_id = (string) $doc_id;
			if ( $n >= 5 || ! self::pass_on() || self::left() < self::CREATE_MIN_S + self::STORE_S ) {
				break;
			}
			$fid = is_array( $e ) ? self::bill_id( $e['fb_id'] ?? '' ) : '';
			if ( '' === $fid ) {
				unset( $p[ $doc_id ] );
				continue;
			}
			if ( self::resting( $e ) || isset( self::$seen[ 'row:' . $doc_id ] ) ) {
				continue;
			}
			$note = static function ( string $why ) use ( $e, $fid ): void {
				self::admin_note( 'row_not_added', (string) ( $e['number'] ?? '' ), $fid, $why );
			};
			self::$looks++;
			$r = self::settle_from_store( $doc_id, $fid );
			unset( $p[ $doc_id ] );
			if ( 'stop' === $r ) {
				$p[ $doc_id ] = $e;
				break;
			}
			self::$seen[ 'row:' . $doc_id ] = true;
			if ( 'hold' === $r ) {
				self::$looks--;   // nothing could be told about it: no try, and it never uses up the others' looks
				$p[ $doc_id ] = $e;
				continue;
			}
			if ( 'wait' === $r ) {
				$w = self::waited( $e );
				if ( null !== $w ) {
					$p[ $doc_id ] = $w;
				} else {
					$note( __( 'Its estimate was still not done after 7 days of waiting, so its row was not added to Estimates.', 'zorderz' ) );
				}
				continue;
			}
			$n++;
			if ( 'settled' === $r || 'held' === $r ) {
				$done += 'settled' === $r ? 1 : 0;
				continue;
			}
			if ( 'drop' === $r ) {
				$note( __( 'Its estimate is no longer the one sent to the billing system (void, gone, or done another way), so its row was not added to Estimates.', 'zorderz' ) );   // sentinel:allow the words "billing system (" in a sentence, no call
				continue;
			}
			$e['tries'] = (int) ( $e['tries'] ?? 0 ) + 1;
			if ( $e['tries'] < self::ROW_TRIES ) {
				$p[ $doc_id ] = $e;
				continue;
			}
			/* translators: %d: how many runs */
			$note( sprintf( __( 'Its row in Estimates, or its acceptance, could not be finished after %d runs.', 'zorderz' ), self::ROW_TRIES ) );
		}
		if ( $p !== $was ) {
			update_option( self::ROW_PENDING, $p, false );
		}
		return $done;
	}

	/**
	 * One estimate's row, from what the store holds now. settled | held (changed since it was approved) | drop (no longer the
	 * one that was sent) | wait (not done yet) | keep (a try) | hold (nobody's fault: no try) | stop (the store does not answer).
	 */
	private static function settle_from_store( string $doc_id, string $fid ): string {
		$g  = self::gate( 'doc.get', array( 'id' => $doc_id ) );
		$st = self::state_in( $g, $fid );
		if ( 'done' !== $st ) {
			return array( 'gone' => 'drop', 'wait' => 'wait', 'stop' => 'stop' )[ $st ] ?? 'keep';
		}
		$doc  = $g['result']['doc'];
		$num  = (string) ( $doc['number'] ?? '' );
		$raw  = (string) ( $g['result']['body'] ?? '' );
		$body = self::unseal( $raw );
		if ( ! is_array( $body ) ) {
			return '' === $raw ? 'keep' : 'hold';
		}
		if ( self::is_linked( $num, $body ) ) {
			return self::settle_linked( $doc_id, $num, $fid, $doc, $body );
		}
		$e  = self::list_of( self::ROW_PENDING )[ $doc_id ] ?? array();
		$sp = is_array( $e ) && $fid === (string) ( $e['fb_id'] ?? '' ) && (int) ( $e['sp']['uid'] ?? 0 ) > 0 ? self::sent_with( $e['sp'] ) : self::salesperson( $body, $doc );
		if ( null === $sp && self::people_unreadable() ) {
			return 'hold';
		}
		$customer = self::customer( (array) ( $body['customer'] ?? array() ) );
		$ctx      = array( 'sp' => $sp, 'customer' => $customer, 'out' => self::outgoing( $body, $sp, $num, $customer, (string) ( $doc['kind'] ?? '' ) ), 'body' => $body );
		$fno      = self::bill_no( $doc['fb_number'] ?? '' );
		if ( ! self::settle_row( $num, $fid, $fno, array(), self::bill_id( $doc['fb_client_id'] ?? '' ), $doc, $ctx ) ) {
			return 'keep';
		}
		$held = self::$row_held;
		self::settled( $doc_id, $num, $fid, $fno, $doc, $ctx, '', false );
		return $held ? 'held' : 'settled';
	}

	/** A desk record of an older estimate of the billing system's own: only its approval is to be stamped. */
	private static function settle_linked( string $doc_id, string $num, string $fid, array $doc, array $body ): string {
		if ( '' === (string) ( $doc['approved_at'] ?? '' ) || 'estimate' !== (string) ( $doc['kind'] ?? '' ) ) {
			return 'drop';
		}
		$row_id = 0;
		$same   = self::row_same( $doc_id, $fid, $body, $row_id );
		if ( null === $same ) {
			return 'keep';
		}
		if ( false === $same ) {
			self::approved_changed( $num, $fid, $doc_id, self::accepted_there( $doc, $fid ) );
			return 'held';
		}
		$st = self::stamp_accepted( $fid, $num, '', $row_id );
		if ( 'stamped' === $st ) {
			self::held_note_again( $doc, $num, $fid );
			return 'settled';
		}
		if ( 'no_row' === $st ) {
			self::log( $num . ' was approved on the desk; Estimates has no row of estimate ' . $fid . ' to stamp.' );
			return 'settled';
		}
		return 'keep';
	}

	/** The salesperson an estimate was sent with, as kept on the list: its row names the same one, whatever changed since. */
	private static function sent_with( array $k ): array {
		return array( 'uid' => (int) $k['uid'], 'name' => (string) ( $k['name'] ?? '' ), 'initials' => (string) ( $k['initials'] ?? '' ), 'paren' => (string) ( $k['paren'] ?? '' ), 'how' => 'sent' );
	}

	/* ─────────────────────────── what a settled row starts ─────────────────────────── */

	/** Its agreement (when the customer approved it) and its CRM lead, which the lead worker makes. */
	private static function settled( string $doc_id, string $num, string $fid, string $fno, array $row, array $ctx, string $total, bool $just_made ): void {
		if ( self::of_estimates( $ctx['body'] ) ) {
			return;   // Estimates has seen to its lead and its agreement, as for any estimate made there
		}
		$acc  = (string) ( $row['fb_accept'] ?? '' );
		$note = (string) ( $row['fb_note'] ?? '' );
		// Only when the billing system still holds what the customer approved.
		$same = $just_made || ( 'done' === $acc && 'changed_since' !== $note ) || ( 'failed' === $acc && 'not_verified' === $note );
		if ( '' !== (string) ( $row['approved_at'] ?? '' ) && ! self::$row_held && $same ) {
			self::agreement_due( $num, $fid, $fno, $ctx['body'], $ctx );
		}
		$lead = self::part( 'lead', 'after_row' );
		if ( '' === $lead ) {
			return;
		}
		try {
			$lead::after_row( $doc_id, $num, $fid, $fno, self::row_id_of( $fid ), $ctx['body'], 1 === preg_match( '/\A\d{1,13}(\.\d{1,2})?\z/', $total ) ? $total : '' );
		} catch ( \Throwable $e ) {
			self::log( 'the lead of ' . $num . ' could not be handed on (' . get_class( $e ) . ').' );
		}
	}

	/**
	 * An approved estimate that carries a payment schedule needs its agreement made: one note and one notice to its
	 * salesperson, once for each estimate. Nothing is made or sent here.
	 */
	private static function agreement_due( string $num, string $fid, string $fno, array $body, array $ctx ): void {
		$paper = self::part( 'paper', 'schedule_wanted' );
		$terms = self::part( 'terms', 'valid_block' );
		if ( '' === $paper || '' === $terms ) {
			return;
		}
		try {
			if ( ! $paper::schedule_wanted( $paper::fb_doc( 'estimate', $num, $body ) ) ) {
				return;
			}
			$sent          = $body;
			$sent['notes'] = (string) ( $ctx['out']['notes'] ?? ( $body['notes'] ?? '' ) );
			if ( null === $terms::valid_block( $paper::fb_doc( 'estimate', $num, $sent ) ) || ! self::once( self::AGR_ONCE . $fid ) ) {
				return;
			}
			$n = '' !== $fno ? $fno : $fid;
			/* translators: 1: a temporary number, 2: an estimate number in the billing system */
			self::admin_note( 'agreement_due', $num, $fid, sprintf( __( '%1$s is in the billing system as #%2$s and was approved on the desk. Its agreement is due: open #%2$s in Estimates and press Approve, then Send.', 'zorderz' ), $num, $n ) );
			$to = is_array( $ctx['sp'] ?? null ) ? (int) $ctx['sp']['uid'] : (int) ( is_array( $body['made_by'] ?? null ) ? ( $body['made_by']['id'] ?? 0 ) : 0 );
			if ( $to > 0 && class_exists( 'ZDZ_Alert_Router' ) ) {
				/* translators: %s: an estimate number in the billing system */
				ZDZ_Alert_Router::send( self::AGR_ALERT, $to, __( 'Agreement due', 'zorderz' ), sprintf( __( 'The customer approved estimate #%s on the Document desk. Open it in Estimates and press Approve to make its agreement, then Send.', 'zorderz' ), $n ), array( 'plugin' => 'estimate-creator', 'url' => '' ) );
			}
			self::log( $num . ' (estimate ' . $fid . ' in the billing system) was approved on the desk; its agreement is due (user ' . $to . ' told).' );
		} catch ( \Throwable $e ) {
			self::log( 'the agreement of ' . $num . ' could not be announced (' . get_class( $e ) . ').' );
		}
	}

	/** The same, for an estimate approved after its row was settled. */
	private static function agreement_after_accept( string $doc_id, string $num, string $fid, string $fno ): void {
		$paper = self::part( 'paper', 'schedule_mode' );
		if ( '' === $paper || 'off' === $paper::schedule_mode() ) {
			return;
		}
		try {
			$g    = self::gate( 'doc.get', array( 'id' => $doc_id ) );
			$doc  = ! empty( $g['ok'] ) && is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : null;
			$body = null !== $doc ? self::unseal( $g['result']['body'] ?? '' ) : null;
			if ( ! is_array( $body ) ) {
				self::log( $num . ' was approved on the desk, but it could not be read for its agreement.' );
				return;
			}
			if ( 'estimate' !== (string) ( $doc['kind'] ?? '' ) || '' === (string) ( $doc['approved_at'] ?? '' ) || self::is_linked( (string) ( $doc['number'] ?? '' ), $body ) ) {
				return;
			}
			self::agreement_due( $num, $fid, '' !== $fno ? $fno : self::bill_no( $doc['fb_number'] ?? '' ), $body, array( 'sp' => self::salesperson( $body, $doc ), 'body' => $body ) );
		} catch ( \Throwable $e ) {
			self::log( 'the agreement of ' . $num . ' could not be announced (' . get_class( $e ) . ').' );
		}
	}

	/** true the first time only, whatever runs at once: one INSERT of a row that is never taken away. */
	private static function once( string $name ): bool {
		global $wpdb;
		if ( self::rows_kept() ) {
			return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
		}
		return add_option( $name, (string) time(), '', false );
	}
}
