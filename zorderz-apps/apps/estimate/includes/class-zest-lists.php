<?php
/**
 * ZEST_Lists - what the widget's two lists hold: the open estimates and the past ones, each with its follow-up.
 *
 *   open      every estimate that is still undecided, sent to the customer or not: it leaves when it is accepted, invoiced
 *             or declined, and one whose follow-up says declined stays, folded away by the screen. Each estimate once, only
 *             while it is open by what was said last, here or in the billing system (ZEST_Last_Word). One the billing system
 *             never took is marked (`apart`): the screen keeps it beside the others and counts it nowhere
 *   history   the newest estimates; one an administrator took off the lists (void) for the admin tier only, who can put it
 *             back from there. A row that is not the newest of its estimate says which one is (`older`).
 *
 * A test estimate of a Privacy View account is on neither list, whoever asks: it is in no count and no total. The two it
 * is for, the account and its administrator, get theirs beside the open list (`tests`, ZEST_PV_Test::rows()).
 *
 * WHOSE. The admin tier sees all (ZEST_Access::is_admin_tier(): an administrator role, unless the platform's data
 * permissions say this person does not see other people's data). Anyone else sees their own (ZEST_Salesperson's rule:
 * created, named on it, or granted) and the estimates sent to them to follow up, less any an administrator removed
 * their access to. Where the business switched it on (ZEST_Rights::sees_all_open()), the office's Open list holds
 * everybody's; opening one still goes by whose it is.
 *
 * Each row says when it was made, where it stands in words, whether it still needs a price or an email address, what it
 * comes to (for somebody who sees prices), and, where the list holds other people's estimates, whose it is; `people` are
 * then the names it can be narrowed to. It carries its newest follow-up as ZEST_Followup_Ajax::view() words it, whether it has any follow-up history,
 * and whether a follow-up may be recorded on it; with the rhythm on, also its follow-up line (`follow`, ZEST_Follow_Lines);
 * the reply carries what this person may do (`followups`; `followups.reach`: the three buttons). For an
 * account in Privacy View every row is built again from a list of fields (ZEST_Privacy_View::list_row()).
 *
 * For the owner and administrators a row also says who sold it, where, and the main thing sold (ZEST_Book_Ajax::facts()), and
 * the Open list says how many it leaves out, and why (`left`).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-last-word.php';

class ZEST_Lists {

	/** Rows the Open list holds at most. */
	const OPEN_MAX = 800;

	/** A list's reply: { rows, people?, more?, left?, followups, tests }. $which: open | history. */
	public static function reply( int $uid, string $which ): array {
		$rows = 'open' === $which ? self::open_rows( $uid ) : self::rows_for( $uid, ZEST_Access::is_admin_tier( $uid ) ? '1=1' : "status <> 'void'", 200, self::sent_to_me( $uid ) );
		$full = 'open' === $which && count( $rows ) >= self::OPEN_MAX;
		$look = ZEST_Last_Word::look( $rows );
		$left = array();
		if ( 'open' === $which ) {
			$left = ZEST_Last_Word::left_out( $rows, $look );
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $look ) {
				return '' === $look[ (int) $r['id'] ]['why'] && 0 === $look[ (int) $r['id'] ]['older'];
			} ) );
		}
		$ids  = array();
		foreach ( $rows as $row ) {
			$ids[] = (int) $row['id'];
		}
		$bk  = class_exists( 'ZEST_Book_Ajax' ) && ZEST_Book_Ajax::viewer( $uid )['book'];   // never the shared device or Privacy View
		$amt = ZEST_Billing_View::sees_prices( $uid );
		$all = ZEST_Access::is_admin_tier( $uid ) || ( 'open' === $which && self::sees_all( $uid ) );   // other people's are on it
		$fu  = class_exists( 'ZEST_Followup_Ajax' ) ? ZEST_Followup_Ajax::for_list( $ids, $uid ) : array( 'map' => array(), 'any' => array(), 'meta' => null );
		$pv  = class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on();
		$on  = ! $pv && class_exists( 'ZEST_Follow_Lines' ) && ZEST_Follow_Clock::on();
		$at  = $on ? ZEST_Last_Word::rest_sent_there( ZEST_Follow_Lines::for_list( $rows, $uid ), $look ) : array();
		$out = array();
		$who = array();
		foreach ( $rows as $row ) {
			$id      = (int) $row['id'];
			$latest  = $fu['map'][ $id ] ?? null;
			$history = ! empty( $fu['any'][ $id ] );
			$marks   = 'open' === $which && $look[ $id ]['apart'] ? array( 'apart' => true ) : ( $look[ $id ]['older'] ? array( 'older' => $look[ $id ]['older'] ) : array() );
			if ( $pv ) {
				$out[] = ZEST_Privacy_View::list_row( $row, $latest, $history ) + array_intersect_key( $marks, array( 'apart' => 1 ) );
				continue;
			}
			$r = self::public_row( $row ) + self::at_a_glance( $row, $amt, $look[ $id ] ) + $marks + ( $bk ? ZEST_Book_Ajax::facts( $row, ZEST_Book::lines_from_items( $row['items_json'] ?? '' ), $amt ) : array() );
			if ( $all ) {
				$r['who'] = self::people( $row );
				$who     += array_flip( $r['who'] );
			}
			$r['followup']         = $latest;
			$r['followup_history'] = $history;
			$r['can_follow']       = class_exists( 'ZEST_Followup_Ajax' ) && '' === ZEST_Followup_Ajax::not_open( $row );
			$r['declined']         = (bool) ( $latest['declined'] ?? false );
			if ( $on ) {
				$r['follow'] = $at[ $id ] ?? null;
			}
			$out[] = $r;
		}
		$tests = 'open' === $which && class_exists( 'ZEST_PV_Test' ) ? ZEST_PV_Test::rows( $uid ) : array();
		if ( $pv ) {
			return ZEST_Privacy_View::list_reply( $out ) + ( $tests ? array( 'tests' => $tests ) : array() );
		}
		$reply = array( 'rows' => $out ) + ( $tests ? array( 'tests' => $tests ) : array() );
		if ( $all ) {
			$names = array_map( 'strval', array_keys( $who ) );
			natcasesort( $names );
			$reply['people'] = array_values( $names );
		}
		if ( $full ) {
			$reply['more'] = true;
		}
		if ( $bk && $left ) {
			$reply['left'] = $left;
		}
		if ( is_array( $fu['meta'] ) ) {
			$reply['followups'] = $fu['meta'];
		}
		return $reply;
	}

	/** One estimate as a list shows it. */
	public static function public_row( array $row ): array {
		return array(
			'id'       => (int) $row['id'],
			'customer' => (string) $row['customer_name'],
			'number'   => (string) $row['billing_doc_num'],
			'status'   => (string) $row['status'],
			'created'  => (string) $row['created_at'],
			'items'    => (int) $row['item_count'],
		);
	}

	/** The office's switch: everybody's estimates on the Open list of somebody who is not of the admin tier. */
	private static function sees_all( int $uid ): bool {
		return class_exists( 'ZEST_Rights' ) && ZEST_Rights::sees_all_open( $uid );
	}

	/** { when, word, needs_price, needs_email, total: only for somebody who sees prices }. $at: ZEST_Last_Word's answer for the row. */
	private static function at_a_glance( array $row, bool $amounts, array $at ): array {
		$total = 0 === $at['older'] && null !== $at['total'] ? $at['total'] : ( class_exists( 'ZEST_Doc_Renderer' ) ? ZEST_Doc_Renderer::row_total( $row ) : 0.0 );
		return array(
			'when'        => self::when( $row ),
			'word'        => self::word( $row, 0 === $at['older'] ? $at : array() ),
			'needs_price' => $total <= 0.004,
			'needs_email' => self::needs_email( $row ),
		) + ( $amounts ? array( 'total' => $total ) : array() ) + ( ZEST_Sheet::alone() && ! self::was_sent( $row ) ? array( 'unsent' => true ) : array() );
	}

	/** Has the customer got it? */
	public static function was_sent( array $row ): bool {
		return 'sent' === (string) ( $row['status'] ?? '' ) || ! empty( $row['sent_at'] );
	}

	/** Is there no address to send it to, though the billing system could send it? */
	public static function needs_email( array $row ): bool {
		return 'estimate' === (string) ( $row['doc_type'] ?? 'estimate' ) && '' === trim( (string) ( $row['customer_email'] ?? '' ) )
			&& ( '' !== (string) ( $row['billing_doc_id'] ?? '' ) || ( class_exists( 'ZEST_FreshBooks' ) && ZEST_FreshBooks::is_configured() ) );
	}

	/** The day it was made (the site's own clock), as the business writes a day. */
	public static function when( array $row ): string {
		$t = (int) strtotime( substr( (string) ( $row['created_at'] ?? '' ), 0, 10 ) . ' 12:00:00 UTC' );
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y';
		return $t > 0 ? ( function_exists( 'wp_date' ) ? (string) wp_date( $f, $t, new DateTimeZone( 'UTC' ) ) : gmdate( $f, $t ) ) : '';
	}

	/**
	 * Where it stands, in words: what this app knows, moved on by the billing system's own status where that was read, and by the
	 * last word on it where that is given ($at, ZEST_Last_Word).
	 */
	public static function word( array $row, array $at = array() ): string {
		$st   = (string) ( $row['status'] ?? '' );
		$copy = (int) ( $at['st'] ?? 0 );
		if ( 'gone' === ( $at['why'] ?? '' ) && 'void' !== $st ) {
			return 2 === $at['vis'] ? __( 'Archived', 'zorderz' ) : __( 'Deleted in billing', 'zorderz' );
		}
		if ( 'void' === $st && class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ) {
			return __( 'Off the lists', 'zorderz' );   // whatever it was before
		}
		if ( 'converted' === $st || 6 === $copy ) {
			return __( 'Invoiced', 'zorderz' );
		}
		if ( 'accepted' === $st || ! empty( $row['accepted_at'] ) || 5 === $copy ) {
			return __( 'Accepted', 'zorderz' );
		}
		$fixed = array( 'declined' => class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ? __( 'Said no', 'zorderz' ) : __( 'Declined', 'zorderz' ), 'void' => __( 'Off the lists', 'zorderz' ), 'imported' => __( 'Imported', 'zorderz' ) );
		if ( isset( $fixed[ $st ] ) ) {
			return $fixed[ $st ];
		}
		$seen = class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::follow_signal( (int) ( $row['billing_status'] ?? 0 ) ) : '';
		$seen = $copy >= 2 && $copy > ( array( 'sent' => 2, 'viewed' => 3, 'replied' => 4 )[ $seen ] ?? 0 ) ? array( 2 => 'sent', 3 => 'viewed', 4 => 'replied' )[ $copy ] : $seen;
		if ( 'viewed' === $seen || 'replied' === $seen ) {
			return 'viewed' === $seen ? __( 'Viewed', 'zorderz' ) : __( 'Replied', 'zorderz' );
		}
		if ( 'sent' === $st || 'sent' === $seen || ! empty( $row['sent_at'] ) ) {
			return __( 'Sent', 'zorderz' );
		}
		$own = class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone();   // whoever works alone approves by sending
		return ! empty( $row['approved_at'] ) && ! $own ? __( 'Approved, not sent', 'zorderz' ) : __( 'Not sent', 'zorderz' );
	}

	/** Whose it is: the names of the people it names, or their codes where nobody here has them. */
	public static function people( array $row ): array {
		$sp  = ZEST_Salesperson::for_row( $row );
		$out = array();
		foreach ( $sp['salesperson_uids'] as $uid ) {
			$u = get_userdata( (int) $uid );
			if ( $u && '' !== trim( (string) $u->display_name ) ) {
				$out[] = trim( (string) $u->display_name );
			}
		}
		return array_values( array_unique( $out ? $out : array_map( 'strval', $sp['salesperson_initials'] ) ) );
	}

	/** The estimates whose follow-up was sent to this person, less any an administrator removed their access to. */
	private static function sent_to_me( int $uid ): array {
		if ( ! class_exists( 'ZEST_Followup' ) || ZEST_Access::is_admin_tier( $uid ) ) {
			return array();   // the admin tier's lists are not narrowed to "mine", so there is nothing to add
		}
		$ids = array_map( 'intval', (array) ZEST_Followup::quiet( static function () use ( $uid ) {
			return ZEST_Followup::sent_to( $uid );
		}, array() ) );
		$off = class_exists( 'ZEST_Access_Requests' ) ? array_map( 'intval', (array) ZEST_Access_Requests::revoked_rows( $uid ) ) : array();
		return array_values( array_diff( $ids, $off ) );
	}

	/** The Open list's rows: everything undecided, a sent one too, so nothing that waits for an answer is out of sight; and whatever has a follow-up that stands. */
	private static function open_rows( int $uid ): array {
		$where = "( status IN ('created','stub','open') OR ( status IN ('updated','sent') AND doc_type = 'estimate' AND accepted_at IS NULL ) )";
		$with  = class_exists( 'ZEST_Followup' ) ? array_map( 'intval', (array) ZEST_Followup::quiet( static function () {
			return ZEST_Followup::with_followup();
		}, array() ) ) : array();
		if ( $with ) {
			$where = '(' . $where . ' OR ( id IN (' . implode( ',', $with ) . ") AND doc_type = 'estimate' AND accepted_at IS NULL AND status NOT IN ('accepted','converted','void') ))";
		}
		return self::rows_for( $uid, $where, self::OPEN_MAX, self::sent_to_me( $uid ), self::sees_all( $uid ) );
	}

	/**
	 * The person's undecided estimates, for a count: { id, out: the customer has it, total }. The Open list's rows, without the
	 * ones the customer has said yes or no to.
	 *
	 * @return array[]
	 */
	public static function undecided( int $uid ): array {
		$out = array();
		foreach ( self::open_rows( $uid ) as $row ) {
			$st     = (string) ( $row['status'] ?? '' );
			$signal = class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::follow_signal( (int) ( $row['billing_status'] ?? 0 ) ) : '';
			if ( ! empty( $row['accepted_at'] ) || in_array( $st, array( 'accepted', 'converted', 'declined', 'void', 'imported' ), true ) || (int) ( $row['converted_invoice_id'] ?? 0 ) > 0 || 'accepted' === $signal ) {
				continue;
			}
			$out[] = array(
				'id'    => (int) $row['id'],
				'out'   => 'sent' === $st || ! empty( $row['sent_at'] ) || in_array( $signal, array( 'sent', 'viewed', 'replied' ), true ),
				'total' => ZEST_Doc_Renderer::row_total( $row ),
			);
		}
		return $out;
	}

	/**
	 * This app's whole rows for a list, newest first. $where is one of this class's own fixed clauses (its only values
	 * are whole numbers). $also: estimates
	 * that are on this person's list whatever the row says (the ones sent to them to follow up), as whole numbers. $all:
	 * everybody's, for somebody who is not of the admin tier.
	 */
	private static function rows_for( int $uid, string $where, int $limit = 100, array $also = array(), bool $all = false ): array {
		global $wpdb;
		$table = ZEST_DB::estimates_table();
		$real  = ZEST_Access::real_sql();   // no test estimate, whoever asks
		if ( $all || ZEST_Access::is_admin_tier( $uid ) ) {
			$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE ({$where}){$real} ORDER BY created_at DESC, id DESC LIMIT %d", $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is ZEST_DB::estimates_table(); $where is one of this class's fixed clauses, its only values int-cast ids; $real one of two fixed texts
		} else {
			// "mine" = created, named on it (salesperson column: a routed stub is its routed person's), or granted
			list( $mine, $args ) = ZEST_Salesperson::mine_sql( $uid );
			$also = array_values( array_filter( array_map( 'intval', $also ) ) );
			if ( $also ) {
				$mine = '(' . $mine . ' OR id IN (' . implode( ',', $also ) . '))';
			}
			$args[] = $limit;
			$sql    = $wpdb->prepare( "SELECT * FROM {$table} WHERE ({$where}) AND ({$mine}){$real} ORDER BY created_at DESC, id DESC LIMIT %d", $args ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is ZEST_DB::estimates_table(); $where is one of this class's fixed clauses, its only values int-cast ids; $mine is ZEST_Salesperson::mine_sql()'s fragment of placeholders and int-cast ids; $real one of two fixed texts
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above, in each branch
		return is_array( $rows ) ? $rows : array();
	}
}
