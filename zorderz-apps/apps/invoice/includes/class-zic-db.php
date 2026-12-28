<?php
/**
 * Schema + read helpers for the invoicing module.
 *
 * A row comes from an administrator making an invoice or from a verified Stripe
 * webhook, never from install().
 *
 * Every *_cents column holds hundredths of the currency's unit, in any currency
 * (ZIC_Money): 5,000 yen is 500000.
 *
 * freshbooks_invoice_id of a pay link says which invoice it is for: FreshBooks' own id of it, or its number as somebody
 * typed it (links_of(), ZIC_Links::of_invoice()).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_DB {

	/** The status of an unpaid pay link that a newer one took the place of. */
	const REPLACED = 'replaced';

	/** A lock kept as a row counts for this long: the request that made it may have died. */
	const LOCK_STALE = 180;

	/** Locks this request holds: name => [ 'mysql' or 'row', how often it took it ]. */
	private static $held = array();

	/**
	 * Holds $what for this request alone, so that two at the same moment go one after the other. False when another request
	 * held it for all of $seconds. The database's named lock (GET_LOCK) is gone when its request ends, however it ends. A
	 * database without named locks (SQLite) answers nothing: then the lock is a row of the options table, whose name is
	 * there only once. A request that holds it already holds it once more.
	 */
	public static function hold( string $what, int $seconds ): bool {
		global $wpdb;
		$name = self::lock_name( $what );
		if ( isset( self::$held[ $name ] ) ) {
			++self::$held[ $name ][1];
			return true;
		}
		$got = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $seconds ) );
		if ( '1' === $got ) {
			self::$held[ $name ] = array( 'mysql', 1 );
			return true;
		}
		if ( '0' === $got || ! self::row_lock( $name, $seconds ) ) {
			return false;
		}
		self::$held[ $name ] = array( 'row', 1 );
		return true;
	}

	public static function let_go( string $what ): void {
		global $wpdb;
		$name = self::lock_name( $what );
		if ( ! isset( self::$held[ $name ] ) || --self::$held[ $name ][1] > 0 ) {
			return;
		}
		$how = self::$held[ $name ][0];
		unset( self::$held[ $name ] );
		if ( 'mysql' === $how ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		} else {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		}
	}

	/** Named locks are the whole database server's, which can hold many sites, and take 64 letters at most. */
	private static function lock_name( string $what ): string {
		global $wpdb;
		return 'zic_lock_' . md5( ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $what );
	}

	/** Tried at once, then every tenth of a second. A row that is too old was left behind: it goes, if it is still that row. */
	private static function row_lock( string $name, int $seconds ): bool {
		global $wpdb;
		$until = microtime( true ) + max( 0, $seconds );
		do {
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) ) ) {
				return true;
			}
			$since = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null !== $since && time() - (int) $since > self::LOCK_STALE ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, (string) $since ) );
				continue;
			}
			usleep( 100000 );
		} while ( microtime( true ) < $until );
		return false;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$t_inv   = $wpdb->prefix . 'zic_invoices';
		$t_pay   = $wpdb->prefix . 'zic_payments';
		$t_wh    = $wpdb->prefix . 'zic_webhook_events';

		dbDelta(
			"CREATE TABLE {$t_inv} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			token VARCHAR(64) NOT NULL,
			client_name VARCHAR(191) NOT NULL,
			client_email VARCHAR(191) NOT NULL,
			description TEXT NOT NULL,
			amount_cents BIGINT(20) NOT NULL DEFAULT 0,
			refunded_cents BIGINT(20) NOT NULL DEFAULT 0,
			currency VARCHAR(8) NOT NULL DEFAULT 'usd',
			freshbooks_invoice_id VARCHAR(64) DEFAULT NULL,
			status VARCHAR(32) NOT NULL DEFAULT 'pending',
			payment_intent_id VARCHAR(191) DEFAULT NULL,
			created_at DATETIME NOT NULL,
			paid_at DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY token (token)
		) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$t_pay} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			invoice_id BIGINT(20) UNSIGNED NOT NULL,
			payment_intent_id VARCHAR(191) NOT NULL,
			amount_cents BIGINT(20) NOT NULL,
			refunded_cents BIGINT(20) NOT NULL DEFAULT 0,
			application_fee_cents BIGINT(20) NOT NULL DEFAULT 0,
			currency VARCHAR(8) NOT NULL,
			status VARCHAR(32) NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY pi (payment_intent_id)
		) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$t_wh} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			stripe_event_id VARCHAR(191) NOT NULL,
			type VARCHAR(128) NOT NULL,
			payload LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY evt (stripe_event_id)
		) {$charset};"
		);
	}

	/**
	 * A site that had 1.x or 2.1 kept payments of currencies without a smaller unit (yen, won), and of those with three
	 * digits (dinars), as the card service counts them. Every amount here is in hundredths of a unit (ZIC_Money), so those
	 * are converted, once.
	 */
	public static function payments_to_hundredths(): void {
		global $wpdb;
		if ( ! add_option( 'zic_payments_in_hundredths', gmdate( 'Y-m-d H:i:s' ), '', false ) ) {
			return;   // done, or being done by another request
		}
		$t_pay = $wpdb->prefix . 'zic_payments';
		foreach ( array( 0 => '%s = %s * 100', 3 => '%s = ROUND(%s / 10)' ) as $digits => $sum ) {
			$codes = array_map( 'strtolower', array_keys( ZIC_Stripe::DIGITS, $digits, true ) );
			$set   = array_map( static function ( $c ) use ( $sum ) {
				return sprintf( $sum, $c, $c );
			}, array( 'amount_cents', 'refunded_cents', 'application_fee_cents' ) );
			$wpdb->query( "UPDATE {$t_pay} SET " . implode( ', ', $set ) . " WHERE LOWER(currency) IN ('" . implode( "', '", $codes ) . "')" ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table's fixed name, three fixed columns and the codes of a constant
		}
	}

	/**
	 * The same for one payment out of a Company Data file of an earlier version: it comes in after this site's own were
	 * done, and the note above says nothing about it.
	 */
	public static function payment_from_earlier( array $row ): array {
		$digits = ZIC_Stripe::DIGITS[ strtoupper( (string) ( $row['currency'] ?? '' ) ) ] ?? 2;
		foreach ( 2 === $digits ? array() : array( 'amount_cents', 'refunded_cents', 'application_fee_cents' ) as $c ) {
			if ( isset( $row[ $c ] ) && is_numeric( $row[ $c ] ) ) {
				$row[ $c ] = 0 === $digits ? (int) $row[ $c ] * 100 : (int) round( (int) $row[ $c ] / 10 );
			}
		}
		return $row;
	}

	/**
	 * Retained platform fees on succeeded payments since $ts, net of any
	 * proportional refunds: hundredths by currency ( 'gbp' => 125 ). Empty on a
	 * fresh install; nothing is recorded while the platform fee is off.
	 *
	 * @return array<string,int>
	 */
	public static function platform_fees_since( $ts ): array {
		global $wpdb;
		$t_pay = $wpdb->prefix . 'zic_payments';
		$dt    = gmdate( 'Y-m-d H:i:s', (int) $ts );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT amount_cents, refunded_cents, application_fee_cents, currency FROM {$t_pay} WHERE created_at >= %s AND status = 'succeeded'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t_pay is $wpdb->prefix plus a fixed name
				$dt
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$amt         = max( 1, (int) $r['amount_cents'] );
			$net_amt     = max( 0, $amt - (int) $r['refunded_cents'] );
			$cur         = strtolower( (string) $r['currency'] );
			$out[ $cur ] = ( $out[ $cur ] ?? 0 ) + (int) round( ( (int) $r['application_fee_cents'] ) * ( $net_amt / $amt ) );
		}
		return $out;
	}

	/** The payments of these invoices, oldest first: invoice id => rows. Asked in portions: a host can refuse a very long statement. */
	public static function payments_for( array $invoice_ids ): array {
		global $wpdb;
		$out   = array();
		$t_pay = $wpdb->prefix . 'zic_payments';
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $invoice_ids ) ) ) ), 1000 ) as $ids ) {
			$rows = $wpdb->get_results( "SELECT * FROM {$t_pay} WHERE status = 'succeeded' AND invoice_id IN ( " . implode( ', ', $ids ) . ' ) ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table's fixed name and whole numbers cast above
			foreach ( (array) $rows as $r ) {
				$out[ (int) $r['invoice_id'] ][] = $r;
			}
		}
		return $out;
	}

	/** One invoice of this app (a pay link) as it stands now, or null. */
	public static function invoice( $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zic_invoices WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $r ) ? $r : null;
	}

	/** The one a pay page's address names, or null. */
	public static function invoice_by_token( $token ): ?array {
		global $wpdb;
		$r = is_string( $token ) && '' !== $token ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zic_invoices WHERE token = %s", $token ), ARRAY_A ) : null;
		return is_array( $r ) ? $r : null;
	}

	/**
	 * The pay links of one invoice of the billing system, the oldest first; null when they could not be read. $id is
	 * FreshBooks' own id of it, or a number as it was typed; $number the number printed on it: some links have only that.
	 */
	public static function links_of( string $id, string $number = '' ): ?array {
		global $wpdb;
		$bare = ltrim( $number, '# 0' );
		$as   = array( $id, $number, $bare );
		if ( '' !== $bare ) {
			$as[] = '#' . $bare;
			$as[] = str_pad( $bare, 7, '0', STR_PAD_LEFT );
		}
		$as = array_values( array_unique( array_filter( $as, 'strlen' ) ) );
		if ( ! $as ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zic_invoices WHERE freshbooks_invoice_id IN (" . implode( ', ', array_fill( 0, count( $as ), '%s' ) ) . ') ORDER BY id', $as ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one placeholder for each value
		return '' === (string) $wpdb->last_error ? (array) $rows : null;
	}

	/** The invoices more than one payment came in for. */
	public static function paid_more_than_once(): array {
		global $wpdb;
		return (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}zic_invoices WHERE id IN (SELECT invoice_id FROM {$wpdb->prefix}zic_payments WHERE status = 'succeeded' GROUP BY invoice_id HAVING COUNT(*) > 1) ORDER BY id", ARRAY_A );
	}

	/** A stored UTC time as people here read it: "Dec 26, 2026", or with the clock. */
	public static function when( $utc, bool $clock = false ): string {
		$f = $clock ? 'M j, Y g:i a' : 'M j, Y';
		$t = strtotime( (string) $utc . ' UTC' );
		return false === $t ? '' : (string) wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( $f ) : $f, $t );
	}

	public static function all_invoices_for_export() {
		global $wpdb;
		$t_inv = $wpdb->prefix . 'zic_invoices';
		return $wpdb->get_results( "SELECT * FROM {$t_inv} ORDER BY id DESC", ARRAY_A );
	}

	public static function recent_webhook_events( $limit = 100 ) {
		global $wpdb;
		$t_wh = $wpdb->prefix . 'zic_webhook_events';
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t_wh} ORDER BY id DESC LIMIT %d", (int) $limit ),
			ARRAY_A
		);
	}
}
