<?php
/**
 * ZEST_Desk_Reading - the Document desk's part that reads: one document as the screens, the paper and the customer have
 * it, who may open it, the lists, and what the page asks for first.
 *
 * A document's total is always worked out from its sealed lines. The store's own columns are never trusted for money.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Reading {

	/* ------------------------------------------------------------------ opening one document */

	/**
	 * A document from the store, for someone who may see it: [ row, body, payments ]. Ends the request for anyone else
	 * ("not found", never "not yours") and when what decides it could not be read just now (which says so).
	 */
	private static function open_doc( int $uid, string $id ): array {
		if ( ! preg_match( self::ID_RE, $id ) ) {
			self::not_found();
		}
		$r      = self::must( ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) ) );
		$row    = is_array( $r['doc'] ?? null ) ? $r['doc'] : array();
		$linked = self::is_linked_row( $row );
		$body   = ZEST_Docs_Gate::unseal( (string) ( $r['body'] ?? '' ) );
		// The desk's own rule. A linked record is decided below, by the document it stands for: "sees every document" is not enough.
		if ( ! $linked && ! self::sees_all( $uid ) && (int) ( $row['created_by'] ?? 0 ) !== $uid
			&& ! ( $uid > 0 && self::for_now( $id, is_array( $body ) ? $body : array() ) === $uid ) ) {
			self::not_found();
		}
		if ( ! is_array( $body ) ) {
			if ( $linked ) {
				self::not_found();
			}
			self::log( 'a document\'s body could not be opened (' . $id . '). Is the sealing key the one it was locked with?' );
			self::fail( __( 'This document could not be opened on this site. An administrator needs to check the desk\'s sealing key.', 'zorderz' ) );
		}
		if ( $linked ) {
			$old = class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
			if ( null === $old || (string) $old['kind'] !== (string) ( $row['kind'] ?? '' ) ) {
				self::not_found();
			}
			$see = self::sees_linked( $uid, $old );
		} else {
			$see = self::sees_origin( $uid, $row, $body );
		}
		if ( null === $see ) {
			self::read_failed();
		}
		if ( ! $see ) {
			self::not_found();
		}
		return array( $row, $body, is_array( $r['pays'] ?? null ) ? $r['pays'] : array() );
	}

	/**
	 * Can this document still be changed here? Only while it waits for the billing system, is not void, and was never on
	 * the "check by hand" list: one that may already be there must not change under it (the store refuses too). A linked
	 * record is the billing system's own document: never.
	 */
	private static function editable( array $row ): bool {
		return self::waits_here( $row ) && ! self::unsettled( (string) ( $row['id'] ?? '' ) );
	}

	/** As far as the store says: does it wait here, and was it never elsewhere? */
	private static function waits_here( array $row ): bool {
		return 'waiting' === ( $row['fb_state'] ?? '' ) && 'void' !== ( $row['status'] ?? '' ) && empty( $row['fb_checked'] ) && ! self::is_linked_row( $row );
	}

	/** Was this document or payment sent to the billing system a moment ago, and its answer lost? Until the line has found out, nobody changes it: it may be there as it was. */
	private static function unsettled( string $id ): bool {
		return is_callable( array( 'ZEST_Desk_Catchup', 'is_unsure' ) ) && ZEST_Desk_Catchup::is_unsure( $id );
	}

	/**
	 * Has the customer approved this estimate on its page? Then it is never changed here again: what they approved is what
	 * counts (the store refuses an edit too). It can still be voided: an approval obliges nobody to do the work.
	 */
	private static function approved( array $row ): bool {
		return 'estimate' === ( $row['kind'] ?? '' ) && '' !== (string) ( $row['approved_at'] ?? '' );
	}

	/**
	 * Why this person cannot change this document here: 'approved' (by the customer), 'locked' (in the billing system, or it
	 * may be; or void), 'others' (it can be changed, but not by them: not its maker, nor one who sees everything), '' (they can).
	 */
	private static function why_not_changed( int $uid, array $row ): string {
		if ( self::approved( $row ) ) {
			return 'approved';
		}
		if ( ! self::editable( $row ) ) {
			return 'locked';
		}
		return self::sees_all( $uid ) || (int) ( $row['created_by'] ?? 0 ) === $uid ? '' : 'others';
	}

	/** For 'others': the maker's name, while they may still use the desk (only then can they change it); else ''. */
	private static function maker_for_end( string $why, array $row ): string {
		$maker = (int) ( $row['created_by'] ?? 0 );
		return 'others' === $why && self::may_use( $maker ) ? self::mb_cut( self::name_of( $maker ), 60 ) : '';
	}

	/* ------------------------------------------------------------------ what the customer did */

	/**
	 * What the customer did with the document's link, as the store counted it: `opened` (the link was followed), `viewed` (its
	 * page loaded), `engaged` (it was scrolled through), each first, last and how often; `state` '' (no link) | on | expired,
	 * `until` when it stops, `since` when it was made; `next`: would the next email carry a link.
	 */
	private static function customer_view( array $row ): array {
		$seen = static function ( string $k ) use ( $row ): array {
			return array(
				'first' => (string) ( $row[ $k . '_first' ] ?? '' ),
				'last'  => (string) ( $row[ $k . '_last' ] ?? '' ),
				'count' => max( 0, (int) ( $row[ $k . '_count' ] ?? 0 ) ),
			);
		};
		$void  = 'void' === ( $row['status'] ?? '' );
		$link  = '' !== (string) ( $row['view_at'] ?? '' );
		$until = $link && class_exists( 'ZEST_Desk_View' ) ? (int) ZEST_Desk_View::link_until( $row ) : 0;
		return array(
			'link'    => $link,
			'since'   => (string) ( $row['view_at'] ?? '' ),
			'state'   => ! $link || $void ? '' : ( $until > 0 && time() >= $until ? 'expired' : 'on' ),
			'until'   => $until > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $until ) : '',
			'next'    => ! $void && self::can_link( (string) ( $row['kind'] ?? '' ) ),
			'opened'  => $seen( 'opened' ),
			'viewed'  => $seen( 'viewed' ),
			'engaged' => $seen( 'engaged' ),
		);
	}

	/** The customer's approval and where it stands in the billing system, with what they did with the link. */
	private static function approval_fields( array $row ): array {
		$acc = (string) ( $row['fb_accept'] ?? '' );
		return array(
			'approved_at'      => self::approved( $row ) ? (string) $row['approved_at'] : '',
			'fb_accept'        => in_array( $acc, array( 'waiting', 'done', 'failed' ), true ) ? $acc : '',
			'customer_view'    => self::customer_view( $row ),
			// the estimate changed in the billing system after its customer approved it: marked accepted nowhere by the desk
			'approved_changed' => self::approved( $row ) && 'changed_since' === (string) ( $row['fb_note'] ?? '' ) && in_array( $acc, array( 'failed', 'done' ), true ),
		);
	}

	/* ------------------------------------------------------------------ the screens' shape of a document */

	/** One line of a sealed body with its amount: what the line says, or for a linked record the amount it came with. */
	private static function line_out( array $ln, bool $linked ): array {
		$rate = (int) ( $ln['rate_cents'] ?? 0 );
		$amt  = $linked && isset( $ln['amount_cents'] ) ? (int) $ln['amount_cents'] : (int) ZEST_Docs_Gate::line_cents( (string) ( $ln['qty'] ?? '1' ), $rate );
		return array( array(
			'name'        => (string) ( $ln['name'] ?? '' ),
			'description' => (string) ( $ln['description'] ?? '' ),
			'qty'         => (string) ( $ln['qty'] ?? '1' ),
			'rate'        => ZEST_Docs_Gate::money( $rate ),
			'amount'      => ZEST_Docs_Gate::money( $amt ),
		), $amt );
	}

	/** One payment as the team sees it. */
	private static function pay_out( int $uid, array $p ): array {
		$sealed = ZEST_Docs_Gate::unseal( (string) ( $p['sealed'] ?? '' ) );
		$sealed = is_array( $sealed ) ? $sealed : array();
		return array(
			'id'       => (string) ( $p['id'] ?? '' ),
			'amount'   => ZEST_Docs_Gate::money( (int) ( $p['amount_cents'] ?? 0 ) ),
			'paid_on'  => (string) ( $p['paid_on'] ?? '' ),
			'method'   => (string) ( $p['method'] ?? '' ),
			'check_no' => (string) ( $sealed['check_no'] ?? '' ),
			'note'     => (string) ( $sealed['note'] ?? '' ),
			'by'       => (string) ( $sealed['by_name'] ?? self::name_of( (int) ( $p['created_by'] ?? 0 ) ) ),
			'fb_state' => (string) ( $p['fb_state'] ?? '' ),
			'void'     => ! empty( $p['void'] ),
			// the page shows Void only where the server would allow it
			'can_void' => empty( $p['void'] ) && 'waiting' === ( $p['fb_state'] ?? '' ) && empty( $p['fb_checked'] ) && ! self::unsettled( (string) ( $p['id'] ?? '' ) )
				&& ( self::is_admin( $uid ) || (int) ( $p['created_by'] ?? 0 ) === $uid ),
		);
	}

	/**
	 * A document's money in minor units: [ subtotal, total, paid, due, discount, tax, paid_before, paid_here ]. A linked
	 * invoice shows the billing system's own figures: its total with its tax and discount, what was paid there before it
	 * came onto the desk, and what it said was owing less what was recorded here. $added: the tax on top of the lines
	 * (ZEST_Tax), for a document that is not one of those.
	 */
	private static function money_of( string $kind, int $sub, int $paid_here, ?array $old, bool $has_lines, int $added = 0 ): array {
		$inv  = 'invoice' === $kind;
		$here = $inv ? $paid_here : 0;
		if ( null === $old || ! $inv ) {
			return array( $sub, $sub + $added, $here, max( 0, $sub + $added - $here ), 0, $added, 0, $here );
		}
		$total  = (int) ( $old['amount_cents'] ?? $sub );
		$disc   = $has_lines ? max( 0, (int) ( $old['discount_cents'] ?? 0 ) ) : 0;
		$tax    = $has_lines ? $total - $sub + $disc : 0;   // no lines on the site: nothing is worked out from lines it does not have
		$before = max( 0, (int) ( $old['paid_before_cents'] ?? 0 ) );
		$due    = max( 0, max( 0, (int) ( $old['outstanding_cents'] ?? 0 ) ) - $here );
		return array( $sub, $total, $before + $here, $due, $disc, $tax, $before, $here );
	}

	/**
	 * A document for the screens: { doc, paper, print }. $team false: for its customer (no team field at all: nobody's name,
	 * no note, no "for" list). `paper` is what ZDZ.ui.paper() draws; `print` the document with gate codes cut.
	 */
	private static function shape( int $uid, array $row, array $body, array $pays, bool $team = true ): array {
		$has_old = class_exists( 'ZEST_Desk_Old' );
		$body    = $has_old ? ZEST_Desk_Old::view_body( $body ) : $body;   // a linked record's customer and lines
		$view    = ! empty( $row['_old_view'] );                           // the billing system's document itself, not on the desk yet
		$old     = $has_old && ( $view || self::is_linked_row( $row ) ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
		$linked  = null !== $old;
		$kind    = 'invoice' === ( $row['kind'] ?? '' ) ? 'invoice' : 'estimate';
		$cust    = is_array( $body['customer'] ?? null ) ? $body['customer'] : array();
		$mine    = (int) ( $row['created_by'] ?? 0 ) === $uid;

		$lines = array();
		$sub   = 0;
		foreach ( (array) ( $body['lines'] ?? array() ) as $ln ) {
			list( $l, $amt ) = self::line_out( is_array( $ln ) ? $ln : array(), $linked );
			$lines[]         = $l;
			$sub            += $amt;
		}
		$taxes = class_exists( 'ZEST_Tax' ) && ! ( $linked && 'invoice' === $kind ) ? ZEST_Tax::rows( array_filter( (array) ( $body['lines'] ?? array() ), 'is_array' ) ) : array( 'rows' => array(), 'added' => 0 );
		if ( ! $linked && isset( $row['total_cents'] ) && (int) $row['total_cents'] !== $sub + $taxes['added'] ) {
			self::log( self::safe_number( (string) ( $row['number'] ?? '' ) ) . ': the store\'s total differs from its lines; the lines\' total is shown.' );
		}
		$here  = 0;
		$plist = array();
		foreach ( $pays as $p ) {
			$plist[] = self::pay_out( $uid, $p );
			$here   += empty( $p['void'] ) ? (int) ( $p['amount_cents'] ?? 0 ) : 0;
		}
		list( $sub, $total, $paid, $due, $disc, $tax, $before, $here ) = self::money_of( $kind, $sub, $here, $old, (bool) $lines, $taxes['added'] );

		$customer = self::customer_of( $cust );
		if ( ! $team ) {
			unset( $customer['note'], $customer['fax'] );
		}
		$doc = array(
			'id'            => (string) ( $row['id'] ?? '' ),
			'kind'          => $kind,
			'number'        => $linked ? (string) ( $old['number'] ?? '' ) : self::number_shown( $row, $body ),
			'linked'        => $linked,
			'temporary'     => self::temporary( $linked ) && ! self::of_estimates( $body ),   // (one number for people: the one the list and the email have)
			'version'       => (int) ( $row['version'] ?? 1 ),
			'status'        => (string) ( $row['status'] ?? '' ),
			'fb_state'      => (string) ( $row['fb_state'] ?? '' ),
			'fb_number'     => (string) ( $row['fb_number'] ?? '' ),
			'editable'      => self::editable( $row ) && ! self::approved( $row ) && ( self::sees_all( $uid ) || $mine ) && ! self::of_estimates( $body ),
			'customer'      => $customer,
			'lines'         => $lines,
			'notes'         => (string) ( $body['notes'] ?? '' ),
			'terms'         => (string) ( $body['terms'] ?? '' ),
			'reference'     => (string) ( $body['reference'] ?? '' ),
			'issued'        => (string) ( $body['issued'] ?? '' ),
			'due_date'      => 'invoice' === $kind ? self::due_of( $body ) : '',
			'totals'        => array(
				'subtotal'    => ZEST_Docs_Gate::money( $sub ),
				'total'       => ZEST_Docs_Gate::money( $total ),
				'paid'        => ZEST_Docs_Gate::money( $paid ),
				'due'         => ZEST_Docs_Gate::money( $due ),
				'discount'    => ZEST_Docs_Gate::money( $disc ),
				'tax'         => ZEST_Docs_Gate::money( $tax ),
				'paid_before' => ZEST_Docs_Gate::money( $before ),
				'paid_here'   => ZEST_Docs_Gate::money( $here ),
			) + ( $taxes['rows'] ? array( 'taxes' => self::tax_lines( $taxes['rows'] ) ) : array() ),
			'pays'          => $plist,
			'emailed_at'    => (string) ( $row['emailed_at'] ?? '' ),
			'emailed_count' => (int) ( $row['emailed_count'] ?? 0 ),
			'from_number'   => (string) ( $body['from_number'] ?? '' ),
			'from_fb'       => (string) ( $body['from_fb'] ?? '' ),
			'can_void'      => self::editable( $row ) && $paid <= 0 && ( self::is_admin( $uid ) || $mine ) && ! self::of_estimates( $body ),   // never one with live payments
		) + self::approval_fields( $row );
		if ( $team ) {
			$doc = self::team_fields( $uid, $row, $body, $pays, $doc, $old, array( $paid, $due ) );
		}
		return array( 'doc' => $doc, 'paper' => self::paper( $doc ), 'print' => self::cut_doc( $doc ) );
	}

	/** Each tax of a document as its paper has it: [ { label, amount } ]. */
	private static function tax_lines( array $rows ): array {
		return array_map( static function ( $r ) {
			return array( 'label' => ZEST_Tax::label( $r, self::dollars( ZEST_Docs_Gate::money( $r['net'] ) ) ), 'amount' => ZEST_Docs_Gate::money( $r['tax'] ) );
		}, $rows );
	}

	/** What only the team sees of a document, added to $doc. $old: the billing system's document a linked record stands for. */
	private static function team_fields( int $uid, array $row, array $body, array $pays, array $doc, ?array $old, array $paid_due ): array {
		$view = ! empty( $row['_old_view'] );
		$void = 'void' === ( $row['status'] ?? '' );
		$inv  = 'invoice' === $doc['kind'];
		if ( ! $view ) {
			// "the next email carries a link" only where the next email would go at all
			$cv            = &$doc['customer_view'];
			$cv['next']    = $cv['next'] && ! ( null !== $old ? self::old_refused( $uid, $row, $body, $old ) : self::locked_refused( $row, $body ) );
			$cv['can_off'] = 'on' === $cv['state'] && ! $void && self::may_turn_off( $uid, $row );
			unset( $cv );
			if ( $inv && ! $void ) {
				$b = self::balance( $row, $body, $pays );
				$doc['customer_balance'] = array(
					'state' => $b['state'],
					'due'   => 'unsure' === $b['state'] ? '' : ZEST_Docs_Gate::money( $b['due'] ),
					'why'   => (string) ( $b['why'] ?? '' ),
					'same'  => 'desk' === $b['state'] || ( 'fb' === $b['state'] && array( $b['paid'], $b['due'] ) === $paid_due ),
				);
			}
		}
		$doc['by'] = self::name_of( (int) ( $row['created_by'] ?? 0 ) );
		$has       = $inv || $view ? null : self::billing_invoice_of( $uid, self::billing_estimate_of( $row, $body ) );
		if ( null !== $has ) {
			$doc['fb_invoice'] = $has;   // "Make invoice from this" asks first
		}
		if ( null !== $old ) {
			// The billing system's own document: nobody is credited for it here, so its card names no salesperson.
			if ( 'estimate' === (string) $old['kind'] && ! $view && self::approved( $row ) && method_exists( 'ZEST_Desk_Old', 'approved_changed_of' ) ) {
				$held = ZEST_Desk_Old::approved_changed_of( array( (string) $old['id'] => $row ) );
				if ( isset( $held[ (string) $old['id'] ] ) ) {
					$doc['approved_changed'] = $held[ (string) $old['id'] ];
				}
			}
			$doc['temp_number'] = (string) ( $row['number'] ?? '' );
			$doc['old']         = array(
				'kind'   => (string) $old['kind'],
				'fb_id'  => (string) $old['id'],
				'number' => (string) ( $old['number'] ?? '' ),
				'as_of'  => (string) ( $old['as_of'] ?? '' ),
				'status' => (string) ( $old['status'] ?? '' ),
			);
			$doc += array( 'for' => null, 'for_implied' => null, 'salesperson' => null, 'fb_client' => '' );
			if ( $inv && ! $view && ! $void ) {
				$no            = self::old_pay_no( $uid, $body, $pays );   // would Record payment be refused now, and why
				$doc['pay_no'] = null === $no ? '' : (string) $no['message'];
			}
			return $doc;
		}
		$for = self::for_info( self::for_of( $body ) );
		return $doc + array(
			'for'         => $for,
			// no `for` on it: its maker, whom the billing system would be told instead
			'for_implied' => null === $for ? self::for_info( (int) ( $body['made_by']['id'] ?? ( $row['created_by'] ?? 0 ) ) ) : null,
			'salesperson' => self::salesperson_of( (string) ( $row['id'] ?? '' ), $body['for'] ?? null, $body['made_by'] ?? null ),
			'fb_client'   => (string) ( $body['fb_client'] ?? '' ),
			// can anyone still change it here (its maker, or one who sees everything)?
			'changeable'  => self::editable( $row ) && ! self::approved( $row ) && ! self::of_estimates( $body ),
			// the estimate of Estimates it stands for (0: none): that is where it is changed and taken off the lists
			'est_row'     => self::of_estimates( $body ) ? (int) $body['est']['row'] : 0,
			// whom to ask, for one this person cannot change but its maker can
			'ask_maker'   => self::maker_for_end( self::why_not_changed( $uid, $row ), $row ),
		);
	}

	/** The document with every text its customer reads cut of gate and lockbox codes. */
	private static function cut_doc( array $doc ): array {
		foreach ( array_diff( array_keys( self::CUSTOMER_FIELDS ), array( 'email', 'phone', 'phone_home', 'phone_work', 'fax' ) ) as $k ) {
			if ( array_key_exists( $k, $doc['customer'] ) ) {
				$doc['customer'][ $k ] = self::cut( $doc['customer'][ $k ] );
			}
		}
		foreach ( $doc['lines'] as $i => $l ) {
			$doc['lines'][ $i ]['name']        = self::cut( $l['name'] );
			$doc['lines'][ $i ]['description'] = self::cut( $l['description'] );
		}
		foreach ( array( 'notes', 'terms', 'reference' ) as $k ) {
			$doc[ $k ] = self::cut( $doc[ $k ] ?? '' );
		}
		return $doc;
	}

	/** What ZDZ.ui.paper() draws (zdz-kit.js). */
	private static function paper( array $doc ): array {
		$doc    = self::cut_doc( $doc );
		$t      = $doc['totals'];
		$totals = array(
			'subtotal' => $t['subtotal'],
			'discount' => $doc['linked'] && '0.00' !== $t['discount'] ? $t['discount'] : null,
			'tax'      => $t['tax'],
			'total'    => $t['total'],
		) + ( isset( $t['taxes'] ) ? array( 'taxes' => $t['taxes'] ) : array() );
		if ( 'invoice' === $doc['kind'] ) {
			$totals += array( 'paid' => $t['paid'], 'due' => $t['due'] );
		}
		return array(
			'kind'      => $doc['kind'],
			'number'    => $doc['number'],
			'status'    => '',
			'issued'    => $doc['issued'],
			'due'       => $doc['due_date'],
			'reference' => $doc['reference'],
			'currency'  => self::currency(),
			'billed_to' => self::billed_lines( $doc['customer'] ),
			'ship_to'   => self::ship_lines( $doc['customer'] ),
			'lines'     => $doc['lines'],
			'totals'    => $totals,
			'notes'     => $doc['notes'],
			'terms'     => $doc['terms'],
			'money'     => true,
			'business'  => self::business(),
			'logo'      => self::logo_url(),
			'draft'     => true,
		) + ( class_exists( 'ZEST_Paper_Words' ) && ZEST_Paper_Words::mine() ? array( 'words' => (object) ZEST_Paper_Words::mine() ) : array() );
	}

	/** The business's currency code (Business Profile). */
	private static function currency(): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD';
	}

	/** The lines that hold something. */
	private static function filled( array $lines ): array {
		return array_values( array_filter( $lines, static function ( $l ) {
			return '' !== trim( (string) $l );
		} ) );
	}

	/**
	 * The customer's address as a paper prints it: the name, the company under it (unless it is that name), the street, its
	 * second line, the city line, the country, their own tax number.
	 */
	private static function billed_lines( array $c ): array {
		$flat    = static function ( $s ) {
			return self::lower( (string) preg_replace( '/\s+/u', '', (string) $s ) );
		};
		$company = (string) ( $c['company'] ?? '' );
		return self::filled( array(
			(string) ( $c['name'] ?? '' ),
			$flat( $company ) === $flat( $c['name'] ?? '' ) ? '' : $company,
			(string) ( $c['street'] ?? '' ),
			(string) ( $c['street2'] ?? '' ),
			self::place_line( (string) ( $c['city'] ?? '' ), (string) ( $c['state'] ?? '' ), (string) ( $c['zip'] ?? '' ) ),
			(string) ( $c['country'] ?? '' ),
			class_exists( 'ZEST_Doc_Renderer' ) ? ZEST_Doc_Renderer::tax_no_line( $c['tax_no'] ?? '' ) : '',
		) );
	}

	/** The shipping address's lines, only when it has a street. */
	private static function ship_lines( array $c ): array {
		if ( '' === trim( (string) ( $c['ship_street'] ?? '' ) ) ) {
			return array();
		}
		return self::filled( array(
			(string) $c['ship_street'],
			(string) ( $c['ship_street2'] ?? '' ),
			self::place_line( (string) ( $c['ship_city'] ?? '' ), (string) ( $c['ship_state'] ?? '' ), (string) ( $c['ship_zip'] ?? '' ) ),
			(string) ( $c['ship_country'] ?? '' ),
		) );
	}

	/** "Springfield, ST 00000": the city, the state or region, the postal code. */
	private static function place_line( string $city, string $state, string $zip ): string {
		return trim( $city . ( '' !== $city && '' !== $state ? ', ' : '' ) . $state . ' ' . $zip );
	}

	/* ------------------------------------------------------------------ dates and terms */

	/** A date (YYYY-MM-DD) as the DateTime of its midnight, or null when it is not a real one. */
	private static function real_date( string $ymd ): ?DateTime {
		$d = preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $ymd ) ? DateTime::createFromFormat( '!Y-m-d', $ymd ) : false;
		return $d && $d->format( 'Y-m-d' ) === $ymd ? $d : null;
	}

	/**
	 * The due date a save asked for: '' (none), or a real date on or after the invoice's own and within a year of it. An
	 * estimate has none. Ends the request on anything else.
	 */
	private static function due_checked( string $due, string $kind, string $issued ): string {
		if ( '' === $due ) {
			return '';
		}
		if ( 'invoice' !== $kind ) {
			self::fail( ZEST_Desk_Words::say( 'DUE_NOT_INVOICE' ), 200, 'due_not_invoice' );
		}
		$d = self::real_date( $due );
		$i = self::real_date( $issued );
		$i = $i ? $i : self::real_date( self::day() );
		if ( ! $d || ! $i || $d < $i || (int) $i->diff( $d )->days > 365 ) {
			self::fail( ZEST_Desk_Words::say( 'DUE_INVALID' ), 200, 'due_invalid' );
		}
		return $due;
	}

	/** An invoice body's due date (YYYY-MM-DD), or ''. */
	private static function due_of( array $body ): string {
		$d = (string) ( $body['due'] ?? '' );
		return preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $d ) ? $d : '';
	}

	/** The terms of a document whose terms were left empty. */
	private static function default_terms(): string {
		$t = self::text( (string) get_option( self::DEFAULT_TERMS, '' ), 2000 );
		return '' !== $t ? $t : __( 'Due upon completion', 'zorderz' );
	}

	/** "Due by January 5, 2027" in the business's own date order. */
	private static function due_by( string $ymd ): string {
		/* translators: %s: a date */
		return '' !== $ymd ? sprintf( __( 'Due by %s', 'zorderz' ), self::long_date( $ymd ) ) : '';
	}

	/**
	 * An invoice's terms beside its due date, so the two never say different things: with a due date, terms left empty, or
	 * exactly a default, or exactly "Due by <the date it had>", become "Due by <its date>"; with the due date taken off,
	 * terms exactly "Due by <the date it had>" become the default again. Terms a person typed are never touched, nor an
	 * estimate's.
	 */
	private static function terms_for_due( string $terms, string $kind, string $due_new, string $due_old ): string {
		if ( 'invoice' !== $kind ) {
			return $terms;
		}
		$was = self::due_by( $due_old );
		if ( '' === $due_new ) {
			return '' !== $was && $was === $terms ? self::default_terms() : $terms;
		}
		$ours = array( '', self::default_terms(), 'Due upon completion', __( 'Due upon completion', 'zorderz' ) );
		return in_array( $terms, $ours, true ) || ( '' !== $was && $was === $terms ) ? self::due_by( $due_new ) : $terms;
	}

	/** "January 5, 2027", the day first where the business writes it first; '' when it is not a date. */
	private static function long_date( string $ymd ): string {
		$d = self::real_date( $ymd );
		if ( ! $d ) {
			return '';
		}
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'F j, Y' ) : 'F j, Y';
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, gmmktime( 12, 0, 0, (int) $d->format( 'n' ), (int) $d->format( 'j' ), (int) $d->format( 'Y' ) ), new DateTimeZone( 'UTC' ) ) : $d->format( $f );
	}

	/* ------------------------------------------------------------------ the page's first question */

	/** zest_desk_boot: who I am, what I may do, and what the screen needs before it draws. */
	public static function ajax_boot(): void {
		$uid = self::gate();
		self::answer( array(
			'me'            => array(
				'id'       => $uid,
				'name'     => self::name_of( $uid ),
				'initials' => self::initials_of( $uid ),
				'admin'    => self::is_admin( $uid ),
				'sees_all' => self::sees_all( $uid ),
			),
			'configured'    => ZEST_Docs_Gate::configured(),
			'billing'       => array( 'connected' => self::billing_connected(), 'name' => self::billing_name() ),
			'temporary'     => self::temporary( false ),
			'catchup_on'    => self::billing_connected() && 'on' === get_option( 'zest_desk_catchup', 'off' ),
			'today'         => self::day(),
			'terms_default' => self::default_terms(),
			// the due date a new invoice starts with, once the business said in how many days one is due
			'due_days'      => class_exists( 'ZEST_Doc_Renderer' ) && '' !== (string) get_option( ZEST_Doc_Renderer::DUE_DAYS_OPT, '' ) ? ZEST_Doc_Renderer::due_days() : null,
			'business'      => self::business(),
			'logo'          => self::logo_url(),
			'currency'      => self::currency(),
			// does the business charge a tax: then the editor asks zest_desk_tax what the lines come to
			'tax'           => class_exists( 'ZEST_Tax' ) && ZEST_Tax::on(),
			'limits'        => array( 'rate' => self::money_max( 'line' ), 'total' => self::money_max( 'total' ), 'lines' => self::limit( 'lines' ) ),
			'people'        => self::people_for(),
			'me_for'        => self::person_for( $uid ) ? $uid : 0,
			'earlier'       => class_exists( 'ZEST_Desk_Old' ) && ZEST_Desk_Old::allowed( $uid ),
			'codes'         => self::codes(),
			'pay_methods'   => array_values( array_map( static function ( $m ) {
				return array( 'key' => $m['key'], 'label' => $m['label'], 'number' => $m['number'] );
			}, self::pay_methods() ) ),
			'reference'     => self::reference_rules(),
		) );
	}

	/* ------------------------------------------------------------------ the list */

	/** The store's rows for this list: [ rows, next cursor ]. */
	private static function list_rows( int $uid, array $args ): array {
		if ( self::sees_all( $uid ) ) {
			$r = self::must( ZEST_Docs_Gate::call( 'doc.list', $args + array( 'limit' => self::LIST_ROWS ) ) );
			return array( (array) ( $r['docs'] ?? array() ), is_string( $r['next'] ?? null ) ? $r['next'] : null );
		}
		// Someone who sees only their own: what they made and what is for them. Whom a document is for is sealed, so the store
		// cannot pick those: its pages are read here, a few at a look, and "Load more" goes on from there.
		$keep = array();
		$next = null;
		for ( $page = 0; $page < self::LIST_SCAN_PAGES; $page++ ) {
			$r    = self::must( ZEST_Docs_Gate::call( 'doc.list', $args + array( 'limit' => 200 ) ) );
			$next = is_string( $r['next'] ?? null ) ? $r['next'] : null;
			foreach ( (array) ( $r['docs'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) || '' === (string) ( $row['id'] ?? '' ) ) {
					continue;
				}
				$label = ZEST_Docs_Gate::unseal( (string) ( $row['label'] ?? '' ) );
				if ( (int) ( $row['created_by'] ?? 0 ) !== $uid && self::for_now( (string) $row['id'], is_array( $label ) ? $label : array() ) !== $uid ) {
					continue;
				}
				$keep[] = $row;
				if ( count( $keep ) >= self::LIST_ROWS ) {
					return array( $keep, (string) ( $row['updated_at'] ?? '' ) . '|' . (string) $row['id'] );   // the store's own cursor
				}
			}
			if ( null === $next ) {
				break;
			}
			$args['before'] = $next;
		}
		return array( $keep, $next );
	}

	/** zest_desk_list: documents, newest change first; `unchecked`: how many could not be checked for this person just now. */
	public static function ajax_list(): void {
		$uid  = self::gate();
		$kind = self::arg( 'kind', 10 );
		$args = array();
		if ( in_array( $kind, array( 'estimate', 'invoice' ), true ) ) {
			$args['kind'] = $kind;
		}
		if ( '1' === self::arg( 'mine', 1 ) && self::sees_all( $uid ) ) {
			$args['created_by'] = $uid;
		}
		$before = self::arg( 'before', 120 );
		if ( '' !== $before ) {
			$args['before'] = $before;
		}
		list( $rows, $next ) = self::list_rows( $uid, $args );
		$docs      = array();
		$held      = array();   // approved linked estimates: their id in the billing system => [ index in $docs, row ]
		$unchecked = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || '' === (string) ( $row['id'] ?? '' ) ) {
				continue;
			}
			$label = ZEST_Docs_Gate::unseal( (string) ( $row['label'] ?? '' ) );
			$label = is_array( $label ) ? $label : array();
			$old   = null;
			if ( self::is_linked_row( $row ) ) {
				$old = class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::old_of_label( $label ) : null;
				if ( null === $old || (string) $old['kind'] !== (string) ( $row['kind'] ?? '' ) ) {
					continue;
				}
				$see = self::sees_linked( $uid, $old );
			} else {
				$see = self::sees_origin( $uid, $row, $label );
			}
			if ( null === $see ) {
				$unchecked++;   // never a silent gap
			}
			if ( ! $see ) {
				continue;
			}
			$docs[] = self::list_row( $row, $label, $old );
			if ( null !== $old && 'estimate' === (string) $old['kind'] && self::approved( $row ) ) {
				$held[ (string) $old['id'] ] = array( count( $docs ) - 1, $row );
			}
		}
		if ( $held && method_exists( 'ZEST_Desk_Old', 'approved_changed_of' ) ) {
			foreach ( ZEST_Desk_Old::approved_changed_of( array_map( static function ( $h ) {
				return $h[1];
			}, $held ) ) as $fb_id => $changed ) {
				if ( isset( $held[ $fb_id ] ) ) {
					$docs[ $held[ $fb_id ][0] ]['approved_changed'] = $changed;
				}
			}
		}
		self::answer( array( 'docs' => $docs, 'next' => $next, 'unchecked' => $unchecked ) );
	}

	/**
	 * One row of the list, from the store's row and its opened label. $old: the document a linked record stands for; the store
	 * holds a linked invoice at what was owed when it came, so its whole total and what was paid before come from the label.
	 */
	private static function list_row( array $row, array $label, ?array $old ): array {
		$total = (int) ( $row['total_cents'] ?? 0 );
		$paid  = (int) ( $row['paid_cents'] ?? 0 );
		$due   = max( 0, $total - $paid );
		$whole = null === $old || 'invoice' !== ( $row['kind'] ?? '' ) || isset( $old['total'], $old['before'] );
		if ( null !== $old && isset( $old['total'], $old['before'] ) ) {
			$total = (int) $old['total'];
			$paid += (int) $old['before'];
		}
		$for   = self::for_of( $label );
		return array(
			'id'          => (string) ( $row['id'] ?? '' ),
			'kind'        => (string) ( $row['kind'] ?? '' ),
			'number'      => null !== $old && '' !== (string) ( $old['number'] ?? '' ) ? (string) $old['number'] : (string) ( $row['number'] ?? '' ),
			'linked'      => null !== $old,
			'status'      => (string) ( $row['status'] ?? '' ),
			'customer'    => (string) ( $label['name'] ?? '' ),
			'email'       => (string) ( $label['email'] ?? '' ),
			'total'       => ZEST_Docs_Gate::money( $total ),
			'paid'        => ZEST_Docs_Gate::money( $paid ),
			'due'         => ZEST_Docs_Gate::money( $due ),
			'total_owed'  => ! $whole,   // only what was owed is known of it: the screen says so
			'created_at'  => (string) ( $row['created_at'] ?? '' ),
			'by'          => self::name_of( (int) ( $row['created_by'] ?? 0 ) ),
			'emailed_at'  => (string) ( $row['emailed_at'] ?? '' ),
			'fb_state'    => (string) ( $row['fb_state'] ?? '' ),
			'fb_number'   => (string) ( $row['fb_number'] ?? '' ),
			'for'         => null !== $old ? null : self::for_info( $for ),
			'due_date'    => 'invoice' === ( $row['kind'] ?? '' ) ? self::due_of( $label ) : '',
			'salesperson' => null !== $old ? null : self::salesperson_of( (string) ( $row['id'] ?? '' ), $for > 0 ? array( 'uid' => $for ) : null, array( 'id' => (int) ( $row['created_by'] ?? 0 ) ) ),
		) + self::approval_fields( $row );
	}

	/**
	 * The desk's invoices for another screen's list of invoices (Estimates' Invoices tab), as this person may see them here:
	 *
	 *   state      'none' the desk was never on; 'closed' it is off now, or not for this person; 'unread' the store did not
	 *              answer; 'read' the rows are here
	 *   rows       the desk's own that are not void: { id, number, customer, sp, issued, due, sent, total, paid, owed (minor
	 *              units), fb_id, fb_number, fb_at (unix, 0: not there yet) }
	 *   paid_here  billing id => what the desk knows was paid on an invoice of the billing system that was paid on here
	 *   more       there are more than were read; unchecked: how many could not be checked for this person just now
	 *
	 * Never ends the request.
	 */
	public static function invoices_for( int $uid ): array {
		$out = array( 'state' => 'none', 'rows' => array(), 'paid_here' => array(), 'more' => false, 'unchecked' => 0 );
		if ( ! self::links_live() ) {
			return $out;
		}
		$out['state'] = 'closed';
		if ( ! self::may_use( $uid ) ) {
			return $out;
		}
		$all  = self::sees_all( $uid );
		$args = array( 'kind' => 'invoice', 'limit' => 200 );
		for ( $page = 0; $page < self::LIST_SCAN_PAGES; $page++ ) {
			$r = ZEST_Docs_Gate::call( 'doc.list', $args );
			if ( empty( $r['ok'] ) ) {
				return array( 'state' => 'unread', 'rows' => array(), 'paid_here' => array() ) + $out;   // a part of them would read as all of them
			}
			foreach ( (array) ( $r['result']['docs'] ?? array() ) as $row ) {
				self::invoice_for( $uid, $all, is_array( $row ) ? $row : array(), $out );
			}
			$next = $r['result']['next'] ?? null;
			if ( ! is_string( $next ) || '' === $next ) {
				$out['state'] = 'read';
				return $out;
			}
			$args['before'] = $next;
		}
		$out['state'] = 'read';
		$out['more']  = true;
		return $out;
	}

	/** One store row of invoices_for(), put where it belongs in $out. */
	private static function invoice_for( int $uid, bool $all, array $row, array &$out ): void {
		$id = (string) ( $row['id'] ?? '' );
		if ( '' === $id || 'invoice' !== ( $row['kind'] ?? '' ) || 'void' === ( $row['status'] ?? '' ) ) {
			return;
		}
		$label = ZEST_Docs_Gate::unseal( (string) ( $row['label'] ?? '' ) );
		$label = is_array( $label ) ? $label : array();
		if ( self::is_linked_row( $row ) ) {   // the billing system's own invoice: its row is in that list already
			$old  = class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::old_of_label( $label ) : null;
			$here = (int) ( $row['paid_cents'] ?? 0 );
			if ( null !== $old && 'invoice' === $old['kind'] && isset( $old['before'] ) && $here > 0 ) {
				$out['paid_here'][ (string) $old['id'] ] = (int) $old['before'] + $here;
			}
			return;
		}
		if ( ! $all && (int) ( $row['created_by'] ?? 0 ) !== $uid && self::for_now( $id, $label ) !== $uid ) {
			return;
		}
		$see = self::sees_origin( $uid, $row, $label );
		if ( null === $see ) {
			$out['unchecked']++;
		}
		if ( ! $see ) {
			return;
		}
		$l     = self::list_row( $row, $label, null );
		$made  = strtotime( (string) $l['created_at'] );
		$at    = 'done' === (string) ( $row['fb_state'] ?? '' ) ? strtotime( (string) ( $row['fb_at'] ?? '' ) ) : false;
		$total = (int) ( $row['total_cents'] ?? 0 );
		$paid  = (int) ( $row['paid_cents'] ?? 0 );

		$out['rows'][] = array(
			'id'        => $id,
			'number'    => (string) $l['number'],
			'customer'  => (string) $l['customer'],
			'sp'        => (string) ( $l['salesperson']['initials'] ?? '' ),
			'issued'    => false === $made ? '' : ( function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', $made ) : gmdate( 'Y-m-d', $made ) ),
			'due'       => (string) $l['due_date'],
			'sent'      => 'emailed' === (string) ( $row['status'] ?? '' ) || '' !== (string) ( $row['emailed_at'] ?? '' ) || $paid > 0,
			'total'     => $total,
			'paid'      => $paid,
			'owed'      => max( 0, $total - $paid ),
			'fb_id'     => 'done' === (string) ( $row['fb_state'] ?? '' ) ? (string) ( $row['fb_id'] ?? '' ) : '',
			'fb_number' => (string) ( $row['fb_number'] ?? '' ),
			'fb_at'     => false === $at ? 0 : (int) $at,
		);
	}

	/* ------------------------------------------------------------------ one document */

	/** zest_desk_get: the document, its paper, and (for the team only) what the deposit limit and the payment schedule say of it. */
	public static function ajax_get(): void {
		$uid                       = self::gate();
		list( $row, $body, $pays ) = self::open_doc( $uid, self::arg( 'id', 40 ) );
		$out                       = self::shape( $uid, $row, $body, $pays );
		$out['deposit']            = null;
		if ( ! self::is_linked_row( $row ) ) {
			list( $job, $estimate ) = self::job_of_stored( $row, $body );
			$out['deposit']         = self::deposit_answer( 'invoice' === ( $row['kind'] ?? '' ) ? 'invoice' : 'estimate', (string) ( $row['number'] ?? '' ), $body, $job, $estimate );
		}
		$out['schedule'] = self::schedule_view( $row, $body, $uid );
		self::answer( $out );
	}
}
