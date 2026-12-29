<?php
/**
 * ZEST_Invoice_Numbers - the number the next invoice made on this site gets.
 *
 *   nothing set   the next whole number, from 1001 (or from the `start` the business gave)
 *   a template    option zest_invoice_number { template: "{YYYY}-{NNNN}", start: 1 } (Zorderz -> Settings, or an Identity
 *                 Pack's document-conventions.yml, estimate.invoice_number). {YYYY} {YY} {MM} are the day it is made on;
 *                 {N}, {NN} ... {NNNNNNNN} count, with zeros in front to that many digits. The count begins again at
 *                 `start` with each new year or month the template names.
 *
 * A number that is on an invoice is never changed: the template only says what the next one is.
 *
 * Two people at once never get the same: a number is taken in one step of the database (a row of wp_options with the
 * number's own name can be made once), and one that already stands on an invoice is passed over. The row is given back once
 * the invoice holds the number itself (done()).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Invoice_Numbers {

	const OPTION = 'zest_invoice_number';
	/** The highest number used in each series, once a template is set: series => number. */
	const SERIES = 'zest_invoice_series';
	/** The next whole number, without a template. */
	const NEXT   = 'zest_invoice_next';
	/** A taken number's row: this, then a hash of the number. Older than CLAIM_S it is nobody's any more. */
	const CLAIM   = '_zest_invno_';
	const CLAIM_S = 3600;

	const COUNT = '/\{(N{1,8})\}/';

	/* ------------------------------------------------------------------ the template */

	/**
	 * A template and its start as typed or as a pack gives them: { template, start } (template '' for the plain numbers,
	 * start 0 when none is given), or null when it cannot be read. A template has up to 40 characters: one place that counts,
	 * the date's parts, and letters, digits, - / . _ # or a space beside them.
	 */
	public static function clean( $v ): ?array {
		$v = is_array( $v ) ? $v : array( 'template' => $v );
		$t = is_scalar( $v['template'] ?? null ) ? trim( (string) $v['template'] ) : '';
		$s = is_scalar( $v['start'] ?? null ) ? trim( (string) $v['start'] ) : '';
		if ( 1 !== preg_match( '/^\d{0,8}\z/', $s ) ) {
			return null;
		}
		if ( '' === $t ) {
			return array( 'template' => '', 'start' => (int) $s );
		}
		$bare = (string) preg_replace( array( '/\{(?:YYYY|YY|MM)\}/', self::COUNT ), '', $t );
		if ( strlen( $t ) > 40 || 1 !== preg_match_all( self::COUNT, $t ) || 1 !== preg_match( '#^[A-Za-z0-9/._\# -]*\z#', $bare ) ) {
			return null;
		}
		return array( 'template' => $t, 'start' => (int) $s );
	}

	/** The business's template: { template, start }; template '' while there is none. */
	public static function setting(): array {
		$s = self::clean( get_option( self::OPTION, array() ) );
		return null !== $s ? $s : array( 'template' => '', 'start' => 0 );
	}

	/** The template with its date filled in, for this day (Y-m-d): the series a number counts in. */
	private static function series( string $template, string $day ): string {
		return strtr( $template, array( '{YYYY}' => substr( $day, 0, 4 ), '{YY}' => substr( $day, 2, 2 ), '{MM}' => substr( $day, 5, 2 ) ) );
	}

	/** A series' number $n: "2026-0007". */
	public static function write( string $series, int $n ): string {
		return (string) preg_replace_callback( self::COUNT, static function ( $m ) use ( $n ) {
			return str_pad( (string) $n, strlen( $m[1] ), '0', STR_PAD_LEFT );
		}, $series );
	}

	/** Which number of this series a written one is, or null when it is another's. */
	public static function read( string $series, string $number ): ?int {
		$p = preg_split( self::COUNT, $series );
		if ( 2 !== count( $p ) || 1 !== preg_match( '/^' . preg_quote( $p[0], '/' ) . '(\d{1,9})' . preg_quote( $p[1], '/' ) . '\z/', $number, $m ) ) {
			return null;
		}
		return (int) $m[1];
	}

	/* ------------------------------------------------------------------ the next number */

	private static function today(): string {
		return function_exists( 'current_time' ) ? (string) current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	}

	/** Did this business ever number its invoices by a template? Then only plain numbers count for the plain series. */
	private static function mixed(): bool {
		return '' !== self::setting()['template'] || (bool) get_option( self::SERIES, array() );
	}

	/** The first number that could be next, before anybody has taken it: [ the series ('' for the plain numbers), the number ]. */
	private static function from(): array {
		global $wpdb;
		$t   = ZEST_DB::invoices_table();
		$set = self::setting();
		if ( '' === $set['template'] ) {
			$only = self::mixed() ? " WHERE invoice_number REGEXP '^[0-9]+$'" : '';
			$max  = (int) $wpdb->get_var( "SELECT MAX(CAST(invoice_number AS UNSIGNED)) FROM {$t}{$only}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::invoices_table()); $only one of two fixed texts
			return array( '', max( (int) get_option( self::NEXT, 0 ), $max + 1, $set['start'] > 0 ? $set['start'] : 1001 ) );
		}
		$series = self::series( $set['template'], self::today() );
		$used   = get_option( self::SERIES, array() );
		$high   = is_array( $used ) ? (int) ( $used[ $series ] ?? 0 ) : 0;
		$parts  = (array) preg_split( self::COUNT, $series );
		$rows   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT invoice_number FROM {$t} WHERE invoice_number LIKE %s", $wpdb->esc_like( (string) $parts[0] ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::invoices_table())
		foreach ( $rows as $no ) {
			$high = max( $high, (int) self::read( $series, (string) $no ) );
		}
		return array( $series, max( 1, $set['start'], $high + 1 ) );
	}

	/** What the next invoice would be called now, for the settings screen. Nothing is taken. */
	public static function would_be(): string {
		list( $series, $n ) = self::from();
		return '' === $series ? (string) $n : self::write( $series, $n );
	}

	/** Takes the next number: nobody else gets it. Its invoice says done() once it holds it. */
	public static function take(): string {
		global $wpdb;
		$t                  = ZEST_DB::invoices_table();
		list( $series, $n ) = self::from();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( self::CLAIM ) . '%', time() - self::CLAIM_S ) );
		for ( $try = 0; $try < 500; $try++, $n++ ) {
			$number = '' === $series ? (string) $n : self::write( $series, $n );
			$got    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::CLAIM . md5( $number ), (string) time() ) );
			if ( 0 === $got ) {
				continue;   // someone took it this moment
			}
			// taken here; an invoice that got it before that is seen now
			if ( null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE invoice_number = %s LIMIT 1", $number ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::invoices_table())
				break;
			}
			self::give_back( $number );
		}
		if ( '' === $series ) {
			update_option( self::NEXT, $n + 1, false );
		}
		return $number;
	}

	/** An invoice holds this number now (or, $made false, none came of it): the row that kept it goes, and its series is that far. */
	public static function done( string $number, bool $made = true ): void {
		$set = self::setting();
		if ( $made && '' !== $set['template'] ) {
			$series = self::series( $set['template'], self::today() );
			$n      = self::read( $series, $number );
			$used   = get_option( self::SERIES, array() );
			$used   = is_array( $used ) ? $used : array();
			if ( null !== $n && $n > (int) ( $used[ $series ] ?? 0 ) ) {
				$used[ $series ] = $n;
				update_option( self::SERIES, array_slice( $used, -60, null, true ), false );
			}
		}
		self::give_back( $number );
	}

	private static function give_back( string $number ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::CLAIM . md5( $number ) ) );
	}
}
