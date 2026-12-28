<?php
/**
 * ZEST_Desk_Sending - the Document desk's part that sends: the customer's email and its link, payments, voids, turning a
 * link off, and the desk's PDF.
 *
 * One press, one email. Whatever Email refuses, it refuses before anything is spent (the minute guard, the lock, the
 * hour's count), and the PDF refuses the same: a PDF taken here goes to a customer by hand, past Email.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Sending {

	/* ------------------------------------------------------------------ what Email refuses */

	private static function fail_deposit_unread( string $kind ): void {
		self::fail( 'invoice' === $kind
			? __( 'The deposit wording on this invoice could not be checked, so it was not sent. Ask an administrator.', 'zorderz' )
			: __( 'The deposit wording on this estimate could not be checked, so it was not sent. Ask an administrator.', 'zorderz' ), 200, 'deposit_unread' );
	}

	/**
	 * The newest Estimates row of this estimate of the billing system, or null: never a test row. $unread is set to true when
	 * the table could not be read (which is not "no such row").
	 */
	private static function estimate_by_fb_id( string $fb_id, &$unread = false ): ?array {
		$unread = false;
		if ( ! class_exists( 'ZEST_DB' ) || ! self::fb_id_ok( $fb_id ) ) {
			return null;
		}
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE billing_doc_id = %s ORDER BY id DESC LIMIT 5", $fb_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		if ( ! $rows ) {
			$unread = '' !== (string) ( $wpdb->last_error ?? '' );
			return null;
		}
		foreach ( $rows as $r ) {
			if ( empty( $r['pv_test'] ) ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * The price an invoice of the billing system has its deposit measured on: [ minor units, estimate id, unread ]: the
	 * estimate it was made from, where Estimates has that row; 0 where it has none (then only what is over the limit at any price).
	 */
	private static function old_invoice_job( array $copy ): array {
		$id = self::fb_id_ok( $copy['estimate_id'] ?? '' ) ? (string) $copy['estimate_id'] : '';
		if ( '' === $id ) {
			return array( 0, '', false );
		}
		$row = self::estimate_by_fb_id( $id, $unread );
		if ( $unread ) {
			self::log( 'the estimate row behind invoice ' . self::safe_number( (string) ( $copy['number'] ?? '' ) ) . ' could not be read; its deposit limit is not known.' );
			return array( 0, $id, true );
		}
		return array( null !== $row ? self::job_of_row( $row )[0] : 0, $id, false );
	}

	/**
	 * The region's deposit limit, before anything is sent: a document that surely asks for more is refused, one that could
	 * not be checked too; a possible ask holds nothing up. An invoice is measured on the price of the estimate it was made
	 * from. $old, $copy: the billing system's invoice a linked record stands for (an estimate of it: ZEST_Desk_Old::refusal()
	 * is its check). $why, $maker: how the refusal ends for someone who cannot change the document. Answers the price and
	 * the estimate it measured on (the message is measured the same way).
	 */
	private static function deposit_refusal_or_go( array $row, array $body, ?array $old = null, array $copy = array(), string $why = '', string $maker = '' ): array {
		$kind = 'invoice' === ( null !== $old ? (string) $old['kind'] : (string) ( $row['kind'] ?? '' ) ) ? 'invoice' : 'estimate';
		if ( ! class_exists( 'ZEST_Desk_Paper' ) || ( null !== $old && 'invoice' !== $kind ) ) {
			return array( 0, '' );
		}
		$number = (string) ( null !== $old ? ( $old['number'] ?? '' ) : ( $row['number'] ?? '' ) );
		list( $job, $estimate, $unread ) = null !== $old ? self::old_invoice_job( $copy ) : self::job_of_stored( $row, $body );
		if ( $unread ) {
			self::fail_deposit_unread( $kind );
		}
		try {
			$d = ZEST_Desk_Paper::findings( $kind, $number, $body, $job, $estimate );
		} catch ( \Throwable $e ) {
			self::log( 'the deposit wording of ' . self::safe_number( $number ) . ' could not be checked (' . get_class( $e ) . '); not sent.' );
			self::fail_deposit_unread( $kind );
		}
		if ( $d['blocking'] ) {
			self::fail( ZEST_Desk_Paper::refusal( $d['blocking'], $kind, $number, null !== $old ? 'old' : $why, $maker ), 200, 'deposit_over', array(
				'findings' => array_values( array_map( array( __CLASS__, 'finding_out' ), (array) $d['findings'] ) ),
				'limit'    => (string) $d['limit'],
			) );
		}
		return array( $job, $estimate );
	}

	/**
	 * The email's own message, read by the same rule: a sure ask over the limit is refused, and a message the rule cannot
	 * read; a possible one is only answered, to warn about once the email has gone.
	 */
	private static function message_refusal_or_go( string $message, string $kind, string $number, array $body, int $job, string $estimate ): array {
		if ( '' === trim( $message ) || ! method_exists( 'ZEST_Desk_Paper', 'message_findings' ) ) {
			return array();
		}
		try {
			$d = ZEST_Desk_Paper::message_findings( $message, $kind, $number, $body, $job, $estimate );
		} catch ( \Throwable $e ) {
			self::log( 'the deposit wording of the message with ' . self::safe_number( $number ) . ' could not be checked (' . get_class( $e ) . '); not sent.' );
			self::fail( __( 'The deposit wording in your message could not be checked, so it was not sent. Ask an administrator.', 'zorderz' ), 200, 'deposit_unread' );
		}
		$out = array( 'findings' => array_values( array_map( array( __CLASS__, 'finding_out' ), (array) $d['findings'] ) ), 'limit' => (string) $d['limit'] );
		if ( $d['blocking'] ) {
			self::fail( ZEST_Desk_Paper::refusal( $d['blocking'], $kind, $number, 'message' ), 200, 'deposit_over', $out + array( 'part' => 'message' ) );
		}
		return $out['findings'] ? $out : array();
	}

	/** Every text of a price list's items. */
	private static function list_texts( array $list ): array {
		$out = array();
		foreach ( (array) ( $list['items'] ?? array() ) as $it ) {
			$out[] = (string) ( $it['item'] ?? '' );
			$out[] = (string) ( $it['desc'] ?? '' );
		}
		return $out;
	}

	/**
	 * The words to fill in ("[Color]") the price list holds, with every one the desk has served before: a line picked from an
	 * older list is still caught. null when the list could not be read: then any word in square brackets counts, because one
	 * must never reach a customer. A business with no catalogue has none to read, and nothing of its own is held.
	 */
	private static function fill_in_tokens(): ?array {
		if ( ! method_exists( 'ZEST_Desk_Paper', 'fill_ins' ) || ! class_exists( 'ZDZ_Item_Engine' ) ) {
			return null;
		}
		try {
			global $wpdb;
			$list = self::price_list();
			if ( ! $list['items'] && '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			return self::fill_ins_seen( ZEST_Desk_Paper::fill_ins( self::list_texts( $list ) ) );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** These fill-ins and every one served before, kept as words only ("[color]"), written only when there is a new one. */
	private static function fill_ins_seen( array $now ): array {
		$kept = get_option( self::FILL_INS_SEEN, array() );
		$set  = array();
		foreach ( is_array( $kept ) ? array_keys( $kept ) : array() as $k ) {
			if ( is_string( $k ) && '' !== $k && strlen( $k ) <= 64 && '[' === $k[0] ) {
				$set[ $k ] = true;
			}
		}
		if ( array_diff_key( $now, $set ) && count( $set ) < self::FILL_INS_MAX ) {
			$set = array_slice( $set + $now, 0, self::FILL_INS_MAX, true );
			update_option( self::FILL_INS_SEEN, $set, false );
		}
		return $set + $now;
	}

	/** A document whose lines still hold a word of the price list to fill in is never sent. */
	private static function placeholder_refusal_or_go( array $row, array $body, string $why, string $maker, int $uid ): void {
		$lines = (array) ( $body['lines'] ?? array() );
		if ( ! method_exists( 'ZEST_Desk_Paper', 'placeholder' ) || null === ZEST_Desk_Paper::placeholder( $lines ) ) {
			return;   // no word in square brackets at all: the price list is not even read
		}
		$tokens = self::fill_in_tokens();
		$hit    = ZEST_Desk_Paper::placeholder( $lines, $tokens );
		if ( null === $hit ) {
			return;
		}
		$n = (int) $hit[0] + 1;
		if ( null === $tokens ) {
			$number = self::safe_number( (string) ( $row['number'] ?? '' ) );
			self::log( 'the price list could not be read, so every word in square brackets holds an email back; ' . $number . ' was not sent (line ' . $n . ').' );
			self::audit( $uid, 'price_list_unread', 'the price list could not be read, so ' . $number . ' was not emailed (line ' . $n . ' has a word in square brackets)', array( 'number' => $number, 'line' => $n ) );
		}
		$words = sprintf( ZEST_Desk_Words::say( null === $tokens ? 'PLACEHOLDER_UNREAD' : 'PLACEHOLDER_LEFT' ), $n, self::cut( (string) $hit[1] ) );
		self::fail( self::with_true_end( $words, $why, $maker ), 200, 'placeholder' );
	}

	/** An estimate that should carry the payment schedule goes only with a right one; never asked of one the customer approved. */
	private static function schedule_refusal_or_go( array $row, array $body, string $why, string $maker ): void {
		if ( 'estimate' !== ( $row['kind'] ?? '' ) || ! class_exists( 'ZEST_Desk_Paper' ) || self::approved( $row ) ) {
			return;
		}
		$doc = ZEST_Desk_Paper::fb_doc( 'estimate', (string) ( $row['number'] ?? '' ), $body );
		$no  = ZEST_Desk_Paper::schedule_wanted( $doc ) ? ZEST_Desk_Paper::schedule_refusal( $doc ) : null;
		if ( null !== $no ) {
			self::fail( self::with_true_end( (string) $no[1], $why, $maker ), 200, (string) $no[0] );
		}
	}

	/**
	 * Everything Email refuses a document itself for, in its order; ends the request when it does. $download: a PDF is asked
	 * for (one difference: an estimate already accepted may still be downloaded). Answers the price and the estimate its
	 * deposit was measured on.
	 */
	private static function document_refusal_or_go( int $uid, array $row, array $body, ?array $old, bool $download = false ): array {
		if ( null === $old ) {
			$why   = self::why_not_changed( $uid, $row );
			$maker = self::maker_for_end( $why, $row );
			$job   = self::deposit_refusal_or_go( $row, $body, null, array(), $why, $maker );
			self::schedule_refusal_or_go( $row, $body, $why, $maker );
			self::placeholder_refusal_or_go( $row, $body, $why, $maker, $uid );
			return $job;
		}
		$doc = ZEST_Desk_Old::doc( $uid, (string) $old['kind'], (string) $old['id'], true );
		if ( null === $doc ) {
			self::old_none( $uid, $old );
		}
		$no = ZEST_Desk_Old::refusal( $doc, 'send' );
		if ( $download && null !== $no && 'accepted' === $no['code'] ) {
			$no = $doc['no'] ?? ( ! empty( $doc['stale'] ) ? array( 'code' => 'stale', 'message' => self::old_words( 'STALE' ) ) : ZEST_Desk_Old::deposit_refusal( $doc ) );
		}
		if ( null !== $no ) {
			self::fail( (string) $no['message'], 200, (string) $no['code'] );
		}
		if ( self::old_changed( $old, $doc ) ) {
			self::fail( self::old_words( 'CHANGED' ), 200, 'changed_since' );
		}
		if ( ZEST_Desk_Old::history_reworded( $doc, $body ) ) {
			self::fail( self::old_words( 'H_REWORDED' ), 200, 'changed_since' );
		}
		return self::deposit_refusal_or_go( $row, $body, $old, $doc );
	}

	/**
	 * Would Email refuse this desk-made document for good: nobody can change it any more, and it holds a word to fill in or
	 * lacks the payment schedule it should have? Asked for the screens, without ending the request. (The deposit limit is
	 * answered beside the document.)
	 */
	private static function locked_refused( array $row, array $body ): bool {
		if ( ( self::waits_here( $row ) && ! self::approved( $row ) ) || ! class_exists( 'ZEST_Desk_Paper' ) ) {
			return false;
		}
		$lines = (array) ( $body['lines'] ?? array() );
		if ( null !== ZEST_Desk_Paper::placeholder( $lines ) && null !== ZEST_Desk_Paper::placeholder( $lines, self::fill_in_tokens() ) ) {
			return true;
		}
		if ( 'estimate' !== ( $row['kind'] ?? '' ) || self::approved( $row ) ) {
			return false;
		}
		$doc = ZEST_Desk_Paper::fb_doc( 'estimate', (string) ( $row['number'] ?? '' ), $body );
		return ZEST_Desk_Paper::schedule_wanted( $doc ) && null !== ZEST_Desk_Paper::schedule_refusal( $doc );
	}

	/* ------------------------------------------------------------------ the customer's link */

	/**
	 * The document's one link for its customer, to this site's own page for it (ZEST_Desk_View), or '' when there can be none:
	 * a void, the store not answering, a site whose address cannot carry it. One that has run out is cleared first, so the
	 * email carries a new one and the old one stays dead.
	 *
	 * The token is made here and given to the store twice over: its SHA-256 (the page asks by it) and the token itself, sealed
	 * with the document's id, which only this site can open. The store keeps the first it is given, so every email of a
	 * document carries the same link; the id inside the seal is checked, so another document's token is never used. It is
	 * never logged: the link is the key to the page.
	 */
	public static function customer_link( array $row, int $by = 0 ): string {
		$id   = (string) ( $row['id'] ?? '' );
		$kind = (string) ( $row['kind'] ?? '' );
		if ( ! in_array( $kind, array( 'estimate', 'invoice' ), true ) || 'void' === ( $row['status'] ?? '' ) || ! preg_match( self::ID_RE, $id ) || ! class_exists( 'ZEST_Desk_View' ) ) {
			return '';
		}
		$number = self::safe_number( (string) ( $row['number'] ?? '' ) );
		if ( ! self::can_link( $kind ) ) {
			self::log( 'this site\'s address cannot carry the customer\'s link (it must be https, with no port); ' . $number . ' goes without it.' );
			return '';
		}
		if ( ZEST_Desk_View::link_expired( $row ) ) {
			// only the link this row had: one made meanwhile by another email is not touched
			$gone = ZEST_Docs_Gate::call( 'doc.unview', array( 'id' => $id, 'by' => $by, 'view_at' => (string) $row['view_at'] ) );
			if ( empty( $gone['ok'] ) ) {
				self::log( 'the expired link of ' . $number . ' was not cleared (' . self::safe_code( (string) ( $gone['error'] ?? '' ) ) . '); this email carries the link the store has.' );
			}
		}
		$why = '';
		for ( $try = 0; $try < 2; $try++ ) {
			$token  = (string) ZEST_Desk_View::new_token();
			$sealed = '' !== $token ? ZEST_Docs_Gate::seal( array( 't' => $token, 'id' => $id ) ) : '';
			if ( '' === $sealed ) {
				return '';
			}
			$r = ZEST_Docs_Gate::call( 'doc.view', array( 'id' => $id, 'view_hash' => hash( 'sha256', $token ), 'view_sealed' => $sealed ) + ( $by > 0 ? array( 'by' => $by ) : array() ) );
			if ( ! empty( $r['ok'] ) ) {
				$back = ZEST_Docs_Gate::unseal( (string) ( $r['result']['doc']['view_sealed'] ?? '' ) );
				$t    = is_array( $back ) && $id === (string) ( $back['id'] ?? '' ) ? (string) ( $back['t'] ?? '' ) : '';
				$url  = ZEST_Desk_View::token_ok( $t ) ? (string) ZEST_Desk_View::url( $t, $kind ) : '';
				if ( ! self::link_shape_ok( $url, $kind ) ) {
					self::log( 'the store\'s link for ' . $number . ' could not be opened on this site; the email goes without it.' );
					return '';
				}
				return $url;
			}
			$why = (string) ( $r['error'] ?? 'error' );
			if ( 'view_taken' !== $why ) {
				break;
			}
		}
		self::log( 'no customer link for ' . $number . ' (' . self::safe_code( $why ) . '); the email goes without it.' );
		return '';
	}

	/**
	 * The customer's email address on a document that was emailed is about to be corrected: the link that went to the old one is
	 * turned off first, so that whoever has that address does not read on. false: it could not be, so nothing may be saved. The
	 * next email makes a new link.
	 */
	private static function old_link_off( array $row, array $had, string $email, int $by ): bool {
		$was = strtolower( trim( (string) ( $had['customer']['email'] ?? '' ) ) );
		if ( '' === $was || strtolower( trim( $email ) ) === $was || '' === (string) ( $row['emailed_at'] ?? '' ) || '' === (string) ( $row['view_at'] ?? '' ) ) {
			return true;
		}
		$gone = ZEST_Docs_Gate::call( 'doc.unview', array( 'id' => (string) $row['id'], 'by' => $by, 'view_at' => (string) $row['view_at'] ) );
		self::log( 'the link of ' . self::safe_number( (string) ( $row['number'] ?? '' ) ) . ( empty( $gone['ok'] ) ? ' could not be turned off' : ' was turned off' ) . ': its customer\'s address is corrected.' );
		return ! empty( $gone['ok'] );
	}

	/**
	 * Is this a customer's link exactly as the desk sends one: https://<this site's host>/estimate/<43 characters>/ or
	 * /invoice/<43 characters>/ (the last slash optional), no port or query? Where WordPress is in a sub-folder, that folder
	 * and no other comes first. With $kind, that document's own only.
	 */
	public static function link_shape_ok( string $url, string $kind = '' ): bool {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( $host ) : '';
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' === $host || 1 !== preg_match( '#^https://([^/?\#]*)(?-i:' . preg_quote( $home, '#' ) . ')/(estimate|invoice)/[A-Za-z0-9_-]{43}/?\z#i', $url, $m ) || strtolower( $m[1] ) !== $host ) {
			return false;
		}
		return in_array( $m[2], '' === $kind ? array( 'estimate', 'invoice' ) : array( $kind ), true );
	}

	/** Can an email of this kind of document carry its link from this site's address? */
	private static function can_link( string $kind ): bool {
		return class_exists( 'ZEST_Desk_View' ) && self::link_shape_ok( (string) ZEST_Desk_View::url( str_repeat( 'A', 43 ), $kind ), $kind );
	}

	/* ------------------------------------------------------------------ the email */

	/** Was this document emailed less than a minute ago, by the store's own record? */
	private static function just_sent( $row ): bool {
		$at = strtotime( (string) ( is_array( $row ) ? ( $row['emailed_at'] ?? '' ) : '' ) );
		return $at && time() - $at < self::MAIL_GAP_S;
	}

	/**
	 * The store told that this document was emailed just now: its last email is what the customer's link counts its days
	 * from. When no sure answer came the document is read, and told once more only if the store has no email of this
	 * minute (never counted twice).
	 */
	private static function record_emailed( string $id, int $uid ): array {
		$began = time();
		$r     = ZEST_Docs_Gate::call( 'doc.emailed', array( 'id' => $id, 'by' => $uid ) );
		if ( ! ZEST_Docs_Gate::maybe_saved( $r ) ) {
			return $r;
		}
		$g  = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) );
		$at = ! empty( $g['ok'] ) ? strtotime( (string) ( $g['result']['doc']['emailed_at'] ?? '' ) ) : false;
		if ( $at && $at >= $began - 30 ) {
			return $g;   // it did, and its answer was lost
		}
		return empty( $g['ok'] ) ? $r : ZEST_Docs_Gate::call( 'doc.emailed', array( 'id' => $id, 'by' => $uid ) );
	}

	/** Who sent which document, to an address at which domain (never the address), and which way it went. */
	private static function audit_emailed( int $uid, string $number, string $to, string $via ): void {
		$domain = (string) substr( (string) strrchr( $to, '@' ), 1 );
		$number = self::safe_number( $number );
		$way    = array( 'site' => 'from the site', 'mailbox' => 'from their own mailbox', 'unsure' => 'from their own mailbox (it may have gone)' );
		self::audit( $uid, 'emailed', 'emailed ' . $number . ' to an address at ' . $domain . ', ' . $way[ $via ], array( 'number' => $number, 'domain' => $domain, 'via' => $via ) );
	}

	/**
	 * The email from the person's own mailbox (the Inbox app), so a reply lands beside it: 'ok'; 'unsure' (it may have
	 * gone); 'refused' (the address was not taken); 'site' (nothing left the mailbox, or there is no Inbox: the site sends).
	 */
	private static function from_mailbox( int $uid, string $to, string $subject, string $text, string $html, string $number ): string {
		if ( ! has_filter( 'zib_app_send' ) ) {
			return 'site';
		}
		$res = apply_filters( 'zib_app_send', null, $uid, array( 'app' => 'desk', 'to' => $to, 'subject' => $subject, 'body' => $text, 'html' => $html ) );
		if ( null === $res ) {
			return 'site';
		}
		if ( ! is_array( $res ) ) {
			return 'unsure';
		}
		if ( ! empty( $res['ok'] ) ) {
			return 'ok';
		}
		$why = (string) ( $res['reason'] ?? 'error' );
		if ( 'unsure' === $why || 'no-recipients' === $why ) {
			return 'unsure' === $why ? 'unsure' : 'refused';
		}
		self::log( self::safe_number( $number ) . ' could not go from the person\'s mailbox (' . self::safe_code( str_replace( '-', '_', $why ), 20 ) . '); the site sends it instead.' );
		return 'site';
	}

	/** The email from the site: from the company's own sender for documents, a reply reaching the person who sent it. */
	private static function from_site( int $uid, string $to, string $subject, string $html ): bool {
		$who     = get_userdata( $uid );
		$from    = class_exists( 'ZDZ_Business_Profile' ) ? (array) ZDZ_Business_Profile::sender( 'documents' ) : array();
		$bare    = static function ( string $s ): string {
			return trim( str_replace( array( '"', "\r", "\n", '<', '>', ',', ';' ), '', $s ) );
		};
		$name    = $bare( (string) ( $from['name'] ?? '' ) );
		$name    = '' !== $name ? $name : $bare( self::business_name() );
		$address = (string) ( $from['email'] ?? '' );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$as_name  = static function () use ( $name ) {
			return $name;
		};
		$as_email = static function ( $was ) use ( $address ) {
			return is_email( $address ) ? $address : $was;
		};
		add_filter( 'wp_mail_from_name', $as_name, 99 );   // for this send only
		add_filter( 'wp_mail_from', $as_email, 99 );
		try {
			return ZDZ_Mail_Address::send( static function ( $reply ) use ( $to, $subject, $html, $headers, $who ) {
				if ( '' !== $reply ) {
					$headers[] = 'Reply-To: ' . ZDZ_Mail_Address::name( $who->display_name ) . ' <' . $reply . '>';
				}
				return null !== self::$mailer ? (bool) call_user_func( self::$mailer, $to, $subject, $html, $headers ) : (bool) wp_mail( $to, $subject, $html, $headers );
			}, $who ? (string) $who->user_email : '' )['sent'];
		} catch ( \Throwable $e ) {
			self::log( 'the site\'s mailer failed (' . get_class( $e ) . ').' );
			return false;
		} finally {
			remove_filter( 'wp_mail_from_name', $as_name, 99 );
			remove_filter( 'wp_mail_from', $as_email, 99 );
		}
	}

	/**
	 * zest_desk_email: the document to its customer. To the address on the document only: to send it elsewhere, the address is
	 * changed on the document first, where it is kept. A document of the billing system goes to the address typed for it.
	 */
	public static function ajax_email(): void {
		$uid                       = self::gate();
		$id                        = self::arg( 'id', 40 );
		list( $row, $body, $pays ) = self::open_doc( $uid, $id );
		$old                       = self::is_linked_row( $row ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
		if ( self::of_estimates( $body ) && ! self::$request instanceof ZEST_Desk_Inside ) {
			self::fail( __( 'This estimate is approved and sent in Estimates: open it there.', 'zorderz' ), 200, 'in_estimates' );
		}
		if ( 'void' === ( $row['status'] ?? '' ) ) {
			self::fail( __( 'This document was voided, so it cannot be emailed.', 'zorderz' ), 200, 'void' );
		}
		if ( null === $old ) {
			$to = (string) ( $body['customer']['email'] ?? '' );
			if ( '' === $to ) {
				self::fail( __( 'Add the customer\'s email to the document first (Edit), then send it.', 'zorderz' ), 200, 'no_email' );
			}
			if ( strtolower( sanitize_email( self::arg( 'to', 200 ) ) ) !== strtolower( $to ) ) {
				self::fail( __( 'The desk emails the customer on the document only. To send it to another address, change the customer\'s email on the document first.', 'zorderz' ), 200, 'bad_email' );
			}
			list( $job, $estimate ) = self::document_refusal_or_go( $uid, $row, $body, null );
			$number                 = (string) ( $row['number'] ?? '' );
		} else {
			list( $job, $estimate ) = self::document_refusal_or_go( $uid, $row, $body, $old );
			$to                     = self::typed_or_fail( true );
			$number                 = (string) ( $old['number'] ?? '' );
		}
		$kind    = 'invoice' === ( $row['kind'] ?? '' ) ? 'invoice' : 'estimate';
		$message = self::cut( self::text( self::arg( 'message', 3000 ), 2000 ) );
		$warn    = self::message_refusal_or_go( $message, $kind, $number, $body, $job, $estimate );

		// One press, one email: a lock the database takes in one step, and the store's own record read again under it.
		$soon = __( 'This was emailed less than a minute ago. Wait a moment before sending it again.', 'zorderz' );
		if ( self::just_sent( $row ) ) {
			self::fail( $soon );
		}
		$key  = 'zest_desk_mail_' . $id;
		$lock = self::take_once( $key, self::MAIL_LOCK_S );
		if ( '' === $lock ) {
			self::fail( __( 'This is being emailed right now.', 'zorderz' ), 200, 'busy' );
		}
		$again = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $id ) );
		$now   = ! empty( $again['ok'] ) && is_array( $again['result']['doc'] ?? null ) ? $again['result']['doc'] : $row;
		if ( self::just_sent( $now ) ) {
			self::release_once( $key, $lock );
			self::fail( $soon );
		}
		$counts = self::is_admin( $uid ) ? array() : self::mail_keys( $uid );
		$over   = $counts ? self::count_email( $uid, 1, $counts ) : '';
		if ( '' !== $over ) {
			self::release_once( $key, $lock );
			self::fail( $over, 200, 'limited' );
		}
		$give_back = static function () use ( $key, $lock, $counts, $uid ): void {   // nothing went: the lock and the hour's slot return
			self::release_once( $key, $lock );
			if ( $counts ) {
				self::count_email( $uid, -1, $counts );
			}
		};

		$doc = self::customer_doc( $row, $body, $pays );   // the very document its page shows
		if ( class_exists( 'ZEST_Desk_Paper' ) ) {
			$doc['notes'] = ZEST_Desk_Paper::email_notes( (string) $doc['notes'] );   // no other address than the one link
		}
		if ( ! self::texts_checked() ) {
			$give_back();
			self::fail( ZEST_Desk_Words::say( 'CODES_UNREAD' ), 200, 'codes_unread' );
		}
		$sender  = self::name_of( $uid );
		$subject = self::title( $doc );
		$link    = self::customer_link( $now, $uid );   // asked with the row as it is now, under the lock
		$html    = self::email_html( $doc, $message, $sender, self::business(), $link );
		$via     = 'mailbox';
		$went    = self::from_mailbox( $uid, $to, $subject, self::email_text( $doc, $message, $sender, $link ), $html, $number );
		if ( 'unsure' === $went ) {
			// It may have gone: never sent again by itself, from the mailbox or from the site. It is recorded as emailed, so the
			// minute guard holds; the lock runs out by itself and the slot in the hour stays used.
			self::record_emailed( $id, $uid );
			self::audit_emailed( $uid, $number, $to, 'unsure' );
			self::fail( __( 'It may have gone from your mailbox. Look in your Sent folder before sending it again.', 'zorderz' ), 200, 'unsure', array( 'maybe' => true, 'via' => 'mailbox', 'link' => '' !== $link ) );
		}
		if ( 'refused' === $went ) {
			$give_back();
			self::fail( __( 'The customer\'s email address was not accepted. Check it with Edit, then send it again.', 'zorderz' ), 200, 'bad_email' );
		}
		if ( 'site' === $went ) {
			$via = 'site';
			if ( ! self::from_site( $uid, $to, $subject, $html ) ) {
				$give_back();
				self::fail( __( 'The email could not be sent. Check the address and try again; if it fails again, tell an administrator.', 'zorderz' ), 200, 'not_sent' );
			}
		}

		$r = self::record_emailed( $id, $uid );
		if ( ! empty( $r['ok'] ) ) {
			self::release_once( $key, $lock );   // from here the store's own record is the minute guard; unrecorded, the lock stays and runs out
		} else {
			self::log( self::safe_number( $number ) . ' was emailed, but the store did not record it.' );
		}
		self::audit_emailed( $uid, $number, $to, $via );
		self::log( self::safe_number( $number ) . ' emailed to its customer by user ' . $uid . ', via ' . $via . '.' );
		if ( null !== $old ) {
			self::old_sent_to( $id, $to );
			self::old_sent_counts( $uid, $id, $old );
			self::audit( $uid, 'old_resend', 're-sent the billing system\'s ' . $kind . ' #' . self::safe_number( $number ), array( 'kind' => $kind, 'number' => self::safe_number( $number ) ) );
		}
		if ( class_exists( 'ZEST_Desk_Lead' ) ) {   // the CRM lead of a desk document, from its first email: queued, never waited for
			try {
				ZEST_Desk_Lead::queue_first_email( $row, $body, $uid );
			} catch ( \Throwable $e ) {
				self::log( 'the CRM lead of ' . self::safe_number( $number ) . ' was not queued (' . get_class( $e ) . ').' );
			}
		}
		$doc = ! empty( $r['ok'] ) && is_array( $r['result']['doc'] ?? null ) ? $r['result']['doc'] : array();
		self::answer( array(
			'emailed_at'    => (string) ( $doc['emailed_at'] ?? gmdate( 'Y-m-d\TH:i:s\Z' ) ),
			'emailed_count' => (int) ( $doc['emailed_count'] ?? (int) ( $row['emailed_count'] ?? 0 ) + 1 ),
			'via'           => $via,
			'link'          => '' !== $link,
		) + ( $warn ? array( 'message_deposit' => $warn ) : array() ) );
	}

	/* ------------------------------------------------------------------ payments */

	/** The document again, as zest_desk_get answers it, after something was recorded on it. */
	private static function send_document( int $uid, string $id ): void {
		list( $row, $body, $pays ) = self::open_doc( $uid, $id );
		self::answer( self::shape( $uid, $row, $body, $pays ) );
	}

	/** The id of this payment: the page's own (one per form, so a press repeated records it once), else one drawn here. */
	private static function new_pay_id(): string {
		$id = self::arg( 'pay_id_new', 30 );
		if ( preg_match( '/^p_[a-z2-7]{20}\z/', $id ) ) {
			return $id;
		}
		$id = 'p_';
		for ( $i = 0; $i < 20; $i++ ) {
			$id .= 'abcdefghijklmnopqrstuvwxyz234567'[ random_int( 0, 31 ) ];
		}
		return $id;
	}

	/** zest_desk_pay: a payment recorded on an invoice, once however often the press is repeated. */
	public static function ajax_pay(): void {
		$uid                       = self::gate();
		$id                        = self::arg( 'id', 40 );
		list( $row, $body, $pays ) = self::open_doc( $uid, $id );
		if ( 'invoice' !== ( $row['kind'] ?? '' ) ) {
			self::fail( ZEST_Docs_Gate::message_for( 'not_invoice' ), 200, 'not_invoice' );
		}
		$cap    = null;
		$linked = self::is_linked_row( $row );
		if ( $linked ) {   // the billing system's invoice, as this site's copy has it now; never more than it says is still owed
			$no = self::old_pay_no( $uid, $body, $pays, $cap );
			if ( null !== $no ) {
				self::fail( (string) $no['message'], 200, (string) $no['code'] );
			}
		}
		$amount = ZEST_Docs_Gate::typed_cents( self::arg( 'amount', 20 ) );
		if ( null === $amount || $amount <= 0 || $amount > self::money_max( 'total' ) ) {
			self::fail( __( 'Type the amount paid.', 'zorderz' ) . ( null === $amount ? self::type_it_like( true ) : '' ) );
		}
		if ( null !== $cap && $amount > $cap ) {
			/* translators: %s: an amount of money */
			self::fail( sprintf( __( 'That is more than is still owed on this invoice (%s).', 'zorderz' ), self::dollars( ZEST_Docs_Gate::money( $cap ) ) ), 200, 'over' );
		}
		$how    = self::pay_methods();
		$method = self::arg( 'method', 24 );
		if ( ! isset( $how[ $method ] ) ) {
			/* translators: %s: the ways to pay, separated by commas */
			self::fail( sprintf( __( 'Choose how it was paid: %s.', 'zorderz' ), implode( ', ', array_column( $how, 'label' ) ) ) );
		}
		$paid_on = self::arg( 'paid_on', 10 );
		$today   = self::day();
		if ( null === self::real_date( $paid_on ) || $paid_on > $today || $paid_on < gmdate( 'Y-m-d', strtotime( $today . ' -1 year' ) ) ) {
			self::fail( __( 'The date paid does not look right.', 'zorderz' ) );
		}
		$args = array(
			'id'           => self::new_pay_id(),
			'doc_id'       => $id,
			'amount_cents' => $amount,
			'paid_on'      => $paid_on,
			'method'       => $method,
			'sealed'       => ZEST_Docs_Gate::seal( array(
				'check_no' => $how[ $method ]['number'] ? self::line( self::arg( 'check_no', 60 ), 30 ) : '',
				'note'     => self::text( self::arg( 'note', 600 ), 500 ),
				'by_name'  => self::name_of( $uid ),
			) ),
			'created_by'   => $uid,
		);
		$r    = ZEST_Docs_Gate::call( 'pay.add', $args );
		if ( ZEST_Docs_Gate::maybe_saved( $r ) ) {
			$r = ZEST_Docs_Gate::call( 'pay.add', $args );   // the same id: the store records it once
		}
		$got = self::must( $r )['pay'] ?? null;
		// An id the store already had must be this same payment, never another one shown as if just recorded.
		if ( is_array( $got ) && array( (int) ( $got['amount_cents'] ?? 0 ), (int) ( $got['created_by'] ?? 0 ), (string) ( $got['method'] ?? '' ), (string) ( $got['paid_on'] ?? '' ) ) !== array( $amount, $uid, $method, $paid_on ) ) {
			self::fail( ZEST_Docs_Gate::message_for( 'id_taken' ), 200, 'id_taken' );
		}
		self::log( 'a payment (' . $method . ') recorded on ' . self::safe_number( (string) $row['number'] ) . ' by user ' . $uid . '.' );
		if ( $linked ) {
			self::mark_old_draft( $id, ZEST_Desk_Old::old_of_body( $body ), false );
		}
		self::send_document( $uid, $id );
	}

	/** zest_desk_pay_void: takes back a payment, by who recorded it or an administrator, until the billing system has it. */
	public static function ajax_pay_void(): void {
		$uid              = self::gate();
		$id               = self::arg( 'id', 40 );
		$pay_id           = self::arg( 'pay_id', 40 );
		list( , , $pays ) = self::open_doc( $uid, $id );
		$pay              = null;
		foreach ( $pays as $p ) {
			$pay = (string) ( $p['id'] ?? '' ) === $pay_id ? $p : $pay;
		}
		if ( null === $pay ) {
			self::fail( __( 'That payment was not found.', 'zorderz' ), 200, 'not_found' );
		}
		if ( ! self::is_admin( $uid ) && (int) ( $pay['created_by'] ?? 0 ) !== $uid ) {
			self::fail( __( 'Only the person who recorded it or an administrator can void this payment.', 'zorderz' ), 200, 'not_yours' );
		}
		if ( self::unsettled( $pay_id ) ) {
			self::fail( ZEST_Docs_Gate::message_for( 'locked' ), 200, 'locked' );
		}
		self::must( ZEST_Docs_Gate::call( 'pay.void', array( 'id' => $pay_id, 'by' => $uid ) ) );
		self::send_document( $uid, $id );
	}

	/* ------------------------------------------------------------------ voids, the link, the PDF */

	/** zest_desk_void: a document taken back, by its maker or an administrator (the store refuses one with payments, or one that has gone on). */
	public static function ajax_void(): void {
		$uid                = self::gate();
		$id                 = self::arg( 'id', 40 );
		list( $row, $body ) = self::open_doc( $uid, $id );
		if ( self::of_estimates( $body ) ) {
			self::fail( __( 'This estimate is kept in Estimates. To take it off the lists, open it there.', 'zorderz' ), 200, 'in_estimates' );
		}
		if ( self::is_linked_row( $row ) ) {
			self::fail( sprintf( ZEST_Desk_Words::say( 'OLD_NO_VOID' ), self::billing_name() ), 200, 'linked' );
		}
		if ( ! self::is_admin( $uid ) && (int) ( $row['created_by'] ?? 0 ) !== $uid ) {
			self::fail( __( 'Only its maker or an administrator can void this.', 'zorderz' ), 200, 'not_yours' );
		}
		if ( self::unsettled( $id ) ) {
			self::fail( ZEST_Docs_Gate::message_for( 'locked' ), 200, 'locked' );
		}
		self::must( ZEST_Docs_Gate::call( 'doc.void', array( 'id' => $id, 'by' => $uid ) ) );
		self::log( self::safe_number( (string) $row['number'] ) . ' voided by user ' . $uid . '.' );
		self::send_document( $uid, $id );
	}

	/** Who may turn a document's link off: its maker, or an administrator. */
	private static function may_turn_off( int $uid, array $row ): bool {
		return $uid > 0 && ( self::is_admin( $uid ) || (int) ( $row['created_by'] ?? 0 ) === $uid );
	}

	/**
	 * zest_desk_link_off: the customer's link stops at once, and the next email makes a new one. It takes Email's own lock, so
	 * it never crosses an email on its way out, and names the link the page showed, so one made since is not the one turned off.
	 */
	public static function ajax_link_off(): void {
		$uid         = self::gate();
		$id          = self::arg( 'id', 40 );
		list( $row ) = self::open_doc( $uid, $id );
		if ( ! self::may_turn_off( $uid, $row ) ) {
			self::fail( ZEST_Desk_Words::say( 'OFF_NOT_YOURS' ), 200, 'not_yours' );
		}
		$since = self::arg( 'since', 30 );
		$key   = 'zest_desk_mail_' . $id;
		$lock  = self::take_once( $key, self::MAIL_LOCK_S );
		if ( '' === $lock ) {
			self::fail( ZEST_Desk_Words::say( 'OFF_BUSY' ), 200, 'busy' );
		}
		$args = array( 'id' => $id, 'by' => $uid ) + ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $since ) ? array( 'view_at' => $since ) : array() );
		$r    = ZEST_Docs_Gate::call( 'doc.unview', $args );
		if ( ZEST_Docs_Gate::maybe_saved( $r ) ) {
			$r = ZEST_Docs_Gate::call( 'doc.unview', $args );   // turning it off twice is once
		}
		self::release_once( $key, $lock );
		if ( 'changed' === ( $r['error'] ?? '' ) ) {
			self::fail( ZEST_Desk_Words::say( 'OFF_CHANGED' ), 200, 'link_changed' );
		}
		self::must( $r );
		self::log( 'the customer\'s link of ' . self::safe_number( (string) $row['number'] ) . ' turned off by user ' . $uid . '.' );
		self::send_document( $uid, $id );
	}

	/** zest_desk_pdf: the document's PDF, the customer's own copy; refused for whatever Email refuses it for. Nothing is recorded. */
	public static function ajax_pdf(): void {
		$uid                       = self::gate();
		list( $row, $body, $pays ) = self::open_doc( $uid, self::arg( 'id', 40 ) );
		if ( 'void' === ( $row['status'] ?? '' ) ) {
			self::fail( ZEST_Desk_Words::say( 'PDF_VOID' ), 200, 'void' );
		}
		self::$fail_lead = ZEST_Desk_Words::say( 'PDF_AS_EMAIL' );
		try {
			self::document_refusal_or_go( $uid, $row, $body, self::is_linked_row( $row ) ? ZEST_Desk_Old::old_of_body( $body ) : null, true );
		} finally {
			self::$fail_lead = '';
		}
		$doc = self::customer_doc( $row, $body, $pays );
		if ( ! self::texts_checked() ) {
			self::fail( ZEST_Desk_Words::say( 'CODES_UNREAD' ), 200, 'codes_unread' );
		}
		$r = self::customer_pdf( $doc );
		if ( empty( $r['ok'] ) ) {
			$why   = (string) ( $r['why'] ?? '' );
			$words = array( 'letters' => 'PDF_LETTERS', 'long' => 'PDF_LONG', 'tall' => 'PDF_TALL' );
			self::fail( isset( $words[ $why ] ) ? sprintf( ZEST_Desk_Words::say( $words[ $why ] ), (string) ( $r['char'] ?? '' ) ) : ZEST_Desk_Words::say( 'PDF_FAILED' ), 200, 'pdf_' . ( isset( $words[ $why ] ) ? $why : 'error' ) );
		}
		self::answer( array( 'filename' => $r['filename'], 'pdf' => base64_encode( $r['pdf'] ) ) );
	}
}
