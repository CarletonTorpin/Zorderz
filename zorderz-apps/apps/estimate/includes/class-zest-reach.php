<?php
/**
 * ZEST_Reach - Send an email, Send a text and Call them, on an open estimate: the customer's contact, the facts a
 * message may use, and the record of every draft.
 *
 * The words themselves are ZEST_Reach_Words'; the requests are ZEST_Reach_Ajax's.
 *
 *   contact()  the customer's email, the number to text and the number to call, as this site holds them now: the
 *              estimate's own first, then this site's copy of the billing system's client. No call to either system.
 *   facts()    all a draft may use: the customer's first name, the estimate's number, when it was sent, whether it was
 *              opened, up to three of its lines by NAME (never an amount, never the location line), where it stands in
 *              the follow-up rhythm, and the sender's first name and phone. Nothing else about anyone.
 *   the table  zest_reach, one row a draft. It is reserved before the Ai is asked (so the day's cap counts a draft that
 *              failed), then 'draft' -> 'sending' by ONE update (a second press loses) -> 'sent' or 'unsure' (it may have
 *              gone) or back to 'draft' (nothing went). An 'unsure' one, or a 'sending' one whose request died, is settled
 *              by its owner: it went ('sent'), or it did not ('failed': never sent again from that draft).
 *              The Ai's own words are kept apart from the edited ones (ai_subject, ai_body): only those are ever compared
 *              with another draft or quoted back to the Ai, never what a person typed.
 *
 * Every function here that says "Pure" reads nothing and writes nothing.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Reach {

	const KINDS = array( 'email', 'text', 'call' );
	/** Drafts (emails and texts together) one person may have written in one UTC day. */
	const DRAFTS_PER_DAY = 40;
	const SUBJECT_MAX    = 200;
	const BODY_MAX       = 10000;
	/** A text is short: a phone splits anything longer into several messages. */
	const TEXT_MAX       = 480;
	const COMPARE_MAX    = 30;
	/** A draft older than this can no longer be sent (the estimate may have moved on): write a new one. */
	const DRAFT_LIFE_S   = 86400;
	/** A 'sending' row older than this may have gone (its request died): its owner is asked whether it went. */
	const SENDING_STALE_S = 300;
	/** A second email to one customer within this long goes only on the person's say. */
	const RESEND_WINDOW_S = 86400;
	const PLACEHOLDER    = '/\[[^\]\n]{1,40}\]/u';
	const LEFTOVER_CODE  = '/[⟦⟧]/u';
	const RESERVED       = 'reserved';

	/** @var int|null tests: the clock (a Unix time) */
	public static $now = null;

	/** Does the code of a private detail still stand in these words, in whatever brackets? */
	public static function left_code( string $words ): bool {
		return 1 === preg_match( self::LEFTOVER_CODE, $words ) || ( class_exists( 'ZDZ_Private_Codes' ) && ZDZ_Private_Codes::in_words( $words ) );
	}

	/* ================================================================ the table */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_reach';
	}

	public static function schema( string $prefix, string $charset ): string {
		return "CREATE TABLE {$prefix}zest_reach (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			estimate_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			kind VARCHAR(10) NOT NULL DEFAULT '',
			stage VARCHAR(20) NOT NULL DEFAULT '',
			state VARCHAR(10) NOT NULL DEFAULT 'failed',
			first_name VARCHAR(80) NOT NULL DEFAULT '',
			subject VARCHAR(255) NOT NULL DEFAULT '',
			body TEXT NOT NULL,
			ai_subject VARCHAR(255) NOT NULL DEFAULT '',
			ai_body TEXT NOT NULL,
			close_to TINYINT(4) NOT NULL DEFAULT 0,
			to_addr VARCHAR(190) NOT NULL DEFAULT '',
			edited TINYINT(4) NOT NULL DEFAULT 0,
			model VARCHAR(40) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			sent_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_estimate (estimate_id),
			KEY idx_user_day (user_id, created_at),
			KEY idx_kind (kind, id)
		) {$charset};";
	}

	/** Make the table when it is missing (files copied over an install whose upgrade pass has not run yet). */
	public static function ensure_table(): void {
		global $wpdb;
		$t = self::table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( self::schema( $wpdb->prefix, $wpdb->get_charset_collate() ) );
		}
	}

	/* ================================================================ clocks */

	public static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/** The time $ago seconds before now, as the table keeps it (UTC). */
	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', self::now() - $ago );
	}

	/* ================================================================ the customer */

	/** Words that make a customer's name a household, a company or a trust, never a person's first name. */
	const NOT_A_PERSON = '/\b(residence|household|family|trust|estate|hoa|association|assoc|llc|inc|corp|corporation|co|company|gmbh|pty|plc|properties|property|management|mgmt|apartments|church|school|college|university|llp|lp|ltd|limited|builders?|building|construction|contractors?|contracting|realty|real estate|homes|landscaping|partners|group|services|solutions|enterprises|holdings|ministries|club|center|centre|hotel|inn|restaurant|cafe|shop|store|studio|clinic|office|investments|rentals|development|design)\b/i';

	/** Titles that lead a surname ("Mrs. Example"). */
	const TITLE = '/^(mr|mrs|ms|miss|mx|dr|prof|rev|sir|madam|st|ste|saint|fr|sr|jr)$/iu';

	/**
	 * Pure. A first name a greeting can use, or '' when there is none to be sure of (a surname must reach neither the
	 * greeting nor the Ai).
	 *   $whole true   the customer's whole name as the estimate holds it: a first and a last name must both be there, no
	 *                 title may lead it, and it must name no household or company
	 *   $whole false  the billing system's own first-name field
	 * Never a test customer's mark ($mark, or the word "test"), never a single letter ("J. Example").
	 */
	public static function first_name( string $name, bool $whole = true, string $mark = '' ): string {
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		if ( '' !== $mark && 0 === mb_stripos( $name, $mark ) ) {
			$name = trim( mb_substr( $name, mb_strlen( $mark ) ), " \t-:," );
		}
		if ( '' === $name || preg_match( self::NOT_A_PERSON, $name ) ) {
			return '';
		}
		if ( false !== strpos( $name, ',' ) ) {   // "Last, First"
			$parts = array_map( 'trim', explode( ',', $name, 2 ) );
			$name  = '' !== $parts[1] ? $parts[1] . ' ' . $parts[0] : $parts[0];
		}
		$words = array();
		foreach ( (array) preg_split( '/[\s&\/+]+/u', $name ) as $w ) {
			$w = trim( (string) $w, " .,'\"()" );
			if ( '' !== $w && ! preg_match( '/^test$/i', $w ) ) {
				$words[] = $w;
			}
		}
		if ( ! $words || preg_match( self::TITLE, $words[0] ) || ( $whole && count( $words ) < 2 ) ) {
			return '';   // nothing, a title before a surname, or one word alone (which may be a surname)
		}
		if ( ! preg_match( '/^\p{L}[\p{L}\'’\-]+$/u', $words[0] ) || preg_match( '/^(the|and)$/i', $words[0] ) ) {
			return '';
		}
		return mb_substr( $words[0], 0, 40 );
	}

	/** Countries that share one numbering plan: ten digits, dialled with +1 from anywhere. */
	const TEN_DIGIT = array( 'US', 'CA', 'PR', 'AG', 'BS', 'BB', 'BM', 'DM', 'DO', 'GD', 'GU', 'JM', 'KN', 'KY', 'LC', 'MP', 'TT', 'VC', 'VI' );

	/**
	 * Pure. A phone as a phone can dial it, or '' when the text is not one number. In a ten-digit country: "+1" and its
	 * ten digits. A number written with its country ("+44 ...", "00 44 ..."): "+" and its digits. Any other: its own
	 * digits, as a phone in the business's country dials them. An extension is left off; two numbers in one text are
	 * nobody's to choose between.
	 */
	public static function dial( string $s, string $country = 'US' ): string {
		$s = trim( (string) preg_replace( '/[\s,;]*(?:x|ext\.?|extension|#)\s*\d{1,6}\s*$/i', '', $s ) );
		if ( ! preg_match( '/\d(?:[\s().\/-]{0,3}\d){5,}/', $s ) || preg_match( '/(?:\d[\s().-]{0,3}){6,}(?:[\/,;&|]|\bor\b)\s*\+?(?:[\s().-]{0,3}\d){6,}/i', $s ) ) {
			return '';
		}
		$d = (string) preg_replace( '/\D/', '', $s );
		if ( preg_match( '/^[^\d+]*(?:\+|00)/', $s ) ) {
			$d  = (string) preg_replace( '/^00/', '', $d );
			$ok = '1' === substr( $d, 0, 1 ) ? 11 === strlen( $d ) : strlen( $d ) >= 8 && strlen( $d ) <= 15;
			return $ok ? '+' . $d : '';
		}
		if ( in_array( strtoupper( $country ), self::TEN_DIGIT, true ) ) {
			$d = 11 === strlen( $d ) && '1' === $d[0] ? substr( $d, 1 ) : $d;
			return 10 === strlen( $d ) ? '+1' . $d : '';
		}
		return strlen( $d ) >= 6 && strlen( $d ) <= 13 ? $d : '';
	}

	/** "+15555550142" -> "(555) 555-0142", or the business's own phone format; any other number as it is dialled. */
	public static function phone_label( string $dial ): string {
		if ( ! preg_match( '/^\+1(\d{3})(\d{3})(\d{4})$/', $dial, $m ) ) {
			return $dial;
		}
		$own = class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'format_phone' ) ? (string) ZDZ_Doc_Conventions::format_phone( $dial ) : $dial;
		return $own !== $dial && '' !== $own ? $own : '(' . $m[1] . ') ' . $m[2] . '-' . $m[3];
	}

	/** Pure. One plain address a mailbox can send to. */
	public static function valid_email( string $e ): bool {
		$e = trim( $e );
		return '' !== $e && strlen( $e ) <= 190 && false === strpbrk( $e, " ,;<>\r\n" ) && (bool) filter_var( $e, FILTER_VALIDATE_EMAIL );
	}

	/**
	 * Pure, from what was read. The customer's email, the number to text (a mobile first: a landline is never texted when
	 * a mobile is known), the number to call (what the estimate holds, then mobile, home, business, then a number kept on
	 * the address's second line) and a first name.
	 *
	 * @param array      $row     the estimate's row
	 * @param array|null $client  its billing client as this site's copy holds it
	 * @return array{email:string,text:string,call:string,first:string}
	 */
	public static function contact_from( array $row, ?array $client, string $country = 'US', string $mark = '' ): array {
		$c     = is_array( $client ) ? $client : array();
		$email = trim( (string) ( $row['customer_email'] ?? '' ) );
		if ( ! self::valid_email( $email ) ) {
			$email = trim( (string) ( $c['email'] ?? '' ) );
		}
		$num = array( 'own' => self::dial( (string) ( $row['customer_phone'] ?? '' ), $country ) );
		foreach ( array( 'mob_phone', 'home_phone', 'bus_phone' ) as $k ) {
			$num[ $k ] = self::dial( (string) ( $c[ $k ] ?? '' ), $country );
		}
		$st2         = (string) ( $c['p_street2'] ?? '' );
		$num['line'] = class_exists( 'ZEST_Contract_Address' ) && ! ZEST_Contract_Address::is_phone( $st2 ) ? '' : self::dial( $st2, $country );
		$pick        = static function ( array $order ) use ( $num ): string {
			foreach ( $order as $k ) {
				if ( '' !== $num[ $k ] ) {
					return $num[ $k ];
				}
			}
			return '';
		};
		$first = self::first_name( (string) ( $c['fname'] ?? '' ), false, $mark );
		return array(
			'email' => self::valid_email( $email ) ? $email : '',
			'text'  => $pick( array( 'mob_phone', 'own', 'line' ) ),
			'call'  => $pick( array( 'own', 'mob_phone', 'home_phone', 'bus_phone', 'line' ) ),
			'first' => '' !== $first ? $first : self::first_name( (string) ( $row['customer_name'] ?? '' ), true, $mark ),
		);
	}

	/** The customer's contact for an estimate row, from this site's own copies only. */
	public static function contact( array $row ): array {
		$cid    = (string) ( $row['billing_cust_id'] ?? '' );
		$client = null;
		if ( ctype_digit( $cid ) && class_exists( 'ZEST_Client_Index' ) && class_exists( 'ZEST_Followup' ) ) {
			$client = ZEST_Followup::quiet( static function () use ( $cid ) {
				global $wpdb;
				$t = ZEST_Client_Index::table();
				return $wpdb->get_row( $wpdb->prepare( "SELECT fname, email, mob_phone, home_phone, bus_phone, p_street2 FROM {$t} WHERE client_id = %d", (int) $cid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_Client_Index::table())
			}, null );
		}
		$country = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'country' ) ? (string) ZDZ_Business_Profile::country() : 'US';
		$mark    = class_exists( 'ZEST_Terms_Note' ) && method_exists( 'ZEST_Terms_Note', 'test_mark' ) ? (string) ZEST_Terms_Note::test_mark() : '';
		return self::contact_from( $row, is_array( $client ) ? $client : null, $country, $mark );
	}

	/* ================================================================ the facts */

	/**
	 * Up to three of an estimate's lines, by name, for a draft: never the location line, the business's closing line, a
	 * line with no price (a note), a line that names a street, or an amount.
	 */
	public static function line_names( array $row, int $max = 3 ): array {
		$out   = array();
		$lines = class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::doc_from_row( $row )['lines'] : array();
		foreach ( $lines as $l ) {
			$n = trim( (string) preg_replace( '/\s+/u', ' ', (string) $l['name'] ) );
			if ( '' === $n || (float) ( $l['unit_cost']['amount'] ?? 0 ) <= 0 || preg_match( '/^(?:property\s+)?location\b/i', $n )
				|| preg_match( '/\(\s*[A-Z]{2,4}\s*\)\s*$/', $n ) || preg_match( '/\btax\b/i', $n ) || ZEST_Reach_Words::names_a_street( $n ) ) {
				continue;
			}
			$n = mb_substr( ZEST_Reach_Words::no_money( $n ), 0, 80 );
			if ( '' !== $n && ! in_array( $n, $out, true ) ) {
				$out[] = $n;
			}
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * The facts a draft may use. $clock: ZEST_Follow_Clock's entry for the row ({stage, sent, signal, ...}) or [].
	 *
	 * @return array{first_name:string,number:string,sent_on:string,days:int,opened:bool,lines:array,stage:string,sender_first:string,sender_phone:string}
	 */
	public static function facts( array $row, array $contact, array $clock, string $sender_first, string $sender_phone ): array {
		$sent   = (string) ( $clock['sent'] ?? '' );
		$sent   = '' !== $sent ? $sent : ZEST_Follow_Clock::utc_day( (string) ( $row['sent_at'] ?? '' ) );
		$signal = (string) ( $clock['signal'] ?? ZEST_Follow_Clock::signal( $row['billing_status'] ?? 0 ) );
		return array(
			'first_name'   => (string) ( $contact['first'] ?? '' ),
			'number'       => ltrim( (string) ( $row['billing_doc_num'] ?? '' ), '#' ),
			'sent_on'      => ZEST_Follow_Clock::date_words( $sent ),
			'days'         => ZEST_Follow_Clock::days( $sent, ZEST_Follow_Clock::today() ),
			'opened'       => 'viewed' === $signal || 'replied' === $signal,
			'lines'        => self::line_names( $row ),
			'stage'        => ZEST_Reach_Words::purpose_key( (string) ( $clock['stage'] ?? '' ) ),
			'sender_first' => $sender_first,
			'sender_phone' => $sender_phone,
		);
	}

	/* ================================================================ the record */

	/** Drafts this person reserved today (UTC), up to and including row $upto when given. */
	public static function drafts_today( int $uid, int $upto = 0 ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . self::table() . ' WHERE user_id = %d AND created_at >= %s AND ( %d = 0 OR id <= %d )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			$uid, gmdate( 'Y-m-d 00:00:00', self::now() ), $upto, $upto
		) );
	}

	/** A row reserved before the Ai is asked; its id, or 0. */
	public static function reserve( int $estimate_id, int $uid, string $kind, string $stage, string $first ): int {
		global $wpdb;
		$ok = $wpdb->insert( self::table(), array(
			'estimate_id' => $estimate_id, 'user_id' => $uid, 'kind' => $kind, 'stage' => mb_substr( $stage, 0, 20 ), 'state' => 'failed',
			'first_name'  => mb_substr( $first, 0, 80 ), 'subject' => '', 'body' => '', 'ai_body' => '', 'model' => self::RESERVED, 'created_at' => self::utc(),
		) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/** The Ai's words onto the reserved row, kept twice (see the header). $close: still too close to another draft. */
	public static function fill( int $id, string $subject, string $body, string $model, bool $close = false ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::table() . " SET state = 'draft', subject = %s, body = %s, ai_subject = %s, ai_body = %s, close_to = %d, model = %s WHERE id = %d AND state = 'failed' AND model = %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			$subject, $body, $subject, $body, $close ? 1 : 0, mb_substr( $model, 0, 40 ), $id, self::RESERVED
		) );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$r = $id > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
		return is_array( $r ) ? $r : null;
	}

	/** draft -> sending, by ONE update: of two presses only one wins. The address is kept from here on. */
	public static function claim( int $id, string $to ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::table() . " SET state = 'sending', sent_at = %s, to_addr = %s WHERE id = %d AND state = 'draft'", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			self::utc(), self::address( $to ), $id
		) );
	}

	/** sending -> draft: nothing went. */
	public static function release( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET state = 'draft', sent_at = NULL WHERE id = %d AND state = 'sending'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
	}

	/** sending -> sent | unsure, with the words that went (or may have). */
	public static function settle( int $id, string $state, string $subject, string $body, bool $edited ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::table() . " SET state = %s, subject = %s, body = %s, edited = %d WHERE id = %d AND state = 'sending'", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			'sent' === $state ? 'sent' : 'unsure', $subject, $body, $edited ? 1 : 0, $id
		) );
	}

	/** Its owner says whether an email that may have gone went: 'sent', or 'failed' (never sent again). True when it changed. */
	public static function resolve( int $id, bool $went ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::table() . " SET state = %s WHERE id = %d AND ( state = 'unsure' OR ( state = 'sending' AND sent_at < %s ) )", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			$went ? 'sent' : 'failed', $id, self::utc( self::SENDING_STALE_S )
		) );
	}

	/** May this one have gone, with nobody to say so but its owner? */
	public static function stale( array $d ): bool {
		$at = strtotime( (string) ( $d['sent_at'] ?? '' ) . ' UTC' );
		return 'unsure' === ( $d['state'] ?? '' ) || ( 'sending' === ( $d['state'] ?? '' ) && $at && self::now() - $at > self::SENDING_STALE_S );
	}

	/**
	 * "Sent it" after Open in Mail: this person's own email draft of this estimate, still a draft and under a day old, is
	 * marked sent to $to now, so it counts for that address too. True when it was.
	 */
	public static function mark_mailed( int $id, int $uid, int $estimate_id, string $to ): bool {
		global $wpdb;
		return $id > 0 && $uid > 0 && 1 === (int) $wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::table() . " SET state = 'sent', sent_at = %s, to_addr = %s WHERE id = %d AND user_id = %d AND estimate_id = %d AND kind = 'email' AND state = 'draft' AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			self::utc(), self::address( $to ), $id, $uid, $estimate_id, self::utc( self::DRAFT_LIFE_S )
		) );
	}

	private static function address( string $to ): string {
		return strtolower( mb_substr( $to, 0, 190 ) );
	}

	/* ---------------------------------------------------------------- what went, or may have */

	/**
	 * Did an email go to this customer within a day: for this estimate, or to the same address from any estimate? One
	 * going out now, or one that may have gone, counts too. Row $except (the draft being sent) does not.
	 */
	public static function recent_sent( int $estimate_id, string $to, int $except ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . self::table() . " WHERE kind = 'email' AND id <> %d AND state IN ('sent','sending','unsure') AND ( estimate_id = %d OR ( to_addr <> '' AND to_addr = %s ) ) AND sent_at >= %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			$except, $estimate_id, self::address( $to ), self::utc( self::RESEND_WINDOW_S )
		) );
	}

	/** Another email of this estimate going out now, or one that may have gone: its row, else null. */
	public static function other_going( int $estimate_id, int $except ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare(
			'SELECT id, state, sent_at, user_id, subject FROM ' . self::table() . " WHERE estimate_id = %d AND kind = 'email' AND id <> %d AND state IN ('sending','unsure') AND sent_at >= %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			$estimate_id, $except, self::utc( self::DRAFT_LIFE_S )
		), ARRAY_A );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * Was an email recorded as a try on this estimate within a day ("Sent it" after Open in Mail, Record a follow-up, or one
	 * sent from here)? Read from every follow-up row touched since, not only the newest. A reply from the customer is not
	 * one.
	 */
	public static function mailed_recently( int $estimate_id ): bool {
		global $wpdb;
		$since = self::utc( self::RESEND_WINDOW_S );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT try_notes FROM ' . ZEST_Followup::table() . ' WHERE estimate_id = %d AND answered_at >= %s ORDER BY id DESC LIMIT 20', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_Followup::table())
			$estimate_id, $since
		), ARRAY_A );
		foreach ( (array) $rows as $fu ) {
			foreach ( ZEST_Followup::tries_of( $fu ) as $t ) {
				if ( 'email' === (string) ( $t['channel'] ?? '' ) && (string) ( $t['at'] ?? '' ) >= $since ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * This person's own email of this estimate that is not settled: [ 'going' => bool, 'row' => array ], or null. 'going':
	 * it is on its way right now. Otherwise it may have gone, and they are the one to say.
	 */
	public static function own_open( int $estimate_id, int $uid ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . " WHERE estimate_id = %d AND user_id = %d AND kind = 'email' AND state IN ('sending','unsure') ORDER BY id DESC LIMIT 5", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table())
			$estimate_id, $uid
		), ARRAY_A );
		$out = null;
		foreach ( (array) $rows as $r ) {
			if ( ! self::stale( $r ) ) {
				return array( 'going' => true, 'row' => $r );
			}
			$out = $out ?? array( 'going' => false, 'row' => $r );
		}
		return $out;
	}

	/**
	 * The messages a draft is compared with, so no two are alike: this estimate's own first (when another is asked for),
	 * then the newest of the kind from any estimate. The Ai's own words only.
	 *
	 * @return array[] { subject, body, first_name, estimate_id }
	 */
	public static function others( string $kind, int $estimate_id, bool $again ): array {
		global $wpdb;
		$out = array();
		foreach ( $again ? array( '=', '<>' ) : array( '<>' ) as $op ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT ai_subject AS subject, ai_body AS body, first_name, estimate_id FROM ' . self::table() . " WHERE kind = %s AND estimate_id {$op} %d AND state IN ('draft','sending','unsure','sent') AND ai_body <> '' ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a fixed name (self::table()); $op is one of the two operators in the line above
				$kind, $estimate_id, self::COMPARE_MAX
			), ARRAY_A );
			$out  = array_merge( $out, is_array( $rows ) ? $rows : array() );
		}
		return $out;
	}

	/* ================================================================ what the screen draws */

	/**
	 * After a call, a text, or an email that went from the phone's own app, the screen asks how it went. Each answer and
	 * what it records: a try with its channel, "talked" (asks what the customer said, as Record a follow-up does), or
	 * nothing.
	 */
	public static function how(): array {
		return array(
			'call'  => array(
				array( 'code' => 'talked', 'label' => __( 'Talked with them', 'zorderz' ) ),
				array( 'code' => 'voicemail', 'label' => __( 'Left a message', 'zorderz' ) ),
				array( 'code' => 'no_answer', 'label' => __( 'No answer', 'zorderz' ) ),
			),
			'text'  => array(
				array( 'code' => 'sent', 'label' => __( 'Sent', 'zorderz' ) ),
				array( 'code' => 'not_sent', 'label' => __( 'Did not send', 'zorderz' ) ),
			),
			'email' => array(
				array( 'code' => 'sent', 'label' => __( 'Sent it', 'zorderz' ) ),
				array( 'code' => 'not_sent', 'label' => __( 'Did not send', 'zorderz' ) ),
			),
		);
	}

	/** What ZESTReach (assets/js/reach.js) draws: the three buttons, the questions, what a customer may have said. */
	public static function meta(): array {
		$outcomes = array();
		foreach ( ZEST_Followup::outcome_labels() as $code => $label ) {
			$outcomes[] = array( 'code' => $code, 'label' => $label, 'declined' => ZEST_Followup::is_declined( $code ) );
		}
		return array(
			'v'        => 1,
			'actions'  => array(
				array( 'kind' => 'email', 'label' => __( 'Send an email', 'zorderz' ) ),
				array( 'kind' => 'text', 'label' => __( 'Send a text', 'zorderz' ) ),
				array( 'kind' => 'call', 'label' => __( 'Call them', 'zorderz' ) ),
			),
			'how'      => self::how(),
			'outcomes' => $outcomes,
			'max_note' => ZEST_Followup::MAX_NOTE,
		);
	}
}
