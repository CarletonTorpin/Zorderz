<?php
/**
 * ZEST_Estimate_Engine: what somebody typed, said, or wrote by hand, as a priced estimate.
 *
 * WHAT THE AI IS TOLD is put together here for each call, and only here:
 *
 *   - the business's name and its trade      ZDZ_Business_Profile
 *   - its catalog, other words and sizes     ZDZ_Item_Engine (ZEST_Catalog)
 *   - its price book's families              ZEST_Price_Book_Lines
 *   - its people's short codes               ZDZ_Party (key `initials`, case-insensitive)
 *   - the places it works in                 the filter `zdz_locality_lexicon`
 *   - its own rules                          the filter `zdz_estimate_rules`
 *   - which side something is on             ZEST_Side_Notes
 *   - whether sizes are the team's alone     ZEST_Sizes
 *
 * What a business has not filled in is left out. How it writes its paperwork
 * (ZDZ_Doc_Conventions) is applied to the answer, not asked of the Ai.
 *
 * The Ai returns a draft. Prices, what is in scope and the conventions are settled here on
 * the server afterwards, and nothing is saved or sent on its word.
 *
 * Passes: parse (text) · two passes for a photo (write down, then read) · change an
 * estimate · read an existing document · one retry for an answer that was not JSON.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-typed-estimate.php';   // typed words, taken apart without an Ai
require_once __DIR__ . '/class-zest-any-words.php';        // and those of somebody in a hurry, made ready for it
require_once __DIR__ . '/class-zest-typed-address.php';    // the address in the middle of them
require_once __DIR__ . '/class-zest-typed-sums.php';       // and what it costs, however it was said
require_once __DIR__ . '/class-zest-typed-run.php';        // also in one breath, without a comma
require_once __DIR__ . '/class-zest-typed-whose.php';      // and whose it is, where the address stands right behind them
require_once __DIR__ . '/class-zest-greeting.php';         // what they are called in "Hi ...,"
require_once __DIR__ . '/class-zest-deposit-limit.php';    // how much of it may be asked before the work
require_once __DIR__ . '/class-zest-customer-words.php';   // and a customer's own message
require_once __DIR__ . '/class-zest-own-prices.php';       // and what they wrote before, said again in other words
require_once __DIR__ . '/class-zest-typed-parts.php';      // and where not every thing has its price
require_once __DIR__ . '/class-zest-added-measurements.php';
require_once __DIR__ . '/class-zest-price-book-lines.php';
require_once __DIR__ . '/class-zest-sizes.php';            // what was measured, kept apart from the words
require_once __DIR__ . '/class-zest-making.php';           // what the business says about how an estimate is made
require_once __DIR__ . '/class-zest-chat-lines.php';       // the numbers of a change, read once

class ZEST_Estimate_Engine {

	/** @var ZEST_AI_Provider */
	private $ai;

	public function __construct( $ai = null ) {
		if ( $ai instanceof ZEST_AI_Provider ) {
			$this->ai = $ai;
		} else {
			// the platform's Ai router where it is set up, else the chat gateway (ZEST_Router_Client::provider)
			$this->ai = class_exists( 'ZEST_Router_Client' ) ? ZEST_Router_Client::provider() : new ZEST_Poe_Client();
		}
	}

	public function ai(): ZEST_AI_Provider {
		return $this->ai;
	}

	/* ============================================================== *
	 *  PARSE (text)
	 * ============================================================== */

	/**
	 * Parse typed/dictated text into a structured estimate.
	 *
	 * @param string $input
	 * @param array  $context { is_operator_mode:bool, is_new_estimate:bool, user_id:int }
	 * @return array{ ok:bool, estimate:array, rejected:array, warnings:array, error:string }
	 */
	public function parse( string $input, array $context = array() ): array {
		$out = array( 'ok' => false, 'estimate' => array(), 'rejected' => array(), 'warnings' => array(), 'error' => '' );
		/**
		 * The words of a parse before anything reads them (gate codes are sealed and cut here, ZEST_Sealed).
		 *
		 * @param string $input What the salesperson typed or said.
		 */
		$input = trim( (string) apply_filters( 'zest_parse_input', $input ) );
		if ( '' === $input ) {
			$out['error'] = __( 'There is nothing to read.', 'zorderz' );
			return $out;
		}
		if ( ! $this->ai->is_configured() ) {
			// No Ai gateway connected: build the estimate deterministically from the Item Engine
			// catalog (aliases + pricing schemes) so Estimates works with no external service.
			return $this->parse_catalog( $input, $context );
		}

		$messages = array(
			array( 'role' => 'system', 'content' => $this->build_parse_prompt( $context ) ),
			array( 'role' => 'user', 'content' => $input ),
		);
		$res = $this->ai->complete( $messages, array( 'role' => 'parse', 'temperature' => 0.0, 'extra' => array( 'thinking_budget' => 8192 ) ) );
		if ( empty( $res['ok'] ) ) {
			$out['error'] = $res['error'] ?: __( 'It could not be read. Try again.', 'zorderz' );
			return $out;
		}
		$data = $this->ai->parse_json( $res['text'] );
		if ( ! is_array( $data ) ) {
			// Rejection-retry: one bounded retry asking for strict JSON.
			$data = $this->rejection_retry( $messages, $res['text'] );
		}
		if ( ! is_array( $data ) ) {
			$out['error'] = __( 'The Ai answered, but not with an estimate. Read it again, or say it in other words.', 'zorderz' );
			return $out;
		}

		$context['input_text'] = $input; // so the conflict guard scans the raw stream
		$estimate = $this->post_process( $data, $context );
		$out['ok']           = true;
		$out['estimate']     = $estimate['estimate'] + array( 'input_text' => $input );   // what it was made from stays with it
		$out['rejected']     = $estimate['rejected'];
		$out['warnings']     = $estimate['warnings'];
		$out['needs_review'] = ! empty( $estimate['needs_review'] );
		return $out;
	}

	/** The same, never by the Ai: for a screen that waits for the answer and asks for no estimate (ZEST_Usual::read_person()). */
	public function plain( string $input, array $context = array() ): array {
		$input = trim( (string) apply_filters( 'zest_parse_input', $input ) );
		return '' === $input ? array( 'estimate' => array(), 'rejected' => array() ) : $this->parse_catalog( $input, $context );
	}

	/**
	 * Deterministic, Ai-free parse (ZEST_Typed_Estimate): the customer's lines, and item phrases, each matched against
	 * the Item Engine catalog (longest-alias-wins) and priced from the item's pricing scheme. A price typed on a phrase counts
	 * instead, and makes a line of its own of something the catalog does not have. What is not on the
	 * estimate is returned as 'rejected', in the person's own words, with the reason. Used when no Ai gateway is
	 * connected, so an estimate can still be built from the catalog alone, or without one.
	 */
	private function parse_catalog( string $input, array $context = array() ): array {
		$out      = array( 'ok' => false, 'estimate' => array(), 'rejected' => array(), 'warnings' => array(), 'error' => '' );
		$items    = array();
		$sized    = array();
		$each     = array();
		$within   = array();
		$all      = array();
		$unread   = array();
		$second   = array();
		$unknown  = __( 'Not in your price list.', 'zorderz' );
		$any      = empty( $context['measure'] ) && class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ? ZEST_Any_Words::ready( $input ) : null;   // one person: whatever was typed comes to something to look at
		$is_item  = static function ( string $words ) use ( $any ): string {
			$is = ZEST_Catalog::match( $words );
			return is_array( $is ) && ! ( $any && ZEST_Own_Prices::own( $is ) ) ? (string) ( $is['id'] ?? 'item' ) : '';   // what they wrote before is known below (ZEST_Own_Prices), once it is clear what is work and who it is for
		};
		$typed    = $any && ! $any['message']
			? ZEST_Typed_Parts::read( $any, $is_item, array( 'ZEST_Catalog', 'units_of' ), (int) ( $context['user_id'] ?? 0 ) )
			: ZEST_Typed_Estimate::read( $any ? $any['text'] : $input, $is_item, array( 'ZEST_Catalog', 'units_of' ), empty( $context['measure'] ) );
		$rejected = array_map( static function ( string $words ) use ( $unknown ): array {
			return array( 'text' => $words, 'reason' => $unknown );
		}, $typed['left'] );
		if ( $any ) {
			$typed    = self::whose_words( $typed, $any );
			$rejected = array();
			$typed    = self::known_again( $typed, (int) ( $context['user_id'] ?? 0 ) );
		}
		foreach ( array_values( $typed['phrases'] ) as $n => $p ) {
			$own  = $any ? ZEST_Own_Prices::said( $p ) : null;   // what they wrote before, said again
			$item = $own ? $own['item'] : ZEST_Catalog::match( $p['words'] );
			$item = is_array( $item ) && 'all' !== $p['one'] ? $item : null;   // one price for several things is a line of its own
			$item = $any && $item && ! $own && ZEST_Own_Prices::own( $item ) ? null : $item;   // "paint door frame" is no "Door"
			$item = $any && null === $p['price'] && 1 === preg_match( '/' . ZEST_Any_Words::FREE . '\s*\z/iu', $p['words'] ) ? null : $item;   // "2 hinges included": not at the price of the list
			if ( $item && ! $own && null !== $p['price'] && ! empty( $item['attributes']['own_words'] ) && class_exists( 'ZDZ_Setup' ) && ! ZDZ_Setup::says_only( $p['words'], $item ) ) {
				$item = null;   // a price remembered for "Door" does not make "door trim repair $80" a door
			}
			$p    = $any ? self::taken_as_it_is( $p ) : $p;
			if ( $own && $item ) {
				$p = array( 'words' => '' !== $own['name'] ? $own['name'] : (string) $item['display_name'], 'qty' => $own['qty'], 'sized' => false ) + $p;
			}
			$why  = self::left_out( $p, null !== $item );
			if ( $why && $any && empty( $why['is_discount'] ) && ! $p['off'] ) {
				$known = '' === $typed['customer']['name'] && ! $p['money'] && ZEST_Any_Words::may_be_a_name( $p['text'] ) ? ZEST_Usual::customer_called( $p['text'], (int) ( $context['user_id'] ?? 0 ) ) : '';
				if ( '' === $known && '' === $typed['customer']['name'] && ! $p['money'] && count( $typed['phrases'] ) > 1 && ( ZEST_Typed_Whose::surely( $p['text'] ) || ( $n > 0 && ( '' === $typed['customer']['street'] || '' !== $typed['customer']['city'] ) && 1 === preg_match( '/,[ \t]*\p{Lu}[\pL\'\x{2019}\-]+\z/u', $input ) && ZEST_Typed_Whose::is_meant( $p['text'], true ) ) ) ) {   // "..., Adeyemi": no phone writes a capital letter there by itself
					$known = ZEST_Any_Words::as_a_name( trim( $p['text'] ) );
				}
				if ( '' !== $known ) {
					$typed['customer']['name'] = $known;   // somebody they wrote to before, or one the lists know: "mow the lawn 45, mike"
				} elseif ( '' === $typed['customer']['name'] && ! $p['money'] && count( $typed['phrases'] ) > 1 && ZEST_Any_Words::may_be_a_name( $p['text'] ) && ! ZEST_Typed_Whose::just_a_thing( $p['text'] ) ) {
					$rejected[] = array( 'text' => $p['text'], 'reason' => __( 'Is this the customer, or work without a price?', 'zorderz' ), 'maybe_name' => true );
				} else {
					$items[] = self::to_be_priced( $p, '' === $typed['customer']['name'] );
				}
				continue;
			}
			if ( $why && $any && ! empty( $why['is_discount'] ) ) {   // one person decides alone what comes off
				$items[] = self::off( $p['words'], $why['unit_price'] );
				continue;
			}
			if ( $why ) {
				$rejected[] = array( 'text' => $p['text'] ) + $why;
				continue;
			}
			$line = array(
				'description' => $item && ( ! $own || '' === $own['name'] ) ? (string) ( $item['display_name'] ?? $p['words'] ) : self::as_a_name( $p['words'] ),
				'item_id'     => $item ? (string) ( $item['id'] ?? '' ) : '',
				'quantity'    => floor( $p['qty'] ) === $p['qty'] ? (int) $p['qty'] : $p['qty'],
				'unit_price'  => $p['price'],
			);
			$size = ZEST_Sizes::team_only() ? implode( ', ', ZEST_Sizes::in_words( $p['words'] ) ) : '';
			if ( '' !== $size ) {
				$line['dimensions'] = $size;
			} elseif ( $p['sized'] && $item ) {
				$line['sub_description'] = $p['words'];   // the item's own name does not say how large
			}
			if ( null === $line['unit_price'] ) {
				// the price of one: the line's total is that times its quantity
				$line['unit_price'] = (float) ( ZEST_Catalog::resolve_price( $line['item_id'], array( 'qty' => 1 ) + ( '' !== $size ? ZEST_Catalog::size_ctx( $line, $line['item_id'] ) : array() ) )['amount'] ?? 0 );
			} else {
				$line['typed'] = $p['price'];
				if ( $any && $item && ( $p['each'] || 1.0 === (float) $p['qty'] ) && abs( $p['price'] - (float) ( ZEST_Catalog::resolve_price( $line['item_id'], array( 'qty' => 1 ) )['amount'] ?? $p['price'] ) ) >= 0.005 ) {
					$line['own_price'] = true;   // not what the list says: the page offers to keep it from now on
				}
				if ( $p['qty'] > 1 && ! $p['each'] ) {
					$each[] = $p['text'];
				}
			}
			if ( $p['inside'] && ! ( $any && $p['each'] ) ) {   // "2 faucets 180 each": nothing to wonder about
				$within[] = $p['text'];
			}
			// A number in the words that is no count so far. With a typed price that does not say "each", the price is for all of it, and
			// that is told ("hang 2 shelves $45"); else the number was not used: of an item, or with a price for each one.
			if ( ! $p['sized'] && ZEST_Typed_Estimate::has_unread_number( $p['words'], $item ? $line['description'] : '', $item ? ZEST_Catalog::units_of( $p['words'] ) : array() ) ) {
				if ( null !== $p['price'] && ! $p['each'] && 1.0 === $p['qty'] && 'all' !== $p['one'] ) {
					$all[] = $p['text'];
				} elseif ( $item || $p['each'] ) {
					$unread[] = $p['text'];
				}
			}
			if ( $item && self::names_another( $p['words'], $line['item_id'] ) ) {
				$second[] = $p['text'];
			}
			if ( $p['sized'] && empty( $p['plain'] ) ) {
				$sized[] = $p['words'];
			}
			if ( $own && $item && '' !== $own['ask'] ) {
				$line['how_many'] = $own['ask'];   // "labor", and the list knows what an hour costs
			}
			$items[] = $line;
		}
		if ( $any && $any['off'] > 0 && $items ) {
			$sum = 0.0;
			foreach ( $items as $li ) {
				$sum = (float) ( $li['unit_price'] ?? 0 ) > 0 || ! empty( $li['is_discount'] ) ? $sum + round( (float) $li['quantity'] * (float) $li['unit_price'], 2 ) : -1.0e12;   // a line still waits for its price
			}
			$part       = self::plain_number( $any['off'] ) . '%';
			$rejected[] = $sum <= 0 ? array(
				/* translators: %s: a percentage, "10%" */
				'text'   => sprintf( __( '%s off', 'zorderz' ), $part ),
				'reason' => __( 'It comes off once every line has its price: type it as an amount then, like "discount 20".', 'zorderz' ),
			) : null;
			$rejected   = array_values( array_filter( $rejected ) );
			if ( $sum > 0 ) {
				/* translators: %s: a percentage, "10%" */
				$items[] = self::off( sprintf( __( 'Discount %s', 'zorderz' ), $part ), -round( $sum * $any['off'] / 100, 2 ) );
			}
		}
		if ( $any && ! $items ) {   // nothing but who it is for, a price, or what was said about money: one line to fill in
			$items = array_map( static function ( string $w ): array { return self::to_be_priced( ZEST_Typed_Estimate::phrase( $w ), false ); }, ZEST_Any_Words::work( $rejected ? '' : $any['text'], $typed['customer']['name'] ) );
		}
		if ( empty( $items ) ) {
			$bare = '' === $typed['customer']['street'] ? array_filter( array_map( array( __CLASS__, 'without_a_sign' ), (array) preg_split( '/[\r\n;]+|,(?!\d)/', $input ) ) ) : array();
			if ( $bare && ! array_filter( array_column( $rejected, 'reason' ), static function ( $r ) use ( $unknown ) { return $unknown !== $r; } ) ) {
				$rejected = array_values( $bare );   // a first line like "mirror 180" reads like words about the customer
			}
			$like = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( 120, 0 ) : '$120';
			$gone = implode( ' ', array_map( static function ( $r ) {
				/* translators: 1: what the person typed, 2: a sentence that says what is missing there */
				return sprintf( __( '"%1$s": %2$s', 'zorderz' ), $r['text'], $r['reason'] );
			}, array_filter( $rejected, static function ( $r ) use ( $unknown ) { return $unknown !== $r['reason']; } ) ) );
			$out['error'] = '' !== $gone ? $gone : ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'is_empty' ) && ZDZ_Item_Engine::is_empty()
				/* translators: %s: an amount of money */
				? sprintf( __( 'Your price list is empty. Type a price after each thing, like "fix the stairs %s".', 'zorderz' ), $like )
				/* translators: %s: an amount of money */
				: sprintf( __( 'Nothing here is in your price list. Name things as they are called there, or type a price after each, like "fix the stairs %s".', 'zorderz' ), $like ) );
			$out['rejected'] = $rejected;
			return $out;
		}
		$packed       = ZEST_Price_Book_Lines::packages( $items );
		$items        = $any ? self::without_a_sum( $packed['items'] ) : $packed['items'];
		$inside       = ZEST_Price_Book_Lines::in_the_price( $items );   // their price is in the one of a whole job
		$bare         = array();
		$unused       = array();
		foreach ( $items as $k => $li ) {
			if ( isset( $li['typed'] ) ) {
				if ( in_array( $k, $inside, true ) && abs( (float) ( $li['pb']['unit'] ?? 0 ) - (float) $li['typed'] ) >= 0.005 ) {
					$unused[] = $li['description'];
				}
				unset( $items[ $k ]['typed'] );
				if ( '' === (string) ( $li['item_id'] ?? '' ) && empty( $li['pb'] ) ) {
					$items[ $k ]['own_price'] = true;   // the person's own words and price: "Remember these prices" may offer it (new.js)
				}
			} elseif ( (float) ( $li['unit_price'] ?? 0 ) <= 0 && ! in_array( $k, $inside, true ) && ! $any ) {
				$bare[] = $li['description'];
			}
		}
		if ( $any && count( $items ) > 1 && array_filter( $items, static function ( array $li ): bool { return (float) ( $li['unit_price'] ?? 0 ) > 0; } ) ) {
			$free  = '/' . ZEST_Any_Words::FREE . '\s*\z/iu';
			$items = array_map( static function ( array $li ) use ( $free ): array {
				if ( (float) ( $li['unit_price'] ?? 0 ) > 0 || ! empty( $li['is_discount'] ) || 1 !== preg_match( $free, (string) $li['description'] ) ) {
					return $li;
				}
				unset( $li['own_price'], $li['maybe_name'] );   // "haul away the old gate included": nobody is asked what it costs
				return array( 'description' => (string) preg_replace( $free, '', (string) $li['description'] ), 'unit_price' => 0.0, 'included' => true, 'sub_description' => __( 'Included', 'zorderz' ) ) + $li;
			}, $items );
		}
		if ( $any && $any['rate'] ) {
			$items = array_map( static function ( array $li ) use ( $any ): array {
				$ask = empty( $li['pb'] ) && 1.0 === (float) $li['quantity'] ? $any['rate'][ mb_strtolower( (string) $li['description'] ) ] ?? '' : '';
				return '' !== $ask ? $li + array( 'how_many' => $ask ) : $li;   // "labor 60/hr": the page asks how many hours
			}, $items );
		}
		if ( $any && $any['message'] ) {
			$items = array_map( static function ( array $li ): array { return ! empty( $li['own_price'] ) ? $li + array( 'said' => true ) : $li; }, $items );   // the customer's words: nothing for the price list, unless somebody puts them in their own
		}
		$who          = $typed['customer'];
		$who['email'] = ZEST_FreshBooks::clean_email( $who['email'] );
		$out['ok']       = true;
		$out['estimate'] = array(
			'customer'       => $who,
			'customer_name'  => $who['name'],
			'customer_email' => $who['email'],
			'line_items'     => $items,
			'reference'      => '',
			'notes'          => '',
			'input_text'     => $input,
		);
		$listed = array_filter( array_column( $items, 'item_id' ), 'strlen' );   // a first estimate has nothing from a price list yet
		$say    = array( ! empty( $context['measure'] ) ? __( 'Read without Ai. Check every size and count.', 'zorderz' ) : ( $listed ? __( 'Read from your price list, without Ai. Check the quantities and the prices.', 'zorderz' ) : __( 'Read without Ai. Check the quantities and the prices.', 'zorderz' ) ) );
		if ( $any ) {
			$say = array();   // it stands there to be looked at, and says so itself
			if ( $any['priced'] ) {
				/* translators: %s: what the person typed */
				$say[] = sprintf( __( 'The number at the end is read as the price: %s.', 'zorderz' ), implode( '; ', $any['priced'] ) );
			}
			if ( $any['rest'] ) {
				$rest = implode( ' ', $any['rest'] );
				/* translators: %s: words of a customer's message that name no work */
				$say[] = sprintf( __( 'Also in the message: "%s"', 'zorderz' ), mb_strlen( $rest ) > 200 ? rtrim( mb_substr( $rest, 0, 200 ) ) . '…' : $rest );
			}
			if ( $any['tax'] ) {
				$out['tax_typed'] = $any['tax'];
			}
			if ( $any['at'] ) {
				$each = array_merge( $each, $any['at'] );
			}
			if ( $any['total'] > 0 ) {
				$sum = array_sum( array_map( static function ( array $li ): float { return round( (float) $li['quantity'] * (float) ( $li['unit_price'] ?? 0 ), 2 ); }, $items ) );
				if ( abs( $sum - $any['total'] ) >= 0.01 && abs( $sum * ( 1 + (float) ( $any['tax']['percent'] ?? 0 ) / 100 ) - $any['total'] ) >= 0.015 ) {
					$money = static function ( float $v ): string { return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( $v, floor( $v ) === $v ? 0 : 2 ) : '$' . $v; };
					/* translators: 1: the total that was typed, "$260", 2: what the lines come to, "$250" */
					$say[] = sprintf( __( 'You typed a total of %1$s. The lines come to %2$s.', 'zorderz' ), $money( $any['total'] ), $money( $sum ) );
				}
			}
			if ( $any['deposit'] ) {
				$sum = 0.0;
				foreach ( $items as $li ) {
					$sum += round( (float) $li['quantity'] * (float) ( $li['unit_price'] ?? 0 ), 2 );
				}
				$at  = array( 'customer_state' => $who['state'], 'customer_street' => $who['street'], 'customer_city' => $who['city'], 'customer_zip' => $who['zip'] );
				$its = class_exists( 'ZEST_Deposit_Check' ) ? ZEST_Deposit_Check::region( $at ) : '';
				$ask = ZEST_Deposit_Limit::typed( $any['deposit'], (int) round( max( 0.0, $sum ) * 100 ), $its );
				$out['estimate']['notes'] = $ask['sentence'];
				$out['deposit_typed']     = $ask['sentence'];   // it stands under the total
				if ( '' !== $ask['cut'] ) {
					/* translators: 1: what was typed, "$100", 2: a sentence that says the limit */
					$say[] = sprintf( __( 'You typed %1$s. %2$s', 'zorderz' ), $ask['cut'], ZEST_Deposit_Limit::at_most( $its ) );
				}
			}
		}
		if ( $any && false !== strpos( $input, ' sealed]' ) ) {
			$say[] = class_exists( 'ZDZ_Sealed' ) && ZDZ_Sealed::can_keep()
				? __( 'The code you typed is kept with this estimate, for you. Your customer does not see it.', 'zorderz' )
				: __( 'The code you typed was not kept: this site cannot lock it away yet. Write it down.', 'zorderz' );
		}
		if ( '' !== $typed['named'] ) {
			/* translators: %s: a name */
			$say[] = sprintf( __( 'Read as the customer: %s. If it is work, type a price after it.', 'zorderz' ), $typed['named'] );
		}
		if ( $sized && empty( $context['measure'] ) ) {
			/* translators: %s: what the person typed */
			$say[] = sprintf( __( 'Read as a size, so there is one of each: %s. For more than one, start with how many.', 'zorderz' ), implode( '; ', $sized ) );
		}
		if ( $each ) {
			/* translators: %s: what the person typed */
			$say[] = sprintf( __( 'The price is for each one, not for all of them: %s.', 'zorderz' ), implode( '; ', $each ) );
		}
		if ( $within ) {
			/* translators: %s: what the person typed */
			$say[] = sprintf( __( 'The number is read as how many: %s.', 'zorderz' ), implode( '; ', $within ) );
		}
		if ( $all ) {
			/* translators: %s: what the person typed */
			$say[] = sprintf( __( 'One price for all of it: %s. If it is for each one, type "each" after the price.', 'zorderz' ), implode( '; ', $all ) );
		}
		if ( $unused ) {
			/* translators: %s: names of items */
			$say[] = sprintf( __( 'The price you typed is not used for %s: it is part of a job at one price, worked out from its parts. Change that price instead.', 'zorderz' ), implode( '; ', $unused ) );
		}
		if ( $second ) {
			/* translators: %s: what the person typed */
			$say[] = sprintf( __( 'Only one thing was taken from each of these: %s. Put each thing on a line of its own.', 'zorderz' ), implode( '; ', $second ) );
		}
		if ( array_diff( $unread, $second ) && empty( $context['measure'] ) ) {
			/* translators: %s: what the person typed */
			$say[] = sprintf( __( 'A number here was not used: %s. Start with how many, like "3 shelves", and type a price with its currency sign.', 'zorderz' ), implode( '; ', array_diff( $unread, $second ) ) );
		}
		if ( $bare && empty( $context['measure'] ) ) {
			/* translators: %s: names of items */
			$say[] = sprintf( __( 'No price in your price list: %s. Type one before you save.', 'zorderz' ), implode( '; ', array_unique( $bare ) ) );
		}
		$out['rejected'] = $rejected;
		$out['warnings'] = array_merge( $say, $packed['flags'], ZEST_Price_Book_Lines::alone_unsaid( $items, $input ), ZEST_Sizes::outside( $items ) );
		return $out;
	}

	/** "gate 200, latch 60, 260": a number at the end that is what the others come to is no thing of its own. */
	private static function without_a_sum( array $items ): array {
		$last = end( $items );
		if ( count( $items ) < 3 || '' !== trim( (string) $last['description'] ) || '' !== (string) ( $last['item_id'] ?? '' ) ) {
			return $items;
		}
		$rest = array_slice( $items, 0, -1 );
		$sum  = array_sum( array_map( static function ( array $li ): float { return round( (float) ( $li['quantity'] ?? 1 ) * (float) ( $li['unit_price'] ?? 0 ), 2 ); }, $rest ) );
		return abs( $sum - (float) ( $last['quantity'] ?? 1 ) * (float) ( $last['unit_price'] ?? 0 ) ) < 0.005 ? $rest : $items;
	}

	/** Money that comes off, as a line of its own: "Senior discount", or "Discount" where the words say no more than that. */
	private static function off( string $words, float $amount ): array {
		$words = trim( (string) preg_replace( '/\s+/u', ' ', $words ), " \t-.,:" );
		return array( 'description' => '' === $words || 1 === preg_match( '/\A(?:off|less|minus|discount(?:\s+of)?|credit)\z/iu', $words ) ? __( 'Discount', 'zorderz' ) : self::as_a_name( $words ), 'item_id' => '', 'quantity' => 1, 'unit_price' => $amount, 'is_discount' => true );
	}

	/** "10", "7.5", as the business writes a number. */
	private static function plain_number( float $n ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $n, floor( $n ) === $n ? 0 : 2 ) : (string) $n;
	}

	/** A line of one person's words that has no price yet, or a price and no words: what is missing is asked for beside it (new.js). */
	private static function to_be_priced( array $p, bool $nobody ): array {
		$words = 1 === preg_match( '/\pL/u', $p['words'] ) ? ( $p['money'] && null === $p['price'] ? $p['text'] : $p['words'] ) : '';
		$many  = null !== $p['qty'] && $p['qty'] >= 1 && floor( $p['qty'] ) === $p['qty'] && '' !== $words ? (int) $p['qty'] : ( $p['qty'] > 0 && 1 === preg_match( '/\(per (?:hour|day)\)\z/u', $words ) ? $p['qty'] : 1 );   // "labor 1.5 hours"
		return array( 'description' => self::as_a_name( $words ), 'item_id' => '', 'quantity' => $many, 'unit_price' => (float) $p['price'], 'own_price' => true )
			+ ( $nobody && ZEST_Any_Words::may_be_a_name( $words ) && ! ZEST_Typed_Whose::just_a_thing( $words ) ? array( 'maybe_name' => true ) : array() );
	}

	/** The customer as the words say it beside the boxes ("for Riley at 14 Elm St", "Thanks, Mike"), and what nobody else claimed as work. */
	private static function whose_words( array $typed, array $any ): array {
		$who = &$typed['customer'];
		if ( 1 === preg_match( '/\[[^\[\]]+\]/u', $who['name'] ) ) {   // a code that was put away is nobody's name
			array_unshift( $typed['left'], $who['name'] );
			$who['name'] = '';
		}
		if ( '' === $who['zip'] && ( '' !== $any['street'] || '' === $who['street'] ) ) {   // a town without a street is none: "[...], Mike"
			foreach ( array( 'city', 'state' ) as $k ) {
				if ( '' !== $who[ $k ] && ( '' !== $any['street'] || ( '' === $who['name'] && ZEST_Any_Words::may_be_a_name( $who[ $k ] ) && ! ( 'city' === $k && ZEST_Typed_Address::is_town( $who[ $k ] ) && ! ZEST_Typed_Whose::surely( $who[ $k ] ) ) ) || ( 'city' === $k && '' === $who['state'] && ! ZEST_Typed_Address::is_town( $who[ $k ] ) && ZEST_Typed_Whose::says_something( $who[ $k ] ) ) ) ) {
					$typed['left'][] = $who[ $k ];
					$who[ $k ]       = '';
				}
			}
		}
		if ( '' !== $who['street'] && '' === $who['zip'] && 1 !== preg_match( '/' . ( $any['message'] ? '' : '\A\d|' ) . '\b' . ZEST_Typed_Estimate::STREET . '\b/iu', $who['street'] ) ) {   // "cake 3 tier 250 pickup saturday, Jo": no street, and no town behind it
			foreach ( array( 'street', 'city', 'state' ) as $k ) {
				if ( '' !== $who[ $k ] ) {
					$typed['left'] = array_merge( $typed['left'], $any['message'] ? explode( ', ', $who[ $k ] ) : array( $who[ $k ] ) );
					$who[ $k ]     = '';
				}
			}
		}
		foreach ( array( 'street', 'city', 'state' ) as $k ) {   // "Morgan Example, fix fence": no town
			if ( '' !== $who[ $k ] && ZEST_Any_Words::is_work( $who[ $k ] ) && 1 !== preg_match( '/\d/', $who[ $k ] . $who['zip'] ) ) {
				$typed['left'][] = $who[ $k ];
				$who[ $k ]       = '';
			}
		}
		$name = $who['name'];
		$is   = ZEST_Typed_Estimate::reads_like_a_name( $name ) && ! ZEST_Any_Words::is_work( $name );
		$many = 2 < count( (array) preg_split( '/\s+/u', $name ) ) && '' === $who['email'] . $who['phone'] . $who['street'];
		if ( '' !== $name && ! $is && ( ZEST_Any_Words::is_work( $name ) || $many || '' !== $any['name'] || ( ! $typed['phrases'] && ! $typed['left'] ) ) ) {
			foreach ( array_reverse( $any['message'] ? explode( ', ', $name ) : array( $name ) ) as $words ) {
				array_unshift( $typed['phrases'], ZEST_Typed_Estimate::phrase( $words ) );   // "fix the gate" above "shelf 45", or alone: the work, and nobody's name
			}
			$who['name'] = '';
		}
		$who['name']   = ZEST_Any_Words::as_a_name( (string) preg_replace( '/(?<=\pL{3})\.\z/u', '', '' !== $any['name'] && ! $is ? $any['name'] : $who['name'] ) );
		if ( ! $any['sure'] && ! $any['message'] && '' === $who['name'] && '' !== $any['city'] && ZEST_Any_Words::may_be_a_name( $any['city'] ) ) {
			$typed['left'][] = $any['city'];   // "14 Elm St, Mike": the person says which
			$any['city']     = '';
		}
		if ( '' !== $any['city'] && '' === $any['state'] . $any['zip'] && ! $any['message'] && ! ZEST_Typed_Address::is_town( $any['city'] ) && ( ZEST_Any_Words::is_work( $any['city'] ) || ZEST_Typed_Whose::just_a_thing( $any['city'] ) ) ) {
			$typed['left'][] = $any['city'];   // "14 Elm St, materials"
			$any['city']     = '';
		}
		if ( '' !== $any['street'] && '' === $who['street'] ) {
			foreach ( array( 'street', 'city', 'state', 'zip' ) as $k ) {
				$who[ $k ] = '' !== $any[ $k ] ? $any[ $k ] : $who[ $k ];
			}
		}
		foreach ( $typed['left'] as $words ) {
			$typed['phrases'][] = ZEST_Typed_Estimate::phrase( $words );
		}
		$typed['left'] = array();
		$last          = 0;
		$at            = array_map( static function ( array $p ) use ( $any, &$last ): int {
			$i    = strpos( $any['text'], (string) $p['text'] );
			$last = false === $i ? $last : $i;
			return $last;   // one that stands there in other words comes behind the one before it
		}, $typed['phrases'] );
		array_multisort( $at, array_keys( $at ), $typed['phrases'] );   // in the order they were written
		return $typed;
	}

	/** "Mow lawn trim hedge Riley Reed", without a comma and without a price: two things that they wrote before, and whose it is. */
	private static function known_again( array $typed, int $uid ): array {
		$all = array();
		foreach ( $typed['phrases'] as $p ) {
			$is = ZEST_Own_Prices::apart( $p, '' !== $typed['customer']['name'] ? null : static function ( string $words ) use ( $uid ): string {
				$known = ZEST_Usual::customer_called( $words, $uid );
				return '' !== $known ? $known : ( ZEST_Typed_Whose::surely( $words ) ? ZEST_Any_Words::as_a_name( $words ) : '' );
			} );
			$all                       = array_merge( $all, $is['things'] ? array_map( array( 'ZEST_Typed_Estimate', 'phrase' ), $is['things'] ) : array( $p ) );
			$typed['customer']['name'] = '' !== $is['name'] ? $is['name'] : $typed['customer']['name'];
		}
		$typed['phrases'] = $all;
		return $typed;
	}

	/** One person's words are not sent back: one price for two things is the price of both, and a number that may be a size counts nothing. */
	private static function taken_as_it_is( array $p ): array {
		if ( 'maybe' === $p['off'] ) {
			$p['off'] = '';   // "shut-off valve 45", "turn off the water and fix the pipe 120": work
		}
		if ( '' === $p['off'] && $p['money'] && null === $p['price'] ) {
			$all = ZEST_Typed_Estimate::phrase( $p['text'], null, null, 'all' );   // "fix the fence and paint the gate $300", "3 shelves $100 total": one line at that price
			$p   = null !== $all['price'] ? $all : $p;
		}
		if ( null === $p['qty'] ) {
			$p['qty']   = 1.0;
			$p['sized'] = true;
		} elseif ( $p['sized'] ) {
			$p['plain'] = true;   // "12 x 14 deck stain": nobody takes that for twelve of them
		}
		return $p;
	}

	/**
	 * Why a typed phrase is not on the estimate, or an empty array when it is: { reason }, for money coming off also what
	 * "Put it on" makes of it: { description, unit_price (below zero), is_discount }.
	 *
	 * @param array $p     as ZEST_Typed_Estimate::phrase() says it.
	 * @param bool  $known does the price list have it?
	 */
	private static function left_out( array $p, bool $known ): array {
		if ( 'sure' === $p['off'] || ( 'maybe' === $p['off'] && ! $known ) ) {
			$off = array( 'reason' => __( 'It reads like money coming off, so nothing was charged for it.', 'zorderz' ) );
			if ( 'sure' === $p['off'] && $p['price'] > 0 ) {
				$off += array( 'description' => self::as_a_name( $p['text'] ), 'unit_price' => -$p['price'], 'is_discount' => true );
			}
			return $off;
		}
		if ( 'two' === $p['one'] ) {
			return array( 'reason' => __( 'One price for more than one thing. Type a price after each, or "total" after the price when it is for all of it.', 'zorderz' ) );
		}
		if ( null === $p['qty'] ) {
			return array( 'reason' => __( 'It is not clear how many. Start with how many, like "3 shelves".', 'zorderz' ) );
		}
		if ( $p['money'] && null === $p['price'] ) {
			return array( 'reason' => __( 'It is not clear what one costs. Type one price after it.', 'zorderz' ) );
		}
		if ( $known || ( null !== $p['price'] && 1 === preg_match( '/\pL/u', $p['words'] ) ) ) {
			return array();
		}
		$bare = $p['money'] ? null : self::without_a_sign( $p['text'] );
		return array( 'reason' => $bare ? $bare['reason'] : __( 'Not in your price list.', 'zorderz' ) );
	}

	/** A number at the end that looks like a price without its sign, "mirror 180" (on a phone the sign is two keys away): { text, reason }, or null. */
	private static function without_a_sign( string $text ): ?array {
		$text = trim( $text );
		$n    = preg_match( '/\pL.*\s(\d[\d.,]*)(?:\s*(?:each|ea\.?|apiece))?\z/isu', $text, $m ) && ! preg_match( '/\A\pL{2}\s+\d{5}\z/u', $text ) ? ZEST_Typed_Estimate::amount( $m[1] ) : null;
		if ( null === $n || ZEST_Typed_Estimate::is_phone( $m[1] ) ) {
			return null;
		}
		$cents = floor( $n ) === $n ? 0 : 2;
		$sum   = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( $n, $cents ) : '$' . number_format( $n, $cents );
		/* translators: 1: a number as the person typed it, 2: the same as an amount of money */
		return array( 'text' => $text, 'reason' => sprintf( __( 'If %1$s is the price, type it as %2$s.', 'zorderz' ), rtrim( $m[1], '.,' ), $sum ) );
	}

	/** Do these words name something else that is sold, beside the item they were read as ("2 shelves and 3 TV mounts")? */
	private static function names_another( string $words, string $item_id ): bool {
		$ids = array();
		foreach ( (array) preg_split( '/\s+(?:and|plus|with)\s+|\s*[&+]\s*/iu', $words ) as $part ) {
			$is    = '' !== trim( (string) $part ) ? ZEST_Catalog::match( (string) $part ) : null;
			$ids[] = is_array( $is ) ? (string) ( $is['id'] ?? '' ) : '';
		}
		return count( $ids ) > 1 && in_array( $item_id, $ids, true ) && array() !== array_diff( array_filter( $ids, 'strlen' ), array( $item_id ) );
	}

	/** Typed words as the name of a line: "fix the stairs" is "Fix the stairs". */
	private static function as_a_name( string $words ): string {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $words, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $words, 1, null, 'UTF-8' ) : ucfirst( $words );
	}

	/* ============================================================== *
	 *  TWO-PASS VISION
	 * ============================================================== */

	/**
	 * Parse one or more photos of handwritten notes. First every line is written down as it
	 * stands, with the writer's own notation in mind and unclear marks named; then that text
	 * is parsed like any other.
	 *
	 * @param array $images  Image URLs.
	 * @param array $context { user_id:int, is_operator_mode:bool, is_new_estimate:bool, typed:string } typed: what was
	 *                       written in the box beside the photos
	 */
	public function parse_vision( array $images, array $context = array() ): array {
		$out = array( 'ok' => false, 'estimate' => array(), 'rejected' => array(), 'warnings' => array(), 'error' => '' );
		$images = array_values( array_filter( array_map( 'strval', $images ) ) );
		if ( empty( $images ) ) {
			$out['error'] = 'No images to read.';
			return $out;
		}
		if ( ! $this->ai->is_configured() ) {
			$out['error'] = 'Ai is not configured.';
			return $out;
		}

		// first: what it says
		$p1 = $this->ai->complete(
			array(
				array( 'role' => 'system', 'content' => $this->build_vision_pass1_prompt( $context ) ),
				array( 'role' => 'user', 'content' => 'Transcribe every line of the attached note(s) faithfully. Do not price or interpret.' ),
			),
			array( 'role' => 'parse', 'images' => $images, 'temperature' => 0.0, 'extra' => array( 'thinking_budget' => 16384 ) )
		);
		if ( empty( $p1['ok'] ) ) {
			$out['error'] = $p1['error'] ?: 'Vision transcription failed.';
			return $out;
		}
		$transcript = trim( (string) ( $context['typed'] ?? '' ) . "\n" . (string) $p1['text'] );   // the person's own words first

		// then: what it means
		$parsed = $this->parse( $transcript, array( 'photos' => true ) + $context );
		if ( empty( $parsed['ok'] ) ) {
			return $parsed;
		}
		$parsed['warnings'][] = 'Read from a photo; check the sizes against the note.';
		return $parsed;
	}

	/* ============================================================== *
	 *  CLASSIFY INTENT  (new vs modify)
	 * ============================================================== */

	/* ============================================================== *
	 *  MODIFY  (apply an instruction to an existing estimate)
	 * ============================================================== */

	/**
	 * Apply an instruction to an existing estimate's lines. The Ai proposes; the caller shows
	 * a preview and a person confirms; conventions and prices are settled on the server. In order:
	 *   the lines in one shape → [photos: written down] → the Ai applies the instruction
	 *   → conflicting traits → PRESERVATION LOCK → measurements → prices.
	 *
	 * The preservation lock is armed from the operator's WORDS: a "leave the pricing"
	 * instruction restores the priced lines while keeping learned measurements; a named
	 * line edit stands the lock down. Vision measurements land in the lock-IGNORED
	 * dimensions/measurements fields, so pricing is preserved while measurements populate.
	 *
	 * @param array  $existing_items prior line items (wire OR model shape).
	 * @param string $instruction    the operator's modification words.
	 * @param array  $context        { user_id, is_operator_mode, ... }
	 * @param array  $images         optional photo URLs.
	 * @return array{ ok:bool, line_items:array, warnings:array, needs_review:bool, disclosure:string, measurement_rows:array, error:string }
	 */
	public function apply_modification( array $existing_items, string $instruction, array $context = array(), array $images = array() ): array {
		$out = array(
			'ok'               => false,
			'line_items'       => $existing_items,
			'warnings'         => array(),
			'needs_review'     => false,
			'disclosure'       => '',
			'measurement_rows' => array(),
			'error'            => '',
		);
		$images      = array_values( array_filter( array_map( 'strval', (array) $images ) ) );
		$instruction = trim( $instruction );
		if ( '' === $instruction && empty( $images ) ) {
			$out['error'] = __( 'Say what changes, or choose a photo of a note.', 'zorderz' );
			return $out;
		}
		if ( ! $this->ai->is_configured() ) {
			$out['error'] = __( 'No Ai is connected, so a change in words cannot be read. Use "Edit lines".', 'zorderz' );
			return $out;
		}

		// The lines in one shape, whatever wrote them: the billing system's own has its price in
		// unit_cost['amount'], and read as a plain number that would be 1.0.
		$original_model = class_exists( 'Zdz_Doc_Preservation' )
			? Zdz_Doc_Preservation::normalize_provider_items( $existing_items )
			: $existing_items;

		// a photographed measurement sheet, written down
		$transcript       = '';
		$measurement_rows = array();
		if ( ! empty( $images ) ) {
			$transcript = $this->transcribe_field_notes( $images, $context );
			if ( '' !== $transcript ) {
				$measurement_rows = $this->extract_measurement_rows( $transcript, $context );
				$out['warnings'][] = 'Measurements read from a photo; check them against the note.';
			}
		}

		// The model applies the instruction (with any transcript) to the existing lines.
		if ( '' !== $instruction || '' !== $transcript ) {
			$model_items = $this->run_modify_model( $original_model, $instruction, $transcript, $context );
			if ( null === $model_items ) {
				$out['error'] = __( 'The Ai gave no answer that can be used, so nothing was changed. Try again, say it another way, or use "Edit lines".', 'zorderz' );
				return $out;
			}
			$read = ZEST_Chat_Lines::read( $model_items, $original_model );   // each number once; what it left out stays as it stands
			if ( '' !== $read['ask'] ) {
				$out['error'] = $read['ask'];
				return $out;
			}
			$model_items = $read['items'];
		} else {
			$model_items = $original_model;
		}

		// traits that cannot go together, in the words and in the lines
		$conflict_text = trim( $instruction . ' ' . $transcript );
		$conf          = ZEST_Catalog::detect_conflicts( $conflict_text, $model_items );
		if ( ! empty( $conf['needs_review'] ) ) {
			$out['needs_review'] = true;
			$out['warnings']     = array_merge( $out['warnings'], ZEST_Catalog::conflict_words( $conf ) );
			// A reference by a template says the postal code alone: which product it is, a person decides.
			if ( isset( $context['zip'] ) && $this->reference_has_template() ) {
				$out['reference'] = ZDZ_Doc_Conventions::format_reference( array( 'postal' => (string) $context['zip'] ) );
			}
			error_log( sprintf( 'Zorderz Estimates: product_conflict on update: %d contradiction(s).', count( (array) $conf['conflicts'] ) ) );
		}

		// The preservation lock (armed from the operator's words).
		if ( class_exists( 'Zdz_Doc_Preservation' ) ) {
			$lock        = Zdz_Doc_Preservation::apply( $original_model, $model_items, $instruction, $context );
			$model_items = $lock['line_items'];
			if ( ! empty( $lock['preserved'] ) ) {
				$out['disclosure'] = (string) $lock['disclosure'];
			}
		}

		// Fold vision measurements into the lock-ignored measurements field (never a new
		// priced line — pricing stays as the lock left it).
		if ( ! empty( $measurement_rows ) ) {
			$model_items = $this->merge_measurements_into_items( $model_items, $measurement_rows );
		}

		$out['ok']               = true;
		$model_items             = $this->fill_prices( ZEST_Sizes::settle( $model_items, false ), $context );
		// One price for a whole job is worked out again when what is in it changed, on an estimate that has prices; never by a
		// size when the person asked for the prices to be left alone.
		if ( array_filter( $original_model, static function ( $li ) { return is_array( $li ) && (float) ( $li['unit_price'] ?? 0 ) > 0; } ) ) {
			$parted          = ZEST_Price_Book_Lines::customer_alone( $model_items, '' !== $instruction ? $instruction : $transcript, $original_model );
			$model_items     = $parted['items'];
			$out['warnings'] = array_merge( $out['warnings'], $parted['flags'] );
			$packed          = ZEST_Price_Book_Lines::packages( $model_items, $original_model, ! ( class_exists( 'Zdz_Doc_Preservation' ) && Zdz_Doc_Preservation::arm_from_request( $instruction ) && ! Zdz_Doc_Preservation::stand_down_for_line_edit( $instruction ) ) );
			$model_items     = $packed['items'];
			$out['warnings'] = array_merge( $out['warnings'], $packed['flags'] );
		}
		$out['line_items']       = $this->flags_out( ZEST_Sizes::settle( $model_items ), $out['warnings'] );
		$out['warnings']         = array_merge( $out['warnings'], ZEST_Sizes::outside( $out['line_items'] ) );
		$out['measurement_rows'] = $measurement_rows;
		return $out;
	}

	/** Run the modify model over existing items + instruction (+ optional transcript). */
	private function run_modify_model( array $existing_items, string $instruction, string $transcript, array $context ): ?array {
		$payload = wp_json_encode( array(
			'existing_line_items' => $existing_items,
			'instruction'         => $instruction,
			'field_notes_text'    => $transcript,   // (words that every list has: an unusual one in the name of a field is covered on its way to an outside Ai)
		) );
		$res = $this->ai->complete(
			array(
				array( 'role' => 'system', 'content' => $this->build_modify_prompt( $context ) ),
				array( 'role' => 'user', 'content' => (string) $payload ),
			),
			array( 'role' => 'parse', 'temperature' => 0.0, 'extra' => array( 'thinking_budget' => 8192 ) )
		);
		if ( empty( $res['ok'] ) ) {
			error_log( 'Zorderz Estimates: modify model failed: ' . ( $res['error'] ?? 'unknown' ) );
			return null;
		}
		$data  = $this->ai->parse_json( $res['text'] );
		$items = $data['line_items'] ?? ( is_array( $data ) ? $data : null );
		$lines = is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : array();   // a stray word between them is no line
		return is_array( $items ) && ( $lines || ! $items ) ? $lines : null;
	}

	/** Pass-1 faithful transcription of photographed field notes. '' on failure. */
	private function transcribe_field_notes( array $images, array $context ): string {
		$images = array_values( array_filter( array_map( 'strval', $images ) ) );
		if ( empty( $images ) || ! $this->ai->is_configured() ) {
			return '';
		}
		$p1 = $this->ai->complete(
			array(
				array( 'role' => 'system', 'content' => $this->build_vision_pass1_prompt( $context ) ),
				array( 'role' => 'user', 'content' => 'Transcribe every line of the attached note(s) faithfully. Do not price or interpret.' ),
			),
			array( 'role' => 'parse', 'images' => $images, 'temperature' => 0.0, 'extra' => array( 'thinking_budget' => 16384 ) )
		);
		if ( empty( $p1['ok'] ) ) {
			error_log( 'Zorderz Estimates: field-note transcription failed: ' . ( $p1['error'] ?? 'unknown' ) );
			return '';
		}
		return (string) $p1['text'];
	}

	/** Split a measurement transcript into non-empty rows (for the CRM note + line merge). */
	private function extract_measurement_rows( string $transcript, array $context ): array {
		$rows = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $transcript ) as $line ) {
			$line = trim( (string) $line );
			if ( '' !== $line ) {
				$rows[] = $line;
			}
		}
		return $rows;
	}

	/**
	 * Fold measurement rows into the items' lock-IGNORED measurements field. Best-effort
	 * description match; unmatched rows stay in the returned measurement_rows for the CRM
	 * note. NEVER adds a priced line and changes no price.
	 */
	private function merge_measurements_into_items( array $items, array $measurement_rows ): array {
		if ( empty( $items ) || empty( $measurement_rows ) ) {
			return $items;
		}
		foreach ( $items as &$li ) {
			if ( ! is_array( $li ) ) {
				continue;
			}
			$desc = strtolower( trim( (string) ( $li['description'] ?? '' ) ) );
			if ( '' === $desc ) {
				continue;
			}
			foreach ( $measurement_rows as $row ) {
				if ( false !== stripos( (string) $row, $desc ) || false !== stripos( $desc, strtolower( (string) $row ) ) ) {
					$existing = (string) ( $li['measurements'] ?? '' );
					$li['measurements'] = '' !== $existing ? ( $existing . "\n" . $row ) : (string) $row;
				}
			}
		}
		unset( $li );
		return $items;
	}

	/* ============================================================== *
	 *  DEDUP  (respecting the line policy — duplicates may be intentional)
	 * ============================================================== */

	/**
	 * Remove only ACCIDENTAL duplicate METADATA lines (e.g. two identical location
	 * lines from a double-parse). Product/service duplicates are preserved because the
	 * line policy declares duplicates intentional. No merging, ever.
	 */
	public function dedup_line_items( array $items ): array {
		if ( class_exists( 'ZDZ_Doc_Conventions' ) && 'never' !== ZDZ_Doc_Conventions::get( 'estimate.line_policy.merge', 'never' ) ) {
			// The business's own conventions merge lines: nothing to do here.
			return $items;
		}
		$seen = array();
		$out  = array();
		foreach ( $items as $li ) {
			$is_meta = class_exists( 'ZDZ_Doc_Conventions' )
				&& ZDZ_Doc_Conventions::is_metadata_line( (string) ( $li['description'] ?? '' ), $li['unit_price'] ?? 0 );
			if ( $is_meta ) {
				$key = strtolower( trim( (string) ( $li['description'] ?? '' ) ) . '|' . trim( (string) ( $li['sub_description'] ?? '' ) ) );
				if ( isset( $seen[ $key ] ) ) {
					continue; // drop the accidental duplicate metadata line
				}
				$seen[ $key ] = true;
			}
			$out[] = $li;
		}
		return $out;
	}

	/* ============================================================== *
	 *  POST-PROCESS  (scope, confidence, pricing — all server-side)
	 * ============================================================== */

	/**
	 * Turn a raw model response into a vetted estimate: split accepted vs rejected by
	 * scope + confidence, fill prices from the Item Engine (never from the model when a
	 * catalog price exists), dedup accidental metadata duplicates. The model's numbers
	 * are advisory — the catalog is authoritative where it has an answer.
	 */
	private function post_process( array $data, array $context ): array {
		$items    = $data['line_items'] ?? ( $data['items'] ?? array() );
		$items    = is_array( $items ) ? array_filter( $items, 'is_array' ) : array();
		$accepted = array();
		$rejected = array();
		$warnings = array();

		foreach ( $items as $li ) {
			$desc = (string) ( $li['description'] ?? '' );
			$reason = ZEST_Catalog::out_of_scope_reason( $desc );
			if ( '' !== $reason ) {
				$li['reject_reason'] = $reason;
				$rejected[] = $li;
				continue;
			}
			$conf = isset( $li['confidence'] ) ? (int) $li['confidence'] : 100;
			$note = is_scalar( $li['notes'] ?? null ) ? (string) $li['notes'] : '';
			// The Ai was told to mark what the business does not do: left out with its reason, and the person can put it on again.
			if ( $conf <= 0 && preg_match( '/OUT_OF_SCOPE\s*:?\s*(.*)$/is', $note, $m ) ) {
				$li['reject_reason'] = trim( $m[1] );
				$li['notes']         = trim( (string) preg_replace( '/OUT_OF_SCOPE\s*:?.*$/is', '', $note ) );
				$rejected[]          = $li;
				continue;
			}
			if ( $conf > 0 && $conf < ZEST_Catalog::confidence_threshold() ) {
				$warnings[] = sprintf( 'Low confidence (%d%%) on "%s". Please verify.', $conf, $desc );
			}
			$accepted[] = $li;
		}

		// which side something is on is the team's, never the customer's: kept on the line, its words taken off the text
		$accepted = ZEST_Side_Notes::apply( $accepted );
		$accepted = ZEST_Sizes::settle( $accepted, false );   // the size is known before the prices; the words lose it after them
		$accepted = $this->fill_prices( $accepted, $context );
		// the business's price book prices its families' lines (never an operator's $0 stub)
		if ( empty( $context['is_operator_mode'] ) && class_exists( 'ZEST_Price_Book_Lines' ) ) {
			$pb       = ZEST_Price_Book_Lines::price( $accepted );
			$accepted = $pb['items'];
			$warnings = array_merge( $warnings, $pb['flags'], ZEST_Price_Book_Lines::alone_unsaid( $accepted, (string) ( $context['input_text'] ?? '' ) ) );
		}
		$accepted = $this->flags_out( ZEST_Sizes::settle( $accepted ), $warnings );
		$warnings = array_merge( $warnings, ZEST_Sizes::outside( $accepted ), $this->others_in( $data ) );
		$accepted = $this->dedup_line_items( $accepted );

		$estimate = array(
			'customer'       => (array) ( $data['customer'] ?? array() ),
			'customer_name'  => (string) ( $data['customer']['name'] ?? ( $data['customer_name'] ?? '' ) ),
			'customer_email' => ZEST_FreshBooks::clean_email( $data['customer']['email'] ?? ( $data['customer_email'] ?? '' ) ),
			'line_items'     => array_values( $accepted ),
			'notes'          => (string) ( $data['notes'] ?? '' ),
			'reference'      => (string) ( $data['reference'] ?? '' ),
		);

		// Traits that cannot go together (the business names such pairs in its catalog), in what
		// was typed and in each line: a reference with a template then holds the postal code only,
		// and the estimate asks for a look.
		$needs_review  = false;
		$conflict_text = (string) ( $context['input_text'] ?? '' );
		$conf          = ZEST_Catalog::detect_conflicts( $conflict_text, $estimate['line_items'] );
		if ( ! empty( $conf['needs_review'] ) ) {
			$needs_review = true;
			$warnings     = array_merge( $warnings, ZEST_Catalog::conflict_words( $conf ) );
			if ( $this->reference_has_template() ) {
				$estimate['reference'] = $this->postal_only_reference( $estimate );
			}
			error_log( sprintf( 'Zorderz Estimates: product_conflict on create: %d contradiction(s).', count( (array) $conf['conflicts'] ) ) );
		}

		$estimate = ZEST_Making::dates_in( $estimate );
		return array( 'estimate' => $estimate, 'rejected' => $rejected, 'warnings' => $warnings, 'needs_review' => $needs_review );
	}

	/** What the Ai was unsure of on a line, as a warning for the person, off the line; and a note that will be printed, as the customer will read it. */
	private function flags_out( array $items, array &$warnings ): array {
		foreach ( $items as $k => $li ) {
			if ( is_array( $li ) && ZEST_Sizes::notes_on_paper() && isset( $li['notes'] ) ) {
				$items[ $k ]['notes'] = ZEST_Sizes::note( $li );
				if ( is_scalar( $li['notes'] ) && preg_match( '/OUT_OF_SCOPE\s*:\s*(.+)/i', (string) $li['notes'], $m ) ) {
					$warnings[] = trim( (string) ( $li['description'] ?? '' ) ) . ': ' . trim( $m[1] );
				}
			}
			if ( ! is_array( $li ) || ! array_key_exists( 'flag', $li ) ) {
				continue;
			}
			$say = is_scalar( $li['flag'] ) ? trim( (string) $li['flag'] ) : '';
			if ( '' !== $say ) {
				$warnings[] = trim( (string) ( $li['description'] ?? '' ) ) . ': ' . $say;
			}
			unset( $items[ $k ]['flag'] );
		}
		return $items;
	}

	/** One sentence when the photos show more than one customer: whose notes were not read. */
	private function others_in( array $data ): array {
		$names = array();
		foreach ( is_array( $data['other_customers'] ?? null ) ? $data['other_customers'] : array() as $o ) {
			$n = is_array( $o ) ? implode( ', ', array_filter( array_map( static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; }, array( $o['name'] ?? '', $o['summary'] ?? '' ) ), 'strlen' ) ) : ( is_scalar( $o ) ? trim( (string) $o ) : '' );
			if ( '' !== $n ) {
				$names[] = $n;
			}
		}
		/* translators: %s: names */
		return $names ? array( sprintf( __( 'The notes show more than one customer. Only the first is on this estimate. Not read: %s. Send their photos by themselves.', 'zorderz' ), implode( '; ', array_slice( $names, 0, 10 ) ) ) ) : array();
	}

	/** Does this business write its references by a template? Without one what stands there is a person's, and stays: the estimate asks for a look either way. */
	private function reference_has_template(): bool {
		return class_exists( 'ZDZ_Doc_Conventions' ) && null !== ZDZ_Doc_Conventions::get( 'reference_code.write_template' );
	}

	/**
	 * The reference with the postal code alone, when what is sold is in doubt: a category
	 * guessed from words that contradict each other would be wrong half the time.
	 */
	private function postal_only_reference( array $estimate ): string {
		$zip = (string) ( $estimate['customer']['zip'] ?? ( $estimate['customer_zip'] ?? '' ) );
		if ( '' === $zip && class_exists( 'ZDZ_Doc_Conventions' ) ) {
			// the postal code in a reference the Ai has written
			$parsed = ZDZ_Doc_Conventions::parse_reference( (string) ( $estimate['reference'] ?? '' ) );
			$zip    = (string) ( $parsed['postal'] ?? '' );
		}
		if ( '' === $zip ) {
			return '';
		}
		return class_exists( 'ZDZ_Doc_Conventions' )
			? ZDZ_Doc_Conventions::format_reference( array( 'postal' => $zip ) )
			: $zip;
	}

	/**
	 * Fill each billable line's price from the Item Engine where the model left it 0 (or
	 * in operator mode, force every price to 0). A discount stays what it is, below zero. NEVER invents a number: an item the
	 * catalog cannot price stays at whatever the line already had (0 on a fresh install),
	 * leaving it for a human.
	 */
	private function fill_prices( array $items, array $context ): array {
		$operator_mode = ! empty( $context['is_operator_mode'] );
		foreach ( $items as &$li ) {
			if ( $operator_mode ) {
				$li['unit_price'] = 0.0;
				continue;
			}
			$price = isset( $li['unit_price'] ) ? (float) $li['unit_price'] : 0.0;
			if ( ! empty( $li['is_discount'] ) || $price < 0 ) {   // money off: it is never an item's price, whatever item its words name
				$li['unit_price'] = -abs( $price );
				continue;
			}
			$is_meta = class_exists( 'ZDZ_Doc_Conventions' )
				&& ZDZ_Doc_Conventions::is_metadata_line( (string) ( $li['description'] ?? '' ), $price );
			if ( $is_meta ) {
				$li['unit_price'] = 0.0;
				continue;
			}
			if ( $price <= 0 ) {
				// Ask for the UNIT rate (qty 1), not the extended amount: unit_price is
				// multiplied by the line quantity downstream (ajax_create, compute_totals),
				// so passing the real quantity here would square it. Matches parse_catalog().
				$catalog_price = ZEST_Catalog::price_for_text(
					(string) ( $li['description'] ?? '' ),
					array( 'qty' => 1 ),
					$li
				);
				if ( null !== $catalog_price ) {
					$li['unit_price'] = $catalog_price;
				}
			}
		}
		unset( $li );
		return $items;
	}

	/* ============================================================== *
	 *  REJECTION-RETRY
	 * ============================================================== */

	/** One bounded retry when the first response was not valid JSON. */
	private function rejection_retry( array $messages, string $bad_text ): ?array {
		$messages[] = array( 'role' => 'assistant', 'content' => $bad_text );
		$messages[] = array( 'role' => 'user', 'content' => 'That was not valid JSON. Reply with ONLY the JSON object described in the system prompt — no prose, no code fence.' );
		$res = $this->ai->complete( $messages, array( 'role' => 'fallback', 'temperature' => 0.0 ) );
		if ( empty( $res['ok'] ) ) {
			error_log( 'Zorderz Estimates: rejection-retry failed: ' . ( $res['error'] ?? 'unknown' ) );
			return null;
		}
		return $this->ai->parse_json( $res['text'] );
	}

	/* ============================================================== *
	 *  IMPORT PARSE  (verbatim — no pricing, no catalog matching)
	 * ============================================================== */

	/**
	 * Read the text of a finished estimate or invoice (a PDF the business uploads) into the
	 * document's shape, word for word and number for number: nothing is priced and nothing is
	 * matched to the catalog, because the document's own rates, totals, tax and discounts are
	 * what was agreed. A person looks at the draft before anything is imported.
	 *
	 * One retry, as for a new estimate. Without an Ai the person types it in on the review panel.
	 *
	 * @param string $text    Extracted document text (all pages).
	 * @param array  $context { kind:'estimate'|'invoice'|'', user_id:int }
	 * @return array{ ok:bool, doc:array, warnings:array, error:string }
	 */
	public function parse_document( string $text, array $context = array() ): array {
		$out  = array( 'ok' => false, 'doc' => array(), 'warnings' => array(), 'error' => '' );
		$text = trim( $text );
		if ( '' === $text ) {
			$out['error'] = __( 'There is nothing to read.', 'zorderz' );
			return $out;
		}
		if ( ! $this->ai->is_configured() ) {
			$out['error'] = 'Ai is not configured. Enter or edit the document manually in the review panel.';
			return $out;
		}

		$kind_hint = in_array( ( $context['kind'] ?? '' ), array( 'estimate', 'invoice' ), true ) ? (string) $context['kind'] : '';

		$messages = array(
			array( 'role' => 'system', 'content' => $this->build_import_prompt( $context ) ),
			array( 'role' => 'user', 'content' => $text ),
		);
		$res = $this->ai->complete( $messages, array( 'role' => 'parse', 'temperature' => 0.0, 'extra' => array( 'thinking_budget' => 8192 ) ) );
		if ( empty( $res['ok'] ) ) {
			$out['error'] = $res['error'] ?: __( 'It could not be read. Try again.', 'zorderz' );
			return $out;
		}
		$data = $this->ai->parse_json( $res['text'] );
		if ( ! is_array( $data ) ) {
			$data = $this->rejection_retry( $messages, $res['text'] ); // one bounded retry
		}
		if ( ! is_array( $data ) ) {
			$out['error'] = __( 'The Ai answered, but not with a document. Read it again.', 'zorderz' );
			return $out;
		}

		$norm            = $this->normalize_import_doc( $data, $text, $kind_hint );
		$out['ok']       = true;
		$out['doc']      = $norm['doc'];
		$out['warnings'] = $norm['warnings'];
		return $out;
	}

	/**
	 * Map a raw import-model response to the canonical $doc, VERBATIM. Coerces types and
	 * parses currency (stripping "$", commas, "()" and U+2212) but NEVER reprices:
	 * unit_price and line_total come straight from the source. Reconciles the computed
	 * total against the total printed on the source and appends a WARNING (never a silent
	 * correction) when they differ by more than a cent.
	 *
	 * @return array{ doc:array, warnings:array }
	 */
	private function normalize_import_doc( array $data, string $source_text, string $kind_hint ): array {
		$warnings = array();

		$kind = (string) ( $data['kind'] ?? '' );
		$kind = in_array( $kind, array( 'estimate', 'invoice' ), true ) ? $kind : '';
		if ( '' !== $kind_hint ) {
			if ( '' !== $kind && $kind !== $kind_hint ) {
				$warnings[] = sprintf( 'The model read this as an %s; importing as %s per your selection.', $kind, $kind_hint );
			}
			$kind = $kind_hint; // operator's explicit choice wins over the model's guess
		}
		if ( '' === $kind ) {
			$kind = 'estimate';
		}

		$c        = (array) ( $data['customer'] ?? array() );
		$customer = array(
			'name'   => (string) ( $c['name'] ?? '' ),
			'org'    => (string) ( $c['org'] ?? '' ),
			'email'  => (string) ( $c['email'] ?? '' ),
			'phone'  => (string) ( $c['phone'] ?? '' ),
			'street' => (string) ( $c['street'] ?? '' ),
			'city'   => (string) ( $c['city'] ?? '' ),
			'state'  => (string) ( $c['state'] ?? '' ),
			'zip'    => (string) ( $c['zip'] ?? '' ),
		);

		$raw_items = $data['items'] ?? ( $data['line_items'] ?? array() );
		$raw_items = is_array( $raw_items ) ? $raw_items : array();
		$items     = array();
		foreach ( $raw_items as $li ) {
			if ( ! is_array( $li ) ) {
				continue;
			}
			$lk  = (string) ( $li['kind'] ?? '' );
			$lk  = in_array( $lk, array( 'item', 'context', 'discount', 'fee', 'note' ), true ) ? $lk : 'item';
			$qty = isset( $li['quantity'] ) ? (float) $li['quantity'] : ( isset( $li['qty'] ) ? (float) $li['qty'] : 1.0 );
			if ( $qty <= 0 ) {
				$qty = 1.0;
			}
			$rate   = $this->money_to_float( $li['unit_price'] ?? ( $li['rate'] ?? 0 ) );
			$has_lt = array_key_exists( 'line_total', $li );
			$lt     = $has_lt ? $this->money_to_float( $li['line_total'] ) : ( $rate * $qty );
			// A discount/credit line reads as negative even if the source dropped the sign.
			if ( 'discount' === $lk && $lt > 0 ) {
				$lt = -$lt;
				if ( $rate > 0 ) {
					$rate = -$rate;
				}
			}
			$items[] = array(
				'kind'            => $lk,
				'description'     => (string) ( $li['description'] ?? '' ),
				'sub_description' => (string) ( $li['sub_description'] ?? ( $li['sub'] ?? '' ) ),
				'quantity'        => $qty,
				'unit_price'      => $rate,
				'line_total'      => $lt,
				'is_lot'          => ! empty( $li['is_lot'] ),
				'attribution'     => (string) ( $li['attribution'] ?? '' ),
			);
		}

		$discount_type = (string) ( $data['discount_type'] ?? 'none' );
		$discount_type = in_array( $discount_type, array( 'none', 'percent', 'amount' ), true ) ? $discount_type : 'none';

		$doc = array(
			'kind'           => $kind,
			'number'         => (string) ( $data['number'] ?? '' ),
			'date'           => (string) ( $data['date'] ?? '' ),
			'due_date'       => (string) ( $data['due_date'] ?? '' ),
			'reference'      => (string) ( $data['reference'] ?? '' ),
			'customer'       => $customer,
			'items'          => $items,
			'discount_type'  => $discount_type,
			'discount_value' => $this->money_to_float( $data['discount_value'] ?? 0 ),
			'tax'            => $this->money_to_float( $data['tax'] ?? 0 ),
			'shipping'       => $this->money_to_float( $data['shipping'] ?? 0 ),
			'amount_paid'    => $this->money_to_float( $data['amount_paid'] ?? 0 ),
			'salesperson'    => (string) ( $data['salesperson'] ?? '' ),
			'notes'          => (string) ( $data['notes'] ?? '' ),
			'terms'          => (string) ( $data['terms'] ?? '' ),
			'source_text'    => $source_text,
			'status'         => 'imported',
		);

		// Reconcile the computed total against the total printed on the source. Never
		// correct silently — surface it for the human to resolve in the review panel.
		$stated = array_key_exists( 'stated_total', $data ) ? $this->money_to_float( $data['stated_total'] )
			: ( array_key_exists( 'total', $data ) ? $this->money_to_float( $data['total'] ) : null );
		if ( null !== $stated && class_exists( 'ZEST_Doc_Renderer' ) ) {
			$t     = ZEST_Doc_Renderer::compute_totals( $items, $doc['discount_type'], $doc['discount_value'], $doc['tax'], $doc['shipping'] );
			$delta = round( (float) $t['total'] - $stated, 2 );
			if ( abs( $delta ) > 0.01 ) {
				$warnings[] = sprintf(
					'Totals mismatch: computed %s vs printed %s (off by %s). Check the line items: nothing was auto-corrected.',
					number_format( (float) $t['total'], 2 ),
					number_format( $stated, 2 ),
					number_format( $delta, 2 )
				);
			}
			$doc['stated_total'] = $stated; // review aid only; the import writers ignore it
		}

		$conf = isset( $data['confidence'] ) ? (int) $data['confidence'] : 0;
		if ( $conf > 0 && $conf < 70 ) {
			$warnings[] = sprintf( 'Low extraction confidence (%d%%). Review every field before importing.', $conf );
		}

		return array( 'doc' => $doc, 'warnings' => $warnings );
	}

	/**
	 * Parse a currency-ish value to a float. A number passes through; a string has "$",
	 * thousands commas and whitespace stripped, with wrapping parentheses "(175.00)", a
	 * leading U+2212 (−) or an ASCII "-" read as NEGATIVE. Unparseable → 0.0.
	 */
	private function money_to_float( $v ): float {
		if ( is_int( $v ) || is_float( $v ) ) {
			return (float) $v;
		}
		$s = trim( (string) $v );
		if ( '' === $s ) {
			return 0.0;
		}
		$s   = str_replace( "\u{2212}", '-', $s ); // U+2212 MINUS SIGN → ASCII hyphen
		$neg = false;
		if ( preg_match( '/^\((.*)\)$/', $s, $m ) ) { // (175.00) accounting negative
			$neg = true;
			$s   = $m[1];
		}
		if ( strpos( $s, '-' ) !== false ) {
			$neg = true;
		}
		$s = preg_replace( '/[^0-9.]/', '', $s ); // drop $, commas, letters, sign, spaces
		if ( '' === $s || '.' === $s ) {
			return 0.0;
		}
		if ( substr_count( $s, '.' ) > 1 ) { // collapse stray dots, keep the first as the point
			$first = strpos( $s, '.' );
			$s     = substr( $s, 0, $first + 1 ) . str_replace( '.', '', substr( $s, $first + 1 ) );
		}
		$f = (float) $s;
		return $neg ? -$f : $f;
	}

	/** The import (verbatim-extraction) system prompt. No catalog, no pricing, no conventions. */
	private function build_import_prompt( array $context ): string {
		$kind_hint = in_array( ( $context['kind'] ?? '' ), array( 'estimate', 'invoice' ), true ) ? (string) $context['kind'] : '';
		$p         = array();
		$p[]       = 'You transcribe an existing business document — an estimate/quote or an invoice — from the raw text of an uploaded PDF into structured JSON. This is a data-entry import, not a new quote. Copy every value EXACTLY as printed. Do NOT price anything, do NOT do math beyond reading printed numbers, and do NOT invent, reorder, merge, drop or "improve" any line. Preserve the document\'s own numbers verbatim (rates, line totals, tax, discounts, totals).';
		if ( '' !== $kind_hint ) {
			$p[] = 'The operator says this document is an ' . $kind_hint . '. Set "kind" to "' . $kind_hint . '".';
		} else {
			$p[] = 'Decide "kind": "invoice" if it shows an invoice number, an "Amount Due"/"Amount Paid" line, or a due date; otherwise "estimate" (also for a quote or proposal).';
		}
		$p[] = "## Line items\n"
			. "Each printed table row becomes one item, in order. Set each line's \"kind\":\n"
			. "- \"item\": a billable product/service line (the default).\n"
			. "- \"context\": a zero-amount line that only says something and is NOT a charge, e.g. where the job is, a heading, or a closing note such as \"Delivery included\". Keep it as its own line with line_total 0.\n"
			. "- \"discount\": a credit/discount line shown IN the items table (negative line_total).\n"
			. "- \"fee\": an explicit surcharge/fee line.\n"
			. "- \"note\": a free-text note line with no charge.\n"
			. "Copy each line's description and any secondary text (into sub_description). Put the printed quantity in \"quantity\", the printed unit price in \"unit_price\", and the printed line total in \"line_total\". If only a line total is printed, set quantity 1 and unit_price equal to that total.";
		$p[] = "## Currency\n"
			. "Return every money value as a number. When reading, strip the currency sign (\"" . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$' ) . "\" or any other) and thousands separators, and treat wrapping parentheses \"(175.00)\" or a leading minus (\"-\" or the U+2212 \u{2212} sign) as NEGATIVE.";
		$p[] = "## Paperwork conventions to encode\n" . implode( "\n", $this->import_paperwork_rules() );
		$p[] = "## Customer\n"
			. "Fill customer.name, org (company, if any), email, phone, street, city, state, zip from the bill-to / prepared-for block. Use \"\" for anything not printed. Never guess.";
		$p[] = $this->import_schema_block();
		return implode( "\n\n", array_filter( array_map( 'trim', $p ) ) );
	}

	/**
	 * How paperwork is commonly written, for a document that is read in, one "- " rule each. The salesperson's code is
	 * written the way the business's Document conventions write initials ("(AB)" by default). A business whose paperwork
	 * reads otherwise gives its own list, which replaces these: Identity Pack document-conventions.yml estimate.import_rules
	 * (option zest_import_paperwork_rules); code changes the list with the zest_import_paperwork_rules filter (strings;
	 * anything else is dropped).
	 *
	 * @return string[]
	 */
	private function import_paperwork_rules(): array {
		$one  = class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::format_initials( array( 'AB' ) ) : '(AB)';
		$one  = '' !== $one ? $one : '(AB)';
		$two  = class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::format_initials( array( 'CD' ) ) : '(CD)';
		$two  = '' !== $two ? $two : '(CD)';
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$';
		$rules = array(
			'- A code such as "' . $one . '" or a trailing "- ' . $two . '" identifies the SALESPERSON: put the code (letters only, e.g. "AB" or "CD") in "salesperson", and keep the line it stands in as it is.',
			'- A totals-section line like "5% Discount" is a HEADER discount, not an item: set discount_type:"percent" and discount_value:5 (the number only). A flat total-section discount like "Discount -' . $sign . '50" → discount_type:"amount", discount_value:50. Do NOT also emit it as a line item.',
			'- A line that prices several things together ("lot", "set of 4", "all of the above") is ONE item: kind:"item", is_lot:true, quantity 1, and line_total equal to the printed total (keep any count in the description).',
		);
		$own   = function_exists( 'get_option' ) ? get_option( 'zest_import_paperwork_rules', array() ) : array();
		if ( is_array( $own ) && array_filter( $own, 'is_string' ) ) {
			$rules = array_values( array_filter( $own, 'is_string' ) );
		}
		$rules = function_exists( 'apply_filters' ) ? apply_filters( 'zest_import_paperwork_rules', $rules ) : $rules;
		$out   = array();
		foreach ( is_array( $rules ) ? $rules : array() as $r ) {
			if ( is_string( $r ) && '' !== trim( $r ) ) {
				$r     = trim( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $r ) );
				$out[] = 0 === strpos( $r, '- ' ) ? $r : '- ' . $r;
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/** The strict JSON schema the import model must return (canonical $doc + review aids). */
	private function import_schema_block(): string {
		return implode( "\n", array(
			'## Output — return ONLY this JSON object, no prose, no code fence',
			'{',
			'  "kind": "estimate",',
			'  "number": "", "date": "", "due_date": "", "reference": "",',
			'  "customer": {"name":"","org":"","email":"","phone":"","street":"","city":"","state":"","zip":""},',
			'  "items": [',
			'    {"kind":"item","description":"","sub_description":"","quantity":1,"unit_price":0,"line_total":0,"is_lot":false,"attribution":""}',
			'  ],',
			'  "discount_type": "none", "discount_value": 0,',
			'  "tax": 0, "shipping": 0, "amount_paid": 0,',
			'  "salesperson": "", "notes": "", "terms": "",',
			'  "stated_total": 0,',
			'  "confidence": 0',
			'}',
			'Rules: kind is "estimate" or "invoice". discount_type is "none", "percent" or "amount". item.kind is one of "item","context","discount","fee","note". "stated_total" is the grand total EXACTLY as printed on the document (used only for a mismatch check — do not compute it yourself). "confidence" is 0-100 for how cleanly the text extracted. Keep dates as printed, whatever their order: do not reformat.',
		) );
	}

	/* ============================================================== *
	 *  PROMPT ASSEMBLY  (one author; everything from services)
	 * ============================================================== */

	/** The parse/pricing system prompt, assembled from Core services. */
	private function build_parse_prompt( array $context ): string {
		$operator_new = ! empty( $context['is_operator_mode'] ) && ! empty( $context['is_new_estimate'] );

		$biz = $this->business_line();
		$p   = array();
		if ( $operator_new ) {
			$p[] = "You are an estimate parser for {$biz}.";
			$p[] = "Parse the operator's input into a structured JSON estimate. Input may be typed, dictated, or a photo of a handwritten note. This is a pre-estimate: set unit_price to 0.00 for EVERY line item and do not price anything.";
		} else {
			$p[] = "You are an estimate parser for {$biz}.";
			$p[] = "Parse the salesperson's input into a structured JSON estimate. Input may be typed, dictated, or a photo of a handwritten note. Leave unit_price at 0.00 for any line you are unsure of — the system prices lines from the catalog after you return.";
		}

		$p[] = $this->casing_block();
		$p[] = $this->customer_extraction_block();
		$p[] = $this->location_line_block();
		$p[] = ZEST_Catalog::prompt_block();          // catalog (empty => omitted)
		if ( ! $operator_new && class_exists( 'ZEST_Price_Book_Lines' ) ) {
			$p[] = ZEST_Price_Book_Lines::prompt_block();   // the price book's families (prices only)
		}
		$p[] = $this->locality_lexicon_block();       // OCR ground truth (from Service Area)
		$p[] = $this->line_preservation_block();
		$p[] = $this->rules_block();                  // the business's own
		$p[] = ZEST_Side_Notes::prompt_block();       // '' unless the business has such a thing
		$p[] = ZEST_Sizes::prompt();                  // '' while sizes stay on the paper
		$p[] = ZEST_Sizes::notes_prompt();            // '' while a line's note is the team's
		$p[] = ! empty( $context['photos'] ) ? $this->one_customer_block() : '';
		$p[] = ! empty( $context['person_says'] ) ? 'Somebody who knows this business says that what follows belongs on the estimate, though it was left out before. Read it as something the business sells or does wherever there is any sensible way to. Only when there is none, return no line for it.' : '';
		$p[] = $this->output_schema_block( $operator_new );

		return implode( "\n\n", array_filter( array_map( 'trim', $p ) ) );
	}

	private function build_vision_pass1_prompt( array $context ): string {
		$biz = $this->business_line();
		$notation = class_exists( 'ZDZ_Doc_Conventions' )
			? ZDZ_Doc_Conventions::measurement_notation( (int) ( $context['user_id'] ?? 0 ) ) : '';
		$p = array();
		$p[] = "You transcribe handwritten field notes for {$biz}. Transcribe EXACTLY what is written, line by line. Do not price, interpret, reorder, merge or drop anything.";
		$p[] = "Preserve every symbol and measurement notation verbatim. Flag a genuinely ambiguous mark as [AMBIGUOUS: your best reading].";
		if ( '' !== $notation ) {
			$p[] = "This writer's notation conventions:\n" . $notation;
		}
		$p[] = $this->locality_lexicon_block();
		return implode( "\n\n", array_filter( $p ) );
	}

	/** Photos of two jobs in one go: the first is read, the others are named, never mixed. */
	private function one_customer_block(): string {
		return "## One customer\nIf the notes are of more than one customer (different names, addresses, or estimate numbers), read ONLY the first one's lines, and add to the JSON \"other_customers\": [ {\"name\":\"\",\"summary\":\"\"} ] with the others. Never put lines of two customers on one estimate. Several pages of one customer are one estimate.";
	}

	private function build_modify_prompt( array $context ): string {
		$apart = ZEST_Sizes::team_only();
		$note  = ZEST_Sizes::notes_on_paper();
		$p = array();
		$p[] = 'You edit an existing estimate\'s line items per the instruction. Input is JSON: {"existing_line_items":[...],"instruction":"...","field_notes_text":"..."}.';
		$p[] = 'Apply ONLY what the instruction asks. Preserve every other line unchanged, in order. Zero-amount metadata lines (location, closing notes) are preserved as-is unless the instruction targets them.';
		$p[] = 'If "field_notes_text" is non-empty, it is a faithful transcription of a photographed measurement sheet. Fold each measurement into the matching line\'s "' . ( $apart ? 'dimensions' : 'sub_description' ) . '" WITHOUT changing that line\'s quantity or unit_price. Do NOT create new priced lines for measurements. If the instruction asks to leave the pricing as-is, change no price and no quantity.';
		$p[] = 'If a line contains mutually contradictory product traits, FLAG it in that line\'s "' . ( $note ? 'flag' : 'notes' ) . '" — do not silently pick one reading.';
		$p[] = $this->casing_block();
		$p[] = ZEST_Sizes::prompt( true );
		$p[] = ZEST_Sizes::notes_prompt();
		$p[] = class_exists( 'ZDZ_Price_Book_Packages' ) ? ZDZ_Price_Book_Packages::prompt_block() : '';
		$p[] = 'Return ONLY JSON: {"line_items":[{"description":"","sub_description":"",' . ( $apart ? '"dimensions":"",' : '' ) . '"quantity":1,"unit_price":0.00,"is_discount":false' . ( $note ? ',"notes":"","flag":""' : '' ) . '}]}. Leave unit_price 0.00 for lines you add — the system prices them from the catalog.';
		return implode( "\n\n", array_filter( $p ) );
	}

	private function output_schema_block( bool $operator_new ): string {
		$price_rule = $operator_new
			? 'unit_price MUST be 0.00 for every line.'
			: 'unit_price may be 0.00 when unsure — the system fills it from the catalog.';
		return implode( "\n", array(
			'## Output — return ONLY this JSON object, no prose, no code fence',
			'{',
			'  "customer": {"name":"","first_name":"","last_name":"","email":"","phone":"","street":"","city":"","state":"","zip":""},',
			'  "line_items": [',
			'    {"description":"","sub_description":"",' . ( ZEST_Sizes::team_only() ? '"dimensions":"",' : '' ) . '"quantity":1,"unit_price":0.00,"confidence":0-100,"is_discount":false,"notes":""' . ( ZEST_Sizes::notes_on_paper() ? ',"flag":""' : '' ) . '}',
			'  ],',
			'  "reference": "",',
			'  "notes": "Customer-facing only: what the input says the customer should read. Never costs, markups, internal instructions or questions about the customer."',
			'}',
			$price_rule,
			'For an item outside scope, set confidence to 0 and put "OUT_OF_SCOPE: reason" in that line\'s notes.',
		) );
	}

	/* ---- service-driven prompt fragments ---- */

	/** "{Business name}, a {trade descriptor}" — from Business Profile, no literal. */
	private function business_line(): string {
		$name = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : '';
		$name = '' !== $name ? $name : 'the business';
		$trade = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'identity.industry', '' ) : ''; // Business Profile → Industry
		return '' !== $trade ? ( $name . ', ' . $trade ) : $name;
	}

	private function casing_block(): string {
		$p = array( '## Capitalization', 'Convert ALL-CAPS input to natural case: names and addresses in Title Case, descriptions and notes in Sentence case.' );
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			$preserve = ZDZ_Doc_Conventions::preserve_tokens();
			if ( $preserve ) {
				$p[] = 'Keep these tokens in their exact case: ' . implode( ', ', array_slice( $preserve, 0, 40 ) ) . '.';
			}
		}
		return implode( "\n", $p );
	}

	private function customer_extraction_block(): string {
		return implode( "\n", array(
			'## Customer info',
			'Extract every visible customer detail: name (split first/last), phone, email, and address (street, city, state, zip). "state" is the state, province or region and "zip" the postal code, whatever the country. The name is usually most prominent; the street often follows it. Do not leave a field empty if the value is visible. Never invent a value; use "" when absent.',
			'A detail may reach you as a code in place of its words. Put each code in the field its detail belongs in. When the whole name is one code, put it in "name" and leave first_name and last_name "".',
		) );
	}

	/** Location-line instructions, driven by Doc Conventions + the live Party roster. */
	private function location_line_block(): string {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return '';
		}
		$leading = (array) ZDZ_Doc_Conventions::get( 'estimate.leading', array() );
		$wants_location = false;
		foreach ( $leading as $l ) {
			if ( ( $l['id'] ?? '' ) === 'location' || stripos( (string) ( $l['description'] ?? '' ), 'location' ) !== false ) {
				$wants_location = true;
				break;
			}
		}
		if ( ! $wants_location ) {
			return ''; // this business's estimates begin with no location line
		}
		$fmt   = (string) ZDZ_Doc_Conventions::get( 'estimate.location_line.format', '{locality} ({initials})' );
		$p     = array();
		$p[]   = '## Location line (first line item, $0.00 metadata — NOT a product)';
		$p[]   = 'The first line item is a Location line: description "Location", quantity 1, unit_price 0.00. Its sub_description follows the house format: ' . $fmt . '.';
		$p[]   = 'The city in it is the customer\'s city: copy it to customer.city.';
		$p[]   = 'The {initials} are the assigned rep code(s) from the roster below. Omit the parentheses entirely if no rep is known — never write empty "()".';
		$roster = $this->roster_block();
		if ( '' !== $roster ) {
			$p[] = $roster;
		}
		return implode( "\n", $p );
	}

	/** The people who may sell, with their short codes (ZDZ_Party). */
	private function roster_block(): string {
		if ( ! class_exists( 'ZDZ_Party' ) || ! method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			return '';
		}
		$rows = (array) ZDZ_Party::selectable_people();
		$codes = array();
		foreach ( $rows as $r ) {
			$code = strtoupper( trim( (string) ( $r['shown'] ?? $r['initials'] ?? '' ) ) ); // their own code, else the first letters of the name
			if ( '' !== $code ) {
				$codes[ $code ] = (string) ( $r['name'] ?? '' );
			}
		}
		if ( empty( $codes ) ) {
			return '';
		}
		$parts = array();
		foreach ( $codes as $code => $name ) {
			$parts[] = '' !== $name ? "{$code} = {$name}" : $code;
		}
		return 'Rep initials roster: ' . implode( ', ', $parts ) . '.';
	}

	/**
	 * How to read a garbled place: the customer's address decides, with the places the
	 * business works in (the filter `zdz_locality_lexicon`) where it names any.
	 */
	private function locality_lexicon_block(): string {
		$places = (array) apply_filters( 'zdz_locality_lexicon', array() );
		$p = array( '## Handwriting / OCR', 'The customer address is ground truth. If a line is garbled but the address makes the intended place or product clear, use the correct spelling silently. Never add a note about the correction.' );
		if ( ! empty( $places ) ) {
			$p[] = 'Known localities to reconcile against: ' . implode( ', ', array_slice( array_map( 'strval', $places ), 0, 80 ) ) . '.';
		}
		return implode( "\n", $p );
	}

	private function line_preservation_block(): string {
		return implode( "\n", array(
			'## Line fidelity',
			'Every distinct line becomes its own line item. Never merge, collapse or drop lines; duplicates are intentional. Preserve each line\'s original category: a line that only says something (where the job is, a heading) stays that, and is no product.',
		) );
	}

	/** The business's own rules (the filter `zdz_estimate_rules`); '' while it has none. */
	private function rules_block(): string {
		$rules = (array) apply_filters( 'zdz_estimate_rules', array() );
		if ( empty( $rules ) ) {
			return '';
		}
		$lines = array( '## Rules' );
		foreach ( $rules as $r ) {
			$text = is_array( $r ) ? (string) ( $r['text'] ?? '' ) : (string) $r;
			if ( '' !== $text ) {
				$lines[] = '- ' . $text;
			}
		}
		return count( $lines ) > 1 ? implode( "\n", $lines ) : '';
	}
}
