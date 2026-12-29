<?php
/**
 * Zorderz Stock — "Auto-deduct from billed jobs": what paid invoices used, taken off the shelf.
 *
 * WHAT COUNTS
 *   An invoice that is paid, partly paid, or was collected by itself from a saved card. A draft, a sent and an unpaid one do
 *   not. Its lines are matched to the catalog and each item's Bill of Materials says what was used (ZSTOCK_Catalog); a line
 *   with a negative quantity (something taken back) is taken off again, never below nothing.
 *
 * WHICH INVOICES ARE READ (from the billing system)
 *   The first time: every invoice dated from the START DAY on. After that: every invoice that changed since the day before
 *   the last complete read (a payment changes an invoice, so one that is paid weeks after its date is found then), the
 *   archived and the deleted ones too. An invoice dated before the start day is left alone, unless it was counted already.
 *   An invoice this site itself changed is looked at by its id, because the billing system does not say that it changed
 *   (ZSTOCK_Own).
 *   The start day is the day this version came to the site, or the day the switch was turned on when nothing had been read
 *   for a week; it is on the settings page and can be changed there. So switching this on never takes years of jobs off a
 *   shelf that was counted since.
 *
 * NOTHING TWICE, AND A CHANGE IS PUT RIGHT
 *   The log keeps one row for each invoice with a key of its lines. The same lines again: nothing to do, though the catalog
 *   has changed since. Other lines, an invoice that was deleted or is no longer paid: the stock ledger is brought to what
 *   the invoice says now, by one more ledger row for each item that differs. No row is ever changed or removed.
 *
 * WHEN IT CANNOT READ
 *   Any page that does not come, or holds no list, ends the read with a sentence that says so. The date does not move, and
 *   the next read takes the same invoices again.
 *
 * A business with another source for its billed jobs answers the filter `zstock_consumption_invoices` with a list of invoices
 * (id, lines of name + qty; a status word, if any, is held to the same rule). The start day is the source's own affair then.
 *
 * @package Zorderz\Stock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSTOCK_Sweep {

	/** The start day (Y-m-d, the site's own day). */
	const FROM_OPTION = 'zstock_sweep_from';
	/** { done: Y-m-d of the last complete read ('' = none since the start day was set), at: unix, ok: bool, words: string }. */
	const STATE_OPTION = 'zstock_sweep_state';
	/** With no complete read for this many days, turning the switch on starts from today. */
	const FRESH_DAYS = 7;
	/** Pages of a hundred that one list may have. */
	const MAX_PAGES = 50;

	/** Words of the billing system for an invoice that has been paid, in part or whole. */
	const PAID = array( 'paid', 'partial', 'autopaid', 'auto-paid' );

	/** @var callable|null fn( array $search, int $page ) => { items, pages }, in place of the billing system (the suites) */
	public static $reader = null;
	/** @var bool did a person choose the start day in this request? Then turning the switch on leaves it alone. */
	private static $chosen = false;

	/* ================================================================
	 * The start day
	 * ================================================================ */

	public static function today(): string {
		return (string) current_time( 'Y-m-d' );
	}

	/** A day as Y-m-d, or '' when it is none. */
	public static function day( $v ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : '';
	}

	/** The start day; set to today where none is kept yet. */
	public static function from(): string {
		$d = self::day( get_option( self::FROM_OPTION, '' ) );
		if ( '' === $d ) {
			$d = self::today();
			update_option( self::FROM_OPTION, $d, false );
		}
		return $d;
	}

	/** Start from $day: the next read takes every invoice dated from then on. */
	public static function start_from( string $day ): void {
		$chosen = self::$chosen;
		update_option( self::FROM_OPTION, $day, false );
		self::$chosen = $chosen;   // saving goes through the field's own check, which takes any new day for a person's
		self::forget_reads();
	}

	private static function forget_reads(): void {
		update_option( self::STATE_OPTION, array( 'done' => '' ) + self::state(), false );
	}

	public static function state(): array {
		$s = get_option( self::STATE_OPTION, array() );
		return ( is_array( $s ) ? $s : array() ) + array( 'done' => '', 'at' => 0, 'ok' => true, 'words' => '' );
	}

	/** The settings page's field: a real day, not one to come; anything else leaves the day as it was. A new day is read from again. */
	public static function sanitize_from( $v ): string {
		$was = self::day( get_option( self::FROM_OPTION, '' ) );
		$day = self::day( $v );
		if ( '' === $day || $day > self::today() ) {
			return '' !== $was ? $was : self::today();
		}
		if ( $day !== $was ) {
			self::$chosen = true;
			self::forget_reads();
		}
		return $day;
	}

	/** Was there a complete read in the last days, by itself or by hand? */
	public static function read_lately(): bool {
		$done = self::day( self::state()['done'] );
		return '' !== $done && strtotime( $done ) >= strtotime( self::today() ) - self::FRESH_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * The switch was turned on. Unless invoices were read lately anyway (by hand), or the person chose a start day on the same
	 * form, counting begins today.
	 */
	public static function switched( $was, $now ): void {
		if ( ! $now || $was || self::$chosen ) {
			return;
		}
		if ( ! self::read_lately() ) {
			self::start_from( self::today() );
		}
	}

	/* ================================================================
	 * One invoice
	 * ================================================================ */

	/** Has this invoice been paid, in part or whole? null when it carries no word that says. PURE. */
	public static function is_paid( array $inv ): ?bool {
		$said = null;
		foreach ( array( 'v3_status', 'payment_status', 'display_status' ) as $k ) {
			$w = strtolower( trim( is_scalar( $inv[ $k ] ?? '' ) ? (string) ( $inv[ $k ] ?? '' ) : '' ) );
			if ( '' === $w || is_numeric( $w ) ) {
				continue;
			}
			if ( 'draft' === $w ) {
				return false;
			}
			if ( in_array( $w, self::PAID, true ) ) {
				return true;
			}
			$said = false;
		}
		return $said;
	}

	private static function lines( array $inv ): array {
		return array_values( array_filter( is_array( $inv['lines'] ?? null ) ? $inv['lines'] : array(), 'is_array' ) );
	}

	/** A key of what an invoice bills: its lines' names and quantities, or 'none' for one that takes nothing. PURE. */
	public static function key_of( array $inv, bool $counts ): string {
		if ( ! $counts ) {
			return 'none';
		}
		$k = array();
		foreach ( self::lines( $inv ) as $l ) {
			$k[] = trim( (string) ( $l['name'] ?? '' ) ) . '|' . (float) ( $l['qty'] ?? $l['quantity'] ?? 1 );
		}
		return substr( hash( 'sha256', implode( "\n", $k ) ), 0, 40 );
	}

	/** Is $key what the invoice had before lines that use nothing (a link to pay, a link to a receipt) came beside its lines? */
	private static function only_words_came( array $inv, string $key ): bool {
		$lines = self::lines( $inv );
		$idle  = array_keys( array_filter( $lines, static function ( $l ) {
			return ! ZSTOCK_Catalog::resolve_consumption( trim( (string) ( $l['name'] ?? '' ) ), 1.0 );
		} ) );
		$tries = array_map( static function ( $i ) { return array( $i ); }, $idle );
		foreach ( $idle as $i ) {
			foreach ( $idle as $j ) {
				if ( $i < $j ) {
					$tries[] = array( $i, $j );   // both links came
				}
			}
		}
		foreach ( array_slice( $tries, 0, 500 ) as $without ) {
			if ( self::key_of( array( 'lines' => array_diff_key( $lines, array_flip( $without ) ) ), true ) === $key ) {
				return true;
			}
		}
		return false;
	}

	/** What an invoice used: [ item id => { quantity, from: the lines it comes from } ], taken-back lines taken off, never below 0. */
	public static function used( array $inv ): array {
		$out = array();
		foreach ( self::lines( $inv ) as $l ) {
			$name = trim( (string) ( $l['name'] ?? '' ) );
			$qty  = (float) ( $l['qty'] ?? $l['quantity'] ?? 1 );
			if ( '' === $name || 0.0 === $qty || ! is_finite( $qty ) ) {
				continue;
			}
			foreach ( ZSTOCK_Catalog::resolve_consumption( $name, abs( $qty ) ) as $c ) {
				$id                       = (string) $c['item_id'];
				$out[ $id ]['quantity']   = ( $out[ $id ]['quantity'] ?? 0.0 ) + ( $qty < 0 ? -1 : 1 ) * (float) $c['quantity'];
				$out[ $id ]['from'][]     = $name;
			}
		}
		foreach ( $out as $id => $u ) {
			$out[ $id ] = array( 'quantity' => max( 0.0, round( $u['quantity'], 4 ) ), 'from' => implode( '; ', array_unique( $u['from'] ) ) );
		}
		return $out;
	}

	/** What the ledger has taken off for an invoice so far: [ item id => quantity ]. */
	private static function taken( string $inv_id ): array {
		global $wpdb;
		$ledger = ZSTOCK_DB::ledger_table();
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's name is $wpdb->prefix plus a fixed name; the values are placeholders.
				"SELECT item_id, SUM(quantity_change) AS net FROM `{$ledger}` WHERE reference_type = 'invoice' AND reference_id = %s AND transaction_type = 'JOB_CONSUMPTION' GROUP BY item_id",
				$inv_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new RuntimeException( 'ledger' );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[ (string) $r['item_id'] ] = -1 * (float) $r['net'];
		}
		return $out;
	}

	/**
	 * Bring stock to what one invoice says: 'new', 'corrected', 'same' (seen before, nothing changed) or 'left' (it does not
	 * count, and never did). $rows is how many ledger rows it took. $own: this site changed the invoice, which it also does to
	 * put a link on it; that is no change of what the job used.
	 */
	private static function settle( array $inv, bool $gone, string $from, int &$rows, bool $own = false ): string {
		global $wpdb;
		$id = (string) ( $inv['id'] ?? $inv['invoiceid'] ?? '' );
		if ( '' === $id ) {
			return 'left';
		}
		$counts = ! $gone && false !== self::is_paid( $inv );
		$key    = self::key_of( $inv, $counts );
		$table  = ZSTOCK_DB::sync_log_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's name is $wpdb->prefix plus a fixed name; the id is a placeholder.
		$seen = $wpdb->get_row( $wpdb->prepare( "SELECT id, lines_key FROM `{$table}` WHERE source_invoice_id = %s", $id ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			throw new RuntimeException( 'log' );
		}
		$date = (string) ( $inv['create_date'] ?? $inv['invoice_date'] ?? '' );
		if ( ! $seen && ( ! $counts || ( '' !== $from && '' !== self::day( substr( $date, 0, 10 ) ) && substr( $date, 0, 10 ) < $from ) ) ) {
			return 'left';
		}
		if ( $seen && (string) $seen['lines_key'] === $key ) {
			return 'same';
		}
		if ( $seen && $counts && ( '' === (string) $seen['lines_key'] || ( $own && self::only_words_came( $inv, (string) $seen['lines_key'] ) ) ) ) {
			// counted before the log kept a key, or only a link came: what was taken off stands, and is watched from now on
			$wpdb->update( $table, array( 'lines_key' => $key ), array( 'id' => (int) $seen['id'] ), array( '%s' ), array( '%d' ) );
			return 'same';
		}
		$used   = $counts ? self::used( $inv ) : array();
		$taken  = $seen ? self::taken( $id ) : array();
		$number = trim( (string) ( $inv['invoice_number'] ?? '' ) );
		$label  = 'Job invoice #' . ( '' !== $number ? $number : $id );
		if ( ! $seen ) {
			// The log's row first: it can be there once only, so an invoice is never taken off twice, whoever else reads it. It is
			// "open" until its ledger rows are written: a read that ends in between finds it so and writes only what is missing.
			$ok     = $wpdb->insert(
				$table,
				array( 'source_invoice_id' => $id, 'invoice_date' => substr( $date, 0, 40 ), 'items_count' => 0, 'lines_key' => 'open', 'synced_at' => current_time( 'mysql' ) ),
				array( '%s', '%s', '%d', '%s', '%s' )
			);
			$row_id = (int) $wpdb->insert_id;
			if ( ! $ok || $row_id <= 0 ) {
				throw new RuntimeException( 'log' );
			}
		} else {
			$row_id = (int) $seen['id'];
		}
		foreach ( array_unique( array_merge( array_keys( $used ), array_keys( $taken ) ) ) as $item ) {
			$item = (string) $item;
			$diff = round( ( $used[ $item ]['quantity'] ?? 0.0 ) - ( $taken[ $item ] ?? 0.0 ), 4 );
			if ( abs( $diff ) < 0.0001 ) {
				continue;
			}
			$note = ! $seen || 'open' === (string) $seen['lines_key'] ? '' : ( $gone ? 'The invoice was deleted.' : ( $counts ? 'The invoice changed.' : 'The invoice is no longer paid.' ) );
			$note = trim( $note . ( isset( $used[ $item ] ) ? ' From: ' . $used[ $item ]['from'] : '' ) );
			if ( ! ZSTOCK_Engine::add_ledger_entry( $item, -1 * $diff, 'JOB_CONSUMPTION', 'invoice', $id, $label, $note ) ) {
				throw new RuntimeException( 'ledger' );
			}
			$rows++;
		}
		$wpdb->update( $table, array( 'items_count' => count( $used ), 'lines_key' => $key, 'synced_at' => current_time( 'mysql' ) ), array( 'id' => $row_id ), array( '%d', '%s', '%s' ), array( '%d' ) );
		return $seen && 'open' !== (string) $seen['lines_key'] ? 'corrected' : 'new';
	}

	/* ================================================================
	 * One read
	 * ================================================================ */

	/**
	 * Read what was billed and bring stock to it.
	 *
	 * @return array{invoices_processed:int,items_consumed:int,invoices_skipped:int,invoices_corrected:int,sync_since:string,error:string,message:string}
	 */
	public static function run(): array {
		$n   = array( 'new' => 0, 'corrected' => 0, 'same' => 0, 'left' => 0 );
		$out = array( 'rows' => 0, 'since' => '', 'error' => '' );
		if ( ! ZSTOCK_Orders::lock( 'sweep', 1 ) ) {
			return self::said( $n, array( 'error' => __( 'Billed jobs are being read already. Look again in a minute.', 'zorderz' ) ) + $out, false );
		}
		try {
			$out['since'] = self::read( $n, $out['rows'] );
		} catch ( Throwable $e ) {
			$out['error'] = self::why( $e->getMessage() );
		} finally {
			ZSTOCK_Orders::unlock( 'sweep' );
		}
		return self::said( $n, $out, true );
	}

	/** Every list to its end; the date moves only after that. Returns the day read from. */
	private static function read( array &$n, int &$rows ): string {
		$began = self::today();
		$last  = (string) get_option( 'zstock_last_sync', '' );
		$since = '' !== $last ? gmdate( 'Y-m-d', strtotime( substr( $last, 0, 10 ) . ' UTC' ) - DAY_IN_SECONDS ) : gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
		/** The billed jobs of a business whose source is not the billing system: a list of invoices since that day, or null. */
		$own = apply_filters( 'zstock_consumption_invoices', null, $since );
		if ( is_array( $own ) ) {
			foreach ( $own as $inv ) {
				$n[ self::settle( (array) $inv, false, '', $rows ) ]++;
			}
			update_option( 'zstock_last_sync', current_time( 'mysql' ), false );
			ZSTOCK_Own::forget();
			return $since;
		}
		$from   = self::from();
		$done   = self::day( self::state()['done'] );
		$since  = '' !== $done ? gmdate( 'Y-m-d', strtotime( $done . ' UTC' ) - DAY_IN_SECONDS ) : $from;
		$search = '' !== $done ? array( 'updated_min' => $since ) : array( 'date_min' => $from );
		$read   = self::reader();
		foreach ( array( array(), array( 'vis_state' => 2 ), array( 'vis_state' => 1 ) ) as $list ) {   // current, archived, deleted
			$page = 1;
			do {
				$got = call_user_func( $read, $search + $list, $page );
				if ( ! is_array( $got ) || ! is_array( $got['items'] ?? null ) ) {
					throw new RuntimeException( 'no list' );
				}
				if ( (int) ( $got['pages'] ?? 1 ) > self::MAX_PAGES ) {
					throw new RuntimeException( 'too many' );
				}
				foreach ( $got['items'] as $inv ) {
					$gone = 1 === (int) ( $list['vis_state'] ?? 0 ) || ( isset( $inv['vis_state'] ) && 1 === (int) $inv['vis_state'] );
					$n[ self::settle( (array) $inv, $gone, $from, $rows ) ]++;
				}
			} while ( $got['items'] && $page++ < (int) ( $got['pages'] ?? 1 ) );
		}
		update_option( self::STATE_OPTION, array( 'done' => $began ) + self::state(), false );
		update_option( 'zstock_last_sync', current_time( 'mysql' ), false );
		$all = ZSTOCK_Own::look( static function ( array $inv, bool $gone ) use ( &$n, &$rows, $from ) {
			$n[ self::settle( $inv, $gone, $from, $rows, true ) ]++;
		} );
		if ( ! $all ) {
			throw new RuntimeException( 'own' );
		}
		return $since;
	}

	private static function reader(): callable {
		if ( null !== self::$reader ) {
			return self::$reader;
		}
		$fb = class_exists( 'ZDZ_Core_FreshBooks' ) ? new ZDZ_Core_FreshBooks() : null;
		if ( ! $fb || ! $fb->is_configured() ) {
			throw new RuntimeException( 'not connected' );
		}
		return static function ( array $search, int $page ) use ( $fb ) {
			return $fb->list_page( 'invoices', $search, $page );
		};
	}

	/** Why a read ended, for the person at the screen. */
	private static function why( string $m ): string {
		switch ( $m ) {
			case 'not connected':
				return __( 'The billing system is not connected, so there are no billed jobs to read.', 'zorderz' );
			case 'too many':
				/* translators: %s: a number of invoices */
				return sprintf( __( 'There are more than %s invoices to read at once. Choose a later start day on the Stock settings page.', 'zorderz' ), number_format_i18n( self::MAX_PAGES * 100 ) );
			case 'own':
				return __( 'Some invoices that were changed here could not be read from the billing system just now. They are tried again with the next read.', 'zorderz' );
			case 'ledger':
			case 'log':
				return __( 'Stock could not be written just now. It is tried again with the next read.', 'zorderz' );
		}
		return __( 'The billing system could not be read just now. It is tried again with the next read, from the same day.', 'zorderz' );
	}

	/** The result, in figures and in words, kept for the settings page. */
	private static function said( array $n, array $out, bool $keep ): array {
		$words = '' !== $out['error'] ? $out['error'] : (
			$n['new'] + $n['corrected'] > 0
				/* translators: 1: a number of invoices, 2: a number of corrected invoices, 3: a number of changes to stock */
				? sprintf( __( 'New paid invoices: %1$d. Put right after a change: %2$d. Changes to stock: %3$d.', 'zorderz' ), $n['new'], $n['corrected'], $out['rows'] )
				: __( 'No new paid invoices.', 'zorderz' )
		);
		if ( $keep ) {
			update_option( self::STATE_OPTION, array( 'at' => time(), 'ok' => '' === $out['error'], 'words' => $words ) + self::state(), false );
		}
		zstock_log( 'consumption sweep: ' . $words );
		return array(
			'invoices_processed' => $n['new'],
			'items_consumed'     => $out['rows'],
			'invoices_skipped'   => $n['same'] + $n['left'],
			'invoices_corrected' => $n['corrected'],
			'sync_since'         => $out['since'],
			'error'              => $out['error'],
			'message'            => $words,
		);
	}

	/** What the settings page says under the switch: where counting starts, and how the last read went. */
	public static function page_words(): array {
		$format = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? (string) ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y';
		$s      = self::state();
		$out    = array(
			/* translators: %s: a day */
			sprintf( __( 'It counts paid invoices dated from %s on. Older ones are left alone: count your shelf once, and it is right from there.', 'zorderz' ), (string) wp_date( $format, (int) strtotime( self::from() . ' 12:00:00 UTC' ), new DateTimeZone( 'UTC' ) ) ),
		);
		if ( $s['at'] ) {
			/* translators: 1: a date and time, 2: what happened */
			$out[] = sprintf( __( 'Last read %1$s: %2$s', 'zorderz' ), (string) wp_date( $format . ', H:i', (int) $s['at'] ), $s['words'] );
		}
		return $out;
	}
}
