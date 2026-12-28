<?php
/**
 * ZJOB_Supplier_Invoices — a supplier's invoices, matched to the job by the PO printed on them, and only by that.
 *
 * A PO leads to the one job, or the one approved shop-stock order, that carries it. Anything else (none printed, not in
 * this business's shape, carried by no job or by two) is FLAGGED with the reason and waits for a person, who picks the
 * job and says why. Nothing here guesses from names, amounts or dates.
 *
 * A person records invoices on the materials desk (ZJOB_Project_Orders::desk_ok): number, date, PO, amount. One that was
 * flagged is looked at again whenever the desk is opened: an order, or the job's invoice, may carry its PO by then. A match
 * somebody made by hand is theirs to take back, and an administrator's; one made by its PO holds as long as the PO does.
 *
 * On the Project it belongs to, a matched invoice is shown to the desk's people, or to everybody who may open the Project
 * where the business says so (`supplier_invoices_shown_to`, on the desk and in an Identity Pack). What it comes to is
 * only for whoever the price book lets see costs.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Supplier_Invoices {

	const OPT_READY  = 'zjob_supplier_invoices_ready';
	const ST_MATCHED = 'matched';
	const ST_FLAGGED = 'flagged';

	public static function init(): void {
		add_action( 'wp_ajax_zjob_supinv', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_supplier_invoices';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			supplier VARCHAR(64) NOT NULL DEFAULT '',
			number VARCHAR(48) NOT NULL DEFAULT '',
			inv_date DATE NULL DEFAULT NULL,
			po_raw VARCHAR(64) NOT NULL DEFAULT '',
			amount_cents BIGINT(20) NOT NULL DEFAULT 0,
			state VARCHAR(16) NOT NULL DEFAULT 'flagged',
			why VARCHAR(191) NOT NULL DEFAULT '',
			project_id VARCHAR(40) NOT NULL DEFAULT '',
			stock_order_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			matched_how VARCHAR(8) NOT NULL DEFAULT '',
			matched_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			matched_note VARCHAR(255) NOT NULL DEFAULT '',
			matched_at DATETIME NULL DEFAULT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY state (state),
			KEY project_id (project_id)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( self::OPT_READY, 1 );
	}

	public static function ready(): bool {
		return function_exists( 'get_option' ) && 1 === (int) get_option( self::OPT_READY, 0 );
	}

	/**
	 * A PO as compared: capitals and digits only, and a number without its leading zeros ("po-0001001" and "PO1001"
	 * are one PO). Only the comparison is loosened; what was printed is kept as printed. PURE.
	 */
	public static function norm( string $po ): string {
		$n = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $po ) );
		return preg_match( '/^([A-Z]+)0*(\d+)$/', $n, $m ) ? $m[1] . $m[2] : $n;
	}

	/**
	 * PURE: what shape a printed PO has under these settings.
	 *
	 * @return array{kind:string,digits:string,norm:string,why:string} kind none | foreign | stock | job
	 */
	public static function classify( string $po_raw, array $settings ): array {
		$n = self::norm( $po_raw );
		if ( '' === $n ) {
			return array( 'kind' => 'none', 'digits' => '', 'norm' => '', 'why' => __( 'No PO on the invoice.', 'zorderz' ) );
		}
		$prefix  = self::norm( (string) ( $settings['prefix'] ?? '' ) );
		$foreign = array( 'kind' => 'foreign', 'digits' => '', 'norm' => $n, 'why' => __( 'Not this business\'s PO shape.', 'zorderz' ) );
		if ( '' === $prefix || 0 !== strpos( $n, $prefix ) || ! preg_match( '/(\d+)$/', $n, $dm ) ) {
			return $foreign;
		}
		$digits = $dm[1];
		$stock  = self::norm( (string) $settings['prefix'] . (string) ( $settings['stock_prefix'] ?? ZJOB_Project_Orders::PO_STOCK_DEFAULT ) );
		if ( 0 === strpos( $n, $stock ) && $n === $stock . $digits ) {
			return array( 'kind' => 'stock', 'digits' => $digits, 'norm' => $n, 'why' => '' );
		}
		if ( $n !== $prefix . $digits ) {
			return $foreign;
		}
		return array( 'kind' => 'job', 'digits' => $digits, 'norm' => $n, 'why' => '' );
	}

	/**
	 * PURE: the match for a classified PO, given the jobs that carry it and whether a shop-stock order does. Exactly one
	 * job, or one stock order; otherwise flagged, with the reason.
	 *
	 * @param string[] $carriers project ids carrying this PO
	 * @return array{project_id:string,stock_order_id:int,why:string}
	 */
	public static function decide( array $c, array $carriers, int $stock_order_id = 0 ): array {
		$none = static function ( string $why ): array {
			return array( 'project_id' => '', 'stock_order_id' => 0, 'why' => $why );
		};
		if ( in_array( $c['kind'], array( 'none', 'foreign' ), true ) ) {
			return $none( (string) $c['why'] );
		}
		if ( 'stock' === $c['kind'] ) {
			return $stock_order_id > 0
				? array( 'project_id' => '', 'stock_order_id' => $stock_order_id, 'why' => '' )
				: $none( __( 'A shop-stock PO no approved stock order carries.', 'zorderz' ) );
		}
		$carriers = array_values( array_unique( array_filter( array_map( 'strval', $carriers ), static function ( $pid ) {
			// A supplier's bill never lands on a Privacy View account's test.
			return '' !== $pid && ( ! class_exists( 'ZJOB_Project_PV_Test' ) || ! ZJOB_Project_PV_Test::may_be_test( $pid ) );
		} ) ) );
		if ( 1 === count( $carriers ) ) {
			return array( 'project_id' => $carriers[0], 'stock_order_id' => 0, 'why' => '' );
		}
		return $none( $carriers ? __( 'That PO is on more than one job.', 'zorderz' ) : __( 'No job carries that PO.', 'zorderz' ) );
	}

	/** What a printed PO points at (reads the orders). */
	public static function resolve( string $po_raw ): array {
		global $wpdb;
		$c = self::classify( $po_raw, ZJOB_Project_Orders::po_settings() );
		if ( 'stock' === $c['kind'] ) {
			$o  = ZJOB_Project_Orders::get( (int) $c['digits'] );
			$ok = $o && ZJOB_Project_Orders::is_stock( $o ) && self::norm( (string) $o['po'] ) === $c['norm'];
			return self::decide( $c, array(), $ok ? (int) $o['id'] : 0 );
		}
		$carriers = array();
		if ( 'job' === $c['kind'] && ZJOB_Project_Orders::ready() ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, project_id, po FROM ' . ZJOB_Project_Orders::table() . ' WHERE po LIKE %s AND status <> %s AND project_id <> %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
				'%' . $wpdb->esc_like( $c['digits'] ), ZJOB_Project_Orders::ST_DISCARDED, ZJOB_Project_Orders::STOCK_PROJECT ), ARRAY_A );
			foreach ( $rows as $r ) {
				if ( self::norm( (string) $r['po'] ) !== $c['norm'] ) {
					continue;
				}
				// An order that names an earlier job carries that job's PO: the invoice belongs there.
				$o          = ZJOB_Project_Orders::get( (int) $r['id'] );
				$orig       = $o ? ZJOB_Project_Orders::orig_project( $o ) : null;
				$carriers[] = $orig ? (string) $orig['id'] : (string) $r['project_id'];
			}
			// No order on record (placed at the counter and never entered): the job whose invoice is that number.
			if ( ! $carriers && class_exists( 'ZJOB_Project_Refs' ) ) {
				$by_id = ZJOB_Project_Refs::project_for( 'invoice', ltrim( $c['digits'], '0' ) );
				foreach ( array_unique( array_merge( ZJOB_Project_Refs::projects_with_invoice( $c['digits'] ), '' !== $by_id ? array( $by_id ) : array() ) ) as $pid ) {
					if ( self::norm( ZJOB_Project_Orders::po_for( (array) Zjob_Project::get( $pid ) ) ) === $c['norm'] ) {
						$carriers[] = $pid;
					}
				}
			}
		}
		return self::decide( $c, $carriers );
	}

	/** Record one invoice and match it. @return int the row id */
	public static function add( string $supplier, string $number, string $date, string $po_raw, int $amount_cents, int $uid ): int {
		global $wpdb;
		$r     = self::resolve( $po_raw );
		$state = ( '' !== $r['project_id'] || $r['stock_order_id'] > 0 ) ? self::ST_MATCHED : self::ST_FLAGGED;
		$ok    = $wpdb->insert( self::table(), array(
			'supplier'       => substr( sanitize_key( $supplier ), 0, 64 ),
			'number'         => ZJOB_Project_Orders::clean_text( $number, 48 ),
			'inv_date'       => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : null,
			'po_raw'         => ZJOB_Project_Orders::clean_text( $po_raw, 64 ),
			'amount_cents'   => max( 0, $amount_cents ),
			'state'          => $state,
			'why'            => mb_substr( $r['why'], 0, 191 ),
			'project_id'     => $r['project_id'],
			'stock_order_id' => $r['stock_order_id'],
			'matched_how'    => self::ST_MATCHED === $state ? 'po' : '',
			'matched_at'     => self::ST_MATCHED === $state ? current_time( 'mysql', true ) : null,
			'created_by'     => $uid,
			'created_at'     => current_time( 'mysql', true ),
		) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/** Is this supplier's invoice recorded already? "AB-1001" and "AB1001" are one number. */
	public static function recorded( string $supplier, string $number ): bool {
		global $wpdb;
		$n = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $number ) );
		return '' !== $n && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE supplier = %s AND UPPER( REPLACE( REPLACE( number, '-', '' ), ' ', '' ) ) = %s", substr( sanitize_key( $supplier ), 0, 64 ), $n ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
	}

	/** Look at a flagged invoice's PO again. The row as it stands then. */
	public static function rematch( array $row ): array {
		global $wpdb;
		if ( self::ST_FLAGGED !== $row['state'] ) {
			return $row;
		}
		$r  = self::resolve( (string) $row['po_raw'] );
		$ok = '' !== $r['project_id'] || $r['stock_order_id'] > 0;
		if ( ! $ok && mb_substr( $r['why'], 0, 191 ) === (string) $row['why'] ) {
			return $row;
		}
		$set = array(
			'state'          => $ok ? self::ST_MATCHED : self::ST_FLAGGED,
			'why'            => mb_substr( $r['why'], 0, 191 ),
			'project_id'     => $r['project_id'],
			'stock_order_id' => $r['stock_order_id'],
			'matched_how'    => $ok ? 'po' : '',
			'matched_at'     => $ok ? current_time( 'mysql', true ) : null,
		);
		return 1 === (int) $wpdb->update( self::table(), $set, array( 'id' => (int) $row['id'], 'state' => self::ST_FLAGGED ) ) ? array_merge( $row, $set ) : $row;
	}

	/** Take a match back that a person made: whoever made it, or an administrator. '' when it was, else why not. */
	public static function unmatch( int $id, int $uid ): string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the id is a placeholder.
		if ( ! is_array( $row ) || self::ST_MATCHED !== $row['state'] ) {
			return __( 'That invoice is not matched.', 'zorderz' );
		}
		if ( ! self::may_unmatch( $row, $uid ) ) {
			return 'hand' === $row['matched_how'] ? __( 'Only the person who matched it, or an administrator, can take it back.', 'zorderz' )
				: __( 'This one was matched by its PO. It changes only when the PO does.', 'zorderz' );
		}
		$n = $wpdb->update( self::table(), array( 'state' => self::ST_FLAGGED, 'why' => '', 'project_id' => '', 'stock_order_id' => 0, 'matched_how' => '', 'matched_by' => 0, 'matched_note' => '', 'matched_at' => null ),
			array( 'id' => $id, 'state' => self::ST_MATCHED, 'matched_how' => 'hand' ) );
		return 1 === (int) $n ? '' : __( 'That invoice is not matched.', 'zorderz' );
	}

	private static function may_unmatch( array $row, int $uid ): bool {
		return 'hand' === (string) $row['matched_how'] && ( (int) $row['matched_by'] === $uid || ZJOB_Project_Orders::site_admin( $uid ) );
	}

	/**
	 * The supplier invoices matched to a Project, newest first, for somebody who has already been found to be able to open it:
	 * { id, supplier, number, day, po, how, amount: a text or '', may_undo }. None for whoever is not shown them.
	 */
	public static function for_project( array $project, int $uid ): array {
		global $wpdb;
		$desk = class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::desk_ok( $uid );
		if ( ! self::ready() || $uid <= 0 || '' === (string) ( $project['id'] ?? '' ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) )
			|| ( ! $desk && 'everyone' !== ZJOB_Project_Orders::po_settings()['bills'] ) ) {
			return array();
		}
		$money = ZJOB_Project_Orders::sees_costs( $uid );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE project_id = %s AND state = %s ORDER BY inv_date DESC, id DESC LIMIT 30', (string) $project['id'], self::ST_MATCHED ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
		return array_map( static function ( $r ) use ( $money, $desk, $uid ) {
			$by = 'hand' === $r['matched_how'] && (int) $r['matched_by'] > 0 ? ZJOB_Projects_Ajax::person( (int) $r['matched_by'] ) : '';
			return array(
				'id'       => (int) $r['id'],
				'supplier' => (string) $r['supplier'],
				'number'   => (string) $r['number'],
				'day'      => class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::day_words( (string) $r['inv_date'] ) : (string) $r['inv_date'],
				'po'       => (string) $r['po_raw'],
				'how'      => 'hand' !== $r['matched_how'] ? __( 'matched by its PO', 'zorderz' )
					/* translators: 1: a person, 2: how they know that it is this job */
					: ( '' !== $by ? rtrim( sprintf( __( 'matched by %1$s: %2$s', 'zorderz' ), $by, (string) $r['matched_note'] ), ': ' ) : (string) $r['matched_note'] ),
				'amount'   => $money && (int) $r['amount_cents'] > 0 ? ( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( (int) $r['amount_cents'] / 100 ) : number_format( (int) $r['amount_cents'] / 100, 2 ) ) : '',
				'may_undo' => $desk && self::may_unmatch( $r, $uid ),
			);
		}, $rows );
	}

	/** A person matches a flagged invoice to a job, with a reason. A job they may open: it is listed there. */
	public static function match_by_hand( int $id, string $project_id, string $note, int $uid ): bool {
		global $wpdb;
		$note    = ZJOB_Project_Orders::clean_text( $note, 255 );
		$project = $id > 0 && '' !== $note && class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $project_id ) )
			|| ( class_exists( 'Zjob_Project_Visibility' ) && ! Zjob_Project_Visibility::may_view_project( $uid, $project ) ) ) {
			return false;
		}
		return 1 === (int) $wpdb->update( self::table(),
			array( 'state' => self::ST_MATCHED, 'project_id' => $project_id, 'matched_how' => 'hand', 'matched_by' => $uid, 'matched_note' => $note, 'matched_at' => current_time( 'mysql', true ) ),
			array( 'id' => $id, 'state' => self::ST_FLAGGED ) );
	}

	/** The desk's list: flagged first. Amounts only for someone who may see supplier costs. */
	public static function desk_view( int $uid ): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		// A supplier's bill is a cost: only for whoever the price book lets see costs (the admin rung).
		$money = class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::sees_costs( $uid );
		$rows  = (array) $wpdb->get_results( 'SELECT * FROM ' . self::table() . " ORDER BY ( state = 'flagged' ) DESC, id DESC LIMIT 100", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; no input in the query.
		foreach ( $rows as $i => $r ) { // what carries its PO now may not have when it was recorded
			$rows[ $i ] = $i < 60 ? self::rematch( $r ) : $r;
		}
		usort( $rows, static function ( $a, $b ) {
			$c = ( self::ST_FLAGGED === $b['state'] ) <=> ( self::ST_FLAGGED === $a['state'] );
			return 0 !== $c ? $c : (int) $b['id'] <=> (int) $a['id'];
		} );
		return array_map( static function ( $r ) use ( $money ) {
			return array(
				'id'         => (int) $r['id'],
				'supplier'   => (string) $r['supplier'],
				'number'     => (string) $r['number'],
				'date'       => (string) $r['inv_date'],
				'day'        => class_exists( 'ZJOB_Part_Stage' ) ? ZJOB_Part_Stage::day_said( (string) $r['inv_date'] ) : (string) $r['inv_date'],
				'po'         => (string) $r['po_raw'],
				'state'      => (string) $r['state'],
				'why'        => (string) $r['why'],
				'project_id' => (string) $r['project_id'],
				'how'        => (string) $r['matched_how'],
				'amount'     => $money ? round( (int) $r['amount_cents'] / 100, 2 ) : null,
			);
		}, $rows );
	}

	/** Why this invoice cannot be recorded as it was typed; '' when it can. */
	public static function add_refusal( string $supplier, string $number, string $date, string $amount ): string {
		if ( '' === (string) preg_replace( '/[^A-Za-z0-9]/', '', $number ) ) {
			return __( 'Type the invoice number as the supplier printed it.', 'zorderz' );
		}
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || $date > (string) current_time( 'Y-m-d' ) ) {
			return __( 'Pick the invoice date (not a day to come).', 'zorderz' );
		}
		if ( '' !== $amount && ! preg_match( '/\A\d{1,9}(?:\.\d{1,3})?\z/', $amount ) ) {
			return __( 'The amount is a plain number, such as 1234.50. It may be left empty.', 'zorderz' );
		}
		return self::recorded( $supplier, $number ) ? __( 'That invoice is recorded already.', 'zorderz' ) : '';
	}

	/** add | match | unmatch | list, for the materials desk only. */
	public static function ajax(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( ! class_exists( 'ZJOB_Project_Orders' ) || ! ZJOB_Project_Orders::desk_ok( $uid ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Only the materials desk can record supplier invoices.', 'zorderz' ) ), 403 );
		}
		if ( ! self::ready() ) {
			wp_send_json_error( array( 'message' => __( 'Supplier invoices are not set up yet. Reload in a moment.', 'zorderz' ) ), 503 );
		}
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'list';
		$p  = static function ( string $k ): string {
			return isset( $_POST[ $k ] ) && ! is_array( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked above.
		};
		if ( 'add' === $op ) {
			$why = self::add_refusal( $p( 'supplier' ), $p( 'number' ), $p( 'date' ), $p( 'amount' ) );
			if ( '' !== $why ) {
				wp_send_json_error( array( 'message' => $why ), 400 );
			}
			if ( ! self::add( $p( 'supplier' ), $p( 'number' ), $p( 'date' ), $p( 'po' ), (int) round( 100 * (float) $p( 'amount' ) ), $uid ) ) {
				wp_send_json_error( array( 'message' => __( 'The invoice could not be saved.', 'zorderz' ) ), 500 );
			}
		} elseif ( 'match' === $op ) {
			$pid = $p( 'project_id' );
			if ( class_exists( 'Zdz_Ulid' ) && ! Zdz_Ulid::is_valid( $pid ) && class_exists( 'ZJOB_Materials_Desk' ) ) {
				$pid = ZJOB_Materials_Desk::project_for_code( $pid ); // a typed project code
			}
			if ( '' === $pid || ! self::match_by_hand( (int) $p( 'id' ), $pid, $p( 'note' ), $uid ) ) {
				wp_send_json_error( array( 'message' => __( 'Pick the job and say why.', 'zorderz' ) ), 400 );
			}
		} elseif ( 'unmatch' === $op ) {
			$why = self::unmatch( (int) $p( 'id' ), $uid );
			if ( '' !== $why ) {
				wp_send_json_error( array( 'message' => $why ), 409 );
			}
		}
		wp_send_json_success( array( 'invoices' => self::desk_view( $uid ) ) );
	}
}
