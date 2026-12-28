<?php
/**
 * ZNOTE_Pack - the business's own words for reminders said in the ask bar, on top of the plain ones Notes knows.
 *
 *   voice.yml
 *     notes:
 *       crew_words: [gardeners, night team]    # who "everyone on the job" is here: "remind the gardeners to ..."
 *       places:     [the nursery, Example Mart] # where people go that is never a job: "next time I'm at Example Mart"
 *
 * Kept in the option znote_words; each a plain word or short phrase, anything else refused by name. Core ships none: the
 * words every trade shares (crew, team, shop, store, supplier ...) are in ZNOTE_Remind, the business's own names come
 * from its Business Profile and its trade's words for things from catalog.yml vocabulary.things. The filter znote_words
 * may change the lists. Previewed, applied and put back exactly by the Identity Pack.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Pack {

	const OPTION = 'znote_words';
	const PATH   = 'notes';
	const LISTS  = array( 'crew_words', 'places' );
	const MOST   = 40;

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['notes-words'] = ZDZ_Identity_Pack::option_consumer( __( 'Notes', 'zorderz' ), 'voice', array( self::PATH ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	/** One word or short phrase in lower case, without a "the" in front; '' for anything else, so a word can never change a pattern. */
	public static function clean( $w ): string {
		if ( ! is_string( $w ) ) {
			return '';
		}
		$w = strtolower( trim( (string) preg_replace( '/\s+/', ' ', $w ) ) );
		$w = (string) preg_replace( '/^the /', '', $w );
		return preg_match( '/\A[a-z0-9][a-z0-9 \'-]{1,30}\z/', $w ) ? $w : '';
	}

	/** The business's list ('crew_words' or 'places'), cleaned. */
	public static function words( string $list ): array {
		$all = get_option( self::OPTION, array() );
		$all = apply_filters( self::OPTION, is_array( $all ) ? $all : array() );
		$out = array();
		foreach ( is_array( $all ) && is_array( $all[ $list ] ?? null ) ? $all[ $list ] : array() as $w ) {
			$w = self::clean( $w );
			if ( '' !== $w ) {
				$out[ 'w' . $w ] = $w;
			}
		}
		return array_slice( array_values( $out ), 0, self::MOST );
	}

	/** voice.yml notes: { crew_words, places }, checked as they are read. A list left out keeps what is stored. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data[ self::PATH ] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => self::PATH, 'why' => __( 'Give the lists as crew_words and places.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, self::PATH, $raw, self::LISTS );
		foreach ( self::LISTS as $list ) {
			if ( ! array_key_exists( $list, $raw ) ) {
				continue;
			}
			$path  = self::PATH . '.' . $list;
			$given = ZDZ_Identity_Pack::as_list( $raw[ $list ] );
			if ( count( $given ) > self::MOST ) {
				$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( /* translators: %d: a number */ __( 'At most %d words.', 'zorderz' ), self::MOST ) );
				continue;
			}
			$ok = array();
			foreach ( $given as $w ) {
				$c = self::clean( $w );
				if ( '' === $c ) {
					$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( /* translators: %s: what the pack wrote */ __( '"%s" is not a plain word or short phrase (letters, digits, spaces, hyphens; 2 to 31 characters).', 'zorderz' ), is_scalar( $w ) ? (string) $w : gettype( $w ) ) );
				} elseif ( ! in_array( $c, $ok, true ) ) {
					$ok[] = $c;
				}
			}
			if ( $ok || ! $given ) {
				ZDZ_Identity_Pack::plan_key( $plan, $path, self::OPTION, $list, $ok );
			}
		}
		return $plan;
	}
}
