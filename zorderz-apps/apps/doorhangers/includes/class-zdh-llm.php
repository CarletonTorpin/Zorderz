<?php
/**
 * The map reader: a vision model reads screenshots, paper route maps and photos of them, and answers one JSON object.
 *
 * It asks through the site's Ai (ZDZ_Core_LLM::ask, role read_document, caller `doorhangers`) and has no road of its own: the
 * router owns the provider, the model, the spending limits, the coding of private details, and what an outside service may be
 * told. The picture itself cannot be looked at here; it goes to whoever answers, as it is.
 * No key box and no model name live in this app.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_LLM {

	const CALLER = 'doorhangers';

	public static function system_prompt( $region = '' ) {
		$where = '' !== trim( (string) $region ) ? ' working in ' . trim( (string) $region ) : '';
		return <<<PROMPT
You are a mapping analyst for a door-hanger distribution team$where.
Somebody walks residential streets hanging flyers on front doors, then marks the covered area on a map: a screenshot of a map app, a printed map, or a photo of one. The marking is either:
  (a) a closed loop drawn around an area — every house inside the loop was covered, or
  (b) a line traced along the streets that were walked — the houses along those streets were covered.
Sometimes there is also a dropped pin or a search label such as "Oak Hollow Dr & Maple Ave" naming the starting intersection.
A map can carry more than one kind of mark, and notes beside them. Different colours or signs can mean different things; when the team's key is supplied below, follow it.
A PHOTO OF A PRINTED MAP is taken at an angle, the sheet perhaps curled, with whatever it lies on around it, and may have a title at the top (a short name such as "Route 2"). Read it the same way. Every x/y position is a position in the PHOTO as you see it (0-1000 of its width and height), not on the paper.

Read the screenshot(s) carefully and return ONE JSON object and nothing else (no markdown fences, no commentary) with exactly these keys:
{
  "map_app": string | null,
  "marking_style": "loop" | "path" | "none",
  "pin_label": string | null,
  "city_guess": string | null,
  "neighborhood_guess": string | null,
  "zip_guess": string | null,
  "zip_confidence": "high" | "medium" | "low",
  "covered_streets": [
    { "name": string, "coverage": "full" | "partial", "from_cross_street": string | null, "to_cross_street": string | null, "notes": string | null }
  ],
  "cross_streets": [ string ],
  "other_visible_streets": [ string ],
  "landmarks": [ string ],
  "screen_readings": { "clock": string | null, "temperature_f": number | null, "aqi": number | null, "other_text": [ string ] },
  "handwritten_notes": { "quantity": number | null, "hanger_type": string | null, "date": string | null, "text": [ string ] },
  "source_type": "phone screenshot" | "paper scan" | "photo of paper map" | "other",
  "sheet_label": string | null,
  "marks": [ { "color": string, "meaning": string, "streets": [ string ] } ],
  "marking_color": "red" | "orange" | "yellow" | "green" | "blue" | "pink" | "other",
  "north_up": true | false,
  "pin": { "label": string, "x": number, "y": number } | null,
  "anchors": [ { "street_a": string, "street_b": string, "x": number, "y": number } ],
  "confidence": "high" | "medium" | "low",
  "reasoning": string
}

Rules:
- covered_streets lists ONLY streets whose houses were covered: streets the traced line runs along, or streets inside / on the boundary of the loop. Streets merely visible elsewhere go in other_visible_streets.
- coverage is "full" when the marking runs along the street's whole length or the loop encloses all of it; "partial" when only a portion is covered — then name the two cross streets that bound the covered portion (from_cross_street / to_cross_street). Use the visible screen edge as a bound only if nothing else is available and say so in notes.
- cross_streets: every street named in a from/to bound, plus the streets in the pin label.
- Copy street names exactly as printed on the map, in normal capitalization ("Oak Hollow Dr", "Example Ave"). Keep the suffix as printed (Dr, Ave, St, Ln, Ct, Rd, Pl, Way…). Do not invent streets you cannot read.
- map_app: the name of the map app when the screenshot shows it. screen_readings: the clock, and a temperature (in °F) or an air quality number (AQI) when the screenshot shows one.
- handwritten_notes: any text a person wrote or typed on the image (a quantity, a kind of hanger, a date). Null when absent.
- Be thorough with covered_streets: for a loop, list EVERY street that has houses inside or on the boundary of the loop — including the main through-street the loop runs along (houses on the inside edge of a boundary street count). For a traced path, list every street the line runs along, even short stretches.
- from_cross_street / to_cross_street must be streets that physically intersect that street on this map. Never use a street from elsewhere on the screen as a bound.
- Georeferencing: "anchors" are 3 to 6 intersections of two named streets that you can point at precisely, spread across the whole screenshot (near different corners if possible). x is the horizontal position (0 = left edge, 1000 = right edge) and y the vertical position (0 = top edge, 1000 = bottom edge) of the exact point where the two street centerlines cross. Only use intersections whose two names are fully legible. "pin" is the tip of the dropped pin (same coordinate system) with its label, or null. "north_up" is true when the map is oriented with north at the top (the default; the compass shows N pointing up).
- marking_color is the colour of the hand-drawn marking (for a paper map: the colour whose marks mean the houses were delivered).
- sheet_label: the title printed or written at the top of a paper map (for example "Route 2"); null when there is none.
- For a PHOTO of a paper map give 5 to 8 anchors spread over the whole printed map (near its four corners and its middle), because the photo is seen at an angle. Only intersections where both street names are printed and legible.
- For a paper map, put a date written on the sheet into handwritten_notes.date as YYYY-MM-DD when you can (null when there is none).
- marks: one entry per kind of marking you can see (each colour, crosses, circles, arrows), with its meaning from the team's key (or "unknown" when there is no key or it is not in the key) and the streets it is on. Empty for a plain screenshot with one marking.
- For a paper scan or a photo of one, covered_streets lists ONLY the streets whose marks mean delivered by the key (when no key is supplied, every marked street). Streets with other marks (skipped, not done, notes) go in other_visible_streets and in marks — never in covered_streets.
- If hints were supplied (ZIP, city), trust them over your own guess and use them to disambiguate street names.
- Be concise in reasoning (one or two sentences).
PROMPT;
	}

	/** Is the site's Ai there to take the call? */
	public static function ready() {
		return class_exists( 'ZDZ_Core_LLM' ) && method_exists( 'ZDZ_Core_LLM', 'ask' );
	}

	/** The router chooses the model, and an answer says which one it was (_model). */
	public static function model() {
		return '';
	}

	/** The region the reader is told about: "County, State" from the app's default area, or ''. */
	public static function region() {
		$a = function_exists( 'zdh_area_defaults' ) ? zdh_area_defaults() : array( 'county' => '', 'state' => '' );
		return implode( ', ', array_filter( array( trim( (string) $a['county'] ), trim( (string) $a['state'] ) ) ) );
	}

	/** The words that go with the pictures: how many, the person's hints, the team's paper key. */
	public static function user_text( $count, $hints ) {
		$s          = function_exists( 'zdh_get_settings' ) ? zdh_get_settings() : array();
		$hint_lines = array();
		foreach ( array( 'zip' => 'ZIP code', 'city' => 'City', 'date' => 'Date of drop', 'time' => 'Time', 'notes' => 'Notes' ) as $k => $label ) {
			if ( ! empty( $hints[ $k ] ) ) {
				$hint_lines[] = $label . ': ' . $hints[ $k ];
			}
		}
		$text  = (int) $count . ' picture(s) attached.';
		$text .= $hint_lines ? "\nHints from the person:\n- " . implode( "\n- ", $hint_lines ) : "\nNo hints were supplied.";
		$key_txt = trim( (string) ( $s['paper_key'] ?? '' ) );
		if ( '' !== $key_txt ) {
			$text .= "\nThe team's key for the marks on its maps:\n" . $key_txt;
		}
		return $text . "\nReturn the JSON object now.";
	}

	/**
	 * Analyze one or more screenshots. $images: [ [ 'mime' => 'image/jpeg', 'data' => base64 ], ... ]
	 * $tick: what the caller would like called while it waits. The router does not say when it waits, so it is not called.
	 * Returns array (parsed JSON) or WP_Error.
	 */
	public static function analyze( $images, $hints, $tick = null ) {
		if ( ! self::ready() ) {
			return new WP_Error( 'zdh_no_ai', __( 'The Ai is not available on this site.', 'zorderz' ) );
		}
		$t_start = microtime( true );
		$parts   = array( array( 'type' => 'text', 'text' => self::user_text( count( $images ), $hints ) ) );
		foreach ( $images as $img ) {
			$parts[] = array( 'type' => 'image', 'media_type' => (string) $img['mime'], 'data' => (string) $img['data'] );
		}
		try {
			$r = ZDZ_Core_LLM::ask( 'read_document', array(
				'system'         => self::system_prompt( self::region() ),
				'system_company' => true,
				'messages'       => array( array( 'role' => 'user', 'content' => $parts ) ),
				'max_output'     => 6000,
			), array(
				'caller'   => self::CALLER,
				'user_id'  => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
				'deadline' => time() + 150,
			) );
		} catch ( Throwable $e ) {
			return new WP_Error( 'zdh_ai_threw', __( 'The Ai could not read the picture.', 'zorderz' ) );
		}
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$raw = (string) ( $r['text'] ?? '' );
		if ( class_exists( 'ZDZ_Private' ) && method_exists( 'ZDZ_Private', 'for' ) && false !== strpos( $raw, '⟦' ) ) {
			$coder = ZDZ_Private::for( 'llm' );
			if ( is_object( $coder ) && method_exists( $coder, 'decode' ) ) {
				$raw = (string) $coder->decode( $raw, true );
			}
		}
		$parsed = is_array( $r['json'] ?? null ) && false === strpos( wp_json_encode( $r['json'] ), '⟦' ) ? $r['json'] : self::extract_json( $raw );
		if ( ! is_array( $parsed ) ) {
			return new WP_Error( 'zdh_ai_parse', __( 'The Ai did not answer in the expected shape.', 'zorderz' ) );
		}
		$parsed['_model'] = (string) ( $r['model'] ?? '' );
		$parsed['_usage'] = $r['usage'] ?? null;
		$parsed['_secs']  = round( microtime( true ) - $t_start, 1 );
		return self::normalize( $parsed );
	}

	/** Pull the first {...} block out of a reply that may include fences or prose. */
	public static function extract_json( $text ) {
		$text = trim( (string) $text );
		$text = preg_replace( '/^```(?:json)?\s*/i', '', $text );
		$text = preg_replace( '/\s*```$/', '', $text );
		$j    = json_decode( $text, true );
		if ( is_array( $j ) ) {
			return $j;
		}
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( false === $start || false === $end || $end <= $start ) {
			return null;
		}
		$j = json_decode( substr( $text, $start, $end - $start + 1 ), true );
		return is_array( $j ) ? $j : null;
	}

	/** Make sure every key exists with the right shape so the front-end never has to guess. */
	private static function normalize( $p ) {
		$out = array(
			'map_app'               => (string) ( $p['map_app'] ?? '' ),
			'marking_style'         => (string) ( $p['marking_style'] ?? '' ),
			'pin_label'             => isset( $p['pin_label'] ) ? (string) $p['pin_label'] : null,
			'city_guess'            => isset( $p['city_guess'] ) ? (string) $p['city_guess'] : null,
			'neighborhood_guess'    => isset( $p['neighborhood_guess'] ) ? (string) $p['neighborhood_guess'] : null,
			'zip_guess'             => isset( $p['zip_guess'] ) ? ZDZ_Postcode::kept( $p['zip_guess'] ) : null,
			'zip_confidence'        => (string) ( $p['zip_confidence'] ?? 'low' ),
			'covered_streets'       => array(),
			'cross_streets'         => array(),
			'other_visible_streets' => array(),
			'landmarks'             => array(),
			'screen_readings'       => array( 'clock' => null, 'temperature_f' => null, 'aqi' => null, 'other_text' => array() ),
			'handwritten_notes'     => array( 'quantity' => null, 'hanger_type' => null, 'date' => null, 'text' => array() ),
			'source_type'           => (string) ( $p['source_type'] ?? '' ),
			// the title printed on a paper sheet ("Route 2"), at most 60 characters
			'sheet_label'           => isset( $p['sheet_label'] ) && is_scalar( $p['sheet_label'] ) && '' !== trim( (string) $p['sheet_label'] ) ? mb_substr( sanitize_text_field( (string) $p['sheet_label'] ), 0, 60 ) : null,
			'marks'                 => array(),
			'marking_color'         => strtolower( (string) ( $p['marking_color'] ?? '' ) ),
			'north_up'              => ! isset( $p['north_up'] ) || (bool) $p['north_up'],
			'pin'                   => null,
			'anchors'               => array(),
			'confidence'            => (string) ( $p['confidence'] ?? 'low' ),
			'reasoning'             => (string) ( $p['reasoning'] ?? '' ),
			'_model'                => $p['_model'] ?? '',
			'_usage'                => $p['_usage'] ?? null,
			'_secs'                 => isset( $p['_secs'] ) ? (float) $p['_secs'] : null, // how long the reader took
		);
		$xy = function ( $v ) {
			return is_array( $v ) && isset( $v['x'], $v['y'] ) && is_numeric( $v['x'] ) && is_numeric( $v['y'] ) && $v['x'] >= 0 && $v['x'] <= 1000 && $v['y'] >= 0 && $v['y'] <= 1000;
		};
		if ( ! empty( $p['pin'] ) && $xy( $p['pin'] ) ) {
			$out['pin'] = array( 'label' => trim( (string) ( $p['pin']['label'] ?? '' ) ), 'x' => (float) $p['pin']['x'], 'y' => (float) $p['pin']['y'] );
		}
		foreach ( (array) ( $p['anchors'] ?? array() ) as $an ) {
			if ( $xy( $an ) && ! empty( $an['street_a'] ) && ! empty( $an['street_b'] ) ) {
				$out['anchors'][] = array( 'a' => trim( (string) $an['street_a'] ), 'b' => trim( (string) $an['street_b'] ), 'x' => (float) $an['x'], 'y' => (float) $an['y'] );
			}
		}
		foreach ( (array) ( $p['covered_streets'] ?? array() ) as $cs ) {
			if ( is_string( $cs ) ) {
				$cs = array( 'name' => $cs );
			}
			if ( empty( $cs['name'] ) ) {
				continue;
			}
			$out['covered_streets'][] = array(
				'name'              => trim( (string) $cs['name'] ),
				'coverage'          => ( isset( $cs['coverage'] ) && 'partial' === strtolower( (string) $cs['coverage'] ) ) ? 'partial' : 'full',
				'from_cross_street' => ! empty( $cs['from_cross_street'] ) ? trim( (string) $cs['from_cross_street'] ) : null,
				'to_cross_street'   => ! empty( $cs['to_cross_street'] ) ? trim( (string) $cs['to_cross_street'] ) : null,
				'notes'             => ! empty( $cs['notes'] ) ? trim( (string) $cs['notes'] ) : null,
			);
		}
		foreach ( (array) ( $p['marks'] ?? array() ) as $mk ) {
			if ( ! is_array( $mk ) || ( empty( $mk['color'] ) && empty( $mk['meaning'] ) ) ) {
				continue;
			}
			$out['marks'][] = array(
				'color'   => mb_substr( trim( (string) ( $mk['color'] ?? '' ) ), 0, 40 ),
				'meaning' => mb_substr( trim( (string) ( $mk['meaning'] ?? '' ) ), 0, 200 ),
				'streets' => array_slice( array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) ( $mk['streets'] ?? array() ) ) ) ) ), 0, 60 ),
			);
		}
		foreach ( array( 'cross_streets', 'other_visible_streets', 'landmarks' ) as $k ) {
			foreach ( (array) ( $p[ $k ] ?? array() ) as $v ) {
				if ( is_string( $v ) && trim( $v ) !== '' ) {
					$out[ $k ][] = trim( $v );
				}
			}
		}
		$sr = is_array( $p['screen_readings'] ?? null ) ? $p['screen_readings'] : array();
		$out['screen_readings']['clock']         = isset( $sr['clock'] ) ? (string) $sr['clock'] : null;
		$out['screen_readings']['temperature_f'] = isset( $sr['temperature_f'] ) && is_numeric( $sr['temperature_f'] ) ? (float) $sr['temperature_f'] : null;
		$out['screen_readings']['aqi']           = isset( $sr['aqi'] ) && is_numeric( $sr['aqi'] ) ? (int) $sr['aqi'] : null;
		$out['screen_readings']['other_text']    = array_values( array_filter( array_map( 'strval', (array) ( $sr['other_text'] ?? array() ) ) ) );
		$hn = is_array( $p['handwritten_notes'] ?? null ) ? $p['handwritten_notes'] : array();
		$out['handwritten_notes']['quantity']    = isset( $hn['quantity'] ) && is_numeric( $hn['quantity'] ) ? (int) $hn['quantity'] : null;
		$out['handwritten_notes']['hanger_type'] = ! empty( $hn['hanger_type'] ) ? (string) $hn['hanger_type'] : null;
		$out['handwritten_notes']['date']        = ! empty( $hn['date'] ) ? (string) $hn['date'] : null;
		$out['handwritten_notes']['text']        = array_values( array_filter( array_map( 'strval', (array) ( $hn['text'] ?? array() ) ) ) );
		return $out;
	}

	/** Cheap text-only round trip used by the settings "connection check". */
	public static function ping() {
		if ( ! self::ready() ) {
			return new WP_Error( 'zdh_no_ai', __( 'The Ai is not available on this site.', 'zorderz' ) );
		}
		try {
			$r = ZDZ_Core_LLM::ask( 'classify', array(
				'system'         => 'Reply with the single word OK.',
				'system_company' => true,
				'messages'       => array( array( 'role' => 'user', 'content' => 'Reply with the single word OK.' ) ),
			), array( 'caller' => self::CALLER, 'user_id' => (int) get_current_user_id(), 'deadline' => time() + 40 ) );
		} catch ( Throwable $e ) {
			return new WP_Error( 'zdh_ai_threw', __( 'The site\'s Ai did not answer. Try again in a minute.', 'zorderz' ) );
		}
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return array( 'model' => (string) ( $r['model'] ?? 'router' ), 'reply' => (string) ( $r['text'] ?? '' ) );
	}
}
