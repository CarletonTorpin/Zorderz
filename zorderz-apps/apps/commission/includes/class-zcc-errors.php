<?php
/**
 * ZCC_Errors: "Errors and omissions": where a commission may have been counted wrong, and what the invoice says.
 *
 * One tab of the Commission settings. Each step opens under the one before it: a kind of problem, the people it touches,
 * their sales, what the app said beside what the invoice says, line by line, and the invoice itself. A box looks up any
 * invoice number the same way, problem or not.
 *
 * WHAT IT COMPARES. The app's own record of every calculation (ZCC_Audit: what each month's page said, and when), what was
 * locked (ZCC_Ledger), and the invoices: from the invoice copy (ZCC_Invoice_Copy) to find the problems, read live for the
 * one that is opened.
 *
 *   kind          what it is                                                     the sum
 *   ------------  -------------------------------------------------------------  ---------------------------------------
 *   twice         one person's sale, or the same part of it, in two months       too much: what was counted again
 *   discount      an invoice's discount added to the sale, not taken off it      too much: twice the discount, at their rate
 *                 (versions before 2.2.0 did that where the billing system
 *                 says a discount as an amount below zero)
 *   unpaid        counted, and nothing is paid on the invoice, or it is gone     too much: all of it
 *   missed        paid, and on nobody's page, or only a part of it is            too little: their rate, before costs
 *   wrong_person  on the page of, or locked for, somebody the invoice does not   to look at
 *                 name (and whose code nobody else had when it was made)
 *   wrong_month   locked in a month it was neither paid nor written in           to look at
 *   part          part-paid now, counted in a month, and not locked there; or    to look at
 *                 paid in full when it was locked, and not any more
 *   unsure        what the last page of a month was not sure about               to look at
 *
 * WHICH PAGES COUNT. A calculation is a month's page when it covers at least MIN_DAYS days of the month and was made on the
 * last of them or later: a look in the middle of a month pays nobody. One over several months is a page of each. Where a
 * month was opened from its first day to its last, only those pages are used for it. A month that is locked is what was
 * locked, and what was worked out for it since. A look at some of the invoices only (the sent ones, the paid ones) is no page.
 * The app does not know what was paid, only what its pages said, so every sum here is "up to". A sale with something in
 * question waits on the Review tab, and is not said here again. Where a business pays by other days than a month's (the 26th to
 * the 25th, twice a month), a sale on such a calculation is never "on nobody's page" (told()); whose months nobody has opened
 * is said (`unopened`), for what they are owed there cannot be.
 *
 * THE RULES
 *   - Administrators who may see costs and other people's commission, never while previewing as somebody else, never the shared
 *     device or Privacy View (ZCC_REST::can_see_pay()). Nothing of it is on anybody's own page, in the chat, or in a message.
 *   - It reads. It never calculates, never locks, and never changes a row, a plan, or an invoice: nobody's pay moves here.
 *     The one thing it writes is the marks (looked at, written off, settled by hand), each with a note, who, and when. A
 *     marked problem whose sum changes by more than NEAR afterwards is open again.
 *   - What rests on there being no payment, no invoice, or no page is only said while the invoice copy is whole and fresh.
 *   - A record that could not be read is said. It is never "nothing found".
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Errors {

	const MARKS    = 'zcc_errors_marks';   // key => [ state, note, uid, who, at, sum, sig ]; not autoloaded
	const OPEN     = 'zcc_errors_open';    // [ n, at ]: the number on the tab and the menu; not autoloaded
	const CACHE    = 'zcc_errors_scan';    // the last look, for KEEP_S seconds
	const CRON     = 'zcc_errors_daily';
	const KEEP_S   = 900;
	const MIN_DAYS = 20;
	const NEAR     = 1.0;
	const MAX      = 20000;                // so many marks are kept, the newest
	const STATES   = [ 'looked', 'written_off', 'settled' ];

	/** The kinds, in the order they are shown: title, what it is, and which way the money goes (over, under, look). */
	public static function kinds(): array {
		return [
			'twice'        => [ 'dir' => 'over', 'title' => __( 'Counted in two months', 'zorderz' ),
				'what' => __( 'The same sale is on one person\'s page in two months or more. The usual reason: a part-paid invoice counts in the month it was written until the rest is paid, and then in the month of that payment. A month that was locked in between keeps it; one that was not has it twice.', 'zorderz' ) ],
			'discount'     => [ 'dir' => 'over', 'title' => __( 'Discount added instead of taken off', 'zorderz' ),
				'what' => __( 'The customer got money off the whole invoice. Some billing systems say that as an amount below zero, and versions before 2.2.0 added it to the sale. Since 2.2.0 it comes off.', 'zorderz' ) ],
			'unpaid'       => [ 'dir' => 'over', 'title' => __( 'Counted, but never paid', 'zorderz' ),
				'what' => __( 'The app counted or locked a commission, and nothing is paid on the invoice, or the invoice is gone.', 'zorderz' ) ],
			'missed'       => [ 'dir' => 'under', 'title' => __( 'Paid, but on nobody\'s page', 'zorderz' ),
				'what' => __( 'The customer paid, and no salesperson\'s page has the sale: it was paid after the month was last opened, or only a part of it was counted. Only months since the app began to keep its pages can be checked. The sums are the person\'s rate on the whole invoice, before costs.', 'zorderz' ) ],
			'wrong_person' => [ 'dir' => 'look', 'title' => __( 'Counted for the wrong person', 'zorderz' ),
				'what' => __( 'The sale is on one person\'s page, or a month is locked with it for them, and the invoice names somebody else.', 'zorderz' ) ],
			'wrong_month'  => [ 'dir' => 'look', 'title' => __( 'Locked in another month', 'zorderz' ),
				'what' => __( 'The sale is locked in a month it was neither written nor paid in.', 'zorderz' ) ],
			'part'         => [ 'dir' => 'look', 'title' => __( 'Counted, and only a part is paid', 'zorderz' ),
				'what' => __( 'Some of it is paid and some is still owed, or it was paid in full when it was locked and is not any more. When the rest is paid, the sale moves to that month, and counts a second time unless the first month was locked with it. Locking the first month keeps that from happening.', 'zorderz' ) ],
			'unsure'       => [ 'dir' => 'look', 'title' => __( 'What the app was not sure about', 'zorderz' ),
				'what' => __( 'Remarks of the last page of each month, unless the month was locked after it. A sale that waits for a decision is on the Review tab.', 'zorderz' ) ],
		];
	}

	/** What a problem can be marked as. */
	public static function states(): array {
		return [
			'looked'      => __( 'Looked at, nothing wrong', 'zorderz' ),
			'written_off' => __( 'Written off', 'zorderz' ),
			'settled'     => __( 'Settled by hand', 'zorderz' ),
		];
	}

	/* ─────────────────────────── the page ─────────────────────────── */

	public static function init(): void {
		add_action( self::CRON, [ __CLASS__, 'daily' ] );
		add_action( 'admin_init', static function () {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
			}
		} );
	}

	public static function on_deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
		delete_transient( self::CACHE );
	}

	/** Once a day: the number on the tab. It sends nothing to anybody. */
	public static function daily(): void {
		try {
			self::scan( true );
		} catch ( \Throwable $e ) {
			error_log( 'ZCC errors and omissions: the daily look failed (' . get_class( $e ) . ')' );
		}
	}

	/** How many problems about money are open, as the last look had it. */
	public static function open_count(): int {
		$c = get_option( self::OPEN, [] );
		return is_array( $c ) ? max( 0, (int) ( $c['n'] ?? 0 ) ) : 0;
	}

	public static function render(): void {
		?>
		<h2><?php esc_html_e( 'Errors and omissions', 'zorderz' ); ?></h2>
		<p class="description zcc-card"><?php esc_html_e( 'Where a commission may have been counted wrong, and what the invoice says. Open a line to see what is behind it. Only administrators see this, and nothing here changes anybody\'s pay.', 'zorderz' ); ?></p>
		<div id="zcc-errors"><p class="zcc-err-wait" role="status"><?php esc_html_e( 'Comparing the app\'s pages with the invoices…', 'zorderz' ); ?></p></div>
		<noscript><p><?php esc_html_e( 'This page needs JavaScript.', 'zorderz' ); ?></p></noscript>
		<?php
	}

	/** What assets/js/errors.js is given: the addresses, the marks, and its sentences. */
	public static function script_data(): array {
		return [
			'url'    => esc_url_raw( rest_url( ZCC_REST_NS . '/commission/errors' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'copy'   => esc_url_raw( add_query_arg( [ 'page' => 'zcc-settings', 'tab' => 'copy' ], admin_url( 'options-general.php' ) ) ),
			'states' => self::states(),
			'words'  => [
				'wait'      => __( 'Comparing the app\'s pages with the invoices…', 'zorderz' ),
				'reading'   => __( 'Reading the invoice…', 'zorderz' ),
				'searching' => __( 'Looking through every page the app has kept…', 'zorderz' ),
				'failed'    => __( 'That did not work. Try again.', 'zorderz' ),
				'again'     => __( 'Try again', 'zorderz' ),
				'check'     => __( 'Check again', 'zorderz' ),
				'checking'  => __( 'Checking…', 'zorderz' ),
				/* translators: 1: a time, 2: a number of pages, 3: a date */
				'checked'   => __( 'Checked %1$s. Month pages the app has kept: %2$s, since %3$s.', 'zorderz' ),
				/* translators: %s: a time */
				'nopages'   => __( 'Checked %s. The app has kept no page of a whole month yet, so there is nothing to compare.', 'zorderz' ),
				/* translators: %s: a time */
				'asof'      => __( 'The invoices are as of %s.', 'zorderz' ),
				'cannot'    => __( 'What was never paid, what is on nobody\'s page, and what is part-paid cannot be said right now.', 'zorderz' ),
				'cannotoff' => __( 'What was never paid, what is on nobody\'s page, what is part-paid, and what was counted for the wrong person or locked in another month cannot be said right now.', 'zorderz' ),
				'copytab'   => __( 'Open the Invoice copy tab', 'zorderz' ),
				'number'    => __( 'Look up any invoice', 'zorderz' ),
				'look'      => __( 'Look it up', 'zorderz' ),
				'close'     => __( 'Close', 'zorderz' ),
				/* translators: 1: an invoice number, 2: the kinds of problems it is listed under */
				'listed'    => __( '#%1$s is listed below: %2$s.', 'zorderz' ),
				/* translators: %s: an invoice number */
				'unlisted'  => __( '#%s is on no list below.', 'zorderz' ),
				/* translators: %s: a number of sales */
				'open'      => __( '%s open', 'zorderz' ),
				/* translators: %s: a number of sales */
				'done'      => __( '%s dealt with', 'zorderz' ),
				'none'      => __( 'Nothing found.', 'zorderz' ),
				'unsaid'    => __( 'Cannot be said right now', 'zorderz' ),
				'notall'    => __( 'Not all of it could be looked at', 'zorderz' ),
				'alldone'   => __( 'All of these are dealt with. Tick "Show what has been dealt with" to see them.', 'zorderz' ),
				/* translators: %s: a number of sales */
				'showdone'  => __( 'Show what has been dealt with (%s)', 'zorderz' ),
				'tolook'    => __( 'to look at', 'zorderz' ),
				/* translators: %s: an amount */
				'over'      => __( 'up to %s too much', 'zorderz' ),
				/* translators: %s: an amount */
				'under'     => __( 'up to %s too little', 'zorderz' ),
				/* translators: 1: an amount, 2: an amount */
				'said'      => __( 'Said %1$s, should be %2$s', 'zorderz' ),
				'nonumber'  => __( 'No number', 'zorderz' ),
				'beside'    => __( 'What the app says beside what the invoice says', 'zorderz' ),
				'app'       => __( 'The app said', 'zorderz' ),
				'now'       => __( 'The invoice says now', 'zorderz' ),
				'then'      => __( 'The invoice says', 'zorderz' ),
				'differs'   => __( 'differs', 'zorderz' ),
				'history'   => __( 'What the app said, and when', 'zorderz' ),
				'when'      => __( 'When', 'zorderz' ),
				'page'      => __( 'Page', 'zorderz' ),
				'it'        => __( 'It said', 'zorderz' ),
				'state'     => __( 'The invoice then', 'zorderz' ),
				'nopage'    => __( 'No month\'s page has this invoice.', 'zorderz' ),
				'lines'     => __( 'Line by line', 'zorderz' ),
				'line'      => __( 'On the invoice', 'zorderz' ),
				'qty'       => __( 'Qty', 'zorderz' ),
				'price'     => __( 'Price', 'zorderz' ),
				'did'       => __( 'What the app did', 'zorderz' ),
				'cost'      => __( 'Cost taken off', 'zorderz' ),
				'gone'      => __( 'Not on the invoice now:', 'zorderz' ),
				'paper'     => __( 'The invoice itself', 'zorderz' ),
				'dealt'     => __( 'When you have dealt with it', 'zorderz' ),
				/* translators: 1: a number of sales, 2: a person */
				'all'       => __( 'All %1$s for %2$s at once', 'zorderz' ),
				'markas'    => __( 'Mark as', 'zorderz' ),
				'note'      => __( 'Note', 'zorderz' ),
				'save'      => __( 'Save', 'zorderz' ),
				'saving'    => __( 'Saving…', 'zorderz' ),
				'reopen'    => __( 'Open it again', 'zorderz' ),
				/* translators: 1: what it was marked as, 2: a date */
				'moved'     => __( 'It was marked "%1$s" on %2$s, and the sum has changed since, so it is open again.', 'zorderz' ),
				/* translators: 1: what it was marked as, 2: a person, 3: a date */
				'marked'    => __( '%1$s: %2$s, %3$s.', 'zorderz' ),
			],
		];
	}

	/* ─────────────────────────── the marks ─────────────────────────── */

	public static function marks(): array {
		$m = get_option( self::MARKS, [] );
		return is_array( $m ) ? $m : [];
	}

	/** Mark these problems ('' opens them again); only ones that are on the list now. True when it was saved. */
	public static function mark( array $keys, string $state, string $note, int $by ): bool {
		if ( ( '' !== $state && ! in_array( $state, self::STATES, true ) ) || $by <= 0 ) {
			return false;
		}
		$sums = array_column( self::scan()['items'], 'diff', 'key' );
		$sigs = array_column( self::scan()['items'], 'sig', 'key' );
		$keys = array_values( array_filter( $keys, static function ( $k ) use ( $sums ) { return isset( $sums[ $k ] ); } ) );
		if ( ! $keys || count( $keys ) > self::MAX ) {
			return false;
		}
		wp_cache_delete( self::MARKS, 'options' );   // what somebody else marked meanwhile stays
		$all = self::marks();
		foreach ( $keys as $k ) {
			unset( $all[ $k ] );   // the newest stands last
			if ( '' !== $state ) {
				$all[ $k ] = [ 'state' => $state, 'note' => mb_substr( trim( $note ), 0, 300 ), 'uid' => $by, 'who' => self::person( $by ), 'at' => time(), 'sum' => (float) $sums[ $k ] ] + ( '' !== (string) ( $sigs[ $k ] ?? '' ) ? [ 'sig' => (string) $sigs[ $k ] ] : [] );
			}
		}
		$all = array_slice( $all, -self::MAX, null, true );
		update_option( self::MARKS, $all, false );
		wp_cache_delete( self::MARKS, 'options' );
		$now = self::marks();
		foreach ( $keys as $k ) {
			if ( ( '' === $state ) === isset( $now[ $k ] ) ) {
				return false;
			}
		}
		self::keep_count( self::with_marks( self::scan()['items'] ) );
		return true;
	}

	/** The open problems of one kind and one person, to be marked at once. @return string[] */
	public static function open_keys( string $kind, string $uid ): array {
		$out = [];
		foreach ( self::with_marks( self::scan()['items'] ) as $it ) {
			if ( $it['open'] && $it['k'] === $kind && (string) $it['uid'] === $uid ) {
				$out[] = $it['key'];
			}
		}
		return $out;
	}

	/** Each problem with its mark; open unless it was marked at (nearly) this sum, and, where there is none, for this very reason. */
	public static function with_marks( array $items ): array {
		$all    = self::marks();
		$states = self::states();
		foreach ( $items as $n => $it ) {
			$m    = $all[ $it['key'] ] ?? null;
			$mark = null;
			$open = true;
			if ( is_array( $m ) && isset( $states[ $m['state'] ?? '' ] ) ) {
				$open = abs( (float) ( $m['sum'] ?? 0 ) - (float) $it['diff'] ) > self::NEAR || (string) ( $m['sig'] ?? '' ) !== (string) ( $it['sig'] ?? '' );
				$mark = [ 'label' => $states[ $m['state'] ], 'note' => (string) ( $m['note'] ?? '' ), 'who' => (string) ( $m['who'] ?? '' ), 'at' => self::day_of( (int) ( $m['at'] ?? 0 ) ), 'moved' => $open ];
			}
			$items[ $n ]['mark'] = $mark;
			$items[ $n ]['open'] = $open;
		}
		return $items;
	}

	private static function keep_count( array $items ): void {
		$n = count( array_filter( $items, static function ( $i ) { return $i['open'] && 'look' !== $i['dir']; } ) );
		update_option( self::OPEN, [ 'n' => $n, 'at' => time() ], false );
	}

	/** What the page is sent: the kinds with their sums, and the problems without what only the detail needs. */
	public static function for_page( array $scan ): array {
		$items = self::with_marks( $scan['items'] );
		$kinds = [];
		$needs = [ 'wrong_person' => 'read', 'wrong_month' => 'read', 'unpaid' => 'ok', 'missed' => 'ok', 'part' => 'ok' ];   // what cannot be said without the invoices
		foreach ( self::kinds() as $k => $def ) {
			$row = [ 'k' => $k, 'title' => $def['title'], 'what' => $def['what'], 'dir' => $def['dir'], 'open' => 0, 'done' => 0, 'sum' => 0.0, 'said' => ! isset( $needs[ $k ] ) || ! empty( $scan['copy'][ $needs[ $k ] ] ), 'note' => 'missed' === $k ? (string) ( $scan['unopened'] ?? '' ) : '' ];
			foreach ( $items as $i ) {
				if ( $i['k'] === $k ) {
					$row[ $i['open'] ? 'open' : 'done' ]++;
					$row['sum'] += $i['open'] ? $i['diff'] : 0;
				}
			}
			$row['sum'] = round( $row['sum'], 2 );
			$kinds[]    = $row;
		}
		$items = array_map( static function ( $i ) { return array_diff_key( $i, [ 'seen' => 1, 'locks' => 1, 'sort' => 1, 'sig' => 1 ] ); }, $items );
		return [ 'kinds' => $kinds, 'items' => $items ] + array_diff_key( $scan, [ 'v' => 1, 'unopened' => 1 ] );
	}

	/* ─────────────────────────── the look ─────────────────────────── */

	/** @var array|null this request's look */
	private static $mine = null;

	/** Forget what was read (tests). */
	public static function flush(): void {
		self::$mine = null;
		delete_transient( self::CACHE );
	}

	/** The whole comparison, kept for a quarter of an hour. Throws when a record could not be read. */
	public static function scan( bool $fresh = false ): array {
		if ( ! $fresh ) {
			if ( null !== self::$mine ) {
				return self::$mine;
			}
			$c = get_transient( self::CACHE );
			if ( is_array( $c ) && isset( $c['items'] ) && ( $c['v'] ?? '' ) === ZCC_VERSION ) {
				self::$mine = $c;
				return $c;
			}
		}
		$copy  = self::copy_state();
		$pages = self::pages();
		$since = $pages ? min( array_column( $pages, 'month' ) ) . '-01' : self::today();
		list( $items, $unopened ) = self::problems( $pages, $since, $copy['read'], $copy['ok'], substr( self::today(), 0, 7 ) );
		$out   = [
			'v'     => ZCC_VERSION,
			'items' => $items,
			'pages' => count( $pages ),
			'since' => $pages ? self::day_words( $since ) : '',
			'at'    => self::when_of( time() ),
			'copy'  => $copy,
			'unopened' => $unopened,
		];
		set_transient( self::CACHE, $out, self::KEEP_S );
		self::keep_count( self::with_marks( $out['items'] ) );
		self::$mine = $out;
		return $out;
	}

	/**
	 * The records read and compared: [ the problems, one sentence about whose months nobody has opened ('' for none) ].
	 *
	 * @param bool $read  can the copy be read at all? $whole: is it whole and fresh?
	 */
	public static function problems( array $pages, string $since, bool $read, bool $whole, string $now ): array {
		$locks = self::locks();
		$ids   = array_column( $locks, 'id', 'id' );
		foreach ( $pages as $p ) {
			$ids += array_combine( array_keys( $p['inv'] ), array_keys( $p['inv'] ) );
		}
		$waits = [];   // on the Review tab
		foreach ( class_exists( 'ZCC_Review' ) ? ZCC_Review::open() : [] as $r ) {
			$waits[ (int) ( $r['invoice_id'] ?? 0 ) ] = true;
		}
		$docs     = $read ? self::docs( $ids, $since ) : [];
		$people   = self::people();
		$unopened = [];
		$items    = self::compare( $people, $pages, $locks, $docs, $whole, $now, $waits, $unopened );
		$ask      = $unopened;
		foreach ( $items as $i ) {
			if ( 'missed' === $i['k'] && $i['uid'] ) {
				$ask[] = [ 'uid' => $i['uid'], 'id' => $i['id'], 'day' => $docs[ $i['id'] ]['counts_on'] ];
			}
		}
		$told  = self::told( $ask );
		$items = array_values( array_filter( $items, static function ( $i ) use ( $told ) { return 'missed' !== $i['k'] || ! isset( $told[ $i['uid'] . '|' . $i['id'] ] ); } ) );
		$of    = [];
		foreach ( $unopened as $u ) {
			if ( ! isset( $told[ $u['uid'] . '|' . $u['id'] ] ) ) {
				$of[ $u['uid'] ][ substr( $u['day'], 0, 7 ) ] = true;
			}
		}
		$words = [];
		foreach ( $of as $uid => $months ) {
			ksort( $months );
			$months  = array_keys( $months );
			$words[] = (string) ( $people[ $uid ]['name'] ?? self::person( $uid ) ) . ' (' . ( count( $months ) > 3
				/* translators: 1: the first of several months, 2: the last of them */
				? sprintf( __( '%1$s to %2$s', 'zorderz' ), self::months_words( [ $months[0] ] ), self::months_words( [ $months[ count( $months ) - 1 ] ] ) ) : self::months_words( $months ) ) . ')';
		}
		/* translators: %s: people, each with the months */
		return [ $items, $words ? sprintf( __( 'Not looked at, because nobody has opened their months yet: %s. Open those months under Commission first, or lock them.', 'zorderz' ), implode( ', ', $words ) ) : '' ];
	}

	/**
	 * Of these sales ([ uid, id, day: when it counts ]), the ones that a calculation over other days than a month's has, made when
	 * its days were over: "uid|id" => true. A business can pay from the 26th to the 25th, or twice a month.
	 */
	private static function told( array $ask ): array {
		$by = [];
		foreach ( $ask as $a ) {
			$by[ (int) $a['uid'] ][ (int) $a['id'] ] = (string) $a['day'];
		}
		if ( ! $by ) {
			return [];
		}
		$t    = ZCC_Audit::table_name();
		$last = [];   // the newest of the same days
		foreach ( self::rows( "SELECT id, target_user_id, date_range_start, date_range_end, show_only, UNIX_TIMESTAMP( computed_at ) AS at FROM {$t} WHERE target_user_id IN (" . implode( ',', array_keys( $by ) ) . ') ORDER BY id ASC' ) as $r ) {
			$uid   = (int) $r['target_user_id'];
			$start = substr( (string) $r['date_range_start'], 0, 10 );
			$end   = substr( (string) $r['date_range_end'], 0, 10 );
			if ( '' === (string) $r['show_only'] && self::day_at( (int) $r['at'] ) >= $end && array_filter( $by[ $uid ], static function ( $day ) use ( $start, $end ) { return $day >= $start && $day <= $end; } ) ) {
				$last[ $uid . '|' . $start . '|' . $end ] = (int) $r['id'];
			}
		}
		$out = [];
		foreach ( array_chunk( $last, 10 ) as $ids ) {
			foreach ( self::rows( "SELECT target_user_id, detail_json FROM {$t} WHERE id IN (" . implode( ',', $ids ) . ')' ) as $r ) {
				$uid = (int) $r['target_user_id'];
				preg_match_all( '/"invoice_id":"?(\d+)/', (string) $r['detail_json'], $m );
				foreach ( array_intersect_key( $by[ $uid ], array_flip( array_map( 'intval', $m[1] ) ) ) as $id => $day ) {
					$out[ $uid . '|' . $id ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * The problems. Pure: everything it needs is handed to it.
	 *
	 * @param array  $people uid => [ name, code, rate (null: no plain percentage), job (so much a job), earns (false: a plan without commission) ]
	 * @param array  $pages  every month's page (see pages()), in any order
	 * @param array  $locks  rows of [ uid, month, id, num, cust, comm, from, to, at, by ]
	 * @param array  $docs   invoice id => doc_facts(); only what the copy holds
	 * @param bool   $whole  the copy is whole and fresh: what it does not hold is not in the billing system
	 * @param string $now    this month, "YYYY-MM"
	 * @param array  $waits  invoice id => true: on the Review tab
	 * @param array  $unopened out: sales of somebody whose page for that day, or a later one, nobody ever opened: rows of [ uid, id, day ]
	 */
	public static function compare( array $people, array $pages, array $locks, array $docs, bool $whole, string $now, array $waits = [], ?array &$unopened = null ): array {
		$unopened = [];
		$out   = [];
		$pages = self::month_pages( $pages );
		$name  = static function ( int $uid ) use ( $people ): string {
			return (string) ( $people[ $uid ]['name'] ?? ( $uid ? self::person( $uid ) : __( 'Nobody', 'zorderz' ) ) );
		};
		// Is it this person's sale by what the invoice says? null: that cannot be said (it names nobody, or beside them a code that nobody has any more).
		$theirs = static function ( int $uid, int $id ) use ( $docs ): ?bool {
			$d = $docs[ $id ] ?? null;
			return $d && $d['named'] ? ( in_array( $uid, $d['named'], true ) ? true : ( $d['open'] ? null : false ) ) : null;
		};
		$add = static function ( array $i ) use ( &$out, $name, $docs ): void {
			$i        += [ 'num' => '', 'cust' => '', 'when' => '', 'said' => null, 'right' => null, 'diff' => 0.0, 'why' => '', 'seen' => [], 'locks' => [], 'sort' => '', 'sub' => '', 'sig' => '' ];
			$i['name'] = $name( $i['uid'] );
			$i['dir']  = self::kinds()[ $i['k'] ]['dir'];
			$i['cust'] = '' !== $i['cust'] ? $i['cust'] : (string) ( $docs[ $i['id'] ]['cust'] ?? '' );
			$i['diff'] = round( (float) $i['diff'], 2 );
			$i['key']  = $i['k'] . '|' . $i['uid'] . '|' . $i['id'] . ( '' !== $i['sub'] ? '|' . $i['sub'] : '' );
			unset( $i['sub'] );
			$out[ $i['key'] ] = $i;
		};

		$lock_of   = [];   // uid => id => rows
		$locked_at = [];   // uid => month => when the last of its rows was locked
		foreach ( $locks as $l ) {
			$lock_of[ $l['uid'] ][ $l['id'] ][]    = $l;
			$locked_at[ $l['uid'] ][ $l['month'] ] = max( $locked_at[ $l['uid'] ][ $l['month'] ] ?? 0, $l['at'] );
		}
		$seen  = [];       // uid => id => every sight of it, the oldest first
		$last  = [];       // uid => month => its last page
		$named = [];       // uid => month => numbers a page said something about
		foreach ( $pages as $n => $p ) {
			$last[ $p['uid'] ][ $p['month'] ] = $n;
			foreach ( $p['inv'] as $id => $x ) {
				$seen[ $p['uid'] ][ $id ][] = $x + [ 'page' => $n, 'aid' => $p['aid'], 'at' => $p['at'], 'by' => $p['by'], 'month' => $p['month'], 'start' => $p['start'], 'end' => $p['end'] ];
			}
			foreach ( $p['flags'] as $f ) {
				$named[ $p['uid'] ][ $f['num'] ] = true;
			}
		}
		$stands = [];      // uid => id => the parts of it that are locked, or on a month's page as that is now
		foreach ( $lock_of as $uid => $of ) {
			foreach ( $of as $id => $rows ) {
				foreach ( $rows as $l ) {
					$stands[ $uid ][ $id ][] = [ $l['from'], $l['to'] ];
				}
			}
		}
		foreach ( $last as $uid => $of ) {
			foreach ( $of as $n ) {
				foreach ( $pages[ $n ]['inv'] as $id => $x ) {
					$stands[ $uid ][ $id ][] = [ $x['from'], $x['to'] ];
				}
			}
		}
		// Was it on a month's page, and gone when that was opened again?
		$gone = static function ( int $uid, array $months ) use ( $pages, $last ): string {
			$w = [];
			foreach ( $months as $m => $c ) {
				$n = $last[ $uid ][ $m ] ?? null;
				if ( ! $c['lock'] && null !== $n && $n > $c['sight']['page'] && ! self::has( $pages[ $n ]['inv'], $c['sight']['num'] ) ) {
					/* translators: 1: a month, 2: a date */
					$w[] = sprintf( __( 'It was gone from %1$s when that was opened again on %2$s.', 'zorderz' ), self::months_words( [ $m ] ), self::day_of( $pages[ $n ]['at'] ) );
				}
			}
			return implode( ' ', $w );
		};

		// What each person was told of each sale, month by month: what was locked, else the last page that gave it money.
		$counted = [];
		foreach ( $lock_of as $uid => $of ) {
			foreach ( $of as $id => $rows ) {
				foreach ( $rows as $l ) {
					if ( abs( $l['comm'] ) > 0.005 ) {
						$c = $counted[ $uid ][ $id ][ $l['month'] ] ?? [ 'comm' => 0.0, 'from' => $l['from'], 'to' => $l['to'], 'lock' => $l, 'sight' => null ];
						$counted[ $uid ][ $id ][ $l['month'] ] = [ 'comm' => $c['comm'] + $l['comm'], 'from' => min( $c['from'], $l['from'] ), 'to' => max( $c['to'], $l['to'] ) ] + $c;
					}
				}
			}
		}
		foreach ( $seen as $uid => $of ) {
			foreach ( $of as $id => $sights ) {
				foreach ( $sights as $s ) {
					$m = $s['month'];
					if ( abs( $s['comm'] ) <= 0.005 || ! empty( $counted[ $uid ][ $id ][ $m ]['lock'] ) || $s['at'] <= ( $locked_at[ $uid ][ $m ] ?? 0 ) ) {
						continue;   // that month was locked with it, or, later than this page, without it
					}
					$counted[ $uid ][ $id ][ $m ] = [ 'comm' => $s['comm'], 'from' => $s['from'], 'to' => $s['to'], 'lock' => null, 'sight' => $s ];
				}
			}
		}

		foreach ( $counted as $uid => $of ) {
			foreach ( $of as $id => $months ) {
				ksort( $months );
				$doc  = $docs[ $id ] ?? null;
				$all  = $seen[ $uid ][ $id ] ?? [];
				$rows = $lock_of[ $uid ][ $id ] ?? [];
				$end  = $all ? $all[ count( $all ) - 1 ] : $rows[0];
				$said = array_sum( array_column( $months, 'comm' ) );
				$base = [ 'uid' => $uid, 'id' => $id, 'num' => $end['num'], 'cust' => $end['cust'], 'seen' => $all, 'locks' => $rows, 'sort' => (string) array_key_last( $months ) ];
				if ( false === $theirs( $uid, $id ) ) {   // somebody else's sale on their page; of one that is locked, below
					foreach ( $months as $m => $c ) {
						if ( ! $c['lock'] && $c['sight']['page'] === ( $last[ $uid ][ $m ] ?? null ) ) {
							$add( [ 'k' => 'wrong_person', 'sub' => $m, 'said' => $c['comm'], 'when' => self::months_words( [ $m ] ), 'sig' => implode( ',', $doc['named'] ),
								/* translators: 1: a person, 2: a month, 3: a date, 4: one or more people */
								'why' => sprintf( __( 'It is on %1$s\'s page of %2$s (opened %3$s). The invoice is the sale of %4$s.', 'zorderz' ), $name( $uid ), self::months_words( [ $m ] ), self::day_of( $c['sight']['at'] ), self::list_words( array_map( $name, $doc['named'] ) ) ), 'sort' => $m ] + $base );
						}
					}
					continue;
				}

				// ── counted, but never paid ──
				$why = $whole ? self::why_unpaid( $doc ) : '';
				if ( '' !== $why ) {
					$add( [ 'k' => 'unpaid', 'said' => $said, 'right' => 0.0, 'diff' => $said, 'when' => self::months_words( array_keys( $months ) ), 'why' => trim( $why . ' ' . $gone( $uid, $months ) ) ] + $base );
					continue;
				}

				// ── counted in two months ──
				$paid_m = $doc ? $doc['month'] : '';
				$keep   = isset( $months[ $paid_m ] ) ? $paid_m : (string) array_key_first( $months );
				$had    = [ [ $months[ $keep ]['from'], $months[ $keep ]['to'] ] ];
				$again  = [];
				foreach ( array_diff_key( $months, [ $keep => 1 ] ) as $m => $c ) {
					$wide  = $c['to'] - $c['from'];
					$twice = self::overlap( $had, $c['from'], $c['to'] );
					$sum   = $wide > 0 ? $c['comm'] * $twice / $wide : 0.0;
					if ( abs( $sum ) > 0.005 ) {
						$again[ $m ] = $c + [ 'over' => $sum ];
					}
					$had[] = [ $c['from'], $c['to'] ];
				}
				if ( $again ) {
					$over = array_sum( array_column( $again, 'over' ) );
					$add( [ 'k' => 'twice', 'said' => $said, 'right' => $said - $over, 'diff' => $over, 'when' => self::months_words( array_merge( [ $keep ], array_keys( $again ) ) ),
						'why' => self::why_twice( $again, $keep, $paid_m, $pages, $last[ $uid ] ?? [], $doc ) ] + $base );
				}

				// ── the discount added ── (the last page that had it so, and was not locked yet; opening the month again puts the page right, and nobody's pay)
				$d     = null;
				$right = null;
				$added = 0.0;
				$loose = false;
				foreach ( $all as $s ) {
					if ( ! $s['locked'] && isset( $months[ $s['month'] ] ) ) {
						$loose = true;
						if ( self::added( $s, 0.0 ) > 0 ) {
							$d     = $s;
							$added = self::added( $s, 0.0 );
							$right = null;
						} elseif ( $d && $d['month'] === $s['month'] ) {
							$right = $s;
						}
					}
				}
				if ( ! $loose && $all && $doc ) {
					$d     = $end;   // only ever seen locked
					$added = self::added( $d, $doc['disc'] );
				}
				$lock = $d ? ( $months[ $d['month'] ]['lock'] ?? null ) : null;
				if ( $added > 0 && $d['net'] > 0.005 && empty( $people[ $uid ]['job'] ) && isset( $months[ $d['month'] ] ) && ! ( $lock && $right && $lock['at'] >= $right['at'] ) ) {
					$is   = $lock ? $months[ $d['month'] ]['comm'] : $d['comm'];
					$flat = isset( $people[ $uid ]['rate'] );   // only a plain percentage falls with the sum it is taken of
					$over = $flat ? round( 2 * $added * $is / $d['net'], 2 ) : 0.0;
					if ( $over > 0.005 || ! $flat ) {
						/* translators: 1: an amount, 2: an amount, 3: an amount */
						$why = sprintf( __( 'The customer got %1$s off. The app counted %2$s for this sale and should have counted %3$s.', 'zorderz' ), self::cash( $added ), self::cash( $d['gross'] + $added ), self::cash( $d['gross'] - $added ) );
						$why .= $flat ? '' : ' ' . __( 'They are not paid by a plain percentage, so what that did to their commission is only seen by opening the month again.', 'zorderz' );
						/* translators: 1: a month, 2: a date */
						$why .= $right ? ' ' . sprintf( __( '%1$s was opened again on %2$s and has it right since. That changes the page, not what was paid by the one before.', 'zorderz' ), self::months_words( [ $d['month'] ] ), self::day_of( $right['at'] ) ) : '';
						$add( [ 'k' => 'discount', 'said' => $is, 'right' => $flat ? $is - $over : null, 'diff' => $over, 'when' => self::months_words( [ $d['month'] ] ), 'sort' => $d['month'], 'why' => $why ] + $base );
					}
				}

				// ── part-paid, in a month that is not locked ──
				$open = array_keys( array_filter( $months, static function ( $c ) { return ! $c['lock']; } ) );
				if ( $whole && $doc && $doc['paid'] > 0.005 && $doc['owed'] > 0.005 && $open ) {
					$add( [ 'k' => 'part', 'said' => $said, 'when' => self::months_words( $open ), 'sig' => implode( ',', $open ) . '|' . round( $doc['paid'], 2 ),
						/* translators: 1: an amount, 2: an amount, 3: a month, or several */
						'why' => sprintf( __( '%1$s is paid and %2$s is still owed. It counts in %3$s, and is not locked there.', 'zorderz' ), self::cash( $doc['paid'] ), self::cash( $doc['owed'] ), self::months_words( $open ) ) ] + $base );
				} elseif ( $whole && $doc && $doc['paid'] > 0.005 && $doc['owed'] > 0.005 && $all && '' !== $end['paid_on'] && max( array_column( $months, 'to' ) ) >= 0.995 ) {
					$add( [ 'k' => 'part', 'said' => $said, 'when' => self::months_words( array_keys( $months ) ), 'sig' => 'back|' . round( $doc['paid'], 2 ),
						/* translators: 1: a month, or several, 2: an amount, 3: an amount */
						'why' => sprintf( __( 'It was paid in full when %1$s was locked. Now %2$s is paid and %3$s is owed on it: was money given back?', 'zorderz' ), self::months_words( array_keys( $months ) ), self::cash( $doc['paid'] ), self::cash( $doc['owed'] ) ) ] + $base );
				}
			}
		}

		// ── the locks ──
		foreach ( $locks as $l ) {
			$doc = $docs[ $l['id'] ] ?? null;
			if ( abs( $l['comm'] ) <= 0.005 || ! $doc ) {
				continue;
			}
			$row = [ 'uid' => $l['uid'], 'id' => $l['id'], 'num' => $l['num'], 'cust' => $l['cust'], 'said' => $l['comm'], 'when' => self::months_words( [ $l['month'] ] ), 'seen' => $seen[ $l['uid'] ][ $l['id'] ] ?? [], 'locks' => $lock_of[ $l['uid'] ][ $l['id'] ], 'sort' => $l['month'] ];
			if ( false === $theirs( $l['uid'], $l['id'] ) ) {
				/* translators: 1: a person, 2: one or more people */
				$add( [ 'k' => 'wrong_person', 'sub' => $l['month'], 'sig' => implode( ',', $doc['named'] ), 'why' => sprintf( __( 'It is locked for %1$s. The invoice is the sale of %2$s.', 'zorderz' ), $name( $l['uid'] ), self::list_words( array_map( $name, $doc['named'] ) ) ) ] + $row );
			} elseif ( $l['from'] <= 0 && $l['to'] >= 1 && '' !== $doc['paid_on'] && ! in_array( $l['month'], [ substr( $doc['paid_on'], 0, 7 ), substr( $doc['issued'], 0, 7 ) ], true ) && ! isset( $out[ 'twice|' . $l['uid'] . '|' . $l['id'] ] ) ) {
				/* translators: 1: a date, 2: a month */
				$add( [ 'k' => 'wrong_month', 'sub' => $l['month'], 'sig' => $doc['paid_on'], 'why' => sprintf( __( 'It was paid on %1$s and is locked in %2$s.', 'zorderz' ), self::day_words( $doc['paid_on'] ), self::months_words( [ $l['month'] ] ) ) ] + $row );
			}
		}

		// ── paid, and on nobody's page ──
		$first  = '';
		$covers = [];   // each person's pages
		foreach ( $pages as $n => $p ) {
			$first                 = '' === $first || $p['month'] < $first ? $p['month'] : $first;
			$covers[ $p['uid'] ][] = $n;
		}
		foreach ( $whole && '' !== $first ? $docs : [] as $id => $doc ) {
			$m = $doc['month'];
			if ( 1 === $doc['vis'] || $doc['amount'] <= 0.005 || $doc['paid'] <= 0.005 || $doc['owed'] > 0.005 || '' === $m || $m < $first || $m >= $now ) {
				continue;   // a month that is not over has no page to be missing from
			}
			$row = [ 'k' => 'missed', 'id' => $id, 'num' => $doc['num'], 'said' => 0.0, 'sort' => $m, /* translators: %s: a date */ 'when' => sprintf( __( 'Paid %s', 'zorderz' ), self::day_words( $doc['paid_on'] ?: $doc['issued'] ) ) ];
			if ( ! $doc['people'] ) {
				if ( isset( $waits[ $id ] ) || array_filter( $counted, static function ( $of ) use ( $id ) { return isset( $of[ $id ] ); } ) ) {
					continue;   // the Review tab asks whose it is, or it was counted for somebody (who may have left since)
				}
				$u   = $doc['hint'];
				$est = $u ? self::estimate( $people[ $u ] ?? [], $doc ) : 0.0;
				$add( [ 'uid' => $u, 'right' => $est ?: null, 'diff' => $est, 'why' => trim( $doc['reason'] . ( $u ? ' ' . /* translators: %s: a person */ sprintf( __( 'Its words have the initials of %s.', 'zorderz' ), $name( $u ) ) : '' ) . ' ' . self::is_worth( $doc ) ) ] + $row );
				continue;
			}
			foreach ( $doc['people'] as $u ) {
				if ( isset( $named[ $u ][ $doc['num'] ] ) || empty( $people[ $u ]['earns'] ) ) {
					continue;   // said on a page of theirs
				}
				$part = isset( $stands[ $u ][ $id ] ) ? self::overlap( $stands[ $u ][ $id ], 0.0, 1.0 ) : 0.0;
				if ( $part >= 0.995 ) {
					continue;   // on a page of theirs, or locked, all of it
				}
				$pg    = null;
				$later = false;
				foreach ( $covers[ $u ] ?? [] as $n ) {
					$pg    = $pages[ $n ]['start'] <= $doc['counts_on'] && $pages[ $n ]['end'] >= $doc['counts_on'] ? $pages[ $n ] : $pg;
					$later = $later || $pages[ $n ]['start'] > $doc['counts_on'];
				}
				if ( ! $pg && ! $later ) {
					$unopened[] = [ 'uid' => $u, 'id' => $id, 'day' => $doc['counts_on'] ];   // nobody has opened a page of theirs for that day, or for a later one
					continue;
				}
				$est = 1 === count( $doc['people'] ) ? round( self::estimate( $people[ $u ], $doc ) * ( 1 - $part ), 2 ) : 0.0;
				$why = __( 'No page of theirs covers the day it was paid.', 'zorderz' );
				if ( $pg ) {
					$why = self::day_at( $pg['at'] ) <= $doc['paid_on']
						/* translators: 1: a month, 2: a date */
						? sprintf( __( 'It was paid on or after the day %1$s was last opened (%2$s).', 'zorderz' ), self::months_words( [ $m ] ), self::day_of( $pg['at'] ) )
						/* translators: 1: a month, 2: a date */
						: sprintf( __( 'It is their sale, and %1$s did not have it when it was last opened (%2$s). Open that month again to see whether it does now.', 'zorderz' ), self::months_words( [ $m ] ), self::day_of( $pg['at'] ) );
				}
				$had = $counted[ $u ][ $id ] ?? [];
				if ( $part > 0.005 ) {
					ksort( $had );
					/* translators: 1: a percentage, 2: a month, or several */
					$why = sprintf( __( 'Only %1$s of it was counted (%2$s), and the rest is paid since.', 'zorderz' ), round( 100 * $part ) . '%', self::months_words( array_keys( $had ) ) ) . ' ' . $why;
				} elseif ( $had ) {
					$why = trim( $gone( $u, $had ) . ' ' . $why );
				}
				$add( [ 'uid' => $u, 'right' => $est ?: null, 'diff' => $est, 'why' => $why . ' ' . self::is_worth( $doc ), 'seen' => $seen[ $u ][ $id ] ?? [], 'locks' => $lock_of[ $u ][ $id ] ?? [] ] + $row );
			}
		}

		// ── what the last page of a month was not sure about ──
		foreach ( $last as $uid => $of ) {
			foreach ( $of as $m => $n ) {
				$by = [];
				foreach ( $pages[ $n ]['at'] <= ( $locked_at[ $uid ][ $m ] ?? 0 ) ? [] : $pages[ $n ]['flags'] as $f ) {   // whoever locked the month had read them
					if ( '' !== $f['num'] && ! $f['held'] && $f['asks'] ) {
						$by[ $f['num'] ][] = trim( $f['what'] . ( '' !== $f['what'] && '' !== $f['why'] ? ': ' : '' ) . $f['why'] );
					}
				}
				foreach ( $by as $num => $whys ) {
					$id = 0;
					foreach ( $pages[ $n ]['inv'] as $i => $x ) {
						$id = (string) $x['num'] === (string) $num ? $i : $id;
					}
					$x = $pages[ $n ]['inv'][ $id ] ?? [];
					$add( [ 'k' => 'unsure', 'uid' => $uid, 'id' => $id, 'sub' => $m . '|' . $num, 'num' => (string) $num, 'cust' => (string) ( $x['cust'] ?? '' ), 'said' => $x['comm'] ?? null, 'when' => self::months_words( [ $m ] ),
						'why' => implode( ' ', array_unique( $whys ) ), 'sig' => substr( md5( implode( '|', array_unique( $whys ) ) ), 0, 12 ), 'seen' => $seen[ $uid ][ $id ] ?? [], 'locks' => $lock_of[ $uid ][ $id ] ?? [], 'sort' => $m ] );
				}
			}
		}

		$rank = array_flip( array_keys( self::kinds() ) );
		uasort( $out, static function ( $a, $b ) use ( $rank ) {
			return [ $rank[ $a['k'] ], $a['name'], -abs( $a['diff'] ), $b['sort'], $a['num'] ] <=> [ $rank[ $b['k'] ], $b['name'], -abs( $b['diff'] ), $a['sort'], $b['num'] ];
		} );
		return array_values( $out );
	}

	/**
	 * The discount that one sight of a sale has in it with the wrong sign, or 0. A locked one keeps no discount, but what was added
	 * is still in what the sale came to after costs: $off is what the invoice says was taken off.
	 */
	private static function added( array $s, float $off ): float {
		if ( ! $s['locked'] ) {
			return abs( $s['disc'] ) > 0.005 && $s['net_billed'] > $s['gross'] + 0.005 ? abs( $s['disc'] ) : 0.0;
		}
		return $off > 0.005 && abs( $s['net'] - ( $s['gross'] - $s['cogs'] ) - $off ) < 0.015 ? $off : 0.0;
	}

	/** How much of $from to $to is in one of these stretches already, each part once. */
	public static function overlap( array $had, float $from, float $to ): float {
		sort( $had );
		$sum = 0.0;
		$at  = $from;
		foreach ( $had as list( $a, $b ) ) {
			$a = max( $a, $at );
			$b = min( $b, $to );
			if ( $b > $a ) {
				$sum += $b - $a;
				$at   = $b;
			}
		}
		return $sum;
	}

	/** Which calculations are a month's pages, the oldest first: where a month was opened whole, only those that were. */
	public static function month_pages( array $pages ): array {
		$whole = static function ( array $p ): bool { return $p['start'] <= $p['month'] . '-01' && $p['end'] >= ZCC_Period::month_end( $p['month'] ); };
		$full  = [];
		foreach ( $pages as $p ) {
			if ( $whole( $p ) ) {
				$full[ $p['uid'] . '|' . $p['month'] ] = true;
			}
		}
		$keep = array_values( array_filter( $pages, static function ( $p ) use ( $full, $whole ) { return ! isset( $full[ $p['uid'] . '|' . $p['month'] ] ) || $whole( $p ); } ) );
		usort( $keep, static function ( $a, $b ) { return [ $a['at'], $a['aid'], $a['month'] ] <=> [ $b['at'], $b['aid'], $b['month'] ]; } );
		return $keep;
	}

	/** The months of which a calculation over these days is a page. $made: the day it was made. @return string[] */
	public static function months_for( string $start, string $end, string $made ): array {
		if ( ! ZCC_Period::is_day( $start ) || ! ZCC_Period::is_day( $end ) || $end < $start ) {
			return [];
		}
		return array_values( array_filter( ZCC_Period::months_in( $start, $end ), static function ( $m ) use ( $start, $end, $made ) {
			$a = max( $start, $m . '-01' );
			$b = min( $end, ZCC_Period::month_end( $m ) );
			return (int) substr( $b, 8, 2 ) - (int) substr( $a, 8, 2 ) + 1 >= self::MIN_DAYS && $made >= $b;
		} ) );
	}

	/** Why nothing was ever paid on it; '' when something was, or when the business pays on such an invoice. */
	private static function why_unpaid( ?array $doc ): string {
		if ( ! $doc ) {
			return __( 'The billing system has no such invoice any more.', 'zorderz' );
		}
		if ( 1 === $doc['vis'] ) {
			return $doc['paid'] > 0.005
				/* translators: %s: an amount */
				? sprintf( __( 'The invoice was deleted in the billing system. %s had been paid on it.', 'zorderz' ), self::cash( $doc['paid'] ) )
				: __( 'The invoice was deleted in the billing system, and nothing was ever paid on it.', 'zorderz' );
		}
		if ( $doc['paid'] <= 0.005 && $doc['amount'] > 0.005 && ! $doc['pays'] ) {
			/* translators: %s: an amount */
			return sprintf( __( 'Nothing is paid on it: %s is still owed.', 'zorderz' ), self::cash( $doc['owed'] ) );
		}
		return '';
	}

	/** Why a sale is in two months, in words. */
	private static function why_twice( array $again, string $keep, string $paid_m, array $pages, array $last, ?array $doc ): string {
		$w = [];
		foreach ( $again as $m => $c ) {
			$mw = self::months_words( [ $m ] );
			$s  = $c['sight'];
			if ( $c['lock'] ) {
				/* translators: 1: a month, 2: a date */
				$w[] = sprintf( __( '%1$s was locked with it on %2$s.', 'zorderz' ), $mw, self::day_of( $c['lock']['at'] ) );
				continue;
			}
			if ( ! $s['dated'] ) {
				/* translators: 1: a month, 2: a date */
				$w[] = sprintf( __( '%1$s had it on %2$s. That page kept no day of payment: it may have gone by the day the invoice was written.', 'zorderz' ), $mw, self::day_of( $s['at'] ) );
			} elseif ( $s['owed'] > 0.005 || '' === $s['paid_on'] ) {
				/* translators: 1: a month, 2: a date */
				$w[] = sprintf( __( 'It was part-paid when %1$s was opened on %2$s, and that month is not locked.', 'zorderz' ), $mw, self::day_of( $s['at'] ) );
			} else {
				/* translators: 1: a month, 2: a date, 3: a date */
				$w[] = sprintf( __( '%1$s had it on %2$s, paid on %3$s.', 'zorderz' ), $mw, self::day_of( $s['at'] ), self::day_words( $s['paid_on'] ) );
			}
			$n = $last[ $m ] ?? null;
			if ( null !== $n && $n > $s['page'] && ! self::has( $pages[ $n ]['inv'], $s['num'] ) ) {
				/* translators: 1: a month, 2: a date */
				$w[] = sprintf( __( 'It was gone from %1$s when that was opened again on %2$s.', 'zorderz' ), $mw, self::day_of( $pages[ $n ]['at'] ) );
			}
		}
		$w[] = $paid_m === $keep
			/* translators: 1: a date, 2: a date, 3: a month */
			? sprintf( __( 'It was written on %1$s and paid on %2$s, so it belongs in %3$s.', 'zorderz' ), self::day_words( $doc['issued'] ), self::day_words( $doc['counts_on'] ), self::months_words( [ $keep ] ) )
			/* translators: %s: a month */
			: sprintf( __( 'It is kept in %s, where it was first counted.', 'zorderz' ), self::months_words( [ $keep ] ) );
		return implode( ' ', $w );
	}

	private static function has( array $inv, string $num ): bool {
		foreach ( $inv as $x ) {
			if ( $x['num'] === $num && abs( $x['comm'] ) > 0.005 ) {
				return true;
			}
		}
		return false;
	}

	/** A missed sale's commission before costs: the person's plain rate on the whole invoice; 0 where there is no such rate. */
	private static function estimate( array $person, array $doc ): float {
		return isset( $person['rate'] ) ? round( $person['rate'] / 100 * $doc['amount'], 2 ) : 0.0;
	}

	private static function is_worth( array $doc ): string {
		/* translators: %s: an amount */
		return sprintf( __( 'The invoice is %s.', 'zorderz' ), self::cash( $doc['amount'] ) );
	}

	/* ─────────────────────────── reading the records ─────────────────────────── */

	/** Rows of the app's own tables. Throws when they could not be read: an empty list is then no answer. */
	private static function rows( string $sql, array $args = [] ): array {
		global $wpdb;
		$r = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers' fixed words and this app's own table names; every value is a placeholder
		if ( ! is_array( $r ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'a record could not be read' );
		}
		return $r;
	}

	/** Whoever has a pay plan: user id => [ name, code, rate, earns ]. */
	public static function people(): array {
		$out = [];
		foreach ( ZDZ_Compensation::all_plans() as $p ) {
			$out[ (int) $p['party_id'] ] = [
				'name'  => (string) $p['display_name'],
				'code'  => (string) $p['code'],
				'rate'  => 'flat_rate' === $p['structure'] && $p['rate_percent'] > 0 ? (float) $p['rate_percent'] : null,
				'job'   => 'per_job_bonus' === $p['structure'],   // so much a job, whatever the invoice comes to
				'earns' => ! in_array( $p['structure'], [ 'salary_only', 'piece_rate' ], true ) && '' === ZDZ_Compensation::plan_gap( $p ),
			];
		}
		return $out;
	}

	/**
	 * Every calculation that is a month's page, once for each month, with what it said of each invoice: rows of [ aid, uid, by,
	 * start, end, month, at, inv, flags ]. Of a run of the same answers, the first and the last.
	 */
	public static function pages(): array {
		$t    = ZCC_Audit::table_name();
		$meta = [];
		$run  = [];
		foreach ( self::rows( "SELECT id, user_id, target_user_id, date_range_start, date_range_end, invoice_count, total_commission, UNIX_TIMESTAMP( computed_at ) AS at FROM {$t} WHERE show_only = '' ORDER BY id ASC" ) as $r ) {
			$at     = (int) $r['at'];
			$start  = substr( (string) $r['date_range_start'], 0, 10 );
			$end    = substr( (string) $r['date_range_end'], 0, 10 );
			$months = self::months_for( $start, $end, self::day_at( $at ) );
			if ( ! $months ) {
				continue;
			}
			$aid  = (int) $r['id'];
			$who  = $r['target_user_id'] . '|' . $start . '|' . $end;
			$same = $r['invoice_count'] . '|' . $r['total_commission'];
			if ( ( $run[ $who ]['same'] ?? null ) === $same ) {
				unset( $meta[ $run[ $who ]['last'] ] );
				$run[ $who ]['last'] = $aid;
			} else {
				$run[ $who ] = [ 'same' => $same, 'last' => 0 ];
			}
			$meta[ $aid ] = [ 'aid' => $aid, 'uid' => (int) $r['target_user_id'], 'by' => (int) $r['user_id'], 'start' => $start, 'end' => $end, 'months' => $months, 'at' => $at ];
		}
		$out = [];
		foreach ( array_chunk( array_keys( $meta ), 10 ) as $ids ) {
			foreach ( self::rows( "SELECT id, detail_json, flags_json FROM {$t} WHERE id IN (" . implode( ',', $ids ) . ')' ) as $r ) {
				$m = $meta[ (int) $r['id'] ];
				foreach ( self::page_facts( (string) $r['detail_json'], (string) ( $r['flags_json'] ?? '' ), $m['months'], count( ZCC_Period::months_in( $m['start'], $m['end'] ) ) > 1 ) as $month => $facts ) {
					$out[] = [ 'month' => (string) $month ] + array_diff_key( $m, [ 'months' => 1 ] ) + $facts;
				}
			}
		}
		return $out;
	}

	/**
	 * What one calculation said, for each of its months: month => [ inv: invoice id => facts, flags ]. A row says its month
	 * itself; one from before rows did belongs to the only month, or to the month it was paid (or written) in.
	 *
	 * @param bool $several Do its days touch more than one month?
	 */
	public static function page_facts( string $detail, string $flags, array $months, bool $several ): array {
		$out  = array_fill_keys( $months, [ 'inv' => [], 'flags' => [] ] );
		$home = [];   // number => month
		$rows = json_decode( $detail, true );
		if ( ! is_array( $rows ) ) {
			throw new \RuntimeException( 'a kept calculation could not be read' );
		}
		foreach ( $rows as $i ) {
			$id    = (int) ( $i['invoice_id'] ?? 0 );
			$paid  = substr( (string) ( $i['date_paid'] ?? '' ), 0, 10 );
			$month = (string) ( $i['month'] ?? ( $several ? substr( '' !== $paid ? $paid : (string) ( $i['date_completed'] ?? '' ), 0, 7 ) : $months[0] ) );
			$num   = (string) ( $i['invoice_number'] ?? '' );
			$home[ $num ] = $month;
			if ( ! $id || ! isset( $out[ $month ] ) ) {
				continue;
			}
			$x = [ 'num' => $num, 'cust' => (string) ( $i['customer_name'] ?? '' ), 'comm' => (float) ( $i['commission_amount'] ?? 0 ), 'gross' => (float) ( $i['gross_billed'] ?? 0 ), 'cogs' => (float) ( $i['total_cogs'] ?? 0 ), 'disc' => (float) ( $i['discount_amount'] ?? 0 ),
				'net_billed' => (float) ( $i['net_billed'] ?? 0 ), 'net' => (float) ( $i['net_commissionable'] ?? 0 ), 'from' => (float) ( $i['share_from'] ?? 0 ), 'to' => (float) ( $i['share_to'] ?? 1 ),
				'paid_on' => $paid, 'dated' => array_key_exists( 'date_paid', $i ), 'owed' => (float) ( $i['outstanding'] ?? 0 ), 'locked' => 'finalized' === ( $i['ledger_status'] ?? '' ) ];
			$was = $out[ $month ]['inv'][ $id ] ?? null;
			if ( $was ) {   // two parts of one invoice in a month: one sight of it
				foreach ( [ 'comm', 'gross', 'cogs', 'disc', 'net_billed', 'net' ] as $k ) {
					$x[ $k ] += $was[ $k ];
				}
				$x = [ 'from' => min( $x['from'], $was['from'] ), 'to' => max( $x['to'], $was['to'] ), 'locked' => $x['locked'] && $was['locked'] ] + $x;
			}
			$out[ $month ]['inv'][ $id ] = $x;
		}
		$list = '' !== $flags ? json_decode( $flags, true ) : [];
		foreach ( is_array( $list ) ? $list : [] as $f ) {
			$num   = is_array( $f ) ? (string) ( $f['invoice'] ?? '' ) : '';
			$month = $home[ $num ] ?? $months[ count( $months ) - 1 ];
			if ( '' !== $num && isset( $out[ $month ] ) ) {
				$out[ $month ]['flags'][] = [ 'num' => $num, 'what' => (string) ( $f['description'] ?? '' ), 'why' => (string) ( $f['reason'] ?? '' ), 'held' => ! empty( $f['held'] ), 'asks' => 'info' !== ( $f['severity'] ?? '' ) ];
			}
		}
		return $out;
	}

	/** Every row a month has locked. */
	private static function locks(): array {
		$out = [];
		foreach ( self::rows( 'SELECT user_id, period_key, invoice_id, invoice_number, customer_name, commission_amount, share_from, share_to, UNIX_TIMESTAMP( finalized_at ) AS at, finalized_by FROM ' . ZCC_Ledger::table_name() . " WHERE status = 'finalized' ORDER BY id ASC" ) as $r ) {
			$out[] = [ 'uid' => (int) $r['user_id'], 'month' => (string) $r['period_key'], 'id' => (int) $r['invoice_id'], 'num' => (string) $r['invoice_number'], 'cust' => (string) $r['customer_name'], 'comm' => (float) $r['commission_amount'],
				'from' => (float) $r['share_from'], 'to' => (float) $r['share_to'], 'at' => (int) $r['at'], 'by' => (int) $r['finalized_by'] ];
		}
		return $out;
	}

	/** The invoice copy: ok (whole and fresh), read (switched on and there), at, why. */
	private static function copy_state(): array {
		$ok = ZCC_Invoice_Copy::trusted();
		$at = $ok ? ZCC_Invoice_Copy::caught_up_at() : null;
		return [ 'ok' => $ok, 'read' => ! ZCC_Invoice_Copy::off() && ZCC_Invoice_Copy::ready(), 'at' => $at ? self::when_of( (int) $at ) : '', 'why' => $ok ? '' : ZCC_Invoice_Copy::why_not() ];
	}

	/** The copy's facts of these invoices, and of every one paid since $since: id => doc_facts(). */
	private static function docs( array $ids, string $since ): array {
		$t    = ZCC_Invoice_Copy::table();
		$out  = [];
		$last = 0;
		do {
			$rows = self::rows( "SELECT invoice_id, vis_state, doc_json FROM {$t} WHERE invoice_id > %d AND vis_state <> 1 AND ( date_paid >= %s OR ( date_paid = '' AND v3_status = 'paid' AND create_date >= %s ) ) ORDER BY invoice_id ASC LIMIT 200", [ $last, $since, $since ] );
			$last = $rows ? (int) $rows[ count( $rows ) - 1 ]['invoice_id'] : $last;
			$out += self::facts_of( $rows );
		} while ( 200 === count( $rows ) );
		foreach ( array_chunk( array_diff( array_map( 'intval', $ids ), array_keys( $out ) ), 100 ) as $some ) {
			$out += self::facts_of( self::rows( "SELECT invoice_id, vis_state, doc_json FROM {$t} WHERE invoice_id IN (" . implode( ',', $some ) . ')' ) );
		}
		return $out;
	}

	private static function facts_of( array $rows ): array {
		$inv = [];
		$raw = [];
		foreach ( $rows as $r ) {
			$d = json_decode( (string) $r['doc_json'], true );
			if ( ! is_array( $d ) ) {
				throw new \RuntimeException( 'a kept invoice could not be read' );   // never "there is none"
			}
			$raw[ (int) $r['invoice_id'] ] = [ 'vis_state' => (int) $r['vis_state'] ] + $d;
			$inv[ (int) $r['invoice_id'] ] = [ 'invoice_id' => (int) $r['invoice_id'] ] + ZCC_FreshBooks::normalize_invoice( $d );
		}
		ZCC_Attribution::ready( $inv );
		$out = [];
		foreach ( $inv as $id => $i ) {
			$out[ $id ] = self::doc_facts( $i, $raw[ $id ] );
		}
		return $out;
	}

	/** What the comparison needs of one invoice. Whose sale it is, is what pay itself asks (ZCC_Attribution). */
	public static function doc_facts( array $inv, array $raw ): array {
		$who  = ZCC_Attribution::resolve( $inv, 'sale' );
		$sale = in_array( $who['status'], [ 'one', 'shared' ], true );
		$hint = $sale || '' === (string) $inv['initials_only'] ? null : ZDZ_Compensation::plan_by_code( (string) $inv['initials_only'] );
		$ever = array_map( 'intval', $who['people'] );   // and whoever else had such a code when the invoice was made: the sales of somebody who left are not those of whoever has the code now
		$two  = '';
		foreach ( class_exists( 'ZCC_Shared_Code' ) ? (array) $who['codes'] : [] as $code ) {
			$also = ZCC_Shared_Code::others( ZDZ_Compensation::code_key( (string) $code ), (int) ( ZDZ_Compensation::plan_by_code( (string) $code )['party_id'] ?? 0 ), substr( (string) $inv['date_completed'], 0, 10 ) );
			$ever = array_merge( $ever, $also );
			/* translators: 1: a salesperson code, 2: a person, or several */
			$two  = $also ? sprintf( __( 'The code %1$s is that of %2$s, or was when the invoice was made, so whose sale it is cannot be told.', 'zorderz' ), $code, self::list_words( array_map( [ __CLASS__, 'person' ], $also ) ) ) : $two;
		}
		$ever = array_values( array_unique( $ever ) );
		$sale = $sale && count( $ever ) === count( $who['people'] );   // else whose it is waits for an administrator (ZCC_Held, code_of_two)
		$owed = (float) $inv['outstanding'];
		$has  = $raw['paid']['amount'] ?? $raw['paid'] ?? null;
		return [
			'num'     => (string) $inv['invoice_number'],
			'cust'    => (string) $inv['customer_name'],
			'vis'     => (int) ( $raw['vis_state'] ?? 0 ),
			'amount'  => (float) $inv['total_amount'],
			'owed'    => $owed,
			'paid'    => is_numeric( $has ) ? (float) $has : (float) $inv['total_amount'] - $owed,
			'paid_on' => substr( (string) $inv['date_paid'], 0, 10 ),
			'issued'  => substr( (string) $inv['date_completed'], 0, 10 ),
			'counts_on' => ZCC_FreshBooks::day_of( $inv, 'paid' ),
			'month'   => substr( ZCC_FreshBooks::day_of( $inv, 'paid' ), 0, 7 ),   // where it counts now
			'disc'    => (float) $inv['discount_amount'],
			'pays'    => ZCC_Calc_Engine::is_payable_status( $inv ),
			'people'  => $sale ? array_map( 'intval', $who['people'] ) : [],
			'named'   => $ever,
			'open'    => (bool) $who['unresolved_codes'],
			'codes'   => array_values( array_merge( (array) $who['codes'], (array) $who['unresolved_codes'] ) ),
			'reason'  => $sale ? '' : ( $two ?: ZCC_Attribution::reason_text( (string) $who['reason'] ) ),
			'hint'    => $hint ? (int) $hint['party_id'] : 0,
		];
	}

	/* ─────────────────────────── one invoice: the app beside the billing system ─────────────────────────── */

	/** What opens under one problem. Null when it is not on the list. */
	public static function detail( string $key ): ?array {
		foreach ( self::scan()['items'] as $it ) {
			if ( $it['key'] === $key ) {
				return self::beside( $it, [ $it['uid'] => $it['seen'] ] );
			}
		}
		return null;
	}

	/** Any invoice number, problem or not: what each person's pages said of it. */
	public static function lookup( string $number ): array {
		$number = ZDZ_Doc_Number::bare( $number );
		if ( '' === $number ) {
			return [ 'ok' => false, 'message' => __( 'That isn\'t an invoice number.', 'zorderz' ) ];
		}
		$seen  = [];
		$locks = [];
		$id    = 0;
		$as    = $number;   // as the app has it, which can have zeros in front
		foreach ( self::month_pages( self::pages() ) as $n => $p ) {
			foreach ( $p['inv'] as $i => $x ) {
				if ( ZDZ_Doc_Number::same( $x['num'], $number ) ) {
					$id = $i;
					$as = $x['num'];
					$seen[ $p['uid'] ][] = $x + [ 'page' => $n, 'aid' => $p['aid'], 'at' => $p['at'], 'by' => $p['by'], 'month' => $p['month'], 'start' => $p['start'], 'end' => $p['end'] ];
				}
			}
		}
		foreach ( self::locks() as $l ) {
			if ( ZDZ_Doc_Number::same( $l['num'], $number ) ) {
				$locks[] = $l;
				$id      = $id ?: $l['id'];
				$as      = $l['num'];
			}
		}
		$found = [];
		foreach ( self::with_marks( self::scan()['items'] ) as $it ) {
			if ( ZDZ_Doc_Number::same( $it['num'], $number ) ) {
				$found[] = self::kinds()[ $it['k'] ]['title'] . ' (' . $it['name'] . ( $it['open'] ? '' : ', ' . $it['mark']['label'] ) . ')';
			}
		}
		$d = self::beside( [ 'k' => '', 'key' => '', 'uid' => (int) ( array_key_first( $seen ) ?? $locks[0]['uid'] ?? 0 ), 'id' => $id, 'num' => $as, 'locks' => $locks, 'said' => null, 'right' => null, 'why' => '', 'when' => '' ], $seen );
		return ! $seen && ! $locks && ! $d['doc'] ? [ 'ok' => false, 'message' => $d['message'] ] : $d + [ 'found' => $found ];
	}

	/** @param array $by user id => the sights of this invoice on that person's pages, the oldest first */
	private static function beside( array $it, array $by ): array {
		$raw  = null;
		$live = true;
		$asof = '';
		$said = '';
		try {
			$raw  = ZCC_Invoice_View::read( (string) $it['num'], (int) $it['id'] );
			$said = $raw ? '' : __( 'The billing system has no invoice with that number.', 'zorderz' );
		} catch ( \Throwable $e ) {
			$live = false;
			$said = __( 'The invoice couldn’t be loaded right now.', 'zorderz' );
			if ( (int) $it['id'] > 0 && ! ZCC_Invoice_Copy::off() && ZCC_Invoice_Copy::ready() ) {   // the app's own copy, and it says so
				$r   = self::rows( 'SELECT doc_json, stored_at FROM ' . ZCC_Invoice_Copy::table() . ' WHERE invoice_id = %d', [ (int) $it['id'] ] );
				$raw = $r ? json_decode( (string) $r[0]['doc_json'], true ) : null;
				$raw = is_array( $raw ) ? $raw : null;
				if ( $raw ) {
					$asof = self::when_of( (int) $r[0]['stored_at'] );
					/* translators: %s: a time */
					$said = sprintf( __( 'The billing system did not answer just now, so this is the app\'s own copy of the invoice, from %s.', 'zorderz' ), $asof );
				}
			}
		}
		$doc = null;
		$f   = null;
		if ( $raw ) {
			$inv = ZCC_FreshBooks::normalize_invoice( $raw );
			ZCC_Attribution::ready( [ $inv ] );
			$f   = self::doc_facts( $inv, $raw );
			$doc = ZCC_Invoice_View::sheet( $raw );
		}
		$last = null;
		$tl   = [];
		foreach ( $by as $uid => $sights ) {
			$was = [];
			foreach ( $sights as $s ) {
				$last = null === $last || $s['at'] >= $last['at'] ? $s + [ 'uid' => $uid ] : $last;
				$same = wp_json_encode( [ $s['comm'], $s['paid_on'], $s['owed'], $s['locked'] ] );
				if ( ( $was[ $s['month'] ] ?? '' ) === $same ) {
					continue;   // the same page opened again
				}
				$was[ $s['month'] ] = $same;
				$tl[] = [ 'at' => $s['at'], 'when' => self::day_of( $s['at'] ), 'by' => self::person( $s['by'] ), 'who' => self::person( (int) $uid ), 'page' => self::months_words( [ $s['month'] ] ), 'said' => $s['comm'],
					'state' => $s['locked'] ? __( 'Locked', 'zorderz' ) : ( $s['dated'] ? self::paid_words( $s['paid_on'], $s['owed'] ) : __( 'No day of payment kept', 'zorderz' ) ) ];
			}
		}
		foreach ( $it['locks'] as $l ) {
			$tl[] = [ 'at' => $l['at'], 'when' => self::day_of( $l['at'] ), 'by' => $l['by'] ? self::person( $l['by'] ) : '', 'who' => self::person( $l['uid'] ), 'page' => self::months_words( [ $l['month'] ] ), 'said' => $l['comm'],
				/* translators: %s: a month */
				'state' => sprintf( __( 'Locked in %s', 'zorderz' ), self::months_words( [ $l['month'] ] ) ) ];
		}
		usort( $tl, static function ( $a, $b ) { return $a['at'] <=> $b['at']; } );
		$app = $last ? self::app_lines( (int) $last['aid'], (int) $it['id'], (string) $last['month'] ) : [];
		return [ 'ok' => true, 'num' => (string) $it['num'], 'message' => $said, 'live' => $live, 'timeline' => $tl,
			/* translators: 1: a month, 2: a date */
			'page'    => $last ? sprintf( __( '%1$s, opened %2$s', 'zorderz' ), self::months_words( [ $last['month'] ] ), self::day_of( $last['at'] ) ) : '',
			'compare' => $doc ? self::compare_rows( $it, $last, $app, $doc, $f ) : [],
			'lines'   => $doc && $last ? self::line_rows( $app, $doc ) : [],
			'doc'     => $doc ];
	}

	/** The app's lines for one invoice in one calculation. */
	private static function app_lines( int $aid, int $id, string $month ): array {
		$r = self::rows( 'SELECT detail_json FROM ' . ZCC_Audit::table_name() . ' WHERE id = %d', [ $aid ] );
		$d = $r ? json_decode( (string) $r[0]['detail_json'], true ) : [];
		foreach ( is_array( $d ) ? $d : [] as $i ) {
			if ( (int) ( $i['invoice_id'] ?? 0 ) === $id && $month === (string) ( $i['month'] ?? $month ) ) {
				return array_values( array_filter( (array) ( $i['lines'] ?? [] ), 'is_array' ) );
			}
		}
		return [];
	}

	/** What, what the app said, what the invoice says, and whether they differ. */
	public static function compare_rows( array $it, ?array $s, array $app, array $doc, array $f ): array {
		$out  = [];
		$none = __( 'Not on any page', 'zorderz' );
		$row  = static function ( string $what, string $a, string $b, bool $differs ) use ( &$out ): void {
			$out[] = [ 'what' => $what, 'app' => $a, 'inv' => $b, 'differs' => $differs ];
		};
		$sub = (float) ( $doc['totals']['subtotal'] ?? 0 );
		$sum = array_sum( array_map( static function ( $l ) { return (float) ( $l['amount'] ?? 0 ); }, $app ) );
		$row( __( 'The lines, added up', 'zorderz' ), $s ? self::cash( $sum ) : $none, self::cash( $sub ), $s && abs( $sum - $sub ) > 0.01 );
		if ( $f['disc'] > 0.005 || ( $s && abs( $s['disc'] ) > 0.005 ) ) {
			$added = $s ? self::added( $s, $f['disc'] ) : 0.0;
			$off   = $s && ! $s['locked'] && abs( $s['disc'] ) > 0.005;
			/* translators: %s: an amount */
			$did = ! $s ? $none : ( $added ? sprintf( __( 'Added %s', 'zorderz' ), self::cash( $added ) ) : ( $s['locked'] ? __( 'A locked sale keeps no discount', 'zorderz' ) : ( $off ? sprintf( /* translators: %s: an amount */ __( 'Took off %s', 'zorderz' ), self::cash( abs( $s['disc'] ) ) ) : __( 'None', 'zorderz' ) ) ) );
			/* translators: %s: an amount */
			$row( __( 'Discount', 'zorderz' ), $did, $f['disc'] > 0.005 ? sprintf( __( '%s off', 'zorderz' ), self::cash( $f['disc'] ) ) : __( 'None', 'zorderz' ), $added > 0 || ( $s && ! $s['locked'] && ( $off xor $f['disc'] > 0.005 ) ) );
		}
		if ( $f['paid'] <= 0.005 ) {
			/* translators: %s: an amount */
			$paid = sprintf( __( 'Nothing paid, %s owed', 'zorderz' ), self::cash( $f['owed'] ) );
		} else {
			$paid = self::paid_words( $f['paid_on'], $f['owed'] );
		}
		$row( __( 'Paid', 'zorderz' ), ! $s ? $none : ( $s['locked'] ? __( 'Locked: the app stopped looking', 'zorderz' ) : ( $s['dated'] ? self::paid_words( $s['paid_on'], $s['owed'] ) : __( 'No day of payment kept', 'zorderz' ) ) ), $paid, $s && ( $f['paid'] <= 0.005 || ( ! $s['locked'] && ( $s['paid_on'] !== $f['paid_on'] || abs( $s['owed'] - $f['owed'] ) > 0.005 ) ) ) );
		$uid  = $s ? (int) $s['uid'] : 0;
		$says = $f['people'] ? self::list_words( array_map( [ __CLASS__, 'person' ], $f['people'] ) ) : ( $f['reason'] ?: __( 'Nobody', 'zorderz' ) );
		$row( __( 'Salesperson', 'zorderz' ), $s ? self::person( $uid ) : __( 'Nobody', 'zorderz' ), $says . ( $f['codes'] ? ' (' . implode( ', ', $f['codes'] ) . ')' : '' ), ! $s ? (bool) $f['people'] : ! in_array( $uid, $f['people'], true ) );
		if ( in_array( $it['k'], [ 'twice', 'wrong_month', 'discount', 'unpaid', 'part' ], true ) ) {
			$now = $f['paid'] > 0.005 && '' !== $f['month'] ? self::months_words( [ $f['month'] ] ) : __( 'No month yet', 'zorderz' );
			$row( __( 'Month', 'zorderz' ), (string) $it['when'], $now, $it['when'] !== $now );
		}
		if ( null !== $it['said'] && null !== $it['right'] ) {
			/* translators: %s: an amount */
			$row( __( 'Commission', 'zorderz' ), self::cash( $it['said'] ), 'missed' === $it['k'] ? sprintf( __( 'Up to %s, before costs', 'zorderz' ), self::cash( $it['right'] ) ) : /* translators: %s: an amount */ sprintf( __( 'Should be %s', 'zorderz' ), self::cash( $it['right'] ) ), true );
		} elseif ( $s ) {
			$row( __( 'Commission', 'zorderz' ), self::cash( $s['comm'] ), '', false );
		}
		return $out;
	}

	/** The invoice's lines in its own order, each with what the app did with it; then lines the app had that it does not have. */
	public static function line_rows( array $app, array $doc ): array {
		$bare = static function ( string $s ): string { return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s ) ); };
		$out  = [];
		foreach ( $doc['lines'] as $l ) {
			$text = trim( $l['name'] . ( '' !== $l['name'] && '' !== $l['description'] ? "\n" : '' ) . $l['description'] );
			$hit  = null;
			foreach ( $app as $k => $a ) {
				if ( abs( (float) ( $a['amount'] ?? 0 ) - (float) $l['amount'] ) < 0.005 && $bare( (string) ( $a['description'] ?? '' ) ) === $bare( $text ) ) {
					$hit = $k;
					break;
				}
			}
			$out[] = [ 'text' => $text, 'qty' => $l['qty'], 'amount' => $l['amount'], 'gone' => false ] + self::did( null === $hit ? null : $app[ $hit ], (float) $l['amount'] );
			unset( $app[ $hit ?? '' ] );
		}
		foreach ( $app as $a ) {
			$out[] = [ 'text' => (string) ( $a['description'] ?? '' ), 'qty' => null, 'amount' => null, 'gone' => true ] + self::did( $a, 0.0 );
		}
		return $out;
	}

	/** What the app did with one line: did (words), cost, left (a priced line it earned nothing on). */
	private static function did( ?array $a, float $amount ): array {
		if ( ! $a ) {
			$priced = abs( $amount ) >= 0.005;
			return [ 'did' => $priced ? __( 'Left out', 'zorderz' ) : __( 'Left out: no price', 'zorderz' ), 'cost' => null, 'left' => $priced ];
		}
		$l = ZCC_Statement::line( $a, true, false );
		return $l['counts']
			/* translators: %s: an amount */
			? [ 'did' => trim( sprintf( __( 'Counted at %s.', 'zorderz' ), self::cash( $l['amount'] ) ) . ' ' . implode( ' ', $l['how'] ) ), 'cost' => $l['cost'] ?? null, 'left' => false ]
			: [ 'did' => trim( __( 'Earns no commission.', 'zorderz' ) . ' ' . implode( ' ', $l['how'] ) ), 'cost' => null, 'left' => true ];
	}

	/* ─────────────────────────── words ─────────────────────────── */

	private static function cash( $v ): string {
		return ZDZ_Business_Profile::money( (float) $v );
	}

	private static function person( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : false;
		/* translators: %d: a user id */
		return $u ? (string) $u->display_name : ( $uid > 0 ? sprintf( __( 'User %d', 'zorderz' ), $uid ) : '' );
	}

	/** Paid in full, or how much is still owed. */
	private static function paid_words( string $on, float $owed ): string {
		if ( $owed > 0.005 ) {
			/* translators: %s: an amount */
			return sprintf( __( 'Part-paid, %s owed', 'zorderz' ), self::cash( $owed ) );
		}
		/* translators: %s: a date */
		return '' !== $on ? sprintf( __( 'Paid in full on %s', 'zorderz' ), self::day_words( $on ) ) : __( 'Paid in full', 'zorderz' );
	}

	/** "A", "A and B", "A, B, and C". */
	private static function list_words( array $w ): string {
		$w   = array_values( $w );
		$end = (string) array_pop( $w );
		if ( ! $w ) {
			return $end;
		}
		/* translators: 1: the first of two things, 2: the second */
		$two = __( '%1$s and %2$s', 'zorderz' );
		/* translators: 1: a list with commas, 2: the last thing of it */
		$more = __( '%1$s, and %2$s', 'zorderz' );
		return sprintf( 1 === count( $w ) ? $two : $more, implode( ', ', $w ), $end );
	}

	/** "May 2026 and July 2026". */
	private static function months_words( array $months ): string {
		$months = array_unique( array_filter( array_map( 'strval', $months ), 'strlen' ) );
		sort( $months );
		return self::list_words( array_map( static function ( $m ) { return ZCC_Period::month_name( (int) substr( $m, 0, 4 ), (int) substr( $m, 5, 2 ) ); }, $months ) );
	}

	/** A day (Y-m-d) the business's way. */
	private static function day_words( string $d ): string {
		return ZCC_Period::is_day( $d ) ? (string) wp_date( ZDZ_Business_Profile::date_text( 'M j, Y' ), (int) strtotime( $d . ' 12:00:00 UTC' ), new DateTimeZone( 'UTC' ) ) : '';
	}

	/** The day a moment is on at the business: Y-m-d, or its own way. */
	private static function day_at( int $t ): string {
		return ZCC_Invoice_Copy::day_at( $t );
	}

	private static function day_of( int $t ): string {
		return $t > 0 ? self::day_words( self::day_at( $t ) ) : '';
	}

	private static function when_of( int $t ): string {
		return ZCC_Invoice_Copy::when( $t );
	}

	private static function today(): string {
		return self::day_at( time() );
	}
}
