<?php
/**
 * ZEST_Desk_Admin - the Document desk's part for administrators: the panel, its switches, what waits for the billing
 * system, what has to be checked by hand, who a document is credited to, and the sealed history of the billing system
 * (ZEST_History_Copy): its switch, how it stands, and the look-up of one number in it.
 *
 * Without a billing system connected there is nothing to send on: the panel then holds the desk's own settings only, and
 * every action about sending answers `no_billing`.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Admin {

	/** An administrator's request about the billing system: the user id, or the request ends. */
	private static function billing_gate(): int {
		$uid = self::gate( true );
		if ( ! self::billing_connected() ) {
			self::fail( __( 'No billing system is connected, so there is nothing to send on.', 'zorderz' ), 200, 'no_billing' );
		}
		return $uid;
	}

	/** The time in seconds, for the panel's own limits (the tests: $clock). */
	private static function clock(): float {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	/** When this request began, by the same clock. */
	private static function request_began( float $now ): float {
		return null === self::$clock && isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : $now;
	}

	/* ------------------------------------------------------------------ the panel */

	/** The mode of the agreements app: off | test | on; 'absent' without it. */
	private static function agreements_mode(): string {
		if ( ! is_callable( array( 'ZAGR_Settings', 'mode' ) ) ) {
			return 'absent';
		}
		$m = strtolower( trim( (string) ZAGR_Settings::mode() ) );
		return in_array( $m, array( 'off', 'test', 'on' ), true ) ? $m : 'off';
	}

	/** How the billing system's sign-in stands: { state ok | due | reconnect | missing, until (when ok) }. Never a token. */
	private static function sign_in_view(): array {
		$s     = is_callable( array( 'ZEST_Desk_Catchup', 'sign_in' ) ) ? (array) ZEST_Desk_Catchup::sign_in() : array();
		$state = (string) ( $s['state'] ?? '' );
		$state = in_array( $state, array( 'ok', 'due', 'reconnect' ), true ) ? $state : 'missing';
		$ends  = (int) ( $s['expires_at'] ?? 0 );
		return array( 'state' => $state, 'until' => 'ok' === $state && $ends > time() ? gmdate( 'Y-m-d\TH:i:s\Z', $ends ) : '' );
	}

	/** Estimates a customer approved that the billing system would not mark accepted. The approval here stands. No customer's name. */
	private static function failed_accepts(): array {
		$r   = ZEST_Docs_Gate::call( 'fb.accept_queue', array( 'state' => 'failed', 'limit' => 25 ) );
		$out = array();
		foreach ( ! empty( $r['ok'] ) ? (array) ( $r['result']['items'] ?? array() ) : array() as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$number = (string) ( $it['number'] ?? '' );
			$theirs = self::fb_number_ok( $it['fb_number'] ?? '' ) ? (string) $it['fb_number'] : '';
			$note   = self::safe_code( (string) ( $it['fb_note'] ?? '' ) );
			$manual = 'manual' === $note || 'manual' === (string) ( $it['fb_id'] ?? '' );
			if ( $manual ) {
				$words = '' !== $theirs
					/* translators: 1: the desk's number, 2: the billing system, 3: its number */
					? sprintf( __( 'The customer approved %1$s. It was entered in %2$s by hand as %3$s, so the app cannot mark it accepted there. The approval is kept here.', 'zorderz' ), $number, self::billing_name(), $theirs )
					/* translators: 1: the desk's number, 2: the billing system */
					: sprintf( __( 'The customer approved %1$s. It was entered in %2$s by hand, so the app cannot mark it accepted there. The approval is kept here.', 'zorderz' ), $number, self::billing_name() );
			} else {
				/* translators: 1: the desk's number, 2: the billing system */
				$words = sprintf( __( 'The customer approved %1$s, but %2$s would not mark it accepted. The approval is kept here. Try again.', 'zorderz' ), $number, self::billing_name() );
			}
			$out[] = array(
				'id'          => (string) ( $it['id'] ?? '' ),
				'number'      => $number,
				'fb_number'   => $theirs,
				'note'        => $note,
				'approved_at' => (string) ( $it['approved_at'] ?? '' ),
				'failed_at'   => (string) ( $it['fb_accept_at'] ?? '' ),
				'manual'      => $manual,
				'message'     => $words,
			);
		}
		return $out;
	}

	/**
	 * What has to be checked by hand, each document with whom it is credited to. The store's list holds no name, so each is
	 * opened for that: the ones held back for want of a salesperson first, a few at a look and only while there is time. One
	 * not opened says so (salesperson_known false).
	 */
	private static function check_items(): array {
		$r = ZEST_Docs_Gate::call( 'fb.checklist', array( 'limit' => 100 ) );
		if ( empty( $r['ok'] ) ) {
			return array();
		}
		$items = array();
		$first = array();
		$later = array();
		foreach ( array( 'docs' => 'doc', 'pays' => 'pay' ) as $k => $kind ) {
			foreach ( (array) ( $r['result'][ $k ] ?? array() ) as $row ) {
				$note = (string) ( $row['fb_note'] ?? '' );
				$item = array(
					'kind'        => $kind,
					'id'          => (string) ( $row['id'] ?? '' ),
					'number'      => (string) ( $row[ 'doc' === $kind ? 'number' : 'doc_number' ] ?? '' ),
					'amount'      => 'pay' === $kind ? ZEST_Docs_Gate::money( (int) ( $row['amount_cents'] ?? 0 ) ) : '',
					'note'        => $note,
					'fb_at'       => (string) ( $row['fb_at'] ?? '' ),
					'code'        => self::note_code( $note ),
					'can_set_for' => 'doc' === $kind && self::can_set_for( $row ),
				);
				if ( 'doc' === $kind ) {
					$item += array( 'salesperson' => null, 'salesperson_suggest' => null, 'salesperson_known' => false );
					$n     = count( $items );
					if ( ! preg_match( self::ID_RE, $item['id'] ) ) {
						$n = -1;
					}
					if ( $n >= 0 && self::wants_salesperson( $item['code'] ) ) {
						$first[] = $n;
					} elseif ( $n >= 0 ) {
						$later[] = $n;
					}
				}
				$items[] = $item;
			}
		}
		$began  = self::clock();
		$opened = 0;
		$people = null;
		foreach ( $began - self::request_began( $began ) < self::CHECK_REQ_S ? array_merge( $first, $later ) : array() as $n ) {
			if ( $opened >= self::CHECK_OPEN_MAX || self::clock() - $began >= self::CHECK_OPEN_S ) {
				break;
			}
			$opened++;
			$g    = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $items[ $n ]['id'] ), self::CHECK_READ_S );
			$body = ! empty( $g['ok'] ) ? ZEST_Docs_Gate::unseal( (string) ( $g['result']['body'] ?? '' ) ) : null;
			if ( ! is_array( $body ) ) {
				continue;
			}
			$items[ $n ]['salesperson_known'] = true;
			$items[ $n ]['salesperson']       = self::salesperson_of( $items[ $n ]['id'], $body['for'] ?? null, $body['made_by'] ?? null );
			if ( null === $items[ $n ]['salesperson'] && self::wants_salesperson( $items[ $n ]['code'] ) ) {
				$people                             = $people ?? self::people_for();
				$items[ $n ]['salesperson_suggest'] = self::salesperson_suggest( $body, $people );
			}
		}
		return $items;
	}

	/** The panel's answer: the desk's own settings, and, while a billing system is connected, all about it. */
	private static function admin_view( array $extra = array() ): void {
		$linked = self::billing_connected();
		$stats  = ZEST_Docs_Gate::call( 'stats' );
		$there  = 'unreachable' !== ( $stats['error'] ?? '' );
		$stats  = ! empty( $stats['ok'] ) && is_array( $stats['result'] ) ? $stats['result'] : null;
		$streak = defined( 'ZEST_Desk_Catchup::STREAK' ) ? (string) constant( 'ZEST_Desk_Catchup::STREAK' ) : '';
		self::answer( $extra + array(
			'configured'    => ZEST_Docs_Gate::configured(),
			'billing'       => array( 'connected' => $linked, 'name' => self::billing_name() ),
			'stats'         => $stats,
			'pay'           => self::pay_lines(),
			'schedule'      => array(
				'mode'            => class_exists( 'ZEST_Desk_Paper' ) ? ZEST_Desk_Paper::schedule_mode() : 'off',
				'estimates_mode'  => class_exists( 'ZEST_Terms_Note' ) ? ZEST_Terms_Note::mode() : 'off',
				'agreements_mode' => self::agreements_mode(),
			),
			'away'          => class_exists( 'ZEST_Away' ) ? ZEST_Away::admin( (int) get_current_user_id(), $stats ) : null,
			'catchup_on'    => $linked && 'on' === get_option( 'zest_desk_catchup', 'off' ),
			'owing_sent'    => $linked && 'on' === get_option( self::OWING_SENT, 'off' ),
			'sign_in'       => $linked ? self::sign_in_view() : array( 'state' => 'missing', 'until' => '' ),
			'write_streak'  => $linked && '' !== $streak ? (int) get_option( $streak, 0 ) : 0,
			'check'         => $linked ? self::check_items() : array(),
			'last'          => $linked && is_callable( array( 'ZEST_Desk_Catchup', 'last' ) ) ? ZEST_Desk_Catchup::last() : null,
			'accepts'       => $linked ? self::failed_accepts() : array(),
			'accept_counts' => array(
				'approved' => (int) ( $stats['approved'] ?? 0 ),
				'waiting'  => (int) ( $stats['accept_waiting'] ?? 0 ),
				'failed'   => (int) ( $stats['accept_failed'] ?? 0 ),
			),
			'history'       => class_exists( 'ZEST_History_Copy' ) ? ZEST_History_Copy::panel( $there ) : null,
		) );
	}

	/** zest_desk_admin: the panel. */
	public static function ajax_admin(): void {
		self::gate( true );
		self::admin_view();
	}

	/* ------------------------------------------------------------------ the switches */

	/**
	 * What a customer reads under "How to pay", as typed: every row checked before any is kept, so a character the PDF cannot
	 * print never keeps an invoice from being made one.
	 */
	private static function save_pay_lines( int $uid ): void {
		$rows = json_decode( self::arg( 'pay_lines', 20000 ), true );
		if ( ! is_array( $rows ) ) {
			self::fail( ZEST_Docs_Gate::message_for( 'bad_request' ), 200, 'bad_request' );
		}
		$got   = self::check_pay_lines( $rows );
		$words = array(
			'empty'   => __( 'Each way to pay needs its name and what to do.', 'zorderz' ),
			'long'    => sprintf( ZEST_Desk_Words::say( 'PAY_TOO_LONG' ), 40, 300, self::HOW_TO_PAY_MAX ),
			'letters' => sprintf( ZEST_Desk_Words::say( 'PAY_LETTERS' ), $got['char'] ),
		);
		if ( '' !== $got['why'] ) {
			self::fail( $words[ $got['why'] ], 200, 'pay_' . $got['why'] );
		}
		$out = $got['rows'];
		update_option( self::HOW_TO_PAY, $out, false );
		self::audit( $uid, 'how_to_pay', 'How to pay set (' . count( $out ) . ' rows)', array( 'rows' => count( $out ) ) );   // who, never what: the company's payment details
	}

	/** "Dates to check", checked by an administrator: only what their screen showed goes. */
	private static function dates_checked( int $uid ): array {
		if ( '1' !== self::arg( 'dates_checked', 2 ) || ! is_callable( array( 'ZEST_Desk_Catchup', 'dates_check_clear' ) ) ) {
			return array();
		}
		$raw  = json_decode( self::arg( 'dates_seen', 40000 ), true );
		$seen = array();
		foreach ( is_array( $raw ) ? array_slice( $raw, 0, 400 ) : array() as $pair ) {
			if ( is_array( $pair ) && 2 === count( $pair ) && is_string( $pair[0] ?? null ) && is_string( $pair[1] ?? null )
				&& 1 === preg_match( '/^(?:estimate|invoice):[0-9A-Za-z_.:-]{1,64}\z/', $pair[0] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $pair[1] ) ) {
				$seen[ $pair[0] ] = $pair[1];
			}
		}
		$gone = ZEST_Desk_Catchup::dates_check_clear( $seen, (int) preg_replace( '/\D/', '', self::arg( 'dates_dropped_seen', 6 ) ) );
		if ( 'busy' === $gone ) {
			self::fail( __( 'This list is being written to just now, so nothing was taken off it. Press Checked again in a minute.', 'zorderz' ), 200, 'busy' );
		}
		self::log( 'dates to check: ' . (int) $gone . ' taken off as checked by user ' . $uid . '.' );
		return array( 'dates_gone' => (int) $gone, 'dates_sent' => count( $seen ) );
	}

	/** zest_desk_admin_set: the switches and boxes, each changed only when the request names it. */
	public static function ajax_admin_set(): void {
		$uid = self::sent( 'catchup' ) || self::sent( 'owing_sent' ) ? self::billing_gate() : self::gate( true );
		if ( self::sent( 'pay_lines' ) ) {
			self::save_pay_lines( $uid );   // first: the ones that can be refused
		}
		if ( self::sent( 'history' ) && class_exists( 'ZEST_History_Copy' ) ) {
			$what = self::arg( 'history', 8 );   // on | off | paused | again; on with the check code of the person's own copy of the key
			$no   = ZEST_History_Copy::press( $uid, $what, self::arg( 'history_code', 40 ) );
			if ( null !== $no ) {
				self::fail( (string) $no['message'], 200, (string) $no['code'] );
			}
			self::audit( $uid, 'history', 'history of the billing system: ' . self::safe_code( $what ), array( 'press' => self::safe_code( $what ) ) );
		}
		if ( self::sent( 'history_resend' ) && defined( 'ZEST_History_Copy::RESEND' ) ) {
			$on = 'on' === self::arg( 'history_resend', 4 );
			update_option( ZEST_History_Copy::RESEND, $on ? 'on' : 'off', false );
			self::audit( $uid, 'history_resend', 'opening and sending again estimates made in the billing system itself: ' . ( $on ? 'allowed' : 'not allowed' ), array( 'on' => $on ) );
		}
		if ( self::sent( 'catchup' ) && is_callable( array( 'ZEST_Desk_Catchup', 'set' ) ) ) {
			$on = 'on' === self::arg( 'catchup', 4 );
			ZEST_Desk_Catchup::set( $on );
			self::audit( $uid, 'catchup', 'sending to the billing system switched ' . ( $on ? 'on' : 'off' ), array( 'on' => $on ) );
		}
		if ( self::sent( 'owing_sent' ) ) {
			$on = 'on' === self::arg( 'owing_sent', 4 );
			update_option( self::OWING_SENT, $on ? 'on' : 'off', false );
			self::audit( $uid, 'owing_sent', 'invoices still owing marked sent in the billing system: switched ' . ( $on ? 'on' : 'off' ), array( 'on' => $on ) );
		}
		if ( self::sent( 'away' ) && class_exists( 'ZEST_Away' ) ) {
			$on = 'on' === self::arg( 'away', 4 );
			$no = ZEST_Away::set( $on );
			if ( '' !== $no ) {
				self::fail( $no, 200, 'away_not_ready' );
			}
			self::audit( $uid, 'away', 'Estimates going on while the billing system does not answer: switched ' . ( $on ? 'on' : 'off' ), array( 'on' => $on ) );
		}
		if ( self::sent( 'away_practice' ) && class_exists( 'ZEST_Away' ) ) {
			ZEST_Away::practise( $uid, 'start' === self::arg( 'away_practice', 6 ) );
		}
		if ( self::sent( 'schedule' ) && defined( 'ZEST_Desk_Paper::SCHEDULE' ) ) {
			$mode = self::arg( 'schedule', 10 );
			$mode = in_array( $mode, array( 'test', 'on' ), true ) ? $mode : 'off';
			update_option( (string) constant( 'ZEST_Desk_Paper::SCHEDULE' ), $mode, false );
			self::audit( $uid, 'schedule', 'payment schedule on the desk set to ' . $mode, array( 'mode' => $mode ) );
		}
		self::admin_view( self::sent( 'dates_checked' ) ? self::dates_checked( $uid ) : array() );
	}

	/* ------------------------------------------------------------------ one number out of the sealed history */

	/**
	 * zest_desk_history_get: a number of the billing system, looked up in its sealed history: read only, administrators only, and
	 * only what the Earlier tab's own rule lets this person see. Answers { pick: [...] } when more than one document has the
	 * number, else { found, paper, print }, drawn by the desk's own shape() and paper (a summary has no paper).
	 */
	public static function ajax_history_get(): void {
		$uid = self::gate( true );
		if ( ! class_exists( 'ZEST_History_Copy' ) ) {
			self::not_found();
		}
		$kind = 'invoice' === self::arg( 'kind', 10 ) ? 'invoice' : 'estimate';
		$id   = self::arg( 'fb_id', 64 );
		$r    = ZEST_History_Copy::look_up( $uid, $kind, self::arg( 'number', 40 ), self::fb_id_ok( $id ) ? $id : '' );
		if ( isset( $r['message'] ) ) {
			self::fail( (string) $r['message'], 200, (string) $r['code'] );
		}
		if ( isset( $r['pick'] ) ) {   // a list of names is an opening too: in the log, by its number only
			$number = self::safe_number( (string) $r['pick'][0]['number'] );
			self::audit( $uid, 'history_get', 'listed ' . count( $r['pick'] ) . ' ' . $kind . 's #' . $number . ' from the sealed history', array( 'kind' => $kind, 'number' => $number ) );
			self::answer( array(
				/* translators: %s: how many */
				'say'  => sprintf( _n( '%s document has this number.', '%s documents have this number. Choose one.', count( $r['pick'] ), 'zorderz' ), (string) count( $r['pick'] ) ),
				'pick' => $r['pick'],
			) );
		}
		$d      = ZEST_History_Body::as_doc( $r['body'] );
		$number = self::safe_number( (string) $d['number'] );
		$out    = array( 'found' => array(
			'kind'     => (string) $d['kind'],
			'number'   => (string) $d['number'],
			'say'      => ZEST_History_Copy::from_words( $d ),
			'customer' => (string) $d['customer']['name'],
			'issued'   => (string) $d['issued'],
			'total'    => ZEST_Docs_Gate::money( (int) $d['amount_cents'] ),
			'paid'     => ZEST_Docs_Gate::money( (int) $d['paid_cents'] ),
			'owed'     => ZEST_Docs_Gate::money( (int) $d['outstanding_cents'] ),
			'summary'  => ! $d['lines_ok'],
			'currency' => '' !== (string) $d['currency'] && ZEST_History_Body::currency() !== $d['currency'] ? (string) $d['currency'] : '',   // only one that is not the business's own
		) );
		if ( $d['lines_ok'] ) {
			$row = array( 'id' => '', 'kind' => $d['kind'], 'number' => '', '_old_view' => true, 'status' => 'draft', 'fb_state' => 'done' );
			$s   = self::billing_totals( self::shape( $uid, $row, ZEST_Desk_Old::body_of( $uid, $d, (string) $d['email'], '' ), array(), false ), $d );
			$out['paper'] = $s['paper'];
			$out['print'] = $s['print'];
		}
		self::audit( $uid, 'history_get', 'opened ' . $kind . ' #' . $number . ' from the sealed history', array( 'kind' => $kind, 'number' => $number ) );
		self::answer( $out );
	}

	/* ------------------------------------------------------------------ items to check by hand */

	private static function item_not_found(): void {
		self::fail( __( 'That item was not found.', 'zorderz' ), 200, 'not_found' );
	}

	/** The item a request names: [ doc | pay, id ]. */
	private static function kind_id(): array {
		$kind = self::arg( 'kind', 4 );
		$id   = self::arg( 'id', 40 );
		if ( ! in_array( $kind, array( 'doc', 'pay' ), true ) || ! preg_match( '/^' . $kind[0] . '_[a-z2-7]{20}\z/', $id ) ) {
			self::item_not_found();
		}
		return array( $kind, $id );
	}

	/** zest_desk_admin_retry: back in the line for the billing system. */
	public static function ajax_admin_retry(): void {
		$uid                = self::billing_gate();
		list( $kind, $id ) = self::kind_id();
		self::must( ZEST_Docs_Gate::call( 'fb.retry', array( 'kind' => $kind, 'id' => $id, 'by' => $uid ) ) );
		self::log( 'a ' . ( 'doc' === $kind ? 'document' : 'payment' ) . ' was put back in the line for the billing system by user ' . $uid . '.' );
		self::admin_view();
	}

	/**
	 * zest_desk_admin_done: this one is in the billing system already, entered by hand under the number typed. A linked
	 * record is that system's own document: done with its own id, never as "by hand".
	 */
	public static function ajax_admin_done(): void {
		$uid                = self::billing_gate();
		list( $kind, $id ) = self::kind_id();
		$args               = array( 'kind' => $kind, 'id' => $id, 'fb_id' => 'manual' );
		$number             = ltrim( trim( self::arg( 'fb_number', 40 ) ), '#' );
		if ( 'doc' === $kind ) {
			$g   = self::must( ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) ) );
			$row = is_array( $g['doc'] ?? null ) ? $g['doc'] : array();
			if ( self::is_linked_row( $row ) ) {
				$body = ZEST_Docs_Gate::unseal( (string) ( $g['body'] ?? '' ) );
				$old  = is_array( $body ) && class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
				if ( null === $old || (string) $old['kind'] !== (string) ( $row['kind'] ?? '' ) ) {
					self::fail( self::old_words( 'MISMATCH' ), 200, 'mismatch' );
				}
				$args['fb_id'] = (string) $old['id'];
				$number        = (string) ( $old['number'] ?? '' );
				if ( self::fb_id_ok( $old['client_id'] ?? '' ) ) {
					$args['fb_client_id'] = (string) $old['client_id'];
				}
			} elseif ( '' === $number ) {
				/* translators: %s: the billing system */
				self::fail( sprintf( __( 'Type the number it has in %s.', 'zorderz' ), self::billing_name() ), 200, 'no_number' );
			}
		}
		if ( self::fb_number_ok( $number ) ) {
			$args['fb_number'] = $number;
		} elseif ( '' !== $number && 'manual' === $args['fb_id'] ) {
			self::fail( ZEST_Docs_Gate::message_for( 'bad_number' ), 200, 'bad_number' );
		}
		self::must( ZEST_Docs_Gate::call( 'fb.done', $args ) );
		self::audit( $uid, 'done_by_hand', 'a ' . ( 'doc' === $kind ? 'document' : 'payment' ) . ' was marked as entered in the billing system', array( 'kind' => $kind, 'id' => $id ) );
		self::admin_view();
	}

	/** zest_desk_admin_accept_retry: a customer's approval, back in the line for the billing system. */
	public static function ajax_admin_accept_retry(): void {
		$uid = self::billing_gate();
		$id  = self::arg( 'id', 40 );
		if ( ! preg_match( self::ID_RE, $id ) ) {
			self::item_not_found();
		}
		self::must( ZEST_Docs_Gate::call( 'fb.accept_retry', array( 'id' => $id, 'by' => $uid ) ) );
		self::log( 'an approval was put back in the line for the billing system by user ' . $uid . '.' );
		self::admin_view();
	}

	/* ------------------------------------------------------------------ sending on */

	private static function not_available(): void {
		self::fail( __( 'That is not available on this site yet.', 'zorderz' ), 200, 'not_available' );
	}

	/** zest_desk_admin_run: one run now. */
	public static function ajax_admin_run(): void {
		self::billing_gate();
		if ( ! is_callable( array( 'ZEST_Desk_Catchup', 'run_once' ) ) ) {
			self::not_available();
		}
		self::admin_view( array( 'ran' => ZEST_Desk_Catchup::run_once() ) );
	}

	/**
	 * zest_desk_admin_preview: what will be sent, oldest first, each as the sender plans it (ZEST_Desk_Catchup::plan_for(): it
	 * sends and stores nothing). It holds customers' names and lines: administrators only, never logged. It stops in good
	 * time before the request ends, and then says there is more.
	 */
	public static function ajax_admin_preview(): void {
		self::billing_gate();
		if ( ! is_callable( array( 'ZEST_Desk_Catchup', 'plan_for' ) ) ) {
			self::not_available();
		}
		$t0    = self::clock();
		$began = self::request_began( $t0 );
		$limit = null !== self::$exec_limit ? (int) self::$exec_limit : (int) ini_get( 'max_execution_time' );
		$r     = self::must( ZEST_Docs_Gate::call( 'fb.queue', array( 'limit' => self::PREVIEW_MAX ) ) );
		$docs  = is_array( $r['docs'] ?? null ) ? $r['docs'] : array();
		$lost  = is_array( $r['missing_body'] ?? null ) ? count( $r['missing_body'] ) : 0;
		$items = array();
		$short = false;
		foreach ( $docs as $it ) {
			$now = self::clock();
			if ( $now - $t0 >= self::PREVIEW_WORK_S || ( $limit > 0 && $limit - ( $now - $began ) < self::PREVIEW_LEFT_S ) ) {
				$short = true;
				break;
			}
			$row = is_array( $it['doc'] ?? null ) ? $it['doc'] : array();
			if ( '' === (string) ( $row['id'] ?? '' ) ) {
				continue;
			}
			$body = ZEST_Docs_Gate::unseal( (string) ( $it['body'] ?? '' ) );
			$plan = null;
			try {
				$plan = is_array( $body ) ? ZEST_Desk_Catchup::plan_for( $row, $body ) : null;
			} catch ( \Throwable $e ) {
				self::log( self::safe_number( (string) ( $row['number'] ?? '' ) ) . ' could not be planned (' . get_class( $e ) . ').' );
			}
			$plan                = is_array( $plan ) ? $plan : self::unplanned( $row, is_array( $body ) ? 'plan_failed' : 'cannot_unlock' );
			$plan['can_set_for'] = self::can_set_for( $row );
			$plan['changeable']  = self::editable( $row ) && ! self::approved( $row );
			$items[]             = $plan;
		}
		self::answer( array( 'items' => $items, 'more' => $short || count( $docs ) + $lost >= self::PREVIEW_MAX ) );
	}

	/** The card of a document that could not be planned, in plan_for()'s shape, with the reason. */
	private static function unplanned( array $row, string $code ): array {
		return array(
			'id'            => (string) ( $row['id'] ?? '' ),
			'kind'          => 'invoice' === ( $row['kind'] ?? '' ) ? 'invoice' : 'estimate',
			'number'        => (string) ( $row['number'] ?? '' ),
			'total_cents'   => (int) ( $row['total_cents'] ?? 0 ),
			'salesperson'   => null,
			'location_line' => null,
			'notes_tail'    => '',
			'po_create'     => (string) ( $row['number'] ?? '' ),
			'po_final'      => '',
			'client'        => array( 'how' => 'none' ),
			'estimate_link' => array( 'how' => 'none' ),
			'lines'         => array(),
			'payments'      => array(),
			'problems'      => array( $code ),
		);
	}

	/** zest_desk_admin_send_one: one document now, by the sender's very own path and rules, whether its switch is on or off. */
	public static function ajax_admin_send_one(): void {
		$uid = self::billing_gate();
		$id  = self::arg( 'id', 40 );
		if ( ! preg_match( self::ID_RE, $id ) ) {
			self::item_not_found();
		}
		if ( ! is_callable( array( 'ZEST_Desk_Catchup', 'send_one' ) ) ) {
			self::not_available();
		}
		$res = null;
		try {
			$res = ZEST_Desk_Catchup::send_one( $id );
		} catch ( \Throwable $e ) {
			self::log( 'sending one document by hand stopped on ' . get_class( $e ) . ' (' . $id . ').' );
		}
		if ( ! is_array( $res ) ) {   // what happened is not known: never pressed again by itself
			$res = array( 'ok' => false, 'code' => 'error', 'number' => '', 'note' => __( 'Something went wrong while sending it. Look in the list before sending it again.', 'zorderz' ) );
		}
		$number = self::safe_number( (string) ( $res['number'] ?? '' ) );
		$number = '' !== $number ? $number : $id;
		$code   = self::safe_code( (string) ( $res['code'] ?? '' ) );
		self::audit( $uid, 'send_one', ! empty( $res['ok'] ) ? 'sent ' . $number . ' to the billing system by hand' : 'tried to send ' . $number . ' to the billing system by hand: ' . $code, array( 'number' => $number, 'code' => $code, 'ok' => ! empty( $res['ok'] ) ) );
		self::answer( $res );
	}

	/* ------------------------------------------------------------------ who a document is credited to */

	/** The code a note of the store's begins with ("no_salesperson: ...", "unknown"), or ''. */
	private static function note_code( string $note ): string {
		return preg_match( '/^([a-z][a-z_]{0,39})(?=[:;]|\z)/', $note, $m ) ? $m[1] : '';
	}

	/** Is this the code of a document that never left for want of a salesperson (its own, or its estimate's)? */
	private static function wants_salesperson( string $code ): bool {
		return in_array( $code, array( 'no_salesperson', 'estimate_in_check' ), true );
	}

	/**
	 * May an administrator still choose this document's salesperson? null when they may, else [ code, words ]. Waiting and
	 * never tried: yes. One that was held for checking: only when it is sure it never reached the billing system.
	 */
	private static function set_for_refusal( array $doc ): ?array {
		$state = (string) ( $doc['fb_state'] ?? '' );
		if ( ! in_array( $state, array( 'waiting', 'check' ), true ) ) {
			return array( 'not_waiting', ZEST_Desk_Words::say( 'NOT_WAITING' ) );
		}
		if ( ( 'waiting' === $state && empty( $doc['fb_checked'] ) ) || self::wants_salesperson( self::note_code( (string) ( $doc['fb_note'] ?? '' ) ) ) ) {
			return null;
		}
		return array( 'may_be_sent', sprintf( ZEST_Desk_Words::say( 'MAY_BE_SENT' ), self::billing_name() ) );
	}

	/** Does the panel offer the chooser for this document? Never where there is nobody to choose. */
	private static function can_set_for( array $doc ): bool {
		return self::uses_codes() && null === self::set_for_refusal( $doc );
	}

	/** Whom the chooser starts on for a document without a salesperson: the one person on the list whose territory the customer's postal code (or town, where territories are places) is in. */
	private static function salesperson_suggest( array $body, array $people ): ?array {
		if ( ! empty( $body['old_fb'] ) || ! class_exists( 'ZDZ_Capabilities' ) ) {
			return null;
		}
		$zip = (string) ( $body['customer']['zip'] ?? '' );
		$zip = class_exists( 'ZTER_Area' ) && ! ZTER_Area::zip() ? trim( ZTER_Area::by_place() ? (string) ( $body['customer']['city'] ?? '' ) : $zip ) : self::reference_postal( $zip );
		$r   = '' !== $zip ? ZDZ_Capabilities::invoke( 'territories.for_zip', array( 'zip' => $zip ) ) : array();
		if ( empty( $r['success'] ) || ! empty( $r['denied'] ) || ! is_array( $r['people'] ?? null ) ) {
			return null;
		}
		$codes = array_map( static function ( $p ) {
			return strtoupper( trim( (string) ( $p['initials'] ?? '' ) ) );
		}, $r['people'] );
		$hits  = array_values( array_filter( $people, static function ( $p ) use ( $codes ) {
			return in_array( $p['initials'], $codes, true );
		} ) );
		return 1 === count( $hits ) ? array( 'uid' => $hits[0]['uid'], 'name' => $hits[0]['name'], 'initials' => $hits[0]['initials'] ) : null;
	}

	/**
	 * zest_desk_admin_set_for: an administrator says who a document is for, also when it can no longer be edited (approved,
	 * held for checking); uid 0 takes the choice back. The choice is kept beside the document (zest_desk_for_override) and
	 * read before the document's own. The store is asked again after it is written: when the document left in between, the
	 * choice is taken back, and "nothing was changed" is true.
	 */
	public static function ajax_admin_set_for(): void {
		$uid = self::gate( true );
		$id  = self::arg( 'id', 40 );
		if ( ! preg_match( self::ID_RE, $id ) ) {
			self::not_found();
		}
		$asked = trim( self::arg( 'uid', 20 ) );
		$to    = preg_match( '/^(?:0|[1-9]\d{0,9})\z/', $asked ) ? (int) $asked : -1;
		if ( $to < 0 || ( $to > 0 && ! self::person_for( $to ) ) ) {
			self::fail_for_invalid();
		}
		$r      = self::must( ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) ) );
		$row    = is_array( $r['doc'] ?? null ) ? $r['doc'] : array();
		$number = self::safe_number( (string) ( $row['number'] ?? '' ) );
		$no     = self::set_for_refusal( $row );
		if ( null !== $no ) {
			self::fail( $no[1], 200, $no[0] );
		}
		$all    = self::overrides();
		$before = $all[ $id ] ?? null;
		unset( $all[ $id ] );
		self::save_overrides( $to > 0 ? $all + array( $id => $to ) : $all );
		if ( $to > 0 ) {
			$again = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) );
			$no    = ! empty( $again['ok'] ) ? self::set_for_refusal( is_array( $again['result']['doc'] ?? null ) ? $again['result']['doc'] : array() ) : array( 'not_checked', ZEST_Desk_Words::say( 'NOT_CHECKED' ) );
			if ( null !== $no ) {
				self::put_back_override( $id, $to, $before );
				self::log( 'the salesperson of ' . $number . ' was not set: ' . $no[0] . '.' );
				self::fail( $no[1], 200, $no[0] );
			}
		}
		self::audit( $uid, 'set_for', 'salesperson of ' . $number . ' set to ' . ( $to > 0 ? (string) $to : 'none' ) . ' by an administrator', array( 'number' => $number, 'id' => $id, 'to' => $to ) );
		$body = ZEST_Docs_Gate::unseal( (string) ( $r['body'] ?? '' ) );
		$body = is_array( $body ) ? $body : array();
		self::answer( array(
			'id'          => $id,
			'number'      => $number,
			'uid'         => $to,
			'for'         => self::for_info( $to ),
			'salesperson' => self::salesperson_of( $id, $body['for'] ?? null, $body['made_by'] ?? null ),
		) );
	}
}
