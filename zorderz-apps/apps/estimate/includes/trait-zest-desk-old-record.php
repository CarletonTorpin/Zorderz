<?php
/**
 * ZEST_Desk_Old_Record - the desk's own record of an older document: its number, its sealed body, how it is made, and
 * what the screens say of it.
 *
 * ONE RECORD. The number is worked out from the document's kind and id (linked_number()), so asking twice asks for the same
 * number, and the store takes a number once. A whole-number id up to linked_number()'s range has a number no other such id
 * has; any other id gets one worked out from its hash, and the record found under a number is this document's only when its
 * sealed body names this very document. The number's month part is one no calendar has, so it is never a day's own number.
 *
 * DONE BEFORE ANYTHING ELSE. link() makes the record and marks it done with the billing system's own id in one request,
 * before any email or payment: the desk's line to the billing system never has it to create.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Old_Record {

	/* ================================================================== the number */

	/**
	 * The desk's number for an older document: DESK-E- or DESK-I-, four digits whose month part is 13-99 or 00, four
	 * letters. One whose letters would read as an access code ("...-GATE") takes the document's other form. '' when it has
	 * no number.
	 */
	public static function linked_number( string $kind, string $id ): string {
		foreach ( self::forms( $kind, $id ) as $n ) {
			if ( ! ZEST_Docs_Gate::looks_like_code( $n ) ) {
				return $n;
			}
		}
		return '';
	}

	/**
	 * Both numbers a document's record can have, the one linked_number() issues first; [] for what is not a document's id.
	 * Whoever looks a record up tries both: what reads as an access code can change, and a record made under either is this
	 * document's when its body names it.
	 */
	public static function linked_numbers( string $kind, string $id ): array {
		$all = self::forms( $kind, $id );
		$one = $all ? self::linked_number( $kind, $id ) : '';
		return '' !== $one && $one === $all[1] ? array_reverse( $all ) : $all;
	}

	/** The two forms of a document's number: months 13-56, and months 57-99 and 00 with other letters. */
	private static function forms( string $kind, string $id ): array {
		if ( ! in_array( $kind, array( 'estimate', 'invoice' ), true ) || ! class_exists( 'ZEST_Desk' ) || ! ZEST_Desk::fb_id_ok( $id ) ) {
			return array();
		}
		$all = self::SPAN * self::LETTERS;
		if ( 1 === preg_match( '/^[1-9]\d{0,11}\z/', $id ) && (int) $id <= $all ) {
			$y = ( ( (int) $id - 1 ) * self::MULT ) % $all;   // one-to-one: MULT shares no factor with the range
		} else {
			$y = (int) hexdec( substr( hash( 'sha256', $kind . '|' . $id ), 0, 14 ) ) % $all;
		}
		$letter = 'invoice' === $kind ? 'I' : 'E';
		return array( self::form( $letter, 0, $y % self::SPAN, intdiv( $y, self::SPAN ) ), self::form( $letter, 1, $y % self::SPAN, intdiv( $y, self::SPAN ) ) );
	}

	private static function form( string $letter, int $range, int $day, int $tail ): string {
		$months = 0 === $range ? range( 13, 56 ) : array_merge( range( 57, 99 ), array( 0 ) );
		$abc    = ZEST_Docs_Gate::ALPHABET;
		$base   = strlen( $abc );
		$out    = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$x    = $tail % $base;
			$tail = intdiv( $tail, $base );
			$out .= $abc[ 0 === $range ? $x : ( $x * 7 + 3 ) % $base ];   // 7 shares no factor with 31: one-to-one
		}
		return sprintf( 'DESK-%s-%02d%02d-%s', $letter, $months[ intdiv( $day, 100 ) ], $day % 100, $out );
	}

	/** Is this the number of an older document's record? By itself: a day's own number never has such a month. */
	public static function is_linked_number( string $number ): bool {
		return ZEST_Docs_Gate::is_temp_number( $number ) && ( '00' === substr( $number, 7, 2 ) || (int) substr( $number, 7, 2 ) >= 13 );
	}

	/* ================================================================== the body */

	/** The billing system's document a record stands for, from its sealed body: { kind, id, number, ... }; null for none. */
	public static function old_of_body( array $body ): ?array {
		$o = is_array( $body['old_fb'] ?? null ) ? $body['old_fb'] : array();
		return in_array( $o['kind'] ?? '', array( 'estimate', 'invoice' ), true ) && ZEST_Desk::fb_id_ok( $o['id'] ?? '' ) ? array( 'id' => (string) $o['id'] ) + $o : null;
	}

	/** The same from the sealed label of a list's row: { kind, id, number }, an invoice's with its whole `total` and what was paid `before` it came (minor units); null for none. */
	public static function old_of_label( array $label ): ?array {
		$o = is_array( $label['old'] ?? null ) ? $label['old'] : array();
		if ( ! in_array( $o['k'] ?? '', array( 'e', 'i' ), true ) || ! ZEST_Desk::fb_id_ok( $o['id'] ?? '' ) ) {
			return null;
		}
		$out = array( 'kind' => 'e' === $o['k'] ? 'estimate' : 'invoice', 'id' => (string) $o['id'], 'number' => (string) ( $o['n'] ?? '' ) );
		return is_int( $o['t'] ?? null ) && is_int( $o['p'] ?? null ) ? $out + array( 'total' => max( 0, $o['t'] ), 'before' => max( 0, $o['p'] ) ) : $out;
	}

	/**
	 * A sealed body as the desk draws it. An older document's customer and lines are kept apart (old_customer, old_lines),
	 * so whatever reads a body without knowing about older documents finds no customer and no lines to send anywhere.
	 */
	public static function view_body( array $body ): array {
		if ( null === self::old_of_body( $body ) ) {
			return $body;
		}
		foreach ( array( 'customer', 'lines' ) as $k ) {
			$body[ $k ] = is_array( $body[ 'old_' . $k ] ?? null ) ? $body[ 'old_' . $k ] : (array) ( $body[ $k ] ?? array() );
		}
		return $body;
	}

	/**
	 * The body of an older document's record (and what the desk draws one from before it has a record: $number ''): the
	 * customer with the address it goes to, the lines with the billing system's own amounts, and old_fb: which document it
	 * is, with its figures as of the copy. It is for nobody (`for` uid 0): an older document credits no one here.
	 */
	public static function body_of( int $uid, array $d, string $email, string $number ): array {
		$body = array(
			'v'            => 1,
			'kind'         => (string) $d['kind'],
			'number'       => $number,
			'issued'       => (string) $d['issued'],
			'customer'     => array(),
			'lines'        => array(),
			'old_customer' => array( 'email' => $email ) + (array) $d['customer'],
			'old_lines'    => array_values( (array) $d['lines'] ),
			'notes'        => (string) $d['notes'],
			'terms'        => (string) $d['terms'],
			'reference'    => (string) $d['reference'],
			'made_by'      => array( 'id' => $uid, 'name' => ZEST_Desk::person_name( $uid ) ),
			'for'          => array( 'uid' => 0 ),
			'old_fb'       => array(
				'kind'              => (string) $d['kind'],
				'id'                => (string) $d['fb_id'],
				'number'            => (string) $d['number'],
				'client_id'         => (string) $d['client_id'],
				'status'            => (string) $d['status'],
				'as_of'             => (string) $d['as_of'],
				'source'            => (string) $d['source'],
				'amount_cents'      => (int) $d['amount_cents'],
				'subtotal_cents'    => (int) $d['subtotal_cents'],
				'discount_cents'    => (int) ( $d['discount_cents'] ?? 0 ),
				'paid_before_cents' => (int) $d['paid_cents'],
				'outstanding_cents' => (int) $d['outstanding_cents'],
				'estimate_id'       => (string) $d['estimate_id'],
			),
		);
		if ( '' !== (string) $d['due'] ) {
			$body['due'] = (string) $d['due'];
		}
		return $body;
	}

	/**
	 * doc.create's arguments for a new record: an estimate's total, or what an invoice still owed (payments never pass it);
	 * null when it can't be sealed. The label carries an invoice's whole total and what was paid of it before (`t`, `p`): the
	 * store's own total is only what was owed, and the desk's list says both as the opened document does.
	 */
	private static function create_args( int $uid, array $d, string $number, string $email ): ?array {
		$inv   = 'invoice' === $d['kind'];
		$body  = self::body_of( $uid, $d, $email, $number );
		$label = array(
			'name'  => self::clip( (string) $body['old_customer']['name'], 200 ),
			'email' => $email,
			'old'   => array( 'k' => $inv ? 'i' : 'e', 'id' => (string) $d['fb_id'], 'n' => (string) $d['number'] ) + ( $inv ? array( 't' => (int) $d['amount_cents'], 'p' => (int) $d['paid_cents'] ) : array() ),
		);
		if ( isset( $body['due'] ) ) {
			$label['due'] = $body['due'];
		}
		$sealed = array( ZEST_Docs_Gate::seal( $label ), ZEST_Docs_Gate::seal( $body ) );
		if ( in_array( '', $sealed, true ) ) {
			return null;
		}
		$total = (int) $d[ $inv ? 'outstanding_cents' : 'amount_cents' ];
		return array( 'kind' => (string) $d['kind'], 'number' => $number, 'total_cents' => max( 0, $total ), 'label' => $sealed[0], 'body' => $sealed[1], 'created_by' => $uid );
	}

	/** The billing system's number as the store takes one, or ''. */
	public static function fb_number_ok( string $n ): string {
		return ZEST_Desk::fb_number_ok( $n ) ? $n : '';
	}

	/* ================================================================== one record per document */

	/** A refusal of link()'s: the store's own code and words, or these. */
	private static function no_link( array $answer, string $key = 'UNSURE' ): array {
		return array( 'ok' => false, 'code' => (string) ( $answer['error'] ?? 'unsure' ), 'message' => (string) ( $answer['message'] ?? self::say( $key ) ) );
	}

	/** The store's row under this number: [ row or null, its refusal or null ]. "Not found" is no refusal. */
	private static function find( string $number ): array {
		$f = ZEST_Docs_Gate::call( 'doc.find', array( 'number' => $number ) );
		if ( empty( $f['ok'] ) ) {
			return array( null, 'not_found' === ( $f['error'] ?? '' ) ? null : $f );
		}
		return array( is_array( $f['result']['doc'] ?? null ) ? $f['result']['doc'] : null, null );
	}

	/**
	 * The desk's record of an older document ($d: doc()'s answer, already checked by refusal()), made when it has none, and
	 * marked done with the billing system's own id. $email: where it goes, kept in its sealed body.
	 *
	 * @return array{ok:bool, id?:string, number?:string, row?:array, made?:bool, code?:string, message?:string}
	 */
	public static function link( int $uid, array $d, string $email ): array {
		$kind = (string) $d['kind'];
		$id   = (string) $d['fb_id'];
		$free = '';
		foreach ( self::linked_numbers( $kind, $id ) as $number ) {
			list( $row, $no ) = self::find( $number );
			if ( null !== $no ) {
				return self::no_link( $no );
			}
			if ( null === $row ) {
				$free = '' === $free && ! ZEST_Docs_Gate::looks_like_code( $number ) ? $number : $free;
				continue;
			}
			$got = self::own_record( $row, $kind, $id );
			if ( empty( $got['another'] ) ) {
				return empty( $got['ok'] ) ? $got : self::linked( $got, $d, false );
			}
			// another document's record has this number: the other form is this one's
		}
		if ( '' === $free ) {
			return array( 'ok' => false, 'code' => 'no_number', 'message' => self::say( 'NO_NUMBER' ) );
		}
		$made = self::create( $uid, $d, $free, $email );
		if ( empty( $made['ok'] ) ) {
			return $made;
		}
		list( $row, $no ) = self::find( $free );   // made now, or by another press a moment ago: read it as the store has it
		if ( null === $row ) {
			return self::no_link( null !== $no ? $no : array() );
		}
		$got = self::own_record( $row, $kind, $id );
		return empty( $got['ok'] ) ? $got : self::linked( $got, $d, $made['made'] );
	}

	/** Makes the record under this number. A number already taken is not an error: another press made it first. */
	private static function create( int $uid, array $d, string $number, string $email ): array {
		$args = self::create_args( $uid, $d, $number, $email );
		if ( null === $args ) {
			return array( 'ok' => false, 'code' => 'not_configured', 'message' => ZEST_Docs_Gate::message_for( 'not_configured' ) );
		}
		$c = ZEST_Docs_Gate::call( 'doc.create', $args );
		if ( self::unclear( $c ) ) {
			$c = ZEST_Docs_Gate::call( 'doc.create', $args );   // the same number again: a second record is impossible
		}
		if ( empty( $c['ok'] ) && 'number_taken' !== ( $c['error'] ?? '' ) ) {
			return self::no_link( $c );
		}
		if ( ! empty( $c['ok'] ) ) {
			error_log( 'Zorderz Estimates: ' . $number . ' was made on the desk for billing ' . $d['kind'] . ' ' . $d['fb_id'] . ' by user ' . $uid . '.' );
		}
		return array( 'ok' => true, 'made' => ! empty( $c['ok'] ) );
	}

	/** Did a request end without a clear answer (it may have been carried out)? */
	private static function unclear( array $r ): bool {
		return empty( $r['ok'] ) && in_array( $r['error'] ?? '', array( 'unreachable', 'bad_answer', 'server_error' ), true );
	}

	/**
	 * This store row, when its sealed body names this very document: { ok, row, body, old }; else a refusal ('mismatch').
	 * `another`: the body opened and names another document. One that does not open may be this document's: nothing is made.
	 */
	private static function own_record( array $row, string $kind, string $id ): array {
		$g = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => (string) ( $row['id'] ?? '' ) ) );
		if ( empty( $g['ok'] ) ) {
			return self::no_link( $g );
		}
		$row  = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : $row;
		$body = ZEST_Docs_Gate::unseal( (string) ( $g['result']['body'] ?? '' ) );
		$old  = is_array( $body ) ? self::old_of_body( $body ) : null;
		if ( null === $old || $old['kind'] !== $kind || $old['id'] !== $id || (string) ( $row['kind'] ?? '' ) !== $kind ) {
			error_log( 'Zorderz Estimates: ' . (string) ( $row['number'] ?? '' ) . ' is not the desk\'s record of billing ' . $kind . ' ' . $id . '.' );
			return array( 'ok' => false, 'code' => 'mismatch', 'message' => self::say( 'MISMATCH' ), 'another' => null !== $old );
		}
		return array( 'ok' => true, 'row' => $row, 'body' => $body, 'old' => $old );
	}

	/** The end of link(): what an estimate came onto the desk with is kept, and the record is done with its billing id. */
	private static function linked( array $got, array $d, bool $made ): array {
		$id = (string) $got['row']['id'];
		if ( 'estimate' === $got['old']['kind'] ) {
			self::keep_print( $id, $got['body'], is_array( $d['row'] ?? null ) ? $d['row'] : null );
		}
		$s = self::settle( $got['row'], $got['old'] );
		return empty( $s['ok'] ) ? $s : array( 'ok' => true, 'id' => $id, 'number' => (string) ( $got['row']['number'] ?? '' ), 'row' => $s['row'], 'made' => $made );
	}

	/**
	 * Brings a record to "done" with its own billing id, whatever state it is in: waiting is claimed and marked done;
	 * sending (another request) is waited for, briefly; check (a request that died) is marked done; done counts only with
	 * this very id. Nothing here ever sends.
	 */
	private static function settle( array $row, array $old ): array {
		$id     = (string) $row['id'];
		$args   = array( 'kind' => 'doc', 'id' => $id, 'fb_id' => (string) $old['id'] ) + array_filter( array(
			'fb_number'    => self::fb_number_ok( (string) ( $old['number'] ?? '' ) ),
			'fb_client_id' => ZEST_Desk::fb_id_ok( $old['client_id'] ?? '' ) ? (string) $old['client_id'] : '',
		), 'strlen' );
		$t0     = self::now();
		$swept  = false;
		$claim  = 0;   // this press's own claim (its number of tries)
		$again  = 0;
		for ( $turn = 0; $turn < 40; $turn++ ) {
			$st   = (string) ( $row['fb_state'] ?? '' );
			$mine = $claim > 0 && (int) ( $row['fb_tries'] ?? -1 ) === $claim;
			$void = 'void' === $st || 'void' === ( $row['status'] ?? '' );
			if ( $void || ( 'done' === $st && (string) ( $row['fb_id'] ?? '' ) !== $args['fb_id'] ) ) {
				error_log( 'Zorderz Estimates: ' . (string) ( $row['number'] ?? '' ) . ( $void ? ' is void' : ' is done with another billing id' ) . '; nothing was done.' );
				return array( 'ok' => false, 'code' => $void ? 'void' : 'mismatch', 'message' => self::say( 'MISMATCH' ) );
			}
			if ( 'done' === $st ) {
				return array( 'ok' => true, 'row' => $row );
			}
			if ( 'waiting' === $st ) {
				$c = ZEST_Docs_Gate::call( 'fb.claim', array( 'kind' => 'doc', 'id' => $id ) );
				if ( empty( $c['ok'] ) ) {
					return self::no_link( $c );
				}
				if ( ! empty( $c['result']['claimed'] ) ) {
					$claim = (int) ( $c['result']['tries'] ?? 0 );
					if ( self::unclear( ZEST_Docs_Gate::call( 'fb.done', $args + array( 'tries' => $claim ) ) ) ) {
						ZEST_Docs_Gate::call( 'fb.done', $args + array( 'tries' => $claim ) );   // once more with this claim: done once, whichever lands
					}
				}
			} elseif ( 'check' === $st ) {
				ZEST_Docs_Gate::call( 'fb.done', $args );   // from "check" only: never over a run that is sending
			} elseif ( 'sending' === $st && $mine && $again < 3 ) {
				$again++;
				ZEST_Docs_Gate::call( 'fb.done', $args + array( 'tries' => $claim ) );
			} elseif ( 'sending' === $st ) {
				$at = strtotime( (string) ( $row['fb_at'] ?? '' ) );
				if ( ! $swept && false !== $at && time() - $at >= self::STUCK_S ) {
					$swept = true;   // its request died: the store moves it to "check", and this press finishes it
					ZEST_Docs_Gate::call( 'fb.stuck', array( 'older_than_s' => self::STUCK_S ) );
				} elseif ( self::now() - $t0 >= self::LINK_WAIT_S ) {
					return array( 'ok' => false, 'code' => 'busy', 'message' => self::say( $mine ? 'BUSY' : 'BUSY_OTHER' ) );
				} else {
					self::pause();
				}
			} else {
				return array( 'ok' => false, 'code' => 'bad_state', 'message' => ZEST_Docs_Gate::message_for( 'bad_state' ) );
			}
			$g = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) );
			if ( empty( $g['ok'] ) || ! is_array( $g['result']['doc'] ?? null ) ) {
				return self::no_link( $g );
			}
			$row = $g['result']['doc'];
		}
		return array( 'ok' => false, 'code' => 'busy', 'message' => self::say( 'BUSY' ) );
	}

	private static function now(): float {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	private static function pause(): void {
		if ( null !== self::$pause ) {
			call_user_func( self::$pause );
			return;
		}
		usleep( 500000 );
	}

	/* ================================================================== what the screens say */

	/**
	 * The desk's records of these documents: billing id => state_of(), read from the store's own list (the newest few
	 * pages); null when the store did not answer.
	 */
	public static function desk_states( string $kind, array $ids ): ?array {
		$want = array_fill_keys( array_map( 'strval', $ids ), true );
		$out  = array();
		$args = array( 'kind' => $kind, 'limit' => 200 );
		for ( $page = 0; $want && $page < self::STORE_PAGES; $page++ ) {
			$r = ZEST_Docs_Gate::call( 'doc.list', $args );
			if ( empty( $r['ok'] ) ) {
				return null;
			}
			foreach ( (array) ( $r['result']['docs'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) || ! self::is_linked_number( (string) ( $row['number'] ?? '' ) ) ) {
					continue;
				}
				$old = self::old_of_label( (array) ZEST_Docs_Gate::unseal( (string) ( $row['label'] ?? '' ) ) );
				if ( null !== $old && $old['kind'] === $kind && isset( $want[ $old['id'] ] ) && ! isset( $out[ $old['id'] ] ) ) {
					$out[ $old['id'] ] = self::state_of( $row );
				}
			}
			if ( ! is_string( $r['result']['next'] ?? null ) || '' === $r['result']['next'] || count( $out ) === count( $want ) ) {
				break;
			}
			$args['before'] = $r['result']['next'];
		}
		return $out;
	}

	/**
	 * A record's state for the screens, from the store's row (nothing of the customer): id, fb_state, emailed_at,
	 * emailed_count, approved_at, fb_accept, paid, opened, viewed, made_at, total (what it came onto the desk with) and
	 * held: marking its approval in the billing system found it changed since (desk_extras() reads it).
	 */
	public static function state_of( array $row ): array {
		$count = static function ( string $k ) use ( $row ): int {
			return max( 0, (int) ( $row[ $k . '_count' ] ?? 0 ) );
		};
		$acc   = (string) ( $row['fb_accept'] ?? '' );
		$when  = (string) ( $row['approved_at'] ?? '' );
		return array(
			'id'            => (string) ( $row['id'] ?? '' ),
			'fb_state'      => (string) ( $row['fb_state'] ?? '' ),
			'emailed_at'    => (string) ( $row['emailed_at'] ?? '' ),
			'emailed_count' => $count( 'emailed' ),
			'approved_at'   => $when,
			'fb_accept'     => in_array( $acc, array( 'waiting', 'done', 'failed' ), true ) ? $acc : '',
			'paid'          => ZEST_Docs_Gate::money( (int) ( $row['paid_cents'] ?? 0 ) ),
			'opened'        => $count( 'opened' ),
			'viewed'        => $count( 'viewed' ) + $count( 'engaged' ),
			'made_at'       => (string) ( $row['created_at'] ?? '' ),
			'total'         => ZEST_Docs_Gate::money( (int) ( $row['total_cents'] ?? 0 ) ),
			'held'          => '' !== $when && 'changed_since' === (string) ( $row['fb_note'] ?? '' ) && in_array( $acc, array( 'failed', 'done' ), true ),
		);
	}

	/**
	 * What changed, added to the states of documents this person already sees (billing id => state_of()):
	 *   est_accepted      an estimate approved on the desk's page that Estimates shows accepted
	 *   fb_mark           an old draft invoice the desk's line marked as sent ('marked'), or left a draft ('draft')
	 *   changed           what the site's copies hold now is not what it came onto the desk with (changed_since(), and for
	 *                     an estimate its lines and notes too)
	 *   approved_changed  its customer approved it as it was sent and it is another version now: nothing marks it accepted
	 *                     by itself, a person looks
	 * A figure that could not be read says "not changed". Each is read exactly as Open reads it, so a list and an opened
	 * document never disagree.
	 */
	public static function desk_extras( string $kind, array $states ): array {
		$states   = array_filter( $states, 'is_array' );
		$est      = 'estimate' === $kind;
		$ids      = array_map( 'strval', array_keys( $states ) );
		$approved = array_map( 'strval', array_keys( array_filter( $states, static function ( $s ) {
			return '' !== (string) ( $s['approved_at'] ?? '' );
		} ) ) );
		$accepted = $est && $approved ? array_fill_keys( (array) self::accepted_here( $approved ), true ) : array();
		$marks    = ! $est && class_exists( 'ZEST_Desk_Catchup' ) && method_exists( 'ZEST_Desk_Catchup', 'old_marks_view' ) ? (array) ZEST_Desk_Catchup::old_marks_view() : array();
		$now      = $est ? self::est_now( $ids ) : self::inv_now( $ids );
		$now      = $est && null !== $now ? self::bare_now( $ids, $now ) : (array) $now;
		$names    = array();
		foreach ( $est ? $states : array() as $s ) {
			if ( self::doc_id_ok( (string) ( $s['id'] ?? '' ) ) ) {
				array_push( $names, self::PRINT_PREFIX . $s['id'], self::SEEN_PREFIX . $s['id'] );
			}
		}
		$kept = (array) ( $names ? self::kept_rows( $names ) : array() );
		foreach ( $states as $id => $s ) {
			$states[ $id ] = self::with_changes( $kind, $s, $now[ $id ] ?? null, isset( $accepted[ $id ] ), $kept ) + array( 'fb_mark' => (string) ( $marks[ $s['id'] ?? '' ] ?? '' ) );
		}
		return $states;
	}

	/** One state with est_accepted, changed and approved_changed (desk_extras()). */
	private static function with_changes( string $kind, array $s, ?array $now, bool $accepted, array $kept ): array {
		$cents   = static function ( $v ): int {
			return (int) round( 100 * (float) $v );
		};
		$changed = self::changed_since( $kind, $cents( $s['total'] ?? 0 ), $now, $cents( $s['paid'] ?? 0 ) );
		$held    = ! empty( $s['held'] );
		$moved   = false;
		$bare    = null !== $now && array_key_exists( 'ln', $now ) && null === $now['ln'];   // no row here: only its total is known (bare_now())
		if ( 'estimate' === $kind && null !== $now && ! $bare ) {
			$print   = self::kept_value( $kept[ self::PRINT_PREFIX . ( $s['id'] ?? '' ) ] ?? null )['ln'] ?? null;
			$seen    = self::kept_value( $kept[ self::SEEN_PREFIX . ( $s['id'] ?? '' ) ] ?? null )['ln'] ?? $print;   // approved_seen()'s own rule
			$changed = $changed || ( null !== $print && $now['ln'] !== $print );
			$moved   = null !== $seen && $now['ln'] !== $seen;
		}
		$approved = 'estimate' === $kind && '' !== (string) ( $s['approved_at'] ?? '' );
		// accepted here already: only a change the billing system's mark still waits on is a person's to look at (with no row here, that mark is what "accepted here" means)
		$look     = $accepted ? $changed && 'waiting' === (string) ( $s['fb_accept'] ?? '' ) : ( $changed || $moved ) && ! ( $bare && 'done' === (string) ( $s['fb_accept'] ?? '' ) );
		unset( $s['held'] );
		return array( 'est_accepted' => $accepted, 'changed' => $changed, 'approved_changed' => $approved && ( $look || $held ) ) + $s;
	}

	/**
	 * Of these approved records of estimates (billing id => the store's row), which changed since: billing id => bool, by
	 * desk_extras()' one rule, so every tab of the desk says the same.
	 */
	public static function approved_changed_of( array $records ): array {
		$states = array();
		foreach ( $records as $id => $row ) {
			if ( is_array( $row ) && '' !== (string) ( $row['approved_at'] ?? '' ) && self::id_ok( 'estimate', (string) $id ) ) {
				$states[ $id ] = self::state_of( $row );
			}
		}
		return array_map( static function ( $s ) {
			return ! empty( $s['approved_changed'] );
		}, $states ? self::desk_extras( 'estimate', $states ) : array() );
	}
}
