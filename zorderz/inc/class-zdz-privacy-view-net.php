<?php
/**
 * ZDZ_Privacy_View_Net -- the second reader behind Privacy View's rules, on the business's own hub.
 *
 * The rules code every customer, street, phone and team member they KNOW, and a name rule reads capitals. What can slip
 * through is free text with a name nobody listed, written in lower case, or an address in an odd shape. Where an
 * administrator has switched the second reader on (Zorderz -> Privacy View; off by default), the free text of the
 * account's app replies goes, after the rules have coded it, to a model on the business's own hub (the
 * zdz_charts_pv_scrub filter). It answers with PLACES only, [start, end, kind] in characters, and each place is
 * hidden here ("[name]", "[street]", "[phone]", "[email]", "[code]"). It can only hide more: no word ever comes back.
 *
 *   which replies  the actions on zdz_privacy_view_net_actions (Core's: the two Projects reads), and a totals reply the
 *                  gate let by. Never the chat's answers, the direct-message thread, an ask to see a photo or a page.
 *   which text     what the rules read as prose (never an id, a state, a link, a colour, nor an app's own one-word
 *                  value: VALUE_KEYS), and that could hold a detail the rules missed (needs()). Not the account's
 *                  own words, where an app says its replies mark them ("mine": true).
 *   what is sent   the text as the rules left it. Every code, the business's and the account's own names and an HTML
 *                  text's tags are written "_", one for each character; an entity is the character it stands for. A
 *                  map (text()) takes each place back to the text the account is sent, and no place can hide a code,
 *                  an own name, a tag or a mark.
 *   how much       batches of at most 40 texts, 10,000 characters and 2,000 each (a longer text in pieces that
 *                  overlap, so a name is never only seen cut in two), within about 12 seconds a reply.
 *   no answer      the hub asleep, busy, too slow, not set up, or an answer that is not one list of places for each
 *                  text: every text of that batch, and after it, reads "Hidden in Privacy View".
 *   kept           a checked piece's places for a day, under a keyed hash of the piece as it was sent; never a text,
 *                  never a failure.
 *
 * It runs inside the output filter, at the end of the request: nothing it calls may print, its work grows with the length
 * of the text and not its square, and an error anywhere in it hides the texts instead of refusing the reply.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Privacy_View_Net {

	/** The administrator's switch: 'on', or anything else for off (the default). */
	const OPTION = 'zdz_privacy_view_second_reader';
	/** Checked pieces' places: [ hash => array( when, places ) ]. */
	const KEPT   = 'zdz_privacy_view_net';
	/** The hub's door. */
	const DOOR   = 'zdz_charts_pv_scrub';

	const SECONDS  = 12;       // a reply waits at most about this long
	const LEAST    = 4;        // with less than this left, the rest is hidden
	const TEXTS    = 40;       // a batch: this many texts,
	const ALL      = 10000;    // this many characters in all,
	const EACH     = 2000;     // this many in each,
	const JSON     = 40000;    // and this many bytes as JSON
	const LAP      = 100;      // a long text's pieces overlap by up to this many characters
	const BIG      = 200000;   // a text longer than this many bytes is hidden whole, never worked through
	const SEGS     = 20000;    // nor one that maps to more segments than this (thousands of tags: markup, not text)
	const KEEP_FOR = 86400;    // a checked piece's places, a day
	const KEEP_MAX = 2000;     // for at most this many pieces (the newest)
	const PLACES   = 64;       // a piece with more places than this is not kept
	const KINDS    = array( 'name', 'street', 'phone', 'email', 'code', 'all' );
	const MARKS    = array( 'name' => '[name]', 'street' => '[street]', 'phone' => '[phone]', 'email' => '[email]', 'code' => '[code]' );
	const FILL     = '_';      // what a code, an own name or a tag is sent as, one for each character

	/** Replies Core itself sends to the second reader: the Projects list and one project. */
	const ACTIONS = array( 'zdz_jobs_projects_list', 'zdz_jobs_project_detail' );

	/** Keys whose value, when it is ONE word ("ok", "hand", "cut_wrong"), is an app's own word and never a person: hiding
	 *  it while the hub sleeps would break the app. Also any key ending _state, _source, _method, _via, _code or _key. An
	 *  app adds its own on zdz_privacy_view_net_value_keys. */
	const VALUE_KEYS = array( 'state', 'stage', 'how', 'via', 'why', 'share', 'source', 'level', 'bucket', 'fix', 'due', 'privacy',
		'visibility', 'confidence', 'verdict', 'result', 'approval', 'code', 'view' );
	/** One-token values the apps write under any key, never a person: "job:41", and a document code ("ABC-2026-0042"). */
	const SHAPES = array( '/\A[a-z][a-z_]*:\d+\z/', '/\A[A-Z]{2,4}(?:-[A-Z]{2,4})?-(?:\d{2}|\d{4})-\d{3,6}\z/' );
	/** In an HTML text, the attributes people read: their words are sent, not "_". Any other data- attribute too, when
	 *  it holds words (a space). */
	const READ_ATTRS = array( 'title', 'alt', 'placeholder', 'aria-label', 'value', 'content', 'label', 'download', 'data-name', 'data-customer',
		'data-title', 'data-label', 'data-tooltip', 'data-original-title' );
	/** The tags taken as markup; anything else in angle brackets is text. */
	const TAGS = 'a|abbr|address|article|aside|b|bdi|bdo|big|blockquote|br|button|caption|center|cite|code|col|colgroup|dd|del|details|dfn|div|dl|dt|em|figcaption|figure|font|footer|form|h[1-6]|header|hr|i|img|input|ins|kbd|label|li|main|mark|nav|ol|optgroup|option|p|picture|pre|q|s|samp|section|select|small|source|span|strike|strong|sub|summary|sup|table|tbody|td|textarea|tfoot|th|thead|time|tr|tt|u|ul|var|wbr|svg|g|path|circle|rect|line|polyline|polygon|ellipse|text|tspan|defs|use|symbol|title|desc';

	/** This reply's texts while its JSON is walked: array( own, skip, tag, ids, list ); null when the reader is not on this reply. */
	private static $net = null;
	/** Tests put a clock and a wait here. */
	public static $clock = null;
	public static $sleep = null;

	/* ================================================================== on which replies */

	/** The switch and the kept places are about this site's own hub, and the early gate's note about its own apps: none of
	 *  them travels in a Company Data file, either way. */
	public static function stays_here( $patterns ) {
		$patterns   = is_array( $patterns ) ? $patterns : array();
		$patterns[] = '/^zdz_privacy_view_(?:second_reader|net|declared)$/';
		return $patterns;
	}

	/** Has an administrator switched the second reader on? Anything unreadable is no. */
	public static function on() {
		return function_exists( 'get_option' ) && 'on' === get_option( self::OPTION, 'off' );
	}

	/**
	 * The actions whose replies it reads, each with how: array( own => bool, skip => [ field, ... ] ). Core's, and what the
	 * apps add on zdz_privacy_view_net_actions, as a name or as name => array( 'own' => true, 'skip' => [ ... ] ). Never
	 * the chat's own actions, the direct messages or an ask to see a photo, whoever adds them.
	 */
	public static function rows() {
		$list  = ZDZ_Privacy_View::added( 'zdz_privacy_view_net_actions', self::ACTIONS );
		$never = array_diff( array_merge( ZDZ_Privacy_View::ALLOWED_AJAX, ZDZ_Privacy_View::DM_AJAX, ZDZ_Privacy_View::ASK_AJAX, ZDZ_Privacy_View::PK_AJAX ), self::ACTIONS );
		$out   = array_fill_keys( self::ACTIONS, array( 'own' => false, 'skip' => array() ) );
		foreach ( $list as $k => $v ) {
			$action = is_int( $k ) ? $v : $k;
			if ( ! is_string( $action ) || ! preg_match( '/\A[a-z0-9_\-]{1,80}\z/', $action ) || in_array( $action, $never, true ) ) {
				continue;
			}
			$out[ $action ] = array(
				'own'  => is_array( $v ) && true === ( $v['own'] ?? false ),
				'skip' => array_values( array_filter( is_array( $v ) && is_array( $v['skip'] ?? null ) ? $v['skip'] : array(), 'is_string' ) ),
			);
		}
		return $out;
	}

	/** How it reads this action's replies; null when it does not. A totals reply only when the gate let its request by. */
	private static function row( $action ) {
		if ( ZDZ_Privacy_View_Figures::is_action( $action ) ) {
			return ZDZ_Privacy_View_Figures::was_let_by( $action ) ? array( 'own' => false, 'skip' => array() ) : null;
		}
		return self::rows()[ $action ] ?? null;
	}

	/** A JSON reply's masking begins: is it one this reader reads? */
	public static function begin() {
		self::$net = null;
		if ( ! self::on() || 'ajax' !== ZDZ_Privacy_View::request_kind() || ! function_exists( 'get_current_user_id' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read only to know whose reply this is; compared with a fixed list, nothing is run or stored
		$a   = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( $_REQUEST['action'] ) : '';
		$uid = (int) get_current_user_id();
		$row = '' !== $a && $uid > 0 && ZDZ_Privacy_View::is_on( $uid ) ? self::row( $a ) : null;
		if ( null === $row ) {
			return false;
		}
		self::$net = array( 'own' => $row['own'], 'skip' => $row['skip'], 'tag' => bin2hex( random_bytes( 6 ) ), 'ids' => array(), 'list' => array() );
		return true;
	}

	/** The reply's masking is done: each held text is checked and put back, its places hidden. $json null: only let go. */
	public static function end( $json ) {
		$net       = self::$net;
		self::$net = null;
		return is_string( $json ) && is_array( $net ) && $net['list'] ? self::finish( $json, $net ) : $json;
	}

	public static function active() {
		return null !== self::$net;
	}

	/** Runs $fn with the reader off: what it masks is not this reply's own free text (a key, a link, a page). */
	public static function off( $fn ) {
		$net       = self::$net;
		self::$net = null;
		try {
			return $fn();
		} finally {
			self::$net = $net;
		}
	}

	/** Is this object of the reply the account's own words ("mine": true, in a reply whose app says it marks them)? */
	public static function is_own( $object ) {
		return null !== self::$net && self::$net['own'] && is_object( $object ) && isset( $object->mine ) && true === $object->mine;
	}

	/** Is this field of the reply one its app says holds a whole page (read by the rules alone, as the page itself is)? */
	public static function is_page( $key ) {
		return null !== self::$net && in_array( (string) $key, self::$net['skip'], true );
	}

	/* ================================================================== one text */

	/** Is $key one whose one-word value is an app's own word? */
	public static function value_key( $key ) {
		$k    = ZDZ_Privacy_View::norm_key( $key );
		$more = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_privacy_view_net_value_keys', self::VALUE_KEYS ) : self::VALUE_KEYS;
		return in_array( $k, self::VALUE_KEYS, true ) || ( is_array( $more ) && in_array( $k, $more, true ) ) || 1 === preg_match( '/_(?:state|source|method|via|code|key)$/', $k );
	}

	/** One text as the rules left it: a stand-in for it until end(), or the text itself when it needs no check. */
	public static function hold( $masked, $key = '' ) {
		if ( null === self::$net || ! is_string( $masked ) || '' === trim( $masked ) ) {
			return $masked;
		}
		if ( self::value_key( $key ) && preg_match( '/\A[A-Za-z][A-Za-z0-9_\-.:]{0,39}\z/', trim( $masked ) ) ) {
			return $masked;
		}
		if ( ! array_key_exists( $masked, self::$net['ids'] ) ) {
			try {
				$t    = self::text( $masked );
				$hide = ! empty( $t['hide'] );
				$keep = ! $hide && ! self::needs( $t['bare'] );
			} catch ( \Throwable $e ) {
				$hide = true;   // a text it cannot read is hidden; the reply is still sent
				$keep = false;
			}
			unset( $t );   // only the text is kept: its map is worked out again when it is needed (memory stays near the text's size)
			if ( $keep ) {
				self::$net['ids'][ $masked ] = -1;
			} else {
				$i                           = count( self::$net['list'] );
				self::$net['ids'][ $masked ] = $i;
				self::$net['list'][ $i ]     = $hide ? array( 'hide' => true ) : array( 'm' => $masked );
			}
		}
		$i = self::$net['ids'][ $masked ];
		return $i < 0 ? $masked : self::stand_in( self::$net['tag'], $i );
	}

	private static function stand_in( $tag, $i ) {
		return "\u{F8E0}" . $tag . '.' . (int) $i . "\u{F8E1}";
	}

	/** What a text that was not checked reads. */
	public static function hidden() {
		return function_exists( '__' ) ? (string) __( 'Hidden in Privacy View', 'zorderz' ) : 'Hidden in Privacy View';
	}

	/**
	 * A held text. 'show': as the rules send it to the account. 'send': what the reader is shown. 'segs': the map between
	 * them, in order, five numbers a segment (a flat list, so memory stays small): kind (0 text: the same characters on
	 * both sides; 1 kept: a code, an own name, a tag or a mark, never hidden; 2 character: an entity, one character sent,
	 * the whole entity shown), send from, send to, show byte from, show byte to. 'bare': the words left once the kept
	 * spans are gone (for needs()). 'hide': too long, or markup. One pass over the text.
	 */
	private static function text( $m ) {
		$aside = ZDZ_Privacy_View::set_aside();
		$parts = preg_split( '/([\x{E010}-\x{E8FF}])/u', (string) $m, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) ) {
			return array( 'hide' => true );
		}
		$show = '';
		$fill = array();
		foreach ( $parts as $p ) {
			if ( isset( $aside[ $p ] ) ) {
				$o      = (string) $aside[ $p ];   // an own name, a test mark, a photo's number, the account's own link
				$fill[] = array( strlen( $show ), strlen( $show ) + strlen( $o ) );
				$show  .= $o;
				continue;
			}
			$show .= $p;
		}
		if ( strlen( $show ) > self::BIG ) {
			return array( 'hide' => true );
		}
		$fill = array_merge( $fill, self::found( $show, '/(?<![\p{L}\p{N}_])(?:Cust|Staff|Inv|Est|Photo|email|phone|street|[' . ZDZ_Privacy_View::VIEW_ABC . '][' . strtolower( ZDZ_Privacy_View::VIEW_ABC ) . ']{3})'
			. ZDZ_Privacy_View::MID . '[0-9A-Z]{4}[0-9A-Z_](?![0-9A-Z_])/u' ) );
		$fill = array_merge( $fill, ZDZ_Privacy_View_Figures::label_spans( $show ) );
		$html = preg_match( '/<(?:[a-z][a-z0-9]*)\b[^>]*>/i', $show ) && preg_match( '/<\/[a-z]/i', $show );   // as mask_prose() tells HTML
		if ( $html ) {
			$fill = array_merge( $fill, self::tags( $show ) );
		}
		$fill  = self::union( $fill );
		$spans = array();
		foreach ( $fill as $f ) {
			$spans[] = array( $f[0], $f[1], 'fill', '' );
		}
		// a mark or an entity inside a filled span is not one: one pointer walks the sorted spans, as the matches come in order
		$nf    = count( $fill );
		$clear = function ( $list, $what, $decode ) use ( $fill, $nf, &$spans ) {
			$k = 0;
			foreach ( $list as $x ) {
				while ( $k < $nf && $fill[ $k ][1] <= $x[0] ) {
					$k++;
				}
				if ( $k < $nf && $fill[ $k ][0] < $x[1] ) {
					continue;
				}
				$d = $decode ? html_entity_decode( $x[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
				if ( $decode && ( $d === $x[2] || 1 !== mb_strlen( $d, 'UTF-8' ) ) ) {
					continue;   // not an entity this can read as one character: text
				}
				$spans[] = array( $x[0], $x[1], $what, $d );
			}
		};
		$marks = array();
		if ( preg_match_all( '/\[(?:name|private|street|phone|email|code|[a-z]{2,12} code sealed)\]/u', $show, $mm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $mm[0] as $x ) {
				$marks[] = array( $x[1], $x[1] + strlen( $x[0] ), $x[0] );
			}
		}
		$clear( $marks, 'mark', false );
		if ( $html && preg_match_all( '/&(?:#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});/', $show, $em, PREG_OFFSET_CAPTURE ) ) {
			$ents = array();
			foreach ( $em[0] as $x ) {
				$ents[] = array( $x[1], $x[1] + strlen( $x[0] ), $x[0] );
			}
			$clear( $ents, 'char', true );
		}
		usort( $spans, function ( $a, $b ) { return $a[0] <=> $b[0]; } );
		$send = '';
		$bare = '';
		$segs = array();
		$sc   = 0;
		$at   = 0;
		$text = function ( $from, $to ) use ( &$send, &$bare, &$segs, &$sc, $show ) {
			if ( $to <= $from ) {
				return;
			}
			foreach ( mb_str_split( substr( $show, $from, $to - $from ), 1024, 'UTF-8' ) as $c ) {   // short segments: a place is found in one quickly
				$n = mb_strlen( $c, 'UTF-8' );
				array_push( $segs, 0, $sc, $sc + $n, $from, $from + strlen( $c ) );
				$send .= $c;
				$bare .= $c;
				$sc   += $n;
				$from += strlen( $c );
			}
		};
		foreach ( $spans as $sp ) {
			if ( $sp[0] < $at ) {
				continue;
			}
			$text( $at, $sp[0] );
			if ( 'char' === $sp[2] ) {
				array_push( $segs, 2, $sc, $sc + 1, $sp[0], $sp[1] );
				$send .= $sp[3];
				$bare .= $sp[3];
				$sc   += 1;
			} else {
				$piece = substr( $show, $sp[0], $sp[1] - $sp[0] );
				$n     = mb_strlen( $piece, 'UTF-8' );
				array_push( $segs, 1, $sc, $sc + $n, $sp[0], $sp[1] );
				$send .= 'fill' === $sp[2] ? str_repeat( self::FILL, $n ) : $piece;   // a mark goes as it is: it says a name stood there
				$bare .= ' ';
				$sc   += $n;
			}
			$at = $sp[1];
			if ( count( $segs ) > 5 * self::SEGS ) {
				return array( 'hide' => true );
			}
		}
		$text( $at, strlen( $show ) );
		if ( count( $segs ) > 5 * self::SEGS ) {
			return array( 'hide' => true );
		}
		return array( 'show' => $show, 'send' => $send, 'segs' => $segs, 'bare' => $bare );
	}

	/** Where a pattern matches: [byte from, byte to) each. */
	private static function found( $s, $pattern ) {
		$out = array();
		if ( preg_match_all( $pattern, $s, $mm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $mm[0] as $x ) {
				$out[] = array( $x[1], $x[1] + strlen( $x[0] ) );
			}
		}
		return $out;
	}

	/**
	 * An HTML text's markup as byte spans: every tag of TAGS, comment and style block. Not the words in a tag's
	 * attributes people read (READ_ATTRS, quoted or not; another data- attribute with a space in its value), nor what a
	 * script says: those are text. Only a script's own tags are markup.
	 */
	private static function tags( $s ) {
		$out = array();
		$pat = '/<!--.*?-->|<style\b[^>]*>.*?<\/style\s*>|<\/?(?:' . self::TAGS . ')\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|<\/?script\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/isu';
		if ( ! preg_match_all( $pat, $s, $mm, PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $mm[0] as $x ) {
			list( $tag, $at ) = $x;
			$cut = array();
			if ( '<!--' !== substr( $tag, 0, 4 ) && ! preg_match( '/^<style\b/i', $tag )
				&& preg_match_all( '/(?<=[\s"\'\/])([\w:\-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/u', $tag, $am, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
				foreach ( $am as $a ) {
					$name  = strtolower( $a[1][0] );
					$inner = null;
					foreach ( array( 2, 3, 4 ) as $g ) {
						if ( isset( $a[ $g ] ) && -1 !== $a[ $g ][1] && '' !== $a[ $g ][0] ) {
							$inner = $a[ $g ];
							break;
						}
					}
					if ( null !== $inner && ( in_array( $name, self::READ_ATTRS, true ) || ( 0 === strpos( $name, 'data-' ) && preg_match( '/\s/u', $inner[0] ) ) ) ) {
						$cut[] = array( $at + $inner[1], $at + $inner[1] + strlen( $inner[0] ) );
					}
				}
			}
			$from = $at;
			foreach ( $cut as $c ) {
				if ( $c[0] > $from ) {
					$out[] = array( $from, $c[0] );
				}
				$from = max( $from, $c[1] );
			}
			if ( $at + strlen( $tag ) > $from ) {
				$out[] = array( $from, $at + strlen( $tag ) );
			}
		}
		return $out;
	}

	/** Spans sorted, overlapping and touching ones joined. */
	private static function union( array $spans ) {
		usort( $spans, function ( $a, $b ) { return $a[0] <=> $b[0]; } );
		$out = array();
		foreach ( $spans as $s ) {
			$n = count( $out );
			if ( $n && $s[0] <= $out[ $n - 1 ][1] ) {
				$out[ $n - 1 ][1] = max( $out[ $n - 1 ][1], $s[1] );
				continue;
			}
			$out[] = array( $s[0], $s[1] );
		}
		return $out;
	}

	/* ================================================================== could it hold a detail? */

	/**
	 * Could this text (codes, own names, tags and marks already taken out) hold a detail the rules missed?
	 *  - empty, or no word and fewer than 7 digits (a phone's worth): no;
	 *  - one token of an app's own shape (SHAPES), or with no run of 3 digits and only ordinary words that are no names
	 *    ("cut_wrong", "photo-2", "A12"): no. Any other token is read on ("1450-example", an address written as one);
	 *  - a digit that is not in a date, a time or an amount: yes (a house number, a phone, a count);
	 *  - every word one the word lists call ordinary or listed, and none of them also a name: no. Anything else goes to
	 *    the reader: a word nobody listed, or an ordinary word that is a first name or a surname too.
	 */
	public static function needs( $t ) {
		$t = trim( (string) $t );
		if ( '' === $t ) {
			return false;
		}
		$d = self::no_dates( $t );
		if ( ! preg_match( '/\p{L}/u', $d ) ) {
			return preg_match_all( '/\d/', $d ) >= 7;
		}
		if ( ! preg_match( '/\s/u', $t ) ) {
			foreach ( self::SHAPES as $shape ) {
				if ( preg_match( $shape, $t ) && self::plain( preg_replace( '/[\d:_\-]+/', ' ', $t ) ) ) {
					return false;
				}
			}
			if ( ! preg_match( '/\d{3}/', $t ) && preg_match( '/[\d:\/#_\-.]/', $t ) && self::plain( $d ) ) {
				return false;
			}
		}
		if ( preg_match( '/\d/', $d ) ) {
			return true;
		}
		return ! self::plain( $d );
	}

	/** Is every word in $t one the word lists call ordinary or listed, and none of them a name too? */
	private static function plain( $t ) {
		if ( ! preg_match_all( '/\p{L}[\p{L}\'’]*/u', (string) $t, $mm ) ) {
			return true;
		}
		foreach ( array_unique( $mm[0] ) as $w ) {
			$c = ZDZ_Privacy_View::word_class( $w );
			if ( ! in_array( $c['cls'], array( 'safe', 'ord', 'initial' ), true ) || ! empty( $c['first'] ) || ! empty( $c['last'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** The text with its dates, times and amounts taken out (2026-12-03, 12/3, 8:00, 8 am, 3 Dec, Thu 3, $1,250.00, 45%). */
	private static function no_dates( $t ) {
		$mon = '(?:january|jan|february|feb|march|mar|april|apr|may|june|jun|july|jul|august|aug|september|sept|sep|october|oct|november|nov|december|dec)\.?';
		$day = '(?:monday|mon|tuesday|tues|tue|wednesday|wed|thursday|thurs|thur|thu|friday|fri|saturday|sat|sunday|sun)\.?';
		$nth = '\d{1,2}(?:st|nd|rd|th)?';
		$no  = '(?![\p{L}\p{N}])';
		$out = preg_replace( array(
			'/(?<![\p{N}])\d{4}-\d{2}-\d{2}(?:[T ]\d{1,2}:\d{2}(?::\d{2})?(?:Z|[+\-]\d{2}:?\d{2})?)?' . $no . '/iu',
			'/(?<![\p{N}\/])\d{1,2}\/\d{1,2}(?:\/\d{2,4})?' . $no . '/u',
			'/(?<![\p{N}:])\d{1,2}:\d{2}(?::\d{2})?(?:\s*[ap]\.?m\.?)?' . $no . '/iu',
			'/(?<![\p{N}])\d{1,2}\s*[ap]\.?m\.?' . $no . '/iu',
			'/(?<![\p{L}\p{N}])' . $nth . '\s+(?:of\s+)?' . $mon . '(?:,?\s+\d{4})?' . $no . '/iu',
			'/(?<![\p{L}\p{N}])' . $mon . '\s+' . $nth . '(?:,?\s+\d{4})?' . $no . '/iu',
			'/(?<![\p{L}\p{N}])' . $day . ',?\s+' . $nth . $no . '/iu',
			'/(?<![\p{L}\p{N}])' . $mon . '\s+\d{4}' . $no . '/iu',
			'/\p{Sc}\s?\d{1,3}(?:,\d{3})*(?:\.\d+)?|\p{Sc}\s?\d+(?:\.\d+)?|(?<![\p{N}.,])\d+(?:\.\d+)?\s?%/u',
		), ' ', (string) $t );
		return is_string( $out ) ? $out : (string) $t;
	}

	/* ================================================================== asking */

	/** Each held text's places, known or found now; a text not wholly known is hidden. */
	private static function finish( $json, array $net ) {
		$found = array();
		$shown = function_exists( 'ini_get' ) ? ini_get( 'display_errors' ) : false;
		try {
			if ( function_exists( 'ini_set' ) ) {
				@ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.display_errors_Disallowed -- inside the output filter nothing may be printed; put back below
			}
			$found = self::check( $net['list'] );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Privacy View: the second reader failed (' . get_class( $e ) . '), so the text was hidden.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one fixed line for the site's log
			$found = array();
		} finally {
			if ( false !== $shown && function_exists( 'ini_set' ) ) {
				@ini_set( 'display_errors', (string) $shown ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.display_errors_Disallowed -- as it was
			}
		}
		$hidden = self::hidden();
		$swap   = array();
		foreach ( $net['list'] as $i => $h ) {
			$r = $hidden;
			if ( empty( $h['hide'] ) && isset( $found[ $i ] ) ) {
				try {
					$t = self::text( $h['m'] );   // its map again, one text at a time
					$r = empty( $t['hide'] ) ? self::mark( $t, $found[ $i ] ) : $hidden;
					unset( $t );
				} catch ( \Throwable $e ) {
					$r = $hidden;
				}
			}
			$e = json_encode( (string) $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$swap[ '"' . self::stand_in( $net['tag'], $i ) . '"' ] = is_string( $e ) ? $e : '""';
		}
		$json = strtr( (string) $json, $swap );
		if ( false !== strpos( $json, "\u{F8E0}" ) ) {
			// a stand-in that was not a whole value: it becomes a mark, never anything else
			$json = (string) preg_replace( '/\x{F8E0}[0-9a-f]+\.\d+\x{F8E1}/u', '[private]', $json );
		}
		return $json;
	}

	/**
	 * Ask about the pieces not known yet, in batches, within the reply's time. Returns, for each text whose every piece
	 * is known, its places: array( piece, its offset, [start, end, kind] in the piece ) each.
	 */
	private static function check( array $list ) {
		$kept  = self::kept();
		$found = array();
		$open  = array();
		$units = array();   // a piece's hash => array( 'text' => the piece as sent, 'to' => array( array( text, offset ) ) )
		foreach ( $list as $i => $h ) {
			if ( ! empty( $h['hide'] ) ) {
				continue;
			}
			$t = self::text( $h['m'] );
			if ( ! empty( $t['hide'] ) ) {
				continue;
			}
			$send = $t['send'];
			unset( $t );   // one text's map at a time
			$found[ $i ] = array();
			$open[ $i ]  = 0;
			foreach ( self::pieces( $send ) as $pc ) {
				$k = self::hash( $pc[1] );
				if ( isset( $kept[ $k ] ) && self::fits( $kept[ $k ][1], mb_strlen( $pc[1], 'UTF-8' ) ) ) {
					$found[ $i ][] = array( $pc[1], $pc[0], $kept[ $k ][1] );
					continue;
				}
				$open[ $i ]++;
				if ( ! isset( $units[ $k ] ) ) {
					$units[ $k ] = array( 'text' => $pc[1], 'to' => array() );
				}
				$units[ $k ]['to'][] = array( $i, $pc[0] );
			}
		}
		$new   = array();
		$queue = array_keys( $units );
		$t0    = self::now();
		$busy  = 0;
		while ( $queue ) {
			$left = self::SECONDS - ( self::now() - $t0 );
			if ( $left < self::LEAST ) {
				break;   // no time left in this reply: the rest is hidden, and asked again on the next one
			}
			$batch = array();
			$chars = 0;
			$bytes = 2;
			foreach ( $queue as $k ) {
				$n = mb_strlen( $units[ $k ]['text'], 'UTF-8' );
				$b = strlen( (string) json_encode( $units[ $k ]['text'] ) ) + 1;
				if ( $batch && ( count( $batch ) >= self::TEXTS || $chars + $n > self::ALL || $bytes + $b > self::JSON ) ) {
					break;
				}
				$batch[] = $k;
				$chars  += $n;
				$bytes  += $b;
			}
			$texts = array();
			foreach ( $batch as $k ) {
				$texts[] = $units[ $k ]['text'];
			}
			$res = apply_filters( self::DOOR, null, (int) get_current_user_id(), $texts, (int) floor( $left ) );
			if ( is_array( $res ) && array_key_exists( 'sent', $res ) && 'busy' === ( $res['why'] ?? '' ) && $busy < 2 && $left >= self::LEAST + 2 ) {
				$busy++;
				self::wait( 1.5 );   // the model is reading something else: once more, in the time there is
				continue;
			}
			$ok = self::answer( $texts, $res );
			if ( null === $ok ) {
				break;   // not sent, not reached, or not one list of places for each text: this batch and the rest are hidden
			}
			$now = time();
			foreach ( $batch as $j => $k ) {
				if ( count( $ok[ $j ] ) <= self::PLACES ) {
					$new[ $k ] = array( $now, $ok[ $j ] );
				}
				foreach ( $units[ $k ]['to'] as $to ) {
					$found[ $to[0] ][] = array( $units[ $k ]['text'], $to[1], $ok[ $j ] );
					$open[ $to[0] ]--;
				}
			}
			$queue = array_slice( $queue, count( $batch ) );
		}
		if ( $new ) {
			self::keep( $kept, $new );
		}
		$out = array();
		foreach ( $found as $i => $places ) {
			if ( 0 === $open[ $i ] ) {
				$out[ $i ] = $places;
			}
		}
		return $out;
	}

	/** The door's answer: one list of places for each text sent, each place inside its text and of a known kind; else null. */
	private static function answer( array $texts, $res ) {
		if ( ! is_array( $res ) || array_key_exists( 'sent', $res ) || count( $res ) !== count( $texts ) || array_keys( $res ) !== array_keys( $texts ) ) {
			return null;
		}
		$out = array();
		foreach ( $texts as $k => $t ) {
			if ( ! is_array( $res[ $k ] ) || ! self::fits( $res[ $k ], mb_strlen( $t, 'UTF-8' ) ) ) {
				return null;
			}
			$out[ $k ] = array();
			foreach ( $res[ $k ] as $p ) {
				$out[ $k ][] = array_values( $p );
			}
		}
		return $out;
	}

	/** Are these places each [start, end, kind], inside a text of $n characters, of a known kind? */
	private static function fits( $places, $n ) {
		if ( ! is_array( $places ) ) {
			return false;
		}
		foreach ( $places as $p ) {
			if ( ! is_array( $p ) || 3 !== count( $p ) ) {
				return false;
			}
			list( $s, $e, $k ) = array_values( $p );
			if ( ! is_int( $s ) || ! is_int( $e ) || $s < 0 || $e <= $s || $e > $n || ! in_array( $k, self::KINDS, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A text as pieces of at most EACH characters: [offset, piece]. A piece ends at a line break or a space where it can,
	 * and the next starts up to LAP characters before it ends, at a word. Each is cut from a window of the text, never
	 * from its start.
	 */
	private static function pieces( $s ) {
		$n = mb_strlen( $s, 'UTF-8' );
		if ( $n <= self::EACH ) {
			return array( array( 0, $s ) );
		}
		$out = array();
		$at  = 0;
		$bp  = 0;
		while ( $at < $n ) {
			$part = mb_substr( mb_strcut( $s, $bp, self::EACH * 4, 'UTF-8' ), 0, self::EACH, 'UTF-8' );
			$len  = mb_strlen( $part, 'UTF-8' );
			if ( $len < 1 ) {
				break;
			}
			if ( $at + $len < $n ) {
				$cut = mb_strrpos( $part, "\n", 0, 'UTF-8' );
				if ( false === $cut || $cut < self::EACH / 2 ) {
					$cut = mb_strrpos( $part, ' ', 0, 'UTF-8' );
				}
				if ( false !== $cut && $cut >= self::EACH / 2 ) {
					$len  = $cut + 1;
					$part = mb_substr( $part, 0, $len, 'UTF-8' );
				}
			}
			$out[] = array( $at, $part );
			if ( $at + $len >= $n ) {
				break;
			}
			$back = min( self::LAP, $len - 1 );
			$sp   = mb_strpos( mb_substr( $part, $len - $back, null, 'UTF-8' ), ' ', 0, 'UTF-8' );
			$step = $len - $back + ( false === $sp ? 0 : $sp + 1 );
			$step = $step >= 1 ? min( $step, $len ) : $len;
			$bp  += strlen( mb_substr( $part, 0, $step, 'UTF-8' ) );
			$at  += $step;
		}
		return $out;
	}

	/* ================================================================== hiding what was found */

	/**
	 * The text as the account is sent it, each place hidden: taken from its piece to the text sent, then through the map
	 * to the text shown. The parts of a place over a kept span are left; its ends lose their spaces and stops; a part
	 * with no letter or digit is no detail. A place of kind "all" hides the whole text.
	 */
	private static function mark( array $t, array $found ) {
		$segs = $t['segs'];
		$cuts = array();   // [show byte from, show byte to, kind]
		foreach ( $found as $f ) {
			list( $piece, $off, $places ) = $f;
			foreach ( $places as $p ) {
				if ( 'all' === $p[2] ) {
					return self::hidden();
				}
				foreach ( self::runs( $segs, $off + $p[0], $off + $p[1] ) as $r ) {
					$a    = $r[0] - $off;
					$b    = $r[1] - $off;
					$part = mb_substr( $piece, $a, $b - $a, 'UTF-8' );
					$lead = preg_match( '/^[\s\p{P}]+/u', $part, $lm ) ? mb_strlen( $lm[0], 'UTF-8' ) : 0;
					$tail = preg_match( '/[\s\p{P}]+$/u', $part, $tm ) ? mb_strlen( $tm[0], 'UTF-8' ) : 0;
					if ( ! preg_match( '/[\p{L}\p{N}]/u', $part ) || $b - $tail <= $a + $lead ) {
						continue;
					}
					$from = self::byte( $t['show'], $segs, $r[0] + $lead, false );
					$to   = self::byte( $t['show'], $segs, $r[1] - $tail, true );
					if ( null !== $from && null !== $to && $to > $from ) {
						$cuts[] = array( $from, $to, $p[2] );
					}
				}
			}
		}
		if ( ! $cuts ) {
			return $t['show'];
		}
		usort( $cuts, function ( $a, $b ) { return $a[0] === $b[0] ? $b[1] <=> $a[1] : $a[0] <=> $b[0]; } );
		$out = '';
		$at  = 0;
		$end = -1;
		foreach ( $cuts as $c ) {
			if ( $c[0] <= $end ) {
				$end = max( $end, $c[1] );   // overlapping or touching: one mark, the first place's kind
				$at  = $end;
				continue;
			}
			$out .= substr( $t['show'], $at, $c[0] - $at ) . ( self::MARKS[ $c[2] ] ?? self::MARKS['name'] );
			$at   = $c[1];
			$end  = $c[1];
		}
		return $out . substr( $t['show'], $at );
	}

	/** [s, e) in the text sent, less every kept segment: the runs left, each [from, to) in the text sent. */
	private static function runs( array $segs, $s, $e ) {
		$out = array();
		$n   = intdiv( count( $segs ), 5 );
		$run = null;
		for ( $i = self::seg( $segs, $s ); $i < $n && $segs[ 5 * $i + 1 ] < $e; $i++ ) {
			$kind = $segs[ 5 * $i ];
			if ( 1 === $kind ) {
				if ( null !== $run ) {
					$out[] = $run;
					$run   = null;
				}
				continue;
			}
			$a = max( $s, $segs[ 5 * $i + 1 ] );
			$b = min( $e, $segs[ 5 * $i + 2 ] );
			if ( 2 === $kind ) {   // an entity is hidden whole or not at all
				$a = $segs[ 5 * $i + 1 ];
				$b = $segs[ 5 * $i + 2 ];
			}
			if ( $b <= $a ) {
				continue;
			}
			$run = null === $run ? array( $a, $b ) : array( $run[0], $b );
		}
		if ( null !== $run ) {
			$out[] = $run;
		}
		return $out;
	}

	/** The segment holding character $x of the text sent (the first whose end is past it). */
	private static function seg( array $segs, $x ) {
		$lo = 0;
		$hi = intdiv( count( $segs ), 5 );
		while ( $lo < $hi ) {
			$mid = intdiv( $lo + $hi, 2 );
			if ( $segs[ 5 * $mid + 2 ] <= $x ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}
		return $lo;
	}

	/** Character $x of the text sent, as a byte of the text shown ($end: as the end of a part); null if it is in no segment. */
	private static function byte( $show, array $segs, $x, $end ) {
		$i = self::seg( $segs, $end ? $x - 1 : $x );
		if ( ! isset( $segs[ 5 * $i + 4 ] ) ) {
			return null;
		}
		if ( 2 === $segs[ 5 * $i ] ) {
			return $end ? $segs[ 5 * $i + 4 ] : $segs[ 5 * $i + 3 ];
		}
		$bf = $segs[ 5 * $i + 3 ];
		return $bf + strlen( mb_substr( substr( $show, $bf, $segs[ 5 * $i + 4 ] - $bf ), 0, $x - $segs[ 5 * $i + 1 ], 'UTF-8' ) );
	}

	/* ================================================================== what is kept */

	/** A piece's name among the kept places: a keyed hash under a key of its own (never the per-reply tag's). */
	private static function hash( $piece ) {
		static $key = null;
		if ( null === $key ) {
			$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) : 'zdz-no-salts';
			$key  = hash( 'sha256', 'zdz-privacy-view-net-v1|' . $salt, true );
		}
		return substr( hash_hmac( 'sha256', (string) $piece, $key ), 0, 32 );
	}

	/** The kept places, a day old at most; a row that is not this class's is not used. */
	private static function kept() {
		$rows = function_exists( 'get_option' ) ? get_option( self::KEPT, array() ) : array();
		$out  = array();
		$old  = time() - self::KEEP_FOR;
		foreach ( is_array( $rows ) ? $rows : array() as $h => $row ) {
			if ( ! is_string( $h ) || ! preg_match( '/^[0-9a-f]{32}$/', $h ) || ! is_array( $row ) || 2 !== count( $row ) ) {
				continue;
			}
			list( $when, $places ) = array_values( $row );
			if ( ! is_int( $when ) || $when < $old || $when > time() + 300 || ! is_array( $places ) || count( $places ) > self::PLACES || ! self::fits( $places, self::EACH ) ) {
				continue;
			}
			$out[ $h ] = array( $when, array_map( 'array_values', $places ) );
		}
		return $out;
	}

	/** Keep what was just found, the newest KEEP_MAX, in one option that is not autoloaded. */
	private static function keep( array $kept, array $new ) {
		if ( ! function_exists( 'update_option' ) ) {
			return;
		}
		$all = $new + $kept;
		if ( count( $all ) > self::KEEP_MAX ) {
			uasort( $all, function ( $a, $b ) { return $b[0] <=> $a[0]; } );
			$all = array_slice( $all, 0, self::KEEP_MAX, true );
		}
		update_option( self::KEPT, $all, false );
	}

	private static function now() {
		return is_callable( self::$clock ) ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	private static function wait( $seconds ) {
		if ( is_callable( self::$sleep ) ) {
			call_user_func( self::$sleep, $seconds );
			return;
		}
		usleep( (int) ( $seconds * 1000000 ) );
	}

	/* ================================================================== the switch, on Zorderz -> Privacy View */

	public static function render() {
		$may = ZDZ_Privacy_View_Level::may_set();
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['zdz_pv_net_to'] ) && function_exists( 'check_admin_referer' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with the literal 'POST'
			check_admin_referer( 'zdz_pv_net' );
			$to = is_string( $_POST['zdz_pv_net_to'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_pv_net_to'] ) ) : '';
			if ( $may && in_array( $to, array( 'on', 'off' ), true ) && ( 'on' === $to ) !== self::on() ) {
				update_option( self::OPTION, $to, false );
				if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
					ZDZ_Admin_Dashboard::log_action( (int) get_current_user_id(), 'privacy_view_second_reader', 'The second reader was turned ' . $to );
				}
			}
		}
		$on   = self::on();
		$door = function_exists( 'has_filter' ) && false !== has_filter( self::DOOR );
		echo '<h2>' . esc_html__( 'A second reader', 'zorderz' ) . '</h2>';
		echo '<p>' . esc_html__( 'The rules hide every name, address and number they know. A second reader, a model on your own hub, can check the free text of the apps opened to these accounts for what the rules missed, and hide it. It only ever hides more. The text it reads is already coded, and it goes to your hub and nowhere else. While it is on and the hub does not answer, free text it could not check reads "Hidden in Privacy View".', 'zorderz' ) . '</p>';
		echo '<p><strong>' . esc_html( $on ? __( 'The second reader is on.', 'zorderz' ) : __( 'The second reader is off.', 'zorderz' ) ) . '</strong>';
		if ( ! $door ) {
			echo ' ' . esc_html__( 'No app on this site connects it to a hub yet, so while it is on every such text is hidden.', 'zorderz' );
		}
		echo '</p>';
		if ( $may ) {
			echo '<form method="post">';
			wp_nonce_field( 'zdz_pv_net' );
			echo '<input type="hidden" name="zdz_pv_net_to" value="' . ( $on ? 'off' : 'on' ) . '"><button class="button">' . esc_html( $on ? __( 'Turn it off', 'zorderz' ) : __( 'Turn it on', 'zorderz' ) ) . '</button></form>';
		}
	}
}
