<?php
/**
 * ZANA_Project_Route — "Where does the job on Oak Street stand?", "PRJ-2026-0042": answered by the Jobs app, without a
 * model.
 *
 * The words are read here, the answer is the app's: its read verb jobs.project_lookup decides which Projects this person
 * may open, which one is meant, and what it says about it (never the shared device; pseudonyms in Privacy View). A code
 * typed is answered whatever the app says, a refusal too. A name or an address the app finds no Project for goes on to the
 * rest of the chat, which may know it as a customer.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Project_Route {

	const VERB = 'jobs.project_lookup';

	/** What is asked of the message to be done, not told: never a question about where a Project stands. */
	const DOING = '/\b(?:change|move|assign|hand|book|schedule (?:it|the|a)|reschedule|e-?mail|write|draft|send|add|note|attach|delete|cancel (?:it|the)|close (?:it|the)|open (?:it|the)|create|make|invoice (?:it|the)|bill)\b/iu';

	/** Words that are no customer and no address. */
	const NOBODY = 'my|our|your|all|any|every|each|this|that|these|those|it|them|a|an|new|next|last|current|open|which|what|how|many|invoices?|estimates?|quotes?|jobs?|projects?|work|order|orders|lead|leads|company|business|sales|today|tomorrow|week|month|year';

	/**
	 * What a message asks a Project for: { words, code: is it the Project's code } or null. The whole message must be that
	 * question.
	 */
	public static function detect( string $message ): ?array {
		$m = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( array( "\u{2019}", "\u{2018}" ), "'", $message ) ), " \t?.!" );
		if ( '' === $m || strlen( $m ) > 160 ) {
			return null;
		}
		$prefix = function_exists( 'apply_filters' ) ? (string) apply_filters( 'zdz_project_code_prefix', 'PRJ' ) : 'PRJ';
		$code   = '(?:' . ( '' !== $prefix ? preg_quote( $prefix, '/' ) : 'PRJ' ) . '|[A-Z]{2,6})-\d{2,4}-\d{2,8}';
		if ( preg_match_all( '/(?<![\p{L}\p{N}-])' . $code . '(?![\p{L}\p{N}-])/iu', $m, $c ) && 1 === count( $c[0] ) && ! preg_match( self::DOING, $m ) && str_word_count( $m ) <= 14 ) {
			return array( 'words' => strtoupper( $c[0][0] ), 'code' => true );
		}
		if ( preg_match( self::DOING, $m ) ) {
			return null;
		}
		$lead = '(?:(?:please |can you |could you )?(?:tell me |show me |check )?)';
		$work = '(?:job|project|work|install|installation|repair)';
		$ways = array(
			$lead . 'where (?:does|do|is|are|\'s) (?:the |our )?' . $work . ' (?:for|at|on|with|of) (.+?)(?: (?:stand|at|now|up to|standing))*',
			$lead . 'where (?:does|do|is|are) (?:the )?(.+?)(?:\'s)? ' . $work . ' (?:stand|at|now|up to|standing)(?: (?:at|now|right now))*',
			$lead . 'how(?: is|\'s| are) (?:the )?' . $work . ' (?:for|at|on|with) (.+?) (?:going|coming along|doing|looking|progressing)',
			$lead . 'how(?: is|\'s| are) (?:the )?(.+?)(?:\'s)? ' . $work . ' (?:going|coming along|doing|looking|progressing)',
			$lead . '(?:what(?: is|\'s) )?(?:the )?(?:status|state|progress|stage) (?:of|on|for) (?:the )?(.+?)(?:\'s)? ' . $work,
			$lead . '(?:what(?: is|\'s) )?(?:the )?(?:status|state|progress|stage) (?:of|on|for) (?:the )?' . $work . ' (?:for|at|on|with|of) (.+?)',
			$lead . '(?:is|has) (?:the )?(.+?)(?:\'s)? ' . $work . ' (?:been )?(?:done|finished|complete|completed|scheduled|started|booked)(?: yet| already)?',
			$lead . '(?:is|has) (?:the )?' . $work . ' (?:for|at|on) (.+?) (?:been )?(?:done|finished|complete|completed|scheduled|started|booked)(?: yet| already)?',
		);
		foreach ( $ways as $w ) {
			if ( preg_match( '/^' . $w . '$/iu', $m, $x ) ) {
				$words = trim( (string) preg_replace( '/^(?:the|mr|mrs|ms) /iu', '', trim( $x[1], " '" ) ) );
				if ( mb_strlen( $words ) < 3 || preg_match( '/^(?:' . self::NOBODY . ')\b/iu', $words ) || str_word_count( $words ) > 7 ) {
					return null;
				}
				return array( 'words' => $words, 'code' => false );
			}
		}
		return null;
	}

	/** The answer, or null (no such question, or a name the app knows no Project for). */
	public static function route( int $uid, string $message ): ?string {
		$d = $uid > 0 && class_exists( 'ZANA_App_Reads' ) ? self::detect( $message ) : null;
		if ( null === $d ) {
			return null;
		}
		$r   = ZANA_App_Reads::ask( self::VERB, array( 'query' => $d['words'] ), $uid );
		$how = ZANA_App_Reads::outcome( $r );
		$say = trim( (string) ( $r['message'] ?? '' ) );
		if ( 'answered' === $how || ( 'clarify' === $how && ( $d['code'] || (int) ( $r['found'] ?? 0 ) > 0 ) ) ) {
			return $say . "\n\n_" . sprintf( /* translators: %s: the app an answer came from */ __( 'From %s.', 'zorderz' ), __( 'Projects', 'zorderz' ) ) . '_';
		}
		if ( ! $d['code'] ) {
			return null;
		}
		if ( 'denied' === $how ) {
			return '' !== $say ? $say : __( 'Projects isn\'t available on your account.', 'zorderz' );
		}
		return 'verb_unknown' === ( $r['error'] ?? '' ) ? null : __( 'I couldn\'t check Projects just now. Ask again in a minute, or open Projects.', 'zorderz' );
	}
}
