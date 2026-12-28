<?php
/**
 * ZEST_Billing_View - "My documents": the billing system's estimates and invoices a person may see, opened and changed
 * the way the billing system shows them, including ones this app did not make.
 *
 * WHO (owns()), deny by default:
 *   - never signed out, never the shared device;
 *   - the admin tier: any document;
 *   - anyone else, only their own, and only when they may make estimates (user meta zest_can_create_estimate not "0"):
 *       an estimate this app has a row for: that row's rule (ZEST_Salesperson::owned_state: its creator, a person its
 *       codes name, an administrator's grant; never after an administrator removed their access);
 *       an invoice made from such an estimate (its estimate id): the same row's rule;
 *       a document this app has no row for: the salesperson codes on its location line name exactly them (a code two
 *       accounts share names nobody).
 *   The same rule answers the messaging app's document chips for invoices (ZEST_Doc_Reader): a salesperson sees their
 *   own invoices, nobody else's.
 *
 * Endpoints (nonce, signed in, never the shared device):
 *   zest_bv_list                       this person's documents: this app's own rows (the admin tier: everyone's), and,
 *                                      when the chat app's stored ledger is here, the documents it holds under their
 *                                      codes (the admin tier: the newest of all). Every row is re-checked on opening.
 *   zest_bv_load {kind, number|id, live}
 *                                      the document as the billing system has it now, cut of codes; prices only for
 *                                      someone who sees prices; the person's rights on it; the option map; its history.
 *                                      When the billing system does not answer: the copy this site keeps, to read only,
 *                                      with `saved` (ZEST_Book_Ajax::open_doc()); `live` always asks
 *   zest_bv_save {kind, id, base, changes, reason, batch, sizes, words}
 *                                      under a per-document lock: read again, refused if it moved since `base`, every
 *                                      change checked (ZEST_Line_Edits with the option map), a priced estimate never
 *                                      taken to nothing, an invoice never below what has been paid; the history written
 *                                      FIRST (no record, no write), then the billing system, read back and compared;
 *                                      this app's copy kept in step; an "Edited by" line in the notes. A retried save
 *                                      (same batch) gets the first answer, never a second write. The change then goes to
 *                                      the CRM lead when the business wants that (ZEST_Change_Note), with the size of each
 *                                      extra piece of a raised count (`sizes`, ZEST_FB_Sizes)
 *   zest_bv_retell {kind, id}          "Tell the CRM again" (ZEST_Change_Note)
 *
 * Nothing here names a customer in a log line.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-own-lines.php';
require_once __DIR__ . '/class-zest-changes.php';
require_once __DIR__ . '/class-zest-code-gate.php';

class ZEST_Billing_View {

	const MAX_REASON = 300;

	public static function init(): void {
		add_action( 'wp_ajax_zest_bv_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_zest_bv_load', array( __CLASS__, 'ajax_load' ) );
		add_action( 'wp_ajax_zest_bv_save', array( __CLASS__, 'ajax_save' ) );
	}

	/* ================================================================ who */

	/** This app's row for the document: an estimate by its id; an invoice by the estimate it was made from. */
	public static function local_row( array $doc, string $kind ): ?array {
		if ( ! class_exists( 'ZEST_DB' ) ) {
			return null;
		}
		$id = 'estimate' === $kind ? (string) ( $doc['id'] ?? ( $doc['estimateid'] ?? '' ) ) : (string) ( $doc['estimateid'] ?? '' );
		$id = (string) preg_replace( '/\D/', '', $id );
		if ( '' === $id || '0' === $id ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE billing_doc_id = %s ORDER BY id DESC LIMIT 1', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		return is_array( $row ) ? $row : null;
	}

	/** The people the document's location line names (exactly one account per code), by user id. */
	public static function named_people( array $doc ): array {
		if ( ! class_exists( 'ZEST_Salesperson' ) ) {
			return array();
		}
		$out = array();
		foreach ( ZEST_Salesperson::location_codes( (array) ( $doc['lines'] ?? array() ) ) as $code ) {
			$uid = ZEST_Salesperson::person_for_code( (string) $code );
			if ( $uid > 0 ) {
				$out[] = $uid;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** May this person make estimates at all? (Unset means yes; "0" means no.) */
	private static function may_make_estimates( int $uid ): bool {
		return ! class_exists( 'ZEST_Rights' ) || ZEST_Rights::may_make( $uid );
	}

	/** Is this billing document this person's? See the header. */
	public static function owns( array $doc, string $kind, int $uid ): bool {
		if ( $uid <= 0 || ! in_array( $kind, array( 'estimate', 'invoice' ), true ) ) {
			return false;
		}
		if ( class_exists( 'ZEST_Access' ) && ZEST_Access::is_kiosk( $uid ) ) {
			return false;
		}
		if ( class_exists( 'ZEST_Salesperson' ) && ZEST_Salesperson::is_admin_tier( $uid ) ) {
			return true;
		}
		if ( ! self::may_make_estimates( $uid ) ) {
			return false;
		}
		$row = self::local_row( $doc, $kind );
		if ( $row ) {
			return class_exists( 'ZEST_Salesperson' ) && ZEST_Salesperson::owned_by( $row, $uid );
		}
		return in_array( $uid, self::named_people( $doc ), true );
	}

	/* ================================================================ the list */

	public static function ajax_list(): void {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		wp_send_json_success( array( 'rows' => self::list_for( $uid ) ) );
	}

	/** { kind, number, id, customer, date, when, status, word, from } rows (when and word as a person reads them): this app's own first, then the ledger's. */
	public static function list_for( int $uid, int $limit = 60 ): array {
		global $wpdb;
		$admin = ZEST_Access::is_admin_tier( $uid );
		$t     = ZEST_DB::estimates_table();
		if ( $admin ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, billing_doc_id, billing_doc_num, customer_name, created_at, status, approved_at, sent_at, accepted_at, billing_status FROM {$t} WHERE billing_doc_id <> '' ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		} else {
			list( $mine, $args ) = ZEST_Salesperson::mine_sql( $uid );
			$args[] = $limit;
			$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, billing_doc_id, billing_doc_num, customer_name, created_at, status, approved_at, sent_at, accepted_at, billing_status FROM {$t} WHERE billing_doc_id <> '' AND {$mine} ORDER BY id DESC LIMIT %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()); $mine is ZEST_Salesperson::mine_sql()'s fragment of placeholders and int-cast ids
		}
		$out  = array();
		$seen = array();
		foreach ( $rows as $r ) {
			$seen[ 'estimate|' . (string) $r['billing_doc_id'] ] = true;
			$out[] = array( 'kind' => 'estimate', 'number' => (string) $r['billing_doc_num'], 'id' => (string) $r['billing_doc_id'], 'customer' => (string) $r['customer_name'], 'date' => substr( (string) $r['created_at'], 0, 10 ), 'when' => ZEST_Lists::when( $r ), 'status' => (string) $r['status'], 'word' => ZEST_Lists::word( $r ), 'from' => 'app' );
		}
		foreach ( self::ledger_rows( $uid, $admin, $limit ) as $r ) {
			if ( ! isset( $seen[ $r['kind'] . '|' . $r['id'] ] ) ) {
				$out[] = $r;
			}
		}
		return array_slice( $out, 0, $limit * 2 );
	}

	/** A status of the stored copy, in words. */
	private static function copy_word( string $status ): string {
		$words = array(
			'draft'    => __( 'Draft', 'zorderz' ),
			'sent'     => __( 'Sent', 'zorderz' ),
			'viewed'   => __( 'Viewed', 'zorderz' ),
			'accepted' => __( 'Accepted', 'zorderz' ),
			'declined' => __( 'Declined', 'zorderz' ),
			'invoiced' => __( 'Invoiced', 'zorderz' ),
			'unpaid'   => __( 'Not paid', 'zorderz' ),
			'partial'  => __( 'Part paid', 'zorderz' ),
			'paid'     => __( 'Paid', 'zorderz' ),
			'overdue'  => __( 'Overdue', 'zorderz' ),
		);
		$s     = method_exists( 'ZDZ_Compensation', 'pay_word' ) ? ZDZ_Compensation::pay_word( $status ) : strtolower( trim( $status ) );
		return $words[ $s ] ?? ucfirst( str_replace( '_', ' ', $s ) );
	}

	/** The chat app's stored copy of the billing system, read with its own rules (guarded: nothing without it). */
	private static function ledger_rows( int $uid, bool $admin, int $limit ): array {
		if ( ! class_exists( 'ZANA_Ledger_Store' ) || ! class_exists( 'ZANA_Ledger_Access' ) || ! method_exists( 'ZANA_Ledger_Store', 'table' ) ) {
			return array();
		}
		try {
			$ctx   = ZANA_Ledger_Access::context( $uid );
			$all   = $admin && ZANA_Ledger_Access::may( $ctx, 'doc_all' );
			$codes = $all ? array() : ZANA_Ledger_Access::codes_for( $uid );
			if ( ! $all && ( ! $codes || ! ZANA_Ledger_Access::may( $ctx, 'doc_own' ) ) ) {
				return array();
			}
			global $wpdb;
			$out = array();
			foreach ( array( 'estimate' => array( 'estimates', 'estimate_id', 'estimate_number', 'est_date', 'status_label' ), 'invoice' => array( 'invoices', 'invoice_id', 'invoice_number', 'inv_date', 'pay_status' ) ) as $kind => $c ) {
				$table = ZANA_Ledger_Store::table( $c[0] );
				if ( '' === $table ) {
					continue;
				}
				$sql = "SELECT {$c[1]} AS id, {$c[2]} AS num, customer_name, {$c[3]} AS d, {$c[4]} AS st, rep_code FROM {$table} WHERE vis_state <> 1";
				if ( ! $all ) {
					$ph   = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
					$sql .= $wpdb->prepare( " AND rep_code IN ({$ph})", $codes ); // phpcs:ignore WordPress.DB.PreparedSQL -- placeholders only
				}
				$sql .= $wpdb->prepare( " ORDER BY {$c[3]} DESC LIMIT %d", $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the column name comes from the fixed list in the loop above
				foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- built above from placeholders
					$out[] = array( 'kind' => $kind, 'number' => (string) $r['num'], 'id' => (string) $r['id'], 'customer' => (string) $r['customer_name'], 'date' => (string) $r['d'], 'when' => ZEST_Lists::when( array( 'created_at' => (string) $r['d'] ) ), 'status' => (string) $r['st'], 'word' => self::copy_word( (string) $r['st'] ), 'from' => 'ledger' );
				}
			}
			return $out;
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/* ================================================================ open */

	private static function kind(): string {
		return isset( $_POST['kind'] ) && 'invoice' === $_POST['kind'] ? 'invoice' : 'estimate'; // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it
	}

	private static function gate( bool $write ): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		if ( ! class_exists( 'ZEST_Billing_Doc' ) || ( $write && ! ZEST_Billing_Doc::available() ) ) {
			wp_send_json_error( array( 'message' => __( 'The billing system is not connected.', 'zorderz' ) ) );
		}
		if ( $write && class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Changes are not made in this view.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	public static function ajax_load(): void {
		$uid    = self::gate( false );
		$kind   = self::kind();
		$id     = isset( $_POST['id'] ) ? preg_replace( '/\D/', '', (string) wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- digits only; nonce verified in self::gate() (ZEST_Access::guard()) above
		$number = isset( $_POST['number'] ) ? ZDZ_Doc_Number::bare( sanitize_text_field( wp_unslash( $_POST['number'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::gate() (ZEST_Access::guard()) above
		if ( '' === $id && '' === $number ) {
			wp_send_json_error( array( 'message' => __( 'Enter the document number.', 'zorderz' ) ) );
		}
		$got = ZEST_Book_Ajax::open_doc( $kind, $id, $number, $uid, isset( $_POST['live'] ) && '1' === $_POST['live'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::gate() (ZEST_Access::guard()) above
		if ( isset( $got['saved'] ) ) {
			wp_send_json_success( $got['saved'] );
		}
		if ( ! empty( $got['refused'] ) ) {
			wp_send_json_error( array( 'code' => 'not_yours', 'message' => __( 'You can only open your own estimates and invoices.', 'zorderz' ) ), 403 );
		}
		if ( ! array_key_exists( 'doc', $got ) ) {
			wp_send_json_error( array( 'message' => 'off' === $got['why'] ? __( 'The billing system is not connected.', 'zorderz' ) : __( 'The billing system could not be read just now. Try again in a minute.', 'zorderz' ) ) );
		}
		$doc = $got['doc'];
		if ( ! is_array( $doc ) || 1 === (int) ( $doc['vis_state'] ?? 0 ) ) {
			wp_send_json_error( array( 'message' => 'invoice' === $kind ? __( 'No such invoice. Check the number, and whether it is an estimate.', 'zorderz' ) : __( 'No such estimate. Check the number, and whether it is an invoice.', 'zorderz' ) ) );
		}
		if ( ! self::owns( $doc, $kind, $uid ) ) {
			wp_send_json_error( array( 'code' => 'not_yours', 'message' => __( 'You can only open your own estimates and invoices.', 'zorderz' ) ), 403 );
		}
		$have = isset( $_POST['have_map'] ) ? sanitize_text_field( wp_unslash( $_POST['have_map'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::gate() (ZEST_Access::guard()) above
		$lost = ZEST_Lost_Answer::settle( $kind, $doc, $uid, true );   // whoever opens it hears whether the last change is there
		wp_send_json_success( self::payload( $doc, $kind, $uid, $have ) + array( 'lost' => $lost ) );
	}

	private static function cut( string $s ): string {
		return class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $s ) : $s;
	}

	private static function amount( $v ): float {
		if ( is_array( $v ) ) {
			$v = $v['amount'] ?? 0;
		}
		return is_numeric( $v ) ? round( (float) $v, 2 ) : 0.0;
	}

	/** Does this person see amounts? Never in Privacy View; else by their permissions (zest_field_permissions). */
	public static function sees_prices( int $uid ): bool {
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return false;
		}
		return ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] );
	}

	private static function rights( array $doc, string $kind, int $uid ): array {
		$perms = ZEST_Access::field_permissions( $uid );
		$r     = ZEST_Line_Edits::rights( $doc, $kind, $perms, ZEST_Access::is_admin_tier( $uid ), ! self::sees_prices( $uid ) );
		$r['options'] = $r['text'];
		return $r;
	}

	/** The document as the view shows it (codes cut; amounts only for someone who sees prices). */
	public static function payload( array $doc, string $kind, int $uid, string $have_map = '' ): array {
		$lines = ZEST_Line_Edits::lines_from_doc( $doc );
		$money = self::sees_prices( $uid );
		$show  = array();
		$notes = class_exists( 'ZEST_Change_Note' ) && ZEST_Change_Note::wanted( $doc );
		$kinds = $notes ? ZEST_FB_Sizes::kinds( $lines ) : array();   // the pieces whose count, raised, asks a size
		foreach ( $lines as $i => $l ) {
			$show[] = array( 'name' => self::cut( $l['name'] ), 'description' => self::cut( $l['description'] ), 'qty' => $l['qty'], 'rate' => $money ? $l['rate'] : null, 'piece' => $kinds[ $i ] ?? '' );
		}
		$id    = (string) ( $doc['id'] ?? ( $doc[ $kind . 'id' ] ?? '' ) );
		$sub   = ZEST_Line_Edits::total( $lines );
		$total = self::amount( $doc['amount'] ?? 0 );
		$row    = 'estimate' === $kind ? self::local_row( $doc, $kind ) : null;
		$rights = self::rights( $doc, $kind, $uid );
		$out    = array(
			'kind'      => $kind,
			'id'        => $id,
			'number'    => (string) ( $doc[ $kind . '_number' ] ?? '' ),
			'row_id'    => $row ? (int) $row['id'] : 0,
			'archived'  => 0 !== (int) ( $doc['vis_state'] ?? 0 ),
			'customer'  => array(
				'name'   => trim( (string) ( $doc['fname'] ?? '' ) . ' ' . (string) ( $doc['lname'] ?? '' ) ),
				'org'    => (string) ( $doc['organization'] ?? '' ),
				'street' => self::cut( trim( (string) ( $doc['street'] ?? '' ) . ' ' . (string) ( $doc['street2'] ?? '' ) ) ),
				'city'   => (string) ( $doc['city'] ?? '' ),
				'state'  => (string) ( $doc['province'] ?? '' ),
				'zip'    => (string) ( $doc['code'] ?? '' ),
			),
			'date'      => (string) ( $doc['create_date'] ?? '' ),
			'reference' => self::cut( (string) ( $doc['po_number'] ?? '' ) ),
			'lines'     => $show,
			'closing'   => ZEST_Own_Lines::closing( $lines ),   // so many at the end are the business's own: a new line stands above them
			'notes'     => self::cut( (string) ( $doc['notes'] ?? '' ) ),
			'terms'     => self::cut( (string) ( $doc['terms'] ?? '' ) ),
			'totals'    => $money ? array(
				'subtotal'    => $sub,
				'tax'         => ( $total - $sub > 0.004 ) ? round( $total - $sub, 2 ) : 0.0,
				'total'       => $total > 0 ? $total : $sub,
				'paid'        => self::amount( $doc['paid'] ?? 0 ),
				'outstanding' => self::amount( $doc['outstanding'] ?? 0 ),
			) : null,
			'due'       => 'invoice' === $kind ? (string) ( $doc['due_date'] ?? '' ) : '',
			'word'      => self::word( $doc, $kind, $row ),
			'base'      => ZEST_Line_Edits::base_hash( $lines, (string) ( $doc['notes'] ?? '' ) ),
			'rights'    => $rights,
			'words'     => ZEST_Doc_Words::shown( $doc, ! empty( $rights['text'] ) ),
		) + self::changes_of( $doc, $kind, $money ) + ZEST_Price_Book_Lines::jobs_for_screen( $lines, $money );
		if ( $kinds ) {
			$out['size_limits'] = ZEST_FB_Sizes::limits();
		}
		if ( class_exists( 'ZEST_Line_Options' ) ) {
			$out += ZEST_Line_Options::for_browser( $have_map );
		}
		return $out;
	}

	/** Where a billing document stands, in words, or '' when nobody can say. */
	private static function word( array $doc, string $kind, ?array $row ): string {
		if ( 0 !== (int) ( $doc['vis_state'] ?? 0 ) ) {
			return __( 'Archived', 'zorderz' );
		}
		if ( 'estimate' === $kind ) {
			$words = array( 'draft' => __( 'Not sent', 'zorderz' ), 'sent' => __( 'Sent', 'zorderz' ), 'viewed' => __( 'Viewed', 'zorderz' ), 'replied' => __( 'Replied', 'zorderz' ), 'customer_accepted' => __( 'Accepted', 'zorderz' ), 'invoiced' => __( 'Invoiced', 'zorderz' ) );
			$said  = $words[ ZEST_FreshBooks::follow_signal( ZEST_FreshBooks::status_int( $doc ) ) ] ?? '';
			return $row && ( ! empty( $row['accepted_at'] ) || '' === $said ) ? ZEST_Lists::word( $row ) : $said;
		}
		$paid = self::amount( $doc['paid'] ?? 0 );
		$left = self::amount( $doc['outstanding'] ?? 0 );
		$due  = (string) ( $doc['due_date'] ?? '' );
		if ( $left <= 0.004 && $paid > 0.0 ) {
			return __( 'Paid', 'zorderz' );
		}
		if ( $left > 0.004 && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) && $due < substr( (string) current_time( 'mysql' ), 0, 10 ) ) {
			return __( 'Overdue', 'zorderz' );
		}
		return $paid > 0.0 ? __( 'Part paid', 'zorderz' ) : ( $left > 0.004 ? __( 'Not paid yet', 'zorderz' ) : '' );
	}

	/** What was changed on a document, for its own screen: { history: saved here, outside: made in the billing system itself, untold: how many of them the CRM does not have }. */
	public static function changes_of( array $doc, string $kind, bool $money ): array {
		$id = (string) ( $doc['id'] ?? ( $doc[ $kind . 'id' ] ?? '' ) );
		return array(
			'history' => self::history( $kind, $id, $money, 'estimate' === $kind ? ZEST_Changes::key( self::local_row( $doc, $kind ) ) : '' ),
			'outside' => class_exists( 'ZEST_Outside_Watch' ) ? ZEST_Outside_Watch::for_view( $kind, $id ) : null,
			'untold'  => class_exists( 'ZEST_Change_Note' ) ? ZEST_Change_Note::untold( $kind, $id, $doc ) : 0,
		);
	}

	/* ================================================================ save */

	public static function ajax_save(): void {
		$uid     = self::gate( true );
		$kind    = self::kind();
		$id      = isset( $_POST['id'] ) ? preg_replace( '/\D/', '', (string) wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- digits only; nonce verified in self::gate() (ZEST_Access::guard()) above
		$base    = isset( $_POST['base'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['base'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- hex only; nonce verified in self::gate() (ZEST_Access::guard()) above
		$batch   = isset( $_POST['batch'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['batch'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- hex only; nonce verified in self::gate() (ZEST_Access::guard()) above
		$reason  = ZEST_Line_Edits::clean_text( isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '', self::MAX_REASON ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::gate() (ZEST_Access::guard()) above
		$changes = isset( $_POST['changes'] ) ? json_decode( wp_unslash( $_POST['changes'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON, each value checked by ZEST_Line_Edits::apply(); nonce verified in self::gate() (ZEST_Access::guard()) above
		$sizes   = isset( $_POST['sizes'] ) ? json_decode( wp_unslash( $_POST['sizes'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON, each value checked by ZEST_FB_Sizes::given(); nonce verified in self::gate() (ZEST_Access::guard()) above
		if ( '' === $id || '' === $base || strlen( $batch ) < 16 || ! is_array( $changes ) ) {
			wp_send_json_error( array( 'message' => __( 'The save was not understood. Open the document again and try again.', 'zorderz' ) ) );
		}
		list( $ok, $out ) = self::save( $kind, $id, $base, $batch, $reason, $changes, $uid, is_array( $sizes ) ? $sizes : array(), false, ZEST_Doc_Words::from_post() );
		if ( ! $ok ) {
			wp_send_json_error( $out );
		}
		wp_send_json_success( $out );
	}

	/**
	 * A save as a person makes one: one at a time per document, and a double tap or a retry of the same batch gets the first
	 * answer, never a second write, and only for the same save. $own: the caller has checked whose the document is.
	 *
	 * @return array [ true, the reply ] or [ false, { message, moved?, doc? } ]
	 */
	public static function save( string $kind, string $id, string $base, string $batch, string $reason, array $changes, int $uid, array $sizes = array(), bool $own = false, array $words = array() ): array {
		$sig      = hash( 'sha256', $kind . '|' . $id . '|' . $base . '|' . wp_json_encode( $changes ) . '|' . $reason . ( $sizes ? '|' . wp_json_encode( $sizes ) : '' ) . ( $words ? '|w' . wp_json_encode( $words ) : '' ) );
		$done_key = 'zest_bv_done_' . md5( $uid . '|' . $batch );
		$done     = get_transient( $done_key );
		if ( is_array( $done ) ) {
			if ( ( $done['_sig'] ?? '' ) !== $sig ) {
				return array( false, array( 'message' => __( 'That save was already made with different changes. Open the document again and make the change again.', 'zorderz' ) ) );
			}
			unset( $done['_sig'] );
			$done['already'] = true;
			return array( true, $done );
		}
		global $wpdb;
		$lock = 'zest_bv_' . $kind . '_' . $id;
		if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {   // (a database without named locks says neither: there the copy the person saw is compared, as always)
			return array( false, array( 'message' => __( 'Someone is saving this document right now. Try again in a moment.', 'zorderz' ) ) );
		}
		try {
			$out = self::save_locked( $kind, $id, $base, $batch, $reason, $changes, $uid, $sizes, $own, $words );
			if ( is_array( $out ) && empty( $out['moved'] ) ) {
				set_transient( $done_key, $out + array( '_sig' => $sig ), 6 * HOUR_IN_SECONDS );
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( is_string( $out ) ) {
			return array( false, array( 'message' => $out ) );
		}
		return array( empty( $out['moved'] ), $out );
	}

	/**
	 * The save, under the per-document lock: the success payload, a refusal, or { moved, message, doc } when the document
	 * changed since the person opened it.
	 *
	 * @return array|string
	 */
	public static function save_locked( string $kind, string $id, string $base, string $batch, string $reason, array $changes, int $uid, array $sizes = array(), bool $own = false, array $words = array() ) {
		$doc = ZEST_Billing_Doc::read( $kind, $id );
		if ( ! is_array( $doc ) ) {
			return __( 'The billing system could not be read just now, so nothing was saved. Try again in a minute.', 'zorderz' );
		}
		if ( 0 !== (int) ( $doc['vis_state'] ?? 0 ) ) {
			return __( 'That document is archived or deleted in the billing system, so it cannot be changed here.', 'zorderz' );
		}
		if ( ! $own && ! self::owns( $doc, $kind, $uid ) ) {
			return __( 'You can only change your own estimates and invoices.', 'zorderz' );
		}
		$wish = ZEST_Lost_Answer::wish( $base, $changes, $sizes, $words );
		$sent = ZEST_Lost_Answer::is_this( $kind, $id, $doc, $wish );
		if ( null !== $sent ) {   // pressed again after its answer was lost: it is made
			ZEST_Lost_Answer::forget( $kind, $id );
			self::landed( $kind, $doc, $uid, $batch, $sent );
			return array(
				'saved'       => true,
				'summary'     => array_values( array_column( array_filter( self::history( $kind, $id, self::sees_prices( $uid ) ), static function ( $h ) use ( $batch ) { return substr( $batch, 0, 12 ) === $h['save']; } ), 'what' ) ),
				'sizes'       => '',
				'verified'    => true,
				'verify_note' => __( 'The billing system had taken it the first time, so it was not sent again.', 'zorderz' ) . ( $sizes ? ' ' . __( 'The sizes you gave were not noted.', 'zorderz' ) : '' ),
				'doc'         => self::payload( $doc, $kind, $uid ),
			);
		}
		$lines  = ZEST_Line_Edits::lines_from_doc( $doc );
		$notes  = (string) ( $doc['notes'] ?? '' );
		$rights = self::rights( $doc, $kind, $uid );
		$words  = ZEST_Doc_Words::apply( $doc, $words, ! empty( $rights['text'] ) );
		if ( is_string( $words ) ) {
			return $words;
		}
		$lost = ZEST_Lost_Answer::settle( $kind, $doc, $uid );   // a change before this one that got no answer, and nobody has seen there yet
		if ( ! empty( $words['moved'] ) || ! hash_equals( ZEST_Line_Edits::base_hash( $lines, $notes ), $base ) ) {
			return array(
				'moved'   => true,
				'message' => __( 'This document changed in the billing system since you opened it, so nothing was saved. Here it is as it is now: make your change again.', 'zorderz' ),
				'doc'     => self::payload( $doc, $kind, $uid ),
			);
		}
		if ( '' !== $lost ) {
			return $lost;
		}
		$map = class_exists( 'ZEST_Line_Options' ) ? ZEST_Line_Options::get() : null;
		$res = ! $changes && $words['fields'] ? array( 'ok' => true, 'lines' => $lines, 'log' => array() ) : ZEST_Line_Edits::apply( $lines, $changes, $rights, $map );
		if ( empty( $res['ok'] ) ) {
			return (string) $res['error'];
		}
		$coded = ZEST_Code_Gate::of_lines( $res['lines'], $lines, $words['fields'], array( $notes, $doc['po_number'] ?? '' ) );
		if ( '' !== $coded ) {
			return $coded;
		}
		$log   = array_merge( $res['log'], $words['log'] );
		$notes = (string) ( $words['fields']['notes'] ?? $notes );
		$old_total = ZEST_Line_Edits::total( $lines );
		$new_total = ZEST_Line_Edits::total( $res['lines'] );
		$no        = self::money_refusal( $kind, $doc, $old_total, $new_total );
		if ( '' !== $no ) {
			return $no;
		}
		// A raised count of a piece to make asks the size of each extra one. Checked before anything is written: a size that
		// cannot be read stops the save, so nobody thinks a size went that did not.
		$noted = $res['log'] && class_exists( 'ZEST_Change_Note' ) && ZEST_Change_Note::wanted( $doc );   // the CRM hears of the lines, not of a reference
		$asks  = $noted ? ZEST_FB_Sizes::asks( $res, $lines ) : array();
		$given = $asks ? ZEST_FB_Sizes::given( $sizes, $asks ) : array();
		if ( is_string( $given ) ) {
			return $given;
		}
		$initials  = class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::initials_of( $uid ) : '';
		$new_notes = ZEST_Line_Edits::edited_by( $notes, $initials, function_exists( 'wp_date' ) ? (string) wp_date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y' ) ) : gmdate( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y' ) ) );
		if ( 'estimate' === $kind && class_exists( 'ZEST_Warranty_Note' ) ) {
			$new_notes = ZEST_Warranty_Note::add( $new_notes, ZEST_Line_Edits::to_wire_lines( $res['lines'] ) );
		}
		$number = (string) ( $doc[ $kind . '_number' ] ?? $id );
		// the history first: no record, no write
		if ( ! self::log( $batch, $kind, $id, $number, $uid, $initials, $log, $reason ) ) {
			return __( 'The change history could not be recorded, so nothing was saved. Tell an admin.', 'zorderz' );
		}
		$wire = ZEST_Line_Edits::to_wire_lines( $res['lines'] );
		$look = false;
		$bare = '';
		if ( class_exists( 'ZEST_Tax' ) ) {   // the tax on a line that is new
			$came                = array_keys( array_filter( $res['lines'], static function ( $l ) { return ! empty( $l['new'] ); } ) );
			list( $wire, $look ) = ZEST_Tax::wire_new( $wire, (array) ( $doc['lines'] ?? array() ), $came );
			$bare                = ZEST_Line_Taxes::added( $wire, $came );
		}
		$put = ZEST_Billing_Doc::put( $kind, $id, array( 'lines' => $wire, 'notes' => $new_notes ) + $words['fields'], (string) ( $doc['create_date'] ?? '' ) );
		if ( empty( $put['ok'] ) ) {
			if ( ! empty( $put['unsure'] ) ) {
				ZEST_Lost_Answer::note( $kind, $id, $wish, $put['sent'], $doc, $batch );
				self::mark( $batch, 'unsure', false );
			} else {
				self::mark( $batch, 'failed', false );
			}
			return (string) $put['error'];
		}
		ZEST_Lost_Answer::forget( $kind, $id );
		$saved    = ZEST_Billing_Doc::read( $kind, $id );
		$mismatch = is_array( $saved ) ? ZEST_Line_Edits::verify( $res['lines'], $saved ) : 'read';
		self::mark( $batch, 'saved', '' === $mismatch );
		if ( 'estimate' === $kind ) {
			self::sync_local_row( $doc, $res['lines'], $new_notes, $uid, $wire, $words['fields']['po_number'] ?? null, $res['from'] ?? null );
		}
		$sized = $asks ? ZEST_FB_Sizes::keep( $batch, $asks, $given, $res, $lines, '' === $mismatch ) : '';
		if ( $noted ) {
			ZEST_Change_Note::queue( $batch );   // the CRM note goes from cron: it never holds up a save
		}
		if ( '' !== $bare ) {
			ZEST_Line_Taxes::tell( $kind, $number, $bare, $wire, $came );
		}
		$taxes = $look ? __( 'It is saved. This document has no tax in the billing system, so none was put on the new line either: check it there.', 'zorderz' )
			: ( '' !== $bare ? __( 'It is saved. This document has a tax in the billing system, and the new line has none: check it there.', 'zorderz' ) : '' );
		error_log( 'Zorderz Estimates: billing view saved ' . $kind . ' id ' . $id . ': ' . count( $log ) . ' change(s)' . ( '' === $mismatch ? ', read back OK.' : ', read back differs (' . $mismatch . ').' ) );
		return array(
			'saved'       => true,
			'summary'     => ZEST_Line_Edits::summary( $log ),
			'sizes'       => $asks ? ZEST_FB_Sizes::said( $given, $sized ) : '',
			'verified'    => '' === $mismatch,
			'verify_note' => '' === $mismatch ? $taxes : __( 'The billing system saved it, but its copy reads differently. Close this and open it again to check it.', 'zorderz' ),
			'doc'         => self::payload( is_array( $saved ) ? $saved : $doc, $kind, $uid ),
		);
	}

	/** A change that got no answer is in the document after all ($doc, as it is now; $sent: the fields it wrote): this app's copy, the history, and the CRM's note follow. */
	public static function landed( string $kind, array $doc, int $uid, string $batch, array $sent ): void {
		if ( 'estimate' === $kind ) {
			self::sync_local_row( $doc, ZEST_Line_Edits::lines_from_doc( $doc ), (string) ( $doc['notes'] ?? '' ), $uid, (array) $doc['lines'], in_array( 'po_number', $sent, true ) ? (string) ( $doc['po_number'] ?? '' ) : null );
		}
		if ( '' !== $batch ) {
			self::mark( $batch, 'saved', true, 'unsure' );
			if ( class_exists( 'ZEST_Change_Note' ) && ZEST_Change_Note::wanted( $doc ) ) {
				ZEST_Change_Note::queue( $batch );
			}
		}
	}

	/**
	 * A priced estimate is never taken to nothing here; an invoice with a payment never drops below what was paid (judged
	 * on the billing system's own total, moved by what the lines moved). '' when the save may go ahead.
	 */
	public static function money_refusal( string $kind, array $doc, float $old_total, float $new_total ): string {
		if ( 'estimate' === $kind && $new_total <= 0.0 && $old_total > 0.0 ) {
			return __( 'This estimate has a price, and the save would take it to nothing. Nothing was saved.', 'zorderz' );
		}
		$paid = self::amount( $doc['paid'] ?? 0 );
		if ( 'invoice' === $kind && $paid > 0.0 && abs( $new_total - $old_total ) > 0.004 ) {
			$doc_total = self::amount( $doc['amount'] ?? 0 );
			$doc_total = $doc_total > 0.0 ? $doc_total : $old_total;
			$est_new   = round( $doc_total + ( $new_total - $old_total ), 2 );
			if ( $est_new + 0.005 < $paid ) {
				/* translators: 1: paid, 2: the new total */
				return sprintf( __( 'This invoice has %1$s paid; its total would drop to about %2$s. Nothing was saved.', 'zorderz' ), ZEST_Line_Edits::money( $paid ), ZEST_Line_Edits::money( $est_new ) );
			}
		}
		return '';
	}

	/**
	 * This app's copy of an estimate it made follows the save (so an older screen can never put back what changed). $from: which
	 * line of $doc each one was (ZEST_Line_Edits::apply()), null for a new one. What only this copy says of a line (its size, its
	 * note) stays on it.
	 */
	private static function sync_local_row( array $doc, array $lines, string $notes, int $uid, ?array $wire = null, ?string $reference = null, ?array $from = null ): void {
		$row = self::local_row( $doc, 'estimate' );
		if ( ! $row ) {
			return;
		}
		$old   = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$old   = is_array( $old ) ? array_values( array_filter( $old, 'is_array' ) ) : array();
		$at    = ZEST_Same_Lines::pairs( ZEST_Line_Edits::lines_from_doc( $doc ), $old, array( 'ZEST_Sizes', 'of_team' ) );
		$from  = $from ?? array_keys( $lines );
		$items = array();
		foreach ( $lines as $i => $l ) {
			$item    = array( 'description' => (string) $l['name'], 'sub_description' => (string) $l['description'], 'quantity' => (float) $l['qty'], 'unit_price' => (float) $l['rate'] );
			$items[] = array_replace( ZEST_Sizes::rest( $item, $old[ $at[ $from[ $i ] ?? -1 ] ?? -1 ] ?? array() ), $item );
		}
		$items = ZEST_Sizes::read_back( $items, $old );
		global $wpdb;
		$data = array( 'items_json' => wp_json_encode( $items ), 'item_count' => count( $items ), 'notes' => $notes, 'updated_at' => current_time( 'mysql', true ), 'seal_hold' => (string) ( $row['seal_hold'] ?? '' ) ) + ( null !== $reference ? array( 'reference' => $reference ) : array() );
		$data = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::row( $data, $row, $wire ) : $data;
		$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, $uid ), $data );
		$wpdb->update( ZEST_DB::estimates_table(), $data, array( 'id' => (int) $row['id'] ) );
		if ( ! ZEST_Own_Lines::has( $row ) ) {
			ZEST_Own_Lines::got( (int) $row['id'] );   // it has all that is there
		}
		if ( function_exists( 'zest_usage' ) ) {
			zest_usage( 'estimate_edited', (int) $row['id'] );
		}
	}

	/* ================================================================ history */

	/** One row per change, state 'pending' until the billing system answers. */
	public static function log( string $batch, string $kind, string $id, string $number, int $uid, string $initials, array $log, string $reason ): bool {
		if ( ! class_exists( 'ZEST_DB' ) ) {
			return false;
		}
		global $wpdb;
		$now = current_time( 'mysql', true );
		foreach ( $log as $r ) {
			$row = array(
				'batch'         => substr( $batch, 0, 64 ),
				'created_at'    => $now,
				'user_id'       => $uid,
				'initials'      => substr( $initials, 0, 8 ),
				'doc_kind'      => $kind,
				'billing_id'    => $id,
				'doc_number'    => substr( $number, 0, 40 ),
				'line_no'       => (int) ( $r['line_no'] ?? 0 ),
				'change_type'   => substr( (string) ( $r['type'] ?? '' ), 0, 10 ),
				'field'         => substr( (string) ( $r['field'] ?? '' ), 0, 20 ),
				'slot'          => substr( (string) ( $r['slot'] ?? '' ), 0, 40 ),
				'option_id'     => substr( (string) ( $r['option'] ?? '' ), 0, 40 ),
				'before_text'   => self::cut( (string) ( $r['before'] ?? '' ) ),
				'after_text'    => self::cut( (string) ( $r['after'] ?? '' ) ),
				'before_amount' => $r['before_amount'] ?? null,
				'after_amount'  => $r['after_amount'] ?? null,
				'reason'        => self::cut( $reason ),
				'verified'      => 0,
				'state'         => 'pending',
			);
			$label = mb_substr( self::cut( (string) ( $r['label'] ?? '' ) ), 0, 120, 'UTF-8' );
			$ok    = '' !== $label && $wpdb->insert( ZEST_DB::line_changes_table(), $row + array( 'line_label' => $label ) );
			if ( ! $ok ) {
				$ok = $wpdb->insert( ZEST_DB::line_changes_table(), $row );   // a table not upgraded yet still keeps the change
			}
			if ( ! $ok ) {
				self::mark( $batch, 'failed', false );
				return false;
			}
		}
		return true;
	}

	/** What became of a save's changes. $was: what they were until now, so that an earlier press of the same save that failed is not told as saved with it. */
	public static function mark( string $batch, string $state, bool $verified, string $was = 'pending' ): void {
		global $wpdb;
		$wpdb->update( ZEST_DB::line_changes_table(), array( 'state' => $state, 'verified' => $verified ? 1 : 0 ), array( 'batch' => $batch, 'state' => $was ) );
	}

	/**
	 * The last 50 saved changes to a document, newest first. `save`: the changes saved together share it. $money: this person sees
	 * prices. $here: what the estimate went by before the billing system had it (ZEST_Changes::key()).
	 */
	public static function history( string $kind, string $id, bool $money = true, string $here = '' ): array {
		if ( '' === $id || ! class_exists( 'ZEST_DB' ) ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . ZEST_DB::line_changes_table() // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::line_changes_table())
			. " WHERE doc_kind = %s AND billing_id IN ( %s, %s ) AND state = 'saved' ORDER BY id DESC LIMIT 50",
			$kind, $id, '' !== $here ? $here : $id
		), ARRAY_A );
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$u     = get_userdata( (int) $r['user_id'] );
			$line  = ZEST_Line_Edits::summary( array( array( 'line_no' => (int) $r['line_no'], 'type' => (string) $r['change_type'], 'field' => (string) $r['field'], 'before' => (string) $r['before_text'], 'after' => (string) $r['after_text'], 'label' => (string) ( $r['line_label'] ?? '' ) ) ), $money );
			$at    = (int) strtotime( (string) $r['created_at'] . ' UTC' );
			$out[] = array(
				'save'     => substr( (string) $r['batch'], 0, 12 ),
				'when'     => $at > 0 && class_exists( 'ZEST_Change_Note' ) ? ZEST_Change_Note::when( $at ) : (string) $r['created_at'],
				'who'      => trim( ( $u ? (string) $u->display_name : '' ) . ( '' !== (string) $r['initials'] ? ' (' . $r['initials'] . ')' : '' ) ),
				'what'     => (string) ( $line[0] ?? '' ),
				'reason'   => (string) $r['reason'],
				'verified' => 1 === (int) $r['verified'],
				'crm'      => class_exists( 'ZEST_Change_Note' ) ? ZEST_Change_Note::words( (int) ( $r['crm_lead'] ?? 0 ) ) : '',
				'sizes'    => class_exists( 'ZEST_FB_Sizes' ) ? ZEST_FB_Sizes::history_words( (string) $r['batch'] ) : '',
			);
		}
		return $out;
	}
}
