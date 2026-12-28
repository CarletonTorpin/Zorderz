<?php
/**
 * ZANA_Survey_Block — how the satisfaction surveys and reviews went, for a question about them: the Surveys app's counts
 * for the dates it names (its read verb survey.counts; this month when it names none), with the newest reviews when it
 * asks what customers wrote. The app decides who may be told what; the block goes to the model as fenced data.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Survey_Block {

	const VERB = 'survey.counts';

	/** Injected in tests: callable( args ) => the verb's answer. */
	public static $invoke = null;

	public static function init(): void {
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 19, 4 );
	}

	/** Is a question about surveys or reviews: { reviews: does it ask what they say } or null. */
	public static function asked( string $question ): ?array {
		$m = ZANA_Ledger_Answers::norm( $question );
		if ( '' === $m || strlen( $m ) > 1000 ) {
			return null;
		}
		$rev = preg_match( '/\b(?:google|yelp|online|customer|customers\'|recent|latest|newest|last|new|our|good|bad|star|how many|number of) (?:\w+ ){0,2}?reviews?\b|\breviews? (?:left|did|have|has|were|was|came|come|from|this|last|in|we|say|about us)\b/', $m );
		if ( ! $rev && ! preg_match( '/\b(?:satisfaction|customer|follow-?up)? ?surveys?\b|\bsatisfied customers\b|\bhow satisfied\b/', $m ) ) {
			return null;
		}
		if ( preg_match( '/\b(?:leave|take|exclude|remove|send|create|make|write) (?:\w+ ){0,8}?(?:surveys?|reviews?)\b/', $m ) ) {
			return null;   // something to do, not to know
		}
		return array( 'reviews' => (bool) ( $rev && preg_match( '/\b(?:recent|latest|newest|last|say|said|saying|wrote|written|read|show|list|which|who|what)\b/', $m ) ) );
	}

	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data = is_array( $data ) ? $data : array();
		$uid  = (int) $user_id;
		$a    = self::asked( (string) $message );
		if ( null === $a || ! empty( $context['signals']['web'] ) || $uid <= 0 || ( function_exists( 'get_current_user_id' ) && (int) get_current_user_id() !== $uid ) ) {
			return $data;   // the verb answers the signed-in person, so nobody else is served
		}
		try {
			$ps = ZANA_Ledger_Answers::periods_named( (string) $message );
			if ( null === $ps ) {
				return $data;
			}
			$out = array();
			foreach ( $ps ? array_slice( $ps, 0, 3 ) : array( null ) as $p ) {
				$args = ( null === $p ? array() : array( 'from' => $p[0], 'to' => $p[1] ) ) + ( $a['reviews'] ? array( 'reviews' => 5 ) : array() );
				$r    = is_callable( self::$invoke ) ? call_user_func( self::$invoke, $args )
					: ( class_exists( 'ZDZ_Capabilities' ) && ZDZ_Capabilities::get( self::VERB ) ? ZDZ_Capabilities::invoke( self::VERB, $args ) : array() );
				if ( ! empty( $r['success'] ) && empty( $r['denied'] ) && '' !== trim( (string) ( $r['message'] ?? '' ) ) ) {
					$out[] = trim( (string) preg_replace( '/[⟦⟧]/u', '', (string) $r['message'] ) );
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the survey figures failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return $data;
		}
		if ( ! $out ) {
			return $data;
		}
		$data['text'] = trim( (string) ( $data['text'] ?? '' ) . "\n\n=== SURVEYS AND REVIEWS ===\nCustomers, each counted once. No score is kept: never give an average rating.\n" . implode( "\n\n", $out ) . "\n=== END OF SURVEYS AND REVIEWS ===" );
		return $data;
	}
}
