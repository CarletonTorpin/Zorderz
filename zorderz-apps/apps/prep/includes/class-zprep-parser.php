<?php
/**
 * Zorderz Prep — measurement parser.
 *
 * Turns a free-form CRM measurement note into structured cut records: what the reader is told, and how its answer is
 * read. Asking is ZPREP_AI's (customer details coded, a second road when the first gives nothing), and both roads are
 * given these same instructions and have their answers read here, by finish_parse().
 *
 * The instructions are put together when they are needed: the business's own names for its pieces (Item Engine, those of
 * its prep work), the colours of its rolls, how it names the places pieces go to, and how measurements are written. With an
 * empty catalog the reader answers with the word the note uses, and that is what the piece is called.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Parser {

	/** What an answer starts with, before its JSON. */
	const SENTINEL = 'ZDZ-BEGIN-JSON';

	/** Prep's own words that open the message a note is sent in. */
	const NOTE_LEAD = 'Parse this CRM note into the JSON schema. Strip all pricing, use inches for dimensions, and start your reply with ' . self::SENTINEL . " then a newline then the JSON.\n\n---\n\n";

	/** Can anything read here (the site's Ai, or its model gateway)? */
	public function is_ready(): bool {
		return ZPREP_AI::ready();
	}

	/** A reader's answer -> the parsed structure, or null when it holds none. The same for whoever answered. */
	public function finish_parse( string $text ): ?array {
		if ( '' === trim( $text ) || 0 === strpos( $text, 'Error:' ) ) {
			return null;
		}

		// Strip everything up to and including the sentinel, if present.
		$pos = stripos( $text, self::SENTINEL );
		if ( false !== $pos ) {
			$text = substr( $text, $pos + strlen( self::SENTINEL ) );
		}

		$json = $this->extract_json( $text );
		if ( ! is_array( $json ) ) {
			return null;
		}

		if ( isset( $json['measurements'] ) && is_array( $json['measurements'] ) ) {
			$sign  = preg_quote( class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$', '/' );
			$price = '/[@=]\s*(?:\$|' . $sign . ')\s*[0-9]+(?:[.,][0-9]+)*/';
			$rows  = array();
			foreach ( $json['measurements'] as $m ) {
				if ( ! is_array( $m ) ) {
					continue;
				}
				// Hard-strip any pricing that leaked into source_line.
				if ( isset( $m['source_line'] ) ) {
					$m['source_line'] = preg_replace( $price, '', (string) $m['source_line'] );
					$m['source_line'] = trim( preg_replace( '/\s{2,}/', ' ', (string) $m['source_line'] ) );
				}
				$m['shape'] = $this->validate_shape( $m['shape'] ?? 'rectangle' );
				$m['kind']  = $this->resolve_kind( $m );
				$rows[]     = $m;
			}
			$json['measurements'] = $rows;
		}

		return $json;
	}

	/**
	 * Bind classification to the Item Engine. When the catalog matches the line to a
	 * cuttable item, use that item id as the kind (so downstream labels/defaults come from
	 * the catalog). Otherwise the reader's own word for it.
	 */
	private function resolve_kind( array $m ): string {
		$token = trim( (string) ( $m['kind'] ?? '' ) );
		$text  = trim( ( (string) ( $m['source_line'] ?? '' ) ) . ' ' . ( (string) ( $m['notes'] ?? '' ) ) . ' ' . $token );

		$opts = array();
		$sub  = ZPREP_Settings::queue_subtype();
		if ( '' !== $sub ) {
			$opts['subtype'] = $sub;
		}
		$item = ZPREP_Settings::item_match( $text, $opts );
		if ( is_array( $item ) && ! empty( $item['id'] ) ) {
			return (string) $item['id'];
		}
		$token = trim( (string) preg_split( '/[ \t]+[\-–—][ \t]+|[,;(]/u', $token . ' ' )[0] );   // a whole description: the name it opens with
		$token = sanitize_key( str_replace( ' ', '_', $token ) );
		return '' !== $token ? substr( $token, 0, 60 ) : 'custom';
	}

	/** The shapes Prep can lay out, and the words of a line that name each. A rectangle is what no line has to name. */
	const SHAPES = array(
		'rectangle'   => '',
		'circle'      => 'a circle, or a round piece',
		'half_circle' => 'half of a circle',
	);

	private function validate_shape( $shape ): string {
		$shape = strtolower( trim( (string) $shape ) );
		return isset( self::SHAPES[ $shape ] ) ? $shape : 'rectangle';
	}

	/** What the reader is told of the shapes. One the business buys ready-made (ZPREP_Settings::bought_shapes) is only for a piece that is. */
	private static function shape_rules(): string {
		$bought = ZPREP_Settings::bought_shapes();
		$rules  = array();
		foreach ( self::SHAPES as $shape => $words ) {
			if ( '' !== $words ) {
				$rules[] = '"' . $shape . '" only where it says ' . $words . ( in_array( $shape, $bought, true ) ? ' that comes ready-made' : '' );
			}
		}
		return implode( '; ', $rules ) . '; "rectangle" for everything else.';
	}

	/**
	 * What the reader is told.
	 */
	public function system_prompt(): string {
		$business = ZPREP_Settings::letterhead();
		$colors   = ZPREP_Settings::roll_colors();
		$color_a  = $colors[0];
		$color_b  = $colors[1] ?? 'white';
		$color_list = implode( '" | "', array_map( 'strval', $colors ) );

		$vocab_block = $this->kind_vocabulary_block();

		$s  = "You extract fabrication measurements from a CRM measurement note for {$business}.\n\n";
		$s .= 'Output strict JSON only. No prose. Start your reply with the exact token ' . self::SENTINEL . ", then a newline, then the JSON.\n\n";
		$s .= "The note is usually a structured estimate block with detailed line items in the form:\n";
		$s .= "  N. <Piece type name> — <free-form description, may say where the piece goes> [<W>\" x <H>\"] × <qty>\n\n";
		$s .= "ADJUSTMENT NOTES (read every note; the field notes are the source of truth):\n";
		$s .= "The input may contain a BASE MEASUREMENTS block and separate ADJUSTMENT NOTES. Start from the base line items, then APPLY each adjustment to produce the FINAL measurements:\n";
		$s .= "  • \"one more <type>\" / \"add 1 <type>\"        → INCREASE that item's qty.\n";
		$s .= "  • \"N total <type>\", \"make it N\"              → SET that item's qty to N.\n";
		$s .= "  • \"drop the <type>\", \"remove the <type>\"      → REMOVE / zero that item.\n";
		$s .= "  • \"make these {$color_b}\"                       → change that item's color.\n";
		$s .= "  • a brand-new item described only in a note      → ADD it as its own entry.\n";
		$s .= "Record what you changed in that entry's \"notes\" field. Never silently ignore an adjustment that changes a quantity, color, or item.\n\n";

		$s .= "OUTPUT JSON schema:\n";
		$s .= "{\n";
		$s .= "  \"customer\": { \"name\": \"\", \"address\": \"\", \"phone\": \"\", \"email\": \"\", \"estimate_id\": \"\", \"salesperson\": \"\", \"location_city\": \"\" },\n";
		$s .= "  \"measurements\": [\n";
		$s .= "    {\n";
		$s .= "      \"kind\": \"<piece kind — see PIECE KINDS below>\",\n";
		$s .= "      \"qty\": 0,\n";
		$s .= "      \"width_in\": 0.0,\n";
		$s .= "      \"height_in\": 0.0,\n";
		$s .= '      "shape": "' . implode( '" | "', array_keys( self::SHAPES ) ) . "\",\n";
		$s .= "      \"color\": \"{$color_list}\",\n";
		$s .= "      \"side\": \"<where the piece goes, see SIDE below, or empty>\",\n";
		$s .= "      \"source_line\": \"verbatim snippet with all pricing stripped\",\n";
		$s .= "      \"confidence\": 0,\n";
		$s .= "      \"customer_install\": false,\n";
		$s .= "      \"notes\": \"\"\n";
		$s .= "    }\n";
		$s .= "  ],\n";
		$s .= "  \"unparsed_lines\": [\"any line that looked like a measurement but could not be confidently parsed\"]\n";
		$s .= "}\n\n";

		$s .= "CRITICAL PRICING RULE:\n";
		$sg = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$'; // the business's money sign
		$s .= "Do NOT include any price, money amount, unit cost, or subtotal anywhere in your output. When copying source_line, strip every \"@ " . $sg . "NN.NN\" and \"= " . $sg . "NN.NN\" fragment. Pricing is unreliable and must never surface.\n\n";

		$s .= "PIECE KINDS:\n";
		$s .= "*** Read the note text; do not guess from dimensions. *** The piece type name is written in the line, before the em-dash (—). Extract it literally.\n";
		$s .= $vocab_block . "\n";
		$s .= "If a line names no recognised type, emit a short lowercase descriptive token for \"kind\" (e.g. the type word the note uses). Do NOT invent a size.\n\n";

		$s .= "PRESERVING FIELD NAMES:\n";
		$s .= "Notes often use a short name of their own for a piece. Preserve those verbatim in the \"notes\" field. \"kind\" is the standard category; \"notes\" keeps the human-readable field name.\n\n";

		$s .= "SHAPE:\n";
		$s .= 'Take the shape from the words of the line, never from its size. ' . self::shape_rules() . "\n\n";

		// How the business names the places its pieces go to: its own line (Prep settings, or rules.yml
		// prep.side_convention), else Core's.
		$s .= "SIDE:\n";
		$s .= ZPREP_Settings::side_convention() . " Give the number or the letter alone when it is clearly indicated; leave \"\" if ambiguous.\n\n";

		$s .= "COLOR RULES — read every line; do not default too eagerly:\n";
		$s .= "The color is usually on the same line, but a section heading's color applies to the lines beneath it unless a line overrides it. Recognise the configured colors: " . implode( ', ', array_map( 'strval', $colors ) ) . ". Only when NO color cue appears on the line AND none is inherited → default to \"{$color_a}\". A job may mix colors; emit each entry with its own color.\n\n";

		$s .= "CUSTOMER-INSTALL DETECTION:\n";
		$s .= "customer_install is true when the line says the customer will fit the piece themselves.\n\n";

		$s .= "CONFIDENCE: 90+ type+dims+color all clear; 70-89 one ambiguous field; 50-69 inferred type or dims; <50 do not emit, put the original line in unparsed_lines.\n\n";
		$s .= "NEVER FABRICATE DIMENSIONS. If a piece gives no size, emit width_in=null and height_in=null (the engine supplies a standard cut size where one is configured). Emit each side as a SEPARATE entry when the same piece appears on different sides.\n";

		return $s;
	}

	/**
	 * Build the PIECE KINDS vocabulary block from the Item Engine, scoped to the queue
	 * subtype. With an empty catalog the reader is told to use the note's own word.
	 */
	private function kind_vocabulary_block(): string {
		if ( ! class_exists( 'ZDZ_Item_Engine' ) && ! has_filter( 'zdz_item_aliases' ) ) {
			return "The catalog is not configured, so classify by the type word in the line and emit it as a short lowercase token (e.g. \"type_a\", \"type_b\").";
		}

		$subtype = ZPREP_Settings::queue_subtype();
		$items   = array();
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			$filter = array( 'countable' => true );
			if ( '' !== $subtype ) {
				$filter['subtype'] = $subtype;
			}
			$items = ZDZ_Item_Engine::all( $filter );
		}

		if ( empty( $items ) ) {
			return "The catalog defines no pieces for this queue yet, so classify by the type word in the line and emit it as a short lowercase token.";
		}

		$lines = array();
		foreach ( $items as $id => $item ) {
			$aliases = array();
			foreach ( (array) ( $item['aliases'] ?? array() ) as $a ) {
				$aliases[] = is_array( $a ) ? (string) ( $a['value'] ?? '' ) : (string) $a;
			}
			$aliases = array_values( array_filter( array_slice( $aliases, 0, 8 ) ) );
			$name    = (string) ( $item['display_name'] ?? $id );
			$lines[] = '- "' . $id . '" (' . $name . ')' . ( $aliases ? ' — matches: ' . implode( ', ', $aliases ) : '' );
		}
		return "Use one of these \"kind\" ids when the line names it (match by the words after \"matches\"):\n" . implode( "\n", $lines );
	}

	/** The JSON object in an answer: inside a fence, or from its first brace to its last. */
	private function extract_json( string $text ): ?array {
		if ( preg_match( '/```(?:json)?\s*([\s\S]*?)\s*```/', $text, $m ) ) {
			$d = json_decode( trim( $m[1] ), true );
			if ( is_array( $d ) ) {
				return $d;
			}
		}
		$first = strpos( $text, '{' );
		$last  = strrpos( $text, '}' );
		if ( false !== $first && false !== $last && $last > $first ) {
			$d = json_decode( substr( $text, $first, $last - $first + 1 ), true );
			if ( is_array( $d ) ) {
				return $d;
			}
		}
		return null;
	}
}
