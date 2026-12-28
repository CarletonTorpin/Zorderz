<?php
/**
 * Zorderz Prep: "the Ai was not shown everything", kept for the office.
 *
 * To keep a name, a place or a number private, a line of a job's notes may be held back from the Ai that reads them
 * (ZPREP_AI). Whoever opens the job makes that reading, and it may be somebody in the shop, who is not told. So each reading
 * leaves, on the job's card for a manager: how many lines, numbers and words were held back, and when. It stays until a
 * manager marks it read, and comes back when what is held back changes.
 *
 * Kept: counts, a keyed fingerprint of the sentence, and who read it when. Never a word of a note.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Match_Notices {

	/** job ('lead:12', 'est:1001') => { lines, numbers, words, mark, at, read_mark, read_by, read_at }. */
	const OPT       = 'zprep_ai_notices';
	const MAX       = 400;
	const KEEP_DAYS = 120;

	/** The names a job goes by. A document number that is not plainly one (a list of them, odd characters) is left out, never squeezed into another job's. */
	private static function keys( int $lead_id, array $numbers ): array {
		$keys = $lead_id > 0 ? array( 'lead:' . $lead_id ) : array();
		foreach ( $numbers as $n ) {
			$n = is_scalar( $n ) ? trim( (string) $n ) : '';
			if ( preg_match( '/\A[A-Za-z0-9\-]{1,40}\z/', $n ) ) {
				$keys[] = 'est:' . $n;
			}
		}
		return array_values( array_unique( $keys ) );
	}

	private static function all(): array {
		$all = get_option( self::OPT, array() );
		return array_filter( is_array( $all ) ? $all : array(), static function ( $e ) { return is_array( $e ) && '' !== (string) ( $e['mark'] ?? '' ); } );
	}

	/** The sentence's fingerprint: keyed, so a short line cannot be guessed from it, and blind to the numbers of the codes in it, which may differ from one reading to the next. */
	private static function mark( string $sentence ): string {
		$text = preg_replace( '/\[[^\]\n]{1,40}\]/u', '[x]', $sentence );
		return hash_hmac( 'sha1', is_string( $text ) ? $text : $sentence, 'zprep-notice|' . ( function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : '' ) );
	}

	/**
	 * Keep what one reading held back, or take the job's notice away when it held back nothing.
	 *
	 * @param array $numbers   the document numbers the job goes by.
	 * @param array $said      the reader's summary: check (the sentence; '' when nothing was held back), withheld, hidden, words.
	 * @param bool  $may_clear a reading that held back nothing takes the notice away only when this is true (a manager's own
	 *                         reading): what somebody else's browser sends may add a notice, never remove one.
	 */
	public static function put( int $lead_id, array $numbers, array $said, int $now, bool $may_clear = false ): void {
		$keys = self::keys( $lead_id, $numbers );
		if ( ! $keys ) {
			return;
		}
		$all      = self::all();
		$was      = $all;
		$sentence = trim( (string) ( $said['check'] ?? '' ) );
		if ( '' === $sentence ) {
			if ( ! $may_clear ) {
				return;
			}
			$gone = array_filter( array_map( static function ( $k ) use ( $all ) { return (string) ( $all[ $k ]['mark'] ?? '' ); }, $keys ), 'strlen' );
			// The same notice under the job's other names (its lead, its estimate, its invoice) goes with it.
			$all = array_filter( $all, static function ( $e ) use ( $gone ) { return ! in_array( (string) $e['mark'], $gone, true ); } );
		} else {
			$mark = self::mark( $sentence );
			foreach ( $keys as $k ) {
				$old       = $all[ $k ] ?? array();
				$all[ $k ] = array(
					'lines'     => max( 0, (int) ( $said['withheld'] ?? 0 ) ),
					'numbers'   => max( 0, (int) ( $said['hidden'] ?? 0 ) ),
					'words'     => max( 0, (int) ( $said['words'] ?? 0 ) ),
					'mark'      => $mark,
					'at'        => (string) ( $old['mark'] ?? '' ) === $mark ? (int) $old['at'] : $now,
					'read_mark' => (string) ( $old['read_mark'] ?? '' ),
					'read_by'   => (int) ( $old['read_by'] ?? 0 ),
					'read_at'   => (int) ( $old['read_at'] ?? 0 ),
				);
			}
			$all = array_filter( $all, static function ( $e ) use ( $now ) { return (int) $e['at'] >= $now - self::KEEP_DAYS * DAY_IN_SECONDS; } );
			if ( count( $all ) > self::MAX ) {
				uasort( $all, static function ( $a, $b ) { return (int) $b['at'] <=> (int) $a['at']; } );
				$all = array_slice( $all, 0, self::MAX, true );
			}
		}
		if ( $all !== $was ) {
			update_option( self::OPT, $all, false );
		}
	}

	/** The notice a card still carries for a manager: { mark, at, say }, or null (none, or this very one was read). */
	public static function for_card( array $job ): ?array {
		$all = self::all();
		if ( ! $all ) {
			return null;
		}
		foreach ( self::keys( (int) ( $job['lead_id'] ?? 0 ), array( $job['estimate_number'] ?? '', $job['invoice_number'] ?? '' ) ) as $k ) {
			$e = $all[ $k ] ?? null;
			if ( ! $e ) {
				continue;
			}
			if ( $e['mark'] === $e['read_mark'] ) {
				return null;
			}
			$parts = array();
			if ( (int) $e['lines'] > 0 ) {
				/* translators: %d: how many lines. */
				$parts[] = sprintf( _n( '%d line that may change a row', '%d lines that may change a row', (int) $e['lines'], 'zorderz' ), (int) $e['lines'] );
			}
			if ( (int) $e['numbers'] > 0 ) {
				/* translators: %d: how many numbers. */
				$parts[] = sprintf( _n( '%d number on a measurement line', '%d numbers on measurement lines', (int) $e['numbers'], 'zorderz' ), (int) $e['numbers'] );
			}
			if ( (int) $e['words'] > 0 ) {
				/* translators: %d: how many words. */
				$parts[] = sprintf( _n( '%d word for a piece', '%d words for a piece', (int) $e['words'], 'zorderz' ), (int) $e['words'] );
			}
			return array(
				'mark' => (string) $e['mark'],
				'at'   => function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', (int) $e['at'] ) : gmdate( 'Y-m-d', (int) $e['at'] ),
				/* translators: %s: what was held back ("2 lines that may change a row"). */
				'say'  => sprintf( __( 'When this job\'s notes were last read, the Ai was not shown %s, to keep a name, a place or a number private. Open the job: they are listed above its rows. Check the rows against them, then mark this read.', 'zorderz' ), $parts ? implode( ', ', $parts ) : __( 'part of them', 'zorderz' ) ),
			);
		}
		return null;
	}

	/** A manager has read it. It stands until what is held back changes. False: that notice is no longer the one kept. */
	public static function read( int $lead_id, array $numbers, string $mark, int $uid, int $now ): bool {
		$all = self::all();
		$hit = false;
		foreach ( self::keys( $lead_id, $numbers ) as $k ) {
			$hit = $hit || ( '' !== $mark && (string) ( $all[ $k ]['mark'] ?? '' ) === $mark );
		}
		if ( ! $hit ) {
			return false;
		}
		foreach ( $all as $k => $e ) {
			if ( (string) $e['mark'] === $mark ) { // under every name the job goes by, so it cannot linger under one
				$all[ $k ] = array_merge( $e, array( 'read_mark' => $mark, 'read_by' => $uid, 'read_at' => $now ) );
			}
		}
		update_option( self::OPT, $all, false );
		return true;
	}
}
