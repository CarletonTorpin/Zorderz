<?php
/**
 * What the words of a door-hanger sentence mean to this business, and which sentences are one.
 *
 * Core knows the job's own words: routes, walks, door hangers, how many, and how a phone's dictation writes them. What a
 * business hangs door hangers for, and what makes a neighborhood worth walking for it, is the business's own: options an
 * Identity Pack or an administrator fills, each with a filter. With none of them, a sentence still plans routes, and they are
 * ranked by Charts' own starting mix.
 *
 *   catalog.yml prospecting.products   option zrp_hang_products   filter zrp_hang_product_words
 *   rules.yml   prospecting.weights    option zrp_hang_weights    filter zrp_hang_rank_weights
 *   rules.yml   prospecting.wishes     option zrp_hang_wishes     filter zrp_hang_wish_keys
 *   rules.yml   prospecting.wish_words option zrp_hang_wish_words filter zrp_hang_wish_words
 *   rules.yml   prospecting.wish_labels option zrp_hang_wish_labels filter zrp_hang_wish_labels
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The product lines a route can be for: slug => { label, words, charts }. `words` are what a person says ("storm lamps");
 * `charts` is the key Charts' own rules know the line by, so its figures and its jobs nearby can count. A line of the
 * survey vocabulary that is not listed here is known by its own name.
 */
function zrp_hang_product_words() {
	$rows = function_exists( 'get_option' ) ? get_option( 'zrp_hang_products', array() ) : array();
	$out  = zrp_clean_hang_products( $rows );
	foreach ( function_exists( 'zrp_builtin_vocabulary' ) ? zrp_builtin_vocabulary() : array() as $row ) {
		$slug  = is_array( $row ) ? (string) ( $row[1] ?? '' ) : '';
		$label = is_array( $row ) ? trim( (string) preg_replace( '/\s*\([^)]*\)/', '', (string) ( $row[2] ?? '' ) ) ) : '';
		if ( '' !== $slug && '' !== $label && ! isset( $out[ $slug ] ) ) {
			$out += zrp_clean_hang_products( array( $slug => array( 'label' => $label, 'words' => array( $label ) ) ) );
		}
	}
	return zrp_clean_hang_products( apply_filters( 'zrp_hang_product_words', $out ) );
}

/** Product rows with only what can be used: a slug, a label, words of 3 to 40 letters, digits, spaces and apostrophes. Pure. */
function zrp_clean_hang_products( $rows ) {
	$out = array();
	foreach ( is_array( $rows ) ? $rows : array() as $slug => $row ) {
		$slug = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $slug ) );
		if ( '' === $slug || ! is_array( $row ) || ! is_scalar( $row['label'] ?? null ) || '' === trim( (string) $row['label'] ) || empty( $row['words'] ) || ! is_array( $row['words'] ) ) {
			continue;
		}
		$words = array();
		foreach ( $row['words'] as $x ) {
			$x = is_scalar( $x ) ? trim( preg_replace( '/[^a-z0-9$\' ]+/', ' ', mb_strtolower( ZRP_Words::fold( (string) $x ) ) ) ) : '';
			if ( strlen( $x ) >= 3 && strlen( $x ) <= 40 ) {
				$words[] = $x;
			}
		}
		if ( $words && count( $out ) < 40 ) {
			$charts       = is_scalar( $row['charts'] ?? '' ) ? strtolower( trim( (string) ( $row['charts'] ?? '' ) ) ) : '';
			$out[ $slug ] = array(
				'label'  => mb_substr( trim( (string) $row['label'] ), 0, 40 ),
				'words'  => array_slice( array_values( array_unique( $words ) ), 0, 24 ),
				'charts' => preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $charts ) ? $charts : '',
			);
		}
	}
	return $out;
}

/**
 * How much each of Charts' figures counts when routes are ranked, 0 to 1: `default` for any route; a product line's row (by
 * its `charts` key) changes only what it names, and a figure at 0 is left out. Something said in the sentence ("big lots")
 * raises its figure to 1 for that plan (ZRP_Hang_Rank). Core: none, and Charts' own starting mix is used.
 */
function zrp_hang_rank_weights() {
	$rows = function_exists( 'get_option' ) ? get_option( 'zrp_hang_weights', array() ) : array();
	return zrp_clean_hang_weights( apply_filters( 'zrp_hang_rank_weights', is_array( $rows ) ? $rows : array() ) );
}

/** Weights as { default: { figure: 0..1 }, <charts key>: { ... } }, each held between 0 and 1; anything else is left out. Pure. */
function zrp_clean_hang_weights( $rows ) {
	$out = array();
	foreach ( is_array( $rows ) ? $rows : array() as $line => $row ) {
		$line = strtolower( trim( (string) $line ) );
		if ( ! is_array( $row ) || ! preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $line ) ) {
			continue;
		}
		foreach ( $row as $k => $v ) {
			$k = strtolower( trim( (string) $k ) );
			if ( in_array( $k, ZRP_Hang_Rank::FIGURES, true ) && is_numeric( $v ) && is_finite( (float) $v ) ) {
				$out[ $line ][ $k ] = round( max( 0.0, min( 1.0, (float) $v ) ), 3 );
			}
		}
	}
	return $out;
}

/** The wishes this business wants on the plan's form beside the ones that hold anywhere: keys of ZRP_Hang_Rank::wishes(). */
function zrp_hang_wish_keys() {
	$keys = function_exists( 'get_option' ) ? get_option( 'zrp_hang_wishes', array() ) : array();
	return zrp_clean_hang_wishes( apply_filters( 'zrp_hang_wish_keys', is_array( $keys ) ? $keys : array() ) );
}

/** Only keys of wishes there are, each once. Pure. */
function zrp_clean_hang_wishes( $keys ) {
	$keys = array_filter( is_array( $keys ) ? $keys : array(), 'is_scalar' );
	return array_values( array_intersect( array_unique( array_map( function ( $k ) { return strtolower( trim( (string) $k ) ); }, $keys ) ), array_keys( ZRP_Hang_Rank::wishes() ) ) );
}

/**
 * What people here call the things a route may be ranked by, beside Core's plain words: a key of ZRP_Hang_Rank::WORDED => the
 * phrases. "open_land" takes the thing itself ("the marsh"), and "near the marsh" is then heard too.
 */
function zrp_hang_wish_words() {
	$rows = function_exists( 'get_option' ) ? get_option( 'zrp_hang_wish_words', array() ) : array();
	return zrp_clean_hang_wish_words( apply_filters( 'zrp_hang_wish_words', is_array( $rows ) ? $rows : array() ) );
}

/**
 * What the business calls one of them on the page ("Flood zone" for hazard_zone), beside Core's plain names: a key of
 * ZRP_Hang_Rank::WORDED => the name.
 */
function zrp_hang_wish_labels() {
	$rows = function_exists( 'get_option' ) ? get_option( 'zrp_hang_wish_labels', array() ) : array();
	return zrp_clean_hang_wish_labels( apply_filters( 'zrp_hang_wish_labels', is_array( $rows ) ? $rows : array() ) );
}

/** Names as { key: name }, plain text of at most 40 characters. Pure. */
function zrp_clean_hang_wish_labels( $rows ) {
	$out = array();
	foreach ( is_array( $rows ) ? $rows : array() as $k => $label ) {
		$k     = strtolower( trim( (string) $k ) );
		$label = is_scalar( $label ) ? trim( (string) preg_replace( '/[<>\s]+/u', ' ', (string) $label ) ) : '';
		if ( '' !== $label && mb_strlen( $label ) <= 40 && in_array( $k, ZRP_Hang_Rank::WORDED, true ) ) {
			$out[ $k ] = $label;
		}
	}
	return $out;
}

/** Phrases as { key: [ phrase ] }, the longest first: letters, digits, spaces and apostrophes, 3 to 40 of them, at most 40 a key. Pure. */
function zrp_clean_hang_wish_words( $rows ) {
	$out = array();
	foreach ( is_array( $rows ) ? $rows : array() as $k => $list ) {
		$k = strtolower( trim( (string) $k ) );
		if ( ! in_array( $k, ZRP_Hang_Rank::WORDED, true ) ) {
			continue;
		}
		$words = array();
		foreach ( is_array( $list ) ? $list : explode( ',', is_scalar( $list ) ? (string) $list : '' ) as $w ) {
			$w = is_scalar( $w ) ? trim( preg_replace( '/[^a-z0-9\']+/', ' ', mb_strtolower( ZRP_Words::fold( (string) $w ) ) ) ) : '';
			if ( strlen( $w ) >= 3 && strlen( $w ) <= 40 ) {
				$words[ $w ] = strlen( $w );
			}
		}
		if ( $words ) {
			arsort( $words );
			$out[ $k ] = array_map( 'strval', array_slice( array_keys( $words ), 0, 40 ) );
		}
	}
	return $out;
}

/* The words that may stand between a number and "routes" ("three fresh routes", "two solid walks"). One list for the ask
   bar's pattern below and for the sentence reader (ZRP_Hang_Ask::ADJ), so a sentence the bar hands over is one the reader
   can count. */
if ( ! defined( 'ZRP_HANG_ADJ_WORDS' ) ) {
	define( 'ZRP_HANG_ADJ_WORDS', 'more|new|good|great|nice|fresh|quick|short|long|easy|different|separate|distinct|possible|potential|solid|big|small' );
}

/* How a phone's dictation writes the words a door-hanger sentence stands on ("routes" often comes out as "rotes"). One
   table, read twice: the ask bar's pattern takes these spellings as the word itself, and zrp_said_fix() puts the word back
   before anything reads the sentence. Each stands only where the word itself would; a real word ("to", "for", "root") only
   where nothing else fits: "to door hanger routes" is two of them, "for Sam" is a person. */
if ( ! defined( 'ZRP_SAID_ROUTES' ) ) {
	define( 'ZRP_SAID_ROUTES', 'rotes|routs' );         // "routes", anywhere a route word stands
	define( 'ZRP_SAID_ROUTE', 'rote|rout' );            // "route", after a / one / another / a door-hanger word
	define( 'ZRP_SAID_ROUTES_NEAR', 'roots|root' );     // "routes" or "route", only right after a number or a door-hanger word
	define( 'ZRP_SAID_DOOR', 'dour|dore|dora|doors' );  // "door", only right before hanger(s)
	define( 'ZRP_SAID_TWO', 'to|too' );                 // only right before [a word or two] [door hanger] routes or walks (plural)
	define( 'ZRP_SAID_THREE', 'tree' );
	define( 'ZRP_SAID_FOUR', 'for|fore' );              // and only after a making or asking word, or first in the sentence
	define( 'ZRP_SAID_ONE', 'won' );                    // or after from / at / by (an hour)
	define( 'ZRP_SAID_FOUR_AFTER', 'do|make|plan|need|want|get|give|give me|give us|build|create|set up|line up|map out|lets' );
	define( 'ZRP_SAID_OPEN', 'so|um|uh|ok|okay|hey|yeah|yes|alright|all right|well|right|and' );   // a dictated sentence's first word
}

/**
 * The sentence with dictation's spellings of its own words put back, lower case: "let's do to door hanger rotes" becomes
 * "let's do two door hanger routes". The business's own words (its towns, its products) are put back first, from the list the
 * ask bar uses (ZRP_Words::said).
 */
function zrp_said_fix( $t ) {
	$t    = mb_strtolower( str_replace( array( "\u{2019}", "\u{2018}" ), "'", ZRP_Words::said( $t ) ) );
	$dh   = '(?:door[- ]?hang(?:er|ar|ing)s?|hang(?:er|ar)s?|fl[iy]ers?|canvassing|walking)';
	$adj  = '(?:(?:' . ZRP_HANG_ADJ_WORDS . ') )';
	$num  = '(?:\d{1,3}|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)';
	// door: "dour hanger", "doors hangers", "door angers", "door hang hers", "door hanger's"
	$t = preg_replace( '/\b(?:' . ZRP_SAID_DOOR . "|door's)[- ](hang(?:er|ar|ing)s?)\\b/", 'door $1', $t );
	$t = preg_replace( '/\bdoor[- ]angers\b/', 'door hangers', $t );
	$t = preg_replace( '/\bdoor[- ]anger\b/', 'door hanger', $t );
	$t = preg_replace( '/\bdoor hang (?:hers|ers)\b/', 'door hangers', $t );
	$t = preg_replace( "/\\b(door[- ]?hang(?:er|ar)s?|hang(?:er|ar)s?)'s?(?![a-z])/", '$1', $t );
	// routes: "rotes", "routs", "route's"; "roots" only after a number or a door-hanger word, so "a root canal" and "some root beer" stay
	$t = preg_replace( '/\b(?:' . ZRP_SAID_ROUTES . ")\\b|\\broute's\\b|\\broutes'(?![a-z])/", 'routes', $t );
	$t = preg_replace( '/\b(a|an|one|1|another|this|that|my|our|the|' . $dh . ') (?:' . ZRP_SAID_ROUTE . ')\b/', '$1 route', $t );
	$t = preg_replace_callback( '/\b(' . $num . '|' . $dh . ') (' . $adj . '{0,2})(roots|root\'s)\b/', function ( $x ) { return $x[1] . ' ' . $x[2] . 'routes'; }, $t );
	$t = preg_replace( '/\b(' . $dh . ') root\b/', '$1 route', $t );
	// how many, right before [a word or two] [door hanger] routes or walks; never "too long routes"
	$then = '(?=' . $adj . '{0,2}(?:' . $dh . ' )?(?:routes|walks)\b)';
	$t = preg_replace( '/\bto ' . $then . '/', 'two ', $t );
	$t = preg_replace( '/\btoo (?=(?:' . $dh . ' )?(?:routes|walks)\b)/', 'two ', $t );
	$t = preg_replace( '/\b(?:' . ZRP_SAID_THREE . ') ' . $then . '/', 'three ', $t );
	$t = preg_replace( '/\b(?:' . ZRP_SAID_ONE . ') (?=' . $adj . '{0,2}(?:' . $dh . ' )?(?:routes?|walks?|loops?)\b)/', 'one ', $t );
	$t = preg_replace( '/\b(from|at|by|around|about|starting|until|till) (?:' . ZRP_SAID_ONE . ')\b/', '$1 one', $t );
	$t = preg_replace( "/(^\\s*(?:(?:" . ZRP_SAID_OPEN . ")[,.]? )*|\\b(?:" . ZRP_SAID_FOUR_AFTER . "|let's) )(?:" . ZRP_SAID_FOUR . ') ' . $then . '/', '$1four ', $t );
	$t = preg_replace( '/\b12 noon\b/', 'noon', $t );
	$t = preg_replace( '/\bcanvasing\b/', 'canvassing', $t );
	return (string) apply_filters( 'zrp_said_fix', (string) $t );
}

/**
 * The ask bar's sentence row: which sentences, typed or dictated, are a door-hanger plan ("let's do three door-hanger routes in
 * Port Marlow", "plan 3 routes in 12345", "hang some door hangers in Northtown Saturday"). One pattern, in the subset PHP and
 * JavaScript share. Never a question ("how many door hangers did we hang", "where should we hang": those are Charts'), never a
 * message or a reminder, never routes shown or looked up ("show me today's routes"), never a walk-through or a walk-in. The
 * whole sentence then goes to this app, whose own reader (ZRP_Hang_Ask, on the server) decides what it says. A business
 * writes its own with the filter `zrp_hang_ask_row_re`.
 */
function zrp_hang_ask_row_re() {
	$one   = '(?:\\d{1,3}|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|some|several|a few|a couple(?: of)?|couple(?: of)?|a dozen)';
	// "two or three routes", "2 to 4 routes": the larger is planned
	$real  = '(?:' . $one . '(?: (?:or|to) ' . $one . ')?)';
	$count = '(?:' . $real . '|a|an|my|our)';
	$adj   = '(?:(?:' . ZRP_HANG_ADJ_WORDS . '|\\d{1,3}[ -](?:hours?|hrs?|minutes?|mins?)|(?:one|two|three|four)[ -](?:hours?|hrs?)|half(?: a)?[ -]day) )';
	// the same words without the space after them
	$adj0  = rtrim( substr( $adj, 0, -2 ) ) . ')';
	$dh    = '(?:(?:(?:door|' . ZRP_SAID_DOOR . ')[- ]?)?hang(?:er|ar|ing)s?|door[- ]?angers?|door hang (?:hers|ers)|fl[iy]ers?|canvass(?:ing)?|canvasing)';
	$noun  = '(?:routes?|' . ZRP_SAID_ROUTES . '|' . ZRP_SAID_ROUTE . '|walks?(?![- ]?(?:through|thru)|-ins?\\b| ins\\b| in (?:appointment|customer|client|closet|shower|visit)s?\\b))';
	// dictation's numbers ("to door hanger rotes", "do for routes") count only before routes or walks, plural: never "make for loops"
	$plural = '(?:routes|walks|' . ZRP_SAID_ROUTES . ')';
	$saidn  = '(?:' . ZRP_SAID_TWO . '|' . ZRP_SAID_THREE . '|' . ZRP_SAID_ONE . ')';
	$four_after = '(?:' . str_replace( 'lets', 'let' . "(?:'|\u{2019})?s", ZRP_SAID_FOUR_AFTER ) . ')';
	$near   = '(?:' . ZRP_SAID_ROUTES_NEAR . ')';
	// a making word may stand alone ("plan routes"); an asking word needs a number ("give me three routes"), so "show me routes" and "get a route
	// to the job" stay what they are
	$make  = '(?:plan|make|do|set ?up|build|create|line up|map out|draw up|put together|knock out|generate|prepare|prep|work up|lay out)';
	$ask   = '(?:give|get|need|want|like|use|show|find)';
	// an apostrophe as typed, straight or curly: the ask bar tests the pattern on the ask as it was typed
	$ap    = "(?:'|\u{2019})";
	$nm    = '(?:[a-z]|' . $ap . ')+';
	$walk  = '(?:can|could|will|should|to|please|let' . $ap . 's|lets|let us|(?:have|let) ' . $nm . '(?: ' . $nm . ')?) (?:walk|hang|run|take|do)';
	// never a question, a message for someone or a reminder ("have Sam walk three routes" is a command: have, a name, walk)
	$q     = '(?:(?:who|whom|whose|what|whats|what' . $ap . 's|when|where|why|which|how|did|does|is|are|was|were|has|had|am|(?:do|should) (?:we|i|you|they|he|she|it|the|our|any|anyone)|do(?:es)?n' . $ap . '?t|remind|remember|tell|ask|text|email|message|note|do not|never|no need|stop|cancel|add a note)\\b|have\\b(?! ' . $nm . '(?: ' . $nm . ')? (?:walk|hang|run|take|do) ))';
	// never routes said to be done already, nor a route to a job: "three routes in Northtown are done", "plan a route to the Example job"
	$done  = '(?!.*\\b(?:routes?|walks?)\\b.*\\b(?:are|is|were|was|got) (?:already |all )?(?:done|finished|complete|completed|planned|made|sent|walked|hung)\\b)(?!.*\\boverlap)(?!.*\\broutes? (?:to|for) (?:[a-z0-9' . $ap . ']+ ){0,4}(?:jobs?|installs?|installations?|estimates?|deliver(?:y|ies)|appointments?|customers?|site visits?)\\b)';
	// anywhere in the ask
	$alts  = array(
		// a making word, (how many), (door-hanger) routes: "let's do three door-hanger routes", "plan routes"
		'\\b' . $make . '(?: (?:me|us|up))?(?: ' . $count . ')?(?: ' . $adj0 . '){0,2}?(?: ' . $dh . ')?[ -]' . $noun . '\\b',
		// an asking word, then a number: "give me three routes in Northtown", "I need a couple of door hanger routes"
		'\\b' . $ask . '(?: (?:me|us|' . $nm . '))? ' . $real . '(?: ' . $adj0 . '){0,2}?(?: ' . $dh . ')?[ -]' . $noun . '\\b',
		'\\b' . $ask . '(?: (?:me|us))?(?: (?:some|a|an))? ' . $dh . '[ -]' . $noun . '\\b',
		// someone walks them: "Sam can walk three routes"
		'\\b' . $walk . ' ' . $real . '(?: ' . $adj0 . '){0,2}?(?: ' . $dh . ')?[ -]' . $noun . '\\b',
		// hanging said: "hang some door hangers in Northtown Saturday"
		'\\bhang(?:ing)? (?:(?:some|the|our|more|a few|\\d{1,4}) )?(?:door[- ]?)?hang[ae]rs\\b',
		'\\b(?:put out|pass out|drop off|drop|deliver|distribute) (?:(?:some|the|our|more|a few|\\d{1,4}) )?door[- ]?hang[ae]rs\\b',
		// as dictation writes them: "let's do to door hanger rotes", "plan for routes", "door hanger roots"
		'\\b(?:' . $make . '|' . $ask . ')(?: (?:me|us|up))? ' . $saidn . '(?: ' . $adj0 . '){0,2}?(?: ' . $dh . ')?[ -]' . $plural . '\\b',
		'\\b' . $four_after . ' (?:' . ZRP_SAID_FOUR . ')(?: ' . $adj0 . '){0,2}?(?: ' . $dh . ')?[ -]' . $plural . '\\b',
		'\\b' . $dh . '[ -]' . $near . '\\b',
		// "schedule three routes for Saturday": a real number and routes; "schedule a walk with Sam" is an appointment
		'\\bschedule(?: (?:me|us))? ' . $real . '(?: ' . $adj0 . '){0,2}?(?: ' . $dh . '[ -](?:routes|walks|' . ZRP_SAID_ROUTES . ')|[ -](?:routes|' . ZRP_SAID_ROUTES . '))\\b',
		'\\b(?:' . $make . '|' . $ask . ')(?: (?:me|us|up))? (?:\\d{1,3}|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)(?: ' . $adj0 . '){0,2}?[ -]roots\\b',
	);
	$code = ZDZ_Postcode::zip() ? '\\d{5}' : '[a-z\\d][a-z\\d -]{2,8}\\d[a-z\\d]{0,2}';   // a postal code, near enough: what stands behind it decides
	// said first: "door hanger routes in Northtown", "2 walks near Exampleton", "a route in Northtown", "tomorrow three routes in Port Marlow"
	$starts = array(
		'(?:' . $count . ' )?(?:' . $adj . '){0,2}?' . $dh . '[ -]' . $noun . '\\b',
		'(?:' . $saidn . '|' . ZRP_SAID_FOUR . ') (?:' . $adj . '){0,2}?(?:' . $dh . '[ -])?' . $plural . '\\b',
		$real . ' (?:' . $adj . '){0,2}?' . $noun . '\\b(?! (?:is|are|was|were|have|has|had|did|do|does|got|will|would|can|could|should|to|of|done|left|planned|made|sent)\\b)',
		'(?:a|an|another) (?:' . $adj . '){0,2}?' . $noun . ' (?:in|near|around|by|for|at|on|within|inside|from)\\b',
		'(?:today|tomorrow|tonight|(?:this|next) [a-z]+|[a-z]+day|' . $code . '|good (?:morning|afternoon))[ ,]+' . $real . ' (?:' . $adj . '){0,2}?(?:' . $dh . '[ -])?' . $noun . '\\b',
	);
	// a dictated sentence often opens with "So," or "OK,": it is read after that, and so are the words that make it a question or a message
	$open = '(?:(?:' . ZRP_SAID_OPEN . ')[,.]? )*';
	$re = '^(?!' . $open . $q . ')' . $open . $done . '(?:(?:' . implode( '|', $starts ) . ')|.*?(?:' . implode( '|', $alts ) . '))';
	$re = apply_filters( 'zrp_hang_ask_row_re', $re );
	return is_string( $re ) ? $re : '';
}
