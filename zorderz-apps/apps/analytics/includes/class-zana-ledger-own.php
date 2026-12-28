<?php
/**
 * ZANA_Ledger_Own - the estimates and invoices this site itself has changed in the billing system, for the ledger to read
 * again.
 *
 * The ledger asks the billing system for what was "updated since" its last pass. That time moves when a person changes a
 * document there; it does not move when a program does, so a change made through this site (an estimate edited in the app, a
 * receipt's link written on an invoice, an invoice marked as sent or paid on) would never come with a pass. The ledger, and whoever hears
 * its pages (Commission's invoice copy, the charts), would keep the older document for good.
 *
 * So the site listens to its own requests (heard()): each document it changed is noted, one options row per document, and the
 * next pass reads exactly those by their id (read()) and hands them on like any page. No request is made while somebody's
 * save waits.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Ledger_Own {

	const PREFIX   = '_zana_own_';
	const PER_PASS = 20;        // documents one pass reads
	const KEEP_S   = 259200;    // a document that could not be read for three days is let go: its next change brings it

	/** Before the other listeners: with this one note a change is found again, whatever becomes of the rest of the request. */
	public static function boot(): void {
		add_action( 'http_api_debug', array( __CLASS__, 'heard' ), 15, 5 );
	}

	/** WordPress' word after each request the site made. Only a note is kept: nothing is asked, and nothing here can stop a save. */
	public static function heard( $response, $context = '', $class = '', $args = array(), $url = '' ): void {
		global $wpdb;
		if ( ! is_string( $url ) || false === strpos( $url, '/accounting/account/' ) || ! class_exists( 'ZDZ_Core_FreshBooks' ) || ! method_exists( 'ZDZ_Core_FreshBooks', 'change_of' ) ) {
			return;
		}
		try {
			$c = ZDZ_Core_FreshBooks::change_of( $url, $args, $response );
			if ( null === $c || '' === $c['id'] || ZANA_Ledger::staging() || ! is_object( $wpdb ) ) {
				return;
			}
			$now = time() . '.' . wp_rand( 100000, 999999 );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", self::PREFIX . $c['kind'] . '_' . $c['id'], $now ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics ledger: a change made here could not be noted (' . get_class( $e ) . ').' );
		}
	}

	/** The noted documents, the one that has waited longest for a try first: [ { name, value, kind, id, at: when it was changed } ]. */
	public static function noted( int $limit = self::PER_PASS ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_value LIMIT %d", $wpdb->esc_like( self::PREFIX ) . '%', $limit ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			if ( 1 === preg_match( '/\A' . self::PREFIX . '(estimate|invoice)_([1-9]\d{0,17})\z/', (string) $r['option_name'], $m ) ) {
				$v     = explode( '.', (string) $r['option_value'] );   // when it was last tried, a random number, and, after a try, when it was changed
				$out[] = array( 'name' => (string) $r['option_name'], 'value' => (string) $r['option_value'], 'kind' => $m[1], 'id' => $m[2], 'at' => (int) ( $v[2] ?? $v[0] ) );
			}
		}
		return $out;
	}

	/** Answered: this very note goes. One made again since (the document was changed once more) stays. */
	private static function done( array $n ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $n['name'], $n['value'] ) );
	}

	/** It could not be read: this very note goes behind the others, so that one document that never answers holds up none of them. */
	private static function behind( array $n ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", time() . '.' . wp_rand( 100000, 999999 ) . '.' . $n['at'], $n['name'], $n['value'] ) );
	}

	/**
	 * The noted documents, read by their id while $more() says there is time, and handed on as the ledger hands on any page.
	 * How many were read. The first read that fails ends it: the rest wait for the next pass, and that one behind them.
	 *
	 * @param object   $fb   The billing connection (ZDZ_Core_FreshBooks::document()).
	 * @param callable $more (): bool
	 */
	public static function read( $fb, callable $more, array $ctx, int $timeout ): int {
		if ( ! is_callable( array( $fb, 'document' ) ) ) {
			return 0;
		}
		$n = 0;
		foreach ( self::noted() as $x ) {
			if ( ! $more() ) {
				break;
			}
			$r = $fb->document( $x['kind'], $x['id'], $timeout );
			if ( 'found' === $r['state'] ) {
				ZANA_Ledger::upsert_fb( $x['kind'] . 's', array( $r['doc'] ), $ctx );
				$n++;
			} elseif ( 'failed' === $r['state'] ) {
				if ( time() - $x['at'] > self::KEEP_S ) {
					self::done( $x );
				} else {
					self::behind( $x );
				}
				break;
			}
			self::done( $x );   // read, or gone from the billing system: the ledger's own pass over the deleted ones says so
		}
		return $n;
	}
}
