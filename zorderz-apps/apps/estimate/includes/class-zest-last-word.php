<?php
/**
 * ZEST_Last_Word - is an estimate still open, and what does it come to, by whoever said it last.
 *
 * This app's own row knows what happened here. It is not told when the billing system, or somebody working in it, accepts, deletes
 * or archives an estimate, or changes its price. A list that adds up open estimates asks this class, so that each estimate counts
 * once, only while it is open, and with its price of now.
 *
 *   of_row( row )     the last of these for one row, and when it was said (the Document desk: is the copy still the document?)
 *   look( rows )      for each of these rows of this app's:
 *       older    the id of a newer row of the same billing estimate (0: this is the newest one). Several rows of one estimate are
 *                one estimate: the newest speaks for it
 *       why      '' open as far as anybody said · 'done' accepted or invoiced, here or there, on any row of it · 'gone' deleted or
 *                archived in the billing system (vis: 2 archived)
 *       apart    the billing system never took it: it stands beside the open ones, and is in no figure (but one that waits on
 *                the Document desk goes there by itself, and is an ordinary one: ZEST_Away)
 *       st, day  how far along the billing system has it (ZEST_Book::WORDS; 0 not known), and the day on its document
 *       total    its price by the billing system, when that is the later word (null: this app's own lines are)
 *
 * WHO SAYS IT
 *   the ledger   the copy of the billing system's estimates that the site keeps (ZEST_Book::says()): accepted, invoiced, deleted,
 *                archived. Its amount is not used: a change this app makes there does not always show in it.
 *   said         what the billing system itself last answered about an estimate, whoever asked: the watch that looks for
 *                acceptances reads each open one's total anyway, and a change, a new estimate, or a look at one is answered with it.
 *                Kept as billing id => [ UTC time, total or null, 0 there | 1 deleted | 2 archived ], for the MAX newest, in one
 *                option that no page loads by itself.
 *   not in the ledger  an estimate that is not in a ledger that has caught up is one the billing system deleted: the ledger reads
 *                its history without the deleted ones. Said only of an estimate that was last heard of SLACK_S before the ledger
 *                caught up, and from the years it has read (ZEST_Book::whole()).
 *
 * WITHOUT A BILLING SYSTEM nothing is apart, nothing is missing from a ledger, and every price is this app's own. What it said for
 * certain while it was connected (accepted, deleted) stays said.
 *
 * Reads only, but for heard(). A read that fails says nothing about any estimate, and the list is as this app knows it.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Last_Word {

	const SAID    = 'zest_est_said';
	const MAX     = 1000;
	/** The same word again is written down only after this long. */
	const SAME_S  = 1800;
	/** How long before the ledger caught up an estimate must have been heard of last, to be missing from it. */
	const SLACK_S = 172800;

	const AS_NEW = array( 'older' => 0, 'why' => '', 'vis' => 0, 'apart' => false, 'st' => 0, 'day' => '', 'total' => null );

	public static function init(): void {
		add_action( 'zest_billing_saved', array( __CLASS__, 'on_saved' ), 10, 3 );
	}

	/* ================================================================== what was said */

	/** zest_billing_saved: the billing system took a change of this app's, and answered with the document as it is now. */
	public static function on_saved( $kind, $id, $doc ): void {
		if ( 'estimate' === $kind && is_array( $doc ) ) {
			self::heard( array( (string) $id => $doc ), time(), 0 );
		}
	}

	/** Somebody looked at this estimate in the billing system. (One that ZEST_Away gave, while it did not answer, is not its word.) */
	public static function seen( $doc, int $asked ): void {
		$id = is_array( $doc ) && ! isset( $doc['_away'] ) ? (string) ( $doc['id'] ?? ( $doc['estimateid'] ?? '' ) ) : '';
		if ( '' !== $id ) {
			self::heard( array( $id => $doc ), $asked );
		}
	}

	/** The total and the state of a document as the billing system answers it: [ total or null, 0 | 1 | 2 ]. */
	private static function of_doc( array $doc ): array {
		$a = is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['amount'] ?? null ) : ( $doc['amount'] ?? null );
		$v = is_numeric( $doc['vis_state'] ?? null ) ? (int) $doc['vis_state'] : 0;
		return array( is_numeric( $a ) ? round( (float) $a, 2 ) : null, in_array( $v, array( 1, 2 ), true ) ? $v : 0 );
	}

	/** What a document comes to, as the billing system answers it; null: it does not say. */
	public static function amount_of( array $doc ): ?float {
		return self::of_doc( $doc )[0];
	}

	/**
	 * The billing system gave these documents ([ billing id => document ]) to a question asked at $at (a Unix time: before the
	 * question, so that a change made while the answer was on its way is later than it). $same: a word that is the same as the one
	 * written down is written again only after this many seconds. An account in Privacy View leaves no trace. It is asked beside a
	 * save that is done already, so whatever goes wrong here stops nothing: the word is not kept, and the log says so.
	 */
	public static function heard( array $docs, int $at, int $same = self::SAME_S ): void {
		try {
			self::keep( $docs, $at, $same );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: what the billing system said of an estimate could not be kept (' . get_class( $e ) . ').' );
		}
	}

	private static function keep( array $docs, int $at, int $same ): void {
		if ( ! function_exists( 'get_option' ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on() ) ) {
			return;
		}
		$when = gmdate( 'Y-m-d H:i:s', $at );
		$next = static function () use ( $docs, $at, $when, $same ): ?array {
			$all = self::all( true );
			$new = '' === $all['since'];
			if ( $new ) {
				$all['since'] = $when;
			}
			foreach ( $docs as $id => $doc ) {
				$id  = (string) $id;
				$was = $all['of'][ $id ] ?? null;
				if ( ! is_array( $doc ) || 1 !== preg_match( '/\A[A-Za-z0-9_.:-]{1,50}\z/', $id ) || ( $was && $was[0] > $when ) ) {
					continue;   // somebody said something later
				}
				list( $total, $vis ) = self::of_doc( $doc );
				if ( $was && $was[2] === $vis && null !== $total && null !== $was[1] && abs( $was[1] - $total ) < 0.005 && strtotime( $was[0] . ' UTC' ) > $at - $same ) {
					continue;
				}
				$all['of'][ $id ] = array( $when, $total, $vis );
				$new              = true;
			}
			if ( ! $new ) {
				return null;
			}
			if ( count( $all['of'] ) > self::MAX ) {
				uasort( $all['of'], static function ( $a, $b ) { return strcmp( $b[0], $a[0] ); } );
				$all['of'] = array_slice( $all['of'], 0, self::MAX, true );
			}
			return $all;
		};
		if ( ! $docs || null === $next() ) {
			return;
		}
		// Read again under a lock: the watch works for a while, and somebody may have saved a change meanwhile.
		global $wpdb;
		$lock = self::SAID . '_' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix ), 0, 12 );
		$got  = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) );
		try {
			$all = $next();
			if ( null !== $all ) {
				update_option( self::SAID, $all, false );
			}
		} finally {
			if ( $got ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/** { since: when the billing system was first heard here (UTC, '' never), of: billing id => [ UTC time, total or null, state ] }. */
	private static function all( bool $fresh = false ): array {
		if ( $fresh && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::SAID, 'options' );
		}
		$v  = function_exists( 'get_option' ) ? get_option( self::SAID, array() ) : array();
		$of = array();
		foreach ( is_array( $v ) && is_array( $v['of'] ?? null ) ? $v['of'] : array() as $id => $w ) {
			if ( is_array( $w ) && is_string( $w[0] ?? null ) ) {
				$of[ (string) $id ] = array( $w[0], is_numeric( $w[1] ?? null ) ? (float) $w[1] : null, (int) ( $w[2] ?? 0 ) );
			}
		}
		return array( 'since' => is_array( $v ) && is_string( $v['since'] ?? null ) ? $v['since'] : '', 'of' => $of );
	}

	/* ================================================================== where they stand */

	private static function connected(): bool {
		return class_exists( 'ZEST_Billing_Doc' ) && ZEST_Billing_Doc::available();
	}

	/** When the row was made, in UTC (its created_at is the site's own time). */
	private static function made( array $row ): string {
		$at = (string) ( $row['created_at'] ?? '' );
		return '' !== $at && function_exists( 'get_gmt_from_date' ) ? (string) get_gmt_from_date( $at ) : $at;
	}

	/**
	 * Of rows of one billing estimate, the one that speaks for it: [ row id => the id of the newest, 0 for that one itself ]. One
	 * that was taken off the lists, or read in from paper, speaks only when there is no other.
	 */
	private static function older( array $rows ): array {
		$best = array();
		foreach ( $rows as $r ) {
			$b = (string) ( $r['billing_doc_id'] ?? '' );
			if ( '' !== $b && 'estimate' === (string) ( $r['doc_type'] ?? 'estimate' ) ) {
				$rank = array( in_array( (string) ( $r['status'] ?? '' ), array( 'void', 'imported' ), true ) ? 0 : 1, (int) $r['id'] );
				if ( ! isset( $best[ $b ] ) || $rank > $best[ $b ] ) {
					$best[ $b ] = $rank;
				}
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			$n                      = $best[ (string) ( $r['billing_doc_id'] ?? '' ) ][1] ?? 0;
			$out[ (int) $r['id'] ] = $n === (int) $r['id'] ? 0 : $n;
		}
		return $out;
	}

	/**
	 * The class comment says what a row is told. $rows: this app's rows, each with id, billing_doc_id, status, created_at, and
	 * where they are read sent_at, updated_at, accepted_at, doc_type.
	 *
	 * @return array[] [ row id => AS_NEW ]
	 */
	public static function look( array $rows ): array {
		$rows = array_values( array_filter( $rows, static function ( $r ) { return is_array( $r ) && (int) ( $r['id'] ?? 0 ) > 0; } ) );
		$ids  = array_values( array_unique( array_filter( array_map( static function ( $r ) { return (string) ( $r['billing_doc_id'] ?? '' ); }, $rows ), 'strlen' ) ) );
		$on   = self::connected();
		$word = self::all();
		$says = $ids && class_exists( 'ZEST_Book' ) ? ZEST_Book::says( $ids ) : null;
		$full = $on && null !== $says ? ZEST_Book::whole() : null;
		$full = null !== $full ? array( $full['from'], gmdate( 'Y-m-d H:i:s', (int) strtotime( $full['until'] . ' UTC' ) - self::SLACK_S ) ) : null;
		$over = array();
		if ( $ids && class_exists( 'ZEST_Follow_Clock' ) ) {
			$over = array_filter( ZEST_Follow_Clock::siblings( $ids ), static function ( $s ) { return ! empty( $s['closed'] ); } );
		}
		$older = self::older( $rows );
		$here  = class_exists( 'ZEST_Away' ) ? ZEST_Away::on_the_way() : array();   // on their way there, or a change of them is: ordinary ones, at this app's own price
		$out   = array();
		foreach ( $rows as $r ) {
			$id   = (int) $r['id'];
			$b    = (string) ( $r['billing_doc_id'] ?? '' );
			$made = self::made( $r );
			$one  = array( 'older' => $older[ $id ] ) + self::AS_NEW;
			if ( '' === $b ) {
				$one['apart'] = $on && ! isset( $here[ $id ] ) && '' !== $word['since'] && $made >= $word['since'] && 'estimate' === (string) ( $r['doc_type'] ?? 'estimate' )
					&& empty( $r['sent_at'] ) && in_array( (string) ( $r['status'] ?? '' ), array( 'created', 'stub', 'open', 'updated' ), true );
				$out[ $id ]   = $one;
				continue;
			}
			$there = $says[ $b ] ?? null;
			$heard = $word['of'][ $b ] ?? null;
			if ( $there ) {
				$one['st']  = (int) $there['st'];
				$one['day'] = (string) $there['date'];
			}
			list( $one['why'], $one['vis'] ) = isset( $over[ $b ] ) ? array( 'done', 0 ) : self::why( $r, $made, $there, $heard, $full );
			if ( 'done' === $one['why'] ) {
				$one['st'] = max( 5, $one['st'] );
			}
			if ( $on && $heard && null !== $heard[1] && $heard[0] >= $made && ! isset( $here[ $id ] ) ) {
				$one['total'] = $heard[1];
			}
			$out[ $id ] = $one;
		}
		return $out;
	}

	/** Why this one is not open: [ '' | done | gone, 0 | 1 deleted | 2 archived ]. $there: the ledger's word, $heard: the billing system's own, $full: [ from, until ] of a ledger that has caught up. */
	private static function why( array $row, string $made, ?array $there, ?array $heard, ?array $full ): array {
		$vis = $there ? (int) $there['vis'] : 0;
		$at  = $there ? (string) $there['at'] : '';
		if ( $heard && $heard[0] >= $at ) {
			$vis = $heard[2];
			$at  = $heard[0];
		}
		if ( 1 === $vis ) {
			return array( 'gone', 1 );
		}
		if ( $there && $there['st'] >= 5 ) {
			return array( 'done', 0 );
		}
		// Put away there, and not worked on here since.
		if ( 2 === $vis && max( $made, (string) ( $row['updated_at'] ?? '' ), (string) ( $row['sent_at'] ?? '' ) ) <= $at ) {
			return array( 'gone', 2 );
		}
		if ( ! $there && $full && 1 === preg_match( '/^[1-9]\d{0,17}$/', (string) $row['billing_doc_id'] ) && $made >= $full[0] && max( $made, $heard ? $heard[0] : '' ) < $full[1] ) {
			return array( 'gone', 1 );
		}
		return array( '', 0 );
	}

	/**
	 * The billing system's last word on this one row's estimate, said after the row was made: [ its total, when (UTC), 0 there |
	 * 1 deleted | 2 archived ]; null when it said nothing. The total is null where the row's own price stands: this app had just
	 * put it there, or it is on its way (ZEST_Away; no price from before counts then, and the state is null unless it is deleted).
	 * Archived there and worked on here since is there.
	 */
	public static function of_row( array $row ): ?array {
		$b = (string) ( $row['billing_doc_id'] ?? '' );
		if ( '' === $b || ! self::connected() ) {
			return null;
		}
		$w = self::one( $b );
		if ( class_exists( 'ZEST_Away' ) && isset( ZEST_Away::on_the_way()[ (int) ( $row['id'] ?? 0 ) ] ) ) {
			return array( null, '9999-12-31 00:00:00', $w && 1 === $w[2] ? 1 : null );
		}
		$made = self::made( $row );
		if ( null === $w || $w[0] < $made ) {
			return null;
		}
		return array( $w[1], $w[0], 2 === $w[2] && max( (string) ( $row['updated_at'] ?? '' ), (string) ( $row['sent_at'] ?? '' ) ) > $w[0] ? 0 : $w[2] );
	}

	/** What is written down of one estimate: [ UTC time, total or null, state ], or null. */
	private static function one( string $id ): ?array {
		$v = get_option( self::SAID, array() );
		$w = is_array( $v ) && is_array( $v['of'] ?? null ) ? ( $v['of'][ $id ] ?? null ) : null;
		return is_array( $w ) && is_string( $w[0] ?? null ) ? array( $w[0], is_numeric( $w[1] ?? null ) ? (float) $w[1] : null, (int) ( $w[2] ?? 0 ) ) : null;
	}

	/** Those of these rows that are open estimates, each once, whether the billing system has taken them or not. */
	public static function open_only( array $rows ): array {
		$at = self::look( $rows );
		return array_values( array_filter( $rows, static function ( $r ) use ( $at ) {
			$one = $at[ (int) ( $r['id'] ?? 0 ) ] ?? self::AS_NEW;
			return '' === $one['why'] && 0 === $one['older'];
		} ) );
	}

	/** How many estimates a list left out, each once: { done, gone }; only the reasons there are. $rows: those this app has as open. */
	public static function left_out( array $rows, array $at ): array {
		$n = array( 'done' => 0, 'gone' => 0 );
		foreach ( $rows as $r ) {
			$one = $at[ (int) $r['id'] ] ?? self::AS_NEW;
			if ( 0 === $one['older'] && '' !== $one['why'] ) {
				++$n[ $one['why'] ];
			}
		}
		return array_filter( $n );
	}

	/**
	 * One the billing system itself sent (this app has it as never sent) rests and ages by the same rhythm as the others, from the
	 * day on its document and what was recorded here since. It is never put on the follow-up list by a day this app only read.
	 *
	 * @param array[] $lines [ row id => { stage, due, on_list, line, back_on, ... } ] (ZEST_Follow_Lines)
	 * @param array[] $at    look()'s answer for these rows
	 */
	public static function rest_sent_there( array $lines, array $at ): array {
		$sent = array();
		foreach ( $lines as $id => $l ) {
			$one = $at[ (int) $id ] ?? null;
			if ( $one && is_array( $l ) && 'draft' === ( $l['stage'] ?? '' ) && '' === $one['why'] && $one['st'] >= 2 && $one['st'] <= 4 && '' !== $one['day'] ) {
				$sent[ (int) $id ] = array( 'day' => $one['day'], 'st' => $one['st'] );
			}
		}
		foreach ( $sent ? ZEST_Follow_Clock::as_sent( $sent ) : array() as $id => $s ) {
			if ( ! $s['on_list'] && '' !== $s['line'] ) {
				$lines[ $id ] = array_intersect_key( $s, array_flip( array( 'stage', 'due', 'on_list', 'line', 'back_on' ) ) ) + $lines[ $id ];
			}
		}
		return $lines;
	}
}
