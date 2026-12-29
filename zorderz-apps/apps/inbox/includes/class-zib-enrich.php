<?php
/**
 * ZIB_Enrich — what is read out of a message as it is indexed: cleaned text, a one-line summary, and facts that can be
 * added up.
 *
 * The body of an indexed message is stored encrypted, so by itself it can be neither searched nor counted. This class
 * reads each indexed body ONCE, at ingest (no question, and no other mailbox, is in play there), and stores beside it
 * the cleaned text for search, a one-line summary, the facts (product and quantity, money, order numbers), and the
 * message's tags. No model is asked: everything here is a pattern, and a question later reads these fields, never the
 * raw body again.
 *
 * The parse methods (clean_body, extract_facts, deterministic_tags, is_automated_sender) are PURE (no WP / DB / Graph).
 * enrich_message() / backfill_batch() are the WP/DB seam; both fail SOFT: a bad parse or a DB hiccup logs and returns,
 * never breaking ingestion.
 *
 * WHAT A BUSINESS CALLS ITS THINGS. Quantities, units, colours, and sizes are read the same way for everybody. The count
 * nouns of its catalog (Item Engine) are added by themselves. Four filters add the rest, each empty by default:
 * `zib_enrich_count_nouns` (more count nouns), `zib_product_families` (several phrasings of one product, as one label),
 * `zib_product_hint_terms` (product words to look for near a quantity), and `zib_colour_words` (more colours). With none
 * of them a line is labelled by its own last words.
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Enrich {

	/** What is read out of a message, as a version: raised when that changes, so mail read before is read again. */
	const ENRICH_VER      = 3;

	/** Colours read in a line: the everyday ones. A business adds its own with `zib_colour_words` (colour_words()). */
	const COLOUR_WORDS     = array( 'black', 'white', 'gray', 'grey', 'silver', 'red', 'orange', 'yellow', 'green', 'blue', 'navy', 'purple', 'pink', 'brown', 'tan', 'beige', 'bronze', 'charcoal', 'clear' );
	/** The units a size is written in. */
	const SIZE_UNITS       = '"|\x{2033}|\x{201D}|\'|\x{2032}|\x{2019}|inch(?:es)?|in|feet|foot|ft|mm|cm|m';

	const MAX_CLEAN_CH     = 20000; // stored cleaned-body cap (retrieval + storage sanity)
	const MAX_EXTRACTS     = 40;    // per-message cap
	const GIST_CH          = 200;
	const BACKFILL_PER_TICK = 40;   // bounded re-enrich batch per cron tick

	// ── tables ──────────────────────────────────────────────────────
	private static function t_msg(): string { global $wpdb; return $wpdb->prefix . 'zib_messages'; }
	private static function t_ext(): string { global $wpdb; return $wpdb->prefix . 'zib_extracts'; }

	// ════════════════════════════════════════════════════════════════
	//  PURE parse layer (no WP / DB)
	// ════════════════════════════════════════════════════════════════

	/** HTML → plain text: drop script/style/comments, block tags → newlines, decode entities. PURE. */
	public static function html_to_text( string $html ): string {
		$s = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html );
		$s = preg_replace( '#<!--.*?-->#s', ' ', (string) $s );
		$s = preg_replace( '#<br\s*/?>#i', "\n", (string) $s );
		$s = preg_replace( '#</(p|div|tr|li|h[1-6]|table|blockquote|ul|ol)>#i', "\n", (string) $s );
		$s = strip_tags( (string) $s );
		$s = html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return (string) $s;
	}

	/**
	 * Cut quoted reply history so the cleaned text (and any excerpt) is the NEW content,
	 * not an old copy that would out-rank the real message. Truncates at the earliest of
	 * the common quote markers. PURE.
	 */
	public static function strip_quoted( string $text ): string {
		$markers = array(
			'/^\s*On .{1,180}\bwrote:\s*$/mi',            // Gmail/Apple "On <date>, X wrote:"
			'/^\s*-{2,}\s*Original Message\s*-{2,}/mi',    // Outlook
			'/^\s*-{2,}\s*Forwarded message\s*-{2,}/mi',   // Gmail forward
			'/^\s*_{5,}\s*$/m',                            // Outlook divider line
			'/^\s*From:\s?.{1,200}$(?=\s*^\s*(Sent|Date|To):)/mi', // Outlook header block
			'/^\s*Sent from my \w+/mi',                    // mobile sig-ish preface
		);
		$cut = strlen( $text );
		foreach ( $markers as $re ) {
			if ( preg_match( $re, $text, $m, PREG_OFFSET_CAPTURE ) ) {
				$cut = min( $cut, (int) $m[0][1] );
			}
		}
		// A run of >-quoted lines: cut from the first one if it starts a block.
		if ( preg_match( '/^\s*>.*(?:\n\s*>.*){1,}/m', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$cut = min( $cut, (int) $m[0][1] );
		}
		return ( $cut < strlen( $text ) ) ? substr( $text, 0, $cut ) : $text;
	}

	/** Drop a trailing signature block after the standard "-- " delimiter. Conservative. PURE. */
	public static function strip_signature( string $text ): string {
		if ( preg_match( '/^\s*--\s*$/m', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return substr( $text, 0, (int) $m[0][1] );
		}
		return $text;
	}

	/** Full deterministic clean: html→text, de-quote, de-sign, collapse whitespace, cap. PURE. */
	public static function clean_body( string $raw, string $format ): string {
		$s = ( 'html' === strtolower( $format ) ) ? self::html_to_text( $raw ) : $raw;
		$s = self::strip_quoted( $s );
		$s = self::strip_signature( $s );
		$s = str_replace( array( "\r\n", "\r" ), "\n", $s );
		$s = preg_replace( '/[ \t]+/', ' ', $s );          // horizontal runs
		$s = preg_replace( '/\n{3,}/', "\n\n", (string) $s ); // vertical runs
		$s = trim( (string) $s );
		if ( strlen( $s ) > self::MAX_CLEAN_CH ) {
			$s = substr( $s, 0, self::MAX_CLEAN_CH );
		}
		return $s;
	}

	/** One-line deterministic gist : first meaningful line, else the subject. PURE. */
	public static function first_line_gist( string $clean, string $subject ): string {
		foreach ( preg_split( '/\n+/', $clean ) as $line ) {
			$line = trim( $line );
			if ( strlen( $line ) >= 12 && preg_match( '/[a-z]/i', $line ) ) {
				return self::clip( $line, self::GIST_CH );
			}
		}
		return self::clip( trim( $subject ), self::GIST_CH );
	}

	/** Automated (machine) sender? Mirrors the gatekeeper's is_nonhuman spirit, kept local & pure. PURE. */
	public static function is_automated_sender( string $addr, string $from_name ): bool {
		$addr = strtolower( trim( $addr ) );
		if ( '' === $addr || false === strpos( $addr, '@' ) ) {
			return false;
		}
		list( $local, $domain ) = array_pad( explode( '@', $addr, 2 ), 2, '' );
		$tokens = '(?:no-?reply|do-?not-?reply|donotreply|noreply|notifications?|notify|mailer(?:-daemon)?|bounce[sd]?|postmaster|newsletter|updates?|alerts?|automated|system|mailer|marketing|news|info)';
		// whole-component match anywhere in the local part (so "analytics-noreply" is caught,
		// but "noreplyman" is NOT).
		if ( preg_match( '/(?:^|[._+-])' . $tokens . '(?:$|[._+-])/', $local ) ) {
			return true;
		}
		// automated subdomain label (mail./email./billing./notifications./bounce./send.)
		if ( preg_match( '/^(?:mail|email|billing|notifications?|mailer|bounce|send|reply|em|e)\./', $domain ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Deterministic structured extraction over the cleaned body + subject. Returns rows
	 * shaped for wp_zib_extracts (no ids). Bounded to MAX_EXTRACTS. PURE.
	 *
	 * @return array<int,array{kind:string,label:string,qty:?float,unit:string,amount:?float,currency:string,ref:string,raw_span:string,confidence:float}>
	 */
	public static function extract_facts( string $clean, string $subject ): array {
		$hay = $subject . "\n" . $clean;
		$out = array();

		// (1) money, in the business's own currency: $1,234.56 / $75
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$';
		$cur  = class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) ) : 'USD';
		if ( preg_match_all( '/' . preg_quote( $sign, '/' ) . '\s?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/u', $hay, $mm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $mm[1] as $i => $cap ) {
				$amt = (float) str_replace( ',', '', $cap[0] );
				$out[] = self::row( 'money', '', null, '', $amt, $cur, '', self::span( $hay, (int) $mm[0][ $i ][1] ), 0.90 );
			}
		}

		// (2) order / PO / invoice / confirmation reference
		if ( preg_match_all( '/\b(?:P\.?\s?O\.?|purchase order|order|invoice|inv|confirmation|conf|ref(?:erence)?)\s*(?:number|no\.?|#)?\s*[:#]?\s*([A-Z0-9][A-Z0-9\-]{2,})\b/i', $hay, $rm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $rm[1] as $i => $cap ) {
				$ref = trim( $cap[0] );
				if ( preg_match( '/[0-9]/', $ref ) ) { // require a digit so plain words don't match
					$out[] = self::row( 'order_ref', '', null, '', null, '', strtoupper( $ref ), self::span( $hay, (int) $rm[0][ $i ][1] ), 0.70 );
				}
			}
		}

		// (3) product + quantity — "3 boxes (of lamps)", "10 pieces", "2 bags of sand"
		$units = 'units?|pieces?|pcs?|box(?:es)?|cases?|bundles?|pallets?|sheets?|rolls?|yards?|yds?|feet|foot|ft|sq\.?\s?ft|sqft' . self::extra_nouns();
		if ( preg_match_all( '/\b([0-9]+(?:\.[0-9]+)?)\s+(' . $units . ')\b(?:\s+of\s+([a-z][a-z0-9\-\' ]{2,40}?))?(?=[\s.,;:!?)]|$)/i', $hay, $pm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $pm[1] as $i => $cap ) {
				$qty   = (float) $cap[0];
				$unit  = self::canon_unit( $pm[2][ $i ][0] );
				$label = isset( $pm[3][ $i ] ) ? self::norm_label( (string) $pm[3][ $i ][0] ) : '';
				if ( '' === $label ) {
					$label = self::product_hint( $hay, (int) $pm[0][ $i ][1] );
				}
				$out[] = self::row( 'product', $label, $qty, $unit, null, '', '', self::span( $hay, (int) $pm[0][ $i ][1] ), '' === $label ? 0.55 : 0.75 );
			}
		}

		// (4) a shop's line item, the quantity AFTER the noun: "Desk Lamp Box in Black × 1", "Shelf Case × 2", which
		// pattern (3) ("2 boxes") misses. Anchored on a unit noun + "× N": the product is named from the text before the
		// noun (canon_product()), colour + size are kept as a variant descriptor (stored in raw_span), and the message's
		// NEAREST order # goes along as ref, so the several confirmation / shipment / delivery emails about ONE order are
		// counted once (owner_aggregate groups by ref). × = U+00D7; plain "x"/"X" also accepted.
		$order_refs = array();
		if ( preg_match_all( '/\border\s*#?\s*([0-9]{3,})\b/i', $hay, $om, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $om[1] as $oc ) {
				$order_refs[] = array( 'ref' => (string) $oc[0], 'off' => (int) $oc[1] );
			}
		}
		if ( preg_match_all( '/\b(units?|pieces?|box(?:es)?|cases?|bundles?|sheets?|panels?|rolls?' . self::extra_nouns() . ')\b\s*(?:in\s+([a-z]+)\b\s*)?[\x{00D7}xX]\s*([0-9]{1,4})\b/iu', $hay, $em, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $em[3] as $i => $qcap ) {
				$noun_off = (int) $em[1][ $i ][1];
				$before   = substr( $hay, max( 0, $noun_off - 64 ), min( 64, $noun_off ) );
				$after    = substr( $hay, $noun_off, 120 );
				$qty      = (float) $qcap[0];
				$unit     = self::canon_unit( (string) $em[1][ $i ][0] );
				$label    = self::canon_product( $before . ' ' . (string) $em[1][ $i ][0] );
				$color    = ( isset( $em[2][ $i ] ) && '' !== (string) $em[2][ $i ][0] )
					? self::norm_color( (string) $em[2][ $i ][0] )
					: self::near_color( $before . ' ' . $after );
				$size     = self::near_size( $after );
				$ref      = self::nearest_ref( $order_refs, $noun_off );
				$variant  = trim( ( '' !== $color ? ucfirst( $color ) : '' ) . ( '' !== $size ? ( ( '' !== $color ? ' ' : '' ) . $size ) : '' ) );
				$out[]    = self::row( 'product', $label, $qty, $unit, null, '', $ref, ( '' !== $variant ? $variant : self::span( $hay, $noun_off ) ), '' !== $label ? 0.82 : 0.6 );
			}
		}

		if ( count( $out ) > self::MAX_EXTRACTS ) {
			$out = array_slice( $out, 0, self::MAX_EXTRACTS );
		}
		return $out;
	}

	/**
	 * The message's tags: a subset of the global seed set (tag_keys). PURE.
	 *
	 * @return string[]
	 */
	public static function deterministic_tags( string $clean, string $subject, string $from_addr, string $from_name, string $direction, string $class, bool $has_attachments, array $facts ): array {
		$h    = strtolower( $subject . "\n" . $clean );
		$tags = array();
		$auto = self::is_automated_sender( $from_addr, $from_name );

		if ( $auto ) { $tags[] = 'automated'; }
		if ( preg_match( '/\b(invoice|billed|amount due|balance due)\b/', $h ) ) { $tags[] = 'invoice'; }
		if ( preg_match( '/\b(receipt|payment received|thanks? for your payment|paid in full)\b/', $h ) ) { $tags[] = 'receipt'; }
		if ( preg_match( '/\b(order confirmation|your order|order #|order number|purchase order|\bp\.?o\.?\b)\b/', $h ) ) { $tags[] = 'order'; }
		if ( preg_match( '/\b(quote|estimate|pricing|proposal)\b/', $h ) ) { $tags[] = 'quote'; }
		if ( preg_match( '/\b(shipped|shipment|tracking|out for delivery|delivered|in transit|carrier)\b/', $h ) ) { $tags[] = 'shipping'; }
		if ( preg_match( '/\b(appointment|install date|installation|schedule|reschedule|calendar|book(ed|ing)?)\b/', $h ) ) { $tags[] = 'scheduling'; }
		if ( preg_match( '/\b(complaint|unhappy|disappointed|refund|wrong|damaged|defective|not satisfied|issue with)\b/', $h ) ) { $tags[] = 'complaint'; }
		if ( preg_match( '/\b(new form submission|new lead|new inquiry|contact request|quote request)\b/', $h ) ) { $tags[] = 'lead'; }
		if ( preg_match( '/\b(unsubscribe|newsletter|% off|sale ends|limited time|shop now)\b/', $h ) ) { $tags[] = 'marketing'; }
		if ( preg_match( '/\b(follow(?:ing)?[ -]up|checking in|circling back|any update|still waiting|just wanted to)\b/', $h ) ) { $tags[] = 'follow-up'; }
		if ( preg_match( '/\b(support|help|ticket|case #|troubleshoot)\b/', $h ) ) { $tags[] = 'support'; }

		// transaction if any commercial fact was extracted
		foreach ( $facts as $f ) {
			if ( in_array( $f['kind'], array( 'money', 'order_ref', 'product' ), true ) ) { $tags[] = 'transaction'; break; }
		}
		// vendor: an external sender in a commercial thread that isn't a marketing blast
		if ( 'external' === $class && in_array( 'transaction', $tags, true ) && ! in_array( 'marketing', $tags, true ) ) {
			$tags[] = 'vendor';
		}
		// conversation: a real human exchange (not automated, has a real counterparty)
		if ( ! $auto && '' !== trim( $from_addr ) && ! in_array( 'marketing', $tags, true ) ) {
			$tags[] = 'conversation';
		}

		return array_values( array_unique( $tags ) );
	}

	// ── pure helpers ────────────────────────────────────────────────

	private static function row( string $kind, string $label, ?float $qty, string $unit, ?float $amount, string $currency, string $ref, string $raw_span, float $confidence ): array {
		return array(
			'kind' => $kind, 'label' => $label, 'qty' => $qty, 'unit' => $unit,
			'amount' => $amount, 'currency' => $currency, 'ref' => $ref,
			'raw_span' => $raw_span, 'confidence' => $confidence,
		);
	}

	/**
	 * The business's own count nouns ("|nouns?|…"): the unit nouns of the Item Engine's countable items, plus any
	 * the `zib_enrich_count_nouns` filter adds. Each entry is a singular noun; its plural is matched too.
	 * Empty catalog and no filter: nothing is added.
	 */
	private static function extra_nouns(): string {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$nouns = array();
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'count_categories' ) ) {
			foreach ( (array) ZDZ_Item_Engine::count_categories() as $meta ) {
				if ( ! empty( $meta['unit_noun_singular'] ) ) {
					$nouns[] = (string) $meta['unit_noun_singular'];
				}
			}
		}
		$out = '';
		foreach ( array_unique( (array) apply_filters( 'zib_enrich_count_nouns', $nouns ) ) as $n ) {
			$n = strtolower( trim( (string) $n ) );
			if ( preg_match( '/^[a-z][a-z \-]{1,30}$/', $n ) ) {
				$out .= '|' . preg_quote( $n, '/' ) . 's?';
			}
		}
		$cache = $out;
		return $out;
	}

	public static function canon_unit( string $u ): string {
		$u = strtolower( trim( $u ) );
		$map = array(
			'unit' => 'units', 'piece' => 'pieces', 'pc' => 'pieces', 'pcs' => 'pieces', 'box' => 'boxes', 'case' => 'cases',
			'bundle' => 'bundles', 'pallet' => 'pallets', 'sheet' => 'sheets', 'roll' => 'rolls',
			'yard' => 'yards', 'yd' => 'yards', 'yds' => 'yards', 'foot' => 'feet', 'ft' => 'feet',
			'sqft' => 'sqft', 'sq ft' => 'sqft', 'sq.ft' => 'sqft',
		);
		$u = preg_replace( '/\s+/', ' ', $u );
		if ( isset( $map[ $u ] ) ) { return $map[ $u ]; }
		$sing = rtrim( $u, 's' );
		return isset( $map[ $sing ] ) ? $map[ $sing ] : $u;
	}

	private static function norm_label( string $s ): string {
		$s = strtolower( trim( $s ) );
		$s = preg_replace( '/\b(the|a|an|our|your|my|some|these|those)\b\s*/', '', $s );
		$s = preg_replace( '/[^a-z0-9\- ]/', '', (string) $s );
		$s = trim( preg_replace( '/\s+/', ' ', (string) $s ) );
		return self::clip( $s, 120 );
	}

	/**
	 * Name the product in a phrase. A business that writes one product several ways gives the
	 * `zib_product_families` filter a list of
	 *   [ [ 'pattern' => <regex, no delimiters>, 'label' => <one name for it> ], ... ]
	 * so they count as one. Without a match: the last few words before
	 * the unit noun, normalised. PURE.
	 */
	public static function canon_product( string $s ): string {
		$t = strtolower( $s );
		$families = apply_filters( 'zib_product_families', array() );
		foreach ( (array) $families as $fam ) {
			$pat = is_array( $fam ) && isset( $fam['pattern'] ) ? (string) $fam['pattern'] : '';
			$lab = is_array( $fam ) && isset( $fam['label'] ) ? (string) $fam['label'] : '';
			// A site's own patterns; a malformed one is skipped
			// (@preg_match returns false), never fatal.
			if ( '' !== $pat && '' !== $lab && @preg_match( '/' . $pat . '/', $t ) === 1 ) {
				return $lab;
			}
		}
		$t = preg_replace( '/\b(order|summary|items?|shipment|in|the|your|a|an|of|x)\b/', ' ', $t );
		$w = array_values( array_filter( preg_split( '/\s+/', trim( (string) $t ) ) ) );
		return self::norm_label( implode( ' ', array_slice( $w, -4 ) ) );
	}

	/** The colours a line may name: the everyday ones, and the business's own (`zib_colour_words`: single words). @return string[] */
	public static function colour_words(): array {
		$own = array();
		foreach ( function_exists( 'apply_filters' ) ? (array) apply_filters( 'zib_colour_words', array() ) : array() as $w ) {
			$w = strtolower( trim( (string) $w ) );
			if ( preg_match( '/^[a-z]{2,30}$/', $w ) ) {
				$own[] = $w;
			}
		}
		return array_values( array_unique( array_merge( self::COLOUR_WORDS, $own ) ) );
	}

	private static function norm_color( string $c ): string {
		$c = strtolower( trim( $c ) );
		return in_array( $c, self::colour_words(), true ) ? $c : '';
	}

	private static function near_color( string $win ): string {
		return preg_match( '/\b(' . implode( '|', self::colour_words() ) . ')\b/i', $win, $m ) ? strtolower( $m[1] ) : '';
	}

	/** A size near the item. PURE. */
	private static function near_size( string $win ): string {
		return self::size_in( $win, "\u{00D7}" );
	}

	/**
	 * The first size in a text, with the units it was written with and no other: `12" x 2'` is `12"×2'`, "120 x 80 cm" is
	 * "120×80 cm", and "10x20" stays "10×20". '' when there is none. $by is what stands between the two numbers. PURE.
	 */
	public static function size_in( string $s, string $by ): string {
		$n = '([0-9]{1,4}(?:\.[0-9]{1,2})?)';
		if ( ! preg_match( '/\b' . $n . '\s*(' . self::SIZE_UNITS . ')?\s*[x\x{00D7}]\s*' . $n . '(?:\s*(' . self::SIZE_UNITS . ')(?![a-z]))?(?![0-9])/iu', $s, $m ) ) {
			return '';
		}
		$a = self::size_unit( (string) ( $m[2] ?? '' ) );
		$b = self::size_unit( (string) ( $m[4] ?? '' ) );
		if ( strlen( $a ) > 1 || strlen( $b ) > 1 ) { // metric: said once, at the end
			return $m[1] . ( '' !== $b && '' !== $a && $a !== $b ? $a : '' ) . $by . $m[3] . ( '' !== $b ? $b : $a );
		}
		return $m[1] . $a . $by . $m[3] . $b;
	}

	/** A unit of a size in one spelling: `"`, `'`, " mm", " cm", " m", or '' for none. PURE. */
	private static function size_unit( string $u ): string {
		$u = strtolower( trim( $u ) );
		if ( in_array( $u, array( 'mm', 'cm', 'm' ), true ) ) {
			return ' ' . $u;
		}
		if ( in_array( $u, array( '"', "\u{2033}", "\u{201D}", 'in', 'inch', 'inches' ), true ) ) {
			return '"';
		}
		return '' === $u ? '' : "'";
	}

	/** The order # nearest (by offset) to a product span, for de-dup at aggregation time. PURE. */
	private static function nearest_ref( array $order_refs, int $off ): string {
		$best = ''; $bestd = PHP_INT_MAX;
		foreach ( $order_refs as $o ) {
			$d = abs( (int) $o['off'] - $off );
			if ( $d < $bestd ) { $bestd = $d; $best = (string) $o['ref']; }
		}
		return $best;
	}

	/**
	 * A product word near a quantity when the line says no "of <product>". The words come from the
	 * `zib_product_hint_terms` filter, a flat list; without it, '' (no product is named). PURE.
	 */
	private static function product_hint( string $hay, int $offset ): string {
		$terms = apply_filters( 'zib_product_hint_terms', array() );
		if ( empty( $terms ) || ! is_array( $terms ) ) {
			return '';
		}
		$parts = array();
		foreach ( $terms as $term ) {
			$term = trim( (string) $term );
			if ( '' !== $term ) {
				$parts[] = preg_quote( $term, '/' );
			}
		}
		if ( empty( $parts ) ) {
			return '';
		}
		$win = strtolower( substr( $hay, max( 0, $offset - 40 ), 120 ) );
		if ( preg_match( '/\b(' . implode( '|', $parts ) . ')\b/', $win, $m ) ) {
			return self::norm_label( $m[1] );
		}
		return '';
	}

	private static function span( string $hay, int $offset ): string {
		return self::clip( trim( substr( $hay, max( 0, $offset - 8 ), 96 ) ), 160 );
	}

	/**
	 * UTF-8-safe clamp for a DB-bound / JSON-bound short field. The byte-based clip() can slice
	 * through a multi-byte character, leaving an invalid UTF-8 tail that BOTH wp_json_encode()
	 * (returns false) and MySQL (wpdb: "contains invalid data") reject — a cause of gist-write
	 * failures that leave messages stuck unenriched and re-selected on every cron tick. Repairs
	 * ill-formed bytes and truncates on a CHARACTER boundary, so the result is always valid UTF-8
	 * within $max characters. PURE.
	 */
	public static function clip_utf8( string $s, int $max ): string {
		if ( function_exists( 'mb_scrub' ) ) {
			$s = mb_scrub( $s, 'UTF-8' );
		} elseif ( function_exists( 'mb_convert_encoding' ) ) {
			$s = (string) mb_convert_encoding( $s, 'UTF-8', 'UTF-8' );
		}
		if ( function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $s, 'UTF-8' ) > $max ) {
				$s = mb_substr( $s, 0, $max, 'UTF-8' );
			}
			return rtrim( $s );
		}
		// No mbstring (rare): byte-clip, then drop any trailing partial multi-byte sequence so the
		// stored tail is never a split character.
		if ( strlen( $s ) > $max ) {
			$s = substr( $s, 0, $max );
			while ( '' !== $s && ( ord( $s[ strlen( $s ) - 1 ] ) & 0xC0 ) === 0x80 ) {
				$s = substr( $s, 0, -1 );
			}
			if ( '' !== $s && ( ord( $s[ strlen( $s ) - 1 ] ) & 0x80 ) !== 0 ) {
				$s = substr( $s, 0, -1 );
			}
		}
		return rtrim( $s );
	}

	private static function clip( string $s, int $len ): string {
		// Never cut inside a multi-byte character: an invalid UTF-8 tail breaks wp_json_encode() and the DB write.
		return self::clip_utf8( $s, $len );
	}

	// ════════════════════════════════════════════════════════════════
	//  WP / DB seam (fail-soft)
	// ════════════════════════════════════════════════════════════════

	/**
	 * Enrich ONE message and persist its card / extracts / tags. Fail-soft.
	 *
	 * @param int    $message_id  the wp_zib_messages row.
	 * @param array  $ctx         { owner_user_id, account_id, subject, from_addr, from_name,
	 *                             direction, class, has_attachments, received_at }
	 * @param string $body_content raw body (plaintext for new ingest; decrypted for backfill).
	 * @param string $body_format 'text' | 'html'
	 */
	public static function enrich_message( int $message_id, array $ctx, string $body_content, string $body_format ): void {
		global $wpdb;
		try {
			$owner   = (int) ( $ctx['owner_user_id'] ?? 0 );
			$account = (int) ( $ctx['account_id'] ?? 0 );
			$subject = (string) ( $ctx['subject'] ?? '' );
			if ( $message_id <= 0 || $owner <= 0 ) {
				return;
			}

			$clean = self::clean_body( $body_content, $body_format );
			$gist  = self::first_line_gist( $clean, $subject );
			$facts = self::extract_facts( $clean, $subject );
			$tags  = self::deterministic_tags(
				$clean, $subject,
				(string) ( $ctx['from_addr'] ?? '' ), (string) ( $ctx['from_name'] ?? '' ),
				(string) ( $ctx['direction'] ?? 'in' ), (string) ( $ctx['class'] ?? 'external' ),
				! empty( $ctx['has_attachments'] ), $facts
			);

			// card_enc: the summary and the facts as JSON, ENCRYPTED at rest.
			$card = wp_json_encode( array(
				'v'         => self::ENRICH_VER,
				'gist'      => $gist,
				'products'  => self::cardit( $facts, 'product' ),
				'money'     => self::cardit( $facts, 'money' ),
				'orders'    => self::cardit( $facts, 'order_ref' ),
				'tags'      => $tags,
			) );

			$ok = $wpdb->update(
				self::t_msg(),
				array(
					'body_clean_text' => $clean,
					'gist'            => self::clip_utf8( $gist, 512 ),
					'card_enc'        => ZIB_Crypto::encrypt( (string) $card ),
					'enrich_ver'      => self::ENRICH_VER,
					'enriched_at'     => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => $message_id ),
				array( '%s', '%s', '%s', '%d', '%s' ),
				array( '%d' )
			);
			// A SILENT update failure (wpdb::update returns false without throwing) would leave
			// enrich_ver unchanged, so this row is re-selected on EVERY cron tick — an invisible,
			// non-converging backfill loop that still logs a positive "backfilled" count. Name the DB
			// cause when it happens.
			if ( false === $ok && defined( 'WP_DEBUG' ) && WP_DEBUG && '' !== (string) $wpdb->last_error ) {
				error_log( 'ZIB Enrich: message ' . $message_id . ' UPDATE failed (enrich_ver NOT advanced): ' . $wpdb->last_error );
			}

			self::persist_extracts( $message_id, $owner, $account, (string) ( $ctx['received_at'] ?? null ), $facts );

			if ( class_exists( 'ZIB_Tags' ) ) {
				ZIB_Tags::assign_seed( $message_id, $owner, $tags, 'deterministic' );
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'ZIB Enrich: message ' . $message_id . ' failed: ' . $e->getMessage() );
			}
		}
	}

	/** Re-enrich already-indexed mail in bounded batches (cron). Returns rows processed. */
	public static function backfill_batch( int $limit = self::BACKFILL_PER_TICK ): int {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT id, owner_user_id, account_id, subject, from_addr, from_name, direction, class,
			        has_attachments, received_at, body_enc, body_format
			 FROM ' . self::t_msg() . '
			 WHERE enrich_ver < %d AND body_enc IS NOT NULL AND body_enc <> \'\'
			 ORDER BY received_at DESC
			 LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			self::ENRICH_VER, max( 1, $limit )
		) );
		$n = 0;
		foreach ( $rows as $r ) {
			$body = ZIB_Crypto::decrypt( (string) $r->body_enc );
			self::enrich_message( (int) $r->id, array(
				'owner_user_id'   => (int) $r->owner_user_id,
				'account_id'      => (int) $r->account_id,
				'subject'         => (string) $r->subject,
				'from_addr'       => (string) $r->from_addr,
				'from_name'       => (string) $r->from_name,
				'direction'       => (string) $r->direction,
				'class'           => (string) $r->class,
				'has_attachments' => (int) $r->has_attachments,
				'received_at'     => (string) $r->received_at,
			), $body, (string) $r->body_format );
			$n++;
		}
		if ( $n > 0 && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// Log the REMAINING unenriched count so convergence is observable at a glance — a shrinking
			// number is a healthy backlog draining; a number that stays FLAT tick after tick means the
			// same rows are being re-processed (a stuck loop — see the UPDATE-failed log above for the DB
			// cause). Indexed by idx_enrich_ver, so this is cheap.
			$remaining = (int) $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM ' . self::t_msg() . ' WHERE enrich_ver < %d AND body_enc IS NOT NULL AND body_enc <> \'\'', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::ENRICH_VER
			) );
			error_log( 'ZIB Enrich: backfilled ' . $n . ' message(s) to enrich_ver ' . self::ENRICH_VER . '; ' . $remaining . ' still unenriched' );
		}
		return $n;
	}

	// ── persistence helpers ─────────────────────────────────────────

	private static function persist_extracts( int $message_id, int $owner, int $account, ?string $received_at, array $facts ): void {
		global $wpdb;
		// Idempotent re-enrich: clear this message's prior extracts first.
		$wpdb->delete( self::t_ext(), array( 'message_id' => $message_id ), array( '%d' ) );
		foreach ( $facts as $f ) {
			$wpdb->insert( self::t_ext(), array(
				'message_id'    => $message_id,
				'owner_user_id' => $owner,
				'account_id'    => $account,
				'kind'          => (string) $f['kind'],
				'label'         => (string) $f['label'],
				'qty'           => isset( $f['qty'] ) ? $f['qty'] : null,
				'unit'          => (string) $f['unit'],
				'amount'        => isset( $f['amount'] ) ? $f['amount'] : null,
				'currency'      => (string) $f['currency'],
				'ref'           => (string) $f['ref'],
				'raw_span'      => (string) $f['raw_span'],
				'confidence'    => (float) $f['confidence'],
				'source'        => 'deterministic',
				'received_at'   => ( $received_at !== '' ) ? $received_at : null,
			) );
		}
	}

	/** Compact a fact kind into a card-friendly list. */
	private static function cardit( array $facts, string $kind ): array {
		$out = array();
		foreach ( $facts as $f ) {
			if ( $f['kind'] !== $kind ) { continue; }
			if ( 'product' === $kind ) {
				$out[] = array( 'label' => $f['label'], 'qty' => $f['qty'], 'unit' => $f['unit'] );
			} elseif ( 'money' === $kind ) {
				$out[] = array( 'amount' => $f['amount'], 'currency' => $f['currency'] );
			} else {
				$out[] = array( 'ref' => $f['ref'] );
			}
		}
		return $out;
	}
}
