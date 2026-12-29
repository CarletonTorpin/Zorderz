<?php
/**
 * ZKV_Pack - what a business says about its own documents, in its Identity Pack.
 *
 *   knowledge.yml
 *     documents:
 *       categories:                                   # where documents are filed; the Ai picks one of them
 *         - { label: "Price lists", holds: "What our suppliers charge" }
 *         - { label: "Handbooks",   holds: "How we do things", slug: handbooks }
 *       price_categories: [ price-lists ]             # a price source must be filed in one of these
 *       price_words:      [ tariff ]                  # words for a price, besides price, cost, quote, rate, and fee
 *       product_words:    [ example lamp ]            # your product names: they find a product's pages in a price source
 *       link_days:        14                          # how long a link to somebody outside lasts, 1 to 90
 *
 * Kept in the options zkv_category_list (ZKV_Categories makes the rows), zkv_document_words, zkv_product_keywords, and
 * zkv_link_days.
 * Previewed, applied, and put back exactly by the Identity Pack. Core has none of these words.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZKV_Pack {

	const PATH     = 'documents';
	const WORDS    = 'zkv_document_words';
	const PRODUCTS = 'zkv_product_keywords';
	const KEYS     = array( 'categories', 'price_categories', 'price_words', 'product_words', 'link_days' );
	const MOST     = 60;

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['knowledge-documents'] = ZDZ_Identity_Pack::option_consumer( __( 'Knowledge', 'zorderz' ), 'knowledge', array( self::PATH ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	/** The business's list: 'price_words' or 'price_categories'. */
	public static function words( string $list ): array {
		$all = get_option( self::WORDS, array() );
		return is_array( $all ) && is_array( $all[ $list ] ?? null ) ? array_values( array_filter( $all[ $list ], 'is_string' ) ) : array();
	}

	/** One word or short phrase, in lower case; '' for anything else. */
	private static function phrase( $w ): string {
		$w = is_scalar( $w ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $w ) ) : '';
		$w = function_exists( 'mb_strtolower' ) ? mb_strtolower( $w, 'UTF-8' ) : strtolower( $w );
		return 1 === preg_match( '/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} .&\'\/+-]{1,39}\z/u', $w ) ? $w : '';
	}

	/** knowledge.yml documents, checked as it is read. A list left out keeps what is stored. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data[ self::PATH ] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => self::PATH, 'why' => __( 'Give categories, price_categories, price_words, product_words, and link_days.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, self::PATH, $raw, self::KEYS );

		if ( array_key_exists( 'categories', $raw ) ) {
			$path = self::PATH . '.categories';
			$ok   = array();
			$has  = ZKV_Categories::made_by_hand();   // those stay as they are, whatever the pack says
			foreach ( array_slice( is_array( $raw['categories'] ) ? array_values( $raw['categories'] ) : array(), 0, self::MOST ) as $c ) {
				$label = is_array( $c ) ? $c['label'] ?? '' : $c;
				$label = is_scalar( $label ) ? trim( sanitize_text_field( (string) $label ) ) : '';
				$slug  = sanitize_title( is_array( $c ) && is_scalar( $c['slug'] ?? null ) ? (string) $c['slug'] : $label );
				if ( '' === $label || '' === $slug || strlen( $slug ) > 100 ) {
					$plan['refused'][] = array( 'path' => $path, 'why' => __( 'Each category needs a label.', 'zorderz' ) );
				} elseif ( in_array( $slug, $has, true ) ) {
					$plan['notes'][] = sprintf( /* translators: %s: a category's short name */ __( 'the category "%s" is on this site already and stays as it is.', 'zorderz' ), $slug );
				} else {
					$ok[ $slug ] = array( 'slug' => $slug, 'label' => $label, 'description' => is_array( $c ) && is_scalar( $c['holds'] ?? null ) ? sanitize_text_field( (string) $c['holds'] ) : '' );
				}
			}
			ZDZ_Identity_Pack::plan_option( $plan, $path, ZKV_Categories::LIST_OPT, array_values( $ok ) );
		}

		if ( array_key_exists( 'price_categories', $raw ) ) {
			$slugs = array_values( array_unique( array_filter( array_map( 'sanitize_title', array_filter( ZDZ_Identity_Pack::as_list( $raw['price_categories'] ), 'is_scalar' ) ) ) ) );
			ZDZ_Identity_Pack::plan_key( $plan, self::PATH . '.price_categories', self::WORDS, 'price_categories', $slugs );
		}

		if ( array_key_exists( 'link_days', $raw ) ) {
			$d = is_int( $raw['link_days'] ) || ( is_string( $raw['link_days'] ) && ctype_digit( $raw['link_days'] ) ) ? (int) $raw['link_days'] : 0;
			if ( $d >= 1 && $d <= ZKV_Ext_Links::MOST ) {
				ZDZ_Identity_Pack::plan_option( $plan, self::PATH . '.link_days', ZKV_Ext_Links::OPTION, $d );
			} else {
				$plan['refused'][] = array( 'path' => self::PATH . '.link_days', 'why' => __( 'A whole number of days, 1 to 90.', 'zorderz' ) );
			}
		}

		foreach ( array( 'price_words', 'product_words' ) as $list ) {
			if ( ! array_key_exists( $list, $raw ) ) {
				continue;
			}
			$path = self::PATH . '.' . $list;
			$ok   = array();
			foreach ( array_slice( ZDZ_Identity_Pack::as_list( $raw[ $list ] ), 0, self::MOST ) as $w ) {
				$p = self::phrase( $w );
				if ( '' === $p ) {
					$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( /* translators: %s: what the pack wrote */ __( '"%s" is not a word or a short phrase.', 'zorderz' ), is_scalar( $w ) ? (string) $w : gettype( $w ) ) );
				} else {
					$ok[] = $p;
				}
			}
			$ok = array_values( array_unique( $ok ) );
			if ( 'price_words' === $list ) {
				ZDZ_Identity_Pack::plan_key( $plan, $path, self::WORDS, $list, $ok );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, self::PRODUCTS, $ok );
			}
		}
		return $plan;
	}
}
