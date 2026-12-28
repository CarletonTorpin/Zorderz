<?php
/**
 * ZRCPT_Pack -- Receipts' part of an Identity Pack: the business's own sentences, what it prints about its materials,
 * how it says where the work was, and three of its rules. Each value is checked by the same check the receipt uses (ZRCPT_Receipt_Builder), shown
 * in the pack's preview, written on apply and put back exactly on revert (ZDZ_Identity_Pack::option_consumer()).
 *
 *   voice.yml
 *     receipts:
 *       wording:                          # one sentence per key; a key left out keeps the neutral sentence
 *         headline: "{count} delivered to {address}."
 *         warranty: "Call us within a year of {date} if anything is wrong."
 *         thanks: "Thank you, {business}"
 *         closing_line: "Tax included."
 *         link_label: "Receipt"         # the name of the line on the invoice that holds the receipt's link
 *         # the keys, and the {names} each may use: ZRCPT_Receipt_Builder::WORDING
 *   catalog.yml
 *     receipts:
 *       item: example_rug                # receipts are for jobs with this catalog item ("" = any completed job)
 *       cards:                            # what a receipt prints about a material
 *         - title: "Example rug"
 *           item: example_rug            # shown when the receipt is about it, or a line names it
 *           # or  match: [ example rug ]    words of an invoice line   ·   always: true   on every receipt
 *           subtitle: "Woven by hand"
 *           url: "https://example.com/rug"
 *           badge: "New this year"
 *           documents:
 *             - name: "Care sheet"
 *               note: "Hand wash only"
 *           specifications:
 *             - label: "Size"
 *               value: "100 x 200 cm"
 *           about: "A few words about it."
 *           note: "A closing line."
 *           pairs:                        # rows for what goes with it, when a line or a note names it
 *             - match: [ felt mat ]
 *               rows:
 *                 - label: "Mat"
 *                   value: "Felt"
 *           grades:                       # it comes in more than one grade: the form asks, or reads it from the job
 *             - id: heavy                 # its name, as in Prep
 *               title: "Heavy weave"
 *               match: [ heavy weave ]    # its words in a line or a note; never a number alone
 *               specifications:           # the rows of the card that depend on it
 *                 - label: "Weight"
 *                   value: "2 kg a square meter"
 *               details: []               # rows printed only when more than one grade was used
 *           usual_grade: ""               # the one to state when nothing names another; "" = then none is stated
 *           colours: []                   # the same shape, without details; and usual_colour
 *       line_words:                       # words of an invoice line => where the work was, in the receipt's words
 *         - match: [ study, office ]
 *           say: "the study"
 *
 *   rules.yml
 *     receipts:
 *       list_lines: true                 # list what the invoice's lines are called
 *       photo_days: 180                  # photos of the last so many days can be chosen (1 to 1100)
 *       without_photos: false            # a receipt may be made without a photo; it says so
 *
 * A list the pack sets replaces the one there. A list with an entry that cannot be read is refused whole, with the reason
 * for each: a card that quietly went missing would leave a hole in what customers are told. An empty list empties it.
 *
 * Not from a pack: how photos load, who may read an uploaded invoice, and test receipts in Privacy View. An administrator
 * chooses those in the Receipts settings.
 *
 * An administrator changes the same words on Receipts → Words, and the three rules in the Receipts settings.
 *
 * Registered on the Identity Pack's consumer registry (`zdz_identity_pack_consumers`).
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Pack {

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		$label                             = __( 'Receipts', 'zorderz' );
		$consumers['receipts-wording']   = ZDZ_Identity_Pack::option_consumer( $label, 'voice', array( 'receipts.wording' ), array( __CLASS__, 'plan_wording' ) );
		$consumers['receipts-materials'] = ZDZ_Identity_Pack::option_consumer( $label, 'catalog', array( 'receipts.item', 'receipts.cards', 'receipts.line_words' ), array( __CLASS__, 'plan_materials' ) );
		$consumers['receipts-rules']     = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'receipts.list_lines', 'receipts.photo_days', 'receipts.without_photos' ), array( __CLASS__, 'plan_rules' ) );
		return $consumers;
	}

	/** rules.yml receipts -> three of the Receipts settings (option zrcpt_options). What is already so is no change. */
	public static function plan_rules( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$now  = ZRCPT_Receipt::get_options();
		foreach ( array( 'list_lines', 'without_photos' ) as $key ) {
			if ( ! array_key_exists( "receipts.$key", $data ) ) {
				continue;
			}
			$v = $data[ "receipts.$key" ];
			if ( ! in_array( $v, array( true, false, 0, 1, '0', '1' ), true ) ) {
				$plan['refused'][] = array( 'path' => "receipts.$key", 'why' => __( 'true or false.', 'zorderz' ) );
			} elseif ( (bool) $v !== ! empty( $now[ $key ] ) ) {
				ZDZ_Identity_Pack::plan_key( $plan, "receipts.$key", ZRCPT_Receipt::OPTION_KEY, $key, $v ? 1 : 0 );
			}
		}
		if ( array_key_exists( 'receipts.photo_days', $data ) ) {
			if ( ! ZRCPT_Media::days_ok( $data['receipts.photo_days'] ) ) {
				/* translators: 1: the smallest number of days, 2: the largest */
				$plan['refused'][] = array( 'path' => 'receipts.photo_days', 'why' => sprintf( __( 'A whole number from %1$d to %2$d.', 'zorderz' ), 1, ZRCPT_Media::MAX_LOOKBACK ) );
			} elseif ( (int) $data['receipts.photo_days'] !== (int) $now['photo_days'] ) {
				ZDZ_Identity_Pack::plan_key( $plan, 'receipts.photo_days', ZRCPT_Receipt::OPTION_KEY, 'photo_days', (int) $data['receipts.photo_days'] );
			}
		}
		return $plan;
	}

	/** voice.yml receipts.wording -> the sentences ZRCPT_Receipt_Builder reads (option zrcpt_wording), one at a time. */
	public static function plan_wording( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'receipts.wording';
		$raw  = $data[ $path ] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => __( 'A map: which sentence => what it says.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, $path, $raw, array_keys( ZRCPT_Receipt_Builder::WORDING ) );
		foreach ( array_intersect_key( $raw, ZRCPT_Receipt_Builder::WORDING ) as $key => $value ) {
			$s = ZRCPT_Receipt_Builder::sentence( (string) $key, is_scalar( $value ) ? (string) $value : $value, $why );
			if ( null === $s ) {
				$plan['refused'][] = array( 'path' => "$path.$key", 'why' => $why );
				continue;
			}
			ZDZ_Identity_Pack::plan_key( $plan, "$path.$key", ZRCPT_Receipt_Builder::WORDING_OPTION, (string) $key, $s );
		}
		return $plan;
	}

	/** catalog.yml receipts.item, .cards and .line_words -> what the receipts are for, the cards, and where the work was. */
	public static function plan_materials( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		if ( array_key_exists( 'receipts.item', $data ) ) {
			$item = $data['receipts.item'];
			if ( ( null !== $item && ! is_scalar( $item ) ) || ! preg_match( '/\A[a-z0-9_\-]{0,80}\z/', (string) $item ) ) {
				$plan['refused'][] = array( 'path' => 'receipts.item', 'why' => __( 'The id of one catalog item, or "" for any completed job.', 'zorderz' ) );
			} else {
				$now = get_option( ZRCPT_Receipt::OPTION_KEY, array() );
				if ( (string) $item !== (string) ( is_array( $now ) ? ( $now['item_tag'] ?? '' ) : '' ) ) { // none set and "" are the same
					ZDZ_Identity_Pack::plan_key( $plan, 'receipts.item', ZRCPT_Receipt::OPTION_KEY, 'item_tag', (string) $item );
				}
			}
		}
		self::plan_list( $plan, $data, 'receipts.cards', ZRCPT_Receipt_Builder::CARDS_OPTION, ZRCPT_Receipt_Builder::MAX_CARDS, array( __CLASS__, 'card' ) );
		self::plan_list( $plan, $data, 'receipts.line_words', ZRCPT_Receipt_Builder::WHERE_OPTION, ZRCPT_Receipt_Builder::MAX_WHERE, array( 'ZRCPT_Receipt_Builder', 'where_row' ) );
		return $plan;
	}

	/** One card, by the receipt's own check, which passes over a key it does not know: here such a key is refused, by its name. */
	public static function card( $raw, &$why = '' ): ?array {
		$known = ZRCPT_Receipt_Builder::card( $raw, $why );
		$other = null === $known ? array() : array_diff( array_map( 'strval', array_keys( $raw ) ), array_keys( $known ), ZRCPT_Grades::KEYS );
		if ( $other ) {
			/* translators: %s: a key somebody wrote in a card */
			$why = sprintf( __( 'A card has no "%s".', 'zorderz' ), reset( $other ) );
			return null;
		}
		return $known;
	}

	/** A list whose every entry the receipt's own check reads, or nothing of it. */
	private static function plan_list( array &$plan, array $data, string $path, string $option, int $max, callable $check ): void {
		if ( ! array_key_exists( $path, $data ) ) {
			return;
		}
		$raw = $data[ $path ];
		if ( null === $raw || '' === $raw ) {
			$raw = array();
		}
		if ( ! is_array( $raw ) || ( $raw && array_keys( $raw ) !== range( 0, count( $raw ) - 1 ) ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => __( 'A list.', 'zorderz' ) );
			return;
		}
		if ( count( $raw ) > $max ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( /* translators: %d: a number */ __( 'At most %d.', 'zorderz' ), $max ) );
			return;
		}
		$out = array();
		$bad = array();
		foreach ( $raw as $i => $entry ) {
			$why  = '';
			$read = $check( $entry, $why ); // by name, so $why comes back
			if ( null === $read ) {
				$bad[] = array( 'path' => $path . '.' . ( $i + 1 ), 'why' => $why );
				continue;
			}
			$out[] = $read;
		}
		if ( $bad ) {
			$plan['refused'] = array_merge( $plan['refused'], $bad );
			return;
		}
		$now = get_option( $option, null );
		if ( null === $now && ! $out ) {
			return; // none set and an empty list are the same
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, $option, $out );
	}
}
