<?php
/**
 * ZEST_Changes - the list "Changes" on an estimate is the whole story: whoever changed it, by whichever road, each change stands
 * in it once, with who and when.
 *
 * "Edit lines" on a document of the billing system writes its history before the document (ZEST_Billing_View::save_locked()).
 * Every other road comes here once the change is made: words in the chat or in the box on the estimate, lines that were read
 * and put on it, the deposit wording put right, lines of the business that come on with an approval, and everything on an
 * estimate that only this app has. All of it is in one table (zest_line_changes).
 *
 *   of( ... )              what a change did, as rows of that table
 *   keep( row, log, ... )  they are recorded; what comes back is the name of the save
 *   here( row, money )     the list of an estimate that the billing system does not have, or cannot be asked for now
 *
 * An estimate that only this app has goes by key(), and keeps it: its list is the same once the billing system has the estimate.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Changes {

	/** What the changes of an estimate stand under while it has no number of the billing system's; '' for none of this app's. */
	public static function key( ?array $row ): string {
		return (int) ( $row['id'] ?? 0 ) > 0 ? 'row:' . (int) $row['id'] : '';
	}

	/**
	 * What a change did: the lines, a note for the team, their order, the notes, and the reference.
	 *
	 * @param array $row the estimate as it was
	 * @param array $was the lines it took the place of, in this app's shape or the billing system's
	 * @param array $doc { line_items, notes?, reference? } as it was confirmed
	 */
	public static function of( array $row, array $was, array $doc ): array {
		$mine = json_decode( (string) ( $row['items_json'] ?? '' ), true );   // the sizes and the team's notes as this app has them: the billing system has none
		$mine = is_array( $mine ) ? $mine : array();
		$was  = ZEST_Line_Edits::own_shape( $was );
		$now  = array_values( array_filter( (array) ( $doc['line_items'] ?? array() ), 'is_array' ) );
		$log  = ZEST_Line_Edits::changed( ZEST_Sizes::keep( $was, $mine, array( 'dimensions' ) ), $now );
		foreach ( ZEST_Chat_Lines::also( ZEST_Sizes::keep( $was, $mine, array( 'notes' ) ), $now ) as $words ) {
			$log[] = array( 'line_no' => 0, 'type' => 'also', 'field' => '', 'before' => '', 'after' => $words );
		}
		$there = '' !== (string) ( $row['billing_doc_id'] ?? '' );
		$notes = array( trim( (string) ( $row['notes'] ?? '' ) ), trim( (string) ( $doc['notes'] ?? ( $row['notes'] ?? '' ) ) ) );
		if ( $notes[0] !== $notes[1] && null !== ZEST_FreshBooks::notes_added( $notes[1], $notes[0], $notes[0] ) ) {
			$log[] = self::words( 'notes', $notes[0], $notes[1] );
		}
		$ref = array( trim( (string) ( $row['reference'] ?? '' ) ), trim( (string) ( $doc['reference'] ?? ( $row['reference'] ?? '' ) ) ) );
		if ( ! $there && $ref[0] !== $ref[1] ) {   // (a change of the lines does not write it in the billing system)
			$log[] = self::words( 'reference', $ref[0], $ref[1] );
		}
		return $log;
	}

	/** One change of the words beside the lines: 'notes', 'reference', or 'terms'. */
	public static function words( string $which, string $was, string $now ): array {
		return array( 'line_no' => 0, 'type' => 'words', 'field' => $which, 'before' => $was, 'after' => $now );
	}

	/** Does it change a line? The CRM hears of those. */
	public static function of_lines( array $log ): bool {
		return (bool) array_filter( $log, static function ( $r ) { return ! in_array( $r['type'], array( 'words', 'also' ), true ); } );
	}

	/**
	 * A change is made: it is in the history. $state 'unsure': the billing system gave no answer, and it stands in the list once
	 * the change is found there (ZEST_Lost_Answer, by $batch).
	 *
	 * @return string its save's name, '' when there was nothing to record
	 */
	public static function keep( array $row, array $log, int $uid, string $reason = '', string $batch = '', string $state = 'saved' ): string {
		$id = '' !== (string) ( $row['billing_doc_id'] ?? '' ) ? (string) $row['billing_doc_id'] : self::key( $row );
		if ( ! $log || '' === $id || ZEST_Access::is_pv_test( $row ) ) {
			return '';
		}
		$batch = '' !== $batch ? $batch : bin2hex( random_bytes( 16 ) );
		$by    = $uid > 0 && class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::initials_of( $uid ) : '';
		if ( ! ZEST_Billing_View::log( $batch, 'estimate', $id, (string) ( $row['billing_doc_num'] ?? '' ), $uid, $by, $log, $reason ) ) {
			error_log( 'Zorderz Estimates: a change to estimate row ' . (int) ( $row['id'] ?? 0 ) . ' was made, and its history could not be recorded.' );
			return '';
		}
		ZEST_Billing_View::mark( $batch, $state, 'saved' === $state );
		return $batch;
	}

	/** The list for its sheet, as ZEST_Billing_View::changes_of() gives it. $money: this person sees prices. */
	public static function here( array $row, bool $money ): array {
		$id = (string) ( $row['billing_doc_id'] ?? '' );
		return array( 'kind' => 'estimate', 'id' => $id, 'history' => ZEST_Billing_View::history( 'estimate', '' !== $id ? $id : self::key( $row ), $money, self::key( $row ) ), 'outside' => null, 'untold' => 0 );
	}
}
