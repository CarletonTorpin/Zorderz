<?php
/**
 * Zorderz Surveys — which of the paid invoices a batch looks at first, when there are more of them than it takes.
 *
 * In list order a batch is whatever was paid last: often one salesperson's week in one town. With the spreading on
 * (ZSV_Settings::spread()) every next customer is the one that adds most to those already in: a salesperson who is not
 * in yet, then a town, then a kind of work. A larger job goes before a smaller one, and a word a person gave (a town, a
 * street's name, an item, a salesperson) before all of it. Between equals the list decides, so the newest go first.
 *
 * It works on what the invoice itself says: nobody is looked up to be passed over.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Choice {

	/** What each thing is worth. The word outweighs the rest together. */
	const SALES = 10;
	const TOWN  = 5;
	const KIND  = 3;
	const LARGE = 2;
	const WORD  = 25;

	/** An older job of a customer who has a newer one in the list: after everybody else (ZSV_Batch::by_their_newest()). */
	const LAST = -1000;

	private static function lower( $s ): string {
		$s = trim( (string) $s );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** Is there anything to choose by? Without it a batch goes by the list. */
	public static function is_on( string $word ): bool {
		return '' !== trim( $word ) || ZSV_Settings::spread() || ZSV_Settings::large_job() > 0;
	}

	/**
	 * What a choice is made by, of one normalized invoice.
	 *
	 * @return array{s:string,t:string,k:string,p:int} Salesperson, town, kind of work; the points that never change.
	 */
	public static function traits( array $inv, string $word ): array {
		$large = ZSV_Settings::large_job();
		$sales = (string) ( $inv['salesperson_code'] ?? '' );
		$p     = $large > 0 && (float) ( $inv['amount'] ?? 0 ) >= $large ? self::LARGE : 0;
		if ( '' !== trim( $word ) && self::has_word( $inv, $word ) ) {
			$p += self::WORD;
		}
		$on = ZSV_Settings::spread();
		return array(
			's' => $on ? self::lower( $sales ) : '',
			't' => $on ? self::lower( $inv['city'] ?? '' ) : '',
			'k' => $on ? self::lower( $inv['category'] ?? '' ) : '',
			'p' => $p,
		);
	}

	/** Is the word in the customer's town, name, company, mail domain or work, or is it the salesperson's code? Pure. */
	public static function has_word( array $inv, string $word ): bool {
		$word = self::lower( $word );
		if ( '' === $word ) {
			return false;
		}
		$email = (string) ( $inv['email'] ?? '' );
		$hay   = array( $inv['city'] ?? '', ( $inv['first_name'] ?? '' ) . ' ' . ( $inv['last_name'] ?? '' ), $inv['organization'] ?? '', $inv['work_description'] ?? '', false !== strrpos( $email, '@' ) ? substr( $email, strrpos( $email, '@' ) + 1 ) : '' );
		foreach ( $hay as $h ) {
			if ( false !== strpos( self::lower( $h ), $word ) ) {
				return true;
			}
		}
		return self::lower( $inv['salesperson_code'] ?? '' ) === $word || self::lower( $inv['salesperson_name'] ?? '' ) === $word;
	}

	/** Remember what a customer who was taken brings: the next one with the same adds less. */
	public static function took( array &$seen, array $traits ): void {
		foreach ( array( 's', 't', 'k' ) as $x ) {
			if ( '' !== ( $traits[ $x ] ?? '' ) ) {
				$seen[ $x ][ $traits[ $x ] ] = 1;
			}
		}
	}

	/**
	 * The place in $order, from $at on, of the invoice that is worth most now.
	 *
	 * @param int[]   $order  Invoice numbers in the order they are looked at.
	 * @param array[] $items  The invoices, each with its `_t` (traits()).
	 */
	public static function next( array $order, int $at, array $items, array $seen ): int {
		$worth = array( 's' => self::SALES, 't' => self::TOWN, 'k' => self::KIND );
		$best  = -1;
		$place = $at;
		for ( $i = $at, $n = count( $order ); $i < $n; $i++ ) {
			$t     = $items[ $order[ $i ] ]['_t'] ?? array();
			$score = (int) ( $t['p'] ?? 0 );
			foreach ( $worth as $x => $points ) {
				if ( '' !== ( $t[ $x ] ?? '' ) && empty( $seen[ $x ][ $t[ $x ] ] ) ) {
					$score += $points;
				}
			}
			if ( $score > $best ) {
				$best  = $score;
				$place = $i;
			}
		}
		return $place;
	}

	/* ── the salesperson on an invoice ──────────────────────────── */

	/** @var array<string,string>|null Letters => name, of the people on the roster; letters two people share are left out. */
	private static $roster = null;

	/** Read the roster again (tests, and a long-running worker). */
	public static function forget(): void {
		self::$roster = null;
	}

	private static function roster(): array {
		if ( null !== self::$roster ) {
			return self::$roster;
		}
		$had = array();
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			foreach ( (array) ZDZ_Party::selectable_people( array( 'include_self' => true ) ) as $p ) {
				$c = strtoupper( trim( (string) ( $p['initials'] ?? '' ) ) );
				if ( strlen( $c ) >= 2 ) {
					$had[ $c ][] = (string) ( $p['name'] ?? '' );
				}
			}
		}
		$not          = class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'reserved_tokens' ) ? ZDZ_Doc_Conventions::reserved_tokens() : array();
		self::$roster = array();
		foreach ( $had as $c => $names ) {
			if ( 1 === count( $names ) && ! in_array( $c, $not, true ) ) {   // a place's code is never a person's
				self::$roster[ (string) $c ] = $names[0];
			}
		}
		return self::$roster;
	}

	/**
	 * Whose job an invoice is, by the letters written on it: those in brackets ("(AE)", "(AE/JS)": the first), else the
	 * only ones that stand there by themselves in capitals. '' when nobody's are there, or it is not clear whose.
	 *
	 * @param array $raw The billing system's invoice: its notes, its terms, and its lines.
	 */
	public static function salesperson_on( array $raw ): string {
		$roster = self::roster();
		if ( ! $roster ) {
			return '';
		}
		$text = array( $raw['notes'] ?? '', $raw['terms'] ?? '' );
		foreach ( is_array( $raw['lines'] ?? null ) ? $raw['lines'] : array() as $l ) {
			$text[] = $l['name'] ?? '';
			$text[] = $l['description'] ?? '';
		}
		$text = implode( "\n", array_filter( $text, 'is_string' ) );
		// Letters and nothing else: "(at the door)" is no code.
		if ( preg_match_all( '/\(\s*([A-Za-z]{2,4}(?:\s*(?:[\/&,+]|\band\b)\s*[A-Za-z]{2,4})*)\s*\)/', $text, $m ) ) {
			foreach ( $m[1] as $group ) {
				$codes = class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'parse_initials' )
					? ZDZ_Doc_Conventions::parse_initials( $group )
					: (array) preg_split( '/\s*(?:[\/&,+]|\band\b)\s*/i', strtoupper( trim( $group ) ) );
				foreach ( $codes as $c ) {
					if ( isset( $roster[ $c ] ) ) {
						return (string) $c;
					}
				}
			}
		}
		preg_match_all( '/(?<![A-Za-z0-9])[A-Z]{2,4}(?![A-Za-z0-9])/', (string) preg_replace( '/\([^)]*\)/', ' ', $text ), $m );
		$alone = array_values( array_intersect( array_unique( $m[0] ), array_map( 'strval', array_keys( $roster ) ) ) );
		return 1 === count( $alone ) ? $alone[0] : '';
	}
}
