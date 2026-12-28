<?php
/**
 * Zorderz Stock — the invoices this site itself has changed in the billing system, for "Auto-deduct from billed jobs" to
 * look at once.
 *
 * ZSTOCK_Sweep asks the billing system for what was "updated since" its last read. That time moves when a person changes an
 * invoice there; it does not move when a program does. So an invoice that was changed through this site (a payment recorded
 * here, its lines edited here) would never come with a read, and what it used would never be taken off the shelf.
 *
 * So Stock listens to the site's own requests (heard()): each invoice that was changed is noted, one options row per invoice.
 * The next read looks at exactly those by their id, after its lists (look()), and ZSTOCK_Sweep settles them by the rule for
 * every invoice: from the start day on, once only, and a change put right.
 *
 * NOTHING JUMPS
 *   - Only a change made while this listens is noted, and only where invoices are read at all: the switch is on, or somebody
 *     read them by hand in the last days.
 *   - A line that uses nothing (a link to pay, a link to a receipt) and was put beside the lines that were counted is no
 *     change of what the job used: what was taken off stands, though the catalog has changed since.
 *   - An invoice that comes without its lines, or without a word that says whether it is paid, is not judged.
 *
 * @package Zorderz\Stock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSTOCK_Own {

	const PREFIX = 'zstock_own_change_';
	/** Invoices one read looks at, and the seconds it may take for them. The rest wait for the next read. */
	const PER_READ = 100;
	const SECONDS  = 40;
	/** An invoice that could not be read for this long is let go: its next change notes it again. */
	const KEEP_S = 10 * DAY_IN_SECONDS;
	/** After this many that did not come, the billing system is taken to be away. */
	const FAILS = 3;

	/** @var callable|null fn( string $id ) => { state, doc }, in place of the billing system (the suites) */
	public static $reader = null;

	public static function init(): void {
		add_action( 'http_api_debug', array( __CLASS__, 'heard' ), 30, 5 );
	}

	/** WordPress' word after each request the site made. Only a note is kept: nothing is asked, and nothing here can stop a save. */
	public static function heard( $response, $context = '', $class = '', $args = array(), $url = '' ): void {
		global $wpdb;
		if ( ! is_string( $url ) || false === strpos( $url, '/accounting/account/' ) || ! class_exists( 'ZDZ_Core_FreshBooks' ) || ! method_exists( 'ZDZ_Core_FreshBooks', 'change_of' ) ) {
			return;
		}
		try {
			$c = ZDZ_Core_FreshBooks::change_of( $url, $args, $response );
			if ( null === $c || 'invoice' !== $c['kind'] || '' === $c['id'] || ! self::wanted() ) {
				return;
			}
			$now = time() . '.' . wp_rand( 100000, 999999 );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", self::PREFIX . $c['id'], $now ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Stock: an invoice changed here could not be noted (' . get_class( $e ) . ').' );
		}
	}

	/** Are invoices read here at all? The switch is on, or they were read by hand in the last days. */
	private static function wanted(): bool {
		return (bool) get_option( 'zstock_auto_sync', '' ) || ZSTOCK_Sweep::read_lately();
	}

	/** The noted invoices, the oldest note first, those that did not come before behind all others: [ { name, value, id, at } ]. */
	public static function noted( int $limit = self::PER_READ ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_value LIMIT %d", $wpdb->esc_like( self::PREFIX ) . '%', $limit ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			if ( 1 === preg_match( '/\A' . self::PREFIX . '([1-9]\d{0,17})\z/', (string) $r['option_name'], $m ) ) {
				$out[] = array( 'name' => (string) $r['option_name'], 'value' => (string) $r['option_value'], 'id' => $m[1], 'at' => (int) ltrim( (string) $r['option_value'], 'z' ) );
			}
		}
		return $out;
	}

	/** Looked at: this very note goes. One made again since (the invoice was changed once more) stays. */
	private static function done( array $n ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $n['name'], $n['value'] ) );
	}

	/** It did not come: this very note goes behind the others, so that a few that never come do not hold up the rest. */
	private static function behind( array $n ): void {
		global $wpdb;
		if ( 0 !== strpos( $n['value'], 'z' ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", 'z' . $n['value'], $n['name'], $n['value'] ) );
		}
	}

	/** The billed jobs come from another source than the billing system: its invoices are nobody's here. */
	public static function forget(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) );
	}

	/**
	 * Each noted invoice, read by its id and given to $settle( array $invoice ). Did every one that was asked for come? A note
	 * goes only after its invoice was settled, so a read that ends in between looks at it again, which takes nothing twice.
	 */
	public static function look( callable $settle ): bool {
		$notes = self::noted();
		if ( ! $notes ) {
			return true;
		}
		$read  = self::reader();
		$until = time() + self::SECONDS;
		$fails = 0;
		foreach ( $notes as $n ) {
			if ( time() >= $until || $fails >= self::FAILS ) {
				break;
			}
			$r   = call_user_func( $read, $n['id'] );
			$doc = is_array( $r['doc'] ?? null ) ? $r['doc'] : array();
			if ( 'none' === ( $r['state'] ?? '' ) ) {
				self::done( $n );   // no such invoice: one that was deleted comes with the list of the deleted ones
				continue;
			}
			$gone = 1 === (int) ( $doc['vis_state'] ?? 0 );
			if ( 'found' !== ( $r['state'] ?? '' ) || ( ! $gone && ( ! is_array( $doc['lines'] ?? null ) || null === ZSTOCK_Sweep::is_paid( $doc ) ) ) ) {
				$fails++;
				if ( time() - $n['at'] > self::KEEP_S ) {
					self::done( $n );
				} else {
					self::behind( $n );
				}
				continue;
			}
			call_user_func( $settle, array( 'id' => $n['id'] ) + $doc, $gone );
			self::done( $n );
		}
		return 0 === $fails;
	}

	private static function reader(): callable {
		if ( null !== self::$reader ) {
			return self::$reader;
		}
		$fb = new ZDZ_Core_FreshBooks();
		return static function ( string $id ) use ( $fb ) {
			return $fb->document( 'invoice', $id );
		};
	}
}
